<?php
if (isset($_POST['setup'])) {
    $host = 'localhost';
    $db_name = 'matru_krupa_erp'; // The DB must exist, or we can try to create it if we connect without a dbname first.
    $username = 'root';
    $password = 'root';

    try {
        // Connect without database selected first
        $pdo = new PDO("mysql:host=$host;charset=utf8", $username, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // Create Database if not exists
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db_name`");
        $pdo->exec("USE `$db_name`");

        // Read SQL file
        $sql = file_get_contents('../database_schema.sql');
        
        // Execute SQL
        $pdo->exec($sql);
        
        $message = "Database setup successfully! <br> You can now <a href='../index.php'>Login</a> with <b>admin / password</b>";
        $type = "success";
    } catch (PDOException $e) {
        $message = "Error: " . $e->getMessage();
        $type = "danger";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Setup</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex align-items-center justify-content-center" style="height: 100vh;">
    <div class="card shadow p-4" style="max-width: 500px; width: 100%;">
        <h3 class="mb-3 text-center">System Setup</h3>
        <p class="text-muted text-center">Click below to initialize the database and tables.</p>
        
        <?php if(isset($message)): ?>
            <div class="alert alert-<?php echo $type; ?>"><?php echo $message; ?></div>
        <?php endif; ?>

        <form method="POST">
            <button type="submit" name="setup" class="btn btn-primary w-100 btn-lg">Run Database Setup</button>
        </form>
    </div>
</body>
</html>
