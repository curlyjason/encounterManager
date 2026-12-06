<?php
declare(strict_types=1);

/**
 * The shared library: a server that holds one copy of the monsters and spells for everyone (see server/).
 * Set in Setup as config 'library' => ['url' => ..., 'key' => ...].
 *
 * This copy keeps its own local copy in data/library.sqlite and asks the server only for what changed
 * since the last sync, so search, stat blocks and spell hover boxes work offline and stay fast.
 * While a library is set up, it's where monsters and spells come from (lib/adb.php and lib/spells.php
 * read it); a local 5e Artisanal Database folder is then only used for links to its pages.
 */
require_once __DIR__ . '/notion.php'; // app_config()

const LIB_DB_FILE = __DIR__ . '/../data/library.sqlite';
const LIB_LOCK_FILE = __DIR__ . '/../data/library-sync.lock';
const LIB_AUTO_SYNC_AFTER = 1800; // seconds; the app syncs on opening if the last sync is older than this

final class LibraryError extends RuntimeException {}

function lib_config(): ?array
{
    $l = app_config()['library'] ?? null;
    return is_array($l) && !empty($l['url']) && !empty($l['key']) ? $l : null;
}

function lib_configured(): bool
{
    return lib_config() !== null;
}

function lib_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . LIB_DB_FILE, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS monsters (
            key       TEXT PRIMARY KEY,
            name      TEXT NOT NULL,
            source    TEXT NOT NULL DEFAULT '',
            cr        REAL NULL,
            ac        INTEGER NULL,
            hp        INTEGER NOT NULL DEFAULT 0,
            init      INTEGER NOT NULL DEFAULT 0,
            type      TEXT NOT NULL DEFAULT '',
            legendary INTEGER NOT NULL DEFAULT 0,
            markdown  TEXT NOT NULL DEFAULT '',
            origin    TEXT NOT NULL DEFAULT 'adb',
            owner_id  INTEGER NULL,
            private   INTEGER NOT NULL DEFAULT 0,
            rev       INTEGER NOT NULL,
            retired   INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NULL
        );
        CREATE TABLE IF NOT EXISTS spells (
            key       TEXT PRIMARY KEY,
            name      TEXT NOT NULL,
            source    TEXT NOT NULL DEFAULT '',
            level     INTEGER NOT NULL DEFAULT 0,
            data      TEXT NOT NULL DEFAULT '{}',
            origin    TEXT NOT NULL DEFAULT 'adb',
            owner_id  INTEGER NULL,
            private   INTEGER NOT NULL DEFAULT 0,
            rev       INTEGER NOT NULL,
            retired   INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NULL
        );
    SQL);
    // Monster art from the library (added after 2.4.0). One row per monster name key; files are fetched when shown.
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS images (
            key     TEXT PRIMARY KEY,
            id      INTEGER NOT NULL,
            name    TEXT NOT NULL DEFAULT '',
            credit  TEXT NOT NULL DEFAULT '',
            license TEXT NOT NULL DEFAULT '',
            source  TEXT NOT NULL DEFAULT '',
            added   TEXT NOT NULL DEFAULT '',
            hash    TEXT NOT NULL,
            rev     INTEGER NOT NULL
        );
    SQL);
    // Where monsters live (added in 2.7.0): one row per monster key, ids from the library's list.
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS envs (
            key    TEXT PRIMARY KEY,
            envs   TEXT NOT NULL DEFAULT '',
            source TEXT NOT NULL DEFAULT '',
            by     TEXT NULL,
            at     TEXT NULL,
            rev    INTEGER NOT NULL
        );
    SQL);
    return $pdo;
}

