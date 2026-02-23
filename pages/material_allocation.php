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
        if ($_POST['action'] == 'add') {
            // Check if parent_allocation_id column exists
            $hasParentColumn = false;
            try {
                $pdo->query("SELECT parent_allocation_id FROM material_allocations LIMIT 1");
                $hasParentColumn = true;
            } catch (PDOException $e) {
                $hasParentColumn = false;
            }
            
            if ($hasParentColumn) {
                $stmt = $pdo->prepare("INSERT INTO material_allocations (allocation_date, order_item_id, item_id, size_id, operation, vendor_id, allocated_qty, status, parent_allocation_id) VALUES (?, ?, ?, ?, ?, ?, ?, 'Allocated', ?)");
                $stmt->execute([
                    $_POST['allocation_date'] ?: date('Y-m-d'),
                    (int)$_POST['order_item_id'],
                    (int)$_POST['item_id'],
                    $_POST['size_id'] !== '' ? (int)$_POST['size_id'] : null,
                    $_POST['operation'],
                    (int)$_POST['vendor_id'],
                    (int)$_POST['allocated_qty'],
                    isset($_POST['parent_allocation_id']) && $_POST['parent_allocation_id'] !== '' ? (int)$_POST['parent_allocation_id'] : null
                ]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO material_allocations (allocation_date, order_item_id, item_id, size_id, operation, vendor_id, allocated_qty, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'Allocated')");
                $stmt->execute([
                    $_POST['allocation_date'] ?: date('Y-m-d'),
                    (int)$_POST['order_item_id'],
                    (int)$_POST['item_id'],
                    $_POST['size_id'] !== '' ? (int)$_POST['size_id'] : null,
                    $_POST['operation'],
                    (int)$_POST['vendor_id'],
                    (int)$_POST['allocated_qty']
                ]);
            }
            setFlash('success', 'Material allocated to vendor.');
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('material_allocation.php');
}

$orders = $pdo->query("SELECT o.id, o.order_no, c.customer_name AS company_name FROM orders o JOIN customers c ON o.customer_id = c.id WHERE o.status != 'Cancelled' ORDER BY o.id DESC")->fetchAll();
$vendors = $pdo->query("SELECT id, vendor_name FROM vendors ORDER BY vendor_name ASC")->fetchAll();
$sizes   = $pdo->query("SELECT id, size_name FROM item_sizes ORDER BY display_order ASC, size_name ASC")->fetchAll();

$rows = $pdo->query("
    SELECT ma.*, v.vendor_name, i.item_name, s.size_name, o.order_no
    FROM material_allocations ma
    JOIN vendors v ON ma.vendor_id = v.id
    JOIN items i ON ma.item_id = i.id
    LEFT JOIN item_sizes s ON ma.size_id = s.id
    LEFT JOIN order_items oi ON ma.order_item_id = oi.id
    LEFT JOIN orders o ON oi.order_id = o.id
    ORDER BY ma.allocation_date DESC, ma.id DESC
")->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Material Allocation</h4>
</div>

<div class="row">
    <div class="col-md-5">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">New Allocation</h6>
            </div>
            <div class="card-body">
                <form method="POST" id="allocationForm">
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="order_item_id" id="order_item_id">
                    <input type="hidden" name="item_id" id="item_id">
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Date</label>
                        <input type="date" name="allocation_date" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Select Order</label>
                        <select id="order_select" class="form-select" onchange="loadOrderItems()">
                            <option value="">Choose Order...</option>
                            <?php foreach ($orders as $o): ?>
                                <option value="<?php echo $o['id']; ?>"><?php echo htmlspecialchars($o['order_no'] . ' - ' . $o['company_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Select Item</label>
                        <select id="item_select" class="form-select" required onchange="checkBuffingQty()">
                            <option value="">First select order...</option>
                        </select>
                    </div>
                    <div class="alert alert-info py-2 small" id="buffingQtyDisplay" style="display:none;">
                        <i class="bi bi-info-circle me-1"></i> Available Qty: <strong id="buffingQty">0</strong>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Size</label>
                        <select name="size_id" id="size_id" class="form-select">
                            <option value="">Any Size</option>
                            <?php foreach ($sizes as $s): ?>
                                <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['size_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Operation</label>
                        <select name="operation" id="operation" class="form-select" required>
                            <option value="">Select Operation...</option>
                            <?php foreach ($operations as $key => $label): ?>
                                <option value="<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Vendor</label>
                        <select name="vendor_id" id="vendor_id" class="form-select" required>
                            <option value="">Select Vendor...</option>
                            <?php foreach ($vendors as $v): ?>
                                <option value="<?php echo $v['id']; ?>"><?php echo htmlspecialchars($v['vendor_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Allocated Qty</label>
                        <input type="number" name="allocated_qty" id="allocated_qty" class="form-control" required min="1">
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Save Allocation</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-7">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">Recent Allocations</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Date</th>
                                <th>Order / Item</th>
                                <th>Size / Operation</th>
                                <th>Vendor</th>
                                <th class="text-end pe-3">Qty</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                            <tr>
                                <td class="ps-3"><?php echo date('d-M', strtotime($row['allocation_date'])); ?></td>
                                <td>
                                    <div class="fw-bold"><?php echo htmlspecialchars($row['order_no'] ?? '-'); ?></div>
                                    <div class="text-muted small"><?php echo htmlspecialchars($row['item_name']); ?></div>
                                </td>
                                <td>
                                    <div><?php echo htmlspecialchars($operations[$row['operation']] ?? $row['operation']); ?></div>
                                    <div class="text-muted small"><?php echo htmlspecialchars($row['size_name'] ?? 'Any Size'); ?></div>
                                </td>
                                <td><?php echo htmlspecialchars($row['vendor_name']); ?></td>
                                <td class="text-end pe-3 fw-bold"><?php echo (int)$row['allocated_qty']; ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($rows)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-5 text-muted">
                                    <i class="bi bi-arrow-left-right display-6 d-block mb-3"></i>
                                    No allocations yet. Use the form to allocate material to vendors.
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
async function loadOrderItems() {
    const orderId = document.getElementById('order_select').value;
    const itemSelect = document.getElementById('item_select');
    
    itemSelect.innerHTML = '<option value="">Loading...</option>';
    document.getElementById('buffingQtyDisplay').style.display = 'none';
    
    if(!orderId) {
        itemSelect.innerHTML = '<option value="">First select order...</option>';
        return;
    }

    try {
        const response = await fetch(`production_api.php?action=get_items&order_id=${orderId}`);
        const data = await response.json();
        
        let html = '<option value="">Select Item...</option>';
        data.forEach(item => {
            html += `<option value="${item.id}" data-item-id="${item.item_id}">${item.item_name} (${item.quantity} ${item.unit})</option>`;
        });
        itemSelect.innerHTML = html;
    } catch(e) {
        console.error(e);
        itemSelect.innerHTML = '<option value="">Error loading items</option>';
    }
}

async function checkBuffingQty() {
    const orderItemId = document.getElementById('item_select').value;
    const itemSelect = document.getElementById('item_select');
    const selectedOption = itemSelect.options[itemSelect.selectedIndex];
    const itemId = selectedOption ? selectedOption.getAttribute('data-item-id') : null;
    
    const buffingQtyDisplay = document.getElementById('buffingQtyDisplay');
    const buffingQty = document.getElementById('buffingQty');
    const allocatedQty = document.getElementById('allocated_qty');
    const orderItemIdField = document.getElementById('order_item_id');
    const itemIdField = document.getElementById('item_id');

    if(!orderItemId) {
        buffingQtyDisplay.style.display = 'none';
        orderItemIdField.value = '';
        itemIdField.value = '';
        return;
    }

    orderItemIdField.value = orderItemId;
    if(itemId) itemIdField.value = itemId;

    try {
        const response = await fetch(`production_api.php?action=get_balance&order_item_id=${orderItemId}&stage=Buffing`);
        const data = await response.json();
        
        // Get Buffing Good Qty (available for allocation)
        const responseBuffing = await fetch(`production_api.php?action=get_buffing_qty&order_item_id=${orderItemId}`);
        const buffingData = await responseBuffing.json();
        
        const availableQty = buffingData.buffing_qty || 0;
        buffingQty.innerText = availableQty;
        buffingQtyDisplay.style.display = 'block';
        
        // Auto-fill allocated qty with available buffing qty (UX helper)
        if(availableQty > 0) {
            allocatedQty.value = availableQty;
            allocatedQty.max = availableQty;
        } else {
            allocatedQty.value = '';
            allocatedQty.max = '';
        }
        
    } catch(e) {
        console.error(e);
    }
}
</script>

<?php include '../includes/footer.php'; ?>
