<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();
ensureProductionPermissions($pdo);
ensureProductionMenuRights($pdo);
ensureProductionOrdersSchema($pdo);
ensureProductionPlanningSchema($pdo);
ensureRawMaterialPlanners($pdo);

if (!empty($_SESSION['user_id'])) {
    loadUserPermissions($pdo, (int) $_SESSION['user_id']);
}

$roleSlug = (string) ($_SESSION['role_slug'] ?? '');
$isAdminRole = in_array($roleSlug, ['super_admin', 'admin'], true);
$isSalesLead = ($roleSlug === 'sales_executive');
$isPlanningStaff = str_ends_with($roleSlug, '_planning');
if (!can('production_dashboard', 'view')) {
    setFlash('danger', 'Access denied.');
    redirect('pages/dashboard.php');
}

$pageTitle = 'Production Dashboard';
$activeNav = 'production_dashboard';

$planningLabels = [
    'raw_material' => 'Raw Material',
    'hardware' => 'Hardware',
    'measurement_inform' => 'Measurements',
    'final_measurement' => 'Final Measurement',
    'final_production_approval' => 'Final Production Approval',
    'final_production_size' => 'Final Production Size',
    'production_report_print' => 'Report Print',
    'production_report_cross_check' => 'Report Cross check',
    'production_planning_report' => 'Planning as per Report',
    'plited_integrated_order' => 'Plited & Integrated',
    'material_coating' => 'Material Coating',
    'hardware_status' => 'Hardware Status',
    'glass_order_intimation' => 'Glass Order Intimation',
    'glass_type_plant_site' => 'Glass Type / Qty / Exp',
    'glass_order' => 'Glass Order Status',
    'glass_received' => 'Glass Received',
    'fabrication' => 'Fabrication',
    'expected_completion' => 'Expected Completion',
    'quality_check' => 'Quality Check',
    'packing' => 'Packing',
    'dispatch' => 'Dispatch',
    'installation' => 'Installation / Lifting',
];

// Lead Person: only own assigned / lead projects
$poAlias = 'po';
$scopeSql = '1=1';
$scopeParams = [];
if ($isSalesLead) {
    $salesUid = (int) ($_SESSION['user_id'] ?? 0);
    $salesName = trim((string) ($_SESSION['name'] ?? ''));
    $salesUser = trim((string) ($_SESSION['username'] ?? ''));
    $scopeSql = "(
        EXISTS (SELECT 1 FROM inquiries i WHERE i.id = {$poAlias}.inquiry_id AND i.assigned_to = ?)
        OR (? <> '' AND UPPER(TRIM({$poAlias}.lead_name)) = UPPER(?))
        OR (? <> '' AND UPPER(TRIM({$poAlias}.lead_name)) = UPPER(?))
        OR {$poAlias}.created_by = ?
        OR EXISTS (
            SELECT 1 FROM customers c
            WHERE c.id = {$poAlias}.customer_id
              AND (c.assigned_to = ? OR c.created_by = ?)
        )
    )";
    $scopeParams = [$salesUid, $salesName, $salesName, $salesUser, $salesUser, $salesUid, $salesUid, $salesUid];
}

$pdCount = static function (PDO $pdo, string $sql, array $params = []): int {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int) $st->fetchColumn();
};
$pdFetch = static function (PDO $pdo, string $sql, array $params = []): array {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
};

$poActive = "COALESCE({$poAlias}.is_active, 1) = 1";
$baseWhere = "$poActive AND $scopeSql";

