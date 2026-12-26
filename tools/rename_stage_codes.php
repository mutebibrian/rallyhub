<?php
// Renames the stage codes of an event, everywhere the system shows them (marshal app, results, sheets,
// dashboard, fan site, WhatsApp / SMS). Times, penalties and stage names are not touched.
//   php tools/rename_stage_codes.php --event=15 --map=SS1=SS1A,SS2=SS1B,SS3=SS2A,SS4=SS2B            preview
//   php tools/rename_stage_codes.php --event=15 --map=SS1=SS1A,SS2=SS1B,SS3=SS2A,SS4=SS2B --apply    rename
// To undo, run it again with the map the other way round (SS1A=SS1,...).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
chdir(dirname(__DIR__));
require 'rh_db.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$opt = getopt('', ['event:', 'map:', 'apply']);
$eid = (int)($opt['event'] ?? 0); $APPLY = isset($opt['apply']);
$map = [];
foreach (explode(',', (string)($opt['map'] ?? '')) as $pair) {
    [$a, $b] = array_map('trim', explode('=', $pair, 2) + [1 => '']);
    if ($a !== '' && $b !== '') $map[strtoupper($a)] = strtoupper($b);
}
if (!$eid || !$map) { fwrite(STDERR, "Usage: --event=ID --map=OLD=NEW,OLD=NEW [--apply]\n"); exit(1); }
$q = $pdo->prepare("SELECT id, section_code, section_name FROM rally_sections WHERE event_id = ? ORDER BY sort_order, id");
$q->execute([$eid]); $secs = $q->fetchAll();
if (!$secs) { fwrite(STDERR, "Event $eid has no stages\n"); exit(1); }
$have = array_map(fn($s) => strtoupper(trim($s['section_code'])), $secs);
foreach ($map as $old => $new) {
    if (!in_array($old, $have, true) && !in_array($new, $have, true)) { fwrite(STDERR, "No stage $old in event $eid. Stages: " . implode(', ', $have) . "\nNothing changed.\n"); exit(1); }
}
echo ($APPLY ? "=== RENAMING ===" : "=== PREVIEW: nothing is changed. Add --apply ===") . "\n";
$n = 0;
$pdo->beginTransaction();
foreach ($secs as $s) {
    $old = strtoupper(trim($s['section_code'])); $new = $map[$old] ?? null;
    printf("  %-6s %-22s -> %s\n", $s['section_code'], $s['section_name'], $new ?? '(unchanged)');
    if ($new === null || !$APPLY) continue;
    $pdo->prepare("UPDATE rally_sections SET section_code = ? WHERE id = ?")->execute([$new, $s['id']]);
    try { $pdo->prepare("UPDATE rhl_sections SET section_code = ? WHERE rally_section_id = ?")->execute([$new, $s['id']]); } catch (Throwable $e) {}
    $n++;
}
$pdo->commit();
echo $APPLY ? "\n$n stage code(s) renamed. Marshal apps and pages show them on their next refresh.\n" : "\nNothing changed. Run again with --apply.\n";
