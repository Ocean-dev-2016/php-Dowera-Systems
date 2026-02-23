<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('users', 'view');

$pageTitle = 'Users';
$activeNav = 'users';
$flash = getFlash();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] == 'add') {
            requirePermission('users', 'add');
            $stmt = $pdo->prepare("
                INSERT INTO users (name, username, email, password, role_id, is_active)
                VALUES (?, ?, ?, ?, ?, 1)
            ");
            $stmt->execute([
                sanitize($_POST['name']),
                sanitize($_POST['username']),
                sanitize($_POST['email'] ?? ''),
                password_hash($_POST['password'], PASSWORD_DEFAULT),
                (int)$_POST['role_id']
            ]);
            setFlash('success', 'User added successfully!');
        } elseif ($_POST['action'] == 'edit') {
            requirePermission('users', 'edit');
            $userId = (int)($_POST['id'] ?? 0);
            if ($userId <= 0) throw new Exception('Invalid user.');

            $name = sanitize($_POST['name']);
            $username = sanitize($_POST['username']);
            $email = sanitize($_POST['email'] ?? '');
            $roleId = (int)$_POST['role_id'];
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            $newPassword = (string)($_POST['password'] ?? '');

            // Basic uniqueness checks for clearer errors than a generic SQL exception.
            $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?");
            $chk->execute([$username, $userId]);
            if ((int)$chk->fetchColumn() > 0) throw new Exception('Username already exists.');

            if ($email !== '') {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?");
                $chk->execute([$email, $userId]);
                if ((int)$chk->fetchColumn() > 0) throw new Exception('Email already exists.');
            }

            if ($userId === (int)$_SESSION['user_id'] && $isActive === 0) {
                throw new Exception('You cannot deactivate yourself.');
            }

            $pdo->beginTransaction();
            if (trim($newPassword) !== '') {
                $stmt = $pdo->prepare("UPDATE users SET name=?, username=?, email=?, password=?, role_id=?, is_active=? WHERE id=?");
                $stmt->execute([$name, $username, $email, password_hash($newPassword, PASSWORD_DEFAULT), $roleId, $isActive, $userId]);
            } else {
                $stmt = $pdo->prepare("UPDATE users SET name=?, username=?, email=?, role_id=?, is_active=? WHERE id=?");
                $stmt->execute([$name, $username, $email, $roleId, $isActive, $userId]);
            }
            $pdo->commit();

            // If user edited self, refresh session basics + permissions cache.
            if ($userId === (int)$_SESSION['user_id']) {
                $_SESSION['name'] = $name;
                $_SESSION['username'] = $username;
                $_SESSION['role_id'] = $roleId;
                $current = getCurrentUser($pdo);
                if ($current) {
                    $_SESSION['role_slug'] = $current['role_slug'];
                    $_SESSION['role_name'] = $current['role_name'];
                    $_SESSION['role'] = $current['role_slug']; // legacy usage
                }
                loadUserPermissions($pdo, $_SESSION['user_id']);
            }

            setFlash('success', 'User updated successfully!');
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
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    // Redirect back to the proper path under /pages
    redirect('pages/users.php');
}

$users = $pdo->query("
    SELECT u.*, r.role_name, r.role_slug
    FROM users u
    JOIN roles r ON u.role_id = r.id
    ORDER BY u.id DESC
")->fetchAll();

$roles = $pdo->query("SELECT id, role_name FROM roles WHERE is_active = 1 ORDER BY role_name")->fetchAll();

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
                    <td class="ps-4 fw-bold"><?php echo htmlspecialchars($u['name']); ?></td>
                    <td><?php echo htmlspecialchars($u['username']); ?></td>
                    <td>
                        <span class="badge bg-secondary">
                            <?php echo htmlspecialchars($u['role_name']); ?>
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
                                    data-role-id="<?= (int)$u['role_id']; ?>"
                                    data-is-active="<?= (int)$u['is_active']; ?>">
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
        <form method="POST" class="modal-content">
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
                <div class="mb-3">
                    <label class="form-label fw-bold">Email</label>
                    <input type="email" name="email" class="form-control">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Password</label>
                    <input type="password" name="password" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Role</label>
                    <select name="role_id" class="form-select" required>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= $r['id']; ?>"><?= htmlspecialchars($r['role_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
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
        <form method="POST" class="modal-content">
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
                <div class="mb-3">
                    <label class="form-label fw-bold">Email</label>
                    <input type="email" name="email" id="editEmail" class="form-control">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">New Password (optional)</label>
                    <input type="password" name="password" class="form-control" autocomplete="new-password">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Role</label>
                    <select name="role_id" id="editRoleId" class="form-select" required>
                        <?php foreach ($roles as $r): ?>
                            <option value="<?= $r['id']; ?>"><?= htmlspecialchars($r['role_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="is_active" id="editIsActive" value="1">
                    <label class="form-check-label fw-bold" for="editIsActive">Active</label>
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
        document.getElementById('editRoleId').value = button.getAttribute('data-role-id') || '';
        document.getElementById('editIsActive').checked = (button.getAttribute('data-is-active') === '1');

        // Clear any previously typed password
        const pwd = editModal.querySelector('input[name="password"]');
        if (pwd) pwd.value = '';
    });
});
</script>

<?php include '../includes/footer.php'; ?>
