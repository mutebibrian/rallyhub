<?php
/**
 * Texts crews their FINAL result by SMS (Africa's Talking), from the same calculation as the
 * Final Classification sheet: overall position and total, class positions (CRC, Buggies, 2WD), the winner and the results link.
 *   php tools/sms_final_results.php --event=15 --cars=3            preview: the SMS car 3 would get, and to which number
 *   php tools/sms_final_results.php --event=15 --cars=3 --apply    send it
 *   php tools/sms_final_results.php --event=15 --all [--apply]     every classified crew with a phone number
 *   add --short: one SMS without the web link (use when a network such as Airtel refuses the long text)
 * A crew that was already sent the same text is skipped (add --again to send anyway). Each send is logged in rhl_wa_log.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'config/database.php';
require_once 'rh_db.php'; require_once 'results_lib.php'; require_once 'sprint_lib.php';
require_once 'rh_whatsapp.php'; require_once 'rh_sms.php';

// classRows() as in admin_results.php (that page cannot be included from the command line)
if (!function_exists('classRows')) {
/** Classification over a set of stages (one leg, or the whole rally), with each leg's total. */
function classRows(array $results, array $secs, array $devices, array $legs, string $cls = 'All'): array {   // $cls '*' = every car, CRC included
    // only stages already run (someone has a time on them): before the rally, or part-way
    // through, cars are not listed as having "no time" on stages nobody has driven yet
    $run = fn($s) => !empty($results[$s['id']]);
    $secs = array_values(array_filter($secs, $run));
    foreach ($legs as $ln => $ls) { $legs[$ln] = array_values(array_filter($ls, $run)); if (!$legs[$ln]) unset($legs[$ln]); }
    $last = end($secs); if (!$last) return [];
    $rows = overallRows($results, $secs, $devices, $cls, (int)$last['id'], false);
    // Cars with no result at all on these stages did not take part: leave them off
    $rows = array_values(array_filter($rows, fn($r) => $r['stages'] > 0 || !empty($r['out_status'])));
    $pos = 0; $lead = $prev = null;
    foreach ($rows as &$r) {
        $r['legs'] = [];
        foreach ($legs as $ln => $ls) {
            $sum = null;
            foreach ($ls as $s) if (isset($r['stage_times'][$s['id']])) $sum = ($sum ?? 0) + $r['stage_times'][$s['id']]['time'] + $r['stage_times'][$s['id']]['penalty'];
            $r['legs'][$ln] = $sum;
        }
        $r['ok'] = !$r['out'] && !$r['missing'];
        if (!$r['ok']) { $r['pos'] = ''; continue; }
        $r['pos'] = ++$pos;
        $r['dfl'] = $lead === null ? null : round($r['grand_total'] - $lead, 2);
        $r['dpv'] = $prev === null ? null : round($r['grand_total'] - $prev, 2);
        $lead ??= $r['grand_total']; $prev = $r['grand_total'];
    }
    return $rows;
}
}

$o = getopt('', ['event:', 'cars:', 'all', 'apply', 'again', 'short']);
$short = isset($o['short']);   // one SMS (160 characters) and no web link: some networks (Airtel) drop longer texts or texts with links
$eid = (int)($o['event'] ?? 0);
if (!$eid || (!isset($o['cars']) && !isset($o['all']))) { fwrite(STDERR, "Usage: php tools/sms_final_results.php --event=ID (--cars=3[,5,...] | --all) [--apply]\n"); exit(1); }
$apply = isset($o['apply']);
$norm = fn($n) => ltrim(trim((string)$n), '0') ?: trim((string)$n);
$want = isset($o['all']) ? null : array_map($norm, array_filter(preg_split('/[\s,;]+/', (string)$o['cars'])));

$ev = $pdo->prepare("SELECT * FROM rally_events WHERE id = ?"); $ev->execute([$eid]); $event = $ev->fetch();
if (!$event) { fwrite(STDERR, "No event $eid\n"); exit(1); }
// Same data as the admin results page: entered crews only
[$sections, $devices, $results] = rh_results_load($pdo, $eid);
$ENTRY = rh_entry_list($pdo);
if ($ENTRY) {
    foreach ($results as $sid => $rows) foreach ($rows as $k => $r) if (!isset($ENTRY[trim((string)($r['car_number'] ?? ''))])) unset($results[$sid][$k]);
    $devices = array_values(array_filter($devices, fn($d) => isset($ENTRY[trim((string)($d['car_number'] ?? ''))])));
}
$legs = []; foreach ($sections as $s) $legs[(int)($s['day_number'] ?: 1)][] = $s; ksort($legs);
$SP = sprint_build($pdo, $eid, $sections, $results, $devices, $legs);
$rows = $SP['rows'];
$ranked = array_values(array_filter($rows, fn($r) => $r['ok']));
if (!$ranked) { fwrite(STDERR, "No classified crews yet.\n"); exit(1); }

// Class positions, as on the sheet
$entryOf = function ($r) use ($ENTRY, $norm) { $n = trim((string)$r['car_number']); if (isset($ENTRY[$n])) return $ENTRY[$n];
    foreach ($ENTRY as $k => $d) if ($norm($k) === $norm($n)) return $d; return ['class' => $r['class'] ?? '']; };
$crcNos = [];
try { $q = $pdo->prepare("SELECT v FROM rh_sheet_settings WHERE event_id = ? AND k = 'crc'"); $q->execute([$eid]);
      $crcNos = array_map($norm, array_filter(preg_split('/[\s,;]+/', (string)$q->fetchColumn()))); } catch (Throwable $e) {}
