<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] == 'add') {
            $stmt = $pdo->prepare("INSERT INTO item_sizes (size_name, display_order) VALUES (?, ?)");
            $stmt->execute([
                sanitize($_POST['size_name']),
                (int)($_POST['display_order'] ?? 0)
            ]);
            setFlash('success', 'Item size added successfully!');
        } elseif ($_POST['action'] == 'edit') {
            $stmt = $pdo->prepare("UPDATE item_sizes SET size_name=?, display_order=? WHERE id=?");
            $stmt->execute([
                sanitize($_POST['size_name']),
                (int)($_POST['display_order'] ?? 0),
                (int)$_POST['id']
            ]);
            setFlash('success', 'Item size updated successfully!');
        } elseif ($_POST['action'] == 'delete') {
            $stmt = $pdo->prepare("DELETE FROM item_sizes WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'Item size deleted successfully!');
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('item_sizes.php');
}

$stmt = $pdo->query("SELECT * FROM item_sizes ORDER BY display_order ASC, size_name ASC");
$sizes = $stmt->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Item Size Master</h4>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#sizeModal" onclick="resetSizeForm()">
        <i class="bi bi-plus-lg me-2"></i>Add Size
    </button>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Size Name</th>
                        <th>Display Order</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sizes as $size): ?>
                    <tr>
                        <td class="ps-4 fw-medium text-dark"><?php echo htmlspecialchars($size['size_name']); ?></td>
                        <td><?php echo htmlspecialchars($size['display_order']); ?></td>
                        <td class="text-end pe-4">
                            <button class="btn btn-sm btn-outline-primary me-1" 
                                onclick='editSize(<?php echo json_encode($size); ?>)'>
                                <i class="bi bi-pencil"></i>
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo $size['id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($sizes)): ?>
                    <tr>
                        <td colspan="3" class="text-center py-5 text-muted">
                            <i class="bi bi-arrows-expand display-6 d-block mb-3"></i>
                            No sizes found. Add your first item size.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Size Modal -->
<div class="modal fade" id="sizeModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="sizeModalTitle">Add Size</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="sizeAction" value="add">
                <input type="hidden" name="id" id="sizeId">
                
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Size Name</label>
                    <input type="text" name="size_name" id="size_name" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Display Order</label>
                    <input type="number" name="display_order" id="display_order" class="form-control" value="0">
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Size</button>
            </div>
        </form>
    </div>
</div>

<script>
function resetSizeForm() {
    document.getElementById('sizeModalTitle').innerText = 'Add Size';
    document.getElementById('sizeAction').value = 'add';
    document.getElementById('sizeId').value = '';
    document.getElementById('size_name').value = '';
    document.getElementById('display_order').value = '0';
}

function editSize(size) {
    document.getElementById('sizeModalTitle').innerText = 'Edit Size';
    document.getElementById('sizeAction').value = 'edit';
    document.getElementById('sizeId').value = size.id;
    document.getElementById('size_name').value = size.size_name;
    document.getElementById('display_order').value = size.display_order || 0;
    
    new bootstrap.Modal(document.getElementById('sizeModal')).show();
}
</script>

<?php include '../includes/footer.php'; ?>

