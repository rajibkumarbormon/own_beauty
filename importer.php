<?php
// Own Beauty — reads a product page on another website and returns its details.
// Used only by the admin "Import from link" page through api.php.
if (!defined('OB')) { http_response_code(404); exit; }

function imp_safe_url(string $url): string {
  $url = trim($url);
  $p = parse_url($url);
  if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) throw new Exception('Please paste a full link that starts with https://');
  if (!empty($p['user']) || !empty($p['pass'])) throw new Exception('That link is not allowed.');
  $port = $p['port'] ?? null;
  if ($port && !defined('OB_IMPORT_ALLOW_LOCAL') && !in_array((int)$port, [80, 443], true)) throw new Exception('That link is not allowed.');
  if (!defined('OB_IMPORT_ALLOW_LOCAL')) {
    $ips = @gethostbynamel($p['host']) ?: [];
    if (!$ips) throw new Exception('Could not find that website. Check the link.');
    foreach ($ips as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new Exception('That link is not allowed.');
  }
  return $url;
}
function imp_get(string $url, int $max = 6000000, ?string &$ctype = null): string {
  $url = imp_safe_url($url);
  $ch = curl_init($url);
  $buf = '';
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_ENCODING => '',
    CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
    CURLOPT_HTTPHEADER => ['Accept: text/html,application/json,image/*;q=0.9,*/*;q=0.8', 'Accept-Language: en-US,en;q=0.9'],
    CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf, $max) { $buf .= $d; return strlen($buf) > $max ? 0 : strlen($d); },
  ]);
  $ok = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $loc = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
  $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
  curl_close($ch);
  static $hops = 0;
  if ($code >= 300 && $code < 400 && $loc) { if (++$hops > 4) throw new Exception('Too many redirects.'); $r = imp_get($loc, $max, $ctype); $hops = 0; return $r; }
  $hops = 0;
  if (strlen($buf) > $max) throw new Exception('That page is too big.');
  if (!$ok && $buf === '') throw new Exception('Could not open that link (the website did not answer).');
  if ($code >= 400) throw new Exception("The website refused the request (error $code).");
  return $buf;
}
function imp_abs(string $u, string $base): string {
  $u = html_entity_decode(trim($u), ENT_QUOTES);
  if ($u === '') return '';
  if (strpos($u, '//') === 0) return 'https:' . $u;
  if (preg_match('#^https?://#i', $u)) return $u;
  $b = parse_url($base); $root = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
  if ($u[0] === '/') return $root . $u;
  return $root . rtrim(dirname($b['path'] ?? '/'), '/') . '/' . $u;
}
function imp_num($v): float { if (is_numeric($v)) return (float)$v; $s = preg_replace('/[^0-9.]/', '', str_replace(',', '', (string)$v)); return $s === '' ? 0 : (float)$s; }
function imp_text(?string $html): string {
  $html = (string)$html; if (strpos($html, '&lt;') !== false) $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $t = preg_replace('#<(br|/p|/li|/h\d|/div)[^>]*>#i', "\n", (string)$html);
  $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $t = preg_replace("/[ \t\x{00A0}]+/u", ' ', $t);
  return trim(preg_replace("/\n\s*\n+/", "\n\n", $t));
}
function imp_meta(string $html, string $prop): string {
  if (preg_match('#<meta[^>]+(?:property|name)=["\']' . preg_quote($prop, '#') . '["\'][^>]*content=["\']([^"\']*)#i', $html, $m)) return html_entity_decode($m[1], ENT_QUOTES);
  if (preg_match('#<meta[^>]+content=["\']([^"\']*)["\'][^>]*(?:property|name)=["\']' . preg_quote($prop, '#') . '["\']#i', $html, $m)) return html_entity_decode($m[1], ENT_QUOTES);
  return '';
}
function imp_jsonld(string $html): ?array {
  if (!preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $mm)) return null;
  foreach ($mm[1] as $raw) {
    $j = json_decode(trim($raw), true); if (!$j) continue;
    $stack = [$j];
    while ($stack) { $x = array_pop($stack); if (!is_array($x)) continue;
      $t = $x['@type'] ?? ''; if ($t === 'Product' || (is_array($t) && in_array('Product', $t, true))) return $x;
      foreach ($x as $v) if (is_array($v)) $stack[] = $v; }
  }
  return null;
}
function imp_finish(array $r, string $url): array {
  $seen = []; $imgs = [];
  foreach ($r['images'] as $i) { $i = imp_abs((string)$i, $url); $k = preg_replace('/[?#].*$/', '', $i); if ($i && !isset($seen[$k])) { $seen[$k] = 1; $imgs[] = $i; } }
  $r['images'] = array_slice($imgs, 0, 12);
  foreach ($r['variants'] as &$v) { if (!empty($v['img'])) $v['img'] = imp_abs($v['img'], $url); } unset($v);
  if ($r['old'] && $r['old'] <= $r['price']) $r['old'] = 0;
  $r['desc'] = mb_substr($r['desc'], 0, 4000);
  $r['source'] = $url;
  return $r;
}

