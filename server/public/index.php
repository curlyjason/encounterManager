<?php
declare(strict_types=1);

/**
 * The shared library's web API. Every request needs a library key (see bin/user.php).
 *
 *   POST /api/redeem                      {invite} → a new key for whoever was invited             (no key needed)
 *   GET  /invite/<code>                   a page saying to paste the link into Encounter Manager   (no key needed)
 *   GET  /api/me                          who the key belongs to
 *   GET  /api/status                      current rev and counts
 *   GET  /api/sync?since=N&limit=500      monsters and spells changed after rev N, oldest change first
 *   POST /api/monsters/parse              {markdown} → the name and numbers read from a stat block
 *   POST /api/monsters/save               {markdown, private, form?, key?} → create or update a custom monster
 *   POST /api/monsters/retire             {key}  (its maker or an admin)
 *   GET  /api/monsters/get?key=…          one custom monster, with its form answers
 *   GET  /api/ai/status                   whether Claude can read stat blocks here, and today's reads
 *   POST /api/ai/image                    {prompt, quality} → a picture drawn by OpenAI (library owner's key)
 *   POST /api/ai/extract                  {kind: url|file|text|describe, url?, data?, media_type?, text?, hint?, cr?} → form answers
 *   POST /api/images/upload               {key, name, license, credit, source, added?, data (base64 WebP)} (admins': approved at once)
 *   GET  /api/images/sync?since=N         approved images changed after rev N, and your own that are waiting or turned down
 *   GET  /api/images/file?id=N            the WebP file
 *   GET  /api/environments/sync?since=N   where monsters live: changes after rev N, and the list of environments
 *   POST /api/environments/set            {key, envs: [ids]}  anyone may change them; earlier versions are kept
 *   GET  /api/environments/history?key=K  earlier versions of one monster's environments
 *   GET  /api/environments/status         how many shared monsters have none yet
 *   POST /api/environments/ai             {n?}  Claude fills in the next n untagged monsters             (admin)
 *   GET  /api/images/queue                images waiting for approval                                   (admin)
 *   POST /api/images/review               {id, approve: bool, note?}                                    (admin)
 *   POST /api/images/remove               {key}  take a monster's image out of the collection          (admin)
 *   GET  /api/admin/hashes?kind=monster   key → [hash, retired, name] for every Artisanal Database record   (admin)
 *   POST /api/admin/imports               start an import: {label}                                      (admin)
 *   POST /api/admin/imports/{id}/batch    {monsters: {upsert: [...], retire: [keys]}, spells: {...}}   (admin)
 *   POST /api/admin/imports/{id}/finish                                                                (admin)
 *   GET  /api/admin/people                everyone with access, and invites not used yet                 (admin)
 *   POST /api/admin/invites               {name, role, user_id?} → a one-time invite link               (admin)
 *   POST /api/admin/invites/{id}/cancel                                                                (admin)
 *   POST /api/admin/users/{id}            {role?, disabled?}                                           (admin)
 *
 * Run locally:  php -S 127.0.0.1:8790 -t server/public server/public/index.php
 */
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/custom.php';
require __DIR__ . '/../lib/ai.php';
require __DIR__ . '/../lib/ai_image.php';
require __DIR__ . '/../lib/images.php';
require __DIR__ . '/../lib/environments.php';

// A "Proxy:" request header must never become a proxy for the server's own calls to Claude or OpenAI (httpoxy).
unset($_SERVER['HTTP_PROXY']);
putenv('HTTP_PROXY');

