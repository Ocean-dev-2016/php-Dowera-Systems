<?php
require_once __DIR__ . '/config/db.php';

echo "Altering attendance table to match code expectations...\n";

try {
    $cols = $pdo->query("SHOW COLUMNS FROM attendance")->fetchAll(PDO::FETCH_COLUMN);
    
    $changes = [
        'atten_date' => "ALTER TABLE attendance ADD COLUMN atten_date DATE NULL AFTER user_id",
        'clock_in'   => "ALTER TABLE attendance ADD COLUMN clock_in DATETIME NULL AFTER atten_date",
        'clock_out'  => "ALTER TABLE attendance ADD COLUMN clock_out DATETIME NULL AFTER clock_in",
        'lat_in'     => "ALTER TABLE attendance ADD COLUMN lat_in DECIMAL(10,8) NULL AFTER clock_out",
        'lon_in'     => "ALTER TABLE attendance ADD COLUMN lon_in DECIMAL(11,8) NULL AFTER lat_in",
        'lat_out'    => "ALTER TABLE attendance ADD COLUMN lat_out DECIMAL(10,8) NULL AFTER lon_in",
        'lon_out'    => "ALTER TABLE attendance ADD COLUMN lon_out DECIMAL(11,8) NULL AFTER lat_out",
        'total_hours'=> "ALTER TABLE attendance ADD COLUMN total_hours DECIMAL(5,2) DEFAULT '0.00' AFTER lon_out"
    ];

    foreach ($changes as $col => $sql) {
        if (!in_array($col, $cols)) {
            echo "Adding $col... ";
            $pdo->exec($sql);
            echo "Done.\n";
        }
    }

    // Try to migrate some data if old columns exist
    if (in_array('attendance_date', $cols)) {
        echo "Migrating data from old columns...\n";
        $pdo->exec("UPDATE attendance SET atten_date = attendance_date WHERE atten_date IS NULL");
        // For clock_in, we might need to combine date and time if they were separate
        if (in_array('check_in_time', $cols)) {
            $pdo->exec("UPDATE attendance SET clock_in = CONCAT(attendance_date, ' ', check_in_time) WHERE clock_in IS NULL AND attendance_date IS NOT NULL AND check_in_time IS NOT NULL");
        }
        if (in_array('check_out_time', $cols)) {
            $pdo->exec("UPDATE attendance SET clock_out = CONCAT(attendance_date, ' ', check_out_time) WHERE clock_out IS NULL AND attendance_date IS NOT NULL AND check_out_time IS NOT NULL");
        }
        if (in_array('check_in_lat', $cols)) {
            $pdo->exec("UPDATE attendance SET lat_in = check_in_lat WHERE lat_in IS NULL");
        }
        if (in_array('check_in_lng', $cols)) {
            $pdo->exec("UPDATE attendance SET lon_in = check_in_lng WHERE lon_in IS NULL");
        }
    }

    echo "Attendance migration complete.\n";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
