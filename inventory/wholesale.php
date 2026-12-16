<?php
// Own Beauty Inventory: link to our wholesale shop (wholesalemart.bd). Moved here from the shop (Admin → Wholesale sync).
// For every product linked to a wholesale item, this keeps our purchase price and stock status up to date. Our own prices,
// names and products stay separate: nothing on the wholesale shop is changed, and only the settings chosen in
// Inventory → Wholesale sync are applied.
//
// Two ways to read the wholesale shop:
//   site (default) — reads wholesalemart.bd's product pages like a visitor. Only in-stock products are listed there, so a
//                    linked product that disappears from the list is out of stock. With the member login saved in the
//                    settings, it signs in first and also reads the wholesale prices. No change on wholesalemart.bd needed.
//   feed           — a JSON/CSV feed from the wholesale shop (needs a developer there).
//
// Called four ways:
//   1. Inventory → Wholesale sync → "Sync now"                    (api.php ?a=wssync)
//   2. by itself every hour (or as set) while the inventory is open (api.php ?a=me)
//   3. by itself while people visit the shop: the shop finds this file through the shared database (ob_meta inv_dir)
//      and calls ws_maybe_sync() after a page has been answered. The settings and results stay in the same database.
//   4. feed mode only, by the wholesale shop (webhook): POST https://inventory.ownbeauty.com.bd/wholesale.php?key=<webhook key>
//
// The same file runs inside the shop (which has its own ob_* helpers) and inside the inventory (ob_* below, on inv_*).
if (!function_exists('ob_meta_get')) {
  function ob_meta_get(string $k): ?string { return inv_meta_get($k); }
  function ob_meta_set(string $k, string $v): void { inv_meta_set($k, $v); }
  function ob_pdo(): PDO { return inv_pdo(); }
  function ob_put(string $col, string $id, array $data): void { inv_doc_put($col, $id, $data); }
}
const WS_DEFAULT = ['on' => false, 'mode' => 'site', 'site' => 'https://wholesalemart.bd', 'user' => '', 'pass' => '',
  'url' => '', 'key' => '', 'hook' => '', 'every' => 60, 'cost' => true, 'out' => true, 'qty' => false, 'autoSku' => true, 'autoName' => true];
const WS_AUTO = 0.75;   // name match score needed to link by itself
const WS_SUGG = 0.5;    // from this score up the match is offered to the admin as a suggestion

function ws_cfg(): array {
  $c = json_decode((string)(ob_meta_get('ws_cfg') ?? ''), true);
  $c = (is_array($c) ? $c : []) + WS_DEFAULT;
  if ($c['hook'] === '') { $c['hook'] = bin2hex(random_bytes(16)); ob_meta_set('ws_cfg', json_encode($c)); }
  return $c;
}
function ws_ready(array $c): bool { return $c['mode'] === 'feed' ? $c['url'] !== '' : $c['site'] !== ''; }
function ws_norm(string $s): string { return preg_replace('/[^a-z0-9]+/', '', strtolower($s)); }
function ws_num($v): float { return is_numeric($v) ? (float)$v : (float)preg_replace('/[^0-9.]/', '', (string)$v); }

/* ---------- names: same brand, same size, most words the same ---------- */
const WS_STOP = ['for', 'with', 'and', 'the', 'of', 'a', 'in', 'to', 'usa', 'uk', 'korea', 'original', 'new', 'version', 'international', 'pack', 'skin', 'ml', 'g'];
const WS_UNIT = ['gm' => 'g', 'gram' => 'g', 'grams' => 'g', 'gr' => 'g', 'g' => 'g', 'ml' => 'ml', 'pc' => 'pcs', 'pcs' => 'pcs', 'piece' => 'pcs', 'pieces' => 'pcs',
  'oz' => 'oz', 'kg' => 'kg', 'l' => 'l', 'ltr' => 'l', 'sheet' => 'pcs', 'sheets' => 'pcs', 'patches' => 'pcs', 'capsules' => 'pcs', 'caps' => 'pcs', 'tablets' => 'pcs', 'pads' => 'pcs'];
