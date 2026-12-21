<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Planning Status Masters';
$activeNav = 'planning_statuses';

requireAuth();

// Save card color early (before heavy seeds) → flash toast
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_card_color') {
    $typeKey = trim((string) ($_POST['type'] ?? ''));
    $cardColor = trim((string) ($_POST['card_color'] ?? ''));
    $ok = false;
    $msg = 'Save failed.';
    try {
        if (!can('planning_statuses', 'edit')) {
            throw new RuntimeException('No permission to edit.');
        }
        if ($typeKey === '') {
            throw new RuntimeException('Invalid master type.');
        }
        if ($cardColor === '' || !preg_match('/^#[0-9A-Fa-f]{6}$/', $cardColor)) {
            $cardColor = '#e2e8f0';
        }
        try {
            $pdo->query('SELECT card_color FROM planning_master_types LIMIT 1');
        } catch (Throwable $e) {
            $pdo->exec('ALTER TABLE planning_master_types ADD COLUMN card_color VARCHAR(20) DEFAULT NULL');
        }
        $chk = $pdo->prepare('SELECT id FROM planning_master_types WHERE type_key = ? LIMIT 1');
        $chk->execute([$typeKey]);
        if (!(int) $chk->fetchColumn()) {
            throw new RuntimeException('Master type not found.');
        }
        $pdo->prepare('UPDATE planning_master_types SET card_color = ? WHERE type_key = ?')
            ->execute([$cardColor, $typeKey]);
        $ok = true;
        $msg = 'Card color saved.';
    } catch (Throwable $e) {
        $ok = false;
        $msg = $e->getMessage() !== '' ? $e->getMessage() : 'Save failed.';
    }
    setFlash($ok ? 'success' : 'danger', $msg);
    redirect('pages/planning_statuses.php?type=' . urlencode($typeKey !== '' ? $typeKey : ''));
}

$defaultTypes = [
    ['raw_material', 'Raw Material Planning', 1],
    ['hardware', 'Hardware Planning', 2],
    ['measurement_inform', 'Informing to take Measurements', 3],
    ['final_measurement', 'Final Measurement Status & Dt.', 4],
    ['final_production_approval', 'Final Production Approval', 5],
    ['final_production_size', 'Final Production Size', 6],
    ['production_report_print', 'Production Report Print', 7],
    ['production_report_cross_check', 'Production Report Cross check', 8],
    ['production_planning_report', 'Production Planning as per Report', 9],
    ['plited_integrated_order', 'Plited & Integrated Order Status', 10],
    ['material_coating', 'Material Coating', 11],
    ['hardware_status', 'Hardware Status', 12],
    ['glass_order_intimation', 'Glass Order Intimation status', 13],
    ['glass_type_plant_site', 'Glass Type / Ordered Qty / Exp. Delivery', 14],
    ['glass_order', 'Glass Order Status', 15],
    ['glass_received', 'Glass received Status', 16],
    ['fabrication', 'Fabrication', 17],
    ['expected_completion', 'Expected Completion Date', 18],
    ['quality_check', 'Quality Check', 19],
    ['packing', 'Packing', 20],
    ['dispatch', 'Dispatch Status & Date', 21],
    ['installation', 'Installation / Frame & Glass Lifting', 22],
];

$defaultStatuses = [
    'raw_material' => ['IN STOCK', 'NEED TO ORDER', 'ORDER DONE'],
    'hardware' => ['IN STOCK', 'NEED TO ORDER', 'ORDER DONE'],
    'measurement_inform' => ['Take measurement', 'Hold', 'Measurement Done'],
    'final_measurement' => ['Partial', 'Complete'],
    'final_production_approval' => ['Go ahead', 'Hold', 'Priority'],
    'final_production_size' => ['Received', 'Complete'],
    'production_report_print' => ['Received', 'Complete'],
    'production_report_cross_check' => ['Received', 'Complete'],
    'production_planning_report' => ['Taken in Process', 'Received'],
    'plited_integrated_order' => ['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'],
    'material_coating' => ['Sent for coating', 'Material sorting', 'Received'],
    'hardware_status' => ['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'],
    'glass_order_intimation' => ['Please Order', 'Hold', 'NA', 'Customer Scope'],
    'glass_type_plant_site' => ['Entered'],
    'glass_order' => ['Hold due to rate', 'Hold by Marshal', 'Hold by Sir', 'Order Done', 'NA', 'Customer Scope'],
    'glass_received' => ['Partial Receive', 'Receive'],
    'fabrication' => ['In Process', 'Pending', 'Done'],
    'expected_completion' => ['Entered'],
    'quality_check' => ['In process', 'Done'],
    'packing' => ['In process', 'Done'],
    'dispatch' => ['Dispatch Done', 'Ready for Dispatch', 'Partial Dispatch'],
    'installation' => ['Entered'],
];

