<?php
declare(strict_types=1);

/** The header the three monster pages share: Browse (monsters.php), Create (custom.php) and Images (images.php). */
function monster_tabs(string $on): void
{
    $tabs = [
        'browse' => ['monsters.php', 'Browse', 'Every monster, with filters and its stat block'],
        'create' => ['custom.php', 'Create', 'Make your own monsters, or have Claude read or design one'],
        'images' => ['images.php', 'Images', 'Add, share and import monster art'],
    ];
    echo '<header class="wiz-head mon-head"><h1>Monsters</h1><a href="./" class="muted">← Back to encounters</a></header>';
    echo '<nav class="mon-tabs" aria-label="Monster pages">';
    foreach ($tabs as $id => [$href, $label, $title]) {
        $cur = $id === $on ? ' class="on" aria-current="page"' : '';
        echo "<a href=\"$href\"$cur title=\"" . htmlspecialchars($title) . "\">$label</a>";
    }
    echo '</nav>';
}