function imp_product(string $url): array {
  $url = imp_safe_url($url);
  $r = ['name' => '', 'brand' => '', 'type' => '', 'desc' => '', 'price' => 0, 'old' => 0, 'images' => [], 'variants' => [], 'vtype' => '', 'how' => ''];

  // 1) Shopify stores: /products/<handle>.json
  if (preg_match('~^(https?://[^/]+)(/(?:[a-z]{2}(?:-[a-z]{2})?/)?(?:collections/[^/]+/)?products/[^/?#]+)~i', $url, $m)) {
    try {
      $j = json_decode(imp_get($m[1] . $m[2] . '.json'), true);
      if (!empty($j['product']['title'])) { $p = $j['product'];
        $r['name'] = $p['title']; $r['brand'] = $p['vendor'] ?? ''; $r['type'] = $p['product_type'] ?? ''; $r['desc'] = imp_text($p['body_html'] ?? '');
        $byId = []; foreach ($p['images'] ?? [] as $im) { $r['images'][] = $im['src']; $byId[$im['id']] = $im['src']; }
        $opt = strtolower($p['options'][0]['name'] ?? '');
        $r['vtype'] = preg_match('/colou?r|shade|tone/', $opt) ? 'color' : 'size';
        foreach ($p['variants'] ?? [] as $v) {
          $r['variants'][] = ['label' => $v['title'] === 'Default Title' ? '' : $v['title'], 'price' => imp_num($v['price']), 'old' => imp_num($v['compare_at_price'] ?? 0), 'img' => $byId[$v['image_id'] ?? 0] ?? '', 'available' => $v['available'] ?? true];
        }
        if ($r['variants']) { $r['price'] = $r['variants'][0]['price']; $r['old'] = $r['variants'][0]['old']; }
        if (count($r['variants']) === 1 && $r['variants'][0]['label'] === '') $r['variants'] = [];
        return imp_finish($r, $url);
      }
    } catch (Throwable $e) { /* fall back to the page */ }
  }

  $html = imp_get($url);
  // 2) Structured data (WooCommerce, most modern stores)
  $ld = imp_jsonld($html);
  if ($ld) {
    $r['name'] = (string)($ld['name'] ?? '');
    $b = $ld['brand'] ?? ''; $r['brand'] = is_array($b) ? (string)($b['name'] ?? '') : (string)$b;
    $r['desc'] = imp_text((string)($ld['description'] ?? ''));
    foreach ((array)($ld['image'] ?? []) as $im) $r['images'][] = is_array($im) ? ($im['url'] ?? $im['contentUrl'] ?? '') : $im;
    $offers = $ld['offers'] ?? [];
    if (isset($offers['@type']) || isset($offers['price']) || isset($offers['lowPrice'])) $offers = [$offers];
    foreach ($offers as $o) {
      $pr = imp_num($o['price'] ?? $o['lowPrice'] ?? ($o['priceSpecification']['price'] ?? 0));
      if ($pr && !$r['price']) $r['price'] = $pr;
    }
  }
  // 3) WooCommerce variations
  if (preg_match('#data-product_variations="([^"]+)"#', $html, $m)) {
    $vars = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    if (is_array($vars)) foreach ($vars as $v) {
      $label = implode(' / ', array_filter(array_map('strval', (array)($v['attributes'] ?? []))));
      $keys = implode(' ', array_keys((array)($v['attributes'] ?? [])));
      if (!$r['vtype']) $r['vtype'] = preg_match('/colou?r|shade|tone/i', $keys) ? 'color' : 'size';
      $r['variants'][] = ['label' => ucwords(str_replace('-', ' ', $label)), 'price' => imp_num($v['display_price'] ?? 0), 'old' => imp_num($v['display_regular_price'] ?? 0), 'img' => $v['image']['full_src'] ?? ($v['image']['src'] ?? ''), 'available' => !empty($v['is_in_stock'])];
    }
  }
  // 4) Page meta and gallery fallbacks
  if (!$r['name']) $r['name'] = imp_meta($html, 'og:title') ?: (preg_match('#<h1[^>]*>(.*?)</h1>#is', $html, $m) ? imp_text($m[1]) : '');
  if (!$r['desc']) $r['desc'] = imp_text(imp_meta($html, 'og:description') ?: imp_meta($html, 'description'));
  if (!$r['price']) $r['price'] = imp_num(imp_meta($html, 'product:price:amount') ?: imp_meta($html, 'og:price:amount'));
  if (!$r['price'] && preg_match('#class="[^"]*(?:price|amount)[^"]*"[^>]*>\s*(?:<[^>]+>\s*)*(?:৳|Tk\.?|BDT)?\s*([\d,]+(?:\.\d+)?)#iu', $html, $m)) $r['price'] = imp_num($m[1]);
  if (preg_match('#<del[^>]*>.*?([\d,]{2,}(?:\.\d+)?).*?</del>#is', $html, $m)) $r['old'] = imp_num($m[1]);
  if ($og = imp_meta($html, 'og:image')) $r['images'][] = $og;
  if (preg_match_all('#(?:data-large_image|data-zoom-image|data-full-src|data-src|href)=["\']([^"\']+\.(?:jpe?g|png|webp)(?:\?[^"\']*)?)["\']#i', $html, $mm)) {
    foreach ($mm[1] as $u) if (preg_match('#(product|upload|cdn|media|files|images)#i', $u)) $r['images'][] = $u;
  }
  if (!$r['name']) throw new Exception('Could not find a product on that page. Try the link of a single product page.');
  return imp_finish($r, $url);
}

