<?php
require_once 'config/database.php';
// Find active event
$ev = $pdo->query("SELECT id FROM rally_events WHERE status='active' ORDER BY event_date DESC LIMIT 1")->fetch();
if($ev){
    header("Location: results_public.php?event_id={$ev['id']}");
} else {
    // Fall back to most recent event
    $ev = $pdo->query("SELECT id FROM rally_events ORDER BY event_date DESC LIMIT 1")->fetch();
    if($ev) header("Location: results_public.php?event_id={$ev['id']}");
    else header("Location: results_public.php");
}
exit;
