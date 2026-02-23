<?php
http_response_code(403);
?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>403 — Access Denied</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
</head>
<body class="bg-dark text-white d-flex align-items-center justify-content-center" style="min-height:100vh;">
    <div class="text-center px-4">
        <h1 class="display-5 fw-bold mb-3">Access Denied</h1>
        <p class="text-muted">You don't have permission to view this page.</p>
        <a href="/Dowera_Systems/pages/dashboard.php" class="btn btn-outline-light mt-3">
            <i class="bi bi-house-door"></i> Back to Dashboard
        </a>
    </div>
</body>
</html>
