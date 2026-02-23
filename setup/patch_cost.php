<?php
require_once '../config/db.php';

try {
    $pdo->exec("ALTER TABLE items ADD COLUMN std_cost DECIMAL(10,2) DEFAULT 0.00 AFTER unit");
    echo "<h1>Patch Successful: Added std_cost column to items table.</h1><a href='../index.php'>Go Home</a>";
} catch (PDOException $e) {
    echo "<h1>Patch Error (or already exists): " . $e->getMessage() . "</h1><a href='../index.php'>Go Home</a>";
}
?>
