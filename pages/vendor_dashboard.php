<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

$operations = [
    'NikleCrome' => 'Nikle Crome',
    'RoseGold'   => 'Rose Gold',
    'Antique'    => 'Antique',
    'Black'      => 'Black',
    'Anodizing'  => 'Anodizing',
    'PVD'        => 'PVD',
];

// Get vendor-wise stock ledger
$vendorStockQuery = "
    SELECT 
        v.id as vendor_id,
        v.vendor_name,
        COUNT(DISTINCT ma.id) as total_allocations,
        COALESCE(SUM(ma.allocated_qty), 0) as total_allocated,
        COALESCE(SUM(CASE WHEN ma.status = 'Allocated' THEN ma.allocated_qty ELSE 0 END), 0) as pending_allocation,
        COALESCE(SUM(mi.ok_qty), 0) as total_ok_qty,
        COALESCE(SUM(mi.rejection_qty), 0) as total_rejection_qty,
        COALESCE(SUM(mr.reallocated_qty), 0) as reallocated_qty,
        (COALESCE(SUM(mi.ok_qty), 0) - COALESCE(SUM(mr.reallocated_qty), 0)) as available_stock
    FROM vendors v
    LEFT JOIN material_allocations ma ON v.id = ma.vendor_id
    LEFT JOIN material_inwards mi ON ma.id = mi.allocation_id
    LEFT JOIN material_reallocations mr ON mi.id = mr.from_inward_id
    GROUP BY v.id, v.vendor_name
    HAVING total_allocated > 0 OR total_ok_qty > 0
    ORDER BY v.vendor_name ASC
";
$vendorStocks = $pdo->query($vendorStockQuery)->fetchAll();

// Get vendor-wise operation breakdown
$vendorOperationQuery = "
    SELECT 
        v.id as vendor_id,
        v.vendor_name,
        ma.operation,
        COUNT(DISTINCT ma.id) as allocation_count,
        SUM(ma.allocated_qty) as allocated_qty,
        COALESCE(SUM(mi.ok_qty), 0) as ok_qty,
        COALESCE(SUM(mi.rejection_qty), 0) as rejection_qty
    FROM vendors v
    JOIN material_allocations ma ON v.id = ma.vendor_id
    LEFT JOIN material_inwards mi ON ma.id = mi.allocation_id
    GROUP BY v.id, v.vendor_name, ma.operation
    ORDER BY v.vendor_name, ma.operation
";
$vendorOperations = $pdo->query($vendorOperationQuery)->fetchAll();

// Re-allocation totals by vendor-operation (precomputed to avoid per-row queries)
$reallocByOpQuery = "
    SELECT
        ma.vendor_id,
        ma.operation,
        COALESCE(SUM(mr.reallocated_qty), 0) as reallocated_qty
    FROM material_allocations ma
    JOIN material_inwards mi ON ma.id = mi.allocation_id
    JOIN material_reallocations mr ON mi.id = mr.from_inward_id
    GROUP BY ma.vendor_id, ma.operation
";
$reallocByOpRows = $pdo->query($reallocByOpQuery)->fetchAll();
$reallocByVendorOp = [];
foreach ($reallocByOpRows as $rr) {
    $key = $rr['vendor_id'] . '|' . $rr['operation'];
    $reallocByVendorOp[$key] = (int)$rr['reallocated_qty'];
}

// Group operations by vendor
$vendorOpsGrouped = [];
foreach ($vendorOperations as $vo) {
    if (!isset($vendorOpsGrouped[$vo['vendor_id']])) {
        $vendorOpsGrouped[$vo['vendor_id']] = [];
    }
    $vendorOpsGrouped[$vo['vendor_id']][] = $vo;
}

$summaryActiveVendors = count($vendorStocks);
$summaryAllocated = (int)array_sum(array_column($vendorStocks, 'total_allocated'));
$summaryOkQty = (int)array_sum(array_column($vendorStocks, 'total_ok_qty'));
$summaryAvailable = (int)array_sum(array_column($vendorStocks, 'available_stock'));
$summaryRejected = (int)array_sum(array_column($vendorStocks, 'total_rejection_qty'));
$summaryPending = (int)array_sum(array_column($vendorStocks, 'pending_allocation'));
$overallRejectionRate = ($summaryOkQty + $summaryRejected) > 0 ? (($summaryRejected / ($summaryOkQty + $summaryRejected)) * 100) : 0;

