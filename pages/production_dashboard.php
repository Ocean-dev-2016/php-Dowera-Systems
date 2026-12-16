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

$isAdminRole = in_array((string) ($_SESSION['role_slug'] ?? ''), ['super_admin', 'admin'], true);
if (!$isAdminRole || !can('production', 'view')) {
    setFlash('danger', 'Access denied. Only admin can view the Production Dashboard.');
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

$poActive = "COALESCE(is_active, 1) = 1";
$totalOrders = (int) $pdo->query("SELECT COUNT(*) FROM production_orders WHERE $poActive")->fetchColumn();
$pendingOrders = (int) $pdo->query("SELECT COUNT(*) FROM production_orders WHERE $poActive AND status = 'Pending'")->fetchColumn();
$inProdOrders = (int) $pdo->query("SELECT COUNT(*) FROM production_orders WHERE $poActive AND status = 'In Production'")->fetchColumn();
$completedOrders = (int) $pdo->query("SELECT COUNT(*) FROM production_orders WHERE $poActive AND status = 'Completed'")->fetchColumn();
$totalWindows = (int) $pdo->query("SELECT COALESCE(SUM(total_window_qty), 0) FROM production_orders WHERE $poActive")->fetchColumn();
$siteClearancePending = (int) $pdo->query("SELECT COUNT(*) FROM production_orders WHERE $poActive AND COALESCE(site_clearance, 0) = 0 AND status <> 'Completed'")->fetchColumn();

$today = date('Y-m-d');
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$dispatchThisMonth = (int) $pdo->query("
    SELECT COUNT(*) FROM production_orders
    WHERE $poActive
      AND dispatch_date BETWEEN " . $pdo->quote($monthStart) . " AND " . $pdo->quote($monthEnd) . "
")->fetchColumn();
$dispatchOverdue = (int) $pdo->query("
    SELECT COUNT(*) FROM production_orders
    WHERE $poActive
      AND status <> 'Completed'
      AND dispatch_date IS NOT NULL
      AND dispatch_date < " . $pdo->quote($today) . "
")->fetchColumn();
$dispatchUpcoming = (int) $pdo->query("
    SELECT COUNT(*) FROM production_orders
    WHERE $poActive
      AND status <> 'Completed'
      AND dispatch_date IS NOT NULL
      AND dispatch_date BETWEEN " . $pdo->quote($today) . " AND DATE_ADD(" . $pdo->quote($today) . ", INTERVAL 7 DAY)
")->fetchColumn();

// Stage-wise: orders missing entry
$stagePending = [];
$typeKeys = array_keys($planningLabels);
$ph = implode(',', array_map(static fn($t) => $pdo->quote($t), $typeKeys));
$activeOrderCount = (int) $pdo->query("SELECT COUNT(*) FROM production_orders WHERE $poActive AND status <> 'Completed'")->fetchColumn();
$enteredByType = [];
try {
    $rows = $pdo->query("
        SELECT pop.planning_type, COUNT(DISTINCT pop.production_order_id) AS cnt
        FROM production_order_planning pop
        INNER JOIN production_orders po ON po.id = pop.production_order_id
        WHERE COALESCE(po.is_active, 1) = 1
          AND po.status <> 'Completed'
          AND pop.planning_type IN ($ph)
          AND pop.status_id IS NOT NULL
        GROUP BY pop.planning_type
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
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
$upcomingList = $pdo->query("
    SELECT po.id, po.project_no, po.project_name, po.lead_name, po.dispatch_date, po.status, po.total_window_qty,
           st.site_type_name
    FROM production_orders po
    LEFT JOIN site_types st ON st.id = po.site_type_id
    WHERE COALESCE(po.is_active, 1) = 1
      AND po.status <> 'Completed'
      AND po.dispatch_date IS NOT NULL
      AND po.dispatch_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 14 DAY)
    ORDER BY po.dispatch_date ASC
    LIMIT 12
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// Overdue dispatches
$overdueList = $pdo->query("
    SELECT po.id, po.project_no, po.project_name, po.lead_name, po.dispatch_date, po.status, po.total_window_qty
    FROM production_orders po
    WHERE COALESCE(po.is_active, 1) = 1
      AND po.status <> 'Completed'
      AND po.dispatch_date IS NOT NULL
      AND po.dispatch_date < CURDATE()
    ORDER BY po.dispatch_date ASC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// Recent orders
$recentOrders = $pdo->query("
    SELECT po.id, po.project_no, po.project_name, po.lead_name, po.status, po.start_date, po.dispatch_date,
           po.total_window_qty, po.created_at, st.site_type_name
    FROM production_orders po
    LEFT JOIN site_types st ON st.id = po.site_type_id
    WHERE COALESCE(po.is_active, 1) = 1
    ORDER BY po.id DESC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC) ?: [];

// Status distribution for simple bars
$statusDist = [
    'Pending' => $pendingOrders,
    'In Production' => $inProdOrders,
    'Completed' => $completedOrders,
];

include dirname(__DIR__) . '/includes/header.php';
?>

<style>
.pd-wrap { max-width: 1400px; }
.pd-hero {
    border-radius: 18px;
    padding: 1.35rem 1.5rem;
    margin-bottom: 1.25rem;
    background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 48%, #0ea5e9 140%);
    border: 1px solid rgba(255,255,255,.08);
    color: #fff;
}
.pd-hero h4 { margin: 0; font-weight: 700; letter-spacing: -.02em; }
.pd-hero p { margin: .35rem 0 0; opacity: .78; font-size: .92rem; }
.pd-kpi-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: .85rem;
    margin-bottom: 1.25rem;
}
.pd-kpi {
    border-radius: 14px;
    padding: 1rem 1.05rem;
    background: var(--lms-card-bg, #fff);
    border: 1px solid rgba(15,23,42,.08);
    box-shadow: 0 8px 24px rgba(15,23,42,.05);
    transition: transform .2s ease, box-shadow .2s ease;
}
.pd-kpi:hover { transform: translateY(-3px); box-shadow: 0 14px 28px rgba(15,23,42,.1); }
.pd-kpi .label { font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; color: #64748b; font-weight: 700; }
.pd-kpi .value { font-size: 1.75rem; font-weight: 750; line-height: 1.15; margin-top: .2rem; color: #0f172a; }
.pd-kpi .sub { font-size: .78rem; color: #64748b; margin-top: .25rem; }
.pd-kpi.warn .value { color: #b45309; }
.pd-kpi.danger .value { color: #dc2626; }
.pd-kpi.ok .value { color: #059669; }
.pd-kpi.info .value { color: #0369a1; }
.pd-panel {
    border-radius: 16px;
    background: var(--lms-card-bg, #fff);
    border: 1px solid rgba(15,23,42,.08);
    box-shadow: 0 8px 24px rgba(15,23,42,.05);
    margin-bottom: 1.15rem;
    overflow: hidden;
}
.pd-panel-h {
    display: flex; align-items: center; justify-content: space-between; gap: .75rem;
    padding: .9rem 1.1rem; border-bottom: 1px solid rgba(15,23,42,.06);
}
.pd-panel-h h6 { margin: 0; font-weight: 700; color: #0f172a; }
.pd-panel-b { padding: 1rem 1.1rem; }
.pd-stage-row {
    display: grid;
    grid-template-columns: minmax(140px, 1.2fr) 90px 1fr 52px;
    gap: .65rem;
    align-items: center;
    padding: .45rem 0;
    border-bottom: 1px solid rgba(15,23,42,.05);
    font-size: .88rem;
}
.pd-stage-row:last-child { border-bottom: 0; }
.pd-bar {
    height: 8px; border-radius: 99px; background: #e2e8f0; overflow: hidden;
}
.pd-bar > span {
    display: block; height: 100%; border-radius: 99px;
    background: linear-gradient(90deg, #0ea5e9, #0369a1);
}
.pd-bar.is-low > span { background: linear-gradient(90deg, #f59e0b, #dc2626); }
.pd-table { width: 100%; font-size: .88rem; }
.pd-table th {
    font-size: .7rem; text-transform: uppercase; letter-spacing: .05em;
    color: #64748b; font-weight: 700; border-bottom: 1px solid rgba(15,23,42,.08);
    padding: .45rem .35rem; white-space: nowrap;
}
.pd-table td { padding: .55rem .35rem; border-bottom: 1px solid rgba(15,23,42,.05); vertical-align: middle; }
.pd-badge {
    display: inline-flex; align-items: center; border-radius: 999px;
    padding: .15rem .55rem; font-size: .72rem; font-weight: 700;
}
.pd-badge.pending { background: #fef3c7; color: #92400e; }
.pd-badge.progress { background: #dbeafe; color: #1e40af; }
.pd-badge.done { background: #d1fae5; color: #065f46; }
.pd-badge.other { background: #f1f5f9; color: #475569; }
.pd-dist {
    display: flex; height: 12px; border-radius: 99px; overflow: hidden; background: #e2e8f0; margin: .75rem 0 1rem;
}
.pd-dist span { display: block; height: 100%; }
.pd-dist .p { background: #f59e0b; }
.pd-dist .i { background: #3b82f6; }
.pd-dist .c { background: #10b981; }
.pd-legend { display: flex; flex-wrap: wrap; gap: .75rem 1.25rem; font-size: .8rem; color: #64748b; }
.pd-legend i { display: inline-block; width: 10px; height: 10px; border-radius: 3px; margin-right: .35rem; }
@media (max-width: 768px) {
    .pd-stage-row { grid-template-columns: 1fr; gap: .25rem; }
}
</style>

<div class="pd-wrap fade-in">
    <div class="pd-hero d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <h4><i class="bi bi-speedometer2 me-2"></i>Production Dashboard</h4>
            <p>Admin overview — orders, stage entry, dispatch & site clearance</p>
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
        <div class="pd-kpi info">
            <div class="label">Total Orders</div>
            <div class="value"><?= number_format($totalOrders) ?></div>
            <div class="sub"><?= number_format($totalWindows) ?> windows</div>
        </div>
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
        <div class="pd-kpi warn">
            <div class="label">Site Clearance Pending</div>
            <div class="value"><?= number_format($siteClearancePending) ?></div>
            <div class="sub">Active orders</div>
        </div>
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
