<?php
// Own Beauty BD — admin login / logout.
define('OB', 1);
require __DIR__ . '/lib.php';
ob_schema();
ob_session();
$obInv = (bool)preg_match('/^inventory\./i', (string)($_SERVER['HTTP_HOST'] ?? ''));   // inventory.ownbeauty.com.bd
if (isset($_GET['logout'])) { ob_sign_out(); header('Location: ' . ($obInv ? 'login.php' : './')); exit; }
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (ob_rate_hit('adminlogin' . ob_ip(), 10, 900)) { $err = 'Too many tries. Please wait 15 minutes.'; }
  else {
    $id = trim((string)($_POST['user'] ?? '')); $pw = (string)($_POST['pass'] ?? '');
    $u = ob_user_by('email', strtolower($id)) ?: ob_user_by('username', $id);
    if ($u && ob_is_staff($u) && $u['active'] && password_verify($pw, $u['pass'])) { ob_sign_in($u); header('Location: ' . ($obInv ? './admin/inventory' : './#admin-dashboard')); exit; }
    sleep(1); $err = 'Wrong email or password.';
  }
}
if (ob_is_admin()) { header('Location: ' . ($obInv ? './admin/inventory' : './#admin-dashboard')); exit; }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Own Beauty BD admin login</title>
<style>body{font:16px/1.5 Poppins,system-ui,sans-serif;background:#FFF5F8;color:#2B1824;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}form{background:#fff;padding:30px;border-radius:22px;box-shadow:0 20px 40px -24px #A8235A88;max-width:390px;width:100%}img{height:56px;display:block;margin:0 auto 6px}h1{margin:0 0 4px;font-size:22px;text-align:center}p.s{margin:0 0 14px;text-align:center;color:#7A6571;font-size:14px}label{display:block;margin:12px 0 4px;font-weight:600;font-size:14px}input{width:100%;box-sizing:border-box;padding:12px;border:1.5px solid #EEDFE6;border-radius:12px;font:inherit}input:focus{outline:2px solid #E5436A55;border-color:#E5436A}button{margin-top:18px;width:100%;padding:13px;border:0;border-radius:12px;background:#E5436A;color:#fff;font:inherit;font-weight:700;cursor:pointer;transition:background .2s}button:hover{background:#C42F62}.err{color:#B42318;background:#FEF3F2;padding:10px;border-radius:10px;font-size:14px}.l{display:flex;justify-content:space-between;margin-top:14px;font-size:14px}a{color:#A8235A}</style></head><body>
<form method="post"><img src="logo.png" alt="Own Beauty BD"><h1>Admin login</h1><p class="s">For the shop owner and staff</p><?php if ($err): ?><p class="err"><?= htmlspecialchars($err) ?></p><?php endif; ?>
<label for="u">Email</label><input id="u" name="user" required autocomplete="username" value="<?= htmlspecialchars($_POST['user'] ?? '') ?>"><label for="p">Password</label><input id="p" name="pass" type="password" required autocomplete="current-password"><button type="submit">Log in</button>
<div class="l"><a href="reset.php">Forgot password?</a><a href="./">← Back to shop</a></div></form></body></html>
