<?php
date_default_timezone_set('Africa/Kampala');
/**
 * RallyHub Live — Marshal & Driver Portal
 * Rally Hub | rallyhub.ink
 * Deploy to /var/www/html/rally_hub_live.php
 */
session_start();

// ── Config ────────────────────────────────────────────────────────────────────
require_once __DIR__ . '/rh_db.php';   // DB settings from config/database.php

// ── Database ──────────────────────────────────────────────────────────────────
function db(): PDO {
    static $p = null;
    if (!$p) $p = rh_new_pdo(
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    return $p;
}

// ── Setup Tables ──────────────────────────────────────────────────────────────
function setup(): void {
    db()->exec("
    CREATE TABLE IF NOT EXISTS rhl_sections (
        id INT AUTO_INCREMENT PRIMARY KEY,
        rally_section_id INT DEFAULT NULL,
        event_name VARCHAR(100) DEFAULT '',
        section_code VARCHAR(20) NOT NULL,
        section_name VARCHAR(100) NOT NULL,
        distance_km DECIMAL(5,2) DEFAULT 0,
        min_time_seconds INT DEFAULT 60,
        status ENUM('open','red_flag','closed','completed') DEFAULT 'open',
        leg TINYINT DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_rsid (rally_section_id)
    );
    CREATE TABLE IF NOT EXISTS rhl_active_event (
        id INT DEFAULT 1 PRIMARY KEY,
        event_id INT NOT NULL,
        event_name VARCHAR(100) DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS rhl_marshal_users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        username VARCHAR(50) NOT NULL UNIQUE,
        password_md5 VARCHAR(32) NOT NULL,
        role ENUM('marshal','admin') DEFAULT 'marshal',
        checkpoint_type ENUM('start','flying_finish','admin') DEFAULT 'flying_finish',
        is_active TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS rhl_driver_pins (
        id INT AUTO_INCREMENT PRIMARY KEY,
        car_number VARCHAR(10) NOT NULL UNIQUE,
        driver_name VARCHAR(100) NOT NULL,
        co_driver_name VARCHAR(100) DEFAULT '',
        car_class VARCHAR(50) DEFAULT '',
        pin VARCHAR(8) NOT NULL,
        is_active TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS rhl_start_times (
        id INT AUTO_INCREMENT PRIMARY KEY,
        section_id INT NOT NULL,
        car_number VARCHAR(10) NOT NULL,
        marshal_id INT NOT NULL,
        start_time DATETIME(3) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_cs (car_number, section_id)
    );
    CREATE TABLE IF NOT EXISTS rhl_ff_times (
        id INT AUTO_INCREMENT PRIMARY KEY,
        section_id INT NOT NULL,
        car_number VARCHAR(10) NOT NULL,
        marshal_id INT NOT NULL,
        ff_time DATETIME(3) NOT NULL,
        elapsed_seconds DECIMAL(8,3) DEFAULT NULL,
        is_jump_start TINYINT(1) DEFAULT 0,
        is_dnf TINYINT(1) DEFAULT 0,
        status ENUM('provisional','confirmed','cancelled') DEFAULT 'provisional',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_cs (car_number, section_id)
    );
    CREATE TABLE IF NOT EXISTS rhl_alerts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        alert_type ENUM('jump_start','red_flag','closed','dnf','info') NOT NULL,
        car_number VARCHAR(10) DEFAULT NULL,
        section_id INT DEFAULT NULL,
        message TEXT NOT NULL,
        is_acknowledged TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS rhl_comms (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sender_name VARCHAR(100) DEFAULT 'Race Control',
        message TEXT NOT NULL,
        target ENUM('all','specific') DEFAULT 'all',
        target_car VARCHAR(10) DEFAULT NULL,
        priority ENUM('normal','urgent') DEFAULT 'normal',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    );
    ");
}
try { setup(); } catch (Exception $e) {}

// Seed default admin
try {
    $e = db()->query("SELECT COUNT(*) FROM rhl_marshal_users WHERE username='admin'")->fetchColumn();
    if (!$e) {
        // No published default password: a random one, written to the server error log once.
        require_once __DIR__ . '/rh_passwords.php';
        rh_pw_widen(db(), 'rhl_marshal_users', 'password_md5');
        $first = bin2hex(random_bytes(6));
        db()->prepare("INSERT INTO rhl_marshal_users (name,username,password_md5,role,checkpoint_type) VALUES (?,?,?,?,?)")
            ->execute(['System Admin','admin',rh_pw_hash($first),'admin','admin']);
        error_log("[rally_hub_live] Created marshal-app admin account 'admin' with password: $first (change it in Marshal Management)");
    }
} catch (Exception $e) {}

// ── Event Sync Helpers ────────────────────────────────────────────────────────
function getActiveEventId(): ?int {
    try {
        $r = db()->query("SELECT event_id FROM rhl_active_event WHERE id=1")->fetch();
        return $r ? (int)$r['event_id'] : null;
    } catch (Exception $e) { return null; }
}

function syncSectionsFromEvent(int $eid): int {
    $synced = 0;
    // ── Try rally_sections first ──────────────────────────────────────────────
    try {
        $st = db()->prepare("SELECT e.event_name, rs.* FROM rally_sections rs
            JOIN rally_events e ON e.id=rs.event_id
            WHERE rs.event_id=? AND rs.status!='cancelled'
            ORDER BY rs.day_number, rs.section_code");
        $st->execute([$eid]);
        $rows = $st->fetchAll();
        foreach ($rows as $s) {
            $min_time = !empty($s['expected_time_min']) ? (int)($s['expected_time_min'] * 60) : 60;
            $ename    = $s['event_name'] ?? '';
            $code     = $s['section_code'] ?? ('SS'.($s['id']??$synced+1));
            $name     = $s['section_name'] ?? $code;
            $dist     = $s['distance_km']  ?? 0;
            $leg      = $s['day_number']   ?? 1;
            db()->prepare("INSERT INTO rhl_sections (rally_section_id,event_name,section_code,section_name,distance_km,min_time_seconds,leg)
                VALUES (?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE section_name=VALUES(section_name),distance_km=VALUES(distance_km),
                min_time_seconds=IF(VALUES(min_time_seconds)>60,VALUES(min_time_seconds),min_time_seconds),
                leg=VALUES(leg),event_name=VALUES(event_name),section_code=VALUES(section_code)")
                ->execute([$s['id'],$ename,$code,$name,$dist,$min_time,$leg]);
            $synced++;
        }
    } catch (Exception $e) {}

    // ── Fallback: try event_sections if nothing found in rally_sections ───────
    if ($synced === 0) {
        try {
            // Inspect columns dynamically
            $cols = [];
            foreach (db()->query("DESCRIBE event_sections")->fetchAll() as $c) $cols[] = $c['Field'];
            // Map to known names by best-match
            $fCode = findCol($cols, ['section_code','code','stage_code','ss_code','name']) ?? 'id';
            $fName = findCol($cols, ['section_name','name','stage_name','title','description','section_code']) ?? $fCode;
            $fDist = findCol($cols, ['distance_km','distance','km','length_km','length']) ?? null;
            $fMin  = findCol($cols, ['min_time_seconds','min_time','minimum_time','expected_time_min']) ?? null;
            $fLeg  = findCol($cols, ['day_number','leg','day','stage_day']) ?? null;
            $fStat = findCol($cols, ['status','state']) ?? null;
            $fEvt  = findCol($cols, ['event_id','rally_event_id']) ?? null;

            $where = $fEvt ? "WHERE `$fEvt`=$eid" : '';
            $evRow = db()->query("SELECT event_name FROM rally_events WHERE id=$eid")->fetch();
            $ename = $evRow['event_name'] ?? '';
            $rows  = db()->query("SELECT * FROM event_sections $where ORDER BY id")->fetchAll();
            $n = 1;
            foreach ($rows as $s) {
                if ($fStat && isset($s[$fStat]) && strtolower($s[$fStat])==='cancelled') continue;
                $code = $s[$fCode] ?? 'SS'.$n;
                $name = $s[$fName] ?? $code;
                $dist = $fDist ? ($s[$fDist] ?? 0) : 0;
                $min  = $fMin  ? (strpos($fMin,'min')!==false && $s[$fMin]<=200
                                  ? (int)($s[$fMin]*60) : (int)($s[$fMin]??60)) : 60;
                if ($min < 1) $min = 60;
                $leg  = $fLeg  ? ($s[$fLeg]  ?? 1) : 1;
                db()->prepare("INSERT INTO rhl_sections (rally_section_id,event_name,section_code,section_name,distance_km,min_time_seconds,leg)
                    VALUES (?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE section_name=VALUES(section_name),distance_km=VALUES(distance_km),
                    min_time_seconds=IF(VALUES(min_time_seconds)>60,VALUES(min_time_seconds),min_time_seconds),
                    leg=VALUES(leg),event_name=VALUES(event_name),section_code=VALUES(section_code)")
                    ->execute([$s['id'],$ename,$code,$name,$dist,$min,$leg]);
                $synced++; $n++;
            }
        } catch (Exception $e) {}
    }
    return $synced;
}

function findCol(array $cols, array $candidates): ?string {
    foreach ($candidates as $c) if (in_array($c, $cols)) return $c;
    return null;
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function out(array $d, int $c=200): never {
    http_response_code($c);
    header('Content-Type: application/json');
    echo json_encode($d); exit;
}
function auth(string ...$roles): array {
    if (empty($_SESSION['rhl'])) out(['error'=>'Not authenticated'],401);
    $u = $_SESSION['rhl'];
    if ($roles && !in_array($u['role'],$roles)) out(['error'=>'Forbidden'],403);
    return $u;
}
function fmt(float $sec): string {
    $m = floor($sec/60); $s = $sec - $m*60;
    return sprintf('%d:%06.3f',$m,$s);
}
// Car number as the entry list writes it: a marshal typing "3" for car "03" (or "01" for car "1")
// gets the entry-list number, so the time joins that crew and not a separate "Car 3".
/** Tracker/app record (devices.id) of a car: "3" also finds "03". */
function driverDeviceId(string $car): int {
    $car = strtoupper(trim($car)); if ($car === '') return 0;
    $q = db()->prepare("SELECT id FROM devices WHERE car_number = ? ORDER BY status = 'active' DESC, id DESC LIMIT 1");
    $q->execute([$car]); $id = (int)$q->fetchColumn();
    if (!$id && ctype_digit($car)) {
        $q = db()->prepare("SELECT id FROM devices WHERE car_number REGEXP '^[0-9]+$' AND CAST(car_number AS UNSIGNED) = ? ORDER BY status = 'active' DESC, id DESC LIMIT 1");
        $q->execute([(int)$car]); $id = (int)$q->fetchColumn();
    }
    return $id;
}

function canonCar(string $car): string {
    if ($car === '' || !ctype_digit($car)) return $car;
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (["SELECT car_number FROM cars WHERE status='active'", "SELECT car_number FROM devices WHERE status='active'"] as $q) {
            try { foreach (db()->query($q)->fetchAll(PDO::FETCH_COLUMN) as $n) { $n = strtoupper(trim((string)$n)); if ($n !== '') $map['exact'][$n] = 1; if (ctype_digit($n)) $map['num'][ltrim($n, '0') ?: '0'][$n] = 1; } } catch (Throwable $e) {}
        }
    }
    if (isset($map['exact'][$car])) return $car;
    $c = $map['num'][ltrim($car, '0') ?: '0'] ?? [];
    return count($c) === 1 ? (string)array_key_first($c) : $car;   // only when it is not ambiguous
}
function msnow(): string {
    $t = microtime(true);
    return date('Y-m-d H:i:s.', $t) . substr(sprintf('%06d',(int)(($t-floor($t))*1000000)),0,3);
}

// ── API ───────────────────────────────────────────────────────────────────────
if (isset($_GET['api'])) {
    $act  = $_GET['api'];
    $body = json_decode(file_get_contents('php://input'),true) ?? [];

    // LOGIN
    if ($act==='login') {
        $type = $body['type'] ?? '';
        if ($type==='marshal') {
            $u  = $body['username'] ?? '';
            require_once __DIR__ . '/rh_passwords.php';
            $st = db()->prepare("SELECT * FROM rhl_marshal_users WHERE username=? AND is_active=1");
            $st->execute([$u]);
            $row = $st->fetch();
            // bcrypt; old MD5 hashes are accepted once and upgraded
            if (!$row || !rh_pw_check_and_upgrade(db(), 'rhl_marshal_users', 'password_md5', $row['id'], (string)($body['password'] ?? ''), (string)$row['password_md5']))
                out(['error'=>'Invalid credentials'],401);
            $_SESSION['rhl'] = ['id'=>$row['id'],'name'=>$row['name'],'role'=>$row['role'],
                                'type'=>'marshal','cp'=>$row['checkpoint_type']];
            out(['ok'=>true,'user'=>$_SESSION['rhl']]);
        }
        if ($type==='driver') {
            $car = canonCar(strtoupper(trim($body['car_number']??'')));
            $pin = trim($body['pin']??'');
            $st  = db()->prepare("SELECT * FROM rhl_driver_pins WHERE car_number=? AND pin=? AND is_active=1");
            $st->execute([$car,$pin]);
            $row = $st->fetch();
            if (!$row) out(['error'=>'Invalid car number or PIN'],401);
            $_SESSION['rhl'] = ['id'=>$row['id'],'name'=>$row['driver_name'],'car'=>$row['car_number'],
                                'class'=>$row['car_class'],'co'=>$row['co_driver_name'],'role'=>'driver','type'=>'driver'];
            // the same sign-in lets this car use the COM buttons (driver_alert.php) and the
            // Race Control link (car_api.php: red flag, messages, car-to-car warnings)
            $_SESSION['driver_car'] = $row['car_number'];
            $dv = driverDeviceId($row['car_number']);
            if ($dv) $_SESSION['driver_device'] = $dv; else unset($_SESSION['driver_device']);
            out(['ok'=>true,'user'=>$_SESSION['rhl']]);
        }
        out(['error'=>'Invalid type'],400);
    }

    if ($act==='logout') { session_destroy(); out(['ok'=>true]); }

    // SECTIONS LIST
    if ($act==='sections') {
        auth();
        $eid = getActiveEventId();
        if ($eid) syncSectionsFromEvent($eid);
        $rows = db()->query("SELECT rhs.* FROM rhl_sections rhs WHERE rhs.rally_section_id IN (SELECT id FROM rally_sections WHERE event_id=(SELECT event_id FROM rhl_active_event WHERE id=1)) ORDER BY rhs.leg,rhs.section_code")->fetchAll();
        out(['sections'=>$rows,'event_id'=>$eid]);
    }

    // ADD SECTION (manual fallback — still works if no event set)
    if ($act==='add_section') {
        auth('admin');
        $st = db()->prepare("INSERT INTO rhl_sections (section_code,section_name,distance_km,min_time_seconds,leg) VALUES (?,?,?,?,?)");
        $st->execute([$body['code']??'',$body['name']??'',(float)($body['distance']??0),(int)($body['min_time']??60),(int)($body['leg']??1)]);
        out(['ok'=>true,'id'=>db()->lastInsertId()]);
    }

    // PUBLIC — active event + sections (no auth required)
    if ($act==='public_event') {
        $eid = 0;
        try { $row = db()->query("SELECT event_id,event_name FROM rhl_active_event WHERE id=1")->fetch(); $eid=(int)($row['event_id']??0); $ename=$row['event_name']??''; } catch(Exception $e) {}
        if (!$eid) out(['event'=>null,'sections'=>[]]);
        $secs = db()->query("SELECT rhs.id,rhs.section_code,rhs.section_name,rhs.distance_km,rhs.status,rhs.leg FROM rhl_sections rhs WHERE rhs.rally_section_id IN (SELECT id FROM rally_sections WHERE event_id=(SELECT event_id FROM rhl_active_event WHERE id=1)) ORDER BY rhs.leg,rhs.section_code+0,rhs.section_code")->fetchAll();
        out(['event_id'=>$eid,'event_name'=>$ename,'sections'=>$secs]);
    }

    // ADD EVENT (admin)
    if ($act==='add_event') {
        auth('admin');
        $name   = trim($body['event_name'] ?? '');
        $status = trim($body['status'] ?? 'upcoming');
        if (!$name) out(['error'=>'Missing event_name'], 400);
        if (!in_array($status, ['upcoming','active','completed'])) $status = 'upcoming';
        $st = db()->prepare("INSERT INTO rally_events (event_name, status) VALUES (?, ?)");
        $st->execute([$name, $status]);
        $id = (int)db()->lastInsertId();
        out(['ok'=>true, 'id'=>$id, 'event_name'=>$name, 'status'=>$status]);
    }

    // LIST EVENTS (admin — pick active event)
    if ($act==='list_events') {
        auth('admin');
        $rows = db()->query("SELECT id,event_name,status FROM rally_events
            WHERE status IN ('active','upcoming') ORDER BY id DESC")->fetchAll();
        $cur  = getActiveEventId();
        out(['events'=>$rows,'active_event_id'=>$cur]);
    }

    // SET ACTIVE EVENT (admin)
    if ($act==='set_active_event') {
        auth('admin');
        $eid = (int)($body['event_id']??0);
        if (!$eid) out(['error'=>'Missing event_id'],400);
        $ev = db()->prepare("SELECT id,event_name FROM rally_events WHERE id=?");
        $ev->execute([$eid]); $evRow=$ev->fetch();
        if (!$evRow) out(['error'=>'Event not found'],404);
        db()->prepare("INSERT INTO rhl_active_event (id,event_id,event_name) VALUES (1,?,?)
            ON DUPLICATE KEY UPDATE event_id=VALUES(event_id),event_name=VALUES(event_name)")
            ->execute([$eid,$evRow['event_name']]);
        $count = syncSectionsFromEvent($eid);
        out(['ok'=>true,'event'=>$evRow['event_name'],'sections_synced'=>(int)$count]);
    }

    // RECORD START TIME (start marshal taps)
    if ($act==='record_start') {
        $u = auth('marshal','admin');
        $sid = (int)($body['section_id']??0);
        $car = canonCar(strtoupper(trim($body['car_number']??'')));
        // Paired start (sprints, NCR Art. 51.1.1): a second car leaving at the same signal gets the same start time
        $car2 = canonCar(strtoupper(trim($body['car_number_2']??'')));
        if (!$sid||!$car) out(['error'=>'Missing fields'],400);
        if ($car2 === $car) $car2 = '';
        $now = msnow();
        $ins = db()->prepare("INSERT INTO rhl_start_times (section_id,car_number,marshal_id,start_time) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE start_time=VALUES(start_time),marshal_id=VALUES(marshal_id)");
        $ins->execute([$sid,$car,$u['id'],$now]);
        if ($car2 !== '') $ins->execute([$sid,$car2,$u['id'],$now]);
        // race updates for fans: "SS1 Lane A has started" on the first start of the stage
        require_once __DIR__ . '/rh_whatsapp.php';
        require_once __DIR__ . '/results_push_lib.php';
        rh_reply_then(['ok'=>true,'car'=>$car,'car_2'=>$car2,'start_time'=>$now], function () use ($sid, $car, $car2) {
            try { rp_milestones(db(), (int)$sid, 'start', array_values(array_filter([$car, $car2], 'strlen'))); } catch (Throwable $e) { error_log('race updates: ' . $e->getMessage()); }
        });
    }

    // SET ADMIN START TIME (admin enters scheduled departure time for a car)
    if ($act==='set_admin_start_time') {
        $u   = auth('admin');
        $sid = (int)($body['section_id']??0);
        $car = canonCar(strtoupper(trim($body['car_number']??'')));
        $t   = trim($body['start_time']??''); // e.g. "08:30:00" or full datetime
        if (!$sid||!$car||!$t) out(['error'=>'Missing fields'],400);
        // If only time given (HH:MM:SS), prefix today's date
        if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $t)) {
            $t = date('Y-m-d ').$t.(strlen($t)<=5?':00':'');
        }
        // Pad to include milliseconds
        if (!str_contains($t,'.')) $t .= '.000';
        // Validate format
        $dt = DateTime::createFromFormat('Y-m-d H:i:s.v', $t) ?:
              DateTime::createFromFormat('Y-m-d H:i:s', explode('.',$t)[0]);
        if (!$dt) out(['error'=>'Invalid time format. Use HH:MM:SS or YYYY-MM-DD HH:MM:SS'],400);
        $formatted = $dt->format('Y-m-d H:i:s').'.'.substr(explode('.',$t)[1]??'000',0,3);
        db()->prepare("INSERT INTO rhl_start_times (section_id,car_number,marshal_id,start_time) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE start_time=VALUES(start_time),marshal_id=VALUES(marshal_id)")
            ->execute([$sid,$car,$u['id'],$formatted]);
        out(['ok'=>true,'car'=>$car,'start_time'=>$formatted]);
    }

    // GET ALL REGISTERED CARS (start marshal — to pick who is departing)
    if ($act==='get_all_cars') {
        auth('marshal','admin');
        $sid = (int)($_GET['section_id']??0);
        // Return all active driver pins; if section given, also mark who has already started
        // The official entry list (cars, active) in start order; the driver-PIN list only when there is no entry list
        $rows = [];
        try {
            $q = db()->prepare("
                SELECT c.car_number, c.driver_name, c.co_driver_name, c.class_category AS car_class, st.start_time
                FROM cars c
                LEFT JOIN rhl_start_times st ON st.car_number=c.car_number AND st.section_id=?
                WHERE c.status='active'
                ORDER BY COALESCE(NULLIF(c.seeding_number,0),9999), c.car_number+0, c.car_number");
            $q->execute([$sid ?: 0]); $rows = $q->fetchAll();
        } catch (Throwable $e) {}
        if (!$rows) {
            $q = db()->prepare("
                SELECT dp.car_number, dp.driver_name, dp.co_driver_name, dp.car_class, st.start_time
                FROM rhl_driver_pins dp
                LEFT JOIN rhl_start_times st ON st.car_number=dp.car_number AND st.section_id=?
                WHERE dp.is_active=1
                ORDER BY dp.car_number+0, dp.car_number");
            $q->execute([$sid ?: 0]); $rows = $q->fetchAll();
        }
        out(['cars'=>$rows,'section_id'=>$sid]);
    }

    // GET STARTED CARS for a section (finish marshal — only cars that have a start time)
    if ($act==='get_started_cars') {
        auth('marshal','admin');
        $sid = (int)($_GET['section_id']??0);
        if (!$sid) out(['error'=>'Missing section_id'],400);
        // Cars that have been started but not yet finished
        $rows = db()->prepare("
            SELECT st.car_number, st.start_time,
                   COALESCE(c.driver_name, dp.driver_name) AS driver_name, COALESCE(c.co_driver_name, dp.co_driver_name) AS co_driver_name, COALESCE(c.class_category, dp.car_class) AS car_class,
                   ff.id AS ff_id, ff.elapsed_seconds, ff.is_dnf
            FROM rhl_start_times st
            LEFT JOIN rhl_driver_pins dp ON dp.car_number=st.car_number
            LEFT JOIN cars c ON c.car_number=st.car_number AND c.status='active'
            LEFT JOIN rhl_ff_times ff ON ff.car_number=st.car_number AND ff.section_id=st.section_id
            WHERE st.section_id=?
            ORDER BY st.start_time");
        $rows->execute([$sid]);
        out(['cars'=>$rows->fetchAll(),'section_id'=>$sid]);
    }

    // GET START TIMES for a section (admin/marshal view)
    if ($act==='get_section_starts') {
        auth('admin','marshal');
        $sid = (int)($_GET['section_id']??0);
        if (!$sid) out(['error'=>'Missing section_id'],400);
        $rows = db()->prepare("
            SELECT st.car_number, st.start_time, st.marshal_id,
                   COALESCE(c.driver_name, dp.driver_name) AS driver_name, COALESCE(c.co_driver_name, dp.co_driver_name) AS co_driver_name, COALESCE(c.class_category, dp.car_class) AS car_class
            FROM rhl_start_times st
            LEFT JOIN rhl_driver_pins dp ON dp.car_number=st.car_number
            LEFT JOIN cars c ON c.car_number=st.car_number AND c.status='active'
            WHERE st.section_id=?
            ORDER BY st.start_time");
        $rows->execute([$sid]);
        out(['starts'=>$rows->fetchAll(),'section_id'=>$sid]);
    }

    // RFID passes at a stage finish, for the finish marshal to confirm (last 3 minutes, not yet used)
    if ($act==='rfid_feed') {
        auth('marshal','admin');
        $sid = (int)($_GET['section_id']??0);
        if (!$sid) out(['error'=>'Missing section_id'],400);
        require_once __DIR__ . '/rh_rfid.php'; rfid_schema(db());
        $rd = db()->prepare("SELECT reader_id, label, last_seen, TIMESTAMPDIFF(SECOND, last_seen, NOW()) AS ago FROM rhl_rfid_readers WHERE section_id=?");
        $rd->execute([$sid]); $readers = $rd->fetchAll();
        $q = db()->prepare("SELECT r.id, r.epc, r.car_number, r.read_at, r.rssi, r.hits, r.status,
                   COALESCE(c.driver_name, dp.driver_name) AS driver_name,
                   st.start_time, ff.id AS ff_id
            FROM rhl_rfid_reads r
            LEFT JOIN cars c ON c.car_number=r.car_number AND c.status='active'
            LEFT JOIN rhl_driver_pins dp ON dp.car_number=r.car_number
            LEFT JOIN rhl_start_times st ON st.car_number=r.car_number AND st.section_id=r.section_id
            LEFT JOIN rhl_ff_times ff ON ff.car_number=r.car_number AND ff.section_id=r.section_id
            WHERE r.section_id=? AND r.status IN ('new','unknown') AND r.read_at > ?
            ORDER BY r.read_at DESC LIMIT 10");
        $q->execute([$sid, date('Y-m-d H:i:s', time() - 180)]);   // last 3 minutes, on the same (PHP) clock as the read times
        out(['readers'=>$readers,'passes'=>$q->fetchAll(),'server_time'=>msnow()]);
    }
    if ($act==='rfid_dismiss') {
        auth('marshal','admin');
        require_once __DIR__ . '/rh_rfid.php'; rfid_schema(db());
        db()->prepare("UPDATE rhl_rfid_reads SET status='ignored' WHERE id=? AND status IN ('new','unknown')")->execute([(int)($body['id']??0)]);
        out(['ok'=>true]);
    }

    // RECORD FLYING FINISH
    if ($act==='record_ff') {
        $u   = auth('marshal','admin');
        $sid = (int)($body['section_id']??0);
        $car = canonCar(strtoupper(trim($body['car_number']??'')));
        $dnf = (int)($body['is_dnf']??0);
        if (!$sid||!$car) out(['error'=>'Missing fields'],400);

        $now    = msnow();
        $elapsed= null; $is_jump=0; $jump_msg=null;
        // Confirmed RFID pass: the finish time is the moment the reader saw the car at the line
        $rfidId = (int)($body['rfid_read_id'] ?? 0);
        if ($rfidId && !$dnf) {
            require_once __DIR__ . '/rh_rfid.php'; rfid_schema(db());
            $rq = db()->prepare("SELECT read_at FROM rhl_rfid_reads WHERE id=? AND section_id=? AND car_number=? AND status='new'");
            $rq->execute([$rfidId, $sid, $car]);
            $rt = $rq->fetchColumn();
            if (!$rt) out(['error'=>'That RFID pass is no longer available (already used or dismissed)'],409);
            $now = substr((string)$rt, 0, 23);
        } else $rfidId = 0;

        if (!$dnf) {
            // Check start time
            $st = db()->prepare("SELECT start_time FROM rhl_start_times WHERE car_number=? AND section_id=?");
            $st->execute([$car,$sid]);
            $sr = $st->fetch();
            if ($sr) {
                // Millisecond-precision elapsed time
                $parseMs = function(string $dtStr): float {
                    $parts = explode('.', $dtStr);
                    $ts    = DateTime::createFromFormat('Y-m-d H:i:s', $parts[0]);
                    $ms    = isset($parts[1]) ? (float)('0.'.substr($parts[1],0,6)) : 0.0;
                    return (float)$ts->format('U') + $ms;
                };
                $elapsed = round($parseMs($now) - $parseMs($sr['start_time']), 3);
                $sec = db()->prepare("SELECT section_name,min_time_seconds FROM rhl_sections WHERE id=?");
                $sec->execute([$sid]); $secR = $sec->fetch();
                if ($secR && $elapsed < $secR['min_time_seconds']) {
                    $is_jump = 1;
                    $margin  = $secR['min_time_seconds'] - $elapsed;
                    $jump_msg = "⚠️ JUMP START — Car #{$car} on {$secR['section_name']} | Elapsed: ".fmt($elapsed)." | Min: ".fmt($secR['min_time_seconds'])." | Early by: ".number_format($margin,1)."s";
                    db()->prepare("INSERT INTO rhl_alerts (alert_type,car_number,section_id,message) VALUES ('jump_start',?,?,?)")
                        ->execute([$car,$sid,$jump_msg]);
                }
            }
        } else {
            $sec = db()->prepare("SELECT section_name FROM rhl_sections WHERE id=?");
            $sec->execute([$sid]); $secR=$sec->fetch();
            $dnf_msg = "🔴 DNF — Car #{$car} did not finish ".($secR['section_name']??'SS'.$sid);
            db()->prepare("INSERT INTO rhl_alerts (alert_type,car_number,section_id,message) VALUES ('dnf',?,?,?)")
                ->execute([$car,$sid,$dnf_msg]);
        }

        db()->prepare("INSERT INTO rhl_ff_times (section_id,car_number,marshal_id,ff_time,elapsed_seconds,is_jump_start,is_dnf)
            VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE ff_time=VALUES(ff_time),elapsed_seconds=VALUES(elapsed_seconds),
            is_jump_start=VALUES(is_jump_start),is_dnf=VALUES(is_dnf),marshal_id=VALUES(marshal_id),
            status='provisional',created_at=NOW(3)")
            ->execute([$sid,$car,$u['id'],$now,$elapsed,$is_jump,$dnf]);
        if ($rfidId) {
            $fid = db()->prepare("SELECT id FROM rhl_ff_times WHERE section_id=? AND car_number=?"); $fid->execute([$sid,$car]);
            db()->prepare("UPDATE rhl_rfid_reads SET status='used', ff_id=? WHERE id=?")->execute([(int)$fid->fetchColumn(), $rfidId]);
        }

        $resp = ['ok'=>true,'source'=>$rfidId?'rfid':'marshal','car'=>$car,'ff_time'=>$now,'elapsed'=>$elapsed,
                 'elapsed_fmt'=> $elapsed!==null ? fmt($elapsed) : null,
                 'is_jump_start'=>(bool)$is_jump,'is_dnf'=>(bool)$dnf];
        if ($jump_msg) $resp['alert'] = $jump_msg;
        // Stage time to the crew's WhatsApp, sent after the marshal has the reply
        // (not when the time is below the stage minimum — that is usually a wrong entry, checked first)
        if ($elapsed !== null && !$dnf && !$is_jump) {
            require_once __DIR__ . '/rh_whatsapp.php';
            require_once __DIR__ . '/results_push_lib.php';
            $msgOn = rh_wa_configured() || rh_sms_configured();
            rh_reply_then($resp, function () use ($sid, $car, $elapsed, $msgOn) {
                if ($msgOn) {
                    rh_wa_notify_stage_time(db(), $sid, $car, (float)$elapsed);
                    // total of all the stages and the position, once the car has a time on each one
                    require_once __DIR__ . '/rh_positions.php';
                    rh_pos_after_stage(db(), (int)$sid, (string)$car);
                }
                // phones following this car on the public results page
                try { rp_after_stage(db(), (int)$sid, (string)$car); } catch (Throwable $e) { error_log('results push: ' . $e->getMessage()); }
                // race updates for fans: stage started / complete, Loop complete, provisional results
                try { rp_milestones(db(), (int)$sid, 'finish'); } catch (Throwable $e) { error_log('race updates: ' . $e->getMessage()); }
            });
        }
        // a DNF also counts towards "stage complete"
        require_once __DIR__ . '/rh_whatsapp.php';
        require_once __DIR__ . '/results_push_lib.php';
        rh_reply_then($resp, function () use ($sid) {
            try { rp_milestones(db(), (int)$sid, 'finish'); } catch (Throwable $e) { error_log('race updates: ' . $e->getMessage()); }
        });
    }

    // GET ALERTS (marshals)
    if ($act==='alerts') {
        auth('marshal','admin');
        $since = (int)($_GET['since']??0);
        $st = db()->prepare("SELECT a.*,s.section_name FROM rhl_alerts a
            LEFT JOIN rhl_sections s ON s.id=a.section_id
            WHERE a.id>? ORDER BY a.created_at DESC LIMIT 30");
        $st->execute([$since]);
        out(['alerts'=>$st->fetchAll()]);
    }

    // ACK ALERT
    if ($act==='ack_alert') {
        auth('marshal','admin');
        db()->prepare("UPDATE rhl_alerts SET is_acknowledged=1 WHERE id=?")->execute([(int)($body['id']??0)]);
        out(['ok'=>true]);
    }

    // UPDATE SECTION STATUS
    if ($act==='set_section_status') {
        $u = auth('marshal','admin');
        $sid    = (int)($body['id']??0);
        $status = $body['status']??'';
        if (!in_array($status,['open','red_flag','closed','completed'])) out(['error'=>'Bad status'],400);
        db()->prepare("UPDATE rhl_sections SET status=? WHERE id=?")->execute([$status,$sid]);
        $sec = db()->prepare("SELECT section_name FROM rhl_sections WHERE id=?");
        $sec->execute([$sid]); $secR=$sec->fetch();
        $icons = ['red_flag'=>'🚩 RED FLAG','closed'=>'🔴 SECTION CLOSED','open'=>'🟢 SECTION OPEN','completed'=>'✅ SECTION COMPLETE'];
        $msg   = ($icons[$status]??strtoupper($status)).' — '.($secR['section_name']??'Section '.$sid).' (by '.$u['name'].')';
        $atype = in_array($status,['red_flag','closed']) ? $status : 'info';
        db()->prepare("INSERT INTO rhl_alerts (alert_type,section_id,message) VALUES (?,?,?)")->execute([$atype,$sid,$msg]);
        out(['ok'=>true]);
    }

    // DRIVER RESULTS
    if ($act==='driver_results') {
        $u   = auth('driver');
        $car = $u['car'];
        $st  = db()->prepare("SELECT f.*,s.section_code,s.section_name,s.status as sec_status,s.distance_km,s.min_time_seconds
            FROM rhl_ff_times f JOIN rhl_sections s ON s.id=f.section_id
            WHERE f.car_number=? ORDER BY s.section_code");
        $st->execute([$car]);
        out(['results'=>$st->fetchAll(),'car'=>$car]);
    }

    // DRIVER LATEST (flash polling)
    if ($act==='driver_latest') {
        $u     = auth('driver');
        $car   = $u['car'];
        $since = (int)($_GET['since']??0);
        $st    = db()->prepare("SELECT f.*,s.section_code,s.section_name FROM rhl_ff_times f
            JOIN rhl_sections s ON s.id=f.section_id
            WHERE f.car_number=? AND f.id>? ORDER BY f.id DESC LIMIT 1");
        $st->execute([$car,$since]);
        out(['result'=>$st->fetch()?:null]);
    }

    // ALL SECTION STATUSES (driver view)
    if ($act==='all_sections') {
        auth();
        $eid = getActiveEventId();
        if ($eid) syncSectionsFromEvent($eid);
        $rows = db()->query("SELECT id,section_code,section_name,status,distance_km,leg FROM rhl_sections ORDER BY leg,section_code")->fetchAll();
        out(['sections'=>$rows]);
    }

    // COMMS (driver)
    if ($act==='comms') {
        $u    = auth('driver');
        $car  = $u['car'];
        $since= (int)($_GET['since']??0);
        $st   = db()->prepare("SELECT * FROM rhl_comms WHERE id>? AND (target='all' OR (target='specific' AND target_car=?))
            ORDER BY created_at DESC LIMIT 20");
        $st->execute([$since,$car]);
        $rc = [];
        try {
            $dv = (int)($_SESSION['driver_device'] ?? 0) ?: driverDeviceId($car);
            if ($dv) {
                $q = db()->prepare("SELECT id, message, sent_at AS created_at, response FROM fia_messages
                                    WHERE device_id = ? AND direction = 'rc_to_car' AND sent_at >= NOW() - INTERVAL 12 HOUR ORDER BY id DESC LIMIT 20");
                $q->execute([$dv]); $rc = $q->fetchAll();
            }
        } catch (Throwable $e) {}
        out(['comms'=>$st->fetchAll(),'rc'=>$rc,'device_id'=>$dv ?? 0]);
    }

    // SEND COMM (admin/marshal) — from a signed-in DRIVER (RallyHubLive app COM box) it goes to
    // Race Control instead: SOS / DANGER / OVERTAKE / OK become dashboard alerts, other text a message.
    if ($act==='send_comm') {
        $u = auth();
        if (($u['role'] ?? '') === 'driver') {
            require_once __DIR__ . '/rh_driver_alert_lib.php';
            error_log('[send_comm from car ' . $u['car'] . '] ' . substr(json_encode($body, JSON_UNESCAPED_UNICODE), 0, 500));   // what the app sent
            $text = trim((string)($body['message'] ?? $body['text'] ?? ''));
            $type = rh_alert_type_from((string)($body['type'] ?? $body['alert_type'] ?? $body['button'] ?? ''), $text);
            if ($type === null) { if ($text === '') out(['error'=>'Empty message'],400); $type = 'message'; }
            $dv = (int)($_SESSION['driver_device'] ?? 0) ?: driverDeviceId((string)$u['car']);
            if (!$dv) out(['error'=>'Car #'.$u['car'].' is not on the tracking list — call Race Control'],404);
            $la = $body['lat'] ?? $body['latitude'] ?? null; $lo = $body['lng'] ?? $body['lon'] ?? $body['longitude'] ?? null;
            try { $r = rh_driver_alert(db(), $dv, $type, $la !== null ? (float)$la : null, $lo !== null ? (float)$lo : null, $text); }
            catch (Throwable $e) { error_log('send_comm driver alert: '.$e->getMessage()); out(['error'=>'Not saved — call Race Control'],500); }
            out(['ok'=>true] + $r);
        }
        if (!in_array($u['role'] ?? '', ['admin','marshal'], true)) out(['error'=>'Forbidden'],403);
        db()->prepare("INSERT INTO rhl_comms (sender_name,message,target,target_car,priority) VALUES (?,?,?,?,?)")
            ->execute([$u['name'],$body['message']??'',$body['target']??'all',$body['target_car']??null,$body['priority']??'normal']);
        out(['ok'=>true]);
    }

    // GENERATE DRIVER PINS (admin)
    if ($act==='generate_pins') {
        auth('admin');
        $results = [];
        foreach ($body['drivers']??[] as $d) {
            $pin = str_pad(rand(1000,9999),4,'0',STR_PAD_LEFT);
            $car = strtoupper(trim($d['car_number']??''));
            if (!$car) continue;
            db()->prepare("INSERT INTO rhl_driver_pins (car_number,driver_name,co_driver_name,car_class,pin)
                VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE pin=VALUES(pin),driver_name=VALUES(driver_name),
                co_driver_name=VALUES(co_driver_name),car_class=VALUES(car_class),is_active=1")
                ->execute([$car,$d['driver_name']??'',$d['co_driver']??'',$d['class']??'',$pin]);
            $results[] = ['car'=>$car,'driver'=>$d['driver_name']??'','co'=>$d['co_driver']??'','class'=>$d['class']??'','pin'=>$pin];
        }
        out(['ok'=>true,'logins'=>$results]);
    }

    // LIST PINS (admin)
    if ($act==='list_pins') {
        auth('admin');
        $rows = db()->query("SELECT car_number,driver_name,co_driver_name,car_class,pin,is_active FROM rhl_driver_pins ORDER BY CAST(car_number AS UNSIGNED)")->fetchAll();
        out(['pins'=>$rows]);
    }

    // RECENT FF TIMES (marshal board)
    if ($act==='recent_times') {
        auth('marshal','admin');
        $sid   = (int)($_GET['section_id']??0);
        $where = $sid ? "AND f.section_id=$sid" : '';
        $rows  = db()->query("SELECT f.car_number,f.ff_time,f.elapsed_seconds,f.is_jump_start,f.is_dnf,
            f.status,f.created_at,s.section_name,s.section_code,m.name as marshal_name
            FROM rhl_ff_times f JOIN rhl_sections s ON s.id=f.section_id
            JOIN rhl_marshal_users m ON m.id=f.marshal_id WHERE 1 $where
            ORDER BY f.created_at DESC LIMIT 30")->fetchAll();
        out(['times'=>$rows]);
    }

    // ADD MARSHAL (admin)
    if ($act==='add_marshal') {
        auth('admin');
        require_once __DIR__ . '/rh_passwords.php';
        if (strlen((string)($body['password'] ?? '')) < 4) out(['error'=>'Password of at least 4 characters required'],400);   // no default password
        rh_pw_widen(db(), 'rhl_marshal_users', 'password_md5');
        $pw = rh_pw_hash((string)$body['password']);
        db()->prepare("INSERT INTO rhl_marshal_users (name,username,password_md5,role,checkpoint_type) VALUES (?,?,?,?,?)")
            ->execute([$body['name']??'',$body['username']??'',$pw,$body['role']??'marshal',$body['cp']??'flying_finish']);
        out(['ok'=>true]);
    }

    // LIST MARSHALS (admin)
    if ($act==='list_marshals') {
        auth('admin');
        $rows = db()->query("SELECT id,name,username,role,checkpoint_type,is_active FROM rhl_marshal_users ORDER BY name")->fetchAll();
        out(['marshals'=>$rows]);
    }

    out(['error'=>'Unknown endpoint'],404);
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
<title>RallyHub Live</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root {
  --bg:       #F0EDE6;
  --bg2:      #FFFFFF;
  --bg3:      #F7F4EF;
  --border:   rgba(0,0,0,.10);
  --fg:       #1A1D23;
  --fg2:      #6B7280;
  --gold:     #D9831E;
  --green:    #1E9E5A;
  --amber:    #E08A00;
  --red:      #D7263D;
  --blue:     #1E88E5;
  --radius:   10px;
  color-scheme: light;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{background:var(--bg);color:var(--fg);font-family:'Barlow',system-ui,sans-serif;min-height:100vh;
     padding-bottom:env(safe-area-inset-bottom,0px);overscroll-behavior:none}
#app{max-width:600px;margin:0 auto;padding:0 0 60px}

/* ── NAV ── */
.nav{position:sticky;top:0;z-index:50;background:var(--bg2);border-bottom:1px solid var(--border);box-shadow:0 1px 8px rgba(0,0,0,.05);
     padding:12px 16px;display:flex;align-items:center;gap:10px}
.nav-logo{display:flex;align-items:center}
.nav-logo img{height:30px;width:auto;display:block}
.nav-role{margin-left:auto;font-size:.75rem;color:var(--fg2);background:var(--bg3);
          padding:3px 10px;border-radius:20px}
.cb-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.cb-btn{border:0;border-radius:14px;padding:20px 8px;color:#fff;font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.35rem;letter-spacing:.06em;display:flex;flex-direction:column;align-items:center;gap:4px;cursor:pointer}
.cb-btn b{font-size:1.9rem;line-height:1}
.cb-btn:active{transform:scale(.97)}
.cb-overtake{background:#1565C0}.cb-sos{background:#C62828}.cb-danger{background:#F57F17}.cb-ok{background:#2E7D32}
.cb-status{font-size:.85rem;margin-top:10px;color:var(--fg2)}
.cb-status.ok{color:var(--green)}.cb-status.err{color:#C62828;font-weight:700}
.cb-gps{font-size:.75rem;margin-top:4px;color:var(--fg2)}
.nav-logout{background:none;border:1px solid var(--border);color:var(--fg2);
            padding:4px 10px;border-radius:6px;font-size:.75rem;cursor:pointer}
.nav-logout:hover{color:var(--fg);border-color:var(--fg2)}

/* ── PUBLIC EVENT PANEL ── */
#public-event-panel{width:100%;max-width:420px;margin:0 auto 8px}
.pub-event-name{font-size:1rem;font-weight:800;color:var(--gold);text-align:center;letter-spacing:1px;margin-bottom:12px}
.pub-leg-label{font-size:.68rem;font-weight:700;color:var(--fg2);letter-spacing:2px;text-transform:uppercase;margin:10px 0 5px;padding-left:2px}
.pub-stage-row{display:flex;align-items:center;gap:8px;padding:8px 10px;background:var(--bg3);border-radius:7px;margin-bottom:5px;border:1px solid var(--border)}
.pub-stage-code{font-size:.85rem;font-weight:800;color:var(--gold);font-family:monospace;min-width:60px}
.pub-stage-name{font-size:.8rem;color:var(--fg);flex:1;line-height:1.2}
.pub-stage-dist{font-size:.75rem;color:var(--fg2);white-space:nowrap}
.pub-stage-status{font-size:.65rem;font-weight:700;padding:2px 7px;border-radius:4px;white-space:nowrap}
.pub-s-open{background:#E8F5EE;color:var(--green)}
.pub-s-red_flag{background:#FDECEA;color:var(--red)}
.pub-s-closed{background:#F3F4F6;color:var(--fg2)}
.pub-s-completed{background:#FEF3E2;color:var(--gold)}

/* ── LOGIN ── */
#login-screen{padding:40px 20px;display:flex;flex-direction:column;align-items:center;gap:24px;min-height:100vh}
.login-logo{text-align:center}
.login-logo h1{font-size:2rem;color:var(--gold);font-weight:800;letter-spacing:2px}
.login-logo p{color:var(--fg2);font-size:.85rem;margin-top:4px}
.tab-row{display:flex;gap:0;background:var(--bg3);border-radius:var(--radius);padding:3px;width:100%;max-width:340px}
.tab-btn{flex:1;padding:9px;border:none;background:transparent;color:var(--fg2);border-radius:7px;
         font-size:.9rem;cursor:pointer;transition:.15s}
.tab-btn.active{background:var(--gold);color:#fff;font-weight:700}
.login-card{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);box-shadow:0 1px 8px rgba(0,0,0,.05);
            padding:24px;width:100%;max-width:340px;display:flex;flex-direction:column;gap:14px}
.login-card h2{font-size:1rem;color:var(--gold);font-weight:600}
.form-group{display:flex;flex-direction:column;gap:5px}
.form-group label{font-size:.8rem;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px}
.form-group input,.form-group select{background:var(--bg3);border:1px solid var(--border);color:var(--fg);
  padding:11px 14px;border-radius:7px;font-size:1rem;outline:none;width:100%}
.form-group input:focus,.form-group select:focus{border-color:var(--gold)}
.btn{padding:12px 20px;border:none;border-radius:var(--radius);font-size:1rem;font-weight:600;
     cursor:pointer;width:100%;transition:.15s}
.btn-gold{background:var(--gold);color:#fff}
.btn-gold:hover{background:#b8691a}
.btn-red{background:var(--red);color:#fff}
.btn-red:hover{background:#b91c2e}
.btn-green{background:var(--green);color:#fff}
.btn-green:hover{background:#178a4d}
.btn-blue{background:var(--blue);color:#fff}
.btn-blue:hover{background:#1565C0}
.btn-outline{background:transparent;border:1px solid var(--border);color:var(--fg)}
.btn-outline:hover{border-color:var(--fg2)}
.btn-sm{padding:7px 14px;font-size:.85rem}
.err-msg{color:var(--red);font-size:.85rem;text-align:center;min-height:1.2em}

/* ── ALERTS BANNER ── */
#alert-banner{display:none;position:sticky;top:57px;z-index:40;background:var(--red);color:#fff;
  padding:0;max-height:200px;overflow-y:auto}
.alert-item{display:flex;align-items:center;gap:10px;padding:10px 16px;border-bottom:1px solid rgba(255,255,255,.2)}
.alert-item:last-child{border-bottom:none}
.alert-msg{flex:1;font-size:.85rem;font-weight:600}
.alert-ack{background:rgba(255,255,255,.2);border:none;color:#fff;padding:3px 10px;
           border-radius:5px;cursor:pointer;font-size:.75rem;white-space:nowrap}

/* ── SECTIONS ── */
.section-wrap{padding:16px}
.section-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px}
.section-header h3{font-size:1rem;font-weight:600}
.card{background:var(--bg2);border:1px solid var(--border);border-radius:var(--radius);
      padding:16px;margin-bottom:12px}
.card-title{font-size:.8rem;color:var(--gold);text-transform:uppercase;letter-spacing:1px;
            font-weight:600;margin-bottom:12px}

/* ── MARSHAL DASHBOARD ── */
.action-row{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px}
.action-row.three{grid-template-columns:1fr 1fr 1fr}
.select-full{background:var(--bg3);border:1px solid var(--border);color:var(--fg);
  padding:11px 14px;border-radius:7px;font-size:.95rem;outline:none;width:100%;margin-bottom:10px}
.select-full:focus{border-color:var(--gold)}
.car-input{background:var(--bg3);border:2px solid var(--border);color:var(--fg);
  padding:14px;border-radius:7px;font-size:1.3rem;font-weight:700;outline:none;width:100%;
  text-align:center;letter-spacing:3px;text-transform:uppercase;margin-bottom:10px}
.car-input:focus{border-color:var(--gold)}
.timer-display{text-align:center;font-size:2rem;font-weight:700;font-variant-numeric:tabular-nums;
               color:var(--gold);padding:10px;letter-spacing:2px;background:var(--bg3);
               border-radius:7px;margin-bottom:10px}
.times-table{width:100%;border-collapse:collapse;font-size:.82rem}
.times-table th{background:var(--bg3);color:var(--fg2);text-transform:uppercase;font-size:.7rem;
                letter-spacing:.5px;padding:7px 8px;text-align:left;border-bottom:1px solid var(--border)}
.times-table td{padding:8px;border-bottom:1px solid var(--border)}
.times-table tr:last-child td{border:none}
.times-table tr.jump{background:#FDECEA}
.times-table tr.dnf{background:#FFF8E1}
.badge{display:inline-block;padding:2px 8px;border-radius:20px;font-size:.7rem;font-weight:700}
.badge-jump{background:var(--red);color:#fff}
.badge-dnf{background:var(--amber);color:#fff}
.badge-ok{background:var(--green);color:#fff}

/* ── SECTION STATUS BUTTONS ── */
.status-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.status-sec{background:var(--bg3);border:1px solid var(--border);border-radius:7px;
            padding:10px 12px;cursor:pointer;transition:.15s}
.status-sec:hover{border-color:var(--gold)}
.status-sec .ss-code{font-weight:700;font-size:.9rem}
.status-sec .ss-name{font-size:.75rem;color:var(--fg2);margin-top:2px}
.status-sec .ss-badge{margin-top:6px;display:inline-block;padding:2px 10px;
                       border-radius:20px;font-size:.7rem;font-weight:700}
.ss-open{background:#E8F5EE;color:var(--green);border-color:#b7e2c8!important}
.ss-red_flag{background:#FFF8E1;color:#B7791F;border-color:#F2C94C!important}
.ss-closed{background:#FDECEA;color:var(--red);border-color:#f5c2c0!important}
.ss-completed{background:#E3F2FD;color:var(--blue);border-color:#BBDEFB!important}
.status-badge-open{background:var(--green);color:#fff}
.status-badge-red_flag{background:var(--amber);color:#fff}
.status-badge-closed{background:var(--red);color:#fff}
.status-badge-completed{background:var(--blue);color:#fff}

/* ── DRIVER DASHBOARD ── */
.results-table{width:100%;border-collapse:collapse;font-size:.82rem}
.results-table th{background:var(--bg3);color:var(--fg2);text-transform:uppercase;font-size:.7rem;
                   letter-spacing:.5px;padding:8px;text-align:left;border-bottom:1px solid var(--border)}
.results-table td{padding:9px 8px;border-bottom:1px solid var(--border)}
.results-table tr:last-child td{border:none}
.results-table .time-cell{font-weight:700;font-variant-numeric:tabular-nums;color:var(--gold)}
.comm-item{padding:10px 0;border-bottom:1px solid var(--border);font-size:.88rem}
.comm-item:last-child{border:none}
.comm-urgent{color:var(--red);font-weight:700}
.comm-sender{font-size:.72rem;color:var(--fg2);margin-bottom:3px}
.comm-time{font-size:.7rem;color:var(--fg2);float:right}
.empty-state{text-align:center;padding:30px;color:var(--fg2);font-size:.85rem}

/* ── FLASH OVERLAY ── */
#flash-overlay{display:none;position:fixed;inset:0;z-index:999;background:rgba(240,237,230,.97);
               flex-direction:column;align-items:center;justify-content:center;gap:16px}
#flash-overlay.show{display:flex;animation:flashIn .3s ease}
@keyframes flashIn{from{opacity:0;transform:scale(.92)}to{opacity:1;transform:scale(1)}}
.flash-label{font-size:.85rem;color:var(--fg2);letter-spacing:3px;text-transform:uppercase}
.flash-section{font-size:1.4rem;font-weight:800;color:var(--gold)}
.flash-time{font-size:4rem;font-weight:900;font-variant-numeric:tabular-nums;
            color:var(--fg);letter-spacing:2px;line-height:1}
.flash-ms{font-size:2rem;color:var(--fg2)}
.flash-status{font-size:1rem;padding:6px 20px;border-radius:20px;font-weight:700}
.flash-status.ok{background:var(--green);color:#fff}
.flash-status.jump{background:var(--red);color:#fff}
.flash-status.dnf{background:var(--amber);color:#fff}

/* ── ADMIN PANEL ── */
.admin-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:16px}
.admin-tab{padding:7px 14px;border-radius:7px;border:1px solid var(--border);background:transparent;
           color:var(--fg2);font-size:.82rem;cursor:pointer}
.admin-tab.active{background:var(--gold);color:#fff;border-color:var(--gold);font-weight:700}
.pins-table{width:100%;border-collapse:collapse;font-size:.82rem}
.pins-table th{background:var(--bg3);color:var(--fg2);padding:7px 8px;text-align:left;
               border-bottom:1px solid var(--border);font-size:.7rem;letter-spacing:.5px;text-transform:uppercase}
.pins-table td{padding:8px;border-bottom:1px solid var(--border)}
.pin-code{font-weight:700;font-size:1rem;color:var(--gold);font-variant-numeric:tabular-nums;letter-spacing:2px}
textarea{background:var(--bg3);border:1px solid var(--border);color:var(--fg);
         padding:10px;border-radius:7px;width:100%;font-size:.85rem;font-family:monospace;
         resize:vertical;outline:none}
textarea:focus{border-color:var(--gold)}
.hint{font-size:.75rem;color:var(--fg2);margin-top:4px}

/* ── BOTTOM NAV (driver) ── */
.bottom-nav{position:fixed;bottom:0;left:0;right:0;background:var(--bg2);
            border-top:1px solid var(--border);display:none;
            padding:8px 0 calc(8px + env(safe-area-inset-bottom,0px))}
.bottom-nav.show{display:flex}
.bnav-items{display:flex;width:100%;max-width:600px;margin:0 auto}
.bnav-btn{flex:1;display:flex;flex-direction:column;align-items:center;gap:3px;
          background:none;border:none;color:var(--fg2);padding:6px;cursor:pointer;font-size:.7rem}
.bnav-btn.active{color:var(--gold)}
.bnav-icon{font-size:1.3rem}

/* ── MARSHAL TABS ── */
.marshal-tabs{display:flex;gap:0;background:var(--bg3);border-radius:var(--radius);
              padding:3px;margin:12px 16px 0}
.mtab{flex:1;padding:8px;border:none;background:transparent;color:var(--fg2);
      border-radius:7px;font-size:.82rem;cursor:pointer;text-align:center}
.mtab.active{background:var(--gold);color:#fff;font-weight:700}
.section-wrap.hidden,.card.hidden,#panel-driver-results.hidden,
#panel-comms.hidden,#panel-sections.hidden,#admin-manage.hidden{display:none!important}
.sep{height:1px;background:var(--border);margin:12px 0}
.info-row{display:flex;justify-content:space-between;font-size:.82rem;padding:4px 0}
.info-label{color:var(--fg2)}
.info-val{font-weight:600;color:var(--gold)}
.pulse{animation:pulse 1.5s ease-in-out infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.5}}
</style>
</head>
<body>
<div id="app">

  <!-- ── LOGIN ── -->
  <div id="login-screen">
    <div class="login-logo">
      <img src="uploads/rallyhublogo.png" alt="Rally Hub" style="height:72px;width:auto">
      <p>Marshal & Driver Live Portal</p>
    </div>

    <!-- Public event + stages panel -->
    <div id="public-event-panel" style="display:none">
      <div class="pub-event-name" id="pub-event-name"></div>
      <div id="pub-stages-list"></div>
    </div>
    <div class="tab-row">
      <button class="tab-btn active" onclick="switchLoginTab('marshal')">🎯 Marshal</button>
      <button class="tab-btn" onclick="switchLoginTab('driver')">🏎️ Driver</button>
    </div>

    <!-- Marshal login -->
    <div class="login-card" id="form-marshal">
      <h2>Marshal Login</h2>
      <div class="form-group">
        <label>Username</label>
        <input type="text" id="m-user" placeholder="username" autocomplete="username">
      </div>
      <div class="form-group">
        <label>Password</label>
        <input type="password" id="m-pass" placeholder="••••••••">
      </div>
      <button class="btn btn-gold" onclick="loginMarshal()">Login as Marshal</button>
      <div class="err-msg" id="m-err"></div>
    </div>

    <!-- Driver login -->
    <div class="login-card" id="form-driver" style="display:none">
      <h2>Driver Login</h2>
      <p style="font-size:.8rem;color:var(--fg2);margin-bottom:4px">Use your temporary PIN issued before the event</p>
      <div class="form-group">
        <label>Car Number</label>
        <input type="text" id="d-car" placeholder="e.g. 5" inputmode="numeric" style="font-size:1.3rem;text-align:center;font-weight:700;letter-spacing:3px">
      </div>
      <div class="form-group">
        <label>PIN</label>
        <input type="password" id="d-pin" placeholder="4-digit PIN" inputmode="numeric" maxlength="4"
               style="font-size:1.5rem;text-align:center;letter-spacing:6px">
      </div>
      <button class="btn btn-gold" onclick="loginDriver()">Login as Driver</button>
      <div class="err-msg" id="d-err"></div>
    </div>
  </div>

  <!-- ── MAIN APP (hidden until login) ── -->
  <div id="main-app" style="display:none">

    <!-- Nav -->
    <div class="nav">
      <span class="nav-logo"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></span>
      <span class="nav-role" id="nav-role-label"></span>
      <button class="nav-logout" onclick="logout()">Logout</button>
    </div>

    <!-- Alert banner (marshal) -->
    <div id="alert-banner"></div>

    <!-- ══ MARSHAL VIEW ══ -->
    <div id="view-marshal" style="display:none">
      <div class="marshal-tabs">
        <button class="mtab active" onclick="marshalTab('time')">⏱ Time Entry</button>
        <button class="mtab" onclick="marshalTab('sections')">📋 Sections</button>
        <button class="mtab" onclick="marshalTab('board')">📊 Board</button>
        <button class="mtab" id="admin-tab-btn" style="display:none" onclick="marshalTab('admin')">⚙️ Admin</button>
      </div>

      <!-- TIME ENTRY TAB -->
      <div class="section-wrap" id="tab-time">

        <!-- START MARSHAL CARD -->
        <div class="card" id="card-start-marshal" style="display:none">
          <div class="card-title" style="color:var(--blue)">🚦 Start Marshal — Record Car Departure</div>
          <select class="select-full" id="m-section-select">
            <option value="">— Choose section —</option>
          </select>
          <div class="card-title" style="margin-top:8px">Car Number</div>
          <input type="text" class="car-input" id="m-car" placeholder="CAR #" inputmode="numeric">
          <div class="card-title" style="margin-top:8px">Second car starting at the same time <span style="font-weight:400;text-transform:none">(sprint paired start — leave empty for one car)</span></div>
          <input type="text" class="car-input" id="m-car2" placeholder="2nd CAR # (optional)" inputmode="numeric">
          <button class="btn btn-blue" style="margin-top:4px" onclick="recordStart()">
            🚦 Record Car Departed
          </button>
          <div id="m-result-msg" style="margin-top:10px;font-size:.85rem;text-align:center;min-height:1.4em"></div>
        </div>

        <!-- FLYING FINISH MARSHAL CARD -->
        <div class="card" id="card-ff-marshal" style="display:none">
          <div class="card-title" style="color:var(--green)">🏁 Flying Finish — Record Car Arrival</div>
          <select class="select-full" id="m-section-select-ff" onchange="loadCarListForFinish()">
            <option value="">— Choose section —</option>
          </select>

          <!-- RFID: cars the reader saw at the finish line, to confirm with one tap -->
          <div id="ff-rfid" style="display:none;margin-top:10px">
            <div class="card-title" style="color:var(--fg2);display:flex;justify-content:space-between;align-items:center">📡 RFID at the finish <span id="ff-rfid-status" style="font-size:.72rem"></span></div>
            <div id="ff-rfid-list" style="display:flex;flex-direction:column;gap:6px"></div>
          </div>

          <!-- Car list (cars with start times set) -->
          <div id="ff-car-list" style="display:none">
            <div class="card-title" style="margin-top:10px;color:var(--fg2)">Cars on this stage — tap to record finish</div>
            <div id="ff-car-buttons" style="display:flex;flex-direction:column;gap:6px;margin-bottom:10px"></div>
          </div>

          <!-- Manual entry fallback -->
          <div id="ff-manual-entry">
            <div class="card-title" style="margin-top:8px;color:var(--fg2)">Or enter car number manually</div>
            <input type="text" class="car-input" id="m-car-ff" placeholder="CAR #" inputmode="numeric"
                   oninput="onCarFFInput()">
            <div class="timer-display" id="m-timer">—</div>
            <p style="font-size:.72rem;color:var(--fg2);text-align:center;margin-bottom:10px">
              Elapsed = finish time − admin-set start time
            </p>
            <div class="action-row">
              <button class="btn btn-green" onclick="recordFF()">🏁 FLYING FINISH</button>
              <button class="btn btn-red" onclick="recordDNF()">🔴 DNF</button>
            </div>
          </div>
          <div id="m-result-msg-ff" style="margin-top:10px;font-size:.85rem;text-align:center;min-height:1.4em"></div>
        </div>

        <div class="card">
          <div class="card-title">Recent Times — This Section</div>
          <div id="recent-times-wrap">
            <div class="empty-state">No times recorded yet</div>
          </div>
        </div>
      </div>

      <!-- SECTIONS STATUS TAB -->
      <div class="section-wrap hidden" id="tab-sections">
        <div class="card">
          <div class="card-title">Section Status</div>
          <div class="status-grid" id="sections-status-grid">
            <div class="empty-state" style="grid-column:1/-1">Loading...</div>
          </div>
        </div>
        <!-- Status change modal-like area -->
        <div class="card" id="status-change-card" style="display:none">
          <div class="card-title">Change Status — <span id="sc-name"></span></div>
          <div class="action-row" style="grid-template-columns:1fr 1fr">
            <button class="btn btn-green btn-sm" onclick="setStatus('open')">🟢 Open</button>
            <button class="btn btn-sm" style="background:var(--amber);color:#000" onclick="setStatus('red_flag')">🚩 Red Flag</button>
          </div>
          <div class="action-row" style="margin-top:8px">
            <button class="btn btn-red btn-sm" onclick="setStatus('closed')">🔴 Closed</button>
            <button class="btn btn-blue btn-sm" onclick="setStatus('completed')">✅ Completed</button>
          </div>
          <button class="btn btn-outline btn-sm" style="margin-top:8px" onclick="document.getElementById('status-change-card').style.display='none'">Cancel</button>
        </div>

        <!-- COM Box send -->
        <div class="card">
          <div class="card-title">Send COM Message</div>
          <textarea id="comm-msg" rows="3" placeholder="Message to all drivers / specific car..."></textarea>
          <div class="form-group" style="margin-top:8px">
            <label>Target</label>
            <select class="select-full" id="comm-target">
              <option value="all">All Drivers</option>
              <option value="specific">Specific Car</option>
            </select>
          </div>
          <input type="text" class="car-input" id="comm-car" placeholder="Car #" style="font-size:1rem;display:none;margin-top:6px">
          <div class="form-group" style="margin-top:8px">
            <label>Priority</label>
            <select class="select-full" id="comm-priority">
              <option value="normal">Normal</option>
              <option value="urgent">🚨 Urgent</option>
            </select>
          </div>
          <button class="btn btn-gold btn-sm" style="margin-top:8px" onclick="sendComm()">Send Message</button>
          <div id="comm-sent" style="font-size:.8rem;color:var(--green);margin-top:6px;min-height:1em"></div>
        </div>
      </div>

      <!-- BOARD TAB -->
      <div class="section-wrap hidden" id="tab-board">
        <div class="card">
          <div class="card-title">All Recorded Times</div>
          <div id="board-wrap">
            <div class="empty-state">Loading...</div>
          </div>
        </div>
      </div>

      <!-- ADMIN TAB -->
      <div class="section-wrap hidden" id="tab-admin">
        <div class="admin-tabs">
          <button class="admin-tab active" onclick="adminTab('event')">🏁 Event</button>
          <button class="admin-tab" onclick="adminTab('timing')">⏱ Timing</button>
          <button class="admin-tab" onclick="adminTab('pins')">Driver PINs</button>
          <button class="admin-tab" onclick="adminTab('sections')">Sections</button>
          <button class="admin-tab" onclick="adminTab('marshals')">Marshals</button>
        </div>

        <!-- PINS -->
        <!-- EVENT SELECTOR -->
        <div id="admin-event">
          <div class="card">
            <div class="card-title">Active Event</div>
            <p class="hint" id="active-event-label" style="color:var(--gold);font-weight:600;margin-bottom:12px">Loading…</p>
            <div class="form-group">
              <label>Select Event to load sections from</label>
              <select id="event-select" style="background:var(--bg3);border:1px solid var(--border);color:var(--fg);padding:10px;border-radius:7px;width:100%">
                <option value="">— loading events —</option>
              </select>
            </div>
            <div id="event-sync-msg" style="color:var(--green);font-size:.85rem;margin-top:8px"></div>
            <button class="btn btn-gold" style="margin-top:12px;width:100%" onclick="setActiveEvent()">Set Active Event &amp; Sync Sections</button>
          </div>
        </div>

        <!-- TIMING ADMIN -->
        <div id="admin-timing" style="display:none">
          <div class="card">
            <div class="card-title">⏱ Set Start Times per Car</div>
            <p class="hint" style="margin-bottom:12px">Enter the scheduled departure time for each car. The finish marshal taps when the car crosses the line — elapsed time is instant.</p>
            <div class="form-group" style="margin-bottom:10px">
              <label>Section / Stage</label>
              <select class="select-full" id="tm-section" onchange="loadTimingStarts()">
                <option value="">— choose section —</option>
              </select>
            </div>
            <!-- Add a car start time -->
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px">
              <div class="form-group">
                <label>Car #</label>
                <input type="text" id="tm-car" placeholder="e.g. 5" inputmode="numeric"
                       style="font-size:1.2rem;font-weight:700;text-align:center;letter-spacing:3px;
                              background:var(--bg3);border:1px solid var(--border);color:var(--fg);
                              padding:11px;border-radius:7px;width:100%;outline:none">
              </div>
              <div class="form-group">
                <label>Start Time (HH:MM:SS)</label>
                <input type="time" id="tm-time" step="1"
                       style="background:var(--bg3);border:1px solid var(--border);color:var(--fg);
                              padding:11px;border-radius:7px;width:100%;font-size:1rem;outline:none">
              </div>
            </div>
            <button class="btn btn-gold btn-sm" onclick="setAdminStartTime()">✅ Save Start Time</button>
            <div id="tm-msg" style="font-size:.85rem;color:var(--green);margin-top:8px;min-height:1em"></div>
          </div>

          <div class="card">
            <div class="card-title">Scheduled Start Times <span id="tm-section-label" style="color:var(--fg2);font-weight:400"></span></div>
            <div id="tm-starts-list"><div class="empty-state">Select a section above</div></div>
            <button class="btn btn-outline btn-sm" style="margin-top:10px" onclick="loadTimingStarts()">↻ Refresh</button>
          </div>
        </div>

        <div id="admin-pins" style="display:none">
          <div class="card">
            <div class="card-title">Add Driver</div>
            <div class="action-row" style="grid-template-columns:1fr 1fr;gap:8px">
              <div class="form-group">
                <label>Car Number *</label>
                <input type="text" id="dp-car" placeholder="e.g. 5" inputmode="numeric"
                       style="font-size:1.1rem;font-weight:700;text-align:center;letter-spacing:2px">
              </div>
              <div class="form-group">
                <label>Class</label>
                <input type="text" id="dp-class" placeholder="e.g. Reg, Open">
              </div>
            </div>
            <div class="form-group" style="margin-top:8px">
              <label>Driver Name *</label>
              <input type="text" id="dp-driver" placeholder="Full name">
            </div>
            <div class="form-group" style="margin-top:8px">
              <label>Co-Driver (optional)</label>
              <input type="text" id="dp-co" placeholder="Co-driver name">
            </div>
            <button class="btn btn-outline btn-sm" style="margin-top:10px" onclick="addDriverToQueue()">+ Add to List</button>
            <div id="dp-queue-msg" style="font-size:.8rem;color:var(--red);margin-top:4px;min-height:1em"></div>
          </div>

          <div class="card" id="dp-queue-card" style="display:none">
            <div class="card-title">Drivers to Register <span id="dp-count" style="color:var(--gold)"></span></div>
            <div id="dp-queue-list"></div>
            <div style="display:flex;gap:8px;margin-top:12px">
              <button class="btn btn-gold" style="flex:1" onclick="generatePins()">🔑 Generate PINs for All</button>
              <button class="btn btn-outline btn-sm" onclick="clearQueue()">Clear</button>
            </div>
            <div id="dp-gen-msg" style="font-size:.85rem;color:var(--green);margin-top:8px;min-height:1em"></div>
          </div>

          <div class="card">
            <div class="card-title">Registered Drivers &amp; PINs</div>
            <div id="pins-list"><div class="empty-state">No drivers registered yet</div></div>
            <button class="btn btn-outline btn-sm" style="margin-top:10px" onclick="loadPins()">↻ Refresh</button>
          </div>
        </div>

        <!-- SECTIONS ADMIN -->
        <div id="admin-sections" style="display:none">
          <div class="card">
            <div class="card-title">Add Section</div>
            <div class="form-group"><label>Code (e.g. SS1)</label><input type="text" id="as-code" class="form-group input"></div>
            <div class="form-group" style="margin-top:8px"><label>Name</label><input type="text" id="as-name"></div>
            <div class="action-row" style="margin-top:8px">
              <div class="form-group"><label>Distance (km)</label><input type="number" id="as-dist" value="0" step="0.1"></div>
              <div class="form-group"><label>Min Time (sec)</label><input type="number" id="as-min" value="60"></div>
            </div>
            <div class="form-group" style="margin-top:8px"><label>Leg</label>
              <select id="as-leg" class="select-full"><option value="1">Leg 1 (Friday)</option><option value="2">Leg 2 (Saturday)</option></select>
            </div>
            <button class="btn btn-gold btn-sm" style="margin-top:8px" onclick="addSection()">Add Section</button>
            <div id="as-msg" style="font-size:.8rem;color:var(--green);margin-top:6px;min-height:1em"></div>
          </div>
        </div>

        <!-- MARSHALS ADMIN -->
        <div id="admin-marshals" style="display:none">
          <div class="card">
            <div class="card-title">Add Marshal</div>
            <div class="form-group"><label>Full Name</label><input type="text" id="am-name"></div>
            <div class="form-group" style="margin-top:8px"><label>Username</label><input type="text" id="am-user"></div>
            <div class="form-group" style="margin-top:8px"><label>Password</label><input type="password" id="am-pass" placeholder="default: Rally2026!"></div>
            <div class="action-row" style="margin-top:8px">
              <div class="form-group"><label>Role</label>
                <select id="am-role" class="select-full"><option value="marshal">Marshal</option><option value="admin">Admin</option></select>
              </div>
              <div class="form-group"><label>Checkpoint</label>
                <select id="am-cp" class="select-full">
                  <option value="flying_finish">Flying Finish</option>
                  <option value="start">Start</option>
                  <option value="admin">Admin</option>
                </select>
              </div>
            </div>
            <button class="btn btn-gold btn-sm" style="margin-top:8px" onclick="addMarshal()">Add Marshal</button>
            <div id="am-msg" style="font-size:.8rem;color:var(--green);margin-top:6px;min-height:1em"></div>
          </div>
        </div>
      </div>
    </div><!-- /view-marshal -->

    <!-- ══ DRIVER VIEW ══ -->
    <div id="view-driver" style="display:none">
      <div class="section-wrap" id="driver-info-card">
        <div class="card" style="background:linear-gradient(135deg,#FFFFFF,#FEF3E2);border-color:var(--gold)">
          <div style="display:flex;align-items:center;gap:14px">
            <div style="width:56px;height:56px;border-radius:50%;background:var(--gold);display:flex;
                        align-items:center;justify-content:center;font-size:1.3rem;font-weight:900;color:#fff"
                 id="d-car-badge">1</div>
            <div>
              <div style="font-size:1.1rem;font-weight:700" id="d-driver-name">Driver Name</div>
              <div style="font-size:.8rem;color:var(--fg2)" id="d-co-name"></div>
              <div style="font-size:.75rem;color:var(--gold);margin-top:2px" id="d-class-badge"></div>
            </div>
          </div>
        </div>
      </div>

      <!-- Section status -->
      <div id="panel-driver-sections" class="section-wrap">
        <div class="card">
          <div class="card-title">Stage Status</div>
          <div class="status-grid" id="d-sections-grid"><div class="empty-state" style="grid-column:1/-1">Loading...</div></div>
        </div>
      </div>

      <!-- Results -->
      <div id="panel-driver-results" class="section-wrap hidden">
        <div class="card">
          <div class="card-title">My Results</div>
          <div id="d-results-wrap"><div class="empty-state">No results yet — start the stages!</div></div>
        </div>
      </div>

      <!-- COM Box -->
      <div id="panel-driver-comms" class="section-wrap hidden">
        <div class="card">
          <div class="card-title">📡 COM Box — to Race Control</div>
          <div class="cb-grid">
            <button class="cb-btn cb-overtake" onclick="comSend('overtake')"><b>⏩</b>OVERTAKE</button>
            <button class="cb-btn cb-sos" onclick="comSOS()"><b>🆘</b>SOS</button>
            <button class="cb-btn cb-danger" onclick="comSend('danger')"><b>⚠️</b>DANGER</button>
            <button class="cb-btn cb-ok" onclick="comSend('ok')"><b>✅</b>OK / QUIT</button>
          </div>
          <div id="cb-status" class="cb-status">Buttons go straight to the Race Control dashboard. OVERTAKE also alerts the car up to 500 m ahead of you.</div>
          <div id="cb-gps" class="cb-gps">GPS: waiting…</div>
        </div>
        <div class="card">
          <div class="card-title">📨 Messages from Race Control</div>
          <div id="d-comms-wrap"><div class="empty-state">No messages yet</div></div>
        </div>
      </div>
    </div><!-- /view-driver -->

    <!-- Bottom nav (driver) -->
    <div class="bottom-nav" id="driver-bnav">
      <div class="bnav-items">
        <button class="bnav-btn active" onclick="driverTab('sections')" id="dbnav-sections">
          <span class="bnav-icon">📋</span>Stages
        </button>
        <button class="bnav-btn" onclick="driverTab('results')" id="dbnav-results">
          <span class="bnav-icon">⏱</span>Results
        </button>
        <button class="bnav-btn" onclick="driverTab('comms')" id="dbnav-comms">
          <span class="bnav-icon">📡</span>COM Box
        </button>
      </div>
    </div>
  </div><!-- /main-app -->

  <!-- FLASH OVERLAY -->
  <div id="flash-overlay">
    <div class="flash-label">FLYING FINISH</div>
    <div class="flash-section" id="fl-section">SS1</div>
    <div class="flash-time" id="fl-time">3<span class="flash-ms">:45.123</span></div>
    <div class="flash-status ok" id="fl-status">PROVISIONAL</div>
    <div style="font-size:.75rem;color:var(--fg2);margin-top:8px" id="fl-sub"></div>
  </div>

</div><!-- /app -->
<script>
// ── State ─────────────────────────────────────────────────────────────────────
let user = null;
let timerRunning = false, timerStart = null, timerInterval = null;
let lastAlertId  = 0, lastResultId = 0, lastCommId = 0;
let selectedSectionId = null, selectedSectionName = '';
let pollInterval = null;

// ── API ───────────────────────────────────────────────────────────────────────
async function api(action, data=null, method='GET') {
  const url = '?api=' + action;
  const opts = { headers: {'Content-Type':'application/json'} };
  if (data) { opts.method='POST'; opts.body=JSON.stringify(data); }
  else opts.method = method;
  const r = await fetch(url, opts);
  return r.json();
}

// ── PUBLIC EVENT PANEL ────────────────────────────────────────────────────────
const STATUS_LABEL = {open:'🟢 Open', red_flag:'🚩 Red Flag', closed:'⛔ Closed', completed:'✅ Done'};
const STATUS_CLASS = {open:'pub-s-open', red_flag:'pub-s-red_flag', closed:'pub-s-closed', completed:'pub-s-completed'};
async function loadPublicEvent() {
  const r = await api('public_event');
  if (!r || !r.event_name) return;
  document.getElementById('pub-event-name').textContent = '🏁 ' + r.event_name;
  const list = document.getElementById('pub-stages-list');
  let html = ''; let lastLeg = null;
  (r.sections || []).forEach(s => {
    if (s.leg !== lastLeg) {
      html += `<div class="pub-leg-label">Leg ${s.leg} — ${s.leg==1?'Friday 20 Nov':'Saturday 21 Nov'}</div>`;
      lastLeg = s.leg;
    }
    const cls = STATUS_CLASS[s.status] || 'pub-s-open';
    const lbl = STATUS_LABEL[s.status] || s.status;
    html += `<div class="pub-stage-row">
      <span class="pub-stage-code">${s.section_code}</span>
      <span class="pub-stage-name">${s.section_name}</span>
      <span class="pub-stage-dist">${parseFloat(s.distance_km).toFixed(2)} km</span>
      <span class="pub-stage-status ${cls}">${lbl}</span>
    </div>`;
  });
  list.innerHTML = html;
  document.getElementById('public-event-panel').style.display = 'block';
}
loadPublicEvent();

// ── LOGIN ─────────────────────────────────────────────────────────────────────
function switchLoginTab(tab) {
  document.querySelectorAll('.tab-btn').forEach((b,i)=>b.classList.toggle('active', (i===0&&tab==='marshal')||(i===1&&tab==='driver')));
  document.getElementById('form-marshal').style.display = tab==='marshal'?'':'none';
  document.getElementById('form-driver').style.display  = tab==='driver' ?'':'none';
}

async function loginMarshal() {
  const r = await api('login', {type:'marshal', username:$('m-user').value, password:$('m-pass').value});
  if (r.error) { $('m-err').textContent=r.error; return; }
  user = r.user;
  showApp('marshal');
}

async function loginDriver() {
  const r = await api('login', {type:'driver', car_number:$('d-car').value, pin:$('d-pin').value});
  if (r.error) { $('d-err').textContent=r.error; return; }
  user = r.user;
  showApp('driver');
}

async function logout() {
  stopCarLink();
  await api('logout', {});
  clearInterval(pollInterval);
  user=null; clearInterval(ffClockInterval);
  document.getElementById('main-app').style.display='none';
  document.getElementById('login-screen').style.display='flex';
  document.getElementById('driver-bnav').classList.remove('show');
}

// ── SHOW APP ──────────────────────────────────────────────────────────────────
function showApp(type) {
  document.getElementById('login-screen').style.display='none';
  document.getElementById('main-app').style.display='block';
  document.getElementById('nav-role-label').textContent =
    type==='marshal' ? (user.role==='admin'?'Admin':'Marshal') + ' — ' + user.name
                     : '🏎️ Car #' + user.car + ' — ' + user.name;

  if (type==='marshal') {
    document.getElementById('view-marshal').style.display='block';
    document.getElementById('view-driver').style.display='none';
    document.getElementById('driver-bnav').classList.remove('show');
    if (user.role==='admin') document.getElementById('admin-tab-btn').style.display='';
    // Show the right card based on checkpoint type
    const isFF = user.cp === 'flying_finish' || user.cp === 'admin' || user.role === 'admin';
    const isStart = user.cp === 'start';
    document.getElementById('card-start-marshal').style.display = isStart ? '' : 'none';
    document.getElementById('card-ff-marshal').style.display   = (isFF || !isStart) ? '' : 'none';
    loadSections();
    startMarshalPolling();
  } else {
    document.getElementById('view-driver').style.display='block';
    document.getElementById('view-marshal').style.display='none';
    document.getElementById('driver-bnav').classList.add('show');
    $('d-car-badge').textContent = user.car;
    $('d-driver-name').textContent = user.name;
    $('d-co-name').textContent = user.co ? '& ' + user.co : '';
    $('d-class-badge').textContent = user.class || '';
    loadDriverSections();
    loadDriverResults();
    loadComms();
    startDriverPolling();
    startCarLink();
  }
}

// ── COM BOX → Race Control + car-to-car (driver) ─────────────────────────────
let carPos = null, carWatch = null;
function startCarLink() {
  if (navigator.geolocation && carWatch === null) {
    carWatch = navigator.geolocation.watchPosition(p => {
      carPos = [p.coords.latitude, p.coords.longitude];
      const g = $('cb-gps'); if (g) g.textContent = 'GPS: ' + carPos[0].toFixed(5) + ', ' + carPos[1].toFixed(5) + ' (±' + Math.round(p.coords.accuracy) + ' m)';
    }, () => { const g = $('cb-gps'); if (g) g.textContent = 'GPS: no signal — allow location for car-to-car alerts'; },
    { enableHighAccuracy: true, maximumAge: 3000, timeout: 15000 });
  }
  if (window.RHCarLink) RHCarLink.start({ device: () => user && user.car ? { car: user.car } : null, pos: () => carPos });
  if ('wakeLock' in navigator) navigator.wakeLock.request('screen').catch(() => {});
}
function stopCarLink() {
  if (window.RHCarLink) RHCarLink.stop();
  if (carWatch !== null && navigator.geolocation) navigator.geolocation.clearWatch(carWatch);
  carWatch = null;
}
async function comSend(type) {
  const st = $('cb-status');
  st.className = 'cb-status'; st.textContent = 'Sending ' + type.toUpperCase() + '…';
  const body = { type, car_number: user.car };
  if (carPos) { body.lat = carPos[0]; body.lng = carPos[1]; }
  try {
    const r = await fetch('driver_alert.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    const d = await r.json();
    if (d.success) { st.className = 'cb-status ok'; st.textContent = '✅ ' + type.toUpperCase() + ' received by Race Control ' + new Date().toLocaleTimeString(); if (navigator.vibrate) navigator.vibrate(150); }
    else { st.className = 'cb-status err'; st.textContent = '❌ Not sent: ' + (d.error || 'error') + ' — call Race Control'; }
  } catch (e) { st.className = 'cb-status err'; st.textContent = '❌ No signal — not sent. Try again or call Race Control'; }
}
function comSOS() { if (confirm('Send SOS to Race Control? Use only for an emergency.')) comSend('sos'); }

// ── MARSHAL TABS ──────────────────────────────────────────────────────────────
function marshalTab(tab) {
  ['time','sections','board','admin'].forEach(t => {
    const el = document.getElementById('tab-'+t);
    if (el) el.classList.toggle('hidden', t!==tab);
  });
  document.querySelectorAll('.mtab').forEach((b,i) => {
    const tabs=['time','sections','board','admin'];
    b.classList.toggle('active', tabs[i]===tab);
  });
  if (tab==='board') loadBoard();
  if (tab==='admin') { loadEvents(); }
}

// ── SECTIONS ──────────────────────────────────────────────────────────────────
let sections = [];
async function loadSections() {
  const r = await api('sections');
  sections = r.sections || [];
  const optHtml = '<option value="">— Choose section —</option>' +
    sections.map(s=>`<option value="${s.id}">${s.section_code} — ${s.section_name} (${s.distance_km}km)</option>`).join('');
  const selStart = $('m-section-select');
  const selFF    = $('m-section-select-ff');
  if (selStart) selStart.innerHTML = optHtml;
  if (selFF)    selFF.innerHTML    = optHtml;
  renderStatusGrid(sections);
}

// FF elapsed clock (reference only — actual time is server-calculated)
let ffClockInterval = null;
function onCarFFInput() {
  const car = $('m-car-ff').value.trim();
  clearInterval(ffClockInterval);
  if (!car) { $('m-timer').textContent = '—'; return; }
  const t0 = Date.now();
  ffClockInterval = setInterval(()=>{
    $('m-timer').textContent = fmtJs((Date.now()-t0)/1000);
  }, 50);
}

function fmtJs(sec) {
  const m=Math.floor(sec/60), s=sec-m*60;
  return m + ':' + s.toFixed(3).padStart(6,'0');
}

// ── RFID PASSES AT THE FINISH ────────────────────────────────────────────────
let rfidTimer = null, rfidBeeped = {};
function rfidPoll() {
  clearTimeout(rfidTimer);
  const sid = $('m-section-select-ff')?.value, box = $('ff-rfid');
  if (!sid || !box || $('card-ff-marshal').style.display === 'none') { if (box) box.style.display = 'none'; rfidTimer = setTimeout(rfidPoll, 3000); return; }
  api('rfid_feed&section_id=' + sid).then(r => {
    if (!r || r.error || !r.readers || !r.readers.length) { box.style.display = 'none'; return; }
    box.style.display = '';
    const on = r.readers.some(x => x.ago !== null && x.ago < 30);
    $('ff-rfid-status').innerHTML = on ? '<span style="color:var(--green)">● reader online</span>' : '<span style="color:var(--red)">● reader offline</span>';
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
    const list = r.passes.filter(p => !p.ff_id || p.status === 'unknown');
    $('ff-rfid-list').innerHTML = list.length ? list.map(p => {
      const t = p.read_at.substring(11, 22);
      if (p.status === 'unknown') return `<div style="display:flex;gap:8px;align-items:center;background:var(--bg3);border:1px dashed var(--amber);border-radius:7px;padding:8px 10px">
          <div style="flex:1;min-width:0;font-size:.8rem;color:var(--amber)">Unknown sticker …${esc(p.epc.slice(-6))} at ${t} — not linked to a car</div>
          <button class="btn btn-sm" style="width:auto;flex:0 0 auto;padding:6px 10px" onclick="rfidDismiss(${p.id})">✕</button></div>`;
      const started = !!p.start_time;
      return `<div style="display:flex;gap:8px;align-items:center;background:var(--bg3);border:2px solid ${started ? 'var(--green)' : 'var(--amber)'};border-radius:9px;padding:10px 12px">
          <div style="flex:1;min-width:0">
            <span style="font-weight:800;font-size:1.1rem;color:var(--gold)">Car #${esc(p.car_number)}</span>
            <span style="font-size:.8rem;color:var(--fg2);margin-left:6px">${esc(p.driver_name || '')}</span>
            <div style="font-size:.75rem;color:var(--fg2)">Passed the line <b style="color:var(--fg)">${t}</b>${started ? '' : ' · <b style="color:var(--amber)">no start time on this stage</b>'}</div>
          </div>
          <button class="btn btn-green btn-sm" style="width:auto;flex:0 0 auto;padding:10px 12px;font-size:.9rem;white-space:nowrap" onclick="rfidConfirm(${p.id},'${esc(p.car_number)}',${sid})">✅ Confirm</button>
          <button class="btn btn-red btn-sm" style="width:auto;flex:0 0 auto;padding:10px 12px" onclick="rfidDismiss(${p.id})" title="Wrong car / not a finish">✕</button>
        </div>`;
    }).join('') : '<div style="font-size:.8rem;color:var(--fg2);padding:4px 2px">Waiting for cars… each car the reader sees appears here to confirm.</div>';
    list.forEach(p => { if (p.status === 'new' && !rfidBeeped[p.id]) { rfidBeeped[p.id] = 1; try { navigator.vibrate && navigator.vibrate(200); const a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(); o.frequency.value = 1200; o.connect(a.destination); o.start(); o.stop(a.currentTime + 0.12); } catch (e) {} } });
  }).catch(() => {}).finally(() => { rfidTimer = setTimeout(rfidPoll, 1500); });
}
async function rfidConfirm(id, car, sid) {
  const r = await api('record_ff', {section_id: sid, car_number: car, is_dnf: 0, rfid_read_id: id});
  if (r.error) { showResultFF('❌ ' + r.error, 'red'); rfidPoll(); return; }
  showResultFF(`✅ Car #${car} — ${r.elapsed_fmt || 'finish recorded (no start time)'}${r.is_jump_start ? ' ⚠️ JUMP START' : ''} · RFID time`, r.is_jump_start ? 'red' : 'green');
  rfidPoll(); loadCarListForFinish(); loadRecentTimes();
}
async function rfidDismiss(id) { await api('rfid_dismiss', {id}); rfidPoll(); }
document.addEventListener('DOMContentLoaded', () => setTimeout(rfidPoll, 1500));

// ── CAR LIST FOR FINISH (loads cars that have start times set) ───────────────
async function loadCarListForFinish() {
  const sid = $('m-section-select-ff').value;
  rfidPoll();
  const listDiv = $('ff-car-list');
  const btnsDiv = $('ff-car-buttons');
  if (!sid) { listDiv.style.display='none'; return; }
  const r = await api('get_section_starts&section_id='+sid);
  if (!r.starts?.length) { listDiv.style.display='none'; return; }
  listDiv.style.display='';
  btnsDiv.innerHTML = r.starts.map(s=>`
    <div style="display:flex;align-items:center;gap:8px;background:var(--bg3);border-radius:7px;padding:10px 12px;border:1px solid var(--border)">
      <div style="flex:1">
        <span style="font-weight:700;font-size:1rem;color:var(--gold)">Car #${s.car_number}</span>
        <span style="font-size:.8rem;color:var(--fg2);margin-left:8px">${s.driver_name||''}</span>
        <div style="font-size:.75rem;color:var(--fg2)">Start: <b style="color:var(--fg)">${s.start_time.substring(11,19)}</b></div>
      </div>
      <div style="display:flex;gap:6px">
        <button class="btn btn-green btn-sm" style="padding:10px 14px;font-size:.9rem;white-space:nowrap"
                onclick="quickFinish('${s.car_number}',${sid})">🏁 FINISH</button>
        <button class="btn btn-red btn-sm" style="padding:10px 10px"
                onclick="quickDNF('${s.car_number}',${sid})">DNF</button>
      </div>
    </div>`).join('');
}

async function quickFinish(car, sid) {
  const r = await api('record_ff',{section_id:sid,car_number:car,is_dnf:0});
  if (r.error) { showResultFF('❌ '+r.error,'red'); return; }
  if (r.elapsed_fmt) {
    // Flash the time prominently
    showResultFF(`✅ Car #${car} — ${r.elapsed_fmt}${r.is_jump_start?' ⚠️ JUMP START':''}`,
      r.is_jump_start?'red':'green');
    // Update that car's row to show time
    loadCarListForFinish();
    loadRecentTimes();
  } else {
    showResultFF('✅ FF recorded — Car #'+car+' (no start time — time not calculated)','amber');
  }
}

async function quickDNF(car, sid) {
  const r = await api('record_ff',{section_id:sid,car_number:car,is_dnf:1});
  if (r.ok) { showResultFF('🔴 DNF — Car #'+car,'amber'); loadRecentTimes(); }
}

// ── RECORD START (start marshal only) ────────────────────────────────────────
async function recordStart() {
  const car = $('m-car').value.trim().toUpperCase();
  const car2 = ($('m-car2')?.value || '').trim().toUpperCase();
  const sid = $('m-section-select').value;
  if (!car || !sid) { showResult('Select section and enter car # first','red'); return; }
  const r = await api('record_start',{section_id:parseInt(sid),car_number:car,car_number_2:car2});
  if (r.error) { showResult(r.error,'red'); return; }
  showResult(r.car_2 ? '✅ Cars #'+car+' and #'+r.car_2+' departed together — same start time logged' : '✅ Car #'+car+' departed — start time logged','green');
  $('m-car').value=''; if ($('m-car2')) $('m-car2').value='';
  $('m-car').focus();
  loadRecentTimes();
}

// ── RECORD FF (flying finish marshal) ────────────────────────────────────────
async function recordFF() {
  const car = $('m-car-ff').value.trim().toUpperCase();
  const sid = $('m-section-select-ff').value;
  if (!car || !sid) { showResultFF('Select section and enter car # first','red'); return; }
  clearInterval(ffClockInterval);
  $('m-timer').textContent = '…';
  const r = await api('record_ff',{section_id:parseInt(sid),car_number:car,is_dnf:0});
  if (r.error) { showResultFF(r.error,'red'); $('m-timer').textContent='—'; return; }
  if (r.elapsed_fmt) {
    $('m-timer').textContent = r.elapsed_fmt;
  }
  if (r.is_jump_start) {
    showResultFF('⚠️ JUMP START — Car #'+car+' — '+r.elapsed_fmt,'red');
  } else if (r.elapsed_fmt) {
    showResultFF('✅ Car #'+car+' — '+r.elapsed_fmt,'green');
  } else {
    showResultFF('✅ FF recorded — Car #'+car+' (waiting for start time)','amber');
  }
  $('m-car-ff').value='';
  $('m-car-ff').focus();
  setTimeout(()=>{ $('m-timer').textContent='—'; }, 4000);
  loadRecentTimes();
}

async function recordDNF() {
  const car = $('m-car-ff').value.trim().toUpperCase();
  const sid = $('m-section-select-ff').value;
  if (!car || !sid) { showResultFF('Select section and enter car # first','red'); return; }
  clearInterval(ffClockInterval);
  if (!confirm('Mark Car #'+car+' as DNF?')) return;
  const r = await api('record_ff',{section_id:parseInt(sid),car_number:car,is_dnf:1});
  if (r.ok) showResultFF('🔴 DNF recorded — Car #'+car,'amber');
  $('m-car-ff').value=''; $('m-timer').textContent='—';
  loadRecentTimes();
}

function showResult(msg,color) {
  const el=$('m-result-msg');
  if (!el) return;
  el.textContent=msg;
  el.style.color = color==='green'?'var(--green)':color==='amber'?'var(--amber)':'var(--red)';
  setTimeout(()=>el.textContent='',5000);
}
function showResultFF(msg,color) {
  const el=$('m-result-msg-ff');
  if (!el) return;
  el.textContent=msg;
  el.style.color = color==='green'?'var(--green)':color==='amber'?'var(--amber)':'var(--red)';
  setTimeout(()=>el.textContent='',6000);
}

// ── RECENT TIMES ──────────────────────────────────────────────────────────────
async function loadRecentTimes() {
  const selFF    = $('m-section-select-ff');
  const selStart = $('m-section-select');
  const sid = (selFF?.value) || (selStart?.value) || '';
  const r   = await api('recent_times' + (sid?'&section_id='+sid:''));
  const wrap = $('recent-times-wrap');
  if (!r.times?.length) { wrap.innerHTML='<div class="empty-state">No times yet</div>'; return; }
  wrap.innerHTML = `<table class="times-table">
    <thead><tr><th>Car</th><th>Section</th><th>Time</th><th>Status</th></tr></thead>
    <tbody>${r.times.map(t=>`
    <tr class="${t.is_jump_start?'jump':t.is_dnf?'dnf':''}">
      <td><b>#${t.car_number}</b></td>
      <td>${t.section_code}</td>
      <td>${t.elapsed_seconds!=null ? fmtJs(parseFloat(t.elapsed_seconds)) : '—'}</td>
      <td>${t.is_jump_start?'<span class="badge badge-jump">JUMP START</span>':
           t.is_dnf?'<span class="badge badge-dnf">DNF</span>':
           '<span class="badge badge-ok">OK</span>'}</td>
    </tr>`).join('')}</tbody></table>`;
}

// ── MARSHAL BOARD ─────────────────────────────────────────────────────────────
async function loadBoard() {
  const r = await api('recent_times');
  const wrap = $('board-wrap');
  if (!r.times?.length) { wrap.innerHTML='<div class="empty-state">No times yet</div>'; return; }
  wrap.innerHTML = `<table class="times-table">
    <thead><tr><th>Car</th><th>SS</th><th>Elapsed</th><th>Marshal</th><th>Status</th></tr></thead>
    <tbody>${r.times.map(t=>`
    <tr class="${t.is_jump_start?'jump':t.is_dnf?'dnf':''}">
      <td><b>#${t.car_number}</b></td><td>${t.section_code}</td>
      <td>${t.elapsed_seconds!=null?fmtJs(parseFloat(t.elapsed_seconds)):'—'}</td>
      <td style="font-size:.75rem;color:var(--fg2)">${t.marshal_name}</td>
      <td>${t.is_jump_start?'<span class="badge badge-jump">JUMP</span>':
           t.is_dnf?'<span class="badge badge-dnf">DNF</span>':
           '<span class="badge badge-ok">OK</span>'}</td>
    </tr>`).join('')}</tbody></table>`;
}

// ── SECTION STATUS GRID ───────────────────────────────────────────────────────
let selectedStatusSection = null;
function renderStatusGrid(secs, gridId='sections-status-grid') {
  const grid = document.getElementById(gridId);
  if (!grid) return;
  if (!secs?.length) { grid.innerHTML='<div class="empty-state" style="grid-column:1/-1">No sections configured</div>'; return; }
  const labels={'open':'OPEN','red_flag':'RED FLAG','closed':'CLOSED','completed':'DONE'};
  grid.innerHTML = secs.map(s=>`
  <div class="status-sec ss-${s.status}" onclick="onSectionStatusClick(${s.id},'${s.section_name}')" data-id="${s.id}">
    <div class="ss-code">${s.section_code}</div>
    <div class="ss-name">${s.section_name}</div>
    <span class="ss-badge status-badge-${s.status}">${labels[s.status]||s.status.toUpperCase()}</span>
  </div>`).join('');
}

function onSectionStatusClick(id, name) {
  if (!['marshal','admin'].includes(user?.role)) return;
  selectedStatusSection=id;
  $('sc-name').textContent=name;
  $('status-change-card').style.display='';
}

async function setStatus(status) {
  if (!selectedStatusSection) return;
  await api('set_section_status',{id:selectedStatusSection,status});
  $('status-change-card').style.display='none';
  loadSections();
}

// ── COM BOX (send) ────────────────────────────────────────────────────────────
document.getElementById('comm-target')?.addEventListener('change',e=>{
  $('comm-car').style.display = e.target.value==='specific'?'':'none';
});

async function sendComm() {
  const msg = $('comm-msg').value.trim();
  if (!msg) return;
  const r = await api('send_comm',{message:msg,target:$('comm-target').value,
    target_car:$('comm-car').value.toUpperCase(),priority:$('comm-priority').value});
  if (r.ok) { $('comm-sent').textContent='✅ Sent'; $('comm-msg').value=''; setTimeout(()=>$('comm-sent').textContent='',3000); }
}

// ── MARSHAL ALERTS ────────────────────────────────────────────────────────────
async function pollAlerts() {
  const r = await api('alerts&since='+lastAlertId);
  if (!r.alerts?.length) return;
  const banner = $('alert-banner');
  banner.style.display='';
  r.alerts.filter(a=>!a.is_acknowledged).forEach(a=>{
    if (a.id > lastAlertId) lastAlertId=parseInt(a.id);
    if (!document.querySelector(`[data-alert="${a.id}"]`)) {
      const div=document.createElement('div');
      div.className='alert-item'; div.dataset.alert=a.id;
      div.innerHTML=`<span class="alert-msg">${a.message}</span>
        <button class="alert-ack" onclick="ackAlert(${a.id},this)">ACK</button>`;
      banner.prepend(div);
    }
  });
}

async function ackAlert(id, btn) {
  await api('ack_alert',{id});
  btn.closest('.alert-item').remove();
  if (!$('alert-banner').children.length) $('alert-banner').style.display='none';
}

function startMarshalPolling() {
  pollAlerts();
  loadRecentTimes();
  pollInterval = setInterval(()=>{ pollAlerts(); loadRecentTimes(); }, 3000);
}

// ── DRIVER VIEW ───────────────────────────────────────────────────────────────
function driverTab(tab) {
  ['sections','results','comms'].forEach(t=>{
    document.getElementById('panel-driver-'+t)?.classList.toggle('hidden',t!==tab);
    document.getElementById('dbnav-'+t)?.classList.toggle('active',t===tab);
  });
}

async function loadDriverSections() {
  const r = await api('all_sections');
  renderStatusGrid(r.sections||[],'d-sections-grid');
}

async function loadDriverResults() {
  const r = await api('driver_results');
  const wrap=$('d-results-wrap');
  if (!r.results?.length) { wrap.innerHTML='<div class="empty-state">No results yet — finish your first stage!</div>'; return; }
  const labels={'open':'🟢 OPEN','red_flag':'🚩 RED FLAG','closed':'🔴 CLOSED','completed':'✅ DONE'};
  wrap.innerHTML=`<table class="results-table">
    <thead><tr><th>SS</th><th>Distance</th><th>Time</th><th>Stage</th></tr></thead>
    <tbody>${r.results.map(res=>`
    <tr>
      <td><b>${res.section_code}</b><br><span style="font-size:.7rem;color:var(--fg2)">${res.section_name}</span></td>
      <td>${res.distance_km}km</td>
      <td class="time-cell">${res.is_dnf?'<span class="badge badge-dnf">DNF</span>':
         res.elapsed_seconds!=null?fmtJs(parseFloat(res.elapsed_seconds)):'—'}</td>
      <td><span style="font-size:.75rem">${labels[res.sec_status]||res.sec_status}</span>
          ${res.is_jump_start?'<br><span class="badge badge-jump" style="font-size:.65rem">JUMP START</span>':''}</td>
    </tr>`).join('')}</tbody></table>`;
}

let commCache = "";
function escH(t) { return String(t ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
async function loadComms() {
  const r = await api('comms&since=0');
  const wrap=$('d-comms-wrap');
  const list = (r.comms||[]).map(c => ({ t:c.created_at, who:c.sender_name, msg:c.message, urgent:c.priority==='urgent' }))
    .concat((r.rc||[]).map(m => ({ t:m.created_at, who:'Race Control', msg:m.message, urgent:false, resp:m.response })))
    .sort((a,b) => String(b.t).localeCompare(String(a.t)));
  const key = JSON.stringify(list);
  if (key === commCache) return; commCache = key;
  if (!list.length) { wrap.innerHTML='<div class="empty-state">No messages from Race Control yet</div>'; return; }
  wrap.innerHTML = list.map(c=>`
  <div class="comm-item ${c.urgent?'comm-urgent':''}">
    <div class="comm-sender">${escH(c.who)} <span class="comm-time">${escH(c.t)}</span></div>
    <div>${c.urgent?'🚨 ':''}${escH(c.msg)}${c.resp?` <b>(you answered ${escH(c.resp.toUpperCase())})</b>`:''}</div>
  </div>`).join('');
}

// ── DRIVER FLASH (FF notification) ───────────────────────────────────────────
let flashShowing = false;
async function pollDriverLatest() {
  if (flashShowing) return;
  const r = await api('driver_latest&since='+lastResultId);
  if (!r.result) return;
  const res=r.result;
  lastResultId=parseInt(res.id);
  showFlash(res);
  loadDriverResults();
}

function showFlash(res) {
  flashShowing=true;
  $('fl-section').textContent = res.section_name || res.section_code;
  if (res.is_dnf) {
    $('fl-time').innerHTML='DNF';
    $('fl-status').textContent='DID NOT FINISH';
    $('fl-status').className='flash-status dnf';
    $('fl-sub').textContent='';
  } else if (res.elapsed_seconds!=null) {
    const e=parseFloat(res.elapsed_seconds);
    const m=Math.floor(e/60), s=e-m*60;
    $('fl-time').innerHTML=m+'<span class="flash-ms">:'+s.toFixed(3).padStart(6,'0')+'</span>';
    if (res.is_jump_start) {
      $('fl-status').textContent='⚠️ JUMP START FLAGGED';
      $('fl-status').className='flash-status jump';
      $('fl-sub').textContent='Penalty may apply — contact clerk of course';
    } else {
      $('fl-status').textContent='PROVISIONAL TIME';
      $('fl-status').className='flash-status ok';
      $('fl-sub').textContent='Result is provisional pending confirmation';
    }
  } else {
    $('fl-time').innerHTML='Recorded';
    $('fl-status').textContent='NO START TIME';
    $('fl-status').className='flash-status ok';
    $('fl-sub').textContent='Finish time recorded — start time missing';
  }
  $('flash-overlay').classList.add('show');
  setTimeout(hideFlash, 5000);
}

function hideFlash() {
  $('flash-overlay').classList.remove('show');
  flashShowing=false;
}
document.getElementById('flash-overlay').addEventListener('click', hideFlash);

function startDriverPolling() {
  pollDriverLatest(); loadDriverSections(); loadComms();
  pollInterval = setInterval(()=>{
    pollDriverLatest(); loadDriverSections(); loadComms();
  }, 2000);
}

// ── ADMIN ─────────────────────────────────────────────────────────────────────
function adminTab(tab) {
  ['event','timing','pins','sections','marshals'].forEach(t=>document.getElementById('admin-'+t).style.display=t===tab?'':'none');
  document.querySelectorAll('.admin-tab').forEach((b,i)=>{
    b.classList.toggle('active',['event','timing','pins','sections','marshals'][i]===tab);
  });
  if (tab==='pins')   loadPins();
  if (tab==='event')  loadEvents();
  if (tab==='timing') initTiming();
}

// ── TIMING ADMIN ──────────────────────────────────────────────────────────────
function initTiming() {
  // populate section dropdown from already-loaded sections
  const sel = $('tm-section');
  if (!sel) return;
  sel.innerHTML = '<option value="">— choose section —</option>' +
    sections.map(s=>`<option value="${s.id}">${s.section_code} — ${s.section_name}</option>`).join('');
}

async function setAdminStartTime() {
  const sid = $('tm-section').value;
  const car = ($('tm-car').value||'').trim().toUpperCase();
  const t   = $('tm-time').value; // HH:MM or HH:MM:SS
  if (!sid||!car||!t) { showTmMsg('Select section, enter car # and time','red'); return; }
  // <input type="time" step="1"> returns HH:MM:SS; without step it returns HH:MM — normalise to HH:MM:SS
  const tFull = t.length === 5 ? t+':00' : t;
  const r = await api('set_admin_start_time',{section_id:parseInt(sid),car_number:car,start_time:tFull});
  if (r.ok) {
    showTmMsg('✅ Car #'+car+' start time set to '+r.start_time,'green');
    $('tm-car').value=''; $('tm-car').focus();
    loadTimingStarts();
  } else showTmMsg('❌ '+(r.error||'Error'),'red');
}

async function loadTimingStarts() {
  const sid = $('tm-section').value;
  if (!sid) return;
  const sec = sections.find(s=>s.id==sid);
  $('tm-section-label').textContent = sec ? '— '+sec.section_code+' '+sec.section_name : '';
  const r = await api('get_section_starts&section_id='+sid);
  const wrap = $('tm-starts-list');
  if (!r.starts?.length) { wrap.innerHTML='<div class="empty-state">No start times set yet</div>'; return; }
  wrap.innerHTML=`<table class="times-table">
    <thead><tr><th>Car</th><th>Driver</th><th>Scheduled Departure</th><th>Status</th></tr></thead>
    <tbody>${r.starts.map(s=>`
    <tr>
      <td><b>#${s.car_number}</b><br><span style="font-size:.7rem;color:var(--fg2)">${s.car_class||''}</span></td>
      <td style="font-size:.82rem">${s.driver_name||'—'}<br>
          <span style="font-size:.7rem;color:var(--fg2)">${s.co_driver_name?'& '+s.co_driver_name:''}</span></td>
      <td style="font-variant-numeric:tabular-nums;font-weight:600;color:var(--gold)">${s.start_time.substring(11,19)}</td>
      <td><span class="badge badge-ok">SET</span></td>
    </tr>`).join('')}</tbody></table>`;
}

function showTmMsg(msg,color) {
  const el=$('tm-msg'); if(!el) return;
  el.textContent=msg;
  el.style.color=color==='green'?'var(--green)':color==='amber'?'var(--amber)':'var(--red)';
  setTimeout(()=>el.textContent='',5000);
}

async function loadEvents() {
  const r = await api('list_events');
  if (!r.events) return;
  const sel = document.getElementById('event-select');
  sel.innerHTML = r.events.map(e=>`<option value="${e.id}"${e.id==r.active_event_id?' selected':''}>${e.event_name} (${e.status})</option>`).join('');
  const lbl = document.getElementById('active-event-label');
  if (r.active_event_id) {
    const ev = r.events.find(e=>e.id==r.active_event_id);
    lbl.textContent = ev ? '✅ Active: '+ev.event_name : 'Active event ID: '+r.active_event_id;
  } else {
    lbl.textContent = '⚠️ No event selected — sections not synced';
    lbl.style.color = 'var(--amber)';
  }
}

async function setActiveEvent() {
  const eid = parseInt(document.getElementById('event-select').value);
  if (!eid) return;
  const r = await api('set_active_event',{event_id:eid});
  const msg = document.getElementById('event-sync-msg');
  if (r.ok) {
    msg.textContent = `✅ Active event set to "${r.event}" — ${r.sections_synced} sections synced`;
    document.getElementById('active-event-label').textContent = '✅ Active: '+r.event;
    loadSections();
  } else {
    msg.textContent = '❌ '+(r.error||'Error');
  }
}

// ── DRIVER PIN QUEUE ──────────────────────────────────────────────────────────
let driverQueue = [];

function addDriverToQueue() {
  const car    = $('dp-car').value.trim().toUpperCase();
  const driver = $('dp-driver').value.trim();
  const co     = $('dp-co').value.trim();
  const cls    = $('dp-class').value.trim();
  if (!car || !driver) { $('dp-queue-msg').textContent='Car number and driver name are required.'; return; }
  if (driverQueue.find(d=>d.car_number===car)) {
    $('dp-queue-msg').textContent='Car #'+car+' already in list.'; return;
  }
  $('dp-queue-msg').textContent='';
  driverQueue.push({car_number:car,driver_name:driver,co_driver:co,class:cls});
  $('dp-car').value=''; $('dp-driver').value=''; $('dp-co').value=''; $('dp-class').value='';
  $('dp-car').focus();
  renderDriverQueue();
}

function removeFromQueue(car) {
  driverQueue = driverQueue.filter(d=>d.car_number!==car);
  renderDriverQueue();
}

function renderDriverQueue() {
  const card = $('dp-queue-card');
  if (!driverQueue.length) { card.style.display='none'; return; }
  card.style.display='';
  $('dp-count').textContent='('+driverQueue.length+')';
  $('dp-queue-list').innerHTML = `<table class="pins-table">
    <thead><tr><th>Car</th><th>Driver</th><th>Co-Driver</th><th>Class</th><th></th></tr></thead>
    <tbody>${driverQueue.map(d=>`
    <tr>
      <td><b>#${d.car_number}</b></td>
      <td>${d.driver_name}</td>
      <td style="color:var(--fg2);font-size:.8rem">${d.co_driver||'—'}</td>
      <td style="font-size:.8rem">${d.class||'—'}</td>
      <td><button class="btn btn-outline btn-sm" style="padding:3px 8px;font-size:.7rem"
          onclick="removeFromQueue('${d.car_number}')">✕</button></td>
    </tr>`).join('')}</tbody></table>`;
}

function clearQueue() { driverQueue=[]; renderDriverQueue(); }

async function generatePins() {
  if (!driverQueue.length) return;
  const r = await api('generate_pins',{drivers:driverQueue});
  if (r.ok) {
    $('dp-gen-msg').textContent = `✅ ${r.logins.length} driver PIN${r.logins.length!==1?'s':''} generated`;
    driverQueue=[];
    renderDriverQueue();
    loadPins();
    setTimeout(()=>$('dp-gen-msg').textContent='',5000);
  } else {
    $('dp-gen-msg').textContent = '❌ '+(r.error||'Failed');
  }
}

async function loadPins() {
  const r = await api('list_pins');
  const wrap=$('pins-list');
  if (!r.pins?.length) { wrap.innerHTML='<div class="empty-state">No driver logins yet</div>'; return; }
  wrap.innerHTML=`<table class="pins-table">
    <thead><tr><th>Car</th><th>Driver</th><th>Co-Driver</th><th>Class</th><th>PIN</th></tr></thead>
    <tbody>${r.pins.map(p=>`
    <tr>
      <td><b>#${p.car_number}</b></td>
      <td>${p.driver_name}</td>
      <td style="color:var(--fg2);font-size:.8rem">${p.co_driver_name||'—'}</td>
      <td style="font-size:.8rem">${p.car_class||'—'}</td>
      <td class="pin-code">${p.pin}</td>
    </tr>`).join('')}</tbody></table>`;
}

async function addSection() {
  const r = await api('add_section',{code:$('as-code').value,name:$('as-name').value,
    distance:$('as-dist').value,min_time:$('as-min').value,leg:$('as-leg').value});
  if (r.ok) { $('as-msg').textContent='✅ Section added'; $('as-code').value=''; $('as-name').value=''; loadSections(); }
  else $('as-msg').textContent='Error: '+r.error;
}

async function addMarshal() {
  const r = await api('add_marshal',{name:$('am-name').value,username:$('am-user').value,
    password:$('am-pass').value||'Rally2026!',role:$('am-role').value,cp:$('am-cp').value});
  if (r.ok) { $('am-msg').textContent='✅ Marshal added'; $('am-name').value=''; $('am-user').value=''; }
  else $('am-msg').textContent='Error: '+r.error;
}

// ── Utility ───────────────────────────────────────────────────────────────────
function $(id) { return document.getElementById(id); }

// Enter key support
document.getElementById('m-pass')?.addEventListener('keydown',e=>e.key==='Enter'&&loginMarshal());
document.getElementById('d-pin')?.addEventListener('keydown',e=>e.key==='Enter'&&loginDriver());
document.getElementById('m-car')?.addEventListener('keydown',e=>e.key==='Enter'&&recordStart());
document.getElementById('m-car-ff')?.addEventListener('keydown',e=>e.key==='Enter'&&recordFF());
document.getElementById('dp-co')?.addEventListener('keydown',e=>e.key==='Enter'&&addDriverToQueue());
</script>
<script src="car_link.js?v=1"></script>
</body>
</html>
