<?php
/**
 * Rally Hub fan app: content the organisers manage (fan_app_admin.php) and the live data built from the
 * timing system, for the app's feed, Follow My Driver, spectator guide, itinerary, safety, splits,
 * championship and community screens. Used by api/fan_hub.php (public) and fan_app_admin.php (staff).
 *
 * Only public information. Crew safety signals (OK / SOS) and phone numbers of crews are never shown.
 * Fans are known only by a hash of their app token (fh_voter), never by the token itself.
 */
require_once __DIR__ . '/results_lib.php';
require_once __DIR__ . '/rh_fan_app_lib.php';
require_once __DIR__ . '/auto_penalties_lib.php';

const FH_KINDS_POST = ['announcement' => 'Announcement', 'closure' => 'Stage closure', 'cancel' => 'Cancellation',
    'results' => 'Results published', 'safety' => 'Safety', 'schedule' => 'Schedule change', 'news' => 'News'];
const FH_KINDS_ITIN = ['admin' => 'Administrative checks', 'scrutineering' => 'Scrutineering', 'shakedown' => 'Shakedown',
    'ceremonial' => 'Ceremonial start', 'stage' => 'Stage', 'power' => 'Power stage', 'service' => 'Service park',
    'regroup' => 'Regroup', 'refuel' => 'Refuel', 'finish' => 'Finish', 'podium' => 'Podium ceremony', 'other' => 'Other'];
const FH_ITIN_STATUS = ['scheduled' => 'Upcoming', 'ongoing' => 'Ongoing', 'completed' => 'Completed', 'delayed' => 'Delayed', 'cancelled' => 'Cancelled'];
const FH_FACILITIES = ['toilets' => 'Toilets', 'food' => 'Food', 'water' => 'Drinking water', 'first_aid' => 'First aid',
    'parking' => 'Parking', 'shade' => 'Shade', 'seating' => 'Seating', 'accessible' => 'Wheelchair access'];
const FH_POLL_KINDS = ['poll' => 'Fan poll', 'driver' => 'Favourite driver', 'fan' => 'Fan of the rally', 'photo' => 'Photo of the event'];

function fh_schema(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    $t = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_events (event_id INT PRIMARY KEY, data TEXT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_posts (id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'announcement',
        title VARCHAR(160) NOT NULL, body TEXT NOT NULL, pinned TINYINT NOT NULL DEFAULT 0, comments TINYINT NOT NULL DEFAULT 1,
        pushed TINYINT NOT NULL DEFAULT 0, created_by VARCHAR(60) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_ev (event_id, created_at))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_itinerary (id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'other',
        title VARCHAR(160) NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NULL, new_time DATETIME NULL, status VARCHAR(12) NOT NULL DEFAULT 'scheduled',
        location VARCHAR(160) NOT NULL DEFAULT '', lat DOUBLE NULL, lng DOUBLE NULL, note VARCHAR(400) NOT NULL DEFAULT '', section_id INT NULL,
        reminded TINYINT NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY idx_ev (event_id, starts_at))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_spots (id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, name VARCHAR(120) NOT NULL,
        description TEXT NOT NULL, lat DOUBLE NULL, lng DOUBLE NULL, parking_lat DOUBLE NULL, parking_lng DOUBLE NULL, parking_note VARCHAR(300) NOT NULL DEFAULT '',
        walk_min INT NULL, walk_m INT NULL, access_roads TEXT NOT NULL, official_area TEXT NOT NULL, restricted TEXT NOT NULL,
        facilities VARCHAR(200) NOT NULL DEFAULT '', contact_name VARCHAR(80) NOT NULL DEFAULT '', contact_phone VARCHAR(30) NOT NULL DEFAULT '',
        stages VARCHAR(120) NOT NULL DEFAULT '', first_car VARCHAR(40) NOT NULL DEFAULT '', photo VARCHAR(200) NOT NULL DEFAULT '',
        sort_order INT NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY idx_ev (event_id))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_safety (event_id INT PRIMARY KEY, instructions TEXT NOT NULL, data TEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_standings (id INT AUTO_INCREMENT PRIMARY KEY, season INT NOT NULL, tbl VARCHAR(40) NOT NULL,
        pos INT NOT NULL, name VARCHAR(120) NOT NULL, car VARCHAR(80) NOT NULL DEFAULT '', points DECIMAL(8,2) NOT NULL DEFAULT 0, events INT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_s (season, tbl, pos))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_winners (id INT AUTO_INCREMENT PRIMARY KEY, year INT NOT NULL, event_name VARCHAR(160) NOT NULL,
        driver VARCHAR(120) NOT NULL, co_driver VARCHAR(120) NOT NULL DEFAULT '', car VARCHAR(80) NOT NULL DEFAULT '', KEY idx_y (year))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_crews (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, role VARCHAR(10) NOT NULL DEFAULT 'driver',
        nat VARCHAR(40) NOT NULL DEFAULT '', car VARCHAR(80) NOT NULL DEFAULT '', team VARCHAR(80) NOT NULL DEFAULT '', bio TEXT NOT NULL, photo VARCHAR(200) NOT NULL DEFAULT '',
        since INT NULL, starts INT NULL, wins INT NULL, podiums INT NULL, titles INT NULL, UNIQUE KEY uq_name (name))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_splits (id INT AUTO_INCREMENT PRIMARY KEY, section_id INT NOT NULL, name VARCHAR(30) NOT NULL,
        lat1 DOUBLE NOT NULL, lng1 DOUBLE NOT NULL, lat2 DOUBLE NOT NULL, lng2 DOUBLE NOT NULL, sort_order INT NOT NULL DEFAULT 0, KEY idx_s (section_id))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_polls (id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'poll',
        question VARCHAR(200) NOT NULL, options TEXT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'open', show_results TINYINT NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_ev (event_id))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_votes (poll_id INT NOT NULL, voter CHAR(40) NOT NULL, opt INT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (poll_id, voter))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_photos (id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, voter CHAR(40) NOT NULL,
        name VARCHAR(60) NOT NULL DEFAULT '', caption VARCHAR(200) NOT NULL DEFAULT '', file VARCHAR(80) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'pending',
        award VARCHAR(10) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_ev (event_id, status))$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_comments (id INT AUTO_INCREMENT PRIMARY KEY, post_id INT NOT NULL, voter CHAR(40) NOT NULL,
        name VARCHAR(60) NOT NULL DEFAULT '', body VARCHAR(600) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_p (post_id, status))$t");
    // Results change history: every change to a stage time or penalty a crew already had, and when results became official
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_result_snap (event_id INT PRIMARY KEY, snap MEDIUMTEXT NOT NULL, official_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)$t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_seen (event_id INT NOT NULL, k VARCHAR(40) NOT NULL, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (event_id, k))$t");   // when something was first noticed (a stage marked cancelled)
    $pdo->exec("CREATE TABLE IF NOT EXISTS fan_app_result_log (id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, car VARCHAR(10) NOT NULL,
        driver VARCHAR(120) NOT NULL DEFAULT '', stage VARCHAR(20) NOT NULL DEFAULT '', what VARCHAR(12) NOT NULL, before_v VARCHAR(40) NOT NULL DEFAULT '',
        after_v VARCHAR(40) NOT NULL DEFAULT '', after_official TINYINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_ev (event_id, created_at))$t");
}

/** A fan, as stored: a hash of the app token, never the token itself. */
function fh_voter(string $token): string { return sha1('rh-fan|' . $token); }

/** Where fan photos and guide photos are stored and served from. */
function fh_upload_dir(): string { return __DIR__ . '/fan_app/uploads'; }
function fh_upload_url(string $file): string { return $file === '' ? '' : 'https://tracking.rally-hub.app/fan_app/uploads/' . rawurlencode($file); }

/**
 * Saves an uploaded picture (JPEG / PNG / WebP, up to 8 MB) under a random name. Returns the file name or throws.
 * The web server must not run scripts in fan_app/uploads (an .htaccess there forbids it).
 */
function fh_save_image(array $f, string $prefix): string {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('No picture received.');
    if (($f['size'] ?? 0) > 8 * 1024 * 1024) throw new RuntimeException('The picture is larger than 8 MB.');
    $info = @getimagesize($f['tmp_name']);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if (!$info || !$ext || $info[0] < 50 || $info[1] < 50) throw new RuntimeException('Send a JPEG, PNG or WebP picture.');
    $dir = fh_upload_dir();
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!is_file("$dir/.htaccess")) @file_put_contents("$dir/.htaccess", "Options -ExecCGI -Indexes\nRemoveHandler .php .phtml .php5 .phar\n<FilesMatch \"\\.(php|phtml|php5|phar|pl|py|cgi|sh)$\">\n  Require all denied\n</FilesMatch>\n");
    $name = $prefix . '-' . bin2hex(random_bytes(10)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('The picture could not be saved.');
    @chmod("$dir/$name", 0644);
    return $name;
}

/** Event details typed in the management page, on top of the ones in rh_fan_app_lib.php. */
function fh_event_extras(PDO $pdo): array {
    $x = fa_event_extras();
    try {
        fh_schema($pdo);
        foreach ($pdo->query("SELECT event_id, data FROM fan_app_events")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string)$r['data'], true);
            if (!is_array($d)) continue;
            $d = array_filter($d, fn($v) => $v !== '' && $v !== null);
            if (isset($d['hide'])) $d['hide'] = (bool)$d['hide'];
            $x[(int)$r['event_id']] = array_merge($x[(int)$r['event_id']] ?? [], $d);
        }
    } catch (Throwable $e) { error_log('[fan_hub] extras: ' . $e->getMessage()); }
    return $x;
}

