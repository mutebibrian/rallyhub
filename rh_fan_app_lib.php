<?php
/**
 * Data for the Rally Hub fan app (Android / iPhone), used by api/fan_app.php.
 * The app draws its own screens from this data; it does not show the fan website.
 * Only public information: crews, cars, classes, stage times, penalties. No tracking, alerts or phone numbers.
 */
require_once __DIR__ . '/results_lib.php';

/**
 * Extra details for events, shown on the event's page in the app (poster, venue, organiser, sponsors ...).
 * Events not listed here still show, with the name, date and place from the Events list.
 * 'hide' => true keeps an event (e.g. a test) out of the app.
 */
function fa_event_extras(): array {
    $img = 'https://tracking.rally-hub.app/fan_app/';
    return [
        15 => [
            'poster' => $img . 'boxing-day-2026.webp',
            'tagline' => 'The Boxing Day racing tradition',
            'start' => '2026-12-26T11:00:00+03:00',
            'date_text' => 'Saturday 26th December 2026',
            'venue' => 'Festino City, Mukono',
            'round' => 'Round 4',
            'organiser' => 'Federation of Motorsport Clubs of Uganda',
            'about' => 'The traditional season-ending event on the motorsport calendar. As the final sprint of the year it brings drivers and co-drivers together for one last competitive outing, and fans together to celebrate another season of racing.',
            'notice' => 'Loop 2 (SS2A and SS2B) was red-flagged and cancelled. The final classification is after Loop 1.',
            'map_query' => 'Festino City, Mukono, Uganda',
            'sponsors' => [
                ['ncs', 'National Council of Sports'], ['kcb', 'KCB Bank'], ['sting', 'Sting'], ['cbs', 'CBS Radio'],
                ['momo', 'MoMo from MTN'], ['luba', 'Luba Properties Ltd'], ['plascon', 'Plascon'],
                ['bondstar', 'Bond Star'], ['smk', 'SMK Tyres'], ['roma', 'Roma Motors (U) Ltd'],
            ],
        ],
        // 99 => ['hide' => true],   // e.g. a test event
    ];
}

/** Sponsor logo address for a sponsor key. */
function fa_sponsor_logo(string $key): string { return 'https://tracking.rally-hub.app/fan_app/sponsors/' . rawurlencode($key) . '.webp'; }

/** live | upcoming | today | finished, from the event's date and status (Kampala time). */
function fa_event_state(array $ev, ?DateTime $now = null): string {
    $now = $now ?: new DateTime('now', new DateTimeZone('Africa/Kampala'));
    $day = substr((string)($ev['event_date'] ?? ''), 0, 10);
    $today = $now->format('Y-m-d');
    if (($ev['status'] ?? '') === 'completed') return 'finished';
    if ($day === '' ) return 'upcoming';
    if ($day > $today) return 'upcoming';
    if ($day === $today) return 'today';
    // Multi-day rallies: up to 3 days after the first day an active event still counts as running
    $diff = (int)(new DateTime($day, new DateTimeZone('Africa/Kampala')))->diff(new DateTime($today, new DateTimeZone('Africa/Kampala')))->days;
    return (($ev['status'] ?? '') === 'active' && $diff <= 2) ? 'live' : 'finished';
}

/** One event as the app shows it in lists. */
function fa_event_card(array $ev, array $extras): array {
    $x = $extras[(int)$ev['id']] ?? [];
    return [
        'id' => (int)$ev['id'],
        'name' => trim((string)$ev['event_name']),
        'date' => substr((string)$ev['event_date'], 0, 10),
        'date_text' => $x['date_text'] ?? ($ev['event_date'] ? date('D j M Y', strtotime((string)$ev['event_date'])) : ''),
        'venue' => $x['venue'] ?? trim((string)($ev['location'] ?? '')),
        'state' => fa_event_state($ev),
        'poster' => $x['poster'] ?? null,
        'round' => $x['round'] ?? null,
    ];
}

/** Class label and second line, the same way the public results page shows them. */
function fa_class_labels(array $r): array {
    $cls = trim((string)($r['class'] ?? '')); $div = trim((string)($r['division'] ?? ''));
    $crc = stripos($cls, 'CRC') === 0 || rh_is_xcar($cls);
    $c1 = rh_is_xcar($cls) ? 'X Cars' : ($div !== '' && $div !== '—' ? $div : (stripos($cls, 'CRC') === 0 ? 'CRC' : 'NRC'));
    $c2 = $crc ? '' : trim(preg_replace('/^NRC\s*/i', '', $cls));
    return [$c1, $c2];
}

/** Crew fields shared by every results row. */
function fa_crew(array $r): array {
    [$c1, $c2] = fa_class_labels($r);
    return [
        'car' => (string)($r['car_number'] ?? ''),
        'driver' => trim((string)($r['driver_name'] ?? '')),
        'co_driver' => trim((string)($r['co_driver'] ?? '')),
        'nat' => strtoupper(trim((string)($r['nationality'] ?? ''))),
        'vehicle' => trim((string)(($r['car_model'] ?? '') ?: ($r['vehicle_name'] ?? ''))),
        'team' => trim((string)($r['team_name'] ?? '')),
        'cls' => $c1,
        'cls2' => $c2,
    ];
}

/**
 * Results for one event and category: the overall classification and each stage's times.
 * $sections, $devices, $results come from rh_results_load(); $cat is one of rh_result_categories().
 */
