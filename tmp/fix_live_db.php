<?php
/**
 * Database Fix Page - Run this on Live Server
 * Access: http://your-domain/tmp/fix_live_db.php
 * 
 * This will check and add missing columns to your database tables
 */

defined('BASEPATH') or define('BASEPATH', true);

// Get database credentials from config
$host = 'localhost';
$isLocal = ($_SERVER['HTTP_HOST'] === 'localhost' || $_SERVER['SERVER_ADDR'] === '127.0.0.1' || $_SERVER['SERVER_ADDR'] === '::1');

if ($isLocal) {
    $db_name  = 'dowera_lms';
    $username = 'root';
    $password = '';
} else {
    // LIVE Server Credentials - UPDATE THESE IF NEEDED
    $db_name  = 'dowera_crm';  // Your live database name
    $username = 'dowera_crm';  // Your live username
    $password = 'zY$&Su(?]v39'; // Your live password
}

echo "<h1>🔧 Database Fix Tool</h1>";
echo "<pre style='background:#f5f5f5;padding:15px;border-radius:5px;'>";

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db_name;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    echo "✅ Connected to database: $db_name\n\n";
    
    $results = [];
    
    // ===== DEALERS TABLE =====
    echo "=== Checking DEALERS table ===\n";
    $cols = $pdo->query("DESCRIBE dealers")->fetchAll(PDO::FETCH_COLUMN);
    
    $dealerCols = [
        'country' => "ALTER TABLE dealers ADD COLUMN country VARCHAR(100) NULL",
        'country_id' => "ALTER TABLE dealers ADD COLUMN country_id INT(11) NULL",
        'state_id' => "ALTER TABLE dealers ADD COLUMN state_id INT(11) NULL",
        'city_id' => "ALTER TABLE dealers ADD COLUMN city_id INT(11) NULL",
    ];
    
    foreach ($dealerCols as $col => $sql) {
        if (!in_array($col, $cols)) {
            try {
                $pdo->exec($sql);
                echo "✅ Added column: dealers.$col\n";
            } catch (Exception $e) {
                echo "❌ Failed to add $col: " . $e->getMessage() . "\n";
            }
        } else {
            echo "✓ Column exists: dealers.$col\n";
        }
    }
    
    // ===== INQUIRIES TABLE =====
    echo "\n=== Checking INQUIRIES table ===\n";
    $cols = $pdo->query("DESCRIBE inquiries")->fetchAll(PDO::FETCH_COLUMN);
    
    $inquiryCols = [
        'lost_reason' => "ALTER TABLE inquiries ADD COLUMN lost_reason TEXT NULL",
        'basic_customer_name' => "ALTER TABLE inquiries ADD COLUMN basic_customer_name VARCHAR(150) NULL",
        'basic_contact_person' => "ALTER TABLE inquiries ADD COLUMN basic_contact_person VARCHAR(120) NULL",
        'basic_mobile' => "ALTER TABLE inquiries ADD COLUMN basic_mobile VARCHAR(20) NULL",
        'basic_alt_mobile' => "ALTER TABLE inquiries ADD COLUMN basic_alt_mobile VARCHAR(20) NULL",
        'basic_email' => "ALTER TABLE inquiries ADD COLUMN basic_email VARCHAR(120) NULL",
        'basic_address' => "ALTER TABLE inquiries ADD COLUMN basic_address TEXT NULL",
        'basic_country_id' => "ALTER TABLE inquiries ADD COLUMN basic_country_id INT(11) NULL",
        'basic_state_id' => "ALTER TABLE inquiries ADD COLUMN basic_state_id INT(11) NULL",
        'basic_city_id' => "ALTER TABLE inquiries ADD COLUMN basic_city_id INT(11) NULL",
        'basic_pincode' => "ALTER TABLE inquiries ADD COLUMN basic_pincode VARCHAR(10) NULL",
        'site_type_id' => "ALTER TABLE inquiries ADD COLUMN site_type_id INT(11) NULL",
        'budget' => "ALTER TABLE inquiries ADD COLUMN budget DECIMAL(12,2) NULL",
        'notes' => "ALTER TABLE inquiries ADD COLUMN notes TEXT NULL",
    ];
    
    foreach ($inquiryCols as $col => $sql) {
        if (!in_array($col, $cols)) {
            try {
                $pdo->exec($sql);
                echo "✅ Added column: inquiries.$col\n";
            } catch (Exception $e) {
                echo "❌ Failed to add $col: " . $e->getMessage() . "\n";
            }
        } else {
            echo "✓ Column exists: inquiries.$col\n";
        }
    }
    
    // ===== ARCHITECTS TABLE =====
    echo "\n=== Checking ARCHITECTS table ===\n";
    $cols = $pdo->query("DESCRIBE architects")->fetchAll(PDO::FETCH_COLUMN);
    
    $archCols = [
        'country' => "ALTER TABLE architects ADD COLUMN country VARCHAR(100) NULL",
        'country_id' => "ALTER TABLE architects ADD COLUMN country_id INT(11) NULL",
        'state_id' => "ALTER TABLE architects ADD COLUMN state_id INT(11) NULL",
        'city_id' => "ALTER TABLE architects ADD COLUMN city_id INT(11) NULL",
    ];
    
    foreach ($archCols as $col => $sql) {
        if (!in_array($col, $cols)) {
            try {
                $pdo->exec($sql);
                echo "✅ Added column: architects.$col\n";
            } catch (Exception $e) {
                echo "❌ Failed to add $col: " . $e->getMessage() . "\n";
            }
        } else {
            echo "✓ Column exists: architects.$col\n";
        }
    }
    
    // ===== CUSTOMERS TABLE =====
    echo "\n=== Checking CUSTOMERS table ===\n";
    $cols = $pdo->query("DESCRIBE customers")->fetchAll(PDO::FETCH_COLUMN);
    
    $custCols = [
        'country' => "ALTER TABLE customers ADD COLUMN country VARCHAR(100) NULL",
        'country_id' => "ALTER TABLE customers ADD COLUMN country_id INT(11) NULL",
        'state_id' => "ALTER TABLE customers ADD COLUMN state_id INT(11) NULL",
        'city_id' => "ALTER TABLE customers ADD COLUMN city_id INT(11) NULL",
    ];
    
    foreach ($custCols as $col => $sql) {
        if (!in_array($col, $cols)) {
            try {
                $pdo->exec($sql);
                echo "✅ Added column: customers.$col\n";
            } catch (Exception $e) {
                echo "❌ Failed to add $col: " . $e->getMessage() . "\n";
            }
        } else {
            echo "✓ Column exists: customers.$col\n";
        }
    }
    
    // ===== CREATE MASTER TABLES =====
    echo "\n=== Creating Master Tables (if not exist) ===\n";
    
    $pdo->exec("CREATE TABLE IF NOT EXISTS `countries` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `country_name` varchar(100) NOT NULL,
        `is_active` tinyint(1) DEFAULT 1,
        `created_by` int(11) DEFAULT NULL,
        `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `country_name` (`country_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "✅ Table: countries\n";
    
    $pdo->exec("CREATE TABLE IF NOT EXISTS `states` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `country_id` int(11) NOT NULL,
        `state_name` varchar(120) NOT NULL,
        `is_active` tinyint(1) DEFAULT 1,
        `created_by` int(11) DEFAULT NULL,
        `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `country_state` (`country_id`,`state_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "✅ Table: states\n";
    
    $pdo->exec("CREATE TABLE IF NOT EXISTS `cities` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `state_id` int(11) NOT NULL,
        `city_name` varchar(120) NOT NULL,
        `is_active` tinyint(1) DEFAULT 1,
        `created_by` int(11) DEFAULT NULL,
        `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `state_city` (`state_id`,`city_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "✅ Table: cities\n";
    
    $pdo->exec("CREATE TABLE IF NOT EXISTS `site_types` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `site_type_name` varchar(100) NOT NULL,
        `description` text DEFAULT NULL,
        `is_active` tinyint(1) DEFAULT 1,
        `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "✅ Table: site_types\n";
    
    $pdo->exec("CREATE TABLE IF NOT EXISTS `inquiry_statuses` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `type` enum('Inquiry','Followup') NOT NULL DEFAULT 'Inquiry',
        `status_name` varchar(100) NOT NULL,
        `display_order` int(11) DEFAULT 1,
        `color1` varchar(20) DEFAULT '#3b82f6',
        `color2` varchar(20) DEFAULT '#1d4ed8',
        `text_color` varchar(20) DEFAULT '#ffffff',
        `is_default` tinyint(1) DEFAULT 0,
        `is_active` tinyint(1) DEFAULT 1,
        `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "✅ Table: inquiry_statuses\n";
    
    // Seed inquiry statuses
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM inquiry_statuses")->fetchColumn();
    if ($cnt === 0) {
        $seeds = [
            ['Inquiry','New Lead',1,'#1d4ed8','#1e3a8a','#ffffff',1],
            ['Inquiry','In Progress',2,'#d97706','#92400e','#ffffff',0],
            ['Inquiry','Qualified',3,'#7c3aed','#5b21b6','#ffffff',0],
            ['Inquiry','Proposal',4,'#ea580c','#9a3412','#ffffff',0],
            ['Inquiry','Won',5,'#059669','#064e3b','#ffffff',0],
            ['Inquiry','Lost',6,'#dc2626','#7f1d1d','#ffffff',0],
            ['Inquiry','On Hold',7,'#f97316','#7c2d12','#ffffff',0],
            ['Inquiry','Unqualified',8,'#6b7280','#374151','#ffffff',0],
        ];
        $ins = $pdo->prepare("INSERT INTO inquiry_statuses (type,status_name,display_order,color1,color2,text_color,is_default) VALUES (?,?,?,?,?,?,?)");
        foreach ($seeds as $s) $ins->execute($s);
        echo "✅ Seeded inquiry statuses\n";
    }
    
    echo "\n🎉 Database fix completed!\n";
    echo "=====================================\n";
    echo "Now try accessing dealers.php page again.\n";
    
} catch (PDOException $e) {
    echo "❌ Database Error: " . $e->getMessage() . "\n";
    echo "\n⚠️ Make sure database credentials are correct in this file.\n";
}

echo "</pre>";
echo "<h3><a href='../pages/dealers.php'>Go to Dealers Page →</a></h3>";
