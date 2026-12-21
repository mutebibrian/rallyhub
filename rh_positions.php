<?php
/**
 * Overall position to the crew's WhatsApp (SMS backup), for sprints run as SS1 + SS2.
 *
 * - When a car has a time on every stage of the event, the crew gets its total and its
 *   provisional position among the cars that have finished so far.
 * - When the whole entry list is done (every car finished, or out: DNF / DSQ / DNS), every
 *   finisher gets its provisional final position.
 * Uses the approved stage_time template: {{2}} = "SS1 + SS2 total", {{4}} = "5:26.140, position 3 of 12 ...".
 * Each message is sent once per car, total and position (a corrected time or penalty sends a new one).
 *
 * Manual send / check: php tools/wa_send_positions.php --event=15 [--final] [--apply]
 */
require_once __DIR__ . '/rh_whatsapp.php';
require_once __DIR__ . '/results_lib.php';

/** Totals and positions. Returns ['label' => 'SS1 + SS2', 'event' => name, 'rows' => [car => ['total','pos','name','phone']],
 *  'finished' => n, 'entered' => n, 'complete' => bool] */
function rh_pos_standing(PDO $pdo, int $eventId): array {
    [$sections, , $results] = rh_results_load($pdo, $eventId);
    $entry = rh_entry_list($pdo);
    $ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id = ?"); $ev->execute([$eventId]);
    $codes = array_map(fn($s) => trim((string)$s['section_code']), $sections);
    $out = ['label' => implode(' + ', $codes), 'event' => (string)$ev->fetchColumn(), 'rows' => [], 'finished' => 0, 'entered' => count($entry), 'complete' => false];
    if (!$sections) return $out;

    $best = []; $gone = [];
    foreach ($results as $sid => $rows) foreach ($rows as $r) {
        $car = trim((string)($r['car_number'] ?? ''));
        if ($car === '' || ($entry && !isset($entry[$car]))) continue;
        $st = (string)($r['status'] ?? '');
        if (in_array($st, ['dnf', 'dsq', 'dns'], true)) { $gone[$car] = true; continue; }
        if ($st !== 'classified' || $r['time_seconds'] === null) continue;
        $t = (float)$r['time_seconds'] + (float)($r['penalty_seconds'] ?? 0);
        if (!isset($best[$car][(int)$sid]) || $t < $best[$car][(int)$sid]) $best[$car][(int)$sid] = $t;
    }
    $tot = [];
    foreach ($best as $car => $bySec) if (count($bySec) === count($sections) && empty($gone[$car])) $tot[$car] = round(array_sum($bySec), 3);
    asort($tot);
    $pos = 0; $prev = null; $shown = 0;
    foreach ($tot as $car => $t) {
        $shown++; if ($prev === null || abs($t - $prev) > 0.0005) $pos = $shown; $prev = $t;   // equal totals share a position
        $out['rows'][(string)$car] = ['total' => $t, 'pos' => $pos];
    }
    $out['finished'] = count($tot);
    if ($entry) {
        $left = array_filter(array_keys($entry), fn($c) => !isset($tot[(string)$c]) && empty($gone[(string)$c]));
        $out['complete'] = $out['finished'] > 0 && !$left;
    }
    return $out;
}

/** Sends one car its position. $final: the whole field is done. Returns a short status text. */
function rh_pos_send(PDO $pdo, int $eventId, string $car, array $S, bool $final, bool $dry = false): string {
    $row = $S['rows'][$car] ?? null;
    if (!$row) return 'no total yet';
    rh_wa_schema($pdo);
    $c = $pdo->prepare("SELECT driver_name, whatsapp, wa_optout FROM cars WHERE car_number = ? AND status = 'active' ORDER BY id LIMIT 1");
    $c->execute([$car]); $cr = $c->fetch(PDO::FETCH_ASSOC);
    $phone = rh_wa_normalize((string)($cr['whatsapp'] ?? ''));
    if ($phone === '') return 'no phone number';
    if (!empty($cr['wa_optout'])) return 'crew replied STOP';

    $n = $S['finished'];
    $tag = '[' . ($final ? 'final' : 'pos') . " e$eventId P{$row['pos']}/$n]";
    $q = $pdo->prepare("SELECT 1 FROM rhl_wa_log WHERE car_number = ? AND section_id IS NULL AND message LIKE ? AND status IN ('sent','delivered','read','sms sent','sms delivered') AND ABS(elapsed_seconds - ?) < 0.005 LIMIT 1");
    // running position: once per total; final position: once per total and position
    $q->execute([$car, $final ? $tag . '%' : "[pos e$eventId %", $row['total']]);
    if ($q->fetch()) return 'already sent';

    $time = rh_wa_fmt($row['total']) . ($final
        ? ", final provisional position {$row['pos']} of $n"
        : ", provisional position {$row['pos']} of $n " . ($n === 1 ? 'car' : 'cars') . ' finished so far');
    $params = [rh_wa_nice((string)($cr['driver_name'] ?? '')) ?: 'Car ' . $car, $S['label'] . ' total', rh_wa_nice($S['event']) ?: 'the rally', $time];
    if ($dry) return 'would send: ' . implode(' | ', $params);

    $msg = $tag . ' ' . implode(' | ', $params);
    if (rh_wa_configured()) {
        $r = rh_wa_send_template($phone, $params);
        $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error, sent_at) VALUES (?,NULL,?,?,?,?,?,?,NOW(3))")
            ->execute([$car, $phone, $msg, $row['total'], $r['ok'] ? 'sent' : 'failed', $r['id'] ?? null, $r['error'] ?? null]);
        if ($r['ok'] && (string)rh_secret('sms_mode') !== 'always') return 'sent';
    }
    if (rh_sms_configured()) {
        $r = rh_sms_send($phone, "Rally Hub: {$params[0]}, {$params[1]} at {$params[2]}: $time (provisional).");
        $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error) VALUES (?,NULL,?,?,?,?,?,?)")
            ->execute([$car, $phone, $msg, $row['total'], $r['ok'] ? 'sms sent' : 'sms failed', $r['id'] ?? null, $r['ok'] ? null : $r['error']]);
        return $r['ok'] ? 'sms sent' : 'sms failed: ' . $r['error'];
    }
    return isset($r) ? 'failed: ' . $r['error'] : 'nothing set up';
}

/** Called after a marshal-app stage time (rhl_sections id). Sends this car's position, and everyone's
 *  final position once the whole field is done. */
function rh_pos_after_stage(PDO $pdo, int $rhlSectionId, string $car): void {
    if ((string)rh_secret('wa_positions') === 'off') return;
    $q = $pdo->prepare("SELECT rs.event_id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE s.id = ?");
    $q->execute([$rhlSectionId]);
    $eventId = (int)$q->fetchColumn();
    if (!$eventId) return;
    $S = rh_pos_standing($pdo, $eventId);
    if ($S['complete']) { foreach (array_keys($S['rows']) as $c) rh_pos_send($pdo, $eventId, (string)$c, $S, true); return; }
    rh_pos_send($pdo, $eventId, $car, $S, false);
}
