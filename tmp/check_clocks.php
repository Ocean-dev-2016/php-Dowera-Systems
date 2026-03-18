<?php
$_SERVER['HTTP_HOST'] = 'localhost';
require 'c:/xampp/htdocs/php-Dowera-Systems/config/db.php';
$php_now = date('Y-m-d H:i:s');
$db_now = $pdo->query("SELECT NOW() as db_now")->fetchColumn();
echo "PHP Date: $php_now\n";
echo "DB Date: $db_now\n";
