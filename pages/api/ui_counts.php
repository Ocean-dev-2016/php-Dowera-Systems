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
    if (can('inquiries', 'view')) {
        $counts['pending_inquiries'] = (int)$pdo
            ->query("SELECT COUNT(*) FROM inquiries WHERE status = 'New' AND is_active = 1")
            ->fetchColumn();
    }
} catch (Throwable $e) {}

try {
    if (can('followups', 'view')) {
        $counts['due_followups'] = (int)$pdo
            ->query("SELECT COUNT(*) FROM followups WHERE status IN ('Scheduled','Rescheduled') AND followup_date <= CURDATE()")
            ->fetchColumn();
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
