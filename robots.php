<?php
// Own Beauty — robots.txt (opened as https://ownbeauty.com.bd/robots.txt)
header('Content-Type: text/plain; charset=utf-8');
if (preg_match('/^inventory\./i', (string)($_SERVER['HTTP_HOST'] ?? ''))) { echo "User-agent: *\nDisallow: /\n"; exit; }   // the inventory subdomain is not for search engines
echo "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /cart\nDisallow: /checkout\nDisallow: /account\nDisallow: /wishlist\nDisallow: /track-order\nDisallow: /order-complete/\nDisallow: /login.php\nDisallow: /reset.php\nDisallow: /update.php\nDisallow: /install.php\n\nSitemap: https://ownbeauty.com.bd/sitemap.xml\n";
