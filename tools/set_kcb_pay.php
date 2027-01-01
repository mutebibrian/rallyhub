<?php
/**
 * Switch fan packages (fan site and app) from test mode to KCB Pay, or back.
 *     php tools/set_kcb_pay.php                 shows the current setting
 *     php tools/set_kcb_pay.php --on            asks for the KCB merchant code and USSD code, then switches on KCB Pay
 *     php tools/set_kcb_pay.php --test          back to test mode (packages switch on without payment)
 * Writes config/secrets.php (a backup is made first). Payments are confirmed with tools/fan_pay_confirm.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$f = 'config/secrets.php';
$cfg = is_readable($f) ? (require $f) : [];
if (!is_array($cfg)) exit("config/secrets.php is not readable as settings. Nothing changed.\n");
$o = getopt('', ['on', 'test']);
$show = function ($c) {
    $p = $c['fan_pay_provider'] ?? 'test';
    echo 'Payments: ' . ($p === 'test' ? 'TEST MODE (no money is taken, packages switch on straight away)' : 'KCB Pay') . "\n";
    echo 'Merchant code: ' . (($c['kcb_merchant_code'] ?? '') ?: '(not set)') . "\n";
    echo 'USSD: ' . (($c['kcb_ussd'] ?? '') ?: '*244*9# (default)') . "\n";
};
if (!isset($o['on']) && !isset($o['test'])) { $show($cfg); echo "Switch on KCB Pay: php tools/set_kcb_pay.php --on\n"; exit; }
if (isset($o['on'])) {
    $ask = function (string $q, string $def = '') { echo $q . ($def !== '' ? " [$def]" : '') . ': '; $a = trim((string)fgets(STDIN)); return $a !== '' ? $a : $def; };
    $code = $ask('KCB Pay merchant code (from KCB)', (string)($cfg['kcb_merchant_code'] ?? ''));
    if (!preg_match('/^[0-9A-Za-z-]{3,20}$/', $code)) exit("That doesn't look like a merchant code. Nothing changed.\n");
    $ussd = $ask('USSD code fans dial', (string)($cfg['kcb_ussd'] ?? '*244*9#'));
    if (!preg_match('/^[*#0-9]{3,20}$/', $ussd)) exit("That doesn't look like a USSD code. Nothing changed.\n");
    $cfg['fan_pay_provider'] = 'kcb'; $cfg['kcb_merchant_code'] = $code; $cfg['kcb_ussd'] = $ussd;
} else {
    $cfg['fan_pay_provider'] = 'test';
}
if (is_file($f)) copy($f, $b = $f . '.bak-' . date('Ymd-His'));
$tmp = $f . '.tmp';
file_put_contents($tmp, "<?php\n// Rally Hub secrets - never commit this file\nreturn " . var_export($cfg, true) . ";\n");
chmod($tmp, 0640);
if (!rename($tmp, $f)) exit("Could not write $f. Nothing changed.\n");
@chgrp($f, 'www-data');
echo "Saved" . (isset($b) ? " (backup: $b)" : '') . ".\n";
$show($cfg);
