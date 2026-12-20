<?php
declare(strict_types=1);

/**
 * Monster art in the library. One image per monster name (the same key the app uses: "adult-red-dragon"),
 * stored as the 512 px WebP the app already made, in <data_dir>/images/<id>.webp.
 *
 * Anyone can send one in. An admin's goes straight into the collection; a member's waits for an admin to
 * approve it. Approving replaces that monster's current image (the old one is kept, status 'replaced').
 * Copies of the app pick up approved images with /api/images/sync, which has its own rev cursor so copies
 * that knew nothing about images still get all of them the first time they ask.
 *
 * Statuses: pending → approved | rejected | withdrawn (the same person sent a newer one);
 *           approved → replaced (a newer image was approved) | removed (an admin took it out).
 */
require_once __DIR__ . '/db.php';

const IMG_MAX_BYTES = 400 * 1024;
const IMG_MAX_SIDE_SERVER = 1024;
const IMG_MAX_PENDING = 25; // images one member can have waiting for approval at once (keeps the disk from filling)
// Only shareable licenses reach the library; "personal use only" art stays on people's own computers.
const IMG_SHARE_LICENSES = ['own' => false, 'cc0' => false, 'cc-by' => true, 'cc-by-sa' => true, 'ai' => false]; // => needs a credit

function img_dir(): string
{
    $dir = library_config()['data_dir'] . '/images';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('The library can’t store images (its data folder isn’t writable)');
    }
    return $dir;
}

function img_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    ldb()->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS images (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            key         TEXT    NOT NULL,             -- monster name key, e.g. "adult-red-dragon"
            name        TEXT    NOT NULL DEFAULT '',
            credit      TEXT    NOT NULL DEFAULT '',
            license     TEXT    NOT NULL,
            source      TEXT    NOT NULL DEFAULT '',
            added       TEXT    NOT NULL DEFAULT '',  -- YYYY-MM-DD the art was first added (kept when moved here)
            hash        TEXT    NOT NULL,             -- sha256 of the file
            bytes       INTEGER NOT NULL DEFAULT 0,
            width       INTEGER NOT NULL DEFAULT 0,
            height      INTEGER NOT NULL DEFAULT 0,
            status      TEXT    NOT NULL DEFAULT 'pending',
            user_id     INTEGER NULL REFERENCES users(id),
            reviewed_by INTEGER NULL REFERENCES users(id),
            reviewed_at TEXT    NULL,
            note        TEXT    NOT NULL DEFAULT '',  -- why it was turned down
            rev         INTEGER NOT NULL DEFAULT 0,   -- set whenever the approved image for its key changes
            created_at  TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS images_key ON images(key, status);
        CREATE INDEX IF NOT EXISTS images_rev ON images(rev);
    SQL);
    $done = true;
}

function img_valid_key(string $key): bool
{
    return (bool) preg_match('~^[a-z0-9]+(-[a-z0-9]+)*$~', $key) && strlen($key) <= 80;
}

