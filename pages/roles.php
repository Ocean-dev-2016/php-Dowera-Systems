<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
requireAuth();
requirePermission('roles', 'view');

$pageTitle = 'Roles & Permissions';
$activeNav = 'roles';
$flash = getFlash();

// Ensure master permissions exist so they can be assigned to roles.
try {
    $permSeed = [
        ['countries','view','View Countries'], ['countries','add','Add Country'], ['countries','edit','Edit Country'], ['countries','delete','Delete Country'],
        ['states','view','View States'],       ['states','add','Add State'],     ['states','edit','Edit State'],     ['states','delete','Delete State'],
        ['cities','view','View Cities'],       ['cities','add','Add City'],      ['cities','edit','Edit City'],      ['cities','delete','Delete City'],
        ['sources','view','View Inquiry Sources'], ['sources','add','Add Inquiry Source'], ['sources','edit','Edit Inquiry Source'], ['sources','delete','Delete Inquiry Source'],
        ['site_types','view','View Site Types'], ['site_types','add','Add Site Type'], ['site_types','edit','Edit Site Type'], ['site_types','delete','Delete Site Type'],
        ['coating_shades','view','View Coating Shades'], ['coating_shades','add','Add Coating Shade'], ['coating_shades','edit','Edit Coating Shade'], ['coating_shades','delete','Delete Coating Shade'],
        ['production','view','View Production Orders'], ['production','add','Create Manual / From Won Inquiry'], ['production','edit','Edit Production Orders'], ['production','delete','Delete Production Orders'], ['production','update_planning','Update Production Planning Status'],
        ['planning_statuses','view','View Planning Status Masters'], ['planning_statuses','add','Add Planning Status'], ['planning_statuses','edit','Edit Planning Status'], ['planning_statuses','delete','Delete Planning Status'],
        ['followups','view','View Follow-ups'], ['followups','add','Add Follow-up'], ['followups','edit','Edit Follow-up'],
        ['attendance','view','View Attendance'], ['attendance','add','Add Attendance'], ['attendance','view_all','View All Attendance'],
        ['leave_types','view','View Leave Types'], ['leave_types','add','Add Leave Type'], ['leave_types','edit','Edit Leave Type'], ['leave_types','delete','Delete Leave Type'],
        ['leaves','view','View Leaves'], ['leaves','add','Apply / Add Leave'], ['leaves','edit','Edit Leave'], ['leaves','delete','Delete Leave'], ['leaves','approval','Approve / Reject Leaves'], ['leaves','view_all','View All Leaves'],
        ['visits','view','View Visits'], ['visits','add','Add Visit'], ['visits','edit','Edit Visit'], ['visits','delete','Delete Visit'], ['visits','view_all','View All Visits'],
        ['reports','view','View Reports'],
        ['inquiry_statuses','view','View Inquiry Status Master'], ['inquiry_statuses','edit','Manage Inquiry Status Master'],
        ['followup_statuses','view','View Follow-up Status Master'], ['followup_statuses','edit','Manage Follow-up Status Master'],
        ['inquiries', 'view', 'View Inquiries'], ['inquiries', 'add', 'Add Inquiry'], ['inquiries', 'edit', 'Edit Inquiry'], ['inquiries', 'delete', 'Delete Inquiry'], ['inquiries', 'assign', 'Assign Inquiries'], ['inquiries', 'view_all', 'View All Inquiries'],
        ['followups', 'view', 'View Follow-ups'], ['followups', 'add', 'Add Follow-up'], ['followups', 'edit', 'Edit Follow-up'], ['followups', 'view_all', 'View All Follow-ups'],
        ['customers', 'view', 'View Customers'], ['customers', 'add', 'Add Customer'], ['customers', 'edit', 'Edit Customer'], ['customers', 'view_all', 'View All Customers'],
        ['dealers', 'view', 'View Dealers'], ['dealers', 'add', 'Add Dealer'], ['dealers', 'edit', 'Edit Dealer'], ['dealers', 'delete', 'Delete Dealer'],
        ['architects', 'view', 'View Architects'], ['architects', 'add', 'Add Architect'], ['architects', 'edit', 'Edit Architect'], ['architects', 'delete', 'Delete Architect'],
        ['dashboard', 'view', 'View Dashboard'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) $ins->execute($p);
} catch (Throwable $e) {}
ensureProductionMenuRights($pdo);

// Fetch roles list
$roles = $pdo->query("SELECT * FROM roles ORDER BY id")->fetchAll();
$currentRoleId = isset($_GET['role']) ? (int)$_GET['role'] : ($roles[0]['id'] ?? 0);
$currentRole = null;
foreach ($roles as $r) {
    if ($r['id'] == $currentRoleId) {
        $currentRole = $r;
        break;
    }
}

// Fetch permissions and group by module
$permRows = $pdo->query("SELECT * FROM permissions WHERE id > 0 ORDER BY module, id")->fetchAll();
$modules = [];
$allKeys = [];
foreach ($permRows as $row) {
    if (($row['module'] ?? '') === 'customers' && ($row['permission_key'] ?? '') === 'delete') {
        continue;
    }
    $modules[$row['module']][] = $row;
    $allKeys[$row['permission_key']] = true;
}
$productionModules = [];
foreach (['production_dashboard', 'production'] as $prodModule) {
    if (isset($modules[$prodModule])) {
        $productionModules[$prodModule] = $modules[$prodModule];
        unset($modules[$prodModule]);
    }
}
$modules = $productionModules + $modules;

// Build permission-key columns (ordered, then append any extra keys from DB)
$keyOrder = ['view', 'add', 'edit', 'delete', 'assign', 'view_all', 'print', 'excel', 'approval', 'all_data', 'personal_data', 'channel_rights', 'custom_permissions', 'restore'];
$permKeys = [];
foreach ($keyOrder as $k) {
    if (isset($allKeys[$k])) $permKeys[] = $k;
}
foreach (array_keys($allKeys) as $k) {
    if (!in_array($k, $permKeys, true)) $permKeys[] = $k;
}

// Current role permissions
$rolePermIds = [];
if ($currentRoleId) {
    $stmt = $pdo->prepare("SELECT permission_id FROM role_permissions WHERE role_id = ?");
    $stmt->execute([$currentRoleId]);
    $rolePermIds = array_map('intval', array_column($stmt->fetchAll(), 'permission_id'));
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($_POST['action'] === 'create_role') {
            requirePermission('roles', 'add');
            $roleName = sanitize($_POST['role_name']);
            $roleSlug = sanitize($_POST['role_slug']);
            $desc = sanitize($_POST['description'] ?? '');

            $chk = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE role_slug = ?");
            $chk->execute([$roleSlug]);
            if ((int)$chk->fetchColumn() > 0) {
                throw new Exception('Role slug already exists.');
            }

            $stmt = $pdo->prepare("INSERT INTO roles (role_name, role_slug, description, is_active) VALUES (?, ?, ?, 1)");
            $stmt->execute([
                $roleName,
                $roleSlug,
                $desc
            ]);
            $currentRoleId = (int)$pdo->lastInsertId();
            if ($currentRoleId <= 0) {
                $find = $pdo->prepare("SELECT id FROM roles WHERE role_slug = ? LIMIT 1");
                $find->execute([$roleSlug]);
                $currentRoleId = (int) ($find->fetchColumn() ?: 0);
            }
            grantDefaultNewRolePermissions($pdo, $currentRoleId);
            setFlash('success', 'Role created successfully.');
        } elseif ($_POST['action'] === 'update_role') {
            requirePermission('roles', 'edit');
            $roleId = (int)$_POST['role_id'];
            $roleName = sanitize($_POST['role_name']);
            $roleSlug = sanitize($_POST['role_slug']);
            $desc = sanitize($_POST['description'] ?? '');
            $isActive = isset($_POST['is_active']) ? 1 : 0;

            $stmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
            $stmt->execute([$roleId]);
            $role = $stmt->fetch();
            if (!$role) throw new Exception('Role not found.');

            if ($role['role_slug'] === 'super_admin') {
                // Avoid breaking hard-coded super admin behavior.
                $roleSlug = 'super_admin';
                $isActive = 1;
            }

            $chk = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE role_slug = ? AND id <> ?");
            $chk->execute([$roleSlug, $roleId]);
            if ((int)$chk->fetchColumn() > 0) {
                throw new Exception('Role slug already exists.');
            }

            $upd = $pdo->prepare("UPDATE roles SET role_name=?, role_slug=?, description=?, is_active=? WHERE id=?");
            $upd->execute([$roleName, $roleSlug, $desc, $isActive, $roleId]);

            if ((int)$_SESSION['role_id'] === $roleId) {
                $_SESSION['role_slug'] = $roleSlug;
                $_SESSION['role_name'] = $roleName;
                $_SESSION['role'] = $roleSlug; // legacy usage
            }
            $currentRoleId = $roleId;
            setFlash('success', 'Role updated successfully.');
        } elseif ($_POST['action'] === 'save_permissions') {
            requirePermission('roles', 'edit');
            $roleId = (int)$_POST['role_id'];
            $selected = array_values(array_unique(array_filter(array_map('intval', $_POST['permissions'] ?? []), static fn($pid) => $pid > 0)));
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$roleId]);
            if ($selected) {
                $nextRolePermId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM role_permissions")->fetchColumn();
                $ins = $pdo->prepare("INSERT INTO role_permissions (id, role_id, permission_id) VALUES (?, ?, ?)");
                foreach ($selected as $pid) {
                    $nextRolePermId++;
                    $ins->execute([$nextRolePermId, $roleId, $pid]);
                }
            }
            $pdo->commit();
            // Refresh cached permissions if current user edited own role
            if ((int)$_SESSION['role_id'] === $roleId) {
                loadUserPermissions($pdo, $_SESSION['user_id']);
            }
            setFlash('success', 'Permissions updated.');
        } elseif ($_POST['action'] === 'delete_role') {
            requirePermission('roles', 'delete');
            $roleId = (int)$_POST['role_id'];
            $stmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
            $stmt->execute([$roleId]);
            $role = $stmt->fetch();
            if (!$role) throw new Exception('Role not found.');
            if ($role['role_slug'] === 'super_admin') throw new Exception('Cannot delete the Super Admin role.');
            $u = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ?");
            $u->execute([$roleId]);
            if ($u->fetchColumn() > 0) throw new Exception('Cannot delete a role that is assigned to users.');
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$roleId]);
            $pdo->prepare("DELETE FROM roles WHERE id = ?")->execute([$roleId]);
            $pdo->commit();
            setFlash('success', 'Role deleted successfully.');
            // After deletion, move selection to the first available role
            $currentRoleId = (int)($pdo->query("SELECT id FROM roles ORDER BY id LIMIT 1")->fetchColumn() ?? 0);
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        setFlash('danger', $e->getMessage());
    }
    // Redirect back to the same page (correct path is /pages/roles.php)
    // Previous redirect pointed to /roles.php which does not exist, so the form
    // appeared to do nothing. Using the explicit pages/ path fixes the POST/redirect.
    redirect('pages/roles.php' . ($currentRoleId ? '?role=' . $currentRoleId : ''));
}

