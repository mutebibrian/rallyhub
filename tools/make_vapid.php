<?php
/**
 * Creates the push keys (VAPID) in config/vapid.php — run once on the server:
 *     php tools/make_vapid.php
 * Keep the same keys afterwards: new keys make every phone subscribe again.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/rh_webpush.php';
$f = dirname(__DIR__) . '/config/vapid.php';
if (is_file($f) && !in_array('--force', $argv, true)) { echo "config/vapid.php already exists (use --force to replace it).\n"; exit(0); }
$k = rh_vapid_generate();
file_put_contents($f, "<?php\n// Web Push (VAPID) keys - created by tools/make_vapid.php. Keep private; never commit.\nreturn " . var_export($k, true) . ";\n");
chmod($f, 0640);
@chgrp($f, 'www-data');
echo "Created config/vapid.php\nPublic key: {$k['public']}\n";
