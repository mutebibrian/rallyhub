<?php
require_once __DIR__ . '/config/database.php';

$token = 'RallyHub2026!';
session_start();
$auth = ($_GET['token'] ?? '') === $token || ($_SESSION['rhl_admin'] ?? false)
     || (!empty($_SESSION['logged_in']) && in_array($_SESSION['role'] ?? '', ['admin', 'coc'], true));

if ($_POST['action'] ?? '' === 'login') {
    if (($_POST['token'] ?? '') === $token) {
        $_SESSION['rhl_admin'] = true;
        header('Location: ?'); exit;
    }
}

if (!$auth) {
?><!DOCTYPE html><html><head><title>Marshal Admin — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{font-family:Arial,sans-serif;background:#1a1a2e;color:#fff;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}
form{background:#16213e;padding:30px;border-radius:10px;width:300px}
h2{margin:0 0 20px;text-align:center;color:#e10600}
input{width:100%;padding:10px;margin-bottom:15px;border:1px solid #333;border-radius:5px;background:#0f3460;color:#fff;box-sizing:border-box}
button{width:100%;padding:10px;background:#e10600;color:#fff;border:none;border-radius:5px;cursor:pointer;font-weight:bold}
</style></head><body>
<form method="post">
<h2>🏁 Marshal Admin</h2>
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
            $pdo->prepare("INSERT INTO rhl_marshal_users (name, username, password_md5, role, checkpoint_type) VALUES (?, ?, MD5(?), 'marshal', ?)")
                ->execute([$name, $username, $password, $cp]);
            $msg = "<div class='success'>✅ Marshal <strong>$name</strong> added. Username: <strong>$username</strong>, Password: <strong>$password</strong></div>";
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
<!DOCTYPE html><html><head><title>Marshal Management — Rally Hub</title><link rel="icon" type="image/png" href="favicon.png">
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
*{box-sizing:border-box}
body{font-family:Arial,sans-serif;background:#1a1a2e;color:#fff;margin:0;padding:16px}
h1{color:#e10600;margin:0 0 20px;font-size:1.4rem}
.card{background:#16213e;border-radius:10px;padding:20px;margin-bottom:20px}
h2{color:#aaa;font-size:1rem;margin:0 0 15px;text-transform:uppercase;letter-spacing:1px}
.form-row{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:10px}
input,select{padding:9px 12px;border:1px solid #333;border-radius:5px;background:#0f3460;color:#fff;flex:1;min-width:140px}
.btn{padding:9px 18px;border:none;border-radius:5px;cursor:pointer;font-weight:bold;font-size:.85rem}
.btn-add{background:#e10600;color:#fff}
.btn-toggle{background:#0f3460;color:#aaa;padding:5px 10px;font-size:.75rem}
.btn-del{background:#333;color:#e10600;padding:5px 10px;font-size:.75rem}
table{width:100%;border-collapse:collapse}
th{text-align:left;padding:8px 10px;font-size:.75rem;text-transform:uppercase;color:#aaa;border-bottom:1px solid #333}
td{padding:8px 10px;border-bottom:1px solid #1a1a2e;font-size:.85rem}
.badge{display:inline-block;padding:2px 8px;border-radius:3px;font-size:.7rem;font-weight:bold}
.active{background:#1a4a1a;color:#4caf50}
.inactive{background:#4a1a1a;color:#f44336}
.start-badge{background:#1a3a4a;color:#4fc3f7}
.finish-badge{background:#3a1a4a;color:#ce93d8}
.admin-badge{background:#4a3a1a;color:#ffb74d}
.success{background:#1a4a1a;color:#4caf50;padding:10px;border-radius:5px;margin-bottom:15px}
.error{background:#4a1a1a;color:#f44336;padding:10px;border-radius:5px;margin-bottom:15px}
</style></head><body>
<h1>🏁 Marshal Management</h1>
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
</table></div></body></html>
