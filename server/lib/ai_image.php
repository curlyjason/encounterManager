<?php
declare(strict_types=1);

/**
 * Monster art drawn by OpenAI's image API, paid for with the library owner's OpenAI key, so people in the
 * group can generate art without an OpenAI account of their own. Set in server/config.php:
 *
 *   'ai' => [
 *       'openai_key'          => 'sk-…',
 *       'image_model'         => 'gpt-image-…',  // optional: the newest gpt-image model the key can use
 *       'image_daily_limit'   => 10,             // optional: pictures per member per day; admins have no limit
 *       'image_member_quality'=> 'medium',       // optional: the best quality members can pick (low|medium|high)
 *   ],
 *
 * The picture comes back as OpenAI made it (1024 px WebP); the person's app shrinks it to 512 px and, if
 * they keep it, sends it in like any other art (so it goes through approval as usual). Logged in ai_usage.
 */
require_once __DIR__ . '/ai.php';

const AI_IMAGE_QUALITIES = ['low', 'medium', 'high'];

function ai_image_config(): array
{
    $c = (library_config()['ai'] ?? []) + [
        'openai_key'           => getenv('LIBRARY_OPENAI_KEY') ?: '',
        'openai_base_url'      => getenv('LIBRARY_OPENAI_BASE_URL') ?: 'https://api.openai.com/v1', // for testing
        'image_model'          => '',
        'image_daily_limit'    => 10,
        'image_member_quality' => 'medium',
    ];
    $c['openai_key'] = (string) preg_replace('/\s+/', '', (string) $c['openai_key']);
    return $c;
}

function ai_image_enabled(): bool
{
    return ai_image_config()['openai_key'] !== '';
}

function ai_images_today(int $userId): int
{
    ai_tables();
    $st = ldb()->prepare("SELECT COUNT(*) FROM ai_usage WHERE user_id = ? AND kind = 'image' AND error IS NULL
        AND at >= datetime('now', 'start of day')");
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

/** The qualities this person may pick. */
function ai_image_qualities(array $user): array
{
    if ($user['role'] === 'admin') {
        return AI_IMAGE_QUALITIES;
    }
    $max = array_search(ai_image_config()['image_member_quality'], AI_IMAGE_QUALITIES, true);
    return array_slice(AI_IMAGE_QUALITIES, 0, $max === false ? 2 : $max + 1);
}

function ai_image_status(array $user): array
{
    if (!ai_image_enabled()) {
        return ['enabled' => false];
    }
    return [
        'enabled'    => true,
        'limit'      => $user['role'] === 'admin' ? null : (int) ai_image_config()['image_daily_limit'],
        'used_today' => ai_images_today($user['id']),
        'qualities'  => ai_image_qualities($user),
    ];
}

function openai_call(string $method, string $path, ?array $body, int $timeout = 30): array
{
    $c = ai_image_config();
    $ch = curl_init(rtrim((string) $c['openai_base_url'], '/') . '/' . $path);
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $c['openai_key'], 'Content-Type: application/json'],
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) {
        throw new RuntimeException(str_contains($err, 'timed out')
            ? 'OpenAI took too long to answer. Try again, or pick a lower quality.' : 'Couldn’t reach OpenAI. Try again in a minute.');
    }
    $json = json_decode((string) $res, true);
    if ($code >= 400 || !is_array($json)) {
        $e = is_array($json) ? ($json['error'] ?? []) : [];
        $msg = trim((string) ($e['message'] ?? ''));
        error_log("OpenAI error $code: $msg");
        throw new RuntimeException(match (true) {
            ($e['code'] ?? '') === 'moderation_blocked' || str_contains($msg, 'safety system')
                => 'OpenAI declined to draw that (its safety filter). Try rewording the description.',
            $code === 401 => 'The library’s OpenAI key isn’t working. Tell its admin.',
            $code === 429 && str_contains(strtolower($msg), 'quota') => 'The library’s OpenAI account is out of credit. Tell its admin.',
            $code === 429 => 'OpenAI is busy. Wait a moment and try again.',
            $code === 403 && str_contains(strtolower($msg), 'verif')
                => 'OpenAI needs the library owner’s organization verified before it will use this image model.',
            default => 'OpenAI: ' . ($msg !== '' ? mb_substr($msg, 0, 200) : "HTTP $code"),
        });
    }
    return $json;
}

