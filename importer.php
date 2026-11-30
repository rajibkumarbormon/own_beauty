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
  $id = bin2hex(random_bytes(16));
  $dir = __DIR__ . '/uploads';
  if (!is_dir($dir)) mkdir($dir, 0755, true);
  file_put_contents("$dir/$id.$ext", $data);
  return $id;
}
