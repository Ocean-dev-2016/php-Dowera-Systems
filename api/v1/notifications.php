<?php
/**
 * Dowera API v1 â€” Notifications
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * Actions:
 * - list (default): GET/POST action=list&limit=12
 * - unread_count: GET/POST action=unread_count
 * - mark_read: POST action=mark_read&id=123
 * - mark_all_read: POST action=mark_all_read
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);
$userId = (int)($user['id'] ?? 0);
if ($userId <= 0) apiJson(401, 'Unauthorized', new stdClass(), 401);

try {
    ensureNotificationsSchema($pdo);
    try { generateDueFollowupNotificationsForUser($pdo, $userId); } catch (Throwable $e) {}

    $action = (string)($_POST['action'] ?? $_GET['action'] ?? 'list');

    if ($action === 'mark_read') {
        apiRequireMethod('POST');
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) apiJson(422, 'Invalid notification', new stdClass(), 422);

        $st = $pdo->prepare("UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?");
        $st->execute([$id, $userId]);
        apiJson(200, 'OK', new stdClass(), 200);
    }

    if ($action === 'mark_all_read') {
        apiRequireMethod('POST');
        $st = $pdo->prepare("UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0");
        $st->execute([$userId]);
        apiJson(200, 'OK', new stdClass(), 200);
    }

    if ($action === 'unread_count') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
        $st->execute([$userId]);
        apiJson(200, 'OK', ['unread' => (int)$st->fetchColumn()], 200);
    }

    $limit = (int)($_GET['limit'] ?? $_POST['limit'] ?? 12);
    if ($limit < 1) $limit = 12;
    if ($limit > 50) $limit = 50;

    // Pagination parameters
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = (int)($_GET['per_page'] ?? $limit);
    if ($perPage < 1) $perPage = $limit;
    if ($perPage > 50) $perPage = 50;
    $offset = ($page - 1) * $perPage;

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
    $countStmt->execute([$userId]);
    $unread = (int)$countStmt->fetchColumn();

    // Get total count for all notifications
    $totalCountStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=?");
    $totalCountStmt->execute([$userId]);
    $total = (int)$totalCountStmt->fetchColumn();

    $listStmt = $pdo->prepare("
        SELECT id, title, message, type, reference_type, reference_id, link_url, is_read, created_at
        FROM notifications
        WHERE user_id=?
        ORDER BY id DESC
        LIMIT $perPage OFFSET $offset
    ");
    $listStmt->execute([$userId]);
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    $items = [];
    foreach ($rows as $r) {
        $url = trim((string)($r['link_url'] ?? ''));
        $items[] = [
            'id' => (int)$r['id'],
            'title' => (string)$r['title'],
            'message' => (string)$r['message'],
            'type' => (string)$r['type'],
            'reference_type' => (string)($r['reference_type'] ?? ''),
            'reference_id' => (int)($r['reference_id'] ?? 0),
            'url' => $url,
            'is_read' => (int)$r['is_read'] === 1,
            'created_at' => (string)$r['created_at'],
            'time_ago' => timeAgo((string)$r['created_at']),
        ];
    }

    $msg = count($items) > 0 ? 'Data fetched' : 'No data found';
    apiJson(200, $msg, [
        'unread' => $unread,
        'notifications' => $items,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total
        ]
    ], 200);
} catch (Throwable $e) {
    apiJson(500, 'Failed to load notifications', new stdClass(), 500);
}
