<?php
// Own Beauty Inventory: the shop's orders, and re-order reminders (when a customer's product is about to finish).
// Do not open this file in the browser.
if (!defined('INV')) { http_response_code(404); exit; }

// ---------------- orders (the shop keeps them per customer: ob_docs col "orders", id = customer, data.list = orders) ----------------
const INV_COUNTED = ['Confirmed', 'Shipped', 'Delivered'];   // the shop takes the goods out of stock from "Confirmed" on

function inv_ms(string $iso): int { $t = strtotime($iso); return $t ? $t * 1000 : 0; }
function inv_phone(string $p): string {
  $d = preg_replace('/\D/', '', $p); if (str_starts_with($d, '880')) $d = substr($d, 2); if (strlen($d) === 10 && $d[0] === '1') $d = '0' . $d;
  return preg_match('/^01[3-9]\d{8}$/', $d) ? $d : '';
}
/** When an order was delivered (its last "Delivered" step), in ms. */
function inv_delivered_at(array $o): int {
  $t = 0; foreach ((array)($o['history'] ?? []) as $h) if (($h['s'] ?? '') === 'Delivered') $t = inv_ms((string)($h['at'] ?? ''));
  return $t ?: inv_ms((string)($o['edited'] ?? $o['date'] ?? ''));
}
/** Every order of every customer, newest first. */
function inv_orders(bool $withTrash = false): array {
  $out = [];
  foreach (inv_docs('orders') as $doc => $d) foreach ((array)($d['list'] ?? []) as $o) {
    if (!is_array($o) || empty($o['id']) || (!$withTrash && !empty($o['deleted']))) continue;
    $o['_doc'] = (string)$doc; $o['status'] = (string)($o['status'] ?? 'Pending'); $out[] = $o;
  }
  usort($out, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')));
  return $out;
}

/** The shop's own SMS sender and order messages (Admin → SMS in the shop). False when the shop's files are not found. */
function inv_shop_lib(): bool {
  if (function_exists('ob_sms_send')) return true;
  if (SHOP_DIR === '' || !is_file(SHOP_DIR . '/lib.php') || !is_file(SHOP_DIR . '/notify.php') || function_exists('ob_meta_get')) return false;
  if (!defined('OB')) define('OB', 1);
  $lvl = error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);   // the shop's lib reads config.php again: "already defined" warnings are expected
  require_once SHOP_DIR . '/lib.php'; require_once SHOP_DIR . '/notify.php';
  error_reporting($lvl);
  return function_exists('ob_sms_send');
}

function inv_iso(): string { return gmdate('Y-m-d\TH:i:s') . '.000Z'; }

/**
 * Change one order in its customer's document. $mut gets the order by reference; $hist (if not '') is added to its history.
 * Returns [before-doc, after-doc, order after].
 */
function inv_order_update(string $doc, string $id, callable $mut, string $hist = ''): array {
  $d = inv_doc('orders', $doc); if ($d === null) throw new RuntimeException('Order not found.');
  $before = $d; $o = null;
  foreach ($d['list'] as $i => $x) if (($x['id'] ?? '') === $id) {
    $mut($d['list'][$i]);
    if ($hist !== '') $d['list'][$i]['history'] = array_merge((array)($d['list'][$i]['history'] ?? []), [['s' => $hist, 'at' => inv_iso(), 'by' => inv_user_label()]]);
    $o = $d['list'][$i]; break;
  }
  if ($o === null) throw new RuntimeException('Order not found.');
  inv_doc_put('orders', $doc, $d);
  return [$before, $d, $o];
}
/** Stock for changed order lines: goods leave the stock for the new lines and come back for the old ones. Every change goes in Stock history. */
function inv_order_stock(array $old, array $new, string $oid, string $why): array {
  $m = []; $n = [];
  foreach ($old as $i) { $k = (string)($i['id'] ?? ''); $m[$k] = ($m[$k] ?? 0) - max(1, (int)($i['q'] ?? 1)); $n[$k] = $i['n'] ?? $k; }
  foreach ($new as $i) { $k = (string)($i['id'] ?? ''); $m[$k] = ($m[$k] ?? 0) + max(1, (int)($i['q'] ?? 1)); $n[$k] = $i['n'] ?? $k; }
  $warn = [];
  foreach ($m as $pid => $d) {
    $pid = (string)$pid; if (!$d || $pid === '') continue;
    if (inv_doc('products', $pid) === null) { $warn[] = $n[$pid] . ': product no longer in the shop, stock not changed'; continue; }
    try { inv_stock($pid, 'add', -$d, $d > 0 ? 'order' : 'unorder', "Order $oid ($why)", null, null, null, $d, true); }
    catch (RuntimeException $e) { $warn[] = $e->getMessage(); }
  }
  return $warn;
}
/**
 * Orders can still be confirmed, cancelled, edited or trashed on the shop's own Orders page. The shop changes the stock
 * itself; this writes those changes into Stock history (without touching the stock again), so the history stays complete.
 * Counts from the moment this first ran: what an order had taken out then is its starting point.
 */