try {
    $permSeed = [
        ['planning_statuses', 'view', 'View Planning Status Masters'],
        ['planning_statuses', 'add', 'Add Planning Status'],
        ['planning_statuses', 'edit', 'Edit Planning Status'],
        ['planning_statuses', 'delete', 'Delete Planning Status'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) {
        $ins->execute($p);
    }

    $permIds = $pdo->query("SELECT id FROM permissions WHERE module = 'planning_statuses'")->fetchAll(PDO::FETCH_COLUMN);
    $roleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin','admin')")->fetchAll(PDO::FETCH_COLUMN);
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

requirePermission('planning_statuses', 'view');
$canAdd = can('planning_statuses', 'add');
$canEdit = can('planning_statuses', 'edit');
$canDelete = can('planning_statuses', 'delete');

$pdo->exec("
CREATE TABLE IF NOT EXISTS `planning_master_types` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `type_key` varchar(50) NOT NULL,
    `type_name` varchar(150) NOT NULL,
    `display_order` int(11) NOT NULL DEFAULT 1,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `type_key` (`type_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS `planning_status_masters` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `type` varchar(50) NOT NULL,
    `status_name` varchar(120) NOT NULL,
    `display_order` int(11) NOT NULL DEFAULT 1,
    `color1` varchar(20) DEFAULT '#3b82f6',
    `color2` varchar(20) DEFAULT '#1d4ed8',
    `text_color` varchar(20) DEFAULT '#ffffff',
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `type_status` (`type`,`status_name`),
    KEY `idx_type_active` (`type`,`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
foreach ([
    'color1'     => "ALTER TABLE `planning_status_masters` ADD COLUMN `color1` varchar(20) DEFAULT '#3b82f6' AFTER `display_order`",
    'color2'     => "ALTER TABLE `planning_status_masters` ADD COLUMN `color2` varchar(20) DEFAULT '#1d4ed8' AFTER `color1`",
    'text_color' => "ALTER TABLE `planning_status_masters` ADD COLUMN `text_color` varchar(20) DEFAULT '#ffffff' AFTER `color2`",
] as $col => $ddl) {
    try { $pdo->query("SELECT `$col` FROM `planning_status_masters` LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec($ddl); } catch (Throwable $e2) {} }
}
// Production stage card colors (same as previous static $planAccent)
foreach ([
    'card_color'  => "ALTER TABLE `planning_master_types` ADD COLUMN `card_color` varchar(20) DEFAULT NULL AFTER `display_order`",
    'card_accent' => "ALTER TABLE `planning_master_types` ADD COLUMN `card_accent` varchar(20) DEFAULT NULL AFTER `card_color`",
] as $col => $ddl) {
    try {
        $pdo->query("SELECT `$col` FROM `planning_master_types` LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->exec($ddl);
        } catch (Throwable $e2) {
        }
    }
}
$defaultStageCardColors = [
    'raw_material' => ['#fecdd3', '#e11d48'],
    'hardware' => ['#fdba74', '#c2410c'],
    'measurement_inform' => ['#93c5fd', '#1d4ed8'],
    'final_measurement' => ['#86efac', '#15803d'],
    'final_production_approval' => ['#fdba74', '#c2410c'],
    'final_production_size' => ['#f9a8d4', '#be185d'],
    'production_report_print' => ['#c4b5fd', '#6d28d9'],
    'production_report_cross_check' => ['#67e8f9', '#0e7490'],
    'production_planning_report' => ['#fdba74', '#c2410c'],
    'plited_integrated_order' => ['#fed7aa', '#ea580c'],
    'material_coating' => ['#fde68a', '#b45309'],
    'hardware_status' => ['#fdba74', '#c2410c'],
    'glass_order_intimation' => ['#a5f3fc', '#0891b2'],
    'glass_type_plant_site' => ['#bfdbfe', '#1d4ed8'],
    'glass_order' => ['#fdba74', '#ea580c'],
    'glass_received' => ['#86efac', '#15803d'],
    'fabrication' => ['#fdba74', '#c2410c'],
    'expected_completion' => ['#c4b5fd', '#6d28d9'],
    'quality_check' => ['#93c5fd', '#1d4ed8'],
    'packing' => ['#fde68a', '#b45309'],
    'dispatch' => ['#86efac', '#15803d'],
    'installation' => ['#86efac', '#15803d'],
];
if (empty($_SESSION['_plan_card_color_seeded'])) {
    try {
        $stSeed = $pdo->query("SELECT id, type_key, card_color, card_accent FROM planning_master_types WHERE card_color IS NULL OR card_accent IS NULL OR TRIM(card_color) = '' OR TRIM(card_accent) = ''");
        $updSeed = $pdo->prepare("UPDATE planning_master_types SET card_color = ?, card_accent = ? WHERE id = ?");
        foreach ($stSeed->fetchAll(PDO::FETCH_ASSOC) ?: [] as $sr) {
            $pair = $defaultStageCardColors[(string) ($sr['type_key'] ?? '')] ?? ['#e2e8f0', '#64748b'];
            $c = trim((string) ($sr['card_color'] ?? ''));
            $a = trim((string) ($sr['card_accent'] ?? ''));
            $updSeed->execute([
                $c !== '' ? $c : $pair[0],
                $a !== '' ? $a : $pair[1],
                (int) $sr['id'],
            ]);
        }
    } catch (Throwable $e) {
    }
    $_SESSION['_plan_card_color_seeded'] = 1;
}
$planningColorPalette = [
    ['#1d4ed8', '#1e3a8a'],
    ['#059669', '#064e3b'],
    ['#d97706', '#92400e'],
    ['#dc2626', '#7f1d1d'],
    ['#7c3aed', '#5b21b6'],
    ['#0891b2', '#155e75'],
    ['#db2777', '#831843'],
    ['#ea580c', '#9a3412'],
    ['#4f46e5', '#312e81'],
    ['#0d9488', '#134e4a'],
    ['#e11d48', '#881337'],
    ['#65a30d', '#365314'],
];

// Heavy seed / sync — once per session (was running on every Save Card Color)
if (empty($_SESSION['_plan_statuses_seeded_v3'])) {
    // Seed default master types (INSERT IGNORE keeps new stages like Jay's in sync)
    $typeIns = $pdo->prepare("INSERT IGNORE INTO planning_master_types (type_key, type_name, display_order, is_active) VALUES (?, ?, ?, 1)");
    $typeUpd = $pdo->prepare("UPDATE planning_master_types SET type_name = ?, display_order = ? WHERE type_key = ?");
    foreach ($defaultTypes as $t) {
        $typeIns->execute($t);
        $typeUpd->execute([$t[1], $t[2], $t[0]]);
    }

    // Seed default statuses for known types if empty (also ensure Received/Complete split)
    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM planning_status_masters WHERE type = ?");
    $seedIns = $pdo->prepare("INSERT IGNORE INTO planning_status_masters (type, status_name, display_order, is_active) VALUES (?, ?, ?, 1)");
    foreach ($defaultStatuses as $type => $names) {
        $cntStmt->execute([$type]);
        if ((int) $cntStmt->fetchColumn() === 0) {
            $order = 1;
            foreach ($names as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif (in_array($type, ['final_production_size', 'production_report_print', 'production_report_cross_check'], true)) {
            // Only Received + Complete (remove legacy "Received Complete" etc.)
            $pdo->prepare("DELETE FROM planning_status_masters WHERE type = ? AND status_name NOT IN ('Received', 'Complete')")
                ->execute([$type]);
            $seedIns->execute([$type, 'Received', 1]);
            $seedIns->execute([$type, 'Complete', 2]);
            $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 1 WHERE type = ? AND status_name = 'Received'")
                ->execute([$type]);
            $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 2 WHERE type = ? AND status_name = 'Complete'")
                ->execute([$type]);
        } elseif ($type === 'production_planning_report') {
            $seedIns->execute([$type, 'Taken in Process', 1]);
            $seedIns->execute([$type, 'Received', 2]);
        } elseif ($type === 'plited_integrated_order') {
            $order = 1;
            foreach (['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'] as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif ($type === 'material_coating') {
            $order = 1;
            foreach (['Sent for coating', 'Material sorting', 'Received'] as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif ($type === 'hardware_status') {
            $order = 1;
            foreach (['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'] as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif ($type === 'glass_order_intimation') {
            $order = 1;
            foreach (['Please Order', 'Hold', 'NA', 'Customer Scope'] as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif ($type === 'glass_type_plant_site') {
            $seedIns->execute([$type, 'Entered', 1]);
        } elseif ($type === 'glass_order') {
            $order = 1;
            foreach (['Hold due to rate', 'Hold by Marshal', 'Hold by Sir', 'Order Done', 'NA', 'Customer Scope'] as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif ($type === 'glass_received') {
            // Only Partial Receive + Receive
            $pdo->prepare("DELETE FROM planning_status_masters WHERE type = ? AND status_name NOT IN ('Partial Receive', 'Receive')")
                ->execute([$type]);
            $seedIns->execute([$type, 'Partial Receive', 1]);
            $seedIns->execute([$type, 'Receive', 2]);
            $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 1 WHERE type = ? AND status_name = 'Partial Receive'")
                ->execute([$type]);
            $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 2 WHERE type = ? AND status_name = 'Receive'")
                ->execute([$type]);
        } elseif ($type === 'fabrication') {
            $order = 1;
            foreach (['In Process', 'Pending', 'Done'] as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif ($type === 'expected_completion') {
            $seedIns->execute([$type, 'Entered', 1]);
        } elseif ($type === 'quality_check') {
            $seedIns->execute([$type, 'In process', 1]);
            $seedIns->execute([$type, 'Done', 2]);
        } elseif ($type === 'packing') {
            $seedIns->execute([$type, 'In process', 1]);
            $seedIns->execute([$type, 'Done', 2]);
        } elseif ($type === 'dispatch') {
            $order = 1;
            foreach (['Dispatch Done', 'Ready for Dispatch', 'Partial Dispatch'] as $name) {
                $seedIns->execute([$type, $name, $order++]);
            }
        } elseif ($type === 'installation') {
            $seedIns->execute([$type, 'Entered', 1]);
        }
    }

    // Keep status display_order number-wise (per type) on existing rows
    $statusOrdUpd = $pdo->prepare(
        "UPDATE planning_status_masters SET display_order = ? WHERE type = ? AND status_name = ?"
    );
    foreach ($defaultStatuses as $type => $names) {
        $ord = 1;
        foreach ($names as $name) {
            $statusOrdUpd->execute([$ord++, $type, $name]);
        }
    }

    // Assign distinct palette colors to any master whose statuses still all have default/empty colors
    try {
        $allPsm = $pdo->query("SELECT id, type, color1, color2 FROM planning_status_masters ORDER BY type, display_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $byTypePsm = [];
        foreach ($allPsm as $psmRow) {
            $byTypePsm[$psmRow['type']][] = $psmRow;
        }
        $updColor = $pdo->prepare("UPDATE planning_status_masters SET color1 = ?, color2 = ?, text_color = '#ffffff' WHERE id = ?");
        foreach ($byTypePsm as $tKey => $tRows) {
            $allDefault = true;
            foreach ($tRows as $tr) {
                $c1 = strtolower((string) ($tr['color1'] ?? ''));
                $c2 = strtolower((string) ($tr['color2'] ?? ''));
                if ($c1 !== '' && $c2 !== '' && !($c1 === '#3b82f6' && $c2 === '#1d4ed8')) {
                    $allDefault = false;
                    break;
                }
            }
            if ($allDefault) {
                $offset = abs(crc32($tKey)) % count($planningColorPalette);
                foreach ($tRows as $idx => $tr) {
                    $pair = $planningColorPalette[($offset + $idx) % count($planningColorPalette)];
                    $updColor->execute([$pair[0], $pair[1], (int) $tr['id']]);
                }
            }
        }
    } catch (Throwable $e) {
    }
    $_SESSION['_plan_statuses_seeded_v3'] = 1;
}

function slugifyPlanningType(string $name): string {
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9]+/', '_', $slug);
    $slug = trim((string) $slug, '_');
    if ($slug === '') {
        $slug = 'master_' . time();
    }
    return substr($slug, 0, 50);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Add / Edit Master Type ──
    if ($action === 'save_type' && ($canAdd || $canEdit)) {
        $id = (int) ($_POST['type_id'] ?? 0);
        $typeName = trim((string) ($_POST['type_name'] ?? ''));
        $order = (int) ($_POST['type_display_order'] ?? 1);
        if ($order < 1) {
            $order = 1;
        }

        if ($typeName === '') {
            setFlash('danger', 'Master name is required');
            redirect('pages/planning_statuses.php?manage=1');
        }

        if ($id > 0) {
            requirePermission('planning_statuses', 'edit');
            $dup = $pdo->prepare("SELECT id FROM planning_master_types WHERE LOWER(type_name)=LOWER(?) AND id<>? LIMIT 1");
            $dup->execute([sanitize($typeName), $id]);
            if ($dup->fetchColumn()) {
                setFlash('danger', 'Master name already exists');
                redirect('pages/planning_statuses.php?manage=1&edit_type=' . $id);
            }
            $cardColor = trim((string) ($_POST['card_color'] ?? ''));
            if ($cardColor === '' || !preg_match('/^#[0-9A-Fa-f]{6}$/', $cardColor)) {
                $cardColor = '#e2e8f0';
            }
            $pdo->prepare("UPDATE planning_master_types SET type_name=?, display_order=?, card_color=?, is_active=? WHERE id=?")
                ->execute([sanitize($typeName), $order, $cardColor, !empty($_POST['type_is_active']) ? 1 : 0, $id]);
            setFlash('success', 'Master updated');
            $keyRow = $pdo->prepare("SELECT type_key FROM planning_master_types WHERE id=?");
            $keyRow->execute([$id]);
            $typeKey = (string) ($keyRow->fetchColumn() ?: '');
            redirect('pages/planning_statuses.php?type=' . urlencode($typeKey));
        }

        requirePermission('planning_statuses', 'add');
        $typeKey = slugifyPlanningType($typeName);
        // Ensure unique key
        $baseKey = $typeKey;
        $i = 2;
        $chk = $pdo->prepare("SELECT id FROM planning_master_types WHERE type_key=? LIMIT 1");
        while (true) {
            $chk->execute([$typeKey]);
            if (!$chk->fetchColumn()) {
                break;
            }
            $typeKey = substr($baseKey, 0, 45) . '_' . $i;
            $i++;
        }

        $dupName = $pdo->prepare("SELECT id FROM planning_master_types WHERE LOWER(type_name)=LOWER(?) LIMIT 1");
        $dupName->execute([sanitize($typeName)]);
        if ($dupName->fetchColumn()) {
            setFlash('danger', 'Master name already exists');
            redirect('pages/planning_statuses.php?manage=1');
        }

        $cardColor = trim((string) ($_POST['card_color'] ?? '#e2e8f0'));
        if ($cardColor === '' || !preg_match('/^#[0-9A-Fa-f]{6}$/', $cardColor)) {
            $cardColor = '#e2e8f0';
        }
        $pdo->prepare("INSERT INTO planning_master_types (type_key, type_name, display_order, card_color, is_active, created_by) VALUES (?, ?, ?, ?, 1, ?)")
            ->execute([$typeKey, sanitize($typeName), $order, $cardColor, (int) ($_SESSION['user_id'] ?? 0) ?: null]);
        setFlash('success', 'Master added');
        redirect('pages/planning_statuses.php?type=' . urlencode($typeKey));
    }

    if ($action === 'delete_type' && $canDelete) {
        requirePermission('planning_statuses', 'delete');
        $id = (int) ($_POST['type_id'] ?? 0);
        if ($id > 0) {
            $st = $pdo->prepare("SELECT type_key FROM planning_master_types WHERE id=?");
            $st->execute([$id]);
            $typeKey = (string) ($st->fetchColumn() ?: '');
            $pdo->prepare("UPDATE planning_master_types SET is_active=0 WHERE id=?")->execute([$id]);
            if ($typeKey !== '') {
                $pdo->prepare("UPDATE planning_status_masters SET is_active=0 WHERE type=?")->execute([$typeKey]);
            }
            setFlash('success', 'Master deleted');
        }
        redirect('pages/planning_statuses.php?manage=1');
    }

    // ── Add / Edit Status under a master ──
    $type = trim((string) ($_POST['type'] ?? ''));
    $validType = $pdo->prepare("SELECT type_key FROM planning_master_types WHERE type_key=? AND is_active=1 LIMIT 1");
    $validType->execute([$type]);
    if (!$validType->fetchColumn()) {
        setFlash('danger', 'Invalid master selected');
        redirect('pages/planning_statuses.php');
    }

    if ($action === 'save' && ($canAdd || $canEdit)) {
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['status_name'] ?? ''));
        $order = (int) ($_POST['display_order'] ?? 1);
        if ($order < 1) {
            $order = 1;
        }
        $c1 = trim((string) ($_POST['color1'] ?? '#3b82f6'));
        $c2 = trim((string) ($_POST['color2'] ?? '#1d4ed8'));
        $tc = trim((string) ($_POST['text_color'] ?? '#ffffff'));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c1)) $c1 = '#3b82f6';
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c2)) $c2 = '#1d4ed8';
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $tc)) $tc = '#ffffff';

        if ($name === '') {
            setFlash('danger', 'Status name is required');
            redirect('pages/planning_statuses.php?type=' . urlencode($type) . ($id ? '&edit=' . $id : ''));
        }

        $dup = $pdo->prepare("SELECT id FROM planning_status_masters WHERE type = ? AND LOWER(status_name) = LOWER(?) AND id <> ? LIMIT 1");
        $dup->execute([$type, sanitize($name), $id]);
        if ($dup->fetchColumn()) {
            setFlash('danger', 'Status already exists in this master');
            redirect('pages/planning_statuses.php?type=' . urlencode($type) . ($id ? '&edit=' . $id : ''));
        }

        if ($id > 0) {
            requirePermission('planning_statuses', 'edit');
            $stmt = $pdo->prepare("UPDATE planning_status_masters SET status_name=?, display_order=?, color1=?, color2=?, text_color=?, is_active=? WHERE id=? AND type=?");
            $stmt->execute([sanitize($name), $order, $c1, $c2, $tc, !empty($_POST['is_active']) ? 1 : 0, $id, $type]);
            setFlash('success', 'Status updated');
        } else {
            requirePermission('planning_statuses', 'add');
            $stmt = $pdo->prepare("INSERT INTO planning_status_masters (type, status_name, display_order, color1, color2, text_color, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
            $stmt->execute([$type, sanitize($name), $order, $c1, $c2, $tc, (int) ($_SESSION['user_id'] ?? 0) ?: null]);
            setFlash('success', 'Status added');
        }
        redirect('pages/planning_statuses.php?type=' . urlencode($type));
    }

    if ($action === 'delete' && $canDelete) {
        requirePermission('planning_statuses', 'delete');
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("UPDATE planning_status_masters SET is_active=0 WHERE id=?")->execute([$id]);
            setFlash('success', 'Status deleted');
        }
        redirect('pages/planning_statuses.php?type=' . urlencode($type));
    }

    // Role-wise access: which roles can update this planning master on production
    if ($action === 'save_type_roles' && $canEdit) {
        requirePermission('planning_statuses', 'edit');
        ensureProductionPlanningSchema($pdo);
        $typeKey = trim((string) ($_POST['type'] ?? ''));
        $roleIds = array_map('intval', $_POST['role_ids'] ?? []);
        $roleIds = array_values(array_unique(array_filter($roleIds)));

        $valid = $pdo->prepare("SELECT type_key FROM planning_master_types WHERE type_key=? AND is_active=1 LIMIT 1");
        $valid->execute([$typeKey]);
        if (!$valid->fetchColumn()) {
            setFlash('danger', 'Invalid master');
            redirect('pages/planning_statuses.php');
        }

        $pdo->prepare("DELETE FROM planning_type_roles WHERE planning_type = ?")->execute([$typeKey]);
        $insRole = $pdo->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES (?, ?)");
        foreach ($roleIds as $rid) {
            $insRole->execute([$typeKey, $rid]);
        }
        setFlash('success', 'Role access updated for this master');
        redirect('pages/planning_statuses.php?type=' . urlencode($typeKey));
    }

    // User-wise access: specific users who can update this planning master (in addition to roles)
    if ($action === 'save_type_users' && $canEdit) {
        requirePermission('planning_statuses', 'edit');
        ensureProductionPlanningSchema($pdo);
        ensurePlanningTypeUsersTable($pdo);
        $typeKey = trim((string) ($_POST['type'] ?? ''));
        $userIds = array_map('intval', $_POST['user_ids'] ?? []);
        $userIds = array_values(array_unique(array_filter($userIds)));

        $valid = $pdo->prepare("SELECT type_key FROM planning_master_types WHERE type_key=? AND is_active=1 LIMIT 1");
        $valid->execute([$typeKey]);
        if (!$valid->fetchColumn()) {
            setFlash('danger', 'Invalid master');
            redirect('pages/planning_statuses.php');
        }

        $pdo->prepare("DELETE FROM planning_type_users WHERE planning_type = ?")->execute([$typeKey]);
        $insUser = $pdo->prepare("INSERT IGNORE INTO planning_type_users (planning_type, user_id) VALUES (?, ?)");
        foreach ($userIds as $uid) {
            $insUser->execute([$typeKey, $uid]);
        }
        setFlash('success', 'User access updated for this master');
        redirect('pages/planning_statuses.php?type=' . urlencode($typeKey));
    }
}

$manageMode = isset($_GET['manage']);
$masterTypes = $pdo->query("
    SELECT * FROM planning_master_types
    WHERE is_active = 1
    ORDER BY display_order ASC, type_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$allMasterTypes = $pdo->query("
    SELECT * FROM planning_master_types
    ORDER BY is_active DESC, display_order ASC, type_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$typeLabels = [];
foreach ($masterTypes as $mt) {
    $typeLabels[$mt['type_key']] = $mt['type_name'];
}

$activeType = trim((string) ($_GET['type'] ?? ''));
if ($activeType === '' || !isset($typeLabels[$activeType])) {
    $activeType = $masterTypes[0]['type_key'] ?? '';
}

$editTypeId = (int) ($_GET['edit_type'] ?? 0);
$editTypeRow = null;
if ($editTypeId > 0 && $canEdit) {
    $st = $pdo->prepare("SELECT * FROM planning_master_types WHERE id=?");
    $st->execute([$editTypeId]);
    $editTypeRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $manageMode = true;
}

$editId = (int) ($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0 && $canEdit && $activeType !== '') {
    $st = $pdo->prepare("SELECT * FROM planning_status_masters WHERE id=? AND type=?");
    $st->execute([$editId, $activeType]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = [];
if ($activeType !== '') {
    $rowsStmt = $pdo->prepare("
        SELECT * FROM planning_status_masters
        WHERE type = ?
        ORDER BY is_active DESC, display_order ASC, status_name ASC
    ");
    $rowsStmt->execute([$activeType]);
    $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);
}

$activeTypeName = $typeLabels[$activeType] ?? 'Master';
$activeTypeRow = null;
if ($activeType !== '') {
    foreach ($allMasterTypes as $mtRow) {
        if (($mtRow['type_key'] ?? '') === $activeType) {
            $activeTypeRow = $mtRow;
            break;
        }
    }
}
$nextTypeOrder = ((int) ($pdo->query("SELECT COALESCE(MAX(display_order),0) FROM planning_master_types")->fetchColumn())) + 1;

ensureProductionPlanningSchema($pdo);
$allRoles = $pdo->query("SELECT id, role_name, role_slug FROM roles WHERE is_active = 1 ORDER BY role_name")->fetchAll(PDO::FETCH_ASSOC);
$mappedRoleIds = [];
if ($activeType !== '') {
    $mr = $pdo->prepare("SELECT role_id FROM planning_type_roles WHERE planning_type = ?");
    $mr->execute([$activeType]);
    $mappedRoleIds = array_map('intval', $mr->fetchAll(PDO::FETCH_COLUMN));
}
ensurePlanningTypeUsersTable($pdo);
$allUsersForAccess = $pdo->query("
    SELECT u.id, u.name, u.username, r.role_name
    FROM users u
    LEFT JOIN roles r ON r.id = u.role_id
    WHERE u.is_active = 1 AND COALESCE(r.role_slug, '') <> 'super_admin'
    ORDER BY u.name
")->fetchAll(PDO::FETCH_ASSOC);
$mappedUserIds = [];
if ($activeType !== '') {
    $mu = $pdo->prepare("SELECT user_id FROM planning_type_users WHERE planning_type = ?");
    $mu->execute([$activeType]);
    $mappedUserIds = array_map('intval', $mu->fetchAll(PDO::FETCH_COLUMN));
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <h5 class="mb-0">Planning Status Masters</h5>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($canAdd): ?>
                <a class="btn btn-sm btn-danger" href="<?= BASE_URL ?>pages/planning_statuses.php?manage=1">
                    <i class="bi bi-plus-lg me-1"></i>Add New Master
                </a>
            <?php endif; ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/production.php">Go to Production</a>
        </div>
    </div>

    <?php if ($manageMode): ?>
        <div class="row g-3 mb-4">
            <div class="col-lg-4">
                <div class="card p-3">
                    <h6 class="mb-3"><?= $editTypeRow ? 'Edit Master' : 'Add New Master' ?></h6>
                    <?php if (!$editTypeRow && !$canAdd): ?>
                        <div class="text-muted small">No permission to add.</div>
                    <?php else: ?>
                    <form method="post">
                        <input type="hidden" name="action" value="save_type">
                        <input type="hidden" name="type_id" value="<?= (int) ($editTypeRow['id'] ?? 0) ?>">
                        <div class="mb-2">
                            <label class="lms-label">Master Name</label>
                            <input class="lms-control" type="text" name="type_name" required maxlength="150"
                                   value="<?= htmlspecialchars($editTypeRow['type_name'] ?? '') ?>"
                                   placeholder="e.g. Glass Planning">
                        </div>
                        <div class="mb-2">
                            <label class="lms-label">Display Order</label>
                            <input class="lms-control" type="number" name="type_display_order" min="1"
                                   value="<?= (int) ($editTypeRow['display_order'] ?? $nextTypeOrder) ?>">
                        </div>
                        <div class="mb-2">
                            <label class="lms-label">Card Strip Color</label>
                            <input type="color" name="card_color" class="form-control form-control-color w-100"
                                   value="<?= htmlspecialchars((string) ($editTypeRow['card_color'] ?? '#fecdd3')) ?>">
                            <div class="form-text">Production stage card bottom strip (same as old static colors by default).</div>
                        </div>
                        <?php if ($editTypeRow): ?>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="type_is_active" name="type_is_active"
                                   <?= !empty($editTypeRow['is_active']) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="type_is_active">Active</label>
                        </div>
                        <?php endif; ?>
                        <div class="d-flex gap-2">
                            <button class="btn btn-danger" type="submit"><?= $editTypeRow ? 'Update Master' : 'Create Master' ?></button>
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/planning_statuses.php">Back</a>
                        </div>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-lg-8">
                <div class="card p-3">
                    <h6 class="mb-3">All Masters</h6>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0" data-no-datatable="1">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Master Name</th>
                                    <th>Card</th>
                                    <th>Order</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$allMasterTypes): ?>
                                <tr><td colspan="6" class="text-center text-muted py-4">No masters yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($allMasterTypes as $i => $mt): ?>
                                    <tr>
                                        <td><?= $i + 1 ?></td>
                                        <td class="fw-medium"><?= htmlspecialchars($mt['type_name']) ?></td>
                                        <td>
                                            <?php $cc = trim((string) ($mt['card_color'] ?? '')) ?: '#e2e8f0'; ?>
                                            <span class="d-inline-block rounded border" style="width:28px;height:18px;background:<?= htmlspecialchars($cc) ?>;" title="<?= htmlspecialchars($cc) ?>"></span>
                                        </td>
                                        <td><?= (int) $mt['display_order'] ?></td>
                                        <td>
                                            <span class="badge <?= !empty($mt['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                                <?= !empty($mt['is_active']) ? 'Active' : 'Inactive' ?>
                                            </span>
                                        </td>
                                        <td class="d-flex gap-2 flex-wrap">
                                            <?php if (!empty($mt['is_active'])): ?>
                                                <a class="btn btn-sm btn-outline-secondary"
                                                   href="<?= BASE_URL ?>pages/planning_statuses.php?type=<?= urlencode($mt['type_key']) ?>">Open</a>
                                            <?php endif; ?>
                                            <?php if ($canEdit): ?>
                                                <a class="btn btn-sm btn-outline-primary"
                                                   href="<?= BASE_URL ?>pages/planning_statuses.php?manage=1&edit_type=<?= (int) $mt['id'] ?>">Edit</a>
                                            <?php endif; ?>
                                            <?php if ($canDelete && !empty($mt['is_active'])): ?>
                                                <form method="post" data-confirm="Delete this master? Its statuses will also be deactivated.">
                                                    <input type="hidden" name="action" value="delete_type">
                                                    <input type="hidden" name="type_id" value="<?= (int) $mt['id'] ?>">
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
    <?php else: ?>

    <ul class="nav nav-pills flex-wrap gap-2 mb-3 psm-type-tabs">
        <?php foreach ($masterTypes as $mt): ?>
            <li class="nav-item">
                <a class="nav-link psm-type-tab<?= $activeType === $mt['type_key'] ? ' is-active' : '' ?>"
                   href="<?= BASE_URL ?>pages/planning_statuses.php?type=<?= urlencode($mt['type_key']) ?>">
                    <?= htmlspecialchars($mt['type_name']) ?>
                </a>
            </li>
        <?php endforeach; ?>
        <?php if ($canAdd): ?>
            <li class="nav-item">
                <a class="nav-link psm-type-tab psm-type-tab-new" href="<?= BASE_URL ?>pages/planning_statuses.php?manage=1">
                    <i class="bi bi-plus-lg"></i> New Master
                </a>
            </li>
        <?php endif; ?>
    </ul>

    <?php if ($activeType === ''): ?>
        <div class="alert alert-info">No active masters. Click <strong>Add New Master</strong> to create one.</div>
    <?php else: ?>
    <div class="row g-3">
        <div class="col-lg-4">
            <div class="card p-3">
                <h6 class="mb-3"><?= $editRow ? 'Edit Status' : 'Add Status' ?> — <?= htmlspecialchars($activeTypeName) ?></h6>
                <?php if (!$editRow && !$canAdd): ?>
                    <div class="text-muted" style="font-size:0.85rem;">You do not have permission to add.</div>
                <?php else: ?>
                <form method="post">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="type" value="<?= htmlspecialchars($activeType) ?>">
                    <input type="hidden" name="id" value="<?= (int) ($editRow['id'] ?? 0) ?>">

                    <div class="mb-2">
                        <label class="lms-label">Status Name</label>
                        <input class="lms-control" type="text" name="status_name" id="ps_status_name"
                               value="<?= htmlspecialchars($editRow['status_name'] ?? '') ?>"
                               required maxlength="120" oninput="updatePsPreview()">
                    </div>

                    <div class="mb-2">
                        <label class="lms-label">Display Order</label>
                        <input class="lms-control" type="number" name="display_order" min="1"
                               value="<?= (int) ($editRow['display_order'] ?? (count($rows) + 1)) ?>">
                    </div>

                    <?php
                        $randPair = $planningColorPalette[array_rand($planningColorPalette)];
                        $c1Val = htmlspecialchars($editRow['color1'] ?? $randPair[0]);
                        $c2Val = htmlspecialchars($editRow['color2'] ?? $randPair[1]);
                        $tcVal = htmlspecialchars($editRow['text_color'] ?? '#ffffff');
                    ?>
                    <div class="row g-2 mb-2">
                        <div class="col-4">
                            <label class="lms-label">Color 1</label>
                            <input type="color" name="color1" id="ps_color1" class="form-control form-control-color w-100"
                                   value="<?= $c1Val ?>" oninput="updatePsPreview()">
                        </div>
                        <div class="col-4">
                            <label class="lms-label">Color 2</label>
                            <input type="color" name="color2" id="ps_color2" class="form-control form-control-color w-100"
                                   value="<?= $c2Val ?>" oninput="updatePsPreview()">
                        </div>
                        <div class="col-4">
                            <label class="lms-label">Text Color</label>
                            <input type="color" name="text_color" id="ps_text_color" class="form-control form-control-color w-100"
                                   value="<?= $tcVal ?>" oninput="updatePsPreview()">
                        </div>
                    </div>

                    <div class="mb-3 p-2 border rounded d-flex align-items-center justify-content-between">
                        <span class="small text-muted fw-semibold">Preview:</span>
                        <span id="ps_preview_badge" class="badge rounded-pill px-3 py-1"
                              style="background:linear-gradient(135deg,<?= $c1Val ?>,<?= $c2Val ?>);color:<?= $tcVal ?>;font-size:0.78rem;">
                            <?= htmlspecialchars(($editRow['status_name'] ?? '') !== '' ? $editRow['status_name'] : 'Status Preview') ?>
                        </span>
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
                            <a class="btn btn-outline-secondary" href="<?= BASE_URL ?>pages/planning_statuses.php?type=<?= urlencode($activeType) ?>">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card p-3">
                <h6 class="mb-3"><?= htmlspecialchars($activeTypeName) ?> — List</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" data-no-datatable="1">
                        <thead>
                            <tr>
                                <th style="width:70px;">#</th>
                                <th>Status Name</th>
                                <th style="width:100px;">Order</th>
                                <th style="width:120px;">Status</th>
                                <th style="width:180px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$rows): ?>
                            <tr>
                                <td colspan="5" class="text-center text-muted py-4">No statuses yet. Add first status on the left.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rows as $i => $r):
                                $rc1 = htmlspecialchars($r['color1'] ?? '#3b82f6');
                                $rc2 = htmlspecialchars($r['color2'] ?? '#1d4ed8');
                                $rtc = htmlspecialchars($r['text_color'] ?? '#ffffff');
                            ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td class="fw-medium">
                                        <span class="badge rounded-pill px-3 py-1"
                                              style="background:linear-gradient(135deg,<?= $rc1 ?>,<?= $rc2 ?>);color:<?= $rtc ?>;font-size:0.78rem;">
                                            <?= htmlspecialchars($r['status_name']) ?>
                                        </span>
                                    </td>
                                    <td><?= (int) $r['display_order'] ?></td>
                                    <td>
                                        <span class="badge <?= !empty($r['is_active']) ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= !empty($r['is_active']) ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="d-flex gap-2">
                                        <?php if ($canEdit): ?>
                                            <a class="btn btn-sm btn-outline-primary"
                                               href="<?= BASE_URL ?>pages/planning_statuses.php?type=<?= urlencode($activeType) ?>&edit=<?= (int) $r['id'] ?>">Edit</a>
                                        <?php endif; ?>
                                        <?php if ($canDelete && !empty($r['is_active'])): ?>
                                            <form method="post" data-confirm="Delete this status?">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="type" value="<?= htmlspecialchars($activeType) ?>">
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

            <?php if ($canEdit): ?>
            <div class="card p-3 mt-3 border-primary border-opacity-25">
                <h6 class="mb-2"><i class="bi bi-palette2 me-1"></i>Production Card Color — <?= htmlspecialchars($activeTypeName) ?></h6>
                <p class="text-muted small mb-3">
                    Tejas &amp; Jyoti / stage card ni <strong>strip color</strong> (Production Orders page).
                    Status Color 1 / Color 2 alag che (status badge mate).
                </p>
                <form method="post" id="psCardColorForm" class="row g-3 align-items-end">
                    <input type="hidden" name="action" value="save_card_color">
                    <input type="hidden" name="type" value="<?= htmlspecialchars($activeType) ?>">
                    <div class="col-sm-6">
                        <label class="form-label small fw-bold">Card Strip Color</label>
                        <input type="color" name="card_color" id="ps_card_color" class="form-control form-control-color w-100"
                               value="<?= htmlspecialchars(trim((string) ($activeTypeRow['card_color'] ?? '')) ?: '#fecdd3') ?>">
                    </div>
                    <div class="col-sm-6">
                        <button type="submit" class="btn btn-danger w-100" id="psCardColorBtn">Save Card Color</button>
                    </div>
                </form>
                <div class="mt-3 rounded border overflow-hidden psm-card-preview-wrap" style="max-width:220px;">
                    <div class="px-3 py-2 small psm-card-preview-label">Preview</div>
                    <div class="px-3 py-3 fw-semibold" id="psCardColorPreview"
                         style="background:<?= htmlspecialchars(trim((string) ($activeTypeRow['card_color'] ?? '')) ?: '#fecdd3') ?>;color:#1e293b;">
                        <?= htmlspecialchars($activeTypeName) ?>
                    </div>
                </div>
            </div>
            <div class="card p-3 mt-3">
                <h6 class="mb-2">Who can update on Production? (Role-wise)</h6>
                <p class="text-muted small mb-3">Selected roles (with Update Planning permission) can change this master status on Production Orders.</p>
                <form method="post">
                    <input type="hidden" name="action" value="save_type_roles">
                    <input type="hidden" name="type" value="<?= htmlspecialchars($activeType) ?>">
                    <div class="row g-2 mb-3">
                        <?php foreach ($allRoles as $role):
                            if (($role['role_slug'] ?? '') === 'super_admin') continue;
                            $rid = (int) $role['id'];
                            $checked = in_array($rid, $mappedRoleIds, true);
                        ?>
                            <div class="col-md-6 col-lg-4">
                                <div class="form-check border rounded px-3 py-2">
                                    <input class="form-check-input" type="checkbox" name="role_ids[]"
                                           value="<?= $rid ?>" id="role_<?= $rid ?>" <?= $checked ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="role_<?= $rid ?>">
                                        <?= htmlspecialchars($role['role_name']) ?>
                                        <span class="text-muted small">(<?= htmlspecialchars($role['role_slug']) ?>)</span>
                                    </label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" class="btn btn-danger btn-sm">Save Role Access</button>
                </form>
            </div>
            <div class="card p-3 mt-3">
                <h6 class="mb-2">Who can update on Production? (User-wise)</h6>
                <p class="text-muted small mb-3">Only the selected users get access to this master (extra to roles above). Their own role rights/order scope stay the same.</p>
                <form method="post">
                    <input type="hidden" name="action" value="save_type_users">
                    <input type="hidden" name="type" value="<?= htmlspecialchars($activeType) ?>">
                    <div class="row g-2 mb-3">
                        <?php foreach ($allUsersForAccess as $u):
                            $uid = (int) $u['id'];
                            $checkedU = in_array($uid, $mappedUserIds, true);
                        ?>
                            <div class="col-md-6 col-lg-4">
                                <div class="form-check border rounded px-3 py-2">
                                    <input class="form-check-input" type="checkbox" name="user_ids[]"
                                           value="<?= $uid ?>" id="puser_<?= $uid ?>" <?= $checkedU ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="puser_<?= $uid ?>">
                                        <?= htmlspecialchars($u['name'] ?: $u['username']) ?>
                                        <span class="text-muted small">(<?= htmlspecialchars((string) ($u['role_name'] ?? '')) ?>)</span>
                                    </label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" class="btn btn-danger btn-sm">Save User Access</button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<style>
.psm-type-tabs .psm-type-tab {
    color: #334155 !important;
    background: #fff !important;
    border: 1px solid #cbd5e1 !important;
    border-radius: 8px;
    font-weight: 600;
    font-size: 13px;
    padding: 6px 12px;
}
.psm-type-tabs .psm-type-tab:hover {
    color: #0f172a !important;
    background: #f8fafc !important;
    border-color: #94a3b8 !important;
}
.psm-type-tabs .psm-type-tab.is-active,
.psm-type-tabs .psm-type-tab.active {
    color: #fff !important;
    background: #CC0000 !important;
    border-color: #CC0000 !important;
}
.psm-type-tabs .psm-type-tab-new {
    color: #CC0000 !important;
    background: transparent !important;
    border: 1px dashed #CC0000 !important;
}
.psm-type-tabs .psm-type-tab-new:hover {
    background: rgba(204, 0, 0, .08) !important;
}
.psm-card-preview-label {
    background: #f8fafc;
    color: #64748b;
}
html:not([data-theme="light"]) .psm-type-tabs .psm-type-tab {
    color: #e2e8f0 !important;
    background: #1e293b !important;
    border-color: #475569 !important;
}
html:not([data-theme="light"]) .psm-type-tabs .psm-type-tab:hover {
    color: #fff !important;
    background: #334155 !important;
    border-color: #64748b !important;
}
html:not([data-theme="light"]) .psm-type-tabs .psm-type-tab.is-active,
html:not([data-theme="light"]) .psm-type-tabs .psm-type-tab.active {
    color: #fff !important;
    background: #CC0000 !important;
    border-color: #CC0000 !important;
}
html:not([data-theme="light"]) .psm-type-tabs .psm-type-tab-new {
    color: #f87171 !important;
    background: transparent !important;
    border-color: #f87171 !important;
}
html:not([data-theme="light"]) .psm-type-tabs .psm-type-tab-new:hover {
    background: rgba(248, 113, 113, .12) !important;
}
html:not([data-theme="light"]) .psm-card-preview-label {
    background: #0f172a;
    color: #94a3b8;
}
html:not([data-theme="light"]) .card .form-check.border {
    border-color: #334155 !important;
    background: #0f172a;
}
html:not([data-theme="light"]) .table {
    --bs-table-bg: transparent;
    --bs-table-color: #e2e8f0;
    --bs-table-border-color: #334155;
}
html:not([data-theme="light"]) .btn-outline-primary {
    color: #93c5fd;
    border-color: #3b82f6;
}
html:not([data-theme="light"]) .btn-outline-danger {
    color: #fca5a5;
    border-color: #ef4444;
}
html:not([data-theme="light"]) .btn-outline-secondary {
    color: #cbd5e1;
    border-color: #64748b;
}
</style>

<script>
function updatePsPreview() {
    const nameEl = document.getElementById('ps_status_name');
    const c1El = document.getElementById('ps_color1');
    const c2El = document.getElementById('ps_color2');
    const tcEl = document.getElementById('ps_text_color');
    const badge = document.getElementById('ps_preview_badge');
    if (!badge) return;
    const c1 = c1El ? c1El.value : '#3b82f6';
    const c2 = c2El ? c2El.value : '#1d4ed8';
    const tc = tcEl ? tcEl.value : '#ffffff';
    const txt = (nameEl && nameEl.value.trim()) ? nameEl.value.trim() : 'Status Preview';
    badge.style.background = `linear-gradient(135deg, ${c1}, ${c2})`;
    badge.style.color = tc;
    badge.textContent = txt;
}

(function () {
    const preview = document.getElementById('psCardColorPreview');
    const strip = document.getElementById('ps_card_color');
    if (!preview || !strip) return;
    strip.addEventListener('input', function () {
        preview.style.background = strip.value;
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
