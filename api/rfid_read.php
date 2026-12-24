<?php
/**
 * Tag reads from an RFID reader box (tools/rfid_bridge.py).
 *   POST, header X-RFID-Key: <rfid_key from config/secrets.php>
 *   {"reader_id":"finish-1","reads":[{"epc":"E2801170...","ts":1766740000.123,"rssi":-52,"antenna":1}, …]}
 *   → {"ok":true,"new_passes":1}
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_secrets.php';
require_once __DIR__ . '/../rh_rfid.php';
function rf_out(array $a, int $c = 200): never { http_response_code($c); echo json_encode($a); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rf_out(['ok' => false, 'error' => 'POST only'], 405);
$key = (string)rh_secret('rfid_key');
if ($key === '' || !hash_equals($key, (string)($_SERVER['HTTP_X_RFID_KEY'] ?? ''))) rf_out(['ok' => false, 'error' => 'Wrong or missing key'], 403);
$in = json_decode((string)file_get_contents('php://input'), true);
$reader = preg_replace('/[^A-Za-z0-9_.-]/', '', (string)($in['reader_id'] ?? ''));
if ($reader === '' || !is_array($in['reads'] ?? null)) rf_out(['ok' => false, 'error' => 'reader_id and reads[] are required'], 400);
if (count($in['reads']) > 2000) rf_out(['ok' => false, 'error' => 'Too many reads in one request'], 413);
try {
    $pdo = rh_new_pdo(); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    rfid_schema($pdo);
    $n = rfid_ingest($pdo, substr($reader, 0, 40), $in['reads'], substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45));
    rf_out(['ok' => true, 'new_passes' => $n, 'server_time' => microtime(true)]);
} catch (Throwable $e) { error_log('[rfid_read] ' . $e->getMessage()); rf_out(['ok' => false, 'error' => 'Server error'], 500); }
