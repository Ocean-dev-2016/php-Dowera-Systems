<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

$pageTitle = 'Dispatch History';
$activeNav = 'stock';

include '../includes/header.php';

// Fetch Dispatches
$stmt = $pdo->query("
    SELECT d.*, o.order_no, i.item_name, c.customer_name AS company_name
    FROM dispatches d
    JOIN order_items oi ON d.order_item_id = oi.id
    JOIN orders o ON oi.order_id = o.id
    JOIN customers c ON o.customer_id = c.id
    JOIN items i ON oi.item_id = i.id
    ORDER BY d.dispatch_date DESC, d.id DESC
");
$dispatches = $stmt->fetchAll();
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Dispatch History</h4>
    <a href="stock.php" class="btn btn-secondary">Back to Stock</a>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Dispatch No</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th>Item</th>
                        <th>Qty</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dispatches as $d): ?>
                    <tr>
                        <td class="ps-4 fw-bold text-primary"><?php echo htmlspecialchars($d['dispatch_no']); ?></td>
                        <td><?php echo date('d-m-Y', strtotime($d['dispatch_date'])); ?></td>
                        <td><?php echo htmlspecialchars($d['company_name']); ?></td>
                        <td><?php echo htmlspecialchars($d['item_name']); ?></td>
                        <td class="fw-bold"><?php echo $d['quantity']; ?></td>
                        <td class="text-muted small"><?php echo htmlspecialchars($d['notes']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
