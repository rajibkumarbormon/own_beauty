<?php
// Own Beauty — SMS gateway, OTP codes and Meta Conversions API (server-side events).
// Secrets (API keys, tokens) live only in the database table ob_meta, never in files or the public config.
if (!defined('OB')) { http_response_code(404); exit; }

const OB_SMS_DEFAULT = [
  'on' => false, 'provider' => 'bulksmsbd', 'key' => '', 'sender' => '', 'url' => '', 'method' => 'GET', 'okText' => '',
  'otpRegister' => false, 'otpReset' => true, 'orderCustomer' => true, 'adminAlert' => false, 'adminNumbers' => '',
  'status' => ['Confirmed' => true, 'Shipped' => true, 'Delivered' => true, 'Cancelled' => true],
  'tpl' => [
    'otp' => 'Your Own Beauty code is {code}. It expires in 5 minutes. Do not share it with anyone.',
    'order' => 'Dear {name}, your Own Beauty order {order} (Tk {total}) is received. We will call you soon. Thank you!',
    'status' => 'Own Beauty: your order {order} is now {status}. Questions? Call {hotline}',
    'admin' => 'New order {order}: Tk {total} from {name} ({phone})',
  ],
];
const OB_CAPI_DEFAULT = ['on' => false, 'pixel' => '', 'token' => '', 'test' => ''];

function ob_cfg(string $k, array $def): array { $v = json_decode((string)ob_meta_get($k), true); return is_array($v) ? array_replace_recursive($def, $v) : $def; }
function ob_sms_cfg(): array { return ob_cfg('sms_cfg', OB_SMS_DEFAULT); }
function ob_capi_cfg(): array { return ob_cfg('capi_cfg', OB_CAPI_DEFAULT); }
function ob_store(): array { return ob_get('config', 'store') ?: []; }

function ob_http(string $method, string $url, $body = null, array $headers = [], int $timeout = 8): array {
  $ch = curl_init($url);
  $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'OwnBeauty/1.0'];
  if ($method === 'POST') { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = is_array($body) ? http_build_query($body) : (string)$body; }
  curl_setopt_array($ch, $opt);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
  return ['code' => $code, 'body' => $res === false ? '' : (string)$res, 'err' => $err];
}
function ob_sms_number(string $p, bool $with88 = true): string { $p = ob_norm_phone($p); return $p ? ($with88 ? '88' . $p : $p) : ''; }

function ob_sms_log(string $to, string $msg, bool $ok, string $info): void {
  $log = json_decode((string)ob_meta_get('sms_log'), true) ?: [];
  array_unshift($log, ['t' => time(), 'to' => $to, 'msg' => mb_substr($msg, 0, 160), 'ok' => $ok, 'info' => mb_substr($info, 0, 200)]);
  ob_meta_set('sms_log', json_encode(array_slice($log, 0, 50), JSON_UNESCAPED_UNICODE));
}

