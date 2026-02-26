<?php
/**
 * Attendance Module Migration Script
 * Run this file once to add attendance fields to users table
 * 
 * Access: http://localhost/php-Dowera-Systems/setup/attendance_migration.php
 */

require_once __DIR__ . '/../config/db.php';

echo "<h1>Attendance Module Migration</h1>";

try {
    // Check if columns already exist
    $stmt = $pdo->query("DESCRIBE users");
    $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    $newColumns = [
        'punch_in_time' => 'TIME NULL DEFAULT \'09:00:00\'',
        'punch_out_time' => 'TIME NULL DEFAULT \'18:00:00\'',
        'punch_in_latitude' => 'DECIMAL(10,8) NULL',
        'punch_in_longitude' => 'DECIMAL(11,8) NULL',
        'punch_in_photo' => 'VARCHAR(255) NULL',
        'punch_in_datetime' => 'DATETIME NULL',
        'punch_out_latitude' => 'DECIMAL(10,8) NULL',
        'punch_out_longitude' => 'DECIMAL(11,8) NULL',
        'punch_out_photo' => 'VARCHAR(255) NULL',
        'punch_out_datetime' => 'DATETIME NULL',
        'last_punch_date' => 'DATE NULL'
    ];
    
    $added = 0;
    $skipped = 0;
    
    foreach ($newColumns as $column => $definition) {
        if (in_array($column, $columns)) {
            echo "<p>Column '$column' already exists - skipping</p>";
            $skipped++;
        } else {
            $sql = "ALTER TABLE users ADD COLUMN $column $definition";
            $pdo->exec($sql);
            echo "<p>Added column: $column</p>";
            $added++;
        }
    }
    
    echo "<h2>Migration Complete!</h2>";
    echo "<p>Added: $added columns</p>";
    echo "<p>Skipped: $skipped columns</p>";
    
} catch (PDOException $e) {
    echo "<h2>Error</h2>";
    echo "<p>" . $e->getMessage() . "</p>";
}
?>
