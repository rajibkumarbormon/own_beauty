<?php
// Own Beauty BD — "forgot password" for admins and customers (by email).
define('OB', 1);
require __DIR__ . '/lib.php';
ob_schema();
$tok = (string)($_GET['t'] ?? ''); $msg = ''; $err = ''; $done = false; $row = null;
if ($tok !== '' && preg_match('/^[a-f0-9]{48}$/', $tok)) {
  $s = ob_pdo()->prepare('SELECT * FROM ob_users WHERE reset_hash=? AND reset_exp>?'); $s->execute([hash('sha256', $tok), time()]); $row = $s->fetch() ?: null;
  if (!$row) $err = 'This link is not valid any more. Please ask for a new one.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if ($row) {
    $p = (string)($_POST['p1'] ?? '');
    $min = ob_is_staff($row) ? 10 : 6;
    if (strlen($p) < $min) $err = "Password needs at least $min characters.";
    elseif ($p !== ($_POST['p2'] ?? '')) $err = 'The two passwords are not the same.';
    else { ob_set_password((int)$row['id'], $p); $done = true; }
  } elseif (!ob_rate_hit('forgot' . ob_ip(), 5, 3600)) {
    $id = trim((string)($_POST['id'] ?? ''));
    $u = ($ph = ob_norm_phone($id)) ? ob_user_by('phone', $ph) : ob_user_by('email', strtolower($id));
    if ($u && $u['email'] && $u['active']) ob_send_reset($u);
    $msg = 'If that account has an email address, we have sent it a reset link. Check your inbox and spam folder. The link works for 1 hour.';
  } else $err = 'Too many tries. Please wait a while.';
}
$back = $row && ob_is_staff($row) ? 'login.php' : './#account';
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Reset password · Own Beauty BD</title>
<style>body{font:16px/1.5 Poppins,system-ui,sans-serif;background:#FFF5F8;color:#2B1824;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}.b{background:#fff;padding:30px;border-radius:22px;box-shadow:0 20px 40px -24px #A8235A88;max-width:400px;width:100%}img{height:56px;display:block;margin:0 auto 6px}h1{margin:0 0 6px;font-size:22px;text-align:center}p{font-size:14px;color:#5B4651}label{display:block;margin:12px 0 4px;font-weight:600;font-size:14px}input{width:100%;box-sizing:border-box;padding:12px;border:1.5px solid #EEDFE6;border-radius:12px;font:inherit}button,.btn{display:block;text-align:center;text-decoration:none;margin-top:18px;width:100%;box-sizing:border-box;padding:13px;border:0;border-radius:12px;background:#E5436A;color:#fff;font:inherit;font-weight:700;cursor:pointer}button:hover,.btn:hover{background:#C42F62}.err{color:#B42318;background:#FEF3F2;padding:10px;border-radius:10px}.ok{color:#1E7A4A;background:#DDF4E7;padding:10px;border-radius:10px}a{color:#A8235A}</style></head><body><div class="b"><img src="logo.png" alt="Own Beauty BD">
<?php if ($done): ?><h1>Password changed</h1><p class="ok">You can now log in with your new password.</p><a class="btn" href="<?= $back ?>">Log in</a>
<?php elseif ($row): ?><h1>Choose a new password</h1><?php if ($err): ?><p class="err"><?= htmlspecialchars($err) ?></p><?php endif; ?>
<form method="post"><label>New password</label><input name="p1" type="password" required autocomplete="new-password"><label>Type it again</label><input name="p2" type="password" required autocomplete="new-password"><button>Save new password</button></form>
<?php else: ?><h1>Forgot your password?</h1><?php if ($err): ?><p class="err"><?= htmlspecialchars($err) ?></p><?php endif; ?><?php if ($msg): ?><p class="ok"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
<form method="post"><p>Write the email address or mobile number of your account. We'll email you a link to choose a new password.</p><label>Email or mobile number</label><input name="id" required><button>Send reset link</button></form>
<p style="margin-top:16px">No email on your account? Message us on WhatsApp and we'll help you reset it.</p><p><a href="./#account">← Back to the shop</a></p>
<?php endif; ?></div></body></html>
