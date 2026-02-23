<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

// Simple fixed operations list after Buffing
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
            $stmt = $pdo->prepare("INSERT INTO vendor_item_prices (vendor_id, item_id, size_id, operation, rate) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([
                (int)$_POST['vendor_id'],
                (int)$_POST['item_id'],
                $_POST['size_id'] !== '' ? (int)$_POST['size_id'] : null,
                $_POST['operation'],
                (float)$_POST['rate']
            ]);
            setFlash('success', 'Pricing added successfully!');
        } elseif ($_POST['action'] == 'edit') {
            $stmt = $pdo->prepare("UPDATE vendor_item_prices SET vendor_id=?, item_id=?, size_id=?, operation=?, rate=? WHERE id=?");
            $stmt->execute([
                (int)$_POST['vendor_id'],
                (int)$_POST['item_id'],
                $_POST['size_id'] !== '' ? (int)$_POST['size_id'] : null,
                $_POST['operation'],
                (float)$_POST['rate'],
                (int)$_POST['id']
            ]);
            setFlash('success', 'Pricing updated successfully!');
        } elseif ($_POST['action'] == 'delete') {
            $stmt = $pdo->prepare("DELETE FROM vendor_item_prices WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'Pricing deleted successfully!');
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('vendor_pricing.php');
}

$vendors = $pdo->query("SELECT id, vendor_name FROM vendors ORDER BY vendor_name ASC")->fetchAll();
$items   = $pdo->query("SELECT id, item_name FROM items ORDER BY item_name ASC")->fetchAll();
$sizes   = $pdo->query("SELECT id, size_name FROM item_sizes ORDER BY display_order ASC, size_name ASC")->fetchAll();

$stmt = $pdo->query("
    SELECT vp.*, v.vendor_name, i.item_name, s.size_name
    FROM vendor_item_prices vp
    JOIN vendors v ON vp.vendor_id = v.id
    JOIN items i ON vp.item_id = i.id
    LEFT JOIN item_sizes s ON vp.size_id = s.id
    ORDER BY v.vendor_name, i.item_name, s.display_order, s.size_name, vp.operation
");
$rows = $stmt->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Vendor Pricing Master</h4>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#pricingModal" onclick="resetPricingForm()">
        <i class="bi bi-plus-lg me-2"></i>Add Pricing
    </button>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Vendor</th>
                        <th>Item</th>
                        <th>Size</th>
                        <th>Operation</th>
                        <th class="text-end">Rate</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                    <tr>
                        <td class="ps-4 fw-medium text-dark"><?php echo htmlspecialchars($row['vendor_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['item_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['size_name'] ?? '-'); ?></td>
                        <td><?php echo htmlspecialchars($operations[$row['operation']] ?? $row['operation']); ?></td>
                        <td class="text-end fw-bold"><?php echo number_format($row['rate'], 2); ?></td>
                        <td class="text-end pe-4">
                            <button class="btn btn-sm btn-outline-primary me-1" 
                                onclick='editPricing(<?php echo json_encode($row); ?>)'>
                                <i class="bi bi-pencil"></i>
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo $row['id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($rows)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-5 text-muted">
                            <i class="bi bi-currency-rupee display-6 d-block mb-3"></i>
                            No pricing defined. Add vendor-wise rates here.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Pricing Modal -->
<div class="modal fade" id="pricingModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="pricingModalTitle">Add Pricing</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="pricingAction" value="add">
                <input type="hidden" name="id" id="pricingId">
                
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
                    <label class="form-label text-muted small fw-bold">Item</label>
                    <select name="item_id" id="item_id" class="form-select" required>
                        <option value="">Select Item...</option>
                        <?php foreach ($items as $i): ?>
                            <option value="<?php echo $i['id']; ?>"><?php echo htmlspecialchars($i['item_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Size (optional)</label>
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
                    <label class="form-label text-muted small fw-bold">Rate</label>
                    <input type="number" name="rate" id="rate" class="form-control" step="0.01" required>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Pricing</button>
            </div>
        </form>
    </div>
</div>

<script>
function resetPricingForm() {
    document.getElementById('pricingModalTitle').innerText = 'Add Pricing';
    document.getElementById('pricingAction').value = 'add';
    document.getElementById('pricingId').value = '';
    document.getElementById('vendor_id').value = '';
    document.getElementById('item_id').value = '';
    document.getElementById('size_id').value = '';
    document.getElementById('operation').value = '';
    document.getElementById('rate').value = '';
}

function editPricing(row) {
    document.getElementById('pricingModalTitle').innerText = 'Edit Pricing';
    document.getElementById('pricingAction').value = 'edit';
    document.getElementById('pricingId').value = row.id;
    document.getElementById('vendor_id').value = row.vendor_id;
    document.getElementById('item_id').value = row.item_id;
    document.getElementById('size_id').value = row.size_id || '';
    document.getElementById('operation').value = row.operation;
    document.getElementById('rate').value = row.rate;
    
    new bootstrap.Modal(document.getElementById('pricingModal')).show();
}
</script>

<?php include '../includes/footer.php'; ?>

