<?php
/**
 * Waits for Meta to approve one of the stage-time WhatsApp templates, then switches the
 * server to it (wa_template / wa_template_lang in config/secrets.php) and sends a test.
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
        foreach ($mine as $x) if ($x['status'] === 'APPROVED') {
            $f = 'config/secrets.php'; $s = require $f; if (!is_array($s)) $s = [];
            copy($f, $f . '.bak.' . date('YmdHis'));
            $s['wa_template'] = $x['name']; $s['wa_template_lang'] = $x['language'];
            file_put_contents($f, "<?php\nreturn " . var_export($s, true) . ";\n");
            echo "=> USING {$x['name']} ({$x['language']}). Stage times will now go out on WhatsApp.\n";
            if ($to !== '') { echo "Test to +$to: "; print_r(rh_wa_send_template($to, ['Test Driver', 'SS1 Lane A', 'BOXING DAY CHAMPIONS SPRINT 2026', '2:43.070'])); }
            exit(0);
        }
        if ($mine && !array_filter($mine, fn($x) => $x['status'] !== 'REJECTED')) { echo "=> Both templates were rejected. See the reasons above.\n"; exit(1); }
    }
    if (isset($opt['once'])) exit(1);
    sleep(300);
} while (time() < $deadline);
echo "Stopped after 3 days without an approval.\n";
