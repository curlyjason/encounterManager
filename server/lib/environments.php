<?php
declare(strict_types=1);

/**
 * Where monsters live ("environments"), so people can look for monsters by terrain. Stored apart from the
 * monsters themselves, so a new Artisanal Database import never wipes them.
 *
 * One row per monster key: a list of ids from ENV_LIST, where it came from, and who set it last. Anyone with
 * a key can change them (like a shared wiki); every change is kept in env_history so it can be put back.
 *
 * The first time it's used, the library fills in what it can for free: the 2014 SRD's own environment tags
 * (server/seed/srd-environments.json), then the same tags for monsters of the same name in other books.
 * The rest can be filled in by Claude (env_ai_batch), a batch at a time, from an admin's Monsters page.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ai.php';

/** id => [label, hint]. The order is the order they're shown in. */
const ENV_LIST = [
    'arctic'     => ['Arctic', 'ice and snow'],
    'coastal'    => ['Coastal', 'shores, islands'],
    'desert'     => ['Desert', ''],
    'forest'     => ['Forest', ''],
    'grassland'  => ['Grassland', 'plains'],
    'hill'       => ['Hill', ''],
    'jungle'     => ['Jungle', ''],
    'mountain'   => ['Mountain', ''],
    'swamp'      => ['Swamp', ''],
    'underdark'  => ['Underdark', 'caves'],
    'underwater' => ['Underwater', 'sea, lakes, rivers'],
    'urban'      => ['Urban', 'towns, sewers'],
    'ruins'      => ['Ruins & dungeons', 'tombs, temples'],
    'planar'     => ['Planar', 'other planes'],
    'any'        => ['Any', 'found almost anywhere'],
];
const ENV_SOURCES = ['srd', 'name', 'claude', 'person'];

function env_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo = ldb();
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS monster_envs (
            key        TEXT    PRIMARY KEY,           -- the monster's key
            envs       TEXT    NOT NULL DEFAULT '',   -- ids from ENV_LIST, comma-separated, in ENV_LIST order
            source     TEXT    NOT NULL,              -- srd | name (copied from a same-named SRD monster) | claude | person
            user_id    INTEGER NULL REFERENCES users(id),
            rev        INTEGER NOT NULL,
            updated_at TEXT    NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS monster_envs_rev ON monster_envs(rev);
        -- Every earlier version, so a change can be put back.
        CREATE TABLE IF NOT EXISTS env_history (
            id      INTEGER PRIMARY KEY AUTOINCREMENT,
            key     TEXT    NOT NULL,
            envs    TEXT    NOT NULL,
            source  TEXT    NOT NULL,
            user_id INTEGER NULL,
            at      TEXT    NOT NULL
        );
        CREATE INDEX IF NOT EXISTS env_history_key ON env_history(key);
    SQL);
    $done = true;
    env_seed();
}

/** Ids → the stored form: known ids only, in ENV_LIST order, no repeats. */
function env_clean(array $ids): string
{
    $ids = array_map(fn($x) => strtolower(trim((string) $x)), $ids);
    return implode(',', array_values(array_filter(array_keys(ENV_LIST), fn($id) => in_array($id, $ids, true))));
}

