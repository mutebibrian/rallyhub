<?php
/**
 * Fills the fan site's viewing points (fan.rally-hub.app, table viewing_points) for one rally from
 * the tracking data: the official spectator points (kml/spectators/<event>.kml) with the stages they
 * overlook and first-car times, the service park / regroup / parking, and each stage's START and
 * FLYING FINISH (FF).
 *
 * The fan site is a separate copy with its own database; its folder is found from the web server
 * config (or give it with --fan-root). Only the rows this tool writes are replaced on a re-run;
 * other viewing points of the rally are left alone.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/fan_viewing_points.php --event=14 --rally=kcb_jinja_nrc8_2026            # preview
 *   php tools/fan_viewing_points.php --event=14 --rally=kcb_jinja_nrc8_2026 --apply
 * Options:
 *   --fan-root=/var/www/fan   the fan site's folder (the one with index.php and config/database.php)
 *   --no-stages               leave out the stage START / FF points
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// ── Child mode: runs inside the fan site's folder with its database config ──
if (($argv[1] ?? '') === '--fan-import') {
    $apply = ($argv[2] ?? '') === 'apply';
    $in = json_decode(stream_get_contents(STDIN), true);
    error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
    $pdo = null;
    foreach (array_unique(array_merge(['config/database.php', 'config/databas.php', 'config/db.php', 'db.php', 'config.php', 'includes/config.php'], glob('config/*.php') ?: [])) as $f) if (is_file($f) && basename($f) !== 'vapid.php') {
        ob_start(); try { require $f; } catch (Throwable $e) {} ob_end_clean();
        if (isset($pdo) && $pdo instanceof PDO) break;
        if (defined('DB_HOST') && defined('DB_NAME')) {
            $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', defined('DB_USER') ? DB_USER : '', defined('DB_PASS') ? DB_PASS : ''); break;
        }
        foreach (['db_host' => 'db_name', 'host' => 'dbname', 'servername' => 'dbname'] as $hv => $nv) if (isset($$hv, $$nv)) {
            $pdo = new PDO("mysql:host={$$hv};dbname={$$nv};charset=utf8mb4", $username ?? $db_user ?? $user ?? '', $password ?? $db_pass ?? $pass ?? ''); break 2; }
    }
    if (!$pdo instanceof PDO) { echo "!! Could not open the fan site's database from " . getcwd() . " (no database settings found in its config folder)\n"; exit(2); }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    echo "Fan site: " . getcwd() . ", database " . $pdo->query("SELECT DATABASE()")->fetchColumn() . "\n";
    $rk = $in['rally'];
    $ev = $pdo->prepare("SELECT * FROM rally_events WHERE rally_key = ?"); $ev->execute([$rk]); $ev = $ev->fetch();
    if (!$ev) { echo "!! No rally '$rk' on the fan site. Rally keys there:\n";
        foreach ($pdo->query("SELECT rally_key FROM rally_events ORDER BY id DESC LIMIT 15") as $r) echo "     {$r['rally_key']}\n"; exit(2); }
    echo "Rally: $rk (" . ($ev['name'] ?? $ev['event_name'] ?? '') . ")\n";
    $cols = []; foreach ($pdo->query("SHOW COLUMNS FROM viewing_points") as $c) $cols[$c['Field']] = $c;
    // point_type may be an ENUM: use a value it allows
    $allowed = null;
    if (isset($cols['point_type']) && preg_match("/^enum\((.*)\)$/i", $cols['point_type']['Type'], $m)) $allowed = array_map(fn($v) => trim($v, "'"), str_getcsv($m[1], ',', "'"));
    // START / FF points need a 'stage' type: added to the list if point_type is an ENUM without it
    $needStage = $allowed !== null && !in_array('stage', $allowed, true) && in_array('stage', array_column($in['points'], 'point_type'), true);
    if ($needStage) { echo "~ point_type gets a new value 'stage' (for stage START / FF points)\n"; $allowed[] = 'stage'; }
    $type = function ($t) use ($allowed) { if ($allowed === null || in_array($t, $allowed, true)) return $t;
        foreach ([$t, 'other', 'spectator'] as $a) if (in_array($a, $allowed, true)) return $a; return $allowed[0]; };
    $ours = array_column($in['points'], 'point_name');
    $ex = $pdo->prepare("SELECT point_name FROM viewing_points WHERE rally_key = ?"); $ex->execute([$rk]); $ex = $ex->fetchAll(PDO::FETCH_COLUMN);
    $replace = array_values(array_intersect($ex, $ours)); $other = array_values(array_diff($ex, $ours));
    echo "Now on the fan site for this rally: " . count($ex) . " point(s)" . ($other ? "; kept as they are: " . implode(', ', $other) : '') . "\n";
    foreach ($in['points'] as $p) printf("  %s %-9s %-52s %.6f,%.6f\n", in_array($p['point_name'], $replace, true) ? '~' : '+', $type($p['point_type']), $p['point_name'], $p['latitude'], $p['longitude']);
    if (!$apply) { echo "Preview only. Run again with --apply.\n"; exit(0); }
    if ($needStage) $pdo->exec("ALTER TABLE viewing_points MODIFY point_type ENUM(" . implode(',', array_map([$pdo, 'quote'], $allowed)) . ")"
        . ($cols['point_type']['Null'] === 'NO' ? ' NOT NULL' : ' NULL') . ($cols['point_type']['Default'] !== null ? ' DEFAULT ' . $pdo->quote($cols['point_type']['Default']) : ''));
    $pdo->beginTransaction();
    $del = $pdo->prepare("DELETE FROM viewing_points WHERE rally_key = ? AND point_name = ?");
    foreach ($ours as $n) $del->execute([$rk, $n]);
    foreach ($in['points'] as $p) {
        $p['rally_key'] = $rk; $p['point_type'] = $type($p['point_type']);
        $row = [];
        foreach ($cols as $f => $c) {
            if (array_key_exists($f, $p)) { $row[$f] = $p[$f]; continue; }
            // other required columns without a default get an empty value
            if ($c['Null'] === 'NO' && $c['Default'] === null && stripos($c['Extra'], 'auto_increment') === false)
                $row[$f] = preg_match('/int|dec|float|double/i', $c['Type']) ? 0 : (preg_match('/date|time/i', $c['Type']) ? date('Y-m-d H:i:s') : '');
        }
        $pdo->prepare("INSERT INTO viewing_points (`" . implode('`,`', array_keys($row)) . "`) VALUES (" . rtrim(str_repeat('?,', count($row)), ',') . ")")->execute(array_values($row));
    }
    $pdo->commit();
    echo "Done: " . count($in['points']) . " point(s) written. Open https://fan.rally-hub.app/ to check.\n";
    exit(0);
}

// ── Main: build the points from the tracking data ──
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_spectator_lib.php';
$opt = getopt('', ['event:', 'rally:', 'fan-root:', 'apply', 'no-stages']);
$eid = (int)($opt['event'] ?? 0); $rk = trim((string)($opt['rally'] ?? ''));
if (!$eid || $rk === '') { fwrite(STDERR, "Usage: php tools/fan_viewing_points.php --event=14 --rally=kcb_jinja_nrc8_2026 [--fan-root=DIR] [--apply]\n"); exit(1); }
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$d = rh_spectator_data($pdo, $eid);
$byCode = []; foreach ($d['stages'] as $s) $byCode[$s['section_code']] = $s;
$day = fn($dt) => $dt ? date('D j M', strtotime($dt)) : '';
$rname = fn($r) => implode('/', $r['codes']) . ' ' . $r['name'];
$times = function (array $routes) use ($byCode, $day) { $t = [];
    foreach ($routes as $r) foreach ($r['codes'] as $c) if (!empty($byCode[$c]['due_time'])) $t[$byCode[$c]['due_date'] . $byCode[$c]['due_time'] . $c] = "$c {$day($byCode[$c]['due_date'])} {$byCode[$c]['due_time']}";
    ksort($t); return $t ? 'First car: ' . implode(', ', $t) : ''; };
$pts = [];
$n = 0;
foreach ($d['spots'] as $sp) {
    if ($sp['kind'] !== 'view') continue;
    $rs = array_map(fn($k) => $d['routes'][$k], $sp['routes']);
    $dist = $sp['km'] === null ? '' : ($sp['km'] < 1 ? round($sp['km'] * 1000) . ' m' : $sp['km'] . ' km') . ' from the stage road';
    $pts[] = ['point_name' => $sp['name'], 'point_type' => 'spectator', 'stage_name' => $rs ? implode(' and ', array_map($rname, $rs)) : '',
              'best_for' => trim(implode('. ', array_filter([$times($rs), $dist, $sp['desc']]))), 'latitude' => $sp['lat'], 'longitude' => $sp['lng']];
}
$cent = function ($poly) { $la = array_column($poly, 0); $lo = array_column($poly, 1); return [round(array_sum($la) / count($la), 6), round(array_sum($lo) / count($lo), 6)]; };
foreach ($d['areas'] as $a) {
    [$la, $lo] = $cent($a['pts']);
    $pts[] = ['point_name' => $a['name'], 'point_type' => $a['kind'] === 'view' ? 'spectator' : 'service',
              'stage_name' => $a['kind'] === 'parking' ? 'Parking' : ($a['kind'] === 'view' ? 'Spectator area' : 'Service park'), 'best_for' => $a['kind'] === 'parking' ? 'Park here and walk to the viewing points' : ($a['kind'] === 'view' ? 'Watch the cars up close' : 'Watch the teams work on the cars'),
              'latitude' => $la, 'longitude' => $lo];
}
foreach ($d['spots'] as $sp) if ($sp['kind'] === 'service' && strtolower($sp['name']) === 'regroup')
    $pts[] = ['point_name' => 'Regroup', 'point_type' => 'service', 'stage_name' => 'Regroup', 'best_for' => 'All cars wait here between stages', 'latitude' => $sp['lat'], 'longitude' => $sp['lng']];
// stage roads far from the spectator area (> 60 km, e.g. a wrong old route) are left out
$vs = array_filter($d['spots'], fn($x) => $x['kind'] === 'view');
$cLa = $vs ? array_sum(array_column($vs, 'lat')) / count($vs) : null; $cLo = $vs ? array_sum(array_column($vs, 'lng')) / count($vs) : null;
if (!isset($opt['no-stages'])) foreach ($d['routes'] as $r) {
    $a = $r['pts'][0]; $b = end($r['pts']);
    if ($cLa !== null && hypot(($a[0] - $cLa) * 110.57, ($a[1] - $cLo) * 111.32) > 60) { echo "! {$rname($r)}: route is far from the viewing points, left out (check its route)\n"; continue; }
    $pts[] = ['point_name' => $rname($r) . ' - START', 'point_type' => 'stage', 'stage_name' => $rname($r), 'best_for' => trim('Stage start. ' . $times([$r])), 'latitude' => $a[0], 'longitude' => $a[1]];
    $pts[] = ['point_name' => $rname($r) . ' - FF (Flying Finish)', 'point_type' => 'stage', 'stage_name' => $rname($r), 'best_for' => 'Flying finish: cars cross at full speed. Watch only from the official viewing points.', 'latitude' => $b[0], 'longitude' => $b[1]];
}
echo (isset($opt['apply']) ? '=== APPLYING ===' : '=== PREVIEW: nothing is changed. Add --apply ===') . "\n" . count($pts) . " point(s) from event $eid\n";
if (!$pts) { echo "Nothing to write: no spectator KML (kml/spectators/$eid.kml) and no stage routes.\n"; exit(1); }

// ── The fan site's folder ──
$root = $opt['fan-root'] ?? null;
if (!$root) foreach (array_merge(glob('/etc/apache2/sites-enabled/*') ?: [], glob('/etc/nginx/sites-enabled/*') ?: [], glob('/etc/httpd/conf.d/*.conf') ?: []) as $f) {
    $c = @file_get_contents($f); if ($c === false) continue;
    foreach (preg_split('/(?=<VirtualHost|server\s*\{)/i', $c) as $blk)
        if (preg_match('/server_?name\s+[^\n;]*\bfan\.rally-hub\.app\b/i', $blk) || preg_match('/ServerAlias\s+[^\n]*\bfan\.rally-hub\.app\b/i', $blk))
            if (preg_match('/^\s*(?:DocumentRoot|root)\s+"?([^";\s]+)/mi', $blk, $m)) { $root = $m[1]; break 2; }
}
if (!$root || !is_dir($root)) { fwrite(STDERR, "Could not find the fan site's folder. Give it with --fan-root=/path (the folder with its index.php).\n"); exit(1); }
$proc = proc_open([PHP_BINARY, __FILE__, '--fan-import', isset($opt['apply']) ? 'apply' : 'preview'], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pp, $root);
fwrite($pp[0], json_encode(['rally' => $rk, 'points' => $pts])); fclose($pp[0]);
exit(proc_close($proc));
