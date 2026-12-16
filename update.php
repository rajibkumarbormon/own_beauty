<?php
// Own Beauty BD — pulls the newest site files from GitHub and installs them.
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
  if (isset($_GET['log'])) { $l = json_decode((string)(ob_meta_get('update_log') ?? ''), true) ?: []; $er = json_decode((string)(ob_meta_get('update_error') ?? ''), true) ?: [];
    page('<p>Last update: ' . htmlspecialchars((string)($l['t'] ?? 'never')) . ' · memory ' . htmlspecialchars((string)($l['mem'] ?? '')) . '</p><ol><li>' . implode('</li><li>', array_map('htmlspecialchars', (array)($l['steps'] ?? []))) . '</li></ol>'
      . ($er ? '<p class="err">' . htmlspecialchars(($er['msg'] ?? '') . ' (' . ($er['file'] ?? '') . ':' . ($er['line'] ?? '') . ')') . '</p>' : '') . '<p>Finished: ' . htmlspecialchars((string)(ob_meta_get('last_update') ?? '')) . '</p>'); }
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') { page('<p>Get the newest version of the website from GitHub.</p><form method="post"><button>Update website now</button></form>'); }
}

function page(string $body): void {
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Update website</title><style>body{font:16px/1.5 system-ui,sans-serif;background:#FFF5F8;color:#2B1824;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}.b{background:#fff;padding:28px;border-radius:20px;box-shadow:0 20px 40px -24px #A8235A88;max-width:520px;width:100%}h1{margin:0 0 8px;font-size:24px;color:#A8235A}button,a.btn{display:inline-block;margin-top:12px;padding:12px 20px;border:0;border-radius:10px;background:#E5436A;color:#fff;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}.ok{color:#1E7A4A;background:#DDF4E7;padding:10px;border-radius:10px}.err{color:#B42318;background:#FEF3F2;padding:10px;border-radius:10px}</style></head><body><div class="b"><h1>Update website</h1>' . $body . '<p><a href="./#admin-dashboard">← Back to admin</a></p></div></body></html>';
  exit;
}
function fail(string $m): void { global $cli; if ($cli) { fwrite(STDERR, "Update failed: $m\n"); exit(1); } page('<p class="err">' . htmlspecialchars($m) . '</p>'); }

// if anything stops the update half way, show what happened instead of a blank "HTTP ERROR 500" page
register_shutdown_function(function () use ($cli) {
  $e = error_get_last();
  if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
  @ob_meta_set('update_error', json_encode(['t' => date('c'), 'msg' => $e['message'], 'file' => basename($e['file']), 'line' => $e['line']]));
  if ($cli) return;
  if (!headers_sent()) http_response_code(200);
  $slow = stripos($e['message'], 'execution time') !== false || stripos($e['message'], 'memory') !== false;
  echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><div style="font:16px/1.5 system-ui,sans-serif;max-width:560px;margin:40px auto;padding:24px;background:#fff;border-radius:16px">'
    . '<h1 style="color:#A8235A;font-size:22px">Update stopped half way</h1><p>' . ($slow ? 'The hosting stopped it for taking too long. The files are copied; press <b>Update website</b> once more and it will finish the rest.' : 'Press <b>Update website</b> once more. If this shows again, send this message to your developer:')
    . '</p><pre style="white-space:pre-wrap;background:#FEF3F2;color:#B42318;padding:10px;border-radius:10px">' . htmlspecialchars($e['message'] . ' (' . basename($e['file']) . ':' . $e['line'] . ')') . '</pre><p><a href="./update.php">Try again</a> · <a href="./#admin-dashboard">Back to admin</a></p></div>';
});
@ini_set('memory_limit', '512M');
$GLOBALS['ob_t0'] = microtime(true); $GLOBALS['ob_steps'] = [];
function step(string $name): void { $GLOBALS['ob_steps'][] = $name . ' ' . round(microtime(true) - $GLOBALS['ob_t0'], 1) . 's'; @ob_meta_set('update_log', json_encode(['t' => date('c'), 'steps' => $GLOBALS['ob_steps'], 'mem' => round(memory_get_peak_usage() / 1048576) . 'MB'])); }
step('start');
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
step('downloaded');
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
step('files copied: ' . $n);
// ---- one panel: the inventory now lives in inventory/ here (Admin → Inventory). The old separate inventory website
// (inventory.ownbeauty.com.bd, its own folder next to public_html) is removed: its files are deleted, and only a tiny
// redirect stays so old links and the wholesale webhook land here. The database is shared and is NOT touched.
$invMsg = '';
(function () use (&$invMsg) {
  $new = realpath(__DIR__ . '/inventory') ?: ''; $self = realpath(__DIR__) ?: __DIR__; $home = dirname($self);
  $cands = array_filter(array_unique([(string)(ob_meta_get('inv_old_dir') ?? ''), (string)(ob_meta_get('inv_dir') ?? ''),
    "$home/inventory.ownbeauty.com.bd", "$self/inventory.ownbeauty.com.bd", "$home/public_html/inventory.ownbeauty.com.bd"]));
  $host = (string)($_SERVER['HTTP_HOST'] ?? ''); $base = 'https://' . ($host !== '' && stripos($host, 'inventory.') !== 0 ? $host : 'ownbeauty.com.bd');
  foreach ($cands as $d) {
    $r = realpath($d); if (!$r || !is_dir($r) || $r === $new || $r === $self || strpos($self, $r . '/') === 0 || strpos($r, $self . '/') === 0 && $r !== $self . '/inventory.ownbeauty.com.bd') continue;
    // only the old inventory app itself: its own files must be there
    if (!is_file("$r/app.js") || !is_file("$r/wholesale.php") || !is_file("$r/lib.php") || strpos((string)@file_get_contents("$r/lib.php", false, null, 0, 400), 'Own Beauty Inventory') === false) continue;
    $n = 0; $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $rel = substr($f->getPathname(), strlen($r) + 1); if (strpos($rel, '.well-known') === 0) continue;
      if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname()); elseif (@unlink($f->getPathname())) $n++; }
    @file_put_contents("$r/.htaccess", "# OB-ONE-PANEL: the inventory is inside the shop admin now ($base/admin/inv-dashboard). The old inventory website was removed.\n"
      . "RewriteEngine On\nRewriteRule ^\\.well-known/ - [L]\nRewriteRule ^wholesale\\.php$ $base/wholesale.php [R=307,L,QSA]\nRewriteRule ^ $base/admin/inv-dashboard [R=302,L]\n");
    @file_put_contents("$r/index.php", "<?php header('Location: $base/admin/inv-dashboard', true, 302);\n");
    $invMsg .= " Old inventory website removed ($n files deleted from " . basename($r) . '); its address now opens Admin → Inventory.';
    ob_meta_set('inv_cleanup', json_encode(['t' => date('c'), 'dir' => $r, 'files' => $n]));
  }
  ob_meta_set('inv_old_dir', ''); ob_meta_set('inv_dir', __DIR__ . '/inventory');
})();
if ($invMsg !== '') step(trim($invMsg));
// ...and the old subdomain itself, its cron jobs and its folder, through cPanel's own tools on this server
if (is_file(__DIR__ . '/cpclean.php')) try { require_once __DIR__ . '/cpclean.php'; [, $cpMsg] = ob_old_inventory_cleanup(); if ($cpMsg !== '') { $invMsg .= $cpMsg; step(trim($cpMsg)); } } catch (Throwable $e) { step('cPanel cleanup skipped: ' . $e->getMessage()); }
// ---- product data: loaded by data-import.php, freshly copied above, so a new data format works on the first update ----
require __DIR__ . '/data-import.php';
[$added, $changed, $removed, $descs] = ob_import_data($z);
$z->close(); @unlink($zipFile); @rmdir($tmp); step('data imported');
$dataMsg = $invMsg . (($added || $changed || $removed || $descs) ? " Products: $added added, $changed updated, $removed removed" . ($descs ? ", $descs descriptions" : '') . '.' : '');
// product photos come in packs from this shop's own GitHub repository (photo-packs.json)
if (is_file(__DIR__ . '/photopack.php')) try { require_once __DIR__ . '/photopack.php'; $pp = ob_photopack($cli ? 600 : 20); if ($pp['left']) $dataMsg .= " Product photos: {$pp['installed']} of {$pp['total']} packs installed. Open Admin → Import → Install product photos to finish."; elseif ($pp['total']) $dataMsg .= ' All product photos are installed.'; } catch (Throwable $e) { $dataMsg .= ' (Product photos were skipped this time.)'; }
// IndexNow: the first time, send every shop page to Bing; later, product changes are sent when they are saved
step('photos checked'); ob_meta_set('last_update', date('c')); ob_page_stale(); ob_meta_set('update_error', '');
// IndexNow: the first time, send every shop page to Bing (tried at most once a day); later, product changes are sent when they are saved.
// On the website this runs after the "Done" page has been sent, so a slow answer from Bing never holds up the update.
$indexnow = function () {
  if (!is_file(__DIR__ . '/indexnow.php') || ob_meta_get('indexnow_all') || (int)ob_meta_get('indexnow_try') > time() - 86400) return;
  ob_meta_set('indexnow_try', (string)time());
  try { require_once __DIR__ . '/indexnow.php'; $in = ob_indexnow_all(); if ($in['ok']) ob_meta_set('indexnow_all', date('c')); } catch (Throwable $e) {}
};
if ($cli) { $indexnow(); echo "Updated $n files.$dataMsg\n"; exit(0); }
register_shutdown_function(function () use ($indexnow) { if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request(); $indexnow(); });
page('<p class="ok">Done. ' . $n . ' file(s) were updated.' . htmlspecialchars($dataMsg) . '</p><a class="btn" href="./">Open the shop</a>');
