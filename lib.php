<?php
// Own Beauty BD — shared helpers. Do not open this file in the browser.
if (!defined('OB')) { http_response_code(404); exit; }
require __DIR__ . '/config.php';

function ob_pdo(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  return $pdo;
}
function ob_driver(): string { return ob_pdo()->getAttribute(PDO::ATTR_DRIVER_NAME); }

function ob_create_tables(): void {
  $pdo = ob_pdo();
  if (ob_driver() === 'mysql') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ob_docs (col VARCHAR(64) NOT NULL, id VARCHAR(191) NOT NULL, data LONGTEXT NOT NULL, updated BIGINT NOT NULL, PRIMARY KEY (col, id), KEY upd (col, updated)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ob_meta (k VARCHAR(64) NOT NULL PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  } else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ob_docs (col TEXT NOT NULL, id TEXT NOT NULL, data TEXT NOT NULL, updated INTEGER NOT NULL, PRIMARY KEY (col, id))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ob_meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)");
  }
}
function ob_meta_get(string $k): ?string {
  try { $s = ob_pdo()->prepare('SELECT v FROM ob_meta WHERE k=?'); $s->execute([$k]); $r = $s->fetch(); return $r ? $r['v'] : null; }
  catch (Throwable $e) { return null; }
}
function ob_meta_set(string $k, string $v): void {
  $sql = ob_driver() === 'mysql' ? 'INSERT INTO ob_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)' : 'INSERT INTO ob_meta (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v';
  ob_pdo()->prepare($sql)->execute([$k, $v]);
}
/** A saved product, setting, page or review changes what the shop pages show: drop the ready copies of the pages (index.php page cache). */
function ob_page_stale(string $col = ''): void {
  if ($col === '' || in_array($col, ['products', 'pdesc', 'config', 'pages', 'reviews'], true)) { $f = __DIR__ . '/cache/pages/.stamp'; if (is_dir(dirname($f))) @touch($f); }
}
function ob_now(): int { return (int) round(microtime(true) * 1000); }
function ob_put(string $col, string $id, array $data): void {
  $sql = ob_driver() === 'mysql'
    ? 'INSERT INTO ob_docs (col,id,data,updated) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE data=VALUES(data), updated=VALUES(updated)'
    : 'INSERT INTO ob_docs (col,id,data,updated) VALUES (?,?,?,?) ON CONFLICT(col,id) DO UPDATE SET data=excluded.data, updated=excluded.updated';
  ob_pdo()->prepare($sql)->execute([$col, $id, json_encode($data, JSON_UNESCAPED_UNICODE), ob_now()]);
  ob_meta_set('v_' . $col, (string) ob_now()); ob_page_stale($col);
}
function ob_get(string $col, string $id): ?array {
  $s = ob_pdo()->prepare('SELECT data FROM ob_docs WHERE col=? AND id=?'); $s->execute([$col, $id]); $r = $s->fetch();
  return $r ? (json_decode($r['data'], true) ?: []) : null;
}
function ob_del(string $col, string $id): void {
  ob_pdo()->prepare('DELETE FROM ob_docs WHERE col=? AND id=?')->execute([$col, $id]);
  ob_meta_set('v_' . $col, (string) ob_now()); ob_page_stale($col);
  if ($col === 'products' && strlen($id) <= 61) ob_meta_set('gp_' . $id, (string) ob_now());   // deleted on purpose: data-import.php will not add it again
}

/** One collection as the shop page gets it: its version and every document. The version is read first, so it is never newer than the rows. */
function ob_col_out(string $c): array {
  $v = ob_meta_get('v_' . $c) ?? '0';
  $s = ob_pdo()->prepare('SELECT id, data FROM ob_docs WHERE col=? ORDER BY id'); $s->execute([$c]);
  $rows = []; foreach ($s as $r) $rows[] = ['id' => $r['id'], 'data' => json_decode($r['data'], true) ?: new stdClass()];
  return ['v' => $v, 'docs' => $rows];
}
function ob_doc_out(?array $d): array { return ['v' => $d === null ? 'none' : md5(json_encode($d)), 'exists' => $d !== null, 'data' => $d ?? new stdClass()]; }

