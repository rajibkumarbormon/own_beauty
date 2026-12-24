<?php
// Own Beauty — serves the shop page and adds the marketing / tracking tags chosen in Admin → Website Tracking Setup.

// ---- Page cache: visitors who are not signed in (and Google) get a ready copy of the page, made at most 10 minutes ago.
// That skips the database, so the page starts loading in a fraction of the time. A copy is thrown away as soon as a
// product, description, setting, page or review is saved (lib.php touches cache/pages/.stamp) or the website is updated.
function ob_pc_file(): string {
  if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) return '';
  if (!empty($_COOKIE['ob_sess']) && preg_match('/^[A-Za-z0-9,-]{20,128}$/', (string)$_COOKIE['ob_sess'])) {
    // a session cookie alone does not mean signed in: look (read only, no database) whether a customer is signed in
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('ob_sess'); session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    @session_start(['read_and_close' => true, 'use_strict_mode' => false]);
    $in = !empty($_SESSION['ob_uid_user']) || !empty($_SESSION['ob_admin']); $_SESSION = [];
    if ($in) return '';
  } elseif (!empty($_COOKIE['ob_sess'])) return '';
  $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
  if ($path === '' || strlen($path) > 300 || preg_match('#^/(admin|order-complete|cart|checkout|account|wishlist|track-order)(/|$)#', $path)) return '';
  parse_str((string)($_SERVER['QUERY_STRING'] ?? ''), $q);   // ad click tags do not change the page
  foreach (array_keys($q) as $k) if (preg_match('/^(utm_[a-z_]+|fbclid|gclid|gbraid|wbraid|dclid|ttclid|msclkid|twclid|li_fat_id|_gl|srsltid|mc_[a-z]+|igshid|ref)$/i', (string)$k)) unset($q[$k]);
  if ($q) return '';
  return __DIR__ . '/cache/pages/' . md5($path) . '.gz';
}
function ob_pc_fresh(string $f): bool {
  $t = @filemtime($f);
  if (!$t || $t < time() - 600) return false;
  foreach (['cache/pages/.stamp', 'index.html', 'index.php', 'seo.php', 'seo-page.php', 'lib.php', 'subcats.json', 'bn.json', 'pics.json', 'brands.json', 'products.json'] as $x)
    if ((int)@filemtime(__DIR__ . '/' . $x) >= $t) return false;
  return true;
}
// the visitor id for Meta advanced matching is per visitor, so the saved copy holds a placeholder (same cookie as ob_uid() in lib.php)
function ob_pc_xid(string $h): string {
  if (strpos($h, '__OB_XID__') === false) return $h;
  $c = (string)($_COOKIE['ob_uid'] ?? '');
  if (!preg_match('/^v_[A-Za-z0-9]{22}$/', $c)) {
    $c = 'v_' . substr(strtr(base64_encode(random_bytes(18)), '+/=', 'xyz'), 0, 22);
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie('ob_uid', $c, ['expires' => time() + 60 * 60 * 24 * 730, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE['ob_uid'] = $c;
  }
  return str_replace('__OB_XID__', hash('sha256', strtolower($c)), $h);
}
function ob_pc_save(string $f, string $html): void {
  $d = dirname($f);
  if (!is_dir($d) && !@mkdir($d, 0755, true)) return;
  $top = dirname($d) . '/.htaccess';   // never serve the cache folder directly
  if (!is_file($top)) @file_put_contents($top, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
  $z = gzencode($html, 5); if ($z === false) return;
  $tmp = $f . '.' . getmypid() . '.tmp';
  if (@file_put_contents($tmp, $z) !== strlen($z) || !@rename($tmp, $f)) { @unlink($tmp); return; }
  if (mt_rand(1, 200) === 1) foreach ((array)glob($d . '/*.gz') as $o) if (@filemtime($o) < time() - 3600) @unlink($o);   // tidy old copies now and then
}
$OBC = ob_pc_file();
if ($OBC !== '' && ob_pc_fresh($OBC) && ($z = @file_get_contents($OBC)) !== false && ($page = @gzdecode($z)) !== false && $page !== '') {
  header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-cache'); header('X-OB-Cache: HIT');
  echo ob_pc_xid($page);
  exit;
}
$html = (string)@file_get_contents(__DIR__ . '/index.html');
// The page's big style and app code go in their own files, named by their content, so browsers keep them
// for a year and only download them again after an update. If the files cannot be written, the page stays as it is.
function ob_split_assets(string $html): string {
  $a = strpos($html, "\n<style>\n"); $a = $a === false ? false : $a + 1;   // the page's own style, not the small one inside <noscript>
  $b = $a === false ? false : strpos($html, '</style>', $a);
  $m = '<script src="/ob-runtime.js?v=2"></script>';
  $c = strpos($html, $m); $c = $c === false ? false : strpos($html, '<script>', $c);
  $d = $c === false ? false : strpos($html, '</script>', $c);
  if ($a === false || $b === false || $c === false || $d === false || $c < $b) return $html;
  $css = substr($html, $a + 7, $b - $a - 7); $js = substr($html, $c + 8, $d - $c - 8);
  if (strlen($css) < 1000 || strlen($js) < 1000) return $html;
  $h = substr(md5($css . "\n" . $js), 0, 10); $dir = __DIR__ . '/assets';
  foreach (['css' => $css, 'js' => $js] as $ext => $body) {
    $f = "$dir/app-$h.$ext";
    if (is_file($f) && filesize($f) === strlen($body)) continue;
    if (!is_dir($dir) && !@mkdir($dir, 0755)) return $html;
    $tmp = "$f." . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $body) !== strlen($body) || !@rename($tmp, $f)) { @unlink($tmp); return $html; }
    foreach ((array)glob("$dir/app-*.$ext") as $old) if ($old !== $f && filemtime($old) < time() - 86400) @unlink($old);
  }
  return substr($html, 0, $a) . "<link rel=\"stylesheet\" href=\"/assets/app-$h.css\">\n<link rel=\"preload\" as=\"script\" href=\"/assets/app-$h.js\">"
    . substr($html, $b + 8, $c - $b - 8) . "<script src=\"/assets/app-$h.js\"></script>" . substr($html, $d + 9);
}
$html = ob_split_assets($html);
require __DIR__ . '/seo.php';
$st = seo_store();
// The shop's product list and settings start loading together with the page (window.OB_PL, window.OB_BOOT), so the products
// do not wait for the page, then the app, then the sign-in check. The list is a plain file named by its version: browsers and
// Cloudflare keep it, and a changed product gives it a new name. ob-runtime.js asks the server once afterwards if anything is newer.
function ob_boot(): string {
  if (!$GLOBALS['seo_db'] || preg_match('#^/admin(/|$)#', (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH))) return '';
  try {
    $boot = [];
    foreach (['config/home', 'config/store'] as $k) { [$c, $id] = explode('/', $k); $boot[$k] = ob_doc_out(ob_get($c, $id)); }
    foreach (['pages', 'reviews'] as $c) { $x = ob_col_out($c); if (strlen((string)json_encode($x, JSON_UNESCAPED_UNICODE)) < 30000) $boot[$c] = $x; }
    $js = 'window.OB_BOOT=' . json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    $v = ob_meta_get('v_products') ?? '0'; $dir = __DIR__ . '/assets'; $n = 'list-' . substr(md5('1|' . $v), 0, 10) . '.js'; $f = "$dir/$n";
    if (!is_file($f)) {
      if (!is_dir($dir)) @mkdir($dir, 0755);
      $body = json_encode(ob_col_out('products'), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); $tmp = "$f." . getmypid() . '.tmp';
      if (@file_put_contents($tmp, $body) !== strlen($body) || !@rename($tmp, $f)) { @unlink($tmp); $n = ''; }
      foreach ((array)glob("$dir/list-*") as $old) if ($old !== $f && @filemtime($old) < time() - 1800) @unlink($old);   // pages are kept 10 minutes at most
    }
    if ($n !== '') $js .= ';window.OB_PL=fetch("/assets/' . $n . '").then(function(r){if(!r.ok)throw new Error("list");return r.json()});OB_PL.catch(function(){})';
    return "<script>$js</script>\n";
  } catch (Throwable $e) { return ''; }   // the page then loads everything the usual way
}
// after the style sheet: the page's look comes first, then the list
if (($obBoot = ob_boot()) !== '' && ($tp = strpos($html, '</head>')) !== false) $html = substr_replace($html, $obBoot, $tp, 0);
$t = is_array($st['track'] ?? null) ? $st['track'] : [];
require __DIR__ . '/seo-page.php';
$v = function (string $k, string $re) use ($t): string { $x = trim((string)($t[$k] ?? '')); return preg_match($re, $x) ? $x : ''; };
$gtm = $v('gtm', '/^GTM-[A-Z0-9]{4,12}$/'); $ga4 = $v('ga4', '/^G-[A-Z0-9]{4,15}$/'); $px = $v('pixel', '/^\d{6,20}$/');
$clar = $v('clarity', '/^[a-z0-9]{6,20}$/'); $tt = $v('tiktok', '/^[A-Z0-9]{10,30}$/');
$meta = ['facebook-domain-verification' => $v('fbverify', '/^[a-z0-9]{10,60}$/'), 'google-site-verification' => $v('gsc', '/^[A-Za-z0-9_-]{10,80}$/'), 'msvalidate.01' => $v('bing', '/^[A-F0-9]{20,40}$/')];
$head = '';
foreach ($meta as $n => $c) if ($c) $head .= "<meta name=\"$n\" content=\"$c\">\n";
if ($gtm) $head .= "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','$gtm');</script>\n";
if ($ga4) $head .= "<script async src=\"https://www.googletagmanager.com/gtag/js?id=$ga4\"></script><script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config','$ga4',{send_page_view:false});</script>\n";
// Advanced matching: Meta hashes these in the browser before sending; better matching = more sales counted, cheaper ads
if ($px) {
  $am = [];
  if ($GLOBALS['seo_db']) {
    $am['external_id'] = $OBC !== '' ? '__OB_XID__' : hash('sha256', strtolower(ob_uid()));
    if (!empty($_COOKIE['ob_sess']) && ($u = ob_current_user())) {
      if (!empty($u['email'])) $am['em'] = strtolower(trim($u['email']));
      if (($ph = ob_norm_phone((string)($u['phone'] ?? ''))) !== '') $am['ph'] = '88' . $ph;
      $nm = preg_split('/\s+/', trim((string)($u['name'] ?? ''))); if ($nm[0] !== '') { $am['fn'] = mb_strtolower($nm[0]); if (count($nm) > 1) $am['ln'] = mb_strtolower(end($nm)); }
    }
  }
  $head .= '<script>function ob_am(){var a=' . json_encode($am, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ',p;a.country="bd";try{p=JSON.parse(localStorage.getItem("ob_profile")||"null")}catch(e){}'
    . 'if(p){var d=String(p.phone||"").replace(/\D/g,"");if(/^01[3-9]\d{8}$/.test(d))d="88"+d;if(!a.ph&&/^8801[3-9]\d{8}$/.test(d))a.ph=d;'
    . 'if(!a.em&&/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i.test(p.email||""))a.em=String(p.email).trim().toLowerCase();'
    . 'var n=String(p.name||"").trim().toLowerCase().split(/\s+/);if(!a.fn&&n[0]){a.fn=n[0];if(n.length>1)a.ln=n[n.length-1]}'
    . 'var c=String(p.district||"").trim().split(/\s+/)[0].toLowerCase().replace(/[^a-z]/g,"");if(c)a.ct=c}return a}</script>' . "\n";
}
if ($px) $head .= "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','$px',ob_am());</script>\n";
if ($clar) $head .= "<script>(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};t=l.createElement(r);t.async=1;t.src='https://www.clarity.ms/tag/'+i;y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})(window,document,'clarity','script','$clar');</script>\n";
if ($tt) $head .= "<script>!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=['page','track','identify','instances','debug','on','off','once','ready','alias','group','enableCookie','disableCookie'];ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.load=function(e){var n='https://analytics.tiktok.com/i18n/pixel/events.js';ttq._i=ttq._i||{};ttq._i[e]=[];ttq._i[e]._u=n;ttq._t=ttq._t||{};ttq._t[e]=+new Date;var s=d.createElement('script');s.async=!0;s.src=n+'?sdkid='+e+'&lib='+t;var a=d.getElementsByTagName('script')[0];a.parentNode.insertBefore(s,a)};ttq.load('$tt');}(window,document,'ttq');</script>\n";
// tell the page that the server-side Conversions API is on, so it also sends view / cart / checkout steps
if ($px && $GLOBALS['seo_db']) { $cc = json_decode((string)(ob_meta_get('capi_cfg') ?? ''), true); if (!empty($cc['on']) && !empty($cc['token'])) $head .= "<script>window.OB_CAPI=1</script>\n"; }
// sub-category rules (subcats.json) for the menu and category pages
$subs = json_decode((string)@file_get_contents(__DIR__ . '/subcats.json'), true);
if (is_array($subs)) { unset($subs['_about']); $head .= '<script>window.OB_SUB=' . json_encode($subs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n"; }
// Bangla words for the product page summary and FAQ (bn.json)
$bn = json_decode((string)@file_get_contents(__DIR__ . '/bn.json'), true);
if (is_array($bn)) { unset($bn['_about']); $head .= '<script>window.OB_BN=' . json_encode($bn, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . "</script>\n"; }
$extra = (string)($t['head'] ?? '');
if ($extra !== '' && strlen($extra) < 20000) $head .= $extra . "\n";
if ($head && ($hp = stripos($html, '</head>')) !== false) $html = substr_replace($html, $head, $hp, 0);   // plain insert: the code may hold \ and $ signs
if ($gtm) $html = preg_replace('#<body([^>]*)>#i', '<body$1><noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . $gtm . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>', $html, 1) ?? $html;
if ($OBC !== '' && $GLOBALS['seo_db'] && http_response_code() === 200) { ob_pc_save($OBC, $html); header('X-OB-Cache: MISS'); }
echo ob_pc_xid($html);
