<?php
try {
    $pdo = new PDO('mysql:host=localhost;dbname=dowera_lms', 'root', '');
    $stmt = $pdo->query("SHOW CREATE TABLE inquiries");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    echo $row['Create Table'];
} catch (Exception $e) {
    echo $e->getMessage();
}
