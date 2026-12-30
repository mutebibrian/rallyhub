<?php
/**
 * Start list for the fan site (fan.rally-hub.app), per event.
 * Crews come from the entry list (Cars), in start order (seeding, then car number).
 * Hidden until published with tools/fan_start_list.php, so fans never see an old event's crews.
 */
require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/results_lib.php';

function rh_fsl_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS rhl_fan_start_list (
        event_id INT PRIMARY KEY,
        published TINYINT(1) NOT NULL DEFAULT 0,
        first_start TIME NOT NULL DEFAULT '11:00:00',
        gap_minutes DECIMAL(5,2) NOT NULL DEFAULT 0,
        per_start TINYINT NOT NULL DEFAULT 2,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
    // Official start order (loaded with tools/fan_start_order.php): when an event has rows here,
    // they replace the order worked out from seeding.
    $pdo->exec("CREATE TABLE IF NOT EXISTS rhl_fan_start_order (
        event_id INT NOT NULL, pos INT NOT NULL, start_no INT NOT NULL, start_time CHAR(5) NOT NULL DEFAULT '',
        lane VARCHAR(2) NOT NULL DEFAULT '', car_number VARCHAR(10) NOT NULL,
        driver VARCHAR(120) NOT NULL DEFAULT '', co_driver VARCHAR(120) NOT NULL DEFAULT '', vehicle VARCHAR(120) NOT NULL DEFAULT '',
        PRIMARY KEY (event_id, pos))");
}

/** The official start order of an event, or [] if none was loaded. */
function rh_fsl_official(PDO $pdo, int $eid): array {
    rh_fsl_schema($pdo);
    $q = $pdo->prepare("SELECT * FROM rhl_fan_start_order WHERE event_id=? ORDER BY pos"); $q->execute([$eid]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function rh_fsl_settings(PDO $pdo, int $eid): array {
    rh_fsl_schema($pdo);
    $q = $pdo->prepare("SELECT * FROM rhl_fan_start_list WHERE event_id=?"); $q->execute([$eid]);
    $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['event_id' => $eid, 'published' => !empty($r['published']), 'first_start' => substr($r['first_start'] ?? '11:00:00', 0, 5),
            'gap_minutes' => (float)($r['gap_minutes'] ?? 0), 'per_start' => max(1, (int)($r['per_start'] ?? 2))];
}

/** Crews in start order with their start group (pair), lane and start time (when a gap is set). */
function rh_fsl_entries(PDO $pdo, array $set): array {
    $official = !empty($set['event_id']) ? rh_fsl_official($pdo, (int)$set['event_id']) : [];
    if ($official) {
        // Crew details from the Cars list (kept up to date with crew changes); the start list's own names if the car is not there
        $cars = []; foreach (rh_entry_list($pdo) as $k => $c) $cars[ltrim((string)$k, '0') ?: (string)$k] = $c;
        $out = [];
        foreach ($official as $i => $o) {
            $n = ltrim($o['car_number'], '0') ?: $o['car_number'];
            $c = $cars[$n] ?? null;
            $out[] = ['order' => $i + 1, 'group' => (int)$o['start_no'], 'lane' => $o['lane'], 'time' => $o['start_time'] ?: null,
                      'car' => $n, 'driver' => $c['driver_name'] ?? $o['driver'], 'co_driver' => $c ? $c['co_driver'] : $o['co_driver'],
                      'team' => $c['team_name'] ?? '', 'vehicle' => ($c['car_model'] ?? '') ?: $o['vehicle'],
                      'class' => $c['class'] ?? '', 'division' => $c['division'] ?? ''];
        }
        return $out;
    }
    $e = array_values(rh_entry_list($pdo));
    usort($e, fn($a, $b) => [($a['seeding'] ?: 9999), (int)$a['car_number'], $a['car_number']] <=> [($b['seeding'] ?: 9999), (int)$b['car_number'], $b['car_number']]);
    $out = []; $per = $set['per_start']; $lanes = ['A', 'B', 'C', 'D'];
    [$h, $m] = array_map('intval', explode(':', $set['first_start']));
    foreach ($e as $i => $r) {
        $g = intdiv($i, $per);
        $t = null;
        if ($g === 0 || $set['gap_minutes'] > 0) { $mins = $h * 60 + $m + $g * $set['gap_minutes']; $t = sprintf('%02d:%02d', intdiv((int)round($mins), 60) % 24, (int)round($mins) % 60); }
        $out[] = ['order' => $i + 1, 'group' => $g + 1, 'lane' => $per > 1 ? ($lanes[$i % $per] ?? '') : '', 'time' => $t,
                  'car' => $r['car_number'], 'driver' => $r['driver_name'], 'co_driver' => $r['co_driver'], 'team' => $r['team_name'],
                  'vehicle' => $r['car_model'], 'class' => $r['class'], 'division' => $r['division']];
    }
    return $out;
}
