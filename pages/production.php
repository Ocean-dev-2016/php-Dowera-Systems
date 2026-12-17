<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

$isAjaxLive = isset($_GET['ajax']) && $_GET['ajax'] === 'planning_live';
$isAjaxQuickVendor = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'quick_glass_vendor'));
$isAjaxSiteClearance = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'toggle_site_clearance'));
$isAjaxOrderRemark = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'save_order_remark'));
$isAjaxOrderSchedule = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'update_order_schedule'));
$isAjaxPost = ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['update_planning', 'quick_glass_vendor', 'toggle_site_clearance', 'save_order_remark', 'update_order_schedule'], true) && (!empty($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || $isAjaxQuickVendor || $isAjaxSiteClearance || $isAjaxOrderRemark || $isAjaxOrderSchedule));

// Lead Person: update coating shade + start/end (dispatch) dates on own orders
if ($isAjaxOrderSchedule) {
    header('Content-Type: application/json');
    try {
        ensureProductionOrdersSchema($pdo);
        ensureRawMaterialPlanners($pdo);
        if (!empty($_SESSION['user_id'])) {
            loadUserPermissions($pdo, (int) $_SESSION['user_id']);
        }
        $roleSlug = (string) ($_SESSION['role_slug'] ?? '');
        $isAdminSched = in_array($roleSlug, ['super_admin', 'admin'], true);
        $isSalesSched = ($roleSlug === 'sales_executive');
        if (!$isAdminSched && !$isSalesSched) {
            echo json_encode(['ok' => false, 'msg' => 'Not allowed.']);
            exit;
        }
        if (!can('production', 'view')) {
            echo json_encode(['ok' => false, 'msg' => 'You are not allowed to do this.']);
            exit;
        }
        $oid = (int) ($_POST['order_id'] ?? 0);
        if ($oid <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Production order is required.']);
            exit;
        }
        $st = $pdo->prepare("SELECT id, inquiry_id, lead_name FROM production_orders WHERE id = ? LIMIT 1");
        $st->execute([$oid]);
        $ord = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ord) {
            echo json_encode(['ok' => false, 'msg' => 'Production order not found.']);
            exit;
        }
        if ($isSalesSched) {
            $uid = (int) ($_SESSION['user_id'] ?? 0);
            $uname = trim((string) ($_SESSION['username'] ?? ''));
            $nname = trim((string) ($_SESSION['name'] ?? ''));
            $allowed = false;
            $inqId = (int) ($ord['inquiry_id'] ?? 0);
            if ($inqId > 0) {
                $chk = $pdo->prepare("SELECT assigned_to FROM inquiries WHERE id = ? LIMIT 1");
                $chk->execute([$inqId]);
                $allowed = ((int) $chk->fetchColumn() === $uid);
            }
            if (!$allowed) {
                $lead = trim((string) ($ord['lead_name'] ?? ''));
                $allowed = ($lead !== '' && (
                    strcasecmp($lead, $nname) === 0 || strcasecmp($lead, $uname) === 0
                ));
            }
            if (!$allowed) {
                echo json_encode(['ok' => false, 'msg' => 'You can only update your own lead projects.']);
                exit;
            }
        }
        $shadeId = (int) ($_POST['coating_shade_id'] ?? 0);
        $startDate = trim((string) ($_POST['start_date'] ?? ''));
        $endDate = trim((string) ($_POST['dispatch_date'] ?? ''));
        if ($shadeId <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Please select Coating Shade.']);
            exit;
        }
        $sh = $pdo->prepare("SELECT id, shade_name FROM coating_shades WHERE id = ? AND is_active = 1 LIMIT 1");
        $sh->execute([$shadeId]);
        $shadeRow = $sh->fetch(PDO::FETCH_ASSOC);
        if (!$shadeRow) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid Coating Shade.']);
            exit;
        }
        if ($startDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            echo json_encode(['ok' => false, 'msg' => 'Start Date is required.']);
            exit;
        }
        if ($endDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            echo json_encode(['ok' => false, 'msg' => 'End / Dispatch Date is required.']);
            exit;
        }
        if (strtotime($endDate) < strtotime($startDate)) {
            echo json_encode(['ok' => false, 'msg' => 'End Date cannot be before Start Date.']);
            exit;
        }
        $pdo->prepare("UPDATE production_orders SET coating_shade_id = ?, start_date = ?, dispatch_date = ? WHERE id = ?")
            ->execute([$shadeId, $startDate, $endDate, $oid]);
        echo json_encode([
            'ok' => true,
            'order_id' => $oid,
            'coating_shade_id' => $shadeId,
            'coating_shade_name' => (string) ($shadeRow['shade_name'] ?? ''),
            'start_date' => $startDate,
            'dispatch_date' => $endDate,
            'start_label' => date('d M Y', strtotime($startDate)),
            'dispatch_label' => date('d M Y', strtotime($endDate)),
            'msg' => 'Schedule saved.',
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Append order remark (any production user); admin/all see full list
if ($isAjaxOrderRemark) {
    header('Content-Type: application/json');
    try {
        ensureProductionOrdersSchema($pdo);
        ensureProductionOrderRemarksSchema($pdo);
        if (!can('production', 'view')) {
            echo json_encode(['ok' => false, 'msg' => 'You are not allowed to do this.']);
            exit;
        }
        $oid = (int) ($_POST['order_id'] ?? 0);
        if ($oid <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Production order is required.']);
            exit;
        }
        $remark = trim((string) ($_POST['remark'] ?? ''));
        if ($remark === '') {
            echo json_encode(['ok' => false, 'msg' => 'Remark is required.']);
            exit;
        }
        if (strlen($remark) > 2000) {
            echo json_encode(['ok' => false, 'msg' => 'Remark cannot exceed 2000 characters.']);
            exit;
        }
        $chk = $pdo->prepare("SELECT id FROM production_orders WHERE id = ? LIMIT 1");
        $chk->execute([$oid]);
        if (!(int) $chk->fetchColumn()) {
            echo json_encode(['ok' => false, 'msg' => 'Production order not found.']);
            exit;
        }
        $uid = (int) ($_SESSION['user_id'] ?? 0) ?: null;
        $pdo->prepare("INSERT INTO production_order_remarks (production_order_id, remark, created_by) VALUES (?, ?, ?)")
            ->execute([$oid, $remark, $uid]);
        $rid = (int) $pdo->lastInsertId();
        // Keep latest text on order for quick display / edit form
        $pdo->prepare("UPDATE production_orders SET remark = ? WHERE id = ?")->execute([$remark, $oid]);
        $byName = trim((string) ($_SESSION['name'] ?? '')) ?: trim((string) ($_SESSION['username'] ?? '')) ?: 'User';
        echo json_encode([
            'ok' => true,
            'order_id' => $oid,
            'remark' => [
                'id' => $rid,
                'remark' => $remark,
                'by' => $byName,
                'at' => date('d M Y, h:i A'),
            ],
            'msg' => 'Remark added.',
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Marshal / Super Admin: Site Clearance checkbox
if ($isAjaxSiteClearance) {
    header('Content-Type: application/json');
    try {
        ensureProductionOrdersSchema($pdo);
        if (!canManageSiteClearance($pdo)) {
            echo json_encode(['ok' => false, 'msg' => 'Only Marshal / Admin can update Site Clearance.']);
            exit;
        }
        $oid = (int) ($_POST['order_id'] ?? 0);
        if ($oid <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Production order is required.']);
            exit;
        }
        $chk = $pdo->prepare("SELECT id, site_clearance FROM production_orders WHERE id = ? LIMIT 1");
        $chk->execute([$oid]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'msg' => 'Production order not found.']);
            exit;
        }
        $newVal = !empty($_POST['site_clearance']) && (string) $_POST['site_clearance'] !== '0' ? 1 : 0;
        // If client sent explicit value use it; else toggle
        if (!isset($_POST['site_clearance'])) {
            $newVal = ((int) ($row['site_clearance'] ?? 0) === 1) ? 0 : 1;
        }
        $pdo->prepare("UPDATE production_orders SET site_clearance = ? WHERE id = ?")->execute([$newVal, $oid]);
        echo json_encode([
            'ok' => true,
            'order_id' => $oid,
            'site_clearance' => $newVal,
            'msg' => $newVal ? 'Site Clearance marked.' : 'Site Clearance unmarked.',
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Quick add glass vendor (Jyoti modal)
if ($isAjaxQuickVendor) {
    header('Content-Type: application/json');
    try {
        ensureGlassVendorsSchema($pdo);
        if (!can('glass_vendors', 'add') && !can('production', 'edit') && !canUpdatePlanningType($pdo, 'glass_order')) {
            echo json_encode(['ok' => false, 'msg' => 'You are not allowed to do this.']);
            exit;
        }
        $name = trim((string) ($_POST['vendor_name'] ?? ''));
        $contactPerson = trim((string) ($_POST['contact_person'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        if ($name === '') {
            echo json_encode(['ok' => false, 'msg' => 'Vendor name is required.']);
            exit;
        }
        $dup = $pdo->prepare("SELECT id, vendor_name FROM glass_vendors WHERE LOWER(vendor_name) = LOWER(?) LIMIT 1");
        $dup->execute([$name]);
        $existing = $dup->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int) ($pdo->query("SELECT is_active FROM glass_vendors WHERE id=" . (int) $existing['id'])->fetchColumn() ?: 0) !== 1) {
                $pdo->prepare("UPDATE glass_vendors SET is_active=1 WHERE id=?")->execute([(int) $existing['id']]);
            }
            echo json_encode(['ok' => true, 'id' => (int) $existing['id'], 'vendor_name' => (string) $existing['vendor_name'], 'msg' => 'Vendor already exists.']);
            exit;
        }
        $pdo->prepare("INSERT INTO glass_vendors (vendor_name, contact_person, phone, address, is_active, created_by) VALUES (?, ?, ?, ?, 1, ?)")
            ->execute([
                sanitize($name),
                $contactPerson !== '' ? sanitize($contactPerson) : null,
                $phone !== '' ? sanitize($phone) : null,
                $address !== '' ? sanitize($address) : null,
                (int) ($_SESSION['user_id'] ?? 0) ?: null
            ]);
        $newId = (int) $pdo->lastInsertId();
        echo json_encode(['ok' => true, 'id' => $newId, 'vendor_name' => $name, 'msg' => 'Vendor added.']);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Fast AJAX path: skip heavy schema/seed work
if ($isAjaxLive) {
    header('Content-Type: application/json');
    if (!can('production', 'view')) {
        echo json_encode(['ok' => false, 'rows' => [], 'msg' => 'You are not allowed to view this.']);
        exit;
    }
    ensureProductionPlanningExtraCols($pdo);
    ensureGlassVendorsSchema($pdo);
    $orderIdsRaw = trim((string) ($_GET['order_ids'] ?? ''));
    $orderIds = [];
    if ($orderIdsRaw !== '') {
        foreach (explode(',', $orderIdsRaw) as $oid) {
            $oid = (int) $oid;
            if ($oid > 0) $orderIds[] = $oid;
        }
        $orderIds = array_values(array_unique($orderIds));
    }
    $withHistory = (int) ($_GET['with_history'] ?? 0) === 1;
    [$isAdminAjax, $ajaxMappedTypes] = getUserPlanningAccess($pdo);
    $ajaxVisibleTypes = $isAdminAjax
        ? []
        : array_values(array_unique(array_merge($ajaxMappedTypes, planningSharedViewTypes())));
    $ajaxTypeFilter = '';
    if (!$isAdminAjax && $ajaxVisibleTypes) {
        $inList = implode(',', array_map(static fn($t) => $pdo->quote($t), $ajaxVisibleTypes));
        $ajaxTypeFilter = " AND planning_type IN ($inList) ";
    }
    try {
        if ($orderIds) {
            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            $st = $pdo->prepare("
                SELECT production_order_id, planning_type, status_id, measured_qty, status_date, complete_date,
                       plant_qty, site_qty, vendor_id, estimation_no, remark, frame_lifting, glass_lifting, pending_side, updated_by, updated_at
                FROM production_order_planning
                WHERE production_order_id IN ($ph)
                $ajaxTypeFilter
            ");
            $st->execute($orderIds);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rows = $pdo->query("
                SELECT production_order_id, planning_type, status_id, measured_qty, status_date, complete_date,
                       plant_qty, site_qty, vendor_id, estimation_no, remark, frame_lifting, glass_lifting, pending_side, updated_by, updated_at
                FROM production_order_planning
                WHERE 1=1
                $ajaxTypeFilter
                ORDER BY id DESC
                LIMIT 120
            ")->fetchAll(PDO::FETCH_ASSOC);
        }

        $lookups = productionPlanningLookupMaps($pdo, $rows);

        $histMap = [];
        if ($withHistory && $orderIds) {
            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            $typeSql = '';
            if (!$isAdminAjax && $ajaxVisibleTypes) {
                $inList = implode(',', array_map(static fn($t) => $pdo->quote($t), $ajaxVisibleTypes));
                $typeSql = " AND planning_type IN ($inList) ";
            }
            $histStmt = $pdo->prepare("
                SELECT production_order_id, planning_type, old_status_name, new_status_name, created_at, changed_by
                FROM production_planning_history
                WHERE production_order_id IN ($ph)
                $typeSql
                ORDER BY id DESC
                LIMIT 100
            ");
            $histStmt->execute($orderIds);
            $histRows = $histStmt->fetchAll(PDO::FETCH_ASSOC);
            $histUserIds = [];
            foreach ($histRows as $hr) {
                $cuid = (int) ($hr['changed_by'] ?? 0);
                if ($cuid > 0) $histUserIds[$cuid] = $cuid;
            }
            $histUsers = [];
            if ($histUserIds) {
                $phU = implode(',', array_fill(0, count($histUserIds), '?'));
                $uSt = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($phU)");
                $uSt->execute(array_values($histUserIds));
                foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $histUsers[(int) $ur['id']] = $ur;
                }
            }
            foreach ($histRows as $hr) {
                $oid = (int) $hr['production_order_id'];
                $ptype = (string) $hr['planning_type'];
                if (!isset($histMap[$oid][$ptype])) $histMap[$oid][$ptype] = [];
                if (count($histMap[$oid][$ptype]) >= 5) continue;
                $cuid = (int) ($hr['changed_by'] ?? 0);
                $uby = trim((string) ($histUsers[$cuid]['name'] ?? '')) ?: trim((string) ($histUsers[$cuid]['username'] ?? '')) ?: '—';
                $histMap[$oid][$ptype][] = [
                    'from' => (string) ($hr['old_status_name'] ?? ''),
                    'to' => (string) ($hr['new_status_name'] ?? ''),
                    'by' => $uby,
                    'at' => !empty($hr['created_at']) ? date('d M Y, h:i A', strtotime($hr['created_at'])) : '—',
                ];
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $oid = (int) $r['production_order_id'];
            $ptype = (string) $r['planning_type'];
            $sid = (int) ($r['status_id'] ?? 0);
            $uid = (int) ($r['updated_by'] ?? 0);
            $vid = (int) ($r['vendor_id'] ?? 0);
            $statusName = $sid > 0 ? (string) ($lookups['status'][$sid] ?? '') : '';
            $userName = (string) ($lookups['user'][$uid]['name'] ?? '');
            $userUsername = (string) ($lookups['user'][$uid]['username'] ?? '');
            $vendorName = $vid > 0 ? (string) ($lookups['vendor'][$vid] ?? '') : '';
            $windowQty = (int) ($lookups['window'][$oid] ?? 0);
            $by = trim($userName) ?: trim($userUsername);
            $plantQtyAjax = isset($r['plant_qty']) && $r['plant_qty'] !== null && $r['plant_qty'] !== '' ? (int) $r['plant_qty'] : null;
            $siteQtyAjax = isset($r['site_qty']) && $r['site_qty'] !== null && $r['site_qty'] !== '' ? (int) $r['site_qty'] : null;
            $statusTxt = trim($statusName) !== '' ? trim($statusName) : 'Not set';
            if ($ptype === 'glass_type_plant_site' && ($plantQtyAjax !== null || $siteQtyAjax !== null)) {
                $statusPartsAjax = ['Plant ' . (int) ($plantQtyAjax ?? 0), 'Site ' . (int) ($siteQtyAjax ?? 0)];
                if (!empty($r['status_date'])) {
                    $statusPartsAjax[] = 'Plant Exp ' . date('d M Y', strtotime($r['status_date']));
                }
                if (!empty($r['complete_date'])) {
                    $statusPartsAjax[] = 'Site Exp ' . date('d M Y', strtotime($r['complete_date']));
                }
                $statusTxt = implode(' · ', $statusPartsAjax);
            } elseif ($ptype === 'expected_completion' && !empty($r['status_date'])) {
                $statusTxt = date('d M Y', strtotime($r['status_date']));
            } elseif ($ptype === 'dispatch' && trim($statusName) !== '') {
                $statusTxt = trim($statusName);
                if (!empty($r['status_date'])) {
                    $statusTxt .= ' · ' . date('d M Y', strtotime($r['status_date']));
                }
            } elseif ($ptype === 'installation') {
                $frameAjax = trim((string) ($r['frame_lifting'] ?? ''));
                $glassAjax = trim((string) ($r['glass_lifting'] ?? ''));
                $pendSideAjax = trim((string) ($r['pending_side'] ?? ''));
                $partsAjax = [];
                if ($frameAjax !== '') {
                    $partsAjax[] = 'Frame ' . $frameAjax;
                }
                if ($glassAjax !== '') {
                    $partsAjax[] = 'Glass ' . $glassAjax;
                }
                if (isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                    $compAjax = (int) $r['measured_qty'];
                    $pendAjax = max(0, $windowQty - $compAjax);
                    $partsAjax[] = 'Completed ' . $compAjax;
                    $pendLabel = 'Pending ' . $pendAjax;
                    if ($pendAjax > 0 && $pendSideAjax === 'client') {
                        $pendLabel .= ' (Client side)';
                    } elseif ($pendAjax > 0 && $pendSideAjax === 'own') {
                        $pendLabel .= ' (Own side)';
                    }
                    $partsAjax[] = $pendLabel;
                }
                if ($partsAjax) {
                    $statusTxt = implode(' · ', $partsAjax);
                }
            } elseif ($ptype === 'glass_received' && trim($statusName) !== '') {
                $statusTxt = trim($statusName);
                $grPlant = isset($r['plant_qty']) && $r['plant_qty'] !== null && $r['plant_qty'] !== '' ? (int) $r['plant_qty'] : null;
                $grSite = isset($r['site_qty']) && $r['site_qty'] !== null && $r['site_qty'] !== '' ? (int) $r['site_qty'] : null;
                if ($grPlant !== null || $grSite !== null) {
                    $statusTxt .= ' · Plant ' . (int) ($grPlant ?? 0) . ' · Site ' . (int) ($grSite ?? 0);
                } elseif (isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                    $statusTxt .= ' · QTY ' . (int) $r['measured_qty'];
                }
            } elseif ($ptype === 'final_measurement' && isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                $compAjax = (int) $r['measured_qty'];
                $pendAjax = max(0, $windowQty - $compAjax);
                if (strtolower(trim($statusName)) === 'partial') {
                    $statusTxt = 'Partial · Measured ' . $compAjax . ' · Pending ' . $pendAjax;
                } elseif (trim($statusName) !== '') {
                    $statusTxt = trim($statusName) . ' · Qty ' . $compAjax;
                }
            } elseif ($ptype === 'glass_order' && trim($statusName) !== '') {
                $parts = [trim($statusName)];
                if (!empty($r['status_date'])) $parts[] = date('d M Y', strtotime($r['status_date']));
                if ($vendorName !== '') $parts[] = $vendorName;
                if (trim((string) ($r['estimation_no'] ?? '')) !== '') $parts[] = 'Est ' . trim((string) $r['estimation_no']);
                $statusTxt = implode(' · ', $parts);
            }
            $ajaxUserId = (int) ($_SESSION['user_id'] ?? 0);
            $remarkRaw = trim((string) ($r['remark'] ?? ''));
            $canSeeRemarkAjax = $remarkRaw !== '' && ($isAdminAjax || ($uid > 0 && $uid === $ajaxUserId));
            $item = [
                'order_id' => $oid,
                'planning_type' => $ptype,
                'status_id' => $sid,
                'status' => $statusTxt,
                'measured_qty' => isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '' ? (int) $r['measured_qty'] : null,
                'status_date' => !empty($r['status_date']) ? date('Y-m-d', strtotime($r['status_date'])) : '',
                'status_date_disp' => !empty($r['status_date']) ? date('d M Y', strtotime($r['status_date'])) : '',
                'complete_date' => !empty($r['complete_date']) ? date('Y-m-d', strtotime($r['complete_date'])) : '',
                'complete_date_disp' => !empty($r['complete_date']) ? date('d M Y', strtotime($r['complete_date'])) : '',
                'plant_qty' => $plantQtyAjax,
                'site_qty' => $siteQtyAjax,
                'frame_lifting' => trim((string) ($r['frame_lifting'] ?? '')),
                'glass_lifting' => trim((string) ($r['glass_lifting'] ?? '')),
                'pending_side' => trim((string) ($r['pending_side'] ?? '')),
                'vendor_id' => $vid > 0 ? $vid : null,
                'vendor_name' => $vendorName,
                'estimation_no' => trim((string) ($r['estimation_no'] ?? '')),
                'remark' => $canSeeRemarkAjax ? $remarkRaw : '',
                'updated_by_id' => $uid,
                'by' => $by,
                'at' => !empty($r['updated_at']) ? date('d M Y, h:i A', strtotime($r['updated_at'])) : '',
            ];
            if ($ptype === 'installation') {
                $item['window_qty'] = $windowQty;
                if (isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                    $item['completed_qty'] = (int) $r['measured_qty'];
                    $item['pending_qty'] = max(0, $windowQty - $item['completed_qty']);
                }
            }
            if ($ptype === 'final_measurement') {
                $item['status_name'] = trim($statusName);
                $item['window_qty'] = $windowQty;
                if (isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                    $item['pending_qty'] = max(0, $windowQty - (int) $r['measured_qty']);
                }
            }
            if ($withHistory) {
                $item['history'] = $histMap[$oid][$ptype] ?? [];
            }
            $out[] = $item;
        }
        echo json_encode(['ok' => true, 'rows' => $out, 'ts' => time()]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'rows' => [], 'msg' => $e->getMessage()]);
    }
    exit;
}

if (!$isAjaxPost) {
    ensureProductionPermissions($pdo);
    ensureProductionOrdersSchema($pdo);
    ensureProductionOrderRemarksSchema($pdo);
    ensureProductionPlanningSchema($pdo);
    ensureRawMaterialPlanners($pdo);
    ensureGlassVendorsSchema($pdo);

    if (empty($_SESSION['_coating_shades_ready'])) {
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
        $_SESSION['_coating_shades_ready'] = 1;
    }

    // Refresh role/permissions once per session (or when missing)
    if (!empty($_SESSION['user_id']) && empty($_SESSION['_prod_perm_loaded'])) {
        $ru = $pdo->prepare("SELECT role_id FROM users WHERE id = ? LIMIT 1");
        $ru->execute([(int) $_SESSION['user_id']]);
        $uRoleId = (int) ($ru->fetchColumn() ?: 0);
        if ($uRoleId > 0) {
            $rStmt = $pdo->prepare("SELECT role_slug, role_name FROM roles WHERE id = ? LIMIT 1");
            $rStmt->execute([$uRoleId]);
            $roleRow = $rStmt->fetch(PDO::FETCH_ASSOC);
            if ($roleRow) {
                $_SESSION['role_id'] = $uRoleId;
                $_SESSION['role_slug'] = $roleRow['role_slug'];
                $_SESSION['role'] = $roleRow['role_slug'];
                $_SESSION['role_name'] = $roleRow['role_name'];
            }
        }
        loadUserPermissions($pdo, (int) $_SESSION['user_id']);
        $_SESSION['_prod_perm_loaded'] = 1;
    }
}

requirePermission('production', 'view');

/**
 * Compare planned production_orders.dispatch_date vs actual Dispatch stage date.
 * @return array{label:string,tone:string}|null
 */
if (!function_exists('productionDispatchTiming')) {
    function productionDispatchTiming(?string $plannedDate, ?string $actualDate = null): ?array
    {
        $plannedDate = trim((string) $plannedDate);
        if ($plannedDate === '') {
            return null;
        }
        $plannedTs = strtotime(date('Y-m-d', strtotime($plannedDate)));
        if ($plannedTs === false) {
            return null;
        }
        $dayWord = static function (int $n): string {
            $n = abs($n);
            return $n . ' ' . ($n === 1 ? 'day' : 'days');
        };
        $actualDate = trim((string) $actualDate);
        if ($actualDate !== '') {
            $actualTs = strtotime(date('Y-m-d', strtotime($actualDate)));
            if ($actualTs === false) {
                return null;
            }
            $diff = (int) round(($actualTs - $plannedTs) / 86400);
            if ($diff < 0) {
                return ['label' => 'Early ' . $dayWord($diff), 'tone' => 'early'];
            }
            if ($diff > 0) {
                return ['label' => 'Late ' . $dayWord($diff), 'tone' => 'late'];
            }
            return ['label' => 'On time', 'tone' => 'ontime'];
        }
        $todayTs = strtotime(date('Y-m-d'));
        $diff = (int) round(($plannedTs - $todayTs) / 86400);
        if ($diff > 0) {
            return ['label' => 'Due in ' . $dayWord($diff), 'tone' => 'due'];
        }
        if ($diff < 0) {
            return ['label' => 'Overdue ' . $dayWord($diff), 'tone' => 'overdue'];
        }
        return ['label' => 'Due today', 'tone' => 'due'];
    }
}

$pageTitle = 'Production Orders';
$activeNav = 'production';
$isAdminRole = in_array((string) ($_SESSION['role_slug'] ?? ''), ['super_admin', 'admin'], true);
unset($_SESSION['_po_order_created'], $_SESSION['_sub_order_created']);
$isSalesLead = ((string) ($_SESSION['role_slug'] ?? '') === 'sales_executive');
$canAdd = $isAdminRole && can('production', 'add');
$canEdit = $isAdminRole && can('production', 'edit');
$canDelete = $isAdminRole && can('production', 'delete');
$canEditOrderSchedule = $isAdminRole || $isSalesLead;
$isSuperAdmin = (($_SESSION['role_slug'] ?? '') === 'super_admin');
$canSiteClearance = canManageSiteClearance($pdo);
[$isAdminView, $mappedPlanningTypes] = getUserPlanningAccess($pdo);
// Staff: pending own stages → bell notification (replaces popup)
if (!$isAdminView && !empty($_SESSION['user_id'])) {
    try {
        $forcePending = !empty($_SESSION['_force_pending_entry_notif']);
        ensurePendingProductionEntryNotifications($pdo, (int) $_SESSION['user_id'], $forcePending);
        if ($forcePending) {
            unset($_SESSION['_force_pending_entry_notif']);
        }
    } catch (Throwable $e) {
    }
}
$sharedViewTypes = planningSharedViewTypes();
$visiblePlanningTypes = $isAdminView
    ? null // all
    : array_values(array_unique(array_merge($mappedPlanningTypes, $sharedViewTypes)));

$planningColumns = [
    'raw_material' => 'Raw Material Planning',
    'hardware' => 'Hardware Planning',
    'measurement_inform' => 'Informing to take Measurements',
    'final_measurement' => 'Final Measurement Status & Date',
    'final_production_approval' => 'Final Production Approval',
    'final_production_size' => 'Final Production Size',
    'production_report_print' => 'Production Report Print',
    'production_report_cross_check' => 'Production Report Cross check',
    'production_planning_report' => 'Production Planning as per Report',
    'plited_integrated_order' => 'Plited & Integrated Order Status',
    'material_coating' => 'Material Coating',
    'hardware_status' => 'Hardware Status',
    'glass_order_intimation' => 'Glass Order Intimation status',
    'glass_type_plant_site' => 'Glass Type / Ordered Qty / Exp. Delivery',
    'glass_order' => 'Glass Order Status',
    'glass_received' => 'Glass received Status',
    'fabrication' => 'Fabrication',
    'expected_completion' => 'Expected Completion Date',
    'quality_check' => 'Quality Check',
    'packing' => 'Packing',
    'dispatch' => 'Dispatch Status & Date',
    'installation' => 'Installation / Frame & Glass Lifting',
];
$dateOnlyStages = ['final_production_size', 'production_report_print', 'production_report_cross_check'];
$dispatchGateStages = ['installation'];
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
$canUpdatePlanning = [];
foreach ($planningColumns as $ptype => $plabel) {
    $canUpdatePlanning[$ptype] = canUpdatePlanningType($pdo, $ptype);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'delete') {
        if (!$isAdminRole) {
            setFlash('danger', 'Only admin can delete production orders.');
            redirect('pages/production.php');
        }
        requirePermission('production', 'delete');
        try {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception('Invalid order.');
            }
            $delIds = [$id];
            $stKids = $pdo->prepare("SELECT id FROM production_orders WHERE parent_order_id = ?");
            $stKids->execute([$id]);
            foreach ($stKids->fetchAll(PDO::FETCH_COLUMN) ?: [] as $kidId) {
                $kidId = (int) $kidId;
                if ($kidId > 0) {
                    $delIds[] = $kidId;
                }
            }
            $delIds = array_values(array_unique($delIds));
            $phDel = implode(',', array_fill(0, count($delIds), '?'));
            $pdo->prepare("DELETE FROM production_order_planning WHERE production_order_id IN ($phDel)")->execute($delIds);
            $pdo->prepare("DELETE FROM production_planning_history WHERE production_order_id IN ($phDel)")->execute($delIds);
            try {
                $pdo->prepare("DELETE FROM production_order_remarks WHERE production_order_id IN ($phDel)")->execute($delIds);
            } catch (Throwable $eR) {
            }
            $pdo->prepare("DELETE FROM production_orders WHERE id IN ($phDel)")->execute($delIds);
            setFlash('success', 'Production order deleted.');
        } catch (Throwable $e) {
            setFlash('danger', 'Error: ' . $e->getMessage());
        }
        redirect('pages/production.php');
    }

    if ($action === 'update_planning') {
        $orderId = (int) ($_POST['production_order_id'] ?? 0);
        $type = trim((string) ($_POST['planning_type'] ?? 'raw_material'));
        $statusId = (int) ($_POST['status_id'] ?? 0);
        $userId = (int) ($_SESSION['user_id'] ?? 0);

        try {
            if (!canUpdatePlanningType($pdo, $type, $userId)) {
                throw new Exception('You are not allowed to update this planning status.');
            }
            // Size / Print stages unlock only after Final Production Approval entry
            // Super admin may bypass stage gates (UI already unlocks for them)
            $bypassGates = (($_SESSION['role_slug'] ?? '') === 'super_admin');
            // Gautam Final Measurement unlocks only after Marshal/Lead Informing to take Measurements
            if (!$bypassGates && $type === 'final_measurement') {
                $miChk = $pdo->prepare("SELECT status_id FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'measurement_inform' AND status_id IS NOT NULL LIMIT 1");
                $miChk->execute([$orderId]);
                if (!(int) $miChk->fetchColumn()) {
                    throw new Exception('Informing to take Measurements must be set before Final Measurement entry.');
                }
            }
            if (!$bypassGates && in_array($type, ['final_production_size', 'production_report_print'], true)) {
                $fpaChk = $pdo->prepare("SELECT status_id FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'final_production_approval' AND status_id IS NOT NULL LIMIT 1");
                $fpaChk->execute([$orderId]);
                if (!(int) $fpaChk->fetchColumn()) {
                    throw new Exception('Final Production Approval must be set before this entry.');
                }
            }
            // Marshal Production Report Cross check unlocks only after Dolly + Disha entries
            if (!$bypassGates && $type === 'production_report_cross_check') {
                $preChk = $pdo->prepare("
                    SELECT
                        SUM(CASE WHEN planning_type = 'final_production_size' AND status_id IS NOT NULL THEN 1 ELSE 0 END) AS dolly_ok,
                        SUM(CASE WHEN planning_type = 'production_report_print' AND status_id IS NOT NULL THEN 1 ELSE 0 END) AS disha_ok
                    FROM production_order_planning
                    WHERE production_order_id = ?
                      AND planning_type IN ('final_production_size', 'production_report_print')
                ");
                $preChk->execute([$orderId]);
                $preRow = $preChk->fetch(PDO::FETCH_ASSOC) ?: [];
                if ((int) ($preRow['dolly_ok'] ?? 0) < 1 || (int) ($preRow['disha_ok'] ?? 0) < 1) {
                    throw new Exception('Final Production Size and Production Report Print must be completed first.');
                }
            }
            // Jay Production Planning as per Report unlocks only after Production Report Cross check
            if (!$bypassGates && $type === 'production_planning_report') {
                $ccChk = $pdo->prepare("SELECT status_id FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'production_report_cross_check' AND status_id IS NOT NULL LIMIT 1");
                $ccChk->execute([$orderId]);
                if (!(int) $ccChk->fetchColumn()) {
                    throw new Exception('Production Report Cross check must be completed first.');
                }
            }
            // Installation / Frame & Glass Lifting unlock after Jay Dispatch
            if (!$bypassGates && in_array($type, $dispatchGateStages, true)) {
                $dispChk = $pdo->prepare("
                    SELECT status_id, status_date
                    FROM production_order_planning
                    WHERE production_order_id = ? AND planning_type = 'dispatch'
                    LIMIT 1
                ");
                $dispChk->execute([$orderId]);
                $dispRow = $dispChk->fetch(PDO::FETCH_ASSOC) ?: [];
                if (!(int) ($dispRow['status_id'] ?? 0) || empty($dispRow['status_date'])) {
                    throw new Exception('Dispatch Status & Date must be set before this entry.');
                }
            }
            if ($orderId <= 0) {
                throw new Exception('Production order is required.');
            }

            $orderChk = $pdo->prepare("SELECT id, project_no, total_window_qty, dispatch_date FROM production_orders WHERE id = ?");
            $orderChk->execute([$orderId]);
            $orderRow = $orderChk->fetch(PDO::FETCH_ASSOC);
            if (!$orderRow) {
                throw new Exception('Production order not found.');
            }
            $orderProjectNo = (string) ($orderRow['project_no'] ?? '');
            $orderWindowQty = (int) ($orderRow['total_window_qty'] ?? 0);
            $orderPlannedDispatch = !empty($orderRow['dispatch_date']) ? (string) $orderRow['dispatch_date'] : '';

            ensureProductionPlanningExtraCols($pdo);

            // Qty/date-only stages: auto status "Entered"
            if (in_array($type, ['glass_type_plant_site', 'expected_completion', 'installation'], true) && $statusId <= 0) {
                $autoSt = $pdo->prepare("SELECT id FROM planning_status_masters WHERE type = ? AND status_name = 'Entered' AND is_active = 1 LIMIT 1");
                $autoSt->execute([$type]);
                $statusId = (int) ($autoSt->fetchColumn() ?: 0);
                if ($statusId <= 0) {
                    $pdo->prepare("INSERT IGNORE INTO planning_status_masters (type, status_name, display_order, is_active) VALUES (?, 'Entered', 1, 1)")->execute([$type]);
                    $autoSt->execute([$type]);
                    $statusId = (int) ($autoSt->fetchColumn() ?: 0);
                }
            }
            if ($statusId <= 0) {
                throw new Exception('Production order and status are required.');
            }

            $statusChk = $pdo->prepare("SELECT id, status_name FROM planning_status_masters WHERE id = ? AND type = ? AND is_active = 1");
            $statusChk->execute([$statusId, $type]);
            $newStatus = $statusChk->fetch(PDO::FETCH_ASSOC);
            if (!$newStatus) {
                throw new Exception('Selected planning status is invalid.');
            }

            $measuredQty = null;
            $statusDate = null;
            $completeDate = null;
            $plantQty = null;
            $siteQty = null;
            $vendorId = null;
            $estimationNo = null;
            $frameLifting = null;
            $glassLifting = null;
            $pendingSide = null;
            $orderStatusOut = null;
            // Stage-wise remark removed — order has one fixed remark field
            $remark = null;
            if ($type === 'glass_order') {
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                if ($sd !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Glass order date is invalid.');
                }
                $statusDate = $sd !== '' ? $sd : null;
                $vendorIdRaw = (int) ($_POST['vendor_id'] ?? 0);
                if ($vendorIdRaw > 0) {
                    ensureGlassVendorsSchema($pdo);
                    $vChk = $pdo->prepare("SELECT id FROM glass_vendors WHERE id = ? AND is_active = 1 LIMIT 1");
                    $vChk->execute([$vendorIdRaw]);
                    if (!(int) $vChk->fetchColumn()) {
                        throw new Exception('Selected glass vendor is invalid.');
                    }
                    $vendorId = $vendorIdRaw;
                } else {
                    $vendorId = null;
                }
                $estRaw = trim((string) ($_POST['estimation_no'] ?? ''));
                if (strlen($estRaw) > 120) {
                    throw new Exception('Estimation number is too long.');
                }
                $estimationNo = $estRaw !== '' ? $estRaw : null;
            } elseif ($type === 'glass_type_plant_site') {
                // Plant / Site ordered qty optional (not compulsory)
                $pq = trim((string) ($_POST['plant_qty'] ?? ''));
                $sq = trim((string) ($_POST['site_qty'] ?? ''));
                if ($pq !== '' && !ctype_digit($pq)) {
                    throw new Exception('Glass ordered plant quantity is invalid.');
                }
                if ($sq !== '' && !ctype_digit($sq)) {
                    throw new Exception('Glass ordered site quantity is invalid.');
                }
                $plantQty = $pq !== '' ? (int) $pq : 0;
                $siteQty = $sq !== '' ? (int) $sq : 0;
                $measuredQty = null;
                // Plant/Site expected delivery dates (merged from glass_exp_delivery)
                $plantExp = trim((string) ($_POST['plant_exp_date'] ?? ($_POST['status_date'] ?? '')));
                $siteExp = trim((string) ($_POST['site_exp_date'] ?? ($_POST['complete_date'] ?? '')));
                if ($plantQty > 0) {
                    if ($plantExp === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $plantExp)) {
                        throw new Exception('Glass expected delivery date Plant is required when Plant Qty is greater than 0.');
                    }
                    $statusDate = $plantExp;
                } else {
                    $statusDate = null;
                }
                if ($siteQty > 0) {
                    if ($siteExp === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $siteExp)) {
                        throw new Exception('Glass expected delivery date Site is required when Site Qty is greater than 0.');
                    }
                    $completeDate = $siteExp;
                } else {
                    $completeDate = null;
                }
            } elseif ($type === 'glass_exp_delivery') {
                throw new Exception('Glass exp.delivery is merged into Glass Type / Ordered Qty / Exp. Delivery. Please update that stage.');
            } elseif ($type === 'expected_completion') {
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                if ($sd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Expected Completion Date is required.');
                }
                $statusDate = $sd;
            } elseif ($type === 'dispatch') {
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                if ($sd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Dispatch date is required.');
                }
                $statusDate = $sd;
            } elseif ($type === 'installation') {
                $frameLifting = trim((string) ($_POST['frame_lifting'] ?? ''));
                $glassLifting = trim((string) ($_POST['glass_lifting'] ?? ''));
                $liftOk = ['Complete', 'Pending'];
                if ($frameLifting !== '' && !in_array($frameLifting, $liftOk, true)) {
                    throw new Exception('Frame Lifting status is invalid.');
                }
                if ($glassLifting !== '' && !in_array($glassLifting, $liftOk, true)) {
                    throw new Exception('Glass Lifting status is invalid.');
                }
                $mq = trim((string) ($_POST['measured_qty'] ?? ''));
                if ($mq === '' || !ctype_digit($mq)) {
                    throw new Exception('Completed quantity is required.');
                }
                $measuredQty = (int) $mq;
                if ($measuredQty < 0) {
                    throw new Exception('Completed quantity is invalid.');
                }
                if ($orderWindowQty > 0 && $measuredQty > $orderWindowQty) {
                    throw new Exception('Completed quantity cannot exceed total windows (' . $orderWindowQty . ').');
                }
                $pendingQtyChk = max(0, $orderWindowQty - $measuredQty);
                $pendingSideRaw = trim((string) ($_POST['pending_side'] ?? ''));
                if ($pendingQtyChk > 0) {
                    if (!in_array($pendingSideRaw, ['client', 'own'], true)) {
                        throw new Exception('Please select Client side pending or Own side pending.');
                    }
                    $pendingSide = $pendingSideRaw;
                } else {
                    // Full completed qty → installation complete (lifting auto Complete)
                    $pendingSide = null;
                    $frameLifting = 'Complete';
                    $glassLifting = 'Complete';
                }
            } elseif ($type === 'material_lifting' || $type === 'glass_lifting') {
                throw new Exception('Material/Glass Lifting is merged into Installation / Frame & Glass Lifting. Please update that stage.');
            } elseif ($type === 'glass_received') {
                // Plant / Site received qty optional (not compulsory)
                $pq = trim((string) ($_POST['plant_qty'] ?? ''));
                $sq = trim((string) ($_POST['site_qty'] ?? ''));
                if ($pq !== '' && !ctype_digit($pq)) {
                    throw new Exception('Plant received quantity is invalid.');
                }
                if ($sq !== '' && !ctype_digit($sq)) {
                    throw new Exception('Site received quantity is invalid.');
                }
                $plantQty = $pq !== '' ? (int) $pq : 0;
                $siteQty = $sq !== '' ? (int) $sq : 0;
                if ($plantQty < 0 || $siteQty < 0) {
                    throw new Exception('Received quantities are invalid.');
                }
                $measuredQty = $plantQty + $siteQty; // total for legacy display
                $orderedChk = $pdo->prepare("
                    SELECT COALESCE(plant_qty, 0) AS ordered_plant, COALESCE(site_qty, 0) AS ordered_site
                    FROM production_order_planning
                    WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
                    LIMIT 1
                ");
                $orderedChk->execute([$orderId]);
                $orderedRow = $orderedChk->fetch(PDO::FETCH_ASSOC);
                if ($orderedRow !== false) {
                    $orderedPlant = (int) ($orderedRow['ordered_plant'] ?? 0);
                    $orderedSite = (int) ($orderedRow['ordered_site'] ?? 0);
                    if ($plantQty > $orderedPlant) {
                        throw new Exception('Plant received (' . $plantQty . ') cannot exceed Ordered Plant Qty (' . $orderedPlant . ').');
                    }
                    if ($siteQty > $orderedSite) {
                        throw new Exception('Site received (' . $siteQty . ') cannot exceed Ordered Site Qty (' . $orderedSite . ').');
                    }
                }
            } elseif ($type === 'final_measurement') {
                $mq = trim((string) ($_POST['measured_qty'] ?? ''));
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                $statusNameLower = strtolower(trim((string) $newStatus['status_name']));

                // Complete → always full window qty (even after Partial entry)
                if ($statusNameLower === 'complete') {
                    if ($orderWindowQty <= 0) {
                        throw new Exception('Total window quantity is missing for this order.');
                    }
                    $measuredQty = $orderWindowQty;
                } else {
                    // Partial → qty must be less than full Windows (full qty = use Complete)
                    if ($mq === '' || !ctype_digit($mq)) {
                        throw new Exception('Measured window quantity is required.');
                    }
                    $measuredQty = (int) $mq;
                    if ($measuredQty <= 0) {
                        throw new Exception('For Partial status, measured quantity must be greater than 0.');
                    }
                    if ($orderWindowQty > 0 && $measuredQty >= $orderWindowQty) {
                        throw new Exception('For Partial status, measured quantity must be less than total windows (' . $orderWindowQty . '). Select Complete for full quantity.');
                    }
                }
                if ($sd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Final measurement date is required.');
                }
                $statusDate = $sd;
            } elseif (in_array($type, $dateOnlyStages, true)) {
                // One date field: Received → status_date, Complete → complete_date
                $statusNameLower = strtolower(trim((string) $newStatus['status_name']));
                $oneDate = trim((string) ($_POST['status_date'] ?? ''));
                if ($oneDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $oneDate)) {
                    throw new Exception('Date is required.');
                }
                $curPeek = $pdo->prepare("SELECT status_date, complete_date FROM production_order_planning WHERE production_order_id = ? AND planning_type = ?");
                $curPeek->execute([$orderId, $type]);
                $peek = $curPeek->fetch(PDO::FETCH_ASSOC) ?: [];
                $prevReceived = !empty($peek['status_date']) ? date('Y-m-d', strtotime((string) $peek['status_date'])) : null;
                $prevComplete = !empty($peek['complete_date']) ? date('Y-m-d', strtotime((string) $peek['complete_date'])) : null;

                if ($statusNameLower === 'received') {
                    $statusDate = $oneDate;
                    $completeDate = $prevComplete;
                } elseif ($statusNameLower === 'complete') {
                    $completeDate = $oneDate;
                    $statusDate = $prevReceived;
                } else {
                    throw new Exception('Invalid status. Please select Received or Complete.');
                }
            }

            $cur = $pdo->prepare("SELECT status_id, measured_qty, status_date, complete_date, plant_qty, site_qty, vendor_id, estimation_no, remark, frame_lifting, glass_lifting, pending_side, updated_by FROM production_order_planning WHERE production_order_id = ? AND planning_type = ?");
            $cur->execute([$orderId, $type]);
            $curRow = $cur->fetch(PDO::FETCH_ASSOC) ?: null;
            $oldStatusId = $curRow ? (int) ($curRow['status_id'] ?? 0) : null;
            if ($oldStatusId === 0) $oldStatusId = null;

            $oldStatusName = null;
            if ($oldStatusId) {
                $os = $pdo->prepare("SELECT status_name FROM planning_status_masters WHERE id = ?");
                $os->execute([$oldStatusId]);
                $oldStatusName = $os->fetchColumn() ?: null;
            }

            $sameStatus = ($oldStatusId === (int) $newStatus['id']);
            $sameExtras = true;
            if ($type === 'glass_order') {
                $sameExtras = ((string) ($curRow['status_date'] ?? '') === (string) $statusDate)
                    && ((int) ($curRow['vendor_id'] ?? 0) === (int) $vendorId)
                    && (trim((string) ($curRow['estimation_no'] ?? '')) === (string) $estimationNo);
            } elseif ($type === 'glass_type_plant_site') {
                $sameExtras = ((int) ($curRow['plant_qty'] ?? -1) === (int) $plantQty)
                    && ((int) ($curRow['site_qty'] ?? -1) === (int) $siteQty)
                    && ((string) ($curRow['status_date'] ?? '') === (string) ($statusDate ?? ''))
                    && ((string) ($curRow['complete_date'] ?? '') === (string) ($completeDate ?? ''));
            } elseif ($type === 'installation') {
                $sameExtras = ((int) ($curRow['measured_qty'] ?? -1) === (int) $measuredQty)
                    && (trim((string) ($curRow['frame_lifting'] ?? '')) === (string) $frameLifting)
                    && (trim((string) ($curRow['glass_lifting'] ?? '')) === (string) $glassLifting)
                    && (trim((string) ($curRow['pending_side'] ?? '')) === (string) ($pendingSide ?? ''));
            } elseif ($type === 'glass_received') {
                $sameExtras = ((int) ($curRow['plant_qty'] ?? -1) === (int) $plantQty)
                    && ((int) ($curRow['site_qty'] ?? -1) === (int) $siteQty)
                    && ((int) ($curRow['measured_qty'] ?? -1) === (int) $measuredQty);
            } elseif ($type === 'expected_completion' || $type === 'dispatch') {
                $sameExtras = ((string) ($curRow['status_date'] ?? '') === (string) $statusDate);
            } elseif ($type === 'final_measurement') {
                $sameExtras = ((int) ($curRow['measured_qty'] ?? -1) === (int) $measuredQty)
                    && ((string) ($curRow['status_date'] ?? '') === (string) $statusDate);
            } elseif (in_array($type, $dateOnlyStages, true)) {
                $sameExtras = ((string) ($curRow['status_date'] ?? '') === (string) $statusDate)
                    && ((string) ($curRow['complete_date'] ?? '') === (string) $completeDate);
            }
            if ($sameStatus && $sameExtras) {
                throw new Exception('No changes to save.');
            }

            $histStatusName = (string) $newStatus['status_name'];
            $vendorNameHist = '';
            if ($type === 'glass_order') {
                if (!empty($vendorId)) {
                    $vn = $pdo->prepare("SELECT vendor_name FROM glass_vendors WHERE id = ? LIMIT 1");
                    $vn->execute([(int) $vendorId]);
                    $vendorNameHist = (string) ($vn->fetchColumn() ?: '');
                }
                $histParts = [$newStatus['status_name']];
                if ($statusDate) {
                    $histParts[] = 'Dt ' . date('d M Y', strtotime((string) $statusDate));
                }
                if ($vendorNameHist !== '') {
                    $histParts[] = $vendorNameHist;
                }
                if ($estimationNo !== null && $estimationNo !== '') {
                    $histParts[] = 'Est ' . $estimationNo;
                }
                $histStatusName = implode(' | ', $histParts);
            } elseif ($type === 'glass_type_plant_site') {
                $histParts = ['Plant ' . $plantQty, 'Site ' . $siteQty];
                if ($statusDate) {
                    $histParts[] = 'Plant Exp ' . date('d M Y', strtotime((string) $statusDate));
                }
                if ($completeDate) {
                    $histParts[] = 'Site Exp ' . date('d M Y', strtotime((string) $completeDate));
                }
                $histStatusName = implode(' | ', $histParts);
            } elseif ($type === 'expected_completion') {
                $histStatusName = date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'dispatch') {
                $histStatusName = $newStatus['status_name'] . ' | Dt ' . date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'installation') {
                $pendingQtyHist = max(0, $orderWindowQty - (int) $measuredQty);
                $pendSideHist = '';
                if ($pendingQtyHist > 0 && $pendingSide === 'client') {
                    $pendSideHist = ' (Client side)';
                } elseif ($pendingQtyHist > 0 && $pendingSide === 'own') {
                    $pendSideHist = ' (Own side)';
                }
                $histStatusName = 'Frame ' . ($frameLifting !== '' ? $frameLifting : '—')
                    . ' | Glass ' . ($glassLifting !== '' ? $glassLifting : '—')
                    . ' | Completed ' . $measuredQty . ' | Pending ' . $pendingQtyHist . $pendSideHist;
            } elseif ($type === 'glass_received') {
                $histStatusName = $newStatus['status_name']
                    . ' | Plant ' . (int) $plantQty
                    . ' | Site ' . (int) $siteQty
                    . ' | Total ' . (int) $measuredQty;
            } elseif ($type === 'final_measurement') {
                $pendHist = max(0, $orderWindowQty - (int) $measuredQty);
                $snHist = strtolower(trim((string) $newStatus['status_name']));
                if ($snHist === 'partial') {
                    $histStatusName .= ' | Measured ' . $measuredQty . ' | Pending ' . $pendHist . ' | Dt ' . date('d M Y', strtotime((string) $statusDate));
                } else {
                    $histStatusName .= ' | Qty ' . $measuredQty . ' | Dt ' . date('d M Y', strtotime((string) $statusDate));
                }
            } elseif (in_array($type, $dateOnlyStages, true)) {
                $sn = strtolower(trim((string) $newStatus['status_name']));
                if ($sn === 'received' && $statusDate) {
                    $histStatusName .= ' | Rec ' . date('d M Y', strtotime((string) $statusDate));
                } elseif ($sn === 'complete' && $completeDate) {
                    $histStatusName .= ' | Comp ' . date('d M Y', strtotime((string) $completeDate));
                }
            }
            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO production_order_planning (production_order_id, planning_type, status_id, measured_qty, status_date, complete_date, plant_qty, site_qty, vendor_id, estimation_no, remark, frame_lifting, glass_lifting, pending_side, updated_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    status_id = VALUES(status_id),
                    measured_qty = VALUES(measured_qty),
                    status_date = VALUES(status_date),
                    complete_date = VALUES(complete_date),
                    plant_qty = VALUES(plant_qty),
                    site_qty = VALUES(site_qty),
                    vendor_id = VALUES(vendor_id),
                    estimation_no = VALUES(estimation_no),
                    remark = NULL,
                    frame_lifting = VALUES(frame_lifting),
                    glass_lifting = VALUES(glass_lifting),
                    pending_side = VALUES(pending_side),
                    updated_by = VALUES(updated_by),
                    updated_at = CURRENT_TIMESTAMP
            ")->execute([$orderId, $type, (int) $newStatus['id'], $measuredQty, $statusDate, $completeDate, $plantQty, $siteQty, $vendorId, $estimationNo, $frameLifting, $glassLifting, $pendingSide, $userId]);

            // Installation full qty → move production order to Completed Work
            if ($type === 'installation' && $measuredQty !== null && $orderWindowQty > 0) {
                if ((int) $measuredQty >= $orderWindowQty) {
                    $pdo->prepare("UPDATE production_orders SET status = 'Completed', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                        ->execute([$orderId]);
                    $orderStatusOut = 'Completed';
                } else {
                    $pdo->prepare("UPDATE production_orders SET status = 'Pending', updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'Completed'")
                        ->execute([$orderId]);
                    $orderStatusOut = 'Pending';
                }
            }

            if (!$sameStatus || $type === 'final_measurement' || $type === 'glass_type_plant_site' || $type === 'installation' || $type === 'glass_received' || $type === 'expected_completion' || $type === 'dispatch' || $type === 'glass_order' || in_array($type, $dateOnlyStages, true)) {
                $pdo->prepare("
                    INSERT INTO production_planning_history
                        (production_order_id, planning_type, old_status_id, new_status_id, old_status_name, new_status_name, changed_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $orderId,
                    $type,
                    $oldStatusId,
                    (int) $newStatus['id'],
                    $oldStatusName,
                    $histStatusName,
                    $userId
                ]);
            }
        $pdo->commit();
            $label = $planningColumns[$type] ?? 'Planning';
            $changer = trim((string) ($_SESSION['name'] ?? '')) ?: trim((string) ($_SESSION['username'] ?? '')) ?: 'User';

            // Any user entry → Admin notification
            try {
                $adminNotifTitle = 'Production Entry';
                $adminNotifMsg = $orderProjectNo . ' — ' . $label . ': ' . $histStatusName
                    . ' (by ' . $changer . ').';
                $linkProd = BASE_URL . 'pages/production.php';
                $adminRoleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin', 'admin')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                $adminIds = [];
                if ($adminRoleIds) {
                    $phAdmin = implode(',', array_fill(0, count($adminRoleIds), '?'));
                    $stAdmin = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phAdmin)");
                    $stAdmin->execute(array_map('intval', $adminRoleIds));
                    $adminIds = $stAdmin->fetchAll(PDO::FETCH_COLUMN) ?: [];
                }
                foreach ($adminIds as $nid) {
                    $nid = (int) $nid;
                    if ($nid <= 0 || $nid === $userId) {
                        continue;
                    }
                    pushNotification(
                        $pdo,
                        $nid,
                        $adminNotifTitle,
                        $adminNotifMsg,
                        'System',
                        'production',
                        $orderId,
                        $linkProd,
                        $userId
                    );
                }
            } catch (Throwable $eNotif) {
            }

            // Marshal / Lead: Informing to take Measurements → only Gautam
            if ($type === 'measurement_inform') {
                try {
                    $notifTitle = 'Measurements Update';
                    $notifMsg = $orderProjectNo . ' — Informing to take Measurements: ' . $newStatus['status_name'] . ' (by ' . $changer . ')';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stGautam = $pdo->prepare("
                        SELECT u.id
                        FROM users u
                        LEFT JOIN roles r ON r.id = u.role_id
                        WHERE u.is_active = 1
                          AND (
                                UPPER(u.username) = 'GAUTAM'
                             OR r.role_slug = 'final_measurement_planning'
                          )
                    ");
                    $stGautam->execute();
                    foreach ($stGautam->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Final Production Approval → only Disha + Dolly
            if ($type === 'final_production_approval') {
                try {
                    $fpaStatusName = trim((string) ($newStatus['status_name'] ?? ''));
                    $notifTitle = 'Final Production Approval';
                    $notifMsg = $orderProjectNo . ' — Final Production Approval: ' . $fpaStatusName . ' (by ' . $changer . ').';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stDd = $pdo->prepare("
                        SELECT u.id
                        FROM users u
                        LEFT JOIN roles r ON r.id = u.role_id
                        WHERE u.is_active = 1
                          AND (
                                UPPER(u.username) IN ('DISHA', 'DOLLY')
                             OR r.role_slug IN ('production_report_print_planning', 'final_production_size_planning')
                          )
                    ");
                    $stDd->execute();
                    foreach ($stDd->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Production Report Cross check → Jay + Jyoti notification
            if ($type === 'production_report_cross_check') {
                try {
                    $notifTitle = 'Production Report Cross check';
                    $notifMsg = $orderProjectNo . ' — Production Report Cross check: ' . $histStatusName . ' (by ' . $changer . ').';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stJj = $pdo->prepare("
                        SELECT id FROM users
                        WHERE is_active = 1 AND UPPER(username) IN ('JAY', 'JYOTI')
                    ");
                    $stJj->execute();
                    foreach ($stJj->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Jyoti: Glass Order Status → Jay (Glass received Status)
            if ($type === 'glass_order') {
                try {
                    $notifTitle = 'Glass received Status';
                    $notifMsg = $orderProjectNo . ' — Glass Order Status updated to "' . $newStatus['status_name']
                        . '" (by ' . $changer . '). Please update Glass received Status.';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stPtr = $pdo->prepare("SELECT role_id FROM planning_type_roles WHERE planning_type = 'glass_received'");
                    $stPtr->execute();
                    $ptrRoleIds = array_values(array_unique(array_map('intval', $stPtr->fetchAll(PDO::FETCH_COLUMN) ?: [])));
                    $jayIds = [];
                    if ($ptrRoleIds) {
                        $phPtr = implode(',', array_fill(0, count($ptrRoleIds), '?'));
                        $stJay = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phPtr)");
                        $stJay->execute($ptrRoleIds);
                        $jayIds = $stJay->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    }
                    foreach ($jayIds as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Tejas: Fabrication Done → Jay (Expected Completion Date)
            if ($type === 'fabrication' && strcasecmp(trim((string) ($newStatus['status_name'] ?? '')), 'Done') === 0) {
                try {
                    $notifTitle = 'Expected Completion Date';
                    $notifMsg = $orderProjectNo . ' — Fabrication: Done (by ' . $changer
                        . '). Please enter Expected Completion Date.';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stPtr = $pdo->prepare("SELECT role_id FROM planning_type_roles WHERE planning_type = 'expected_completion'");
                    $stPtr->execute();
                    $ptrRoleIds = array_values(array_unique(array_map('intval', $stPtr->fetchAll(PDO::FETCH_COLUMN) ?: [])));
                    $jayIds = [];
                    if ($ptrRoleIds) {
                        $phPtr = implode(',', array_fill(0, count($ptrRoleIds), '?'));
                        $stJay = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phPtr)");
                        $stJay->execute($ptrRoleIds);
                        $jayIds = $stJay->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    }
                    foreach ($jayIds as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Tejas & Sagar: Quality Check Done → Jay (Packing)
            if ($type === 'quality_check' && strcasecmp(trim((string) ($newStatus['status_name'] ?? '')), 'Done') === 0) {
                try {
                    $notifTitle = 'Packing';
                    $notifMsg = $orderProjectNo . ' — Quality Check: Done (by ' . $changer
                        . '). Please update Packing.';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stPtr = $pdo->prepare("SELECT role_id FROM planning_type_roles WHERE planning_type = 'packing'");
                    $stPtr->execute();
                    $ptrRoleIds = array_values(array_unique(array_map('intval', $stPtr->fetchAll(PDO::FETCH_COLUMN) ?: [])));
                    $jayIds = [];
                    if ($ptrRoleIds) {
                        $phPtr = implode(',', array_fill(0, count($ptrRoleIds), '?'));
                        $stJay = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phPtr)");
                        $stJay->execute($ptrRoleIds);
                        $jayIds = $stJay->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    }
                    foreach ($jayIds as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Jay: Dispatch Status & Date → Marshal + Gautam (admin already notified above)
            if ($type === 'dispatch') {
                try {
                    $notifTitle = 'Dispatch Status & Date';
                    $notifMsg = $orderProjectNo . ' — Dispatch: ' . $newStatus['status_name']
                        . ($statusDate ? (' · ' . date('d M Y', strtotime((string) $statusDate))) : '')
                        . ' (by ' . $changer . ').';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $mgRoleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('measurement_inform_planning', 'final_measurement_planning')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    $mgRoleIds = array_values(array_unique(array_map('intval', $mgRoleIds)));
                    if ($mgRoleIds) {
                        $phMg = implode(',', array_fill(0, count($mgRoleIds), '?'));
                        $stMg = $pdo->prepare("
                            SELECT id FROM users
                            WHERE is_active = 1
                              AND (role_id IN ($phMg) OR UPPER(username) IN ('MARSHAL', 'GAUTAM'))
                        ");
                        $stMg->execute($mgRoleIds);
                    } else {
                        $stMg = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND UPPER(username) IN ('MARSHAL', 'GAUTAM')");
                        $stMg->execute();
                    }
                    foreach ($stMg->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            if ($type === 'glass_order') {
                $successMsg = $label . ' updated to "' . $newStatus['status_name'] . '".';
                $statusParts = [(string) $newStatus['status_name']];
                if ($statusDate) $statusParts[] = date('d M Y', strtotime((string) $statusDate));
                if ($vendorNameHist !== '') $statusParts[] = $vendorNameHist;
                if ($estimationNo !== null && $estimationNo !== '') $statusParts[] = 'Est ' . $estimationNo;
                $statusOut = implode(' · ', $statusParts);
            } elseif ($type === 'glass_type_plant_site') {
                $outParts = ['Plant ' . $plantQty, 'Site ' . $siteQty];
                if ($statusDate) {
                    $outParts[] = 'Plant Exp ' . date('d M Y', strtotime((string) $statusDate));
                }
                if ($completeDate) {
                    $outParts[] = 'Site Exp ' . date('d M Y', strtotime((string) $completeDate));
                }
                $successMsg = $label . ' saved — ' . implode(', ', $outParts) . '.';
                $statusOut = implode(' · ', $outParts);
            } elseif ($type === 'expected_completion') {
                $successMsg = $label . ' saved — ' . date('d M Y', strtotime((string) $statusDate)) . '.';
                $statusOut = date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'dispatch') {
                $successMsg = $label . ' updated to "' . $newStatus['status_name'] . '".';
                $statusOut = $newStatus['status_name'] . ' · ' . date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'installation') {
                $pendingQtyOut = max(0, $orderWindowQty - (int) $measuredQty);
                $pendSideOut = '';
                if ($pendingQtyOut > 0 && $pendingSide === 'client') {
                    $pendSideOut = ' (Client side)';
                } elseif ($pendingQtyOut > 0 && $pendingSide === 'own') {
                    $pendSideOut = ' (Own side)';
                }
                $successMsg = $label . ' saved — Frame ' . $frameLifting . ', Glass ' . $glassLifting
                    . ', Completed ' . $measuredQty . ', Pending ' . $pendingQtyOut . $pendSideOut . '.';
                if ($orderStatusOut === 'Completed') {
                    $successMsg .= ' Order moved to Completed Work.';
                }
                $statusOut = 'Frame ' . $frameLifting . ' · Glass ' . $glassLifting
                    . ' · Completed ' . $measuredQty . ' · Pending ' . $pendingQtyOut . $pendSideOut;
            } elseif ($type === 'glass_received') {
                $successMsg = $label . ' updated to "' . $newStatus['status_name']
                    . '" — Plant ' . (int) $plantQty . ', Site ' . (int) $siteQty
                    . ' (Total ' . (int) $measuredQty . ').';
                $statusOut = $newStatus['status_name']
                    . ' · Plant ' . (int) $plantQty
                    . ' · Site ' . (int) $siteQty;
            } elseif ($type === 'final_measurement') {
                $pendingQtyOut = max(0, $orderWindowQty - (int) $measuredQty);
                $snFm = strtolower(trim((string) $newStatus['status_name']));
                if ($snFm === 'partial') {
                    $successMsg = $label . ' saved — Partial: Measured ' . $measuredQty . ', Pending ' . $pendingQtyOut . '.';
                    $statusOut = 'Partial · Measured ' . $measuredQty . ' · Pending ' . $pendingQtyOut;
                } else {
                    $successMsg = $label . ' updated to "' . $newStatus['status_name'] . '".';
                    $statusOut = (string) $newStatus['status_name'] . ' · Qty ' . $measuredQty;
                }
            } else {
                $successMsg = $label . ' updated to "' . $newStatus['status_name'] . '".';
                $statusOut = (string) $newStatus['status_name'];
            }
            if (!empty($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                header('Content-Type: application/json');
                $pendingQtyAjax = (in_array($type, ['installation', 'final_measurement'], true) && $measuredQty !== null)
                    ? max(0, $orderWindowQty - (int) $measuredQty)
                    : null;
                echo json_encode([
                    'ok' => true,
                    'msg' => $successMsg,
                    'order_id' => $orderId,
                    'planning_type' => $type,
                    'status_id' => (int) $newStatus['id'],
                    'status' => $statusOut,
                    'status_name' => (string) ($newStatus['status_name'] ?? ''),
                    'measured_qty' => $measuredQty,
                    'ordered_qty' => null,
                    'completed_qty' => $type === 'installation' ? $measuredQty : null,
                    'pending_qty' => $pendingQtyAjax,
                    'window_qty' => $orderWindowQty,
                    'status_date' => $statusDate,
                    'status_date_disp' => $statusDate ? date('d M Y', strtotime((string) $statusDate)) : '',
                    'complete_date' => $completeDate,
                    'complete_date_disp' => $completeDate ? date('d M Y', strtotime((string) $completeDate)) : '',
                    'plant_qty' => $plantQty,
                    'site_qty' => $siteQty,
                    'frame_lifting' => $frameLifting,
                    'glass_lifting' => $glassLifting,
                    'pending_side' => $pendingSide,
                    'vendor_id' => $vendorId,
                    'vendor_name' => $vendorNameHist,
                    'estimation_no' => $estimationNo,
                    'remark' => $remark ?? '',
                    'updated_by_id' => $userId,
                    'by' => $changer,
                    'at' => date('d M Y, h:i A'),
                    'order_status' => $orderStatusOut,
                    'planned_dispatch_date' => $orderPlannedDispatch !== '' ? date('Y-m-d', strtotime($orderPlannedDispatch)) : '',
                    'dispatch_timing' => ($type === 'dispatch' && $orderPlannedDispatch !== '')
                        ? productionDispatchTiming($orderPlannedDispatch, $statusDate ?: null)
                        : null,
                ]);
                exit;
            }
            setFlash('success', $successMsg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
        $pdo->rollBack();
            }
            if (!empty($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
                exit;
            }
            setFlash('danger', $e->getMessage());
        }
        redirect('pages/production.php');
    }
}

$isSiteClearancePendingView = strcasecmp(trim((string) ($_GET['site_clearance'] ?? '')), 'pending') === 0;
// Admin-only list: Site Clearance Pending
if ($isSiteClearancePendingView) {
    $roleSlugSc = (string) ($_SESSION['role_slug'] ?? '');
    if (!in_array($roleSlugSc, ['super_admin', 'admin'], true)) {
        setFlash('danger', 'Only Admin can view Site Clearance Pending.');
        redirect('pages/production.php');
    }
}

$filterWork = trim((string) ($_GET['work'] ?? ''));
if ($filterWork === '' || strcasecmp($filterWork, 'All') === 0) {
    $filterWork = 'All';
}
// Legacy: old Site Type "Completed Work" → Status Completed
if ($filterWork === 'Completed Work' || $filterWork === 'Completed') {
    if (!isset($_GET['status']) || trim((string) $_GET['status']) === '') {
        $_GET['status'] = 'Completed';
    }
    $filterWork = 'All';
}
// Default: Pending orders (Site Clearance Pending view shows all active statuses)
$filterStatus = trim((string) ($_GET['status'] ?? ($isSiteClearancePendingView ? 'All' : 'Pending')));
if (strcasecmp($filterStatus, 'All') === 0) {
    $filterStatus = 'All';
} elseif ($filterStatus === '' || strcasecmp($filterStatus, 'Pending') === 0) {
    $filterStatus = 'Pending';
} elseif (in_array(strtolower($filterStatus), ['completed', 'complete'], true)) {
    $filterStatus = 'Completed';
} else {
    $filterStatus = $isSiteClearancePendingView ? 'All' : 'Pending';
}
$q = trim((string) ($_GET['q'] ?? ''));
$filterOrderType = trim((string) ($_GET['order_type'] ?? ''));
$orderTypeFilterOptions = ['Project', 'Retail'];
if ($filterOrderType === '' || strcasecmp($filterOrderType, 'All') === 0) {
    $filterOrderType = 'All';
} elseif (!in_array($filterOrderType, $orderTypeFilterOptions, true)) {
    $filterOrderType = 'All';
}
$sortBy = trim((string) ($_GET['sort'] ?? 'order_no_desc'));
$allowedSorts = ['order_no_asc', 'order_no_desc'];
if (!in_array($sortBy, $allowedSorts, true)) {
    $sortBy = 'order_no_desc';
}
$orderNoSortDir = $sortBy === 'order_no_asc' ? 'ASC' : 'DESC';
$filterDate = trim((string) ($_GET['date'] ?? ''));
if ($filterDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterDate)) {
    $filterDate = '';
}

$siteTypesFilter = [];
try {
    $siteTypesFilter = $pdo->query("SELECT id, site_type_name FROM site_types WHERE is_active = 1 ORDER BY site_type_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $siteTypesFilter = [];
}
$siteTypeFilterMap = [];
foreach ($siteTypesFilter as $stRow) {
    $siteTypeFilterMap[(int) $stRow['id']] = (string) $stRow['site_type_name'];
}

$where = ['COALESCE(is_active, 1) = 1'];
$params = [];
// Site Type filter
if ($filterWork !== 'All') {
    $filterSiteTypeId = 0;
    if (ctype_digit($filterWork)) {
        $filterSiteTypeId = (int) $filterWork;
    } else {
        foreach ($siteTypeFilterMap as $stid => $stname) {
            if (strcasecmp($stname, $filterWork) === 0) {
                $filterSiteTypeId = (int) $stid;
                break;
            }
        }
    }
    if ($filterSiteTypeId > 0 && isset($siteTypeFilterMap[$filterSiteTypeId])) {
        $where[] = 'site_type_id = ?';
        $params[] = $filterSiteTypeId;
        $filterWork = (string) $filterSiteTypeId;
    } else {
        $filterWork = 'All';
    }
}
// Status filter: Pending / Completed
if ($filterStatus === 'Pending') {
    $where[] = "status = 'Pending'";
} elseif ($filterStatus === 'Completed') {
    $where[] = "status = 'Completed'";
}
// Site Clearance Pending (Admin menu)
if ($isSiteClearancePendingView) {
    $where[] = 'COALESCE(site_clearance, 0) = 0';
    if ($filterStatus === 'All') {
        $where[] = "status <> 'Completed'";
    }
}
// Order Type All = no filter
if ($filterOrderType !== '' && $filterOrderType !== 'All') {
    $where[] = 'order_type = ?';
    $params[] = $filterOrderType;
}
// Date filter: Dispatch Date (fallback Start Date) — exact day
if ($filterDate !== '') {
    $where[] = 'COALESCE(dispatch_date, start_date) = ?';
    $params[] = $filterDate;
}
if ($q !== '') {
    $where[] = '(project_no LIKE ? OR project_name LIKE ? OR lead_name LIKE ? OR order_no LIKE ?
        OR EXISTS (SELECT 1 FROM inquiries i WHERE i.id = production_orders.inquiry_id AND i.inquiry_no LIKE ?)
        OR EXISTS (SELECT 1 FROM users u WHERE u.id = production_orders.created_by AND (u.name LIKE ? OR u.username LIKE ?))
        OR EXISTS (
            SELECT 1 FROM production_order_planning popx
            WHERE popx.production_order_id = production_orders.id
              AND popx.status_id IN (SELECT id FROM planning_status_masters WHERE status_name LIKE ?)
        ))';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
}

// Lead Person: only own assigned / lead projects
if ($isSalesLead) {
    $salesUid = (int) ($_SESSION['user_id'] ?? 0);
    $salesName = trim((string) ($_SESSION['name'] ?? ''));
    $salesUser = trim((string) ($_SESSION['username'] ?? ''));
    $where[] = '(
        EXISTS (SELECT 1 FROM inquiries i WHERE i.id = production_orders.inquiry_id AND i.assigned_to = ?)
        OR (? <> \'\' AND UPPER(TRIM(production_orders.lead_name)) = UPPER(?))
        OR (? <> \'\' AND UPPER(TRIM(production_orders.lead_name)) = UPPER(?))
    )';
    array_push($params, $salesUid, $salesName, $salesName, $salesUser, $salesUser);
}

// No JOIN list query — related names + planning hydrated via lookup maps
// Sort by Order No. family; parents before their subs; then 4-1, 4-2…
$sql = "
    SELECT *
    FROM production_orders
    WHERE " . implode(' AND ', $where) . "
    ORDER BY
        CAST(NULLIF(TRIM(SUBSTRING_INDEX(order_no, '-', 1)), '') AS UNSIGNED) {$orderNoSortDir},
        (COALESCE(parent_order_id, 0) = 0) DESC,
        CAST(NULLIF(TRIM(SUBSTRING_INDEX(order_no, '-', -1)), '') AS UNSIGNED) ASC,
        id ASC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$coatingShadeOptions = [];
try {
    $coatingShadeOptions = $pdo->query("SELECT id, shade_name FROM coating_shades WHERE is_active = 1 ORDER BY shade_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $coatingShadeOptions = [];
}

$planningRemarkMap = [];
if ($orders) {
    $oidList = array_values(array_unique(array_map(static fn($o) => (int) $o['id'], $orders)));
    $inquiryIds = [];
    $customerIds = [];
    $shadeIds = [];
    $creatorIds = [];
    $siteTypeIds = [];
    foreach ($orders as $o) {
        $iid = (int) ($o['inquiry_id'] ?? 0);
        if ($iid > 0) $inquiryIds[$iid] = $iid;
        $cid = (int) ($o['customer_id'] ?? 0);
        if ($cid > 0) $customerIds[$cid] = $cid;
        $sid = (int) ($o['coating_shade_id'] ?? 0);
        if ($sid > 0) $shadeIds[$sid] = $sid;
        $uid = (int) ($o['created_by'] ?? 0);
        if ($uid > 0) $creatorIds[$uid] = $uid;
        $stid = (int) ($o['site_type_id'] ?? 0);
        if ($stid > 0) {
            $siteTypeIds[$stid] = $stid;
        }
    }
    $siteTypeMap = [];
    if ($siteTypeIds) {
        $ph = implode(',', array_fill(0, count($siteTypeIds), '?'));
        $st = $pdo->prepare("SELECT id, site_type_name FROM site_types WHERE id IN ($ph)");
        $st->execute(array_values($siteTypeIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $siteTypeMap[(int) $row['id']] = (string) ($row['site_type_name'] ?? '');
        }
    } else {
        $siteTypeMap = [];
    }
    $inquiryMap = [];
    if ($inquiryIds) {
        $ph = implode(',', array_fill(0, count($inquiryIds), '?'));
        $st = $pdo->prepare("SELECT id, inquiry_no FROM inquiries WHERE id IN ($ph)");
        $st->execute(array_values($inquiryIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $inquiryMap[(int) $row['id']] = (string) ($row['inquiry_no'] ?? '');
        }
    }
    $customerMap = [];
    if ($customerIds) {
        $ph = implode(',', array_fill(0, count($customerIds), '?'));
        $st = $pdo->prepare("SELECT id, customer_name FROM customers WHERE id IN ($ph)");
        $st->execute(array_values($customerIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $customerMap[(int) $row['id']] = (string) ($row['customer_name'] ?? '');
        }
    }
    $shadeMap = [];
    if ($shadeIds) {
        $ph = implode(',', array_fill(0, count($shadeIds), '?'));
        $st = $pdo->prepare("SELECT id, shade_name FROM coating_shades WHERE id IN ($ph)");
        $st->execute(array_values($shadeIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $shadeMap[(int) $row['id']] = (string) ($row['shade_name'] ?? '');
        }
    }
    $creatorMap = [];
    if ($creatorIds) {
        $ph = implode(',', array_fill(0, count($creatorIds), '?'));
        $st = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($ph)");
        $st->execute(array_values($creatorIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $creatorMap[(int) $row['id']] = $row;
        }
    }

    $ph = implode(',', array_fill(0, count($oidList), '?'));
    $pSt = $pdo->prepare("
        SELECT production_order_id, planning_type, status_id, measured_qty, status_date, complete_date,
               plant_qty, site_qty, vendor_id, estimation_no, remark, frame_lifting, glass_lifting, pending_side, updated_by, updated_at
        FROM production_order_planning
        WHERE production_order_id IN ($ph)
    ");
    $pSt->execute($oidList);
    $planRows = $pSt->fetchAll(PDO::FETCH_ASSOC);
    $lookups = productionPlanningLookupMaps($pdo, $planRows);

    $flatByOrder = [];
    foreach ($planRows as $pr) {
        $oid = (int) $pr['production_order_id'];
        $ptype = (string) $pr['planning_type'];
        $sid = (int) ($pr['status_id'] ?? 0);
        $uid = (int) ($pr['updated_by'] ?? 0);
        $vid = (int) ($pr['vendor_id'] ?? 0);
        $prefix = $ptype;
        $flatByOrder[$oid][$prefix . '_status_id'] = $sid;
        $flatByOrder[$oid][$prefix . '_status_name'] = $sid > 0 ? (string) ($lookups['status'][$sid] ?? '') : '';
        $flatByOrder[$oid][$prefix . '_updated_at'] = $pr['updated_at'] ?? null;
        $flatByOrder[$oid][$prefix . '_updated_by_name'] = (string) ($lookups['user'][$uid]['name'] ?? '');
        $flatByOrder[$oid][$prefix . '_updated_by_username'] = (string) ($lookups['user'][$uid]['username'] ?? '');
        $flatByOrder[$oid][$prefix . '_remark'] = trim((string) ($pr['remark'] ?? ''));
        $flatByOrder[$oid][$prefix . '_updated_by'] = $uid;

        if ($ptype === 'final_measurement') {
            $flatByOrder[$oid]['final_measurement_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['final_measurement_date'] = $pr['status_date'];
        } elseif ($ptype === 'final_production_size') {
            $flatByOrder[$oid]['final_production_size_date'] = $pr['status_date'];
            $flatByOrder[$oid]['final_production_size_complete_date'] = $pr['complete_date'];
        } elseif ($ptype === 'production_report_print') {
            $flatByOrder[$oid]['production_report_print_date'] = $pr['status_date'];
            $flatByOrder[$oid]['production_report_print_complete_date'] = $pr['complete_date'];
        } elseif ($ptype === 'production_report_cross_check') {
            $flatByOrder[$oid]['production_report_cross_check_date'] = $pr['status_date'];
            $flatByOrder[$oid]['production_report_cross_check_complete_date'] = $pr['complete_date'];
        } elseif ($ptype === 'glass_type_plant_site') {
            $flatByOrder[$oid]['glass_type_plant_qty'] = $pr['plant_qty'];
            $flatByOrder[$oid]['glass_type_site_qty'] = $pr['site_qty'];
            $flatByOrder[$oid]['glass_type_ordered_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['glass_type_plant_exp_date'] = $pr['status_date'];
            $flatByOrder[$oid]['glass_type_site_exp_date'] = $pr['complete_date'];
        } elseif ($ptype === 'glass_order') {
            $flatByOrder[$oid]['glass_order_date'] = $pr['status_date'];
            $flatByOrder[$oid]['glass_order_vendor_id'] = $pr['vendor_id'];
            $flatByOrder[$oid]['glass_order_vendor_name'] = $vid > 0 ? (string) ($lookups['vendor'][$vid] ?? '') : '';
            $flatByOrder[$oid]['glass_order_estimation_no'] = (string) ($pr['estimation_no'] ?? '');
        } elseif ($ptype === 'expected_completion') {
            $flatByOrder[$oid]['expected_completion_date'] = $pr['status_date'];
        } elseif ($ptype === 'dispatch') {
            // Do not overwrite production_orders.dispatch_date (PO schedule meta)
            $flatByOrder[$oid]['planning_dispatch_date'] = $pr['status_date'];
        } elseif ($ptype === 'installation') {
            $flatByOrder[$oid]['installation_completed_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['installation_frame_lifting'] = trim((string) ($pr['frame_lifting'] ?? ''));
            $flatByOrder[$oid]['installation_glass_lifting'] = trim((string) ($pr['glass_lifting'] ?? ''));
            $flatByOrder[$oid]['installation_pending_side'] = trim((string) ($pr['pending_side'] ?? ''));
        } elseif ($ptype === 'glass_received') {
            $flatByOrder[$oid]['glass_received_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['glass_received_plant_qty'] = $pr['plant_qty'];
            $flatByOrder[$oid]['glass_received_site_qty'] = $pr['site_qty'];
        }

        $rmk = trim((string) ($pr['remark'] ?? ''));
        if ($rmk !== '') {
            $planningRemarkMap[$oid][$ptype] = [
                'remark' => $rmk,
                'updated_by' => $uid,
            ];
        }
    }

    foreach ($orders as &$ordRow) {
        $oid = (int) $ordRow['id'];
        $iid = (int) ($ordRow['inquiry_id'] ?? 0);
        $cid = (int) ($ordRow['customer_id'] ?? 0);
        $shid = (int) ($ordRow['coating_shade_id'] ?? 0);
        $crid = (int) ($ordRow['created_by'] ?? 0);
        $stid = (int) ($ordRow['site_type_id'] ?? 0);
        $ordRow['inquiry_no'] = $inquiryMap[$iid] ?? '';
        $ordRow['customer_name'] = $customerMap[$cid] ?? '';
        $ordRow['coating_shade_name'] = $shadeMap[$shid] ?? '';
        $ordRow['site_type_name'] = $siteTypeMap[$stid] ?? '';
        $ordRow['created_by_name'] = (string) ($creatorMap[$crid]['name'] ?? '');
        $ordRow['created_by_username'] = (string) ($creatorMap[$crid]['username'] ?? '');
        if (!empty($flatByOrder[$oid])) {
            $ordRow = array_merge($ordRow, $flatByOrder[$oid]);
        }
    }
    unset($ordRow);
}

// Nest sub-orders under parents for list display (1 level)
$ordersById = [];
$childrenByParent = [];
foreach ($orders as $ordNest) {
    $nid = (int) ($ordNest['id'] ?? 0);
    if ($nid <= 0) {
        continue;
    }
    $ordersById[$nid] = $ordNest;
    $ppid = (int) ($ordNest['parent_order_id'] ?? 0);
    if ($ppid > 0) {
        $childrenByParent[$ppid][] = $nid;
    }
}
$displayOrders = [];
$placedIds = [];
foreach ($orders as $ordNest) {
    $nid = (int) ($ordNest['id'] ?? 0);
    $ppid = (int) ($ordNest['parent_order_id'] ?? 0);
    // Skip children here — attached under parent (or shown as orphan root if parent missing)
    if ($ppid > 0 && isset($ordersById[$ppid])) {
        continue;
    }
    $kids = $childrenByParent[$nid] ?? [];
    if (count($kids) > 1) {
        usort($kids, static function (int $a, int $b) use ($ordersById): int {
            return strnatcasecmp(
                (string) ($ordersById[$a]['order_no'] ?? ''),
                (string) ($ordersById[$b]['order_no'] ?? '')
            );
        });
    }
    $ordNest['_is_sub'] = false;
    $ordNest['_has_children'] = !empty($kids);
    $ordNest['_child_count'] = count($kids);
    $ordNest['_parent_label'] = '';
    $displayOrders[] = $ordNest;
    $placedIds[$nid] = true;
    foreach ($kids as $kidId) {
        if (!isset($ordersById[$kidId]) || isset($placedIds[$kidId])) {
            continue;
        }
        $kid = $ordersById[$kidId];
        $kid['_is_sub'] = true;
        $kid['_has_children'] = false;
        $kid['_child_count'] = 0;
        $kid['_parent_label'] = trim((string) ($ordNest['project_no'] ?? ''))
            ?: (trim((string) ($ordNest['order_no'] ?? '')) ?: ('#' . $nid));
        $displayOrders[] = $kid;
        $placedIds[$kidId] = true;
    }
}
// Orphans: parent filtered out / missing
foreach ($orders as $ordNest) {
    $nid = (int) ($ordNest['id'] ?? 0);
    if ($nid <= 0 || isset($placedIds[$nid])) {
        continue;
    }
    $ordNest['_is_sub'] = (int) ($ordNest['parent_order_id'] ?? 0) > 0;
    $ordNest['_has_children'] = !empty($childrenByParent[$nid] ?? []);
    $ordNest['_child_count'] = count($childrenByParent[$nid] ?? []);
    $ordNest['_parent_label'] = '';
    $displayOrders[] = $ordNest;
}
$orders = $displayOrders;

// Admin: Installation-pending families pin to top of grid (idea turat aavi jay)
if (!empty($isAdminView) && $orders) {
    $orderHasInstallPending = static function (array $row): bool {
        $frame = trim((string) ($row['installation_frame_lifting'] ?? ''));
        $glass = trim((string) ($row['installation_glass_lifting'] ?? ''));
        $comp = isset($row['installation_completed_qty']) && $row['installation_completed_qty'] !== null && $row['installation_completed_qty'] !== ''
            ? (int) $row['installation_completed_qty']
            : null;
        if ($frame === '' || $glass === '' || $comp === null) {
            return false;
        }
        $win = (int) ($row['total_window_qty'] ?? 0);
        return max(0, $win - $comp) > 0;
    };
    $pendingBlocks = [];
    $normalBlocks = [];
    $nOrd = count($orders);
    $iOrd = 0;
    while ($iOrd < $nOrd) {
        $block = [$orders[$iOrd]];
        $iOrd++;
        // Keep parent + its subs together
        while ($iOrd < $nOrd && !empty($orders[$iOrd]['_is_sub'])) {
            $block[] = $orders[$iOrd];
            $iOrd++;
        }
        $blockPending = false;
        foreach ($block as $bRow) {
            if ($orderHasInstallPending($bRow)) {
                $blockPending = true;
                break;
            }
        }
        foreach ($block as &$bMark) {
            $bMark['_install_pending_top'] = $blockPending;
        }
        unset($bMark);
        if ($blockPending) {
            foreach ($block as $bRow) {
                $pendingBlocks[] = $bRow;
            }
        } else {
            foreach ($block as $bRow) {
                $normalBlocks[] = $bRow;
            }
        }
    }
    $orders = array_merge($pendingBlocks, $normalBlocks);
}

$wonAvailable = [];
if ($canAdd) {
    $usedInqIds = $pdo->query("SELECT DISTINCT inquiry_id FROM production_orders WHERE inquiry_id IS NOT NULL AND COALESCE(is_active, 1) = 1")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $usedInqIds = array_values(array_filter(array_map('intval', $usedInqIds), fn($v) => $v > 0));
    if ($usedInqIds) {
        $phInq = implode(',', array_fill(0, count($usedInqIds), '?'));
        $stWon = $pdo->prepare("
            SELECT id, inquiry_no
            FROM inquiries
            WHERE status = 'Won' AND is_active = 1 AND id NOT IN ($phInq)
            ORDER BY id DESC
            LIMIT 100
        ");
        $stWon->execute($usedInqIds);
        $wonAvailable = $stWon->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $wonAvailable = $pdo->query("
            SELECT id, inquiry_no
            FROM inquiries
            WHERE status = 'Won' AND is_active = 1
            ORDER BY id DESC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}

$planningStatusesByType = [];
try {
    foreach (array_keys($planningColumns) as $ptype) {
        $st = $pdo->prepare("
            SELECT id, status_name FROM planning_status_masters
            WHERE type = ? AND is_active = 1
            ORDER BY display_order ASC, status_name ASC
        ");
        $st->execute([$ptype]);
        $planningStatusesByType[$ptype] = $st->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
}
$planningStatusesJson = json_encode($planningStatusesByType, JSON_UNESCAPED_UNICODE);

// Default = previous static colors (fallback if DB empty)
$planAccentStatic = [
    'raw_material' => ['top' => '#ffffff', 'bottom' => '#fecdd3', 'accent' => '#e11d48'],
    'hardware' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'measurement_inform' => ['top' => '#ffffff', 'bottom' => '#93c5fd', 'accent' => '#1d4ed8'],
    'final_measurement' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
    'final_production_approval' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'final_production_size' => ['top' => '#ffffff', 'bottom' => '#f9a8d4', 'accent' => '#be185d'],
    'production_report_print' => ['top' => '#ffffff', 'bottom' => '#c4b5fd', 'accent' => '#6d28d9'],
    'production_report_cross_check' => ['top' => '#ffffff', 'bottom' => '#67e8f9', 'accent' => '#0e7490'],
    'production_planning_report' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'plited_integrated_order' => ['top' => '#ffffff', 'bottom' => '#fed7aa', 'accent' => '#ea580c'],
    'material_coating' => ['top' => '#ffffff', 'bottom' => '#fde68a', 'accent' => '#b45309'],
    'hardware_status' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'glass_order_intimation' => ['top' => '#ffffff', 'bottom' => '#a5f3fc', 'accent' => '#0891b2'],
    'glass_type_plant_site' => ['top' => '#ffffff', 'bottom' => '#bfdbfe', 'accent' => '#1d4ed8'],
    'glass_order' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#ea580c'],
    'glass_received' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
    'fabrication' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'expected_completion' => ['top' => '#ffffff', 'bottom' => '#c4b5fd', 'accent' => '#6d28d9'],
    'quality_check' => ['top' => '#ffffff', 'bottom' => '#93c5fd', 'accent' => '#1d4ed8'],
    'packing' => ['top' => '#ffffff', 'bottom' => '#fde68a', 'accent' => '#b45309'],
    'dispatch' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
    'installation' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
];
$planAccent = $planAccentStatic;
try {
    foreach ([
        'card_color' => "ALTER TABLE planning_master_types ADD COLUMN card_color VARCHAR(20) DEFAULT NULL AFTER display_order",
        'card_accent' => "ALTER TABLE planning_master_types ADD COLUMN card_accent VARCHAR(20) DEFAULT NULL AFTER card_color",
    ] as $col => $ddl) {
        try {
            $pdo->query("SELECT `$col` FROM planning_master_types LIMIT 1");
        } catch (Throwable $e) {
            try {
                $pdo->exec($ddl);
            } catch (Throwable $e2) {
            }
        }
    }
    // Seed missing DB colors once per session (avoid slow UPDATEs every page load)
    if (empty($_SESSION['_plan_card_color_seeded'])) {
        $seedRows = $pdo->query("SELECT id, type_key, card_color, card_accent FROM planning_master_types")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $seedUpd = $pdo->prepare("UPDATE planning_master_types SET card_color = ?, card_accent = ? WHERE id = ?");
        foreach ($seedRows as $sr) {
            $key = (string) ($sr['type_key'] ?? '');
            $def = $planAccentStatic[$key] ?? null;
            if (!$def) {
                continue;
            }
            $c = trim((string) ($sr['card_color'] ?? ''));
            $a = trim((string) ($sr['card_accent'] ?? ''));
            if ($c === '' || $a === '') {
                $seedUpd->execute([
                    $c !== '' ? $c : $def['bottom'],
                    $a !== '' ? $a : $def['accent'],
                    (int) $sr['id'],
                ]);
            }
        }
        $_SESSION['_plan_card_color_seeded'] = 1;
    }
    $dbColors = $pdo->query("
        SELECT type_key, card_color, card_accent
        FROM planning_master_types
        WHERE is_active = 1
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($dbColors as $dc) {
        $tk = (string) ($dc['type_key'] ?? '');
        if ($tk === '') {
            continue;
        }
        $bottom = trim((string) ($dc['card_color'] ?? ''));
        $accent = trim((string) ($dc['card_accent'] ?? ''));
        $fallback = $planAccentStatic[$tk] ?? ['top' => '#ffffff', 'bottom' => '#e2e8f0', 'accent' => '#64748b'];
        $planAccent[$tk] = [
            'top' => '#ffffff',
            'bottom' => ($bottom !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $bottom)) ? $bottom : $fallback['bottom'],
            'accent' => ($accent !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $accent)) ? $accent : $fallback['accent'],
        ];
    }
} catch (Throwable $e) {
    $planAccent = $planAccentStatic;
}

$glassVendors = [];
try {
    ensureGlassVendorsSchema($pdo);
    $glassVendors = $pdo->query("SELECT id, vendor_name FROM glass_vendors WHERE is_active = 1 ORDER BY vendor_name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $glassVendors = [];
}
$glassVendorsJson = json_encode($glassVendors, JSON_UNESCAPED_UNICODE);

// Preload planning history (Admin: all; others: shared Marshal stages visible to everyone)
$planningHistoryMap = [];
if ($orders) {
    try {
        $orderIds = array_values(array_unique(array_map('intval', array_column($orders, 'id'))));
        $orderIds = array_filter($orderIds, fn($id) => $id > 0);
        if ($orderIds) {
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $histParams = $orderIds;
            $typeFilterSql = '';
            if (!$isAdminView && is_array($visiblePlanningTypes) && $visiblePlanningTypes) {
                $inList = implode(',', array_map(static fn($t) => $pdo->quote($t), $visiblePlanningTypes));
                $typeFilterSql = " AND planning_type IN ($inList) ";
            }
            $histSql = "
                SELECT production_order_id, planning_type, old_status_name, new_status_name, created_at, changed_by
                FROM production_planning_history
                WHERE production_order_id IN ($placeholders)
                $typeFilterSql
                ORDER BY id DESC
            ";
            $histStmt = $pdo->prepare($histSql);
            $histStmt->execute($histParams);
            $histRows = $histStmt->fetchAll(PDO::FETCH_ASSOC);
            $histUserIds = [];
            foreach ($histRows as $hr) {
                $cuid = (int) ($hr['changed_by'] ?? 0);
                if ($cuid > 0) $histUserIds[$cuid] = $cuid;
            }
            $histUsers = [];
            if ($histUserIds) {
                $phU = implode(',', array_fill(0, count($histUserIds), '?'));
                $uSt = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($phU)");
                $uSt->execute(array_values($histUserIds));
                foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $histUsers[(int) $ur['id']] = $ur;
                }
            }
            foreach ($histRows as $hr) {
                $oid = (int) $hr['production_order_id'];
                $ptype = (string) $hr['planning_type'];
                if (!isset($planningHistoryMap[$oid][$ptype])) {
                    $planningHistoryMap[$oid][$ptype] = [];
                }
                if (count($planningHistoryMap[$oid][$ptype]) >= 8) {
                    continue;
                }
                $cuid = (int) ($hr['changed_by'] ?? 0);
                $hr['changed_by_name'] = (string) ($histUsers[$cuid]['name'] ?? '');
                $hr['changed_by_username'] = (string) ($histUsers[$cuid]['username'] ?? '');
                $planningHistoryMap[$oid][$ptype][] = $hr;
            }
        }
    } catch (Throwable $e) {
    }
}

// Order remarks log (all users' entries visible to everyone with production view)
$orderRemarksMap = [];
if ($orders) {
    try {
        $orderIds = array_values(array_unique(array_map('intval', array_column($orders, 'id'))));
        $orderIds = array_filter($orderIds, static fn($id) => $id > 0);
        if ($orderIds) {
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $rmStmt = $pdo->prepare("
                SELECT id, production_order_id, remark, created_by, created_at
                FROM production_order_remarks
                WHERE production_order_id IN ($placeholders)
                ORDER BY id DESC
            ");
            $rmStmt->execute(array_values($orderIds));
            $rmRows = $rmStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $rmUserIds = [];
            foreach ($rmRows as $rr) {
                $uid = (int) ($rr['created_by'] ?? 0);
                if ($uid > 0) {
                    $rmUserIds[$uid] = $uid;
                }
            }
            $rmUsers = [];
            if ($rmUserIds) {
                $phU = implode(',', array_fill(0, count($rmUserIds), '?'));
                $uSt = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($phU)");
                $uSt->execute(array_values($rmUserIds));
                foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $rmUsers[(int) $ur['id']] = $ur;
                }
            }
            foreach ($rmRows as $rr) {
                $oid = (int) $rr['production_order_id'];
                $uid = (int) ($rr['created_by'] ?? 0);
                $by = trim((string) ($rmUsers[$uid]['name'] ?? ''))
                    ?: trim((string) ($rmUsers[$uid]['username'] ?? ''))
                    ?: 'User';
                $atRaw = (string) ($rr['created_at'] ?? '');
                $at = $atRaw !== '' ? date('d M Y, h:i A', strtotime($atRaw)) : '';
                if (!isset($orderRemarksMap[$oid])) {
                    $orderRemarksMap[$oid] = [];
                }
                $orderRemarksMap[$oid][] = [
                    'id' => (int) $rr['id'],
                    'remark' => (string) ($rr['remark'] ?? ''),
                    'by' => $by,
                    'at' => $at,
                ];
            }
        }
    } catch (Throwable $e) {
    }
}

if (!empty($isSiteClearancePendingView)) {
    $pageTitle = 'Site Clearance Pending';
    $activeNav = 'production_site_clearance';
}
include dirname(__DIR__) . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 fade-in flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-1" style="color: var(--text-primary);"><?= !empty($isSiteClearancePendingView) ? 'Site Clearance Pending' : 'Production Orders' ?></h4>
        <p class="mb-0" style="color: var(--text-muted);"><?= !empty($isSiteClearancePendingView) ? 'Active production orders waiting for site clearance.' : 'Won inquiries and manual projects for production.' ?></p>
    </div>
    <?php if ($canAdd && empty($isSiteClearancePendingView)): ?>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($wonAvailable): ?>
            <div class="dropdown">
                <button class="btn btn-outline-success dropdown-toggle" type="button" data-bs-toggle="dropdown">
                    <i class="bi bi-trophy me-1"></i>From Won Inquiry
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0" style="max-height:280px;overflow:auto;min-width:260px;">
                    <?php foreach ($wonAvailable as $w): ?>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>pages/production_order_create.php?inquiry_id=<?= (int) $w['id'] ?>">
                                <?= htmlspecialchars(normalizeInquiryNo((string) $w['inquiry_no'], (int) $w['id'])) ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>pages/production_order_create.php" class="btn btn-primary shadow-sm">
            <i class="bi bi-plus-lg me-1"></i>Create Manual
        </a>
    </div>
    <?php endif; ?>
                    </div>

<div class="card border-0 shadow-sm fade-in mb-4">
    <div class="card-body">
        <form method="GET" id="prodFilterForm" class="row g-2 align-items-end">
            <?php if (!empty($isSiteClearancePendingView)): ?>
                <input type="hidden" name="site_clearance" value="pending">
            <?php endif; ?>
            <div class="col-md-3 col-12 prod-filter-search">
                <label class="form-label text-muted small fw-bold mb-1">Search</label>
                <input type="text" name="q" id="prodFilterQ" value="<?= htmlspecialchars($q) ?>" class="form-control" placeholder="Search by project no, name">
            </div>
            <div class="col-md-1 col-6 prod-filter-ordertype">
                <label class="form-label text-muted small fw-bold mb-1">Order Type</label>
                <select name="order_type" id="prodFilterOrderType" class="form-select js-select2" data-placeholder="Select order type" data-search="off" data-allow-clear="off">
                    <option value="All" <?= $filterOrderType === 'All' ? 'selected' : '' ?>>All</option>
                    <?php foreach ($orderTypeFilterOptions as $otOpt): ?>
                        <option value="<?= htmlspecialchars($otOpt) ?>" <?= $filterOrderType === $otOpt ? 'selected' : '' ?>>
                            <?= htmlspecialchars($otOpt) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 col-6 prod-filter-sitetype">
                <label class="form-label text-muted small fw-bold mb-1">Site Type</label>
                <select name="work" id="prodFilterWork" class="form-select js-select2" data-placeholder="Select site type" data-allow-clear="off">
                    <option value="All" <?= $filterWork === 'All' ? 'selected' : '' ?>>All</option>
                    <?php foreach ($siteTypesFilter as $stOpt): ?>
                        <option value="<?= (int) $stOpt['id'] ?>" <?= (string) $filterWork === (string) (int) $stOpt['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($stOpt['site_type_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1 col-6 prod-filter-status">
                <label class="form-label text-muted small fw-bold mb-1">Status</label>
                <select name="status" id="prodFilterStatus" class="form-select js-select2" data-placeholder="Status" data-search="off" data-allow-clear="off">
                    <option value="All" <?= $filterStatus === 'All' ? 'selected' : '' ?>>All</option>
                    <option value="Pending" <?= $filterStatus === 'Pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="Completed" <?= $filterStatus === 'Completed' ? 'selected' : '' ?>>Completed</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted small fw-bold mb-1">Sort by Order No.</label>
                <select name="sort" id="prodFilterSort" class="form-select js-select2" data-placeholder="Sort" data-search="off" data-allow-clear="off">
                    <option value="order_no_desc" <?= $sortBy === 'order_no_desc' ? 'selected' : '' ?>>Order No Recent</option>
                    <option value="order_no_asc" <?= $sortBy === 'order_no_asc' ? 'selected' : '' ?>>Order No Older</option>
                </select>
            </div>
            <div class="col-md-2 col-6 prod-filter-date">
                <label class="form-label text-muted small fw-bold mb-1">Date</label>
                <input type="date" name="date" id="prodFilterDate" class="form-control"
                       value="<?= htmlspecialchars($filterDate) ?>" title="Filter by date" aria-label="Date">
            </div>
            <div class="col-md-1 col-6 d-flex gap-2 align-items-end">
                <a href="<?= BASE_URL ?>pages/production.php<?= !empty($isSiteClearancePendingView) ? '?site_clearance=pending' : '?status=Pending' ?>" id="prodFilterReset" class="btn btn-outline-secondary prod-filter-reset is-idle" aria-disabled="true">Reset</a>
            </div>
        </form>
        <style>
        /* Production page: hide Select2 clear (X) icons */
        .lms-main .select2-selection__clear {
            display: none !important;
        }
        .prod-filter-reset.is-idle {
            cursor: default !important;
            opacity: .55;
            pointer-events: none;
        }
        .prod-filter-reset.is-active {
            cursor: pointer !important;
            opacity: 1;
            pointer-events: auto;
        }
        /* Search — slightly compact */
        .prod-filter-search {
            max-width: 260px;
        }
        /* Order Type / Site Type — compact widths */
        .prod-filter-ordertype {
            max-width: 140px;
        }
        .prod-filter-ordertype .select2-container {
            width: 100% !important;
            max-width: 140px;
        }
        .prod-filter-sitetype {
            max-width: 180px;
        }
        .prod-filter-sitetype .select2-container {
            width: 100% !important;
            max-width: 180px;
        }
        .prod-filter-status {
            max-width: 140px;
        }
        .prod-filter-status .select2-container {
            width: 100% !important;
            max-width: 140px;
        }
        .prod-filter-date {
            max-width: 170px;
        }
        @media (max-width: 767px) {
            .prod-filter-search,
            .prod-filter-ordertype,
            .prod-filter-sitetype,
            .prod-filter-status,
            .prod-filter-date { max-width: none; }
            .prod-filter-ordertype .select2-container,
            .prod-filter-sitetype .select2-container,
            .prod-filter-status .select2-container { max-width: none; }
        }
        </style>
        <script>
        (function () {
            var DEFAULTS = { q: '', order_type: 'All', work: 'All', status: <?= !empty($isSiteClearancePendingView) ? "'All'" : "'Pending'" ?>, sort: 'order_no_desc', date: '' };
            var searchTimer = null;
            function val(el) {
                if (!el) return '';
                return String(el.value || '').trim();
            }
            function isDirty() {
                var q = val(document.getElementById('prodFilterQ'));
                var ot = val(document.getElementById('prodFilterOrderType')) || 'All';
                var work = val(document.getElementById('prodFilterWork')) || 'All';
                var status = val(document.getElementById('prodFilterStatus')) || 'All';
                var sort = val(document.getElementById('prodFilterSort')) || 'order_no_desc';
                var d = val(document.getElementById('prodFilterDate'));
                if (ot === '') ot = 'All';
                if (work === '') work = 'All';
                if (status === '') status = 'All';
                return q !== DEFAULTS.q
                    || ot !== DEFAULTS.order_type
                    || work !== DEFAULTS.work
                    || status !== DEFAULTS.status
                    || sort !== DEFAULTS.sort
                    || d !== DEFAULTS.date;
            }
            function syncReset() {
                var btn = document.getElementById('prodFilterReset');
                if (!btn) return;
                var dirty = isDirty();
                btn.classList.toggle('is-idle', !dirty);
                btn.classList.toggle('is-active', dirty);
                btn.setAttribute('aria-disabled', dirty ? 'false' : 'true');
                if (dirty) {
                    btn.removeAttribute('tabindex');
                } else {
                    btn.setAttribute('tabindex', '-1');
                }
            }
            function submitForm() {
                var form = document.getElementById('prodFilterForm');
                if (form) form.submit();
            }
            function bind() {
                var form = document.getElementById('prodFilterForm');
                if (!form) return;
                var q = document.getElementById('prodFilterQ');
                if (q) {
                    q.addEventListener('input', function () {
                        syncReset();
                        if (searchTimer) clearTimeout(searchTimer);
                        searchTimer = setTimeout(submitForm, 500);
                    });
                    q.addEventListener('keydown', function (e) {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            if (searchTimer) clearTimeout(searchTimer);
                            submitForm();
                        }
                    });
                }
                ['prodFilterOrderType', 'prodFilterWork', 'prodFilterStatus', 'prodFilterSort', 'prodFilterDate'].forEach(function (id) {
                    var el = document.getElementById(id);
                    if (!el) return;
                    el.addEventListener('change', function () {
                        syncReset();
                        submitForm();
                    });
                });
                if (window.jQuery) {
                    jQuery('#prodFilterOrderType, #prodFilterWork, #prodFilterStatus, #prodFilterSort')
                        .on('change select2:select select2:clear', function () {
                            syncReset();
                            submitForm();
                        });
                }
                syncReset();
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function () {
                    setTimeout(bind, 50);
                });
            } else {
                setTimeout(bind, 50);
            }
        })();
        </script>
    </div>
                    </div>

<?php
$planShort = [
    'raw_material' => 'Raw Material',
    'hardware' => 'Hardware',
    'measurement_inform' => 'Measurements',
    'final_measurement' => 'Final Measurement',
    'final_production_approval' => 'Final Production Approval',
    'final_production_size' => 'Final Production Size',
    'production_report_print' => 'Production Report Print',
    'production_report_cross_check' => 'Production Report Cross check',
    'production_planning_report' => 'Production Planning as per Report',
    'plited_integrated_order' => 'Plited & Integrated Order Status',
    'material_coating' => 'Material Coating',
    'hardware_status' => 'Hardware Status',
    'glass_order_intimation' => 'Glass Order Intimation',
    'glass_type_plant_site' => 'Glass Type / Ordered Qty / Exp. Delivery',
    'glass_order' => 'Glass Order Status',
    'glass_received' => 'Glass received Status',
    'fabrication' => 'Fabrication',
    'expected_completion' => 'Expected Completion',
    'quality_check' => 'Quality Check',
    'packing' => 'Packing',
    'dispatch' => 'Dispatch Status & Date',
    'installation' => 'Installation / Frame & Glass Lifting',
];
$planOwners = [
    'raw_material' => 'Tejas & Jyoti',
    'hardware' => 'Sagar & Jyoti',
    'measurement_inform' => 'Marshal / Lead',
    'final_measurement' => 'Gautam',
    'final_production_approval' => 'Marshal',
    'final_production_size' => 'Dolly',
    'production_report_print' => 'Disha',
    'production_report_cross_check' => 'Marshal',
    'production_planning_report' => 'Jay',
    'plited_integrated_order' => 'Jyoti & Jay',
    'material_coating' => 'Tejas',
    'hardware_status' => 'Sagar',
    'glass_order_intimation' => 'Jay',
    'glass_type_plant_site' => 'Jay',
    'glass_order' => 'Jyoti',
    'glass_received' => 'Jay',
    'fabrication' => 'Tejas',
    'expected_completion' => 'Jay & Tejas',
    'quality_check' => 'Tejas & Sagar',
    'packing' => 'Jay',
    'dispatch' => 'Jay',
    'installation' => 'Gautam / Marshal',
];
?>

<?php if (!$orders): ?>
    <div class="card border-0 shadow-sm fade-in">
        <div class="card-body text-center text-muted py-5">No production orders yet.</div>
                    </div>
<?php else: ?>
<div class="prod-card-grid fade-in">
    <?php $srNo = 0; foreach ($orders as $o):
        $srNo++;
        $statusClass = match ($o['status']) {
            'Pending' => 'prod-status-pending',
            'In Production' => 'prod-status-progress',
            'Completed' => 'prod-status-done',
            default => 'prod-status-other'
        };
        $leadDisplay = trim((string) ($o['lead_name'] ?: ($o['customer_name'] ?? ''))) ?: '—';
        $createdBy = trim((string) ($o['created_by_name'] ?? '')) ?: trim((string) ($o['created_by_username'] ?? '')) ?: '—';
        $startTxt = !empty($o['start_date']) ? date('d M Y', strtotime($o['start_date'])) : '—';
        $dispatchTxt = !empty($o['dispatch_date']) ? date('d M Y', strtotime($o['dispatch_date'])) : '—';
        $inqNo = !empty($o['inquiry_no']) ? normalizeInquiryNo((string) $o['inquiry_no'], (int) ($o['inquiry_id'] ?? 0)) : '';

        // Site Clearance Pending module: brief card only (no stage checklist / planning grid)
        if (!empty($isSiteClearancePendingView)) {
            $plannedDispatchYmdSc = !empty($o['dispatch_date']) ? date('Y-m-d', strtotime((string) $o['dispatch_date'])) : '';
            $dispatchTimingSc = ($plannedDispatchYmdSc !== '')
                ? productionDispatchTiming($plannedDispatchYmdSc, null)
                : null;
            $scOnBrief = (int) ($o['site_clearance'] ?? 0) === 1;
            ?>
    <article class="prod-order-card prod-sc-brief is-expanded" data-order-id="<?= (int) $o['id'] ?>">
        <div class="prod-order-head is-static">
            <div class="prod-order-sr" title="Order No."><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></div>
            <div class="prod-order-head-main">
                <div class="prod-order-no"><?= htmlspecialchars((string) $o['project_no']) ?></div>
                <h5 class="prod-order-title"><?= htmlspecialchars((string) $o['project_name']) ?></h5>
                <div class="prod-order-head-meta">
                    <span>Order Type <strong><?= htmlspecialchars(trim((string) ($o['order_type'] ?? '')) ?: '—') ?></strong></span>
                </div>
            </div>
            <div class="prod-order-head-side">
                <span class="prod-status-badge <?= $statusClass ?>"><?= htmlspecialchars((string) $o['status']) ?></span>
                <?php if ($canEdit): ?>
                    <a href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $o['id'] ?>" class="btn btn-sm btn-light border" title="Edit">
                        <i class="bi bi-pencil"></i>
                    </a>
                <?php endif; ?>
            </div>
        </div>
        <div class="prod-order-body" data-role="order-body" style="display:block;">
            <div class="prod-order-meta">
                <div><span>Order No.</span><strong><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></strong></div>
                <div><span>Order Type</span><strong><?= htmlspecialchars(trim((string) ($o['order_type'] ?? '')) ?: '—') ?></strong></div>
                <div><span>Site Type</span><strong><?= htmlspecialchars(trim((string) ($o['site_type_name'] ?? '')) ?: '—') ?></strong></div>
                <div><span>Windows</span><strong><?= (int) $o['total_window_qty'] ?></strong></div>
                <div><span>Shade</span><strong><?= htmlspecialchars(trim((string) ($o['coating_shade_name'] ?? '')) ?: '—') ?></strong></div>
                <div><span>Start</span><strong><?= htmlspecialchars($startTxt) ?></strong></div>
                <div data-role="dispatch-meta">
                    <span>Dispatch</span>
                    <strong><?= htmlspecialchars($dispatchTxt) ?></strong>
                    <?php if ($dispatchTimingSc): ?>
                        <span class="prod-dispatch-timing is-<?= htmlspecialchars($dispatchTimingSc['tone']) ?>"><?= htmlspecialchars($dispatchTimingSc['label']) ?></span>
                    <?php endif; ?>
                </div>
                <div><span>Created</span><strong><?= htmlspecialchars($createdBy) ?></strong></div>
                <?php if ($canSiteClearance): ?>
                <div class="prod-site-clearance" data-role="site-clearance-wrap">
                    <span>Site Clearance</span>
                    <label class="prod-sc-check">
                        <input type="checkbox" class="form-check-input"
                               data-role="site-clearance"
                               data-order-id="<?= (int) $o['id'] ?>"
                               <?= $scOnBrief ? 'checked' : '' ?>
                               onchange="toggleSiteClearance(this)">
                        <strong data-role="site-clearance-label"><?= $scOnBrief ? 'Yes' : 'No' ?></strong>
                    </label>
                </div>
                <?php else: ?>
                <div><span>Site Clearance</span><strong><?= $scOnBrief ? 'Yes' : 'No' ?></strong></div>
                <?php endif; ?>
            </div>
        </div>
    </article>
            <?php
            continue;
        }

        $planCellsAll = [
            'raw_material' => [
                'status' => trim((string) ($o['raw_material_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['raw_material_status_id'] ?? 0),
                'by' => trim((string) ($o['raw_material_updated_by_name'] ?? '')) ?: trim((string) ($o['raw_material_updated_by_username'] ?? '')),
                'at' => !empty($o['raw_material_updated_at']) ? date('d M Y, h:i A', strtotime($o['raw_material_updated_at'])) : '',
                'set' => trim((string) ($o['raw_material_status_name'] ?? '')) !== '',
            ],
            'hardware' => [
                'status' => trim((string) ($o['hardware_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['hardware_status_id'] ?? 0),
                'by' => trim((string) ($o['hardware_updated_by_name'] ?? '')) ?: trim((string) ($o['hardware_updated_by_username'] ?? '')),
                'at' => !empty($o['hardware_updated_at']) ? date('d M Y, h:i A', strtotime($o['hardware_updated_at'])) : '',
                'set' => trim((string) ($o['hardware_status_name'] ?? '')) !== '',
            ],
            'measurement_inform' => [
                'status' => trim((string) ($o['measurement_inform_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['measurement_inform_status_id'] ?? 0),
                'by' => trim((string) ($o['measurement_inform_updated_by_name'] ?? '')) ?: trim((string) ($o['measurement_inform_updated_by_username'] ?? '')),
                'at' => !empty($o['measurement_inform_updated_at']) ? date('d M Y, h:i A', strtotime($o['measurement_inform_updated_at'])) : '',
                'set' => trim((string) ($o['measurement_inform_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'final_measurement' => (static function () use ($o) {
                $fmStatus = trim((string) ($o['final_measurement_status_name'] ?? ''));
                $fmQty = isset($o['final_measurement_qty']) && $o['final_measurement_qty'] !== null && $o['final_measurement_qty'] !== ''
                    ? (int) $o['final_measurement_qty']
                    : null;
                $win = (int) ($o['total_window_qty'] ?? 0);
                $pend = ($fmQty !== null) ? max(0, $win - $fmQty) : null;
                $statusShow = $fmStatus !== '' ? $fmStatus : 'Not set';
                if (strtolower($fmStatus) === 'partial' && $fmQty !== null) {
                    $statusShow = 'Partial · Measured ' . $fmQty . ' · Pending ' . $pend;
                } elseif (strtolower($fmStatus) === 'complete' && $fmQty !== null) {
                    $statusShow = 'Complete · Qty ' . $fmQty;
                }
                return [
                    'status' => $statusShow,
                    'status_name' => $fmStatus,
                    'status_id' => (int) ($o['final_measurement_status_id'] ?? 0),
                    'by' => trim((string) ($o['final_measurement_updated_by_name'] ?? '')) ?: trim((string) ($o['final_measurement_updated_by_username'] ?? '')),
                    'at' => !empty($o['final_measurement_updated_at']) ? date('d M Y, h:i A', strtotime($o['final_measurement_updated_at'])) : '',
                    'set' => $fmStatus !== '',
                    'measured_qty' => $fmQty,
                    'pending_qty' => $pend,
                    'status_date' => !empty($o['final_measurement_date']) ? date('Y-m-d', strtotime($o['final_measurement_date'])) : '',
                    'status_date_disp' => !empty($o['final_measurement_date']) ? date('d M Y', strtotime($o['final_measurement_date'])) : '',
                ];
            })(),
            'final_production_approval' => [
                'status' => trim((string) ($o['final_production_approval_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['final_production_approval_status_id'] ?? 0),
                'by' => trim((string) ($o['final_production_approval_updated_by_name'] ?? '')) ?: trim((string) ($o['final_production_approval_updated_by_username'] ?? '')),
                'at' => !empty($o['final_production_approval_updated_at']) ? date('d M Y, h:i A', strtotime($o['final_production_approval_updated_at'])) : '',
                'set' => trim((string) ($o['final_production_approval_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'final_production_size' => [
                'status' => trim((string) ($o['final_production_size_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['final_production_size_status_id'] ?? 0),
                'by' => trim((string) ($o['final_production_size_updated_by_name'] ?? '')) ?: trim((string) ($o['final_production_size_updated_by_username'] ?? '')),
                'at' => !empty($o['final_production_size_updated_at']) ? date('d M Y, h:i A', strtotime($o['final_production_size_updated_at'])) : '',
                'set' => trim((string) ($o['final_production_size_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => !empty($o['final_production_size_date']) ? date('Y-m-d', strtotime($o['final_production_size_date'])) : '',
                'status_date_disp' => !empty($o['final_production_size_date']) ? date('d M Y', strtotime($o['final_production_size_date'])) : '',
                'complete_date' => !empty($o['final_production_size_complete_date']) ? date('Y-m-d', strtotime($o['final_production_size_complete_date'])) : '',
                'complete_date_disp' => !empty($o['final_production_size_complete_date']) ? date('d M Y', strtotime($o['final_production_size_complete_date'])) : '',
            ],
            'production_report_print' => [
                'status' => trim((string) ($o['production_report_print_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['production_report_print_status_id'] ?? 0),
                'by' => trim((string) ($o['production_report_print_updated_by_name'] ?? '')) ?: trim((string) ($o['production_report_print_updated_by_username'] ?? '')),
                'at' => !empty($o['production_report_print_updated_at']) ? date('d M Y, h:i A', strtotime($o['production_report_print_updated_at'])) : '',
                'set' => trim((string) ($o['production_report_print_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => !empty($o['production_report_print_date']) ? date('Y-m-d', strtotime($o['production_report_print_date'])) : '',
                'status_date_disp' => !empty($o['production_report_print_date']) ? date('d M Y', strtotime($o['production_report_print_date'])) : '',
                'complete_date' => !empty($o['production_report_print_complete_date']) ? date('Y-m-d', strtotime($o['production_report_print_complete_date'])) : '',
                'complete_date_disp' => !empty($o['production_report_print_complete_date']) ? date('d M Y', strtotime($o['production_report_print_complete_date'])) : '',
            ],
            'production_report_cross_check' => [
                'status' => trim((string) ($o['production_report_cross_check_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['production_report_cross_check_status_id'] ?? 0),
                'by' => trim((string) ($o['production_report_cross_check_updated_by_name'] ?? '')) ?: trim((string) ($o['production_report_cross_check_updated_by_username'] ?? '')),
                'at' => !empty($o['production_report_cross_check_updated_at']) ? date('d M Y, h:i A', strtotime($o['production_report_cross_check_updated_at'])) : '',
                'set' => trim((string) ($o['production_report_cross_check_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => !empty($o['production_report_cross_check_date']) ? date('Y-m-d', strtotime($o['production_report_cross_check_date'])) : '',
                'status_date_disp' => !empty($o['production_report_cross_check_date']) ? date('d M Y', strtotime($o['production_report_cross_check_date'])) : '',
                'complete_date' => !empty($o['production_report_cross_check_complete_date']) ? date('Y-m-d', strtotime($o['production_report_cross_check_complete_date'])) : '',
                'complete_date_disp' => !empty($o['production_report_cross_check_complete_date']) ? date('d M Y', strtotime($o['production_report_cross_check_complete_date'])) : '',
            ],
            'production_planning_report' => [
                'status' => trim((string) ($o['production_planning_report_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['production_planning_report_status_id'] ?? 0),
                'by' => trim((string) ($o['production_planning_report_updated_by_name'] ?? '')) ?: trim((string) ($o['production_planning_report_updated_by_username'] ?? '')),
                'at' => !empty($o['production_planning_report_updated_at']) ? date('d M Y, h:i A', strtotime($o['production_planning_report_updated_at'])) : '',
                'set' => trim((string) ($o['production_planning_report_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'plited_integrated_order' => [
                'status' => trim((string) ($o['plited_integrated_order_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['plited_integrated_order_status_id'] ?? 0),
                'by' => trim((string) ($o['plited_integrated_order_updated_by_name'] ?? '')) ?: trim((string) ($o['plited_integrated_order_updated_by_username'] ?? '')),
                'at' => !empty($o['plited_integrated_order_updated_at']) ? date('d M Y, h:i A', strtotime($o['plited_integrated_order_updated_at'])) : '',
                'set' => trim((string) ($o['plited_integrated_order_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'material_coating' => [
                'status' => trim((string) ($o['material_coating_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['material_coating_status_id'] ?? 0),
                'by' => trim((string) ($o['material_coating_updated_by_name'] ?? '')) ?: trim((string) ($o['material_coating_updated_by_username'] ?? '')),
                'at' => !empty($o['material_coating_updated_at']) ? date('d M Y, h:i A', strtotime($o['material_coating_updated_at'])) : '',
                'set' => trim((string) ($o['material_coating_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'hardware_status' => [
                'status' => trim((string) ($o['hardware_status_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['hardware_status_status_id'] ?? 0),
                'by' => trim((string) ($o['hardware_status_updated_by_name'] ?? '')) ?: trim((string) ($o['hardware_status_updated_by_username'] ?? '')),
                'at' => !empty($o['hardware_status_updated_at']) ? date('d M Y, h:i A', strtotime($o['hardware_status_updated_at'])) : '',
                'set' => trim((string) ($o['hardware_status_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'glass_order_intimation' => [
                'status' => trim((string) ($o['glass_order_intimation_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['glass_order_intimation_status_id'] ?? 0),
                'by' => trim((string) ($o['glass_order_intimation_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_order_intimation_updated_by_username'] ?? '')),
                'at' => !empty($o['glass_order_intimation_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_order_intimation_updated_at'])) : '',
                'set' => trim((string) ($o['glass_order_intimation_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'glass_type_plant_site' => (static function () use ($o) {
                $plant = isset($o['glass_type_plant_qty']) && $o['glass_type_plant_qty'] !== null && $o['glass_type_plant_qty'] !== ''
                    ? (int) $o['glass_type_plant_qty'] : null;
                $site = isset($o['glass_type_site_qty']) && $o['glass_type_site_qty'] !== null && $o['glass_type_site_qty'] !== ''
                    ? (int) $o['glass_type_site_qty'] : null;
                $plantExp = !empty($o['glass_type_plant_exp_date']) ? (string) $o['glass_type_plant_exp_date'] : '';
                $siteExp = !empty($o['glass_type_site_exp_date']) ? (string) $o['glass_type_site_exp_date'] : '';
                $hasPlantSite = ($plant !== null || $site !== null);
                $parts = [];
                if ($hasPlantSite) {
                    $parts[] = 'Plant ' . (int) ($plant ?? 0) . ' · Site ' . (int) ($site ?? 0);
                    if ($plantExp !== '') {
                        $parts[] = 'Plant Exp ' . date('d M Y', strtotime($plantExp));
                    }
                    if ($siteExp !== '') {
                        $parts[] = 'Site Exp ' . date('d M Y', strtotime($siteExp));
                    }
                }
                return [
                    'status' => $parts ? implode(' · ', $parts) : 'Not set',
                    'status_id' => (int) ($o['glass_type_plant_site_status_id'] ?? 0),
                    'by' => trim((string) ($o['glass_type_plant_site_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_type_plant_site_updated_by_username'] ?? '')),
                    'at' => !empty($o['glass_type_plant_site_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_type_plant_site_updated_at'])) : '',
                    'set' => $hasPlantSite,
                    'measured_qty' => null,
                    'status_date' => $plantExp !== '' ? date('Y-m-d', strtotime($plantExp)) : '',
                    'status_date_disp' => $plantExp !== '' ? date('d M Y', strtotime($plantExp)) : '',
                    'complete_date' => $siteExp !== '' ? date('Y-m-d', strtotime($siteExp)) : '',
                    'complete_date_disp' => $siteExp !== '' ? date('d M Y', strtotime($siteExp)) : '',
                    'plant_qty' => $plant,
                    'site_qty' => $site,
                ];
            })(),
            'glass_order' => (static function ($o) {
                $st = trim((string) ($o['glass_order_status_name'] ?? ''));
                $set = $st !== '';
                $parts = $set ? [$st] : [];
                if (!empty($o['glass_order_date'])) $parts[] = date('d M Y', strtotime($o['glass_order_date']));
                if (trim((string) ($o['glass_order_vendor_name'] ?? '')) !== '') $parts[] = trim((string) $o['glass_order_vendor_name']);
                if (trim((string) ($o['glass_order_estimation_no'] ?? '')) !== '') $parts[] = 'Est ' . trim((string) $o['glass_order_estimation_no']);
                return [
                    'status' => $set ? implode(' · ', $parts) : 'Not set',
                    'status_id' => (int) ($o['glass_order_status_id'] ?? 0),
                    'by' => trim((string) ($o['glass_order_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_order_updated_by_username'] ?? '')),
                    'at' => !empty($o['glass_order_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_order_updated_at'])) : '',
                    'set' => $set,
                    'measured_qty' => null,
                    'status_date' => !empty($o['glass_order_date']) ? date('Y-m-d', strtotime($o['glass_order_date'])) : '',
                    'status_date_disp' => !empty($o['glass_order_date']) ? date('d M Y', strtotime($o['glass_order_date'])) : '',
                    'vendor_id' => (int) ($o['glass_order_vendor_id'] ?? 0),
                    'vendor_name' => trim((string) ($o['glass_order_vendor_name'] ?? '')),
                    'estimation_no' => trim((string) ($o['glass_order_estimation_no'] ?? '')),
                ];
            })($o),
            'glass_received' => (static function () use ($o) {
                $st = trim((string) ($o['glass_received_status_name'] ?? ''));
                $plant = isset($o['glass_received_plant_qty']) && $o['glass_received_plant_qty'] !== null && $o['glass_received_plant_qty'] !== ''
                    ? (int) $o['glass_received_plant_qty'] : null;
                $site = isset($o['glass_received_site_qty']) && $o['glass_received_site_qty'] !== null && $o['glass_received_site_qty'] !== ''
                    ? (int) $o['glass_received_site_qty'] : null;
                $qty = isset($o['glass_received_qty']) && $o['glass_received_qty'] !== null && $o['glass_received_qty'] !== ''
                    ? (int) $o['glass_received_qty'] : null;
                // Legacy: only total saved → treat as unset plant/site split
                $hasSplit = $plant !== null || $site !== null;
                $statusShow = $st !== '' ? $st : 'Not set';
                if ($st !== '' && $hasSplit) {
                    $statusShow = $st . ' · Plant ' . (int) ($plant ?? 0) . ' · Site ' . (int) ($site ?? 0);
                } elseif ($st !== '' && $qty !== null) {
                    $statusShow = $st . ' · QTY ' . $qty;
                }
                return [
                    'status' => $statusShow,
                    'status_id' => (int) ($o['glass_received_status_id'] ?? 0),
                    'by' => trim((string) ($o['glass_received_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_received_updated_by_username'] ?? '')),
                    'at' => !empty($o['glass_received_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_received_updated_at'])) : '',
                    'set' => $st !== '',
                    'measured_qty' => $qty,
                    'plant_qty' => $plant,
                    'site_qty' => $site,
                    'status_date' => '',
                ];
            })(),
            'fabrication' => [
                'status' => trim((string) ($o['fabrication_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['fabrication_status_id'] ?? 0),
                'by' => trim((string) ($o['fabrication_updated_by_name'] ?? '')) ?: trim((string) ($o['fabrication_updated_by_username'] ?? '')),
                'at' => !empty($o['fabrication_updated_at']) ? date('d M Y, h:i A', strtotime($o['fabrication_updated_at'])) : '',
                'set' => trim((string) ($o['fabrication_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'expected_completion' => [
                'status' => !empty($o['expected_completion_date'])
                    ? date('d M Y', strtotime($o['expected_completion_date']))
                    : 'Not set',
                'status_id' => (int) ($o['expected_completion_status_id'] ?? 0),
                'by' => trim((string) ($o['expected_completion_updated_by_name'] ?? '')) ?: trim((string) ($o['expected_completion_updated_by_username'] ?? '')),
                'at' => !empty($o['expected_completion_updated_at']) ? date('d M Y, h:i A', strtotime($o['expected_completion_updated_at'])) : '',
                'set' => !empty($o['expected_completion_date']),
                'measured_qty' => null,
                'status_date' => !empty($o['expected_completion_date']) ? date('Y-m-d', strtotime($o['expected_completion_date'])) : '',
                'status_date_disp' => !empty($o['expected_completion_date']) ? date('d M Y', strtotime($o['expected_completion_date'])) : '',
            ],
            'quality_check' => [
                'status' => trim((string) ($o['quality_check_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['quality_check_status_id'] ?? 0),
                'by' => trim((string) ($o['quality_check_updated_by_name'] ?? '')) ?: trim((string) ($o['quality_check_updated_by_username'] ?? '')),
                'at' => !empty($o['quality_check_updated_at']) ? date('d M Y, h:i A', strtotime($o['quality_check_updated_at'])) : '',
                'set' => trim((string) ($o['quality_check_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'packing' => [
                'status' => trim((string) ($o['packing_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['packing_status_id'] ?? 0),
                'by' => trim((string) ($o['packing_updated_by_name'] ?? '')) ?: trim((string) ($o['packing_updated_by_username'] ?? '')),
                'at' => !empty($o['packing_updated_at']) ? date('d M Y, h:i A', strtotime($o['packing_updated_at'])) : '',
                'set' => trim((string) ($o['packing_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'dispatch' => (static function () use ($o) {
                $planDt = !empty($o['planning_dispatch_date']) ? $o['planning_dispatch_date'] : null;
                $st = trim((string) ($o['dispatch_status_name'] ?? ''));
                $set = $st !== '' && !empty($planDt);
                return [
                    'status' => $set
                        ? ($st . ' · ' . date('d M Y', strtotime($planDt)))
                        : 'Not set',
                    'status_name' => $st,
                    'status_id' => (int) ($o['dispatch_status_id'] ?? 0),
                    'by' => trim((string) ($o['dispatch_updated_by_name'] ?? '')) ?: trim((string) ($o['dispatch_updated_by_username'] ?? '')),
                    'at' => !empty($o['dispatch_updated_at']) ? date('d M Y, h:i A', strtotime($o['dispatch_updated_at'])) : '',
                    'set' => $set,
                    'measured_qty' => null,
                    'status_date' => $planDt ? date('Y-m-d', strtotime($planDt)) : '',
                    'status_date_disp' => $planDt ? date('d M Y', strtotime($planDt)) : '',
                ];
            })(),
            'installation' => (static function () use ($o) {
                $comp = isset($o['installation_completed_qty']) && $o['installation_completed_qty'] !== null && $o['installation_completed_qty'] !== ''
                    ? (int) $o['installation_completed_qty']
                    : null;
                $frame = trim((string) ($o['installation_frame_lifting'] ?? ''));
                $glass = trim((string) ($o['installation_glass_lifting'] ?? ''));
                $pendSide = trim((string) ($o['installation_pending_side'] ?? ''));
                $win = (int) ($o['total_window_qty'] ?? 0);
                $pend = $comp !== null ? max(0, $win - $comp) : null;
                $set = $frame !== '' && $glass !== '' && $comp !== null;
                $parts = [];
                if ($frame !== '') {
                    $parts[] = 'Frame ' . $frame;
                }
                if ($glass !== '') {
                    $parts[] = 'Glass ' . $glass;
                }
                if ($comp !== null) {
                    $parts[] = 'Completed ' . $comp;
                    $pendLabel = 'Pending ' . (int) $pend;
                    if ($pend > 0 && $pendSide === 'client') {
                        $pendLabel .= ' (Client side)';
                    } elseif ($pend > 0 && $pendSide === 'own') {
                        $pendLabel .= ' (Own side)';
                    }
                    $parts[] = $pendLabel;
                }
                return [
                    'status' => $set ? 'Entered' : 'Not set',
                    'status_id' => (int) ($o['installation_status_id'] ?? 0),
                    'by' => trim((string) ($o['installation_updated_by_name'] ?? '')) ?: trim((string) ($o['installation_updated_by_username'] ?? '')),
                    'at' => !empty($o['installation_updated_at']) ? date('d M Y, h:i A', strtotime($o['installation_updated_at'])) : '',
                    'set' => $set,
                    'measured_qty' => $comp,
                    'completed_qty' => $comp,
                    'pending_qty' => $pend,
                    'pending_side' => $pendSide,
                    'frame_lifting' => $frame,
                    'glass_lifting' => $glass,
                    'status_date' => '',
                    'remark' => trim((string) ($o['installation_remark'] ?? '')),
                    'updated_by_id' => (int) ($o['installation_updated_by'] ?? 0),
                ];
            })(),
        ];
        // Admin: all stages. Role-mapped staff: mapped + shared view stages.
        $planCells = [];
        foreach ($planCellsAll as $ptype => $pc) {
            if (
                $isAdminView
                || (is_array($visiblePlanningTypes) && in_array($ptype, $visiblePlanningTypes, true))
            ) {
                $planCells[$ptype] = $pc;
            }
        }
        $measurementInformUnlocked = !empty($planCellsAll['measurement_inform']['set']) || $isSuperAdmin;
        $fpaUnlocked = !empty($planCellsAll['final_production_approval']['set']) || $isSuperAdmin;
        $dollyDishaDone = (!empty($planCellsAll['final_production_size']['set']) && !empty($planCellsAll['production_report_print']['set'])) || $isSuperAdmin;
        $crossCheckDone = !empty($planCellsAll['production_report_cross_check']['set']) || $isSuperAdmin;
        $dispatchUnlocked = !empty($planCellsAll['dispatch']['set']) || $isSuperAdmin;
    ?>
    <?php
        $isPriorityProject = strcasecmp(trim((string) ($o['final_production_approval_status_name'] ?? '')), 'Priority') === 0;
        $dispatchStatusName = strtolower(trim((string) ($o['dispatch_status_name'] ?? '')));
        $titleDispatchClass = '';
        $dispatchProjectClass = '';
        if ($dispatchStatusName === 'dispatch done') {
            $titleDispatchClass = ' text-dispatch-done';
            $dispatchProjectClass = ' is-dispatch-done';
        } elseif ($dispatchStatusName === 'ready for dispatch') {
            $titleDispatchClass = ' text-dispatch-ready';
            $dispatchProjectClass = ' is-dispatch-ready';
        } elseif ($dispatchStatusName === 'partial dispatch') {
            $titleDispatchClass = ' text-dispatch-partial';
            $dispatchProjectClass = ' is-dispatch-partial';
        }
        // Priority (red) wins over dispatch title color
        if ($isPriorityProject) {
            $titleDispatchClass = ' text-priority';
        }
        $plannedDispatchYmd = !empty($o['dispatch_date']) ? date('Y-m-d', strtotime((string) $o['dispatch_date'])) : '';
        $actualDispatchYmd = !empty($o['planning_dispatch_date']) ? date('Y-m-d', strtotime((string) $o['planning_dispatch_date'])) : '';
        $dispatchTiming = ($isAdminView && $plannedDispatchYmd !== '')
            ? productionDispatchTiming($plannedDispatchYmd, $actualDispatchYmd !== '' ? $actualDispatchYmd : null)
            : null;
    ?>
    <?php
        // Admin: all collapsed. Staff/user: all expanded.
        $cardExpanded = !$isAdminView;
        $isSubOrder = !empty($o['_is_sub']);
        $isParentGroup = !empty($o['_has_children']);
        $childCount = (int) ($o['_child_count'] ?? 0);
        // Parent keeps its own stages; subs also have their own
        $hideStages = false;
        $headChecklist = [
            'measurement_inform' => 'Measurements',
            'final_production_approval' => 'Final Approval',
            'production_report_cross_check' => 'Cross check',
            'material_coating' => 'Coating',
            'glass_order' => 'Glass Order',
            'expected_completion' => 'Exp. Completion',
            'installation' => 'Installation',
        ];
        // Parent checklist = all subs complete for each key
        $parentCheckSet = [];
        $parentInstallPending = false;
        if ($isParentGroup) {
            $childIds = $childrenByParent[(int) $o['id']] ?? [];
            foreach ($headChecklist as $hcType => $_lbl) {
                $allOn = $childIds !== [];
                foreach ($childIds as $cidChk) {
                    $childRow = $ordersById[$cidChk] ?? null;
                    if (!$childRow) {
                        $allOn = false;
                        break;
                    }
                    if ($hcType === 'installation') {
                        $cFrame = trim((string) ($childRow['installation_frame_lifting'] ?? ''));
                        $cGlass = trim((string) ($childRow['installation_glass_lifting'] ?? ''));
                        $cComp = isset($childRow['installation_completed_qty']) && $childRow['installation_completed_qty'] !== null && $childRow['installation_completed_qty'] !== ''
                            ? (int) $childRow['installation_completed_qty']
                            : null;
                        $cWin = (int) ($childRow['total_window_qty'] ?? 0);
                        $cPend = $cComp !== null ? max(0, $cWin - $cComp) : null;
                        $cSet = $cFrame !== '' && $cGlass !== '' && $cComp !== null;
                        if ($cPend !== null && $cPend > 0) {
                            $parentInstallPending = true;
                        }
                        if (!$cSet || ($cPend !== null && $cPend > 0)) {
                            $allOn = false;
                            break;
                        }
                    } else {
                        $setName = trim((string) ($childRow[$hcType . '_status_name'] ?? ''));
                        if ($setName === '') {
                            $allOn = false;
                            break;
                        }
                    }
                }
                $parentCheckSet[$hcType] = $allOn;
            }
        }
        $selfInstallPending = false;
        if (!$isParentGroup) {
            $selfPendQty = isset($planCellsAll['installation']['pending_qty']) ? (int) $planCellsAll['installation']['pending_qty'] : 0;
            $selfInstallPending = !empty($planCellsAll['installation']['set']) && $selfPendQty > 0;
        }
        // Red blink + move-to-front: admin only
        $installHeadPending = $isAdminView
            && ($isParentGroup ? $parentInstallPending : $selfInstallPending);
    ?>
    <article class="prod-order-card<?= $isPriorityProject ? ' is-priority' : '' ?><?= $dispatchProjectClass ?><?= $cardExpanded ? ' is-expanded' : ' is-collapsed' ?><?= $isSubOrder ? ' is-sub-order' : '' ?><?= $isParentGroup ? ' is-parent-group' : '' ?><?= (!empty($o['_install_pending_top']) && $isAdminView) ? ' is-install-pending-top' : '' ?>" data-order-id="<?= (int) $o['id'] ?>" data-window-qty="<?= (int) $o['total_window_qty'] ?>" data-parent-id="<?= (int) ($o['parent_order_id'] ?? 0) ?>" data-measurement-inform-set="<?= $measurementInformUnlocked ? '1' : '0' ?>" data-fpa-set="<?= $fpaUnlocked ? '1' : '0' ?>" data-dolly-disha-set="<?= $dollyDishaDone ? '1' : '0' ?>" data-cross-check-set="<?= $crossCheckDone ? '1' : '0' ?>" data-dispatch-set="<?= $dispatchUnlocked ? '1' : '0' ?>" data-planned-dispatch="<?= htmlspecialchars($plannedDispatchYmd) ?>" data-actual-dispatch="<?= htmlspecialchars($actualDispatchYmd) ?>">
        <div class="prod-order-head<?= $isAdminView ? '' : ' is-static' ?>"<?= $isAdminView ? ' role="button" tabindex="0" data-role="order-toggle" aria-expanded="' . ($cardExpanded ? 'true' : 'false') . '" title="Expand / collapse project"' : '' ?>>
            <div class="prod-order-sr" title="Order No."><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></div>
            <div class="prod-order-head-main">
                <div class="prod-order-no">
                    <?= htmlspecialchars($o['project_no']) ?><?php if ($isPriorityProject): ?> <span class="prod-priority-badge" data-role="priority-badge">Priority</span><?php endif; ?>
                </div>
                <h5 class="prod-order-title<?= $titleDispatchClass ?>" data-role="order-title"><?= htmlspecialchars($o['project_name']) ?></h5>
                <div class="prod-order-head-meta">
                    <span>Order Type <strong><?= htmlspecialchars(trim((string) ($o['order_type'] ?? '')) ?: '—') ?></strong></span>
                </div>
                        </div>
            <div class="prod-head-checklist" data-role="head-checklist">
                <?php foreach ($headChecklist as $hcType => $hcLabel):
                    $hcPendingBlink = ($hcType === 'installation' && $installHeadPending);
                    if ($isParentGroup) {
                        $hcSet = !empty($parentCheckSet[$hcType]);
                        if ($hcType === 'installation' && $hcPendingBlink) {
                            $hcSet = false;
                            $hcTitle = ($planningColumns[$hcType] ?? $hcLabel) . ' — Pending (blinking)';
                        } else {
                            $hcTitle = ($planningColumns[$hcType] ?? $hcLabel) . ($hcSet ? ' — All subs entered' : ' — Pending on subs');
                        }
                    } else {
                        $hcSet = !empty($planCellsAll[$hcType]['set']);
                        if ($hcType === 'installation' && $hcPendingBlink) {
                            $hcSet = false;
                            $pendSideHc = trim((string) ($planCellsAll['installation']['pending_side'] ?? ''));
                            $pendSideTxt = $pendSideHc === 'client' ? 'Client side' : ($pendSideHc === 'own' ? 'Own side' : 'Pending');
                            $hcTitle = ($planningColumns[$hcType] ?? $hcLabel) . ' — ' . $pendSideTxt . ' pending';
                            $hcLabel = 'Installation · ' . $pendSideTxt;
                        } else {
                            $hcTitle = ($planningColumns[$hcType] ?? $hcLabel) . ($hcSet ? ' — Entered' : ' — Not entered');
                        }
                    }
                    $hcClass = $hcPendingBlink ? 'is-pending-blink' : ($hcSet ? 'is-on' : 'is-off');
                ?>
                <label class="prod-head-check <?= $hcClass ?>" data-check-type="<?= htmlspecialchars($hcType) ?>" title="<?= htmlspecialchars($hcTitle) ?>">
                    <input type="checkbox" <?= ($hcSet || $hcPendingBlink) ? 'checked' : '' ?> disabled tabindex="-1">
                    <span><?= htmlspecialchars($hcLabel) ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <div class="prod-order-head-side">
                <span class="prod-status-badge <?= $statusClass ?>"><?= htmlspecialchars($o['status']) ?></span>
                <div class="prod-order-actions" data-role="order-actions">
                    <?php if ($canAdd && !$isSubOrder): ?>
                        <a href="<?= BASE_URL ?>pages/production_order_create.php?parent_id=<?= (int) $o['id'] ?>" class="btn btn-sm btn-light border" title="Add sub order" data-no-toggle="1">
                            <i class="bi bi-diagram-3"></i>
                        </a>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                        <a href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $o['id'] ?>" class="btn btn-sm btn-light border" title="Edit" data-no-toggle="1">
                            <i class="bi bi-pencil"></i>
                        </a>
                    <?php endif; ?>
                    <?php if ($canDelete): ?>
                        <form method="POST" class="d-inline" data-no-toggle="1" onsubmit="return confirm('<?= $isParentGroup ? 'Delete this parent and all its sub-orders?' : 'Delete this production order?' ?>');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-light border text-danger" title="<?= $isParentGroup ? 'Delete parent + sub-orders' : 'Delete' ?>">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                    <?php endif; ?>
                    <?php if ($isAdminView): ?>
                    <button type="button" class="btn btn-sm btn-light border prod-expand-btn" data-role="expand-btn" title="Expand / collapse" aria-label="Expand or collapse">
                        <i class="bi bi-chevron-down"></i>
                    </button>
                    <?php endif; ?>
                        </div>
                        </div>
                    </div>

        <div class="prod-order-body" data-role="order-body">
        <div class="prod-order-meta">
            <div><span>Order No.</span><strong><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></strong></div>
            <div><span>Order Type</span><strong><?= htmlspecialchars(trim((string) ($o['order_type'] ?? '')) ?: '—') ?></strong></div>
            <div><span>Site Type</span><strong><?= htmlspecialchars(trim((string) ($o['site_type_name'] ?? '')) ?: '—') ?></strong></div>
            <div><span>Windows</span><strong><?= (int) $o['total_window_qty'] ?></strong></div>
            <?php if ($isSalesLead): ?>
            <div class="prod-schedule-fields" data-role="schedule-wrap" data-order-id="<?= (int) $o['id'] ?>">
                <div class="prod-schedule-grid">
                    <div class="prod-schedule-item">
                        <span>Coating Shade</span>
                        <select class="form-select form-select-sm" data-role="schedule-shade">
                            <option value="">Select Coating Shade</option>
                            <?php foreach ($coatingShadeOptions as $shOpt): ?>
                                <option value="<?= (int) $shOpt['id'] ?>" <?= (int) ($o['coating_shade_id'] ?? 0) === (int) $shOpt['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($shOpt['shade_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="prod-schedule-item">
                        <span>Start Date</span>
                        <input type="date" class="form-control form-control-sm" data-role="schedule-start"
                               value="<?= htmlspecialchars((string) ($o['start_date'] ?? '')) ?>" title="Start Date">
                    </div>
                    <div class="prod-schedule-item">
                        <span>Dispatch Date</span>
                        <input type="date" class="form-control form-control-sm" data-role="schedule-end"
                               value="<?= htmlspecialchars((string) ($o['dispatch_date'] ?? '')) ?>" title="Dispatch Date">
                    </div>
                    <div class="prod-schedule-item prod-schedule-save">
                        <span>&nbsp;</span>
                        <button type="button" class="btn btn-sm btn-primary" onclick="saveOrderSchedule(<?= (int) $o['id'] ?>, this)">Save</button>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <div><span>Shade</span><strong><?= htmlspecialchars($o['coating_shade_name'] ?? '—') ?></strong></div>
            <div><span>Start</span><strong><?= htmlspecialchars($startTxt) ?></strong></div>
            <div data-role="dispatch-meta">
                <span>Dispatch</span>
                <strong data-role="planned-dispatch-label"><?= htmlspecialchars($dispatchTxt) ?></strong>
                <?php if ($isAdminView): ?>
                    <span class="prod-dispatch-timing<?= $dispatchTiming ? ' is-' . htmlspecialchars($dispatchTiming['tone']) : '' ?>"
                          data-role="dispatch-timing"
                          <?= $dispatchTiming ? '' : ' hidden' ?>><?= $dispatchTiming ? htmlspecialchars($dispatchTiming['label']) : '' ?></span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if ($isAdminView): ?>
            <div><span>Created</span><strong><?= htmlspecialchars($createdBy) ?></strong></div>
            <?php endif; ?>
            <?php if ($canSiteClearance): ?>
            <div class="prod-site-clearance" data-role="site-clearance-wrap">
                <span>Site Clearance</span>
                <?php $scOn = (int) ($o['site_clearance'] ?? 0) === 1; ?>
                <label class="prod-sc-check">
                    <input type="checkbox" class="form-check-input"
                           data-role="site-clearance"
                           data-order-id="<?= (int) $o['id'] ?>"
                           <?= $scOn ? 'checked' : '' ?>
                           onchange="toggleSiteClearance(this)">
                    <strong data-role="site-clearance-label"><?= $scOn ? 'Yes' : 'No' ?></strong>
                </label>
            </div>
            <?php endif; ?>
                    </div>

        <?php if (!$hideStages): ?>
        <div class="prod-stage-grid<?= count($planCells) === 1 ? ' is-single' : '' ?>">
            <?php foreach ($planCells as $ptype => $pc):
                $acc = $planAccent[$ptype] ?? ['top' => '#fff', 'bottom' => '#e2e8f0', 'accent' => '#64748b'];
                $short = $planShort[$ptype] ?? ($planningColumns[$ptype] ?? $ptype);
                $owners = $planOwners[$ptype] ?? '';
                $showMeta = $isAdminView
                    || (is_array($visiblePlanningTypes) && in_array($ptype, $visiblePlanningTypes, true));
                $histRows = $showMeta ? ($planningHistoryMap[(int) $o['id']][$ptype] ?? []) : [];
                $needsMeasurementInform = ($ptype === 'final_measurement');
                $needsFpa = in_array($ptype, ['final_production_size', 'production_report_print'], true);
                $needsDollyDisha = ($ptype === 'production_report_cross_check');
                $needsCrossCheck = ($ptype === 'production_planning_report');
                $needsDispatch = in_array($ptype, $dispatchGateStages, true);
                $stageLocked = ($needsMeasurementInform && !$measurementInformUnlocked)
                    || ($needsFpa && !$fpaUnlocked)
                    || ($needsDollyDisha && !$dollyDishaDone)
                    || ($needsCrossCheck && !$crossCheckDone)
                    || ($needsDispatch && !$dispatchUnlocked);
                $lockMsg = $needsDispatch
                    ? 'Unlocks after Dispatch is set'
                    : ($needsCrossCheck
                        ? 'Unlocks after Production Report Cross check'
                        : ($needsDollyDisha
                            ? 'Unlocks after Final Production Size and Production Report Print'
                            : ($needsFpa
                                ? 'Unlocks after Final Production Approval'
                                : 'Unlocks after Informing to take Measurements')));
                $isMyStage = !empty($canUpdatePlanning[$ptype]);
                $dispatchTone = '';
                if ($ptype === 'dispatch') {
                    $dn = strtolower(trim((string) ($pc['status_name'] ?? '')));
                    if ($dn === 'dispatch done') {
                        $dispatchTone = ' dispatch-tone-done';
                    } elseif ($dn === 'ready for dispatch') {
                        $dispatchTone = ' dispatch-tone-ready';
                    } elseif ($dn === 'partial dispatch') {
                        $dispatchTone = ' dispatch-tone-partial';
                    }
                }
            ?>
            <div class="prod-stage-card<?= !empty($pc['set']) ? ' is-entered' : ' is-pending' ?><?= $isAdminView ? ' is-admin-view' : '' ?><?= $isMyStage ? ' is-my-stage' : '' ?><?= $dispatchTone ?>" data-order-id="<?= (int) $o['id'] ?>" data-planning-type="<?= htmlspecialchars($ptype) ?>" data-show-meta="<?= $showMeta ? '1' : '0' ?>" data-my-stage="<?= $isMyStage ? '1' : '0' ?>" data-needs-measurement-inform="<?= $needsMeasurementInform ? '1' : '0' ?>" data-needs-fpa="<?= $needsFpa ? '1' : '0' ?>" data-needs-dolly-disha="<?= $needsDollyDisha ? '1' : '0' ?>" data-needs-cross-check="<?= $needsCrossCheck ? '1' : '0' ?>" data-needs-dispatch="<?= $needsDispatch ? '1' : '0' ?>"<?php if ($ptype === 'installation'): ?> data-frame-lifting="<?= htmlspecialchars((string) ($pc['frame_lifting'] ?? ''), ENT_QUOTES) ?>" data-glass-lifting="<?= htmlspecialchars((string) ($pc['glass_lifting'] ?? ''), ENT_QUOTES) ?>" data-pending-side="<?= htmlspecialchars((string) ($pc['pending_side'] ?? ''), ENT_QUOTES) ?>"<?php endif; ?> style="--stage-top:<?= htmlspecialchars($acc['top']) ?>;--stage-bottom:<?= htmlspecialchars($acc['bottom']) ?>;--stage-accent:<?= htmlspecialchars($acc['accent']) ?>;">
                <div class="prod-stage-top">
                    <div class="prod-stage-owners">
                        <?= htmlspecialchars($owners !== '' ? $owners : $short) ?>
                        <?php if ($isMyStage && !$isAdminView): ?>
                            <span class="prod-my-badge<?= empty($pc['set']) ? ' is-need-entry' : ' is-done-entry' ?>" data-role="my-badge"><?= empty($pc['set']) ? 'Need entry' : 'Entry Done' ?></span>
                        <?php endif; ?>
            </div>
                    <div class="prod-stage-btns">
                        <?php if ($isAdminView && !empty($pc['set'])): ?>
                            <span class="prod-entered-flag" title="Entry done" data-role="entered-flag"><i class="bi bi-check2-circle"></i></span>
                        <?php endif; ?>
                        <?php if ($isMyStage): ?>
                            <button type="button" class="prod-stage-icon" title="<?= $stageLocked ? htmlspecialchars($lockMsg) : 'Update' ?>"
                                    <?= $stageLocked ? 'disabled' : '' ?>
                                    onclick="<?= $stageLocked ? 'return false;' : '' ?>openPlanningUpdate(<?= (int) $o['id'] ?>, '<?= htmlspecialchars($o['project_no'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ptype, ENT_QUOTES) ?>', <?= (int) $pc['status_id'] ?>, <?= (int) ($pc['measured_qty'] ?? ($pc['ordered_qty'] ?? 0)) ?>, '<?= htmlspecialchars((string) ($pc['status_date'] ?? ''), ENT_QUOTES) ?>', <?= (int) $o['total_window_qty'] ?>, '<?= htmlspecialchars((string) ($pc['complete_date'] ?? ''), ENT_QUOTES) ?>', <?= (int) ($pc['plant_qty'] ?? 0) ?>, <?= (int) ($pc['site_qty'] ?? 0) ?>, <?= (int) ($pc['vendor_id'] ?? 0) ?>, '<?= htmlspecialchars((string) ($pc['estimation_no'] ?? ''), ENT_QUOTES) ?>')">
                                <i class="bi bi-pencil-square"></i>
                            </button>
                        <?php endif; ?>
        </div>
    </div>
                <div class="prod-stage-bottom">
                    <div class="prod-stage-name"><?= htmlspecialchars($planningColumns[$ptype] ?? ($short . ' Planning')) ?></div>
                    <div class="prod-stage-status<?= $pc['set'] ? ' is-set' : '' ?>" data-role="status"><?= htmlspecialchars($pc['status']) ?></div>
                    <?php if ($stageLocked): ?>
                        <div class="prod-stage-lock text-muted small" data-role="stage-lock"><?= htmlspecialchars($lockMsg) ?></div>
                    <?php endif; ?>
                    <div class="prod-stage-extra" data-role="extra"<?= (
                        ($ptype === 'final_measurement' && ($pc['measured_qty'] !== null || ($pc['status_date_disp'] ?? '') !== ''))
                        || (in_array($ptype, $dateOnlyStages, true) && (($pc['status_date_disp'] ?? '') !== '' || ($pc['complete_date_disp'] ?? '') !== ''))
                        || ($ptype === 'glass_type_plant_site' && (($pc['plant_qty'] ?? null) !== null || ($pc['site_qty'] ?? null) !== null || ($pc['status_date_disp'] ?? '') !== '' || ($pc['complete_date_disp'] ?? '') !== ''))
                        || ($ptype === 'installation' && (!empty($pc['frame_lifting']) || !empty($pc['glass_lifting']) || ($pc['measured_qty'] ?? null) !== null))
                        || ($ptype === 'glass_received' && (($pc['plant_qty'] ?? null) !== null || ($pc['site_qty'] ?? null) !== null || ($pc['measured_qty'] ?? null) !== null))
                        || ($ptype === 'expected_completion' && ($pc['status_date_disp'] ?? '') !== '')
                        || ($ptype === 'dispatch' && ($pc['status_date_disp'] ?? '') !== '')
                        || ($ptype === 'glass_order' && !empty($pc['set']))
                    ) ? '' : ' style="display:none;"' ?>>
                        <?php if ($ptype === 'final_measurement'): ?>
                            <?php if ($pc['measured_qty'] !== null): ?>
                                Measured: <strong data-role="qty"><?= (int) $pc['measured_qty'] ?></strong>
                                <?php if (strtolower((string) ($pc['status_name'] ?? '')) === 'partial'): ?>
                                    · Pending: <strong data-role="pending-qty" class="text-danger"><?= (int) ($pc['pending_qty'] ?? 0) ?></strong>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (($pc['status_date_disp'] ?? '') !== ''): ?><?= $pc['measured_qty'] !== null ? ' · ' : '' ?>Date: <strong data-role="date"><?= htmlspecialchars($pc['status_date_disp']) ?></strong><?php endif; ?>
                        <?php elseif ($ptype === 'glass_type_plant_site'): ?>
                            Plant: <strong data-role="plant-qty"><?= (int) ($pc['plant_qty'] ?? 0) ?></strong>
                            · Site: <strong data-role="site-qty"><?= (int) ($pc['site_qty'] ?? 0) ?></strong>
                            <?php if (($pc['status_date_disp'] ?? '') !== ''): ?>
                                <br>Plant Exp: <strong data-role="plant-exp-date"><?= htmlspecialchars((string) $pc['status_date_disp']) ?></strong>
                            <?php endif; ?>
                            <?php if (($pc['complete_date_disp'] ?? '') !== ''): ?>
                                · Site Exp: <strong data-role="site-exp-date"><?= htmlspecialchars((string) $pc['complete_date_disp']) ?></strong>
                            <?php endif; ?>
                        <?php elseif ($ptype === 'installation'): ?>
                            <?php if ($isSalesLead): ?>
                                <?php /* Lead person: installation status only */ ?>
                            <?php else: ?>
                            <?php
                                $instComp = ($pc['measured_qty'] ?? null) !== null ? (int) ($pc['completed_qty'] ?? $pc['measured_qty']) : null;
                                $instPend = isset($pc['pending_qty']) && $pc['pending_qty'] !== null ? (int) $pc['pending_qty'] : null;
                                $showInstPend = $instPend !== null && $instPend > 0;
                                $instPendSide = trim((string) ($pc['pending_side'] ?? ''));
                                $instPendSideLbl = $instPendSide === 'client' ? 'Client side' : ($instPendSide === 'own' ? 'Own side' : '');
                            ?>
                            <table class="prod-install-grid no-datatable" data-role="install-grid" data-no-datatable="1">
                                <thead>
                                    <tr>
                                        <th colspan="2">Material Lifting</th>
                                        <th colspan="2">Installation Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td>Frame Lifting</td>
                                        <td data-role="frame-lifting"><?= htmlspecialchars((string) ($pc['frame_lifting'] ?? '—')) ?></td>
                                        <?php if ($showInstPend): ?>
                                            <td class="prod-install-qty-lbl">Completed</td>
                                            <td class="prod-install-qty-val" data-role="qty"><?= $instComp !== null ? $instComp : '—' ?></td>
                                        <?php else: ?>
                                            <td rowspan="2" class="prod-install-qty-lbl">Completed</td>
                                            <td rowspan="2" class="prod-install-qty-val" data-role="qty"><?= $instComp !== null ? $instComp : '—' ?></td>
                                        <?php endif; ?>
                                    </tr>
                                    <tr>
                                        <td>Glass Lifting</td>
                                        <td data-role="glass-lifting"><?= htmlspecialchars((string) ($pc['glass_lifting'] ?? '—')) ?></td>
                                        <?php if ($showInstPend): ?>
                                            <td class="prod-install-qty-lbl" data-role="pending-lbl">Pending<?= $instPendSideLbl !== '' ? ' (' . htmlspecialchars($instPendSideLbl) . ')' : '' ?></td>
                                            <td class="prod-install-qty-val" data-role="pending-qty"><?= (int) $instPend ?></td>
                                        <?php endif; ?>
                                    </tr>
                                </tbody>
                            </table>
                            <?php endif; ?>
                        <?php elseif ($ptype === 'glass_received'): ?>
                            Plant: <strong data-role="plant-qty"><?= (int) ($pc['plant_qty'] ?? 0) ?></strong>
                            · Site: <strong data-role="site-qty"><?= (int) ($pc['site_qty'] ?? 0) ?></strong>
                            <?php if (($pc['measured_qty'] ?? null) !== null): ?>
                                · Total: <strong data-role="qty"><?= (int) $pc['measured_qty'] ?></strong>
                            <?php endif; ?>
                        <?php elseif ($ptype === 'expected_completion'): ?>
                            Expected: <strong data-role="date"><?= htmlspecialchars((string) ($pc['status_date_disp'] ?? '')) ?></strong>
                        <?php elseif ($ptype === 'dispatch'): ?>
                            Date: <strong data-role="date"><?= htmlspecialchars((string) ($pc['status_date_disp'] ?? '')) ?></strong>
                        <?php elseif ($ptype === 'glass_order'): ?>
                            <?php if (($pc['status_date_disp'] ?? '') !== ''): ?>Date: <strong data-role="date"><?= htmlspecialchars($pc['status_date_disp']) ?></strong><?php endif; ?>
                            <?php if (($pc['vendor_name'] ?? '') !== ''): ?><?= ($pc['status_date_disp'] ?? '') !== '' ? ' · ' : '' ?>Vendor: <strong data-role="vendor"><?= htmlspecialchars($pc['vendor_name']) ?></strong><?php endif; ?>
                            <?php if (($pc['estimation_no'] ?? '') !== ''): ?> · Est: <strong data-role="estimation"><?= htmlspecialchars($pc['estimation_no']) ?></strong><?php endif; ?>
                        <?php elseif (in_array($ptype, $dateOnlyStages, true)): ?>
                            <?php
                                $rd = (string) ($pc['status_date_disp'] ?? '');
                                $cd = (string) ($pc['complete_date_disp'] ?? '');
                            ?>
                            <?php if ($rd !== ''): ?>Received: <strong data-role="date"><?= htmlspecialchars($rd) ?></strong><?php endif; ?>
                            <?php if ($cd !== ''): ?><?= $rd !== '' ? ' · ' : '' ?>Complete: <strong data-role="complete-date"><?= htmlspecialchars($cd) ?></strong><?php endif; ?>
                        <?php endif; ?>
            </div>
                    <div class="prod-stage-by<?= $isAdminView ? ' is-admin-entry' : '' ?>" data-role="by"<?= ($showMeta && $pc['by'] !== '') ? '' : ' style="display:none;"' ?>>
                        <?php if ($showMeta && $pc['by'] !== ''): ?>
                            <?php if ($isAdminView): ?>
                                <span class="prod-entry-chip"><i class="bi bi-person-fill"></i> <?= htmlspecialchars($pc['by']) ?></span>
                                <?php if ($pc['at'] !== ''): ?><span class="prod-entry-at"><?= htmlspecialchars($pc['at']) ?></span><?php endif; ?>
                            <?php else: ?>
                                Latest: <strong><?= htmlspecialchars($pc['by']) ?></strong><?php if ($pc['at'] !== ''): ?> · <?= htmlspecialchars($pc['at']) ?><?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($showMeta): ?>
                <div class="prod-stage-history" data-role="history">
                    <div class="prod-stage-history-title"><i class="bi bi-clock-history"></i> History</div>
                    <div class="prod-stage-history-empty" data-role="history-empty"<?= $histRows ? ' style="display:none;"' : '' ?>>No updates yet</div>
                    <ul class="prod-stage-history-list" data-role="history-list"<?= $histRows ? '' : ' style="display:none;"' ?>>
                            <?php foreach ($histRows as $hr):
                                $hBy = trim((string) ($hr['changed_by_name'] ?? '')) ?: trim((string) ($hr['changed_by_username'] ?? '')) ?: '—';
                                $hAt = !empty($hr['created_at']) ? date('d M Y, h:i A', strtotime($hr['created_at'])) : '—';
                                $from = trim((string) ($hr['old_status_name'] ?? '')) ?: '—';
                                $to = trim((string) ($hr['new_status_name'] ?? '')) ?: '—';
                            ?>
                            <li>
                                <div class="prod-hist-change"><span><?= htmlspecialchars($from) ?></span> → <strong><?= htmlspecialchars($to) ?></strong></div>
                                <div class="prod-hist-meta"><?= htmlspecialchars($hBy) ?> · <?= htmlspecialchars($hAt) ?></div>
                            </li>
                            <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php $remarksList = $orderRemarksMap[(int) $o['id']] ?? []; ?>
        <div class="prod-order-remark" data-role="order-remark-wrap" data-order-id="<?= (int) $o['id'] ?>">
            <label class="prod-order-remark-label">Remarks</label>
            <div class="prod-order-remark-list" data-role="order-remark-list">
                <?php if (!$remarksList): ?>
                    <div class="prod-order-remark-empty text-muted" data-role="order-remark-empty">No remarks yet.</div>
                <?php else: ?>
                    <?php foreach ($remarksList as $rm): ?>
                        <div class="prod-order-remark-item" data-remark-id="<?= (int) $rm['id'] ?>">
                            <div class="prod-order-remark-meta">
                                <strong><?= htmlspecialchars($rm['by']) ?></strong>
                                <span><?= htmlspecialchars($rm['at']) ?></span>
                            </div>
                            <div class="prod-order-remark-text"><?= htmlspecialchars($rm['remark']) ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <div class="prod-order-remark-row">
                <textarea class="form-control form-control-sm" rows="2" maxlength="2000"
                          data-role="order-remark"
                          placeholder="Add remark..."></textarea>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="saveOrderRemark(<?= (int) $o['id'] ?>, this)">Add</button>
            </div>
        </div>
        </div><!-- /.prod-order-body -->
    </article>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<style>
.prod-sc-brief .prod-order-head {
    cursor: default;
}
.prod-sc-brief .prod-head-checklist,
.prod-sc-brief .prod-stage-grid,
.prod-sc-brief .prod-order-remarks {
    display: none !important;
}
.prod-sc-brief .prod-order-body {
    display: block !important;
}
.prod-card-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 1.25rem;
    width: 100%;
}
.prod-order-card {
    width: 100%;
    max-width: 100%;
    background: #fff;
    border: 1px solid #e8edf3;
    border-radius: 14px;
    box-shadow: 0 8px 24px rgba(15, 23, 42, .04);
    overflow: hidden;
    display: flex;
    flex-direction: column;
}
.prod-order-card.is-sub-order {
    margin-left: 1.5rem;
    width: calc(100% - 1.5rem);
    border-left: 3px solid #0d6efd;
    box-shadow: 0 4px 16px rgba(13, 110, 253, .08);
}
.prod-order-card.is-install-pending-top {
    border-color: #fecaca;
    box-shadow: 0 0 0 2px rgba(220, 38, 38, .18), 0 10px 28px rgba(220, 38, 38, .12);
    background: linear-gradient(180deg, #fef2f2 0%, #fff 38%);
}
.prod-order-card.is-install-pending-top .prod-order-head {
    background: linear-gradient(90deg, #fee2e2 0%, #fff5f5 50%, #fff 100%);
    border-bottom-color: #fecaca;
}
html:not([data-theme="light"]) .prod-order-card.is-install-pending-top {
    border-color: #7f1d1d;
    background: linear-gradient(180deg, #450a0a 0%, #0f172a 42%);
    box-shadow: 0 0 0 2px rgba(239, 68, 68, .28), 0 10px 28px rgba(127, 29, 29, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-install-pending-top .prod-order-head {
    background: linear-gradient(90deg, #7f1d1d 0%, #1e293b 55%, #0f172a 100%);
    border-bottom-color: #991b1b;
}
.prod-order-card.is-parent-group {
    border-color: #cbd5e1;
    background: linear-gradient(180deg, #f8fafc 0%, #fff 40%);
}
html:not([data-theme="light"]) .prod-order-card.is-sub-order {
    border-left-color: #60a5fa;
    background: #0f172a;
}
html:not([data-theme="light"]) .prod-order-card.is-parent-group {
    background: linear-gradient(180deg, #1e293b 0%, #0f172a 40%);
}
@media (max-width: 768px) {
    .prod-order-card.is-sub-order {
        margin-left: .75rem;
        width: calc(100% - .75rem);
    }
}
.prod-order-card.is-priority {
    border: 2px solid #dc2626;
    box-shadow: 0 0 0 3px rgba(220, 38, 38, .16), 0 10px 28px rgba(220, 38, 38, .14);
    background: linear-gradient(180deg, #fef2f2 0%, #fff 42%);
}
.prod-order-card.is-priority .prod-order-head {
    background: linear-gradient(90deg, #fee2e2 0%, #fff5f5 55%, #fff 100%);
    border-bottom-color: #fecaca;
}
/* Whole project highlight by Dispatch status */
.prod-order-card.is-dispatch-done {
    border: 2px solid #059669;
    box-shadow: 0 0 0 3px rgba(5, 150, 105, .18), 0 10px 28px rgba(5, 150, 105, .12);
    background: linear-gradient(180deg, #ecfdf5 0%, #fff 48%);
}
.prod-order-card.is-dispatch-done .prod-order-head {
    background: linear-gradient(90deg, #d1fae5 0%, #ecfdf5 55%, #fff 100%);
    border-bottom-color: #a7f3d0;
}
.prod-order-card.is-dispatch-ready {
    border: 2px solid #ca8a04;
    box-shadow: 0 0 0 3px rgba(202, 138, 4, .2), 0 10px 28px rgba(202, 138, 4, .12);
    background: linear-gradient(180deg, #fefce8 0%, #fff 48%);
}
.prod-order-card.is-dispatch-ready .prod-order-head {
    background: linear-gradient(90deg, #fef08a 0%, #fefce8 55%, #fff 100%);
    border-bottom-color: #fde047;
}
.prod-order-card.is-dispatch-partial {
    border: 2px solid #ea580c;
    box-shadow: 0 0 0 3px rgba(234, 88, 12, .2), 0 10px 28px rgba(234, 88, 12, .12);
    background: linear-gradient(180deg, #fff7ed 0%, #fff 48%);
}
.prod-order-card.is-dispatch-partial .prod-order-head {
    background: linear-gradient(90deg, #fed7aa 0%, #fff7ed 55%, #fff 100%);
    border-bottom-color: #fdba74;
}
/* Priority border wins when both apply */
.prod-order-card.is-priority.is-dispatch-done,
.prod-order-card.is-priority.is-dispatch-ready,
.prod-order-card.is-priority.is-dispatch-partial {
    border-color: #dc2626;
    box-shadow: 0 0 0 3px rgba(220, 38, 38, .16), 0 10px 28px rgba(220, 38, 38, .14);
}
.prod-order-head {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 1rem 1rem .75rem;
    border-bottom: 1px solid #f1f5f9;
    align-items: flex-start;
    user-select: none;
}
.prod-order-head[data-role="order-toggle"] {
    cursor: pointer;
}
.prod-order-head.is-static {
    cursor: default;
}
.prod-order-head[data-role="order-toggle"]:hover {
    background: rgba(37, 99, 235, .03);
}
.prod-order-card.is-collapsed .prod-order-head {
    border-bottom: 0;
}
.prod-order-body {
    display: block;
}
.prod-order-card.is-collapsed .prod-order-body {
    display: none;
}
.prod-expand-btn {
    transition: transform .2s ease;
}
.prod-order-card.is-expanded .prod-expand-btn {
    transform: rotate(180deg);
}
.prod-order-card.is-collapsed {
    opacity: .96;
}
.prod-schedule-fields {
    grid-column: 1 / -1;
}
.prod-schedule-grid {
    display: grid;
    grid-template-columns: minmax(160px, 1.4fr) repeat(2, minmax(130px, 1fr)) auto;
    gap: 10px 12px;
    align-items: end;
}
.prod-schedule-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}
.prod-schedule-item > span {
    display: block;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .04em;
    text-transform: uppercase;
    color: var(--text-muted, #64748b);
}
.prod-schedule-item .form-select,
.prod-schedule-item .form-control {
    width: 100%;
    max-width: none;
}
.prod-schedule-save .btn {
    min-width: 72px;
}
@media (max-width: 767px) {
    .prod-schedule-grid {
        grid-template-columns: 1fr 1fr;
    }
    .prod-schedule-item:first-child,
    .prod-schedule-save {
        grid-column: 1 / -1;
    }
}
.prod-order-sr {
    flex: 0 0 auto;
    min-width: 34px;
    height: 34px;
    padding: 0 8px;
    border-radius: 10px;
    background: #0f172a;
    color: #fff;
    font-size: 13px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
    box-shadow: 0 2px 8px rgba(15, 23, 42, .25);
}
.prod-order-card.is-priority .prod-order-sr {
    background: #dc2626;
    box-shadow: 0 2px 8px rgba(220, 38, 38, .3);
}
html:not([data-theme="light"]) .prod-order-sr {
    background: #1e293b;
    color: #fff;
    box-shadow: 0 0 0 1px rgba(255, 255, 255, .12), 0 2px 10px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-priority .prod-order-sr {
    background: #dc2626;
}
.prod-order-head-main { flex: 1 1 auto; min-width: 0; max-width: 260px; }
.prod-order-head-meta {
    margin-top: 4px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 6px;
    font-size: 11px;
    color: #64748b;
    line-height: 1.3;
}
.prod-order-head-meta strong {
    color: #0f172a;
    font-weight: 700;
}
.prod-head-meta-sep {
    opacity: .45;
}
html:not([data-theme="light"]) .prod-order-head-meta {
    color: rgba(255, 255, 255, .5);
}
html:not([data-theme="light"]) .prod-order-head-meta strong {
    color: #f8fafc;
}
.prod-head-checklist {
    flex: 1 1 280px;
    display: flex;
    flex-wrap: wrap;
    gap: 6px 10px;
    align-items: center;
    align-content: center;
    min-width: 0;
    padding: 2px 4px;
}
.prod-head-check {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    margin: 0;
    padding: 3px 8px 3px 6px;
    border-radius: 8px;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    font-size: 11px;
    font-weight: 600;
    color: #64748b;
    line-height: 1.2;
    cursor: default;
    user-select: none;
    white-space: nowrap;
}
.prod-head-check input {
    width: 14px;
    height: 14px;
    margin: 0;
    pointer-events: none;
    flex-shrink: 0;
    appearance: none;
    -webkit-appearance: none;
    border: 1.5px solid #94a3b8;
    border-radius: 3px;
    background: #fff;
    position: relative;
}
.prod-head-check.is-on {
    background: #16a34a;
    border-color: #15803d;
    color: #ffffff;
    box-shadow: 0 1px 4px rgba(22, 163, 74, .35);
    font-weight: 700;
}
.prod-head-check.is-on input {
    border-color: #000000;
    background: #000000;
    opacity: 1;
}
.prod-head-check.is-on input:checked::after {
    content: '';
    position: absolute;
    left: 3px;
    top: 0px;
    width: 4px;
    height: 8px;
    border: solid #ffffff;
    border-width: 0 2px 2px 0;
    transform: rotate(45deg);
}
.prod-head-check.is-off {
    background: #f1f5f9;
    border-color: #cbd5e1;
    color: #94a3b8;
    box-shadow: none;
    font-weight: 600;
}
.prod-head-check.is-off input {
    opacity: .45;
}
.prod-head-check.is-pending-blink {
    background: #dc2626;
    border-color: #b91c1c;
    color: #ffffff;
    font-weight: 800;
    font-size: 12px;
    padding: 5px 11px 5px 8px;
    letter-spacing: .01em;
    box-shadow: 0 0 0 0 rgba(220, 38, 38, .65);
    transform: scale(1.06);
    z-index: 2;
    animation: prod-install-pending-blink 1s ease-in-out infinite;
}
.prod-head-check.is-pending-blink input {
    border-color: #ffffff;
    background: #7f1d1d;
    opacity: 1;
}
.prod-head-check.is-pending-blink input:checked::after {
    content: '';
    position: absolute;
    left: 3px;
    top: 0px;
    width: 4px;
    height: 8px;
    border: solid #ffffff;
    border-width: 0 2px 2px 0;
    transform: rotate(45deg);
}
@keyframes prod-install-pending-blink {
    0%, 100% {
        opacity: 1;
        box-shadow: 0 2px 10px rgba(220, 38, 38, .45), 0 0 0 0 rgba(220, 38, 38, .55);
        filter: brightness(1);
        transform: scale(1.06);
    }
    50% {
        opacity: .85;
        box-shadow: 0 2px 14px rgba(220, 38, 38, .55), 0 0 0 7px rgba(220, 38, 38, 0);
        filter: brightness(1.15);
        transform: scale(1.1);
    }
}
html:not([data-theme="light"]) .prod-head-check.is-pending-blink {
    background: #ef4444;
    border-color: #fca5a5;
    color: #ffffff;
    box-shadow: 0 0 0 1px rgba(248, 113, 113, .5), 0 4px 16px rgba(220, 38, 38, .45);
}
html:not([data-theme="light"]) .prod-head-check {
    background: rgba(255, 255, 255, .05);
    border-color: rgba(255, 255, 255, .14);
    color: rgba(255, 255, 255, .42);
}
html:not([data-theme="light"]) .prod-head-check.is-on {
    background: #16a34a;
    border-color: #4ade80;
    color: #ffffff;
    box-shadow: 0 0 0 1px rgba(74, 222, 128, .35), 0 2px 10px rgba(22, 163, 74, .45);
}
html:not([data-theme="light"]) .prod-head-check.is-on input {
    border-color: #000000;
    background: #000000;
}
html:not([data-theme="light"]) .prod-head-check.is-off input {
    background: rgba(255, 255, 255, .08);
    border-color: rgba(255, 255, 255, .35);
}
html:not([data-theme="light"]) .prod-head-check.is-off {
    background: rgba(255, 255, 255, .04);
    border-color: rgba(255, 255, 255, .12);
    color: rgba(255, 255, 255, .38);
    box-shadow: none;
}
@media (max-width: 991px) {
    .prod-order-head {
        flex-wrap: wrap;
    }
    .prod-order-head-main {
        max-width: none;
        flex: 1 1 calc(100% - 120px);
    }
    .prod-head-checklist {
        flex: 1 1 100%;
        order: 3;
        padding-top: 4px;
    }
    .prod-order-head-side {
        order: 2;
    }
}
.prod-order-no {
    font-size: 12px;
    font-weight: 700;
    color: #2563eb;
    letter-spacing: .02em;
}
.prod-order-card.is-priority .prod-order-no {
    color: #b91c1c;
}
.prod-priority-badge {
    display: inline-block;
    margin-left: 6px;
    vertical-align: middle;
    background: #dc2626;
    color: #fff;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .05em;
    text-transform: uppercase;
    border-radius: 999px;
    padding: 2px 7px;
    line-height: 1.2;
    animation: prod-priority-pulse 1.8s ease-in-out infinite;
}
@keyframes prod-priority-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(220, 38, 38, .45); }
    50% { box-shadow: 0 0 0 6px rgba(220, 38, 38, 0); }
}
.prod-order-title {
    margin: 2px 0 0;
    font-size: 1rem;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.3;
}
.prod-order-title.text-priority,
.prod-order-card.is-priority .prod-order-title {
    color: #dc2626 !important;
}
@media (min-width: 768px) {
    .prod-stage-grid:not(.is-single) .prod-stage-card[data-planning-type="installation"] {
        grid-column: span 2;
    }
}
.prod-install-grid {
    width: 100%;
    border-collapse: collapse;
    font-size: 10.5px;
    margin-top: 4px;
    table-layout: auto;
}
.prod-install-grid th {
    background: transparent;
    color: inherit;
    font-weight: 800;
    text-align: center;
    padding: 3px 4px;
    border: 1px solid #e2e8f0;
    white-space: normal;
    line-height: 1.2;
}
.prod-install-grid td {
    border: 1px solid #e2e8f0;
    padding: 3px 4px;
    color: #334155;
    background: #fff;
    line-height: 1.25;
}
.prod-install-grid td:nth-child(even) {
    font-weight: 700;
    text-align: center;
    color: #0f172a;
}
.prod-install-grid td[rowspan],
.prod-install-grid .prod-install-qty-lbl,
.prod-install-grid .prod-install-qty-val {
    vertical-align: middle;
    font-weight: 700;
    text-align: center;
}
.prod-install-form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
.prod-install-form-col {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 10px;
    background: #fff;
}
.prod-install-form-head {
    background: transparent;
    color: inherit;
    font-weight: 800;
    font-size: 12px;
    text-align: center;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
    padding: 6px 8px;
    margin-bottom: 10px;
}
#pu_install_pending_qty {
    cursor: default;
}
html:not([data-theme="light"]) .prod-install-grid th,
html:not([data-theme="light"]) .prod-install-form-head {
    background: transparent;
    color: inherit;
    border-color: rgba(255,255,255,.08);
}
html:not([data-theme="light"]) .prod-install-grid td {
    background: #1a1a1a;
    border-color: rgba(255,255,255,.08);
    color: #e2e8f0;
}
html:not([data-theme="light"]) .prod-install-form-col {
    background: #1a1a1a;
    border-color: rgba(255,255,255,.08);
}
html:not([data-theme="light"]) #pu_install_pending_qty {
    background: #222 !important;
    color: #e2e8f0;
}
@media (max-width: 576px) {
    .prod-install-form-grid { grid-template-columns: 1fr; }
}
.prod-order-title.text-dispatch-done {
    color: #047857 !important;
}
.prod-order-title.text-dispatch-ready {
    color: #a16207 !important;
}
.prod-order-title.text-dispatch-partial {
    color: #c2410c !important;
}
.prod-order-lead {
    margin-top: 4px;
    font-size: 12px;
    color: #64748b;
}
.prod-order-head-side {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 8px;
    flex-shrink: 0;
}
.prod-status-badge {
    display: inline-flex;
    align-items: center;
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 11px;
    font-weight: 700;
}
.prod-dispatch-timing {
    display: inline-block !important;
    margin-top: 4px;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.3;
    white-space: nowrap;
    text-transform: none;
    letter-spacing: 0;
}
.prod-dispatch-timing.is-early,
.prod-dispatch-timing.is-ontime {
    background: #dcfce7;
    color: #166534;
}
.prod-dispatch-timing.is-due {
    background: #fef3c7;
    color: #92400e;
}
.prod-dispatch-timing.is-late,
.prod-dispatch-timing.is-overdue {
    background: #fee2e2;
    color: #991b1b;
}
.prod-order-remark {
    margin: .85rem 1rem 1rem;
    padding: .75rem .85rem;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: #f8fafc;
}
.prod-order-remark-label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: .04em;
    margin-bottom: 6px;
}
.prod-order-remark-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 220px;
    overflow-y: auto;
    margin-bottom: 8px;
}
.prod-order-remark-empty {
    font-size: 12px;
    padding: 4px 0;
}
.prod-order-remark-item {
    padding: 8px 10px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    background: #fff;
}
.prod-order-remark-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 10px;
    align-items: baseline;
    margin-bottom: 4px;
    font-size: 11px;
    color: #64748b;
}
.prod-order-remark-meta strong {
    color: #0f172a;
    font-size: 12px;
}
.prod-order-remark-text {
    font-size: 13px;
    color: #334155;
    white-space: pre-wrap;
    word-break: break-word;
}
.prod-order-remark-row {
    display: flex;
    gap: 8px;
    align-items: flex-start;
}
.prod-order-remark-row textarea {
    flex: 1 1 auto;
    min-height: 58px;
    resize: vertical;
}
.prod-order-remark-row .btn {
    flex: 0 0 auto;
    white-space: nowrap;
}
.prod-site-clearance {
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.prod-sc-check {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    cursor: pointer;
    user-select: none;
}
.prod-sc-check .form-check-input {
    margin: 0;
    width: 1.1rem;
    height: 1.1rem;
    cursor: pointer;
}
.prod-status-pending { background: #fef3c7; color: #92400e; }
.prod-status-progress { background: #dbeafe; color: #1e40af; }
.prod-status-done { background: #dcfce7; color: #166534; }
.prod-status-other { background: #f1f5f9; color: #475569; }
.prod-order-actions { display: flex; gap: 4px; }
.prod-order-meta {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 8px;
    padding: .75rem 1rem;
    background: #f8fafc;
}
.prod-order-meta div { min-width: 0; }
.prod-order-meta span {
    display: block;
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #94a3b8;
    font-weight: 700;
}
.prod-order-meta strong {
    display: block;
    margin-top: 2px;
    font-size: 12px;
    color: #1e293b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.prod-stage-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 10px;
    padding: 1rem;
    width: 100%;
}
.prod-stage-grid.is-single {
    grid-template-columns: 1fr;
}
.prod-stage-card {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    overflow: hidden;
    background: var(--stage-top);
    box-shadow: 0 1px 2px rgba(15, 23, 42, .04);
    transition: box-shadow .15s ease, border-color .15s ease;
}
.prod-stage-card.is-admin-view.is-entered {
    border-color: var(--stage-accent);
    box-shadow: 0 0 0 2px color-mix(in srgb, var(--stage-accent) 28%, transparent), 0 4px 12px rgba(15, 23, 42, .08);
}
.prod-stage-card.is-admin-view.is-pending {
    opacity: .72;
    border-style: dashed;
}
/* Other stages softer; user's own stages pop */
.prod-stage-grid:has(.is-my-stage:not(.is-admin-view)) .prod-stage-card:not(.is-my-stage):not(.is-admin-view) {
    opacity: .72;
}
/* User stage — not entered yet: red highlight (action needed) */
.prod-stage-card.is-my-stage:not(.is-admin-view).is-pending {
    border: 2px solid #dc2626;
    background: linear-gradient(180deg, #fef2f2 0%, #fecaca 100%);
    box-shadow: 0 0 0 3px rgba(220, 38, 38, .22), 0 6px 16px rgba(220, 38, 38, .14);
    position: relative;
    opacity: 1;
    z-index: 1;
    animation: prod-need-pulse 2.4s ease-in-out infinite;
}
.prod-stage-card.is-my-stage:not(.is-admin-view).is-pending::before {
    content: '';
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 5px;
    background: #dc2626;
    border-radius: 9px 0 0 9px;
}
/* User stage — entry done: calm green */
.prod-stage-card.is-my-stage:not(.is-admin-view).is-entered {
    border: 2px solid #059669;
    background: linear-gradient(180deg, #ecfdf5 0%, #d1fae5 100%);
    box-shadow: 0 0 0 3px rgba(5, 150, 105, .18), 0 4px 12px rgba(5, 150, 105, .1);
    position: relative;
    opacity: 1;
    z-index: 1;
    animation: none;
}
.prod-stage-card.is-my-stage:not(.is-admin-view).is-entered::before {
    content: '';
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 5px;
    background: #059669;
    border-radius: 9px 0 0 9px;
}
@keyframes prod-need-pulse {
    0%, 100% { box-shadow: 0 0 0 3px rgba(220, 38, 38, .22), 0 6px 16px rgba(220, 38, 38, .14); }
    50% { box-shadow: 0 0 0 5px rgba(220, 38, 38, .34), 0 8px 18px rgba(220, 38, 38, .22); }
}
.prod-my-badge {
    display: inline-block;
    vertical-align: middle;
    color: #fff;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .04em;
    text-transform: uppercase;
    border-radius: 999px;
    padding: 2px 7px;
    line-height: 1.2;
}
.prod-my-badge.is-need-entry {
    background: #dc2626;
}
.prod-my-badge.is-done-entry {
    background: #059669;
}
.prod-entered-flag {
    display: inline-flex;
    align-items: center;
    color: var(--stage-accent);
    font-size: 15px;
    line-height: 1;
    padding: 0 2px;
}
.prod-stage-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 6px;
    padding: 10px 10px 8px;
    background: #fff;
}
.prod-stage-owners {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 6px;
    font-size: 13px;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.25;
}
.prod-stage-btns { display: flex; gap: 2px; }
.prod-stage-icon {
    border: 0;
    background: transparent;
    color: #64748b;
    padding: 0 3px;
    line-height: 1;
}
.prod-stage-icon:hover { color: var(--stage-accent); }
.prod-stage-icon:disabled {
    opacity: .35;
    cursor: not-allowed;
    color: #94a3b8;
}
.prod-stage-lock {
    margin-top: 4px;
    font-size: 11px;
    line-height: 1.3;
}
.prod-stage-bottom {
    background: var(--stage-bottom);
    padding: 10px;
    border-top: 1px solid rgba(15, 23, 42, .06);
}
.prod-stage-name {
    font-size: 13px;
    font-weight: 700;
    color: #0f172a;
}
.prod-stage-status {
    margin-top: 4px;
    font-size: 11px;
    font-weight: 600;
    color: #64748b;
}
.prod-stage-status.is-set { color: #0f172a; }
.prod-stage-card.is-admin-view.is-entered .prod-stage-status.is-set {
    color: var(--stage-accent);
    font-weight: 800;
}
/* Dispatch status colors */
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-done {
    border: 2px solid #059669 !important;
    background: linear-gradient(180deg, #ecfdf5 0%, #bbf7d0 100%) !important;
    box-shadow: 0 0 0 3px rgba(5, 150, 105, .2), 0 4px 12px rgba(5, 150, 105, .12);
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-done .prod-stage-status.is-set {
    color: #047857;
    font-weight: 800;
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-ready {
    border: 2px solid #ca8a04 !important;
    background: linear-gradient(180deg, #fefce8 0%, #fef08a 100%) !important;
    box-shadow: 0 0 0 3px rgba(202, 138, 4, .22), 0 4px 12px rgba(202, 138, 4, .12);
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-ready .prod-stage-status.is-set {
    color: #a16207;
    font-weight: 800;
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-partial {
    border: 2px solid #ea580c !important;
    background: linear-gradient(180deg, #fff7ed 0%, #fdba74 100%) !important;
    box-shadow: 0 0 0 3px rgba(234, 88, 12, .22), 0 4px 12px rgba(234, 88, 12, .12);
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-partial .prod-stage-status.is-set {
    color: #c2410c;
    font-weight: 800;
}
html:not([data-theme="light"]) .prod-order-card {
    background: var(--bg-card, #181818);
    border-color: var(--border, rgba(255, 255, 255, .08));
    box-shadow: 0 8px 24px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-priority {
    background: linear-gradient(180deg, rgba(220, 38, 38, .18) 0%, #181818 42%);
}
html:not([data-theme="light"]) .prod-order-card.is-priority .prod-order-head {
    background: linear-gradient(90deg, rgba(220, 38, 38, .22) 0%, rgba(220, 38, 38, .06) 55%, #181818 100%);
    border-bottom-color: rgba(220, 38, 38, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-done {
    border-color: #10b981;
    background: linear-gradient(180deg, rgba(16, 185, 129, .2) 0%, #181818 48%);
    box-shadow: 0 0 0 3px rgba(16, 185, 129, .18), 0 10px 28px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-done .prod-order-head {
    background: linear-gradient(90deg, rgba(16, 185, 129, .24) 0%, rgba(16, 185, 129, .06) 55%, #181818 100%);
    border-bottom-color: rgba(16, 185, 129, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-ready {
    border-color: #eab308;
    background: linear-gradient(180deg, rgba(234, 179, 8, .2) 0%, #181818 48%);
    box-shadow: 0 0 0 3px rgba(234, 179, 8, .18), 0 10px 28px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-ready .prod-order-head {
    background: linear-gradient(90deg, rgba(234, 179, 8, .24) 0%, rgba(234, 179, 8, .06) 55%, #181818 100%);
    border-bottom-color: rgba(234, 179, 8, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-partial {
    border-color: #f97316;
    background: linear-gradient(180deg, rgba(249, 115, 22, .2) 0%, #181818 48%);
    box-shadow: 0 0 0 3px rgba(249, 115, 22, .18), 0 10px 28px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-partial .prod-order-head {
    background: linear-gradient(90deg, rgba(249, 115, 22, .24) 0%, rgba(249, 115, 22, .06) 55%, #181818 100%);
    border-bottom-color: rgba(249, 115, 22, .35);
}
html:not([data-theme="light"]) .prod-order-head {
    border-bottom-color: rgba(255, 255, 255, .07);
}
html:not([data-theme="light"]) .prod-order-sr {
    background: #272d38;
    color: #f8fafc;
}
html:not([data-theme="light"]) .prod-order-no {
    color: #60a5fa;
}
html:not([data-theme="light"]) .prod-order-title {
    color: #f1f5f9;
}
html:not([data-theme="light"]) .prod-order-lead {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-meta {
    background: #131313;
    border-top: 1px solid rgba(255, 255, 255, .06);
    border-bottom: 1px solid rgba(255, 255, 255, .06);
}
html:not([data-theme="light"]) .prod-order-meta span {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-meta strong {
    color: #e2e8f0;
}
html:not([data-theme="light"]) .prod-order-remark {
    background: #131313;
    border-color: rgba(255, 255, 255, .08);
}
html:not([data-theme="light"]) .prod-order-remark-label {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-remark-item {
    background: #1e1e1e;
    border-color: rgba(255, 255, 255, .08);
}
html:not([data-theme="light"]) .prod-order-remark-meta {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-remark-meta strong {
    color: #f1f5f9;
}
html:not([data-theme="light"]) .prod-order-remark-text {
    color: #cbd5e1;
}
html:not([data-theme="light"]) .prod-stage-card {
    border-color: rgba(255, 255, 255, .1);
}
html:not([data-theme="light"]) .prod-stage-top {
    background: #1f242d;
}
html:not([data-theme="light"]) .prod-stage-owners {
    color: #f1f5f9;
}
html:not([data-theme="light"]) .prod-stage-icon {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-stage-card.is-my-stage:not(.is-admin-view) .prod-stage-top {
    background: #fff;
}
html:not([data-theme="light"]) .prod-stage-card.is-my-stage:not(.is-admin-view) .prod-stage-owners {
    color: #0f172a;
}
html:not([data-theme="light"]) .prod-stage-lock {
    color: #94a3b8 !important;
}
html:not([data-theme="light"]) .prod-stage-by {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-entry-at {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-stage-history {
    background: #131313;
    border-color: rgba(255, 255, 255, .08);
}
html:not([data-theme="light"]) .prod-stage-history-title,
html:not([data-theme="light"]) .prod-stage-history-empty,
html:not([data-theme="light"]) .prod-hist-meta {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-hist-change {
    color: #e2e8f0;
}
html:not([data-theme="light"]) .prod-dispatch-timing.is-early,
html:not([data-theme="light"]) .prod-dispatch-timing.is-ontime {
    background: rgba(22, 163, 74, .2);
    color: #86efac;
}
html:not([data-theme="light"]) .prod-dispatch-timing.is-due {
    background: rgba(245, 158, 11, .2);
    color: #fcd34d;
}
html:not([data-theme="light"]) .prod-dispatch-timing.is-late,
html:not([data-theme="light"]) .prod-dispatch-timing.is-overdue {
    background: rgba(220, 38, 38, .22);
    color: #fca5a5;
}
html:not([data-theme="light"]) #planningUpdateModal .alert-warning {
    background: rgba(245, 158, 11, .12);
    border-color: rgba(245, 158, 11, .35);
    color: #fde68a;
}
html:not([data-theme="light"]) #planningUpdateModal .alert-warning .text-danger {
    color: #fca5a5 !important;
}
.prod-stage-extra {
    margin-top: 4px;
    font-size: 11px;
    color: #166534;
    font-weight: 600;
}
.prod-stage-by {
    margin-top: 4px;
    font-size: 10px;
    color: #475569;
}
.prod-stage-by.is-admin-entry {
    margin-top: 8px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}
.prod-entry-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #0f172a;
    color: #fff;
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.2;
}
.prod-entry-chip i { font-size: 12px; opacity: .9; }
.prod-entry-at {
    font-size: 10px;
    color: #64748b;
    font-weight: 600;
}
.prod-stage-history {
    background: #fff;
    border-top: 1px dashed #e2e8f0;
    padding: 8px 10px 10px;
}
.prod-stage-history-title {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #64748b;
    margin-bottom: 6px;
    display: flex;
    align-items: center;
    gap: 4px;
}
.prod-stage-history-empty {
    font-size: 11px;
    color: #94a3b8;
}
.prod-stage-history-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    max-height: 140px;
    overflow: auto;
}
.prod-stage-history-list li {
    padding-left: 8px;
    border-left: 2px solid var(--stage-accent);
}
.prod-hist-change {
    font-size: 11px;
    color: #334155;
    line-height: 1.3;
}
.prod-hist-change span { color: #94a3b8; }
.prod-hist-meta {
    font-size: 10px;
    color: #64748b;
    margin-top: 1px;
}
@media (max-width: 576px) {
    .prod-card-grid { grid-template-columns: 1fr; }
    .prod-order-meta { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .prod-stage-grid { grid-template-columns: 1fr; }
}
</style>

<?php if (in_array(true, $canUpdatePlanning, true)): ?>
<!-- Update Planning Modal (Raw Material / Hardware) -->
<div class="modal fade" id="planningUpdateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="update_planning">
            <input type="hidden" name="planning_type" id="pu_planning_type" value="raw_material">
            <input type="hidden" name="production_order_id" id="pu_order_id" value="">
            <input type="hidden" id="pu_window_qty" value="0">
            <div class="modal-header">
                <h5 class="modal-title" id="pu_modal_title">Update Planning</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>
            <div class="modal-body">
                <p class="text-muted small mb-3">Project: <strong id="pu_project_no"></strong> · Windows: <strong id="pu_modal_window_qty">0</strong></p>
                <div class="mb-3" id="pu_status_wrap">
                    <label class="form-label fw-bold small">Status <span class="text-danger">*</span></label>
                    <select name="status_id" id="pu_status_id" class="form-select js-select2" data-placeholder="Select status" required>
                        <option value="">Select status</option>
                    </select>
                </div>
                <div id="pu_install_lift_fields" style="display:none;">
                    <div class="prod-install-form-grid mb-2">
                        <div class="prod-install-form-col">
                            <div class="prod-install-form-head">Material Lifting</div>
                            <div class="mb-2">
                                <label class="form-label fw-bold small" for="pu_frame_lifting">Frame Lifting</label>
                                <select name="frame_lifting" id="pu_frame_lifting" class="form-select js-select2" data-placeholder="Select frame lifting">
                                    <option value="">Select</option>
                                    <option value="Complete">Complete</option>
                                    <option value="Pending">Pending</option>
                                </select>
                            </div>
                            <div class="mb-0">
                                <label class="form-label fw-bold small" for="pu_glass_lifting">Glass Lifting</label>
                                <select name="glass_lifting" id="pu_glass_lifting" class="form-select js-select2" data-placeholder="Select glass lifting">
                                    <option value="">Select</option>
                                    <option value="Complete">Complete</option>
                                    <option value="Pending">Pending</option>
                                </select>
                            </div>
                        </div>
                        <div class="prod-install-form-col">
                            <div class="prod-install-form-head">Installation Status</div>
                            <div class="mb-2">
                                <label class="form-label fw-bold small" for="pu_install_completed_qty">Completed QTY <span class="text-danger">*</span></label>
                                <input type="number" min="0" step="1" name="measured_qty" id="pu_install_completed_qty" class="form-control" placeholder="Enter completed quantity" oninput="syncInstallationPending()">
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold small" for="pu_install_pending_qty">Pending QTY</label>
                                <input type="number" id="pu_install_pending_qty" class="form-control bg-light" value="0" readonly tabindex="-1">
                            </div>
                            <div id="pu_pending_side_wrap" style="display:none;">
                                <div class="form-label fw-bold small mb-1">Pending from <span class="text-danger">*</span></div>
                                <div class="d-flex flex-wrap gap-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="pu_pending_client" value="client">
                                        <label class="form-check-label" for="pu_pending_client">Client side pending</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="pu_pending_own" value="own">
                                        <label class="form-check-label" for="pu_pending_own">Own side pending</label>
                                    </div>
                                </div>
                                <input type="hidden" name="pending_side" id="pu_pending_side" value="">
                            </div>
                        </div>
                    </div>
                </div>
                <div id="pu_date_fields" style="display:none;">
                    <div class="mb-3" id="pu_date_wrap">
                        <label class="form-label fw-bold small" id="pu_date_label">Date <span class="text-danger">*</span></label>
                        <input type="date" name="status_date" id="pu_status_date" class="form-control" min="1900-01-01" max="9999-12-31">
                    </div>
                    <div class="mb-0" id="pu_qty_wrap" style="display:none;">
                        <label class="form-label fw-bold small" id="pu_qty_label">Measured Window Qty <span class="text-danger">*</span></label>
                        <input type="number" min="0" step="1" name="measured_qty" id="pu_measured_qty" class="form-control" placeholder="Enter measured quantity">
                        <div class="alert alert-warning border py-2 mt-2 mb-0 small" id="pu_fm_pending_wrap" style="display:none;">
                            Windows: <strong id="pu_fm_window_qty">0</strong>
                            · Measured: <strong id="pu_fm_measured_qty">0</strong>
                            · Pending: <strong id="pu_fm_pending_qty" class="text-danger">0</strong>
                        </div>
                        <div class="alert alert-info border py-2 mt-2 mb-0 small" id="pu_gr_ordered_wrap" style="display:none;">
                            Ordered — Plant: <strong id="pu_gr_plant_qty">0</strong>
                            · Site: <strong id="pu_gr_site_qty">0</strong>
                            · Total: <strong id="pu_gr_total_qty">0</strong>
                            <div class="mt-1 text-muted">Enter how many received at Plant and Site.</div>
                        </div>
                    </div>
                </div>
                <div id="pu_plant_site_fields" style="display:none;">
                    <div class="row g-3">
                        <div class="col-6">
                            <label class="form-label fw-bold small" id="pu_plant_qty_label">Glass Ordered Plant Qty</label>
                            <input type="number" min="0" step="1" name="plant_qty" id="pu_plant_qty" class="form-control" placeholder="Enter plant quantity" oninput="syncGlassPlantSiteExpFields()">
                            <div class="mt-2" id="pu_plant_exp_wrap" style="display:none;">
                                <label class="form-label fw-bold small" for="pu_plant_exp_date">Glass expected delivery date Plant <span class="text-danger">*</span></label>
                                <input type="date" name="plant_exp_date" id="pu_plant_exp_date" class="form-control" min="1900-01-01" max="9999-12-31">
                            </div>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-bold small" id="pu_site_qty_label">Glass Ordered Site Qty</label>
                            <input type="number" min="0" step="1" name="site_qty" id="pu_site_qty" class="form-control" placeholder="Enter site quantity" oninput="syncGlassPlantSiteExpFields()">
                            <div class="mt-2" id="pu_site_exp_wrap" style="display:none;">
                                <label class="form-label fw-bold small" for="pu_site_exp_date">Glass expected delivery date Site <span class="text-danger">*</span></label>
                                <input type="date" name="site_exp_date" id="pu_site_exp_date" class="form-control" min="1900-01-01" max="9999-12-31">
                            </div>
                        </div>
                    </div>
                </div>
                <div id="pu_glass_order_fields" style="display:none;">
                    <div class="mb-3">
                        <label class="form-label fw-bold small d-flex justify-content-between align-items-center">
                            <span>Glass Vendor</span>
                            <a href="#" class="text-primary small fw-normal ms-1 text-decoration-none" id="pu_quick_vendor_btn" onclick="quickAddGlassVendor();return false;"><i class="bi bi-plus-circle"></i> Add</a>
                        </label>
                        <select name="vendor_id" id="pu_vendor_id" class="form-select js-select2-vendor" data-placeholder="Select glass vendor">
                            <option value="">Select glass vendor</option>
                        </select>
                        <div id="pu_quick_vendor_box" class="border rounded bg-light p-2 mt-2" style="display:none;">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold small text-primary">New Glass Vendor</span>
                                <button type="button" class="btn-close btn-sm" aria-label="Close" onclick="toggleQuickGlassVendor(false)"></button>
                            </div>
                            <div class="row g-2">
                                <div class="col-12">
                                    <input type="text" id="qv_vendor_name" class="form-control form-control-sm" maxlength="150" placeholder="Vendor Name *">
                                </div>
                                <div class="col-6">
                                    <input type="text" id="qv_contact_person" class="form-control form-control-sm" maxlength="150" placeholder="Contact Person">
                                </div>
                                <div class="col-6">
                                    <input type="text" id="qv_phone" class="form-control form-control-sm" maxlength="30" placeholder="Phone / Mobile">
                                </div>
                                <div class="col-12">
                                    <textarea id="qv_address" class="form-control form-control-sm" rows="2" placeholder="Address"></textarea>
                                </div>
                                <div class="col-12 d-flex justify-content-end gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleQuickGlassVendor(false)">Cancel</button>
                                    <button type="button" class="btn btn-sm btn-primary" id="qv_save_btn" onclick="saveQuickGlassVendor()">Save Vendor</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-bold small">Glass Estimation No.</label>
                        <input type="text" name="estimation_no" id="pu_estimation_no" class="form-control" maxlength="120" placeholder="Enter estimation number">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Save Status</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const PLANNING_STATUSES = <?= $planningStatusesJson ?: '{}' ?>;
const PLANNING_LABELS = <?= json_encode($planningColumns, JSON_UNESCAPED_UNICODE) ?>;
const PLANNING_LIVE_URL = '<?= BASE_URL ?>pages/production.php?ajax=planning_live';
const CURRENT_USER_ID = <?= (int) $currentUserId ?>;
const IS_ADMIN_VIEW = <?= $isAdminView ? 'true' : 'false' ?>;
window.CURRENT_WORK_FILTER = <?= json_encode($filterWork, JSON_UNESCAPED_UNICODE) ?>;

/** Admin only: click anywhere on card head → expand; click again → collapse. Staff: always open. */
function setProdOrderCardOpen(card, open) {
    if (!card || !IS_ADMIN_VIEW) return;
    open = !!open;
    card.classList.toggle('is-expanded', open);
    card.classList.toggle('is-collapsed', !open);
    const head = card.querySelector('[data-role="order-toggle"]');
    if (head) head.setAttribute('aria-expanded', open ? 'true' : 'false');
    try {
        const id = card.getAttribute('data-order-id') || '';
        if (id) {
            const key = 'prod_card_open_' + id;
            if (open) sessionStorage.setItem(key, '1');
            else sessionStorage.removeItem(key);
        }
    } catch (e) {}
}

function toggleProdOrderCard(card, forceOpen) {
    if (!card || !IS_ADMIN_VIEW) return;
    const willOpen = typeof forceOpen === 'boolean'
        ? forceOpen
        : !card.classList.contains('is-expanded');
    setProdOrderCardOpen(card, willOpen);
}

if (IS_ADMIN_VIEW) {
    document.addEventListener('click', function (e) {
        const head = e.target.closest('.prod-order-head[data-role="order-toggle"]');
        if (!head) return;
        // Only skip Edit / Delete / Add-sub — checklist + empty area + chevron all toggle
        if (e.target.closest('[data-no-toggle="1"]')) return;
        e.preventDefault();
        toggleProdOrderCard(head.closest('.prod-order-card'));
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const head = e.target.closest('.prod-order-head[data-role="order-toggle"]');
        if (!head) return;
        if (e.target.closest('[data-no-toggle="1"]')) return;
        e.preventDefault();
        toggleProdOrderCard(head.closest('.prod-order-card'));
    });
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.prod-order-card[data-order-id]').forEach(function (card) {
            const id = card.getAttribute('data-order-id') || '';
            if (!id) return;
            try {
                if (sessionStorage.getItem('prod_card_open_' + id) === '1') {
                    setProdOrderCardOpen(card, true);
                }
            } catch (e) {}
        });
    });
}

function dayWord(n) {
    n = Math.abs(Number(n) || 0);
    return n + ' ' + (n === 1 ? 'day' : 'days');
}

function ymdToUtcMs(ymd) {
    if (!ymd) return null;
    const m = String(ymd).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return null;
    return Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
}

function computeDispatchTiming(plannedYmd, actualYmd) {
    const plannedMs = ymdToUtcMs(plannedYmd);
    if (plannedMs == null) return null;
    const actualMs = ymdToUtcMs(actualYmd);
    if (actualMs != null) {
        const diff = Math.round((actualMs - plannedMs) / 86400000);
        if (diff < 0) return { label: 'Early ' + dayWord(diff), tone: 'early' };
        if (diff > 0) return { label: 'Late ' + dayWord(diff), tone: 'late' };
        return { label: 'On time', tone: 'ontime' };
    }
    const now = new Date();
    const todayMs = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());
    const diff = Math.round((plannedMs - todayMs) / 86400000);
    if (diff > 0) return { label: 'Due in ' + dayWord(diff), tone: 'due' };
    if (diff < 0) return { label: 'Overdue ' + dayWord(diff), tone: 'overdue' };
    return { label: 'Due today', tone: 'due' };
}

function applyDispatchTimingBadge(orderCard, plannedYmd, actualYmd) {
    if (!IS_ADMIN_VIEW || !orderCard) return;
    const badge = orderCard.querySelector('[data-role="dispatch-timing"]');
    if (!badge) return;
    const planned = plannedYmd != null ? plannedYmd : (orderCard.getAttribute('data-planned-dispatch') || '');
    const actual = actualYmd != null ? actualYmd : (orderCard.getAttribute('data-actual-dispatch') || '');
    if (plannedYmd != null) orderCard.setAttribute('data-planned-dispatch', planned || '');
    if (actualYmd != null) orderCard.setAttribute('data-actual-dispatch', actual || '');
    const timing = computeDispatchTiming(planned || '', actual || '');
    badge.className = 'prod-dispatch-timing';
    if (!timing) {
        badge.textContent = '';
        badge.hidden = true;
        return;
    }
    badge.textContent = timing.label;
    badge.classList.add('is-' + timing.tone);
    badge.hidden = false;
}

async function saveOrderRemark(orderId, btn) {
    const wrap = document.querySelector('[data-role="order-remark-wrap"][data-order-id="' + orderId + '"]');
    const ta = wrap ? wrap.querySelector('[data-role="order-remark"]') : null;
    if (!ta) return;
    const text = (ta.value || '').trim();
    if (!text) {
        if (typeof showToast === 'function') showToast('Remark is required.', 'error', 2500);
        else alert('Remark is required.');
        return;
    }
    if (btn) btn.disabled = true;
    try {
        const fd = new FormData();
        fd.set('action', 'save_order_remark');
        fd.set('ajax', '1');
        fd.set('order_id', String(orderId));
        fd.set('remark', text);
        const res = await fetch(window.location.href, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Update failed.');
        const list = wrap.querySelector('[data-role="order-remark-list"]');
        const empty = wrap.querySelector('[data-role="order-remark-empty"]');
        if (empty) empty.remove();
        const r = data.remark || {};
        if (list) {
            const item = document.createElement('div');
            item.className = 'prod-order-remark-item';
            item.setAttribute('data-remark-id', String(r.id || ''));
            const meta = document.createElement('div');
            meta.className = 'prod-order-remark-meta';
            const byEl = document.createElement('strong');
            byEl.textContent = r.by || 'User';
            const atEl = document.createElement('span');
            atEl.textContent = r.at || '';
            meta.appendChild(byEl);
            meta.appendChild(atEl);
            const textEl = document.createElement('div');
            textEl.className = 'prod-order-remark-text';
            textEl.textContent = r.remark || text;
            item.appendChild(meta);
            item.appendChild(textEl);
            list.prepend(item);
        }
        ta.value = '';
        if (typeof showToast === 'function') showToast(data.msg || 'Remark added.', 'success', 2000);
    } catch (err) {
        if (typeof showToast === 'function') showToast(err.message || 'Update failed', 'error', 3000);
        else alert(err.message || 'Update failed.');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function saveOrderSchedule(orderId, btn) {
    const wrap = btn ? btn.closest('[data-role="schedule-wrap"]') : null;
    if (!wrap) return;
    const shade = wrap.querySelector('[data-role="schedule-shade"]');
    const start = wrap.querySelector('[data-role="schedule-start"]');
    const end = wrap.querySelector('[data-role="schedule-end"]');
    const fd = new FormData();
    fd.append('action', 'update_order_schedule');
    fd.append('ajax', '1');
    fd.append('order_id', String(orderId));
    fd.append('coating_shade_id', shade ? shade.value : '');
    fd.append('start_date', start ? start.value : '');
    fd.append('dispatch_date', end ? end.value : '');
    if (btn) btn.disabled = true;
    try {
        const res = await fetch(window.location.pathname, {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        const data = await res.json();
        if (!data || !data.ok) {
            alert((data && data.msg) ? data.msg : 'Save failed.');
            return;
        }
        if (btn) {
            const old = btn.textContent;
            btn.textContent = 'Saved';
            setTimeout(function () { btn.textContent = old || 'Save'; }, 1200);
        }
    } catch (err) {
        alert('Save failed.');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function toggleSiteClearance(el) {
    if (!el) return;
    const orderId = Number(el.getAttribute('data-order-id') || 0);
    const checked = !!el.checked;
    const label = el.closest('[data-role="site-clearance-wrap"]')?.querySelector('[data-role="site-clearance-label"]');
    el.disabled = true;
    try {
        const fd = new FormData();
        fd.set('action', 'toggle_site_clearance');
        fd.set('ajax', '1');
        fd.set('order_id', String(orderId));
        fd.set('site_clearance', checked ? '1' : '0');
        const res = await fetch(window.location.href, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Update failed.');
        if (label) {
            label.textContent = Number(data.site_clearance) === 1 ? 'Yes' : 'No';
            label.classList.toggle('text-success', Number(data.site_clearance) === 1);
            label.classList.toggle('text-muted', Number(data.site_clearance) !== 1);
        }
        // Site Clearance Pending list: remove card once cleared
        if (Number(data.site_clearance) === 1) {
            const params = new URLSearchParams(window.location.search || '');
            if (String(params.get('site_clearance') || '').toLowerCase() === 'pending') {
                const card = el.closest('article.prod-order-card');
                if (card) card.remove();
            }
        }
        if (typeof showToast === 'function') showToast(data.msg || 'Updated', 'success', 2000);
    } catch (err) {
        el.checked = !checked;
        if (typeof showToast === 'function') showToast(err.message || 'Update failed', 'error', 3000);
        else alert(err.message || 'Update failed.');
    } finally {
        el.disabled = false;
    }
}
let GLASS_VENDORS = <?= $glassVendorsJson ?: '[]' ?>;
let planningLiveTick = 0;

function syncGlassPlantSiteExpFields(opts) {
    const clearHidden = !(opts && opts.keepHiddenValues);
    const type = document.getElementById('pu_planning_type')?.value || '';
    // Glass received uses plant/site qty only — no exp dates
    if (type === 'glass_received') {
        const plantExpWrap = document.getElementById('pu_plant_exp_wrap');
        const siteExpWrap = document.getElementById('pu_site_exp_wrap');
        const plantExpEl = document.getElementById('pu_plant_exp_date');
        const siteExpEl = document.getElementById('pu_site_exp_date');
        if (plantExpWrap) plantExpWrap.style.display = 'none';
        if (siteExpWrap) siteExpWrap.style.display = 'none';
        if (plantExpEl) { plantExpEl.required = false; if (clearHidden) plantExpEl.value = ''; }
        if (siteExpEl) { siteExpEl.required = false; if (clearHidden) siteExpEl.value = ''; }
        return;
    }
    const plantEl = document.getElementById('pu_plant_qty');
    const siteEl = document.getElementById('pu_site_qty');
    const plantExpWrap = document.getElementById('pu_plant_exp_wrap');
    const siteExpWrap = document.getElementById('pu_site_exp_wrap');
    const plantExpEl = document.getElementById('pu_plant_exp_date');
    const siteExpEl = document.getElementById('pu_site_exp_date');
    const plantQty = plantEl && String(plantEl.value || '').trim() !== '' ? Number(plantEl.value) : 0;
    const siteQty = siteEl && String(siteEl.value || '').trim() !== '' ? Number(siteEl.value) : 0;
    const showPlantExp = Number.isFinite(plantQty) && plantQty > 0;
    const showSiteExp = Number.isFinite(siteQty) && siteQty > 0;
    if (plantExpWrap) plantExpWrap.style.display = showPlantExp ? '' : 'none';
    if (siteExpWrap) siteExpWrap.style.display = showSiteExp ? '' : 'none';
    if (plantExpEl) {
        plantExpEl.required = showPlantExp;
        if (!showPlantExp && clearHidden) plantExpEl.value = '';
    }
    if (siteExpEl) {
        siteExpEl.required = showSiteExp;
        if (!showSiteExp && clearHidden) siteExpEl.value = '';
    }
}

function syncInstallPendingSide(side) {
    const clientEl = document.getElementById('pu_pending_client');
    const ownEl = document.getElementById('pu_pending_own');
    const hiddenEl = document.getElementById('pu_pending_side');
    if (!clientEl || !ownEl || !hiddenEl) return;
    if (side === 'client') {
        clientEl.checked = true;
        ownEl.checked = false;
        hiddenEl.value = 'client';
    } else if (side === 'own') {
        ownEl.checked = true;
        clientEl.checked = false;
        hiddenEl.value = 'own';
    } else {
        clientEl.checked = false;
        ownEl.checked = false;
        hiddenEl.value = '';
    }
}

function setInstallLiftSelect(el, value) {
    if (!el) return;
    el.value = value;
    if (window.jQuery && jQuery.fn.select2 && jQuery(el).hasClass('js-select2')) {
        try { jQuery(el).val(value).trigger('change.select2'); } catch (e) {}
    }
}

function syncInstallationPending() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    const fmWrap = document.getElementById('pu_fm_pending_wrap');
    const winEl = document.getElementById('pu_window_qty');
    const pendShow = document.getElementById('pu_install_pending_qty');
    const installQtyEl = document.getElementById('pu_install_completed_qty');
    const fmQtyEl = document.getElementById('pu_measured_qty');
    const pendSideWrap = document.getElementById('pu_pending_side_wrap');
    const frameLiftEl = document.getElementById('pu_frame_lifting');
    const glassLiftEl = document.getElementById('pu_glass_lifting');
    const wq = Number(winEl?.value || 0);
    const cq = Number((type === 'installation' ? installQtyEl : fmQtyEl)?.value || 0);
    const pending = Math.max(0, wq - cq);

    if (type === 'installation' && pendShow) {
        pendShow.value = String(pending);
    }
    // Full completed qty → Frame/Glass auto Complete (order will save as Completed)
    if (type === 'installation' && wq > 0 && pending === 0 && String(installQtyEl?.value || '') !== '') {
        setInstallLiftSelect(frameLiftEl, 'Complete');
        setInstallLiftSelect(glassLiftEl, 'Complete');
    }
    if (pendSideWrap) {
        if (type === 'installation' && pending > 0) {
            pendSideWrap.style.display = '';
        } else {
            pendSideWrap.style.display = 'none';
            if (type === 'installation') syncInstallPendingSide('');
        }
    }

    // Final Measurement + Partial → live pending under qty
    if (fmWrap) {
        let showFm = false;
        if (type === 'final_measurement') {
            showFm = (getSelectedPlanningStatusName() === 'partial');
        }
        if (showFm) {
            fmWrap.style.display = '';
            const fmWin = document.getElementById('pu_fm_window_qty');
            const fmMeas = document.getElementById('pu_fm_measured_qty');
            const fmPend = document.getElementById('pu_fm_pending_qty');
            if (fmWin) fmWin.textContent = String(wq);
            if (fmMeas) fmMeas.textContent = String(cq);
            if (fmPend) fmPend.textContent = String(pending);
        } else {
            fmWrap.style.display = 'none';
        }
    }
}

function fillGlassVendorSelect(selectedId) {
    const sel = document.getElementById('pu_vendor_id');
    if (!sel) return;
    sel.innerHTML = '<option value="">Select vendor</option>';
    (GLASS_VENDORS || []).forEach(v => {
        const opt = document.createElement('option');
        opt.value = String(v.id);
        opt.textContent = v.vendor_name;
        sel.appendChild(opt);
    });
    if (selectedId > 0) sel.value = String(selectedId);
}

function toggleQuickGlassVendor(show) {
    const box = document.getElementById('pu_quick_vendor_box');
    if (!box) return;
    if (show) {
        box.style.display = '';
        const nameEl = document.getElementById('qv_vendor_name');
        if (nameEl) nameEl.focus();
    } else {
        box.style.display = 'none';
        ['qv_vendor_name', 'qv_contact_person', 'qv_phone', 'qv_address'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
    }
}

function quickAddGlassVendor() {
    const box = document.getElementById('pu_quick_vendor_box');
    const isVisible = box && box.style.display !== 'none';
    toggleQuickGlassVendor(!isVisible);
}

async function saveQuickGlassVendor() {
    const nameEl = document.getElementById('qv_vendor_name');
    const cpEl = document.getElementById('qv_contact_person');
    const phoneEl = document.getElementById('qv_phone');
    const addrEl = document.getElementById('qv_address');
    const saveBtn = document.getElementById('qv_save_btn');

    const trimmed = String(nameEl ? nameEl.value : '').trim();
    if (!trimmed) {
        alert('Vendor name is required.');
        if (nameEl) nameEl.focus();
        return;
    }

    if (saveBtn) saveBtn.disabled = true;
    try {
        const body = new URLSearchParams();
        body.set('action', 'quick_glass_vendor');
        body.set('vendor_name', trimmed);
        body.set('contact_person', String(cpEl ? cpEl.value : '').trim());
        body.set('phone', String(phoneEl ? phoneEl.value : '').trim());
        body.set('address', String(addrEl ? addrEl.value : '').trim());
        body.set('ajax', '1');
        const res = await fetch('<?= BASE_URL ?>pages/production.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        });
        const data = await res.json();
        if (!data || !data.ok) {
            alert((data && data.msg) || 'Could not add vendor.');
            return;
        }
        const exists = (GLASS_VENDORS || []).some(v => Number(v.id) === Number(data.id));
        if (!exists) {
            GLASS_VENDORS = [...(GLASS_VENDORS || []), { id: data.id, vendor_name: data.vendor_name }];
            GLASS_VENDORS.sort((a, b) => String(a.vendor_name).localeCompare(String(b.vendor_name)));
        }
        fillGlassVendorSelect(Number(data.id));
        if (window.jQuery && jQuery.fn.select2) {
            const $v = jQuery('#pu_vendor_id');
            if ($v.hasClass('select2-hidden-accessible')) $v.trigger('change');
        }
        toggleQuickGlassVendor(false);
    } catch (e) {
        alert('Could not add vendor.');
    } finally {
        if (saveBtn) saveBtn.disabled = false;
    }
}

function getVisibleOrderIds() {
    return Array.from(document.querySelectorAll('.prod-order-card[data-order-id]'))
        .map(el => Number(el.getAttribute('data-order-id') || 0))
        .filter(id => id > 0);
}

function escHtml(str) {
    return String(str || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function getSelectedPlanningStatusName() {
    const sel = document.getElementById('pu_status_id');
    const type = document.getElementById('pu_planning_type')?.value || '';
    if (!sel) return '';
    const id = Number(sel.value || 0);
    const statuses = PLANNING_STATUSES[type] || [];
    const found = statuses.find(s => Number(s.id) === id);
    if (found) return String(found.status_name || '').trim().toLowerCase();
    const opt = sel.options[sel.selectedIndex];
    return opt ? String(opt.textContent || '').trim().toLowerCase() : '';
}

let _fmStatusFromQtyLock = false;

function findFmStatusIdByName(name) {
    const statuses = PLANNING_STATUSES.final_measurement || [];
    const hit = statuses.find(s => String(s.status_name || '').trim().toLowerCase() === name);
    return hit ? String(hit.id) : '';
}

/** Typing full Windows qty (e.g. 9) → auto Status Complete; less → Partial */
function syncFinalMeasurementStatusFromQty() {
    if (_fmStatusFromQtyLock) return;
    const type = document.getElementById('pu_planning_type')?.value || '';
    if (type !== 'final_measurement') return;
    const qtyEl = document.getElementById('pu_measured_qty');
    const winEl = document.getElementById('pu_window_qty');
    const sel = document.getElementById('pu_status_id');
    if (!qtyEl || !winEl || !sel || qtyEl.readOnly) return;

    let wq = Number(winEl.value || 0);
    if (!wq) {
        const orderId = document.getElementById('pu_order_id')?.value || '';
        const card = orderId ? document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]') : null;
        if (card) {
            wq = Number(card.getAttribute('data-window-qty') || 0);
            if (wq > 0) winEl.value = String(wq);
        }
    }
    if (wq <= 0 || String(qtyEl.value).trim() === '') {
        syncInstallationPending();
        return;
    }
    const cq = Number(qtyEl.value || 0);
    if (!Number.isFinite(cq) || cq < 0) {
        syncInstallationPending();
        return;
    }

    let targetId = '';
    if (cq >= wq) {
        targetId = findFmStatusIdByName('complete');
        qtyEl.value = String(wq);
    } else if (cq > 0) {
        targetId = findFmStatusIdByName('partial');
    }
    if (!targetId || String(sel.value) === targetId) {
        syncInstallationPending();
        return;
    }

    _fmStatusFromQtyLock = true;
    sel.value = targetId;
    if (window.jQuery && jQuery.fn.select2 && jQuery(sel).hasClass('select2-hidden-accessible')) {
        jQuery(sel).val(targetId).trigger('change');
    } else {
        sel.dispatchEvent(new Event('change', { bubbles: true }));
    }
    _fmStatusFromQtyLock = false;
    syncFinalMeasurementFields();
}

function syncFinalMeasurementFields() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    const qtyEl = document.getElementById('pu_measured_qty');
    const winEl = document.getElementById('pu_window_qty');
    if (!qtyEl || !winEl) return;
    if (type !== 'final_measurement') {
        qtyEl.readOnly = false;
        qtyEl.classList.remove('bg-light');
        return;
    }
    const name = getSelectedPlanningStatusName();
    let wq = Number(winEl.value || 0);
    if (!wq) {
        const orderId = document.getElementById('pu_order_id')?.value || '';
        const card = orderId ? document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]') : null;
        if (card) {
            wq = Number(card.getAttribute('data-window-qty') || 0);
            if (wq > 0) winEl.value = String(wq);
        }
    }
    if (name === 'complete') {
        // Complete → auto fill full Windows qty
        if (wq > 0) qtyEl.value = String(wq);
        qtyEl.readOnly = true;
        qtyEl.classList.add('bg-light');
        qtyEl.removeAttribute('max');
        qtyEl.placeholder = 'Enter measured quantity';
    } else {
        // Partial: editable qty, must stay below full Windows
        qtyEl.readOnly = false;
        qtyEl.classList.remove('bg-light');
        qtyEl.placeholder = 'Enter measured quantity';
        if (wq > 1) {
            qtyEl.max = String(wq - 1);
        } else if (wq > 0) {
            qtyEl.max = '0';
        } else {
            qtyEl.removeAttribute('max');
        }
        const cq = Number(qtyEl.value || 0);
        if (wq > 0 && cq >= wq) {
            qtyEl.value = '';
        }
    }
    syncInstallationPending();
}

function validateFinalMeasurementPartialQty() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    if (type !== 'final_measurement') return true;
    const name = getSelectedPlanningStatusName();
    if (name !== 'partial') return true;
    const qtyEl = document.getElementById('pu_measured_qty');
    const winEl = document.getElementById('pu_window_qty');
    const wq = Number(winEl?.value || 0);
    const cq = Number(qtyEl?.value || 0);
    if (!qtyEl || String(qtyEl.value).trim() === '') {
        alert('Measured window quantity is required for Partial status.');
        qtyEl?.focus();
        return false;
    }
    if (!Number.isFinite(cq) || cq <= 0) {
        alert('For Partial status, measured quantity must be greater than 0.');
        qtyEl.focus();
        return false;
    }
    if (wq > 0 && cq >= wq) {
        alert('For Partial status, measured quantity must be less than total windows (' + wq + '). Select Complete for full quantity.');
        qtyEl.focus();
        return false;
    }
    return true;
}

function syncStatusWiseDateFields() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    const isDual = (type === 'final_production_size' || type === 'production_report_print' || type === 'production_report_cross_check');
    const dateWrap = document.getElementById('pu_date_wrap');
    const dateEl = document.getElementById('pu_status_date');
    const dateLabel = document.getElementById('pu_date_label');
    const sel = document.getElementById('pu_status_id');
    if (!isDual || !dateEl) return;
    const opt = sel?.options?.[sel.selectedIndex];
    const name = opt ? String(opt.textContent || '').trim().toLowerCase() : '';
    const today = new Date().toISOString().slice(0, 10);
    if (dateWrap) dateWrap.style.display = '';
    if (name === 'received') {
        if (dateLabel) dateLabel.innerHTML = 'Received Date <span class="text-danger">*</span>';
        dateEl.required = true;
        dateEl.value = dateEl.dataset.received || today;
    } else if (name === 'complete') {
        if (dateLabel) dateLabel.innerHTML = 'Complete Date <span class="text-danger">*</span>';
        dateEl.required = true;
        dateEl.value = dateEl.dataset.complete || today;
    } else {
        if (dateLabel) dateLabel.innerHTML = 'Date <span class="text-danger">*</span>';
        dateEl.required = false;
        dateEl.value = '';
    }
}

function openPlanningUpdate(orderId, projectNo, planningType, currentStatusId, measuredQty, statusDate, windowQty, completeDate, plantQty, siteQty, vendorId, estimationNo) {
    const type = planningType || 'raw_material';
    const label = PLANNING_LABELS[type] || 'Planning';
    if (type === 'final_measurement') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-measurement-inform-set') !== '1') {
            alert('Informing to take Measurements must be set before Final Measurement entry.');
            return;
        }
    }
    if (type === 'final_production_size' || type === 'production_report_print') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-fpa-set') !== '1') {
            alert('Final Production Approval must be set before this entry.');
        return;
    }
    }
    if (type === 'production_report_cross_check') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-dolly-disha-set') !== '1') {
            alert('Final Production Size and Production Report Print must be completed first.');
            return;
        }
    }
    if (type === 'production_planning_report') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-cross-check-set') !== '1') {
            alert('Production Report Cross check must be completed first.');
            return;
        }
    }
    if (type === 'installation') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-dispatch-set') !== '1') {
            alert('Dispatch Status & Date must be set before this entry.');
            return;
        }
    }
    document.getElementById('pu_order_id').value = orderId;
    document.getElementById('pu_project_no').innerText = projectNo;
    document.getElementById('pu_planning_type').value = type;
    document.getElementById('pu_modal_title').innerText = 'Update ' + label;

    let wq = Number(windowQty || 0);
    if (!wq) {
        const card = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (card) wq = Number(card.getAttribute('data-window-qty') || 0);
    }
    document.getElementById('pu_window_qty').value = String(wq > 0 ? wq : 0);
    const modalWinEl = document.getElementById('pu_modal_window_qty');
    if (modalWinEl) modalWinEl.textContent = String(wq > 0 ? wq : 0);

    const qtyPlaceholderEl = document.getElementById('pu_measured_qty');
    const installQtyPlaceholderEl = document.getElementById('pu_install_completed_qty');
    const grOrderedWrapEarly = document.getElementById('pu_gr_ordered_wrap');
    if (grOrderedWrapEarly) grOrderedWrapEarly.style.display = 'none';
    if (qtyPlaceholderEl) {
        if (type === 'final_measurement') {
            qtyPlaceholderEl.placeholder = 'Enter measured quantity';
        } else {
            qtyPlaceholderEl.placeholder = 'Enter quantity';
        }
        if (wq > 0 && type === 'final_measurement') {
            qtyPlaceholderEl.max = String(wq);
        } else {
            qtyPlaceholderEl.removeAttribute('max');
        }
    }
    // Glass received: show ordered plant/site caps + fill receive inputs
    if (type === 'glass_received') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        const gtCard = orderCard ? orderCard.querySelector('.prod-stage-card[data-planning-type="glass_type_plant_site"]') : null;
        const pqEl = gtCard ? gtCard.querySelector('[data-role="plant-qty"]') : null;
        const sqEl = gtCard ? gtCard.querySelector('[data-role="site-qty"]') : null;
        const pqVal = pqEl ? Number(pqEl.textContent || 0) : 0;
        const sqVal = sqEl ? Number(sqEl.textContent || 0) : 0;
        const grP = document.getElementById('pu_gr_plant_qty');
        const grS = document.getElementById('pu_gr_site_qty');
        const grT = document.getElementById('pu_gr_total_qty');
        if (grP) grP.textContent = String(pqVal);
        if (grS) grS.textContent = String(sqVal);
        if (grT) grT.textContent = String(pqVal + sqVal);
        if (grOrderedWrapEarly) {
            // Move ordered info under plant/site fields visually via showing wrap inside plant_site after open
            grOrderedWrapEarly.style.display = '';
        }
        const plantInput = document.getElementById('pu_plant_qty');
        const siteInput = document.getElementById('pu_site_qty');
        if (plantInput && Number.isFinite(pqVal) && pqVal >= 0) plantInput.max = String(pqVal);
        if (siteInput && Number.isFinite(sqVal) && sqVal >= 0) siteInput.max = String(sqVal);
    }
    if (installQtyPlaceholderEl) {
        if (wq > 0 && type === 'installation') installQtyPlaceholderEl.max = String(wq);
        else installQtyPlaceholderEl.removeAttribute('max');
    }

    const sel = document.getElementById('pu_status_id');
    const statusWrap = document.getElementById('pu_status_wrap');
    const statuses = PLANNING_STATUSES[type] || [];
    sel.innerHTML = '<option value="">Select status</option>';
    statuses.forEach(s => {
        const opt = document.createElement('option');
        opt.value = String(s.id);
        opt.textContent = s.status_name;
        sel.appendChild(opt);
    });
    sel.value = currentStatusId > 0 ? String(currentStatusId) : '';

    const dateWrap = document.getElementById('pu_date_fields');
    const qtyWrap = document.getElementById('pu_qty_wrap');
    const plantSiteWrap = document.getElementById('pu_plant_site_fields');
    const glassOrderWrap = document.getElementById('pu_glass_order_fields');
    const installLiftWrap = document.getElementById('pu_install_lift_fields');
    toggleQuickGlassVendor(false);
    const dateEl = document.getElementById('pu_status_date');
    const dateLabel = document.getElementById('pu_date_label');
    const qtyEl = document.getElementById('pu_measured_qty');
    const installQtyEl = document.getElementById('pu_install_completed_qty');
    const qtyLabel = document.getElementById('pu_qty_label');
    const plantEl = document.getElementById('pu_plant_qty');
    const siteEl = document.getElementById('pu_site_qty');
    const vendorEl = document.getElementById('pu_vendor_id');
    const estEl = document.getElementById('pu_estimation_no');
    const frameLiftEl = document.getElementById('pu_frame_lifting');
    const glassLiftEl = document.getElementById('pu_glass_lifting');
    const isPlantSite = (type === 'glass_type_plant_site');
    const isInstallation = (type === 'installation');
    const isGlassReceived = (type === 'glass_received');
    const isGlassOrder = (type === 'glass_order');
    const isExpCompletion = (type === 'expected_completion');
    const isDispatch = (type === 'dispatch');
    const hideStatus = isPlantSite || isExpCompletion || isInstallation;
    const isDualDate = (type === 'final_production_size' || type === 'production_report_print' || type === 'production_report_cross_check');
    const needsDate = (type === 'final_measurement' || isDualDate || isGlassOrder || isExpCompletion || isDispatch);
    const needsQty = (type === 'final_measurement'); // glass_received uses plant/site split
    const needsPlantSiteQty = isPlantSite || isGlassReceived;
    const plantLabelEl = document.getElementById('pu_plant_qty_label');
    const siteLabelEl = document.getElementById('pu_site_qty_label');
    if (plantLabelEl) {
        plantLabelEl.innerHTML = isGlassReceived
            ? 'Plant Received Qty'
            : 'Glass Ordered Plant Qty';
    }
    if (siteLabelEl) {
        siteLabelEl.innerHTML = isGlassReceived
            ? 'Site Received Qty'
            : 'Glass Ordered Site Qty';
    }
    if (plantEl) {
        plantEl.placeholder = isGlassReceived ? 'Enter plant received quantity' : 'Enter glass ordered plant quantity';
    }
    if (siteEl) {
        siteEl.placeholder = isGlassReceived ? 'Enter site received quantity' : 'Enter glass ordered site quantity';
    }
    const plantExpEl = document.getElementById('pu_plant_exp_date');
    const siteExpEl = document.getElementById('pu_site_exp_date');
    if (plantExpEl) plantExpEl.value = isPlantSite && statusDate ? String(statusDate) : '';
    if (siteExpEl) siteExpEl.value = isPlantSite && completeDate ? String(completeDate) : '';
    const dateOnlyWrap = document.getElementById('pu_date_wrap');
    if (statusWrap) statusWrap.style.display = hideStatus ? 'none' : '';
    if (sel) sel.required = !hideStatus;
    // Outer wrap holds date + measured qty; show if either needed
    if (dateWrap) dateWrap.style.display = (needsDate || needsQty) ? '' : 'none';
    if (dateOnlyWrap) dateOnlyWrap.style.display = needsDate ? '' : 'none';
    if (qtyWrap) qtyWrap.style.display = needsQty ? '' : 'none';
    if (plantSiteWrap) plantSiteWrap.style.display = needsPlantSiteQty ? '' : 'none';
    if (glassOrderWrap) glassOrderWrap.style.display = isGlassOrder ? '' : 'none';
    if (installLiftWrap) installLiftWrap.style.display = isInstallation ? '' : 'none';
    // Only one measured_qty field should submit
    if (qtyEl) {
        if (isInstallation) {
            qtyEl.removeAttribute('name');
            qtyEl.required = false;
            qtyEl.value = '';
        } else {
            qtyEl.setAttribute('name', 'measured_qty');
            qtyEl.required = needsQty;
        }
    }
    if (installQtyEl) {
        if (isInstallation) {
            installQtyEl.setAttribute('name', 'measured_qty');
            installQtyEl.required = true;
            const stageCardPre = document.querySelector('.prod-stage-card[data-order-id="' + orderId + '"][data-planning-type="installation"]');
            const hasSaved = currentStatusId > 0
                || !!(stageCardPre && (stageCardPre.getAttribute('data-frame-lifting') || stageCardPre.getAttribute('data-glass-lifting')));
            installQtyEl.value = hasSaved ? String(Number(measuredQty || 0)) : '';
        } else {
            installQtyEl.removeAttribute('name');
            installQtyEl.required = false;
            installQtyEl.value = '';
        }
    }
    if (isInstallation) {
        const stageCard = document.querySelector('.prod-stage-card[data-order-id="' + orderId + '"][data-planning-type="installation"]');
        const frameVal = stageCard ? (stageCard.getAttribute('data-frame-lifting') || '') : '';
        const glassVal = stageCard ? (stageCard.getAttribute('data-glass-lifting') || '') : '';
        const pendSideVal = stageCard ? (stageCard.getAttribute('data-pending-side') || '') : '';
        if (frameLiftEl) {
            frameLiftEl.required = false;
            frameLiftEl.value = frameVal;
        }
        if (glassLiftEl) {
            glassLiftEl.required = false;
            glassLiftEl.value = glassVal;
        }
        syncInstallationPending();
        syncInstallPendingSide(pendSideVal === 'client' || pendSideVal === 'own' ? pendSideVal : '');
    } else {
        if (frameLiftEl) { frameLiftEl.required = false; frameLiftEl.value = ''; }
        if (glassLiftEl) { glassLiftEl.required = false; glassLiftEl.value = ''; }
        syncInstallPendingSide('');
        const pendSideWrapOff = document.getElementById('pu_pending_side_wrap');
        if (pendSideWrapOff) pendSideWrapOff.style.display = 'none';
    }
    if (vendorEl) vendorEl.required = false;
    if (estEl) {
        estEl.required = false;
        estEl.value = isGlassOrder ? String(estimationNo || '') : '';
    }
    if (isGlassOrder) fillGlassVendorSelect(Number(vendorId || 0));
    if (plantEl) {
        plantEl.required = false; // ordered + received: optional
        const hasSavedPlantSite = currentStatusId > 0
            || Number(plantQty || 0) > 0
            || Number(siteQty || 0) > 0
            || String(statusDate || '') !== ''
            || String(completeDate || '') !== '';
        plantEl.value = needsPlantSiteQty && hasSavedPlantSite
            ? String(Number(plantQty || 0))
            : (needsPlantSiteQty ? '' : '');
    }
    if (siteEl) {
        siteEl.required = false; // ordered + received: optional
        const hasSavedPlantSite2 = currentStatusId > 0
            || Number(plantQty || 0) > 0
            || Number(siteQty || 0) > 0
            || String(statusDate || '') !== ''
            || String(completeDate || '') !== '';
        siteEl.value = needsPlantSiteQty && hasSavedPlantSite2
            ? String(Number(siteQty || 0))
            : (needsPlantSiteQty ? '' : '');
    }
    // Glass received: keep ordered caps alert visible near plant/site inputs
    if (isGlassReceived && plantSiteWrap && grOrderedWrapEarly) {
        try {
            plantSiteWrap.appendChild(grOrderedWrapEarly);
            grOrderedWrapEarly.classList.remove('mt-2');
            grOrderedWrapEarly.classList.add('mt-3');
            grOrderedWrapEarly.style.display = '';
        } catch (e) {}
    }
    if (hideStatus && statuses.length) {
        sel.value = currentStatusId > 0 ? String(currentStatusId) : String(statuses[0].id);
    }
    if (dateEl) {
        dateEl.dataset.received = statusDate ? String(statusDate) : '';
        dateEl.dataset.complete = completeDate ? String(completeDate) : '';
        dateEl.required = needsDate && !isGlassOrder;
    }
    if (dateLabel && !isDualDate) {
        dateLabel.innerHTML = isDispatch
            ? 'Dispatch Date <span class="text-danger">*</span>'
            : (isExpCompletion
                ? 'Expected Completion Date <span class="text-danger">*</span>'
                : (isGlassOrder
                    ? 'Glass Order Date'
                    : 'Final Measurement Date <span class="text-danger">*</span>'));
        if (dateEl) dateEl.value = (!isPlantSite && statusDate) ? String(statusDate) : '';
    }
    if (isPlantSite) {
        // Keep loaded dates while showing/hiding wraps (qty input handlers still clear when qty→0)
        syncGlassPlantSiteExpFields({ keepHiddenValues: true });
        if (plantExpEl && !(Number(plantEl?.value || 0) > 0)) plantExpEl.value = '';
        if (siteExpEl && !(Number(siteEl?.value || 0) > 0)) siteExpEl.value = '';
    } else {
        const plantExpWrap = document.getElementById('pu_plant_exp_wrap');
        const siteExpWrap = document.getElementById('pu_site_exp_wrap');
        if (plantExpWrap) plantExpWrap.style.display = 'none';
        if (siteExpWrap) siteExpWrap.style.display = 'none';
        if (plantExpEl) { plantExpEl.required = false; plantExpEl.value = ''; }
        if (siteExpEl) { siteExpEl.required = false; siteExpEl.value = ''; }
    }
    if (qtyLabel) {
        qtyLabel.innerHTML = isGlassReceived
            ? 'Received QTY <span class="text-danger">*</span>'
            : 'Measured Window Qty <span class="text-danger">*</span>';
    }
    if (qtyEl && !isInstallation) {
        qtyEl.readOnly = false;
        qtyEl.classList.remove('bg-light');
        qtyEl.value = needsQty && (measuredQty > 0 || (isGlassReceived && currentStatusId > 0))
            ? String(Number(measuredQty || 0))
            : '';
        if (isGlassReceived && (measuredQty > 0 || currentStatusId > 0)) {
            qtyEl.value = String(Number(measuredQty || 0));
        }
    }
    if (needsQty && !isGlassReceived) syncFinalMeasurementFields();
    if (isDualDate) syncStatusWiseDateFields();
    syncInstallationPending();
    if (window.jQuery && jQuery.fn.select2) {
        const $sel = jQuery(sel);
        if ($sel.hasClass('select2-hidden-accessible')) {
            $sel.select2('destroy');
        }
        if (!hideStatus) {
            $sel.select2({
                theme: 'bootstrap-5',
                width: '100%',
                placeholder: sel.getAttribute('data-placeholder') || 'Select status',
                allowClear: false,
                dropdownParent: jQuery('#planningUpdateModal')
            });
            $sel.off('change.fmSync select2:select.fmSync select2:clear.fmSync')
                .on('change.fmSync select2:select.fmSync select2:clear.fmSync', function () {
                    syncFinalMeasurementFields();
                    syncStatusWiseDateFields();
                    syncInstallationPending();
                });
            $sel.val(sel.value || null).trigger('change');
            // Ensure Complete → full qty after Select2 settles
            setTimeout(syncFinalMeasurementFields, 0);
        }
        const $vendor = jQuery('#pu_vendor_id');
        if ($vendor.length) {
            if ($vendor.hasClass('select2-hidden-accessible')) $vendor.select2('destroy');
            if (isGlassOrder) {
                $vendor.select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    placeholder: 'Select glass vendor',
                    allowClear: false,
                    dropdownParent: jQuery('#planningUpdateModal')
                });
                $vendor.val(vendorEl.value || null).trigger('change');
            }
        }
        ['#pu_frame_lifting', '#pu_glass_lifting'].forEach(function (liftSel) {
            const $lift = jQuery(liftSel);
            if (!$lift.length) return;
            if ($lift.hasClass('select2-hidden-accessible')) $lift.select2('destroy');
            if (isInstallation) {
                $lift.select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    placeholder: $lift.attr('data-placeholder') || 'Select',
                    allowClear: false,
                    dropdownParent: jQuery('#planningUpdateModal')
                });
                $lift.val($lift.val() || null).trigger('change');
            }
        });
    }
    new bootstrap.Modal(document.getElementById('planningUpdateModal')).show();
}

function applyPlanningLiveRow(row) {
    if (!row) return;
    if (row.order_status) {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const badge = orderCard.querySelector('.prod-status-badge');
            if (badge) {
                badge.textContent = row.order_status;
                badge.className = 'prod-status-badge ' + (
                    row.order_status === 'Completed' ? 'prod-status-done'
                        : (row.order_status === 'In Production' ? 'prod-status-progress' : 'prod-status-pending')
                );
            }
            const workFilter = String(window.CURRENT_WORK_FILTER || 'All');
            const shouldHide = (row.order_status === 'Completed' && workFilter !== 'All' && workFilter !== 'Completed Work')
                || (row.order_status !== 'Completed' && workFilter === 'Completed Work');
            if (shouldHide) {
                orderCard.style.transition = 'opacity .35s ease, transform .35s ease';
                orderCard.style.opacity = '0';
                orderCard.style.transform = 'translateY(-8px)';
                setTimeout(() => orderCard.remove(), 380);
            }
        }
    }
    if (row.planning_type === 'measurement_inform') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const miSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            orderCard.setAttribute('data-measurement-inform-set', miSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-measurement-inform="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (miSet) {
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else if (btn) {
                    btn.disabled = true;
                    btn.title = 'Unlocks after Informing to take Measurements';
                }
            });
        }
    }
    if (row.planning_type === 'final_production_approval') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const isPriority = String(row.status_name || row.status || '').split('·')[0].trim().toLowerCase() === 'priority';
            orderCard.classList.toggle('is-priority', isPriority);
            const titleEl = orderCard.querySelector('.prod-order-title');
            if (titleEl) titleEl.classList.toggle('text-priority', isPriority);
            const noEl = orderCard.querySelector('.prod-order-no');
            if (noEl) {
                let badge = noEl.querySelector('[data-role="priority-badge"]');
                if (isPriority) {
                    if (!badge) {
                        badge = document.createElement('span');
                        badge.className = 'prod-priority-badge';
                        badge.setAttribute('data-role', 'priority-badge');
                        badge.textContent = 'Priority';
                        noEl.appendChild(document.createTextNode(' '));
                        noEl.appendChild(badge);
                    }
                } else if (badge) {
                    badge.remove();
                }
            }
            const fpaSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            orderCard.setAttribute('data-fpa-set', fpaSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-fpa="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (fpaSet) {
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else if (btn) {
                    btn.disabled = true;
                    btn.title = 'Unlocks after Final Production Approval is set';
                }
            });
        }
    }
    if (row.planning_type === 'final_production_size' || row.planning_type === 'production_report_print') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const dollyCard = orderCard.querySelector('.prod-stage-card[data-planning-type="final_production_size"]');
            const dishaCard = orderCard.querySelector('.prod-stage-card[data-planning-type="production_report_print"]');
            const dollySet = dollyCard && dollyCard.querySelector('[data-role="status"]') && !['not set', '—', ''].includes(String(dollyCard.querySelector('[data-role="status"]').textContent || '').trim().toLowerCase());
            const dishaSet = dishaCard && dishaCard.querySelector('[data-role="status"]') && !['not set', '—', ''].includes(String(dishaCard.querySelector('[data-role="status"]').textContent || '').trim().toLowerCase());
            // Current row may not be reflected in DOM yet — treat incoming update as set
            const incomingSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            const bothSet = (row.planning_type === 'final_production_size' ? incomingSet : dollySet)
                && (row.planning_type === 'production_report_print' ? incomingSet : dishaSet);
            orderCard.setAttribute('data-dolly-disha-set', bothSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-dolly-disha="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (bothSet) {
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else if (btn) {
                    btn.disabled = true;
                    btn.title = 'Unlocks after Final Production Size and Production Report Print';
                }
            });
        }
    }
    if (row.planning_type === 'production_report_cross_check') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const ccSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            orderCard.setAttribute('data-cross-check-set', ccSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-cross-check="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (ccSet) {
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else if (btn) {
                    btn.disabled = true;
                    btn.title = 'Unlocks after Production Report Cross check';
                }
            });
        }
    }
    if (row.planning_type === 'dispatch') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const dispSet = String(row.status || '').trim() !== ''
                && String(row.status || '').trim().toLowerCase() !== 'not set'
                && !!(row.status_date || row.status_date_disp);
            orderCard.setAttribute('data-dispatch-set', dispSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-dispatch="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (dispSet) {
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else if (btn) {
                    btn.disabled = true;
                    btn.title = 'Unlocks after Dispatch is set';
                }
            });
            // Whole project + title color follow Dispatch status (Priority keeps red title)
            const titleEl = orderCard.querySelector('.prod-order-title, [data-role="order-title"]');
            const raw = String(row.status_name || row.status || '').split('·')[0].trim().toLowerCase();
            orderCard.classList.remove('is-dispatch-done', 'is-dispatch-ready', 'is-dispatch-partial');
            if (raw === 'dispatch done') orderCard.classList.add('is-dispatch-done');
            else if (raw === 'ready for dispatch') orderCard.classList.add('is-dispatch-ready');
            else if (raw === 'partial dispatch') orderCard.classList.add('is-dispatch-partial');
            if (titleEl && !orderCard.classList.contains('is-priority')) {
                titleEl.classList.remove('text-dispatch-done', 'text-dispatch-ready', 'text-dispatch-partial', 'text-priority');
                if (raw === 'dispatch done') titleEl.classList.add('text-dispatch-done');
                else if (raw === 'ready for dispatch') titleEl.classList.add('text-dispatch-ready');
                else if (raw === 'partial dispatch') titleEl.classList.add('text-dispatch-partial');
            }
            // Admin Early/Late/Due badge vs planned Dispatch date
            if (IS_ADMIN_VIEW) {
                const planned = row.planned_dispatch_date || orderCard.getAttribute('data-planned-dispatch') || '';
                const actual = row.status_date || '';
                if (row.dispatch_timing && row.dispatch_timing.label) {
                    const badge = orderCard.querySelector('[data-role="dispatch-timing"]');
                    if (badge) {
                        orderCard.setAttribute('data-planned-dispatch', planned || '');
                        orderCard.setAttribute('data-actual-dispatch', actual || '');
                        badge.className = 'prod-dispatch-timing is-' + (row.dispatch_timing.tone || 'due');
                        badge.textContent = row.dispatch_timing.label;
                        badge.hidden = false;
                    }
                } else {
                    applyDispatchTimingBadge(orderCard, planned, actual);
                }
            }
        }
    }
    const card = document.querySelector('.prod-stage-card[data-order-id="' + row.order_id + '"][data-planning-type="' + row.planning_type + '"]');
    if (!card) return;

    const statusEl = card.querySelector('[data-role="status"]');
    const statusTxt = row.status || 'Not set';
    const isEntered = statusTxt !== 'Not set' && statusTxt !== '—';
    if (statusEl) {
        statusEl.textContent = statusTxt;
        statusEl.classList.toggle('is-set', isEntered);
    }
    card.classList.toggle('is-entered', isEntered);
    card.classList.toggle('is-pending', !isEntered);
    // Collapsed-row checklist: sync entered / not-entered for key stages
    const headCheckTypes = ['measurement_inform', 'final_production_approval', 'production_report_cross_check', 'material_coating', 'glass_order', 'expected_completion', 'installation'];
    if (headCheckTypes.includes(row.planning_type)) {
        const orderCardForCheck = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        const checkLbl = orderCardForCheck
            ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="' + row.planning_type + '"]')
            : null;
        if (checkLbl) {
            const cb = checkLbl.querySelector('input[type="checkbox"]');
            const baseTitle = checkLbl.querySelector('span') ? checkLbl.querySelector('span').textContent : row.planning_type;
            let on = !!isEntered;
            let blink = false;
            if (row.planning_type === 'installation') {
                const pendNum = row.pending_qty != null ? Number(row.pending_qty) : null;
                blink = IS_ADMIN_VIEW && on && pendNum !== null && pendNum > 0;
                on = on && !blink;
                const spanEl = checkLbl.querySelector('span');
                if (blink) {
                    const sideTxt = row.pending_side === 'client' ? 'Client side' : (row.pending_side === 'own' ? 'Own side' : 'Pending');
                    checkLbl.title = 'Installation — ' + sideTxt + ' pending';
                    if (spanEl) spanEl.textContent = 'Installation · ' + sideTxt;
                } else {
                    checkLbl.title = baseTitle + (on ? ' — Entered' : ' — Not entered');
                    if (spanEl) spanEl.textContent = 'Installation';
                }
            } else {
                checkLbl.title = baseTitle + (on ? ' — Entered' : ' — Not entered');
            }
            if (cb) cb.checked = !!(on || blink);
            checkLbl.classList.toggle('is-on', !!on);
            checkLbl.classList.toggle('is-off', !on && !blink);
            checkLbl.classList.toggle('is-pending-blink', !!blink);
        }
    }
    if (row.planning_type === 'production_report_cross_check') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const ccSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            orderCard.setAttribute('data-cross-check-set', ccSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-cross-check="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (ccSet) {
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else if (btn) {
                    btn.disabled = true;
                    btn.title = 'Unlocks after Production Report Cross check';
                }
            });
        }
    }
    if (row.planning_type === 'dispatch') {
        card.classList.remove('dispatch-tone-done', 'dispatch-tone-ready', 'dispatch-tone-partial');
        const raw = String(row.status_name || statusTxt || '').split('·')[0].trim().toLowerCase();
        if (raw === 'dispatch done') card.classList.add('dispatch-tone-done');
        else if (raw === 'ready for dispatch') card.classList.add('dispatch-tone-ready');
        else if (raw === 'partial dispatch') card.classList.add('dispatch-tone-partial');
    }
    const myBadge = card.querySelector('[data-role="my-badge"]');
    if (myBadge) {
        myBadge.textContent = isEntered ? 'Entry Done' : 'Need entry';
        myBadge.classList.toggle('is-need-entry', !isEntered);
        myBadge.classList.toggle('is-done-entry', isEntered);
    }
    if (IS_ADMIN_VIEW) {
        card.classList.add('is-admin-view');
        let flag = card.querySelector('[data-role="entered-flag"]');
        const btns = card.querySelector('.prod-stage-btns');
        if (isEntered) {
            if (!flag && btns) {
                flag = document.createElement('span');
                flag.className = 'prod-entered-flag';
                flag.setAttribute('data-role', 'entered-flag');
                flag.title = 'Entry done';
                flag.innerHTML = '<i class="bi bi-check2-circle"></i>';
                btns.insertBefore(flag, btns.firstChild);
            }
        } else if (flag) {
            flag.remove();
        }
    }

    const extraEl = card.querySelector('[data-role="extra"]');
    if (extraEl && (row.planning_type === 'final_measurement' || row.planning_type === 'final_production_size' || row.planning_type === 'production_report_print' || row.planning_type === 'production_report_cross_check' || row.planning_type === 'glass_type_plant_site' || row.planning_type === 'installation' || row.planning_type === 'glass_received' || row.planning_type === 'expected_completion' || row.planning_type === 'dispatch' || row.planning_type === 'glass_order')) {
        const qty = row.measured_qty;
        const dt = row.status_date_disp || row.status_date || '';
        const cdt = row.complete_date_disp || row.complete_date || '';
        const fmt = (v) => /^\d{4}-\d{2}-\d{2}$/.test(String(v))
            ? new Date(String(v) + 'T00:00:00').toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' })
            : String(v);
        let parts = [];
        if (row.planning_type === 'glass_type_plant_site') {
            if (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') {
                parts.push('Plant: <strong data-role="plant-qty">' + escHtml(row.plant_qty) + '</strong>');
            }
            if (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') {
                parts.push('Site: <strong data-role="site-qty">' + escHtml(row.site_qty) + '</strong>');
            }
            if (dt) parts.push('Plant Exp: <strong data-role="plant-exp-date">' + escHtml(fmt(dt)) + '</strong>');
            if (cdt) parts.push('Site Exp: <strong data-role="site-exp-date">' + escHtml(fmt(cdt)) + '</strong>');
        } else if (row.planning_type === 'installation') {
            if (row.frame_lifting) card.setAttribute('data-frame-lifting', String(row.frame_lifting));
            if (row.glass_lifting) card.setAttribute('data-glass-lifting', String(row.glass_lifting));
            if (row.pending_side) card.setAttribute('data-pending-side', String(row.pending_side));
            else card.removeAttribute('data-pending-side');
            const orderCard = card.closest('.prod-order-card');
            const wq = Number(row.window_qty != null ? row.window_qty : (orderCard ? orderCard.getAttribute('data-window-qty') : 0) || 0);
            const frameTxt = row.frame_lifting ? escHtml(row.frame_lifting) : '—';
            const glassTxt = row.glass_lifting ? escHtml(row.glass_lifting) : '—';
            const qtyTxt = (qty !== null && qty !== undefined && qty !== '') ? escHtml(qty) : '—';
            const pendNum = (qty !== null && qty !== undefined && qty !== '')
                ? (row.pending_qty != null ? Number(row.pending_qty) : Math.max(0, wq - Number(qty)))
                : null;
            const showPend = pendNum !== null && pendNum > 0;
            const pendSideLbl = row.pending_side === 'client' ? 'Client side' : (row.pending_side === 'own' ? 'Own side' : '');
            const pendLblTxt = 'Pending' + (showPend && pendSideLbl ? (' (' + pendSideLbl + ')') : '');
            extraEl.style.display = '';
            let installBody = '';
            if (showPend) {
                installBody = '<tr><td>Frame Lifting</td><td data-role="frame-lifting">' + frameTxt + '</td>'
                    + '<td class="prod-install-qty-lbl">Completed</td><td class="prod-install-qty-val" data-role="qty">' + qtyTxt + '</td></tr>'
                    + '<tr><td>Glass Lifting</td><td data-role="glass-lifting">' + glassTxt + '</td>'
                    + '<td class="prod-install-qty-lbl" data-role="pending-lbl">' + escHtml(pendLblTxt) + '</td><td class="prod-install-qty-val" data-role="pending-qty">' + escHtml(pendNum) + '</td></tr>';
            } else {
                installBody = '<tr><td>Frame Lifting</td><td data-role="frame-lifting">' + frameTxt + '</td>'
                    + '<td rowspan="2" class="prod-install-qty-lbl">Completed</td><td rowspan="2" class="prod-install-qty-val" data-role="qty">' + qtyTxt + '</td></tr>'
                    + '<tr><td>Glass Lifting</td><td data-role="glass-lifting">' + glassTxt + '</td></tr>';
            }
            extraEl.innerHTML = '<table class="prod-install-grid no-datatable" data-role="install-grid" data-no-datatable="1">'
                + '<thead><tr><th colspan="2">Material Lifting</th><th colspan="2">Installation Status</th></tr></thead>'
                + '<tbody>' + installBody + '</tbody></table>';
            parts = null;
            if (statusEl && (row.frame_lifting || row.glass_lifting || (qty !== null && qty !== undefined && qty !== ''))) {
                statusEl.textContent = 'Entered';
                statusEl.classList.add('is-set');
            }
        } else if (row.planning_type === 'glass_received') {
            const grP = (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') ? Number(row.plant_qty) : null;
            const grS = (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') ? Number(row.site_qty) : null;
            if (grP !== null || grS !== null) {
                parts.push('Plant: <strong data-role="plant-qty">' + escHtml(grP || 0) + '</strong>');
                parts.push('Site: <strong data-role="site-qty">' + escHtml(grS || 0) + '</strong>');
                const tot = (grP || 0) + (grS || 0);
                parts.push('Total: <strong data-role="qty">' + escHtml(tot) + '</strong>');
            } else if (qty !== null && qty !== undefined && qty !== '') {
                parts.push('QTY: <strong data-role="qty">' + escHtml(qty) + '</strong>');
            }
        } else if (row.planning_type === 'expected_completion' && dt) {
            parts.push('Expected: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
        } else if (row.planning_type === 'dispatch' && dt) {
            parts.push('Date: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
        } else if (row.planning_type === 'glass_order') {
            if (dt) parts.push('Date: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
            if (row.vendor_name) parts.push('Vendor: <strong data-role="vendor">' + escHtml(row.vendor_name) + '</strong>');
            if (row.estimation_no) parts.push('Est: <strong data-role="estimation">' + escHtml(row.estimation_no) + '</strong>');
        } else if (row.planning_type === 'final_measurement' && qty !== null && qty !== undefined && qty !== '') {
            parts.push('Measured: <strong data-role="qty">' + escHtml(qty) + '</strong>');
            const sn = String(row.status_name || statusTxt || '').split('·')[0].trim().toLowerCase();
            if (sn === 'partial') {
                const orderCard = card.closest('.prod-order-card');
                const wq = Number(row.window_qty != null ? row.window_qty : (orderCard?.getAttribute('data-window-qty') || 0));
                const pending = row.pending_qty != null ? Number(row.pending_qty) : Math.max(0, wq - Number(qty));
                parts.push('Pending: <strong data-role="pending-qty" class="text-danger">' + escHtml(pending) + '</strong>');
            }
        }
        if (row.planning_type === 'final_measurement' && dt) {
            parts.push('Date: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
        } else if (row.planning_type !== 'final_measurement' && row.planning_type !== 'glass_type_plant_site' && row.planning_type !== 'installation' && row.planning_type !== 'glass_received' && row.planning_type !== 'expected_completion' && row.planning_type !== 'dispatch' && row.planning_type !== 'glass_order') {
            if (dt) parts.push('Received: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
            if (cdt) parts.push('Complete: <strong data-role="complete-date">' + escHtml(fmt(cdt)) + '</strong>');
        }
        if (parts && parts.length) {
            extraEl.style.display = '';
            extraEl.innerHTML = parts.join(' · ');
        }
    }

    const editBtn = card.querySelector('.prod-stage-icon');
    if (editBtn) {
        const orderCard = card.closest('.prod-order-card');
        const projectNo = orderCard?.querySelector?.('.prod-order-no')?.textContent?.trim() || '';
        const mq = Number(row.measured_qty || 0);
        const sd = String(row.status_date || '');
        const cd = String(row.complete_date || '');
        const pq = Number(row.plant_qty || 0);
        const sq = Number(row.site_qty || 0);
        const vid = Number(row.vendor_id || 0);
        const est = String(row.estimation_no || '').replace(/'/g, "\\'");
        const wq = orderCard ? Number(orderCard.getAttribute('data-window-qty') || 0) : 0;
        const needsMi = card.getAttribute('data-needs-measurement-inform') === '1';
        const needsFpa = card.getAttribute('data-needs-fpa') === '1';
        const needsDd = card.getAttribute('data-needs-dolly-disha') === '1';
        const needsCc = card.getAttribute('data-needs-cross-check') === '1';
        const needsDisp = card.getAttribute('data-needs-dispatch') === '1';
        const miOk = !needsMi || (orderCard && orderCard.getAttribute('data-measurement-inform-set') === '1');
        const fpaOk = !needsFpa || (orderCard && orderCard.getAttribute('data-fpa-set') === '1');
        const ddOk = !needsDd || (orderCard && orderCard.getAttribute('data-dolly-disha-set') === '1');
        const ccOk = !needsCc || (orderCard && orderCard.getAttribute('data-cross-check-set') === '1');
        const dispOk = !needsDisp || (orderCard && orderCard.getAttribute('data-dispatch-set') === '1');
        const unlocked = miOk && fpaOk && ddOk && ccOk && dispOk;
        editBtn.disabled = !unlocked;
        editBtn.title = unlocked
            ? 'Update'
            : (needsDisp
                ? 'Unlocks after Dispatch is set'
                : (needsCc
                    ? 'Unlocks after Production Report Cross check'
                    : (needsDd
                        ? 'Unlocks after Final Production Size and Production Report Print'
                        : (needsFpa
                            ? 'Unlocks after Final Production Approval'
                            : 'Unlocks after Informing to take Measurements'))));
        editBtn.setAttribute('onclick',
            (unlocked ? '' : 'return false;') + "openPlanningUpdate(" + Number(row.order_id) + ", '" + String(projectNo).replace(/'/g, "\\'") + "', '" + String(row.planning_type).replace(/'/g, "\\'") + "', " + Number(row.status_id || 0) + ", " + mq + ", '" + sd.replace(/'/g, "\\'") + "', " + wq + ", '" + cd.replace(/'/g, "\\'") + "', " + pq + ", " + sq + ", " + vid + ", '" + est + "')"
        );
    }

    if (card.getAttribute('data-show-meta') === '1') {
        const byEl = card.querySelector('[data-role="by"]');
        if (byEl) {
            if (row.by) {
                byEl.style.display = '';
                if (IS_ADMIN_VIEW) {
                    byEl.classList.add('is-admin-entry');
                    byEl.innerHTML = '<span class="prod-entry-chip"><i class="bi bi-person-fill"></i> ' + escHtml(row.by) + '</span>'
                        + (row.at ? ('<span class="prod-entry-at">' + escHtml(row.at) + '</span>') : '');
                } else {
                    byEl.innerHTML = 'Latest: <strong>' + escHtml(row.by) + '</strong>' + (row.at ? (' · ' + escHtml(row.at)) : '');
                }
            } else {
                byEl.style.display = 'none';
                byEl.innerHTML = '';
            }
        }
        // Only rewrite history when payload includes it (avoid wiping on light polls)
        if (Object.prototype.hasOwnProperty.call(row, 'history')) {
            const histEmpty = card.querySelector('[data-role="history-empty"]');
            const histList = card.querySelector('[data-role="history-list"]');
            const hist = Array.isArray(row.history) ? row.history : [];
            if (histList && histEmpty) {
                if (!hist.length) {
                    histEmpty.style.display = '';
                    histList.style.display = 'none';
                    histList.innerHTML = '';
                } else {
                    histEmpty.style.display = 'none';
                    histList.style.display = '';
                    histList.innerHTML = hist.map(h => `
                        <li>
                            <div class="prod-hist-change"><span>${escHtml(h.from || '—')}</span> → <strong>${escHtml(h.to || '—')}</strong></div>
                            <div class="prod-hist-meta">${escHtml(h.by || '—')} · ${escHtml(h.at || '—')}</div>
                        </li>
                    `).join('');
                }
            }
        }
    }
}

async function refreshPlanningLive(forceHistory) {
    try {
        planningLiveTick += 1;
        const ids = getVisibleOrderIds();
        if (!ids.length) return;
        const withHistory = forceHistory || (planningLiveTick % 3 === 0) ? '1' : '0';
        const url = PLANNING_LIVE_URL + '&order_ids=' + encodeURIComponent(ids.join(',')) + '&with_history=' + withHistory;
        const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
        const data = await res.json();
        if (!data || !data.ok || !Array.isArray(data.rows)) return;
        data.rows.forEach(applyPlanningLiveRow);
    } catch (e) {}
}

(function () {
    const statusSel = document.getElementById('pu_status_id');
    if (statusSel) {
        statusSel.addEventListener('change', function () {
            syncFinalMeasurementFields();
            syncStatusWiseDateFields();
            syncInstallationPending();
        });
        if (window.jQuery) {
            jQuery(statusSel).on('select2:select select2:clear change', function () {
                syncFinalMeasurementFields();
                syncStatusWiseDateFields();
                syncInstallationPending();
            });
        }
    }
    const qtyInput = document.getElementById('pu_measured_qty');
    if (qtyInput) {
        qtyInput.addEventListener('input', function () {
            syncFinalMeasurementStatusFromQty();
            syncInstallationPending();
        });
        qtyInput.addEventListener('change', function () {
            syncFinalMeasurementStatusFromQty();
            syncInstallationPending();
        });
    }

    const pendClientEl = document.getElementById('pu_pending_client');
    const pendOwnEl = document.getElementById('pu_pending_own');
    if (pendClientEl) {
        pendClientEl.addEventListener('change', function () {
            if (pendClientEl.checked) syncInstallPendingSide('client');
            else if (!pendOwnEl?.checked) syncInstallPendingSide('');
        });
    }
    if (pendOwnEl) {
        pendOwnEl.addEventListener('change', function () {
            if (pendOwnEl.checked) syncInstallPendingSide('own');
            else if (!pendClientEl?.checked) syncInstallPendingSide('');
        });
    }

    const form = document.querySelector('#planningUpdateModal form');
    if (form) {
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            if (!validateFinalMeasurementPartialQty()) return;
            const planType = document.getElementById('pu_planning_type')?.value || '';
            if (planType === 'installation') {
                syncInstallationPending();
                const pendQty = Number(document.getElementById('pu_install_pending_qty')?.value || 0);
                const pendSide = document.getElementById('pu_pending_side')?.value || '';
                if (pendQty > 0 && pendSide !== 'client' && pendSide !== 'own') {
                    if (typeof showToast === 'function') showToast('Please select Client side pending or Own side pending.', 'error', 3000);
                    else alert('Please select Client side pending or Own side pending.');
                    return;
                }
            }
            const fd = new FormData(form);
            fd.set('ajax', '1');
            const btn = form.querySelector('button[type="submit"]');
            if (btn) btn.disabled = true;
            try {
                const res = await fetch(window.location.href, {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await res.json();
                if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Update failed');
                applyPlanningLiveRow(data);
                const modalEl = document.getElementById('planningUpdateModal');
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                if (typeof showToast === 'function') showToast(data.msg || 'Updated', 'success', 2500);
                refreshPlanningLive(true);
                if (typeof window._syncPendingEntryNotif === 'function') window._syncPendingEntryNotif();
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message || 'Update failed', 'error', 3000);
                else alert(err.message || 'Update failed.');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    // Pending entry → bell notification (no popup)
    if (!IS_ADMIN_VIEW) {
        window._syncPendingEntryNotif = function () {
            if (typeof window.refreshTopbarNotifications === 'function') {
                window.refreshTopbarNotifications(true);
            }
        };
        setTimeout(() => window._syncPendingEntryNotif(), 900);
    }

    refreshPlanningLive(true);
    setInterval(() => refreshPlanningLive(false), 8000);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') refreshPlanningLive(true);
    });
})();
</script>

<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
