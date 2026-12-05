<?php
// Own Beauty BD — sitemap.xml for Google / Bing (opened as https://ownbeauty.com.bd/sitemap.xml).
// Lists the home page, every product with a photo, categories, brands, custom pages, blog posts and info pages.
require __DIR__ . '/seo.php';
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: max-age=3600');
$u = [];
$add = function (string $loc, int $ms = 0, string $freq = 'weekly', string $pri = '0.6', string $img = '', string $title = '') use (&$u) { $u[$loc] = [$loc, $ms, $freq, $pri, $img, $title]; };
$add(SEO_SITE . '/', 0, 'daily', '1.0');
foreach (['shop' => '0.8', 'offers' => '0.8', 'bestsellers' => '0.7', 'new-arrivals' => '0.7', 'brands' => '0.6', 'blog' => '0.5'] as $p => $pri) $add(SEO_SITE . "/$p", 0, 'daily', $pri);
foreach (seo_cats() as $c) $add(SEO_SITE . '/category/' . seo_slug($c['id']), 0, 'daily', '0.8');
foreach (seo_sub_pages() as [$c, $s]) $add(SEO_SITE . '/category/' . seo_slug($c) . '/' . $s, 0, 'daily', '0.7');
foreach (seo_coll_pages() as [$cs, $ts]) $add(SEO_SITE . '/collection/' . $cs . ($ts !== '' ? '/' . $ts : ''), 0, 'daily', $ts === '' ? '0.8' : '0.6');
$bc = seo_brand_counts();
foreach (seo_brands() as $b) if (($bc[$b] ?? 0) >= SEO_MIN_BRAND) $add(SEO_SITE . '/brand/' . seo_slug($b), 0, 'weekly', '0.6');
foreach (seo_visible() as $id => $p) $add(seo_purl((string)$id), (int)($p['_t'] ?? 0), 'weekly', '0.9', implode(' ', seo_imgs((string)$id, $p)), (string)($p['n'] ?? ''));
foreach (seo_col('pages') as $id => $pg) if (!empty($pg['title'])) $add(SEO_SITE . '/page/' . rawurlencode((string)$id), (int)($pg['_t'] ?? 0), 'weekly', '0.6');
foreach (seo_guides() as $id => $t) $add(SEO_SITE . '/blog/' . $id, 0, 'monthly', '0.5');
foreach (['about', 'contact', 'faq', 'delivery', 'returns', 'terms', 'privacy'] as $p) $add(SEO_SITE . "/$p", 0, 'monthly', '0.3');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
foreach ($u as [$loc, $ms, $freq, $pri, $img, $title]) {
  echo '<url><loc>' . seo_e($loc) . '</loc>' . ($ms > 0 ? '<lastmod>' . gmdate('Y-m-d', (int)($ms / 1000)) . '</lastmod>' : '')
    . "<changefreq>$freq</changefreq><priority>$pri</priority>"
    . implode('', array_map(fn($i) => '<image:image><image:loc>' . seo_e($i) . '</image:loc></image:image>', array_filter(explode(' ', $img), fn($i) => $i !== '' && substr($i, -9) !== '/logo.png'))) . "</url>\n";
}
echo "</urlset>\n";
