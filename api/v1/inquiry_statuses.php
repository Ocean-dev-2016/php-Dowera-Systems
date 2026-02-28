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

try {
    if ($action === 'list') {
        $in     = statusesInput();
        $type   = sanitize(trim((string)($in['type'] ?? $_GET['type'] ?? '')));
        $active = (string)($in['active'] ?? $_GET['active'] ?? '');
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
        $items = array_map('statusRow', $rows);

        apiJson(200, count($items) > 0 ? 'Data fetched' : 'No data found', [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => ceil($total / $perPage),
            ],
        ], 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
