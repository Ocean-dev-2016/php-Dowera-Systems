<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Leave Type Master';
$activeNav = 'leave_types';

requireAuth();
ensureLeavesSchema($pdo);
if (!empty($_SESSION['user_id'])) {
    loadUserPermissions($pdo, (int) $_SESSION['user_id']);
}
requirePermission('leave_types', 'view');

$canAdd = can('leave_types', 'add');
$canEdit = can('leave_types', 'edit');
$canDelete = can('leave_types', 'delete');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['type_name'] ?? ''));

        if ($name === '') {
            setFlash('danger', 'Leave Type Name is required');
            redirect('pages/leave_types.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        $dup = $pdo->prepare("SELECT id FROM leave_types WHERE LOWER(type_name) = LOWER(?) AND id <> ? LIMIT 1");
        $dup->execute([sanitize($name), $id]);
        if ($dup->fetchColumn()) {
            setFlash('danger', 'Leave Type Name already exists');
            redirect('pages/leave_types.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        if ($id > 0) {
            requirePermission('leave_types', 'edit');
            $stmt = $pdo->prepare("UPDATE leave_types SET type_name=?, is_active=? WHERE id=?");
            $stmt->execute([sanitize($name), !empty($_POST['is_active']) ? 1 : 0, $id]);
            setFlash('success', 'Leave Type updated');
        } else {
            requirePermission('leave_types', 'add');
            $stmt = $pdo->prepare("INSERT INTO leave_types (type_name, is_active, created_by) VALUES (?, 1, ?)");
            $stmt->execute([sanitize($name), (int) ($_SESSION['user_id'] ?? 0) ?: null]);
            setFlash('success', 'Leave Type added');
        }

        redirect('pages/leave_types.php');
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('leave_types', 'delete');
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("UPDATE leave_types SET is_active=0 WHERE id=?")->execute([$id]);
            setFlash('success', 'Leave Type deleted');
        }
        redirect('pages/leave_types.php');
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $stmt = $pdo->prepare("SELECT * FROM leave_types WHERE id=?");
    $stmt->execute([$editId]);
    $editRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query("
    SELECT * FROM leave_types
    ORDER BY is_active DESC, type_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0">Leave Type Master</h5>
        <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/leaves.php">Go to Leaves</a>
    </div>

    <div class="row g-3">
        <?php if ($editRow || $canAdd): ?>
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Leave Type' : 'Add Leave Type' ?></h6>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int) ($editRow['id'] ?? 0) ?>">

                    <div class="mb-2">
                        <label class="lms-label">Leave Type Name <span class="text-danger">*</span></label>
                        <input class="lms-control" type="text" name="type_name"
                               value="<?= htmlspecialchars($editRow['type_name'] ?? '') ?>"
                               required maxlength="100" placeholder="e.g. Emergency Leave">
                    </div>

                    <?php if ($editRow): ?>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="is_active" name="is_active" <?= !empty($editRow['is_active']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_active">Active</label>
                    </div>
                    <?php endif; ?>

                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-danger" type="submit"><?= $editRow ? 'Update' : 'Create' ?></button>
                        <?php if ($editRow): ?>
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/leave_types.php">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="<?= ($editRow || $canAdd) ? 'col-lg-8' : 'col-12' ?>">
            <div class="card p-3">
                <h6 class="mb-3">Leave Types List</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" data-no-datatable="1">
                        <thead>
                            <tr>
                                <th style="width:60px;">#</th>
                                <th>Leave Type</th>
                                <th style="width:100px;">Status</th>
                                <th style="width:150px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows): ?>
                            <tr>
                                <td colspan="4" class="text-center text-muted py-4">No leave types yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rows as $i => $r): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td class="fw-medium"><?= htmlspecialchars($r['type_name']) ?></td>
                                    <td>
                                        <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="d-flex gap-2">
                                        <?php if ($canEdit): ?>
                                            <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/leave_types.php?edit=<?= (int) $r['id'] ?>">Edit</a>
                                        <?php endif; ?>
                                        <?php if ($canDelete && !empty($r['is_active'])): ?>
                                            <form method="post" data-confirm="Delete this leave type?">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

