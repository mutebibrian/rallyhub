<?php
// CLI only:  php mail_test.php you@example.com
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/mailer.php';

$to = $argv[1] ?? null;
if (!$to) { fwrite(STDERR, "Usage: php mail_test.php recipient@example.com\n"); exit(1); }

$r = rallyhub_send_mail($to, 'RallyHub test email', '<p>Mandrill is working for RallyHub.</p>');
echo $r['ok'] ? "Sent OK\n" : "FAILED: {$r['error']}\n";
print_r($r['results']);
exit($r['ok'] ? 0 : 1);
