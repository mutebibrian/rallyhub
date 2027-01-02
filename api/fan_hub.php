<?php
/**
 * Rally Hub fan app: live feed, Follow My Driver, spectator guide, itinerary, safety, splits,
 * championship and community. Organisers manage the content in fan_app_admin.php.
 *
 *   GET  ?a=hub&id=15                  posts, itinerary, spectator guide, safety, photos, stages with splits
 *   GET  ?a=feed&id=15                 live timeline (starts, finishes, penalties, retirements, leaders, official posts)
 *   GET  ?a=crews&id=15                every crew's situation now (Follow My Driver)
 *   GET  ?a=splits&id=15&sid=120       split times on one stage
 *   GET  ?a=season                     championship standings, previous winners, crew list
 *   GET  ?a=crew&name=...              one crew member's profile and event history
 *   GET  ?a=comments&post=7            approved fan comments on an official post
 *   GET  ?a=polls&id=15&token=...      polls, with this fan's vote
 *   POST ?a=vote      {token, poll, opt}                 fan members (trial included)
 *   POST ?a=comment   {token, post, name, body}          checked by the organisers before it shows
 *   POST ?a=photo     form: token, event, name, caption, photo (file)   checked before it shows
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-cache');

$a = (string)($_GET['a'] ?? '');
$id = (int)($_GET['id'] ?? 0);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$ttl = ['hub' => 15, 'feed' => 5, 'crews' => 5, 'splits' => 15, 'season' => 120, 'crew' => 300, 'comments' => 10, 'h2h' => 300];
if (!$post && !isset($ttl[$a]) && $a !== 'polls') { http_response_code(400); echo '{"error":"unknown request"}'; exit; }

require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_fan_hub_lib.php';

function fh_out(array $o): string { return json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION); }
function fh_fail(int $code, string $msg): void { http_response_code($code); echo fh_out(['error' => $msg]); exit; }

try {
    $pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    fh_schema($pdo);

    // ── Fans posting: votes, comments, photos (members only) ──
    if ($post) {
        require_once __DIR__ . '/../rh_fan_pay.php';
        $in = $a === 'photo' ? $_POST : (json_decode((string)file_get_contents('php://input'), true) ?: []);
        $token = (string)($in['token'] ?? '');
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) fh_fail(400, 'bad request');
        fp_schema($pdo);
        if (!fp_active($pdo, $token)) fh_fail(402, 'Fan members only. Start your free trial in the app.');
        $voter = fh_voter($token);
        $name = mb_substr(trim(strip_tags((string)($in['name'] ?? ''))), 0, 40);

        if ($a === 'vote') {
            $q = $pdo->prepare("SELECT options, status FROM fan_app_polls WHERE id = ?"); $q->execute([(int)($in['poll'] ?? 0)]);
            $p = $q->fetch(); $opt = (int)($in['opt'] ?? -1);
            if (!$p || $p['status'] !== 'open') fh_fail(409, 'This poll is closed.');
            if ($opt < 0 || $opt >= count(json_decode((string)$p['options'], true) ?: [])) fh_fail(400, 'bad option');
            $pdo->prepare("INSERT INTO fan_app_votes (poll_id, voter, opt) VALUES (?,?,?) ON DUPLICATE KEY UPDATE opt = VALUES(opt), created_at = NOW()")
                ->execute([(int)$in['poll'], $voter, $opt]);
            fh_cache_clear();
            echo fh_out(['ok' => true]); exit;
        }
        if ($a === 'comment') {
            $body = trim(strip_tags((string)($in['body'] ?? '')));
            if (mb_strlen($body) < 2) fh_fail(400, 'Write a comment first.');
            $q = $pdo->prepare("SELECT comments FROM fan_app_posts WHERE id = ?"); $q->execute([(int)($in['post'] ?? 0)]);
            $c = $q->fetchColumn();
            if ($c === false || !(int)$c) fh_fail(409, 'Comments are closed on this post.');
            $q = $pdo->prepare("SELECT COUNT(*) FROM fan_app_comments WHERE voter = ? AND created_at > NOW() - INTERVAL 10 MINUTE"); $q->execute([$voter]);
            if ((int)$q->fetchColumn() >= 5) fh_fail(429, 'Please wait a few minutes before commenting again.');
            $pdo->prepare("INSERT INTO fan_app_comments (post_id, voter, name, body) VALUES (?,?,?,?)")->execute([(int)$in['post'], $voter, $name, mb_substr($body, 0, 600)]);
            echo fh_out(['ok' => true, 'pending' => true, 'message' => 'Thanks! Your comment shows once the organisers have checked it.']); exit;
        }
        if ($a === 'photo') {
            $ev = (int)($in['event'] ?? 0);
            $q = $pdo->prepare("SELECT 1 FROM rally_events WHERE id = ?"); $q->execute([$ev]);
            if (!$q->fetch()) fh_fail(404, 'event not found');
            $q = $pdo->prepare("SELECT COUNT(*) FROM fan_app_photos WHERE voter = ? AND created_at > NOW() - INTERVAL 1 DAY"); $q->execute([$voter]);
            if ((int)$q->fetchColumn() >= 10) fh_fail(429, 'You can send up to 10 photos a day.');
            try { $file = fh_save_image($_FILES['photo'] ?? [], 'fan' . $ev); } catch (RuntimeException $e) { fh_fail(400, $e->getMessage()); }
            $pdo->prepare("INSERT INTO fan_app_photos (event_id, voter, name, caption, file) VALUES (?,?,?,?,?)")
                ->execute([$ev, $voter, $name, mb_substr(trim(strip_tags((string)($in['caption'] ?? ''))), 0, 200), $file]);
            echo fh_out(['ok' => true, 'pending' => true, 'message' => 'Thanks! Your photo shows once the organisers have checked it.']); exit;
        }
        fh_fail(400, 'unknown request');
    }

    if ($a === 'polls') {
        $token = (string)($_GET['token'] ?? '');
        echo fh_out(['polls' => fh_polls($pdo, $id, preg_match('/^[a-f0-9]{40}$/', $token) ? fh_voter($token) : null)]); exit;
    }

    // ── Public, shared for a few seconds ──
    $sid = (int)($_GET['sid'] ?? 0); $nm = trim((string)($_GET['name'] ?? '')); $nm2 = mb_substr(trim((string)($_GET['vs'] ?? '')), 0, 120); $pid = (int)($_GET['post'] ?? 0);
    $key = "$a|$id|$sid|" . strtolower($nm) . "|" . strtolower($nm2) . "|$pid";
    if (($c = fh_cache_get($key, $ttl[$a])) !== null) { header('X-RH-Cache: HIT'); echo $c; exit; }
    $server = fh_now()->format('c');
    if (in_array($a, ['hub', 'feed', 'crews', 'splits'], true) && $id <= 0) fh_fail(400, 'event id missing');

    switch ($a) {
        case 'hub':
            $splitStages = [];
            $q = $pdo->prepare("SELECT rs.id, rs.section_code, rs.section_name, COUNT(f.id) AS n FROM rally_sections rs JOIN fan_app_splits f ON f.section_id = rs.id
                WHERE rs.event_id = ? GROUP BY rs.id, rs.section_code, rs.section_name ORDER BY rs.day_number, rs.sort_order, rs.id"); $q->execute([$id]);
            foreach ($q->fetchAll() as $r) $splitStages[] = ['id' => (int)$r['id'], 'code' => (string)$r['section_code'], 'name' => (string)$r['section_name'], 'splits' => (int)$r['n']];
            $o = ['server' => $server, 'event_id' => $id, 'posts' => fh_posts($pdo, $id), 'itinerary' => fh_itinerary($pdo, $id), 'spots' => fh_spots($pdo, $id),
                'safety' => fh_safety($pdo, $id), 'photos' => fh_photos($pdo, $id), 'split_stages' => $splitStages];
            break;
        case 'feed':
            fh_reminders($pdo, $id);
            $o = ['server' => $server, 'event_id' => $id, 'items' => fh_feed($pdo, $id)];
            break;
        case 'crews':
            $o = ['server' => $server, 'event_id' => $id, 'crews' => (object)fh_crews_live($pdo, $id)];
            break;
        case 'splits':
            $q = $pdo->prepare("SELECT id, event_date, status FROM rally_events WHERE id = ?"); $q->execute([$id]);
            $o = ['server' => $server, 'event_id' => $id] + fh_splits($pdo, $id, $sid);
            $o['provisional'] = fa_event_state($q->fetch() ?: []) !== 'finished';   // official once the event is finished
            break;
        case 'season':
            $o = ['server' => $server] + fh_season($pdo);
            break;
        case 'crew':
            if ($nm === '') fh_fail(400, 'name missing');
            $o = ['server' => $server] + fh_crew_profile($pdo, $nm);
            break;
        case 'h2h':
            if ($nm === '' || $nm2 === '') fh_fail(400, 'two names needed');
            $o = ['server' => $server] + fh_head_to_head($pdo, $nm, $nm2);
            break;
        case 'comments':
            $o = ['server' => $server, 'post' => $pid, 'comments' => fh_comments($pdo, $pid)];
            break;
    }
    $json = fh_out($o);
    fh_cache_put($key, $json);
    echo $json;
} catch (Throwable $e) {
    error_log('[fan_hub] ' . $a . ': ' . $e->getMessage() . ' @' . $e->getLine());
    fh_fail(500, 'temporarily unavailable');
}
