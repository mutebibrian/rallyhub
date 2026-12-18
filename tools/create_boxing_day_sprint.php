<?php
// Creates the event "BOXING DAY CHAMPIONS SPRINT 2026" (Mukono, one-day sprint, 26 December 2026).
// Safe to run more than once: an event with the same name is updated, not duplicated.
//   php tools/create_boxing_day_sprint.php           preview, nothing changed
//   php tools/create_boxing_day_sprint.php --apply   create / update it
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
chdir(dirname(__DIR__));
require 'rh_db.php';
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$APPLY = in_array('--apply', $argv, true);

$NAME = 'BOXING DAY CHAMPIONS SPRINT 2026';
$DATE = '2026-12-26';
$LOC  = 'Mukono';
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

echo $APPLY ? "Done. Event id $eid. Add its stages, then the entry list.\n" : "Run again with --apply to make these changes.\n";
