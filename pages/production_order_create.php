<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();
ensureProductionPermissions($pdo);
ensureProductionOrdersSchema($pdo);
ensureProductionOrderRemarksSchema($pdo);

if (!empty($_SESSION['user_id'])) {
    loadUserPermissions($pdo, (int) $_SESSION['user_id']);
}

$isAdminRole = in_array((string) ($_SESSION['role_slug'] ?? ''), ['super_admin', 'admin'], true);
if (!$isAdminRole) {
    setFlash('danger', 'Access denied. Only admin can access this page.');
    redirect('pages/production.php');
}

$pageTitle = 'Create Production Order';
$activeNav = 'production';
$editId = (int) ($_GET['id'] ?? 0);
$inquiryId = (int) ($_GET['inquiry_id'] ?? 0);
$editRow = null;
$inquiryRow = null;
$leadNameAuto = '';
$isWonMode = false;

if ($editId > 0) {
    requirePermission('production', 'edit');
} else {
    requirePermission('production', 'add');
}

// Ensure coating shades table exists for dropdown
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

if ($editId > 0) {
    $st = $pdo->prepare("SELECT * FROM production_orders WHERE id = ? LIMIT 1");
    $st->execute([$editId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$editRow) {
        setFlash('danger', 'Production order not found.');
        redirect('pages/production.php');
    }
    $inquiryId = (int) ($editRow['inquiry_id'] ?? 0);
    $pageTitle = 'Edit Production Order';
}

if ($inquiryId > 0) {
    $existingId = getProductionOrderIdByInquiry($pdo, $inquiryId);
    if ($existingId && (!$editRow || (int) $editRow['id'] !== $existingId)) {
        setFlash('info', 'Production order already exists for this inquiry.');
        redirect('pages/production_order_create.php?id=' . $existingId);
    }

    $st = $pdo->prepare("SELECT * FROM inquiries WHERE id = ? AND is_active = 1 LIMIT 1");
    $st->execute([$inquiryId]);
    $inquiryRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$inquiryRow) {
        setFlash('danger', 'Inquiry not found.');
        redirect('pages/production.php');
    }
    if (($inquiryRow['status'] ?? '') !== 'Won' && !$editRow) {
        setFlash('danger', 'Only Won inquiries can create a production order.');
        redirect('pages/inquiries.php?status=Won');
    }
    $isWonMode = true;
    // Lead Person / Dealer = inquiry assigned user
    $stLead = $pdo->prepare("
        SELECT COALESCE(NULLIF(TRIM(u.name), ''), NULLIF(TRIM(u.username), ''), '')
        FROM inquiries i
        LEFT JOIN users u ON u.id = i.assigned_to
        WHERE i.id = ?
        LIMIT 1
    ");
    $stLead->execute([$inquiryId]);
    $leadNameAuto = trim((string) ($stLead->fetchColumn() ?: ''));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $projectName = trim((string) ($_POST['project_name'] ?? ''));
        $projectNo = trim((string) ($_POST['project_no'] ?? ''));
        $siteTypeId = (int) ($_POST['site_type_id'] ?? 0);
        $orderNo = trim((string) ($_POST['order_no'] ?? ''));
        $orderType = trim((string) ($_POST['order_type'] ?? ''));
        $allowedOrderTypes = ['Project', 'Retail'];
        if ($orderType !== '' && !in_array($orderType, $allowedOrderTypes, true)) {
            throw new Exception('Invalid Order Type.');
        }
        if ($orderNo !== '' && strlen($orderNo) > 80) {
            throw new Exception('Order No. cannot exceed 80 characters.');
        }
        $saveIdEarly = (int) ($_POST['id'] ?? 0);
        // New orders: always assign last Order No. + 1
        if ($saveIdEarly <= 0) {
            $orderNo = nextProductionOrderNo($pdo);
        }
        $orderNoDb = $orderNo === '' ? null : $orderNo;
        $orderTypeDb = $orderType === '' ? null : $orderType;
        $totalWindowQty = (int) ($_POST['total_window_qty'] ?? 0);
        $coatingShadeId = (int) ($_POST['coating_shade_id'] ?? 0) ?: null;
        $startDate = trim((string) ($_POST['start_date'] ?? ''));
        $dispatchDate = trim((string) ($_POST['dispatch_date'] ?? ''));
        $status = $_POST['status'] ?? 'Pending';
        if (!in_array($status, ['Pending', 'Completed'], true)) {
            $status = 'Pending';
        }
        if ($siteTypeId <= 0) {
            throw new Exception('Please select Site Type.');
        }
        $stChk = $pdo->prepare("SELECT id FROM site_types WHERE id = ? AND is_active = 1 LIMIT 1");
        $stChk->execute([$siteTypeId]);
        if (!(int) $stChk->fetchColumn()) {
            throw new Exception('Invalid Site Type.');
        }
        $postInquiryId = (int) ($_POST['inquiry_id'] ?? 0) ?: null;
        $customerId = (int) ($_POST['customer_id'] ?? 0) ?: null;
        $leadName = trim((string) ($_POST['lead_name'] ?? ''));
        $saveId = (int) ($_POST['id'] ?? 0);

        if ($projectName === '' || $projectNo === '') {
            throw new Exception('Project Name and Project No. are required.');
        }
        if ($totalWindowQty <= 0) {
            throw new Exception('Total Window Qty must be greater than 0.');
        }
        if (!$coatingShadeId) {
            throw new Exception('Please select Coating Shade.');
        }
        if ($startDate === '') {
            throw new Exception('Start Date is required.');
        }
        if ($dispatchDate === '') {
            throw new Exception('Dispatch Date is required.');
        }
        if (strtotime($dispatchDate) < strtotime($startDate)) {
            throw new Exception('Dispatch Date cannot be before Start Date.');
        }

        $shadeCheck = $pdo->prepare("SELECT id FROM coating_shades WHERE id = ? AND is_active = 1");
        $shadeCheck->execute([$coatingShadeId]);
        if (!$shadeCheck->fetchColumn()) {
            throw new Exception('Invalid Coating Shade.');
        }

        if ($postInquiryId) {
            $st = $pdo->prepare("SELECT id, status, customer_id, assigned_to FROM inquiries WHERE id = ? AND is_active = 1");
            $st->execute([$postInquiryId]);
            $inq = $st->fetch(PDO::FETCH_ASSOC);
            if (!$inq) {
                throw new Exception('Invalid inquiry.');
            }
            if ($inq['status'] !== 'Won' && $saveId <= 0) {
                throw new Exception('Inquiry must be Won.');
            }
            // Lead Person / Dealer = assigned person on inquiry
            $assignedId = (int) ($inq['assigned_to'] ?? 0);
            $leadName = '';
            if ($assignedId > 0) {
                $stU = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(name), ''), NULLIF(TRIM(username), ''), '') FROM users WHERE id = ? LIMIT 1");
                $stU->execute([$assignedId]);
                $leadName = trim((string) ($stU->fetchColumn() ?: ''));
            }
            if (!$customerId && !empty($inq['customer_id'])) {
                $customerId = (int) $inq['customer_id'];
            }
            // Project Name = customer name; Project No = customer code
            if ($customerId) {
                $cst = $pdo->prepare("SELECT customer_name, customer_code FROM customers WHERE id = ? LIMIT 1");
                $cst->execute([$customerId]);
                $custRow = $cst->fetch(PDO::FETCH_ASSOC) ?: [];
                $custName = trim((string) ($custRow['customer_name'] ?? ''));
                $custCode = trim((string) ($custRow['customer_code'] ?? ''));
                if ($custName !== '') {
                    $projectName = $custName;
                }
                if ($custCode !== '') {
                    $projectNo = $custCode;
                }
            }
        } else {
            if (!$customerId) {
                throw new Exception('Please select a customer.');
            }
            $cst = $pdo->prepare("SELECT customer_name, customer_code FROM customers WHERE id = ? LIMIT 1");
            $cst->execute([$customerId]);
            $custRow = $cst->fetch(PDO::FETCH_ASSOC) ?: [];
            $custName = trim((string) ($custRow['customer_name'] ?? ''));
            $custCode = trim((string) ($custRow['customer_code'] ?? ''));
            if ($custName === '') {
                throw new Exception('Selected customer not found.');
            }
            $leadName = $custName;
            $projectName = $custName; // Project Name = customer name
            if ($custCode !== '') {
                $projectNo = $custCode; // Project No = customer code
            }
        }

        $canSiteClearance = canManageSiteClearance($pdo);
        $siteClearance = $canSiteClearance
            ? (!empty($_POST['site_clearance']) ? 1 : 0)
            : null;
        $orderRemark = trim((string) ($_POST['remark'] ?? ''));
        if (strlen($orderRemark) > 2000) {
            throw new Exception('Remark cannot exceed 2000 characters.');
        }
        $orderRemarkDb = $orderRemark === '' ? null : $orderRemark;
        $createdBy = (int) ($_SESSION['user_id'] ?? 0) ?: null;

        if ($saveId > 0) {
            if ($siteClearance !== null) {
                if ($orderRemarkDb !== null) {
                    $stmt = $pdo->prepare("
                        UPDATE production_orders
                        SET project_no = ?, project_name = ?, site_type_id = ?, order_no = ?, order_type = ?, total_window_qty = ?, inquiry_id = ?, customer_id = ?,
                            lead_name = ?, coating_shade_id = ?, start_date = ?, dispatch_date = ?, status = ?, site_clearance = ?, remark = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $projectNo,
                        $projectName,
                        $siteTypeId,
                        $orderNoDb,
                        $orderTypeDb,
                        $totalWindowQty,
                        $postInquiryId,
                        $customerId,
                        $leadName,
                        $coatingShadeId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $siteClearance,
                        $orderRemarkDb,
                        $saveId
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE production_orders
                        SET project_no = ?, project_name = ?, site_type_id = ?, order_no = ?, order_type = ?, total_window_qty = ?, inquiry_id = ?, customer_id = ?,
                            lead_name = ?, coating_shade_id = ?, start_date = ?, dispatch_date = ?, status = ?, site_clearance = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $projectNo,
                        $projectName,
                        $siteTypeId,
                        $orderNoDb,
                        $orderTypeDb,
                        $totalWindowQty,
                        $postInquiryId,
                        $customerId,
                        $leadName,
                        $coatingShadeId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $siteClearance,
                        $saveId
                    ]);
                }
            } else {
                if ($orderRemarkDb !== null) {
                    $stmt = $pdo->prepare("
                        UPDATE production_orders
                        SET project_no = ?, project_name = ?, site_type_id = ?, order_no = ?, order_type = ?, total_window_qty = ?, inquiry_id = ?, customer_id = ?,
                            lead_name = ?, coating_shade_id = ?, start_date = ?, dispatch_date = ?, status = ?, remark = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $projectNo,
                        $projectName,
                        $siteTypeId,
                        $orderNoDb,
                        $orderTypeDb,
                        $totalWindowQty,
                        $postInquiryId,
                        $customerId,
                        $leadName,
                        $coatingShadeId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $orderRemarkDb,
                        $saveId
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE production_orders
                        SET project_no = ?, project_name = ?, site_type_id = ?, order_no = ?, order_type = ?, total_window_qty = ?, inquiry_id = ?, customer_id = ?,
                            lead_name = ?, coating_shade_id = ?, start_date = ?, dispatch_date = ?, status = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $projectNo,
                        $projectName,
                        $siteTypeId,
                        $orderNoDb,
                        $orderTypeDb,
                        $totalWindowQty,
                        $postInquiryId,
                        $customerId,
                        $leadName,
                        $coatingShadeId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $saveId
                    ]);
                }
            }
            if ($orderRemarkDb !== null) {
                $pdo->prepare("INSERT INTO production_order_remarks (production_order_id, remark, created_by) VALUES (?, ?, ?)")
                    ->execute([$saveId, $orderRemarkDb, $createdBy]);
            }
            setFlash('success', 'Production order updated.');
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO production_orders
                    (project_no, project_name, site_type_id, order_no, order_type, total_window_qty, inquiry_id, customer_id, lead_name,
                     coating_shade_id, start_date, dispatch_date, status, site_clearance, remark, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $projectNo,
                $projectName,
                $siteTypeId,
                $orderNoDb,
                $orderTypeDb,
                $totalWindowQty,
                $postInquiryId,
                $customerId,
                $leadName,
                $coatingShadeId,
                $startDate,
                $dispatchDate,
                $status,
                $siteClearance !== null ? $siteClearance : 0,
                $orderRemarkDb,
                $createdBy
            ]);
            $newOrderId = (int) $pdo->lastInsertId();
            if ($newOrderId > 0 && $orderRemarkDb !== null) {
                $pdo->prepare("INSERT INTO production_order_remarks (production_order_id, remark, created_by) VALUES (?, ?, ?)")
                    ->execute([$newOrderId, $orderRemarkDb, $createdBy]);
            }
            // Notify only the lead person (inquiry assigned_to) — not other sales
            if ($newOrderId > 0) {
                $leadUserId = 0;
                if ($postInquiryId) {
                    $stLeadN = $pdo->prepare("SELECT assigned_to FROM inquiries WHERE id = ? LIMIT 1");
                    $stLeadN->execute([(int) $postInquiryId]);
                    $leadUserId = (int) ($stLeadN->fetchColumn() ?: 0);
                }
                if ($leadUserId > 0 && $leadUserId !== (int) $createdBy) {
                    try {
                        pushNotification(
                            $pdo,
                            $leadUserId,
                            'Production Order Created',
                            'Your project ' . $projectNo . ' (' . $projectName . ') is now in production. Please complete Informing to take Measurements when ready.',
                            'System',
                            'production',
                            $newOrderId,
                            defined('BASE_URL') ? (BASE_URL . 'pages/production.php?q=' . rawurlencode($projectNo)) : '/pages/production.php',
                            $createdBy
                        );
                    } catch (Throwable $eNotif) {
                    }
                }
            }
            setFlash('success', 'Production order created.');
        }
        redirect('pages/production.php');
    } catch (Throwable $e) {
        if (dbIsDuplicateKey($e)) {
            setFlash('danger', 'Project No. already exists, or this inquiry already has a production order.');
        } else {
            setFlash('danger', 'Error: ' . $e->getMessage());
        }
        $qs = $saveId > 0 ? ('?id=' . $saveId) : ($postInquiryId ? ('?inquiry_id=' . $postInquiryId) : '');
        redirect('pages/production_order_create.php' . $qs);
    }
}

