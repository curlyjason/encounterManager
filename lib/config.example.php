<?php
/**
 * You normally don't need this file: open setup.php (⚙ Setup in the app) and it writes lib/config.php for you.
 *
 * To configure by hand instead, copy this file to lib/config.php.
 * lib/ is kept private (.htaccess / router.php), and config.php is git-ignored.
 * Token: https://www.notion.so/profile/integrations → New integration (Internal), capability "Read content".
 * Then in Notion open each database → ••• → Connections → add the integration.
 * Ids are easiest to get by running setup.php once; 'database' is the id in the database's URL.
 */
return [
    'notion_token' => '',   // starts with "ntn_" or "secret_"

    // One entry per campaign = one Notion database of player characters.
    // 'columns' maps what the app needs to your column names ('' = not used).
    'campaigns' => [
        'my-campaign' => [
            'name'        => 'My Campaign',
            'data_source' => '00000000-0000-0000-0000-000000000000',
            'database'    => '00000000-0000-0000-0000-000000000000',
            'columns'     => [
                'name' => 'Name', 'player' => 'Player', 'level' => 'Level', 'ac' => 'AC',
                'hp_max' => 'Max HP', 'init_mod' => 'Init Mod', 'link' => 'Link',
            ],
        ],
    ],

    // Search monsters in a local copy of Sly Flourish's 5e Artisanal Database instead of Notion (optional).
    // Set it in Setup ("Monsters from the 5e Artisanal Database"). path: the 5eADB folder on this computer.
    // url (optional): its own web address, if it has one; otherwise Encounter Manager serves the stat blocks itself.
    // 'adb' => [
    //     'path' => '/Users/you/Documents/5e_artisanal_database',
    //     'url'  => 'http://localhost/5e_artisanal_database',
    // ],

    // A shared library server (see server/README.md) that monsters and spells sync from (optional).
    // Set it in Setup ("Shared monster library"). While it's set, it's used instead of 'adb' for monsters and spells.
    // 'library' => [
    //     'url' => 'https://library.example.com',
    //     'key' => 'eml_…',   // your own key, from whoever runs the library
    // ],

    // Monster database in Notion (optional; not used for monster search while 'adb' or 'library' is set).
    'monsters' => [
        'data_source' => '00000000-0000-0000-0000-000000000000',
        'database'    => '00000000-0000-0000-0000-000000000000',
        'columns'     => [
            'name' => 'Name', 'cr' => 'CR', 'ac' => 'AC', 'hp_max' => 'Hit Points', 'init_mod' => 'Initiative',
            'type' => 'Type', 'source' => 'Source', 'legendary' => 'Legendary',
        ],
        'types' => ['cr' => 'number'],   // 'number', 'formula' or text; numbers make CR searches fastest
    ],
];