function img_row(int $id): ?array
{
    img_tables();
    $st = ldb()->prepare('SELECT * FROM images WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** What copies of the app need about an image. */
function img_public(array $r): array
{
    return [
        'id' => (int) $r['id'], 'key' => $r['key'], 'name' => $r['name'], 'credit' => $r['credit'], 'license' => $r['license'],
        'source' => $r['source'], 'added' => $r['added'], 'hash' => $r['hash'], 'rev' => (int) $r['rev'],
    ];
}

/**
 * Store an image someone sent. $in: key, name, license, credit, source, added, data (base64 WebP).
 * Admins' images are approved straight away. Returns the row (public fields + status).
 */
function img_upload(array $in, array $user): array
{
    img_tables();
    $key = (string) ($in['key'] ?? '');
    if (!img_valid_key($key)) {
        throw new RuntimeException('That isn’t a monster image key');
    }
    $license = (string) ($in['license'] ?? '');
    if (!array_key_exists($license, IMG_SHARE_LICENSES)) {
        throw new RuntimeException('Only art you can share goes in the library (your own, CC0, CC BY, CC BY-SA or AI-generated)');
    }
    $credit = trim(mb_substr((string) ($in['credit'] ?? ''), 0, 200));
    if (IMG_SHARE_LICENSES[$license] && $credit === '') {
        throw new RuntimeException('This license needs a credit: who made the image?');
    }
    $source = trim(mb_substr((string) ($in['source'] ?? ''), 0, 500));
    if ($source !== '' && !preg_match('~^https?://~i', $source)) {
        $source = '';
    }
    $bytes = base64_decode((string) ($in['data'] ?? ''), true);
    if ($bytes === false || $bytes === '') {
        throw new RuntimeException('The image didn’t arrive');
    }
    if (strlen($bytes) > IMG_MAX_BYTES) {
        throw new RuntimeException('That image file is too big for the library');
    }
    $info = @getimagesizefromstring($bytes);
    if (!$info || ($info['mime'] ?? '') !== 'image/webp' || $info[0] < 16 || $info[1] < 16
        || max($info[0], $info[1]) > IMG_MAX_SIDE_SERVER) {
        throw new RuntimeException('The library takes the WebP images Encounter Manager makes (at most 1024 px)');
    }
    $added = preg_match('~^\d{4}-\d{2}-\d{2}$~', (string) ($in['added'] ?? '')) ? $in['added'] : gmdate('Y-m-d');
    $approve = $user['role'] === 'admin';
    $hash = hash('sha256', $bytes);

    $pdo = ldb();
    $pdo->beginTransaction();
    try {
        // A newer one from the same person replaces their earlier one that's still waiting.
        $pdo->prepare("UPDATE images SET status = 'withdrawn' WHERE key = ? AND user_id = ? AND status = 'pending'")
            ->execute([$key, $user['id']]);
        if (!$approve) {
            $n = $pdo->prepare("SELECT COUNT(*) FROM images WHERE user_id = ? AND status = 'pending'");
            $n->execute([$user['id']]);
            if ((int) $n->fetchColumn() >= IMG_MAX_PENDING) {
                throw new RuntimeException('You have ' . IMG_MAX_PENDING . ' images waiting for approval. Wait for an admin to look at those first.');
            }
        }
        $pdo->prepare('INSERT INTO images (key, name, credit, license, source, added, hash, bytes, width, height, status, user_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$key, trim(mb_substr((string) ($in['name'] ?? $key), 0, 120)), $credit, $license, $source, $added, $hash,
                strlen($bytes), $info[0], $info[1], 'pending', $user['id']]);
        $id = (int) $pdo->lastInsertId();
        if (file_put_contents(img_dir() . "/$id.webp", $bytes) === false) {
            throw new RuntimeException('The library couldn’t save the image file');
        }
        if ($approve) {
            img_set_approved($id, $user['id']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        if (isset($id)) {
            @unlink(img_dir() . "/$id.webp");
        }
        throw $e;
    }
    $row = img_row($id);
    return img_public($row) + ['status' => $row['status']];
}

/** Make an image its monster's approved one. Call inside a transaction. */
function img_set_approved(int $id, int $by): void
{
    $pdo = ldb();
    $row = img_row($id) ?? throw new RuntimeException('That image isn’t in the library');
    $rev = next_rev();
    $pdo->prepare("UPDATE images SET status = 'replaced', rev = ? WHERE key = ? AND status = 'approved' AND id <> ?")
        ->execute([$rev, $row['key'], $id]);
    $pdo->prepare("UPDATE images SET status = 'approved', rev = ?, reviewed_by = ?, reviewed_at = datetime('now'), note = '' WHERE id = ?")
        ->execute([$rev, $by, $id]);
}

function img_review(int $id, bool $approve, string $note, array $admin): array
{
    $row = img_row($id) ?? throw new RuntimeException('That image isn’t in the library');
    if ($row['status'] !== 'pending') {
        throw new RuntimeException('That image isn’t waiting for approval anymore');
    }
    $pdo = ldb();
    $pdo->beginTransaction();
    try {
        if ($approve) {
            img_set_approved($id, $admin['id']);
        } else {
            $pdo->prepare("UPDATE images SET status = 'rejected', reviewed_by = ?, reviewed_at = datetime('now'), note = ? WHERE id = ?")
                ->execute([$admin['id'], trim(mb_substr($note, 0, 300)), $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return img_row($id);
}

/** Take a monster's image out of the collection (admins). Its file and history stay. */
function img_remove(string $key, array $admin): void
{
    img_tables();
    $pdo = ldb();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("UPDATE images SET status = 'removed', rev = ?, reviewed_by = ?, reviewed_at = datetime('now')
            WHERE key = ? AND status = 'approved'");
        $st->execute([next_rev(), $admin['id'], $key]);
        if (!$st->rowCount()) {
            throw new RuntimeException('That monster has no image in the library');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Changes since rev $since: each monster key whose image changed, with its approved image now, or
 * ['key', 'removed' => true]. Also the asking person's own submissions that aren't approved (so their
 * copy can show "waiting" or "turned down").
 */
function img_sync(int $since, array $user): array
{
    img_tables();
    $pdo = ldb();
    $st = $pdo->prepare("SELECT key, MAX(rev) rev FROM images WHERE rev > ? AND status IN ('approved', 'replaced', 'removed')
        GROUP BY key ORDER BY rev");
    $st->execute([$since]);
    $changed = $st->fetchAll();
    $images = [];
    $next = $since;
    $cur = $pdo->prepare("SELECT * FROM images WHERE key = ? AND status = 'approved'");
    foreach ($changed as $c) {
        $cur->execute([$c['key']]);
        $row = $cur->fetch();
        $images[] = $row ? img_public($row) : ['key' => $c['key'], 'removed' => true, 'rev' => (int) $c['rev']];
        $next = max($next, (int) $c['rev']);
    }
    $mine = $pdo->prepare("SELECT id, key, name, status, note, hash, created_at, reviewed_at FROM images
        WHERE user_id = ? AND status IN ('pending', 'rejected') ORDER BY id DESC LIMIT 200");
    $mine->execute([$user['id']]);
    return ['since' => $since, 'next' => $next, 'images' => $images, 'mine' => $mine->fetchAll()];
}

/** Waiting for approval, oldest first (admins). */
function img_queue(): array
{
    img_tables();
    return ldb()->query("SELECT i.id, i.key, i.name, i.credit, i.license, i.source, i.added, i.hash, i.width, i.height, i.bytes,
            i.created_at, u.name AS sent_by,
            (SELECT a.id FROM images a WHERE a.key = i.key AND a.status = 'approved') AS replaces
        FROM images i LEFT JOIN users u ON u.id = i.user_id WHERE i.status = 'pending' ORDER BY i.id")->fetchAll();
}

/** The file for an image, if this person may see it: approved ones for anyone, others for their sender and admins. */
function img_file_for(int $id, array $user): ?string
{
    $row = img_row($id);
    if (!$row) {
        return null;
    }
    $mayView = in_array($row['status'], ['approved', 'replaced', 'removed'], true)
        || $user['role'] === 'admin' || (int) $row['user_id'] === $user['id'];
    $file = img_dir() . "/$id.webp";
    return $mayView && is_file($file) ? $file : null;
}
