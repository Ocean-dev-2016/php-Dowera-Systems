<?php
// One-time logo upload helper - DELETE after use
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['logo'])) {
    $dest = __DIR__ . '/assets/img/dowera_logo.png';
    if (move_uploaded_file($_FILES['logo']['tmp_name'], $dest)) {
        echo 'Logo saved successfully!';
    } else {
        echo 'Failed to save logo.';
    }
    exit;
}
?>
<!DOCTYPE html>
<html>
<head><title>Upload Dowera Logo</title>
<style>body{font-family:sans-serif;padding:2rem;background:#111;color:#fff;}
input[type=file]{padding:.5rem;margin:.5rem 0;}
button{padding:.5rem 1.5rem;background:#CC0000;color:#fff;border:none;border-radius:6px;cursor:pointer;}
</style>
</head>
<body>
<h2>Upload Dowera Logo</h2>
<form method="POST" enctype="multipart/form-data">
    <input type="file" name="logo" accept="image/*" required><br>
    <button type="submit">Upload Logo</button>
</form>
<p style="color:#888;font-size:.8rem;margin-top:1rem;">After uploading, delete this file.</p>
</body>
</html>
