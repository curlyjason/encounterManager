<?php
declare(strict_types=1);
require __DIR__ . '/lib/library.php';
require __DIR__ . '/lib/version.php';
require __DIR__ . '/lib/monster_tabs.php';

$v = fn(string $f) => filemtime(__DIR__ . '/assets/' . $f);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Monsters · Encounter Manager</title>
    <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="assets/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
    <meta name="theme-color" content="#7c3aed">
    <link rel="stylesheet" href="assets/app.css?v=<?= $v('app.css') ?>">
    <link rel="stylesheet" href="assets/setup.css?v=<?= $v('setup.css') ?>">
    <link rel="stylesheet" href="assets/statblock.css?v=<?= $v('statblock.css') ?>">
    <link rel="stylesheet" href="assets/monsters.css?v=<?= $v('monsters.css') ?>">
</head>
<body class="setup-page mon-page">
<main class="mon-main">
    <?php monster_tabs('browse'); ?>

    <section id="mon-fill" class="step mon-fill" hidden>
        <p><strong id="mon-fill-count"></strong> shared monsters don't have environments yet.
            Claude can fill them in from their stat blocks (about 2–4 cents per 25 monsters, on the library's
            Anthropic account); anyone can correct them afterwards.</p>
        <p><button id="btn-fill" class="primary" title="Claude reads each stat block and suggests where it lives, 25 at a time">Fill them in with Claude</button>
            <button id="btn-fill-stop" hidden title="Stop after the current batch; what’s done is kept">Stop</button>
            <span id="mon-fill-progress" class="muted small"></span></p>
    </section>

    <div class="mon-layout">
        <section class="mon-list">
            <div class="mon-filters">
                <input id="f-q" type="search" placeholder="Search by name…" aria-label="Search by name" autocomplete="off" title="Shows monsters whose name contains this">
                <label title="Lowest challenge rating to show">CR <select id="f-crmin" aria-label="Lowest CR"></select></label>
                <label title="Highest challenge rating to show">to <select id="f-crmax" aria-label="Highest CR"></select></label>
                <select id="f-type" aria-label="Type" title="Creature type: beast, dragon, undead…"><option value="">Any type</option></select>
                <select id="f-env" aria-label="Environment" title="Where it lives. Monsters marked Any show up in every environment"><option value="">Any environment</option></select>
                <select id="f-src" aria-label="Source" title="The book or collection it comes from"><option value="">Any source</option></select>
                <label class="mon-check" title="Only monsters with legendary actions"><input type="checkbox" id="f-leg"> Legendary</label>
                <label class="mon-check" title="Only monsters with a picture"><input type="checkbox" id="f-art"> Has art</label>
                <label class="mon-check" title="Only custom monsters (yours and the library’s)"><input type="checkbox" id="f-custom"> Custom</label>
                <button id="f-clear" class="linkish" title="Reset every filter">Clear</button>
            </div>
            <p class="mon-count muted small"><span id="mon-count">Loading…</span></p>
            <table class="mon-table">
                <thead><tr>
                    <th data-sort="n" title="Sort by name (click again to reverse)">Name</th><th data-sort="cr" title="Sort by challenge rating (click again to reverse)">CR</th><th data-sort="t" title="Sort by creature type (click again to reverse)">Type</th>
                    <th class="mon-env-col" title="Where it lives. Open a monster to change these">Environments</th><th data-sort="s" title="Sort by source book (click again to reverse)">Source</th>
                </tr></thead>
                <tbody id="mon-rows"></tbody>
            </table>
            <div id="mon-more" class="mon-more muted small" hidden>Loading more…</div>
        </section>

        <aside class="mon-side" id="mon-side">
            <div id="mon-side-empty" class="mon-side-empty muted">Pick a monster to see its stat block.</div>
            <div id="mon-envbox" class="mon-envbox" hidden>
                <div class="mon-envhead"><strong>Where it lives</strong> <span id="mon-envwho" class="muted small"></span></div>
                <div id="mon-envchips" class="mon-chips" role="group" aria-label="Environments"></div>
                <div class="mon-envsave" id="mon-envsave" hidden>
                    <button id="btn-env-save" class="primary" title="Save these environments for everyone in the library">Save</button> <button id="btn-env-undo" class="linkish" title="Go back to the saved environments">Cancel</button>
                    <span class="muted small">Everyone in the library sees the change.</span>
                </div>
                <details id="mon-envhist" hidden><summary class="small" title="Who changed these environments, and when">Earlier versions</summary><ul id="mon-envhist-list"></ul></details>
                <p id="mon-envmsg" class="result small" hidden></p>
            </div>
            <div id="mon-sb"></div>
        </aside>
    </div>
</main>
<script src="assets/vendor/showdown.min.js"></script>
<script src="assets/statblock.js?v=<?= $v('statblock.js') ?>"></script>
<script src="assets/monsters.js?v=<?= $v('monsters.js') ?>"></script>
<script src="assets/tooltip.js?v=<?= filemtime(__DIR__ . '/assets/tooltip.js') ?>"></script>
</body>
</html>
