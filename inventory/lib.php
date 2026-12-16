<?php
// Own Beauty Inventory: shared helpers. Do not open this file in the browser.
// One panel: this folder is the inventory app (first built in rajibkumarbormon/ownbeauty_inventory), now kept and updated here in
// own_beauty/inventory/ and shown inside the shop admin (Admin → Inventory). It uses the shop's login session; change it here, not in the old repo.
if (!defined('INV')) { http_response_code(404); exit; }

// ---------------- settings ----------------
// 1) config.php in this folder, if there is one (see config.sample.php)
// 2) otherwise the shop's own config.php, found next to this folder (…/public_html/config.php), so there is nothing to fill in
// Inside the shop (public_html/inventory): the shop's own config.php one folder up.
if (is_file(dirname(__DIR__) . '/config.php') && is_file(dirname(__DIR__) . '/notify.php')) { if (!defined('DB_DSN')) require dirname(__DIR__) . '/config.php'; if (!defined('SHOP_DIR')) define('SHOP_DIR', dirname(__DIR__)); }
elseif (is_file(__DIR__ . '/config.php')) require __DIR__ . '/config.php';
else foreach ([dirname(__DIR__) . '/public_html', dirname(__DIR__, 2) . '/public_html'] as $shop) {
  if (is_file("$shop/config.php")) { require "$shop/config.php"; if (!defined('SHOP_DIR')) define('SHOP_DIR', $shop); break; }
}
if (!defined('DB_DSN')) {
  http_response_code(503); header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><div style="font:16px/1.5 system-ui,sans-serif;max-width:560px;margin:40px auto;padding:24px">'
    . '<h1 style="color:#A8235A">Inventory is not connected yet</h1><p>The shop\'s database settings were not found. Copy <b>config.sample.php</b> to <b>config.php</b> in this folder and fill it in (see INSTALL-BANGLA.txt).</p></div>';
  exit;
}
if (!defined('SHOP_URL')) define('SHOP_URL', 'https://ownbeauty.com.bd');
if (!defined('SHOP_DIR')) define('SHOP_DIR', '');
const INV_REPO = 'rajibkumarbormon/ownbeauty_inventory';
const INV_BRANCH = 'main';
const INV_LOW = 10;   // this many or fewer = low stock
const INV_TYPES = ['in' => 'Stock in', 'out' => 'Stock out', 'sale' => 'Sold (offline)', 'damage' => 'Damaged / expired', 'return' => 'Customer return', 'adjust' => 'Count correction', 'purchase' => 'Purchase', 'order' => 'Online order', 'unorder' => 'Order cancelled (back in stock)'];
const INV_ORDER_STATUSES = ['Pending', 'Confirmed', 'Shipped', 'Delivered', 'Cancelled'];
const INV_SCHEMA = '4';