function lib_meta(string $key, ?string $default = null): ?string
{
    $st = lib_db()->prepare('SELECT value FROM meta WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string) $v;
}

function lib_set_meta(string $key, string $value): void
{
    lib_db()->prepare('INSERT INTO meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}

/**
 * One request to the library server. $cfg lets Setup try an address and key before saving them
 * (a $cfg without 'key' sends none, for redeeming an invite). $body makes it a POST.
 */
function lib_request(string $path, ?array $cfg = null, int $timeout = 60, ?array $body = null): array
{
    $cfg ??= lib_config() ?? throw new LibraryError('No library is set up');
    $url = rtrim((string) $cfg['url'], '/') . $path;
    $headers = ['Accept: application/json'];
    if (!empty($cfg['key'])) {
        $headers[] = 'Authorization: Bearer ' . $cfg['key'];
    }
    $ch = curl_init($url);
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_ENCODING       => '', // accept gzip
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new LibraryError("Couldn't reach the library ($err)");
    }
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        throw new LibraryError("The library's address doesn't answer like a library (HTTP $code)");
    }
    if ($code >= 400 || isset($data['error'])) {
        throw new LibraryError($code === 401 ? 'The library didn’t accept that key' : (string) ($data['error'] ?? "HTTP $code"));
    }
    return $data;
}

/**
 * Join a library with an invite link (https://library.example.com/invite/emi_…).
 * Returns ['url', 'key', 'name', 'role', 'library']; the key is only ever sent this once.
 */
function lib_redeem(string $invite): array
{
    $invite = trim($invite);
    if (!preg_match('~^(https?://.+?)/invite/(emi_[0-9a-f]{32})/?$~i', $invite, $m)) {
        throw new LibraryError('Paste the whole invite link you were sent (it starts with https:// and has /invite/ in it)');
    }
    $r = lib_request('/api/redeem', ['url' => $m[1]], 20, ['invite' => $m[2]]);
    if (empty($r['key'])) {
        throw new LibraryError('The library didn’t send a key back');
    }
    return ['url' => rtrim($m[1], '/'), 'key' => $r['key'], 'id' => $r['id'] ?? null, 'name' => $r['name'] ?? '',
        'role' => $r['role'] ?? 'member', 'library' => $r['library'] ?? ''];
}

/** Who a library address and key belong to: ['name', 'role', 'library']. Throws if they don't work. */
function lib_check(string $url, string $key): array
{
    $url = rtrim(trim($url), '/');
    if (!preg_match('~^https?://[^\s/]+~i', $url)) {
        throw new LibraryError('The library’s address should start with https://');
    }
    return lib_request('/api/me', ['url' => $url, 'key' => trim($key)], 15);
}

/**
 * Bring the local copy up to date. Returns ['monsters' => n, 'spells' => n, 'rev' => n, 'full' => bool]
 * (how many records changed). Only one sync runs at a time; a second one waits for the first.
 * $cfg: ['url', 'key'], when they aren't saved in the config yet.
 */
function lib_sync(?array $cfg = null): array
{
    // Setup passes the settings it just saved (app_config() still holds the ones read at the start).
    $cfg ??= lib_config() ?? throw new LibraryError('No library is set up');
    @set_time_limit(300);
    $lock = fopen(LIB_LOCK_FILE, 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
    }
    try {
        $pdo = lib_db();
        // A different library (or a new key, which may see different private monsters): start over.
        $who = rtrim($cfg['url'], '/') . '|' . substr(hash('sha256', $cfg['key']), 0, 16);
        $full = lib_meta('source') !== $who;
        if ($full) {
            $pdo->exec('DELETE FROM monsters; DELETE FROM spells; DELETE FROM images; DELETE FROM envs; DELETE FROM meta');
            lib_set_meta('source', $who);
        }
        $since = (int) lib_meta('rev', '0');
        $n = ['monsters' => 0, 'spells' => 0];
        $mCols = ['key', 'name', 'source', 'cr', 'ac', 'hp', 'init', 'type', 'legendary', 'markdown', 'origin', 'owner_id', 'private', 'rev', 'retired', 'updated_at'];
        $sCols = ['key', 'name', 'source', 'level', 'data', 'origin', 'owner_id', 'private', 'rev', 'retired', 'updated_at'];
        $upsert = fn(string $table, array $cols) => $pdo->prepare(
            "INSERT OR REPLACE INTO $table (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $putM = $upsert('monsters', $mCols);
        $putS = $upsert('spells', $sCols);
        do {
            $page = lib_request('/api/sync?since=' . $since . '&limit=1000', $cfg, 120);
            $pdo->beginTransaction();
            foreach ($page['monsters'] ?? [] as $r) {
                $putM->execute(array_map(fn($c) => $r[$c] ?? null, $mCols));
                $n['monsters']++;
            }
            foreach ($page['spells'] ?? [] as $r) {
                $r['data'] = json_encode($r['data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $putS->execute(array_map(fn($c) => $r[$c] ?? null, $sCols));
                $n['spells']++;
            }
            $since = (int) $page['next'];
            lib_set_meta('rev', (string) $since);
            $pdo->commit();
        } while (!empty($page['more']));
        try {
            $n['images'] = lib_sync_images($cfg);
        } catch (LibraryError) {
            $n['images'] = 0; // monsters and spells are in; images catch up next time
        }
        try {
            $n['envs'] = lib_sync_envs($cfg);
        } catch (LibraryError) {
            $n['envs'] = 0;
        }
        lib_set_meta('synced_at', (string) time());
        return $n + ['rev' => $since, 'full' => $full];
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/**
 * Bring the local list of library images up to date (it has its own rev cursor on the server). Also keeps
 * this person's own submissions that are waiting or were turned down, in meta 'img_mine'.
 * Returns how many changed; a library from before images (no /api/images) counts as none.
 */
function lib_sync_images(?array $cfg = null): int
{
    $cfg ??= lib_config() ?? throw new LibraryError('No library is set up');
    $pdo = lib_db();
    try {
        $page = lib_request('/api/images/sync?since=' . (int) lib_meta('img_rev', '0'), $cfg, 60);
    } catch (LibraryError $e) {
        if ($e->getMessage() === 'Not found') {
            return 0; // the library hasn't been updated for images yet
        }
        throw $e;
    }
    $put = $pdo->prepare('INSERT OR REPLACE INTO images (key, id, name, credit, license, source, added, hash, rev)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $del = $pdo->prepare('DELETE FROM images WHERE key = ?');
    $pdo->beginTransaction();
    foreach ($page['images'] ?? [] as $r) {
        if (!empty($r['removed'])) {
            $del->execute([$r['key']]);
        } else {
            $put->execute([$r['key'], (int) $r['id'], $r['name'] ?? '', $r['credit'] ?? '', $r['license'] ?? '', $r['source'] ?? '',
                $r['added'] ?? '', $r['hash'], (int) $r['rev']]);
        }
    }
    lib_set_meta('img_rev', (string) (int) $page['next']);
    lib_set_meta('img_mine', json_encode($page['mine'] ?? []));
    $pdo->commit();
    return count($page['images'] ?? []);
}

/**
 * Bring where monsters live up to date (its own rev cursor). Also keeps the library's list of environments in
 * meta 'env_list'. A library from before environments counts as none.
 */
function lib_sync_envs(?array $cfg = null): int
{
    $cfg ??= lib_config() ?? throw new LibraryError('No library is set up');
    $pdo = lib_db();
    $n = 0;
    do {
        try {
            $page = lib_request('/api/environments/sync?since=' . (int) lib_meta('env_rev', '0'), $cfg, 60);
        } catch (LibraryError $e) {
            if ($e->getMessage() === 'Not found') {
                return 0;
            }
            throw $e;
        }
        $put = $pdo->prepare('INSERT OR REPLACE INTO envs (key, envs, source, by, at, rev) VALUES (?, ?, ?, ?, ?, ?)');
        $pdo->beginTransaction();
        foreach ($page['envs'] ?? [] as $r) {
            $put->execute([$r['key'], implode(',', $r['envs'] ?? []), $r['source'] ?? '', $r['by'] ?? null, $r['at'] ?? null, (int) $r['rev']]);
            $n++;
        }
        lib_set_meta('env_rev', (string) (int) $page['next']);
        lib_set_meta('env_list', json_encode($page['list'] ?? []));
        $pdo->commit();
    } while (!empty($page['more']));
    return $n;
}

/** Save a change locally right after the library accepted it, so the page shows it without a full sync. */
function lib_put_env(array $r): void
{
    lib_db()->prepare('INSERT OR REPLACE INTO envs (key, envs, source, by, at, rev) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$r['key'], implode(',', $r['envs'] ?? []), $r['source'] ?? '', $r['by'] ?? null, $r['at'] ?? null, (int) $r['rev']]);
}

/** The library's images, key => row. */
function lib_images(): array
{
    $out = [];
    foreach (lib_db()->query('SELECT * FROM images') as $r) {
        $out[$r['key']] = $r;
    }
    return $out;
}

/** A file from the library (an image), as bytes. */
function lib_fetch_raw(string $path, int $timeout = 30): string
{
    $cfg = lib_config() ?? throw new LibraryError('No library is set up');
    $ch = curl_init(rtrim((string) $cfg['url'], '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $cfg['key']],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || $code !== 200) {
        throw new LibraryError("Couldn't get that from the library (HTTP $code)");
    }
    return (string) $raw;
}

/** For Setup and the app: is it set up, when did it last sync, how much is here. Never includes the key. */
function lib_status(?array $cfg = null): array
{
    $cfg ??= lib_config();
    if (!$cfg) {
        return ['configured' => false];
    }
    $pdo = lib_db();
    $synced = lib_meta('synced_at');
    return [
        'configured' => true,
        'url'        => $cfg['url'],
        'user'       => $cfg['user'] ?? null,
        'role'       => $cfg['role'] ?? null,
        'user_id'    => isset($cfg['user_id']) ? (int) $cfg['user_id'] : null,
        'synced_at'  => $synced === null ? null : (int) $synced,
        'stale'      => $synced === null || time() - (int) $synced > LIB_AUTO_SYNC_AFTER,
        'monsters'   => (int) $pdo->query('SELECT COUNT(*) FROM monsters WHERE retired = 0')->fetchColumn(),
        'spells'     => (int) $pdo->query('SELECT COUNT(*) FROM spells WHERE retired = 0')->fetchColumn(),
        'custom'     => (int) $pdo->query("SELECT COUNT(*) FROM monsters WHERE retired = 0 AND (origin = 'custom' OR key LIKE 'custom/%')")->fetchColumn(),
    ];
}

/** Is this a monster made by someone rather than from a book? Custom-folder ones from the 5eADB count too. */
function lib_is_custom(array $r): bool
{
    return $r['origin'] === 'custom' || str_starts_with((string) $r['key'], 'custom/');
}

/** Monsters in the shape adb_monsters() returns. Retired ones only when asked (for old encounters' stat blocks). */
function lib_monsters(bool $withRetired = false): array
{
    static $memo = [];
    if (isset($memo[$withRetired])) {
        return $memo[$withRetired];
    }
    $adb = app_config()['adb'] ?? null;
    $base = is_array($adb) && !empty($adb['path']) ? (rtrim((string) ($adb['url'] ?? ''), '/') ?: 'adb.php') : null;
    $out = [];
    $cfg = lib_config();
    $me = isset($cfg['user_id']) ? (int) $cfg['user_id'] : null;
    $admin = ($cfg['role'] ?? '') === 'admin';
    $rows = lib_db()->query('SELECT key, name, source, cr, ac, hp, init, type, legendary, origin, owner_id, private, retired FROM monsters'
        . ($withRetired ? '' : ' WHERE retired = 0') . ' ORDER BY name');
    foreach ($rows as $r) {
        $custom = lib_is_custom($r);
        $out[] = [
            'name'      => $r['name'],
            'cr'        => $r['cr'] === null ? null : (float) $r['cr'],
            'ac'        => $r['ac'] === null ? null : (int) $r['ac'],
            'hp'        => (int) $r['hp'],
            'init'      => (int) $r['init'],
            'type'      => $r['type'],
            'source'    => $r['source'] . ($custom ? ' (custom)' : ''),
            // A link to the 5eADB's own page only works with a local copy of it, and only for its own monsters.
            'link'      => $base !== null && $r['origin'] === 'adb' ? $base . '/monsters/' . $r['key'] : '',
            'ref'       => 'adb:' . $r['key'],
            'legendary' => (bool) $r['legendary'],
            'retired'   => (bool) $r['retired'],
        ] + ($r['origin'] === 'custom' ? ['custom' => [
            'key'      => $r['key'],
            'private'  => (bool) $r['private'],
            'mine'     => $me !== null && (int) $r['owner_id'] === $me,
            'editable' => $admin || ($me !== null && (int) $r['owner_id'] === $me),
        ]] : []);
    }
    return $memo[$withRetired] = $out;
}

/** The stat block Markdown for a key, or null. */
function lib_markdown(string $key): ?string
{
    $st = lib_db()->prepare('SELECT markdown FROM monsters WHERE key = ?');
    $st->execute([$key]);
    $md = $st->fetchColumn();
    return $md === false ? null : (string) $md;
}

/** Spells in the shape adb_spells() returns: [normalized name => [version, …]]. */
function lib_spells(callable $norm): array
{
    $out = [];
    foreach (lib_db()->query('SELECT key, name, source, level, data, origin FROM spells WHERE retired = 0') as $r) {
        $d = json_decode($r['data'], true) ?: [];
        $custom = lib_is_custom($r);
        $out[$norm($r['name'])][] = [
            'name'          => $r['name'],
            'source'        => $custom ? 'Custom' : $r['source'],
            'level'         => (int) $r['level'],
            'school'        => (string) ($d['school'] ?? ''),
            'casting_time'  => (string) ($d['casting_time'] ?? ''),
            'range'         => (string) ($d['range'] ?? ''),
            'components'    => (string) ($d['components'] ?? ''),
            'material'      => (string) ($d['material'] ?? ''),
            'duration'      => (string) ($d['duration'] ?? ''),
            'concentration' => (bool) ($d['concentration'] ?? false),
            'ritual'        => (bool) ($d['ritual'] ?? false),
            'classes'       => (string) ($d['classes'] ?? ''),
            'desc'          => (string) ($d['desc'] ?? ''),
            'higher_level'  => (string) ($d['higher_level'] ?? ''),
        ] + (!empty($d['markdown_only']) ? ['markdown_only' => true] : []);
    }
    return $out;
}
