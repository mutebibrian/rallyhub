<?php
/**
 * Phone alerts (Web Push) for the public results page: "#03 finished SS1 Lane A — 2:43.070, P2 on stage".
 * Fans and teams turn them on in results_public.php (all cars, or chosen car numbers).
 * Sent when a marshal records a finish time (rally_hub_live.php). Keys: config/vapid.php (tools/make_vapid.php).
 */
require_once __DIR__ . '/rh_webpush.php';
require_once __DIR__ . '/results_lib.php';

function rp_schema(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS results_push_subs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ep_hash CHAR(64) NOT NULL,
        endpoint TEXT NOT NULL,
        p256dh VARCHAR(200) NOT NULL,
        auth VARCHAR(100) NOT NULL,
        event_id INT NOT NULL,
        cars VARCHAR(400) NOT NULL DEFAULT '*',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_sent DATETIME NULL,
        UNIQUE KEY uq_ep_ev (ep_hash, event_id),
        KEY idx_ev (event_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // phones with the Rally Hub fan app (iPhone / Android): Expo push token instead of a web subscription
    $pdo->exec("CREATE TABLE IF NOT EXISTS results_push_app (
        id INT AUTO_INCREMENT PRIMARY KEY,
        token VARCHAR(120) NOT NULL,
        platform VARCHAR(10) NOT NULL DEFAULT '',
        event_id INT NOT NULL,
        cars VARCHAR(400) NOT NULL DEFAULT '*',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_sent DATETIME NULL,
        UNIQUE KEY uq_tok_ev (token, event_id),
        KEY idx_ev (event_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** After a marshal-app finish time (rhl_sections id): alert every phone following this car (or all cars). */
function rp_after_stage(PDO $pdo, int $rhlSectionId, string $car): int {
    require_once __DIR__ . '/rh_expo_push.php';
    rp_schema($pdo);
    $q = $pdo->prepare("SELECT s.rally_section_id, rs.event_id, rs.section_code, rs.section_name FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE s.id = ?");
    $q->execute([$rhlSectionId]);
    $sec = $q->fetch(PDO::FETCH_ASSOC);
    if (!$sec) return 0;
    $eventId = (int)$sec['event_id']; $sid = (int)$sec['rally_section_id'];

    $subs = [];
    if (rh_vapid()) {
        $q = $pdo->prepare("SELECT * FROM results_push_subs WHERE event_id = ? AND (cars = '*' OR FIND_IN_SET(?, cars))");
        $q->execute([$eventId, $car]); $subs = $q->fetchAll(PDO::FETCH_ASSOC);
    }
    $q = $pdo->prepare("SELECT token FROM results_push_app WHERE event_id = ? AND (cars = '*' OR FIND_IN_SET(?, cars))");
    $q->execute([$eventId, $car]); $appTokens = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$subs && !$appTokens) return 0;

    // The car's stage time and position, from the same engine as the results page
    [, , $results] = rh_results_load($pdo, $eventId);
    $entry = rh_entry_list($pdo);
    $rows = array_values(array_filter($results[$sid] ?? [], fn($r) => ($r['status'] ?? '') === 'classified' && $r['time_seconds'] !== null
        && (!$entry || isset($entry[trim((string)$r['car_number'])]))));
    usort($rows, fn($a, $b) => ($a['time_seconds'] + $a['penalty_seconds']) <=> ($b['time_seconds'] + $b['penalty_seconds']));
    $mine = null; $pos = 0;
    foreach ($rows as $i => $r) if (trim((string)$r['car_number']) === $car) { $mine = $r; $pos = $i + 1; break; }
    if (!$mine) return 0;
    $t = (float)$mine['time_seconds'] + (float)$mine['penalty_seconds'];
    $ms = (int)round($t * 1000); $fmt = sprintf('%d:%06.3f', intdiv($ms, 60000), ($ms % 60000) / 1000);
    $name = trim((string)($entry[$car]['driver_name'] ?? $mine['driver_name'] ?? ''));
    $stage = trim($sec['section_code'] . ' ' . $sec['section_name']);
    $msg = [
        'title' => "#$car finished $stage",
        'body'  => ($name !== '' ? "$name · " : '') . "$fmt · P$pos of " . count($rows) . ' on the stage' . ((float)$mine['penalty_seconds'] > 0 ? ' (incl. penalty)' : ''),
        'url'   => "results_public.php?event_id=$eventId&view=stage&section_id=$sid",
        'tag'   => "rh-res-$eventId-$sid-$car",
    ];
    $sent = 0;
    if ($appTokens) {                         // fan app phones
        [$n, $gone] = rh_expo_send($appTokens, $msg);
        $sent += $n;
        foreach ($gone as $t) $pdo->prepare("DELETE FROM results_push_app WHERE token = ?")->execute([$t]);
        if ($n) { $in = implode(',', array_fill(0, count($appTokens), '?'));
            $pdo->prepare("UPDATE results_push_app SET last_sent = NOW() WHERE event_id = ? AND token IN ($in)")->execute(array_merge([$eventId], $appTokens)); }
    }
    foreach ($subs as $s) {
        $code = rh_push_send($s, $msg, "res$eventId$sid$car", 900);
        if ($code === 404 || $code === 410) $pdo->prepare("DELETE FROM results_push_subs WHERE id = ?")->execute([$s['id']]);
        elseif ($code >= 200 && $code < 300) { $sent++; $pdo->prepare("UPDATE results_push_subs SET last_sent = NOW() WHERE id = ?")->execute([$s['id']]); }
    }
    return $sent;
}
