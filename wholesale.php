<?php
// Own Beauty BD — link to our wholesale shop (wholesalemart.bd).
// The wholesale shop gives a product feed (JSON or CSV: code/SKU, wholesale price, stock). This file reads it and, for every
// product linked to a wholesale item, keeps our purchase price and stock up to date. Our own prices, names and products stay
// separate: nothing on the wholesale shop is changed, and only the settings chosen in Admin → Wholesale sync are applied.
//
// Called three ways:
//   1. Admin → Wholesale sync → "Sync now"                       (api.php ?a=wssync)
//   2. by itself every few minutes while people use the site    (ws_maybe_sync() after a page answer)
//   3. by the wholesale shop when something changes (webhook):   POST https://ownbeauty.com.bd/wholesale.php?key=<webhook key>
const WS_DEFAULT = ['on' => false, 'url' => '', 'key' => '', 'hook' => '', 'every' => 30, 'cost' => true, 'out' => true, 'qty' => false,
  'autoSku' => true, 'autoName' => false];

function ws_cfg(): array {
  $c = json_decode((string)(ob_meta_get('ws_cfg') ?? ''), true);
  $c = (is_array($c) ? $c : []) + WS_DEFAULT;
  if ($c['hook'] === '') { $c['hook'] = bin2hex(random_bytes(16)); ob_meta_set('ws_cfg', json_encode($c)); }
  return $c;
}
function ws_norm(string $s): string { return preg_replace('/[^a-z0-9]+/', '', strtolower($s)); }
function ws_num($v): float { return is_numeric($v) ? (float)$v : (float)preg_replace('/[^0-9.]/', '', (string)$v); }

/** Download the feed. Returns [items keyed by code, error or ''] */
function ws_fetch(array $c): array {
  $url = trim($c['url']);
  if (!preg_match('#^https://[^/\s]+#i', $url)) return [[], 'The feed address must start with https://'];
  $h = ['Accept: application/json, text/csv;q=0.9, */*;q=0.5', 'User-Agent: OwnBeautyBD-Sync/1.0'];
  if ($c['key'] !== '') { $h[] = 'Authorization: Bearer ' . $c['key']; $h[] = 'X-Api-Key: ' . $c['key']; }
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 45,
    CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_HTTPHEADER => $h, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => fn($r, $dt, $d) => $d > 20 * 1024 * 1024 ? 1 : 0]);
  $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch); curl_close($ch);
  if ($body === false) return [[], 'Could not reach the wholesale shop: ' . $err];
  if ($code === 401 || $code === 403) return [[], "The wholesale shop refused the API key (HTTP $code)."];
  if ($code >= 400) return [[], "The wholesale shop answered with an error (HTTP $code)."];
  $rows = ws_parse($body);
  if ($rows === null) return [[], 'The feed is not in a format we understand (JSON list or CSV with a code/SKU and price column).'];
  $items = [];
  foreach ($rows as $r) {
    if (!is_array($r)) continue;
    $r = array_change_key_case($r, CASE_LOWER);
    $pick = function (array $names) use ($r) { foreach ($names as $n) if (isset($r[$n]) && $r[$n] !== '' && !is_array($r[$n])) return $r[$n]; return null; };
    $k = trim((string)($pick(['sku', 'code', 'product_code', 'barcode', 'id', 'product_id']) ?? ''));
    if ($k === '') continue;
    $price = ws_num($pick(['wholesale_price', 'wholesaleprice', 'price', 'sale_price', 'unit_price', 'rate']) ?? 0);
    $stockRaw = $pick(['stock', 'qty', 'quantity', 'stock_qty', 'available', 'inventory']);
    $stock = $stockRaw === null ? null : (int)ws_num($stockRaw);
    $inRaw = $pick(['in_stock', 'instock', 'is_in_stock', 'available_status', 'status', 'stock_status']);
    if ($inRaw === null) $in = $stock === null ? true : $stock > 0;
    else { $s = strtolower(trim((string)$inRaw)); $in = in_array($s, ['1', 'true', 'yes', 'in stock', 'instock', 'in_stock', 'available', 'active'], true) || ($s !== '' && is_numeric($s) && (float)$s > 0); }
    $items[strtolower($k)] = ['k' => $k, 'n' => mb_substr(trim((string)($pick(['name', 'title', 'product_name']) ?? '')), 0, 160),
      'b' => mb_substr(trim((string)($pick(['brand', 'brand_name']) ?? '')), 0, 60), 'price' => round($price, 2), 'stock' => $stock, 'in' => $in];
  }
  if (!$items) return [[], 'The feed has no products with a code/SKU.'];
  return [$items, ''];
}
/** JSON (a list, or {products|data|items: [...]}) or CSV with a header row */
function ws_parse(string $body): ?array {
  $body = trim(preg_replace('/^\xEF\xBB\xBF/', '', $body));
  if ($body === '') return null;
  if ($body[0] === '[' || $body[0] === '{') {
    $j = json_decode($body, true);
    if (!is_array($j)) return null;
    foreach (['products', 'data', 'items', 'results'] as $k) if (isset($j[$k]) && is_array($j[$k])) { $j = $j[$k]; if (isset($j['data']) && is_array($j['data'])) $j = $j['data']; break; }
    return $j && array_keys($j) === range(0, count($j) - 1) ? $j : null;
  }
  $lines = preg_split('/\r\n|\n|\r/', $body);
  $head = str_getcsv(array_shift($lines));
  if (count($head) < 2) return null;
  $head = array_map(fn($h) => strtolower(trim(str_replace(' ', '_', $h))), $head);
  $out = [];
  foreach ($lines as $l) { if (trim($l) === '') continue; $v = str_getcsv($l); $out[] = array_combine($head, array_slice(array_pad($v, count($head), ''), 0, count($head))); }
  return $out;
}

