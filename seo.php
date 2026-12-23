<?php
/**
 * robots.txt and sitemap.xml for results.rally-hub.app (the vhost rewrites /robots.txt and
 * /sitemap.xml here). On any other host (tracking.rally-hub.app) robots.txt tells search
 * engines to stay out: that site is for officials, and its public results live on
 * results.rally-hub.app.
 */
$host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$isResults = $host === 'results.rally-hub.app';
$f = $_GET['f'] ?? 'robots';

if ($f === 'sitemap') {
    if (!$isResults) { http_response_code(404); exit; }
    require_once __DIR__ . '/rh_db.php';
    $urls = [];
    try {
        $pdo = rh_new_pdo();
        $q = $pdo->query("SELECT id, event_date FROM rally_events WHERE COALESCE(status,'') <> 'cancelled' ORDER BY event_date DESC LIMIT 200");
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $e) $urls[] = [(int)$e['id'], $e['event_date']];
    } catch (Throwable $e) {}
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo '<?xml version="1.0" encoding="UTF-8"?>', "\n", '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
    foreach ($urls as [$id, $date]) {
        $recent = $date && strtotime($date) > strtotime('-14 days');
        foreach (['', '&view=overall'] as $v) {
            echo '  <url><loc>https://results.rally-hub.app/?event_id=', $id, htmlspecialchars($v, ENT_XML1), '</loc>',
                 $date ? '<lastmod>' . date('Y-m-d', strtotime($date)) . '</lastmod>' : '',
                 '<changefreq>', $recent ? 'hourly' : 'monthly', '</changefreq></url>', "\n";
        }
    }
    echo "</urlset>\n";
    exit;
}

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');
if ($isResults) {
    echo "User-agent: *\nAllow: /\nDisallow: /results_push.php\n\nSitemap: https://results.rally-hub.app/sitemap.xml\n";
} else {
    readfile(__DIR__ . '/robots.txt');
}
