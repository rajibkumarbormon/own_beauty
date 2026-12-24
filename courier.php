<?php
// Own Beauty BD — couriers (Steadfast, Pathao, CarryBee), customer fraud check and incomplete orders.
// Used by api.php (admin actions) and uptime.php (hourly courier status update). Keys are saved in ob_meta 'cour_cfg'
// from Admin → Orders → Courier settings and are never sent back to the browser.
if (!defined('OB')) exit;
require_once __DIR__ . '/notify.php';

const OB_COUR_DEFAULT = [
  'steadfast' => ['on' => false, 'key' => '', 'secret' => ''],
  'pathao' => ['on' => false, 'clientId' => '', 'clientSecret' => '', 'user' => '', 'pass' => '', 'storeId' => '', 'sandbox' => false],
  'carrybee' => ['on' => false, 'clientId' => '', 'clientSecret' => '', 'context' => '', 'storeId' => '', 'sandbox' => false],
  'bdcourier' => ['key' => ''],
  'weight' => 500, 'note' => '', 'autoSync' => true,
  'sfScore' => false,   // Steadfast fraud check (customer score); off = Steadfast is never asked, sending parcels still works
];
const OB_COUR_SECRET = ['key', 'secret', 'clientSecret', 'pass'];
const OB_COUR_NAMES = ['steadfast' => 'Steadfast', 'pathao' => 'Pathao', 'carrybee' => 'CarryBee'];
const OB_COUNTED = ['Confirmed', 'Packaging', 'Shipped', 'Delivered', 'Returning'];   // statuses whose items are taken out of stock

function ob_cour_cfg(): array { return ob_cfg('cour_cfg', OB_COUR_DEFAULT); }
/** The settings as the admin page sees them: secrets replaced by "is set" flags. */
function ob_cour_public(array $c): array {
  foreach (['steadfast', 'pathao', 'carrybee', 'bdcourier'] as $p) foreach (OB_COUR_SECRET as $k) if (isset($c[$p][$k])) { $c[$p][$k . 'Set'] = $c[$p][$k] !== ''; $c[$p][$k] = ''; }
  return $c;
}
/** Save from the admin page: an empty secret field keeps the saved one. */
function ob_cour_save(array $in): array {
  $c = ob_cour_cfg();
  foreach (OB_COUR_DEFAULT as $p => $def) {
    if (!is_array($def)) { if (isset($in[$p])) $c[$p] = is_bool($def) ? !empty($in[$p]) : (is_int($def) ? max(0, (int)$in[$p]) : mb_substr(trim((string)$in[$p]), 0, 200)); continue; }
    $x = is_array($in[$p] ?? null) ? $in[$p] : [];
    foreach ($def as $k => $v) {
      if (!array_key_exists($k, $x)) continue;
      if (is_bool($v)) $c[$p][$k] = !empty($x[$k]);
      else { $val = trim((string)$x[$k]); if (in_array($k, OB_COUR_SECRET, true) && $val === '') continue; $c[$p][$k] = mb_substr($val, 0, 300); }
    }
    if (!empty($x['clear'])) foreach (OB_COUR_SECRET as $k) if (isset($c[$p][$k])) $c[$p][$k] = '';
  }
  $c['weight'] = max(100, min(25000, (int)$c['weight']));
  ob_meta_set('cour_cfg', json_encode($c, JSON_UNESCAPED_UNICODE));
  if (is_array($in['pathao'] ?? null)) ob_meta_set('cour_pathao_tok', '');
  return $c;
}
function ob_cour_ready(array $c, string $p): bool {
  if ($p === 'steadfast') return $c[$p]['key'] !== '' && $c[$p]['secret'] !== '';
  if ($p === 'pathao') return $c[$p]['clientId'] !== '' && $c[$p]['clientSecret'] !== '' && $c[$p]['user'] !== '' && $c[$p]['pass'] !== '' && $c[$p]['storeId'] !== '';
  if ($p === 'carrybee') return $c[$p]['clientId'] !== '' && $c[$p]['clientSecret'] !== '' && $c[$p]['context'] !== '' && $c[$p]['storeId'] !== '';
  return false;
}

