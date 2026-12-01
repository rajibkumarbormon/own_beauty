<?php
// Own Beauty — copies product photos that still load from another website onto this server.
// Used by Admin → Import → "Copy photos to this server" (api.php?a=imgsync), a batch per call.
if (!defined('OB')) { http_response_code(404); exit; }

const SYNC_MAX_PX = 1000;      // longest side of a stored photo
const SYNC_SECONDS = 18;       // download time per call, so shared hosting never times out
const SYNC_PARALLEL = 12;      // photos downloaded at the same time

function sync_is_remote($v): bool { return is_string($v) && strncmp($v, 'https://', 8) === 0; }
function sync_fails(string $u): int { return (int) (ob_meta_get('imf_' . md5($u)) ?? 0); }

/** Save picture bytes in uploads/, made smaller if very large. Returns the blob id. */
function sync_store(string $data): string {
  $info = @getimagesizefromstring($data);
  $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? null;
  if (!$ext) throw new Exception('not a picture');
  $id = bin2hex(random_bytes(16));
  $dir = __DIR__ . '/uploads';
  if (!is_dir($dir)) mkdir($dir, 0755, true);
  [$w, $h] = $info;
  if (function_exists('imagecreatefromstring') && max($w, $h) > SYNC_MAX_PX && $ext !== 'gif' && ($src = @imagecreatefromstring($data))) {
    $k = SYNC_MAX_PX / max($w, $h); $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    if (function_exists('imagewebp') && imagewebp($dst, "$dir/$id.webp", 84)) return $id;
    if ($ext === 'png') { imagepng($dst, "$dir/$id.png", 7); return $id; }
    imagejpeg($dst, "$dir/$id.jpg", 85); return $id;
  }
  file_put_contents("$dir/$id.$ext", $data);
  return $id;
}

/** Download several pictures at once. Returns [url => bytes] for the ones that worked. */
function sync_download_many(array $urls): array {
  $out = [];
  if (defined('OB_SYNC_TEST_DIR')) { // local tests: read pictures from a folder instead of the internet
    foreach ($urls as $u) { $d = (string) @file_get_contents(OB_SYNC_TEST_DIR . '/' . basename((string) parse_url($u, PHP_URL_PATH))); if ($d !== '') $out[$u] = $d; }
    return $out;
  }
  $mh = curl_multi_init(); $hs = [];
  foreach ($urls as $u) {
    $p = parse_url($u); $host = $p['host'] ?? '';
    if (($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['port']) || isset($p['user'])) continue;
    $ips = @gethostbynamel($host) ?: []; $ip = $ips[0] ?? '';
    if (!$ip) continue;
    foreach ($ips as $x) if (!filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) continue 2; // never reach private addresses
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_RESOLVE => ["$host:443:$ip"], CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
      CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_RETURNTRANSFER => true, CURLOPT_ENCODING => '',
      CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
      CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/*;q=0.9,*/*;q=0.5'], CURLOPT_MAXFILESIZE => 15 * 1024 * 1024]);
    curl_multi_add_handle($mh, $ch); $hs[$u] = $ch;
  }
  do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1.0); } while ($running && $st === CURLM_OK);
  foreach ($hs as $u => $ch) {
    $body = curl_multi_getcontent($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($code === 200 && is_string($body) && $body !== '' && strlen($body) <= 15 * 1024 * 1024) $out[$u] = $body;
    curl_multi_remove_handle($mh, $ch); curl_close($ch);
  }
  curl_multi_close($mh);
  return $out;
}

/** Download a batch of pictures and remember their blob ids (or one more failure). */
function sync_prefetch(array $urls): void {
  $got = sync_download_many($urls);
  foreach ($urls as $u) {
    $k = md5($u);
    try { if (!isset($got[$u])) throw new Exception('download failed'); ob_meta_set('im_' . $k, sync_store($got[$u])); }
    catch (Throwable $e) { ob_meta_set('imf_' . $k, (string) (sync_fails($u) + 1)); }
  }
}

function sync_urls(array $d): array { return array_values(array_filter(array_merge([$d['img'] ?? ''], (array) ($d['imgs'] ?? [])), 'sync_is_remote')); }
function sync_pending(array $d): bool { foreach (sync_urls($d) as $u) if (sync_fails($u) < 2) return true; return false; }

function ob_imgsync(): array {
  $t0 = microtime(true); $done = 0; $photos = 0; $failed = 0;
  $rows = ob_pdo()->query("SELECT id, data FROM ob_docs WHERE col='products' AND data LIKE '%\"https:%'")->fetchAll();
  // 1. download the next pictures in parallel batches
  $want = [];
  foreach ($rows as $r) {
    $d = json_decode($r['data'], true); if (!is_array($d)) continue;
    foreach (sync_urls($d) as $u) if (!isset($want[$u]) && ob_meta_get('im_' . md5($u)) === null && sync_fails($u) < 2) $want[$u] = 1;
    if (count($want) >= 240) break;
  }
  foreach (array_chunk(array_keys($want), SYNC_PARALLEL) as $batch) { if (microtime(true) - $t0 > SYNC_SECONDS) break; sync_prefetch($batch); }
  // 2. point products at the copies; a photo that failed twice is dropped from the gallery (the main photo keeps its old address)
  foreach ($rows as $r) {
    $d = json_decode($r['data'], true); if (!is_array($d)) continue;
    $map = []; $ready = true;
    foreach (sync_urls($d) as $u) { $id = ob_meta_get('im_' . md5($u)); if ($id !== null) $map[$u] = $id; elseif (sync_fails($u) < 2) $ready = false; }
    if (!$ready) continue;                                   // still waiting for a download: next call
    $new = $d;
    if (sync_is_remote($d['img'] ?? null)) { if (isset($map[$d['img']])) { $new['img'] = $map[$d['img']]; $new['img_src'] = $d['img']; $photos++; } else $failed++; }
    if (!empty($d['imgs']) && is_array($d['imgs'])) {
      $list = [];
      foreach ($d['imgs'] as $u) { if (!sync_is_remote($u)) $list[] = $u; elseif (isset($map[$u])) { $list[] = $map[$u]; $photos++; } else $failed++; }
      if ($list !== $d['imgs']) { $new['imgs'] = $list; $new['imgs_src'] = $d['imgs_src'] ?? $d['imgs']; }
    }
    if ($new !== $d) { ob_put('products', (string) $r['id'], $new); $done++; }
  }
  $left = 0; $total = 0;
  foreach (ob_pdo()->query("SELECT data FROM ob_docs WHERE col='products'") as $r) {
    $total++;
    if (strpos($r['data'], '"https:') !== false && ($d = json_decode($r['data'], true)) && sync_pending($d)) $left++;
  }
  return ['ok' => true, 'done' => $done, 'photos' => $photos, 'failed' => $failed, 'left' => $left, 'total' => $total];
}
