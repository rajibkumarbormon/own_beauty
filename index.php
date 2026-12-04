<?php
// Own Beauty — serves the shop page and adds the marketing / tracking tags chosen in Admin → Website Tracking Setup.
$html = (string)@file_get_contents(__DIR__ . '/index.html');
// The page's big style and app code go in their own files, named by their content, so browsers keep them
// for a year and only download them again after an update. If the files cannot be written, the page stays as it is.
function ob_split_assets(string $html): string {
  $a = strpos($html, '<style>'); $b = $a === false ? false : strpos($html, '</style>', $a);
  $m = '<script src="/ob-runtime.js?v=seo1"></script>';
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
    $am['external_id'] = hash('sha256', strtolower(ob_uid()));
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
$extra = (string)($t['head'] ?? '');
if ($extra !== '' && strlen($extra) < 20000) $head .= $extra . "\n";
if ($head && ($hp = stripos($html, '</head>')) !== false) $html = substr_replace($html, $head, $hp, 0);   // plain insert: the code may hold \ and $ signs
if ($gtm) $html = preg_replace('#<body([^>]*)>#i', '<body$1><noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . $gtm . '" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>', $html, 1) ?? $html;
echo $html;
