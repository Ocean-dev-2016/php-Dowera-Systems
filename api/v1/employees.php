<?php
/**
 * Employees List API
 * Returns a list of active employees/users with basic profile information.
 * 
 * Query Params:
 *   - page: Page number (default: 1)
 *   - per_page: Items per page (default: 20, max: 50)
 *   - q: Search by name, username, email, phone, role, or dealer
 *   - role_slug: Filter by specific role (e.g. sales_executive, dealer, admin)
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET');

// Authenticate via token
$user = validateApiToken($pdo);

// Retrieve inputs
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = (int) ($_GET['per_page'] ?? 20);
if ($perPage < 1)
    $perPage = 20;
if ($perPage > 50)
    $perPage = 50;
$offset = ($page - 1) * $perPage;

$search = trim((string) ($_GET['q'] ?? ''));
$roleFilter = trim((string) ($_GET['role_slug'] ?? ''));

$roleSlug = (string) ($user['role_slug'] ?? '');
$isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');

// Base WHERE condition
$where = "u.is_active = 1";
$params = [];

// Apply role restrictions (matching system security guidelines)
if ($roleSlug === 'dealer' && isset($user['dealer_id'])) {
    $where .= " AND (u.id = ? OR u.dealer_id = ?)";
    $params[] = (int) $user['id'];
    $params[] = (int) $user['dealer_id'];
} elseif (!$isManager) {
    // Non-managers see only themselves
    $where .= " AND u.id = ?";
    $params[] = (int) $user['id'];
}

// Filter by search query if provided
if ($search !== '') {
    $where .= " AND (u.name LIKE ? OR u.username LIKE ? OR u.email LIKE ? OR u.phone LIKE ? OR r.role_name LIKE ? OR d.dealer_name LIKE ?)";
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}

// Filter by specific role_slug if provided
if ($roleFilter !== '') {
    $where .= " AND r.role_slug = ?";
    $params[] = $roleFilter;
}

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

    // 2. Get paginated employees
    $sql = "
        SELECT 
            u.id, 
            u.name, 
            u.username,
            u.email, 
            u.phone,
            u.profile_photo,
            r.id as role_id,
            r.role_name,
            r.role_slug,
            d.id as dealer_id,
            d.dealer_name
        FROM users u
        JOIN roles r ON u.role_id = r.id
        LEFT JOIN dealers d ON u.dealer_id = d.id
        WHERE $where
        ORDER BY r.role_slug ASC, u.name ASC
        LIMIT $perPage OFFSET $offset
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Normalize output
    $items = array_map(function ($r) {
        $photo = (string) ($r['profile_photo'] ?? '');
        return [
            'id' => (int) $r['id'],
            'name' => (string) ($r['name'] ?? ''),
            'username' => (string) ($r['username'] ?? ''),
            'email' => (string) ($r['email'] ?? ''),
            'phone' => (string) ($r['phone'] ?? ''),
            'role_id' => (int) $r['role_id'],
            'role_name' => (string) ($r['role_name'] ?? ''),
            'role_slug' => (string) ($r['role_slug'] ?? ''),
            'dealer_id' => $r['dealer_id'] !== null ? (int) $r['dealer_id'] : '',
            'dealer_name' => (string) ($r['dealer_name'] ?? ''),
            'profile_photo' => $photo !== '' ? BASE_URL . 'assets/uploads/profiles/' . $photo : ''
        ];
    }, $rows);

    $message = count($items) > 0 ? 'Employees fetched successfully' : 'No employees found';
    apiJson(200, $message, [
        'items' => $items,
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
