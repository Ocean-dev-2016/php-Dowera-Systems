<?php
require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthenticated']);
    exit();
}

$counts = [
    'pending_inquiries' => 0,
    'due_followups' => 0,
    'unread_notifications' => 0,
];

try {
    try { generateDueFollowupNotificationsForUser($pdo, (int)$_SESSION['user_id']); } catch (Throwable $e) {}
    $roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '');
    
    if (can('inquiries', 'view')) {
        $sql = "SELECT COUNT(*) FROM inquiries WHERE status = 'New' AND is_active = 1";
        $params = [];
        if ($roleSlug !== 'super_admin' && $roleSlug !== 'admin') {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = (int)$_SESSION['user_id'];
            $params[] = (int)$_SESSION['user_id'];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $counts['pending_inquiries'] = (int)$stmt->fetchColumn();
    }
} catch (Throwable $e) {}

try {
    if (can('followups', 'view')) {
        $sql = "SELECT COUNT(*) FROM followups f 
                LEFT JOIN inquiries i ON f.inquiry_id = i.id
                WHERE f.status IN ('Scheduled','Rescheduled') AND f.followup_date <= CURDATE() AND i.is_active = 1";
        $params = [];
        if ($roleSlug !== 'super_admin' && $roleSlug !== 'admin') {
            $sql .= " AND (i.assigned_to = ? OR i.created_by = ?)";
            $params[] = (int)$_SESSION['user_id'];
            $params[] = (int)$_SESSION['user_id'];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $counts['due_followups'] = (int)$stmt->fetchColumn();
    }
} catch (Throwable $e) {}

try {
    ensureNotificationsSchema($pdo);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->execute([(int)$_SESSION['user_id']]);
    $counts['unread_notifications'] = (int)$stmt->fetchColumn();
} catch (Throwable $e) {
    $counts['unread_notifications'] = 0;
}

echo json_encode($counts);
