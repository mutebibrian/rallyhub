<?php
require_once __DIR__ . '/rh_guard.php'; rh_require_staff(['admin','coc'], false);
// Copy of the mapping from roadbook_pdf.php
$BASE = '/var/www/html/roadbook_icons/';
$map = [
    'T1'  => 'terrain/jump.svg',
    'T2'  => 'terrain/crest.svg',
    'T3'  => 'terrain/dip.svg',
    'T4'  => 'terrain/water.svg',
    'T5'  => 'terrain/ruts.svg',
    'T6'  => 'terrain/bumpy.svg',
    'T7'  => 'terrain/rough.svg',
    'T8'  => 'terrain/rocks.svg',
    'T9'  => 'terrain/sand.svg',
    'T10' => 'terrain/mud.svg',
    'T11' => 'terrain/grass.svg',
];

echo "Testing lookups:\n";
foreach (['T4','T6','T7','T11'] as $code) {
    $rel = $map[$code] ?? null;
    if (!$rel) { echo "  $code → NOT IN MAP\n"; continue; }
    $full = $BASE . $rel;
    $exists = is_file($full) ? 'YES' : 'NO';
    $readable = is_readable($full) ? 'YES' : 'NO';
    echo "  $code → $full | exists=$exists readable=$readable\n";
}

echo "\nTesting SVG inline for T4 (water.svg):\n";
$p = $BASE . 'terrain/water.svg';
if (is_file($p)) {
    $raw = file_get_contents($p);
    echo "  File size: " . strlen($raw) . " bytes\n";
    echo "  First 200 chars: " . substr($raw, 0, 200) . "\n";
} else {
    echo "  File not found!\n";
}
