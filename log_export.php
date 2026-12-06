<?php
/**
 * log_export.php — tracking log export for Stewards (FIA Regional Rally Tracking spec 2.1.1).
 *
 * CSV, RFC 4180, one row per logged record, header:
 *   DateTime,Latitude,Longitude,Velocity,Bearing,XAccel,YAccel,ZAccel,Altitude,VoltageDevice,VoltageSupply
 * Units: DD/MM/YYYY HH:MM:SS, decimal degrees, kph, degrees, g, metres, volts.
 *
 *   log_export.php                                   → form
 *   log_export.php?device=7&section=12               → one car, one stage (CSV)
 *   log_export.php?device=7&from=...&to=...          → one car, time range (CSV)
 *   log_export.php?device=all&section=12             → every car on that stage (ZIP of CSVs)
 */
require_once __DIR__ . '/rh_guard.php';
rh_require_staff(['admin', 'organiser', 'coc'], false);
require_once __DIR__ . '/rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

const RH_STAGE_MARGIN_SEC = 120;   // log a little before the start and after the finish

function colsOf(PDO $pdo, string $table): array {
    $st = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $st->execute([$table]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}
function safeName(string $s): string {           // no characters reserved on Windows/macOS/Linux
    $s = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s)) ?: 'log';
}
function csvLine(array $f): string {              // RFC 4180: CRLF, quote when needed
    return implode(',', array_map(function ($v) {
        $v = (string)$v;
        return preg_match('/[",\r\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
    }, $f)) . "\r\n";
}
function num($v, int $dp) { return ($v === null || $v === '') ? '' : number_format((float)$v, $dp, '.', ''); }

$gpsCols = colsOf($pdo, 'gps_data');
$has = fn($c) => in_array($c, $gpsCols, true);
$tsExpr = $has('timestamp') ? "COALESCE(NULLIF(g.`timestamp`, 0), UNIX_TIMESTAMP(g.created_at))" : "UNIX_TIMESTAMP(g.created_at)";

/** Time window [from, to] (unix) for a car on a stage, from its stage time record. */
function stageWindow(PDO $pdo, int $device, int $section): ?array {
    $st = $pdo->prepare("SELECT * FROM section_times WHERE device_id = ? AND section_id = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$device, $section]);
    $t = $st->fetch();
    if (!$t || empty($t['start_time'])) return null;
    $from = strtotime($t['start_time']);
    if (!empty($t['end_time']))          $to = strtotime($t['end_time']);
    elseif ((float)($t['total_seconds'] ?? 0) > 0) $to = $from + (int)ceil($t['total_seconds']);
    else                                  $to = $from + 3 * 3600;   // still running / no finish: up to 3 h
    return [$from - RH_STAGE_MARGIN_SEC, $to + RH_STAGE_MARGIN_SEC];
}

function buildCsv(PDO $pdo, int $device, int $from, int $to, callable $has, string $tsExpr): array {
    $sel = ["$tsExpr AS ts", 'g.latitude', 'g.longitude', 'g.speed', 'g.angle'];
    foreach (['axis_x', 'axis_y', 'axis_z', 'altitude', 'battery_voltage', 'external_voltage'] as $c) {
        $sel[] = $has($c) ? "g.`$c`" : "NULL AS `$c`";
    }
    $st = $pdo->prepare("SELECT " . implode(', ', $sel) . " FROM gps_data g
                         WHERE g.device_id = ? AND $tsExpr BETWEEN ? AND ? ORDER BY ts, g.id");
    $st->execute([$device, $from, $to]);
    $out = csvLine(['DateTime', 'Latitude', 'Longitude', 'Velocity', 'Bearing', 'XAccel', 'YAccel', 'ZAccel',
                    'Altitude', 'VoltageDevice', 'VoltageSupply']);
    $n = 0;
    while ($r = $st->fetch()) {
        $n++;
        $out .= csvLine([
            date('d/m/Y H:i:s', (int)$r['ts']),
            num($r['latitude'], 7), num($r['longitude'], 7),
            num($r['speed'], 1), num($r['angle'], 0),
            $r['axis_x'] === null ? '' : num($r['axis_x'] / 1000, 3),          // stored in mG
            $r['axis_y'] === null ? '' : num($r['axis_y'] / 1000, 3),
            $r['axis_z'] === null ? '' : num($r['axis_z'] / 1000, 3),
            num($r['altitude'], 0),
            $r['battery_voltage']  === null ? '' : num($r['battery_voltage'] / 1000, 2),   // stored in mV
            $r['external_voltage'] === null ? '' : num($r['external_voltage'] / 1000, 2),
        ]);
    }
    return [$out, $n];
}

// ── Lookups for the form / filenames ───────────────────────────────────────
$events  = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY event_date DESC")->fetchAll();
$eventId = (int)($_GET['event_id'] ?? ($events[0]['id'] ?? 0));
$secSt   = $pdo->prepare("SELECT id, section_code, section_name FROM rally_sections WHERE event_id = ? ORDER BY section_code, section_name");
$secSt->execute([$eventId]);
$sections = $secSt->fetchAll();
usort($sections, fn($a, $b) => strnatcasecmp($a['section_code'] ?: $a['section_name'], $b['section_code'] ?: $b['section_name']));
$devices = $pdo->query("SELECT id, car_number, driver_name FROM devices ORDER BY CAST(car_number AS UNSIGNED), car_number")->fetchAll();
$devById = array_column($devices, null, 'id');
$evName  = ''; foreach ($events as $e) if ($e['id'] == $eventId) $evName = $e['event_name'];

$error = '';
if (isset($_GET['device'])) {
    $section = (int)($_GET['section'] ?? 0);
    $secRow  = null; foreach ($sections as $s) if ($s['id'] == $section) $secRow = $s;
    $secLbl  = $secRow ? ($secRow['section_code'] ?: $secRow['section_name']) : '';
    $from = !empty($_GET['from']) ? strtotime($_GET['from']) : null;
    $to   = !empty($_GET['to'])   ? strtotime($_GET['to'])   : null;

    $targets = $_GET['device'] === 'all' ? array_keys($devById) : [(int)$_GET['device']];
    $files = [];
    foreach ($targets as $dev) {
        if (!isset($devById[$dev])) continue;
        if ($section) { $w = stageWindow($pdo, $dev, $section); if (!$w) continue; [$f, $t] = $w; }
        elseif ($from && $to && $to > $from) { $f = $from; $t = $to; }
        else { $error = 'Choose a stage, or a valid From and To time.'; break; }
        [$csv, $n] = buildCsv($pdo, $dev, $f, $t, $has, $tsExpr);
        if (!$n) continue;
        $car  = $devById[$dev]['car_number'] !== null && $devById[$dev]['car_number'] !== '' ? 'Car' . $devById[$dev]['car_number'] : 'Device' . $dev;
        $name = safeName(trim("$evName " . ($secLbl ?: date('Hi', $f) . '-' . date('Hi', $t)) . " $car " . date('Y-m-d', $f))) . '.csv';
        $files[$name] = $csv;
    }
    if (!$error && !$files) $error = 'No logged data for that selection.';
    if (!$error && count($files) === 1) {
        $name = array_key_first($files);
        header('Content-Type: text/csv; charset=utf-8; header=present');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        echo $files[$name];
        exit;
    }
    if (!$error && class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'rhlog');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($files as $n => $c) $zip->addFromString($n, $c);
        $zip->close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . safeName("$evName $secLbl all cars") . '.zip"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp); unlink($tmp);
        exit;
    }
    if (!$error) $error = 'ZIP is not available on this server (PHP zip extension) - export cars one at a time.';
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Tracking Log Export — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
body{margin:0;background:#F0EDE6;color:#1A1D23;font-family:'Barlow',system-ui,sans-serif}
.wrap{max-width:860px;margin:0 auto;padding:26px 16px 60px}
h1{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.9rem;text-transform:uppercase;letter-spacing:.03em;margin:0}
.sub{color:#6B7280;margin:4px 0 20px}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;padding:20px;box-shadow:0 1px 8px rgba(0,0,0,.04);margin-bottom:16px}
.card h2{font-family:'Barlow Condensed',sans-serif;font-size:1rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:#D9831E;margin:0 0 12px}
.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
label{display:block;font-family:'Barlow Condensed',sans-serif;font-weight:700;font-size:.78rem;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;margin-bottom:4px}
select,input{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid rgba(0,0,0,.15);border-radius:8px;font:inherit;background:#fff}
select:focus,input:focus{outline:none;border-color:#D9831E;box-shadow:0 0 0 3px #FEF3E2}
.btn{margin-top:14px;background:#D9831E;color:#fff;border:0;border-radius:8px;padding:11px 20px;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.05em;text-transform:uppercase;cursor:pointer}
.btn:hover{background:#b8691a}
.err{background:#FDECEA;color:#A61B2E;border:1px solid #f5c2c0;border-radius:8px;padding:10px 14px;margin-bottom:14px}
code{background:#F7F4EF;border:1px solid rgba(0,0,0,.08);border-radius:5px;padding:1px 5px;font-size:.85em}
.note{font-size:.88rem;color:#4B5563;line-height:1.5}
@media(max-width:600px){.row{grid-template-columns:1fr}}
</style>
</head>
<body>
<?php $rh_title = 'Log Export'; include __DIR__ . '/rh_topbar.php'; ?>
<div class="wrap">
  <h1>Tracking Log Export</h1>
  <p class="sub">CSV for Stewards' inquiries — FIA format, opens in any spreadsheet.</p>
  <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

  <form class="card" method="get">
    <h2>By stage</h2>
    <div class="row">
      <div><label>Event</label>
        <select name="event_id" onchange="location='log_export.php?event_id='+this.value">
          <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= $e['id'] == $eventId ? 'selected' : '' ?>><?= htmlspecialchars($e['event_name']) ?></option><?php endforeach; ?>
        </select></div>
      <div><label>Stage</label>
        <select name="section" required>
          <?php foreach ($sections as $s): ?><option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars(trim(($s['section_code'] ?: '') . ' ' . $s['section_name'])) ?></option><?php endforeach; ?>
        </select></div>
    </div>
    <div style="margin-top:12px"><label>Car</label>
      <select name="device">
        <option value="all">All cars on this stage (ZIP)</option>
        <?php foreach ($devices as $d): ?><option value="<?= (int)$d['id'] ?>">#<?= htmlspecialchars($d['car_number'] ?? '?') ?> <?= htmlspecialchars($d['driver_name'] ?? '') ?></option><?php endforeach; ?>
      </select></div>
    <button class="btn" type="submit">Download</button>
  </form>

  <form class="card" method="get">
    <h2>By time range</h2>
    <input type="hidden" name="event_id" value="<?= (int)$eventId ?>">
    <div style="margin-bottom:12px"><label>Car</label>
      <select name="device">
        <?php foreach ($devices as $d): ?><option value="<?= (int)$d['id'] ?>">#<?= htmlspecialchars($d['car_number'] ?? '?') ?> <?= htmlspecialchars($d['driver_name'] ?? '') ?></option><?php endforeach; ?>
        <option value="all">All cars (ZIP)</option>
      </select></div>
    <div class="row">
      <div><label>From</label><input type="datetime-local" name="from" required></div>
      <div><label>To</label><input type="datetime-local" name="to" required></div>
    </div>
    <button class="btn" type="submit">Download</button>
  </form>

  <div class="card note">
    <h2>Format</h2>
    Header: <code>DateTime,Latitude,Longitude,Velocity,Bearing,XAccel,YAccel,ZAccel,Altitude,VoltageDevice,VoltageSupply</code><br>
    DateTime as DD/MM/YYYY HH:MM:SS (tracker GPS time), positions in decimal degrees, velocity in kph, bearing in degrees,
    acceleration in g, altitude in metres, voltages in volts. Comma-separated, RFC 4180. A stage export covers the car's start
    to finish time with <?= RH_STAGE_MARGIN_SEC / 60 ?> minutes either side. Empty fields mean the tracker didn't send that value.
  </div>
</div>
</body>
</html>
