<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

if (!isset($_GET['id'])) redirect('orders.php');

$order_id = (int)$_GET['id'];
$stmt = $pdo->prepare("SELECT o.*, c.customer_name AS company_name, c.phone FROM orders o JOIN customers c ON o.customer_id = c.id WHERE o.id = ?");
$stmt->execute([$order_id]);
$order = $stmt->fetch();

if (!$order) redirect('orders.php');

$stmt = $pdo->prepare("SELECT oi.*, i.item_name, i.unit FROM order_items oi JOIN items i ON oi.item_id = i.id WHERE oi.order_id = ?");
$stmt->execute([$order_id]);
$items = $stmt->fetchAll();

$totalQty = 0;
$totalProduced = 0;
foreach ($items as $item) {
    $totalQty += $item['quantity'];
    $stmtProd = $pdo->prepare("SELECT SUM(good_qty) FROM production_logs WHERE order_item_id = ? AND stage = 'Processing'");
    $stmtProd->execute([$item['id']]);
    $totalProduced += ($stmtProd->fetchColumn() ?: 0);
}
$progress = $totalQty > 0 ? round(($totalProduced / $totalQty) * 100) : 0;

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 fade-in">
    <div>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-1">
                <li class="breadcrumb-item"><a href="orders.php" class="text-decoration-none">Orders</a></li>
                <li class="breadcrumb-item active" aria-current="page"><?php echo $order['order_no']; ?></li>
            </ol>
        </nav>
        <h4 class="fw-bold text-dark mb-0">Order #<?php echo $order['order_no']; ?></h4>
    </div>
    <div class="d-flex gap-2">
        <button onclick="window.print()" class="btn btn-outline-secondary"><i class="bi bi-printer me-2"></i>Print Job Card</button>
        <a href="production.php" class="btn btn-primary"><i class="bi bi-hammer me-2"></i>Production Entry</a>
    </div>
</div>

