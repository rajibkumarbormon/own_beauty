<?php
// Own Beauty BD — gives every address its own Google title, description, share picture and structured data,
// plus a plain-HTML copy of the page content for search engines. Used by index.php only.
if (!defined('OB') || !isset($html)) { http_response_code(404); exit; }

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$seg = trim(rawurldecode($path), '/');
if (preg_match('/^index\.(html|php)$/', $seg)) $seg = '';
$parts = $seg === '' ? [] : explode('/', $seg, 2);
$kind = $parts[0] ?? '';
$arg = $parts[1] ?? '';
// addresses are lower case: /Product/COSRX-Snail… goes to /product/cosrx-snail… (one address per page for Google). Custom pages keep their own spelling.
if ($seg !== '' && strtolower($seg) !== $seg && strtolower($kind) !== 'page') {
  $q = (string)($_SERVER['QUERY_STRING'] ?? '');
  header('Location: /' . implode('/', array_map('rawurlencode', explode('/', strtolower($seg)))) . ($q !== '' ? '?' . $q : ''), true, 301); exit;
}

$SITE = 'Own Beauty BD';
// store settings from Admin, with the same fallbacks as DEFAULT_SETTINGS in index.html
$S = $st + ['hotline' => '01934-237130', 'whatsapp' => '8801934237130', 'email' => 'ownbeautybd@gmail.com', 'facebook' => 'facebook.com/ownbeautybd', 'instagram' => 'instagram.com/ownbeauty.com.bd',
  'tiktok' => '', 'youtube' => '', 'messenger' => '', 'address' => '', 'inside' => 70, 'sub' => 100, 'outside' => 130, 'freeOver' => 2000];
