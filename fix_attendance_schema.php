<?php
require_once __DIR__ . '/config/db.php';

echo "Updating attendance table schema...\n";

try {
    // 1. Drop the old unique index if it exists
    try {
        $pdo->exec("ALTER TABLE attendance DROP INDEX user_date");
        echo "Dropped old user_date index.\n";
    } catch (Exception $e) {
        echo "Note: Could not drop user_date index (might not exist or already dropped).\n";
    }

    // 2. Make old columns nullable to avoid '0000-00-00' errors in strict mode
    $pdo->exec("ALTER TABLE attendance MODIFY attendance_date DATE NULL");
    echo "Made attendance_date nullable.\n";

    // 3. Ensure atten_date is NOT NULL for the new index (or at least consistent)
    // Actually NULLs are allowed in UNIQUE indexes in MySQL (as distinct), but for attendance we want it non-null.
    $pdo->exec("UPDATE attendance SET atten_date = attendance_date WHERE atten_date IS NULL AND attendance_date IS NOT NULL");
    $pdo->exec("ALTER TABLE attendance MODIFY atten_date DATE NOT NULL");
    echo "Sanitized atten_date.\n";

    // 4. Add the new unique index
    try {
        $pdo->exec("CREATE UNIQUE INDEX user_atten_date ON attendance (user_id, atten_date)");
        echo "Created new user_atten_date index.\n";
    } catch (Exception $e) {
        echo "Note: New index might already exist.\n";
    }

    echo "Attendance schema update complete.\n";

} catch (Exception $e) {
    echo "Critical Error: " . $e->getMessage() . "\n";
}
