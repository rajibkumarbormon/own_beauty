<?php
// Own Beauty — shared helpers. Do not open this file in the browser.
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
function ob_now(): int { return (int) round(microtime(true) * 1000); }
function ob_put(string $col, string $id, array $data): void {
  $sql = ob_driver() === 'mysql'
    ? 'INSERT INTO ob_docs (col,id,data,updated) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE data=VALUES(data), updated=VALUES(updated)'
    : 'INSERT INTO ob_docs (col,id,data,updated) VALUES (?,?,?,?) ON CONFLICT(col,id) DO UPDATE SET data=excluded.data, updated=excluded.updated';
  ob_pdo()->prepare($sql)->execute([$col, $id, json_encode($data, JSON_UNESCAPED_UNICODE), ob_now()]);
  ob_meta_set('v_' . $col, (string) ob_now());
}
function ob_get(string $col, string $id): ?array {
  $s = ob_pdo()->prepare('SELECT data FROM ob_docs WHERE col=? AND id=?'); $s->execute([$col, $id]); $r = $s->fetch();
  return $r ? (json_decode($r['data'], true) ?: []) : null;
}
function ob_del(string $col, string $id): void {
  ob_pdo()->prepare('DELETE FROM ob_docs WHERE col=? AND id=?')->execute([$col, $id]);
  ob_meta_set('v_' . $col, (string) ob_now());
}

function ob_session(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  session_name('ob_sess');
  session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
  session_start();
}
function ob_is_admin(): bool { ob_session(); return !empty($_SESSION['ob_admin']); }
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
