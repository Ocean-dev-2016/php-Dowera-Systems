<?php
require_once '../config/db.php';
require_once '../includes/functions.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

if ($action == 'get_items' && isset($_GET['order_id'])) {
    $stmt = $pdo->prepare("
        SELECT oi.id, oi.item_id, i.item_name, oi.quantity, i.unit 
        FROM order_items oi 
        JOIN items i ON oi.item_id = i.id 
        WHERE oi.order_id = ?
    ");
    $stmt->execute([$_GET['order_id']]);
    echo json_encode($stmt->fetchAll());
    exit;
}

if ($action == 'get_balance' && isset($_GET['order_item_id']) && isset($_GET['stage'])) {
    $order_item_id = $_GET['order_item_id'];
    $stage = $_GET['stage'];

    // Get Total Ordered Qty
    $stmt = $pdo->prepare("SELECT quantity FROM order_items WHERE id = ?");
    $stmt->execute([$order_item_id]);
    $orderQty = $stmt->fetchColumn();

    // Get Previous Stage and Inputs
    $balance = 0;

    if ($stage == 'Casting') {
        // Balance = Order Qty - Sum of Input for Casting
        $stmt = $pdo->prepare("SELECT SUM(input_qty) FROM production_logs WHERE order_item_id = ? AND stage = 'Casting'");
        $stmt->execute([$order_item_id]);
        $used = $stmt->fetchColumn() ?: 0;
        $balance = $orderQty - $used;
    } else {
        $prevStage = match($stage) {
            'Turning' => 'Casting',
            'Buffing' => 'Turning',
            default => ''
        };

        if ($prevStage) {
            // Get Good Qty from Prev Stage
            $stmt = $pdo->prepare("SELECT SUM(good_qty) FROM production_logs WHERE order_item_id = ? AND stage = ?");
            $stmt->execute([$order_item_id, $prevStage]);
            $prevGood = $stmt->fetchColumn() ?: 0;

            // Get Input Qty from Current Stage
            $stmt = $pdo->prepare("SELECT SUM(input_qty) FROM production_logs WHERE order_item_id = ? AND stage = ?");
            $stmt->execute([$order_item_id, $stage]);
            $currentUsed = $stmt->fetchColumn() ?: 0;

            $balance = $prevGood - $currentUsed;
        }
    }

    echo json_encode(['balance' => max(0, $balance)]);
    exit;
}

if ($action == 'get_buffing_qty' && isset($_GET['order_item_id'])) {
    $order_item_id = $_GET['order_item_id'];
    
    // Check for Buffing logs
    $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM production_logs WHERE order_item_id = ? AND stage = 'Buffing'");
    $stmtCheck->execute([$order_item_id]);
    $hasBuffingLogs = $stmtCheck->fetchColumn() > 0;

    if ($hasBuffingLogs) {
        // Get Buffing Good Qty
        $stmt = $pdo->prepare("SELECT SUM(good_qty) FROM production_logs WHERE order_item_id = ? AND stage = 'Buffing'");
        $stmt->execute([$order_item_id]);
        $buffingGood = $stmt->fetchColumn() ?: 0;
    } else {
        // Fallback to Order Quantity if no buffing logs (Direct Allocation)
        $stmt = $pdo->prepare("SELECT quantity FROM order_items WHERE id = ?");
        $stmt->execute([$order_item_id]);
        $buffingGood = $stmt->fetchColumn() ?: 0;
    }
    
    // Get Already Allocated Qty from material_allocations
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(allocated_qty), 0) FROM material_allocations WHERE order_item_id = ?");
    $stmt->execute([$order_item_id]);
    $alreadyAllocated = $stmt->fetchColumn() ?: 0;
    
    $available = max(0, $buffingGood - $alreadyAllocated);
    
    echo json_encode(['buffing_qty' => $available]);
    exit;
}

if ($action == 'get_order_details' && isset($_GET['order_id'])) {
    $order_id = $_GET['order_id'];
    
    // Fetch Items
    $stmt = $pdo->prepare("
        SELECT oi.*, i.item_name, i.unit 
        FROM order_items oi 
        JOIN items i ON oi.item_id = i.id 
        WHERE oi.order_id = ?
    ");
    $stmt->execute([$order_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch Production Summary for these items
    foreach ($items as &$item) {
        $stmtProd = $pdo->prepare("
            SELECT stage, SUM(good_qty) as good, SUM(rejected_qty) as rejected 
            FROM production_logs 
            WHERE order_item_id = ? 
            GROUP BY stage
        ");
        $stmtProd->execute([$item['id']]);
        $item['production'] = $stmtProd->fetchAll(PDO::FETCH_ASSOC);
    }

    echo json_encode($items);
    exit;
}
?>