$S_addr = trim((string)$S['address']); if (stripos($S_addr, 'House 00') !== false) $S_addr = '';   // the untouched sample address is not a real one
$home_title = trim((string)($st['seoTitle'] ?? '')) ?: 'Own Beauty BD – Original Korean Skincare & Makeup in Bangladesh';
$home_desc = trim((string)($st['seoDesc'] ?? '')) ?: 'Shop 100% original Korean & global skincare, makeup and hair care in Bangladesh – COSRX, Anua, CeraVe, medicube & more. Cash on delivery all over BD.';
$seo = ['title' => '', 'desc' => $home_desc, 'url' => SEO_SITE . ($seg === '' ? '/' : '/' . implode('/', array_map('rawurlencode', explode('/', $seg)))), 'robots' => 'index,follow', 'img' => SEO_SITE . '/logo.png', 'type' => 'website', 'ld' => [], 'body' => '', 'status' => 200];
$crumbs = function (array $items): array {
  $l = []; foreach ($items as $i => [$name, $url]) $l[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name, 'item' => $url];
  return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $l];
};
$plist = function (array $list, int $max = 60): string {
  $o = ''; $i = 0;
  foreach ($list as $id => $p) { if ($i++ >= $max) break; $o .= '<li><a href="' . seo_e(seo_purl((string)$id)) . '">' . seo_e($p['n'] ?? '') . '</a> — ৳' . seo_e(seo_num($p['p'] ?? 0)) . '</li>'; }
  return $o ? "<ul>$o</ul>" : '';
};
// the products a listing page shows, as structured data (Google reads it as a list of product pages)
$itemlist = function (array $list, string $name, int $max = 30): array {
  $l = []; $i = 0; foreach ($list as $id => $p) { if ($i >= $max) break; $l[] = ['@type' => 'ListItem', 'position' => ++$i, 'url' => seo_purl((string)$id), 'name' => (string)($p['n'] ?? '')]; }
  return ['@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => $name, 'numberOfItems' => count($list), 'itemListElement' => $l];
};
// Info pages: own description and the same text the shop page shows (index.html PAGES), so search engines get it without running JavaScript
$fm = fn($v) => '৳' . number_format((float)$v);
$INFO_DESC = [
  'about' => 'About Own Beauty BD: a Bangladeshi beauty and skincare shop selling 100% original Korean and global products from brands and authorised importers.',
  'contact' => 'Contact Own Beauty BD: hotline, WhatsApp, email and office address. Ask us about products, orders or building a skincare routine.',
  'faq' => 'Answers about original products, delivery time and charges, bKash and Nagad payment, cash on delivery, coupons and choosing skincare at Own Beauty BD.',
  'delivery' => 'Own Beauty BD delivery charges and time inside Dhaka, Dhaka suburbs and outside Dhaka. Free delivery on big orders. Cash on delivery all over Bangladesh.',
  'returns' => 'Own Beauty BD return and refund policy: what to do if an item arrives damaged, leaking or wrong, and when sealed products can be returned.',
  'terms' => 'Terms and conditions of shopping at Own Beauty BD: prices in BDT, order cancellation, offers and coupons.',
  'privacy' => 'Own Beauty BD privacy policy: what customer details we collect, why we collect them and who we share them with.'];
$INFO_BODY = function (string $k) use ($S, $S_addr, $fm): string {
  $in = $S['inside'] ?? 70; $sb = $S['sub'] ?? 100; $out = $S['outside'] ?? 130; $free = $S['freeOver'] ?? 2000;
  switch ($k) {
    case 'about': return '<p>Own Beauty BD is a Bangladeshi beauty and skincare shop. We started because finding genuine products online was hard, and fakes were everywhere.</p><p>Every product we sell comes from the brand or an authorised importer, with batch numbers we can trace. We choose formulas that work in our climate: light sunscreens for humid summers, rich barrier creams for dry winters.</p><p>Our team is happy to help you build a routine. Call us, message us on WhatsApp, or drop by our Dhanmondi office.</p>';
    case 'contact':
      $adr = $S_addr; $wa = preg_replace('/\D/', '', (string)($S['whatsapp'] ?? '8801934237130'));
      return '<p><b>Hotline</b><br>' . seo_e($S['hotline'] ?? '01934-237130') . ' (10am–10pm, every day)</p><p><b>WhatsApp</b><br>+' . seo_e($wa) . '</p><p><b>Email</b><br>' . seo_e($S['email'] ?? 'ownbeautybd@gmail.com') . '</p>'
        . ($adr !== '' ? '<p><b>Office</b><br>' . seo_e($adr) . '</p>' : '');
    case 'faq':
      $qa = [['Are your products original?', 'Yes. We buy only from brands and authorised importers. If you ever receive a product you believe is not authentic, we refund you in full.'],
        ['How long does delivery take?', 'Inside Dhaka 24–48 hours. Dhaka suburbs 2–3 days. Outside Dhaka 2–4 days.'],
        ['How much is delivery?', 'Inside Dhaka ' . $fm($in) . ', suburbs ' . $fm($sb) . ', outside Dhaka ' . $fm($out) . '. Free on orders over ' . $fm($free) . '.'],
        ['Can I pay with bKash or Nagad?', 'Yes. Choose bKash or Nagad at checkout, send money to our number, and enter the transaction ID. Cash on delivery is also available.'],
        ['Can I check the parcel before paying?', 'Yes, you can check the outer packaging and item count in front of the delivery person.'],
        ['How do I use a coupon?', 'Enter the code in your bag or at checkout and press Apply. One coupon per order.'],
        ['How do I know which product suits my skin?', "Use 'Shop by skin concern' on the home page, or message us on WhatsApp with a photo and we'll suggest a routine."]];
      $o = ''; foreach ($qa as [$q, $a]) $o .= '<h2>' . seo_e($q) . '</h2><p>' . seo_e($a) . '</p>'; return $o;
    case 'delivery': return '<table><thead><tr><th>Area</th><th>Charge</th><th>Time</th></tr></thead><tbody><tr><td>Inside Dhaka city</td><td>' . $fm($in) . '</td><td>24–48 hours</td></tr><tr><td>Dhaka suburbs (Gazipur, Narayanganj, Savar, Keraniganj, Tongi)</td><td>' . $fm($sb) . '</td><td>2–3 days</td></tr><tr><td>Outside Dhaka</td><td>' . $fm($out) . '</td><td>2–4 days</td></tr></tbody></table><p>Orders over ' . $fm($free) . ' ship free anywhere in Bangladesh. Orders placed after 6pm are processed the next day. We deliver through trusted courier partners.</p>';
    case 'returns': return '<p>We want you to be happy with every order.</p><ul><li>If an item arrives damaged, leaking or wrong, tell us within <b>3 days</b> with a photo or video of the unboxing. We\'ll send a replacement at no cost.</li><li>Unopened, sealed products can be returned within 7 days. Delivery charges are not refunded.</li><li>For hygiene reasons we cannot accept returns of opened makeup or skincare unless it is faulty.</li><li>Refunds go to your bKash or Nagad within 3–5 working days after we receive the item.</li></ul>';
    case 'privacy': return '<p>We collect your name, phone number and address only to deliver your orders and contact you about them.</p><ul><li>We never sell or share your details with anyone except the courier delivering your parcel.</li><li>Payment transaction IDs are used only to verify your payment.</li><li>You can ask us to delete your details at any time by contacting us.</li></ul>';
    case 'terms': return '<ul><li>Prices are in Bangladeshi Taka (৳) and include VAT.</li><li>We may cancel an order if a product goes out of stock or the price was listed in error. We\'ll refund any advance payment in full.</li><li>Offers and coupons cannot be combined unless stated.</li><li>Product images are for illustration. Packaging may vary by batch.</li></ul>';
  }
  return '';
};
$STATIC = ['shop' => ['Shop all products', 'Shop all original Korean and global skincare, sunscreen, makeup and hair care at Own Beauty BD. Cash on delivery all over Bangladesh.'],
  'offers' => ['Offers & discounts', 'Today\'s beauty deals at Own Beauty BD: original Korean skincare, sunscreen, makeup and hair care at the best price in Bangladesh, with cash on delivery.'],
  'brands' => ['All brands', 'All Korean, Japanese and global beauty brands at Own Beauty BD: COSRX, Anua, CeraVe, Skin1004 and more. 100% original, cash on delivery in Bangladesh.'],
  'bestsellers' => ['Best sellers', 'The most loved skincare, sunscreen and makeup at Own Beauty BD: the products our customers in Bangladesh buy again and again. 100% original, cash on delivery.'],
  'new-arrivals' => ['New arrivals', 'Newly arrived Korean and global skincare, makeup and hair care at Own Beauty BD. Fresh stock, 100% original, with cash on delivery all over Bangladesh.'],
  'blog' => ['Beauty blog', 'Skincare guides, routines and ingredient tips from Own Beauty BD: how to build a routine, choose a sunscreen and care for skin in the Bangladesh climate.'],
  'about' => ['About us', ''], 'contact' => ['Contact us', ''], 'faq' => ['Frequently asked questions', ''], 'delivery' => ['Delivery information', ''],
  'returns' => ['Return & refund policy', ''], 'terms' => ['Terms & conditions', ''], 'privacy' => ['Privacy policy', '']];
$PRIVATE = ['cart' => 'Shopping bag', 'checkout' => 'Checkout', 'account' => 'My account', 'wishlist' => 'Wishlist', 'track-order' => 'Track your order'];
$vis = seo_visible();

if ($seg === '') {
  $seo['title'] = $home_title;
  $org = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => $SITE, 'url' => SEO_SITE . '/', 'logo' => SEO_SITE . '/logo.png'];
  $same = []; foreach (['facebook', 'instagram', 'tiktok', 'youtube'] as $k) { $u = trim((string)($S[$k] ?? '')); if ($u !== '') $same[] = preg_match('#^https?://#', $u) ? $u : 'https://' . $u; }
  if ($same) $org['sameAs'] = $same;
  if (trim((string)$S['email']) !== '') $org['email'] = trim((string)$S['email']);
  if ($S_addr !== '') $org['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $S_addr, 'addressCountry' => 'BD'];
  $tel = trim((string)$S['hotline']);
  if ($tel !== '') $org['contactPoint'] = ['@type' => 'ContactPoint', 'telephone' => '+88' . preg_replace('/\D/', '', $tel), 'contactType' => 'customer service', 'areaServed' => 'BD', 'availableLanguage' => ['en', 'bn']];
  $seo['ld'][] = $org;
  $seo['ld'][] = ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $SITE, 'alternateName' => ['Own Beauty', 'ownbeauty.com.bd'], 'url' => SEO_SITE . '/'];
  $cl = ''; foreach (seo_cats() as $c) $cl .= '<li><a href="' . SEO_SITE . '/category/' . seo_slug($c['id']) . '">' . seo_e(seo_cat_name($c)) . '</a></li>';
  $seo['body'] = '<h1>' . seo_e($home_title) . '</h1><p>' . seo_e($home_desc) . '</p><h2>Categories</h2><ul>' . $cl . '</ul><h2>Products</h2>' . $plist($vis, 40);
} elseif ($kind === 'product' && $arg !== '') {
  [$byS, $byId] = seo_slugmap();
  $id = $byS[$arg] ?? (isset(seo_products()[$arg]) ? $arg : null);
  if ($id === null) { $seo['status'] = 404; }
  else {
    $canon = seo_purl($id);
    if ($canon !== SEO_SITE . '/product/' . $arg) { header('Location: ' . substr($canon, strlen(SEO_SITE)), true, 301); exit; }
    $p = seo_products()[$id];
    $n = (string)($p['n'] ?? ''); $b = (string)($p['b'] ?? '');
    $pl = fn($t) => strtolower((string)(function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT', $t) : $t));
    $an = fn($t) => preg_replace('/[^a-z0-9]/', '', $pl($t));
    $w1 = $an(strtok($b, ' ') ?: ''); $n1 = $an(strtok($n, ' ') ?: '');
    $hasB = $b === '' || strpos($an($n), $an($b)) !== false || (strlen($w1) >= 4 && strpos($an($n), $w1) === 0) || (strlen($n1) >= 4 && strpos($an($b), $n1) !== false);
    if (!$hasB) $n = $b . ' ' . $n;   // full name with the brand once (names already start with the brand)
    $seo['url'] = $canon;
    $seo['title'] = trim((string)($p['seoTitle'] ?? '')) ?: $n . ($b !== '' && stripos($n, $b) === false ? ' — ' . $b : '') . ' Price in Bangladesh';
    $full = (!empty($p['dk']) && $GLOBALS['seo_db']) ? (ob_get('pdesc', (string)$p['dk']) ?: []) : [];
    $plain = preg_replace('/<[^>]*>/', ' ', (string)($full['d'] ?? $p['d'] ?? ''));
    if (empty($p['use']) && !empty($full['use'])) $p['use'] = $full['use'];
    if (!empty($full['ing'])) $p['ing'] = $full['ing'];
    $seo['desc'] = trim((string)($p['seoDesc'] ?? '')) ?: seo_cut('Buy original ' . $n . ' in Bangladesh at ৳' . seo_num($p['p'] ?? 0) . ' from Own Beauty BD. ' . $plain);
    $seo['img'] = seo_img($id, $p); $seo['type'] = 'product';
    // for Facebook / WhatsApp share cards a JPG works everywhere (made once from the photo by feedimg.php)
    if (preg_match('/^m:([a-f0-9]{16})$/', (string)($p['img'] ?? ''), $mo) && is_file(__DIR__ . '/feedimg.php')) $seo['ogimg'] = SEO_SITE . '/feed-img/' . $mo[1] . '.jpg';
    // the big product photo is the first thing people see: ask the browser to fetch it straight away
    $first = (string)(($p['imgs'][0] ?? '') ?: ($p['img'] ?? ''));
    if (preg_match('/^m:([a-f0-9]{16})$/', $first, $mm)) $seo['preload'] = seo_media($id, $mm[1]);
    $price = seo_num($p['p'] ?? 0); $instock = (int)($p['stock'] ?? 0) > 0;
    if (!isset($vis[$id])) $seo['robots'] = 'noindex,follow';
    $prod = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $n, 'image' => seo_imgs($id, $p), 'description' => seo_cut($plain ?: $seo['desc']), 'sku' => $id, 'url' => $canon,
      'offers' => ['@type' => 'Offer', 'url' => $canon, 'priceCurrency' => 'BDT', 'price' => $price, 'itemCondition' => 'https://schema.org/NewCondition',
        'availability' => $instock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock', 'seller' => ['@type' => 'Organization', 'name' => $SITE],
        'priceValidUntil' => date('Y-m-d', strtotime('+6 months')),
        'shippingDetails' => ['@type' => 'OfferShippingDetails', 'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'BD'],
          'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => seo_num($st['inside'] ?? 70), 'currency' => 'BDT'],
          'deliveryTime' => ['@type' => 'ShippingDeliveryTime', 'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 1, 'unitCode' => 'DAY'], 'transitTime' => ['@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => 5, 'unitCode' => 'DAY']]],
        'hasMerchantReturnPolicy' => ['@type' => 'MerchantReturnPolicy', 'applicableCountry' => 'BD', 'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow', 'merchantReturnDays' => 3, 'returnMethod' => 'https://schema.org/ReturnByMail', 'returnFees' => 'https://schema.org/FreeReturn']]];
    if ($b !== '') $prod['brand'] = ['@type' => 'Brand', 'name' => $b];
    if (!empty($p['c'])) $prod['category'] = (string)$p['c'];
    [$rc, $ra] = seo_rating($id);
    if ($rc > 0) $prod['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => $ra, 'reviewCount' => $rc, 'bestRating' => 5, 'worstRating' => 1];
    if (!empty($p['sku'])) $prod['mpn'] = (string)$p['sku'];
    // size / colour options: each option has its own page, so tell Google they belong together (ProductGroup with its variants)
    $grp = (string)($p['group'] ?? ''); $vt = (string)($p['vtype'] ?? '') === 'color' ? 'color' : 'size';
    $mates = $grp !== '' ? array_filter($vis + [$id => $p], fn($q) => (string)($q['group'] ?? '') === $grp) : [];
    if (count($mates) > 1) {
      if (!empty($p['vlabel'])) $prod[$vt] = (string)$p['vlabel'];
      $prod['inProductGroupWithID'] = $grp; unset($prod['@context']);
      $base = trim((string)preg_replace('/\s*\([^()]*\)\s*$/', '', $n)) ?: $n;
      $vars = [$prod];
      foreach ($mates as $k => $q) if ((string)$k !== (string)$id) { $v = ['@type' => 'Product', 'url' => seo_purl((string)$k), 'name' => (string)($q['n'] ?? ''), 'image' => seo_img((string)$k, $q), 'sku' => (string)$k, 'inProductGroupWithID' => $grp,
        'offers' => ['@type' => 'Offer', 'url' => seo_purl((string)$k), 'priceCurrency' => 'BDT', 'price' => seo_num($q['p'] ?? 0), 'itemCondition' => 'https://schema.org/NewCondition', 'availability' => (int)($q['stock'] ?? 0) > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock']];
        if (!empty($q['vlabel'])) $v[$vt] = (string)$q['vlabel']; $vars[] = $v; }
      $g = ['@context' => 'https://schema.org', '@type' => 'ProductGroup', 'name' => $base, 'url' => $canon, 'productGroupID' => $grp, 'variesBy' => 'https://schema.org/' . $vt, 'description' => $prod['description'], 'image' => $prod['image'], 'sku' => $grp, 'hasVariant' => $vars];
      if (isset($prod['brand'])) $g['brand'] = $prod['brand'];
      if (isset($prod['aggregateRating'])) $g['aggregateRating'] = $prod['aggregateRating'];
      $seo['ld'][] = $g;
    } else $seo['ld'][] = $prod;
    $cr = [['Home', SEO_SITE . '/']];
    foreach (seo_cats() as $c) if ($c['id'] === ($p['c'] ?? null)) $cr[] = [seo_cat_name($c), SEO_SITE . '/category/' . seo_slug($c['id'])];
    $ps = seo_sub_of($p); if ($ps !== '' && count($cr) > 1) foreach (seo_subs()[$p['c']] ?? [] as $x) if ($x[0] === $ps) $cr[] = [$x[1], $cr[1][1] . '/' . $ps];
    $cr[] = [$n, $canon];
    $seo['ld'][] = $crumbs($cr);
    $seo['body'] = '<nav><a href="' . SEO_SITE . '/">Home</a>' . (count($cr) > 2 ? ' / <a href="' . seo_e($cr[1][1]) . '">' . seo_e($cr[1][0]) . '</a>' : '') . (count($cr) > 3 ? ' / <a href="' . seo_e($cr[2][1]) . '">' . seo_e($cr[2][0]) . '</a>' : '') . '</nav><h1>' . seo_e($n) . '</h1>'
      . '<p><b>৳' . seo_e($price) . '</b>' . ($instock ? ' — In stock' : ' — Out of stock') . ($b !== '' ? ' · Brand: <a href="' . SEO_SITE . '/brand/' . seo_slug($b) . '">' . seo_e($b) . '</a>' : '') . '</p>'
      . '<p>' . seo_e($plain) . '</p>' . (!empty($p['use']) ? '<h2>How to use</h2><p>' . seo_e($p['use']) . '</p>' : '') . (!empty($p['ing']) ? '<h2>Ingredients</h2><p>' . seo_e($p['ing']) . '</p>' : '')
      . (!empty($full['h']) ? '<section>' . strip_tags((string)$full['h'], '<p><ul><ol><li><strong><b><em><i><br><h3><h4><h5><table><thead><tbody><tr><td><th>') . '</section>' : '');
    // Bangla summary + common questions (same text as pdMore() in index.html)
    $BN = json_decode((string)@file_get_contents(__DIR__ . '/bn.json'), true) ?: [];
    $bd = fn($v) => strtr(number_format((float)round((float)$v)), ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    $en = fn($v) => number_format((float)round((float)$v));
    $pn = (string)($p['n'] ?? ''); $pp = (float)($p['p'] ?? 0); $po = (float)($p['o'] ?? 0); $poff = $po > $pp ? (int)round((1 - $pp / $po) * 100) : 0;
    $org = trim((string)($p['mk'] ?? '')) ?: (preg_match('/Made in ([A-Z][A-Za-z ]+?)\./', (string)($p['d'] ?? ''), $om) ? trim($om[1]) : '');
    $kind = $BN['sub'][seo_sub_of($p)] ?? $BN['cat'][$p['c'] ?? ''] ?? 'বিউটি প্রোডাক্ট'; $con = $BN['concern'][$p['k'] ?? ''] ?? ''; $orgBn = $BN['origin'][$org] ?? '';
    $ki = []; if (preg_match('/Key ingredients:\s*([^.]+)/', (string)($p['ing'] ?? ''), $km)) foreach (explode(',', $km[1]) as $g) { $g = trim((string)preg_replace('/\s*\(.*?\)/', '', trim($g))); if ($g !== '' && !isset($ki[strtolower($g)])) $ki[strtolower($g)] = ucfirst($g); }
    $ki = array_slice(array_values($ki), 0, 3);
    $sIn = $st['inside'] ?? 70; $sSub = $st['sub'] ?? 100; $sOut = $st['outside'] ?? 130; $sFree = $st['freeOver'] ?? 2000;
    $bnTxt = $pn . ' একটি অরিজিনাল ' . $kind . ($orgBn !== '' ? ', যা ' . $orgBn . ' তৈরি' : '') . '।' . ($b !== '' ? ' ব্র্যান্ড: ' . $b . '।' : '') . ($con !== '' ? ' এটি বিশেষ করে ' . $con . '-এর জন্য ভালো।' : '') . ($ki ? ' মূল উপাদান: ' . implode(', ', $ki) . '।' : '')
      . ' Own Beauty BD-তে বাংলাদেশে এর দাম ৳' . $bd($pp) . ($poff ? ' (আগের দাম ৳' . $bd($po) . ', ' . $bd($poff) . '% ছাড়)' : '') . '। ' . ($instock ? 'এখন স্টকে আছে।' : 'এই মুহূর্তে স্টকে নেই।')
      . ' ঢাকার ভেতরে ডেলিভারি চার্জ ৳' . $bd($sIn) . ' (২৪–৪৮ ঘণ্টা), ঢাকার বাইরে ৳' . $bd($sOut) . ' (২–৪ দিন); ৳' . $bd($sFree) . '-এর বেশি অর্ডারে ডেলিভারি ফ্রি। সারা বাংলাদেশে ক্যাশ অন ডেলিভারি, বিকাশ ও নগদেও পেমেন্ট করা যায়। প্রতিটি প্রোডাক্ট ১০০% অরিজিনাল ও সিল করা।';
    $CL = ['Acne' => 'Acne & Breakouts', 'Dark spots' => 'Dark Spots & Pigmentation', 'Dry skin' => 'Dry & Dehydrated', 'Oily skin' => 'Oily Skin & Pores', 'Sensitive' => 'Sensitive Skin', 'Hair fall' => 'Hair Fall & Scalp'];
    $steps = array_map(fn($v) => preg_match('/[.!?]$/', $v) ? $v : $v . '.', array_slice(array_values(array_filter(array_map('trim', preg_split('/(?<=\.)\s+(?=[A-Z])|\s*[•\n]+\s*/u', (string)($p['use'] ?? '')) ?: []), 'strlen')), 0, 2));
    $qa = array_values(array_filter([
      ['Is this ' . $pn . ' original?', 'Yes. Own Beauty BD sources ' . ($b !== '' ? $b : 'its') . ' products only from the brand or authorised importers, and every pack arrives sealed. If you ever believe an item is not authentic, we refund you in full.'],
      ['What is the price of ' . $pn . ' in Bangladesh?', $pn . ' costs ৳' . $en($pp) . ' at Own Beauty BD' . ($poff ? ', down from ৳' . $en($po) . ' (you save ' . $poff . '%)' : '') . '. The price includes VAT' . ($instock ? ' and it is in stock now.' : ', and it is out of stock right now.')],
      isset($CL[$p['k'] ?? '']) ? ['Who is it best for?', 'It is best for ' . strtolower($CL[$p['k']]) . '. Not sure it suits your skin? Message us on WhatsApp and we will help you choose.'] : null,
      $steps ? ['How do I use it?', implode(' ', $steps)] : null,
      ['How fast is delivery and what does it cost?', 'Inside Dhaka ৳' . $en($sIn) . ' (24–48 hours), Dhaka suburbs ৳' . $en($sSub) . ' (2–3 days), outside Dhaka ৳' . $en($sOut) . ' (2–4 days). Delivery is free on orders over ৳' . $en($sFree) . ', and you can pay cash on delivery.'],
      $org !== '' ? ['Where is it made?', 'This product is made in ' . $org . '.'] : null,
      ['বাংলাদেশে ' . $pn . ' এর দাম কত?', 'Own Beauty BD-তে ' . $pn . ' এর দাম ৳' . $bd($pp) . '। সারা বাংলাদেশে ক্যাশ অন ডেলিভারিতে অর্ডার করতে পারবেন।']]));
    $seo['body'] .= '<section lang="bn"><h2>বাংলায় সংক্ষেপে</h2><p>' . seo_e($bnTxt) . '</p></section><h2>Questions about this product</h2>';
    foreach ($qa as [$q, $a]) $seo['body'] .= '<h3>' . seo_e($q) . '</h3><p>' . seo_e($a) . '</p>';
    $seo['ld'][] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(fn($x) => ['@type' => 'Question', 'name' => $x[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $x[1]]], $qa)];
    // links to close products help Google find and rank them (same brand first, then the same category)
    $rel = $vis; unset($rel[$id]);
    $sameB = $b !== '' ? array_filter($rel, fn($q) => ($q['b'] ?? '') === $b) : [];
    $sameC = array_filter($rel, fn($q, $k) => ($q['c'] ?? null) === ($p['c'] ?? '') && !isset($sameB[$k]), ARRAY_FILTER_USE_BOTH);
    if ($sameB) $seo['body'] .= '<h2>More from ' . seo_e($b) . '</h2>' . $plist($sameB, 8);
    if ($sameC && count($cr) > 2) $seo['body'] .= '<h2>More ' . seo_e($cr[1][0]) . '</h2>' . $plist($sameC, 8);
  }
} elseif ($kind === 'category' && $arg !== '') {
  [$arg, $subArg] = array_pad(explode('/', $arg, 2), 2, '');
  $cat = null; foreach (seo_cats() as $c) if (seo_slug($c['id']) === $arg) $cat = $c;
  $sub = null; if ($cat && $subArg !== '') foreach (seo_subs()[$cat['id']] ?? [] as $x) if ($x[0] === $subArg) $sub = $x;
  $subLinks = function (array $cat) {
    $o = ''; foreach (seo_sub_pages() as [$c, $s, $nm, $k]) if ($c === $cat['id']) $o .= '<li><a href="' . SEO_SITE . '/category/' . seo_slug($c) . '/' . $s . '">' . seo_e($nm) . '</a> (' . $k . ')</li>';
    return $o ? '<h2>Shop by type</h2><ul>' . $o . '</ul>' : '';
  };
  if (!$cat || ($subArg !== '' && !$sub)) $seo['status'] = 404;
  elseif ($sub) {
    $cn = seo_cat_name($cat); [$ss, $sn] = $sub;
    $list = array_filter($vis, fn($p) => ($p['c'] ?? '') === $cat['id'] && seo_sub_of($p) === $ss);
    $bc = []; foreach ($list as $p) if (!empty($p['b'])) $bc[$p['b']] = ($bc[$p['b']] ?? 0) + 1; arsort($bc); $top = array_slice(array_keys($bc), 0, 3);
    $seo['title'] = $sn . ' Price in Bangladesh — Original ' . $cn;
    $seo['desc'] = seo_cut('Shop 100% original ' . strtolower($sn) . ' in Bangladesh at Own Beauty BD' . ($top ? ' from ' . implode(', ', $top) : '') . ' and more. Every product comes from the brand or an authorised importer, with cash on delivery all over Bangladesh.');
    $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], [$cn, SEO_SITE . '/category/' . seo_slug($cat['id'])], [$sn, $seo['url']]]);
    $seo['body'] = '<nav><a href="' . SEO_SITE . '/">Home</a> / <a href="' . SEO_SITE . '/category/' . seo_slug($cat['id']) . '">' . seo_e($cn) . '</a></nav><h1>' . seo_e($sn) . '</h1><p>' . seo_e($seo['desc']) . '</p>' . $plist($list, 100) . $subLinks($cat);
    if ($list) $seo['ld'][] = $itemlist($list, $sn);
  }
  else {
    $n = seo_cat_name($cat);
    $seo['title'] = trim((string)($cat['seoTitle'] ?? '')) ?: $n . ' Price in Bangladesh — Original ' . $n;
    $intro = trim((string)($cat['intro'] ?? '')) ?: (seo_cat_intro()[$cat['id']] ?? '');
    $seo['desc'] = trim((string)($cat['seoDesc'] ?? '')) ?: seo_cut($intro ?: 'Shop original ' . $n . ' in Bangladesh at the best price from top Korean and global brands. Cash on delivery all over Bangladesh.');
    $list = array_filter($vis, fn($p) => ($p['c'] ?? '') === $cat['id']);
    $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], [$n, $seo['url']]]);
    $seo['body'] = '<h1>' . seo_e($n) . '</h1><p>' . seo_e($intro ?: $seo['desc']) . '</p>' . $subLinks($cat) . $plist($list, 100);
    if ($list) $seo['ld'][] = $itemlist($list, $n);
  }
} elseif ($kind === 'collection' && $arg !== '') {
  [$cs, $ts] = array_pad(explode('/', $arg, 2), 2, '');
  $col = seo_colls()[$cs] ?? null; $tn = '';
  if ($col && $ts !== '') foreach (seo_coll_pages() as [$a, $b, $nm]) if ($a === $cs && $b === $ts) $tn = $nm;
  if (!$col || ($ts !== '' && $tn === '')) $seo['status'] = 404;
  else {
    $list = array_filter($vis, fn($p) => seo_in_coll($p, $col) && ($ts === '' || seo_sub_of($p) === $ts));
    $nm = $ts === '' ? $col['n'] : (($col['short'] ?? $col['n'] . ' ') . $tn);
    $seo['title'] = $ts === '' ? $col['n'] . ' Products in Bangladesh — 100% Original' : $nm . ' Price in Bangladesh';
    $seo['desc'] = seo_cut($ts === '' ? ($col['intro'] ?? '') : 'Original ' . $col['n'] . ' ' . strtolower($tn) . ' in Bangladesh at Own Beauty BD. 100% authentic, with cash on delivery all over Bangladesh.');
    $cr = [['Home', SEO_SITE . '/'], [$col['n'], SEO_SITE . '/collection/' . $cs]]; if ($ts !== '') $cr[] = [$tn, $seo['url']];
    $seo['ld'][] = $crumbs($cr);
    $links = ''; foreach (seo_coll_pages() as [$a, $b, $n2, $k]) if ($a === $cs && $b !== '') $links .= '<li><a href="' . SEO_SITE . '/collection/' . $cs . '/' . $b . '">' . seo_e($n2) . '</a> (' . $k . ')</li>';
    $seo['body'] = '<h1>' . seo_e($nm) . '</h1><p>' . seo_e($seo['desc']) . '</p>' . ($links ? '<h2>Shop by type</h2><ul>' . $links . '</ul>' : '') . $plist($list, 100);
    if ($list) $seo['ld'][] = $itemlist($list, $nm);
  }
} elseif ($kind === 'brand' && $arg !== '') {
  $b = null; foreach (seo_brands() as $x) if (seo_slug($x) === $arg) $b = $x;
  if ($b === null) $seo['status'] = 404;
  else {
    $list = array_filter($vis, fn($p) => ($p['b'] ?? '') === $b);
    $nb = count($list);
    $seo['title'] = $b . ' Products Price in Bangladesh — 100% Original';
    // intro written from the real catalogue: how many products, which types, price range, a few product names
    $prices = array_filter(array_map(fn($p) => (float)($p['p'] ?? 0), $list), fn($x) => $x > 0);
    $cc = []; foreach ($list as $p) if (!empty($p['c'])) $cc[$p['c']] = ($cc[$p['c']] ?? 0) + 1; arsort($cc);
    $ctxt = []; foreach (array_slice($cc, 0, 3, true) as $c => $k) $ctxt[] = strtolower($c) . ' (' . $k . ')';
    $names = []; $seenG = [];   // one name per product group, so size variants of the same product are not repeated
    foreach ($list as $p) { $g = (string)(($p['group'] ?? '') ?: ($p['n'] ?? '')); if (isset($seenG[$g])) continue; $seenG[$g] = 1; $names[] = (string)($p['n'] ?? ''); if (count($names) >= 3) break; }
    $intro = 'Own Beauty BD has ' . $nb . ' original ' . $b . ' product' . ($nb === 1 ? '' : 's') . ' in our catalogue'
      . ($prices ? ', priced from ৳' . seo_num(min($prices)) . ' to ৳' . seo_num(max($prices)) : '') . '.'
      . ($ctxt ? ' Range: ' . implode(', ', $ctxt) . '.' : '')
      . ($names ? ' Popular picks include ' . implode('; ', array_map('trim', $names)) . '.' : '')
      . ' Every item comes from the brand or an authorised importer, with cash on delivery all over Bangladesh.';
    $seo['desc'] = seo_cut('Buy 100% original ' . $b . ' products in Bangladesh from Own Beauty BD' . ($prices ? ' from ৳' . seo_num(min($prices)) : '') . '. ' . $nb . ' product' . ($nb === 1 ? '' : 's') . ', cash on delivery all over Bangladesh.');
    if ($nb < SEO_MIN_BRAND) $seo['robots'] = 'noindex,follow';
    $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], ['Brands', SEO_SITE . '/brands'], [$b, $seo['url']]]);
    $seo['body'] = '<nav><a href="' . SEO_SITE . '/">Home</a> / <a href="' . SEO_SITE . '/brands">Brands</a></nav><h1>' . seo_e($b) . '</h1><p>' . seo_e($intro) . '</p>' . $plist($list, 100);
    if ($list) $seo['ld'][] = $itemlist($list, $b);
  }
} elseif ($kind === 'page' && $arg !== '') {
  $pg = seo_col('pages')[$arg] ?? null;
  if (!$pg || empty($pg['title'])) $seo['status'] = 404;
  else {
    $seo['title'] = trim((string)($pg['seoTitle'] ?? '')) ?: (string)$pg['title'];
    $seo['desc'] = trim((string)($pg['seoDesc'] ?? '')) ?: seo_cut(($pg['intro'] ?? '') . ' ' . ($pg['body'] ?? '')) ?: $home_desc;
    if (!empty($pg['img']) && preg_match('/^[A-Za-z0-9_-]+$/', $pg['img'])) $seo['img'] = SEO_SITE . '/_blob/' . $pg['img'];
    $list = []; foreach ((array)($pg['ids'] ?? []) as $i) if (isset($vis[$i])) $list[$i] = $vis[$i];
    $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], [(string)$pg['title'], $seo['url']]]);
    $seo['body'] = '<h1>' . seo_e($pg['title']) . '</h1><p>' . seo_e(($pg['intro'] ?? '') . ' ' . ($pg['body'] ?? '')) . '</p>' . $plist($list);
  }
} elseif ($kind === 'blog' && $arg !== '') {
  $G = seo_guide_list()[$arg] ?? null; $g = $G['title'] ?? null;
  if ($g === null) $seo['status'] = 404;
  else { $seo['title'] = $g; $seo['desc'] = seo_cut($G['body'][0] ?? $g); $seo['type'] = 'article'; $seo['ld'][] = ['@context' => 'https://schema.org', '@type' => 'Article', 'headline' => mb_substr($g, 0, 110), 'description' => $seo['desc'], 'url' => $seo['url'], 'mainEntityOfPage' => $seo['url'], 'inLanguage' => 'en',
      'image' => [SEO_SITE . '/logo.png'], 'author' => ['@type' => 'Organization', 'name' => $SITE, 'url' => SEO_SITE . '/'],
      'publisher' => ['@type' => 'Organization', 'name' => $SITE, 'logo' => ['@type' => 'ImageObject', 'url' => SEO_SITE . '/logo.png']]];
    $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], ['Blog', SEO_SITE . '/blog'], [$g, $seo['url']]]);
    $seo['body'] = '<article><h1>' . seo_e($g) . '</h1>' . implode('', array_map(fn($p) => '<p>' . seo_e($p) . '</p>', $G['body'])) . '</article>'; }
} elseif ($kind === 'type' && $arg !== '') {
  $seo['title'] = ucwords(str_replace('-', ' ', $arg)) . ' Price in Bangladesh';
  $seo['desc'] = seo_cut('Shop original ' . str_replace('-', ' ', $arg) . ' in Bangladesh at Own Beauty BD. Cash on delivery all over Bangladesh.');
} elseif (isset($STATIC[$seg])) {
  [$seo['title'], $d] = $STATIC[$seg]; if ($d === '') $d = $INFO_DESC[$seg] ?? ''; if ($d !== '') $seo['desc'] = $d;
  $seo['body'] = '<h1>' . seo_e($seo['title']) . '</h1>' . ($seg === 'shop' ? $plist($vis, 200) : $INFO_BODY($seg));
  // listing pages: the same products the shop page shows there, so search engines can follow them without running JavaScript
  $H = seo_col('config')['home'] ?? []; $pick = function ($ids) use ($vis) { $o = []; foreach ((array)$ids as $i) if (isset($vis[(string)$i])) $o[(string)$i] = $vis[(string)$i]; return $o; };
  $list = null;
  if ($seg === 'offers') {
    $list = array_filter($vis, fn($p) => (float)($p['o'] ?? 0) > (float)($p['p'] ?? 0) && (float)($p['p'] ?? 0) > 0);
    uasort($list, fn($a, $b) => ((float)$b['o'] - (float)$b['p']) / (float)$b['o'] <=> ((float)$a['o'] - (float)$a['p']) / (float)$a['o']);
    $o = ''; $i = 0; foreach ($list as $id => $p) { if ($i++ >= 100) break; $o .= '<li><a href="' . seo_e(seo_purl((string)$id)) . '">' . seo_e($p['n'] ?? '') . '</a> — ৳' . seo_e(seo_num($p['p'])) . ' <s>৳' . seo_e(seo_num($p['o'])) . '</s> (' . round((1 - $p['p'] / $p['o']) * 100) . '% off)</li>'; }
    $seo['body'] .= '<p>' . count($list) . ' original beauty products are on discount right now at Own Beauty BD. Prices drop on Korean skincare, sunscreen, makeup and hair care from brands we buy directly or through authorised importers. Every order comes with cash on delivery all over Bangladesh.</p>' . ($o ? "<ul>$o</ul>" : '');
  } elseif ($seg === 'bestsellers') {
    $list = $pick($H['best']['ids'] ?? []);
    if (!$list) { $list = $vis; uasort($list, fn($a, $b) => (int)($b['sold'] ?? 0) <=> (int)($a['sold'] ?? 0)); }
    $seo['body'] .= '<p>These are the products our customers in Bangladesh order most: everyday cleansers, sunscreens, serums and moisturizers that work in our heat and humidity. All are 100% original, with cash on delivery.</p>' . $plist($list, 100);
  } elseif ($seg === 'new-arrivals') {
    $list = $pick($H['newArr']['ids'] ?? []);
    if (!$list) { $list = $vis; uasort($list, fn($a, $b) => (int)($b['_t'] ?? 0) <=> (int)($a['_t'] ?? 0)); $list = array_slice($list, 0, 60, true); }
    $seo['body'] .= '<p>Newly arrived at Own Beauty BD: the latest Korean and global skincare, makeup and hair care. Every product comes from the brand or an authorised importer.</p>' . $plist($list, 100);
  } elseif ($seg === 'blog') {
    $o = ''; foreach (seo_guide_list() as $gid => $G) $o .= '<li><a href="' . SEO_SITE . '/blog/' . seo_e($gid) . '">' . seo_e($G['title']) . '</a>' . (!empty($G['body'][0]) ? ' — ' . seo_e(seo_cut($G['body'][0])) : '') . '</li>';
    $seo['body'] .= '<p>Simple, honest guides to skincare: how to build a routine, how to choose a sunscreen, which ingredients help acne, dark spots or dry skin, and how to care for your skin in the Bangladesh climate.</p>' . ($o ? "<ul>$o</ul>" : '');
    $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], ['Blog', $seo['url']]]);
  } elseif ($seg === 'shop') $list = $vis;
  if (is_array($list) && $list) { $seo['ld'][] = $itemlist($list, $seo['title']); $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], [$seo['title'], $seo['url']]]); }
  if (isset($INFO_DESC[$seg])) $seo['ld'][] = $crumbs([['Home', SEO_SITE . '/'], [$seo['title'], $seo['url']]]);
  if ($seg === 'brands') { $nbr = count(seo_brands()); $seo['body'] .= '<p>Own Beauty BD carries ' . $nbr . ' Korean, Japanese and global beauty brands. Every product comes from the brand itself or an authorised importer, so what you get is 100% original. Choose a brand to see all its products and prices in Bangladesh.</p>'; $o = ''; foreach (seo_brands() as $b) $o .= '<li><a href="' . SEO_SITE . '/brand/' . seo_slug($b) . '">' . seo_e($b) . '</a></li>'; $seo['body'] .= "<ul>$o</ul>"; }
} elseif (isset($PRIVATE[$seg])) {
  $seo['title'] = $PRIVATE[$seg]; $seo['robots'] = 'noindex,follow';
} elseif ($kind === 'admin' || $kind === 'order-complete') {
  $seo['title'] = $kind === 'admin' ? 'Admin' : 'Order complete'; $seo['robots'] = 'noindex,nofollow';
} else {
  $seo['status'] = 404;
}
// share picture of a category, collection or brand page: the photo of its first product that has one (else the logo)
if ($seo['status'] === 200 && in_array($kind, ['category', 'collection', 'brand'], true) && !empty($list) && is_array($list)) {
  $n = 0; foreach ($list as $lid => $lp) { if ($n++ >= 20) break; $im = seo_img((string)$lid, $lp); if (substr($im, -9) !== '/logo.png') { $seo['img'] = $im; break; } }
}
if ($seo['status'] === 404) { $seo['title'] = 'Page not found'; $seo['robots'] = 'noindex,follow'; $seo['body'] = '<h1>Page not found</h1><p><a href="' . SEO_SITE . '/shop">Browse all products</a></p>'; }

