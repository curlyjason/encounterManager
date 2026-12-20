<?php
declare(strict_types=1);

/**
 * Library keys. Each person gets their own key (shown once, when it's made); only its SHA-256 is stored.
 * Copies of the app send it as "Authorization: Bearer <key>".
 */
require_once __DIR__ . '/db.php';

const KEY_PREFIX = 'eml_';

function make_user(string $name, string $role = 'member'): array
{
    if (!in_array($role, ['admin', 'member'], true)) {
        throw new InvalidArgumentException('Role must be admin or member');
    }
    $key = KEY_PREFIX . bin2hex(random_bytes(20));
    ldb()->prepare('INSERT INTO users (name, role, key_hash) VALUES (?, ?, ?)')
        ->execute([trim($name), $role, hash('sha256', $key)]);
    return ['id' => (int) ldb()->lastInsertId(), 'name' => trim($name), 'role' => $role, 'key' => $key];
}

/** A new key for an existing user; the old one stops working. */
function reset_user_key(int $id): string
{
    $key = KEY_PREFIX . bin2hex(random_bytes(20));
    ldb()->prepare('UPDATE users SET key_hash = ? WHERE id = ?')->execute([hash('sha256', $key), $id]);
    return $key;
}

function user_for_key(string $key): ?array
{
    if (!str_starts_with($key, KEY_PREFIX)) {
        return null;
    }
    $st = ldb()->prepare("SELECT id, name, role, last_seen < datetime('now', '-5 minutes') OR last_seen IS NULL AS stale
        FROM users WHERE key_hash = ? AND disabled = 0");
    $st->execute([hash('sha256', $key)]);
    $u = $st->fetch() ?: null;
    if ($u) {
        // At most every 5 minutes: a write on every request makes bursts of requests lock the database.
        if ($u['stale']) {
            ldb()->prepare("UPDATE users SET last_seen = datetime('now') WHERE id = ?")->execute([$u['id']]);
        }
        unset($u['stale']);
        $u['id'] = (int) $u['id'];
    }
    return $u;
}

/** The key from the request's Authorization header (some hosts hide it; X-Library-Key is the fallback). */
function request_key(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $h = $v;
            }
        }
    }
    if (preg_match('~^Bearer\s+(\S+)$~i', trim((string) $h), $m)) {
        return $m[1];
    }
    return trim((string) ($_SERVER['HTTP_X_LIBRARY_KEY'] ?? ''));
}

// ---------------------------------------------------------------------------
// Invites
// ---------------------------------------------------------------------------

const INVITE_PREFIX = 'emi_';
const INVITE_DAYS = 7;

/**
 * A one-time invite. Returns ['id', 'code', 'expires_at']; the code is shown only now.
 * $userId: make it a new key for that existing person instead of a new person.
 */
function make_invite(string $name, string $role, ?int $createdBy, ?int $userId = null): array
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 60) {
        throw new InvalidArgumentException('Give the person a name (up to 60 characters)');
    }
    if (!in_array($role, ['admin', 'member'], true)) {
        throw new InvalidArgumentException('Role must be admin or member');
    }
    $code = INVITE_PREFIX . bin2hex(random_bytes(16));
    $expires = gmdate('Y-m-d H:i:s', time() + INVITE_DAYS * 86400);
    ldb()->prepare('INSERT INTO invites (code_hash, name, role, user_id, created_by, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([hash('sha256', $code), $name, $role, $userId, $createdBy, $expires]);
    return ['id' => (int) ldb()->lastInsertId(), 'code' => $code, 'expires_at' => $expires];
}

/**
 * Trade an invite for a key. Returns ['key', 'name', 'role'] (the key is shown only now).
 * Throws with a message meant for the person if the invite can't be used.
 */
