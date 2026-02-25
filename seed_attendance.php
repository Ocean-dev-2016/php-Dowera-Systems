<?php
require_once __DIR__ . '/config/db.php';

echo "Adding sample attendance data...\n";

$users = $pdo->query("SELECT id FROM users WHERE is_active = 1 LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);

if (empty($users)) {
    echo "No active users found to add attendance for.\n";
    exit;
}

$statuses = ['Present', 'Late'];
$dates = [];
for ($i = 0; $i < 7; $i++) {
    $dates[] = date('Y-m-d', strtotime("-$i days"));
}

$stmt = $pdo->prepare("INSERT INTO attendance (user_id, atten_date, clock_in, clock_out, lat_in, lon_in, status, total_hours) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");

foreach ($users as $userId) {
    foreach ($dates as $date) {
        // Randomly skip some days
        if (rand(0, 5) === 0) continue;

        $inTime = "$date " . str_pad(rand(8, 10), 2, '0', STR_PAD_LEFT) . ":" . str_pad(rand(0, 59), 2, '0', STR_PAD_LEFT) . ":00";
        $outTime = "$date " . str_pad(rand(17, 19), 2, '0', STR_PAD_LEFT) . ":" . str_pad(rand(0, 59), 2, '0', STR_PAD_LEFT) . ":00";
        
        $status = (strtotime($inTime) > strtotime("$date 09:15:00")) ? 'Late' : 'Present';
        
        $start = new DateTime($inTime);
        $end = new DateTime($outTime);
        $hours = round($start->diff($end)->h + ($start->diff($end)->i / 60), 2);

        try {
            // Check if record already exists
            $chk = $pdo->prepare("SELECT id FROM attendance WHERE user_id = ? AND atten_date = ?");
            $chk->execute([$userId, $date]);
            if (!$chk->fetch()) {
                $stmt->execute([
                    $userId,
                    $date,
                    $inTime,
                    $outTime,
                    21.1702, // Sample Lat (Surat)
                    72.8311, // Sample Lon
                    $status,
                    $hours
                ]);
            }
        } catch (Exception $e) {
            echo "Error adding record: " . $e->getMessage() . "\n";
        }
    }
}

echo "Sample attendance data added successfully.\n";