http_response_code($seo['status']);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
// product, category and brand titles carry only keywords (Google shows the shop name "Own Beauty BD" by itself); other pages end with the shop name
$full = ($seg === '' || in_array($kind, ['product', 'category', 'collection', 'brand', 'type'], true) || $seo['status'] === 404) ? $seo['title'] : $seo['title'] . ' | ' . $SITE;
$tags = '<title>' . seo_e($full) . "</title>\n"
  . '<meta name="description" content="' . seo_e($seo['desc']) . "\">\n"
  . '<meta name="robots" content="' . $seo['robots'] . ($seo['robots'][0] === 'i' ? ',max-image-preview:large,max-snippet:-1' : '') . "\">\n"
  . ($seo['status'] === 200 ? '<link rel="canonical" href="' . seo_e($seo['url']) . "\">\n" : '')
  . '<meta property="og:site_name" content="' . $SITE . "\">\n<meta property=\"og:locale\" content=\"en_US\">\n<meta property=\"og:locale:alternate\" content=\"bn_BD\">\n"
  . '<meta property="og:type" content="' . $seo['type'] . "\">\n"
  . '<meta property="og:title" content="' . seo_e($full) . "\">\n"
  . '<meta property="og:description" content="' . seo_e($seo['desc']) . "\">\n"
  . '<meta property="og:url" content="' . seo_e($seo['url']) . "\">\n"
  . '<meta property="og:image" content="' . seo_e($seo['ogimg'] ?? $seo['img']) . "\">\n"
  . '<meta property="og:image:alt" content="' . seo_e($seo['title']) . "\">\n"
  . '<meta name="twitter:card" content="summary_large_image">' . "\n"
  . '<meta name="twitter:title" content="' . seo_e($full) . "\">\n"
  . '<meta name="twitter:description" content="' . seo_e($seo['desc']) . "\">\n"
  . '<meta name="twitter:image" content="' . seo_e($seo['ogimg'] ?? $seo['img']) . "\">\n"
  . (!empty($seo['preload']) ? '<link rel="preload" as="image" href="' . seo_e($seo['preload']) . '" fetchpriority="high">' . "\n" : '');
