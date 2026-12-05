<?php
// Own Beauty BD — product feed for the Facebook / Instagram catalogue (Meta Commerce Manager → Data sources → Data feed).
// Opened as https://ownbeauty.com.bd/catalog.xml . Meta reads it on a schedule, so prices, stock and new products stay up to date.
// Same format works for the Google Merchant Center and TikTok catalogue.
require __DIR__ . '/seo.php';
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: max-age=1800');
header('X-Robots-Tag: noindex');

$x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$plain = fn($s) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</li>'], ' ', (string)$s)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
$pl = fn($t) => strtolower((string)(function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT', $t) : $t));
$an = fn($t) => preg_replace('/[^a-z0-9]/', '', $pl($t));
$money = fn($v) => number_format((float)$v, 2, '.', '') . ' BDT';
// a photo for the catalogue: a square JPG made from the shop photo (Meta does not take every WebP)
$pic = function (string $v): string {
  if (preg_match('/^m:([a-f0-9]{16})$/', $v, $m)) return SEO_SITE . '/feed-img/' . $m[1] . '.jpg';
  if (preg_match('/^[A-Za-z0-9_-]+$/', $v)) return SEO_SITE . '/_blob/' . $v;
  if (preg_match('#^https://[^"<>\s]+$#', $v)) return $v;
  return '';
};
// sizes and shades of one product are shown as one item with choices (same rule as the shop page)
$COLORS = ['dark brown', 'light pink', 'red', 'cherry', 'berry', 'wine', 'plum', 'pink', 'rose', 'coral', 'peach', 'orange', 'nude', 'beige', 'brown', 'espresso', 'mocha', 'chocolate', 'caramel', 'purple', 'lilac', 'lavender', 'blue', 'green', 'mint', 'yellow', 'black', 'white', 'gold', 'silver', 'ivory', 'vanilla', 'honey', 'sand', 'mauve', 'fig', 'tan', 'cinnamon', 'apricot', 'fuchsia', 'magenta', 'maroon', 'grey', 'gray'];
$variant = function (array $p) use ($COLORS): array {
  $n = (string)($p['n'] ?? ''); $size = ''; $shade = '';
  if (preg_match('/\(\s*([\d.]+\s*(?:ml|gm|g|pcs|patches|pieces|sheets|oz))\s*\)/i', $n, $m) || preg_match('/\b(\d+(?:\.\d+)?\s*(?:ml|gm|g))\b/i', $n, $m)) { $size = preg_replace('/\s+/', '', $m[1]); $n = str_replace($m[0], ' ', $n); }
  if (preg_match('/#\s*([^()#]+?)\s*(?=\(|$)/', $n, $h)) { $shade = trim($h[1]); $n = str_replace($h[0], ' ', $n); }
  else { $w = preg_split('/\s+/', trim($n)); $last = strtolower(end($w) ?: ''); if (count($w) > 2 && in_array($last, $COLORS, true)) { $shade = array_pop($w); $n = implode(' ', $w); } }
  $key = strtolower((string)($p['b'] ?? '')) . '|' . trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($n)));
  if (!empty($p['group'])) {
    $key = (string)$p['group'];
    if (($p['vtype'] ?? '') === 'color') return [$key, '', (string)($p['vlabel'] ?? '') ?: ($shade ?: $size)];
    if (($p['vtype'] ?? '') === 'size') return [$key, (string)($p['vlabel'] ?? '') ?: $size, ''];
  }
  return [$key, $size, $shade];
};

$cats = []; foreach (seo_cats() as $c) $cats[$c['id']] = seo_cat_name($c);
$vis = seo_visible(); $info = []; $count = [];
foreach ($vis as $id => $p) { $v = $variant($p); $info[$id] = $v; $count[$v[0]] = ($count[$v[0]] ?? 0) + 1; }
$full = []; $fd = []; foreach (seo_col('pdesc') as $id => $d) if (is_array($d)) { if (!empty($d['h'])) $full[(string)$id] = (string)$d['h']; if (!empty($d['d'])) $fd[(string)$id] = (string)$d['d']; }

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>' . "\n"
  . '<title>Own Beauty BD</title><link>' . SEO_SITE . '/</link><description>Original Korean and global skincare, makeup and hair care in Bangladesh</description>' . "\n";
