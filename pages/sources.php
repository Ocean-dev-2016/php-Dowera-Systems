<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Inquiry Sources';
$activeNav = 'sources';

requireAuth();

// Ensure source permissions exist in DB for role mapping.
try {
    $permSeed = [
        ['sources','view','View Inquiry Sources'],
        ['sources','add','Add Inquiry Source'],
        ['sources','edit','Edit Inquiry Source'],
        ['sources','delete','Delete Inquiry Source'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) $ins->execute($p);
} catch (Throwable $e) {}

requirePermission('sources', 'view');

$canAdd    = can('sources', 'add');
$canEdit   = can('sources', 'edit');
$canDelete = can('sources', 'delete');

// Ensure table exists (safe on existing DBs).
$pdo->exec("
CREATE TABLE IF NOT EXISTS `inquiry_sources` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `source_name` varchar(100) NOT NULL,
    `description` text DEFAULT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id   = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['source_name'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));

        if ($name === '') {
            setFlash('danger', 'Source Name is required');
            redirect('pages/sources.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        $dup = $pdo->prepare("SELECT id FROM inquiry_sources WHERE LOWER(source_name) = LOWER(?) AND id <> ? LIMIT 1");
        $dup->execute([sanitize($name), $id]);
        if ($dup->fetchColumn()) {
            setFlash('danger', 'Source Name already exists');
            redirect('pages/sources.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        if ($id > 0) {
            requirePermission('sources', 'edit');
            $stmt = $pdo->prepare("UPDATE inquiry_sources SET source_name=?, description=?, is_active=? WHERE id=?");
            $stmt->execute([sanitize($name), sanitize($desc), !empty($_POST['is_active']) ? 1 : 0, $id]);
            setFlash('success', 'Inquiry Source updated');
        } else {
            requirePermission('sources', 'add');
            $stmt = $pdo->prepare("INSERT INTO inquiry_sources (source_name, description, is_active) VALUES (?, ?, 1)");
            $stmt->execute([sanitize($name), sanitize($desc)]);
            setFlash('success', 'Inquiry Source added');
        }

        redirect('pages/sources.php');
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('sources', 'delete');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            // Soft-delete so historical inquiries can still resolve source text.
            $pdo->prepare("UPDATE inquiry_sources SET deleted_at=NOW(), is_active=0 WHERE id=?")->execute([$id]);
            setFlash('success', 'Inquiry Source deleted');
        }
        redirect('pages/sources.php');
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $stmt = $pdo->prepare("SELECT * FROM inquiry_sources WHERE id=?");
    $stmt->execute([$editId]);
    $editRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

try {
    $rows = $pdo->query("
        SELECT s.*, COALESCE(x.used_count, 0) AS used_count
        FROM inquiry_sources s
        LEFT JOIN (
            SELECT source_id, COUNT(*) AS used_count
            FROM inquiries
            WHERE source_id IS NOT NULL
            GROUP BY source_id
        ) x ON x.source_id = s.id
        WHERE s.deleted_at IS NULL
        ORDER BY s.is_active DESC, s.source_name
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // Fallback when inquiry table is not yet available.
    $rows = $pdo->query("SELECT *, 0 AS used_count FROM inquiry_sources WHERE deleted_at IS NULL ORDER BY is_active DESC, source_name")->fetchAll(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0">Inquiry Sources</h5>
        <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/inquiries.php">Go to Inquiries</a>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Source' : 'Add Source' ?></h6>
                <?php if (!$editRow && !$canAdd): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You do not have permission to add.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editRow['id'] ?? 0) ?>">

                    <div class="mb-2">
                        <label class="lms-label">Source Name</label>
                        <input class="lms-control" type="text" name="source_name" value="<?= htmlspecialchars($editRow['source_name'] ?? '') ?>" required maxlength="100">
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
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/sources.php">Cancel</a>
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
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:70px;">#</th>
                                <th>Source Name</th>
                                <th>Description</th>
                                <th style="width:90px;">Used</th>
                                <th style="width:120px;">Status</th>
                                <th style="width:180px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td><?= htmlspecialchars($r['source_name']) ?></td>
                                <td><?= htmlspecialchars($r['description'] ?? '') ?></td>
                                <td><?= (int)($r['used_count'] ?? 0) ?></td>
                                <td>
                                    <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                        <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td class="d-flex gap-2">
                                    <?php if ($canEdit): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/sources.php?edit=<?= (int)$r['id'] ?>">Edit</a>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                        <form method="post" data-confirm="Delete this source?">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

