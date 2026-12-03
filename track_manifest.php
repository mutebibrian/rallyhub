<?php
/**
 * Web app manifest for the live tracking page (installable on phones).
 * Served from PHP because .htaccess blocks .json files.
 */
header('Content-Type: application/manifest+json');
header('Cache-Control: public, max-age=3600');
echo json_encode([
    'id'               => 'track.php',
    'name'             => 'Rally Hub Live Tracking',
    'short_name'       => 'Rally Hub',
    'description'      => 'Follow your rally cars live: position, stages done, current and next stage.',
    'start_url'        => 'track.php?source=app',
    'scope'            => 'track.php',
    'display'          => 'standalone',
    'orientation'      => 'any',
    'background_color' => '#F3F0EA',
    'theme_color'      => '#FFFFFF',
    'icons' => [
        ['src' => 'assets/icons/track-192.png',          'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/icons/track-512.png',          'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'assets/icons/track-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