include '../includes/header.php';
?>

<div class="vendor-dashboard-wrap">
    <div class="vendor-hero mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <div class="d-inline-flex align-items-center vendor-live-pill mb-2">
                    <span class="live-dot"></span>Live Vendor Insights
                </div>
                <h4 class="mb-1 fw-bold text-white"><i class="bi bi-building-check me-2"></i>Vendor Command Dashboard</h4>
                <p class="mb-0 text-white-50 small">Stock movement, allocation health, operation output, and re-allocation control</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button onclick="window.print()" class="btn btn-light btn-sm fw-semibold"><i class="bi bi-printer me-2"></i>Print</button>
                <button onclick="exportToExcel()" class="btn btn-danger btn-sm fw-semibold"><i class="bi bi-file-earmark-excel me-2"></i>Export Excel</button>
            </div>
        </div>
        <div class="vendor-hero-strip mt-3">
            <div class="vendor-hero-chip">
                <div class="label">Active Vendors</div>
                <div class="value"><?php echo $summaryActiveVendors; ?></div>
            </div>
            <div class="vendor-hero-chip">
                <div class="label">Allocated</div>
                <div class="value"><?php echo number_format($summaryAllocated); ?></div>
            </div>
            <div class="vendor-hero-chip">
                <div class="label">Available</div>
                <div class="value"><?php echo number_format($summaryAvailable); ?></div>
            </div>
            <div class="vendor-hero-chip">
                <div class="label">Rejection Rate</div>
                <div class="value"><?php echo number_format($overallRejectionRate, 1); ?>%</div>
            </div>
        </div>
    </div>

    <!-- Summary Cards -->
    <div class="row g-2 mb-3">
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm vendor-summary-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="text-muted small fw-semibold text-uppercase">Active Vendors</div>
                            <div class="display-6 text-danger mb-0"><?php echo $summaryActiveVendors; ?></div>
                        </div>
                        <div class="vendor-kpi-icon bg-danger-subtle text-danger"><i class="bi bi-building"></i></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm vendor-summary-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="text-muted small fw-semibold text-uppercase">Total Allocated</div>
                            <div class="display-6 text-warning mb-0"><?php echo number_format($summaryAllocated); ?></div>
                        </div>
                        <div class="vendor-kpi-icon bg-warning-subtle text-warning"><i class="bi bi-box-arrow-up"></i></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm vendor-summary-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="text-muted small fw-semibold text-uppercase">Total OK Qty</div>
                            <div class="display-6 text-success mb-0"><?php echo number_format($summaryOkQty); ?></div>
                        </div>
                        <div class="vendor-kpi-icon bg-success-subtle text-success"><i class="bi bi-patch-check"></i></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm vendor-summary-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="text-muted small fw-semibold text-uppercase">Available Stock</div>
                            <div class="display-6 text-primary mb-0"><?php echo number_format($summaryAvailable); ?></div>
                        </div>
                        <div class="vendor-kpi-icon bg-primary-subtle text-primary"><i class="bi bi-boxes"></i></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-2 mb-3">
        <div class="col-md-6 col-lg-4">
            <div class="card border-0 shadow-sm vendor-mini-kpi h-100">
                <div class="card-body">
                    <div class="small text-muted mb-1">Pending Allocation (Overall)</div>
                    <div class="fs-4 fw-bold text-warning"><?php echo number_format($summaryPending); ?> <span class="fs-6 fw-medium text-muted">pcs</span></div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-lg-4">
            <div class="card border-0 shadow-sm vendor-mini-kpi h-100">
                <div class="card-body">
                    <div class="small text-muted mb-1">Rejection Qty (Overall)</div>
                    <div class="fs-4 fw-bold text-danger"><?php echo number_format($summaryRejected); ?> <span class="fs-6 fw-medium text-muted">pcs</span></div>
                </div>
            </div>
        </div>
        <div class="col-md-12 col-lg-4">
            <div class="card border-0 shadow-sm vendor-mini-kpi h-100">
                <div class="card-body">
                    <div class="small text-muted mb-1 d-flex justify-content-between">
                        <span>Overall Rejection Rate</span>
                        <span class="fw-semibold"><?php echo number_format($overallRejectionRate, 1); ?>%</span>
                    </div>
                    <div class="progress vendor-progress">
                        <div class="progress-bar bg-danger" role="progressbar" style="width: <?php echo min(100, round($overallRejectionRate)); ?>%"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm vendor-toolbar mb-3">
        <div class="card-body py-3">
            <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
                <div class="d-flex align-items-center gap-2 text-muted small fw-semibold">
                    <i class="bi bi-funnel"></i>
                    Quick vendor search
                </div>
                <div class="vendor-search-wrap">
                    <i class="bi bi-search"></i>
                    <input type="text" id="vendorSearchInput" class="form-control form-control-sm" placeholder="Search by vendor or operation">
                </div>
            </div>
        </div>
    </div>

    <!-- Vendor Stock Cards -->
    <div class="row g-2 mb-3" id="vendorStockCards">
    <?php foreach ($vendorStocks as $vendor): ?>
        <?php $vendorEfficiency = ((int)$vendor['total_allocated'] > 0) ? min(100, round(((int)$vendor['total_ok_qty'] / (int)$vendor['total_allocated']) * 100)) : 0; ?>
        <div class="col-md-6 col-xl-4 vendor-card-col" data-vendor-name="<?php echo strtolower(htmlspecialchars($vendor['vendor_name'])); ?>">
            <div class="card border-0 shadow-sm h-100 vendor-stock-card">
                <div class="card-header pb-2">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <h6 class="mb-0 fw-bold text-truncate">
                            <i class="bi bi-building-gear me-2 text-danger"></i>
                            <?php echo htmlspecialchars($vendor['vendor_name']); ?>
                        </h6>
                        <span class="badge text-bg-light border">Eff. <?php echo $vendorEfficiency; ?>%</span>
                    </div>
                </div>
                <div class="card-body pt-1">
                    <div class="row g-2 mb-3 vendor-kpi-grid">
                        <div class="col-6">
                            <div class="vendor-mini-box">
                                <div class="small text-muted">Allocated</div>
                                <div class="fw-bold fs-5"><?php echo (int)$vendor['total_allocated']; ?></div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="vendor-mini-box">
                                <div class="small text-muted">Pending</div>
                                <div class="fw-bold fs-5 text-warning"><?php echo (int)$vendor['pending_allocation']; ?></div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="vendor-mini-box">
                                <div class="small text-muted">OK Qty</div>
                                <div class="fw-bold fs-5 text-success"><?php echo (int)$vendor['total_ok_qty']; ?></div>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="vendor-mini-box">
                                <div class="small text-muted">Rejection</div>
                                <div class="fw-bold fs-5 text-danger"><?php echo (int)$vendor['total_rejection_qty']; ?></div>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <div class="d-flex justify-content-between small mb-1 text-muted">
                            <span>Execution Efficiency</span>
                            <span><?php echo $vendorEfficiency; ?>%</span>
                        </div>
                        <div class="progress vendor-progress">
                            <div class="progress-bar bg-success" role="progressbar" style="width: <?php echo $vendorEfficiency; ?>%"></div>
                        </div>
                    </div>

                    <?php if (isset($vendorOpsGrouped[$vendor['vendor_id']])): ?>
                    <div class="border-top pt-3">
                        <div class="small text-muted fw-semibold mb-2">Operations:</div>
                        <div class="vendor-ops-list">
                            <?php foreach ($vendorOpsGrouped[$vendor['vendor_id']] as $op): ?>
                            <div class="vendor-op-pill">
                                <span class="op-name"><?php echo htmlspecialchars($operations[$op['operation']] ?? $op['operation']); ?></span>
                                <span class="op-ok">OK: <?php echo (int)$op['ok_qty']; ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="border-top mt-3 pt-2">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="small text-muted">Available Stock</span>
                            <span class="fw-bold text-danger fs-5"><?php echo (int)$vendor['available_stock']; ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>

    <?php if (empty($vendorStocks)): ?>
        <div class="col-12">
            <div class="card border-0 shadow-sm">
                <div class="card-body text-center py-5">
                    <i class="bi bi-building-gear display-1 text-muted opacity-50"></i>
                    <p class="text-muted mt-3">No vendor allocations found. Start allocating materials to vendors.</p>
                </div>
            </div>
        </div>
    <?php endif; ?>
    </div>

    <!-- Detailed Vendor Stock Ledger Table -->
    <div class="card border-0 shadow-sm vendor-ledger-card">
        <div class="card-header bg-transparent py-3">
            <h6 class="mb-0 fw-bold"><i class="bi bi-table me-2 text-danger"></i>Vendor Stock Ledger (Detailed)</h6>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="vendorLedgerTable">
                    <thead class="bg-light">
                        <tr>
                            <th class="ps-3">Vendor</th>
                            <th>Operation</th>
                            <th class="text-end">Allocated</th>
                            <th class="text-end">Pending</th>
                            <th class="text-end text-success">OK Qty</th>
                            <th class="text-end text-danger">Rejection</th>
                            <th class="text-end">Re-Allocated</th>
                            <th class="text-end pe-3">Available</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($vendorOperations as $vo): ?>
                        <?php
                        $reallocKey = $vo['vendor_id'] . '|' . $vo['operation'];
                        $reallocated = isset($reallocByVendorOp[$reallocKey]) ? (int)$reallocByVendorOp[$reallocKey] : 0;
                        $available = max(0, (int)$vo['ok_qty'] - $reallocated);
                        $pending = $vo['allocated_qty'] - $vo['ok_qty'] - $vo['rejection_qty'];
                        ?>
                        <tr class="vendor-ledger-row">
                            <td class="ps-3 fw-medium"><?php echo htmlspecialchars($vo['vendor_name']); ?></td>
                            <td><?php echo htmlspecialchars($operations[$vo['operation']] ?? $vo['operation']); ?></td>
                            <td class="text-end"><?php echo (int)$vo['allocated_qty']; ?></td>
                            <td class="text-end text-warning"><?php echo max(0, $pending); ?></td>
                            <td class="text-end text-success fw-bold"><?php echo (int)$vo['ok_qty']; ?></td>
                            <td class="text-end text-danger"><?php echo (int)$vo['rejection_qty']; ?></td>
                            <td class="text-end"><?php echo $reallocated; ?></td>
                            <td class="text-end pe-3 fw-bold text-danger"><?php echo $available; ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($vendorOperations)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">
                                No vendor operations found.
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function exportToExcel() {
    const table = document.getElementById('vendorLedgerTable');
    let csv = [];
    
    // Get headers
    const headers = [];
    table.querySelectorAll('thead th').forEach(th => {
        headers.push(th.textContent.trim());
    });
    csv.push(headers.join(','));
    
    // Get rows
    table.querySelectorAll('tbody tr').forEach(tr => {
        const row = [];
        tr.querySelectorAll('td').forEach(td => {
            row.push('"' + td.textContent.trim().replace(/"/g, '""') + '"');
        });
        csv.push(row.join(','));
    });
    
    // Create download
    const csvContent = csv.join('\n');
    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    const url = URL.createObjectURL(blob);
    link.setAttribute('href', url);
    link.setAttribute('download', 'vendor_stock_ledger_' + new Date().toISOString().split('T')[0] + '.csv');
    link.style.visibility = 'hidden';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('vendorSearchInput');
    if (!searchInput) return;

    const cardCols = document.querySelectorAll('.vendor-card-col');
    const tableRows = document.querySelectorAll('#vendorLedgerTable tbody tr.vendor-ledger-row');

    function applyVendorFilter() {
        const q = searchInput.value.trim().toLowerCase();

        cardCols.forEach(function(col) {
            const text = col.textContent.toLowerCase();
            col.style.display = !q || text.indexOf(q) !== -1 ? '' : 'none';
        });

        tableRows.forEach(function(row) {
            const text = row.textContent.toLowerCase();
            row.style.display = !q || text.indexOf(q) !== -1 ? '' : 'none';
        });
    }

    searchInput.addEventListener('input', applyVendorFilter);
});
</script>



<?php include '../includes/footer.php'; ?>
