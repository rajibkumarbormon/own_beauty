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
      if (is_file($f)) { header("Content-Type: $type"); header('Cache-Control: public, max-age=31536000, immutable'); header('X-Content-Type-Options: nosniff'); readfile($f); exit; }
    }
    http_response_code(404); exit;
  }

  ob_schema();
  $visitor = ob_uid();
  $me = ob_current_user();
  $uid = $me ? 'u_' . $me['id'] : $visitor;
  $admin = ob_is_admin();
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
        'history' => array_values(array_map(fn($h) => ['s' => (string)($h['s'] ?? ''), 'at' => (string)($h['at'] ?? '')], array_filter((array)($o['history'] ?? []), fn($h) => in_array($h['s'] ?? '', ['Pending', 'Confirmed', 'Shipped', 'Delivered', 'Cancelled'], true))))];
    };
    ob_json(['ok' => true, 'byPhone' => $byPhone, 'orders' => array_map($mask, array_slice($hits, 0, 5))]);
  }
  if ($a === 'me') { $sc = ob_sms_cfg();
    // after answering, keep wholesale prices and stock fresh when a sync is due (the visitor does not wait for it)
    ob_json_then(['uid' => $uid, 'admin' => $admin, 'user' => ob_public_user($me), 'otp' => ['register' => $sc['on'] && $sc['otpRegister'], 'reset' => $sc['on'] && $sc['otpReset']]],
      function () { session_write_close(); require_once __DIR__ . '/wholesale.php'; ws_maybe_sync(); }); }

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

  // ---- admin: SMS and tracking settings (secrets stay on the server) ----
  // ---- admin: wholesale shop link (the API key stays on the server) ----
  // Admin → Inventory → "Set up inventory.ownbeauty.com.bd": installs the separate inventory app (GitHub: ownbeauty_inventory)
  // in its own folder next to the shop (~/inventory.ownbeauty.com.bd), connects it to this shop's database, and asks cPanel
  // (its own uapi command on this server, no password needed) to point the subdomain at that folder and get an SSL certificate.
  if ($a === 'subsetup') {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    session_write_close(); @set_time_limit(180);
    $sub = 'inventory'; $root = 'ownbeauty.com.bd'; $fqdn = "$sub.$root"; $steps = [];
    $can = function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
    $uapi = ''; foreach (['/usr/bin/uapi', '/usr/local/cpanel/bin/uapi'] as $u) if (@is_executable($u)) { $uapi = $u; break; }
    $run = function (string $mod, string $fn, array $args) use ($uapi) {
      $cmd = escapeshellarg($uapi) . ' --output=json ' . escapeshellarg($mod) . ' ' . escapeshellarg($fn);
      foreach ($args as $k => $v) $cmd .= ' ' . escapeshellarg("$k=$v");
      $j = json_decode((string)@shell_exec($cmd . ' 2>&1'), true);
      $r = $j['result'] ?? null;
      return ['ok' => (int)($r['status'] ?? 0) === 1, 'err' => implode(' ', (array)($r['errors'] ?? [])), 'data' => $r['data'] ?? null, 'raw' => $j === null];
    };
    $home = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? (string)(posix_getpwuid(posix_geteuid())['dir'] ?? '') : (string)getenv('HOME');
    if ($home === '' && preg_match('#^(/home\d*/[^/]+)/#', __DIR__ . '/', $m)) $home = $m[1];
    $home = rtrim($home, '/'); $rel = $fqdn; $dest = "$home/$rel";
    // 1) the app's files, from its GitHub repository (public)
    $inst = false;
    if ($home === '') $steps[] = ['Inventory app', false, 'Could not work out your cPanel home folder.'];
    elseif (!class_exists('ZipArchive')) $steps[] = ['Inventory app', false, 'This hosting is missing the PHP "zip" extension (cPanel → Select PHP Version → Extensions → zip).'];
    else {
      $zf = tempnam(sys_get_temp_dir(), 'obinv'); $fh = fopen($zf, 'wb'); $ch = curl_init('https://codeload.github.com/rajibkumarbormon/ownbeauty_inventory/zip/refs/heads/main');
      curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 90, CURLOPT_USERAGENT => 'own-beauty-shop', CURLOPT_FAILONERROR => true]);
      $ok = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $e = curl_error($ch); curl_close($ch); fclose($fh);
      $z = new ZipArchive(); $n = 0;
      if (!$ok || $z->open($zf) !== true) $steps[] = ['Inventory app', false, "Could not download it from GitHub ($code $e). Is the ownbeauty_inventory repository Public?"];
      else {
        if (!is_dir($dest)) @mkdir($dest, 0755, true);
        for ($i = 0; $i < $z->numFiles; $i++) {
          $r = preg_replace('#^[^/]+/#', '', $z->getNameIndex($i));
          if ($r === '' || substr($r, -1) === '/' || strpos($r, '..') !== false || $r[0] === '/' || explode('/', $r)[0] === 'test' || basename($r) === 'config.php') continue;
          if (!is_dir(dirname("$dest/$r"))) @mkdir(dirname("$dest/$r"), 0755, true);
          $data = $z->getFromIndex($i); if ($data !== false && @file_put_contents("$dest/$r", $data) !== false) $n++;
        }
        $z->close();
        // connect it to this shop: the same database settings (read from the shop's own config.php, never copied)
        $cfg = "<?php\n// Made by the shop (Admin → Inventory → Set it up): use the shop's database and settings.\nrequire " . var_export(__DIR__ . '/config.php', true) . ";\nif (!defined('SHOP_DIR')) define('SHOP_DIR', " . var_export(__DIR__, true) . ");\nif (!defined('SHOP_URL')) define('SHOP_URL', 'https://$root');\n";
        $inst = $n > 0 && @file_put_contents("$dest/config.php", $cfg) !== false;
        $steps[] = ['Inventory app', $inst, $inst ? "Installed $n files in ~/$rel and connected to the shop's database" : "Could not write to ~/$rel (folder permissions)."];
      }
      @unlink($zf);
    }
    // 2) the subdomain on that folder, and its certificate
    if (!$can || $uapi === '') $steps[] = ['cPanel subdomain', false, ($can ? 'This server does not let the website use cPanel\'s own tools (uapi not found).' : 'This server does not let the website run cPanel\'s own tools (shell_exec is switched off).') . " In cPanel → Domains, set the Document Root of $fqdn to $rel."];
    elseif ($inst) {
      // cPanel versions differ in how the folder of an existing subdomain is changed: try each way, and check the result
      $cpapi2 = ''; foreach (['/usr/bin/cpapi2', '/usr/local/cpanel/bin/cpapi2'] as $u) if (@is_executable($u)) { $cpapi2 = $u; break; }
      $api2 = function (string $mod, string $fn, array $args) use ($cpapi2) {
        if ($cpapi2 === '') return ['ok' => false, 'err' => 'cpapi2 not found'];
        $cmd = escapeshellarg($cpapi2) . ' --output=json ' . escapeshellarg($mod) . ' ' . escapeshellarg($fn);
        foreach ($args as $k => $v) $cmd .= ' ' . escapeshellarg("$k=$v");
        $j = json_decode((string)@shell_exec($cmd . ' 2>&1'), true); $r = $j['cpanelresult'] ?? [];
        $d = $r['data'][0] ?? []; $ok = empty($r['error']) && (!isset($d['result']) || (int)$d['result'] === 1);
        return ['ok' => $ok, 'err' => (string)($r['error'] ?? $d['reason'] ?? ($j === null ? 'no answer' : ''))];
      };
      $docroot = function () use ($run, $fqdn) { $r = $run('DomainInfo', 'single_domain_data', ['domain' => $fqdn]); return $r['ok'] ? (string)($r['data']['documentroot'] ?? '') : null; };
      $atDest = fn(bool $ifUnknown = false) => ($d = $docroot()) === null ? $ifUnknown : substr(rtrim($d, '/'), -strlen("/$rel")) === "/$rel";   // unknown when cPanel cannot say
      $r = $run('SubDomain', 'addsubdomain', ['domain' => $sub, 'rootdomain' => $root, 'dir' => $rel, 'disallowdot' => 0]);
      $exists = !$r['ok'] && preg_match('/already exist|exists/i', $r['err']);
      if (!$exists) $steps[] = ['cPanel subdomain', $r['ok'], $r['ok'] ? "Made, on the folder ~/$rel" : ($r['raw'] ? 'cPanel did not answer.' : $r['err'])];
      elseif ($atDest()) $steps[] = ['cPanel subdomain', true, "Already on the folder ~/$rel"];
      else {
        $tries = [
          fn() => $run('SubDomain', 'changedocroot', ['domain' => $fqdn, 'dir' => $rel]),
          fn() => $run('SubDomain', 'changedocroot', ['domain' => $sub, 'rootdomain' => $root, 'dir' => $rel]),
          fn() => $api2('SubDomain', 'changedocroot', ['subdomain' => $sub, 'rootdomain' => $root, 'dir' => $rel]),
        ];
        $done = false; $errs = [];
        foreach ($tries as $t) { $x = $t(); if ($x['ok'] && $atDest(true)) { $done = true; break; } if ($x['err'] !== '') $errs[] = $x['err']; }
        $now = $docroot();
        $steps[] = ['cPanel subdomain', $done, $done ? "Its folder is now ~/$rel" : 'Its folder could not be changed (' . implode(' / ', array_unique(array_filter($errs))) . ')' . ($now ? ". It is still $now" : '') . ". In cPanel → Domains → $fqdn → Manage, set the Document Root to $rel."];
      }
      $r = $run('SSL', 'start_autossl_check', []);
      $steps[] = ['SSL certificate (AutoSSL)', $r['ok'], $r['ok'] ? 'Asked cPanel for a free certificate. It can take a few minutes up to a few hours.' : ($r['err'] ?: 'Could not start AutoSSL.')];
    }
    $ip = @gethostbyname($fqdn); $dns = $ip !== $fqdn && filter_var($ip, FILTER_VALIDATE_IP);
    $steps[] = ['DNS', (bool)$dns, $dns ? "$fqdn points to $ip" : "$fqdn does not point anywhere yet. Add it in your DNS (Cloudflare): type CNAME, name inventory, target $root, proxied."];
    $code = 0;
    if ($dns) { $ch = curl_init("https://$fqdn/login.php"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false]); curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $e = curl_error($ch); curl_close($ch);
      $steps[] = ['Opens with https', $code === 200, $code === 200 ? "https://$fqdn works" : ($code ? "It answers with HTTP $code. Wait for the certificate, then check again." : "Not reachable yet ($e). Wait for the certificate, then check again.")]; }
    $all = !array_filter($steps, fn($x) => !$x[1]);
    if ($all) ob_meta_set('sub_ok', (string)time());
    ob_json(['ok' => $all, 'url' => "https://$fqdn", 'steps' => $steps]);
  }

  if (in_array($a, ['wscfg', 'wssync', 'wsitems', 'wssugg'], true)) {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    session_write_close(); require_once __DIR__ . '/wholesale.php';
    if ($a === 'wssync') {   // reading the whole wholesale shop takes about a minute: answer now, sync after
      $lock = (int)(ob_meta_get('ws_lock') ?? 0);
      if ($lock > time() - 300) ob_json(['started' => false, 'running' => true]);
      if (!ws_ready(ws_cfg())) ob_json(['started' => false, 'error' => 'Add the wholesale shop address first.']);
      ob_json_then(['started' => true], function () { @set_time_limit(300); ws_sync('manual'); });
    }
    if ($a === 'wsitems') ob_json(['items' => json_decode((string)(ob_meta_get('ws_items') ?? ''), true) ?: []]);
    if ($a === 'wssugg') ob_json(['sugg' => json_decode((string)(ob_meta_get('ws_sugg') ?? ''), true) ?: []]);
    $c = ws_cfg();
    if (!empty($in['save'])) {
      $n = (array)($in['cfg'] ?? []);
      foreach (['on', 'cost', 'out', 'qty', 'autoSku', 'autoName'] as $k) $c[$k] = !empty($n[$k]);
      $c['mode'] = ($n['mode'] ?? '') === 'feed' ? 'feed' : 'site';
      $c['site'] = rtrim(mb_substr(trim((string)($n['site'] ?? 'https://wholesalemart.bd')), 0, 200), '/');
      if (!preg_match('#^https://[a-z0-9.-]+$#i', $c['site'])) ob_json(['error' => 'The wholesale shop address must look like https://wholesalemart.bd'], 422);
      $c['user'] = mb_substr(trim((string)($n['user'] ?? '')), 0, 160);
      if ((string)($n['pass'] ?? '') !== '') $c['pass'] = (string)$n['pass'];
      if (!empty($n['clearPass'])) $c['pass'] = '';
      $c['url'] = mb_substr(trim((string)($n['url'] ?? '')), 0, 600);
      if ($c['url'] !== '' && !preg_match('#^https://#i', $c['url'])) ob_json(['error' => 'The feed address must start with https://'], 422);
      $c['every'] = max(5, min(1440, (int)($n['every'] ?? 30)));
      if (trim((string)($n['key'] ?? '')) !== '') $c['key'] = trim((string)$n['key']);
      if (!empty($n['clearKey'])) $c['key'] = '';
      if (!empty($n['newHook'])) $c['hook'] = bin2hex(random_bytes(16));
      ob_meta_set('ws_cfg', json_encode($c));
    }
    $pub = $c; $pub['hasKey'] = $c['key'] !== ''; $pub['keyHint'] = $c['key'] ? str_repeat('•', 6) . substr($c['key'], -4) : ''; $pub['key'] = '';
    $pub['hasPass'] = $c['pass'] !== ''; $pub['pass'] = '';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $pub['hookUrl'] = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'ownbeauty.com.bd') . '/wholesale.php?key=' . $c['hook']; unset($pub['hook']);
    ob_json(['cfg' => $pub, 'running' => (int)(ob_meta_get('ws_lock') ?? 0) > time() - 300, 'last' => json_decode((string)(ob_meta_get('ws_last') ?? ''), true), 'log' => json_decode((string)(ob_meta_get('ws_log') ?? ''), true) ?: []]);
  }

  if (in_array($a, ['smscfg', 'smstest', 'smsbalance', 'smssend', 'smslogclear', 'trackcfg', 'capitest'], true)) {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if ($a === 'smscfg') {
      $c = ob_sms_cfg();
      if (!empty($in['save'])) {
        $n = (array)($in['cfg'] ?? []);
        foreach (['on','otpRegister','otpReset','orderCustomer','adminAlert','paid','review'] as $k) $c[$k] = !empty($n[$k]);
        $c['provider'] = in_array($n['provider'] ?? '', ['bulksmsbd','smsnetbd','greenweb','custom'], true) ? $n['provider'] : 'bulksmsbd';
        foreach (['sender' => 40, 'url' => 600, 'okText' => 60, 'adminNumbers' => 200] as $k => $len) $c[$k] = mb_substr(trim((string)($n[$k] ?? '')), 0, $len);
        $c['method'] = ($n['method'] ?? '') === 'POST' ? 'POST' : 'GET';
        if (trim((string)($n['key'] ?? '')) !== '') $c['key'] = trim((string)$n['key']);
        if (!empty($n['clearKey'])) $c['key'] = '';
        foreach (array_keys(OB_SMS_DEFAULT['status']) as $st) $c['status'][$st] = !empty($n['status'][$st]);
        foreach (array_keys(OB_SMS_DEFAULT['tpl']) as $k) { $t = trim((string)($n['tpl'][$k] ?? '')); $c['tpl'][$k] = $t !== '' ? mb_substr($t, 0, 480) : OB_SMS_DEFAULT['tpl'][$k]; }
        if (strpos($c['tpl']['otp'], '{code}') === false) ob_json(['error' => 'The OTP message must contain {code}.'], 422);
        ob_meta_set('sms_cfg', json_encode($c, JSON_UNESCAPED_UNICODE));
      }
      $pub = $c; $pub['hasKey'] = $c['key'] !== ''; $pub['keyHint'] = $c['key'] ? str_repeat('•', 6) . substr($c['key'], -4) : ''; $pub['key'] = '';
      ob_json(['cfg' => $pub, 'defaults' => OB_SMS_DEFAULT['tpl'], 'log' => json_decode((string)ob_meta_get('sms_log'), true) ?: [],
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
    if ($a === 'smslogclear') { ob_meta_set('sms_log', '[]'); ob_json(['ok' => true]); }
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
  if (in_array($a, ['users', 'useradd', 'userdel', 'userpass', 'useractive'], true)) {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if ($a === 'users') {
      $rows = ob_pdo()->query("SELECT * FROM ob_users ORDER BY CASE role WHEN 'owner' THEN 0 WHEN 'admin' THEN 1 ELSE 2 END, id DESC")->fetchAll();
      ob_json(['users' => array_map('ob_public_user', $rows), 'me' => $me ? (int)$me['id'] : 0]);
    }
    if (!$post) ob_json(['error' => 'bad request'], 400);
    if ($a === 'useradd') {
      $name = $str('name', 80); $email = strtolower($str('email', 190)); $pw = (string)($in['password'] ?? '');
      if ($name === '') ob_json(['error' => 'Write the admin\'s name.'], 422);
      if (!ob_valid_email($email)) ob_json(['error' => 'A valid email address is needed for every admin.'], 422);
      if (strlen($pw) < 10) ob_json(['error' => 'Admin passwords need at least 10 characters.'], 422);
      if (ob_user_by('email', $email)) ob_json(['error' => 'This email already has an account.'], 409);
      ob_pdo()->prepare('INSERT INTO ob_users (role,name,email,pass,created) VALUES (?,?,?,?,?)')->execute(['admin', $name, $email, password_hash($pw, PASSWORD_DEFAULT), ob_now()]);
      ob_mail($email, 'You are now an Own Beauty BD admin', "Hello $name,\n\nYou were added as an admin of the Own Beauty BD shop.\nLog in here with this email address: " . rtrim(SITE_URL, '/') . "/login.php\n\nThe password was set by the person who added you. You can change it after logging in (Admin → Users → My account).\n\nOwn Beauty BD");
      ob_json(['ok' => true]);
    }
    $t = ob_user((int)($in['id'] ?? 0));
    if (!$t) ob_json(['error' => 'Account not found.'], 404);
    if ($t['role'] === 'owner') ob_json(['error' => 'The shop owner account cannot be changed here.'], 403);
    if ($me && (int)$t['id'] === (int)$me['id']) ob_json(['error' => 'Use My account to change your own login.'], 403);
    if ($a === 'userdel') { ob_pdo()->prepare('DELETE FROM ob_users WHERE id=?')->execute([$t['id']]); ob_json(['ok' => true]); }
    if ($a === 'useractive') { ob_pdo()->prepare('UPDATE ob_users SET active=? WHERE id=?')->execute([empty($in['active']) ? 0 : 1, $t['id']]); ob_json(['ok' => true]); }
    if ($a === 'userpass') {
      $pw = (string)($in['password'] ?? '');
      if (strlen($pw) < (ob_is_staff($t) ? 10 : 6)) ob_json(['error' => 'That password is too short.'], 422);
      ob_set_password((int)$t['id'], $pw); ob_json(['ok' => true]);
    }
  }
  session_write_close();

  if ($a === 'col') {
    $c = $_GET['c'] ?? '';
    if (!in_array($c, OB_COLS, true)) ob_json(['error' => 'bad collection'], 400);
    if (in_array($c, OB_PRIVATE, true) && !$admin) ob_json(['error' => 'permission-denied'], 403);
    $v = ob_meta_get('v_' . $c) ?? '0';
    if (($_GET['v'] ?? '') === $v) ob_json(['same' => true, 'v' => $v]);
    $s = ob_pdo()->prepare('SELECT id, data FROM ob_docs WHERE col=? ORDER BY id'); $s->execute([$c]);
    $rows = [];
    foreach ($s as $r) $rows[] = ['id' => $r['id'], 'data' => json_decode($r['data'], true) ?: new stdClass()];
    ob_json(['v' => $v, 'docs' => $rows]);
  }

  if ($a === 'doc') {
    [$c, $id] = ob_path($_GET['p'] ?? '');
    if (in_array($c, OB_PRIVATE, true) && !$admin && $id !== $uid) ob_json(['error' => 'permission-denied'], 403);
    $d = ob_get($c, $id);
    $sig = $d === null ? 'none' : md5(json_encode($d));
    if (($_GET['v'] ?? '') === $sig) ob_json(['same' => true, 'v' => $sig]);
    ob_json(['v' => $sig, 'exists' => $d !== null, 'data' => $d ?? new stdClass()]);
  }

  if ($a === 'set' || $a === 'update' || $a === 'delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    [$c, $id] = ob_path($_GET['p'] ?? '');
    $mine = in_array($c, OB_SELF_WRITE, true) && $id === $uid;
    if ($c === 'reviews' && !$admin && !$me) ob_json(['error' => 'Please log in to write a review.'], 401);
    if (!$admin && !$mine) ob_json(['error' => 'permission-denied'], 403);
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
    ob_json(['id' => $id, 'url' => "/_blob/$id"]);
  }

  if ($a === 'photopack') {             // install the product photo packs from this shop's GitHub repository
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    @set_time_limit(120);
    require __DIR__ . '/photopack.php';
    ob_json(ob_photopack(25, !empty($in['run'])));
  }

  if ($a === 'import' || $a === 'importimg') {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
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