function redeem_invite(string $code): array
{
    $pdo = ldb();
    $pdo->exec('BEGIN IMMEDIATE'); // two apps redeeming the same invite at once: only one wins
    try {
        $st = $pdo->prepare('SELECT * FROM invites WHERE code_hash = ?');
        $st->execute([hash('sha256', trim($code))]);
        $inv = $st->fetch();
        if (!$inv || $inv['cancelled']) {
            throw new RuntimeException('That invite isn’t valid. Ask for a new one.');
        }
        if ($inv['used_at']) {
            throw new RuntimeException('That invite has already been used. Ask for a new one.');
        }
        if ($inv['expires_at'] < gmdate('Y-m-d H:i:s')) {
            throw new RuntimeException('That invite has expired. Ask for a new one.');
        }
        $key = KEY_PREFIX . bin2hex(random_bytes(20));
        if ($inv['user_id']) {
            $pdo->prepare('UPDATE users SET key_hash = ?, disabled = 0 WHERE id = ?')->execute([hash('sha256', $key), $inv['user_id']]);
            $userId = (int) $inv['user_id'];
            $u = $pdo->prepare('SELECT name, role FROM users WHERE id = ?');
            $u->execute([$userId]);
            $user = $u->fetch() ?: throw new RuntimeException('That person no longer exists. Ask for a new invite.');
        } else {
            $pdo->prepare('INSERT INTO users (name, role, key_hash) VALUES (?, ?, ?)')->execute([$inv['name'], $inv['role'], hash('sha256', $key)]);
            $userId = (int) $pdo->lastInsertId();
            $user = ['name' => $inv['name'], 'role' => $inv['role']];
        }
        $pdo->prepare("UPDATE invites SET used_at = datetime('now'), used_by = ? WHERE id = ?")->execute([$userId, $inv['id']]);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
    return ['key' => $key, 'id' => $userId, 'name' => $user['name'], 'role' => $user['role']];
}

/** Everyone with access, plus invites not used yet, for the admin's People list. */
function people(): array
{
    $pdo = ldb();
    $users = $pdo->query('SELECT id, name, role, disabled, created_at, last_seen FROM users ORDER BY name COLLATE NOCASE')->fetchAll();
    $invites = $pdo->query("SELECT i.id, i.name, i.role, i.user_id, i.created_at, i.expires_at, u.name AS created_by
        FROM invites i LEFT JOIN users u ON u.id = i.created_by
        WHERE i.used_at IS NULL AND i.cancelled = 0 AND i.expires_at > datetime('now') ORDER BY i.id DESC")->fetchAll();
    $cast = fn(array $rows, array $ints) => array_map(function ($r) use ($ints) {
        foreach ($ints as $k) {
            $r[$k] = $r[$k] === null ? null : (int) $r[$k];
        }
        return $r;
    }, $rows);
    return ['users' => $cast($users, ['id', 'disabled']), 'invites' => $cast($invites, ['id', 'user_id'])];
}

/** Change a person's role or turn their access off/on. Refuses anything that would leave no working admin. */
function update_person(int $id, array $changes, int $byUserId): void
{
    $pdo = ldb();
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $u = $st->fetch() ?: throw new RuntimeException('No such person');
    $role = $changes['role'] ?? $u['role'];
    $disabled = array_key_exists('disabled', $changes) ? (int) (bool) $changes['disabled'] : (int) $u['disabled'];
    if (!in_array($role, ['admin', 'member'], true)) {
        throw new InvalidArgumentException('Role must be admin or member');
    }
    if ($id === $byUserId && ($role !== 'admin' || $disabled)) {
        throw new RuntimeException('You can’t remove your own admin access. Ask another admin to.');
    }
    $pdo->prepare('UPDATE users SET role = ?, disabled = ? WHERE id = ?')->execute([$role, $disabled, $id]);
    $admins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND disabled = 0")->fetchColumn();
    if ($admins === 0) {
        $pdo->prepare('UPDATE users SET role = ?, disabled = ? WHERE id = ?')->execute([$u['role'], $u['disabled'], $id]);
        throw new RuntimeException('The library needs at least one admin');
    }
}
