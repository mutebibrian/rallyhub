<?php
/**
 * fan_app_admin.php: manage the Rally Hub fan app (Android / iPhone).
 * Event details, announcements, itinerary, spectator guide, safety, split lines, championship,
 * crew profiles, polls, and checking fans' photos and comments before they show.
 * Who: admin, organiser, Clerk of the Course.
 */
require_once __DIR__ . '/rh_db.php';
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['logged_in']) || !in_array($_SESSION['role'] ?? '', ['admin', 'organiser', 'coc'], true)) { header('Location: login.php?redirect=fan_app_admin.php'); exit; }
date_default_timezone_set('Africa/Kampala');
require_once __DIR__ . '/rh_fan_hub_lib.php';
require_once __DIR__ . '/rh_fan_pay.php';
$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
fh_schema($pdo); fp_schema($pdo);
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
$ME = (string)($_SESSION['username'] ?? $_SESSION['role'] ?? 'staff');
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function num($v) { $v = trim((string)$v); return $v === '' || !is_numeric($v) ? null : (float)$v; }
function dt($v) { $v = trim((string)$v); if ($v === '') return null; $t = strtotime($v); return $t ? date('Y-m-d H:i:s', $t) : null; }
function dtl($v) { return $v ? date('Y-m-d\TH:i', strtotime((string)$v)) : ''; }

$TABS = ['overview' => 'Overview', 'results' => 'Results status', 'event' => 'Event page', 'posts' => 'Announcements', 'itinerary' => 'Itinerary', 'guide' => 'Spectator guide',
    'safety' => 'Safety', 'splits' => 'Split points', 'season' => 'Championship', 'crews' => 'Crew profiles', 'community' => 'Polls', 'moderate' => 'Photos & comments',
    'messages' => 'Fan messages'];
$ICONS = ['overview' => '&#9673;', 'results' => '&#127937;', 'event' => '&#128197;', 'posts' => '&#128227;', 'itinerary' => '&#128339;', 'guide' => '&#128065;',
    'safety' => '&#9960;', 'splits' => '&#9201;', 'season' => '&#127942;', 'crews' => '&#128100;', 'community' => '&#128202;', 'moderate' => '&#128247;', 'messages' => '&#128172;'];
