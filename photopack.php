<?php
// Own Beauty BD — installs the product photo packs (data/photo-packs.json) from this shop's own GitHub
// repository into media/. Used by update.php and Admin → Import → "Install product photos".
if (!defined('OB')) { http_response_code(404); exit; }

function pp_list(): array {
  $j = json_decode((string) @file_get_contents(__DIR__ . '/photo-packs.json'), true);
  return is_array($j) && is_array($j['packs'] ?? null) ? $j : ['packs' => []];
}
function pp_done(): array { $d = json_decode((string) (ob_meta_get('pp_done') ?? '[]'), true); return is_array($d) ? $d : []; }

/** Install packs until $seconds have passed. Returns progress. */
function ob_photopack(float $seconds = 20, bool $run = true): array {
  $t0 = microtime(true); $L = pp_list(); $done = pp_done(); $err = '';
  $dir = __DIR__ . '/media';
  if ($run) foreach ($L['packs'] as $p) {
    if (microtime(true) - $t0 > $seconds) break;
    $f = (string) ($p['f'] ?? ''); $sha = (string) ($p['sha256'] ?? '');
    if (!preg_match('/^\d{2}\.zip$/', $f) || !preg_match('/^[a-f0-9]{64}$/', $sha) || isset($done[$sha])) continue;
    if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', (string) $L['repo']) || !preg_match('/^[A-Za-z0-9_.-]+$/', (string) $L['branch'] . $L['dir'])) { $err = 'bad pack list'; break; }
    $url = 'https://raw.githubusercontent.com/' . $L['repo'] . '/' . $L['branch'] . '/' . $L['dir'] . '/' . $f;
    $tmp = tempnam(sys_get_temp_dir(), 'obpp');
    $fh = fopen($tmp, 'wb'); $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 90, CURLOPT_FAILONERROR => true, CURLOPT_USERAGENT => 'own-beauty-updater']);
    $ok = curl_exec($ch); curl_close($ch); fclose($fh);
    if (!$ok || hash_file('sha256', $tmp) !== $sha) { @unlink($tmp); $err = "Could not download photo pack $f from GitHub. Try again in a minute."; break; }
    $z = new ZipArchive();
    if ($z->open($tmp) !== true) { @unlink($tmp); $err = "Photo pack $f is damaged."; break; }
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    for ($i = 0; $i < $z->numFiles; $i++) {
      $name = $z->getNameIndex($i);
      if (!preg_match('/^[a-f0-9]{16}\.webp$/', $name)) continue;          // only photo files, nothing else
      $data = $z->getFromIndex($i);
      if ($data !== false && !is_file("$dir/$name")) file_put_contents("$dir/$name", $data);
    }
    $z->close(); @unlink($tmp);
    $done[$sha] = $f; ob_meta_set('pp_done', json_encode($done));
  }
  $total = count($L['packs']); $have = 0;
  foreach ($L['packs'] as $p) if (isset($done[$p['sha256'] ?? ''])) $have++;
  return ['ok' => $err === '', 'error' => $err, 'installed' => $have, 'total' => $total, 'left' => $total - $have];
}
