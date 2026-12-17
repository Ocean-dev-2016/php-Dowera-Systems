<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();
ensureProductionPermissions($pdo);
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
if ((!$isAdminRole && !$isSalesLead && !$isPlanningStaff) || !can('production', 'view')) {
    setFlash('danger', 'Access denied.');
    redirect('pages/production.php');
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
    )";
    $scopeParams = [$salesUid, $salesName, $salesName, $salesUser, $salesUser];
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
?>

<style>
.pd-wrap { max-width: 1400px; color: var(--text-primary); }
.pd-hero {
    border-radius: 18px;
    padding: 1.35rem 1.5rem;
    margin-bottom: 1.25rem;
    background: linear-gradient(135deg, #1a0000 0%, #3b0a0a 45%, #7f1d1d 120%);
    border: 1px solid rgba(255,255,255,.1);
    color: #fff;
    box-shadow: var(--shadow-card);
}
.pd-hero h4 { margin: 0; font-weight: 700; letter-spacing: -.02em; color: #fff; }
.pd-hero p { margin: .35rem 0 0; opacity: .78; font-size: .92rem; color: rgba(255,255,255,.85); }
.pd-hero .btn-light {
    background: rgba(255,255,255,.95);
    border-color: transparent;
    color: #1a1a2e;
}
.pd-hero .btn-light:hover {
    background: #fff;
    color: #CC0000;
}
.pd-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: .85rem;
    margin-bottom: 1.25rem;
}
.pd-kpi {
    border-radius: 14px;
    padding: 1rem 1.05rem;
    background: var(--bg-card);
    border: 1px solid var(--border);
    box-shadow: var(--shadow-card);
    transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease;
}
.pd-kpi:hover {
    transform: translateY(-3px);
    box-shadow: var(--shadow-hover);
    border-color: var(--border-hover);
}
.pd-kpi .label {
    font-size: .72rem;
    text-transform: uppercase;
    letter-spacing: .06em;
    color: var(--text-muted);
    font-weight: 700;
}
.pd-kpi .value {
    font-size: 1.75rem;
    font-weight: 750;
    line-height: 1.15;
    margin-top: .2rem;
    color: var(--text-primary);
}
.pd-kpi .sub { font-size: .78rem; color: var(--text-muted); margin-top: .25rem; }
.pd-kpi.warn .value { color: #f59e0b; }
.pd-kpi.danger .value { color: #f87171; }
.pd-kpi.ok .value { color: #4ade80; }
.pd-kpi.info .value { color: #38bdf8; }
.pd-panel {
    border-radius: 16px;
    background: var(--bg-card);
    border: 1px solid var(--border);
    box-shadow: var(--shadow-card);
    margin-bottom: 1.15rem;
    overflow: hidden;
    color: var(--text-primary);
}
.pd-panel-h {
    display: flex; align-items: center; justify-content: space-between; gap: .75rem;
    padding: .9rem 1.1rem;
    border-bottom: 1px solid var(--border);
    background: var(--bg-card-alt);
}
.pd-panel-h h6 { margin: 0; font-weight: 700; color: var(--text-primary); }
.pd-panel-b { padding: 1rem 1.1rem; }
.pd-stage-row {
    display: grid;
    grid-template-columns: minmax(140px, 1.2fr) 90px 1fr 52px;
    gap: .65rem;
    align-items: center;
    padding: .45rem 0;
    border-bottom: 1px solid var(--border);
    font-size: .88rem;
    color: var(--text-primary);
}
.pd-stage-row:last-child { border-bottom: 0; }
.pd-stage-row .text-muted { color: var(--text-muted) !important; }
.pd-bar {
    height: 8px; border-radius: 99px; background: var(--bg-hover); overflow: hidden;
    border: 1px solid var(--border);
}
.pd-bar > span {
    display: block; height: 100%; border-radius: 99px;
    background: linear-gradient(90deg, #0ea5e9, #0369a1);
}
.pd-bar.is-low > span { background: linear-gradient(90deg, #f59e0b, #dc2626); }
.pd-table { width: 100%; font-size: .88rem; color: var(--text-primary); }
.pd-table th {
    font-size: .7rem; text-transform: uppercase; letter-spacing: .05em;
    color: var(--text-muted); font-weight: 700;
    border-bottom: 1px solid var(--border);
    padding: .45rem .35rem; white-space: nowrap;
}
.pd-table td {
    padding: .55rem .35rem;
    border-bottom: 1px solid var(--border);
    vertical-align: middle;
    color: var(--text-primary);
}
.pd-badge {
    display: inline-flex; align-items: center; border-radius: 999px;
    padding: .15rem .55rem; font-size: .72rem; font-weight: 700;
}
.pd-badge.pending { background: rgba(245, 158, 11, .18); color: #fbbf24; }
.pd-badge.progress { background: rgba(59, 130, 246, .2); color: #93c5fd; }
.pd-badge.done { background: rgba(16, 185, 129, .18); color: #6ee7b7; }
.pd-badge.other { background: var(--bg-hover); color: var(--text-muted); }
.pd-dist {
    display: flex; height: 12px; border-radius: 99px; overflow: hidden;
    background: var(--bg-hover); margin: .75rem 0 1rem;
    border: 1px solid var(--border);
}
.pd-dist span { display: block; height: 100%; }
.pd-dist .p { background: #f59e0b; }
.pd-dist .i { background: #3b82f6; }
.pd-dist .c { background: #10b981; }
.pd-legend { display: flex; flex-wrap: wrap; gap: .75rem 1.25rem; font-size: .8rem; color: var(--text-muted); }
.pd-legend i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: .35rem; }

/* Light mode */
html[data-theme="light"] .pd-hero {
    background: linear-gradient(135deg, #7f1d1d 0%, #CC0000 48%, #ef4444 140%);
    border-color: rgba(204, 0, 0, .2);
    box-shadow: 0 10px 28px rgba(204, 0, 0, .18);
}
html[data-theme="light"] .pd-kpi.warn .value { color: #b45309; }
html[data-theme="light"] .pd-kpi.danger .value { color: #dc2626; }
html[data-theme="light"] .pd-kpi.ok .value { color: #059669; }
html[data-theme="light"] .pd-kpi.info .value { color: #0369a1; }
html[data-theme="light"] .pd-badge.pending { background: #fef3c7; color: #92400e; }
html[data-theme="light"] .pd-badge.progress { background: #dbeafe; color: #1e40af; }
html[data-theme="light"] .pd-badge.done { background: #d1fae5; color: #065f46; }
html[data-theme="light"] .pd-badge.other { background: #f1f5f9; color: #475569; }

@media (max-width: 768px) {
    .pd-stage-row { grid-template-columns: 1fr; gap: .25rem; }
}
</style>

<div class="pd-wrap fade-in">
    <div class="pd-hero d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4><i class="bi bi-speedometer2 me-2"></i>Production Dashboard</h4>
            <p><?php
                if ($isSalesLead) {
                    echo 'Your projects — orders, stage entry, dispatch & site clearance';
                } elseif ($isPlanningStaff) {
                    echo 'Production overview — orders, stage entry, dispatch & site clearance';
                } else {
                    echo 'Admin overview — orders, stage entry, dispatch & site clearance';
                }
            ?></p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= BASE_URL ?>pages/production.php" class="btn btn-light btn-sm">
                <i class="bi bi-hammer me-1"></i> Production Orders
            </a>
            <?php if (can('production', 'add')): ?>
                <a href="<?= BASE_URL ?>pages/production_order_create.php" class="btn btn-primary btn-sm">
                    <i class="bi bi-plus-lg me-1"></i> New Order
                </a>
            <?php endif; ?>
        </div>
    </div>

    <div class="pd-kpi-grid">
        <a href="<?= BASE_URL ?>pages/production.php" class="pd-kpi info" style="display:block;color:inherit;text-decoration:none;cursor:pointer;">
            <div class="label">Total Orders</div>
            <div class="value"><?= number_format($totalOrders) ?></div>
            <div class="sub"><?= number_format($totalWindows) ?> windows</div>
        </a>
        <div class="pd-kpi warn">
            <div class="label">Pending</div>
            <div class="value"><?= number_format($pendingOrders) ?></div>
            <div class="sub"><?= number_format($inProdOrders) ?> in production</div>
        </div>
        <div class="pd-kpi ok">
            <div class="label">Completed</div>
            <div class="value"><?= number_format($completedOrders) ?></div>
            <div class="sub">Closed orders</div>
        </div>
        <a href="<?= BASE_URL ?>pages/production.php?site_clearance=pending" class="pd-kpi warn text-decoration-none" style="color:inherit;">
            <div class="label">Site Clearance Pending</div>
            <div class="value"><?= number_format($siteClearancePending) ?></div>
            <div class="sub">Active orders · View list</div>
        </a>
        <div class="pd-kpi info">
            <div class="label">Dispatch This Month</div>
            <div class="value"><?= number_format($dispatchThisMonth) ?></div>
            <div class="sub"><?= date('M Y') ?></div>
        </div>
        <div class="pd-kpi danger">
            <div class="label">Dispatch Overdue</div>
            <div class="value"><?= number_format($dispatchOverdue) ?></div>
            <div class="sub"><?= number_format($dispatchUpcoming) ?> due in 7 days</div>
        </div>
    </div>

    <div class="pd-panel">
        <div class="pd-panel-h">
            <h6>Order status mix</h6>
            <span class="text-muted small"><?= number_format($totalOrders) ?> total</span>
        </div>
        <div class="pd-panel-b">
            <?php
            $sumDist = max(1, array_sum($statusDist));
            $pPct = ($statusDist['Pending'] / $sumDist) * 100;
            $iPct = ($statusDist['In Production'] / $sumDist) * 100;
            $cPct = ($statusDist['Completed'] / $sumDist) * 100;
            ?>
            <div class="pd-dist">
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

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="pd-panel">
                <div class="pd-panel-h">
                    <h6>Stage entry progress</h6>
                    <span class="text-muted small"><?= number_format($activeOrderCount) ?> active orders</span>
                </div>
                <div class="pd-panel-b" style="max-height: 520px; overflow: auto;">
                    <?php if ($activeOrderCount <= 0): ?>
                        <div class="text-muted small">No active production orders.</div>
                    <?php else: ?>
                        <?php foreach ($stagePending as $st): ?>
                            <div class="pd-stage-row">
                                <div class="fw-semibold text-truncate" title="<?= htmlspecialchars($st['label']) ?>">
                                    <?= htmlspecialchars($st['label']) ?>
                                </div>
                                <div class="text-muted small"><?= (int) $st['entered'] ?>/<?= (int) $activeOrderCount ?></div>
                                <div class="pd-bar<?= $st['pct'] < 40 ? ' is-low' : '' ?>">
                                    <span style="width:<?= (int) $st['pct'] ?>%"></span>
                                </div>
                                <div class="text-end fw-bold<?= $st['pending'] > 0 ? ' text-danger' : ' text-success' ?>">
                                    <?= $st['pending'] > 0 ? $st['pending'] . ' left' : 'OK' ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="pd-panel">
                <div class="pd-panel-h">
                    <h6>Dispatch overdue</h6>
                    <span class="badge bg-danger"><?= count($overdueList) ?></span>
                </div>
                <div class="pd-panel-b">
                    <?php if (!$overdueList): ?>
                        <div class="text-muted small">No overdue dispatches.</div>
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
                                                <div class="text-muted small text-truncate" style="max-width:160px;">
                                                    <?= htmlspecialchars($row['project_name']) ?>
                                                </div>
                                            </td>
                                            <td class="text-danger fw-semibold">
                                                <?= date('d M Y', strtotime($row['dispatch_date'])) ?>
                                            </td>
                                            <td class="text-end">
                                                <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>pages/production.php?q=<?= urlencode($row['project_no']) ?>">Open</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="pd-panel">
                <div class="pd-panel-h">
                    <h6>Upcoming dispatch (14 days)</h6>
                    <span class="badge bg-primary"><?= count($upcomingList) ?></span>
                </div>
                <div class="pd-panel-b">
                    <?php if (!$upcomingList): ?>
                        <div class="text-muted small">No upcoming dispatches.</div>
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
                                                <div class="text-muted small text-truncate" style="max-width:160px;">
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

    <div class="pd-panel">
        <div class="pd-panel-h">
            <h6>Recent production orders</h6>
            <a href="<?= BASE_URL ?>pages/production.php" class="btn btn-sm btn-outline-primary">View all</a>
        </div>
        <div class="pd-panel-b">
            <?php if (!$recentOrders): ?>
                <div class="text-muted small">No production orders yet.</div>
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
                                        <a class="btn btn-sm btn-light border" href="<?= BASE_URL ?>pages/production.php?q=<?= urlencode($o['project_no']) ?>">Open</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