/** Run a sync. $why: manual | auto | webhook. Returns a short report. */
function ws_sync(string $why = 'manual', bool $wait = false): array {
  $c = ws_cfg();
  if ($c['url'] === '') return ['ok' => false, 'error' => 'Add the wholesale feed address first.'];
  // one sync at a time
  $lock = (int)(ob_meta_get('ws_lock') ?? 0);
  if ($lock > time() - 120) return ['ok' => false, 'error' => 'A sync is already running. Try again in a minute.'];
  ob_meta_set('ws_lock', (string)time());
  $t0 = microtime(true);
  try {
    [$items, $err] = ws_fetch($c);
    if ($err !== '') { $r = ['ok' => false, 'at' => time(), 'why' => $why, 'error' => $err]; ob_meta_set('ws_last', json_encode($r, JSON_UNESCAPED_UNICODE)); return $r; }
    $byName = [];
    foreach ($items as $lk => $it) if ($it['n'] !== '') $byName[ws_norm(($it['b'] !== '' && stripos($it['n'], $it['b']) !== 0 ? $it['b'] . ' ' : '') . $it['n'])] = $lk;
    $prods = []; $s = ob_pdo()->prepare('SELECT id, data FROM ob_docs WHERE col=?'); $s->execute(['products']);
    foreach ($s as $row) $prods[$row['id']] = json_decode($row['data'], true) ?: [];
    $inv = []; $s->execute(['inv']);
    foreach ($s as $row) $inv[$row['id']] = json_decode($row['data'], true) ?: [];
    $now = time(); $changes = []; $linked = 0; $missing = 0; $nP = 0; $nI = 0; $usedKeys = [];
    foreach ($prods as $pid => $p) {
      $iv = $inv[$pid] ?? []; $ivOld = $iv; $pOld = $p;
      $lk = isset($iv['wk']) && $iv['wk'] !== '' ? strtolower((string)$iv['wk']) : '';
      if ($lk === '' && empty($iv['noLink'])) {   // automatic links (can be changed by hand in the admin)
        $sku = strtolower(trim((string)($p['sku'] ?? '')));
        if ($c['autoSku'] && $sku !== '' && isset($items[$sku])) $lk = $sku;
        elseif ($c['autoName'] && ($nk = $byName[ws_norm((string)($p['n'] ?? ''))] ?? null)) $lk = $nk;
        if ($lk !== '') { $iv['wk'] = $items[$lk]['k']; $iv['auto'] = 1; }
      }
      if ($lk === '') continue;
      $linked++; $usedKeys[$lk] = 1;
      $it = $items[$lk] ?? null;
      $name = (string)($p['n'] ?? $pid);
      if (!$it) {
        if (empty($iv['ws']['missing'])) { $iv['ws'] = ['missing' => 1, 'at' => $now] + ($iv['ws'] ?? []); $changes[] = "$name: not in the wholesale feed any more"; }
        $missing++;
      } else {
        $was = $iv['ws'] ?? [];
        $iv['ws'] = ['price' => $it['price'], 'stock' => $it['stock'], 'in' => $it['in'], 'n' => $it['n'], 'at' => $now];
        if (($was['price'] ?? null) !== null && (float)$was['price'] !== (float)$it['price']) $changes[] = "$name: wholesale price ৳" . (float)$was['price'] . " → ৳" . (float)$it['price'];
        if ($c['cost'] && $it['price'] > 0 && (float)($iv['cost'] ?? -1) !== (float)$it['price']) { $iv['cost'] = $it['price']; $iv['costAt'] = $now; }
        $stock = (int)($p['stock'] ?? 0);
        if ($c['qty']) {   // drop-ship: our quantity is the wholesale quantity
          $want = $it['in'] ? max(0, (int)($it['stock'] ?? $stock)) : 0;
          if ($want !== $stock) { $p['stock'] = $want; $changes[] = "$name: quantity $stock → $want (from wholesale)"; }
          unset($p['wsOut'], $iv['bak']);
        } elseif ($c['out']) {
          if (!$it['in'] && $stock > 0) { $iv['bak'] = $stock; $p['stock'] = 0; $p['wsOut'] = 1; $changes[] = "$name: out of stock at wholesale → set to out of stock (we keep your quantity $stock to bring back)"; }
          elseif ($it['in'] && !empty($p['wsOut'])) { $back = (int)($iv['bak'] ?? 0); $p['stock'] = $back; unset($p['wsOut'], $iv['bak']); $changes[] = "$name: back in stock at wholesale → quantity $back again"; }
        }
      }
      if ($p !== $pOld) { ob_put('products', (string)$pid, $p); $nP++; }
      if ($iv !== $ivOld) { ob_put('inv', (string)$pid, $iv); $nI++; }
    }
    $list = array_values(array_map(fn($it) => $it + ['used' => isset($usedKeys[strtolower($it['k'])])], $items));
    ob_meta_set('ws_items', json_encode($list, JSON_UNESCAPED_UNICODE));
    $r = ['ok' => true, 'at' => $now, 'why' => $why, 'items' => count($items), 'linked' => $linked, 'missing' => $missing,
      'products' => $nP, 'changes' => array_slice($changes, 0, 300), 'more' => max(0, count($changes) - 300), 'secs' => round(microtime(true) - $t0, 1)];
    ob_meta_set('ws_last', json_encode($r, JSON_UNESCAPED_UNICODE));
    if ($changes) { $log = json_decode((string)(ob_meta_get('ws_log') ?? ''), true) ?: []; array_unshift($log, ['at' => $now, 'why' => $why, 'changes' => array_slice($changes, 0, 60), 'n' => count($changes)]); ob_meta_set('ws_log', json_encode(array_slice($log, 0, 30), JSON_UNESCAPED_UNICODE)); }
    return $r;
  } finally { ob_meta_set('ws_lock', '0'); }
}
/** Sync by itself when it is due (called after a page has been answered, so visitors never wait). */
function ws_maybe_sync(): void {
  $c = ws_cfg();
  if (!$c['on'] || $c['url'] === '') return;
  $last = json_decode((string)(ob_meta_get('ws_last') ?? ''), true);
  $tried = (int)(ob_meta_get('ws_try') ?? 0);
  if (max((int)($last['at'] ?? 0), $tried) > time() - max(5, (int)$c['every']) * 60) return;
  ob_meta_set('ws_try', (string)time());
  @set_time_limit(120);
  ws_sync('auto');
}

if (!defined('OB')) {   // opened as a web address: the webhook
  define('OB', 1);
  require __DIR__ . '/lib.php';
  header('Content-Type: application/json');
  $c = ws_cfg();
  $k = (string)($_GET['key'] ?? $_SERVER['HTTP_X_WEBHOOK_KEY'] ?? '');
  if ($c['hook'] === '' || $k === '' || !hash_equals($c['hook'], $k)) { http_response_code(403); echo '{"error":"bad key"}'; exit; }
  if (!$c['on'] || $c['url'] === '') { echo '{"ok":false,"error":"sync is off"}'; exit; }
  echo json_encode(ws_sync('webhook', true)); exit;
}
