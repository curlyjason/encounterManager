<?php
declare(strict_types=1);

/**
 * Manage who can use the library. Run on the server:
 *   php bin/user.php add "Jason" --admin     make a user and print their key (shown only this once)
 *   php bin/user.php list
 *   php bin/user.php reset-key 2             a new key for user 2 (the old one stops working)
 *   php bin/user.php disable 2 | enable 2
 */
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line\n");
}
require __DIR__ . '/../lib/auth.php';

$cmd = $argv[1] ?? '';
$arg = $argv[2] ?? '';
switch ($cmd) {
    case 'add':
        if (trim($arg) === '') {
            exit("Usage: php bin/user.php add \"Name\" [--admin]\n");
        }
        $u = make_user($arg, in_array('--admin', $argv, true) ? 'admin' : 'member');
        echo "Added {$u['name']} ({$u['role']}, id {$u['id']}). Their library key:\n\n  {$u['key']}\n\n";
        echo "It's shown only now. Send it to them privately; they paste it into Encounter Manager's Setup.\n";
        break;
    case 'list':
        foreach (ldb()->query('SELECT id, name, role, disabled, created_at, last_seen FROM users ORDER BY id') as $u) {
            printf("%3d  %-20s %-7s %-9s added %s, last seen %s\n", $u['id'], $u['name'], $u['role'],
                $u['disabled'] ? 'disabled' : '', $u['created_at'], $u['last_seen'] ?? 'never');
        }
        break;
    case 'reset-key':
        echo "New key for user {$arg}:\n\n  " . reset_user_key((int) $arg) . "\n\n";
        break;
    case 'disable':
    case 'enable':
        ldb()->prepare('UPDATE users SET disabled = ? WHERE id = ?')->execute([$cmd === 'disable' ? 1 : 0, (int) $arg]);
        echo ucfirst($cmd) . "d user {$arg}\n";
        break;
    default:
        exit("Usage: php bin/user.php add|list|reset-key|disable|enable …\n");
}
