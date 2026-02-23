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
        
        if ($_POST['action'] == 'reallocate') {
            $inward_id = (int)$_POST['inward_id'];
            $reallocation_date = $_POST['reallocation_date'] ?: date('Y-m-d');
            $new_vendor_id = (int)$_POST['new_vendor_id'];
            $new_operation = $_POST['new_operation'];
            $reallocated_qty = (int)$_POST['reallocated_qty'];
            
            // Get inward details
            $stmtInward = $pdo->prepare("
                SELECT mi.*, ma.order_item_id, ma.item_id, ma.size_id, ma.operation as old_operation, ma.vendor_id as old_vendor_id
                FROM material_inwards mi
                JOIN material_allocations ma ON mi.allocation_id = ma.id
                WHERE mi.id = ?
            ");
            $stmtInward->execute([$inward_id]);
            $inward = $stmtInward->fetch();
            
            if (!$inward) {
                throw new Exception("Inward entry not found.");
            }
            
            // Check available OK Qty
            $available_ok_qty = (int)$inward['ok_qty'];
            
            // Check already re-allocated qty from this inward
            $stmtRealloc = $pdo->prepare("SELECT COALESCE(SUM(reallocated_qty), 0) FROM material_reallocations WHERE from_inward_id = ?");
            $stmtRealloc->execute([$inward_id]);
            $already_reallocated = (int)$stmtRealloc->fetchColumn();
            
            $available_for_reallocation = $available_ok_qty - $already_reallocated;
            
            if ($reallocated_qty > $available_for_reallocation) {
                throw new Exception("Re-allocation quantity ($reallocated_qty) cannot exceed available OK Qty ($available_for_reallocation).");
            }
            
            if ($reallocated_qty <= 0) {
                throw new Exception("Re-allocation quantity must be greater than 0.");
            }
            
            // Check if parent_allocation_id column exists
            $hasParentColumn = false;
            try {
                $pdo->query("SELECT parent_allocation_id FROM material_allocations LIMIT 1");
                $hasParentColumn = true;
            } catch (PDOException $e) {
                $hasParentColumn = false;
            }
            
            // Create new allocation for the new vendor
            if ($hasParentColumn) {
                $stmtNewAlloc = $pdo->prepare("INSERT INTO material_allocations (allocation_date, order_item_id, item_id, size_id, operation, vendor_id, allocated_qty, status, parent_allocation_id) VALUES (?, ?, ?, ?, ?, ?, ?, 'Allocated', ?)");
                $stmtNewAlloc->execute([
                    $reallocation_date,
                    $inward['order_item_id'],
                    $inward['item_id'],
                    $inward['size_id'],
                    $new_operation,
                    $new_vendor_id,
                    $reallocated_qty,
                    $inward['allocation_id'] // Link to original allocation
                ]);
            } else {
                $stmtNewAlloc = $pdo->prepare("INSERT INTO material_allocations (allocation_date, order_item_id, item_id, size_id, operation, vendor_id, allocated_qty, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'Allocated')");
                $stmtNewAlloc->execute([
                    $reallocation_date,
                    $inward['order_item_id'],
                    $inward['item_id'],
                    $inward['size_id'],
                    $new_operation,
                    $new_vendor_id,
                    $reallocated_qty
                ]);
            }
            
            $new_allocation_id = $pdo->lastInsertId();
            
            // Record re-allocation
            $stmtRealloc = $pdo->prepare("INSERT INTO material_reallocations (from_inward_id, to_allocation_id, reallocation_date, reallocated_qty, notes) VALUES (?, ?, ?, ?, ?)");
            $stmtRealloc->execute([
                $inward_id,
                $new_allocation_id,
                $reallocation_date,
                $reallocated_qty,
                sanitize($_POST['notes'] ?? '')
            ]);
            
            $pdo->commit();
            setFlash('success', 'Material re-allocated to new vendor successfully!');
        }
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('material_reallocation.php');
}

