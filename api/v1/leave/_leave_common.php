<?php
require_once __DIR__ . '/../_bootstrap.php';

function leaveApiRoleFlags(PDO $pdo, array $user): array {
    $userId = (int)($user['id'] ?? 0);
    $roleSlug = (string)($user['role_slug'] ?? '');
    $isAdmin = in_array($roleSlug, ['super_admin', 'admin'], true);
    $isHr = function_exists('isLeaveHrRole') ? isLeaveHrRole($roleSlug) : (strcasecmp($roleSlug, 'hr') === 0);
    $canViewAll = $isAdmin || $isHr || apiCan($pdo, $user, 'leaves', 'view_all');
    return [
        'user_id' => $userId,
        'role_slug' => $roleSlug,
        'is_admin' => $isAdmin,
        'is_hr' => $isHr,
        'can_approve' => $isAdmin || $isHr,
        'can_view_all' => $canViewAll,
        'can_add' => apiCan($pdo, $user, 'leaves', 'add'),
        'can_edit' => apiCan($pdo, $user, 'leaves', 'edit'),
        'can_delete' => $isAdmin || apiCan($pdo, $user, 'leaves', 'delete'),
    ];
}

function ensureLeaveAppExtraColumns(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $cols = [
        'attachment' => "ALTER TABLE leaves ADD COLUMN `attachment` varchar(255) DEFAULT NULL AFTER `reason`",
        'latitude' => "ALTER TABLE leaves ADD COLUMN `latitude` varchar(30) DEFAULT NULL AFTER `attachment`",
        'longitude' => "ALTER TABLE leaves ADD COLUMN `longitude` varchar(30) DEFAULT NULL AFTER `latitude`",
    ];
    foreach ($cols as $col => $sql) {
        try {
            $chk = $pdo->query("SHOW COLUMNS FROM leaves LIKE " . $pdo->quote($col))->fetch(PDO::FETCH_ASSOC);
            if (!$chk) {
                $pdo->exec($sql);
            }
        } catch (Throwable $e) {
        }
    }
}

function leaveApiParseDate(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') return '';
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
        return $m[1];
    }
    if (preg_match('/^(\d{2})-(\d{2})-(\d{4})/', $raw, $m)) {
        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }
    $ts = strtotime($raw);
    return $ts !== false ? date('Y-m-d', $ts) : '';
}

function leaveApiFormatRow(array $r): array {
    $dayPart = trim((string)($r['day_part'] ?? ''));
    if (!in_array($dayPart, ['full', 'first_half', 'second_half'], true)) {
        $dayPart = !empty($r['is_half_day']) ? 'first_half' : 'full';
    }
    $att = trim((string)($r['attachment'] ?? ''));
    if ($att !== '' && !preg_match('#^https?://#i', $att) && defined('BASE_URL')) {
        $att = BASE_URL . ltrim($att, '/');
    }
    return [
        'id' => (int)($r['id'] ?? 0),
        'user_id' => (int)($r['user_id'] ?? 0),
        'employee_name' => (string)($r['employee_name'] ?? ''),
        'leave_type_id' => (int)($r['leave_type_id'] ?? 0),
        'leave_type_name' => (string)($r['type_name'] ?? ''),
        'from_date' => (string)($r['from_date'] ?? ''),
        'to_date' => (string)($r['to_date'] ?? ''),
        'total_days' => (float)($r['total_days'] ?? 0),
        'fullday_firsthalf_secondhalf' => $dayPart === 'full' ? 'fullday' : $dayPart,
        'reason' => (string)($r['reason'] ?? ''),
        'leave_reason' => (string)($r['reason'] ?? ''),
        'attachment' => $att,
        'latitude' => (string)($r['latitude'] ?? ''),
        'longitude' => (string)($r['longitude'] ?? ''),
        'status' => (string)($r['status'] ?? 'Pending'),
        'action_remark' => (string)($r['action_remark'] ?? ''),
        'approved_by' => !empty($r['approved_by']) ? (int)$r['approved_by'] : null,
        'approver_name' => (string)($r['approver_name'] ?? ''),
        'approved_at' => (string)($r['approved_at'] ?? ''),
        'created_at' => (string)($r['created_at'] ?? ''),
    ];
}

function leaveApiFetchById(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("
        SELECT l.*,
               lt.type_name,
               COALESCE(NULLIF(TRIM(u.name),''), u.username) AS employee_name,
               COALESCE(NULLIF(TRIM(ap.name),''), ap.username) AS approver_name
        FROM leaves l
        JOIN leave_types lt ON lt.id = l.leave_type_id
        JOIN users u ON u.id = l.user_id
        LEFT JOIN users ap ON ap.id = l.approved_by
        WHERE l.id = ?
        LIMIT 1
    ");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

