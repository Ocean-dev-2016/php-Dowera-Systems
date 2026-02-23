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

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    try {
        $pdo->beginTransaction();
        
        if ($_POST['action'] == 'add') {
            $allocation_id = (int)$_POST['allocation_id'];
            $inward_date = $_POST['inward_date'] ?: date('Y-m-d');
            $ok_qty = (int)$_POST['ok_qty'];
            $rejection_qty = (int)($_POST['rejection_qty'] ?? 0);
            $notes = sanitize($_POST['notes'] ?? '');
            
            // Validate quantities
            $total_received = $ok_qty + $rejection_qty;
            if ($total_received <= 0) {
                throw new Exception("OK Qty + Rejection Qty must be greater than 0.");
            }
            
            // Get allocation details (including order_item_id for finished stock)
            $stmtAlloc = $pdo->prepare("SELECT ma.allocated_qty, ma.order_item_id, COALESCE(SUM(mi.ok_qty), 0) as received_ok, COALESCE(SUM(mi.rejection_qty), 0) as received_rej FROM material_allocations ma LEFT JOIN material_inwards mi ON ma.id = mi.allocation_id WHERE ma.id = ? GROUP BY ma.id");
            $stmtAlloc->execute([$allocation_id]);
            $alloc = $stmtAlloc->fetch();
            
            if (!$alloc) {
                throw new Exception("Allocation not found.");
            }
            
            $allocated_qty = (int)$alloc['allocated_qty'];
            $already_received_ok = (int)$alloc['received_ok'];
            $already_received_rej = (int)$alloc['received_rej'];
            $total_already_received = $already_received_ok + $already_received_rej;
            
            if (($total_already_received + $total_received) > $allocated_qty) {
                throw new Exception("Total received quantity ($total_already_received + $total_received) cannot exceed allocated quantity ($allocated_qty).");
            }
            
            // Insert inward record
            $stmt = $pdo->prepare("INSERT INTO material_inwards (allocation_id, inward_date, ok_qty, rejection_qty, notes) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$allocation_id, $inward_date, $ok_qty, $rejection_qty, $notes]);
            
            // Update allocation status
            $new_total_received = $total_already_received + $total_received;
            if ($new_total_received >= $allocated_qty) {
                $status = 'Received';
            } else {
                $status = 'Partially Received';
            }
            
            $stmtUpdate = $pdo->prepare("UPDATE material_allocations SET status = ? WHERE id = ?");
            $stmtUpdate->execute([$status, $allocation_id]);

            // Optionally add OK quantity to finished stock
            if (!empty($_POST['add_to_finished']) && $ok_qty > 0) {
                $order_item_id = (int)($alloc['order_item_id'] ?? 0);
                if ($order_item_id > 0) {
                    // Check if finished stock already exists for this order item
                    $checkStock = $pdo->prepare("SELECT id FROM finished_stock WHERE order_item_id = ?");
                    $checkStock->execute([$order_item_id]);
                    $stock = $checkStock->fetch();

                    if ($stock) {
                        $pdo->prepare("UPDATE finished_stock SET quantity = quantity + ? WHERE id = ?")
                            ->execute([$ok_qty, $stock['id']]);
                    } else {
                        $pdo->prepare("INSERT INTO finished_stock (order_item_id, quantity) VALUES (?, ?)")
                            ->execute([$order_item_id, $ok_qty]);
                    }
                }
            }

            $pdo->commit();
            setFlash('success', 'Inward entry saved successfully!');
        }
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('material_inward.php');
}

// Get pending allocations (status = 'Allocated' or 'Partially Received')
$pendingAllocations = $pdo->query("
    SELECT ma.*, v.vendor_name, i.item_name, s.size_name, o.order_no,
           COALESCE(SUM(mi.ok_qty), 0) as received_ok,
           COALESCE(SUM(mi.rejection_qty), 0) as received_rej,
           (ma.allocated_qty - COALESCE(SUM(mi.ok_qty + mi.rejection_qty), 0)) as pending_qty
    FROM material_allocations ma
    JOIN vendors v ON ma.vendor_id = v.id
    JOIN items i ON ma.item_id = i.id
    LEFT JOIN item_sizes s ON ma.size_id = s.id
    LEFT JOIN order_items oi ON ma.order_item_id = oi.id
    LEFT JOIN orders o ON oi.order_id = o.id
    LEFT JOIN material_inwards mi ON ma.id = mi.allocation_id
    WHERE ma.status IN ('Allocated', 'Partially Received')
    GROUP BY ma.id
    HAVING pending_qty > 0
    ORDER BY ma.allocation_date ASC, ma.id ASC
")->fetchAll();

// Get inward history
$inwardHistory = $pdo->query("
    SELECT mi.*, ma.operation, v.vendor_name, i.item_name, s.size_name, o.order_no
    FROM material_inwards mi
    JOIN material_allocations ma ON mi.allocation_id = ma.id
    JOIN vendors v ON ma.vendor_id = v.id
    JOIN items i ON ma.item_id = i.id
    LEFT JOIN item_sizes s ON ma.size_id = s.id
    LEFT JOIN order_items oi ON ma.order_item_id = oi.id
    LEFT JOIN orders o ON oi.order_id = o.id
    ORDER BY mi.inward_date DESC, mi.id DESC
    LIMIT 50
")->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Material Inward (From Vendors)</h4>
</div>

<div class="row">
    <div class="col-md-5">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">New Inward Entry</h6>
            </div>
            <div class="card-body">
                <form method="POST" id="inwardForm">
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="allocation_id" id="allocation_id">
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Inward Date</label>
                        <input type="date" name="inward_date" id="inward_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Select Allocation</label>
                        <select id="allocation_select" class="form-select" required onchange="loadAllocationDetails()">
                            <option value="">Select Allocation...</option>
                            <?php foreach ($pendingAllocations as $alloc): ?>
                                <option value="<?php echo $alloc['id']; ?>" 
                                    data-vendor="<?php echo htmlspecialchars($alloc['vendor_name']); ?>"
                                    data-item="<?php echo htmlspecialchars($alloc['item_name']); ?>"
                                    data-size="<?php echo htmlspecialchars($alloc['size_name'] ?? 'Any'); ?>"
                                    data-operation="<?php echo htmlspecialchars($alloc['operation']); ?>"
                                    data-order="<?php echo htmlspecialchars($alloc['order_no'] ?? '-'); ?>"
                                    data-allocated="<?php echo $alloc['allocated_qty']; ?>"
                                    data-received-ok="<?php echo $alloc['received_ok']; ?>"
                                    data-received-rej="<?php echo $alloc['received_rej']; ?>"
                                    data-pending="<?php echo $alloc['pending_qty']; ?>">
                                    <?php echo htmlspecialchars($alloc['order_no'] ?? '-'); ?> - <?php echo htmlspecialchars($alloc['item_name']); ?> 
                                    (<?php echo htmlspecialchars($operations[$alloc['operation']] ?? $alloc['operation']); ?>) 
                                    - <?php echo htmlspecialchars($alloc['vendor_name']); ?>
                                    [Pending: <?php echo $alloc['pending_qty']; ?>]
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div id="allocationDetails" style="display:none;" class="mb-3 p-3 bg-light rounded">
                        <div class="small">
                            <div><strong>Order:</strong> <span id="detail_order"></span></div>
                            <div><strong>Item:</strong> <span id="detail_item"></span></div>
                            <div><strong>Size:</strong> <span id="detail_size"></span></div>
                            <div><strong>Operation:</strong> <span id="detail_operation"></span></div>
                            <div><strong>Vendor:</strong> <span id="detail_vendor"></span></div>
                            <div><strong>Allocated Qty:</strong> <span id="detail_allocated"></span></div>
                            <div><strong>Already Received:</strong> <span id="detail_received"></span> (OK: <span id="detail_received_ok" class="text-success"></span>, Rej: <span id="detail_received_rej" class="text-danger"></span>)</div>
                            <div class="mt-2"><strong>Pending Qty:</strong> <span id="detail_pending" class="fw-bold text-primary"></span></div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small fw-bold text-success">OK Qty</label>
                            <input type="number" name="ok_qty" id="ok_qty" class="form-control border-success" required min="0" oninput="calcTotal()">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label text-muted small fw-bold text-danger">Rejection Qty</label>
                            <input type="number" name="rejection_qty" id="rejection_qty" class="form-control border-danger" value="0" min="0" oninput="calcTotal()">
                        </div>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" value="1" id="add_to_finished" name="add_to_finished">
                        <label class="form-check-label small fw-bold text-muted" for="add_to_finished">
                            Add OK Qty to Finished Stock
                        </label>
                    </div>
                    
                    <div class="alert alert-info py-2 small" id="totalDisplay" style="display:none;">
                        <i class="bi bi-info-circle me-1"></i> Total Inward: <strong id="totalQty">0</strong> / <span id="maxQty">0</span> (Pending)
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Notes (Optional)</label>
                        <textarea name="notes" id="notes" class="form-control" rows="2" placeholder="Any remarks..."></textarea>
                    </div>
                    
                    <button type="submit" class="btn btn-primary w-100">Save Inward Entry</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">Recent Inward History</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Date</th>
                                <th>Order / Item</th>
                                <th>Operation / Vendor</th>
                                <th class="text-success text-end">OK</th>
                                <th class="text-danger text-end">Rej</th>
                                <th class="text-end pe-3">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($inwardHistory as $inward): ?>
                            <tr>
                                <td class="ps-3"><?php echo date('d-M', strtotime($inward['inward_date'])); ?></td>
                                <td>
                                    <div class="fw-bold"><?php echo htmlspecialchars($inward['order_no'] ?? '-'); ?></div>
                                    <div class="text-muted small"><?php echo htmlspecialchars($inward['item_name']); ?></div>
                                </td>
                                <td>
                                    <div><?php echo htmlspecialchars($operations[$inward['operation']] ?? $inward['operation']); ?></div>
                                    <div class="text-muted small"><?php echo htmlspecialchars($inward['vendor_name']); ?></div>
                                </td>
                                <td class="text-success text-end fw-bold"><?php echo (int)$inward['ok_qty']; ?></td>
                                <td class="text-danger text-end fw-bold"><?php echo (int)$inward['rejection_qty']; ?></td>
                                <td class="text-end pe-3 fw-bold"><?php echo (int)($inward['ok_qty'] + $inward['rejection_qty']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($inwardHistory)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-5 text-muted">
                                    <i class="bi bi-box-arrow-in-down display-6 d-block mb-3"></i>
                                    No inward entries yet. Select an allocation to record inward.
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
let pendingQty = 0;

function loadAllocationDetails() {
    const select = document.getElementById('allocation_select');
    const allocationId = select.value;
    const detailsDiv = document.getElementById('allocationDetails');
    const allocationIdField = document.getElementById('allocation_id');
    
    if (!allocationId) {
        detailsDiv.style.display = 'none';
        allocationIdField.value = '';
        document.getElementById('ok_qty').value = '';
        document.getElementById('rejection_qty').value = '0';
        document.getElementById('totalDisplay').style.display = 'none';
        pendingQty = 0;
        return;
    }
    
    const option = select.options[select.selectedIndex];
    allocationIdField.value = allocationId;
    
    // Populate details
    document.getElementById('detail_order').textContent = option.getAttribute('data-order');
    document.getElementById('detail_item').textContent = option.getAttribute('data-item');
    document.getElementById('detail_size').textContent = option.getAttribute('data-size');
    document.getElementById('detail_operation').textContent = option.getAttribute('data-operation') === 'NikleCrome' ? 'Nikle Crome' : 
        (option.getAttribute('data-operation') === 'RoseGold' ? 'Rose Gold' : option.getAttribute('data-operation'));
    document.getElementById('detail_vendor').textContent = option.getAttribute('data-vendor');
    document.getElementById('detail_allocated').textContent = option.getAttribute('data-allocated');
    
    const receivedOk = parseInt(option.getAttribute('data-received-ok')) || 0;
    const receivedRej = parseInt(option.getAttribute('data-received-rej')) || 0;
    pendingQty = parseInt(option.getAttribute('data-pending')) || 0;
    
    document.getElementById('detail_received').textContent = receivedOk + receivedRej;
    document.getElementById('detail_received_ok').textContent = receivedOk;
    document.getElementById('detail_received_rej').textContent = receivedRej;
    document.getElementById('detail_pending').textContent = pendingQty;
    
    // Set max for OK Qty input
    document.getElementById('ok_qty').max = pendingQty;
    document.getElementById('maxQty').textContent = pendingQty;
    
    // Reset quantities
    document.getElementById('ok_qty').value = '';
    document.getElementById('rejection_qty').value = '0';
    
    detailsDiv.style.display = 'block';
    calcTotal();
}

// function calculateRejectionQty removed as we now allow manual entry
// and partial sets.


function calcTotal() {
    const okQty = parseInt(document.getElementById('ok_qty').value) || 0;
    const rejQty = parseInt(document.getElementById('rejection_qty').value) || 0;
    const total = okQty + rejQty;
    
    document.getElementById('totalQty').textContent = total;
    document.getElementById('totalDisplay').style.display = 'block';
    
    if (total > pendingQty) {
        document.getElementById('totalDisplay').className = 'alert alert-danger py-2 small';
        document.getElementById('totalDisplay').innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i> Total exceeds pending quantity!';
        // Optional: Reset/Cap values if strict enforcement is needed immediately
        // But warning is often better for UX during typing
    } else if (total === pendingQty) {
        document.getElementById('totalDisplay').className = 'alert alert-success py-2 small';
        document.getElementById('totalDisplay').innerHTML = '<i class="bi bi-check-circle me-1"></i> Total Inward: <strong>' + total + '</strong> / ' + pendingQty + ' (Complete)';
    } else {
        document.getElementById('totalDisplay').className = 'alert alert-warning py-2 small';
        document.getElementById('totalDisplay').innerHTML = '<i class="bi bi-info-circle me-1"></i> Partial Inward: <strong>' + total + '</strong> / ' + pendingQty + ' (Pending: ' + (pendingQty - total) + ')';
    }
}
</script>

<?php include '../includes/footer.php'; ?>