function fh_cache_get(string $key, int $ttl): ?string {
    $f = sys_get_temp_dir() . '/rh_fan_app_cache/hub_' . md5($key) . '.json';
    $mt = @filemtime($f);
    if ($mt && time() - $mt < $ttl && ($c = @file_get_contents($f)) !== false && $c !== '') return $c;
    return null;
}
function fh_cache_put(string $key, string $json): void {
    $dir = sys_get_temp_dir() . '/rh_fan_app_cache'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $f = $dir . '/hub_' . md5($key) . '.json'; $t = $f . '.' . getmypid();
    if (@file_put_contents($t, $json) !== false) @rename($t, $f);
}
/** Forget cached answers (after a change in the management page). */
function fh_cache_clear(): void { foreach (glob(sys_get_temp_dir() . '/rh_fan_app_cache/hub_*.json') ?: [] as $f) @unlink($f); }

function fh_now(): DateTime { return new DateTime('now', new DateTimeZone('Africa/Kampala')); }
/** "2027-01-02 14:05:00" (Kampala) -> ISO 8601 with +03:00, or null */
function fh_iso(?string $local): ?string {
    if ($local === null || $local === '' || str_starts_with($local, '0000')) return null;
    try { return (new DateTime(substr($local, 0, 19), new DateTimeZone('Africa/Kampala')))->format('c'); } catch (Throwable $e) { return null; }
}
function fh_fmt(?float $s): string {
    if ($s === null) return '';
    $ms = (int)round($s * 1000); $m = intdiv($ms, 60000); $r = ($ms % 60000) / 1000;
    return $m >= 60 ? sprintf('%d:%02d:%04.1f', intdiv($m, 60), $m % 60, $r) : sprintf('%d:%04.1f', $m, $r);
}

// ───────────────────────── Organiser content ─────────────────────────

function fh_posts(PDO $pdo, int $eid, int $limit = 60): array {
    $q = $pdo->prepare("SELECT p.*, (SELECT COUNT(*) FROM fan_app_comments c WHERE c.post_id = p.id AND c.status = 'approved') AS n_comments
        FROM fan_app_posts p WHERE p.event_id = ? OR p.event_id IS NULL ORDER BY p.pinned DESC, p.created_at DESC LIMIT " . (int)$limit);
    $q->execute([$eid]);
    return array_map(fn($p) => ['id' => (int)$p['id'], 'kind' => (string)$p['kind'], 'label' => FH_KINDS_POST[$p['kind']] ?? 'Announcement',
        'title' => (string)$p['title'], 'body' => (string)$p['body'], 'pinned' => (bool)$p['pinned'], 'comments_on' => (bool)$p['comments'],
        'comments' => (int)$p['n_comments'], 'at' => fh_iso((string)$p['created_at'])], $q->fetchAll(PDO::FETCH_ASSOC));
}

function fh_itinerary(PDO $pdo, int $eid): array {
    $q = $pdo->prepare("SELECT * FROM fan_app_itinerary WHERE event_id = ? ORDER BY COALESCE(new_time, starts_at), id"); $q->execute([$eid]);
    $now = fh_now()->format('Y-m-d H:i:s'); $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $st = (string)$r['status'];
        $start = (string)($r['new_time'] ?: $r['starts_at']); $end = (string)($r['ends_at'] ?? '');
        // automatic: upcoming items become ongoing / completed by the clock, unless the organiser set a status
        if ($st === 'scheduled') { if ($end !== '' && $now >= $end) $st = 'completed'; elseif ($now >= $start) $st = $end !== '' ? 'ongoing' : 'completed'; }
        $out[] = ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'kind_label' => FH_KINDS_ITIN[$r['kind']] ?? 'Other', 'title' => (string)$r['title'],
            'starts' => fh_iso((string)$r['starts_at']), 'new_time' => fh_iso($r['new_time'] ?? null), 'ends' => fh_iso($r['ends_at'] ?? null),
            'status' => $st, 'status_label' => FH_ITIN_STATUS[$st] ?? $st, 'location' => (string)$r['location'],
            'lat' => $r['lat'] !== null ? (float)$r['lat'] : null, 'lng' => $r['lng'] !== null ? (float)$r['lng'] : null, 'note' => (string)$r['note']];
    }
    return $out;
}

