<?php
// Creates the event "BOXING DAY CHAMPIONS SPRINT 2026" (Festino City, Mukono, one-day sprint, 26 December 2026).
// Safe to run more than once: an event with the same name is updated, not duplicated.
//   php tools/create_boxing_day_sprint.php           preview, nothing changed
//   php tools/create_boxing_day_sprint.php --apply   create / update it
// Stages: SS1 Lane A and SS2 Lane B. Give their lengths when known:
//   php tools/create_boxing_day_sprint.php --km-a=2.5 --km-b=2.5 --apply
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
chdir(dirname(__DIR__));
require 'rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$APPLY = in_array('--apply', $argv, true);
$opt = getopt('', ['apply', 'km-a:', 'km-b:']);
function cols(PDO $pdo, string $t): array { try { return $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { return []; } }

$NAME = 'BOXING DAY CHAMPIONS SPRINT 2026';
$DATE = '2026-12-26';
$LOC  = 'Festino City, Mukono';
$DESC = "The Boxing Day Champions Sprint is the traditional season-ending event on the motorsport calendar, scheduled for 26th December 2026. As the final sprint of the year, the event brings together drivers and co-drivers for one last competitive outing before the close of the motorsport season.\n\n"
      . "It promises an exciting day of rally action as competitors take to the stages to battle for the final honours of the year. The event also provides an opportunity for motorsport fans to come together and celebrate another season of competition, skill and sportsmanship.";

echo $APPLY ? "=== APPLYING ===\n" : "=== PREVIEW: nothing is changed. Add --apply ===\n";

$cols = $pdo->query("SHOW COLUMNS FROM rally_events")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('description', $cols, true)) {
    echo "+ rally_events: add column description\n";
    if ($APPLY) $pdo->exec("ALTER TABLE rally_events ADD COLUMN description TEXT NULL");
}

$q = $pdo->prepare("SELECT * FROM rally_events WHERE event_name = ? ORDER BY id LIMIT 1");
$q->execute([$NAME]);
$ev = $q->fetch();
if ($ev) {
    $eid = (int)$ev['id'];
    echo "~ event $eid \"$NAME\": date $DATE, location $LOC, description updated (status stays \"{$ev['status']}\")\n";
    if ($APPLY) $pdo->prepare("UPDATE rally_events SET event_date = ?, location = ?, description = ? WHERE id = ?")->execute([$DATE, $LOC, $DESC, $eid]);
} else {
    echo "+ event \"$NAME\": $DATE, $LOC, status upcoming, with the About text\n";
    if ($APPLY) {
        $auto = stripos((string)($pdo->query("SHOW COLUMNS FROM rally_events LIKE 'id'")->fetch()['Extra'] ?? ''), 'auto_increment') !== false;
        if ($auto) {
            $pdo->prepare("INSERT INTO rally_events (event_name, event_date, location, description, status) VALUES (?, ?, ?, ?, 'upcoming')")->execute([$NAME, $DATE, $LOC, $DESC]);
            $eid = (int)$pdo->lastInsertId();
        } else {   // id column without auto-numbering: next free id
            $eid = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM rally_events")->fetchColumn();
            $pdo->prepare("INSERT INTO rally_events (id, event_name, event_date, location, description, status) VALUES (?, ?, ?, ?, ?, 'upcoming')")->execute([$eid, $NAME, $DATE, $LOC, $DESC]);
        }
    } else $eid = 0;
}

// Results-sheet heading: venue and date under the event name (one day, sprint)
try {
    $b = $pdo->prepare("SELECT event_id FROM rally_branding WHERE event_id = ?");
    $b->execute([$eid]);
    $has = (bool)$b->fetch();
    echo ($has ? '~' : '+') . " results sheet heading: venue \"$LOC\", date \"26 December 2026\"\n";
    if ($APPLY && $eid) {
        if ($has)
            $pdo->prepare("UPDATE rally_branding SET venue = ?, date_range = ? WHERE event_id = ?")->execute([$LOC, '26 December 2026', $eid]);
        else
            $pdo->prepare("INSERT INTO rally_branding (event_id, venue, date_range) VALUES (?, ?, ?)")->execute([$eid, $LOC, '26 December 2026']);
    }
} catch (Throwable $e) { echo "  (results sheet heading skipped: " . $e->getMessage() . ")\n"; }