include '../includes/header.php';
?>

<div class="mb-4">
    <h4 class="fw-bold text-dark mb-1">Roles & Permissions</h4>
    <p class="text-muted mb-0">Create roles and control module-level access.</p>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white fw-semibold">Roles</div>
            <div class="card-body">
                <div class="list-group mb-3">
                    <?php foreach ($roles as $r): ?>
                        <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= $r['id']==$currentRoleId?'active':''; ?>"
                           href="?role=<?= $r['id']; ?>">
                            <span><?= htmlspecialchars($r['role_name']); ?></span>
                            <small class="text-muted"><?= $r['role_slug']; ?></small>
                        </a>
                    <?php endforeach; ?>
                </div>

                <?php if (can('roles','edit') && $currentRole): ?>
                <form method="post" id="roleUpdateForm" class="border-top pt-3 mb-2">
                    <input type="hidden" name="action" value="update_role">
                    <input type="hidden" name="role_id" value="<?= (int)$currentRoleId; ?>">
                    <div class="mb-2">
                        <label class="form-label">Role Name</label>
                        <input type="text" name="role_name" class="form-control" required value="<?= htmlspecialchars($currentRole['role_name']); ?>">
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Role Slug</label>
                        <input type="text" name="role_slug" class="form-control" required
                               value="<?= htmlspecialchars($currentRole['role_slug']); ?>"
                               <?= $currentRole['role_slug'] === 'super_admin' ? 'readonly' : ''; ?>>
                        <?php if ($currentRole['role_slug'] === 'super_admin'): ?>
                            <div class="form-text">Super Admin slug cannot be changed.</div>
                        <?php endif; ?>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Description</label>
                        <textarea name="description" rows="2" class="form-control"><?= htmlspecialchars($currentRole['description'] ?? ''); ?></textarea>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="is_active" id="roleActive" value="1"
                               <?= ((int)($currentRole['is_active'] ?? 1) === 1) ? 'checked' : ''; ?>
                               <?= $currentRole['role_slug'] === 'super_admin' ? 'disabled' : ''; ?>>
                        <label class="form-check-label" for="roleActive">Active</label>
                    </div>
                </form>

                <div class="d-flex gap-2 align-items-stretch flex-nowrap mb-3">
                    <button type="submit" form="roleUpdateForm" class="btn btn-sm btn-outline-primary flex-fill">Update Role</button>
                    <?php if (can('roles','delete') && $currentRole['role_slug'] !== 'super_admin'): ?>
                        <form method="post" class="m-0 flex-fill"
                              data-confirm="Delete this role?"
                              data-confirm-title="Delete Role"
                              data-confirm-ok="Yes, Delete"
                              data-confirm-cancel="Cancel">
                            <input type="hidden" name="action" value="delete_role">
                            <input type="hidden" name="role_id" value="<?= (int)$currentRoleId; ?>">
                            <button class="btn btn-sm btn-outline-danger w-100">Delete</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (can('roles','add')): ?>
                <form method="post" class="border-top pt-3">
                    <input type="hidden" name="action" value="create_role">
                    <div class="mb-2">
                        <label class="form-label">Role Name</label>
                        <input type="text" name="role_name" class="form-control" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Role Slug</label>
                        <input type="text" name="role_slug" class="form-control" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label">Description</label>
                        <textarea name="description" rows="2" class="form-control"></textarea>
                    </div>
                    <button class="btn btn-primary w-100">Create Role</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <?php if ($currentRoleId): ?>
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <span class="fw-semibold">Permissions</span>
                <span class="badge bg-light text-dark">Role ID: <?= $currentRoleId; ?></span>
            </div>
            <div class="card-body">
                <form method="post">
                    <input type="hidden" name="action" value="save_permissions">
                    <input type="hidden" name="role_id" value="<?= $currentRoleId; ?>">

                    <div class="perm-matrix-wrap">
                        <table class="table table-sm align-middle mb-0 lms-perm-matrix" id="permMatrix" data-no-datatable="1">
                            <thead>
                                <tr>
                                    <th class="perm-sticky perm-col-module">Submenu Name</th>
                                    <?php foreach ($permKeys as $k): ?>
                                        <?php
                                        $labelMap = [
                                            'view' => 'View',
                                            'add' => 'Add',
                                            'edit' => 'Update',
                                            'delete' => 'Delete',
                                        ];
                                        $colLabel = $labelMap[$k] ?? ucwords(str_replace('_', ' ', $k));
                                        ?>
                                        <th class="text-center perm-col"><?= htmlspecialchars($colLabel); ?></th>
                                    <?php endforeach; ?>
                                    <th class="text-center perm-col-checkall">
                                        Check All
                                        <div class="mt-1">
                                            <input class="form-check-input perm-toggle-all" type="checkbox" id="permToggleAll" aria-label="Check all permissions">
                                        </div>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($modules as $moduleName => $perms): ?>
                                    <?php
                                    $permByKey = [];
                                    foreach ($perms as $p) {
                                        $permByKey[$p['permission_key']] = $p;
                                    }
                                    $rowLabel = ucwords(str_replace('_', ' ', (string)$moduleName));
                                    if ($moduleName === 'production_dashboard') {
                                        $rowLabel = 'Production Dashboard';
                                    } elseif ($moduleName === 'production') {
                                        $rowLabel = 'Production Orders';
                                    }
                                    ?>
                                    <tr>
                                        <td class="perm-sticky perm-col-module">
                                            <div class="perm-module"><?= htmlspecialchars($rowLabel); ?></div>
                                            <div class="perm-module-slug"><?= htmlspecialchars((string)$moduleName); ?></div>
                                        </td>
                                        <?php foreach ($permKeys as $k): ?>
                                            <td class="text-center perm-cell">
                                                <?php if (isset($permByKey[$k])): ?>
                                                    <?php $p = $permByKey[$k]; ?>
                                                    <input class="form-check-input perm-box"
                                                           type="checkbox"
                                                           id="perm<?= (int)$currentRoleId; ?>_<?= (int)$p['id']; ?>"
                                                           name="permissions[]"
                                                           value="<?= (int)$p['id']; ?>"
                                                           data-module="<?= htmlspecialchars($moduleName); ?>"
                                                           data-key="<?= htmlspecialchars($k); ?>"
                                                           <?= in_array((int)$p['id'], $rolePermIds, true) ? 'checked' : ''; ?>>
                                                <?php else: ?>
                                                    <span class="perm-na">—</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="text-center perm-cell perm-cell-checkall">
                                            <input class="form-check-input perm-row-toggle" type="checkbox" aria-label="Check all in this row">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if (can('roles','edit')): ?>
                        <div class="d-flex gap-2 flex-wrap">
                            <button class="btn btn-primary">Save Permissions</button>
                        </div>
                    <?php endif; ?>
                </form>
            </div>
        </div>
        <?php else: ?>
            <div class="alert alert-info">No roles found.</div>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const table = document.getElementById('permMatrix');
    if (!table) return;

    function syncRow(row) {
        const boxes = Array.from(row.querySelectorAll('input.perm-box'));
        const toggle = row.querySelector('input.perm-row-toggle');
        if (!toggle) return;
        if (boxes.length === 0) {
            toggle.checked = false;
            toggle.indeterminate = false;
            return;
        }
        const checkedCount = boxes.filter(b => b.checked).length;
        toggle.checked = checkedCount === boxes.length;
        toggle.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
    }

    function syncAll() {
        const allToggle = document.getElementById('permToggleAll');
        if (!allToggle) return;
        const boxes = Array.from(table.querySelectorAll('tbody input.perm-box'));
        const checkedCount = boxes.filter(b => b.checked).length;
        allToggle.checked = boxes.length > 0 && checkedCount === boxes.length;
        allToggle.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
    }

    table.querySelectorAll('tbody tr').forEach(syncRow);
    syncAll();

    table.addEventListener('change', function (e) {
        const t = e.target;
        if (!(t instanceof HTMLInputElement)) return;

        if (t.classList.contains('perm-row-toggle')) {
            const row = t.closest('tr');
            if (!row) return;
            row.querySelectorAll('input.perm-box').forEach(b => { b.checked = t.checked; });
            syncRow(row);
            syncAll();
            return;
        }

        if (t.classList.contains('perm-box')) {
            const row = t.closest('tr');
            if (row) {
                syncRow(row);
                // ─── Automatic Permission Mapping ───────────────────
                // Map modules to their dependent "master" modules.
                const dependencyMap = {
                    'inquiries': ['sources', 'inquiry_statuses', 'followup_statuses', 'site_types', 'countries', 'states', 'cities'],
                    'followups': ['followup_statuses'],
                    'dealers':    ['countries', 'states', 'cities'],
                    'architects': ['countries', 'states', 'cities'],
                    'customers':  ['countries', 'states', 'cities']
                };

                const module = t.dataset.module;
                const key = t.dataset.key; 

                if (t.checked && dependencyMap[module]) {
                    const masters = dependencyMap[module];
                    table.querySelectorAll('input.perm-box').forEach(box => {
                        if (masters.includes(box.dataset.module) && box.dataset.key === key) {
                            if (!box.checked) {
                                box.checked = true;
                                syncRow(box.closest('tr'));
                            }
                        }
                    });
                }
            }
            syncAll();
            return;
        }

        if (t.id === 'permToggleAll') {
            const checked = t.checked;
            table.querySelectorAll('tbody input.perm-box').forEach(b => { b.checked = checked; });
            table.querySelectorAll('tbody tr').forEach(syncRow);
            syncAll();
        }
    });
});
</script>

<?php include '../includes/footer.php'; ?>
