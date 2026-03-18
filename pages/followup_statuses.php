<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Follow-up Status Master';
$activeNav = 'followup_statuses';

requireAuth();

// Ensure follow-up-status-master permissions exist in DB for role mapping.
try {
    $permSeed = [
        ['followup_statuses','view','View Follow-up Status Master'],
        ['followup_statuses','edit','Manage Follow-up Status Master'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) $ins->execute($p);
} catch (Throwable $e) {}

requirePermission('followup_statuses', 'view');

$canManage = can('followup_statuses', 'edit');

// Shared status master table.
$pdo->exec("
CREATE TABLE IF NOT EXISTS `inquiry_statuses` (
    `id`            int(11)      NOT NULL AUTO_INCREMENT,
    `type`          enum('Inquiry','Followup') NOT NULL DEFAULT 'Inquiry',
    `status_name`   varchar(100) NOT NULL,
    `display_order` int(11)      DEFAULT 1,
    `color1`        varchar(20)  DEFAULT '#3b82f6',
    `color2`        varchar(20)  DEFAULT '#1d4ed8',
    `text_color`    varchar(20)  DEFAULT '#ffffff',
    `is_default`    tinyint(1)   DEFAULT 0,
    `is_active`     tinyint(1)   DEFAULT 1,
    `created_at`    timestamp    DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    timestamp    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$count = (int)$pdo->query("SELECT COUNT(*) FROM inquiry_statuses WHERE type='Followup'")->fetchColumn();
if ($count === 0) {
    $ins = $pdo->prepare("
        INSERT INTO inquiry_statuses
            (type, status_name, display_order, color1, color2, text_color, is_default, is_active)
        VALUES
            ('Followup', ?, ?, ?, ?, ?, ?, 1)
    ");
    $seed = [
        ['Open', 1, '#3b82f6', '#1d4ed8', '#ffffff', 1],
        ['Connected', 2, '#10b981', '#047857', '#ffffff', 0],
        ['Closed', 3, '#6b7280', '#374151', '#ffffff', 0],
    ];
    foreach ($seed as $s) {
        $ins->execute($s);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        requirePermission('followup_statuses', 'edit');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['status_name'] ?? ''));
        $order = (int)($_POST['display_order'] ?? 1);
        $color1 = trim((string)($_POST['color1'] ?? '#3b82f6'));
        $color2 = trim((string)($_POST['color2'] ?? '#1d4ed8'));
        $textColor = trim((string)($_POST['text_color'] ?? '#ffffff'));
        $isDefault = !empty($_POST['is_default']) ? 1 : 0;
        $isActive = !empty($_POST['is_active']) ? 1 : 0;

        if ($name === '') {
            setFlash('danger', 'Status Name is required');
            redirect('pages/followup_statuses.php');
        }

        $dup = $pdo->prepare("SELECT id FROM inquiry_statuses WHERE type='Followup' AND LOWER(status_name)=LOWER(?) AND id<>? LIMIT 1");
        $dup->execute([$name, $id]);
        if ($dup->fetchColumn()) {
            setFlash('danger', 'Status already exists');
            redirect('pages/followup_statuses.php');
        }

        if ($isDefault) {
            $pdo->exec("UPDATE inquiry_statuses SET is_default=0 WHERE type='Followup'");
            $isActive = 1;
        }

        if ($id > 0) {
            $up = $pdo->prepare("
                UPDATE inquiry_statuses
                SET status_name=?, display_order=?, color1=?, color2=?, text_color=?, is_default=?, is_active=?
                WHERE id=? AND type='Followup'
            ");
            $up->execute([sanitize($name), $order, $color1, $color2, $textColor, $isDefault, $isActive, $id]);
            setFlash('success', 'Follow-up status updated');
        } else {
            $in = $pdo->prepare("
                INSERT INTO inquiry_statuses (type, status_name, display_order, color1, color2, text_color, is_default, is_active)
                VALUES ('Followup', ?, ?, ?, ?, ?, ?, ?)
            ");
            $in->execute([sanitize($name), $order, $color1, $color2, $textColor, $isDefault, $isActive]);
            setFlash('success', 'Follow-up status created');
        }
        redirect('pages/followup_statuses.php');
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $row = $pdo->prepare("SELECT is_default FROM inquiry_statuses WHERE id=? AND type='Followup'");
        $row->execute([$id]);
        $r = $row->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            setFlash('danger', 'Status not found');
            redirect('pages/followup_statuses.php');
        }
        if ((int)$r['is_default'] === 1) {
            setFlash('danger', 'Default status cannot be deleted');
            redirect('pages/followup_statuses.php');
        }
        // Soft delete to keep historic data references safe.
        $pdo->prepare("UPDATE inquiry_statuses SET is_active=0 WHERE id=?")->execute([$id]);
        setFlash('success', 'Follow-up status deactivated');
        redirect('pages/followup_statuses.php');
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canManage) {
    $st = $pdo->prepare("SELECT * FROM inquiry_statuses WHERE id=? AND type='Followup'");
    $st->execute([$editId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query("
    SELECT *
    FROM inquiry_statuses
    WHERE type='Followup'
    ORDER BY display_order ASC, status_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h5 class="mb-0">Follow-up Status Master</h5>
        <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/followups.php">Back to Follow-ups</a>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Status' : 'Add Status' ?></h6>
                <?php if (!$canManage): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You do not have permission to manage follow-up statuses.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editRow['id'] ?? 0) ?>">

                    <div class="mb-2">
                        <label class="lms-label">Status Name</label>
                        <input class="lms-control" type="text" name="status_name" required maxlength="100" value="<?= htmlspecialchars((string)($editRow['status_name'] ?? '')) ?>">
                    </div>
                    <div class="mb-2">
                        <label class="lms-label">Display Order</label>
                        <input class="lms-control" type="number" name="display_order" min="1" value="<?= (int)($editRow['display_order'] ?? 1) ?>">
                    </div>
                    <div class="row g-2">
                        <div class="col-4">
                            <label class="lms-label">Color 1</label>
                            <input class="form-control form-control-color w-100" type="color" name="color1" value="<?= htmlspecialchars((string)($editRow['color1'] ?? '#3b82f6')) ?>">
                        </div>
                        <div class="col-4">
                            <label class="lms-label">Color 2</label>
                            <input class="form-control form-control-color w-100" type="color" name="color2" value="<?= htmlspecialchars((string)($editRow['color2'] ?? '#1d4ed8')) ?>">
                        </div>
                        <div class="col-4">
                            <label class="lms-label">Text</label>
                            <input class="form-control form-control-color w-100" type="color" name="text_color" value="<?= htmlspecialchars((string)($editRow['text_color'] ?? '#ffffff')) ?>">
                        </div>
                    </div>
                    <div class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" id="is_default" name="is_default" <?= !empty($editRow['is_default']) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_default">Set as default</label>
                    </div>
                    <div class="form-check mt-1">
                        <input class="form-check-input" type="checkbox" id="is_active" name="is_active" <?= isset($editRow) ? (!empty($editRow['is_active']) ? 'checked' : '') : 'checked' ?>>
                        <label class="form-check-label" for="is_active">Active</label>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-danger" type="submit"><?= $editRow ? 'Update' : 'Create' ?></button>
                        <?php if ($editRow): ?>
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/followup_statuses.php">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card p-3">
                <h6 class="mb-3">Status List</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:70px;">#</th>
                                <th>Status</th>
                                <th style="width:120px;">Order</th>
                                <th style="width:130px;">Preview</th>
                                <th style="width:130px;">State</th>
                                <th style="width:180px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td>
                                    <?= htmlspecialchars((string)$r['status_name']) ?>
                                    <?php if (!empty($r['is_default'])): ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1">Default</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= (int)$r['display_order'] ?></td>
                                <td>
                                    <span class="badge" style="background:linear-gradient(135deg,<?= htmlspecialchars((string)$r['color1']) ?>,<?= htmlspecialchars((string)$r['color2']) ?>);color:<?= htmlspecialchars((string)$r['text_color']) ?>;">
                                        <?= htmlspecialchars((string)$r['status_name']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                        <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td class="d-flex gap-2">
                                    <?php if ($canManage): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/followup_statuses.php?edit=<?= (int)$r['id'] ?>">Edit</a>
                                        <?php if (empty($r['is_default'])): ?>
                                            <form method="post" data-confirm="Deactivate this follow-up status?">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Deactivate</button>
                                            </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">No actions</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No follow-up statuses found.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
