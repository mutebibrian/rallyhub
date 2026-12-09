<?php
/**
 * Sets up the fan site (fan.rally-hub.app) as an installable app with the Rally Hub look:
 *   - copies the Rally Hub logo and app icons (fan_app/*.png) into the fan site's folder
 *   - manifest.json: the icons Android needs to offer "Install", white splash background
 *   - index.php: loads fan_app.js (logo, splash screen, install notification) in <head>
 *     and fan_map.php (stage routes on the map) before </body>, if not there yet
 * The old manifest.json and index.php are kept as *.bak-<date-time>. index.php is checked
 * with php -l after the change and put back if anything is wrong.
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/fan_app_install.php            # shows what it would do
 *   php tools/fan_app_install.php --apply
 *   --fan-root=/var/www/fan.rally-hub.app    if the folder is not found by itself
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt = getopt('', ['apply', 'fan-root:']);
$APPLY = isset($opt['apply']);
$TRACK = 'https://tracking.rally-hub.app';
$src = realpath(__DIR__ . '/../fan_app');

$root = $opt['fan-root'] ?? null;
if (!$root) foreach (array_merge(glob('/etc/apache2/sites-enabled/*') ?: [], glob('/etc/nginx/sites-enabled/*') ?: [], glob('/etc/httpd/conf.d/*.conf') ?: []) as $f) {
    $c = @file_get_contents($f); if ($c === false) continue;
    foreach (preg_split('/(?=<VirtualHost|server\s*\{)/i', $c) as $blk)
        if (preg_match('/(server_?name|ServerAlias)\s+[^\n;]*\bfan\.rally-hub\.app\b/i', $blk) && preg_match('/^\s*(?:DocumentRoot|root)\s+"?([^";\s]+)/mi', $blk, $m)) { $root = $m[1]; break 2; }
}
if (!$root && is_dir('/var/www/fan.rally-hub.app')) $root = '/var/www/fan.rally-hub.app';
if (!$root || !is_file("$root/index.php")) { fwrite(STDERR, "Fan site folder not found. Give it with --fan-root=/path\n"); exit(1); }
echo ($APPLY ? "=== APPLYING ===" : "=== PREVIEW: nothing is changed. Add --apply ===") . "\nFan site: $root\n";
$stamp = date('Ymd_His');

// 1. images
foreach (['rallyhub-logo.png', 'rallyhub-logo-500.png', 'icon-192.png', 'icon-512.png', 'icon-192-maskable.png', 'icon-512-maskable.png', 'apple-touch-icon.png', 'favicon-32.png'] as $f) {
    $to = "$root/$f"; $same = is_file($to) && md5_file($to) === md5_file("$src/$f");
    echo ($same ? '= ' : (is_file($to) ? '~ ' : '+ ')) . "$f\n";
    if ($APPLY && !$same) { copy("$src/$f", $to); @chmod($to, 0644); }
}

// 2. manifest.json
$mf = "$root/manifest.json";
$m = is_file($mf) ? json_decode(file_get_contents($mf), true) : null;
if (!is_array($m)) $m = ['name' => 'Rally Hub Fan App', 'short_name' => 'Rally Hub', 'start_url' => '/', 'display' => 'standalone', 'theme_color' => '#e10600'];
$new = $m;
$new['icons'] = [
    ['src' => 'icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
    ['src' => 'icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
    ['src' => 'icon-192-maskable.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
    ['src' => 'icon-512-maskable.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
];
$new['background_color'] = '#ffffff';                 // Android's own splash: logo on white
$new['id'] = $new['id'] ?? '/';
$new['scope'] = $new['scope'] ?? '/';
if ($new != $m) {
    echo "~ manifest.json: app icons" . (($m['background_color'] ?? '') !== '#ffffff' ? ', white splash background' : '') . "\n";
    if ($APPLY) { if (is_file($mf)) copy($mf, "$mf.bak-$stamp");
        file_put_contents($mf, json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"); }
} else echo "= manifest.json\n";

// 3. index.php
$ix = "$root/index.php"; $html = file_get_contents($ix); $orig = $html;
$appTag = '<script src="' . $TRACK . '/fan_app/fan_app.js"></script>';
$mapTag = '<script src="' . $TRACK . '/fan_map.php?rally=<?php echo urlencode($selected_rally_key ?? ""); ?>"></script>';
if (strpos($html, 'fan_app/fan_app.js') === false) {
    if (stripos($html, '</head>') === false) { fwrite(STDERR, "index.php has no </head>\n"); exit(1); }
    $html = preg_replace('~</head>~i', "    $appTag\n</head>", $html, 1); echo "+ index.php: logo, splash screen and install notification (fan_app.js)\n";
} else echo "= index.php: fan_app.js already there\n";
if (strpos($html, 'fan_map.php') === false) {
    $p = strripos($html, '</body>');
    if ($p === false) { fwrite(STDERR, "index.php has no </body>\n"); exit(1); }
    $html = substr($html, 0, $p) . "$mapTag\n" . substr($html, $p); echo "+ index.php: stage routes on the map (fan_map.php)\n";
} else echo "= index.php: fan_map.php already there\n";
if ($APPLY && $html !== $orig) {
    copy($ix, "$ix.bak-$stamp");
    file_put_contents($ix, $html);
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($ix) . ' 2>&1', $out, $rc);
    if ($rc !== 0) { copy("$ix.bak-$stamp", $ix); echo "!! index.php check failed, the old file is back:\n   " . implode("\n   ", $out) . "\n"; exit(1); }
    echo "  index.php checked OK (backup: index.php.bak-$stamp)\n";
}
echo $APPLY ? "Done. Open https://fan.rally-hub.app/ on a phone (refresh twice: the app keeps an offline copy).\n" : "Preview only. Run again with --apply.\n";
