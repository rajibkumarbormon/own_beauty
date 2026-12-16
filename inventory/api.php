<?php
// Own Beauty Inventory: the data the inventory page reads and saves. Every call needs a signed-in owner or admin.
define('INV', 1);
require __DIR__ . '/lib.php';

$a = (string)($_GET['a'] ?? '');
try {
  inv_schema();
  $u = inv_user();
  if (!$u) inv_json(['error' => 'Please log in again.', 'login' => true], 401);
  $post = $_SERVER['REQUEST_METHOD'] === 'POST';
  $in = [];
  if ($post) {
    // only the inventory page itself can save (a form on another website cannot send this header or the token)
    if (($_SERVER['HTTP_X_INV'] ?? '') !== inv_csrf()) inv_json(['error' => 'The page is out of date. Reload it and try again.'], 403);
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024), true);
    if (!is_array($in)) inv_json(['error' => 'bad request'], 400);
  }
  $num = fn($v) => is_numeric($v) ? (float)$v : null;
  $str = fn($v, $n = 250) => mb_substr(trim((string)$v), 0, $n);

  // staff permissions (the owner sets them in Users): which actions need which access
  $need = ['save' => ['stock'], 'barcode' => ['stock'], 'move' => ['stock'], 'moves' => ['stock', 'reports'], 'report' => ['reports'],
    'wscfg' => ['wholesale'], 'wssync' => ['wholesale'], 'wsitems' => ['wholesale'], 'wssugg' => ['wholesale'], 'wslink' => ['wholesale'],
    'orders' => ['orders'], 'order_status' => ['orders'], 'order_op' => ['orders'],
    'crm_list' => ['customers'], 'crm_cfg' => ['customers'], 'crm_msg' => ['customers'], 'crm_send' => ['customers'], 'msg_list' => ['customers'], 'msg_done' => ['customers'], 'msg_rcpt' => ['customers'], 'msg_send' => ['customers'], 'msg_tpl' => ['customers'],
    'rv_list' => ['reorder'], 'rv_cfg' => ['reorder'], 'rv_msg' => ['reorder'], 'rv_send' => ['reorder'], 'rv_edit' => ['reorder'],
    'rm_list' => ['reorder'], 'rm_cfg' => ['reorder'], 'rm_edit' => ['reorder'], 'rm_msg' => ['reorder'], 'rm_send' => ['reorder'], 'pdays' => ['reorder', 'stock'],
    'suppliers' => ['purchases'], 'supplier' => ['purchases'], 'supplier_del' => ['purchases'], 'purchases' => ['purchases'], 'purchase' => ['purchases'], 'purchase_new' => ['purchases'], 'purchase_paid' => ['purchases']];
  if (isset($need[$a]) && !inv_can(...$need[$a])) inv_json(['error' => 'You do not have access to this. Ask the shop owner.'], 403);
  if (str_starts_with($a, 'user') && !inv_is_owner()) inv_json(['error' => 'Only the shop owner can manage staff.'], 403);

  switch ($a) {

  case 'products': {   // every product with its quantity, prices and purchase price
    require_once __DIR__ . '/orders.php';
    $inv = inv_docs('inv'); $out = [];
    foreach (inv_docs('products') as $id => $p) {
      $iv = $inv[$id] ?? [];
      $o = (float)($p['o'] ?? 0); $pp = (float)($p['p'] ?? 0);
      $out[] = ['id' => (string)$id, 'n' => inv_name($p), 'b' => (string)($p['b'] ?? ''), 'c' => (string)($p['c'] ?? ''), 'sku' => (string)($p['sku'] ?? ''),
        'img' => (string)($p['img'] ?? ''), 'reg' => max($o, $pp), 'disc' => $o > $pp ? $pp : null, 'qty' => (int)($p['stock'] ?? 0), 'sold' => (int)($p['sold'] ?? 0),
        'cost' => isset($iv['cost']) && $iv['cost'] !== '' ? (float)$iv['cost'] : null, 'bc' => (string)($iv['bc'] ?? ''), 'wsOut' => !empty($p['wsOut']),
        'wk' => (string)($iv['wk'] ?? ''), 'wauto' => !empty($iv['auto']), 'rej' => array_values((array)($iv['rej'] ?? [])),
        'ws' => !empty($iv['wk']) && !empty($iv['ws']) ? $iv['ws'] : null,
        'days' => !empty($iv['days']) ? (int)$iv['days'] : null, 'dguess' => inv_days_guess($p)];
    }
    usort($out, fn($x, $y) => strcasecmp($x['n'], $y['n']));
    if (!inv_can('stock', 'purchases', 'reports')) foreach ($out as &$o) { $o['cost'] = null; $o['ws'] = null; } unset($o);
    inv_json(['products' => $out, 'low' => INV_LOW, 'shop' => SHOP_URL]);
  }

  case 'save': {   // edits from the stock list: purchase price, regular price, discount price, quantity
    if (!$post) break;
    $done = 0; $errors = [];
    foreach ((array)($in['items'] ?? []) as $it) {
      $id = $str($it['id'] ?? '', 191);
      try {
        $p = inv_doc('products', $id); if ($p === null) throw new RuntimeException("$id: product not found");
        $name = inv_name($p); $set = []; $edited = [];
        if (array_key_exists('reg', $it) || array_key_exists('disc', $it)) {
          $o = (float)($p['o'] ?? 0); $pp = (float)($p['p'] ?? 0);
          $reg = array_key_exists('reg', $it) ? $num($it['reg']) : max($o, $pp);
          $disc = array_key_exists('disc', $it) ? $num($it['disc']) : ($o > $pp ? $pp : null);
          if (!$reg || $reg <= 0) throw new RuntimeException("$name: the regular price is missing");
          if ($disc !== null && $disc > 0 && $disc >= $reg) throw new RuntimeException("$name: the discount price must be less than the regular price");
          $reg = round($reg, 2); $sale = $disc !== null && $disc > 0 ? round($disc, 2) : $reg;
          if ($reg !== (float)$o) { $set['o'] = $reg; $edited[] = 'o'; }
          if ($sale !== (float)$pp) { $set['p'] = $sale; $edited[] = 'p'; }
        }
        if (array_key_exists('bc', $it) && (string)$it['bc'] !== (string)((inv_doc('inv', $id) ?? [])['bc'] ?? '')) inv_set_barcode($id, (string)$it['bc']);
        if (array_key_exists('cost', $it)) { $c = $num($it['cost']); if ($c !== null && $c < 0) throw new RuntimeException("$name: the purchase price cannot be below 0"); inv_set_cost($id, $c); }
        $hasQty = array_key_exists('qty', $it) && $it['qty'] !== '' && $it['qty'] !== null;
        if ($hasQty && (!is_numeric($it['qty']) || (int)$it['qty'] < 0)) throw new RuntimeException("$name: the quantity must be 0 or more");
        if ($hasQty || $set) inv_stock($id, $hasQty ? 'set' : 'add', $hasQty ? (int)$it['qty'] : 0, 'adjust', $hasQty ? 'Changed in the stock list' : '', null, null, $set ?: null);
        inv_mark_edited($id, $edited);
        $done++;
      } catch (Throwable $e) { $errors[] = $e instanceof RuntimeException ? $e->getMessage() : "$id: could not be saved"; if (!$e instanceof RuntimeException) error_log('Inventory save: ' . $e->getMessage()); }
    }
    inv_json(['ok' => !$errors, 'saved' => $done, 'errors' => $errors]);
  }

  // ---- wholesale shop link (settings, passwords and keys stay on the server) ----
  case 'wscfg': {
    require_once __DIR__ . '/wholesale.php';
    $c = ws_cfg();
    if ($post && !empty($in['save'])) {
      $n = (array)($in['cfg'] ?? []);
      foreach (['on', 'cost', 'out', 'qty', 'autoSku', 'autoName'] as $k) $c[$k] = !empty($n[$k]);
      $c['mode'] = ($n['mode'] ?? '') === 'feed' ? 'feed' : 'site';
      $c['site'] = rtrim(mb_substr(trim((string)($n['site'] ?? 'https://wholesalemart.bd')), 0, 200), '/');
      if (!preg_match('#^https://[a-z0-9.-]+$#i', $c['site'])) inv_json(['error' => 'The wholesale shop address must look like https://wholesalemart.bd'], 422);
      $c['user'] = mb_substr(trim((string)($n['user'] ?? '')), 0, 160);
      if ((string)($n['pass'] ?? '') !== '') $c['pass'] = (string)$n['pass'];
      if (!empty($n['clearPass'])) $c['pass'] = '';
      $c['url'] = mb_substr(trim((string)($n['url'] ?? '')), 0, 600);
      if ($c['url'] !== '' && !preg_match('#^https://#i', $c['url'])) inv_json(['error' => 'The feed address must start with https://'], 422);
      $c['every'] = max(5, min(1440, (int)($n['every'] ?? 30)));
      if (trim((string)($n['key'] ?? '')) !== '') $c['key'] = trim((string)$n['key']);
      if (!empty($n['clearKey'])) $c['key'] = '';
      if (!empty($n['newHook'])) $c['hook'] = bin2hex(random_bytes(16));
      inv_meta_set('ws_cfg', json_encode($c));
    }
    $pub = $c; $pub['hasKey'] = $c['key'] !== ''; $pub['keyHint'] = $c['key'] ? str_repeat('•', 6) . substr($c['key'], -4) : ''; $pub['key'] = '';
    $pub['hasPass'] = $c['pass'] !== ''; $pub['pass'] = '';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $pub['hookUrl'] = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'inventory.ownbeauty.com.bd') . '/wholesale.php?key=' . $c['hook']; unset($pub['hook']);
    inv_json(['cfg' => $pub, 'running' => (int)(inv_meta_get('ws_lock') ?? 0) > time() - 300, 'last' => json_decode((string)(inv_meta_get('ws_last') ?? ''), true), 'log' => json_decode((string)(inv_meta_get('ws_log') ?? ''), true) ?: []]);
  }

  case 'wssync': {   // reading the whole wholesale shop takes about a minute: answer now, sync after
    if (!$post) break;
    require_once __DIR__ . '/wholesale.php';
    if ((int)(inv_meta_get('ws_lock') ?? 0) > time() - 300) inv_json(['started' => false, 'running' => true]);
    if (!ws_ready(ws_cfg())) inv_json(['started' => false, 'error' => 'Add the wholesale shop address first.']);
    session_write_close();
    inv_json_then(['started' => true], function () { @set_time_limit(300); ws_sync('manual'); });
  }

  case 'wsitems': inv_json(['items' => json_decode((string)(inv_meta_get('ws_items') ?? ''), true) ?: []]);
  case 'wssugg': inv_json(['sugg' => json_decode((string)(inv_meta_get('ws_sugg') ?? ''), true) ?: []]);

  case 'wslink': case 'wsreject': case 'wsunlink': {   // link one of our products to a wholesale product, say "not the same", or unlink
    if (!$post) break;
    $id = $str($in['id'] ?? '', 191); $p = inv_doc('products', $id);
    if ($p === null) inv_json(['error' => 'Pick one of our products from the list.'], 404);
    $iv = inv_doc('inv', $id) ?? [];
    if ($a === 'wslink') {
      $k = $str($in['k'] ?? '', 200); if ($k === '') inv_json(['error' => 'Pick the wholesale product.'], 400);
      $iv['wk'] = $k; unset($iv['noLink'], $iv['auto'], $iv['ws']);
    } elseif ($a === 'wsreject') {
      $iv['rej'] = array_slice(array_values(array_unique(array_merge((array)($iv['rej'] ?? []), [$str($in['k'] ?? '', 200)]))), -20);
    } else {
      $bak = $iv['bak'] ?? null;
      if (!empty($iv['wk'])) $iv['rej'] = array_slice(array_values(array_unique(array_merge((array)($iv['rej'] ?? []), [strtolower((string)$iv['wk'])]))), -20);
      unset($iv['wk'], $iv['ws'], $iv['auto'], $iv['bak']); $iv['noLink'] = 1;
      if (!empty($p['wsOut'])) inv_stock($id, 'set', (int)$bak, 'adjust', 'Unlinked from wholesale: quantity back');
    }
    inv_doc_put('inv', $id, $iv);
    inv_json(['ok' => true]);
  }

  // ---- the shop's orders ----
  case 'orders': {
    require_once __DIR__ . '/orders.php';
    inv_order_log_sync();
    $rm = []; foreach (inv_pdo()->query('SELECT id, oid, pid, due, days, qty, status FROM inv_reminders') as $r) $rm[$r['oid']][$r['pid']] = ['id' => (int)$r['id'], 'due' => $r['due'], 'days' => (int)$r['days'], 'qty' => (int)$r['qty'], 'status' => $r['status']];
    $out = []; $s = fn($o, $k) => (string)($o[$k] ?? '');
    foreach (inv_orders(true) as $o) {
      $out[] = ['doc' => $o['_doc'], 'id' => (string)$o['id'], 'date' => $s($o, 'date'), 'status' => $o['status'], 'name' => $s($o, 'name'), 'phone' => $s($o, 'phone'),
        'email' => $s($o, 'email'), 'district' => $s($o, 'district'), 'addr' => $s($o, 'addr'), 'note' => $s($o, 'note'), 'source' => $s($o, 'source'), 'edited' => $s($o, 'edited'),
        'pay' => $s($o, 'pay') ?: 'cod', 'trx' => $s($o, 'trx'), 'payNo' => $s($o, 'payNo'), 'paid' => !empty($o['paid']), 'coupon' => $s($o, 'coupon'),
        'courier' => $s($o, 'courier'), 'trk' => $s($o, 'trk'), 'adminNote' => $s($o, 'adminNote'), 'deleted' => $s($o, 'deleted'), 'restocked' => !empty($o['restocked']),
        'sub' => (float)($o['sub'] ?? 0), 'ship' => (float)($o['ship'] ?? 0), 'disc' => (float)($o['disc'] ?? 0), 'total' => (float)($o['total'] ?? 0),
        'items' => array_values(array_map(fn($i) => ['id' => (string)($i['id'] ?? ''), 'n' => (string)($i['n'] ?? ''), 'p' => (float)($i['p'] ?? 0), 'q' => (int)($i['q'] ?? 1), 'shade' => (string)($i['shade'] ?? ''),
          'rm' => $rm[$o['id']][(string)($i['id'] ?? '')] ?? null], (array)($o['items'] ?? []))),
        'history' => array_values(array_map(fn($h) => ['s' => (string)($h['s'] ?? ''), 'at' => (string)($h['at'] ?? ''), 'by' => (string)($h['by'] ?? '')], (array)($o['history'] ?? [])))];
    }
    $st = inv_doc('config', 'store') ?? [];
    $store = ['inside' => (float)($st['inside'] ?? 70), 'sub' => (float)($st['sub'] ?? 100), 'outside' => (float)($st['outside'] ?? 130), 'freeOver' => (float)($st['freeOver'] ?? 0),
      'hotline' => (string)($st['hotline'] ?? ''), 'email' => (string)($st['email'] ?? ''), 'address' => (string)($st['address'] ?? '')];
    $sms = false; if (inv_shop_lib()) { $sc = ob_sms_cfg(); $sms = !empty($sc['on']) && ($sc['key'] !== '' || $sc['provider'] === 'custom'); }
    inv_json(['orders' => $out, 'statuses' => INV_ORDER_STATUSES, 'store' => $store, 'sms' => $sms]);
  }

  case 'order_status': {   // as the shop's Orders page: stock out from "Confirmed", back in when cancelled, SMS to the customer as set in the shop
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    try { [$before, $after, $warn] = inv_order_status($str($in['doc'] ?? '', 191), $str($in['id'] ?? '', 64), (string)($in['status'] ?? '')); }
    catch (RuntimeException $e) { inv_json(['error' => $e->getMessage()], 409); }
    if (($in['status'] ?? '') === 'Delivered') inv_rm_sync();
    session_write_close();
    inv_json_then(['ok' => true, 'warn' => $warn], function () use ($before, $after) { if (inv_shop_lib()) ob_after_orders($before, $after, true); });
  }

  case 'order_op': {   // everything else the shop's Orders page did: payment, courier, edit, new order, trash, SMS
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $op = (string)($in['op'] ?? ''); $doc = $str($in['doc'] ?? '', 191); $id = $str($in['id'] ?? '', 64); $warn = []; $hook = true;
    try {
      if ($op === 'paid') { $p = !empty($in['paid']); [$before, $after] = inv_order_update($doc, $id, function (&$o) use ($p) { $o['paid'] = $p; }, $p ? 'Payment received' : 'Payment marked unpaid'); }
      elseif ($op === 'ship') {
        $c = $str($in['courier'] ?? '', 60); $k = $str($in['trk'] ?? '', 80); $n = $str($in['adminNote'] ?? '', 1000); $cur = null;
        foreach ((inv_doc('orders', $doc)['list'] ?? []) as $x) if (($x['id'] ?? '') === $id) $cur = $x;
        $h = ($c !== '' || $k !== '') && ($c !== (string)($cur['courier'] ?? '') || $k !== (string)($cur['trk'] ?? '')) ? trim("Courier: $c $k") : '';
        [$before, $after] = inv_order_update($doc, $id, function (&$o) use ($c, $k, $n) { $o['courier'] = $c; $o['trk'] = $k; $o['adminNote'] = $n; }, $h); $hook = false;
      }
      elseif ($op === 'edit' || $op === 'create') {
        $f = (array)($in['o'] ?? []); $items = inv_order_lines((array)($f['items'] ?? []));
        if (!$items) inv_json(['error' => 'An order needs at least one item.'], 422);
        $phone = $str($f['phone'] ?? '', 30); $name = $str($f['name'] ?? '', 120);
        if ($name === '' || !inv_phone($phone)) inv_json(['error' => "Add the customer's name and a valid mobile number."], 422);
        $fields = ['name' => $name, 'phone' => $phone, 'email' => $str($f['email'] ?? '', 190), 'district' => $str($f['district'] ?? '', 60), 'addr' => $str($f['addr'] ?? '', 400),
          'note' => $str($f['note'] ?? '', 400), 'pay' => in_array($f['pay'] ?? '', ['cod', 'bkash', 'nagad'], true) ? $f['pay'] : 'cod', 'trx' => strtoupper($str($f['trx'] ?? '', 40)), 'items' => $items]
          + inv_order_totals($items, (float)($f['ship'] ?? 0), (float)($f['disc'] ?? 0));
        if ($op === 'create') {
          $st = ($f['status'] ?? '') === 'Confirmed' ? 'Confirmed' : 'Pending'; $now = inv_iso(); $by = inv_user_label();
          $id = 'OB-' . inv_next_seq('order', 2001); $doc = 'admin-orders';
          $o = ['id' => $id, 'date' => $now, 'status' => $st, 'source' => 'admin', 'payNo' => '', 'coupon' => ''] + $fields;
          $o['history'] = array_merge([['s' => 'Pending', 'at' => $now, 'by' => $by]], $st !== 'Pending' ? [['s' => $st, 'at' => $now, 'by' => $by]] : []);
          $before = inv_doc('orders', $doc); $after = $before ?? []; $after['list'] = array_merge((array)($after['list'] ?? []), [$o]);
          inv_doc_put('orders', $doc, $after);
          if (in_array($st, INV_COUNTED, true)) $warn = inv_order_stock([], $items, $id, 'new order');
        } else {
          $old = null; [$before, $after, $o] = inv_order_update($doc, $id, function (&$o) use ($fields, &$old) { if (!empty($o['deleted'])) throw new RuntimeException('This order is in the trash. Restore it first.'); $old = $o; $o = array_merge($o, $fields, ['edited' => inv_iso()]); }, 'Order edited');
          if (in_array($o['status'] ?? '', INV_COUNTED, true)) $warn = inv_order_stock((array)($old['items'] ?? []), $items, $id, 'edited');
        }
      }
      elseif ($op === 'trash' || $op === 'restore') {
        $restock = $op === 'trash' && !empty($in['restock']); $was = null;
        [$before, $after, $o] = inv_order_update($doc, $id, function (&$o) use ($op, $restock, &$was) {
          $was = $o; $counted = in_array($o['status'] ?? 'Pending', INV_COUNTED, true);
          if ($op === 'trash') { $o['deleted'] = inv_iso(); $o['restocked'] = $restock && $counted; } else unset($o['deleted'], $o['restocked']);
        }, $op === 'trash' ? 'Moved to trash' . ($restock ? ' (items back in stock)' : '') : 'Restored from trash');
        if ($op === 'trash' && !empty($o['restocked'])) $warn = inv_order_stock((array)$o['items'], [], $id, 'moved to trash');
        if ($op === 'restore' && !empty($was['restocked']) && in_array($was['status'] ?? '', INV_COUNTED, true)) $warn = inv_order_stock([], (array)$was['items'], $id, 'restored');
        $hook = false;
      }
      elseif ($op === 'purge') {
        $d = inv_doc('orders', $doc); if ($d === null) throw new RuntimeException('Order not found.');
        $keep = []; $gone = false; foreach ((array)$d['list'] as $x) { if (($x['id'] ?? '') === $id) { if (empty($x['deleted'])) throw new RuntimeException('Move it to the trash first.'); $gone = true; } else $keep[] = $x; }
        if (!$gone) throw new RuntimeException('Order not found.');
        $d['list'] = $keep; inv_doc_put('orders', $doc, $d); inv_json(['ok' => true]);
      }
      elseif ($op === 'sms') {
        $msg = $str($in['msg'] ?? '', 600); $ph = ''; foreach ((inv_doc('orders', $doc)['list'] ?? []) as $x) if (($x['id'] ?? '') === $id) $ph = (string)($x['phone'] ?? '');
        if ($msg === '' || $ph === '') inv_json(['error' => 'Write the message.'], 422);
        if (!inv_shop_lib()) inv_json(['error' => "The shop's SMS settings were not found."], 409);
        [$ok, $info] = ob_sms_send($ph, $msg, null, false, 'custom', $id);
        inv_json($ok ? ['ok' => true] : ['error' => 'SMS not sent: ' . $info], $ok ? 200 : 409);
      }
      else inv_json(['error' => 'unknown'], 400);
    } catch (RuntimeException $e) { inv_json(['error' => $e->getMessage()], 409); }
    session_write_close();
    inv_json_then(['ok' => true, 'id' => $id, 'doc' => $doc, 'warn' => $warn], function () use ($before, $after, $hook) { if ($hook && inv_shop_lib()) ob_after_orders($before, $after, true); });
  }

  // ---- customers: VIP and sleeping customers ----
  case 'crm_list': {
    require_once __DIR__ . '/orders.php';
    $orders = inv_orders(); inv_offers_sync($orders); inv_rm_sync();
    $off = []; foreach (inv_pdo()->query('SELECT * FROM inv_offers ORDER BY sent_at') as $r) $off[$r['phone']][] = ['kind' => $r['kind'], 'at' => (int)$r['sent_at'], 'via' => $r['via'], 'coupon' => $r['coupon'], 're' => $r['re_oid'], 'reTotal' => (float)$r['re_total'], 'reAt' => $r['re_at'] === null ? null : (int)$r['re_at']];
    $cs = inv_customers($orders); foreach ($cs as &$c) $c['offers'] = $off[$c['phone']] ?? []; unset($c);
    $sms = false; if (inv_shop_lib()) { $sc = ob_sms_cfg(); $sms = !empty($sc['on']) && ($sc['key'] !== '' || $sc['provider'] === 'custom'); }
    inv_json(['customers' => $cs, 'cfg' => inv_crm_cfg(), 'sms' => $sms, 'today' => gmdate('Y-m-d', time() + 6 * 3600)]);
  }

  case 'crm_cfg': {
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $c = inv_crm_cfg(); $n = (array)($in['cfg'] ?? []);
    $c['sleepDays'] = max(14, min(730, (int)($n['sleepDays'] ?? $c['sleepDays'])));
    $c['vipOrders'] = max(2, min(100, (int)($n['vipOrders'] ?? $c['vipOrders'])));
    $c['vipSpent'] = max(0, (float)($n['vipSpent'] ?? $c['vipSpent']));
    foreach (['winback', 'vip'] as $k) { $cp = (array)($n[$k] ?? []);
      $c[$k] = ['type' => in_array($cp['type'] ?? '', ['percent', 'flat', 'ship'], true) ? $cp['type'] : 'percent', 'value' => max(0, (float)($cp['value'] ?? 10)), 'min' => max(0, (float)($cp['min'] ?? 0)), 'days' => max(1, min(90, (int)($cp['days'] ?? 15)))];
      if ($c[$k]['type'] === 'percent' && $c[$k]['value'] > 90) inv_json(['error' => 'A percent discount must be 90 or less.'], 422); }
    foreach (['tplWinback', 'tplVip'] as $k) { $t = $str($n[$k] ?? '', 500); $c[$k] = $t === '' ? INV_CRM_DEFAULT[$k] : $t; if (!str_contains($c[$k], '{code}')) inv_json(['error' => 'Each message must have {code} in it.'], 422); }
    inv_meta_set('inv_crm_cfg', json_encode($c, JSON_UNESCAPED_UNICODE));
    inv_json(['ok' => true, 'cfg' => $c]);
  }

  case 'crm_msg': {
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $ph = inv_phone((string)($in['phone'] ?? '')); if (!$ph) inv_json(['error' => 'Not a valid mobile number.'], 422);
    inv_json(inv_crm_message($ph, $str($in['name'] ?? '', 120), ($in['kind'] ?? '') === 'vip' ? 'vip' : 'winback', !empty($in['coupon'])));
  }

  case 'crm_send': {   // send (SMS) or mark as sent (WhatsApp, call) one offer
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $ph = inv_phone((string)($in['phone'] ?? '')); if (!$ph) inv_json(['error' => 'Not a valid mobile number.'], 422);
    $kind = ($in['kind'] ?? '') === 'vip' ? 'vip' : 'winback'; $via = in_array($in['via'] ?? '', ['sms', 'whatsapp', 'call', 'other'], true) ? $in['via'] : 'other';
    $name = $str($in['name'] ?? '', 120); $msg = $str($in['msg'] ?? '', 600); $code = $str($in['coupon'] ?? '', 32);
    if (!empty($in['make'])) { $m = inv_crm_message($ph, $name, $kind, true); $msg = $m['msg']; $code = $m['code']; }   // bulk: a new coupon and message for this customer
    if ($via === 'sms') {
      if ($msg === '') inv_json(['error' => 'Write the message.'], 422);
      if (!inv_shop_lib()) inv_json(['error' => "The shop's SMS settings were not found."], 409);
      [$ok, $info] = ob_sms_send($ph, $msg, null, false, $kind, '');
      if (!$ok) { if ($code !== '') inv_coupon_off($code); inv_json(['error' => 'SMS not sent: ' . $info], 409); }
    }
    inv_pdo()->prepare('INSERT INTO inv_offers (phone,cname,kind,coupon,via,sent_at,user) VALUES (?,?,?,?,?,?,?)')->execute([$ph, $name, $kind, $code, $via, inv_now(), inv_user_label()]);
    inv_json(['ok' => true, 'code' => $code]);
  }

  // ---- re-order reminders ----
  case 'rm_list': {
    require_once __DIR__ . '/orders.php';
    $sync = inv_rm_sync();
    $rows = inv_pdo()->query("SELECT * FROM inv_reminders WHERE status IN ('wait','sent') OR created > " . (inv_now() - 400 * 86400000) . ' ORDER BY due')->fetchAll();
    foreach ($rows as &$r) { foreach (['id', 'qty', 'delivered', 'days', 'sent_at', 'sent_n', 're_at', 'created'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k]; $r['re_total'] = (float)$r['re_total']; }
    $sms = false; if (inv_shop_lib()) { $c = ob_sms_cfg(); $sms = !empty($c['on']) && ($c['key'] !== '' || $c['provider'] === 'custom'); }
    inv_json(['reminders' => $rows, 'cfg' => inv_rm_cfg(), 'sync' => $sync, 'sms' => $sms, 'today' => gmdate('Y-m-d', time() + 6 * 3600)]);
  }

  case 'rm_cfg': {
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $c = inv_rm_cfg(); $n = (array)($in['cfg'] ?? []);
    $c['before'] = max(0, min(60, (int)($n['before'] ?? $c['before'])));
    $c['maxAge'] = max(30, min(730, (int)($n['maxAge'] ?? $c['maxAge'])));
    $cp = (array)($n['coupon'] ?? []);
    $c['coupon'] = ['on' => !empty($cp['on']), 'type' => in_array($cp['type'] ?? '', ['percent', 'flat', 'ship'], true) ? $cp['type'] : 'percent',
      'value' => max(0, (float)($cp['value'] ?? 10)), 'min' => max(0, (float)($cp['min'] ?? 0)), 'days' => max(1, min(90, (int)($cp['days'] ?? 15)))];
    if ($c['coupon']['type'] === 'percent' && $c['coupon']['value'] > 90) inv_json(['error' => 'A percent discount must be 90 or less.'], 422);
    foreach (['tpl', 'tplNoCode'] as $k) { $t = $str($n[$k] ?? '', 500); if ($t === '') $t = INV_RM_DEFAULT[$k]; $c[$k] = $t; }
    if (!str_contains($c['tpl'], '{code}')) inv_json(['error' => 'The message with a coupon must have {code} in it.'], 422);
    inv_meta_set('inv_rm_cfg', json_encode($c, JSON_UNESCAPED_UNICODE));
    inv_json(['ok' => true, 'cfg' => $c]);
  }

  case 'rm_edit': {   // change how long it lasts / the end date, a note, or close / open a reminder
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $id = (int)($in['id'] ?? 0); $s = inv_pdo()->prepare('SELECT * FROM inv_reminders WHERE id=?'); $s->execute([$id]); $r = $s->fetch(); $s->closeCursor();
    if (!$r) inv_json(['error' => 'Reminder not found.'], 404);
    $set = [];
    if (isset($in['due'])) { $d = (string)$in['due']; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) inv_json(['error' => 'Choose a date.'], 422);
      $set['due'] = $d; $set['days'] = max(1, (int)round((strtotime($d . ' 00:00:00 UTC') - ((int)$r['delivered'] / 1000 + 6 * 3600)) / 86400) + 1); }
    elseif (isset($in['days'])) { $n = (int)$in['days']; if ($n < 1 || $n > 730) inv_json(['error' => 'Days must be between 1 and 730.'], 422);
      $set['days'] = $n; $set['due'] = gmdate('Y-m-d', (int)($r['delivered'] / 1000) + 6 * 3600 + $n * 86400); }
    if (isset($in['note'])) $set['note'] = $str($in['note']);
    if (isset($in['status'])) { $st = (string)$in['status']; if (!in_array($st, ['wait', 'sent', 'closed', 'reordered'], true)) inv_json(['error' => 'bad status'], 400); $set['status'] = $st;
      if ($st === 'closed' && $r['coupon'] !== '') inv_coupon_off($r['coupon']); }
    if ($set) { $set['user'] = inv_user_label(); inv_pdo()->prepare('UPDATE inv_reminders SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($set))) . ' WHERE id=?')->execute([...array_values($set), $id]); }
    if (!empty($in['all']) && isset($set['days']) && $r['qty'] > 0) {   // remember it for the product too: next orders use this
      $iv = inv_doc('inv', $r['pid']) ?? []; $iv['days'] = max(1, (int)round($set['days'] / max(1, (int)$r['qty']))); inv_doc_put('inv', $r['pid'], $iv);
    }
    inv_json(['ok' => true]);
  }

  case 'rm_msg': {   // the message for one reminder (makes its personal coupon when asked)
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $s = inv_pdo()->prepare('SELECT * FROM inv_reminders WHERE id=?'); $s->execute([(int)($in['id'] ?? 0)]); $r = $s->fetch(); $s->closeCursor();
    if (!$r) inv_json(['error' => 'Reminder not found.'], 404);
    inv_json(inv_rm_message($r, !empty($in['coupon'])));
  }

  case 'rm_send': {   // SMS through the shop's gateway, or mark as sent by WhatsApp / phone call
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $s = inv_pdo()->prepare('SELECT * FROM inv_reminders WHERE id=?'); $s->execute([(int)($in['id'] ?? 0)]); $r = $s->fetch(); $s->closeCursor();
    if (!$r) inv_json(['error' => 'Reminder not found.'], 404);
    $via = in_array($in['via'] ?? '', ['sms', 'whatsapp', 'call', 'other'], true) ? $in['via'] : 'other'; $msg = $str($in['msg'] ?? '', 600);
    if (!empty($in['make'])) $msg = inv_rm_message($r, (bool)inv_rm_cfg()['coupon']['on'])['msg'];   // "send all": the usual message, with a coupon as set in Settings
    if ($via === 'sms') {
      if ($msg === '') inv_json(['error' => 'Write the message.'], 422);
      if (!inv_shop_lib()) inv_json(['error' => "The shop's SMS settings were not found."], 409);
      [$ok, $info] = ob_sms_send($r['phone'], $msg, null, false, 'reorder', $r['oid']);
      if (!$ok) inv_json(['error' => 'SMS not sent: ' . $info], 409);
    }
    inv_pdo()->prepare("UPDATE inv_reminders SET status=CASE WHEN status='reordered' THEN status ELSE 'sent' END, sent_at=?, sent_via=?, sent_n=sent_n+1, user=? WHERE id=?")->execute([inv_now(), $via, inv_user_label(), $r['id']]);
    inv_json(['ok' => true]);
  }

  // ---- messages: what customers wrote on the website, and SMS to customers ----
  case 'msg_list': {
    require_once __DIR__ . '/orders.php';
    $done = json_decode((string)inv_meta_get('inv_msg_done'), true) ?: [];
    $msgs = [];
    foreach (inv_docs('messages') as $doc => $d) foreach ((array)($d['list'] ?? []) as $i => $m) {
      if (!is_array($m)) continue;
      $key = inv_msg_key((string)$doc, $m);
      $msgs[] = ['key' => $key, 'doc' => (string)$doc, 'name' => mb_substr((string)($m['name'] ?? ''), 0, 80), 'phone' => mb_substr((string)($m['phone'] ?? ''), 0, 30),
        'text' => mb_substr((string)($m['text'] ?? ''), 0, 2000), 'date' => (string)($m['date'] ?? ''), 'done' => $done[$key] ?? null];
    }
    usort($msgs, fn($a, $b) => strcmp($b['date'], $a['date']));
    $sms = false; $log = []; $month = 0;
    if (inv_shop_lib()) { $c = ob_sms_cfg(); $sms = !empty($c['on']) && ($c['key'] !== '' || $c['provider'] === 'custom');
      $log = array_slice(json_decode((string)ob_meta_get('sms_log'), true) ?: [], 0, 300); $month = (int)(ob_meta_get('sms_n_' . date('Ym')) ?? 0); }
    inv_json(['messages' => $msgs, 'sms' => $sms, 'log' => $log, 'month' => $month, 'statuses' => INV_ORDER_STATUSES, 'tpls' => json_decode((string)inv_meta_get('inv_sms_tpl'), true) ?: []]);
  }
  case 'msg_done': {   // mark a website message as answered (or not)
    if (!$post) break;
    $key = preg_replace('/[^a-f0-9]/', '', (string)($in['key'] ?? '')); if (strlen($key) !== 16) inv_json(['error' => 'bad key'], 400);
    $done = json_decode((string)inv_meta_get('inv_msg_done'), true) ?: [];
    if (!empty($in['done'])) $done[$key] = ['by' => inv_user_label(), 'at' => inv_now(), 'via' => $str($in['via'] ?? '', 20)]; else unset($done[$key]);
    inv_meta_set('inv_msg_done', json_encode($done, JSON_UNESCAPED_UNICODE));
    inv_json(['ok' => true]);
  }
  case 'msg_rcpt': {   // customers to send to: by order status (and how recent), or every customer
    require_once __DIR__ . '/orders.php';
    $st = (string)($in['status'] ?? 'all'); $days = max(0, min(3650, (int)($in['days'] ?? 30)));
    $since = $days ? gmdate('Y-m-d', time() - $days * 86400) : '';
    $out = []; $at = [];
    foreach (inv_orders() as $o) {   // newest first: each number once, with its newest matching order and how many orders match
      if ($st !== 'all' && $o['status'] !== $st) continue;
      if ($since !== '' && substr((string)($o['date'] ?? ''), 0, 10) < $since) continue;
      $ph = inv_phone((string)($o['phone'] ?? '')); if (!$ph) continue;
      if (isset($at[$ph])) { $out[$at[$ph]]['c']++; continue; }
      if (count($out) >= 3000) continue;
      $at[$ph] = count($out); $out[] = ['p' => $ph, 'n' => trim((string)($o['name'] ?? '')), 'o' => (string)$o['id'], 'd' => substr((string)($o['date'] ?? ''), 0, 10), 'c' => 1];
    }
    inv_json(['to' => $out]);
  }
  case 'msg_tpl': {   // saved messages, to use again
    if (!$post) break;
    $t = json_decode((string)inv_meta_get('inv_sms_tpl'), true) ?: [];
    if (($in['op'] ?? '') === 'del') array_splice($t, (int)($in['i'] ?? -1), 1);
    else { $name = $str($in['name'] ?? '', 60); $text = $str($in['text'] ?? '', 480); if ($name === '' || $text === '') inv_json(['error' => 'Give the message a name.'], 422);
      $t = array_values(array_filter($t, fn($x) => ($x['name'] ?? '') !== $name)); array_unshift($t, ['name' => $name, 'text' => $text]); $t = array_slice($t, 0, 50); }
    inv_meta_set('inv_sms_tpl', json_encode(array_values($t), JSON_UNESCAPED_UNICODE)); inv_json(['ok' => true, 'tpls' => array_values($t)]);
  }
  case 'msg_send': {   // your own SMS to one or many customers, a few at a time: [{p: phone, n: name, o: order}]
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    if (!inv_shop_lib()) inv_json(['error' => "The shop's SMS settings were not found."], 409);
    $msg = $str($in['message'] ?? '', 480); if ($msg === '') inv_json(['error' => 'Write a message first.'], 422);
    $to = array_slice((array)($in['to'] ?? []), 0, 25); $res = []; $c = ob_sms_cfg(); $hot = (string)(ob_store()['hotline'] ?? '');
    foreach ($to as $r) { $r = (array)$r; $ph = (string)($r['p'] ?? ''); $o = $str($r['o'] ?? '', 40);
      $text = ob_fill($msg, ['name' => trim((string)($r['n'] ?? '')) ?: 'Customer', 'order' => $o, 'shop' => 'Own Beauty BD', 'hotline' => $hot, 'website' => 'ownbeauty.com.bd']);
      [$ok, $info] = ob_sms_send($ph, $text, $c, true, 'custom', $o); $res[] = ['p' => $ph, 'ok' => $ok, 'info' => $info]; }
    inv_json(['ok' => true, 'results' => $res]);
  }

  // ---- review requests ----
  case 'rv_list': {
    require_once __DIR__ . '/orders.php';
    inv_rm_sync();
    $rows = inv_pdo()->query('SELECT * FROM inv_reviews WHERE created > ' . (inv_now() - 400 * 86400000) . " OR status IN ('wait','sent') ORDER BY due DESC, id DESC")->fetchAll();
    foreach ($rows as &$r) foreach (['id', 'delivered', 'sent_at', 'sent_n', 'reviewed_at', 'created'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k]; unset($r);
    $sms = false; if (inv_shop_lib()) { $c = ob_sms_cfg(); $sms = !empty($c['on']) && ($c['key'] !== '' || $c['provider'] === 'custom'); }
    inv_json(['reviews' => $rows, 'cfg' => inv_rv_cfg(), 'sms' => $sms, 'today' => gmdate('Y-m-d', time() + 6 * 3600)]);
  }
  case 'rv_cfg': {
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $n = (array)($in['cfg'] ?? []); $rw = (array)($n['reward'] ?? []);
    $c = ['on' => !empty($n['on']), 'delay' => max(0, min(30, (int)($n['delay'] ?? 2))),
      'reward' => ['type' => in_array($rw['type'] ?? '', ['percent', 'flat', 'ship'], true) ? $rw['type'] : 'flat', 'value' => max(0, (float)($rw['value'] ?? 100)), 'min' => max(0, (float)($rw['min'] ?? 0)), 'days' => max(1, min(180, (int)($rw['days'] ?? 30)))],
      'tpl' => $str($n['tpl'] ?? '', 500) ?: INV_RV_DEFAULT['tpl']];
    if ($c['reward']['type'] === 'percent' && $c['reward']['value'] > 90) inv_json(['error' => 'A percent discount must be 90 or less.'], 422);
    if (!str_contains($c['tpl'], '{link}')) inv_json(['error' => 'The message must have {link} in it (the review page).'], 422);
    inv_meta_set('inv_review_cfg', json_encode($c, JSON_UNESCAPED_UNICODE));
    foreach (inv_pdo()->query("SELECT id, delivered FROM inv_reviews WHERE status='wait'")->fetchAll() as $r)   // waiting requests follow the new "ask after" days
      inv_pdo()->prepare('UPDATE inv_reviews SET due=? WHERE id=?')->execute([gmdate('Y-m-d', (int)($r['delivered'] / 1000) + 6 * 3600 + $c['delay'] * 86400), $r['id']]);
    inv_json(['ok' => true, 'cfg' => $c]);
  }
  case 'rv_msg': case 'rv_send': case 'rv_edit': {
    if (!$post) break;
    require_once __DIR__ . '/orders.php';
    $s = inv_pdo()->prepare('SELECT * FROM inv_reviews WHERE id=?'); $s->execute([(int)($in['id'] ?? 0)]); $r = $s->fetch(); $s->closeCursor();
    if (!$r) inv_json(['error' => 'Review request not found.'], 404);
    if ($a === 'rv_msg') inv_json(['msg' => inv_rv_message($r), 'link' => inv_review_link($r['oid'])]);
    if ($a === 'rv_edit') { $st = (string)($in['status'] ?? ''); if (!in_array($st, ['wait', 'closed'], true)) inv_json(['error' => 'bad status'], 400);
      inv_pdo()->prepare('UPDATE inv_reviews SET status=?, user=? WHERE id=?')->execute([$st, inv_user_label(), $r['id']]); inv_json(['ok' => true]); }
    if ($r['status'] === 'done') inv_json(['error' => 'This customer has already reviewed the order.'], 409);
    $via = in_array($in['via'] ?? '', ['sms', 'whatsapp', 'call', 'other'], true) ? $in['via'] : 'other';
    $msg = !empty($in['make']) ? inv_rv_message($r) : $str($in['msg'] ?? '', 600);
    if ($via === 'sms') {
      if ($msg === '') inv_json(['error' => 'Write the message.'], 422);
      if (!inv_shop_lib()) inv_json(['error' => "The shop's SMS settings were not found."], 409);
      [$ok, $info] = ob_sms_send($r['phone'], $msg, null, false, 'review', $r['oid']);
      if (!$ok) inv_json(['error' => 'SMS not sent: ' . $info], 409);
    }
    inv_pdo()->prepare("UPDATE inv_reviews SET status='sent', sent_at=?, sent_via=?, sent_n=sent_n+1, user=? WHERE id=?")->execute([inv_now(), $via, inv_user_label(), $r['id']]);
    inv_json(['ok' => true]);
  }

  case 'pdays': {   // how many days one piece of a product lasts ('' = use the guess)
    if (!$post) break;
    $id = $str($in['id'] ?? '', 191); if (inv_doc('products', $id) === null) inv_json(['error' => 'Product not found.'], 404);
    $iv = inv_doc('inv', $id) ?? []; $d = (int)($in['days'] ?? 0);
    if ($d > 0) $iv['days'] = min(730, $d); else unset($iv['days']);
    inv_doc_put('inv', $id, $iv); inv_json(['ok' => true]);
  }

  case 'barcode': {   // give a product its barcode (or remove it)
    if (!$post) break;
    $id = $str($in['id'] ?? '', 191);
    if (inv_doc('products', $id) === null) inv_json(['error' => 'Product not found.'], 404);
    try { inv_set_barcode($id, (string)($in['code'] ?? '')); } catch (RuntimeException $e) { inv_json(['error' => $e->getMessage()], 409); }
    inv_json(['ok' => true]);
  }

  case 'report': {   // sales and profit from the shop's orders, plus purchases and stock losses, for a period
    $tz = new DateTimeZone('Asia/Dhaka');
    $day = fn($v) => preg_match('/^\d{4}-\d\d-\d\d$/', (string)$v) ? (string)$v : null;
    $from = $day($_GET['from'] ?? '') ?? (new DateTime('first day of this month', $tz))->format('Y-m-d');
    $to = $day($_GET['to'] ?? '') ?? (new DateTime('now', $tz))->format('Y-m-d');
    if ($to < $from) [$from, $to] = [$to, $from];
    $counted = ['Confirmed', 'Shipped', 'Delivered'];   // the shop takes these out of stock: they are sales
    $products = inv_docs('products'); $inv = inv_docs('inv');
    $cost = fn($id) => isset($inv[$id]['cost']) && $inv[$id]['cost'] !== '' ? (float)$inv[$id]['cost'] : null;
    $st = []; $days = []; $items = []; $k = ['orders' => 0, 'revenue' => 0, 'goods' => 0, 'disc' => 0, 'ship' => 0, 'units' => 0, 'cogs' => 0, 'nocost' => 0];
    for ($d = new DateTime($from, $tz), $end = new DateTime($to, $tz); $d <= $end; $d->modify('+1 day')) $days[$d->format('Y-m-d')] = ['sales' => 0, 'orders' => 0, 'profit' => 0];
    foreach (inv_docs('orders') as $doc) foreach ((array)($doc['list'] ?? []) as $o) {
      if (!is_array($o) || !empty($o['deleted']) || empty($o['date'])) continue;
      try { $dt = (new DateTime((string)$o['date']))->setTimezone($tz)->format('Y-m-d'); } catch (Throwable $e) { continue; }
      if ($dt < $from || $dt > $to) continue;
      $s = (string)($o['status'] ?? '') ?: 'Pending';
      $st[$s] = $st[$s] ?? ['n' => 0, 'total' => 0]; $st[$s]['n']++; $st[$s]['total'] += (float)($o['total'] ?? 0);
      if (!in_array($s, $counted, true)) continue;
      $goods = 0; $oc = 0;
      foreach ((array)($o['items'] ?? []) as $i) {
        $id = (string)($i['id'] ?? ''); $q = (int)($i['q'] ?? 1); $p = (float)($i['p'] ?? 0); $c = $cost($id);
        $goods += $q * $p; $k['units'] += $q;
        $it = &$items[$id]; $it = $it ?? ['id' => $id, 'n' => isset($products[$id]) ? inv_name($products[$id]) : (string)($i['n'] ?? $id), 'qty' => 0, 'sales' => 0, 'cost' => 0, 'nocost' => false];
        $it['qty'] += $q; $it['sales'] += $q * $p;
        if ($c === null) { $it['nocost'] = true; $k['nocost'] += $q * $p; } else { $it['cost'] += $q * $c; $oc += $q * $c; }
        unset($it);
      }
      $disc = (float)($o['disc'] ?? 0);
      $k['orders']++; $k['revenue'] += (float)($o['total'] ?? 0); $k['goods'] += $goods; $k['disc'] += $disc; $k['ship'] += (float)($o['ship'] ?? 0); $k['cogs'] += $oc;
      $days[$dt]['sales'] += $goods - $disc; $days[$dt]['orders']++; $days[$dt]['profit'] += $goods - $disc - $oc;
    }
    foreach ($items as &$it) { $it['profit'] = $it['nocost'] ? null : round($it['sales'] - $it['cost'], 2); $it['sales'] = round($it['sales'], 2); $it['cost'] = round($it['cost'], 2); } unset($it);
    usort($items, fn($a, $b) => $b['sales'] <=> $a['sales']);
    // profit counts only products that have a purchase price; sales of the others are shown apart
    $k['profit'] = round($k['goods'] - $k['nocost'] - $k['disc'] * ($k['goods'] > 0 ? ($k['goods'] - $k['nocost']) / $k['goods'] : 0) - $k['cogs'], 2);
    $ms = (new DateTime($from, $tz))->getTimestamp() * 1000; $me = ((new DateTime($to, $tz))->getTimestamp() + 86400) * 1000;
    $s = inv_pdo()->prepare('SELECT COALESCE(SUM(total),0) t, COALESCE(SUM(paid),0) p, COUNT(*) n FROM inv_purchases WHERE day>=? AND day<=?'); $s->execute([$from, $to]); $buy = $s->fetch();
    $s = inv_pdo()->prepare('SELECT pid, type, qty, cost FROM inv_moves WHERE created>=? AND created<? AND type IN (\'damage\',\'sale\',\'return\')'); $s->execute([$ms, $me]);
    $loss = ['damage' => ['qty' => 0, 'value' => 0], 'sale' => ['qty' => 0, 'value' => 0], 'return' => ['qty' => 0, 'value' => 0]];
    foreach ($s as $m) { $q = abs((int)$m['qty']); $c = $m['cost'] !== null ? (float)$m['cost'] : ($cost($m['pid']) ?? 0); $loss[$m['type']]['qty'] += $q; $loss[$m['type']]['value'] += $q * $c; }
    $daysOut = []; foreach ($days as $d => $v) $daysOut[] = ['day' => $d] + array_map(fn($x) => round($x, 2), $v);
    inv_json(['from' => $from, 'to' => $to, 'kpi' => array_map(fn($x) => round($x, 2), $k), 'status' => $st, 'days' => $daysOut, 'items' => array_slice($items, 0, 200),
      'purchases' => ['total' => (float)$buy['t'], 'paid' => (float)$buy['p'], 'n' => (int)$buy['n']], 'moves' => $loss]);
  }

  case 'move': {   // stock in, stock out, damaged, return, count correction for one product
    if (!$post) break;
    $id = $str($in['id'] ?? '', 191); $type = (string)($in['type'] ?? ''); $q = (int)($in['qty'] ?? 0); $note = $str($in['note'] ?? '');
    if (!isset(INV_TYPES[$type]) || in_array($type, ['purchase', 'order', 'unorder'], true)) inv_json(['error' => 'Choose what happened.'], 400);
    if ($type === 'adjust' ? $q < 0 : $q <= 0) inv_json(['error' => 'Enter how many.'], 400);
    if ($type === 'damage' && $note === '') inv_json(['error' => 'Write why (for example: expired, broken bottle).'], 400);
    $cost = $num($in['cost'] ?? null);
    try {
      [$b, $af] = inv_stock($id, $type === 'adjust' ? 'set' : 'add', in_array($type, ['in', 'return', 'adjust'], true) ? $q : -$q, $type, $note, null, $type === 'in' ? $cost : null);
      if ($type === 'in' && $cost !== null && $cost > 0 && !empty($in['setCost'])) inv_set_cost($id, $cost);
    } catch (RuntimeException $e) { inv_json(['error' => $e->getMessage()], 409); }
    inv_json(['ok' => true, 'before' => $b, 'after' => $af]);
  }

  case 'moves': {   // stock history, newest first
    require_once __DIR__ . '/orders.php'; inv_order_log_sync();
    $w = []; $args = [];
    if (($pid = (string)($_GET['pid'] ?? '')) !== '') { $w[] = 'pid=?'; $args[] = $pid; }
    if (isset(INV_TYPES[$t = (string)($_GET['type'] ?? '')])) { $w[] = 'type=?'; $args[] = $t; }
    if (preg_match('/^\d{4}-\d\d-\d\d$/', $f = (string)($_GET['from'] ?? ''))) { $w[] = 'created>=?'; $args[] = strtotime("$f 00:00:00") * 1000; }
    if (preg_match('/^\d{4}-\d\d-\d\d$/', $f = (string)($_GET['to'] ?? ''))) { $w[] = 'created<?'; $args[] = (strtotime("$f 00:00:00") + 86400) * 1000; }
    $per = 100; $page = max(1, (int)($_GET['page'] ?? 1));
    $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $s = inv_pdo()->prepare("SELECT COUNT(*) FROM inv_moves$where"); $s->execute($args); $total = (int)$s->fetchColumn();
    $s = inv_pdo()->prepare("SELECT * FROM inv_moves$where ORDER BY created DESC, id DESC LIMIT $per OFFSET " . (($page - 1) * $per)); $s->execute($args);
    $rows = $s->fetchAll(); $names = [];
    if ($rows) { $ids = array_values(array_unique(array_column($rows, 'pid')));
      $s = inv_pdo()->prepare('SELECT id, data FROM ob_docs WHERE col=\'products\' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'); $s->execute($ids);
      foreach ($s as $r) $names[$r['id']] = inv_name(json_decode($r['data'], true) ?: []); }
    foreach ($rows as &$r) { $r['name'] = $names[$r['pid']] ?? '(deleted product)'; foreach (['qty', 'qty_before', 'qty_after', 'created'] as $k) $r[$k] = (int)$r[$k]; $r['cost'] = $r['cost'] === null ? null : (float)$r['cost']; }
    inv_json(['moves' => $rows, 'total' => $total, 'pages' => max(1, (int)ceil($total / $per)), 'types' => INV_TYPES]);
  }

  case 'suppliers': {
    $rows = inv_pdo()->query('SELECT s.*, (SELECT COUNT(*) FROM inv_purchases p WHERE p.supplier_id=s.id) AS n, (SELECT COALESCE(SUM(total),0) FROM inv_purchases p WHERE p.supplier_id=s.id) AS total, (SELECT COALESCE(SUM(total-paid),0) FROM inv_purchases p WHERE p.supplier_id=s.id) AS due FROM inv_suppliers s ORDER BY s.name')->fetchAll();
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['n'] = (int)$r['n']; $r['total'] = (float)$r['total']; $r['due'] = (float)$r['due']; }
    inv_json(['suppliers' => $rows]);
  }

  case 'supplier': {   // add or change a supplier
    if (!$post) break;
    $name = $str($in['name'] ?? '', 120); if ($name === '') inv_json(['error' => 'Write the supplier\'s name.'], 400);
    $v = [$name, $str($in['phone'] ?? '', 40), $str($in['address'] ?? ''), $str($in['note'] ?? '')];
    if ($id = (int)($in['id'] ?? 0)) { inv_pdo()->prepare('UPDATE inv_suppliers SET name=?, phone=?, address=?, note=? WHERE id=?')->execute([...$v, $id]); inv_pdo()->prepare('UPDATE inv_purchases SET supplier=? WHERE supplier_id=?')->execute([$name, $id]); }
    else { inv_pdo()->prepare('INSERT INTO inv_suppliers (name,phone,address,note,created) VALUES (?,?,?,?,?)')->execute([...$v, inv_now()]); $id = (int)inv_pdo()->lastInsertId(); }
    inv_json(['ok' => true, 'id' => $id]);
  }

  case 'supplier_del': {
    if (!$post) break;
    $id = (int)($in['id'] ?? 0);
    $s = inv_pdo()->prepare('SELECT COUNT(*) FROM inv_purchases WHERE supplier_id=?'); $s->execute([$id]);
    if ($s->fetchColumn()) inv_json(['error' => 'This supplier has purchases, so it is kept. You can change its name or details.'], 409);
    inv_pdo()->prepare('DELETE FROM inv_suppliers WHERE id=?')->execute([$id]);
    inv_json(['ok' => true]);
  }

  case 'purchases': {
    $w = ''; $args = [];
    if ($sid = (int)($_GET['supplier'] ?? 0)) { $w = ' WHERE supplier_id=?'; $args[] = $sid; }
    $s = inv_pdo()->prepare("SELECT id, supplier_id, supplier, ref, day, total, paid, note, user, created, items FROM inv_purchases$w ORDER BY day DESC, id DESC LIMIT 500"); $s->execute($args);
    $rows = $s->fetchAll();
    foreach ($rows as &$r) { $it = json_decode($r['items'], true) ?: []; $r['lines'] = count($it); $r['units'] = array_sum(array_column($it, 'qty')); unset($r['items']);
      foreach (['id', 'supplier_id', 'created'] as $k) $r[$k] = (int)$r[$k]; $r['total'] = (float)$r['total']; $r['paid'] = (float)$r['paid']; }
    inv_json(['purchases' => $rows]);
  }

  case 'purchase': {   // one purchase with its lines
    $s = inv_pdo()->prepare('SELECT * FROM inv_purchases WHERE id=?'); $s->execute([(int)($_GET['id'] ?? 0)]); $r = $s->fetch(); $s->closeCursor();
    if (!$r) inv_json(['error' => 'not found'], 404);
    $r['items'] = json_decode($r['items'], true) ?: []; $r['total'] = (float)$r['total']; $r['paid'] = (float)$r['paid']; $r['id'] = (int)$r['id'];
    inv_json(['purchase' => $r]);
  }

  case 'purchase_new': {   // goods bought from a supplier: every line goes into stock
    if (!$post) break;
    $items = []; $total = 0;
    foreach ((array)($in['items'] ?? []) as $it) {
      $id = $str($it['id'] ?? '', 191); $q = (int)($it['qty'] ?? 0); $c = $num($it['cost'] ?? null);
      if ($id === '' && $q === 0) continue;
      $p = inv_doc('products', $id); if ($p === null) inv_json(['error' => 'One of the products was not found. Choose it again from the list.'], 400);
      if ($q <= 0) inv_json(['error' => inv_name($p) . ': enter how many.'], 400);
      if ($c === null || $c < 0) inv_json(['error' => inv_name($p) . ': enter the purchase price (per piece).'], 400);
      $items[] = ['id' => $id, 'n' => inv_name($p), 'qty' => $q, 'cost' => round($c, 2)]; $total += $q * round($c, 2);
    }
    if (!$items) inv_json(['error' => 'Add at least one product.'], 400);
    $day = preg_match('/^\d{4}-\d\d-\d\d$/', (string)($in['day'] ?? '')) ? $in['day'] : date('Y-m-d');
    $sid = (int)($in['supplier_id'] ?? 0); $sname = '';
    if ($sid) { $s = inv_pdo()->prepare('SELECT name FROM inv_suppliers WHERE id=?'); $s->execute([$sid]); $sname = (string)$s->fetchColumn(); if ($sname === '') $sid = 0; }
    $paid = min(max(0, (float)$num($in['paid'] ?? 0)), $total);
    inv_pdo()->prepare('INSERT INTO inv_purchases (supplier_id,supplier,ref,day,items,total,paid,note,user,created) VALUES (?,?,?,?,?,?,?,?,?,?)')
      ->execute([$sid ?: null, $sname, $str($in['ref'] ?? '', 80), $day, json_encode($items, JSON_UNESCAPED_UNICODE), round($total, 2), round($paid, 2), $str($in['note'] ?? ''), inv_user_label(), inv_now()]);
    $pid = (int)inv_pdo()->lastInsertId(); $errors = [];
    foreach ($items as $it) {
      try { inv_stock($it['id'], 'add', $it['qty'], 'purchase', ($sname !== '' ? "From $sname" : 'Purchase') . (($ref = $str($in['ref'] ?? '', 80)) !== '' ? " · $ref" : ''), $pid, $it['cost']);
        if (!empty($in['setCost'])) inv_set_cost($it['id'], $it['cost']); }
      catch (Throwable $e) { $errors[] = $it['n'] . ': ' . ($e instanceof RuntimeException ? $e->getMessage() : 'stock not added'); }
    }
    inv_json(['ok' => !$errors, 'id' => $pid, 'errors' => $errors]);
  }

  case 'purchase_paid': {   // record a payment to the supplier
    if (!$post) break;
    $id = (int)($in['id'] ?? 0); $s = inv_pdo()->prepare('SELECT total FROM inv_purchases WHERE id=?'); $s->execute([$id]); $t = $s->fetchColumn();
    if ($t === false) inv_json(['error' => 'not found'], 404);
    $paid = min(max(0, (float)$num($in['paid'] ?? 0)), (float)$t);
    inv_pdo()->prepare('UPDATE inv_purchases SET paid=? WHERE id=?')->execute([round($paid, 2), $id]);
    inv_json(['ok' => true, 'paid' => $paid]);
  }

  case 'dashboard': {
    $since = (strtotime(date('Y-m-01')) * 1000);
    $q = fn($sql, $args = []) => (function () use ($sql, $args) { $s = inv_pdo()->prepare($sql); $s->execute($args); return $s; })();
    $moves = $q('SELECT type, SUM(qty) AS q, COUNT(*) AS n FROM inv_moves WHERE created>=? GROUP BY type', [$since])->fetchAll();
    $buy = $q('SELECT COALESCE(SUM(total),0) AS t, COUNT(*) AS n FROM inv_purchases WHERE day>=?', [date('Y-m-01')])->fetch();
    $due = (float)$q('SELECT COALESCE(SUM(total-paid),0) FROM inv_purchases')->fetchColumn();
    require_once __DIR__ . '/orders.php'; inv_rm_sync(); $cfg = inv_rm_cfg(); $ost = [];
    foreach (inv_orders() as $o) $ost[$o['status']] = ($ost[$o['status']] ?? 0) + 1;
    $rmDue = (int)$q("SELECT COUNT(*) FROM inv_reminders WHERE status='wait' AND due<=?", [gmdate('Y-m-d', time() + 6 * 3600 + (int)$cfg['before'] * 86400)])->fetchColumn();
    $recent = $q('SELECT * FROM inv_moves ORDER BY created DESC, id DESC LIMIT 12')->fetchAll();
    $names = []; foreach ($recent as $r) $names[$r['pid']] = 1;
    if ($names) { $ids = array_keys($names); $s = $q('SELECT id, data FROM ob_docs WHERE col=\'products\' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids); foreach ($s as $r) $names[$r['id']] = inv_name(json_decode($r['data'], true) ?: []); }
    foreach ($recent as &$r) { $r['name'] = is_string($names[$r['pid']] ?? null) ? $names[$r['pid']] : '(deleted product)'; foreach (['qty', 'qty_before', 'qty_after', 'created'] as $k) $r[$k] = (int)$r[$k]; }
    inv_json(['orders' => $ost, 'rmDue' => $rmDue, 'month' => ['moves' => $moves, 'bought' => (float)$buy['t'], 'purchases' => (int)$buy['n']], 'due' => $due, 'recent' => $recent, 'types' => INV_TYPES]);
  }

  // ---- staff accounts (owner only): the same accounts and permissions as the shop admin ----
  case 'users': {
    $rows = inv_pdo()->query("SELECT id, role, name, email, phone, username, active, created FROM ob_users WHERE role IN ('owner','admin') ORDER BY CASE role WHEN 'owner' THEN 0 ELSE 1 END, id")->fetchAll();
    $all = inv_perms_all();
    $out = array_map(fn($r) => ['id' => (int)$r['id'], 'role' => $r['role'], 'name' => (string)$r['name'], 'email' => (string)$r['email'], 'phone' => (string)$r['phone'], 'username' => (string)$r['username'],
      'active' => (int)$r['active'], 'created' => (int)$r['created'], 'perms' => inv_perms($r), 'me' => (int)$r['id'] === (int)$u['id']], $rows);
    inv_json(['users' => $out, 'permList' => ['shop' => INV_SHOP_PERMS, 'inv' => INV_PERMS]]);
  }
  case 'user_add': {
    if (!$post) break;
    $name = $str($in['name'] ?? '', 80); $email = strtolower($str($in['email'] ?? '', 190)); $pw = (string)($in['password'] ?? '');
    if ($name === '') inv_json(['error' => "Write the staff member's name."], 422);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) inv_json(['error' => 'A valid email address is needed: they log in with it and reset their password with it.'], 422);
    if (strlen($pw) < 10) inv_json(['error' => 'The password needs at least 10 characters.'], 422);
    $s = inv_pdo()->prepare('SELECT id FROM ob_users WHERE email=?'); $s->execute([$email]); $ex = $s->fetch(); $s->closeCursor();
    if ($ex) inv_json(['error' => 'This email already has an account.'], 409);
    inv_pdo()->prepare('INSERT INTO ob_users (role,name,email,pass,created) VALUES (?,?,?,?,?)')->execute(['admin', $name, $email, password_hash($pw, PASSWORD_DEFAULT), inv_now()]);
    $s = inv_pdo()->prepare('SELECT id FROM ob_users WHERE email=?'); $s->execute([$email]); $id = (int)$s->fetchColumn(); $s->closeCursor();
    inv_perms_save($id, $in['shop'] ?? [], $in['inv'] ?? []);
    inv_mail($email, 'Your Own Beauty BD staff account', "Hello $name,\n\nYou now have a staff account at Own Beauty BD. Log in with this email address:\n\nInventory: " . inv_self_url() . "\nShop admin: " . rtrim(SHOP_URL, '/') . "/login.php\n\nThe password was set by the person who added you. If you forget it, use \"Forgot password?\" on the login page.\n\nOwn Beauty BD");
    inv_json(['ok' => true]);
  }
  case 'user_perms': case 'user_active': case 'user_pass': case 'user_del': {
    if (!$post) break;
    $s = inv_pdo()->prepare('SELECT * FROM ob_users WHERE id=?'); $s->execute([(int)($in['id'] ?? 0)]); $t = $s->fetch(); $s->closeCursor();
    if (!$t || !in_array($t['role'], ['owner', 'admin'], true)) inv_json(['error' => 'Account not found.'], 404);
    if ($t['role'] === 'owner') inv_json(['error' => 'Owner accounts always have full access and cannot be changed here.'], 403);
    if ((int)$t['id'] === (int)$u['id']) inv_json(['error' => 'You cannot change your own account here.'], 403);
    if ($a === 'user_perms') { inv_perms_save((int)$t['id'], $in['shop'] ?? [], $in['inv'] ?? []); inv_json(['ok' => true, 'perms' => inv_perms($t)]); }
    if ($a === 'user_active') { inv_pdo()->prepare('UPDATE ob_users SET active=? WHERE id=?')->execute([empty($in['active']) ? 0 : 1, $t['id']]); inv_json(['ok' => true]); }
    if ($a === 'user_pass') { $pw = (string)($in['password'] ?? ''); if (strlen($pw) < 10) inv_json(['error' => 'The password needs at least 10 characters.'], 422);
      inv_pdo()->prepare('UPDATE ob_users SET pass=?, reset_hash=NULL, reset_exp=NULL WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $t['id']]); inv_json(['ok' => true]); }
    inv_pdo()->prepare('DELETE FROM ob_users WHERE id=?')->execute([$t['id']]);
    $all = inv_perms_all(); unset($all[(string)$t['id']]); inv_meta_set('staff_perms', json_encode($all));
    inv_json(['ok' => true]);
  }

  case 'me':
    inv_json_then(['user' => ['name' => inv_user_label(), 'role' => $u['role']], 'perms' => inv_perms($u)['inv'], 'owner' => $u['role'] === 'owner', 'newmsg' => inv_can('customers') ? inv_msg_new() : 0, 'types' => INV_TYPES, 'low' => INV_LOW, 'shop' => SHOP_URL, 'version' => (string)(inv_meta_get('inv_version') ?? '')], function () { session_write_close(); require_once __DIR__ . '/wholesale.php'; ws_maybe_sync(); });
  }
  inv_json(['error' => 'unknown action'], 400);
} catch (Throwable $e) {
  error_log('Own Beauty Inventory API: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
  inv_json(['error' => 'Something went wrong on the server. Try again.'], 500);
}
