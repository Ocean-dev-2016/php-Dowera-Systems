<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';

requireAuth();

$pageTitle = 'Edit Profile';
$activeNav = 'profile';
$userId = $_SESSION['user_id'];

$error = '';
$success = '';

// Fetch current user details
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$userId]);
$user = $stmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = sanitize($_POST['name'] ?? '');
    $email = sanitize($_POST['email'] ?? '');
    $phone = sanitize($_POST['phone'] ?? '');
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    try {
        // Validation
        if (empty($name)) {
            throw new Exception("Name is required.");
        }

        if ($newPassword !== '' && $newPassword !== $confirmPassword) {
            throw new Exception("Passwords do not match.");
        }

        // Handle Profile Photo Upload
        $profilePhoto = $user['profile_photo'];
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $fileTmpPath = $_FILES['profile_photo']['tmp_name'];
            $fileName = $_FILES['profile_photo']['name'];
            $fileSize = $_FILES['profile_photo']['size'];
            $fileType = $_FILES['profile_photo']['type'];
            $fileNameCmps = explode(".", $fileName);
            $fileExtension = strtolower(end($fileNameCmps));

            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
            if (in_array($fileExtension, $allowedExtensions)) {
                $newFileName = 'profile_' . $userId . '_' . time() . '.' . $fileExtension;
                $uploadFileDir = dirname(__DIR__) . '/assets/uploads/profiles/';
                if (!is_dir($uploadFileDir)) {
                    mkdir($uploadFileDir, 0777, true);
                }
                
                // Add index.html to prevent directory listing if folder was just created
                if (!file_exists($uploadFileDir . 'index.html')) {
                    file_put_contents($uploadFileDir . 'index.html', '');
                }

                $destPath = $uploadFileDir . $newFileName;

                if (move_uploaded_file($fileTmpPath, $destPath)) {
                    // Delete old photo if exists
                    if ($profilePhoto && file_exists($uploadFileDir . $profilePhoto)) {
                        unlink($uploadFileDir . $profilePhoto);
                    }
                    $profilePhoto = $newFileName;
                } else {
                    throw new Exception("Error moving the uploaded file.");
                }
            } else {
                throw new Exception("Upload failed. Allowed types: " . implode(',', $allowedExtensions));
            }
        }

        // Update database
        $sql = "UPDATE users SET name = ?, email = ?, phone = ?, profile_photo = ?";
        $params = [$name, $email, $phone, $profilePhoto];

        if (!empty($newPassword)) {
            $sql .= ", password = ?, raw_password = ?";
            $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
            $params[] = $newPassword;
        }

        $sql .= " WHERE id = ?";
        $params[] = $userId;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        // Update session
        $_SESSION['name'] = $name;

        $success = "Profile updated successfully!";
        
        // Refresh user data
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