// ── Stages: the two sprint lanes ───────────────────────────────────────────
// [code, name, km option, order]; a length of 0 means "not given yet" (an existing length is kept)
$STAGES = [['SS1', 'Lane A', 'km-a', 1], ['SS2', 'Lane B', 'km-b', 2]];
$secCols = cols($pdo, 'rally_sections');
$cur = [];
if ($eid) { $q = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ?"); $q->execute([$eid]); foreach ($q->fetchAll() as $r) $cur[strtoupper(trim((string)$r['section_code']))] = $r; }
$secId = [];
foreach ($STAGES as [$code, $name, $kopt, $ord]) {
    $km = isset($opt[$kopt]) ? (float)$opt[$kopt] : 0.0;
    $r = $cur[$code] ?? null;
    if ($r) {
        $secId[$code] = (int)$r['id'];
        $useKm = $km > 0 ? $km : (float)$r['distance_km'];
        echo "~ stage $code $name, " . ($useKm > 0 ? "$useKm km" : 'length not set yet') . "\n";
        if ($APPLY) {
            $f = ['section_name' => $name, 'distance_km' => $useKm];
            if (in_array('day_number', $secCols, true)) $f['day_number'] = 1;
            if (in_array('sort_order', $secCols, true)) $f['sort_order'] = $ord;
            if (in_array('status', $secCols, true) && ($r['status'] ?? '') === 'cancelled') $f['status'] = 'active';
            $pdo->prepare("UPDATE rally_sections SET `" . implode('` = ?, `', array_keys($f)) . "` = ? WHERE id = ?")->execute([...array_values($f), $r['id']]);
        }
    } else {
        echo "+ stage $code $name, " . ($km > 0 ? "$km km" : 'length not set yet') . "\n";
        if ($APPLY && $eid) {
            $f = ['event_id' => $eid, 'section_code' => $code, 'section_name' => $name, 'distance_km' => $km];
            if (in_array('day_number', $secCols, true)) $f['day_number'] = 1;
            if (in_array('sort_order', $secCols, true)) $f['sort_order'] = $ord;
            if (in_array('status', $secCols, true)) $f['status'] = 'active';
            $pdo->prepare("INSERT INTO rally_sections (`" . implode('`,`', array_keys($f)) . "`) VALUES (" . rtrim(str_repeat('?,', count($f)), ',') . ")")->execute(array_values($f));
            $secId[$code] = (int)$pdo->lastInsertId();
        }
    }
}
// marshal app stage list (same as Rally Hub Live "sync")
if ($APPLY && $eid && cols($pdo, 'rhl_sections')) {
    $ins = $pdo->prepare("INSERT INTO rhl_sections (rally_section_id, event_name, section_code, section_name, distance_km, min_time_seconds, leg) VALUES (?,?,?,?,?,60,1)
        ON DUPLICATE KEY UPDATE section_name = VALUES(section_name), distance_km = VALUES(distance_km), leg = 1, event_name = VALUES(event_name), section_code = VALUES(section_code)");
    foreach ($STAGES as [$code, $name]) {
        if (empty($secId[$code])) continue;
        $km = (float)$pdo->query("SELECT distance_km FROM rally_sections WHERE id = " . (int)$secId[$code])->fetchColumn();
        $ins->execute([$secId[$code], $NAME, $code, $name, $km]);
    }
    echo "= marshal app stage list synced\n";
}

echo $APPLY ? "Done. Event id $eid with stages SS1 Lane A and SS2 Lane B. Next: the entry list.\n" : "Run again with --apply to make these changes.\n";
