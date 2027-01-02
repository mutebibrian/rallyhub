<?php
session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'])) { header('Location: login.php'); exit; }
/**
 * blocked_stage.php — notional times for a stopped or blocked stage.
 *
 * When a stage is stopped (a car blocking the road, an accident, a red flag), the Clerk of the
 * Course gives each affected crew a notional time for the WHOLE stage.
 *
 *   1. Pick the event and the stage.
 *   2. Tick the affected crews (every crew on the entry list, whatever timed them).
 *   3. Mark where the road was blocked on the map, and the crew that caused the stop (it gets no
 *      notional time: FIA Art. 52).
 *   4. Pick the method. The page suggests each crew's time:
 *        - Fastest time: the fastest stage time of the crews who finished (not ticked),
 *        - Fastest in class: the same, within the crew's class (falls back to overall), or
 *        - Crew's own pace: from the trackers, the crew's time from its start to the blockage point,
 *          scaled by how the crews who finished did the rest of the stage (median of their
 *          full time / time to that point). An estimate for the Clerk of the Course, not a GPS time.
 *      The Clerk of the Course can type a different time for any crew before saving.
 *   5. Save: each time goes to section_times with status 'notional', the method and the reason.
 *      In the results a notional time replaces any other time of that crew on that stage.
 *      Each save is also a Clerk of the Course decision (rh_coc_decisions), printed with
 *      ?decision=ID for the official notice board, with how every time was worked out.
 *
 * Nothing here changes a finisher's time. Times that were already shown to fans show up in the
 * results change history when they change.
 */
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/results_lib.php';
require_once __DIR__ . '/tracker_timing_lib.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
const BS_RADIUS = 35.0;   // metres: a car is "at the blockage point" when it comes this close to it

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fmt_t($s): string {
    if ($s === null || $s === '' || (float)$s <= 0) return '—';
    $s = round((float)$s, 1); $m = (int)floor($s / 60); $r = $s - $m * 60;
    return sprintf('%d:%04.1f', $m, $r);
}
/** "3:05.4", "185.4", "1:02:03" → seconds, or null */
function parse_t(string $v): ?float {
    $v = trim(str_replace(',', '.', $v)); if ($v === '') return null;
    $p = explode(':', $v); $s = 0.0;
    foreach ($p as $x) { if (!is_numeric($x)) return null; $s = $s * 60 + (float)$x; }
    return $s > 0 ? round($s, 1) : null;
}

/**
 * When each crew reached the blockage point, from its tracker: seconds from its start
 * (marshal-app start, else the tracker's stage start) to the moment it first came within
 * BS_RADIUS metres of the point. Returns [device_id => ['split' => s, 'start' => 'marshal'|'tracker']].
 */
function bs_splits(PDO $pdo, int $sid, array $devices, array $stageRows, float $lat, float $lng): array {
    $out = [];
    $trkStart = [];
    try {
        $q = $pdo->prepare("SELECT device_id, start_time FROM section_times WHERE section_id = ? AND status IN ('completed','dnf') AND start_time IS NOT NULL ORDER BY id");
        $q->execute([$sid]); foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $x) $trkStart[(int)$x['device_id']] ??= (string)$x['start_time'];
    } catch (Throwable $e) {}
    $g = $pdo->prepare("SELECT latitude, longitude, speed, `timestamp` FROM gps_data WHERE device_id = ? AND `timestamp` BETWEEN ? AND ? ORDER BY `timestamp`, id");
    foreach ($devices as $d) {
        $did = (int)$d['id'];
        $start = rtl_marshal_start($pdo, $sid, (string)$d['car_number']); $src = 'marshal';
        if ($start === null && isset($trkStart[$did])) { $start = rtl_local_to_ms($trkStart[$did]); $src = 'tracker'; }
        if ($start === null) continue;
        $r = $stageRows[$did] ?? null;
        $len = $r && ($r['status'] ?? '') === 'classified' && (float)$r['time_seconds'] > 0 ? (float)$r['time_seconds'] : 3600;
        $g->execute([$did, intdiv($start, 1000) - 5, intdiv($start, 1000) + (int)ceil($len) + 300]);
        $pts = array_map(fn($x) => ['lat' => (float)$x['latitude'], 'lng' => (float)$x['longitude'], 'speed' => (float)$x['speed'], 'ms' => (int)$x['timestamp'] * 1000], $g->fetchAll(PDO::FETCH_ASSOC));
        for ($k = 1; $k < count($pts); $k++) {
            if ($pts[$k]['ms'] <= $start) continue;
            $t = rtl_circle_cross($pts[$k - 1], $pts[$k], $lat, $lng, BS_RADIUS, true);
            if ($t === null) continue;
            $ms = rtl_time_at($pts[$k - 1], $pts[$k], $t);
            if ($ms > $start) { $out[$did] = ['split' => round(($ms - $start) / 1000, 1), 'start' => $src]; break; }
        }
    }
    return $out;
}

/**
 * Crew's own pace: its time to the blockage point x the median, over the crews who finished, of
 * (their stage time / their time to the same point). $fin: [device_id => stage time].
 * Returns ['t', 'ratio', 'n', 'split', 'refs' => [[car, split, full]...]] or null.
 */
function bs_pace(array $splits, array $fin, array $cars, int $did): ?array {
    if (empty($splits[$did]['split'])) return null;
    $ratios = []; $refs = [];
    foreach ($fin as $f => $full) {
        $sp = $splits[$f]['split'] ?? null;
        if (!$sp || $sp < 10 || $full <= $sp) continue;
        $ratios[] = $full / $sp; $refs[] = ['car' => $cars[$f] ?? '?', 'split' => $sp, 'full' => $full];
    }
    if (!$ratios) return null;
    sort($ratios); $n = count($ratios);
    $med = $n % 2 ? $ratios[intdiv($n, 2)] : ($ratios[$n / 2 - 1] + $ratios[$n / 2]) / 2;
    usort($refs, fn($a, $b) => $a['full'] <=> $b['full']);
    return ['t' => round($splits[$did]['split'] * $med, 1), 'ratio' => $med, 'n' => $n, 'split' => $splits[$did]['split'], 'refs' => $refs];
}