// ---------------- database ----------------
function inv_pdo(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  return $pdo;
}
function inv_mysql(): bool { return inv_pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'; }
function inv_now(): int { return (int) round(microtime(true) * 1000); }

function inv_meta_get(string $k): ?string {
  try { $s = inv_pdo()->prepare('SELECT v FROM ob_meta WHERE k=?'); $s->execute([$k]); $r = $s->fetch(); $s->closeCursor(); return $r ? $r['v'] : null; }
  catch (Throwable $e) { return null; }
}
function inv_meta_set(string $k, string $v): void {
  $sql = inv_mysql() ? 'INSERT INTO ob_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)' : 'INSERT INTO ob_meta (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v';
  inv_pdo()->prepare($sql)->execute([$k, $v]);
}

/** The inventory's own tables. The shop's tables (ob_docs, ob_meta, ob_users) are only read and updated, never changed in shape. */
function inv_schema(): void {
  static $done = false; if ($done) return; $done = true;
  if (inv_meta_get('inv_schema') === INV_SCHEMA) { inv_main_admin(); return; }
  $pdo = inv_pdo();
  if (inv_mysql()) {
    $t = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_moves (id BIGINT AUTO_INCREMENT PRIMARY KEY, pid VARCHAR(191) NOT NULL, type VARCHAR(16) NOT NULL, qty INT NOT NULL, qty_before INT NOT NULL, qty_after INT NOT NULL, cost DECIMAL(12,2) NULL, note VARCHAR(255) NOT NULL DEFAULT '', ref BIGINT NULL, user VARCHAR(80) NOT NULL DEFAULT '', created BIGINT NOT NULL, KEY pid (pid, created), KEY created (created), KEY ref (ref)) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_suppliers (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL DEFAULT '', address VARCHAR(255) NOT NULL DEFAULT '', note VARCHAR(255) NOT NULL DEFAULT '', created BIGINT NOT NULL) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_purchases (id BIGINT AUTO_INCREMENT PRIMARY KEY, supplier_id INT NULL, supplier VARCHAR(120) NOT NULL DEFAULT '', ref VARCHAR(80) NOT NULL DEFAULT '', day VARCHAR(10) NOT NULL, items LONGTEXT NOT NULL, total DECIMAL(12,2) NOT NULL DEFAULT 0, paid DECIMAL(12,2) NOT NULL DEFAULT 0, note VARCHAR(255) NOT NULL DEFAULT '', user VARCHAR(80) NOT NULL DEFAULT '', created BIGINT NOT NULL, KEY supplier_id (supplier_id), KEY day (day)) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_reminders (id BIGINT AUTO_INCREMENT PRIMARY KEY, odoc VARCHAR(191) NOT NULL, oid VARCHAR(64) NOT NULL, pid VARCHAR(191) NOT NULL, pname VARCHAR(255) NOT NULL DEFAULT '', qty INT NOT NULL DEFAULT 1, cname VARCHAR(120) NOT NULL DEFAULT '', phone VARCHAR(20) NOT NULL DEFAULT '', delivered BIGINT NOT NULL, days INT NOT NULL, due VARCHAR(10) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'wait', coupon VARCHAR(32) NOT NULL DEFAULT '', sent_at BIGINT NULL, sent_via VARCHAR(12) NOT NULL DEFAULT '', sent_n INT NOT NULL DEFAULT 0, re_oid VARCHAR(64) NOT NULL DEFAULT '', re_total DECIMAL(12,2) NOT NULL DEFAULT 0, re_at BIGINT NULL, note VARCHAR(255) NOT NULL DEFAULT '', user VARCHAR(80) NOT NULL DEFAULT '', created BIGINT NOT NULL, UNIQUE KEY oidpid (oid, pid), KEY due (status, due), KEY phone (phone)) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_reviews (id BIGINT AUTO_INCREMENT PRIMARY KEY, odoc VARCHAR(191) NOT NULL, oid VARCHAR(64) NOT NULL, phone VARCHAR(20) NOT NULL DEFAULT '', cname VARCHAR(120) NOT NULL DEFAULT '', delivered BIGINT NOT NULL, due VARCHAR(10) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'wait', sent_at BIGINT NULL, sent_via VARCHAR(12) NOT NULL DEFAULT '', sent_n INT NOT NULL DEFAULT 0, coupon VARCHAR(32) NOT NULL DEFAULT '', reviewed_at BIGINT NULL, user VARCHAR(80) NOT NULL DEFAULT '', created BIGINT NOT NULL, UNIQUE KEY oid (oid), KEY due (status, due)) $t");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_offers (id BIGINT AUTO_INCREMENT PRIMARY KEY, phone VARCHAR(20) NOT NULL, cname VARCHAR(120) NOT NULL DEFAULT '', kind VARCHAR(12) NOT NULL, coupon VARCHAR(32) NOT NULL DEFAULT '', via VARCHAR(12) NOT NULL DEFAULT '', sent_at BIGINT NOT NULL, re_oid VARCHAR(64) NOT NULL DEFAULT '', re_total DECIMAL(12,2) NOT NULL DEFAULT 0, re_at BIGINT NULL, user VARCHAR(80) NOT NULL DEFAULT '', KEY phone (phone), KEY sent (sent_at)) $t");
  } else {
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_moves (id INTEGER PRIMARY KEY AUTOINCREMENT, pid TEXT NOT NULL, type TEXT NOT NULL, qty INTEGER NOT NULL, qty_before INTEGER NOT NULL, qty_after INTEGER NOT NULL, cost REAL NULL, note TEXT NOT NULL DEFAULT '', ref INTEGER NULL, user TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS inv_moves_pid ON inv_moves (pid, created)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_suppliers (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, phone TEXT NOT NULL DEFAULT '', address TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_purchases (id INTEGER PRIMARY KEY AUTOINCREMENT, supplier_id INTEGER NULL, supplier TEXT NOT NULL DEFAULT '', ref TEXT NOT NULL DEFAULT '', day TEXT NOT NULL, items TEXT NOT NULL, total REAL NOT NULL DEFAULT 0, paid REAL NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '', user TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_reminders (id INTEGER PRIMARY KEY AUTOINCREMENT, odoc TEXT NOT NULL, oid TEXT NOT NULL, pid TEXT NOT NULL, pname TEXT NOT NULL DEFAULT '', qty INTEGER NOT NULL DEFAULT 1, cname TEXT NOT NULL DEFAULT '', phone TEXT NOT NULL DEFAULT '', delivered INTEGER NOT NULL, days INTEGER NOT NULL, due TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'wait', coupon TEXT NOT NULL DEFAULT '', sent_at INTEGER NULL, sent_via TEXT NOT NULL DEFAULT '', sent_n INTEGER NOT NULL DEFAULT 0, re_oid TEXT NOT NULL DEFAULT '', re_total REAL NOT NULL DEFAULT 0, re_at INTEGER NULL, note TEXT NOT NULL DEFAULT '', user TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, UNIQUE (oid, pid))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_reviews (id INTEGER PRIMARY KEY AUTOINCREMENT, odoc TEXT NOT NULL, oid TEXT NOT NULL, phone TEXT NOT NULL DEFAULT '', cname TEXT NOT NULL DEFAULT '', delivered INTEGER NOT NULL, due TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'wait', sent_at INTEGER NULL, sent_via TEXT NOT NULL DEFAULT '', sent_n INTEGER NOT NULL DEFAULT 0, coupon TEXT NOT NULL DEFAULT '', reviewed_at INTEGER NULL, user TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, UNIQUE (oid))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inv_offers (id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT NOT NULL, cname TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL, coupon TEXT NOT NULL DEFAULT '', via TEXT NOT NULL DEFAULT '', sent_at INTEGER NOT NULL, re_oid TEXT NOT NULL DEFAULT '', re_total REAL NOT NULL DEFAULT 0, re_at INTEGER NULL, user TEXT NOT NULL DEFAULT '')");
  }
  inv_meta_set('inv_schema', INV_SCHEMA); inv_main_admin();
}
/** The next number of a sequence kept in ob_meta 'seq_<name>' (the shop numbers its orders the same way: OB-2001, OB-2002 …). */
function inv_next_seq(string $name, int $start): int {
  $pdo = inv_pdo(); $k = 'seq_' . $name;
  if (inv_mysql()) {
    $pdo->prepare("INSERT INTO ob_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = LAST_INSERT_ID(CAST(v AS UNSIGNED) + 1)")->execute([$k, (string)$start]);
    $n = (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn(); return $n > 0 ? $n : $start;
  }
  $pdo->exec('BEGIN IMMEDIATE');
  try { $v = inv_meta_get($k); $n = $v === null ? $start : (int)$v + 1; inv_meta_set($k, (string)$n); $pdo->exec('COMMIT'); return $n; }
  catch (Throwable $e) { $pdo->exec('ROLLBACK'); throw $e; }
}
/** The shop runs the wholesale auto sync while people visit it: it finds this folder through the shared database. */
function inv_remember_dir(): void { if (inv_meta_get('inv_dir') !== __DIR__) inv_meta_set('inv_dir', __DIR__); }

// ---------------- the shop's documents (products, purchase prices) ----------------
function inv_doc(string $col, string $id): ?array {
  $s = inv_pdo()->prepare('SELECT data FROM ob_docs WHERE col=? AND id=?'); $s->execute([$col, $id]); $r = $s->fetch(); $s->closeCursor();
  return $r ? (json_decode($r['data'], true) ?: []) : null;
}
/** every document of one collection: id => data */
function inv_docs(string $col): array {
  $s = inv_pdo()->prepare('SELECT id, data FROM ob_docs WHERE col=?'); $s->execute([$col]); $out = [];
  foreach ($s as $r) $out[$r['id']] = json_decode($r['data'], true) ?: [];
  return $out;
}
function inv_doc_put(string $col, string $id, array $data): void {
  $sql = inv_mysql()
    ? 'INSERT INTO ob_docs (col,id,data,updated) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE data=VALUES(data), updated=VALUES(updated)'
    : 'INSERT INTO ob_docs (col,id,data,updated) VALUES (?,?,?,?) ON CONFLICT(col,id) DO UPDATE SET data=excluded.data, updated=excluded.updated';
  inv_pdo()->prepare($sql)->execute([$col, $id, json_encode($data, JSON_UNESCAPED_UNICODE), inv_now()]);
  inv_shop_changed($col);
}
/** Tell the shop something changed: its open pages reload the collection, and product pages are made again (shop page cache). */
function inv_shop_changed(string $col): void {
  inv_meta_set('v_' . $col, (string) inv_now());
  if ($col === 'products' && SHOP_DIR !== '') { $f = rtrim(SHOP_DIR, '/') . '/cache/pages/.stamp'; if (is_dir(dirname($f))) @touch($f); }
}
/** Prices changed here must not be put back by the shop's "Update website" (the shop keeps a list of fields changed by hand). */
function inv_mark_edited(string $pid, array $fields): void {
  if (strlen($pid) > 61 || !$fields) return;
  $ed = json_decode((string)(inv_meta_get('pe_' . $pid) ?? ''), true) ?: [];
  foreach ($fields as $f) $ed[$f] = 1;
  inv_meta_set('pe_' . $pid, json_encode($ed));
}
function inv_name(array $p): string {
  $n = trim((string)($p['n'] ?? '')); $b = trim((string)($p['b'] ?? ''));
  return $b !== '' && stripos($n, $b) === false ? "$b $n" : $n;
}

/**
 * Change one product's quantity and write it in the history, in one step (two people saving at once never lose a count).
 * $mode 'add': $qty is added (negative takes away). 'set': the quantity becomes $qty.
 * Returns [before, after].
 */
function inv_stock(string $pid, string $mode, int $qty, string $type, string $note = '', ?int $ref = null, ?float $cost = null, ?array $alsoSet = null, int $sold = 0, bool $clamp = false): array {
  $pdo = inv_pdo(); $my = inv_mysql();
  $pdo->exec($my ? 'START TRANSACTION' : 'BEGIN IMMEDIATE');
  try {
    $s = $pdo->prepare('SELECT data FROM ob_docs WHERE col=? AND id=?' . ($my ? ' FOR UPDATE' : '')); $s->execute(['products', $pid]); $r = $s->fetch(); $s->closeCursor();
    if (!$r) throw new RuntimeException('Product not found');
    $p = json_decode($r['data'], true) ?: [];
    $before = (int)($p['stock'] ?? 0);
    $after = $mode === 'set' ? $qty : $before + $qty;
    if ($after < 0 && $clamp) $after = 0;
    if ($after < 0) throw new RuntimeException(inv_name($p) . ": only $before in stock, cannot take away " . abs($qty));
    $p['stock'] = $after;
    if (!empty($p['wsOut'])) unset($p['wsOut']);   // a quantity set by hand ends the "out at wholesale" hold
    if ($alsoSet) $p = array_merge($p, $alsoSet);
    if ($sold) $p['sold'] = max(0, (int)($p['sold'] ?? 0) + $sold);
    $pdo->prepare('UPDATE ob_docs SET data=?, updated=? WHERE col=? AND id=?')->execute([json_encode($p, JSON_UNESCAPED_UNICODE), inv_now(), 'products', $pid]);
    if ($after !== $before || $type !== 'adjust')
      $pdo->prepare('INSERT INTO inv_moves (pid,type,qty,qty_before,qty_after,cost,note,ref,user,created) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$pid, $type, $after - $before, $before, $after, $cost, mb_substr($note, 0, 250), $ref, inv_user_label(), inv_now()]);
    $pdo->exec('COMMIT');
  } catch (Throwable $e) { $pdo->exec('ROLLBACK'); throw $e; }
  inv_shop_changed('products');
  return [$before, $after];
}
/** Purchase price lives in the shop's private "inv" collection, as the shop's own inventory page keeps it. */
function inv_set_cost(string $pid, ?float $cost): void {
  $iv = inv_doc('inv', $pid) ?? [];
  if ($cost === null) unset($iv['cost'], $iv['costAt'], $iv['costBy']);
  else { $iv['cost'] = round($cost, 2); $iv['costAt'] = time(); $iv['costBy'] = 'inventory'; }
  inv_doc_put('inv', $pid, $iv);
}

/** Barcode of a product (kept with its purchase price, in the shop's private "inv" collection). '' removes it. One barcode = one product. */
function inv_set_barcode(string $pid, string $code): void {
  $code = trim(preg_replace('/\s+/', '', $code));
  if ($code !== '' && !preg_match('/^[A-Za-z0-9\-._\/+]{3,64}$/', $code)) throw new RuntimeException("Barcode \"$code\" has letters that are not allowed.");
  if ($code !== '') foreach (inv_docs('inv') as $id => $iv) if ((string)$id !== $pid && (string)($iv['bc'] ?? '') === $code) {
    $o = inv_doc('products', (string)$id); throw new RuntimeException("Barcode $code already belongs to " . ($o ? inv_name($o) : $id) . '.');
  }
  $iv = inv_doc('inv', $pid) ?? [];
  if ($code === '') unset($iv['bc']); else $iv['bc'] = $code;
  inv_doc_put('inv', $pid, $iv);
}

// ---------------- staff permissions (shared with the shop: ob_meta 'staff_perms') ----------------
/** Same lists as the shop's lib.php: {"<user id>": {"shop": "all"|[keys], "inv": "all"|[keys]}}. No entry = full access; owners always full. */
const INV_PERMS = ['orders' => 'Orders', 'customers' => 'Customers (VIP & win-back)', 'reorder' => 'Re-order reminders', 'stock' => 'Stock & prices, barcode scan',
  'purchases' => 'Purchases & suppliers', 'wholesale' => 'Wholesale sync', 'reports' => 'Reports & stock history'];
const INV_SHOP_PERMS = ['dashboard' => 'Dashboard & sales reports', 'orders' => 'Orders', 'coupons' => 'Coupons', 'sms' => 'SMS management',
  'products' => 'Products, import & reviews', 'design' => 'Categories, home page & pages', 'customers' => 'Customers & messages', 'settings' => 'Store settings, chat & tracking'];
const INV_MAIN_ADMIN = 'ownbeautybd@gmail.com';
function inv_perms_all(): array { return json_decode((string)(inv_meta_get('staff_perms') ?? ''), true) ?: []; }
function inv_perms(?array $u): array {
  if (!$u || !in_array($u['role'] ?? '', ['owner', 'admin'], true)) return ['shop' => [], 'inv' => []];
  $all = ['shop' => array_keys(INV_SHOP_PERMS), 'inv' => array_keys(INV_PERMS)];
  if ($u['role'] === 'owner') return $all;
  $p = inv_perms_all()[(string)$u['id']] ?? null; if (!is_array($p)) return $all;
  foreach (['shop' => INV_SHOP_PERMS, 'inv' => INV_PERMS] as $site => $keys)
    $all[$site] = ($p[$site] ?? 'all') === 'all' ? array_keys($keys) : array_values(array_intersect(array_keys($keys), (array)$p[$site]));
  return $all;
}
function inv_can(string ...$k): bool { return (bool)array_intersect($k, inv_perms(inv_user())['inv']); }
function inv_is_owner(): bool { $u = inv_user(); return $u && $u['role'] === 'owner'; }
function inv_perms_save(int $id, $shop, $inv): void {
  $clean = fn($v, $keys) => $v === 'all' ? 'all' : array_values(array_intersect(array_keys($keys), (array)$v));
  $all = inv_perms_all(); $all[(string)$id] = ['shop' => $clean($shop, INV_SHOP_PERMS), 'inv' => $clean($inv, INV_PERMS)];
  inv_meta_set('staff_perms', json_encode($all));
}
/** Once (shared flag with the shop): the main administrator email gets full owner access. */
function inv_main_admin(): void {
  if (inv_meta_get('main_admin_set') === INV_MAIN_ADMIN) return;
  $pdo = inv_pdo(); $s = $pdo->prepare('SELECT * FROM ob_users WHERE email=?'); $s->execute([INV_MAIN_ADMIN]); $u = $s->fetch(); $s->closeCursor();
  if ($u) $pdo->prepare("UPDATE ob_users SET role='owner', active=1 WHERE id=?")->execute([$u['id']]);
  else {
    $s = $pdo->query("SELECT id FROM ob_users WHERE role='owner' AND (email IS NULL OR email='') ORDER BY id LIMIT 1"); $o = $s->fetch(); $s->closeCursor();
    if ($o) $pdo->prepare('UPDATE ob_users SET email=? WHERE id=?')->execute([INV_MAIN_ADMIN, $o['id']]);
    else $pdo->prepare('INSERT INTO ob_users (role,name,email,pass,created) VALUES (?,?,?,?,?)')->execute(['owner', 'Own Beauty BD', INV_MAIN_ADMIN, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), inv_now()]);
  }
  inv_meta_set('main_admin_set', INV_MAIN_ADMIN);
}
function inv_mail(string $to, string $subject, string $text): bool {
  $host = parse_url(SHOP_URL, PHP_URL_HOST) ?: 'localhost';
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, "From: Own Beauty BD <noreply@$host>\r\nContent-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0");
}
function inv_self_url(): string {
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'inventory.ownbeauty.com.bd') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\') . '/';
}
/** "Forgot password": a one-hour link by email (same reset columns as the shop's accounts). */
function inv_send_reset(array $u): void {
  if (empty($u['email'])) return;
  $tok = bin2hex(random_bytes(24));
  inv_pdo()->prepare('UPDATE ob_users SET reset_hash=?, reset_exp=? WHERE id=?')->execute([hash('sha256', $tok), time() + 3600, $u['id']]);
  inv_mail($u['email'], 'Reset your Own Beauty Inventory password', "Hello " . ($u['name'] ?: '') . ",\n\nSomeone asked to reset the password of your Own Beauty BD staff account.\nOpen this link within 1 hour to choose a new password:\n\n" . inv_self_url() . "reset.php?t=$tok\n\nThe new password works on both the inventory and the shop admin.\nIf you didn't ask for this, ignore this email; your password stays the same.\n\nOwn Beauty BD");
}

// ---------------- sign in (the shop's owner and admin accounts) ----------------
function inv_session(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  // one panel: the inventory is part of the shop admin and uses the shop's login session (ob_sess)
  session_name('ob_sess');
  session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
  session_start();
  if (empty($_SESSION['inv_csrf'])) $_SESSION['inv_csrf'] = bin2hex(random_bytes(16));
  session_write_close();   // read-only from here on, so a long wholesale sync never blocks the shop admin
}
function inv_user(): ?array {
  static $u = false; if ($u !== false) return $u;
  inv_session(); $u = null;
  if (empty($_SESSION['ob_uid_user'])) return null;
  $s = inv_pdo()->prepare('SELECT * FROM ob_users WHERE id=?'); $s->execute([(int)$_SESSION['ob_uid_user']]); $r = $s->fetch(); $s->closeCursor();
  if (!$r || !$r['active'] || !in_array($r['role'], ['owner', 'admin'], true) || ($_SESSION['ob_pw'] ?? '') !== substr(hash('sha256', $r['pass']), 0, 16) || !inv_perms($r)['inv']) { return null; }
  return $u = $r;
}
function inv_user_label(): string { $u = inv_user(); return $u ? (string)($u['name'] ?: $u['username'] ?: $u['email'] ?: ('#' . $u['id'])) : 'system'; }
function inv_ip(): string { return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0'; }
function inv_rate_hit(string $key, int $max, int $seconds): bool {
  $k = 'rl_inv_' . md5($key); $now = time(); $v = inv_meta_get($k);
  [$n, $t] = $v ? array_map('intval', explode('|', $v)) : [0, $now];
  if ($now - $t > $seconds) { $n = 0; $t = $now; }
  $n++; inv_meta_set($k, "$n|$t");
  return $n > $max;
}
// Logging in happens on the shop's own login page (/login.php); the inventory reads that session.
function inv_csrf(): string { inv_session(); return (string)($_SESSION['inv_csrf'] ?? ''); }

function inv_json($x, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($x, JSON_UNESCAPED_UNICODE);
  exit;
}
/** Send the answer now and go on working (the browser does not wait). */
function inv_json_then($x, callable $after): void {
  ignore_user_abort(true);
  $body = json_encode($x, JSON_UNESCAPED_UNICODE);
  http_response_code(200); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('Content-Length: ' . strlen($body)); header('Connection: close');
  echo $body;
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) litespeed_finish_request(); else { @ob_end_flush(); @flush(); }
  try { $after(); } catch (Throwable $e) { error_log('Own Beauty Inventory (after answer): ' . $e->getMessage()); }
  exit;
}
function inv_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

/** A website message (the shop's "messages" collection) gets a steady key, so it can be marked as answered. */
function inv_msg_key(string $doc, array $m): string { return substr(sha1($doc . '|' . ($m['date'] ?? '') . '|' . ($m['phone'] ?? '') . '|' . ($m['text'] ?? '')), 0, 16); }
/** How many website messages nobody has answered yet. */
function inv_msg_new(): int {
  $done = json_decode((string)inv_meta_get('inv_msg_done'), true) ?: []; $n = 0;
  foreach (inv_docs('messages') as $doc => $d) foreach ((array)($d['list'] ?? []) as $m) if (is_array($m) && !isset($done[inv_msg_key((string)$doc, $m)])) $n++;
  return $n;
}
