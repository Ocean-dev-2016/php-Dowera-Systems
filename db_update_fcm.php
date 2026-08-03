<?php
/**
 * Dowera Systems — Database Migration Script for FCM
 * This file adds fcm_token field to the users table.
 */

// Basic error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Set directory context
$root = __DIR__;
require_once $root . '/config/db.php';

// Check if we have $pdo from config/db.php
if (!isset($pdo)) {
    die("<h1 style='color:red'>Configuration Error: \$pdo variable not found.</h1>");
}

header('Content-Type: text/html; charset=utf-8');

echo "<html><head><title>DB Update - FCM Integration</title>";
echo "<style>
    body { font-family: sans-serif; line-height: 1.6; padding: 20px; background: #f4f4f9; }
    .container { max-width: 800px; margin: auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
    h2 { color: #333; border-bottom: 2px solid #666; padding-bottom: 10px; }
    .success { color: green; font-weight: bold; }
    .warning { color: orange; font-weight: bold; }
    .error { color: red; font-weight: bold; }
    pre { background: #eee; padding: 10px; border: 1px solid #ccc; overflow-x: auto; }
</style></head><body><div class='container'>";

echo "<h2>Dowera Systems - FCM Token Table Migration</h2>";

function columnExists($pdo, $table, $column)
{
    try {
        $pdo->query("SELECT `$column` FROM `$table` LIMIT 1");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

try {
    echo "Checking table <code>users</code>...<br><br>";

    if (!columnExists($pdo, 'users', 'fcm_token')) {
        echo "Adding <code>fcm_token</code> column to <code>users</code> table... ";
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `fcm_token` VARCHAR(255) NULL AFTER `last_login`");
        echo "<span class='success'>SUCCESS</span><br>";
    } else {
        echo "Column <code>fcm_token</code> already exists. <span class='warning'>SKIPPED</span><br>";
    }

    echo "<br><h3 class='success'>Database update completed successfully!</h3>";
    echo "<p>The users table is now updated with fcm_token field.</p>";

} catch (PDOException $e) {
    echo "<br><h3 class='error'>FATAL ERROR:</h3>";
    echo "<pre>" . $e->getMessage() . "</pre>";
}

echo "<br><a href='index.php'>Go to Home</a>";
echo "</div></body></html>";
