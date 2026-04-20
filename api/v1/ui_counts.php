<?php
/**
 * Dowera API v1 â€” UI Counts
 * Method: GET
 * Requires: Authorization: Bearer <token>
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET');

$user = validateApiToken($pdo);
$userId = (int)($user['id'] ?? 0);
if ($userId <= 0) apiJson(401, 'Unauthorized', new stdClass(), 401);

$counts = [
    'pending_inquiries' => 0,
    'due_followups' => 0,
    'unread_notifications' => 0,
];

try {
    try { generateDueFollowupNotificationsForUser($pdo, $userId); } catch (Throwable $e) {}
    $roleSlug = (string)($user['role_slug'] ?? '');

    if (apiCan($pdo, $user, 'inquiries', 'view')) {
        $sql = "SELECT COUNT(*) FROM inquiries WHERE status = 'New' AND is_active = 1";
        $params = [];
        if ($roleSlug !== 'super_admin' && $roleSlug !== 'admin' && !apiCan($pdo, $user, 'inquiries', 'view_all')) {
            $sql .= " AND assigned_to = ?";
            $params[] = $userId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $counts['pending_inquiries'] = (int)$stmt->fetchColumn();
    }
} catch (Throwable $e) {}

try {
    $roleSlug = (string)($user['role_slug'] ?? '');
    if (apiCan($pdo, $user, 'followups', 'view')) {
        $sql = "SELECT COUNT(*) FROM followups f
                LEFT JOIN inquiries i ON f.inquiry_id = i.id
                WHERE f.status IN ('Scheduled','Rescheduled') AND f.followup_date <= CURDATE()";
        $params = [];
        if ($roleSlug !== 'super_admin' && $roleSlug !== 'admin' && !apiCan($pdo, $user, 'followups', 'view_all')) {
            $sql .= " AND i.assigned_to = ?";
            $params[] = $userId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $counts['due_followups'] = (int)$stmt->fetchColumn();
    }
} catch (Throwable $e) {}

try {
    ensureNotificationsSchema($pdo);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$userId]);
    $counts['unread_notifications'] = (int)$stmt->fetchColumn();
} catch (Throwable $e) {
    $counts['unread_notifications'] = 0;
}

apiJson(200, 'OK', $counts, 200);

