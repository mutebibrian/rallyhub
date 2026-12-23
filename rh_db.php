<?php
/**
 * Database access without passwords in the code.
 * Credentials come from config/database.php on the server (git-ignored),
 * which defines DB_HOST, DB_NAME, DB_USER, DB_PASS (and DB_CHARSET).
 */
if (!defined('DB_HOST')) {
    require_once __DIR__ . '/config/database.php';
}

// The tracking site (officials, marshals, dashboard) stays out of search engines;
// fans find results on results.rally-hub.app.
if (PHP_SAPI !== 'cli' && !headers_sent()
    && preg_match('/^tracking\.rally-hub\.app(:\d+)?$/i', (string)($_SERVER['HTTP_HOST'] ?? ''))) {
    header('X-Robots-Tag: noindex, nofollow', false);
}

/** A new PDO connection with the given attributes (exceptions are always on). */
function rh_new_pdo(array $attrs = []): PDO {
    if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASS') || !defined('DB_NAME')) {
        http_response_code(500);
        exit('Database settings missing: config/database.php must define DB_HOST, DB_NAME, DB_USER and DB_PASS.');
    }
    $cs = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4';
    return new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . $cs,
                   DB_USER, DB_PASS, $attrs + [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/** A mysqli connection (for the pages written with mysqli). */
function rh_new_mysqli(): mysqli {
    rh_new_pdo();   // same settings check
    $m = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($m->connect_error) { http_response_code(500); exit('Database connection failed.'); }
    $m->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
    return $m;
}

/**
 * The event the marshal app and marshal pages work on: the one set as active
 * (rhl_active_event, chosen in the app or with tools/set_active_event.php).
 * Falls back to $fallback when none is set.
 */
function rh_active_event_id(PDO $pdo, int $fallback = 0): int {
    try {
        $id = (int)$pdo->query("SELECT event_id FROM rhl_active_event WHERE id=1")->fetchColumn();
        if ($id > 0) return $id;
    } catch (Throwable $e) {}
    return $fallback;
}