function fh_spots(PDO $pdo, int $eid): array {
    $q = $pdo->prepare("SELECT * FROM fan_app_spots WHERE event_id = ? AND active = 1 ORDER BY sort_order, id"); $q->execute([$eid]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'desc' => (string)$r['description'],
        'lat' => $r['lat'] !== null ? (float)$r['lat'] : null, 'lng' => $r['lng'] !== null ? (float)$r['lng'] : null,
        'parking' => $r['parking_lat'] !== null ? ['lat' => (float)$r['parking_lat'], 'lng' => (float)$r['parking_lng'], 'note' => (string)$r['parking_note']] : ($r['parking_note'] !== '' ? ['lat' => null, 'lng' => null, 'note' => (string)$r['parking_note']] : null),
        'walk_min' => $r['walk_min'] !== null ? (int)$r['walk_min'] : null, 'walk_m' => $r['walk_m'] !== null ? (int)$r['walk_m'] : null,
        'access' => (string)$r['access_roads'], 'area' => (string)$r['official_area'], 'restricted' => (string)$r['restricted'],
        'facilities' => array_values(array_filter(array_map(fn($k) => isset(FH_FACILITIES[$k]) ? ['key' => $k, 'label' => FH_FACILITIES[$k]] : null, explode(',', (string)$r['facilities'])))),
        'contact' => $r['contact_name'] !== '' || $r['contact_phone'] !== '' ? ['name' => (string)$r['contact_name'], 'phone' => (string)$r['contact_phone']] : null,
        'stages' => array_values(array_filter(array_map('trim', explode(',', (string)$r['stages'])))), 'first_car' => (string)$r['first_car'],
        'photo' => fh_upload_url((string)$r['photo']), 'updated' => fh_iso((string)$r['updated_at'])], $q->fetchAll(PDO::FETCH_ASSOC));
}

function fh_safety_default(): string {
    return "Stand only in the official viewing areas, behind the tape, on the outside of corners and on higher ground.\n"
        . "Never stand on the road or on the inside of a bend. Cars can leave the road at high speed.\n"
        . "Obey the marshals and the police at all times. A whistle or a raised flag means a car is coming.\n"
        . "Keep children close and dogs on a lead. Do not cross the road while the stage is live.\n"
        . "Roads to the stages close before the first car. Arrive early and park only where you are told.\n"
        . "If a car stops or crashes, do not run to it. Tell the nearest marshal and let the rescue crew work.";
}
function fh_safety(PDO $pdo, int $eid): array {
    $q = $pdo->prepare("SELECT * FROM fan_app_safety WHERE event_id = ?"); $q->execute([$eid]);
    $r = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $d = $r ? (json_decode((string)$r['data'], true) ?: []) : [];
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $r && trim((string)$r['instructions']) !== '' ? (string)$r['instructions'] : fh_safety_default()))));
    return ['instructions' => $lines, 'emergency' => array_values($d['emergency'] ?? []), 'medical' => array_values($d['medical'] ?? []),
        'control' => $d['control'] ?? null, 'official' => (bool)$r];
}

function fh_polls(PDO $pdo, int $eid, ?string $voter = null): array {
    $q = $pdo->prepare("SELECT * FROM fan_app_polls WHERE (event_id = ? OR event_id IS NULL) AND status <> 'hidden' ORDER BY status = 'open' DESC, id DESC LIMIT 20");
    $q->execute([$eid]); $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $opts = json_decode((string)$p['options'], true) ?: [];
        $c = $pdo->prepare("SELECT opt, COUNT(*) n FROM fan_app_votes WHERE poll_id = ? GROUP BY opt"); $c->execute([$p['id']]);
        $counts = array_fill(0, count($opts), 0); $total = 0;
        foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $x) if (isset($counts[(int)$x['opt']])) { $counts[(int)$x['opt']] = (int)$x['n']; $total += (int)$x['n']; }
        $mine = null;
        if ($voter) { $m = $pdo->prepare("SELECT opt FROM fan_app_votes WHERE poll_id = ? AND voter = ?"); $m->execute([$p['id'], $voter]); $v = $m->fetchColumn(); $mine = $v === false ? null : (int)$v; }
        $show = (bool)$p['show_results'] || $p['status'] === 'closed';
        $out[] = ['id' => (int)$p['id'], 'kind' => (string)$p['kind'], 'kind_label' => FH_POLL_KINDS[$p['kind']] ?? 'Fan poll', 'question' => (string)$p['question'],
            'open' => $p['status'] === 'open', 'options' => array_values(array_map(fn($o) => is_array($o) ? ['text' => (string)($o['text'] ?? ''), 'image' => (string)($o['image'] ?? '')] : ['text' => (string)$o, 'image' => ''], $opts)),
            'votes' => $show || $mine !== null ? $counts : null, 'total' => $show || $mine !== null ? $total : null, 'mine' => $mine];
    }
    return $out;
}

function fh_photos(PDO $pdo, int $eid, int $limit = 60): array {
    $q = $pdo->prepare("SELECT * FROM fan_app_photos WHERE event_id = ? AND status = 'approved' ORDER BY award <> '' DESC, id DESC LIMIT " . (int)$limit);
    $q->execute([$eid]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'url' => fh_upload_url((string)$r['file']), 'name' => (string)$r['name'],
        'caption' => (string)$r['caption'], 'award' => (string)$r['award'], 'at' => fh_iso((string)$r['created_at'])], $q->fetchAll(PDO::FETCH_ASSOC));
}

