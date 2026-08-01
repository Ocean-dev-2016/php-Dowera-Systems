<?php
/**
 * Users List API
 * Returns a paginated list of active users.
 * 
 * Query Params:
 *   - page: Page number (default: 1)
 *   - per_page: Items per page (default: 20, max: 50)
 *   - q: Search by name or username
 */

require_once __DIR__ . '/_bootstrap.php';

// Authenticate via token
$token = apiBearerToken();
if (!$token) {
    apiJson(401, 'Unauthorized', new stdClass(), 401);
}

$user = validateApiToken($pdo);
if (!$user) {
    apiJson(401, 'Invalid or expired token', new stdClass(), 401);
}

// Pagination parameters
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = (int)($_GET['per_page'] ?? 20);
if ($perPage < 1) $perPage = 20;
if ($perPage > 50) $perPage = 50;
$offset = ($page - 1) * $perPage;

// Search parameter
$search = trim((string)($_GET['q'] ?? ''));

// Build query
try {
    $where = "is_active = 1";
    $params = [];
    
    $roleSlug = (string)($user['role_slug'] ?? '');
    $isManager = ($roleSlug === 'super_admin' || $roleSlug === 'admin');
    
    if ($roleSlug === 'dealer' && isset($user['dealer_id'])) {
        $where .= " AND (id = ? OR dealer_id = ?)";
        $params[] = (int)$user['id'];
        $params[] = (int)$user['dealer_id'];
    } elseif (!$isManager) {
        $where .= " AND id = ?";
        $params[] = (int)$user['id'];
    }
    
    if ($search !== '') {
        $where .= " AND (name LIKE ? OR username LIKE ?)";
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }
    
    // Get total count
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE $where");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    
    // Get paginated users
    $stmt = $pdo->prepare("
        SELECT id, name, username, email, phone, role_id 
        FROM users 
        WHERE $where 
        ORDER BY name ASC 
        LIMIT $perPage OFFSET $offset
    ");
    $stmt->execute($params);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Normalize output
    $result = array_map(function($u) {
        return [
            'id'   => (int)$u['id'],
            'name' => (string)($u['name'] ?? ''),
            'username' => (string)($u['username'] ?? ''),
            'email' => (string)($u['email'] ?? ''),
            'phone' => (string)($u['phone'] ?? '')
        ];
    }, $users);

    $message = count($result) > 0 ? 'Users fetched successfully' : 'No users found';
    apiJson(200, $message, [
        'items' => $result,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => ceil($total / $perPage)
        ]
    ], 200);

} catch (PDOException $e) {
    apiJson(500, 'Database error: ' . $e->getMessage(), new stdClass(), 500);
}
