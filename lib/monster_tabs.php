<?php
declare(strict_types=1);

/** The Monsters claw marks (the same as the button on the encounters page), drawn in the text's colour. */
const MONSTER_ICON = '<svg class="mon-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.2"'
    . ' stroke-linecap="round"><path d="M13 2.5C11 8 7.5 13 3 16.5"/><path d="M18 4.5C15.5 10.5 11.5 15.5 6 19.5"/>'
    . '<path d="M21.5 8.5C19.5 13.5 16 17.5 11 21"/></svg>';

/** The header the three monster pages share: Browse (monsters.php), Create (custom.php) and Images (images.php). */
function monster_tabs(string $on): void
{
    $tabs = [
        'browse' => ['monsters.php', 'Browse', 'Every monster, with filters and its stat block'],
        'create' => ['custom.php', 'Create', 'Make your own monsters, or have Claude read or design one'],
        'images' => ['images.php', 'Images', 'Add, share and import monster art'],
    ];
    echo '<header class="wiz-head mon-head"><h1>' . MONSTER_ICON . 'Monsters</h1><a href="./" class="muted" title="Back to your encounter list">← Back to encounters</a></header>';
    echo '<nav class="mon-tabs" aria-label="Monster pages">';
    foreach ($tabs as $id => [$href, $label, $title]) {
        $cur = $id === $on ? ' class="on" aria-current="page"' : '';
        echo "<a href=\"$href\"$cur title=\"" . htmlspecialchars($title) . "\">$label</a>";
    }
    echo '</nav>';
}
