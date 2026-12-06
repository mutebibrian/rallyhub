<?php
require_once __DIR__ . '/config/database.php';

require_once __DIR__ . '/rh_secrets.php';
$token = (string)rh_secret('admin_password');   // from config/secrets.php
session_start();
$auth = hash_equals($token, (string)($_GET['token'] ?? '')) || ($_SESSION['rhl_admin'] ?? false)
     || (!empty($_SESSION['logged_in']) && in_array($_SESSION['role'] ?? '', ['admin', 'coc'], true));

if ($_POST['action'] ?? '' === 'login') {
    if (hash_equals($token, (string)($_POST['token'] ?? ''))) {
        $_SESSION['rhl_admin'] = true;
        header('Location: ?'); exit;
    }
}

if (!$auth) {
?><!DOCTYPE html><html><head><title>Marshal Admin — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
body{font-family:'Barlow',system-ui,sans-serif;background:#F0EDE6;color:#1A1D23;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
form{background:#fff;padding:32px;border-radius:14px;width:320px;border:1px solid rgba(0,0,0,.08);box-shadow:0 10px 30px rgba(0,0,0,.08);text-align:center}
form img{height:56px;width:auto;margin-bottom:8px}
h2{margin:0 0 20px;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#111318}
input{width:100%;padding:11px;margin-bottom:15px;border:1px solid rgba(0,0,0,.15);border-radius:8px;background:#fff;color:#1A1D23;box-sizing:border-box;font-size:.95rem}
input:focus{outline:none;border-color:#D9831E;box-shadow:0 0 0 3px #FEF3E2}
button{width:100%;padding:11px;background:#D9831E;color:#fff;border:none;border-radius:8px;cursor:pointer;font-family:'Barlow Condensed',sans-serif;font-weight:800;letter-spacing:.06em;text-transform:uppercase;font-size:1rem}
button:hover{background:#b8691a}
</style></head><body>
<form method="post">
<img src="uploads/rallyhublogo.png" alt="Rally Hub"><h2>Marshal Admin</h2>
<input type="hidden" name="action" value="login">
<input type="password" name="token" placeholder="Admin password">
<button type="submit">Login</button>
</form></body></html><?php exit; }

$msg = '';
if ($_POST['action'] ?? '' === 'add') {
    $name = trim($_POST['name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $cp = $_POST['checkpoint_type'] ?? 'flying_finish';
    if ($name && $username && $password) {
        try {
            require_once __DIR__ . '/rh_passwords.php';
            rh_pw_widen($pdo, 'rhl_marshal_users', 'password_md5');
            $pdo->prepare("INSERT INTO rhl_marshal_users (name, username, password_md5, role, checkpoint_type) VALUES (?, ?, ?, 'marshal', ?)")
                ->execute([$name, $username, rh_pw_hash($password), $cp]);
            $msg = "<div class='success'>✅ Marshal <strong>" . htmlspecialchars($name) . "</strong> added. Username: <strong>" . htmlspecialchars($username) . "</strong>. Give them the password you entered.</div>";
        } catch (Exception $e) {
            $msg = "<div class='error'>❌ Error: " . htmlspecialchars($e->getMessage()) . "</div>";
        }
    } else {
        $msg = "<div class='error'>❌ All fields are required.</div>";
    }
}

if ($_POST['action'] ?? '' === 'toggle') {
    $id = intval($_POST['id'] ?? 0);
    $pdo->prepare("UPDATE rhl_marshal_users SET is_active = !is_active WHERE id=?")->execute([$id]);
    header('Location: ?'); exit;
}

if ($_POST['action'] ?? '' === 'delete') {
    $id = intval($_POST['id'] ?? 0);
    if ($id > 1) {
        $pdo->prepare("DELETE FROM rhl_marshal_users WHERE id=?")->execute([$id]);
    }
    header('Location: ?'); exit;
}

$marshals = $pdo->query("SELECT * FROM rhl_marshal_users ORDER BY role DESC, name")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html><html><head><title>Marshal Management — Rally Hub</title><link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png?v=2"><link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png?v=2"><link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png?v=2"><link rel="manifest" href="/site.webmanifest?v=2">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;700;800;900&family=Barlow:wght@400;500;600&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{font-family:'Barlow',system-ui,sans-serif;background:#F0EDE6;color:#1A1D23;margin:0}
.rh-page{max-width:1100px;margin:0 auto;padding:24px 16px 60px}
h1{font-family:'Barlow Condensed',sans-serif;font-weight:900;font-size:1.8rem;letter-spacing:.04em;text-transform:uppercase;color:#111318;margin:0 0 20px}
.card{background:#fff;border:1px solid rgba(0,0,0,.08);border-radius:12px;padding:20px;margin-bottom:20px;box-shadow:0 1px 8px rgba(0,0,0,.04)}
h2{font-family:'Barlow Condensed',sans-serif;color:#D9831E;font-size:1rem;font-weight:700;margin:0 0 15px;text-transform:uppercase;letter-spacing:.08em}
.form-row{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:10px}
input,select{padding:10px 12px;border:1px solid rgba(0,0,0,.15);border-radius:8px;background:#fff;color:#1A1D23;flex:1;min-width:140px;font-size:.9rem;font-family:inherit}
input:focus,select:focus{outline:none;border-color:#D9831E;box-shadow:0 0 0 3px #FEF3E2}
.btn{padding:10px 18px;border:none;border-radius:8px;cursor:pointer;font-family:'Barlow Condensed',sans-serif;font-weight:700;letter-spacing:.05em;text-transform:uppercase;font-size:.85rem}
.btn-add{background:#D9831E;color:#fff}
.btn-add:hover{background:#b8691a}
.btn-toggle{background:#F3F4F6;color:#374151;padding:6px 10px;font-size:.75rem;border:1px solid rgba(0,0,0,.08)}
.btn-del{background:#FDECEA;color:#D7263D;padding:6px 10px;font-size:.75rem}
table{width:100%;border-collapse:collapse}
th{text-align:left;padding:10px;font-family:'Barlow Condensed',sans-serif;font-size:.78rem;letter-spacing:.06em;text-transform:uppercase;color:#6B7280;background:#F7F4EF;border-bottom:1px solid rgba(0,0,0,.08)}
td{padding:10px;border-bottom:1px solid rgba(0,0,0,.06);font-size:.9rem}
.badge{display:inline-block;padding:3px 9px;border-radius:20px;font-size:.72rem;font-weight:700}
.active{background:#E8F5EE;color:#1E9E5A}
.inactive{background:#FDECEA;color:#D7263D}
.start-badge{background:#E3F2FD;color:#1565C0}
.finish-badge{background:#F3E5F5;color:#7B1FA2}
.admin-badge{background:#FEF3E2;color:#B8691A}
.success{background:#E8F5EE;color:#1E9E5A;padding:10px;border-radius:8px;margin-bottom:15px}
.error{background:#FDECEA;color:#D7263D;padding:10px;border-radius:8px;margin-bottom:15px}
</style></head><body>
<?php $rh_title = 'Marshal Management'; include __DIR__ . '/rh_topbar.php'; ?>
<div class="rh-page">
<h1>Marshal Management</h1>
<div class="card"><h2>Add Marshal</h2><?= $msg ?>
<form method="post"><input type="hidden" name="action" value="add">
<div class="form-row">
<input type="text" name="name" placeholder="Full Name" required>
<input type="text" name="username" placeholder="Username" required>
<input type="text" name="password" placeholder="Password" required>
<select name="checkpoint_type"><option value="start">Start Marshal</option><option value="flying_finish">Finish Marshal</option></select>
<button type="submit" class="btn btn-add">+ Add</button>
</div></form></div>
<div class="card"><h2>Registered Users (<?= count($marshals) ?>)</h2>
<table><tr><th>Name</th><th>Username</th><th>Role</th><th>Checkpoint</th><th>Status</th><th>Actions</th></tr>
<?php foreach ($marshals as $m): ?>
<tr><td><?= htmlspecialchars($m['name']) ?></td><td><?= htmlspecialchars($m['username']) ?></td>
<td><span class="badge <?= $m['role']==='admin'?'admin-badge':'' ?>"><?= $m['role'] ?></span></td>
<td><span class="badge <?= $m['checkpoint_type']==='start'?'start-badge':'finish-badge' ?>"><?= $m['checkpoint_type'] ?></span></td>
<td><span class="badge <?= $m['is_active']?'active':'inactive' ?>"><?= $m['is_active']?'Active':'Inactive' ?></span></td>
<td>
<form method="post" style="display:inline"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $m['id'] ?>"><button class="btn btn-toggle"><?= $m['is_active']?'Deactivate':'Activate' ?></button></form>
<?php if ($m['id'] > 1): ?>
<form method="post" style="display:inline" onsubmit="return confirm('Delete <?= htmlspecialchars($m['name']) ?>?')"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $m['id'] ?>"><button class="btn btn-del">Delete</button></form>
<?php endif; ?>
</td></tr>
<?php endforeach; ?>
</table></div></div></body></html>
