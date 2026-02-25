<?php
require_once __DIR__ . '/config/db.php';

$tables = [
    'architects', 'cities', 'countries', 'customers', 'dealers', 
    'followups', 'inquiries', 'inquiry_sources', 'inquiry_statuses', 
    'roles', 'states', 'users', 'visits', 'attendance', 'api_tokens'
];

foreach ($tables as $table) {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('deleted_at', $cols)) {
            echo "Adding deleted_at to $table... ";
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL");
            echo "Done.\n";
        } else {
            echo "deleted_at already exists in $table.\n";
        }
    } catch (PDOException $e) {
        echo "Error altering $table: " . $e->getMessage() . "\n";
    }
}
echo "Migration complete.";
