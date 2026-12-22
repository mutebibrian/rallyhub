<?php
/**
 * Overall position to the crew's WhatsApp (SMS backup). Sprints in loops (SS1 Lane A + SS2 Lane B =
 * Loop 1, SS3 + SS4 = Loop 2): a position after each loop the crew completes, and everyone's
 * position once the whole field has done that loop (final after the last loop).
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
/** Sprint loops: [loop of each stage id, number of loops]. Only when every stage is a "Lane …" stage
 *  (SS1 Lane A + SS2 Lane B = Loop 1, SS3 Lane A + SS4 Lane B = Loop 2); otherwise one "loop" = all stages. */
function rh_pos_loops(array $sections): array {
    require_once __DIR__ . '/sprint_lib.php';
    $isSprint = $sections && !array_filter($sections, fn($s) => !preg_match('/\blane\s*[A-Z]\b/i', (string)($s['section_name'] ?? '') . ' ' . (string)($s['section_code'] ?? '')));
    if (!$isSprint) return [array_fill_keys(array_map(fn($s) => (int)$s['id'], $sections), 1), 1];
    [$plan, , $loops] = sprint_plan($sections);
    return [array_map(fn($p) => $p['loop'], $plan), $loops];
}

function rh_pos_standing(PDO $pdo, int $eventId, ?int $loop = null): array {
    [$sections, , $results] = rh_results_load($pdo, $eventId);
    $entry = rh_entry_list($pdo);
    $ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id = ?"); $ev->execute([$eventId]);
    [$loopOf, $loops] = rh_pos_loops($sections);
    $loop = $loop === null ? $loops : max(1, min($loop, $loops));
    $sections = array_values(array_filter($sections, fn($s) => ($loopOf[(int)$s['id']] ?? 1) <= $loop));
    $results = array_intersect_key($results, array_flip(array_map(fn($s) => (int)$s['id'], $sections)));
    $codes = array_map(fn($s) => trim((string)$s['section_code']), $sections);
    $label = $loops > 1 ? ($loop === 1 ? 'Loop 1' : 'Loop 1' . ($loop > 2 ? '–' : ' + ') . $loop) . ' (' . implode(' + ', $codes) . ')' : implode(' + ', $codes);
    $out = ['label' => $label, 'event' => (string)$ev->fetchColumn(), 'rows' => [], 'finished' => 0, 'entered' => count($entry), 'complete' => false,
            'loop' => $loop, 'loops' => $loops];
    if (!$sections) return $out;

    $best = []; $gone = [];
    if ($loops > 1 || preg_match('/\blane\s*[A-Z]\b/i', (string)($sections[0]['section_name'] ?? ''))) {
        // sprint: SSR Art. 12.6 maximum time (lane not completed or too slow = fastest + 5 min, crew carries on)
        [$plan] = sprint_plan($sections);
        [$runOf] = sprint_times($results, $plan);
        foreach ($results as $sid => $rows) foreach ($rows as $r)
            if (in_array((string)($r['status'] ?? ''), ['dns', 'dsq'], true)) $gone[trim((string)($r['car_number'] ?? ''))] = true;
        foreach ($runOf as $car => $bySec) {
            if ($entry && !isset($entry[$car])) continue;
            foreach ($bySec as $sid => $t) { if ($t === null) $gone[$car] = true; else $best[$car][$sid] = $t; }
        }
        $results = [];
    }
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
    $L = (int)($S['loop'] ?? 1); $last = $L >= (int)($S['loops'] ?? 1);
    $lt = ($S['loops'] ?? 1) > 1 ? " L$L" : '';
    $tag = '[' . ($final ? 'final' : 'pos') . " e$eventId$lt P{$row['pos']}/$n]";
    $q = $pdo->prepare("SELECT 1 FROM rhl_wa_log WHERE car_number = ? AND section_id IS NULL AND message LIKE ? AND status IN ('sent','delivered','read','sms sent','sms delivered') AND ABS(elapsed_seconds - ?) < 0.005 LIMIT 1");
    // running position: once per total; final position: once per total and position
    $q->execute([$car, $final ? $tag . '%' : "[pos e$eventId$lt %", $row['total']]);
    if ($q->fetch()) return 'already sent';

    $time = rh_wa_fmt($row['total']) . ($final
        ? ($last ? ", final provisional position {$row['pos']} of $n" : ", provisional position {$row['pos']} of $n after Loop $L")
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
    // which loop did this stage belong to (sprints: SS1+SS2 = Loop 1, SS3+SS4 = Loop 2)
    $rs = $pdo->prepare("SELECT rally_section_id FROM rhl_sections WHERE id = ?"); $rs->execute([$rhlSectionId]);
    $sid = (int)$rs->fetchColumn();
    [$sections] = rh_results_load($pdo, $eventId);
    [$loopOf] = rh_pos_loops($sections);
    $S = rh_pos_standing($pdo, $eventId, $loopOf[$sid] ?? null);
    if (!isset($S['rows'][$car])) return;            // this car has not finished the loop yet
    if ($S['complete']) { foreach (array_keys($S['rows']) as $c) rh_pos_send($pdo, $eventId, (string)$c, $S, true); return; }
    rh_pos_send($pdo, $eventId, $car, $S, false);
}