foreach ($vis as $id => $p) {
  $id = (string)$id; $n = (string)($p['n'] ?? ''); $b = trim((string)($p['b'] ?? ''));
  if ($n === '' || empty($p['p'])) continue;
  $w1 = $an(strtok($b, ' ') ?: ''); $n1 = $an(strtok($n, ' ') ?: '');
  $hasB = $b === '' || strpos($an($n), $an($b)) !== false || (strlen($w1) >= 4 && strpos($an($n), $w1) === 0) || (strlen($n1) >= 4 && strpos($an($b), $n1) !== false);
  $title = $hasB ? $n : "$b $n";
  $dk = (string)($p['dk'] ?? '');
  $desc = $plain($p['d'] ?? '');   // the whole short description (the product keeps only its first 150 letters)
  if ($dk !== '' && isset($fd[$dk]) && (substr($desc, -3) === '…' || mb_strlen($desc) < 120)) $desc = $plain($fd[$dk]); if (mb_strlen($desc) < 120 && $dk !== '' && isset($full[$dk])) $desc = $plain($full[$dk]);
  if ($desc === '') $desc = $plain($p['seoDesc'] ?? '') ?: $title . ' — 100% original, cash on delivery all over Bangladesh.';
  $imgs = array_values(array_unique(array_filter(array_map($pic, array_map('strval', array_merge((array)($p['imgs'] ?? []), [(string)($p['img'] ?? '')]))))));
  if (!$imgs) continue;
  $price = (float)$p['p']; $old = (float)($p['o'] ?? 0);
  $stock = (int)($p['stock'] ?? 0);
  [$gk, $size, $shade] = $info[$id];
  $cat = $cats[$p['c'] ?? ''] ?? (string)($p['c'] ?? '');
  echo '<item>'
    . '<g:id>' . $x($id) . '</g:id>'
    . '<g:title>' . $x(mb_substr($title, 0, 150)) . '</g:title>'
    . '<g:description>' . $x(mb_substr($desc, 0, 4900)) . '</g:description>'
    . '<g:link>' . $x(seo_purl($id)) . '</g:link>'
    . '<g:image_link>' . $x($imgs[0]) . '</g:image_link>';
  foreach (array_slice($imgs, 1, 9) as $im) echo '<g:additional_image_link>' . $x($im) . '</g:additional_image_link>';
  echo '<g:availability>' . ($stock > 0 ? 'in stock' : 'out of stock') . '</g:availability>'
    . '<g:inventory>' . max(0, $stock) . '</g:inventory>'
    . '<g:condition>new</g:condition>'
    . ($old > $price ? '<g:price>' . $money($old) . '</g:price><g:sale_price>' . $money($price) . '</g:sale_price>' : '<g:price>' . $money($price) . '</g:price>')
    . ($b !== '' ? '<g:brand>' . $x($b) . '</g:brand>' : '<g:brand>Own Beauty BD</g:brand>')
    . '<g:google_product_category>Health &amp; Beauty &gt; Personal Care &gt; Cosmetics</g:google_product_category>'
    . '<g:product_type>' . $x(trim($cat . (!empty($p['t']) ? ' > ' . $p['t'] : ''), ' >')) . '</g:product_type>'
    . (($count[$gk] ?? 0) > 1 ? '<g:item_group_id>g' . substr(md5($gk), 0, 12) . '</g:item_group_id>' . ($size !== '' ? '<g:size>' . $x($size) . '</g:size>' : '') . ($shade !== '' ? '<g:color>' . $x($shade) . '</g:color>' : '') : '')
    . (!empty($p['sku']) ? '<g:mpn>' . $x($p['sku']) . '</g:mpn>' : '<g:identifier_exists>no</g:identifier_exists>')
    . '<g:custom_label_0>' . $x($cat) . '</g:custom_label_0>'
    . ($old > $price ? '<g:custom_label_1>on sale</g:custom_label_1>' : '')
    . "</item>\n";
}
echo "</channel></rss>\n";