/** One HTTPS call. Returns [http code, decoded JSON or null, raw body]. */
function ob_jhttp(string $method, string $url, array $headers = [], $body = null, int $timeout = 25): array {
  $ch = curl_init($url);
  $h = ['Accept: application/json']; foreach ($headers as $k => $v) $h[] = "$k: $v";
  if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE)); }
  curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => 'OwnBeautyBD/1.0']);
  $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  if ($raw === false) return [0, null, $err ?: 'no answer'];
  return [$code, json_decode((string)$raw, true), (string)$raw];
}
/** A short readable error from a courier's answer. */
function ob_cour_err(int $code, $j, string $raw): string {
  if ($code === 0) return 'Could not reach the courier (' . mb_substr($raw, 0, 80) . ')';
  if ($code === 401) return 'The courier refused the API keys (401). Check them in Courier settings.';
  $m = '';
  if (is_array($j)) {
    $m = (string)($j['message'] ?? $j['error'] ?? '');
    foreach (['errors', 'causes'] as $k) if (!empty($j[$k]) && is_array($j[$k])) {
      $parts = []; foreach ($j[$k] as $f => $v) $parts[] = $f . ': ' . (is_array($v) ? (is_string(reset($v)) ? reset($v) : json_encode(reset($v))) : $v);
      $m .= ($m ? ' — ' : '') . implode('; ', array_slice($parts, 0, 3));
    }
  }
  if ($m === '' || $m === '1') { $t = trim(preg_replace('/\s+/', ' ', strip_tags($raw))); if ($t !== '') $m = mb_substr($t, 0, 160); }
  if ($code === 404) $m = 'the courier address was not found' . ($m !== '' ? " ($m)" : '');
  return "HTTP $code" . ($m !== '' ? ': ' . mb_substr($m, 0, 260) : ' (no message from the courier)');
}

function ob_pathao_base(array $c): string { return !empty($c['pathao']['sandbox']) ? 'https://courier-api-sandbox.pathao.com' : 'https://api-hermes.pathao.com'; }
function ob_carrybee_base(array $c): string { return !empty($c['carrybee']['sandbox']) ? 'https://sandbox.carrybee.com' : 'https://developers.carrybee.com'; }
/** Pathao access token: kept until it expires, then refreshed or issued again. */
function ob_pathao_token(array $c, bool $fresh = false): array {
  $t = json_decode((string)(ob_meta_get('cour_pathao_tok') ?? ''), true) ?: [];
  if (!$fresh && !empty($t['access']) && (int)($t['exp'] ?? 0) > time() + 120) return [$t['access'], ''];
  $p = $c['pathao'];
  $body = ['client_id' => $p['clientId'], 'client_secret' => $p['clientSecret']];
  $body += (!$fresh && !empty($t['refresh'])) ? ['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh']] : ['grant_type' => 'password', 'username' => $p['user'], 'password' => $p['pass']];
  [$code, $j, $raw] = ob_jhttp('POST', ob_pathao_base($c) . '/aladdin/api/v1/issue-token', [], $body);
  if (empty($j['access_token'])) {
    if (($body['grant_type'] ?? '') === 'refresh_token') { ob_meta_set('cour_pathao_tok', ''); return ob_pathao_token($c, true); }
    return ['', 'Pathao login failed: ' . ob_cour_err($code, $j, $raw)];
  }
  ob_meta_set('cour_pathao_tok', json_encode(['access' => $j['access_token'], 'refresh' => $j['refresh_token'] ?? '', 'exp' => time() + (int)($j['expires_in'] ?? 3600)]));
  return [$j['access_token'], ''];
}
function ob_cour_headers(array $c, string $p): array {
  if ($p === 'steadfast') return ['Api-Key' => $c[$p]['key'], 'Secret-Key' => $c[$p]['secret']];
  if ($p === 'carrybee') return ['Client-ID' => $c[$p]['clientId'], 'Client-Secret' => $c[$p]['clientSecret'], 'Client-Context' => $c[$p]['context']];
  return [];
}

