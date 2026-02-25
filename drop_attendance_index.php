<?php
require_once __DIR__ . '/config/db.php';

echo "Dropping user_date index from attendance table...\n";

try {
    $pdo->exec("ALTER TABLE attendance DROP INDEX user_date");
    echo "Successfully dropped user_date index.\n";
} catch (Exception $e) {
    echo "Error dropping index: " . $e->getMessage() . "\n";
}
