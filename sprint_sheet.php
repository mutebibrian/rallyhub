<?php
// ============================================================
// Rally Hub — Sprint classification sheet (two lanes, two loops)
// Laid out like the FMU sprint sheet: Pos | No. | Crew | Vehicle | Class | Loop 1 Time | Lane |
// Loop 2 Time | Lane | Total Time | SR | Diff Leader | Diff Previous | Status
// Included from admin_results.php (view=print&psheet=sprint), which has already
// checked the login and loaded $pdo, $event, $eventId, $sections, $results, $devices, $legs.
//   &final=1      Final Classification / OFFICIAL RESULTS (default: Provisional / UNOFFICIAL)
//   &coc=Name     Clerk of the Course name under the signature line
// ============================================================
if (!isset($pdo, $eventId)) { http_response_code(404); exit; }

// --- Lane of each stage: "Lane A" / "Lane B" in the stage name, else in stage order A, B, …
$laneOf = []; $i = 0;
foreach ($sections as $s) {
    $nm = trim(($s['section_name'] ?? '') . ' ' . ($s['section_code'] ?? ''));
    $laneOf[(int)$s['id']] = preg_match('/\blane\s*([A-Z])\b/i', $nm, $m) ? strtoupper($m[1]) : chr(65 + $i);
    $i++;
}
$secOrder = array_flip(array_map(fn($s) => (int)$s['id'], $sections));

