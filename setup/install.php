x<?php
/**
 * Dowera LMS — Database Setup Script
 * Run: http://localhost/Dowera_Systems/setup/install.php?key=dowera2026
 * Delete this folder after setup.
 */

$setupKey = $_GET['key'] ?? '';
if ($setupKey !== 'dowera2026') {
    http_response_code(403);
    die('<pre style="font-family:monospace;padding:2rem;background:#0d0d0d;color:#e5e5e5;">
⚠️  Access Denied.
Use: /Dowera_Systems/setup/install.php?key=dowera2026</pre>');
}

$host    = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'doweracrmerp';

echo '<!DOCTYPE html><html><head>
<meta charset="UTF-8">
<title>Dowera LMS Setup</title>
<style>
body { font-family:monospace; background:#0d0d0d; color:#e5e5e5; padding:2rem; line-height:2; }
.ok   { color:#4ade80; }
.err  { color:#f87171; }
.info { color:#60a5fa; }
.warn { color:#fbbf24; }
h2   { color:#CC0000; font-family:sans-serif; margin-bottom:1rem; }
hr   { border-color:#333; margin:1rem 0; }
pre  { background:#111; border:1px solid #333; padding:1rem; border-radius:8px; overflow-x:auto; color:#ccc; font-size:0.85rem; }
a    { color:#CC0000; }
</style></head><body>';

echo "<h2>⚙️ Dowera LMS — Database Setup</h2><hr>";

// Use mysqli for multi-statement execution
$conn = new mysqli($host, $db_user, $db_pass);
if ($conn->connect_error) {
    die("<span class='err'>✗ Connection failed: " . htmlspecialchars($conn->connect_error) . "</span></body></html>");
}
$conn->set_charset('utf8mb4');

// Create database
if ($conn->query("CREATE DATABASE IF NOT EXISTS `$db_name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
    echo "<span class='ok'>✓ Database '$db_name' ready.</span><br>";
} else {
    die("<span class='err'>✗ Could not create database: " . htmlspecialchars($conn->error) . "</span></body></html>");
}

$conn->select_db($db_name);

// Drop all tables in reverse FK order to ensure clean install on re-run
$dropTables = [
    'api_tokens', 'notifications', 'attendance', 'visits',
    'followups', 'inquiry_activities', 'inquiries',
    'cities', 'states', 'countries',
    'customers', 'architects', 'dealers',
    'inquiry_statuses', 'inquiry_sources', 'role_permissions', 'permissions',
    'users', 'roles', 'settings'
];
foreach ($dropTables as $tbl) {
    $conn->query("SET FOREIGN_KEY_CHECKS=0");
    $conn->query("DROP TABLE IF EXISTS `$tbl`");
    $conn->query("SET FOREIGN_KEY_CHECKS=1");
}
echo "<span class='info'>✓ Old tables cleared (clean install).</span><br>";

// ── Schema SQL (inline for safe execution) ──────────────────
$schema = <<<'ENDSQL'
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE `roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `role_name` varchar(100) NOT NULL,
  `role_slug` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `role_slug` (`role_slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `roles` (`role_name`, `role_slug`, `description`) VALUES
('Super Admin','super_admin','Full access to the entire system'),
('Admin / Manager','admin','Manage and assign inquiries, monitor team'),
('Sales Executive','sales_executive','Add inquiries, perform follow-ups, visit entries'),
('Viewer','viewer','Read-only access to reports and dashboards');

CREATE TABLE `permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `module` varchar(100) NOT NULL,
  `permission_key` varchar(100) NOT NULL,
  `label` varchar(150) NOT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `module_key` (`module`,`permission_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `permissions` (`module`, `permission_key`, `label`) VALUES
('dealers','view','View Dealers'),
('dealers','add','Add Dealer'),
('dealers','edit','Edit Dealer'),
('dealers','delete','Delete Dealer'),
('architects','view','View Architects'),
('architects','add','Add Architect'),
('architects','edit','Edit Architect'),
('architects','delete','Delete Architect'),
('customers','view','View Customers'),
('customers','add','Add Customer'),
('customers','edit','Edit Customer'),
('customers','delete','Delete Customer'),
('customers','view_all','View All Customers'),
('sources','view','View Inquiry Sources'),
('sources','add','Add Inquiry Source'),
('sources','edit','Edit Inquiry Source'),
('sources','delete','Delete Inquiry Source'),
('countries','view','View Countries'),
('countries','add','Add Country'),
('countries','edit','Edit Country'),
('countries','delete','Delete Country'),
('states','view','View States'),
('states','add','Add State'),
('states','edit','Edit State'),
('states','delete','Delete State'),
('cities','view','View Cities'),
('cities','add','Add City'),
('cities','edit','Edit City'),
('cities','delete','Delete City'),
('inquiries','view','View Inquiries'),
('inquiries','add','Add Inquiry'),
('inquiries','edit','Edit Inquiry'),
('inquiries','delete','Delete Inquiry'),
('inquiries','assign','Assign Inquiry'),
('followups','view','View Follow-ups'),
('followups','add','Add Follow-up'),
('followups','edit','Edit Follow-up'),
('visits','view','View Visits'),
('visits','add','Add Visit'),
('visits','edit','Edit Visit'),
('attendance','view','View Attendance'),
('attendance','add','Mark Attendance'),
('users','view','View Users'),
('users','add','Add User'),
('users','edit','Edit User'),
('users','delete','Delete User'),
('reports','view','View Reports'),
('dashboard','view','View Dashboard');

CREATE TABLE `role_permissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `role_id` int(11) NOT NULL,
  `permission_id` int(11) NOT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `role_perm` (`role_id`,`permission_id`),
  FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`permission_id`) REFERENCES `permissions`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `username` varchar(50) NOT NULL,
  `email` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `role_id` int(11) NOT NULL,
  `profile_photo` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `last_login` timestamp NULL DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  FOREIGN KEY (`role_id`) REFERENCES `roles`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `users` (`name`, `username`, `email`, `password`, `role_id`) VALUES
('Super Admin','admin','admin@dowerasystems.com','$2y$10$TKh8H1.PfbuS/xCNXLnkEux5s29qXiF7ILjGwIFOEPjVBBTnS/Tly',1);

CREATE TABLE `inquiry_sources` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `source_name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `inquiry_sources` (`source_name`) VALUES
('Direct Visit'),('Reference'),('Online / Website'),('Social Media'),
('Cold Call'),('Exhibition'),('Email Campaign'),('Architect Reference'),
('Dealer Reference'),('Other');

CREATE TABLE `inquiry_statuses` (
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
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `inquiry_statuses` (`type`,`status_name`,`display_order`,`color1`,`color2`,`text_color`,`is_default`,`is_active`) VALUES
('Inquiry','New',1,'#1d4ed8','#1e3a8a','#ffffff',1,1),
('Inquiry','In Progress',2,'#d97706','#92400e','#ffffff',0,1),
('Inquiry','Qualified',3,'#7c3aed','#5b21b6','#ffffff',0,1),
('Inquiry','Won',4,'#059669','#064e3b','#ffffff',0,1),
('Inquiry','Lost',5,'#dc2626','#7f1d1d','#ffffff',0,1),
('Inquiry','On Hold',6,'#f97316','#7c2d12','#ffffff',0,1),
('Inquiry','Unqualified',7,'#6b7280','#374151','#ffffff',0,1),
('Followup','Open',1,'#3b82f6','#1d4ed8','#ffffff',1,1),
('Followup','Connected',2,'#10b981','#047857','#ffffff',0,1),
('Followup','Closed',3,'#6b7280','#374151','#ffffff',0,1);

CREATE TABLE `countries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `country_name` varchar(100) NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `country_name` (`country_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `states` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `country_id` int(11) NOT NULL,
  `state_name` varchar(120) NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `country_state` (`country_id`,`state_name`),
  FOREIGN KEY (`country_id`) REFERENCES `countries`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `state_id` int(11) NOT NULL,
  `city_name` varchar(120) NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `state_city` (`state_id`,`city_name`),
  FOREIGN KEY (`state_id`) REFERENCES `states`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `dealers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `dealer_code` varchar(30) DEFAULT NULL,
  `dealer_name` varchar(150) NOT NULL,
  `contact_person` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `alternate_phone` varchar(20) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `country` varchar(100) DEFAULT NULL,
  `country_id` int(11) DEFAULT NULL,
  `state_id` int(11) DEFAULT NULL,
  `city_id` int(11) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `state` varchar(100) DEFAULT NULL,
  `pincode` varchar(10) DEFAULT NULL,
  `gst_no` varchar(20) DEFAULT NULL,
  `territory` varchar(100) DEFAULT NULL,
  `assigned_to` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dealer_code` (`dealer_code`),
  FOREIGN KEY (`assigned_to`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `architects` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `architect_code` varchar(30) DEFAULT NULL,
  `architect_name` varchar(150) NOT NULL,
  `firm_name` varchar(150) DEFAULT NULL,
  `contact_person` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `alternate_phone` varchar(20) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `country` varchar(100) DEFAULT NULL,
  `country_id` int(11) DEFAULT NULL,
  `state_id` int(11) DEFAULT NULL,
  `city_id` int(11) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `state` varchar(100) DEFAULT NULL,
  `pincode` varchar(10) DEFAULT NULL,

  `assigned_to` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `architect_code` (`architect_code`),
  FOREIGN KEY (`assigned_to`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `customers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_code` varchar(30) DEFAULT NULL,
  `customer_name` varchar(150) NOT NULL,
  `contact_person` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `alternate_phone` varchar(20) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `country` varchar(100) DEFAULT NULL,
  `country_id` int(11) DEFAULT NULL,
  `state_id` int(11) DEFAULT NULL,
  `city_id` int(11) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `state` varchar(100) DEFAULT NULL,
  `pincode` varchar(10) DEFAULT NULL,
  `gst_no` varchar(20) DEFAULT NULL,
  `assigned_to` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `customer_code` (`customer_code`),
  FOREIGN KEY (`assigned_to`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `inquiries` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `inquiry_no` varchar(30) NOT NULL,
  `inquiry_date` date NOT NULL,
  `lead_type` varchar(20) DEFAULT NULL,
  `dealer_id` int(11) DEFAULT NULL,
  `architect_id` int(11) DEFAULT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `basic_customer_name` varchar(150) DEFAULT NULL,
  `basic_contact_person` varchar(120) DEFAULT NULL,
  `basic_mobile` varchar(20) DEFAULT NULL,
  `basic_alt_mobile` varchar(20) DEFAULT NULL,
  `basic_email` varchar(120) DEFAULT NULL,
  `basic_country_id` int(11) DEFAULT NULL,
  `basic_state_id` int(11) DEFAULT NULL,
  `basic_city_id` int(11) DEFAULT NULL,
  `basic_pincode` varchar(10) DEFAULT NULL,
  `source_id` int(11) DEFAULT NULL,
  `product_category` varchar(150) DEFAULT NULL,
  `product_details` text DEFAULT NULL,
  `estimated_value` decimal(12,2) DEFAULT NULL,
  `requirement_description` text DEFAULT NULL,
  `site_location` varchar(255) DEFAULT NULL,
  `priority` enum('High','Medium','Low') DEFAULT 'Medium',
  `status` enum('New','In Progress','Qualified','Unqualified','Won','Lost','On Hold') DEFAULT 'New',
  `assigned_to` int(11) DEFAULT NULL,
  `next_followup_date` date DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `inquiry_no` (`inquiry_no`),
  FOREIGN KEY (`dealer_id`) REFERENCES `dealers`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`architect_id`) REFERENCES `architects`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`customer_id`) REFERENCES `customers`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`source_id`) REFERENCES `inquiry_sources`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`assigned_to`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `inquiry_activities` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `inquiry_id` int(11) NOT NULL,
  `activity_type` enum('Status Change','Assignment','Remark','Follow-up','Visit','Other') NOT NULL,
  `old_value` varchar(255) DEFAULT NULL,
  `new_value` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `done_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`inquiry_id`) REFERENCES `inquiries`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`done_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `followups` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `inquiry_id` int(11) NOT NULL,
  `followup_date` date NOT NULL,
  `followup_time` time DEFAULT NULL,
  `followup_type` enum('Call','Meeting','Email','WhatsApp','Site Visit','Other') DEFAULT 'Call',
  `remarks` text DEFAULT NULL,
  `outcome` text DEFAULT NULL,
  `followup_status_id` int(11) DEFAULT NULL,
  `status` enum('Scheduled','Completed','Cancelled','Rescheduled') DEFAULT 'Scheduled',
  `next_followup_date` date DEFAULT NULL,
  `next_followup_time` time DEFAULT NULL,
  `reminder_sent` tinyint(1) DEFAULT 0,
  `done_by` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`inquiry_id`) REFERENCES `inquiries`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`done_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `visits` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `inquiry_id` int(11) DEFAULT NULL,
  `visit_date` date NOT NULL,
  `visit_time` time DEFAULT NULL,
  `visit_type` enum('Site Visit','Office Visit','Exhibition','Other') DEFAULT 'Site Visit',
  `location` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,8) DEFAULT NULL,
  `longitude` decimal(11,8) DEFAULT NULL,
  `contact_person` varchar(100) DEFAULT NULL,
  `contact_phone` varchar(20) DEFAULT NULL,
  `purpose` text DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `visit_photo` varchar(255) DEFAULT NULL,
  `status` enum('Planned','Completed','Cancelled') DEFAULT 'Planned',
  `visited_by` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`inquiry_id`) REFERENCES `inquiries`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`visited_by`) REFERENCES `users`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `attendance_date` date NOT NULL,
  `check_in_time` time DEFAULT NULL,
  `check_out_time` time DEFAULT NULL,
  `check_in_lat` decimal(10,8) DEFAULT NULL,
  `check_in_lng` decimal(11,8) DEFAULT NULL,
  `check_out_lat` decimal(10,8) DEFAULT NULL,
  `check_out_lng` decimal(11,8) DEFAULT NULL,
  `check_in_photo` varchar(255) DEFAULT NULL,
  `check_out_photo` varchar(255) DEFAULT NULL,
  `status` enum('Present','Absent','Half Day','Leave','Holiday') DEFAULT 'Present',
  `remarks` text DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_date` (`user_id`,`attendance_date`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `message` text NOT NULL,
  `type` enum('Followup Reminder','Inquiry Assigned','Visit Reminder','System','Other') DEFAULT 'Other',
  `reference_type` enum('inquiry','followup','visit','attendance') DEFAULT NULL,
  `reference_id` int(11) DEFAULT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `api_tokens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token` varchar(255) NOT NULL,
  `device_id` varchar(255) DEFAULT NULL,
  `device_name` varchar(150) DEFAULT NULL,
  `fcm_token` varchar(255) DEFAULT NULL,
  `last_used` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `setting_group` varchar(50) DEFAULT 'general',
  `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `settings` (`setting_key`, `setting_value`, `setting_group`) VALUES
('company_name','Dowera Systems','general'),
('company_tagline','Because View is Important','general'),
('company_phone','','general'),
('company_email','','general'),
('company_address','','general'),
('inquiry_prefix','INQ','inquiry'),
('followup_reminder_days','1','followup'),
('currency_symbol','₹','general');

SET FOREIGN_KEY_CHECKS=1;
ENDSQL;

// Execute using multi_query
if ($conn->multi_query($schema)) {
    $tables = [];
    do {
        $result = $conn->store_result();
        if ($result) $result->free();
    } while ($conn->more_results() && $conn->next_result());

    if ($conn->error) {
        echo "<span class='err'>✗ SQL Error: " . htmlspecialchars($conn->error) . "</span><br>";
    } else {
        echo "<span class='ok'>✓ All tables created successfully.</span><br>";
    }
} else {
    echo "<span class='err'>✗ multi_query failed: " . htmlspecialchars($conn->error) . "</span><br>";
}

// Verify tables
$conn->query("USE `$db_name`");
$result = $conn->query("SHOW TABLES");
$tables = [];
while ($row = $result->fetch_row()) {
    $tables[] = $row[0];
}

echo "<br><span class='info'>📋 Tables in database:</span><br>";
foreach ($tables as $tbl) {
    echo "<span class='ok'>  ✓ $tbl</span><br>";
}

$conn->close();

// ── Fix admin password via PDO (password_hash) ───────────────
try {
    $fixPdo = new PDO("mysql:host=$host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass);
    $fixPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $correctHash = password_hash('admin@123', PASSWORD_BCRYPT);
    $fixPdo->prepare("UPDATE users SET password = ? WHERE username = 'admin'")->execute([$correctHash]);
    echo "<span class='ok'>✓ Admin password set correctly.</span><br>";
} catch (Exception $e) {
    echo "<span class='err'>✗ Password fix failed: " . htmlspecialchars($e->getMessage()) . "</span><br>";
}

echo "<hr>";
echo "<span class='ok'>✅ Setup Complete!</span><br><br>";
echo "<strong>Default Login:</strong><br>";
echo "  Username: <strong>admin</strong><br>";
echo "  Password: <strong>admin@123</strong><br><br>";
echo "<span class='warn'>⚠️ Please delete or protect the /setup/ folder after this step!</span><br>";
echo "<hr>";
echo "<a href='/Dowera_Systems/index.php'>→ Go to Login Page</a>";
echo "</body></html>";
