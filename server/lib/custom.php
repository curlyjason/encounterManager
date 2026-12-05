<?php
declare(strict_types=1);

/**
 * Custom monsters: made by people in the group (with the app's form, or from their own Markdown / .js files).
 * Stored in the same monsters table with origin 'custom', a key like "homebrew/goblin-boss-3f9a", the person
 * who made it (owner_id) and whether only they can see it (private). The Markdown is the source of truth;
 * the numbers search uses are always read from it (monster_md.php).
 *
 * Only the owner or an admin can change or remove one. Removing retires it (never deletes), so encounters
 * that use it still show its stat block.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/monster_md.php';

const CUSTOM_MAX_MD = 100_000; // characters; the longest 5eADB stat block is ~25,000

function custom_get(string $key): ?array
{
    $st = ldb()->prepare("SELECT * FROM monsters WHERE key = ? AND origin = 'custom'");
    $st->execute([$key]);
    return $st->fetch() ?: null;
}

function custom_can_edit(array $row, array $user): bool
{
    return $user['role'] === 'admin' || (int) $row['owner_id'] === $user['id'];
}

/**
 * Create (no key) or update a custom monster. Returns the saved row (without history).
 * $in: markdown, private (bool), form (array|null, the app's form answers), key (to update), source (optional).
 */
function custom_save(array $in, array $user): array
{
    $md = trim(str_replace("\r\n", "\n", (string) ($in['markdown'] ?? '')));
    if ($md === '') {
        throw new RuntimeException('The stat block is empty');
    }
    if (mb_strlen($md) > CUSTOM_MAX_MD) {
        throw new RuntimeException('That stat block is too long');
    }
    $p = parse_monster_md($md);
    if ($p['name'] === '') {
        throw new RuntimeException($p['problems'][0]);
    }
    $form = isset($in['form']) && is_array($in['form']) ? json_encode($in['form'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    if ($form !== null && strlen($form) > CUSTOM_MAX_MD) {
        $form = null;
    }
    $private = !empty($in['private']) ? 1 : 0;

    $pdo = ldb();
    $pdo->beginTransaction();
    try {
        $key = trim((string) ($in['key'] ?? ''));
        $old = null;
        if ($key !== '') {
            $old = custom_get($key) ?? throw new RuntimeException('That custom monster isn’t in the library anymore');
            if (!custom_can_edit($old, $user)) {
                throw new RuntimeException('Only the person who made it (or an admin) can change it');
            }
        } else {
            do {
                $key = 'homebrew/' . md_slug($p['name']) . '-' . bin2hex(random_bytes(2));
            } while (custom_get($key));
        }
        $record = [
            'key' => $key, 'name' => $p['name'], 'type' => $p['type'], 'cr' => $p['cr'], 'ac' => $p['ac'],
            'hp' => $p['hp'], 'init' => $p['init'], 'legendary' => $p['legendary'] ? 1 : 0, 'markdown' => $md,
            'source' => mb_substr(trim((string) ($in['source'] ?? '')) ?: ($p['source'] ?: 'Homebrew'), 0, 80),
            'private' => $private,
        ];
        $who = ['origin' => 'custom', 'owner_id' => $old ? (int) $old['owner_id'] : $user['id'], 'user_id' => $user['id']];
        $result = library_upsert('monster', $record, $who);
        // Sharing and the form's answers aren't part of the content hash, so save them here. Copies of the app
        // only need to hear about a change of sharing (which needs a new rev); the form is only read when editing.
        $sharingChanged = $old && $result === 'same' && (int) $old['private'] !== $private;
        $pdo->prepare('UPDATE monsters SET private = ?, form = ?' . ($sharingChanged ? ', rev = ' . next_rev() : '') . ' WHERE key = ?')
            ->execute([$private, $form, $key]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $row = custom_get($key);
    unset($row['hash']);
    $row['form'] = $row['form'] === null ? null : json_decode($row['form'], true);
    return $row;
}

function custom_retire(string $key, array $user): void
{
    $row = custom_get($key) ?? throw new RuntimeException('That custom monster isn’t in the library');
    if (!custom_can_edit($row, $user)) {
        throw new RuntimeException('Only the person who made it (or an admin) can remove it');
    }
    library_retire('monster', $key, ['origin' => 'custom']);
}