function fh_comments(PDO $pdo, int $postId): array {
    $q = $pdo->prepare("SELECT id, name, body, created_at FROM fan_app_comments WHERE post_id = ? AND status = 'approved' ORDER BY id DESC LIMIT 200");
    $q->execute([$postId]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'] ?: 'Fan', 'body' => (string)$r['body'], 'at' => fh_iso((string)$r['created_at'])], $q->fetchAll(PDO::FETCH_ASSOC));
}

// ───────────────────────── Live data from the timing system ─────────────────────────

/** Sections in running order, with the times the first and last car finished each (for the feed). */
function fh_stage_clock(PDO $pdo, int $eid): array {
    $out = [];
    try {
        $q = $pdo->prepare("SELECT s.rally_section_id AS sid, MIN(x.start_time) AS first_start FROM rhl_start_times x JOIN rhl_sections s ON s.id = x.section_id
            JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ? GROUP BY s.rally_section_id"); $q->execute([$eid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['sid']]['first_start'] = (string)$r['first_start'];
        $q = $pdo->prepare("SELECT s.rally_section_id AS sid, MAX(COALESCE(x.ff_time, x.created_at)) AS last_finish FROM rhl_ff_times x JOIN rhl_sections s ON s.id = x.section_id
            JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ? GROUP BY s.rally_section_id"); $q->execute([$eid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['sid']]['last_finish'] = (string)$r['last_finish'];
    } catch (Throwable $e) {}
    return $out;
}

/** Results of the event in the app's shape (the same engine as the results page), computed once per request. */
function fh_results(PDO $pdo, int $eid): array {
    static $memo = [];
    if (isset($memo[$eid])) return $memo[$eid];
    rh_auto_run($pdo, $eid);
    [$sections, $devices, $results] = rh_results_load($pdo, $eid);
    return $memo[$eid] = ['sections' => $sections, 'payload' => fa_results_payload($sections, $devices, $results, 'All')];
}

/**
 * Leader after each stage and each stage's winner, from the overall rows' per-stage times.
 * Returns [sid => ['winner' => crew row, 'leader' => crew row|null]] in running order.
 */
function fh_stage_story(array $payload): array {
    $story = []; $cum = []; $dropped = [];
    $rowsByCar = []; foreach ($payload['overall'] as $r) $rowsByCar[$r['car']] = $r;
    $stages = (array)$payload['stages'];
    foreach ($payload['sections'] as $s) {
        $sid = (string)$s['id']; $st = $stages[$sid] ?? [];
        if (!$st || ($st[0]['pos'] ?? null) !== 1) continue;
        $winner = $st[0];
        // leader = lowest total over every stage so far, among cars with a time on each of them
        foreach ($rowsByCar as $car => $r) {
            if (isset($dropped[$car])) continue;
            $x = ((array)$r['st'])[$sid] ?? null;
            if ($x === null) { $dropped[$car] = true; unset($cum[$car]); continue; }
            $cum[$car] = ($cum[$car] ?? 0) + $x[0] + $x[1];
        }
        $leader = null;
        if ($cum) { asort($cum); $car = array_key_first($cum); $leader = $rowsByCar[$car] + ['total_after' => round($cum[$car], 2)]; }
        $story[$sid] = ['code' => $s['code'], 'name' => $s['name'], 'winner' => $winner, 'leader' => $leader];
    }
    return $story;
}

/** Live feed: starts, finishes, retirements, penalties, stage winners, leader changes and the organisers' posts, newest first. */
function fh_feed(PDO $pdo, int $eid): array {
    $items = [];
    $driver = "(SELECT c.driver_name FROM cars c WHERE c.car_number = x.car_number ORDER BY (c.status = 'active') DESC LIMIT 1)";
    try {
        $q = $pdo->prepare("SELECT x.id, x.car_number, x.start_time AS at, s.section_code, s.section_name, $driver AS driver
            FROM rhl_start_times x JOIN rhl_sections s ON s.id = x.section_id JOIN rally_sections rs ON rs.id = s.rally_section_id
            WHERE rs.event_id = ? ORDER BY x.start_time DESC LIMIT 150"); $q->execute([$eid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $items[] = ['id' => 's' . $r['id'], 'kind' => 'start', 'car' => (string)$r['car_number'], 'driver' => (string)($r['driver'] ?? ''),
            'title' => "#{$r['car_number']} started {$r['section_code']}", 'body' => trim(($r['driver'] ?? '') . ' · ' . $r['section_name'], ' ·'), 'at' => fh_iso((string)$r['at'])];
        $q = $pdo->prepare("SELECT x.id, x.car_number, COALESCE(x.ff_time, x.created_at) AS at, x.elapsed_seconds, x.is_dnf, s.section_code, s.section_name, $driver AS driver
            FROM rhl_ff_times x JOIN rhl_sections s ON s.id = x.section_id JOIN rally_sections rs ON rs.id = s.rally_section_id
            WHERE rs.event_id = ? ORDER BY at DESC LIMIT 150"); $q->execute([$eid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $dnf = !empty($r['is_dnf']); $t = !$dnf && $r['elapsed_seconds'] !== null ? (float)$r['elapsed_seconds'] : null;
            $items[] = ['id' => 'f' . $r['id'], 'kind' => $dnf ? 'retired' : 'finish', 'car' => (string)$r['car_number'], 'driver' => (string)($r['driver'] ?? ''),
                'title' => $dnf ? "#{$r['car_number']} retired on {$r['section_code']}" : "#{$r['car_number']} completed {$r['section_code']}" . ($t !== null ? ' in ' . fh_fmt($t) : ''),
                'body' => trim(($r['driver'] ?? '') . ' · ' . $r['section_name'], ' ·'), 'at' => fh_iso((string)$r['at'])];
        }
    } catch (Throwable $e) { error_log('[fan_hub] feed times: ' . $e->getMessage()); }
    try {
        rh_penalty_schema($pdo); $rules = rh_penalty_rules();
        $q = $pdo->prepare("SELECT p.id, p.car_number, p.rule, p.seconds, p.created_at, rs.section_code FROM rally_penalties p LEFT JOIN rally_sections rs ON rs.id = p.section_id
            WHERE p.event_id = ? AND p.voided_at IS NULL AND p.rule NOT IN ('coc_comp') ORDER BY p.created_at DESC LIMIT 80"); $q->execute([$eid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $label = $rules[$r['rule']]['label'] ?? 'Penalty'; $sec = (float)$r['seconds'];
            $kind = in_array($r['rule'], ['retired', 'dsq', 'max_late'], true) ? 'retired' : 'penalty';
            $items[] = ['id' => 'p' . $r['id'], 'kind' => $kind, 'car' => (string)$r['car_number'], 'driver' => '',
                'title' => $kind === 'retired' ? "#{$r['car_number']}: $label" : "#{$r['car_number']} received a penalty" . ($sec > 0 ? ' of ' . fh_fmt($sec) : ''),
                'body' => trim($label . ($r['section_code'] ? ' · ' . $r['section_code'] : '')), 'at' => fh_iso((string)$r['created_at'])];
        }
    } catch (Throwable $e) { error_log('[fan_hub] feed penalties: ' . $e->getMessage()); }
    try {
        $res = fh_results($pdo, $eid); $clock = fh_stage_clock($pdo, $eid); $prevLeader = null;
        foreach (fh_stage_story($res['payload']) as $sid => $x) {
            $at = fh_iso($clock[(int)$sid]['last_finish'] ?? null);
            $w = $x['winner'];
            $items[] = ['id' => 'w' . $sid, 'kind' => 'winner', 'car' => $w['car'], 'driver' => $w['driver'],
                'title' => "{$x['code']} stage winner: #{$w['car']} {$w['driver']}", 'body' => fh_fmt($w['total']) . ($x['name'] !== '' ? ' · ' . $x['name'] : ''), 'at' => $at];
            $l = $x['leader'];
            if ($l && $l['car'] !== $prevLeader) {
                $items[] = ['id' => 'l' . $sid, 'kind' => 'leader', 'car' => $l['car'], 'driver' => $l['driver'],
                    'title' => ($prevLeader === null ? 'Rally leader' : 'New rally leader') . ": #{$l['car']} {$l['driver']}", 'body' => "After {$x['code']}", 'at' => $at];
                $prevLeader = $l['car'];
            }
        }
    } catch (Throwable $e) { error_log('[fan_hub] feed story: ' . $e->getMessage()); }
    try {   // red flags on a stage (issued and cleared): safety information, shown to every fan
        $q = $pdo->prepare("SELECT f.id, f.stage_name, f.status, COALESCE(f.issued_at, f.incident_time, f.created_at) AS at, COALESCE(f.deactivated_at, f.cleared_at) AS cleared,
                rs.section_code, rs.section_name FROM red_flags f LEFT JOIN rally_sections rs ON rs.id = f.section_id
            WHERE f.event_id = ? AND f.severity = 'red' ORDER BY at DESC LIMIT 40"); $q->execute([$eid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stage = trim((string)($r['section_code'] ?: $r['stage_name']));
            $items[] = ['id' => 'r' . $r['id'], 'kind' => 'redflag', 'car' => '', 'driver' => '', 'title' => 'Red flag' . ($stage !== '' ? " on $stage" : ''),
                'body' => trim((string)$r['section_name']) !== '' ? $r['section_name'] . ' · stage stopped' : 'Stage stopped', 'at' => fh_iso((string)$r['at'])];
            if ($r['cleared']) $items[] = ['id' => 'rc' . $r['id'], 'kind' => 'redflag_off', 'car' => '', 'driver' => '', 'title' => 'Red flag cleared' . ($stage !== '' ? " on $stage" : ''),
                'body' => (string)$r['section_name'], 'at' => fh_iso((string)$r['cleared'])];
        }
    } catch (Throwable $e) {}   // no race-control tables on this server
    try {   // stages cancelled by the organisers (time = when Rally Hub first saw it cancelled)
        fh_schema($pdo);
        $q = $pdo->prepare("SELECT id, section_code, section_name FROM rally_sections WHERE event_id = ? AND status = 'cancelled'"); $q->execute([$eid]);
        $seen = $pdo->prepare("INSERT IGNORE INTO fan_app_seen (event_id, k) VALUES (?, ?)");
        $at = $pdo->prepare("SELECT at FROM fan_app_seen WHERE event_id = ? AND k = ?");
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        // A stage first seen cancelled long after the event's last timing (e.g. when this feature arrived):
        // show it at the event's last activity, not today.
        $last = null;
        if ($rows) {
            $l = $pdo->prepare("SELECT MAX(COALESCE(f.ff_time, f.created_at)) FROM rhl_ff_times f JOIN rhl_sections s ON s.id = f.section_id
                JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?"); $l->execute([$eid]); $last = $l->fetchColumn() ?: null;
        }
        foreach ($rows as $r) {
            $seen->execute([$eid, 'cancel:' . $r['id']]); $at->execute([$eid, 'cancel:' . $r['id']]);
            $when = (string)$at->fetchColumn();
            if ($last && strtotime($when) > strtotime((string)$last) + 12 * 3600) $when = (string)$last;
            $items[] = ['id' => 'c' . $r['id'], 'kind' => 'cancelled', 'car' => '', 'driver' => '',
                'title' => "{$r['section_code']} cancelled", 'body' => (string)$r['section_name'], 'at' => fh_iso($when)];
        }
    } catch (Throwable $e) { error_log('[fan_hub] feed cancelled: ' . $e->getMessage()); }
    foreach (fh_result_changes($pdo, $eid, 40) as $c) $items[] = ['id' => 'a' . $c['id'], 'kind' => 'amended', 'car' => $c['car'], 'driver' => $c['driver'],
        'title' => "#{$c['car']} {$c['stage']} " . ($c['what'] === 'penalty' ? 'penalty changed' : ($c['what'] === 'removed' ? 'time removed' : 'time changed')),
        'body' => trim(($c['driver'] ? $c['driver'] . ' · ' : '') . ($c['before'] !== '' ? $c['before'] . ' → ' : '') . $c['after']), 'at' => $c['at']];
    foreach (fh_posts($pdo, $eid, 40) as $p) $items[] = ['id' => 'o' . $p['id'], 'kind' => 'official', 'post' => $p['id'], 'post_kind' => $p['kind'], 'label' => $p['label'],
        'car' => '', 'driver' => '', 'title' => $p['title'], 'body' => $p['body'], 'at' => $p['at'], 'comments' => $p['comments'], 'comments_on' => $p['comments_on'], 'pinned' => $p['pinned']];
    $items = array_values(array_filter($items, fn($i) => $i['at'] !== null));
    usort($items, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
    return array_slice($items, 0, 250);
}

/**
 * Every crew's situation now, for Follow My Driver: overall position, latest stage time, started / on stage /
 * finished / retired, penalties, next stage, championship position. Keyed by car number.
 */
function fh_crews_live(PDO $pdo, int $eid): array {
    $res = fh_results($pdo, $eid); $p = $res['payload'];
    $sections = $p['sections'];
    $onStage = []; $lastStart = [];
    try {   // started on a stage and not yet finished it
        $q = $pdo->prepare("SELECT x.car_number, s.rally_section_id AS sid, x.start_time, rs.section_code,
                (SELECT 1 FROM rhl_ff_times f WHERE f.section_id = x.section_id AND f.car_number = x.car_number LIMIT 1) AS done
            FROM rhl_start_times x JOIN rhl_sections s ON s.id = x.section_id JOIN rally_sections rs ON rs.id = s.rally_section_id WHERE rs.event_id = ?");
        $q->execute([$eid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $car = trim((string)$r['car_number']);
            if (!isset($lastStart[$car]) || $r['start_time'] > $lastStart[$car]['at']) $lastStart[$car] = ['at' => (string)$r['start_time'], 'code' => (string)$r['section_code'], 'sid' => (int)$r['sid'], 'done' => (bool)$r['done']];
        }
        foreach ($lastStart as $car => $x) if (!$x['done']) $onStage[$car] = $x;
    } catch (Throwable $e) {}
    $itin = [];
    try { foreach (fh_itinerary($pdo, $eid) as $i) if ($i['kind'] === 'stage' || $i['kind'] === 'power') $itin[] = $i; } catch (Throwable $e) {}
    $champ = fh_champ_index($pdo);
    $out = [];
    foreach ($p['overall'] as $r) {
        $car = $r['car']; $st = (array)$r['st'];
        $last = null;
        foreach (array_reverse($sections) as $s) {
            $sid = (string)$s['id'];
            if (isset($st[$sid])) {
                $pos = null; foreach ((array)(((array)$p['stages'])[$sid] ?? []) as $x) if ($x['car'] === $car) { $pos = $x['pos']; break; }
                $last = ['code' => $s['code'], 'name' => $s['name'], 'time' => $st[$sid][0], 'penalty' => $st[$sid][1], 'pos' => $pos];
                break;
            }
        }
        $next = null;
        foreach ($sections as $s) if (!isset($st[(string)$s['id']]) && !isset($onStage[$car])) {
            $when = null; foreach ($itin as $i) if (stripos($i['title'], $s['code']) !== false) { $when = $i['new_time'] ?? $i['starts']; break; }
            $next = ['code' => $s['code'], 'name' => $s['name'], 'at' => $when]; break;
        }
        $state = !empty($r['out']) ? 'retired' : (isset($onStage[$car]) ? 'on_stage' : ($last === null ? 'not_started' : ($next === null ? 'finished' : 'between')));
        $out[$car] = array_intersect_key($r, array_flip(['car', 'driver', 'co_driver', 'nat', 'vehicle', 'team', 'cls', 'cls2'])) + ['pos' => $r['pos'], 'total' => $r['total'], 'gap' => $r['gap'], 'state' => $state,
            'on_stage' => isset($onStage[$car]) ? ['code' => $onStage[$car]['code'], 'since' => fh_iso($onStage[$car]['at'])] : null,
            'last' => $last, 'next' => $state === 'retired' ? null : $next, 'penalties' => $r['penalties'], 'penalty' => $r['penalty'],
            'out_status' => $r['out_status'], 'champ' => $champ[fh_key($r['driver'])] ?? null];
    }
    return $out;
}

function fh_key(string $name): string { return preg_replace('/[^a-z]/', '', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name)); }

/** Drivers' championship position by normalised name (latest season). */
function fh_champ_index(PDO $pdo): array {
    $out = [];
    try {
        fh_schema($pdo);
        $season = (int)$pdo->query("SELECT MAX(season) FROM fan_app_standings")->fetchColumn();
        if (!$season) return [];
        $q = $pdo->prepare("SELECT tbl, pos, name, points FROM fan_app_standings WHERE season = ? ORDER BY pos"); $q->execute([$season]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = fh_key((string)$r['name']);
            if (!isset($out[$k]) || stripos((string)$r['tbl'], 'driver') === 0) $out[$k] = ['season' => $season, 'table' => (string)$r['tbl'], 'pos' => (int)$r['pos'], 'points' => (float)$r['points']];
        }
    } catch (Throwable $e) {}
    return $out;
}

// ───────────────────────── Split times (GPS) ─────────────────────────

/**
 * Split times on one stage, worked out from the trackers' GPS with the same line-crossing method as the
 * flying finish (tracker_timing_lib.php). Splits are lines drawn across the road in the management page.
 * Split time = moment the car crossed the split line - its official start (marshal start, else GPS start).
 */
function fh_splits(PDO $pdo, int $eid, int $sid): array {
    require_once __DIR__ . '/tracker_timing_lib.php';
    $q = $pdo->prepare("SELECT * FROM fan_app_splits WHERE section_id = ? ORDER BY sort_order, id"); $q->execute([$sid]);
    $lines = $q->fetchAll(PDO::FETCH_ASSOC);
    $res = fh_results($pdo, $eid); $p = $res['payload'];
    $rows = (array)(((array)$p['stages'])[(string)$sid] ?? []);
    $sec = null; foreach ($p['sections'] as $s) if ($s['id'] === $sid) $sec = $s;
    $out = ['section' => $sec, 'splits' => array_map(fn($l) => ['id' => (int)$l['id'], 'name' => (string)$l['name']], $lines), 'rows' => [], 'fastest' => [], 'provisional' => true];
    $dev = [];
    foreach ($pdo->query("SELECT id, car_number FROM devices WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $d) $dev[trim((string)$d['car_number'])][] = (int)$d['id'];
    $g = $pdo->prepare("SELECT latitude, longitude, speed, `timestamp` FROM gps_data WHERE device_id = ? AND `timestamp` BETWEEN ? AND ? ORDER BY `timestamp`, id");
    foreach ($rows as $r) {
        $car = $r['car']; $times = array_fill(0, count($lines), null);
        if ($lines && ($r['time'] !== null || ($r['status'] ?? '') === '')) {
            $start = rtl_marshal_start($pdo, $sid, $car);
            if ($start !== null) {
                $until = intdiv($start, 1000) + (int)ceil(($r['time'] ?? 1800) + 60);
                foreach ($dev[$car] ?? [] as $did) {
                    $g->execute([$did, intdiv($start, 1000) - 5, $until]);
                    $pts = array_map(fn($x) => ['lat' => (float)$x['latitude'], 'lng' => (float)$x['longitude'], 'speed' => (float)$x['speed'], 'ms' => (int)$x['timestamp'] * 1000], $g->fetchAll(PDO::FETCH_ASSOC));
                    foreach ($lines as $i => $l) {
                        if ($times[$i] !== null) continue;
                        $a = ['lat' => (float)$l['lat1'], 'lng' => (float)$l['lng1']]; $b = ['lat' => (float)$l['lat2'], 'lng' => (float)$l['lng2']];
                        for ($k = 1; $k < count($pts); $k++) {
                            if ($pts[$k]['ms'] < $start) continue;
                            $t = rtl_segment_cross($pts[$k - 1], $pts[$k], $a, $b, 15.0);
                            if ($t !== null) { $ms = rtl_time_at($pts[$k - 1], $pts[$k], $t); if ($ms > $start) { $times[$i] = round(($ms - $start) / 1000, 1); break; } }
                        }
                    }
                }
            }
        }
        $out['rows'][] = ['car' => $car, 'driver' => $r['driver'], 'co_driver' => $r['co_driver'], 'cls' => $r['cls'], 'pos' => $r['pos'],
            'splits' => $times, 'finish' => $r['total'], 'status' => $r['status']];
    }
    foreach ($lines as $i => $l) {
        $best = null; foreach ($out['rows'] as $r) if ($r['splits'][$i] !== null && ($best === null || $r['splits'][$i] < $best['t'])) $best = ['car' => $r['car'], 'driver' => $r['driver'], 't' => $r['splits'][$i]];
        $out['fastest'][] = $best;
    }
    $fin = null; foreach ($out['rows'] as $r) if ($r['pos'] === 1) $fin = ['car' => $r['car'], 'driver' => $r['driver'], 't' => $r['finish']];
    $out['fastest'][] = $fin;
    return $out;
}

// ───────────────────────── Season: standings, winners, crews, event history ─────────────────────────

/** Every finished event's overall classification, by driver and co-driver (cached 30 min: it is heavy). */
function fh_history(PDO $pdo): array {
    $c = fh_cache_get('history2', 1800);
    if ($c !== null) return json_decode($c, true) ?: [];
    $extras = fh_event_extras($pdo); $out = [];
    $evs = $pdo->query("SELECT id, event_name, event_date, location, status FROM rally_events WHERE event_date IS NOT NULL ORDER BY event_date DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($evs as $ev) {
        if (!empty($extras[(int)$ev['id']]['hide']) || fa_event_state($ev) !== 'finished') continue;
        try {
            [$sections, $devices, $results] = rh_results_load($pdo, (int)$ev['id']);
            $p = fa_results_payload($sections, $devices, $results, 'All');
        } catch (Throwable $e) { continue; }
        $n = count(array_filter($p['overall'], fn($r) => $r['pos'] !== null));
        if (!$n) continue;
        $sw = []; foreach (fh_stage_story($p) as $x) { $c = (string)$x['winner']['car']; $sw[$c] = ($sw[$c] ?? 0) + 1; }
        foreach ($p['overall'] as $r) foreach (['driver' => $r['driver'], 'co_driver' => $r['co_driver']] as $role => $name) {
            if (trim($name) === '') continue;
            $out[fh_key($name)][] = ['event_id' => (int)$ev['id'], 'event' => trim((string)$ev['event_name']), 'date' => substr((string)$ev['event_date'], 0, 10),
                'role' => $role, 'car' => $r['car'], 'vehicle' => $r['vehicle'], 'pos' => $r['pos'], 'of' => $n, 'out' => $r['out'], 'cls' => $r['cls'],
                'stage_wins' => $sw[(string)$r['car']] ?? 0];
        }
    }
    fh_cache_put('history2', json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

function fh_season(PDO $pdo): array {
    $seasons = array_map('intval', $pdo->query("SELECT DISTINCT season FROM fan_app_standings ORDER BY season DESC")->fetchAll(PDO::FETCH_COLUMN));
    $tables = [];
    if ($seasons) {
        $q = $pdo->prepare("SELECT tbl, pos, name, car, points, events, updated_at FROM fan_app_standings WHERE season = ? ORDER BY tbl, pos"); $q->execute([$seasons[0]]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $tables[(string)$r['tbl']][] = ['pos' => (int)$r['pos'], 'name' => (string)$r['name'], 'car' => (string)$r['car'],
            'points' => (float)$r['points'], 'events' => $r['events'] !== null ? (int)$r['events'] : null];
    }
    $order = fn($t) => stripos($t, 'co') === 0 ? 1 : (stripos($t, 'driver') === 0 ? 0 : 2);
    uksort($tables, fn($a, $b) => [$order($a), $a] <=> [$order($b), $b]);
    $winners = array_map(fn($r) => ['year' => (int)$r['year'], 'event' => (string)$r['event_name'], 'driver' => (string)$r['driver'], 'co_driver' => (string)$r['co_driver'], 'car' => (string)$r['car']],
        $pdo->query("SELECT * FROM fan_app_winners ORDER BY year DESC, id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC));
    $crews = array_map(fn($r) => ['name' => (string)$r['name'], 'role' => (string)$r['role'], 'car' => (string)$r['car'], 'photo' => fh_upload_url((string)$r['photo'])],
        $pdo->query("SELECT name, role, car, photo FROM fan_app_crews ORDER BY name")->fetchAll(PDO::FETCH_ASSOC));
    $upd = $pdo->query("SELECT MAX(updated_at) FROM fan_app_standings")->fetchColumn();
    return ['season' => $seasons[0] ?? null, 'updated' => fh_iso($upd ?: null), 'tables' => array_map(fn($k, $v) => ['name' => $k, 'rows' => $v], array_keys($tables), $tables),
        'winners' => $winners, 'crews' => $crews];
}

/** One crew member's profile: the organisers' text and career numbers, plus every event in Rally Hub. */
function fh_crew_profile(PDO $pdo, string $name): array {
    $k = fh_key($name); $prof = null;
    foreach ($pdo->query("SELECT * FROM fan_app_crews")->fetchAll(PDO::FETCH_ASSOC) as $r) if (fh_key((string)$r['name']) === $k) { $prof = $r; break; }
    $hist = fh_history($pdo)[$k] ?? [];
    $done = array_filter($hist, fn($h) => $h['pos'] !== null);
    $auto = ['starts' => count($hist), 'wins' => count(array_filter($done, fn($h) => $h['pos'] === 1)), 'podiums' => count(array_filter($done, fn($h) => $h['pos'] <= 3)),
        'best' => $done ? min(array_column($done, 'pos')) : null, 'stage_wins' => array_sum(array_map(fn($h) => (int)($h['stage_wins'] ?? 0), $hist))];
    $champ = fh_champ_index($pdo)[$k] ?? null;
    return ['name' => $prof ? (string)$prof['name'] : $name, 'role' => (string)($prof['role'] ?? ''), 'nat' => (string)($prof['nat'] ?? ''), 'car' => (string)($prof['car'] ?? ''),
        'team' => (string)($prof['team'] ?? ''), 'bio' => (string)($prof['bio'] ?? ''), 'photo' => fh_upload_url((string)($prof['photo'] ?? '')), 'since' => isset($prof['since']) ? (int)$prof['since'] ?: null : null,
        'career' => ['starts' => $prof['starts'] ?? null, 'wins' => $prof['wins'] ?? null, 'podiums' => $prof['podiums'] ?? null, 'titles' => $prof['titles'] ?? null],
        'in_rally_hub' => $auto, 'history' => array_values($hist), 'champ' => $champ];
}

/**
 * Head to head: every finished event in Rally Hub where both people were classified or started,
 * who finished ahead, and stage wins. Names are matched the same way as the profiles.
 */
function fh_head_to_head(PDO $pdo, string $a, string $b): array {
    $h = fh_history($pdo); $ha = $h[fh_key($a)] ?? []; $hb = $h[fh_key($b)] ?? [];
    $byEv = []; foreach ($hb as $x) $byEv[$x['event_id']] = $x;
    $rows = []; $aw = 0; $bw = 0;
    foreach ($ha as $x) {
        $y = $byEv[$x['event_id']] ?? null;
        if (!$y || $x['car'] === $y['car']) continue;   // same car = same crew, not a duel
        $pa = $x['out'] ? null : $x['pos']; $pb = $y['out'] ? null : $y['pos'];
        $ahead = $pa !== null && ($pb === null || $pa < $pb) ? 'a' : ($pb !== null ? 'b' : null);
        if ($ahead === 'a') $aw++; elseif ($ahead === 'b') $bw++;
        $rows[] = ['event_id' => $x['event_id'], 'event' => $x['event'], 'date' => $x['date'], 'a' => ['car' => $x['car'], 'pos' => $pa, 'stage_wins' => $x['stage_wins'] ?? 0],
            'b' => ['car' => $y['car'], 'pos' => $pb, 'stage_wins' => $y['stage_wins'] ?? 0], 'ahead' => $ahead];
    }
    return ['a' => $a, 'b' => $b, 'events' => $rows, 'a_ahead' => $aw, 'b_ahead' => $bw,
        'a_stage_wins' => array_sum(array_column(array_column($rows, 'a'), 'stage_wins')), 'b_stage_wins' => array_sum(array_column(array_column($rows, 'b'), 'stage_wins'))];
}

// ───────────────────────── Results status and change history ─────────────────────────

/**
 * Where an event's results stand: 'live' (the rally is running), 'provisional' (times can still change),
 * 'official' (the organisers closed the event) or 'amended' (something changed after it was official).
 * Also records every change to a stage time or penalty a crew already had (fan_app_result_log).
 * $payload: fa_results_payload() output for any category.
 */
function fh_result_status(PDO $pdo, array $ev, array $payload): array {
    fh_schema($pdo);
    $eid = (int)$ev['id'];
    $q = $pdo->prepare("SELECT snap, official_at FROM fan_app_result_snap WHERE event_id = ?"); $q->execute([$eid]);
    $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $old = $row ? (json_decode((string)$row['snap'], true) ?: []) : [];
    $officialAt = $row['official_at'] ?? null;
    $codes = []; foreach ($payload['sections'] as $s) $codes[(string)$s['id']] = (string)$s['code'];
    $new = $old; $changes = [];
    foreach ($payload['overall'] as $r) {
        $car = (string)$r['car'];
        foreach ((array)$r['st'] as $sid => $x) {
            $v = [round((float)$x[0], 1), round((float)$x[1], 1)];
            $was = $old[$car][$sid] ?? null;
            if ($was !== null && $was != $v) {
                $what = $was[0] != $v[0] ? 'time' : 'penalty';
                $changes[] = [$car, (string)$r['driver'], $codes[(string)$sid] ?? '', $what,
                    $what === 'time' ? fh_fmt($was[0]) : '+' . fh_fmt($was[1]), $what === 'time' ? fh_fmt($v[0]) : '+' . fh_fmt($v[1])];
            }
            $new[$car][$sid] = $v;
        }
    }
    $final = ($ev['status'] ?? '') === 'completed';
    if ($final && !$officialAt) $officialAt = (string)$pdo->query("SELECT NOW()")->fetchColumn();   // database clock, like the change log
    if ($changes) {
        $ins = $pdo->prepare("INSERT INTO fan_app_result_log (event_id, car, driver, stage, what, before_v, after_v, after_official) VALUES (?,?,?,?,?,?,?,?)");
        foreach ($changes as $c) $ins->execute([$eid, $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $officialAt && $row && $row['official_at'] ? 1 : 0]);
    }
    if (!$row || $changes || $new != $old || ($final && !$row['official_at']))
        $pdo->prepare("INSERT INTO fan_app_result_snap (event_id, snap, official_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE snap = VALUES(snap), official_at = COALESCE(official_at, VALUES(official_at))")
            ->execute([$eid, json_encode($new), $officialAt]);
    if (!$final && $row && $row['official_at']) $pdo->prepare("UPDATE fan_app_result_snap SET official_at = NULL WHERE event_id = ?")->execute([$eid]);   // event reopened
    $state = fa_event_state($ev);
    $amended = $final && (int)$pdo->query("SELECT COUNT(*) FROM fan_app_result_log WHERE event_id = $eid AND after_official = 1")->fetchColumn() > 0;
    $status = $final ? ($amended ? 'amended' : 'official') : (in_array($state, ['live', 'today'], true) ? 'live' : ($state === 'finished' ? 'provisional' : 'upcoming'));
    $label = ['live' => 'Live · provisional', 'provisional' => 'Provisional', 'official' => 'Official', 'amended' => 'Official · amended', 'upcoming' => 'Not started'][$status];
    $note = ['live' => 'Times come in as crews finish and can still change (penalties, checks by the officials).',
        'provisional' => 'Times can still change until the organisers publish the official classification.',
        'official' => 'Official classification published by the organisers.',
        'amended' => 'Official classification, changed after it was published. See the changes below.',
        'upcoming' => ''][$status];
    return ['status' => $status, 'status_label' => $label, 'status_note' => $note, 'official_at' => fh_iso($final ? $officialAt : null), 'changes' => fh_result_changes($pdo, $eid, 30)];
}

/** Latest recorded result changes of an event, newest first. */
function fh_result_changes(PDO $pdo, int $eid, int $limit = 30): array {
    try {
        $q = $pdo->prepare("SELECT * FROM fan_app_result_log WHERE event_id = ? ORDER BY id DESC LIMIT " . (int)$limit); $q->execute([$eid]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'car' => (string)$r['car'], 'driver' => (string)$r['driver'], 'stage' => (string)$r['stage'], 'what' => (string)$r['what'],
            'before' => (string)$r['before_v'], 'after' => (string)$r['after_v'], 'after_official' => (bool)$r['after_official'], 'at' => fh_iso((string)$r['created_at'])], $q->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) { return []; }
}

// ───────────────────────── Alerts ─────────────────────────

/** Phone alert to every fan following the event's news (announcements, schedule, guide changes). */
function fh_notify(PDO $pdo, int $eid, string $title, string $body, string $tag): int {
    require_once __DIR__ . '/results_push_lib.php';
    try { rp_schema($pdo); return rp_send($pdo, $eid, ['title' => $title, 'body' => $body, 'url' => 'https://fan.rally-hub.app/', 'tag' => $tag], 'news'); }
    catch (Throwable $e) { error_log('[fan_hub] notify: ' . $e->getMessage()); return 0; }
}

/** Reminders a little before the podium and the ceremonial start (runs when fans open the app, at most once each). */
function fh_reminders(PDO $pdo, int $eid): void {
    try {
        $q = $pdo->prepare("SELECT id, kind, title, COALESCE(new_time, starts_at) AS at, location FROM fan_app_itinerary
            WHERE event_id = ? AND reminded = 0 AND status NOT IN ('cancelled','completed') AND kind IN ('podium','ceremonial','power')
              AND COALESCE(new_time, starts_at) BETWEEN ? AND ?");
        $now = fh_now(); $q->execute([$eid, $now->format('Y-m-d H:i:s'), (clone $now)->modify('+30 minutes')->format('Y-m-d H:i:s')]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $u = $pdo->prepare("UPDATE fan_app_itinerary SET reminded = 1 WHERE id = ? AND reminded = 0"); $u->execute([$r['id']]);
            if (!$u->rowCount()) continue;
            $mins = max(1, (int)round((strtotime((string)$r['at']) - $now->getTimestamp()) / 60));
            fh_notify($pdo, $eid, ($r['kind'] === 'podium' ? '🏆 ' : '🏁 ') . $r['title'] . " in $mins min", $r['location'] !== '' ? (string)$r['location'] : 'Open Rally Hub for the itinerary.', "rh-it-$eid-{$r['id']}");
        }
    } catch (Throwable $e) { error_log('[fan_hub] reminders: ' . $e->getMessage()); }
}
