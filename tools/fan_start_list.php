<?php
/**
 * Start list on the fan site (fan.rally-hub.app).
 *
 *   php tools/fan_start_list.php 15                     show the start list as fans would see it
 *   php tools/fan_start_list.php 15 --publish           show it on the fan site
 *   php tools/fan_start_list.php 15 --hide              take it off the fan site
 *   options: --first=11:00   first start
 *            --gap=2         minutes between starts (0 = only the first start time is shown)
 *            --per-start=2   cars per start (sprint: 2, one per lane)
 *
 * Crews come from the Cars list in start order (seeding number, then car number):
 * update the Cars list with this event's entries before publishing.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_fan_start_list.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$eid = (int)($argv[1] ?? 0);
if ($eid <= 0) exit("Usage: php tools/fan_start_list.php <event_id> [--publish|--hide] [--first=11:00] [--gap=2] [--per-start=2]\n");
$opt = [];
foreach (array_slice($argv, 1) as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
rh_fsl_schema($pdo);
$pdo->prepare("INSERT IGNORE INTO rhl_fan_start_list (event_id) VALUES (?)")->execute([$eid]);
$upd = [];
if (isset($opt['publish'])) $upd['published'] = 1;
if (isset($opt['hide'])) $upd['published'] = 0;
if (isset($opt['first'])) { if (!preg_match('/^\d{1,2}:\d{2}$/', $opt['first'])) exit("--first must look like 11:00\n"); $upd['first_start'] = $opt['first'] . ':00'; }
if (isset($opt['gap'])) $upd['gap_minutes'] = max(0, (float)$opt['gap']);
if (isset($opt['per-start'])) $upd['per_start'] = max(1, min(4, (int)$opt['per-start']));
foreach ($upd as $k => $v) $pdo->prepare("UPDATE rhl_fan_start_list SET $k=? WHERE event_id=?")->execute([$v, $eid]);

$ev = $pdo->prepare("SELECT event_name FROM rally_events WHERE id=?"); $ev->execute([$eid]);
$set = rh_fsl_settings($pdo, $eid);
$rows = rh_fsl_entries($pdo, $set);
if (rh_fsl_official($pdo, $eid)) echo "Using the official start order loaded with tools/fan_start_order.php (its own start times; --first/--gap/--per-start are not used).\n";
echo "Event $eid " . ($ev->fetchColumn() ?: '?') . "\n";
echo "Fan site: " . ($set['published'] ? "PUBLISHED" : "hidden (shows 'start list coming soon')") . " · first start {$set['first_start']} · {$set['per_start']} car(s) per start · gap " . ($set['gap_minutes'] ?: 'not set') . "\n\n";
$last = 0;
foreach ($rows as $r) {
    if ($r['group'] !== $last) { echo sprintf("Start %d%s\n", $r['group'], $r['time'] ? "  {$r['time']}" : ''); $last = $r['group']; }
    echo sprintf("   %s #%-4s %-28s %-24s %s\n", $r['lane'] ? "Lane {$r['lane']}" : '      ', $r['car'], $r['driver'], $r['co_driver'], $r['vehicle']);
}
echo "\n" . count($rows) . " crews.";
if (!$set['published']) echo " Check the crews are this event's entries, then add --publish.";
echo "\n";
