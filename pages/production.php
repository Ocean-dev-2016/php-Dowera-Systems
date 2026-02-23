<?php
// Init and redirect MUST run before any output (before header)
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

// Handle Production Entry (before header to allow redirect)
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        $pdo->beginTransaction();
        $order_item_id = (int)$_POST['order_item_id'];
        $stage = $_POST['stage'] ?? '';
        $input_qty = (int)$_POST['input_qty'];
        $good_qty = (int)$_POST['good_qty'];
        $rejected_qty = (int)($_POST['rejected_qty'] ?? 0);
        $rejection_reason = sanitize($_POST['rejection_reason'] ?? '');
        $operator_name = $_SESSION['username'] ?? 'Unknown';

        if (($good_qty + $rejected_qty) != $input_qty) {
            throw new Exception("Good Quantity + Rejected Quantity must equal Input Quantity.");
        }

        if ($stage != 'Casting') {
            $prevStageMap = ['Turning' => 'Casting', 'Buffing' => 'Turning'];
            $prevStage = $prevStageMap[$stage] ?? '';
            $stmtBal = $pdo->prepare("
                SELECT COALESCE(SUM(CASE WHEN stage = ? THEN good_qty ELSE 0 END), 0) - COALESCE(SUM(CASE WHEN stage = ? THEN input_qty ELSE 0 END), 0) as balance
                FROM production_logs WHERE order_item_id = ?
            ");
            $stmtBal->execute([$prevStage, $stage, $order_item_id]);
            $balance = (int)$stmtBal->fetchColumn();
            if ($input_qty > $balance) {
                throw new Exception("Input Quantity ($input_qty) cannot exceed available pieces from $prevStage ($balance).");
            }
        }

        $stmt = $pdo->prepare("INSERT INTO production_logs (order_item_id, stage, input_qty, good_qty, rejected_qty, rejection_reason, operator_name) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$order_item_id, $stage, $input_qty, $good_qty, $rejected_qty, $rejection_reason, $operator_name]);

        $stmtOrder = $pdo->prepare("SELECT order_id FROM order_items WHERE id = ?");
        $stmtOrder->execute([$order_item_id]);
        $orderId = $stmtOrder->fetchColumn();
        $pdo->prepare("UPDATE orders SET status = 'In Production' WHERE id = ? AND status = 'Pending'")->execute([$orderId]);

        $pdo->commit();
        setFlash('success', 'Production entry saved successfully!');
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('production.php');
}

$orders = $pdo->query("SELECT o.id, o.order_no, c.customer_name AS company_name FROM orders o JOIN customers c ON o.customer_id = c.id WHERE o.status != 'Cancelled' ORDER BY o.id DESC")->fetchAll();
$logs = $pdo->query("
    SELECT p.*, o.order_no, i.item_name, i.unit 
    FROM production_logs p
    JOIN order_items oi ON p.order_item_id = oi.id
    JOIN orders o ON oi.order_id = o.id
    JOIN items i ON oi.item_id = i.id
    ORDER BY p.id DESC LIMIT 10
")->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Production Entry</h4>
</div>

<div class="row">
    <div class="col-md-5 slide-in-left delay-0">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">New Entry</h6>
            </div>
            <div class="card-body">
                <form method="POST" id="productionForm">
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Stage</label>
                        <select name="stage" id="stage" class="form-select bg-light fw-medium" onchange="resetData()">
                            <option value="Casting">1. Casting</option>
                            <option value="Turning">2. Turning</option>
                            <option value="Buffing">3. Buffing</option>
                        </select>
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
                        <select name="order_item_id" id="item_select" class="form-select" required onchange="checkBalance()">
                            <option value="">First select order...</option>
                        </select>
                    </div>

                    <div class="alert alert-info py-2 small" id="balanceDisplay" style="display:none;">
                        <i class="bi bi-info-circle me-1"></i> Available Qty from Previous Stage: <strong id="balanceQty">0</strong>
                    </div>

                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label text-muted small fw-bold">Input Qty</label>
                            <input type="number" name="input_qty" id="input_qty" class="form-control" required min="1" oninput="calcRejected()">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label text-muted small fw-bold text-success">Good Qty</label>
                            <input type="number" name="good_qty" id="good_qty" class="form-control border-success" required min="0" oninput="calcRejected()">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label text-muted small fw-bold text-danger">Rejected</label>
                            <input type="number" name="rejected_qty" id="rejected_qty" class="form-control border-danger bg-light" readonly tabindex="-1">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Rejection Reason (Optional)</label>
                        <input type="text" name="rejection_reason" class="form-control" placeholder="e.g. Porosity, Dimensions...">
                    </div>

                    <button type="submit" class="btn btn-primary w-100 btn-pulse-primary">Save Entry</button>
                </form>
            </div>
        </div>
    </div>

    <div class="col-md-7 slide-in-right delay-2">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3">
                <h6 class="mb-0 fw-bold">Recent Production Logs</h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-3">Stage</th>
                                <th>Order / Item</th>
                                <th class="text-success">Good</th>
                                <th class="text-danger">Rej</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="ps-3"><span class="badge bg-secondary"><?php echo $log['stage']; ?></span></td>
                                <td>
                                    <div class="fw-bold"><?php echo $log['order_no']; ?></div>
                                    <div class="text-muted"><?php echo $log['item_name']; ?></div>
                                </td>
                                <td class="fw-bold text-success fs-6"><?php echo $log['good_qty']; ?></td>
                                <td class="fw-bold text-danger"><?php echo $log['rejected_qty']; ?></td>
                                <td class="text-muted"><?php echo date('d M H:i', strtotime($log['entry_date'])); ?></td>
                            </tr>
                            <?php endforeach; ?>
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
    
    if(!orderId) {
        itemSelect.innerHTML = '<option value="">First select order...</option>';
        return;
    }

    try {
        const response = await fetch(`production_api.php?action=get_items&order_id=${orderId}`);
        const data = await response.json();
        
        let html = '<option value="">Select Item...</option>';
        data.forEach(item => {
            html += `<option value="${item.id}">${item.item_name} (${item.quantity} ${item.unit})</option>`;
        });
        itemSelect.innerHTML = html;
    } catch(e) {
        console.error(e);
        itemSelect.innerHTML = '<option value="">Error loading items</option>';
    }
}

async function checkBalance() {
    const orderItemId = document.getElementById('item_select').value;
    const stage = document.getElementById('stage').value;
    const balanceDisplay = document.getElementById('balanceDisplay');
    const balanceQty = document.getElementById('balanceQty');
    const inputQty = document.getElementById('input_qty');

    if(!orderItemId) {
        balanceDisplay.style.display = 'none';
        return;
    }

    try {
        const response = await fetch(`production_api.php?action=get_balance&order_item_id=${orderItemId}&stage=${stage}`);
        const data = await response.json();
        
        balanceQty.innerText = data.balance;
        balanceDisplay.style.display = 'block';
        
        // Auto-fill input qty with balance (UX helper)
        if(data.balance > 0) inputQty.value = data.balance;
        
    } catch(e) {
        console.error(e);
    }
}

function calcRejected() {
    const input = parseInt(document.getElementById('input_qty').value) || 0;
    const good = parseInt(document.getElementById('good_qty').value) || 0;
    
    if (good > input) {
        // Prevent good > input
        document.getElementById('good_qty').value = input;
        document.getElementById('rejected_qty').value = 0;
    } else {
        document.getElementById('rejected_qty').value = input - good;
    }
}

function resetData() {
    document.getElementById('order_select').value = "";
    document.getElementById('item_select').innerHTML = '<option value="">First select order...</option>';
    document.getElementById('balanceDisplay').style.display = 'none';
    document.getElementById('input_qty').value = "";
    document.getElementById('good_qty').value = "";
    document.getElementById('rejected_qty').value = "";
}
</script>

<?php include '../includes/footer.php'; ?>
