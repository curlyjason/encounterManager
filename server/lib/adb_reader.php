<?php
declare(strict_types=1);

/**
 * Reads a copy of the 5e Artisanal Database (an unzipped folder, or its .zip) into library records.
 * Pure reading: no database, no network, so the importer can run on any computer.
 *
 * Monsters: css_js/monster_combat_stats.js (numbers) + monsters/md/<book>/<slug>.md (stat blocks),
 *           plus monsters/custom/*.js listed in custom_monster_index.js.
 * Spells:   spells/spells.json, plus spells/custom/*.js listed in custom_spells_index.js.
 */

final class AdbReadError extends RuntimeException {}

/** The database's top folder inside $path (the zip may wrap it in a folder of its own). */
function adb_root(string $path): string
{
    $path = rtrim($path, '/\\');
    if (is_file("$path/css_js/monster_combat_stats.js")) {
        return $path;
    }
    $inner = glob("$path/*/css_js/monster_combat_stats.js") ?: [];
    if (count($inner) === 1) {
        return dirname($inner[0], 2);
    }
    throw new AdbReadError("“{$path}” doesn't look like the 5e Artisanal Database (no css_js/monster_combat_stats.js)");
}

/**
 * Unzip only the files the library needs into a temporary folder. Returns that folder;
 * the caller removes it with adb_remove_dir().
 */
function adb_unzip(string $zipFile): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new AdbReadError('PHP’s zip extension is needed to read the .zip (or unzip it yourself and give the folder)');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) {
        throw new AdbReadError("Couldn't open “{$zipFile}” as a zip");
    }
    $want = '~(^|/)(css_js/monster_combat_stats\.js|monsters/md/.+\.md|monsters/custom/[\w.-]+\.js|spells/spells\.json|spells/custom/[\w.-]+\.js)$~';
    $dir = sys_get_temp_dir() . '/adb-import-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (!preg_match($want, $name) || str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '__MACOSX')) {
            continue;
        }
        $dest = "$dir/$name";
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0700, true);
        }
        file_put_contents($dest, (string) $zip->getFromIndex($i));
    }
    $zip->close();
    return $dir;
}

function adb_remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

/** The JSON array inside "const x = [ ... ];" or "window.x = [ ... ];". Tolerates trailing commas. */
function adb_read_js_array(string $file): array
{
    $js = @file_get_contents($file);
    if ($js === false) {
        throw new AdbReadError('Could not read ' . $file);
    }
    $start = strpos($js, '[');
    $end = strrpos($js, ']');
    if ($start === false || $end === false || $end < $start) {
        throw new AdbReadError('No list found in ' . basename($file));
    }
    $rows = json_decode((string) preg_replace('~,(\s*[\]}])~', '$1', substr($js, $start, $end - $start + 1)), true);
    if (!is_array($rows)) {
        throw new AdbReadError('Could not read the list in ' . basename($file) . ' (' . json_last_error_msg() . ')');
    }
    return $rows;
}

/** The Markdown inside a custom monster or spell file: window.monsterMarkdown = `...`; */
function adb_custom_markdown(string $js): ?string
{
    if (!preg_match('~`(.*)`\s*;?\s*$~s', $js, $m)) {
        return null;
    }
    return trim(str_replace(['\\`', '\\$'], ['`', '$'], $m[1]));
}

function adb_has_legendary(string $md): bool
{
    return (bool) preg_match('~^\s*#+\s*Legendary Actions~mi', $md);
}

/**
 * Every monster: [key, name, source, cr, ac, hp, init, type, legendary, markdown, custom_folder].
 * Problems that skip one monster (a missing stat block file, say) are added to $warnings.
 */
