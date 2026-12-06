<?php
declare(strict_types=1);

/**
 * JSON API for monsters.php (browse every monster). The list comes from this copy's own monster data (the
 * library's, or a local Artisanal Database). Environments live in the library: changes go to it, then into
 * the local copy so the page shows them straight away.
 */
require __DIR__ . '/lib/adb.php';    // + library.php
require __DIR__ . '/lib/images.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
// The full list is ~600 KB of JSON; compressed it's a small fraction of that.
if (str_contains((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') && !ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler');
}

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bad(string $msg, int $code = 400): never
{
    out(['error' => $msg], $code);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bad('POST only', 405);
}
$in = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];

function need_library(): void
{
    if (!lib_configured()) {
        bad('Environments are kept in the shared monster library. Connect to one in ⚙ Setup first.', 409);
    }
}

try {
    switch ($in['action'] ?? '') {
        case 'list':
            $lib = lib_configured();
            $envs = [];
            if ($lib) {
                // Pick up environments added since the last sync (cheap: only changes come back).
                try {
                    if (!lib_meta('env_list')) {
                        lib_sync_envs();
                    }
                } catch (LibraryError) {
                }
                foreach (lib_db()->query('SELECT key, envs, source FROM envs') as $r) {
                    $envs[$r['key']] = $r;
                }
            }
            $art = array_fill_keys(array_merge(array_keys(shared_manifest()['images'] ?? []), array_keys(mine_manifest()['images'] ?? [])), true);
            $rows = [];
            foreach (adb_monsters() as $m) {
                $key = substr($m['ref'], 4); // "adb:<key>"
                $e = $envs[$key] ?? null;
                $rows[] = [
                    'k' => $key, 'n' => $m['name'], 'cr' => $m['cr'], 't' => $m['type'],
                    's' => $m['source'], 'l' => $m['legendary'] ? 1 : 0, 'c' => isset($m['custom']) ? 1 : 0,
                    'e' => $e && $e['envs'] !== '' ? explode(',', $e['envs']) : [], 'es' => $e['source'] ?? '',
                    'a' => isset($art[image_key($m['name'])]) ? 1 : 0,
                ];
            }
            out([
                'monsters' => $rows, 'library' => $lib,
                'envs' => $lib ? (json_decode((string) lib_meta('env_list', '[]'), true) ?: []) : [],
                'admin' => $lib && (lib_config()['role'] ?? '') === 'admin',
            ]);

        case 'env':
            // One monster's environments in full (who set them, and the earlier versions).
            need_library();
            $key = (string) ($in['key'] ?? '');
            $st = lib_db()->prepare('SELECT * FROM envs WHERE key = ?');
            $st->execute([$key]);
            $row = $st->fetch() ?: null;
            $history = [];
            try {
                $history = lib_request('/api/environments/history?key=' . rawurlencode($key), null, 15)['history'] ?? [];
            } catch (LibraryError) {
            }
            out(['env' => $row ? ['envs' => $row['envs'] === '' ? [] : explode(',', $row['envs']), 'source' => $row['source'],
                'by' => $row['by'], 'at' => $row['at']] : null, 'history' => $history]);

        case 'set_env':
            need_library();
            $r = lib_request('/api/environments/set', null, 20, [
                'key' => (string) ($in['key'] ?? ''), 'envs' => array_values(array_map('strval', (array) ($in['envs'] ?? []))),
            ]);
            lib_put_env($r['env']);
            out(['env' => $r['env']]);

        case 'env_status':
            need_library();
            out(lib_request('/api/environments/status', null, 15));

        case 'env_ai':
            // An admin's "fill in with Claude": one batch per request; the page keeps asking until none are left.
            need_library();
            @set_time_limit(330);
            $r = lib_request('/api/environments/ai', null, 300, ['n' => 25]);
            try {
                lib_sync_envs();
            } catch (LibraryError) {
            }
            out($r);

        default:
            bad('Unknown action');
    }
} catch (LibraryError $e) {
    bad($e->getMessage(), 502);
} catch (AdbError $e) {
    bad('No monsters yet: connect to a monster library (or the 5e Artisanal Database) in ⚙ Setup.', 409);
}
