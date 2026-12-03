<?php
/**
 * FIA Authentication & Role Management
 * Include at top of index.php: require_once 'fia_auth.php';
 */

require_once __DIR__ . '/rh_db.php';
require_once __DIR__ . '/rh_secrets.php';
require_once __DIR__ . '/rh_passwords.php';
if (session_status() === PHP_SESSION_NONE) session_start();

// Auto-login from remember-me cookie
if (!isset($_SESSION['fia_user']) && isset($_COOKIE['fia_remember'])) {
    $parts = explode('|', $_COOKIE['fia_remember']);
    if (count($parts) === 3) {
        list($uid, $exp, $sig) = $parts;
        $secret = (string)rh_secret('remember_secret');
        if ((int)$exp > time() && hash_hmac('sha256', $uid.'|'.$exp, $secret) === $sig) {
            $pdo = fia_db();
            $stmt = $pdo->prepare("SELECT id, username, full_name, role FROM fia_users WHERE id=? AND active=1");
            $stmt->execute([(int)$uid]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) $_SESSION['fia_user'] = $user;
        }
    }
    if (!isset($_SESSION['fia_user'])) setcookie('fia_remember', '', time()-3600, '/', '', false, true);
}

function fia_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = rh_new_pdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    return $pdo;
}

function fia_user(): ?array {
    return $_SESSION['fia_user'] ?? null;
}

function fia_role(): string {
    return $_SESSION['fia_user']['role'] ?? 'viewer';
}

function fia_is_coc(): bool    { return fia_role() === 'coc'; }
function fia_is_admin(): bool  { return in_array(fia_role(), ['coc', 'admin']); }
function fia_logged_in(): bool { return isset($_SESSION['fia_user']); }

// Handle login/logout POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fia_action'])) {
    if ($_POST['fia_action'] === 'login') {
        $username = trim($_POST['fia_username'] ?? '');
        $password = (string)($_POST['fia_password'] ?? '');
        $pdo = fia_db();
        $stmt = $pdo->prepare("SELECT id, username, full_name, role, password_hash FROM fia_users WHERE username=? AND active=1");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        // bcrypt (old MD5 hashes still accepted and upgraded on this login)
        if ($user && !rh_pw_check_and_upgrade($pdo, 'fia_users', 'password_hash', $user['id'], $password, (string)$user['password_hash'])) $user = false;
        if ($user) unset($user['password_hash']);
        if ($user) {
            rh_login_fia($user);
            if (!empty($_POST['fia_remember'])) {
                $exp = time() + 86400 * 30;
                $secret = (string)rh_secret('remember_secret');
                $sig = hash_hmac('sha256', $user['id'].'|'.$exp, $secret);
                setcookie('fia_remember', $user['id'].'|'.$exp.'|'.$sig, $exp, '/', '', false, true);
            }
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        } else {
            $_SESSION['fia_login_error'] = 'Invalid username or password';
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        }
    }
    if ($_POST['fia_action'] === 'logout') {
        $_SESSION = [];
        session_destroy();
        setcookie('fia_remember', '', time()-3600, '/', '', false, true);
        header('Location: login.php');
        exit;
    }
}

