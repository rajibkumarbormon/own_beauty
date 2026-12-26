<?php
// Own Beauty BD — SMS gateway, OTP codes and Meta Conversions API (server-side events).
// Secrets (API keys, tokens) live only in the database table ob_meta, never in files or the public config.
if (!defined('OB')) { http_response_code(404); exit; }

const OB_SMS_DEFAULT = [
  'on' => false, 'provider' => 'bulksmsbd', 'key' => '', 'user' => '', 'pass' => '', 'sender' => '', 'url' => '', 'method' => 'GET', 'okText' => '',
  'otpRegister' => false, 'otpReset' => true, 'orderCustomer' => true, 'adminAlert' => false, 'adminNumbers' => '', 'paid' => false, 'review' => false,
  'status' => ['Pending' => false, 'Confirmed' => true, 'On Hold' => false, 'Packaging' => false, 'Shipped' => true, 'Delivered' => true, 'Cancelled' => true, 'Returning' => false, 'Returned' => false],
  'tpl' => [
    'otp' => 'Your Own Beauty BD code is {code}. It expires in 5 minutes. Do not share it with anyone.',
    'order' => 'Dear {name}, your Own Beauty BD order {order} (Tk {total}) is received. We will call you soon. Thank you!',
    'status' => 'Own Beauty BD: your order {order} is now {status}. Questions? Call {hotline}',
    'st_Pending' => 'Own Beauty BD: your order {order} is waiting for confirmation. We will call you soon.',
    'st_Confirmed' => 'Dear {name}, your Own Beauty BD order {order} (Tk {total}) is confirmed and will be packed soon. Help: {hotline}',
    'st_Shipped' => 'Good news {name}! Your Own Beauty BD order {order} is on the way. Please keep Tk {due} ready. Help: {hotline}',
    'st_Delivered' => 'Your Own Beauty BD order {order} is delivered. Thank you, {name}! Please rate your products at {website}',
    'st_Cancelled' => 'Your Own Beauty BD order {order} has been cancelled. If this is a mistake, please call {hotline}.',
    'st_On Hold' => 'Own Beauty BD: we could not reach you about order {order}. Please call {hotline} so we can send it.',
    'st_Packaging' => 'Own Beauty BD: your order {order} is being packed now. It will be handed to the courier soon.',
    'st_Returning' => 'Own Beauty BD: your order {order} was not delivered and is coming back to us. If you still want it, please call {hotline}.',
    'st_Returned' => 'Own Beauty BD: your order {order} came back to us. If you still want it, please call {hotline}.',
    'paid' => 'We received Tk {total} for your Own Beauty BD order {order}. Thank you, {name}!',
    'review' => 'Hi {name}, we hope you love your Own Beauty BD order {order}! Please rate it here: {reviewlink} Thank you!',
    'admin' => 'New order {order}: Tk {total} from {name} ({phone})',
  ],
];
const OB_CAPI_DEFAULT = ['on' => false, 'pixel' => '', 'token' => '', 'test' => ''];

function ob_cfg(string $k, array $def): array { $v = json_decode((string)ob_meta_get($k), true); return is_array($v) ? array_replace_recursive($def, $v) : $def; }
function ob_sms_cfg(): array { return ob_cfg('sms_cfg', OB_SMS_DEFAULT); }
function ob_capi_cfg(): array { return ob_cfg('capi_cfg', OB_CAPI_DEFAULT); }
function ob_store(): array { return ob_get('config', 'store') ?: []; }

function ob_http(string $method, string $url, $body = null, array $headers = [], int $timeout = 8): array {
  static $ch = null;   // one line stays open, so several SMS in a row do not connect again each time
  if ($ch) curl_reset($ch); else $ch = curl_init();
  $opt = [CURLOPT_URL => $url, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_HTTPHEADER => $headers, CURLOPT_USERAGENT => 'OwnBeauty/1.0'];
  if ($method === 'POST') { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = is_array($body) ? http_build_query($body) : (string)$body; }
  curl_setopt_array($ch, $opt);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
  if ($res === false && !curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME)) {   // could not even connect, so nothing was sent: one more try at once
    $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
  }
  return ['code' => $code, 'body' => $res === false ? '' : (string)$res, 'err' => $err];
}
function ob_sms_number(string $p, bool $with88 = true): string { $p = ob_norm_phone($p); return $p ? ($with88 ? '88' . $p : $p) : ''; }

