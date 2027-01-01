<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE)
    session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Dashboard';
$activeNav = 'dashboard';

requireAuth();
ensureRawMaterialPlanners($pdo);
if (!empty($_SESSION['user_id'])) {
    $ru = $pdo->prepare("SELECT u.role_id, r.role_slug, r.role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
    $ru->execute([(int) $_SESSION['user_id']]);
    $roleRow = $ru->fetch(PDO::FETCH_ASSOC);
    if ($roleRow) {
        $_SESSION['role_id'] = (int) $roleRow['role_id'];
        $_SESSION['role_slug'] = $roleRow['role_slug'];
        $_SESSION['role'] = $roleRow['role_slug'];
        $_SESSION['role_name'] = $roleRow['role_name'];
    }
    loadUserPermissions($pdo, (int) $_SESSION['user_id']);
}
requirePermission('dashboard', 'view');

// ── Load dynamic inquiry statuses ─────────────────────────────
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
$iscnt = (int) $pdo->query("SELECT COUNT(*) FROM inquiry_statuses")->fetchColumn();
if ($iscnt === 0) {
    // Status names MUST match the inquiries.status enum values exactly
    $seeds = [
        ['Inquiry', 'New', 1, '#1d4ed8', '#1e3a8a', '#ffffff', 1],
        ['Inquiry', 'In Progress', 2, '#d97706', '#92400e', '#ffffff', 0],
        ['Inquiry', 'Qualified', 3, '#7c3aed', '#5b21b6', '#ffffff', 0],
        ['Inquiry', 'Won', 4, '#059669', '#064e3b', '#ffffff', 0],
        ['Inquiry', 'Lost', 5, '#dc2626', '#7f1d1d', '#ffffff', 0],
        ['Inquiry', 'On Hold', 6, '#f97316', '#7c2d12', '#ffffff', 0],
        ['Inquiry', 'Unqualified', 7, '#6b7280', '#374151', '#ffffff', 0],
    ];
    $ins = $pdo->prepare("INSERT INTO inquiry_statuses (type,status_name,display_order,color1,color2,text_color,is_default) VALUES (?,?,?,?,?,?,?)");
    foreach ($seeds as $s)
        $ins->execute($s);
}
$statusMaster = $pdo->query("SELECT * FROM inquiry_statuses WHERE type='Inquiry' AND is_active=1 ORDER BY display_order ASC")->fetchAll();

// ── Auto-seed Sample Data if DB is empty ──────────────────────
$inqCount = (int) $pdo->query("SELECT COUNT(*) FROM inquiries")->fetchColumn();
if (false) { // Disabled auto seed
    // Insert sample dealers/architects/customers first (only if empty)
    $dCnt = (int) $pdo->query("SELECT COUNT(*) FROM dealers")->fetchColumn();
    if ($dCnt === 0) {
        $pdo->exec("INSERT INTO dealers (dealer_name, phone, city, is_active) VALUES
            ('Rajesh Tiles & Co','9876543210','Surat',1),
            ('Patel Marble World','9765432109','Ahmedabad',1),
            ('Shree Granites','9654321098','Mumbai',1),
            ('Hari Flooring','9543210987','Delhi',1),
            ('Krishna Stone House','9432109876','Jaipur',1)
        ");
    }
    $aCnt = (int) $pdo->query("SELECT COUNT(*) FROM architects")->fetchColumn();
    if ($aCnt === 0) {
        $pdo->exec("INSERT INTO architects (architect_name, phone, city, is_active) VALUES
            ('Ar. Mehul Desai','9111222333','Surat',1),
            ('Ar. Priya Sharma','9222333444','Mumbai',1),
            ('Ar. Kiran Patel','9333444555','Ahmedabad',1)
        ");
    }
    $cCnt = (int) $pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
    if ($cCnt === 0) {
        $pdo->exec("INSERT INTO customers (customer_name, phone, city, is_active) VALUES
            ('Mahesh Kapoor','9444555666','Surat',1),
            ('Sunita Verma','9555666777','Mumbai',1),
            ('Ramesh Gupta','9666777888','Delhi',1),
            ('Pooja Joshi','9777888999','Jaipur',1)
        ");
    }

    // Fetch IDs
    $dIds = $pdo->query("SELECT id FROM dealers LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
    $aIds = $pdo->query("SELECT id FROM architects LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
    $cIds = $pdo->query("SELECT id FROM customers LIMIT 4")->fetchAll(PDO::FETCH_COLUMN);
    $uId = (int) $pdo->query("SELECT id FROM users WHERE is_active=1 LIMIT 1")->fetchColumn();

    $statusList = ['New Lead', 'In Progress', 'Qualified', 'Won', 'Lost', 'On Hold', 'Proposal'];
    $priorities = ['High', 'Medium', 'Low'];
    $products = ['Wall Tiles 600x600', 'Floor Tiles 800x800', 'Wooden Flooring', 'Marble Slab Premium', 'Granite Countertop', 'PVC Panel Sheets', 'Mosaic Border Tiles'];

    $inqStmt = $pdo->prepare("
        INSERT INTO inquiries (inquiry_no, lead_type, dealer_id, architect_id, customer_id, assigned_to,
            status, priority, product_category, estimated_value, remarks, inquiry_date, is_active)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,1)
    ");

    // Generate 25 sample inquiries
    // Status values must match the DB enum: 'New','In Progress','Qualified','Unqualified','Won','Lost','On Hold'
    $sampleData = [
        ['Dealer', $dIds[0] ?? null, null, null, 'New', 'High', 'Wall Tiles 600x600', 45000, '2026-02-01'],
        ['Dealer', $dIds[1] ?? null, null, null, 'In Progress', 'Medium', 'Floor Tiles 800x800', 62000, '2026-02-03'],
        ['Architect', null, $aIds[0] ?? null, null, 'Qualified', 'High', 'Marble Slab Premium', 125000, '2026-02-05'],
        ['Customer', null, null, $cIds[0] ?? null, 'Won', 'Low', 'Wooden Flooring', 38000, '2026-02-06'],
        ['Dealer', $dIds[2] ?? null, null, null, 'Lost', 'Medium', 'Granite Countertop', 55000, '2026-02-07'],
        ['Architect', null, $aIds[1] ?? null, null, 'In Progress', 'High', 'PVC Panel Sheets', 28000, '2026-02-08'],
        ['Customer', null, null, $cIds[1] ?? null, 'On Hold', 'Low', 'Mosaic Border Tiles', 15000, '2026-02-09'],
        ['Dealer', $dIds[3] ?? null, null, null, 'New', 'High', 'Wall Tiles 600x600', 72000, '2026-02-10'],
        ['Architect', null, $aIds[2] ?? null, null, 'In Progress', 'Medium', 'Floor Tiles 800x800', 95000, '2026-02-11'],
        ['Customer', null, null, $cIds[2] ?? null, 'Qualified', 'High', 'Marble Slab Premium', 180000, '2026-02-12'],
        ['Dealer', $dIds[4] ?? null, null, null, 'Won', 'Medium', 'Wooden Flooring', 42000, '2026-02-13'],
        ['Customer', null, null, $cIds[3] ?? null, 'New', 'Low', 'Granite Countertop', 33000, '2026-02-14'],
        ['Dealer', $dIds[0] ?? null, null, null, 'In Progress', 'High', 'PVC Panel Sheets', 22000, '2026-02-15'],
        ['Architect', null, $aIds[0] ?? null, null, 'On Hold', 'Medium', 'Wall Tiles 600x600', 48000, '2026-02-16'],
        ['Customer', null, null, $cIds[0] ?? null, 'Won', 'High', 'Floor Tiles 800x800', 88000, '2026-02-17'],
        ['Dealer', $dIds[1] ?? null, null, null, 'Qualified', 'Medium', 'Marble Slab Premium', 220000, '2026-02-18'],
        ['Architect', null, $aIds[1] ?? null, null, 'New', 'Low', 'Mosaic Border Tiles', 18000, '2026-02-19'],
        ['Customer', null, null, $cIds[1] ?? null, 'In Progress', 'High', 'Wooden Flooring', 52000, '2026-02-19'],
        ['Dealer', $dIds[2] ?? null, null, null, 'Won', 'High', 'Wall Tiles 600x600', 66000, '2026-02-19'],
        ['Architect', null, $aIds[2] ?? null, null, 'Lost', 'Medium', 'Granite Countertop', 44000, '2026-02-18'],
        ['Customer', null, null, $cIds[2] ?? null, 'New', 'High', 'PVC Panel Sheets', 27000, '2026-02-17'],
        ['Dealer', $dIds[3] ?? null, null, null, 'In Progress', 'Low', 'Floor Tiles 800x800', 75000, '2026-02-16'],
        ['Architect', null, $aIds[0] ?? null, null, 'Qualified', 'Medium', 'Wall Tiles 600x600', 110000, '2026-02-15'],
        ['Customer', null, null, $cIds[3] ?? null, 'Unqualified', 'High', 'Marble Slab Premium', 195000, '2026-02-14'],
        ['Dealer', $dIds[4] ?? null, null, null, 'New', 'Medium', 'Wooden Flooring', 39000, '2026-02-13'],
    ];

    foreach ($sampleData as $k => $sd) {
        $no = sprintf('INQ-2026%02d-%04d', 2, $k + 1);
        $inqStmt->execute([
            $no,
            $sd[0],
            $sd[1],
            $sd[2],
            $sd[3],
            $uId ?: null,
            $sd[4],
            $sd[5],
            $sd[6],
            $sd[7],
            'Sample inquiry data',
            $sd[8]
        ]);
    }
}

// User-wise filter: Super Admin and Admin (Manager) see all inquiries.
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? null);
$isViewRole = (strcasecmp((string) $roleSlug, 'view') === 0);
$isManager = ($roleSlug === 'super_admin' || $isViewRole);
$userId = (int) $_SESSION['user_id'];

$canViewAllInquiries = $isManager || can('inquiries', 'view_all');
$canViewAllFollowups = $isManager || can('followups', 'view_all');
$canViewAllCustomers = $isManager || can('customers', 'view_all');

// ── Status Bar Counts (from master) ──────────────────────────
$statusCountsSql = "SELECT status, COUNT(*) as cnt FROM inquiries WHERE is_active=1";
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $statusCountsSql .= " AND (dealer_id = $dlrId OR created_by = $userId OR assigned_to = $userId)";
} elseif (!$canViewAllInquiries) {
    $statusCountsSql .= " AND (assigned_to = $userId OR created_by = $userId)";
}
$statusCountsSql .= " GROUP BY status";

$statusRows = $pdo->query($statusCountsSql)->fetchAll(PDO::FETCH_ASSOC);
$statusCounts = [];
foreach ($statusRows as $r)
    $statusCounts[$r['status']] = (int) $r['cnt'];
$totalInquiries = array_sum($statusCounts);

// ── General Stats ─────────────────────────────────────────────
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    // Dealers see 1 for total dealers (themselves) and counts for their assigned architects/customers
    $totalDealers = (int) $pdo->query("SELECT COUNT(*) FROM dealers WHERE is_active=1 AND id = " . (int) $_SESSION['dealer_id'])->fetchColumn();
    $totalArchitects = (int) $pdo->query("SELECT COUNT(*) FROM architects WHERE is_active=1 AND assigned_to = $userId")->fetchColumn();
    $totalCustomers = (int) $pdo->query("SELECT COUNT(*) FROM customers WHERE is_active=1 AND assigned_to = $userId")->fetchColumn();
} else {
    $masterWhere = $isManager ? "WHERE is_active=1" : "WHERE is_active=1 AND (assigned_to = $userId OR created_by = $userId)";
    $customerWhere = $canViewAllCustomers ? "WHERE is_active=1" : "WHERE is_active=1 AND (assigned_to = $userId OR created_by = $userId)";
    $totalDealers = (int) $pdo->query("SELECT COUNT(*) FROM dealers $masterWhere")->fetchColumn();
    $totalArchitects = (int) $pdo->query("SELECT COUNT(*) FROM architects $masterWhere")->fetchColumn();
    $totalCustomers = (int) $pdo->query("SELECT COUNT(*) FROM customers $customerWhere")->fetchColumn();
}

// ── Inquiries this week (Monday to Sunday) ───────────────────
$monday = date('Y-m-d', strtotime('monday this week'));
$sunday = date('Y-m-d', strtotime('sunday this week'));
$newThisWeekSql = "SELECT COUNT(*) FROM inquiries WHERE is_active=1 AND inquiry_date BETWEEN '$monday' AND '$sunday'";
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $newThisWeekSql .= " AND (dealer_id = $dlrId OR created_by = $userId OR assigned_to = $userId)";
} elseif (!$canViewAllInquiries) {
    $newThisWeekSql .= " AND (assigned_to = $userId OR created_by = $userId)";
}
$newThisWeek = (int) $pdo->query($newThisWeekSql)->fetchColumn();

$fuWhere = "WHERE f.status IN ('Scheduled','Rescheduled') AND f.followup_date <= CURDATE() AND i.is_active = 1";
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $fuWhere .= " AND (i.dealer_id = $dlrId OR i.created_by = $userId OR i.assigned_to = $userId)";
} elseif (!$canViewAllFollowups) {
    $fuWhere .= " AND (i.assigned_to = $userId OR i.created_by = $userId)";
}
$pendingFollowups = (int) $pdo->query("SELECT COUNT(*) FROM followups f JOIN inquiries i ON f.inquiry_id = i.id $fuWhere")->fetchColumn();

$visWhere = "WHERE DATE(v.visit_start_date) = CURDATE()";
$attWhere = "WHERE a.attendance_in_date = CURDATE() AND a.status='Present'";
if ($roleSlug === 'dealer' && $dealerId) {
    $visWhere .= " AND (v.created_by = $userId OR u.dealer_id = $dealerId)";
    $attWhere .= " AND (a.user_id = $userId OR u.dealer_id = $dealerId)";
} elseif (!$isManager) {
    if (!can('visits', 'view_all')) {
        $visWhere .= " AND v.created_by = $userId";
    }
    if (!can('attendance', 'view_all')) {
        $attWhere .= " AND a.user_id = $userId";
    }
}

$todayVisits = (int) $pdo->query("SELECT COUNT(*) FROM visits v JOIN users u ON v.created_by = u.id $visWhere")->fetchColumn();
$todayPresent = (int) $pdo->query("SELECT COUNT(*) FROM attendance a JOIN users u ON a.user_id = u.id $attWhere")->fetchColumn();

$byType = ['Dealer' => 0, 'Architect' => 0, 'Customer' => 0];
$typeSql = "SELECT lead_type, COUNT(*) as cnt FROM inquiries WHERE is_active=1";
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $typeSql .= " AND (dealer_id = $dlrId OR created_by = $userId OR assigned_to = $userId)";
} elseif (!$canViewAllInquiries) {
    $typeSql .= " AND (assigned_to = $userId OR created_by = $userId)";
}
$typeSql .= " GROUP BY lead_type";

