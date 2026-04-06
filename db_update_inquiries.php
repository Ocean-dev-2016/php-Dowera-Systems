<?php
/**
 * Dowera Systems — Database Migration Script
 * This file adds new client fields to the inquiries table.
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

echo "<html><head><title>DB Update - Inquiries</title>";
echo "<style>
    body { font-family: sans-serif; line-height: 1.6; padding: 20px; background: #f4f4f9; }
    .container { max-width: 800px; margin: auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
    h2 { color: #333; border-bottom: 2px solid #666; padding-bottom: 10px; }
    .success { color: green; font-weight: bold; }
    .warning { color: orange; font-weight: bold; }
    .error { color: red; font-weight: bold; }
    pre { background: #eee; padding: 10px; border: 1px solid #ccc; overflow-x: auto; }
</style></head><body><div class='container'>";

echo "<h2>Dowera Systems - Inquiry Table Migration</h2>";

$queries = [
    "client_name" => "ALTER TABLE `inquiries` ADD COLUMN `client_name` VARCHAR(255) NULL AFTER `lost_reason`",
    "client_mobile_no" => "ALTER TABLE `inquiries` ADD COLUMN `client_mobile_no` VARCHAR(20) NULL AFTER `client_name`",
    "client_contact_person" => "ALTER TABLE `inquiries` ADD COLUMN `client_contact_person` VARCHAR(255) NULL AFTER `client_mobile_no`",
    "client_contact_person_mobile_no" => "ALTER TABLE `inquiries` ADD COLUMN `client_contact_person_mobile_no` VARCHAR(20) NULL AFTER `client_contact_person`"
];

$modifyQuery = "ALTER TABLE `inquiries` MODIFY `lead_type` VARCHAR(20) NULL DEFAULT NULL";

function columnExists($pdo, $table, $column)
{
    $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
    $stmt->execute([$column]);
    return $stmt->rowCount() > 0;
}

try {
    echo "Checking table <code>inquiries</code>...<br><br>";

    // 1. Add Missing Columns
    foreach ($queries as $colName => $sql) {
        if (!columnExists($pdo, 'inquiries', $colName)) {
            echo "Adding <code>$colName</code>... ";
            $pdo->exec($sql);
            echo "<span class='success'>SUCCESS</span><br>";
        } else {
            echo "Column <code>$colName</code> already exists. <span class='warning'>SKIPPED</span><br>";
        }
    }

    // 2. Modify Lead Type
    echo "Modifying lead_type to allow NULL... ";
    $pdo->exec($modifyQuery);
    echo "<span class='success'>SUCCESS</span><br>";

    echo "<br><h3 class='success'>Database update completed successfully!</h3>";
    echo "<p>You can now use the new client fields in the API and CRM.</p>";

} catch (PDOException $e) {
    echo "<br><h3 class='error'>FATAL ERROR:</h3>";
    echo "<pre>" . $e->getMessage() . "</pre>";
    echo "<p>Please ensure you have run the basic setup or check your database permissions.</p>";
}

echo "<br><a href='index.php'>Go to Home</a>";
echo "</div></body></html>";
