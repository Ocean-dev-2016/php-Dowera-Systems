<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'dispatch') {
    try {
        $pdo->beginTransaction();
        $stock_id = (int)$_POST['stock_id'];
        $dispatch_qty = (int)$_POST['dispatch_qty'];
        $notes = sanitize($_POST['notes'] ?? '');
        $stmt = $pdo->prepare("SELECT order_item_id, quantity FROM finished_stock WHERE id=?");
        $stmt->execute([$stock_id]);
        $stock = $stmt->fetch();
        if (!$stock) throw new Exception("Stock not found.");
        if ($dispatch_qty > $stock['quantity']) throw new Exception("Insufficient Stock.");
        $stmtD = $pdo->prepare("INSERT INTO dispatches (order_item_id, dispatch_date, quantity, dispatch_no, notes) VALUES (?, NOW(), ?, ?, ?)");
        $dispatch_no = 'DIS-' . date('ymd') . '-' . rand(1000,9999);
        $stmtD->execute([$stock['order_item_id'], $dispatch_qty, $dispatch_no, $notes]);
        $stmtUpd = $pdo->prepare("UPDATE finished_stock SET quantity = quantity - ? WHERE id=?");
        $stmtUpd->execute([$dispatch_qty, $stock_id]);
        $pdo->commit();
        setFlash('success', 'Dispatch successful! Dispatch No: ' . $dispatch_no);
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('stock.php');
}

$stmt = $pdo->query("
    SELECT fs.*, o.order_no, c.customer_name AS company_name, i.item_name, i.unit
    FROM finished_stock fs
    JOIN order_items oi ON fs.order_item_id = oi.id
    JOIN orders o ON oi.order_id = o.id
    JOIN customers c ON o.customer_id = c.id
    JOIN items i ON oi.item_id = i.id
    WHERE fs.quantity > 0
    ORDER BY fs.last_updated DESC
");
$stocks = $stmt->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Finished Stock & Dispatch</h4>
    <a href="dispatch_history.php" class="btn btn-outline-secondary">View Dispatch History</a>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Item Details</th>
                        <th>Order Ref</th>
                        <th>Customer</th>
                        <th>Stock Qty</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($stocks as $stock): ?>
                    <tr>
                        <td class="ps-4">
                            <div class="fw-bold text-dark"><?php echo htmlspecialchars($stock['item_name']); ?></div>
                            <small class="text-muted"><?php echo $stock['unit']; ?></small>
                        </td>
                        <td>
                            <span class="badge bg-light text-dark border"><?php echo htmlspecialchars($stock['order_no']); ?></span>
                        </td>
                        <td><?php echo htmlspecialchars($stock['company_name']); ?></td>
                        <td>
                            <h5 class="mb-0 fw-bold text-success"><?php echo $stock['quantity']; ?></h5>
                        </td>
                        <td class="text-end pe-4">
                            <button class="btn btn-primary btn-sm px-3" onclick='openDispatchModal(<?php echo json_encode($stock); ?>)'>
                                <i class="bi bi-truck me-2"></i>Dispatch
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($stocks)): ?>
                    <tr>
                        <td colspan="5" class="text-center py-5 text-muted">
                            <i class="bi bi-box-seam display-6 d-block mb-3"></i>
                            No finished stock available for dispatch.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Dispatch Modal -->
<div class="modal fade" id="dispatchModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">Dispatch Item</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="dispatch">
                <input type="hidden" name="stock_id" id="stockId">
                
                <div class="alert alert-light border d-flex align-items-center mb-3">
                    <i class="bi bi-box-seam fs-4 me-3 text-primary"></i>
                    <div>
                        <div class="fw-bold" id="modalItemName">Item Name</div>
                        <div class="small text-muted" id="modalOrderNo">Order No</div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Dispatch Quantity</label>
                    <div class="input-group">
                        <input type="number" name="dispatch_qty" id="dispatchQty" class="form-control" required min="1">
                        <span class="input-group-text bg-light text-muted" id="maxQtyDisplay">Max: 0</span>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Notes / Vehicle No</label>
                    <textarea name="notes" class="form-control" rows="2"></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Confirm Dispatch</button>
            </div>
        </form>
    </div>
</div>

<script>
function openDispatchModal(stock) {
    document.getElementById('stockId').value = stock.id;
    document.getElementById('modalItemName').innerText = stock.item_name;
    document.getElementById('modalOrderNo').innerText = stock.order_no + ' (' + stock.company_name + ')';
    
    document.getElementById('dispatchQty').max = stock.quantity;
    document.getElementById('maxQtyDisplay').innerText = 'Max: ' + stock.quantity;
    document.getElementById('dispatchQty').value = '';
    
    new bootstrap.Modal(document.getElementById('dispatchModal')).show();
}
</script>

<?php include '../includes/footer.php'; ?>