if (empty($_SESSION['bs_token'])) $_SESSION['bs_token'] = bin2hex(random_bytes(16));
$token = $_SESSION['bs_token'];

// Columns this page writes (older databases may not have them)
try {
    $colTypes = array_column($pdo->query("SHOW COLUMNS FROM section_times")->fetchAll(PDO::FETCH_ASSOC), 'Type', 'Field');
    foreach (['avg_speed' => 'DECIMAL(6,1) NULL', 'penalty_reason' => 'VARCHAR(255) NULL', 'blockage_km' => 'DECIMAL(8,3) NULL',
              'blockage_lat' => 'DECIMAL(10,7) NULL', 'blockage_lng' => 'DECIMAL(10,7) NULL', 'notional_reason' => 'TEXT NULL',
              'best_ref_seconds' => 'DECIMAL(10,3) NULL', 'created_at' => 'DATETIME NULL'] as $c => $def)
        if (!isset($colTypes[$c])) $pdo->exec("ALTER TABLE section_times ADD COLUMN $c $def");
    // The reason holds the method and the reference crew: a short VARCHAR would cut it
    if (isset($colTypes['notional_reason']) && preg_match('/char\((\d+)\)/i', $colTypes['notional_reason'], $m) && (int)$m[1] < 500)
        $pdo->exec("ALTER TABLE section_times MODIFY COLUMN notional_reason TEXT NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rh_coc_decisions (
        id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, section_id INT NOT NULL, doc_no VARCHAR(40) NOT NULL,
        addressed_to VARCHAR(255) NULL, clerk_name VARCHAR(120) NULL, reason TEXT NULL, method VARCHAR(20) NULL,
        responsible_car VARCHAR(20) NULL, blockage_km DECIMAL(8,3) NULL, blockage_lat DECIMAL(10,7) NULL, blockage_lng DECIMAL(10,7) NULL,
        rows_json MEDIUMTEXT NULL, created_by VARCHAR(80) NULL, created_at DATETIME NOT NULL, KEY (event_id), KEY (section_id))");
} catch (Throwable $e) { error_log('[blocked_stage] schema: ' . $e->getMessage()); }

