<?php
// Own Beauty BD — IndexNow: tells Bing (and Yandex, Seznam, Naver …) right away when shop pages are added, changed or removed,
// so they show up in search sooner. Opened as https://ownbeauty.com.bd/<key>.txt it shows the key, which proves the site is ours.
if (!defined('OB')) { define('OB', 1); $obServeKey = true; }
require_once __DIR__ . '/lib.php';

/** The shop's IndexNow key (made once, kept in the database). It is public by design. */
function ob_indexnow_key(): string {
  $k = (string)(ob_meta_get('indexnow_key') ?? '');
  if (!preg_match('/^[a-f0-9]{32}$/', $k)) { $k = bin2hex(random_bytes(16)); ob_meta_set('indexnow_key', $k); }
  return $k;
}

/** Send page addresses to IndexNow. The same address is not sent again within an hour. */
function ob_indexnow(array $urls): array {
  $site = rtrim(SITE_URL, '/');
  $recent = json_decode((string)(ob_meta_get('indexnow_recent') ?? ''), true) ?: [];
  $now = time(); foreach ($recent as $u => $t) if ($now - $t > 3600) unset($recent[$u]);
  $list = [];
  foreach ($urls as $u) { $u = (string)$u; if (strpos($u, $site . '/') === 0 && !isset($recent[$u])) $list[$u] = 1; }
  $list = array_keys($list);
  if (!$list) return ['ok' => true, 'sent' => 0];
  $key = ob_indexnow_key(); $ok = true; $code = 0;
  foreach (array_chunk($list, 10000) as $part) {
    $body = json_encode(['host' => parse_url($site, PHP_URL_HOST), 'key' => $key, 'keyLocation' => "$site/$key.txt", 'urlList' => $part], JSON_UNESCAPED_SLASHES);
    $ch = curl_init('https://api.indexnow.org/indexnow');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'], CURLOPT_USERAGENT => 'own-beauty-indexnow']);
    curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 200 && $code !== 202) $ok = false; else foreach ($part as $u) $recent[$u] = $now;
  }
  ob_meta_set('indexnow_recent', json_encode(array_slice($recent, -3000, null, true)));
  ob_meta_set('indexnow_last', json_encode(['t' => $now, 'sent' => count($list), 'code' => $code, 'ok' => $ok]));
  return ['ok' => $ok, 'sent' => count($list), 'code' => $code];
}

/** Every page in the sitemap: sent once after the first update, so search engines learn the whole shop. */
function ob_indexnow_all(): array {
  require_once __DIR__ . '/seo.php';
  $u = [SEO_SITE . '/'];
  foreach (['shop', 'offers', 'bestsellers', 'new-arrivals', 'brands', 'blog'] as $p) $u[] = SEO_SITE . "/$p";
  foreach (seo_cats() as $c) $u[] = SEO_SITE . '/category/' . seo_slug($c['id']);
  foreach (seo_sub_pages() as [$c, $s]) $u[] = SEO_SITE . '/category/' . seo_slug($c) . '/' . $s;
  foreach (seo_coll_pages() as [$cs, $ts]) $u[] = SEO_SITE . '/collection/' . $cs . ($ts !== '' ? '/' . $ts : '');
  foreach (seo_brands() as $b) $u[] = SEO_SITE . '/brand/' . seo_slug($b);
  foreach (seo_visible() as $id => $p) $u[] = seo_purl((string)$id);
  foreach (seo_guides() as $id => $t) $u[] = SEO_SITE . '/blog/' . $id;
  return ob_indexnow($u);
}

if (!empty($obServeKey)) {
  $key = (string)(ob_meta_get('indexnow_key') ?? '');
  if ($key !== '' && hash_equals($key, (string)($_GET['k'] ?? ''))) { header('Content-Type: text/plain; charset=utf-8'); echo $key; exit; }
  http_response_code(404); exit;
}
