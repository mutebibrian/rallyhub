<?php
/**
 * rh_webpush.php — Web Push without extra libraries (PHP openssl + curl only).
 *
 *  - VAPID (RFC 8292): ES256-signed JWT identifies this server to the push service.
 *  - Payload encryption "aes128gcm" (RFC 8291 / RFC 8188).
 *  - push_subs table: one row per (phone, car) a team manager asked alerts for.
 *
 * Keys live in config/vapid.php (git-ignored, created by tools/make_vapid.php).
 * Works with Chrome/Android (FCM), Firefox, Edge and Safari/iOS 16.4+ (installed app).
 */

const RH_PUSH_SUBJECT = 'https://tracking.rally-hub.app';   // VAPID contact (a URL, no personal email)

function rh_b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function rh_b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

/** ['public' => base64url P-256 point, 'private_pem' => PEM] or null when not set up. */
function rh_vapid(): ?array {
    static $v = false;
    if ($v !== false) return $v;
    $f = __DIR__ . '/config/vapid.php';
    $v = is_readable($f) ? (require $f) : null;
    if (!is_array($v) || empty($v['public']) || empty($v['private_pem'])) $v = null;
    return $v;
}

/** New P-256 key pair: ['public' => base64url uncompressed point, 'private_pem' => PEM]. */
function rh_vapid_generate(): array {
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($k, $pem);
    return ['public' => rh_b64u(rh_ec_point($k)), 'private_pem' => $pem];
}

/** Uncompressed public point (65 bytes) of an EC key. */
function rh_ec_point($key): string {
    $d = openssl_pkey_get_details($key)['ec'];
    return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
}

/** OpenSSL public key from a raw 65-byte P-256 point. */
function rh_ec_pub_from_point(string $point) {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
    return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
}

/** DER ECDSA signature -> raw r||s (64 bytes), as JWT ES256 needs. */
function rh_der_to_raw(string $der): string {
    $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$o + 1]);
        $int = ltrim(substr($der, $o + 2, $len), "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        $o += 2 + $len;
    }
    return $out;
}

function rh_vapid_header(string $endpoint, array $vapid): string {
    $u = parse_url($endpoint);
    $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
    $h = rh_b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = rh_b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => RH_PUSH_SUBJECT], JSON_UNESCAPED_SLASHES));
    openssl_sign("$h.$c", $sig, openssl_pkey_get_private($vapid['private_pem']), OPENSSL_ALGO_SHA256);
    return "vapid t=$h.$c." . rh_b64u(rh_der_to_raw($sig)) . ', k=' . $vapid['public'];
}

/** Encrypt a payload for one subscription (RFC 8291, aes128gcm). Returns the request body. */
function rh_push_encrypt(string $payload, string $p256dh, string $auth): string {
    $uaPub = rh_b64u_dec($p256dh);
    $authSecret = rh_b64u_dec($auth);
    if (strlen($uaPub) !== 65 || strlen($authSecret) < 16) throw new RuntimeException('bad subscription keys');
    $as = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $asPub = rh_ec_point($as);
    $ecdh = openssl_pkey_derive(rh_ec_pub_from_point($uaPub), $as, 32);
    if ($ecdh === false) throw new RuntimeException('ECDH failed');
    $ecdh = str_pad($ecdh, 32, "\0", STR_PAD_LEFT);
    $ikm   = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPub . $asPub, $authSecret);
    $salt  = random_bytes(16);
    $cek   = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}

/**
 * Send one push. $sub = ['endpoint','p256dh','auth']. Returns the HTTP status
 * (201 = accepted; 404/410 = subscription gone, delete it; 0 = network error).
 */
function rh_push_send(array $sub, array $msg, string $topic = '', int $ttl = 300): int {
    $vapid = rh_vapid();
    if (!$vapid) return 0;
    $body = rh_push_encrypt(json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $sub['p256dh'], $sub['auth']);
    $headers = ['Authorization: ' . rh_vapid_header($sub['endpoint'], $vapid), 'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream', 'TTL: ' . $ttl, 'Urgency: high'];
    if ($topic !== '') $headers[] = 'Topic: ' . substr(preg_replace('/[^A-Za-z0-9_-]/', '', $topic), 0, 32);
    $ch = curl_init($sub['endpoint']);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
                            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 400 && $code !== 404 && $code !== 410) error_log("[webpush] $code " . substr((string)$res, 0, 200));
    return $code;
}

/** Subscriptions: one row per phone and car followed. */
function rh_push_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS push_subs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ep_hash CHAR(64) NOT NULL,
        endpoint TEXT NOT NULL,
        p256dh VARCHAR(200) NOT NULL,
        auth VARCHAR(100) NOT NULL,
        car_number VARCHAR(10) NOT NULL,
        last_key VARCHAR(60) NULL,
        acked_key VARCHAR(60) NULL,
        sends INT NOT NULL DEFAULT 0,
        last_sent DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ep_car (ep_hash, car_number),
        KEY idx_car (car_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Validate a PushSubscription JSON from the browser. Returns [endpoint, p256dh, auth] or null. */
function rh_push_parse_sub($sub): ?array {
    if (!is_array($sub)) return null;
    $ep = (string)($sub['endpoint'] ?? '');
    $p = (string)($sub['keys']['p256dh'] ?? '');
    $a = (string)($sub['keys']['auth'] ?? '');
    if (strlen($ep) > 1000 || !preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?/#', $ep)) return null;
    if (!preg_match('/^[A-Za-z0-9_-]{80,100}$/', $p) || !preg_match('/^[A-Za-z0-9_-]{16,40}$/', $a)) return null;
    // Only the browsers' real push services (stops the server being used to POST to arbitrary hosts)
    $host = strtolower(parse_url($ep, PHP_URL_HOST));
    $ok = ['fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com',
           'web.push.apple.com', 'api.push.apple.com'];
    if (!in_array($host, $ok, true) && !preg_match('/\.notify\.windows\.com$/', $host) && !preg_match('/\.push\.apple\.com$/', $host)) return null;
    return [$ep, $p, $a];
}
