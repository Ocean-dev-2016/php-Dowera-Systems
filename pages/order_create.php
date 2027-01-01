<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO orders (order_no, customer_id, order_date, delivery_date) VALUES (?, ?, ?, ?)");
        $stmt->execute([
            sanitize($_POST['order_no']),
            (int)$_POST['customer_id'],
            $_POST['order_date'],
            $_POST['delivery_date'] ?: null
        ]);
        $order_id = $pdo->lastInsertId();
        $stmtItem = $pdo->prepare("INSERT INTO order_items (order_id, item_id, quantity, rate) VALUES (?, ?, ?, ?)");
        if (isset($_POST['item_id']) && is_array($_POST['item_id'])) {
            foreach ($_POST['item_id'] as $index => $itemId) {
                if (!empty($itemId) && isset($_POST['quantity'][$index]) && $_POST['quantity'][$index] !== '') {
                    $stmtItem->execute([
                        $order_id,
                        $itemId,
                        (int)$_POST['quantity'][$index],
                        (float)($_POST['rate'][$index] ?? 0)
                    ]);
                }
            }
        }
        $pdo->commit();
        setFlash('success', 'Order created successfully!');
        redirect('orders.php');
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
}

$customers = $pdo->query("SELECT id, customer_name AS company_name FROM customers WHERE COALESCE(is_active, 1) = 1 ORDER BY customer_name")->fetchAll();
$items = $pdo->query("SELECT id, item_name, unit, description FROM items ORDER BY item_name")->fetchAll();

include '../includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-lg-10">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h4 class="mb-0 text-primary-dark fw-bold">Create New Order</h4>
            <a href="orders.php" class="btn btn-secondary">Back to List</a>
        </div>

        <form method="POST" id="orderForm">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0 fw-bold">Order Details</h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <label class="form-label text-muted small fw-bold">Order No</label>
                            <input type="text" name="order_no" class="form-control" required value="<?php echo 'ORD-' . date('ymd') . '-' . rand(100,999); ?>">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label text-muted small fw-bold">Order Date</label>
                            <input type="date" name="order_date" class="form-control" required value="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label text-muted small fw-bold">Delivery Date</label>
                            <input type="date" name="delivery_date" class="form-control">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label text-muted small fw-bold">Customer</label>
                            <select name="customer_id" class="form-select" required>
                                <option value="">Select Customer</option>
                                <?php foreach ($customers as $c): ?>
                                    <option value="<?php echo $c['id']; ?>"><?php echo htmlspecialchars($c['company_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 fw-bold">Order Items</h6>
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addItemRow()">
                        <i class="bi bi-plus-circle me-1"></i>Add Item row
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0" id="orderTable" data-no-datatable="1">
                            <thead class="bg-light">
                                <tr>
                                    <th style="width: 40%;">Item</th>
                                    <th style="width: 20%;">Quantity</th>
                                    <th style="width: 20%;">Rate</th>
                                    <th style="width: 15%;">Amount</th>
                                    <th style="width: 5%;"></th>
                                </tr>
                            </thead>
                            <tbody id="itemsContainer">
                                <tr>
                                    <td>
                                        <select name="item_id[]" class="form-select" required>
                                            <option value="">Select Item</option>
                                            <?php foreach ($items as $i): ?>
                                                <option value="<?php echo $i['id']; ?>"><?php echo htmlspecialchars($i['item_name']); ?> (<?php echo $i['unit']; ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td>
                                        <input type="number" name="quantity[]" class="form-control qty-input" min="1" required oninput="calculateRow(this)">
                                    </td>
                                    <td>
                                        <input type="number" name="rate[]" class="form-control rate-input" step="0.01" required oninput="calculateRow(this)">
                                    </td>
                                    <td>
                                        <input type="text" class="form-control amount-input" readonly>
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRow(this)"><i class="bi bi-x-lg"></i></button>
                                    </td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-light">
                                <tr>
                                    <td colspan="3" class="text-end fw-bold">Total Amount:</td>
                                    <td class="fw-bold fs-5" id="grandTotal">0.00</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <div class="text-end mb-5">
                <button type="submit" class="btn btn-primary btn-lg px-5">Create Order</button>
            </div>
        </form>
    </div>
</div>

<script>
// Pass PHP items to JS for dynamic rows
const allItems = <?php echo json_encode($items); ?>;

function addItemRow() {
    const container = document.getElementById('itemsContainer');
    const row = document.createElement('tr');
    
    let options = '<option value="">Select Item</option>';
    allItems.forEach(item => {
        options += `<option value="${item.id}">${item.item_name} (${item.unit})</option>`;
    });

    row.innerHTML = `
        <td>
            <select name="item_id[]" class="form-select" required>
                ${options}
            </select>
        </td>
        <td>
            <input type="number" name="quantity[]" class="form-control qty-input" min="1" required oninput="calculateRow(this)">
        </td>
        <td>
            <input type="number" name="rate[]" class="form-control rate-input" step="0.01" required oninput="calculateRow(this)">
        </td>
        <td>
            <input type="text" class="form-control amount-input" readonly>
        </td>
        <td class="text-center">
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRow(this)"><i class="bi bi-x-lg"></i></button>
        </td>
    `;
    container.appendChild(row);
}

function removeRow(btn) {
    const row = btn.closest('tr');
    if (document.querySelectorAll('#itemsContainer tr').length > 1) {
        row.remove();
        calculateTotal();
    } else {
        alert("At least one item is required.");
    }
}

function calculateRow(input) {
    const row = input.closest('tr');
    const qty = parseFloat(row.querySelector('.qty-input').value) || 0;
    const rate = parseFloat(row.querySelector('.rate-input').value) || 0;
    const amount = qty * rate;
    row.querySelector('.amount-input').value = amount.toFixed(2);
    calculateTotal();
}

function calculateTotal() {
    let total = 0;
    document.querySelectorAll('.amount-input').forEach(input => {
        total += parseFloat(input.value) || 0;
    });
    document.getElementById('grandTotal').innerText = total.toFixed(2);
}
</script>

<?php include '../includes/footer.php'; ?>
