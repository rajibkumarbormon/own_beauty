<?php
// Own Beauty — store API used by the website (ob-runtime.js).
define('OB', 1);
require __DIR__ . '/lib.php';

const OB_COLS = ['products', 'config', 'coupons', 'pages', 'orders', 'messages', 'reviews'];
const OB_PRIVATE = ['orders', 'messages'];          // only the admin (or the owner of the document) can read these
const OB_SELF_WRITE = ['orders', 'messages', 'reviews']; // a visitor may write only the document named after them

function ob_path(string $p): array {
  $parts = explode('/', $p);
  if (count($parts) !== 2 || !in_array($parts[0], OB_COLS, true) || !preg_match('/^[A-Za-z0-9_.:@+~-]{1,190}$/', $parts[1]) || $parts[1][0] === '.') ob_json(['error' => 'bad path'], 400);
  return $parts;
}

$a = $_GET['a'] ?? '';
try {
  if ($a === 'blob') {               // serve an uploaded picture: /_blob/<id>
    $id = $_GET['id'] ?? '';
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) { http_response_code(404); exit; }
    foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'] as $ext => $type) {
      $f = __DIR__ . "/uploads/$id.$ext";
      if (is_file($f)) { header("Content-Type: $type"); header('Cache-Control: public, max-age=31536000, immutable'); header('X-Content-Type-Options: nosniff'); readfile($f); exit; }
    }
    http_response_code(404); exit;
  }

  $uid = ob_uid();
  $admin = ob_is_admin();
  session_write_close();

  if ($a === 'me') ob_json(['uid' => $uid, 'admin' => $admin]);

  if ($a === 'col') {
    $c = $_GET['c'] ?? '';
    if (!in_array($c, OB_COLS, true)) ob_json(['error' => 'bad collection'], 400);
    if (in_array($c, OB_PRIVATE, true) && !$admin) ob_json(['error' => 'permission-denied'], 403);
    $v = ob_meta_get('v_' . $c) ?? '0';
    if (($_GET['v'] ?? '') === $v) ob_json(['same' => true, 'v' => $v]);
    $s = ob_pdo()->prepare('SELECT id, data FROM ob_docs WHERE col=? ORDER BY id'); $s->execute([$c]);
    $rows = [];
    foreach ($s as $r) $rows[] = ['id' => $r['id'], 'data' => json_decode($r['data'], true) ?: new stdClass()];
    ob_json(['v' => $v, 'docs' => $rows]);
  }

  if ($a === 'doc') {
    [$c, $id] = ob_path($_GET['p'] ?? '');
    if (in_array($c, OB_PRIVATE, true) && !$admin && $id !== $uid) ob_json(['error' => 'permission-denied'], 403);
    $d = ob_get($c, $id);
    $sig = $d === null ? 'none' : md5(json_encode($d));
    if (($_GET['v'] ?? '') === $sig) ob_json(['same' => true, 'v' => $sig]);
    ob_json(['v' => $sig, 'exists' => $d !== null, 'data' => $d ?? new stdClass()]);
  }

  if ($a === 'set' || $a === 'update' || $a === 'delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    [$c, $id] = ob_path($_GET['p'] ?? '');
    $mine = in_array($c, OB_SELF_WRITE, true) && $id === $uid;
    if (!$admin && !$mine) ob_json(['error' => 'permission-denied'], 403);
    if ($a === 'delete') { ob_del($c, $id); ob_json(['ok' => true]); }
    $raw = file_get_contents('php://input', false, null, 0, ($admin ? 4 : 1) * 1024 * 1024 + 1);
    if (strlen($raw) > ($admin ? 4 : 1) * 1024 * 1024) ob_json(['error' => 'too big'], 413);
    $data = json_decode($raw, true);
    if (!is_array($data)) ob_json(['error' => 'bad json'], 400);
    if ($a === 'update') { $cur = ob_get($c, $id); if ($cur === null) ob_json(['error' => 'not-found'], 404); $data = array_merge($cur, $data); }
    ob_put($c, $id, $data);
    ob_json(['ok' => true]);
  }

  if ($a === 'upload') {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) ob_json(['error' => 'upload failed'], 400);
    if ($f['size'] > MAX_UPLOAD_MB * 1024 * 1024) ob_json(['error' => 'file too big'], 413);
    $info = @getimagesize($f['tmp_name']);
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? null;
    if (!$ext) ob_json(['error' => 'only JPG, PNG, WEBP or GIF pictures'], 415);
    $id = bin2hex(random_bytes(16));
    if (!is_dir(__DIR__ . '/uploads')) mkdir(__DIR__ . '/uploads', 0755, true);
    if (!move_uploaded_file($f['tmp_name'], __DIR__ . "/uploads/$id.$ext")) ob_json(['error' => 'could not save'], 500);
    ob_json(['id' => $id, 'url' => "/_blob/$id"]);
  }

  if ($a === 'import' || $a === 'importimg') {
    if (!$admin) ob_json(['error' => 'permission-denied'], 403);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_OB'] ?? '') !== '1') ob_json(['error' => 'bad request'], 400);
    require __DIR__ . '/importer.php';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    try {
      if ($a === 'import') ob_json(['ok' => true, 'product' => imp_product((string)($in['url'] ?? ''))]);
      ob_json(['ok' => true, 'id' => imp_image((string)($in['url'] ?? ''), MAX_UPLOAD_MB + 3)]);
    } catch (Throwable $e) { ob_json(['error' => $e->getMessage()], 422); }
  }

  ob_json(['error' => 'unknown action'], 400);
} catch (Throwable $e) {
  error_log('Own Beauty API: ' . $e->getMessage());
  ob_json(['error' => 'server error'], 500);
}
