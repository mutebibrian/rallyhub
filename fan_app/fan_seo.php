<?php
/**
 * Search engine and link-preview tags for fan.rally-hub.app.
 * Installed into the fan site as rh_seo.php by tools/fan_seo_install.php, and loaded as the
 * first line of its index.php. It rewrites the page's <head> as it is sent:
 *   - title and description for the featured event (Boxing Day Champions Sprint 2026)
 *   - canonical link, robots, Open Graph (WhatsApp, Facebook) and X/Twitter cards with a 1200x630 image
 *   - structured data for Google: WebSite, Organization and the SportsEvent
 * Older rallies (?rally=...) keep their own title, with matching preview tags.
 */
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) { http_response_code(404); exit; }   // not a page on its own
if (defined('RH_SEO_LOADED')) return;
define('RH_SEO_LOADED', 1);

$RH_SEO = [
    'site'        => 'https://fan.rally-hub.app/',
    'site_name'   => 'Rally Hub',
    'key'         => 'boxing_day_2026',
    'show_until'  => '2027-01-10 00:00:00',
    'name'        => 'Boxing Day Champions Sprint 2026',
    'title'       => 'Boxing Day Champions Sprint 2026 – Live Results, Start List & Directions | Rally Hub',
    'description' => 'Boxing Day Champions Sprint 2026, Round 4: Saturday 26 December 2026 from 11:00 at Festino City, Mukono, Uganda. '
                   . 'Countdown, start list, directions and live stage results. Organised under the Federation of Motorsport Clubs of Uganda (FMU).',
    'keywords'    => 'Boxing Day Champions Sprint 2026, Boxing Day sprint Uganda, rally sprint Mukono, Festino City Mukono, FMU rally, '
                   . 'Uganda motorsport, rally results Uganda, live rally results, Rally Hub, Uganda rally December 2026',
    // Text on the link preview card (WhatsApp, Facebook, X): what people get when they open it
    'share_title' => 'Boxing Day Champions Sprint 2026 – Follow It Live on Rally Hub',
    'share_desc'  => '⏱ Countdown to the start · 📋 Official start list · 📍 Directions to Festino City, Mukono · 🏁 Live results as every stage time is captured. Saturday 26 Dec 2026, 11:00 · Round 4 · FMU.',
    'image'       => 'https://tracking.rally-hub.app/fan_app/boxing-day-2026-share.jpg?v=2',
    'image_alt'   => 'Boxing Day Champions Sprint 2026 – Saturday 26 December 2026, Festino City, Round 4',
    'start'       => '2026-12-26T11:00:00+03:00',
    'end'         => '2026-12-26T18:00:00+03:00',
    'venue'       => 'Festino City',
    'locality'    => 'Mukono',
    'country'     => 'UG',
    'organiser'   => 'Federation of Motorsport Clubs of Uganda',
    'organiser_short' => 'FMU',
    'results'     => 'https://tracking.rally-hub.app/results_public.php?event_id=15',
];

// The featured event lives on the front page: ?rally=boxing_day_2026 shows the same page
if (($_GET['rally'] ?? '') === $RH_SEO['key']) { unset($_GET['rally'], $_REQUEST['rally']); $RH_SEO_ALIAS = true; }

