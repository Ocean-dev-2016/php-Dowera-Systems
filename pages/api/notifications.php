<?php
defined('BASEPATH') or define('BASEPATH', true);
require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'msg' => 'Unauthenticated']);
    exit;
}

function notifJson(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

function fallbackNotificationUrl(array $row): string {
    $refType = (string)($row['reference_type'] ?? '');
    $refId = (int)($row['reference_id'] ?? 0);
    if ($refType === 'inquiry' && $refId > 0) {
        return BASE_URL . 'pages/inquiries.php#row-' . $refId;
    }
    if ($refType === 'followup' && $refId > 0) {
        return BASE_URL . 'pages/followups.php?edit=' . $refId;
    }
    if ($refType === 'visit' && $refId > 0) {
        return BASE_URL . 'pages/visits.php?edit=' . $refId;
    }
    if ($refType === 'attendance') {
        return BASE_URL . 'pages/attendance.php';
    }
    if ($refType === 'production') {
        return BASE_URL . 'pages/production.php';
    }
    if ($refType === 'leave') {
        return BASE_URL . 'pages/leaves.php';
    }
    return BASE_URL . 'pages/dashboard.php';
}

try {
    ensureNotificationsSchema($pdo);

    $action = (string)($_POST['action'] ?? $_GET['action'] ?? 'list');
    $userId = (int)($_SESSION['user_id'] ?? 0);
    try { generateDueFollowupNotificationsForUser($pdo, $userId); } catch (Throwable $e) {}
    try {
        $forcePending = !empty($_SESSION['_force_pending_entry_notif']);
        ensurePendingProductionEntryNotifications($pdo, $userId, $forcePending);
        if ($forcePending) {
            unset($_SESSION['_force_pending_entry_notif']);
        }
    } catch (Throwable $e) {}

    if ($action === 'mark_read') {
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) notifJson(['ok' => false, 'msg' => 'Invalid notification'], 422);
        $st = $pdo->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE id=? AND user_id=?");
        $st->execute([$id, $userId]);
        notifJson(['ok' => true]);
    }

    if ($action === 'mark_all_read') {
        $st = $pdo->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=? AND is_read=0");
        $st->execute([$userId]);
        notifJson(['ok' => true]);
    }

    if ($action === 'unread_count') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
        $st->execute([$userId]);
        notifJson(['ok' => true, 'unread' => (int)$st->fetchColumn()]);
    }

    $limit = (int)($_GET['limit'] ?? $_POST['limit'] ?? 12);
    if ($limit < 1) $limit = 12;
    if ($limit > 50) $limit = 50;

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
    $countStmt->execute([$userId]);
    $unread = (int)$countStmt->fetchColumn();

    // UNIX_TIMESTAMP = true UTC epoch (fixes live "5h ago" when topbar is IST)
    $listStmt = $pdo->prepare("
        SELECT
            id, title, message, type, reference_type, reference_id, link_url, is_read, created_at,
            UNIX_TIMESTAMP(created_at) AS created_unix
        FROM notifications
        WHERE user_id=?
        ORDER BY id DESC
        LIMIT $limit
    ");
    $listStmt->execute([$userId]);
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    $items = [];
    foreach ($rows as $r) {
        $url = trim((string)($r['link_url'] ?? ''));
        if ($url === '') $url = fallbackNotificationUrl($r);
        $unix = (int) ($r['created_unix'] ?? 0);
        if ($unix <= 0) {
            $unix = (int) (strtotime((string) ($r['created_at'] ?? '')) ?: 0);
        }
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
            'created_at_formatted' => $unix > 0 ? formatIstDateTime($unix, 'd M Y, h:i A') : (string)$r['created_at'],
            'time_ago' => $unix > 0 ? timeAgoFromTimestamp($unix) : timeAgo((string)$r['created_at']),
        ];
    }

    notifJson([
        'ok' => true,
        'unread' => $unread,
        'notifications' => $items,
    ]);
} catch (Throwable $e) {
    notifJson(['ok' => false, 'msg' => 'Failed to load notifications'], 500);
}
