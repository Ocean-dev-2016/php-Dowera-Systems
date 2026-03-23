<?php
try {
    $pdo = new PDO('mysql:host=localhost;dbname=dowera_lms', 'root', '');
    $stmt = $pdo->query('DESCRIBE inquiries');
    while($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        echo $row['Field'] . ' => ' . $row['Null'] . ' (' . $row['Type'] . ')' . "\n";
    }
} catch (Exception $e) {
    echo $e->getMessage();
}
