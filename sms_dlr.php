<?php
/**
 * Africa's Talking SMS delivery reports (Dashboard > SMS > SMS Callback URLs > Delivery Reports):
 *   https://tracking.rally-hub.app/sms_dlr.php
 * Africa's Talking POSTs: id (ATXid_...), status (Success / Failed / Rejected / Sent / Buffered ...),
 * phoneNumber, networkCode, failureReason. The matching row in rhl_wa_log (wa_message_id = id)
 * becomes "sms delivered" or "sms failed" with the network's reason. Only rows we sent are touched.
 */
require_once 'config/database.php';
header('Content-Type: text/plain');
$id = (string)($_POST['id'] ?? '');
$st = (string)($_POST['status'] ?? '');
if (!preg_match('/^ATXid_[A-Za-z0-9]{6,64}$/', $id) || $st === '') { http_response_code(200); echo 'ignored'; exit; }
$net = ['64101' => 'Airtel', '64110' => 'MTN', '64111' => 'Uganda Telecom', '64114' => 'Africell', '64122' => 'Airtel'][(string)($_POST['networkCode'] ?? '')] ?? (string)($_POST['networkCode'] ?? '');
$why = trim((string)($_POST['failureReason'] ?? ''));
$new = $st === 'Success' ? 'sms delivered' : (in_array($st, ['Failed', 'Rejected'], true) ? 'sms failed' : null);
if ($new) {
    $note = $new === 'sms delivered' ? 'delivered' . ($net ? " ($net)" : '') : $st . ($why ? ": $why" : '') . ($net ? " ($net)" : '');
    $pdo->prepare("UPDATE rhl_wa_log SET status = ?, error = ?, delivered_at = IF(? = 'sms delivered', NOW(), delivered_at) WHERE wa_message_id = ? AND status IN ('sms sent','sms delivered','sms failed')")
        ->execute([$new, mb_substr($note, 0, 200), $new, $id]);
}
echo 'ok';