$totalOrders = $pdCount($pdo, "SELECT COUNT(*) FROM production_orders {$poAlias} WHERE $baseWhere", $scopeParams);
$pendingOrders = $pdCount($pdo, "SELECT COUNT(*) FROM production_orders {$poAlias} WHERE $baseWhere AND {$poAlias}.status = 'Pending'", $scopeParams);
$inProdOrders = $pdCount($pdo, "SELECT COUNT(*) FROM production_orders {$poAlias} WHERE $baseWhere AND {$poAlias}.status = 'In Production'", $scopeParams);
$completedOrders = $pdCount($pdo, "SELECT COUNT(*) FROM production_orders {$poAlias} WHERE $baseWhere AND {$poAlias}.status = 'Completed'", $scopeParams);
$totalWindows = $pdCount($pdo, "SELECT COALESCE(SUM({$poAlias}.total_window_qty), 0) FROM production_orders {$poAlias} WHERE $baseWhere", $scopeParams);
$siteClearancePending = $pdCount($pdo, "SELECT COUNT(*) FROM production_orders {$poAlias} WHERE $baseWhere AND COALESCE({$poAlias}.site_clearance, 0) = 0 AND {$poAlias}.status <> 'Completed'", $scopeParams);

$today = date('Y-m-d');
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$dispatchThisMonth = $pdCount($pdo, "
    SELECT COUNT(*) FROM production_orders {$poAlias}
    WHERE $baseWhere
      AND {$poAlias}.dispatch_date BETWEEN ? AND ?
", array_merge($scopeParams, [$monthStart, $monthEnd]));
$dispatchOverdue = $pdCount($pdo, "
    SELECT COUNT(*) FROM production_orders {$poAlias}
    WHERE $baseWhere
      AND {$poAlias}.status <> 'Completed'
      AND {$poAlias}.dispatch_date IS NOT NULL
      AND {$poAlias}.dispatch_date < ?
", array_merge($scopeParams, [$today]));
$dispatchUpcoming = $pdCount($pdo, "
    SELECT COUNT(*) FROM production_orders {$poAlias}
    WHERE $baseWhere
      AND {$poAlias}.status <> 'Completed'
      AND {$poAlias}.dispatch_date IS NOT NULL
      AND {$poAlias}.dispatch_date BETWEEN ? AND DATE_ADD(?, INTERVAL 7 DAY)
", array_merge($scopeParams, [$today, $today]));

// Stage-wise: orders missing entry
$stagePending = [];
$typeKeys = array_keys($planningLabels);
$ph = implode(',', array_map(static fn($t) => $pdo->quote($t), $typeKeys));
$activeOrderCount = $pdCount($pdo, "SELECT COUNT(*) FROM production_orders {$poAlias} WHERE $baseWhere AND {$poAlias}.status <> 'Completed'", $scopeParams);
$enteredByType = [];
try {
    $rows = $pdFetch($pdo, "
        SELECT pop.planning_type, COUNT(DISTINCT pop.production_order_id) AS cnt
        FROM production_order_planning pop
        INNER JOIN production_orders {$poAlias} ON {$poAlias}.id = pop.production_order_id
        WHERE $baseWhere
          AND {$poAlias}.status <> 'Completed'
          AND pop.planning_type IN ($ph)
          AND pop.status_id IS NOT NULL
        GROUP BY pop.planning_type
    ", $scopeParams);
    foreach ($rows as $r) {
        $enteredByType[(string) $r['planning_type']] = (int) $r['cnt'];
    }
} catch (Throwable $e) {
    $enteredByType = [];
}
foreach ($planningLabels as $key => $label) {
    $entered = $enteredByType[$key] ?? 0;
    $pending = max(0, $activeOrderCount - $entered);
    $stagePending[] = [
        'key' => $key,
        'label' => $label,
        'entered' => $entered,
        'pending' => $pending,
        'pct' => $activeOrderCount > 0 ? (int) round(($entered / $activeOrderCount) * 100) : 0,
    ];
}

// Upcoming dispatches (next 14 days)
$upcomingList = $pdFetch($pdo, "
    SELECT {$poAlias}.id, {$poAlias}.project_no, {$poAlias}.project_name, {$poAlias}.lead_name, {$poAlias}.dispatch_date, {$poAlias}.status, {$poAlias}.total_window_qty,
           st.site_type_name
    FROM production_orders {$poAlias}
    LEFT JOIN site_types st ON st.id = {$poAlias}.site_type_id
    WHERE $baseWhere
      AND {$poAlias}.status <> 'Completed'
      AND {$poAlias}.dispatch_date IS NOT NULL
      AND {$poAlias}.dispatch_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY)
    ORDER BY {$poAlias}.dispatch_date ASC
    LIMIT 12
", $scopeParams);

// Overdue dispatches
$overdueList = $pdFetch($pdo, "
    SELECT {$poAlias}.id, {$poAlias}.project_no, {$poAlias}.project_name, {$poAlias}.lead_name, {$poAlias}.dispatch_date, {$poAlias}.status, {$poAlias}.total_window_qty
    FROM production_orders {$poAlias}
    WHERE $baseWhere
      AND {$poAlias}.status <> 'Completed'
      AND {$poAlias}.dispatch_date IS NOT NULL
      AND {$poAlias}.dispatch_date < CURDATE()
    ORDER BY {$poAlias}.dispatch_date ASC
    LIMIT 10
", $scopeParams);

// Recent orders
$recentOrders = $pdFetch($pdo, "
    SELECT {$poAlias}.id, {$poAlias}.project_no, {$poAlias}.project_name, {$poAlias}.lead_name, {$poAlias}.status, {$poAlias}.start_date, {$poAlias}.dispatch_date,
           {$poAlias}.total_window_qty, {$poAlias}.created_at, st.site_type_name
    FROM production_orders {$poAlias}
    LEFT JOIN site_types st ON st.id = {$poAlias}.site_type_id
    WHERE $baseWhere
    ORDER BY {$poAlias}.id DESC
    LIMIT 10
", $scopeParams);

// Status distribution for simple bars
$statusDist = [
    'Pending' => $pendingOrders,
    'In Production' => $inProdOrders,
    'Completed' => $completedOrders,
];

include dirname(__DIR__) . '/includes/header.php';

$sumDist = max(1, array_sum($statusDist));
$pPct = ($statusDist['Pending'] / $sumDist) * 100;
$iPct = ($statusDist['In Production'] / $sumDist) * 100;
$cPct = ($statusDist['Completed'] / $sumDist) * 100;
$pdSubtitle = $isSalesLead
    ? 'Your projects — orders, stage entry, dispatch & site clearance'
    : ($isAdminRole
        ? 'Admin overview — orders, stage entry, dispatch & site clearance'
        : 'Production overview — orders, stage entry, dispatch & site clearance');
?>

<style>
.pd-dash-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 1rem;
    margin-bottom: 1.25rem;
}
.pd-dash-grid .stat-card {
    cursor: default;
}
.pd-dash-grid a.stat-card.pd-stat-link {
    color: inherit;
    text-decoration: none;
    cursor: pointer;
}
.pd-stage-track {
    height: 8px;
    background: var(--bg-hover);
    border-radius: 999px;
    overflow: hidden;
}
.pd-stage-fill {
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, var(--red-primary), #ff4d4d);
}
.pd-stage-fill.is-low {
    background: linear-gradient(90deg, #f59e0b, #dc2626);
}
.pd-mix-bar {
    display: flex;
    height: 10px;
    border-radius: 999px;
    overflow: hidden;
    background: var(--bg-hover);
    margin: .75rem 0 1rem;
}
.pd-mix-bar span { display: block; height: 100%; }
.pd-mix-bar .p { background: #f59e0b; }
.pd-mix-bar .i { background: #3b82f6; }
.pd-mix-bar .c { background: #10b981; }
.pd-legend {
    display: flex;
    flex-wrap: wrap;
    gap: .75rem 1.25rem;
    font-size: .8rem;
    color: var(--text-muted);
}
.pd-legend i {
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 3px;
    margin-right: .35rem;
}
.pd-badge {
    display: inline-flex;
    align-items: center;
    border-radius: 999px;
    padding: .15rem .55rem;
    font-size: .72rem;
    font-weight: 700;
}
.pd-badge.pending { background: rgba(245, 158, 11, .18); color: #fbbf24; }
.pd-badge.progress { background: rgba(59, 130, 246, .2); color: #93c5fd; }
.pd-badge.done { background: rgba(16, 185, 129, .18); color: #6ee7b7; }
.pd-badge.other { background: var(--bg-hover); color: var(--text-muted); }
[data-theme="light"] .pd-badge.pending { background: #fef3c7; color: #92400e; }
[data-theme="light"] .pd-badge.progress { background: #dbeafe; color: #1e40af; }
[data-theme="light"] .pd-badge.done { background: #d1fae5; color: #065f46; }
[data-theme="light"] .pd-badge.other { background: #f1f5f9; color: #475569; }
.pd-table { width: 100%; font-size: .88rem; color: var(--text-primary); }
.pd-table th {
    font-size: .7rem;
    text-transform: uppercase;
    letter-spacing: .05em;
    color: var(--text-muted);
    font-weight: 700;
    border-bottom: 1px solid var(--border);
    padding: .45rem .35rem;
    white-space: nowrap;
}
.pd-table td {
    padding: .55rem .35rem;
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
    color: var(--text-primary);
}
@media (max-width: 1100px) {
    .pd-dash-grid { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 600px) {
    .pd-dash-grid { grid-template-columns: 1fr; }
    .pd-table {
        font-size: .8rem;
    }
    .pd-table th,
    .pd-table td {
        padding: .4rem .25rem;
    }
}
</style>

<div class="d-flex justify-content-between align-items-center mb-4 fade-in flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-1" style="color: var(--text-primary);">Production Dashboard</h4>
        <p class="mb-0" style="color: var(--text-muted);"><?= htmlspecialchars($pdSubtitle) ?></p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>pages/production.php" class="btn-lms btn-lms-ghost btn-lms-sm">
            <i class="bi bi-hammer"></i> Production Orders
        </a>
        <?php if (canCreateProductionOrder()): ?>
            <a href="<?= BASE_URL ?>pages/production_order_create.php" class="btn-lms btn-lms-primary btn-lms-sm">
                <i class="bi bi-plus-lg"></i> New Order
            </a>
        <?php endif; ?>
    </div>
</div>

<div class="pd-dash-grid fade-in">
    <a href="<?= BASE_URL ?>pages/production.php?status=All" class="stat-card pd-stat-link">
        <div class="stat-info">
            <div class="stat-label">Total Orders</div>
            <div class="stat-value"><?= number_format($totalOrders) ?></div>
            <div class="stat-sub"><?= number_format($totalWindows) ?> windows</div>
        </div>
        <div class="stat-icon bg-red"><i class="bi bi-hammer"></i></div>
    </a>
    <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Pending</div>
            <div class="stat-value"><?= number_format($pendingOrders) ?></div>
            <div class="stat-sub <?= $pendingOrders > 0 ? 'down' : 'up' ?>">
                <?= number_format($inProdOrders) ?> in production
            </div>
        </div>
        <div class="stat-icon bg-amber"><i class="bi bi-hourglass-split"></i></div>
    </div>
    <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Completed</div>
            <div class="stat-value"><?= number_format($completedOrders) ?></div>
            <div class="stat-sub up">Closed orders</div>
        </div>
        <div class="stat-icon bg-green"><i class="bi bi-check2-circle"></i></div>
    </div>
    <?php if ($isAdminRole): ?>
    <a href="<?= BASE_URL ?>pages/production.php?site_clearance=pending" class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Site Clearance Pending</div>
            <div class="stat-value"><?= number_format($siteClearancePending) ?></div>
            <div class="stat-sub <?= $siteClearancePending > 0 ? 'down' : 'up' ?>">Active orders · View list</div>
        </div>
        <div class="stat-icon bg-amber"><i class="bi bi-clipboard2-check"></i></div>
    </a>
    <?php endif; ?>
    <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Dispatch This Month</div>
            <div class="stat-value"><?= number_format($dispatchThisMonth) ?></div>
            <div class="stat-sub"><?= date('M Y') ?></div>
        </div>
        <div class="stat-icon bg-cyan"><i class="bi bi-truck"></i></div>
    </div>
    <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Dispatch Overdue</div>
            <div class="stat-value"><?= number_format($dispatchOverdue) ?></div>
            <div class="stat-sub <?= $dispatchOverdue > 0 ? 'down' : 'up' ?>">
                <?= number_format($dispatchUpcoming) ?> due in 7 days
            </div>
        </div>
        <div class="stat-icon bg-red"><i class="bi bi-exclamation-triangle"></i></div>
    </div>
</div>

<div class="lms-card fade-in mb-3">
    <div class="lms-card-header">
        <div class="lms-card-title"><i class="bi bi-pie-chart-fill text-red"></i> Order status mix</div>
        <span class="small" style="color: var(--text-muted);"><?= number_format($totalOrders) ?> total</span>
    </div>
    <div class="lms-card-body">
        <div class="pd-mix-bar">
            <span class="p" style="width:<?= $pPct ?>%"></span>
            <span class="i" style="width:<?= $iPct ?>%"></span>
            <span class="c" style="width:<?= $cPct ?>%"></span>
        </div>
        <div class="pd-legend">
            <span><i style="background:#f59e0b"></i>Pending <?= number_format($pendingOrders) ?></span>
            <span><i style="background:#3b82f6"></i>In Production <?= number_format($inProdOrders) ?></span>
            <span><i style="background:#10b981"></i>Completed <?= number_format($completedOrders) ?></span>
        </div>
    </div>
</div>

<div class="row g-3 mb-3 fade-in">
    <div class="col-lg-7">
        <div class="lms-card h-100">
            <div class="lms-card-header">
                <div class="lms-card-title"><i class="bi bi-bar-chart-fill text-red"></i> Stage entry progress</div>
                <span class="small" style="color: var(--text-muted);"><?= number_format($activeOrderCount) ?> active</span>
            </div>
            <div class="lms-card-body" style="max-height: 520px; overflow: auto;">
                <?php if ($activeOrderCount <= 0): ?>
                    <div class="small" style="color: var(--text-muted);">No active production orders.</div>
                <?php else: ?>
                    <?php foreach ($stagePending as $st): ?>
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                <div class="fw-semibold text-truncate" style="color: var(--text-primary);" title="<?= htmlspecialchars($st['label']) ?>">
                                    <?= htmlspecialchars($st['label']) ?>
                                </div>
                                <div class="small text-nowrap" style="color: var(--text-muted);">
                                    <?= (int) $st['entered'] ?>/<?= (int) $activeOrderCount ?>
                                    ·
                                    <span class="<?= $st['pending'] > 0 ? 'text-danger' : 'text-success' ?> fw-bold">
                                        <?= $st['pending'] > 0 ? ((int) $st['pending'] . ' left') : 'OK' ?>
                                    </span>
                                </div>
                            </div>
                            <div class="pd-stage-track">
                                <div class="pd-stage-fill<?= $st['pct'] < 40 ? ' is-low' : '' ?>" style="width:<?= (int) $st['pct'] ?>%"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="lms-card mb-3">
            <div class="lms-card-header">
                <div class="lms-card-title"><i class="bi bi-alarm-fill text-red"></i> Dispatch overdue</div>
                <span class="badge bg-danger"><?= count($overdueList) ?></span>
            </div>
            <div class="lms-card-body">
                <?php if (!$overdueList): ?>
                    <div class="small" style="color: var(--text-muted);">No overdue dispatches.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="pd-table">
                            <thead>
                                <tr>
                                    <th>Project</th>
                                    <th>Dispatch</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($overdueList as $row): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-semibold"><?= htmlspecialchars($row['project_no']) ?></div>
                                            <div class="small text-truncate" style="color: var(--text-muted); max-width:160px;">
                                                <?= htmlspecialchars($row['project_name']) ?>
                                            </div>
                                        </td>
                                        <td class="text-danger fw-semibold">
                                            <?= date('d M Y', strtotime($row['dispatch_date'])) ?>
                                        </td>
                                        <td class="text-end">
                                            <a class="btn-lms btn-lms-ghost btn-lms-sm" href="<?= BASE_URL ?>pages/production.php?q=<?= urlencode($row['project_no']) ?>">Open</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="lms-card">
            <div class="lms-card-header">
                <div class="lms-card-title"><i class="bi bi-calendar2-week text-red"></i> Upcoming dispatch (14 days)</div>
                <span class="badge bg-primary"><?= count($upcomingList) ?></span>
            </div>
            <div class="lms-card-body">
                <?php if (!$upcomingList): ?>
                    <div class="small" style="color: var(--text-muted);">No upcoming dispatches.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="pd-table">
                            <thead>
                                <tr>
                                    <th>Project</th>
                                    <th>Date</th>
                                    <th>Qty</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($upcomingList as $row): ?>
                                    <tr>
                                        <td>
                                            <a href="<?= BASE_URL ?>pages/production.php?q=<?= urlencode($row['project_no']) ?>" class="fw-semibold text-decoration-none">
                                                <?= htmlspecialchars($row['project_no']) ?>
                                            </a>
                                            <div class="small text-truncate" style="color: var(--text-muted); max-width:160px;">
                                                <?= htmlspecialchars($row['project_name']) ?>
                                            </div>
                                        </td>
                                        <td><?= date('d M', strtotime($row['dispatch_date'])) ?></td>
                                        <td><?= (int) $row['total_window_qty'] ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="lms-card fade-in mb-3">
    <div class="lms-card-header">
        <div class="lms-card-title"><i class="bi bi-clock-history text-red"></i> Recent production orders</div>
        <a href="<?= BASE_URL ?>pages/production.php" class="btn-lms btn-lms-ghost btn-lms-sm">View all</a>
    </div>
    <div class="lms-card-body">
        <?php if (!$recentOrders): ?>
            <div class="small" style="color: var(--text-muted);">No production orders yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="pd-table">
                    <thead>
                        <tr>
                            <th>Project No</th>
                            <th>Name</th>
                            <th>Lead</th>
                            <th>Site</th>
                            <th>Windows</th>
                            <th>Start</th>
                            <th>Dispatch</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentOrders as $o):
                            $badge = match ($o['status']) {
                                'Pending' => 'pending',
                                'In Production' => 'progress',
                                'Completed' => 'done',
                                default => 'other',
                            };
                            ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($o['project_no']) ?></td>
                                <td><?= htmlspecialchars($o['project_name']) ?></td>
                                <td><?= htmlspecialchars(trim((string) ($o['lead_name'] ?? '')) ?: '—') ?></td>
                                <td><?= htmlspecialchars(trim((string) ($o['site_type_name'] ?? '')) ?: '—') ?></td>
                                <td><?= (int) $o['total_window_qty'] ?></td>
                                <td><?= !empty($o['start_date']) ? date('d M Y', strtotime($o['start_date'])) : '—' ?></td>
                                <td><?= !empty($o['dispatch_date']) ? date('d M Y', strtotime($o['dispatch_date'])) : '—' ?></td>
                                <td><span class="pd-badge <?= $badge ?>"><?= htmlspecialchars($o['status']) ?></span></td>
                                <td class="text-end">
                                    <a class="btn-lms btn-lms-ghost btn-lms-sm" href="<?= BASE_URL ?>pages/production.php?q=<?= urlencode($o['project_no']) ?>">Open</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
