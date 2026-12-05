<?php
declare(strict_types=1);

/**
 * Bring a new release of the 5e Artisanal Database into the shared library: updates, not a replacement.
 * Runs on your own computer and sends only what changed, so the server never handles the big zip.
 *
 *   php server/bin/adb-import.php ~/Downloads/5e_artisanal_database.zip          preview only
 *   php server/bin/adb-import.php ~/Downloads/5e_artisanal_database.zip --apply  preview, then send
 *
 * Options:
 *   --server=URL   the library's address (or set LIBRARY_URL)
 *   --key=KEY      an admin's library key (or set LIBRARY_KEY)
 *   --label=TEXT   a note for this import, e.g. "5eADB 2026-12"; defaults to the file's name
 *   --no-custom    leave out monsters/custom and spells/custom (use this with your own working copy,
 *                  whose custom folder holds your homebrew rather than the database's own)
 *   --allow-big-retire  go ahead even if more than 10% of what's in the library would be retired
 *   --list=N       how many names to show per group in the preview (default 15, 0 for all)
 *
 * What it does with each monster and spell, matched by its path in the database:
 *   new      → added
 *   changed  → updated; the old version is kept in the library's history
 *   missing  → marked retired (never deleted), so encounters that use it still show its stat block
 *   back     → a retired one that reappears is restored
 * Custom monsters made in the library are never touched.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line\n");
}
require __DIR__ . '/../lib/adb_reader.php';
require __DIR__ . '/../lib/db.php'; // record_hash() only: this script never opens a database

function opt(string $name, ?string $default = null): ?string
{
    global $argv;
    foreach ($argv as $a) {
        if ($a === "--$name") {
            return '1';
        }
        if (str_starts_with($a, "--$name=")) {
            return substr($a, strlen($name) + 3);
        }
    }
    return $default;
}

function say(string $s = ''): void
{
    fwrite(STDOUT, $s . "\n");
}

function stop(string $s): never
{
    fwrite(STDERR, $s . "\n");
    exit(1);
}

function api(string $method, string $path, ?array $body = null): array
{
    $url = rtrim((string) opt('server', getenv('LIBRARY_URL') ?: ''), '/') . $path;
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer ' . (opt('key', getenv('LIBRARY_KEY') ?: '')), 'Accept: application/json'];
    if ($body !== null) {
        $json = gzencode(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Content-Encoding: gzip';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_ENCODING       => '',
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        stop("Couldn't reach the library at $url: $err");
    }
    $data = json_decode((string) $raw, true);
    if ($code >= 400 || !is_array($data)) {
        stop("The library said: " . ($data['error'] ?? "HTTP $code " . substr((string) $raw, 0, 200)));
    }
    return $data;
}

$src = null;
foreach (array_slice($argv, 1) as $a) {
    if (!str_starts_with($a, '--')) {
        $src = $a;
        break; // the first plain argument; options take the form --name=value
    }
}
if (!$src) {
    stop("Usage: php server/bin/adb-import.php <5eADB .zip or folder> [--apply] [--server=URL --key=KEY]\nSee the top of this file for all options.");
}
if (!opt('server', getenv('LIBRARY_URL') ?: null) || !opt('key', getenv('LIBRARY_KEY') ?: null)) {
    stop('Say which library to update: --server=URL --key=KEY (or set LIBRARY_URL and LIBRARY_KEY)');
}
$withCustom = !opt('no-custom');
$listMax = (int) opt('list', '15');

// 1. Read the release.
$tmp = null;
try {
    if (is_file($src) && str_ends_with(strtolower($src), '.zip')) {
        say("Unzipping " . basename($src) . " …");
        $tmp = adb_unzip($src);
        $root = adb_root($tmp);
    } else {
        $root = adb_root($src);
        if ($withCustom && is_dir("$root/monsters/custom")) {
            say("Note: reading a folder. If its custom folder holds your own homebrew, add --no-custom.");
        }
    }
    $warnings = [];
    $local = [
        'monster' => adb_read_monsters($root, $withCustom, $warnings),
        'spell'   => adb_read_spells($root, $withCustom, $warnings),
    ];
} catch (AdbReadError $e) {
    stop($e->getMessage());
} finally {
    if ($tmp) {
        adb_remove_dir($tmp);
    }
}
say(sprintf('Read %d monsters and %d spells.', count($local['monster']), count($local['spell'])));
foreach ($warnings as $w) {
    say("  ! $w");
}

// 2. Compare with the library.
$me = api('GET', '/api/me');
if ($me['role'] !== 'admin') {
    stop("{$me['name']}'s key isn't an admin key, so it can't import");
}
say("Library: {$me['library']} (as {$me['name']})");
$plan = [];
$remoteNames = [];
foreach (['monster', 'spell'] as $kind) {
    $remote = api('GET', '/api/admin/hashes?kind=' . $kind)['hashes'];
    $p = ['new' => [], 'changed' => [], 'back' => [], 'retire' => [], 'same' => 0];
    foreach ($local[$kind] as $key => $r) {
        unset($r['custom_folder']);
        $local[$kind][$key] = $r;
        if (!isset($remote[$key])) {
            $p['new'][] = $key;
        } elseif ($remote[$key][0] !== record_hash($kind, $r)) {
            $p['changed'][] = $key;
        } elseif ($remote[$key][1]) {
            $p['back'][] = $key;
        } else {
            $p['same']++;
        }
    }
    foreach ($remote as $key => [$hash, $retired, $label]) {
        $remoteNames[$kind][$key] = $label;
        if (!$retired && !isset($local[$kind][$key])) {
            if (!$withCustom && str_starts_with($key, 'custom/')) {
                continue; // left out on purpose, not gone
            }
            $p['retire'][] = $key;
        }
    }
    $plan[$kind] = $p;
}

// 3. Preview.
$name = function (string $kind, string $key) use ($local, &$remoteNames): string {
    $r = $local[$kind][$key] ?? null;
    return $r ? "{$r['name']} ({$r['source']})" : ($remoteNames[$kind][$key] ?? $key);
};
$show = function (string $title, string $kind, array $keys) use ($name, $listMax) {
    if (!$keys) {
        return;
    }
    say("  $title: " . count($keys));
    $names = array_map(fn($k) => $name($kind, $k), $keys);
    sort($names);
    foreach ($listMax > 0 ? array_slice($names, 0, $listMax) : $names as $n) {
        say("      $n");
    }
    if ($listMax > 0 && count($names) > $listMax) {
        say('      … and ' . (count($names) - $listMax) . ' more (--list=0 shows all)');
    }
};
$total = 0;
foreach (['monster' => 'Monsters', 'spell' => 'Spells'] as $kind => $title) {
    $p = $plan[$kind];
    say();
    say("$title: {$p['same']} unchanged");
    $show('New', $kind, $p['new']);
    $show('Changed', $kind, $p['changed']);
    $show('Back after being retired', $kind, $p['back']);
    $show('No longer in the database (will be retired, not deleted)', $kind, $p['retire']);
    $total += count($p['new']) + count($p['changed']) + count($p['back']) + count($p['retire']);
}
say();
if ($total === 0) {
    say('The library already matches this release. Nothing to do.');
    exit(0);
}
foreach (['monster', 'spell'] as $kind) {
    $inLibrary = count($local[$kind]) - count($plan[$kind]['new']) + count($plan[$kind]['retire']);
    if ($inLibrary > 0 && count($plan[$kind]['retire']) > 0.1 * $inLibrary && !opt('allow-big-retire')) {
        stop("Stopping: this would retire " . count($plan[$kind]['retire']) . " of {$inLibrary} {$kind}s. "
            . "Is this the whole database? If it really is, run again with --allow-big-retire.");
    }
}
if (!opt('apply')) {
    say("That's a preview: nothing was changed. Run again with --apply to send these $total changes.");
    exit(0);
}

// 4. Send it, a batch at a time (about 1 MB each).
$label = (string) opt('label', basename(rtrim($src, '/')));
$importId = api('POST', '/api/admin/imports', ['label' => $label])['id'];
$sum = ['added' => 0, 'changed' => 0, 'restored' => 0, 'retired' => 0];
foreach (['monster' => 'monsters', 'spell' => 'spells'] as $kind => $group) {
    $keys = array_merge($plan[$kind]['new'], $plan[$kind]['changed'], $plan[$kind]['back']);
    $batch = [];
    $size = 0;
    $send = function () use (&$batch, &$size, &$sum, $group, $importId) {
        if (!$batch) {
            return;
        }
        $res = api('POST', "/api/admin/imports/$importId/batch", [$group => ['upsert' => $batch]]);
        foreach ($sum as $k => $_) {
            $sum[$k] += $res[$k] ?? 0;
        }
        fwrite(STDOUT, '.');
        $batch = [];
        $size = 0;
    };
    foreach ($keys as $key) {
        $batch[] = $local[$kind][$key];
        $size += strlen(json_encode($local[$kind][$key]));
        if ($size > 1_000_000 || count($batch) >= 400) {
            $send();
        }
    }
    $send();
    foreach (array_chunk($plan[$kind]['retire'], 1000) as $chunk) {
        $res = api('POST', "/api/admin/imports/$importId/batch", [$group => ['retire' => $chunk]]);
        $sum['retired'] += $res['retired'] ?? 0;
        fwrite(STDOUT, '.');
    }
}
$done = api('POST', "/api/admin/imports/$importId/finish");
say();
say("Done (import #{$importId}, “{$label}”): {$sum['added']} added, {$sum['changed']} changed, "
    . "{$sum['restored']} restored, {$sum['retired']} retired. Library is now at rev {$done['rev']}.");
