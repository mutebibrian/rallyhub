<?php
/**
 * Web app manifest for the public results page, so it can be added to the home screen
 * (on iPhone, alerts only work from the home-screen app). Served from PHP because .htaccess blocks .json.
 */
$eid = (int)($_GET['event_id'] ?? 0);
header('Content-Type: application/manifest+json');
header('Cache-Control: public, max-age=3600');
echo json_encode([
    'id'               => 'results_public.php',
    'name'             => 'Rally Hub Live Results',
    'short_name'       => 'Rally Results',
    'description'      => 'Live stage times and standings, with an alert on your phone when a car finishes a stage.',
    'start_url'        => 'results_public.php' . ($eid ? '?event_id=' . $eid : ''),
    'scope'            => 'results_public.php',
    'display'          => 'standalone',
    'background_color' => '#1f2329',
    'theme_color'      => '#1f2329',
    'icons' => [
        ['src' => 'assets/icons/track-192.png',          'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/icons/track-512.png',          'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/icons/track-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
