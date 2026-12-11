<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Glass Vendors';
$activeNav = 'glass_vendors';

requireAuth();
ensureGlassVendorsSchema($pdo);

try {
    $permSeed = [
        ['glass_vendors', 'view', 'View Glass Vendors'],
        ['glass_vendors', 'add', 'Add Glass Vendor'],
        ['glass_vendors', 'edit', 'Edit Glass Vendor'],
        ['glass_vendors', 'delete', 'Delete Glass Vendor'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) {
        $ins->execute($p);
    }

    $permIds = $pdo->query("SELECT id FROM permissions WHERE module = 'glass_vendors'")->fetchAll(PDO::FETCH_COLUMN);
    $roleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin','admin','rm_hw_planning')")->fetchAll(PDO::FETCH_COLUMN);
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
    if ($currentUserId > 0) {
        loadUserPermissions($pdo, $currentUserId);
    }
} catch (Throwable $e) {
}

requirePermission('glass_vendors', 'view');
$canAdd = can('glass_vendors', 'add');
$canEdit = can('glass_vendors', 'edit');
$canDelete = can('glass_vendors', 'delete');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['vendor_name'] ?? ''));
        $contactPerson = trim((string) ($_POST['contact_person'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));

        if ($name === '') {
            setFlash('danger', 'Vendor Name is required');
            redirect('pages/glass_vendors.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        $dup = $pdo->prepare("SELECT id FROM glass_vendors WHERE LOWER(vendor_name) = LOWER(?) AND id <> ? LIMIT 1");
        $dup->execute([sanitize($name), $id]);
        if ($dup->fetchColumn()) {
            setFlash('danger', 'Vendor Name already exists');
            redirect('pages/glass_vendors.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        $contactPersonVal = $contactPerson !== '' ? sanitize($contactPerson) : null;
        $phoneVal = $phone !== '' ? sanitize($phone) : null;
        $addressVal = $address !== '' ? sanitize($address) : null;

        if ($id > 0) {
            requirePermission('glass_vendors', 'edit');
            $pdo->prepare("UPDATE glass_vendors SET vendor_name=?, contact_person=?, phone=?, address=?, is_active=? WHERE id=?")
                ->execute([sanitize($name), $contactPersonVal, $phoneVal, $addressVal, !empty($_POST['is_active']) ? 1 : 0, $id]);
            setFlash('success', 'Glass Vendor updated');
        } else {
            requirePermission('glass_vendors', 'add');
            $pdo->prepare("INSERT INTO glass_vendors (vendor_name, contact_person, phone, address, is_active, created_by) VALUES (?, ?, ?, ?, 1, ?)")
                ->execute([sanitize($name), $contactPersonVal, $phoneVal, $addressVal, (int) ($_SESSION['user_id'] ?? 0) ?: null]);
            setFlash('success', 'Glass Vendor added');
        }
        redirect('pages/glass_vendors.php');
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('glass_vendors', 'delete');
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("UPDATE glass_vendors SET is_active=0 WHERE id=?")->execute([$id]);
            setFlash('success', 'Glass Vendor deleted');
        }
        redirect('pages/glass_vendors.php');
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $stmt = $pdo->prepare("SELECT * FROM glass_vendors WHERE id=?");
    $stmt->execute([$editId]);
    $editRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query("
    SELECT * FROM glass_vendors
    ORDER BY is_active DESC, vendor_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h5 class="mb-0">Glass Vendor Master</h5>
        <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/production.php">Go to Production</a>
    </div>

    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Glass Vendor' : 'Add Glass Vendor' ?></h6>
                <?php if (!$editRow && !$canAdd): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You do not have permission to add.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int) ($editRow['id'] ?? 0) ?>">
                    <div class="mb-2">
                        <label class="lms-label">Vendor Name <span class="text-danger">*</span></label>
                        <input class="lms-control" type="text" name="vendor_name"
                               value="<?= htmlspecialchars($editRow['vendor_name'] ?? '') ?>"
                               required maxlength="150" placeholder="e.g. ABC Glass">
                    </div>
                    <div class="mb-2">
                        <label class="lms-label">Contact Person</label>
                        <input class="lms-control" type="text" name="contact_person"
                               value="<?= htmlspecialchars($editRow['contact_person'] ?? '') ?>"
                               maxlength="150" placeholder="e.g. Rajeshbhai">
                    </div>
                    <div class="mb-2">
                        <label class="lms-label">Phone / Mobile</label>
                        <input class="lms-control" type="text" name="phone"
                               value="<?= htmlspecialchars($editRow['phone'] ?? '') ?>"
                               maxlength="30" placeholder="e.g. 9876543210">
                    </div>
                    <div class="mb-3">
                        <label class="lms-label">Address</label>
                        <textarea class="lms-control" name="address" rows="2"
                                  placeholder="Enter vendor address"><?= htmlspecialchars($editRow['address'] ?? '') ?></textarea>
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
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/glass_vendors.php">Cancel</a>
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
                                <th style="width:55px;">#</th>
                                <th>Vendor Name</th>
                                <th>Contact Person</th>
                                <th>Phone</th>
                                <th>Address</th>
                                <th style="width:100px;">Status</th>
                                <th style="width:160px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No glass vendors yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $i => $r): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td class="fw-medium"><?= htmlspecialchars($r['vendor_name']) ?></td>
                                    <td><?= htmlspecialchars($r['contact_person'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($r['phone'] ?? '-') ?></td>
                                    <td class="text-muted small"><?= htmlspecialchars($r['address'] ?? '-') ?></td>
                                    <td>
                                        <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="d-flex gap-2">
                                        <?php if ($canEdit): ?>
                                            <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/glass_vendors.php?edit=<?= (int) $r['id'] ?>">Edit</a>
                                        <?php endif; ?>
                                        <?php if ($canDelete && !empty($r['is_active'])): ?>
                                            <form method="post" data-confirm="Delete this glass vendor?">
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
