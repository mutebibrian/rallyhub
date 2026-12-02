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
