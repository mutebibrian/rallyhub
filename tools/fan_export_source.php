<?php
/**
 * Makes a copy of the fan site's index.php (fan.rally-hub.app) with passwords
 * removed, plus the layout of its tables, so the page can be updated in GitHub.
 * Read-only: nothing on the fan site or in the database is changed.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/fan_export_source.php
 *   --fan-root=/var/www/fan.rally-hub.app    if the folder is not found by itself
 * Writes /root/fan_site_export.txt
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt  = getopt('', ['fan-root:']);
$root = $opt['fan-root'] ?? (is_dir('/var/www/fan.rally-hub.app') ? '/var/www/fan.rally-hub.app' : null);
if (!$root || !is_file("$root/index.php")) { fwrite(STDERR, "Fan site folder not found. Give it with --fan-root=/path\n"); exit(1); }

$secretWords = '/pass|pwd|secret|token|key|private|auth/i';
$mask = function (string $code) use ($secretWords): string {
    $out = [];
    foreach (preg_split('/\R/', $code) as $line) {
        // Lines that open a database connection or set a secret: blank every quoted string
        if (preg_match('/mysqli_connect|new\s+mysqli|new\s+PDO|define\s*\(\s*[\'"][A-Z_]*(PASS|USER|KEY|SECRET|TOKEN)/i', $line)
            || preg_match('/\$\w*(' . 'pass|pwd|secret|token|private' . ')\w*\s*=/i', $line)
            || preg_match('/[\'"]\w*(password|secret|private|token|api_?key)\w*[\'"]\s*=>/i', $line)) {
            $line = preg_replace('/([\'"])(?:\\\\.|(?!\1).)*\1/', "'***'", $line);
        }
        $out[] = $line;
    }
    return implode("\n", $out);
};

$report = "=== fan site: $root ===\n";
foreach (glob("$root/*") as $f) $report .= sprintf("  %-40s %8d bytes\n", basename($f), is_file($f) ? filesize($f) : 0);

// The page itself and any local PHP files it includes (config files are listed, not copied)
$files = ['index.php'];
$src = file_get_contents("$root/index.php");
if (preg_match_all('/(?:require|include)(?:_once)?\s*\(?\s*[\'"]([^\'"]+\.php)[\'"]/', $src, $m))
    foreach ($m[1] as $inc) $files[] = $inc;

$conn = null;
foreach (array_unique($files) as $f) {
    $path = $f[0] === '/' ? $f : "$root/$f";
    if (!is_file($path)) { $report .= "\n=== $f (not found) ===\n"; continue; }
    $code = file_get_contents($path);
    $isConfig = (bool)preg_match('/config|database|db|conn|secret/i', basename($f)) && $f !== 'index.php';
    $report .= "\n=== $f" . ($isConfig ? " (config: secret values removed)" : "") . " ===\n" . $mask($code) . "\n";
}

// Table layout, through the same connection the page uses (literal mysqli_connect / constants)
try {
    $h = $u = $p = $d = null;
    $all = '';
    foreach (array_unique($files) as $f) { $path = $f[0] === '/' ? $f : "$root/$f"; if (is_file($path)) $all .= file_get_contents($path) . "\n"; }
    if (preg_match('/mysqli_connect\s*\(\s*[\'"]([^\'"]*)[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]/', $all, $c)
        || preg_match('/new\s+mysqli\s*\(\s*[\'"]([^\'"]*)[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]/', $all, $c)) {
        [, $h, $u, $p, $d] = $c;
    } else {
        $v = [];
        foreach (['HOST', 'USER', 'PASS', 'NAME'] as $k)
            if (preg_match("/define\s*\(\s*['\"](?:DB_)?$k(?:WORD)?['\"]\s*,\s*['\"]([^'\"]*)['\"]/i", $all, $mm)) $v[$k] = $mm[1];
        if (count($v) === 4) [$h, $u, $p, $d] = [$v['HOST'], $v['USER'], $v['PASS'], $v['NAME']];
        if (preg_match_all('/\$(servername|host|db_host|username|user|db_user|password|db_pass|pass|dbname|db_name|database)\s*=\s*[\'"]([^\'"]*)[\'"]/i', $all, $vv, PREG_SET_ORDER)) {
            foreach ($vv as $x) { $n = strtolower($x[1]);
                if (in_array($n, ['servername','host','db_host'])) $h = $x[2];
                elseif (in_array($n, ['username','user','db_user'])) $u = $x[2];
                elseif (in_array($n, ['password','db_pass','pass'])) $p = $x[2];
                else $d = $x[2]; }
        }
    }
    if ($h !== null && $u !== null && $d !== null) {
        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @mysqli_connect($h, $u, (string)$p, $d);
    }
    if ($conn) {
        $report .= "\n=== database tables ===\n";
        $res = mysqli_query($conn, "SHOW TABLES");
        while ($r = mysqli_fetch_row($res)) {
            $t = $r[0];
            $cr = mysqli_fetch_row(mysqli_query($conn, "SHOW CREATE TABLE `$t`"));
            $n = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM `$t`"));
            $report .= "\n-- $t ({$n[0]} rows)\n" . preg_replace('/ AUTO_INCREMENT=\d+/', '', $cr[1]) . ";\n";
        }
        foreach (['rally_events', 'rally_stages'] as $t) {
            $res = @mysqli_query($conn, "SELECT * FROM `$t` WHERE rally_key='kcb_jinja_nrc8_2026'");
            if ($res) { $report .= "\n-- sample $t (Jinja)\n"; while ($r = mysqli_fetch_assoc($res)) $report .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"; }
        }
    } else $report .= "\n=== database tables: could not connect from the page's settings (layout not included) ===\n";
} catch (Throwable $e) { $report .= "\n=== database tables: " . $e->getMessage() . " ===\n"; }

// Last check: nothing that looks like a password is left
$report = preg_replace('/(password|passwd|pwd)(\s*[=:>]+\s*)([\'"])[^\'"]+\3/i', '$1$2$3***$3', $report);

$out = getenv('OUT') ?: '/root/fan_site_export.txt';
file_put_contents($out, $report);
chmod($out, 0600);
echo "Written $out (" . number_format(strlen($report)) . " bytes). Copy it to your computer and send it to Claude.\n";