foreach ($pdo->query($typeSql)->fetchAll() as $row) {
    if (isset($byType[$row['lead_type']]))
        $byType[$row['lead_type']] = $row['cnt'];
}

// ── Recent Inquiries ──────────────────────────────────────────
$recentWhere = "WHERE i.is_active = 1";
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $recentWhere .= " AND (i.dealer_id = $dlrId OR i.created_by = $userId OR i.assigned_to = $userId)";
} elseif (!$canViewAllInquiries) {
    $recentWhere .= " AND (i.assigned_to = $userId OR i.created_by = $userId)";
}

$recentInquiries = $pdo->query("
    SELECT i.*,
        d.dealer_name, a.architect_name, a.institute AS architect_institute, c.customer_name,
        u.name AS assigned_name, src.source_name
    FROM inquiries i
    LEFT JOIN dealers   d ON i.dealer_id   = d.id
    LEFT JOIN architects a ON i.architect_id = a.id
    LEFT JOIN customers  c ON i.customer_id  = c.id
    LEFT JOIN users      u ON i.assigned_to  = u.id
    LEFT JOIN inquiry_sources src ON i.source_id = src.id
    $recentWhere
    ORDER BY i.created_at DESC LIMIT 8
")->fetchAll();

// ── Pending Follow-ups ────────────────────────────────────────
$upFuWhere = "WHERE f.status IN ('Scheduled','Rescheduled') AND f.followup_date <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)";
if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $dlrId = (int) $_SESSION['dealer_id'];
    $upFuWhere .= " AND (i.dealer_id = $dlrId OR i.created_by = $userId OR i.assigned_to = $userId)";
} elseif (!$canViewAllFollowups) {
    $upFuWhere .= " AND (i.assigned_to = $userId OR i.created_by = $userId)";
}

