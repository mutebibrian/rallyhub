<?php
// ============================================================
// Rally Hub — Sprint classification sheet (two lanes, two loops)
// Each loop = Lane A + Lane B: Pos | No. | Crew | Vehicle | Class | Loop 1 (Lane A, Lane B, Loop time) |
// Loop 2 (Lane A, Lane B, Loop time) | Total Time | SR | Diff Leader | Diff Previous | Status
// Included from admin_results.php (view=print&psheet=sprint), which has already
// checked the login and loaded $pdo, $event, $eventId, $sections, $results, $devices, $legs.
//   &final=1      Final Classification / OFFICIAL RESULTS (default: Provisional / UNOFFICIAL)
//   &confirm=1    with final=1: the Clerk of the Course issues Final although some crews have no time
//                 on every stage (e.g. the rest of the event red-flagged / cancelled)
//   &coc=Name     Clerk of the Course name under the signature line
// ============================================================
if (!isset($pdo, $eventId)) { http_response_code(404); exit; }

require_once __DIR__ . '/sprint_lib.php';
$SP = sprint_build($pdo, (int)$eventId, $sections, $results, $devices, $legs);
['rows' => $rows, 'best' => $best, 'loop2Done' => $loop2Done] = $SP;
$lastLoop = 'Loop ' . max(1, (int)$SP['loops']);

// Crews still running without a time on every stage counted (they keep Final locked unless the Clerk confirms)
$need = max(1, (int)($SP['runsNeeded'] ?? 0));
$incomplete = array_values(array_filter($rows, fn($r) => empty($r['out']) && (int)($r['runs'] ?? 0) < $need));
$CONFIRM = !empty($_GET['confirm']);
$FINAL = !empty($_GET['final']) && ($loop2Done || $CONFIRM);
$finalRefused = !empty($_GET['final']) && !$FINAL;
// Stages of this event that were cancelled (red flag): named on the sheet
$cancelled = [];
try { $q = $pdo->prepare("SELECT section_code FROM rally_sections WHERE event_id = ? AND status = 'cancelled' ORDER BY sort_order, id"); $q->execute([$eventId]); $cancelled = array_values(array_unique($q->fetchAll(PDO::FETCH_COLUMN))); } catch (Throwable $e) {}
$cancelNote = $cancelled ? implode(' · ', $cancelled) . ' cancelled' : '';
$after = $SP['after'];
$title = sp_name($event['event_name'] ?? 'Sprint');
$now = new DateTime('now', new DateTimeZone('Africa/Kampala'));
$prm = fn($k, $max = 60) => trim(mb_substr((string)($_GET[$k] ?? ''), 0, $max));
$coc   = $prm('coc') ?: (defined('CLERK_OF_COURSE') ? CLERK_OF_COURSE : '');
$stw   = $prm('stw');                  // Chairman of the Stewards
$obs   = $prm('obs');                  // Observer
$cst   = $prm('cst');                  // Steward
// Uploaded signature images (per event), shown above the signature lines
$SIG = [];
try { $q = $pdo->prepare("SELECT k, v FROM rh_sheet_settings WHERE event_id = ? AND k LIKE 'sig\\_%'"); $q->execute([(int)$eventId]);
      foreach ($q->fetchAll() as $x) if (is_file(__DIR__ . '/' . $x['v'])) $SIG[substr($x['k'], 4)] = $x['v']; } catch (Throwable $e) {}
