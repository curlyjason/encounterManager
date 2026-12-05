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
    $st = ldb()->prepare('SELECT id, name, role FROM users WHERE key_hash = ? AND disabled = 0');
    $st->execute([hash('sha256', $key)]);
    $u = $st->fetch() ?: null;
    if ($u) {
        ldb()->prepare("UPDATE users SET last_seen = datetime('now') WHERE id = ?")->execute([$u['id']]);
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
