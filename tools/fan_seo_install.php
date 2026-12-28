<?php
/**
 * Search engines and link previews for the fan site (fan.rally-hub.app):
 *   - copies fan_app/fan_seo.php into the fan site as rh_seo.php (title, description, share
 *     previews for WhatsApp / Facebook / X, structured data for Google)
 *   - index.php: loads rh_seo.php first (backup kept, checked with php -l, put back if wrong)
 *   - robots.txt and sitemap.xml (the front page and every rally page, ?rally=<key>)
 *
 * Usage (on the server, from /var/www/html):
 *   php tools/fan_seo_install.php            # shows what it would do
 *   php tools/fan_seo_install.php --apply
 *   --fan-root=/var/www/fan.rally-hub.app    if the folder is not found by itself
 * Run it again after changing fan_app/fan_seo.php (e.g. for the next featured event).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt = getopt('', ['apply', 'fan-root:']);
$APPLY = isset($opt['apply']);
$root = $opt['fan-root'] ?? (is_dir('/var/www/fan.rally-hub.app') ? '/var/www/fan.rally-hub.app' : null);
if (!$root || !is_file("$root/index.php")) { fwrite(STDERR, "Fan site folder not found. Give it with --fan-root=/path\n"); exit(1); }
echo ($APPLY ? "=== APPLYING ===" : "=== PREVIEW: nothing is changed. Add --apply ===") . "\nFan site: $root\n";
$stamp = date('Ymd_His');
$php = escapeshellarg(PHP_BINARY);

// 1. rh_seo.php
$src = __DIR__ . '/../fan_app/fan_seo.php'; $dst = "$root/rh_seo.php";
exec("$php -l " . escapeshellarg($src) . ' 2>&1', $o, $rc);
if ($rc !== 0) { fwrite(STDERR, "fan_app/fan_seo.php has an error:\n" . implode("\n", $o) . "\n"); exit(1); }
$same = is_file($dst) && md5_file($dst) === md5_file($src);
echo ($same ? '= ' : (is_file($dst) ? '~ ' : '+ ')) . "rh_seo.php (title, description, share previews, Google event data)\n";
if ($APPLY && !$same) { copy($src, $dst); @chmod($dst, 0644); }

// 2. index.php loads it first
$ix = "$root/index.php"; $code = file_get_contents($ix);
$line = "require_once __DIR__ . '/rh_seo.php';   // Rally Hub: search engines and link previews";
if (strpos($code, 'rh_seo.php') !== false) echo "= index.php already loads rh_seo.php\n";
else {
    if (preg_match('~^\xEF\xBB\xBF?<\?php~', $code) || strncmp($code, '<?php', 5) === 0)
        $new = preg_replace('~<\?php~', "<?php\n$line", $code, 1);
    else
        $new = "<?php $line ?>\n" . $code;
    echo "+ index.php: loads rh_seo.php first\n";
    if ($APPLY) {
        copy($ix, "$ix.bak-$stamp");
        file_put_contents($ix, $new);
        exec("$php -l " . escapeshellarg($ix) . ' 2>&1', $out, $rc2);
        if ($rc2 !== 0) { copy("$ix.bak-$stamp", $ix); echo "!! index.php check failed, the old file is back:\n   " . implode("\n   ", $out) . "\n"; exit(1); }
        echo "  index.php checked OK (backup: index.php.bak-$stamp)\n";
    }
}

// 3. robots.txt and sitemap.xml
$robots = "User-agent: *\nAllow: /\n\nSitemap: https://fan.rally-hub.app/sitemap.xml\n";
$today = date('Y-m-d');
// Every rally page: read the event picker on the live front page (?rally=<key> for each option)
$keys = [];
$ctx = stream_context_create(['http' => ['timeout' => 20, 'header' => "User-Agent: RallyHub-sitemap\r\n"]]);
$home = @file_get_contents('https://fan.rally-hub.app/', false, $ctx);
if ($home && preg_match_all('~<option[^>]*value=["\']([a-z0-9_\-]+)["\']~i', $home, $mm)) $keys = array_values(array_unique($mm[1]));
echo $keys ? "  sitemap: front page + " . count($keys) . " rally pages\n" : "  sitemap: could not read the rally list from the live site, front page only\n";
$sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
  . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n"
  . "  <url>\n    <loc>https://fan.rally-hub.app/</loc>\n    <lastmod>$today</lastmod>\n    <changefreq>daily</changefreq>\n    <priority>1.0</priority>\n"
  . "    <image:image><image:loc>https://tracking.rally-hub.app/fan_app/boxing-day-2026-share.jpg</image:loc></image:image>\n  </url>\n";
foreach ($keys as $k) {
    if ($k === 'boxing_day_2026') continue;   // same page as the front page
    $sitemap .= "  <url>\n    <loc>https://fan.rally-hub.app/?rally=" . htmlspecialchars(rawurlencode($k), ENT_XML1) . "</loc>\n    <lastmod>$today</lastmod>\n    <changefreq>weekly</changefreq>\n    <priority>0.7</priority>\n  </url>\n";
}
$sitemap .= "</urlset>\n";
foreach (['robots.txt' => $robots, 'sitemap.xml' => $sitemap] as $f => $body) {
    $p = "$root/$f"; $old = is_file($p) ? file_get_contents($p) : null;
    if ($old === $body) { echo "= $f\n"; continue; }
    echo ($old === null ? '+ ' : '~ ') . "$f\n";
    if ($APPLY) { if ($old !== null) copy($p, "$p.bak-$stamp"); file_put_contents($p, $body); @chmod($p, 0644); }
}
echo $APPLY
  ? "Done. Check: curl -s https://fan.rally-hub.app/ | grep -E 'og:title|<title>'\n"
  : "Preview only. Run again with --apply.\n";
