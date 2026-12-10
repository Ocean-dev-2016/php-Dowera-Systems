<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Coating Shades';
$activeNav = 'coating_shades';

requireAuth();

try {
    $permSeed = [
        ['coating_shades', 'view', 'View Coating Shades'],
        ['coating_shades', 'add', 'Add Coating Shade'],
        ['coating_shades', 'edit', 'Edit Coating Shade'],
        ['coating_shades', 'delete', 'Delete Coating Shade'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) {
        $ins->execute($p);
    }

    $permIds = $pdo->query("SELECT id FROM permissions WHERE module = 'coating_shades'")->fetchAll(PDO::FETCH_COLUMN);

    // Grant to admin roles + current user's role
    $roleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin','admin')")->fetchAll(PDO::FETCH_COLUMN);
    $currentUserId = (int) ($_SESSION['user_id'] ?? 0);
    if ($currentUserId > 0) {
        $ur = $pdo->prepare("SELECT role_id FROM users WHERE id = ? LIMIT 1");
        $ur->execute([$currentUserId]);
        $currentRoleId = (int) ($ur->fetchColumn() ?: 0);
        if ($currentRoleId > 0) {
            $roleIds[] = $currentRoleId;
        }
    }
    $roleIds = array_values(array_unique(array_map('intval', $roleIds)));

    if ($roleIds && $permIds) {
        $link = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
        foreach ($roleIds as $rid) {
            foreach ($permIds as $pid) {
                $link->execute([(int) $rid, (int) $pid]);
            }
        }
    }

    // Refresh session permission cache so new grants apply immediately
    if ($currentUserId > 0) {
        loadUserPermissions($pdo, $currentUserId);
    }
} catch (Throwable $e) {
}

requirePermission('coating_shades', 'view');

$canAdd = can('coating_shades', 'add');
$canEdit = can('coating_shades', 'edit');
$canDelete = can('coating_shades', 'delete');

$pdo->exec("
CREATE TABLE IF NOT EXISTS `coating_shades` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `shade_name` varchar(100) NOT NULL,
    `description` text DEFAULT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `shade_name` (`shade_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['shade_name'] ?? ''));
        $desc = trim((string) ($_POST['description'] ?? ''));

        if ($name === '') {
            setFlash('danger', 'Coating Shade Name is required');
            redirect('pages/coating_shades.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        $dup = $pdo->prepare("SELECT id FROM coating_shades WHERE LOWER(shade_name) = LOWER(?) AND id <> ? LIMIT 1");
        $dup->execute([sanitize($name), $id]);
        if ($dup->fetchColumn()) {
            setFlash('danger', 'Coating Shade Name already exists');
            redirect('pages/coating_shades.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        if ($id > 0) {
            requirePermission('coating_shades', 'edit');
            $stmt = $pdo->prepare("UPDATE coating_shades SET shade_name=?, description=?, is_active=? WHERE id=?");
            $stmt->execute([sanitize($name), sanitize($desc), !empty($_POST['is_active']) ? 1 : 0, $id]);
            setFlash('success', 'Coating Shade updated');
        } else {
            requirePermission('coating_shades', 'add');
            $stmt = $pdo->prepare("INSERT INTO coating_shades (shade_name, description, is_active, created_by) VALUES (?, ?, 1, ?)");
            $stmt->execute([sanitize($name), sanitize($desc), (int) ($_SESSION['user_id'] ?? 0) ?: null]);
            setFlash('success', 'Coating Shade added');
        }

        redirect('pages/coating_shades.php');
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('coating_shades', 'delete');
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("UPDATE coating_shades SET is_active=0 WHERE id=?")->execute([$id]);
            setFlash('success', 'Coating Shade deleted');
        }
        redirect('pages/coating_shades.php');
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $stmt = $pdo->prepare("SELECT * FROM coating_shades WHERE id=?");
    $stmt->execute([$editId]);
    $editRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query("
    SELECT * FROM coating_shades
    ORDER BY is_active DESC, shade_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0">Coating Shade Master</h5>
        <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/production.php">Go to Production</a>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Coating Shade' : 'Add Coating Shade' ?></h6>
                <?php if (!$editRow && !$canAdd): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You do not have permission to add.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int) ($editRow['id'] ?? 0) ?>">

                    <div class="mb-2">
                        <label class="lms-label">Shade Name</label>
                        <input class="lms-control" type="text" name="shade_name"
                               value="<?= htmlspecialchars($editRow['shade_name'] ?? '') ?>"
                               required maxlength="100" placeholder="e.g. Matt Black, Rose Gold">
                    </div>

                    <div class="mb-2">
                        <label class="lms-label">Description</label>
                        <textarea class="lms-control" name="description" rows="3" maxlength="500"><?= htmlspecialchars($editRow['description'] ?? '') ?></textarea>
                    </div>

                    <?php if ($editRow): ?>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="is_active" name="is_active" <?= !empty($editRow['is_active']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_active">Active</label>
                    </div>
                    <?php endif; ?>

                    <div class="d-flex gap-2">
                        <button class="btn btn-danger" type="submit"><?= $editRow ? 'Update' : 'Create' ?></button>
                        <?php if ($editRow): ?>
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/coating_shades.php">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card p-3">
                <h6 class="mb-3">List</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" data-no-datatable="1">
                        <thead>
                            <tr>
                                <th style="width:70px;">#</th>
                                <th>Shade Name</th>
                                <th>Description</th>
                                <th style="width:120px;">Status</th>
                                <th style="width:180px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows): ?>
                            <tr>
                                <td colspan="5" class="text-center text-muted py-4">No coating shades yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rows as $i => $r): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td class="fw-medium"><?= htmlspecialchars($r['shade_name']) ?></td>
                                    <td><?= htmlspecialchars($r['description'] ?? '') ?></td>
                                    <td>
                                        <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="d-flex gap-2">
                                        <?php if ($canEdit): ?>
                                            <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/coating_shades.php?edit=<?= (int) $r['id'] ?>">Edit</a>
                                        <?php endif; ?>
                                        <?php if ($canDelete && !empty($r['is_active'])): ?>
                                            <form method="post" data-confirm="Delete this coating shade?">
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