function adb_read_monsters(string $root, bool $withCustom = true, array &$warnings = []): array
{
    $out = [];
    $add = function (array $r, string $md, bool $customFolder) use (&$out) {
        $key = (string) preg_replace('~^\./~', '', (string) $r['htmlLink']);
        $out[$key] = [
            'key'           => $key,
            'name'          => trim((string) $r['name']),
            'source'        => (string) ($r['source'] ?? ''),
            'cr'            => is_numeric($r['cr'] ?? null) ? (float) $r['cr'] : null,
            'ac'            => is_numeric($r['ac'] ?? null) ? (int) $r['ac'] : null,
            'hp'            => (int) ($r['hp'] ?? 0),
            'init'          => (int) ($r['init'] ?? 0),
            'type'          => (string) ($r['type'] ?? ''),
            'legendary'     => adb_has_legendary($md) ? 1 : 0,
            'markdown'      => $md,
            'custom_folder' => $customFolder,
        ];
    };

    foreach (adb_read_js_array("$root/css_js/monster_combat_stats.js") as $r) {
        $name = trim((string) ($r['name'] ?? ''));
        if ($name === '' || !preg_match('~^\./html/(.+)\.html$~', (string) ($r['htmlLink'] ?? ''), $m)) {
            $warnings[] = 'Skipped a monster with no stat block link: ' . ($name ?: '(no name)');
            continue;
        }
        $md = @file_get_contents("$root/monsters/md/{$m[1]}.md");
        if ($md === false) {
            $warnings[] = "Skipped {$name}: monsters/md/{$m[1]}.md is missing";
            continue;
        }
        $add($r, trim($md), false);
    }

    $index = "$root/monsters/custom/custom_monster_index.js";
    if ($withCustom && is_file($index)) {
        foreach (adb_read_js_array($index) as $r) {
            $name = trim((string) ($r['name'] ?? ''));
            if ($name === '' || !preg_match('~file=([\w.-]+\.js)$~', (string) ($r['htmlLink'] ?? ''), $m)) {
                $warnings[] = 'Skipped a custom monster with no file: ' . ($name ?: '(no name)');
                continue;
            }
            $md = adb_custom_markdown((string) @file_get_contents("$root/monsters/custom/{$m[1]}"));
            if ($md === null) {
                $warnings[] = "Skipped {$name}: monsters/custom/{$m[1]} is missing or not in the custom monster format";
                continue;
            }
            $add($r, $md, true);
        }
    }
    return $out;
}

/** Every spell: [key, name, source, level, data]. data holds what the hover boxes show. */
function adb_read_spells(string $root, bool $withCustom = true, array &$warnings = []): array
{
    $file = "$root/spells/spells.json";
    if (!is_file($file)) {
        $warnings[] = 'No spells in this copy (spells/spells.json is missing)';
        return [];
    }
    $yes = fn($v) => in_array(strtolower((string) $v), ['yes', 'true', '1'], true);
    $out = [];
    foreach (json_decode((string) file_get_contents($file), true) ?: [] as $s) {
        $name = trim((string) ($s['name'] ?? ''));
        $slug = (string) ($s['slug'] ?? '');
        if ($name === '' || $slug === '') {
            continue;
        }
        $key = ($s['document__slug'] ?? 'unknown') . '/' . $slug;
        $level = (int) ($s['level_int'] ?? $s['spell_level'] ?? 0);
        $out[$key] = [
            'key'    => $key,
            'name'   => $name,
            'source' => (string) ($s['document__title'] ?? ''),
            'level'  => $level,
            'data'   => [
                'school'        => (string) ($s['school'] ?? ''),
                'casting_time'  => (string) ($s['casting_time'] ?? ''),
                'range'         => (string) ($s['range'] ?? ''),
                'components'    => (string) ($s['components'] ?? ''),
                'material'      => (string) ($s['material'] ?? ''),
                'duration'      => (string) ($s['duration'] ?? ''),
                'concentration' => $yes($s['requires_concentration'] ?? $s['concentration'] ?? ''),
                'ritual'        => $yes($s['can_be_cast_as_ritual'] ?? $s['ritual'] ?? ''),
                'classes'       => (string) ($s['dnd_class'] ?? ''),
                'desc'          => trim((string) ($s['desc'] ?? '')),
                'higher_level'  => trim((string) ($s['higher_level'] ?? '')),
            ],
        ];
    }

    $index = "$root/spells/custom/custom_spells_index.js";
    if ($withCustom && is_file($index)) {
        foreach (adb_read_js_array($index) as $c) {
            $name = trim((string) ($c['name'] ?? ''));
            if ($name === '' || !preg_match('~file=([\w.-]+\.js)~', (string) ($c['htmlLink'] ?? ''), $m)) {
                continue;
            }
            $md = adb_custom_markdown((string) @file_get_contents("$root/spells/custom/{$m[1]}"));
            if ($md === null) {
                $warnings[] = "Skipped spell {$name}: spells/custom/{$m[1]} is missing or not in the custom format";
                continue;
            }
            $key = 'custom/' . $m[1];
            $out[$key] = [
                'key' => $key, 'name' => $name, 'source' => (string) ($c['source'] ?? 'Custom'), 'level' => (int) ($c['level'] ?? 0),
                'data' => [
                    'classes' => (string) ($c['classes'] ?? ''),
                    'desc' => trim((string) preg_replace('~\A\s*#\s+[^\n]*\n~', '', $md)), 'markdown_only' => true,
                ],
                'custom_folder' => true,
            ];
        }
    }
    return $out;
}
