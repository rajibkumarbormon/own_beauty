<?php
// Own Beauty BD — one-time setup. Delete this file after setup.
define('OB', 1);
if (!is_file(__DIR__ . '/config.php')) { echo '<p style="font:16px sans-serif;padding:30px">First rename <b>config.sample.php</b> to <b>config.php</b> and fill in your database details.</p>'; exit; }
require __DIR__ . '/lib.php';
$msg = ''; $err = '';
try { ob_create_tables(); } catch (Throwable $e) { $err = 'Could not connect to the database. Check the details in config.php. (' . htmlspecialchars($e->getMessage()) . ')'; }
$installed = !$err && ob_meta_get('admin_hash') !== null;
if (!$err && !$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
  $u = trim($_POST['user'] ?? ''); $p = $_POST['pass'] ?? '';
  if (!preg_match('/^[A-Za-z0-9_.@-]{3,40}$/', $u)) $err = 'Choose a username of 3–40 letters or numbers.';
  elseif (strlen($p) < 10) $err = 'Choose a password of at least 10 characters.';
  elseif ($p !== ($_POST['pass2'] ?? '')) $err = 'The two passwords are not the same.';
  else {
    $n = 0;
    foreach (glob(__DIR__ . '/seed/*/*.json') as $f) {
      $col = basename(dirname($f)); $id = basename($f, '.json');
      $d = json_decode(file_get_contents($f), true);
      if (is_array($d) && ob_get($col, $id) === null) { ob_put($col, $id, $d); $n++; }
    }
    ob_meta_set('admin_user', $u);
    ob_meta_set('admin_hash', password_hash($p, PASSWORD_DEFAULT));
    $installed = true;
    $msg = "Done! Your products, settings and coupons ($n items) were added to your store.";
  }
}
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Own Beauty BD setup</title>
<style>body{font:16px/1.5 system-ui,sans-serif;background:#FFF5F8;color:#2B1824;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}form,.box{background:#fff;padding:28px;border-radius:20px;box-shadow:0 20px 40px -24px #A8235A88;max-width:420px;width:100%}h1{margin:0 0 8px;font-size:24px;color:#A8235A}label{display:block;margin:12px 0 4px;font-weight:600}input{width:100%;box-sizing:border-box;padding:11px 12px;border:1.5px solid #EEDFE6;border-radius:10px;font:inherit}button,a.b{display:inline-block;margin-top:18px;padding:12px 20px;border:0;border-radius:10px;background:#E5436A;color:#fff;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}.err{color:#B42318;background:#FEF3F2;padding:10px;border-radius:10px}.ok{color:#1E7A4A;background:#DDF4E7;padding:10px;border-radius:10px}</style></head><body>
<?php if ($installed): ?>
<div class="box"><h1>Own Beauty BD is ready</h1><?php if ($msg): ?><p class="ok"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
<p><b>Important:</b> now delete <b>install.php</b> from File Manager.</p><p>Log in to the admin here:</p><a class="b" href="login.php">Go to admin login</a></div>
<?php else: ?>
<form method="post"><h1>Set up Own Beauty BD</h1><p>Create the admin login you will use to manage the shop.</p>
<?php if ($err): ?><p class="err"><?= $err ?></p><?php endif; ?>
<label>Admin username</label><input name="user" required value="<?= htmlspecialchars($_POST['user'] ?? 'admin') ?>">
<label>Admin password (at least 10 characters)</label><input name="pass" type="password" required minlength="10">
<label>Type the password again</label><input name="pass2" type="password" required minlength="10">
<button type="submit">Set up my store</button></form>
<?php endif; ?></body></html>
