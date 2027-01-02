<?php
/**
 * Automated test: results status (Live / Provisional / Official / Amended) and the change history the
 * fan app and fan.rally-hub.app show. Uses a made-up event number (900000001) and removes its own rows,
 * so it never touches a real event.   php tools/test_fan_results_status.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../rh_db.php';
require_once __DIR__ . '/../rh_fan_hub_lib.php';

$pdo = rh_new_pdo([PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
fh_schema($pdo);
const TEV = 900000001;
$clean = function () use ($pdo) {
    $pdo->exec("DELETE FROM fan_app_result_log WHERE event_id = " . TEV);
    $pdo->exec("DELETE FROM fan_app_result_snap WHERE event_id = " . TEV);
};
$clean();

$fail = 0;
$check = function (string $what, $got, $want) use (&$fail) {
    $ok = $got === $want;
    if (!$ok) $fail++;
    printf("%s %s%s\n", $ok ? 'PASS' : 'FAIL', $what, $ok ? '' : ' — got ' . var_export($got, true) . ', wanted ' . var_export($want, true));
};
$today = fh_now()->format('Y-m-d');
$ev = fn(string $status, string $date) => ['id' => TEV, 'event_date' => $date, 'status' => $status];
$payload = fn(float $t1, float $p1) => [
    'sections' => [['id' => 1, 'code' => 'SS1', 'name' => 'Test stage']],
    'overall' => [
        ['car' => '7', 'driver' => 'Test Driver', 'st' => ['1' => [$t1, $p1]]],
        ['car' => '9', 'driver' => 'Other Driver', 'st' => ['1' => [200.0, 0.0]]],
    ],
];

try {
    $r = fh_result_status($pdo, $ev('active', $today), $payload(180.0, 0));
    $check('running today = live', $r['status'], 'live');
    $check('first times are not changes', count($r['changes']), 0);

    $r = fh_result_status($pdo, $ev('active', $today), $payload(185.0, 0));
    $check('a changed stage time is recorded', count($r['changes']), 1);
    $check('change shows old and new time', [$r['changes'][0]['before'], $r['changes'][0]['after']], ['3:00.0', '3:05.0']);
    $check('change before official is not an amendment', $r['changes'][0]['after_official'], false);

    $r = fh_result_status($pdo, $ev('active', '2020-01-01'), $payload(185.0, 0));
    $check('past event not closed = provisional', $r['status'], 'provisional');

    $r = fh_result_status($pdo, $ev('completed', '2020-01-01'), $payload(185.0, 0));
    $check('closed by organisers = official', $r['status'], 'official');
    $check('official time is given', $r['official_at'] !== null, true);

    $r = fh_result_status($pdo, $ev('completed', '2020-01-01'), $payload(185.0, 10.0));
    $check('penalty added after official = amended', $r['status'], 'amended');
    $check('amendment is a penalty change', $r['changes'][0]['what'], 'penalty');
    $check('amendment is marked after official', $r['changes'][0]['after_official'], true);

    $r = fh_result_status($pdo, $ev('completed', '2020-01-01'), $payload(185.0, 10.0));
    $check('no new change when nothing changed', count($r['changes']), 2);

    $r = fh_result_status($pdo, $ev('active', '2020-01-01'), $payload(185.0, 10.0));
    $check('event reopened = provisional again', $r['status'], 'provisional');
} finally {
    $clean();
}
echo $fail ? "\n$fail test(s) FAILED\n" : "\nAll tests passed.\n";
exit($fail ? 1 : 0);
