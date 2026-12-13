<?php
declare(strict_types=1);

/*
 * CLI-only seed: creates the first Super Admin account in Firestore.
 *
 * Usage:
 *   php firestore-seed.php [username] [password]
 * Defaults: admin / admin123 (CHANGE the password immediately after
 * first login, and set the separate second password the app prompts for).
 *
 * Refuses to run when any user already exists, unless --force is passed,
 * so it can never silently reset a live system.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/store.php';

$args = array_slice($argv ?? [], 1);
$force = in_array('--force', $args, true);
$args = array_values(array_filter($args, static fn($a) => $a !== '--force'));
$username = trim((string)($args[0] ?? 'admin'));
$password = (string)($args[1] ?? 'admin123');

if ($username === '' || strlen($username) > 50 || $password === '') {
    fwrite(STDERR, "Usage: php firestore-seed.php [username] [password] [--force]\n");
    exit(2);
}

try {
    fb_ping();
    $existing = store_list_users();
    if ($existing !== [] && !$force) {
        fwrite(STDERR, 'Users already exist (' . count($existing) . '); seed refused. Pass --force to create another Super Admin anyway.' . "\n");
        exit(1);
    }
    $user = store_create_user([
        'username' => $username,
        'password' => password_hash($password, PASSWORD_DEFAULT),
        'full_name' => 'System Administrator',
        'role' => 'Super Admin',
    ]);
    echo "Super Admin created: {$user['username']} (id: {$user['id']})\n";
    echo "Sign in with the password you provided, then set your second password when prompted.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}
