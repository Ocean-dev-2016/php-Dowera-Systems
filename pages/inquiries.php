<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE)
    session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'All Inquiries';
$activeNav = 'inquiries';

requireAuth();
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
$isSuperAdmin = ($roleSlug === 'super_admin');
$isAdmin = ($roleSlug === 'admin');
$canExportInquiries = $isSuperAdmin || $isAdmin;
$dealerId_ref = $_SESSION['dealer_id'] ?? null;
requirePermission('inquiries', 'view');
$canAdd = can('inquiries', 'add');
$canEdit = can('inquiries', 'edit');
$canDelete = can('inquiries', 'delete');
$canFollowups = can('followups', 'view') || can('followups', 'add');

// ------------------------------------------------------------
// Schema helpers (lightweight, idempotent)
// ------------------------------------------------------------
// Allow saving inquiries without selecting Lead Type (direct inquiries)
// and store basic contact/location details.
try {
    $pdo->exec("ALTER TABLE inquiries MODIFY lead_type VARCHAR(20) NULL DEFAULT NULL");
} catch (Throwable $e) {
    // Ignore if DB doesn't allow/need this change.
}

// Location masters: Country -> State -> City
$pdo->exec("
CREATE TABLE IF NOT EXISTS `countries` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `country_name` varchar(100) NOT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `country_name` (`country_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
$pdo->exec("
CREATE TABLE IF NOT EXISTS `states` (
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
");
$pdo->exec("
CREATE TABLE IF NOT EXISTS `cities` (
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
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS `site_types` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `site_type_name` varchar(100) NOT NULL,
    `description` text DEFAULT NULL,
    `is_active` tinyint(1) DEFAULT 1,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// Add basic inquiry fields if missing.
$basicCols = [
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
    'lost_reason' => "ALTER TABLE inquiries ADD COLUMN lost_reason TEXT NULL",
    'client_name' => "ALTER TABLE inquiries ADD COLUMN client_name VARCHAR(255) NULL",
    'client_mobile_no' => "ALTER TABLE inquiries ADD COLUMN client_mobile_no VARCHAR(20) NULL",
    'client_contact_person' => "ALTER TABLE inquiries ADD COLUMN client_contact_person VARCHAR(150) NULL",
    'client_contact_person_mobile_no' => "ALTER TABLE inquiries ADD COLUMN client_contact_person_mobile_no VARCHAR(25) NULL",
];
foreach ($basicCols as $col => $ddl) {
    try {
        $pdo->query("SELECT $col FROM inquiries LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->exec($ddl);
        } catch (Throwable $e2) {
        }
    }
}

// Compatibility columns used by this screen (legacy DBs may still use estimated_value / remarks).
$compatCols = [
    'budget' => "ALTER TABLE inquiries ADD COLUMN budget DECIMAL(12,2) NULL",
    'notes' => "ALTER TABLE inquiries ADD COLUMN notes TEXT NULL",
];
foreach ($compatCols as $col => $ddl) {
    try {
        $pdo->query("SELECT $col FROM inquiries LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->exec($ddl);
        } catch (Throwable $e2) {
        }
    }
}
// One-time data copy from old fields where new fields are empty.
try {
    $pdo->query("SELECT estimated_value FROM inquiries LIMIT 1");
    $pdo->exec("UPDATE inquiries SET budget = estimated_value WHERE budget IS NULL AND estimated_value IS NOT NULL");
} catch (Throwable $e) {
}
try {
    $pdo->query("SELECT remarks FROM inquiries LIMIT 1");
    $pdo->exec("UPDATE inquiries SET notes = remarks WHERE (notes IS NULL OR notes = '') AND remarks IS NOT NULL AND remarks <> ''");
} catch (Throwable $e) {
}

// Dynamic field mapping for mixed schemas.
$inquiryBudgetCol = 'budget';
try {
    $pdo->query("SELECT budget FROM inquiries LIMIT 1");
} catch (Throwable $e) {
    $inquiryBudgetCol = 'estimated_value';
}
$inquiryNotesCol = 'notes';
try {
    $pdo->query("SELECT notes FROM inquiries LIMIT 1");
} catch (Throwable $e) {
    $inquiryNotesCol = 'remarks';
}

// Ensure location columns exist on lead masters (used by "Add new" inside inquiry modal).
$locCols = [
    'country' => "ADD COLUMN country VARCHAR(100) NULL",
    'country_id' => "ADD COLUMN country_id INT(11) NULL",
    'state_id' => "ADD COLUMN state_id INT(11) NULL",
    'city_id' => "ADD COLUMN city_id INT(11) NULL",
];
foreach (['dealers', 'architects', 'customers'] as $tbl) {
    foreach ($locCols as $col => $ddlPart) {
        try {
            $pdo->query("SELECT $col FROM $tbl LIMIT 1");
        } catch (Throwable $e) {
            try {
                $pdo->exec("ALTER TABLE $tbl $ddlPart");
            } catch (Throwable $e2) {
            }
        }
    }
}

// ── Fetch masters for dropdowns ────────────────────────────────
// Seed master permissions (so they appear in Roles & Permissions).
try {
    $permSeed = [
        ['countries', 'view', 'View Countries'],
        ['countries', 'add', 'Add Country'],
        ['countries', 'edit', 'Edit Country'],
        ['countries', 'delete', 'Delete Country'],
        ['states', 'view', 'View States'],
        ['states', 'add', 'Add State'],
        ['states', 'edit', 'Edit State'],
        ['states', 'delete', 'Delete State'],
        ['cities', 'view', 'View Cities'],
        ['cities', 'add', 'Add City'],
        ['cities', 'edit', 'Edit City'],
        ['cities', 'delete', 'Delete City'],
        ['sources', 'view', 'View Inquiry Sources'],
        ['sources', 'add', 'Add Inquiry Source'],
        ['sources', 'edit', 'Edit Inquiry Source'],
        ['sources', 'delete', 'Delete Inquiry Source'],
        ['site_types', 'view', 'View Site Types'],
        ['site_types', 'add', 'Add Site Type'],
        ['site_types', 'edit', 'Edit Site Type'],
        ['site_types', 'delete', 'Delete Site Type'],
        ['followups', 'view', 'View Follow-ups'],
        ['followups', 'add', 'Add Follow-up'],
        ['followups', 'edit', 'Edit Follow-up'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p)
        $ins->execute($p);
} catch (Throwable $e) {
}

if ($isSuperAdmin) {
    $dealers = $pdo->query("SELECT id, dealer_name, contact_person, phone, address, country, country_id, state_id, city_id, city, state, pincode FROM dealers WHERE is_active=1 ORDER BY dealer_name")->fetchAll();
} elseif ($roleSlug === 'dealer' && $dealerId_ref) {
    $st = $pdo->prepare("SELECT id, dealer_name, contact_person, phone, address, country, country_id, state_id, city_id, city, state, pincode FROM dealers WHERE is_active=1 AND id = ? ORDER BY dealer_name");
    $st->execute([$dealerId_ref]);
    $dealers = $st->fetchAll();
} else {
    $st = $pdo->prepare("SELECT id, dealer_name, contact_person, phone, address, country, country_id, state_id, city_id, city, state, pincode FROM dealers WHERE is_active=1 AND (assigned_to = ? OR created_by = ?) ORDER BY dealer_name");
    $st->execute([$currentUserId, $currentUserId]);
    $dealers = $st->fetchAll();
}
if ($isSuperAdmin) {
    $architects = $pdo->query("SELECT id, architect_name, institute, contact_person, phone, address, country, country_id, state_id, city_id, city, state, pincode FROM architects WHERE is_active=1 ORDER BY architect_name")->fetchAll();
} else {
    $st = $pdo->prepare("SELECT id, architect_name, institute, contact_person, phone, address, country, country_id, state_id, city_id, city, state, pincode FROM architects WHERE is_active=1 AND (assigned_to = ? OR created_by = ?) ORDER BY architect_name");
    $st->execute([$currentUserId, $currentUserId]);
    $architects = $st->fetchAll();
}
if ($isSuperAdmin) {
    $customers = $pdo->query("SELECT id, customer_name, contact_person, phone, address, country, country_id, state_id, city_id, city, state, pincode FROM customers WHERE is_active=1 ORDER BY customer_name")->fetchAll();
} else {
    $st = $pdo->prepare("SELECT id, customer_name, contact_person, phone, address, country, country_id, state_id, city_id, city, state, pincode FROM customers WHERE is_active=1 AND (assigned_to = ? OR created_by = ?) ORDER BY customer_name");
    $st->execute([$currentUserId, $currentUserId]);
    $customers = $st->fetchAll();
}
$sources = $pdo->query("SELECT id, source_name FROM inquiry_sources WHERE is_active=1 ORDER BY source_name")->fetchAll();
$siteTypes = $pdo->query("SELECT id, site_type_name FROM site_types WHERE is_active=1 ORDER BY site_type_name")->fetchAll();
$users = $pdo->query("SELECT id, name FROM users WHERE is_active=1 ORDER BY name")->fetchAll();
$countries = $pdo->query("SELECT id, country_name FROM countries WHERE is_active=1 ORDER BY country_name")->fetchAll();

// ── Load dynamic status colors from master ─────────────────────
$pdo->exec("
CREATE TABLE IF NOT EXISTS `inquiry_statuses` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");
$cnt = (int) $pdo->query("SELECT COUNT(*) FROM inquiry_statuses")->fetchColumn();
if ($cnt === 0) {
    $seeds = [
        ['Inquiry', 'New Lead', 1, '#1d4ed8', '#1e3a8a', '#ffffff', 1],
        ['Inquiry', 'In Progress', 2, '#d97706', '#92400e', '#ffffff', 0],
        ['Inquiry', 'Qualified', 3, '#7c3aed', '#5b21b6', '#ffffff', 0],
        ['Inquiry', 'Proposal', 4, '#ea580c', '#9a3412', '#ffffff', 0],
        ['Inquiry', 'Won', 5, '#059669', '#064e3b', '#ffffff', 0],
        ['Inquiry', 'Lost', 6, '#dc2626', '#7f1d1d', '#ffffff', 0],
        ['Inquiry', 'On Hold', 7, '#f97316', '#7c2d12', '#ffffff', 0],
        ['Inquiry', 'Unqualified', 8, '#6b7280', '#374151', '#ffffff', 0],
    ];
    $ins = $pdo->prepare("INSERT INTO inquiry_statuses (type,status_name,display_order,color1,color2,text_color,is_default) VALUES (?,?,?,?,?,?,?)");
    foreach ($seeds as $s)
        $ins->execute($s);
}
$statusMasterRows = $pdo->query("SELECT * FROM inquiry_statuses WHERE type='Inquiry' AND is_active=1 ORDER BY display_order ASC")->fetchAll();
// Build map: status_name => [color1, color2, text_color]
$statusStyles = [];
foreach ($statusMasterRows as $sm) {
    $statusStyles[$sm['status_name']] = [$sm['color1'], $sm['color2'], $sm['text_color']];
}
// Fallback
$defaultStyle = ['#6b7280', '#374151', '#ffffff'];
// Also store for JS as JSON
$statusStylesJson = json_encode($statusStyles);

// ── AJAX Handlers ───────────────────────────────────────────
$getLeadNameForInquiry = function (int $inquiryId) use ($pdo): string {
    $st = $pdo->prepare("
        SELECT COALESCE(
            CASE
                WHEN i.lead_type='Dealer' THEN d.dealer_name
                WHEN i.lead_type='Architect' THEN a.architect_name
                WHEN i.lead_type='Customer' THEN c.customer_name
                ELSE i.basic_customer_name
            END,
            'Direct'
        ) AS lead_name
        FROM inquiries i
        LEFT JOIN dealers d ON i.dealer_id = d.id
        LEFT JOIN architects a ON i.architect_id = a.id
        LEFT JOIN customers c ON i.customer_id = c.id
        WHERE i.id = ?
        LIMIT 1
    ");
    $st->execute([$inquiryId]);
    return (string) ($st->fetchColumn() ?: 'Direct');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $action = $_POST['ajax_action'];

    if ($action === 'save_inquiry') {
        $currentUserId = (int) ($_SESSION['user_id'] ?? 0);
        if (!empty($_POST['inq_id'])) {
            requirePermission('inquiries', 'edit');
        } else {
            requirePermission('inquiries', 'add');
        }
        $id = (int) ($_POST['inq_id'] ?? 0);
        $lead_type = trim((string) ($_POST['lead_type'] ?? ''));
        if ($lead_type === '') {
            echo json_encode(['ok' => false, 'msg' => 'Lead Type is required']);
            exit;
        }
        if ($lead_type === 'Customer' && $id <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid Lead Type']);
            exit;
        }
        $dealer_id = (int) ($_POST['dealer_id'] ?? 0) ?: null;

        // If dealer is logged in, auto-set dealer_id and restrict lead_type
        $roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
        if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
            $dealer_id = (int) $_SESSION['dealer_id'];
        }

        $arch_id = (int) ($_POST['architect_id'] ?? 0) ?: null;
        $cust_id = (int) ($_POST['customer_id'] ?? 0) ?: null;
        $source_id = (int) ($_POST['source_id'] ?? 0) ?: null;
        $site_type_id = (int) ($_POST['site_type_id'] ?? 0) ?: null;
        $assigned = (int) ($_POST['assigned_to'] ?? 0) ?: null;

        if ($roleSlug === 'dealer') {
            $assigned = $currentUserId; // Dealers always assigned to themselves
        }
        $status = $_POST['status'] ?? 'New';
        $priority = $_POST['priority'] ?? null;
        $budget = $_POST['budget'] ?? null;
        $notes = trim($_POST['notes'] ?? '');
        $inq_date = $_POST['inquiry_date'] ?? date('Y-m-d');
        $basic_customer_name = trim((string) ($_POST['basic_customer_name'] ?? ''));
        $basic_contact_person = trim((string) ($_POST['basic_contact_person'] ?? ''));
        $lead_contact_person = trim((string) ($_POST['lead_contact_person'] ?? ''));
        $basic_mobile = trim((string) ($_POST['basic_mobile'] ?? ''));
        $basic_alt_mobile = trim((string) ($_POST['basic_alt_mobile'] ?? ''));
        $basic_email = trim((string) ($_POST['basic_email'] ?? ''));
        $basic_address = trim((string) ($_POST['basic_address'] ?? ''));
        $basic_country_id = (int) ($_POST['basic_country_id'] ?? 0) ?: null;
        $basic_state_id = (int) ($_POST['basic_state_id'] ?? 0) ?: null;
        $basic_city_id = (int) ($_POST['basic_city_id'] ?? 0) ?: null;
        $basic_pincode = trim((string) ($_POST['basic_pincode'] ?? ''));
        $client_name = trim((string) ($_POST['client_name'] ?? ''));
        $client_mobile_no = trim((string) ($_POST['client_mobile_no'] ?? $_POST['client_mobile'] ?? ''));
        $client_contact_person = trim((string) ($_POST['client_contact_person'] ?? ''));
        $client_contact_person_mobile_no = trim((string) ($_POST['client_contact_person_mobile_no'] ?? $_POST['client_contact_number'] ?? ''));

        if (!$source_id) {
            echo json_encode(['ok' => false, 'msg' => 'Inquiry Source is required']);
            exit;
        }

        if ($lead_type === 'Other') {
            // "Other" inquiry: store basic details if provided
            if ($client_name === '') {
                echo json_encode(['ok' => false, 'msg' => 'Client Name is required']);
                exit;
            }
            if ($client_mobile_no === '') {
                echo json_encode(['ok' => false, 'msg' => 'Client Mobile Number is required']);
                exit;
            }
        } else {
            // Keep a per-inquiry contact snapshot for selected leads as well,
            // so contact person can be edited without changing master records.
            if ($lead_contact_person !== '') {
                $basic_contact_person = $lead_contact_person;
            }
        }

        if ($priority === null || $priority === '') {
            if ($id > 0) {
                $stmt = $pdo->prepare("SELECT priority FROM inquiries WHERE id=?");
                $stmt->execute([$id]);
                $priority = $stmt->fetchColumn();
            }
            if ($priority === false || $priority === null || $priority === '')
                $priority = 'Medium';
        }

        // Optional: create lead master on-the-fly when not selecting an existing one.
        if ($lead_type === 'Dealer' && !$dealer_id) {
            $name = trim((string) ($_POST['dealer_name_new'] ?? ''));
            if ($name === '') {
                echo json_encode(['ok' => false, 'msg' => 'Dealer Name is required']);
                exit;
            }
            requirePermission('dealers', 'add');
            $dCountryId = (int) ($_POST['dealer_country_id_new'] ?? 0) ?: null;
            $dStateId = (int) ($_POST['dealer_state_id_new'] ?? 0) ?: null;
            $dCityId = (int) ($_POST['dealer_city_id_new'] ?? 0) ?: null;
            $dCountry = '';
            $dState = '';
            $dCity = '';
            if ($dCountryId) {
                $st = $pdo->prepare("SELECT country_name FROM countries WHERE id=?");
                $st->execute([$dCountryId]);
                $dCountry = (string) ($st->fetchColumn() ?: '');
            }
            if ($dStateId) {
                $st = $pdo->prepare("SELECT state_name FROM states WHERE id=?");
                $st->execute([$dStateId]);
                $dState = (string) ($st->fetchColumn() ?: '');
            }
            if ($dCityId) {
                $st = $pdo->prepare("SELECT city_name FROM cities WHERE id=?");
                $st->execute([$dCityId]);
                $dCity = (string) ($st->fetchColumn() ?: '');
            }
            $stmt = $pdo->prepare("
                INSERT INTO dealers
                    (dealer_name, contact_person, phone, email,
                     country, country_id, state_id, city_id, city, state,
                     is_active, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ");
            $stmt->execute([
                sanitize($name),
                sanitize($_POST['dealer_contact_person_new'] ?? ''),
                sanitize($_POST['dealer_phone_new'] ?? ''),
                sanitize($_POST['dealer_email_new'] ?? ''),
                sanitize($dCountry),
                $dCountryId,
                $dStateId,
                $dCityId,
                sanitize($dCity ?: ($_POST['dealer_city_new'] ?? '')),
                sanitize($dState ?: ''),
                (int) $_SESSION['user_id'],
            ]);
            $dealer_id = (int) $pdo->lastInsertId();
        }
        if (($lead_type === 'Architect' || $lead_type === 'Other') && !$arch_id) {
            $name = trim((string) ($_POST['architect_name_new'] ?? ''));
            if ($name === '') {
                echo json_encode(['ok' => false, 'msg' => 'Architect Name is required']);
                exit;
            }
            requirePermission('architects', 'add');
            $aCountryId = (int) ($_POST['architect_country_id_new'] ?? 0) ?: null;
            $aStateId = (int) ($_POST['architect_state_id_new'] ?? 0) ?: null;
            $aCityId = (int) ($_POST['architect_city_id_new'] ?? 0) ?: null;
            $aCountry = '';
            $aState = '';
            $aCity = '';
            if ($aCountryId) {
                $st = $pdo->prepare("SELECT country_name FROM countries WHERE id=?");
                $st->execute([$aCountryId]);
                $aCountry = (string) ($st->fetchColumn() ?: '');
            }
            if ($aStateId) {
                $st = $pdo->prepare("SELECT state_name FROM states WHERE id=?");
                $st->execute([$aStateId]);
                $aState = (string) ($st->fetchColumn() ?: '');
            }
            if ($aCityId) {
                $st = $pdo->prepare("SELECT city_name FROM cities WHERE id=?");
                $st->execute([$aCityId]);
                $aCity = (string) ($st->fetchColumn() ?: '');
            }
            $stmt = $pdo->prepare("
                INSERT INTO architects
                    (architect_name, institute, firm_name, contact_person, phone, email,
                     country, country_id, state_id, city_id, city, state,
                     is_active, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
            ");
            $inst_new = isset($_POST['architect_institute_new']) ? implode(',', $_POST['architect_institute_new']) : '';
            $stmt->execute([
                sanitize($name),
                sanitize($inst_new),
                sanitize($_POST['architect_firm_new'] ?? ''),
                sanitize($_POST['architect_contact_person_new'] ?? ''),
                sanitize($_POST['architect_phone_new'] ?? ''),
                sanitize($_POST['architect_email_new'] ?? ''),
                sanitize($aCountry),
                $aCountryId,
                $aStateId,
                $aCityId,
                sanitize($aCity ?: ($_POST['architect_city_new'] ?? '')),
                sanitize($aState ?: ''),
                (int) $_SESSION['user_id'],
            ]);
            $arch_id = (int) $pdo->lastInsertId();
        }
        if ($lead_type === 'Customer' && !$cust_id) {
            $name = mb_strtoupper(trim((string) ($_POST['customer_name_new'] ?? '')), 'UTF-8');
            if ($name === '') {
                echo json_encode(['ok' => false, 'msg' => 'Customer Name is required']);
                exit;
            }
            requirePermission('customers', 'add');
            $cCountryId = (int) ($_POST['customer_country_id_new'] ?? 0) ?: null;
            $cStateId = (int) ($_POST['customer_state_id_new'] ?? 0) ?: null;
            $cCityId = (int) ($_POST['customer_city_id_new'] ?? 0) ?: null;
            $cCountry = '';
            $cState = '';
            $cCity = '';
            if ($cCountryId) {
                $st = $pdo->prepare("SELECT country_name FROM countries WHERE id=?");
                $st->execute([$cCountryId]);
                $cCountry = (string) ($st->fetchColumn() ?: '');
            }
            if ($cStateId) {
                $st = $pdo->prepare("SELECT state_name FROM states WHERE id=?");
                $st->execute([$cStateId]);
                $cState = (string) ($st->fetchColumn() ?: '');
            }
            if ($cCityId) {
                $st = $pdo->prepare("SELECT city_name FROM cities WHERE id=?");
                $st->execute([$cCityId]);
                $cCity = (string) ($st->fetchColumn() ?: '');
            }
            // reference_name is optional; support DBs where the column doesn't exist yet.
            $hasRef = true;
            try {
                $pdo->query("SELECT reference_name FROM customers LIMIT 1");
            } catch (Throwable $e) {
                $hasRef = false;
            }
            if ($hasRef) {
                $stmt = $pdo->prepare("
                    INSERT INTO customers
                        (customer_name, reference_name, contact_person, phone, email,
                         country, country_id, state_id, city_id, city, state,
                         is_active, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
                ");
                $stmt->execute([
                    sanitize($name),
                    sanitize($_POST['customer_reference_new'] ?? ''),
                    sanitize($_POST['customer_contact_person_new'] ?? ''),
                    sanitize($_POST['customer_phone_new'] ?? ''),
                    sanitize($_POST['customer_email_new'] ?? ''),
                    sanitize($cCountry),
                    $cCountryId,
                    $cStateId,
                    $cCityId,
                    sanitize($cCity ?: ($_POST['customer_city_new'] ?? '')),
                    sanitize($cState ?: ''),
                    (int) $_SESSION['user_id'],
                ]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO customers
                        (customer_name, contact_person, phone, email,
                         country, country_id, state_id, city_id, city, state,
                         is_active, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
                ");
                $stmt->execute([
                    sanitize($name),
                    sanitize($_POST['customer_contact_person_new'] ?? ''),
                    sanitize($_POST['customer_phone_new'] ?? ''),
                    sanitize($_POST['customer_email_new'] ?? ''),
                    sanitize($cCountry),
                    $cCountryId,
                    $cStateId,
                    $cCityId,
                    sanitize($cCity ?: ($_POST['customer_city_new'] ?? '')),
                    sanitize($cState ?: ''),
                    (int) $_SESSION['user_id'],
                ]);
            }
            $cust_id = (int) $pdo->lastInsertId();
        }

        if ($id > 0) {
            $oldInq = $pdo->prepare("SELECT inquiry_no, assigned_to, status FROM inquiries WHERE id=?");
            $oldInq->execute([$id]);
            $oldInqRow = $oldInq->fetch(PDO::FETCH_ASSOC) ?: [];

            $stmt = $pdo->prepare("
                UPDATE inquiries SET
                    lead_type=?, dealer_id=?, architect_id=?, customer_id=?,
                    basic_customer_name=?, basic_contact_person=?, basic_mobile=?, basic_alt_mobile=?, basic_email=?, basic_address=?,
                    basic_country_id=?, basic_state_id=?, basic_city_id=?, basic_pincode=?,
                    source_id=?, site_type_id=?, assigned_to=?, status=?, lost_reason=?, priority=?,
                    {$inquiryBudgetCol}=?, {$inquiryNotesCol}=?, inquiry_date=?, client_name=?, client_mobile_no=?,
                    client_contact_person=?, client_contact_person_mobile_no=?
                WHERE id=?
            ");
            $stmt->execute([
                $lead_type,
                $dealer_id,
                $arch_id,
                $cust_id,
                $basic_customer_name,
                $basic_contact_person,
                $basic_mobile,
                $basic_alt_mobile,
                $basic_email,
                $basic_address,
                $basic_country_id,
                $basic_state_id,
                $basic_city_id,
                $basic_pincode,
                $source_id,
                $site_type_id,
                $assigned,
                $status,
                $_POST['lost_reason'] ?? null,
                $priority,
                $budget,
                $notes,
                $inq_date,
                $client_name,
                $client_mobile_no,
                $client_contact_person,
                $client_contact_person_mobile_no,
                $id
            ]);

            $displayNo = normalizeInquiryNo((string) ($oldInqRow['inquiry_no'] ?? ''), $id);
            $oldAssigned = (int) ($oldInqRow['assigned_to'] ?? 0);
            $oldStatus = (string) ($oldInqRow['status'] ?? '');
            $leadName = $getLeadNameForInquiry($id);
            $inquiryUrl = BASE_URL . 'pages/inquiries.php#row-' . $id;

            try {
                if ($assigned && $assigned !== $oldAssigned) {
                    pushNotification(
                        $pdo,
                        (int) $assigned,
                        'Inquiry Assigned',
                        $displayNo . ' assigned to you for ' . $leadName,
                        'Inquiry Assigned',
                        'inquiry',
                        $id,
                        $inquiryUrl,
                        $currentUserId
                    );
                }
                if ($assigned && $oldStatus !== '' && $oldStatus !== $status) {
                    pushNotification(
                        $pdo,
                        (int) $assigned,
                        'Inquiry Status Updated',
                        $displayNo . ' moved from ' . $oldStatus . ' to ' . $status,
                        'System',
                        'inquiry',
                        $id,
                        $inquiryUrl,
                        $currentUserId
                    );
                }
            } catch (Throwable $e) {
            }

            echo json_encode(['ok' => true, 'msg' => 'Inquiry updated successfully']);
        } else {
            // Generate INQ number with a small retry to avoid rare duplicates.
            $inq_no = null;
            $insertCols = "
                inquiry_no, lead_type, dealer_id, architect_id, customer_id,
                basic_customer_name, basic_contact_person, basic_mobile, basic_alt_mobile, basic_email, basic_address,
                basic_country_id, basic_state_id, basic_city_id, basic_pincode,
                source_id, site_type_id, assigned_to, status, lost_reason, priority,
                {$inquiryBudgetCol}, {$inquiryNotesCol}, inquiry_date, is_active, created_by, client_name, client_mobile_no,
                client_contact_person, client_contact_person_mobile_no
            ";
            $insertVals = [
                null, // inquiry_no (filled per attempt)
                $lead_type,
                $dealer_id,
                $arch_id,
                $cust_id,
                $basic_customer_name,
                $basic_contact_person,
                $basic_mobile,
                $basic_alt_mobile,
                $basic_email,
                $basic_address,
                $basic_country_id,
                $basic_state_id,
                $basic_city_id,
                $basic_pincode,
                $source_id,
                $site_type_id,
                $assigned,
                $status,
                $_POST['lost_reason'] ?? null,
                $priority,
                $budget,
                $notes,
                $inq_date,
                1,
                $currentUserId,
                $client_name,
                $client_mobile_no,
                $client_contact_person,
                $client_contact_person_mobile_no
            ];
            $placeholders = implode(',', array_fill(0, count($insertVals), '?'));
            for ($i = 0; $i < 3; $i++) {
                $inq_no = generateInquiryNo($pdo);
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO inquiries
                            ($insertCols)
                        VALUES ($placeholders)
                    ");
                    $vals = $insertVals;
                    $vals[0] = $inq_no;
                    $stmt->execute($vals);
                    $newId = (int) $pdo->lastInsertId();
                    $displayNo = normalizeInquiryNo($inq_no, $newId);
                    $leadName = $getLeadNameForInquiry($newId);
                    $inquiryUrl = BASE_URL . 'pages/inquiries.php#row-' . $newId;
                    try {
                        if ($currentUserId > 0 && (int)$assigned !== $currentUserId) {
                            pushNotification(
                                $pdo,
                                $currentUserId,
                                'Inquiry Created',
                                $displayNo . ' created for ' . $leadName,
                                'System',
                                'inquiry',
                                $newId,
                                $inquiryUrl,
                                $currentUserId
                            );
                        }
                        if ($assigned) {
                            pushNotification(
                                $pdo,
                                (int) $assigned,
                                'Inquiry Assigned',
                                $displayNo . ' assigned to you for ' . $leadName,
                                'Inquiry Assigned',
                                'inquiry',
                                $newId,
                                $inquiryUrl,
                                $currentUserId
                            );
                        }
                    } catch (Throwable $e) {
                    }
                    echo json_encode(['ok' => true, 'msg' => "Inquiry $inq_no created", 'inq_no' => $inq_no]);
                    exit;
                } catch (PDOException $e) {
                    // 23000 = integrity constraint violation (e.g. duplicate inquiry_no)
                    if (($e->getCode() ?? '') !== '23000')
                        throw $e;
                }
            }
            $stmt = $pdo->prepare("
                INSERT INTO inquiries
                    ($insertCols)
                VALUES ($placeholders)
            ");
            // Final attempt (lets SQL error surface if something else is wrong).
            $vals = $insertVals;
            $vals[0] = $inq_no;
            $stmt->execute($vals);
            $newId = (int) $pdo->lastInsertId();
            $displayNo = normalizeInquiryNo($inq_no, $newId);
            $leadName = $getLeadNameForInquiry($newId);
            $inquiryUrl = BASE_URL . 'pages/inquiries.php#row-' . $newId;
            try {
                if ($currentUserId > 0 && (int)$assigned !== $currentUserId) {
                    pushNotification(
                        $pdo,
                        $currentUserId,
                        'Inquiry Created',
                        $displayNo . ' created for ' . $leadName,
                        'System',
                        'inquiry',
                        $newId,
                        $inquiryUrl,
                        $currentUserId
                    );
                }
                if ($assigned) {
                    pushNotification(
                        $pdo,
                        (int) $assigned,
                        'Inquiry Assigned',
                        $displayNo . ' assigned to you for ' . $leadName,
                        'Inquiry Assigned',
                        'inquiry',
                        $newId,
                        $inquiryUrl,
                        $currentUserId
                    );
                }
            } catch (Throwable $e) {
            }
            echo json_encode(['ok' => true, 'msg' => "Inquiry $inq_no created", 'inq_no' => $inq_no]);
        }
        exit;
    }

    if ($action === 'delete_inquiry') {
        requirePermission('inquiries', 'delete');
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE inquiries SET is_active=0 WHERE id=?")->execute([$id]);
        echo json_encode(['ok' => true, 'msg' => 'Inquiry deleted']);
        exit;
    }

    if ($action === 'change_status') {
        requirePermission('inquiries', 'edit');
        $id = (int) ($_POST['id'] ?? 0);
        $status = $_POST['status'] ?? '';
        $reason = $_POST['lost_reason'] ?? null;
        $pdo->prepare("UPDATE inquiries SET status=?, lost_reason=? WHERE id=?")->execute([$status, $reason, $id]);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'convert_to_customer') {
        requirePermission('customers', 'add');
        requirePermission('inquiries', 'edit');
        $id = (int) ($_POST['id'] ?? 0);
        $inqStmt = $pdo->prepare("SELECT * FROM inquiries WHERE id=?");
        $inqStmt->execute([$id]);
        $inq = $inqStmt->fetch(PDO::FETCH_ASSOC);

        if (!$inq || !empty($inq['customer_id']) || ($inq['status'] ?? '') !== 'Won') {
            echo json_encode(['ok' => false, 'msg' => 'Convert to Customer is allowed only for Won inquiries.']);
            exit;
        }

        // Prepare data for customer creation (name always UPPERCASE)
        $name = mb_strtoupper(trim((string) (($inq['client_name'] ?? '') ?: ($inq['basic_customer_name'] ?? '') ?: 'Converted Customer')), 'UTF-8');
        $contact = $inq['basic_contact_person'] ?: '';
        $phone = ($inq['client_mobile_no'] ?? '') ?: ($inq['basic_mobile'] ?? '');
        $email = $inq['basic_email'] ?: '';
        $address = $inq['basic_address'] ?: '';
        $country = $inq['basic_country_id'] ?: null;
        $state = $inq['basic_state_id'] ?: null;
        $city = $inq['basic_city_id'] ?: null;
        $pincode = $inq['basic_pincode'] ?: '';

        // Check if customer column reference_name exists
        $hasRef = true;
        try {
            $pdo->query("SELECT reference_name FROM customers LIMIT 1");
        } catch (Throwable $e) {
            $hasRef = false;
        }

        $pdo->beginTransaction();
        try {
            if ($hasRef) {
                $stmt = $pdo->prepare("INSERT INTO customers (customer_name, contact_person, phone, email, address, country_id, state_id, city_id, pincode, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)");
                $stmt->execute([$name, $contact, $phone, $email, $address, $country, $state, $city, $pincode, (int) $_SESSION['user_id']]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO customers (customer_name, contact_person, phone, email, address, country_id, state_id, city_id, pincode, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)");
                $stmt->execute([$name, $contact, $phone, $email, $address, $country, $state, $city, $pincode, (int) $_SESSION['user_id']]);
            }
            $customerId = (int) $pdo->lastInsertId();

            // Update inquiry to link to new customer and change lead type
            $pdo->prepare("UPDATE inquiries SET lead_type='Customer', customer_id=?, basic_customer_name=NULL, basic_contact_person=NULL, basic_mobile=NULL WHERE id=?")->execute([$customerId, $id]);

            $pdo->commit();
            echo json_encode(['ok' => true, 'msg' => 'Inquiry converted to customer successfully']);
        } catch (Exception $e) {
            $pdo->rollBack();
            echo json_encode(['ok' => false, 'msg' => 'Error converting inquiry: ' . $e->getMessage()]);
        }
        exit;
    }

    if ($action === 'bulk_assign') {
        requirePermission('inquiries', 'edit');
        $ids = $_POST['ids'] ?? [];
        $employeeId = (int) ($_POST['employee_id'] ?? 0);

        if (empty($ids) || $employeeId <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid selection or employee']);
            exit;
        }

        $idList = implode(',', array_map('intval', $ids));
        $pdo->prepare("UPDATE inquiries SET assigned_to=? WHERE id IN ($idList)")->execute([$employeeId]);

        // Optional: Push notifications for each
        try {
            foreach ($ids as $inqId) {
                $inqId = (int) $inqId;
                $inq = $pdo->prepare("SELECT inquiry_no, assigned_to FROM inquiries WHERE id=?");
                $inq->execute([$inqId]);
                $row = $inq->fetch(PDO::FETCH_ASSOC);
                $displayNo = normalizeInquiryNo((string) ($row['inquiry_no'] ?? ''), $inqId);
                $leadName = $getLeadNameForInquiry($inqId);
                pushNotification(
                    $pdo,
                    $employeeId,
                    'Bulk Inquiry Assignment',
                    $displayNo . ' assigned to you for ' . $leadName,
                    'Inquiry Assigned',
                    'inquiry',
                    $inqId,
                    BASE_URL . 'pages/inquiries.php#row-' . $inqId,
                    (int) $_SESSION['user_id']
                );
            }
        } catch (Throwable $e) {
        }

        echo json_encode(['ok' => true, 'msg' => 'Inquiries reassigned successfully']);
        exit;
    }

    if ($action === 'get_inquiry') {
        $id = (int) ($_POST['id'] ?? 0);
        $inq = $pdo->prepare("
            SELECT i.*,
                d.dealer_name, d.contact_person AS dealer_contact_person, d.phone AS dealer_phone, d.email AS dealer_email, d.address AS dealer_address,
                a.architect_name, a.contact_person AS architect_contact_person, a.phone AS architect_phone, a.email AS architect_email, a.address AS architect_address,
                c.customer_name, c.contact_person AS customer_contact_person, c.phone AS customer_phone, c.email AS customer_email, c.address AS customer_address,
                u.name AS assigned_name
            FROM inquiries i
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN users u ON i.assigned_to = u.id
            WHERE i.id=?
            LIMIT 1
        ");
        $inq->execute([$id]);
        echo json_encode($inq->fetch(PDO::FETCH_ASSOC));
        exit;
    }

    echo json_encode(['ok' => false, 'msg' => 'Unknown action']);
    exit;
}

// ── Fetch Inquiries ────────────────────────────────────────────
$filterStatus = $_GET['status'] ?? '';
$filterType = $_GET['type'] ?? '';
$search = trim($_GET['q'] ?? '');
$fromDate = $_GET['from_date'] ?? '';
$toDate = $_GET['to_date'] ?? '';
$filterAssigned = $_GET['assigned_to'] ?? '';
$filterSource = $_GET['source_id'] ?? '';
$filterSite = $_GET['site_type_id'] ?? '';
$filterPriority = $_GET['priority'] ?? '';

$viewMode = strtolower(trim((string) ($_GET['view'] ?? 'grid')));
if (!in_array($viewMode, ['grid', 'card', 'kanban'], true))
    $viewMode = 'grid';
$viewQueryStart = ($viewMode !== 'grid') ? ('?view=' . urlencode($viewMode)) : '';
$viewQueryJoin = ($viewMode !== 'grid') ? ('&view=' . urlencode($viewMode)) : '';

$where = ["i.is_active = 1"];
$params = [];

// Date filters
if ($fromDate) {
    $where[] = "i.inquiry_date >= ?";
    $params[] = $fromDate;
}
if ($toDate) {
    $where[] = "i.inquiry_date <= ?";
    $params[] = $toDate;
}
if ($filterAssigned) {
    $where[] = "i.assigned_to = ?";
    $params[] = (int) $filterAssigned;
}
if ($filterSource) {
    $where[] = "i.source_id = ?";
    $params[] = (int) $filterSource;
}
if ($filterSite) {
    $where[] = "i.site_type_id = ?";
    $params[] = (int) $filterSite;
}
if ($filterPriority) {
    $where[] = "i.priority = ?";
    $params[] = $filterPriority;
}

// User-wise filter
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $where[] = "(i.dealer_id = ? OR i.created_by = ? OR i.assigned_to = ?)";
    $params[] = $dlrId;
    $params[] = $currentUserId;
    $params[] = $currentUserId;
} elseif ($roleSlug !== 'super_admin' && $roleSlug !== 'admin' && !can('inquiries', 'view_all')) {
    $where[] = "(i.assigned_to = ? OR i.created_by = ?)";
    $params[] = $currentUserId;
    $params[] = $currentUserId;
}

if ($filterStatus) {
    $where[] = "i.status = ?";
    $params[] = $filterStatus;
}
if ($filterType) {
    $where[] = "i.lead_type = ?";
    $params[] = $filterType;
}
if ($search) {
    $where[] = "(
        i.inquiry_no LIKE ?
        OR d.dealer_name LIKE ? OR d.contact_person LIKE ? OR d.phone LIKE ? OR d.email LIKE ? OR d.address LIKE ?
        OR a.architect_name LIKE ? OR a.contact_person LIKE ? OR a.phone LIKE ? OR a.email LIKE ? OR a.address LIKE ?
        OR c.customer_name LIKE ? OR c.contact_person LIKE ? OR c.phone LIKE ? OR c.email LIKE ? OR c.address LIKE ?
        OR i.basic_customer_name LIKE ? OR i.basic_contact_person LIKE ? OR i.basic_mobile LIKE ? OR i.basic_email LIKE ? OR i.basic_address LIKE ?
        OR i.client_name LIKE ? OR i.client_mobile_no LIKE ? OR i.client_contact_person LIKE ? OR i.client_contact_person_mobile_no LIKE ?
    )";
    $like = "%$search%";
    $params = array_merge($params, [
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like,
        $like
    ]);
}

$sql = "
    SELECT i.*,
        d.dealer_name, d.contact_person AS dealer_contact_person, d.phone AS dealer_phone, d.email AS dealer_email, d.address AS dealer_address,
        a.architect_name, a.institute AS architect_institute, a.contact_person AS architect_contact_person, a.phone AS architect_phone, a.email AS architect_email, a.address AS architect_address,
        c.customer_name, c.contact_person AS customer_contact_person, c.phone AS customer_phone, c.email AS customer_email, c.address AS customer_address,
        u.name AS assigned_name, u.profile_photo AS assigned_photo, src.source_name, st.site_type_name
    FROM inquiries i
    LEFT JOIN dealers        d   ON i.dealer_id   = d.id
    LEFT JOIN architects     a   ON i.architect_id = a.id
    LEFT JOIN customers      c   ON i.customer_id  = c.id
    LEFT JOIN users          u   ON i.assigned_to  = u.id
    LEFT JOIN inquiry_sources src ON i.source_id   = src.id
    LEFT JOIN site_types     st  ON i.site_type_id = st.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY i.id DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$inquiries = $stmt->fetchAll();

// Admin inquiry export: current filtered list
if (isset($_GET['action']) && $_GET['action'] === 'export') {
    if (!$canExportInquiries) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }

    $filename = 'inquiries_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Inquiry No', 'Customer Name', 'Sales Person Name', 'Inquiry Status', 'Date']);

    foreach ($inquiries as $inq) {
        $customerName = trim((string) ($inq['client_name'] ?? ''));
        if ($customerName === '') {
            $customerName = trim((string) ($inq['customer_name'] ?? ''));
        }
        if ($customerName === '') {
            $customerName = trim((string) ($inq['basic_customer_name'] ?? ''));
        }
        if ($customerName === '') {
            $leadType = (string) ($inq['lead_type'] ?? '');
            $customerName = match ($leadType) {
                'Dealer' => trim((string) ($inq['dealer_name'] ?? '')),
                'Architect' => trim((string) ($inq['architect_name'] ?? '')),
                default => '',
            };
        }
        if ($customerName === '') {
            $customerName = '—';
        }

        $salesName = trim((string) ($inq['assigned_name'] ?? ''));
        if ($salesName === '') {
            $salesName = '—';
        }

        $inqDate = trim((string) ($inq['inquiry_date'] ?? ''));
        $dateLabel = ($inqDate !== '' && strtotime($inqDate)) ? date('d-m-Y', strtotime($inqDate)) : '—';

        fputcsv($out, [
            normalizeInquiryNo((string) ($inq['inquiry_no'] ?? ''), (int) ($inq['id'] ?? 0)),
            $customerName,
            $salesName,
            (string) ($inq['status'] ?? ''),
            $dateLabel,
        ]);
    }

    fclose($out);
    exit;
}

// Map Won inquiries that already have a production order
$productionOrderByInquiry = [];
try {
    ensureProductionOrdersSchema($pdo);
    $poMapStmt = $pdo->query("SELECT id, inquiry_id FROM production_orders WHERE inquiry_id IS NOT NULL");
    foreach ($poMapStmt->fetchAll(PDO::FETCH_ASSOC) as $poRow) {
        $productionOrderByInquiry[(int) $poRow['inquiry_id']] = (int) $poRow['id'];
    }
} catch (Throwable $e) {
    $productionOrderByInquiry = [];
}

// ── Status counts for filter tabs ─────────────────────────────
$scWhere = "WHERE is_active=1";
$scParams = [];
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $scWhere .= " AND (dealer_id = ? OR created_by = ? OR assigned_to = ?)";
    $scParams[] = $dlrId;
    $scParams[] = $currentUserId;
    $scParams[] = $currentUserId;
} elseif ($roleSlug !== 'super_admin' && $roleSlug !== 'admin' && !can('inquiries', 'view_all')) {
    $scWhere .= " AND (assigned_to = ? OR created_by = ?)";
    $scParams[] = $currentUserId;
    $scParams[] = $currentUserId;
}

$scSql = "SELECT status, COUNT(*) cnt FROM inquiries $scWhere GROUP BY status";
$scStmt = $pdo->prepare($scSql);
$scStmt->execute($scParams);
$scRows = $scStmt->fetchAll(PDO::FETCH_ASSOC);

$sc = ['All' => count($inquiries)];
foreach ($scRows as $r)
    $sc[$r['status']] = $r['cnt'];

$totalAllSql = "SELECT COUNT(*) FROM inquiries $scWhere";
$totalAllStmt = $pdo->prepare($totalAllSql);
$totalAllStmt->execute($scParams);
$totalAll = (int) $totalAllStmt->fetchColumn();

require_once __DIR__ . '/../includes/header.php';
?>

<style>
    /* ══════════════════════════════════
   INQUIRY MASTER STYLES
   ══════════════════════════════════ */

    /* Status Filter Tabs */
    .inq-filter-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 0.5rem;
        margin-bottom: 1.25rem;
    }

    .ift-tab {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        padding: 0.45rem 1rem;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        border: 1.5px solid transparent;
        transition: all 0.2s ease;
        white-space: nowrap;
    }

    .ift-tab .ift-count {
        background: rgba(255, 255, 255, 0.18);
        color: inherit;
        border-radius: 999px;
        padding: 1px 7px;
        font-size: 0.68rem;
        font-weight: 700;
    }

    /* Tab colors */
    .ift-all {
        background: rgba(255, 255, 255, 0.06);
        border-color: rgba(255, 255, 255, 0.1);
        color: var(--text-muted);
    }

    .ift-all.active,
    .ift-all:hover {
        background: #CC0000;
        border-color: #CC0000;
        color: #fff;
    }

    .ift-new {
        background: rgba(59, 130, 246, 0.1);
        border-color: rgba(59, 130, 246, 0.25);
        color: #60a5fa;
    }

    .ift-new.active,
    .ift-new:hover {
        background: #3b82f6;
        border-color: #3b82f6;
        color: #fff;
    }

    .ift-progress {
        background: rgba(245, 158, 11, 0.1);
        border-color: rgba(245, 158, 11, 0.25);
        color: #fbbf24;
    }

    .ift-progress.active,
    .ift-progress:hover {
        background: #f59e0b;
        border-color: #f59e0b;
        color: #fff;
    }

    .ift-qualified {
        background: rgba(168, 85, 247, 0.1);
        border-color: rgba(168, 85, 247, 0.25);
        color: #c084fc;
    }

    .ift-qualified.active,
    .ift-qualified:hover {
        background: #a855f7;
        border-color: #a855f7;
        color: #fff;
    }

    .ift-won {
        background: rgba(16, 185, 129, 0.1);
        border-color: rgba(16, 185, 129, 0.25);
        color: #34d399;
    }

    .ift-won.active,
    .ift-won:hover {
        background: #10b981;
        border-color: #10b981;
        color: #fff;
    }

    .ift-lost {
        background: rgba(239, 68, 68, 0.1);
        border-color: rgba(239, 68, 68, 0.25);
        color: #f87171;
    }

    .ift-lost.active,
    .ift-lost:hover {
        background: #ef4444;
        border-color: #ef4444;
        color: #fff;
    }

    .ift-hold {
        background: rgba(249, 115, 22, 0.1);
        border-color: rgba(249, 115, 22, 0.25);
        color: #fb923c;
    }

    .ift-hold.active,
    .ift-hold:hover {
        background: #f97316;
        border-color: #f97316;
        color: #fff;
    }

    /* Light theme tab */
    [data-theme="light"] .ift-all {
        background: rgba(0, 0, 0, 0.04);
        border-color: rgba(0, 0, 0, 0.1);
        color: rgba(0, 0, 0, 0.5);
    }

    /* Search & Filter bar */
    .inq-toolbar {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        flex-wrap: wrap;
        margin-bottom: 1rem;
    }

    .inq-search {
        flex: 0 1 350px;
        position: relative;
    }

    .inq-search input {
        width: 100%;
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        padding: 0.55rem 0.9rem 0.55rem 2.4rem;
        color: var(--text-primary);
        font-size: 0.85rem;
        font-family: 'Inter', sans-serif;
        outline: none;
        transition: all 0.2s;
    }

    .inq-search input:focus {
        border-color: var(--red-primary);
        box-shadow: 0 0 0 3px rgba(204, 0, 0, 0.1);
    }

    .inq-search i {
        position: absolute;
        left: 0.8rem;
        top: 50%;
        transform: translateY(-50%);
        color: var(--text-faint);
        font-size: 0.9rem;
        pointer-events: none;
    }

    .inq-filter-sel {
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        padding: 0.55rem 0.9rem;
        color: var(--text-primary);
        font-size: 0.82rem;
        font-family: 'Inter', sans-serif;
        outline: none;
        cursor: pointer;
        min-width: 140px;
    }

    .inq-filter-sel:focus {
        border-color: var(--red-primary);
    }

    .inq-view-switch {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: 999px;
        padding: 0.2rem;
    }

    .ivs-btn {
        border: none;
        background: transparent;
        color: var(--text-muted);
        border-radius: 999px;
        font-size: 0.76rem;
        font-weight: 700;
        letter-spacing: 0.3px;
        padding: 0.38rem 0.62rem;
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        cursor: pointer;
    }

    .ivs-btn i {
        color: inherit;
    }

    .ivs-btn.active {
        background: linear-gradient(135deg, #CC0000, #990000);
        color: #fff !important;
    }

    .ivs-btn.active i {
        color: #fff !important;
    }

    /* Card view */
    .inq-cards-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
        gap: 0.95rem;
    }

    .inq-card {
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: 12px;
        padding: 0.9rem;
    }

    .inq-card-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.6rem;
        margin-bottom: 0.65rem;
    }

    .inq-card-meta {
        display: grid;
        grid-template-columns: 1fr auto;
        gap: 0.6rem;
        margin-top: 0.65rem;
    }

    .inq-card-date {
        font-size: 0.74rem;
        color: var(--text-muted);
        white-space: nowrap;
    }

    .inq-card-assigned {
        font-size: 0.78rem;
        color: var(--text-primary);
        display: flex;
        align-items: center;
        gap: 0.4rem;
    }

    .inq-mini-avatar {
        width: 24px;
        height: 24px;
        border-radius: 50%;
        background: linear-gradient(135deg, #CC0000, #990000);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: #fff;
        font-size: 0.65rem;
        font-weight: 700;
        overflow: hidden;
    }

    .inq-mini-avatar img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .inq-card-actions {
        display: flex;
        gap: 0.45rem;
        justify-content: flex-end;
        margin-top: 0.65rem;
    }

    /* Kanban view */
    .inq-kanban-board {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
        gap: 0.9rem;
    }

    .inq-kanban-col {
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: 12px;
        display: flex;
        flex-direction: column;
        min-height: 280px;
        overflow: hidden;
    }

    .inq-kanban-head {
        padding: 0.62rem 0.7rem;
        border-bottom: 1px solid var(--border);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.5rem;
        font-size: 0.78rem;
        font-weight: 800;
    }

    .inq-kanban-count {
        background: rgba(255, 255, 255, 0.22);
        border-radius: 999px;
        padding: 1px 8px;
        font-size: 0.7rem;
        font-weight: 700;
    }

    .inq-kanban-list {
        padding: 0.65rem;
        display: flex;
        flex-direction: column;
        gap: 0.65rem;
        overflow-y: auto;
        overflow-x: hidden;
        max-height: 68vh;
        scrollbar-gutter: stable;
    }

    .inq-k-card {
        background: rgba(255, 255, 255, 0.02);
        border: 1px solid var(--border);
        border-radius: 10px;
        padding: 0.65rem;
    }

    .inq-k-card[draggable="true"] {
        cursor: grab;
    }

    .inq-k-card.dragging {
        opacity: 0.55;
        transform: scale(0.98);
    }

    .inq-kanban-list.drop-hover {
        outline: 2px dashed rgba(204, 0, 0, 0.5);
        outline-offset: -2px;
        border-radius: 10px;
        background: rgba(204, 0, 0, 0.05);
    }

    .inq-k-title {
        font-size: 0.84rem;
        font-weight: 800;
        color: var(--text-primary);
        line-height: 1.2;
    }

    .inq-k-sub {
        margin-top: 0.24rem;
        font-size: 0.73rem;
        color: var(--text-muted);
    }

    .inq-k-foot {
        margin-top: 0.55rem;
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 0.45rem;
        flex-wrap: wrap;
    }

    .inq-k-foot .inq-actions {
        margin-left: auto;
        flex-wrap: wrap;
        justify-content: flex-end;
    }

    .inq-k-title {
        word-break: break-word;
    }

    /* Table */
    .inq-table-wrap {
        overflow-x: auto;
    }

    .inq-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.84rem;
    }

    .inq-table thead tr {
        background: rgba(204, 0, 0, 0.04);
        border-bottom: 2px solid var(--border);
    }

    [data-theme="light"] .inq-table thead tr {
        background: rgba(204, 0, 0, 0.05);
    }

    .inq-table thead th {
        padding: 0.85rem 1rem;
        text-align: left;
        font-size: 0.68rem;
        font-weight: 800;
        letter-spacing: 1.2px;
        text-transform: uppercase;
        color: var(--red-primary);
        white-space: nowrap;
    }

    .inq-table tbody tr {
        border-bottom: 1px solid var(--border);
        transition: background 0.15s;
    }

    .inq-table tbody tr:last-child {
        border-bottom: none;
    }

    .inq-table tbody tr:hover {
        background: rgba(204, 0, 0, 0.03);
    }

    [data-theme="light"] .inq-table tbody tr:hover {
        background: rgba(204, 0, 0, 0.04);
    }

    .inq-table td {
        padding: 0.8rem 1rem;
        vertical-align: middle;
        color: var(--text-primary);
    }

    /* Inquiry number */
    .inq-no {
        font-family: 'Poppins', sans-serif;
        font-size: 0.78rem;
        font-weight: 700;
        color: #CC0000;
        background: rgba(204, 0, 0, 0.08);
        padding: 3px 9px;
        border-radius: 6px;
        white-space: nowrap;
    }

    /* Lead name cell */
    .inq-lead-block {
        padding: 0.48rem 0.58rem;
        border-radius: 9px;
        border: 1px solid rgba(204, 0, 0, 0.28);
        background: linear-gradient(135deg, rgba(204, 0, 0, 0.12), rgba(204, 0, 0, 0.03));
    }

    .inq-lead-name {
        font-weight: 800;
        font-size: 0.92rem;
        color: var(--text-primary);
        line-height: 1.2;
    }

    .inq-lead-sub {
        font-size: 0.76rem;
        font-weight: 700;
        color: var(--text-muted);
        margin-top: 3px;
        line-height: 1.22;
    }

    .inq-lead-sub i {
        color: var(--red-primary);
        opacity: 0.9;
    }

    /* Lead type badges */
    .inq-type-cell {
        text-align: center;
    }

    .lt-dealer,
    .lt-architect,
    .lt-customer,
    .lt-direct {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 86px;
        padding: 4px 12px;
        border-radius: 999px;
        font-size: 0.73rem;
        font-weight: 800;
        letter-spacing: 0.45px;
        border-width: 1px;
        border-style: solid;
    }

    .lt-dealer {
        background: rgba(6, 182, 212, 0.2);
        color: #22d3ee;
        border-color: rgba(6, 182, 212, 0.38);
    }

    .lt-architect {
        background: rgba(168, 85, 247, 0.2);
        color: #c084fc;
        border-color: rgba(168, 85, 247, 0.38);
    }

    .lt-customer {
        background: rgba(34, 197, 94, 0.2);
        color: #4ade80;
        border-color: rgba(34, 197, 94, 0.38);
    }

    .lt-direct {
        background: rgba(148, 163, 184, 0.2);
        color: #e2e8f0;
        border-color: rgba(148, 163, 184, 0.38);
    }

    /* Status dropdown */
    .inq-status-cell {
        text-align: center;
    }

    .status-dropdown-wrap {
        position: relative;
        display: inline-block;
    }

    .status-sel {
        appearance: none;
        -webkit-appearance: none;
        border: none;
        border-radius: 999px;
        min-width: 104px;
        padding: 4px 12px;
        font-size: 0.7rem;
        font-weight: 700;
        cursor: pointer;
        text-align: center;
        text-align-last: center;
        outline: none;
        transition: opacity 0.2s;
    }

    .status-sel:hover {
        opacity: 0.85;
    }

    :root:not([data-theme="light"]) .status-sel option {
        background: #1b1b1b;
        color: #f5f5f5;
    }

    [data-theme="light"] .status-sel option {
        background: #ffffff;
        color: #1a1a2e;
    }

    .ss-new {
        background: #3b82f6;
        color: #fff;
    }

    .ss-progress {
        background: #f59e0b;
        color: #fff;
    }

    .ss-qualified {
        background: #a855f7;
        color: #fff;
    }

    .ss-won {
        background: #10b981;
        color: #fff;
    }

    .ss-lost {
        background: #ef4444;
        color: #fff;
    }

    .ss-hold {
        background: #f97316;
        color: #fff;
    }

    .ss-unqualified {
        background: #6b7280;
        color: #fff;
    }

    /* Priority */
    .pri-high {
        background: rgba(239, 68, 68, 0.15);
        color: #f87171;
        border: 1px solid rgba(239, 68, 68, 0.25);
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
    }

    .pri-medium {
        background: rgba(245, 158, 11, 0.15);
        color: #fbbf24;
        border: 1px solid rgba(245, 158, 11, 0.25);
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
    }

    .pri-low {
        background: rgba(34, 197, 94, 0.15);
        color: #4ade80;
        border: 1px solid rgba(34, 197, 94, 0.25);
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
    }

    /* Action buttons */
    .inq-actions {
        display: flex;
        gap: 0.4rem;
        align-items: center;
    }

    .inq-btn-edit,
    .inq-btn-del,
    .inq-btn-fu,
    .inq-btn-share,
    .inq-btn-prod {
        width: 30px;
        height: 30px;
        border-radius: 7px;
        border: 1px solid transparent;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        font-size: 0.85rem;
        transition: all 0.18s;
        background: none;
    }

    .inq-btn-edit {
        border-color: rgba(59, 130, 246, 0.3);
        color: #60a5fa;
    }

    .inq-btn-edit:hover {
        background: rgba(59, 130, 246, 0.15);
        border-color: #3b82f6;
    }

    .inq-btn-del {
        border-color: rgba(239, 68, 68, 0.3);
        color: #f87171;
    }

    .inq-btn-del:hover {
        background: rgba(239, 68, 68, 0.15);
        border-color: #ef4444;
    }

    .inq-btn-fu {
        border-color: rgba(16, 185, 129, 0.3);
        color: #34d399;
        text-decoration: none;
    }

    .inq-btn-fu:hover {
        background: rgba(16, 185, 129, 0.15);
        border-color: #10b981;
        color: #34d399;
    }

    .inq-btn-share {
        border-color: rgba(99, 102, 241, 0.3);
        color: #6366f1;
    }

    .inq-btn-share:hover {
        background: rgba(99, 102, 241, 0.15);
        border-color: #4f46e5;
        color: #4f46e5;
    }

    .inq-btn-prod {
        border-color: rgba(5, 150, 105, 0.35);
        color: #059669;
        text-decoration: none;
    }

    .inq-btn-prod:hover {
        background: rgba(5, 150, 105, 0.12);
        border-color: #059669;
        color: #047857;
    }

    /* Modal for Add/Edit */
    .inq-modal-overlay {
        position: fixed;
        inset: 0;
        background: rgba(0, 0, 0, 0.7);
        z-index: 2000;
        display: flex;
        align-items: flex-start;
        justify-content: center;
        padding: 1.5rem 1rem;
        opacity: 0;
        visibility: hidden;
        transition: all 0.25s ease;
        overflow-y: auto;
    }

    .inq-modal-overlay.open {
        opacity: 1;
        visibility: visible;
    }

    .inq-modal {
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: var(--radius-lg);
        width: 100%;
        max-width: 750px;
        max-height: 92vh;
        box-shadow: 0 30px 70px rgba(0, 0, 0, 0.6);
        transform: translateY(30px) scale(0.97);
        transition: transform 0.25s ease;
        position: relative;
        display: flex;
        flex-direction: column;
    }

    .inq-modal-overlay.open .inq-modal {
        transform: translateY(0) scale(1);
    }

    .inq-modal-top-bar {
        height: 3px;
        background: linear-gradient(90deg, #CC0000, #FF3333, #CC0000);
        flex-shrink: 0;
    }

    .inq-modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 1.25rem 1.5rem;
        border-bottom: 1px solid var(--border);
        flex-shrink: 0;
    }

    .inq-modal-title {
        font-family: 'Poppins', sans-serif;
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--text-primary);
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .inq-modal-close {
        width: 30px;
        height: 30px;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid var(--border);
        color: var(--text-muted);
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: all 0.2s;
        font-size: 1.1rem;
    }

    .inq-modal-close:hover {
        background: rgba(204, 0, 0, 0.15);
        border-color: #CC0000;
        color: #CC0000;
    }

    .inq-modal-body {
        padding: 1.5rem;
        overflow-y: auto;
        flex: 1;
    }

    .inq-modal-footer {
        padding: 1rem 1.5rem;
        border-top: 1px solid var(--border);
        display: flex;
        justify-content: flex-end;
        gap: 0.75rem;
        flex-shrink: 0;
    }

    /* Form sections */
    .form-section-title {
        font-size: 0.7rem;
        font-weight: 800;
        letter-spacing: 1.5px;
        text-transform: uppercase;
        color: var(--red-primary);
        margin: 1.25rem 0 0.85rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .form-section-title::after {
        content: '';
        flex: 1;
        height: 1px;
        background: var(--border);
    }

    .form-grid-2 {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 1rem;
    }

    .form-grid-3 {
        display: grid;
        grid-template-columns: 1fr 1fr 1fr;
        gap: 1rem;
    }

    @media(max-width:600px) {

        .form-grid-2,
        .form-grid-3 {
            grid-template-columns: 1fr;
        }
    }

    .lead-label-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        margin-bottom: 0.5rem;
    }

    .lead-label-action {
        font-size: 0.75rem;
        font-weight: 700;
        color: var(--red-primary);
        text-decoration: none;
        white-space: nowrap;
    }

    .lead-label-action:hover {
        text-decoration: underline;
    }

    .lead-basic-row {
        grid-column: 1 / -1;
    }

    .lead-contact-row {
        grid-column: 1 / -1;
        margin-top: 0.25rem;
    }

    .lead-address-display {
        margin-top: 0.5rem;
        padding: 0.6rem 0.75rem;
        background: rgba(59, 130, 246, 0.08);
        border: 1px solid rgba(59, 130, 246, 0.2);
        border-radius: 6px;
        font-size: 0.8rem;
        color: var(--text-primary);
        line-height: 1.4;
    }

    .lead-address-display .addr-label {
        font-size: 0.68rem;
        color: var(--text-muted);
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 0.25rem;
    }

    .lead-address-display .addr-line {
        margin-bottom: 0.2rem;
    }

    /* Toast */
    .toast-wrap {
        position: fixed;
        top: 1rem;
        right: 1rem;
        z-index: 9999;
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
        pointer-events: none;
    }

    .toast-msg {
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: 10px;
        padding: 0.8rem 1.2rem;
        min-width: 260px;
        max-width: 360px;
        display: flex;
        align-items: center;
        gap: 0.75rem;
        box-shadow: 0 8px 25px rgba(0, 0, 0, 0.5);
        pointer-events: all;
        font-size: 0.84rem;
        animation: toastIn 0.3s ease;
    }

    .toast-msg.ok {
        border-left: 3px solid #10b981;
    }

    .toast-msg.err {
        border-left: 3px solid #ef4444;
    }

    @keyframes toastIn {
        from {
            opacity: 0;
            transform: translateX(20px)
        }

        to {
            opacity: 1;
            transform: translateX(0)
        }
    }

    /* Empty state */
    .inq-empty {
        text-align: center;
        padding: 3.5rem 1.5rem;
        color: var(--text-faint);
    }

    .inq-empty i {
        font-size: 3.5rem;
        opacity: 0.3;
        margin-bottom: 1rem;
        color: #CC0000;
    }

    /* light theme overrides for modal */
    [data-theme="light"] .inq-modal {
        background: #fff;
        box-shadow: 0 20px 50px rgba(0, 0, 0, 0.2);
    }

    [data-theme="light"] .inq-modal-header {
        border-bottom-color: rgba(0, 0, 0, 0.08);
    }

    [data-theme="light"] .inq-modal-footer {
        border-top-color: rgba(0, 0, 0, 0.08);
    }

    [data-theme="light"] .inq-modal-close {
        background: rgba(0, 0, 0, 0.04);
        border-color: rgba(0, 0, 0, 0.1);
        color: rgba(0, 0, 0, 0.5);
    }

    [data-theme="light"] .inq-search input {
        background: #f8f9fb;
        border-color: rgba(0, 0, 0, 0.12);
        color: #1a1a2e;
    }

    [data-theme="light"] .inq-filter-sel {
        background: #f8f9fb;
        border-color: rgba(0, 0, 0, 0.12);
        color: #1a1a2e;
    }

    [data-theme="light"] .inq-view-switch {
        background: #f8f9fb;
        border-color: rgba(0, 0, 0, 0.12);
    }

    [data-theme="light"] .ivs-btn {
        color: #556070;
    }

    [data-theme="light"] .ivs-btn.active,
    [data-theme="light"] .ivs-btn.active i {
        color: #fff !important;
    }

    [data-theme="light"] .inq-card,
    [data-theme="light"] .inq-kanban-col {
        background: #fff;
        border-color: rgba(0, 0, 0, 0.1);
    }

    [data-theme="light"] .inq-k-card {
        background: #fff;
        border-color: rgba(0, 0, 0, 0.08);
    }

    [data-theme="light"] .inq-table thead th {
        color: #CC0000;
    }

    [data-theme="light"] .inq-table tbody tr:hover {
        background: rgba(204, 0, 0, 0.03);
    }

    [data-theme="light"] .inq-table td {
        color: #1a1a2e;
    }

    [data-theme="light"] .lt-direct {
        color: #64748b;
    }

    [data-theme="light"] .inq-lead-block {
        border-color: rgba(204, 0, 0, 0.24);
        background: linear-gradient(135deg, rgba(204, 0, 0, 0.1), rgba(204, 0, 0, 0.02));
    }

    [data-theme="light"] .inq-lead-name {
        color: #111827;
    }

    [data-theme="light"] .inq-lead-sub {
        color: #5b6474;
    }

    [data-theme="light"] .toast-msg {
        background: #fff;
        border-color: rgba(0, 0, 0, 0.08);
        box-shadow: 0 6px 20px rgba(0, 0, 0, 0.12);
    }

    .required {
        color: #CC0000;
        font-weight: bold;
        margin-left: 2px;
    }

    .inq-btn-convert:hover {
        background: rgba(16, 185, 129, 0.15);
        border-color: #10b981;
    }

    .lost-remark-wrap {
        margin-top: 5px;
        padding: 6px 10px;
        background: rgba(239, 68, 68, 0.08);
        border-left: 3px solid #ef4444;
        border-radius: 4px;
        font-size: 0.72rem;
        color: #f87171;
        line-height: 1.3;
        display: flex;
        align-items: flex-start;
        gap: 6px;
        max-width: 180px;
        word-break: break-word;
    }

    .lost-remark-wrap i {
        color: #fca5a5;
        font-size: 0.8rem;
        margin-top: 1px;
    }

    .inq-card .lost-remark-wrap,
    .inq-k-card .lost-remark-wrap {
        max-width: 100%;
        margin-bottom: 5px;
    }

    .inq-table td .lost-remark-wrap {
        max-width: 150px;
        margin-top: 4px;
    }

    .bulk-bar {
        position: fixed;
        bottom: 1.5rem;
        left: 50%;
        transform: translateX(-50%) translateY(100px);
        background: var(--bg-card);
        border: 2px solid var(--red-primary);
        border-radius: 14px;
        padding: 0.8rem 1.8rem;
        display: flex;
        align-items: center;
        gap: 1.5rem;
        box-shadow: 0 15px 50px rgba(0, 0, 0, 0.6);
        z-index: 2500;
        transition: transform 0.4s cubic-bezier(.34, 1.56, .64, 1);
    }

    .bulk-bar.active {
        transform: translateX(-50%) translateY(0);
    }

    .bulk-count {
        font-family: 'Poppins', sans-serif;
        font-weight: 800;
        color: var(--red-primary);
        border-right: 1px solid var(--border);
        padding-right: 1.5rem;
        font-size: 0.9rem;
    }

    .bulk-actions {
        display: flex;
        gap: 0.75rem;
    }

    .inq-btn-convert {
        width: 30px;
        height: 30px;
        padding: 0;
        border-radius: 7px;
        border: 1px solid rgba(16, 185, 129, 0.3);
        color: #10b981;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        font-size: 0.85rem;
        transition: all 0.18s;
        background: none;
        line-height: 1;
        white-space: nowrap;
    }

    .inq-btn-convert:hover {
        background: rgba(16, 185, 129, 0.15);
        border-color: #10b981;
    }

    .inq-table .inq-btn-convert {
        width: 30px;
        padding: 0;
    }

    .conv-choice-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 1rem;
        margin-top: 1rem;
    }

    .conv-choice-card {
        background: var(--bg-body);
        border: 1px solid var(--border);
        border-radius: 12px;
        padding: 1.25rem 1rem;
        text-align: center;
        cursor: pointer;
        transition: all 0.25s;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 0.75rem;
    }

    .conv-choice-card:hover {
        border-color: var(--red-primary);
        background: rgba(204, 0, 0, 0.05);
        transform: translateY(-4px);
        box-shadow: 0 8px 20px rgba(0, 0, 0, 0.3);
    }

    .conv-choice-icon {
        width: 44px;
        height: 44px;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.05);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.4rem;
        color: var(--text-muted);
        transition: all 0.25s;
    }

    .conv-choice-card:hover .conv-choice-icon {
        background: var(--red-primary);
        color: #fff;
    }

    .conv-choice-label {
        font-weight: 700;
        font-size: 0.85rem;
        color: var(--text-primary);
    }

    .conv-choice-desc {
        font-size: 0.7rem;
        color: var(--text-faint);
        line-height: 1.3;
    }

    /* Force Selection Column Visibility */
    .inq-table th:first-child,
    .inq-table td:first-child {
        display: table-cell !important;
        visibility: visible !important;
        opacity: 1 !important;
    }

    .inq-filter-drawer {
        background: var(--bg-card);
        border: 1px solid var(--border);
        border-radius: var(--radius-lg);
        padding: 1.25rem;
        margin-bottom: 1.5rem;
        box-shadow: 0 10px 30px rgba(0, 0, 0, 0.1);
        animation: drawerIn 0.3s ease-out;
    }

    @keyframes drawerIn {
        from {
            opacity: 0;
            transform: translateY(-10px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    [data-theme="light"] .inq-filter-drawer {
        background: #fff;
        box-shadow: 0 5px 20px rgba(0, 0, 0, 0.05);
    }

    .lms-label {
        display: block;
        font-size: 0.7rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--text-faint);
        margin-bottom: 0.4rem;
    }

    .lms-control {
        width: 100%;
        background: var(--bg-body);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        padding: 0.45rem 0.75rem;
        color: var(--text-primary);
        font-size: 0.82rem;
        outline: none;
        transition: all 0.2s;
    }

    .lms-control:focus {
        border-color: var(--red-primary);
    }
</style>

<!-- Toast container -->
<div class="toast-wrap" id="toastWrap"></div>

<!-- Page Header -->
<div class="page-header">
    <div class="page-title-wrap">
        <div class="d-flex align-items-center gap-3">
            <h2 class="mb-0">All Inquiries</h2>
            <?php if ($canAdd): ?>
                <button class="btn-lms btn-lms-primary btn-lms-sm" id="btnAddInquiry">
                    <i class="bi bi-plus-lg"></i> Add Inquiry
                </button>
            <?php endif; ?>
            <?php if ($canExportInquiries):
                $exportParams = $_GET;
                $exportParams['action'] = 'export';
                unset($exportParams['view']);
                $exportUrl = BASE_URL . 'pages/inquiries.php?' . http_build_query($exportParams);
                ?>
                <a class="btn-lms btn-lms-ghost btn-lms-sm" href="<?= htmlspecialchars($exportUrl) ?>">
                    <i class="bi bi-download"></i> Export
                </a>
            <?php endif; ?>
        </div>
        <div class="page-breadcrumb">Home / <span>Inquiries</span></div>
    </div>
</div>

<!-- Status Filter Tabs (Dynamic from Inquiry Status Master) -->
<div class="inq-filter-tabs">
    <?php
    // All tab
    $isAllActive = !$filterStatus ? 'active' : '';
    ?>
    <a href="<?= BASE_URL ?>pages/inquiries.php<?= $viewQueryStart ?>" class="ift-tab ift-all <?= $isAllActive ?>"
        style="<?= $isAllActive ? 'background:#CC0000;border-color:#CC0000;color:#fff;' : '' ?>">
        <i class="bi bi-grid-fill"></i> All
        <span class="ift-count"><?= $totalAll ?></span>
    </a>
    <?php foreach ($statusMasterRows as $sm):
        $sName = $sm['status_name'];
        $c1 = $sm['color1'];
        $c2 = $sm['color2'];
        $tc = $sm['text_color'];
        $isActive = ($filterStatus === $sName);
        $cnt = $sc[$sName] ?? 0;
        $href = BASE_URL . 'pages/inquiries.php?status=' . urlencode($sName) . $viewQueryJoin;
        $activeStyle = $isActive ? "background:linear-gradient(135deg,{$c1},{$c2});border-color:{$c1};color:{$tc};" : "background:rgba(0,0,0,0.06);border-color:rgba(255,255,255,0.08);color:{$c1};";
        ?>
        <a href="<?= $href ?>" class="ift-tab<?= $isActive ? ' active' : '' ?>" style="<?= $activeStyle ?>">
            <?= htmlspecialchars($sName) ?>
            <span class="ift-count" style="background:rgba(255,255,255,0.2);color:inherit;"><?= $cnt ?></span>
        </a>
    <?php endforeach; ?>
</div>

<!-- Toolbar -->
<form method="GET" action="" id="filterForm">
    <!-- Preserve existing fixed filters as hidden if not in drawer -->
    <?php if ($filterStatus): ?><input type="hidden" name="status"
            value="<?= htmlspecialchars($filterStatus) ?>"><?php endif; ?>
    <input type="hidden" name="view" value="<?= htmlspecialchars($viewMode) ?>">

    <div class="inq-toolbar">
        <div class="inq-search">
            <i class="bi bi-search"></i>
            <input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search inquiry, name…"
                id="searchInput">
        </div>

        <div class="inq-view-switch" role="tablist" aria-label="Inquiry View">
            <button type="button" class="ivs-btn <?= $viewMode === 'grid' ? 'active' : '' ?>"
                onclick="switchView('grid')"><i class="bi bi-table"></i> Grid</button>
            <button type="button" class="ivs-btn <?= $viewMode === 'card' ? 'active' : '' ?>"
                onclick="switchView('card')"><i class="bi bi-grid-3x3-gap"></i> Card</button>
            <button type="button" class="ivs-btn <?= $viewMode === 'kanban' ? 'active' : '' ?>"
                onclick="switchView('kanban')"><i class="bi bi-columns-gap"></i> Kanban</button>
        </div>

        <select class="inq-filter-sel" name="type" onchange="this.form.submit()">
            <option value="">All Types</option>
            <?php if ($roleSlug !== 'dealer'): ?>
                <option value="Dealer" <?= $filterType === 'Dealer' ? 'selected' : '' ?>>Dealer</option>
            <?php endif; ?>
            <option value="Architect" <?= $filterType === 'Architect' ? 'selected' : '' ?>>Architect</option>
            <option value="Customer" <?= $filterType === 'Customer' ? 'selected' : '' ?>>Customer</option>
        </select>

        <button type="button" class="btn-lms btn-lms-outline-primary btn-lms-sm ms-1" onclick="toggleFilterDrawer()">
            <i class="bi bi-funnel"></i> Filter
        </button>

        <div style="font-size:0.8rem;color:var(--text-faint);white-space:nowrap;margin-left:auto;">
            <?= count($inquiries) ?> record<?= count($inquiries) !== 1 ? 's' : '' ?>
        </div>
    </div>

    <!-- Filter Drawer -->
    <div class="inq-filter-drawer" id="filterDrawer"
        style="display: <?= ($fromDate || $toDate || $filterAssigned || $filterSource || $filterSite || $filterPriority) ? 'block' : 'none' ?>;">
        <div class="row g-3">
            <div class="col-md-2">
                <label class="lms-label">From Date</label>
                <input type="date" name="from_date" class="lms-control" value="<?= htmlspecialchars($fromDate) ?>">
            </div>
            <div class="col-md-2">
                <label class="lms-label">To Date</label>
                <input type="date" name="to_date" class="lms-control" value="<?= htmlspecialchars($toDate) ?>">
            </div>
            <?php if ($roleSlug !== 'dealer'): ?>
                <div class="col-md-2">
                    <label class="lms-label">Assigned To</label>
                    <select name="assigned_to" class="lms-control">
                        <option value="">All Staff</option>
                        <?php foreach ($users as $u): ?>
                            <option value="<?= $u['id'] ?>" <?= (int) $filterAssigned === (int) $u['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($u['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-md-2">
                <label class="lms-label">Source</label>
                <select name="source_id" class="lms-control">
                    <option value="">All Sources</option>
                    <?php foreach ($sources as $s): ?>
                        <option value="<?= $s['id'] ?>" <?= (int) $filterSource === (int) $s['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['source_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="lms-label">Site Type</label>
                <select name="site_type_id" class="lms-control">
                    <option value="">All Sites</option>
                    <?php foreach ($siteTypes as $st): ?>
                        <option value="<?= $st['id'] ?>" <?= (int) $filterSite === (int) $st['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($st['site_type_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1">
                <label class="lms-label">Priority</label>
                <select name="priority" class="lms-control">
                    <option value="">All</option>
                    <option value="High" <?= $filterPriority === 'High' ? 'selected' : '' ?>>High</option>
                    <option value="Medium" <?= $filterPriority === 'Medium' ? 'selected' : '' ?>>Medium</option>
                    <option value="Low" <?= $filterPriority === 'Low' ? 'selected' : '' ?>>Low</option>
                </select>
            </div>
            <div class="col-md-1 d-flex gap-2">
                <button type="submit" class="btn-lms btn-lms-primary w-100">Apply</button>
            </div>
            <div class="col-md-2">
                <a href="<?= BASE_URL ?>pages/inquiries.php?view=<?= $viewMode ?>"
                    class="btn-lms btn-lms-ghost w-100 text-center" style="text-decoration:none;">Reset All</a>
            </div>
        </div>
    </div>
</form>

<!-- Inquiries Table -->
<div class="lms-card" <?= $viewMode === 'grid' ? '' : 'style="display:none;"' ?>>
    <div class="inq-table-wrap">
        <?php if ($inquiries): ?>
            <table class="inq-table" data-dt-search="0" data-dt-length="0" data-dt-max-filters="0" <?= $viewMode === 'grid' ? '' : 'data-no-datatable="1"' ?>>
                <thead>
                    <tr>
                        <th style="width:45px; text-align: center;" class="no-sort" data-priority="1">
                            <div style="display: flex; align-items: center; justify-content: center; gap: 4px;">
                                <span style="font-size: 0.65rem; color: var(--text-faint);">SEL</span>
                                <input type="checkbox" id="checkAllInq" onclick="toggleAllInq(this.checked)"
                                    style="cursor:pointer; margin: 0;">
                            </div>
                        </th>
                        <th>#</th>
                        <th>Inquiry No</th>
                        <th>Lead / Source</th>
                        <th>Type</th>
                        <th>Assigned</th>
                        <th>Status</th>
                        <th>Lost Reason</th>
                        <th>Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inquiries as $i => $inq):
                        $leadType = $inq['lead_type'] ?? '';
                        $typeLabelDisplay = $leadType ? $leadType : 'Direct';
                        $leadNameDetail = match ($leadType) {
                            'Dealer' => $inq['dealer_name'] ?? '',
                            'Architect' => ($inq['architect_name'] ?? '') . (!empty($inq['architect_institute']) ? " (" . $inq['architect_institute'] . ")" : ""),
                            'Customer' => $inq['customer_name'] ?? '',
                            'Other' => $inq['architect_name'] ?? ($inq['basic_customer_name'] ?? ''),
                            default => ''
                        };
                        if ($leadNameDetail !== '' && $leadNameDetail !== '—') {
                            $typeLabelDisplay .= ' (' . $leadNameDetail . ')';
                        }
                        $typeLabel = $typeLabelDisplay;
                        $leadName = match ($leadType) {
                            'Dealer' => $inq['dealer_name'] ?? '—',
                            'Architect' => ($inq['architect_name'] ?? '—') . (!empty($inq['architect_institute']) ? " (" . $inq['architect_institute'] . ")" : ""),
                            'Customer' => $inq['customer_name'] ?? '—',
                            default => ($inq['basic_customer_name'] ?? '—')
                        };
                        $leadContactMaster = match ($leadType) {
                            'Dealer' => $inq['dealer_contact_person'] ?? '',
                            'Architect' => $inq['architect_contact_person'] ?? '',
                            'Customer' => $inq['customer_contact_person'] ?? '',
                            default => ($inq['basic_contact_person'] ?? '')
                        };
                        $leadContact = trim((string) ($inq['basic_contact_person'] ?? '')) !== ''
                            ? (string) $inq['basic_contact_person']
                            : $leadContactMaster;
                        $leadPhone = match ($leadType) {
                            'Dealer' => $inq['dealer_phone'] ?? '',
                            'Architect' => $inq['architect_phone'] ?? '',
                            'Customer' => $inq['customer_phone'] ?? '',
                            default => ($inq['basic_mobile'] ?? '')
                        };
                        $leadEmail = match ($leadType) {
                            'Dealer' => $inq['dealer_email'] ?? '',
                            'Architect' => $inq['architect_email'] ?? '',
                            'Customer' => $inq['customer_email'] ?? '',
                            default => ($inq['basic_email'] ?? '')
                        };
                        $leadAddressMaster = match ($leadType) {
                            'Dealer' => $inq['dealer_address'] ?? '',
                            'Architect' => $inq['architect_address'] ?? '',
                            'Customer' => $inq['customer_address'] ?? '',
                            default => ($inq['basic_address'] ?? '')
                        };
                        $leadAddress = trim((string) ($inq['basic_address'] ?? '')) !== ''
                            ? (string) $inq['basic_address']
                            : $leadAddressMaster;
                        $typeClass = match ($leadType) {
                            'Dealer' => 'lt-dealer',
                            'Architect' => 'lt-architect',
                            'Customer' => 'lt-customer',
                            default => 'lt-direct'
                        };
                        // Dynamic status style from master
                        [$sc1, $sc2, $stc] = $statusStyles[$inq['status']] ?? $defaultStyle;
                        ?>
                        <tr id="row-<?= $inq['id'] ?>">
                            <?php $displayInquiryNo = normalizeInquiryNo((string) ($inq['inquiry_no'] ?? ''), (int) $inq['id']); ?>
                            <td><input type="checkbox" class="inq-check" value="<?= $inq['id'] ?>" onchange="checkSelection()">
                            </td>
                            <td style="color:var(--text-faint);font-size:0.75rem;"><?= $i + 1 ?></td>
                            <td><span class="inq-no"><?= htmlspecialchars($displayInquiryNo) ?></span></td>
                            <td>
                                <div class="inq-lead-block">
                                    <div class="inq-lead-name">
                                        <?= htmlspecialchars(!empty($inq['client_name']) ? $inq['client_name'] : ($leadContact !== '' ? $leadContact : $leadName)) ?>
                                        <?php if ($leadType === 'Architect' && !empty($inq['architect_institute']) && $leadContact === ''): ?>
                                            <span class="ms-1 badge bg-info-subtle border border-info-subtle"
                                                style="font-size: 0.65rem; font-weight: 600; color: #0891b2;">
                                                <?= htmlspecialchars($inq['architect_institute']); ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="inq-lead-sub"><i
                                            class="bi bi-broadcast me-1"></i><?= htmlspecialchars($inq['source_name'] ?? '—') ?>
                                    </div>
                                    <?php if (!empty($inq['site_type_name'])): ?>
                                        <div class="inq-lead-sub"><i
                                                class="bi bi-grid-3x3-gap me-1"></i><?= htmlspecialchars($inq['site_type_name']) ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($leadContact !== '' && $leadContact !== $leadName): ?>
                                        <div class="inq-lead-sub">
                                            <i class="bi bi-building me-1"></i><?= htmlspecialchars($leadName) ?>
                                            <?php if ($leadType === 'Architect' && !empty($inq['architect_institute'])): ?>
                                                <span class="ms-1 badge bg-info-subtle border border-info-subtle"
                                                    style="font-size: 0.65rem; font-weight: 600; color: #0891b2;">
                                                    <?= htmlspecialchars($inq['architect_institute']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($leadPhone !== ''): ?>
                                        <div class="inq-lead-sub"><i
                                                class="bi bi-telephone me-1"></i><?= htmlspecialchars($leadPhone) ?></div>
                                    <?php endif; ?>
                                    <?php if ($leadEmail !== ''): ?>
                                        <div class="inq-lead-sub"><i
                                                class="bi bi-envelope me-1"></i><?= htmlspecialchars($leadEmail) ?></div>
                                    <?php endif; ?>
                                    <?php if ($leadAddress !== ''): ?>
                                        <div class="inq-lead-sub"><i
                                                class="bi bi-geo-alt me-1"></i><?= htmlspecialchars($leadAddress) ?></div>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="inq-type-cell"><span class="<?= $typeClass ?>"><?= htmlspecialchars($typeLabel) ?></span>
                            </td>
                            <td>
                                <?php if ($inq['assigned_name']): ?>
                                    <div style="display:flex;align-items:center;gap:0.4rem;">
                                        <span class="inq-mini-avatar" title="<?= htmlspecialchars($inq['assigned_name']) ?>">
                                            <?php if (!empty($inq['assigned_photo'])): ?>
                                                <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($inq['assigned_photo']) ?>"
                                                    alt="Avatar">
                                            <?php else: ?>
                                                <?= strtoupper(substr((string) $inq['assigned_name'], 0, 1)) ?>
                                            <?php endif; ?>
                                        </span>
                                        <span style="font-size:0.78rem;"><?= htmlspecialchars($inq['assigned_name']) ?></span>
                                    </div>
                                <?php else: ?>
                                    <span style="color:var(--text-faint);font-size:0.78rem;">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="inq-status-cell">
                                <!-- Dynamic colored status dropdown -->
                                <select class="status-sel"
                                    style="background:linear-gradient(135deg,<?= $sc1 ?>,<?= $sc2 ?>);color:<?= $stc ?>;"
                                    onchange="changeStatusDyn(<?= $inq['id'] ?>, this)" data-id="<?= $inq['id'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
                                    <?php foreach ($statusMasterRows as $smOpt): ?>
                                        <option value="<?= htmlspecialchars($smOpt['status_name']) ?>"
                                            <?= $inq['status'] === $smOpt['status_name'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($smOpt['status_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <?php if ($inq['status'] === 'Lost' && !empty($inq['lost_reason'])): ?>
                                    <div class="lost-remark-wrap" title="<?= htmlspecialchars($inq['lost_reason']) ?>">
                                        <i class="bi bi-info-circle"></i>
                                        <span><?= htmlspecialchars($inq['lost_reason']) ?></span>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:0.78rem;color:var(--text-muted);white-space:nowrap;">
                                <?= date('d M Y', strtotime($inq['inquiry_date'])) ?>
                            </td>
                            <td>
                                <div class="inq-actions">
                                    <?php
                                    $inqId = (int) $inq['id'];
                                    if (($inq['status'] ?? '') === 'Won'):
                                        if (empty($inq['customer_id']) && can('inquiries', 'edit') && can('customers', 'add')): ?>
                                            <button type="button" class="inq-btn-convert" title="Convert to Customer"
                                                onclick="doConvertRedirect('customers', <?= $inqId ?>)">
                                                <i class="bi bi-person-plus-fill"></i>
                                            </button>
                                        <?php endif;
                                        $existingPoId = $productionOrderByInquiry[$inqId] ?? null;
                                        if ($existingPoId && can('production', 'edit')): ?>
                                            <a class="inq-btn-prod" title="Open Production Order"
                                                href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $existingPoId ?>">
                                                <i class="bi bi-gear-wide-connected"></i>
                                            </a>
                                        <?php /* elseif (!$existingPoId && canCreateProductionOrder()): ?>
                                            <a class="inq-btn-prod" title="Create Production Order"
                                                href="<?= BASE_URL ?>pages/production_order_create.php?inquiry_id=<?= $inqId ?>">
                                                <i class="bi bi-hammer"></i>
                                            </a>
                                        <?php */ endif; ?>
                                    <?php endif; ?>
                                    <?php if ($canFollowups): ?>
                                        <a class="inq-btn-fu" title="Follow-ups"
                                            href="<?= BASE_URL ?>pages/followups.php?inquiry_id=<?= $inqId ?>">
                                            <i class="bi bi-telephone-fill"></i>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($canEdit): ?>
                                        <button class="inq-btn-share" title="Share/Copy Details"
                                            onclick="openShareInq(<?= $inqId ?>)">
                                            <i class="bi bi-share-fill"></i>
                                        </button>
                                        <button class="inq-btn-edit" title="Edit" onclick="openEdit(<?= $inqId ?>)">
                                            <i class="bi bi-pencil-fill"></i>
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                        <button class="inq-btn-del" title="Delete"
                                            onclick="deleteInq(<?= $inqId ?>, '<?= htmlspecialchars($displayInquiryNo) ?>')">
                                            <i class="bi bi-trash-fill"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <div class="inq-empty">
                <i class="bi bi-inbox"></i>
                <p style="font-size:0.95rem;font-weight:600;margin-bottom:0.5rem;">No inquiries found</p>
                <?php if ($canAdd): ?>
                    <p style="font-size:0.82rem;">Try adjusting filters or <a href="#" onclick="openAdd();return false;"
                            style="color:#CC0000;">add a new inquiry</a></p>
                <?php else: ?>
                    <p style="font-size:0.82rem;">Try adjusting filters.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- ════════════════════════════════════
     ADD / EDIT INQUIRY MODAL
     ════════════════════════════════════ -->
<?php if ($viewMode === 'card'): ?>
    <div class="inq-cards-grid">
        <?php if ($inquiries): ?>
            <?php foreach ($inquiries as $inq):
                $leadType = $inq['lead_type'] ?? '';
                $typeLabelDisplay = $leadType ? $leadType : 'Direct';
                $leadNameDetail = match ($leadType) {
                    'Dealer' => $inq['dealer_name'] ?? '',
                    'Architect' => ($inq['architect_name'] ?? '') . (!empty($inq['architect_institute']) ? " (" . $inq['architect_institute'] . ")" : ""),
                    'Customer' => $inq['customer_name'] ?? '',
                    'Other' => $inq['architect_name'] ?? ($inq['basic_customer_name'] ?? ''),
                    default => ''
                };
                if ($leadNameDetail !== '' && $leadNameDetail !== '—') {
                    $typeLabelDisplay .= ' (' . $leadNameDetail . ')';
                }
                $typeLabel = $typeLabelDisplay;
                $leadName = match ($leadType) {
                    'Dealer' => $inq['dealer_name'] ?? '—',
                    'Architect' => $inq['architect_name'] ?? '—',
                    'Customer' => $inq['customer_name'] ?? '—',
                    default => ($inq['basic_customer_name'] ?? '—')
                };
                $leadContactMaster = match ($leadType) {
                    'Dealer' => $inq['dealer_contact_person'] ?? '',
                    'Architect' => $inq['architect_contact_person'] ?? '',
                    'Customer' => $inq['customer_contact_person'] ?? '',
                    default => ($inq['basic_contact_person'] ?? '')
                };
                $leadContact = trim((string) ($inq['basic_contact_person'] ?? '')) !== ''
                    ? (string) $inq['basic_contact_person']
                    : $leadContactMaster;
                $leadPhone = match ($leadType) {
                    'Dealer' => $inq['dealer_phone'] ?? '',
                    'Architect' => $inq['architect_phone'] ?? '',
                    'Customer' => $inq['customer_phone'] ?? '',
                    default => ($inq['basic_mobile'] ?? '')
                };
                $leadEmail = match ($leadType) {
                    'Dealer' => $inq['dealer_email'] ?? '',
                    'Architect' => $inq['architect_email'] ?? '',
                    'Customer' => $inq['customer_email'] ?? '',
                    default => ($inq['basic_email'] ?? '')
                };
                $leadAddressMaster = match ($leadType) {
                    'Dealer' => $inq['dealer_address'] ?? '',
                    'Architect' => $inq['architect_address'] ?? '',
                    'Customer' => $inq['customer_address'] ?? '',
                    default => ($inq['basic_address'] ?? '')
                };
                $leadAddress = trim((string) ($inq['basic_address'] ?? '')) !== ''
                    ? (string) $inq['basic_address']
                    : $leadAddressMaster;
                $typeClass = match ($leadType) {
                    'Dealer' => 'lt-dealer',
                    'Architect' => 'lt-architect',
                    'Customer' => 'lt-customer',
                    default => 'lt-direct'
                };
                [$sc1, $sc2, $stc] = $statusStyles[$inq['status']] ?? $defaultStyle;
                $displayInquiryNo = normalizeInquiryNo((string) ($inq['inquiry_no'] ?? ''), (int) $inq['id']);
                ?>
                <div class="inq-card" id="card-<?= (int) $inq['id'] ?>">
                    <div class="inq-card-head">
                        <span class="inq-no"><?= htmlspecialchars($displayInquiryNo) ?></span>
                        <span class="<?= $typeClass ?>"><?= htmlspecialchars($typeLabel) ?></span>
                    </div>
                    <div class="inq-lead-block">
                        <div class="inq-lead-name">
                            <?= htmlspecialchars(!empty($inq['client_name']) ? $inq['client_name'] : ($leadContact !== '' ? $leadContact : $leadName)) ?>
                            <?php if ($leadType === 'Architect' && !empty($inq['architect_institute']) && $leadContact === ''): ?>
                                <span class="ms-1 badge bg-info-subtle border border-info-subtle"
                                    style="font-size: 0.65rem; font-weight: 600; color: #0891b2;">
                                    <?= htmlspecialchars($inq['architect_institute']); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="inq-lead-sub"><i
                                class="bi bi-broadcast me-1"></i><?= htmlspecialchars($inq['source_name'] ?? '—') ?></div>
                        <?php if (!empty($inq['site_type_name'])): ?>
                            <div class="inq-lead-sub"><i
                                    class="bi bi-grid-3x3-gap me-1"></i><?= htmlspecialchars($inq['site_type_name'] ?? '') ?></div>
                        <?php endif; ?>
                        <?php if ($leadContact !== '' && $leadContact !== $leadName): ?>
                            <div class="inq-lead-sub">
                                <i class="bi bi-building me-1"></i><?= htmlspecialchars($leadName) ?>
                                <?php if ($leadType === 'Architect' && !empty($inq['architect_institute'])): ?>
                                    <span class="ms-1 badge bg-info-subtle border border-info-subtle"
                                        style="font-size: 0.65rem; font-weight: 600; color: #0891b2;">
                                        <?= htmlspecialchars($inq['architect_institute']); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($leadPhone !== ''): ?>
                            <div class="inq-lead-sub"><i class="bi bi-telephone me-1"></i><?= htmlspecialchars($leadPhone) ?></div>
                        <?php endif; ?>
                        <?php if ($leadEmail !== ''): ?>
                            <div class="inq-lead-sub"><i class="bi bi-envelope me-1"></i><?= htmlspecialchars($leadEmail) ?></div>
                        <?php endif; ?>
                        <?php if ($leadAddress !== ''): ?>
                            <div class="inq-lead-sub"><i class="bi bi-geo-alt me-1"></i><?= htmlspecialchars($leadAddress) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="inq-card-meta">
                        <div class="inq-card-assigned">
                            <?php if (!empty($inq['assigned_name'])): ?>
                                <span class="inq-mini-avatar">
                                    <?php if (!empty($inq['assigned_photo'])): ?>
                                        <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($inq['assigned_photo']) ?>"
                                            alt="Avatar">
                                    <?php else: ?>
                                        <?= strtoupper(substr((string) $inq['assigned_name'], 0, 1)) ?>
                                    <?php endif; ?>
                                </span>
                                <span><?= htmlspecialchars((string) $inq['assigned_name']) ?></span>
                            <?php else: ?>
                                <span style="color:var(--text-faint); font-size: 0.75rem;">Unassigned</span>
                            <?php endif; ?>
                        </div>
                        <div class="inq-card-date"><?= date('d M Y', strtotime((string) $inq['inquiry_date'])) ?></div>
                    </div>
                    <div style="margin-top: 8px;">
                        <select class="status-sel"
                            style="background:linear-gradient(135deg,<?= $sc1 ?>,<?= $sc2 ?>);color:<?= $stc ?>;width:100%;"
                            onchange="changeStatusDyn(<?= $inq['id'] ?>, this)" data-id="<?= $inq['id'] ?>" <?= $canEdit ? '' : 'disabled' ?>>
                            <?php foreach ($statusMasterRows as $smOpt): ?>
                                <option value="<?= htmlspecialchars($smOpt['status_name']) ?>" <?= $inq['status'] === $smOpt['status_name'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($smOpt['status_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($inq['status'] === 'Lost' && !empty($inq['lost_reason'])): ?>
                            <div class="lost-remark-wrap">
                                <i class="bi bi-info-circle"></i>
                                <span><?= htmlspecialchars($inq['lost_reason']) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="inq-card-actions">
                        <?php if (($inq['status'] ?? '') === 'Won'):
                            if (empty($inq['customer_id']) && can('inquiries', 'edit') && can('customers', 'add')): ?>
                                <button type="button" class="inq-btn-convert" title="Convert to Customer"
                                    onclick="doConvertRedirect('customers', <?= (int) $inq['id'] ?>)">
                                    <i class="bi bi-person-plus-fill"></i>
                                </button>
                            <?php endif;
                            $existingPoId = $productionOrderByInquiry[(int) $inq['id']] ?? null;
                            if ($existingPoId && can('production', 'edit')): ?>
                                <a class="inq-btn-prod" title="Open Production Order"
                                    href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $existingPoId ?>">
                                    <i class="bi bi-gear-wide-connected"></i>
                                </a>
                            <?php /* elseif (!$existingPoId && canCreateProductionOrder()): ?>
                                <a class="inq-btn-prod" title="Create Production Order"
                                    href="<?= BASE_URL ?>pages/production_order_create.php?inquiry_id=<?= (int) $inq['id'] ?>">
                                    <i class="bi bi-hammer"></i>
                                </a>
                            <?php */ endif; ?>
                        <?php endif; ?>
                        <?php if ($canFollowups): ?>
                            <a class="inq-btn-fu" title="Follow-ups"
                                href="<?= BASE_URL ?>pages/followups.php?inquiry_id=<?= (int) $inq['id'] ?>"><i
                                    class="bi bi-telephone-fill"></i></a>
                        <?php endif; ?>
                        <?php if ($canEdit): ?>
                            <button class="inq-btn-share" title="Share/Copy Details" onclick="openShareInq(<?= (int) $inq['id'] ?>)"><i
                                    class="bi bi-share-fill"></i></button>
                            <button class="inq-btn-edit" title="Edit" onclick="openEdit(<?= (int) $inq['id'] ?>)"><i
                                    class="bi bi-pencil-fill"></i></button>
                        <?php endif; ?>
                        <?php if ($canDelete): ?>
                            <button class="inq-btn-del" title="Delete"
                                onclick="deleteInq(<?= (int) $inq['id'] ?>, '<?= htmlspecialchars($displayInquiryNo) ?>')"><i
                                    class="bi bi-trash-fill"></i></button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="lms-card">
                <div class="inq-empty">
                    <i class="bi bi-inbox"></i>
                    <p style="font-size:0.95rem;font-weight:600;margin-bottom:0.5rem;">No inquiries found</p>
                    <p style="font-size:0.82rem;">Try adjusting filters.</p>
                </div>
            </div>
        <?php endif; ?>
    </div>
<?php elseif ($viewMode === 'kanban'): ?>
    <?php
    $kanbanBuckets = [];
    foreach ($statusMasterRows as $sm)
        $kanbanBuckets[$sm['status_name']] = [];
    foreach ($inquiries as $inq) {
        $stName = (string) ($inq['status'] ?? '');
        if (!isset($kanbanBuckets[$stName]))
            $kanbanBuckets[$stName] = [];
        $kanbanBuckets[$stName][] = $inq;
    }
    ?>
    <div class="inq-kanban-board">
        <?php foreach ($statusMasterRows as $sm):
            $statusName = (string) $sm['status_name'];
            $items = $kanbanBuckets[$statusName] ?? [];
            $kc1 = (string) $sm['color1'];
            $kc2 = (string) $sm['color2'];
            $ktc = (string) $sm['text_color'];
            ?>
            <div class="inq-kanban-col" data-status="<?= htmlspecialchars($statusName) ?>">
                <div class="inq-kanban-head"
                    style="background:linear-gradient(135deg,<?= htmlspecialchars($kc1) ?>,<?= htmlspecialchars($kc2) ?>);color:<?= htmlspecialchars($ktc) ?>;">
                    <span><?= htmlspecialchars($statusName) ?></span>
                    <span class="inq-kanban-count"><?= count($items) ?></span>
                </div>
                <div class="inq-kanban-list" data-status="<?= htmlspecialchars($statusName) ?>">
                    <?php if ($items): ?>
                        <?php foreach ($items as $inq):
                            $leadType = $inq['lead_type'] ?? '';
                            $typeLabelDisplay = ($leadType && $leadType !== 'Other') ? $leadType : 'Direct';
                            $leadNameDetail = match ($leadType) {
                                'Dealer' => $inq['dealer_name'] ?? '',
                                'Architect' => ($inq['architect_name'] ?? '') . (!empty($inq['architect_institute']) ? " (" . $inq['architect_institute'] . ")" : ""),
                                'Customer' => $inq['customer_name'] ?? '',
                                'Other' => $inq['architect_name'] ?? ($inq['basic_customer_name'] ?? ''),
                                default => ''
                            };
                            if ($leadNameDetail !== '' && $leadNameDetail !== '—') {
                                if ($leadType === 'Other')
                                    $typeLabelDisplay = 'Other (' . $leadNameDetail . ')';
                                else
                                    $typeLabelDisplay .= ' (' . $leadNameDetail . ')';
                            }
                            $typeLabel = $typeLabelDisplay;
                            $leadName = match ($leadType) {
                                'Dealer' => $inq['dealer_name'] ?? '—',
                                'Architect' => ($inq['architect_name'] ?? '—') . (!empty($inq['architect_institute']) ? " (" . $inq['architect_institute'] . ")" : ""),
                                'Customer' => $inq['customer_name'] ?? '—',
                                default => ($inq['basic_customer_name'] ?? '—')
                            };
                            $leadContactMaster = match ($leadType) {
                                'Dealer' => $inq['dealer_contact_person'] ?? '',
                                'Architect' => $inq['architect_contact_person'] ?? '',
                                'Customer' => $inq['customer_contact_person'] ?? '',
                                default => ($inq['basic_contact_person'] ?? '')
                            };
                            $leadContact = trim((string) ($inq['basic_contact_person'] ?? '')) !== ''
                                ? (string) $inq['basic_contact_person']
                                : $leadContactMaster;
                            $typeClass = match ($leadType) {
                                'Dealer' => 'lt-dealer',
                                'Architect' => 'lt-architect',
                                'Customer' => 'lt-customer',
                                default => 'lt-direct'
                            };
                            $displayInquiryNo = normalizeInquiryNo((string) ($inq['inquiry_no'] ?? ''), (int) $inq['id']);
                            ?>
                            <div class="inq-k-card" id="kanban-<?= (int) $inq['id'] ?>" data-id="<?= (int) $inq['id'] ?>"
                                data-status="<?= htmlspecialchars($statusName) ?>" <?= $canEdit ? 'draggable="true"' : '' ?>>
                                <div class="inq-k-title">
                                    <?= htmlspecialchars(!empty($inq['client_name']) ? $inq['client_name'] : ($leadContact !== '' ? $leadContact : $leadName)) ?>
                                    <?php if ($leadType === 'Architect' && !empty($inq['architect_institute']) && $leadContact === ''): ?>
                                        <span class="ms-1 badge bg-info-subtle border border-info-subtle"
                                            style="font-size: 0.6rem; font-weight: 600; vertical-align: middle; color: #0891b2;">
                                            <?= htmlspecialchars($inq['architect_institute']); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($leadContact !== '' && $leadContact !== $leadName): ?>
                                    <div class="inq-k-sub">
                                        <i class="bi bi-building me-1"></i><?= htmlspecialchars($leadName) ?>
                                        <?php if ($leadType === 'Architect' && !empty($inq['architect_institute'])): ?>
                                            <span class="ms-1 badge bg-info-subtle border border-info-subtle"
                                                style="font-size: 0.6rem; font-weight: 600; vertical-align: middle; color: #0891b2;">
                                                <?= htmlspecialchars($inq['architect_institute']); ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <div class="inq-k-sub"><?= htmlspecialchars($displayInquiryNo) ?></div>
                                <?php if ($inq['status'] === 'Lost' && !empty($inq['lost_reason'])): ?>
                                    <div class="lost-remark-wrap">
                                        <i class="bi bi-info-circle"></i>
                                        <span><?= htmlspecialchars($inq['lost_reason']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <div class="inq-k-sub"><?= date('d M Y', strtotime((string) $inq['inquiry_date'])) ?></div>
                                <div class="inq-k-foot">
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="<?= $typeClass ?>"
                                            style="min-width: unset; padding: 2px 8px; font-size: 0.65rem;"><?= htmlspecialchars($typeLabel) ?></span>
                                        <?php if (!empty($inq['assigned_name'])): ?>
                                            <span class="inq-mini-avatar" title="<?= htmlspecialchars($inq['assigned_name']) ?>"
                                                style="width: 20px; height: 20px; font-size: 0.55rem;">
                                                <?php if (!empty($inq['assigned_photo'])): ?>
                                                    <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($inq['assigned_photo']) ?>"
                                                        alt="Avatar">
                                                <?php else: ?>
                                                    <?= strtoupper(substr((string) $inq['assigned_name'], 0, 1)) ?>
                                                <?php endif; ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="inq-actions">
                                        <?php if (($inq['status'] ?? '') === 'Won'):
                                            if (empty($inq['customer_id']) && can('inquiries', 'edit') && can('customers', 'add')): ?>
                                                <button type="button" class="inq-btn-convert" title="Convert to Customer"
                                                    onclick="doConvertRedirect('customers', <?= (int) $inq['id'] ?>)">
                                                    <i class="bi bi-person-plus-fill"></i>
                                                </button>
                                            <?php endif;
                                            $existingPoId = $productionOrderByInquiry[(int) $inq['id']] ?? null;
                                            if ($existingPoId && can('production', 'edit')): ?>
                                                <a class="inq-btn-prod" title="Open Production Order"
                                                    href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $existingPoId ?>">
                                                    <i class="bi bi-gear-wide-connected"></i>
                                                </a>
                                            <?php /* elseif (!$existingPoId && canCreateProductionOrder()): ?>
                                                <a class="inq-btn-prod" title="Create Production Order"
                                                    href="<?= BASE_URL ?>pages/production_order_create.php?inquiry_id=<?= (int) $inq['id'] ?>">
                                                    <i class="bi bi-hammer"></i>
                                                </a>
                                            <?php */ endif; ?>
                                        <?php endif; ?>
                                        <?php if ($canFollowups): ?>
                                            <a class="inq-btn-fu" title="Follow-ups"
                                                href="<?= BASE_URL ?>pages/followups.php?inquiry_id=<?= (int) $inq['id'] ?>"><i
                                                    class="bi bi-telephone-fill"></i></a>
                                        <?php endif; ?>
                                        <?php if ($canEdit): ?>
                                            <button class="inq-btn-share" title="Share/Copy Details"
                                                onclick="openShareInq(<?= (int) $inq['id'] ?>)"><i class="bi bi-share-fill"></i></button>
                                            <button class="inq-btn-edit" title="Edit" onclick="openEdit(<?= (int) $inq['id'] ?>)"><i
                                                    class="bi bi-pencil-fill"></i></button>
                                        <?php endif; ?>
                                        <?php if ($canDelete): ?>
                                            <button class="inq-btn-del" title="Delete"
                                                onclick="deleteInq(<?= (int) $inq['id'] ?>, '<?= htmlspecialchars($displayInquiryNo) ?>')"><i
                                                    class="bi bi-trash-fill"></i></button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="inq-k-sub">No inquiries</div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- Bulk Actions Floating Bar -->
<div class="bulk-bar" id="bulkBar">
    <div class="bulk-count"><span id="selectedCount">0</span> Selected</div>
    <div class="bulk-actions">
        <button class="btn-lms btn-lms-primary btn-lms-sm" onclick="openBulkAssign()">
            <i class="bi bi-person-gear"></i> Assign to Employee
        </button>
        <button class="btn-lms btn-lms-ghost btn-lms-sm" onclick="clearSelection()">
            Cancel
        </button>
    </div>
</div>

<div class="inq-modal-overlay" id="inqModal">
    <div class="inq-modal">
        <div class="inq-modal-top-bar"></div>
        <div class="inq-modal-header">
            <div class="inq-modal-title"><i class="bi bi-diagram-3-fill text-red"></i> <span id="modalTitle">New
                    Inquiry</span></div>
            <button class="inq-modal-close" onclick="closeModal()"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="inq-modal-body">
            <form id="inqForm">
                <input type="hidden" id="inq_id" name="inq_id" value="0">

                <!-- Lead Info -->
                <div class="form-section-title"><i class="bi bi-person-lines-fill"></i> Lead Information</div>
                <div class="form-grid-2 align-items-start">
                    <div>
                        <div class="lead-label-row">
                            <label class="lms-label mb-0">Lead Type <span class="required">*</span></label>
                        </div>
                        <select class="lms-control" id="lead_type" name="lead_type" onchange="toggleLeadFields()"
                            required>
                            <option value="">— Select Type —</option>
                            <?php if (($_SESSION['role_slug'] ?? '') !== 'dealer'): ?>
                                <option value="Dealer">Dealer</option>
                            <?php endif; ?>
                            <option value="Architect">Architect</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                    <div id="lead_addon_container">
                        <!-- Dealer Area (Selection only) -->
                        <div id="field_dealer" style="display:none;">
                            <div class="lead-label-row">
                                <label class="lms-label mb-0">Dealer</label>
                                <!-- <a href="#" class="lead-label-action" id="dealerAddNewLink" onclick="setLeadMode('dealer','new');return false;">+ Add new dealer</a> -->
                                <!-- <a href="#" class="lead-label-action" id="dealerSelectExistingLink" onclick="setLeadMode('dealer','select');return false;" style="display:none;">Select existing</a> -->
                            </div>
                            <div class="lead-mode lead-mode-select" id="dealerSelectWrap">
                                <select class="lms-control" name="dealer_id" id="dealer_id">
                                    <option value="">— Select Dealer —</option>
                                    <?php foreach ($dealers as $d): ?>
                                        <option value="<?= (int) $d['id'] ?>"
                                            data-contact-person="<?= htmlspecialchars($d['contact_person'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-lead-name="<?= htmlspecialchars($d['dealer_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-phone="<?= htmlspecialchars($d['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-address="<?= htmlspecialchars($d['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-city="<?= htmlspecialchars($d['city'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-state="<?= htmlspecialchars($d['state'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-country="<?= htmlspecialchars($d['country'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-pincode="<?= htmlspecialchars($d['pincode'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                            <?= htmlspecialchars($d['dealer_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="dealer_address_display" class="lead-address-display" style="display:none;">
                                </div>
                            </div>
                        </div>

                        <!-- Architect Area (Selection only) -->
                        <div id="field_architect" style="display:none;">
                            <div class="lead-label-row">
                                <label class="lms-label mb-0">Architect / Interior <span
                                        class="required">*</span></label>
                                <!-- <a href="#" class="lead-label-action" id="architectAddNewLink" onclick="setLeadMode('architect','new');return false;">+ Add new architect / interior</a> -->
                                <!-- <a href="#" class="lead-label-action" id="architectSelectExistingLink" onclick="setLeadMode('architect','select');return false;" style="display:none;">Select existing</a> -->
                            </div>
                            <div class="lead-mode lead-mode-select" id="architectSelectWrap">
                                <select class="lms-control" name="architect_id" id="architect_id">
                                    <option value="">— Select Architect / Interior —</option>
                                    <?php foreach ($architects as $a): ?>
                                        <option value="<?= (int) $a['id'] ?>"
                                            data-contact-person="<?= htmlspecialchars($a['contact_person'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-lead-name="<?= htmlspecialchars($a['architect_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-phone="<?= htmlspecialchars($a['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-address="<?= htmlspecialchars($a['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-city="<?= htmlspecialchars($a['city'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-state="<?= htmlspecialchars($a['state'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-country="<?= htmlspecialchars($a['country'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-pincode="<?= htmlspecialchars($a['pincode'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                            <?= htmlspecialchars($a['architect_name']) ?>
                                            <?php if (!empty($a['institute'])): ?>
                                                (<?= htmlspecialchars($a['institute']) ?>)<?php endif; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="architect_address_display" class="lead-address-display" style="display:none;">
                                </div>
                            </div>
                        </div>

                        <!-- Customer Selection (Selection only) -->
                        <div id="field_customer_hdr" style="display:none;">
                            <div class="lead-label-row">
                                <label class="lms-label mb-0">Customer</label>
                                <!-- <a href="#" class="lead-label-action" id="customerAddNewLink" onclick="setLeadMode('customer','new');return false;">+ Add new customer</a> -->
                                <!-- <a href="#" class="lead-label-action" id="customerSelectExistingLink" onclick="setLeadMode('customer','select');return false;" style="display:none;">Select existing</a> -->
                            </div>
                            <div class="lead-mode lead-mode-select" id="customerSelectWrap">
                                <select class="lms-control" name="customer_id" id="customer_id">
                                    <option value="">— Select Customer —</option>
                                    <?php foreach ($customers as $c): ?>
                                        <option value="<?= (int) $c['id'] ?>"
                                            data-contact-person="<?= htmlspecialchars($c['contact_person'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-lead-name="<?= htmlspecialchars($c['customer_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-phone="<?= htmlspecialchars($c['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-address="<?= htmlspecialchars($c['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-city="<?= htmlspecialchars($c['city'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-state="<?= htmlspecialchars($c['state'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-country="<?= htmlspecialchars($c['country'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-pincode="<?= htmlspecialchars($c['pincode'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                            <?= htmlspecialchars($c['customer_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div id="customer_address_display" class="lead-address-display" style="display:none;">
                                </div>
                            </div>
                        </div>
                    </div>
                </div><!-- End form-grid-2 -->


                <!-- Lead Details / Displays / Add New Forms -->
                <div id="lead_supplemental_container">
                    <!-- Selected Contact display -->
                    <div class="lead-basic-row" id="leadContactRow" style="display:none; margin-top:0.75rem;">
                        <label class="lms-label">Contact Person</label>
                        <input class="lms-control" type="text" id="lead_contact_person" name="lead_contact_person"
                            placeholder="Contact Person" style="text-transform: uppercase;"
                            oninput="this.value = this.value.toUpperCase()">
                    </div>

                    <!-- Full-width 'Add New' forms list -->
                    <div id="lead_new_details_container" style="margin-top:0.75rem;">
                        <!-- Dealer New Form -->
                        <div class="lead-mode lead-mode-new" id="dealerNewWrap" style="display:none;">
                            <label class="lms-label">Dealer Name <span class="required">*</span></label>
                            <input class="lms-control" type="text" name="dealer_name_new" id="dealer_name_new"
                                placeholder="Dealer Name" style="text-transform: uppercase;"
                                oninput="this.value = this.value.toUpperCase()">
                            <div class="form-grid-2" style="margin-top:0.75rem;">
                                <div>
                                    <label class="lms-label">Contact Person Name</label>
                                    <input class="lms-control" type="text" name="dealer_contact_person_new"
                                        id="dealer_contact_person_new" placeholder="Contact Person Name"
                                        style="text-transform: uppercase;"
                                        oninput="this.value = this.value.toUpperCase()">
                                </div>
                                <div>
                                    <label class="lms-label">Phone</label>
                                    <input class="lms-control" type="text" name="dealer_phone_new" id="dealer_phone_new"
                                        placeholder="Phone">
                                </div>
                            </div>
                        </div>

                        <!-- Architect New Form -->
                        <div class="lead-mode lead-mode-new" id="architectNewWrap" style="display:none;">
                            <label class="lms-label">Architect Name <span class="required">*</span></label>
                            <input class="lms-control" type="text" name="architect_name_new" id="architect_name_new"
                                placeholder="Architect Name" style="text-transform: uppercase;"
                                oninput="this.value = this.value.toUpperCase()">
                            <div style="margin-top:0.75rem;">
                                <label class="lms-label">Contact Number <span class="required">*</span></label>
                                <input class="lms-control" type="text" name="architect_phone_new"
                                    id="architect_phone_new" placeholder="Contact Number">
                            </div>
                            <div class="form-grid-2" style="margin-top:0.75rem;">
                                <div>
                                    <label class="lms-label">Firm Name</label>
                                    <input class="lms-control" type="text" name="architect_firm_new"
                                        id="architect_firm_new" placeholder="Firm Name">
                                </div>
                                <div>
                                    <label class="lms-label">Contact Person Name</label>
                                    <input class="lms-control" type="text" name="architect_contact_person_new"
                                        id="architect_contact_person_new" placeholder="Contact Person Name"
                                        style="text-transform: uppercase;"
                                        oninput="this.value = this.value.toUpperCase()">
                                </div>
                            </div>
                        </div>

                        <!-- Customer New Form -->
                        <div class="lead-mode lead-mode-new" id="customerNewWrap" style="display:none;">
                            <label class="lms-label">Customer Name <span class="required">*</span></label>
                            <input class="lms-control" type="text" name="customer_name_new" id="customer_name_new"
                                placeholder="Customer Name" style="text-transform: uppercase;"
                                oninput="this.value = this.value.toUpperCase()">
                            <div class="form-grid-2" style="margin-top:0.75rem;">
                                <div>
                                    <label class="lms-label">Contact Person Name</label>
                                    <input class="lms-control" type="text" name="customer_contact_person_new"
                                        id="customer_contact_person_new" placeholder="Contact Person Name"
                                        style="text-transform: uppercase;"
                                        oninput="this.value = this.value.toUpperCase()">
                                </div>
                                <div>
                                    <label class="lms-label">Phone</label>
                                    <input class="lms-control" type="text" name="customer_phone_new"
                                        id="customer_phone_new" placeholder="Phone">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Other Lead (Location fields only, redundant name/mobile removed) -->
                    <div id="field_basic" style="display:none; margin-top:0.75rem;">
                        <div class="form-grid-2">
                            <!-- <div>
                                <label class="lms-label">Customer Name</label>
                                <input class="lms-control" type="text" name="basic_customer_name" id="basic_customer_name"
                                    placeholder="Customer Name" style="text-transform: uppercase;"
                                    oninput="this.value = this.value.toUpperCase(); syncClientName(this.value);">
                            </div>
                            <div>
                                <label class="lms-label">Mobile Number</label>
                                <input class="lms-control" type="text" name="basic_mobile" id="basic_mobile"
                                    placeholder="Mobile Number" oninput="syncClientMobile(this.value);">
                            </div> -->
                        </div>
                        <div class="form-grid-2" style="margin-top:0.75rem; display:none;">
                            <div>
                                <label class="lms-label">Alternative Number</label>
                                <input class="lms-control" type="text" name="basic_alt_mobile" id="basic_alt_mobile"
                                    placeholder="Alternative Number">
                            </div>
                            <div>
                                <label class="lms-label">Email</label>
                                <input class="lms-control" type="email" name="basic_email" id="basic_email"
                                    placeholder="Email">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Inquiry Details -->
                <div class="form-section-title"><i class="bi bi-clipboard-data-fill"></i> Inquiry Details</div>
                <div class="form-grid-2">
                    <div>
                        <label class="lms-label">Client Name <span class="required">*</span></label>
                        <input class="lms-control" type="text" id="client_name" name="client_name"
                            placeholder="CLIENT NAME" style="text-transform: uppercase;"
                            oninput="this.value = this.value.toUpperCase(); syncOtherName(this.value);" required>
                    </div>
                    <div>
                        <label class="lms-label">Client Mobile Number <span class="required">*</span></label>
                        <input class="lms-control" type="text" id="client_mobile_no" name="client_mobile_no"
                            placeholder="Client Mobile Number" oninput="syncOtherMobile(this.value);" required>
                    </div>
                </div>
                <div class="form-grid-2" style="margin-top:0.75rem;">
                    <div>
                        <label class="lms-label">Site Contact Person Name</label>
                        <input class="lms-control" type="text" id="client_contact_person" name="client_contact_person"
                            placeholder="Site Contact Person Name" style="text-transform: uppercase;"
                            oninput="this.value = this.value.toUpperCase();">
                    </div>
                    <div>
                        <label class="lms-label">Contact Person Number</label>
                        <input class="lms-control" type="text" id="client_contact_person_mobile_no"
                            name="client_contact_person_mobile_no" placeholder="Contact Person Number">
                    </div>
                </div>
                <div class="form-grid-3">
                    <div style="grid-column:1 / -1;">
                        <label class="lms-label">Inquiry Date <span class="required">*</span></label>
                        <input type="date" class="lms-control" name="inquiry_date" id="inquiry_date"
                            value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div style="display:none;">
                        <label class="lms-label">Priority</label>
                        <select class="lms-control" name="priority" id="priority" disabled>
                            <option value="High">🔴 High</option>
                            <option value="Medium" selected>🟡 Medium</option>
                            <option value="Low">🟢 Low</option>
                        </select>
                    </div>
                    <div style="display:none;">
                        <label class="lms-label">Lead Priority</label>
                        <select class="lms-control" name="lead_priority" id="lead_priority" disabled>
                            <option value="High">High</option>
                            <option value="Medium" selected>Medium</option>
                            <option value="Low">Low</option>
                        </select>
                    </div>
                </div>
                <div class="form-grid-2" style="margin-top:0.75rem;">
                    <div>
                        <label class="lms-label d-flex align-items-center justify-content-between">Country <a href="#"
                                class="text-primary small fw-normal ms-1"
                                onclick="openQuickAddLocation('country',null,null,'basic_country_id','basic_state_id','basic_city_id');return false;"><i
                                    class="bi bi-plus-circle"></i> Add</a></label>
                        <select class="lms-control" name="basic_country_id" id="basic_country_id">
                            <option value="">— Select Country —</option>
                            <?php foreach ($countries as $ct): ?>
                                <option value="<?= (int) $ct['id'] ?>"><?= htmlspecialchars($ct['country_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="lms-label d-flex align-items-center justify-content-between">State <a href="#"
                                class="text-primary small fw-normal ms-1"
                                onclick="openQuickAddLocation('state',null,document.getElementById('basic_country_id').value,'','basic_state_id','basic_city_id');return false;"><i
                                    class="bi bi-plus-circle"></i> Add</a></label>
                        <select class="lms-control" name="basic_state_id" id="basic_state_id" disabled>
                            <option value="">— Select State —</option>
                        </select>
                    </div>
                </div>
                <div class="form-grid-2" style="margin-top:0.75rem;">
                    <div>
                        <label class="lms-label d-flex align-items-center justify-content-between">City <a href="#"
                                class="text-primary small fw-normal ms-1"
                                onclick="openQuickAddLocation('city',document.getElementById('basic_state_id').value,document.getElementById('basic_country_id').value,'','','basic_city_id');return false;"><i
                                    class="bi bi-plus-circle"></i> Add</a></label>
                        <select class="lms-control" name="basic_city_id" id="basic_city_id" disabled>
                            <option value="">&mdash; Select City &mdash;</option>
                        </select>
                    </div>
                    <div>
                        <label class="lms-label">Pincode</label>
                        <input class="lms-control" type="text" name="basic_pincode" id="basic_pincode"
                            placeholder="Pincode">
                    </div>
                </div>
                <div style="margin-top:0.75rem;">
                    <label class="lms-label">Address</label>
                    <textarea class="lms-control" name="basic_address" id="basic_address" rows="2"
                        placeholder="Address"></textarea>
                </div>
                <div class="form-grid-2" style="margin-top:1rem;">
                    <div>
                        <label class="lms-label">Inquiry Source <span class="required">*</span></label>
                        <select class="lms-control" name="source_id" id="source_id" required>
                            <option value="">— Select Source —</option>
                            <?php foreach ($sources as $s): ?>
                                <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['source_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="lms-label">Site Type</label>
                        <select class="lms-control" name="site_type_id" id="site_type_id">
                            <option value="">— Select Site Type —</option>
                            <?php foreach ($siteTypes as $st): ?>
                                <option value="<?= $st['id'] ?>"><?= htmlspecialchars($st['site_type_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if (($_SESSION['role_slug'] ?? '') !== 'dealer'): ?>
                        <div>
                            <label class="lms-label">Assigned To</label>
                            <select class="lms-control" name="assigned_to">
                                <option value="">— Unassigned —</option>
                                <?php foreach ($users as $u): ?>
                                    <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div>
                        <label class="lms-label">Budget (₹)</label>
                        <input type="number" class="lms-control" name="budget" id="budget" placeholder="0.00"
                            step="0.01">
                    </div>
                </div>

                <!-- Status (dynamic from master) -->
                <div class="form-section-title"><i class="bi bi-flag-fill"></i> Status</div>
                <div class="form-grid-2">
                    <div>
                        <label class="lms-label">Current Status</label>
                        <select class="lms-control" name="status" id="status">
                            <?php foreach ($statusMasterRows as $smOpt): ?>
                                <option value="<?= htmlspecialchars($smOpt['status_name']) ?>">
                                    <?= htmlspecialchars($smOpt['status_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div id="lost_reason_field_wrap" style="display:none; margin-top:1rem;">
                    <label class="lms-label">Reason for Lost Status <span class="required">*</span></label>
                    <textarea class="lms-control" name="lost_reason" id="lost_reason" rows="2"
                        placeholder="Why was this lead lost?"></textarea>
                </div>

                <!-- Notes -->
                <div class="form-section-title"><i class="bi bi-chat-text-fill"></i> Notes</div>
                <textarea class="lms-control" name="notes" id="notes" placeholder="Add any relevant notes…"
                    rows="3"></textarea>

            </form>
        </div>
        <div class="inq-modal-footer">
            <button class="btn-lms btn-lms-ghost" onclick="closeModal()">Cancel</button>
            <button class="btn-lms btn-lms-primary" id="btnSaveInq" onclick="saveInquiry()">
                <i class="bi bi-check-lg"></i> <span id="saveBtnText">Save Inquiry</span>
            </button>
        </div>
    </div>
</div>

<!-- Bulk Assign Modal -->
<div class="inq-modal-overlay" id="bulkAssignModal">
    <div class="inq-modal" style="max-width:450px;">
        <div class="inq-modal-top-bar"></div>
        <div class="inq-modal-header">
            <div class="inq-modal-title"><i class="bi bi-person-gear"></i> Bulk Assign Inquiries</div>
            <button class="inq-modal-close" onclick="closeBulkModal()"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="inq-modal-body">
            <label class="lms-label">Select Employee</label>
            <select class="lms-control" id="bulk_employee_id">
                <option value="">— Select Employee —</option>
                <?php foreach ($users as $u): ?>
                    <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="text-muted mt-3" style="font-size:0.8rem;">
                Selected inquiries will be reassigned to the chosen employee.
            </p>
        </div>
        <div class="inq-modal-footer">
            <button class="btn-lms btn-lms-ghost" onclick="closeBulkModal()">Cancel</button>
            <button class="btn-lms btn-lms-primary" onclick="doBulkAssign()">
                <i class="bi bi-check-lg"></i> Reassign Now
            </button>
        </div>
    </div>
</div>

<!-- Convert Selection Modal Bypassed -->

<!-- Share Details Modal -->
<div class="inq-modal-overlay" id="shareInqModal">
    <div class="inq-modal" style="max-width:480px;">
        <div class="inq-modal-top-bar"></div>
        <div class="inq-modal-header">
            <div class="inq-modal-title"><i class="bi bi-share"></i> Share Inquiry Details</div>
            <button class="inq-modal-close" onclick="closeShareModal()"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="inq-modal-body">
            <p class="text-muted mb-3" style="font-size:0.8rem;">Select the fields you want to share/copy:</p>
            <div id="shareChoices" style="display:grid; grid-template-columns:1fr 1fr; gap:0.6rem;">
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="inquiry_no"> Inquiry No
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="lead_name"> Lead Name
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="lead_type"> Lead Type
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="contact_person"> Contact Person
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="mobile"> Mobile Number
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="email"> Email Address
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" data-field="address"> Full Address
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="status"> Status
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" checked data-field="assigned_to"> Assigned To
                </label>
                <label class="d-flex align-items-center gap-2" style="font-size:0.84rem; cursor:pointer;">
                    <input type="checkbox" data-field="notes"> Remarks/Notes
                </label>
            </div>

            <div class="mt-4">
                <label class="lms-label">Preview</label>
                <div id="sharePreview" class="lms-control"
                    style="font-family:monospace; font-size:0.78rem; background:rgba(0,0,0,0.05); border-color:var(--border); color:var(--text-primary); min-height:130px; max-height:190px; overflow:auto; white-space:pre-wrap; line-height:1.45;">
                </div>
                <textarea id="sharePreviewText" style="position:absolute; left:-99999px; top:-99999px;"></textarea>
            </div>
        </div>
        <div class="inq-modal-footer">
            <button class="btn-lms btn-lms-ghost" onclick="closeShareModal()">Cancel</button>
            <button class="btn-lms btn-lms-primary" id="btnCopyShare" onclick="copyShareText()">
                <i class="bi bi-clipboard2-check"></i> Copy to Clipboard
            </button>
        </div>
    </div>
</div>

<!-- Quick-Add Location Mini-Modal -->
<div class="inq-modal-overlay" id="quickAddLocationModal" style="z-index: 2000;">
    <div class="inq-modal" style="max-width: 350px;">
        <div class="inq-modal-top-bar"></div>
        <div class="inq-modal-header">
            <div class="inq-modal-title fw-bold" id="quickAddLocationTitle">Add</div>
            <button type="button" class="inq-modal-close" onclick="closeQuickAddModal()"><i
                    class="bi bi-x-lg"></i></button>
        </div>
        <div class="inq-modal-body">
            <label class="lms-label">Name</label>
            <input type="text" id="quickAddLocationInput" class="lms-control" placeholder="Enter name">
            <div id="quickAddLocationError" class="text-danger small mt-1" style="display:none; font-size: 0.75rem;">
            </div>
        </div>
        <div class="inq-modal-footer">
            <button type="button" class="btn-lms btn-lms-ghost btn-lms-sm"
                onclick="closeQuickAddModal()">Cancel</button>
            <button type="button" class="btn-lms btn-lms-primary btn-lms-sm" id="quickAddLocationSaveBtn">Save
                Location</button>
        </div>
    </div>
</div>

<!-- Lost Reason Modal -->
<div class="inq-modal-overlay" id="lostReasonModal" style="z-index: 2005;">
    <div class="inq-modal" style="max-width: 400px;">
        <div class="inq-modal-top-bar" style="background: var(--red-primary);"></div>
        <div class="inq-modal-header">
            <div class="inq-modal-title fw-bold"><i class="bi bi-exclamation-triangle-fill text-danger"></i> Why was
                this inquiry Lost?</div>
            <button type="button" class="inq-modal-close" onclick="closeLostModal()"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="inq-modal-body">
            <p class="text-muted small mb-3">Please provide a brief reason for tracking purposes.</p>
            <label class="lms-label">Reason / Remark <span class="required">*</span></label>
            <textarea id="lostReasonInput" class="lms-control" rows="4" placeholder="Enter reason..."></textarea>
            <div id="lostReasonError" class="text-danger small mt-1" style="display:none;">Please enter a reason</div>
        </div>
        <div class="inq-modal-footer">
            <button type="button" class="btn-lms btn-lms-ghost btn-lms-sm" onclick="closeLostModal()">Cancel</button>
            <button type="button" class="btn-lms btn-lms-primary btn-lms-sm" id="saveLostReasonBtn">Confirm
                Lost</button>
        </div>
    </div>
</div>

<script>
    // ── UI Helpers ────────────────────────────────────────────────
    const modal = document.getElementById('inqModal');
    const form = document.getElementById('inqForm');
    const currentUserId = <?= (int) ($_SESSION['user_id'] ?? 0) ?>;

    function syncCustomerLeadTypeOption(keep) {
        const sel = document.getElementById('lead_type');
        if (!sel) return;
        let opt = Array.from(sel.options).find(function (o) { return o.value === 'Customer'; });
        if (keep) {
            if (!opt) {
                opt = document.createElement('option');
                opt.value = 'Customer';
                opt.textContent = 'Customer';
                sel.appendChild(opt);
            }
        } else if (opt) {
            opt.remove();
        }
    }

    function openAdd() {
        form.reset();
        syncCustomerLeadTypeOption(false);
        document.getElementById('inq_id').value = 0;
        document.getElementById('modalTitle').textContent = 'New Inquiry';
        document.getElementById('saveBtnText').textContent = 'Save Inquiry';
        document.getElementById('inquiry_date').value = new Date().toISOString().split('T')[0];
        if (currentUserId > 0) setSelectByName('assigned_to', String(currentUserId));
        resetBasicLocation();
        toggleLeadFields();
        setLeadMode('dealer', 'select');
        setLeadMode('architect', 'select');
        setLeadMode('customer', 'select');
        syncLeadContact();

        // Reset lost reason field
        const lrField = document.getElementById('lost_reason');
        if (lrField) lrField.value = '';
        const lrWrap = document.getElementById('lost_reason_field_wrap');
        if (lrWrap) lrWrap.style.display = 'none';

        modal.classList.add('open');
    }

    function closeModal() { modal.classList.remove('open'); }
    modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });

    const btnAdd = document.getElementById('btnAddInquiry');
    if (btnAdd) btnAdd.addEventListener('click', openAdd);

    // ── Location masters (Country -> State -> City) for Direct Inquiry ───────────────
    function resetSelect(el, placeholder) {
        if (!el) return;
        el.innerHTML = '';
        const opt = document.createElement('option');
        opt.value = '';
        opt.textContent = placeholder;
        el.appendChild(opt);
    }

    function fillSelect(el, rows, placeholder) {
        resetSelect(el, placeholder);
        if (!el) return;
        rows.forEach(r => {
            const opt = document.createElement('option');
            opt.value = String(r.id);
            opt.textContent = r.name;
            el.appendChild(opt);
        });
    }

    function resetBasicLocation() {
        const st = document.getElementById('basic_state_id');
        const ct = document.getElementById('basic_city_id');
        if (st) { st.disabled = true; fillSelect(st, [], '— Select State —'); }
        if (ct) { ct.disabled = true; fillSelect(ct, [], '— Select City —'); }
    }

    function loadStates(countryId, selectedStateId) {
        const st = document.getElementById('basic_state_id');
        const ct = document.getElementById('basic_city_id');
        if (ct) { ct.disabled = true; fillSelect(ct, [], '— Select City —'); }
        if (!countryId) {
            if (st) { st.disabled = true; fillSelect(st, [], '— Select State —'); }
            return Promise.resolve();
        }
        return fetch('api/locations.php?action=states&country_id=' + encodeURIComponent(countryId))
            .then(r => r.json())
            .then(d => {
                const rows = (d && d.rows) ? d.rows : [];
                fillSelect(st, rows, '— Select State —');
                if (st) {
                    st.disabled = false;
                    if (selectedStateId) st.value = String(selectedStateId);
                }
            })
            .catch(() => {
                if (st) { st.disabled = true; fillSelect(st, [], '— Select State —'); }
            });
    }

    function loadCities(stateId, selectedCityId) {
        const ct = document.getElementById('basic_city_id');
        if (!stateId) {
            if (ct) { ct.disabled = true; fillSelect(ct, [], '— Select City —'); }
            return Promise.resolve();
        }
        return fetch('api/locations.php?action=cities&state_id=' + encodeURIComponent(stateId))
            .then(r => r.json())
            .then(d => {
                const rows = (d && d.rows) ? d.rows : [];
                fillSelect(ct, rows, '— Select City —');
                if (ct) {
                    ct.disabled = false;
                    if (selectedCityId) ct.value = String(selectedCityId);
                }
            })
            .catch(() => {
                if (ct) { ct.disabled = true; fillSelect(ct, [], '— Select City —'); }
            });
    }

    const basicCountry = document.getElementById('basic_country_id');
    if (basicCountry) basicCountry.addEventListener('change', function () {
        loadStates(this.value);
    });
    const basicState = document.getElementById('basic_state_id');
    if (basicState) basicState.addEventListener('change', function () {
        loadCities(this.value);
    });

    // ── Cascading dropdowns for new Dealer/Architect/Customer ───────────
    function loadStatesFor(prefix, countryId, selectedStateId) {
        const st = document.getElementById(prefix + '_state_id_new');
        const ct = document.getElementById(prefix + '_city_id_new');
        if (ct) { ct.disabled = true; fillSelect(ct, [], '— Select City —'); }
        if (!countryId) {
            if (st) { st.disabled = true; fillSelect(st, [], '— Select State —'); }
            return Promise.resolve();
        }
        return fetch('api/locations.php?action=states&country_id=' + encodeURIComponent(countryId))
            .then(r => r.json())
            .then(d => {
                const rows = (d && d.rows) ? d.rows : [];
                fillSelect(st, rows, '— Select State —');
                if (st) {
                    st.disabled = false;
                    if (selectedStateId) st.value = String(selectedStateId);
                }
            })
            .catch(() => {
                if (st) { st.disabled = true; fillSelect(st, [], '— Select State —'); }
            });
    }

    function loadCitiesFor(prefix, stateId, selectedCityId) {
        const ct = document.getElementById(prefix + '_city_id_new');
        if (!stateId) {
            if (ct) { ct.disabled = true; fillSelect(ct, [], '— Select City —'); }
            return Promise.resolve();
        }
        return fetch('api/locations.php?action=cities&state_id=' + encodeURIComponent(stateId))
            .then(r => r.json())
            .then(d => {
                const rows = (d && d.rows) ? d.rows : [];
                fillSelect(ct, rows, '— Select City —');
                if (ct) {
                    ct.disabled = false;
                    if (selectedCityId) ct.value = String(selectedCityId);
                }
            })
            .catch(() => {
                if (ct) { ct.disabled = true; fillSelect(ct, [], '— Select City —'); }
            });
    }

    // Event listeners for dealer country/state/city (new dealer form)
    const dealerCountry = document.getElementById('dealer_country_id_new');
    if (dealerCountry) dealerCountry.addEventListener('change', function () {
        loadStatesFor('dealer', this.value);
    });
    const dealerState = document.getElementById('dealer_state_id_new');
    if (dealerState) dealerState.addEventListener('change', function () {
        loadCitiesFor('dealer', this.value);
    });

    // Event listeners for architect country/state/city (new architect form)
    const architectCountry = document.getElementById('architect_country_id_new');
    if (architectCountry) architectCountry.addEventListener('change', function () {
        loadStatesFor('architect', this.value);
    });
    const architectState = document.getElementById('architect_state_id_new');
    if (architectState) architectState.addEventListener('change', function () {
        loadCitiesFor('architect', this.value);
    });

    // Event listeners for customer country/state/city (new customer form)
    const customerCountry = document.getElementById('customer_country_id_new');
    if (customerCountry) customerCountry.addEventListener('change', function () {
        loadStatesFor('customer', this.value);
    });
    const customerState = document.getElementById('customer_state_id_new');
    if (customerState) customerState.addEventListener('change', function () {
        loadCitiesFor('customer', this.value);
    });

    // ── Lead Mode (Select Existing / Add New) ─────────────────────
    function setLeadMode(kind, mode) {
        const sWrap = document.getElementById(kind + 'SelectWrap');
        const nWrap = document.getElementById(kind + 'NewWrap');
        if (!sWrap || !nWrap) return;

        if (mode === 'new') {
            sWrap.style.display = 'none';
            nWrap.style.display = '';
            // Clear selected id if switching to "new"
            const sel = document.getElementById(kind + '_id');
            if (sel) sel.value = '';

            const linkAdd = document.getElementById(kind + 'AddNewLink');
            const linkSel = document.getElementById(kind + 'SelectExistingLink');
            if (linkAdd) linkAdd.style.display = 'none';
            if (linkSel) linkSel.style.display = '';
        } else {
            sWrap.style.display = '';
            nWrap.style.display = 'none';
            // Clear inputs in new form
            nWrap.querySelectorAll('input').forEach(i => { i.value = ''; });

            const linkAdd = document.getElementById(kind + 'AddNewLink');
            const linkSel = document.getElementById(kind + 'SelectExistingLink');
            if (linkAdd) linkAdd.style.display = '';
            if (linkSel) linkSel.style.display = 'none';
        }

        // Manage parent container visibility
        const newContainer = document.getElementById('lead_new_details_container');
        if (newContainer) {
            const isAnyNew = isLeadNewMode('dealer') || isLeadNewMode('architect') || isLeadNewMode('customer');
            newContainer.style.display = isAnyNew ? '' : 'none';
        }

        updateAddonRequired();
        syncLeadContact(); // Re-added this line as it was removed in the provided snippet but is needed.
    }

    function getCurrentLeadKind() {
        const t = document.getElementById('lead_type') ? document.getElementById('lead_type').value : '';
        if (t === 'Dealer') return 'dealer';
        if (t === 'Architect') return 'architect';
        if (t === 'Customer') return 'customer';
        return '';
    }

    function isLeadSelectMode(kind) {
        const sw = document.getElementById(kind + 'SelectWrap');
        return sw && sw.style.display !== 'none';
    }
    function isLeadNewMode(kind) {
        const nw = document.getElementById(kind + 'NewWrap');
        return nw && nw.style.display !== 'none';
    }

    function updateAddonRequired() {
        const type = document.getElementById('lead_type').value;
        const dn = document.getElementById('dealer_name_new');
        const an = document.getElementById('architect_name_new');
        const cn = document.getElementById('customer_name_new');

        if (dn) dn.required = (type === 'Dealer' && isLeadNewMode('dealer'));
        if (an) an.required = ((type === 'Architect' || type === 'Other') && isLeadNewMode('architect'));

        // Also make architect contact number required in 'new' mode
        const ap = document.getElementById('architect_phone_new');
        if (ap) ap.required = ((type === 'Architect' || type === 'Other') && isLeadNewMode('architect'));
        if (cn) cn.required = (type === 'Customer' && isLeadNewMode('customer'));

        // Existing dropdowns
        const archSel = document.getElementById('architect_id');
        if (archSel) archSel.required = ((type === 'Architect' || type === 'Other') && isLeadSelectMode('architect'));

        const dealSel = document.getElementById('dealer_id');
        if (dealSel) dealSel.required = (type === 'Dealer' && isLeadSelectMode('dealer'));

        const custSel = document.getElementById('customer_id');
        if (custSel) custSel.required = (type === 'Customer' && isLeadSelectMode('customer'));
    }

    // Show a single, full-width "Contact Person" field (spans both columns).
    function syncLeadContact() {
        const row = document.getElementById('leadContactRow');
        const out = document.getElementById('lead_contact_person');
        if (!row || !out) return;

        const kind = getCurrentLeadKind();
        if (!kind || !isLeadSelectMode(kind)) {
            out.value = '';
            row.style.display = 'none';
            return;
        }

        const sel = document.getElementById(kind + '_id');
        if (!sel || !sel.value) {
            out.value = '';
            row.style.display = 'none';
            return;
        }

        const opt = sel.options[sel.selectedIndex];
        const contact = (opt && opt.getAttribute) ? (opt.getAttribute('data-contact-person') || '') : '';
        const name = (opt && opt.getAttribute) ? (opt.getAttribute('data-lead-name') || '') : '';
        const phone = (opt && opt.getAttribute) ? (opt.getAttribute('data-phone') || '') : '';

        out.value = contact;
        row.style.display = 'none'; // User request: Hide it for these types
    }

    // Sync helpers for 'Other' type and Client Info
    function syncClientName(v) {
        const clientNm = document.getElementById('client_name');
        if (clientNm) clientNm.value = v;
    }
    function syncClientMobile(v) {
        const clientMb = document.getElementById('client_mobile');
        if (clientMb) clientMb.value = v;
    }
    function syncOtherName(v) {
        const basicNm = document.getElementById('basic_customer_name');
        if (basicNm) basicNm.value = v;
    }
    function syncOtherMobile(v) {
        const basicMb = document.getElementById('basic_mobile');
        if (basicMb) basicMb.value = v;
    }

    // Show address of selected lead (dealer/architect/customer)
    function showLeadAddress(kind) {
        const sel = document.getElementById(kind + '_id');
        const disp = document.getElementById(kind + '_address_display');
        if (!sel || !disp) return;

        if (!sel.value) {
            disp.style.display = 'none';
            disp.innerHTML = '';
            return;
        }

        const opt = sel.options[sel.selectedIndex];
        if (!opt) {
            disp.style.display = 'none';
            return;
        }

        const address = (opt.getAttribute && opt.getAttribute('data-address')) || '';
        const city = (opt.getAttribute && opt.getAttribute('data-city')) || '';
        const state = (opt.getAttribute && opt.getAttribute('data-state')) || '';
        const country = (opt.getAttribute && opt.getAttribute('data-country')) || '';
        const pincode = (opt.getAttribute && opt.getAttribute('data-pincode')) || '';

        // Build address display
        let addrHtml = '<div class="addr-label">Address</div>';
        let addrLine = [];
        if (address) addrLine.push(address);
        if (city) addrLine.push(city);
        if (state) addrLine.push(state);
        if (country) addrLine.push(country);
        if (pincode) addrLine.push('PIN: ' + pincode);

        if (addrLine.length > 0) {
            addrHtml += '<div class="addr-line">' + addrLine.join(', ') + '</div>';
        } else {
            addrHtml += '<div class="addr-line" style="color:var(--text-muted);">No address available</div>';
        }

        disp.innerHTML = addrHtml;
        disp.style.display = '';
    }

    // ── Toggle Lead Fields ────────────────────────────────────────
    function toggleLeadFields() {
        const type = document.getElementById('lead_type').value;
        const basic = document.getElementById('field_basic');
        if (basic) basic.style.display = type === 'Other' ? '' : 'none';

        // Header Grid (Select existing) handling
        const addonWrap = document.getElementById('lead_addon_container');
        const fDealer = document.getElementById('field_dealer');
        const fArchitect = document.getElementById('field_architect');
        const fCustomerHdr = document.getElementById('field_customer_hdr');

        if (type === 'Dealer') {
            addonWrap.style.display = '';
            if (fDealer) fDealer.style.display = '';
            if (fArchitect) fArchitect.style.display = 'none';
            if (fCustomerHdr) fCustomerHdr.style.display = 'none';
        } else if (type === 'Architect' || type === 'Other') {
            addonWrap.style.display = '';
            if (fDealer) fDealer.style.display = 'none';
            if (fArchitect) fArchitect.style.display = '';
            if (fCustomerHdr) fCustomerHdr.style.display = 'none';
        } else if (type === 'Customer') {
            addonWrap.style.display = '';
            if (fDealer) fDealer.style.display = 'none';
            if (fArchitect) fArchitect.style.display = 'none';
            if (fCustomerHdr) fCustomerHdr.style.display = '';
        } else {
            addonWrap.style.display = 'none';
        }

        updateAddonRequired();

        // Basic fields required only for "Other" - now using Client Name/Mobile
        const nm = document.getElementById('client_name');
        const mb = document.getElementById('client_mobile');
        if (nm) { nm.required = true; } // Always required as they are primary lead info now
        if (mb) { mb.required = true; }

        // Prevent filling other fields until Lead Type is selected.
        const saveBtn = document.getElementById('btnSaveInq');
        if (saveBtn) saveBtn.disabled = (type === '');

        // Reset to "select" view when switching lead type for less confusion.
        if (type !== 'Dealer') {
            setLeadMode('dealer', 'select');
            const dAddr = document.getElementById('dealer_address_display');
            if (dAddr) { dAddr.style.display = 'none'; dAddr.innerHTML = ''; }
        }
        // Architect stays for both Architect and Other
        if (type !== 'Architect' && type !== 'Other') {
            setLeadMode('architect', 'select');
            const aAddr = document.getElementById('architect_address_display');
            if (aAddr) { aAddr.style.display = 'none'; aAddr.innerHTML = ''; }
        }
        if (type !== 'Customer') {
            setLeadMode('customer', 'select');
            const cAddr = document.getElementById('customer_address_display');
            if (cAddr) { cAddr.style.display = 'none'; cAddr.innerHTML = ''; }
        }

        // Refresh overall container visibility
        const newContainer = document.getElementById('lead_new_details_container');
        if (newContainer) {
            const isAnyNew = isLeadNewMode('dealer') || isLeadNewMode('architect') || isLeadNewMode('customer');
            newContainer.style.display = isAnyNew ? '' : 'none';
        }

        syncLeadContact();
    }
    toggleLeadFields();

    // Block interaction with other fields until Lead Type is selected.
    (function setupLeadTypeGuard() {
        const leadTypeEl = document.getElementById('lead_type');
        if (!form || !leadTypeEl) return;
        let lastToastAt = 0;
        function guard(e) {
            if (leadTypeEl.value) return;
            const t = e && e.target ? e.target : null;
            if (!t) return;
            if (t === leadTypeEl || t.id === 'lead_type') return;
            const tag = (t.tagName || '').toUpperCase();
            if (tag !== 'INPUT' && tag !== 'SELECT' && tag !== 'TEXTAREA') return;
            const now = Date.now();
            if (now - lastToastAt > 900) {
                showToast('Please select Lead Type first', 'err');
                lastToastAt = now;
            }
            try { t.blur(); } catch (e2) { }
            e.preventDefault();
            e.stopPropagation();
        }
        form.addEventListener('focusin', guard, true);
        form.addEventListener('mousedown', guard, true);
    })();

    // Sync contact-person and address display when changing the selected lead.
    ['dealer', 'architect', 'customer'].forEach(function (k) {
        const sel = document.getElementById(k + '_id');
        if (sel) sel.addEventListener('change', function () { syncLeadContact(); showLeadAddress(k); });
    });

    // ── Edit ──────────────────────────────────────────────────────
    function openEdit(id) {
        const fd = new FormData();
        fd.append('ajax_action', 'get_inquiry');
        fd.append('id', id);
        fetch('', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (!d) return;
                form.reset();
                document.getElementById('inq_id').value = d.id;
                syncCustomerLeadTypeOption(d.lead_type === 'Customer');
                document.getElementById('lead_type').value = d.lead_type || 'Other';
                document.getElementById('inquiry_date').value = d.inquiry_date || '';
                // Basic fields (used for "Other")
                if (document.getElementById('basic_customer_name')) document.getElementById('basic_customer_name').value = d.basic_customer_name || '';
                if (document.getElementById('basic_contact_person')) document.getElementById('basic_contact_person').value = d.basic_contact_person || '';
                if (document.getElementById('client_name')) document.getElementById('client_name').value = d.client_name || d.basic_customer_name || '';
                if (document.getElementById('client_mobile_no')) document.getElementById('client_mobile_no').value = d.client_mobile_no || d.client_mobile || d.basic_mobile || '';
                if (document.getElementById('client_contact_person')) document.getElementById('client_contact_person').value = d.client_contact_person || '';
                if (document.getElementById('client_contact_person_mobile_no')) document.getElementById('client_contact_person_mobile_no').value = d.client_contact_person_mobile_no || d.client_contact_number || '';
                if (document.getElementById('basic_alt_mobile')) document.getElementById('basic_alt_mobile').value = d.basic_alt_mobile || '';
                if (document.getElementById('basic_email')) document.getElementById('basic_email').value = d.basic_email || '';
                if (document.getElementById('basic_address')) document.getElementById('basic_address').value = d.basic_address || '';
                if (document.getElementById('basic_pincode')) document.getElementById('basic_pincode').value = d.basic_pincode || '';
                const bc = document.getElementById('basic_country_id');
                if (bc) bc.value = d.basic_country_id || '';
                resetBasicLocation();
                if (d.basic_country_id) {
                    loadStates(d.basic_country_id, d.basic_state_id)
                        .then(() => loadCities(d.basic_state_id, d.basic_city_id));
                }
                document.getElementById('budget').value = d.budget || '';
                document.getElementById('notes').value = d.notes || '';
                document.getElementById('status').value = d.status || 'New';

                const lrField = document.getElementById('lost_reason');
                const lrWrap = document.getElementById('lost_reason_field_wrap');
                if (lrField) lrField.value = d.lost_reason || '';
                if (lrWrap) lrWrap.style.display = (d.status === 'Lost') ? 'block' : 'none';
                // set selects
                setSelectVal('dealer_id', d.dealer_id);
                setSelectVal('architect_id', d.architect_id);
                setSelectVal('customer_id', d.customer_id);
                setSelectVal('site_type_id', d.site_type_id);
                setSelectByName('source_id', d.source_id);
                setSelectByName('assigned_to', d.assigned_to);
                toggleLeadFields();
                // Editing uses existing master links by default
                setLeadMode('dealer', 'select');
                setLeadMode('architect', 'select');
                setLeadMode('customer', 'select');
                syncLeadContact();
                // Show address for selected lead
                if (d.lead_type === 'Dealer' && d.dealer_id) showLeadAddress('dealer');
                if (d.lead_type === 'Architect' && d.architect_id) showLeadAddress('architect');
                if (d.lead_type === 'Customer' && d.customer_id) showLeadAddress('customer');
                // Fallback: use joined contact when option attribute is empty.
                const leadContactInput = document.getElementById('lead_contact_person');
                const leadContactRow = document.getElementById('leadContactRow');
                if (leadContactInput && leadContactRow && !leadContactInput.value) {
                    let fallbackContact = '';
                    // First prefer inquiry-level snapshot if available.
                    if (d.basic_contact_person) fallbackContact = d.basic_contact_person || '';
                    if (!fallbackContact && d.lead_type === 'Dealer') fallbackContact = d.dealer_contact_person || '';
                    if (!fallbackContact && d.lead_type === 'Architect') fallbackContact = d.architect_contact_person || '';
                    if (!fallbackContact && d.lead_type === 'Customer') fallbackContact = d.customer_contact_person || '';
                    if (fallbackContact) {
                        leadContactInput.value = fallbackContact;
                        leadContactRow.style.display = 'none'; // User request: Hide it
                    }
                }
                document.getElementById('modalTitle').textContent = 'Edit Inquiry';
                document.getElementById('saveBtnText').textContent = 'Update Inquiry';
                modal.classList.add('open');
            });
    }

    function setSelectVal(id, val) {
        const el = document.getElementById(id);
        if (el && val !== null && val !== undefined && String(val) !== '') el.value = String(val);
    }
    function setSelectByName(name, val) {
        const el = form.elements[name];
        if (el) el.value = (val !== null && val !== undefined) ? String(val) : '';
    }

    // ── Save ──────────────────────────────────────────────────────
    function saveInquiry() {
        const btn = document.getElementById('btnSaveInq');
        btn.disabled = true;
        const type = document.getElementById('lead_type') ? document.getElementById('lead_type').value : '';
        if (!type) { btn.disabled = false; showToast('Lead Type is required', 'err'); return; }
        const src = document.getElementById('source_id') ? document.getElementById('source_id').value : '';
        if (!src) { btn.disabled = false; showToast('Inquiry Source is required', 'err'); return; }

        const nm = document.getElementById('client_name') ? document.getElementById('client_name').value.trim() : '';
        const mb = document.getElementById('client_mobile_no') ? document.getElementById('client_mobile_no').value.trim() : '';
        if (!nm) { btn.disabled = false; showToast('Client Name is required', 'err'); return; }
        if (!mb) { btn.disabled = false; showToast('Client Mobile Number is required', 'err'); return; }

        const fd = new FormData(form);
        fd.append('ajax_action', 'save_inquiry');
        fetch('', { method: 'POST', body: fd })
            .then(async (r) => {
                const raw = await r.text();
                let data = null;
                try {
                    data = JSON.parse(raw);
                } catch (e) {
                    throw new Error(raw ? raw.slice(0, 220) : 'Request failed');
                }
                if (!r.ok) throw new Error(data.msg || ('HTTP ' + r.status));
                return data;
            })
            .then(d => {
                btn.disabled = false;
                showToast(d.msg, d.ok ? 'ok' : 'err');
                if (d.ok) {
                    closeModal();
                    // Clear lost reason field after successful save
                    const lr = document.getElementById('lost_reason');
                    if (lr) lr.value = '';
                    const lrWrap = document.getElementById('lost_reason_field_wrap');
                    if (lrWrap) lrWrap.style.display = 'none';

                    setTimeout(() => location.reload(), 900);
                }
            })
            .catch((err) => {
                btn.disabled = false;
                const msg = (err && err.message) ? String(err.message).trim() : 'Request failed';
                showToast(msg || 'Request failed', 'err');
            });
    }


    // ── Status Change (Dynamic) ──────────────────────────────────
    const statusStylesMap = <?= $statusStylesJson ?>;
    const kanbanCanEdit = <?= $canEdit ? 'true' : 'false' ?>;

    function updateInquiryStatus(id, status, reason = null) {
        const fd = new FormData();
        fd.append('ajax_action', 'change_status');
        fd.append('id', id);
        fd.append('status', status);
        if (reason) fd.append('lost_reason', reason);
        return fetch('', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (!d || !d.ok) throw new Error((d && d.msg) ? d.msg : 'Failed');
                return d;
            });
    }

    let lostInqId = null;
    let lostStatusCallback = null;
    const lostModal = document.getElementById('lostReasonModal');

    function openLostModal(id, callback) {
        lostInqId = id;
        lostStatusCallback = callback;
        document.getElementById('lostReasonInput').value = '';
        document.getElementById('lostReasonError').style.display = 'none';
        lostModal.classList.add('open');
    }
    function closeLostModal() {
        lostModal.classList.remove('open');
        // If we're on the inquiries grid, we might want to reset the select value if cancelled.
        // For now we'll just allow the UI to stay as is or let user refresh.
    }
    document.getElementById('saveLostReasonBtn').addEventListener('click', function () {
        const r = document.getElementById('lostReasonInput').value.trim();
        if (!r) {
            document.getElementById('lostReasonError').style.display = 'block';
            return;
        }
        if (lostStatusCallback) lostStatusCallback(r);
        closeLostModal();
    });

    function changeStatusDyn(id, sel) {
        const status = sel.value;
        const style = statusStylesMap[status];
        if (style) {
            sel.style.background = `linear-gradient(135deg,${style[0]},${style[1]})`;
            sel.style.color = style[2];
        }

        if (status === 'Lost') {
            openLostModal(id, (reason) => {
                updateInquiryStatus(id, status, reason)
                    .then(() => {
                        showToast('Status updated to Lost', 'ok');
                        setTimeout(() => location.reload(), 500);
                    })
                    .catch(() => showToast('Failed to update', 'err'));
            });
            return;
        }

        updateInquiryStatus(id, status)
            .then(() => {
                showToast('Status updated', 'ok');
                setTimeout(() => location.reload(), 500);
            })
            .catch(() => showToast('Failed', 'err'));
    }

    // Ensure the main form handles Lost status reason field
    document.getElementById('status').addEventListener('change', function () {
        const wrap = document.getElementById('lost_reason_field_wrap');
        if (wrap) wrap.style.display = this.value === 'Lost' ? 'block' : 'none';
    });

    function toggleFilterDrawer() {
        const d = document.getElementById('filterDrawer');
        if (d.style.display === 'none') {
            d.style.display = 'block';
        } else {
            d.style.display = 'none';
        }
    }

    // ── Filter helpers ────────────────────────────────────────────
    function filterType(val) {
        const u = new URL(window.location);
        val ? u.searchParams.set('type', val) : u.searchParams.delete('type');
        window.location = u.toString();
    }

    // ── Conversion Redirect Logic ──────────────────────────────────
    let lastInqIdToConvert = null;

    function doConvertRedirect(type, id) {
        const targetId = id || lastInqIdToConvert;
        if (!targetId) return;
        window.location.href = `<?= BASE_URL ?>pages/${type}.php?convert_inq=${targetId}`;
    }

    function deleteInq(id, no) {
        lmsConfirm({
            title: 'Delete Inquiry',
            message: `Are you sure you want to delete inquiry #${no}?`,
            okText: 'Delete',
            cancelText: 'Keep it'
        }).then(ok => {
            if (!ok) return;
            const fd = new FormData();
            fd.append('ajax_action', 'delete_inquiry');
            fd.append('id', id);
            fetch('', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    showToast(d.msg, d.ok ? 'ok' : 'err');
                    if (d.ok) {
                        const row = document.getElementById('row-' + id);
                        if (row) row.remove();
                        const k = document.getElementById('kanban-' + id);
                        if (k) k.remove();
                        // If table/kanban view isn't easily synced, reload. For now reload.
                        setTimeout(() => location.reload(), 800);
                    }
                });
        });
    }

    // ── Bulk Actions Logic ────────────────────────────────────────
    const bulkBar = document.getElementById('bulkBar');
    const selectedCountEl = document.getElementById('selectedCount');
    const bulkAssignModal = document.getElementById('bulkAssignModal');

    function toggleAllInq(checked) {
        document.querySelectorAll('.inq-check').forEach(cb => {
            cb.checked = checked;
        });
        checkSelection();
    }

    function checkSelection() {
        const checked = document.querySelectorAll('.inq-check:checked');
        const count = checked.length;
        selectedCountEl.textContent = count;

        if (count > 0) {
            bulkBar.classList.add('active');
        } else {
            bulkBar.classList.remove('active');
            const checkAll = document.getElementById('checkAllInq');
            if (checkAll) checkAll.checked = false;
        }
    }

    function clearSelection() {
        document.querySelectorAll('.inq-check').forEach(cb => cb.checked = false);
        const checkAll = document.getElementById('checkAllInq');
        if (checkAll) checkAll.checked = false;
        checkSelection();
    }

    function openBulkAssign() {
        bulkAssignModal.classList.add('open');
    }

    function closeBulkModal() {
        bulkAssignModal.classList.remove('open');
    }

    function doBulkAssign() {
        const empId = document.getElementById('bulk_employee_id').value;
        if (!empId) {
            showToast('Please select an employee', 'err');
            return;
        }

        const checked = document.querySelectorAll('.inq-check:checked');
        const ids = Array.from(checked).map(cb => cb.value);

        const fd = new FormData();
        fd.append('ajax_action', 'bulk_assign');
        fd.append('employee_id', empId);
        ids.forEach(id => fd.append('ids[]', id));

        fetch('', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                showToast(d.msg, d.ok ? 'ok' : 'err');
                if (d.ok) {
                    closeBulkModal();
                    clearSelection();
                    setTimeout(() => location.reload(), 1000);
                }
            });
    }

    function switchView(mode) {
        const u = new URL(window.location);
        if (mode === 'grid') u.searchParams.delete('view');
        else u.searchParams.set('view', mode);
        window.location = u.toString();
    }

    // On small screens, force card view to avoid horizontal scrolling on the grid table.
    (function enforceMobileView() {
        if (!window.matchMedia || !window.matchMedia('(max-width: 768px)').matches) return;
        const u = new URL(window.location);
        const view = u.searchParams.get('view') || 'grid';
        if (view === 'grid') {
            u.searchParams.set('view', 'card');
            window.location.replace(u.toString());
        }
    })();

    function updateKanbanCounts() {
        document.querySelectorAll('.inq-kanban-col').forEach(col => {
            const countEl = col.querySelector('.inq-kanban-count');
            const list = col.querySelector('.inq-kanban-list');
            if (!countEl || !list) return;
            const n = list.querySelectorAll('.inq-k-card').length;
            countEl.textContent = String(n);
        });
    }

    function initKanbanDnD() {
        const board = document.querySelector('.inq-kanban-board');
        if (!board || !kanbanCanEdit) return;

        let dragCard = null;
        let sourceList = null;
        let sourceStatus = '';

        const lists = board.querySelectorAll('.inq-kanban-list[data-status]');
        const cards = board.querySelectorAll('.inq-k-card[draggable="true"]');

        cards.forEach(card => {
            card.addEventListener('dragstart', function (e) {
                dragCard = this;
                sourceList = this.parentElement;
                sourceStatus = this.getAttribute('data-status') || '';
                this.classList.add('dragging');
                if (e.dataTransfer) {
                    e.dataTransfer.effectAllowed = 'move';
                    e.dataTransfer.setData('text/plain', this.getAttribute('data-id') || '');
                }
            });

            card.addEventListener('dragend', function () {
                this.classList.remove('dragging');
                lists.forEach(l => l.classList.remove('drop-hover'));
                dragCard = null;
                sourceList = null;
                sourceStatus = '';
            });
        });

        lists.forEach(list => {
            list.addEventListener('dragover', function (e) {
                e.preventDefault();
                this.classList.add('drop-hover');
                if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
            });

            list.addEventListener('dragleave', function (e) {
                if (!this.contains(e.relatedTarget)) this.classList.remove('drop-hover');
            });

            list.addEventListener('drop', function (e) {
                e.preventDefault();
                this.classList.remove('drop-hover');
                if (!dragCard) return;

                const targetStatus = this.getAttribute('data-status') || '';
                const id = Number(dragCard.getAttribute('data-id') || 0);
                if (!targetStatus || !id) return;
                if (targetStatus === sourceStatus) return;

                const prevList = sourceList;
                this.appendChild(dragCard);
                dragCard.setAttribute('data-status', targetStatus);
                updateKanbanCounts();

                updateInquiryStatus(id, targetStatus)
                    .then(() => {
                        showToast('Status updated', 'ok');
                        setTimeout(() => location.reload(), 500);
                    })
                    .catch(() => {
                        if (prevList) prevList.appendChild(dragCard);
                        dragCard.setAttribute('data-status', sourceStatus);
                        updateKanbanCounts();
                        showToast('Failed', 'err');
                    });
            });
        });
    }

    let searchTimer;
    document.getElementById('searchInput').addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => document.getElementById('searchForm').submit(), 450);
    });

    initKanbanDnD();

    // ── Share Logic ──────────────────────────────────────────────
    const shareModal = document.getElementById('shareInqModal');
    let currentShareData = null;

    async function openShareInq(id) {
        const fd = new FormData();
        fd.append('ajax_action', 'get_inquiry');
        fd.append('id', id);

        try {
            const r = await fetch('', { method: 'POST', body: fd });
            const d = await r.json();
            currentShareData = d;

            // Modal is opened
            shareModal.classList.add('open');
            updateSharePreview();

            // Attach listeners to checkboxes
            const checks = document.querySelectorAll('#shareChoices input');
            checks.forEach(c => {
                c.onchange = updateSharePreview;
            });

        } catch (e) {
            showToast('Failed to fetch details', 'err');
        }
    }

    function firstFilled() {
        for (let i = 0; i < arguments.length; i++) {
            const v = arguments[i];
            if (v === null || v === undefined) continue;
            const s = String(v).trim();
            if (s !== '') return s;
        }
        return '';
    }

    function normalizeCoord(v) {
        if (v === null || v === undefined) return '';
        const s = String(v).trim();
        if (!s) return '';
        const n = Number(s);
        return Number.isFinite(n) ? String(n) : '';
    }

    function getShareMapLink(d, addr) {
        if (addr && String(addr).trim() !== '') {
            return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(String(addr).trim())}`;
        }

        let leadLat = '';
        let leadLng = '';
        if (d.lead_type === 'Dealer') {
            leadLat = firstFilled(d.dealer_latitude, d.dealer_lat);
            leadLng = firstFilled(d.dealer_longitude, d.dealer_lng, d.dealer_lon);
        } else if (d.lead_type === 'Architect') {
            leadLat = firstFilled(d.architect_latitude, d.architect_lat);
            leadLng = firstFilled(d.architect_longitude, d.architect_lng, d.architect_lon);
        } else if (d.lead_type === 'Customer') {
            leadLat = firstFilled(d.customer_latitude, d.customer_lat);
            leadLng = firstFilled(d.customer_longitude, d.customer_lng, d.customer_lon);
        }

        const lat = normalizeCoord(firstFilled(leadLat, d.basic_latitude, d.basic_lat, d.latitude, d.lat));
        const lng = normalizeCoord(firstFilled(leadLng, d.basic_longitude, d.basic_lng, d.basic_lon, d.longitude, d.lng, d.lon));
        if (lat && lng) {
            return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(lat + ',' + lng)}`;
        }
        return '';
    }

    function escapeHtml(s) {
        return String(s ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }
    function updateSharePreview() {
        if (!currentShareData) return;
        const d = currentShareData;
        const checks = document.querySelectorAll('#shareChoices input:checked');
        let text = `📋 *Inquiry Details* \n`;
        text += `──────────────────\n`;
        let html = `${escapeHtml('📋 *Inquiry Details*')}\n${escapeHtml('──────────────────')}\n`;

        checks.forEach(c => {
            const field = c.getAttribute('data-field');
            if (field === 'inquiry_no') {
                const line = `🔖 *Inq No:* ${d.inquiry_no}`;
                text += `${line}\n`;
                html += `${escapeHtml(line)}\n`;
            }
            if (field === 'lead_name') {
                let name = 'Direct';
                if (d.lead_type === 'Dealer') name = d.dealer_name;
                else if (d.lead_type === 'Architect') name = d.architect_name;
                else if (d.lead_type === 'Customer') name = d.customer_name;
                else name = d.basic_customer_name || 'Direct';
                const line = `👤 *Lead:* ${name}`;
                text += `${line}\n`;
                html += `${escapeHtml(line)}\n`;
            }
            if (field === 'lead_type') {
                const line = `🏢 *Type:* ${d.lead_type || 'Direct'}`;
                text += `${line}\n`;
                html += `${escapeHtml(line)}\n`;
            }
            if (field === 'contact_person') {
                let cp = d.basic_contact_person;
                if (!cp) {
                    if (d.lead_type === 'Dealer') cp = d.dealer_contact_person;
                    else if (d.lead_type === 'Architect') cp = d.architect_contact_person;
                    else if (d.lead_type === 'Customer') cp = d.customer_contact_person;
                }
                if (cp) {
                    const line = `📞 *Contact:* ${cp}`;
                    text += `${line}\n`;
                    html += `${escapeHtml(line)}\n`;
                }
            }
            if (field === 'mobile') {
                let p = d.basic_mobile;
                if (!p) {
                    if (d.lead_type === 'Dealer') p = d.dealer_phone;
                    else if (d.lead_type === 'Architect') p = d.architect_phone;
                    else if (d.lead_type === 'Customer') p = d.customer_phone;
                }
                if (p) {
                    const line = `📱 *Phone:* ${p}`;
                    text += `${line}\n`;
                    html += `${escapeHtml(line)}\n`;
                }
            }
            if (field === 'email') {
                let e = d.basic_email;
                if (!e) {
                    if (d.lead_type === 'Dealer') e = d.dealer_email;
                    else if (d.lead_type === 'Architect') e = d.architect_email;
                    else if (d.lead_type === 'Customer') e = d.customer_email;
                }
                if (e) {
                    const line = `📧 *Email:* ${e}`;
                    text += `${line}\n`;
                    html += `${escapeHtml(line)}\n`;
                }
            }
            if (field === 'address') {
                let addr = d.basic_address;
                if (!addr) {
                    if (d.lead_type === 'Dealer') addr = d.dealer_address;
                    else if (d.lead_type === 'Architect') addr = d.architect_address;
                    else if (d.lead_type === 'Customer') addr = d.customer_address;
                }
                if (addr) {
                    const mapLink = getShareMapLink(d, addr);
                    const line = `📍 *Addr:* ${addr}`;
                    text += `${line}\n`;
                    if (mapLink) text += `Map: ${mapLink}\n`;
                    if (mapLink) {
                        html += `📍 <strong>Addr:</strong> <a href="${escapeHtml(mapLink)}" target="_blank" rel="noopener noreferrer" style="text-decoration:underline;">${escapeHtml(addr)}</a>\n`;
                    } else {
                        html += `${escapeHtml(line)}\n`;
                    }
                }
            }
            if (field === 'status') {
                const line = `🚥 *Status:* ${d.status}`;
                text += `${line}\n`;
                html += `${escapeHtml(line)}\n`;
            }
            if (field === 'assigned_to') {
                if (d.assigned_name) {
                    const line = `👷 *Assigned:* ${d.assigned_name}`;
                    text += `${line}\n`;
                    html += `${escapeHtml(line)}\n`;
                }
            }
            if (field === 'notes' && d.notes) {
                const line = `📝 *Notes:* ${d.notes}`;
                text += `${line}\n`;
                html += `${escapeHtml(line)}\n`;
            }
        });

        text += `──────────────────`;
        html += `${escapeHtml('──────────────────')}`;
        document.getElementById('sharePreview').innerHTML = html;
        document.getElementById('sharePreviewText').value = text;
    }

    function closeShareModal() {
        shareModal.classList.remove('open');
        currentShareData = null;
    }

    function copyShareText() {
        const txt = document.getElementById('sharePreviewText');
        const htmlEl = document.getElementById('sharePreview');
        if (!txt.value.trim()) {
            showToast('Nothing to copy', 'err');
            return;
        }

        // Copy rich text (with clickable address link) + plain text fallback.
        if (navigator.clipboard && navigator.clipboard.write && window.ClipboardItem && htmlEl) {
            const html = `<div style="white-space:pre-wrap; font-family:monospace; font-size:12px;">${htmlEl.innerHTML.replace(/\n/g, '<br>')}</div>`;
            const item = new ClipboardItem({
                'text/plain': new Blob([txt.value], { type: 'text/plain' }),
                'text/html': new Blob([html], { type: 'text/html' })
            });
            navigator.clipboard.write([item]).then(() => {
                handleCopySuccess();
            }).catch(() => {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(txt.value).then(handleCopySuccess).catch(() => fallbackCopyText(txt));
                } else {
                    fallbackCopyText(txt);
                }
            });
            return;
        }

        // Copy using plain text clipboard API, else execCommand fallback.
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(txt.value).then(() => {
                handleCopySuccess();
            }).catch(() => {
                fallbackCopyText(txt);
            });
            return;
        }
        fallbackCopyText(txt);
    }

    function fallbackCopyText(textArea) {
        textArea.select();
        try {
            document.execCommand('copy');
            handleCopySuccess();
        } catch (err) {
            showToast('Failed to copy', 'err');
        }
    }

    function handleCopySuccess() {
        const btn = document.getElementById('btnCopyShare');
        const oldHtml = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check-all"></i> Copied!';
        btn.classList.add('btn-success');

        showToast('Details copied to clipboard', 'ok');

        setTimeout(() => {
            btn.innerHTML = oldHtml;
            btn.classList.remove('btn-success');
        }, 2000);
    }

    // ── Toast ─────────────────────────────────────────────────────
    function showToast(msg, type = 'ok') {
        const wrap = document.getElementById('toastWrap');
        const t = document.createElement('div');
        t.className = `toast-msg ${type}`;
        t.innerHTML = `<i class="bi bi-${type === 'ok' ? 'check-circle-fill text-success' : 'exclamation-circle-fill text-danger'}"></i> ${msg}`;
        wrap.appendChild(t);
        setTimeout(() => { t.style.opacity = '0'; t.style.transition = 'opacity 0.4s'; setTimeout(() => t.remove(), 400); }, 3000);
    }

    // ── Quick-Add Location JS ──────────────────────────────────────
    const qlModal = document.getElementById('quickAddLocationModal');
    let qlType = '', qlStateId = null, qlCountryId = null;
    let qlCountrySel = null, qlStateSel = null, qlCitySel = null;

    function openQuickAddLocation(type, stateId, countryId, countrySelId, stateSelId, citySelId) {
        qlType = type;
        qlStateId = stateId || null;
        qlCountryId = countryId || null;
        qlCountrySel = countrySelId ? document.getElementById(countrySelId) : null;
        qlStateSel = stateSelId ? document.getElementById(stateSelId) : null;
        qlCitySel = citySelId ? document.getElementById(citySelId) : null;

        const titles = { country: 'Add New Country', state: 'Add New State', city: 'Add New City' };
        document.getElementById('quickAddLocationTitle').innerText = titles[type] || 'Add';

        const inp = document.getElementById('quickAddLocationInput');
        inp.value = '';
        inp.placeholder = type === 'country' ? 'Country name' : type === 'state' ? 'State name' : 'City name';
        document.getElementById('quickAddLocationError').style.display = 'none';

        qlModal.classList.add('open');
        setTimeout(() => inp.focus(), 200);
    }

    function closeQuickAddModal() {
        qlModal.classList.remove('open');
    }

    document.getElementById('quickAddLocationSaveBtn').addEventListener('click', function () {
        const inp = document.getElementById('quickAddLocationInput');
        const err = document.getElementById('quickAddLocationError');
        const name = inp.value.trim();

        if (!name) {
            err.textContent = 'Name is required';
            err.style.display = 'block';
            return;
        }

        const body = new FormData();
        body.append('action', 'add_' + qlType);
        if (qlType === 'country') body.append('country_name', name);
        if (qlType === 'state') {
            if (!qlCountryId) { err.textContent = 'Select Country first'; err.style.display = 'block'; return; }
            body.append('state_name', name);
            body.append('country_id', qlCountryId);
        }
        if (qlType === 'city') {
            if (!qlStateId) { err.textContent = 'Select State first'; err.style.display = 'block'; return; }
            body.append('city_name', name);
            body.append('state_id', qlStateId);
        }

        fetch('api/locations.php', { method: 'POST', body: body })
            .then(r => r.json())
            .then(d => {
                if (!d.ok) {
                    err.textContent = d.msg || 'Save failed';
                    err.style.display = 'block';
                    return;
                }
                closeQuickAddModal();
                const opt = document.createElement('option');
                opt.value = String(d.id);
                opt.textContent = name;

                if (qlType === 'country' && qlCountrySel) {
                    qlCountrySel.appendChild(opt);
                    qlCountrySel.value = String(d.id);
                    qlCountrySel.dispatchEvent(new Event('change'));
                } else if (qlType === 'state' && qlStateSel) {
                    qlStateSel.disabled = false;
                    qlStateSel.appendChild(opt);
                    qlStateSel.value = String(d.id);
                    qlStateSel.dispatchEvent(new Event('change'));
                } else if (qlType === 'city' && qlCitySel) {
                    qlCitySel.disabled = false;
                    qlCitySel.appendChild(opt);
                    qlCitySel.value = String(d.id);
                }
                showToast(`${qlType.charAt(0).toUpperCase() + qlType.slice(1)} added successfully`, 'ok');
            })
            .catch(e => {
                err.textContent = 'Network error';
                err.style.display = 'block';
            });
    });

    document.getElementById('quickAddLocationInput').addEventListener('keydown', e => {
        if (e.key === 'Enter') {
            e.preventDefault();
            document.getElementById('quickAddLocationSaveBtn').click();
        }
    });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>