function imp_image(string $url, int $maxMb): string {
  $ct = '';
  $data = imp_get($url, $maxMb * 1024 * 1024, $ct);
  $info = @getimagesizefromstring($data);
  $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? null;
  if (!$ext) throw new Exception('That file is not a picture.');
  // big photos: at most 1600 pixels, as JPG (pictures with a clear background and moving ones stay as they are)
  if (strlen($data) > 300000 && $ext !== 'gif' && $info[0] * $info[1] <= 12000000 && ($im = @imagecreatefromstring($data))) {
    $k = min(1, 1600 / max($info[0], $info[1])); $w = max(1, (int)round($info[0] * $k)); $h = max(1, (int)round($info[1] * $k)); $clear = false;
    if ($ext !== 'jpg') for ($y = 0; $y < $info[1] && !$clear; $y += max(1, intdiv($info[1], 60))) for ($x = 0; $x < $info[0]; $x += max(1, intdiv($info[0], 60))) { $c = imagecolorsforindex($im, imagecolorat($im, $x, $y)); if ($c['alpha'] > 2) { $clear = true; break; } }
    if (!$clear) { $o = imagecreatetruecolor($w, $h); imagecopyresampled($o, $im, 0, 0, 0, 0, $w, $h, $info[0], $info[1]); ob_start(); imagejpeg($o, null, 85); $j = (string)ob_get_clean(); if ($j !== '' && strlen($j) < strlen($data)) { $data = $j; $ext = 'jpg'; } }
  }
  $id = bin2hex(random_bytes(16));
  $dir = __DIR__ . '/uploads';
  if (!is_dir($dir)) mkdir($dir, 0755, true);
  file_put_contents("$dir/$id.$ext", $data);
  return $id;
}

