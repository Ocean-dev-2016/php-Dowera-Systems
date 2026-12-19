<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';

function usersDebugLog(string $step, array $extra = []): void {
    $dir = dirname(__DIR__) . '/tmp';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $row = [
        'time' => date('c'),
        'step' => $step,
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'uri' => $_SERVER['REQUEST_URI'] ?? '',
        'action' => (string)($_POST['action'] ?? ''),
        'target_id' => (string)($_POST['id'] ?? ''),
        'post_keys' => array_keys($_POST ?? []),
        'has_password_field' => array_key_exists('password', $_POST ?? []) || array_key_exists('new_password', $_POST ?? []),
        'password_filled' => trim((string)($_POST['new_password'] ?? $_POST['password'] ?? '')) !== '',
        'has_old_password_field' => array_key_exists('old_password', $_POST ?? []),
        'session_user_id' => $_SESSION['user_id'] ?? null,
        'session_role' => $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? null),
        'reached_php' => 1,
    ];
    @file_put_contents(
        $dir . '/users_debug.log',
        json_encode(array_merge($row, $extra), JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

usersDebugLog('php_start');
requireAuth();
usersDebugLog('after_auth', [
    'can_users_view' => can('users', 'view') ? 1 : 0,
    'can_users_edit' => can('users', 'edit') ? 1 : 0,
]);
if (!can('users', 'view')) {
    usersDebugLog('deny_users_view');
}
requirePermission('users', 'view');
usersDebugLog('after_view_permission');

$pageTitle = 'Users';
$activeNav = 'users';
$flash = getFlash();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    usersDebugLog('post_received');
    try {
        if ($_POST['action'] == 'add' || $_POST['action'] == 'edit') {
            $isEdit = ($_POST['action'] == 'edit');
            if ($isEdit) {
                if (!can('users', 'edit')) {
                    usersDebugLog('deny_users_edit');
                }
                requirePermission('users', 'edit');
                $userId = (int)($_POST['id'] ?? 0);
                usersDebugLog('edit_permission_ok', ['edit_user_id' => $userId]);
            } else {
                if (!can('users', 'add')) {
                    usersDebugLog('deny_users_add');
                }
                requirePermission('users', 'add');
            }

            $name = sanitize($_POST['name']);
            $username = sanitize($_POST['username']);
            $email = sanitize($_POST['email'] ?? '');
            $phone = sanitize($_POST['phone'] ?? '');
            $roleId = (int)$_POST['role_id'];
            $isActive = isset($_POST['is_active']) ? 1 : ($isEdit ? 0 : 1);
            $disableAutoLogout = isset($_POST['disable_auto_logout']) ? 1 : 0;
            $password = (string)($_POST['new_password'] ?? $_POST['password'] ?? '');

            // Uniqueness checks
            $chkSql = "SELECT COUNT(*) FROM users WHERE (username = ? OR (email <> '' AND email = ?))";
            $chkParams = [$username, $email];
            if ($isEdit) {
                $chkSql .= " AND id <> ?";
                $chkParams[] = $userId;
            }
            $chk = $pdo->prepare($chkSql);
            $chk->execute($chkParams);
            if ((int)$chk->fetchColumn() > 0) throw new Exception('Username or Email already exists.');

            // Handle Profile Photo
            $profilePhoto = null;
            if ($isEdit) {
                $stmt = $pdo->prepare("SELECT profile_photo FROM users WHERE id = ?");
                $stmt->execute([$userId]);
                $profilePhoto = $stmt->fetchColumn();
            }

            if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
                $fileTmpPath = $_FILES['profile_photo']['tmp_name'];
                $fileName = $_FILES['profile_photo']['name'];
                $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
                
                if (in_array($fileExtension, $allowedExtensions)) {
                    $newFileName = 'profile_' . time() . '_' . rand(1000,9999) . '.' . $fileExtension;
                    $uploadFileDir = dirname(__DIR__) . '/assets/uploads/profiles/';
                    if (!is_dir($uploadFileDir)) mkdir($uploadFileDir, 0777, true);
                    if (!file_exists($uploadFileDir . 'index.html')) file_put_contents($uploadFileDir . 'index.html', '');
                    $destPath = $uploadFileDir . $newFileName;

                    if (move_uploaded_file($fileTmpPath, $destPath)) {
                        if ($isEdit && $profilePhoto && file_exists($uploadFileDir . $profilePhoto)) {
                            unlink($uploadFileDir . $profilePhoto);
                        }
                        $profilePhoto = $newFileName;
                    }
                }
            }

            if ($isEdit) {
                $sql = "UPDATE users SET name=?, username=?, email=?, phone=?, role_id=?, dealer_id=?, is_active=?, disable_auto_logout=?, profile_photo=?, punch_in_time=?, punch_out_time=?";
                $params = [$name, $username, $email, $phone, $roleId, (int)$_POST['dealer_id'] ?: null, $isActive, $disableAutoLogout, $profilePhoto, $_POST['punch_in_time'] ?: null, $_POST['punch_out_time'] ?: null];
                if (trim($password) !== '') {
                    $sql .= ", password=?, raw_password=?";
                    $params[] = password_hash($password, PASSWORD_DEFAULT);
                    $params[] = $password;
                }
                $sql .= " WHERE id=?";
                $params[] = $userId;
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                usersDebugLog('edit_db_updated', [
                    'edit_user_id' => $userId,
                    'password_updated' => trim($password) !== '' ? 1 : 0,
                ]);
                setFlash('success', 'User updated successfully!');
            } else {
                $stmt = $pdo->prepare("INSERT INTO users (name, username, email, phone, password, raw_password, role_id, dealer_id, is_active, disable_auto_logout, profile_photo, punch_in_time, punch_out_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$name, $username, $email, $phone, password_hash($password, PASSWORD_DEFAULT), $password, $roleId, (int)$_POST['dealer_id'] ?: null, $isActive, $disableAutoLogout, $profilePhoto, $_POST['punch_in_time'] ?: '09:00:00', $_POST['punch_out_time'] ?: '18:00:00']);
                setFlash('success', 'User added successfully!');
            }
        } elseif ($_POST['action'] == 'delete') {
            requirePermission('users', 'delete');
            if ((int)$_POST['id'] === (int)$_SESSION['user_id']) {
                throw new Exception("You cannot delete yourself.");
            }
            $stmt = $pdo->prepare("DELETE FROM users WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'User deleted successfully!');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        usersDebugLog('post_error', ['error' => $e->getMessage()]);
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    usersDebugLog('post_redirect');
    // Redirect back to the proper path under /pages
    redirect('pages/users.php');
}

$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');
$userId    = (int)$_SESSION['user_id'];
$dealerId  = $_SESSION['dealer_id'] ?? null;

$usersSql = "SELECT u.*, r.role_name, r.role_slug FROM users u JOIN roles r ON u.role_id = r.id";
$usersParams = [];

if ($roleSlug === 'dealer' && $dealerId) {
    $usersSql .= " WHERE u.id = ? OR u.dealer_id = ?";
    $usersParams = [$userId, (int)$dealerId];
} elseif (!$isManager) {
    $usersSql .= " WHERE u.id = ?";
    $usersParams = [$userId];
}
$usersSql .= " ORDER BY u.id DESC";
$uStmt = $pdo->prepare($usersSql);
$uStmt->execute($usersParams);
$users = $uStmt->fetchAll();

$rolesSql = "SELECT id, role_name, role_slug FROM roles WHERE is_active = 1";
if (!$isManager) {
    $rolesSql .= " AND role_slug NOT IN ('super_admin', 'admin')";
}
$rolesSql .= " ORDER BY role_name";
$roles = $pdo->query($rolesSql)->fetchAll();

$dealerListSql = "SELECT id, dealer_name FROM dealers WHERE is_active = 1";
if ($roleSlug === 'dealer' && $dealerId) {
    $dealerListSql .= " AND id = " . (int)$dealerId;
}
$dealerListSql .= " ORDER BY dealer_name";
$allDealers = $pdo->query($dealerListSql)->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">User Management</h4>
    <?php if (can('users','add')): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#userModal">
            <i class="bi bi-person-plus me-2"></i>Add User
        </button>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <table class="table table-hover align-middle mb-0">
            <thead class="bg-light text-secondary">
                <tr>
                    <th class="ps-4">Name</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Created At</th>
                    <th class="text-end pe-4">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td class="ps-4">
                        <div class="d-flex align-items-center">
                            <div class="rounded-circle bg-light d-flex align-items-center justify-content-center me-3" style="width: 32px; height: 32px; overflow: hidden; border: 1px solid #eee;">
                                <?php if ($u['profile_photo']): ?>
                                    <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($u['profile_photo']) ?>" class="w-100 h-100 object-fit-cover">
                                <?php else: ?>
                                    <span class="text-primary fw-bold" style="font-size: 0.8rem;"><?= strtoupper(substr($u['name'], 0, 1)) ?></span>
                                <?php endif; ?>
                            </div>
                            <span class="fw-bold"><?php echo ucwords(htmlspecialchars($u['name'])); ?></span>
                        </div>
                    </td>
                    <td class="small text-muted">@<?php echo htmlspecialchars($u['username']); ?></td>
                    <td>
                        <span class="badge bg-secondary opacity-75 fw-medium">
                            <?php echo ucwords(htmlspecialchars($u['role_name'])); ?>
                        </span>
                    </td>
                    <td>
                        <?php if ((int)$u['is_active'] === 1): ?>
                            <span class="badge bg-success">Active</span>
                        <?php else: ?>
                            <span class="badge bg-danger">Inactive</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo date('d M Y', strtotime($u['created_at'])); ?></td>
                    <td class="text-end pe-4">
                        <?php if (can('users','edit')): ?>
                            <button type="button"
                                    class="btn btn-sm btn-outline-primary me-1"
                                    data-bs-toggle="modal"
                                    data-bs-target="#userEditModal"
                                    data-id="<?= (int)$u['id']; ?>"
                                    data-name="<?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-email="<?= htmlspecialchars($u['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                    data-phone="<?= htmlspecialchars($u['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                    data-role-id="<?= (int)$u['role_id']; ?>"
                                    data-dealer-id="<?= (int)($u['dealer_id'] ?? 0); ?>"
                                    data-is-active="<?= (int)$u['is_active']; ?>"
                                    data-disable-auto-logout="<?= (int)($u['disable_auto_logout'] ?? 0); ?>"
                                    data-photo="<?= htmlspecialchars($u['profile_photo'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                    data-raw-password="<?= htmlspecialchars($u['raw_password'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                    data-punch-in="<?= htmlspecialchars($u['punch_in_time'] ?? '09:00:00'); ?>"
                                    data-punch-out="<?= htmlspecialchars($u['punch_out_time'] ?? '18:00:00'); ?>">
                                <i class="bi bi-pencil"></i>
                            </button>
                        <?php endif; ?>

                        <?php if($u['id'] != $_SESSION['user_id'] && can('users','delete')): ?>
                            <form method="POST" class="d-inline"
                                  data-confirm="Delete this user?"
                                  data-confirm-title="Delete User"
                                  data-confirm-ok="Yes, Delete"
                                  data-confirm-cancel="Cancel">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo $u['id']; ?>">
                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                            </form>
                        <?php else: ?>
                            <small class="text-muted">Current User</small>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal -->
<div class="modal fade" id="userModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content" enctype="multipart/form-data">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold">Add New User</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="add">
                <div class="mb-3">
                    <label class="form-label fw-bold">Full Name</label>
                    <input type="text" name="name" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Username</label>
                    <input type="text" name="username" class="form-control" required>
                </div>
                <div class="form-grid-2 row">
                    <div class="mb-3 col-md-6">
                        <label class="form-label fw-bold small">Email</label>
                        <input type="email" name="email" class="form-control">
                    </div>
                    <div class="mb-3 col-md-6">
                        <label class="form-label fw-bold small">Phone</label>
                        <input type="text" name="phone" class="form-control">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">Password</label>
                    <input type="password" name="new_password" class="form-control" required autocomplete="new-password">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">Profile Photo</label>
                    <input type="file" name="profile_photo" class="form-control" accept="image/*">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Role</label>
                    <select name="role_id" class="form-select user-role-select" required>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= $r['id']; ?>" data-slug="<?= $r['role_slug']; ?>"><?= htmlspecialchars($r['role_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3 dealer-select-wrap" style="display:none;">
                    <label class="form-label fw-bold">Link to Dealer</label>
                    <select name="dealer_id" class="form-select">
                        <option value="">-- Select Dealer --</option>
                        <?php foreach ($allDealers as $d): ?>
                            <option value="<?= $d['id']; ?>"><?= htmlspecialchars($d['dealer_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label fw-bold small">Default Punch In</label>
                        <input type="time" name="punch_in_time" class="form-control" value="09:00">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label fw-bold small">Default Punch Out</label>
                        <input type="time" name="punch_out_time" class="form-control" value="18:00">
                    </div>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="disable_auto_logout" id="disableAutoLogout" value="1">
                    <label class="form-check-label fw-bold" for="disableAutoLogout">Disable Auto Logout</label>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Create User</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Modal -->
<div class="modal fade" id="userEditModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content" enctype="multipart/form-data">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold">Edit User</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="editUserId" value="">
                <div class="mb-3">
                    <label class="form-label fw-bold">Full Name</label>
                    <input type="text" name="name" id="editName" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Username</label>
                    <input type="text" name="username" id="editUsername" class="form-control" required>
                </div>
                <div class="form-grid-2 row">
                    <div class="mb-3 col-md-6">
                        <label class="form-label fw-bold small">Email</label>
                        <input type="email" name="email" id="editEmail" class="form-control">
                    </div>
                    <div class="mb-3 col-md-6">
                        <label class="form-label fw-bold small">Phone</label>
                        <input type="text" name="phone" id="editPhone" class="form-control">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">Current Password</label>
                    <input type="text" id="editRawPassword" class="form-control" readonly style="background: #f1f1f1;" autocomplete="off">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">New Password (optional)</label>
                    <input type="password" name="new_password" class="form-control" autocomplete="new-password">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold small">Update Profile Photo</label>
                    <div class="d-flex align-items-center gap-3">
                        <div id="editPhotoPreview" class="rounded-circle border" style="width: 40px; height: 40px; overflow: hidden; background: #f8f9fa;"></div>
                        <input type="file" name="profile_photo" class="form-control" accept="image/*">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Role</label>
                    <select name="role_id" id="editRoleId" class="form-select user-role-select" required>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= $r['id']; ?>" data-slug="<?= $r['role_slug']; ?>"><?= htmlspecialchars($r['role_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3 dealer-select-wrap" style="display:none;">
                    <label class="form-label fw-bold">Link to Dealer</label>
                    <select name="dealer_id" id="editDealerId" class="form-select">
                        <option value="">-- Select Dealer --</option>
                        <?php foreach ($allDealers as $d): ?>
                            <option value="<?= $d['id']; ?>"><?= htmlspecialchars($d['dealer_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label fw-bold small">Punch In Time</label>
                        <input type="time" name="punch_in_time" id="editPunchIn" class="form-control">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label fw-bold small">Punch Out Time</label>
                        <input type="time" name="punch_out_time" id="editPunchOut" class="form-control">
                    </div>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="is_active" id="editIsActive" value="1">
                    <label class="form-check-label fw-bold" for="editIsActive">Active</label>
                </div>
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" name="disable_auto_logout" id="editDisableAutoLogout" value="1">
                    <label class="form-check-label fw-bold" for="editDisableAutoLogout">Disable Auto Logout</label>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const editModal = document.getElementById('userEditModal');
    if (!editModal) return;

    editModal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        if (!button) return;

        document.getElementById('editUserId').value = button.getAttribute('data-id') || '';
        document.getElementById('editName').value = button.getAttribute('data-name') || '';
        document.getElementById('editUsername').value = button.getAttribute('data-username') || '';
        document.getElementById('editEmail').value = button.getAttribute('data-email') || '';
        document.getElementById('editPhone').value = button.getAttribute('data-phone') || '';
        document.getElementById('editRoleId').value = button.getAttribute('data-role-id') || '';
        document.getElementById('editDealerId').value = button.getAttribute('data-dealer-id') || '';
        document.getElementById('editIsActive').checked = (button.getAttribute('data-is-active') === '1');
        document.getElementById('editDisableAutoLogout').checked = (button.getAttribute('data-disable-auto-logout') === '1');
        document.getElementById('editPunchIn').value = button.getAttribute('data-punch-in') || '09:00:00';
        document.getElementById('editPunchOut').value = button.getAttribute('data-punch-out') || '18:00:00';
        document.getElementById('editRawPassword').value = button.getAttribute('data-raw-password') || 'Not Set (Old User)';

        // Trigger role change visibility
        const roleSel = document.getElementById('editRoleId');
        const slug = roleSel.options[roleSel.selectedIndex].getAttribute('data-slug');
        const dWrap = editModal.querySelector('.dealer-select-wrap');
        if (dWrap) dWrap.style.display = (slug === 'dealer') ? 'block' : 'none';

        const photo = button.getAttribute('data-photo');
        const preview = document.getElementById('editPhotoPreview');
        if (photo) {
            preview.innerHTML = `<img src="<?= BASE_URL ?>assets/uploads/profiles/${photo}" class="w-100 h-100 object-fit-cover">`;
        } else {
            preview.innerHTML = '';
        }

        // Clear any previously typed password
        const pwd = editModal.querySelector('input[name="new_password"]');
        if (pwd) pwd.value = '';
    });

    document.querySelectorAll('.user-role-select').forEach(sel => {
        sel.addEventListener('change', function() {
            const slug = this.options[this.selectedIndex].getAttribute('data-slug');
            const wrap = this.closest('.modal-body').querySelector('.dealer-select-wrap');
            if (wrap) wrap.style.display = (slug === 'dealer') ? 'block' : 'none';
        });
    });
});
</script>

<?php include '../includes/footer.php'; ?>