include '../includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <div class="card border-0 shadow-sm overflow-hidden" style="border-radius: 20px;">
            <div class="card-header bg-primary text-white p-4 text-center border-0" style="background: linear-gradient(135deg, #CC0000, #990000) !important;">
                <h4 class="mb-0 fw-bold">User Profile</h4>
                <p class="mb-0 opacity-75 small text-uppercase tracking-wider mt-1">Manage your personal information</p>
            </div>
            <div class="card-body p-4 p-lg-5">
                <?php if ($error): ?>
                    <div class="alert alert-danger border-0 shadow-sm d-flex align-items-center mb-4" style="border-radius:12px;">
                        <i class="bi bi-exclamation-triangle-fill me-3 fs-4"></i>
                        <div><?= htmlspecialchars($error) ?></div>
                    </div>
                <?php endif; ?>

                <?php if ($success): ?>
                    <div class="alert alert-success border-0 shadow-sm d-flex align-items-center mb-4" style="border-radius:12px;">
                        <i class="bi bi-check-circle-fill me-3 fs-4"></i>
                        <div><?= htmlspecialchars($success) ?></div>
                    </div>
                <?php endif; ?>

                <form method="POST" enctype="multipart/form-data">
                    <!-- Profile Photo Section -->
                    <div class="text-center mb-5">
                        <div class="position-relative d-inline-block">
                            <div class="profile-photo-preview border-2 border-primary border p-1" style="width: 120px; height: 120px; border-radius: 50%; overflow: hidden; background: #f8f9fa;">
                                <?php if ($user['profile_photo']): ?>
                                    <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($user['profile_photo']) ?>" id="avatarPreview" class="w-100 h-100 object-fit-cover rounded-circle">
                                <?php else: ?>
                                    <div id="avatarPlaceholder" class="w-100 h-100 d-flex align-items-center justify-content-center bg-light text-primary fs-1 fw-bold">
                                        <?= strtoupper(substr($user['name'], 0, 1)) ?>
                                    </div>
                                    <img id="avatarPreview" class="w-100 h-100 object-fit-cover rounded-circle d-none">
                                <?php endif; ?>
                            </div>
                            <label for="profile_photo" class="btn btn-primary btn-sm rounded-circle position-absolute bottom-0 end-0 shadow-sm p-0 d-flex align-items-center justify-content-center" style="width: 32px; height: 32px; border: 2px solid white; cursor: pointer;">
                                <i class="bi bi-camera-fill"></i>
                            </label>
                            <input type="file" name="profile_photo" id="profile_photo" class="d-none" accept="image/*" onchange="previewImage(this)">
                        </div>
                        <h5 class="mt-3 mb-1 fw-bold"><?= htmlspecialchars($user['name']) ?></h5>
                        <p class="text-primary small mb-1 fw-medium">@<?= htmlspecialchars($user['username']) ?></p>
                        <p class="text-muted small mb-0"><?= htmlspecialchars($_SESSION['role_name'] ?? 'User') ?></p>
                    </div>

                    <div class="row g-4">
                        <div class="col-md-6">
                            <label class="form-label small text-uppercase fw-bold text-muted tracking-wide mb-2">Username (Login ID)</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-shield-lock text-primary"></i></span>
                                <input type="text" class="form-control bg-light border-0" value="<?= htmlspecialchars($user['username'] ?? '') ?>" readonly disabled>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small text-uppercase fw-bold text-muted tracking-wide mb-2">Full Name</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-person text-primary"></i></span>
                                <input type="text" name="name" class="form-control bg-light border-0" value="<?= htmlspecialchars($user['name'] ?? '') ?>" required>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small text-uppercase fw-bold text-muted tracking-wide mb-2">Email Address</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-envelope text-primary"></i></span>
                                <input type="email" name="email" class="form-control bg-light border-0" value="<?= htmlspecialchars($user['email'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small text-uppercase fw-bold text-muted tracking-wide mb-2">Phone Number</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-0"><i class="bi bi-phone text-primary"></i></span>
                                <input type="text" name="phone" class="form-control bg-light border-0" value="<?= htmlspecialchars($user['phone'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="col-12 mt-5">
                            <hr class="text-muted opacity-25">
                            <h6 class="fw-bold mb-3 mt-4 text-primary">Security Settings</h6>
                            <p class="text-muted small mb-4">Leave password fields blank if you don't want to change it.</p>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small text-uppercase fw-bold text-muted tracking-wide mb-2">New Password</label>
                            <input type="password" name="new_password" class="form-control bg-light border-0" placeholder="••••••••">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small text-uppercase fw-bold text-muted tracking-wide mb-2">Confirm Password</label>
                            <input type="password" name="confirm_password" class="form-control bg-light border-0" placeholder="••••••••">
                        </div>

                        <div class="col-12 mt-5 text-center">
                            <button type="submit" class="btn btn-primary px-5 py-3 fw-bold rounded-pill shadow-sm" style="background: linear-gradient(135deg, #CC0000, #990000); border: none;">
                                <i class="bi bi-save2-fill me-2"></i> Update Profile
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<style>
.object-fit-cover { object-fit: cover; }
.tracking-wide { letter-spacing: 0.5px; }
.input-group-text { border-top-left-radius: 12px !important; border-bottom-left-radius: 12px !important; }
.form-control { border-top-right-radius: 12px !important; border-bottom-right-radius: 12px !important; }
.form-control:focus { background-color: #fff; box-shadow: 0 0 0 0.25rem rgba(204, 0, 0, 0.15); }
.btn-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 20px rgba(204, 0, 0, 0.2) !important; transition: all 0.3s ease; }
</style>

<script>
function previewImage(input) {
    if (input.files && input.files[0]) {
        var reader = new FileReader();
        reader.onload = function(e) {
            const preview = document.getElementById('avatarPreview');
            const placeholder = document.getElementById('avatarPlaceholder');
            
            preview.src = e.target.result;
            preview.classList.remove('d-none');
            if (placeholder) placeholder.classList.add('d-none');
        }
        reader.readAsDataURL(input.files[0]);
    }
}
</script>

<?php include '../includes/footer.php'; ?>