if ($seo['type'] === 'product' && isset($price)) $tags .= '<meta property="product:price:amount" content="' . seo_e($price) . "\">\n<meta property=\"product:price:currency\" content=\"BDT\">\n";
foreach ($seo['ld'] as $ld) $tags .= '<script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . "</script>\n";

// swap the page's default head tags for these
$html = preg_replace(['#<title>.*?</title>\s*#s', '#<meta name="description"[^>]*>\s*#', '#<link rel="canonical"[^>]*>\s*#'], '', $html, 1);
if (($vp = strpos($html, '<meta name="viewport"')) !== false) $html = substr_replace($html, $tags, $vp, 0);   // plain insert: text may hold \ and $ signs
if ($seo['body'] !== '') $html = str_replace('<main id="view" tabindex="-1"></main>', '<main id="view" tabindex="-1"><div class="wrap seo-copy">' . $seo['body'] . '</div></main>', $html);

// The menu and footer links in the page are written as "#delivery"; the page script turns them into real addresses,
// but crawlers that do not run scripts only see the "#". Write the real address into the page markup (before the first script only).
// The list below must stay the same as PATHS in index.html.
$hashPaths = ['home' => '', 'shop' => 'shop', 'offers' => 'offers', 'brands' => 'brands', 'bestsellers' => 'bestsellers', 'new' => 'new-arrivals', 'edit' => 'blog', 'track' => 'track-order',
  'account' => 'account', 'wishlist' => 'wishlist', 'cart' => 'cart', 'checkout' => 'checkout', 'about' => 'about', 'contact' => 'contact', 'faq' => 'faq', 'delivery' => 'delivery', 'returns' => 'returns', 'terms' => 'terms', 'privacy' => 'privacy'];