// Get inward entries with available OK Qty for re-allocation
$availableInwards = $pdo->query("
    SELECT mi.*, ma.operation, ma.item_id, ma.size_id, ma.order_item_id,
           v.vendor_name, i.item_name, s.size_name, o.order_no,
           (mi.ok_qty - COALESCE(SUM(mr.reallocated_qty), 0)) as available_qty
    FROM material_inwards mi
    JOIN material_allocations ma ON mi.allocation_id = ma.id
    JOIN vendors v ON ma.vendor_id = v.id
    JOIN items i ON ma.item_id = i.id
    LEFT JOIN item_sizes s ON ma.size_id = s.id
    LEFT JOIN order_items oi ON ma.order_item_id = oi.id
    LEFT JOIN orders o ON oi.order_id = o.id
    LEFT JOIN material_reallocations mr ON mi.id = mr.from_inward_id
    WHERE mi.ok_qty > 0
    GROUP BY mi.id
    HAVING available_qty > 0
    ORDER BY mi.inward_date DESC, mi.id DESC
")->fetchAll();

// Get re-allocation history
$reallocationHistory = $pdo->query("
    SELECT mr.*, 
           mi.inward_date, mi.ok_qty as inward_ok_qty,
           ma_old.operation as from_operation, v_old.vendor_name as from_vendor,
           ma_new.operation as to_operation, v_new.vendor_name as to_vendor,
           i.item_name, s.size_name, o.order_no
    FROM material_reallocations mr
    JOIN material_inwards mi ON mr.from_inward_id = mi.id
    JOIN material_allocations ma_old ON mi.allocation_id = ma_old.id
    JOIN vendors v_old ON ma_old.vendor_id = v_old.id
    JOIN material_allocations ma_new ON mr.to_allocation_id = ma_new.id
    JOIN vendors v_new ON ma_new.vendor_id = v_new.id
    JOIN items i ON ma_new.item_id = i.id
    LEFT JOIN item_sizes s ON ma_new.size_id = s.id
    LEFT JOIN order_items oi ON ma_new.order_item_id = oi.id
    LEFT JOIN orders o ON oi.order_id = o.id
    ORDER BY mr.reallocation_date DESC, mr.id DESC
    LIMIT 50
")->fetchAll();

$vendors = $pdo->query("SELECT id, vendor_name FROM vendors ORDER BY vendor_name ASC")->fetchAll();
$sizes   = $pdo->query("SELECT id, size_name FROM item_sizes ORDER BY display_order ASC, size_name ASC")->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Material Re-Allocation (Inwarded Qty to Another Vendor)</h4>
</div>

<div class="row">
    <div class="col-md-5">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">New Re-Allocation</h6>
            </div>
            <div class="card-body">
                <form method="POST" id="reallocationForm">
                    <input type="hidden" name="action" value="reallocate">
                    <input type="hidden" name="inward_id" id="inward_id">
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Re-Allocation Date</label>
                        <input type="date" name="reallocation_date" id="reallocation_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Select Inward Entry</label>
                        <select id="inward_select" class="form-select" required onchange="loadInwardDetails()">
                            <option value="">Select Inward Entry...</option>
                            <?php foreach ($availableInwards as $inward): ?>
                                <option value="<?php echo $inward['id']; ?>" 
                                    data-order="<?php echo htmlspecialchars($inward['order_no'] ?? '-'); ?>"
                                    data-item="<?php echo htmlspecialchars($inward['item_name']); ?>"
                                    data-size="<?php echo htmlspecialchars($inward['size_name'] ?? 'Any'); ?>"
                                    data-operation="<?php echo htmlspecialchars($inward['operation']); ?>"
                                    data-vendor="<?php echo htmlspecialchars($inward['vendor_name']); ?>"
                                    data-ok-qty="<?php echo $inward['ok_qty']; ?>"
                                    data-available="<?php echo $inward['available_qty']; ?>"
                                    data-order-item-id="<?php echo $inward['order_item_id']; ?>"
                                    data-item-id="<?php echo $inward['item_id']; ?>"
                                    data-size-id="<?php echo $inward['size_id'] ?? ''; ?>">
                                    <?php echo htmlspecialchars($inward['order_no'] ?? '-'); ?> - <?php echo htmlspecialchars($inward['item_name']); ?> 
                                    (<?php echo htmlspecialchars($operations[$inward['operation']] ?? $inward['operation']); ?>) 
                                    - <?php echo htmlspecialchars($inward['vendor_name']); ?>
                                    [Available: <?php echo $inward['available_qty']; ?>]
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div id="inwardDetails" style="display:none;" class="mb-3 p-3 bg-light rounded">
                        <div class="small">
                            <div><strong>Order:</strong> <span id="detail_order"></span></div>
                            <div><strong>Item:</strong> <span id="detail_item"></span></div>
                            <div><strong>Size:</strong> <span id="detail_size"></span></div>
                            <div><strong>From Operation:</strong> <span id="detail_operation"></span></div>
                            <div><strong>From Vendor:</strong> <span id="detail_vendor"></span></div>
                            <div><strong>Inwarded OK Qty:</strong> <span id="detail_ok_qty" class="text-success fw-bold"></span></div>
                            <div class="mt-2"><strong>Available for Re-Allocation:</strong> <span id="detail_available" class="fw-bold text-primary"></span></div>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">New Operation</label>
                        <select name="new_operation" id="new_operation" class="form-select" required>
                            <option value="">Select Operation...</option>
                            <?php foreach ($operations as $key => $label): ?>
                                <option value="<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">New Vendor</label>
                        <select name="new_vendor_id" id="new_vendor_id" class="form-select" required>
                            <option value="">Select Vendor...</option>
                            <?php foreach ($vendors as $v): ?>
                                <option value="<?php echo $v['id']; ?>"><?php echo htmlspecialchars($v['vendor_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Re-Allocate Qty</label>
                        <input type="number" name="reallocated_qty" id="reallocated_qty" class="form-control" required min="1">
                        <small class="text-muted">Maximum: <span id="maxReallocQty" class="fw-bold">0</span></small>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Notes (Optional)</label>
                        <textarea name="notes" id="notes" class="form-control" rows="2" placeholder="Any remarks..."></textarea>
                    </div>
                    
                    <button type="submit" class="btn btn-primary w-100">Save Re-Allocation</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">Re-Allocation History</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Date</th>
                                <th>Order / Item</th>
                                <th>From → To</th>
                                <th class="text-end pe-3">Qty</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reallocationHistory as $realloc): ?>
                            <tr>
                                <td class="ps-3"><?php echo date('d-M', strtotime($realloc['reallocation_date'])); ?></td>
                                <td>
                                    <div class="fw-bold"><?php echo htmlspecialchars($realloc['order_no'] ?? '-'); ?></div>
                                    <div class="text-muted small"><?php echo htmlspecialchars($realloc['item_name']); ?></div>
                                </td>
                                <td>
                                    <div class="small">
                                        <div><span class="text-danger"><?php echo htmlspecialchars($operations[$realloc['from_operation']] ?? $realloc['from_operation']); ?></span> 
                                        <strong><?php echo htmlspecialchars($realloc['from_vendor']); ?></strong></div>
                                        <div class="text-muted">↓</div>
                                        <div><span class="text-success"><?php echo htmlspecialchars($operations[$realloc['to_operation']] ?? $realloc['to_operation']); ?></span> 
                                        <strong><?php echo htmlspecialchars($realloc['to_vendor']); ?></strong></div>
                                    </div>
                                </td>
                                <td class="text-end pe-3 fw-bold"><?php echo (int)$realloc['reallocated_qty']; ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($reallocationHistory)): ?>
                            <tr>
                                <td colspan="4" class="text-center py-5 text-muted">
                                    <i class="bi bi-arrow-repeat display-6 d-block mb-3"></i>
                                    No re-allocations yet. Select an inward entry to re-allocate to another vendor.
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
let availableQty = 0;

function loadInwardDetails() {
    const select = document.getElementById('inward_select');
    const inwardId = select.value;
    const detailsDiv = document.getElementById('inwardDetails');
    const inwardIdField = document.getElementById('inward_id');
    
    if (!inwardId) {
        detailsDiv.style.display = 'none';
        inwardIdField.value = '';
        document.getElementById('reallocated_qty').value = '';
        return;
    }
    
    const option = select.options[select.selectedIndex];
    inwardIdField.value = inwardId;
    
    // Populate details
    document.getElementById('detail_order').textContent = option.getAttribute('data-order');
    document.getElementById('detail_item').textContent = option.getAttribute('data-item');
    document.getElementById('detail_size').textContent = option.getAttribute('data-size');
    document.getElementById('detail_operation').textContent = option.getAttribute('data-operation') === 'NikleCrome' ? 'Nikle Crome' : 
        (option.getAttribute('data-operation') === 'RoseGold' ? 'Rose Gold' : option.getAttribute('data-operation'));
    document.getElementById('detail_vendor').textContent = option.getAttribute('data-vendor');
    document.getElementById('detail_ok_qty').textContent = option.getAttribute('data-ok-qty');
    
    availableQty = parseInt(option.getAttribute('data-available')) || 0;
    document.getElementById('detail_available').textContent = availableQty;
    document.getElementById('maxReallocQty').textContent = availableQty;
    
    // Set max for reallocated qty
    document.getElementById('reallocated_qty').max = availableQty;
    document.getElementById('reallocated_qty').value = availableQty;
    
    detailsDiv.style.display = 'block';
}
</script>

<?php include '../includes/footer.php'; ?>
