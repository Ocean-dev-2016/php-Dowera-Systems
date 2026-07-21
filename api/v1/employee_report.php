<?php
/**
 * Employee Report API
 * Returns employee activity metrics and work report details within a specified date range.
 * 
 * Query Params:
 *   - from_date: Start date (default: Y-m-d)
 *   - to_date: End date (default: from_date)
 *   - q: Search string for employee name, role, or dealer
 *   - page: Page number (default: 1)
 *   - per_page: Items per page (default: 20, max: 50)
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

// Authenticate via token
$user = validateApiToken($pdo);
apiRequirePermission($pdo, $user, 'reports', 'view');

// Retrieve inputs (supports GET query params, POST form-data, and POST JSON body)
$input = array_merge($_GET, apiRequestData());

$rawFromDate = !empty($input['from_date']) ? trim((string) $input['from_date']) : null;
$rawToDate = !empty($input['to_date']) ? trim((string) $input['to_date']) : null;

$rawUserId = $input['user_id'] ?? $input['employee_id'] ?? null;
$userId = is_numeric($rawUserId) ? (int) $rawUserId : 0;
$action = (string) ($input['action'] ?? '');
$search = trim((string) ($input['q'] ?? ''));

// If dates are not provided, auto-detect the date range of user's latest activity or default to current date
$fromDate = $rawFromDate;
$toDate = $rawToDate;

if ($fromDate === null || $toDate === null) {
    if ($userId > 0) {
        $maxDateStmt = $pdo->prepare("
            SELECT MAX(d) as max_date, MIN(d) as min_date FROM (
                SELECT DATE(created_at) as d FROM inquiries WHERE created_by = ?
                UNION
                SELECT DATE(updated_at) as d FROM followups WHERE done_by = ? AND status = 'Completed'
                UNION
                SELECT DATE(visit_start_date) as d FROM visits WHERE created_by = ?
                UNION
                SELECT attendance_in_date as d FROM attendance WHERE user_id = ?
            ) t
        ");
        $maxDateStmt->execute([$userId, $userId, $userId, $userId]);
        $dateRow = $maxDateStmt->fetch(PDO::FETCH_ASSOC);
        $detectedDate = $dateRow['max_date'] ?? date('Y-m-d');
        if ($fromDate === null)
            $fromDate = $dateRow['min_date'] ?? $detectedDate;
        if ($toDate === null)
            $toDate = $detectedDate;
    } else {
        if ($fromDate === null)
            $fromDate = date('Y-m-d');
        if ($toDate === null)
            $toDate = $fromDate;
    }
}

$roleSlug = (string) ($user['role_slug'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');

// Route to individual employee activity drilldown details if user_id/employee_id is passed OR action is get_user_details/details=1
$showDetails = ($userId > 0 || $action === 'get_user_details' || isset($input['details']));
if ($showDetails) {
    if ($userId <= 0) {
        apiJson(400, 'Invalid user_id parameter. Must be a valid numeric ID.', new stdClass(), 400);
    }

    // Role access restriction check
    if ($roleSlug === 'dealer' && isset($user['dealer_id'])) {
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND (id = ? OR dealer_id = ?)");
        $checkStmt->execute([$userId, $user['id'], $user['dealer_id']]);
        if (!$checkStmt->fetch()) {
            apiJson(403, 'Permission denied to view this employee report', new stdClass(), 403);
        }
    } elseif (!$isManager && $userId !== (int) $user['id']) {
        apiJson(403, 'Permission denied to view other employee reports', new stdClass(), 403);
    }

    try {
        // Fetch target employee profile
        $userStmt = $pdo->prepare("
            SELECT u.id, u.name, u.profile_photo, r.role_name, r.role_slug, d.dealer_name
            FROM users u
            JOIN roles r ON u.role_id = r.id
            LEFT JOIN dealers d ON u.dealer_id = d.id
            WHERE u.id = ? AND u.is_active = 1
        ");
        $userStmt->execute([$userId]);
        $targetUser = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (!$targetUser) {
            apiJson(404, 'Employee not found', new stdClass(), 404);
        }

        // 1. Inquiries Added
        $inqStmt = $pdo->prepare("
            SELECT id, inquiry_no, lead_type, status, created_at 
            FROM inquiries 
            WHERE created_by = ? AND DATE(created_at) BETWEEN ? AND ? 
            ORDER BY created_at DESC
        ");
        $inqStmt->execute([$userId, $fromDate, $toDate]);
        $inquiriesAdded = array_map(function ($i) {
            return [
                'id' => (int) $i['id'],
                'inquiry_no' => (string) ($i['inquiry_no'] ?? ''),
                'lead_type' => (string) ($i['lead_type'] ?? ''),
                'status' => (string) ($i['status'] ?? ''),
                'created_at' => (string) ($i['created_at'] ?? '')
            ];
        }, $inqStmt->fetchAll(PDO::FETCH_ASSOC));

        // 2. Follow-ups Completed
        $fuStmt = $pdo->prepare("
            SELECT f.id, f.inquiry_id, f.followup_type, f.remarks, f.followup_date, f.status, f.updated_at, i.inquiry_no 
            FROM followups f 
            JOIN inquiries i ON f.inquiry_id = i.id 
            WHERE f.done_by = ? AND f.status = 'Completed' AND (DATE(f.updated_at) BETWEEN ? AND ? OR f.followup_date BETWEEN ? AND ?) 
            ORDER BY f.updated_at DESC
        ");
        $fuStmt->execute([$userId, $fromDate, $toDate, $fromDate, $toDate]);
        $followupsCompleted = array_map(function ($f) {
            return [
                'id' => (int) $f['id'],
                'inquiry_id' => (int) $f['inquiry_id'],
                'inquiry_no' => (string) ($f['inquiry_no'] ?? ''),
                'followup_type' => (string) ($f['followup_type'] ?? ''),
                'remarks' => (string) ($f['remarks'] ?? ''),
                'followup_date' => (string) ($f['followup_date'] ?? ''),
                'status' => (string) ($f['status'] ?? ''),
                'updated_at' => (string) ($f['updated_at'] ?? '')
            ];
        }, $fuStmt->fetchAll(PDO::FETCH_ASSOC));

        // 3. Visits Done
        $visStmt = $pdo->prepare("
            SELECT v.id, v.inquiry_id, v.visit_start_date, v.remarks, 
                   i.inquiry_no, 
                   COALESCE(c.customer_name, i.basic_customer_name, '') as client_name
            FROM visits v
            LEFT JOIN inquiries i ON v.inquiry_id = i.id
            LEFT JOIN customers c ON v.customer_id = c.id
            WHERE v.created_by = ? AND DATE(v.visit_start_date) BETWEEN ? AND ?
            ORDER BY v.visit_start_date DESC
        ");
        $visStmt->execute([$userId, $fromDate, $toDate]);
        $visitsDone = array_map(function ($v) {
            return [
                'id' => (int) $v['id'],
                'inquiry_id' => (int) ($v['inquiry_id'] ?? 0),
                'inquiry_no' => (string) ($v['inquiry_no'] ?? ''),
                'client_name' => (string) ($v['client_name'] ?? ''),
                'visit_start_date' => (string) ($v['visit_start_date'] ?? ''),
                'remarks' => (string) ($v['remarks'] ?? '')
            ];
        }, $visStmt->fetchAll(PDO::FETCH_ASSOC));

        // 4. Converted (Status marked Won in range)
        $convStmt = $pdo->prepare("
            SELECT id, inquiry_no, lead_type, updated_at 
            FROM inquiries 
            WHERE (assigned_to = ? OR created_by = ?) AND status = 'Won' AND DATE(updated_at) BETWEEN ? AND ? 
            ORDER BY updated_at DESC
        ");
        $convStmt->execute([$userId, $userId, $fromDate, $toDate]);
        $convertedWon = array_map(function ($c) {
            return [
                'id' => (int) $c['id'],
                'inquiry_no' => (string) ($c['inquiry_no'] ?? ''),
                'lead_type' => (string) ($c['lead_type'] ?? ''),
                'updated_at' => (string) ($c['updated_at'] ?? '')
            ];
        }, $convStmt->fetchAll(PDO::FETCH_ASSOC));

        $photo = (string) ($targetUser['profile_photo'] ?? '');

        apiJson(200, 'Employee activity details fetched successfully', [
            'user' => [
                'id' => (int) $targetUser['id'],
                'name' => (string) ($targetUser['name'] ?? ''),
                'role_name' => (string) ($targetUser['role_name'] ?? ''),
                'role_slug' => (string) ($targetUser['role_slug'] ?? ''),
                'dealer_name' => (string) ($targetUser['dealer_name'] ?? ''),
                'profile_photo' => $photo !== '' ? BASE_URL . 'assets/uploads/profiles/' . $photo : ''
            ],
            'period' => [
                'from_date' => $fromDate,
                'to_date' => $toDate
            ],
            'summary' => [
                'inquiries_added_count' => count($inquiriesAdded),
                'followups_completed_count' => count($followupsCompleted),
                'visits_done_count' => count($visitsDone),
                'converted_won_count' => count($convertedWon)
            ],
            'inquiries_added' => $inquiriesAdded,
            'followups_completed' => $followupsCompleted,
            'visits_done' => $visitsDone,
            'converted_won' => $convertedWon
        ], 200);

    } catch (PDOException $e) {
        apiJson(500, 'Database error: ' . $e->getMessage(), new stdClass(), 500);
    }
}

// Pagination parameters
$page = max(1, (int) ($input['page'] ?? 1));
$perPage = (int) ($input['per_page'] ?? 20);
if ($perPage < 1)
    $perPage = 20;
if ($perPage > 50)
    $perPage = 50;
$offset = ($page - 1) * $perPage;

// Base WHERE condition - filter active users and exclude Dealer role
$where = "u.is_active = 1 AND r.role_slug != 'dealer'";
$params = [];

// Apply role restrictions
if ($roleSlug === 'dealer' && isset($user['dealer_id'])) {
    $where .= " AND (u.id = ? OR u.dealer_id = ?)";
    $params[] = (int) $user['id'];
    $params[] = (int) $user['dealer_id'];
} elseif (!$isManager) {
    // Non-managers see only themselves
    $where .= " AND u.id = ?";
    $params[] = (int) $user['id'];
}

// Filter by specific user_id / employee_id if provided in list request
$filterUserId = (int) ($input['user_id'] ?? $input['employee_id'] ?? 0);
if ($filterUserId > 0) {
    $where .= " AND u.id = ?";
    $params[] = $filterUserId;
}

// Apply search filter if query is provided
if ($search !== '') {
    $where .= " AND (u.name LIKE ? OR r.role_name LIKE ? OR d.dealer_name LIKE ?)";
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}

// By default, filter employees who have work/activity or attendance in the date range unless include_all=1 is passed
$includeAll = isset($input['include_all']) && ($input['include_all'] == 1 || $input['include_all'] === 'true');
if (!$includeAll) {
    $where .= " AND (
        EXISTS (SELECT 1 FROM inquiries WHERE created_by = u.id AND DATE(created_at) BETWEEN ? AND ?) OR
        EXISTS (SELECT 1 FROM followups WHERE done_by = u.id AND status = 'Completed' AND DATE(updated_at) BETWEEN ? AND ?) OR
        EXISTS (SELECT 1 FROM visits WHERE created_by = u.id AND DATE(visit_start_date) BETWEEN ? AND ?) OR
        EXISTS (SELECT 1 FROM inquiries WHERE (assigned_to = u.id OR created_by = u.id) AND status = 'Won' AND DATE(updated_at) BETWEEN ? AND ?) OR
        EXISTS (SELECT 1 FROM attendance WHERE user_id = u.id AND attendance_in_date BETWEEN ? AND ?) OR
        (DATE(u.created_at) BETWEEN ? AND ?)
    )";
    $params[] = $fromDate;
    $params[] = $toDate;
    $params[] = $fromDate;
    $params[] = $toDate;
    $params[] = $fromDate;
    $params[] = $toDate;
    $params[] = $fromDate;
    $params[] = $toDate;
    $params[] = $fromDate;
    $params[] = $toDate;
    $params[] = $fromDate;
    $params[] = $toDate;
}

// Clone params and add date filters for sub-queries
// We have 5 subqueries inside SELECT, each taking 2 date parameters (from_date, to_date)
// So 10 parameters in total, which must be placed before the WHERE clause parameters in PDO.
$selectParams = [
    $fromDate,
    $toDate, // inquiries
    $fromDate,
    $toDate, // followups
    $fromDate,
    $toDate, // visits
    $fromDate,
    $toDate, // converted_won
    $fromDate,
    $toDate  // days_present
];
$fullParams = array_merge($selectParams, $params);

try {
    // 1. Get total count
    $countSql = "
        SELECT COUNT(*) 
        FROM users u
        JOIN roles r ON u.role_id = r.id
        LEFT JOIN dealers d ON u.dealer_id = d.id
        WHERE $where
    ";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    // 2. Get paginated records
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
        LIMIT $perPage OFFSET $offset
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($fullParams);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get overall counts for summary cards (based on current filtered list but without page limit)
    $summarySql = "
        SELECT 
            COALESCE(SUM((SELECT COUNT(*) FROM inquiries WHERE created_by = u.id AND DATE(created_at) BETWEEN ? AND ?)), 0) as total_inquiries,
            COALESCE(SUM((SELECT COUNT(*) FROM followups WHERE done_by = u.id AND status = 'Completed' AND DATE(updated_at) BETWEEN ? AND ?)), 0) as total_followups,
            COALESCE(SUM((SELECT COUNT(*) FROM visits WHERE created_by = u.id AND DATE(visit_start_date) BETWEEN ? AND ?)), 0) as total_visits,
            COALESCE(SUM((SELECT COUNT(*) FROM inquiries WHERE (assigned_to = u.id OR created_by = u.id) AND status = 'Won' AND DATE(updated_at) BETWEEN ? AND ?)), 0) as total_won
        FROM users u
        JOIN roles r ON u.role_id = r.id
        LEFT JOIN dealers d ON u.dealer_id = d.id
        WHERE $where
    ";

    // summarySql has 4 select subqueries, so 8 positional select parameters, then $where parameters
    $summarySelectParams = [
        $fromDate,
        $toDate, // inquiries
        $fromDate,
        $toDate, // followups
        $fromDate,
        $toDate, // visits
        $fromDate,
        $toDate  // converted_won
    ];
    $summaryFullParams = array_merge($summarySelectParams, $params);

    $summaryStmt = $pdo->prepare($summarySql);
    $summaryStmt->execute($summaryFullParams);
    $summaryData = $summaryStmt->fetch(PDO::FETCH_ASSOC);

    // Normalize output
    $items = array_map(function ($r) {
        $photo = (string) ($r['profile_photo'] ?? '');
        return [
            'id' => (int) $r['id'],
            'name' => (string) ($r['name'] ?? ''),
            'role_name' => (string) ($r['role_name'] ?? ''),
            'role_slug' => (string) ($r['role_slug'] ?? ''),
            'dealer_name' => (string) ($r['dealer_name'] ?? ''),
            'profile_photo' => $photo !== '' ? BASE_URL . 'assets/uploads/profiles/' . $photo : '',
            'inq_added' => (int) $r['inq_added'],
            'fu_completed' => (int) $r['fu_completed'],
            'visits_done' => (int) $r['visits_done'],
            'converted_won' => (int) $r['converted_won'],
            'days_present' => (int) $r['days_present']
        ];
    }, $rows);

    $summary = [
        'total_inquiries' => (int) ($summaryData['total_inquiries'] ?? 0),
        'total_followups' => (int) ($summaryData['total_followups'] ?? 0),
        'total_visits' => (int) ($summaryData['total_visits'] ?? 0),
        'total_won' => (int) ($summaryData['total_won'] ?? 0)
    ];

    apiJson(200, 'Employee report fetched successfully', [
        'items' => $items,
        'summary' => $summary,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int) ceil($total / $perPage)
        ]
    ], 200);

} catch (PDOException $e) {
    apiJson(500, 'Database error: ' . $e->getMessage(), new stdClass(), 500);
}

