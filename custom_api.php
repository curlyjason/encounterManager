<?php
declare(strict_types=1);

/**
 * JSON API for custom.php (custom monsters). Custom monsters live in the shared library; this passes
 * requests on to it with this copy's key, then syncs so the change shows up in search straight away.
 */
require __DIR__ . '/lib/setup.php';  // save_config()
require __DIR__ . '/lib/adb.php';    // + library.php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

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

if (!lib_configured()) {
    bad('Custom monsters are kept in the shared library. Connect to one in ⚙ Setup first.', 409);
}

/** Who we are in the library. Copies that connected before this was remembered ask once and save it. */
function me(): array
{
    $cfg = app_config();
    $l = $cfg['library'];
    if (empty($l['user_id']) || empty($l['role'])) {
        $r = lib_request('/api/me', null, 15);
        $cfg['library']['user_id'] = (int) $r['id'];
        $cfg['library']['role'] = $r['role'];
        $cfg['library']['user'] = $r['name'];
        save_config($cfg + ['notion_token' => '', 'campaigns' => []]);
        return ['id' => (int) $r['id'], 'role' => $r['role'], 'name' => $r['name']];
    }
    return ['id' => (int) $l['user_id'], 'role' => $l['role'], 'name' => $l['user'] ?? ''];
}

/** "8M" → 8388608; 0 means no limit. */
function ini_bytes(string $v): int
{
    $n = (int) $v;
    return match (strtoupper(substr(trim($v), -1))) {
        'G' => $n << 30, 'M' => $n << 20, 'K' => $n << 10, default => $n,
    };
}

/** Everyone's custom monsters this copy can see, from the local copy of the library. */
function custom_list(array $me): array
{
    $out = [];
    $rows = lib_db()->query("SELECT key, name, source, cr, ac, hp, type, legendary, owner_id, private, updated_at
        FROM monsters WHERE origin = 'custom' AND retired = 0 ORDER BY name COLLATE NOCASE");
    foreach ($rows as $r) {
        $mine = (int) $r['owner_id'] === $me['id'];
        $out[] = [
            'key' => $r['key'], 'ref' => 'adb:' . $r['key'], 'name' => $r['name'], 'source' => $r['source'],
            'cr' => $r['cr'] === null ? null : format_cr((float) $r['cr']), 'ac' => $r['ac'], 'hp' => (int) $r['hp'],
            'type' => $r['type'], 'legendary' => (bool) $r['legendary'], 'private' => (bool) $r['private'],
            'mine' => $mine, 'editable' => $mine || $me['role'] === 'admin', 'updated_at' => $r['updated_at'],
        ];
    }
    return $out;
}

try {
    switch ($in['action'] ?? '') {
        case 'list':
            $me = me();
            out(['me' => $me, 'monsters' => custom_list($me)]);

        case 'get':
            out(lib_request('/api/monsters/get?key=' . rawurlencode((string) ($in['key'] ?? '')), null, 20));

        case 'parse':
            out(lib_request('/api/monsters/parse', null, 20, ['markdown' => (string) ($in['markdown'] ?? '')]));

        case 'save':
            $r = lib_request('/api/monsters/save', null, 30, array_filter([
                'key'      => (string) ($in['key'] ?? '') ?: null,
                'markdown' => (string) ($in['markdown'] ?? ''),
                'private'  => !empty($in['private']),
                'form'     => is_array($in['form'] ?? null) ? $in['form'] : null,
                'source'   => trim((string) ($in['source'] ?? '')) ?: null,
            ], fn($v) => $v !== null));
            try {
                lib_sync();
            } catch (LibraryError) {
                // Saved in the library; it'll show up in search at the next sync.
            }
            out($r);

        case 'retire':
            lib_request('/api/monsters/retire', null, 20, ['key' => (string) ($in['key'] ?? '')]);
            try {
                lib_sync();
            } catch (LibraryError) {
            }
            out(['ok' => true]);

        case 'ai_status':
            // How big a file this copy of the app can pass on (PHP's post_max_size; base64 adds a third).
            $post = ini_bytes((string) ini_get('post_max_size'));
            out(lib_request('/api/ai/status', null, 15) + ['max_file' => $post > 0 ? (int) floor($post * 0.74) - 4096 : null]);

        case 'extract':
            @set_time_limit(330);
            try {
                out(lib_request('/api/ai/extract', null, 300, array_intersect_key($in,
                    array_flip(['kind', 'url', 'data', 'media_type', 'text', 'hint', 'cr']))));
            } catch (LibraryError $e) {
                // A library server from before 2.6 doesn't know "describe" and answers with its old catch-all.
                if (($in['kind'] ?? '') === 'describe' && str_contains($e->getMessage(), 'a file or some text')) {
                    bad('Your library’s server is too old to create monsters. Its admin needs to update it (git pull in its folder).', 502);
                }
                throw $e;
            }

        default:
            bad('Unknown action');
    }
} catch (LibraryError $e) {
    bad($e->getMessage(), 502);
}