if (($bp = stripos($html, '<body')) !== false && ($sp = stripos($html, '<script', $bp)) !== false) {
  $markup = preg_replace_callback('/(<a\b[^>]*?\bhref=")#([a-z-]+)(")/i', fn($m) => isset($hashPaths[$m[2]]) ? $m[1] . '/' . $hashPaths[$m[2]] . $m[3] : $m[0], substr($html, $bp, $sp - $bp));
  if ($markup !== null) $html = substr($html, 0, $bp) . $markup . substr($html, $sp);
}

// The footer contact details, social links, shop links and the chat buttons are filled by the page script from the store settings.
// Put the same content into the page markup, so search engines and crawlers without JavaScript see it too (the script replaces it on load).
if ($seo['status'] !== null) {
  $wa = preg_replace('/\D/', '', (string)$S['whatsapp']); $tel = preg_replace('/[^\d+]/', '', (string)$S['hotline']);
  $surl = function ($v) { $v = trim((string)$v); return preg_match('#^https://#', $v) ? $v : 'https://' . ltrim($v, '/'); };
  $soc = ''; foreach (['facebook', 'instagram', 'tiktok', 'youtube'] as $k) if (trim((string)$S[$k]) !== '') $soc .= '<a href="' . seo_e($surl($S[$k])) . '" target="_blank" rel="noopener" aria-label="' . $k . '">' . ucfirst($k) . '</a>';
  $cf = '';
  if ($tel !== '') $cf .= '<li><a href="tel:' . seo_e($tel) . '">' . seo_e($S['hotline']) . '</a></li>';
  if ($wa !== '') $cf .= '<li><a href="https://wa.me/' . $wa . '" target="_blank" rel="noopener">WhatsApp +' . $wa . '</a></li>';
  if (trim((string)$S['email']) !== '') $cf .= '<li><a href="mailto:' . seo_e(trim($S['email'])) . '">' . seo_e(trim($S['email'])) . '</a></li>';
  if ($S_addr !== '') $cf .= '<li><span>' . seo_e($S_addr) . '</span></li>';
  $fc = ''; $n = 0; foreach (seo_cats() as $c) { if (($c['on'] ?? true) === false) continue; if ($n++ >= 6) break; $fc .= '<li><a href="' . SEO_SITE . '/category/' . seo_slug($c['id']) . '">' . seo_e(seo_cat_name($c)) . '</a></li>'; }
  $fp = ''; foreach (seo_col('pages') as $pid => $pg) if (!empty($pg['title'])) $fp .= '<li><a href="/page/' . rawurlencode((string)$pid) . '">' . seo_e($pg['title']) . '</a></li>';
  $msPage = fn($v) => preg_replace('/[^A-Za-z0-9._-]/', '', preg_replace('/[\/?#].*$/', '', preg_replace('#^(m\.me|facebook\.com|fb\.com|messenger\.com/t)/#', '', preg_replace('#^(www\.|web\.|m\.)#', '', preg_replace('#^https?://#', '', trim((string)$v))))));
  $ms = $msPage($S['messenger']) ?: (preg_match('/facebook\.com|fb\.com/', (string)$S['facebook']) ? $msPage($S['facebook']) : '');
  $html = str_replace(['<div class="socials" id="socials"></div>', '<ul class="ficons" id="contactFoot"></ul>', '<ul id="footCats"></ul>', '<ul id="footPages"></ul>'],
    ['<div class="socials" id="socials">' . $soc . '</div>', '<ul class="ficons" id="contactFoot">' . $cf . '</ul>', '<ul id="footCats">' . $fc . '</ul>', '<ul id="footPages">' . $fp . '</ul>'], $html);
  if ($wa !== '') $html = str_replace('id="waBtn" href="https://wa.me/"', 'id="waBtn" href="https://wa.me/' . $wa . '"', $html);
  if ($tel !== '') $html = str_replace('id="telBtn" href="tel:"', 'id="telBtn" href="tel:' . seo_e($tel) . '"', $html);
  if ($ms !== '') $html = str_replace('id="msBtn" href="https://m.me/"', 'id="msBtn" href="https://m.me/' . $ms . '"', $html);
}