// --- When each car started each lane (its earlier run is Loop 1)
$startAt = [];   // [car][sid] => timestamp
try {
    $q = $pdo->prepare("SELECT d.car_number, st.section_id, st.start_time FROM section_times st JOIN devices d ON d.id = st.device_id
                        WHERE st.event_id = ? AND st.start_time IS NOT NULL");
    $q->execute([$eventId]);
    foreach ($q as $r) $startAt[trim((string)$r['car_number'])][(int)$r['section_id']] = strtotime($r['start_time']);
} catch (Throwable $e) {}
if ($sections) try {
    $ids = array_map(fn($s) => (int)$s['id'], $sections);
    $q = $pdo->prepare("SELECT rhs.rally_section_id AS sid, st.car_number, st.start_time FROM rhl_start_times st
                        JOIN rhl_sections rhs ON rhs.id = st.section_id
                        WHERE rhs.rally_section_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND st.start_time IS NOT NULL");
    $q->execute($ids);
    foreach ($q as $r) { $c = trim((string)$r['car_number']); $sid = (int)$r['sid']; $startAt[$c][$sid] ??= strtotime($r['start_time']); }
} catch (Throwable $e) {}

// --- Restart after retirement (Art. 54.2) per car → "SR"
$restart = [];
foreach ($results as $sid => $rows) foreach ($rows as $r) if (!empty($r['restart'])) $restart[trim((string)($r['car_number'] ?? ''))] = true;

// --- Rows: overall order (every crew, CRC and 2WD included)
$rows = classRows($results, $sections, $devices, $legs, '*');
$loopsRun = 0;
foreach ($rows as &$r) {
    $car = trim((string)$r['car_number']);
    $runs = [];
    foreach ($r['stage_times'] ?? [] as $sid => $t) $runs[] = ['sid' => (int)$sid, 'time' => (float)$t['time'] + (float)$t['penalty'], 'at' => $startAt[$car][(int)$sid] ?? null];
    usort($runs, fn($a, $b) => ($a['at'] !== null && $b['at'] !== null && $a['at'] !== $b['at']) ? $a['at'] <=> $b['at'] : ($secOrder[$a['sid']] ?? 0) <=> ($secOrder[$b['sid']] ?? 0));
    $r['loops'] = array_map(fn($x) => ['time' => $x['time'], 'lane' => $laneOf[$x['sid']] ?? ''], array_slice($runs, 0, 2));
    $loopsRun = max($loopsRun, count($r['loops']));
    $r['sr'] = isset($restart[$car]);
}
unset($r);
// Fastest Loop 1 and Loop 2 → "WINNER"
$best = [0 => null, 1 => null];
foreach ($rows as $r) foreach ([0, 1] as $L) if (isset($r['loops'][$L]) && ($best[$L] === null || $r['loops'][$L]['time'] < $best[$L])) $best[$L] = $r['loops'][$L]['time'];

// --- Formatting
function sp_t($sec) {   // 2:43.000 / 1:02:43.000
    if ($sec === null) return '';
    $ms = (int)round($sec * 1000); $h = intdiv($ms, 3600000); $m = intdiv($ms % 3600000, 60000); $s = ($ms % 60000) / 1000;
    return $h ? sprintf('%d:%02d:%06.3f', $h, $m, $s) : sprintf('%d:%06.3f', $m, $s);
}
function sp_d($sec) { return $sec === null ? '–' : '+' . sp_t(abs($sec)); }   // +0:02.060
function sp_name($s) {   // keep names as entered; only ALL-CAPS ones are put in name case
    $s = trim(preg_replace('/\s+/', ' ', (string)$s));
    return ($s !== '' && $s === mb_strtoupper($s) && preg_match('/[A-Z]{3}/', $s)) ? mb_convert_case(mb_strtolower($s), MB_CASE_TITLE) : $s;
}
function sp_status($r) {
    if ($r['ok']) return 'FINISHED';
    return ['dnf' => 'RETIRED', 'dns' => 'DID NOT START', 'dsq' => 'DISQUALIFIED'][$r['out_status'] ?? ''] ?? 'NOT CLASSIFIED';
}
$FINAL = !empty($_GET['final']);
$after = $loopsRun >= 2 ? 'Loop 2' : 'Loop 1';
$title = sp_name($event['event_name'] ?? 'Sprint');
$tz = new DateTimeZone('Africa/Kampala');
$published = (new DateTime('now', $tz))->format('j M Y H:i');
$coc = trim(mb_substr((string)($_GET['coc'] ?? (defined('CLERK_OF_COURSE') ? CLERK_OF_COURSE : '')), 0, 60));
$logo = $champLogo ?? LOGO_FMU;
$self = 'admin_results.php?event_id=' . (int)$eventId . '&view=print&psheet=sprint';
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($title) ?> – <?= $FINAL ? 'Final' : 'Provisional' ?> Classification after <?= $after ?></title>
<style>
@page { size: A4 landscape; margin: 10mm 10mm 12mm; }
* { box-sizing: border-box; }
body { margin: 0; background: #e9e9e9; font-family: Arial, Helvetica, sans-serif; color: #000; }
.bar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 16px; background: #1b1f27; color: #fff; font-size: 14px; }
.bar a, .bar button { background: #fff; color: #111; border: 0; border-radius: 6px; padding: 7px 12px; font: inherit; text-decoration: none; cursor: pointer; }
.bar a.on { background: #f5b400; } .bar button.p { background: #2e7d32; color: #fff; font-weight: bold; }
.bar form { display: flex; gap: 6px; align-items: center; margin: 0 0 0 auto; }
.bar input { padding: 6px 8px; border-radius: 6px; border: 0; width: 180px; }
.page { width: 277mm; margin: 14px auto; background: #fff; padding: 8mm 9mm 10mm; box-shadow: 0 2px 12px rgba(0,0,0,.18); }
.head { position: relative; text-align: center; padding: 2mm 30mm 4mm; border-bottom: 2.2mm solid #000; margin-bottom: 4mm; }
.head img { position: absolute; right: 0; top: 0; height: 24mm; }
.head h1 { margin: 0; font-size: 22pt; } .head h2 { margin: 1.5mm 0 0; font-size: 15pt; }
.head h3 { margin: 2.5mm 0 0; font-size: 15pt; letter-spacing: .22em; font-weight: 900; }
.head .pub { margin-top: 2mm; color: #555; font-size: 10pt; }
table { width: 100%; border-collapse: collapse; font-size: 9.5pt; }
th, td { border: 1px solid #b5b5b5; padding: 1.6mm 1.4mm; text-align: left; vertical-align: middle; }
thead th { font-weight: bold; vertical-align: top; } thead { display: table-header-group; }
tr { page-break-inside: avoid; }
.t { font-family: "DejaVu Sans Mono", Consolas, "Courier New", monospace; font-weight: bold; white-space: nowrap; }
.w { display: block; font-size: 6.5pt; letter-spacing: .08em; font-weight: normal; margin-top: .4mm; }
.ln { text-align: center; } .ln.b { font-weight: 900; }
.nc td { color: #444; }
.sig { margin-top: 14mm; width: 80mm; page-break-inside: avoid; }
.sig .line { border-top: 1px solid #000; height: 16mm; }
.sig b { display: block; font-size: 12pt; } .sig span { font-size: 12pt; }
.empty { padding: 10mm; text-align: center; color: #555; border: 1px solid #b5b5b5; }
@media print { body { background: #fff; } .bar { display: none; } .page { width: auto; margin: 0; padding: 0; box-shadow: none; } }
@media (max-width: 900px) { .page { width: auto; margin: 8px; padding: 12px; overflow-x: auto; } .head { padding: 0 0 4mm; } .head img { position: static; height: 50px; } table { min-width: 900px; } }
</style></head><body>
<div class="bar">
  <a href="admin_results.php?event_id=<?= (int)$eventId ?>&view=print">← Back</a>
  <a href="<?= h($self . ($coc !== '' ? '&coc=' . rawurlencode($coc) : '')) ?>" class="<?= $FINAL ? '' : 'on' ?>">Provisional / Unofficial</a>
  <a href="<?= h($self . '&final=1' . ($coc !== '' ? '&coc=' . rawurlencode($coc) : '')) ?>" class="<?= $FINAL ? 'on' : '' ?>">Final / Official</a>
  <button class="p" onclick="window.print()">Print / Save as PDF</button>
  <form method="get"><input type="hidden" name="event_id" value="<?= (int)$eventId ?>"><input type="hidden" name="view" value="print"><input type="hidden" name="psheet" value="sprint"><?php if ($FINAL): ?><input type="hidden" name="final" value="1"><?php endif; ?>
    <label for="coc">Clerk of the Course</label><input id="coc" name="coc" value="<?= h($coc) ?>" placeholder="Name"><button type="submit">Set</button></form>
</div>
<div class="page">
  <div class="head">
    <img src="<?= h($logo) ?>" alt="FMU">
    <h1><?= h($title) ?></h1>
    <h2><?= $FINAL ? 'Final' : 'Provisional' ?> Classification after <?= $after ?></h2>
    <h3><?= $FINAL ? 'OFFICIAL RESULTS' : 'UNOFFICIAL RESULTS' ?></h3>
    <div class="pub">Published: <?= h($published) ?></div>
  </div>
  <?php if (!$rows): ?>
    <div class="empty">No times have been captured for this event yet.</div>
  <?php else: ?>
  <table>
    <thead><tr><th>Pos</th><th>No.</th><th>Crew</th><th>Vehicle</th><th>Class</th><th>Loop 1<br>Time</th><th>Lane</th><th>Loop 2<br>Time</th><th>Lane</th><th>Total Time</th><th>SR</th><th>Diff<br>Leader</th><th>Diff<br>Previous</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $no = trim((string)$r['car_number']); $no = '#' . (ctype_digit($no) ? str_pad($no, 2, '0', STR_PAD_LEFT) : $no);
        $crew = implode(' / ', array_filter([sp_name($r['driver_name'] ?? ''), sp_name($r['co_driver'] ?? '')], fn($x) => $x !== ''));
        $veh = sp_name(trim((string)($r['car_model'] ?? '') ?: (string)($r['vehicle_name'] ?? ''))); ?>
      <tr class="<?= $r['ok'] ? '' : 'nc' ?>">
        <td><?= h($r['pos']) ?></td><td><?= h($no) ?></td><td><?= h($crew) ?></td><td><?= h($veh) ?></td><td><?= h(trim((string)($r['class'] ?? ''))) ?></td>
        <?php foreach ([0, 1] as $L): $lp = $r['loops'][$L] ?? null; $win = $lp && $best[$L] !== null && abs($lp['time'] - $best[$L]) < 0.0005; ?>
          <td class="t"><?= $lp ? h(sp_t($lp['time'])) . ($win ? '<span class="w">WINNER</span>' : '') : '' ?></td>
          <td class="ln<?= $win ? ' b' : '' ?>"><?= $lp ? h($lp['lane']) : '' ?></td>
        <?php endforeach; ?>
        <td class="t"><?= $r['ok'] ? h(sp_t($r['grand_total'])) : '' ?></td>
        <td><?= $r['sr'] ? 'SR' : '' ?></td>
        <td class="t"><?= $r['ok'] ? h(sp_d($r['dfl'])) : '' ?></td>
        <td class="t"><?= $r['ok'] ? h(sp_d($r['dpv'])) : '' ?></td>
        <td><?= h(sp_status($r)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <div class="sig"><div class="line"></div><b><?= $coc !== '' ? h($coc) : '&nbsp;' ?></b><span>Clerk of the Course</span></div>
</div>
</body></html>
<?php exit;
