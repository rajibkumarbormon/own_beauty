<?php
// Own Beauty BD — catalogue photos: turns a shop photo (WebP) into a square 1000×1000 JPG on white, which every ad catalogue accepts.
// Opened as /feed-img/<photo id>.jpg . The JPG is saved in /feed-img/, so the next time the web server sends it directly.
$h = (string)($_GET['h'] ?? '');
if (!preg_match('/^[a-f0-9]{16}$/', $h)) { http_response_code(404); exit; }
$src = __DIR__ . "/media/$h.webp";
if (!is_file($src)) { http_response_code(404); exit; }
$dir = __DIR__ . '/feed-img'; $dst = "$dir/$h.jpg";
if (!is_file($dst)) {
  $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false;
  if (!$im) { header('Location: /media/' . $h . '.webp', true, 302); exit; }   // this server cannot convert: send the WebP
  $w = imagesx($im); $ht = imagesy($im); $S = 1000; $pad = 40;
  $k = min(($S - 2 * $pad) / $w, ($S - 2 * $pad) / $ht);
  $nw = (int)round($w * $k); $nh = (int)round($ht * $k);
  $out = imagecreatetruecolor($S, $S);
  imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
  imagecopyresampled($out, $im, (int)(($S - $nw) / 2), (int)(($S - $nh) / 2), 0, 0, $nw, $nh, $w, $ht);
  if (!is_dir($dir)) @mkdir($dir, 0755);
  $tmp = "$dst." . getmypid() . '.tmp';
  if (!@imagejpeg($out, $tmp, 88) || !@rename($tmp, $dst)) { @unlink($tmp); header('Content-Type: image/jpeg'); header('Cache-Control: public, max-age=86400'); imagejpeg($out, null, 88); exit; }
}
header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=2592000');
header('Content-Length: ' . filesize($dst));
readfile($dst);
