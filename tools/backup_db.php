<?php
/**
 * Database backup for Rally Hub.
 *
 *   php tools/backup_db.php                 one backup now
 *   php tools/backup_db.php --keep=48       keep the newest 48 backups (default 72)
 *   php tools/backup_db.php --dir=/path     where to write (default /var/backups/rallyhub)
 *
 * Writes a gzip'd mysqldump named rallyhub-YYYYmmdd-HHMMSS.sql.gz, checks it is
 * complete, and deletes the oldest backups beyond --keep. The password is passed
 * through a temporary option file, never on the command line.
 *
 * During the rally, run it every 30 minutes from cron (as root):
 *   (crontab -l; echo '*\/30 * * * * php /var/www/html/tools/backup_db.php >> /var/log/rallyhub-backup.log 2>&1') | crontab -
 * (remove the backslash before /30). Copy backups off the server too, e.g.:
 *   scp root@SERVER:/var/backups/rallyhub/rallyhub-*.sql.gz .
 *
 * Restore (only when you mean it, it overwrites the live data):
 *   gunzip -c /var/backups/rallyhub/rallyhub-YYYYmmdd-HHMMSS.sql.gz | mysql DBNAME
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$opt  = getopt('', ['keep::', 'dir::']);
$keep = max(1, (int)($opt['keep'] ?? 72));
$dir  = rtrim($opt['dir'] ?? '/var/backups/rallyhub', '/');

$cfg = is_file(__DIR__ . '/../config/database.php') ? __DIR__ . '/../config/database.php' : __DIR__ . '/../database.php';
ob_start(); require $cfg; ob_end_clean();
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $c) if (!defined($c)) { fwrite(STDERR, "$c not set in $cfg\n"); exit(1); }

if (!is_dir($dir) && !mkdir($dir, 0700, true)) { fwrite(STDERR, "Cannot create $dir\n"); exit(1); }
@chmod($dir, 0700);

$ini = tempnam(sys_get_temp_dir(), 'rhdb');
chmod($ini, 0600);
$q = fn($v) => '"' . addcslashes((string)$v, "\\\"") . '"';
file_put_contents($ini, "[client]\nhost=" . $q(DB_HOST) . "\nuser=" . $q(DB_USER) . "\npassword=" . $q(DB_PASS) . "\n");

$file = sprintf('%s/rallyhub-%s.sql.gz', $dir, date('Ymd-His'));
$cmd  = sprintf('mysqldump --defaults-extra-file=%s --single-transaction --quick --routines --triggers --events %s | gzip -6 > %s; echo "${PIPESTATUS[0]}"',
    escapeshellarg($ini), escapeshellarg(DB_NAME), escapeshellarg($file));
$status = trim((string)shell_exec('bash -c ' . escapeshellarg($cmd)));
unlink($ini);

// A complete mysqldump ends with "-- Dump completed".
$tail = (string)shell_exec('gunzip -c ' . escapeshellarg($file) . ' 2>/dev/null | tail -c 200');
if ($status !== '0' || strpos($tail, 'Dump completed') === false) {
    @unlink($file);
    fwrite(STDERR, date('c') . " BACKUP FAILED (mysqldump exit $status)\n");
    exit(1);
}
chmod($file, 0600);

$all = glob("$dir/rallyhub-*.sql.gz"); sort($all);
foreach (array_slice($all, 0, max(0, count($all) - $keep)) as $old) unlink($old);

printf("%s backup OK: %s (%.1f MB), %d kept\n", date('c'), $file, filesize($file) / 1048576, min(count($all), $keep));
