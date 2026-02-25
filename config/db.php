<?php
defined('BASEPATH') or define('BASEPATH', true);

// ─── Database Configuration ─────────────────────────────────
$host = 'localhost';

// Detect environment
$isLocal = (php_sapi_name() === 'cli' || ($_SERVER['HTTP_HOST'] ?? '') === 'localhost' || ($_SERVER['SERVER_ADDR'] ?? '') === '127.0.0.1' || ($_SERVER['SERVER_ADDR'] ?? '') === '::1');

if ($isLocal) {
    $db_name  = 'dowera_lms';
    $username = 'root';
    $password = '';
} else {
    // Live Server Credentials
    $db_name  = 'dowera_crm';
    $username = 'dowera_crm';
    $password = 'zY$&Su(?]v39';
}

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$db_name;charset=utf8mb4",
        $username,
        $password
    );
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
} catch (PDOException $e) {
    if ($isLocal) {
        die("<h3>Database Connection Failed</h3><p>" . $e->getMessage() . "</p>");
    } else {
        die(json_encode([
            'success' => false,
            'message' => 'System unavailable. Please try again later.'
        ]));
    }
}
?>
