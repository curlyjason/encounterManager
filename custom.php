<?php
declare(strict_types=1);
require __DIR__ . '/lib/library.php';
require __DIR__ . '/lib/version.php';
require __DIR__ . '/lib/monster_tabs.php';

$v = fn(string $f) => filemtime(__DIR__ . '/assets/' . $f);
$connected = lib_configured();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create monsters · Encounter Manager</title>
    <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="assets/favicon-32.png" type="image/png" sizes="32x32">
    <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
    <meta name="theme-color" content="#7c3aed">
    <link rel="stylesheet" href="assets/app.css?v=<?= $v('app.css') ?>">
    <link rel="stylesheet" href="assets/setup.css?v=<?= $v('setup.css') ?>">
    <link rel="stylesheet" href="assets/statblock.css?v=<?= $v('statblock.css') ?>">
    <link rel="stylesheet" href="assets/custom.css?v=<?= $v('custom.css') ?>">
    <link rel="stylesheet" href="assets/monsters.css?v=<?= $v('monsters.css') ?>">
</head>
<body class="setup-page cm-page">
<main class="wizard">
    <?php monster_tabs('create'); ?>

    <?php if (!$connected): ?>
        <section class="step">
            <p>Custom monsters are kept in the <strong>shared monster library</strong>, so everyone in your group can use them.
                Connect to it in <a href="setup.php">⚙ Setup</a> first (you'll need an invite link from whoever runs it).</p>
        </section>
    <?php else: ?>

    <p class="intro">Monsters you make here go into the shared library: they show up in monster search for everyone in your
        group, unless you keep one to yourself. Make one with the form, write or paste its stat block, or add the
        <code>.js</code> and <code>.md</code> files you already have.</p>

    <!-- The list -->
    <section class="step" id="cm-list-step">
        <div class="cm-list-head">
            <h2>In the library</h2>
            <span class="cm-list-actions">
                <input id="cm-filter" type="search" placeholder="Filter…" aria-label="Filter custom monsters">
                <button id="btn-ai-create" hidden>Create with Claude…</button>
                <button id="btn-ai" hidden>Read with Claude…</button>
                <button id="btn-files">Add from files…</button>
                <button id="btn-new" class="primary">+ New monster</button>
            </span>
        </div>
        <table class="cm-table">
            <thead><tr><th>Name</th><th>CR</th><th>Type</th><th>Source</th><th>Who sees it</th><th></th></tr></thead>
            <tbody id="cm-rows"><tr><td colspan="6" class="muted">Loading…</td></tr></tbody>
        </table>
        <p id="cm-list-result" class="result" hidden></p>
    </section>

    <!-- Add from files -->
    <section class="step" id="cm-files" hidden>
        <div class="cm-list-head">
            <h2>Add from files</h2>
            <button class="linkish" id="btn-files-close">Close</button>
        </div>
        <p>Pick or drop stat block files: the 5e Artisanal Database's custom monster files (<code>.js</code>) or Markdown
            (<code>.md</code>, <code>.txt</code>). Each needs a first line like <code># Goblin Boss</code>. You don't need
            <code>custom_monster_index.js</code>: AC, HP, CR and the rest are read from the stat blocks.</p>
        <div class="cm-drop" tabindex="0">
            <strong>Drop files here</strong> or <label class="linkish">choose files<input id="cm-file-input" type="file"
                multiple accept=".js,.md,.markdown,.txt,text/markdown,text/plain,text/javascript" hidden></label>
        </div>
        <table class="cm-table" id="cm-file-table" hidden>
            <thead><tr><th><input type="checkbox" id="cm-file-all" checked aria-label="Add all"></th><th>Name</th><th>CR</th><th>AC</th>
                <th>HP</th><th>Type</th><th>File</th><th></th></tr></thead>
            <tbody id="cm-file-rows"></tbody>
        </table>
        <div id="cm-file-go" class="cm-save-row" hidden>
            <label>Who sees them
                <select id="cm-file-private"><option value="0">Everyone in the library</option><option value="1">Only me</option></select></label>
            <button id="btn-file-add" class="primary">Add to the library</button>
        </div>
        <p id="cm-files-result" class="result" hidden></p>
    </section>

    <!-- Read with Claude -->
    <section class="step" id="cm-ai" hidden>
        <div class="cm-list-head">
            <h2 id="cm-ai-title">Read a stat block with Claude</h2>
            <button class="linkish" id="btn-ai-close">Close</button>
        </div>
        <p><span id="cm-ai-intro">Give Claude a web page, a PDF, a screenshot or the stat block's text. It fills in the
            form for you to check and save.</span> <span id="cm-ai-left" class="muted"></span></p>
        <span class="cm-tabs" role="tablist" id="cm-ai-tabs">
            <button role="tab" data-ai="file" class="on" aria-selected="true">Picture or PDF</button>
            <button role="tab" data-ai="url" aria-selected="false">Web page</button>
            <button role="tab" data-ai="text" aria-selected="false">Text</button>
            <button role="tab" data-ai="describe" aria-selected="false">Describe a new one</button>
        </span>
        <div class="cm-ai-pane" data-pane="file">
            <div class="cm-drop cm-ai-drop" tabindex="0">
                <strong>Drop a picture or PDF here</strong>, <label class="linkish">choose one<input id="cm-ai-file" type="file"
                    accept="image/png,image/jpeg,image/gif,image/webp,application/pdf" hidden></label>,
                or paste a screenshot (⌘V / Ctrl+V)
                <div id="cm-ai-picked" class="cm-ai-picked" hidden></div>
            </div>
            <p class="muted small">For a big book, save just the pages you need as a PDF first (or take a screenshot).</p>
        </div>
        <div class="cm-ai-pane" data-pane="url" hidden>
            <label class="cm-field"><span>Address of the page</span>
                <input id="cm-ai-url" type="url" placeholder="https://…"></label>
            <p class="muted small">Pages that need you to sign in (like D&amp;D Beyond) won't work: take a screenshot instead.</p>
        </div>
        <div class="cm-ai-pane" data-pane="text" hidden>
            <label class="cm-field"><span>The stat block's text</span>
                <textarea id="cm-ai-text" rows="8" placeholder="Paste it here, in any layout"></textarea></label>
        </div>
        <div class="cm-ai-pane" data-pane="describe" hidden>
            <label class="cm-field"><span>Describe the monster</span>
                <textarea id="cm-ai-describe" rows="5" maxlength="4000"
                    placeholder="e.g. A swamp hag who rides a giant snapping turtle and curses travelers with rot. A solo boss for four 5th-level characters."></textarea></label>
            <label class="cm-field cm-ai-cr"><span>Challenge rating</span>
                <select id="cm-ai-cr"><option value="">Let Claude pick</option></select></label>
            <p class="muted small">Say what it is, how it fights and anything it must have. Claude designs an original
                monster balanced for its CR, and you check and edit it before saving.</p>
        </div>
        <label class="cm-field cm-ai-hint"><span>Which monster? <span class="muted">(optional, if there's more than one)</span></span>
            <input id="cm-ai-hint" placeholder="e.g. the Young Green Dragon"></label>
        <div class="cm-save-row">
            <button id="btn-ai-go" class="primary">Read it</button>
            <span id="cm-ai-busy" class="muted small" hidden>Claude is reading… this can take a minute.</span>
        </div>
        <p id="cm-ai-result" class="result" hidden></p>
        <table class="cm-table" id="cm-ai-table" hidden>
            <thead><tr><th>Found</th><th>CR</th><th>AC</th><th>HP</th><th>Type</th><th></th></tr></thead>
            <tbody id="cm-ai-rows"></tbody>
        </table>
    </section>

    <!-- The editor -->
    <section class="step" id="cm-editor" hidden>
        <div class="cm-list-head">
            <h2 id="cm-editor-title">New monster</h2>
            <span class="cm-tabs" role="tablist">
                <button role="tab" data-tab="form" class="on" aria-selected="true">Form</button>
                <button role="tab" data-tab="md" aria-selected="false">Markdown</button>
            </span>
        </div>
        <p id="cm-detached" class="small cm-note" hidden>This monster is being edited as Markdown (it was changed by hand or added from a file), so the
            form doesn't match it. Saving keeps the Markdown. <button class="linkish" id="btn-reattach">Start over from the form</button></p>
        <p id="cm-readonly" class="small cm-note" hidden>Only the person who made this monster (or an admin) can change it.
            <button class="linkish" id="btn-copy">Make your own copy</button></p>

        <div class="cm-split">
            <div class="cm-edit">
                <form id="cm-form" autocomplete="off" novalidate></form>
                <div id="cm-md-wrap" hidden>
                    <textarea id="cm-md" spellcheck="false" aria-label="Stat block Markdown"></textarea>
                    <p class="muted small">Markdown, as in the 5e Artisanal Database: <code># Name</code> first, then lines like
                        <code>- **Armor Class:** 15</code>, <code>- **Hit Points:** 45 (7d8 + 14)</code> and
                        <code>- **CR** 2 (XP 450)</code>. Spell names in it get hover boxes.</p>
                </div>
            </div>
            <div class="cm-preview-wrap">
                <div class="muted small cm-preview-label">Preview</div>
                <div id="cm-preview" class="cm-preview"></div>
                <ul id="cm-problems" class="cm-problems" hidden></ul>
            </div>
        </div>

        <div class="cm-save-row">
            <label>Who sees it
                <select id="cm-private"><option value="0">Everyone in the library</option><option value="1">Only me</option></select></label>
            <button id="btn-save" class="primary">Save to the library</button>
            <button id="btn-cancel">Close</button>
            <span class="cm-spacer"></span>
            <button id="btn-export" title="Download it as a 5e Artisanal Database custom monster file">Download .js</button>
            <button id="btn-remove" class="danger-text" hidden>Remove from the library</button>
        </div>
        <p id="cm-editor-result" class="result" hidden></p>
    </section>

    <p class="muted small">Only share monsters you made yourself or that come from an open license (SRD, OGL, Creative Commons).
        Monsters copied from a book or website you paid for should stay <em>Only me</em>.</p>
    <?php endif; ?>
</main>
<?php if ($connected): ?>
<script src="assets/vendor/showdown.min.js"></script>
<script src="assets/statblock.js?v=<?= $v('statblock.js') ?>"></script>
<script src="assets/custom.js?v=<?= $v('custom.js') ?>"></script>
<?php endif; ?>
<script src="assets/tooltip.js?v=<?= filemtime(__DIR__ . '/assets/tooltip.js') ?>"></script>
</body>
</html>
