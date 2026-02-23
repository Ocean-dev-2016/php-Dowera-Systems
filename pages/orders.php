<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete') {
    try {
        $stmt = $pdo->prepare("DELETE FROM orders WHERE id=?");
        $stmt->execute([(int)$_POST['id']]);
        setFlash('success', 'Order deleted successfully!');
    } catch (PDOException $e) {
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
    redirect('orders.php');
}

$stmt = $pdo->query("
    SELECT o.*, c.customer_name AS company_name 
    FROM orders o 
    JOIN customers c ON o.customer_id = c.id 
    ORDER BY o.id DESC
");
$orders = $stmt->fetchAll();

include '../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4 fade-in">
    <div>
        <h4 class="fw-bold text-dark mb-1">Orders</h4>
        <p class="text-muted mb-0">Manage and track customer orders.</p>
    </div>
    <a href="order_create.php" class="btn btn-primary shadow-sm">
        <i class="bi bi-plus-lg me-2"></i>Create Order
    </a>
</div>

<div class="card border-0 shadow-sm fade-in">
    <div class="card-header bg-white py-3 border-0">
        <div class="row g-3 align-items-center">
            <div class="col-md-4">
                <div class="input-group">
                    <span class="input-group-text bg-light border-end-0"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control border-start-0 bg-light" placeholder="Search orders...">
                </div>
            </div>
            <div class="col-md-8 text-md-end">
                <div class="btn-group">
                    <button type="button" class="btn btn-outline-light text-dark border fw-medium active">All</button>
                    <button type="button" class="btn btn-outline-light text-dark border fw-medium">Pending</button>
                    <button type="button" class="btn btn-outline-light text-dark border fw-medium">Production</button>
                    <button type="button" class="btn btn-outline-light text-dark border fw-medium">Completed</button>
                </div>
            </div>
        </div>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive" style="min-height: 400px;">
            <table class="table table-hover align-middle mb-0">
                <thead class="bg-light text-secondary text-uppercase fs-7 fw-bold">
                    <tr>
                        <th class="ps-4">Order No</th>
                        <th>Customer</th>
                        <th>Date</th>
                        <th>Delivery</th>
                        <th>Status</th>
                        <th>Progress</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody class="fs-7">
                    <?php foreach ($orders as $order): ?>
                    <tr>
                        <td class="ps-4 fw-bold text-primary">
                            <a href="order_details.php?id=<?php echo $order['id']; ?>" class="text-decoration-none text-primary">
                                #<?php echo htmlspecialchars($order['order_no']); ?>
                            </a>
                        </td>
                        <td class="fw-medium text-dark"><?php echo htmlspecialchars($order['company_name']); ?></td>
                        <td class="text-muted"><?php echo date('d M, Y', strtotime($order['order_date'])); ?></td>
                        <td>
                            <?php if($order['delivery_date']): ?>
                                <span class="d-flex align-items-center gap-1 <?php echo strtotime($order['delivery_date']) < time() ? 'text-danger' : 'text-dark'; ?>">
                                    <i class="bi bi-calendar-event"></i> <?php echo date('d M', strtotime($order['delivery_date'])); ?>
                                </span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php 
                                $statusClass = match($order['status']) {
                                    'Pending' => 'bg-warning-soft text-warning',
                                    'In Production' => 'bg-primary-soft text-primary',
                                    'Completed' => 'bg-success-soft text-success',
                                    'Cancelled' => 'bg-danger-soft text-danger',
                                    default => 'bg-secondary-soft text-secondary'
                                };
                                $bgClass = str_replace(['text-warning', 'text-primary', 'text-success', 'text-danger', 'text-secondary'], 
                                                       ['bg-warning', 'bg-primary', 'bg-success', 'bg-danger', 'bg-secondary'], $statusClass);
                                $bgClass = str_replace('-soft', '', $bgClass); // Fallback if soft vars not defined, but we define them in CSS
                            ?>
                            <span class="badge rounded-pill fw-bold <?php echo $statusClass; ?>" style="background-color: var(--<?php echo explode('-', $statusClass)[1]; ?>-soft); color: var(--<?php echo explode('-', $statusClass)[1]; ?>-color);">
                                <?php echo $order['status']; ?>
                            </span>
                        </td>
                        <td style="width: 150px;">
                            <!-- Placeholder progress (real calculation in details page) -->
                            <div class="progress" style="height: 4px;">
                                <div class="progress-bar bg-primary" style="width: 45%"></div>
                            </div>
                        </td>
                        <td class="text-end pe-4">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-light border-0" type="button" data-bs-toggle="dropdown">
                                    <i class="bi bi-three-dots-vertical"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end border-0 shadow-sm">
                                    <li><a class="dropdown-item" href="order_details.php?id=<?php echo $order['id']; ?>"><i class="bi bi-eye me-2 text-muted"></i>View Details</a></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        <form method="POST" onsubmit="return confirm('Delete this order?');">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?php echo $order['id']; ?>">
                                            <button type="submit" class="dropdown-item text-danger"><i class="bi bi-trash me-2"></i>Delete</button>
                                        </form>
                                    </li>
                                </ul>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($orders)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">
                            <div class="mb-3"><i class="bi bi-inbox fs-1 opacity-25"></i></div>
                            <p class="mb-0">No active orders found</p>
                            <small>Start by creating a new order above.</small>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer bg-white border-0 py-3 d-flex justify-content-between align-items-center">
        <small class="text-muted">Showing <?php echo count($orders); ?> orders</small>
        <!-- Pagination Placeholder -->
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <li class="page-item disabled"><a class="page-link" href="#">Previous</a></li>
                <li class="page-item active"><a class="page-link" href="#">1</a></li>
                <li class="page-item"><a class="page-link" href="#">Next</a></li>
            </ul>
        </nav>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