function fa_results_payload(array $sections, array $devices, array $results, string $cat = 'All'): array {
    if ($cat !== 'All') {
        $devices = array_values(array_filter($devices, fn($d) => rh_in_category($d, $cat)));
        foreach ($results as $sid => $rows) $results[$sid] = array_filter($rows, fn($r) => rh_in_category($r, $cat));
    }
    $secOut = []; $km = [];
    foreach ($sections as $s) {
        $sid = (int)$s['id']; $km[$sid] = (float)($s['distance_km'] ?? 0);
        $done = 0; foreach ($results[$sid] ?? [] as $r) if (($r['status'] ?? '') === 'classified') $done++;
        $secOut[] = ['id' => $sid, 'code' => (string)$s['section_code'], 'name' => trim((string)($s['section_name'] ?? '')),
                     'km' => $km[$sid], 'day' => (int)($s['day_number'] ?? 1), 'finished' => $done];
    }
    // Overall: every stage run so far (up to the last stage with a classified time)
    $lastRun = 0; foreach ($sections as $s) foreach ($results[$s['id']] ?? [] as $r) if (($r['status'] ?? '') === 'classified') { $lastRun = (int)$s['id']; break; }
    $overall = [];
    if ($lastRun) {
        $rows = overallRows($results, $sections, $devices, '*', $lastRun, false);
        $pos = 0; $lead = null; $prev = null;
        foreach ($rows as $r) {
            $ok = empty($r['out']) && empty($r['missing']);
            $t = $ok ? (float)$r['grand_total'] : null;
            if ($ok) { $pos++; if ($lead === null) $lead = $t; }
            $st = [];
            foreach ($r['stage_times'] ?? [] as $sid => $x) $st[(string)$sid] = [round((float)$x['time'], 2), round((float)$x['penalty'], 2)];
            $overall[] = fa_crew($r) + [
                'pos' => $ok ? $pos : null,
                'time' => round((float)$r['total'], 2),
                'penalty' => round((float)$r['penalty'], 2),
                'total' => round((float)$r['grand_total'], 2),
                'gap' => ($ok && $lead !== null) ? round($t - $lead, 2) : null,
                'gap_prev' => ($ok && $prev !== null) ? round($t - $prev, 2) : null,
                'stages' => (int)$r['stages'],
                'missing' => array_values($r['missing'] ?? []),
                'out' => !empty($r['out']),
                'out_status' => strtoupper((string)($r['out_status'] ?? '')),
                'out_at' => (string)($r['out_at'] ?? ''),
                'penalties' => array_values(array_map(fn($p) => trim(($p['section_code'] ?? '') . ' ' . ($p['label'] ?? '')) . (!empty($p['seconds']) ? ' +' . round((float)$p['seconds']) . 's' : ''), $r['penalty_items'] ?? [])),
                'st' => (object)$st,
            ];
            if ($ok) $prev = $t;
        }
    }
    // Each stage: classified cars by time (with penalty), then the rest
    $stages = [];
    foreach ($sections as $s) {
        $sid = (int)$s['id']; $rows = array_values($results[$sid] ?? []);
        // one row per car (two trackers on one car: keep the classified / fastest one)
        $by = [];
        foreach ($rows as $r) {
            $n = (string)($r['car_number'] ?? ''); if ($n === '') continue;
            $p = $by[$n] ?? null;
            $tot = fn($x) => (float)($x['time_seconds'] ?? 0) + (float)($x['penalty_seconds'] ?? 0);
            if (!$p || (($p['status'] ?? '') !== 'classified' && ($r['status'] ?? '') === 'classified')
                || (($r['status'] ?? '') === 'classified' && ($p['status'] ?? '') === 'classified' && $tot($r) < $tot($p))) $by[$n] = $r;
        }
        $rows = array_values($by);
        usort($rows, function ($a, $b) {
            $ca = ($a['status'] ?? '') === 'classified' && $a['time_seconds'] !== null; $cb = ($b['status'] ?? '') === 'classified' && $b['time_seconds'] !== null;
            if ($ca !== $cb) return $ca ? -1 : 1;
            if (!$ca) return strnatcmp((string)$a['car_number'], (string)$b['car_number']);
            return ((float)$a['time_seconds'] + (float)$a['penalty_seconds']) <=> ((float)$b['time_seconds'] + (float)$b['penalty_seconds']);
        });
        $out = []; $pos = 0; $lead = null; $prev = null;
        foreach ($rows as $r) {
            $ok = ($r['status'] ?? '') === 'classified' && $r['time_seconds'] !== null;
            $time = $ok ? (float)$r['time_seconds'] : null; $pen = (float)($r['penalty_seconds'] ?? 0);
            $t = $ok ? $time + $pen : null;
            if ($ok) { $pos++; if ($lead === null) $lead = $t; }
            $out[] = fa_crew($r) + [
                'pos' => $ok ? $pos : null,
                'time' => $ok ? round($time, 2) : null,
                'penalty' => round($pen, 2),
                'total' => $ok ? round($t, 2) : null,
                'gap' => ($ok && $lead !== null) ? round($t - $lead, 2) : null,
                'gap_prev' => ($ok && $prev !== null) ? round($t - $prev, 2) : null,
                'speed' => ($ok && $km[$sid] > 0 && $time > 0) ? round($km[$sid] / ($time / 3600), 1) : null,
                'status' => $ok ? 'classified' : strtoupper((string)($r['status'] ?? '')),
            ];
            if ($ok) $prev = $t;
        }
        $stages[(string)$sid] = $out;
    }
    return ['categories' => rh_result_categories(), 'category' => $cat, 'sections' => $secOut,
            'last_stage' => $lastRun ?: null, 'overall' => $overall, 'stages' => (object)$stages];
}
