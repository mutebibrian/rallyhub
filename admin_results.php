<?php
// ============================================================
// Rally Hub — Results, Penalties & Official Results Sheets
//  - Any event (event selector, defaults to the active event)
//  - Penalties per car per stage, from the 2026 FMU National Competition Rules
//  - Stage results, Leg classifications, Final classification (Leg 1 + Leg 2 + …)
//  - Printable sheets with the rally's logos and name
// Penalties are stored in rally_penalties and counted everywhere results are shown
// (public results page and Race Control leaderboard) through results_lib.php.
// ============================================================
session_start();

require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/rh_secrets.php';
require_once __DIR__ . '/results_lib.php';
require_once __DIR__ . '/rh_logos.php';
require_once __DIR__ . '/tc_lib.php';
require_once __DIR__ . '/auto_penalties_lib.php';
$ADMIN_PASS = (string)rh_secret('admin_password');

// --- Auth ---
if (isset($_POST['login_pass'])) {
    if ($ADMIN_PASS !== '' && hash_equals($ADMIN_PASS, (string)$_POST['login_pass'])) { session_regenerate_id(true); $_SESSION['admin'] = true; }
    else $login_error = true;
}
if (isset($_GET['logout'])) { session_destroy(); header('Location: admin_results.php'); exit; }
if (!empty($_SESSION['logged_in']) && in_array($_SESSION['role'] ?? '', ['admin', 'coc'], true)) $_SESSION['admin'] = true;
if (!($_SESSION['admin'] ?? false)) { showLogin($login_error ?? false); exit; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];

// Official printed at the foot of every sheet
define('CLERK_OF_COURSE', '');   // name printed under the Clerk of the Course signature on provisional classifications
// Championship points on the Provisional Classification (2026 FMU NCR, Art. 3.1, Tables 1 and 2). Last value = that place and below.
const PTS_NRC     = [50, 45, 40, 37, 34, 31, 29, 27, 25, 23, 21, 19, 17, 15, 13, 11, 9, 7, 5, 3];      // Table 1, FIA & National
const PTS_DIV     = [20, 15, 12, 10, 8, 7, 6, 5, 4, 3, 2, 2, 2, 2, 2, 1];                            // Table 2, Divisions / 2WD / CRC
const PTS_PS_NRC  = [10, 9, 8, 7, 6, 5, 4.5, 4, 3.5, 3, 2.5, 2, 1.5, 1, 1];                            // Table 1, Power Stage bonus NRC overall
const PTS_PS_2WD  = [7, 6, 5, 4.5, 4, 3.5, 3, 2.5, 2, 1.5, 1];                                         // Table 1, Power Stage bonus 2WD
const PTS_SPRINT  = [10, 8, 7, 6, 5, 4, 3, 2, 1];                                                  // Table 2, Overall Sprint Championship (9th and below: 1)
const PTS_PS_CRC  = PTS_PS_2WD;   // CRC runs the Power Stage too; the NCR table has no CRC column, so the 2WD bonus scale is used

// --- DB ---
$pdo = rh_new_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
rh_penalty_schema($pdo);
rh_tc_schema($pdo);
rh_auto_schema($pdo);
$RULES = rh_penalty_rules();

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// --- Event ---
$events = $pdo->query("SELECT id, event_name, event_date, status FROM rally_events ORDER BY event_date DESC, id DESC")->fetchAll();
$eventId = (int)($_POST['event_id'] ?? $_GET['event_id'] ?? 0);
if (!$eventId) {
    foreach ($events as $e) if (($e['status'] ?? '') === 'active') { $eventId = (int)$e['id']; break; }
    if (!$eventId && $events) $eventId = (int)$events[0]['id'];
}
$event = null; foreach ($events as $e) if ((int)$e['id'] === $eventId) $event = $e;

// --- Save / remove a penalty ---
$msg = ''; $msgOk = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!hash_equals($CSRF, (string)($_POST['csrf'] ?? ''))) { $msg = 'Form expired — reload the page and try again.'; $msgOk = false; }
    elseif ($_POST['action'] === 'add_penalty') {
        $sid  = (int)($_POST['section_id'] ?? 0);
        $car  = trim((string)($_POST['car_number'] ?? ''));
        $rule = (string)($_POST['rule'] ?? '');
        $qty  = ($_POST['quantity'] ?? '') === '' ? null : (float)$_POST['quantity'];
        $off  = max(1, min(3, (int)($_POST['offence'] ?? 1)));
        $secs = trim((string)($_POST['seconds'] ?? ''));
        $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 200);
        $ref    = mb_substr(trim((string)($_POST['decision_ref'] ?? '')), 0, 60);
        $chk = $pdo->prepare("SELECT section_code FROM rally_sections WHERE id = ? AND event_id = ?");
        $chk->execute([$sid, $eventId]);
        $code = $chk->fetchColumn();
        $r = $RULES[$rule] ?? null;
        if (!$code || !$r || !preg_match('/^[A-Za-z0-9]{1,10}$/', $car)) { $msg = 'Pick a stage, an offence and a car number.'; $msgOk = false; }
        else {
            // Amount from the rule; the official may type a different one (e.g. a Stewards' decision)
            $calc = 0;
            if (isset($r['fixed'])) $calc = $r['fixed'];
            elseif (isset($r['per'])) $calc = $r['per'] * ceil((float)$qty);
            elseif (isset($r['offence'])) $calc = $r['offence'][$off];
            elseif (isset($r['offence_per'])) $calc = $r['offence_per'][$off] * ceil((float)$qty);
            $seconds = $secs === '' ? $calc : (float)$secs;
            if (!empty($r['status'])) $seconds = 0;
            if ($seconds < 0 || $seconds > 36000) { $msg = 'Penalty must be between 0 and 10 hours.'; $msgOk = false; }
            elseif (empty($r['status']) && $seconds <= 0) { $msg = !empty($r['free']) ? 'Enter the time given in the decision.' : 'Enter the minutes / km/h / incidents so the penalty can be worked out.'; $msgOk = false; }
            else {
                if (isset($r['offence']) || isset($r['offence_per'])) $reason = trim(['', '1st', '2nd', '3rd'][$off] . ' offence. ' . $reason);
                $pdo->prepare("INSERT INTO rally_penalties (event_id, section_id, car_number, rule, quantity, seconds, reason, decision_ref, entered_by) VALUES (?,?,?,?,?,?,?,?,?)")
                    ->execute([$eventId, $sid, $car, $rule, $qty, $seconds, $reason, $ref, (string)($_SESSION['username'] ?? 'admin')]);
                $msg = "Saved: car $car, $code — " . $r['label'] . (!empty($r['status']) ? '' : ', ' . penfmt($seconds)) . '.';
            }
        }
    } elseif ($_POST['action'] === 'save_tc' || $_POST['action'] === 'fill_start') {
        $cid = (int)($_POST['control_id'] ?? 0);
        $c = null; foreach (rh_tc_controls($pdo, $eventId) as $x) if ((int)$x['id'] === $cid) $c = $x;
        if (!$c) { $msg = 'Pick a control.'; $msgOk = false; }
        else {
            $who = (string)($_SESSION['username'] ?? 'admin');
            $up = $pdo->prepare("INSERT INTO rally_tc_entries (event_id, tc_id, car_number, actual_time, waived, note, entered_by) VALUES (?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE actual_time = VALUES(actual_time), waived = VALUES(waived), note = VALUES(note), entered_by = VALUES(entered_by)");
            $del = $pdo->prepare("DELETE FROM rally_tc_entries WHERE tc_id = ? AND car_number = ?");
            $n = 0; $bad = [];
            if ($_POST['action'] === 'fill_start') {
                // Leg start: first car's actual start + interval, in start order, for cars with no time yet
                $first = rh_tc_parse_time((string)($_POST['first'] ?? ''), $c['date']);
                $gap = max(0, min(10, (int)($_POST['interval'] ?? 1)));
                $have = $pdo->prepare("SELECT car_number FROM rally_tc_entries WHERE tc_id = ? AND actual_time IS NOT NULL"); $have->execute([$cid]);
                $have = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
                if (!$first) { $msg = 'Type the first car\'s start time, e.g. 10:00.'; $msgOk = false; }
                else {
                    $order = array_values(array_filter(array_map('strval', (array)($_POST['order'] ?? [])), fn($x) => preg_match('/^[A-Za-z0-9]{1,10}$/', $x)));
                    foreach ($order as $i => $car) {
                        if (isset($have[$car])) continue;
                        $up->execute([$eventId, $cid, $car, date('Y-m-d H:i:s', strtotime($first) + $i * $gap * 60), 0, '', $who]); $n++;
                    }
                    $msg = "$n start times filled from {$c['tc_code']} first car " . substr($first, 11, 5) . " every $gap min. Check them against the start list.";
                }
            } else {
                foreach ((array)($_POST['t'] ?? []) as $car => $txt) {
                    $car = (string)$car; if (!preg_match('/^[A-Za-z0-9]{1,10}$/', $car)) continue;
                    $txt = trim((string)$txt); $waive = !empty($_POST['w'][$car]); $note = mb_substr(trim((string)($_POST['n'][$car] ?? '')), 0, 120);
                    $t = $txt === '' ? null : rh_tc_parse_time($txt, $c['date']);
                    if ($txt !== '' && !$t) { $bad[] = "#$car \"$txt\""; continue; }
                    if ($t === null && !$waive && $note === '') { $del->execute([$cid, $car]); continue; }
                    $up->execute([$eventId, $cid, $car, $t, $waive ? 1 : 0, $note, $who]); $n++;
                }
                $msg = "{$c['tc_code']}: saved." . ($bad ? ' Not understood (use 13:05): ' . implode(', ', $bad) : '');
                $msgOk = !$bad;
            }
        }
    } elseif ($_POST['action'] === 'set_interval') {
        $gap = (int)round(max(0, min(10, (float)($_POST['interval'] ?? 1))) * 60);
        $pdo->prepare("UPDATE rally_time_controls SET start_interval = ? WHERE id = ? AND event_id = ?")->execute([$gap, (int)($_POST['control_id'] ?? 0), $eventId]);
        $msg = 'Start interval saved: ' . ($gap % 60 ? round($gap / 60, 1) : $gap / 60) . ' min. Start times are worked out from the first car captured.';
    } elseif ($_POST['action'] === 'save_itin') {
        $upd = $pdo->prepare("UPDATE rally_time_controls SET target_seconds = ?, early_ok = ?, tc_name = ? WHERE id = ? AND event_id = ?");
        $bad = [];
        foreach ((array)($_POST['tg'] ?? []) as $id => $txt) {
            $txt = trim((string)$txt); $tg = null;
            if ($txt !== '') {
                if (!preg_match('/^(\d{1,2}):(\d{2})$/', $txt, $m) || (int)$m[2] > 59) { $bad[] = $txt; continue; }
                $tg = (int)$m[1] * 3600 + (int)$m[2] * 60;
            }
            $name = mb_substr(trim((string)($_POST['nm'][$id] ?? '')), 0, 100);
            if ($name === '') continue;
            $upd->execute([$tg, !empty($_POST['eo'][$id]) ? 1 : 0, $name, (int)$id, $eventId]);
        }
        $msg = 'Itinerary saved.' . ($bad ? ' Not understood (use h:mm, e.g. 0:40): ' . implode(', ', $bad) : '');
        $msgOk = !$bad;
    } elseif (in_array($_POST['action'], ['auto_apply', 'auto_dismiss', 'auto_apply_all'], true)) {
        // Penalties found automatically: apply or dismiss (key = the finding's id)
        [$aSec, $aDev] = rh_results_load($pdo, $eventId);
        $found = rh_auto_detect($pdo, $eventId, $aSec, $aDev);
        $who = (string)($_SESSION['username'] ?? 'admin');
        $key = (string)($_POST['key'] ?? '');
        if ($_POST['action'] === 'auto_apply_all') {
            $n = 0; foreach ($found as $k => $f) if (rh_auto_apply($pdo, $eventId, $k, $f, $who)) $n++;
            $msg = $n ? "$n penalt" . ($n === 1 ? 'y' : 'ies') . ' applied.' : 'Nothing to apply.';
        } elseif (!isset($found[$key])) { $msg = 'That item is no longer found — reload the page.'; $msgOk = false; }
        elseif ($_POST['action'] === 'auto_dismiss') { rh_auto_dismiss($pdo, $eventId, $key, $who); $msg = 'Dismissed: it will not be applied.'; }
        elseif (rh_auto_apply($pdo, $eventId, $key, $found[$key], $who)) $msg = 'Penalty applied: car ' . $found[$key]['car'] . '.';
        else { $msg = 'This one cannot be applied automatically (Stewards decide, or it is already decided).'; $msgOk = false; }
    } elseif ($_POST['action'] === 'auto_setting') {
        $on = !empty($_POST['auto_apply']) ? 1 : 0;
        $pdo->prepare("INSERT INTO rally_auto_settings (event_id, auto_apply) VALUES (?, ?) ON DUPLICATE KEY UPDATE auto_apply = VALUES(auto_apply), last_run = NULL")->execute([$eventId, $on]);
        $msg = $on ? 'Automatic penalties ON: penalties found are applied straight away (check this tab during the rally).' : 'Automatic penalties OFF: penalties found wait here for you to apply.';
    } elseif ($_POST['action'] === 'void_penalty') {
        $pdo->prepare("UPDATE rally_penalties SET voided_at = NOW(), voided_by = ? WHERE id = ? AND event_id = ? AND voided_at IS NULL")
            ->execute([(string)($_SESSION['username'] ?? 'admin'), (int)$_POST['id'], $eventId]);
        $msg = 'Penalty removed.';
    } elseif ($_POST['action'] === 'sheet_signature') {
        // Signature image of an official for the printed results sheet (stored per event)
        $role = (string)($_POST['role'] ?? '');
        $ROLES = ['stw' => 'Chairman of the Stewards', 'obs' => 'Observer', 'cst' => 'Club Steward'];
        $pdo->exec("CREATE TABLE IF NOT EXISTS rh_sheet_settings (event_id INT NOT NULL, k VARCHAR(40) NOT NULL, v VARCHAR(255) NOT NULL DEFAULT '', PRIMARY KEY (event_id, k))");
        $q = $pdo->prepare("SELECT v FROM rh_sheet_settings WHERE event_id = ? AND k = ?");
        if (!isset($ROLES[$role])) { $msg = 'Unknown signature.'; $msgOk = false; }
        elseif (!empty($_POST['remove'])) {
            $q->execute([$eventId, 'sig_' . $role]); $old = (string)$q->fetchColumn();
            $pdo->prepare("DELETE FROM rh_sheet_settings WHERE event_id = ? AND k = ?")->execute([$eventId, 'sig_' . $role]);
            if ($old !== '' && preg_match('#^uploads/signatures/[a-z0-9_]+\.(png|jpg|webp)$#', $old)) @unlink(__DIR__ . '/' . $old);
            $msg = $ROLES[$role] . ': signature removed.';
        } else {
            $f = $_FILES['sig'] ?? null;
            $info = ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && $f['size'] <= 2 * 1024 * 1024) ? @getimagesize($f['tmp_name']) : false;
            $ext = $info ? ([IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2]] ?? null) : null;
            if (!$ext) { $msg = 'Signature not saved: upload a PNG, JPG or WEBP picture under 2 MB.'; $msgOk = false; }
            else {
                $dir = __DIR__ . '/uploads/signatures'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
                $name = 'uploads/signatures/ev' . $eventId . '_' . $role . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
                if (!@move_uploaded_file($f['tmp_name'], __DIR__ . '/' . $name)) { $msg = 'Signature not saved: the server could not store the file.'; $msgOk = false; }
                else {
                    $q->execute([$eventId, 'sig_' . $role]); $old = (string)$q->fetchColumn();
                    $pdo->prepare("REPLACE INTO rh_sheet_settings (event_id, k, v) VALUES (?, ?, ?)")->execute([$eventId, 'sig_' . $role, $name]);
                    if ($old !== '' && preg_match('#^uploads/signatures/[a-z0-9_]+\.(png|jpg|webp)$#', $old)) @unlink(__DIR__ . '/' . $old);
                    $msg = $ROLES[$role] . ': signature saved.';
                }
            }
        }
    }
    // Back to the same view (a page refresh does not post again)
    $_SESSION['ar_msg'] = [$msg, $msgOk];
    $back = (string)($_POST['back'] ?? '');
    header('Location: admin_results.php?' . (preg_match('/^[A-Za-z0-9_=&%.-]*$/', $back) && $back !== '' ? $back : 'event_id=' . $eventId));
    exit;
}
if (isset($_SESSION['ar_msg'])) { [$msg, $msgOk] = $_SESSION['ar_msg']; unset($_SESSION['ar_msg']); }

