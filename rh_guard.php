<?php
/**
 * Access checks for endpoints. Put one call at the very top of a file.
 *
 *   rh_cli_only();            daemons / debug tools: never served on the web
 *   rh_cli_or_local();        cron jobs: command line, or called from the server itself
 *   rh_require_staff();       signed-in users (any role); JSON 401 for API calls
 *   rh_require_staff(['admin','organiser','coc']);   specific roles
 *   rh_require_app();         mobile app / driver panel: app token, or signed in
 *
 * FIA 2.3.2–2.3.5: SOS/OK, g-forces and transport speeds must never be public, and
 * system functions must not be controllable without appropriate access.
 */
require_once __DIR__ . '/rh_secrets.php';

function rh_deny(int $code, string $msg, bool $json = true): void {
    http_response_code($code);
    if ($json) { header('Content-Type: application/json'); echo json_encode(['ok' => false, 'success' => false, 'error' => $msg]); }
    else echo $msg;
    exit;
}

function rh_is_cli(): bool { return PHP_SAPI === 'cli'; }

function rh_cli_only(): void {
    if (!rh_is_cli()) rh_deny(404, 'Not found', false);
}

function rh_cli_or_local(): void {
    if (rh_is_cli()) return;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!in_array($ip, ['127.0.0.1', '::1'], true)) rh_deny(404, 'Not found', false);
}

function rh_session(): void {
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) session_start();
}

function rh_require_staff(array $roles = [], bool $json = true): void {
    rh_session();
    if (empty($_SESSION['logged_in'])) {
        if ($json) rh_deny(401, 'Not signed in');
        header('Location: login.php?redirect=' . urlencode(ltrim($_SERVER['REQUEST_URI'] ?? '', '/'))); exit;
    }
    if ($roles && !in_array($_SESSION['role'] ?? '', $roles, true)) {
        if ($json) rh_deny(403, 'Not allowed');
        header('Location: index.php?error=access_denied'); exit;
    }
}

/** Token sent by the mobile app / tracker integrations. */
function rh_app_token_given(): string {
    return (string)($_SERVER['HTTP_X_APP_TOKEN'] ?? $_SERVER['HTTP_X_MARSHAL_TOKEN'] ?? $_POST['token'] ?? $_GET['token'] ?? '');
}

function rh_app_token_ok(): bool {
    $t = rh_app_token_given();
    return $t !== '' && hash_equals((string)rh_secret('app_token'), $t);
}

/** Mobile app / driver panel endpoints: valid app token, a signed-in user, or a signed-in driver. */
function rh_require_app(): void {
    if (rh_app_token_ok()) return;
    rh_session();
    if (!empty($_SESSION['logged_in']) || !empty($_SESSION['driver_car'])) return;
    if (rh_secret('allow_legacy_app_calls')) {
        error_log('[rh_guard] unauthenticated app call allowed (allow_legacy_app_calls): ' . ($_SERVER['REQUEST_URI'] ?? ''));
        return;
    }
    rh_deny(401, 'App token required');
}
