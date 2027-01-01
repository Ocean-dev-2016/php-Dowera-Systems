<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Follow-ups';
$activeNav = 'followups';

requireAuth();

// Ensure follow-up permissions exist in DB for role mapping.
try {
    $permSeed = [
        ['followups','view','View Follow-ups'],
        ['followups','add','Add Follow-up'],
        ['followups','edit','Edit Follow-up'],
        ['followups', 'view_all', 'View All Follow-ups'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) $ins->execute($p);
} catch (Throwable $e) {}

requirePermission('followups', 'view');

$canAdd  = can('followups', 'add');
$canEdit = can('followups', 'edit');

$workflowStatuses = ['Scheduled', 'Completed', 'Cancelled', 'Rescheduled'];
$followupTypes = ['Call', 'Meeting', 'Email', 'WhatsApp', 'Site Visit', 'Other'];

// Keep status master table available for follow-up status management.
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

$followupStatusCount = (int)$pdo->query("SELECT COUNT(*) FROM inquiry_statuses WHERE type='Followup'")->fetchColumn();
if ($followupStatusCount === 0) {
    $seed = $pdo->prepare("
        INSERT INTO inquiry_statuses
            (type, status_name, display_order, color1, color2, text_color, is_default, is_active)
        VALUES
            ('Followup', ?, ?, ?, ?, ?, ?, 1)
    ");
    $seedRows = [
        ['Open', 1, '#3b82f6', '#1d4ed8', '#ffffff', 1],
        ['Connected', 2, '#10b981', '#047857', '#ffffff', 0],
        ['Closed', 3, '#6b7280', '#374151', '#ffffff', 0],
    ];
    foreach ($seedRows as $row) {
        $seed->execute($row);
    }
}

// Keep follow-up status column available when the imported table is missing it.
try {
    $pdo->query("SELECT followup_status_id FROM followups LIMIT 1");
} catch (Throwable $e) {
    try {
        $pdo->exec("ALTER TABLE followups ADD COLUMN followup_status_id INT(11) NULL AFTER outcome");
    } catch (Throwable $e2) {}
}

// Activity table can be absent on legacy DBs.
$pdo->exec("
CREATE TABLE IF NOT EXISTS `inquiry_activities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `inquiry_id` int(11) NOT NULL,
  `activity_type` enum('Status Change','Assignment','Remark','Follow-up','Visit','Other') NOT NULL,
  `old_value` varchar(255) DEFAULT NULL,
  `new_value` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `done_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$followupStatuses = $pdo->query("
    SELECT id, status_name, color1, color2, text_color, is_default
    FROM inquiry_statuses
    WHERE type='Followup' AND is_active=1
    ORDER BY display_order ASC, status_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$followupStatusIds = [];
$defaultFollowupStatusId = null;
foreach ($followupStatuses as $s) {
    $sid = (int)$s['id'];
    $followupStatusIds[$sid] = true;
    if ((int)$s['is_default'] === 1 && $defaultFollowupStatusId === null) {
        $defaultFollowupStatusId = $sid;
    }
}
if ($defaultFollowupStatusId === null && !empty($followupStatuses)) {
    $defaultFollowupStatusId = (int)$followupStatuses[0]['id'];
}

/**
 * Sync inquiries.next_followup_date with earliest pending follow-up.
 */
function syncInquiryNextFollowup(PDO $pdo, int $inquiryId): void {
    $stmt = $pdo->prepare("
        SELECT followup_date
        FROM followups
        WHERE inquiry_id = ? AND status IN ('Scheduled','Rescheduled')
        ORDER BY followup_date ASC, COALESCE(followup_time, '23:59:59') ASC
        LIMIT 1
    ");
    $stmt->execute([$inquiryId]);
    $nextDate = $stmt->fetchColumn() ?: null;
    $up = $pdo->prepare("UPDATE inquiries SET next_followup_date = ? WHERE id = ?");
    $up->execute([$nextDate, $inquiryId]);
}

function getInquiryNotifContext(PDO $pdo, int $inquiryId): ?array {
    $st = $pdo->prepare("
        SELECT
            i.id,
            i.inquiry_no,
            i.assigned_to,
            COALESCE(
                CASE
                    WHEN i.lead_type='Dealer' THEN d.dealer_name
                    WHEN i.lead_type='Architect' THEN a.architect_name
                    WHEN i.lead_type='Customer' THEN c.customer_name
                    ELSE i.basic_customer_name
                END,
                'Direct'
            ) AS lead_name
        FROM inquiries i
        LEFT JOIN dealers d ON i.dealer_id = d.id
        LEFT JOIN architects a ON i.architect_id = a.id
        LEFT JOIN customers c ON i.customer_id = c.id
        WHERE i.id = ?
        LIMIT 1
    ");
    $st->execute([$inquiryId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $returnQ = trim((string)($_POST['return_q'] ?? ''));
    $returnQ = ltrim($returnQ, '?');

    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int)($_POST['id'] ?? 0);
        $inquiryId = (int)($_POST['inquiry_id'] ?? 0);
        $followupDate = trim((string)($_POST['followup_date'] ?? ''));
        $followupTime = trim((string)($_POST['followup_time'] ?? ''));
        $followupType = trim((string)($_POST['followup_type'] ?? 'Call'));
        $remarks = trim((string)($_POST['remarks'] ?? ''));
        $outcome = trim((string)($_POST['outcome'] ?? ''));
        $status = trim((string)($_POST['status'] ?? 'Scheduled'));
        $nextFollowupDate = trim((string)($_POST['next_followup_date'] ?? ''));
        $nextFollowupTime = trim((string)($_POST['next_followup_time'] ?? ''));
        $followupStatusId = (int)($_POST['followup_status_id'] ?? 0);

        if ($id > 0) {
            requirePermission('followups', 'edit');
        } else {
            requirePermission('followups', 'add');
        }

        if ($inquiryId <= 0) {
            setFlash('danger', 'Inquiry is required');
            redirect('pages/followups.php');
        }
        if ($followupDate === '') {
            setFlash('danger', 'Follow-up Date is required');
            redirect('pages/followups.php');
        }
        if (!in_array($status, $workflowStatuses, true)) {
            $status = 'Scheduled';
        }
        if (!in_array($followupType, $followupTypes, true)) {
            $followupType = 'Call';
        }
        if ($followupStatusId <= 0) {
            $followupStatusId = (int)($defaultFollowupStatusId ?? 0);
        }
        if ($followupStatusId > 0 && !isset($followupStatusIds[$followupStatusId])) {
            $followupStatusId = (int)($defaultFollowupStatusId ?? 0);
        }

        $followupTime = ($followupTime !== '') ? $followupTime : null;
        $nextFollowupDate = ($nextFollowupDate !== '') ? $nextFollowupDate : null;
        $nextFollowupTime = ($nextFollowupTime !== '') ? $nextFollowupTime : null;
        $doneBy = ($status === 'Completed') ? (int)($_SESSION['user_id'] ?? 0) : null;

        $actorId = (int)($_SESSION['user_id'] ?? 0);

        if ($id > 0) {
            $old = $pdo->prepare("SELECT inquiry_id, status FROM followups WHERE id=?");
            $old->execute([$id]);
            $oldRow = $old->fetch(PDO::FETCH_ASSOC);
            if (!$oldRow) {
                setFlash('danger', 'Follow-up not found');
                redirect('pages/followups.php');
            }

            $stmt = $pdo->prepare("
                UPDATE followups
                SET inquiry_id=?, followup_date=?, followup_time=?, followup_type=?,
                    remarks=?, outcome=?, followup_status_id=?, status=?,
                    next_followup_date=?, next_followup_time=?, done_by=?
                WHERE id=?
            ");
            $stmt->execute([
                $inquiryId, $followupDate, $followupTime, $followupType,
                sanitize($remarks), sanitize($outcome), $followupStatusId ?: null, $status,
                $nextFollowupDate, $nextFollowupTime, $doneBy, $id
            ]);

            // Log update activity.
            $act = $pdo->prepare("
                INSERT INTO inquiry_activities (inquiry_id, activity_type, old_value, new_value, description, done_by)
                VALUES (?, 'Follow-up', ?, ?, ?, ?)
            ");
            $act->execute([
                $inquiryId,
                (string)$oldRow['status'],
                $status,
                'Follow-up updated',
                (int)($_SESSION['user_id'] ?? 0)
            ]);

            syncInquiryNextFollowup($pdo, (int)$oldRow['inquiry_id']);
            if ((int)$oldRow['inquiry_id'] !== $inquiryId) {
                syncInquiryNextFollowup($pdo, $inquiryId);
            }

            try {
                $ctx = getInquiryNotifContext($pdo, $inquiryId);
                if ($ctx && (int)$ctx['assigned_to'] > 0 && (int)$ctx['assigned_to'] !== $actorId) {
                    $inquiryNo = normalizeInquiryNo((string)$ctx['inquiry_no'], (int)$ctx['id']);
                    $msg = $inquiryNo . ' follow-up updated (' . $status . ') for ' . (string)$ctx['lead_name'];
                    pushNotification(
                        $pdo,
                        (int)$ctx['assigned_to'],
                        'Follow-up Updated',
                        $msg,
                        'Followup Reminder',
                        'followup',
                        $id,
                        BASE_URL . 'pages/followups.php?inquiry_id=' . $inquiryId,
                        $actorId
                    );
                }
            } catch (Throwable $e) {}

            setFlash('success', 'Follow-up updated');
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO followups
                    (inquiry_id, followup_date, followup_time, followup_type,
                     remarks, outcome, followup_status_id, status,
                     next_followup_date, next_followup_time, done_by, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $inquiryId, $followupDate, $followupTime, $followupType,
                sanitize($remarks), sanitize($outcome), $followupStatusId ?: null, $status,
                $nextFollowupDate, $nextFollowupTime, $doneBy, (int)($_SESSION['user_id'] ?? 0)
            ]);

            $act = $pdo->prepare("
                INSERT INTO inquiry_activities (inquiry_id, activity_type, new_value, description, done_by)
                VALUES (?, 'Follow-up', ?, ?, ?)
            ");
            $act->execute([
                $inquiryId,
                $status,
                'Follow-up added',
                (int)($_SESSION['user_id'] ?? 0)
            ]);

            syncInquiryNextFollowup($pdo, $inquiryId);

            try {
                $newFollowupId = (int)$pdo->lastInsertId();
                $ctx = getInquiryNotifContext($pdo, $inquiryId);
                if ($ctx && (int)$ctx['assigned_to'] > 0 && (int)$ctx['assigned_to'] !== $actorId) {
                    $inquiryNo = normalizeInquiryNo((string)$ctx['inquiry_no'], (int)$ctx['id']);
                    $msg = $inquiryNo . ' follow-up scheduled on ' . $followupDate . ' for ' . (string)$ctx['lead_name'];
                    pushNotification(
                        $pdo,
                        (int)$ctx['assigned_to'],
                        'Follow-up Reminder',
                        $msg,
                        'Followup Reminder',
                        'followup',
                        $newFollowupId,
                        BASE_URL . 'pages/followups.php?inquiry_id=' . $inquiryId,
                        $actorId
                    );
                }
            } catch (Throwable $e) {}

            setFlash('success', 'Follow-up added');
        }

        redirect('pages/followups.php' . ($returnQ !== '' ? ('?' . $returnQ) : ''));
    }

    if ($action === 'mark_status' && $canEdit) {
        requirePermission('followups', 'edit');

        $id = (int)($_POST['id'] ?? 0);
        $status = trim((string)($_POST['status'] ?? ''));
        if (!in_array($status, $workflowStatuses, true)) {
            setFlash('danger', 'Invalid status');
            redirect('pages/followups.php');
        }

        $rowStmt = $pdo->prepare("SELECT inquiry_id FROM followups WHERE id=?");
        $rowStmt->execute([$id]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            setFlash('danger', 'Follow-up not found');
            redirect('pages/followups.php');
        }

        $doneBy = ($status === 'Completed') ? (int)($_SESSION['user_id'] ?? 0) : null;
        $up = $pdo->prepare("UPDATE followups SET status=?, done_by=? WHERE id=?");
        $up->execute([$status, $doneBy, $id]);

        syncInquiryNextFollowup($pdo, (int)$row['inquiry_id']);
        try {
            $actorId = (int)($_SESSION['user_id'] ?? 0);
            $ctx = getInquiryNotifContext($pdo, (int)$row['inquiry_id']);
            if ($ctx && (int)$ctx['assigned_to'] > 0 && (int)$ctx['assigned_to'] !== $actorId) {
                $inquiryNo = normalizeInquiryNo((string)$ctx['inquiry_no'], (int)$ctx['id']);
                $msg = $inquiryNo . ' follow-up status changed to ' . $status . ' for ' . (string)$ctx['lead_name'];
                pushNotification(
                    $pdo,
                    (int)$ctx['assigned_to'],
                    'Follow-up Status Updated',
                    $msg,
                    'Followup Reminder',
                    'followup',
                    $id,
                    BASE_URL . 'pages/followups.php?inquiry_id=' . (int)$row['inquiry_id'],
                    $actorId
                );
            }
        } catch (Throwable $e) {}
        setFlash('success', 'Follow-up status updated');
        redirect('pages/followups.php' . ($returnQ !== '' ? ('?' . $returnQ) : ''));
    }
}

foreach (['inquiry_id', 'assigned_to', 'status', 'followup_status_id'] as $filterKey) {
    if (($_GET[$filterKey] ?? null) === 'all') {
        unset($_GET[$filterKey]);
    }
}
$filterInquiryId = (int)($_GET['inquiry_id'] ?? 0);
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterFollowupStatusId = (int)($_GET['followup_status_id'] ?? 0);
$filterFrom = trim((string)($_GET['from'] ?? ''));
$filterTo = trim((string)($_GET['to'] ?? ''));
$filterAssigned = trim((string)($_GET['assigned_to'] ?? ''));

$inqWhere = ["i.is_active = 1"];
$inqParams = [];
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');
$canViewAllFollowups = ($isManager || can('followups', 'view_all'));
$userId    = (int)$_SESSION['user_id'];
$dealerId  = $_SESSION['dealer_id'] ?? null;

if ($roleSlug === 'dealer' && $dealerId) {
    $inqWhere[] = "i.dealer_id = ?";
    $inqParams[] = (int)$dealerId;
} elseif (!$canViewAllFollowups) {
    $inqWhere[] = "(i.assigned_to = ? OR i.created_by = ?)";
    $inqParams[] = $userId;
    $inqParams[] = $userId;
}

$inquiriesSql = "
    SELECT
        i.id,
        i.inquiry_no,
        i.lead_type,
        COALESCE(
            CASE
                WHEN i.lead_type='Dealer' THEN d.dealer_name
                WHEN i.lead_type='Architect' THEN a.architect_name
                WHEN i.lead_type='Customer' THEN c.customer_name
                ELSE i.basic_customer_name
            END,
            'Direct'
        ) AS lead_name
    FROM inquiries i
    LEFT JOIN dealers d ON i.dealer_id = d.id
    LEFT JOIN architects a ON i.architect_id = a.id
    LEFT JOIN customers c ON i.customer_id = c.id
    WHERE " . implode(" AND ", $inqWhere) . "
    ORDER BY i.id DESC
";
$inqStmt = $pdo->prepare($inquiriesSql);
$inqStmt->execute($inqParams);
$inquiries = $inqStmt->fetchAll(PDO::FETCH_ASSOC);

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit) {
    $st = $pdo->prepare("SELECT * FROM followups WHERE id=?");
    $st->execute([$editId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

$returnQueryParams = $_GET;
unset($returnQueryParams['edit']);
$returnQuery = http_build_query($returnQueryParams);

$where = ["i.is_active = 1"];
$params = [];
if ($roleSlug === 'dealer' && $dealerId) {
    $where[] = "i.dealer_id = ?";
    $params[] = (int)$dealerId;
} elseif (!$canViewAllFollowups) {
    $where[] = "(i.assigned_to = ? OR f.created_by = ?)";
    $params[] = $userId;
    $params[] = $userId;
}

$assigneeStmt = $pdo->prepare("
    SELECT DISTINCT u.id, u.name
    FROM followups f
    JOIN inquiries i ON i.id = f.inquiry_id
    LEFT JOIN users u ON u.id = i.assigned_to
    WHERE " . implode(" AND ", $where) . "
    ORDER BY u.name
");
$assigneeStmt->execute($params);
$assignees = [];
$hasUnassigned = false;
foreach ($assigneeStmt->fetchAll(PDO::FETCH_ASSOC) as $assignee) {
    if (empty($assignee['id'])) {
        $hasUnassigned = true;
        continue;
    }
    $assignees[] = $assignee;
}

if ($canViewAllFollowups) {
    if ($filterAssigned === 'unassigned') {
        $where[] = "(i.assigned_to IS NULL OR i.assigned_to = 0 OR NOT EXISTS (SELECT 1 FROM users ua WHERE ua.id = i.assigned_to))";
    } elseif ((int)$filterAssigned > 0) {
        $where[] = "i.assigned_to = ?";
        $params[] = (int)$filterAssigned;
    }
}
if ($filterInquiryId > 0) {
    $where[] = "f.inquiry_id = ?";
    $params[] = $filterInquiryId;
}
if ($filterStatus !== '' && in_array($filterStatus, $workflowStatuses, true)) {
    $where[] = "f.status = ?";
    $params[] = $filterStatus;
}
if ($filterFollowupStatusId > 0) {
    $where[] = "f.followup_status_id = ?";
    $params[] = $filterFollowupStatusId;
}
if ($filterFrom !== '') {
    $where[] = "f.followup_date >= ?";
    $params[] = $filterFrom;
}
if ($filterTo !== '') {
    $where[] = "f.followup_date <= ?";
    $params[] = $filterTo;
}

$sql = "
    SELECT
        f.*,
        i.inquiry_no,
        i.lead_type,
        i.client_name,
        COALESCE(
            CASE
                WHEN i.lead_type='Dealer' THEN d.dealer_name
                WHEN i.lead_type='Architect' THEN a.architect_name
                WHEN i.lead_type='Customer' THEN c.customer_name
                ELSE i.basic_customer_name
            END,
            'Direct'
        ) AS lead_name,
        fs.status_name AS followup_status_name,
        fs.color1 AS followup_status_color1,
        fs.color2 AS followup_status_color2,
        fs.text_color AS followup_status_text_color,
        done.name AS done_by_name,
        cre.name AS created_by_name,
        asg.name AS assigned_name
    FROM followups f
    JOIN inquiries i ON i.id = f.inquiry_id
    LEFT JOIN dealers d ON i.dealer_id = d.id
    LEFT JOIN architects a ON i.architect_id = a.id
    LEFT JOIN customers c ON i.customer_id = c.id
    LEFT JOIN inquiry_statuses fs ON fs.id = f.followup_status_id
    LEFT JOIN users done ON done.id = f.done_by
    LEFT JOIN users cre ON cre.id = f.created_by
    LEFT JOIN users asg ON asg.id = i.assigned_to
";
if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY f.followup_date DESC, COALESCE(f.followup_time, '00:00:00') DESC, f.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h5 class="mb-0">Follow-ups</h5>
        <div class="d-flex gap-2 flex-wrap">
            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/inquiries.php">All Inquiries</a>
            <?php if (can('followup_statuses','view')): ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/followup_statuses.php">Manage Follow-up Statuses</a>
            <?php endif; ?>
        </div>
    </div>

    <style>
        .fu-filter-form {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 0.5rem;
            align-items: end;
        }
        .fu-filter-form > div { min-width: 0; }
        .fu-filter-form .lms-label { white-space: nowrap; }
        .fu-filter-actions { grid-column: 1 / -1; display: flex; gap: 0.5rem; }
        .fu-filter-actions .btn { white-space: nowrap; }
        body > .select2-container--bootstrap-5 {
            width: auto !important;
            min-width: 220px;
            max-width: min(420px, calc(100vw - 24px));
        }
        .fu-filter-form .select2-container--bootstrap-5 .select2-selection--single,
        .fu-edit-form .select2-container--bootstrap-5 .select2-selection--single {
            min-height: 42px !important;
            height: 42px !important;
            border-radius: var(--radius-sm);
        }
        .fu-filter-form .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered,
        .fu-edit-form .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered {
            display: block !important;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .fu-filter-form .select2-selection__placeholder { color: var(--text-primary) !important; }
        .fu-filter-form .lms-control,
        .fu-edit-form input.lms-control { height: 42px; }
        .fu-filter-actions .btn { height: 42px; display: inline-flex; align-items: center; }
        @media (max-width: 575.98px) {
            .fu-filter-form { grid-template-columns: minmax(0, 1fr); }
        }
        @media (min-width: 1200px) {
            .fu-filter-form {
                grid-template-columns: <?= $canViewAllFollowups
                    ? 'minmax(0, 1.3fr) minmax(0, 1.15fr) minmax(0, 1fr) minmax(0, 1.1fr) minmax(0, 1fr) minmax(0, 1fr) auto'
                    : 'minmax(0, 1.3fr) minmax(0, 1fr) minmax(0, 1.1fr) minmax(0, 1fr) minmax(0, 1fr) auto' ?>;
            }
            .fu-filter-actions { grid-column: auto; }
            .fu-filter-form .lms-control {
                padding-left: 0.6rem;
                font-size: 0.8rem;
                height: 42px;
            }
            .fu-filter-form select.lms-control { padding-right: 1.4rem; background-position: right 0.45rem center; }
            .fu-filter-form .select2-container--bootstrap-5 .select2-selection--single {
                padding: 0 1.6rem 0 0.6rem !important;
                font-size: 0.8rem;
                background-position: right 0.45rem center;
            }
            .fu-filter-form input.lms-control { padding-right: 0.4rem; }
            .fu-filter-actions .btn { height: 42px; display: inline-flex; align-items: center; padding: 0 0.75rem; font-size: 0.8rem; }
        }
    </style>
    <div class="card p-3 mb-3">
        <form method="get" class="fu-filter-form">
            <div>
                <label class="lms-label">Inquiry</label>
                <select class="lms-control js-select2" name="inquiry_id" data-placeholder="All Inquiries" data-allow-clear="off">
                    <option value="all">All Inquiries</option>
                    <?php foreach ($inquiries as $inq): ?>
                        <option value="<?= (int)$inq['id'] ?>" <?= $filterInquiryId === (int)$inq['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($inq['inquiry_no'] . ' - ' . $inq['lead_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($canViewAllFollowups): ?>
            <div>
                <label class="lms-label">Assigned To</label>
                <select class="lms-control js-select2" name="assigned_to" data-placeholder="All Staff" data-allow-clear="off">
                    <option value="all">All Staff</option>
                    <?php foreach ($assignees as $assignee): ?>
                        <option value="<?= (int)$assignee['id'] ?>" <?= (int)$filterAssigned === (int)$assignee['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string)$assignee['name']) ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if ($hasUnassigned || $filterAssigned === 'unassigned'): ?>
                        <option value="unassigned" <?= $filterAssigned === 'unassigned' ? 'selected' : '' ?>>Unassigned</option>
                    <?php endif; ?>
                </select>
            </div>
            <?php endif; ?>
            <div>
                <label class="lms-label">Workflow Status</label>
                <select class="lms-control js-select2" name="status" data-placeholder="All" data-allow-clear="off" data-search="off">
                    <option value="all">All</option>
                    <?php foreach ($workflowStatuses as $st): ?>
                        <option value="<?= $st ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="lms-label">Follow-up Status</label>
                <select class="lms-control js-select2" name="followup_status_id" data-placeholder="All" data-allow-clear="off">
                    <option value="all">All</option>
                    <?php foreach ($followupStatuses as $fs): ?>
                        <option value="<?= (int)$fs['id'] ?>" <?= $filterFollowupStatusId === (int)$fs['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($fs['status_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="lms-label">From Date</label>
                <input class="lms-control" type="date" name="from" value="<?= htmlspecialchars($filterFrom) ?>">
            </div>
            <div>
                <label class="lms-label">To Date</label>
                <input class="lms-control" type="date" name="to" value="<?= htmlspecialchars($filterTo) ?>">
            </div>
            <div class="fu-filter-actions">
                <button class="btn btn-danger" type="submit">Apply Filters</button>
                <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/followups.php">Reset</a>
            </div>
        </form>
    </div>

    <?php $showFollowupForm = ($editRow || $canAdd); ?>
    <div class="row g-3">
        <?php if ($showFollowupForm): ?>
        <div class="<?= $isManager ? 'col-12 order-2' : 'col-lg-4' ?>">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Follow-up' : 'Add Follow-up' ?></h6>
                <form method="post" class="fu-edit-form">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= (int)($editRow['id'] ?? 0) ?>">
                    <input type="hidden" name="return_q" value="<?= htmlspecialchars($returnQuery) ?>">

                    <div class="mb-2">
                        <label class="lms-label">Inquiry <span class="required">*</span></label>
                        <select class="lms-control js-select2" name="inquiry_id" required data-placeholder="Select Inquiry">
                            <option value="">Select Inquiry</option>
                            <?php foreach ($inquiries as $inq): ?>
                                <?php
                                $selectedInquiry = (int)($editRow['inquiry_id'] ?? $filterInquiryId);
                                ?>
                                <option value="<?= (int)$inq['id'] ?>" <?= $selectedInquiry === (int)$inq['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($inq['inquiry_no'] . ' - ' . $inq['lead_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2">
                        <div class="col-6">
                            <label class="lms-label">Date <span class="required">*</span></label>
                            <input class="lms-control" type="date" name="followup_date" required value="<?= htmlspecialchars($editRow['followup_date'] ?? date('Y-m-d')) ?>">
                        </div>
                        <div class="col-6">
                            <label class="lms-label">Time</label>
                            <input class="lms-control" type="time" name="followup_time" value="<?= htmlspecialchars((string)($editRow['followup_time'] ?? '')) ?>">
                        </div>
                    </div>

                    <div class="row g-2 mt-1">
                        <div class="col-6">
                            <label class="lms-label">Type</label>
                            <select class="lms-control js-select2" name="followup_type" data-placeholder="Select Type" data-allow-clear="off" data-search="off">
                                <?php foreach ($followupTypes as $tp): ?>
                                    <option value="<?= $tp ?>" <?= (($editRow['followup_type'] ?? 'Call') === $tp) ? 'selected' : '' ?>><?= $tp ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="lms-label">Workflow Status</label>
                            <select class="lms-control js-select2" name="status" data-placeholder="Select Status" data-allow-clear="off" data-search="off">
                                <?php foreach ($workflowStatuses as $st): ?>
                                    <option value="<?= $st ?>" <?= (($editRow['status'] ?? 'Scheduled') === $st) ? 'selected' : '' ?>><?= $st ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-2 mt-2">
                        <label class="lms-label">Follow-up Status</label>
                        <select class="lms-control js-select2" name="followup_status_id" data-placeholder="Select Status">
                            <option value="">Select Status</option>
                            <?php foreach ($followupStatuses as $fs): ?>
                                <?php
                                $selectedFollowupStatus = (int)($editRow['followup_status_id'] ?? $defaultFollowupStatusId);
                                ?>
                                <option value="<?= (int)$fs['id'] ?>" <?= $selectedFollowupStatus === (int)$fs['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($fs['status_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-2">
                        <label class="lms-label">Remarks</label>
                        <textarea class="lms-control" name="remarks" rows="3"><?= htmlspecialchars((string)($editRow['remarks'] ?? '')) ?></textarea>
                    </div>
                    <div class="mb-2">
                        <label class="lms-label">Outcome</label>
                        <textarea class="lms-control" name="outcome" rows="2"><?= htmlspecialchars((string)($editRow['outcome'] ?? '')) ?></textarea>
                    </div>

                    <div class="row g-2">
                        <div class="col-6">
                            <label class="lms-label">Next Follow-up Date</label>
                            <input class="lms-control" type="date" name="next_followup_date" value="<?= htmlspecialchars((string)($editRow['next_followup_date'] ?? '')) ?>">
                        </div>
                        <div class="col-6">
                            <label class="lms-label">Next Follow-up Time</label>
                            <input class="lms-control" type="time" name="next_followup_time" value="<?= htmlspecialchars((string)($editRow['next_followup_time'] ?? '')) ?>">
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-danger" type="submit"><?= $editRow ? 'Update' : 'Create' ?></button>
                        <?php if ($editRow): ?>
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/followups.php<?= $returnQuery !== '' ? ('?' . htmlspecialchars($returnQuery)) : '' ?>">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <div class="<?= ($isManager || !$showFollowupForm) ? 'col-12 order-1' : 'col-lg-8' ?>">
            <div class="card p-3">
                <h6 class="mb-3">Follow-up List</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:60px;">#</th>
                                <th>Inquiry</th>
                                <th style="width:160px;">Client Name</th>
                                <?php if ($canViewAllFollowups): ?>
                                    <th style="width:130px;">Assigned To</th>
                                <?php endif; ?>
                                <th style="width:150px;">Follow-up</th>
                                <th style="width:100px;">Type</th>
                                <th style="width:110px;">Workflow</th>
                                <th style="width:130px;">Status</th>
                                <th>Remarks</th>
                                <th style="width:110px;">Next Date</th>
                                <th style="width:150px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <?php
                            $wfBadge = 'bg-secondary';
                            if ($r['status'] === 'Scheduled' || $r['status'] === 'Rescheduled') $wfBadge = 'bg-warning text-dark';
                            if ($r['status'] === 'Completed') $wfBadge = 'bg-success';
                            if ($r['status'] === 'Cancelled') $wfBadge = 'bg-danger';
                            ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($r['inquiry_no']) ?></div>
                                </td>
                                <td><?= htmlspecialchars(trim((string)($r['client_name'] ?? '')) !== '' ? trim((string)$r['client_name']) : ((string)($r['lead_name'] ?: '-'))) ?></td>
                                <?php if ($canViewAllFollowups): ?>
                                    <td><?= htmlspecialchars((string)($r['assigned_name'] ?: '-')) ?></td>
                                <?php endif; ?>
                                <td>
                                    <div><?= date('d M Y', strtotime($r['followup_date'])) ?></div>
                                    <div class="text-muted" style="font-size:0.75rem;"><?= $r['followup_time'] ? date('h:i A', strtotime((string)$r['followup_time'])) : '-' ?></div>
                                </td>
                                <td><?= htmlspecialchars((string)$r['followup_type']) ?></td>
                                <td><span class="badge <?= $wfBadge ?>"><?= htmlspecialchars((string)$r['status']) ?></span></td>
                                <td>
                                    <?php if (!empty($r['followup_status_name'])): ?>
                                        <span class="badge" style="background:linear-gradient(135deg,<?= htmlspecialchars((string)$r['followup_status_color1']) ?>,<?= htmlspecialchars((string)$r['followup_status_color2']) ?>);color:<?= htmlspecialchars((string)$r['followup_status_text_color']) ?>;">
                                            <?= htmlspecialchars((string)$r['followup_status_name']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td style="max-width:220px;">
                                    <div class="text-truncate" title="<?= htmlspecialchars((string)$r['remarks']) ?>"><?= htmlspecialchars((string)($r['remarks'] ?: '-')) ?></div>
                                    <?php if (!empty($r['outcome'])): ?>
                                        <div class="text-muted text-truncate" style="font-size:0.75rem;" title="<?= htmlspecialchars((string)$r['outcome']) ?>">Outcome: <?= htmlspecialchars((string)$r['outcome']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= !empty($r['next_followup_date']) ? date('d M Y', strtotime((string)$r['next_followup_date'])) : '-' ?></td>
                                <td class="d-flex gap-2 flex-wrap">
                                    <?php if ($canEdit): ?>
                                        <a class="btn btn-sm btn-outline-primary" href="<?= BASE_URL ?>pages/followups.php?<?= http_build_query(array_merge($_GET, ['edit' => (int)$r['id']])) ?>">Edit</a>
                                        <?php if ($r['status'] !== 'Completed'): ?>
                                            <form method="post">
                                                <input type="hidden" name="action" value="mark_status">
                                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                                <input type="hidden" name="status" value="Completed">
                                                <input type="hidden" name="return_q" value="<?= htmlspecialchars($returnQuery) ?>">
                                                <button class="btn btn-sm btn-outline-success" type="submit">Complete</button>
                                            </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">No actions</span>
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