// ---- brand logo from a link (Admin → Catalog → Brands) ----
function imp_key(string $s): string {
  $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
  $s = strtr($s, ['à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','ç'=>'c','è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i','ñ'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u']);
  return (string) preg_replace('/[^a-z0-9]+/', '', $s);
}
/** The picture behind these bytes as a data: address the admin page can draw, or '' when it is not a picture. */
function imp_logo_data(string $data): string {
  $i = @getimagesizefromstring($data);
  $mime = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_GIF => 'image/gif'][$i[2] ?? 0] ?? '';
  if ($mime !== '' && $i[0] * $i[1] > 40000000) return '';
  if ($mime === '' && preg_match('#^\s*(?:<\?xml.*?\?>\s*|<!--.*?-->\s*|<!DOCTYPE[^>]*>\s*)*<svg[\s>]#is', substr($data, 0, 4000))) {
    $mime = 'image/svg+xml';
    if (!preg_match('#<svg[^>]+xmlns=#i', $data)) $data = preg_replace('#<svg#i', '<svg xmlns="http://www.w3.org/2000/svg"', $data, 1);
  }
  return $mime === '' ? '' : "data:$mime;base64," . base64_encode($data);
}
/** Every picture on the page that looks like a logo, best first: [url or inline svg, score, names the brand?] */
function imp_logo_find(string $html, string $base, string $brand): array {
  $k = imp_key($brand); $keys = [$k];
  foreach (preg_split('/[^\p{L}\p{N}]+/u', $brand) ?: [] as $w) if (strlen(imp_key($w)) >= 5) { $keys[] = imp_key($w); break; }   // "Esther Formula" is also "esther"
  $names = function (string $s) use ($keys): bool { $s = imp_key($s); foreach ($keys as $x) if (strlen($x) >= 2 && strpos($s, $x) !== false) return true; return false; };
  $site = $names((string) parse_url($base, PHP_URL_HOST));
  $html = preg_replace(['#<!--.*?-->#s', '#<noscript[^>]*>|</noscript>#i'], '', $html) ?? $html;
  $out = [];
  $add = function (string $u, int $score, bool $named) use (&$out) { if ($u !== '' && (!isset($out[$u]) || $out[$u][1] < $score)) $out[$u] = [$u, $score, $named]; };
  // the website's own statement of its logo
  if (preg_match_all('#<script[^>]+ld\+json[^>]*>(.*?)</script>#is', $html, $mm)) foreach ($mm[1] as $raw) {
    $st = [json_decode(trim($raw), true)];
    while ($st) { $x = array_pop($st); if (!is_array($x)) continue;
      if (!empty($x['logo'])) { $l = $x['logo']; if (is_array($l)) $l = $l['url'] ?? $l['contentUrl'] ?? $l[0] ?? ''; $n = is_string($x['name'] ?? null) && $names($x['name']);
        if (is_string($l) && $l !== '') $add(imp_abs($l, $base), 50 + ($n ? 45 : 0), $site || $n); }
      foreach ($x as $v) if (is_array($v)) $st[] = $v; }
  }
  $body = preg_replace('#<(script|style)\b.*?</\1>#is', '', $html) ?? $html;
  $head = ''; if (preg_match('#<header\b.*?</header>#is', $body, $m)) $head = $m[0];
  $bad = '#visa|master-?card|paypal|amex|bkash|nagad|rocket|payment|facebook|instagram|youtube|tiktok|twitter|whatsapp|cookie|app-?store|google-?play|flag|loader|spinner|placeholder#i';
  if (preg_match_all('#<img\b[^>]*>#i', $body, $mm, PREG_OFFSET_CAPTURE)) foreach ($mm[0] as [$t, $pos]) {
    $u = '';
    foreach (['data-src', 'data-original', 'data-lazy-src', 'src'] as $a) if (preg_match('#\s' . $a . '\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $t, $m)) { $v = $m[2] !== '' ? $m[2] : ($m[3] ?? ''); if ($v !== '' && stripos($v, 'data:') !== 0) { $u = $v; break; } }
    if (preg_match('#\s(?:data-)?srcset\s*=\s*["\']([^"\']+)#i', $t, $m)) { $big = 0; foreach (preg_split('/,\s+/', html_entity_decode($m[1])) as $c) if (preg_match('#^\s*(\S+)\s+([\d.]+)[wx]#', $c, $q) && $q[2] >= $big && ($q[2] < 1600 || !$big)) { $big = $q[2]; $u = $q[1]; } }
    if ($u === '') continue;
    $u = imp_abs($u, $base); $file = rawurldecode(basename((string) parse_url($u, PHP_URL_PATH))) . ' ' . rawurldecode((string) parse_url($u, PHP_URL_QUERY));
    $alt = preg_match('#\salt\s*=\s*("[^"]*"|\'[^\']*\')#i', $t, $m) ? trim($m[1], '"\'') : '';
    $near = strtolower(substr($body, max(0, $pos - 260), min(260, $pos)));
    $isLogo = (bool) preg_match('#logo#i', $t); $nearLogo = (bool) preg_match('#(class|id|aria-label)=["\'][^"\']*logo[^"\']*["\'][^<]*(<[^>]*>\s*){0,3}$#', $near);
    $exact = in_array(imp_key(preg_replace('#\blogo\b#i', '', $alt)), $keys, true); $named = $exact || $names($file) || $names($alt);
    $s = ($isLogo ? 40 : 0) + ($nearLogo ? 25 : 0) + ($exact ? 50 : 0) + ($names($file) ? 20 : 0) + ($head !== '' && strpos($head, $t) !== false ? 12 : 0) - (preg_match($bad, $t) ? 70 : 0) + (preg_match('#\.svg\b#i', $u) ? 4 : 0);
    if (!$isLogo && !$nearLogo && !$exact) continue;                                   // any other picture is most likely a product or a banner
    if (!$isLogo && !$nearLogo && preg_match('#/products?/#i', $near)) continue;
    if ($s > 0) $add($u, $s, $site ? ($isLogo || $nearLogo || $exact) : $named);
  }
  // a logo drawn straight into the page
  if (preg_match_all('#<(?:a|div|span|h1|svg)\b[^>]*logo[^>]*>(?:(?!</?(?:a|div|nav|ul)\b).){0,600}?(<svg\b.*?</svg>)|(<svg\b[^>]*logo[^>]*>.*?</svg>)#is', $body, $mm, PREG_SET_ORDER)) foreach ($mm as $m) {
    $svg = $m[2] ?? ''; if ($svg === '') $svg = $m[1];
    if (strlen($svg) > 200 && strlen($svg) < 300000 && !preg_match('#<use\b#i', $svg) && !preg_match($bad, substr($m[0], 0, 400))) $add($svg, 45 + ($names(substr($m[0], 0, 500)) ? 25 : 0), $site || $names(substr($m[0], 0, 500)));
  }
  if (preg_match_all('#<link\b[^>]*rel=["\'][^"\']*apple-touch-icon[^"\']*["\'][^>]*>#i', $html, $mm)) foreach ($mm[0] as $t) if (preg_match('#href=["\']([^"\']+)#i', $t, $m)) $add(imp_abs($m[1], $base), 8, $site);
  $out = array_values($out);
  usort($out, fn($a, $b) => [$b[2], $b[1]] <=> [$a[2], $a[1]]);
  return $out;
}
/** The brand's logo from a website address, or from a direct picture address. sure = false: the admin must pick. */
function imp_logo(string $url, string $brand): array {
  $url = trim($url); if ($url !== '' && !preg_match('#^[a-z]+://#i', $url)) $url = 'https://' . $url;
  $q = []; parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
  if (preg_match('#(^|\.)google\.[a-z.]+$#i', (string) parse_url($url, PHP_URL_HOST)) && is_string($q['imgurl'] ?? null)) $url = $q['imgurl'];   // copied from Google Images
  $html = imp_get($url, 8000000);
  if (($d = imp_logo_data($html)) !== '') return ['sure' => true, 'pics' => [$d]];
  $pics = []; $sure = false; $tries = 0; $t0 = microtime(true);
  foreach (imp_logo_find($html, $url, $brand) as [$u, $s, $named]) {
    if (count($pics) >= 6 || ++$tries > 9 || microtime(true) - $t0 > 30) break;
    try { $d = imp_logo_data($u[0] === '<' ? $u : imp_get($u, 3000000)); } catch (Throwable $e) { continue; }
    if ($d === '' || in_array($d, $pics, true)) continue;
    if (!$pics) $sure = $named && $s >= 40;
    $pics[] = $d;
  }
  if (!$pics) throw new Exception('No logo found on that page. Open the website, right-click its logo, choose "Copy image address" and paste that here.');
  return ['sure' => $sure, 'pics' => $pics];
}
