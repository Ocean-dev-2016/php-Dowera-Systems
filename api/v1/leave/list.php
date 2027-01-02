<?php
/**
 * Dowera API v1 — Leave List
 * Endpoint: api/v1/leave/list
 * Methods: GET, POST
 * Requires: Authorization: Bearer <token>
 */

require_once __DIR__ . '/_leave_common.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);
ensureLeavesSchema($pdo);
ensureLeaveAppExtraColumns($pdo);
apiRequireAttendance($pdo, $user, 'leaves');
apiRequirePermission($pdo, $user, 'leaves', 'view');

$flags = leaveApiRoleFlags($pdo, $user);
$userId = $flags['user_id'];
$canViewAll = $flags['can_view_all'];

$in = apiRequestData();
$filterUser = $canViewAll ? (int)($in['user_id'] ?? $_GET['user_id'] ?? 0) : $userId;
$filterType = (int)($in['leave_type_id'] ?? $_GET['leave_type_id'] ?? 0);
$filterStatus = trim((string)($in['status'] ?? $_GET['status'] ?? 'All'));
$fromDateFilter = leaveApiParseDate((string)($in['fromdate_time'] ?? $in['from_date'] ?? $_GET['fromdate_time'] ?? $_GET['from_date'] ?? ''));
$toDateFilter = leaveApiParseDate((string)($in['todate_time'] ?? $in['to_date'] ?? $_GET['todate_time'] ?? $_GET['to_date'] ?? ''));
$q = trim((string)($in['q'] ?? $_GET['q'] ?? ''));
$page = max(1, (int)($in['currentPage'] ?? $in['page'] ?? $_GET['currentPage'] ?? $_GET['page'] ?? 1));
$perPage = (int)($in['perPage'] ?? $in['per_page'] ?? $_GET['perPage'] ?? $_GET['per_page'] ?? 10);
if ($perPage < 1) $perPage = 10;
if ($perPage > 50) $perPage = 50;
$offset = ($page - 1) * $perPage;
$statusMap = [
    'pending' => 'Pending',
    'approved' => 'Approved',
    'rejected' => 'Rejected',
    'cancelled' => 'Cancelled',
];
if ($filterStatus !== '' && strcasecmp($filterStatus, 'All') !== 0) {
    $statusKey = strtolower($filterStatus);
    if (isset($statusMap[$statusKey])) {
        $filterStatus = $statusMap[$statusKey];
    }
}

$where = ['1=1'];
$params = [];
if (!$canViewAll) {
    $where[] = 'l.user_id = ?';
    $params[] = $userId;
} elseif ($filterUser > 0) {
    $where[] = 'l.user_id = ?';
    $params[] = $filterUser;
}
if ($filterType > 0) {
    $where[] = 'l.leave_type_id = ?';
    $params[] = $filterType;
}
if ($filterStatus !== '' && strcasecmp($filterStatus, 'All') !== 0) {
    $where[] = 'l.status = ?';
    $params[] = $filterStatus;
}
if ($fromDateFilter !== '') {
    $where[] = 'l.to_date >= ?';
    $params[] = $fromDateFilter;
}
if ($toDateFilter !== '') {
    $where[] = 'l.from_date <= ?';
    $params[] = $toDateFilter;
}
if ($q !== '') {
    $where[] = "(u.name LIKE ? OR u.username LIKE ? OR lt.type_name LIKE ? OR l.reason LIKE ?)";
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$whereSql = implode(' AND ', $where);

$countSt = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN l.status = 'Pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN l.status = 'Approved' THEN 1 ELSE 0 END) AS approved,
        SUM(CASE WHEN l.status = 'Rejected' THEN 1 ELSE 0 END) AS rejected
    FROM leaves l
    JOIN leave_types lt ON lt.id = l.leave_type_id
    JOIN users u ON u.id = l.user_id
    WHERE $whereSql
");
$countSt->execute($params);
$cntRow = $countSt->fetch(PDO::FETCH_ASSOC) ?: [];
$total = (int)($cntRow['total'] ?? 0);

$listSt = $pdo->prepare("
    SELECT l.*,
           lt.type_name,
           COALESCE(NULLIF(TRIM(u.name),''), u.username) AS employee_name,
           COALESCE(NULLIF(TRIM(ap.name),''), ap.username) AS approver_name
    FROM leaves l
    JOIN leave_types lt ON lt.id = l.leave_type_id
    JOIN users u ON u.id = l.user_id
    LEFT JOIN users ap ON ap.id = l.approved_by
    WHERE $whereSql
    ORDER BY FIELD(l.status, 'Pending', 'Approved', 'Rejected'), l.from_date DESC, l.id DESC
    LIMIT $perPage OFFSET $offset
");
$listSt->execute($params);
$rows = $listSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
$items = array_map('leaveApiFormatListRow', $rows);
$totalPages = $perPage > 0 ? (int)ceil($total / $perPage) : 0;
if ($totalPages < 1) $totalPages = 1;

http_response_code(200);
echo json_encode([
    'status' => true,
    'message' => 'Your Leave Application List.',
    'data' => [
        'total' => (string)$total,
        'perPage' => (string)$perPage,
        'currentPage' => (string)$page,
        'totalPage' => (string)$totalPages,
        'items' => $items,
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
exit;