/** What the courier should collect: nothing when the order is already paid. */
function ob_cour_cod(array $o): int { return (!empty($o['paid']) || in_array($o['pay'] ?? 'cod', ['bkash', 'nagad'], true) && !empty($o['trx'])) ? 0 : (int)round((float)($o['total'] ?? 0)); }
function ob_cour_addr(array $o): string { $a = trim(preg_replace('/\s+/', ' ', (string)($o['addr'] ?? ''))); $d = trim((string)($o['district'] ?? '')); return $d !== '' && stripos($a, $d) === false ? "$a, $d" : $a; }
function ob_cour_desc(array $o): string { return mb_substr(implode(', ', array_map(fn($i) => ($i['n'] ?? '') . ' x' . ($i['q'] ?? 1), (array)($o['items'] ?? []))), 0, 240); }
function ob_cour_phone(string $p): string { $d = preg_replace('/\D/', '', $p); if (strpos($d, '88') === 0) $d = substr($d, 2); return $d; }

/** Book an order with a courier. Returns ok, cid (consignment id), trk (tracking code), cstatus, fee, error. */
function ob_cour_book(string $p, array $o, ?array $c = null): array {
  $c = $c ?? ob_cour_cfg();
  if (!isset(OB_COUR_NAMES[$p])) return ['ok' => false, 'error' => 'Unknown courier'];
  if (!ob_cour_ready($c, $p)) return ['ok' => false, 'error' => OB_COUR_NAMES[$p] . ' API keys are not saved yet (Courier settings).'];
  $phone = ob_cour_phone((string)($o['phone'] ?? '')); $addr = ob_cour_addr($o); $name = trim((string)($o['name'] ?? '')) ?: 'Customer';
  if (!preg_match('/^01[3-9]\d{8}$/', $phone)) return ['ok' => false, 'error' => 'The customer mobile number is not a valid 11-digit number.'];
  if (mb_strlen($addr) < 10) return ['ok' => false, 'error' => 'The address is too short for the courier (at least 10 letters).'];
  $qty = max(1, array_sum(array_map(fn($i) => (int)($i['q'] ?? 1), (array)($o['items'] ?? []))));
  $note = trim((string)($c['note'] ?? '')); if (!empty($o['note'])) $note = trim($note . ' ' . $o['note']);
  $cod = ob_cour_cod($o); $w = (int)$c['weight'];
  if ($p === 'steadfast') {
    [$code, $j, $raw] = ob_jhttp('POST', 'https://portal.packzy.com/api/v1/create_order', ob_cour_headers($c, $p),
      ['invoice' => (string)$o['id'], 'recipient_name' => mb_substr($name, 0, 100), 'recipient_phone' => $phone, 'recipient_address' => mb_substr($addr, 0, 250),
       'cod_amount' => $cod, 'note' => mb_substr($note, 0, 480), 'item_description' => ob_cour_desc($o)]);
    $cs = $j['consignment'] ?? null;
    if (!is_array($cs) || empty($cs['consignment_id'])) return ['ok' => false, 'error' => ob_cour_err($code, $j, $raw)];
    return ['ok' => true, 'cid' => (string)$cs['consignment_id'], 'trk' => (string)($cs['tracking_code'] ?? ''), 'cstatus' => (string)($cs['status'] ?? 'in_review')];
  }
  if ($p === 'pathao') {
    [$tok, $e] = ob_pathao_token($c); if ($tok === '') return ['ok' => false, 'error' => $e];
    $body = ['store_id' => (int)$c[$p]['storeId'], 'merchant_order_id' => (string)$o['id'], 'recipient_name' => mb_substr(str_pad($name, 3, '.'), 0, 100), 'recipient_phone' => $phone,
      'recipient_address' => mb_substr($addr, 0, 220), 'delivery_type' => 48, 'item_type' => 2, 'item_quantity' => $qty, 'item_weight' => max(0.5, min(10, round($w / 1000, 1))),
      'amount_to_collect' => $cod, 'item_description' => ob_cour_desc($o), 'special_instruction' => mb_substr($note, 0, 240)];
    [$code, $j, $raw] = ob_jhttp('POST', ob_pathao_base($c) . '/aladdin/api/v1/orders', ['Authorization' => 'Bearer ' . $tok], $body);
    if ($code === 401) { [$tok, $e] = ob_pathao_token($c, true); if ($tok === '') return ['ok' => false, 'error' => $e];
      [$code, $j, $raw] = ob_jhttp('POST', ob_pathao_base($c) . '/aladdin/api/v1/orders', ['Authorization' => 'Bearer ' . $tok], $body); }
    $d = $j['data'] ?? null;
    if (!is_array($d) || empty($d['consignment_id'])) return ['ok' => false, 'error' => ob_cour_err($code, $j, $raw)];
    return ['ok' => true, 'cid' => (string)$d['consignment_id'], 'trk' => (string)$d['consignment_id'], 'cstatus' => (string)($d['order_status'] ?? 'Pending'), 'fee' => (float)($d['delivery_fee'] ?? 0)];
  }
  // CarryBee: find the city and zone from the address when it can (they are optional)
  $base = ob_carrybee_base($c); $hd = ob_cour_headers($c, $p);
  $body = ['store_id' => (string)$c[$p]['storeId'], 'merchant_order_id' => mb_substr((string)$o['id'], 0, 49), 'delivery_type' => 1, 'product_type' => 1,
    'recipient_phone' => $phone, 'recipient_name' => mb_substr(str_pad($name, 2, '.'), 0, 99), 'recipient_address' => mb_substr($addr, 0, 200),
    'special_instruction' => mb_substr($note, 0, 250), 'product_description' => mb_substr(ob_cour_desc($o), 0, 250), 'item_weight' => $w, 'item_quantity' => min(200, $qty), 'collectable_amount' => $cod];
  [$ac, $aj] = ob_jhttp('POST', "$base/api/v2/address-details", $hd, ['query' => $addr], 12);
  if (!empty($aj['data']['city_id'])) { $body['city_id'] = (int)$aj['data']['city_id']; if (!empty($aj['data']['zone_id'])) $body['zone_id'] = (int)$aj['data']['zone_id']; }
  [$code, $j, $raw] = ob_jhttp('POST', "$base/api/v2/orders", $hd, $body);
  $d = $j['data']['order'] ?? null;
  if (!is_array($d) || empty($d['consignment_id'])) return ['ok' => false, 'error' => ob_cour_err($code, $j, $raw)];
  return ['ok' => true, 'cid' => (string)$d['consignment_id'], 'trk' => (string)$d['consignment_id'], 'cstatus' => 'created', 'fee' => (float)($d['delivery_fee'] ?? 0)];
}

