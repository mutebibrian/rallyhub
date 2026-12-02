<?php
/**
 * RallyHub mailer — sends email through Mandrill (Mailchimp Transactional).
 *
 * Usage:
 *   require_once __DIR__ . '/mailer.php';
 *   $r = rallyhub_send_mail('someone@example.com', 'Subject', '<p>Hello</p>');
 *   if (!$r['ok']) error_log($r['error']);
 */

function rallyhub_mail_config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;

    $cfg = [
        'mandrill_api_key' => '',
        'from_email'       => 'info@waltsrally.team',
        'from_name'        => 'Droidcon Uganda',
    ];
    $file = __DIR__ . '/config/mail.php';
    if (is_readable($file)) {
        $loaded = require $file;
        if (is_array($loaded)) $cfg = array_merge($cfg, $loaded);
    }
    $env = getenv('MANDRILL_API_KEY');
    if ($env !== false && $env !== '') $cfg['mandrill_api_key'] = $env;
    return $cfg;
}

/**
 * @param string|array $to  One address, or a list of addresses / ['email'=>..,'name'=>..] arrays
 * @param array $opts       Optional: text, from_email, from_name, reply_to, tags (array)
 * @return array ['ok'=>bool, 'error'=>string|null, 'results'=>array]
 */
function rallyhub_send_mail($to, string $subject, string $html, array $opts = []): array
{
    $cfg = rallyhub_mail_config();
    if (empty($cfg['mandrill_api_key']) || $cfg['mandrill_api_key'] === 'md-REPLACE_ME') {
        return ['ok' => false, 'error' => 'Mandrill API key not configured', 'results' => []];
    }

    $recipients = [];
    foreach ((array)$to as $r) {
        $recipients[] = is_array($r)
            ? ['email' => $r['email'], 'name' => $r['name'] ?? '', 'type' => 'to']
            : ['email' => $r, 'type' => 'to'];
    }

    $message = [
        'html'       => $html,
        'text'       => $opts['text'] ?? trim(html_entity_decode(strip_tags($html))),
        'subject'    => $subject,
        'from_email' => $opts['from_email'] ?? $cfg['from_email'],
        'from_name'  => $opts['from_name'] ?? $cfg['from_name'],
        'to'         => $recipients,
        'preserve_recipients' => false,
        'tags'       => $opts['tags'] ?? ['rallyhub'],
    ];
    if (!empty($opts['reply_to'])) {
        $message['headers'] = ['Reply-To' => $opts['reply_to']];
    }

    $ch = curl_init('https://mandrillapp.com/api/1.0/messages/send.json');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode(['key' => $cfg['mandrill_api_key'], 'message' => $message]),
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'error' => "cURL error: $err", 'results' => []];
    }
    $data = json_decode($body, true);
    if ($code !== 200 || !is_array($data) || isset($data['status']) && $data['status'] === 'error') {
        $msg = is_array($data) ? ($data['message'] ?? $body) : $body;
        return ['ok' => false, 'error' => "Mandrill HTTP $code: $msg", 'results' => []];
    }

    $failed = array_filter($data, fn($r) => in_array($r['status'] ?? '', ['rejected', 'invalid'], true));
    $error  = $failed
        ? 'Rejected: ' . implode(', ', array_map(fn($r) => $r['email'] . ' (' . ($r['reject_reason'] ?? $r['status']) . ')', $failed))
        : null;
    return ['ok' => !$failed, 'error' => $error, 'results' => $data];
}
