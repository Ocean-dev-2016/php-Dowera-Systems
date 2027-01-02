<?php
/**
 * Dowera API v1 — Leave Type List
 * Endpoint: api/v1/leave/type/list
 * Methods: GET, POST
 * Requires: Authorization: Bearer <token>
 */

require_once __DIR__ . '/../../_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);
ensureLeavesSchema($pdo);
apiRequireAttendance($pdo, $user, 'leaves');
apiRequirePermission($pdo, $user, 'leaves', 'view');

$in = apiRequestData();
$q = trim((string)($in['q'] ?? $_GET['q'] ?? ''));
$active = (string)($in['active'] ?? $_GET['active'] ?? '1');
if ($active === '') $active = '1';

$where = [];
$params = [];
if ($q !== '') {
    $where[] = "type_name LIKE ?";
    $params[] = '%' . $q . '%';
}
if ($active === '1' || $active === '0') {
    $where[] = "is_active = ?";
    $params[] = (int)$active;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$st = $pdo->prepare("
    SELECT id, type_name, is_active, created_at
    FROM leave_types
    $whereSql
    ORDER BY is_active DESC, type_name ASC
");
$st->execute($params);
$rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

$companyName = 'Dowera Systems';
try {
    $companySt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'company_name' LIMIT 1");
    $companySt->execute();
    $companyVal = trim((string)($companySt->fetchColumn() ?: ''));
    if ($companyVal !== '') {
        $companyName = $companyVal;
    }
} catch (Throwable $eCompany) {
}

$items = array_map(static function (array $r) use ($companyName): array {
    $name = (string)($r['type_name'] ?? '');
    return [
        'id' => (string)(int)($r['id'] ?? 0),
        'name' => $name,
        'company_id' => '1',
        'company_name' => $companyName,
        'type_name' => $name,
        'is_active' => ((int)($r['is_active'] ?? 0) === 1),
        'created_at' => (string)($r['created_at'] ?? ''),
    ];
}, $rows);

apiJson(200, count($items) > 0 ? 'Data fetched' : 'No data found', [
    'items' => $items,
], 200);