/** The courier's current status for a parcel, and the shop status it means (null: still on the way, nothing to change). */
function ob_cour_track(string $p, string $cid, ?array $c = null): array {
  $c = $c ?? ob_cour_cfg();
  if (!ob_cour_ready($c, $p)) return ['ok' => false, 'error' => 'keys not saved'];
  if ($p === 'steadfast') { [$code, $j, $raw] = ob_jhttp('GET', 'https://portal.packzy.com/api/v1/status_by_cid/' . rawurlencode($cid), ob_cour_headers($c, $p)); $s = (string)($j['delivery_status'] ?? ''); }
  elseif ($p === 'pathao') {
    [$tok, $e] = ob_pathao_token($c); if ($tok === '') return ['ok' => false, 'error' => $e];
    [$code, $j, $raw] = ob_jhttp('GET', ob_pathao_base($c) . '/aladdin/api/v1/orders/' . rawurlencode($cid) . '/info', ['Authorization' => 'Bearer ' . $tok]);
    $s = (string)($j['data']['order_status_slug'] ?? $j['data']['order_status'] ?? '');
  } else { [$code, $j, $raw] = ob_jhttp('GET', ob_carrybee_base($c) . '/api/v2/orders/' . rawurlencode($cid) . '/details', ob_cour_headers($c, $p)); $s = (string)($j['data']['transfer_status'] ?? ''); }
  if ($s === '') return ['ok' => false, 'error' => ob_cour_err($code, $j, $raw)];
  $k = strtolower(str_replace([' ', '-'], '_', $s));
  $st = null;
  if (in_array($k, ['delivered', 'partial_delivered', 'partial_delivery', 'paid', 'exchange_completed'], true)) $st = 'Delivered';
  elseif ($k === 'cancelled' || strpos($k, 'cancelled_return') === 0 || in_array($k, ['returned', 'returned_to_merchant', 'return', 'paid_return'], true)) $st = 'Returning';   // on the way back: stock comes back when the admin presses Received
  return ['ok' => true, 'raw' => $s, 'st' => $st];
}