// --- Results (shared engine: same numbers as the public results page) ---
if ($eventId) rh_auto_run($pdo, $eventId);   // applies new findings when automatic penalties are ON
$sections = $devices = $results = $orphans = [];
if ($eventId) [$sections, $devices, $results, $orphans] = rh_results_load($pdo, $eventId);
// Only crews on the entry list (Cars / Crews) are classified: tracker or marshal-app times of
// other car numbers (test devices, typing mistakes) are left off and listed in a note.
$notEntered = [];
$ENTRY = rh_entry_list($pdo);
if ($ENTRY && $eventId) {
    foreach ($results as $sid => $rows) foreach ($rows as $k => $r) {
        $n = trim((string)($r['car_number'] ?? ''));
        if (!isset($ENTRY[$n])) { $notEntered[$n] = 1; unset($results[$sid][$k]); }
    }
    $devices = array_values(array_filter($devices, fn($d) => isset($ENTRY[trim((string)($d['car_number'] ?? ''))])));
    ksort($notEntered, SORT_NATURAL);
}
$secById = []; $legs = [];
foreach ($sections as $s) { $secById[(int)$s['id']] = $s; $legs[(int)($s['day_number'] ?: 1)][] = $s; }
ksort($legs);
$multiLeg = count($legs) > 1;

$penList = [];
if ($eventId) {
    $q = $pdo->prepare("SELECT p.*, rs.section_code FROM rally_penalties p LEFT JOIN rally_sections rs ON rs.id = p.section_id WHERE p.event_id = ? AND p.voided_at IS NULL ORDER BY rs.day_number, rs.sort_order, p.id");
    $q->execute([$eventId]);
    $penList = $q->fetchAll();
}
$orphanIds = array_map(fn($o) => (int)$o['id'], $orphans);

// --- Branding: rally name and logos for the sheets ---
$branding = [];
try { $q = $pdo->prepare("SELECT * FROM rally_branding WHERE event_id = ? LIMIT 1"); $q->execute([$eventId]); $branding = $q->fetch() ?: []; } catch (Exception $e) {}
$RALLY_NAME = trim((string)($event['event_name'] ?? '')) ?: (trim((string)($branding['championship_name'] ?? '')) ?: 'Rally Results');
$subBits = [];
if (!empty($branding['championship_name']) && $branding['championship_name'] !== $RALLY_NAME) $subBits[] = $branding['championship_name'];
if (!empty($branding['venue'])) $subBits[] = $branding['venue'];
$subBits[] = !empty($branding['date_range']) ? $branding['date_range'] : (!empty($event['event_date']) ? date('j F Y', strtotime($event['event_date'])) : '');
$RALLY_SUB = implode(' · ', array_filter($subBits));
function brandingImgSrc($filename) {
    if (empty($filename) || !preg_match('/^[A-Za-z0-9._-]+$/', $filename)) return null;
    return is_file(__DIR__ . '/uploads/' . $filename) ? 'uploads/' . rawurlencode($filename) : null;
}
// The same three logos as the public results page: rally, organising club, championship.
// Each: the file saved in branding, else the event's own file in uploads/ (as Results Entry saves it).
function eventLogo(array $names) {
    foreach ($names as $f) { $src = brandingImgSrc($f); if ($src) return $src . '?v=' . filemtime(__DIR__ . '/uploads/' . $f); }
    return null;
}
$_ext = ['png', 'jpg', 'jpeg', 'webp'];
$_byEvent = fn($prefix) => array_map(fn($e) => $prefix . $eventId . '.' . $e, $_ext);
$rallyLogo = eventLogo(array_merge([$branding['logo_path'] ?? ''], $_byEvent('rally_logo_'))) ?: LOGO_NRC;
$clubLogo  = eventLogo(array_merge([$branding['club_logo_path'] ?? ''], $_byEvent('club_logo_'),
                 stripos((string)($event['event_name'] ?? ''), 'MOSAC') !== false ? ['club_logo_mosac.png'] : []));
$champLogo = eventLogo(array_merge([$branding['championship_logo_path'] ?? ''], $_byEvent('champ_logo_'))) ?: LOGO_FMU;

// --- Formatting ---
function ofmt($sec) {   // 0:02:16.20
    if ($sec === null || $sec < 0) return '-';
    $sec = round($sec, 2);
    $h = (int)($sec / 3600);
    $m = (int)(fmod($sec, 3600) / 60);
    $s = round($sec - $h * 3600 - $m * 60, 2);
    if ($s >= 60) { $s -= 60; $m++; }
    if ($m >= 60) { $m -= 60; $h++; }
    return sprintf('%d:%02d:%05.2f', $h, $m, $s);
}
function hms($sec, $blankZero = false) {   // 02:07:02 (Provisional Classification)
    if ($sec === null || $sec < 0 || ($blankZero && $sec < 0.5)) return '';
    $t = (int)round($sec); $h = intdiv($t, 3600);
    return $h ? sprintf('%02d:%02d:%02d', $h, intdiv($t % 3600, 60), $t % 60) : sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
}
function pts(array $scale, $pos) { return ($pos === '' || $pos === null || $pos < 1) ? 0 : $scale[min((int)$pos, count($scale)) - 1]; }
function nat3($n) { $c = strtoupper(trim((string)$n)) ?: 'UGA'; return ['UG' => 'UGA', 'KE' => 'KEN', 'TZ' => 'TZA', 'TAN' => 'TZA', 'RW' => 'RWA', 'BI' => 'BDI', 'SS' => 'SSD', 'CD' => 'COD'][$c] ?? $c; }
function odiff($sec) {
    if ($sec === null || abs($sec) < 0.005) return '-';
    $sec = round(abs($sec), 2);
    $h = (int)($sec / 3600);
    $m = (int)(fmod($sec, 3600) / 60);
    $s = round($sec - $h * 3600 - $m * 60, 2);
    if ($s >= 60) { $s -= 60; $m++; }
    if ($m >= 60) { $m -= 60; $h++; }
    return $h ? sprintf('+%d:%02d:%05.2f', $h, $m, $s) : sprintf('+%d:%05.2f', $m, $s);
}
function rstfmt($sec) { $t = (int)round((float)$sec); return '+' . intdiv($t, 60) . ':' . sprintf('%02d', $t % 60); }   // restart penalty "+10:00" / "+5:00"
function penfmt($sec) {   // "10 s" / "1:30 min"
    $sec = (float)$sec;
    if ($sec <= 0) return '-';
    if ($sec < 60) return rtrim(rtrim(number_format($sec, 1), '0'), '.') . ' s';
    $m = (int)($sec / 60); $s = $sec - $m * 60;
    return $m . ':' . sprintf('%02d', (int)round($s)) . ' min';
}
function qty($q) { return rtrim(rtrim((string)$q, '0'), '.'); }
function nat_html($n) {
    $code = strtoupper(trim((string)$n)) ?: 'UG';
    if ($code === 'UG' || $code === 'UGA') return '<img src="' . UGA_FLAG_B64 . '" alt="UGA" title="Uganda" style="height:12px;width:20px;object-fit:cover;vertical-align:middle;border:1px solid #ccc">';
    $map = ['KE' => 'KEN', 'TZ' => 'TAN', 'RW' => 'RWA'];
    return h($map[$code] ?? $code);
}
function grpdiv($r) { return trim(implode(' / ', array_filter([(string)($r['class'] ?? ''), (string)($r['division'] ?? '')], fn($x) => $x !== '' && $x !== '—'))); }
function vehicle($r) { return trim((string)($r['car_model'] ?? '') ?: (string)($r['vehicle_name'] ?? '')); }
function statusText($st) { return $st === 'dnf' ? 'Retired' : ($st === 'classified' ? 'No time' : strtoupper((string)$st)); }
function penItems($items) {   // small lines listing each penalty
    $o = '';
    foreach ($items as $it) $o .= '<span class="pitem">' . h($it['label']) . ($it['seconds'] > 0 ? ' +' . h(penfmt($it['seconds'])) : '') . ' <small>' . h($it['art']) . (isset($it['section_code']) ? ' · ' . h($it['section_code']) : '') . '</small></span>';
    return $o;
}

// --- Classifications ---
/** One stage: every car, fastest first (time + penalties), then retired / no time. */
function stageRows(array $results, int $sid): array {
    $by = [];
    $tot = fn($x) => (float)$x['time_seconds'] + (float)$x['penalty_seconds'];
    foreach ($results[$sid] ?? [] as $r) {
        $n = (string)($r['car_number'] ?? ''); if ($n === '') continue;
        $p = $by[$n] ?? null;
        if (!$p || ($p['status'] !== 'classified' && $r['status'] === 'classified')
            || ($r['status'] === 'classified' && $p['status'] === 'classified' && $r['time_seconds'] !== null && ($p['time_seconds'] === null || $tot($r) < $tot($p)))) $by[$n] = $r;
    }
    $rows = [];
    foreach ($by as $n => $r) {
        $ok = $r['status'] === 'classified' && $r['time_seconds'] !== null;
        $rows[] = $r + ['car_number' => (string)$n, 'ok' => $ok, 'grand' => $ok ? $tot($r) : null];
    }
    usort($rows, fn($a, $b) => $b['ok'] <=> $a['ok'] ?: ($a['ok'] ? $a['grand'] <=> $b['grand'] : strnatcmp($a['car_number'], $b['car_number'])));
    $pos = 0; $lead = $prev = null;
    foreach ($rows as &$r) {
        if (!$r['ok']) { $r['pos'] = ''; continue; }
        $r['pos'] = ++$pos;
        $r['dfl'] = $lead === null ? null : $r['grand'] - $lead;
        $r['dpv'] = $prev === null ? null : $r['grand'] - $prev;
        $lead ??= $r['grand']; $prev = $r['grand'];
    }
    return $rows;
}
/** Classification over a set of stages (one leg, or the whole rally), with each leg's total. */
function classRows(array $results, array $secs, array $devices, array $legs, string $cls = 'All'): array {   // $cls '*' = every car, CRC included
    // only stages already run (someone has a time on them): before the rally, or part-way
    // through, cars are not listed as having "no time" on stages nobody has driven yet
    $run = fn($s) => !empty($results[$s['id']]);
    $secs = array_values(array_filter($secs, $run));
    foreach ($legs as $ln => $ls) { $legs[$ln] = array_values(array_filter($ls, $run)); if (!$legs[$ln]) unset($legs[$ln]); }
    $last = end($secs); if (!$last) return [];
    $rows = overallRows($results, $secs, $devices, $cls, (int)$last['id'], false);
    // Cars with no result at all on these stages did not take part: leave them off
    $rows = array_values(array_filter($rows, fn($r) => $r['stages'] > 0 || !empty($r['out_status'])));
    $pos = 0; $lead = $prev = null;
    foreach ($rows as &$r) {
        $r['legs'] = [];
        foreach ($legs as $ln => $ls) {
            $sum = null;
            foreach ($ls as $s) if (isset($r['stage_times'][$s['id']])) $sum = ($sum ?? 0) + $r['stage_times'][$s['id']]['time'] + $r['stage_times'][$s['id']]['penalty'];
            $r['legs'][$ln] = $sum;
        }
        $r['ok'] = !$r['out'] && !$r['missing'];
        if (!$r['ok']) { $r['pos'] = ''; continue; }
        $r['pos'] = ++$pos;
        $r['dfl'] = $lead === null ? null : round($r['grand_total'] - $lead, 2);
        $r['dpv'] = $prev === null ? null : round($r['grand_total'] - $prev, 2);
        $lead ??= $r['grand_total']; $prev = $r['grand_total'];
    }
    return $rows;
}
function outText($r) {
    if (!empty($r['out_status'])) return statusText($r['out_status']) . ($r['out_at'] ? ' ' . $r['out_at'] : '');
    if (!empty($r['missing'])) return 'No time: ' . implode(', ', $r['missing']);
    return 'Not classified';
}
function legsLabel($legs) { return implode(' + ', array_map(fn($l) => 'Leg ' . $l, $legs)); }

