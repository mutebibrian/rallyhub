<?php
/**
 * Set or change a built-in Rally Hub account password (admin / organiser / marshal, or a new one).
 * Stored as a bcrypt hash in config/users.php (git-ignored). Run on the server:
 *
 *   php tools/set_password.php admin
 *   php tools/set_password.php organiser
 *   php tools/set_password.php marshal
 *   php tools/set_password.php jane coc "Jane Doe"      (new account: username role "Full name")
 *   php tools/set_password.php --remove jane
 *
 * Once config/users.php exists, ONLY the accounts in it can sign in with these
 * built-in logins (the old passwords written in the code stop working).
 * Roles: admin, coc, organiser, marshal.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$file = dirname(__DIR__) . '/config/users.php';
$users = is_readable($file) ? (require $file) : [];
if (!is_array($users)) $users = [];
$defaults = [
    'admin'     => ['role' => 'admin',     'name' => 'Administrator'],
    'organiser' => ['role' => 'organiser', 'name' => 'Event Organiser'],
    'marshal'   => ['role' => 'marshal',   'name' => 'TC Marshal'],
];
$args = array_slice($argv, 1);
if (!$args) { fwrite(STDERR, "Usage: php tools/set_password.php <username> [role] [\"Full name\"]   |   --remove <username>\n"); exit(1); }

if ($args[0] === '--remove') {
    $u = $args[1] ?? '';
    unset($users[$u]);
    save($file, $users);
    echo "Removed '$u'.\n";
    exit(0);
}

$u = strtolower(trim($args[0]));
if (!preg_match('/^[a-z0-9_.-]{2,40}$/', $u)) { fwrite(STDERR, "Username: 2-40 letters, digits, . _ -\n"); exit(1); }
$role = $args[1] ?? ($users[$u]['role'] ?? ($defaults[$u]['role'] ?? ''));
$name = $args[2] ?? ($users[$u]['name'] ?? ($defaults[$u]['name'] ?? $u));
if (!in_array($role, ['admin', 'coc', 'organiser', 'marshal'], true)) { fwrite(STDERR, "Role must be admin, coc, organiser or marshal.\n"); exit(1); }

$pw = prompt("New password for $u ($role): ");
if (strlen($pw) < 10) { fwrite(STDERR, "Use at least 10 characters.\n"); exit(1); }
if (prompt("Repeat password: ") !== $pw) { fwrite(STDERR, "Passwords don't match.\n"); exit(1); }

$users[$u] = ['hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => $role, 'name' => $name];
save($file, $users);
echo "Saved. '$u' can now sign in with the new password.\n";
if (count($users) === 1) echo "Note: only accounts in config/users.php can sign in now - set the others too (admin, organiser, marshal).\n";

function prompt(string $label): string {
    echo $label;
    if (function_exists('posix_isatty') && posix_isatty(STDIN)) system('stty -echo');
    $v = rtrim((string)fgets(STDIN), "\r\n");
    if (function_exists('posix_isatty') && posix_isatty(STDIN)) { system('stty echo'); echo "\n"; }
    return $v;
}
function save(string $file, array $users): void {
    $php = "<?php\n// Built-in Rally Hub accounts (bcrypt hashes). Managed by tools/set_password.php - never commit.\nreturn " . var_export($users, true) . ";\n";
    $old = umask(027);
    file_put_contents($file, $php, LOCK_EX);
    umask($old);
    @chmod($file, 0640);
    @chgrp($file, 'www-data');
}
