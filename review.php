<?php
// Own Beauty BD — review an order and get a reward coupon. Opened from the link in the review SMS:
// /review.php?o=OB-2001&k=<code made from the order number>. No login needed; the link only works for that order.
define('OB', 1);
require __DIR__ . '/lib.php';
ob_schema();
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$oid = (string)($_GET['o'] ?? ''); $sig = (string)($_GET['k'] ?? '');
$err = ''; $order = null; $doc = ''; $done = null; $cfg = ob_review_cfg();
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

if (!preg_match('/^[A-Za-z0-9-]{3,40}$/', $oid) || !hash_equals(ob_review_sig($oid), $sig)) $err = 'This review link is not right. Please open the link from your SMS again.';
else {
  $s = ob_pdo()->prepare("SELECT id, data FROM ob_docs WHERE col='orders' AND data LIKE ?"); $s->execute(['%"id":"' . $oid . '"%']);
  foreach ($s->fetchAll() as $r) foreach ((array)((json_decode($r['data'], true) ?: [])['list'] ?? []) as $o) if (($o['id'] ?? '') === $oid) { $order = $o; $doc = $r['id']; }
  if (!$order || !empty($order['deleted'])) $err = 'We could not find this order.';
  elseif (($order['status'] ?? '') !== 'Delivered') $err = 'You can review this order once it has been delivered. Thank you for your patience!';
  elseif (!empty($order['reviewed'])) $done = ['code' => (string)($order['reviewCoupon'] ?? ''), 'again' => true];
}

$items = [];
if ($order) foreach ((array)($order['items'] ?? []) as $i) {
  $pid = (string)($i['id'] ?? ''); if ($pid === '' || isset($items[$pid])) continue;
  $p = ob_get('products', $pid) ?? [];
  $img = (string)($p['img'] ?? ''); if ($img === '' || !preg_match('~^(https?:)?/~', $img)) $img = '/img/' . rawurlencode($pid) . '.webp';
  $items[$pid] = ['n' => (string)($i['n'] ?? ($p['n'] ?? $pid)), 'img' => $img];
}

