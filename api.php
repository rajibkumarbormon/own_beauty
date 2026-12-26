<?php
// Own Beauty BD — store API used by the website (ob-runtime.js).
define('OB', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/notify.php';

const OB_COLS = ['products', 'config', 'coupons', 'pages', 'orders', 'messages', 'reviews', 'pdesc', 'inv'];
const OB_PRIVATE = ['orders', 'messages', 'inv'];   // only the admin (or the owner of the document) can read these (inv: purchase and wholesale prices)
const OB_SELF_WRITE = ['orders', 'messages', 'reviews']; // a visitor may write only the document named after them

function ob_path(string $p): array {
  $parts = explode('/', $p);
  if (count($parts) !== 2 || !in_array($parts[0], OB_COLS, true) || !preg_match('/^[A-Za-z0-9_.:@+~-]{1,190}$/', $parts[1]) || $parts[1][0] === '.') ob_json(['error' => 'bad path'], 400);
  return $parts;
}

$a = $_GET['a'] ?? '';
try {
  if ($a === 'blob') {               // serve an uploaded picture: /_blob/<id>
    $id = $_GET['id'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) { http_response_code(404); exit; }
    foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'] as $ext => $type) {
      $f = __DIR__ . "/uploads/$id.$ext";
      if (is_file($f)) { header("Content-Type: $type"); header('Cache-Control: public, max-age=31536000, s-maxage=86400, immutable'); header('X-Content-Type-Options: nosniff'); readfile($f); exit; }
    }
    http_response_code(404); exit;
  }

  ob_schema();
  $visitor = ob_uid();
  $me = ob_current_user();
  $uid = $me ? 'u_' . $me['id'] : $visitor;
  $admin = ob_is_admin();
  // staff permissions (Admin → Users & admins): which parts of the admin this account may use
  $perm = $me ? ob_perms($me) : ($admin ? ob_perms(['id' => 0, 'role' => 'owner']) : ['shop' => [], 'inv' => []]);
  $can = fn(string ...$k) => $admin && (bool)array_intersect($k, $perm['shop']);
  $isOwner = $admin && (!$me || $me['role'] === 'owner');
  $colPerm = function (string $c, string $id = '') { return ['products' => ['products', 'orders'], 'pdesc' => ['products'], 'reviews' => ['products'], 'inv' => ['products'],
    'coupons' => ['coupons'], 'orders' => ['orders'], 'messages' => ['customers'], 'pages' => ['design'], 'config' => [$id === 'home' ? 'design' : 'settings']][$c] ?? ['settings']; };
  $deny = fn() => ob_json(['error' => 'You do not have access to this part of the admin. Ask the shop owner.'], 403);
  $in = ($_SERVER['REQUEST_METHOD'] === 'POST') ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
  $post = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_X_OB'] ?? '') === '1';
  $str = fn($k, $n = 200) => mb_substr(trim((string)($in[$k] ?? '')), 0, $n);

  if ($a === 'orderno') {             // the next order number: OB-2001, OB-2002 …
    if (!$admin && ob_rate_hit('orderno' . ob_ip(), 20, 3600)) ob_json(['error' => 'Too many tries. Please call us to order.'], 429);
    ob_json(['id' => 'OB-' . ob_next_seq('order', 2001)]);
  }
  if ($a === 'capiev') {              // the same shopping steps the browser Pixel sees, sent again from this server (Meta removes the double)
    $ev = $str('ev', 30);
    if (!$post || !in_array($ev, ['ViewContent', 'AddToCart', 'InitiateCheckout'], true)) ob_json(['error' => 'bad event'], 400);
    if (ob_rate_hit('capiev' . ob_ip(), 300, 3600)) ob_json(['ok' => false]);
    $eid = preg_replace('/[^A-Za-z0-9_.-]/', '', $str('id', 64)); $url = $str('url', 400);
    if (strpos($url, rtrim(SITE_URL, '/') . '/') !== 0) $url = '';
    $items = array_slice(array_values(array_filter((array)($in['items'] ?? []), 'is_array')), 0, 50);
    $ct = array_map(fn($i) => ['id' => mb_substr((string)($i['id'] ?? ''), 0, 60), 'quantity' => max(1, (int)($i['q'] ?? 1)), 'item_price' => (float)($i['p'] ?? 0)], $items);
    $am = is_array($in['am'] ?? null) ? $in['am'] : [];
    $amv = fn($k, $n) => mb_substr(trim((string)($am[$k] ?? '')), 0, $n);
    $user = $me ? ['phone' => $me['phone'] ?? '', 'email' => $me['email'] ?? '', 'name' => $me['name'] ?? '', 'id' => $me['id']]
      : ['phone' => $amv('ph', 20), 'email' => filter_var($amv('em', 120), FILTER_VALIDATE_EMAIL) ?: '', 'name' => $amv('fn', 60), 'city' => $amv('ct', 40)];
    ob_json_then(['ok' => true], fn() => ob_capi($ev, $user, ['currency' => 'BDT', 'value' => round((float)($in['value'] ?? 0), 2), 'content_type' => 'product',
      'content_ids' => array_column($ct, 'id'), 'contents' => $ct, 'num_items' => array_sum(array_column($ct, 'quantity'))], $eid ?: strtolower($ev) . '_' . bin2hex(random_bytes(6)), null, 'website', $url));
  }
  if ($a === 'track') {               // order tracking by order number or mobile number; shows no name or address
    if (!$admin && ob_rate_hit('track' . ob_ip(), 30, 3600)) ob_json(['error' => 'Too many searches. Please try again later or call us.'], 429);
    $q = strtoupper(trim((string)($in['q'] ?? ''))); $digits = preg_replace('/\D/', '', $q);
    $byPhone = (bool)preg_match('/^(?:88)?(01[3-9]\d{8})$/', $digits, $pm) && !preg_match('/^OB/', $q);
    $want = $byPhone ? $pm[1] : preg_replace('/\s+/', '', $q);
    if (!$byPhone && $want !== '' && !preg_match('/^OB/', $want) && ctype_digit($want)) $want = 'OB-' . $want;   // "2001" also works
    $hits = [];
    foreach (ob_pdo()->query("SELECT data FROM ob_docs WHERE col='orders'") as $r) {
      foreach ((json_decode($r['data'], true)['list'] ?? []) as $o) {
        $ph = preg_replace('/\D/', '', (string)($o['phone'] ?? '')); $ph = substr($ph, -11);
        $id = strtoupper((string)($o['id'] ?? ''));
        if (!empty($o['deleted'])) continue;
        if ($byPhone ? $ph === $want : ($id === $want || str_replace('-', '', $id) === str_replace('-', '', $want))) $hits[] = $o;
      }
    }
    usort($hits, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')));
    $mask = function ($o) {
      $ph = preg_replace('/\D/', '', (string)($o['phone'] ?? '')); $n = trim((string)($o['name'] ?? ''));
      return ['id' => $o['id'] ?? '', 'date' => $o['date'] ?? '', 'status' => $o['status'] ?? 'Pending', 'total' => $o['total'] ?? 0, 'pay' => $o['pay'] ?? '', 'paid' => !empty($o['paid']),
        'district' => $o['district'] ?? '', 'courier' => $o['courier'] ?? '', 'trk' => $o['trk'] ?? '',
        'name' => $n !== '' ? mb_substr($n, 0, 1) . str_repeat('•', max(2, min(6, mb_strlen($n) - 1))) : '', 'phone' => strlen($ph) >= 11 ? substr($ph, -11, 3) . '•••••' . substr($ph, -3) : '',
        'items' => array_map(fn($i) => ['n' => (string)($i['n'] ?? ''), 'q' => (int)($i['q'] ?? 1)], (array)($o['items'] ?? [])),
        'history' => array_values(array_map(fn($h) => ['s' => (string)($h['s'] ?? ''), 'at' => (string)($h['at'] ?? '')], array_filter((array)($o['history'] ?? []), fn($h) => in_array($h['s'] ?? '', ['Pending', 'Confirmed', 'Packaging', 'Shipped', 'Delivered', 'Cancelled', 'Returning', 'Returned'], true))))];
    };
    ob_json(['ok' => true, 'byPhone' => $byPhone, 'orders' => array_map($mask, array_slice($hits, 0, 5))]);
  }
  if ($a === 'me') { $sc = ob_sms_cfg();
    // after answering, keep wholesale prices and stock fresh when a sync is due (the visitor does not wait for it).
    // Wholesale sync lives in the inventory app (the inventory/ folder of this site, Admin → Inventory).
    ob_json_then(['uid' => $uid, 'admin' => $admin, 'perms' => $admin ? $perm['shop'] : [], 'invPerms' => $admin ? $perm['inv'] : [], 'owner' => $isOwner, 'user' => ob_public_user($me), 'otp' => ['register' => $sc['on'] && $sc['otpRegister'], 'reset' => $sc['on'] && $sc['otpReset']]],
      function () { session_write_close(); $d = __DIR__ . '/inventory'; if (is_file($d . '/wholesale.php')) { require_once $d . '/wholesale.php'; ws_maybe_sync(); }
        require_once __DIR__ . '/courier.php'; ob_cour_maybe_sync(); }); }

  // ---- one-time codes by SMS ----
  if ($a === 'otpsend' || $a === 'otpreset') {
    if (!$post) ob_json(['error' => 'bad request'], 400);
    $sc = ob_sms_cfg(); $phone = ob_norm_phone($str('phone', 30));
    if (!$phone) ob_json(['error' => 'Please give a valid Bangladeshi mobile number, like 01712345678.'], 422);
    if ($a === 'otpsend') {
      $purpose = $str('purpose', 20);
      if (!in_array($purpose, ['register', 'reset'], true) || !$sc['on'] || ($purpose === 'register' && !$sc['otpRegister']) || ($purpose === 'reset' && !$sc['otpReset'])) ob_json(['error' => 'SMS codes are turned off.'], 400);
      if (ob_rate_hit('otp' . $phone, 3, 900) || ob_rate_hit('otpip' . ob_ip(), 8, 3600)) ob_json(['error' => 'Too many codes asked. Please wait 15 minutes.'], 429);
      $u = ob_user_by('phone', $phone);
      if ($purpose === 'register' && $u) ob_json(['error' => 'An account with this mobile number already exists. Please log in.'], 409);
      if ($purpose === 'reset' && (!$u || !$u['active'])) ob_json(['ok' => true]); // same answer, so numbers can't be checked
      [$ok] = ob_otp_send($phone, $purpose);
      if (!$ok) ob_json(['error' => 'Could not send the SMS right now. Please try again or contact us.'], 502);
      ob_json(['ok' => true]);
    }
    if (ob_rate_hit('otpchk' . ob_ip(), 15, 900)) ob_json(['error' => 'Too many tries. Please wait 15 minutes.'], 429);
    $u = ob_user_by('phone', $phone); $pw = (string)($in['password'] ?? '');
    if (!$u || !ob_otp_check($phone, 'reset', $str('code', 10))) ob_json(['error' => 'That code is wrong or has expired.'], 422);
    if (strlen($pw) < (ob_is_staff($u) ? 10 : 6)) ob_json(['error' => 'Password needs at least 6 characters.'], 422);
    ob_set_password((int)$u['id'], $pw); $u = ob_user((int)$u['id']); ob_merge_visitor($visitor, $u); ob_sign_in($u);
    ob_json(['ok' => true]);
  }

  // ---- incomplete orders: the checkout form sends the name, mobile and bag while the customer types ----
  if ($a === 'draft') {
    if (!$post) ob_json(['error' => 'bad request'], 400);
    require_once __DIR__ . '/courier.php';
    $ph = ob_cour_phone($str('phone', 20));
    if (!preg_match('/^01[3-9]\d{8}$/', $ph)) ob_json(['ok' => false]);
    if (ob_rate_hit('draft' . ob_ip(), 40, 3600)) ob_json(['ok' => false]);
    $items = array_slice(array_values(array_filter((array)($in['items'] ?? []), 'is_array')), 0, 30);
    $items = array_map(fn($i) => ['id' => mb_substr((string)($i['id'] ?? ''), 0, 60), 'n' => mb_substr((string)($i['n'] ?? ''), 0, 150), 'p' => (float)($i['p'] ?? 0), 'q' => max(1, min(99, (int)($i['q'] ?? 1))), 'shade' => mb_substr((string)($i['shade'] ?? ''), 0, 60)], $items);
    $L = array_values(array_filter(ob_inc_list(), fn($x) => ($x['phone'] ?? '') !== $ph));
    array_unshift($L, ['phone' => $ph, 'name' => $str('name', 80), 'email' => $str('email', 120), 'addr' => $str('addr', 300), 'district' => $str('district', 60), 'note' => $str('note', 200),
      'items' => $items, 'total' => (float)($in['total'] ?? 0), 'at' => gmdate('c'), 'ip' => ob_ip(), 'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160)]);
    ob_inc_save($L); ob_json(['ok' => true]);
  }

  // ---- admin: couriers, fraud check, incomplete orders, staff names ----
  if (in_array($a, ['courcfg', 'coursend', 'courtrack', 'coursync', 'fraud', 'inclist', 'incdel', 'staffnames'], true)) {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if (!$can('orders')) $deny();
    require_once __DIR__ . '/courier.php';
    if ($a === 'staffnames') {
      $rows = ob_pdo()->query("SELECT id, name, username, email, role FROM ob_users WHERE role IN ('owner','admin') AND active=1 ORDER BY id")->fetchAll();
      ob_json(['staff' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => trim((string)$r['name']) ?: ((string)$r['username'] ?: (string)$r['email'])], $rows), 'me' => $me ? (int)$me['id'] : 0]);
    }
    if ($a === 'courcfg') {
      if ((!empty($in['save']) || !empty($in['test'])) && !$isOwner) ob_json(['error' => 'Only the shop owner can open Courier & fraud API.'], 403);
      if (!empty($in['save'])) $c = ob_cour_save((array)($in['cfg'] ?? [])); else $c = ob_cour_cfg();
      $ready = []; foreach (OB_COUR_NAMES as $k => $n) $ready[$k] = ob_cour_ready($c, $k);
      // staff: only which couriers are connected and whether fraud check works (for the Orders page), never the settings
      if (!$isOwner) ob_json(['ready' => $ready, 'names' => OB_COUR_NAMES, 'fraud' => ($ready['steadfast'] && !empty($c['sfScore'])) || trim((string)($c['bdcourier']['key'] ?? '')) !== '', 'owner' => false]);
      $test = null;
      if (!empty($in['test']) && isset(OB_COUR_NAMES[$in['test']])) {   // check the keys without booking anything
        $p = (string)$in['test'];
        if (!$ready[$p]) $test = ['ok' => false, 'error' => 'Fill in all the fields first.'];
        elseif ($p === 'steadfast') { [$code, $j, $raw] = ob_jhttp('GET', 'https://portal.packzy.com/api/v1/get_balance', ob_cour_headers($c, $p)); $test = isset($j['current_balance']) ? ['ok' => true, 'info' => 'Connected. Balance ৳' . $j['current_balance']] : ['ok' => false, 'error' => ob_cour_err($code, $j, $raw)]; }
        elseif ($p === 'pathao') { [$tok, $e] = ob_pathao_token($c, true); if ($tok === '') $test = ['ok' => false, 'error' => $e];
          else { [$code, $j, $raw] = ob_jhttp('GET', ob_pathao_base($c) . '/aladdin/api/v1/stores', ['Authorization' => 'Bearer ' . $tok]); $st = $j['data']['data'] ?? $j['data'] ?? null;
            $test = is_array($st) ? ['ok' => true, 'info' => 'Connected. Stores: ' . implode(', ', array_map(fn($x) => ($x['store_id'] ?? '?') . ' = ' . ($x['store_name'] ?? ''), array_slice(array_filter($st, 'is_array'), 0, 6)))] : ['ok' => false, 'error' => ob_cour_err($code, $j, $raw)]; } }
        else { [$code, $j, $raw] = ob_jhttp('GET', ob_carrybee_base($c) . '/api/v2/stores', ob_cour_headers($c, $p)); $st = $j['data']['stores'] ?? null;
          $test = is_array($st) ? ['ok' => true, 'info' => 'Connected. Stores: ' . implode(', ', array_map(fn($x) => ($x['id'] ?? '?') . ' = ' . ($x['name'] ?? ''), array_slice($st, 0, 6)))] : ['ok' => false, 'error' => ob_cour_err($code, $j, $raw)]; }
      }
      ob_json(['owner' => true, 'cfg' => ob_cour_public($c), 'ready' => $ready, 'names' => OB_COUR_NAMES, 'sync' => json_decode((string)(ob_meta_get('cour_sync') ?? ''), true) ?: null, 'test' => $test, 'log' => json_decode((string)(ob_meta_get('cour_log') ?? ''), true) ?: []]);
    }
    if ($a === 'coursend') {   // book one order with a courier
      $p = $str('courier', 20); $id = $str('id', 40); $doc = $str('doc', 80);
      $cur = ob_get('orders', $doc); $o = null; foreach (($cur['list'] ?? []) as $x) if (($x['id'] ?? '') === $id) $o = $x;
      if (!$o) ob_json(['error' => 'Order not found'], 404);
      if (!empty($o['cid'])) ob_json(['error' => "$id is already with " . (OB_COUR_NAMES[$o['cour'] ?? ''] ?? 'a courier') . " ({$o['cid']})."], 409);
      if (!empty($o['deleted']) || in_array($o['status'] ?? 'Pending', ['Cancelled', 'Returning', 'Returned', 'Delivered'], true)) ob_json(['error' => "$id is " . strtolower($o['status'] ?? 'closed') . '.'], 409);
      if (ob_rate_hit('coursend' . $id, 4, 600)) ob_json(['error' => 'Too many tries for this order. Wait 10 minutes.'], 429);
      $r = ob_cour_book($p, $o);
      ob_cour_log($id, $p, (bool)$r['ok'], $r['ok'] ? ('Sent · ' . ($r['trk'] ?: $r['cid'])) : (string)$r['error']);
      if (!$r['ok']) ob_json(['error' => $r['error']], 422);
      $name = $me ? (trim((string)($me['name'] ?? '')) ?: 'admin') : 'admin';
      $hit = ob_order_patch($doc, $id, function (&$x) use ($p, $r) { $x['cour'] = $p; $x['courier'] = OB_COUR_NAMES[$p]; $x['cid'] = $r['cid']; $x['trk'] = $r['trk'] ?: $r['cid'];
        $x['cstatus'] = $r['cstatus'] ?? ''; $x['csent'] = gmdate('c'); $x['csync'] = time(); if (!empty($r['fee'])) $x['cfee'] = $r['fee']; $x['status'] = 'Shipped'; }, $name);
      ob_json(['ok' => true, 'order' => $hit]);
    }
    if ($a === 'courtrack') {   // ask the courier about one parcel now
      $f = ob_order_find($str('id', 40)); if (!$f || empty($f[1]['cid'])) ob_json(['error' => 'This order is not with a courier.'], 404);
      $r = ob_cour_track((string)$f[1]['cour'], (string)$f[1]['cid']); if (!$r['ok']) ob_json(['error' => $r['error']], 422);
      $hit = ob_order_patch($f[0], $f[1]['id'], function (&$o) use ($r) { $o['cstatus'] = $r['raw']; $o['csync'] = time(); if ($r['st'] && in_array($o['status'] ?? '', ['Shipped', 'Packaging', 'Confirmed', 'On Hold', 'Pending'], true)) $o['status'] = $r['st']; }, 'courier');
      ob_json(['ok' => true, 'raw' => $r['raw'], 'order' => $hit]);
    }
    if ($a === 'coursync') ob_json(['ok' => true] + ob_cour_sync(25, 40));
    if ($a === 'fraud') ob_json(ob_fraud($str('phone', 20), !empty($in['fresh']), !empty($in['auto'])));
    if ($a === 'inclist') ob_json(['list' => ob_inc_list()]);
    if ($a === 'incdel') { $ph = ob_cour_phone($str('phone', 20)); ob_inc_save(array_filter(ob_inc_list(), fn($x) => ($x['phone'] ?? '') !== $ph)); ob_json(['ok' => true, 'list' => ob_inc_list()]); }
  }

  // ---- admin: SMS and tracking settings (secrets stay on the server) ----
  if ($a === 'upinfo') {   // Admin → SMS management → Website down alert
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    $c = ob_up_cfg();
    if (!empty($in['save'])) {
      $nums = trim(mb_substr((string)($in['numbers'] ?? ''), 0, 200));
      foreach (array_filter(preg_split('/[\s,]+/', $nums)) as $n) if (!ob_sms_number($n)) ob_json(['error' => "$n is not a Bangladeshi mobile number"], 422);
      $c = ['on' => !empty($in['on']), 'numbers' => $nums]; ob_meta_set('up_cfg', json_encode($c));
    }
    $test = null;
    if (!empty($in['test'])) $test = ob_up_send('Own Beauty BD: test of the website-down SMS alert. If you got this, alerts will reach you.', 'uptime-test');
    $sms = ob_sms_cfg();
    ob_json(['on' => (bool)$c['on'], 'numbers' => (string)$c['numbers'], 'to' => ob_up_numbers($c), 'last' => (int)(ob_meta_get('up_last') ?? 0),
      'log' => json_decode((string)(ob_meta_get('up_log') ?? ''), true) ?: [], 'gateway' => ['provider' => $sms['provider'], 'hasKey' => ($sms['key'] ?? '') !== ''], 'test' => $test]);
  }

  if (in_array($a, ['smscfg', 'smstest', 'smsbalance', 'smsbalset', 'smssend', 'smshist', 'smsmove', 'smsdelete', 'trackcfg', 'capitest'], true)) {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if (!$can(in_array($a, ['trackcfg', 'capitest'], true) ? 'settings' : 'sms')) $deny();
    if ($a === 'smscfg') {
      $c = ob_sms_cfg();
      if (array_key_exists('setOn', $in)) { $c['on'] = !empty($in['setOn']); ob_meta_set('sms_cfg', json_encode($c, JSON_UNESCAPED_UNICODE)); }   // master switch: saved at once
      elseif (!empty($in['save'])) {
        $n = (array)($in['cfg'] ?? []);
        foreach (['on','otpRegister','otpReset','orderCustomer','adminAlert','paid','review'] as $k) $c[$k] = !empty($n[$k]);
        $c['provider'] = in_array($n['provider'] ?? '', ['barta','bulksmsbd','smsnetbd','greenweb','custom'], true) ? $n['provider'] : 'bulksmsbd';
        foreach (['user' => 100, 'sender' => 40, 'url' => 600, 'okText' => 60, 'adminNumbers' => 200] as $k => $len) $c[$k] = mb_substr(trim((string)($n[$k] ?? '')), 0, $len);
        $c['method'] = ($n['method'] ?? '') === 'POST' ? 'POST' : 'GET';
        if (trim((string)($n['key'] ?? '')) !== '') $c['key'] = trim((string)$n['key']);
        if ((string)($n['pass'] ?? '') !== '') $c['pass'] = (string)$n['pass'];
        if (!empty($n['clearKey'])) { $c['key'] = ''; $c['pass'] = ''; }
        foreach (array_keys(OB_SMS_DEFAULT['status']) as $st) $c['status'][$st] = !empty($n['status'][$st]);
        foreach (array_keys(OB_SMS_DEFAULT['tpl']) as $k) { $t = trim((string)($n['tpl'][$k] ?? '')); $c['tpl'][$k] = $t !== '' ? mb_substr($t, 0, 480) : OB_SMS_DEFAULT['tpl'][$k]; }
        if (strpos($c['tpl']['otp'], '{code}') === false) ob_json(['error' => 'The OTP message must contain {code}.'], 422);
        ob_meta_set('sms_cfg', json_encode($c, JSON_UNESCAPED_UNICODE));
      }
      $pub = $c; $pub['hasKey'] = $c['key'] !== ''; $pub['keyHint'] = $c['key'] ? str_repeat('•', 6) . substr($c['key'], -4) : ''; $pub['key'] = ''; $pub['hasPass'] = $c['pass'] !== ''; $pub['pass'] = '';
      ob_json(['cfg' => $pub, 'bal' => ob_sms_own_balance(), 'defaults' => OB_SMS_DEFAULT['tpl'], 'log' => ob_sms_rows([], 50), 'total' => ob_sms_counts()['all'],
        'month' => (int)(ob_meta_get('sms_n_' . date('Ym')) ?? 0), 'lastMonth' => (int)(ob_meta_get('sms_n_' . date('Ym', strtotime('first day of last month'))) ?? 0)]);
    }
    if ($a === 'smstest') { [$ok, $info] = ob_sms_send($str('phone', 30), $str('message', 480) ?: 'Test SMS from Own Beauty BD', null, true, 'test'); ob_json(['ok' => $ok, 'info' => $info]); }
    if ($a === 'smssend') {   // your own message to one or many customers, a few at a time: [{p: phone, n: name, o: order}]
      $msg = mb_substr(trim((string)($in['message'] ?? '')), 0, 480); if ($msg === '') ob_json(['error' => 'Write a message first.'], 422);
      $to = array_slice((array)($in['to'] ?? []), 0, 25); $res = []; $c = ob_sms_cfg();
      foreach ($to as $r) { $r = (array)$r; $ph = (string)($r['p'] ?? ''); $text = ob_fill($msg, ['name' => trim((string)($r['n'] ?? '')) ?: 'Customer', 'order' => (string)($r['o'] ?? ''), 'shop' => 'Own Beauty BD', 'hotline' => (ob_store()['hotline'] ?? ''), 'website' => 'ownbeauty.com.bd']);
        [$ok, $info] = ob_sms_send($ph, $text, $c, true, 'custom', (string)($r['o'] ?? '')); $res[] = ['p' => $ph, 'ok' => $ok, 'info' => $info]; }
      ob_json(['ok' => true, 'results' => $res]);
    }
    // SMS history: "now" is the history, "old" is what was cleared. Clearing only moves; only cleared SMS can be deleted for ever.
    if ($a === 'smshist') {
      if (!empty($in['csv'])) ob_json(['rows' => ob_sms_rows($in, 20000)]);
      $n = ob_sms_counts($in); $f = isset(OB_SMS_F[$in['f'] ?? '']) ? $in['f'] : 'all'; $last = max(0, (int)ceil($n[$f] / 50) - 1); $page = min($last, max(0, (int)($in['page'] ?? 0)));
      ob_json(['rows' => ob_sms_rows($in, 50, $page * 50), 'n' => $n, 'page' => $page, 'pages' => $last + 1, 'now' => ob_sms_counts()['all'], 'old' => ob_sms_counts(['box' => 'old'])['all']]);
    }
    if ($a === 'smsmove' || $a === 'smsdelete') {
      if (!$post) ob_json(['error' => 'bad request'], 400);
      if (!isset($in['ids']) && empty($in['max'])) ob_json(['error' => 'Choose the SMS first.'], 422);
      if ($a === 'smsdelete') $in['box'] = 'old';
      ob_sms_table(); [$w, $v] = ob_sms_where($in);
      if ($a === 'smsdelete') $s = ob_pdo()->prepare("DELETE FROM ob_sms WHERE $w");
      else { $s = ob_pdo()->prepare("UPDATE ob_sms SET gone=? WHERE $w"); array_unshift($v, ($in['box'] ?? '') === 'old' ? 0 : time()); }
      $s->execute($v); ob_json(['ok' => true, 'n' => $s->rowCount()]);
    }
    if ($a === 'smsbalset') {   // the balance seen in the SMS company's panel, written down by the shop
      if (!$post) ob_json(['error' => 'bad request'], 400);
      if (!is_numeric($in['amt'] ?? null)) ob_json(['error' => 'Write the balance as a number, 0 or more.'], 422);
      $err = ob_sms_own_balance_set((string)($in['unit'] ?? ''), (float)$in['amt'], (float)($in['rate'] ?? 0), (int)($in['low'] ?? 50));
      if ($err !== '') ob_json(['error' => $err], 422);
      ob_json(['bal' => ob_sms_own_balance()]);
    }
    if ($a === 'smsbalance') ob_json(['info' => ob_sms_balance(ob_sms_cfg())]);
    if ($a === 'trackcfg') {
      $c = ob_capi_cfg();
      if (!empty($in['save'])) {
        $n = (array)($in['capi'] ?? []);
        $c['on'] = !empty($n['on']); $c['pixel'] = preg_replace('/\D/', '', (string)($n['pixel'] ?? '')); $c['test'] = mb_substr(trim((string)($n['test'] ?? '')), 0, 40);
        $tok = trim((string)($n['token'] ?? ''));
        if ($tok !== '' && !preg_match('/^EAA[A-Za-z0-9]{30,}$/', $tok)) ob_json(['error' => 'This is not a Meta access token. A token starts with EAA.'], 400);
        if ($tok !== '') $c['token'] = $tok;
        if (!empty($n['clearToken'])) $c['token'] = '';
        ob_meta_set('capi_cfg', json_encode($c)); ob_page_stale();
      }
      ob_json(['capi' => ['on' => $c['on'], 'pixel' => $c['pixel'], 'test' => $c['test'], 'hasToken' => $c['token'] !== '', 'tokenHint' => $c['token'] ? str_repeat('•', 6) . substr($c['token'], -4) : ''], 'last' => json_decode((string)ob_meta_get('capi_last'), true)]);
    }
    if ($a === 'capitest') { [$ok, $info] = ob_capi('PageView', ['email' => 'test@example.com'], [], 'test_' . time()); ob_json(['ok' => $ok, 'info' => mb_substr($info, 0, 400)]); }
  }

  // ---- customer accounts ----
  if (in_array($a, ['register', 'login', 'logout', 'profile', 'forgot'], true)) {
    if (!$post) ob_json(['error' => 'bad request'], 400);
    if ($a === 'logout') { ob_sign_out(); ob_json(['ok' => true]); }
    if ($a === 'register') {
      if (ob_rate_hit('reg' . ob_ip(), 10, 3600)) ob_json(['error' => 'Too many tries. Please wait a while.'], 429);
      $name = $str('name', 80); $phone = ob_norm_phone($str('phone', 30)); $email = strtolower($str('email', 190)); $pw = (string)($in['password'] ?? '');
      if ($name === '') ob_json(['error' => 'Please write your name.'], 422);
      if (!$phone) ob_json(['error' => 'Please give a valid Bangladeshi mobile number, like 01712345678.'], 422);
      if ($email !== '' && !ob_valid_email($email)) ob_json(['error' => 'That email address does not look right.'], 422);
      if (strlen($pw) < 6) ob_json(['error' => 'Password needs at least 6 characters.'], 422);
      if (ob_user_by('phone', $phone)) ob_json(['error' => 'An account with this mobile number already exists. Please log in.'], 409);
      $sc = ob_sms_cfg();
      if ($sc['on'] && $sc['otpRegister'] && !ob_otp_check($phone, 'register', $str('code', 10))) ob_json(['error' => 'The SMS code is wrong or has expired.'], 422);
      if ($email !== '' && ob_user_by('email', $email)) ob_json(['error' => 'An account with this email already exists. Please log in.'], 409);
      ob_pdo()->prepare('INSERT INTO ob_users (role,name,email,phone,pass,created) VALUES (?,?,?,?,?,?)')->execute(['customer', $name, $email ?: null, $phone, password_hash($pw, PASSWORD_DEFAULT), ob_now()]);
      $u = ob_user_by('phone', $phone); ob_merge_visitor($visitor, $u); ob_sign_in($u);
      ob_json_then(['ok' => true, 'user' => ob_public_user($u)], fn() => ob_capi('CompleteRegistration', ['phone' => $phone, 'email' => $email, 'name' => $name, 'id' => $u['id']], ['status' => 'registered'], 'reg_' . $u['id']));
    }
    if ($a === 'login') {
      if (ob_rate_hit('login' . ob_ip(), 15, 900)) ob_json(['error' => 'Too many tries. Please wait 15 minutes.'], 429);
      $id = $str('id', 190); $pw = (string)($in['password'] ?? '');
      $u = ($p = ob_norm_phone($id)) ? ob_user_by('phone', $p) : (ob_user_by('email', strtolower($id)) ?: ob_user_by('username', $id));
      if (!$u || !password_verify($pw, $u['pass'])) { sleep(1); ob_json(['error' => 'Wrong mobile number or password.'], 401); }
      if (!$u['active']) ob_json(['error' => 'This account is turned off. Please contact us.'], 403);
      ob_merge_visitor($visitor, $u); ob_sign_in($u);
      ob_json(['ok' => true, 'user' => ob_public_user($u)]);
    }
    if ($a === 'forgot') {
      if (ob_rate_hit('forgot' . ob_ip(), 5, 3600)) ob_json(['error' => 'Too many tries. Please wait a while.'], 429);
      $id = $str('id', 190);
      $u = ($p = ob_norm_phone($id)) ? ob_user_by('phone', $p) : ob_user_by('email', strtolower($id));
      if ($u && $u['email'] && $u['active']) ob_send_reset($u);
      ob_json(['ok' => true, 'hasEmail' => (bool)($u && $u['email'])]);
    }
    if ($a === 'profile') {
      if (!$me) ob_json(['error' => 'Please log in.'], 401);
      $name = $str('name', 80); $email = strtolower($str('email', 190));
      if ($name === '') ob_json(['error' => 'Please write your name.'], 422);
      if ($email !== '' && !ob_valid_email($email)) ob_json(['error' => 'That email address does not look right.'], 422);
      if (ob_is_staff($me) && $email === '') ob_json(['error' => 'Admins need a valid email address.'], 422);
      if ($email !== '' && ($o = ob_user_by('email', $email)) && (int)$o['id'] !== (int)$me['id']) ob_json(['error' => 'Another account already uses this email.'], 409);
      $new = (string)($in['newPassword'] ?? '');
      if ($new !== '') {
        if (!password_verify((string)($in['password'] ?? ''), $me['pass'])) ob_json(['error' => 'Your current password is not right.'], 401);
        if (strlen($new) < (ob_is_staff($me) ? 10 : 6)) ob_json(['error' => 'The new password is too short.'], 422);
      }
      ob_pdo()->prepare('UPDATE ob_users SET name=?, email=? WHERE id=?')->execute([$name, $email ?: null, $me['id']]);
      if ($new !== '') { ob_set_password((int)$me['id'], $new); ob_sign_in(ob_user((int)$me['id'])); }
      ob_json(['ok' => true, 'user' => ob_public_user(ob_user((int)$me['id']))]);
    }
  }

  // ---- admin: manage admins and customers ----
  if (in_array($a, ['users', 'useradd', 'userdel', 'userpass', 'useractive', 'userperms'], true)) {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if ($a === 'users') {
      $rows = ob_pdo()->query("SELECT * FROM ob_users ORDER BY CASE role WHEN 'owner' THEN 0 WHEN 'admin' THEN 1 ELSE 2 END, id DESC")->fetchAll();
      if (!$isOwner) $rows = array_values(array_filter($rows, fn($r) => ($r['role'] === 'customer' && $can('customers')) || ($me && (int)$r['id'] === (int)$me['id'])));
      $pm = []; if ($isOwner) foreach ($rows as $r) if ($r['role'] !== 'customer') $pm[$r['id']] = ob_perms($r) + ['custom' => isset(ob_perms_all()[(string)$r['id']]) && $r['role'] !== 'owner'];
      ob_json(['users' => array_map('ob_public_user', $rows), 'me' => $me ? (int)$me['id'] : 0, 'owner' => $isOwner, 'perms' => (object)$pm, 'permList' => ['shop' => OB_SHOP_PERMS, 'inv' => OB_INV_PERMS]]);
    }
    if (!$post) ob_json(['error' => 'bad request'], 400);
    if ($a === 'useradd' && !$isOwner) ob_json(['error' => 'Only the shop owner can add admins.'], 403);
    if ($a === 'useradd') {
      $name = $str('name', 80); $email = strtolower($str('email', 190)); $pw = (string)($in['password'] ?? '');
      if ($name === '') ob_json(['error' => 'Write the admin\'s name.'], 422);
      if (!ob_valid_email($email)) ob_json(['error' => 'A valid email address is needed for every admin.'], 422);
      if (strlen($pw) < 10) ob_json(['error' => 'Admin passwords need at least 10 characters.'], 422);
      if (ob_user_by('email', $email)) ob_json(['error' => 'This email already has an account.'], 409);
      ob_pdo()->prepare('INSERT INTO ob_users (role,name,email,pass,created) VALUES (?,?,?,?,?)')->execute(['admin', $name, $email, password_hash($pw, PASSWORD_DEFAULT), ob_now()]);
      if (isset($in['shop']) || isset($in['inv'])) ob_perms_save((int)ob_user_by('email', $email)['id'], $in['shop'] ?? 'all', $in['inv'] ?? 'all');
      ob_mail($email, 'You are now an Own Beauty BD admin', "Hello $name,\n\nYou were added as an admin of the Own Beauty BD shop.\nLog in here with this email address: " . rtrim(SITE_URL, '/') . "/login.php\n\nThe password was set by the person who added you. You can change it after logging in (Admin → Users → My account).\n\nOwn Beauty BD");
      ob_json(['ok' => true]);
    }
    $t = ob_user((int)($in['id'] ?? 0));
    if (!$t) ob_json(['error' => 'Account not found.'], 404);
    if ($t['role'] === 'owner') ob_json(['error' => 'The shop owner account cannot be changed here.'], 403);
    if ($me && (int)$t['id'] === (int)$me['id']) ob_json(['error' => 'Use My account to change your own login.'], 403);
    if (!$isOwner && ($t['role'] !== 'customer' || !$can('customers'))) ob_json(['error' => 'Only the shop owner can change admin accounts.'], 403);
    if ($a === 'userperms') { if ($t['role'] !== 'admin') ob_json(['error' => 'Only admin accounts have permissions.'], 422); ob_perms_save((int)$t['id'], $in['shop'] ?? [], $in['inv'] ?? []); ob_json(['ok' => true, 'perms' => ob_perms(ob_user((int)$t['id']))]); }
    if ($a === 'userdel') { ob_pdo()->prepare('DELETE FROM ob_users WHERE id=?')->execute([$t['id']]); ob_json(['ok' => true]); }
    if ($a === 'useractive') { ob_pdo()->prepare('UPDATE ob_users SET active=? WHERE id=?')->execute([empty($in['active']) ? 0 : 1, $t['id']]); ob_json(['ok' => true]); }
    if ($a === 'userpass') {
      $pw = (string)($in['password'] ?? '');
      if (strlen($pw) < (ob_is_staff($t) ? 10 : 6)) ob_json(['error' => 'That password is too short.'], 422);
      ob_set_password((int)$t['id'], $pw); ob_json(['ok' => true]);
    }
  }
  session_write_close();

  if ($a === 'poll') {                // open pages ask in one request which of their lists changed: [["col","products",version], ...] => numbers of the changed ones
    $ch = [];
    foreach (array_slice(array_values((array)($in['s'] ?? [])), 0, 20) as $i => $x) {
      [$kind, $key, $v] = [(string)($x[0] ?? ''), (string)($x[1] ?? ''), (string)($x[2] ?? '')];
      if ($kind === 'col') $ok = in_array($key, OB_COLS, true) && (!in_array($key, OB_PRIVATE, true) || $admin);
      else { [$c, $id] = ob_path($key); $ok = !in_array($c, OB_PRIVATE, true) || $admin || $id === $uid; }
      // anything not allowed counts as changed: the page then asks for it the usual way and gets the usual answer
      if (!$ok || $v !== ($kind === 'col' ? (ob_meta_get('v_' . $key) ?? '0') : ob_doc_out(ob_get($c, $id))['v'])) $ch[] = $i;
    }
    ob_json(['ch' => $ch]);
  }

  if ($a === 'col') {
    $c = $_GET['c'] ?? '';
    if (!in_array($c, OB_COLS, true)) ob_json(['error' => 'bad collection'], 400);
    if (in_array($c, OB_PRIVATE, true) && !$admin) ob_json(['error' => 'permission-denied'], 403);
    if (in_array($c, OB_PRIVATE, true) && !$can(...($c === 'orders' ? ['orders', 'dashboard'] : $colPerm($c)))) $deny();
    $v = ob_meta_get('v_' . $c) ?? '0';
    if (($_GET['v'] ?? '') === $v) ob_json(['same' => true, 'v' => $v]);
    ob_json(ob_col_out($c));
  }

  if ($a === 'doc') {
    [$c, $id] = ob_path($_GET['p'] ?? '');
    if (in_array($c, OB_PRIVATE, true) && !$admin && $id !== $uid) ob_json(['error' => 'permission-denied'], 403);
    if (in_array($c, OB_PRIVATE, true) && $admin && $id !== $uid && !$can(...($c === 'orders' ? ['orders', 'dashboard'] : $colPerm($c)))) $deny();
    $d = ob_get($c, $id);
    $o = ob_doc_out($d);
    if (($_GET['v'] ?? '') === $o['v']) ob_json(['same' => true, 'v' => $o['v']]);
    ob_json($o);
  }

  if ($a === 'set' || $a === 'update' || $a === 'delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    [$c, $id] = ob_path($_GET['p'] ?? '');
    $mine = in_array($c, OB_SELF_WRITE, true) && $id === $uid;
    if ($c === 'reviews' && !$admin && !$me) ob_json(['error' => 'Please log in to write a review.'], 401);
    if (!$admin && !$mine) ob_json(['error' => 'permission-denied'], 403);
    if ($admin && !$mine && !$can(...$colPerm($c, $id))) $deny();
    // a product added, changed or removed by the shop: tell Bing at once (IndexNow)
    $ping = function (string $id) { require_once __DIR__ . '/indexnow.php'; require_once __DIR__ . '/seo.php'; ob_indexnow([seo_purl($id)]); };
    if ($a === 'delete') {
      if ($c === 'products' && $admin) { require_once __DIR__ . '/seo.php'; $gone = seo_purl($id); ob_del($c, $id); ob_json_then(['ok' => true], function () use ($gone) { require_once __DIR__ . '/indexnow.php'; ob_indexnow([$gone]); }); }
      ob_del($c, $id); ob_json(['ok' => true]);
    }
    $raw = file_get_contents('php://input', false, null, 0, ($admin ? 4 : 1) * 1024 * 1024 + 1);
    if (strlen($raw) > ($admin ? 4 : 1) * 1024 * 1024) ob_json(['error' => 'too big'], 413);
    $data = json_decode($raw, true);
    if (!is_array($data)) ob_json(['error' => 'bad json'], 400);
    if ($a === 'update') { $cur = ob_get($c, $id); if ($cur === null) ob_json(['error' => 'not-found'], 404); $data = array_merge($cur, $data); }
    $before = $c === 'orders' || $c === 'products' ? ob_get($c, $id) : null;
    if ($c === 'orders' && is_array($data['list'] ?? null)) {   // the customer's IP on each new order; nobody can change it later
      $oldIp = []; foreach (($before['list'] ?? []) as $x) if (isset($x['id'])) $oldIp[$x['id']] = $x['ip'] ?? null;
      foreach ($data['list'] as &$x) { if (!is_array($x) || !isset($x['id'])) continue;
        if (array_key_exists($x['id'], $oldIp)) { if ($oldIp[$x['id']] !== null) $x['ip'] = $oldIp[$x['id']]; else unset($x['ip']); }
        elseif (!$admin) { $x['ip'] = ob_ip(); $x['ua'] = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160); } else unset($x['ip']); }
      unset($x);
    }
    ob_put($c, $id, $data);
    // remember which product fields the shop changed here, so "Update website" never puts the old values back (data-import.php)
    if ($c === 'products' && $admin && strlen($id) <= 61) {
      $ed = json_decode((string)(ob_meta_get('pe_' . $id) ?? ''), true) ?: [];
      foreach ($data as $k => $v) if ($before === null || !array_key_exists($k, $before) || $before[$k] !== $v) $ed[$k] = 1;
      if ($before !== null) foreach ($before as $k => $v) if (!array_key_exists($k, $data)) $ed[$k] = 1;
      unset($ed['sold'], $ed['stock']);   // stock and sales counts are always kept anyway
      if ($ed) ob_meta_set('pe_' . $id, json_encode($ed));
    }
    if ($c === 'orders') ob_json_then(['ok' => true], fn() => ob_after_orders($before, $data, $admin));
    if ($c === 'products' && $admin) ob_json_then(['ok' => true], fn() => $ping($id));
    ob_json(['ok' => true]);
  }

  if ($a === 'upload') {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if (!$can('products', 'design', 'settings', 'coupons')) $deny();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) ob_json(['error' => 'upload failed'], 400);
    if ($f['size'] > MAX_UPLOAD_MB * 1024 * 1024) ob_json(['error' => 'file too big'], 413);
    $info = @getimagesize($f['tmp_name']);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? null;
    if (!$ext) ob_json(['error' => 'only JPG, PNG, WEBP or GIF pictures'], 415);
    $id = bin2hex(random_bytes(16));
    if (!is_dir(__DIR__ . '/uploads')) mkdir(__DIR__ . '/uploads', 0755, true);
    if (!move_uploaded_file($f['tmp_name'], __DIR__ . "/uploads/$id.$ext")) ob_json(['error' => 'could not save'], 500);
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', mb_scrub(basename((string)$f['name']), 'UTF-8')));
    if ($name !== '') try { ob_put('media', $id, ['name' => mb_substr($name, 0, 120)]); } catch (Throwable $e) {}   // only used to show and search the picture in Admin → Media
    ob_json(['id' => $id, 'url' => "/_blob/$id"]);
  }

  if ($a === 'media' || $a === 'mediadel' || $a === 'mediaswap') {   // Admin → Media: every uploaded picture and where it is used
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if (!$can('products', 'design', 'settings', 'coupons')) $deny();
    if (!$post) ob_json(['error' => 'bad request'], 400);
    require __DIR__ . '/media-lib.php';
    if ($a === 'media') ob_json(['ok' => true, 'items' => ob_media_list(), 'maxMb' => MAX_UPLOAD_MB]);
    // exchange a picture everywhere, or take it out everywhere and delete it: only with access to every place that changes
    $may = fn(string $c, string $id) => $c === 'products' ? $can('products') : $can(...$colPerm($c, $id));
    if ($a === 'mediaswap') $r = ob_media_replace((string)($in['id'] ?? ''), (string)($in['to'] ?? ''), $may, !empty($in['del']));
    elseif (!empty($in['force'])) $r = ob_media_replace((string)($in['id'] ?? ''), '', $may, true);
    else $r = ob_media_delete((array)($in['ids'] ?? []));
    if (isset($r['error'])) ob_json($r, 422);
    ob_json(['ok' => true] + $r);
  }

  if ($a === 'photopack') {             // install the product photo packs from this shop's GitHub repository
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if (!$can('products')) $deny();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    @set_time_limit(120);
    require __DIR__ . '/photopack.php';
    ob_json(ob_photopack(25, !empty($in['run'])));
  }

  if ($a === 'logofind') {              // Admin → Brands: find the brand's logo on a website; the page then trims, shrinks and uploads it
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if (!$can('design')) $deny();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    @set_time_limit(90);
    require __DIR__ . '/importer.php';
    try { ob_json(['ok' => true] + imp_logo((string)($in['url'] ?? ''), mb_substr((string)($in['brand'] ?? ''), 0, 80))); }
    catch (Throwable $e) { ob_json(['error' => $e->getMessage()], 422); }
  }

  if ($a === 'import' || $a === 'importimg') {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if (!$can('products')) $deny();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    require __DIR__ . '/importer.php';
    try {
      if ($a === 'import') ob_json(['ok' => true, 'product' => imp_product((string)($in['url'] ?? ''))]);
      ob_json(['ok' => true, 'id' => imp_image((string)($in['url'] ?? ''), MAX_UPLOAD_MB + 3)]);
    } catch (Throwable $e) { ob_json(['error' => $e->getMessage()], 422); }
  }

  ob_json(['error' => 'unknown action'], 400);
} catch (Throwable $e) {
  error_log('Own Beauty BD API: ' . $e->getMessage());
  ob_json(['error' => 'server error'], 500);
}
