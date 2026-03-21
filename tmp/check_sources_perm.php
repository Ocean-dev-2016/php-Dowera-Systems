<?php
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
require_once 'c:\xampp\htdocs\php-Dowera-Systems\config\db.php';
$stmt = $pdo->query("SELECT * FROM permissions WHERE module IN ('sources', 'inquiry_sources')");
$p = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo json_encode($p, JSON_PRETTY_PRINT);