ob_start(function ($html) use ($RH_SEO) {
    if (stripos($html, '</head>') === false) return $html;
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $tz = new DateTimeZone('Africa/Kampala');
    $featured = empty($_GET['rally']) && new DateTime('now', $tz) < new DateTime($RH_SEO['show_until'], $tz);

    if ($featured) {
        $title = $RH_SEO['title']; $desc = $RH_SEO['description']; $url = $RH_SEO['site'];
    } else {
        preg_match('~<title>(.*?)</title>~is', $html, $m);
        $title = trim(html_entity_decode(strip_tags($m[1] ?? 'Rally Hub'), ENT_QUOTES, 'UTF-8')) ?: 'Rally Hub';
        $name  = trim(preg_replace('~^Rally Hub\s*\|\s*~', '', $title));
        $desc  = $name . ': stage countdown, spectator map and viewing points, start list and itinerary on Rally Hub, the live rally tracking app for Uganda.';
        $url   = $RH_SEO['site'] . '?rally=' . rawurlencode((string)$_GET['rally']);
    }

    // Replace the page's own title and description
    $html = preg_replace('~<title>.*?</title>~is', '<title>' . $e($title) . '</title>', $html, 1);
    $html = preg_replace('~<meta\s+name=["\']description["\'][^>]*>\s*~i', '', $html);
    $html = preg_replace('~<meta\s+name=["\']keywords["\'][^>]*>\s*~i', '', $html);

    $tags = [];
    $tags[] = '<meta name="description" content="' . $e($desc) . '">';
    if ($featured) $tags[] = '<meta name="keywords" content="' . $e($RH_SEO['keywords']) . '">';
    $tags[] = '<meta name="robots" content="index, follow, max-image-preview:large">';
    $tags[] = '<link rel="canonical" href="' . $e($url) . '">';
    $tags[] = '<meta property="og:site_name" content="' . $e($RH_SEO['site_name']) . '">';
    $tags[] = '<meta property="og:type" content="website">';
    $tags[] = '<meta property="og:locale" content="en_GB">';
    $tags[] = '<meta property="og:title" content="' . $e($featured ? $RH_SEO['share_title'] : $title) . '">';
    $tags[] = '<meta property="og:description" content="' . $e($featured ? $RH_SEO['share_desc'] : $desc) . '">';
    $tags[] = '<meta property="og:url" content="' . $e($url) . '">';
    $img = $featured ? $RH_SEO['image'] : 'https://tracking.rally-hub.app/fan_app/icon-512.png';
    $tags[] = '<meta property="og:image" content="' . $e($img) . '">';
    $tags[] = '<meta property="og:image:secure_url" content="' . $e($img) . '">';
    if ($featured) {
        $tags[] = '<meta property="og:image:type" content="image/jpeg">';
        $tags[] = '<meta property="og:image:width" content="1200">';
        $tags[] = '<meta property="og:image:height" content="630">';
        $tags[] = '<meta property="og:image:alt" content="' . $e($RH_SEO['image_alt']) . '">';
    }
    $tags[] = '<meta name="twitter:card" content="' . ($featured ? 'summary_large_image' : 'summary') . '">';
    $tags[] = '<meta name="twitter:title" content="' . $e($featured ? $RH_SEO['share_title'] : $title) . '">';
    $tags[] = '<meta name="twitter:description" content="' . $e($featured ? $RH_SEO['share_desc'] : $desc) . '">';
    $tags[] = '<meta name="twitter:image" content="' . $e($img) . '">';
    $tags[] = '<meta name="geo.region" content="UG">';
    if ($featured) $tags[] = '<meta name="geo.placename" content="' . $e($RH_SEO['locality']) . ', Uganda">';

    $graph = [
        ['@type' => 'WebSite', '@id' => $RH_SEO['site'] . '#website', 'url' => $RH_SEO['site'], 'name' => 'Rally Hub Fan App',
         'inLanguage' => 'en', 'publisher' => ['@id' => 'https://rally-hub.app/#organization']],
        ['@type' => 'Organization', '@id' => 'https://rally-hub.app/#organization', 'name' => 'Rally Hub', 'url' => 'https://rally-hub.app/',
         'logo' => 'https://tracking.rally-hub.app/fan_app/icon-512.png'],
    ];
    if ($featured) {
        $graph[] = [
            '@type' => 'SportsEvent', '@id' => $RH_SEO['site'] . '#event',
            'name' => $RH_SEO['name'], 'description' => $RH_SEO['description'], 'sport' => 'Motorsport (rally sprint)',
            'startDate' => $RH_SEO['start'], 'endDate' => $RH_SEO['end'],
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'image' => [$RH_SEO['image'], 'https://tracking.rally-hub.app/fan_app/boxing-day-2026.webp?v=2'],
            'url' => $RH_SEO['site'],
            'location' => ['@type' => 'Place', 'name' => $RH_SEO['venue'] . ', ' . $RH_SEO['locality'],
                'address' => ['@type' => 'PostalAddress', 'addressLocality' => $RH_SEO['locality'], 'addressCountry' => $RH_SEO['country']]],
            'organizer' => ['@type' => 'SportsOrganization', 'name' => $RH_SEO['organiser'], 'alternateName' => $RH_SEO['organiser_short']],
            'isAccessibleForFree' => true,
            'subEvent' => [
                ['@type' => 'SportsEvent', 'name' => 'SS1 Lane A', 'startDate' => $RH_SEO['start'], 'location' => ['@type' => 'Place', 'name' => $RH_SEO['venue'] . ', ' . $RH_SEO['locality']]],
                ['@type' => 'SportsEvent', 'name' => 'SS2 Lane B', 'startDate' => $RH_SEO['start'], 'location' => ['@type' => 'Place', 'name' => $RH_SEO['venue'] . ', ' . $RH_SEO['locality']]],
            ],
        ];
    }
    $tags[] = '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@graph' => $graph],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';

    // Right after the title (or at the top of <head>)
    $block = "\n    " . implode("\n    ", $tags) . "\n";
    if (preg_match('~</title>~i', $html)) return preg_replace('~</title>~i', '</title>' . $block, $html, 1);
    return preg_replace('~<head[^>]*>~i', '$0' . $block, $html, 1);
});
