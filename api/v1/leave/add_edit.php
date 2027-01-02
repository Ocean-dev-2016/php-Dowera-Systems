<?php
/**
 * Dowera API v1 — Leave Add / Edit
 * Endpoint: api/v1/leave/add_edit
 * Method: POST (JSON or multipart/form-data)
 * Requires: Authorization: Bearer <token>
 */

require_once __DIR__ . '/_leave_common.php';
apiRequireMethod('POST');

$user = validateApiToken($pdo);
ensureLeavesSchema($pdo);
ensureLeaveAppExtraColumns($pdo);
apiRequireAttendance($pdo, $user, 'leaves');

$flags = leaveApiRoleFlags($pdo, $user);
$userId = $flags['user_id'];
$canViewAll = $flags['can_view_all'];

$in = apiRequestData();
$id = (int)($in['edit_id'] ?? $in['id'] ?? 0);
$targetUserId = $canViewAll ? (int)($in['user_id'] ?? $userId) : $userId;
if ($targetUserId <= 0) $targetUserId = $userId;

$leaveTypeId = (int)($in['leave_type_id'] ?? 0);
$fromDate = leaveApiParseDate((string)($in['fromdate_time'] ?? $in['from_date'] ?? ''));

$mergedDayRaw = strtolower(trim((string)($in['fullday_firsthalf_secondhalf'] ?? '')));
$halfFullRaw = strtolower(trim((string)($in['halfday_fullday'] ?? '')));
$firstSecondRaw = strtolower(trim((string)($in['firsthalf_secondhalf'] ?? '')));
$dayPart = strtolower(trim((string)($in['day_part'] ?? '')));

if ($mergedDayRaw !== '') {
    if (strpos($mergedDayRaw, 'second') !== false || $mergedDayRaw === '2') {
        $dayPart = 'second_half';
    } elseif (strpos($mergedDayRaw, 'first') !== false || strpos($mergedDayRaw, 'half') !== false || $mergedDayRaw === '1') {
        $dayPart = 'first_half';
    } else {
        $dayPart = 'full';
    }
} elseif ($halfFullRaw !== '') {
    $isHalfInput = (strpos($halfFullRaw, 'half') !== false || $halfFullRaw === '1' || $halfFullRaw === 'true');
    if ($isHalfInput) {
        if (strpos($firstSecondRaw, 'second') !== false || $firstSecondRaw === '2') {
            $dayPart = 'second_half';
        } else {
            $dayPart = 'first_half';
        }
    } else {
        $dayPart = 'full';
    }
} elseif ($dayPart === '' && !empty($in['is_half_day'])) {
    $dayPart = 'first_half';
}
if (!in_array($dayPart, ['full', 'first_half', 'second_half'], true)) {
    $dayPart = 'full';
}

$isHalfDay = $dayPart !== 'full' ? 1 : 0;
$rawToDate = (string)($in['todate_time'] ?? $in['to_date'] ?? '');
$toDate = $isHalfDay ? $fromDate : ($rawToDate !== '' ? leaveApiParseDate($rawToDate) : $fromDate);
$reason = trim((string)($in['leave_reason'] ?? $in['reason'] ?? ''));
$latitude = trim((string)($in['latitude'] ?? ''));
$longitude = trim((string)($in['longitude'] ?? ''));

if ($id > 0) {
    if (!$flags['can_edit'] && !$flags['can_add']) {
        apiJson(403, 'Forbidden', new stdClass(), 403);
    }
} else {
    apiRequirePermission($pdo, $user, 'leaves', 'add');
}

if ($leaveTypeId <= 0 || $fromDate === '' || $toDate === '' || $reason === '') {
    apiJson(400, 'Please fill all required fields (leave_type_id, fromdate_time, leave_reason).', new stdClass(), 400);
}
if (strtotime($toDate) < strtotime($fromDate)) {
    apiJson(400, 'To Date cannot be before From Date.', new stdClass(), 400);
}

$ltChk = $pdo->prepare("SELECT id, type_name FROM leave_types WHERE id = ? AND is_active = 1 LIMIT 1");
$ltChk->execute([$leaveTypeId]);
$ltRow = $ltChk->fetch(PDO::FETCH_ASSOC);
if (!$ltRow) {
    apiJson(400, 'Selected Leave Type is invalid.', new stdClass(), 400);
}