// Errors go to the log, never into a response (they can show file paths).
ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
if (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') {
    header('Strict-Transport-Security: max-age=31536000');
}
// A first sync is ~9 MB of JSON; gzip makes it ~2 MB.
if (str_contains((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') && !ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler');
}

function reply(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $msg, int $code = 400): never
{
    reply(['error' => $msg], $code);
}

/** The most a request body may be, after unzipping: a 24 MB file for Claude, base64-encoded, plus room. */
const MAX_BODY = 40 * 1024 * 1024;

function body(): array
{
    $raw = (string) file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
    if (strlen($raw) > MAX_BODY) {
        fail('That request is too big', 413);
    }
    if (($_SERVER['HTTP_CONTENT_ENCODING'] ?? '') === 'gzip') {
        // Unzip at most MAX_BODY bytes, so a small zipped request can't balloon into gigabytes in memory.
        $raw = @gzdecode($raw, MAX_BODY);
        if ($raw === false) {
            fail('That request is too big, or isn’t valid gzip', 413);
        }
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail('Expected a JSON body');
    }
    return $data;
}

function require_admin(array $user): void
{
    if ($user['role'] !== 'admin') {
        fail('Only an admin can do that', 403);
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$fullPath = '/' . trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
// Installed in a subfolder (https://example.com/library/api/...): only the part from /api on matters.
$path = preg_replace('~^.*?(?=/api(/|$))~', '', $fullPath);

/** This library's own address, for invite links: https://host[/subfolder] */
function library_base_url(string $fullPath): string
{
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    $prefix = preg_match('~^(.*?)/(api|invite)(/|$)~', $fullPath, $m) ? $m[1] : '';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $prefix;
}

// Someone opened an invite link in a browser: tell them where it goes. (Opening it doesn't use it up.)
if ($method === 'GET' && preg_match('~/invite/(emi_[0-9a-f]{32})$~', $fullPath)) {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
    $name = htmlspecialchars(library_config()['name'], ENT_QUOTES);
    echo <<<HTML
        <!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">
        <title>Invite to {$name}</title>
        <style>body{font:16px/1.5 system-ui,sans-serif;max-width:34em;margin:3em auto;padding:0 1em;color:#222}
        code{background:#f2eefb;padding:2px 5px;border-radius:4px}</style></head><body>
        <h1>You're invited to {$name}</h1>
        <p>This link is for <strong>Encounter Manager</strong>. Copy this page's address, then in Encounter Manager open
        <strong>⚙ Setup</strong> → <strong>Shared monster library</strong>, paste it into <em>Have an invite?</em> and click
        <strong>Join</strong>.</p>
        <p>The link works once and expires after a week.</p></body></html>
        HTML;
    exit;
}

try {
    if ($method === 'POST' && $path === '/api/redeem') {
        $code = (string) (body()['invite'] ?? '');
        if (!preg_match('~(emi_[0-9a-f]{32})~', $code, $m)) {
            fail('That doesn’t look like an invite. Paste the whole link you were sent.');
        }
        $r = redeem_invite($m[1]);
        reply(['key' => $r['key'], 'id' => $r['id'], 'name' => $r['name'], 'role' => $r['role'], 'library' => library_config()['name'],
            'url' => library_base_url($fullPath)]);
    }

    $user = user_for_key(request_key()) ?? fail('A valid library key is needed', 401);
    custom_clean_existing(); // once: take script-capable HTML out of custom monsters saved before 2.7.3

    if ($method === 'GET' && $path === '/api/me') {
        reply(['id' => $user['id'], 'name' => $user['name'], 'role' => $user['role'], 'library' => library_config()['name']]);
    }

    if ($method === 'GET' && $path === '/api/status') {
        $pdo = ldb();
        $count = fn($t) => $pdo->query("SELECT origin, retired, COUNT(*) n FROM $t GROUP BY origin, retired")->fetchAll();
        reply([
            'rev'         => current_rev(),
            'monsters'    => $count('monsters'),
            'spells'      => $count('spells'),
            'last_import' => $pdo->query('SELECT * FROM imports WHERE finished = 1 ORDER BY id DESC LIMIT 1')->fetch() ?: null,
        ]);
    }

    if ($method === 'GET' && $path === '/api/sync') {
        $since = max(0, (int) ($_GET['since'] ?? 0));
        $limit = min(2000, max(1, (int) ($_GET['limit'] ?? 500)));
        $pdo = ldb();
        $st = $pdo->prepare(
            "SELECT 'monster' AS kind, key, rev FROM monsters WHERE rev > :since
             UNION ALL SELECT 'spell', key, rev FROM spells WHERE rev > :since
             ORDER BY rev LIMIT :lim");
        $st->bindValue(':since', $since, PDO::PARAM_INT);
        $st->bindValue(':lim', $limit + 1, PDO::PARAM_INT);
        $st->execute();
        $refs = $st->fetchAll();
        $more = count($refs) > $limit;
        $refs = array_slice($refs, 0, $limit);

        $out = ['monsters' => [], 'spells' => []];
        foreach (['monster' => 'monsters', 'spell' => 'spells'] as $kind => $table) {
            $keys = array_column(array_filter($refs, fn($r) => $r['kind'] === $kind), 'key');
            foreach (array_chunk($keys, 500) as $chunk) {
                $q = $pdo->prepare("SELECT * FROM $table WHERE key IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
                $q->execute($chunk);
                foreach ($q as $row) {
                    unset($row['hash'], $row['created_at'], $row['form']);
                    // Someone else's private record: send only that it's gone (it may have been shared before).
                    if ($row['private'] && (int) $row['owner_id'] !== $user['id']) {
                        $row = ['key' => $row['key'], 'name' => '', 'rev' => $row['rev'], 'retired' => 1, 'private' => 1,
                            'origin' => $row['origin'], 'owner_id' => $row['owner_id']] + ($kind === 'spell' ? ['data' => '{}'] : []);
                    }
                    if ($kind === 'spell') {
                        $row['data'] = json_decode($row['data'], true);
                    }
                    $out[$table][] = $row;
                }
            }
        }
        $last = $refs ? (int) end($refs)['rev'] : $since;
        reply(['since' => $since, 'next' => $last, 'more' => $more, 'rev' => current_rev()] + $out);
    }

    // ---- Custom monsters (anyone with a key) ----
    if ($method === 'POST' && $path === '/api/monsters/parse') {
        $md = (string) (body()['markdown'] ?? '');
        reply(parse_monster_md(mb_substr($md, 0, CUSTOM_MAX_MD)));
    }

    if ($method === 'POST' && $path === '/api/monsters/save') {
        reply(['monster' => custom_save(body(), $user), 'rev' => current_rev()]);
    }

    if ($method === 'POST' && $path === '/api/monsters/retire') {
        custom_retire((string) (body()['key'] ?? ''), $user);
        reply(['ok' => true, 'rev' => current_rev()]);
    }

    if ($method === 'GET' && $path === '/api/monsters/get') {
        $row = custom_get((string) ($_GET['key'] ?? '')) ?? fail('That custom monster isn’t in the library', 404);
        if ($row['private'] && !custom_can_edit($row, $user)) {
            fail('That custom monster isn’t in the library', 404);
        }
        unset($row['hash']);
        $row['form'] = $row['form'] === null ? null : json_decode($row['form'], true);
        $row['can_edit'] = custom_can_edit($row, $user);
        $owner = ldb()->prepare('SELECT name FROM users WHERE id = ?');
        $owner->execute([$row['owner_id']]);
        $row['owner_name'] = $owner->fetchColumn() ?: null;
        reply(['monster' => $row]);
    }

    // ---- Monster art ----
    if ($method === 'POST' && $path === '/api/images/upload') {
        reply(['image' => img_upload(body(), $user)]);
    }

    if ($method === 'GET' && $path === '/api/images/sync') {
        reply(img_sync(max(0, (int) ($_GET['since'] ?? 0)), $user));
    }

    if ($method === 'GET' && $path === '/api/environments/sync') {
        reply(env_sync(max(0, (int) ($_GET['since'] ?? 0)), $user));
    }

    if ($method === 'POST' && $path === '/api/environments/set') {
        $b = body();
        reply(['env' => env_set((string) ($b['key'] ?? ''), (array) ($b['envs'] ?? []), $user)]);
    }

    if ($method === 'GET' && $path === '/api/environments/history') {
        reply(['history' => env_history((string) ($_GET['key'] ?? ''), $user)]);
    }

    if ($method === 'GET' && $path === '/api/environments/status') {
        reply(['untagged' => env_untagged_count(), 'ai' => ai_unavailable() === null]);
    }

    if ($method === 'POST' && $path === '/api/environments/ai') {
        require_admin($user);
        @set_time_limit(300);
        reply(env_ai_batch($user, (int) (body()['n'] ?? 25)));
    }

    if ($method === 'GET' && $path === '/api/images/file') {
        $file = img_file_for((int) ($_GET['id'] ?? 0), $user) ?? fail('No such image', 404);
        if (ob_get_level()) {
            ob_end_clean(); // no gzip: WebP is already compressed
        }
        header('Content-Type: image/webp');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: private, max-age=31536000, immutable'); // an id's file never changes
        readfile($file);
        exit;
    }

    if ($method === 'GET' && $path === '/api/images/queue') {
        require_admin($user);
        reply(['queue' => img_queue()]);
    }

    if ($method === 'POST' && $path === '/api/images/review') {
        require_admin($user);
        $b = body();
        $row = img_review((int) ($b['id'] ?? 0), !empty($b['approve']), (string) ($b['note'] ?? ''), $user);
        reply(['status' => $row['status'], 'queue' => img_queue(), 'rev' => current_rev()]);
    }

    if ($method === 'POST' && $path === '/api/images/remove') {
        require_admin($user);
        img_remove((string) (body()['key'] ?? ''), $user);
        reply(['ok' => true, 'rev' => current_rev()]);
    }

    // ---- Reading stat blocks with Claude (anyone with a key, within the daily limit) ----
    if ($method === 'GET' && $path === '/api/ai/status') {
        reply(ai_status($user) + ['images' => ai_image_status($user)]);
    }

    if ($method === 'POST' && $path === '/api/ai/image') {
        @set_time_limit(240);
        reply(ai_image_generate(body(), $user));
    }

    if ($method === 'POST' && $path === '/api/ai/extract') {
        @set_time_limit(300);
        reply(ai_extract(body(), $user));
    }

    if ($method === 'GET' && $path === '/api/admin/hashes') {
        require_admin($user);
        $kind = (string) ($_GET['kind'] ?? 'monster');
        $table = library_table($kind);
        $out = [];
        foreach (ldb()->query("SELECT key, hash, retired, name, source FROM $table WHERE origin = 'adb'") as $r) {
            $out[$r['key']] = [$r['hash'], (int) $r['retired'], "{$r['name']} ({$r['source']})"];
        }
        reply(['kind' => $kind, 'hashes' => (object) $out]);
    }

    if ($method === 'POST' && $path === '/api/admin/imports') {
        require_admin($user);
        $b = body();
        ldb()->prepare('INSERT INTO imports (label, user_id) VALUES (?, ?)')
            ->execute([mb_substr(trim((string) ($b['label'] ?? '')), 0, 200), $user['id']]);
        reply(['id' => (int) ldb()->lastInsertId()]);
    }

    if ($method === 'POST' && preg_match('~^/api/admin/imports/(\d+)/(batch|finish)$~', $path, $m)) {
        require_admin($user);
        $pdo = ldb();
        $st = $pdo->prepare('SELECT * FROM imports WHERE id = ?');
        $st->execute([(int) $m[1]]);
        $import = $st->fetch() ?: fail('No such import', 404);
        if ($import['finished']) {
            fail('That import is already finished');
        }
        if ($m[2] === 'finish') {
            $pdo->prepare('UPDATE imports SET finished = 1 WHERE id = ?')->execute([$import['id']]);
            $st->execute([$import['id']]);
            reply(['import' => $st->fetch(), 'rev' => current_rev()]);
        }

        $b = body();
        $who = ['origin' => 'adb', 'user_id' => $user['id'], 'import_id' => (int) $import['id']];
        $counts = ['added' => 0, 'changed' => 0, 'restored' => 0, 'same' => 0, 'retired' => 0];
        $pdo->beginTransaction();
        try {
            foreach (['monster' => 'monsters', 'spell' => 'spells'] as $kind => $group) {
                foreach ($b[$group]['upsert'] ?? [] as $r) {
                    if (!is_array($r) || trim((string) ($r['key'] ?? '')) === '' || trim((string) ($r['name'] ?? '')) === '') {
                        throw new RuntimeException("A $kind in the batch has no key or name");
                    }
                    $counts[library_upsert($kind, $r, $who)]++;
                }
                foreach ($b[$group]['retire'] ?? [] as $key) {
                    $counts['retired'] += library_retire($kind, (string) $key, $who) ? 1 : 0;
                }
            }
            $pdo->prepare('UPDATE imports SET added = added + ?, changed = changed + ?, restored = restored + ?, retired = retired + ? WHERE id = ?')
                ->execute([$counts['added'], $counts['changed'], $counts['restored'], $counts['retired'], $import['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        reply($counts + ['rev' => current_rev()]);
    }

    if ($method === 'GET' && $path === '/api/admin/people') {
        require_admin($user);
        reply(people() + ['me' => $user['id']]);
    }

    if ($method === 'POST' && $path === '/api/admin/invites') {
        require_admin($user);
        $b = body();
        $userId = isset($b['user_id']) ? (int) $b['user_id'] : null;
        $name = (string) ($b['name'] ?? '');
        $role = (string) ($b['role'] ?? 'member');
        if ($userId) { // a new key for someone who already has access (lost it, or a new computer)
            $st = ldb()->prepare('SELECT name, role FROM users WHERE id = ?');
            $st->execute([$userId]);
            $u = $st->fetch() ?: fail('No such person', 404);
            [$name, $role] = [$u['name'], $u['role']];
        }
        $inv = make_invite($name, $role, $user['id'], $userId);
        reply(['id' => $inv['id'], 'name' => $name, 'role' => $role, 'expires_at' => $inv['expires_at'],
            'link' => library_base_url($fullPath) . '/invite/' . $inv['code']]);
    }

    if ($method === 'POST' && preg_match('~^/api/admin/invites/(\d+)/cancel$~', $path, $m)) {
        require_admin($user);
        ldb()->prepare('UPDATE invites SET cancelled = 1 WHERE id = ? AND used_at IS NULL')->execute([(int) $m[1]]);
        reply(people() + ['me' => $user['id']]);
    }

    if ($method === 'POST' && preg_match('~^/api/admin/users/(\d+)$~', $path, $m)) {
        require_admin($user);
        $b = body();
        update_person((int) $m[1], array_intersect_key($b, ['role' => 1, 'disabled' => 1]), $user['id']);
        reply(people() + ['me' => $user['id']]);
    }

    fail('Not found', 404);
} catch (PDOException $e) {
    error_log('Library database error: ' . $e);
    fail('Something went wrong with the library database', 500);
} catch (RuntimeException | InvalidArgumentException $e) {
    fail($e->getMessage());
} catch (Throwable $e) {
    error_log('Library error: ' . $e);
    fail('Something went wrong on the library server', 500);
}
