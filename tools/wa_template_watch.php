<?php
/**
 * Waits for Meta to approve the stage-time WhatsApp templates and switches the server to the
 * approved one (rally_stage_result preferred; stage_time meanwhile if it is approved first),
 * by setting wa_template / wa_template_lang in config/secrets.php, and sends a test.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/wa_template_watch.php --to=07XXXXXXXX --once        # check now, one time
 *   nohup php tools/wa_template_watch.php --to=07XXXXXXXX > /root/wa_template_watch.log 2>&1 &
 *        # keeps checking every 5 minutes (for up to 3 days) in the background
 *   tail -3 /root/wa_template_watch.log
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(__DIR__ . '/..');
require_once 'rh_whatsapp.php';

$opt  = getopt('', ['to:', 'once', 'waba:']);
$WABA = (string)($opt['waba'] ?? '1883509549509799');
$NAMES = ['stage_time', 'rally_stage_result'];
$to = isset($opt['to']) ? rh_wa_normalize((string)$opt['to']) : '';
$deadline = time() + 3 * 86400;
$current = (string)rh_secret('wa_template');   // template the server uses now (kept here: rh_secret() caches)

/** Sends with a named template (rh_secret() may still hold the old name in this long-running process). */
function rh_wa_send_template_as(string $name, string $lang, string $to, array $params): array {
    $ver = (string)(rh_secret('wa_api_version') ?: 'v21.0');
    $c = curl_init("https://graph.facebook.com/$ver/" . rawurlencode((string)rh_secret('wa_phone_number_id')) . '/messages');
    curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . rh_secret('wa_token'), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => ['name' => $name, 'language' => ['code' => $lang],
            'components' => [['type' => 'body', 'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => (string)$v], $params)]]]])]);
    $out = json_decode((string)curl_exec($c), true); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    return $code === 200 && !empty($out['messages'][0]['id']) ? ['ok' => true, 'id' => $out['messages'][0]['id']] : ['ok' => false, 'error' => "HTTP $code: " . ($out['error']['message'] ?? 'no reply')];
}

function wa_templates(string $waba): ?array {
    $c = curl_init("https://graph.facebook.com/v21.0/$waba/message_templates?fields=name,language,status,rejected_reason&limit=100&access_token=" . urlencode((string)rh_secret('wa_token')));
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 30]);
    $r = json_decode((string)curl_exec($c), true);
    return isset($r['data']) ? $r['data'] : null;
}

do {
    $list = wa_templates($WABA);
    $line = date('Y-m-d H:i:s') . ' ';
    if ($list === null) { echo $line, "could not reach Meta (will try again)\n"; }
    else {
        $mine = array_values(array_filter($list, fn($x) => in_array($x['name'], $NAMES, true)));
        echo $line, implode('  ', array_map(fn($x) => $x['name'] . ':' . $x['status'] . (!empty($x['rejected_reason']) && $x['rejected_reason'] !== 'NONE' ? ' (' . $x['rejected_reason'] . ')' : ''), $mine)), "\n";
        // rally_stage_result has the better wording: use it as soon as it is approved. If stage_time is approved
        // first, use that meanwhile and keep watching for rally_stage_result.
        $ok = []; foreach ($mine as $x) if ($x['status'] === 'APPROVED') $ok[$x['name']] = $x;
        $pick = $ok['rally_stage_result'] ?? $ok['stage_time'] ?? null;
        if ($pick && $current !== $pick['name']) {
            $current = $pick['name'];
            $f = 'config/secrets.php'; $s = require $f; if (!is_array($s)) $s = [];
            copy($f, $f . '.bak.' . date('YmdHis'));
            $s['wa_template'] = $pick['name']; $s['wa_template_lang'] = $pick['language'];
            file_put_contents($f, "<?php\nreturn " . var_export($s, true) . ";\n");
            if (function_exists('opcache_reset')) @opcache_reset();
            echo "=> USING {$pick['name']} ({$pick['language']}). Stage times will now go out on WhatsApp.\n";
            if ($to !== '') { echo "Test to +$to: "; print_r(rh_wa_send_template_as($pick['name'], $pick['language'], $to, ['Test Driver', 'SS1 Lane A', 'Boxing Day Champions Sprint 2026', '2:43.070'])); }
        }
        if (isset($ok['rally_stage_result'])) exit(0);
        if ($pick && (isset($opt['once']))) exit(0);
        if (!$pick && $mine && !array_filter($mine, fn($x) => $x['status'] !== 'REJECTED')) { echo "=> Both templates were rejected. See the reasons above.\n"; exit(1); }
    }
    if (isset($opt['once'])) exit(1);
    sleep(300);
} while (time() < $deadline);
echo "Stopped after 3 days without an approval.\n";