/** The image model: the configured one, or the newest gpt-image model the key can use (remembered for a day). */
function ai_image_model(): string
{
    $set = trim((string) ai_image_config()['image_model']);
    if ($set !== '') {
        return $set;
    }
    $pdo = ldb();
    $st = $pdo->prepare("SELECT value FROM meta WHERE key = 'openai_image_model'");
    $st->execute();
    [$model, $at] = explode('|', (string) ($st->fetchColumn() ?: '|0')) + ['', '0'];
    if ($model !== '' && time() - (int) $at < 86400) {
        return $model;
    }
    $ids = [];
    foreach (openai_call('GET', 'models', null)['data'] ?? [] as $m) {
        $id = (string) ($m['id'] ?? '');
        if (str_starts_with($id, 'gpt-image')) {
            $ids[] = $id;
        }
    }
    // Highest version first; plain names before dated snapshots, full models before minis.
    usort($ids, function ($a, $b) {
        $v = fn($x) => preg_match('~gpt-image-(\d+(?:\.\d+)?)~', $x, $m) ? (float) $m[1] : 0;
        $rank = fn($x) => [(int) preg_match('~-\d{4}-\d{2}-\d{2}$~', $x), (int) str_contains($x, 'mini')];
        return [$v($b), ...$rank($a), $a] <=> [$v($a), ...$rank($b), $b];
    });
    $model = $ids[0] ?? throw new RuntimeException('The library’s OpenAI key can’t use any image model');
    $pdo->prepare("INSERT INTO meta (key, value) VALUES ('openai_image_model', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")
        ->execute(["$model|" . time()]);
    return $model;
}

/** Draw one picture. Returns ['data' => base64 WebP (1024 px), 'model', 'quality', 'used_today', 'limit']. */
function ai_image_generate(array $in, array $user): array
{
    if (!ai_image_enabled()) {
        throw new RuntimeException('Generating art isn’t set up on this library (it needs an OpenAI key in server/config.php).');
    }
    $status = ai_image_status($user);
    if ($status['limit'] !== null && $status['used_today'] >= $status['limit']) {
        throw new RuntimeException("You’ve made today’s {$status['limit']} pictures. More tomorrow, or ask the library’s admin.");
    }
    $prompt = trim(mb_substr((string) ($in['prompt'] ?? ''), 0, 2000));
    if (mb_strlen($prompt) < 10) {
        throw new RuntimeException('Describe the monster first');
    }
    $quality = (string) ($in['quality'] ?? 'medium');
    if (!in_array($quality, $status['qualities'], true)) {
        $quality = end($status['qualities']);
    }
    ai_tables();
    $log = ldb()->prepare('INSERT INTO ai_usage (user_id, kind, detail, model, input_tokens, output_tokens, found, error)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $model = '';
    try {
        $model = ai_image_model();
        $res = openai_call('POST', 'images/generations', [
            'model' => $model, 'prompt' => $prompt, 'n' => 1, 'size' => '1024x1024', 'quality' => $quality, 'output_format' => 'webp',
        ], 180);
        $b64 = (string) ($res['data'][0]['b64_json'] ?? '');
        if ($b64 === '') {
            throw new RuntimeException('OpenAI sent back no picture. Try again.');
        }
        $log->execute([$user['id'], 'image', $quality, $model, (int) ($res['usage']['input_tokens'] ?? 0),
            (int) ($res['usage']['output_tokens'] ?? 0), 1, null]);
    } catch (RuntimeException $e) {
        $log->execute([$user['id'], 'image', $quality, $model, 0, 0, 0, mb_substr($e->getMessage(), 0, 500)]);
        throw $e;
    }
    return [
        'data' => $b64, 'media_type' => 'image/webp', 'model' => $model, 'quality' => $quality,
        'used_today' => ai_images_today($user['id']), 'limit' => $status['limit'],
    ];
}
