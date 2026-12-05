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
/** Photo address with the product name in it, e.g. /media/cosrx-snail-essence-100ml-<id>.webp (same rule as mediaName() in index.html) */
function seo_media(string $id, string $hex): string {
  $s = (string)(seo_slugmap()[1][$id] ?? '');
  $s = rtrim(substr(trim((string)preg_replace('/[^a-z0-9-]+/', '-', strtolower($s)), '-'), 0, 80), '-');
  return '/media/' . ($s !== '' ? $s . '-' : '') . $hex . '.webp';
}
/** All photos of a product (main first, at most 6), as full addresses */
function seo_imgs(string $id, array $p): array {
  $L = []; foreach (array_merge([(string)($p['img'] ?? '')], array_map('strval', (array)($p['imgs'] ?? []))) as $v)
    if (preg_match('/^m:([a-f0-9]{16})$/', $v, $mm)) $L[$mm[1]] = SEO_SITE . seo_media($id, $mm[1]);
  $L = array_values($L);
  return $L ? array_slice($L, 0, 6) : [seo_img($id, $p)];
}
function seo_img(string $id, array $p): string {
  if (!empty($p['img']) && preg_match('/^m:([a-f0-9]{16})$/', (string)$p['img'], $mm)) return SEO_SITE . seo_media($id, $mm[1]);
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
  // old product links (before a slug was cleaned up) still open the product, then 301 to the new link
  foreach ($ids as $id) foreach ((array)(seo_products()[$id]['oldSlugs'] ?? []) as $o) { $o = seo_slug((string)$o); if ($o !== '' && !isset($byS[$o])) $byS[$o] = $id; }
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
/** Brands with fewer products than this get noindex and stay out of the sitemap (a page with 1-2 products is thin content) */
const SEO_MIN_BRAND = 3;
/** [brand => number of visible products] */
function seo_brand_counts(): array { $c = []; foreach (seo_visible() as $p) if (!empty($p['b'])) $c[(string)$p['b']] = ($c[(string)$p['b']] ?? 0) + 1; return $c; }
function seo_guides(): array { $o = []; foreach (seo_guide_list() as $id => $g) $o[$id] = $g['title']; return $o; }
/** Blog posts written in index.html (GUIDES): id => [title, tag, body paragraphs] */
function seo_guide_list(): array {
  static $L = null; if ($L !== null) return $L;
  $h = (string)@file_get_contents(__DIR__ . '/index.html'); $L = [];
  preg_match_all('/\{id:"([a-z0-9-]+)",tag:"([^"]*)",title:"([^"]+)",type:"[^"]*",body:(\[.*?\])\}/s', $h, $m, PREG_SET_ORDER);
  foreach ($m as $g) { $b = json_decode($g[4], true); $L[$g[1]] = ['title' => $g[3], 'tag' => $g[2], 'body' => is_array($b) ? $b : []]; }
  return $L;
}
/** Ready-made intro text of each category (CAT_INTRO in index.html) */
function seo_cat_intro(): array {
  static $I = null; if ($I !== null) return $I;
  $h = (string)@file_get_contents(__DIR__ . '/index.html');
  return $I = preg_match('/const CAT_INTRO=(\{.*?\});\n/s', $h, $m) ? (json_decode($m[1], true) ?: []) : [];
}
/** Real customer reviews of one product: [count, average] */
function seo_rating(string $id): array {
  $n = 0; $sum = 0;
  foreach (seo_col('reviews') as $d) { $r = $d['items'][$id]['r'] ?? null; if (is_numeric($r) && $r >= 1 && $r <= 5) { $n++; $sum += $r; } }
  return [$n, $n ? round($sum / $n, 1) : 0];
}

/** Sub-categories from subcats.json: [category id => [[slug, name, regex], …]] */
function seo_subs(): array {
  static $S = null; if ($S !== null) return $S;
  $S = []; $j = json_decode((string)@file_get_contents(__DIR__ . '/subcats.json'), true);
  if (is_array($j)) foreach ($j as $c => $L) if ($c[0] !== '_' && is_array($L)) foreach ($L as $x)
    if (is_array($x) && !empty($x['s']) && !empty($x['n']) && isset($x['re']) && @preg_match('/' . str_replace('/', '\\/', $x['re']) . '/i', '') !== false)
      $S[$c][] = [(string)$x['s'], (string)$x['n'], '/' . str_replace('/', '\\/', $x['re']) . '/i'];
  return $S;
}
/** The sub-category slug of a product (same rule as subOf() in index.html), or '' */
function seo_sub_of(array $p): string {
  if (!empty($p['sub'])) return (string)$p['sub'];
  $L = seo_subs()[$p['c'] ?? ''] ?? []; if (!$L) return '';
  $n = mb_strtolower((string)($p['n'] ?? '')); $b = mb_strtolower((string)($p['b'] ?? ''));
  if ($b !== '' && strpos($n, $b) === 0) $n = substr($n, strlen($b));
  foreach ($L as [$s, , $re]) if (preg_match($re, $n)) return $s;
  return '';
}
/** Sub-categories that have at least one product with a photo: [[category, slug, name, count], …] */
function seo_sub_pages(): array {
  static $R = null; if ($R !== null) return $R;
  $cnt = []; foreach (seo_visible() as $p) { $s = seo_sub_of($p); if ($s !== '') $cnt[($p['c'] ?? '') . '|' . $s] = ($cnt[($p['c'] ?? '') . '|' . $s] ?? 0) + 1; }
  $pos = []; $j = json_decode((string)@file_get_contents(__DIR__ . '/subcats.json'), true) ?: [];
  foreach ($j as $c => $L) if (is_array($L)) foreach ($L as $i => $x) if (is_array($x) && isset($x['s'])) $pos["$c|{$x['s']}"] = (int)($x['pos'] ?? 100 + $i);
  $R = []; foreach (seo_subs() as $c => $L) foreach ($L as [$s, $n]) if (!empty($cnt["$c|$s"])) $R[] = [$c, $s, $n, $cnt["$c|$s"], $pos["$c|$s"] ?? 100];
  usort($R, fn($a, $b) => [$a[0], $a[4]] <=> [$b[0], $b[4]]);
  return $R;
}

/** Collections by origin from subcats.json (_collections): K-Beauty, Japanese … */
function seo_colls(): array { static $C = null; if ($C !== null) return $C; $j = json_decode((string)@file_get_contents(__DIR__ . '/subcats.json'), true); $C = [];
  foreach ((array)($j['_collections'] ?? []) as $x) if (is_array($x) && !empty($x['s']) && !empty($x['n']) && (!empty($x['origin']) || !empty($x['match']))) $C[(string)$x['s']] = $x; return $C; }
/** Where a product is made: its own "Made in …", else what most of its brand's products say (same rule as originOf() in index.html) */
function seo_origin(array $p): string {
  static $B = null;
  $o = trim((string)($p['mk'] ?? '')) ?: (preg_match('/Made in ([A-Z][A-Za-z ]+?)\./', (string)($p['d'] ?? ''), $m) ? trim($m[1]) : '');
  if ($o !== '') return $o;
  if ($B === null) { $c = []; foreach (seo_products() as $q) { $b = mb_strtolower((string)($q['b'] ?? '')); if ($b !== '' && (($k = trim((string)($q['mk'] ?? ''))) !== '' || preg_match('/Made in ([A-Z][A-Za-z ]+?)\./', (string)($q['d'] ?? ''), $mm))) { if ($k === '') $k = trim($mm[1]); $c[$b][$k] = ($c[$b][$k] ?? 0) + 1; } }
    $B = []; foreach ($c as $b => $L) { arsort($L); $B[$b] = (string)array_key_first($L); } }
  return $B[mb_strtolower((string)($p['b'] ?? ''))] ?? '';
}
/** Collection pages with products: [[collection slug, type slug or '', name, count], …] */
function seo_coll_pages(): array {
  static $R = null; if ($R !== null) return $R; $R = [];
  $names = []; foreach (seo_subs() as $c => $L) foreach ($L as [$s, $n]) $names[$s] = $names[$s] ?? $n;
  foreach (seo_colls() as $cs => $col) { $t = []; $all = 0;
    foreach (seo_visible() as $p) if (seo_in_coll($p, $col)) { $all++; $s = seo_sub_of($p); if ($s !== '') $t[$s] = ($t[$s] ?? 0) + 1; }
    if (!$all) continue; $R[] = [$cs, '', $col['n'], $all];
    foreach ($t as $s => $k) $R[] = [$cs, $s, $names[$s] ?? $s, $k]; }
  return $R;
}

/** Is a product in a collection: by origin, or by the collection's rule on category, name and size (same as inColl() in index.html) */
function seo_in_coll(array $p, array $col): bool {
  if (!empty($col['origin'])) return seo_origin($p) === $col['origin'];
  $m = (array)($col['match'] ?? []);
  if (!empty($m['cats']) && !in_array((string)($p['c'] ?? ''), (array)$m['cats'], true)) return false;
  $n = mb_strtolower((string)($p['n'] ?? ''));
  if (!empty($m['re']) && @preg_match('/' . str_replace('/', '\\/', (string)$m['re']) . '/u', $n)) return true;
  if (!empty($m['notSubs']) && in_array(seo_sub_of($p), (array)$m['notSubs'], true)) return false;
  return !empty($m['maxSize']) && preg_match('/(\d+(?:\.\d+)?)\s*(ml|g)\b/', $n, $z) && (float)$z[1] > 0 && (float)$z[1] <= (float)$m['maxSize'];
}
