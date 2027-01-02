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
    // what each phone wants: 'cars' = a car's own stage time, 'event' = race updates (stage started / complete, Loop complete, results)
    foreach (['results_push_subs', 'results_push_app'] as $t) {
        $has = $pdo->query("SHOW COLUMNS FROM $t LIKE 'topics'")->fetch();
        if (!$has) $pdo->exec("ALTER TABLE $t ADD COLUMN topics VARCHAR(40) NOT NULL DEFAULT 'cars,event'");
    }
    // race updates already sent (each one once per event)
    $pdo->exec("CREATE TABLE IF NOT EXISTS results_push_sent (
        event_id INT NOT NULL,
        mkey VARCHAR(60) NOT NULL,
        sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (event_id, mkey)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Topics from a subscribe request: ['cars','event'] → "cars,event" (at least one) */
function rp_topics($in): string {
    // cars: my crews' starts and finishes · lead: my crew takes the lead · event: race updates · news: organisers' announcements, schedule and guide changes
    $all = ['cars', 'lead', 'event', 'news'];
    $t = is_array($in) ? array_values(array_intersect($all, array_map('strval', $in))) : $all;
    return $t ? implode(',', $t) : 'cars,event';
}

/** Send one message to every phone following this event for $topic ('cars' also filtered by car number). */
function rp_send(PDO $pdo, int $eventId, array $msg, string $topic, ?string $car = null, string $wpTag = ''): int {
    require_once __DIR__ . '/rh_expo_push.php';
    $carSql = $car !== null ? " AND (cars = '*' OR FIND_IN_SET(?, cars))" : '';
    $args = $car !== null ? [$eventId, $topic, $car] : [$eventId, $topic];
    $subs = [];
    if (rh_vapid()) {
        $q = $pdo->prepare("SELECT * FROM results_push_subs WHERE event_id = ? AND FIND_IN_SET(?, topics)$carSql");
        $q->execute($args); $subs = $q->fetchAll(PDO::FETCH_ASSOC);
    }
    $q = $pdo->prepare("SELECT token FROM results_push_app WHERE event_id = ? AND FIND_IN_SET(?, topics)$carSql");
    $q->execute($args); $appTokens = $q->fetchAll(PDO::FETCH_COLUMN);
    $sent = 0;
    if ($appTokens) {                         // fan app phones
        [$n, $gone] = rh_expo_send($appTokens, $msg);
        $sent += $n;
        foreach ($gone as $t) $pdo->prepare("DELETE FROM results_push_app WHERE token = ?")->execute([$t]);
        if ($n) { $in = implode(',', array_fill(0, count($appTokens), '?'));
            $pdo->prepare("UPDATE results_push_app SET last_sent = NOW() WHERE event_id = ? AND token IN ($in)")->execute(array_merge([$eventId], $appTokens)); }
    }
    foreach ($subs as $s) {
        $code = rh_push_send($s, $msg, $wpTag !== '' ? $wpTag : substr(preg_replace('/[^A-Za-z0-9]/', '', $msg['tag'] ?? 'rh'), 0, 32), 900);
        if ($code === 404 || $code === 410) $pdo->prepare("DELETE FROM results_push_subs WHERE id = ?")->execute([$s['id']]);
        elseif ($code >= 200 && $code < 300) { $sent++; $pdo->prepare("UPDATE results_push_subs SET last_sent = NOW() WHERE id = ?")->execute([$s['id']]); }
    }
    return $sent;
}

/** Anyone following this event's race updates? */
function rp_has_event_followers(PDO $pdo, int $eventId): bool {
    $q = $pdo->prepare("SELECT 1 FROM results_push_app WHERE event_id = ? AND FIND_IN_SET('event', topics) LIMIT 1"); $q->execute([$eventId]);
    if ($q->fetch()) return true;
    if (!rh_vapid()) return false;
    $q = $pdo->prepare("SELECT 1 FROM results_push_subs WHERE event_id = ? AND FIND_IN_SET('event', topics) LIMIT 1"); $q->execute([$eventId]);
    return (bool)$q->fetch();
}

/** Each race update once per event: true the first time this key is claimed. */
function rp_claim(PDO $pdo, int $eventId, string $key): bool {
    $q = $pdo->prepare("INSERT IGNORE INTO results_push_sent (event_id, mkey) VALUES (?, ?)");
    $q->execute([$eventId, substr($key, 0, 60)]);
    return $q->rowCount() === 1;
}

function rp_fmt(float $t): string {
    $ms = (int)round($t * 1000);
    return $ms >= 3600000 ? sprintf('%d:%02d:%06.3f', intdiv($ms, 3600000), intdiv($ms % 3600000, 60000), ($ms % 60000) / 1000)
                          : sprintf('%d:%06.3f', intdiv($ms, 60000), ($ms % 60000) / 1000);
}

/** "#03 D. Mubiru 2:43.070 · 2. #4 J. Okello +1.200 · 3. …" from [[car, name, time], …] sorted fastest first */
function rp_podium(array $rank, int $n = 3): string {
    $out = [];
    foreach (array_slice($rank, 0, $n) as $i => [$car, $name, $t]) {
        $who = "#$car" . ($name !== '' ? " $name" : '');
        $out[] = $i === 0 ? "$who " . rp_fmt($t) : ($i + 1) . ". $who +" . rp_fmt($t - $rank[0][2]);
    }
    return implode(' · ', $out);
}

/**
 * Race updates for fans, after a marshal records a start ($kind 'start') or a finish ('finish') on a stage:
 *   stage started · stage complete (top 3) · Loop n complete (leaders) · all stages done (provisional top 3).
 * Each is sent once (results_push_sent). Returns how many phones were sent to.
 */
function rp_milestones(PDO $pdo, int $rhlSectionId, string $kind, array $startCars = []): int {
    rp_schema($pdo);
    $q = $pdo->prepare("SELECT s.rally_section_id, rs.event_id FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE s.id = ?");
    $q->execute([$rhlSectionId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 0;
    $eventId = (int)$row['event_id']; $sid = (int)$row['rally_section_id'];
    if (!rp_has_event_followers($pdo, $eventId)) return 0;

    [$sections, , $results] = rh_results_load($pdo, $eventId);
    $entry = rh_entry_list($pdo);
    $name = function (string $car, array $r = []) use ($entry): string {
        $n = trim((string)($entry[$car]['driver_name'] ?? $r['driver_name'] ?? ''));
        return $n;
    };
    $label = []; $order = [];
    foreach ($sections as $i => $s) { $label[(int)$s['id']] = trim($s['section_code'] . ' ' . $s['section_name']); $order[(int)$s['id']] = $i; }
    if (!isset($label[$sid])) return 0;
    $evName = (string)($pdo->query("SELECT event_name FROM rally_events WHERE id = " . $eventId)->fetchColumn() ?: 'the event');
    $url = "results_public.php?event_id=$eventId&view=stage&section_id=$sid";
    $sent = 0;

    // per stage: each car's result (entered cars only, when there is an entry list)
    $byStage = [];
    foreach ($results as $s => $rows) foreach ($rows as $r) {
        $c = trim((string)($r['car_number'] ?? '')); if ($c === '' || ($entry && !isset($entry[$c]))) continue;
        $byStage[(int)$s][$c] = $r;
    }
    $stageRank = function (int $s) use ($byStage, $name): array {
        $rk = [];
        foreach ($byStage[$s] ?? [] as $c => $r) if (($r['status'] ?? '') === 'classified' && $r['time_seconds'] !== null)
            $rk[] = [$c, $name($c, $r), (float)$r['time_seconds'] + (float)($r['penalty_seconds'] ?? 0)];
        usort($rk, fn($a, $b) => $a[2] <=> $b[2]);
        return $rk;
    };

    // 1. Stage started (first start, or first finish if the start app is not used)
    if (rp_claim($pdo, $eventId, "start:$sid")) {
        if ($kind === 'start' && $startCars) {
            $body = 'First ' . (count($startCars) > 1 ? 'cars' : 'car') . ' away: #' . implode(' and #', $startCars) . '. Follow the times live on Rally Hub.';
        } else {
            $rk = $stageRank($sid);
            $body = $rk ? 'First time in: ' . rp_podium($rk, 1) . '. Follow the times live on Rally Hub.' : 'Follow the times live on Rally Hub.';
        }
        $sent += rp_send($pdo, $eventId, ['title' => "🟢 {$label[$sid]} has started", 'body' => $body, 'url' => $url, 'tag' => "rh-ev-$eventId-start-$sid"], 'event');
    }
    if ($kind !== 'finish') return $sent;

    // Cars expected on each stage: entered cars, less those out of the event (DNS / DSQ) on an earlier stage
    $cars = $entry ? array_map('strval', array_keys($entry)) : array_keys(array_merge(...array_values($byStage ?: [[]])));
    $done = function (int $s) use ($byStage, $cars, $order): bool {
        $exp = 0; $have = 0;
        foreach ($cars as $c) {
            $out = false;
            foreach ($byStage as $s2 => $rows)
                if (($order[$s2] ?? PHP_INT_MAX) < $order[$s] && isset($rows[$c]) && in_array($rows[$c]['status'] ?? '', ['dns', 'dsq'], true)) { $out = true; break; }
            if ($out) continue;
            $exp++; if (isset($byStage[$s][$c])) $have++;
        }
        return $exp > 0 && $have >= $exp;
    };

    // 2. Stage complete, with the top 3
    if ($done($sid) && rp_claim($pdo, $eventId, "done:$sid")) {
        $rk = $stageRank($sid);
        $sent += rp_send($pdo, $eventId, ['title' => "✅ {$label[$sid]} complete",
            'body' => ($rk ? 'Fastest: ' . rp_podium($rk) : 'All cars through.') . ' · ' . count($byStage[$sid] ?? []) . ' cars',
            'url' => $url, 'tag' => "rh-ev-$eventId-done-$sid"], 'event');
    }

    // Overall standing over a set of stages: cars with a time on every one of them
    $sprint = $sections && !array_filter($sections, fn($s) => !preg_match('/\blane\b/i', $s['section_name'] . ' ' . $s['section_code']));
    $plan = []; $runOf = [];
    if ($sprint) {
        require_once __DIR__ . '/sprint_lib.php';
        [$plan] = sprint_plan($sections);
        [$runOf] = sprint_times($results, $plan);      // SSR maximum time for a lane not completed
    }
    $standing = function (array $sids) use ($sprint, $runOf, $byStage, $cars, $name): array {
        $rk = [];
        foreach ($cars as $c) {
            $sum = 0.0; $ok = true;
            foreach ($sids as $s) {
                if ($sprint) { $t = $runOf[$c][$s] ?? null; if (!array_key_exists($s, $runOf[$c] ?? []) || $t === null) { $ok = false; break; } }
                else { $r = $byStage[$s][$c] ?? null; if (!$r || ($r['status'] ?? '') !== 'classified' || $r['time_seconds'] === null) { $ok = false; break; }
                       $t = (float)$r['time_seconds'] + (float)($r['penalty_seconds'] ?? 0); }
                $sum += $t;
            }
            if ($ok) $rk[] = [$c, $name($c), $sum];
        }
        usort($rk, fn($a, $b) => $a[2] <=> $b[2]);
        return $rk;
    };

    // 3. Loop complete (sprints: Loop n = the nth run on each lane)
    $allSids = array_map(fn($s) => (int)$s['id'], $sections);
    if ($sprint && isset($plan[$sid])) {
        $L = $plan[$sid]['loop']; $loops = max(array_column($plan, 'loop'));
        $loopSids = array_keys(array_filter($plan, fn($p) => $p['loop'] === $L));
        $upTo = array_keys(array_filter($plan, fn($p) => $p['loop'] <= $L));
        if ($L < $loops && !array_filter($loopSids, fn($s) => !$done($s)) && rp_claim($pdo, $eventId, "loop:$L")) {
            $rk = $standing($upTo);
            $sent += rp_send($pdo, $eventId, ['title' => "🔁 Loop $L complete",
                'body' => ($rk ? 'Leader after Loop ' . $L . ': ' . rp_podium($rk) : 'All cars through.') . ' · Loop ' . ($L + 1) . ' next.',
                'url' => "results_public.php?event_id=$eventId&view=overall", 'tag' => "rh-ev-$eventId-loop-$L"], 'event');
        }
    }

    // 4. Every stage done: provisional results
    if (!array_filter($allSids, fn($s) => !$done($s)) && rp_claim($pdo, $eventId, 'final')) {
        $rk = $standing($allSids);
        $sent += rp_send($pdo, $eventId, ['title' => "🏁 Provisional results: $evName",
            'body' => ($rk ? 'Winner: ' . rp_podium($rk) . '. ' : '') . 'Official once approved by the Stewards.',
            'url' => "results_public.php?event_id=$eventId&view=overall", 'tag' => "rh-ev-$eventId-final"], 'event');
    }
    return $sent;
}

/** After a marshal-app finish time (rhl_sections id): alert every phone following this car (or all cars). */
/** "#4 is away on SS1 Lane A": to phones following that car (or all cars), when the start marshal starts it. */
function rp_car_started(PDO $pdo, int $rhlSectionId, array $cars): int {
    rp_schema($pdo);
    $q = $pdo->prepare("SELECT rs.id AS sid, rs.event_id, rs.section_code, rs.section_name FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE s.id = ?");
    $q->execute([$rhlSectionId]);
    $sec = $q->fetch(PDO::FETCH_ASSOC);
    if (!$sec) return 0;
    $eventId = (int)$sec['event_id']; $stage = trim($sec['section_code'] . ' ' . $sec['section_name']);
    $entry = rh_entry_list($pdo); $sent = 0;
    foreach ($cars as $car) {
        $car = trim((string)$car); if ($car === '') continue;
        $name = trim((string)($entry[$car]['driver_name'] ?? ''));
        $sent += rp_send($pdo, $eventId, ['title' => "\u{1F6A6} #$car is away on $stage", 'body' => ($name !== '' ? "$name has started. " : '') . 'You will get the stage time when the car finishes.',
            'url' => "results_public.php?event_id=$eventId&view=stage&section_id=" . (int)$sec['sid'], 'tag' => "rh-go-$eventId-{$sec['sid']}-$car"], 'cars', $car);
    }
    return $sent;
}

function rp_after_stage(PDO $pdo, int $rhlSectionId, string $car): int {
    rp_schema($pdo);
    $q = $pdo->prepare("SELECT s.rally_section_id, rs.event_id, rs.section_code, rs.section_name FROM rhl_sections s JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE s.id = ?");
    $q->execute([$rhlSectionId]);
    $sec = $q->fetch(PDO::FETCH_ASSOC);
    if (!$sec) return 0;
    $eventId = (int)$sec['event_id']; $sid = (int)$sec['rally_section_id'];

    $q = $pdo->prepare("SELECT 1 FROM results_push_app WHERE event_id = ? AND FIND_IN_SET('cars', topics) AND (cars = '*' OR FIND_IN_SET(?, cars)) LIMIT 1");
    $q->execute([$eventId, $car]); $any = (bool)$q->fetch();
    if (!$any && rh_vapid()) {
        $q = $pdo->prepare("SELECT 1 FROM results_push_subs WHERE event_id = ? AND FIND_IN_SET('cars', topics) AND (cars = '*' OR FIND_IN_SET(?, cars)) LIMIT 1");
        $q->execute([$eventId, $car]); $any = (bool)$q->fetch();
    }
    if (!$any) return 0;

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
    $sent = rp_send($pdo, $eventId, $msg, 'cars', $car, "res$eventId$sid$car");
    $sent += rp_lead_check($pdo, $eventId);
    return $sent;
}

/** "#38 now leads the rally": sent to fans following that car (topic 'lead') when the overall leader changes. */
function rp_lead_check(PDO $pdo, int $eventId): int {
    try {
        require_once __DIR__ . '/rh_fan_hub_lib.php';
        $res = fh_results($pdo, $eventId); $leader = null; $after = '';
        foreach (fh_stage_story($res['payload']) as $x) if ($x['leader']) { $leader = $x['leader']; $after = $x['code']; }
        if (!$leader) return 0;
        $car = (string)$leader['car'];
        $q = $pdo->prepare("SELECT mkey FROM results_push_sent WHERE event_id = ? AND mkey LIKE 'lead:%' LIMIT 1"); $q->execute([$eventId]);
        $prev = (string)$q->fetchColumn();
        if ($prev === "lead:$car") return 0;
        $pdo->prepare("DELETE FROM results_push_sent WHERE event_id = ? AND mkey LIKE 'lead:%'")->execute([$eventId]);
        if (!rp_claim($pdo, $eventId, "lead:$car")) return 0;   // another request got there first
        if ($prev === '') return 0;   // first leader of the rally: the stage alerts already say it
        return rp_send($pdo, $eventId, ['title' => "👑 #$car now leads the rally", 'body' => trim($leader['driver'] . " · after $after"),
            'url' => "results_public.php?event_id=$eventId", 'tag' => "rh-lead-$eventId-$car"], 'lead', $car);
    } catch (Throwable $e) { error_log('[results_push] lead: ' . $e->getMessage()); return 0; }
}
