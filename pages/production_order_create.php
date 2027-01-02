<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();
ensureProductionPermissions($pdo);
ensureProductionOrdersSchema($pdo);
ensureSiliconColorsSchema($pdo);
ensureProductionOrderRemarksSchema($pdo);

if (!empty($_SESSION['user_id'])) {
    loadUserPermissions($pdo, (int) $_SESSION['user_id']);
}

$isAdminRole = in_array((string) ($_SESSION['role_slug'] ?? ''), ['super_admin', 'admin'], true);
$canEditOrder = can('production', 'edit');
$canCreateOrder = canCreateProductionOrder();
$editIdGate = (int) ($_GET['id'] ?? 0);
$parentIdGate = (int) ($_GET['parent_id'] ?? 0);
$postSaveIdGate = (int) ($_POST['id'] ?? 0);
$postParentIdGate = (int) ($_POST['parent_order_id'] ?? 0);
if ($editIdGate > 0 || $postSaveIdGate > 0) {
    if (!$canEditOrder) {
        setFlash('danger', 'Access denied. You do not have permission to edit a production order.');
        redirect('pages/production.php');
    }
} elseif ($parentIdGate > 0 || $postParentIdGate > 0) {
    if (!canCreateProductionOrder()) {
        setFlash('danger', 'Access denied. You cannot create a production order.');
        redirect('pages/production.php');
    }
} elseif (!$canCreateOrder) {
    setFlash('danger', 'Access denied. You cannot create a production order.');
    redirect('pages/production.php');
}

$pageTitle = 'Create Production Order';
$activeNav = 'production';

// After create: show popup, then redirect to list (simple)
if ((string) ($_GET['po_done'] ?? '') === '1') {
    if (!canCreateProductionOrder() && !$isAdminRole) {
        setFlash('danger', 'Access denied. You cannot create a production order.');
        redirect('pages/production.php');
    }
    $doneOrderNo = trim((string) ($_GET['order_no'] ?? ''));
    $doneProjectNo = trim((string) ($_GET['project_no'] ?? ''));
    $doneProjectName = trim((string) ($_GET['project_name'] ?? ''));
    $doneIsSub = ((string) ($_GET['is_sub'] ?? '') === '1');
    $pageTitle = $doneIsSub ? 'Sub Order Created' : 'Production Order Created';
    $listUrl = (defined('BASE_URL') ? BASE_URL : '/') . 'pages/production.php';
    include dirname(__DIR__) . '/includes/header.php';
    ?>
<div class="modal fade" id="poDoneModal" tabindex="-1" aria-labelledby="poDoneModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold text-primary-dark" id="poDoneModalLabel"><?= htmlspecialchars($pageTitle) ?></h5>
            </div>
            <div class="modal-body pt-2">
                <p class="text-muted small mb-3"><?= $doneIsSub ? 'Sub order created successfully.' : 'Production order created successfully.' ?></p>
                <dl class="row mb-0 g-2">
                    <dt class="col-5 text-muted small fw-semibold">Order No.</dt>
                    <dd class="col-7 fw-bold mb-0"><?= htmlspecialchars($doneOrderNo !== '' ? $doneOrderNo : '—') ?></dd>
                    <dt class="col-5 text-muted small fw-semibold">Project No.</dt>
                    <dd class="col-7 fw-bold mb-0"><?= htmlspecialchars($doneProjectNo !== '' ? $doneProjectNo : '—') ?></dd>
                    <dt class="col-5 text-muted small fw-semibold">Project Name</dt>
                    <dd class="col-7 fw-bold mb-0"><?= htmlspecialchars($doneProjectName !== '' ? $doneProjectName : '—') ?></dd>
                </dl>
            </div>
            <div class="modal-footer border-0 pt-0 justify-content-between align-items-center">
                <span class="text-muted small">Redirecting in <strong id="poDoneCountdown">4</strong>s…</span>
                <button type="button" class="btn btn-primary px-4" id="poDoneOk">OK</button>
            </div>
        </div>
    </div>
</div>
    <?php
    include dirname(__DIR__) . '/includes/footer.php';
    ?>
<script>
(function () {
    var listUrl = <?= json_encode($listUrl) ?>;
    function goList() { window.location.href = listUrl; }
    function openDone() {
        var el = document.getElementById('poDoneModal');
        if (!el) { goList(); return; }
        if (typeof bootstrap === 'undefined' || !bootstrap.Modal) {
            setTimeout(openDone, 40);
            return;
        }
        var modal = bootstrap.Modal.getOrCreateInstance(el);
        var countEl = document.getElementById('poDoneCountdown');
        var left = 4;
        var timer = setInterval(function () {
            left -= 1;
            if (countEl) countEl.textContent = String(Math.max(left, 0));
            if (left <= 0) {
                clearInterval(timer);
                goList();
            }
        }, 1000);
        var ok = document.getElementById('poDoneOk');
        if (ok) ok.addEventListener('click', function () { clearInterval(timer); goList(); });
        modal.show();
    }
    openDone();
})();
</script>
    <?php
    exit;
}

$editId = (int) ($_GET['id'] ?? 0);
$inquiryId = (int) ($_GET['inquiry_id'] ?? 0);
$parentIdPrefill = (int) ($_GET['parent_id'] ?? 0);
$editRow = null;
$inquiryRow = null;
$parentRow = null;
$leadNameAuto = '';
$isWonMode = false;
$isSubMode = false;