if ($order && !$err && !$done && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (ob_rate_hit('review' . ob_ip(), 20, 3600)) $err = 'Too many tries. Please wait a while.';
  else {
    $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60) ?: (trim(explode(' ', trim((string)($order['name'] ?? '')))[0] ?? '') ?: 'Customer');
    $rev = []; $date = gmdate('Y-m-d', time() + 6 * 3600);
    foreach ($items as $pid => $it) {
      $r = (int)($_POST['r'][$pid] ?? 0); $t = mb_substr(trim((string)($_POST['t'][$pid] ?? '')), 0, 800);
      if ($r >= 1 && $r <= 5) $rev[$pid] = ['r' => $r, 't' => $t, 'name' => $name, 'date' => $date, 'verified' => true, 'order' => $oid];
    }
    if (!$rev) $err = 'Please give at least one product a star rating.';
    else {
      $pdo = ob_pdo(); $pdo->beginTransaction();
      try {
        // the order again, inside the transaction: a second click must not make a second coupon
        $cur = ob_get('orders', $doc) ?? []; $list = (array)($cur['list'] ?? []); $k = null;
        foreach ($list as $n => $o) if (($o['id'] ?? '') === $oid) $k = $n;
        if ($k === null) throw new RuntimeException('Order not found.');
        if (!empty($list[$k]['reviewed'])) { $done = ['code' => (string)($list[$k]['reviewCoupon'] ?? ''), 'again' => true]; $pdo->commit(); }
        else {
          ob_put('reviews', 'o_' . $oid, ['items' => $rev]);
          $code = '';
          if (!empty($cfg['on']) && ((float)$cfg['reward']['value'] > 0 || ($cfg['reward']['type'] ?? '') === 'ship')) {
            $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
            do { $code = 'OB'; for ($i = 0; $i < 6; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)]; } while (ob_get('coupons', $code) !== null);
            $rw = $cfg['reward'];
            ob_put('coupons', $code, ['type' => in_array($rw['type'], ['percent', 'flat', 'ship'], true) ? $rw['type'] : 'flat', 'value' => (float)$rw['value'], 'min' => (float)$rw['min'], 'active' => true, 'hidden' => true,
              'exp' => gmdate('Y-m-d', time() + 6 * 3600 + max(1, (int)$rw['days']) * 86400), 'phone' => preg_replace('/\D/', '', (string)($order['phone'] ?? '')), 'note' => 'Review reward: ' . mb_substr((string)($order['name'] ?? ''), 0, 40), 'by' => 'review', 'at' => time()]);
          }
          $list[$k]['reviewed'] = gmdate('Y-m-d\TH:i:s') . '.000Z'; $list[$k]['reviewCoupon'] = $code;
          $list[$k]['history'] = array_merge((array)($list[$k]['history'] ?? []), [['s' => 'Reviewed by the customer' . ($code ? " (coupon $code)" : ''), 'at' => $list[$k]['reviewed'], 'by' => 'customer']]);
          $cur['list'] = $list; ob_put('orders', $doc, $cur);
          $pdo->commit();
          $done = ['code' => $code, 'again' => false];
          if ($code !== '' && !empty($order['phone'])) {   // the code by SMS too, so it is not lost
            require_once __DIR__ . '/notify.php';
            $sc = ob_sms_cfg();
            if (!empty($sc['on'])) { session_write_close(); @ob_sms_send((string)$order['phone'], "Thank you for your review! Your Own Beauty BD code $code gives " . ob_reward_text($cfg['reward']) . " off your next order, till " . date('j M', strtotime('+' . max(1, (int)$cfg['reward']['days']) . ' days')) . ': ' . rtrim(SITE_URL, '/'), $sc, false, 'review', $oid); }
          }
        }
      } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('review.php: ' . $e->getMessage()); $err = 'Something went wrong. Please try again.'; }
    }
  }
}
$reward = ob_reward_text($cfg['reward']); $first = $order ? (trim(explode(' ', trim((string)($order['name'] ?? '')))[0] ?? '')) : '';
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Review your order · Own Beauty BD</title><link rel="icon" href="/logo.png">
<style>
*{box-sizing:border-box}body{font:16px/1.5 Poppins,system-ui,sans-serif;background:#FFF5F8;color:#2B1824;margin:0;padding:16px;display:grid;place-items:start center;min-height:100vh}
.b{background:#fff;padding:26px 22px;border-radius:22px;box-shadow:0 20px 40px -24px #A8235A88;max-width:560px;width:100%;margin:16px 0}
.logo{height:52px;display:block;margin:0 auto 6px}h1{margin:0 0 4px;font-size:22px;text-align:center}.s{margin:0 0 16px;text-align:center;color:#7A6571;font-size:14px}
.gift{background:#FFE8EF;color:#A8235A;border-radius:14px;padding:10px 14px;text-align:center;font-weight:600;margin-bottom:16px}
.it{border:1px solid #EEDFE6;border-radius:16px;padding:14px;margin-bottom:12px}.it .top{display:flex;gap:12px;align-items:center}.it img{width:56px;height:56px;object-fit:cover;border-radius:12px;background:#FFF5F8;flex:none}
.it b{font-size:14px;line-height:1.35}
.stars{display:flex;flex-direction:row-reverse;justify-content:flex-end;gap:4px;margin:10px 0 8px}.stars input{position:absolute;opacity:0;width:1px;height:1px}
.stars label{font-size:32px;line-height:1;color:#E5D3DB;cursor:pointer;padding:2px}.stars input:checked~label,.stars label:hover,.stars label:hover~label{color:#F5A524}
.stars input:focus-visible+label{outline:2px solid #E5436A;border-radius:6px}
textarea,input[type=text]{width:100%;padding:11px 12px;border:1.5px solid #EEDFE6;border-radius:12px;font:inherit;font-size:15px}textarea{min-height:70px;resize:vertical}
textarea:focus,input:focus{outline:2px solid #E5436A55;border-color:#E5436A}label.n{display:block;font-weight:600;font-size:14px;margin:6px 0 4px}
button{margin-top:8px;width:100%;padding:14px;border:0;border-radius:12px;background:#E5436A;color:#fff;font:inherit;font-weight:700;cursor:pointer}button:hover{background:#C42F62}
.err{color:#B42318;background:#FEF3F2;padding:10px 12px;border-radius:10px;font-size:14px}.code{font:700 28px/1.2 ui-monospace,monospace;letter-spacing:2px;background:#DDF4E7;color:#1E7A4A;border-radius:14px;padding:14px;text-align:center;margin:12px 0}
.btn{display:block;text-align:center;text-decoration:none;padding:13px;border-radius:12px;background:#E5436A;color:#fff;font-weight:700}p{font-size:14px;color:#5B4651}
</style></head><body><div class="b"><img class="logo" src="/logo.png" alt="Own Beauty BD">
<?php if ($done): ?>
  <h1>Thank you<?= $first ? ', ' . $h($first) : '' ?>! 💖</h1>
  <?php if ($done['code']): ?><p class="s"><?= $done['again'] ? 'You have already reviewed this order. Here is your code again:' : 'Your review helps other customers choose. Here is your gift:' ?></p>
  <div class="code"><?= $h($done['code']) ?></div><p style="text-align:center"><b><?= $h($reward) ?> off</b> your next order, for <?= (int)$cfg['reward']['days'] ?> days<?= (float)$cfg['reward']['min'] > 0 ? ' on orders over Tk ' . number_format((float)$cfg['reward']['min']) : '' ?>. Write it in the coupon box at checkout, with this mobile number.</p>
  <?php else: ?><p class="s">Your review is saved. Thank you!</p><?php endif; ?>
  <a class="btn" href="/">Shop now</a>
<?php elseif ($err && !$order || ($order && ($order['status'] ?? '') !== 'Delivered')): ?>
  <h1>Review your order</h1><p class="err"><?= $h($err) ?></p><a class="btn" href="/">Go to the shop</a>
<?php else: ?>
  <h1>How was your order?</h1><p class="s">Order <?= $h($oid) ?><?= $first ? ' · ' . $h($first) : '' ?></p>
  <?php if (!empty($cfg['on'])): ?><div class="gift">🎁 Review and get <?= $h($reward) ?> off your next order</div><?php endif; ?>
  <?php if ($err): ?><p class="err" role="alert"><?= $h($err) ?></p><?php endif; ?>
  <form method="post">
  <?php foreach ($items as $pid => $it): $fid = substr(md5($pid), 0, 8); ?>
    <div class="it"><div class="top"><img src="<?= $h($it['img']) ?>" alt="" onerror="this.style.visibility='hidden'"><b><?= $h($it['n']) ?></b></div>
      <div class="stars" role="radiogroup" aria-label="Stars for <?= $h($it['n']) ?>"><?php for ($s = 5; $s >= 1; $s--): ?><input type="radio" id="s<?= $fid . $s ?>" name="r[<?= $h($pid) ?>]" value="<?= $s ?>" <?= (int)($_POST['r'][$pid] ?? 0) === $s ? 'checked' : '' ?>><label for="s<?= $fid . $s ?>" title="<?= $s ?> star<?= $s > 1 ? 's' : '' ?>">★</label><?php endfor; ?></div>
      <textarea name="t[<?= $h($pid) ?>]" maxlength="800" placeholder="What did you like? How did it work for your skin? (optional)"><?= $h($_POST['t'][$pid] ?? '') ?></textarea></div>
  <?php endforeach; ?>
    <label class="n" for="nm">Your name, as shown with the review</label><input type="text" id="nm" name="name" maxlength="60" value="<?= $h($_POST['name'] ?? $first) ?>">
    <button>Post my review<?= !empty($cfg['on']) ? ' & get my code' : '' ?></button>
  </form>
<?php endif; ?>
</div></body></html>
