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
$parentIdPrefill = (int) ($_GET['parent_id'] ?? 0);
$editRow = null;
$inquiryRow = null;
$parentRow = null;
$leadNameAuto = '';
$isWonMode = false;
$isSubMode = false;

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
        if ($orderType === '') {
            throw new Exception('Please select Order Type.');
        }
        if (!in_array($orderType, $allowedOrderTypes, true)) {
            throw new Exception('Invalid Order Type.');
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
        }
        $orderNoDb = $orderNo;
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

        // New main order: if this customer already has a main order → must create as sub-order
        if ($saveId <= 0 && !$parentOrderIdDb && $customerId) {
            $stExist = $pdo->prepare("
                SELECT id, order_no, project_no, project_name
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
                $parentNo = trim((string) ($existingMain['order_no'] ?? ''));
                if ($parentNo === '') {
                    $parentNo = '#' . $existId;
                }
                $suggestedSub = nextSubProductionOrderNo($pdo, $existId);
                // Keep filled form data for sub-order create screen
                $_SESSION['_po_create_draft'] = [
                    'project_name' => $projectName,
                    'project_no' => $projectNo,
                    'site_type_id' => $siteTypeId,
                    'order_type' => $orderType,
                    'total_window_qty' => $totalWindowQty,
                    'customer_id' => (int) $customerId,
                    'coating_shade_id' => (int) ($coatingShadeId ?: 0),
                    'start_date' => $startDate,
                    'dispatch_date' => $dispatchDate,
                    'status' => $status,
                    'site_clearance' => !empty($_POST['site_clearance']) ? 1 : 0,
                    'remark' => trim((string) ($_POST['remark'] ?? '')),
                    'order_no' => $suggestedSub,
                ];
                setFlash(
                    'danger',
                    'This customer already has Order No. ' . $parentNo
                    . '. Please create as sub-order ' . $suggestedSub . '.'
                );
                redirect('pages/production_order_create.php?parent_id=' . $existId);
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
            // Keep existing parent link unless this edit is a sub (hidden parent_order_id posted)
            if (array_key_exists('parent_order_id', $_POST)) {
                $pdo->prepare("UPDATE production_orders SET parent_order_id = ? WHERE id = ?")
                    ->execute([$parentOrderIdDb, $saveId]);
            }
            $wasSub = $parentOrderIdDb || ((int) ($editRow['parent_order_id'] ?? 0) > 0);
            setFlash('success', $wasSub ? 'Sub order updated.' : 'Production order updated.');
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO production_orders
                    (project_no, project_name, site_type_id, order_no, order_type, parent_order_id, total_window_qty, inquiry_id, customer_id, lead_name,
                     coating_shade_id, start_date, dispatch_date, status, site_clearance, remark, is_active, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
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
            setFlash('success', $parentOrderIdDb ? 'Sub order created.' : 'Production order created.');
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
                'start_date' => $startDate ?? '',
                'dispatch_date' => $dispatchDate ?? '',
                'status' => $status ?? 'Pending',
                'site_clearance' => !empty($_POST['site_clearance']) ? 1 : 0,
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
$coatingShades = $pdo->query("SELECT id, shade_name FROM coating_shades WHERE is_active = 1 ORDER BY shade_name")->fetchAll(PDO::FETCH_ASSOC);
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
// Project Name = customer name; Project No = customer code
$customerNameForProject = '';
$customerCodeForProject = '';
if ($formCustomerId > 0) {
    $cstPn = $pdo->prepare("SELECT customer_name, customer_code FROM customers WHERE id = ? LIMIT 1");
    $cstPn->execute([$formCustomerId]);
    $custPnRow = $cstPn->fetch(PDO::FETCH_ASSOC) ?: [];
    $customerNameForProject = trim(html_entity_decode((string) ($custPnRow['customer_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $customerCodeForProject = trim(html_entity_decode((string) ($custPnRow['customer_code'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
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
$formShadeId = $poDraft
    ? (int) ($poDraft['coating_shade_id'] ?? 0)
    : ($isSubCreate ? 0 : (int) ($editRow['coating_shade_id'] ?? 0));
$formStartDate = $poDraft
    ? (string) ($poDraft['start_date'] ?? '')
    : ($isSubCreate ? '' : (string) ($editRow['start_date'] ?? ''));
$formDispatchDate = $poDraft
    ? (string) ($poDraft['dispatch_date'] ?? '')
    : ($isSubCreate ? '' : (string) ($editRow['dispatch_date'] ?? ''));
$formSiteClearance = $poDraft
    ? (!empty($poDraft['site_clearance']))
    : ((int) ($editRow['site_clearance'] ?? 0) === 1);
$formRemark = $poDraft ? trim((string) ($poDraft['remark'] ?? '')) : ''; // draft keeps remark; else add-new blank
$canSiteClearance = canManageSiteClearance($pdo);
$formSiteTypeId = $poDraft
    ? (int) ($poDraft['site_type_id'] ?? 0)
    : ($isSubCreate
        ? 0
        : (int) ($editRow['site_type_id'] ?? ($inquiryRow['site_type_id'] ?? 0)));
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
$orderTypeOptions = ['Project', 'Retail'];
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
                <?php elseif ($isSubMode && $parentRow): ?>
                    <p class="text-muted mb-0 small">
                        Under parent
                        <strong><?= htmlspecialchars(trim(html_entity_decode((string) ($parentRow['project_no'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: ('#' . (int) $parentRow['id'])) ?></strong>
                        — <?= htmlspecialchars(html_entity_decode((string) ($parentRow['project_name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>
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
                <?php if ($formParentId > 0 && !$hasChildren): ?>
                    <input type="hidden" name="parent_order_id" value="<?= (int) $formParentId ?>">
                <?php endif; ?>

                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label text-muted small fw-bold">Order No. <span class="text-danger">*</span></label>
                        <input type="text" name="order_no" class="form-control" maxlength="80" required
                               value="<?= htmlspecialchars($formOrderNo) ?>"
                               placeholder="Enter Order No."
                               title="Order No. is required">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label text-muted small fw-bold">Order Type <span class="text-danger">*</span></label>
                        <select name="order_type" class="form-select js-select2" required data-placeholder="Select Order Type">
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
        if (projName) projName.value = name.toUpperCase();
        if (projNo) projNo.value = code.toUpperCase();
    }
    document.addEventListener('DOMContentLoaded', function () {
        const cust = document.getElementById('customer_id');
        if (!cust) return;
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(cust).on('change select2:select', syncProjectFieldsFromCustomer);
        } else {
            cust.addEventListener('change', syncProjectFieldsFromCustomer);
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
    });
})();
</script>
<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
