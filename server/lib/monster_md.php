<?php
declare(strict_types=1);

/**
 * Reads the numbers search needs (name, type, AC, HP, initiative, CR, legendary) out of a Markdown stat block.
 * The stat block is the source of truth for custom monsters: these are always recomputed from it.
 *
 * Tolerant of the formats in the 5e Artisanal Database and of hand-written ones:
 *   - **Armor Class:** 20   /   - **Armor Class** 13 (natural armor)
 *   - **Challenge** 2 (450 XP)   /   - **CR** 21 (XP 33,000)   /   - **Challenge Rating:** 1/4
 *   - **Initiative**: +17 (27)   (otherwise worked out from DEX)
 */

const MD_CREATURE_TYPES = ['Aberration', 'Beast', 'Celestial', 'Construct', 'Dragon', 'Elemental', 'Fey', 'Fiend',
    'Giant', 'Humanoid', 'Monstrosity', 'Ooze', 'Plant', 'Undead'];

/** The value after a bold label, e.g. md_field($md, 'Armor Class') → "20 (natural armor)". */
function md_field(string $md, string $labels): ?string
{
    if (preg_match('~^\s*(?:[-*]\s*)?\*\*(?:' . $labels . ')\s*:?\s*\*\*\s*:?\s*(.+)$~mi', $md, $m)) {
        return trim(preg_replace('~\s+\*\*.*$~', '', $m[1])); // "2 (450 XP) **Proficiency Bonus** +2" → "2 (450 XP)"
    }
    return null;
}

function md_int(?string $s): ?int
{
    return $s !== null && preg_match('~([+\-−]?\s*\d+)~u', $s, $m) ? (int) str_replace(['−', ' '], ['-', ''], $m[1]) : null;
}

/** "1/4" → 0.25, "21 (XP 33,000)" → 21.0 */
function md_cr(?string $s): ?float
{
    if ($s === null || !preg_match('~^\s*(\d+)(?:\s*/\s*(\d+))?~', $s, $m)) {
        return null;
    }
    $cr = isset($m[2]) && $m[2] !== '' && (int) $m[2] > 0 ? (int) $m[1] / (int) $m[2] : (float) $m[1];
    return $cr >= 0 && $cr <= 30 ? $cr : null;
}

/** DEX modifier from either stat table style. */
function md_dex_mod(string $md): ?int
{
    // 2024: | DEX | 16 | +3 | +10 |
    if (preg_match('~^\|\s*DEX\s*\|\s*(\d+)\s*\|\s*([+\-−]?\d+)~mi', $md, $m)) {
        return md_int($m[2]);
    }
    // 2014: header row | STR | DEX | … then | 21 (+5) | 9 (−1) | …
    if (preg_match('~^\|\s*STR\s*\|\s*DEX\s*\|.*\n\|[\s|:-]+\|\s*\n\|\s*[^|]*\|\s*([^|]*)\|~mi', $md, $m)) {
        if (preg_match('~\(([+\-−]?\d+)\)~u', $m[1], $mm)) {
            return md_int($mm[1]);
        }
        if (preg_match('~^\s*(\d+)\s*$~', $m[1], $mm)) {
            return intdiv((int) $mm[1] - 10 - ((int) $mm[1] < 10 ? 1 : 0), 2);
        }
        return md_int($m[1]); // Black Flag lists modifiers only
    }
    return null;
}

/**
 * Everything the library indexes, from the Markdown.
 * Returns ['name','type','cr','ac','hp','init','legendary','source','problems' => [...]].
 */
function parse_monster_md(string $md): array
{
    $md = str_replace("\r\n", "\n", $md);
    $problems = [];
    $name = preg_match('~^\s*#\s+(.+?)\s*$~m', $md, $m) ? trim(strip_tags($m[1]), " *_") : '';
    if ($name === '') {
        $problems[] = 'It needs a name: a first line like “# Goblin Boss”';
    }

    // The line under the name: "*Medium Undead (Wizard), Neutral Evil*" or "Huge Fiend (Demon), Chaotic Evil".
    $type = '';
    if (preg_match('~^\s*#\s+.+\n+\s*([^\n#|\-][^\n]*)~m', $md, $m)) {
        $line = str_replace(['*', '_'], '', $m[1]);
        foreach (MD_CREATURE_TYPES as $t) {
            if (preg_match('~\b' . $t . 's?\b~i', $line)) {
                $type = $t;
                if (preg_match('~\b' . $t . 's?\s*(\([^)]*\))~i', $line, $mm)) {
                    $type .= ' ' . $mm[1];
                }
                break;
            }
        }
        if ($type === '' && preg_match('~swarm~i', $line)) {
            $type = 'Swarm';
        }
    }

    $ac = md_int(md_field($md, 'Armor Class|AC'));
    $hp = md_int(md_field($md, 'Hit Points|HP'));
    $cr = md_cr(md_field($md, 'Challenge Rating|Challenge|CR'));
    $init = md_int(md_field($md, 'Initiative'));
    $init ??= md_dex_mod($md);
    $source = md_field($md, 'Source');
    $source = $source === null ? null : trim(preg_replace('~,\s*page\s+\d+.*$~i', '', strip_tags($source)));

    if ($ac === null) {
        $problems[] = 'No Armor Class found (a line like “- **Armor Class** 15”)';
    }
    if ($hp === null) {
        $problems[] = 'No Hit Points found (a line like “- **Hit Points** 45 (7d8 + 14)”)';
    }
    if ($cr === null) {
        $problems[] = 'No Challenge Rating found (a line like “- **CR** 2 (XP 450)”)';
    }
    return [
        'name'      => $name,
        'type'      => $type,
        'cr'        => $cr,
        'ac'        => $ac,
        'hp'        => $hp ?? 0,
        'init'      => $init ?? 0,
        'legendary' => (bool) preg_match('~^\s*#+\s*Legendary Actions~mi', $md),
        'source'    => $source,
        'problems'  => $problems,
    ];
}

/** "Goblin Boss!" → "goblin-boss" */
function md_slug(string $name): string
{
    $s = strtolower(trim((string) preg_replace('~[^A-Za-z0-9]+~', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name), '-'));
    return substr($s !== '' ? $s : 'monster', 0, 60);
}
