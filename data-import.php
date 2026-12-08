<?php
// Own Beauty BD — loads the product data files from the GitHub zip into the shop database. Used by update.php.
if (!defined('OB')) { http_response_code(404); exit; }
// ---- product data prepared in GitHub ----
//   data/products/<id>.json   one product (new id = new product, existing id = updated)
//   data/pdesc/<key>.json     long product description, shown on the product page
//   data/categories.json      categories that must exist in the menu
//   data/catalog.json         {"replace":true,"ids":[...]} removes every product that is not listed
//   data/delete-products.json ids to remove
//   data/store-settings.json  store settings merged in once
//   data/track-settings.json  tracking IDs (ga4, pixel, clarity …) set once; other tracking settings are kept
//   data/home-seo.json        home page Google title and description (seoTitle, seoDesc)
// Each file is applied once; it is applied again only if the file changes in GitHub.
// Stock and "sold" of a product that already exists in the shop are kept, unless the file says "forceStock": true.
function ob_import_data(ZipArchive $z): array {
$added = 0; $changed = 0; $removed = 0; $descs = 0; $catalog = null; $pdo = ob_pdo(); $pdo->beginTransaction();
try {
for ($i = 0; $i < $z->numFiles; $i++) {
  $rel = preg_replace('#^[^/]+/#', '', $z->getNameIndex($i));
  if (strncmp($rel, 'data/', 5) !== 0) continue;
  if (preg_match('#^data/products/([A-Za-z0-9_-]{1,60})\.json$#', $rel, $m)) {
    $raw = $z->getFromIndex($i); $sig = md5($raw);
    if (ob_meta_get('imp_p_' . $m[1]) === $sig) continue;
    $doc = json_decode($raw, true);
    if (!is_array($doc) || empty($doc['n'])) continue;
    $force = !empty($doc['forceStock']); unset($doc['forceStock'], $doc['id']);
    $cur = ob_get('products', $m[1]);
    if ($cur === null && ob_meta_get('gp_' . $m[1]) !== null) { ob_meta_set('imp_p_' . $m[1], $sig); continue; }   // the shop owner deleted it: keep it deleted
    if ($cur !== null) {
      if (!$force && array_key_exists('stock', $cur)) $doc['stock'] = $cur['stock'];
      if (array_key_exists('sold', $cur)) $doc['sold'] = $cur['sold'];
      // fields the shop changed in the admin (prices, name, category …) keep the shop's value
      foreach (json_decode((string)(ob_meta_get('pe_' . $m[1]) ?? ''), true) ?: [] as $k => $_) { if (array_key_exists($k, $cur)) $doc[$k] = $cur[$k]; else unset($doc[$k]); }
      if (!empty($cur['wsOut'])) $doc['wsOut'] = $cur['wsOut'];
      // photos already copied to this server stay copied
      foreach (['img', 'imgs'] as $k) if (isset($cur[$k . '_src'], $doc[$k]) && $cur[$k . '_src'] == $doc[$k]) { $doc[$k] = $cur[$k]; $doc[$k . '_src'] = $cur[$k . '_src']; }
      $changed++;
    } else { $doc += ['stock' => 0, 'sold' => 0]; $added++; }
    ob_put('products', $m[1], $doc);
    ob_meta_set('imp_p_' . $m[1], $sig);
  } elseif (preg_match('#^data/pdesc/([A-Za-z0-9_-]{1,60})\.json$#', $rel, $m)) {
    $raw = $z->getFromIndex($i); $sig = md5($raw);
    if (ob_meta_get('imp_d_' . $m[1]) === $sig) continue;
    $doc = json_decode($raw, true);
    if (!is_array($doc)) continue;
    ob_put('pdesc', $m[1], $doc); ob_meta_set('imp_d_' . $m[1], $sig); $descs++;
  } elseif ($rel === 'data/catalog.json') {
    $raw = $z->getFromIndex($i);
    if (ob_meta_get('imp_catalog') !== md5($raw)) $catalog = [$raw, json_decode($raw, true)];
  } elseif ($rel === 'data/categories.json') {
    $raw = $z->getFromIndex($i); $sig = md5($raw);
    if (ob_meta_get('imp_cats') !== $sig && is_array($want = json_decode($raw, true))) {
      $home = ob_get('config', 'home') ?: [];
      $cats = is_array($home['cats'] ?? null) && $home['cats'] ? $home['cats'] : array_map(fn($c) => ['id' => $c, 'name' => '', 'on' => true], ['Skincare', 'Sunscreen', 'Makeup', 'Hair care', 'Body care', 'Combo']);
      $have = array_map(fn($c) => strtolower((string) ($c['id'] ?? '')), $cats);
      foreach ($want as $c) if (is_array($c) && is_string($c['id'] ?? null) && !in_array(strtolower($c['id']), $have, true)) { $cats[] = ['id' => $c['id'], 'name' => '', 'on' => false]; $have[] = strtolower($c['id']); }
      $home['cats'] = $cats; ob_put('config', 'home', $home); ob_meta_set('imp_cats', $sig); $changed++;
    }
  } elseif ($rel === 'data/track-settings.json') {
    // tracking IDs (GA4, Pixel …): only the keys in the file are set, every other tracking setting stays as it is
    $raw = $z->getFromIndex($i); $sig = md5($raw);
    if (ob_meta_get('imp_track') !== $sig && is_array($new = json_decode($raw, true))) {
      $st = ob_get('config', 'store') ?: []; $tr = is_array($st['track'] ?? null) ? $st['track'] : [];
      foreach ($new as $k => $val) if (in_array($k, ['gtm', 'ga4', 'gsc', 'pixel', 'fbverify', 'clarity', 'bing', 'tiktok'], true) && is_string($val)) $tr[$k] = trim($val);
      $st['track'] = $tr; ob_put('config', 'store', $st); ob_meta_set('imp_track', $sig); $changed++;
    }
  } elseif ($rel === 'data/home-seo.json') {
    // home page Google title and description: only these two settings are set
    $raw = $z->getFromIndex($i); $sig = md5($raw);
    if (ob_meta_get('imp_hseo') !== $sig && is_array($new = json_decode($raw, true))) {
      $st = ob_get('config', 'store') ?: [];
      foreach (['seoTitle', 'seoDesc'] as $k) if (is_string($new[$k] ?? null) && trim($new[$k]) !== '') $st[$k] = trim($new[$k]);
      ob_put('config', 'store', $st); ob_meta_set('imp_hseo', $sig); $changed++;
    }
  } elseif ($rel === 'data/store-settings.json') {
    $raw = $z->getFromIndex($i); $sig = md5($raw);
    if (ob_meta_get('imp_store') !== $sig && is_array($new = json_decode($raw, true))) { ob_put('config', 'store', array_merge(ob_get('config', 'store') ?: [], $new)); ob_meta_set('imp_store', $sig); $changed++; }
  } elseif ($rel === 'data/delete-products.json') {
    $raw = $z->getFromIndex($i); $sig = md5($raw);
    if (ob_meta_get('imp_del') === $sig) continue;
    foreach ((array) json_decode($raw, true) as $id) if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,60}$/', $id) && ob_get('products', $id) !== null) { ob_del('products', $id); $removed++; }
    ob_meta_set('imp_del', $sig);
  }
}
// replace the whole catalogue: remove every product that is not in the list
if ($catalog && !empty($catalog[1]['replace']) && is_array($catalog[1]['ids'] ?? null) && count($catalog[1]['ids']) > 0) {
  $keep = array_flip(array_map('strval', $catalog[1]['ids']));
  $q = $pdo->prepare('SELECT id FROM ob_docs WHERE col=?'); $q->execute(['products']);
  foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) if (!isset($keep[(string) $id])) { ob_del('products', (string) $id); $removed++; }
  ob_meta_set('imp_catalog', md5($catalog[0]));
}
$pdo->commit();
} catch (Throwable $e) { $pdo->rollBack(); fail('Could not load the product data: ' . $e->getMessage()); }
// product photos: install the packs from this shop's GitHub repository (also when an older update.php is running)
if (is_file(__DIR__ . '/photopack.php')) { require_once __DIR__ . '/photopack.php'; ob_photopack(PHP_SAPI === 'cli' ? 600 : 45); }
return [$added, $changed, $removed, $descs];
}
