<?php
// Force local mode for CLI
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_ADDR'] = '127.0.0.1';

require_once __DIR__ . '/../config/db.php';

// Check dealers table structure
try {
    $stmt = $pdo->query("DESCRIBE dealers");
    $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    echo "Dealers table columns:\n";
    echo "=====================================\n";
    foreach ($columns as $col) {
        echo "- $col\n";
    }
    
    echo "\n\nTotal columns: " . count($columns) . "\n";
    
    // Check for required columns commonly used in dealers.php
    $required = ['id', 'dealer_name', 'is_active', 'contact_person', 'phone', 'email', 'address'];
    echo "\nRequired columns check:\n";
    foreach ($required as $req) {
        $exists = in_array($req, $columns) ? "✓" : "✗";
        echo "$exists $req\n";
    }
    
    // Check location columns
    echo "\nLocation columns check:\n";
    $locCols = ['country', 'country_id', 'state_id', 'city_id', 'city', 'state', 'pincode'];
    foreach ($locCols as $col) {
        $exists = in_array($col, $columns) ? "✓" : "✗";
        echo "$exists $col\n";
    }
    
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage();
}
