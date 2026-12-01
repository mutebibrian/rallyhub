<?php
require_once 'config/database.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
try { echo json_encode($pdo->query("SELECT id,event_name,event_date,location,status FROM rally_events ORDER BY event_date DESC")->fetchAll(PDO::FETCH_ASSOC)); } catch(PDOException $e){ echo json_encode([]); }