function inv_order_log_sync(?array $orders = null): int {
  $since = (int)(inv_meta_get('inv_olog_since') ?? 0);
  if (!$since) { inv_meta_set('inv_olog_since', (string)inv_now()); return 0; }
  $orders ??= inv_orders(true); $pdo = inv_pdo(); $out = fn($st) => in_array($st, INV_COUNTED, true);
  $logged = [];   // oid|pid => units the inventory already logged as taken out since $since
  $q = $pdo->prepare("SELECT pid, qty, note FROM inv_moves WHERE type IN ('order','unorder') AND created >= ?"); $q->execute([$since]);
  foreach ($q->fetchAll() as $r) if (preg_match('/^Order (\S+) \(/', (string)$r['note'], $m)) { $k = $m[1] . '|' . $r['pid']; $logged[$k] = ($logged[$k] ?? 0) - (int)$r['qty']; }
  $n = 0;
  foreach ($orders as $o) {
    $hist = (array)($o['history'] ?? []); $last = 0;
    foreach ($hist as $h) $last = max($last, inv_ms((string)($h['at'] ?? '')));
    foreach (['date', 'edited', 'deleted'] as $f) if (!empty($o[$f]) && is_string($o[$f])) $last = max($last, inv_ms($o[$f]));
    if ($last < $since) continue;   // nothing happened to it since we started counting
    $stThen = null; foreach ($hist as $h) { $t = inv_ms((string)($h['at'] ?? '')); if ($t && $t < $since && in_array($h['s'] ?? '', INV_ORDER_STATUSES, true)) $stThen = $h['s']; }
    $delThen = !empty($o['deleted']) && is_string($o['deleted']) && inv_ms($o['deleted']) < $since;
    $nowOut = $out($o['status'] ?? 'Pending') && !(!empty($o['deleted']) && !empty($o['restocked']));
    $thenOut = $stThen !== null && inv_ms((string)($o['date'] ?? '')) < $since && $out($stThen) && !($delThen && !empty($o['restocked']));
    $want = []; foreach ((array)($o['items'] ?? []) as $i) { $pid = (string)($i['id'] ?? ''); if ($pid !== '') $want[$pid] = ($want[$pid] ?? 0) + max(1, (int)($i['q'] ?? 1)); }
    foreach ($want as $pid => $q1) {
      $d = ($nowOut ? $q1 : 0) - ($thenOut ? $q1 : 0) - ($logged[$o['id'] . '|' . $pid] ?? 0);
      if (!$d) continue;
      $p = inv_doc('products', $pid); if ($p === null) continue; $stock = (int)($p['stock'] ?? 0);
      $pdo->prepare('INSERT INTO inv_moves (pid,type,qty,qty_before,qty_after,cost,note,ref,user,created) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$pid, $d > 0 ? 'order' : 'unorder', -$d, $stock + $d, $stock, null, "Order {$o['id']} (changed in the shop)", null, 'Shop', inv_now()]);
      $n++;
    }
  }
  return $n;
}
/** Order lines and totals as the shop's order editor makes them. */
function inv_order_lines(array $items): array {
  $out = [];
  foreach ($items as $i) {
    $pid = mb_substr(trim((string)($i['id'] ?? '')), 0, 191); if ($pid === '') continue;
    $n = mb_substr(trim((string)($i['n'] ?? '')), 0, 250); $p = $i['p'] ?? null;
    if ($n === '' || $p === null || $p === '') { $d = inv_doc('products', $pid); if ($d === null) continue; if ($n === '') $n = mb_substr((string)($d['n'] ?? ''), 0, 250); if ($p === null || $p === '') $p = $d['p'] ?? 0; }   // fill the name and price from the product
    $out[] = ['id' => $pid, 'n' => $n, 'p' => max(0, round((float)$p, 2)), 'q' => max(1, min(999, (int)($i['q'] ?? 1))), 'shade' => mb_substr((string)($i['shade'] ?? ''), 0, 60)];
  }
  return $out;
}
function inv_order_totals(array $items, float $ship, float $disc): array {
  $sub = 0; foreach ($items as $i) $sub += $i['p'] * $i['q'];
  $ship = max(0, $ship); $disc = min(max(0, $disc), $sub + $ship);
  return ['sub' => round($sub, 2), 'ship' => round($ship, 2), 'disc' => round($disc, 2), 'total' => round($sub + $ship - $disc, 2)];
}

/**
 * Change an order's status as the shop's Orders page does: history line, stock out from "Confirmed", stock back when cancelled.
 * Every stock change is written in Stock history. Returns [before-doc, after-doc, problems].
 */
function inv_order_status(string $doc, string $id, string $status): array {
  if (!in_array($status, INV_ORDER_STATUSES, true)) throw new RuntimeException('Unknown status.');
  $d = inv_doc('orders', $doc); if ($d === null) throw new RuntimeException('Order not found.');
  $before = $d; $o = null;
  foreach ($d['list'] as $i => $x) if (($x['id'] ?? '') === $id) { $o = &$d['list'][$i]; break; }
  if ($o === null) throw new RuntimeException('Order not found.');
  if (!empty($o['deleted'])) throw new RuntimeException('This order is in the trash. Restore it first.');
  $was = (string)($o['status'] ?? 'Pending'); $warn = [];
  if ($was === $status) return [$before, $d, $warn];
  $o['status'] = $status;
  $o['history'] = array_merge((array)($o['history'] ?? []), [['s' => $status, 'at' => inv_iso(), 'by' => inv_user_label()]]);
  $items = (array)($o['items'] ?? []); unset($o);
  inv_doc_put('orders', $doc, $d);
  $cIn = in_array($status, INV_COUNTED, true); $cWas = in_array($was, INV_COUNTED, true);
  if ($cIn !== $cWas) foreach ($items as $it) {
    $pid = (string)($it['id'] ?? ''); $q = max(1, (int)($it['q'] ?? 1));
    if ($pid === '' || inv_doc('products', $pid) === null) { $warn[] = ($it['n'] ?? $pid) . ': product no longer in the shop, stock not changed'; continue; }
    try { inv_stock($pid, 'add', $cIn ? -$q : $q, $cIn ? 'order' : 'unorder', "Order $id ($was → $status)", null, null, null, $cIn ? $q : -$q, true); }
    catch (RuntimeException $e) { $warn[] = $e->getMessage(); }
  }
  return [$before, $d, $warn];
}

// ---------------- re-order reminders ----------------
const INV_RM_DEFAULT = [
  'before' => 5,      // show a reminder this many days before the product runs out
  'maxAge' => 180,    // only orders delivered in the last 180 days get reminders
  'coupon' => ['on' => true, 'type' => 'percent', 'value' => 10, 'min' => 0, 'days' => 15],
  'tpl' => 'Hi {name}, your {product} may be running low. Reorder with code {code} for {offer} off till {until}: {link} - Own Beauty BD',
  'tplNoCode' => 'Hi {name}, your {product} may be running low. Reorder here: {link} or call {hotline} - Own Beauty BD',
];
function inv_rm_cfg(): array { $v = json_decode((string)(inv_meta_get('inv_rm_cfg') ?? ''), true); return is_array($v) ? array_replace_recursive(INV_RM_DEFAULT, $v) : INV_RM_DEFAULT; }

/**
 * How many days one piece usually lasts, guessed from its name and size (used every day as directed).
 * Returns [days, why]. The owner can set the real number for any product.
 */
function inv_days_guess(array $p): array {
  $n = strtolower(($p['n'] ?? '') . ' ' . ($p['c'] ?? ''));
  $size = null; $unit = '';
  if (preg_match('/(\d+(?:\.\d+)?)\s*(ml|g|gm|gram|grams)\b/', $n, $m)) { $size = (float)$m[1]; $unit = $m[2] === 'ml' ? 'ml' : 'g'; }
  $pcs = preg_match('/\((\d+)\s*(pc|pcs|piece|pieces|sheet|sheets|patch|patches)\)|(\d+)\s*(pcs|pieces|sheets|patches)\b/', $n, $m) ? (int)($m[1] ?: $m[3]) : 0;
  // [keywords, amount used a day (ml or g), fixed days when there is no size]
  $rules = [
    [['sheet mask', 'mask (1', 'mask(1', ' mask (', 'face mask'], 0, 7, 'sheet masks: about 2 a week'],
    [['lip', 'kajal', 'eyeliner', 'mascara', 'brow'], 0, 90, 'lip and eye products last about 3 months'],
    [['shampoo', 'conditioner'], 8, 60, 'shampoo: about 8 ml a wash'],
    [['body wash', 'shower', 'body lotion', 'body cream', 'body butter', 'body oil', 'body scrub'], 5, 60, 'body care: about 5 ml a day'],
    [['hair oil', 'hair serum', 'hair mask'], 3, 60, 'hair care: about 3 ml a use'],
    [['sunscreen', 'sun cream', 'sun stick', 'spf', 'sunblock', 'sun gel', 'sun serum', 'sun milk'], 1.2, 45, 'sunscreen: about 1.2 ml a day (two finger lengths)'],
    [['cleanser', 'face wash', 'cleansing', 'foam', 'micellar', 'cleansing oil', 'cleansing balm'], 1.5, 60, 'cleanser: about 1.5 ml a day'],
    [['toner', 'mist', 'pad'], 3, 60, 'toner: about 3 ml a day'],
    [['essence', 'first treatment'], 1.2, 60, 'essence: about 1.2 ml a day'],
    [['serum', 'ampoule', 'treatment', 'retinol', 'acid', 'niacinamide', 'vitamin c'], 0.6, 60, 'serum: about 0.6 ml a day'],
    [['eye cream', 'eye serum', 'eye gel'], 0.2, 90, 'eye cream: very little a day'],
    [['cream', 'moisturi', 'lotion', 'gel', 'emulsion', 'balm'], 1, 60, 'moisturiser: about 1 g a day'],
    [['scrub', 'exfoliat', 'peel'], 0.7, 60, 'scrub: about 2 times a week'],
  ];
  foreach ($rules as [$keys, $perDay, $fixed, $why]) foreach ($keys as $k) if (str_contains($n, $k)) {
    if ($pcs && $perDay == 0) return [max(7, $pcs * 3), $pcs === 1 ? "1 piece: about 2 a week" : "$pcs pieces, about 2 a week"];
    if ($size && $perDay > 0) return [max(14, min(180, (int)round($size / $perDay))), "$size $unit ÷ $why"];
    return [$fixed, $why];
  }
  if ($pcs) return [max(7, $pcs * 3), $pcs === 1 ? "1 piece" : "$pcs pieces"];
  if ($size) return [max(20, min(120, (int)round($size / 1))), "$size $unit, about 1 a day"];
  return [45, 'no size in the name: 45 days'];
}
/** Days one piece of this product lasts: the number set by hand, else the guess. */
function inv_days(string $pid, ?array $p = null, ?array $iv = null): int {
  $iv = $iv ?? (inv_doc('inv', $pid) ?? []);
  if (!empty($iv['days'])) return (int)$iv['days'];
  $p = $p ?? (inv_doc('products', $pid) ?? []);
  return inv_days_guess($p)[0];
}

/**
 * Bring the reminders up to date with the orders:
 *  - every product of an order delivered in the last maxAge days gets a reminder (due = delivered + days × quantity);
 *  - a reminder whose customer ordered the same product again (or used the reminder's coupon) is marked "reordered".
 */
function inv_rm_sync(): array {
  inv_order_log_sync(); inv_rv_sync();
  $pdo = inv_pdo(); $cfg = inv_rm_cfg(); $now = inv_now();
  $have = []; foreach ($pdo->query('SELECT oid, pid FROM inv_reminders') as $r) $have[$r['oid'] . '|' . $r['pid']] = 1;
  $products = inv_docs('products'); $inv = inv_docs('inv'); $orders = inv_orders(); $byPhone = []; $new = 0;
  $ins = $pdo->prepare('INSERT INTO inv_reminders (odoc,oid,pid,pname,qty,cname,phone,delivered,days,due,status,user,created) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
  $from = $now - (int)$cfg['maxAge'] * 86400000;
  foreach ($orders as $o) {
    $ph = inv_phone((string)($o['phone'] ?? ''));
    if ($ph && $o['status'] !== 'Cancelled') $byPhone[$ph][] = $o;
    if ($o['status'] !== 'Delivered' || !$ph) continue;
    $at = inv_delivered_at($o); if ($at < $from) continue;
    foreach ((array)($o['items'] ?? []) as $it) {
      $pid = (string)($it['id'] ?? ''); if ($pid === '' || isset($have[$o['id'] . '|' . $pid])) continue;
      $q = max(1, (int)($it['q'] ?? 1)); $days = inv_days($pid, $products[$pid] ?? ['n' => $it['n'] ?? ''], $inv[$pid] ?? []) * $q;
      $ins->execute([$o['_doc'], $o['id'], $pid, mb_substr((string)($it['n'] ?? ''), 0, 250), $q, mb_substr(trim((string)($o['name'] ?? '')), 0, 120), $ph, $at, $days,
        gmdate('Y-m-d', (int)($at / 1000) + 6 * 3600 + $days * 86400), 'wait', 'system', $now]);
      $have[$o['id'] . '|' . $pid] = 1; $new++;
    }
  }
  // ordered again?
  $won = 0; $upd = $pdo->prepare("UPDATE inv_reminders SET status='reordered', re_oid=?, re_total=?, re_at=? WHERE id=?");
  foreach ($pdo->query("SELECT id, oid, pid, phone, delivered, coupon FROM inv_reminders WHERE status IN ('wait','sent')")->fetchAll() as $r) {
    foreach (array_reverse($byPhone[$r['phone']] ?? []) as $o) {   // oldest first
      if ($o['id'] === $r['oid'] || inv_ms((string)($o['date'] ?? '')) <= (int)$r['delivered']) continue;
      $same = $r['coupon'] !== '' && strcasecmp((string)($o['coupon'] ?? ''), $r['coupon']) === 0;
      foreach ((array)($o['items'] ?? []) as $it) if ((string)($it['id'] ?? '') === $r['pid']) $same = true;
      if ($same) { $upd->execute([$o['id'], (float)($o['total'] ?? 0), inv_ms((string)$o['date']), $r['id']]); $won++; if ($r['coupon'] !== '') inv_coupon_off($r['coupon']); break; }
    }
  }
  // personal coupons are for one order: turn off any that has been used
  $used = []; foreach ($orders as $o) if (!empty($o['coupon']) && $o['status'] !== 'Cancelled') $used[strtoupper((string)$o['coupon'])] = 1;
  foreach ($pdo->query("SELECT DISTINCT coupon FROM inv_reminders WHERE coupon <> '' UNION SELECT DISTINCT coupon FROM inv_offers WHERE coupon <> '' UNION SELECT DISTINCT coupon FROM inv_reviews WHERE coupon <> ''")->fetchAll() as $r) if (isset($used[strtoupper($r['coupon'])])) inv_coupon_off($r['coupon']);
  return ['new' => $new, 'reordered' => $won];
}
function inv_coupon_off(string $code): void { $c = inv_doc('coupons', $code); if ($c && !empty($c['active']) && !empty($c['hidden'])) { $c['active'] = false; inv_doc_put('coupons', $code, $c); } }

/** A personal coupon for one customer (hidden from the shop's offer pages, ends on its date, turned off once used). */
function inv_coupon_make(string $phone, string $cname, array $c, string $note): array {
  $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
  do { $code = 'OB'; for ($i = 0; $i < 6; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)]; } while (inv_doc('coupons', $code) !== null);
  $exp = gmdate('Y-m-d', time() + 6 * 3600 + max(1, (int)$c['days']) * 86400);
  $type = in_array($c['type'], ['percent', 'flat', 'ship'], true) ? $c['type'] : 'percent';
  inv_doc_put('coupons', $code, ['type' => $type, 'value' => (float)$c['value'], 'min' => (float)$c['min'], 'active' => true, 'hidden' => true, 'exp' => $exp,
    'phone' => $phone, 'note' => $note . ': ' . mb_substr($cname, 0, 40), 'by' => 'inventory', 'at' => time()]);
  return ['code' => $code, 'exp' => $exp, 'type' => $type, 'value' => (float)$c['value']];
}
function inv_offer_text(string $type, float $v): string { return $type === 'percent' ? rtrim(rtrim(number_format($v, 1), '0'), '.') . '%' : ($type === 'ship' ? 'free delivery' : 'Tk ' . number_format($v)); }

/** The reminder message for one reminder, with its coupon (made now when asked and not made yet). */
function inv_rm_message(array $r, bool $withCoupon): array {
  $cfg = inv_rm_cfg(); $code = $r['coupon']; $cp = $code !== '' ? inv_doc('coupons', $code) : null;
  if ($withCoupon && (!$cp || empty($cp['active']) || (($cp['exp'] ?? '') !== '' && $cp['exp'] < gmdate('Y-m-d')))) {
    $cp = inv_coupon_make($r['phone'], $r['cname'], $cfg['coupon'], 'Re-order'); $code = $cp['code'];
    inv_pdo()->prepare('UPDATE inv_reminders SET coupon=? WHERE id=?')->execute([$code, $r['id']]);
  }
  $store = inv_doc('config', 'store') ?? [];
  $first = trim(explode(' ', trim($r['cname']))[0] ?? '') ?: 'there';
  $short = mb_strlen($r['pname']) > 40 ? rtrim(mb_substr($r['pname'], 0, 38)) . '..' : $r['pname'];
  $v = ['{name}' => $first, '{product}' => $short, '{link}' => rtrim(SHOP_URL, '/') . '/#product-' . rawurlencode($r['pid']), '{hotline}' => (string)($store['hotline'] ?? ''),
    '{code}' => $withCoupon ? $code : '', '{offer}' => $withCoupon && $cp ? inv_offer_text((string)$cp['type'], (float)$cp['value']) : '',
    '{until}' => $withCoupon && $cp ? date('j M', strtotime((string)$cp['exp'])) : ''];
  $tpl = $withCoupon ? $cfg['tpl'] : $cfg['tplNoCode'];
  return ['msg' => trim(preg_replace('/\s{2,}/', ' ', strtr($tpl, $v))), 'code' => $withCoupon ? $code : '', 'exp' => $withCoupon && $cp ? (string)$cp['exp'] : ''];
}

// ---------------- review requests: ask delivered customers for a review, reward them with a coupon ----------------
// The customer reviews on the shop's review.php (link per order, no login); the shop makes the reward coupon and writes
// "reviewed" and "reviewCoupon" on the order. Settings are shared with the shop: ob_meta 'inv_review_cfg'.
const INV_RV_DEFAULT = ['on' => true, 'delay' => 2, 'reward' => ['type' => 'flat', 'value' => 100, 'min' => 0, 'days' => 30],
  'tpl' => 'Hi {name}, thanks for shopping with Own Beauty BD! How was your order? Review it and get {reward} off your next order: {link}'];
function inv_rv_cfg(): array { $v = json_decode((string)(inv_meta_get('inv_review_cfg') ?? ''), true); return is_array($v) ? array_replace_recursive(INV_RV_DEFAULT, $v) : INV_RV_DEFAULT; }
function inv_review_key(): string { $k = (string)(inv_meta_get('review_key') ?? ''); if (strlen($k) < 32) { $k = bin2hex(random_bytes(20)); inv_meta_set('review_key', $k); } return $k; }
function inv_review_link(string $oid): string { return rtrim(SHOP_URL, '/') . '/review.php?o=' . rawurlencode($oid) . '&k=' . substr(hash_hmac('sha256', $oid, inv_review_key()), 0, 12); }
/** One request per delivered order (delivered in the last 14 days when first seen); marks the ones the customer has reviewed. */
function inv_rv_sync(): void {
  $pdo = inv_pdo(); $cfg = inv_rv_cfg(); $now = inv_now();
  $have = []; foreach ($pdo->query('SELECT oid, status FROM inv_reviews')->fetchAll() as $r) $have[$r['oid']] = $r['status'];
  $ins = $pdo->prepare('INSERT INTO inv_reviews (odoc,oid,phone,cname,delivered,due,status,user,created) VALUES (?,?,?,?,?,?,?,?,?)');
  $done = $pdo->prepare("UPDATE inv_reviews SET status='done', coupon=?, reviewed_at=? WHERE oid=?");
  foreach (inv_orders() as $o) {
    if (!empty($o['reviewed'])) { if (isset($have[$o['id']]) && $have[$o['id']] !== 'done') $done->execute([(string)($o['reviewCoupon'] ?? ''), inv_ms((string)$o['reviewed']), $o['id']]);
      elseif (!isset($have[$o['id']]) && $o['status'] === 'Delivered' && ($ph = inv_phone((string)($o['phone'] ?? '')))) { $at = inv_delivered_at($o);
        $ins->execute([$o['_doc'], $o['id'], $ph, mb_substr(trim((string)($o['name'] ?? '')), 0, 120), $at, gmdate('Y-m-d', (int)($at / 1000) + 6 * 3600), 'done', 'system', $now]);
        $done->execute([(string)($o['reviewCoupon'] ?? ''), inv_ms((string)$o['reviewed']), $o['id']]); }
      continue; }
    if (isset($have[$o['id']]) || $o['status'] !== 'Delivered' || !($ph = inv_phone((string)($o['phone'] ?? '')))) continue;
    $at = inv_delivered_at($o); if ($at < $now - 14 * 86400000) continue;
    $ins->execute([$o['_doc'], $o['id'], $ph, mb_substr(trim((string)($o['name'] ?? '')), 0, 120), $at, gmdate('Y-m-d', (int)($at / 1000) + 6 * 3600 + max(0, (int)$cfg['delay']) * 86400), 'wait', 'system', $now]);
    $have[$o['id']] = 'wait';
  }
}
function inv_rv_message(array $r): string {
  $cfg = inv_rv_cfg(); $first = trim(explode(' ', trim($r['cname']))[0] ?? '') ?: 'there';
  $tpl = $cfg['tpl'];
  if (empty($cfg['on'])) $tpl = preg_replace('/[^.!?]*\{reward\}[^.!?:]*/', ' Please review it here', $tpl);   // no reward: leave out the sentence about it
  return trim(preg_replace('/\s{2,}/', ' ', strtr($tpl, ['{name}' => $first, '{order}' => $r['oid'], '{reward}' => inv_offer_text((string)$cfg['reward']['type'], (float)$cfg['reward']['value']), '{link}' => inv_review_link($r['oid'])])));
}

// ---------------- customers: VIP and sleeping customers (win-back) ----------------
const INV_CRM_DEFAULT = [
  'sleepDays' => 60, 'vipOrders' => 3, 'vipSpent' => 10000,
  'winback' => ['type' => 'percent', 'value' => 15, 'min' => 0, 'days' => 10],
  'vip' => ['type' => 'percent', 'value' => 10, 'min' => 0, 'days' => 30],
  'tplWinback' => 'Hi {name}, we miss you at Own Beauty BD! Take {offer} off your next order with code {code}, till {until}: {link}',
  'tplVip' => 'Hi {name}, thank you for being one of our best customers! Your VIP code {code} gives {offer} off till {until}: {link} - Own Beauty BD',
];
function inv_crm_cfg(): array { $v = json_decode((string)(inv_meta_get('inv_crm_cfg') ?? ''), true); return is_array($v) ? array_replace_recursive(INV_CRM_DEFAULT, $v) : INV_CRM_DEFAULT; }

/** One line per customer (by mobile number). Orders, money spent and dates count only orders that were not cancelled. */
function inv_customers(array $orders): array {
  $C = [];
  foreach ($orders as $o) {   // newest first
    $ph = inv_phone((string)($o['phone'] ?? '')); if (!$ph) continue;
    if (!isset($C[$ph])) $C[$ph] = ['phone' => $ph, 'name' => trim((string)($o['name'] ?? '')), 'district' => (string)($o['district'] ?? ''), 'orders' => 0, 'spent' => 0.0, 'first' => '', 'last' => '', 'lastOid' => '', 'cancelled' => 0, 'items' => []];
    $c = &$C[$ph];
    if ($o['status'] === 'Cancelled') $c['cancelled']++;
    else {
      $c['orders']++; $c['spent'] += (float)($o['total'] ?? 0); $d = (string)($o['date'] ?? '');
      if ($c['last'] === '' || $d > $c['last']) { $c['last'] = $d; $c['lastOid'] = (string)$o['id']; }
      if ($c['first'] === '' || $d < $c['first']) $c['first'] = $d;
      foreach ((array)($o['items'] ?? []) as $i) { $k = (string)($i['n'] ?? ''); $c['items'][$k] = ($c['items'][$k] ?? 0) + (int)($i['q'] ?? 1); }
    }
    unset($c);
  }
  foreach ($C as &$c) { arsort($c['items']); $c['top'] = array_slice(array_keys($c['items']), 0, 3); unset($c['items']); $c['spent'] = round($c['spent'], 2); }
  unset($c);
  return array_values(array_filter($C, fn($c) => $c['orders'] > 0));
}
/** Offers whose customer has ordered since are marked as "came back". */
function inv_offers_sync(array $orders): void {
  $pdo = inv_pdo(); $by = [];
  foreach ($orders as $o) if ($o['status'] !== 'Cancelled' && ($ph = inv_phone((string)($o['phone'] ?? '')))) $by[$ph][] = $o;
  $upd = $pdo->prepare('UPDATE inv_offers SET re_oid=?, re_total=?, re_at=? WHERE id=?');
  foreach ($pdo->query("SELECT id, phone, sent_at FROM inv_offers WHERE re_oid=''")->fetchAll() as $r)
    foreach (array_reverse($by[$r['phone']] ?? []) as $o) if (inv_ms((string)($o['date'] ?? '')) > (int)$r['sent_at']) { $upd->execute([$o['id'], (float)($o['total'] ?? 0), inv_ms((string)$o['date']), $r['id']]); break; }
}
/** The offer message for one customer ($kind 'winback' or 'vip'), with a new personal coupon when asked. */
/** A code made earlier for this customer (the offer window was opened but nothing was sent): use it again instead of making another. */
function inv_crm_unsent(string $phone, string $kind): ?array {
  $used = []; $s = inv_pdo()->prepare("SELECT coupon FROM inv_offers WHERE phone=? AND coupon<>''"); $s->execute([$phone]); foreach ($s->fetchAll() as $r) $used[$r['coupon']] = 1;
  $label = $kind === 'vip' ? 'VIP: ' : 'Win-back: ';
  foreach (inv_docs('coupons') as $code => $c) {
    if (isset($used[$code]) || ($c['phone'] ?? '') !== $phone || ($c['by'] ?? '') !== 'inventory' || empty($c['active']) || !str_starts_with((string)($c['note'] ?? ''), $label)) continue;
    if ((string)($c['exp'] ?? '') < gmdate('Y-m-d', time() + 6 * 3600 + 3 * 86400)) continue;   // not one that ends within 3 days
    return ['code' => (string)$code, 'exp' => (string)$c['exp'], 'type' => (string)$c['type'], 'value' => (float)$c['value']];
  }
  return null;
}
function inv_crm_message(string $phone, string $cname, string $kind, bool $withCoupon): array {
  $cfg = inv_crm_cfg(); $cp = null;
  if ($withCoupon) $cp = inv_crm_unsent($phone, $kind) ?? inv_coupon_make($phone, $cname, $cfg[$kind], $kind === 'vip' ? 'VIP' : 'Win-back');
  $store = inv_doc('config', 'store') ?? []; $first = trim(explode(' ', trim($cname))[0] ?? '') ?: 'there';
  $v = ['{name}' => $first, '{link}' => rtrim(SHOP_URL, '/'), '{hotline}' => (string)($store['hotline'] ?? ''), '{code}' => $cp['code'] ?? '',
    '{offer}' => $cp ? inv_offer_text($cp['type'], $cp['value']) : '', '{until}' => $cp ? date('j M', strtotime($cp['exp'])) : ''];
  $tpl = $kind === 'vip' ? $cfg['tplVip'] : $cfg['tplWinback'];
  if (!$cp) { $tpl = preg_replace('/[^.!?]*\{code\}[^.!?:]*[.!?:]?\s*/', '', $tpl); if (!str_contains($tpl, '{link}')) $tpl .= ' {link}'; }   // no coupon: leave out the sentence with the code
  return ['msg' => trim(preg_replace('/\s{2,}/', ' ', strtr($tpl, $v))), 'code' => $cp['code'] ?? '', 'exp' => $cp['exp'] ?? ''];
}