$sigImg = fn($k) => isset($SIG[$k]) ? '<img class="sigimg" src="' . h($SIG[$k]) . '?v=' . substr(md5($SIG[$k]), 0, 6) . '" alt="">' : '';
$docNo = $prm('doc', 12);              // document number on the notice board, e.g. 5.2
$round = $prm('round', 6);             // championship round
// Class sections after the overall: CRC (car numbers typed on the sheet, since CRC is a cup entered
// separately from the car's class), Buggies (FIA X Cars) and 2WD (from the entry list)
// The CRC list is saved on the server for this event, so every print and link shows it
$crcList = $prm('crc', 200);
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS rh_sheet_settings (event_id INT NOT NULL, k VARCHAR(40) NOT NULL, v VARCHAR(255) NOT NULL DEFAULT '', PRIMARY KEY (event_id, k))");
    if (array_key_exists('crc', $_GET)) {
        $crcList = preg_replace('/[^0-9A-Za-z,; ]/', '', $crcList);
        $pdo->prepare("REPLACE INTO rh_sheet_settings (event_id, k, v) VALUES (?, 'crc', ?)")->execute([(int)$eventId, $crcList]);
    } else {
        $q = $pdo->prepare("SELECT v FROM rh_sheet_settings WHERE event_id = ? AND k = 'crc'"); $q->execute([(int)$eventId]);
        $crcList = (string)($q->fetchColumn() ?: '');
    }
} catch (Throwable $e) {}
$crcNos = array_values(array_filter(array_map(fn($x) => ltrim(trim($x), '0') ?: trim($x), preg_split('/[\s,;]+/', $crcList)), fn($x) => $x !== ''));
$ENTRY = function_exists('rh_entry_list') ? rh_entry_list($pdo) : [];
$entryOf = function ($r) use ($ENTRY) {
    $n = trim((string)$r['car_number']);
    if (isset($ENTRY[$n])) return $ENTRY[$n];
    foreach ($ENTRY as $k => $d) if (ctype_digit((string)$k) && ctype_digit($n) && (int)$k === (int)$n) return $d;
    return ['class' => $r['class'] ?? '', 'drivetrain' => '', 'division' => ''];
};
$normNo = fn($r) => ltrim(trim((string)$r['car_number']), '0') ?: trim((string)$r['car_number']);
$classSecs = [];
// CRC: crews with Cup = CRC (or class CRC) on the Entry List, plus any car numbers typed on the sheet
$crcRows = array_filter($rows, fn($r) => in_array($normNo($r), $crcNos, true) || (function_exists('rh_in_category') && rh_in_category($entryOf($r), 'CRC')));
$classSecs[] = ['CRC', 'Class Winners', $crcRows];
if (function_exists('rh_in_category')) {
    $classSecs[] = ['Buggies', 'FIA X Cars', array_filter($rows, fn($r) => rh_in_category($entryOf($r), 'X Cars'))];
    $classSecs[] = ['2WD', 'Two-wheel drive', array_filter($rows, fn($r) => rh_in_category($entryOf($r), '2WD'))];
}
$classSecs = array_values(array_filter($classSecs, fn($c) => count(array_filter($c[2], fn($r) => $r['ok'])) > 0));
$logo = $champLogo ?? LOGO_FMU;
$RH_LOGO = 'uploads/rallyhublogo.png';
$venue = '';
try { $q = $pdo->prepare("SELECT location FROM rally_events WHERE id = ?"); $q->execute([$eventId]); $venue = trim((string)$q->fetchColumn()); } catch (Throwable $e) {}
if ($venue === '') $venue = trim((string)($branding['venue'] ?? ''));
$when = !empty($event['event_date']) ? date('j F Y', strtotime($event['event_date'])) : '';
$self = 'admin_results.php?event_id=' . (int)$eventId . '&view=print&psheet=sprint';
$keep = http_build_query(array_filter(['coc' => $prm('coc'), 'stw' => $stw, 'obs' => $obs, 'cst' => $cst, 'doc' => $docNo, 'round' => $round, 'crc' => $crcList], fn($v) => $v !== ''));
// FMU NCR Art. 64.2: Unofficial during the event, Provisional at its end, Final once the Stewards approve
$docTitle = $FINAL ? 'Final Classification' : ($loop2Done ? 'Provisional Classification' : 'Unofficial Classification after ' . $after);
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($title) ?> – <?= h($docTitle) ?></title>
<style>
@page { size: A4 landscape; margin: 9mm 10mm 12mm;
  @bottom-left { content: "<?= str_replace(['\\', '"', '<', '>'], '', $title . ' · ' . $docTitle) ?>"; font: 7.5pt Arial, sans-serif; color: #666; }
  @bottom-right { content: "Page " counter(page) " of " counter(pages); font: 7.5pt Arial, sans-serif; color: #666; } }
* { box-sizing: border-box; }
body { margin: 0; background: #e9e9e9; font-family: Arial, Helvetica, sans-serif; color: #111; }
.bar { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 10px 16px; background: #1b1f27; color: #fff; font-size: 14px; }
.bar a, .bar button { background: #fff; color: #111; border: 0; border-radius: 6px; padding: 7px 12px; font: inherit; text-decoration: none; cursor: pointer; }
.bar a.on { background: #f5b400; } .bar button.p { background: #2e7d32; color: #fff; font-weight: bold; }
.bar form { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: 0 0 0 auto; }
.bar input { padding: 6px 8px; border-radius: 6px; border: 0; width: 150px; } .bar input.s { width: 60px; }
.page { width: 277mm; margin: 14px auto; background: #fff; padding: 9mm 10mm 10mm; box-shadow: 0 2px 12px rgba(0,0,0,.18); position: relative; }
/* Letterhead: white, FMU left, title centred, document box right */
.lh { display: grid; grid-template-columns: 52mm 1fr 52mm; align-items: center; gap: 4mm; padding-bottom: 3mm; }
.lh .logos { display: flex; align-items: center; gap: 3mm; } .lh .logos img { max-height: 21mm; max-width: 40mm; object-fit: contain; }
.lh .mid { text-align: center; }
.lh .champ { font-size: 8.5pt; letter-spacing: .12em; text-transform: uppercase; color: #444; }
.lh h1 { margin: 1mm 0 0; font-size: 18pt; letter-spacing: .01em; }
.lh .meta { margin-top: 1mm; font-size: 9.5pt; color: #333; }
.doc { border: .3mm solid #111; font-size: 8.5pt; justify-self: end; width: 50mm; }
.doc div { display: flex; justify-content: space-between; gap: 2mm; padding: 1mm 2mm; border-top: .2mm solid #bbb; }
.doc div:first-child { border-top: 0; background: #111; color: #fff; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.doc span { color: #555; } .doc div:first-child span { color: #fff; }
.flag { display: flex; height: 1.2mm; -webkit-print-color-adjust: exact; print-color-adjust: exact; } .flag i { flex: 1; } .flag i:nth-child(3n+1) { background: #000; } .flag i:nth-child(3n+2) { background: #fcdc04; } .flag i:nth-child(3n) { background: #d90000; }
.cls { display: flex; justify-content: space-between; align-items: flex-end; gap: 4mm; margin: 4mm 0 3mm; }
.cls h2 { margin: 0; font-size: 14pt; text-transform: uppercase; letter-spacing: .03em; }
.cls .sub { font-size: 9pt; color: #555; margin-top: .8mm; }
.status { font-weight: 900; letter-spacing: .16em; font-size: 10.5pt; padding: 1.2mm 3mm; border: .4mm solid currentColor; color: #b71c1c; white-space: nowrap; }
.status.off { color: #1b5e20; }
.wm { position: fixed; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; z-index: 3; }
.wm img { width: 34%; opacity: .035; }
.note { background: #fff3cd; color: #5c4400; padding: 8px 16px; font-size: 14px; }
table { width: 100%; border-collapse: collapse; font-size: 8.6pt; }
th small { display: block; font-weight: normal; font-size: 6.8pt; color: #555; }
th.lp { text-align: center; background: #dcdcdc; letter-spacing: .06em; text-transform: uppercase; }
th.ln, th.lt { text-align: center; font-size: 7.8pt; }
td.lt { background: #f1f1f1 !important; } td.lt.b { font-weight: 900; }
td.tot { font-size: 9.2pt; }
th, td { border: .2mm solid #9e9e9e; padding: 1.5mm 1.4mm; text-align: left; vertical-align: middle; }
thead th { font-weight: bold; vertical-align: top; background: #ececec; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
thead { display: table-header-group; } tr { page-break-inside: avoid; }
tbody tr:nth-child(even) td { background: #fafafa; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.t { font-family: "DejaVu Sans Mono", Consolas, "Courier New", monospace; font-weight: bold; white-space: nowrap; }
.w { display: block; font-size: 6.5pt; letter-spacing: .08em; font-weight: normal; margin-top: .4mm; }
.ln { text-align: center; } .ln.b { font-weight: 900; }
.nc td { color: #444; }
.foot { margin-top: 4mm; font-size: 8.5pt; color: #333; }
.sigs { display: flex; justify-content: space-between; gap: 20mm; margin-top: 12mm; page-break-inside: avoid; }
.sig { flex: 0 0 70mm; position: relative; } .sig .line { border-top: .3mm solid #000; margin-top: 14mm; padding-top: 1.2mm; }
.sigimg { position: absolute; left: 2mm; bottom: calc(100% - 15.5mm); max-height: 16mm; max-width: 60mm; object-fit: contain; }
.sigp { background: #fff; margin: 0; padding: 8px 16px; display: flex; flex-wrap: wrap; gap: 14px; align-items: center; font-size: 13px; border-bottom: 1px solid #ddd; }
.sigp form { display: flex; gap: 6px; align-items: center; margin: 0; } .sigp img { height: 28px; border: 1px solid #ddd; background: #fff; }
.sigp button { border: 0; border-radius: 5px; padding: 5px 9px; cursor: pointer; } .sigp .x { background: #eee; }
.sig b { display: block; font-size: 10.5pt; min-height: 4mm; } .sig span { font-size: 9.5pt; color: #333; }
.sig .tm { font-size: 8.5pt; color: #555; margin-top: 1mm; }
/* Top three: gold, silver, bronze */
tr.pod td { -webkit-print-color-adjust: exact; print-color-adjust: exact; font-weight: bold; }
tbody tr.p1 td, tbody tr.p1 td.lt { background: #fff1c1 !important; } tbody tr.p2 td, tbody tr.p2 td.lt { background: #e7ecf1 !important; } tbody tr.p3 td, tbody tr.p3 td.lt { background: #f6e2d0 !important; }
tr.p1 td.pc { box-shadow: inset 1.6mm 0 0 #d4a017; } tr.p2 td.pc { box-shadow: inset 1.6mm 0 0 #8f9aa5; } tr.p3 td.pc { box-shadow: inset 1.6mm 0 0 #b06a2c; }
.md { display: inline-block; width: 5.4mm; height: 5.4mm; line-height: 5.4mm; border-radius: 50%; color: #fff; text-align: center; font-weight: bold; font-size: 8.5pt; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.md1 { background: #d4a017; } .md2 { background: #8f9aa5; } .md3 { background: #b06a2c; }
.pods { display: flex; gap: 4mm; margin: 0 0 3mm; }
.podb { flex: 1; display: flex; align-items: center; gap: 3mm; border: .5mm solid; border-radius: 2.5mm; padding: 2mm 3mm; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.podb.p1 { border-color: #d4a017; background: #fff8dc; } .podb.p2 { border-color: #8f9aa5; background: #f1f4f7; } .podb.p3 { border-color: #b06a2c; background: #fbeee2; }
.podb .md { width: 8mm; height: 8mm; line-height: 8mm; font-size: 12pt; flex: none; }
.podb .pn { flex: 1; min-width: 0; } .podb .pn b { display: block; font-size: 10pt; } .podb .pn span { font-size: 8.5pt; color: #444; }
.podb .pt { font-family: "DejaVu Sans Mono", Consolas, monospace; font-weight: bold; font-size: 11pt; }
.clsp { page-break-before: always; }
.csec { page-break-inside: avoid; margin-top: 5mm; }
.csec h3 { margin: 0 0 2mm; font-size: 13pt; text-transform: uppercase; border-left: 2mm solid #c8102e; padding-left: 2.5mm; }
.csec h3 small { font-size: 9pt; color: #555; text-transform: none; font-weight: normal; margin-left: 2mm; }
.empty { padding: 10mm; text-align: center; color: #555; border: .2mm solid #9e9e9e; }
@media print { body { background: #fff; } .bar, .note, .sigp { display: none; } .page { width: 277mm; margin: 0 auto; padding: 0; box-shadow: none; break-inside: avoid; } .page + .page { break-before: page; } }
/* While printing, each page is shrunk to fit one A4 landscape sheet (see the script at the end) */
.fitting .page { width: 277mm !important; padding: 0 !important; margin: 0 !important; }
.page.tight th, .page.tight td { padding: .7mm 1.2mm; } .page.tight .csec { margin-top: 3mm; } .page.tight .sigs { margin-top: 7mm; }
@media screen and (max-width: 900px) { .page { width: auto; margin: 8px; padding: 12px; overflow-x: auto; } .lh { grid-template-columns: 1fr; text-align: center; } .lh .logos, .doc { justify-self: center; } .cls { flex-wrap: wrap; } table { min-width: 900px; } }
</style></head><body>
<div class="bar">
  <a href="admin_results.php?event_id=<?= (int)$eventId ?>&view=print">← Back</a>
  <a href="<?= h($self . ($keep ? '&' . $keep : '')) ?>" class="<?= $FINAL ? '' : 'on' ?>"><?= $loop2Done ? 'Provisional' : 'Unofficial' ?></a>
  <?php if ($loop2Done): ?><a href="<?= h($self . '&final=1' . ($keep ? '&' . $keep : '')) ?>" class="<?= $FINAL ? 'on' : '' ?>">Final / Official</a>
  <?php else:
    $missTxt = implode("\n", array_map(fn($r) => '#' . $r['car_number'] . ' ' . trim((string)($r['driver_name'] ?? '')) . ' — ' . (int)($r['runs'] ?? 0) . ' of ' . $need . ' stages', array_slice($incomplete, 0, 25)));
    $ask = 'Issue the FINAL / OFFICIAL classification after ' . $lastLoop . '?' . ($cancelNote ? "\n(" . $cancelNote . ')' : '')
         . ($incomplete ? "\n\nThese crews do not have a time on every stage and will be classified on the stages they completed:\n" . $missTxt . (count($incomplete) > 25 ? "\n…" : '') : '')
         . "\n\nOnly do this on the Clerk of the Course's / Stewards' decision."; ?>
  <a href="<?= h($self . '&final=1&confirm=1' . ($keep ? '&' . $keep : '')) ?>" class="<?= $FINAL ? 'on' : '' ?>" onclick="return confirm(<?= h(json_encode($ask)) ?>)" title="<?= $incomplete ? h(count($incomplete) . ' crew(s) without a time on every stage') : 'Every crew has a time on every stage' ?>">Final / Official (after <?= h($lastLoop) ?>)</a><?php endif; ?>
  <button class="p" onclick="window.print()">Print / Save as PDF</button>
  <form method="get" id="setf"><input type="hidden" name="event_id" value="<?= (int)$eventId ?>"><input type="hidden" name="view" value="print"><input type="hidden" name="psheet" value="sprint"><?php if ($FINAL): ?><input type="hidden" name="final" value="1"><?php if ($CONFIRM): ?><input type="hidden" name="confirm" value="1"><?php endif; ?><?php endif; ?>
    <input class="s" name="doc" value="<?= h($docNo) ?>" placeholder="Doc no." title="Document number">
    <input class="s" name="round" value="<?= h($round) ?>" placeholder="Round" title="Championship round">
    <input name="stw" value="<?= h($stw) ?>" placeholder="Chairman of Stewards" title="Chairman of the Stewards">
    <input name="obs" value="<?= h($obs) ?>" placeholder="Observer" title="Observer">
    <input name="cst" value="<?= h($cst) ?>" placeholder="Steward" title="Steward">
    <input name="crc" value="<?= h($crcList) ?>" placeholder="CRC cars e.g. 38,24,15" title="Car numbers in the CRC, comma separated">
    <button type="submit">Set</button></form>
</div>
<script>
// Remember the document details on this computer, so they are filled in next time
(function () {
  var K = 'rh_sprint_sheet_<?= (int)$eventId ?>', f = document.getElementById('setf'), names = ['doc', 'round', 'stw', 'obs', 'cst'];
  try {
    var u = new URLSearchParams(location.search), saved = JSON.parse(localStorage.getItem(K) || '{}'), add = false;
    if (names.every(function (n) { return !u.get(n); })) names.forEach(function (n) { if (saved[n]) { u.set(n, saved[n]); add = true; } });
    if (add) { location.replace('?' + u.toString()); return; }
    f.addEventListener('submit', function () { var o = {}; names.forEach(function (n) { o[n] = f.elements[n].value; }); localStorage.setItem(K, JSON.stringify(o)); });
  } catch (e) {}
})();
</script>
<?php if ($FINAL && $incomplete): ?><div class="note">Final issued with <?= count($incomplete) ?> crew(s) not having a time on every stage: <?= h(implode(', ', array_map(fn($r) => '#' . $r['car_number'], $incomplete))) ?>. They are classified on the stages they completed. (This note does not print.)</div><?php endif; ?>
<div class="sigp"><b>Signatures</b>
<?php $bq = 'event_id=' . (int)$eventId . '&view=print&psheet=sprint' . (!empty($_GET['final']) ? '&final=1' : '') . (!empty($_GET['confirm']) ? '&confirm=1' : '') . '&' . http_build_query(array_filter(['stw' => $stw, 'obs' => $obs, 'cst' => $cst, 'doc' => $docNo, 'round' => $round], fn($v) => $v !== ''), '', '&', PHP_QUERY_RFC3986);
foreach (['stw' => 'Chairman of the Stewards', 'obs' => 'Observer', 'cst' => 'Steward'] as $rk => $rl): ?>
  <form method="post" action="admin_results.php" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h($CSRF ?? '') ?>"><input type="hidden" name="action" value="sheet_signature">
    <input type="hidden" name="event_id" value="<?= (int)$eventId ?>"><input type="hidden" name="role" value="<?= $rk ?>"><input type="hidden" name="back" value="<?= h($bq) ?>">
    <span><?= h($rl) ?>:</span>
    <?php if (isset($SIG[$rk])): ?><img src="<?= h($SIG[$rk]) ?>" alt=""><button class="x" name="remove" value="1" onclick="return confirm('Remove this signature?')">Remove</button><?php endif; ?>
    <input type="file" name="sig" accept="image/png,image/jpeg,image/webp" onchange="this.form.submit()" title="Upload a signature picture (PNG with a transparent background looks best)">
  </form>
<?php endforeach; ?>
</div>
<?php if (!empty($msg)): ?><div class="note" style="background:<?= !empty($msgOk) ? '#e8f7ee;color:#0a5' : '#fde8e8;color:#900' ?>"><?= h($msg) ?></div><?php endif; ?>
<?php if ($rows): ?><div class="note" style="background:#e8f1fb;color:#123">Class pages: <?php foreach ($classSecs as [$cN, , $cR]): ?><b><?= h($cN) ?></b> <?= h(implode(', ', array_map(fn($r) => '#' . trim((string)$r['car_number']), array_filter($cR, fn($r) => $r['ok'])))) ?> &nbsp; <?php endforeach; ?>Change a crew's Drive, Class or Cup (CRC) on the <a href="entry_list.php?event_id=<?= (int)$eventId ?>">Entry List</a> and reload this page.</div><?php endif; ?>
<?php if ($finalRefused): ?><div class="note">Official results can only be published after <?= h($lastLoop) ?>, once every crew still running has a time on every stage. This sheet is shown as provisional.</div><?php endif; ?>
<div class="wm"><img src="<?= h($RH_LOGO) ?>" alt=""></div>
<div class="page">
  <div class="lh">
    <div class="logos"><img src="<?= h($logo) ?>" alt="FMU"><?php if (!empty($clubLogo)): ?><img src="<?= h($clubLogo) ?>" alt="Organising club"><?php endif; ?></div>
    <div class="mid">
      <div class="champ">FMU Sprint Championship<?= $round !== '' ? ' · Round ' . h($round) : '' ?></div>
      <h1><?= h($title) ?></h1>
      <div class="meta"><?= h(implode(' · ', array_filter([$venue, $when]))) ?></div>
    </div>
    <?php if ($FINAL): ?><div></div><?php else: ?><div class="doc">
      <div><span>Document</span><b><?= $docNo !== '' ? h($docNo) : '&nbsp;' ?></b></div>
      <div><span>Date</span><b><?= h($now->format('j M Y')) ?></b></div>
      <div><span>Time</span><b><?= h($now->format('H:i')) ?></b></div>
      <div><span>From</span><b>Clerk of the Course</b></div>
      <div><span>To</span><b>All competitors</b></div>
    </div><?php endif; ?>
  </div>
  <div class="flag"><i></i><i></i><i></i><i></i><i></i><i></i></div>
  <div class="cls">
    <div><h2><?= h($docTitle) ?></h2></div>
    <?php if (!$FINAL): ?><div class="status">UNOFFICIAL RESULTS</div><?php endif; ?>
  </div>
  <?php if (!$rows): ?>
    <div class="empty">No times have been captured for this event yet.</div>
  <?php else: ?>
  <?= sprint_podium($rows) ?>
  <?= sprint_table($rows, $best, $SP, false) ?>
  <?php endif; ?>
  <div class="foot"><?= $FINAL
      ? 'Final classification' . ($cancelled ? ' after ' . $lastLoop . ' (' . $cancelNote . ')' : '') . ', approved by the Stewards of the Meeting.'
      : ($loop2Done ? 'Provisional classification, published subject to any protests and appeals and to the approval of the Stewards of the Meeting.'
                    : 'Unofficial classification, published during the event for information. Times may change.') ?>
      MAX = maximum time, fastest time on that lane + 5 min (SSR Art. 12.6).</div>
  <div class="sigs">
    <div class="sig"><?= $sigImg('stw') ?><div class="line"><b><?= h($stw) ?></b><span>Chairman of the Stewards</span></div><div class="tm">Time of publication: <?= h($now->format('H:i')) ?></div></div>
    <div class="sig"><?= $sigImg('obs') ?><div class="line"><b><?= h($obs) ?></b><span>Observer</span></div></div>
    <div class="sig"><?= $sigImg('cst') ?><div class="line"><b><?= h($cst) ?></b><span>Steward</span></div></div>
  </div>
</div>
<?php if ($rows && $classSecs): ?>
<div class="page clsp">
  <div class="lh">
    <div class="logos"><img src="<?= h($logo) ?>" alt="FMU"><?php if (!empty($clubLogo)): ?><img src="<?= h($clubLogo) ?>" alt="Organising club"><?php endif; ?></div>
    <div class="mid">
      <div class="champ">FMU Sprint Championship<?= $round !== '' ? ' · Round ' . h($round) : '' ?></div>
      <h1><?= h($title) ?></h1>
      <div class="meta"><?= h(implode(' · ', array_filter([$venue, $when]))) ?></div>
    </div>
    <?php if ($FINAL): ?><div></div><?php else: ?><div class="status" style="justify-self:end">UNOFFICIAL RESULTS</div><?php endif; ?>
  </div>
  <div class="flag"><i></i><i></i><i></i><i></i><i></i><i></i></div>
  <div class="cls"><div><h2>Class Results · <?= h(implode(' · ', array_map(fn($c) => $c[0], $classSecs))) ?></h2></div></div>
  <?php foreach ($classSecs as [$cName, $cSub, $cRows]): $cRows = sprint_rerank(array_values($cRows)); ?>
  <div class="csec">
    <h3><?= h($cName) ?><small><?= h($cSub) ?></small></h3>
    <?= sprint_podium($cRows) ?>
    <?= sprint_table($cRows, $best, $SP, false) ?>
  </div>
  <?php endforeach; ?>
  <div class="sigs">
    <div class="sig"><?= $sigImg('stw') ?><div class="line"><b><?= h($stw) ?></b><span>Chairman of the Stewards</span></div><div class="tm">Time of publication: <?= h($now->format('H:i')) ?></div></div>
    <div class="sig"><?= $sigImg('obs') ?><div class="line"><b><?= h($obs) ?></b><span>Observer</span></div></div>
    <div class="sig"><?= $sigImg('cst') ?><div class="line"><b><?= h($cst) ?></b><span>Steward</span></div></div>
  </div>
</div>
<?php endif; ?>
<script>
/* Fit every page onto one printed sheet: A4 landscape minus the @page margins = 277 x 189 mm. */
(function () {
  var MM = 96 / 25.4, H = 186 * MM;   // a little under 189 mm so rounding never spills onto a new sheet
  function fit() {
    document.documentElement.classList.add('fitting');
    document.querySelectorAll('.page').forEach(function (p) {
      p.style.zoom = ''; p.classList.remove('tight');
      var h = p.getBoundingClientRect().height, z = 1;
      if (h <= H) return;
      p.classList.add('tight');                // first close up the row spacing, then shrink only what is still needed
      h = p.getBoundingClientRect().height;
      if (h <= H) return;
      z = Math.floor(H / h * 1000) / 1000;
      for (var i = 0; i < 25; i++) {          // re-measure: text wrapping can change once shrunk
        p.style.zoom = String(z);
        if (p.getBoundingClientRect().height <= H) break;
        z = Math.floor(z * 970) / 1000;
      }
    });
    document.documentElement.classList.remove('fitting');
  }
  function unfit() { document.querySelectorAll('.page').forEach(function (p) { p.style.zoom = ''; p.classList.remove('tight'); }); }
  window.addEventListener('beforeprint', fit);
  window.addEventListener('afterprint', unfit);
  if (window.matchMedia) { var m = window.matchMedia('print'); var cb = function (e) { if (e.matches) fit(); }; m.addEventListener ? m.addEventListener('change', cb) : m.addListener(cb); }
})();
</script>
</body></html>
<?php exit;
