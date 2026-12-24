<?php
/**
 * Stage times to the crews' WhatsApp (Meta WhatsApp Cloud API).
 *
 * Set up once, in config/secrets.php (git-ignored):
 *   'wa_token'           => permanent access token (System User token) from Meta Business
 *   'wa_phone_number_id' => the "Phone number ID" of the WhatsApp business number
 *   'wa_template'        => name of the approved message template (default: stage_time)
 *   'wa_template_lang'   => its language code (default: en)
 *
 * The template must have 4 body variables, in this order:
 *   {{1}} driver name, {{2}} stage, {{3}} event, {{4}} stage time
 * e.g. "Hello {{1}}, your time on {{2}} at {{3}} is {{4}}. Provisional — subject to penalties and the official results."
 *
 * Every send (or failure) is logged in rhl_wa_log; the same time for the same car and stage is sent once.
 */
require_once __DIR__ . '/rh_secrets.php';
require_once __DIR__ . '/rh_sms.php';

function rh_wa_schema(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM cars")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('whatsapp', $cols, true)) $pdo->exec("ALTER TABLE cars ADD COLUMN whatsapp VARCHAR(20) NULL");
        // the crew replied STOP: no more stage-time messages (WhatsApp or SMS) until they reply START
        if (!in_array('wa_optout', $cols, true)) $pdo->exec("ALTER TABLE cars ADD COLUMN wa_optout TINYINT(1) NOT NULL DEFAULT 0");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS rhl_wa_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            car_number VARCHAR(10) NOT NULL,
            section_id INT NULL,
            phone VARCHAR(20) NOT NULL,
            message TEXT NULL,
            elapsed_seconds DECIMAL(10,3) NULL,
            status VARCHAR(20) NOT NULL,
            wa_message_id VARCHAR(100) NULL,
            error TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY k_car_sec (car_number, section_id)
        )");
    } catch (Throwable $e) {}
    // When each step happened, to see any delay: time captured -> sent to WhatsApp -> on the phone -> read
    try {
        $lc = $pdo->query("SHOW COLUMNS FROM rhl_wa_log")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('captured_at', $lc, true))  $pdo->exec("ALTER TABLE rhl_wa_log ADD COLUMN captured_at DATETIME(3) NULL");
        if (!in_array('sent_at', $lc, true))      $pdo->exec("ALTER TABLE rhl_wa_log ADD COLUMN sent_at DATETIME(3) NULL");
        if (!in_array('delivered_at', $lc, true)) $pdo->exec("ALTER TABLE rhl_wa_log ADD COLUMN delivered_at DATETIME NULL");
        if (!in_array('read_at', $lc, true))      $pdo->exec("ALTER TABLE rhl_wa_log ADD COLUMN read_at DATETIME NULL");
    } catch (Throwable $e) {}
}

function rh_wa_configured(): bool {
    return (string)rh_secret('wa_token') !== '' && (string)rh_secret('wa_phone_number_id') !== '';
}

/** Phone number as WhatsApp wants it: digits with the country code, no "+". Uganda by default (07XX… → 2567XX…). */
function rh_wa_normalize(string $p): string {
    $d = preg_replace('/\D+/', '', $p);
    if ($d === '') return '';
    if (strpos($p, '+') === false && strlen($d) === 10 && $d[0] === '0') $d = '256' . substr($d, 1);   // 0772 123456
    elseif (strlen($d) === 9 && $d[0] === '7') $d = '256' . $d;                                           // 772 123456
    if (strpos($d, '00') === 0) $d = substr($d, 2);                                                      // 00256…
    return (strlen($d) >= 10 && strlen($d) <= 15) ? $d : '';
}

/** Stage time as on the sprint results sheet: 2:43.070 (or 1:02:43.070). */
function rh_wa_fmt(float $sec): string {
    $ms = (int)round($sec * 1000); $h = intdiv($ms, 3600000); $m = intdiv($ms % 3600000, 60000); $s = ($ms % 60000) / 1000;
    return $h ? sprintf('%d:%02d:%06.3f', $h, $m, $s) : sprintf('%d:%06.3f', $m, $s);
}