$upcomingFollowups = $pdo->query("
    SELECT f.*, i.inquiry_no, i.lead_type, u.name AS done_by_name
    FROM followups f
    JOIN inquiries i ON f.inquiry_id = i.id
    LEFT JOIN users u ON f.done_by = u.id
    $upFuWhere
    ORDER BY f.followup_date ASC LIMIT 8
")->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<style>
    /* ════════════════════════════════════
   DASHBOARD ANIMATIONS
   ════════════════════════════════════ */

    /* Floating particles background */
    @keyframes floatUp {
        0% {
            transform: translateY(0) scale(1);
            opacity: 0.6;
        }

        100% {
            transform: translateY(-120px) scale(0.4);
            opacity: 0;
        }
    }

    @keyframes counterUp {
        from {
            opacity: 0;
            transform: translateY(14px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    @keyframes slideInLeft {
        from {
            opacity: 0;
            transform: translateX(-30px);
        }

        to {
            opacity: 1;
            transform: translateX(0);
        }
    }

    @keyframes slideInUp {
        from {
            opacity: 0;
            transform: translateY(24px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    @keyframes pulseGlow {

        0%,
        100% {
            box-shadow: 0 0 0 0 rgba(204, 0, 0, 0);
        }

        50% {
            box-shadow: 0 0 0 8px rgba(204, 0, 0, 0.15);
        }
    }

    @keyframes shimmer {
        0% {
            background-position: -300px 0;
        }

        100% {
            background-position: 300px 0;
        }
    }

    @keyframes barFill {
        from {
            width: 0 !important;
        }
    }

    @keyframes cardBounce {
        0% {
            transform: translateY(0);
        }

        40% {
            transform: translateY(-8px);
        }

        70% {
            transform: translateY(-4px);
        }

        100% {
            transform: translateY(0);
        }
    }

    @keyframes spin {
        from {
            transform: rotate(0deg);
        }

        to {
            transform: rotate(360deg);
        }
    }

    @keyframes dotPulse {

        0%,
        100% {
            transform: scale(1);
            opacity: 1;
        }

        50% {
            transform: scale(1.5);
            opacity: 0.6;
        }
    }

    /* Page enter animation */
    .lms-content>* {
        animation: slideInUp 0.5s ease both;
    }

    .lms-content>*:nth-child(1) {
        animation-delay: 0.05s;
    }

    .lms-content>*:nth-child(2) {
        animation-delay: 0.12s;
    }

    .lms-content>*:nth-child(3) {
        animation-delay: 0.19s;
    }

    .lms-content>*:nth-child(4) {
        animation-delay: 0.26s;
    }

    .lms-content>*:nth-child(5) {
        animation-delay: 0.33s;
    }

    /* ─── Status Bar ─── */
    .inq-status-bar {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        gap: 0.9rem;
        margin-bottom: 1.6rem;
    }

    .isb-card {
        border-radius: 16px;
        padding: 1.15rem 1.1rem 1rem;
        display: flex;
        flex-direction: column;
        align-items: stretch;
        gap: 0;
        position: relative;
        overflow: hidden;
        cursor: pointer;
        text-decoration: none;
        transition: transform 0.25s cubic-bezier(.34, 1.56, .64, 1), box-shadow 0.25s ease;
        border: 1px solid rgba(255, 255, 255, 0.08);
        animation: slideInUp 0.5s ease both;
    }

    .isb-card:hover {
        transform: translateY(-7px) scale(1.03);
        box-shadow: 0 20px 50px rgba(0, 0, 0, 0.45);
        text-decoration: none;
    }

    /* Shimmer overlay on hover */
    .isb-card::before {
        content: '';
        position: absolute;
        inset: 0;
        background: linear-gradient(105deg, transparent 40%, rgba(255, 255, 255, 0.12) 50%, transparent 60%);
        background-size: 300px 100%;
        opacity: 0;
        transition: opacity 0.3s;
    }

    .isb-card:hover::before {
        opacity: 1;
        animation: shimmer 0.6s ease;
    }

    .isb-card::after {
        content: '';
        position: absolute;
        inset: 0;
        background: linear-gradient(130deg, rgba(255, 255, 255, 0.12) 0%, transparent 55%);
        pointer-events: none;
    }

    /* Floating particle inside card */
    .isb-particle {
        position: absolute;
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.25);
        bottom: 8px;
        animation: floatUp 3s ease-in-out infinite;
    }

    .isb-particle:nth-child(2) {
        left: 20%;
        animation-delay: 0.5s;
        width: 4px;
        height: 4px;
    }

    .isb-particle:nth-child(3) {
        left: 50%;
        animation-delay: 1.2s;
        width: 5px;
        height: 5px;
    }

    .isb-particle:nth-child(4) {
        left: 75%;
        animation-delay: 0.8s;
    }

    .isb-card:hover .isb-icon {
        transform: scale(1.18) rotate(-5deg);
    }

    .isb-card:hover .isb-wave {
        transform: rotate(15deg) scale(1.2);
        opacity: 0.16;
    }

    .isb-header {
        display: flex;
        align-items: center;
        gap: 1rem;
        position: relative;
        z-index: 2;
    }

    .isb-text {
        display: flex;
        flex-direction: column;
        line-height: 1;
    }

    .isb-icon {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.22);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.3rem;
        color: #fff;
        flex-shrink: 0;
        transition: transform 0.3s cubic-bezier(.34, 1.56, .64, 1);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
    }

    .isb-count {
        font-family: 'Poppins', sans-serif;
        font-size: 1.7rem;
        font-weight: 800;
        color: #fff;
        line-height: 1;
        margin-bottom: 2px;
    }

    .isb-label {
        font-size: 0.7rem;
        font-weight: 700;
        letter-spacing: 0.5px;
        text-transform: uppercase;
        color: rgba(255, 255, 255, 0.85);
        white-space: nowrap;
    }

    .isb-wave {
        position: absolute;
        bottom: -10px;
        right: -8px;
        font-size: 3rem;
        opacity: 0.09;
        color: #fff;
        pointer-events: none;
        line-height: 1;
        transition: transform 0.4s ease, opacity 0.3s;
    }

    /* ─── Stat Cards ─── */
    .dash-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 1rem;
        margin-bottom: 1.5rem;
    }

    .dash-grid-3 {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 1rem;
        margin-bottom: 1.5rem;
    }

    .dash-bottom {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 1.25rem;
    }

    @media (max-width: 1200px) {
        .dash-grid {
            grid-template-columns: repeat(2, 1fr);
        }
    }

    @media (max-width: 800px) {
        .dash-grid {
            grid-template-columns: 1fr 1fr;
        }

        .dash-grid-3 {
            grid-template-columns: 1fr;
        }

        .dash-bottom {
            grid-template-columns: 1fr;
        }

        .inq-status-bar {
            grid-template-columns: repeat(2, 1fr);
        }
    }

    @media (max-width: 500px) {
        .dash-grid {
            grid-template-columns: 1fr;
        }
    }

    /* Stat card pulse on hover */
    .stat-card {
        animation: slideInLeft 0.5s ease both;
        transition: transform 0.25s cubic-bezier(.34, 1.56, .64, 1), box-shadow 0.25s !important;
    }

    .stat-card:hover {
        transform: translateY(-4px) scale(1.02);
        box-shadow: 0 10px 30px rgba(0, 0, 0, 0.25) !important;
    }

    .stat-card:nth-child(1) {
        animation-delay: 0.1s;
    }

    .stat-card:nth-child(2) {
        animation-delay: 0.18s;
    }

    .stat-card:nth-child(3) {
        animation-delay: 0.26s;
    }

    .stat-card:nth-child(4) {
        animation-delay: 0.34s;
    }

    /* Animated stat value */
    .stat-value {
        animation: counterUp 0.8s ease both;
        animation-delay: 0.3s;
    }

    /* ─── Progress bars ─── */
    .type-bar-wrap {
        margin-top: 0.75rem;
    }

    .type-bar-label {
        display: flex;
        justify-content: space-between;
        font-size: 0.75rem;
        color: var(--text-muted);
        margin-bottom: 4px;
    }

    .type-bar-track {
        height: 8px;
        background: rgba(255, 255, 255, 0.06);
        border-radius: 999px;
        overflow: hidden;
    }

    .type-bar-fill {
        height: 100%;
        border-radius: 999px;
        animation: barFill 1.4s cubic-bezier(.4, 0, .2, 1) both;
    }

    [data-theme="light"] .type-bar-track {
        background: rgba(0, 0, 0, 0.07);
    }

    /* ─── Status Overview bars ─── */
    .status-list {
        display: flex;
        flex-direction: column;
        gap: 0.65rem;
        padding: 0.25rem 0;
    }

    .status-row {
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .status-dot-sm {
        width: 10px;
        height: 10px;
        border-radius: 50%;
        flex-shrink: 0;
        animation: dotPulse 2s ease-in-out infinite;
    }

    .status-row-label {
        flex: 1;
        font-size: 0.8rem;
        color: var(--text-muted);
    }

    .status-row-count {
        font-size: 0.8rem;
        font-weight: 700;
        color: var(--text-primary);
        min-width: 24px;
        text-align: right;
    }

    .status-row-bar {
        flex: 2;
        height: 5px;
        background: rgba(255, 255, 255, 0.05);
        border-radius: 999px;
        overflow: hidden;
    }

    .status-row-prog {
        height: 100%;
        border-radius: 999px;
        animation: barFill 1.2s ease both;
    }

    [data-theme="light"] .status-row-bar {
        background: rgba(0, 0, 0, 0.06);
    }

    /* ─── Follow-up urgency ─── */
    .fu-overdue {
        border-left-color: #CC0000 !important;
    }

    .fu-today {
        border-left-color: #f59e0b !important;
    }

    .fu-upcoming {
        border-left-color: #3b82f6 !important;
    }

    /* ─── Live banner ─── */
    .live-banner {
        background: linear-gradient(90deg, rgba(204, 0, 0, 0.12), rgba(204, 0, 0, 0.04), rgba(204, 0, 0, 0.12));
        background-size: 200% 100%;
        animation: shimmer 2s linear infinite;
        border: 1px solid rgba(204, 0, 0, 0.2);
        border-radius: 10px;
        padding: 0.6rem 1rem;
        font-size: 0.85rem;
        color: var(--text-muted);
        margin-bottom: 1.25rem;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .live-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #22c55e;
        animation: dotPulse 1.2s ease-in-out infinite;
        flex-shrink: 0;
    }

    /* Lms card animate in */
    .lms-card {
        animation: slideInUp 0.5s ease both;
    }

    /* welcome pulse */
    @keyframes waveText {

        0%,
        100% {
            letter-spacing: 0px;
        }

        50% {
            letter-spacing: 1.5px;
        }
    }

    .dash-welcome-tag {
        font-size: 0.75rem;
        font-weight: 700;
        letter-spacing: 1.5px;
        text-transform: uppercase;
        color: #CC0000;
        animation: waveText 3s ease infinite;
    }
</style>

<!-- Page Header -->
<div class="page-header">
    <div class="page-title-wrap">
        <h2>Dashboard</h2>
        <div class="page-breadcrumb">Home / <span>Dashboard</span></div>
    </div>
    <a href="<?= BASE_URL ?>pages/inquiries.php" class="btn-lms btn-lms-primary"
        style="animation:pulseGlow 2s ease infinite;">
        <i class="bi bi-plus-lg"></i> New Inquiry
    </a>
</div>

<!-- Live banner -->
<div class="live-banner">
    <div class="live-dot"></div>
    <span>Live Dashboard · <?= date('D, d M Y — h:i A') ?></span>
    <span style="margin-left:auto;color:var(--red-primary);font-weight:700;">
        <?= $totalInquiries ?> Total Inquiries
    </span>
    <?php if (can('inquiry_statuses', 'view')): ?>
        <a href="<?= BASE_URL ?>pages/inquiry_statuses.php"
            style="color:var(--text-faint);font-size:0.72rem;margin-left:1rem;text-decoration:none;"
            title="Manage status colors">
            <i class="bi bi-palette-fill"></i> Manage Status Colors
        </a>
    <?php endif; ?>
</div>

<!-- ════ INQUIRY STATUS BAR — fully dynamic from master ════════ -->
<div class="inq-status-bar">
    <?php foreach ($statusMaster as $idx => $sm):
        $sName = $sm['status_name'];
        $c1 = $sm['color1'];
        $c2 = $sm['color2'];
        $tc = $sm['text_color'];
        $cnt = $statusCounts[$sName] ?? 0;
        $href = BASE_URL . 'pages/inquiries.php?status=' . urlencode($sName);
        $icons = ['bi-lightning-charge-fill', 'bi-arrow-repeat', 'bi-trophy-fill', 'bi-patch-check-fill', 'bi-x-circle-fill', 'bi-pause-circle-fill', 'bi-dash-circle-fill', 'bi-file-earmark-x-fill'];
        $icon = $icons[$idx % count($icons)];
        ?>
        <a href="<?= $href ?>" class="isb-card"
            style="background:linear-gradient(135deg,<?= $c2 ?> 0%,<?= $c1 ?> 100%);border-color:<?= $c1 ?>55;animation-delay:<?= 0.06 * ($idx + 1) ?>s;">
            <div class="isb-particle" style="left:10%;"></div>
            <div class="isb-particle" style="left:40%;"></div>
            <div class="isb-particle" style="left:70%;"></div>
            <div class="isb-header">
                <div class="isb-icon"><i class="bi <?= $icon ?>"></i></div>
                <div class="isb-text">
                    <div class="isb-count" data-target="<?= $cnt ?>"><?= $cnt ?></div>
                    <div class="isb-label" style="color:<?= $tc ?>CC;"><?= htmlspecialchars($sName) ?></div>
                </div>
            </div>
            <div class="isb-wave"><i class="bi <?= $icon ?>"></i></div>
        </a>
    <?php endforeach; ?>
</div>

<!-- ── Stats Row 1 ──────────────────────────────────────────── -->
<div class="dash-grid">
    <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Total Inquiries</div>
            <div class="stat-value" data-target="<?= $totalInquiries ?>"><?= number_format($totalInquiries) ?></div>
            <div class="stat-sub up"><?= number_format($newThisWeek) ?> new this week</div>
        </div>
        <div class="stat-icon bg-red"><i class="bi bi-diagram-3-fill"></i></div>
    </div>
    <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Pending Follow-ups</div>
            <div class="stat-value" data-target="<?= $pendingFollowups ?>"><?= number_format($pendingFollowups) ?></div>
            <div class="stat-sub <?= $pendingFollowups > 0 ? 'down' : 'up' ?>">
                <?= $pendingFollowups > 0 ? 'Needs attention' : 'All clear!' ?>
            </div>
        </div>
        <div class="stat-icon bg-amber"><i class="bi bi-telephone-fill"></i></div>
    </div>
    <!-- <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Won Inquiries</div>
            <div class="stat-value"><?= number_format($statusCounts['Won'] ?? 0) ?></div>
            <div class="stat-sub up">Closed successfully</div>
        </div>
        <div class="stat-icon bg-green"><i class="bi bi-trophy-fill"></i></div>
    </div> -->
    <div class="stat-card">
        <div class="stat-info">
            <div class="stat-label">Today's Visits</div>
            <div class="stat-value"><?= number_format($todayVisits) ?></div>
            <div class="stat-sub"><?= $todayPresent ?> staff present</div>
        </div>
        <div class="stat-icon bg-cyan"><i class="bi bi-geo-alt-fill"></i></div>
    </div>
</div>

<!-- ── Stats Row 2 (Masters) ────────────────────────────────── -->
<div class="dash-grid-3">
    <div class="lms-card" style="animation-delay:0.1s;">
        <div class="lms-card-body" style="display:flex;align-items:center;gap:1.5rem;">
            <div class="stat-icon bg-cyan" style="width:64px;height:64px;font-size:2.2rem;transition:transform 0.3s;"><i
                    class="bi bi-shop"></i></div>
            <div>
                <div class="stat-label">Active Dealers</div>
                <div style="font-family:'Poppins',sans-serif;font-size:2.8rem;font-weight:700;"><?= $totalDealers ?>
                </div>
            </div>
            <a href="<?= BASE_URL ?>pages/dealers.php" class="btn-lms btn-lms-ghost btn-lms-sm ms-auto">View</a>
        </div>
    </div>
    <div class="lms-card" style="animation-delay:0.17s;">
        <div class="lms-card-body" style="display:flex;align-items:center;gap:1.5rem;">
            <div class="stat-icon bg-purple" style="width:64px;height:64px;font-size:2.2rem;"><i
                    class="bi bi-building"></i></div>
            <div>
                <div class="stat-label">Architects</div>
                <div style="font-family:'Poppins',sans-serif;font-size:2.8rem;font-weight:700;"><?= $totalArchitects ?>
                </div>
            </div>
            <a href="<?= BASE_URL ?>pages/architects.php" class="btn-lms btn-lms-ghost btn-lms-sm ms-auto">View</a>
        </div>
    </div>
    <div class="lms-card" style="animation-delay:0.24s;">
        <div class="lms-card-body" style="display:flex;align-items:center;gap:1.5rem;">
            <div class="stat-icon bg-green" style="width:64px;height:64px;font-size:2.2rem;"><i
                    class="bi bi-person-fill"></i></div>
            <div>
                <div class="stat-label">Customers</div>
                <div style="font-family:'Poppins',sans-serif;font-size:2.8rem;font-weight:700;"><?= $totalCustomers ?>
                </div>
            </div>
            <a href="<?= BASE_URL ?>pages/customers.php" class="btn-lms btn-lms-ghost btn-lms-sm ms-auto">View</a>
        </div>
    </div>
</div>

<!-- ── Bottom Panels ─────────────────────────────────────────── -->
<div class="dash-bottom">

    <!-- Recent Inquiries -->
    <div class="lms-card" style="animation-delay:0.15s;">
        <div class="lms-card-header">
            <div class="lms-card-title" style="font-size:1.15rem;"><i class="bi bi-diagram-3-fill text-red"></i> Recent
                Inquiries</div>
            <a href="<?= BASE_URL ?>pages/inquiries.php" class="btn-lms btn-lms-ghost btn-lms-sm">View All</a>
        </div>
        <div style="overflow-x:auto;">
            <?php if ($recentInquiries): ?>
                <table class="lms-table">
                    <thead>
                        <tr>
                            <th>Inquiry #</th>
                            <th>Lead</th>
                            <th>Type</th>
                            <th>Priority</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        // Build statusStyles map for badge colors
                        $statusStylesMap = [];
                        foreach ($statusMaster as $sm) {
                            $statusStylesMap[$sm['status_name']] = [$sm['color1'], $sm['color2'], $sm['text_color']];
                        }
                        foreach ($recentInquiries as $inq):
                            $rawLeadName = match ($inq['lead_type']) {
                                'Dealer' => $inq['dealer_name'] ?? '—',
                                'Architect' => $inq['architect_name'] ?? '—',
                                'Customer' => $inq['customer_name'] ?? '—',
                                default => '—'
                            };
                            $typeClass = match ($inq['lead_type']) {
                                'Dealer' => 'lead-type-dealer',
                                'Architect' => 'lead-type-architect',
                                'Customer' => 'lead-type-customer',
                                default => ''
                            };
                            [$sc1, $sc2, $stc] = $statusStylesMap[$inq['status']] ?? ['#6b7280', '#374151', '#fff'];
                            ?>
                            <tr>
                                <td><span class="fw-600 text-red"
                                        style="font-size:0.85rem;"><?= htmlspecialchars($inq['inquiry_no']) ?></span></td>
                                <td>
                                    <div
                                        style="font-weight:600;font-size:0.9rem;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                                        <?= htmlspecialchars($rawLeadName) ?>
                                        <?php if ($inq['lead_type'] === 'Architect' && !empty($inq['architect_institute'])): ?>
                                            <span class="ms-1 badge bg-info-subtle border border-info-subtle"
                                                style="font-size: 0.6rem; font-weight: 600; color: #0891b2; vertical-align: middle;">
                                                <?= htmlspecialchars($inq['architect_institute']); ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-faint" style="font-size:0.75rem;">
                                        <?= htmlspecialchars($inq['source_name'] ?? '') ?>
                                    </div>
                                </td>
                                <td><span class="lead-type <?= $typeClass ?>"><?= $inq['lead_type'] ?></span></td>
                                <td><?= priorityBadge($inq['priority']) ?></td>
                                <td>
                                    <span
                                        style="background:linear-gradient(135deg,<?= $sc1 ?>,<?= $sc2 ?>);color:<?= $stc ?>;padding:3px 10px;border-radius:999px;font-size:0.85rem;font-weight:700;white-space:nowrap;">
                                        <?= htmlspecialchars($inq['status']) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="empty-state">
                    <i class="bi bi-inbox"></i>
                    <p>No inquiries yet. <a href="<?= BASE_URL ?>pages/inquiries.php" class="text-red">Add one!</a></p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Right Column -->
    <div style="display:flex;flex-direction:column;gap:1.25rem;">

        <!-- Lead Type Split — animated bars -->
        <div class="lms-card" style="animation-delay:0.22s;">
            <div class="lms-card-header">
                <div class="lms-card-title"><i class="bi bi-pie-chart-fill text-red"></i> Lead Type Split</div>
            </div>
            <div class="lms-card-body">
                <?php
                $total = max(1, array_sum($byType));
                $typeColors = ['Dealer' => '#22d3ee', 'Architect' => '#c084fc', 'Customer' => '#4ade80', 'Direct' => '#94a3b8'];
                $typeDelay = 0;
                foreach ($byType as $type => $cnt):
                    $typeLabel = trim((string) $type) !== '' ? (string) $type : 'Direct';
                    $pct = round(($cnt / $total) * 100);
                    $c1 = $typeColors[$typeLabel] ?? '#94a3b8';
                    $typeDelay += 0.15;
                    ?>
                    <div class="type-bar-wrap">
                        <div class="type-bar-label">
                            <span><?= htmlspecialchars($typeLabel) ?></span>
                            <span><?= $cnt ?> (<?= $pct ?>%)</span>
                        </div>
                        <div class="type-bar-track">
                            <div class="type-bar-fill"
                                style="width:<?= $pct ?>%;background:linear-gradient(90deg,<?= $c1 ?>88,<?= $c1 ?>);animation-delay:<?= $typeDelay ?>s;">
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Status Overview — dynamic colors from master -->
        <div class="lms-card" style="animation-delay:0.29s;">
            <div class="lms-card-header">
                <div class="lms-card-title"><i class="bi bi-bar-chart-fill text-red"></i> Status Overview</div>
                <?php if (can('inquiry_statuses', 'view')): ?>
                    <a href="<?= BASE_URL ?>pages/inquiry_statuses.php" class="btn-lms btn-lms-ghost btn-lms-sm"
                        title="Manage Colors">
                        <i class="bi bi-palette-fill"></i>
                    </a>
                <?php endif; ?>
            </div>
            <div class="lms-card-body">
                <?php
                $maxVal = max(array_values($statusCounts) + [1]);
                $barDelay = 0;
                foreach ($statusMaster as $sm):
                    $sName = $sm['status_name'];
                    $c1 = $sm['color1'];
                    $cnt = $statusCounts[$sName] ?? 0;
                    $pct = round(($cnt / max(1, $maxVal)) * 100);
                    $barDelay += 0.1;
                    ?>
                    <div class="status-row">
                        <div class="status-dot-sm" style="background:<?= $c1 ?>;animation-delay:<?= $barDelay ?>s;"></div>
                        <div class="status-row-label"><?= htmlspecialchars($sName) ?></div>
                        <div class="status-row-bar">
                            <div class="status-row-prog"
                                style="width:<?= $pct ?>%;background:<?= $c1 ?>;opacity:0.8;animation-delay:<?= $barDelay + 0.2 ?>s;">
                            </div>
                        </div>
                        <div class="status-row-count"><?= $cnt ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Due Follow-ups -->
        <div class="lms-card" style="animation-delay:0.36s;">
            <div class="lms-card-header">
                <div class="lms-card-title"><i class="bi bi-alarm-fill text-red"></i> Due Follow-ups</div>
                <a href="<?= BASE_URL ?>pages/followups.php" class="btn-lms btn-lms-ghost btn-lms-sm">All</a>
            </div>
            <div class="lms-card-body" style="display:flex;flex-direction:column;gap:0.6rem;">
                <?php if ($upcomingFollowups):
                    foreach ($upcomingFollowups as $fu):
                        $fuDate = new DateTime($fu['followup_date']);
                        $today = new DateTime(date('Y-m-d'));
                        $diff = (int) $today->diff($fuDate)->format('%r%a');
                        $cls = $diff < 0 ? 'fu-overdue' : ($diff === 0 ? 'fu-today' : 'fu-upcoming');
                        $label = $diff < 0 ? abs($diff) . 'd overdue' : ($diff === 0 ? 'Today' : 'In ' . $diff . 'd');
                        ?>
                        <div style="padding:0.8rem 1.1rem;background:var(--bg-card-alt);border-radius:8px;border-left:3px solid transparent;font-size:1.05rem;transition:transform 0.2s;"
                            class="<?= $cls ?>" onmouseenter="this.style.transform='translateX(4px)'"
                            onmouseleave="this.style.transform=''">
                            <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;">
                                <span class="fw-600"><?= htmlspecialchars($fu['inquiry_no']) ?></span>
                                <span class="badge badge-<?= $diff < 0 ? 'danger' : ($diff === 0 ? 'warning' : 'info') ?>"
                                    style="font-size:0.95rem;"><?= $label ?></span>
                            </div>
                            <div class="text-muted mt-1" style="font-size:0.95rem;">
                                <i class="bi bi-telephone me-1"></i><?= htmlspecialchars($fu['followup_type']) ?>
                                <?php if ($fu['done_by_name']): ?> · <?= htmlspecialchars($fu['done_by_name']) ?><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; else: ?>
                    <div class="empty-state" style="padding:1.5rem;">
                        <i class="bi bi-check-circle"
                            style="color:#4ade80;font-size:2.5rem;animation:spin 4s linear infinite;"></i>
                        <p>No pending follow-ups. 🎉</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>

<!-- ── Counter animation script ─────────────────────────────── -->
<script>
    // Animated number counters
    function animateCounter(el) {
        const target = parseInt(el.getAttribute('data-target')) || 0;
        if (target === 0) return;
        let current = 0;
        const step = Math.max(1, Math.ceil(target / 40));
        const timer = setInterval(() => {
            current = Math.min(current + step, target);
            el.textContent = current.toLocaleString();
            if (current >= target) clearInterval(timer);
        }, 30);
    }

    document.querySelectorAll('[data-target]').forEach(el => {
        const obs = new IntersectionObserver(entries => {
            entries.forEach(e => {
                if (e.isIntersecting) { animateCounter(el); obs.disconnect(); }
            });
        });
        obs.observe(el);
    });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>