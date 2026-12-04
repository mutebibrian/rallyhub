<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

require_once __DIR__ . '/rh_guard.php';
rh_require_staff();
require_once __DIR__ . '/rh_db.php';
$pdo = rh_new_pdo(
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$action = $_GET['action'] ?? 'sections';
$event_id = intval($_GET['event_id'] ?? 0);
$section_id = intval($_GET['section_id'] ?? 0);

// Return list of sections that have results for this event
if ($action === 'sections') {
    // rhl_sections has no event_id, but section IDs for the event
    // come from rhl_ff_times. Get sections that have results,
    // filtered by rally_section_id if event_id known.
    $sql = "
        SELECT DISTINCT s.id, s.section_code, s.section_name, s.distance_km,
               COUNT(f.id) as result_count
        FROM rhl_sections s
        JOIN rhl_ff_times f ON f.section_id = s.id
        WHERE s.id IN (
            SELECT DISTINCT section_id FROM rhl_ff_times
        )
    ";
    if ($event_id) {
        // Filter via rally_section_id linkage
        $sql .= " AND s.rally_section_id IN (
            SELECT id FROM rally_sections WHERE event_id = $event_id
        )";
    }
    $sql .= " GROUP BY s.id ORDER BY s.id";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['sections' => $rows]);
    exit;
}

// Overall standings after a stage + that stage's times, from the same
// calculation as the public results page (results_lib.php).
//   ?action=overall&event_id=14               latest stage with times
//   ?action=overall&event_id=14&section_id=141 after that stage (rally_sections id)
if ($action === 'overall' && $event_id) {
    require_once __DIR__ . '/results_lib.php';
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    [$sections, $devices, $results] = rh_results_load($pdo, $event_id);
    $done = [];   // stages with at least one classified time, in running order
    foreach ($sections as $s) {
        $n = 0;
        foreach ($results[$s['id']] ?? [] as $r) if (($r['status'] ?? '') === 'classified') $n++;
        if ($n) $done[] = ['id' => (int)$s['id'], 'section_code' => $s['section_code'], 'section_name' => $s['section_name'], 'cars' => $n];
    }
    $sel = 0;
    foreach ($done as $d) if ($d['id'] === $section_id) $sel = $section_id;
    if (!$sel && $done) $sel = end($done)['id'];
    $out = ['success' => true, 'stages' => $done, 'section_id' => $sel, 'overall' => [], 'stage' => []];
    if ($sel) {
        $fmt = function ($t) { if ($t === null) return ''; $t = (float)$t; $h = intdiv((int)$t, 3600); $m = intdiv((int)$t % 3600, 60);
                               $x = $t - $h * 3600 - $m * 60; return ($h ? $h . ':' . str_pad((string)$m, 2, '0', STR_PAD_LEFT) : $m) . ':' . str_pad(number_format($x, 1), 4, '0', STR_PAD_LEFT); };
        $lead = null; $pos = 0;
        foreach (overallRows($results, $sections, $devices, 'All', $sel) as $r) {
            if (!empty($r['out'])) continue;
            $inc = !empty($r['missing']);
            if (!$inc) { $pos++; if ($lead === null) $lead = $r['grand_total']; }
            $out['overall'][] = ['pos' => $inc ? null : $pos, 'car_number' => $r['car_number'], 'driver_name' => $r['driver_name'] ?? ('Car ' . $r['car_number']),
                'co_driver' => $r['co_driver'] ?? '', 'class' => $r['class'] ?? '', 'total' => round($r['grand_total'], 2), 'total_str' => $fmt($r['grand_total']),
                'penalty' => (int)$r['penalty'], 'gap_str' => (!$inc && $pos > 1) ? '+' . $fmt($r['grand_total'] - $lead) : '',
                'stages' => $r['stages'], 'missing' => $r['missing']];
        }
        $lead = null; $pos = 0;
        $rows = array_values($results[$sel] ?? []);
        usort($rows, fn($a, $b) => ($a['status'] !== 'classified') <=> ($b['status'] !== 'classified')
                                  ?: ($a['time_seconds'] + $a['penalty_seconds']) <=> ($b['time_seconds'] + $b['penalty_seconds']));
        foreach ($rows as $r) {
            $ok = $r['status'] === 'classified' && $r['time_seconds'] !== null;
            $t = $ok ? $r['time_seconds'] + $r['penalty_seconds'] : null;
            if ($ok) { $pos++; if ($lead === null) $lead = $t; }
            $out['stage'][] = ['pos' => $ok ? $pos : null, 'car_number' => $r['car_number'], 'driver_name' => $r['driver_name'] ?? '', 'class' => $r['class'] ?? '',
                'time_str' => $ok ? $fmt($t) : strtoupper((string)$r['status']), 'gap_str' => ($ok && $pos > 1) ? '+' . $fmt($t - $lead) : '', 'penalty' => (int)$r['penalty_seconds']];
        }
    }
    echo json_encode($out);
    exit;
}

// Return leaderboard for a section
if ($action === 'leaderboard' && $section_id) {
    $sql = "
        SELECT
            f.car_number,
            COALESCE(c.driver_name, CONCAT('Car #', f.car_number)) as driver_name,
            COALESCE(c.co_driver_name, '') as co_driver_name,
            COALESCE(c.class_category, '') as class_cat,
            f.elapsed_seconds,
            f.is_dnf,
            f.is_jump_start,
            f.status,
            s.section_code,
            s.section_name,
            s.distance_km
        FROM rhl_ff_times f
        LEFT JOIN cars c ON c.car_number = f.car_number
        LEFT JOIN rhl_sections s ON s.id = f.section_id
        WHERE f.section_id = ?
        ORDER BY f.is_dnf ASC, f.elapsed_seconds ASC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$section_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Add position and gap
    $leader = null;
    foreach ($rows as $i => &$r) {
        $r['pos'] = $i + 1;
        $secs = (float)$r['elapsed_seconds'];
        if ($r['is_dnf']) {
            $r['time_str'] = 'DNF';
            $r['gap_str'] = '';
        } else {
            $m = floor($secs / 60);
            $s = $secs - $m * 60;
            $r['time_str'] = sprintf('%d:%05.2f', $m, $s);
            if ($leader === null) {
                $leader = $secs;
                $r['gap_str'] = '';
            } else {
                $gap = $secs - $leader;
                $r['gap_str'] = '+' . number_format($gap, 1) . 's';
            }
        }
    }
    echo json_encode(['results' => $rows]);
    exit;
}

echo json_encode(['error' => 'Invalid request']);