require_once __DIR__ . '/rh_fan_msg.php';
fan_msg_schema($pdo);
$tab = isset($TABS[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'overview';
$events = $pdo->query("SELECT id, event_name, event_date, status FROM rally_events ORDER BY event_date DESC, id DESC LIMIT 60")->fetchAll();
$eid = (int)($_GET['event'] ?? $_POST['event'] ?? ($_SESSION['fan_admin_event'] ?? ($events[0]['id'] ?? 0)));
$_SESSION['fan_admin_event'] = $eid;
$ev = null; foreach ($events as $e) if ((int)$e['id'] === $eid) $ev = $e;
$msg = $_SESSION['fan_admin_msg'] ?? ''; unset($_SESSION['fan_admin_msg']);
$err = '';

// ───────────────────────── Actions ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($CSRF, (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Session expired: reload the page.'); }
    $do = (string)($_POST['do'] ?? ''); $P = $_POST; $done = 'Saved.';
    try {
        switch ($do) {
        case 'event_save':
            $d = [];
            foreach (['tagline', 'venue', 'date_text', 'round', 'organiser', 'about', 'notice', 'map_query'] as $k) $d[$k] = trim((string)($P[$k] ?? ''));
            $d['start'] = ($t = dt($P['start'] ?? '')) ? (new DateTime($t, new DateTimeZone('Africa/Kampala')))->format('c') : '';
            $d['hide'] = !empty($P['hide']) ? 1 : '';
            $old = $pdo->prepare("SELECT data FROM fan_app_events WHERE event_id = ?"); $old->execute([$eid]);
            $prev = json_decode((string)$old->fetchColumn(), true) ?: [];
            $d['poster'] = $prev['poster'] ?? '';
            if (!empty($_FILES['poster']['name'])) $d['poster'] = fh_upload_url(fh_save_image($_FILES['poster'], 'poster' . $eid));
            if (!empty($P['poster_remove'])) $d['poster'] = '';
            $pdo->prepare("INSERT INTO fan_app_events (event_id, data) VALUES (?,?) ON DUPLICATE KEY UPDATE data = VALUES(data)")->execute([$eid, json_encode($d, JSON_UNESCAPED_UNICODE)]);
            if (($d['notice'] ?? '') !== '' && ($d['notice'] !== ($prev['notice'] ?? '')) && !empty($P['notify'])) fh_notify($pdo, $eid, '📢 ' . ($ev['event_name'] ?? 'Rally update'), $d['notice'], "rh-notice-$eid");
            foreach (glob(sys_get_temp_dir() . '/rh_fan_app_cache/*.json') ?: [] as $f) @unlink($f);
            break;
        case 'post_add':
            $title = trim((string)$P['title']); $body = trim((string)$P['body']);
            if ($title === '') throw new RuntimeException('Give the announcement a title.');
            $kind = isset(FH_KINDS_POST[$P['kind'] ?? '']) ? $P['kind'] : 'announcement';
            $pdo->prepare("INSERT INTO fan_app_posts (event_id, kind, title, body, pinned, comments, created_by) VALUES (?,?,?,?,?,?,?)")
                ->execute([!empty($P['all_events']) ? null : $eid, $kind, $title, $body, !empty($P['pinned']) ? 1 : 0, !empty($P['comments']) ? 1 : 0, $ME]);
            $id = (int)$pdo->lastInsertId();
            if (!empty($P['notify'])) { $n = fh_notify($pdo, $eid, (['closure' => '⛔ ', 'cancel' => '❌ ', 'results' => '🏁 ', 'safety' => '⚠️ '][$kind] ?? '📢 ') . $title, mb_substr($body, 0, 180), "rh-post-$id");
                $pdo->prepare("UPDATE fan_app_posts SET pushed = 1 WHERE id = ?")->execute([$id]); $done = "Posted and sent as a phone alert to $n phone(s)."; }
            else $done = 'Posted.';
            break;
        case 'post_pin': $pdo->prepare("UPDATE fan_app_posts SET pinned = 1 - pinned WHERE id = ?")->execute([(int)$P['id']]); break;
        case 'post_comments': $pdo->prepare("UPDATE fan_app_posts SET comments = 1 - comments WHERE id = ?")->execute([(int)$P['id']]); break;
        case 'post_del': $pdo->prepare("DELETE FROM fan_app_posts WHERE id = ?")->execute([(int)$P['id']]); $pdo->prepare("DELETE FROM fan_app_comments WHERE post_id = ?")->execute([(int)$P['id']]); $done = 'Deleted.'; break;

        case 'itin_save':
            $id = (int)($P['id'] ?? 0);
            $start = dt($P['starts_at'] ?? ''); if (!$start || trim((string)$P['title']) === '') throw new RuntimeException('An itinerary item needs a title and a start time.');
            $vals = [isset(FH_KINDS_ITIN[$P['kind'] ?? '']) ? $P['kind'] : 'other', trim((string)$P['title']), $start, dt($P['ends_at'] ?? ''),
                trim((string)($P['location'] ?? '')), num($P['lat'] ?? ''), num($P['lng'] ?? ''), trim((string)($P['note'] ?? ''))];
            if ($id) { $pdo->prepare("UPDATE fan_app_itinerary SET kind=?, title=?, starts_at=?, ends_at=?, location=?, lat=?, lng=?, note=? WHERE id = ? AND event_id = ?")->execute(array_merge($vals, [$id, $eid])); }
            else $pdo->prepare("INSERT INTO fan_app_itinerary (kind, title, starts_at, ends_at, location, lat, lng, note, event_id) VALUES (?,?,?,?,?,?,?,?,?)")->execute(array_merge($vals, [$eid]));
            break;
        case 'itin_status':
            $id = (int)$P['id']; $st = isset(FH_ITIN_STATUS[$P['status'] ?? '']) ? $P['status'] : 'scheduled';
            $q = $pdo->prepare("SELECT * FROM fan_app_itinerary WHERE id = ? AND event_id = ?"); $q->execute([$id, $eid]); $it = $q->fetch();
            if (!$it) break;
            $new = $st === 'delayed' ? dt($P['new_time'] ?? '') : null;
            if ($st === 'delayed' && !$new) throw new RuntimeException('Give the new time of the delayed item.');
            $pdo->prepare("UPDATE fan_app_itinerary SET status = ?, new_time = ?, reminded = IF(? IS NULL, reminded, 0) WHERE id = ?")->execute([$st, $new, $new, $id]);
            if (in_array($st, ['delayed', 'cancelled'], true) && $st !== $it['status'] || ($st === 'delayed' && $new !== $it['new_time'])) {
                $title = $st === 'cancelled' ? "{$it['title']} is cancelled" : "{$it['title']} is delayed to " . date('H:i', strtotime($new));
                $body = trim((string)($P['reason'] ?? '')) ?: ($st === 'cancelled' ? 'Check the itinerary in the app for the rest of the day.' : 'The itinerary in the app is updated.');
                $pdo->prepare("INSERT INTO fan_app_posts (event_id, kind, title, body, created_by, pushed) VALUES (?,?,?,?,?,?)")
                    ->execute([$eid, $st === 'cancelled' ? 'cancel' : 'schedule', $title, $body, $ME, !empty($P['notify']) ? 1 : 0]);
                $n = !empty($P['notify']) ? fh_notify($pdo, $eid, ($st === 'cancelled' ? '❌ ' : '⏱ ') . $title, $body, "rh-it-$eid-$id-$st") : 0;
                $done = 'Updated, announced in the feed' . (!empty($P['notify']) ? " and sent to $n phone(s)." : '.');
            }
            break;
        case 'itin_del': $pdo->prepare("DELETE FROM fan_app_itinerary WHERE id = ? AND event_id = ?")->execute([(int)$P['id'], $eid]); $done = 'Deleted.'; break;

        case 'spot_save':
            $id = (int)($P['id'] ?? 0);
            if (trim((string)$P['name']) === '') throw new RuntimeException('Give the viewing point a name.');
            $fac = implode(',', array_values(array_intersect(array_keys(FH_FACILITIES), (array)($P['facilities'] ?? []))));
            $photo = null;
            if (!empty($_FILES['photo']['name'])) $photo = fh_save_image($_FILES['photo'], 'spot' . $eid);
            $cols = ['name' => trim((string)$P['name']), 'description' => trim((string)($P['description'] ?? '')), 'lat' => num($P['lat'] ?? ''), 'lng' => num($P['lng'] ?? ''),
                'parking_lat' => num($P['parking_lat'] ?? ''), 'parking_lng' => num($P['parking_lng'] ?? ''), 'parking_note' => trim((string)($P['parking_note'] ?? '')),
                'walk_min' => ($v = num($P['walk_min'] ?? '')) !== null ? (int)$v : null, 'walk_m' => ($v = num($P['walk_m'] ?? '')) !== null ? (int)$v : null,
                'access_roads' => trim((string)($P['access_roads'] ?? '')), 'official_area' => trim((string)($P['official_area'] ?? '')), 'restricted' => trim((string)($P['restricted'] ?? '')),
                'facilities' => $fac, 'contact_name' => trim((string)($P['contact_name'] ?? '')), 'contact_phone' => trim((string)($P['contact_phone'] ?? '')),
                'stages' => trim((string)($P['stages'] ?? '')), 'first_car' => trim((string)($P['first_car'] ?? '')), 'sort_order' => (int)($P['sort_order'] ?? 0), 'active' => !empty($P['active']) ? 1 : 0];
            if ($photo) $cols['photo'] = $photo;
            if (!empty($P['photo_remove'])) $cols['photo'] = '';
            if ($id) { $pdo->prepare("UPDATE fan_app_spots SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($cols))) . " WHERE id = ? AND event_id = ?")->execute(array_merge(array_values($cols), [$id, $eid])); }
            else { $cols['event_id'] = $eid; $pdo->prepare("INSERT INTO fan_app_spots (" . implode(',', array_keys($cols)) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")->execute(array_values($cols)); }
            if (!empty($P['notify'])) { $n = fh_notify($pdo, $eid, '📍 Viewing point updated: ' . $cols['name'], 'Open the spectator guide in Rally Hub for the latest access and parking details.', "rh-spot-$eid-" . ($id ?: 'new')); $done = "Saved and sent to $n phone(s)."; }
            break;
        case 'spot_del': $pdo->prepare("DELETE FROM fan_app_spots WHERE id = ? AND event_id = ?")->execute([(int)$P['id'], $eid]); $done = 'Deleted.'; break;
        case 'spot_import':
            require_once __DIR__ . '/rh_spectator_lib.php';
            $d = rh_spectator_data($pdo, $eid); $n = 0;
            $codes = []; foreach ($d['routes'] ?? [] as $i => $r) $codes[$i] = implode(', ', (array)($r['codes'] ?? []));
            foreach ($d['spots'] ?? [] as $i => $s) {
                $q = $pdo->prepare("SELECT 1 FROM fan_app_spots WHERE event_id = ? AND name = ?"); $q->execute([$eid, (string)$s['name']]);
                if ($q->fetch()) continue;
                $st = implode(', ', array_unique(array_filter(array_map(fn($r) => $codes[$r] ?? '', (array)($s['routes'] ?? [])))));
                $pdo->prepare("INSERT INTO fan_app_spots (event_id, name, description, lat, lng, access_roads, official_area, restricted, stages, sort_order) VALUES (?,?,?,?,?,'','','',?,?)")
                    ->execute([$eid, (string)$s['name'], strip_tags((string)($s['desc'] ?? '')), (float)$s['lat'], (float)$s['lng'], $st, $i + 1]);
                $n++;
            }
            $done = "$n viewing point(s) copied from the spectator map. Add parking, access and facilities to each.";
            break;

        case 'safety_save':
            $lines = fn($k, $keys) => array_values(array_filter(array_map(function ($l) use ($keys) {
                $p = array_map('trim', explode('|', $l)); if (($p[0] ?? '') === '') return null;
                $o = []; foreach ($keys as $i => $k) $o[$k] = $p[$i] ?? ''; return $o; }, preg_split('/\R/', (string)($P[$k] ?? '')))));
            $medical = array_map(fn($m) => ['name' => $m['name'], 'lat' => num($m['lat']), 'lng' => num($m['lng']), 'phone' => $m['phone'], 'note' => $m['note']], $lines('medical', ['name', 'lat', 'lng', 'phone', 'note']));
            $data = ['emergency' => $lines('emergency', ['role', 'name', 'phone']), 'medical' => $medical,
                'control' => trim((string)($P['control_phone'] ?? '')) !== '' || trim((string)($P['control_name'] ?? '')) !== '' ? ['name' => trim((string)$P['control_name']), 'phone' => trim((string)$P['control_phone'])] : null];
            $pdo->prepare("INSERT INTO fan_app_safety (event_id, instructions, data) VALUES (?,?,?) ON DUPLICATE KEY UPDATE instructions = VALUES(instructions), data = VALUES(data)")
                ->execute([$eid, trim((string)($P['instructions'] ?? '')), json_encode($data, JSON_UNESCAPED_UNICODE)]);
            break;

        case 'split_add':
            $v = array_map(fn($k) => num($P[$k] ?? ''), ['lat1', 'lng1', 'lat2', 'lng2']);
            if (in_array(null, $v, true) || !(int)$P['section_id']) throw new RuntimeException('Click two points on the map (one at each edge of the road).');
            $pdo->prepare("INSERT INTO fan_app_splits (section_id, name, lat1, lng1, lat2, lng2, sort_order) VALUES (?,?,?,?,?,?,?)")
                ->execute([(int)$P['section_id'], trim((string)$P['name']) ?: 'Split', $v[0], $v[1], $v[2], $v[3], (int)($P['sort_order'] ?? 0)]);
            break;
        case 'split_del': $pdo->prepare("DELETE FROM fan_app_splits WHERE id = ?")->execute([(int)$P['id']]); $done = 'Deleted.'; break;

        case 'standings_save':
            $season = (int)$P['season']; $tbl = trim((string)$P['tbl']);
            if ($season < 2000 || $tbl === '') throw new RuntimeException('Give the season and the table name (e.g. Drivers).');
            $rows = [];
            foreach (preg_split('/\R/', (string)$P['rows']) as $l) {
                $p = array_map('trim', str_getcsv(str_replace("\t", ',', $l))); if (count($p) < 2 || !is_numeric($p[0])) continue;
                $rows[] = [(int)$p[0], $p[1], $p[2] ?? '', (float)str_replace(',', '.', $p[3] ?? '0'), isset($p[4]) && is_numeric($p[4]) ? (int)$p[4] : null];
            }
            if (!$rows) throw new RuntimeException('No rows read. One per line: position, name, car, points, events.');
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM fan_app_standings WHERE season = ? AND tbl = ?")->execute([$season, $tbl]);
            $ins = $pdo->prepare("INSERT INTO fan_app_standings (season, tbl, pos, name, car, points, events) VALUES (?,?,?,?,?,?,?)");
            foreach ($rows as $r) $ins->execute(array_merge([$season, $tbl], $r));
            $pdo->commit();
            $done = count($rows) . " rows saved in $tbl $season.";
            if (!empty($P['notify'])) { $n = fh_notify($pdo, $eid, "🏆 $tbl standings updated", "The $season championship standings are in the app.", "rh-standings-$season"); $done .= " Sent to $n phone(s)."; }
            break;
        case 'standings_del': $pdo->prepare("DELETE FROM fan_app_standings WHERE season = ? AND tbl = ?")->execute([(int)$P['season'], (string)$P['tbl']]); $done = 'Table deleted.'; break;
        case 'winners_save':
            $n = 0; $ins = $pdo->prepare("INSERT INTO fan_app_winners (year, event_name, driver, co_driver, car) VALUES (?,?,?,?,?)");
            foreach (preg_split('/\R/', (string)$P['rows']) as $l) {
                $p = array_map('trim', str_getcsv(str_replace("\t", ',', $l))); if (count($p) < 3 || !is_numeric($p[0])) continue;
                $ins->execute([(int)$p[0], $p[1], $p[2], $p[3] ?? '', $p[4] ?? '']); $n++;
            }
            $done = "$n winner(s) added.";
            break;
        case 'winner_del': $pdo->prepare("DELETE FROM fan_app_winners WHERE id = ?")->execute([(int)$P['id']]); $done = 'Deleted.'; break;

        case 'crew_save':
            $id = (int)($P['id'] ?? 0); $name = trim((string)$P['name']);
            if ($name === '') throw new RuntimeException('Give the name.');
            $int = fn($k) => ($v = num($P[$k] ?? '')) !== null ? (int)$v : null;
            $cols = ['name' => $name, 'role' => ($P['role'] ?? '') === 'co_driver' ? 'co_driver' : 'driver', 'nat' => trim((string)($P['nat'] ?? '')), 'car' => trim((string)($P['car'] ?? '')),
                'team' => trim((string)($P['team'] ?? '')), 'bio' => trim((string)($P['bio'] ?? '')), 'since' => $int('since'), 'starts' => $int('starts'), 'wins' => $int('wins'),
                'podiums' => $int('podiums'), 'titles' => $int('titles')];
            if (!empty($_FILES['photo']['name'])) $cols['photo'] = fh_save_image($_FILES['photo'], 'crew');
            if ($id) $pdo->prepare("UPDATE fan_app_crews SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($cols))) . " WHERE id = ?")->execute(array_merge(array_values($cols), [$id]));
            else $pdo->prepare("INSERT INTO fan_app_crews (" . implode(',', array_keys($cols)) . ", photo) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ", ?)")->execute(array_merge(array_values($cols), [$cols['photo'] ?? '']));
            break;
        case 'crew_del': $pdo->prepare("DELETE FROM fan_app_crews WHERE id = ?")->execute([(int)$P['id']]); $done = 'Deleted.'; break;

        case 'poll_add':
            $q = trim((string)$P['question']);
            $opts = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$P['options']))));
            if ($q === '' || count($opts) < 2) throw new RuntimeException('A poll needs a question and at least two options (one per line).');
            $kind = isset(FH_POLL_KINDS[$P['kind'] ?? '']) ? $P['kind'] : 'poll';
            $pdo->prepare("INSERT INTO fan_app_polls (event_id, kind, question, options, show_results) VALUES (?,?,?,?,?)")
                ->execute([!empty($P['all_events']) ? null : $eid, $kind, $q, json_encode(array_slice($opts, 0, 40), JSON_UNESCAPED_UNICODE), !empty($P['show_results']) ? 1 : 0]);
            if (!empty($P['notify'])) { $n = fh_notify($pdo, $eid, '🗳 ' . (FH_POLL_KINDS[$kind] ?? 'Fan poll'), $q, 'rh-poll-' . $pdo->lastInsertId()); $done = "Poll open, sent to $n phone(s)."; }
            break;
        case 'poll_status':
            $st = in_array($P['status'] ?? '', ['open', 'closed', 'hidden'], true) ? $P['status'] : 'open';
            $pdo->prepare("UPDATE fan_app_polls SET status = ? WHERE id = ?")->execute([$st, (int)$P['id']]); break;
        case 'poll_results': $pdo->prepare("UPDATE fan_app_polls SET show_results = 1 - show_results WHERE id = ?")->execute([(int)$P['id']]); break;
        case 'poll_del': $pdo->prepare("DELETE FROM fan_app_polls WHERE id = ?")->execute([(int)$P['id']]); $pdo->prepare("DELETE FROM fan_app_votes WHERE poll_id = ?")->execute([(int)$P['id']]); $done = 'Deleted.'; break;

        case 'photo_set':
            $st = in_array($P['status'] ?? '', ['approved', 'rejected', 'pending'], true) ? $P['status'] : 'pending';
            $award = in_array($P['award'] ?? '', ['', 'photo', 'fan'], true) ? $P['award'] : '';
            if ($award !== '') $pdo->prepare("UPDATE fan_app_photos SET award = '' WHERE event_id = ? AND award = ?")->execute([$eid, $award]);
            $pdo->prepare("UPDATE fan_app_photos SET status = ?, award = ? WHERE id = ?")->execute([$award !== '' ? 'approved' : $st, $award, (int)$P['id']]);
            break;
        case 'photo_del':
            $q = $pdo->prepare("SELECT file FROM fan_app_photos WHERE id = ?"); $q->execute([(int)$P['id']]);
            if ($f = $q->fetchColumn()) @unlink(fh_upload_dir() . '/' . basename((string)$f));
            $pdo->prepare("DELETE FROM fan_app_photos WHERE id = ?")->execute([(int)$P['id']]); $done = 'Deleted.'; break;
        case 'comment_set':
            $st = in_array($P['status'] ?? '', ['approved', 'rejected'], true) ? $P['status'] : 'pending';
            $pdo->prepare("UPDATE fan_app_comments SET status = ? WHERE id = ?")->execute([$st, (int)$P['id']]); break;
        case 'sms_test':
            $ph = fp_phone((string)($P['phone'] ?? ''));
            if (!$ph) throw new RuntimeException('Write a Uganda mobile number, e.g. 0772123456.');
            $x = rh_sms_send($ph[0], 'Rally Hub: test message. Fans who subscribe get their welcome and thank-you messages like this one.');
            if (!$x['ok']) throw new RuntimeException('SMS not sent: ' . $x['error']);
            $done = 'Test SMS sent to +' . $ph[0] . (!empty($x['cost']) ? ' (cost ' . $x['cost'] . ')' : '') . '.';
            break;
        case 'sms_resend':   // subscribers of the last 7 days who never got their welcome / thank-you message
            $rows = $pdo->query("SELECT s.* FROM fan_subscriptions s WHERE s.status = 'paid' AND s.provider <> 'test' AND s.created_at > NOW() - INTERVAL 7 DAY AND s.expires_at > NOW()
                AND NOT EXISTS (SELECT 1 FROM fan_messages m WHERE m.sub_id = s.id AND m.status = 'sent' AND m.kind IN ('welcome','thanks')) ORDER BY s.id LIMIT 200")->fetchAll();
            $ok = 0; $bad = 0; $why = '';
            foreach ($rows as $sub) { $x = fan_notify($pdo, $sub, $sub['provider'] === 'trial' ? 'welcome' : 'thanks'); if ($x['ok']) $ok++; else { $bad++; $why = (string)$x['error']; } }
            $done = $rows ? "Sent $ok message(s)" . ($bad ? ", $bad failed: $why" : '') . '.' : 'Everyone who subscribed in the last 7 days already got their message.';
            break;
        case 'alert_send':
            $t = trim((string)$P['title']); $b = trim((string)$P['body']);
            if ($t === '') throw new RuntimeException('Write the alert title.');
            $n = fh_notify($pdo, $eid, $t, $b, 'rh-manual-' . time()); $done = "Sent to $n phone(s).";
            break;
        default: $done = '';
        }
        fh_cache_clear();
        $_SESSION['fan_admin_msg'] = $done;
        header('Location: fan_app_admin.php?tab=' . urlencode($tab) . '&event=' . $eid . (isset($P['sid']) ? '&sid=' . (int)$P['sid'] : ''));
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $err = $e instanceof RuntimeException ? $e->getMessage() : 'Could not save: ' . $e->getMessage();
    }
}

// ───────────────────────── Page ─────────────────────────
$f = fn($name, $value = '', $attrs = '') => '<input name="' . h($name) . '" value="' . h($value) . '" ' . $attrs . '>';
$csrf = '<input type="hidden" name="csrf" value="' . h($CSRF) . '"><input type="hidden" name="event" value="' . $eid . '">';
$btn = fn($do, $label, $id = 0, $extra = '', $cls = '') => '<form method="post" class="inline">' . $csrf . '<input type="hidden" name="do" value="' . h($do) . '"><input type="hidden" name="id" value="' . (int)$id . '">' . $extra . '<button class="' . $cls . '">' . $label . '</button></form>';
$pending = ['photos' => (int)$pdo->query("SELECT COUNT(*) FROM fan_app_photos WHERE status = 'pending'")->fetchColumn(),
    'comments' => (int)$pdo->query("SELECT COUNT(*) FROM fan_app_comments WHERE status = 'pending'")->fetchColumn()];
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>Fan app · Rally Hub</title>
<link rel="stylesheet" href="fan_app/lib/leaflet/leaflet.css">
<style>
:root{--red:#E10600;--red2:#B80500;--navy:#0B1530;--navy2:#13204A;--ink:#0F172A;--ink2:#334155;--mute:#64748B;--line:#E2E8F0;--bg:#F3F5F9;--ok:#16A34A;--amber:#D97706;--violet:#4F46E5;--r:16px;--sh:0 1px 2px rgba(15,23,42,.05),0 4px 14px rgba(15,23,42,.06)}
*{box-sizing:border-box}html{scroll-behavior:smooth}
body{margin:0;font:14px/1.5 Inter,system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--ink);-webkit-font-smoothing:antialiased}
a{color:var(--red);font-weight:600;text-decoration:none}a:hover{text-decoration:underline}
header{position:sticky;top:0;z-index:1100;background:linear-gradient(90deg,var(--navy),var(--navy2));color:#fff;padding:10px 22px;display:flex;gap:14px;align-items:center;flex-wrap:wrap;box-shadow:0 2px 0 var(--red)}
header .brand{display:flex;align-items:center;gap:10px;color:#fff;text-decoration:none}header .brand img{width:38px;height:38px;border-radius:50%;background:#fff}
header h1{font-size:17px;margin:0;font-weight:800;letter-spacing:-.2px}header h1 span{color:#FF4D47;font-weight:700}header h1 small{display:block;font-size:11.5px;color:#94A3B8;font-weight:500;letter-spacing:0}
header .sp{flex:1}
header select{padding:8px 34px 8px 12px;border-radius:10px;border:1px solid rgba(255,255,255,.18);background:rgba(255,255,255,.08) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%23fff' stroke-width='2' fill='none'/%3E%3C/svg%3E") no-repeat right 12px center;color:#fff;font:inherit;font-weight:600;appearance:none;max-width:340px;margin:0}
header select option{color:var(--ink)}
header .st{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:700;padding:5px 10px;border-radius:999px;background:rgba(255,255,255,.1)}
header .st:before{content:"";width:7px;height:7px;border-radius:50%;background:#94A3B8}header .st.live:before{background:#FF4D47;box-shadow:0 0 0 3px rgba(255,77,71,.3)}header .st.official:before,header .st.amended:before{background:#22C55E}header .st.provisional:before{background:#F59E0B}
header a.back{color:#CBD5E1;font-weight:600}
nav{position:sticky;top:58px;z-index:1090;display:flex;gap:6px;overflow-x:auto;padding:10px 22px;background:#fff;border-bottom:1px solid var(--line);scrollbar-width:thin}
nav a{flex:none;display:inline-flex;align-items:center;gap:6px;padding:7px 13px;border-radius:999px;color:var(--ink2);text-decoration:none;font-weight:600;font-size:13.5px;border:1px solid var(--line);background:#fff;transition:.15s}
nav a:hover{border-color:#CBD5E1;background:#F8FAFC;text-decoration:none}nav a i{font-style:normal;font-size:14px}
nav a.on{background:var(--red);border-color:var(--red);color:#fff;box-shadow:0 3px 10px rgba(225,6,0,.25)}
nav a .b{background:var(--amber);color:#fff;border-radius:9px;padding:0 6px;font-size:11px;margin-left:2px}nav a.on .b{background:#fff;color:var(--red)}
main{max-width:1180px;margin:0 auto;padding:20px 22px 60px}
.card{background:#fff;border-radius:var(--r);padding:18px 20px;margin-bottom:16px;box-shadow:var(--sh);border:1px solid rgba(15,23,42,.04)}
.card h2{font-size:16.5px;margin:0 0 6px;font-weight:800;letter-spacing:-.2px;display:flex;align-items:center;gap:8px}.card h2:before{content:"";width:4px;height:16px;border-radius:2px;background:var(--red)}
.card h3{font-size:14px;margin:14px 0 6px}.card > p.hint:first-of-type{margin-top:0}
.count{font-size:12px;background:#F1F5F9;color:var(--mute);border-radius:999px;padding:1px 9px;font-weight:700}
.two{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px}.two .card{margin-bottom:0}.two + .card,.two + .two{margin-top:16px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px 14px}.grid .w{grid-column:1/-1}
label{display:block;font-weight:600;font-size:12.5px;color:var(--ink2)}label small{font-weight:400;color:var(--mute)}
input,select,textarea{width:100%;padding:9px 11px;border:1px solid #CBD5E1;border-radius:10px;font:inherit;margin-top:4px;background:#fff;transition:border-color .15s,box-shadow .15s}
input:focus,select:focus,textarea:focus{outline:0;border-color:var(--red);box-shadow:0 0 0 3px rgba(225,6,0,.12)}
textarea{min-height:84px}input[type=checkbox]{width:auto;margin-right:8px;accent-color:var(--red)}input[type=file]{padding:7px}
.chk{display:flex;align-items:center;font-weight:500}
button,.btn{display:inline-block;background:var(--red);color:#fff;border:0;border-radius:10px;padding:9px 16px;cursor:pointer;font:inherit;font-weight:700;text-decoration:none;transition:.15s;box-shadow:0 2px 6px rgba(225,6,0,.2)}
button:hover,.btn:hover{background:var(--red2);text-decoration:none}button:disabled{opacity:.45;cursor:default;box-shadow:none}
button.sec,.btn.sec{background:#fff;color:var(--ink);border:1px solid #CBD5E1;box-shadow:none}button.sec:hover,.btn.sec:hover{background:#F8FAFC}
button.ok{background:var(--ok);box-shadow:none}button.sm{padding:5px 10px;font-size:12.5px;border-radius:8px}
form.inline{display:inline}
.tw{overflow-x:auto;margin:0 -4px}
table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:9px 10px;border-bottom:1px solid var(--line);vertical-align:top}
th{font-size:11px;color:var(--mute);text-transform:uppercase;letter-spacing:.5px;background:#F8FAFC;font-weight:700}tr:last-child td{border-bottom:0}tbody tr:hover td,tr:hover td{background:#FAFBFD}
td.nw{white-space:nowrap}td.mono{font-variant-numeric:tabular-nums;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:13px}
.msg{background:#DCFCE7;color:#14532D;padding:11px 15px;border-radius:12px;margin-bottom:14px;border:1px solid #BBF7D0;font-weight:600}.err{background:#FEE2E2;color:#7F1D1D;padding:11px 15px;border-radius:12px;margin-bottom:14px;border:1px solid #FECACA}
.tag{display:inline-block;padding:2px 9px;border-radius:999px;font-size:11.5px;font-weight:700;background:#E2E8F0;color:var(--ink2)}.tag.red{background:#FEE2E2;color:#991B1B}.tag.green{background:#DCFCE7;color:#166534}.tag.amber{background:#FEF3C7;color:#92400E}.tag.violet{background:#EEF0FF;color:var(--violet)}
.tag.big{font-size:14px;padding:6px 14px;letter-spacing:.3px;text-transform:uppercase}
.status-line{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:6px 0 2px}
.steps{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:12px 0}.steps div{border-radius:12px;padding:10px 12px;background:#F8FAFC;border:1px solid var(--line);position:relative}
.steps b{display:block;font-size:13.5px}.steps span{font-size:12px;color:var(--mute)}.steps .done{background:#F0FDF4;border-color:#BBF7D0}.steps .done b:after{content:" \2713";color:var(--ok)}
.steps .on{background:var(--navy);border-color:var(--navy);color:#fff}.steps .on span{color:#CBD5E1}
@media (max-width:640px){.steps{grid-template-columns:1fr 1fr}header{padding:10px 14px}nav{padding:8px 14px;top:auto;position:static}main{padding:14px 12px 50px}.card{padding:15px}.stats{grid-template-columns:1fr 1fr;gap:10px}.stat{padding:13px}.stat b{font-size:22px}}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:12px}
.stat{background:#fff;border-radius:var(--r);padding:16px 16px 14px;box-shadow:var(--sh);color:var(--mute);font-size:13px;font-weight:600;position:relative;border:1px solid rgba(15,23,42,.04);border-top:3px solid #CBD5E1}
.stat b{font-size:28px;display:block;color:var(--ink);font-weight:800;letter-spacing:-.5px;line-height:1.15}.stat i{position:absolute;right:14px;top:12px;font-style:normal;font-size:20px;opacity:.85}
.stat.good{border-top-color:var(--ok)}.stat.warn{border-top-color:var(--amber)}.stat.red{border-top-color:var(--red)}.stat a{font-weight:700}
.photos{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px}.photos .p{background:#fff;border-radius:12px;overflow:hidden;border:1px solid var(--line)}.photos img{width:100%;height:160px;object-fit:cover;display:block}.photos .p div{padding:8px}
#map{height:380px;border-radius:12px;margin:8px 0}.hint{color:var(--mute);font-size:12.5px}
</style></head><body>
<?php
$hdrStatus = null;
if ($ev) { $es = fa_event_state($ev); $hdrStatus = ($ev['status'] ?? '') === 'completed' ? ['official', 'Official'] : (in_array($es, ['live', 'today'], true) ? ['live', 'Live today'] : ($es === 'finished' ? ['provisional', 'Provisional'] : ['', 'Upcoming'])); }
?>
<header><a class="brand" href="fan_app_admin.php"><img src="website/assets/img/rallyhub-logo-round.png" alt=""><h1>Rally Hub <span>Fan app</span><small>Manage the app and fan.rally-hub.app</small></h1></a>
<div class="sp"></div>
<form method="get"><input type="hidden" name="tab" value="<?= h($tab) ?>"><select name="event" onchange="this.form.submit()" aria-label="Event">
<?php foreach ($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$e['id'] === $eid ? 'selected' : '' ?>><?= h($e['event_name']) ?> · <?= h($e['event_date']) ?></option><?php endforeach; ?>
</select></form>
<?php if ($hdrStatus): ?><span class="st <?= $hdrStatus[0] ?>"><?= h($hdrStatus[1]) ?></span><?php endif; ?>
<a class="back" href="index.php">&larr; Dashboard</a></header>
<nav><?php foreach ($TABS as $k => $v): ?><a href="?tab=<?= $k ?>&event=<?= $eid ?>" class="<?= $k === $tab ? 'on' : '' ?>"><i><?= $ICONS[$k] ?? '' ?></i><?= h($v) ?><?php if ($k === 'moderate' && array_sum($pending)): ?><span class="b"><?= array_sum($pending) ?></span><?php endif; ?></a><?php endforeach; ?></nav>
<main>
<?php if ($msg !== ''): ?><div class="msg"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
<?php if (!$ev && $tab !== 'season' && $tab !== 'crews'): ?><div class="card">Choose an event at the top.</div><?php else: ?>

<?php if ($tab === 'overview'):
    $m = $pdo->query("SELECT SUM(plan = 'trial') trial, SUM(plan <> 'trial') paid FROM fan_subscriptions WHERE status = 'paid' AND expires_at > NOW()")->fetch();
    $phones = 0; try { $q = $pdo->prepare("SELECT COUNT(*) FROM results_push_app WHERE event_id = ?"); $q->execute([$eid]); $phones = (int)$q->fetchColumn(); } catch (Throwable $e) {}
    $cnt = fn($t, $w = '1=1') => (int)$pdo->query("SELECT COUNT(*) FROM $t WHERE $w")->fetchColumn();
?>
<?php
    $smsBad = (int)$pdo->query("SELECT COUNT(*) FROM fan_messages WHERE status = 'failed' AND created_at > NOW() - INTERVAL 7 DAY")->fetchColumn();
    $changes = (int)$pdo->query("SELECT COUNT(*) FROM fan_app_result_log WHERE event_id = $eid")->fetchColumn();
    $waiting = $pending['photos'] + $pending['comments'];
?>
<div class="stats">
  <div class="stat good"><i>&#128179;</i><b><?= (int)$m['paid'] ?></b>Paid fan packages now</div>
  <div class="stat"><i>&#127881;</i><b><?= (int)$m['trial'] ?></b>Fans on the free trial</div>
  <div class="stat"><i>&#128276;</i><b><?= $phones ?></b>Phones with alerts for this event</div>
  <div class="stat <?= $waiting ? 'warn' : '' ?>"><i>&#128247;</i><b><?= $waiting ?></b>Waiting for your check · <a href="?tab=moderate&event=<?= $eid ?>">open</a></div>
  <div class="stat <?= $hdrStatus && $hdrStatus[0] === 'official' ? 'good' : ($hdrStatus && $hdrStatus[0] === 'live' ? 'red' : '') ?>"><i>&#127937;</i><b style="font-size:20px;padding:5px 0 3px"><?= h($hdrStatus[1] ?? '–') ?></b>Results status<?= $changes ? " · $changes change(s)" : '' ?> · <a href="?tab=results&event=<?= $eid ?>">open</a></div>
  <div class="stat <?= !rh_sms_configured() || $smsBad ? 'warn' : 'good' ?>"><i>&#128172;</i><b style="font-size:20px;padding:5px 0 3px"><?= rh_sms_configured() ? ($smsBad ? "$smsBad failed" : 'Working') : 'Not set up' ?></b>Subscriber SMS · <a href="?tab=messages&event=<?= $eid ?>">open</a></div>
</div>
<div class="card" style="margin-top:16px"><h2>This event in the app</h2><table>
<tr><td>Results status</td><td><?= h($hdrStatus[1] ?? '–') ?><?= $changes ? " · $changes change(s) to published times" : '' ?></td><td><a href="?tab=results&event=<?= $eid ?>">Open</a></td></tr>
<tr><td>Announcements</td><td><?= $cnt('fan_app_posts', "event_id = $eid") ?></td><td><a href="?tab=posts&event=<?= $eid ?>">Manage</a></td></tr>
<tr><td>Itinerary items</td><td><?= $cnt('fan_app_itinerary', "event_id = $eid") ?></td><td><a href="?tab=itinerary&event=<?= $eid ?>">Manage</a></td></tr>
<tr><td>Viewing points in the guide</td><td><?= $cnt('fan_app_spots', "event_id = $eid") ?></td><td><a href="?tab=guide&event=<?= $eid ?>">Manage</a></td></tr>
<tr><td>Safety information</td><td><?= $cnt('fan_app_safety', "event_id = $eid") ? 'Set' : '<span class="tag amber">Standard text only</span>' ?></td><td><a href="?tab=safety&event=<?= $eid ?>">Manage</a></td></tr>
<tr><td>Split points</td><td><?= (int)$pdo->query("SELECT COUNT(*) FROM fan_app_splits f JOIN rally_sections s ON s.id = f.section_id WHERE s.event_id = $eid")->fetchColumn() ?></td><td><a href="?tab=splits&event=<?= $eid ?>">Manage</a></td></tr>
<tr><td>Polls</td><td><?= $cnt('fan_app_polls', "event_id = $eid OR event_id IS NULL") ?></td><td><a href="?tab=community&event=<?= $eid ?>">Manage</a></td></tr>
</table></div>
<div class="card"><h2>Send a phone alert</h2><p class="hint">Goes to every phone that follows this event's news in the app. Use it for important, short messages.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="alert_send"><div class="grid">
<label>Title<?= $f('title', '', 'maxlength="80" required') ?></label><label class="w">Message<?= $f('body', '', 'maxlength="180"') ?></label></div><p><button onclick="return confirm('Send this alert to every fan following this event?')">Send alert</button></p></form></div>

<?php elseif ($tab === 'results'):
    $rs = null; $rsErr = '';
    try { $rs = fh_result_status($pdo, $ev, fh_results($pdo, $eid)['payload']); } catch (Throwable $e) { $rsErr = $e->getMessage(); }
    $rsTag = ['live' => 'red', 'provisional' => 'amber', 'official' => 'green', 'amended' => 'violet', 'upcoming' => ''];
    $flags = [];
    try { $q = $pdo->prepare("SELECT f.*, rs.section_code FROM red_flags f LEFT JOIN rally_sections rs ON rs.id = f.section_id WHERE f.event_id = ? ORDER BY COALESCE(f.issued_at, f.created_at) DESC LIMIT 50"); $q->execute([$eid]); $flags = $q->fetchAll(); } catch (Throwable $e) {}
    $q = $pdo->prepare("SELECT section_code, section_name FROM rally_sections WHERE event_id = ? AND status = 'cancelled' ORDER BY id"); $q->execute([$eid]); $cancelled = $q->fetchAll();
    $q = $pdo->prepare("SELECT * FROM fan_app_result_log WHERE event_id = ? ORDER BY id DESC LIMIT 200"); $q->execute([$eid]); $log = $q->fetchAll();
?>
<div class="card"><h2>What fans see on the results</h2>
<?php if ($rs): ?>
<div class="status-line"><span class="tag big <?= $rsTag[$rs['status']] ?? '' ?>"><?= h($rs['status_label']) ?></span>
<?php if ($rs['official_at']): ?><span class="hint">Official since <?= h(date('j M Y H:i', strtotime($rs['official_at']))) ?></span><?php endif; ?></div>
<p><?= h($rs['status_note']) ?></p>
<div class="steps">
  <div class="<?= in_array($rs['status'], ['live'], true) ? 'on' : (in_array($rs['status'], ['provisional', 'official', 'amended'], true) ? 'done' : '') ?>"><b>Live</b><span>The rally is running today</span></div>
  <div class="<?= $rs['status'] === 'provisional' ? 'on' : (in_array($rs['status'], ['official', 'amended'], true) ? 'done' : '') ?>"><b>Provisional</b><span>Times can still change</span></div>
  <div class="<?= $rs['status'] === 'official' ? 'on' : ($rs['status'] === 'amended' ? 'done' : '') ?>"><b>Official</b><span>Event closed by you</span></div>
  <div class="<?= $rs['status'] === 'amended' ? 'on' : '' ?>"><b>Amended</b><span>Changed after official</span></div>
</div>
<p class="hint">Results become <b>Official</b> when you set the event's status to <b>Completed</b>. Setting it back to Active makes them provisional again.</p>
<p><a class="btn" href="edit_event.php?id=<?= $eid ?>"><?= in_array($rs['status'], ['official', 'amended'], true) ? 'Reopen the event' : 'Publish official results' ?> (Edit event › Status)</a>
<a class="btn sec" href="results_public.php?event_id=<?= $eid ?>" target="_blank">Open the results page</a></p>
<?php else: ?><p class="err">Could not work out the results status<?= $rsErr !== '' ? ': ' . h($rsErr) : '' ?>.</p><?php endif; ?>
</div>

<div class="card"><h2>Changes to published times <span class="count"><?= count($log) ?></span></h2>
<p class="hint">Every time a crew's stage time or penalty changed after it was already shown to fans. Fans see this list in the app under Results. New times arriving as crews finish are not changes.</p>
<div class="tw"><table><tr><th>When</th><th>Car</th><th>Stage</th><th>What</th><th>Before</th><th>After</th><th></th></tr>
<?php foreach ($log as $c): ?><tr><td class="nw"><?= h(date('j M H:i:s', strtotime($c['created_at']))) ?></td><td><b>#<?= h($c['car']) ?></b> <?= h($c['driver']) ?></td><td><?= h($c['stage']) ?></td>
<td><?= $c['what'] === 'penalty' ? 'Penalty' : 'Stage time' ?></td><td class="mono"><?= h($c['before_v']) ?></td><td class="mono"><b><?= h($c['after_v']) ?></b></td>
<td><?= $c['after_official'] ? '<span class="tag violet">After official</span>' : '' ?></td></tr><?php endforeach; ?>
<?php if (!$log): ?><tr><td colspan="7" class="hint">No published time has changed.</td></tr><?php endif; ?></table></div></div>

<div class="two">
<div class="card"><h2>Red flags <span class="count"><?= count($flags) ?></span></h2><p class="hint">From Race Control. Every fan sees these in the live feed, members or not.</p>
<div class="tw"><table><tr><th>Stage</th><th>Issued</th><th>Status</th></tr>
<?php foreach ($flags as $fl): ?><tr><td><b><?= h($fl['section_code'] ?: $fl['stage_name']) ?></b></td><td class="nw"><?= h(date('j M H:i', strtotime((string)($fl['issued_at'] ?: $fl['created_at'])))) ?></td>
<td><?= ($fl['status'] ?? '') === 'active' && empty($fl['deactivated_at']) ? '<span class="tag red">Active</span>' : '<span class="tag green">Cleared</span>' ?></td></tr><?php endforeach; ?>
<?php if (!$flags): ?><tr><td colspan="3" class="hint">No red flags.</td></tr><?php endif; ?></table></div>
<p><a href="red_flag.php">Race Control: red flags</a></p></div>
<div class="card"><h2>Cancelled stages <span class="count"><?= count($cancelled) ?></span></h2><p class="hint">A stage set to Cancelled shows in every fan's live feed.</p>
<div class="tw"><table><tr><th>Stage</th><th>Name</th></tr>
<?php foreach ($cancelled as $c): ?><tr><td><b><?= h($c['section_code']) ?></b></td><td><?= h($c['section_name']) ?></td></tr><?php endforeach; ?>
<?php if (!$cancelled): ?><tr><td colspan="2" class="hint">No stage is cancelled.</td></tr><?php endif; ?></table></div></div>
</div>

<?php elseif ($tab === 'messages'):
    $smsOn = rh_sms_configured();
    $st7 = $pdo->query("SELECT SUM(status = 'sent') ok, SUM(status = 'failed') bad FROM fan_messages WHERE created_at > NOW() - INTERVAL 7 DAY")->fetch();
    $missed = (int)$pdo->query("SELECT COUNT(*) FROM fan_subscriptions s WHERE s.status = 'paid' AND s.provider <> 'test' AND s.created_at > NOW() - INTERVAL 7 DAY AND s.expires_at > NOW()
        AND NOT EXISTS (SELECT 1 FROM fan_messages m WHERE m.sub_id = s.id AND m.status = 'sent' AND m.kind IN ('welcome','thanks'))")->fetchColumn();
    $msgs = $pdo->query("SELECT m.*, s.name FROM fan_messages m LEFT JOIN fan_subscriptions s ON s.id = m.sub_id ORDER BY m.id DESC LIMIT 100")->fetchAll();
    $kinds = ['welcome' => 'Welcome (free trial)', 'thanks' => 'Thank you (paid)', 'ends' => 'Trial ends tomorrow', 'ended' => 'Trial ended'];
?>
<div class="stats">
  <div class="stat <?= $smsOn ? 'good' : 'warn' ?>"><i>&#128241;</i><b><?= $smsOn ? 'On' : 'Off' ?></b>Africa's Talking SMS<?= $smsOn ? ' · ' . h(rh_secret('at_sender') ?: 'shared number') : '' ?></div>
  <div class="stat"><i>&#9989;</i><b><?= (int)$st7['ok'] ?></b>Sent in the last 7 days</div>
  <div class="stat <?= (int)$st7['bad'] ? 'warn' : '' ?>"><i>&#9888;&#65039;</i><b><?= (int)$st7['bad'] ?></b>Failed in the last 7 days</div>
  <div class="stat <?= $missed ? 'warn' : '' ?>"><i>&#128100;</i><b><?= $missed ?></b>Subscribers without their message</div>
</div>
<?php if (!$smsOn): ?><div class="err" style="margin-top:16px">SMS is not set up: add <b>at_username</b> and <b>at_api_key</b> (and optionally <b>at_sender</b>) to config/secrets.php on the server.</div><?php endif; ?>
<div class="two" style="margin-top:16px">
<div class="card"><h2>Send a test SMS</h2><p class="hint">Checks that Africa's Talking works and the account has credit.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="sms_test"><label>Phone number<?= $f('phone', '', 'placeholder="0772 123456" required inputmode="tel"') ?></label><p><button>Send test</button></p></form></div>
<div class="card"><h2>Resend missed messages</h2><p class="hint">For fans who subscribed in the last 7 days and never got their welcome or thank-you message, for example when the SMS credit ran out.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="sms_resend"><p><button <?= $missed ? '' : 'disabled' ?> onclick="return confirm('Send the message to <?= $missed ?> fan(s)?')">Resend to <?= $missed ?> fan(s)</button></p></form></div>
</div>
<div class="card"><h2>Latest messages</h2><p class="hint">What each fan was sent when they subscribed. SMS goes first; WhatsApp is only a backup when the SMS cannot go.</p>
<div class="tw"><table><tr><th>When</th><th>Fan</th><th>Message</th><th>Channel</th><th>Result</th></tr>
<?php foreach ($msgs as $mm): ?><tr><td class="nw"><?= h(date('j M H:i', strtotime($mm['created_at']))) ?></td><td><?= h($mm['name'] ?: 'Fan') ?><br><span class="hint">+<?= h($mm['phone']) ?></span></td>
<td><?= h($kinds[$mm['kind']] ?? $mm['kind']) ?></td><td><?= $mm['channel'] === 'sms' ? 'SMS' : 'WhatsApp' ?></td>
<td><?= $mm['status'] === 'sent' ? '<span class="tag green">Sent</span>' : '<span class="tag red">Failed</span> <span class="hint">' . h($mm['error']) . '</span>' ?></td></tr><?php endforeach; ?>
<?php if (!$msgs): ?><tr><td colspan="5" class="hint">No messages yet.</td></tr><?php endif; ?></table></div></div>

<?php elseif ($tab === 'event'):
    $q = $pdo->prepare("SELECT data FROM fan_app_events WHERE event_id = ?"); $q->execute([$eid]);
    $d = array_merge(fa_event_extras()[$eid] ?? [], json_decode((string)$q->fetchColumn(), true) ?: []);
?>
<div class="card"><h2>Event page in the app</h2><p class="hint">Empty fields use what is already set for the event.</p>
<form method="post" enctype="multipart/form-data"><?= $csrf ?><input type="hidden" name="do" value="event_save"><div class="grid">
<label>Tagline<?= $f('tagline', $d['tagline'] ?? '') ?></label>
<label>Round <small>e.g. Round 4</small><?= $f('round', $d['round'] ?? '') ?></label>
<label>Venue<?= $f('venue', $d['venue'] ?? '') ?></label>
<label>Date as shown<?= $f('date_text', $d['date_text'] ?? '', 'placeholder="Saturday 26th December 2026"') ?></label>
<label>Start (countdown)<?= $f('start', !empty($d['start']) ? date('Y-m-d\TH:i', strtotime($d['start'])) : '', 'type="datetime-local"') ?></label>
<label>Organiser<?= $f('organiser', $d['organiser'] ?? '') ?></label>
<label>Place for directions <small>Google Maps search</small><?= $f('map_query', $d['map_query'] ?? '') ?></label>
<label>Poster <small>JPEG/PNG/WebP</small><input type="file" name="poster" accept="image/*"><?php if (!empty($d['poster'])): ?><span class="hint"><a href="<?= h($d['poster']) ?>" target="_blank">current poster</a> · <label class="chk"><input type="checkbox" name="poster_remove" value="1">remove</label></span><?php endif; ?></label>
<label class="w">About the event<textarea name="about"><?= h($d['about'] ?? '') ?></textarea></label>
<label class="w">Notice on the home screen <small>red banner, e.g. a cancelled loop</small><textarea name="notice" style="min-height:50px"><?= h($d['notice'] ?? '') ?></textarea></label>
<label class="chk"><input type="checkbox" name="notify" value="1">Send a changed notice as a phone alert</label>
<label class="chk"><input type="checkbox" name="hide" value="1" <?= !empty($d['hide']) ? 'checked' : '' ?>>Hide this event from the app</label>
</div><p><button>Save</button></p></form></div>

<?php elseif ($tab === 'posts'): $posts = fh_posts($pdo, $eid, 200); ?>
<div class="card"><h2>New announcement</h2><p class="hint">Shows in the app's live feed, next to the automatic updates (starts, finishes, leaders, penalties).</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="post_add"><div class="grid">
<label>Type<select name="kind"><?php foreach (FH_KINDS_POST as $k => $v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
<label class="w">Title<?= $f('title', '', 'maxlength="160" required') ?></label>
<label class="w">Text<textarea name="body"></textarea></label>
<label class="chk"><input type="checkbox" name="notify" value="1" checked>Send as a phone alert</label>
<label class="chk"><input type="checkbox" name="pinned" value="1">Pin at the top</label>
<label class="chk"><input type="checkbox" name="comments" value="1">Fans may comment (you check each comment)</label>
<label class="chk"><input type="checkbox" name="all_events" value="1">For every event (season news)</label>
</div><p><button>Post</button></p></form></div>
<div class="card"><h2>Announcements</h2><table><tr><th>When</th><th>Announcement</th><th>Comments</th><th></th></tr>
<?php foreach ($posts as $p): ?><tr><td><?= h(date('d M H:i', strtotime($p['at']))) ?></td><td><span class="tag"><?= h($p['label']) ?></span> <?= $p['pinned'] ? '<span class="tag amber">Pinned</span>' : '' ?><br><b><?= h($p['title']) ?></b><br><span class="hint"><?= nl2br(h($p['body'])) ?></span></td>
<td><?= $p['comments_on'] ? $p['comments'] . ' shown' : 'Off' ?></td><td><?= $btn('post_pin', $p['pinned'] ? 'Unpin' : 'Pin', $p['id'], '', 'sec sm') ?> <?= $btn('post_comments', $p['comments_on'] ? 'Close comments' : 'Allow comments', $p['id'], '', 'sec sm') ?> <?= $btn('post_del', 'Delete', $p['id'], '', 'sm') ?></td></tr><?php endforeach; ?>
<?php if (!$posts): ?><tr><td colspan="4" class="hint">No announcements yet.</td></tr><?php endif; ?></table></div>

<?php elseif ($tab === 'itinerary'):
    $items = fh_itinerary($pdo, $eid); $edit = null;
    if (isset($_GET['edit'])) { $q = $pdo->prepare("SELECT * FROM fan_app_itinerary WHERE id = ? AND event_id = ?"); $q->execute([(int)$_GET['edit'], $eid]); $edit = $q->fetch() ?: null; }
    $secs = $pdo->prepare("SELECT section_code, section_name FROM rally_sections WHERE event_id = ? ORDER BY day_number, sort_order, id"); $secs->execute([$eid]); $secs = $secs->fetchAll();
?>
<div class="card"><h2><?= $edit ? 'Edit item' : 'Add to the itinerary' ?></h2><p class="hint">Items show as Upcoming, then Ongoing and Completed by the clock. Mark an item Delayed or Cancelled in the list below: fans see it at once and get an alert. For a stage, put its code (e.g. SS1) in the title so Follow My Driver can show when the crew's next stage starts.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="itin_save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>"><div class="grid">
<label>Type<select name="kind"><?php foreach (FH_KINDS_ITIN as $k => $v): ?><option value="<?= $k ?>" <?= ($edit['kind'] ?? '') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
<label>Title<?= $f('title', $edit['title'] ?? '', 'required list="stages"') ?></label><datalist id="stages"><?php foreach ($secs as $s): ?><option value="<?= h($s['section_code'] . ' ' . $s['section_name']) ?>"><?php endforeach; ?></datalist>
<label>Starts<?= $f('starts_at', dtl($edit['starts_at'] ?? ''), 'type="datetime-local" required') ?></label>
<label>Ends <small>optional</small><?= $f('ends_at', dtl($edit['ends_at'] ?? ''), 'type="datetime-local"') ?></label>
<label>Place<?= $f('location', $edit['location'] ?? '') ?></label>
<label>Latitude <small>optional</small><?= $f('lat', $edit['lat'] ?? '') ?></label><label>Longitude<?= $f('lng', $edit['lng'] ?? '') ?></label>
<label class="w">Note<?= $f('note', $edit['note'] ?? '', 'maxlength="400"') ?></label>
</div><p><button><?= $edit ? 'Save' : 'Add' ?></button> <?php if ($edit): ?><a href="?tab=itinerary&event=<?= $eid ?>">Cancel</a><?php endif; ?></p></form></div>
<div class="card"><h2>Itinerary</h2><table><tr><th>Time</th><th>Item</th><th>Status</th><th>Change status</th><th></th></tr>
<?php foreach ($items as $i): ?><tr><td><?= h(date('D H:i', strtotime($i['new_time'] ?? $i['starts']))) ?><?= $i['new_time'] ? '<br><s class="hint">' . h(date('H:i', strtotime($i['starts']))) . '</s>' : '' ?></td>
<td><span class="tag"><?= h($i['kind_label']) ?></span> <b><?= h($i['title']) ?></b><br><span class="hint"><?= h($i['location']) ?> <?= h($i['note']) ?></span></td>
<td><span class="tag <?= ['cancelled' => 'red', 'delayed' => 'amber', 'ongoing' => 'green'][$i['status']] ?? '' ?>"><?= h($i['status_label']) ?></span></td>
<td><form method="post" class="inline"><?= $csrf ?><input type="hidden" name="do" value="itin_status"><input type="hidden" name="id" value="<?= $i['id'] ?>">
<select name="status" style="width:auto" onchange="this.form.querySelector('.nt').style.display=this.value==='delayed'?'block':'none'"><?php foreach (FH_ITIN_STATUS as $k => $v): ?><option value="<?= $k ?>" <?= $k === $i['status'] ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
<div class="nt" style="display:<?= $i['status'] === 'delayed' ? 'block' : 'none' ?>"><input type="datetime-local" name="new_time" value="<?= h($i['new_time'] ? date('Y-m-d\TH:i', strtotime($i['new_time'])) : '') ?>"></div>
<input name="reason" placeholder="Reason (optional)"><label class="chk"><input type="checkbox" name="notify" value="1" checked>Alert fans</label><button class="sm">Update</button></form></td>
<td><a href="?tab=itinerary&event=<?= $eid ?>&edit=<?= $i['id'] ?>">Edit</a> <?= $btn('itin_del', 'Delete', $i['id'], '', 'sec sm') ?></td></tr><?php endforeach; ?>
<?php if (!$items): ?><tr><td colspan="5" class="hint">Nothing yet. Add the ceremonial start, scrutineering, service parks, stages, regroups, the power stage and the podium.</td></tr><?php endif; ?></table></div>

<?php elseif ($tab === 'guide'):
    $q = $pdo->prepare("SELECT * FROM fan_app_spots WHERE event_id = ? ORDER BY sort_order, id"); $q->execute([$eid]); $spots = $q->fetchAll();
    $edit = null; if (isset($_GET['edit'])) foreach ($spots as $s) if ((int)$s['id'] === (int)$_GET['edit']) $edit = $s;
    $fac = $edit ? explode(',', (string)$edit['facilities']) : [];
?>
<div class="card"><h2><?= $edit ? 'Edit viewing point: ' . h($edit['name']) : 'Add a viewing point' ?></h2>
<p class="hint">First-time spectators depend on this: give the parking place, how long the walk is, the roads to use, where the official area is, what is forbidden, and a photo of the place. Click the map to set the viewing point, or shift-click to set the parking.</p>
<div id="map"></div>
<form method="post" enctype="multipart/form-data"><?= $csrf ?><input type="hidden" name="do" value="spot_save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>"><div class="grid">
<label>Name<?= $f('name', $edit['name'] ?? '', 'required') ?></label>
<label>Stages seen <small>e.g. SS1, SS3</small><?= $f('stages', $edit['stages'] ?? '') ?></label>
<label>First car due <small>e.g. 09:30 / 13:10</small><?= $f('first_car', $edit['first_car'] ?? '') ?></label>
<label>Order<?= $f('sort_order', $edit['sort_order'] ?? '0', 'type="number"') ?></label>
<label>Latitude<?= $f('lat', $edit['lat'] ?? '', 'id="lat"') ?></label><label>Longitude<?= $f('lng', $edit['lng'] ?? '', 'id="lng"') ?></label>
<label>Parking latitude<?= $f('parking_lat', $edit['parking_lat'] ?? '', 'id="plat"') ?></label><label>Parking longitude<?= $f('parking_lng', $edit['parking_lng'] ?? '', 'id="plng"') ?></label>
<label class="w">Parking <small>where and how</small><?= $f('parking_note', $edit['parking_note'] ?? '') ?></label>
<label>Walk (minutes)<?= $f('walk_min', $edit['walk_min'] ?? '', 'type="number"') ?></label><label>Walk (metres)<?= $f('walk_m', $edit['walk_m'] ?? '', 'type="number"') ?></label>
<label class="w">What fans see here<textarea name="description"><?= h($edit['description'] ?? '') ?></textarea></label>
<label class="w">Access roads <small>which roads to take, and when they close</small><textarea name="access_roads"><?= h($edit['access_roads'] ?? '') ?></textarea></label>
<label class="w">Official viewing area<textarea name="official_area"><?= h($edit['official_area'] ?? '') ?></textarea></label>
<label class="w">Restricted areas <small>where fans must not stand</small><textarea name="restricted"><?= h($edit['restricted'] ?? '') ?></textarea></label>
<div class="w"><b>Facilities</b><div class="grid" style="margin-top:4px"><?php foreach (FH_FACILITIES as $k => $v): ?><label class="chk"><input type="checkbox" name="facilities[]" value="<?= $k ?>" <?= in_array($k, $fac, true) ? 'checked' : '' ?>><?= h($v) ?></label><?php endforeach; ?></div></div>
<label>Marshal / help contact<?= $f('contact_name', $edit['contact_name'] ?? '') ?></label><label>Phone<?= $f('contact_phone', $edit['contact_phone'] ?? '') ?></label>
<label>Photo of the place<input type="file" name="photo" accept="image/*"><?php if (!empty($edit['photo'])): ?><span class="hint"><a href="<?= h(fh_upload_url($edit['photo'])) ?>" target="_blank">current photo</a> <label class="chk"><input type="checkbox" name="photo_remove" value="1">remove</label></span><?php endif; ?></label>
<label class="chk"><input type="checkbox" name="active" value="1" <?= !$edit || $edit['active'] ? 'checked' : '' ?>>Show in the app</label>
<label class="chk"><input type="checkbox" name="notify" value="1">Alert fans about this change</label>
</div><p><button>Save</button> <?php if ($edit): ?><a href="?tab=guide&event=<?= $eid ?>">Cancel</a><?php endif; ?></p></form></div>
<div class="card"><h2>Viewing points</h2>
<form method="post" class="inline"><?= $csrf ?><input type="hidden" name="do" value="spot_import"><button class="sec">Copy the points from the spectator map (KML)</button></form>
<table style="margin-top:10px"><tr><th>#</th><th>Viewing point</th><th>Details</th><th></th></tr>
<?php foreach ($spots as $s): $miss = array_filter(['parking' => $s['parking_note'] === '' && $s['parking_lat'] === null, 'access roads' => $s['access_roads'] === '', 'official area' => $s['official_area'] === '', 'photo' => $s['photo'] === '']); ?>
<tr><td><?= (int)$s['sort_order'] ?></td><td><b><?= h($s['name']) ?></b> <?= $s['active'] ? '' : '<span class="tag">Hidden</span>' ?><br><span class="hint"><?= h($s['stages']) ?></span></td>
<td><?= $miss ? '<span class="tag amber">Missing: ' . h(implode(', ', array_keys($miss))) . '</span>' : '<span class="tag green">Complete</span>' ?></td>
<td><a href="?tab=guide&event=<?= $eid ?>&edit=<?= $s['id'] ?>">Edit</a> <?= $btn('spot_del', 'Delete', $s['id'], '', 'sec sm') ?></td></tr><?php endforeach; ?>
<?php if (!$spots): ?><tr><td colspan="4" class="hint">No viewing points yet.</td></tr><?php endif; ?></table></div>
<script src="fan_app/lib/leaflet/leaflet.js"></script>
<script>
(function(){var m=L.map('map');L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'© OpenStreetMap'}).addTo(m);
var pts=<?= json_encode(array_map(fn($s) => [(float)$s['lat'], (float)$s['lng'], $s['name']], array_filter($spots, fn($s) => $s['lat'] !== null))) ?>;
pts.forEach(function(p){L.marker([p[0],p[1]]).addTo(m).bindTooltip(p[2]);});
var la=document.getElementById('lat'),ln=document.getElementById('lng'),pa=document.getElementById('plat'),pn=document.getElementById('plng'),mk=null,pk=null;
function show(){if(la.value&&ln.value){mk&&m.removeLayer(mk);mk=L.circleMarker([+la.value,+ln.value],{radius:9,color:'#16A34A'}).addTo(m);}if(pa.value&&pn.value){pk&&m.removeLayer(pk);pk=L.circleMarker([+pa.value,+pn.value],{radius:9,color:'#2563EB'}).addTo(m).bindTooltip('P');}}
show();
if(la.value&&ln.value)m.setView([+la.value,+ln.value],15);else if(pts.length)m.fitBounds(pts.map(function(p){return [p[0],p[1]];}),{padding:[30,30]});else m.setView([0.35,32.6],9);
m.on('click',function(e){if(e.originalEvent.shiftKey){pa.value=e.latlng.lat.toFixed(6);pn.value=e.latlng.lng.toFixed(6);}else{la.value=e.latlng.lat.toFixed(6);ln.value=e.latlng.lng.toFixed(6);}show();});})();
</script>

<?php elseif ($tab === 'safety'):
    $q = $pdo->prepare("SELECT * FROM fan_app_safety WHERE event_id = ?"); $q->execute([$eid]); $s = $q->fetch() ?: null;
    $d = $s ? (json_decode((string)$s['data'], true) ?: []) : [];
?>
<div class="card"><h2>Safety and emergency information</h2><p class="hint">Shown in the app's Safety section. Stage closures are announcements: post them in Announcements with the type "Stage closure".</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="safety_save"><div class="grid">
<label class="w">Spectator safety instructions <small>one per line; empty = the standard text</small><textarea name="instructions" style="min-height:150px" placeholder="<?= h(fh_safety_default()) ?>"><?= h($s['instructions'] ?? '') ?></textarea></label>
<label>Event control (name)<?= $f('control_name', $d['control']['name'] ?? 'Rally Control') ?></label><label>Event control phone<?= $f('control_phone', $d['control']['phone'] ?? '') ?></label>
<label class="w">Emergency contacts <small>one per line: Role | Name | Phone</small><textarea name="emergency" placeholder="Police | Jinja Central | 0700 000000"><?= h(implode("\n", array_map(fn($x) => "{$x['role']} | {$x['name']} | {$x['phone']}", $d['emergency'] ?? []))) ?></textarea></label>
<label class="w">Medical assistance points <small>one per line: Name | latitude | longitude | phone | note</small><textarea name="medical" placeholder="Ambulance at SS1 start | 0.4512 | 33.1021 | 0700 000000 | Red Cross"><?= h(implode("\n", array_map(fn($x) => "{$x['name']} | {$x['lat']} | {$x['lng']} | {$x['phone']} | {$x['note']}", $d['medical'] ?? []))) ?></textarea></label>
</div><p><button>Save</button></p></form></div>

<?php elseif ($tab === 'splits'):
    $secs = $pdo->prepare("SELECT * FROM rally_sections WHERE event_id = ? ORDER BY day_number, sort_order, id"); $secs->execute([$eid]); $secs = $secs->fetchAll();
    $sid = (int)($_GET['sid'] ?? ($secs[0]['id'] ?? 0)); $sec = null; foreach ($secs as $s) if ((int)$s['id'] === $sid) $sec = $s;
    $lines = []; if ($sid) { $q = $pdo->prepare("SELECT * FROM fan_app_splits WHERE section_id = ? ORDER BY sort_order, id"); $q->execute([$sid]); $lines = $q->fetchAll(); }
    $route = [];
    if ($sec) { require_once __DIR__ . '/tracker_timing_lib.php'; foreach (['sl_', 'ff_'] as $p) if (isset($sec[$p . 'lat1']) && $sec[$p . 'lat1'] !== null) $route[] = [[(float)$sec[$p . 'lat1'], (float)$sec[$p . 'lng1']], [(float)$sec[$p . 'lat2'], (float)$sec[$p . 'lng2']]]; }
?>
<div class="card"><h2>Split points</h2><p class="hint">A split is a line across the road, one point at each edge. The app works out each car's split time from its GPS tracker: the moment it crosses the line, minus its official start. Draw the line where the road is straight and the GPS is clear.</p>
<form method="get"><input type="hidden" name="tab" value="splits"><input type="hidden" name="event" value="<?= $eid ?>"><label>Stage <select name="sid" onchange="this.form.submit()" style="width:auto"><?php foreach ($secs as $s): ?><option value="<?= $s['id'] ?>" <?= (int)$s['id'] === $sid ? 'selected' : '' ?>><?= h($s['section_code'] . ' ' . $s['section_name']) ?></option><?php endforeach; ?></select></label></form>
<div id="map"></div><p class="hint">Click once on one edge of the road and once on the other. Red lines are the start and finish lines; blue are splits.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="split_add"><input type="hidden" name="section_id" value="<?= $sid ?>"><input type="hidden" name="sid" value="<?= $sid ?>"><div class="grid">
<label>Name<?= $f('name', 'Split ' . (count($lines) + 1)) ?></label><label>Order<?= $f('sort_order', (string)(count($lines) + 1), 'type="number"') ?></label>
<label>Point 1<input name="lat1" id="a1" placeholder="lat" readonly><input name="lng1" id="a2" placeholder="lng" readonly></label>
<label>Point 2<input name="lat2" id="b1" placeholder="lat" readonly><input name="lng2" id="b2" placeholder="lng" readonly></label>
</div><p><button>Add split</button></p></form>
<table><tr><th>Split</th><th>Line</th><th></th></tr><?php foreach ($lines as $l): ?><tr><td><?= h($l['name']) ?></td><td class="hint"><?= round($l['lat1'], 5) ?>, <?= round($l['lng1'], 5) ?> → <?= round($l['lat2'], 5) ?>, <?= round($l['lng2'], 5) ?> (<?= round(rtl_dist_admin($l), 0) ?> m)</td><td><?= $btn('split_del', 'Delete', $l['id'], '<input type="hidden" name="sid" value="' . $sid . '">', 'sec sm') ?></td></tr><?php endforeach; ?>
<?php if (!$lines): ?><tr><td colspan="3" class="hint">No splits on this stage yet.</td></tr><?php endif; ?></table></div>
<script src="fan_app/lib/leaflet/leaflet.js"></script>
<script>
(function(){var m=L.map('map');L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:20,attribution:'© OpenStreetMap'}).addTo(m);
var b=[];<?= json_encode($route) ?>.forEach(function(l){L.polyline(l,{color:'#E10600',weight:5}).addTo(m);b=b.concat(l);});
<?= json_encode(array_map(fn($l) => [[(float)$l['lat1'], (float)$l['lng1']], [(float)$l['lat2'], (float)$l['lng2']], $l['name']], $lines)) ?>.forEach(function(l){L.polyline([l[0],l[1]],{color:'#2563EB',weight:5}).addTo(m).bindTooltip(l[2],{permanent:true});b=b.concat([l[0],l[1]]);});
if(b.length)m.fitBounds(b,{padding:[40,40],maxZoom:17});else m.setView([0.35,32.6],9);
var n=0,tmp=null,f=['a1','a2','b1','b2'].map(function(i){return document.getElementById(i);});
m.on('click',function(e){var i=n%2*2;f[i].value=e.latlng.lat.toFixed(6);f[i+1].value=e.latlng.lng.toFixed(6);n++;
 if(f[0].value&&f[2].value){tmp&&m.removeLayer(tmp);tmp=L.polyline([[+f[0].value,+f[1].value],[+f[2].value,+f[3].value]],{color:'#16A34A',weight:5,dashArray:'6'}).addTo(m);}});})();
</script>

<?php endif; ?>
<?php endif; /* event chosen */ ?>

<?php if ($tab === 'season'):
    $tables = $pdo->query("SELECT season, tbl, COUNT(*) n, MAX(updated_at) u FROM fan_app_standings GROUP BY season, tbl ORDER BY season DESC, tbl")->fetchAll();
    $winners = $pdo->query("SELECT * FROM fan_app_winners ORDER BY year DESC, id DESC")->fetchAll();
?>
<div class="card"><h2>Championship standings</h2><p class="hint">Paste each table from the official FMU standings. One row per line: <b>position, name, car, points, events</b> (commas or tabs, so you can copy from Excel). Saving a table replaces it. Name tables "Drivers", "Co-drivers", or after a class (e.g. "2WD", "Div 1"). Follow My Driver shows a crew's position from the Drivers table.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="standings_save"><div class="grid">
<label>Season<?= $f('season', date('Y'), 'type="number" required') ?></label><label>Table<?= $f('tbl', 'Drivers', 'list="tbls" required') ?></label>
<datalist id="tbls"><option value="Drivers"><option value="Co-drivers"><option value="Div 1"><option value="Div 2"><option value="2WD"><option value="Juniors"></datalist>
<label class="w">Rows<textarea name="rows" style="min-height:160px" placeholder="1, Driver Name, Subaru Impreza, 86, 4&#10;2, Other Driver, Mitsubishi Evo X, 74, 4"></textarea></label>
<label class="chk"><input type="checkbox" name="notify" value="1">Alert fans that the standings are updated</label></div><p><button>Save table</button></p></form>
<table style="margin-top:10px"><tr><th>Season</th><th>Table</th><th>Rows</th><th>Updated</th><th></th></tr>
<?php foreach ($tables as $t): ?><tr><td><?= (int)$t['season'] ?></td><td><?= h($t['tbl']) ?></td><td><?= (int)$t['n'] ?></td><td><?= h($t['u']) ?></td><td><?= $btn('standings_del', 'Delete', 0, '<input type="hidden" name="season" value="' . (int)$t['season'] . '"><input type="hidden" name="tbl" value="' . h($t['tbl']) . '">', 'sec sm') ?></td></tr><?php endforeach; ?>
<?php if (!$tables): ?><tr><td colspan="5" class="hint">No standings yet.</td></tr><?php endif; ?></table></div>
<div class="card"><h2>Previous rally winners</h2><p class="hint">One per line: <b>year, event, driver, co-driver, car</b>. Events run with Rally Hub also appear automatically in crew profiles.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="winners_save"><textarea name="rows" placeholder="2025, Pearl of Africa Rally, Driver Name, Co-driver Name, Subaru Impreza"></textarea><p><button>Add</button></p></form>
<table><tr><th>Year</th><th>Event</th><th>Winners</th><th></th></tr><?php foreach ($winners as $w): ?><tr><td><?= (int)$w['year'] ?></td><td><?= h($w['event_name']) ?></td><td><?= h($w['driver']) ?><?= $w['co_driver'] !== '' ? ' / ' . h($w['co_driver']) : '' ?> <span class="hint"><?= h($w['car']) ?></span></td><td><?= $btn('winner_del', 'Delete', $w['id'], '', 'sec sm') ?></td></tr><?php endforeach; ?></table></div>

<?php elseif ($tab === 'crews'):
    $crews = $pdo->query("SELECT * FROM fan_app_crews ORDER BY name")->fetchAll();
    $edit = null; if (isset($_GET['edit'])) foreach ($crews as $c) if ((int)$c['id'] === (int)$_GET['edit']) $edit = $c;
    $known = []; foreach (rh_entry_list($pdo) as $e) { if ($e['driver_name'] !== '') $known[] = $e['driver_name']; if ($e['co_driver'] !== '') $known[] = $e['co_driver']; }
?>
<div class="card"><h2><?= $edit ? 'Edit profile: ' . h($edit['name']) : 'Add a crew profile' ?></h2><p class="hint">Use the name exactly as on the entry list so the app joins the profile with the results. Events run with Rally Hub are counted automatically; the career numbers here are the crew's whole career.</p>
<form method="post" enctype="multipart/form-data"><?= $csrf ?><input type="hidden" name="do" value="crew_save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>"><div class="grid">
<label>Name<?= $f('name', $edit['name'] ?? '', 'required list="known"') ?></label><datalist id="known"><?php foreach (array_unique($known) as $k): ?><option value="<?= h($k) ?>"><?php endforeach; ?></datalist>
<label>Role<select name="role"><option value="driver">Driver</option><option value="co_driver" <?= ($edit['role'] ?? '') === 'co_driver' ? 'selected' : '' ?>>Co-driver</option></select></label>
<label>Nationality<?= $f('nat', $edit['nat'] ?? 'UGA') ?></label><label>Car<?= $f('car', $edit['car'] ?? '') ?></label><label>Team<?= $f('team', $edit['team'] ?? '') ?></label>
<label>Competing since<?= $f('since', $edit['since'] ?? '', 'type="number"') ?></label><label>Career starts<?= $f('starts', $edit['starts'] ?? '', 'type="number"') ?></label>
<label>Wins<?= $f('wins', $edit['wins'] ?? '', 'type="number"') ?></label><label>Podiums<?= $f('podiums', $edit['podiums'] ?? '', 'type="number"') ?></label><label>Titles<?= $f('titles', $edit['titles'] ?? '', 'type="number"') ?></label>
<label>Photo<input type="file" name="photo" accept="image/*"></label>
<label class="w">About<textarea name="bio"><?= h($edit['bio'] ?? '') ?></textarea></label></div><p><button>Save</button></p></form></div>
<div class="card"><h2>Profiles</h2><table><tr><th>Name</th><th>Car</th><th>Career</th><th></th></tr><?php foreach ($crews as $c): ?>
<tr><td><b><?= h($c['name']) ?></b> <span class="hint"><?= $c['role'] === 'co_driver' ? 'Co-driver' : 'Driver' ?></span></td><td><?= h($c['car']) ?></td><td class="hint"><?= (int)$c['starts'] ?> starts · <?= (int)$c['wins'] ?> wins · <?= (int)$c['titles'] ?> titles</td>
<td><a href="?tab=crews&event=<?= $eid ?>&edit=<?= $c['id'] ?>">Edit</a> <?= $btn('crew_del', 'Delete', $c['id'], '', 'sec sm') ?></td></tr><?php endforeach; ?></table></div>

<?php elseif ($tab === 'community' && $ev):
    $polls = fh_polls($pdo, $eid);
    $hidden = $pdo->prepare("SELECT id, question FROM fan_app_polls WHERE (event_id = ? OR event_id IS NULL) AND status = 'hidden' ORDER BY id DESC"); $hidden->execute([$eid]);
    $drivers = []; foreach (rh_entry_list($pdo) as $e) if ($e['driver_name'] !== '') $drivers[] = '#' . $e['car_number'] . ' ' . $e['driver_name'];
?>
<div class="card"><h2>New poll</h2><p class="hint">Fan members vote once per poll and can change their vote while it is open. "Favourite driver" fills in this event's entry list.</p>
<form method="post"><?= $csrf ?><input type="hidden" name="do" value="poll_add"><div class="grid">
<label>Type<select name="kind" id="pk"><?php foreach (FH_POLL_KINDS as $k => $v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
<label class="w">Question<?= $f('question', '', 'id="pq" required maxlength="200"') ?></label>
<label class="w">Options <small>one per line</small><textarea name="options" id="po" style="min-height:120px"></textarea></label>
<label class="chk"><input type="checkbox" name="show_results" value="1" checked>Show results while the poll is open</label>
<label class="chk"><input type="checkbox" name="notify" value="1">Alert fans</label>
<label class="chk"><input type="checkbox" name="all_events" value="1">Season poll (every event)</label></div><p><button>Open poll</button></p></form>
<script>document.getElementById('pk').onchange=function(){var d=<?= json_encode($drivers) ?>;if(this.value==='driver'){document.getElementById('pq').value='Who is your favourite driver?';document.getElementById('po').value=d.join('\n');}};</script></div>
<div class="card"><h2>Polls</h2><table><tr><th>Poll</th><th>Votes</th><th></th></tr>
<?php foreach ($polls as $p): $tot = array_sum($pdo->query("SELECT COUNT(*) FROM fan_app_votes WHERE poll_id = " . (int)$p['id'])->fetchAll(PDO::FETCH_COLUMN));
    $c = $pdo->query("SELECT opt, COUNT(*) n FROM fan_app_votes WHERE poll_id = " . (int)$p['id'] . " GROUP BY opt ORDER BY n DESC LIMIT 3")->fetchAll(); ?>
<tr><td><span class="tag"><?= h($p['kind_label']) ?></span> <?= $p['open'] ? '<span class="tag green">Open</span>' : '<span class="tag">Closed</span>' ?><br><b><?= h($p['question']) ?></b></td>
<td><?= $tot ?> votes<?php foreach ($c as $x): ?><br><span class="hint"><?= h($p['options'][(int)$x['opt']]['text'] ?? '?') ?>: <?= (int)$x['n'] ?></span><?php endforeach; ?></td>
<td><?= $btn('poll_status', $p['open'] ? 'Close' : 'Reopen', $p['id'], '<input type="hidden" name="status" value="' . ($p['open'] ? 'closed' : 'open') . '">', 'sec sm') ?> <?= $btn('poll_results', 'Results shown: ' . ($p['votes'] !== null || !$p['open'] ? 'yes' : 'no'), $p['id'], '', 'sec sm') ?> <?= $btn('poll_status', 'Hide', $p['id'], '<input type="hidden" name="status" value="hidden">', 'sec sm') ?> <?= $btn('poll_del', 'Delete', $p['id'], '', 'sm') ?></td></tr><?php endforeach; ?>
<?php foreach ($hidden->fetchAll() as $p): ?><tr><td><span class="tag">Hidden</span> <?= h($p['question']) ?></td><td></td><td><?= $btn('poll_status', 'Show', $p['id'], '<input type="hidden" name="status" value="closed">', 'sec sm') ?></td></tr><?php endforeach; ?></table></div>

<?php elseif ($tab === 'moderate' && $ev):
    $q = $pdo->prepare("SELECT * FROM fan_app_photos WHERE event_id = ? ORDER BY status = 'pending' DESC, id DESC LIMIT 120"); $q->execute([$eid]); $photos = $q->fetchAll();
    $cm = $pdo->query("SELECT c.*, p.title FROM fan_app_comments c JOIN fan_app_posts p ON p.id = c.post_id ORDER BY c.status = 'pending' DESC, c.id DESC LIMIT 150")->fetchAll();
?>
<div class="card"><h2>Fans' photos</h2><p class="hint">Nothing shows in the app until you approve it. Choose one "Photo of the event" and one "Fan of the rally"; they are shown first.</p>
<div class="photos"><?php foreach ($photos as $p): ?><div class="p"><a href="<?= h(fh_upload_url($p['file'])) ?>" target="_blank"><img src="<?= h(fh_upload_url($p['file'])) ?>" alt=""></a><div>
<span class="tag <?= ['approved' => 'green', 'rejected' => 'red', 'pending' => 'amber'][$p['status']] ?>"><?= h(ucfirst($p['status'])) ?></span> <?= $p['award'] ? '<span class="tag amber">' . ($p['award'] === 'photo' ? 'Photo of the event' : 'Fan of the rally') . '</span>' : '' ?>
<br><b><?= h($p['name'] ?: 'Fan') ?></b> <span class="hint"><?= h($p['caption']) ?></span><br>
<?= $btn('photo_set', 'Approve', $p['id'], '<input type="hidden" name="status" value="approved">', 'ok sm') ?> <?= $btn('photo_set', 'Reject', $p['id'], '<input type="hidden" name="status" value="rejected">', 'sec sm') ?><br>
<?= $btn('photo_set', '★ Photo of event', $p['id'], '<input type="hidden" name="status" value="approved"><input type="hidden" name="award" value="photo">', 'sec sm') ?> <?= $btn('photo_set', '★ Fan of rally', $p['id'], '<input type="hidden" name="status" value="approved"><input type="hidden" name="award" value="fan">', 'sec sm') ?> <?= $btn('photo_del', 'Delete', $p['id'], '', 'sm') ?>
</div></div><?php endforeach; ?><?php if (!$photos): ?><p class="hint">No photos yet.</p><?php endif; ?></div></div>
<div class="card"><h2>Comments on announcements</h2><table><tr><th>Comment</th><th>On</th><th></th></tr>
<?php foreach ($cm as $c): ?><tr><td><span class="tag <?= ['approved' => 'green', 'rejected' => 'red', 'pending' => 'amber'][$c['status']] ?>"><?= h(ucfirst($c['status'])) ?></span> <b><?= h($c['name'] ?: 'Fan') ?></b><br><?= nl2br(h($c['body'])) ?></td><td class="hint"><?= h($c['title']) ?></td>
<td><?= $btn('comment_set', 'Approve', $c['id'], '<input type="hidden" name="status" value="approved">', 'ok sm') ?> <?= $btn('comment_set', 'Reject', $c['id'], '<input type="hidden" name="status" value="rejected">', 'sec sm') ?></td></tr><?php endforeach; ?>
<?php if (!$cm): ?><tr><td colspan="3" class="hint">No comments yet.</td></tr><?php endif; ?></table></div>
<?php endif; ?>
</main></body></html>
<?php
function rtl_dist_admin(array $l): float { return rtl_dist((float)$l['lat1'], (float)$l['lng1'], (float)$l['lat2'], (float)$l['lng2']); }