// send one SMS; returns [ok, provider reply]
function ob_sms_send(string $phone, string $msg, ?array $c = null, bool $force = false): array {
  $c = $c ?: ob_sms_cfg();
  if (!$c['on'] && !$force) return [false, 'SMS is turned off'];
  $n88 = ob_sms_number($phone); if (!$n88) return [false, 'Not a valid Bangladeshi mobile number'];
  if (!$c['key'] && $c['provider'] !== 'custom') return [false, 'API key is missing'];
  switch ($c['provider']) {
    case 'bulksmsbd':
      $r = ob_http('GET', 'http://bulksmsbd.net/api/smsapi?' . http_build_query(['api_key' => $c['key'], 'type' => 'text', 'number' => $n88, 'senderid' => $c['sender'], 'message' => $msg]));
      $j = json_decode($r['body'], true); $ok = isset($j['response_code']) && (int)$j['response_code'] === 202; break;
    case 'smsnetbd':
      $q = ['api_key' => $c['key'], 'msg' => $msg, 'to' => $n88]; if ($c['sender']) $q['sender_id'] = $c['sender'];
      $r = ob_http('POST', 'https://api.sms.net.bd/sendsms', $q);
      $j = json_decode($r['body'], true); $ok = isset($j['error']) && (int)$j['error'] === 0; break;
    case 'greenweb':
      $r = ob_http('POST', 'https://api.greenweb.com.bd/api.php', ['token' => $c['key'], 'to' => $n88, 'message' => $msg]);
      $ok = stripos($r['body'], 'Ok:') !== false; break;
    default: // custom gateway: {number} {number88} {message} {apikey} {sender}
      $map = ['{number}' => ob_sms_number($phone, false), '{number88}' => $n88, '{message}' => rawurlencode($msg), '{apikey}' => rawurlencode($c['key']), '{sender}' => rawurlencode($c['sender'])];
      $url = strtr($c['url'], $map);
      if (!preg_match('#^https?://#i', $url)) return [false, 'Custom gateway URL must start with http:// or https://'];
      if ($c['method'] === 'POST') { [$base, $qs] = array_pad(explode('?', $url, 2), 2, ''); $r = ob_http('POST', $base, $qs); }
      else $r = ob_http('GET', $url);
      $ok = $r['code'] >= 200 && $r['code'] < 300 && ($c['okText'] === '' || stripos($r['body'], $c['okText']) !== false);
  }
  $info = $r['err'] ?: ('HTTP ' . $r['code'] . ' ' . trim(strip_tags($r['body'])));
  ob_sms_log(ob_sms_number($phone, false), $msg, $ok, $info);
  return [$ok, $info];
}
function ob_sms_balance(array $c): string {
  if (!$c['key']) return 'API key is missing';
  switch ($c['provider']) {
    case 'bulksmsbd': $r = ob_http('GET', 'http://bulksmsbd.net/api/getBalanceApi?api_key=' . rawurlencode($c['key'])); break;
    case 'smsnetbd': $r = ob_http('GET', 'https://api.sms.net.bd/user/balance/?api_key=' . rawurlencode($c['key'])); break;
    case 'greenweb': $r = ob_http('GET', 'https://api.greenweb.com.bd/g_api.php?token=' . rawurlencode($c['key']) . '&balance'); break;
    default: return 'Balance check is not available for a custom gateway.';
  }
  return $r['err'] ?: trim(strip_tags($r['body'])) ?: ('HTTP ' . $r['code']);
}
function ob_fill(string $tpl, array $v): string { $m = []; foreach ($v as $k => $x) $m['{' . $k . '}'] = (string)$x; return strtr($tpl, $m); }

// ---- one-time codes ----
function ob_otp_key(string $phone, string $purpose): string { return 'otp_' . sha1($purpose . '|' . $phone); }
function ob_otp_send(string $phone, string $purpose): array {
  $c = ob_sms_cfg();
  $code = (string)random_int(100000, 999999);
  ob_meta_set(ob_otp_key($phone, $purpose), json_encode(['h' => password_hash($code, PASSWORD_DEFAULT), 'exp' => time() + 300, 'tries' => 0]));
  return ob_sms_send($phone, ob_fill($c['tpl']['otp'], ['code' => $code, 'shop' => 'Own Beauty']), $c);
}
function ob_otp_check(string $phone, string $purpose, string $code): bool {
  $k = ob_otp_key($phone, $purpose); $v = json_decode((string)ob_meta_get($k), true);
  if (!$v || $v['exp'] < time() || $v['tries'] >= 5) return false;
  if (!password_verify(trim($code), $v['h'])) { $v['tries']++; ob_meta_set($k, json_encode($v)); return false; }
  ob_meta_set($k, '{}'); return true;
}

// ---- Meta Conversions API ----
function ob_h($v): string { return hash('sha256', strtolower(trim((string)$v))); }
function ob_capi(string $event, array $user, array $custom, string $eventId, ?array $c = null): array {
  $c = $c ?: ob_capi_cfg();
  if (!$c['on'] || !$c['pixel'] || !$c['token']) return [false, 'Conversions API is off or not set up'];
  $ud = ['client_ip_address' => ob_ip(), 'client_user_agent' => (string)($_SERVER['HTTP_USER_AGENT'] ?? '')];
  if (!empty($user['phone']) && ($n = ob_sms_number($user['phone']))) $ud['ph'] = [ob_h($n)];
  if (!empty($user['email'])) $ud['em'] = [ob_h($user['email'])];
  if (!empty($user['name'])) { $parts = preg_split('/\s+/', trim($user['name'])); $ud['fn'] = [ob_h($parts[0])]; if (count($parts) > 1) $ud['ln'] = [ob_h(end($parts))]; }
  if (!empty($user['city'])) $ud['ct'] = [ob_h(preg_replace('/[^a-z]/i', '', $user['city']))];
  $ud['country'] = [ob_h('bd')];
  if (!empty($user['id'])) $ud['external_id'] = [ob_h($user['id'])];
  foreach (['fbp' => '_fbp', 'fbc' => '_fbc'] as $k => $ck) if (!empty($_COOKIE[$ck])) $ud[$k] = (string)$_COOKIE[$ck];
  $data = ['data' => [[ 'event_name' => $event, 'event_time' => time(), 'event_id' => $eventId, 'action_source' => 'website',
    'event_source_url' => rtrim(SITE_URL, '/') . '/', 'user_data' => $ud, 'custom_data' => $custom ]]];
  if ($c['test']) $data['test_event_code'] = $c['test'];
  $r = ob_http('POST', 'https://graph.facebook.com/v19.0/' . rawurlencode($c['pixel']) . '/events?access_token=' . rawurlencode($c['token']), json_encode($data), ['Content-Type: application/json']);
  $ok = $r['code'] === 200 && strpos($r['body'], 'events_received') !== false;
  ob_meta_set('capi_last', json_encode(['t' => time(), 'event' => $event, 'ok' => $ok, 'info' => mb_substr($r['err'] ?: $r['body'], 0, 300)]));
  return [$ok, $r['err'] ?: $r['body']];
}

