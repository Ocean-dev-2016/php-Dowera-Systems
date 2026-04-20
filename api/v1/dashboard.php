<?php
/**
 * Dowera API v1 — Dashboard
 * Methods: GET
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=stats (default) : Returns dashboard statistics
 * - action=recent_inquiries : Returns recent inquiries
 * - action=pending_followups : Returns pending follow-ups
 * - action=status_counts : Returns inquiry status counts
 * - action=lead_type_split : Returns lead type distribution
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET');

$user = validateApiToken($pdo);

// Require attendance check
apiRequireAttendance($pdo, $user, 'dashboard');

apiRequirePermission($pdo, $user, 'dashboard', 'view');

function dashboardInput(): array {
    return apiRequestData();
}

$action = (string)((dashboardInput()['action'] ?? null) ?? ($_GET['action'] ?? 'stats'));
$roleSlug = (string)($user['role_slug'] ?? '');
$userId = (int)($user['id'] ?? 0);

// Check if user is manager (super_admin, admin, or has any view_all right)
// For dashboard simplification, we'll check if they have view_all on inquiries
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'inquiries', 'view_all'));

try {

    // ═══════════════════════════════════════════════════════════
    // ACTION: stats - Get all dashboard statistics
    // ═══════════════════════════════════════════════════════════
    if ($action === 'stats') {

        // Build WHERE clause based on role
        $masterWhere = $isManager ? "WHERE is_active=1" : "WHERE is_active=1 AND (assigned_to = ? OR created_by = ?)";
        $params = $isManager ? [] : [$userId, $userId];

        // Status counts — Filtered by Active statuses in master
        $statusMaster = $pdo->query("SELECT status_name FROM inquiry_statuses WHERE type='Inquiry' AND is_active=1 ORDER BY display_order ASC")->fetchAll(PDO::FETCH_COLUMN);

        $statusCountsSql = "SELECT status, COUNT(*) as cnt FROM inquiries WHERE is_active=1";
        if (!$isManager) $statusCountsSql .= " AND (assigned_to = ? OR created_by = ?)";
        $statusCountsSql .= " GROUP BY status";

        $statusStmt = $pdo->prepare($statusCountsSql);
        if (!$isManager) $statusStmt->execute([$userId, $userId]);
        else $statusStmt->execute();

        $rawCounts = $statusStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $statusCounts = [];
        foreach ($statusMaster as $smName) {
            $statusCounts[$smName] = (int)($rawCounts[$smName] ?? 0);
        }
        $totalInquiries = array_sum($statusCounts);

        // Master counts
        $totalDealers = 0;
        $totalArchitects = 0;
        $totalCustomers = 0;

        if ($isManager) {
            $totalDealers = (int)$pdo->query("SELECT COUNT(*) FROM dealers WHERE is_active=1")->fetchColumn();
            $totalArchitects = (int)$pdo->query("SELECT COUNT(*) FROM architects WHERE is_active=1")->fetchColumn();
            $totalCustomers = (int)$pdo->query("SELECT COUNT(*) FROM customers WHERE is_active=1")->fetchColumn();
        } else {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM dealers WHERE is_active=1 AND (assigned_to=? OR created_by=?)");
            $stmt->execute([$userId, $userId]);
            $totalDealers = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM architects WHERE is_active=1 AND (assigned_to=? OR created_by=?)");
            $stmt->execute([$userId, $userId]);
            $totalArchitects = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers WHERE is_active=1 AND (assigned_to=? OR created_by=?)");
            $stmt->execute([$userId, $userId]);
            $totalCustomers = (int)$stmt->fetchColumn();
        }

        // Pending followups
        $fuWhere = "WHERE f.status IN ('Scheduled','Rescheduled') AND f.followup_date <= CURDATE() AND i.is_active = 1";
        if (!$isManager) $fuWhere .= " AND (i.assigned_to = ? OR i.created_by = ?)";

        $fuSql = "SELECT COUNT(*) FROM followups f JOIN inquiries i ON f.inquiry_id = i.id $fuWhere";
        $fuStmt = $pdo->prepare($fuSql);
        if (!$isManager) $fuStmt->execute([$userId, $userId]);
        else $fuStmt->execute();
        $pendingFollowups = (int)$fuStmt->fetchColumn();

        // Today's visits
        $todayVisits = (int)$pdo->query("SELECT COUNT(*) FROM visits WHERE DATE(visit_start_date) = CURDATE()")->fetchColumn();

        // Today's attendance
        $todayPresent = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_in_date = CURDATE() AND status='Present'")->fetchColumn();

        // Lead type split
        $typeSql = "SELECT lead_type, COUNT(*) as cnt FROM inquiries WHERE is_active=1";
        if (!$isManager) $typeSql .= " AND (assigned_to = ? OR created_by = ?)";
        $typeSql .= " GROUP BY lead_type";

        $typeStmt = $pdo->prepare($typeSql);
        if (!$isManager) $typeStmt->execute([$userId, $userId]);
        else $typeStmt->execute();

        $byType = ['Dealer' => 0, 'Architect' => 0, 'Customer' => 0];
        foreach ($typeStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($byType[$row['lead_type']])) {
                $byType[$row['lead_type']] = (int)$row['cnt'];
            }
        }

        // "New this week" count — matches pages/dashboard.php logic
        $newThisWeek = ($statusCounts['New Lead'] ?? 0) + ($statusCounts['New'] ?? 0);

        // Won inquiries count
        $wonInquiries = $statusCounts['Won'] ?? 0;

        apiJson(200, 'Dashboard stats fetched', [
            'total_inquiries'  => $totalInquiries,
            'status_counts'    => (object)$statusCounts,
            'lead_type_split'  => $byType,
            'inquiry_followUp_data' => [
                [
                    'name'  => 'Total Inquiry',
                    'count' => (string)$totalInquiries,
                    'des'   => $newThisWeek . ' new this week',
                ],
                [
                    'name'  => 'Pending Follow-ups',
                    'count' => (string)$pendingFollowups,
                    'des'   => $pendingFollowups > 0 ? 'Needs attention' : 'All clear!',
                ],
                [
                    'name'  => 'Won Inquiries',
                    'count' => (string)$wonInquiries,
                    'des'   => 'Successfully closed',
                ],
                [
                    'name'  => 'Today\'s Visits',
                    'count' => (string)$todayVisits,
                    'des'   => 'Scheduled for today',
                ],
            ],
            'lead_type_data' => [
                [
                    'name'  => 'Active Dealers',
                    'count' => (string)$totalDealers,
                ],
                [
                    'name'  => 'Architects',
                    'count' => (string)$totalArchitects,
                ],
                [
                    'name'  => 'Customers',
                    'count' => (string)$totalCustomers,
                ],
            ],
            'current_time' => date('Y-m-d H:i:s'),
        ], 200);
    }

    // ═══════════════════════════════════════════════════════════
    // ACTION: status_counts - Get inquiry status counts
    // ═══════════════════════════════════════════════════════════
    if ($action === 'status_counts') {

        $statusMaster = $pdo->query("SELECT status_name FROM inquiry_statuses WHERE type='Inquiry' AND is_active=1 ORDER BY display_order ASC")->fetchAll(PDO::FETCH_COLUMN);

        $statusCountsSql = "SELECT status, COUNT(*) as cnt FROM inquiries WHERE is_active=1";
        if (!$isManager) $statusCountsSql .= " AND (assigned_to = ? OR created_by = ?)";
        $statusCountsSql .= " GROUP BY status";

        $statusStmt = $pdo->prepare($statusCountsSql);
        if (!$isManager) $statusStmt->execute([$userId, $userId]);
        else $statusStmt->execute();

        $rawCounts = $statusStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $statusCounts = [];
        foreach ($statusMaster as $smName) {
            $statusCounts[$smName] = (int)($rawCounts[$smName] ?? 0);
        }

        apiJson(200, 'Status counts fetched', [
            'status_counts' => (object)$statusCounts,
            'total' => array_sum($statusCounts),
        ], 200);
    }

    // ═══════════════════════════════════════════════════════════
    // ACTION: recent_inquiries - Get recent inquiries
    // ═══════════════════════════════════════════════════════════
    if ($action === 'recent_inquiries') {

        $limit = (int)($_GET['limit'] ?? 8);
        if ($limit < 1) $limit = 8;
        if ($limit > 50) $limit = 50;

        $recentWhere = "WHERE i.is_active = 1";
        if (!$isManager) $recentWhere .= " AND (i.assigned_to = ? OR i.created_by = ?)";

        $sql = "
            SELECT i.*,
                d.dealer_name, a.architect_name, c.customer_name,
                u.name AS assigned_name, src.source_name
            FROM inquiries i
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN users u ON i.assigned_to = u.id
            LEFT JOIN inquiry_sources src ON i.source_id = src.id
            $recentWhere
            ORDER BY i.created_at DESC
            LIMIT $limit
        ";

        $stmt = $pdo->prepare($sql);
        if (!$isManager) $stmt->execute([$userId, $userId]);
        else $stmt->execute();

        $inquiries = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $leadName = match($r['lead_type']) {
                'Dealer' => $r['dealer_name'] ?? '',
                'Architect' => $r['architect_name'] ?? '',
                'Customer' => $r['customer_name'] ?? '',
                default => ''
            };

            $inquiries[] = [
                'id' => (int)$r['id'],
                'inquiry_no' => (string)$r['inquiry_no'],
                'lead_type' => (string)$r['lead_type'],
                'lead_name' => (string)$leadName,
                'source_name' => (string)($r['source_name'] ?? ''),
                'status' => (string)$r['status'],
                'priority' => (string)$r['priority'],
                'assigned_to' => (int)($r['assigned_to'] ?? 0),
                'assigned_name' => (string)($r['assigned_name'] ?? ''),
                'created_at' => (string)$r['created_at'],
            ];
        }

        apiJson(200, 'Recent inquiries fetched', [
            'items' => $inquiries,
            'count' => count($inquiries),
        ], 200);
    }

    // ═══════════════════════════════════════════════════════════
    // ACTION: pending_followups - Get pending follow-ups
    // ═══════════════════════════════════════════════════════════
    if ($action === 'pending_followups') {

        $limit = (int)($_GET['limit'] ?? 8);
        if ($limit < 1) $limit = 8;
        if ($limit > 50) $limit = 50;

        $upFuWhere = "WHERE f.status IN ('Scheduled','Rescheduled') AND f.followup_date <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)";
        if (!$isManager) $upFuWhere .= " AND (i.assigned_to = ? OR i.created_by = ?)";

        $sql = "
            SELECT f.*, i.inquiry_no, i.lead_type, u.name AS done_by_name
            FROM followups f
            JOIN inquiries i ON f.inquiry_id = i.id
            LEFT JOIN users u ON f.done_by = u.id
            $upFuWhere
            ORDER BY f.followup_date ASC
            LIMIT $limit
        ";

        $stmt = $pdo->prepare($sql);
        if (!$isManager) $stmt->execute([$userId, $userId]);
        else $stmt->execute();

        $followups = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fuDate = new DateTime($r['followup_date']);
            $today = new DateTime(date('Y-m-d'));
            $diff = (int)$today->diff($fuDate)->format('%r%a');

            $urgency = $diff < 0 ? 'overdue' : ($diff === 0 ? 'today' : 'upcoming');

            $followups[] = [
                'id' => (int)$r['id'],
                'inquiry_id' => (int)$r['inquiry_id'],
                'inquiry_no' => (string)$r['inquiry_no'],
                'followup_date' => (string)$r['followup_date'],
                'followup_time' => (string)($r['followup_time'] ?? ''),
                'followup_type' => (string)$r['followup_type'],
                'remarks' => (string)($r['remarks'] ?? ''),
                'status' => (string)$r['status'],
                'done_by' => (int)($r['done_by'] ?? 0),
                'done_by_name' => (string)($r['done_by_name'] ?? ''),
                'urgency' => $urgency,
                'days_diff' => $diff,
            ];
        }

        apiJson(200, 'Pending followups fetched', [
            'items' => $followups,
            'count' => count($followups),
        ], 200);
    }

    // ═══════════════════════════════════════════════════════════
    // ACTION: lead_type_split - Get lead type distribution
    // ═══════════════════════════════════════════════════════════
    if ($action === 'lead_type_split') {

        $typeSql = "SELECT lead_type, COUNT(*) as cnt FROM inquiries WHERE is_active=1";
        if (!$isManager) $typeSql .= " AND (assigned_to = ? OR created_by = ?)";
        $typeSql .= " GROUP BY lead_type";

        $typeStmt = $pdo->prepare($typeSql);
        if (!$isManager) $typeStmt->execute([$userId, $userId]);
        else $typeStmt->execute();

        $byType = [];
        $total = 0;
        foreach ($typeStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $count = (int)$row['cnt'];
            $byType[$row['lead_type']] = $count;
            $total += $count;
        }

        // Calculate percentages
        $withPercentages = [];
        foreach ($byType as $type => $count) {
            $withPercentages[] = [
                'type' => $type,
                'count' => $count,
                'percentage' => $total > 0 ? round(($count / $total) * 100, 2) : 0,
            ];
        }

        apiJson(200, 'Lead type split fetched', [
            'items' => $withPercentages,
            'total' => $total,
        ], 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', ['error' => $e->getMessage()], 500);
}
