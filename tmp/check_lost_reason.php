<?php
// Force local mode for CLI
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../config/db.php';

// Check if lost_reason column exists
try {
    $stmt = $pdo->query("DESCRIBE inquiries");
    $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    echo "Checking 'lost_reason' column in 'inquiries' table:\n";
    echo "----------------------------------------\n";
    
    if (in_array('lost_reason', $columns)) {
        echo "✓ 'lost_reason' column EXISTS\n\n";
        
        // Get column details
        $stmt = $pdo->query("SHOW FULL COLUMNS FROM inquiries WHERE Field = 'lost_reason'");
        $colInfo = $stmt->fetch(PDO::FETCH_ASSOC);
        print_r($colInfo);
    } else {
        echo "✗ 'lost_reason' column DOES NOT EXIST\n\n";
        echo "Run this SQL to add it:\n";
        echo "----------------------------------------\n";
        echo "ALTER TABLE inquiries ADD COLUMN lost_reason TEXT NULL;\n";
    }
    
    echo "\n\nAll columns in inquiries table:\n";
    print_r($columns);
    
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage();
}