// Check overlapping active leaves for same user (First Half + Second Half on same date is allowed)
$ov = $pdo->prepare("
    SELECT id, from_date, to_date, is_half_day, day_part
    FROM leaves
    WHERE user_id = ?
      AND id <> ?
      AND status IN ('Pending', 'Approved')
      AND from_date <= ?
      AND to_date >= ?
");
$ov->execute([$targetUserId, $id, $toDate, $fromDate]);
foreach ($ov->fetchAll(PDO::FETCH_ASSOC) as $ovRow) {
    $existPart = trim((string)($ovRow['day_part'] ?? ''));
    if (!in_array($existPart, ['full', 'first_half', 'second_half'], true)) {
        $existPart = !empty($ovRow['is_half_day']) ? 'first_half' : 'full';
    }
    $existFrom = (string)($ovRow['from_date'] ?? '');
    $existTo = (string)($ovRow['to_date'] ?? '');
    $sameSingleDay = ($fromDate === $toDate && $existFrom === $existTo && $fromDate === $existFrom);
    if ($sameSingleDay && $isHalfDay && $existPart !== 'full' && $existPart !== $dayPart) {
        continue;
    }
    apiJson(409, 'Leave already exists for overlapping dates.', new stdClass(), 409);
}

// Handle attachment (multipart file upload or existing URL string)
$attachmentPath = null;
$hasAttachmentInput = false;
if (!empty($_FILES['attachment']['name']) && (int)($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
    $origName = (string)$_FILES['attachment']['name'];
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'doc', 'docx'];
    if (!in_array($ext, $allowedExt, true)) {
        apiJson(400, 'Invalid attachment format. Allowed: jpg, jpeg, png, webp, pdf, doc, docx.', new stdClass(), 400);
    }
    $uploadDir = dirname(__DIR__, 3) . '/assets/uploads/leaves';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0775, true);
    }
    $fileName = 'leave_' . $targetUserId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destPath = $uploadDir . '/' . $fileName;
    if (!move_uploaded_file((string)$_FILES['attachment']['tmp_name'], $destPath)) {
        apiJson(500, 'Failed to upload attachment.', new stdClass(), 500);
    }
    $attachmentPath = 'assets/uploads/leaves/' . $fileName;
    $hasAttachmentInput = true;
} elseif (isset($in['attachment'])) {
    $attRaw = trim((string)$in['attachment']);
    if ($attRaw !== '') {
        if (defined('BASE_URL') && strpos($attRaw, BASE_URL) === 0) {
            $attRaw = ltrim(substr($attRaw, strlen(BASE_URL)), '/');
        }
        $attachmentPath = $attRaw;
        $hasAttachmentInput = true;
    }
}

$totalDays = $isHalfDay
    ? 0.5
    : (float)(floor((strtotime($toDate) - strtotime($fromDate)) / 86400) + 1);

if ($id > 0) {
    $curSt = $pdo->prepare("SELECT user_id, status, attachment FROM leaves WHERE id = ? LIMIT 1");
    $curSt->execute([$id]);
    $curRow = $curSt->fetch(PDO::FETCH_ASSOC);
    if (!$curRow) {
        apiJson(404, 'Leave record not found.', new stdClass(), 404);
    }
    $isOwnLeave = ((int)$curRow['user_id'] === $userId);
    $canEditThis = ($curRow['status'] === 'Pending') && ($isOwnLeave || ($canViewAll && $flags['can_edit']));
    if (!$canEditThis) {
        apiJson(403, 'Only pending leaves can be edited.', new stdClass(), 403);
    }

    $finalAttachment = $hasAttachmentInput ? $attachmentPath : ($curRow['attachment'] ?? null);
    $pdo->prepare("
        UPDATE leaves
        SET user_id = ?, leave_type_id = ?, from_date = ?, to_date = ?, total_days = ?, is_half_day = ?, day_part = ?, reason = ?, attachment = ?, latitude = ?, longitude = ?
        WHERE id = ?
    ")->execute([
        $targetUserId,
        $leaveTypeId,
        $fromDate,
        $toDate,
        $totalDays,
        $isHalfDay,
        $dayPart,
        $reason,
        $finalAttachment,
        $latitude !== '' ? $latitude : null,
        $longitude !== '' ? $longitude : null,
        $id,
    ]);

    $saved = leaveApiFetchById($pdo, $id);
    apiJson(200, 'Leave updated successfully.', $saved ? leaveApiFormatRow($saved) : new stdClass(), 200);
}

$pdo->prepare("
    INSERT INTO leaves (user_id, leave_type_id, from_date, to_date, total_days, is_half_day, day_part, reason, attachment, latitude, longitude, status, created_by)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)
")->execute([
    $targetUserId,
    $leaveTypeId,
    $fromDate,
    $toDate,
    $totalDays,
    $isHalfDay,
    $dayPart,
    $reason,
    $attachmentPath,
    $latitude !== '' ? $latitude : null,
    $longitude !== '' ? $longitude : null,
    $userId,
]);
$newLeaveId = (int)$pdo->lastInsertId();

// Notify Admin & Leave Approvers
try {
    $empSt = $pdo->prepare("SELECT COALESCE(NULLIF(TRIM(name),''), username) FROM users WHERE id = ? LIMIT 1");
    $empSt->execute([$targetUserId]);
    $empName = (string)($empSt->fetchColumn() ?: 'Employee');
    $dateLabel = ($fromDate === $toDate)
        ? date('d M Y', strtotime($fromDate))
        : (date('d M Y', strtotime($fromDate)) . ' - ' . date('d M Y', strtotime($toDate)));
    $partLabel = $dayPart === 'first_half' ? 'First Half' : ($dayPart === 'second_half' ? 'Second Half' : 'Full Day');
    $msg = $empName . ' applied for ' . $ltRow['type_name'] . ' (' . $dateLabel . ', ' . $partLabel . ', ' . $totalDays . ' day(s)).';
    $approvers = $pdo->query("
        SELECT DISTINCT u.id
        FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE u.is_active = 1
          AND (r.role_slug IN ('super_admin','admin','EMPLOYEE PERFORMANCE','hr') OR LOWER(r.role_name) = 'hr')
    ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    foreach ($approvers as $aid) {
        $aid = (int)$aid;
        if ($aid <= 0 || $aid === $userId) continue;
        pushNotification($pdo, $aid, 'New Leave Request', $msg, 'System', 'leave', $newLeaveId, BASE_URL . 'pages/leaves.php', $userId);
    }
} catch (Throwable $eN) {
}

$saved = leaveApiFetchById($pdo, $newLeaveId);
apiJson(201, 'Leave request submitted successfully.', $saved ? leaveApiFormatRow($saved) : ['id' => $newLeaveId], 201);

