<?php
// Own Beauty — admin login / logout.
define('OB', 1);
require __DIR__ . '/lib.php';
ob_session();
if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: ./'); exit; }
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $_SESSION['tries'] = ($_SESSION['tries'] ?? 0) + 1;
  if ($_SESSION['tries'] > 8) { sleep(3); }
  $u = ob_meta_get('admin_user'); $h = ob_meta_get('admin_hash');
  if ($u && $h && hash_equals($u, (string)($_POST['user'] ?? '')) && password_verify((string)($_POST['pass'] ?? ''), $h)) {
    session_regenerate_id(true); $_SESSION['ob_admin'] = 1; $_SESSION['tries'] = 0;
    header('Location: ./#admin-dashboard'); exit;
  }
  sleep(1); $err = 'Wrong username or password.';
}
if (ob_is_admin()) { header('Location: ./#admin-dashboard'); exit; }
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Own Beauty admin login</title>
<style>body{font:16px/1.5 system-ui,sans-serif;background:#FFF5F8;color:#2B1824;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}form{background:#fff;padding:28px;border-radius:20px;box-shadow:0 20px 40px -24px #A8235A88;max-width:380px;width:100%}h1{margin:0 0 8px;font-size:24px;color:#A8235A}label{display:block;margin:12px 0 4px;font-weight:600}input{width:100%;box-sizing:border-box;padding:11px 12px;border:1.5px solid #EEDFE6;border-radius:10px;font:inherit}button{margin-top:18px;width:100%;padding:12px;border:0;border-radius:10px;background:#E5436A;color:#fff;font:inherit;font-weight:700;cursor:pointer}.err{color:#B42318;background:#FEF3F2;padding:10px;border-radius:10px}</style></head><body>
<form method="post"><h1>Own Beauty admin</h1><?php if ($err): ?><p class="err"><?= $err ?></p><?php endif; ?>
<label>Username</label><input name="user" required autocomplete="username"><label>Password</label><input name="pass" type="password" required autocomplete="current-password"><button type="submit">Log in</button></form></body></html>
