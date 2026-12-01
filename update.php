<?php
// Own Beauty — pulls the newest site files from GitHub and installs them.
// Run it from the admin (Update website button) or from a cPanel Cron Job.
// Never touches config.php, uploads/, the database or install files.
define('OB', 1);
require __DIR__ . '/lib.php';

const OB_REPO   = 'rajibkumarbormon/own_beauty';
const OB_BRANCH = 'main';
const OB_KEEP   = ['config.php', 'install.php', 'update-key.txt'];
const OB_SKIP_DIRS = ['uploads', 'seed', 'data', '.github', '.git'];
const OB_SKIP_FILES = ['INSTALL-BANGLA.txt', 'README.md', '.gitignore', 'install.php', 'config.php'];

$cli = PHP_SAPI === 'cli';
if (!$cli) {
  if (!ob_is_admin()) { header('Location: login.php'); exit; }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') { page('<p>Get the newest version of the website from GitHub.</p><form method="post"><button>Update website now</button></form>'); }
}

function page(string $body): void {
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Update website</title><style>body{font:16px/1.5 system-ui,sans-serif;background:#FFF5F8;color:#2B1824;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}.b{background:#fff;padding:28px;border-radius:20px;box-shadow:0 20px 40px -24px #A8235A88;max-width:520px;width:100%}h1{margin:0 0 8px;font-size:24px;color:#A8235A}button,a.btn{display:inline-block;margin-top:12px;padding:12px 20px;border:0;border-radius:10px;background:#E5436A;color:#fff;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}.ok{color:#1E7A4A;background:#DDF4E7;padding:10px;border-radius:10px}.err{color:#B42318;background:#FEF3F2;padding:10px;border-radius:10px}</style></head><body><div class="b"><h1>Update website</h1>' . $body . '<p><a href="./#admin-dashboard">← Back to admin</a></p></div></body></html>';
  exit;
}
function fail(string $m): void { global $cli; if ($cli) { fwrite(STDERR, "Update failed: $m\n"); exit(1); } page('<p class="err">' . htmlspecialchars($m) . '</p>'); }

if (!class_exists('ZipArchive')) fail('This hosting is missing the PHP "zip" extension. Turn it on in cPanel → Select PHP Version → Extensions.');
$url = 'https://codeload.github.com/' . OB_REPO . '/zip/refs/heads/' . OB_BRANCH;
$tmp = sys_get_temp_dir() . '/ob_' . bin2hex(random_bytes(6));
@mkdir($tmp, 0700, true);
$zipFile = "$tmp/site.zip";
@set_time_limit(600); @ignore_user_abort(true);
$localZip = $cli ? (string) getenv('OB_ZIP') : '';   // for testing: install from a local zip
if ($localZip !== '' && is_file($localZip)) { copy($localZip, $zipFile); goto unzip; }
$ch = curl_init($url);
$fh = fopen($zipFile, 'wb');
curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => 'own-beauty-updater', CURLOPT_FAILONERROR => true]);
$ok = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch); fclose($fh);
if (!$ok) fail($code == 404 ? 'GitHub said "not found". The repository must be Public for this updater (GitHub → Settings → General → Danger Zone → Change visibility).' : "Could not download from GitHub ($code $cerr).");

unzip:
$z = new ZipArchive();
if ($z->open($zipFile) !== true) fail('The downloaded file is not a valid zip.');
$root = __DIR__; $n = 0;
for ($i = 0; $i < $z->numFiles; $i++) {
  $name = $z->getNameIndex($i);
  $rel = preg_replace('#^[^/]+/#', '', $name);            // drop "own_beauty-main/"
  if ($rel === '' || substr($rel, -1) === '/') continue;
  if (strpos($rel, '..') !== false || $rel[0] === '/') continue;
  $first = explode('/', $rel)[0];
  if (in_array($first, OB_SKIP_DIRS, true) || in_array($rel, OB_SKIP_FILES, true) || in_array(basename($rel), OB_KEEP, true)) continue;
  $dest = "$root/$rel";
  if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
  $data = $z->getFromIndex($i);
  if ($data === false) continue;
  $old = is_file($dest) ? file_get_contents($dest) : null;
  if ($old !== $data) { file_put_contents("$dest.obnew", $data); rename("$dest.obnew", $dest); @chmod($dest, 0644); $n++; }
}
// ---- product data prepared in GitHub ----
//   data/products/<id>.json   one product (new id = new product, existing id = updated)
//   data/pdesc/<key>.json     long product description, shown on the product page
//   data/categories.json      categories that must exist in the menu
//   data/catalog.json         {"replace":true,"ids":[...]} removes every product that is not listed
//   data/delete-products.json ids to remove
//   data/store-settings.json  store settings merged in once
// Each file is applied once; it is applied again only if the file changes in GitHub.
// Stock and "sold" of a product that already exists in the shop are kept, unless the file says "forceStock": true.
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
    if ($cur !== null) {
      if (!$force && array_key_exists('stock', $cur)) $doc['stock'] = $cur['stock'];
      if (array_key_exists('sold', $cur)) $doc['sold'] = $cur['sold'];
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
$z->close(); @unlink($zipFile); @rmdir($tmp);
$dataMsg = ($added || $changed || $removed || $descs) ? " Products: $added added, $changed updated, $removed removed" . ($descs ? ", $descs descriptions" : '') . '.' : '';
$left = 0; foreach (ob_pdo()->query("SELECT data FROM ob_docs WHERE col='products'") as $r) if (strpos($r['data'], '"https:') !== false) $left++;
if ($left) $dataMsg .= " $left products still show photos from the old website: open Admin → Import → Copy photos to this server.";
ob_meta_set('last_update', date('c'));
if ($cli) { echo "Updated $n files.$dataMsg\n"; exit(0); }
page('<p class="ok">Done. ' . $n . ' file(s) were updated.' . htmlspecialchars($dataMsg) . '</p><a class="btn" href="./">Open the shop</a>');