const OB_SMS_TYPE = ['test' => 1, 'otp' => 1, 'order' => 1, 'status' => 1, 'paid' => 1, 'review' => 1, 'admin' => 1, 'custom' => 1];
/** SMS history: its own table, so nothing drops out by itself. gone = 0: in the history; else the time it was cleared (kept under "Cleared" until deleted for ever). */
function ob_sms_table(): void {
  static $done = false; if ($done) return; $done = true;
  if (ob_meta_get('sms_tab') !== null) return;
  $my = ob_driver() === 'mysql';
  ob_pdo()->exec('CREATE TABLE IF NOT EXISTS ob_sms (id ' . ($my ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT') . ', t BIGINT NOT NULL, phone VARCHAR(30) NOT NULL, msg TEXT NOT NULL, ok TINYINT NOT NULL, skip TINYINT NOT NULL,'
    . ' info TEXT NOT NULL, type VARCHAR(20) NOT NULL, ref VARCHAR(60) NOT NULL, w INT NULL, gone BIGINT NOT NULL DEFAULT 0' . ($my ? ', KEY g (gone, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ')'));
  // the first one here moves the old list over; a second visitor at the same moment finds the mark and does not
  try { ob_pdo()->prepare('INSERT INTO ob_meta (k,v) VALUES (?,?)')->execute(['sms_tab', '1']); } catch (Throwable $e) { return; }
  foreach (array_reverse(json_decode((string)ob_meta_get('sms_log'), true) ?: []) as $l) if (is_array($l)) ob_sms_row($l);
}
function ob_sms_row(array $l): void {
  ob_pdo()->prepare('INSERT INTO ob_sms (t,phone,msg,ok,skip,info,type,ref,w) VALUES (?,?,?,?,?,?,?,?,?)')->execute([(int)($l['t'] ?? time()), mb_substr((string)($l['to'] ?? ''), 0, 30), (string)($l['msg'] ?? ''),
    empty($l['ok']) ? 0 : 1, empty($l['skip']) ? 0 : 1, (string)($l['info'] ?? ''), mb_substr((string)($l['type'] ?? 'custom'), 0, 20), mb_substr((string)($l['ref'] ?? ''), 0, 60), isset($l['w']) ? (int)$l['w'] : null]);
}
/** The part of the history that is asked for, as SQL: box (now / old), f (all / ok / fail / skip), q (number, order or words), ids, max (nothing newer than what the page showed) */
function ob_sms_where(array $in, bool $f = true): array {
  $w = [($in['box'] ?? '') === 'old' ? 'gone>0' : 'gone=0']; $v = [];
  if ($f && isset(OB_SMS_F[$in['f'] ?? ''])) $w[] = OB_SMS_F[$in['f']];
  $q = trim(mb_substr((string)($in['q'] ?? ''), 0, 60));
  if ($q !== '') { $w[] = "(phone LIKE ? ESCAPE '!' OR ref LIKE ? ESCAPE '!' OR msg LIKE ? ESCAPE '!')"; $x = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; array_push($v, $x, $x, $x); }
  if (isset($in['ids'])) { $ids = array_slice(array_map('intval', (array)$in['ids']), 0, 500); $w[] = 'id IN (' . implode(',', $ids ?: [0]) . ')'; }
  if (!empty($in['max'])) { $w[] = 'id<=?'; $v[] = (int)$in['max']; }
  return [implode(' AND ', $w), $v];
}
const OB_SMS_F = ['ok' => 'ok=1', 'fail' => 'ok=0 AND skip=0', 'skip' => 'skip=1'];
function ob_sms_rows(array $in = [], int $limit = 50, int $from = 0): array {
  ob_sms_table(); [$w, $v] = ob_sms_where($in);
  $s = ob_pdo()->prepare("SELECT * FROM ob_sms WHERE $w ORDER BY id DESC LIMIT $limit OFFSET $from"); $s->execute($v); $out = [];
  foreach ($s as $r) $out[] = ['id' => (int)$r['id'], 't' => (int)$r['t'], 'to' => $r['phone'], 'msg' => $r['msg'], 'ok' => (bool)$r['ok'], 'skip' => (bool)$r['skip'], 'info' => $r['info'], 'type' => $r['type'], 'ref' => $r['ref'], 'gone' => (int)$r['gone']]
    + ($r['w'] === null ? [] : ['w' => (int)$r['w']]);
  return $out;
}
function ob_sms_counts(array $in = []): array {
  ob_sms_table(); [$w, $v] = ob_sms_where($in, false);
  $s = ob_pdo()->prepare("SELECT COUNT(*) a, COALESCE(SUM(ok),0) k, COALESCE(SUM(skip),0) s, COALESCE(MAX(id),0) m FROM ob_sms WHERE $w"); $s->execute($v); $r = $s->fetch();
  return ['all' => (int)$r['a'], 'ok' => (int)$r['k'], 'skip' => (int)$r['s'], 'fail' => (int)$r['a'] - (int)$r['k'] - (int)$r['s'], 'max' => (int)$r['m']];
}
// every SMS (sent, failed or skipped) goes into the log shown in Admin → SMS → History; codes are never stored
function ob_sms_log(string $to, string $msg, bool $ok, string $info, string $type = 'custom', string $ref = '', bool $skipped = false, array $more = []): void {
  $parts = max(1, ob_sms_parts($msg));   // counted before the code is hidden: the dots would make it a Bangla SMS
  if ($type === 'otp') $msg = preg_replace('/\b\d{4,8}\b/', '••••••', $msg);
  try { ob_sms_table(); ob_sms_row(['t' => time(), 'to' => $to, 'msg' => mb_substr($msg, 0, 480), 'ok' => $ok, 'info' => mb_substr($info, 0, 200), 'type' => $type, 'ref' => mb_substr($ref, 0, 40), 'skip' => $skipped] + $more); } catch (Throwable $e) { error_log('Own Beauty BD SMS history: ' . $e->getMessage()); }   // the history must never stop the next SMS
  if ($ok) { $k = 'sms_n_' . date('Ym'); ob_meta_set($k, (string)((int)(ob_meta_get($k) ?? 0) + $parts));
    try { ob_pdo()->prepare("UPDATE ob_meta SET v=v+? WHERE k='sms_used'")->execute([$parts]); } catch (Throwable $e) {} }   // our own balance count; added in the database, so two SMS at once both count
}
/** Our own count of the SMS balance, for an SMS company without a balance check (Barta): the balance the shop wrote down, less every SMS sent since. null = not set yet. */
function ob_sms_own_balance(): ?array {
  $b = json_decode((string)ob_meta_get('sms_bal'), true); if (!is_array($b)) return null;
  $used = (int)(ob_meta_get('sms_used') ?? 0); $tk = $b['unit'] === 'tk';
  $left = max(0, round($b['amt'] - $used * ($tk ? $b['rate'] : 1), 2)); $sms = $tk ? (int)floor(round($left / $b['rate'], 6)) : (int)$left;
  return $b + ['used' => $used, 'left' => $left, 'sms' => $sms, 'isLow' => $sms <= $b['low']];
}
function ob_sms_own_balance_set(string $unit, float $amt, float $rate, int $low): string {
  $tk = $unit === 'tk';
  if (!is_finite($amt) || $amt < 0 || $amt > 1e8) return 'Write the balance as a number, 0 or more.';
  if ($tk && (!is_finite($rate) || $rate < 0.01 || $rate > 100)) return 'Write the price of one SMS in taka, for example 0.50.';
  ob_meta_set('sms_bal', json_encode(['unit' => $tk ? 'tk' : 'sms', 'amt' => $tk ? round($amt, 2) : floor($amt), 'rate' => $tk ? round($rate, 4) : 0, 'low' => max(0, min(1000000, $low)), 't' => time()]));
  ob_meta_set('sms_used', '0'); return '';
}
/** How many SMS a message uses: 160 letters (English) or 70 (Bangla/Unicode) per SMS, less when it is longer. */
function ob_sms_parts(string $m): int { $u = preg_match('/[^\x00-\x7F]/', $m); $n = mb_strlen($m); return $u ? ($n <= 70 ? 1 : (int)ceil($n / 67)) : ($n <= 160 ? 1 : (int)ceil($n / 153)); }

// send one SMS; returns [ok, provider reply]
function ob_sms_send(string $phone, string $msg, ?array $c = null, bool $force = false, string $type = 'custom', string $ref = ''): array {
  $c = $c ?: ob_sms_cfg();
  $msg = trim((string)preg_replace('/[ \t]{2,}/', ' ', $msg));
  // one curly quote, long dash or ৳ turns an English SMS into the 70-letter kind (more parts, slower and dearer): use the plain sign
  $plain = strtr($msg, ['‘' => "'", '’' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...', '৳' => 'Tk ', "\u{00A0}" => ' ']);
  if (!preg_match('/[^\x00-\x7F]/', $plain)) $msg = (string)preg_replace('/ {2,}/', ' ', $plain);
  $skip = function (string $why) use ($phone, $msg, $type, $ref) { ob_sms_log(ob_sms_number($phone, false) ?: $phone, $msg, false, $why, $type, $ref, true); return [false, $why]; };
  if (!$c['on'] && !$force) return $skip('Not sent: SMS master switch is off (Admin → SMS → Gateway)');
  $n88 = ob_sms_number($phone); if (!$n88) return $skip('Not sent: not a valid Bangladeshi mobile number');
  if (!$c['key'] && $c['provider'] !== 'custom') return $skip('Not sent: API key is missing');
  if ($c['provider'] === 'barta' && ($c['user'] === '' || $c['pass'] === '' || $c['sender'] === '')) return $skip('Not sent: Barta needs a username, password and Sender ID (Admin → SMS → Gateway)');
  $t0 = microtime(true);
  switch ($c['provider']) {
    case 'barta':   // Barta Gateway (Digicon): JSON body + X-api-key header; recipients must be a plain string (their guide shows a list, the server refuses it); answers {"status":"Success"}
      $r = ob_http('POST', 'https://barta.digicontechnologies.com/api/send/message', json_encode(['username' => $c['user'], 'password' => $c['pass'], 'smsType' => 'TRANSACTIONAL', 'senderCli' => $c['sender'], 'message' => $msg, 'recipients' => $n88], JSON_UNESCAPED_UNICODE),
        ['Content-Type: application/json', 'Accept: application/json', 'X-api-key: ' . $c['key']], 15);
      $j = json_decode($r['body'], true); $ok = $r['code'] >= 200 && $r['code'] < 300 && is_array($j) && is_string($j['status'] ?? null) && strcasecmp(trim($j['status']), 'success') === 0; break;
    case 'bulksmsbd':
      $r = ob_http('GET', 'http://bulksmsbd.net/api/smsapi?' . http_build_query(['api_key' => $c['key'], 'type' => 'text', 'number' => $n88, 'senderid' => $c['sender'], 'message' => $msg]), null, [], 15);
      $j = json_decode($r['body'], true); $ok = isset($j['response_code']) && (int)$j['response_code'] === 202; break;
    case 'smsnetbd':
      $q = ['api_key' => $c['key'], 'msg' => $msg, 'to' => $n88]; if ($c['sender']) $q['sender_id'] = $c['sender'];
      $r = ob_http('POST', 'https://api.sms.net.bd/sendsms', $q, [], 15);
      $j = json_decode($r['body'], true); $ok = isset($j['error']) && (int)$j['error'] === 0; break;
    case 'greenweb':
      $r = ob_http('POST', 'https://api.greenweb.com.bd/api.php', ['token' => $c['key'], 'to' => $n88, 'message' => $msg], [], 15);
      $ok = stripos($r['body'], 'Ok:') !== false; break;
    default: // custom gateway: {number} {number88} {message} {apikey} {sender}
      $map = ['{number}' => ob_sms_number($phone, false), '{number88}' => $n88, '{message}' => rawurlencode($msg), '{apikey}' => rawurlencode($c['key']), '{sender}' => rawurlencode($c['sender'])];
      $url = strtr($c['url'], $map);
      if (!preg_match('#^https?://#i', $url)) return [false, 'Custom gateway URL must start with http:// or https://'];
      if ($c['method'] === 'POST') { [$base, $qs] = array_pad(explode('?', $url, 2), 2, ''); $r = ob_http('POST', $base, $qs, [], 15); }
      else $r = ob_http('GET', $url, null, [], 15);
      $ok = $r['code'] >= 200 && $r['code'] < 300 && ($c['okText'] === '' || stripos($r['body'], $c['okText']) !== false);
  }
  $info = $r['err'] ?: ('HTTP ' . $r['code'] . ' ' . trim(strip_tags($r['body'])));
  // how long the SMS company took to take it (ms), and how long after the order or the button press that was (w)
  $end = microtime(true); $from = (float)($GLOBALS['OB_SMS_FROM'] ?? $_SERVER['REQUEST_TIME_FLOAT'] ?? $t0);
  ob_sms_log(ob_sms_number($phone, false), $msg, $ok, $info, $type, $ref, false, ['ms' => (int)round(($end - $t0) * 1000), 'w' => (int)round(($end - $from) * 1000)]);
  return [$ok, $info];
}
function ob_sms_balance(array $c): string {
  if (!$c['key']) return 'API key is missing';
  switch ($c['provider']) {
    case 'bulksmsbd': $r = ob_http('GET', 'http://bulksmsbd.net/api/getBalanceApi?api_key=' . rawurlencode($c['key'])); break;
    case 'smsnetbd': $r = ob_http('GET', 'https://api.sms.net.bd/user/balance/?api_key=' . rawurlencode($c['key'])); break;
    case 'greenweb': $r = ob_http('GET', 'https://api.greenweb.com.bd/g_api.php?token=' . rawurlencode($c['key']) . '&balance'); break;
    case 'barta': return 'Barta has no balance check. Set the balance in the Balance box; the shop counts it down.';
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
  return ob_sms_send($phone, ob_fill($c['tpl']['otp'], ['code' => $code, 'shop' => 'Own Beauty BD']), $c, false, 'otp', $purpose);
}
function ob_otp_check(string $phone, string $purpose, string $code): bool {
  $k = ob_otp_key($phone, $purpose); $v = json_decode((string)ob_meta_get($k), true);
  if (!$v || $v['exp'] < time() || $v['tries'] >= 5) return false;
  if (!password_verify(trim($code), $v['h'])) { $v['tries']++; ob_meta_set($k, json_encode($v)); return false; }
  ob_meta_set($k, '{}'); return true;
}

// ---- Meta Conversions API ----
function ob_h($v): string { return hash('sha256', strtolower(trim((string)$v))); }
// Graph API version: Meta retires a version about two years after it comes out
const OB_GRAPH = 'v23.0';
/** $source 'website' (a visitor on the site) or 'phone_call' (an order the shop typed in): then the shop's own IP/browser is not sent. */
function ob_capi(string $event, array $user, array $custom, string $eventId, ?array $c = null, string $source = 'website', string $url = ''): array {
  $c = $c ?: ob_capi_cfg();
  if (!$c['on'] || !$c['pixel'] || !$c['token']) return [false, 'Conversions API is off or not set up'];
  $web = $source === 'website';
  $ud = $web ? ['client_ip_address' => ob_ip(), 'client_user_agent' => (string)($_SERVER['HTTP_USER_AGENT'] ?? '')] : [];
  if (!empty($user['phone']) && ($n = ob_sms_number($user['phone']))) $ud['ph'] = [ob_h($n)];
  if (!empty($user['email'])) $ud['em'] = [ob_h($user['email'])];
  if (!empty($user['name'])) { $parts = preg_split('/\s+/', trim($user['name'])); $ud['fn'] = [ob_h($parts[0])]; if (count($parts) > 1) $ud['ln'] = [ob_h(end($parts))]; }
  if (!empty($user['city']) && ($cty = strtolower(preg_replace('/[^a-z]/i', '', explode(' ', trim($user['city']))[0])))) $ud['ct'] = [ob_h($cty)];
  $ud['country'] = [ob_h('bd')];
  // external_id: the customer account and this browser's visitor id (the browser Pixel sends the same visitor id, so Meta can join both)
  $xid = []; if (!empty($user['id'])) $xid[] = ob_h($user['id']);
  if ($web && preg_match('/^v_[A-Za-z0-9]{22}$/', (string)($_COOKIE['ob_uid'] ?? ''))) $xid[] = ob_h($_COOKIE['ob_uid']);
  if ($xid) $ud['external_id'] = array_values(array_unique($xid));
  if ($web) foreach (['fbp' => '_fbp', 'fbc' => '_fbc'] as $k => $ck) if (!empty($_COOKIE[$ck])) $ud[$k] = (string)$_COOKIE[$ck];
  $data = ['data' => [[ 'event_name' => $event, 'event_time' => time(), 'event_id' => $eventId, 'action_source' => $source,
    'user_data' => $ud, 'custom_data' => $custom ]]];
  if ($web) $data['data'][0]['event_source_url'] = $url !== '' ? $url : rtrim(SITE_URL, '/') . '/';
  if ($c['test']) $data['test_event_code'] = $c['test'];
  $r = ob_http('POST', 'https://graph.facebook.com/' . OB_GRAPH . '/' . rawurlencode($c['pixel']) . '/events?access_token=' . rawurlencode($c['token']), json_encode($data), ['Content-Type: application/json']);
  $ok = $r['code'] === 200 && strpos($r['body'], 'events_received') !== false;
  ob_meta_set('capi_last', json_encode(['t' => time(), 'event' => $event, 'ok' => $ok, 'info' => mb_substr($r['err'] ?: $r['body'], 0, 300)]));
  return [$ok, $r['err'] ?: $r['body']];
}

// ---- after an order document is saved ----
/** Words that can be used in SMS texts for one order. */
function ob_order_vars(array $o): array {
  $store = ob_store(); $paid = !empty($o['paid']) || ($o['pay'] ?? 'cod') !== 'cod';
  return ['name' => trim((string)($o['name'] ?? '')) ?: 'Customer', 'order' => $o['id'] ?? '', 'total' => number_format((float)($o['total'] ?? 0)), 'due' => $paid ? '0' : number_format((float)($o['total'] ?? 0)),
    'status' => $o['status'] ?? '', 'phone' => $o['phone'] ?? '', 'hotline' => $store['hotline'] ?? '', 'shop' => 'Own Beauty BD', 'district' => $o['district'] ?? '',
    'courier' => $o['courier'] ?? '', 'tracking' => $o['trk'] ?? '', 'items' => (string)count($o['items'] ?? []), 'website' => 'ownbeauty.com.bd', 'reviewlink' => ob_review_link((string)($o['id'] ?? ''))];
}
/** Text for an order status SMS (its own text, or the general one). */
function ob_status_text(array $sms, string $st): string { $t = trim((string)($sms['tpl']['st_' . $st] ?? '')); return $t !== '' ? $t : (string)$sms['tpl']['status']; }

function ob_after_orders(?array $before, array $after, bool $byAdmin = false): void {
  $old = []; foreach (($before['list'] ?? []) as $o) if (isset($o['id'])) $old[$o['id']] = $o;
  $sms = ob_sms_cfg();
  foreach (($after['list'] ?? []) as $o) {
    if (!isset($o['id'])) continue;
    $v = ob_order_vars($o);
    if (!isset($old[$o['id']])) {
      if (!empty($o['phone'])) { require_once __DIR__ . '/courier.php'; ob_inc_drop((string)$o['phone']); }
      // limits stop anyone from using fake orders to send many SMS
      // (many customers of one mobile company share an address, so that limit is wider than the one for a number)
      if (!$byAdmin && (ob_rate_hit('neword' . ob_ip(), 15, 3600) || (!empty($o['phone']) && ob_rate_hit('neword' . ob_norm_phone($o['phone']), 3, 3600)))) {
        if ($sms['orderCustomer'] && !empty($o['phone'])) ob_sms_log(ob_sms_number($o['phone'], false), ob_fill($sms['tpl']['order'], $v), false, 'Not sent: too many orders from this number or address in one hour', 'order', $o['id'], true);
        continue;
      }
      if ($sms['orderCustomer'] && !empty($o['phone'])) ob_sms_send($o['phone'], ob_fill($sms['tpl']['order'], $v), $sms, false, 'order', $o['id']);
      if ($sms['adminAlert']) foreach (preg_split('/[\s,]+/', $sms['adminNumbers']) as $n) if (trim($n) !== '') ob_sms_send($n, ob_fill($sms['tpl']['admin'], $v), $sms, false, 'admin', $o['id']);
      $items = $o['items'] ?? [];
      ob_capi('Purchase', ['phone' => $o['phone'] ?? '', 'email' => $o['email'] ?? '', 'name' => $o['name'] ?? '', 'city' => $o['district'] ?? ''],
        ['currency' => 'BDT', 'value' => (float)($o['total'] ?? 0), 'order_id' => $o['id'], 'content_type' => 'product',
         'content_ids' => array_values(array_map(fn($i) => (string)($i['id'] ?? ''), $items)),
         'contents' => array_values(array_map(fn($i) => ['id' => (string)($i['id'] ?? ''), 'quantity' => (int)($i['q'] ?? 1), 'item_price' => (float)($i['p'] ?? 0)], $items)),
         'num_items' => array_sum(array_map(fn($i) => (int)($i['q'] ?? 1), $items))], 'order_' . $o['id'], null, $byAdmin ? 'phone_call' : 'website');
      continue;
    }
    if (!$byAdmin) continue;
    $was = $old[$o['id']]; $st = (string)($o['status'] ?? 'Pending');
    if (($was['status'] ?? 'Pending') !== $st) {
      if (empty($o['phone'])) ob_sms_log('', "Order {$o['id']} → $st", false, 'Not sent: the order has no phone number', 'status', $o['id'], true);
      elseif (empty($sms['status'][$st])) ob_sms_log(ob_sms_number($o['phone'], false), ob_fill(ob_status_text($sms, $st), $v), false, "Not sent: the \"$st\" SMS is turned off (Admin → SMS → Automatic SMS)", 'status', $o['id'], true);
      else ob_sms_send($o['phone'], ob_fill(ob_status_text($sms, $st), $v), $sms, false, 'status', $o['id']);
      // ask for a review once the parcel is delivered
      if ($st === 'Delivered' && !empty($sms['review']) && !empty($o['phone']) && empty($was['reviewAsked'])) ob_sms_send($o['phone'], ob_fill($sms['tpl']['review'], $v), $sms, false, 'review', $o['id']);
    }
    if (empty($was['paid']) && !empty($o['paid']) && !empty($o['phone'])) {
      if (!empty($sms['paid'])) ob_sms_send($o['phone'], ob_fill($sms['tpl']['paid'], $v), $sms, false, 'paid', $o['id']);
    }
  }
}
// send the answer to the browser first, then do slow work (SMS, Meta) without making the customer wait
function ob_json_then(array $x, callable $after): void {
  ignore_user_abort(true);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // else the next click of the same person waits until the SMS is out
  http_response_code(200); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  $out = json_encode($x, JSON_UNESCAPED_UNICODE); header('Content-Length: ' . strlen($out)); header('Connection: close');
  echo $out; @ob_end_flush(); @flush();
  if (function_exists('litespeed_finish_request')) litespeed_finish_request(); elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
  try { $after(); } catch (Throwable $e) { error_log('Own Beauty BD notify: ' . $e->getMessage()); }
  exit;
}

// ---- Website-down alert (Admin → SMS management → Website down alert). uptime.php is checked from outside every hour.
function ob_up_cfg(): array { $c = json_decode((string)(ob_meta_get('up_cfg') ?? ''), true); return (is_array($c) ? $c : []) + ['on' => true, 'numbers' => '']; }
/** Who gets the alert: the numbers set for it, else the new-order alert numbers, else the store hotline */
function ob_up_numbers(?array $c = null): array {
  $c = $c ?: ob_up_cfg(); $sms = ob_sms_cfg();
  foreach ([(string)$c['numbers'], (string)$sms['adminNumbers'], (string)((ob_store())['hotline'] ?? '01934237130')] as $src) {
    $to = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $src))));
    if ($to) return $to;
  }
  return [];
}
function ob_up_send(string $msg, string $ref): array {
  $sms = ob_sms_cfg(); $res = [];
  foreach (ob_up_numbers() as $n) { [$ok, $info] = ob_sms_send($n, $msg, $sms, true, 'admin', $ref); $res[] = ['to' => $n, 'sent' => (bool)$ok, 'info' => $ok ? '' : (string)$info]; }
  return $res;
}
