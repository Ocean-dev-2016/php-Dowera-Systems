<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Countries';
$activeNav = 'countries';

requireAuth();
requirePermission('countries', 'view');

$canAdd    = can('countries', 'add');
$canEdit   = can('countries', 'edit');
$canDelete = can('countries', 'delete');

// Ensure table exists (safe on existing DBs).
$pdo->exec("
CREATE TABLE IF NOT EXISTS `countries` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `country_name` varchar(100) NOT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `country_name` (`country_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['country_name'] ?? ''));
        if ($name === '') {
            setFlash('err', 'Country Name is required');
            redirect('pages/countries.php');
        }
        if ($id > 0) {
            requirePermission('countries', 'edit');
            try {
                $stmt = $pdo->prepare("UPDATE countries SET country_name=?, is_active=? WHERE id=?");
                $stmt->execute([sanitize($name), !empty($_POST['is_active']) ? 1 : 0, $id]);
                setFlash('ok', 'Country updated');
            } catch (PDOException $e) {
                if (dbIsDuplicateKey($e)) {
                    setFlash('err', 'Country already exists');
                } else {
                    setFlash('err', 'Failed to update country');
                }
                redirect('pages/countries.php?edit=' . $id);
            }
        } else {
            requirePermission('countries', 'add');
            // Check if country exists (even soft-deleted)
            $stmt = $pdo->prepare("SELECT id, is_active, deleted_at FROM countries WHERE country_name = ?");
            $stmt->execute([$name]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                if ($existing['deleted_at'] !== null || (int)$existing['is_active'] === 0) {
                    // Restore or Activate
                    $stmt = $pdo->prepare("UPDATE countries SET deleted_at = NULL, is_active = 1 WHERE id = ?");
                    $stmt->execute([$existing['id']]);
                    setFlash('ok', 'Country restored / activated successfully');
                } else {
                    setFlash('err', 'Country already exists and is active');
                    redirect('pages/countries.php');
                }
            } else {
                try {
                    $stmt = $pdo->prepare("INSERT INTO countries (country_name, is_active, created_by) VALUES (?, 1, ?)");
                    $stmt->execute([sanitize($name), (int)($_SESSION['user_id'] ?? 0)]);
                    setFlash('ok', 'Country added');
                } catch (PDOException $e) {
                    if (dbIsDuplicateKey($e)) {
                        setFlash('err', 'Country already exists');
                    } else {
                        setFlash('err', 'Failed to add country');
                    }
                    redirect('pages/countries.php');
                }
            }
        }
        redirect('pages/countries.php');
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('countries', 'delete');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            // Check if any active states exist for this country
            $chk = $pdo->prepare("SELECT id FROM states WHERE country_id=? AND deleted_at IS NULL LIMIT 1");
            $chk->execute([$id]);
            if ($chk->fetch()) {
                setFlash('err', 'Cannot delete country with active states');
            } else {
                $pdo->prepare("UPDATE countries SET deleted_at=NOW() WHERE id=?")->execute([$id]);
                setFlash('ok', 'Country deleted');
            }
        }
        redirect('pages/countries.php');
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $stmt = $pdo->prepare("SELECT * FROM countries WHERE id=?");
    $stmt->execute([$editId]);
    $editRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query("SELECT * FROM countries WHERE deleted_at IS NULL ORDER BY is_active DESC, country_name")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0">Countries</h5>
        <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/states.php">Manage States</a>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Country' : 'Add Country' ?></h6>
                <?php if (!$editRow && !$canAdd): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You don't have permission to add.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editRow['id'] ?? 0) ?>">
                    <div class="mb-2">
                        <label class="lms-label">Country Name</label>
                        <input class="lms-control" type="text" name="country_name" value="<?= htmlspecialchars($editRow['country_name'] ?? '') ?>" required>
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
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/countries.php">Cancel</a>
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
                                <th>Country</th>
                                <th style="width:120px;">Status</th>
                                <th style="width:180px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td><?= $i+1 ?></td>
                                <td><?= htmlspecialchars($r['country_name']) ?></td>
                                <td>
                                    <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                        <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td class="d-flex gap-2">
                                    <?php if ($canEdit): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/countries.php?edit=<?= (int)$r['id'] ?>">Edit</a>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                        <form method="post" data-confirm="Delete this country?">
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