$cls = ['CRC' => fn($r) => in_array($norm($r['car_number']), $crcNos, true) || (function_exists('rh_in_category') && rh_in_category($entryOf($r), 'CRC'))];
if (function_exists('rh_in_category')) { $cls['Buggies'] = fn($r) => rh_in_category($entryOf($r), 'X Cars'); $cls['2WD'] = fn($r) => rh_in_category($entryOf($r), '2WD'); }
$clsPos = [];
foreach ($cls as $name => $in) { $p = 0; foreach ($ranked as $r) if ($in($r)) $clsPos[$norm($r['car_number'])][] = $name . ' P' . (++$p); }

$fmt = function ($s) { $m = (int)floor($s / 60); return sprintf('%d:%06.3f', $m, $s - $m * 60); };
$ename = trim(preg_replace('/\s+/', ' ', (string)$event['event_name']));
$ename = rh_wa_nice($ename);
$win = $ranked[0]; $winName = rh_wa_nice(trim(explode('/', (string)($win['driver_name'] ?? ''))[0]));
$link = 'tracking.rally-hub.app/results_public.php?event_id=' . $eid;
$total = count($ranked);

echo "$ename: $total classified crews. Winner #{$win['car_number']} $winName " . $fmt($win['grand_total']) . "\n";
echo $apply ? "=== SENDING SMS ===\n" : "=== PREVIEW: nothing is sent. Add --apply ===\n";
if (!rh_sms_configured()) echo "!! SMS is not set up on this server (at_username / at_api_key in config/secrets.php).\n";
$sent = 0;
foreach ($rows as $r) {
    $car = $norm($r['car_number']);
    if ($want !== null && !in_array($car, $want, true)) continue;
    $c = $pdo->prepare("SELECT driver_name, whatsapp, wa_optout FROM cars WHERE (car_number = ? OR TRIM(LEADING '0' FROM car_number) = ?) AND status = 'active' ORDER BY id LIMIT 1");
    $c->execute([$car, $car]); $cr = $c->fetch() ?: [];
    $driver = rh_wa_nice(trim(explode('/', (string)($cr['driver_name'] ?? $r['driver_name'] ?? ''))[0]) ?: 'Crew');
    if ($r['ok']) {
        $txt = "Rally Hub: $ename FINAL RESULTS. #$car $driver: P{$r['pos']} of $total overall, " . $fmt($r['grand_total'])
             . (isset($clsPos[$car]) ? ', ' . implode(', ', $clsPos[$car]) : '') . '.'
             . ($r['pos'] == 1 ? ' Congratulations on the win!' : " Winner: $winName " . $fmt($win['grand_total']) . '.')
             . " Full results: $link";
    } else {
        $txt = "Rally Hub: $ename FINAL RESULTS. #$car $driver: not classified. Winner: $winName " . $fmt($win['grand_total']) . ". Full results: $link";
    }
    if ($short) {   // one SMS, no link
        $ev = trim(preg_replace('/\bChampions\b\s*/i', '', $ename));
        $res = $r['ok'] ? "P{$r['pos']}/$total, " . $fmt($r['grand_total']) . (isset($clsPos[$car]) ? ', ' . implode(', ', $clsPos[$car]) : '') : 'not classified';
        $tail = $r['ok'] && $r['pos'] == 1 ? ' Congratulations!' : " Winner $winName " . $fmt($win['grand_total']) . '.';
        $txt = "Rally Hub: $ev FINAL. #$car $driver $res.$tail";
        if (strlen($txt) > 160) $txt = "Rally Hub: $ev FINAL. #$car $driver $res.";
        if (strlen($txt) > 160) $txt = substr($txt, 0, 160);
    }
    $phone = rh_wa_normalize((string)($cr['whatsapp'] ?? ''));
    printf("#%-4s %-24s %s\n      %s\n      (%d characters, %d SMS)\n", $car, $driver, $phone !== '' ? '+' . $phone : 'NO PHONE NUMBER', $txt, strlen($txt), (int)ceil(strlen($txt) / 153));
    if ($phone === '') { echo "      skipped: no phone number on the entry list\n"; continue; }
    if (!empty($cr['wa_optout'])) { echo "      skipped: this crew asked not to get messages\n"; continue; }
    $dup = $pdo->prepare("SELECT COUNT(*) FROM rhl_wa_log WHERE car_number = ? AND phone = ? AND message = ? AND status = 'sms sent'");
    $dup->execute([$car, $phone, $txt]);
    if ($dup->fetchColumn() && !isset($o['again'])) { echo "      skipped: already sent this exact text (add --again to resend)\n"; continue; }
    if (!$apply) continue;
    $res = rh_sms_send($phone, $txt);
    $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error) VALUES (?,NULL,?,?,?,?,?,?)")
        ->execute([$car, $phone, $txt, $r['grand_total'], $res['ok'] ? 'sms sent' : 'sms failed', $res['id'] ?? null, $res['ok'] ? null : $res['error']]);
    echo $res['ok'] ? "      SENT" . (!empty($res['cost']) ? " (cost {$res['cost']})" : '') . "\n" : "      FAILED: {$res['error']}\n";
    if ($res['ok']) $sent++;
}
if ($want !== null) foreach ($want as $w) if (!array_filter($rows, fn($r) => $norm($r['car_number']) === $w)) echo "#$w: not in the results\n";
echo $apply ? "\n$sent SMS sent.\n" : "\nPreview only. Run again with --apply to send.\n";
