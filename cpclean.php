<?php
// Own Beauty BD — removes the old separate inventory website from cPanel (run by update.php).
// The inventory is inside the shop admin now (inventory/ folder, Admin → Inventory). This asks cPanel's own command-line
// tools on this server (uapi / cpapi2, no password needed) to delete the subdomain inventory.ownbeauty.com.bd and any
// cron job of the old inventory, then removes the old folder. The database is shared and is never touched.
if (!defined('OB')) exit;

const OB_OLD_INV_HOST = 'inventory.ownbeauty.com.bd';

function ob_cp_run(string $bin, array $args): ?array {
  static $to = null; if ($to === null) $to = @is_executable('/usr/bin/timeout') ? '/usr/bin/timeout 40 ' : '';
  $cmd = $to . escapeshellarg($bin) . ' --output=json ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null';
  $j = json_decode((string)@shell_exec($cmd), true);
  return is_array($j) ? $j : null;
}

/** Returns [done (bool), message]. Safe to run again: it only acts on what is still there. */
function ob_old_inventory_cleanup(): array {
  if (ob_meta_get('inv_cp_done') === '1') return [true, ''];
  $off = array_map('trim', explode(',', (string)ini_get('disable_functions')));
  if (!function_exists('shell_exec') || in_array('shell_exec', $off, true)) return [false, 'This hosting does not let the website use cPanel\'s tools (shell_exec is off), so remove the subdomain in cPanel → Domains.'];
  $uapi = ''; $api2 = '';
  foreach (['/usr/bin/uapi', '/usr/local/cpanel/bin/uapi'] as $b) if (@is_executable($b)) { $uapi = $b; break; }
  foreach (['/usr/bin/cpapi2', '/usr/local/cpanel/bin/cpapi2'] as $b) if (@is_executable($b)) { $api2 = $b; break; }
  if ($uapi === '' && $api2 === '') return [false, 'cPanel\'s tools were not found on this server, so remove the subdomain in cPanel → Domains.'];
  $msg = [];

  // 1. cron jobs of the old inventory (their command mentions its folder)
  if ($api2 !== '') {
    $j = ob_cp_run($api2, ['Cron', 'listcron']);
    $rows = $j['cpanelresult']['data'] ?? [];
    $gone = 0;
    foreach (array_reverse(is_array($rows) ? $rows : []) as $r) {   // from the bottom, so line numbers of the rest stay right
      $cmd = (string)($r['command'] ?? '');
      if ($cmd === '' || stripos($cmd, OB_OLD_INV_HOST) === false) continue;
      $arg = !empty($r['linekey']) ? 'linekey=' . $r['linekey'] : 'line=' . (int)($r['line'] ?? $r['count'] ?? 0);
      $x = ob_cp_run($api2, ['Cron', 'remove_line', $arg]);
      if (!empty($x['cpanelresult']['data'][0]['status']) || !empty($x['cpanelresult']['event']['result'])) $gone++;
    }
    $msg[] = $gone ? "$gone old inventory cron job(s) deleted" : 'no old inventory cron jobs';
  }

  // 2. the subdomain
  $docroot = ''; $listed = false;
  if ($uapi !== '') {
    $d = ob_cp_run($uapi, ['DomainInfo', 'domains_data']);
    foreach ((array)($d['result']['data']['sub_domains'] ?? []) as $s) if (strcasecmp((string)($s['domain'] ?? ''), OB_OLD_INV_HOST) === 0) { $listed = true; $docroot = (string)($s['documentroot'] ?? ''); }
  }
  $deleted = !$listed && $uapi !== '';
  if ($listed) {
    $sub = 'inventory'; $root = substr(OB_OLD_INV_HOST, strlen($sub) + 1);
    $tries = [];
    if ($api2 !== '') { $tries[] = [$api2, ['SubDomain', 'delsubdomain', 'domain=' . OB_OLD_INV_HOST]]; $tries[] = [$api2, ['SubDomain', 'delsubdomain', 'domain=' . $sub . '_' . $root]]; }
    if ($uapi !== '') $tries[] = [$uapi, ['SubDomain', 'delete_subdomain', 'domain=' . OB_OLD_INV_HOST]];
    foreach ($tries as [$b, $a]) {
      ob_cp_run($b, $a);
      $d = ob_cp_run($uapi, ['DomainInfo', 'domains_data']); $still = false;
      foreach ((array)($d['result']['data']['sub_domains'] ?? []) as $s) if (strcasecmp((string)($s['domain'] ?? ''), OB_OLD_INV_HOST) === 0) $still = true;
      if (!$still) { $deleted = true; break; }
    }
    $msg[] = $deleted ? 'subdomain ' . OB_OLD_INV_HOST . ' deleted from cPanel' : 'cPanel did not delete the subdomain (remove it in cPanel → Domains)';
  } elseif ($uapi !== '') $msg[] = 'the subdomain is not in cPanel any more';

  // 3. the old folder: only once the subdomain is gone, and only if it holds nothing but our redirect
  if ($deleted) {
    $self = realpath(__DIR__) ?: __DIR__; $home = dirname($self);
    foreach (array_unique(array_filter([$docroot, "$home/" . OB_OLD_INV_HOST, (string)(ob_meta_get('inv_cleanup') ? (json_decode((string)ob_meta_get('inv_cleanup'), true)['dir'] ?? '') : '')])) as $dir) {
      $r = realpath($dir); if (!$r || !is_dir($r) || $r === $self || strpos($self, $r . '/') === 0 || basename($r) !== OB_OLD_INV_HOST) continue;
      $left = [];
      $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
      foreach ($it as $f) { $rel = substr($f->getPathname(), strlen($r) + 1); if (!$f->isDir() && !preg_match('#^(\.htaccess|index\.php|\.htaccess\.before-merge|error_log|\.well-known/.*|\.ob-moved)$#', $rel)) $left[] = $rel; }
      if ($left) { $msg[] = 'the old folder still has other files, so it was kept'; continue; }
      foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
      @rmdir($r);
      $msg[] = is_dir($r) ? 'the old folder could not be removed' : 'old folder ' . basename($r) . ' removed';
    }
    ob_meta_set('inv_cp_done', '1');
  }
  ob_meta_set('inv_cp_log', json_encode(['t' => date('c'), 'msg' => $msg]));
  return [$deleted, $msg ? ' cPanel: ' . implode('; ', $msg) . '.' : ''];
}