/** Names and titles typed in capitals read better in a message: "Duncan MUBIRU" -> "Duncan Mubiru",
 *  "BOXING DAY CHAMPIONS SPRINT 2026" -> "Boxing Day Champions Sprint 2026". Short codes (SS1, NRC, 4WD) stay. */
function rh_wa_nice(string $s): string {
    $s = trim(preg_replace('/\s+/', ' ', $s));
    $keep = ['TBA', 'NRC', 'CRC', 'FMU', 'FIA', 'WRC', 'ARC', 'UGA', 'KEN', 'TZA', 'RWA'];
    return preg_replace_callback('/\b[A-Z][A-Z\'-]{2,}\b/u', fn($m) => in_array($m[0], $keep, true) ? $m[0] : mb_convert_case(mb_strtolower($m[0]), MB_CASE_TITLE), $s);
}

/** Plain text reply (only allowed within 24 hours of the person's last message to us). */
function rh_wa_send_text(string $to, string $text): array {
    if (!rh_wa_configured()) return ['ok' => false, 'error' => 'WhatsApp is not set up'];
    $ver = (string)(rh_secret('wa_api_version') ?: 'v21.0');
    $c = curl_init("https://graph.facebook.com/$ver/" . rawurlencode((string)rh_secret('wa_phone_number_id')) . '/messages');
    curl_setopt_array($c, [CURLOPT_POST => 1, CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . rh_secret('wa_token'), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => $text]])]);
    $out = json_decode((string)curl_exec($c), true); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    return $code === 200 && !empty($out['messages'][0]['id']) ? ['ok' => true, 'id' => $out['messages'][0]['id']] : ['ok' => false, 'error' => "HTTP $code: " . ($out['error']['message'] ?? 'no reply')];
}