/** Change one order (server side): runs $mut on it, saves, fixes stock when the status moves in or out of OB_COUNTED, sends status SMS. */
function ob_order_patch(string $doc, string $id, callable $mut, string $by = 'admin'): ?array {
  $before = ob_get('orders', $doc); if (!$before) return null;
  $after = $before; $hit = null;
  foreach ($after['list'] as $k => $o) if (($o['id'] ?? '') === $id) {
    $was = (string)($o['status'] ?? 'Pending'); $mut($o); $st = (string)($o['status'] ?? 'Pending');
    if ($st !== $was) $o['history'] = array_merge((array)($o['history'] ?? []), [['s' => $st, 'at' => gmdate('c'), 'by' => $by]]);
    $after['list'][$k] = $o; $hit = $o;
    if (in_array($st, OB_COUNTED, true) !== in_array($was, OB_COUNTED, true)) {
      $sign = in_array($st, OB_COUNTED, true) ? -1 : 1;
      foreach ((array)($o['items'] ?? []) as $i) { $pid = (string)($i['id'] ?? ''); $p = $pid !== '' ? ob_get('products', $pid) : null; if (!$p) continue;
        $q = (int)($i['q'] ?? 1); $p['stock'] = max(0, (int)($p['stock'] ?? 0) + $sign * $q); $p['sold'] = max(0, (int)($p['sold'] ?? 0) - $sign * $q); ob_put('products', $pid, $p); }
    }
    break;
  }
  if (!$hit) return null;
  ob_put('orders', $doc, $after);
  $GLOBALS['OB_SMS_FROM'] = microtime(true);
  try { ob_after_orders($before, $after, true); } catch (Throwable $e) { error_log('Own Beauty BD order patch: ' . $e->getMessage()); }
  return $hit;
}
/** Find an order by its number in every customer's order document. */
function ob_order_find(string $id): ?array {
  foreach (ob_pdo()->query("SELECT id, data FROM ob_docs WHERE col='orders'") as $r)
    foreach ((json_decode($r['data'], true)['list'] ?? []) as $o) if (($o['id'] ?? '') === $id) return [$r['id'], $o];
  return null;
}

/** Visitors keep this going: about every 10 minutes the couriers are asked, so the "delivered" SMS does not wait for the hourly check (uptime.php). */
function ob_cour_maybe_sync(): void {
  if ((int)(ob_meta_get('cour_try') ?? 0) > time() - 600) return;
  $c = ob_cour_cfg(); if (empty($c['autoSync'])) return;
  foreach (array_keys(OB_COUR_NAMES) as $p) if (ob_cour_ready($c, $p)) { ob_cour_sync(30, 25); return; }
}

/** Ask the couriers about every parcel still on the way, and move delivered or returned ones. */
function ob_cour_sync(int $max = 40, int $budget = 50): array {
  $c = ob_cour_cfg(); $t0 = time(); $n = 0; $moved = [];
  ob_meta_set('cour_try', (string)$t0);
  $rows = [];
  foreach (ob_pdo()->query("SELECT id, data FROM ob_docs WHERE col='orders'") as $r)
    foreach ((json_decode($r['data'], true)['list'] ?? []) as $o)
      if (empty($o['deleted']) && !empty($o['cid']) && !empty($o['cour']) && in_array($o['status'] ?? '', ['Shipped', 'Packaging', 'Confirmed', 'On Hold'], true))
        $rows[] = [$r['id'], $o['id'], $o['cour'], $o['cid'], (int)($o['csync'] ?? 0)];
  usort($rows, fn($a, $b) => $a[4] <=> $b[4]);   // the ones checked longest ago first
  foreach (array_slice($rows, 0, $max) as [$doc, $id, $p, $cid]) {
    if (time() - $t0 > $budget) break;
    $r = ob_cour_track($p, $cid, $c); $n++;
    if (!$r['ok']) continue;
    $hit = ob_order_patch($doc, $id, function (&$o) use ($r) { $o['cstatus'] = $r['raw']; $o['csync'] = time(); if ($r['st']) $o['status'] = $r['st']; }, 'courier');
    if ($hit && $r['st']) $moved[] = "$id → {$r['st']}";
  }
  ob_meta_set('cour_sync', json_encode(['at' => time(), 'checked' => $n, 'moved' => $moved]));
  return ['checked' => $n, 'waiting' => count($rows), 'moved' => $moved];
}

