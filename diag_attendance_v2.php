<?php
require_once __DIR__ . '/config/db.php';
try {
    $indices = $pdo->query("SHOW INDEX FROM attendance")->fetchAll(PDO::FETCH_ASSOC);
    echo "Indices in attendance table:\n";
    foreach ($indices as $i) {
        echo "- " . $i['Key_name'] . " (" . $i['Column_name'] . ") Unique: " . ($i['Non_unique'] ? 'No' : 'Yes') . "\n";
    }
    
    $cols = $pdo->query("SHOW COLUMNS FROM attendance")->fetchAll(PDO::FETCH_ASSOC);
    echo "\nColumns in attendance table:\n";
    foreach ($cols as $c) {
        echo "- " . $c['Field'] . " (" . $c['Type'] . ") Null: " . $c['Null'] . " Default: " . ($c['Default'] ?? 'NULL') . "\n";
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
