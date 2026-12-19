<?php
// Public: has any stage time been captured for this event yet?  GET ?event_id=15  ->  {"times": n}
// The fan site uses it to show the live results as soon as the first time comes in.
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache');
require_once __DIR__ . '/../rh_db.php';
$eid = (int)($_GET['event_id'] ?? 0);
$n = 0;
if ($eid > 0) {
    try {
        $pdo = rh_new_pdo();
        $q = [
            // tracker / start-finish times
            "SELECT COUNT(*) FROM section_times WHERE event_id=? AND (end_time IS NOT NULL OR total_seconds>0)",
            // manual entries
            "SELECT COUNT(*) FROM results_manual WHERE event_id=?",
            // marshal app flying-finish times
            "SELECT COUNT(*) FROM rhl_ff_times f JOIN rhl_sections rhs ON rhs.id=f.section_id JOIN rally_sections rs ON rs.id=rhs.rally_section_id AND rs.event_id=?",
        ];
        foreach ($q as $sql) { try { $s = $pdo->prepare($sql); $s->execute([$eid]); $n += (int)$s->fetchColumn(); } catch (Throwable $e) {} }
    } catch (Throwable $e) { error_log('[fan_results_status] ' . $e->getMessage()); }
}
echo json_encode(['times' => $n]);