function ob_session(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  session_name('ob_sess');
  session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
  session_start();
}
function ob_is_admin(): bool { ob_session(); if (!empty($_SESSION['ob_uid_user'])) return ob_is_staff(ob_current_user()); return !empty($_SESSION['ob_admin']); }
function ob_uid(): string {
  $c = $_COOKIE['ob_uid'] ?? '';
  if (preg_match('/^v_[A-Za-z0-9]{22}$/', $c)) return $c;
  $c = 'v_' . substr(strtr(base64_encode(random_bytes(18)), '+/=', 'xyz'), 0, 22);
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  setcookie('ob_uid', $c, ['expires' => time() + 60 * 60 * 24 * 730, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
  $_COOKIE['ob_uid'] = $c;
  return $c;
}
function ob_json($x, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($x, JSON_UNESCAPED_UNICODE);
  exit;
}

// ---------------- accounts (admins and customers) ----------------
if (!defined('SITE_URL')) define('SITE_URL', 'https://ownbeauty.com.bd');

function ob_schema(): void {
  static $done = false; if ($done) return; $done = true;
  if (ob_meta_get('schema') === '2') { ob_main_admin(); return; }
  ob_create_tables();
  $pdo = ob_pdo();
  if (ob_driver() === 'mysql') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ob_users (id INT AUTO_INCREMENT PRIMARY KEY, role VARCHAR(16) NOT NULL, name VARCHAR(80) NOT NULL DEFAULT '', email VARCHAR(190) NULL UNIQUE, phone VARCHAR(20) NULL UNIQUE, username VARCHAR(60) NULL UNIQUE, pass VARCHAR(255) NOT NULL, active TINYINT NOT NULL DEFAULT 1, created BIGINT NOT NULL, reset_hash VARCHAR(64) NULL, reset_exp BIGINT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  } else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ob_users (id INTEGER PRIMARY KEY AUTOINCREMENT, role TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', email TEXT NULL UNIQUE, phone TEXT NULL UNIQUE, username TEXT NULL UNIQUE, pass TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL, reset_hash TEXT NULL, reset_exp INTEGER NULL)");
  }
  // move the first admin (made by install.php) into the users table
  $u = ob_meta_get('admin_user'); $h = ob_meta_get('admin_hash');
  if ($u && $h && !$pdo->query("SELECT COUNT(*) FROM ob_users WHERE role='owner'")->fetchColumn()) {
    $pdo->prepare('INSERT INTO ob_users (role,name,username,pass,created) VALUES (?,?,?,?,?)')->execute(['owner', $u, $u, $h, ob_now()]);
  }
  ob_meta_set('schema', '2'); ob_main_admin();
}
function ob_user(int $id): ?array { ob_schema(); $s = ob_pdo()->prepare('SELECT * FROM ob_users WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null; }
function ob_user_by(string $field, string $v): ?array {
  if (!in_array($field, ['email', 'phone', 'username'], true) || $v === '') return null;
  ob_schema(); $s = ob_pdo()->prepare("SELECT * FROM ob_users WHERE $field=?"); $s->execute([$v]); return $s->fetch() ?: null;
}
function ob_is_staff(?array $u): bool { return $u && in_array($u['role'], ['owner', 'admin'], true); }
/** What each staff member may open. Kept in ob_meta 'staff_perms' (shared with the inventory website):
 *  {"<user id>": {"shop": "all" | ["orders", ...], "inv": "all" | ["orders", ...]}}. An admin with no entry has full access; the owner always has. */
const OB_SHOP_PERMS = ['dashboard' => 'Dashboard & sales reports', 'orders' => 'Orders', 'coupons' => 'Coupons', 'sms' => 'SMS management',
  'products' => 'Products, import & reviews', 'design' => 'Categories, home page & pages', 'customers' => 'Customers & messages', 'settings' => 'Store settings, chat & tracking'];
const OB_INV_PERMS = ['orders' => 'Orders', 'customers' => 'Customers (VIP & win-back)', 'reorder' => 'Re-order reminders', 'stock' => 'Stock & prices, barcode scan',
  'purchases' => 'Purchases & suppliers', 'wholesale' => 'Wholesale sync', 'reports' => 'Reports & stock history'];
const OB_MAIN_ADMIN = 'ownbeautybd@gmail.com';
function ob_perms_all(): array { return json_decode((string)(ob_meta_get('staff_perms') ?? ''), true) ?: []; }
/** ['shop' => [keys], 'inv' => [keys]] for one account. */
function ob_perms(?array $u): array {
  if (!$u || !ob_is_staff($u)) return ['shop' => [], 'inv' => []];
  $all = ['shop' => array_keys(OB_SHOP_PERMS), 'inv' => array_keys(OB_INV_PERMS)];
  if ($u['role'] === 'owner') return $all;
  $p = ob_perms_all()[(string)$u['id']] ?? null; if (!is_array($p)) return $all;
  foreach (['shop' => OB_SHOP_PERMS, 'inv' => OB_INV_PERMS] as $site => $keys)
    $all[$site] = ($p[$site] ?? 'all') === 'all' ? array_keys($keys) : array_values(array_intersect(array_keys($keys), (array)$p[$site]));
  return $all;
}
function ob_can(?array $u, string $key, string $site = 'shop'): bool { return in_array($key, ob_perms($u)[$site], true); }
function ob_perms_save(int $id, $shop, $inv): void {
  $clean = fn($v, $keys) => $v === 'all' ? 'all' : array_values(array_intersect(array_keys($keys), (array)$v));
  $all = ob_perms_all(); $all[(string)$id] = ['shop' => $clean($shop, OB_SHOP_PERMS), 'inv' => $clean($inv, OB_INV_PERMS)];
  ob_meta_set('staff_perms', json_encode($all));
}
/** Once: the main administrator email (ownbeautybd@gmail.com) gets full owner access. */
function ob_main_admin(): void {
  if (ob_meta_get('main_admin_set') === OB_MAIN_ADMIN) return;
  $pdo = ob_pdo(); $u = ob_user_by('email', OB_MAIN_ADMIN);
  if ($u) $pdo->prepare("UPDATE ob_users SET role='owner', active=1 WHERE id=?")->execute([$u['id']]);
  else {
    $o = $pdo->query("SELECT * FROM ob_users WHERE role='owner' AND (email IS NULL OR email='') ORDER BY id LIMIT 1")->fetch();
    if ($o) $pdo->prepare('UPDATE ob_users SET email=? WHERE id=?')->execute([OB_MAIN_ADMIN, $o['id']]);
    else $pdo->prepare('INSERT INTO ob_users (role,name,email,pass,created) VALUES (?,?,?,?,?)')->execute(['owner', 'Own Beauty BD', OB_MAIN_ADMIN, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), ob_now()]);
  }
  ob_meta_set('main_admin_set', OB_MAIN_ADMIN);
}
function ob_current_user(): ?array {
  ob_session();
  if (empty($_SESSION['ob_uid_user'])) return null;
  $u = ob_user((int)$_SESSION['ob_uid_user']);
  if (!$u || !$u['active'] || ($_SESSION['ob_pw'] ?? '') !== substr(hash('sha256', $u['pass']), 0, 16)) { unset($_SESSION['ob_uid_user']); return null; }
  return $u;
}
function ob_sign_in(array $u): void {
  ob_session(); session_regenerate_id(true);
  $_SESSION['ob_uid_user'] = (int)$u['id'];
  $_SESSION['ob_pw'] = substr(hash('sha256', $u['pass']), 0, 16); // logging out everywhere when the password changes
  $_SESSION['ob_admin'] = ob_is_staff($u) ? 1 : 0;
}
function ob_sign_out(): void { ob_session(); $_SESSION = []; session_destroy(); }
function ob_public_user(?array $u): ?array {
  return $u ? ['id' => (int)$u['id'], 'role' => $u['role'], 'name' => $u['name'], 'email' => $u['email'], 'phone' => $u['phone'], 'username' => $u['username'], 'active' => (int)$u['active'], 'created' => (int)$u['created']] : null;
}
function ob_norm_phone(string $p): string {
  $d = preg_replace('/\D/', '', $p);
  if (strpos($d, '880') === 0) $d = substr($d, 2);
  if (strlen($d) === 10 && $d[0] === '1') $d = '0' . $d;
  return preg_match('/^01[3-9]\d{8}$/', $d) ? $d : '';
}
function ob_valid_email(string $e): bool { return (bool)filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($e) <= 190; }
function ob_ip(): string { return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0'; }
// true when the key has been used too often (simple limit for logins and reset emails)
/** Next number of a running counter (order numbers), safe when two customers order at the same moment. */
function ob_next_seq(string $name, int $start): int {
  $pdo = ob_pdo(); $k = 'seq_' . $name;
  if (ob_driver() === 'mysql') {
    $pdo->prepare("INSERT INTO ob_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = LAST_INSERT_ID(CAST(v AS UNSIGNED) + 1)")->execute([$k, (string)$start]);
    $n = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    return $n > 0 ? $n : $start;
  }
  $pdo->exec('BEGIN IMMEDIATE');
  try { $v = ob_meta_get($k); $n = $v === null ? $start : (int)$v + 1; ob_meta_set($k, (string)$n); $pdo->exec('COMMIT'); return $n; }
  catch (Throwable $e) { $pdo->exec('ROLLBACK'); throw $e; }
}
function ob_rate_hit(string $key, int $max, int $seconds): bool {
  $k = 'rl_' . md5($key); $now = time(); $v = ob_meta_get($k);
  [$n, $t] = $v ? array_map('intval', explode('|', $v)) : [0, $now];
  if ($now - $t > $seconds) { $n = 0; $t = $now; }
  $n++; ob_meta_set($k, "$n|$t");
  return $n > $max;
}
function ob_mail(string $to, string $subject, string $text): bool {
  $host = parse_url(SITE_URL, PHP_URL_HOST) ?: 'localhost';
  $headers = "From: Own Beauty BD <noreply@$host>\r\nContent-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0";
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, $headers);
}
function ob_send_reset(array $u): void {
  if (!$u['email']) return;
  $tok = bin2hex(random_bytes(24));
  ob_pdo()->prepare('UPDATE ob_users SET reset_hash=?, reset_exp=? WHERE id=?')->execute([hash('sha256', $tok), time() + 3600, $u['id']]);
  $link = rtrim(SITE_URL, '/') . '/reset.php?t=' . $tok;
  ob_mail($u['email'], 'Reset your Own Beauty BD password',
    "Hello " . ($u['name'] ?: '') . ",\n\nSomeone asked to reset the password for your Own Beauty BD account.\nOpen this link within 1 hour to choose a new password:\n\n$link\n\nIf you didn't ask for this, you can ignore this email. Your password won't change.\n\nOwn Beauty BD");
}
function ob_set_password(int $id, string $pass): void {
  ob_pdo()->prepare('UPDATE ob_users SET pass=?, reset_hash=NULL, reset_exp=NULL WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
}
// when a visitor logs in, move the orders and reviews they made on this device into their account
function ob_merge_visitor(string $visitor, array $u): void {
  if (strpos($visitor, 'v_') !== 0) return;
  $to = 'u_' . $u['id'];
  foreach (['orders' => 'list', 'messages' => 'list'] as $col => $f) {
    $from = ob_get($col, $visitor); if (!$from || empty($from[$f])) continue;
    $cur = ob_get($col, $to) ?: [];
    $cur[$f] = array_merge($cur[$f] ?? [], $from[$f]);
    ob_put($col, $to, $cur); ob_del($col, $visitor);
  }
  $from = ob_get('reviews', $visitor);
  if ($from && !empty($from['items'])) { $cur = ob_get('reviews', $to) ?: []; $cur['items'] = ($cur['items'] ?? []) + $from['items']; ob_put('reviews', $to, $cur); ob_del('reviews', $visitor); }
}

// ---------------- review for a reward (link per order: /review.php?o=OB-2001&k=…) ----------------
// Settings are shared with the inventory website (Review requests → Settings), kept in ob_meta 'inv_review_cfg'.
const OB_REVIEW_DEFAULT = ['on' => true, 'delay' => 2, 'reward' => ['type' => 'flat', 'value' => 100, 'min' => 0, 'days' => 30],
  'tpl' => 'Hi {name}, thanks for shopping with Own Beauty BD! How was your order? Review it and get {reward} off your next order: {link}'];
function ob_review_cfg(): array { $v = json_decode((string)(ob_meta_get('inv_review_cfg') ?? ''), true); return is_array($v) ? array_replace_recursive(OB_REVIEW_DEFAULT, $v) : OB_REVIEW_DEFAULT; }
function ob_review_key(): string {
  $k = (string)(ob_meta_get('review_key') ?? '');
  if (strlen($k) < 32) { $k = bin2hex(random_bytes(20)); ob_meta_set('review_key', $k); }
  return $k;
}
function ob_review_sig(string $oid): string { return substr(hash_hmac('sha256', $oid, ob_review_key()), 0, 12); }
function ob_review_link(string $oid): string { return rtrim(SITE_URL, '/') . '/review.php?o=' . rawurlencode($oid) . '&k=' . ob_review_sig($oid); }
function ob_reward_text(array $r): string { $v = (float)($r['value'] ?? 0); return ($r['type'] ?? '') === 'percent' ? rtrim(rtrim(number_format($v, 1), '0'), '.') . '%' : (($r['type'] ?? '') === 'ship' ? 'free delivery' : 'Tk ' . number_format($v)); }