// Return login form HTML if not logged in
function fia_login_form(): string {
    $err = '';
    if (isset($_SESSION['fia_login_error'])) {
        $err = '<div class="fia-login-error">' . htmlspecialchars($_SESSION['fia_login_error']) . '</div>';
        unset($_SESSION['fia_login_error']);
    }
    return <<<HTML
<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap');
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{
  background:#f0f2f5;
  font-family:'Inter',system-ui,sans-serif;
  min-height:100vh;
  display:flex;align-items:center;justify-content:center;
  background-image:
    radial-gradient(circle at 20% 20%, rgba(220,38,38,.07) 0%, transparent 50%),
    radial-gradient(circle at 80% 80%, rgba(15,52,96,.08) 0%, transparent 50%);
}
.fia-login-wrap{width:100%;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px}
.fia-login-card{
  background:#fff;
  border-radius:16px;
  width:100%;max-width:400px;
  box-shadow:0 4px 6px rgba(0,0,0,.05),0 20px 60px rgba(0,0,0,.1);
  overflow:hidden;
}
/* ── Header band ── */
.fia-login-header{
  background:linear-gradient(135deg,#0f3460 0%,#1a5276 60%,#dc2626 100%);
  padding:32px 36px 28px;
  text-align:center;
  position:relative;
}
.fia-login-header::after{
  content:'';position:absolute;bottom:-1px;left:0;right:0;height:20px;
  background:#fff;border-radius:50% 50% 0 0 / 100% 100% 0 0;
}
/* ── Logo ── */
.fia-logo-wrap{display:flex;align-items:center;justify-content:center;gap:10px;margin-bottom:10px}
.fia-logo-icon{
  width:48px;height:48px;
  background:#fff;border-radius:10px;
  display:flex;align-items:center;justify-content:center;
  box-shadow:0 2px 8px rgba(0,0,0,.2);
  overflow:hidden;
}
/* Checkered flag SVG icon */
.fia-logo-icon svg{width:30px;height:30px}
.fia-logo-text{text-align:left}
.fia-logo-name{font-size:22px;font-weight:800;color:#fff;letter-spacing:-.5px;line-height:1}
.fia-logo-sub{font-size:10px;color:rgba(255,255,255,.7);font-weight:500;letter-spacing:1px;text-transform:uppercase}
.fia-login-tagline{font-size:12px;color:rgba(255,255,255,.75);margin-top:6px}
/* ── Body ── */
.fia-login-body{padding:28px 36px 32px}
.fia-login-error{
  background:#fef2f2;border:1px solid #fca5a5;color:#dc2626;
  border-radius:8px;padding:10px 14px;margin-bottom:18px;font-size:13px;
}
.fia-field{margin-bottom:18px}
.fia-field label{
  display:block;font-size:12px;color:#374151;margin-bottom:6px;
  font-weight:600;letter-spacing:.2px;
}
.fia-field input{
  display:block;width:100%;
  background:#f9fafb;border:1.5px solid #e5e7eb;color:#111;
  border-radius:8px;padding:11px 14px;font-size:14px;font-family:inherit;
  outline:none;transition:border-color .2s,box-shadow .2s;
}
.fia-field input:focus{border-color:#0f3460;box-shadow:0 0 0 3px rgba(15,52,96,.12)}
.fia-field input::placeholder{color:#9ca3af}
.fia-login-btn{
  display:block;width:100%;padding:13px;
  background:linear-gradient(135deg,#0f3460,#1a5276);
  color:#fff;border:none;border-radius:8px;cursor:pointer;
  font-size:15px;font-weight:700;font-family:inherit;
  letter-spacing:.3px;margin-top:4px;
  transition:opacity .15s,transform .1s;
  box-shadow:0 4px 14px rgba(15,52,96,.35);
}
.fia-login-btn:hover{opacity:.9;transform:translateY(-1px)}
.fia-login-btn:active{transform:translateY(0)}
.fia-roles-hint{
  text-align:center;font-size:11px;color:#9ca3af;
  margin-top:20px;padding-top:16px;border-top:1px solid #f3f4f6;
}
.fia-roles-hint span{
  display:inline-block;padding:2px 8px;border-radius:10px;
  background:#f3f4f6;color:#6b7280;font-weight:600;font-size:10px;
  margin:0 2px;text-transform:uppercase;letter-spacing:.5px;
}
</style>
<div class="fia-login-wrap">
  <div class="fia-login-card">
    <div class="fia-login-header">
      <div class="fia-logo-wrap">
        <div class="fia-logo-icon">
          <!-- Checkered flag icon -->
          <svg viewBox="0 0 30 30" fill="none" xmlns="http://www.w3.org/2000/svg">
            <rect width="30" height="30" fill="white"/>
            <!-- checkered pattern -->
            <rect x="0" y="0" width="8" height="8" fill="#111"/>
            <rect x="8" y="0" width="8" height="8" fill="#fff"/>
            <rect x="16" y="0" width="8" height="8" fill="#111"/>
            <rect x="0" y="8" width="8" height="8" fill="#fff"/>
            <rect x="8" y="8" width="8" height="8" fill="#111"/>
            <rect x="16" y="8" width="8" height="8" fill="#fff"/>
            <rect x="0" y="16" width="8" height="8" fill="#111"/>
            <rect x="8" y="16" width="8" height="8" fill="#fff"/>
            <rect x="16" y="16" width="8" height="8" fill="#111"/>
            <!-- red stripe at bottom -->
            <rect x="0" y="24" width="30" height="6" fill="#dc2626"/>
            <!-- pole -->
            <rect x="24" y="0" width="4" height="30" fill="#dc2626"/>
          </svg>
        </div>
        <div class="fia-logo-text">
          <div class="fia-logo-name">RallyHub</div>
          <div class="fia-logo-sub">Race Control</div>
        </div>
      </div>
      <div class="fia-login-tagline">FIA Regional Rally Compliance System</div>
    </div>
    <div class="fia-login-body">
      $err
      <form method="POST" action="">
        <input type="hidden" name="fia_action" value="login">
        <div class="fia-field">
          <label>Username</label>
          <input type="text" name="fia_username" placeholder="Enter your username" required autofocus>
        </div>
        <div class="fia-field">
          <label>Password</label>
          <input type="password" name="fia_password" placeholder="Enter your password" required>
        </div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
          <input type="checkbox" name="fia_remember" id="fia_remember" value="1"
            style="width:16px;height:16px;accent-color:#0f3460;cursor:pointer">
          <label for="fia_remember" style="font-size:13px;color:#374151;cursor:pointer;font-weight:500">
            Remember me for 30 days
          </label>
        </div>
        <button type="submit" class="fia-login-btn">Sign In to Race Control</button>
      </form>
      <div class="fia-roles-hint">
        Access levels &nbsp;
        <span>COC</span>
        <span>Admin</span>
        <span>Viewer</span>
      </div>
    </div>
  </div>
</div>
HTML;
}

// ─── One login for the whole system ──────────────────────────────────────────
// Main pages check $_SESSION['logged_in'] + $_SESSION['role'];
// Race Control (dashboard, FIA panel) checks $_SESSION['fia_user'].
// These helpers keep both in step, so signing in once (on login.php or the
// Race Control form) opens every page the role allows. COC counts as a full
// admin for page access.

/** Role used by the main pages for a Race Control (fia_users) role. */
function rh_main_role_for(string $fiaRole): string {
    return in_array($fiaRole, ['coc', 'admin'], true) ? $fiaRole : 'viewer';
}

/** Race Control role for a built-in account role. */
function rh_fia_role_for(string $mainRole): string {
    return in_array($mainRole, ['admin', 'coc'], true) ? $mainRole : 'viewer';
}

function rh_login_main(string $username, string $role, string $name): void {
    session_regenerate_id(true);
    $_SESSION['logged_in'] = true;
    $_SESSION['username']  = $username;
    $_SESSION['role']      = $role;
    $_SESSION['name']      = $name;
    unset($_SESSION['fia_user']);
    rh_sync_sessions();
}

function rh_login_fia(array $u): void {
    session_regenerate_id(true);
    $_SESSION['fia_user']  = $u;
    $_SESSION['logged_in'] = true;
    $_SESSION['username']  = $u['username'];
    $_SESSION['role']      = rh_main_role_for($u['role'] ?? '');
    $_SESSION['name']      = $u['full_name'] ?: $u['username'];
}

function rh_sync_sessions(): void {
    // Signed in on login.php → give them a Race Control identity too.
    if (!empty($_SESSION['logged_in']) && empty($_SESSION['fia_user'])) {
        $u = null;
        try {
            $st = fia_db()->prepare("SELECT id, username, full_name, role FROM fia_users WHERE username=? AND active=1");
            $st->execute([$_SESSION['username'] ?? '']);
            $u = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {}
        $_SESSION['fia_user'] = $u ?: [
            'id'        => null,
            'username'  => $_SESSION['username'] ?? '',
            'full_name' => $_SESSION['name'] ?? ($_SESSION['username'] ?? ''),
            'role'      => rh_fia_role_for($_SESSION['role'] ?? ''),
        ];
    }
    // Signed in on the Race Control form → open the main pages too.
    if (!empty($_SESSION['fia_user']) && empty($_SESSION['logged_in'])) {
        $u = $_SESSION['fia_user'];
        $_SESSION['logged_in'] = true;
        $_SESSION['username']  = $u['username'];
        $_SESSION['role']      = rh_main_role_for($u['role'] ?? '');
        $_SESSION['name']      = $u['full_name'] ?: $u['username'];
    }
}

/** Only allow redirects to pages on this site. */
function rh_safe_redirect(string $to): string {
    $to = trim($to);
    if ($to === '' || preg_match('#^[a-z][a-z0-9+.-]*:|^//|\\\\#i', $to)) return 'index.php';
    return ltrim($to, '/');
}

rh_sync_sessions();
