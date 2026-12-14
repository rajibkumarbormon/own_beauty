<?php
// Own Beauty BD — uptime check, opened by an outside monitor (a scheduled check run from Claude, about every hour):
//   GET https://ownbeauty.com.bd/uptime.php?k=<monitor key>&every=<minutes between checks>
// It answers {"ok":true} when the website and its database work. A website that is down cannot send an SMS itself, so the
// monitor alerts the owner's phone while it is down; when the next check gets through after a missed one, this file sends
// an SMS to the admin numbers (Admin → SMS → New order alert numbers, or the store hotline) saying it was down.
define('OB', 1);
header('Content-Type: application/json'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
const OB_UP_KEY = '93ba263f8576a270945532390a384e7dbab60810316d7d15d9edcda51d835b0b';   // sha256 of the monitor key
$k = (string)($_GET['k'] ?? '');
if ($k === '' || !hash_equals(OB_UP_KEY, hash('sha256', $k))) { http_response_code(403); echo '{"ok":false,"error":"bad key"}'; exit; }
try {
  require __DIR__ . '/lib.php';
  require_once __DIR__ . '/notify.php';
  ob_pdo()->query('SELECT 1')->fetchColumn();
} catch (Throwable $e) { http_response_code(503); echo json_encode(['ok' => false, 'error' => 'database']); exit; }
$now = time(); $every = max(10, min(1440, (int)($_GET['every'] ?? 60)));
$last = (int)(ob_meta_get('up_last') ?? 0);
ob_meta_set('up_last', (string)$now);
$gap = $last ? $now - $last : 0; $sent = false;
if ($last && $gap > $every * 60 * 1.6) {   // at least one check could not reach the website
  $log = json_decode((string)(ob_meta_get('up_log') ?? ''), true) ?: [];
  array_unshift($log, ['from' => $last, 'to' => $now, 'min' => (int)round($gap / 60)]);
  ob_meta_set('up_log', json_encode(array_slice($log, 0, 50)));
  if ((int)(ob_meta_get('up_sms') ?? 0) < $now - 1800) {
    ob_meta_set('up_sms', (string)$now);
    $dt = fn($t, $f) => (new DateTime('@' . $t))->setTimezone(new DateTimeZone('Asia/Dhaka'))->format($f);
    $msg = 'Own Beauty BD: website was down after ' . $dt($last, 'g:i A') . ', back at ' . $dt($now, 'g:i A (j M)') . '. Check cPanel Resource Usage or ask your hosting company.';
    $sms = ob_sms_cfg(); $to = array_filter(array_map('trim', preg_split('/[\s,]+/', (string)$sms['adminNumbers'])));
    if (!$to) $to = [(string)((ob_store())['hotline'] ?? '01934237130')];
    foreach ($to as $n) { [$ok] = ob_sms_send($n, $msg, $sms, true, 'admin', 'uptime'); $sent = $sent || $ok; }
  }
}
echo json_encode(['ok' => true, 'gap_min' => (int)round($gap / 60), 'alerted' => $sent]);