function ws_words(string $s): array { preg_match_all('/[a-z0-9]+/', strtolower($s), $m); return $m[0]; }
/** [words, sizes] of a product name, without the brand words */
function ws_toks(string $name, string $brand): array {
  $s = str_replace(['&', '+'], [' and ', ' plus '], strtolower($name));
  $sz = [];
  if (preg_match_all('/(\d+(?:\.\d+)?)\s*(ml|gm|grams?|gr|g|pcs|pc|pieces?|oz|kg|ltr|l|sheets?|patches|capsules|caps|tablets|pads)\b/', $s, $m, PREG_SET_ORDER))
    foreach ($m as $x) { $n = strpos($x[1], '.') !== false ? rtrim(rtrim($x[1], '0'), '.') : $x[1]; $sz[$n . WS_UNIT[$x[2]]] = 1; }
  $bw = array_flip(ws_words($brand)); $w = [];
  foreach (ws_words($s) as $t) if (!in_array($t, WS_STOP, true) && !isset($bw[$t])) $w[$t] = 1;
  return [$w, $sz];
}
function ws_score(array $a, array $b): float {
  [$wa, $sa] = $a; [$wb, $sb] = $b;
  if ($sa && $sb && !array_intersect_key($sa, $sb)) return 0;   // different size: never the same product
  if (!$wa || !$wb) return 0;
  $in = count(array_intersect_key($wa, $wb));
  return $in / (count($wa) + count($wb) - $in);
}

/* ---------- reading the wholesale shop's own pages ---------- */
function ws_curl(string $url, string $jar, array $post = null) {
  $ch = curl_init($url);
  $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_ENCODING => '',
    CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
    CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml', 'Accept-Language: en'], CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; OwnBeautyBD-Sync/1.0)'];
  if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
  curl_setopt_array($ch, $o);
  return $ch;
}
/** Sign in as a member. Returns [signed in?, note] */
function ws_login(array $c, string $base, string $jar): array {
  if ($c['user'] === '' || $c['pass'] === '') return [false, 'No wholesale login saved, so prices are not read (stock still is).'];
  $ch = ws_curl("$base/login", $jar); $h = curl_exec($ch); curl_close($ch);
  if (!is_string($h) || !preg_match('/name="_token"\s+value="([^"]+)"/', $h, $m)) return [false, 'Could not open the wholesale login page.'];
  $ch = ws_curl("$base/login", $jar, ['_token' => html_entity_decode($m[1]), 'email' => $c['user'], 'password' => $c['pass'], 'remember' => 'on']);
  $h = curl_exec($ch); $end = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL); curl_close($ch);
  if (!is_string($h)) return [false, 'The wholesale shop did not answer the login.'];
  if (preg_match('#/login/?(\?|$)#', $end) || preg_match('/type="password"[^>]*name="password"|name="password"[^>]*type="password"/', $h))
    return [false, 'The wholesale shop did not accept the email or password. Check them in the settings.'];
  return [true, ''];
}
/** One listing page → items. $priced: whether this page shows member prices. */
function ws_cards(string $h, bool &$priced): array {
  $out = [];
  foreach (array_slice(explode('class="wm-product-card"', $h), 1) as $card) {
    if (!preg_match('#href="https?://[^/"]+/products/([^"?\#]+)"#', $card, $u)) continue;
    $g = fn($re) => preg_match($re, $card, $x) ? trim(html_entity_decode(strip_tags($x[1]), ENT_QUOTES)) : '';
    $n = $g('#wm-product-title-link"?[^>]*>(.*?)</#s'); $b = $g('#wm-product-brand"?[^>]*>(.*?)</#s');
    $badge = strtolower($g('#wm-stock-badge[^>]*>(.*?)</#s'));
    $price = null; $stock = null;
    if (strpos($card, 'wm-price-note guest') === false) {
      $offer = $card;
      if (($i = strpos($card, 'wm-product-offer')) !== false) $offer = substr($card, $i);
      $offer = preg_replace('#<(del|s|strike)\b.*?</\1>#is', '', $offer);
      $offer = preg_replace('#<[^>]+class="[^"]*(old|mrp|regular|strike|retail|compare)[^"]*"[^>]*>.*?</[a-z]+>#is', '', $offer);
      if (preg_match('/data-(?:wholesale-)?price="([\d.,]+)"/', $card, $x)) $price = ws_num($x[1]);
      elseif (preg_match('/(?:৳|&#2547;|Tk\.?|BDT)\s*([\d,]+(?:\.\d+)?)/u', $offer, $x)) $price = ws_num($x[1]);
      if ($price !== null && $price > 0) $priced = true; else $price = null;
    }
    if (preg_match('/data-stock(?:-qty)?="(\d+)"/', $card, $x)) $stock = (int)$x[1];
    $in = !preg_match('/out of stock|stock out|sold out|unavailable/', $badge) && ($stock === null || $stock > 0);
    $k = strtolower(rawurldecode($u[1]));
    $out[$k] = ['k' => $k, 'n' => mb_substr($n, 0, 160), 'b' => mb_substr($b, 0, 60), 'price' => $price, 'stock' => $stock, 'in' => $in];
  }
  return $out;
}
/** Read every listing page. Returns [items, error, info] — info.complete is false when a page could not be read. */
function ws_fetch_site(array $c): array {
  $base = rtrim(trim($c['site']), '/');
  if (!preg_match('#^https://[a-z0-9.-]+$#i', $base)) return [[], 'The wholesale shop address must look like https://wholesalemart.bd', []];
  $jar = tempnam(sys_get_temp_dir(), 'wsj');
  try {
    [$in, $note] = ws_login($c, $base, $jar);
    $ch = ws_curl("$base/products", $jar); $h = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if (!is_string($h) || $code >= 400) return [[], "Could not open $base/products" . ($code ? " (HTTP $code)" : '') . '.', []];
    $priced = false; $items = ws_cards($h, $priced);
    if (!$items) return [[], 'No products found on the wholesale shop\'s product list. The page may have changed.', []];
    $last = 1; if (preg_match_all('/[?&]page=(\d+)/', $h, $m)) $last = min(400, max(array_map('intval', $m[1])));
    $todo = range(2, max(2, $last)); if ($last < 2) $todo = [];
    $okPages = 1; $tries = [];
    while ($todo) {   // 6 pages at a time, each page tried up to 3 times
      $mh = curl_multi_init(); $hs = [];
      foreach (array_splice($todo, 0, 6) as $p) { $hs[$p] = ws_curl("$base/products?page=$p", $jar); curl_multi_add_handle($mh, $hs[$p]); }
      do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1); } while ($run && $st === CURLM_OK);
      foreach ($hs as $p => $h1) {
        $body = curl_multi_getcontent($h1); $code = (int)curl_getinfo($h1, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($mh, $h1); curl_close($h1);
        $got = $code === 200 && is_string($body) ? ws_cards($body, $priced) : [];
        if ($got || ($code === 200 && strpos((string)$body, 'wm-product-grid') !== false)) { $items += $got; $okPages++; }
        elseif (($tries[$p] = ($tries[$p] ?? 0) + 1) < 3) $todo[] = $p;
      }
      curl_multi_close($mh);
    }
    $prev = (int)(ob_meta_get('ws_cnt') ?? 0);
    $complete = $okPages >= $last && count($items) >= $prev * 0.7;
    if ($complete) ob_meta_set('ws_cnt', (string)count($items));
    if ($in && !$priced) $note = 'Signed in, but no prices were shown. Is this member account approved on the wholesale shop?';
    return [$items, '', ['complete' => $complete, 'pages' => $last, 'okPages' => $okPages, 'login' => $in, 'priced' => $priced, 'note' => $note]];
  } finally { @unlink($jar); }
}