// --- What to show ---
$view = $_GET['view'] ?? 'stage';
$SPRINT_EV = stripos((string)($event['event_name'] ?? ''), 'sprint') !== false;
if (!in_array($view, ['stage', 'leg', 'final', 'penalties', 'print', 'tc', 'itinerary', 'auto'], true)) $view = 'stage';
// Time controls: due times from each car's actual times
$TC = $eventId ? rh_tc_compute($pdo, $eventId, array_map(fn($d) => (string)$d['car_number'], $devices)) : ['controls' => [], 'grid' => [], 'penalties' => [], 'maxlate' => []];
$tcById = []; foreach ($TC['controls'] as $c) $tcById[(int)$c['id']] = $c;
$selTc = (int)($_GET['tc'] ?? 0);
if (!isset($tcById[$selTc])) {   // first control still missing times, else the first
    $selTc = 0;
    foreach ($TC['controls'] as $c) { $done = 0; foreach ($TC['grid'] as $g) if (($g[$c['id']]['actual'] ?? null) !== null) $done++; if ($done < count($devices)) { $selTc = (int)$c['id']; break; } }
    if (!$selTc && $TC['controls']) $selTc = (int)$TC['controls'][0]['id'];
}
// TC penalties listed with the others (sheet and Penalties tab)
$tcPenRows = [];
foreach ($TC['penalties'] as $t) $tcPenRows[] = ['id' => 0, 'tc' => true, 'section_code' => 'TC ' . $t['code'], 'car_number' => $t['car_number'], 'rule' => $t['rule'],
    'quantity' => $t['minutes'], 'seconds' => $t['seconds'], 'reason' => $t['flag'] ? 'Maximum lateness (Art. 45.1): ' . $t['flag'] . ' — lateness counted as 30 min' : '',
    'decision_ref' => '', 'entered_by' => 'TC times', 'created_at' => null];
$allPens = array_merge($tcPenRows, $penList);
// Penalties found automatically (tracker, start times, time controls)
$AUTO = $eventId ? rh_auto_detect($pdo, $eventId, $sections, $devices, $TC) : [];
$autoPending = count(array_filter($AUTO, fn($f) => $f['state'] === ''));
$autoSet = $eventId ? rh_auto_settings($pdo, $eventId) : ['auto_apply' => false];
$selSid = (int)($_GET['section_id'] ?? 0);
if (!isset($secById[$selSid])) {   // latest stage with results, else the first
    $selSid = 0;
    foreach ($sections as $s) if (!empty($results[$s['id']])) $selSid = (int)$s['id'];
    if (!$selSid && $sections) $selSid = (int)$sections[0]['id'];
}
$selLeg = (int)($_GET['leg'] ?? 0); if (!isset($legs[$selLeg])) $selLeg = (int)(array_key_first($legs) ?? 1);

