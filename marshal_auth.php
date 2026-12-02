<?php
/**
 * marshal_auth.php — include at top of any marshal-only page
 */
if (session_status() === PHP_SESSION_NONE) session_start();
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > 1800) {
    session_unset(); session_destroy();
    header('Location: login.php?reason=timeout'); exit;
}
if (empty($_SESSION['logged_in'])) {
    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'])); exit;
}
$_SESSION['last_activity'] = time();
$_allowedRoles = ['admin', 'organiser', 'marshal', 'coc'];
if (!in_array($_SESSION['role'] ?? '', $_allowedRoles)) {
    header('Location: index.php?error=access_denied'); exit;
}