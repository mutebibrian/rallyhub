<?php
/**
 * Shows each car's total and position, and sends it to the crews' WhatsApp.
 * Sprints in loops: --loop=1 = after Loop 1 (SS1 + SS2), --loop=2 = after Loop 2 (all four); default the last loop.
 *   php tools/wa_send_positions.php --event=15              preview: totals, positions, the message each crew gets
 *   php tools/wa_send_positions.php --event=15 --apply      send the running position to every finisher not yet told
 *   php tools/wa_send_positions.php --event=15 --final --apply   send everyone their final provisional position now
 * Positions are also sent automatically as the marshals record times (rh_positions.php).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'config/database.php';
require_once 'rh_positions.php';

$o = getopt('', ['event:', 'apply', 'final', 'loop:']);
$eid = (int)($o['event'] ?? 0);
if (!$eid) { fwrite(STDERR, "Usage: php tools/wa_send_positions.php --event=ID [--final] [--apply]\n"); exit(1); }
$apply = isset($o['apply']); $final = isset($o['final']);

$S = rh_pos_standing($pdo, $eid, isset($o['loop']) ? (int)$o['loop'] : null);
echo "{$S['event']} — {$S['label']}: {$S['finished']} of {$S['entered']} entered cars have a total" . ($S['complete'] ? " (field complete)" : '') . "\n";
echo $apply ? "=== SENDING ===\n" : "=== PREVIEW: nothing is sent. Add --apply ===\n";
foreach ($S['rows'] as $car => $r) {
    printf("P%-3d #%-4s %s  %s\n", $r['pos'], $car, rh_wa_fmt($r['total']), rh_pos_send($pdo, $eid, (string)$car, $S, $final, !$apply));
}
