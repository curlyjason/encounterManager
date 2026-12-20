<?php
declare(strict_types=1);

/**
 * The shared library's database (SQLite): monsters, spells, their history, imports and users.
 *
 * Every change to a monster or spell gets the next number from one counter ("rev"). Copies of the app
 * remember the last rev they saw and ask for everything newer, so syncing only sends what changed.
 * Nothing is ever deleted: a monster that leaves the Artisanal Database is marked retired, so encounters
 * that use it can still show its stat block.
 */

function library_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/../config.php';
        $cfg = (is_file($file) ? require $file : []) + [
            'data_dir' => getenv('LIBRARY_DATA_DIR') ?: __DIR__ . '/../data',
            'name'     => 'Encounter Manager Library',
        ];
    }
    return $cfg;
}

function ldb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dir = library_config()['data_dir'];
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $pdo = new PDO('sqlite:' . $dir . '/library.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // Wait for a busy database first, so the pragmas and table checks below wait too instead of failing.
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    if ($pdo->query('PRAGMA journal_mode')->fetchColumn() !== 'wal') {
        $pdo->exec('PRAGMA journal_mode = WAL'); // once; it sticks to the database file
    }

    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
        INSERT OR IGNORE INTO meta (key, value) VALUES ('rev', '0');

        CREATE TABLE IF NOT EXISTS users (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT    NOT NULL,
            role       TEXT    NOT NULL DEFAULT 'member',  -- admin | member
            key_hash   TEXT    NOT NULL UNIQUE,
            disabled   INTEGER NOT NULL DEFAULT 0,
            created_at TEXT    NOT NULL DEFAULT (datetime('now')),
            last_seen  TEXT    NULL
        );

        -- One-time invites: an admin makes one, the person pastes it into their app, which trades it for a key.
        -- user_id set = a new key for an existing person (their old key stops working when it's used).
        CREATE TABLE IF NOT EXISTS invites (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            code_hash  TEXT    NOT NULL UNIQUE,
            name       TEXT    NOT NULL,
            role       TEXT    NOT NULL DEFAULT 'member',
            user_id    INTEGER NULL REFERENCES users(id),
            created_by INTEGER NULL REFERENCES users(id),
            created_at TEXT    NOT NULL DEFAULT (datetime('now')),
            expires_at TEXT    NOT NULL,
            used_at    TEXT    NULL,
            used_by    INTEGER NULL REFERENCES users(id),
            cancelled  INTEGER NOT NULL DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS imports (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            label      TEXT    NOT NULL DEFAULT '',
            user_id    INTEGER NULL REFERENCES users(id),
            added      INTEGER NOT NULL DEFAULT 0,
            changed    INTEGER NOT NULL DEFAULT 0,
            retired    INTEGER NOT NULL DEFAULT 0,
            restored   INTEGER NOT NULL DEFAULT 0,
            finished   INTEGER NOT NULL DEFAULT 0,
            created_at TEXT    NOT NULL DEFAULT (datetime('now'))
        );

        -- key: for Artisanal Database monsters, the stat block's path in the database
        -- ("html/5.2_srd_(2025_mm)/lich_mm_2024.html"), the same ref encounters already store after "adb:".
        CREATE TABLE IF NOT EXISTS monsters (
            key        TEXT    PRIMARY KEY,
            name       TEXT    NOT NULL,
            source     TEXT    NOT NULL DEFAULT '',
            cr         REAL    NULL,
            ac         INTEGER NULL,
            hp         INTEGER NOT NULL DEFAULT 0,
            init       INTEGER NOT NULL DEFAULT 0,
            type       TEXT    NOT NULL DEFAULT '',
            legendary  INTEGER NOT NULL DEFAULT 0,
            markdown   TEXT    NOT NULL DEFAULT '',
            origin     TEXT    NOT NULL DEFAULT 'adb',     -- adb | custom
            owner_id   INTEGER NULL REFERENCES users(id),
            private    INTEGER NOT NULL DEFAULT 0,
            hash       TEXT    NOT NULL,
            rev        INTEGER NOT NULL,
            retired    INTEGER NOT NULL DEFAULT 0,
            created_at TEXT    NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS monsters_rev ON monsters(rev);

        -- key: "<book slug>/<spell slug>" for Artisanal Database spells, e.g. "srd-2024/fireball".
        -- data: the spell's fields as JSON (level, school, casting time, range, description, …).
        CREATE TABLE IF NOT EXISTS spells (
            key        TEXT    PRIMARY KEY,
            name       TEXT    NOT NULL,
            source     TEXT    NOT NULL DEFAULT '',
            level      INTEGER NOT NULL DEFAULT 0,
            data       TEXT    NOT NULL DEFAULT '{}',
            origin     TEXT    NOT NULL DEFAULT 'adb',
            owner_id   INTEGER NULL REFERENCES users(id),
            private    INTEGER NOT NULL DEFAULT 0,
            hash       TEXT    NOT NULL,
            rev        INTEGER NOT NULL,
            retired    INTEGER NOT NULL DEFAULT 0,
            created_at TEXT    NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS spells_rev ON spells(rev);

        -- The previous version of a monster or spell, saved every time one changes.
        CREATE TABLE IF NOT EXISTS history (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            kind       TEXT    NOT NULL,   -- monster | spell
            key        TEXT    NOT NULL,
            rev        INTEGER NOT NULL,   -- the rev that version had
            data       TEXT    NOT NULL,   -- the whole row, as JSON
            user_id    INTEGER NULL,
            import_id  INTEGER NULL,
            changed_at TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS history_key ON history(kind, key);
    SQL);
    // Custom monsters made with the form keep its answers, so editing reopens the form. (Added after 1.0.)
    $cols = array_column($pdo->query('PRAGMA table_info(monsters)')->fetchAll(), 'name');
    if (!in_array('form', $cols, true)) {
        $pdo->exec('ALTER TABLE monsters ADD COLUMN form TEXT NULL');
    }
    return $pdo;
}

/** The next rev number. Call inside a transaction. */
function next_rev(): int
{
    $pdo = ldb();
    $pdo->exec("UPDATE meta SET value = CAST(value AS INTEGER) + 1 WHERE key = 'rev'");
    return (int) $pdo->query("SELECT value FROM meta WHERE key = 'rev'")->fetchColumn();
}

function current_rev(): int
{
    return (int) ldb()->query("SELECT value FROM meta WHERE key = 'rev'")->fetchColumn();
}

/** Columns each kind stores, besides key, origin/owner/private, hash, rev, retired and the dates. */
const LIBRARY_FIELDS = [
    'monster' => ['name', 'source', 'cr', 'ac', 'hp', 'init', 'type', 'legendary', 'markdown'],
    'spell'   => ['name', 'source', 'level', 'data'],
];

function library_table(string $kind): string
{
    return match ($kind) {
        'monster' => 'monsters',
        'spell'   => 'spells',
        default   => throw new InvalidArgumentException("Unknown kind $kind"),
    };
}

/** A stable fingerprint of a record's content, used to tell whether an import changes it. */
function record_hash(string $kind, array $r): string
{
    $vals = [];
    foreach (LIBRARY_FIELDS[$kind] as $f) {
        $v = $r[$f] ?? null;
        $vals[$f] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $v;
    }
    // Numbers as strings so 3 and 3.0 hash the same.
    return sha1(json_encode(array_map(fn($v) => $v === null ? null : (string) $v, $vals), JSON_UNESCAPED_UNICODE));
}

/**
 * Insert or update one record. Keeps the previous version in history.
 * Returns 'added', 'changed', 'restored' (was retired) or 'same'.
 */
function library_upsert(string $kind, array $r, array $who): string
{
    $pdo = ldb();
    $table = library_table($kind);
    if ($kind === 'spell' && is_array($r['data'] ?? null)) {
        $r['data'] = json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $hash = record_hash($kind, $r);
    $st = $pdo->prepare("SELECT * FROM $table WHERE key = ?");
    $st->execute([$r['key']]);
    $old = $st->fetch() ?: null;

    if ($old && $old['hash'] === $hash && !$old['retired']) {
        return 'same';
    }
    if ($old && ($who['origin'] ?? 'adb') !== $old['origin']) {
        throw new RuntimeException("“{$r['key']}” belongs to a different source ({$old['origin']})");
    }
    $rev = next_rev();
    $fields = LIBRARY_FIELDS[$kind];
    $vals = array_map(fn($f) => is_bool($r[$f] ?? null) ? (int) $r[$f] : ($r[$f] ?? null), $fields);

    if ($old) {
        $pdo->prepare('INSERT INTO history (kind, key, rev, data, user_id, import_id) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$kind, $r['key'], $old['rev'], json_encode($old, JSON_UNESCAPED_UNICODE),
                $who['user_id'] ?? null, $who['import_id'] ?? null]);
        $set = implode(', ', array_map(fn($f) => "$f = ?", $fields));
        $pdo->prepare("UPDATE $table SET $set, hash = ?, rev = ?, retired = 0, updated_at = datetime('now') WHERE key = ?")
            ->execute([...$vals, $hash, $rev, $r['key']]);
        return $old['retired'] ? 'restored' : 'changed';
    }
    $cols = implode(', ', $fields);
    $qs = implode(', ', array_fill(0, count($fields), '?'));
    $pdo->prepare("INSERT INTO $table (key, $cols, origin, owner_id, private, hash, rev) VALUES (?, $qs, ?, ?, ?, ?, ?)")
        ->execute([$r['key'], ...$vals, $who['origin'] ?? 'adb', $who['owner_id'] ?? null, (int) ($r['private'] ?? 0), $hash, $rev]);
    return 'added';
}

/** Mark a record retired (it left the Artisanal Database). Returns true if it changed. */
function library_retire(string $kind, string $key, array $who): bool
{
    $pdo = ldb();
    $table = library_table($kind);
    $st = $pdo->prepare("SELECT origin, retired FROM $table WHERE key = ?");
    $st->execute([$key]);
    $row = $st->fetch();
    if (!$row || $row['retired'] || $row['origin'] !== ($who['origin'] ?? 'adb')) {
        return false;
    }
    $pdo->prepare("UPDATE $table SET retired = 1, rev = ?, updated_at = datetime('now') WHERE key = ?")
        ->execute([next_rev(), $key]);
    return true;
}
