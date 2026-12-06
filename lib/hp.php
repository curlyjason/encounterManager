<?php
declare(strict_types=1);

/**
 * Hit dice: a monster's stat block gives its average HP and the dice behind it, e.g. "Hit Points: 7 (2d6)".
 * These turn the dice into the average, the most it can be, or a fresh roll.
 */

/** "2d6 + 4" → [2, 6, 4], or null if it isn't a sensible hit-dice formula. */
function hp_dice_parse(?string $s): ?array
{
    if ($s === null || !preg_match('~^\s*(\d{1,3})\s*d\s*(\d{1,3})\s*(?:([+\-−–])\s*(\d{1,5}))?\s*$~u', $s, $m)) {
        return null;
    }
    $n = (int) $m[1];
    $die = (int) $m[2];
    $mod = isset($m[4]) && $m[4] !== '' ? (int) $m[4] * ($m[3] === '+' ? 1 : -1) : 0;
    if ($n < 1 || $n > 200 || $die < 2 || $die > 100) {
        return null;
    }
    return [$n, $die, $mod];
}

/** The dice as the app writes them: "2d6", "33d20+330", "4d8-4". */
function hp_dice_text(array $d): string
{
    [$n, $die, $mod] = $d;
    return "{$n}d{$die}" . ($mod ? ($mod > 0 ? "+$mod" : (string) $mod) : '');
}

/** The hit dice in a stat block's Markdown ("**Hit Points:** 7 (2d6)" and the like), or null. */
function hp_dice_from_markdown(?string $md): ?string
{
    if ($md === null || !preg_match('~(?:Hit\s+Points|\bHP)\W{0,6}\d+\s*\(([^)]{3,30})\)~i', $md, $m)) {
        return null;
    }
    $d = hp_dice_parse($m[1]);
    return $d ? hp_dice_text($d) : null;
}

function hp_dice_avg(array $d): int
{
    [$n, $die, $mod] = $d;
    return max(1, intdiv($n * ($die + 1), 2) + $mod);
}

function hp_dice_max(array $d): int
{
    [$n, $die, $mod] = $d;
    return max(1, $n * $die + $mod);
}

function hp_dice_roll(array $d): int
{
    [$n, $die, $mod] = $d;
    $t = $mod;
    for ($i = 0; $i < $n; $i++) {
        $t += random_int(1, $die);
    }
    return max(1, $t);
}
