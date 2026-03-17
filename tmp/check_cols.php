<?php
$_SERVER['HTTP_HOST'] = 'localhost';
require 'config/db.php';
$tables = ['dealers','architects','customers', 'inquiries','followups'];
foreach($tables as $t) {
    echo "Table: $t\n";
    $q = $pdo->query("DESCRIBE $t");
    $fields = $q->fetchAll(PDO::FETCH_COLUMN);
    echo "Has dealer_id: " . (in_array('dealer_id', $fields) ? 'YES' : 'NO') . "\n";
    echo "Has assigned_to: " . (in_array('assigned_to', $fields) ? 'YES' : 'NO') . "\n";
    echo "Has created_by: " . (in_array('created_by', $fields) ? 'YES' : 'NO') . "\n\n";
}