// --- Print sheets ---
$sheets = []; $ps = 'all';
if ($view === 'print') {
    $ps = (string)($_GET['psheet'] ?? 'all');
    // Sprint sheet (two lanes, Loop 1 / Loop 2), laid out like the FMU sprint classification
    if ($ps === 'sprint' && stripos((string)($event['event_name'] ?? ''), 'sprint') !== false) require __DIR__ . '/sprint_sheet.php';
    $stageSheet = function ($s) use ($results, $multiLeg) {
        $d = (float)($s['distance_km'] ?? 0);
        return ['mode' => 'stage', 'title' => 'Unofficial Classification — FMU ALL',
                'sub' => 'Stage Results — ' . trim($s['section_code'] . ' ' . ($s['section_name'] ?? '')) . ($d > 0 ? ' (' . rtrim(rtrim(number_format($d, 2), '0'), '.') . ' km)' : '') . ($multiLeg ? ' · Leg ' . (int)($s['day_number'] ?: 1) : ''),
                'rows' => stageRows($results, (int)$s['id'])];
    };
    $legSheet = function ($ln) use ($results, $devices, $legs) {
        return ['mode' => 'leg', 'title' => 'Unofficial Classification — FMU ALL', 'sub' => 'End of Leg ' . $ln . ' — ' . implode(' · ', array_column($legs[$ln], 'section_code')),
                'rows' => classRows($results, $legs[$ln], $devices, [$ln => $legs[$ln]]), 'legs' => [$ln]];
    };
    $finalSheet = function () use ($results, $devices, $legs, $sections, $multiLeg) {
        return ['mode' => 'final', 'title' => 'Unofficial Classification — FMU ALL', 'sub' => 'Overall after all stages — ' . ($multiLeg ? legsLabel(array_keys($legs)) : implode(' · ', array_column($sections, 'section_code'))),
                'rows' => classRows($results, $sections, $devices, $legs), 'legs' => array_keys($legs)];
    };
    // Provisional classifications per championship category, at the end of the rally (signed by the Clerk of the Course)
    // A stand-alone sprint (event name contains "Sprint") is scored for the Sprint championships only (NCR Art. 7.2.1, 7.4, 7.5,
    // Table 2): overall Sprint (every crew, CRC and 2WD included), 2WD Sprint, CRC Sprint. Divisions are NRC-only (Art. 7.1).
    $IS_SPRINT = stripos((string)($event['event_name'] ?? ''), 'sprint') !== false;
    if ($IS_SPRINT) $PROV = ['sprint' => ['All', 'FMU Sprint Championship'], '2wd' => ['2WD', 'FMU Sprint 2WD'], 'crc' => ['CRC', 'FMU CRC Sprint'], 'xcars' => ['X Cars', 'FIA X Cars']];
    else $PROV = ['nrc' => ['NRC', 'FMU NRC'], 'prem' => ['Prem', 'FMU NRC Premier'], 'div1' => ['Div.1', 'FMU NRC Div.1'], 'div2' => ['Div.2', 'FMU NRC Div.2'], '2wd' => ['2WD', 'FMU NRC 2WD'], 'crc' => ['CRC', 'FMU CRC']];
    $provSheet = function ($key) use ($results, $devices, $legs, $sections, $multiLeg, $PROV) {
        [$cat, $label] = $PROV[$key];
        $rows = array_values(array_filter(classRows($results, $sections, $devices, $legs, '*'), fn($r) => rh_in_category($r, $cat)));   // '*': CRC cars too (the plain overall leaves them out)
        $pos = 0; $lead = $prev = null;   // positions within the category
        foreach ($rows as &$r) {
            if (!$r['ok']) { $r['pos'] = ''; continue; }
            $r['pos'] = ++$pos;
            $r['dfl'] = $lead === null ? null : round($r['grand_total'] - $lead, 2);
            $r['dpv'] = $prev === null ? null : round($r['grand_total'] - $prev, 2);
            $lead ??= $r['grand_total']; $prev = $r['grand_total'];
        }
        unset($r);
        return ['mode' => 'final', 'prov' => true, 'title' => 'Provisional Classification — ' . $label,
                'sub' => 'End of rally — ' . ($multiLeg ? legsLabel(array_keys($legs)) : implode(' · ', array_column($sections, 'section_code'))), 'rows' => $rows, 'legs' => array_keys($legs)];
    };
    $penSheet = ['mode' => 'penalties', 'title' => 'Penalties Applied', 'sub' => '2026 FMU National Competition Rules', 'rows' => $allPens];
    // Provisional Classification document (portrait, like the FMU's printed sheet): categories one after another,
    // split into pages; columns Ord N Drivers Clas Team Car Time Pen Total Diff + championship points
    $psSec = null; foreach ($sections as $s) if (stripos((string)($s['section_name'] ?? ''), 'power') !== false) $psSec = $s;
    $provDoc = function (array $keys) use ($provSheet, $PROV, $psSec, $results, $IS_SPRINT) {
        $blocks = [];
        foreach ($keys as $k) {
            $rows = $provSheet($k)['rows'];
            [$cat] = $PROV[$k];
            // Power Stage bonus: order on the Power Stage among the category's classified cars (NCR Art. 3.1.1b)
            $psScale = $IS_SPRINT ? null : (['NRC' => PTS_PS_NRC, '2WD' => PTS_PS_2WD, 'CRC' => PTS_PS_CRC][$cat] ?? null);   // Power Stage bonus: national rallies only (Table 1)
            $psPos = [];
            if ($psScale && $psSec) {
                $okCars = []; foreach ($rows as $r) if ($r['ok']) $okCars[(string)$r['car_number']] = true;
                $n = 0; foreach (stageRows($results, (int)$psSec['id']) as $sr) if ($sr['ok'] && isset($okCars[(string)$sr['car_number']])) $psPos[(string)$sr['car_number']] = ++$n;
            }
            foreach ($rows as &$r) {
                $r['p_rally'] = $r['ok'] ? pts($IS_SPRINT && $cat === 'All' ? PTS_SPRINT : ($cat === 'NRC' ? PTS_NRC : PTS_DIV), $r['pos']) : 0;
                $r['p_ps'] = $psScale && isset($psPos[(string)$r['car_number']]) ? pts($psScale, $psPos[(string)$r['car_number']]) : 0;
            }
            unset($r);
            $blocks[] = ['label' => $PROV[$k][1], 'rows' => $rows];
        }
        // Paginate: about 40 lines fit under the header of a portrait page; a category title + column heads takes 4
        $pages = [[]]; $used = 0; $CAP = 40;
        foreach ($blocks as $b) {
            $rows = $b['rows']; $first = true;
            do {
                if ($used + 4 + min(3, max(1, count($rows))) > $CAP && $pages[count($pages) - 1]) { $pages[] = []; $used = 0; }
                $take = max(1, $CAP - $used - 4);
                $part = array_splice($rows, 0, $take);
                $pages[count($pages) - 1][] = ['label' => $b['label'] . ($first ? '' : ' (continued)'), 'rows' => $part];
                $used += 4 + max(1, count($part)); $first = false;
            } while ($rows);
        }
        $out = []; $n = count($pages);
        foreach ($pages as $i => $bl) $out[] = ['mode' => 'provdoc', 'page' => $i + 1, 'pages' => $n, 'blocks' => $bl, 'title' => 'Provisional Classification', 'sub' => ''];
        return $out;
    };
    if (preg_match('/^ss(\d+)$/', $ps, $m) && isset($secById[(int)$m[1]])) $sheets[] = $stageSheet($secById[(int)$m[1]]);
    elseif (preg_match('/^leg(\d+)$/', $ps, $m) && isset($legs[(int)$m[1]])) { foreach ($legs[(int)$m[1]] as $s) $sheets[] = $stageSheet($s); $sheets[] = $legSheet((int)$m[1]); }
    elseif (preg_match('/^legc(\d+)$/', $ps, $m) && isset($legs[(int)$m[1]])) $sheets[] = $legSheet((int)$m[1]);
    elseif ($ps === 'final') $sheets[] = $finalSheet();
    elseif (preg_match('/^prov_(\w+)$/', $ps, $m) && isset($PROV[$m[1]])) $sheets = $provDoc([$m[1]]);
    elseif ($ps === 'prov_all' && $sections) $sheets = $provDoc(array_keys($PROV));
    elseif ($ps === 'penalties') $sheets[] = $penSheet;
    elseif ($sections) {
        $ps = 'all';
        foreach ($legs as $ln => $ls) { foreach ($ls as $s) $sheets[] = $stageSheet($s); if ($multiLeg) $sheets[] = $legSheet($ln); }
        $sheets[] = $finalSheet();
        $sheets = array_merge($sheets, $provDoc(array_keys($PROV)));
        if ($allPens) $sheets[] = $penSheet;
    }
}
$base = 'event_id=' . $eventId;
$backQS = $_SERVER['QUERY_STRING'] ?? '';
$drvBy = []; foreach ($devices as $d) $drvBy[(string)$d['car_number']] ??= $d;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($RALLY_NAME) ?> — Results &amp; Penalties</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Barlow','Segoe UI',sans-serif;background:#F0EDE6;color:#1A1D23;min-height:100vh}
header{background:#fff;padding:10px 24px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;border-bottom:1px solid rgba(0,0,0,.08);box-shadow:0 1px 8px rgba(0,0,0,.05);position:sticky;top:0;z-index:50}
header h1{font-family:'Barlow Condensed',sans-serif;font-size:19px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#111318;display:flex;align-items:center;gap:14px}
header h1 img{height:32px;width:auto}
header .ev-logos{display:flex;align-items:center;gap:12px}
header .ev-logos img{height:40px;width:auto;max-width:90px;object-fit:contain}
@media (max-width:700px){header .ev-logos img{height:30px}}
header .hbtns{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
header a{color:#6B7280;font-family:'Barlow Condensed',sans-serif;font-weight:600;letter-spacing:.06em;text-transform:uppercase;font-size:13px;text-decoration:none}
header a:hover{color:#D9831E}
header select{font:inherit;font-size:13px;padding:6px 8px;border-radius:6px;border:1px solid #d0d7de;background:#fff;max-width:280px}
a.hprint{background:#116329;color:#fff;padding:7px 14px;border-radius:5px;font-weight:700}
a.hprint:hover{color:#fff;background:#0d4f21}
.container{max-width:1200px;margin:0 auto;padding:20px 16px}
.tabs{display:flex;gap:8px;margin-bottom:12px;flex-wrap:wrap;align-items:center}
.tabs .lbl{font-family:'Barlow Condensed',sans-serif;font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#6B7280;min-width:52px}
.tab{padding:7px 14px;border-radius:8px;border:1px solid rgba(0,0,0,.10);background:#fff;color:#4B5563;font-family:'Barlow Condensed',sans-serif;text-transform:uppercase;text-decoration:none;font-size:13px;font-weight:600;letter-spacing:.5px}
.tab.active{background:#D9831E;color:#fff;border-color:#D9831E}
.tab.sum{background:#FEF3E2;border-color:#f0c58a;color:#8a4d00}
.tab.sum.active{background:#8a4d00;color:#fff;border-color:#8a4d00}
.msg{padding:10px 16px;border-radius:6px;margin-bottom:16px;font-size:14px;font-weight:600}
.msg.ok{background:#dafbe1;color:#116329;border:1px solid #82cfaa}
.msg.err{background:#ffebe9;color:#82071e;border:1px solid #ff8182}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;overflow:hidden;margin-bottom:24px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
.card-head{border-top:3px solid #D9831E;border-bottom:1px solid rgba(0,0,0,.08);padding:12px 16px;font-family:'Barlow Condensed',sans-serif;font-size:14px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.card-head span{color:#111318}
.tw{overflow-x:auto}
table.admin-tbl{width:100%;border-collapse:collapse;font-size:13px}
table.admin-tbl th{background:#F7F4EF;font-family:'Barlow Condensed',sans-serif;padding:8px 10px;text-align:left;font-size:11px;letter-spacing:.8px;text-transform:uppercase;color:#57606a;border-bottom:1px solid #d0d7de;white-space:nowrap}
table.admin-tbl td{padding:8px 10px;border-bottom:1px solid #eaeef2;color:#1a1a2e;vertical-align:top}
table.admin-tbl tr:hover td{background:#FEF3E2}
table.admin-tbl tr.out td{color:#8b949e}
table.admin-tbl .r{text-align:right}
.pos{font-weight:800;color:#c77800;width:36px}
.car{font-weight:700;color:#111318;white-space:nowrap}
.time{font-family:monospace;color:#116329;font-weight:600;white-space:nowrap}
.gap{font-family:monospace;color:#57606a;font-size:12px;white-space:nowrap}
.pen{color:#c0392b;font-family:monospace;font-weight:600;white-space:nowrap}
.pitem{display:block;font-size:11px;color:#c0392b;line-height:1.35;white-space:nowrap}
.pitem small{color:#6B7280}
.note{font-size:12px;color:#6B7280}
.edit-btn{background:#fff;border:1px solid #d0d7de;border-radius:4px;color:#57606a;padding:4px 10px;cursor:pointer;font-size:12px;white-space:nowrap}
.edit-btn:hover{border-color:#D9831E;color:#D9831E}
.del-btn{background:#fff;border:1px solid #f1b0ad;border-radius:4px;color:#c0392b;padding:3px 9px;cursor:pointer;font-size:12px}
.badge-n{background:#c0392b;color:#fff;border-radius:9px;padding:0 6px;font-size:11px;margin-left:4px}
.add-main{background:#D9831E;color:#fff;border:none;border-radius:8px;padding:8px 16px;font-weight:700;cursor:pointer;font-size:13px;font-family:'Barlow Condensed',sans-serif;letter-spacing:.05em;text-transform:uppercase}
.empty{padding:18px;text-align:center;color:#6B7280}
.warn{background:#FFF7E6;border:1px solid #f0c58a;color:#8a4d00;border-radius:8px;padding:10px 14px;margin-bottom:16px;font-size:13px;line-height:1.5}
.modal-bg{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:100;align-items:center;justify-content:center;padding:12px}
.modal-bg.open{display:flex}
.modal{background:#fff;border:1px solid #d0d7de;border-radius:10px;padding:22px;width:470px;max-width:100%;max-height:95vh;overflow:auto;box-shadow:0 8px 24px rgba(0,0,0,.15)}
.modal h3{font-size:16px;margin-bottom:14px;color:#1a1a2e}
.form-group{margin-bottom:12px}
.form-group label{display:block;font-size:12px;color:#57606a;margin-bottom:5px;text-transform:uppercase;letter-spacing:.5px}
.form-group input,.form-group select{width:100%;background:#f6f8fa;border:1px solid #d0d7de;border-radius:5px;color:#1a1a2e;padding:8px 10px;font-size:14px}
.form-group input:focus,.form-group select:focus{outline:none;border-color:#D9831E;background:#fff;box-shadow:0 0 0 3px #FEF3E2}
.row2{display:flex;gap:10px}.row2>.form-group{flex:1;min-width:0}
.rule-help{font-size:12px;color:#8a4d00;background:#FEF3E2;border-radius:6px;padding:7px 10px;margin:-4px 0 12px}
.calc{font-size:14px;color:#116329;font-weight:700;margin:-4px 0 12px;min-height:1px}
.btn-row{display:flex;gap:8px;justify-content:flex-end;margin-top:4px}
.btn{padding:8px 18px;border-radius:8px;font-family:'Barlow Condensed',sans-serif;letter-spacing:.05em;text-transform:uppercase;border:none;cursor:pointer;font-size:13px;font-weight:600}
.btn-save{background:#D9831E;color:#fff}.btn-cancel{background:#f6f8fa;color:#57606a;border:1px solid #d0d7de}

/* --- Official sheets --- */
@page{size:11in 8.5in;margin:10mm 13mm}
.print-toolbar{background:#116329;color:#fff;padding:12px 20px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;border-radius:0 0 8px 8px;margin-bottom:20px}
.print-toolbar .pbtn{background:#fff;color:#116329;border:none;padding:7px 20px;border-radius:4px;font-size:13px;font-weight:700;cursor:pointer}
.print-toolbar .plinks{margin-left:auto;display:flex;gap:10px;flex-wrap:wrap}
.print-toolbar .plinks a{color:#a7f3c8;font-size:13px;text-decoration:none}
.print-toolbar .plinks a.active{color:#fff;font-weight:700;text-decoration:underline}
.sheet{width:100%;display:flex;flex-direction:column;page-break-after:always;break-after:page;background:#fff;color:#000}
.sheet{position:relative}
.sheet-wm{position:absolute !important;left:50%;top:52%;width:62%;max-width:560px;transform:translate(-50%,-50%) rotate(-12deg);opacity:.08;z-index:5;pointer-events:none;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.sheet:last-child{page-break-after:avoid;break-after:auto}
@media screen{.sheet{width:272mm;max-width:100%;min-height:186mm;margin:0 auto 28px;padding:10mm 14mm;box-shadow:0 2px 10px rgba(0,0,0,.3);overflow-x:auto}}
.page-hdr{display:flex;align-items:center;gap:8px;border-bottom:2.5px solid #000;padding-bottom:6px;margin-bottom:5px}
.logo-box{width:90px;text-align:center;flex-shrink:0}
.logo-box img{max-height:64px;max-width:88px;object-fit:contain}
.logo-ctr{flex:1;text-align:center;font-family:Arial,sans-serif}
.logo-ctr img{max-height:50px;max-width:170px;object-fit:contain;display:block;margin:0 auto 2px}
.rally-name{font-size:13pt;font-weight:bold;text-transform:uppercase;letter-spacing:.5px}
.rally-sub{font-size:8pt;color:#333}
.sheet-title{text-align:center;font-size:10.5pt;font-weight:bold;text-transform:uppercase;letter-spacing:.4px;margin:4px 0 1px;font-family:Arial,sans-serif}
.sheet-sub{text-align:center;font-size:8pt;color:#333;margin-bottom:5px;font-family:Arial,sans-serif}
.sheet-note{font-size:7pt;color:#333;margin-top:4px;font-family:Arial,sans-serif}
table.rtbl{width:100%;border-collapse:collapse;font-size:8pt;font-family:Arial,Helvetica,sans-serif}
table.rtbl thead th{border-top:1.5px solid #000;border-bottom:1.5px solid #000;padding:3px;text-align:left;font-weight:bold;white-space:nowrap;line-height:1.25;vertical-align:bottom}
table.rtbl tbody td{padding:2.5px 3px;border-bottom:.5px solid #ddd;white-space:nowrap}
table.rtbl tbody tr:nth-child(even) td{background:#f4f4f4}
table.rtbl tbody tr.pdnf td{color:#555;font-style:italic}
table.rtbl tr.sep td{background:#fff!important;font-weight:bold;font-style:normal;padding-top:7px;border-bottom:1px solid #000}
table.rtbl .t{font-family:'Courier New',monospace;text-align:right;font-size:7.5pt}
table.rtbl .wrap{white-space:normal}
table.rtbl .c-pos{width:24px;text-align:center;font-weight:bold}
table.rtbl .c-car,table.rtbl .c-drv{font-weight:bold}
.sheet-footer{margin-top:auto;padding-top:14px;border-top:1px solid #000;display:flex;justify-content:space-between;gap:20px}
.sig-block{flex:1}.sig-line{border-bottom:1px solid #000;min-height:26px;margin-bottom:3px}.sig-label{font-size:7pt;font-family:Arial,sans-serif}
.pub{font-size:7pt;font-family:Arial,sans-serif;margin-top:6px;display:flex;justify-content:space-between}
/* Provisional Classification: portrait, laid out like the FMU's printed sheet */
@page prov{size:A4 portrait;margin:10mm 10mm}
.sheet.prov{page:prov;font-family:Calibri,Carlito,Arial,sans-serif;color:#000}
@media screen{.sheet.prov{width:210mm;min-height:297mm;padding:10mm}}
.pv-hdr{display:flex;align-items:center;gap:10px}
.pv-logo{width:120px;flex-shrink:0}.pv-logo img{max-height:78px;max-width:118px;object-fit:contain}
.pv-r{width:auto;display:flex;gap:6px;justify-content:flex-end}.pv-r img{max-height:70px;max-width:110px}
.pv-mid{flex:1;text-align:center}.pv-champ{font-size:15pt}.pv-date{font-size:10.5pt;margin-top:12px}
.pv-title{text-align:center;font-size:25pt;margin:2px 0 4px}
.pv-meta{display:flex;justify-content:space-between;font-size:10.5pt;line-height:1.55;margin-bottom:6px}
.pv-docno{display:inline-block;min-width:40px}
.pv-cat{text-align:center;font-size:17pt;font-weight:bold;margin:10px 0 2px}
table.pvt{width:100%;border-collapse:collapse;table-layout:fixed;font-size:7.6pt}
table.pvt th{font-size:10pt;font-weight:normal;text-align:left;background:#f1f1f1;padding:1px 2px;white-space:nowrap;overflow:hidden}
table.pvt td{padding:1px 2px;white-space:nowrap;overflow:hidden;text-overflow:clip;border-bottom:.4px solid #eee}
table.pvt tbody tr:nth-child(even) td{background:#f7f7f7}
table.pvt .r{text-align:right}table.pvt td.sm{font-size:6pt}
table.pvt tr.sep td{font-weight:bold;background:#fff!important;border-bottom:1px solid #000;padding-top:4px}
table.pvt tr.pdnf td{color:#555;font-style:italic}
.pv-foot{margin-top:auto;padding:24px 0 6px 40px;font-size:10.5pt;line-height:1.6}
.sheet.prov,table.pvt th,table.pvt tbody tr:nth-child(even) td{-webkit-print-color-adjust:exact;print-color-adjust:exact}
@media print{
  header,.print-toolbar{display:none!important}
  body{background:#fff}
  .sheet{margin:0;padding:0;width:100%;min-height:0;box-shadow:none;height:190mm}
  .sheet.prov{height:auto;min-height:0;max-height:276mm;overflow:hidden}
  .sheet.prov .pv-foot{margin-top:18px}
}
@media (max-width:700px){header{padding:10px 12px}.container{padding:14px 10px}.row2{flex-wrap:wrap}}
</style>
</head>
<body>

<header>
  <h1><a href="index.php" style="display:flex"><img src="uploads/rallyhublogo.png" alt="Rally Hub"></a><?= $view === 'print' ? 'Official Results' : 'Results &amp; Penalties' ?></h1>
  <div class="ev-logos"><img src="<?= h($rallyLogo) ?>" alt="Rally logo"><?php if ($clubLogo): ?><img src="<?= h($clubLogo) ?>" alt="Organising club"><?php endif; ?><img src="<?= h($champLogo) ?>" alt="Championship logo"></div>
  <div class="hbtns">
    <form method="get" style="display:flex">
      <?php if ($view !== 'stage'): ?><input type="hidden" name="view" value="<?= h($view) ?>"><?php endif; ?>
      <select name="event_id" onchange="this.form.submit()" aria-label="Event">
        <?php foreach ($events as $e): ?>
        <option value="<?= (int)$e['id'] ?>" <?= (int)$e['id'] === $eventId ? 'selected' : '' ?>><?= h($e['event_name']) ?><?= !empty($e['event_date']) ? ' · ' . h(date('j M Y', strtotime($e['event_date']))) : '' ?><?= ($e['status'] ?? '') === 'active' ? ' (active)' : '' ?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <?php if ($view === 'print'): ?>
      <a href="?<?= $base ?>&view=final">← Back to results</a>
    <?php else: ?>
      <a class="hprint" href="?<?= $base ?>&view=print">🖨️ Print results</a>
    <?php endif; ?>
    <a href="?logout=1">Logout</a>
  </div>
</header>

<?php if ($view === 'print'): ?>
<div style="max-width:285mm;margin:0 auto;padding:0 0 40px">
<div class="print-toolbar">
  <strong>🖨️ <?= h($RALLY_NAME) ?></strong>
  <button class="pbtn" onclick="window.print()">Print / Save PDF</button>
  <?php if (strpos($ps, 'prov_') === 0 || $ps === 'all'): ?><label style="font-size:13px">Document no. <input id="docno" value="<?= h((string)($_GET['docno'] ?? '')) ?>" style="width:70px;padding:4px;border-radius:4px;border:none" oninput="document.querySelectorAll('.pv-docno').forEach(e=>e.textContent=this.value)"></label><?php endif; ?>
  <div class="plinks">
    <a href="?<?= $base ?>&view=print&psheet=all" class="<?= $ps === 'all' ? 'active' : '' ?>">All sheets</a>
    <?php foreach ($legs as $ln => $ls): ?>
      <?php if ($multiLeg): ?><a href="?<?= $base ?>&view=print&psheet=leg<?= $ln ?>" class="<?= $ps === "leg$ln" ? 'active' : '' ?>">Leg <?= $ln ?> (stages + classification)</a>
      <a href="?<?= $base ?>&view=print&psheet=legc<?= $ln ?>" class="<?= $ps === "legc$ln" ? 'active' : '' ?>">Leg <?= $ln ?> classification</a><?php endif; ?>
      <?php foreach ($ls as $s): ?><a href="?<?= $base ?>&view=print&psheet=ss<?= (int)$s['id'] ?>" class="<?= $ps === 'ss' . $s['id'] ? 'active' : '' ?>"><?= h($s['section_code']) ?></a><?php endforeach; ?>
    <?php endforeach; ?>
    <a href="?<?= $base ?>&view=print&psheet=final" class="<?= $ps === 'final' ? 'active' : '' ?>">Overall (FMU ALL)</a>
    <?php if (!empty($IS_SPRINT)): ?><a href="?<?= $base ?>&view=print&psheet=sprint" style="background:#f5b400;color:#111;font-weight:bold">Sprint sheet (Loop 1 / Loop 2)</a><?php endif; ?>
    <span style="color:#a7f3c8;font-size:13px">Provisional:</span>
    <?php foreach (array_map(fn($p) => preg_replace('/^FMU (NRC )?/', '', $p[1]), $PROV) + ['all' => 'All ' . count($PROV)] as $k => $l): ?><a href="?<?= $base ?>&view=print&psheet=prov_<?= $k ?>" class="<?= $ps === 'prov_' . $k ? 'active' : '' ?>"><?= $l ?></a><?php endforeach; ?>
    <a href="?<?= $base ?>&view=print&psheet=penalties" class="<?= $ps === 'penalties' ? 'active' : '' ?>">Penalties</a>
  </div>
</div>

<?php if (!$sheets): ?><div class="sheet"><p class="empty">No stages set up for this event yet.</p></div><?php endif; ?>
<?php foreach ($sheets as $sh): $mode = $sh['mode']; ?>
<?php if ($mode === 'provdoc'): ?>
<div class="sheet prov">
  <img class="sheet-wm" src="uploads/rallyhublogo.png?v=<?= @filemtime(__DIR__ . '/uploads/rallyhublogo.png') ?>" alt="">
  <div class="pv-hdr">
    <div class="pv-logo"><img src="<?= h($champLogo) ?>" alt="Championship logo"></div>
    <div class="pv-mid">
      <div class="pv-champ"><?= h(trim((string)($branding['championship_name'] ?? '')) ?: $RALLY_NAME) ?></div>
      <div class="pv-date"><?= h(!empty($branding['date_range']) ? $branding['date_range'] : (!empty($event['event_date']) ? date('d-m-Y', strtotime($event['event_date'])) : '')) ?></div>
    </div>
    <div class="pv-logo pv-r"><?php if ($clubLogo): ?><img src="<?= h($clubLogo) ?>" alt="Organising club"><?php endif; ?><img src="<?= h($rallyLogo) ?>" alt="Rally logo"></div>
  </div>
  <div class="pv-title">Provisional Classification</div>
  <div class="pv-meta">
    <div>Document : <span class="pv-docno"><?= h((string)($_GET['docno'] ?? '')) ?></span><br>Page : <?= (int)$sh['page'] ?> from <?= (int)$sh['pages'] ?></div>
    <div style="text-align:right">Time : <?= date('H:i') ?><br>Date : <?= date('d-m-Y') ?></div>
  </div>
  <?php foreach ($sh['blocks'] as $b): ?>
  <div class="pv-cat"><?= h($b['label']) ?></div>
  <table class="pvt">
    <colgroup><col style="width:4%"><col style="width:4%"><col style="width:27%"><col style="width:5%"><col style="width:11%"><col style="width:12%"><col style="width:7%"><col style="width:5%"><col style="width:7%"><col style="width:6%"><col style="width:3.5%"><col style="width:3%"><col style="width:3%"><col style="width:3.5%"></colgroup>
    <thead><tr><th>Ord</th><th>N</th><th>Drivers</th><th>Clas</th><th>Team</th><th>Car</th><th class="r">Time</th><th class="r">Pen</th><th class="r">Total</th><th class="r">Diff</th><th class="r">Rall</th><th class="r">Leg</th><th class="r">PS</th><th class="r">Tot</th></tr></thead>
    <tbody>
    <?php if (!$b['rows']): ?><tr><td colspan="14" style="text-align:center;color:#666">No classified crews</td></tr><?php endif; ?>
    <?php $sep = false; foreach ($b['rows'] as $r):
        if (!$r['ok'] && !$sep) { $sep = true; ?><tr class="sep"><td colspan="14">Not classified</td></tr><?php }
        $drv = trim((string)($r['driver_name'] ?? '')); $co = trim((string)($r['co_driver'] ?? ''));
        $crew = $drv . '(' . nat3($r['nationality'] ?? '') . ')' . ($co !== '' ? ' / ' . $co . '(' . nat3(($r['co_nationality'] ?? '') ?: ($r['nationality'] ?? '')) . ')' : '');
        $pen = (float)$r['penalty']; $tot = $r['p_rally'] + $r['p_ps']; ?>
      <tr<?= $r['ok'] ? '' : ' class="pdnf"' ?>>
        <td class="r"><?= h($r['pos']) ?></td>
        <td class="r"><?= h($r['car_number']) ?></td>
        <td><?= h($crew) ?></td>
        <td><?= h((string)($r['class'] ?? '')) ?></td>
        <td><?= h(trim((string)($r['team_name'] ?? '')) ?: $drv) ?></td>
        <td><?= h(vehicle($r)) ?></td>
        <td class="r"><?= $r['ok'] ? hms($r['total']) : '' ?></td>
        <td class="r"><?= $pen > 0 ? hms($pen) : '' ?></td>
        <td class="r"><?= $r['ok'] ? hms($r['grand_total']) : h(outText($r)) ?></td>
        <td class="r sm"><?= $r['ok'] && ($r['dfl'] ?? null) ? hms($r['dfl'], true) : '' ?></td>
        <td class="r"><?= $r['ok'] ? $r['p_rally'] : '' ?></td>
        <td class="r"><?= $r['ok'] ? 0 : '' ?></td>
        <td class="r"><?= $r['ok'] ? $r['p_ps'] : '' ?></td>
        <td class="r"><?= $r['ok'] ? $tot : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endforeach; ?>
  <div class="pv-foot">Clerk of the course :<br><br><?= h(CLERK_OF_COURSE) ?: '..........................................' ?></div>
</div>
<?php continue; endif; ?>
<div class="sheet">
  <img class="sheet-wm" src="uploads/rallyhublogo.png?v=<?= @filemtime(__DIR__ . '/uploads/rallyhublogo.png') ?>" alt="">
  <div class="page-hdr">
    <div class="logo-box"><img src="<?= h($rallyLogo) ?>" alt="Rally logo"></div>
    <?php if ($clubLogo): ?><div class="logo-box"><img src="<?= h($clubLogo) ?>" alt="Organising club"></div><?php endif; ?>
    <div class="logo-ctr">
      <div class="rally-name"><?= h($RALLY_NAME) ?></div>
      <?php if ($RALLY_SUB): ?><div class="rally-sub"><?= h($RALLY_SUB) ?></div><?php endif; ?>
    </div>
    <div class="logo-box"><img src="<?= h($champLogo) ?>" alt="Championship logo"></div>
  </div>
  <div class="sheet-title"><?= h($sh['title']) ?></div>
  <?php if ($sh['sub']): ?><div class="sheet-sub"><?= h($sh['sub']) ?></div><?php endif; ?>

  <?php if ($mode === 'penalties'): ?>
  <table class="rtbl">
    <thead><tr><th>Car<br>No.</th><th>Driver<br>Name</th><th>Stage</th><th>Offence</th><th>NCR</th><th>Details / decision</th><th class="t">Penalty</th></tr></thead>
    <tbody>
    <?php if (!$sh['rows']): ?><tr><td colspan="7" style="text-align:center;padding:14px 0;color:#666">No penalties applied</td></tr><?php endif; ?>
    <?php foreach ($sh['rows'] as $p): $r = $RULES[$p['rule']] ?? ['label' => $p['rule'], 'art' => '']; $d = $drvBy[(string)$p['car_number']] ?? []; ?>
      <tr>
        <td class="c-car"><?= h($p['car_number']) ?></td>
        <td><?= h(strtoupper((string)($d['driver_name'] ?? ''))) ?></td>
        <td><?= h($p['section_code']) ?></td>
        <td><?= h($r['label']) ?><?= $p['quantity'] !== null ? ' (' . h(qty($p['quantity'])) . ' ' . h($r['unit'] ?? '') . ')' : '' ?></td>
        <td><?= h($r['art']) ?></td>
        <td class="wrap"><?= h(trim($p['reason'] . ($p['decision_ref'] ? ' — Decision ' . $p['decision_ref'] : ''))) ?></td>
        <td class="t"><?= !empty($r['status']) ? h(statusText($r['status'])) : (!empty($r['restart']) ? 'Restart (' . rstfmt($p['seconds']) . ')' : penfmt($p['seconds'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?php else:
    $isStage = $mode === 'stage';
    $legCols = $mode === 'final' && count($sh['legs']) > 1 ? $sh['legs'] : [];
    $cols = 13 + max(0, count($legCols) - 1);
  ?>
  <table class="rtbl">
    <thead><tr>
      <th class="c-pos">Pos</th><th>Car<br>No.</th><th>NAT</th><th>Driver<br>Name</th><th>NAT</th><th>Co-Driver<br>Name</th><th>Car</th><th>Grp/<br>Class/Div</th>
      <?php if ($isStage): ?><th class="t">Stage<br>Time</th>
      <?php elseif ($legCols): foreach ($legCols as $ln): ?><th class="t">Leg <?= $ln ?></th><?php endforeach; ?>
      <?php else: ?><th class="t">Stages<br>Time</th><?php endif; ?>
      <th class="t">Penalties</th><th class="t"><?= $isStage ? 'Stage<br>Total' : 'Total<br>Time' ?></th><th class="t">Diff.<br>Leader</th><th class="t">Diff.<br>Prev</th>
    </tr></thead>
    <tbody>
    <?php if (!$sh['rows']): ?><tr><td colspan="<?= $cols ?>" style="text-align:center;padding:14px 0;color:#666">No results recorded</td></tr><?php endif; ?>
    <?php $sepDone = false;
    foreach ($sh['rows'] as $r):
        if (!$r['ok'] && !$sepDone) { $sepDone = true; ?><tr class="sep"><td colspan="<?= $cols ?>">Not classified</td></tr><?php }
        $pen = $isStage ? (float)$r['penalty_seconds'] : (float)$r['penalty'];
    ?>
      <tr<?= $r['ok'] ? '' : ' class="pdnf"' ?>>
        <td class="c-pos"><?= h($r['pos']) ?></td>
        <td class="c-car"><?= h($r['car_number']) ?></td>
        <td><?= nat_html($r['nationality'] ?? '') ?></td>
        <td class="c-drv"><?= h(strtoupper(trim((string)($r['driver_name'] ?? '')))) ?></td>
        <td><?= nat_html(($r['co_nationality'] ?? '') ?: ($r['nationality'] ?? '')) ?></td>
        <td><?= h(strtoupper(trim((string)($r['co_driver'] ?? '')))) ?></td>
        <td><?= h(vehicle($r)) ?></td>
        <td><?= h(grpdiv($r)) ?></td>
        <?php if ($isStage): ?>
          <td class="t"><?= $r['ok'] ? ofmt((float)$r['time_seconds']) . (!empty($r['restart']) ? '*' : '') : h(statusText($r['status'])) ?></td>
        <?php elseif ($legCols): foreach ($legCols as $ln): ?><td class="t"><?= $r['ok'] ? ofmt($r['legs'][$ln] ?? null) : '' ?></td><?php endforeach; ?>
        <?php else: ?><td class="t"><?= $r['ok'] ? ofmt($r['total']) : '' ?></td><?php endif; ?>
        <td class="t"><?= $pen > 0 ? penfmt($pen) : '-' ?></td>
        <td class="t"><?= $r['ok'] ? ofmt($isStage ? $r['grand'] : $r['grand_total']) : ($isStage ? '' : h(outText($r))) ?></td>
        <td class="t"><?= $r['ok'] ? odiff($r['dfl'] ?? null) : '' ?></td>
        <td class="t"><?= $r['ok'] ? odiff($r['dpv'] ?? null) : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($isStage && array_filter($sh['rows'], fn($r) => !empty($r['restart']))): ?><div class="sheet-note">* Restart after retirement (NCR Art. 54.2): fastest time of the car's category on this stage; the restart penalty is in the Penalties column.</div><?php endif; ?>
  <?php if (!$isStage): ?><div class="sheet-note">Total = stage times + all penalties (NCR Art. 64.1)<?= $legCols ? '; ' . h(legsLabel($legCols)) : '' ?>. Ties: NCR Art. 64.3.</div><?php endif; ?>
  <?php endif; ?>

  <?php if (!empty($sh['prov'])): ?>
  <div class="sheet-note">Provisional classification published by the Clerk of the Course, subject to any protests, appeals or Stewards' decisions.</div>
  <div class="sheet-footer">
    <div class="sig-block" style="flex:0 0 42%"><div class="sig-line"></div><div class="sig-label">CLERK OF THE COURSE: <?= h(CLERK_OF_COURSE) ?> ............................ &nbsp; Signature</div></div>
  </div>
  <?php else: ?>
  <div class="sheet-footer">
    <div class="sig-block" style="flex:0 0 42%"><div class="sig-line"></div><div class="sig-label">CLERK OF THE COURSE: <?= h(CLERK_OF_COURSE) ?> ............................ &nbsp; Signature</div></div>
  </div>
  <?php endif; ?>
  <div class="pub"><span>Published at: ............ h ............ &nbsp;&nbsp; Date: ............................</span><span><?= h($RALLY_NAME) ?></span></div>
</div>
<?php endforeach; ?>
</div>

<?php else: ?>
<div class="container">
<?php if ($msg): ?><div class="msg <?= $msgOk ? 'ok' : 'err' ?>"><?= h($msg) ?></div><?php endif; ?>
<?php if (!$sections): ?><div class="warn">This event has no stages yet. Add the stages first; results and penalties then appear here.</div><?php endif; ?>
<?php foreach ($TC['maxlate'] as $car => $ml): ?><div class="msg err">⛔ Car <?= h($car) ?>: maximum lateness exceeded at <?= h($ml['control']['tc_code']) ?> (<?= h($ml['flag']) ?>). Under NCR Art. 45.1 the car is retired at that control; its lateness penalty is counted as 30 min (5:00 min). Add "Retired" and, if it restarts, "Restart after retirement" on its stages.</div><?php endforeach; ?>
<?php if ($notEntered): ?><div class="warn">ℹ️ Times recorded for car<?= count($notEntered) > 1 ? 's' : '' ?> <?= h(implode(', ', array_keys($notEntered))) ?>, which <?= count($notEntered) > 1 ? 'are' : 'is' ?> not on the entry list (Cars / Crews), are left out of the results and the printed sheets.</div><?php endif; ?>
<?php if ($orphans): ?><div class="warn">⚠️ <?= count($orphans) ?> penalt<?= count($orphans) > 1 ? 'ies are' : 'y is' ?> not counted yet:
  <?php foreach ($orphans as $o): ?><br>· Car <?= h($o['car_number']) ?>, <?= h($secById[(int)$o['section_id']]['section_code'] ?? '?') ?> — <?= h($RULES[$o['rule']]['label'] ?? $o['rule']) ?> (<?= h($o['why']) ?>)<?php endforeach; ?></div><?php endif; ?>

<?php foreach ($legs as $ln => $ls): ?>
<div class="tabs">
  <span class="lbl"><?= $multiLeg ? 'Leg ' . $ln : 'Stages' ?></span>
  <?php foreach ($ls as $s): ?><a href="?<?= $base ?>&view=stage&section_id=<?= (int)$s['id'] ?>" class="tab <?= $view === 'stage' && (int)$s['id'] === $selSid ? 'active' : '' ?>"><?= h($s['section_code']) ?></a><?php endforeach; ?>
  <?php if ($multiLeg): ?><a href="?<?= $base ?>&view=leg&leg=<?= $ln ?>" class="tab sum <?= $view === 'leg' && $selLeg === $ln ? 'active' : '' ?>">Leg <?= $ln ?> classification</a><?php endif; ?>
</div>
<?php endforeach; ?>
<div class="tabs" style="margin-bottom:20px">
  <span class="lbl">Results</span>
  <a href="?<?= $base ?>&view=final" class="tab sum <?= $view === 'final' ? 'active' : '' ?>"><?= $SPRINT_EV ? 'Sprint classification (Loop 1 / Loop 2)' : 'Final overall' ?><?= $multiLeg ? ' (' . h(legsLabel(array_keys($legs))) . ')' : '' ?></a>
  <a href="?<?= $base ?>&view=penalties" class="tab sum <?= $view === 'penalties' ? 'active' : '' ?>">Penalties (<?= count($allPens) ?>)</a>
  <a href="?<?= $base ?>&view=auto" class="tab sum <?= $view === 'auto' ? 'active' : '' ?>">⚡ Auto-detected<?= $autoPending ? ' <b class="badge-n">' . $autoPending . '</b>' : '' ?></a>
  <a href="?<?= $base ?>&view=tc" class="tab sum <?= $view === 'tc' ? 'active' : '' ?>">⏱ Time controls</a>
  <a href="?<?= $base ?>&view=itinerary" class="tab sum <?= $view === 'itinerary' ? 'active' : '' ?>">Itinerary</a>
  <?php if ($sections): ?><button type="button" class="add-main" onclick="openPen('', <?= (int)$selSid ?>)">+ Add penalty</button><?php endif; ?>
</div>

<?php if ($view === 'stage' && $selSid): $s = $secById[$selSid]; $rows = stageRows($results, $selSid); ?>
<div class="card">
  <div class="card-head"><span><?= h(trim($s['section_code'] . ' ' . ($s['section_name'] ?? ''))) ?></span><?= $multiLeg ? 'Leg ' . (int)($s['day_number'] ?: 1) . ' · ' : '' ?><?= count(array_filter($rows, fn($r) => $r['ok'])) ?> classified</div>
  <div class="tw"><table class="admin-tbl">
    <thead><tr><th>Pos</th><th>Car</th><th>Driver / Co-driver</th><th>Class</th><th class="r">Stage time</th><th class="r">Penalties</th><th class="r">Total</th><th class="r">Gap</th><th></th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="9" class="empty">No times on this stage yet.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr<?= $r['ok'] ? '' : ' class="out"' ?>>
        <td class="pos"><?= h($r['pos']) ?></td>
        <td class="car">#<?= h($r['car_number']) ?></td>
        <td><?= h($r['driver_name'] ?? '') ?><?= !empty($r['co_driver']) ? '<br><span class="note">' . h($r['co_driver']) . '</span>' : '' ?></td>
        <td><?= h(grpdiv($r)) ?></td>
        <td class="r time"><?= $r['ok'] ? ofmt((float)$r['time_seconds']) : h(statusText($r['status'])) ?><?= !empty($r['restart']) ? '<br><span class="note">restart: fastest time</span>' : '' ?></td>
        <td class="r"><span class="pen"><?= (float)$r['penalty_seconds'] > 0 ? penfmt($r['penalty_seconds']) : '' ?></span><?= penItems(array_filter($r['penalty_items'] ?? [], fn($i) => empty($i['road']))) ?></td>
        <td class="r time"><?= $r['ok'] ? ofmt($r['grand']) : '' ?></td>
        <td class="r gap"><?= $r['ok'] ? odiff($r['dfl'] ?? null) : '' ?></td>
        <td><button type="button" class="edit-btn" onclick="openPen('<?= h($r['car_number']) ?>', <?= $selSid ?>)">+ Penalty</button></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<?php elseif ($view === 'final' && $SPRINT_EV):
    require_once __DIR__ . '/sprint_lib.php';
    $SP = sprint_build($pdo, (int)$eventId, $sections, $results, $devices, $legs);
?>
<style>
.sprint-tbl table { width: 100%; border-collapse: collapse; }
.sprint-tbl th, .sprint-tbl td { padding: 8px 7px; border-bottom: 1px solid rgba(128,128,128,.25); text-align: left; vertical-align: middle; }
.sprint-tbl th { font-size: 13px; font-weight: 700; vertical-align: top; }
.sprint-tbl .t { font-family: "DejaVu Sans Mono", Consolas, "Courier New", monospace; font-weight: 700; white-space: nowrap; }
.sprint-tbl .w { display: block; font-size: 10px; letter-spacing: .08em; font-weight: 400; color: #f5b400; }
.sprint-tbl th.lp { text-align: center; } .sprint-tbl th small { display: block; font-weight: 400; opacity: .7; } .sprint-tbl td.lt { font-weight: 900; }
.sprint-tbl tr.nc td { opacity: .6; }
</style>
<div class="card">
  <div class="card-head"><span>Sprint classification — <?= $SP['loop2Done'] ? 'provisional (all stages done)' : 'unofficial, after ' . h($SP['after']) ?></span>
    <a href="?<?= $base ?>&view=print&psheet=sprint" style="color:#f5b400">Print / PDF sheet →</a></div>
  <div class="tw sprint-tbl"><?= $SP['rows'] ? sprint_table($SP['rows'], $SP['best'], $SP) : '<p class="empty">No results yet.</p>' ?></div>
</div>
<p class="note" style="margin:-12px 0 20px">Each loop is one run on Lane A and one on Lane B (SS1 + SS2 = Loop 1, SS3 + SS4 = Loop 2). Total = all loops, penalties included (NCR Art. 64.1). A lane not completed, or slower than the fastest time + 5 min, gets the maximum time (fastest + 5 min, SSR Art. 12.6) and the crew carries on. Until every crew still running has a time on every stage, crews with more stages done are ranked first, then by their total so far.</p>

<?php elseif ($view === 'leg' || $view === 'final'):
    $isFinal = $view === 'final';
    $secs = $isFinal ? $sections : ($legs[$selLeg] ?? []);
    $useLegs = $isFinal ? $legs : [$selLeg => $secs];
    $rows = classRows($results, $secs, $devices, $useLegs);
    $legCols = $isFinal && $multiLeg ? array_keys($legs) : [];
?>
<div class="card">
  <div class="card-head"><span><?= $isFinal ? 'Final classification — overall' : 'Classification — end of Leg ' . $selLeg ?></span><?= h(implode(' · ', array_column($secs, 'section_code'))) ?></div>
  <div class="tw"><table class="admin-tbl">
    <thead><tr><th>Pos</th><th>Car</th><th>Driver / Co-driver</th><th>Class</th>
      <?php foreach ($legCols as $ln): ?><th class="r">Leg <?= $ln ?></th><?php endforeach; ?>
      <?php if (!$legCols): ?><th class="r">Stage times</th><?php endif; ?>
      <th class="r">Penalties</th><th class="r">Total</th><th class="r">Diff. leader</th><th class="r">Diff. prev</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="<?= 9 + max(0, count($legCols) - 1) ?>" class="empty">No results yet.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr<?= $r['ok'] ? '' : ' class="out"' ?>>
        <td class="pos"><?= h($r['pos']) ?></td>
        <td class="car">#<?= h($r['car_number']) ?></td>
        <td><?= h($r['driver_name'] ?? '') ?><?= !empty($r['co_driver']) ? '<br><span class="note">' . h($r['co_driver']) . '</span>' : '' ?></td>
        <td><?= h(grpdiv($r)) ?></td>
        <?php foreach ($legCols as $ln): ?><td class="r time"><?= ($r['legs'][$ln] ?? null) !== null ? ofmt($r['legs'][$ln]) : '–' ?></td><?php endforeach; ?>
        <?php if (!$legCols): ?><td class="r time"><?= ofmt($r['total']) ?></td><?php endif; ?>
        <td class="r"><span class="pen"><?= $r['penalty'] > 0 ? penfmt($r['penalty']) : '' ?></span><?= penItems($r['penalty_items']) ?></td>
        <td class="r time"><?= $r['ok'] ? ofmt($r['grand_total']) : '<span class="note">' . h(outText($r)) . '</span>' ?></td>
        <td class="r gap"><?= $r['ok'] ? odiff($r['dfl']) : '' ?></td>
        <td class="r gap"><?= $r['ok'] ? odiff($r['dpv']) : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<p class="note" style="margin:-12px 0 20px">Total = stage times + all penalties (NCR Art. 64.1)<?= $legCols ? '; Total = ' . h(legsLabel($legCols)) : '' ?>. Equal totals: the best time on the first stage that is not a super special decides, then the next one (Art. 64.3). CRC cars are not in the overall.</p>

<?php elseif ($view === 'tc' || $view === 'itinerary'):
    $TYPE = ['tc' => 'Time control', 'sc' => 'Stage start', 'regroup' => 'Regroup', 'service' => 'Service', 'finish' => 'Parc fermé', 'ff' => 'Flying finish'];
    $tcCars = array_values(array_unique(array_merge(array_map(fn($d) => (string)$d['car_number'], $devices), array_map('strval', array_keys($TC['grid'])))));
    // per control: first car due worked out from the captured times, and how many cars have a time
    $stat = [];
    foreach ($TC['controls'] as $c) {
        $cid = (int)$c['id']; $first = null; $got = 0;
        foreach ($tcCars as $car) {
            $g = $TC['grid'][$car][$cid] ?? null; if (!$g) continue;
            if ($g['actual'] !== null) $got++;
            $t = ($c['tc_type'] === 'sc' || $c['is_start']) ? $g['actual'] : $g['due'];
            if ($t !== null && ($first === null || $t < $first)) $first = $t;
        }
        $runs = 0; foreach ($tcCars as $car) if (isset($TC['grid'][$car][$cid])) $runs++;
        $stat[$cid] = ['first' => $first, 'got' => $got, 'runs' => $runs];
    }
    $tcLegs = []; foreach ($TC['controls'] as $c) $tcLegs[(int)$c['leg']][] = $c;
?>
<?php if (!$TC['controls']): ?>
<div class="warn">This event has no itinerary yet. Run the rally setup on the server, or add the controls in TC Setup.</div>
<?php elseif ($view === 'itinerary'): ?>
<form method="post" class="card">
  <input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="save_itin"><input type="hidden" name="event_id" value="<?= $eventId ?>"><input type="hidden" name="back" value="<?= h($backQS) ?>">
  <div class="card-head"><span>Itinerary — target times</span><button class="add-main">Save itinerary</button></div>
  <div class="tw"><table class="admin-tbl">
    <thead><tr><th>Leg</th><th>TC</th><th>Location</th><th>Type</th><th class="r">Target time</th><th class="r">1st car due (from the start captured)</th><th class="r">Itinerary (guide)</th><th class="r">Cars in</th><th>Early OK</th></tr></thead>
    <tbody>
    <?php foreach ($TC['controls'] as $c): $cid = (int)$c['id']; $st = $stat[$cid]; ?>
      <tr>
        <td><?= (int)$c['leg'] ?><br><span class="note"><?= h(date('D j M', strtotime($c['date']))) ?></span></td>
        <td class="car"><a href="?<?= $base ?>&view=tc&tc=<?= $cid ?>"><?= h($c['tc_code']) ?></a></td>
        <td><input name="nm[<?= $cid ?>]" value="<?= h($c['tc_name']) ?>" style="width:100%;min-width:180px;padding:5px 7px;border:1px solid #d0d7de;border-radius:5px"></td>
        <td class="note"><?= h($c['is_start'] ? 'Leg start' : ($TYPE[$c['tc_type']] ?? $c['tc_type'])) ?><?php
          [$cl, $cn] = rh_tc_class_list($c); if ($cl): ?><br><strong style="color:#9a6700"><?= h(($cn ? 'All except ' : 'Only ') . implode(', ', $cl)) ?></strong><?php endif;
          if ($c['class_targets'] !== ''): ?><br><strong style="color:#9a6700"><?= h(str_replace(['=', ';'], [' target ', ' · '], $c['class_targets'])) ?></strong><?php endif; ?></td>
        <td class="r"><?php if ($c['tc_type'] === 'sc'): ?><span class="note">stage start</span><input type="hidden" name="tg[<?= $cid ?>]" value=""><?php else: ?><input name="tg[<?= $cid ?>]" value="<?= h(rh_tc_dur($c['target_seconds'] === null ? null : (int)$c['target_seconds'])) ?>" placeholder="start" style="width:64px;text-align:right;padding:5px 7px;border:1px solid #d0d7de;border-radius:5px;font-family:monospace"><?php endif; ?></td>
        <td class="r time"><strong><?= h(rh_tc_hm($st['first'])) ?></strong></td>
        <td class="r time" style="color:#8c959f"><?= h($c['plan_due'] ? substr($c['plan_due'], 0, 5) : '') ?></td>
        <td class="r note"><?= $st['got'] ?>/<?= $st['runs'] ?></td>
        <td><?php if ($c['tc_type'] !== 'sc' && !$c['is_start']): ?><input type="checkbox" name="eo[<?= $cid ?>]" value="1" <?= $c['early_ok'] ? 'checked' : '' ?> title="Early check-in allowed without penalty (only if the Supplementary Regulations or a bulletin say so — Art. 44.2.11)"><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</form>
<p class="note" style="margin:-12px 0 20px">Target time = time allowed from the previous control, or from the stage start for the control after a stage (Art. 44.2.6). Leave it empty for a leg start. The printed 1st-car times are only a guide: each car's due time is worked out from its own actual times, so a delayed start moves all the due times. Tick “Early OK” only where the Supplementary Regulations or a bulletin allow early check-in (Art. 44.2.11).</p>

<?php else:
    $c = $tcById[$selTc]; $cid = $selTc; $prev = null;
    foreach ($TC['controls'] as $xi => $x) if ((int)$x['id'] === $cid) { $prev = rh_tc_prev($TC['controls'], $xi); break; }
    $isSc = $c['tc_type'] === 'sc';
?>
<?php foreach ($tcLegs as $ln => $list): ?>
<div class="tabs">
  <span class="lbl">Leg <?= $ln ?></span>
  <?php foreach ($list as $x): $st = $stat[(int)$x['id']]; $full = $st['got'] >= count($devices) && count($devices) > 0; ?>
    <a href="?<?= $base ?>&view=tc&tc=<?= (int)$x['id'] ?>" class="tab <?= (int)$x['id'] === $cid ? 'active' : '' ?>" title="<?= h($x['tc_name']) ?> — <?= $st['got'] ?> cars in"><?= h($x['tc_code']) ?><?= $x['tc_type'] === 'sc' ? ' start' : '' ?><?= $full ? ' ✓' : ($st['got'] ? ' ·' . $st['got'] : '') ?></a>
  <?php endforeach; ?>
</div>
<?php endforeach; ?>

<div class="card">
  <div class="card-head">
    <span><?= h($c['tc_code'] . ' — ' . $c['tc_name']) ?></span>
    <?= h($c['is_start'] ? 'Leg ' . $c['leg'] . ' start' : ($TYPE[$c['tc_type']] ?? '')) ?> · <?= h(date('D j M', strtotime($c['date']))) ?>
    <?php if (!$isSc && !$c['is_start']): ?> · target <?= h(rh_tc_dur((int)$c['target_seconds'])) ?><?= $c['class_targets'] !== '' ? ' (' . h(str_replace(['=', ';'], [' ', ', '], $c['class_targets'])) . ')' : '' ?> from <?= h($prev ? ($prev['tc_type'] === 'sc' ? $prev['tc_code'] . ' start' : 'TC ' . $prev['tc_code']) : '?') ?><?php endif; ?>
    · 1st car due <strong><?= h(rh_tc_hm($stat[$cid]['first']) ?: '–') ?></strong> <span style="opacity:.6">(itinerary <?= h($c['plan_due'] ? substr($c['plan_due'], 0, 5) : '–') ?>)</span>
  </div>
  <?php if ($c['is_start'] || $isSc): $gapMin = $c['start_interval'] !== null ? (int)$c['start_interval'] / 60 : 1; ?>
  <form method="post" style="padding:12px 16px;border-bottom:1px solid #eaeef2;display:flex;gap:10px;align-items:center;flex-wrap:wrap;font-size:13px">
    <input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="set_interval"><input type="hidden" name="event_id" value="<?= $eventId ?>"><input type="hidden" name="control_id" value="<?= $cid ?>"><input type="hidden" name="back" value="<?= h($backQS) ?>">
    <strong>Start times follow the first car captured, not the itinerary.</strong>
    <?= $isSc ? 'Capture the first car\'s stage start (start marshal app or here): every other car then starts' : 'Capture the first car\'s start (here, on the TC screen or from the time card): every other car then starts' ?>
    <input name="interval" type="number" value="<?= h(rtrim(rtrim(number_format($gapMin, 1, '.', ''), '0'), '.')) ?>" min="0" max="10" step="0.5" style="width:56px;padding:5px;border:1px solid #d0d7de;border-radius:5px"> min after the car before it, <?= $isSc ? 'in the order they checked in at the TC before (never earlier than their own check-in + ' . (rh_tc_ss_gap($prev, $c) / 60) . ' min, as in the itinerary)' : 'in start order' ?>.
    <button class="edit-btn">Save interval</button>
    <span class="note">Itinerary 1st car: <?= h($c['plan_due'] ? substr($c['plan_due'], 0, 5) : '–') ?> (guide only). Any car whose own start is captured keeps it, and the cars after it follow it.</span>
  </form>
  <?php endif; ?>
  <form method="post">
  <input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="save_tc"><input type="hidden" name="event_id" value="<?= $eventId ?>"><input type="hidden" name="control_id" value="<?= $cid ?>"><input type="hidden" name="back" value="<?= h($backQS) ?>">
  <div class="tw"><table class="admin-tbl">
    <thead><tr><th>Car</th><th>Driver</th><?php if (!$c['is_start'] && !$isSc): ?><th class="r"><?= h($prev ? ($prev['tc_type'] === 'sc' ? $prev['tc_code'] . ' start' : 'TC ' . $prev['tc_code']) : 'Previous') ?></th><th class="r">Due</th><?php endif; ?>
      <th><?= $isSc ? 'Actual start' : ($c['is_start'] ? 'Start time' : 'Actual (time card)') ?></th><th>From</th><?php if (!$c['is_start'] && !$isSc): ?><th>Result</th><th>Waive</th><?php endif; ?><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($tcCars as $car): if (!isset($TC['grid'][$car][$cid]) && $c['classes'] !== '') continue; $g = $TC['grid'][$car][$cid] ?? ['ref' => null, 'due' => null, 'actual' => null, 'src' => '', 'waived' => false, 'note' => '', 'diff' => null, 'pen' => 0, 'flag' => '']; $d = $drvBy[$car] ?? []; $mine = $g['src'] === 'time card'; ?>
      <tr<?= $g['flag'] ? ' style="background:#ffebe9"' : '' ?>>
        <td class="car">#<?= h($car) ?></td>
        <td><?= h($d['driver_name'] ?? '') ?></td>
        <?php if (!$c['is_start'] && !$isSc): ?>
        <td class="r gap"><?= h(rh_tc_hm($g['ref'], $prev && $prev['tc_type'] === 'sc')) ?: '<span class="note">no time</span>' ?></td>
        <td class="r time"><?= h(rh_tc_hm($g['due'])) ?></td>
        <?php endif; ?>
        <td><input name="t[<?= h($car) ?>]" value="<?= $mine ? h(rh_tc_hm($g['actual'], $isSc)) : '' ?>" placeholder="<?= !$mine && $g['actual'] !== null ? h(rh_tc_hm($g['actual'], $isSc)) : 'hh:mm' ?>" inputmode="numeric" autocomplete="off" style="width:<?= $isSc ? 92 : 72 ?>px;padding:5px 7px;border:1px solid #d0d7de;border-radius:5px;font-family:monospace;font-size:14px"></td>
        <td class="note"><?= h($g['src']) ?></td>
        <?php if (!$c['is_start'] && !$isSc): ?>
        <td><?php
            if ($g['diff'] === null) echo $g['due'] === null ? '<span class="note">needs the time at the previous control</span>' : '';
            elseif ($g['waived']) echo '<span class="note">waived</span>';
            elseif ($g['diff'] === 0) echo '<span class="time">On time</span>';
            elseif ($g['diff'] > 0) echo '<span class="pen">Late ' . (int)$g['diff'] . ' min → ' . h(penfmt($g['pen'])) . '</span>';
            elseif ($c['early_ok']) echo '<span class="note">Early ' . (-(int)$g['diff']) . ' min (allowed)</span>';
            else echo '<span class="pen">Early ' . (-(int)$g['diff']) . ' min → ' . h(penfmt($g['pen'])) . '</span>';
            if ($g['flag']) echo '<br><span class="pen">⛔ Max lateness: ' . h($g['flag']) . '</span>';
        ?></td>
        <td><input type="checkbox" name="w[<?= h($car) ?>]" value="1" <?= $g['waived'] ? 'checked' : '' ?> title="Clerk of the Course decision: no penalty at this control"></td>
        <?php endif; ?>
        <td><input name="n[<?= h($car) ?>]" value="<?= h($g['note']) ?>" maxlength="120" style="width:140px;padding:5px 7px;border:1px solid #d0d7de;border-radius:5px"></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div style="padding:12px 16px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
    <span class="note">Type the time written on the time card (13:05<?= $isSc ? ' or 13:05:20' : '' ?>). Grey times came from the system<?= $isSc ? ' (marshal app)' : '' ?>; type a time only to correct one. Late: 10 s per minute, early: 1 min per minute (Art. 44.2.10).</span>
    <button class="add-main">Save <?= h($c['tc_code']) ?></button>
  </div>
  </form>
</div>
<?php endif; ?>

<?php elseif ($view === 'auto'):
    $hidden = '<input type="hidden" name="csrf" value="' . $CSRF . '"><input type="hidden" name="event_id" value="' . $eventId . '"><input type="hidden" name="back" value="' . h($backQS) . '">';
    $stateTxt = ['' => '', 'applied' => 'Applied', 'dismissed' => 'Dismissed']; ?>
<div class="card">
  <div class="card-head"><span>Penalties found automatically (2026 NCR)</span><?= count($AUTO) ?></div>
  <div style="padding:14px 16px;font-size:13px;line-height:1.6">
    <form method="post" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px"><?= $hidden ?><input type="hidden" name="action" value="auto_setting">
      <label style="display:flex;gap:8px;align-items:center;font-weight:600"><input type="checkbox" name="auto_apply" value="1" <?= $autoSet['auto_apply'] ? 'checked' : '' ?> onchange="this.form.submit()"> Apply penalties automatically</label>
      <span class="note"><?= $autoSet['auto_apply'] ? 'ON — each penalty below is applied as soon as it is found (within a minute). Remove any wrong one in the Penalties tab.' : 'OFF — penalties wait here: press Apply (or Apply all) after checking.' ?></span>
    </form>
    <div class="note">Always automatic: late / early at time controls (Art. 44.2.10) and maximum lateness (Art. 45.1), worked out in ⏱ Time controls.
    Found here: stage start delayed by the crew (Art. 48.4.1, from the TC check-in + the itinerary's gap to the start), false start (Art. 48.6, tracker moving before the start time),
    speeding in speed-controlled zones (Art. 34.3.4, tracker), and controls with no time. Offence numbers (1st, 2nd, 3rd) are counted per car.</div>
  </div>
  <?php if ($autoPending): ?><form method="post" style="padding:0 16px 12px" onsubmit="return confirm('Apply all <?= $autoPending ?> penalties found?')"><?= $hidden ?><input type="hidden" name="action" value="auto_apply_all"><button class="add-main" style="margin:0">Apply all (<?= $autoPending ?>)</button></form><?php endif; ?>
  <div class="tw"><table class="admin-tbl">
    <thead><tr><th>Stage / TC</th><th>Car</th><th>Offence</th><th>NCR</th><th>What the system saw</th><th class="r">Penalty</th><th></th></tr></thead>
    <tbody>
    <?php if (!$AUTO): ?><tr><td colspan="7" class="empty">Nothing found. Times from time cards, the start marshals and the trackers are checked every time this page opens.</td></tr><?php endif; ?>
    <?php foreach ($AUTO as $k => $f): $r = $f['rule'] === 'no_checkin' ? ['label' => 'No time at a control', 'art' => ''] : ($RULES[$f['rule']] ?? ['label' => $f['rule'], 'art' => '']);
        $d = $drvBy[$f['car']] ?? []; ?>
      <tr style="<?= $f['state'] ? 'opacity:.55' : '' ?>">
        <td><?= $f['section_id'] ? h($secById[$f['section_id']]['section_code'] ?? '') : 'TC ' . h($f['tc'] ?? '') ?></td>
        <td class="car">#<?= h($f['car']) ?><?= !empty($d['driver_name']) ? '<br><span class="note">' . h($d['driver_name']) . '</span>' : '' ?></td>
        <td><?= h($r['label']) ?><?= $f['offence'] ? '<br><span class="note">' . (['', '1st', '2nd', '3rd'][$f['offence']] ?? $f['offence'] . 'th') . ' offence</span>' : '' ?></td>
        <td><?= h($r['art']) ?></td>
        <td><?= h($f['reason']) ?><?= $f['evidence'] ? '<br><span class="note">' . h($f['evidence']) . '</span>' : '' ?></td>
        <td class="r pen"><?= $f['rule'] === 'no_checkin' ? '—' : ($f['seconds'] === null ? ($f['rule'] === 'speeding' ? 'Stewards (DSQ, 4th)' : 'Stewards') : penfmt($f['seconds'])) ?></td>
        <td style="white-space:nowrap">
          <?php if ($f['state']): ?><span class="note"><?= $stateTxt[$f['state']] ?></span>
          <?php else: ?>
            <?php if ($f['rule'] !== 'no_checkin' && $f['seconds'] !== null): ?><form method="post" style="display:inline"><?= $hidden ?><input type="hidden" name="action" value="auto_apply"><input type="hidden" name="key" value="<?= h($k) ?>"><button class="add-main" style="margin:0;padding:5px 10px">Apply</button></form><?php endif; ?>
            <?php if ($f['rule'] === 'no_checkin'): ?><a class="note" href="?<?= $base ?>&view=tc">enter time</a><?php endif; ?>
            <form method="post" style="display:inline"><?= $hidden ?><input type="hidden" name="action" value="auto_dismiss"><input type="hidden" name="key" value="<?= h($k) ?>"><button class="del-btn">Dismiss</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php elseif ($view === 'penalties'): ?>
<div class="card">
  <div class="card-head"><span>Penalties applied</span><?= count($allPens) ?></div>
  <div class="tw"><table class="admin-tbl">
    <thead><tr><th>Stage</th><th>Car</th><th>Offence</th><th>NCR</th><th>Details / decision</th><th class="r">Penalty</th><th>Entered</th><th></th></tr></thead>
    <tbody>
    <?php if (!$allPens): ?><tr><td colspan="8" class="empty">No penalties for this event.</td></tr><?php endif; ?>
    <?php foreach ($allPens as $p): $r = $RULES[$p['rule']] ?? ['label' => $p['rule'], 'art' => '']; ?>
      <tr>
        <td><?= h($p['section_code']) ?></td>
        <td class="car">#<?= h($p['car_number']) ?></td>
        <td><?= h($r['label']) ?><?= $p['quantity'] !== null ? '<br><span class="note">' . h(qty($p['quantity'])) . ' ' . h($r['unit'] ?? '') . '</span>' : '' ?><?= in_array((int)$p['id'], $orphanIds, true) ? '<br><span class="pen">not counted: no time on this stage</span>' : '' ?></td>
        <td><?= h($r['art']) ?></td>
        <td><?= h($p['reason']) ?><?= $p['decision_ref'] ? '<br><span class="note">Decision ' . h($p['decision_ref']) . '</span>' : '' ?></td>
        <td class="r pen"><?= !empty($r['status']) ? h(statusText($r['status'])) : (!empty($r['restart']) ? rstfmt($p['seconds']) : penfmt($p['seconds'])) ?></td>
        <td class="note"><?= h($p['entered_by']) ?><?= $p['created_at'] ? '<br>' . h(date('j M H:i', strtotime($p['created_at']))) : '' ?></td>
        <td><?php if (!empty($p['tc'])): ?><a class="note" href="?<?= $base ?>&view=tc">change in Time controls</a><?php else: ?><form method="post" onsubmit="return confirm('Remove this penalty?')"><input type="hidden" name="csrf" value="<?= $CSRF ?>"><input type="hidden" name="action" value="void_penalty"><input type="hidden" name="event_id" value="<?= $eventId ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="back" value="<?= h($backQS) ?>"><button class="del-btn">Remove</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
</div>

<!-- Add penalty -->
<div class="modal-bg" id="modal" onclick="if(event.target===this)closePen()">
  <form class="modal" method="post" id="penForm">
    <h3>Add penalty</h3>
    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
    <input type="hidden" name="action" value="add_penalty">
    <input type="hidden" name="event_id" value="<?= $eventId ?>">
    <input type="hidden" name="back" value="<?= h($backQS) ?>">
    <div class="row2">
      <div class="form-group"><label>Car No.</label><input name="car_number" id="pCar" required pattern="[A-Za-z0-9]{1,10}" list="carList" autocomplete="off"></div>
      <div class="form-group"><label>Stage</label><select name="section_id" id="pSec"><?php foreach ($sections as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h($s['section_code']) ?><?= $multiLeg ? ' (Leg ' . (int)($s['day_number'] ?: 1) . ')' : '' ?></option><?php endforeach; ?></select></div>
    </div>
    <datalist id="carList"><?php foreach ($drvBy as $n => $d) if ($n !== '') echo '<option value="' . h($n) . '">' . h($d['driver_name']) . '</option>'; ?></datalist>
    <div class="form-group"><label>Offence (2026 NCR)</label>
      <select name="rule" id="pRule">
        <?php foreach ($RULES as $k => $r): ?><option value="<?= h($k) ?>"><?= h($r['label']) ?><?= $r['art'] ? ' — ' . h($r['art']) : '' ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="rule-help" id="pHelp"></div>
    <div class="row2">
      <div class="form-group" id="gQty"><label id="pQtyL">Quantity</label><input name="quantity" id="pQty" type="number" min="0" step="0.01" inputmode="decimal"></div>
      <div class="form-group" id="gOff"><label>Offence no.</label><select name="offence" id="pOff"><option value="1">1st</option><option value="2">2nd</option><option value="3">3rd</option></select></div>
      <div class="form-group" id="gSec"><label>Penalty (seconds)</label><input name="seconds" id="pSecs" type="number" min="0" step="0.1" inputmode="decimal"></div>
    </div>
    <div class="calc" id="pCalc"></div>
    <div class="form-group"><label>Details (time control, speed, place…)</label><input name="reason" maxlength="200"></div>
    <div class="form-group"><label>Decision no. (Stewards / Clerk of the Course)</label><input name="decision_ref" maxlength="60"></div>
    <div class="btn-row"><button type="button" class="btn btn-cancel" onclick="closePen()">Cancel</button><button class="btn btn-save">Save penalty</button></div>
  </form>
</div>
<script>
const RULES = <?= json_encode($RULES, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const $ = id => document.getElementById(id);
let edited = false;
function fmtPen(s){ if(!(s>0)) return ''; s=Math.round(s); if(s<60) return s+' s'; const m=Math.floor(s/60), r=s%60; return m+':'+String(r).padStart(2,'0')+' min'; }
function calc(){
  const r = RULES[$('pRule').value], q = Math.ceil(parseFloat($('pQty').value)||0), o = $('pOff').value;
  if ('fixed' in r) return r.fixed;
  if ('per' in r) return r.per*q;
  if ('offence' in r) return r.offence[o];
  if ('offence_per' in r) return r.offence_per[o]*q;
  return 0;
}
function refresh(){
  const r = RULES[$('pRule').value];
  $('pHelp').textContent = r.help + (r.art ? ' (' + r.art + ')' : '');
  $('gQty').style.display = r.unit ? '' : 'none';
  $('pQtyL').textContent = r.unit ? r.unit.charAt(0).toUpperCase() + r.unit.slice(1) : '';
  $('pQty').required = !!r.unit;
  $('gOff').style.display = (r.offence || r.offence_per) ? '' : 'none';
  $('gSec').style.display = r.status ? 'none' : '';
  if (!edited) $('pSecs').value = r.free ? '' : (calc() || '');
  const s = parseFloat($('pSecs').value) || 0;
  $('pCalc').textContent = r.status ? 'Car marked ' + (r.status === 'dnf' ? 'retired' : 'disqualified') + ' from this stage on'
    : r.restart ? 'Restart: fastest time of the category + ' + fmtPen(s) + ' penalty' : (s ? 'Penalty: ' + fmtPen(s) : '');
}
$('pRule').onchange = () => { edited = false; refresh(); };
$('pQty').oninput = $('pOff').onchange = () => { edited = false; refresh(); };
$('pSecs').oninput = () => { edited = true; refresh(); };
function openPen(car, sid){
  $('penForm').reset(); edited = false;
  $('pCar').value = car || ''; if (sid) $('pSec').value = sid;
  refresh(); $('modal').classList.add('open'); (car ? $('pRule') : $('pCar')).focus();
}
function closePen(){ $('modal').classList.remove('open'); }
document.addEventListener('keydown', e => { if (e.key === 'Escape') closePen(); });
</script>
<?php endif; ?>
</body>
</html>
<?php
function showLogin($err = false) { ?>
<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Rally Hub Admin</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<style>body{background:#F0EDE6;display:flex;align-items:center;justify-content:center;min-height:100vh;font-family:'Barlow','Segoe UI',sans-serif;margin:0}
.box{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:14px;padding:36px 32px;width:340px;max-width:92vw;box-shadow:0 10px 30px rgba(0,0,0,.08);text-align:center}
.box img{height:56px;width:auto;margin-bottom:8px}
p{color:#6B7280;font-size:13px;margin-bottom:24px}
input{width:100%;background:#fff;border:1px solid rgba(0,0,0,.15);border-radius:8px;color:#1A1D23;padding:10px 12px;font-size:14px;margin-bottom:14px;box-sizing:border-box}
button{width:100%;background:#D9831E;color:#fff;border:none;border-radius:8px;padding:11px;font-size:14px;font-weight:700;cursor:pointer;text-transform:uppercase;letter-spacing:.05em}
.err{color:#D7263D;font-size:13px;margin-bottom:12px}
</style></head><body>
<div class="box">
  <img src="uploads/rallyhublogo.png" alt="Rally Hub">
  <p>Results &amp; Penalty Admin</p>
  <?php if ($err): ?><div class="err">⚠️ Incorrect password</div><?php endif; ?>
  <form method="POST">
    <input type="password" name="login_pass" placeholder="Admin password" autofocus>
    <button type="submit">Login</button>
  </form>
</div>
</body></html>
<?php }
