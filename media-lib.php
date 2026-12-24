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
/** [picture id => [where it is used, ...]] for the given pictures. Looks through everything the shop has saved. */
function ob_media_usage(array $files): array {
  $use = [];
  $scan = function (string $text, string $label) use (&$use, $files) {
    if (preg_match_all('/(?<![a-f0-9])[a-f0-9]{32}(?![a-f0-9])/', $text, $m))
      foreach (array_unique($m[0]) as $id) if (isset($files[$id])) $use[$id][$label] = 1;
  };
  $home = ['slides' => 'Hero slider', 'promo' => 'Sale banner', 'cats' => 'Categories'];
  foreach (ob_pdo()->query("SELECT col, id, data FROM ob_docs WHERE col<>'media'") as $r) {
    if (!preg_match('/[a-f0-9]{32}/', $r['data'])) continue;
    $d = json_decode($r['data'], true) ?: [];
    if ($r['col'] === 'config' && $r['id'] === 'home') {
      foreach ($d as $k => $v) $scan((string)json_encode($v), $home[$k] ?? 'Home page');
      continue;
    }
    $scan($r['data'], ['products' => 'Product: ' . ($d['n'] ?? $r['id']), 'pdesc' => 'Product details', 'pages' => 'Page: ' . ($d['title'] ?? $r['id']),
      'orders' => 'Orders', 'reviews' => 'Reviews', 'config' => 'Store settings'][$r['col']] ?? 'Shop data');
  }
  foreach (ob_pdo()->query("SELECT v FROM ob_meta WHERE v LIKE '%_blob%'") as $r) $scan($r['v'], 'Store settings');
  return array_map('array_keys', $use);
}
function ob_media_list(): array {
  $files = ob_media_files(); $use = ob_media_usage($files); $names = [];
  foreach (ob_pdo()->query("SELECT id, data FROM ob_docs WHERE col='media'") as $r) $names[$r['id']] = (string)(json_decode($r['data'], true)['name'] ?? '');
  $out = [];
  foreach ($files as $id => $f) $out[] = ['id' => (string)$id, 'name' => $names[$id] ?? '', 'ext' => pathinfo($f, PATHINFO_EXTENSION), 'size' => (int)@filesize($f), 't' => (int)@filemtime($f), 'use' => $use[$id] ?? []];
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
