<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Cities';
$activeNav = 'cities';

requireAuth();
requirePermission('cities', 'view');

$canAdd    = can('cities', 'add');
$canEdit   = can('cities', 'edit');
$canDelete = can('cities', 'delete');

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
$pdo->exec("
CREATE TABLE IF NOT EXISTS `cities` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `state_id` int(11) NOT NULL,
    `city_name` varchar(120) NOT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `state_city` (`state_id`,`city_name`),
    FOREIGN KEY (`state_id`) REFERENCES `states`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$states = $pdo->query("
    SELECT s.id, s.state_name, c.country_name
    FROM states s
    JOIN countries c ON s.country_id = c.id
    WHERE s.deleted_at IS NULL AND c.deleted_at IS NULL AND s.is_active=1
    ORDER BY c.country_name, s.state_name
")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int)($_POST['id'] ?? 0);
        $stateId = (int)($_POST['state_id'] ?? 0);
        $name = trim((string)($_POST['city_name'] ?? ''));
        if ($stateId <= 0) {
            setFlash('err', 'State is required');
            redirect('pages/cities.php');
        }
        if ($name === '') {
            setFlash('err', 'City Name is required');
            redirect('pages/cities.php');
        }
        if ($id > 0) {
            requirePermission('cities', 'edit');
            try {
                $stmt = $pdo->prepare("UPDATE cities SET state_id=?, city_name=?, is_active=? WHERE id=?");
                $stmt->execute([$stateId, sanitize($name), !empty($_POST['is_active']) ? 1 : 0, $id]);
                setFlash('ok', 'City updated');
            } catch (PDOException $e) {
                if (dbIsDuplicateKey($e)) {
                    setFlash('err', 'City already exists in selected state');
                } else {
                    setFlash('err', 'Failed to update city');
                }
                redirect('pages/cities.php?edit=' . $id);
            }
        } else {
            requirePermission('cities', 'add');
            // Check if city exists (even soft-deleted)
            $stmt = $pdo->prepare("SELECT id, is_active, deleted_at FROM cities WHERE state_id = ? AND city_name = ?");
            $stmt->execute([$stateId, $name]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                if ($existing['deleted_at'] !== null || (int)$existing['is_active'] === 0) {
                    // Restore or Activate
                    $stmt = $pdo->prepare("UPDATE cities SET deleted_at = NULL, is_active = 1 WHERE id = ?");
                    $stmt->execute([$existing['id']]);
                    setFlash('ok', 'City restored / activated successfully');
                } else {
                    setFlash('err', 'City already exists in selected state and is active');
                    redirect('pages/cities.php');
                }
            } else {
                try {
                    $stmt = $pdo->prepare("INSERT INTO cities (state_id, city_name, is_active, created_by) VALUES (?, ?, 1, ?)");
                    $stmt->execute([$stateId, sanitize($name), (int)($_SESSION['user_id'] ?? 0)]);
                    setFlash('ok', 'City added');
                } catch (PDOException $e) {
                    if (dbIsDuplicateKey($e)) {
                        setFlash('err', 'City already exists in selected state');
                    } else {
                        setFlash('err', 'Failed to add city');
                    }
                    redirect('pages/cities.php');
                }
            }
        }
        redirect('pages/cities.php');
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('cities', 'delete');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("UPDATE cities SET deleted_at=NOW() WHERE id=?")->execute([$id]);
            setFlash('ok', 'City deleted');
        }
        redirect('pages/cities.php');
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $stmt = $pdo->prepare("SELECT * FROM cities WHERE id=?");
    $stmt->execute([$editId]);
    $editRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query("
    SELECT ci.*, s.state_name, c.country_name
    FROM cities ci
    JOIN states s ON ci.state_id = s.id
    JOIN countries c ON s.country_id = c.id
    WHERE ci.deleted_at IS NULL
    ORDER BY ci.is_active DESC, c.country_name, s.state_name, ci.city_name
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0">Cities</h5>
        <div class="d-flex gap-2">
            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/countries.php">Countries</a>
            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/states.php">States</a>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit City' : 'Add City' ?></h6>
                <?php if (!$editRow && !$canAdd): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You don't have permission to add.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editRow['id'] ?? 0) ?>">
                    <div class="mb-2">
                        <label class="lms-label">State</label>
                        <select class="lms-control" name="state_id" required>
                            <option value="">— Select State —</option>
                            <?php foreach ($states as $st): ?>
                                <option value="<?= (int)$st['id'] ?>" <?= (int)($editRow['state_id'] ?? 0) === (int)$st['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($st['country_name'] . ' / ' . $st['state_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="lms-label">City Name</label>
                        <input class="lms-control" type="text" name="city_name" value="<?= htmlspecialchars($editRow['city_name'] ?? '') ?>" required>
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
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/cities.php">Cancel</a>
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
                                <th>City</th>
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
                                <td><?= htmlspecialchars($r['city_name']) ?></td>
                                <td>
                                    <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                        <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td class="d-flex gap-2">
                                    <?php if ($canEdit): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/cities.php?edit=<?= (int)$r['id'] ?>">Edit</a>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                        <form method="post" data-confirm="Delete this city?">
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

