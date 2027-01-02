<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

requireAuth();
ensureLeavesSchema($pdo);
if (!empty($_SESSION['user_id'])) {
    loadUserPermissions($pdo, (int) $_SESSION['user_id']);
}
requirePermission('leaves', 'view');

$pageTitle = 'Leave Management';
$activeNav = 'leaves';

$userId = (int) ($_SESSION['user_id'] ?? 0);
$loggedInUserName = trim((string) ($_SESSION['name'] ?? ($_SESSION['username'] ?? '')));
$roleSlug = (string) ($_SESSION['role_slug'] ?? ($_SESSION['role'] ?? ''));
$isAdminRole = in_array($roleSlug, ['super_admin', 'admin'], true);
$isHrRole = isLeaveHrRole($roleSlug);
$canApprove = $isAdminRole || $isHrRole;
$canViewAll = $isAdminRole || $isHrRole || can('leaves', 'view_all');
$canAdd = can('leaves', 'add');
$canEdit = can('leaves', 'edit');
$canDelete = $isAdminRole || can('leaves', 'delete');

$leaveTypes = $pdo->query("SELECT id, type_name FROM leave_types WHERE is_active = 1 ORDER BY type_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$staffUsers = $canViewAll
    ? ($pdo->query("SELECT id, name, username FROM users WHERE is_active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [])
    : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int) ($_POST['id'] ?? 0);
        $targetUserId = $canApprove ? (int) ($_POST['user_id'] ?? $userId) : $userId;
        if ($targetUserId <= 0) $targetUserId = $userId;
        $leaveTypeId = (int) ($_POST['leave_type_id'] ?? 0);
        $fromDate = trim((string) ($_POST['from_date'] ?? ''));
        $dayPart = trim((string) ($_POST['day_part'] ?? 'full'));
        if (!in_array($dayPart, ['full', 'first_half', 'second_half'], true)) {
            $dayPart = 'full';
        }
        $isHalfDay = $dayPart !== 'full' ? 1 : 0;
        $toDate = $isHalfDay ? $fromDate : trim((string) ($_POST['to_date'] ?? ''));
        $reason = trim((string) ($_POST['reason'] ?? ''));

        if ($leaveTypeId <= 0 || $fromDate === '' || $toDate === '' || $reason === '') {
            setFlash('danger', 'Please fill all required fields.');
            redirect('pages/leaves.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            setFlash('danger', 'Please enter valid dates.');
            redirect('pages/leaves.php' . ($id > 0 ? '?edit=' . $id : ''));
        }
        if (strtotime($toDate) < strtotime($fromDate)) {
            setFlash('danger', 'To Date cannot be before From Date.');
            redirect('pages/leaves.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        $ltChk = $pdo->prepare("SELECT id, type_name FROM leave_types WHERE id = ? AND is_active = 1 LIMIT 1");
        $ltChk->execute([$leaveTypeId]);
        $ltRow = $ltChk->fetch(PDO::FETCH_ASSOC);
        if (!$ltRow) {
            setFlash('danger', 'Selected Leave Type is invalid.');
            redirect('pages/leaves.php');
        }

        // Check overlapping active leaves for same user.
        // First Half + Second Half on the same date is allowed.
        $ov = $pdo->prepare("
            SELECT id, from_date, to_date, is_half_day, day_part
            FROM leaves
            WHERE user_id = ?
              AND id <> ?
              AND status IN ('Pending', 'Approved')
              AND from_date <= ?
              AND to_date >= ?
        ");
        $ov->execute([$targetUserId, $id, $toDate, $fromDate]);
        $overlapHit = false;
        foreach ($ov->fetchAll(PDO::FETCH_ASSOC) as $ovRow) {
            $existPart = trim((string) ($ovRow['day_part'] ?? ''));
            if (!in_array($existPart, ['full', 'first_half', 'second_half'], true)) {
                $existPart = !empty($ovRow['is_half_day']) ? 'first_half' : 'full';
            }
            $existFrom = (string) ($ovRow['from_date'] ?? '');
            $existTo = (string) ($ovRow['to_date'] ?? '');
            $sameSingleDay = ($fromDate === $toDate && $existFrom === $existTo && $fromDate === $existFrom);
            if ($sameSingleDay && $isHalfDay && $existPart !== 'full' && $existPart !== $dayPart) {
                continue;
            }
            $overlapHit = true;
            break;
        }
        if ($overlapHit) {
            setFlash('danger', 'Leave already exists for overlapping dates.');
            redirect('pages/leaves.php' . ($id > 0 ? '?edit=' . $id : ''));
        }

        $totalDays = $isHalfDay
            ? 0.5
            : (float) (floor((strtotime($toDate) - strtotime($fromDate)) / 86400) + 1);

        if ($id > 0) {
            $curSt = $pdo->prepare("SELECT user_id, status FROM leaves WHERE id = ? LIMIT 1");
            $curSt->execute([$id]);
            $curRow = $curSt->fetch(PDO::FETCH_ASSOC);
            if (!$curRow) {
                setFlash('danger', 'Leave record not found.');
                redirect('pages/leaves.php');
            }
            $isOwnLeave = ((int) $curRow['user_id'] === $userId);
            $canEditThisLeave = ($curRow['status'] === 'Pending') && ($isOwnLeave || ($canViewAll && $canEdit));
            if (!$canEditThisLeave) {
                setFlash('danger', 'Only pending leaves can be edited.');
                redirect('pages/leaves.php');
            }
            $pdo->prepare("
                UPDATE leaves
                SET user_id = ?, leave_type_id = ?, from_date = ?, to_date = ?, total_days = ?, is_half_day = ?, day_part = ?, reason = ?
                WHERE id = ?
            ")->execute([$targetUserId, $leaveTypeId, $fromDate, $toDate, $totalDays, $isHalfDay, $dayPart, $reason, $id]);
            setFlash('success', 'Leave updated successfully.');
        } else {
            requirePermission('leaves', 'add');
            $pdo->prepare("
                INSERT INTO leaves (user_id, leave_type_id, from_date, to_date, total_days, is_half_day, day_part, reason, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)
            ")->execute([$targetUserId, $leaveTypeId, $fromDate, $toDate, $totalDays, $isHalfDay, $dayPart, $reason, $userId]);
            $newLeaveId = (int) $pdo->lastInsertId();

            // Notify Admin & Leave Approvers
            try {
                $empSt = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(name),''), username) FROM users WHERE id = ? LIMIT 1");
                $empSt->execute([$targetUserId]);
                $empName = (string) ($empSt->fetchColumn() ?: 'Employee');
                $dateLabel = ($fromDate === $toDate)
                    ? date('d M Y', strtotime($fromDate))
                    : (date('d M Y', strtotime($fromDate)) . ' - ' . date('d M Y', strtotime($toDate)));
                $partLabel = $dayPart === 'first_half' ? 'First Half' : ($dayPart === 'second_half' ? 'Second Half' : 'Full Day');
                $msg = $empName . ' applied for ' . $ltRow['type_name'] . ' (' . $dateLabel . ', ' . $partLabel . ', ' . $totalDays . ' day(s)).';
                $approvers = $pdo->query("
                    SELECT DISTINCT u.id
                    FROM users u
                    JOIN roles r ON r.id = u.role_id
                    LEFT JOIN role_permissions rp ON rp.role_id = r.id
                    LEFT JOIN permissions p ON p.id = rp.permission_id
                    WHERE u.is_active = 1
                      AND (r.role_slug IN ('super_admin','admin','EMPLOYEE PERFORMANCE','hr') OR LOWER(r.role_name) = 'hr')
                ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                foreach ($approvers as $aid) {
                    $aid = (int) $aid;
                    if ($aid <= 0 || $aid === $userId) continue;
                    pushNotification($pdo, $aid, 'New Leave Request', $msg, 'System', 'leave', $newLeaveId, BASE_URL . 'pages/leaves.php', $userId);
                }
            } catch (Throwable $eN) {
            }

            setFlash('success', 'Leave request submitted successfully.');
        }
        redirect('pages/leaves.php');
    }

    if (in_array($action, ['approve', 'reject'], true) && $canApprove) {
        $id = (int) ($_POST['id'] ?? 0);
        $remark = trim((string) ($_POST['action_remark'] ?? ''));
        $newStatus = $action === 'approve' ? 'Approved' : 'Rejected';
        $st = $pdo->prepare("SELECT l.id, l.user_id, l.from_date, l.to_date, lt.type_name FROM leaves l JOIN leave_types lt ON lt.id = l.leave_type_id WHERE l.id = ? LIMIT 1");
        $st->execute([$id]);
        $lRow = $st->fetch(PDO::FETCH_ASSOC);
        if ($lRow) {
            $pdo->prepare("
                UPDATE leaves
                SET status = ?, action_remark = ?, approved_by = ?, approved_at = NOW()
                WHERE id = ?
            ")->execute([$newStatus, $remark !== '' ? $remark : null, $userId, $id]);

            try {
                resolveLeaveRequestNotifications($pdo, $id, $newStatus, $remark);
                $targetUid = (int) $lRow['user_id'];
                if ($targetUid > 0 && $targetUid !== $userId) {
                    $dtLbl = date('d M Y', strtotime($lRow['from_date']));
                    $msg = 'Your ' . $lRow['type_name'] . ' (' . $dtLbl . ') has been ' . $newStatus . ($remark !== '' ? (' — ' . $remark) : '.');
                    pushNotification($pdo, $targetUid, 'Leave ' . $newStatus, $msg, 'System', 'leave', $id, BASE_URL . 'pages/leaves.php', $userId);
                }
            } catch (Throwable $eN2) {
            }

            setFlash('success', 'Leave ' . strtolower($newStatus) . '.');
        }
        redirect('pages/leaves.php');
    }

    if ($action === 'delete' && $canDelete) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("DELETE FROM leaves WHERE id = ?")->execute([$id]);
            setFlash('success', 'Leave deleted.');
        }
        redirect('pages/leaves.php');
    }
}

$filterUser = $canViewAll ? (int) ($_GET['user_id'] ?? 0) : $userId;
$filterType = (int) ($_GET['leave_type_id'] ?? 0);
$filterStatus = trim((string) ($_GET['status'] ?? 'All'));
$fromDateFilter = trim((string) ($_GET['from_date'] ?? ''));
$toDateFilter = trim((string) ($_GET['to_date'] ?? ''));

$where = ['1=1'];
$params = [];
if (!$canViewAll) {
    $where[] = 'l.user_id = ?';
    $params[] = $userId;
} elseif ($filterUser > 0) {
    $where[] = 'l.user_id = ?';
    $params[] = $filterUser;
}
if ($filterType > 0) {
    $where[] = 'l.leave_type_id = ?';
    $params[] = $filterType;
}
if ($filterStatus !== '' && $filterStatus !== 'All') {
    $where[] = 'l.status = ?';
    $params[] = $filterStatus;
}
if ($fromDateFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDateFilter)) {
    $where[] = 'l.to_date >= ?';
    $params[] = $fromDateFilter;
}
if ($toDateFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDateFilter)) {
    $where[] = 'l.from_date <= ?';
    $params[] = $toDateFilter;
}

$sql = "
    SELECT l.*,
           lt.type_name,
           COALESCE(NULLIF(TRIM(u.name),''), u.username) AS employee_name,
           COALESCE(NULLIF(TRIM(ap.name),''), ap.username) AS approver_name
    FROM leaves l
    JOIN leave_types lt ON lt.id = l.leave_type_id
    JOIN users u ON u.id = l.user_id
    LEFT JOIN users ap ON ap.id = l.approved_by
    WHERE " . implode(' AND ', $where) . "
    ORDER BY FIELD(l.status, 'Pending', 'Approved', 'Rejected', 'Cancelled'), l.from_date DESC, l.id DESC
";
$stList = $pdo->prepare($sql);
$stList->execute($params);
$leaves = $stList->fetchAll(PDO::FETCH_ASSOC);

$counts = ['Total' => count($leaves), 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0];
foreach ($leaves as $lv) {
    if (isset($counts[$lv['status']])) {
        $counts[$lv['status']]++;
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0) {
    $stEd = $pdo->prepare("SELECT * FROM leaves WHERE id = ? LIMIT 1");
    $stEd->execute([$editId]);
    $cand = $stEd->fetch(PDO::FETCH_ASSOC);
    if ($cand && $cand['status'] === 'Pending' && (((int) $cand['user_id'] === $userId) || ($canViewAll && $canEdit))) {
        $editRow = $cand;
    }
}
$editDayPart = 'full';
if ($editRow) {
    $editDayPart = trim((string) ($editRow['day_part'] ?? ''));
    if (!in_array($editDayPart, ['full', 'first_half', 'second_half'], true)) {
        $editDayPart = !empty($editRow['is_half_day']) ? 'first_half' : 'full';
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h5 class="mb-0">Leave Management</h5>
            <div class="text-muted small">Apply, track and approve employee leaves</div>
        </div>
        <div class="d-flex gap-2">
            <?php if (can('leave_types', 'view')): ?>
                <a href="<?= BASE_URL ?>pages/leave_types.php" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-calendar-check me-1"></i> Leave Types
                </a>
            <?php endif; ?>
            <?php if ($canAdd): ?>
                <button type="button" class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#leaveModal" onclick="resetLeaveForm()">
                    <i class="bi bi-plus-lg me-1"></i> Apply Leave
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="card p-3 border-0 shadow-sm">
                <div class="text-muted small">Total Leaves</div>
                <div class="fs-4 fw-bold"><?= (int) $counts['Total'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card p-3 border-0 shadow-sm">
                <div class="text-muted small">Pending</div>
                <div class="fs-4 fw-bold text-warning"><?= (int) $counts['Pending'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card p-3 border-0 shadow-sm">
                <div class="text-muted small">Approved</div>
                <div class="fs-4 fw-bold text-success"><?= (int) $counts['Approved'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card p-3 border-0 shadow-sm">
                <div class="text-muted small">Rejected</div>
                <div class="fs-4 fw-bold text-danger"><?= (int) $counts['Rejected'] ?></div>
            </div>
        </div>
    </div>

    <div class="card p-3 mb-3">
        <form method="GET" class="row g-2 align-items-end">
            <?php if ($canViewAll): ?>
            <div class="col-md-2">
                <label class="lms-label">Employee</label>
                <select name="user_id" class="lms-control js-select2">
                    <option value="0">All Employees</option>
                    <?php foreach ($staffUsers as $su): ?>
                        <option value="<?= (int) $su['id'] ?>" <?= $filterUser === (int) $su['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars(trim((string) ($su['name'] ?: $su['username']))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-md-2">
                <label class="lms-label">Leave Type</label>
                <select name="leave_type_id" class="lms-control js-select2">
                    <option value="0">All Types</option>
                    <?php foreach ($leaveTypes as $lt): ?>
                        <option value="<?= (int) $lt['id'] ?>" <?= $filterType === (int) $lt['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($lt['type_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="lms-label">Status</label>
                <select name="status" class="lms-control js-select2">
                    <?php foreach (['All', 'Pending', 'Approved', 'Rejected'] as $stOpt): ?>
                        <option value="<?= $stOpt ?>" <?= $filterStatus === $stOpt ? 'selected' : '' ?>><?= $stOpt ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="lms-label">From Date</label>
                <input type="date" name="from_date" class="lms-control" min="1900-01-01" max="9999-12-31" value="<?= htmlspecialchars($fromDateFilter) ?>">
            </div>
            <div class="col-md-2">
                <label class="lms-label">To Date</label>
                <input type="date" name="to_date" class="lms-control" min="1900-01-01" max="9999-12-31" value="<?= htmlspecialchars($toDateFilter) ?>">
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-danger btn-sm px-3">Filter</button>
                <a href="<?= BASE_URL ?>pages/leaves.php" class="btn btn-outline-secondary btn-sm">Reset</a>
            </div>
        </form>
    </div>

    <div class="card p-3">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="leavesTable">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Employee</th>
                        <th>Leave Type</th>
                        <th>From Date</th>
                        <th>To Date</th>
                        <th>Days</th>
                        <th>Reason</th>
                        <th>Status</th>
                        <th>Action By</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($leaves as $i => $lv):
                        $st = (string) $lv['status'];
                        $badgeCls = $st === 'Approved' ? 'bg-success'
                            : ($st === 'Rejected' ? 'bg-danger'
                            : ($st === 'Cancelled' ? 'bg-secondary' : 'bg-warning text-dark'));
                        $isOwnPending = ((int) $lv['user_id'] === $userId && $st === 'Pending');
                    ?>
                    <tr>
                        <td><?= $i + 1 ?></td>
                        <td class="fw-medium"><?= htmlspecialchars($lv['employee_name']) ?></td>
                        <td>
                            <?= htmlspecialchars($lv['type_name']) ?>
                        </td>
                        <td><?= date('d M Y', strtotime($lv['from_date'])) ?></td>
                        <td><?= date('d M Y', strtotime($lv['to_date'])) ?></td>
                        <td>
                            <?= rtrim(rtrim((string) $lv['total_days'], '0'), '.') ?>
                            <?php
                            $lvPart = trim((string) ($lv['day_part'] ?? ''));
                            if (!in_array($lvPart, ['full', 'first_half', 'second_half'], true)) {
                                $lvPart = !empty($lv['is_half_day']) ? 'first_half' : 'full';
                            }
                            $lvPartLabel = $lvPart === 'first_half' ? 'First Half' : ($lvPart === 'second_half' ? 'Second Half' : 'Full Day');
                            ?>
                            <div class="small text-muted"><?= htmlspecialchars($lvPartLabel) ?></div>
                        </td>
                        <td style="max-width:220px;">
                            <div><?= htmlspecialchars($lv['reason']) ?></div>
                            <?php if (!empty($lv['action_remark'])): ?>
                                <div class="small text-muted">Remark: <?= htmlspecialchars($lv['action_remark']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge <?= $badgeCls ?>"><?= htmlspecialchars($st) ?></span></td>
                        <td><?= !empty($lv['approver_name']) ? htmlspecialchars($lv['approver_name']) : '—' ?></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <?php if ($canApprove && $st === 'Pending'): ?>
                                    <button type="button" class="btn btn-sm btn-success" title="Approve"
                                            onclick="openLeaveActionModal(<?= (int) $lv['id'] ?>, 'approve', '<?= htmlspecialchars($lv['employee_name'], ENT_QUOTES) ?>')">
                                        <i class="bi bi-check-lg"></i>
                                    </button>
                                    <button type="button" class="btn btn-sm btn-danger" title="Reject"
                                            onclick="openLeaveActionModal(<?= (int) $lv['id'] ?>, 'reject', '<?= htmlspecialchars($lv['employee_name'], ENT_QUOTES) ?>')">
                                        <i class="bi bi-x-lg"></i>
                                    </button>
                                <?php endif; ?>
                                <?php if ($st === 'Pending' && ($isOwnPending || ($canViewAll && $canEdit))): ?>
                                    <a href="<?= BASE_URL ?>pages/leaves.php?edit=<?= (int) $lv['id'] ?>" class="btn btn-sm btn-outline-primary" title="Edit">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                    <form method="post" class="d-inline" data-confirm="Delete this leave record?">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $lv['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Apply / Edit Leave Modal -->
<div class="modal fade" id="leaveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="lv_id" value="<?= (int) ($editRow['id'] ?? 0) ?>">
            <div class="modal-header">
                <?php $modalBaseTitle = $editRow ? 'Edit Leave' : 'Apply Leave'; ?>
                <h5 class="modal-title" id="lv_modal_title"><?= htmlspecialchars((!$canApprove && $loggedInUserName !== '') ? ($modalBaseTitle . ' — ' . $loggedInUserName) : $modalBaseTitle) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <?php if ($canApprove): ?>
                <div class="mb-3">
                    <label class="lms-label">Employee <span class="text-danger">*</span></label>
                    <select name="user_id" id="lv_user_id" class="lms-control js-select2" required data-placeholder="Select Employee" data-allow-clear="off">
                        <?php foreach ($staffUsers as $su):
                            $selUid = $editRow ? (int) $editRow['user_id'] : $userId;
                        ?>
                            <option value="<?= (int) $su['id'] ?>" <?= $selUid === (int) $su['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars(trim((string) ($su['name'] ?: $su['username']))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php else: ?>
                <input type="hidden" name="user_id" value="<?= (int) $userId ?>">
                <?php endif; ?>

                <div class="mb-3">
                    <label class="lms-label">Leave Type <span class="text-danger">*</span></label>
                    <select name="leave_type_id" id="lv_type_id" class="lms-control js-select2" required data-placeholder="Select Leave Type" data-allow-clear="off">
                        <option value="">Select Leave Type</option>
                        <?php foreach ($leaveTypes as $lt): ?>
                            <option value="<?= (int) $lt['id'] ?>" <?= ((int) ($editRow['leave_type_id'] ?? 0) === (int) $lt['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($lt['type_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="lms-label">Day Type <span class="text-danger">*</span></label>
                    <select name="day_part" id="lv_day_part" class="lms-control js-select2" required data-placeholder="Select Day Type" data-search="off" data-allow-clear="off" onchange="syncLeaveDays()">
                        <option value="full" <?= $editDayPart === 'full' ? 'selected' : '' ?>>Full Day</option>
                        <option value="first_half" <?= $editDayPart === 'first_half' ? 'selected' : '' ?>>First Half</option>
                        <option value="second_half" <?= $editDayPart === 'second_half' ? 'selected' : '' ?>>Second Half</option>
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="lms-label">From Date <span class="text-danger">*</span></label>
                        <input type="date" name="from_date" id="lv_from_date" class="lms-control" min="1900-01-01" max="9999-12-31"
                               value="<?= htmlspecialchars((string) ($editRow['from_date'] ?? date('Y-m-d'))) ?>" required onchange="syncLeaveDays()">
                    </div>
                    <div class="col-6" id="lv_to_wrap">
                        <label class="lms-label">To Date <span class="text-danger">*</span></label>
                        <input type="date" name="to_date" id="lv_to_date" class="lms-control" min="1900-01-01" max="9999-12-31"
                               value="<?= htmlspecialchars((string) ($editRow['to_date'] ?? date('Y-m-d'))) ?>" required onchange="syncLeaveDays()">
                    </div>
                </div>

                <div class="mb-3 small text-muted">
                    Total Days: <strong id="lv_total_days_txt"><?= $editRow ? rtrim(rtrim((string) $editRow['total_days'], '0'), '.') : '1' ?></strong>
                </div>

                <div class="mb-0">
                    <label class="lms-label">Reason <span class="text-danger">*</span></label>
                    <textarea name="reason" id="lv_reason" class="lms-control" rows="3" maxlength="1000" required
                              placeholder="Enter reason for leave"><?= htmlspecialchars((string) ($editRow['reason'] ?? '')) ?></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn btn-danger"><?= $editRow ? 'Update Leave' : 'Submit Leave' ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Approve / Reject Leave Modal -->
<?php if ($canApprove): ?>
<div class="modal fade" id="leaveActionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <form method="post" class="modal-content">
            <input type="hidden" name="action" id="lva_action" value="approve">
            <input type="hidden" name="id" id="lva_id" value="0">
            <div class="modal-header">
                <h6 class="modal-title" id="lva_title">Approve Leave</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2" id="lva_emp"></p>
                <label class="lms-label">Remark (optional)</label>
                <textarea name="action_remark" id="lva_remark" class="lms-control" rows="2" maxlength="500" placeholder="Enter remark"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn btn-sm btn-success" id="lva_btn">Confirm</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
function syncLeaveDays() {
    const partEl = document.getElementById('lv_day_part');
    const fromEl = document.getElementById('lv_from_date');
    const toEl = document.getElementById('lv_to_date');
    const toWrap = document.getElementById('lv_to_wrap');
    const txt = document.getElementById('lv_total_days_txt');
    if (!fromEl || !toEl) return;
    const dayPart = partEl ? String(partEl.value || 'full') : 'full';
    if (dayPart === 'first_half' || dayPart === 'second_half') {
        toEl.value = fromEl.value;
        if (toWrap) toWrap.style.display = 'none';
        if (txt) txt.textContent = '0.5';
        return;
    }
    if (toWrap) toWrap.style.display = '';
    if (fromEl.value && (!toEl.value || toEl.value < fromEl.value)) {
        toEl.value = fromEl.value;
    }
    if (fromEl.value && toEl.value) {
        const d1 = new Date(fromEl.value + 'T00:00:00');
        const d2 = new Date(toEl.value + 'T00:00:00');
        const diff = Math.floor((d2 - d1) / 86400000) + 1;
        if (txt) txt.textContent = String(diff > 0 ? diff : 1);
    }
}

function resetLeaveForm() {
    const idEl = document.getElementById('lv_id');
    if (idEl && idEl.value !== '0') {
        window.location.href = '<?= BASE_URL ?>pages/leaves.php';
        return;
    }
    const titleEl = document.getElementById('lv_modal_title');
    if (titleEl) titleEl.textContent = <?= json_encode((!$canApprove && $loggedInUserName !== '') ? ('Apply Leave — ' . $loggedInUserName) : 'Apply Leave') ?>;
    syncLeaveDays();
}

function openLeaveActionModal(id, action, empName) {
    const idEl = document.getElementById('lva_id');
    const actEl = document.getElementById('lva_action');
    const titleEl = document.getElementById('lva_title');
    const empEl = document.getElementById('lva_emp');
    const btnEl = document.getElementById('lva_btn');
    const remEl = document.getElementById('lva_remark');
    if (idEl) idEl.value = String(id);
    if (actEl) actEl.value = action;
    if (remEl) remEl.value = '';
    if (empEl) empEl.textContent = 'Employee: ' + empName;
    if (action === 'approve') {
        if (titleEl) titleEl.textContent = 'Approve Leave';
        if (btnEl) { btnEl.textContent = 'Approve'; btnEl.className = 'btn btn-sm btn-success'; }
    } else {
        if (titleEl) titleEl.textContent = 'Reject Leave';
        if (btnEl) { btnEl.textContent = 'Reject'; btnEl.className = 'btn btn-sm btn-danger'; }
    }
    bootstrap.Modal.getOrCreateInstance(document.getElementById('leaveActionModal')).show();
}

document.addEventListener('DOMContentLoaded', function () {
    syncLeaveDays();
    const partEl = document.getElementById('lv_day_part');
    if (partEl && window.jQuery) {
        jQuery(partEl).on('change select2:select', syncLeaveDays);
    }
    <?php if ($editRow): ?>
    bootstrap.Modal.getOrCreateInstance(document.getElementById('leaveModal')).show();
    <?php endif; ?>
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

