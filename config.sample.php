<?php
// ======================================================
//  Own Beauty — settings. Rename this file to config.php
// ======================================================
// Fill in the MySQL database you created in cPanel → MySQL® Databases.
// The database name and user usually start with your cPanel username, e.g. myacc_ownbeauty
define('DB_DSN',  'mysql:host=localhost;dbname=CPANELUSER_ownbeauty;charset=utf8mb4');
define('DB_USER', 'CPANELUSER_obuser');
define('DB_PASS', 'PUT-THE-DATABASE-PASSWORD-HERE');

// Biggest picture you can upload from the admin (in megabytes).
define('MAX_UPLOAD_MB', 5);