/* ---------- or a feed made by the wholesale shop ---------- */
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
      'b' => mb_substr(trim((string)($pick(['brand', 'brand_name']) ?? '')), 0, 60), 'price' => $price > 0 ? round($price, 2) : null, 'stock' => $stock, 'in' => $in];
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
  if (!ws_ready($c)) return ['ok' => false, 'error' => 'Add the wholesale shop address first.'];
  $lock = (int)(ob_meta_get('ws_lock') ?? 0);   // one sync at a time
  if ($lock > time() - 300) return ['ok' => false, 'error' => 'A sync is already running. Try again in a minute.'];
  ob_meta_set('ws_lock', (string)time());
  @set_time_limit(300);
  $t0 = microtime(true);
  try {
    $info = ['complete' => true];
    if ($c['mode'] === 'feed') [$items, $err] = ws_fetch($c);
    else [$items, $err, $info] = ws_fetch_site($c);
    if ($err !== '') { $r = ['ok' => false, 'at' => time(), 'why' => $why, 'error' => $err]; ob_meta_set('ws_last', json_encode($r, JSON_UNESCAPED_UNICODE)); return $r; }
    $site = $c['mode'] !== 'feed';
    $prods = []; $s = ob_pdo()->prepare('SELECT id, data FROM ob_docs WHERE col=?'); $s->execute(['products']);
    foreach ($s as $row) $prods[$row['id']] = json_decode($row['data'], true) ?: [];
    $inv = []; $s->execute(['inv']);
    foreach ($s as $row) $inv[$row['id']] = json_decode($row['data'], true) ?: [];

    // links: kept as they are; new ones by SKU, then by name (only clear matches link by themselves, the rest are suggestions)
    $taken = [];
    foreach ($inv as $iv) if (!empty($iv['wk'])) $taken[strtolower((string)$iv['wk'])] = 1;
    $byBrand = []; $itTok = [];
    foreach ($items as $lk => $it) { $byBrand[ws_norm($it['b'])][] = $lk; $itTok[$lk] = ws_toks($it['n'], $it['b']); }
    $cand = []; $sugg = [];
    foreach ($prods as $pid => $p) {
      $iv = $inv[$pid] ?? [];
      if (!empty($iv['wk']) || !empty($iv['noLink'])) continue;
      $sku = strtolower(trim((string)($p['sku'] ?? '')));
      if ($c['autoSku'] && $sku !== '' && isset($items[$sku]) && !isset($taken[$sku])) { $cand[] = [2, $pid, $sku]; continue; }
      if (!$c['autoName']) continue;
      $b = ws_norm((string)($p['b'] ?? '')); if ($b === '' || empty($byBrand[$b])) continue;
      $pt = ws_toks((string)($p['n'] ?? ''), (string)($p['b'] ?? '')); $best = [0, '']; $second = 0; $rej = array_flip($iv['rej'] ?? []);
      foreach ($byBrand[$b] as $lk) {
        if (isset($taken[$lk]) || isset($rej[$lk])) continue;
        $sc = ws_score($pt, $itTok[$lk]);
        if ($sc > $best[0]) { $second = $best[0]; $best = [$sc, $lk]; } elseif ($sc > $second) $second = $sc;
      }
      if ($best[0] >= WS_SUGG && $best[0] - $second >= 0.1) $cand[] = [$best[0], $pid, $best[1]];
    }
    usort($cand, fn($a, $b) => $b[0] <=> $a[0]);
    $newLinks = []; $suggTaken = [];
    foreach ($cand as [$sc, $pid, $lk]) {
      if (isset($taken[$lk])) continue;
      if ($sc >= WS_AUTO) { $taken[$lk] = 1; $newLinks[$pid] = $lk; }
      elseif (!isset($suggTaken[$lk])) { $suggTaken[$lk] = 1; $sugg[] = ['id' => (string)$pid, 'k' => $items[$lk]['k'], 'n' => $items[$lk]['n'], 's' => round($sc, 2)]; }
    }

    $now = time(); $changes = []; $linked = 0; $missing = 0; $nP = 0; $nL = 0; $usedKeys = [];
    foreach ($prods as $pid => $p) {
      $iv = $inv[$pid] ?? []; $ivOld = $iv; $pOld = $p;
      if (isset($newLinks[$pid])) { $iv['wk'] = $items[$newLinks[$pid]]['k']; $iv['auto'] = 1; $nL++; }
      $lk = isset($iv['wk']) && $iv['wk'] !== '' ? strtolower((string)$iv['wk']) : '';
      if ($lk === '') continue;
      $linked++; $usedKeys[$lk] = 1;
      $it = $items[$lk] ?? null;
      $name = (string)($p['n'] ?? $pid);
      $was = $iv['ws'] ?? [];
      if (!$it && $site && $info['complete']) {   // not on the list of in-stock products any more = out of stock at wholesale
        $it = ['price' => $was['price'] ?? null, 'stock' => 0, 'in' => false, 'n' => $was['n'] ?? ''];
        $missing++;
      }
      if (!$it) {
        if (empty($was['missing'])) { $iv['ws'] = ['missing' => 1, 'at' => $now] + $was; if (!$site) $changes[] = "$name: not in the wholesale feed any more"; }
        if (!$site) $missing++;
      } else {
        $price = $it['price'] ?? null;
        if ($price === null) $price = $was['price'] ?? null;   // keep the last known price when this read had none
        $iv['ws'] = ['price' => $price, 'stock' => $it['stock'], 'in' => $it['in'], 'n' => $it['n'], 'at' => $now];
        if (($was['price'] ?? null) !== null && $price !== null && (float)$was['price'] !== (float)$price) $changes[] = "$name: wholesale price ৳" . (float)$was['price'] . " → ৳" . (float)$price;
        if ($c['cost'] && ($it['price'] ?? 0) > 0 && (float)($iv['cost'] ?? -1) !== (float)$it['price']) { $iv['cost'] = $it['price']; $iv['costAt'] = $now; }
        $stock = (int)($p['stock'] ?? 0);
        if ($c['qty'] && ($it['stock'] !== null || !$it['in'])) {   // drop-ship: our quantity is the wholesale quantity
          $want = $it['in'] ? max(0, (int)$it['stock']) : 0;
          if ($want !== $stock) { $p['stock'] = $want; $changes[] = "$name: quantity $stock → $want (from wholesale)"; }
          unset($p['wsOut'], $iv['bak']);
        } elseif ($c['out']) {
          if (!$it['in'] && $stock > 0) { $iv['bak'] = $stock; $p['stock'] = 0; $p['wsOut'] = 1; $changes[] = "$name: out of stock at wholesale → set to out of stock (we keep your quantity $stock to bring back)"; }
          elseif ($it['in'] && !empty($p['wsOut'])) { $back = (int)($iv['bak'] ?? 0); $p['stock'] = $back; unset($p['wsOut'], $iv['bak']); $changes[] = "$name: back in stock at wholesale → quantity $back again"; }
        }
      }
      if ($p !== $pOld) { ob_put('products', (string)$pid, $p); $nP++; }
      if ($iv !== $ivOld) ob_put('inv', (string)$pid, $iv);
    }
    $list = array_values(array_map(fn($it) => $it + ['used' => isset($usedKeys[strtolower($it['k'])])], $items));
    ob_meta_set('ws_items', json_encode($list, JSON_UNESCAPED_UNICODE));
    ob_meta_set('ws_sugg', json_encode(array_slice($sugg, 0, 1500), JSON_UNESCAPED_UNICODE));
    $sample = [];
    foreach ($items as $it) if (($it['price'] ?? 0) > 0) { $sample[] = ['n' => $it['n'], 'price' => $it['price']]; if (count($sample) >= 3) break; }
    if ($nL) array_unshift($changes, "$nL product" . ($nL === 1 ? '' : 's') . " linked automatically by name or SKU");
    $r = ['ok' => true, 'at' => $now, 'why' => $why, 'mode' => $site ? 'site' : 'feed', 'items' => count($items), 'linked' => $linked, 'newLinks' => $nL, 'sugg' => count($sugg),
      'missing' => $missing, 'products' => $nP, 'changes' => array_slice($changes, 0, 300), 'more' => max(0, count($changes) - 300), 'secs' => round(microtime(true) - $t0, 1), 'sample' => $sample]
      + array_intersect_key($info, array_flip(['complete', 'pages', 'okPages', 'login', 'priced', 'note']));
    ob_meta_set('ws_last', json_encode($r, JSON_UNESCAPED_UNICODE));
    if ($changes) { $log = json_decode((string)(ob_meta_get('ws_log') ?? ''), true) ?: []; array_unshift($log, ['at' => $now, 'why' => $why, 'changes' => array_slice($changes, 0, 60), 'n' => count($changes)]); ob_meta_set('ws_log', json_encode(array_slice($log, 0, 30), JSON_UNESCAPED_UNICODE)); }
    return $r;
  } finally { ob_meta_set('ws_lock', '0'); }
}
/** Sync by itself when it is due (called after a page has been answered, so visitors never wait). */
function ws_maybe_sync(): void {
  $c = ws_cfg();
  if (!$c['on'] || !ws_ready($c)) return;
  $last = json_decode((string)(ob_meta_get('ws_last') ?? ''), true);
  $tried = (int)(ob_meta_get('ws_try') ?? 0);
  if (max((int)($last['at'] ?? 0), $tried) > time() - max(5, (int)$c['every']) * 60) return;
  ob_meta_set('ws_try', (string)time());
  ws_sync('auto');
}

if (!defined('OB') && !defined('INV')) {   // opened as a web address: the webhook
  define('INV', 1);
  require __DIR__ . '/lib.php';
  header('Content-Type: application/json'); header('X-Robots-Tag: noindex');
  $c = ws_cfg();
  $k = (string)($_GET['key'] ?? $_SERVER['HTTP_X_WEBHOOK_KEY'] ?? '');
  if ($c['hook'] === '' || $k === '' || !hash_equals($c['hook'], $k)) { http_response_code(403); echo '{"error":"bad key"}'; exit; }
  if (!$c['on'] || !ws_ready($c)) { echo '{"ok":false,"error":"sync is off"}'; exit; }
  echo json_encode(ws_sync('webhook', true)); exit;
}
