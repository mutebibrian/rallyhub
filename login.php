<?php
require_once __DIR__ . '/fia_auth.php'; // starts the session, gives fia_db() and the shared login helpers
// Built-in accounts: config/users.php (bcrypt hashes, set with `php tools/set_password.php <user>`).
// Until that file exists the old passwords below still work - set new ones before an FIA application.
$USERS = is_readable(__DIR__ . '/config/users.php') ? (require __DIR__ . '/config/users.php') : null;
if (!is_array($USERS)) {
    $USERS = ['admin'=>['password'=>'waltsrally2026','role'=>'admin','name'=>'Administrator'],'organiser'=>['password'=>'organiser2026','role'=>'organiser','name'=>'Event Organiser'],'marshal'=>['password'=>'marshal2026','role'=>'marshal','name'=>'TC Marshal']];
}
if(isset($_GET['logout'])){ $_SESSION=[]; session_destroy(); setcookie('fia_remember','',time()-3600,'/','',false,true); header('Location: login.php'); exit; }
$redirect = rh_safe_redirect($_GET['redirect'] ?? $_POST['redirect'] ?? '');
if(!empty($_SESSION['logged_in'])){header('Location: '.$redirect);exit;}
$error='';$username='';
if($_SERVER['REQUEST_METHOD']==='POST' && !isset($_POST['fia_action'])){
    $username=trim($_POST['username']??''); $password=$_POST['password']??'';
    $ok=false;
    // 1) Built-in accounts (admin / organiser / marshal)
    $u = $USERS[$username] ?? null;
    $match = $u && (isset($u['hash']) ? password_verify($password, $u['hash'])
                                      : (isset($u['password']) && hash_equals($u['password'], $password)));
    if($match){
        rh_login_main($username, $USERS[$username]['role'], $USERS[$username]['name']);
        $ok=true;
    }
    // 2) Race Control accounts (fia_users: COC, admin, viewer...)
    if(!$ok){
        try{
            $st=fia_db()->prepare("SELECT id, username, full_name, role, password_hash FROM fia_users WHERE username=? AND active=1");
            $st->execute([$username]);
            $u=$st->fetch(PDO::FETCH_ASSOC);
            // bcrypt; old MD5 hashes are accepted once and upgraded to bcrypt
            if($u && rh_pw_check_and_upgrade(fia_db(), 'fia_users', 'password_hash', $u['id'], $password, (string)$u['password_hash'])){
                unset($u['password_hash']); rh_login_fia($u); $ok=true;
            }
        }catch(Throwable $e){ /* fia_users missing: only built-in accounts work */ }
    }
    if($ok){ header('Location: '.$redirect); exit; }
    $error='Incorrect username or password.';
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Rally Hub - Sign In</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{min-height:100vh;background:#F0EDE6;display:flex;align-items:center;justify-content:center;font-family:Barlow,sans-serif;overflow:hidden;position:relative;}
body::before{content:'';position:fixed;inset:0;background-image:linear-gradient(rgba(217,131,30,0.04) 1px,transparent 1px),linear-gradient(90deg,rgba(217,131,30,0.04) 1px,transparent 1px);background-size:40px 40px;animation:gridMove 20s linear infinite;}
@keyframes gridMove{0%{transform:translateY(0)}100%{transform:translateY(40px)}}
body::after{content:'';position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);width:800px;height:800px;background:radial-gradient(circle,rgba(217,131,30,0.08) 0%,transparent 70%);pointer-events:none;}
.card{position:relative;z-index:10;width:100%;max-width:420px;padding:0 16px;}
.card-inner{background:rgba(255,255,255,0.97);border:1px solid rgba(217,131,30,0.2);border-radius:20px;padding:44px 40px 40px;backdrop-filter:blur(20px);box-shadow:0 0 0 1px rgba(255,255,255,0.03),0 24px 64px rgba(0,0,0,0.6),0 0 80px rgba(217,131,30,0.05);}
.brand{text-align:center;margin-bottom:32px;}
.brand-icon{width:64px;height:64px;border-radius:16px;background:linear-gradient(135deg,#D9831E,#b8691a);display:inline-flex;align-items:center;justify-content:center;font-size:1.8rem;margin-bottom:14px;box-shadow:0 8px 24px rgba(217,131,30,0.35);}
.brand-name{font-family:"Barlow Condensed",sans-serif;font-size:1.9rem;font-weight:900;text-transform:uppercase;letter-spacing:0.1em;color:#111318;line-height:1;margin-bottom:4px;}
.brand-sub{font-size:0.78rem;color:rgba(0,0,0,0.45);letter-spacing:0.06em;text-transform:uppercase;font-family:"Barlow Condensed",sans-serif;font-weight:600;}
.live-indicator{display:flex;align-items:center;justify-content:center;gap:6px;margin-bottom:22px;}
.live-dot{width:6px;height:6px;border-radius:50%;background:#1E9E5A;animation:blink 1.4s ease infinite;}
.live-dot:nth-child(2){animation-delay:0.2s;}.live-dot:nth-child(3){animation-delay:0.4s;}
@keyframes blink{0%,100%{opacity:0.3;transform:scale(0.8)}50%{opacity:1;transform:scale(1)}}
.live-text{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;letter-spacing:0.1em;color:#1E9E5A;}
.divider{display:flex;align-items:center;gap:12px;margin-bottom:24px;}
.divider-line{flex:1;height:1px;background:rgba(0,0,0,0.08);}
.divider-text{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.7rem;letter-spacing:0.1em;color:rgba(0,0,0,0.3);}
.form-group{margin-bottom:16px;}
.form-label{display:block;font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:0.08em;font-size:0.72rem;color:rgba(0,0,0,0.5);margin-bottom:8px;}
.input-wrap{position:relative;}
.input-icon{position:absolute;left:14px;top:50%;transform:translateY(-50%);color:rgba(0,0,0,0.3);font-size:0.85rem;pointer-events:none;}
.form-input{width:100%;background:rgba(0,0,0,0.03);border:1px solid rgba(0,0,0,0.1);border-radius:10px;padding:13px 14px 13px 40px;font-family:Barlow,sans-serif;font-size:0.95rem;color:#111318;outline:none;transition:all 0.2s;}
.form-input::placeholder{color:rgba(0,0,0,0.3);}
.form-input:focus{border-color:rgba(217,131,30,0.6);background:rgba(217,131,30,0.06);box-shadow:0 0 0 3px rgba(217,131,30,0.1);}
.pw-toggle{position:absolute;right:14px;top:50%;transform:translateY(-50%);background:none;border:none;color:rgba(0,0,0,0.3);cursor:pointer;font-size:0.85rem;padding:4px;}
.pw-toggle:hover{color:rgba(0,0,0,0.6);}
.error-box{background:rgba(215,38,61,0.1);border:1px solid rgba(215,38,61,0.3);border-radius:10px;padding:12px 14px;margin-bottom:20px;display:flex;align-items:center;gap:10px;color:#ff6b7a;font-size:0.85rem;animation:shake 0.4s ease;}
@keyframes shake{0%,100%{transform:translateX(0)}25%{transform:translateX(-6px)}75%{transform:translateX(6px)}}
.btn-signin{width:100%;background:linear-gradient(135deg,#D9831E,#b8691a);color:#fff;border:none;border-radius:10px;padding:14px;font-family:"Barlow Condensed",sans-serif;font-weight:900;text-transform:uppercase;letter-spacing:0.08em;font-size:1rem;cursor:pointer;margin-top:8px;transition:all 0.2s;display:flex;align-items:center;justify-content:center;gap:10px;box-shadow:0 4px 16px rgba(217,131,30,0.3);}
.btn-signin:hover{transform:translateY(-1px);box-shadow:0 8px 24px rgba(217,131,30,0.4);}
.roles-hint{margin-top:28px;padding-top:20px;border-top:1px solid rgba(0,0,0,0.07);}
.roles-label{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.68rem;letter-spacing:0.1em;color:rgba(0,0,0,0.35);margin-bottom:10px;text-align:center;}
.roles-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;}
.role-pill{background:rgba(0,0,0,0.03);border:1px solid rgba(0,0,0,0.08);border-radius:8px;padding:8px 6px;text-align:center;cursor:pointer;transition:all 0.15s;}
.role-pill:hover{background:rgba(217,131,30,0.08);border-color:rgba(217,131,30,0.2);}
.role-pill-icon{font-size:1.1rem;display:block;margin-bottom:4px;}
.role-pill-name{font-family:"Barlow Condensed",sans-serif;font-weight:700;text-transform:uppercase;font-size:0.62rem;color:rgba(0,0,0,0.45);display:block;}
.footer{text-align:center;margin-top:24px;font-size:0.72rem;color:rgba(0,0,0,0.3);font-family:"Barlow Condensed",sans-serif;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;}
.flag-left,.flag-right{position:fixed;font-size:6rem;opacity:0.03;pointer-events:none;animation:float 8s ease-in-out infinite;}
.flag-left{bottom:10%;left:5%;}.flag-right{top:10%;right:5%;animation-delay:4s;}
@keyframes float{0%,100%{transform:translateY(0) rotate(-5deg)}50%{transform:translateY(-20px) rotate(5deg)}}
@media(max-width:480px){.card-inner{padding:32px 22px 28px;}}
</style>
</head>
<body>
<div class="flag-left">&#x1F3C1;</div>
<div class="flag-right">&#x1F6A9;</div>
<div class="card">
<div class="card-inner">
<div class="brand">
<img src="uploads/rallyhublogo.png" alt="Rally Hub" style="height:72px;width:auto;display:block;margin:0 auto 6px;">
<div class="brand-sub">Uganda National Rally Championship</div>
</div>
<div class="live-indicator">
<div class="live-dot"></div><div class="live-dot"></div><div class="live-dot"></div>
<span class="live-text">Tracking System Online</span>
</div>
<div class="divider"><div class="divider-line"></div><div class="divider-text">Sign In</div><div class="divider-line"></div></div>
<?php if(($_GET['reason']??'')==='timeout'): ?>
<div class="error-box" style="background:rgba(217,131,30,0.1);border-color:rgba(217,131,30,0.4);color:#D9831E;">
<i class="fas fa-clock"></i> Session expired after 30 minutes of inactivity. Please log in again.
</div>
<?php endif; ?>
<?php if($error): ?>
<div class="error-box"><i class="fas fa-circle-exclamation"></i><?=htmlspecialchars($error)?></div>
<?php endif; ?>
<form method="POST">
<input type="hidden" name="redirect" value="<?=htmlspecialchars($redirect)?>">
<div class="form-group">
<label class="form-label">Username</label>
<div class="input-wrap">
<input type="text" name="username" class="form-input" placeholder="Enter your username" value="<?=htmlspecialchars($username)?>" autofocus required>
<i class="fas fa-user input-icon"></i>
</div>
</div>
<div class="form-group">
<label class="form-label">Password</label>
<div class="input-wrap">
<input type="password" name="password" id="pwInput" class="form-input" placeholder="Enter your password" required>
<i class="fas fa-lock input-icon"></i>
<button type="button" class="pw-toggle" onclick="var i=document.getElementById('pwInput');var ic=document.getElementById('pwIcon');i.type=i.type==='password'?'text':'password';ic.className=i.type==='password'?'fas fa-eye':'fas fa-eye-slash';">
<i class="fas fa-eye" id="pwIcon"></i>
</button>
</div>
</div>
<button type="submit" class="btn-signin"><i class="fas fa-arrow-right-to-bracket"></i> Sign In to Rally Hub</button>
</form>
<div class="roles-hint">
<div class="roles-label">Sign in as</div>
<div class="roles-grid">
<div class="role-pill" onclick="document.querySelector('[name=username]').value='admin';document.getElementById('pwInput').value='';document.getElementById('pwInput').focus();">
<span class="role-pill-icon">&#x1F451;</span><span class="role-pill-name">Admin</span>
</div>
<div class="role-pill" onclick="document.querySelector('[name=username]').value='organiser';document.getElementById('pwInput').value='';document.getElementById('pwInput').focus();">
<span class="role-pill-icon">&#x1F4CB;</span><span class="role-pill-name">Organiser</span>
</div>
<div class="role-pill" onclick="document.querySelector('[name=username]').value='marshal';document.getElementById('pwInput').value='';document.getElementById('pwInput').focus();">
<span class="role-pill-icon">&#x1F6A6;</span><span class="role-pill-name">Marshal</span>
</div>
</div>
</div>
</div>
<div class="footer">Rally Hub &copy; <?=date('Y')?> &middot; Powered by Intellectitech &middot; Uganda NRC</div>
</div>
</body>
</html>