function rh_wa_send_template(string $to, array $params, ?string $template = null): array {
    if (!rh_wa_configured()) return ['ok' => false, 'error' => 'WhatsApp is not set up (wa_token / wa_phone_number_id in config/secrets.php)'];
    if (!preg_match('/^\d{10,15}$/', $to)) return ['ok' => false, 'error' => 'Not a valid phone number: "' . $to . '"'];
    $ver = (string)(rh_secret('wa_api_version') ?: 'v21.0');
    $url = rtrim((string)(rh_secret('wa_api_base') ?: 'https://graph.facebook.com'), '/') . '/' . rawurlencode($ver) . '/' . rawurlencode((string)rh_secret('wa_phone_number_id')) . '/messages';
    $payload = [
        'messaging_product' => 'whatsapp',
        'to'       => $to,
        'type'     => 'template',
        'template' => [
            'name'       => $template ?: (string)(rh_secret('wa_template') ?: 'stage_time'),
            'language'   => ['code' => (string)(rh_secret('wa_template_lang') ?: 'en')],
            'components' => [['type' => 'body', 'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => (string)$v], array_values($params))]],
        ],
    ];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . rh_secret('wa_token'), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,   // no wait on a broken IPv6 route
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    if ($body === false) return ['ok' => false, 'error' => 'Network: ' . $cerr];
    $j = json_decode((string)$body, true);
    if ($code >= 200 && $code < 300 && !empty($j['messages'][0]['id'])) return ['ok' => true, 'id' => $j['messages'][0]['id']];
    return ['ok' => false, 'error' => 'HTTP ' . $code . ': ' . ($j['error']['message'] ?? substr((string)$body, 0, 300))];
}

/**
 * Sends a car's stage time to its crew's WhatsApp, once per car/stage/time.
 * $rhlSectionId: id in rhl_sections (the marshal app's section). Returns a short status text.
 */
function rh_wa_notify_stage_time(PDO $pdo, int $rhlSectionId, string $car, float $elapsed): string {
    $capturedAt = (new DateTime())->format('Y-m-d H:i:s.v');
    rh_wa_schema($pdo);
    $c = $pdo->prepare("SELECT driver_name, whatsapp, wa_optout FROM cars WHERE car_number = ? AND status = 'active' ORDER BY id LIMIT 1");
    $c->execute([$car]);
    $cr = $c->fetch(PDO::FETCH_ASSOC);
    $phone = rh_wa_normalize((string)($cr['whatsapp'] ?? ''));
    if ($phone === '') return 'no phone number';
    if (!empty($cr['wa_optout'])) return 'crew replied STOP';
    // Same time already sent for this car and stage: do not send again (a corrected time is sent)
    $d = $pdo->prepare("SELECT 1 FROM rhl_wa_log WHERE car_number = ? AND section_id = ? AND status IN ('sent','delivered','read','sms sent','sms delivered') AND ABS(elapsed_seconds - ?) < 0.005 LIMIT 1");
    $d->execute([$car, $rhlSectionId, $elapsed]);
    if ($d->fetch()) return 'already sent';
    $s = $pdo->prepare("SELECT s.section_code, s.section_name, COALESCE(e.event_name, s.event_name) AS event_name
                        FROM rhl_sections s LEFT JOIN rally_sections rs ON rs.id = s.rally_section_id LEFT JOIN rally_events e ON e.id = rs.event_id WHERE s.id = ?");
    $s->execute([$rhlSectionId]);
    $sr = $s->fetch(PDO::FETCH_ASSOC) ?: [];
    $stage = trim(($sr['section_code'] ?? '') . ' ' . ($sr['section_name'] ?? '')) ?: 'the stage';
    $stage = preg_replace('/^(\S+)\s+\1\b\s*/i', '$1 ', $stage);   // "SS1 SS1 Name" -> "SS1 Name"
    $params = [rh_wa_nice((string)($cr['driver_name'] ?? '')) ?: 'Car ' . $car, $stage, rh_wa_nice((string)($sr['event_name'] ?? '')) ?: 'the rally', rh_wa_fmt($elapsed)];
    // 'sms_mode' => 'always' in config/secrets.php: every stage time also goes by SMS (reaches phones without data / WhatsApp)
    $smsAlways = rh_sms_configured() && (string)rh_secret('sms_mode') === 'always';
    if (rh_wa_configured()) {
        $r = rh_wa_send_template($phone, $params);
        $pdo->prepare("INSERT INTO rhl_wa_log (car_number, section_id, phone, message, elapsed_seconds, status, wa_message_id, error, captured_at, sent_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$car, $rhlSectionId, $phone, implode(' | ', $params), $elapsed, $r['ok'] ? 'sent' : 'failed', $r['id'] ?? null, $r['error'] ?? null, $capturedAt, (new DateTime())->format('Y-m-d H:i:s.v')]);
        if ($r['ok'] && !$smsAlways) return 'sent';
    }
    // WhatsApp not set up or refused it: SMS backup (Africa's Talking)
    if (rh_sms_configured()) { $s = rh_sms_stage_time($pdo, $car, $rhlSectionId, $phone, $params, $elapsed); return (!empty($r['ok']) ? 'sent + ' : '') . ($s['ok'] ? 'sms sent' : 'sms failed: ' . $s['error']); }
    return isset($r) ? 'failed: ' . $r['error'] : 'nothing set up';
}

/** Sends the JSON reply to the marshal now, then runs $after (so a slow WhatsApp call never holds up the marshal). */
function rh_reply_then(array $resp, callable $after): never {
    ignore_user_abort(true);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // the marshal's next tap must not wait for this one
    $json = json_encode($resp);
    http_response_code(200);
    header('Content-Type: application/json');
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    else { while (ob_get_level() > 0) ob_end_flush(); flush(); }
    try { $after(); } catch (Throwable $e) { error_log('WhatsApp send: ' . $e->getMessage()); }
    exit;
}
