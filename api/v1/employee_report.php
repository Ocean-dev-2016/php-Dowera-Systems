<?php
/**
 * Employee Report API
 * Returns employee activity metrics and work report details within a specified date range,
 * or all-time records when dates are omitted/null.
 * 
 * Query Params / Body Params:
 *   - action: Optional 'get_user_details' or 'details' for single employee detailed activity log.
 *   - user_id / employee_id: Employee ID filter for list or detailed request.
 *   - days: Optional relative range in days (e.g., 1, 7, 15, 30).
 *   - from_date: Start date (YYYY-MM-DD). If empty/null, no start date restriction.
 *   - to_date: End date (YYYY-MM-DD). If empty/null, no end date restriction.
 *   - filter_by_date: Set to 1 to filter only employees with activity in the date range (default: 1 when dates supplied).
 *   - q: Search string or employee ID for filtering
 *   - page: Page number (default: 1)
 *   - per_page: Items per page (default: 20, max: 50)
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

// Authenticate via token
$user = validateApiToken($pdo);
apiRequirePermission($pdo, $user, 'reports', 'view');

function parseInputDate(?string $dateStr): ?string {
    if ($dateStr === null || trim($dateStr) === '') {
        return null;
    }
    $dateStr = trim($dateStr);

    // Normalize separators (space, dot, slash, backslash, comma to dash)
    $normalized = preg_replace('/[\s.\/\\\,]+/', '-', $dateStr);
    $parts = explode('-', $normalized);

    if (count($parts) === 3) {
        $p0 = trim($parts[0]);
        $p1 = trim($parts[1]);
        $p2 = trim($parts[2]);

        if (is_numeric($p0) && is_numeric($p1) && is_numeric($p2)) {
            $p0 = (int)$p0;
            $p1 = (int)$p1;
            $p2 = (int)$p2;

            // 1. Year as first part (YYYY-MM-DD)
            if (strlen($parts[0]) === 4) {
                if (checkdate($p1, $p2, $p0)) {
                    return sprintf('%04d-%02d-%02d', $p0, $p1, $p2);
                }
            }

            // 2. Year as last part (DD-MM-YYYY or MM-DD-YYYY)
            if (strlen($parts[2]) === 4) {
                // If first part is > 12, it must be DD-MM-YYYY
                if ($p0 > 12) {
                    if (checkdate($p1, $p0, $p2)) {
                        return sprintf('%04d-%02d-%02d', $p2, $p1, $p0);
                    }
                }
                // If second part is > 12, it must be MM-DD-YYYY
                if ($p1 > 12) {
                    if (checkdate($p0, $p1, $p2)) {
                        return sprintf('%04d-%02d-%02d', $p2, $p0, $p1);
                    }
                }
                // Default: Try DD-MM-YYYY first
                if (checkdate($p1, $p0, $p2)) {
                    return sprintf('%04d-%02d-%02d', $p2, $p1, $p0);
                }
                // Try MM-DD-YYYY
                if (checkdate($p0, $p1, $p2)) {
                    return sprintf('%04d-%02d-%02d', $p2, $p0, $p1);
                }
            }

            // 3. Year as 2 digits
            $currentYY = (int)date('y');
            
            // Prioritize YY-MM-DD if the first part looks like the current/recent year
            if ($p0 === $currentYY || $p0 === ($currentYY - 1) || $p0 === ($currentYY + 1)) {
                $y = ($p0 < 70) ? (2000 + $p0) : (1900 + $p0);
                if (checkdate($p1, $p2, $y)) {
                    return sprintf('%04d-%02d-%02d', $y, $p1, $p2);
                }
            }

            // Try DD-MM-YY (Year is $p2)
            $y2 = ($p2 < 70) ? (2000 + $p2) : (1900 + $p2);
            if ($p0 > 12) { // Must be DD-MM-YY
                if (checkdate($p1, $p0, $y2)) {
                    return sprintf('%04d-%02d-%02d', $y2, $p1, $p0);
                }
            }
            if ($p1 > 12) { // Must be MM-DD-YY
                if (checkdate($p0, $p1, $y2)) {
                    return sprintf('%04d-%02d-%02d', $y2, $p0, $p1);
                }
            }

            // Try DD-MM-YY (default check)
            if (checkdate($p1, $p0, $y2)) {
                return sprintf('%04d-%02d-%02d', $y2, $p1, $p0);
            }

            // Try MM-DD-YY
            if (checkdate($p0, $p1, $y2)) {
                return sprintf('%04d-%02d-%02d', $y2, $p0, $p1);
            }

            // Try YY-MM-DD
            $y0 = ($p0 < 70) ? (2000 + $p0) : (1900 + $p0);
            if (checkdate($p1, $p2, $y0)) {
                return sprintf('%04d-%02d-%02d', $y0, $p1, $p2);
            }
        }
    }

    // Fallback to standard strtotime
    $time = strtotime($dateStr);
    if ($time !== false) {
        return date('Y-m-d', $time);
    }

    return null;
}

// Retrieve inputs (supports GET query params, POST form-data, and POST JSON body)
$input = array_merge($_GET, apiRequestData());

$rawFromDate = isset($input['from_date']) ? trim((string) $input['from_date']) : null;
$rawToDate = isset($input['to_date']) ? trim((string) $input['to_date']) : null;
$days = isset($input['days']) && is_numeric($input['days']) ? (int) $input['days'] : 0;

$hasDateFilter = false;
$fromDate = '';
$toDate = '';

$parsedFromDate = parseInputDate($rawFromDate);
$parsedToDate = parseInputDate($rawToDate);

if ($parsedFromDate !== null && $parsedFromDate !== '') {
    $fromDate = $parsedFromDate;
    $toDate = ($parsedToDate !== null && $parsedToDate !== '') ? $parsedToDate : $fromDate;
    $hasDateFilter = true;
} elseif ($parsedToDate !== null && $parsedToDate !== '') {
    $toDate = $parsedToDate;
    $fromDate = $toDate;
    $hasDateFilter = true;
} elseif ($days > 0) {
    $toDate = date('Y-m-d');
    $fromDate = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $hasDateFilter = true;
} else {
    $hasDateFilter = false;
    $fromDate = '';
    $toDate = '';
}

$hasUserIdParam = isset($input['user_id']) || isset($input['employee_id']);
$rawUserId = $input['user_id'] ?? $input['employee_id'] ?? null;
$userId = is_numeric($rawUserId) ? (int) $rawUserId : 0;
$action = (string) ($input['action'] ?? '');
$search = trim((string) ($input['q'] ?? ''));

$roleSlug = (string) ($user['role_slug'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');

// Handle single employee detailed activity logs request when user_id is passed (and action is not 'summary') OR action is get_user_details/details
if (($hasUserIdParam && $action !== 'summary') || $action === 'get_user_details' || $action === 'details') {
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
        $inqSql = "SELECT id, inquiry_no, lead_type, status, created_at FROM inquiries WHERE created_by = ?";
        $inqParams = [$userId];
        if ($hasDateFilter) {
            $inqSql .= " AND DATE(created_at) BETWEEN ? AND ?";
            $inqParams[] = $fromDate;
            $inqParams[] = $toDate;
        }
        $inqSql .= " ORDER BY created_at DESC";
        $inqStmt = $pdo->prepare($inqSql);
        $inqStmt->execute($inqParams);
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
        $fuSql = "SELECT f.id, f.inquiry_id, f.followup_type, f.remarks, f.followup_date, f.status, f.updated_at, i.inquiry_no 
                  FROM followups f 
                  JOIN inquiries i ON f.inquiry_id = i.id 
                  WHERE f.done_by = ? AND f.status = 'Completed'";
        $fuParams = [$userId];
        if ($hasDateFilter) {
            $fuSql .= " AND (DATE(f.updated_at) BETWEEN ? AND ? OR f.followup_date BETWEEN ? AND ?)";
            $fuParams[] = $fromDate;
            $fuParams[] = $toDate;
            $fuParams[] = $fromDate;
            $fuParams[] = $toDate;
        }
        $fuSql .= " ORDER BY f.updated_at DESC";
        $fuStmt = $pdo->prepare($fuSql);
        $fuStmt->execute($fuParams);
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
        $visSql = "SELECT v.id, v.inquiry_id, v.visit_start_date, v.remarks, 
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
                   WHERE v.created_by = ?";
        $visParams = [$userId];
        if ($hasDateFilter) {
            $visSql .= " AND DATE(v.visit_start_date) BETWEEN ? AND ?";
            $visParams[] = $fromDate;
            $visParams[] = $toDate;
        }
        $visSql .= " ORDER BY v.visit_start_date DESC";
        $visStmt = $pdo->prepare($visSql);
        $visStmt->execute($visParams);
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

        // 4. Converted (Won)
        $convSql = "SELECT id, inquiry_no, lead_type, updated_at 
                    FROM inquiries 
                    WHERE (assigned_to = ? OR created_by = ?) AND status = 'Won'";
        $convParams = [$userId, $userId];
        if ($hasDateFilter) {
            $convSql .= " AND DATE(updated_at) BETWEEN ? AND ?";
            $convParams[] = $fromDate;
            $convParams[] = $toDate;
        }
        $convSql .= " ORDER BY updated_at DESC";
        $convStmt = $pdo->prepare($convSql);
        $convStmt->execute($convParams);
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
            'is_manager' => $isManager,
            'show_filter' => $isManager,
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

// Base WHERE condition - filter active users
$where = "u.is_active = 1";
$whereParams = [];

// Apply role restrictions
if ($roleSlug === 'dealer' && isset($user['dealer_id'])) {
    $where .= " AND (u.id = ? OR u.dealer_id = ?)";
    $whereParams[] = (int) $user['id'];
    $whereParams[] = (int) $user['dealer_id'];
} elseif (!$isManager) {
    // Non-managers see only themselves
    $where .= " AND u.id = ?";
    $whereParams[] = (int) $user['id'];
}

// Filter by specific user_id / employee_id if provided in summary report request
$filterUserId = (int) ($input['user_id'] ?? $input['employee_id'] ?? 0);
if ($filterUserId > 0) {
    $where .= " AND u.id = ?";
    $whereParams[] = $filterUserId;
}

// Apply search filter if query is provided (supports name, role, dealer, or numeric employee ID)
if ($search !== '') {
    if (is_numeric($search)) {
        $where .= " AND (u.id = ? OR u.name LIKE ? OR r.role_name LIKE ? OR d.dealer_name LIKE ?)";
        $whereParams[] = (int) $search;
        $whereParams[] = '%' . $search . '%';
        $whereParams[] = '%' . $search . '%';
        $whereParams[] = '%' . $search . '%';
    } else {
        $where .= " AND (u.name LIKE ? OR r.role_name LIKE ? OR d.dealer_name LIKE ?)";
        $whereParams[] = '%' . $search . '%';
        $whereParams[] = '%' . $search . '%';
        $whereParams[] = '%' . $search . '%';
    }
}

// Filter employees who have activity (Inquiry/Followup/Visit/Won) in date range
// For managers, when a date range is supplied, filterByDate defaults to 1 to show only employees with activity.
// For regular employees (!isManager), do NOT filter them out so they always see their own row.
$filterByDate = isset($input['filter_by_date']) ? (int) $input['filter_by_date'] : 1;
if ($isManager && $hasDateFilter && $filterByDate === 1) {
    $where .= " AND (
        EXISTS (SELECT 1 FROM inquiries WHERE created_by = u.id AND DATE(created_at) BETWEEN ? AND ?) OR
        EXISTS (SELECT 1 FROM followups WHERE done_by = u.id AND status = 'Completed' AND DATE(updated_at) BETWEEN ? AND ?) OR
        EXISTS (SELECT 1 FROM visits WHERE created_by = u.id AND DATE(visit_start_date) BETWEEN ? AND ?) OR
        EXISTS (SELECT 1 FROM inquiries WHERE (assigned_to = u.id OR created_by = u.id) AND status = 'Won' AND DATE(updated_at) BETWEEN ? AND ?)
    )";
    $whereParams[] = $fromDate;
    $whereParams[] = $toDate;
    $whereParams[] = $fromDate;
    $whereParams[] = $toDate;
    $whereParams[] = $fromDate;
    $whereParams[] = $toDate;
    $whereParams[] = $fromDate;
    $whereParams[] = $toDate;
}

$inqCond = $hasDateFilter ? "AND DATE(created_at) BETWEEN ? AND ?" : "";
$fuCond = $hasDateFilter ? "AND DATE(updated_at) BETWEEN ? AND ?" : "";
$visCond = $hasDateFilter ? "AND DATE(visit_start_date) BETWEEN ? AND ?" : "";
$wonCond = $hasDateFilter ? "AND DATE(updated_at) BETWEEN ? AND ?" : "";
$attCond = $hasDateFilter ? "AND attendance_in_date BETWEEN ? AND ?" : "";

$selectParams = [];
if ($hasDateFilter) {
    $selectParams = [
        $fromDate,
        $toDate, // inquiries
        $fromDate,
        $toDate, // followups
        $fromDate,
        $toDate, // visits
        $fromDate,
        $toDate, // won
        $fromDate,
        $toDate  // attendance
    ];
}
$fullParams = array_merge($selectParams, $whereParams);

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
    $countStmt->execute($whereParams);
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
            (SELECT COUNT(*) FROM inquiries WHERE created_by = u.id $inqCond) as inq_added,
            (SELECT COUNT(*) FROM followups WHERE done_by = u.id AND status = 'Completed' $fuCond) as fu_completed,
            (SELECT COUNT(*) FROM visits WHERE created_by = u.id $visCond) as visits_done,
            (SELECT COUNT(*) FROM inquiries WHERE (assigned_to = u.id OR created_by = u.id) AND status = 'Won' $wonCond) as converted_won,
            (SELECT COUNT(DISTINCT attendance_in_date) FROM attendance WHERE user_id = u.id $attCond) as days_present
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

    // Get overall counts for summary cards
    $summarySelectParams = [];
    if ($hasDateFilter) {
        $summarySelectParams = [
            $fromDate,
            $toDate, // inquiries
            $fromDate,
            $toDate, // followups
            $fromDate,
            $toDate, // visits
            $fromDate,
            $toDate  // won
        ];
    }
    $summaryFullParams = array_merge($summarySelectParams, $whereParams);

    $summarySql = "
        SELECT 
            COALESCE(SUM((SELECT COUNT(*) FROM inquiries WHERE created_by = u.id $inqCond)), 0) as total_inquiries,
            COALESCE(SUM((SELECT COUNT(*) FROM followups WHERE done_by = u.id AND status = 'Completed' $fuCond)), 0) as total_followups,
            COALESCE(SUM((SELECT COUNT(*) FROM visits WHERE created_by = u.id $visCond)), 0) as total_visits,
            COALESCE(SUM((SELECT COUNT(*) FROM inquiries WHERE (assigned_to = u.id OR created_by = u.id) AND status = 'Won' $wonCond)), 0) as total_won
        FROM users u
        JOIN roles r ON u.role_id = r.id
        LEFT JOIN dealers d ON u.dealer_id = d.id
        WHERE $where
    ";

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
        'is_manager' => $isManager,
        'show_filter' => $isManager,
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
