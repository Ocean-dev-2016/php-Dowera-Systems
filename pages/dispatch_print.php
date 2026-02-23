<?php
require_once '../config/db.php';
require_once '../includes/functions.php';

if (!isset($_GET['id'])) {
    die("Invalid Dispatch ID");
}

$stmt = $pdo->prepare("
    SELECT d.*, o.order_no, o.order_date, c.customer_name AS company_name, c.address, c.contact_person, c.phone,
           i.item_name, i.unit, i.description
    FROM dispatches d
    JOIN order_items oi ON d.order_item_id = oi.id
    JOIN orders o ON oi.order_id = o.id
    JOIN customers c ON o.customer_id = c.id
    JOIN items i ON oi.item_id = i.id
    WHERE d.id = ?
");
$stmt->execute([$_GET['id']]);
$data = $stmt->fetch();

if (!$data) die("Dispatch Record Not Found");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Dispatch Slip - <?php echo $data['dispatch_no']; ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #fff; color: #000; font-family: 'Times New Roman', serif; }
        .invoice-box {
            max-width: 800px;
            margin: auto;
            padding: 30px;
            border: 1px solid #eee;
            box-shadow: 0 0 10px rgba(0, 0, 0, 0.15);
            font-size: 16px;
            line-height: 24px;
        }
        @media print {
            .invoice-box { box-shadow: none; border: 0; }
            .no-print { display: none; }
            body { margin: 0; padding: 0; }
        }
        .header-title { font-size: 24px; font-weight: bold; text-transform: uppercase; border-bottom: 2px solid #000; padding-bottom: 10px; margin-bottom: 20px; }
        .table-bordered th, .table-bordered td { border: 1px solid #000 !important; }
    </style>
</head>
<body>

<div class="invoice-box">
    <div class="text-center mb-4 no-print">
        <button onclick="window.print()" class="btn btn-primary">Print Slip</button>
        <button onclick="window.close()" class="btn btn-secondary">Close</button>
    </div>

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold m-0">MATRU KRUPA ENTERPRISE</h2>
            <p class="m-0 small">Manufacturing & Engineering Job Work</p>
            <p class="m-0 small">Ahmedabad, Gujarat</p>
        </div>
        <div class="text-end">
            <h4 class="fw-bold">DELIVERY CHALLAN</h4>
            <p class="m-0"><strong>No:</strong> <?php echo $data['dispatch_no']; ?></p>
            <p class="m-0"><strong>Date:</strong> <?php echo date('d-m-Y', strtotime($data['dispatch_date'])); ?></p>
        </div>
    </div>

    <div class="row mb-4 border p-3 mx-0">
        <div class="col-6 border-end">
            <strong>To:</strong><br>
            <h5 class="fw-bold my-2"><?php echo $data['company_name']; ?></h5>
            <?php echo nl2br($data['address']); ?><br>
            Create: <?php echo $data['contact_person']; ?> (<?php echo $data['phone']; ?>)
        </div>
        <div class="col-6 ps-4">
            <strong>Order Reference:</strong><br>
            Order No: <?php echo $data['order_no']; ?><br>
            Order Date: <?php echo date('d-m-Y', strtotime($data['order_date'])); ?>
        </div>
    </div>

    <table class="table table-bordered">
        <thead>
            <tr class="text-center bg-light">
                <th style="width: 50px;">#</th>
                <th>Item Description</th>
                <th style="width: 100px;">Unit</th>
                <th style="width: 100px;">Quantity</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="text-center">1</td>
                <td>
                    <strong><?php echo $data['item_name']; ?></strong><br>
                    <small><?php echo $data['description']; ?></small>
                </td>
                <td class="text-center"><?php echo $data['unit']; ?></td>
                <td class="text-center fw-bold fs-5"><?php echo $data['quantity']; ?></td>
            </tr>
        </tbody>
    </table>

    <div class="mt-4">
        <strong>Notes / Vehicle No:</strong>
        <p class="border-bottom pb-2"><?php echo $data['notes'] ?: '_________________________'; ?></p>
    </div>

    <div class="row mt-5 pt-5 text-center">
        <div class="col-6">
            <p class="border-top w-75 mx-auto pt-2">Receiver's Signature</p>
        </div>
        <div class="col-6">
            <p class="border-top w-75 mx-auto pt-2">For, Matru Krupa Enterprise</p>
        </div>
    </div>
</div>

</body>
</html>