<div class="row g-4 fade-in">
    <!-- Order Info Card -->
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white py-3">
                <h6 class="fw-bold mb-0 text-uppercase text-muted fs-7">Customer Details</h6>
            </div>
            <div class="card-body">
                <h5 class="fw-bold text-dark mb-1"><?php echo htmlspecialchars($order['company_name']); ?></h5>
                <p class="text-muted mb-3"><i class="bi bi-telephone me-2"></i><?php echo htmlspecialchars($order['phone']); ?></p>
                
                <hr class="my-3 text-light">
                
                <div class="row g-3">
                    <div class="col-6">
                        <small class="text-muted d-block text-uppercase fs-7 fw-bold">Order Date</small>
                        <span class="fw-medium text-dark"><?php echo date('d M, Y', strtotime($order['order_date'])); ?></span>
                    </div>
                    <div class="col-6">
                        <small class="text-muted d-block text-uppercase fs-7 fw-bold">Delivery Date</small>
                        <span class="fw-medium text-danger"><?php echo $order['delivery_date'] ? date('d M, Y', strtotime($order['delivery_date'])) : '-'; ?></span>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white border-0 py-3">
                <small class="text-muted d-block text-uppercase fs-7 fw-bold mb-2">Overall Status</small>
                <div class="progress" style="height: 8px;">
                    <div class="progress-bar bg-success" role="progressbar" style="width: <?php echo $progress; ?>%"></div>
                </div>
                <div class="d-flex justify-content-between mt-1">
                    <small class="text-muted"><?php echo $order['status']; ?></small>
                    <small class="fw-bold text-success"><?php echo $progress; ?>% Completed</small>
                </div>
            </div>
        </div>
    </div>

    <!-- Timeline / Stages -->
    <div class="col-md-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white py-3">
                <h6 class="fw-bold mb-0 text-uppercase text-muted fs-7">Production Line Items</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table align-middle mb-0 text-nowrap">
                        <thead class="bg-light text-secondary">
                            <tr>
                                <th class="ps-4">Item Name</th>
                                <th class="text-center">Order Qty</th>
                                <th>Stage Progress</th>
                                <th class="text-end pe-4">Current Stage</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($items as $item): 
                                // Fetch Stage data
                                $stages = ['Casting', 'Turning', 'Buffing', 'Processing'];
                                $stageData = [];
                                foreach($stages as $s) {
                                    $stmtS = $pdo->prepare("SELECT SUM(good_qty) as good, SUM(rejected_qty) as rej FROM production_logs WHERE order_item_id = ? AND stage = ?");
                                    $stmtS->execute([$item['id'], $s]);
                                    $res = $stmtS->fetch();
                                    $stageData[$s] = $res;
                                }
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold text-dark"><?php echo htmlspecialchars($item['item_name']); ?></div>
                                    <small class="text-muted"><?php echo $item['quantity']; ?> <?php echo $item['unit']; ?> @ <?php echo $item['rate']; ?></small>
                                </td>
                                <td class="text-center fw-bold"><?php echo $item['quantity']; ?></td>
                                <td>
                                    <div class="d-flex gap-1" style="height: 6px; width: 200px;">
                                        <?php 
                                        foreach($stages as $i => $s): 
                                            // Simple visual: if good qty > 0, show colored bar
                                            $complete = ($stageData[$s]['good'] > 0);
                                            $color = ['bg-primary', 'bg-info', 'bg-warning', 'bg-success'][$i];
                                            $opacity = $complete ? '1' : '0.2';
                                        ?>
                                        <div class="flex-grow-1 <?php echo $color; ?> rounded-pill" style="opacity: <?php echo $opacity; ?>" title="<?php echo $s; ?>"></div>
                                        <?php endforeach; ?>
                                    </div>
                                    <small class="text-muted fs-7 mt-1 d-block">C &rarr; T &rarr; B &rarr; P</small>
                                </td>
                                <td class="text-end pe-4">
                                    <?php
                                    // Determine last active stage
                                    $lastStage = "Not Started";
                                    foreach(array_reverse($stages) as $s) {
                                        if($stageData[$s]['good'] > 0) { $lastStage = $s; break; }
                                    }
                                    ?>
                                    <span class="badge bg-light text-dark border"><?php echo $lastStage; ?></span>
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

<!-- Detailed Logs -->
<div class="row mt-4 fade-in">
    <div class="col-12">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex justify-content-between">
                <h6 class="fw-bold mb-0 text-uppercase text-muted fs-7">Recent Activity</h6>
            </div>
            <div class="card-body p-0">
                <table class="table table-hover align-middle mb-0">
                    <thead class="bg-light text-secondary">
                        <tr>
                            <th class="ps-4">Date</th>
                            <th>Item</th>
                            <th>Stage</th>
                            <th>Operator</th>
                            <th>Input</th>
                            <th>Good</th>
                            <th>Rejected</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $stmtLog = $pdo->prepare("
                            SELECT pl.*, i.item_name 
                            FROM production_logs pl 
                            JOIN order_items oi ON pl.order_item_id = oi.id 
                            JOIN items i ON oi.item_id = i.id 
                            WHERE oi.order_id = ? 
                            ORDER BY pl.entry_date DESC
                        ");
                        $stmtLog->execute([$order_id]);
                        $logs = $stmtLog->fetchAll();
                        
                        foreach($logs as $log):
                        ?>
                        <tr>
                            <td class="ps-4 text-muted small"><?php echo date('d M H:i', strtotime($log['entry_date'])); ?></td>
                            <td class="fw-medium"><?php echo htmlspecialchars($log['item_name']); ?></td>
                            <td><span class="badge bg-light text-dark border"><?php echo $log['stage']; ?></span></td>
                            <td class="small text-muted"><?php echo $log['operator_name']; ?></td>
                            <td><?php echo $log['input_qty']; ?></td>
                            <td class="text-success fw-bold"><?php echo $log['good_qty']; ?></td>
                            <td class="text-danger fw-bold"><?php echo $log['rejected_qty']; ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($logs)): ?>
                        <tr><td colspan="7" class="text-center py-4 text-muted">No production activity yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
