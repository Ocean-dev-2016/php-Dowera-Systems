<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] == 'add') {
            $stmt = $pdo->prepare("INSERT INTO items (item_name, unit, size_id, std_cost, description) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([
                sanitize($_POST['item_name']),
                sanitize($_POST['unit'] ?? 'Pcs'),
                (int)($_POST['size_id'] ?? 0),
                (float)($_POST['std_cost'] ?? 0),
                sanitize($_POST['description'] ?? '')
            ]);
            setFlash('success', 'Item added successfully!');
        } elseif ($_POST['action'] == 'edit') {
            $stmt = $pdo->prepare("UPDATE items SET item_name=?, unit=?, size_id=?, std_cost=?, description=? WHERE id=?");
            $stmt->execute([
                sanitize($_POST['item_name']),
                sanitize($_POST['unit'] ?? 'Pcs'),
                (int)($_POST['size_id'] ?? 0),
                (float)($_POST['std_cost'] ?? 0),
                sanitize($_POST['description'] ?? ''),
                (int)$_POST['id']
            ]);
            setFlash('success', 'Item updated successfully!');
        } elseif ($_POST['action'] == 'delete') {
            $stmt = $pdo->prepare("DELETE FROM items WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'Item deleted successfully!');
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('items.php');
}

// Join sizes to show size name in listing
$stmt = $pdo->query("SELECT i.*, s.size_name FROM items i LEFT JOIN item_sizes s ON i.size_id = s.id ORDER BY i.id DESC");
$items = $stmt->fetchAll();

// Load sizes for dropdown in display order
$sizesStmt = $pdo->query("SELECT id, size_name FROM item_sizes ORDER BY display_order ASC, size_name ASC");
$itemSizes = $sizesStmt->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Item Master</h4>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#itemModal" onclick="resetForm()">
        <i class="bi bi-plus-lg me-2"></i>Add Item
    </button>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Item Name</th>
                        <th>Unit</th>
                        <th>Size</th>
                        <th>Std Cost</th>
                        <th>Description</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                    <tr>
                        <td class="ps-4 fw-medium text-dark"><?php echo htmlspecialchars($item['item_name']); ?></td>
                        <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($item['unit']); ?></span></td>
                        <td><?php echo htmlspecialchars($item['size_name'] ?? ''); ?></td>
                        <td><?php echo number_format($item['std_cost'] ?? 0, 2); ?></td>
                        <td><?php echo htmlspecialchars($item['description']); ?></td>
                        <td class="text-end pe-4">
                            <button class="btn btn-sm btn-outline-primary me-1" 
                                onclick='editItem(<?php echo json_encode($item); ?>)'>
                                <i class="bi bi-pencil"></i>
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo $item['id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-5 text-muted">
                            <i class="bi bi-box-seam display-6 d-block mb-3"></i>
                            No items found. Add your first item.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Modal -->
<div class="modal fade" id="itemModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="modalTitle">Add Item</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="action" value="add">
                <input type="hidden" name="id" id="itemId">
                
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Item Name</label>
                    <input type="text" name="item_name" id="item_name" class="form-control" required>
                </div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Unit</label>
                        <select name="unit" id="unit" class="form-select">
                            <option value="Pcs">Pcs</option>
                            <option value="Kg">Kg</option>
                            <option value="Set">Set</option>
                            <option value="Box">Box</option>
                            <option value="Mtr">Mtr</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Size</label>
                        <select name="size_id" id="size_id" class="form-select">
                            <option value="">-- Select Size --</option>
                            <?php foreach ($itemSizes as $size): ?>
                                <option value="<?php echo $size['id']; ?>">
                                    <?php echo htmlspecialchars($size['size_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label text-muted small fw-bold">Std. Cost (Approx)</label>
                        <input type="number" name="std_cost" id="std_cost" class="form-control" step="0.01" value="0.00">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Description</label>
                    <textarea name="description" id="description" class="form-control" rows="3"></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Item</button>
            </div>
        </form>
    </div>
</div>

<script>
function resetForm() {
    document.getElementById('modalTitle').innerText = 'Add Item';
    document.getElementById('action').value = 'add';
    document.getElementById('itemId').value = '';
    document.getElementById('item_name').value = '';
    document.getElementById('unit').value = 'Pcs';
    document.getElementById('size_id').value = '';
    document.getElementById('std_cost').value = '0.00';
    document.getElementById('description').value = '';
}

function editItem(item) {
    document.getElementById('modalTitle').innerText = 'Edit Item';
    document.getElementById('action').value = 'edit';
    document.getElementById('itemId').value = item.id;
    document.getElementById('item_name').value = item.item_name;
    document.getElementById('unit').value = item.unit;
    if (document.getElementById('size_id')) {
        document.getElementById('size_id').value = item.size_id || '';
    }
    document.getElementById('std_cost').value = item.std_cost || 0.00;
    document.getElementById('description').value = item.description;
    
    new bootstrap.Modal(document.getElementById('itemModal')).show();
}
</script>

<?php include '../includes/footer.php'; ?>