$events  = $pdo->query("SELECT id, event_name, event_date FROM rally_events ORDER BY event_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$eventId = (int)($_GET['event_id'] ?? ($events[0]['id'] ?? 0));
[$sections, $devices, $results] = $eventId ? rh_results_load($pdo, $eventId) : [[], [], []];
$sectionId = (int)($_GET['section_id'] ?? ($sections[0]['id'] ?? 0));
$section = null; foreach ($sections as $s) if ((int)$s['id'] === $sectionId) $section = $s;
$stageRows = $section ? ($results[$sectionId] ?? []) : [];

// Times to the blockage point, for the page's pace suggestion
if (($_GET['ajax'] ?? '') === 'splits') {
    header('Content-Type: application/json');
    $lat = (float)($_GET['lat'] ?? 0); $lng = (float)($_GET['lng'] ?? 0);
    echo json_encode($section && $lat && $lng ? (object)bs_splits($pdo, $sectionId, $devices, $stageRows, $lat, $lng) : new stdClass());
    exit;
}

// A Clerk of the Course decision, printed for the official notice board
if (isset($_GET['decision'])) {
    $q = $pdo->prepare("SELECT d.*, e.event_name, e.event_date, s.section_code, s.section_name, s.distance_km FROM rh_coc_decisions d
        JOIN rally_events e ON e.id = d.event_id JOIN rally_sections s ON s.id = d.section_id WHERE d.id = ?");
    $q->execute([(int)$_GET['decision']]); $D = $q->fetch(PDO::FETCH_ASSOC);
    if (!$D) { http_response_code(404); exit('No such decision.'); }
    require_once __DIR__ . '/rh_logos.php';
    $br = []; try { $b = $pdo->prepare("SELECT * FROM rally_branding WHERE event_id = ? LIMIT 1"); $b->execute([$D['event_id']]); $br = $b->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) {}
    $logo = function (array $names, ?string $fallback) { foreach ($names as $f) if ($f && preg_match('/^[A-Za-z0-9._-]+$/', $f) && is_file(__DIR__ . '/uploads/' . $f)) return 'uploads/' . rawurlencode($f); return $fallback; };
    $ext = fn($p) => array_map(fn($e) => $p . $D['event_id'] . '.' . $e, ['png', 'jpg', 'jpeg', 'webp']);
    $L1 = $logo(array_merge([$br['logo_path'] ?? ''], $ext('rally_logo_')), LOGO_NRC);
    $L2 = $logo(array_merge([$br['club_logo_path'] ?? ''], $ext('club_logo_')), null);
    $L3 = $logo(array_merge([$br['championship_logo_path'] ?? ''], $ext('champ_logo_')), LOGO_FMU);
    $rows = json_decode((string)$D['rows_json'], true) ?: [];
    $when = strtotime((string)$D['created_at']);
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title><?= h($D['doc_no']) ?> · Clerk of the Course decision</title>
<style>
@page{size:A4;margin:16mm 15mm}body{font:11pt/1.45 Arial,Helvetica,sans-serif;color:#111;margin:0;background:#eee}
.page{background:#fff;max-width:190mm;margin:10mm auto;padding:14mm 14mm 16mm;box-shadow:0 2px 12px rgba(0,0,0,.15)}
.logos{display:flex;justify-content:space-between;align-items:center;border-bottom:3px solid #111;padding-bottom:8px}.logos img{height:62px;max-width:150px;object-fit:contain}
.rally{text-align:center;flex:1;padding:0 10px}.rally b{display:block;font-size:14pt;text-transform:uppercase}.rally span{font-size:9.5pt;color:#444}
h1{font-size:15pt;text-align:center;margin:14px 0 2px;text-transform:uppercase;letter-spacing:.5px}.no{text-align:center;font-weight:bold;margin-bottom:12px}
table.meta{width:100%;border-collapse:collapse;margin:8px 0 12px}table.meta td{border:1px solid #999;padding:5px 8px;vertical-align:top}table.meta td:first-child{width:28%;font-weight:bold;background:#f3f3f3}
h2{font-size:11pt;text-transform:uppercase;margin:14px 0 4px;border-bottom:1px solid #999}
table.t{width:100%;border-collapse:collapse;margin-top:6px}table.t th,table.t td{border:1px solid #999;padding:5px 7px;text-align:left;vertical-align:top;font-size:10pt}table.t th{background:#f3f3f3}
.time{font-weight:bold;white-space:nowrap;font-family:"Courier New",monospace;font-size:11pt}
.sig{display:flex;justify-content:space-between;margin-top:34px;gap:30px}.sig div{flex:1;border-top:1px solid #111;padding-top:4px;font-size:10pt}
.small{font-size:9pt;color:#444}.bar{max-width:190mm;margin:10px auto 0;text-align:right}.bar button{font:inherit;padding:8px 16px;background:#E10600;color:#fff;border:0;border-radius:6px;cursor:pointer}
@media print{body{background:#fff}.page{box-shadow:none;margin:0;padding:0;max-width:none}.bar{display:none}}
</style></head><body>
<div class="bar"><a href="blocked_stage.php?event_id=<?= (int)$D['event_id'] ?>&section_id=<?= (int)$D['section_id'] ?>">&larr; Back</a> &nbsp; <button onclick="print()">Print / save as PDF</button></div>
<div class="page">
  <div class="logos"><?= $L1 ? '<img src="' . h($L1) . '" alt="">' : '<span></span>' ?><div class="rally"><b><?= h($D['event_name']) ?></b><span><?= h(trim((string)($br['championship_name'] ?? ''))) ?><?= !empty($br['venue']) ? ' · ' . h($br['venue']) : '' ?></span></div><?= $L2 ? '<img src="' . h($L2) . '" alt="">' : '' ?><?= $L3 ? '<img src="' . h($L3) . '" alt="">' : '' ?></div>
  <h1>Decision of the Clerk of the Course</h1>
  <div class="no">Document no. <?= h($D['doc_no']) ?></div>
  <table class="meta">
    <tr><td>From</td><td>The Clerk of the Course</td></tr>
    <tr><td>To</td><td><?= h($D['addressed_to']) ?></td></tr>
    <tr><td>Date / time</td><td><?= h(date('j F Y', $when)) ?> at <?= h(date('H:i', $when)) ?></td></tr>
    <tr><td>Subject</td><td>Notional times: <?= h($D['section_code']) ?> <?= h($D['section_name']) ?> (<?= h($D['distance_km']) ?> km)</td></tr>
  </table>
  <h2>Facts</h2>
  <p><?= nl2br(h($D['reason'])) ?><?php if ($D['blockage_km'] !== null): ?> The stage was blocked at about km <?= h(number_format((float)$D['blockage_km'], 2)) ?> from the start<?= $D['blockage_lat'] !== null ? ' (' . h(number_format((float)$D['blockage_lat'], 5)) . ', ' . h(number_format((float)$D['blockage_lng'], 5)) . ')' : '' ?>.<?php endif; ?></p>
  <?php if ($D['responsible_car']): ?><p>Car #<?= h($D['responsible_car']) ?> caused the stage to be stopped. A crew responsible for stopping a stage may not benefit from a notional time, so car #<?= h($D['responsible_car']) ?> keeps its own result on this stage.</p><?php endif; ?>
  <h2>Decision</h2>
  <p>Under the article of the regulations on the interruption of a special stage (Art. 52), each crew affected is allocated the time judged the fairest. The following notional times are allocated for <?= h($D['section_code']) ?>:</p>
  <table class="t"><thead><tr><th>Car</th><th>Driver / co-driver</th><th>Notional time</th><th>How the time was set</th></tr></thead><tbody>
  <?php foreach ($rows as $x): ?><tr><td><b>#<?= h($x['car']) ?></b></td><td><?= h($x['driver']) ?><?= !empty($x['co']) ? '<br>' . h($x['co']) : '' ?></td><td class="time"><?= h(fmt_t($x['t'])) ?></td><td><?= h($x['how']) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <p class="small">These times replace any other time of the crews named above on this stage. Times estimated from tracking data are the Clerk of the Course's estimate of a fair time and are not measured stage times. Competitors are reminded of their rights of protest and appeal under the applicable regulations.</p>
  <div class="sig"><div><?= h($D['clerk_name'] ?: '') ?><br>Clerk of the Course</div><div>Time of publication on the official notice board: ____ : ____</div></div>
</div></body></html><?php
    exit;
}

$message = ''; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $section) {
    if (!hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $error = 'The page was open too long. Reload it and try again.';
    } elseif (isset($_POST['remove_id'])) {
        $q = $pdo->prepare("DELETE FROM section_times WHERE id = ? AND section_id = ? AND status = 'notional'");
        $q->execute([(int)$_POST['remove_id'], $sectionId]);
        $message = $q->rowCount() ? 'Notional time removed. The crew\'s own time (if any) counts again.' : 'Nothing was removed.';
    } elseif (isset($_POST['save_notional'])) {
        $times  = $_POST['time'] ?? [];
        $picked = array_map('intval', $_POST['crew'] ?? []);
        $method = in_array($_POST['method'] ?? '', ['class', 'pace'], true) ? $_POST['method'] : 'fastest';
        $respDid = (int)($_POST['responsible'] ?? 0);
        $picked = array_values(array_filter($picked, fn($x) => $x !== $respDid));   // the crew that caused the stop gets no notional time
        $reason = trim((string)($_POST['reason'] ?? '')) ?: 'Stage stopped';
        $bKm  = is_numeric($_POST['blockage_km'] ?? '') ? (float)$_POST['blockage_km'] : null;
        $bLat = is_numeric($_POST['blockage_lat'] ?? '') ? (float)$_POST['blockage_lat'] : null;
        $bLng = is_numeric($_POST['blockage_lng'] ?? '') ? (float)$_POST['blockage_lng'] : null;
        $devById = []; foreach ($devices as $d) $devById[(int)$d['id']] = $d;
        // Pace: every crew's time to the blockage point, and the finishers' stage times
        $splits = []; $finT = []; $cars = [];
        foreach ($devices as $d) $cars[(int)$d['id']] = (string)$d['car_number'];
        foreach ($stageRows as $did => $r)
            if (is_numeric($did) && (int)$did !== $respDid && ($r['status'] ?? '') === 'classified' && ($r['time_source'] ?? '') !== 'notional' && (float)$r['time_seconds'] > 0 && !in_array((int)$did, $picked, true))
                $finT[(int)$did] = (float)$r['time_seconds'];
        if ($method === 'pace' && $bLat && $bLng) $splits = bs_splits($pdo, $sectionId, $devices, $stageRows, $bLat, $bLng);
        $kmTxt = $bKm !== null ? 'km ' . number_format($bKm, 2) : 'the blockage point';
        $decRows = [];
        // Finishers: crews with their own time on this stage that are not being given a notional time
        $fin = [];
        foreach ($stageRows as $did => $r)
            if (($r['status'] ?? '') === 'classified' && ($r['time_source'] ?? '') !== 'notional' && (float)$r['time_seconds'] > 0 && !in_array((int)$did, $picked, true))
                $fin[] = ['car' => $r['car_number'], 'cls' => (string)($r['class'] ?? ''), 't' => (float)$r['time_seconds']];
        usort($fin, fn($a, $b) => $a['t'] <=> $b['t']);
        $saved = 0; $skipped = [];
        $pdo->beginTransaction();
        try {
            foreach ($picked as $did) {
                if (!isset($devById[$did])) continue;
                $d = $devById[$did];
                $ref = null; $pace = $method === 'pace' ? bs_pace($splits, $finT, $cars, $did) : null;
                if ($method === 'class') foreach ($fin as $f) if ($f['cls'] !== '' && $f['cls'] === (string)$d['class']) { $ref = $f; break; }
                $refNote = $ref ? "fastest time in class {$ref['cls']}" : 'fastest time';
                if (!$ref) $ref = $fin[0] ?? null;
                $typed = parse_t((string)($times[$did] ?? ''));
                $sugg  = $pace ? $pace['t'] : ($ref ? round($ref['t'], 1) : null);
                $t = $typed ?? $sugg;
                if (!$t) { $skipped[] = '#' . $d['car_number']; continue; }
                if ($pace) {
                    $ex = array_slice($pace['refs'], 0, 3);
                    $basis = "estimated from the crew's own pace: it reached the blockage point ($kmTxt) " . fmt_t($pace['split']) . ' after its start (tracker); '
                        . "the {$pace['n']} crew(s) who completed the stage took a median of " . number_format($pace['ratio'], 3) . ' times their time to that point for the whole stage ('
                        . implode('; ', array_map(fn($x) => '#' . $x['car'] . ' ' . fmt_t($x['split']) . ' to the point, ' . fmt_t($x['full']) . ' stage', $ex)) . (count($pace['refs']) > 3 ? '; …' : '') . '): '
                        . fmt_t($pace['split']) . ' x ' . number_format($pace['ratio'], 3) . ' = ' . fmt_t($pace['t']);
                } else {
                    $basis = ($method === 'pace' ? 'no tracker time to the blockage point for this crew, so ' : '')
                        . ($ref ? "$refNote on the stage (car #{$ref['car']}, " . fmt_t($ref['t']) . ')' : 'no crew completed the stage');
                }
                $how = ($typed !== null && $typed != $sugg)
                    ? 'time set by the Clerk of the Course' . ($sugg ? ' (suggested ' . fmt_t($sugg) . ': ' . $basis . ')' : '')
                    : $basis;
                $decRows[] = ['car' => (string)$d['car_number'], 'driver' => (string)$d['driver_name'], 'co' => (string)($d['co_driver'] ?? ''), 't' => $t, 'how' => ucfirst($how) . '.'];
                $pdo->prepare("DELETE FROM section_times WHERE device_id = ? AND section_id = ? AND status = 'notional'")->execute([$did, $sectionId]);
                $pdo->prepare("INSERT INTO section_times (device_id, section_id, event_id, start_time, end_time, total_seconds, avg_speed,
                        penalty_seconds, penalty_reason, blockage_km, blockage_lat, blockage_lng, notional_reason, best_ref_seconds, status, created_at)
                        VALUES (?, ?, ?, NOW(), NOW(), ?, ?, 0, NULL, ?, ?, ?, ?, ?, 'notional', NOW())")
                    ->execute([$did, $sectionId, $eventId, $t,
                        (float)($section['distance_km'] ?? 0) > 0 ? round((float)$section['distance_km'] / ($t / 3600), 1) : 0,
                        $bKm, $bLat, $bLng, rtrim($reason, '. ') . ". Notional time: $how.", $sugg]);
                $saved++;
            }
            $decId = null;
            if ($decRows) {
                $n = $pdo->prepare("SELECT COUNT(*) FROM rh_coc_decisions WHERE event_id = ?"); $n->execute([$eventId]);
                $docNo = trim((string)($_POST['doc_no'] ?? '')) ?: 'COC ' . ((int)$n->fetchColumn() + 1);
                $to = trim((string)($_POST['addressed_to'] ?? '')) ?: 'All competitors; crews concerned: ' . implode(', ', array_map(fn($x) => '#' . $x['car'], $decRows));
                $_SESSION['bs_clerk'] = trim((string)($_POST['clerk_name'] ?? ''));
                $pdo->prepare("INSERT INTO rh_coc_decisions (event_id, section_id, doc_no, addressed_to, clerk_name, reason, method, responsible_car, blockage_km, blockage_lat, blockage_lng, rows_json, created_by, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
                    ->execute([$eventId, $sectionId, mb_substr($docNo, 0, 40), mb_substr($to, 0, 255), mb_substr($_SESSION['bs_clerk'], 0, 120), $reason . (preg_match('/[.!?]$/', $reason) ? '' : '.'),
                        $method, $respDid && isset($devById[$respDid]) ? (string)$devById[$respDid]['car_number'] : null, $bKm, $bLat, $bLng,
                        json_encode($decRows, JSON_UNESCAPED_UNICODE), (string)($_SESSION['username'] ?? '')]);
                $decId = (int)$pdo->lastInsertId();
            }
            $pdo->commit();
            $message = "$saved notional time(s) saved." . ($decId ? ' The Clerk of the Course decision is ready to print (below).' : '') . ($skipped ? ' No time for ' . implode(', ', $skipped) . ': no crew has finished this stage yet, so type a time for them.' : '');
        } catch (Throwable $e) { $pdo->rollBack(); $error = 'Not saved: ' . $e->getMessage(); }
        [$sections, $devices, $results] = rh_results_load($pdo, $eventId);
        foreach ($sections as $s) if ((int)$s['id'] === $sectionId) $section = $s;
        $stageRows = $results[$sectionId] ?? [];
    }
}

// Notional times already saved on this stage
$existing = [];
if ($section) {
    $q = $pdo->prepare("SELECT st.*, d.driver_name, d.car_number, d.class FROM section_times st JOIN devices d ON d.id = st.device_id
        WHERE st.section_id = ? AND st.status = 'notional' ORDER BY CAST(d.car_number AS UNSIGNED)");
    $q->execute([$sectionId]); $existing = $q->fetchAll(PDO::FETCH_ASSOC);
}

// Decisions already issued for this stage
$decisions = [];
if ($section) { $q = $pdo->prepare("SELECT id, doc_no, created_at, rows_json FROM rh_coc_decisions WHERE section_id = ? ORDER BY id DESC"); $q->execute([$sectionId]); $decisions = $q->fetchAll(PDO::FETCH_ASSOC); }
// The point marked last time, so saving again or using the pace method keeps it
$lastPoint = null;
foreach ($existing as $n) if ($n['blockage_lat'] !== null && $n['blockage_lng'] !== null) { $lastPoint = ['lat' => (float)$n['blockage_lat'], 'lng' => (float)$n['blockage_lng'], 'km' => $n['blockage_km'] !== null ? (float)$n['blockage_km'] : null]; break; }

// The reason last used on this stage, without the method part, so saving again keeps it
$lastReason = 'Stage stopped';
foreach ($existing as $n) { $r = preg_replace('/\. Notional time: .*$/s', '', (string)$n['notional_reason']); if ($r !== '') { $lastReason = $r; break; } }

// Crew list: every crew on the entry list, with what they have on this stage now
$crews = [];
foreach ($devices as $d) {
    $r = $stageRows[$d['id']] ?? null;
    $state = !$r ? 'none' : (($r['time_source'] ?? '') === 'notional' ? 'notional' : ($r['status'] === 'classified' ? 'time' : $r['status']));
    $crews[] = ['id' => (int)$d['id'], 'car' => $d['car_number'], 'name' => $d['driver_name'], 'co' => $d['co_driver'] ?? '', 'cls' => (string)($d['class'] ?? ''),
        'state' => $state, 't' => $r ? (float)$r['time_seconds'] : 0, 'src' => $r['time_source'] ?? ''];
}
// Cars timed by the marshal app that are not on the entry list cannot get a notional time
$unlisted = [];
foreach ($stageRows as $did => $r) if (!is_numeric($did)) $unlisted[] = $r['car_number'];
$srcName = ['completed' => 'tracker', 'rhl' => 'marshal app', 'manual' => 'manual', 'restart' => 'restart', 'notional' => 'notional'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Blocked Stage — Rally Hub</title>
<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<style>
:root{--red:#E10600;--navy:#0B1530;--ink:#0F172A;--mute:#64748B;--line:#E2E8F0;--bg:#F3F5F9;--ok:#16A34A;--amber:#D97706;--blue:#1D4ED8}
*{box-sizing:border-box}body{margin:0;font:14px/1.5 Inter,system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--ink)}
header{background:var(--navy);color:#fff;padding:10px 22px;display:flex;align-items:center;gap:14px;box-shadow:0 2px 0 var(--red)}
header img{height:34px;background:#fff;border-radius:6px;padding:2px 6px}header h1{font-size:17px;margin:0}header .sp{flex:1}header a{color:#CBD5E1;text-decoration:none;font-weight:600}
main{max-width:1180px;margin:0 auto;padding:20px 22px 60px}
.card{background:#fff;border-radius:14px;padding:18px 20px;margin-bottom:16px;box-shadow:0 1px 2px rgba(15,23,42,.05),0 4px 14px rgba(15,23,42,.06)}
.card h2{font-size:16px;margin:0 0 6px;display:flex;align-items:center;gap:8px}.card h2:before{content:"";width:4px;height:16px;border-radius:2px;background:var(--red)}
.hint{color:var(--mute);font-size:12.5px;margin:0 0 10px}
.row{display:flex;gap:12px;flex-wrap:wrap;align-items:end}.row>div{flex:1;min-width:200px}
label{display:block;font-weight:600;font-size:12.5px;color:#334155}
select,input[type=text],input[type=number],textarea{width:100%;padding:9px 11px;border:1px solid #CBD5E1;border-radius:10px;font:inherit;margin-top:4px;background:#fff}
textarea{min-height:60px}
button{background:var(--red);color:#fff;border:0;border-radius:10px;padding:10px 18px;font:inherit;font-weight:700;cursor:pointer}button:disabled{opacity:.45;cursor:default}
button.sec{background:#fff;color:var(--ink);border:1px solid #CBD5E1}button.sm{padding:5px 10px;font-size:12.5px}
.msg{background:#DCFCE7;color:#14532D;padding:11px 15px;border-radius:12px;margin-bottom:14px;font-weight:600}.err{background:#FEE2E2;color:#7F1D1D;padding:11px 15px;border-radius:12px;margin-bottom:14px}
.warn{background:#FEF3C7;color:#78350F;padding:10px 14px;border-radius:10px;margin:8px 0;font-size:13px}
.tw{overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:8px 10px;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:11px;color:var(--mute);text-transform:uppercase;letter-spacing:.5px;background:#F8FAFC}
td.mono,.mono{font-variant-numeric:tabular-nums;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
tr.on td{background:#FFF7ED}
.tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:11.5px;font-weight:700;background:#E2E8F0;color:#334155}
.tag.green{background:#DCFCE7;color:#166534}.tag.red{background:#FEE2E2;color:#991B1B}.tag.blue{background:#DBEAFE;color:var(--blue)}
.methods{display:flex;gap:10px;flex-wrap:wrap;margin:6px 0 4px}.methods label{display:flex;gap:8px;align-items:flex-start;border:1px solid var(--line);border-radius:12px;padding:10px 12px;flex:1;min-width:240px;cursor:pointer;font-weight:500}
.methods input{margin-top:3px;accent-color:var(--red)}.methods b{display:block}
.t-in{width:110px;padding:6px 8px;margin:0}.sugg{color:var(--mute);font-size:12px}
input[type=checkbox]{width:18px;height:18px;accent-color:var(--red)}
@media (max-width:640px){.hm{display:none}main{padding:14px 10px 50px}.card{padding:14px}th,td{padding:7px 6px}.t-in{width:88px}header h1{font-size:15px}}
#map{height:340px;border-radius:12px;margin:8px 0}
.savebar{border-top:1px solid var(--line);padding:14px 0 0;margin-top:14px;display:flex;gap:12px;align-items:center;flex-wrap:wrap}
</style>
</head>
<body>
<header><a href="index.php"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a><h1>Blocked stage · notional times</h1><div class="sp"></div><a href="control_centre.php">&larr; Control Centre</a></header>
<main>
<?php if ($message): ?><div class="msg"><?= h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>

<div class="card">
  <h2>Event and stage</h2>
  <form method="get" class="row">
    <div><label>Event<select name="event_id" onchange="this.form.section_id.value='';this.form.submit()">
      <?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$e['id'] === $eventId ? 'selected' : '' ?>><?= h($e['event_name']) ?> · <?= h($e['event_date']) ?></option><?php endforeach; ?>
    </select></label></div>
    <div><label>Stage<select name="section_id" onchange="this.form.submit()">
      <?php foreach ($sections as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === $sectionId ? 'selected' : '' ?>><?= h($s['section_code']) ?> <?= h($s['section_name']) ?> · <?= h($s['distance_km']) ?> km</option><?php endforeach; ?>
    </select></label></div>
  </form>
  <?php if (!$sections): ?><p class="warn">This event has no stages (cancelled stages are not listed: they do not count in the results).</p><?php endif; ?>
</div>

<?php if ($section): ?>
<form method="post" id="nf">
<input type="hidden" name="token" value="<?= h($token) ?>">
<div class="card">
  <h2>1 · Where the road was blocked</h2>
  <p class="hint">Click the map where the stage was blocked. The pace method uses this point to find, from the trackers, when each crew got there. It is also printed on the decision.<?= empty($section['route_waypoints']) ? ' This stage has no route line, so the km is a straight line from the start and only approximate: correct it if you know the road km.' : ' The km is measured along the stage route.' ?></p>
  <div id="map"></div>
  <div class="row">
    <div><label>Km from the start<input type="number" step="0.01" min="0" name="blockage_km" id="bkm" value="<?= $lastPoint && $lastPoint['km'] !== null ? h(number_format($lastPoint['km'], 2, '.', '')) : '' ?>"></label></div>
    <div><label>Latitude<input type="text" name="blockage_lat" id="blat" readonly value="<?= $lastPoint ? h(number_format($lastPoint['lat'], 6, '.', '')) : '' ?>"></label></div>
    <div><label>Longitude<input type="text" name="blockage_lng" id="blng" readonly value="<?= $lastPoint ? h(number_format($lastPoint['lng'], 6, '.', '')) : '' ?>"></label></div>
  </div>
  <div class="row" style="margin-top:10px">
    <div><label>Crew that caused the stop <small>(gets no notional time: Art. 52)</small><select name="responsible" id="resp"><option value="0">— none / not known —</option>
      <?php foreach ($crews as $c): ?><option value="<?= $c['id'] ?>">#<?= h($c['car']) ?> <?= h($c['name']) ?></option><?php endforeach; ?>
    </select></label></div>
  </div>
  <p class="sugg" id="splitNote"></p>
</div>

<div class="card">
  <h2>2 · Crews affected and their times</h2>
  <p class="hint">Tick every crew that was stopped or held up. Each one gets a notional time for the <b>whole stage</b>. A notional time replaces any other time of that crew on this stage (tracker, marshal app or manual). Crews you do not tick keep their own time and are used to work out the suggestion.</p>
  <?php if ($unlisted): ?><p class="warn">Car(s) <?= h(implode(', ', array_map(fn($c) => "#$c", $unlisted))) ?> have a marshal-app time but are not on the entry list (Cars/Crews), so they cannot get a notional time until they are added there.</p><?php endif; ?>
  <div class="methods">
    <label><input type="radio" name="method" value="fastest" checked><span><b>Fastest time</b><span class="sugg">The fastest stage time of the crews who finished.</span></span></label>
    <label><input type="radio" name="method" value="class"><span><b>Fastest time in the crew's class</b><span class="sugg">The fastest finisher in the same class. If nobody in that class finished, the overall fastest.</span></span></label>
    <label><input type="radio" name="method" value="pace"><span><b>Crew's own pace (tracker)</b><span class="sugg">The crew's time from its start to the blockage point, scaled by how the finishers did the rest of the stage. Needs the point on the map and the crew's tracker.</span></span></label>
  </div>
  <p class="hint">The Clerk of the Course decides. To give a crew a different time, type it in its box (m:ss.s, for example 3:12.5). A crew that already has a notional time shows it in its box; clear the box to use the suggestion.</p>
  <div class="tw"><table>
    <thead><tr><th><input type="checkbox" id="all" title="Tick all"></th><th>Car</th><th>Crew</th><th class="hm">Class</th><th>On this stage now</th><th class="hm">To the point</th><th>Notional time</th></tr></thead>
    <tbody>
    <?php foreach ($crews as $c): ?>
      <tr data-id="<?= $c['id'] ?>">
        <td><input type="checkbox" name="crew[]" value="<?= $c['id'] ?>" class="pick" <?= $c['state'] === 'notional' ? 'checked' : '' ?>></td>
        <td><b>#<?= h($c['car']) ?></b></td>
        <td><?= h($c['name']) ?><?= $c['co'] ? '<br><span class="sugg">' . h($c['co']) . '</span>' : '' ?></td>
        <td class="hm"><?= h($c['cls']) ?></td>
        <td><?php
          if ($c['state'] === 'time') echo '<span class="mono">' . fmt_t($c['t']) . '</span> <span class="tag green">' . h($srcName[$c['src']] ?? $c['src']) . '</span>';
          elseif ($c['state'] === 'notional') echo '<span class="mono">' . fmt_t($c['t']) . '</span> <span class="tag blue">notional</span>';
          elseif ($c['state'] === 'none') echo '<span class="sugg">no time</span>';
          else echo '<span class="tag red">' . h(strtoupper($c['state'])) . '</span>';
        ?></td>
        <td class="hm mono" id="p<?= $c['id'] ?>">—</td>
        <td><input type="text" class="t-in mono" name="time[<?= $c['id'] ?>]" inputmode="decimal" placeholder="—" value="<?= $c['state'] === 'notional' ? h(fmt_t($c['t'])) : '' ?>" disabled> <span class="sugg" id="s<?= $c['id'] ?>"></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="card">
  <h2>3 · Clerk of the Course decision</h2>
  <p class="hint">Saving the times also makes the written decision for the official notice board: the facts, each crew's time and exactly how it was worked out. Print it, sign it and publish it.</p>
  <label>Facts (what happened)<textarea name="reason" placeholder="e.g. At 14:32 car #12 went off the road and blocked the stage; the stage was stopped by red flag at 14:35."><?= h($lastReason) ?></textarea></label>
  <div class="row" style="margin-top:10px">
    <div><label>Document no. <small>(empty: next number)</small><input type="text" name="doc_no" maxlength="40" placeholder="COC <?= count($decisions) + 1 ?>"></label></div>
    <div><label>Clerk of the Course (name)<input type="text" name="clerk_name" maxlength="120" value="<?= h($_SESSION['bs_clerk'] ?? '') ?>"></label></div>
    <div><label>To <small>(empty: all competitors and the crews named)</small><input type="text" name="addressed_to" maxlength="255"></label></div>
  </div>
  <div class="savebar">
    <button type="submit" name="save_notional" value="1" id="save" disabled>Save times and make the decision</button>
    <span class="sugg" id="count">No crew ticked.</span>
  </div>
</div>
</form>

<div class="card">
  <h2>Notional times on <?= h($section['section_code']) ?></h2>
  <?php if (!$existing): ?><p class="hint">None yet.</p><?php else: ?>
  <div class="tw"><table>
    <thead><tr><th>Car</th><th>Crew</th><th>Time</th><th>Why</th><th>Blocked at</th><th>Saved</th><th></th></tr></thead>
    <tbody><?php foreach ($existing as $n): ?>
      <tr><td><b>#<?= h($n['car_number']) ?></b></td><td><?= h($n['driver_name']) ?></td><td class="mono"><?= fmt_t($n['total_seconds']) ?></td>
        <td style="max-width:420px"><?= h($n['notional_reason']) ?></td>
        <td class="mono"><?= $n['blockage_km'] !== null ? h(number_format((float)$n['blockage_km'], 2)) . ' km' : '—' ?></td>
        <td class="sugg"><?= h(substr((string)$n['created_at'], 0, 16)) ?></td>
        <td><form method="post" onsubmit="return confirm('Remove the notional time of car #<?= h($n['car_number']) ?>?')"><input type="hidden" name="token" value="<?= h($token) ?>"><input type="hidden" name="remove_id" value="<?= (int)$n['id'] ?>"><button class="sec sm">Remove</button></form></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>
<div class="card">
  <h2>Clerk of the Course decisions on <?= h($section['section_code']) ?></h2>
  <?php if (!$decisions): ?><p class="hint">None yet.</p><?php else: ?>
  <div class="tw"><table><thead><tr><th>Document</th><th>Issued</th><th>Crews</th><th></th></tr></thead><tbody>
  <?php foreach ($decisions as $dd): $rr = json_decode((string)$dd['rows_json'], true) ?: []; ?>
    <tr><td><b><?= h($dd['doc_no']) ?></b></td><td class="sugg"><?= h(substr((string)$dd['created_at'], 0, 16)) ?></td><td><?= h(implode(', ', array_map(fn($x) => '#' . $x['car'] . ' ' . fmt_t($x['t']), $rr))) ?></td>
      <td><a href="?decision=<?= (int)$dd['id'] ?>" target="_blank">Open / print</a></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>
<?php endif; ?>
</main>

<?php if ($section): ?>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
const CREWS = <?= json_encode(array_map(fn($c) => ['id' => $c['id'], 'car' => $c['car'], 'cls' => $c['cls'], 't' => $c['state'] === 'time' ? $c['t'] : 0], $crews)) ?>;
const STAGE = <?= json_encode(['a' => [(float)($section['start_lat'] ?? 0), (float)($section['start_lng'] ?? 0)], 'b' => [(float)($section['end_lat'] ?? 0), (float)($section['end_lng'] ?? 0)], 'km' => (float)($section['distance_km'] ?? 0), 'route' => (string)($section['route_waypoints'] ?? '')]) ?>;
const fmt = s => { if (!s) return '—'; s = Math.round(s * 10) / 10; const m = Math.floor(s / 60); return m + ':' + (s - m * 60).toFixed(1).padStart(4, '0'); };
const picks = [...document.querySelectorAll('.pick')];
let SPLITS = {};
function picked() { return new Set(picks.filter(p => p.checked).map(p => +p.value)); }
function median(a) { a = [...a].sort((x, y) => x - y); const n = a.length; return n ? (n % 2 ? a[(n - 1) / 2] : (a[n / 2 - 1] + a[n / 2]) / 2) : null; }
function refresh() {
  const resp = +document.getElementById('resp').value;
  picks.forEach(p => { const own = +p.value === resp; if (own) p.checked = false; p.disabled = own; });
  const on = picked(), method = document.querySelector('input[name=method]:checked').value;
  const fin = CREWS.filter(c => c.t > 0 && !on.has(c.id) && c.id !== resp).sort((a, b) => a.t - b.t);
  const ratios = fin.filter(c => SPLITS[c.id] && SPLITS[c.id].split >= 10 && c.t > SPLITS[c.id].split).map(c => c.t / SPLITS[c.id].split);
  const ratio = median(ratios);
  let missing = 0;
  CREWS.forEach(c => {
    const row = document.querySelector('tr[data-id="' + c.id + '"]'), inp = row.querySelector('.t-in'), s = document.getElementById('s' + c.id);
    document.getElementById('p' + c.id).textContent = SPLITS[c.id] ? fmt(SPLITS[c.id].split) : '—';
    const isOn = on.has(c.id); row.classList.toggle('on', isOn); inp.disabled = !isOn;
    if (c.id === resp) { s.textContent = 'caused the stop: no notional time'; inp.placeholder = '—'; return; }
    if (!isOn) { s.textContent = ''; inp.placeholder = '—'; return; }
    if (method === 'pace' && SPLITS[c.id] && ratio) {
      const t = Math.round(SPLITS[c.id].split * ratio * 10) / 10;
      inp.placeholder = fmt(t); s.textContent = 'pace: ' + fmt(SPLITS[c.id].split) + ' to the point x ' + ratio.toFixed(3) + ' (median of ' + ratios.length + ')';
      return;
    }
    let ref = method === 'class' ? fin.find(f => f.cls && f.cls === c.cls) : null, note = ref ? 'fastest in ' + c.cls : 'fastest';
    if (!ref) ref = fin[0];
    const why = method === 'pace' ? (!SPLITS[c.id] ? 'no tracker time to the point, so ' : 'no finisher tracked to the point, so ') : '';
    if (ref) { inp.placeholder = fmt(ref.t); s.textContent = why + note + ': #' + ref.car; }
    else { inp.placeholder = 'type a time'; s.textContent = 'nobody finished yet'; if (!inp.value.trim()) missing++; }
  });
  document.getElementById('save').disabled = !on.size;
  document.getElementById('count').textContent = on.size ? on.size + ' crew(s) ticked. ' + (missing ? missing + ' still need a time typed in.' : 'Empty boxes use the suggested time.') : 'No crew ticked.';
}
picks.forEach(p => p.addEventListener('change', refresh));
document.querySelectorAll('input[name=method]').forEach(p => p.addEventListener('change', refresh));
document.getElementById('resp').addEventListener('change', refresh);
document.getElementById('all').addEventListener('change', e => { picks.forEach(p => p.checked = e.target.checked && !p.disabled); refresh(); });
async function loadSplits(lat, lng) {
  const note = document.getElementById('splitNote'); note.textContent = 'Reading the trackers…';
  try {
    const u = new URL(location.href); u.searchParams.set('ajax', 'splits'); u.searchParams.set('lat', lat); u.searchParams.set('lng', lng);
    SPLITS = await (await fetch(u)).json();
    const n = Object.keys(SPLITS).length;
    note.textContent = n ? n + ' crew(s) have a tracker time from their start to this point (shown under "To the point").' : 'No tracker passed within 35 m of this point after its start. Check the point is on the road, or use another method.';
  } catch (e) { SPLITS = {}; note.textContent = 'Could not read the trackers.'; }
  refresh();
}
refresh();

// Map: the stage, and a click marks the blockage (km along the route when the stage has one)
function decode(str) { const pts = []; let i = 0, lat = 0, lng = 0; while (i < str.length) { for (const k of [0, 1]) { let b, sh = 0, r = 0; do { b = str.charCodeAt(i++) - 63; r |= (b & 31) << sh; sh += 5; } while (b >= 32); const d = (r & 1) ? ~(r >> 1) : (r >> 1); if (k) lng += d; else lat += d; } pts.push([lat / 1e5, lng / 1e5]); } return pts; }
function hav(a, b) { const R = 6371, t = Math.PI / 180, dl = (b[0] - a[0]) * t, dn = (b[1] - a[1]) * t; const x = Math.sin(dl / 2) ** 2 + Math.cos(a[0] * t) * Math.cos(b[0] * t) * Math.sin(dn / 2) ** 2; return R * 2 * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x)); }
let route = []; try { if (STAGE.route) route = decode(STAGE.route); } catch (e) { route = []; }
const okA = STAGE.a[0] && STAGE.a[1];
if (window.L && (okA || route.length)) {
  const map = L.map('map'); L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
  const line = route.length > 1 ? route : [STAGE.a, STAGE.b].filter(p => p[0] && p[1]);
  if (line.length > 1) { L.polyline(line, { color: '#E10600', weight: 4 }).addTo(map); map.fitBounds(line, { padding: [20, 20] }); } else map.setView(line[0], 14);
  if (okA) L.marker(STAGE.a, { title: 'Start' }).addTo(map).bindTooltip('Start');
  let mk = null;
  map.on('click', e => {
    const p = [e.latlng.lat, e.latlng.lng]; let km;
    if (route.length > 1) { let best = 1e9, acc = 0; km = 0; for (let i = 0; i < route.length; i++) { if (i) acc += hav(route[i - 1], route[i]); const d = hav(route[i], p); if (d < best) { best = d; km = acc; } } }
    else km = Math.min(hav(STAGE.a, p), STAGE.km || 1e9);
    if (mk) mk.setLatLng(e.latlng); else mk = L.circleMarker(e.latlng, { radius: 9, color: '#0B1530', fillColor: '#F59E0B', fillOpacity: 1 }).addTo(map);
    document.getElementById('bkm').value = km.toFixed(2); document.getElementById('blat').value = p[0].toFixed(6); document.getElementById('blng').value = p[1].toFixed(6);
    loadSplits(p[0], p[1]);
  });
  const la = parseFloat(document.getElementById('blat').value), ln = parseFloat(document.getElementById('blng').value);
  if (la && ln) { mk = L.circleMarker([la, ln], { radius: 9, color: '#0B1530', fillColor: '#F59E0B', fillOpacity: 1 }).addTo(map); }
} else document.getElementById('map').outerHTML = '<p class="warn">This stage has no start point or route on the map, so the blockage point cannot be marked and the pace method cannot be used. Type the km if you know it.</p>';
{ const la = parseFloat(document.getElementById('blat').value), ln = parseFloat(document.getElementById('blng').value); if (la && ln) loadSplits(la, ln); }
</script>
<?php endif; ?>
</body>
</html>
