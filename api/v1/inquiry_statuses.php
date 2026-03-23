<?php
/**
 * Dowera API v1 — Inquiry Statuses
 * Method: GET
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=list : ?type=Inquiry&active=1&page=1&per_page=20
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);

// Require attendance check before accessing any module
apiRequireAttendance($pdo, $user, 'inquiries');

function statusesInput(): array {
    return apiRequestData();
}

function statusRow(array $r): array {
    return [
        'id'            => (int)($r['id'] ?? 0),
        'type'          => (string)($r['type'] ?? ''),
        'status_name'   => (string)($r['status_name'] ?? ''),
        'display_order' => (int)($r['display_order'] ?? 0),
        'color1'        => (string)($r['color1'] ?? ''),
        'color2'        => (string)($r['color2'] ?? ''),
        'text_color'    => (string)($r['text_color'] ?? ''),
        'is_default'    => (int)($r['is_default'] ?? 0) === 1,
        'is_active'     => (int)($r['is_active'] ?? 0) === 1,
    ];
}

$action = (string)((statusesInput()['action'] ?? null) ?? ($_GET['action'] ?? 'list'));
$roleSlug = (string)($user['role_slug'] ?? '');
$userId = (int)($user['id'] ?? 0);
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');

try {
    if ($action === 'list') {
        $in     = statusesInput();
        $type   = sanitize(trim((string)($in['type'] ?? $_GET['type'] ?? '')));
        $active = (string)($in['active'] ?? $_GET['active'] ?? '1');
        if ($active === '') $active = '1';
        $q      = trim((string)($in['q'] ?? $_GET['q'] ?? ''));
        $page   = max(1, (int)($in['page'] ?? $_GET['page'] ?? 1));
        $perPage = (int)($in['per_page'] ?? $_GET['per_page'] ?? 20);

        if ($perPage < 1) $perPage = 20;
        if ($perPage > 100) $perPage = 100;
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];

        if ($type !== '') {
            $where[] = "type = ?";
            $params[] = $type;
        }
        if ($active === '1' || $active === '0') {
            $where[] = "is_active = ?";
            $params[] = (int)$active;
        }
        if ($q !== '') {
            $where[] = "status_name LIKE ?";
            $params[] = '%' . $q . '%';
        }

        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $countSt = $pdo->prepare("SELECT COUNT(*) FROM inquiry_statuses $whereSql");
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $listSt = $pdo->prepare("
            SELECT * FROM inquiry_statuses
            $whereSql
            ORDER BY type ASC, display_order ASC
            LIMIT $perPage OFFSET $offset
        ");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch inquiry counts for each status
        $inqCountSql = "SELECT status, COUNT(*) as cnt FROM inquiries WHERE is_active = 1";
        if (!$isManager) $inqCountSql .= " AND (assigned_to = ? OR created_by = ?)";
        $inqCountSql .= " GROUP BY status";

        $inqCountStmt = $pdo->prepare($inqCountSql);
        if (!$isManager) $inqCountStmt->execute([$userId, $userId]);
        else $inqCountStmt->execute();
        $actualCounts = $inqCountStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $items = [];
        
        // Add "All" at the beginning if listing Inquiry types and on page 1
        if ($type === 'Inquiry' && $page === 1) {
            $totalInqSql = "SELECT COUNT(*) FROM inquiries WHERE is_active = 1";
            if (!$isManager) $totalInqSql .= " AND (assigned_to = ? OR created_by = ?)";

            $totalInqStmt = $pdo->prepare($totalInqSql);
            if (!$isManager) $totalInqStmt->execute([$userId, $userId]);
            else $totalInqStmt->execute();
            $totalInq = (int)$totalInqStmt->fetchColumn();

            $items[] = [
                'id'            => 0,
                'type'          => 'Inquiry',
                'status_name'   => 'All',
                'display_order' => 0,
                'color1'        => '#3b82f6',
                'color2'        => '#1d4ed8',
                'text_color'    => '#ffffff',
                'is_default'    => false,
                'is_active'     => true,
                'inquiry_count' => $totalInq
            ];
        }

        foreach ($rows as $r) {
            $row = statusRow($r);
            $sName = $row['status_name'];
            $count = (int)($actualCounts[$sName] ?? 0);
            
            // Handle "New Lead" vs "New" mapping
            if ($count === 0 && $sName === 'New Lead') {
                $count = (int)($actualCounts['New'] ?? 0);
            }
            
            $row['inquiry_count'] = $count;
            $items[] = $row;
        }

        apiJson(200, count($items) > 0 ? 'Data fetched' : 'No data found', [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total + ($type === 'Inquiry' ? 1 : 0),
                'total_pages' => ceil(($total + ($type === 'Inquiry' ? 1 : 0)) / $perPage),
            ],
        ], 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
