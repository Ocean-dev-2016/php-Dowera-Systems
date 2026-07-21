<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'EOD Work Report';
$activeNav = 'reports';

requireAuth();
requirePermission('reports', 'view');

// ─── AJAX Handler: Get detailed work report for a user ────────
if (isset($_GET['action']) && $_GET['action'] === 'get_user_details') {
    $uid = (int)($_GET['user_id'] ?? 0);
    $fromDate = $_GET['from_date'] ?? date('Y-m-d');
    $toDate = $_GET['to_date'] ?? $fromDate;
    
    if ($uid <= 0) die('Invalid user');

    // 1. Inquiries Added
    $inq = $pdo->prepare("SELECT inquiry_no, lead_type, status, created_at FROM inquiries WHERE created_by = ? AND DATE(created_at) BETWEEN ? AND ? ORDER BY created_at DESC");
    $inq->execute([$uid, $fromDate, $toDate]);
    $inqList = $inq->fetchAll();

    // 2. Follow-ups Done
    $fu = $pdo->prepare("SELECT f.*, i.inquiry_no FROM followups f JOIN inquiries i ON f.inquiry_id = i.id WHERE f.done_by = ? AND f.followup_date BETWEEN ? AND ? AND f.status = 'Completed' ORDER BY f.updated_at DESC");
    $fu->execute([$uid, $fromDate, $toDate]);
    $fuList = $fu->fetchAll();

    // 3. Visits Done
    $vis = $pdo->prepare("
        SELECT v.*, 
               i.inquiry_no, 
               COALESCE(
                   NULLIF(c.customer_name, ''), 
                   NULLIF(i.client_name, ''), 
                   NULLIF(i.basic_customer_name, ''), 
                   NULLIF(v.visit_contact_person, ''),
                   'Direct Visit'
               ) as client_name
        FROM visits v
        LEFT JOIN inquiries i ON v.inquiry_id = i.id
        LEFT JOIN customers c ON v.customer_id = c.id
        WHERE v.created_by = ? AND DATE(v.visit_start_date) BETWEEN ? AND ?
        ORDER BY v.visit_start_date DESC
    ");
    $vis->execute([$uid, $fromDate, $toDate]);
    $visList = $vis->fetchAll();

    // 4. Converted (Status marked Won in range)
    $conv = $pdo->prepare("SELECT inquiry_no, lead_type, updated_at FROM inquiries WHERE (assigned_to = ? OR created_by = ?) AND status = 'Won' AND DATE(updated_at) BETWEEN ? AND ? ORDER BY updated_at DESC");
    $conv->execute([$uid, $uid, $fromDate, $toDate]);
    $convList = $conv->fetchAll();

    ob_start();
    ?>
    <div class="report-details-box">
        <div class="mb-3 p-2 bg-light rounded border text-center">
            <span class="small text-muted fw-bold"><i class="bi bi-calendar-range me-1"></i> Period: <?= date('d M', strtotime($fromDate)) ?> - <?= date('d M Y', strtotime($toDate)) ?></span>
        </div>
        <!-- Inquiries -->
        <div class="mb-4">
            <h6 class="fw-bold text-red mb-2"><i class="bi bi-diagram-3-fill me-2"></i>Inquiries Added (<?= count($inqList) ?>)</h6>
            <?php if ($inqList): ?>
                <div class="list-group list-group-flush border rounded shadow-sm">
                <?php foreach ($inqList as $i): ?>
                    <div class="list-group-item d-flex justify-content-between align-items-center py-2">
                        <div>
                            <span class="fw-600 text-dark" style="font-size:0.9rem;"><?= htmlspecialchars($i['inquiry_no']) ?></span>
                            <span class="ms-2 badge bg-light text-muted border" style="font-size:0.7rem;"><?= htmlspecialchars($i['lead_type']) ?></span>
                        </div>
                        <div class="text-end">
                            <div class="small text-muted" style="font-size:0.75rem;"><?= date('d M', strtotime($i['created_at'])) ?></div>
                            <div class="small text-faint" style="font-size:0.7rem;"><?= date('h:i A', strtotime($i['created_at'])) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
            <?php else: ?><div class="text-faint small ps-3">No inquiries added.</div><?php endif; ?>
        </div>

        <!-- Follow-ups -->
        <div class="mb-4">
            <h6 class="fw-bold text-amber mb-2"><i class="bi bi-telephone-fill me-2"></i>Follow-ups Completed (<?= count($fuList) ?>)</h6>
            <?php if ($fuList): ?>
                <div class="list-group list-group-flush border rounded shadow-sm">
                <?php foreach ($fuList as $f): ?>
                    <div class="list-group-item py-2">
                        <div class="d-flex justify-content-between mb-0">
                            <span class="fw-600" style="font-size:0.9rem;"><?= htmlspecialchars($f['inquiry_no']) ?></span>
                            <span class="badge bg-amber-subtle text-amber" style="font-size:0.7rem;"><?= htmlspecialchars($f['followup_type']) ?></span>
                        </div>
                        <div class="small text-muted text-truncate" style="font-size:0.8rem;"><?= htmlspecialchars($f['remarks'] ?: 'No remarks') ?></div>
                        <div class="small text-faint" style="font-size:0.7rem;"><?= date('d M Y', strtotime($f['updated_at'])) ?></div>
                    </div>
                <?php endforeach; ?>
                </div>
            <?php else: ?><div class="text-faint small ps-3">No follow-ups completed.</div><?php endif; ?>
        </div>

        <!-- Visits -->
        <div class="mb-4">
            <h6 class="fw-bold text-blue mb-2"><i class="bi bi-geo-alt-fill me-2"></i>Visits Done (<?= count($visList) ?>)</h6>
            <?php if ($visList): ?>
                <div class="list-group list-group-flush border rounded shadow-sm">
                <?php foreach ($visList as $v): ?>
                    <div class="list-group-item py-2">
                        <div class="fw-600 text-dark mb-0" style="font-size:0.9rem;">
                            <?= htmlspecialchars($v['client_name'] ?: 'Direct Visit') ?>
                            <?= $v['inquiry_no'] ? ' <span class="badge bg-light text-muted border ms-1" style="font-size:0.65rem;">INQ: '.$v['inquiry_no'].'</span>' : '' ?>
                        </div>
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="small text-muted" style="font-size:0.8rem;"><i class="bi bi-clock me-1"></i><?= date('h:i A', strtotime($v['visit_start_date'])) ?></div>
                            <div class="small text-faint" style="font-size:0.75rem;"><?= date('d M Y', strtotime($v['visit_start_date'])) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
            <?php else: ?><div class="text-faint small ps-3">No visits recorded.</div><?php endif; ?>
        </div>

        <!-- Converted -->
        <div class="mb-0">
            <h6 class="fw-bold text-success mb-2"><i class="bi bi-trophy-fill me-2"></i>Converted to Customer (<?= count($convList) ?>)</h6>
            <?php if ($convList): ?>
                <div class="list-group list-group-flush border rounded shadow-sm">
                <?php foreach ($convList as $c): ?>
                    <div class="list-group-item d-flex justify-content-between align-items-center py-2 bg-success-subtle bg-opacity-10">
                        <div>
                            <span class="fw-bold text-success" style="font-size:0.9rem;"><?= htmlspecialchars($c['inquiry_no']) ?></span>
                            <span class="ms-2 badge bg-success text-white" style="font-size:0.65rem;">WON</span>
                        </div>
                        <div class="text-end">
                            <div class="small text-muted" style="font-size:0.75rem;"><?= date('d M Y', strtotime($c['updated_at'])) ?></div>
                            <span class="small text-muted" style="font-size:0.75rem;"><?= date('h:i A', strtotime($c['updated_at'])) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
            <?php else: ?><div class="text-faint small ps-3">No conversions in this period.</div><?php endif; ?>
        </div>
    </div>
    <?php
    echo ob_get_clean();
    exit;
}

$fromDate = $_GET['from_date'] ?? date('Y-m-d');
$toDate = $_GET['to_date'] ?? $fromDate;
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');

// Ensure stats are filtering by date range
$where = "u.is_active = 1";
$params = [$fromDate, $toDate, $fromDate, $toDate, $fromDate, $toDate, $fromDate, $toDate, $fromDate, $toDate];

if ($roleSlug === 'dealer' && isset($_SESSION['dealer_id'])) {
    $where .= " AND (u.id = ? OR u.dealer_id = ?)";
    $params[] = (int)$_SESSION['user_id'];
    $params[] = (int)$_SESSION['dealer_id'];
} elseif (!$isManager) {
    // Non-managers see only themselves
    $where .= " AND u.id = ?";
    $params[] = (int)$_SESSION['user_id'];
}

$sql = "
    SELECT 
        u.id, 
        u.name, 
        u.profile_photo,
        r.role_name,
        r.role_slug,
        d.dealer_name,
        (SELECT COUNT(*) FROM inquiries WHERE created_by = u.id AND DATE(created_at) BETWEEN ? AND ?) as inq_added,
        (SELECT COUNT(*) FROM followups WHERE done_by = u.id AND status = 'Completed' AND DATE(updated_at) BETWEEN ? AND ?) as fu_completed,
        (SELECT COUNT(*) FROM visits WHERE created_by = u.id AND DATE(visit_start_date) BETWEEN ? AND ?) as visits_done,
        (SELECT COUNT(*) FROM inquiries WHERE (assigned_to = u.id OR created_by = u.id) AND status = 'Won' AND DATE(updated_at) BETWEEN ? AND ?) as converted_won,
        (SELECT COUNT(DISTINCT attendance_in_date) FROM attendance WHERE user_id = u.id AND attendance_in_date BETWEEN ? AND ?) as days_present
    FROM users u
    JOIN roles r ON u.role_id = r.id
    LEFT JOIN dealers d ON u.dealer_id = d.id
    WHERE $where
    ORDER BY r.role_slug ASC, u.name ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ─── Export to Excel Action ────────
if (isset($_GET['action']) && $_GET['action'] === 'export_excel') {
    $filename = 'Work_Report_' . $fromDate . '_to_' . $toDate . '.xls';
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");

    // Summary counts for totals
    $totalInq = 0; $totalFu = 0; $totalVisits = 0; $totalWon = 0;
    foreach ($rows as $r) {
        $totalInq += (int)$r['inq_added'];
        $totalFu += (int)$r['fu_completed'];
        $totalVisits += (int)$r['visits_done'];
        $totalWon += (int)$r['converted_won'];
    }

    echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
    echo '<head><meta http-equiv="Content-type" content="text/html;charset=utf-8" /></head><body>';
    echo '<h3>Dowera LMS - Employee Work Report</h3>';
    echo '<p><b>Period:</b> ' . date('d M Y', strtotime($fromDate)) . ' to ' . date('d M Y', strtotime($toDate)) . '</p>';
    echo '<table border="1" cellpadding="5">';
    echo '<tr style="background-color: #CC0000; color: #FFFFFF; font-weight: bold;">';
    echo '<th>Employee/Dealer</th>';
    echo '<th>Role</th>';
    echo '<th>Days Present</th>';
    echo '<th>Inquiries Added</th>';
    echo '<th>Follow-ups Completed</th>';
    echo '<th>Visits Done</th>';
    echo '<th>Converted (Won)</th>';
    echo '</tr>';
    
    foreach ($rows as $r) {
        echo '<tr>';
        echo '<td>' . htmlspecialchars($r['name'] . ($r['dealer_name'] ? " (" . $r['dealer_name'] . ")" : "")) . '</td>';
        echo '<td>' . htmlspecialchars($r['role_name']) . '</td>';
        echo '<td align="center">' . $r['days_present'] . '</td>';
        echo '<td align="center">' . $r['inq_added'] . '</td>';
        echo '<td align="center">' . $r['fu_completed'] . '</td>';
        echo '<td align="center">' . $r['visits_done'] . '</td>';
        echo '<td align="center">' . $r['converted_won'] . '</td>';
        echo '</tr>';
    }

    // Totals Row
    echo '<tr style="background-color: #f2f2f2; font-weight: bold;">';
    echo '<td colspan="3" align="right">Overall Totals</td>';
    echo '<td align="center">' . $totalInq . '</td>';
    echo '<td align="center">' . $totalFu . '</td>';
    echo '<td align="center">' . $totalVisits . '</td>';
    echo '<td align="center">' . $totalWon . '</td>';
    echo '</tr>';

    echo '</table>';
    echo '</body></html>';
    exit;
}

// Summary counts for cards
$totalInq = 0; $totalFu = 0; $totalVisits = 0; $totalWon = 0;
foreach ($rows as $r) {
    $totalInq += (int)$r['inq_added'];
    $totalFu += (int)$r['fu_completed'];
    $totalVisits += (int)$r['visits_done'];
    $totalWon += (int)$r['converted_won'];
}

require_once __DIR__ . '/../includes/header.php';
?>

<style>
.report-card {
    transition: all 0.35s cubic-bezier(0.4, 0, 0.2, 1);
    border: 1px solid var(--border);
    border-radius: 20px;
    background: var(--bg-card);
    overflow: hidden;
    position: relative;
    z-index: 1;
}
.report-card::before {
    content: '';
    position: absolute;
    top: 0; left: 0; right: 0; height: 4px;
    border-radius: 20px 20px 0 0;
    z-index: 2;
}
.card-red::before { background: linear-gradient(90deg, #ff4d4d, #cc0000); }
.card-amber::before { background: linear-gradient(90deg, #fbbf24, #f59e0b); }
.card-blue::before { background: linear-gradient(90deg, #60a5fa, #2563eb); }
.card-success::before { background: linear-gradient(90deg, #4ade80, #16a34a); }

.report-card:hover {
    transform: translateY(-8px);
    box-shadow: 0 15px 35px rgba(0,0,0,0.12);
}
.stat-icon-blob {
    width: 54px; height: 54px;
    border-radius: 16px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1.6rem;
    position: relative;
}
.stat-icon-blob::after {
    content: '';
    position: absolute;
    inset: -3px;
    border-radius: 18px;
    background: currentColor;
    opacity: 0.1;
    z-index: -1;
}

.stat-pill {
    padding: 6px 14px;
    border-radius: 12px;
    font-size: 0.8rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid rgba(0,0,0,0.05);
}
.pill-inq { background: rgba(204, 0, 0, 0.08); color: #CC0000; }
.pill-fu { background: rgba(245, 158, 11, 0.08); color: #f59e0b; }
.pill-visit { background: rgba(37, 99, 235, 0.08); color: #2563eb; }
.pill-won { background: rgba(22, 163, 74, 0.08); color: #16a34a; }

.filter-bar {
    background: var(--bg-card);
    padding: 1.25rem;
    border-radius: 18px;
    border: 1px solid var(--border);
    margin-bottom: 2rem;
    box-shadow: 0 4px 15px rgba(0,0,0,0.03);
}

.user-row {
    transition: background 0.2s;
}
.user-row:hover { background-color: rgba(204, 0, 0, 0.02) !important; }

.dataTables_wrapper .dataTables_filter { display: none; } /* We use our own search box */

@media print {
    /* Hide everything that's not the main report */
    .lms-sidebar, .lms-topbar, .filter-bar, .page-header, .topbar-btn, .btn, .lms-card-header .badge,
    .row.g-3.mb-4, /* Hide top summary cards in print */
    .dataTables_info, .dataTables_paginate { /* Hide pagination elements in print */
        display: none !important; 
    }
    
    .lms-main { margin: 0 !important; padding: 0 !important; background: #fff !important; }
    .lms-content { padding: 0 !important; }
    .page-header { margin-bottom: 0 !important; }
    
    /* Professional Layout */
    body { background: #fff !important; color: #000 !important; font-size: 10pt; } /* Reduced font size slightly */
    .report-card { 
        box-shadow: none !important; 
        border: 1px solid #000 !important; 
        background: #fff !important;
        margin-bottom: 10px !important;
        page-break-inside: avoid;
    }
    .report-card::before { display: none !important; }
    .stat-icon-blob { border: 1px solid #eee !important; background: transparent !important; color: #000 !important; }
    .stat-pill { border: 1px solid #000 !important; color: #000 !important; background: transparent !important; }

    /* Print Header - Only shows in print */
    .print-header {
        display: block !important;
        margin-bottom: 20px;
        border-bottom: 2px solid #000;
        padding-bottom: 15px;
    }
    .print-footer {
        display: block !important;
        margin-top: 30px;
        font-size: 9pt;
    }

    table { width: 100% !important; border-collapse: collapse !important; margin-top: 10px; }
    th, td { border: 1px solid #000 !important; padding: 6px 8px !important; font-size: 9pt; }
    .lms-card { box-shadow: none !important; border: none !important; }
    .lms-card-title { font-size: 14pt !important; font-weight: bold !important; margin-bottom: 5px !important; }
    
    .user-row { page-break-inside: avoid; }
    tr { page-break-inside: avoid; }
}

/* Hide print elements by default in browser */
.print-header, .print-footer { display: none; }
</style>

<!-- Print-Only Header -->
<div class="print-header">
    <div class="d-flex justify-content-between align-items-center">
        <div>
            <h1 class="mb-0" style="font-weight:900; letter-spacing:-1px;">DOWERA SYSTEMS</h1>
            <p class="mb-0 text-muted">Daily Activity & Performance Report</p>
        </div>
        <div class="text-end">
            <h4 class="mb-0">BUSINESS REPORT</h4>
            <p class="mb-0">Run Date: <?= date('d M Y, h:i A') ?></p>
        </div>
    </div>
    <hr class="my-3">
    <div class="row small">
        <div class="col-6">
            <strong>Report Period:</strong> <?= date('d M Y', strtotime($fromDate)) ?> to <?= date('d M Y', strtotime($toDate)) ?>
        </div>
        <div class="col-6 text-end">
            <strong>Generated By:</strong> <?= htmlspecialchars($_SESSION['name'] ?? 'System Admin') ?>
        </div>
    </div>
</div>

<div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <div>
        <h2 class="mb-0 fw-800">EOD Work Report</h2>
        <div class="page-breadcrumb">Reports / <span class="text-primary fw-600">Employee Activity</span></div>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-primary shadow-sm px-3" onclick="exportToExcel()">
            <i class="bi bi-file-earmark-excel me-1"></i> Excel
        </button>
        <button class="btn btn-outline-dark shadow-sm px-3" onclick="window.print()">
            <i class="bi bi-printer me-1"></i> Print
        </button>
    </div>
</div>

<!-- Filter Section -->
<div class="filter-bar">
    <form method="get" id="filterForm" class="row g-3 align-items-end">
        <div class="col-md-3">
            <label class="form-label small fw-bold text-muted text-uppercase mb-1"><i class="bi bi-calendar-event me-1"></i> From Date</label>
            <input type="date" name="from_date" class="form-control" value="<?= htmlspecialchars($fromDate) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-bold text-muted text-uppercase mb-1"><i class="bi bi-calendar-check me-1"></i> To Date</label>
            <input type="date" name="to_date" class="form-control" value="<?= htmlspecialchars($toDate) ?>">
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-bold text-muted text-uppercase mb-1"><i class="bi bi-search me-1"></i> Search Employees</label>
            <div class="input-group">
                <span class="input-group-text bg-light border-end-0"><i class="bi bi-funnel"></i></span>
                <input type="text" id="reportSearch" class="form-control border-start-0" placeholder="Filter by name, role or dealer...">
            </div>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-primary w-100 flex-grow-1 shadow-sm">
                <i class="bi bi-filter me-1"></i> Filter
            </button>
            <a href="reports.php" class="btn btn-light border" title="Reset Filters"><i class="bi bi-arrow-counterclockwise"></i></a>
        </div>
    </form>
</div>

<!-- Stats Summary -->
<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="report-card card-red p-4 d-flex align-items-center gap-3">
            <div class="stat-icon-blob text-red bg-red-subtle">
                <i class="bi bi-diagram-3-fill"></i>
            </div>
            <div>
                <div class="text-muted small fw-bold text-uppercase" style="letter-spacing:0.5px">Inquiries</div>
                <div class="h3 mb-0 fw-900"><?= number_format($totalInq) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="report-card card-amber p-4 d-flex align-items-center gap-3">
            <div class="stat-icon-blob text-amber bg-amber-subtle">
                <i class="bi bi-telephone-fill"></i>
            </div>
            <div>
                <div class="text-muted small fw-bold text-uppercase" style="letter-spacing:0.5px">Follow-ups</div>
                <div class="h3 mb-0 fw-900"><?= number_format($totalFu) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="report-card card-blue p-4 d-flex align-items-center gap-3">
            <div class="stat-icon-blob text-blue bg-blue-subtle">
                <i class="bi bi-geo-alt-fill"></i>
            </div>
            <div>
                <div class="text-muted small fw-bold text-uppercase" style="letter-spacing:0.5px">Visits</div>
                <div class="h3 mb-0 fw-900"><?= number_format($totalVisits) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="report-card card-success p-4 d-flex align-items-center gap-3">
            <div class="stat-icon-blob text-success bg-success-subtle">
                <i class="bi bi-trophy-fill"></i>
            </div>
            <div>
                <div class="text-muted small fw-bold text-uppercase" style="letter-spacing:0.5px">Won</div>
                <div class="h3 mb-0 fw-900"><?= number_format($totalWon) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Detail Table -->
<div class="lms-card shadow-sm border-0">
    <div class="lms-card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
        <div class="lms-card-title fw-bold text-dark">
            <i class="bi bi-table me-2 text-primary"></i> 
            Activity Results For: <span class="text-primary"><?= date('d M Y', strtotime($fromDate)) ?></span> 
            <?php if($fromDate != $toDate): ?> to <span class="text-primary"><?= date('d M Y', strtotime($toDate)) ?></span><?php endif; ?>
        </div>
        <div class="badge bg-light text-muted border px-3 py-2 rounded-pill"><?= count($rows) ?> Staff Members</div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 no-datatable" id="reportsTable">
            <thead>
                <tr class="bg-light">
                    <th class="ps-4">Employee Details</th>
                    <th>Role</th>
                    <th class="text-center">Attendance</th>
                    <th class="text-center">Inq.</th>
                    <th class="text-center">FU</th>
                    <th class="text-center">Visits</th>
                    <th class="text-center">Won</th>

                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $idx => $r): ?>
                <tr class="user-row">
                    <td class="ps-4">
                        <div class="d-flex align-items-center staff-handle" style="cursor:pointer;" 
                             data-user-id="<?= $r['id'] ?>" data-name="<?= htmlspecialchars($r['name']) ?>">
                            <div class="rounded-circle bg-light border me-3 shadow-sm" style="width: 44px; height: 44px; overflow: hidden; flex-shrink: 0;">
                                <?php if ($r['profile_photo']): ?>
                                    <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($r['profile_photo']) ?>" class="w-100 h-100 object-fit-cover">
                                <?php else: ?>
                                    <div class="w-100 h-100 d-flex align-items-center justify-content-center text-primary-dark fw-bold"><?= strtoupper(substr($r['name'],0,1)) ?></div>
                                <?php endif; ?>
                            </div>
                            <div>
                                <div class="fw-700 text-dark mb-0"><?= htmlspecialchars($r['name']) ?></div>
                                <?php if ($r['dealer_name']): ?>
                                    <div class="text-muted small" style="font-size:0.75rem;"><i class="bi bi-shop-window me-1"></i><?= htmlspecialchars($r['dealer_name']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td>
                        <span class="badge bg-light text-dark fw-600 border" style="font-size: 0.72rem;"><?= htmlspecialchars($r['role_name']) ?></span>
                    </td>
                    <td class="text-center">
                        <div class="fw-bold text-dark"><?= $r['days_present'] ?> Days</div>
                        <div class="small text-muted" style="font-size:0.65rem;">Attendance</div>
                    </td>
                    <td class="text-center">
                        <?php if ($r['inq_added'] > 0): ?>
                            <span class="stat-pill pill-inq"><?= $r['inq_added'] ?> <i class="bi bi-plus-lg"></i></span>
                        <?php else: ?>
                            <span class="text-faint fw-800">0</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">
                        <?php if ($r['fu_completed'] > 0): ?>
                            <span class="stat-pill pill-fu"><?= $r['fu_completed'] ?> <i class="bi bi-telephone-outbound"></i></span>
                        <?php else: ?>
                            <span class="text-faint fw-800">0</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">
                        <?php if ($r['visits_done'] > 0): ?>
                            <span class="stat-pill pill-visit"><?= $r['visits_done'] ?> <i class="bi bi-geo-alt"></i></span>
                        <?php else: ?>
                            <span class="text-faint fw-800">0</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">
                        <?php if ($r['converted_won'] > 0): ?>
                            <span class="stat-pill pill-won"><?= $r['converted_won'] ?> <i class="bi bi-trophy"></i></span>
                        <?php else: ?>
                            <span class="text-faint fw-800">0</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Detailed Work Modal -->
<div class="modal fade" id="workDetailModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 24px; overflow: hidden;">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title fw-bold" id="detailModalTitle">Activity Report</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4" id="detailModalBody">
                <!-- Content loaded via AJAX -->
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary px-4 rounded-pill" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- jQuery (Required for DataTables) -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Initialize DataTable
    const table = $('#reportsTable').DataTable({
        pageLength: 25,
        ordering: true,
        info: true,
        responsive: true,
        dom: 'rtip', // Hide default filter
        language: {
            emptyTable: "No activity data found for the selected range."
        }
    });

    // Custom Search
    $('#reportSearch').on('keyup', function() {
        table.search(this.value).draw();
    });

    const detailModalEl = document.getElementById('workDetailModal');
    if (!detailModalEl) return;
    
    const modal = new bootstrap.Modal(detailModalEl);
    const body = document.getElementById('detailModalBody');
    const title = document.getElementById('detailModalTitle');

    document.querySelectorAll('.staff-handle').forEach(row => {
        row.addEventListener('click', function() {
            const uid = this.dataset.userId;
            const name = this.dataset.name;
            const from = '<?= $fromDate ?>';
            const to = '<?= $toDate ?>';
            
            title.innerHTML = `<i class="bi bi-person-badge me-2"></i> <span class="fw-800">${name}</span> - Activity Log`;
            body.innerHTML = `
                <div class="text-center py-5">
                    <div class="spinner-grow text-primary" style="width: 3rem; height: 3rem;" role="status"></div>
                    <div class="mt-3 text-muted fw-bold">Fetching records...</div>
                </div>`;
            modal.show();

            fetch(`reports.php?action=get_user_details&user_id=${uid}&from_date=${from}&to_date=${to}`)
                .then(r => r.text())
                .then(html => {
                    body.innerHTML = html;
                })
                .catch(err => {
                    body.innerHTML = `<div class="alert alert-danger rounded-4">Error loading report details. Please try again.</div>`;
                });
        });
    });
});

function exportToExcel() {
    const from = '<?= $fromDate ?>';
    const to = '<?= $toDate ?>';
    window.location.href = `reports.php?action=export_excel&from_date=${from}&to_date=${to}`;
}
</script>

<!-- Print-Only Footer / Approval Section -->
<div class="print-footer mt-5 pt-4">
    <div class="row text-center mt-5 pt-5">
        <div class="col-4">
            <div style="border-top: 2px solid #000; padding-top: 10px;">
                <p class="mb-0 fw-bold">Employee Signature</p>
                <p class="small text-muted">Date: ____/____/20__</p>
            </div>
        </div>
        <div class="col-4">
            <!-- Empty space for middle filler -->
        </div>
        <div class="col-4">
            <div style="border-top: 2px solid #000; padding-top: 10px;">
                <p class="mb-0 fw-bold">Manager Approval</p>
                <p class="small text-muted">Dowera Systems - HR Dept</p>
            </div>
        </div>
    </div>
    
    <div class="row mt-5 pt-3">
        <div class="col-12 text-center text-muted small border-top pt-3 mt-4">
            <p>This is a system-generated document from Dowera Lead Management System. All records are electronically tracked.</p>
            <p><strong>Page 1 of 1</strong></p>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
