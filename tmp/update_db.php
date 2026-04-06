<?php
try {
    $pdo = new PDO('mysql:host=localhost;dbname=dowera_crm', 'root', '');
    $pdo->exec("ALTER TABLE inquiries ADD COLUMN client_contact_person VARCHAR(150) AFTER client_mobile, ADD COLUMN client_contact_number VARCHAR(25) AFTER client_contact_person");
    echo "OK";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage();
}
?>