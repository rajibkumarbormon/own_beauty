<?php
// Own Beauty BD — the media library (Admin → Media): lists the pictures in uploads/, finds where each one is
// used, and deletes pictures nothing uses. Used by api.php. Do not open this file in the browser.
if (!defined('OB')) { http_response_code(404); exit; }

/** [picture id => file path] for every uploaded picture. */
function ob_media_files(): array {
  $out = [];
  foreach (@scandir(__DIR__ . '/uploads') ?: [] as $f)
    if (preg_match('/^([a-f0-9]{32})\.(jpg|png|webp|gif)$/', $f, $m)) $out[$m[1]] = __DIR__ . "/uploads/$f";
  return $out;
}
/** [picture id => [where it is used, ...]] for the given pictures. Looks through everything the shop has saved.
 *  $prods is filled with [picture id => [product id => product name]]. */
function ob_media_usage(array $files, array &$prods = []): array {
  $use = []; $prods = [];
  $scan = function (string $text, string $label) use (&$use, $files) {
    if (preg_match_all('/(?<![a-f0-9])[a-f0-9]{32}(?![a-f0-9])/', $text, $m))
      foreach (array_unique($m[0]) as $id) if (isset($files[$id])) $use[$id][$label] = 1;
  };
  $home = ['slides' => 'Hero slider', 'promo' => 'Sale banner', 'cats' => 'Categories', 'brandLogos' => 'Brand logos'];
  foreach (ob_pdo()->query("SELECT col, id, data FROM ob_docs WHERE col<>'media'") as $r) {
    if (!preg_match('/[a-f0-9]{32}/', $r['data'])) continue;
    $d = json_decode($r['data'], true) ?: [];
    if ($r['col'] === 'config' && $r['id'] === 'home') {
      foreach ($d as $k => $v) $scan((string)json_encode($v), $home[$k] ?? 'Home page');
      continue;
    }
    if ($r['col'] === 'products' && preg_match_all('/(?<![a-f0-9])[a-f0-9]{32}(?![a-f0-9])/', $r['data'], $m))
      foreach ($m[0] as $pic) if (isset($files[$pic])) $prods[$pic][$r['id']] = (string)($d['n'] ?? $r['id']);
    $scan($r['data'], ['products' => 'Product: ' . ($d['n'] ?? $r['id']), 'pdesc' => 'Product details', 'pages' => 'Page: ' . ($d['title'] ?? $r['id']),
      'orders' => 'Orders', 'reviews' => 'Reviews', 'config' => 'Store settings'][$r['col']] ?? 'Shop data');
  }
  foreach (ob_pdo()->query("SELECT v FROM ob_meta WHERE v LIKE '%_blob%'") as $r) $scan($r['v'], 'Store settings');
  return array_map('array_keys', $use);
}
function ob_media_list(): array {
  $files = ob_media_files(); $prods = []; $use = ob_media_usage($files, $prods); $names = [];
  foreach (ob_pdo()->query("SELECT id, data FROM ob_docs WHERE col='media'") as $r) $names[$r['id']] = (string)(json_decode($r['data'], true)['name'] ?? '');
  $out = [];
  foreach ($files as $id => $f) $out[] = ['id' => (string)$id, 'name' => $names[$id] ?? '', 'ext' => pathinfo($f, PATHINFO_EXTENSION), 'size' => (int)@filesize($f), 't' => (int)@filemtime($f), 'use' => $use[$id] ?? [],
    'prods' => array_map(fn($k, $n) => ['id' => (string)$k, 'n' => $n], array_keys($prods[$id] ?? []), $prods[$id] ?? [])];
  usort($out, fn($x, $y) => [$y['t'], $y['id']] <=> [$x['t'], $x['id']]);
  return $out;
}
/** Deletes only pictures that nothing uses (checked again here, right before deleting). */
function ob_media_delete(array $ids): array {
  $files = ob_media_files(); $use = ob_media_usage($files); $done = []; $used = 0; $failed = 0;
  foreach (array_unique(array_filter($ids, 'is_string')) as $id) {
    if (!isset($files[$id])) continue;
    if (!empty($use[$id])) { $used++; continue; }
    if (!@unlink($files[$id])) { $failed++; continue; }
    ob_del('media', $id); $done[] = $id;
  }
  return ['deleted' => $done, 'used' => $used, 'failed' => $failed];
}
/** $v with picture $from changed to $to everywhere inside it. $to = '' takes the picture out (out of lists too). */
function ob_media_walk($v, string $from, string $to) {
  if (is_string($v)) return $v === $from ? $to : ($to !== '' ? str_replace("/_blob/$from", "/_blob/$to", $v) : $v);
  if (!is_array($v)) return $v;
  $list = $v !== [] && array_keys($v) === range(0, count($v) - 1); $out = []; $hit = false;
  foreach ($v as $k => $x) {
    if ($x === $from) { $hit = true; if ($list && ($to === '' || in_array($to, $v, true))) continue; }   // no gaps and no doubles in a photo list
    $out[$k] = ob_media_walk($x, $from, $to);
  }
  return $list && $hit ? array_values($out) : $out;
}
/** Changes picture $from to $to in products, pages and settings, all or nothing; $del also deletes the $from file.
 *  $may(collection, id) says whether this staff member may change that place. */
function ob_media_replace(string $from, string $to, callable $may, bool $del): array {
  $files = ob_media_files();
  if (!isset($files[$from])) return ['error' => 'This picture is not in Media any more. Reload the page.'];
  if ($to === $from || ($to === '' ? !$del : !isset($files[$to]))) return ['error' => 'Choose another picture from Media.'];
  $pdo = ob_pdo(); $n = 0; $pdo->beginTransaction();
  try {
    $s = $pdo->prepare("SELECT col, id, data FROM ob_docs WHERE col IN ('products','pdesc','pages','config') AND data LIKE ?" . (ob_driver() === 'mysql' ? ' FOR UPDATE' : '')); $s->execute(["%$from%"]);
    foreach ($s->fetchAll() as $r) {
      $old = json_decode($r['data'], true); if (!is_array($old)) continue;
      $new = ob_media_walk($old, $from, $to);
      if ($r['col'] === 'products' && ($new['img'] ?? '') === '' && !empty($new['imgs'][0])) $new['img'] = $new['imgs'][0];   // the next photo becomes the main one
      if ($new === $old) continue;
      if (!$may($r['col'], $r['id'])) { $pdo->rollBack(); return ['error' => 'This picture is used in a part of the admin you cannot open. Ask the shop owner.']; }
      ob_put($r['col'], $r['id'], $new); $n++;
      if ($r['col'] === 'products' && strlen($r['id']) <= 61) {   // "Update website" must not put the old photo back (data-import.php)
        $ed = json_decode((string)(ob_meta_get('pe_' . $r['id']) ?? ''), true) ?: [];
        foreach (['img', 'imgs'] as $k) if (($old[$k] ?? null) !== ($new[$k] ?? null)) $ed[$k] = 1;
        ob_meta_set('pe_' . $r['id'], json_encode($ed));
      }
    }
    if ($del) ob_del('media', $from);
    $pdo->commit();
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
  return ['changed' => $n, 'deleted' => $del && @unlink($files[$from])];
}
