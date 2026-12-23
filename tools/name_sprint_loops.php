<?php
// Puts the loop in every sprint stage name so marshals, crews and fans are guided:
//   SS1 Lane A (Loop 1) · SS2 Lane B (Loop 1) · SS3 Lane A (Loop 2) · SS4 Lane B (Loop 2)
// The name shows on the marshal app, live and public results, fan pages, WhatsApp and SMS.
//   php tools/name_sprint_loops.php --event=15            preview, nothing changed
//   php tools/name_sprint_loops.php --event=15 --apply    rename
// Safe to run again (names already right are left alone).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
chdir(dirname(__DIR__));
require 'rh_db.php';
require 'sprint_lib.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$opt = getopt('', ['event:', 'apply']);
$eid = (int)($opt['event'] ?? 0);
$APPLY = isset($opt['apply']);
if (!$eid) { fwrite(STDERR, "Give the event: --event=ID\n"); exit(1); }

$q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ? AND COALESCE(status,'') <> 'cancelled' ORDER BY day_number, sort_order, CAST(SUBSTRING(section_code,3) AS UNSIGNED), section_code");
$q->execute([$eid]);
$secs = $q->fetchAll();
if (!$secs) { fwrite(STDERR, "Event $eid has no stages\n"); exit(1); }
foreach ($secs as $s) if (!preg_match('/\blane\s*[A-Z]\b/i', (string)$s['section_name'])) { fwrite(STDERR, "{$s['section_code']} \"{$s['section_name']}\" is not a Lane stage; nothing changed.\n"); exit(1); }

[$plan] = sprint_plan($secs);
echo ($APPLY ? "=== RENAMING ===" : "=== PREVIEW: nothing is changed. Add --apply ===") . "\n";
$n = 0;
foreach ($secs as $s) {
    $new = sprint_loop_name((string)$s['section_name'], $plan[(int)$s['id']]['loop']);
    $same = $new === $s['section_name'];
    printf("  %-5s %-22s -> %s%s\n", $s['section_code'], $s['section_name'], $new, $same ? '  (already)' : '');
    if ($same || !$APPLY) continue;
    $pdo->prepare("UPDATE rally_sections SET section_name = ? WHERE id = ?")->execute([$new, $s['id']]);
    try { $pdo->prepare("UPDATE rhl_sections SET section_name = ? WHERE rally_section_id = ?")->execute([$new, $s['id']]); } catch (Throwable $e) {}
    $n++;
}
echo $APPLY ? "\n$n stage(s) renamed. Marshal apps show the new names on their next refresh.\n" : "\nNothing changed. Run again with --apply.\n";
