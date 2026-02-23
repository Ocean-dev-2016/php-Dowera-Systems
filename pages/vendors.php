<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] == 'add') {
            $stmt = $pdo->prepare("INSERT INTO vendors (vendor_name) VALUES (?)");
            $stmt->execute([sanitize($_POST['vendor_name'])]);
            setFlash('success', 'Vendor added successfully!');
        } elseif ($_POST['action'] == 'edit') {
            $stmt = $pdo->prepare("UPDATE vendors SET vendor_name=? WHERE id=?");
            $stmt->execute([
                sanitize($_POST['vendor_name']),
                (int)$_POST['id']
            ]);
            setFlash('success', 'Vendor updated successfully!');
        } elseif ($_POST['action'] == 'delete') {
            $stmt = $pdo->prepare("DELETE FROM vendors WHERE id=?");
            $stmt->execute([(int)$_POST['id']]);
            setFlash('success', 'Vendor deleted successfully!');
        }
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('vendors.php');
}

$stmt = $pdo->query("SELECT * FROM vendors ORDER BY vendor_name ASC");
$vendors = $stmt->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h4 class="mb-0 text-primary-dark fw-bold">Vendor Master</h4>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#vendorModal" onclick="resetVendorForm()">
        <i class="bi bi-plus-lg me-2"></i>Add Vendor
    </button>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary">
                    <tr>
                        <th class="ps-4">Vendor Name</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($vendors as $vendor): ?>
                    <tr>
                        <td class="ps-4 fw-medium text-dark"><?php echo htmlspecialchars($vendor['vendor_name']); ?></td>
                        <td class="text-end pe-4">
                            <button class="btn btn-sm btn-outline-primary me-1" 
                                onclick='editVendor(<?php echo json_encode($vendor); ?>)'>
                                <i class="bi bi-pencil"></i>
                            </button>
                            <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo $vendor['id']; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($vendors)): ?>
                    <tr>
                        <td colspan="2" class="text-center py-5 text-muted">
                            <i class="bi bi-building-gear display-6 d-block mb-3"></i>
                            No vendors found. Add your first vendor.
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Add/Edit Vendor Modal -->
<div class="modal fade" id="vendorModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="vendorModalTitle">Add Vendor</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="vendorAction" value="add">
                <input type="hidden" name="id" id="vendorId">
                
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Vendor Name</label>
                    <input type="text" name="vendor_name" id="vendor_name" class="form-control" required>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Vendor</button>
            </div>
        </form>
    </div>
</div>

<script>
function resetVendorForm() {
    document.getElementById('vendorModalTitle').innerText = 'Add Vendor';
    document.getElementById('vendorAction').value = 'add';
    document.getElementById('vendorId').value = '';
    document.getElementById('vendor_name').value = '';
}

function editVendor(vendor) {
    document.getElementById('vendorModalTitle').innerText = 'Edit Vendor';
    document.getElementById('vendorAction').value = 'edit';
    document.getElementById('vendorId').value = vendor.id;
    document.getElementById('vendor_name').value = vendor.vendor_name;
    
    new bootstrap.Modal(document.getElementById('vendorModal')).show();
}
</script>

<?php include '../includes/footer.php'; ?>

