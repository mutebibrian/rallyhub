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

require_once __DIR__ . '/sprint_lib.php';
['rows' => $rows, 'best' => $best, 'loop2Done' => $loop2Done, 'loopsRun' => $loopsRun] = sprint_build($pdo, (int)$eventId, $sections, $results, $devices, $legs);

$FINAL = !empty($_GET['final']) && $loop2Done;
$finalRefused = !empty($_GET['final']) && !$loop2Done;
$after = $loop2Done ? 'Loop 2' : 'Loop 1';
$title = sp_name($event['event_name'] ?? 'Sprint');
$tz = new DateTimeZone('Africa/Kampala');
$published = (new DateTime('now', $tz))->format('j M Y H:i');
$coc = trim(mb_substr((string)($_GET['coc'] ?? (defined('CLERK_OF_COURSE') ? CLERK_OF_COURSE : '')), 0, 60));
$logo = $champLogo ?? LOGO_FMU;
$RH_LOGO = 'uploads/rallyhublogo.png';
$venue = trim((string)($branding['venue'] ?? ''));
$when = !empty($event['event_date']) ? date('l j F Y', strtotime($event['event_date'])) : '';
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
.lh { display: grid; grid-template-columns: 1fr auto; align-items: center; gap: 6mm; padding: 4mm 5mm; background: #0d1b3d; color: #fff; border-radius: 2mm 2mm 0 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.lh .fmu { height: 24mm; background: #fff; border-radius: 1.5mm; padding: 1.5mm 3mm; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.lh .ev { font-size: 9pt; letter-spacing: .14em; text-transform: uppercase; color: #9fb4e6; }
.lh h1 { margin: .8mm 0 0; font-size: 19pt; line-height: 1.1; }
.lh .meta { margin-top: 1mm; font-size: 9.5pt; color: #d6def3; }
.stripe { height: 1.6mm; background: linear-gradient(90deg, #e53935 0 33%, #f5b400 33% 66%, #1e88e5 66%); -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.cls { display: flex; justify-content: space-between; align-items: center; gap: 4mm; margin: 3.5mm 0 3.5mm; }
.cls h2 { margin: 0; font-size: 14pt; }
.cls .pub { font-size: 9pt; color: #555; margin-top: .6mm; }
.badge { border: .6mm solid #c62828; color: #c62828; font-weight: 900; letter-spacing: .18em; padding: 1.6mm 4mm; border-radius: 1.5mm; font-size: 11pt; white-space: nowrap; }
.badge.off { border-color: #2e7d32; color: #2e7d32; }
.wm { position: fixed; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; z-index: 3; }
.wm img { width: 62%; max-width: 190mm; opacity: .07; transform: rotate(-24deg); }
.note { background: #fff3cd; color: #5c4400; padding: 8px 16px; font-size: 14px; }
thead th { background: #eef1f8; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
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
@media (max-width: 900px) { .page { width: auto; margin: 8px; padding: 12px; overflow-x: auto; } .lh .fmu { height: 16mm; } .cls { flex-wrap: wrap; } table { min-width: 900px; } }
</style></head><body>
<div class="bar">
  <a href="admin_results.php?event_id=<?= (int)$eventId ?>&view=print">← Back</a>
  <a href="<?= h($self . ($coc !== '' ? '&coc=' . rawurlencode($coc) : '')) ?>" class="<?= $FINAL ? '' : 'on' ?>">Provisional / Unofficial</a>
  <?php if ($loop2Done): ?><a href="<?= h($self . '&final=1' . ($coc !== '' ? '&coc=' . rawurlencode($coc) : '')) ?>" class="<?= $FINAL ? 'on' : '' ?>">Final / Official</a>
  <?php else: ?><a style="opacity:.5;cursor:not-allowed" title="Available once every crew has finished Loop 2">Final / Official (after Loop 2)</a><?php endif; ?>
  <button class="p" onclick="window.print()">Print / Save as PDF</button>
  <form method="get"><input type="hidden" name="event_id" value="<?= (int)$eventId ?>"><input type="hidden" name="view" value="print"><input type="hidden" name="psheet" value="sprint"><?php if ($FINAL): ?><input type="hidden" name="final" value="1"><?php endif; ?>
    <label for="coc">Clerk of the Course</label><input id="coc" name="coc" value="<?= h($coc) ?>" placeholder="Name"><button type="submit">Set</button></form>
</div>
<?php if ($finalRefused): ?><div class="note">Official results can only be published after Loop 2, once every crew still running has both loop times. This sheet is shown as provisional.</div><?php endif; ?>
<div class="wm"><img src="<?= h($RH_LOGO) ?>" alt=""></div>
<div class="page">
  <div class="lh">
    <div>
      <div class="ev">Federation of Motorsport Clubs of Uganda · Sprint Championship</div>
      <h1><?= h($title) ?></h1>
      <div class="meta"><?= h(implode(' · ', array_filter([$venue, $when]))) ?></div>
    </div>
    <img class="fmu" src="<?= h($logo) ?>" alt="FMU">
  </div>
  <div class="stripe"></div>
  <div class="cls">
    <div><h2><?= $FINAL ? 'Final' : 'Provisional' ?> Classification after <?= $after ?></h2><div class="pub">Published: <?= h($published) ?></div></div>
    <div class="badge<?= $FINAL ? ' off' : '' ?>"><?= $FINAL ? 'OFFICIAL RESULTS' : 'UNOFFICIAL RESULTS' ?></div>
  </div>
  <?php if (!$rows): ?>
    <div class="empty">No times have been captured for this event yet.</div>
  <?php else: ?>
  <?= sprint_table($rows, $best) ?>
  <?php endif; ?>
  <div class="sig"><div class="line"></div><b><?= $coc !== '' ? h($coc) : '&nbsp;' ?></b><span>Clerk of the Course</span></div>
</div>
</body></html>
<?php exit;
