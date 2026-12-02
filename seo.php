<?php
// Own Beauty BD — search-engine (SEO) helpers shared by index.php, sitemap.php and robots.php.
// The product address rule here must stay the same as slugMap() in index.html.
if (!defined('OB')) define('OB', 1);
const SEO_SITE = 'https://ownbeauty.com.bd';
const SEO_BASE_CATS = ['Skincare', 'Sunscreen', 'Makeup', 'Hair care', 'Body care', 'Combo'];

$GLOBALS['seo_db'] = false;
if (is_file(__DIR__ . '/config.php')) {
  try { require_once __DIR__ . '/lib.php'; ob_pdo(); $GLOBALS['seo_db'] = true; } catch (Throwable $e) { $GLOBALS['seo_db'] = false; }
}

function seo_slug($s): string {
  $s = (string)$s;
  $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
  return trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}
function seo_cut($x): string {
  $x = trim((string)preg_replace('/\s+/u', ' ', (string)$x));
  if (mb_strlen($x) <= 160) return $x;
  return preg_replace('/\s+\S*$/u', '', mb_substr($x, 0, 157)) . '…';
}
function seo_num($v): string { $n = is_numeric($v) ? 0 + $v : 0; return (string)(floor($n) == $n ? (int)$n : $n); }
function seo_e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** All documents of a collection: id => data (and '_t' = last change in ms). */
function seo_col(string $c): array {
  static $cache = [];
  if (isset($cache[$c])) return $cache[$c];
  $out = [];
  if ($GLOBALS['seo_db']) {
    try {
      $s = ob_pdo()->prepare('SELECT id, data, updated FROM ob_docs WHERE col=?'); $s->execute([$c]);
      foreach ($s as $r) { $d = json_decode($r['data'], true); if (is_array($d)) { $d['_t'] = (int)$r['updated']; $out[(string)$r['id']] = $d; } }
    } catch (Throwable $e) { $out = []; }
  }
  return $cache[$c] = $out;
}
function seo_json_file(string $f): array {
  $j = json_decode((string)@file_get_contents(__DIR__ . '/' . $f), true);
  return is_array($j) ? $j : [];
}
function seo_products(): array {
  static $P = null;
  if ($P !== null) return $P;
  $P = seo_col('products');
  if (!$P) foreach (seo_json_file('products.json') as $p) if (is_array($p) && isset($p['id'])) { $id = (string)$p['id']; unset($p['id']); $P[$id] = $p; }
  return $P;
}
function seo_pics(): array { static $x = null; return $x ?? ($x = seo_json_file('pics.json')); }
function seo_has_pic(string $id, array $p): bool {
  if (!empty($p['img']) && preg_match('#^([A-Za-z0-9_-]+|m:[a-f0-9]{16}|https://[^"<>\s]+)$#', (string)$p['img'])) return true;
  $src = seo_pics()[$id]['src'] ?? '';
  return (bool)preg_match('#^img/[A-Za-z0-9_-]+\.(jpg|png|webp)$#', (string)$src);
}
function seo_visible(): array { $o = []; foreach (seo_products() as $id => $p) if (seo_has_pic((string)$id, $p)) $o[(string)$id] = $p; return $o; }
function seo_img(string $id, array $p): string {
  if (!empty($p['img']) && preg_match('/^m:([a-f0-9]{16})$/', (string)$p['img'], $mm)) return SEO_SITE . '/media/' . $mm[1] . '.webp';
  if (!empty($p['img']) && preg_match('/^[A-Za-z0-9_-]+$/', (string)$p['img'])) return SEO_SITE . '/_blob/' . $p['img'];
  if (!empty($p['img']) && preg_match('#^https://[^"<>\s]+$#', (string)$p['img'])) return (string)$p['img'];
  $src = seo_pics()[$id]['src'] ?? '';
  return preg_match('#^img/[A-Za-z0-9_-]+\.(jpg|png|webp)$#', (string)$src) ? SEO_SITE . '/' . $src : SEO_SITE . '/logo.png';
}
/** [slug => id, id => slug] — same rule as slugMap() in index.html */
function seo_slugmap(): array {
  static $M = null;
  if ($M !== null) return $M;
  $ids = array_map('strval', array_keys(seo_products()));
  usort($ids, 'strcmp');
  $byS = []; $byId = [];
  foreach ($ids as $id) {
    $p = seo_products()[$id];
    $base = (isset($p['slug']) && $p['slug'] !== '') ? $p['slug'] : ($p['n'] ?? '');
    $s = seo_slug($base); if ($s === '') $s = seo_slug($id);
    if (isset($byS[$s])) $s = $s . '-' . seo_slug($id);
    $byS[$s] = $id; $byId[$id] = $s;
  }
  return $M = [$byS, $byId];
}
function seo_purl(string $id): string { $m = seo_slugmap()[1]; return SEO_SITE . '/product/' . ($m[$id] ?? seo_slug($id)); }
function seo_store(): array { $s = seo_col('config')['store'] ?? []; return is_array($s) ? $s : []; }
function seo_cats(): array {
  $h = seo_col('config')['home'] ?? [];
  $out = [];
  foreach ((is_array($h['cats'] ?? null) ? $h['cats'] : []) as $x) if (is_array($x) && is_string($x['id'] ?? null) && trim($x['id']) !== '') $out[] = $x + ['name' => '', 'on' => true];
  if (!$out) foreach (SEO_BASE_CATS as $c) $out[] = ['id' => $c, 'name' => '', 'on' => true];
  return $out;
}
function seo_cat_name(array $c): string { return trim((string)($c['name'] ?? '')) !== '' ? trim($c['name']) : $c['id']; }
function seo_brands(): array { $b = []; foreach (seo_visible() as $p) if (!empty($p['b'])) $b[(string)$p['b']] = 1; $b = array_keys($b); usort($b, 'strcasecmp'); return $b; }
function seo_guides(): array {
  $h = (string)@file_get_contents(__DIR__ . '/index.html');
  preg_match_all('/\{id:"([a-z0-9-]+)",tag:"[^"]*",title:"([^"]+)"/', $h, $m, PREG_SET_ORDER);
  $o = []; foreach ($m as $g) $o[$g[1]] = $g[2]; return $o;
}
/** Real customer reviews of one product: [count, average] */
function seo_rating(string $id): array {
  $n = 0; $sum = 0;
  foreach (seo_col('reviews') as $d) { $r = $d['items'][$id]['r'] ?? null; if (is_numeric($r) && $r >= 1 && $r <= 5) { $n++; $sum += $r; } }
  return [$n, $n ? round($sum / $n, 1) : 0];
}
