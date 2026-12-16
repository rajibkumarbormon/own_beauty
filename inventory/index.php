<?php
// Own Beauty Inventory: the app page (after logging in).
define('INV', 1);
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
inv_schema(); inv_remember_dir();
if (!isset($_GET['embed'])) {   // opened on its own: show it inside the shop admin
  echo '<!doctype html><meta charset="utf-8"><script>location.replace("../#admin-inv-"+(location.hash.slice(1).split("?")[0]||"dashboard"))</script><a href="../#admin-inv-dashboard">Open the inventory</a>'; exit;
}
if (!inv_user()) { echo '<!doctype html><meta charset="utf-8"><script>top.location.href="../login.php"</script><a href="../login.php" target="_top">Log in</a>'; exit; }
$v = fn($f) => $f . '?v=' . @filemtime(__DIR__ . '/' . $f);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<meta name="inv-t" content="<?= inv_h(inv_csrf()) ?>"><meta name="theme-color" content="#E5436A">
<title>Own Beauty Inventory</title><link rel="icon" href="logo.png"><link rel="stylesheet" href="<?= $v('app.css') ?>">
</head><body class="embed">
<header class="top">
  <button type="button" class="menu" data-act="nav" aria-label="Menu">☰</button>
  <a class="brand" href="#dashboard"><img src="logo.png" alt=""><span><b>Own Beauty BD</b><small>Inventory</small></span></a>
  <span class="who"><?= inv_h(inv_user_label()) ?></span>
  <a class="tb" href="<?= inv_h(SHOP_URL) ?>/" target="_blank" rel="noopener">View shop ↗</a>
  <a class="tb" href="update.php">Update</a>
  <form method="post" action="login.php" class="out"><input type="hidden" name="t" value="<?= inv_h(inv_csrf()) ?>"><button class="tb" name="logout" value="1">Log out</button></form>
</header>
<div class="body">
  <nav class="side" id="side" aria-label="Sections">
    <a href="#dashboard" data-r="dashboard"><span>◧</span>Dashboard</a>
    <a href="#orders" data-r="orders"><span>☰</span>Orders</a>
    <a href="#customers" data-r="customers"><span>☺</span>Customers</a>
    <a href="#messages" data-r="messages"><span>✉</span>Messages &amp; SMS<b class="navbadge" id="msgbadge" hidden></b></a>
    <a href="#reorder" data-r="reorder"><span>↺</span>Re-order reminders</a>
    <a href="#reviews" data-r="reviews"><span>★</span>Review requests</a>
    <a href="#stock" data-r="stock"><span>▦</span>Stock &amp; prices</a>
    <a href="#scan" data-r="scan"><span>▥</span>Scan barcode</a>
    <a href="#purchases" data-r="purchases"><span>⬇</span>Purchases</a>
    <a href="#suppliers" data-r="suppliers"><span>☖</span>Suppliers</a>
    <a href="#wholesale" data-r="wholesale"><span>⇄</span>Wholesale sync</a>
    <a href="#report" data-r="report"><span>▤</span>Reports</a>
    <a href="#history" data-r="history"><span>↻</span>Stock history</a>
    <a href="#users" data-r="users" hidden><span>☻</span>Users &amp; access</a>
  </nav>
  <button type="button" class="scrim" data-act="nav" aria-label="Close menu" hidden></button>
  <main id="app" tabindex="-1"><p class="muted pad">Loading…</p></main>
</div>
<div id="modal" class="modal" hidden></div>
<div id="toast" class="toast" role="status" aria-live="polite" hidden></div>
<script src="<?= $v('app.js') ?>"></script>
</body></html>