if ($editId > 0) {
    requirePermission('production', 'edit');
} elseif (!canCreateProductionOrder()) {
    setFlash('danger', 'Access denied. You cannot create a production order.');
    redirect('pages/production.php');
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
    $st = $pdo->prepare("SELECT * FROM production_orders WHERE id = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
    $st->execute([$editId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$editRow) {
        setFlash('danger', 'Production order not found.');
        redirect('pages/production.php');
    }
    $inquiryId = (int) ($editRow['inquiry_id'] ?? 0);
    $parentIdPrefill = (int) ($editRow['parent_order_id'] ?? 0);
    $pageTitle = 'Edit Production Order';
}

// Prefill from parent when creating a sub-order
if ($parentIdPrefill > 0 && !$editRow) {
    $stP = $pdo->prepare("SELECT * FROM production_orders WHERE id = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
    $stP->execute([$parentIdPrefill]);
    $parentRow = $stP->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$parentRow) {
        setFlash('danger', 'Parent production order not found.');
        redirect('pages/production.php');
    }
    if (!empty($parentRow['parent_order_id'])) {
        setFlash('danger', 'Cannot nest under a sub-order. Choose a main (parent) order.');
        redirect('pages/production.php');
    }
    $isSubMode = true;
    $pageTitle = 'Create Sub Order';
} elseif ($editRow && (int) ($editRow['parent_order_id'] ?? 0) > 0) {
    $isSubMode = true;
    $stP = $pdo->prepare("SELECT * FROM production_orders WHERE id = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
    $stP->execute([(int) $editRow['parent_order_id']]);
    $parentRow = $stP->fetch(PDO::FETCH_ASSOC) ?: null;
    $pageTitle = 'Edit Sub Order';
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
        if ($orderNo === '') {
            throw new Exception('Order No. is required.');
        }
        if (strlen($orderNo) > 80) {
            throw new Exception('Order No. cannot exceed 80 characters.');
        }
        $saveIdEarly = (int) ($_POST['id'] ?? 0);
        $parentOrderId = (int) ($_POST['parent_order_id'] ?? 0);
        $parentOrderIdDb = null;
        $parentOrderRow = null;
        if ($parentOrderId > 0) {
            if ($saveIdEarly > 0 && $parentOrderId === $saveIdEarly) {
                throw new Exception('Order cannot be its own parent.');
            }
            $stPar = $pdo->prepare("SELECT * FROM production_orders WHERE id = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
            $stPar->execute([$parentOrderId]);
            $parentOrderRow = $stPar->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$parentOrderRow) {
                throw new Exception('Parent order not found.');
            }
            if (!empty($parentOrderRow['parent_order_id'])) {
                throw new Exception('Cannot nest under a sub-order. Choose a main order.');
            }
            // Editing: block attaching a parent that already has children (would create 3 levels)
            if ($saveIdEarly > 0) {
                $stHasKids = $pdo->prepare("SELECT COUNT(*) FROM production_orders WHERE parent_order_id = ? AND COALESCE(is_active, 1) = 1");
                $stHasKids->execute([$saveIdEarly]);
                if ((int) $stHasKids->fetchColumn() > 0) {
                    throw new Exception('This order has sub-orders — cannot make it a sub-order itself.');
                }
            }
            $parentOrderIdDb = $parentOrderId;
            if ($orderType === '' && trim((string) ($parentOrderRow['order_type'] ?? '')) !== '') {
                $orderType = trim((string) $parentOrderRow['order_type']);
            }
            if ($siteTypeId <= 0 && (int) ($parentOrderRow['site_type_id'] ?? 0) > 0) {
                $siteTypeId = (int) $parentOrderRow['site_type_id'];
            }
        }
        if ($orderType === '') {
            throw new Exception('Please select Order Type.');
        }
        if (!in_array($orderType, $allowedOrderTypes, true)) {
            throw new Exception('Invalid Order Type.');
        }
        $orderNoDb = $orderNo;
        $orderTypeDb = $orderType === '' ? null : $orderType;
        $totalWindowQty = (int) ($_POST['total_window_qty'] ?? 0);
        $coatingShadeId = (int) ($_POST['coating_shade_id'] ?? 0) ?: null;
        $siliconColorId = (int) ($_POST['silicon_color_id'] ?? 0) ?: null;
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
        // Sub-orders do not share parent's inquiry (unique constraint)
        if ($parentOrderIdDb) {
            $postInquiryId = null;
        }
        $customerId = (int) ($_POST['customer_id'] ?? 0) ?: null;
        $leadName = trim((string) ($_POST['lead_name'] ?? ''));
        $saveId = (int) ($_POST['id'] ?? 0);
        // Inherit customer / lead / order type from parent when creating sub
        if ($parentOrderRow) {
            if (!$customerId && !empty($parentOrderRow['customer_id'])) {
                $customerId = (int) $parentOrderRow['customer_id'];
            }
            if ($leadName === '' && trim((string) ($parentOrderRow['lead_name'] ?? '')) !== '') {
                $leadName = trim((string) $parentOrderRow['lead_name']);
            }
            if ($orderTypeDb === null && trim((string) ($parentOrderRow['order_type'] ?? '')) !== '') {
                $orderTypeDb = trim((string) $parentOrderRow['order_type']);
            }
            if (!$coatingShadeId && !empty($parentOrderRow['coating_shade_id'])) {
                $coatingShadeId = (int) $parentOrderRow['coating_shade_id'];
            }
            if ($siteTypeId <= 0 && (int) ($parentOrderRow['site_type_id'] ?? 0) > 0) {
                $siteTypeId = (int) $parentOrderRow['site_type_id'];
            }
        }

        if ($projectName === '' || $projectNo === '') {
            throw new Exception('Project Name and Project No. are required.');
        }

        // Project No. must be unique (main + sub)
        $stDupPn = $pdo->prepare("
            SELECT id, order_no
            FROM production_orders
            WHERE project_no = ?
              AND COALESCE(is_active, 1) = 1
              AND id <> ?
            LIMIT 1
        ");
        $stDupPn->execute([$projectNo, $saveId > 0 ? $saveId : 0]);
        $dupPn = $stDupPn->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($dupPn) {
            $dupOrderNo = trim((string) ($dupPn['order_no'] ?? ''));
            if ($dupOrderNo === '') {
                $dupOrderNo = '#' . (int) $dupPn['id'];
            }
            throw new Exception('Project No. already exists (Order No. ' . $dupOrderNo . '). Please use a different Project No.');
        }

        // New main order: if this customer already has a main order → create directly as sub-order
        if ($saveId <= 0 && !$parentOrderIdDb && $customerId) {
            $stExist = $pdo->prepare("
                SELECT *
                FROM production_orders
                WHERE customer_id = ?
                  AND COALESCE(parent_order_id, 0) = 0
                  AND COALESCE(is_active, 1) = 1
                ORDER BY id ASC
                LIMIT 1
            ");
            $stExist->execute([(int) $customerId]);
            $existingMain = $stExist->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($existingMain) {
                $existId = (int) $existingMain['id'];
                $parentOrderIdDb = $existId;
                $parentOrderRow = $existingMain;
                $orderNoDb = nextSubProductionOrderNo($pdo, $existId);
                $postInquiryId = null; // sub-orders do not share parent inquiry
                if (!$coatingShadeId && !empty($existingMain['coating_shade_id'])) {
                    $coatingShadeId = (int) $existingMain['coating_shade_id'];
                }
                if ($orderTypeDb === null || $orderTypeDb === '') {
                    $existOrderType = trim((string) ($existingMain['order_type'] ?? ''));
                    if ($existOrderType !== '') {
                        $orderTypeDb = $existOrderType;
                    }
                }
                if ($siteTypeId <= 0 && (int) ($existingMain['site_type_id'] ?? 0) > 0) {
                    $siteTypeId = (int) $existingMain['site_type_id'];
                }
            }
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

        $isRetailOrderType = (strcasecmp((string) ($orderTypeDb ?? ''), 'Retail') === 0);
        if ($isRetailOrderType) {
            if (!$siliconColorId) {
                throw new Exception('Silicon Color is required for Retail orders.');
            }
            $scCheck = $pdo->prepare("SELECT id FROM silicon_colors WHERE id = ? AND is_active = 1");
            $scCheck->execute([$siliconColorId]);
            if (!$scCheck->fetchColumn()) {
                throw new Exception('Invalid Silicon Color.');
            }
        } else {
            $siliconColorId = null;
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
            // Keep posted Project Name / Project No. (user can update on edit)
        } else {
            if (!$customerId) {
                throw new Exception('Please select a customer.');
            }
            $cst = $pdo->prepare("SELECT customer_name, customer_code FROM customers WHERE id = ? LIMIT 1");
            $cst->execute([$customerId]);
            $custRow = $cst->fetch(PDO::FETCH_ASSOC) ?: [];
            $custName = trim(html_entity_decode((string) ($custRow['customer_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($custName === '') {
                throw new Exception('Selected customer not found.');
            }
            if ($leadName === '') {
                $leadName = $custName;
            }
            // Keep posted Project Name / Project No. (JS fills from customer on select; user may edit)
        }

        // New main order: Lead Person = the user who creates it
        if ($saveId <= 0 && !$parentOrderIdDb) {
            $creatorLead = trim((string) ($_SESSION['name'] ?? ''));
            if ($creatorLead === '') {
                $creatorLead = trim((string) ($_SESSION['username'] ?? ''));
            }
            if ($creatorLead !== '') {
                $leadName = $creatorLead;
            }
        }

        $canSiteClearance = canManageSiteClearance($pdo);
        $siteClearance = $canSiteClearance
            ? (!empty($_POST['site_clearance']) ? 1 : 0)
            : null;
        $installationClientScope = $isRetailOrderType ? 0 : (!empty($_POST['installation_client_scope']) ? 1 : 0);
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
                            lead_name = ?, coating_shade_id = ?, silicon_color_id = ?, start_date = ?, dispatch_date = ?, status = ?, site_clearance = ?, installation_client_scope = ?, remark = ?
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
                        $siliconColorId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $siteClearance,
                        $installationClientScope,
                        $orderRemarkDb,
                        $saveId
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE production_orders
                        SET project_no = ?, project_name = ?, site_type_id = ?, order_no = ?, order_type = ?, total_window_qty = ?, inquiry_id = ?, customer_id = ?,
                            lead_name = ?, coating_shade_id = ?, silicon_color_id = ?, start_date = ?, dispatch_date = ?, status = ?, site_clearance = ?, installation_client_scope = ?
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
                        $siliconColorId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $siteClearance,
                        $installationClientScope,
                        $saveId
                    ]);
                }
            } else {
                if ($orderRemarkDb !== null) {
                    $stmt = $pdo->prepare("
                        UPDATE production_orders
                        SET project_no = ?, project_name = ?, site_type_id = ?, order_no = ?, order_type = ?, total_window_qty = ?, inquiry_id = ?, customer_id = ?,
                            lead_name = ?, coating_shade_id = ?, silicon_color_id = ?, start_date = ?, dispatch_date = ?, status = ?, installation_client_scope = ?, remark = ?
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
                        $siliconColorId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $installationClientScope,
                        $orderRemarkDb,
                        $saveId
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE production_orders
                        SET project_no = ?, project_name = ?, site_type_id = ?, order_no = ?, order_type = ?, total_window_qty = ?, inquiry_id = ?, customer_id = ?,
                            lead_name = ?, coating_shade_id = ?, silicon_color_id = ?, start_date = ?, dispatch_date = ?, status = ?, installation_client_scope = ?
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
                        $siliconColorId,
                        $startDate,
                        $dispatchDate,
                        $status,
                        $installationClientScope,
                        $saveId
                    ]);
                }
            }
            if ($orderRemarkDb !== null) {
                $pdo->prepare("INSERT INTO production_order_remarks (production_order_id, remark, created_by) VALUES (?, ?, ?)")
                    ->execute([$saveId, $orderRemarkDb, $createdBy]);
            }
            // Keep existing parent link unless this edit is a sub (hidden parent_order_id posted)
            if (array_key_exists('parent_order_id', $_POST)) {
                $pdo->prepare("UPDATE production_orders SET parent_order_id = ? WHERE id = ?")
                    ->execute([$parentOrderIdDb, $saveId]);
            }
            // Only when renaming sub → main (e.g. 1-2 → 1): clear parent + adopt orphan 1-1…
            $prevOrderNo = trim((string) ($editRow['order_no'] ?? ''));
            $prevParentId = (int) ($editRow['parent_order_id'] ?? 0);
            $promotedToMain = strpos($orderNoDb, '-') === false
                && (strpos($prevOrderNo, '-') !== false || $prevParentId > 0);
            if ($promotedToMain) {
                $pdo->prepare("UPDATE production_orders SET parent_order_id = NULL WHERE id = ?")
                    ->execute([$saveId]);
                productionAdoptOrphanSubs($pdo, $saveId, $orderNoDb);
            }
            $wasSub = $parentOrderIdDb || ((int) ($editRow['parent_order_id'] ?? 0) > 0);
            if ($promotedToMain) {
                $wasSub = false;
            }
            setFlash('success', $wasSub ? 'Sub order updated.' : 'Production order updated.');
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO production_orders
                    (project_no, project_name, site_type_id, order_no, order_type, parent_order_id, total_window_qty, inquiry_id, customer_id, lead_name,
                     coating_shade_id, silicon_color_id, start_date, dispatch_date, status, site_clearance, installation_client_scope, remark, is_active, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ");
            $stmt->execute([
                $projectNo,
                $projectName,
                $siteTypeId,
                $orderNoDb,
                $orderTypeDb,
                $parentOrderIdDb,
                $totalWindowQty,
                $postInquiryId,
                $customerId,
                $leadName,
                $coatingShadeId,
                $siliconColorId,
                $startDate,
                $dispatchDate,
                $status,
                $siteClearance !== null ? $siteClearance : 0,
                $installationClientScope,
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
            // Create done → popup on this page, then redirect to list
            $doneQs = http_build_query([
                'po_done' => '1',
                'order_no' => $orderNoDb,
                'project_no' => $projectNo,
                'project_name' => $projectName,
                'is_sub' => $parentOrderIdDb ? '1' : '0',
            ]);
            redirect('pages/production_order_create.php?' . $doneQs);
        }
        redirect('pages/production.php');
    } catch (Throwable $e) {
        if (dbIsDuplicateKey($e)) {
            setFlash('danger', 'Project No. already exists. Please use a different Project No.');
        } else {
            setFlash('danger', $e->getMessage());
        }
        // Keep filled form when create fails (sub / main)
        if ($saveId <= 0) {
            $_SESSION['_po_create_draft'] = [
                'project_name' => $projectName ?? '',
                'project_no' => $projectNo ?? '',
                'site_type_id' => $siteTypeId ?? 0,
                'order_type' => $orderType ?? '',
                'total_window_qty' => $totalWindowQty ?? 0,
                'customer_id' => (int) ($customerId ?? 0),
                'coating_shade_id' => (int) ($coatingShadeId ?? 0),
                'silicon_color_id' => (int) ($siliconColorId ?? 0),
                'start_date' => $startDate ?? '',
                'dispatch_date' => $dispatchDate ?? '',
                'status' => $status ?? 'Pending',
                'site_clearance' => !empty($_POST['site_clearance']) ? 1 : 0,
                'installation_client_scope' => !empty($_POST['installation_client_scope']) ? 1 : 0,
                'remark' => trim((string) ($_POST['remark'] ?? '')),
                'order_no' => $orderNo ?? '',
            ];
        }
        $qs = $saveId > 0
            ? ('?id=' . $saveId)
            : ($parentOrderIdDb
                ? ('?parent_id=' . (int) $parentOrderIdDb)
                : ($postInquiryId ? ('?inquiry_id=' . $postInquiryId) : ''));
        redirect('pages/production_order_create.php' . $qs);
    }
}

$customers = $pdo->query("SELECT id, customer_name, customer_code FROM customers WHERE is_active = 1 ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
$customerLastShade = [];
$customerMainOrderType = [];
$customerMainSiteType = [];
$lastShadeRows = $pdo->query("
    SELECT po.customer_id, po.coating_shade_id
    FROM production_orders po
    INNER JOIN (
        SELECT customer_id, MAX(id) AS last_id
        FROM production_orders
        WHERE COALESCE(is_active, 1) = 1
          AND customer_id IS NOT NULL
          AND customer_id > 0
        GROUP BY customer_id
    ) lastpo ON lastpo.last_id = po.id
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($lastShadeRows as $lastShadeRow) {
    $cidLast = (int) ($lastShadeRow['customer_id'] ?? 0);
    if ($cidLast > 0) {
        $customerLastShade[$cidLast] = (int) ($lastShadeRow['coating_shade_id'] ?? 0);
    }
}
$mainOrderRows = $pdo->query("
    SELECT po.customer_id, po.order_type, po.site_type_id
    FROM production_orders po
    INNER JOIN (
        SELECT customer_id, MIN(id) AS main_id
        FROM production_orders
        WHERE COALESCE(is_active, 1) = 1
          AND COALESCE(parent_order_id, 0) = 0
          AND customer_id IS NOT NULL
          AND customer_id > 0
        GROUP BY customer_id
    ) mainpo ON mainpo.main_id = po.id
")->fetchAll(PDO::FETCH_ASSOC);
foreach ($mainOrderRows as $mainOrderRow) {
    $cidMain = (int) ($mainOrderRow['customer_id'] ?? 0);
    if ($cidMain <= 0) {
        continue;
    }
    $customerMainOrderType[$cidMain] = trim((string) ($mainOrderRow['order_type'] ?? ''));
    $customerMainSiteType[$cidMain] = (int) ($mainOrderRow['site_type_id'] ?? 0);
}
$coatingShades = $pdo->query("SELECT id, shade_name FROM coating_shades WHERE is_active = 1 ORDER BY shade_name")->fetchAll(PDO::FETCH_ASSOC);
$shadeIdsInList = [];
foreach ($coatingShades as $shRow) {
    $shadeIdsInList[(int) ($shRow['id'] ?? 0)] = true;
}
foreach ($customerLastShade as $lastShadeId) {
    $lastShadeId = (int) $lastShadeId;
    if ($lastShadeId <= 0 || !empty($shadeIdsInList[$lastShadeId])) {
        continue;
    }
    $stLastKeep = $pdo->prepare("SELECT id, shade_name FROM coating_shades WHERE id = ? LIMIT 1");
    $stLastKeep->execute([$lastShadeId]);
    $lastKeep = $stLastKeep->fetch(PDO::FETCH_ASSOC);
    if ($lastKeep) {
        $coatingShades[] = $lastKeep;
        $shadeIdsInList[$lastShadeId] = true;
    }
}
$siliconColors = $pdo->query("SELECT id, color_name FROM silicon_colors WHERE is_active = 1 ORDER BY color_name")->fetchAll(PDO::FETCH_ASSOC);
$siteTypes = $pdo->query("SELECT id, site_type_name FROM site_types WHERE is_active = 1 ORDER BY site_type_name")->fetchAll(PDO::FETCH_ASSOC);

$defaultProjectNo = $editRow['project_no'] ?? '';
$isSubCreate = ($editId <= 0 && $isSubMode);
// Draft preserved when redirected: customer already has main order → sub create
$poDraft = [];
if ($isSubCreate && !empty($_SESSION['_po_create_draft']) && is_array($_SESSION['_po_create_draft'])) {
    $poDraft = $_SESSION['_po_create_draft'];
    unset($_SESSION['_po_create_draft']);
}
// Sub-order create: customer from parent (or draft if redirected from main create)
$formCustomerId = $isSubCreate
    ? (int) ($poDraft['customer_id'] ?? ($parentRow['customer_id'] ?? 0))
    : (int) ($editRow['customer_id'] ?? ($inquiryRow['customer_id'] ?? 0));
// Prefer assigned person; fall back to saved lead_name on edit
$formLeadName = $leadNameAuto !== '' ? $leadNameAuto : (string) ($editRow['lead_name'] ?? '');
if ($formLeadName === '' && $isSubCreate && $parentRow) {
    $formLeadName = trim((string) ($parentRow['lead_name'] ?? ''));
}
// New main order shows the creating user's name as Lead Person
if ($editId <= 0 && empty($isSubCreate)) {
    $creatorLeadShow = trim((string) ($_SESSION['name'] ?? ''));
    if ($creatorLeadShow === '') {
        $creatorLeadShow = trim((string) ($_SESSION['username'] ?? ''));
    }
    if ($creatorLeadShow !== '') {
        $formLeadName = $creatorLeadShow;
        $leadNameAuto = $creatorLeadShow;
    }
}
// Project Name = customer name; Project No = customer code
$customerNameForProject = '';
$customerCodeForProject = '';
if ($formCustomerId > 0) {
    $cstPn = $pdo->prepare("SELECT customer_name, customer_code FROM customers WHERE id = ? LIMIT 1");
    $cstPn->execute([$formCustomerId]);
    $custPnRow = $cstPn->fetch(PDO::FETCH_ASSOC) ?: [];
    $customerNameForProject = trim(html_entity_decode((string) ($custPnRow['customer_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $customerCodeForProject = trim(html_entity_decode((string) ($custPnRow['customer_code'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($customerCodeForProject !== '') {
        $customerCodeForProject = preg_match('/\d{4}/', $customerCodeForProject, $mCode4)
            ? $mCode4[0]
            : substr($customerCodeForProject, 0, 4);
    }
}
$formProjectName = $editRow['project_name'] ?? '';
// Sub create: Project Name / No. from customer (e.g. "1845-R3 & R7"), else parent
if ($isSubCreate && !$poDraft) {
    if ($customerNameForProject !== '') {
        $formProjectName = $customerNameForProject;
    } elseif ($parentRow) {
        $formProjectName = trim(html_entity_decode((string) ($parentRow['project_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if ($customerCodeForProject !== '') {
        $defaultProjectNo = $customerCodeForProject;
    } elseif ($parentRow) {
        $defaultProjectNo = trim(html_entity_decode((string) ($parentRow['project_no'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
} else {
    if ($formProjectName === '' && $customerNameForProject !== '') {
        $formProjectName = $customerNameForProject;
    }
    if ($defaultProjectNo === '' && $customerCodeForProject !== '') {
        $defaultProjectNo = $customerCodeForProject;
    }
}
if ($poDraft) {
    if (isset($poDraft['project_name']) && trim((string) $poDraft['project_name']) !== '') {
        $formProjectName = trim((string) $poDraft['project_name']);
    }
    if (isset($poDraft['project_no']) && trim((string) $poDraft['project_no']) !== '') {
        $defaultProjectNo = trim((string) $poDraft['project_no']);
    }
}
$formQty = $poDraft
    ? (int) ($poDraft['total_window_qty'] ?? 0)
    : (int) ($editRow['total_window_qty'] ?? 0);
$formStatus = $poDraft['status'] ?? ($editRow['status'] ?? 'Pending');
if ($formStatus === 'In Production') {
    $formStatus = 'Pending';
}
$formInquiryId = (int) ($editRow['inquiry_id'] ?? $inquiryId);
$parentShadeId = (int) ($parentRow['coating_shade_id'] ?? 0);
$formShadeId = $poDraft
    ? (int) ($poDraft['coating_shade_id'] ?? 0)
    : ($isSubCreate ? $parentShadeId : (int) ($editRow['coating_shade_id'] ?? 0));
if ($formShadeId <= 0 && $isSubCreate) {
    $formShadeId = $parentShadeId;
}
if ($formShadeId <= 0 && $editId <= 0 && !$isSubCreate && empty($isWonMode) && $formCustomerId > 0) {
    $formShadeId = (int) ($customerLastShade[$formCustomerId] ?? 0);
}
if ($formShadeId > 0) {
    $shadeInList = false;
    foreach ($coatingShades as $shRow) {
        if ((int) ($shRow['id'] ?? 0) === $formShadeId) {
            $shadeInList = true;
            break;
        }
    }
    if (!$shadeInList) {
        $stShadeKeep = $pdo->prepare("SELECT id, shade_name FROM coating_shades WHERE id = ? LIMIT 1");
        $stShadeKeep->execute([$formShadeId]);
        $shadeKeep = $stShadeKeep->fetch(PDO::FETCH_ASSOC);
        if ($shadeKeep) {
            $coatingShades[] = $shadeKeep;
        }
    }
}
$formSiliconColorId = $poDraft
    ? (int) ($poDraft['silicon_color_id'] ?? 0)
    : ($isSubCreate ? 0 : (int) ($editRow['silicon_color_id'] ?? 0));
$formStartDate = $poDraft
    ? (string) ($poDraft['start_date'] ?? '')
    : ($isSubCreate ? '' : (string) ($editRow['start_date'] ?? ''));
$formDispatchDate = $poDraft
    ? (string) ($poDraft['dispatch_date'] ?? '')
    : ($isSubCreate ? '' : (string) ($editRow['dispatch_date'] ?? ''));
$formSiteClearance = $poDraft
    ? (!empty($poDraft['site_clearance']))
    : ((int) ($editRow['site_clearance'] ?? 0) === 1);
$formInstallClientScope = $poDraft
    ? (!empty($poDraft['installation_client_scope']))
    : ((int) ($editRow['installation_client_scope'] ?? 0) === 1);
$formRemark = $poDraft ? trim((string) ($poDraft['remark'] ?? '')) : ''; // draft keeps remark; else add-new blank
$canSiteClearance = canManageSiteClearance($pdo);
$formSiteTypeId = $poDraft
    ? (int) ($poDraft['site_type_id'] ?? 0)
    : ($isSubCreate
        ? (int) ($parentRow['site_type_id'] ?? 0)
        : (int) ($editRow['site_type_id'] ?? ($inquiryRow['site_type_id'] ?? 0)));
if ($formSiteTypeId <= 0 && $editId <= 0 && !$isSubCreate && !$poDraft && $formCustomerId > 0) {
    $formSiteTypeId = (int) ($customerMainSiteType[$formCustomerId] ?? 0);
}
$formParentId = (int) ($editRow['parent_order_id'] ?? $parentIdPrefill);
$formOrderNo = trim((string) ($editRow['order_no'] ?? ''));
if ($editId <= 0 && $formOrderNo === '') {
    if ($poDraft && trim((string) ($poDraft['order_no'] ?? '')) !== '') {
        $formOrderNo = trim((string) $poDraft['order_no']);
    } else {
        $formOrderNo = $formParentId > 0
            ? nextSubProductionOrderNo($pdo, $formParentId)
            : nextProductionOrderNo($pdo);
    }
}
$formOrderType = $poDraft
    ? trim((string) ($poDraft['order_type'] ?? ''))
    : ($isSubCreate
        ? trim((string) ($parentRow['order_type'] ?? ''))
        : trim((string) ($editRow['order_type'] ?? '')));
if ($formOrderType === '' && $editId <= 0 && !$isSubCreate && !$poDraft && $formCustomerId > 0) {
    $formOrderType = trim((string) ($customerMainOrderType[$formCustomerId] ?? ''));
}
$orderTypeOptions = ['Project', 'Retail'];
unset($_SESSION['_sub_order_redirect_popup']);
// If editing an order that already has children, lock parent field (must stay top-level)
$hasChildren = false;
if ($editId > 0) {
    try {
        $stKids = $pdo->prepare("SELECT COUNT(*) FROM production_orders WHERE parent_order_id = ? AND COALESCE(is_active, 1) = 1");
        $stKids->execute([$editId]);
        $hasChildren = (int) $stKids->fetchColumn() > 0;
    } catch (Throwable $e) {
        $hasChildren = false;
    }
}

include dirname(__DIR__) . '/includes/header.php';
?>

<style>
.po-form-card {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    overflow: hidden;
    box-shadow: var(--shadow-card);
}
.po-form-top-bar {
    height: 3px;
    background: linear-gradient(90deg, var(--red-primary), #FF4444, var(--red-primary));
}
.po-form-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 0.75rem;
    padding: 1.15rem 1.5rem;
    border-bottom: 1px solid var(--border);
}
.po-form-title {
    font-family: 'Poppins', sans-serif;
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--text-primary);
    display: flex;
    align-items: center;
    gap: 0.55rem;
    margin: 0;
}
.po-form-sub {
    font-size: 0.8rem;
    color: var(--text-muted);
    margin: 0.2rem 0 0;
}
.po-form-body {
    padding: 1.35rem 1.5rem 1.5rem;
}
.po-form-footer {
    padding: 1rem 1.5rem;
    border-top: 1px solid var(--border);
    display: flex;
    justify-content: flex-end;
    gap: 0.75rem;
}
.po-form-card .form-section-title {
    font-size: 0.7rem;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    color: var(--red-primary);
    margin: 1.25rem 0 0.85rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.po-form-card .form-section-title:first-child {
    margin-top: 0.15rem;
}
.po-form-card .form-section-title::after {
    content: '';
    flex: 1;
    height: 1px;
    background: var(--border);
}
.po-form-card .lms-label .required {
    color: var(--red-primary);
}
.po-form-card .po-check-field {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 0.5rem;
    min-height: 42px;
    margin: 0;
    padding: 0;
}
.po-form-card .po-check-field .form-check-input {
    float: none;
    margin: 0;
    position: static;
    flex: 0 0 auto;
}
.po-form-card .po-check-field .form-check-label {
    margin: 0;
    line-height: 1.2;
}
.po-form-card .po-install-scope-shift {
    padding-left: 1.35rem;
}
.po-form-card .form-grid-2 {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 1rem;
}
.po-form-card .form-grid-3 {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 1rem;
}
.po-form-card .form-grid-2 > div,
.po-form-card .form-grid-3 > div {
    min-width: 0;
}
body > .select2-container--bootstrap-5 {
    width: auto !important;
    max-width: calc(100vw - 24px);
}
@media (max-width: 768px) {
    .po-form-card .form-grid-2,
    .po-form-card .form-grid-3 {
        grid-template-columns: 1fr;
    }
    .po-form-header {
        flex-direction: column;
        align-items: flex-start !important;
        gap: .75rem;
    }
    .po-form-card {
        padding: 1rem !important;
    }
}
@media (max-width: 480px) {
    .po-form-title {
        font-size: 1.05rem;
    }
}
</style>

<div class="row">
    <div class="col-12">
        <form method="POST" class="po-form-card" id="productionOrderForm">
            <div class="po-form-top-bar"></div>
            <div class="po-form-header">
                <div>
                    <h5 class="po-form-title">
                        <i class="bi bi-hammer text-red"></i>
                        <?= htmlspecialchars($pageTitle) ?>
                    </h5>
                    <?php if ($isWonMode && $inquiryRow): ?>
                        <p class="po-form-sub">
                            From Won inquiry
                            <strong><?= htmlspecialchars(normalizeInquiryNo((string) $inquiryRow['inquiry_no'], (int) $inquiryRow['id'])) ?></strong>
                        </p>
                    <?php elseif ($isSubMode && $parentRow): ?>
                        <p class="po-form-sub">
                            Under parent
                            <strong><?= htmlspecialchars(trim(html_entity_decode((string) ($parentRow['project_no'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: ('#' . (int) $parentRow['id'])) ?></strong>
                            — <?= htmlspecialchars(html_entity_decode((string) ($parentRow['project_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>
                        </p>
                    <?php endif; ?>
                </div>
                <a href="<?= BASE_URL ?>pages/production.php" class="btn-lms btn-lms-ghost">
                    <i class="bi bi-arrow-left"></i> Back to List
                </a>
            </div>

            <div class="po-form-body">
                <?php if ($editId): ?>
                    <input type="hidden" name="id" value="<?= $editId ?>">
                <?php endif; ?>
                <?php if ($isWonMode): ?>
                    <input type="hidden" name="inquiry_id" value="<?= (int) $formInquiryId ?>">
                <?php endif; ?>
                <?php if ($formParentId > 0 && !$hasChildren): ?>
                    <input type="hidden" name="parent_order_id" value="<?= (int) $formParentId ?>">
                <?php endif; ?>

                <!-- Order Information -->
                <div class="form-section-title"><i class="bi bi-clipboard2-check-fill"></i> Order Information</div>
                <div class="form-grid-3 mb-3">
                    <div>
                        <label class="lms-label">Order No. <span class="required">*</span></label>
                        <input type="text" name="order_no" id="order_no" class="lms-control" maxlength="80" required
                               value="<?= htmlspecialchars($formOrderNo) ?>"
                               placeholder="Enter Order No."
                               title="Order No. is required">
                    </div>
                    <div>
                        <label class="lms-label">Order Type <span class="required">*</span></label>
                        <select name="order_type" id="order_type" class="lms-control js-select2" required data-placeholder="Select Order Type">
                            <option value="">Select Order Type</option>
                            <?php foreach ($orderTypeOptions as $ot): ?>
                                <option value="<?= htmlspecialchars($ot) ?>" <?= $formOrderType === $ot ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ot) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="lms-label">Site Type <span class="required">*</span></label>
                        <select name="site_type_id" id="site_type_id" class="lms-control js-select2" required data-placeholder="Select Site Type">
                            <option value="">Select Site Type</option>
                            <?php foreach ($siteTypes as $st): ?>
                                <option value="<?= (int) $st['id'] ?>" <?= $formSiteTypeId === (int) $st['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($st['site_type_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Project & Customer Details -->
                <div class="form-section-title"><i class="bi bi-building"></i> Project &amp; Customer Details</div>
                <?php
                // Manual create: Customer & Coating Shade first, then Project Name, then Project No & Qty
                $poManualCreateOrder = ($editId <= 0 && empty($isWonMode));
                ?>
                <?php if ($poManualCreateOrder): ?>
                <div class="form-grid-2 mb-3">
                    <div>
                        <label class="lms-label">Customer <span class="required">*</span></label>
                        <select name="customer_id" id="customer_id" class="lms-control js-select2" data-placeholder="Select Customer" required>
                            <option value="">Select Customer</option>
                            <?php foreach ($customers as $c): ?>
                                <option value="<?= (int) $c['id'] ?>"
                                        data-code="<?= htmlspecialchars((string) ($c['customer_code'] ?? ''), ENT_QUOTES) ?>"
                                        data-last-shade="<?= (int) ($customerLastShade[(int) $c['id']] ?? 0) ?>"
                                        data-main-order-type="<?= htmlspecialchars((string) ($customerMainOrderType[(int) $c['id']] ?? ''), ENT_QUOTES) ?>"
                                        data-main-site-type="<?= (int) ($customerMainSiteType[(int) $c['id']] ?? 0) ?>"
                                        <?= $formCustomerId === (int) $c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['customer_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="lms-label">Coating Shade <span class="required">*</span></label>
                        <select name="coating_shade_id" id="coating_shade_id" class="lms-control js-select2" data-placeholder="Select Coating Shade" required>
                            <option value="">Select Coating Shade</option>
                            <?php foreach ($coatingShades as $sh): ?>
                                <option value="<?= (int) $sh['id'] ?>" <?= $formShadeId === (int) $sh['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sh['shade_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="lms-label">Project Name <span class="required">*</span></label>
                    <input type="text" name="project_name" id="project_name" class="lms-control" required
                           value="<?= htmlspecialchars($formProjectName) ?>"
                           placeholder="Customer name (as project name)">
                </div>
                <div class="form-grid-2 mb-3">
                    <div>
                        <label class="lms-label">Project No. <span class="required">*</span></label>
                        <input type="text" name="project_no" id="project_no" class="lms-control" required
                               value="<?= htmlspecialchars($defaultProjectNo) ?>"
                               placeholder="Customer code (as project no)">
                    </div>
                    <div>
                        <label class="lms-label">Total Window Qty <span class="required">*</span></label>
                        <input type="number" name="total_window_qty" class="lms-control" required min="1"
                               value="<?= $formQty > 0 ? $formQty : '' ?>"
                               placeholder="Enter total window quantity">
                    </div>
                </div>
                <?php else: ?>
                <div class="mb-3">
                    <label class="lms-label">Project Name <span class="required">*</span></label>
                    <input type="text" name="project_name" id="project_name" class="lms-control" required
                           value="<?= htmlspecialchars($formProjectName) ?>"
                           placeholder="Customer name (as project name)">
                </div>
                <div class="form-grid-2 mb-3">
                    <div>
                        <label class="lms-label">Project No. <span class="required">*</span></label>
                        <input type="text" name="project_no" id="project_no" class="lms-control" required
                               value="<?= htmlspecialchars($defaultProjectNo) ?>"
                               placeholder="Customer code (as project no)">
                    </div>
                    <div>
                        <label class="lms-label">Total Window Qty <span class="required">*</span></label>
                        <input type="number" name="total_window_qty" class="lms-control" required min="1"
                               value="<?= $formQty > 0 ? $formQty : '' ?>"
                               placeholder="Enter total window quantity">
                    </div>
                </div>
                <div class="form-grid-2 mb-3">
                    <?php if ($isWonMode): ?>
                        <div>
                            <label class="lms-label">Lead Person / Dealer</label>
                            <input type="text" class="lms-control" readonly
                                   value="<?= htmlspecialchars($formLeadName !== '' ? $formLeadName : $leadNameAuto) ?>">
                        </div>
                    <?php else: ?>
                        <div>
                            <label class="lms-label">Customer <span class="required">*</span></label>
                            <select name="customer_id" id="customer_id" class="lms-control js-select2" data-placeholder="Select Customer" required>
                                <option value="">Select Customer</option>
                                <?php foreach ($customers as $c): ?>
                                    <option value="<?= (int) $c['id'] ?>"
                                            data-code="<?= htmlspecialchars((string) ($c['customer_code'] ?? ''), ENT_QUOTES) ?>"
                                            data-main-order-type="<?= htmlspecialchars((string) ($customerMainOrderType[(int) $c['id']] ?? ''), ENT_QUOTES) ?>"
                                            data-main-site-type="<?= (int) ($customerMainSiteType[(int) $c['id']] ?? 0) ?>"
                                            <?= $formCustomerId === (int) $c['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($c['customer_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div>
                        <label class="lms-label">Coating Shade <span class="required">*</span></label>
                        <select name="coating_shade_id" class="lms-control js-select2" data-placeholder="Select Coating Shade" required>
                            <option value="">Select Coating Shade</option>
                            <?php foreach ($coatingShades as $sh): ?>
                                <option value="<?= (int) $sh['id'] ?>" <?= $formShadeId === (int) $sh['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sh['shade_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Planning Dates -->
                <div class="form-section-title"><i class="bi bi-calendar2-week"></i> Planning Dates</div>
                <div class="form-grid-2 mb-3">
                    <div>
                        <label class="lms-label">Start Date <span class="required">*</span></label>
                        <input type="date" name="start_date" class="lms-control" min="1900-01-01" max="9999-12-31" required
                               value="<?= htmlspecialchars((string) $formStartDate) ?>">
                    </div>
                    <div>
                        <label class="lms-label">Dispatch Date <span class="required">*</span></label>
                        <input type="date" name="dispatch_date" class="lms-control" min="1900-01-01" max="9999-12-31" required
                               value="<?= htmlspecialchars((string) $formDispatchDate) ?>">
                    </div>
                </div>

                <!-- Status & Remarks -->
                <div class="form-section-title"><i class="bi bi-sliders"></i> Status &amp; Remarks</div>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="lms-label">Status</label>
                        <select name="status" class="lms-control js-select2" data-placeholder="Select Status">
                            <?php foreach (['Pending', 'Completed'] as $st): ?>
                                <option value="<?= $st ?>" <?= $formStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php $isRetailInit = (strcasecmp((string) $formOrderType, 'Retail') === 0); ?>
                    <div class="col-md-4 po-install-scope-shift" id="installationScopeWrap" style="<?= $isRetailInit ? 'display:none;' : '' ?>">
                        <label class="lms-label">Installation Scope</label>
                        <div class="po-check-field">
                            <input class="form-check-input" type="checkbox" name="installation_client_scope" id="installation_client_scope" value="1"
                                   <?= ($formInstallClientScope && !$isRetailInit) ? 'checked' : '' ?>>
                            <label class="form-check-label fw-semibold" for="installation_client_scope">Installation in Client Scope</label>
                        </div>
                    </div>

                    <div class="col-md-4" id="siliconColorWrap" style="<?= $isRetailInit ? '' : 'display:none;' ?>">
                        <label class="lms-label">Silicon Color <span class="required">*</span></label>
                        <select name="silicon_color_id" id="silicon_color_id" class="lms-control js-select2" data-placeholder="Select Silicon Color" <?= $isRetailInit ? 'required' : '' ?>>
                            <option value="">Select Silicon Color</option>
                            <?php foreach ($siliconColors as $sc): ?>
                                <option value="<?= (int) $sc['id'] ?>" <?= $formSiliconColorId === (int) $sc['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($sc['color_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if ($canSiteClearance): ?>
                    <div class="col-md-4">
                        <label class="lms-label">Site Clearance</label>
                        <div class="po-check-field">
                            <input class="form-check-input" type="checkbox" name="site_clearance" id="site_clearance" value="1"
                                   <?= $formSiteClearance ? 'checked' : '' ?>>
                            <label class="form-check-label fw-semibold" for="site_clearance">Site Clearance done</label>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <div>
                    <label class="lms-label"><?= $editId ? 'Add Remark' : 'Remark' ?></label>
                    <textarea name="remark" class="lms-control" rows="2" maxlength="2000"
                              placeholder="<?= $editId ? 'Add a new remark (optional)' : 'Enter remark (optional)' ?>"><?= htmlspecialchars($formRemark) ?></textarea>
                </div>
            </div>

            <div class="po-form-footer">
                <a href="<?= BASE_URL ?>pages/production.php" class="btn-lms btn-lms-ghost">Cancel</a>
                <button type="submit" class="btn-lms btn-lms-primary">
                    <i class="bi bi-check-lg"></i>
                    <?php
                    if ($editId) {
                        echo $isSubMode ? 'Update Sub Order' : 'Update Order';
                    } else {
                        echo $isSubMode ? 'Create Sub Order' : 'Create Production Order';
                    }
                    ?>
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
        if (!opt || !opt.value) {
            if (projName) projName.value = '';
            if (projNo) projNo.value = '';
            return;
        }
        const name = String(opt.textContent || '').trim();
        // Decode &amp; etc. so Project No shows "R3 & R7" not "R3 &amp; R7"
        const ta = document.createElement('textarea');
        ta.innerHTML = String(opt.getAttribute('data-code') || '');
        const code = String(ta.value || '').trim();
        const codeMatch = code.match(/\d{4}/);
        const code4 = codeMatch ? codeMatch[0] : code.slice(0, 4);
        if (projName) projName.value = name.toUpperCase();
        if (projNo) projNo.value = code4.toUpperCase();
    }
    const poAutoLastShade = <?= ($editId <= 0 && empty($isWonMode) && empty($isSubCreate)) ? 'true' : 'false' ?>;
    function setCoatingShadeValue(shadeId) {
        const shadeSel = document.getElementById('coating_shade_id');
        if (!shadeSel) return;
        const val = shadeId > 0 ? String(shadeId) : '';
        shadeSel.value = val;
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(shadeSel).val(val).trigger('change.select2');
        }
    }
    function syncShadeFromCustomer() {
        if (!poAutoLastShade) return;
        const cust = document.getElementById('customer_id');
        if (!cust) return;
        const opt = cust.options[cust.selectedIndex];
        if (!opt || !opt.value) {
            setCoatingShadeValue(0);
            return;
        }
        const lastShade = parseInt(String(opt.getAttribute('data-last-shade') || '0'), 10) || 0;
        setCoatingShadeValue(lastShade);
    }
    const poAutoMainOrderMeta = <?= ($editId <= 0 && empty($isSubCreate)) ? 'true' : 'false' ?>;
    function setSelectValue(sel, val) {
        if (!sel) return;
        sel.value = val;
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(sel).val(val).trigger('change');
        } else {
            sel.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }
    function syncOrderMetaFromCustomer() {
        if (!poAutoMainOrderMeta) return;
        const cust = document.getElementById('customer_id');
        if (!cust) return;
        const opt = cust.options[cust.selectedIndex];
        if (!opt || !opt.value) return;
        const mainType = String(opt.getAttribute('data-main-order-type') || '').trim();
        const mainSite = parseInt(String(opt.getAttribute('data-main-site-type') || '0'), 10) || 0;
        if (mainType !== '') {
            setSelectValue(document.getElementById('order_type'), mainType);
        }
        if (mainSite > 0) {
            setSelectValue(document.getElementById('site_type_id'), String(mainSite));
        }
    }
    document.addEventListener('DOMContentLoaded', function () {
        const cust = document.getElementById('customer_id');
        if (!cust) return;
        function onCustomerChange() {
            syncProjectFieldsFromCustomer();
            syncShadeFromCustomer();
            syncOrderMetaFromCustomer();
        }
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(cust).on('change select2:select', onCustomerChange);
        } else {
            cust.addEventListener('change', onCustomerChange);
        }
        // Create only: if customer selected and project fields empty, fill once.
        // Edit: keep saved Project Name / Project No. (do not overwrite).
        const isEdit = !!(document.querySelector('input[name="id"]') || {}).value;
        const projNo = document.getElementById('project_no');
        const projName = document.getElementById('project_name');
        const hasProj = (projNo && String(projNo.value || '').trim() !== '')
            || (projName && String(projName.value || '').trim() !== '');
        if (!isEdit && cust.value && !hasProj) {
            syncProjectFieldsFromCustomer();
        }
        const shadeSelInit = document.getElementById('coating_shade_id');
        if (poAutoLastShade && cust.value && shadeSelInit && String(shadeSelInit.value || '').trim() === '') {
            syncShadeFromCustomer();
        }
        const orderTypeInit = document.getElementById('order_type');
        const siteTypeInit = document.getElementById('site_type_id');
        if (poAutoMainOrderMeta && cust.value && (
            (orderTypeInit && String(orderTypeInit.value || '').trim() === '')
            || (siteTypeInit && String(siteTypeInit.value || '').trim() === '')
        )) {
            syncOrderMetaFromCustomer();
        }
    });
    function syncOrderTypeFields() {
        const ot = document.getElementById('order_type');
        const instWrap = document.getElementById('installationScopeWrap');
        const instChk = document.getElementById('installation_client_scope');
        const scWrap = document.getElementById('siliconColorWrap');
        const scSel = document.getElementById('silicon_color_id');
        if (!ot) return;
        const isRetail = String(ot.value || '').trim().toLowerCase() === 'retail';
        if (instWrap) instWrap.style.display = isRetail ? 'none' : '';
        if (isRetail && instChk) instChk.checked = false;
        if (scWrap) scWrap.style.display = isRetail ? '' : 'none';
        if (scSel) {
            scSel.required = isRetail;
            if (!isRetail) {
                scSel.value = '';
                if (window.jQuery && jQuery.fn.select2) {
                    jQuery(scSel).val('').trigger('change.select2');
                }
            }
        }
    }
    document.addEventListener('DOMContentLoaded', function () {
        const ot = document.getElementById('order_type');
        if (!ot) return;
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(ot).on('change select2:select', syncOrderTypeFields);
        } else {
            ot.addEventListener('change', syncOrderTypeFields);
        }
        syncOrderTypeFields();

        // Type-ahead on focused Select2 controls (e.g. Tab to Order Type -> type 'R' for Retail, Tab to Site Type -> type 'B' for Bungalow)
        let typeBuf = '';
        let typeTimer = null;
        let lastEl = null;
        document.addEventListener('keydown', function (e) {
            const selSpan = e.target && e.target.closest ? e.target.closest('#productionOrderForm .select2-selection--single') : null;
            if (!selSpan) return;
            if (e.ctrlKey || e.altKey || e.metaKey) return;
            const key = e.key || '';
            if (key.length !== 1 || !/^[a-z0-9]$/i.test(key)) return;
            const container = selSpan.closest('.select2-container');
            if (!container || container.classList.contains('select2-container--open')) return;
            const select = container.previousElementSibling;
            if (!select || select.tagName !== 'SELECT' || select.disabled) return;

            e.preventDefault();
            e.stopPropagation();

            if (lastEl !== select) {
                typeBuf = '';
                lastEl = select;
            }
            typeBuf += key.toLowerCase();
            clearTimeout(typeTimer);
            typeTimer = setTimeout(function () { typeBuf = ''; }, 700);

            const opts = Array.from(select.options).filter(o => o.value !== '' && !o.disabled);
            let match = opts.find(o => o.textContent.trim().toLowerCase().startsWith(typeBuf));
            if (!match && typeBuf.length > 1) {
                // Retry with just the latest character (or cycle if repeating same letter)
                const ch = key.toLowerCase();
                typeBuf = ch;
                const sameStarts = opts.filter(o => o.textContent.trim().toLowerCase().startsWith(ch));
                if (sameStarts.length > 1) {
                    const curIdx = sameStarts.findIndex(o => o.value === select.value);
                    match = sameStarts[(curIdx + 1) % sameStarts.length];
                } else {
                    match = sameStarts[0] || null;
                }
            }
            if (match) {
                if (window.jQuery && jQuery.fn.select2) {
                    jQuery(select).val(match.value).trigger('change');
                } else {
                    select.value = match.value;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                }
                selSpan.focus();
            }
        }, true);
    });
})();
</script>
<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
