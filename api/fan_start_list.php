<?php
// Public start list for the fan site: GET ?event_id=15  (empty until published)
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache');
require_once __DIR__ . '/../rh_fan_start_list.php';
try {
    $pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $eid = (int)($_GET['event_id'] ?? 0);
    if ($eid <= 0) { echo json_encode(['published' => false, 'entries' => []]); exit; }
    $set = rh_fsl_settings($pdo, $eid);
    $entries = $set['published'] ? rh_fsl_entries($pdo, $set) : [];
    $first = ($entries && !empty($entries[0]['time'])) ? $entries[0]['time'] : $set['first_start'];
    echo json_encode($set['published']
        ? ['published' => true, 'first_start' => $first, 'gap_minutes' => $set['gap_minutes'], 'per_start' => $set['per_start'], 'entries' => $entries]
        : ['published' => false, 'entries' => []], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[fan_start_list] ' . $e->getMessage());
    echo json_encode(['published' => false, 'entries' => []]);
}