/** Fraud check: how this mobile number did with couriers (all shops), kept for 12 hours. */
/**
 * A customer's courier record. Steadfast allows only a limited number of searches, so its score is kept for 7 days and
 * $auto (the Orders list filling itself) never asks Steadfast: only opening a customer's history does. After a 429 it waits 30 minutes.
 */
function ob_fraud(string $phone, bool $fresh = false, bool $auto = false): array {
  $ph = ob_cour_phone($phone);
  if (!preg_match('/^01[3-9]\d{8}$/', $ph)) return ['ok' => false, 'error' => 'Not a valid mobile number'];
  $key = 'fraud_' . $ph; $old = json_decode((string)(ob_meta_get($key) ?? ''), true);
  $old = is_array($old) && !empty($old['ok']) ? $old : null;
  $c = ob_cour_cfg();
  if (empty($c['sfScore'])) {   // switched off: no search, and no saved Steadfast score either
    if ($c['bdcourier']['key'] === '') return ['ok' => false, 'error' => 'The Steadfast fraud check is switched off.'];
    if ($old && ($old['source'] ?? '') === 'Steadfast') $old = null;
  }
  if (!$fresh && $old && ($old['at'] ?? 0) > time() - (($old['source'] ?? '') === 'Steadfast' ? 604800 : 43200)) return $old + ['cached' => true];
  $out = ['ok' => false, 'phone' => $ph, 'at' => time(), 'parts' => []];
  if ($c['bdcourier']['key'] !== '') {   // bdcourier.com: Pathao, Steadfast, RedX, Paperfly, CarryBee … together
    [$code, $j, $raw] = ob_jhttp('POST', 'https://bdcourier.com/api/courier-check?phone=' . $ph, ['Authorization' => 'Bearer ' . $c['bdcourier']['key']], '{}');
    $d = $j['courierData'] ?? $j['data'] ?? null;
    if (is_array($d)) {
      foreach ($d as $k => $v) if (is_array($v) && $k !== 'summary' && (int)($v['total_parcel'] ?? 0) > 0)
        $out['parts'][] = ['name' => (string)($v['name'] ?? ucfirst($k)), 'total' => (int)$v['total_parcel'], 'ok' => (int)($v['success_parcel'] ?? 0), 'bad' => (int)($v['cancelled_parcel'] ?? 0)];
      $s = $d['summary'] ?? [];
      $out += ['ok' => true, 'source' => 'BD Courier (all couriers)', 'total' => (int)($s['total_parcel'] ?? array_sum(array_column($out['parts'], 'total'))),
        'success' => (int)($s['success_parcel'] ?? array_sum(array_column($out['parts'], 'ok'))), 'cancel' => (int)($s['cancelled_parcel'] ?? array_sum(array_column($out['parts'], 'bad')))];
      $out['ok'] = true;
    } else $out['error'] = 'BD Courier: ' . ob_cour_err($code, $j, $raw);
  }
  $sf = !$out['ok'] && !empty($c['sfScore']) && ob_cour_ready($c, 'steadfast');
  if ($sf && $auto) return $old ? $old + ['cached' => true] : ['ok' => false, 'idle' => true];
  if ($sf && ($wait = (int)(ob_meta_get('sf_pause') ?? 0) - time()) > 0) {
    $out['error'] = trim(($out['error'] ?? '') . ' Steadfast search limit reached. Try again in ' . max(1, (int)ceil($wait / 60)) . ' minutes.');
  } elseif ($sf) {   // Steadfast's own score (its parcels only)
    [$code, $j, $raw] = ob_jhttp('GET', 'https://portal.packzy.com/api/v1/fraud_check/score/' . $ph, ob_cour_headers($c, 'steadfast'));
    if ($code === 429) ob_meta_set('sf_pause', (string)(time() + 1800));
    $d = isset($j['data']) && is_array($j['data']) ? $j['data'] : $j;
    if (is_array($d) && isset($d['total_parcels'])) {
      $out = ['ok' => true, 'phone' => $ph, 'at' => time(), 'source' => 'Steadfast', 'total' => (int)$d['total_parcels'], 'success' => (int)($d['delivered_parcels'] ?? 0),
        'cancel' => (int)($d['cancelled_parcels'] ?? 0), 'risk' => (string)($d['risk_level'] ?? ''), 'reports' => (int)($d['merchant_reports'] ?? 0), 'parts' => []];
      $out['parts'][] = ['name' => 'Steadfast', 'total' => $out['total'], 'ok' => $out['success'], 'bad' => $out['cancel']];
    } elseif (is_array($d) && $code >= 200 && $code < 300 && (array_key_exists('delivery_ratio', $d) || isset($d['volume_band']))) {
      // since autumn 2026 Steadfast gives percentages and a size band, no parcel counts; an empty ratio = no finished parcels yet
      $pc = fn($v) => is_numeric($v) ? max(0, min(100, (int)round((float)$v))) : null;
      $rep = $d['total_reports'] ?? $d['fraud_reports'] ?? 0;
      $out = ['ok' => true, 'phone' => $ph, 'at' => time(), 'source' => 'Steadfast', 'total' => null, 'success' => null, 'cancel' => null, 'parts' => [],
        'ratio' => $pc($d['delivery_ratio'] ?? null), 'cancelRatio' => $pc($d['cancellation_ratio'] ?? null), 'band' => is_string($d['volume_band'] ?? null) ? $d['volume_band'] : '',
        'range' => is_scalar($d['volume_range'] ?? null) ? (string)$d['volume_range'] : '', 'reports' => is_array($rep) ? count($rep) : (int)$rep];
    } elseif ($code === 429) $out['error'] = trim(($out['error'] ?? '') . ' Steadfast search limit reached: your account has used all its searches for now. Try again later.');
    else $out['error'] = trim(($out['error'] ?? '') . ' Steadfast: ' . ob_cour_err($code, is_array($j) ? $j : null, $raw));
  }
  if (!$out['ok'] && empty($out['error'])) $out['error'] = 'Add a BD Courier key or your Steadfast keys in Courier settings to check couriers.';
  if (!$out['ok'] && $old) return $old + ['cached' => true, 'note' => $out['error']];   // an older score is better than none
  if ($out['ok']) { if ($out['total'] !== null) $out['ratio'] = $out['total'] ? round($out['success'] * 100 / $out['total']) : null; ob_meta_set($key, json_encode($out)); }
  return $out;
}

/** Incomplete orders: checkouts where the customer typed a mobile number but did not place the order. */
function ob_inc_list(): array { return json_decode((string)(ob_meta_get('inc_list') ?? ''), true) ?: []; }
function ob_inc_save(array $L): void { ob_meta_set('inc_list', json_encode(array_slice(array_values($L), 0, 300), JSON_UNESCAPED_UNICODE)); }
function ob_inc_drop(string $phone): void {
  $ph = ob_cour_phone($phone); if ($ph === '') return;
  $L = ob_inc_list(); $n = count($L); $L = array_filter($L, fn($x) => ($x['phone'] ?? '') !== $ph);
  if (count($L) !== $n) ob_inc_save($L);
}

/** The last courier sends (shown in Admin → Courier & fraud API), so a failed send can be checked later. */
function ob_cour_log(string $id, string $p, bool $ok, string $msg): void {
  $L = json_decode((string)(ob_meta_get('cour_log') ?? ''), true) ?: [];
  array_unshift($L, ['t' => time(), 'id' => $id, 'p' => $p, 'ok' => $ok, 'm' => mb_substr($msg, 0, 300)]);
  ob_meta_set('cour_log', json_encode(array_slice($L, 0, 20), JSON_UNESCAPED_UNICODE));
}
