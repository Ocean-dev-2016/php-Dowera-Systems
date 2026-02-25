<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'States';
$activeNav = 'states';

requireAuth();
requirePermission('states', 'view');

$canAdd    = can('states', 'add');
$canEdit   = can('states', 'edit');
$canDelete = can('states', 'delete');

// Ensure tables exist.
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
$pdo->exec("
CREATE TABLE IF NOT EXISTS `states` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `country_id` int(11) NOT NULL,
    `state_name` varchar(120) NOT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `country_state` (`country_id`,`state_name`),
    FOREIGN KEY (`country_id`) REFERENCES `countries`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$countries = $pdo->query("SELECT id, country_name FROM countries WHERE is_active=1 ORDER BY country_name")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int)($_POST['id'] ?? 0);
        $countryId = (int)($_POST['country_id'] ?? 0);
        $name = trim((string)($_POST['state_name'] ?? ''));
        if ($countryId <= 0) {
            setFlash('err', 'Country is required');
            redirect('pages/states.php');
        }
        if ($name === '') {
            setFlash('err', 'State Name is required');
            redirect('pages/states.php');
        }
        if ($id > 0) {
            requirePermission('states', 'edit');
            try {
                $stmt = $pdo->prepare("UPDATE states SET country_id=?, state_name=?, is_active=? WHERE id=?");
                $stmt->execute([$countryId, sanitize($name), !empty($_POST['is_active']) ? 1 : 0, $id]);
                setFlash('ok', 'State updated');
            } catch (PDOException $e) {
                if (dbIsDuplicateKey($e)) {
                    setFlash('err', 'State already exists in selected country');
                } else {
                    setFlash('err', 'Failed to update state');
                }
                redirect('pages/states.php?edit=' . $id);
            }
        } else {
            requirePermission('states', 'add');
            // Check if state exists (even soft-deleted)
            $stmt = $pdo->prepare("SELECT id, is_active, deleted_at FROM states WHERE country_id = ? AND state_name = ?");
            $stmt->execute([$countryId, $name]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                if ($existing['deleted_at'] !== null || (int)$existing['is_active'] === 0) {
                    // Restore or Activate
                    $stmt = $pdo->prepare("UPDATE states SET deleted_at = NULL, is_active = 1 WHERE id = ?");
                    $stmt->execute([$existing['id']]);
                    setFlash('ok', 'State restored / activated successfully');
                } else {
                    setFlash('err', 'State already exists in selected country and is active');
                    redirect('pages/states.php');
                }
            } else {
                try {
                    $stmt = $pdo->prepare("INSERT INTO states (country_id, state_name, is_active, created_by) VALUES (?, ?, 1, ?)");
                    $stmt->execute([$countryId, sanitize($name), (int)($_SESSION['user_id'] ?? 0)]);
                    setFlash('ok', 'State added');
                } catch (PDOException $e) {
                    if (dbIsDuplicateKey($e)) {
                        setFlash('err', 'State already exists in selected country');
                    } else {
                        setFlash('err', 'Failed to add state');
                    }
                    redirect('pages/states.php');
                }
            }
        }
        redirect('pages/states.php');
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('states', 'delete');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("UPDATE states SET deleted_at=NOW() WHERE id=?")->execute([$id]);
            setFlash('ok', 'State deleted');
        }
        redirect('pages/states.php');
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $stmt = $pdo->prepare("SELECT * FROM states WHERE id=?");
    $stmt->execute([$editId]);
    $editRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query("
    SELECT s.*, c.country_name
    FROM states s
    JOIN countries c ON s.country_id = c.id
    WHERE s.deleted_at IS NULL
    ORDER BY s.is_active DESC, c.country_name, s.state_name
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0">States</h5>
        <div class="d-flex gap-2">
            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/countries.php">Countries</a>
            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/cities.php">Cities</a>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit State' : 'Add State' ?></h6>
                <?php if (!$editRow && !$canAdd): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You don't have permission to add.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editRow['id'] ?? 0) ?>">
                    <div class="mb-2">
                        <label class="lms-label">Country</label>
                        <select class="lms-control" name="country_id" required>
                            <option value="">— Select Country —</option>
                            <?php foreach ($countries as $ct): ?>
                                <option value="<?= (int)$ct['id'] ?>" <?= (int)($editRow['country_id'] ?? 0) === (int)$ct['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ct['country_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="lms-label">State Name</label>
                        <input class="lms-control" type="text" name="state_name" value="<?= htmlspecialchars($editRow['state_name'] ?? '') ?>" required>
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
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/states.php">Cancel</a>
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
                                <th>State</th>
                                <th style="width:120px;">Status</th>
                                <th style="width:180px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td><?= $i+1 ?></td>
                                <td><?= htmlspecialchars($r['country_name']) ?></td>
                                <td><?= htmlspecialchars($r['state_name']) ?></td>
                                <td>
                                    <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                        <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td class="d-flex gap-2">
                                    <?php if ($canEdit): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/states.php?edit=<?= (int)$r['id'] ?>">Edit</a>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                        <form method="post" data-confirm="Delete this state?">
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