$customers = $pdo->query("SELECT id, customer_name, customer_code FROM customers WHERE is_active = 1 ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
$coatingShades = $pdo->query("SELECT id, shade_name FROM coating_shades WHERE is_active = 1 ORDER BY shade_name")->fetchAll(PDO::FETCH_ASSOC);
$siteTypes = $pdo->query("SELECT id, site_type_name FROM site_types WHERE is_active = 1 ORDER BY site_type_name")->fetchAll(PDO::FETCH_ASSOC);

$defaultProjectNo = $editRow['project_no'] ?? '';
$formCustomerId = (int) ($editRow['customer_id'] ?? ($inquiryRow['customer_id'] ?? 0));
// Prefer assigned person; fall back to saved lead_name on edit
$formLeadName = $leadNameAuto !== '' ? $leadNameAuto : (string) ($editRow['lead_name'] ?? '');
// Project Name = customer name; Project No = customer code
$customerNameForProject = '';
$customerCodeForProject = '';
if ($formCustomerId > 0) {
    $cstPn = $pdo->prepare("SELECT customer_name, customer_code FROM customers WHERE id = ? LIMIT 1");
    $cstPn->execute([$formCustomerId]);
    $custPnRow = $cstPn->fetch(PDO::FETCH_ASSOC) ?: [];
    $customerNameForProject = trim((string) ($custPnRow['customer_name'] ?? ''));
    $customerCodeForProject = trim((string) ($custPnRow['customer_code'] ?? ''));
}
$formProjectName = $editRow['project_name'] ?? '';
if ($formProjectName === '' && $customerNameForProject !== '') {
    $formProjectName = $customerNameForProject;
}
if ($defaultProjectNo === '' && $customerCodeForProject !== '') {
    $defaultProjectNo = $customerCodeForProject;
}
$formQty = (int) ($editRow['total_window_qty'] ?? 0);
$formStatus = $editRow['status'] ?? 'Pending';
if ($formStatus === 'In Production') {
    $formStatus = 'Pending';
}
$formInquiryId = (int) ($editRow['inquiry_id'] ?? $inquiryId);
$formShadeId = (int) ($editRow['coating_shade_id'] ?? 0);
$formStartDate = $editRow['start_date'] ?? '';
$formDispatchDate = $editRow['dispatch_date'] ?? '';
$formSiteClearance = (int) ($editRow['site_clearance'] ?? 0) === 1;
$formRemark = ''; // always add new; history shows on production page
$canSiteClearance = canManageSiteClearance($pdo);
$formSiteTypeId = (int) ($editRow['site_type_id'] ?? ($inquiryRow['site_type_id'] ?? 0));
$formOrderNo = trim((string) ($editRow['order_no'] ?? ''));
if ($editId <= 0 && $formOrderNo === '') {
    $formOrderNo = nextProductionOrderNo($pdo);
}
$formOrderType = trim((string) ($editRow['order_type'] ?? ''));
$orderTypeOptions = ['Project', 'Retail'];

include dirname(__DIR__) . '/includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h4 class="mb-1 text-primary-dark fw-bold"><?= htmlspecialchars($pageTitle) ?></h4>
                <?php if ($isWonMode && $inquiryRow): ?>
                    <p class="text-muted mb-0 small">
                        From Won inquiry
                        <strong><?= htmlspecialchars(normalizeInquiryNo((string) $inquiryRow['inquiry_no'], (int) $inquiryRow['id'])) ?></strong>
                    </p>
                <?php endif; ?>
            </div>
            <a href="<?= BASE_URL ?>pages/production.php" class="btn btn-secondary">Back to List</a>
        </div>

        <form method="POST" class="card border-0 shadow-sm">
            <div class="card-body">
                <?php if ($editId): ?>
                    <input type="hidden" name="id" value="<?= $editId ?>">
                <?php endif; ?>
                <?php if ($isWonMode): ?>
                    <input type="hidden" name="inquiry_id" value="<?= (int) $formInquiryId ?>">
                <?php endif; ?>

                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label text-muted small fw-bold">Order No.</label>
                        <input type="text" name="order_no" class="form-control" maxlength="80"
                               value="<?= htmlspecialchars($formOrderNo) ?>"
                               placeholder="Auto"
                               <?= $editId <= 0 ? 'readonly' : '' ?>
                               title="<?= $editId <= 0 ? 'Auto: last Order No. + 1' : 'Order No.' ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label text-muted small fw-bold">Order Type</label>
                        <select name="order_type" class="form-select js-select2" data-placeholder="Select Order Type">
                            <option value="">Select Order Type</option>
                            <?php foreach ($orderTypeOptions as $ot): ?>
                                <option value="<?= htmlspecialchars($ot) ?>" <?= $formOrderType === $ot ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ot) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-bold">Site Type <span class="text-danger">*</span></label>
                        <select name="site_type_id" class="form-select js-select2" required data-placeholder="Select Site Type">
                            <option value="">Select Site Type</option>
                            <?php foreach ($siteTypes as $st): ?>
                                <option value="<?= (int) $st['id'] ?>" <?= $formSiteTypeId === (int) $st['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($st['site_type_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-12">
                        <label class="form-label text-muted small fw-bold">Project Name <span class="text-danger">*</span></label>
                        <input type="text" name="project_name" id="project_name" class="form-control" required
                               value="<?= htmlspecialchars($formProjectName) ?>"
                               placeholder="Customer name (as project name)">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-bold">Project No. <span class="text-danger">*</span></label>
                        <input type="text" name="project_no" id="project_no" class="form-control" required
                               value="<?= htmlspecialchars($defaultProjectNo) ?>"
                               placeholder="Customer code (as project no)">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-bold">Total Window Qty <span class="text-danger">*</span></label>
                        <input type="number" name="total_window_qty" class="form-control" required min="1"
                               value="<?= $formQty > 0 ? $formQty : '' ?>"
                               placeholder="Enter total window quantity">
                    </div>

                    <?php if ($isWonMode): ?>
                        <div class="col-md-6">
                            <label class="form-label text-muted small fw-bold">Lead Person / Dealer</label>
                            <input type="text" class="form-control bg-light" readonly
                                   value="<?= htmlspecialchars($formLeadName !== '' ? $formLeadName : $leadNameAuto) ?>">
                        </div>
                    <?php else: ?>
                        <div class="col-md-6">
                            <label class="form-label text-muted small fw-bold">Customer <span class="text-danger">*</span></label>
                            <select name="customer_id" id="customer_id" class="form-select js-select2" data-placeholder="Select Customer" required>
                                <option value="">Select Customer</option>
                                <?php foreach ($customers as $c): ?>
                                    <option value="<?= (int) $c['id'] ?>"
                                            data-code="<?= htmlspecialchars((string) ($c['customer_code'] ?? ''), ENT_QUOTES) ?>"
                                            <?= $formCustomerId === (int) $c['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['customer_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-bold">Coating Shade <span class="text-danger">*</span></label>
                        <select name="coating_shade_id" class="form-select js-select2" data-placeholder="Select Coating Shade" required>
                            <option value="">Select Coating Shade</option>
                            <?php foreach ($coatingShades as $sh): ?>
                                <option value="<?= (int) $sh['id'] ?>" <?= $formShadeId === (int) $sh['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sh['shade_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-12">
                        <label class="form-label text-muted small fw-bold mb-2">Planning Dates</label>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label text-muted small">Start Date <span class="text-danger">*</span></label>
                                <input type="date" name="start_date" class="form-control" min="1900-01-01" max="9999-12-31" required
                                       value="<?= htmlspecialchars((string) $formStartDate) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label text-muted small">Dispatch Date <span class="text-danger">*</span></label>
                                <input type="date" name="dispatch_date" class="form-control" min="1900-01-01" max="9999-12-31" required
                                       value="<?= htmlspecialchars((string) $formDispatchDate) ?>">
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-bold">Status</label>
                        <select name="status" class="form-select js-select2" data-placeholder="Select Status">
                            <?php foreach (['Pending', 'Completed'] as $st): ?>
                                <option value="<?= $st ?>" <?= $formStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if ($canSiteClearance): ?>
                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-bold">Site Clearance</label>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" name="site_clearance" id="site_clearance" value="1"
                                   <?= $formSiteClearance ? 'checked' : '' ?>>
                            <label class="form-check-label fw-semibold" for="site_clearance">Site Clearance done</label>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="col-12">
                        <label class="form-label text-muted small fw-bold"><?= $editId ? 'Add Remark' : 'Remark' ?></label>
                        <textarea name="remark" class="form-control" rows="2" maxlength="2000"
                                  placeholder="<?= $editId ? 'Add a new remark (optional)' : 'Enter remark (optional)' ?>"><?= htmlspecialchars($formRemark) ?></textarea>
                        <?php if ($editId): ?>
                            <div class="form-text">Existing remarks stay on the production order card. This adds a new one.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="card-footer text-end pb-4 pe-4">
                <button type="submit" class="btn btn-primary px-4">
                    <?= $editId ? 'Update Order' : 'Create Production Order' ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    function syncProjectFieldsFromCustomer() {
        const cust = document.getElementById('customer_id');
        const projName = document.getElementById('project_name');
        const projNo = document.getElementById('project_no');
        if (!cust) return;
        const opt = cust.options[cust.selectedIndex];
        if (!opt || !opt.value) return;
        const name = String(opt.textContent || '').trim();
        const code = String(opt.getAttribute('data-code') || '').trim();
        if (projName && name) projName.value = name;
        if (projNo && code) projNo.value = code;
    }
    document.addEventListener('DOMContentLoaded', function () {
        const cust = document.getElementById('customer_id');
        if (!cust) return;
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(cust).on('change select2:select', syncProjectFieldsFromCustomer);
        } else {
            cust.addEventListener('change', syncProjectFieldsFromCustomer);
        }
    });
})();
</script>
<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