// ---- after an order document is saved ----
function ob_after_orders(?array $before, array $after, bool $byAdmin = false): void {
  $old = []; foreach (($before['list'] ?? []) as $o) if (isset($o['id'])) $old[$o['id']] = $o;
  $sms = ob_sms_cfg(); $store = ob_store(); $hot = $store['hotline'] ?? '';
  foreach (($after['list'] ?? []) as $o) {
    if (!isset($o['id'])) continue;
    $v = ['name' => $o['name'] ?? '', 'order' => $o['id'], 'total' => number_format((float)($o['total'] ?? 0)), 'status' => $o['status'] ?? '', 'phone' => $o['phone'] ?? '', 'hotline' => $hot, 'shop' => 'Own Beauty'];
    if (!isset($old[$o['id']])) {
      // limits stop anyone from using fake orders to send many SMS
      if (!$byAdmin && (ob_rate_hit('neword' . ob_ip(), 3, 3600) || (!empty($o['phone']) && ob_rate_hit('neword' . ob_norm_phone($o['phone']), 3, 3600)))) continue;
      if ($sms['on'] && $sms['orderCustomer'] && !empty($o['phone'])) ob_sms_send($o['phone'], ob_fill($sms['tpl']['order'], $v), $sms);
      if ($sms['on'] && $sms['adminAlert']) foreach (preg_split('/[\s,]+/', $sms['adminNumbers']) as $n) if (trim($n) !== '') ob_sms_send($n, ob_fill($sms['tpl']['admin'], $v), $sms);
      $items = $o['items'] ?? [];
      ob_capi('Purchase', ['phone' => $o['phone'] ?? '', 'email' => $o['email'] ?? '', 'name' => $o['name'] ?? '', 'city' => $o['district'] ?? ''],
        ['currency' => 'BDT', 'value' => (float)($o['total'] ?? 0), 'order_id' => $o['id'], 'content_type' => 'product',
         'content_ids' => array_values(array_map(fn($i) => (string)($i['id'] ?? ''), $items)),
         'contents' => array_values(array_map(fn($i) => ['id' => (string)($i['id'] ?? ''), 'quantity' => (int)($i['q'] ?? 1), 'item_price' => (float)($i['p'] ?? 0)], $items)),
         'num_items' => array_sum(array_map(fn($i) => (int)($i['q'] ?? 1), $items))], 'order_' . $o['id']);
    } elseif ($byAdmin && ($old[$o['id']]['status'] ?? '') !== ($o['status'] ?? '') && $sms['on'] && !empty($sms['status'][$o['status'] ?? '']) && !empty($o['phone'])) {
      ob_sms_send($o['phone'], ob_fill($sms['tpl']['status'], $v), $sms);
    }
  }
}
// send the answer to the browser first, then do slow work (SMS, Meta) without making the customer wait
function ob_json_then(array $x, callable $after): void {
  ignore_user_abort(true);
  http_response_code(200); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  $out = json_encode($x, JSON_UNESCAPED_UNICODE); header('Content-Length: ' . strlen($out)); header('Connection: close');
  echo $out; @ob_end_flush(); @flush();
  if (function_exists('litespeed_finish_request')) litespeed_finish_request(); elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
  try { $after(); } catch (Throwable $e) { error_log('Own Beauty notify: ' . $e->getMessage()); }
  exit;
}