/** The free fill-in, once: SRD tags, then the same tags for same-named monsters. */
function env_seed(): void
{
    $pdo = ldb();
    $st = $pdo->prepare("SELECT value FROM meta WHERE key = 'env_seeded'");
    $st->execute();
    if ($st->fetchColumn()) {
        return;
    }
    // Nothing to match against until the database has been imported.
    if (!(int) $pdo->query('SELECT COUNT(*) FROM monsters')->fetchColumn()) {
        return;
    }
    $srd = json_decode((string) @file_get_contents(__DIR__ . '/../seed/srd-environments.json'), true) ?: [];
    $pdo->beginTransaction();
    try {
        $rev = next_rev();
        $put = $pdo->prepare('INSERT OR IGNORE INTO monster_envs (key, envs, source, rev) VALUES (?, ?, ?, ?)');
        $names = [];
        $nameOf = $pdo->prepare('SELECT name FROM monsters WHERE key = ?');
        foreach ($srd as $key => $ids) {
            $nameOf->execute([$key]);
            $name = $nameOf->fetchColumn();
            $envs = env_clean($ids);
            if ($name === false || $envs === '') {
                continue;
            }
            $put->execute([$key, $envs, 'srd', $rev]);
            $names[mb_strtolower(trim((string) $name))] = $envs;
        }
        foreach ($pdo->query("SELECT key, name FROM monsters WHERE retired = 0 AND private = 0
                AND key NOT IN (SELECT key FROM monster_envs)") as $m) {
            $envs = $names[mb_strtolower(trim((string) $m['name']))] ?? null;
            if ($envs !== null) {
                $put->execute([$m['key'], $envs, 'name', $rev]);
            }
        }
        $pdo->prepare("INSERT INTO meta (key, value) VALUES ('env_seeded', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")
            ->execute([gmdate('c')]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function env_row_public(array $r): array
{
    return [
        'key' => $r['key'], 'envs' => $r['envs'] === '' ? [] : explode(',', $r['envs']), 'source' => $r['source'],
        'by' => $r['by'] ?? null, 'at' => $r['updated_at'], 'rev' => (int) $r['rev'],
    ];
}

/** Whether this person may see a monster: shared ones, and private ones that are theirs (admins see all). */
function env_may_see(int|string|null $private, int|string|null $ownerId, array $user): bool
{
    return !(int) $private || $user['role'] === 'admin' || (int) $ownerId === $user['id'];
}

/**
 * Changes after rev $since (each monster's environments now), and the list itself. Someone else's private
 * monster is left out (its key carries its name), but still moves the cursor on.
 */
function env_sync(int $since, array $user): array
{
    env_tables();
    $st = ldb()->prepare('SELECT e.*, u.name AS by, m.private AS m_private, m.owner_id AS m_owner FROM monster_envs e
        LEFT JOIN users u ON u.id = e.user_id LEFT JOIN monsters m ON m.key = e.key
        WHERE e.rev > ? ORDER BY e.rev LIMIT 5000');
    $st->execute([$since]);
    $all = $st->fetchAll();
    $next = $all ? max(array_map(fn($r) => (int) $r['rev'], $all)) : $since;
    $rows = array_map('env_row_public', array_values(array_filter($all, fn($r) => env_may_see($r['m_private'], $r['m_owner'], $user))));
    return ['since' => $since, 'next' => $next, 'more' => count($all) === 5000, 'envs' => $rows, 'list' => env_list()];
}

function env_list(): array
{
    $out = [];
    foreach (ENV_LIST as $id => [$label, $hint]) {
        $out[] = ['id' => $id, 'label' => $label, 'hint' => $hint];
    }
    return $out;
}

/** Save one monster's environments. $source is 'person' for people, 'claude' for the fill-in. */
function env_set(string $key, array $ids, ?array $user, string $source = 'person'): array
{
    env_tables();
    $pdo = ldb();
    $mon = $pdo->prepare('SELECT key, private, owner_id FROM monsters WHERE key = ?');
    $mon->execute([$key]);
    $m = $mon->fetch() ?: throw new RuntimeException('That monster isn’t in the library');
    if ($m['private'] && $user && $user['role'] !== 'admin' && (int) $m['owner_id'] !== $user['id']) {
        throw new RuntimeException('That monster isn’t in the library');
    }
    $envs = env_clean($ids);
    $pdo->beginTransaction();
    try {
        $old = $pdo->prepare('SELECT * FROM monster_envs WHERE key = ?');
        $old->execute([$key]);
        if ($o = $old->fetch()) {
            if ($o['envs'] === $envs && $source !== 'person') {
                $pdo->commit();
                return env_get($key);
            }
            $pdo->prepare('INSERT INTO env_history (key, envs, source, user_id, at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$key, $o['envs'], $o['source'], $o['user_id'], $o['updated_at']]);
        }
        $pdo->prepare("INSERT INTO monster_envs (key, envs, source, user_id, rev, updated_at) VALUES (?, ?, ?, ?, ?, datetime('now'))
            ON CONFLICT(key) DO UPDATE SET envs = excluded.envs, source = excluded.source, user_id = excluded.user_id,
                rev = excluded.rev, updated_at = excluded.updated_at")
            ->execute([$key, $envs, $source, $user['id'] ?? null, next_rev()]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return env_get($key);
}

function env_get(string $key): ?array
{
    $st = ldb()->prepare('SELECT e.*, u.name AS by FROM monster_envs e LEFT JOIN users u ON u.id = e.user_id WHERE e.key = ?');
    $st->execute([$key]);
    $r = $st->fetch();
    return $r ? env_row_public($r) : null;
}

/** Earlier versions of one monster's environments, newest first. */
function env_history(string $key, array $user): array
{
    env_tables();
    $m = ldb()->prepare('SELECT private, owner_id FROM monsters WHERE key = ?');
    $m->execute([$key]);
    $mon = $m->fetch();
    if (!$mon || !env_may_see($mon['private'], $mon['owner_id'], $user)) {
        return [];
    }
    $st = ldb()->prepare('SELECT h.envs, h.source, h.at, u.name AS by FROM env_history h LEFT JOIN users u ON u.id = h.user_id
        WHERE h.key = ? ORDER BY h.id DESC LIMIT 20');
    $st->execute([$key]);
    return array_map(fn($r) => ['envs' => $r['envs'] === '' ? [] : explode(',', $r['envs']), 'source' => $r['source'],
        'at' => $r['at'], 'by' => $r['by']], $st->fetchAll());
}

/** Shared monsters with no environments yet (the ones Claude can fill in). */
function env_untagged_count(): int
{
    env_tables();
    return (int) ldb()->query('SELECT COUNT(*) FROM monsters WHERE retired = 0 AND private = 0
        AND key NOT IN (SELECT key FROM monster_envs)')->fetchColumn();
}

const ENV_AI_SYSTEM = <<<'TXT'
You sort Dungeons & Dragons 5th edition monsters by where they live, so a game master can find monsters for a
setting. For each numbered monster you get its stat block (name, size, type, speeds, senses, languages,
traits, actions and any lore). Pick the environments it is most likely found in from the allowed ids:

arctic (ice and snow), coastal (shores, islands), desert, forest, grassland (plains), hill, jungle, mountain,
swamp, underdark (caves and deep underground), underwater (sea, lakes, rivers), urban (towns, cities, sewers),
ruins (ruins, dungeons, tombs, temples), planar (lives on another plane: fiends, celestials, elementals, fey of
the Feywild and so on; add the places on the Material Plane where it is met too, if any), any (found almost
anywhere, like many humanoid NPCs, common animals or undead).

Use the stat block's clues: swim speeds, Amphibious, Ice Walk, Snow Camouflage, Spider Climb, Sunlight
Sensitivity, damage immunities, languages (Aquan, Ignan, Infernal, Sylvan…), and the lore. Give one to four
ids, the likeliest first; prefer fewer, accurate ones over many guesses. Return every monster by its number.
TXT;

/**
 * Let Claude fill in up to $n untagged monsters. Returns ['done' => [names], 'left' => int, 'tokens' => [in, out]].
 * Admins only (the route checks); logged in ai_usage as kind 'env'.
 */
function env_ai_batch(array $user, int $n = 25): array
{
    if ($why = ai_unavailable()) {
        throw new RuntimeException($why);
    }
    env_tables();
    $pdo = ldb();
    $st = $pdo->prepare('SELECT key, name, markdown FROM monsters WHERE retired = 0 AND private = 0
        AND key NOT IN (SELECT key FROM monster_envs) ORDER BY name, key LIMIT ?');
    $st->execute([max(1, min(50, $n))]);
    $batch = $st->fetchAll();
    if (!$batch) {
        return ['done' => [], 'left' => 0, 'tokens' => [0, 0]];
    }
    $parts = [];
    foreach ($batch as $i => $m) {
        // The ability table says nothing about terrain; drop it and keep the rest, up to a point.
        $md = preg_replace('~^\|.*\|\s*$~m', '', (string) $m['markdown']);
        $md = trim((string) preg_replace("~\n{3,}~", "\n\n", (string) $md));
        $parts[] = '<monster n="' . ($i + 1) . '">' . "\n" . mb_substr($md, 0, 2500) . "\n</monster>";
    }
    $ids = array_keys(ENV_LIST);
    $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['results'], 'properties' => [
        'results' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
            'required' => ['n', 'envs'], 'properties' => [
                'n' => ['type' => 'integer'],
                'envs' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $ids]],
            ]]],
    ]];
    $cfg = ai_config();
    $model = (string) ($cfg['env_model'] ?? 'claude-sonnet-5-5');
    $log = $pdo->prepare('INSERT INTO ai_usage (user_id, kind, detail, model, input_tokens, output_tokens, found, error)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $in = $out = 0;
    try {
        $msg = ai_client()->messages->create(
            model: $model,
            maxTokens: 4000,
            system: ENV_AI_SYSTEM,
            messages: [['role' => 'user', 'content' => implode("\n\n", $parts)]],
            thinking: ['type' => 'between_tools'], // a quick sorting job: no thinking needed
            outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        );
        $in = (int) $msg->usage->inputTokens;
        $out = (int) $msg->usage->outputTokens;
        $text = '';
        foreach ($msg->content as $block) {
            if ($block->type === 'text') {
                $text = $block->text;
            }
        }
        $res = json_decode($text, true);
        if (!is_array($res['results'] ?? null)) {
            throw new RuntimeException('Claude’s answer didn’t come back in the right shape. Try again.');
        }
    } catch (\Anthropic\Core\Exceptions\APIException $e) {
        $log->execute([$user['id'], 'env', count($batch) . ' monsters', $model, $in, $out, 0, mb_substr($e->getMessage(), 0, 500)]);
        error_log('Claude API error: ' . $e->getMessage());
        throw new RuntimeException('Claude couldn’t do this batch. Try again in a minute.'
            . ($user['role'] === 'admin' ? ' (' . mb_substr($e->getMessage(), 0, 200) . ')' : ''));
    }
    $done = [];
    $answered = [];
    foreach ($res['results'] as $r) {
        $i = (int) ($r['n'] ?? 0) - 1;
        $m = $batch[$i] ?? null;
        if ($m && !isset($answered[$i]) && env_clean((array) ($r['envs'] ?? [])) !== '') {
            env_set($m['key'], (array) $r['envs'], null, 'claude');
            $answered[$i] = true;
            $done[] = $m['name'];
        }
    }
    // Any it skipped are saved with none, so the next batch moves on (people can fill them in).
    foreach ($batch as $i => $m) {
        if (!isset($answered[$i])) {
            env_set($m['key'], [], null, 'claude');
        }
    }
    $log->execute([$user['id'], 'env', count($batch) . ' monsters', $model, $in, $out, count($done), null]);
    return ['done' => $done, 'left' => env_untagged_count(), 'tokens' => [$in, $out]];
}
