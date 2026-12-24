<?php
/**
 * Push notifications to the Rally Hub fan app (iPhone and Android), through Expo's push service.
 * The app sends its Expo push token when the fan turns on alerts (results_push.php?api=app_sub).
 * Optional: 'expo_access_token' in config/secrets.php if "enhanced push security" is on in Expo.
 */
require_once __DIR__ . '/rh_secrets.php';

function rh_expo_token_ok(string $t): bool { return (bool)preg_match('/^(ExponentPushToken|ExpoPushToken)\[[A-Za-z0-9_\-]{10,80}\]$/', $t); }

/**
 * Sends one message to many tokens. Returns [sent count, tokens the phone no longer accepts].
 * $msg: title, body, url (opened when tapped), tag.
 */
function rh_expo_send(array $tokens, array $msg): array {
    $tokens = array_values(array_unique(array_filter($tokens, 'rh_expo_token_ok')));
    if (!$tokens) return [0, []];
    if (defined('RH_PUSH_DRY_RUN')) { echo "[push] {$msg['title']} | {$msg['body']}\n"; return [count($tokens), []]; }   // tests: print, don't send
    $sent = 0; $gone = [];
    foreach (array_chunk($tokens, 100) as $chunk) {
        $body = array_map(fn($t) => [
            'to' => $t, 'title' => $msg['title'] ?? 'Rally Hub', 'body' => $msg['body'] ?? '',
            'sound' => 'default', 'priority' => 'high', 'channelId' => 'results',
            'data' => ['url' => $msg['url'] ?? '', 'tag' => $msg['tag'] ?? ''],
        ], $chunk);
        $h = ['Content-Type: application/json', 'Accept: application/json'];
        if ($k = rh_secret('expo_access_token')) $h[] = 'Authorization: Bearer ' . $k;
        $c = curl_init('https://exp.host/--/api/v2/push/send');
        curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_HTTPHEADER => $h,
            CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8]);
        $res = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
        if ($code !== 200) { error_log("[expo push] HTTP $code " . substr((string)$res, 0, 200)); continue; }
        $data = json_decode((string)$res, true)['data'] ?? [];
        foreach ($data as $i => $r) {
            if (($r['status'] ?? '') === 'ok') $sent++;
            elseif (($r['details']['error'] ?? '') === 'DeviceNotRegistered') $gone[] = $chunk[$i];
        }
    }
    return [$sent, $gone];
}
