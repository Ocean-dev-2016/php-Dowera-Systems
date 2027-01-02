<?php
// ─── Global Constants ───────────────────────────────────────
defined('BASEPATH') or define('BASEPATH', true);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

define('APP_NAME', 'Dowera LMS');
define('APP_COMPANY', 'Dowera Systems');
define('APP_TAGLINE', 'Because View is Important');
// ─── Base URL Detection ───────────────────────────────────────
if (!defined('BASE_URL')) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script_path = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $script_dir  = dirname($script_path);
    $base_root   = preg_replace('/(\/(pages|includes|config|setup|api|assets))(\/.*)?$/', '', $script_dir);
    define('BASE_URL', $protocol . $host . rtrim((string)$base_root, '/') . '/');
}


// ─── Redirect Helper ────────────────────────────────────────
function redirect(string $url): void {
    header("Location: " . BASE_URL . ltrim($url, '/'));
    exit();
}

// ─── Sanitize Input ─────────────────────────────────────────
function sanitize(string $input): string {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

// Detect MySQL duplicate key errors (e.g., UNIQUE constraint violations).
function dbIsDuplicateKey(Throwable $e): bool {
    if (!($e instanceof PDOException)) return false;
    $info = $e->errorInfo ?? null;
    if (is_array($info) && isset($info[1]) && (int)$info[1] === 1062) return true;
    $msg = (string)$e->getMessage();
    return str_contains($msg, 'SQLSTATE[23000]') && str_contains($msg, '1062');
}

// Flash messaging
function setFlash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function getFlash(): array {
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

// ─── Check if user is logged in ─────────────────────────────
function isLoggedIn(): bool {
    return isset($_SESSION['user_id']);
}

/**
 * Validate API Token from Bearer Header
 */
function validateApiToken($pdo) {
    $headers = getallheaders();
    $authHeader = (string)($headers['Authorization'] ?? $headers['authorization'] ?? '');
    
    if (preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        $token = $matches[1];
        $stmt = $pdo->prepare("
            SELECT u.*, r.role_name, r.role_slug 
            FROM users u
            JOIN roles r ON u.role_id = r.id
            JOIN users_tokens ut ON u.id = ut.user_id
            WHERE ut.token = ? AND (ut.expires_at IS NULL OR ut.expires_at > NOW())
            AND u.is_active = 1
        ");
        $stmt->execute([$token]);
        $user = $stmt->fetch();
        
        if ($user) return $user;
    }
    
    http_response_code(401);
    echo json_encode([
        'status'  => 401,
        'message' => 'Unauthorized',
        'data'    => new stdClass()
    ]);
    exit;
}

// ─── Require Authentication ─────────────────────────────────
function requireAuth(): void {
    if (!isLoggedIn()) {
        redirect('index.php');
    }

    // Keep permissions in sync with DB so menu + access checks reflect latest role updates
    // without requiring a logout/login cycle.
    $roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? null);
    if ($roleSlug !== 'super_admin') {
        global $pdo;
        if ($pdo instanceof PDO) {
            loadUserPermissions($pdo, (int)$_SESSION['user_id']);
        }
    }
}

// Legacy alias used in pages
function checkLogin(): void {
    requireAuth();
}

// ─── Permission Helpers ───────────────────────────────────────
function loadUserPermissions(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare("
        SELECT DISTINCT p.module, p.permission_key
        FROM users u
        INNER JOIN role_permissions rp ON rp.role_id = u.role_id AND rp.permission_id > 0
        INNER JOIN permissions p ON p.id = rp.permission_id AND p.id > 0
        WHERE u.id = ?
    ");
    $stmt->execute([$userId]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        // Normalize to avoid case/format mismatches between DB and code checks.
        $module = strtolower(trim((string)$row['module']));
        $key = strtolower(trim((string)$row['permission_key']));
        if ($module === '' || $key === '') continue;
        $map[$module][$key] = true;
    }
    $_SESSION['permissions'] = $map;
    $_SESSION['permissions_version'] = 1;
    return $map;
}

function permissions(): array {
    return $_SESSION['permissions'] ?? [];
}

function can(string $module, string $action): bool {
    if (!isset($_SESSION['user_id'])) return false;
    $roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? null);
    if ($roleSlug === 'super_admin') return true;

    $module = strtolower(trim($module));
    $action = strtolower(trim($action));
    // Reload from DB once per request so newly granted role rights apply without re-login
    static $permsLoadedThisRequest = false;
    global $pdo;
    if (!$permsLoadedThisRequest && $pdo instanceof PDO) {
        loadUserPermissions($pdo, (int) $_SESSION['user_id']);
        $permsLoadedThisRequest = true;
    } elseif (!isset($_SESSION['permissions']) || (int) ($_SESSION['permissions_version'] ?? 0) !== 1) {
        if ($pdo instanceof PDO) {
            loadUserPermissions($pdo, (int) $_SESSION['user_id']);
        }
    }
    return isset($_SESSION['permissions'][$module][$action]);
}

function requirePermission(string $module, string $action): void {
    if (!can($module, $action)) {
        http_response_code(403);
        include dirname(__DIR__) . '/pages/403.php';
        exit();
    }
}

// Backward compatibility
function hasPermission(PDO $pdo, int $userId, string $module, string $action): bool {
    if (!isset($_SESSION['permissions'])) {
        loadUserPermissions($pdo, $userId);
    }
    return can($module, $action);
}

// ─── Get Current User ────────────────────────────────────────
function getCurrentUser(PDO $pdo): ?array {
    if (!isset($_SESSION['user_id'])) return null;
    $stmt = $pdo->prepare("
        SELECT u.*, r.role_name, r.role_slug
        FROM users u
        JOIN roles r ON u.role_id = r.id
        WHERE u.id = ?
    ");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch() ?: null;
}

// ─── Generate Inquiry Number ─────────────────────────────────
function generateInquiryNo(PDO $pdo): string {
    // Global sequence: Inq-001, Inq-002, ...
    // Uses trailing numeric part from both old and new formats.
    $stmt = $pdo->query("
        SELECT MAX(CAST(SUBSTRING_INDEX(inquiry_no, '-', -1) AS UNSIGNED))
        FROM inquiries
        WHERE inquiry_no REGEXP '^[A-Za-z]+-[0-9]+$|^[A-Za-z]+-[0-9]{6}-[0-9]+$'
    ");
    $max = (int)($stmt->fetchColumn() ?: 0);
    $next = $max + 1;
    $pad = max(3, strlen((string)$next));
    return 'Inq-' . str_pad((string)$next, $pad, '0', STR_PAD_LEFT);
}

// Normalize any inquiry number format to display format: Inq-001
function normalizeInquiryNo(string $inquiryNo, ?int $fallbackId = null): string {
    $inquiryNo = trim($inquiryNo);
    if ($inquiryNo !== '') {
        if (preg_match('/(\d+)\s*$/', $inquiryNo, $m)) {
            $n = (int)$m[1];
            if ($n > 0) {
                $pad = max(3, strlen((string)$n));
                return 'Inq-' . str_pad((string)$n, $pad, '0', STR_PAD_LEFT);
            }
        }
    }
    $n = (int)($fallbackId ?? 0);
    if ($n > 0) {
        $pad = max(3, strlen((string)$n));
        return 'Inq-' . str_pad((string)$n, $pad, '0', STR_PAD_LEFT);
    }
    return 'Inq-000';
}

// ─── Time-ago helper ─────────────────────────────────────────
/**
 * Relative time from unix epoch (timezone-safe).
 * Prefer this over parsing datetime strings when UTC vs IST mismatch exists.
 */
function timeAgoFromTimestamp(int $timestamp): string {
    $sec = time() - $timestamp;
    if ($sec < 0) {
        $sec = 0;
    }
    if ($sec < 60) {
        return 'Just now';
    }
    if ($sec < 3600) {
        return (int) floor($sec / 60) . 'm ago';
    }
    if ($sec < 86400) {
        return (int) floor($sec / 3600) . 'h ago';
    }
    if ($sec < 86400 * 30) {
        return (int) floor($sec / 86400) . 'd ago';
    }
    if ($sec < 86400 * 365) {
        return (int) floor($sec / (86400 * 30)) . 'mo ago';
    }
    return (int) floor($sec / (86400 * 365)) . 'y ago';
}

/** Format unix timestamp in Asia/Kolkata for web UI. */
function formatIstDateTime(int $timestamp, string $format = 'd M Y, h:i A'): string {
    if ($timestamp <= 0) {
        return '';
    }
    try {
        $dt = new DateTime('@' . $timestamp);
        $dt->setTimezone(new DateTimeZone('Asia/Kolkata'));
        return $dt->format($format);
    } catch (Throwable $e) {
        return date($format, $timestamp);
    }
}

function timeAgo(string $datetime): string {
    $ts = strtotime(trim($datetime));
    if ($ts === false) {
        return '';
    }
    return timeAgoFromTimestamp($ts);
}

// ─── Format Indian Currency ──────────────────────────────────
function formatINR(float $amount): string {
    return '₹ ' . number_format($amount, 2);
}

// ─── Priority Badge ─────────────────────────────────────────
function priorityBadge(string $priority): string {
    $map = [
        'High'   => 'badge-danger',
        'Medium' => 'badge-warning',
        'Low'    => 'badge-success',
    ];
    $cls = $map[$priority] ?? 'badge-secondary';
    return "<span class=\"badge $cls\">$priority</span>";
}

// ─── Status Badge ────────────────────────────────────────────
function statusBadge(string $status): string {
    $map = [
        'New'           => 'status-new',
        'In Progress'   => 'status-progress',
        'Qualified'     => 'status-qualified',
        'Unqualified'   => 'status-unqualified',
        'Won'           => 'status-won',
        'Lost'          => 'status-lost',
        'On Hold'       => 'status-hold',
    ];
    $cls = $map[$status] ?? 'status-new';
    return "<span class=\"lms-status $cls\">$status</span>";
}

// Ensure notification table/columns exist on legacy databases.
function ensureNotificationsSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready) return;

    try {
        $pdo->query("SELECT id FROM notifications LIMIT 1");
    } catch (Throwable $e) {
        $ready = true;
        return;
    }
    try { $pdo->query("SELECT link_url FROM notifications LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec("ALTER TABLE notifications ADD COLUMN link_url VARCHAR(255) NULL AFTER reference_id"); } catch (Throwable $e2) {} }
    try { $pdo->query("SELECT created_by FROM notifications LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec("ALTER TABLE notifications ADD COLUMN created_by INT(11) NULL AFTER is_read"); } catch (Throwable $e2) {} }
    try { $pdo->query("SELECT read_at FROM notifications LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec("ALTER TABLE notifications ADD COLUMN read_at DATETIME NULL DEFAULT NULL AFTER is_read"); } catch (Throwable $e2) {} }
    try {
        $pdo->exec("ALTER TABLE notifications MODIFY COLUMN reference_type enum('inquiry','followup','visit','attendance','production','leave') DEFAULT NULL");
    } catch (Throwable $e) {}

    $ready = true;
}

// Do not auto-create followups. Import owns table creation.
function ensureFollowupsSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready) return;

    try {
        $pdo->query("SELECT id FROM followups LIMIT 1");
    } catch (Throwable $e) {
        // Table is absent until SQL import.
    }
    $ready = true;
}

// Create a notification for one user. Returns true when inserted.
function pushNotification(
    PDO $pdo,
    int $userId,
    string $title,
    string $message,
    string $type = 'Other',
    ?string $referenceType = null,
    ?int $referenceId = null,
    ?string $linkUrl = null,
    ?int $createdBy = null
): bool {
    if ($userId <= 0) return false;
    ensureNotificationsSchema($pdo);

    $allowedTypes = ['Followup Reminder', 'Inquiry Assigned', 'Visit Reminder', 'System', 'Other'];
    if (!in_array($type, $allowedTypes, true)) $type = 'Other';

    $allowedRefs = ['inquiry', 'followup', 'visit', 'attendance', 'production', 'leave'];
    if ($referenceType !== null && !in_array($referenceType, $allowedRefs, true)) {
        $referenceType = null;
    }

    $title = trim($title);
    $message = trim($message);
    if ($title === '' || $message === '') return false;

    $stmt = $pdo->prepare("
        INSERT INTO notifications
            (user_id, title, message, type, reference_type, reference_id, link_url, is_read, created_by)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, 0, ?)
    ");
    $inserted = $stmt->execute([
        $userId,
        substr($title, 0, 200),
        $message,
        $type,
        $referenceType,
        ($referenceId && $referenceId > 0) ? $referenceId : null,
        $linkUrl !== null ? substr(trim($linkUrl), 0, 255) : null,
        ($createdBy && $createdBy > 0) ? $createdBy : null,
    ]);

    if ($inserted) {
        try {
            $fcmStmt = $pdo->prepare("SELECT fcm_token FROM users WHERE id = ? AND is_active = 1");
            $fcmStmt->execute([$userId]);
            $fcmToken = $fcmStmt->fetchColumn();

            if (!empty($fcmToken)) {
                require_once __DIR__ . '/firebase.php';
                $extraData = [
                    'reference_type' => (string)($referenceType ?? ''),
                    'reference_id' => (string)($referenceId ?? ''),
                    'type' => (string)$type
                ];
                sendFirebaseNotification($fcmToken, $title, $message, $extraData);
            }
        } catch (Throwable $e) {
            error_log("FCM trigger failed in pushNotification: " . $e->getMessage());
        }
    }

    return $inserted;
}

/**
 * After admin approve/reject, mark the original leave-request notifications as read
 * and show the decision on those same notifications.
 */
function resolveLeaveRequestNotifications(PDO $pdo, int $leaveId, string $status, string $remark = ''): void {
    if ($leaveId <= 0) {
        return;
    }
    $status = trim($status);
    if (!in_array($status, ['Approved', 'Rejected', 'Cancelled'], true)) {
        return;
    }

    try {
        ensureNotificationsSchema($pdo);
        $newTitle = 'Leave ' . $status;
        $statusText = ($status === 'Cancelled') ? 'Leave Cancelled' : ('Admin ' . $status);
        $remark = trim($remark);
        if ($remark !== '') {
            $statusText .= ' — ' . $remark;
        }

        $st = $pdo->prepare("
            SELECT id, message
            FROM notifications
            WHERE reference_id = ?
              AND title = 'New Leave Request'
              AND (reference_type = 'leave' OR reference_type IS NULL OR reference_type = '')
        ");
        $st->execute([$leaveId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (!$rows) {
            return;
        }

        $upd = $pdo->prepare("
            UPDATE notifications
            SET title = ?, message = ?, reference_type = 'leave', is_read = 1, read_at = NOW()
            WHERE id = ?
        ");
        foreach ($rows as $row) {
            $msg = trim((string) ($row['message'] ?? ''));
            if ($msg === '') {
                $msg = $statusText;
            } elseif (stripos($msg, $statusText) === false) {
                $msg = rtrim($msg, " \t.") . '. ' . $statusText . '.';
            }
            $upd->execute([$newTitle, $msg, (int) $row['id']]);
        }
    } catch (Throwable $eLeaveNotif) {
    }
}

/**
 * Hammer reminder via bell notifications: staff pending unlocked stages until entry done.
 * Normal: one unread at a time; after mark-read, 10 min cooldown before re-push.
 * $force=true (fresh login): ignore cooldown / existing unread and push again if still pending.
 */
function ensurePendingProductionEntryNotifications(PDO $pdo, int $userId, bool $force = false): int {
    if ($userId <= 0) {
        return 0;
    }
    ensureNotificationsSchema($pdo);
    ensureProductionOrdersSchema($pdo);
    ensureProductionPlanningExtraCols($pdo);

    [$isAdminView, $mappedTypes] = getUserPlanningAccess($pdo, $userId);
    if ($isAdminView || !$mappedTypes) {
        return 0;
    }

    $myTypes = [];
    foreach ($mappedTypes as $t) {
        if (canUpdatePlanningType($pdo, $t, $userId)) {
            $myTypes[] = $t;
        }
    }
    $myTypes = array_values(array_unique($myTypes));
    if (!$myTypes) {
        return 0;
    }

    $labels = [
        'raw_material' => 'Raw Material Planning',
        'hardware' => 'Hardware Planning',
        'measurement_inform' => 'Informing to take Measurements',
        'final_measurement' => 'Final Measurement Status & Date',
        'final_production_approval' => 'Final Production Approval',
        'final_production_size' => 'Final Production Size',
        'production_report_print' => 'Production Report Print',
        'production_report_cross_check' => 'Production Report Cross check',
        'production_planning_report' => 'Production Planning as per Report',
        'plited_integrated_order' => 'Plited & Integrated Order Status',
        'material_coating' => 'Material Coating',
        'hardware_status' => 'Hardware Status',
        'glass_order_intimation' => 'Glass Order Intimation status',
        'glass_type_plant_site' => 'Glass Type / Ordered Qty / Exp. Delivery',
        'glass_order' => 'Glass Order Status',
        'glass_received' => 'Glass received Status',
        'fabrication' => 'Fabrication',
        'expected_completion' => 'Expected Completion Date',
        'quality_check' => 'Quality Check',
        'packing' => 'Packing',
        'dispatch' => 'Dispatch Status & Date',
        'installation' => 'Installation / Frame & Glass Lifting',
    ];

    // Always this logged-in user's role (own pending only)
    $rs = $pdo->prepare("SELECT r.role_slug FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
    $rs->execute([$userId]);
    $roleSlug = (string) ($rs->fetchColumn() ?: '');

    // Lead Person (sales): only own assigned / lead projects — not other salespersons' orders
    if ($roleSlug === 'sales_executive') {
        $uMeta = $pdo->prepare("SELECT name, username FROM users WHERE id = ? LIMIT 1");
        $uMeta->execute([$userId]);
        $uRow = $uMeta->fetch(PDO::FETCH_ASSOC) ?: [];
        $uName = trim((string) ($uRow['name'] ?? ''));
        $uUser = trim((string) ($uRow['username'] ?? ''));
        $ordSt = $pdo->prepare("
            SELECT po.id, po.project_no, po.project_name, COALESCE(po.installation_client_scope, 0) AS installation_client_scope
            FROM production_orders po
            WHERE COALESCE(po.is_active, 1) = 1
              AND (
                EXISTS (SELECT 1 FROM inquiries i WHERE i.id = po.inquiry_id AND i.assigned_to = ?)
                OR (? <> '' AND UPPER(TRIM(po.lead_name)) = UPPER(?))
                OR (? <> '' AND UPPER(TRIM(po.lead_name)) = UPPER(?))
                OR po.created_by = ?
                OR EXISTS (
                    SELECT 1 FROM customers c
                    WHERE c.id = po.customer_id
                      AND (c.assigned_to = ? OR c.created_by = ?)
                )
              )
            ORDER BY po.id DESC
            LIMIT 200
        ");
        $ordSt->execute([$userId, $uName, $uName, $uUser, $uUser, $userId, $userId, $userId]);
        $orders = $ordSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } else {
        $orders = $pdo->query("SELECT id, project_no, project_name, COALESCE(installation_client_scope, 0) AS installation_client_scope FROM production_orders WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    $clearStmt = $pdo->prepare("
        UPDATE notifications
        SET is_read = 1
        WHERE user_id = ? AND is_read = 0 AND title = 'Pending Entry Reminder'
    ");

    if (!$orders) {
        $clearStmt->execute([$userId]);
        return 0;
    }

    $oidList = array_map(static fn($o) => (int) $o['id'], $orders);
    $ph = implode(',', array_fill(0, count($oidList), '?'));
    $needTypes = array_values(array_unique(array_merge($myTypes, [
        'measurement_inform',
        'final_production_approval',
        'final_production_size',
        'production_report_print',
        'dispatch',
    ])));
    $typePh = implode(',', array_fill(0, count($needTypes), '?'));
    $pSt = $pdo->prepare("
        SELECT production_order_id, planning_type, status_id, measured_qty, status_date, complete_date, plant_exp_date, site_exp_date, plant_qty, site_qty, frame_lifting, glass_lifting
        FROM production_order_planning
        WHERE production_order_id IN ($ph) AND planning_type IN ($typePh)
    ");
    $pSt->execute(array_merge($oidList, $needTypes));
    $planBy = [];
    foreach ($pSt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
        $planBy[(int) $pr['production_order_id']][(string) $pr['planning_type']] = $pr;
    }

    $isStageSet = static function (string $type, ?array $row): bool {
        if (!$row) {
            return false;
        }
        if ($type === 'glass_type_plant_site') {
            $hasQty = ($row['plant_qty'] !== null && $row['plant_qty'] !== '')
                || ($row['site_qty'] !== null && $row['site_qty'] !== '');
            if (!$hasQty) {
                return false;
            }
            $pq = (int) ($row['plant_qty'] ?? 0);
            $sq = (int) ($row['site_qty'] ?? 0);
            $plantExp = $row['plant_exp_date'] ?? ($row['status_date'] ?? null);
            $siteExp = $row['site_exp_date'] ?? ($row['complete_date'] ?? null);
            if ($pq > 0 && empty($plantExp)) {
                return false;
            }
            if ($sq > 0 && empty($siteExp)) {
                return false;
            }
            return true;
        }
        if ($type === 'installation') {
            $frame = trim((string) ($row['frame_lifting'] ?? ''));
            $glass = trim((string) ($row['glass_lifting'] ?? ''));
            return $frame !== '' && $glass !== ''
                && $row['measured_qty'] !== null && $row['measured_qty'] !== '';
        }
        if ($type === 'glass_received') {
            // Status alone is enough (plant/site qty optional)
            return !empty($row['status_id']);
        }
        if ($type === 'expected_completion') {
            return !empty($row['status_date']);
        }
        if ($type === 'dispatch') {
            return !empty($row['status_id']) && !empty($row['status_date']);
        }
        return !empty($row['status_id']);
    };

    $holdOrderIds = [];
    $approvedOrderIds = [];
    try {
        $holdSt = $pdo->prepare("
            SELECT pop.production_order_id, pps.status_name, pop.updated_at
            FROM production_order_planning pop
            LEFT JOIN planning_status_masters pps ON pps.id = pop.status_id
            WHERE pop.production_order_id IN ($ph)
              AND pop.planning_type = 'final_production_approval'
            ORDER BY pop.updated_at ASC
        ");
        $holdSt->execute($oidList);
        $latestFpa = [];
        foreach ($holdSt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $holdRow) {
            $latestFpa[(int) ($holdRow['production_order_id'] ?? 0)] = strtolower(trim((string) ($holdRow['status_name'] ?? '')));
        }
        foreach ($latestFpa as $holdOid => $holdName) {
            if ($holdOid > 0 && $holdName === 'hold') {
                $holdOrderIds[$holdOid] = true;
            }
            if ($holdOid > 0 && in_array($holdName, ['go ahead', 'priority'], true)) {
                $approvedOrderIds[$holdOid] = true;
            }
        }
    } catch (Throwable $eHold) {
        $holdOrderIds = [];
    }

    $stageKeys = array_keys($labels);
    $fpaGateStages = array_slice($stageKeys, (int) array_search('final_production_approval', $stageKeys, true) + 1);

    // Group pending stages by project so reminder reads project-wise
    $pendingByProject = [];
    foreach ($orders as $o) {
        $oid = (int) $o['id'];
        $isClientScope = !empty($o['installation_client_scope']);
        if ($isClientScope && $roleSlug === 'final_measurement_planning') {
            continue; // Gautam does not handle Client Scope orders
        }
        if (!empty($holdOrderIds[$oid])) {
            continue;
        }
        $projectNo = trim((string) ($o['project_no'] ?? ''));
        if ($projectNo === '') {
            $projectNo = '#' . $oid;
        }
        $projectName = trim((string) ($o['project_name'] ?? ''));
        $plans = $planBy[$oid] ?? [];
        $miOk = $isStageSet('measurement_inform', $plans['measurement_inform'] ?? null);
        $fpaOk = !empty($approvedOrderIds[$oid]);
        $dollyOk = $isStageSet('final_production_size', $plans['final_production_size'] ?? null);
        $dollyCompleteOk = $dollyOk && !empty($plans['final_production_size']['complete_date']);
        $dishaOk = $isStageSet('production_report_print', $plans['production_report_print'] ?? null);
        $crossCheckOk = $isStageSet('production_report_cross_check', $plans['production_report_cross_check'] ?? null);
        $dispatchOk = $isStageSet('dispatch', $plans['dispatch'] ?? null);

        $stageLabels = [];
        foreach ($myTypes as $type) {
            if ($type === 'glass_ordered_qty' || $type === 'glass_exp_delivery' || $type === 'material_lifting' || $type === 'glass_lifting') {
                continue; // removed — merged into other stages
            }
            if ($isClientScope && in_array($type, ['measurement_inform', 'installation'], true)) {
                continue; // hidden for everyone when Installation in Client Scope is checked
            }
            if (!$fpaOk && in_array($type, $fpaGateStages, true)) {
                continue;
            }
            $locked = false;
            if ($type === 'final_measurement') {
                $locked = !$isClientScope && !$miOk;
            } elseif ($type === 'final_production_size') {
                $locked = !$fpaOk;
            } elseif ($type === 'production_report_print') {
                $locked = !$fpaOk || !$dollyCompleteOk;
            } elseif ($type === 'production_report_cross_check') {
                $locked = !($dollyOk && $dishaOk);
            } elseif ($type === 'production_planning_report') {
                $locked = !$crossCheckOk;
            } elseif ($type === 'installation') {
                // Client Scope: installation is handled by Lead Person, so notify even before Dispatch.
                $locked = !$isClientScope && !$dispatchOk;
            }
            if ($locked) {
                continue;
            }
            if ($isStageSet($type, $plans[$type] ?? null)) {
                continue;
            }
            $stageLabels[] = $labels[$type] ?? $type;
        }
        if (!$stageLabels) {
            continue;
        }
        $head = $projectNo;
        if ($projectName !== '' && strcasecmp($projectName, $projectNo) !== 0) {
            $head .= ' (' . $projectName . ')';
        }
        $pendingByProject[] = [
            'head' => $head,
            'stages' => $stageLabels,
        ];
    }

    if (!$pendingByProject) {
        $clearStmt->execute([$userId]);
        return 0;
    }

    $maxProjects = 8;
    $projectLines = [];
    foreach (array_slice($pendingByProject, 0, $maxProjects) as $row) {
        $projectLines[] = $row['head'] . "\n  • " . implode("\n  • ", $row['stages']);
    }
    $msg = "Your production entries are still pending. Please update them.\n\n" . implode("\n\n", $projectLines);
    $moreProjects = count($pendingByProject) - $maxProjects;
    if ($moreProjects > 0) {
        $msg .= "\n\n+ " . $moreProjects . ' more project' . ($moreProjects === 1 ? '' : 's');
    }

    if ($force) {
        // Fresh login (same day or next day): clear old pending reminders, push a new unread one
        $clearStmt->execute([$userId]);
    } else {
        // Keep existing unread reminder visible until user marks it as read —
        // refresh message so project-wise list stays current
        $unreadStmt = $pdo->prepare("
            SELECT id FROM notifications
            WHERE user_id = ? AND title = 'Pending Entry Reminder' AND is_read = 0
            ORDER BY id DESC LIMIT 1
        ");
        $unreadStmt->execute([$userId]);
        $unreadId = (int) ($unreadStmt->fetchColumn() ?: 0);
        if ($unreadId > 0) {
            try {
                $pdo->prepare("UPDATE notifications SET message = ? WHERE id = ? AND user_id = ?")
                    ->execute([$msg, $unreadId, $userId]);
            } catch (Throwable $eUp) {
            }
            return 0;
        }

        // After user marks as read, wait 10 minutes before showing the reminder again
        $cooldownStmt = $pdo->prepare("
            SELECT id FROM notifications
            WHERE user_id = ? AND title = 'Pending Entry Reminder' AND is_read = 1
              AND COALESCE(read_at, created_at) >= (NOW() - INTERVAL 10 MINUTE)
            ORDER BY id DESC LIMIT 1
        ");
        $cooldownStmt->execute([$userId]);
        if ($cooldownStmt->fetchColumn()) {
            return 0;
        }
    }

    // Notify only this logged-in user — never broadcast
    $ok = pushNotification(
        $pdo,
        $userId,
        'Pending Entry Reminder',
        $msg,
        'System',
        'production',
        null,
        defined('BASE_URL') ? (BASE_URL . 'pages/production.php') : '/pages/production.php',
        null
    );
    return $ok ? 1 : 0;
}

/** Notify all active users (optionally skip actor). Returns count inserted. */
function pushNotificationToActiveUsers(
    PDO $pdo,
    string $title,
    string $message,
    string $type = 'System',
    ?string $referenceType = null,
    ?int $referenceId = null,
    ?string $linkUrl = null,
    ?int $createdBy = null,
    ?int $excludeUserId = null
): int {
    ensureNotificationsSchema($pdo);
    $ids = $pdo->query("SELECT id FROM users WHERE is_active = 1")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $n = 0;
    foreach ($ids as $uid) {
        $uid = (int) $uid;
        if ($uid <= 0) continue;
        if ($excludeUserId && $uid === (int) $excludeUserId) continue;
        if (pushNotification($pdo, $uid, $title, $message, $type, $referenceType, $referenceId, $linkUrl, $createdBy)) {
            $n++;
        }
    }
    return $n;
}

// Generate follow-up reminders due by date/time for one user (idempotent).
function generateDueFollowupNotificationsForUser(PDO $pdo, int $userId): int {
    if ($userId <= 0) return 0;
    ensureNotificationsSchema($pdo);
    ensureFollowupsSchema($pdo);

    $sql = "
        SELECT
            f.id AS followup_id,
            f.inquiry_id,
            f.followup_date,
            f.followup_time,
            i.inquiry_no,
            COALESCE(
                CASE
                    WHEN i.lead_type='Dealer' THEN d.dealer_name
                    WHEN i.lead_type='Architect' THEN a.architect_name
                    WHEN i.lead_type='Customer' THEN c.customer_name
                    ELSE i.basic_customer_name
                END,
                'Direct'
            ) AS lead_name
        FROM followups f
        JOIN inquiries i ON i.id = f.inquiry_id
        LEFT JOIN dealers d ON i.dealer_id = d.id
        LEFT JOIN architects a ON i.architect_id = a.id
        LEFT JOIN customers c ON i.customer_id = c.id
        LEFT JOIN notifications n
            ON n.user_id = i.assigned_to
           AND n.reference_type = 'followup'
           AND n.reference_id = f.id
           AND n.type = 'Followup Reminder'
        WHERE i.assigned_to = ?
          AND i.is_active = 1
          AND f.status IN ('Scheduled','Rescheduled')
          AND f.followup_date <= CURDATE()
          AND n.id IS NULL
        ORDER BY f.followup_date ASC, COALESCE(f.followup_time, '00:00:00') ASC, f.id ASC
        LIMIT 50
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;

    $created = 0;
    $existsStmt = $pdo->prepare("
        SELECT id
        FROM notifications
        WHERE user_id = ?
          AND reference_type = 'followup'
          AND reference_id = ?
          AND type = 'Followup Reminder'
        LIMIT 1
    ");
    foreach ($rows as $r) {
        $followupId = (int)$r['followup_id'];
        $existsStmt->execute([$userId, $followupId]);
        if ($existsStmt->fetchColumn()) continue;

        $inqNo = normalizeInquiryNo((string)($r['inquiry_no'] ?? ''), (int)($r['inquiry_id'] ?? 0));
        $lead = (string)($r['lead_name'] ?? 'Lead');
        $datePart = '';
        if (!empty($r['followup_date'])) {
            $datePart = date('d M Y', strtotime((string)$r['followup_date']));
        }
        $timePart = '';
        if (!empty($r['followup_time'])) {
            $timePart = date('h:i A', strtotime((string)$r['followup_time']));
        }
        $when = trim($datePart . ($timePart !== '' ? (' ' . $timePart) : ''));
        $message = $inqNo . ' follow-up due' . ($when !== '' ? (' at ' . $when) : '') . ' for ' . $lead;
        $ok = pushNotification(
            $pdo,
            $userId,
            'Follow-up Reminder',
            $message,
            'Followup Reminder',
            'followup',
            $followupId,
            BASE_URL . 'pages/followups.php?edit=' . $followupId,
            null
        );
        if ($ok) $created++;
    }

    return $created;
}

/**
 * Create Manual / From Won Inquiry follows Production Orders → Add.
 */
function canCreateProductionOrder(): bool {
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    $role = (string) ($_SESSION['role_slug'] ?? ($_SESSION['role'] ?? ''));
    if (in_array($role, ['super_admin', 'admin'], true)) {
        return true;
    }
    return can('production', 'add');
}

function productionNextRowId(PDO $pdo, string $table): int {
    $next = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM `{$table}`")->fetchColumn();
    return max(1, $next);
}

function productionPermissionId(PDO $pdo, string $module, string $key, string $label): int {
    $st = $pdo->prepare("SELECT id FROM permissions WHERE module = ? AND permission_key = ? AND id > 0 ORDER BY id DESC LIMIT 1");
    $st->execute([$module, $key]);
    $id = (int) ($st->fetchColumn() ?: 0);
    if ($id > 0) {
        $pdo->prepare("UPDATE permissions SET label = ? WHERE module = ? AND permission_key = ?")
            ->execute([$label, $module, $key]);
        return $id;
    }
    $id = productionNextRowId($pdo, 'permissions');
    $pdo->prepare("INSERT INTO permissions (id, module, permission_key, label) VALUES (?, ?, ?, ?)")
        ->execute([$id, $module, $key, $label]);
    return $id;
}

function productionRoleHasPermission(PDO $pdo, int $roleId, int $permissionId): bool {
    $st = $pdo->prepare("SELECT 1 FROM role_permissions WHERE role_id = ? AND permission_id = ? LIMIT 1");
    $st->execute([$roleId, $permissionId]);
    return (bool) $st->fetchColumn();
}

function productionGrantPermission(PDO $pdo, int $roleId, int $permissionId): void {
    if ($roleId <= 0 || $permissionId <= 0 || productionRoleHasPermission($pdo, $roleId, $permissionId)) {
        return;
    }
    $pdo->prepare("INSERT INTO role_permissions (id, role_id, permission_id) VALUES (?, ?, ?)")
        ->execute([productionNextRowId($pdo, 'role_permissions'), $roleId, $permissionId]);
}

/** New roles always start with Dashboard → View so login can land on the dashboard. */
function grantDefaultNewRolePermissions(PDO $pdo, int $roleId): void {
    if ($roleId <= 0) {
        return;
    }
    $dashId = productionPermissionId($pdo, 'dashboard', 'view', 'View Dashboard');
    productionGrantPermission($pdo, $roleId, $dashId);
}

/**
 * Separate submenu rights:
 * Production Dashboard → view
 * Production Orders → view / add (Create Manual + From Won Inquiry) / edit / delete
 */
function ensureProductionMenuRights(PDO $pdo): void {
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    try {
        $dashId = productionPermissionId($pdo, 'production_dashboard', 'view', 'View Production Dashboard');
        $addId = productionPermissionId($pdo, 'production', 'add', 'Create Manual / From Won Inquiry');
        productionPermissionId($pdo, 'production', 'view', 'View Production Orders');

        $flag = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1");
        $flag->execute(['prod_menu_rights_v1']);
        $done = (string) ($flag->fetchColumn() ?: '') === '1';
        if ($done) {
            return;
        }

        $roleIds = $pdo->query("
            SELECT DISTINCT rp.role_id
            FROM role_permissions rp
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE p.module = 'production' AND p.permission_key = 'view' AND rp.role_id > 0
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $superIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin', 'admin')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach (array_unique(array_map('intval', array_merge($roleIds, $superIds))) as $roleId) {
            productionGrantPermission($pdo, $roleId, $dashId);
        }

        $createRoleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('sales_executive', 'support')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($createRoleIds as $roleId) {
            productionGrantPermission($pdo, (int) $roleId, $addId);
        }

        $exists = $pdo->prepare("SELECT id FROM settings WHERE setting_key = ? LIMIT 1");
        $exists->execute(['prod_menu_rights_v1']);
        $settingId = (int) ($exists->fetchColumn() ?: 0);
        if ($settingId > 0) {
            $pdo->prepare("UPDATE settings SET setting_value = '1' WHERE id = ?")->execute([$settingId]);
        } else {
            $pdo->prepare("INSERT INTO settings (id, setting_key, setting_value, setting_group) VALUES (?, ?, '1', 'production')")
                ->execute([productionNextRowId($pdo, 'settings'), 'prod_menu_rights_v1']);
        }
    } catch (Throwable $e) {
    }
}

/**
 * Seed production module permissions and grant to Super Admin role.
 */
function ensureProductionPermissions(PDO $pdo): void {
    ensureProductionMenuRights($pdo);
    static $ready = false;
    if ($ready || !empty($_SESSION['_prod_perm_seeded'])) {
        $ready = true;
        return;
    }
    try {
        $permSeed = [
            ['production', 'view', 'View Production Orders'],
            ['production', 'add', 'Create Production Orders'],
            ['production', 'edit', 'Edit Production Orders'],
            ['production', 'delete', 'Delete Production Orders'],
            ['production', 'update_planning', 'Update Production Planning Status'],
        ];
        $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
        foreach ($permSeed as $p) {
            $ins->execute($p);
        }

        $permIds = $pdo->query("SELECT id FROM permissions WHERE module = 'production'")->fetchAll(PDO::FETCH_COLUMN);
        $roleIds = $pdo->query("SELECT id FROM roles WHERE role_slug = 'super_admin'")->fetchAll(PDO::FETCH_COLUMN);
        if ($permIds && $roleIds) {
            $link = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            foreach ($roleIds as $rid) {
                foreach ($permIds as $pid) {
                    $link->execute([(int) $rid, (int) $pid]);
                }
            }
        }
        $_SESSION['_prod_perm_seeded'] = 1;
        $ready = true;
    } catch (Throwable $e) {
    }
}

/**
 * Planning status current values + history + assignees schema.
 */
function ensureProductionPlanningSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready || !empty($_SESSION['_prod_plan_schema'])) {
        $ready = true;
        ensureProductionPlanningExtraCols($pdo);
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `production_order_planning` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `production_order_id` int(11) NOT NULL,
            `planning_type` varchar(50) NOT NULL,
            `status_id` int(11) DEFAULT NULL,
            `updated_by` int(11) DEFAULT NULL,
            `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_order_type` (`production_order_id`,`planning_type`),
            KEY `idx_pop_status` (`status_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `production_planning_history` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `production_order_id` int(11) NOT NULL,
            `planning_type` varchar(50) NOT NULL,
            `old_status_id` int(11) DEFAULT NULL,
            `new_status_id` int(11) DEFAULT NULL,
            `old_status_name` varchar(1000) DEFAULT NULL,
            `new_status_name` varchar(1000) DEFAULT NULL,
            `changed_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_pph_order_type` (`production_order_id`,`planning_type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `planning_type_roles` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `planning_type` varchar(50) NOT NULL,
            `role_id` int(11) NOT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_type_role` (`planning_type`,`role_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Drop legacy remark column if it exists (once)
    try {
        $pdo->query("SELECT remark FROM production_planning_history LIMIT 1");
        $pdo->exec("ALTER TABLE production_planning_history DROP COLUMN remark");
    } catch (Throwable $e) {
    }
    $_SESSION['_prod_plan_schema'] = 1;
    $ready = true;
    ensureProductionPlanningExtraCols($pdo);
}

/** Extra planning fields: measured qty, dates, plant/site glass qty, vendor, estimation, reason. */
function ensureProductionPlanningExtraCols(PDO $pdo): void {
    static $ready = false;
    if ($ready) {
        return;
    }
    if (!empty($_SESSION['_prod_plan_extra_cols_v18'])) {
        try {
            $pdo->query("SELECT `site_estimation_no` FROM production_order_planning LIMIT 1");
            $pdo->query("SELECT `plant_status_id` FROM production_order_planning LIMIT 1");
            $pdo->query("SELECT `site_status_id` FROM production_order_planning LIMIT 1");
            $pdo->query("SELECT `plant_exp_date` FROM production_order_planning LIMIT 1");
            $pdo->query("SELECT `site_exp_date` FROM production_order_planning LIMIT 1");
            $pdo->query("SELECT `plant_order_date` FROM production_order_planning LIMIT 1");
            $pdo->query("SELECT `plant_vendor_id` FROM production_order_planning LIMIT 1");
            $pdo->query("SELECT `plant_estimation_no` FROM production_order_planning LIMIT 1");
            try {
                $pdo->exec("
                    UPDATE production_order_planning
                    SET plant_exp_date = COALESCE(plant_exp_date, status_date),
                        site_exp_date = COALESCE(site_exp_date, complete_date),
                        status_date = NULL,
                        complete_date = NULL
                    WHERE planning_type = 'glass_type_plant_site'
                      AND (status_date IS NOT NULL OR complete_date IS NOT NULL)
                ");
            } catch (Throwable $eGtExpFast) {
            }
            try {
                $pdo->exec("
                    UPDATE production_order_planning
                    SET plant_order_date = COALESCE(plant_order_date, status_date),
                        plant_vendor_id = COALESCE(NULLIF(plant_vendor_id, 0), NULLIF(vendor_id, 0)),
                        plant_estimation_no = COALESCE(NULLIF(TRIM(plant_estimation_no), ''), NULLIF(TRIM(estimation_no), '')),
                        status_date = NULL,
                        vendor_id = NULL,
                        estimation_no = NULL,
                        updated_at = updated_at
                    WHERE planning_type = 'glass_order'
                      AND (status_date IS NOT NULL OR vendor_id IS NOT NULL OR estimation_no IS NOT NULL)
                ");
            } catch (Throwable $eGoPlantFast) {
            }
            $ready = true;
            return;
        } catch (Throwable $e) {
            // Session flag can stay set after a DB re-import that dropped this column.
        }
    }
    $cols = [
        'measured_qty' => "ALTER TABLE production_order_planning ADD COLUMN measured_qty INT(11) DEFAULT NULL AFTER status_id",
        'status_date' => "ALTER TABLE production_order_planning ADD COLUMN status_date DATE DEFAULT NULL AFTER measured_qty",
        'complete_date' => "ALTER TABLE production_order_planning ADD COLUMN complete_date DATE DEFAULT NULL AFTER status_date",
        'plant_qty' => "ALTER TABLE production_order_planning ADD COLUMN plant_qty INT(11) DEFAULT NULL AFTER complete_date",
        'site_qty' => "ALTER TABLE production_order_planning ADD COLUMN site_qty INT(11) DEFAULT NULL AFTER plant_qty",
        'vendor_id' => "ALTER TABLE production_order_planning ADD COLUMN vendor_id INT(11) DEFAULT NULL AFTER site_qty",
        'estimation_no' => "ALTER TABLE production_order_planning ADD COLUMN estimation_no VARCHAR(120) DEFAULT NULL AFTER vendor_id",
        'site_order_date' => "ALTER TABLE production_order_planning ADD COLUMN site_order_date DATE DEFAULT NULL AFTER estimation_no",
        'site_vendor_id' => "ALTER TABLE production_order_planning ADD COLUMN site_vendor_id INT(11) DEFAULT NULL AFTER site_order_date",
        'site_estimation_no' => "ALTER TABLE production_order_planning ADD COLUMN site_estimation_no VARCHAR(120) DEFAULT NULL AFTER site_vendor_id",
        'reason' => "ALTER TABLE production_order_planning ADD COLUMN reason TEXT DEFAULT NULL AFTER site_estimation_no",
        'frame_lifting' => "ALTER TABLE production_order_planning ADD COLUMN frame_lifting VARCHAR(40) DEFAULT NULL AFTER reason",
        'glass_lifting' => "ALTER TABLE production_order_planning ADD COLUMN glass_lifting VARCHAR(40) DEFAULT NULL AFTER frame_lifting",
        'pending_side' => "ALTER TABLE production_order_planning ADD COLUMN pending_side VARCHAR(20) DEFAULT NULL AFTER glass_lifting",
        'hold_action' => "ALTER TABLE production_order_planning ADD COLUMN hold_action TEXT DEFAULT NULL AFTER pending_side",
        'plant_status_id' => "ALTER TABLE production_order_planning ADD COLUMN plant_status_id INT(11) DEFAULT NULL AFTER hold_action",
        'site_status_id' => "ALTER TABLE production_order_planning ADD COLUMN site_status_id INT(11) DEFAULT NULL AFTER plant_status_id",
        'plant_exp_date' => "ALTER TABLE production_order_planning ADD COLUMN plant_exp_date DATE DEFAULT NULL AFTER site_status_id",
        'site_exp_date' => "ALTER TABLE production_order_planning ADD COLUMN site_exp_date DATE DEFAULT NULL AFTER plant_exp_date",
        'plant_order_date' => "ALTER TABLE production_order_planning ADD COLUMN plant_order_date DATE DEFAULT NULL AFTER site_exp_date",
        'plant_vendor_id' => "ALTER TABLE production_order_planning ADD COLUMN plant_vendor_id INT(11) DEFAULT NULL AFTER plant_order_date",
        'plant_estimation_no' => "ALTER TABLE production_order_planning ADD COLUMN plant_estimation_no VARCHAR(120) DEFAULT NULL AFTER plant_vendor_id",
    ];
    foreach ($cols as $col => $ddl) {
        try {
            $pdo->query("SELECT `$col` FROM production_order_planning LIMIT 1");
        } catch (Throwable $e) {
            try {
                $pdo->exec($ddl);
            } catch (Throwable $e2) {
            }
        }
    }
    // Migrate legacy planning.remark → reason (keep existing values)
    try {
        $pdo->query("SELECT `reason` FROM production_order_planning LIMIT 1");
    } catch (Throwable $e) {
        try {
            $pdo->query("SELECT `remark` FROM production_order_planning LIMIT 1");
            $pdo->exec("ALTER TABLE production_order_planning CHANGE COLUMN `remark` `reason` TEXT DEFAULT NULL");
        } catch (Throwable $e2) {
        }
    }
    try {
        $pdo->query("SELECT `remark` FROM production_order_planning LIMIT 1");
        // Both columns exist after ADD reason on old schema — copy then drop remark
        try {
            $pdo->exec("UPDATE production_order_planning SET reason = remark WHERE (reason IS NULL OR reason = '') AND remark IS NOT NULL AND remark <> ''");
        } catch (Throwable $e3) {
        }
        try {
            $pdo->exec("ALTER TABLE production_order_planning DROP COLUMN `remark`");
        } catch (Throwable $e4) {
        }
    } catch (Throwable $e) {
        // remark already gone
    }
    // Old history snapshots still say "Remark:" — rewrite to "Reason:"
    try {
        $pdo->exec("
            UPDATE production_planning_history
            SET old_status_name = REPLACE(old_status_name, 'Remark:', 'Reason:'),
                new_status_name = REPLACE(new_status_name, 'Remark:', 'Reason:')
            WHERE old_status_name LIKE '%Remark:%'
               OR new_status_name LIKE '%Remark:%'
        ");
    } catch (Throwable $e) {
    }
    unset(
        $_SESSION['_prod_plan_extra_cols_v2'],
        $_SESSION['_prod_plan_extra_cols_v3'],
        $_SESSION['_prod_plan_extra_cols_v4'],
        $_SESSION['_prod_plan_extra_cols_v5'],
        $_SESSION['_prod_plan_extra_cols_v6'],
        $_SESSION['_prod_plan_extra_cols_v7'],
        $_SESSION['_prod_plan_extra_cols_v8'],
        $_SESSION['_prod_plan_extra_cols_v9'],
        $_SESSION['_prod_plan_extra_cols_v10'],
        $_SESSION['_prod_plan_extra_cols_v11']
    );
    unset($_SESSION['_prod_plan_extra_cols_v12']);
    unset($_SESSION['_prod_plan_extra_cols_v13']);
    unset($_SESSION['_prod_plan_extra_cols_v14']);
    unset($_SESSION['_prod_plan_extra_cols_v15']);
    unset($_SESSION['_prod_plan_extra_cols_v16']);
    unset($_SESSION['_prod_plan_extra_cols_v17']);
    // Glass Type expected delivery dates belong in plant_exp_date / site_exp_date.
    try {
        $pdo->query("SELECT `plant_exp_date` FROM production_order_planning LIMIT 1");
        $pdo->query("SELECT `site_exp_date` FROM production_order_planning LIMIT 1");
        $pdo->exec("
            UPDATE production_order_planning
            SET plant_exp_date = COALESCE(plant_exp_date, status_date),
                site_exp_date = COALESCE(site_exp_date, complete_date),
                status_date = NULL,
                complete_date = NULL
            WHERE planning_type = 'glass_type_plant_site'
              AND (status_date IS NOT NULL OR complete_date IS NOT NULL)
        ");
    } catch (Throwable $eGtExp) {
    }
    // Glass Order plant date, vendor, and estimation belong in plant_* columns.
    try {
        $pdo->query("SELECT `plant_order_date` FROM production_order_planning LIMIT 1");
        $pdo->query("SELECT `plant_vendor_id` FROM production_order_planning LIMIT 1");
        $pdo->query("SELECT `plant_estimation_no` FROM production_order_planning LIMIT 1");
        $pdo->exec("
            UPDATE production_order_planning
            SET plant_order_date = COALESCE(plant_order_date, status_date),
                plant_vendor_id = COALESCE(NULLIF(plant_vendor_id, 0), NULLIF(vendor_id, 0)),
                plant_estimation_no = COALESCE(NULLIF(TRIM(plant_estimation_no), ''), NULLIF(TRIM(estimation_no), '')),
                status_date = NULL,
                vendor_id = NULL,
                estimation_no = NULL,
                updated_at = updated_at
            WHERE planning_type = 'glass_order'
              AND (status_date IS NOT NULL OR vendor_id IS NOT NULL OR estimation_no IS NOT NULL)
        ");
    } catch (Throwable $eGoPlant) {
    }
    // Existing Glass received rows: copy the saved shared status onto Plant and Site.
    try {
        $pdo->query("SELECT `plant_status_id` FROM production_order_planning LIMIT 1");
        $pdo->exec("
            UPDATE production_order_planning
            SET plant_status_id = status_id,
                site_status_id = status_id
            WHERE planning_type = 'glass_received'
              AND status_id IS NOT NULL
              AND plant_status_id IS NULL
              AND site_status_id IS NULL
        ");
    } catch (Throwable $eGrStatus) {
    }
    try {
        $histNameCol = $pdo->query("SHOW COLUMNS FROM production_planning_history LIKE 'new_status_name'")->fetch(PDO::FETCH_ASSOC);
        $histNameType = strtolower((string) ($histNameCol['Type'] ?? ''));
        if ($histNameType !== '' && strpos($histNameType, 'varchar(1000)') === false && strpos($histNameType, 'text') === false) {
            $pdo->exec("ALTER TABLE production_planning_history MODIFY old_status_name VARCHAR(1000) DEFAULT NULL, MODIFY new_status_name VARCHAR(1000) DEFAULT NULL");
        }
    } catch (Throwable $eHistLen) {
    }
    $_SESSION['_prod_plan_extra_cols_v18'] = 1;
    $ready = true;
}

/**
 * Batch-load lookup maps for planning rows (no JOINs).
 * @return array{status: array<int,string>, user: array<int,array{name:string,username:string}>, vendor: array<int,string>, window: array<int,int>}
 */
function productionPlanningLookupMaps(PDO $pdo, array $planRows): array {
    $statusIds = [];
    $userIds = [];
    $vendorIds = [];
    $orderIds = [];
    foreach ($planRows as $r) {
        $sid = (int) ($r['status_id'] ?? 0);
        if ($sid > 0) $statusIds[$sid] = $sid;
        $psid = (int) ($r['plant_status_id'] ?? 0);
        if ($psid > 0) $statusIds[$psid] = $psid;
        $ssid = (int) ($r['site_status_id'] ?? 0);
        if ($ssid > 0) $statusIds[$ssid] = $ssid;
        $uid = (int) ($r['updated_by'] ?? 0);
        if ($uid > 0) $userIds[$uid] = $uid;
        $vid = (int) ($r['vendor_id'] ?? 0);
        if ($vid > 0) $vendorIds[$vid] = $vid;
        $pvid = (int) ($r['plant_vendor_id'] ?? 0);
        if ($pvid > 0) $vendorIds[$pvid] = $pvid;
        $svid = (int) ($r['site_vendor_id'] ?? 0);
        if ($svid > 0) $vendorIds[$svid] = $svid;
        $oid = (int) ($r['production_order_id'] ?? 0);
        if ($oid > 0) $orderIds[$oid] = $oid;
    }
    $maps = ['status' => [], 'user' => [], 'vendor' => [], 'window' => []];
    if ($statusIds) {
        $ph = implode(',', array_fill(0, count($statusIds), '?'));
        $st = $pdo->prepare("SELECT id, status_name FROM planning_status_masters WHERE id IN ($ph)");
        $st->execute(array_values($statusIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $maps['status'][(int) $row['id']] = (string) ($row['status_name'] ?? '');
        }
    }
    if ($userIds) {
        $ph = implode(',', array_fill(0, count($userIds), '?'));
        $st = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($ph)");
        $st->execute(array_values($userIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $maps['user'][(int) $row['id']] = [
                'name' => (string) ($row['name'] ?? ''),
                'username' => (string) ($row['username'] ?? ''),
            ];
        }
    }
    if ($vendorIds) {
        try {
            ensureGlassVendorsSchema($pdo);
            $ph = implode(',', array_fill(0, count($vendorIds), '?'));
            $st = $pdo->prepare("SELECT id, vendor_name FROM glass_vendors WHERE id IN ($ph)");
            $st->execute(array_values($vendorIds));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $maps['vendor'][(int) $row['id']] = (string) ($row['vendor_name'] ?? '');
            }
        } catch (Throwable $e) {
        }
    }
    if ($orderIds) {
        $ph = implode(',', array_fill(0, count($orderIds), '?'));
        $st = $pdo->prepare("SELECT id, total_window_qty FROM production_orders WHERE id IN ($ph)");
        $st->execute(array_values($orderIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $maps['window'][(int) $row['id']] = (int) ($row['total_window_qty'] ?? 0);
        }
    }
    return $maps;
}

/** Glass vendor master used by Jyoti Glass Order stage. */
function ensureGlassVendorsSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready || !empty($_SESSION['_glass_vendors_schema_v3'])) {
        $ready = true;
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `glass_vendors` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `vendor_name` varchar(150) NOT NULL,
            `contact_person` varchar(150) DEFAULT NULL,
            `phone` varchar(30) DEFAULT NULL,
            `address` text DEFAULT NULL,
            `is_active` tinyint(1) DEFAULT 1,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `vendor_name` (`vendor_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    foreach ([
        'contact_person' => "ALTER TABLE `glass_vendors` ADD COLUMN `contact_person` varchar(150) DEFAULT NULL AFTER `vendor_name`",
        'phone'          => "ALTER TABLE `glass_vendors` ADD COLUMN `phone` varchar(30) DEFAULT NULL AFTER `contact_person`",
        'address'        => "ALTER TABLE `glass_vendors` ADD COLUMN `address` text DEFAULT NULL AFTER `phone`",
    ] as $col => $ddl) {
        try {
            $pdo->query("SELECT `$col` FROM `glass_vendors` LIMIT 1");
        } catch (Throwable $e) {
            try { $pdo->exec($ddl); } catch (Throwable $e2) {}
        }
    }
    try {
        $pdo->query("SELECT `gst_number` FROM `glass_vendors` LIMIT 1");
        $pdo->exec("ALTER TABLE `glass_vendors` DROP COLUMN `gst_number`");
    } catch (Throwable $e) {
    }
    $_SESSION['_glass_vendors_schema_v3'] = 1;
    $ready = true;
}

/**
 * When an order is saved as a root Order No. (e.g. "1", no hyphen),
 * clear its parent and adopt orphan siblings "1-1", "1-2", …
 * (Used after deleting main "1" and renaming "1-2" → "1".)
 */
function productionAdoptOrphanSubs(PDO $pdo, int $parentId, string $orderNo): void {
    $orderNo = trim($orderNo);
    if ($parentId <= 0 || $orderNo === '' || strpos($orderNo, '-') !== false) {
        return;
    }
    try {
        $pdo->prepare("UPDATE production_orders SET parent_order_id = NULL WHERE id = ?")
            ->execute([$parentId]);
        $st = $pdo->prepare("
            SELECT id, order_no
            FROM production_orders
            WHERE id <> ?
              AND COALESCE(is_active, 1) = 1
              AND order_no LIKE ?
              AND (parent_order_id IS NULL OR parent_order_id = 0)
        ");
        $st->execute([$parentId, $orderNo . '-%']);
        $upd = $pdo->prepare("UPDATE production_orders SET parent_order_id = ? WHERE id = ?");
        $rx = '/^' . preg_quote($orderNo, '/') . '-\d+$/';
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ono = trim((string) ($row['order_no'] ?? ''));
            $oid = (int) ($row['id'] ?? 0);
            if ($oid > 0 && preg_match($rx, $ono)) {
                $upd->execute([$parentId, $oid]);
            }
        }
    } catch (Throwable $e) {
    }
}

/**
 * User-wise planning access table (on top of role mapping in planning_type_roles).
 * Managed from Planning Status Masters -> "Who can update (User-wise)".
 */
function ensurePlanningTypeUsersTable(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `planning_type_users` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `planning_type` varchar(50) NOT NULL,
                `user_id` int(11) NOT NULL,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_planning_user` (`planning_type`, `user_id`),
                KEY `idx_ptu_user` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
    }
}

/**
 * Extra planning stages for a specific user (table planning_type_users).
 */
function getUserExtraPlanningTypes(PDO $pdo, int $userId): array {
    static $cache = [];
    if ($userId <= 0) {
        return [];
    }
    ensurePlanningTypeUsersTable($pdo);
    if (!isset($cache[$userId])) {
        try {
            $st = $pdo->prepare("SELECT planning_type FROM planning_type_users WHERE user_id = ?");
            $st->execute([$userId]);
            $cache[$userId] = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Throwable $e) {
            $cache[$userId] = [];
        }
    }
    return $cache[$userId];
}

/**
 * Can this user update a planning type status? (role-based)
 * Super admin / production.edit always yes.
 * Otherwise needs update_planning permission AND user's role mapped to that planning type.
 */
function canUpdatePlanningType(PDO $pdo, string $planningType, ?int $userId = null): bool {
    static $cache = [];
    static $roleMaps = [];
    $userId = $userId ?? (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0 || $planningType === '') {
        return false;
    }
    $cacheKey = $userId . ':' . $planningType;
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }
    // Role always from this user (logged-in person's own stages only)
    $stRole = $pdo->prepare("
        SELECT u.role_id, r.role_slug
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
        WHERE u.id = ?
        LIMIT 1
    ");
    $stRole->execute([$userId]);
    $roleRow = $stRole->fetch(PDO::FETCH_ASSOC) ?: [];
    $roleId = (int) ($roleRow['role_id'] ?? 0);
    $roleSlug = (string) ($roleRow['role_slug'] ?? '');
    if ($roleSlug === 'super_admin') {
        return $cache[$cacheKey] = true;
    }
    if ($roleId <= 0) {
        return $cache[$cacheKey] = false;
    }

    // Dynamic: whatever planning types are mapped to this role
    if (!isset($roleMaps[$roleId])) {
        try {
            $stMap = $pdo->prepare("SELECT planning_type FROM planning_type_roles WHERE role_id = ?");
            $stMap->execute([$roleId]);
            $roleMaps[$roleId] = $stMap->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Throwable $e) {
            $roleMaps[$roleId] = [];
        }
    }
    $mapped = array_values(array_unique(array_merge($roleMaps[$roleId], getUserExtraPlanningTypes($pdo, $userId))));
    if ($mapped) {
        return $cache[$cacheKey] = in_array($planningType, $mapped, true);
    }

    // No planning-type mapping on role → treat as production admin if they can add/edit
    if (can('production', 'add') || can('production', 'edit')) {
        return $cache[$cacheKey] = true;
    }
    return $cache[$cacheKey] = false;
}

/** Grant production CRUD + update_planning on a planning staff role (role change stays dynamic). */
function grantProductionStaffPerms(PDO $pdo, int $roleId): void {
    if ($roleId <= 0) {
        return;
    }
    $link = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
    foreach ([
        ['dashboard', 'view', 'View Dashboard'],
        ['production', 'view', 'View Production Orders'],
        ['production', 'add', 'Add Production Orders'],
        ['production', 'edit', 'Edit Production Orders'],
        ['production', 'delete', 'Delete Production Orders'],
        ['production', 'update_planning', 'Update Production Planning Status'],
    ] as [$module, $key, $label]) {
        $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?, ?, ?)")
            ->execute([$module, $key, $label]);
        $get = $pdo->prepare("SELECT id FROM permissions WHERE module=? AND permission_key=? LIMIT 1");
        $get->execute([$module, $key]);
        $permId = (int) ($get->fetchColumn() ?: 0);
        if ($permId > 0) {
            $link->execute([$roleId, $permId]);
        }
    }
}

/**
 * Create/find a planning role and grant dashboard + production view/update_planning.
 */
function ensurePlanningRole(PDO $pdo, string $slug, string $name, string $description, ?string $legacySlug = null): int {
    // Migrate old slug → new slug if needed
    if ($legacySlug) {
        $legacy = $pdo->prepare("SELECT id FROM roles WHERE role_slug = ? LIMIT 1");
        $legacy->execute([$legacySlug]);
        $legacyId = (int) ($legacy->fetchColumn() ?: 0);
        if ($legacyId > 0) {
            $existsNew = $pdo->prepare("SELECT id FROM roles WHERE role_slug = ? LIMIT 1");
            $existsNew->execute([$slug]);
            $newId = (int) ($existsNew->fetchColumn() ?: 0);
            if ($newId <= 0) {
                $pdo->prepare("UPDATE roles SET role_slug = ?, role_name = ?, description = ? WHERE id = ?")
                    ->execute([$slug, $name, $description, $legacyId]);
            } elseif ($newId !== $legacyId) {
                // New slug already exists: move users off legacy, drop legacy role
                $pdo->prepare("UPDATE users SET role_id = ? WHERE role_id = ?")->execute([$newId, $legacyId]);
                $pdo->prepare("UPDATE IGNORE planning_type_roles SET role_id = ? WHERE role_id = ?")->execute([$newId, $legacyId]);
                $pdo->prepare("DELETE FROM planning_type_roles WHERE role_id = ?")->execute([$legacyId]);
                $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$legacyId]);
                $pdo->prepare("DELETE FROM roles WHERE id = ?")->execute([$legacyId]);
            }
        }
    }

    $role = $pdo->prepare("SELECT id FROM roles WHERE role_slug = ? LIMIT 1");
    $role->execute([$slug]);
    $roleId = (int) ($role->fetchColumn() ?: 0);
    if ($roleId <= 0) {
        $pdo->prepare("INSERT INTO roles (role_name, role_slug, description, is_active) VALUES (?, ?, ?, 1)")
            ->execute([$name, $slug, $description]);
        $roleId = (int) $pdo->lastInsertId();
    }

    // Grant perms only when role was newly created or mapping missing
    $needGrant = true;
    try {
        $chk = $pdo->prepare("
            SELECT 1 FROM role_permissions rp
            INNER JOIN permissions p ON p.id = rp.permission_id
            WHERE rp.role_id = ? AND p.module = 'production' AND p.permission_key = 'update_planning'
            LIMIT 1
        ");
        $chk->execute([$roleId]);
        $needGrant = !(bool) $chk->fetchColumn();
    } catch (Throwable $e) {
        $needGrant = true;
    }
    if ($needGrant) {
        $link = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
        $grantPerms = [
            ['dashboard', 'view', 'View Dashboard'],
            ['production', 'view', 'View Production Orders'],
            ['production', 'update_planning', 'Update Production Planning Status'],
        ];
        foreach ($grantPerms as [$module, $key, $label]) {
            $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?, ?, ?)")
                ->execute([$module, $key, $label]);
            $get = $pdo->prepare("SELECT id FROM permissions WHERE module=? AND permission_key=? LIMIT 1");
            $get->execute([$module, $key]);
            $permId = (int) ($get->fetchColumn() ?: 0);
            if ($permId > 0) {
                $link->execute([$roleId, $permId]);
            }
        }
    }
    return $roleId;
}

/**
 * Merge Material Lifting + Glass Lifting into installation (Frame / Glass lifting + Completed QTY).
 */
function migrateLiftingIntoInstallation(PDO $pdo): void {
    try {
        ensureProductionPlanningExtraCols($pdo);
        $pdo->prepare("INSERT IGNORE INTO planning_master_types (type_key, type_name, display_order, is_active) VALUES (?, ?, ?, 1)")
            ->execute(['installation', 'Installation / Frame & Glass Lifting', 22]);
        $pdo->prepare("INSERT IGNORE INTO planning_status_masters (type, status_name, display_order, is_active) VALUES (?, ?, ?, 1)")
            ->execute(['installation', 'Entered', 1]);
        $pdo->prepare("UPDATE planning_master_types SET type_name = ?, display_order = 22 WHERE type_key = 'installation'")
            ->execute(['Installation / Frame & Glass Lifting']);

        $liftRows = $pdo->query("
            SELECT production_order_id, planning_type, status_id, measured_qty, updated_by
            FROM production_order_planning
            WHERE planning_type IN ('material_lifting', 'glass_lifting')
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if ($liftRows) {
            $statusNames = [];
            $sidList = [];
            foreach ($liftRows as $lr) {
                $sid = (int) ($lr['status_id'] ?? 0);
                if ($sid > 0) {
                    $sidList[$sid] = true;
                }
            }
            if ($sidList) {
                $ph = implode(',', array_fill(0, count($sidList), '?'));
                $st = $pdo->prepare("SELECT id, status_name FROM planning_status_masters WHERE id IN ($ph)");
                $st->execute(array_keys($sidList));
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
                    $statusNames[(int) $s['id']] = (string) $s['status_name'];
                }
            }

            $byOrder = [];
            foreach ($liftRows as $lr) {
                $oid = (int) $lr['production_order_id'];
                $ptype = (string) $lr['planning_type'];
                $name = $statusNames[(int) ($lr['status_id'] ?? 0)] ?? '';
                if (!isset($byOrder[$oid])) {
                    $byOrder[$oid] = ['frame' => null, 'glass' => null, 'uid' => null];
                }
                if ($ptype === 'material_lifting' && $name !== '') {
                    $byOrder[$oid]['frame'] = $name;
                }
                if ($ptype === 'glass_lifting' && $name !== '') {
                    $byOrder[$oid]['glass'] = $name;
                }
                if (!empty($lr['updated_by'])) {
                    $byOrder[$oid]['uid'] = (int) $lr['updated_by'];
                }
            }

            $getInst = $pdo->prepare("
                SELECT id, measured_qty, frame_lifting, glass_lifting, status_id
                FROM production_order_planning
                WHERE production_order_id = ? AND planning_type = 'installation'
                LIMIT 1
            ");
            $updInst = $pdo->prepare("
                UPDATE production_order_planning
                SET frame_lifting = COALESCE(NULLIF(frame_lifting, ''), ?),
                    glass_lifting = COALESCE(NULLIF(glass_lifting, ''), ?),
                    updated_by = COALESCE(updated_by, ?),
                    updated_at = CURRENT_TIMESTAMP
                WHERE production_order_id = ? AND planning_type = 'installation'
            ");
            $insInst = $pdo->prepare("
                INSERT INTO production_order_planning
                    (production_order_id, planning_type, status_id, frame_lifting, glass_lifting, updated_by)
                VALUES (?, 'installation', ?, ?, ?, ?)
            ");
            $enteredId = (int) ($pdo->query("SELECT id FROM planning_status_masters WHERE type='installation' AND status_name='Entered' LIMIT 1")->fetchColumn() ?: 0);

            foreach ($byOrder as $oid => $vals) {
                $getInst->execute([$oid]);
                $inst = $getInst->fetch(PDO::FETCH_ASSOC);
                $frame = $vals['frame'];
                $glass = $vals['glass'];
                $uid = $vals['uid'];
                if ($inst) {
                    $updInst->execute([$frame, $glass, $uid, $oid]);
                } else {
                    $insInst->execute([$oid, $enteredId ?: null, $frame, $glass, $uid]);
                }
            }
        }

        $pdo->exec("DELETE FROM production_planning_history WHERE planning_type IN ('material_lifting','glass_lifting')");
        $pdo->exec("DELETE FROM production_order_planning WHERE planning_type IN ('material_lifting','glass_lifting')");
        $pdo->exec("DELETE FROM planning_type_roles WHERE planning_type IN ('material_lifting','glass_lifting')");
        $pdo->exec("DELETE FROM planning_status_masters WHERE type IN ('material_lifting','glass_lifting')");
        $pdo->exec("DELETE FROM planning_master_types WHERE type_key IN ('material_lifting','glass_lifting')");
    } catch (Throwable $eRm) {
    }
}

/**
 * Merge legacy glass_exp_delivery into glass_type_plant_site, then drop the old stage.
 * Plant qty > 0 → plant_exp_date; Site qty > 0 → site_exp_date.
 */
function migrateGlassExpDeliveryIntoGlassType(PDO $pdo): void {
    try {
        $pdo->prepare("INSERT IGNORE INTO planning_master_types (type_key, type_name, display_order, is_active) VALUES (?, ?, ?, 1)")
            ->execute(['glass_type_plant_site', 'Glass Type / Ordered Qty / Exp. Delivery', 14]);
        $pdo->prepare("INSERT IGNORE INTO planning_status_masters (type, status_name, display_order, is_active) VALUES (?, ?, ?, 1)")
            ->execute(['glass_type_plant_site', 'Entered', 1]);

        $expRows = $pdo->query("
            SELECT production_order_id, status_date, complete_date, plant_qty, site_qty, status_id, updated_by
            FROM production_order_planning
            WHERE planning_type = 'glass_exp_delivery'
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if ($expRows) {
            $getGt = $pdo->prepare("
                SELECT id, status_date, complete_date, plant_exp_date, site_exp_date, plant_qty, site_qty, status_id
                FROM production_order_planning
                WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
                LIMIT 1
            ");
            $updGt = $pdo->prepare("
                UPDATE production_order_planning
                SET plant_exp_date = COALESCE(plant_exp_date, ?),
                    site_exp_date = COALESCE(site_exp_date, ?),
                    plant_qty = COALESCE(plant_qty, ?),
                    site_qty = COALESCE(site_qty, ?),
                    status_id = COALESCE(status_id, ?),
                    updated_by = COALESCE(updated_by, ?),
                    updated_at = CURRENT_TIMESTAMP
                WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
            ");
            $insGt = $pdo->prepare("
                INSERT INTO production_order_planning
                    (production_order_id, planning_type, status_id, plant_exp_date, site_exp_date, plant_qty, site_qty, updated_by)
                VALUES (?, 'glass_type_plant_site', ?, ?, ?, ?, ?, ?)
            ");
            $enteredId = (int) ($pdo->query("SELECT id FROM planning_status_masters WHERE type='glass_type_plant_site' AND status_name='Entered' LIMIT 1")->fetchColumn() ?: 0);
            foreach ($expRows as $er) {
                $oid = (int) $er['production_order_id'];
                $getGt->execute([$oid]);
                $gt = $getGt->fetch(PDO::FETCH_ASSOC);
                $pq = isset($er['plant_qty']) && $er['plant_qty'] !== null && $er['plant_qty'] !== '' ? (int) $er['plant_qty'] : null;
                $sq = isset($er['site_qty']) && $er['site_qty'] !== null && $er['site_qty'] !== '' ? (int) $er['site_qty'] : null;
                if ($gt) {
                    if ($pq === null && isset($gt['plant_qty']) && $gt['plant_qty'] !== null && $gt['plant_qty'] !== '') {
                        $pq = (int) $gt['plant_qty'];
                    }
                    if ($sq === null && isset($gt['site_qty']) && $gt['site_qty'] !== null && $gt['site_qty'] !== '') {
                        $sq = (int) $gt['site_qty'];
                    }
                }
                $rawPlantExp = !empty($er['status_date']) ? date('Y-m-d', strtotime((string) $er['status_date'])) : null;
                $rawSiteExp = !empty($er['complete_date']) ? date('Y-m-d', strtotime((string) $er['complete_date'])) : null;
                $plantExp = (($pq ?? 0) > 0) ? ($rawPlantExp ?: $rawSiteExp) : null;
                $siteExp = (($sq ?? 0) > 0) ? ($rawSiteExp ?: $rawPlantExp) : null;
                $sid = (int) ($er['status_id'] ?? 0) ?: ($enteredId ?: null);
                $uid = (int) ($er['updated_by'] ?? 0) ?: null;
                if ($gt) {
                    $updGt->execute([$plantExp, $siteExp, $pq, $sq, $sid, $uid, $oid]);
                } else {
                    $insGt->execute([$oid, $sid, $plantExp, $siteExp, $pq, $sq, $uid]);
                }
            }
        }

        $pdo->exec("DELETE FROM production_planning_history WHERE planning_type IN ('glass_ordered_qty','glass_exp_delivery')");
        $pdo->exec("DELETE FROM production_order_planning WHERE planning_type IN ('glass_ordered_qty','glass_exp_delivery')");
        $pdo->exec("DELETE FROM planning_type_roles WHERE planning_type IN ('glass_ordered_qty','glass_exp_delivery')");
        $pdo->exec("DELETE FROM planning_status_masters WHERE type IN ('glass_ordered_qty','glass_exp_delivery')");
        $pdo->exec("DELETE FROM planning_master_types WHERE type_key IN ('glass_ordered_qty','glass_exp_delivery')");
        $pdo->prepare("UPDATE planning_master_types SET type_name = ? WHERE type_key = 'glass_type_plant_site'")
            ->execute(['Glass Type / Ordered Qty / Exp. Delivery']);
    } catch (Throwable $eRm) {
    }
}

/**
 * Role-wise planning setup (fully dynamic via planning_type_roles).
 * Change a user's role → their stage access changes automatically.
 */
function ensureRawMaterialPlanners(PDO $pdo): void {
    static $ready = false;
    if (empty($_SESSION['_marshal_removed_v1'])) {
        try {
            $pdo->exec("DELETE FROM users WHERE UPPER(username) = 'MARSHAL'");
        } catch (Throwable $eDelMarshal) {
            try {
                $pdo->exec("UPDATE users SET is_active = 0 WHERE UPPER(username) = 'MARSHAL'");
            } catch (Throwable $e2) {}
        }
        $_SESSION['_marshal_removed_v1'] = 1;
    }
    // Gautam: Glass received Status (Site Received Qty) — keep mapped even after seed
    try {
        $gautamRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE role_slug = 'final_measurement_planning' LIMIT 1")->fetchColumn() ?: 0);
        if ($gautamRoleId > 0) {
            $pdo->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES ('glass_received', ?)")
                ->execute([$gautamRoleId]);
        }
    } catch (Throwable $eGautamGlassRecv) {
    }
    if ($ready || !empty($_SESSION['_planning_seeded_v36'])) {
        $ready = true;
        return;
    }
    try {
        ensureProductionPermissions($pdo);
        ensureProductionPlanningSchema($pdo);
        ensureProductionPlanningExtraCols($pdo);
        ensureGlassVendorsSchema($pdo);

        // Installation Status: shared entry — Gautam + Marshal (admin-side); Jay removed
        $installShareRoles = $pdo->query("
            SELECT id FROM roles
            WHERE role_slug IN (
                'final_measurement_planning',
                'measurement_inform_planning'
            )
        ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($installShareRoles) {
            $mapInstall = $pdo->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES ('installation', ?)");
            foreach ($installShareRoles as $rid) {
                $mapInstall->execute([(int) $rid]);
            }
        }

        // Always merge/remove legacy stages (even on fast path)
        migrateGlassExpDeliveryIntoGlassType($pdo);
        migrateLiftingIntoInstallation($pdo);

        // Jyoti (rm_hw): view-only glass stages (Jay enters); drop edit mapping + Glass Order Status
        $jyotiRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE role_slug = 'rm_hw_planning' LIMIT 1")->fetchColumn() ?: 0);
        $jayRoleIdPatch = (int) ($pdo->query("SELECT id FROM roles WHERE role_slug = 'production_planning_report_planning' LIMIT 1")->fetchColumn() ?: 0);
        $sagarRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE role_slug = 'hardware_planning' LIMIT 1")->fetchColumn() ?: 0);
        if ($jyotiRoleId > 0) {
            $pdo->prepare("
                DELETE FROM planning_type_roles
                WHERE role_id = ? AND planning_type IN ('glass_order', 'glass_order_intimation', 'glass_type_plant_site')
            ")->execute([$jyotiRoleId]);
        }
        if ($jayRoleIdPatch > 0) {
            $mapJayGlass = $pdo->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES (?, ?)");
            $mapJayGlass->execute(['glass_order', $jayRoleIdPatch]);
            $mapJayGlass->execute(['glass_order_intimation', $jayRoleIdPatch]);
            $mapJayGlass->execute(['glass_type_plant_site', $jayRoleIdPatch]);
        }
        // Sagar: Hardware + Hardware Status + QC; Fabrication = Tejas entry / Sagar view only
        if ($sagarRoleId > 0) {
            $pdo->prepare("
                DELETE FROM planning_type_roles
                WHERE role_id = ? AND planning_type IN ('production_planning_report', 'material_coating', 'fabrication')
            ")->execute([$sagarRoleId]);
        }
        // Jay: drop installation + hide stages; Glass Order Status = Jyoti entry / Jay view
        if ($jayRoleIdPatch > 0) {
            $pdo->prepare("
                DELETE FROM planning_type_roles
                WHERE role_id = ? AND planning_type IN (
                    'installation', 'material_coating', 'hardware_status', 'fabrication', 'quality_check', 'glass_order'
                )
            ")->execute([$jayRoleIdPatch]);
        }
        if ($jyotiRoleId > 0) {
            // Jyoti enters Glass Order Status (Jay only views via shared)
            $pdo->prepare("
                DELETE FROM planning_type_roles
                WHERE role_id = ? AND planning_type IN ('glass_order_intimation', 'glass_type_plant_site')
            ")->execute([$jyotiRoleId]);
            $pdo->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES ('glass_order', ?)")
                ->execute([$jyotiRoleId]);
        }

        // Lead Person (sales_executive): Informing to take Measurements edit + production view
        $salesRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE role_slug = 'sales_executive' LIMIT 1")->fetchColumn() ?: 0);
        if ($salesRoleId <= 0) {
            $pdo->prepare("INSERT INTO roles (role_name, role_slug, description, is_active) VALUES (?, ?, ?, 1)")
                ->execute(['Sales Executive', 'sales_executive', 'Lead person — measurement inform + production view']);
            $salesRoleId = (int) $pdo->lastInsertId();
        }
        if ($salesRoleId > 0) {
            $linkSales = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            foreach ([
                ['dashboard', 'view', 'View Dashboard'],
                ['production', 'view', 'View Production Orders'],
                ['production', 'update_planning', 'Update Production Planning Status'],
            ] as [$mod, $key, $label]) {
                $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?, ?, ?)")
                    ->execute([$mod, $key, $label]);
                $pid = (int) ($pdo->query("SELECT id FROM permissions WHERE module=" . $pdo->quote($mod) . " AND permission_key=" . $pdo->quote($key) . " LIMIT 1")->fetchColumn() ?: 0);
                if ($pid > 0) {
                    $linkSales->execute([$salesRoleId, $pid]);
                }
            }
            $pdo->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES ('measurement_inform', ?)")
                ->execute([$salesRoleId]);
            $assignSales = $pdo->prepare("
                UPDATE users u
                SET u.role_id = ?
                WHERE UPPER(u.username) IN ('IMTIYAZ','KALPESH','HIREN','PRADEEP','PRADIP')
                  AND u.is_active = 1
                  AND u.role_id <> ?
            ");
            $assignSales->execute([$salesRoleId, $salesRoleId]);
        }

        // Fast path: installation shared + Sagar fab + Jay glass + Jyoti glass_order + sales measurement_inform
        $hasMatLift = (int) $pdo->query("SELECT COUNT(*) FROM planning_master_types WHERE type_key = 'material_lifting'")->fetchColumn();
        $hasInstallShared = (int) $pdo->query("SELECT COUNT(DISTINCT role_id) FROM planning_type_roles WHERE planning_type = 'installation'")->fetchColumn();
        $sagarFabOk = $sagarRoleId <= 0 || (
            (int) $pdo->query("SELECT COUNT(*) FROM planning_type_roles WHERE role_id = {$sagarRoleId} AND planning_type = 'fabrication'")->fetchColumn() === 0
            && (int) $pdo->query("SELECT COUNT(*) FROM planning_type_roles WHERE role_id = {$sagarRoleId} AND planning_type IN ('production_planning_report','material_coating')")->fetchColumn() === 0
        );
        $jayGlassOk = $jayRoleIdPatch <= 0 || (
            (int) $pdo->query("SELECT COUNT(*) FROM planning_type_roles WHERE role_id = {$jayRoleIdPatch} AND planning_type = 'glass_order'")->fetchColumn() === 0
            && (int) $pdo->query("SELECT COUNT(*) FROM planning_type_roles WHERE role_id = {$jayRoleIdPatch} AND planning_type = 'installation'")->fetchColumn() === 0
        );
        $jyotiGlassOrderOk = $jyotiRoleId <= 0 || (
            (int) $pdo->query("SELECT COUNT(*) FROM planning_type_roles WHERE role_id = {$jyotiRoleId} AND planning_type = 'glass_order'")->fetchColumn() >= 1
        );
        $salesOk = $salesRoleId <= 0 || (
            (int) $pdo->query("SELECT COUNT(*) FROM planning_type_roles WHERE role_id = {$salesRoleId} AND planning_type = 'measurement_inform'")->fetchColumn() >= 1
        );
        if ($hasMatLift === 0 && $hasInstallShared >= 2 && $sagarFabOk && $jayGlassOk && $jyotiGlassOrderOk && $salesOk) {
            unset(
                $_SESSION['_planning_seeded_v26'],
                $_SESSION['_planning_seeded_v27'],
                $_SESSION['_planning_seeded_v28'],
                $_SESSION['_planning_seeded_v29'],
                $_SESSION['_planning_seeded_v30'],
                $_SESSION['_planning_seeded_v31'],
                $_SESSION['_planning_seeded_v32'],
                $_SESSION['_planning_seeded_v33'],
                $_SESSION['_planning_seeded_v34'],
                $_SESSION['_planning_seeded_v35']
            );
            unset($_SESSION['_prod_perm_loaded']);
            $_SESSION['_planning_seeded_v36'] = 1;
            $ready = true;
            return;
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `planning_master_types` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `type_key` varchar(50) NOT NULL,
                `type_name` varchar(150) NOT NULL,
                `display_order` int(11) NOT NULL DEFAULT 1,
                `is_active` tinyint(1) DEFAULT 1,
                `created_by` int(11) DEFAULT NULL,
                `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `type_key` (`type_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `planning_status_masters` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `type` varchar(50) NOT NULL,
                `status_name` varchar(120) NOT NULL,
                `display_order` int(11) NOT NULL DEFAULT 1,
                `color1` varchar(20) DEFAULT '#3b82f6',
                `color2` varchar(20) DEFAULT '#1d4ed8',
                `text_color` varchar(20) DEFAULT '#ffffff',
                `is_active` tinyint(1) DEFAULT 1,
                `created_by` int(11) DEFAULT NULL,
                `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `type_status` (`type`,`status_name`),
                KEY `idx_psm_type` (`type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        foreach ([
            'color1'     => "ALTER TABLE `planning_status_masters` ADD COLUMN `color1` varchar(20) DEFAULT '#3b82f6' AFTER `display_order`",
            'color2'     => "ALTER TABLE `planning_status_masters` ADD COLUMN `color2` varchar(20) DEFAULT '#1d4ed8' AFTER `color1`",
            'text_color' => "ALTER TABLE `planning_status_masters` ADD COLUMN `text_color` varchar(20) DEFAULT '#ffffff' AFTER `color2`",
        ] as $col => $ddl) {
            try { $pdo->query("SELECT `$col` FROM `planning_status_masters` LIMIT 1"); }
            catch (Throwable $e) { try { $pdo->exec($ddl); } catch (Throwable $e2) {} }
        }

        $typeIns = $pdo->prepare("INSERT IGNORE INTO planning_master_types (type_key, type_name, display_order, is_active) VALUES (?, ?, ?, 1)");
        $typeIns->execute(['raw_material', 'Raw Material Planning', 1]);
        $typeIns->execute(['hardware', 'Hardware Planning', 2]);
        $typeIns->execute(['measurement_inform', 'Informing to take Measurements', 3]);
        $typeIns->execute(['final_measurement', 'Final Measurement Status & Date', 4]);
        $typeIns->execute(['final_production_approval', 'Final Production Approval', 5]);
        $typeIns->execute(['final_production_size', 'Final Production Size', 6]);
        $typeIns->execute(['production_report_print', 'Production Report Print', 7]);
        $typeIns->execute(['production_report_cross_check', 'Production Report Cross check', 8]);
        $typeIns->execute(['production_planning_report', 'Production Planning as per Report', 9]);
        $typeIns->execute(['plited_integrated_order', 'Plited & Integrated Order Status', 10]);
        $typeIns->execute(['material_coating', 'Material Coating', 11]);
        $typeIns->execute(['hardware_status', 'Hardware Status', 12]);
        $typeIns->execute(['glass_order_intimation', 'Glass Order Intimation status', 13]);
        $typeIns->execute(['glass_type_plant_site', 'Glass Type / Ordered Qty / Exp. Delivery', 14]);
        migrateGlassExpDeliveryIntoGlassType($pdo);
        $typeIns->execute(['glass_order', 'Glass Order Status', 15]);
        $typeIns->execute(['glass_received', 'Glass received Status', 16]);
        $typeIns->execute(['fabrication', 'Fabrication', 17]);
        $typeIns->execute(['expected_completion', 'Expected Completion Date', 18]);
        $typeIns->execute(['quality_check', 'Quality Check', 19]);
        $typeIns->execute(['packing', 'Packing', 20]);
        $typeIns->execute(['dispatch', 'Dispatch Status & Date', 21]);
        $typeIns->execute(['installation', 'Installation / Frame & Glass Lifting', 22]);
        // Keep display_order number-wise 1..22 on existing rows
        $typeOrdUpd = $pdo->prepare("UPDATE planning_master_types SET display_order = ? WHERE type_key = ?");
        foreach ([
            ['raw_material', 1], ['hardware', 2], ['measurement_inform', 3], ['final_measurement', 4],
            ['final_production_approval', 5], ['final_production_size', 6], ['production_report_print', 7],
            ['production_report_cross_check', 8], ['production_planning_report', 9], ['plited_integrated_order', 10],
            ['material_coating', 11], ['hardware_status', 12], ['glass_order_intimation', 13],
            ['glass_type_plant_site', 14], ['glass_order', 15], ['glass_received', 16],
            ['fabrication', 17], ['expected_completion', 18], ['quality_check', 19],
            ['packing', 20], ['dispatch', 21], ['installation', 22],
        ] as $ordRow) {
            $typeOrdUpd->execute([$ordRow[1], $ordRow[0]]);
        }
        migrateLiftingIntoInstallation($pdo);

        $statusIns = $pdo->prepare("INSERT IGNORE INTO planning_status_masters (type, status_name, display_order, is_active) VALUES (?, ?, ?, 1)");
        foreach (['raw_material', 'hardware'] as $ptype) {
            $order = 1;
            foreach (['IN STOCK', 'NEED TO ORDER', 'ORDER DONE'] as $sname) {
                $statusIns->execute([$ptype, $sname, $order++]);
            }
        }
        $miOrder = 1;
        foreach (['Take measurement', 'Hold', 'Measurement Done'] as $sname) {
            $statusIns->execute(['measurement_inform', $sname, $miOrder++]);
        }
        $fmOrder = 1;
        foreach (['Partial', 'Complete'] as $sname) {
            $statusIns->execute(['final_measurement', $sname, $fmOrder++]);
        }
        $fpaOrder = 1;
        foreach (['Go ahead', 'Hold', 'Priority'] as $sname) {
            $statusIns->execute(['final_production_approval', $sname, $fpaOrder++]);
        }
        foreach (['final_production_size', 'production_report_print', 'production_report_cross_check'] as $dualType) {
            $pdo->prepare("DELETE FROM planning_status_masters WHERE type = ? AND status_name NOT IN ('Received', 'Complete')")
                ->execute([$dualType]);
            $statusIns->execute([$dualType, 'Received', 1]);
            $statusIns->execute([$dualType, 'Complete', 2]);
            $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 1 WHERE type = ? AND status_name = 'Received'")
                ->execute([$dualType]);
            $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 2 WHERE type = ? AND status_name = 'Complete'")
                ->execute([$dualType]);
        }
        $statusIns->execute(['production_planning_report', 'Taken in Process', 1]);
        $statusIns->execute(['production_planning_report', 'Received', 2]);
        $pioOrder = 1;
        foreach (['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'] as $sname) {
            $statusIns->execute(['plited_integrated_order', $sname, $pioOrder++]);
        }
        $mcOrder = 1;
        $pdo->prepare("UPDATE planning_status_masters SET status_name = 'Sent for coating' WHERE type = 'material_coating' AND BINARY status_name = 'sent for coating'")->execute();
        foreach (['Sent for coating', 'Material sorting', 'Received'] as $sname) {
            $statusIns->execute(['material_coating', $sname, $mcOrder++]);
        }
        $hsOrder = 1;
        foreach (['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'] as $sname) {
            $statusIns->execute(['hardware_status', $sname, $hsOrder++]);
        }
        $goiOrder = 1;
        foreach (['Please Order', 'Hold', 'NA', 'Customer Scope'] as $sname) {
            $statusIns->execute(['glass_order_intimation', $sname, $goiOrder++]);
        }
        $statusIns->execute(['glass_type_plant_site', 'Entered', 1]);
        $gosOrder = 1;
        foreach (['Hold due to rate', 'Hold by Marshal', 'Hold by Sir', 'Order Done', 'NA', 'Customer Scope'] as $sname) {
            $statusIns->execute(['glass_order', $sname, $gosOrder++]);
        }
        $pdo->prepare("DELETE FROM planning_status_masters WHERE type = 'glass_received' AND status_name NOT IN ('Partial Receive', 'Receive')")->execute();
        $statusIns->execute(['glass_received', 'Partial Receive', 1]);
        $statusIns->execute(['glass_received', 'Receive', 2]);
        $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 1 WHERE type = 'glass_received' AND status_name = 'Partial Receive'")->execute();
        $pdo->prepare("UPDATE planning_status_masters SET is_active = 1, display_order = 2 WHERE type = 'glass_received' AND status_name = 'Receive'")->execute();
        $fabOrder = 1;
        foreach (['In Process', 'Pending', 'Done'] as $sname) {
            $statusIns->execute(['fabrication', $sname, $fabOrder++]);
        }
        $statusIns->execute(['expected_completion', 'Entered', 1]);
        $statusIns->execute(['quality_check', 'In process', 1]);
        $statusIns->execute(['quality_check', 'Done', 2]);
        $statusIns->execute(['packing', 'In process', 1]);
        $statusIns->execute(['packing', 'Done', 2]);
        $dispOrder = 1;
        foreach (['Dispatch Done', 'Ready for Dispatch', 'Partial Dispatch'] as $sname) {
            $statusIns->execute(['dispatch', $sname, $dispOrder++]);
        }
        $statusIns->execute(['installation', 'Entered', 1]);

        // Keep status display_order number-wise (per type) on existing rows
        $statusOrdUpd = $pdo->prepare(
            "UPDATE planning_status_masters SET display_order = ? WHERE type = ? AND status_name = ?"
        );
        foreach ([
            'raw_material' => ['IN STOCK', 'NEED TO ORDER', 'ORDER DONE'],
            'hardware' => ['IN STOCK', 'NEED TO ORDER', 'ORDER DONE'],
            'measurement_inform' => ['Take measurement', 'Hold', 'Measurement Done'],
            'final_measurement' => ['Partial', 'Complete'],
            'final_production_approval' => ['Go ahead', 'Hold', 'Priority'],
            'final_production_size' => ['Received', 'Complete'],
            'production_report_print' => ['Received', 'Complete'],
            'production_report_cross_check' => ['Received', 'Complete'],
            'production_planning_report' => ['Taken in Process', 'Received'],
            'plited_integrated_order' => ['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'],
            'material_coating' => ['Sent for coating', 'Material sorting', 'Received'],
            'hardware_status' => ['Order Done', 'Received', 'Partial Received', 'In Stock', 'NA', 'CONFIRMATION PENDING'],
            'glass_order_intimation' => ['Please Order', 'Hold', 'NA', 'Customer Scope'],
            'glass_type_plant_site' => ['Entered'],
            'glass_order' => ['Hold due to rate', 'Hold by Marshal', 'Hold by Sir', 'Order Done', 'NA', 'Customer Scope'],
            'glass_received' => ['Partial Receive', 'Receive'],
            'fabrication' => ['In Process', 'Pending', 'Done'],
            'expected_completion' => ['Entered'],
            'quality_check' => ['In process', 'Done'],
            'packing' => ['In process', 'Done'],
            'dispatch' => ['Dispatch Done', 'Ready for Dispatch', 'Partial Dispatch'],
            'installation' => ['Entered'],
        ] as $stype => $snames) {
            $sord = 1;
            foreach ($snames as $sname) {
                $statusOrdUpd->execute([$sord++, $stype, $sname]);
            }
        }

        $rmRole = ensurePlanningRole($pdo, 'raw_material_planning', 'Raw Material Planning', 'Raw Material + Material Coating + Fabrication + Expected Completion + Quality Check', 'planning_staff');
        $hwRole = ensurePlanningRole($pdo, 'hardware_planning', 'Hardware Planning', 'Hardware + Hardware Status + Quality Check (Fabrication view-only)', 'hardware_staff');
        $bothRole = ensurePlanningRole($pdo, 'rm_hw_planning', 'RM & Hardware Planning', 'RM + Hardware + Plited + Glass Order Status', 'rm_hw_staff');
        $miRole = ensurePlanningRole($pdo, 'measurement_inform_planning', 'Informing to take Measurements', 'Measurements + FPA + Cross check');
        $fmRole = ensurePlanningRole($pdo, 'final_measurement_planning', 'Final Measurement + Installation', 'Final Measurement, Installation / Frame & Glass Lifting');
        $dollyRole = ensurePlanningRole($pdo, 'final_production_size_planning', 'Final Production Size', 'Final Production Size stage');
        $dishaRole = ensurePlanningRole($pdo, 'production_report_print_planning', 'Production Report Print', 'Production Report Print stage');
        $jayRole = ensurePlanningRole($pdo, 'production_planning_report_planning', 'Production Planning as per Report', 'Planning Report + Glass + Packing + Dispatch');

        // Dolly / Disha / Jay also need PO create/edit (stage staff with full production CRUD)
        grantProductionStaffPerms($pdo, $dollyRole);
        grantProductionStaffPerms($pdo, $dishaRole);
        grantProductionStaffPerms($pdo, $jayRole);

        $map = $pdo->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES (?, ?)");
        $map->execute(['raw_material', $rmRole]);
        $map->execute(['material_coating', $rmRole]);
        $map->execute(['fabrication', $rmRole]);
        $map->execute(['expected_completion', $rmRole]); // Tejas
        $map->execute(['quality_check', $rmRole]); // Tejas
        $map->execute(['hardware', $hwRole]);
        $map->execute(['hardware_status', $hwRole]);
        // Fabrication: Tejas enters; Sagar views only (planningSharedViewTypes)
        $map->execute(['quality_check', $hwRole]); // Sagar
        $map->execute(['raw_material', $bothRole]);
        $map->execute(['hardware', $bothRole]);
        $map->execute(['plited_integrated_order', $bothRole]);
        $map->execute(['glass_order', $bothRole]); // Jyoti enters; Jay views
        $map->execute(['measurement_inform', $miRole]);
        $map->execute(['final_production_approval', $miRole]);
        $map->execute(['production_report_cross_check', $miRole]);
        // Lead Person (sales_executive) can edit Informing to take Measurements
        $salesRoleSeed = (int) ($pdo->query("SELECT id FROM roles WHERE role_slug = 'sales_executive' LIMIT 1")->fetchColumn() ?: 0);
        if ($salesRoleSeed > 0) {
            $map->execute(['measurement_inform', $salesRoleSeed]);
        }
        $map->execute(['final_measurement', $fmRole]);
        $map->execute(['installation', $fmRole]); // Gautam
        $map->execute(['installation', $miRole]); // Marshal (admin-side)
        $map->execute(['final_production_size', $dollyRole]);
        $map->execute(['production_report_print', $dishaRole]);
        $map->execute(['production_planning_report', $jayRole]);
        $map->execute(['plited_integrated_order', $jayRole]);
        $map->execute(['glass_order_intimation', $jayRole]);
        $map->execute(['glass_type_plant_site', $jayRole]);
        $map->execute(['glass_received', $jayRole]);
        $map->execute(['glass_received', $fmRole]); // Gautam (Site Received Qty)
        $map->execute(['expected_completion', $jayRole]); // Jay (shared with Tejas)
        $map->execute(['packing', $jayRole]);
        $map->execute(['dispatch', $jayRole]);

        // Seed default user→role once (later changes via Users admin stay in effect)
        $assignIfNeeded = $pdo->prepare("
            UPDATE users u
            SET u.role_id = ?
            WHERE UPPER(u.username) = ? AND u.is_active = 1 AND u.role_id <> ?
        ");
        $assignIfNeeded->execute([$rmRole, 'TEJAS', $rmRole]);
        $assignIfNeeded->execute([$hwRole, 'SAGAR', $hwRole]);
        $assignIfNeeded->execute([$bothRole, 'JYOTI', $bothRole]);
        $assignIfNeeded->execute([$fmRole, 'GAUTAM', $fmRole]);
        $assignIfNeeded->execute([$dollyRole, 'DOLLY', $dollyRole]);
        $assignIfNeeded->execute([$dishaRole, 'DISHA', $dishaRole]);
        $assignIfNeeded->execute([$jayRole, 'JAY', $jayRole]);

        // Remove legacy auto-created MARSHAL user (admin handles Marshal stages)
        try {
            $pdo->exec("DELETE FROM users WHERE UPPER(username) = 'MARSHAL'");
        } catch (Throwable $eDelMarshal) {
            try {
                $pdo->exec("UPDATE users SET is_active = 0 WHERE UPPER(username) = 'MARSHAL'");
            } catch (Throwable $e2) {}
        }

        // Grant glass vendor master to Jyoti role
        try {
            $gvPerms = [
                ['glass_vendors', 'view', 'View Glass Vendors'],
                ['glass_vendors', 'add', 'Add Glass Vendor'],
                ['glass_vendors', 'edit', 'Edit Glass Vendor'],
            ];
            $linkGv = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            foreach ($gvPerms as [$mod, $key, $label]) {
                $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?, ?, ?)")
                    ->execute([$mod, $key, $label]);
                $pid = (int) ($pdo->query("SELECT id FROM permissions WHERE module='glass_vendors' AND permission_key=" . $pdo->quote($key) . " LIMIT 1")->fetchColumn() ?: 0);
                if ($pid > 0) {
                    $linkGv->execute([$bothRole, $pid]);
                }
            }
        } catch (Throwable $e) {
        }

        // Force permission refresh if current user role was reassigned
        unset(
            $_SESSION['_prod_perm_loaded'],
            $_SESSION['_planning_seeded_v14'],
            $_SESSION['_planning_seeded_v15'],
            $_SESSION['_planning_seeded_v16'],
            $_SESSION['_planning_seeded_v17'],
            $_SESSION['_planning_seeded_v18'],
            $_SESSION['_planning_seeded_v19'],
            $_SESSION['_planning_seeded_v20'],
            $_SESSION['_planning_seeded_v21'],
            $_SESSION['_planning_seeded_v22'],
            $_SESSION['_planning_seeded_v23'],
            $_SESSION['_planning_seeded_v24'],
            $_SESSION['_planning_seeded_v25'],
            $_SESSION['_planning_seeded_v26'],
            $_SESSION['_planning_seeded_v27'],
            $_SESSION['_planning_seeded_v28'],
            $_SESSION['_planning_seeded_v29'],
            $_SESSION['_planning_seeded_v30'],
            $_SESSION['_planning_seeded_v31'],
            $_SESSION['_planning_seeded_v32'],
            $_SESSION['_planning_seeded_v33'],
            $_SESSION['_planning_seeded_v34'],
            $_SESSION['_planning_seeded_v35']
        );
        unset($_SESSION['_prod_perm_loaded']);
        $_SESSION['_planning_seeded_v36'] = 1;
        $ready = true;
    } catch (Throwable $e) {
    }
}

/** Shared stages every production viewer can see (not edit unless role-mapped). */
function planningSharedViewTypes(?string $roleSlug = null): array {
    $roleSlug = $roleSlug ?? (string) ($_SESSION['role_slug'] ?? '');
    // Jyoti: view FPA + Jay's glass stages; Glass Order Status = Jyoti edit (mapped)
    if ($roleSlug === 'rm_hw_planning') {
        return [
            'final_production_approval',
            'glass_order_intimation',
            'glass_type_plant_site',
        ];
    }
    // Jay: view FPA + Jyoti's Glass Order Status + Cross check, Material Coating, Hardware Status, Fabrication, Quality Check
    if ($roleSlug === 'production_planning_report_planning') {
        return [
            'final_production_approval',
            'production_report_cross_check',
            'material_coating',
            'hardware_status',
            'glass_order',
            'fabrication',
            'quality_check',
        ];
    }
    // Gautam: view Measurements + FPA + Final Production Size + Jay Dispatch; entry = Final Measurement + Installation + Glass received
    if ($roleSlug === 'final_measurement_planning') {
        return [
            'measurement_inform',
            'final_production_approval',
            'final_production_size',
            'dispatch',
        ];
    }
    // Dolly: view FPA + Report Print + Cross check; entry = Final Production Size
    if ($roleSlug === 'final_production_size_planning') {
        return [
            'final_production_approval',
            'production_report_print',
            'production_report_cross_check',
        ];
    }
    // Disha: view FPA + Final Production Size + Cross check; entry = Production Report Print
    if ($roleSlug === 'production_report_print_planning') {
        return [
            'final_production_approval',
            'final_production_size',
            'production_report_cross_check',
        ];
    }
    // Lead Person (sales): view Final Measurement / FPA / Expected / Packing / Dispatch / Installation
    // Edit = Informing to take Measurements (role-mapped)
    if ($roleSlug === 'sales_executive') {
        return [
            'final_measurement',
            'final_production_approval',
            'expected_completion',
            'packing',
            'dispatch',
            'installation',
        ];
    }
    // Sagar: view FPA + Expected + Fabrication (Tejas enters); edit = Hardware / Hardware Status / QC
    if ($roleSlug === 'hardware_planning') {
        return [
            'final_production_approval',
            'expected_completion',
            'fabrication',
        ];
    }
    return [
        // Everyone else: view only (edit = mapped role)
        // measurement_inform: Marshal only (role-mapped) — not shared globally
        'final_production_approval',    // Marshal (+ Tejas view)
        'expected_completion',          // Jay & Tejas
    ];
}

/**
 * Planning types mapped to the current user's role (empty = admin / unmapped = all).
 * @return array{0: bool, 1: string[]} [isAdminView, mappedTypes]
 */
function getUserPlanningAccess(PDO $pdo, ?int $userId = null): array {
    static $cache = [];
    $userId = $userId ?? (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return [false, []];
    }
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }
    // Always resolve role from this userId (not another session user's role)
    $stRole = $pdo->prepare("
        SELECT u.role_id, r.role_slug
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
        WHERE u.id = ?
        LIMIT 1
    ");
    $stRole->execute([$userId]);
    $roleRow = $stRole->fetch(PDO::FETCH_ASSOC) ?: [];
    $roleId = (int) ($roleRow['role_id'] ?? 0);
    $roleSlug = (string) ($roleRow['role_slug'] ?? '');
    if ($roleSlug === '' && (int) ($_SESSION['user_id'] ?? 0) === $userId) {
        $roleSlug = (string) ($_SESSION['role_slug'] ?? ($_SESSION['role'] ?? ''));
    }
    if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || strcasecmp($roleSlug, 'view') === 0) {
        return $cache[$userId] = [true, []];
    }
    $mapped = [];
    if ($roleId > 0) {
        try {
            $st = $pdo->prepare("SELECT planning_type FROM planning_type_roles WHERE role_id = ?");
            $st->execute([$roleId]);
            $mapped = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Throwable $e) {
            $mapped = [];
        }
    }
    $mapped = array_merge($mapped, getUserExtraPlanningTypes($pdo, $userId));
    if ($mapped) {
        return $cache[$userId] = [false, array_values(array_unique($mapped))];
    }
    // No mapping → production admin if they can add/edit (session user only)
    $isAdmin = ((int) ($_SESSION['user_id'] ?? 0) === $userId)
        && (can('production', 'add') || can('production', 'edit'));
    return $cache[$userId] = [$isAdmin, []];
}

/**
 * Ensure production_orders schema exists (idempotent).
 */
function ensureProductionOrdersSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready || !empty($_SESSION['_prod_orders_schema_v11'])) {
        $ready = true;
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `production_orders` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `project_no` varchar(50) NOT NULL,
            `project_name` varchar(200) NOT NULL,
            `site_type_id` int(11) DEFAULT NULL,
            `order_no` varchar(80) DEFAULT NULL,
            `order_type` varchar(20) DEFAULT NULL,
            `parent_order_id` int(11) DEFAULT NULL,
            `total_window_qty` int(11) NOT NULL DEFAULT 0,
            `inquiry_id` int(11) DEFAULT NULL,
            `customer_id` int(11) DEFAULT NULL,
            `lead_name` varchar(200) DEFAULT NULL,
            `coating_shade_id` int(11) DEFAULT NULL,
            `silicon_color_id` int(11) DEFAULT NULL,
            `start_date` date DEFAULT NULL,
            `dispatch_date` date DEFAULT NULL,
            `status` enum('Pending','In Production','Completed') NOT NULL DEFAULT 'Pending',
            `site_clearance` tinyint(1) NOT NULL DEFAULT 0,
            `installation_client_scope` tinyint(1) NOT NULL DEFAULT 0,
            `remark` text DEFAULT NULL,
            `is_active` tinyint(1) NOT NULL DEFAULT 1,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `project_no` (`project_no`),
            UNIQUE KEY `inquiry_id` (`inquiry_id`),
            KEY `idx_po_customer` (`customer_id`),
            KEY `idx_po_status` (`status`),
            KEY `idx_po_shade` (`coating_shade_id`),
            KEY `idx_po_site_type` (`site_type_id`),
            KEY `idx_po_order_type` (`order_type`),
            KEY `idx_po_parent` (`parent_order_id`),
            KEY `idx_po_active` (`is_active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Upgrade existing installs
    $cols = [
        'coating_shade_id' => "ALTER TABLE production_orders ADD COLUMN coating_shade_id INT(11) DEFAULT NULL AFTER lead_name",
        'silicon_color_id' => "ALTER TABLE production_orders ADD COLUMN silicon_color_id INT(11) DEFAULT NULL AFTER coating_shade_id",
        'start_date' => "ALTER TABLE production_orders ADD COLUMN start_date DATE DEFAULT NULL AFTER silicon_color_id",
        'dispatch_date' => "ALTER TABLE production_orders ADD COLUMN dispatch_date DATE DEFAULT NULL AFTER start_date",
        'site_type_id' => "ALTER TABLE production_orders ADD COLUMN site_type_id INT(11) DEFAULT NULL AFTER project_name",
        'site_clearance' => "ALTER TABLE production_orders ADD COLUMN site_clearance TINYINT(1) NOT NULL DEFAULT 0 AFTER site_type_id",
        'installation_client_scope' => "ALTER TABLE production_orders ADD COLUMN installation_client_scope TINYINT(1) NOT NULL DEFAULT 0 AFTER site_clearance",
        'remark' => "ALTER TABLE production_orders ADD COLUMN remark TEXT DEFAULT NULL AFTER installation_client_scope",
        'order_no' => "ALTER TABLE production_orders ADD COLUMN order_no VARCHAR(80) DEFAULT NULL AFTER site_type_id",
        'order_type' => "ALTER TABLE production_orders ADD COLUMN order_type VARCHAR(20) DEFAULT NULL AFTER order_no",
        'parent_order_id' => "ALTER TABLE production_orders ADD COLUMN parent_order_id INT(11) DEFAULT NULL AFTER order_type",
        'is_active' => "ALTER TABLE production_orders ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER remark",
    ];
    foreach ($cols as $col => $sql) {
        try {
            $pdo->query("SELECT `$col` FROM production_orders LIMIT 1");
        } catch (Throwable $e) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e2) {
            }
        }
    }
    // Remove legacy Work Type column (replaced by site_type_id)
    try {
        $pdo->query("SELECT `work_type` FROM production_orders LIMIT 1");
        $pdo->exec("ALTER TABLE production_orders DROP COLUMN `work_type`");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("ALTER TABLE production_orders ADD KEY `idx_po_site_type` (`site_type_id`)");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("ALTER TABLE production_orders ADD KEY `idx_po_order_type` (`order_type`)");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("ALTER TABLE production_orders ADD KEY `idx_po_parent` (`parent_order_id`)");
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("ALTER TABLE production_orders ADD KEY `idx_po_active` (`is_active`)");
    } catch (Throwable $e) {
    }
    unset(
        $_SESSION['_prod_orders_schema'],
        $_SESSION['_prod_orders_schema_v2'],
        $_SESSION['_prod_orders_schema_v3'],
        $_SESSION['_prod_orders_schema_v4'],
        $_SESSION['_prod_orders_schema_v5'],
        $_SESSION['_prod_orders_schema_v6'],
        $_SESSION['_prod_orders_schema_v7'],
        $_SESSION['_prod_orders_schema_v8'],
        $_SESSION['_prod_orders_schema_v10']
    );
    $_SESSION['_prod_orders_schema_v11'] = 1;
    $ready = true;
}

/**
 * Ensure silicon_colors master table, default colors, and permissions exist (idempotent).
 */
function ensureSiliconColorsSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready || !empty($_SESSION['_silicon_colors_ready_v1'])) {
        $ready = true;
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `silicon_colors` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `color_name` varchar(100) NOT NULL,
            `description` text DEFAULT NULL,
            `is_active` tinyint(1) DEFAULT 1,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `color_name` (`color_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $defaults = ['Black', 'White', 'Grey', 'Brown', 'Sales person will inform', 'Transparent'];
    $insColor = $pdo->prepare("INSERT IGNORE INTO silicon_colors (color_name, is_active) VALUES (?, 1)");
    foreach ($defaults as $c) {
        $insColor->execute([$c]);
    }
    try {
        $permSeed = [
            ['silicon_colors', 'view', 'View Silicon Colors'],
            ['silicon_colors', 'add', 'Add Silicon Color'],
            ['silicon_colors', 'edit', 'Edit Silicon Color'],
            ['silicon_colors', 'delete', 'Delete Silicon Color'],
        ];
        $insPerm = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?, ?, ?)");
        foreach ($permSeed as $p) {
            $insPerm->execute($p);
        }
        $permIds = $pdo->query("SELECT id FROM permissions WHERE module = 'silicon_colors'")->fetchAll(PDO::FETCH_COLUMN);
        $roleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin','admin')")->fetchAll(PDO::FETCH_COLUMN);
        if ($roleIds && $permIds) {
            $link = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            foreach ($roleIds as $rid) {
                foreach ($permIds as $pid) {
                    $link->execute([(int) $rid, (int) $pid]);
                }
            }
        }
    } catch (Throwable $e) {
    }
    $_SESSION['_silicon_colors_ready_v1'] = 1;
    $ready = true;
}

/**
 * HR role used for leave approval.
 */
function isLeaveHrRole(?string $roleSlug = null, ?string $roleName = null): bool {
    $slug = strtolower(trim((string) ($roleSlug ?? ($_SESSION['role_slug'] ?? ($_SESSION['role'] ?? '')))));
    $name = strtolower(trim((string) ($roleName ?? ($_SESSION['role_name'] ?? ''))));
    return $slug === 'employee performance' || $slug === 'hr' || $name === 'hr';
}

/**
 * Leave module menu/access:
 * Admin keeps full rights. HR can view all leaves and approve/reject.
 * Other roles see Leaves only when rights are given.
 */
function ensureLeaveModuleRights(PDO $pdo): void {
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    try {
        $permSeed = [
            ['leave_types', 'view', 'View Leave Types'],
            ['leave_types', 'add', 'Add Leave Type'],
            ['leave_types', 'edit', 'Edit Leave Type'],
            ['leave_types', 'delete', 'Delete Leave Type'],
            ['leaves', 'view', 'View Leaves'],
            ['leaves', 'add', 'Apply / Add Leave'],
            ['leaves', 'edit', 'Edit Leave'],
            ['leaves', 'delete', 'Delete Leave'],
            ['leaves', 'approval', 'Approve / Reject Leaves'],
            ['leaves', 'view_all', 'View All Leaves'],
        ];
        $allLeavePermIds = [];
        foreach ($permSeed as $p) {
            $allLeavePermIds[] = productionPermissionId($pdo, $p[0], $p[1], $p[2]);
        }

        $adminRoleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin','admin')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($adminRoleIds as $rid) {
            foreach ($allLeavePermIds as $pid) {
                productionGrantPermission($pdo, (int) $rid, (int) $pid);
            }
        }

        $flag = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1");
        $flag->execute(['leave_module_rights_v1']);
        $done = (string) ($flag->fetchColumn() ?: '') === '1';
        if (!$done) {
            $pdo->exec("
                DELETE rp FROM role_permissions rp
                INNER JOIN permissions p ON p.id = rp.permission_id
                INNER JOIN roles r ON r.id = rp.role_id
                WHERE p.module IN ('leaves', 'leave_types')
                  AND r.role_slug NOT IN ('super_admin', 'admin')
            ");

            $exists = $pdo->prepare("SELECT id FROM settings WHERE setting_key = ? LIMIT 1");
            $exists->execute(['leave_module_rights_v1']);
            $settingId = (int) ($exists->fetchColumn() ?: 0);
            if ($settingId > 0) {
                $pdo->prepare("UPDATE settings SET setting_value = '1' WHERE id = ?")->execute([$settingId]);
            } else {
                $pdo->prepare("INSERT INTO settings (id, setting_key, setting_value, setting_group) VALUES (?, ?, '1', 'leave')")
                    ->execute([productionNextRowId($pdo, 'settings'), 'leave_module_rights_v1']);
            }
        }

        $hrFlag = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1");
        $hrFlag->execute(['leave_hr_rights_v1']);
        $hrDone = (string) ($hrFlag->fetchColumn() ?: '') === '1';
        if (!$hrDone) {
            $hrRoleIds = $pdo->query("
                SELECT id FROM roles
                WHERE role_slug IN ('EMPLOYEE PERFORMANCE', 'hr')
                   OR LOWER(role_name) = 'hr'
            ")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $hrPerms = [
                productionPermissionId($pdo, 'leaves', 'view', 'View Leaves'),
                productionPermissionId($pdo, 'leaves', 'add', 'Apply / Add Leave'),
                productionPermissionId($pdo, 'leaves', 'approval', 'Approve / Reject Leaves'),
                productionPermissionId($pdo, 'leaves', 'view_all', 'View All Leaves'),
            ];
            foreach ($hrRoleIds as $hrRoleId) {
                foreach ($hrPerms as $hrPermId) {
                    productionGrantPermission($pdo, (int) $hrRoleId, (int) $hrPermId);
                }
            }

            $hrExists = $pdo->prepare("SELECT id FROM settings WHERE setting_key = ? LIMIT 1");
            $hrExists->execute(['leave_hr_rights_v1']);
            $hrSettingId = (int) ($hrExists->fetchColumn() ?: 0);
            if ($hrSettingId > 0) {
                $pdo->prepare("UPDATE settings SET setting_value = '1' WHERE id = ?")->execute([$hrSettingId]);
            } else {
                $pdo->prepare("INSERT INTO settings (id, setting_key, setting_value, setting_group) VALUES (?, ?, '1', 'leave')")
                    ->execute([productionNextRowId($pdo, 'settings'), 'leave_hr_rights_v1']);
            }
        }
    } catch (Throwable $eLeaveRights) {
    }
}

/**
 * Ensure leave_types & leaves tables, default leave types, and permissions exist (idempotent).
 */
function ensureLeaveDayPartColumn(PDO $pdo): void {
    try {
        $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'day_part'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) {
            $pdo->exec("ALTER TABLE leaves ADD COLUMN `day_part` VARCHAR(20) NOT NULL DEFAULT 'full' AFTER `is_half_day`");
            $pdo->exec("UPDATE leaves SET day_part = 'first_half' WHERE is_half_day = 1 AND (day_part = '' OR day_part = 'full')");
        }
    } catch (Throwable $eDayPart) {
    }
}

function ensureLeavesSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready || !empty($_SESSION['_leaves_schema_v2'])) {
        $ready = true;
        try {
            foreach (['max_days', 'is_paid', 'description'] as $dropCol) {
                $colReady = $pdo->query("SHOW COLUMNS FROM leave_types LIKE " . $pdo->quote($dropCol))->fetch(PDO::FETCH_ASSOC);
                if ($colReady) {
                    $pdo->exec("ALTER TABLE leave_types DROP COLUMN `$dropCol`");
                }
            }
        } catch (Throwable $eLeaveColsReady) {
        }
        ensureLeaveDayPartColumn($pdo);
        ensureLeaveModuleRights($pdo);
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `leave_types` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `type_name` varchar(100) NOT NULL,
            `is_active` tinyint(1) NOT NULL DEFAULT 1,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `type_name` (`type_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `leaves` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `user_id` int(11) NOT NULL,
            `leave_type_id` int(11) NOT NULL,
            `from_date` date NOT NULL,
            `to_date` date NOT NULL,
            `total_days` decimal(5,1) NOT NULL DEFAULT 1.0,
            `is_half_day` tinyint(1) NOT NULL DEFAULT 0,
            `day_part` varchar(20) NOT NULL DEFAULT 'full',
            `reason` text NOT NULL,
            `status` enum('Pending','Approved','Rejected','Cancelled') NOT NULL DEFAULT 'Pending',
            `action_remark` text DEFAULT NULL,
            `approved_by` int(11) DEFAULT NULL,
            `approved_at` datetime DEFAULT NULL,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_leaves_user` (`user_id`),
            KEY `idx_leaves_type` (`leave_type_id`),
            KEY `idx_leaves_status` (`status`),
            KEY `idx_leaves_dates` (`from_date`, `to_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    try {
        foreach (['max_days', 'is_paid', 'description'] as $dropCol) {
            $col = $pdo->query("SHOW COLUMNS FROM leave_types LIKE " . $pdo->quote($dropCol))->fetch(PDO::FETCH_ASSOC);
            if ($col) {
                $pdo->exec("ALTER TABLE leave_types DROP COLUMN `$dropCol`");
            }
        }
    } catch (Throwable $eLeaveCols) {
    }

    $defaultTypes = [
        'Emergency Leave',
    ];
    $insType = $pdo->prepare("INSERT IGNORE INTO leave_types (type_name, is_active) VALUES (?, 1)");
    foreach ($defaultTypes as $dt) {
        $insType->execute([$dt]);
    }

    try {
        $permSeed = [
            ['leave_types', 'view', 'View Leave Types'],
            ['leave_types', 'add', 'Add Leave Type'],
            ['leave_types', 'edit', 'Edit Leave Type'],
            ['leave_types', 'delete', 'Delete Leave Type'],
            ['leaves', 'view', 'View Leaves'],
            ['leaves', 'add', 'Apply / Add Leave'],
            ['leaves', 'edit', 'Edit Leave'],
            ['leaves', 'delete', 'Delete Leave'],
            ['leaves', 'approval', 'Approve / Reject Leaves'],
            ['leaves', 'view_all', 'View All Leaves'],
        ];
        $insPerm = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?, ?, ?)");
        foreach ($permSeed as $p) {
            $insPerm->execute($p);
        }

        ensureLeaveModuleRights($pdo);
    } catch (Throwable $e) {
    }
    try {
        $pdo->exec("ALTER TABLE notifications MODIFY COLUMN reference_type ENUM('inquiry','followup','visit','attendance','production','leave') DEFAULT NULL");
    } catch (Throwable $eRef) {
    }
    unset($_SESSION['_leaves_schema_v1']);
    $_SESSION['_leaves_schema_v2'] = 1;
    ensureLeaveDayPartColumn($pdo);
    $ready = true;
}

/**
 * Next production Order No. = highest numeric order_no + 1.
 * (Not by latest id — live data may have reverse order_no vs id.)
 * Starts at 1 when none exist.
 */
function nextProductionOrderNo(PDO $pdo): string {
    ensureProductionOrdersSchema($pdo);
    $max = 0;
    try {
        $raw = $pdo->query("
            SELECT MAX(CAST(order_no AS UNSIGNED))
            FROM production_orders
            WHERE COALESCE(is_active, 1) = 1
              AND order_no IS NOT NULL
              AND TRIM(order_no) <> ''
              AND order_no REGEXP '^[0-9]+$'
        ")->fetchColumn();
        $max = (int) ($raw ?: 0);
    } catch (Throwable $e) {
        $max = 0;
    }
    return (string) ($max + 1);
}

/**
 * Suggested Order No. for a sub-order under a parent (e.g. 14-1, 14-2).
 * Falls back to global nextProductionOrderNo when parent has no order_no.
 */
function nextSubProductionOrderNo(PDO $pdo, int $parentId): string {
    ensureProductionOrdersSchema($pdo);
    if ($parentId <= 0) {
        return nextProductionOrderNo($pdo);
    }
    $st = $pdo->prepare("SELECT order_no FROM production_orders WHERE id = ? LIMIT 1");
    $st->execute([$parentId]);
    $parentNo = trim((string) ($st->fetchColumn() ?: ''));
    if ($parentNo === '') {
        return nextProductionOrderNo($pdo);
    }
    $maxSuffix = 0;
    try {
        $stC = $pdo->prepare("
            SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(order_no, '-', -1) AS UNSIGNED)), 0)
            FROM production_orders
            WHERE parent_order_id = ?
              AND COALESCE(is_active, 1) = 1
              AND order_no LIKE ?
        ");
        $stC->execute([$parentId, $parentNo . '-%']);
        $maxSuffix = (int) ($stC->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        $maxSuffix = 0;
    }
    return $parentNo . '-' . ($maxSuffix + 1);
}

/**
 * Production order remarks log (append-only). Anyone with production view can add;
 * all remarks are visible (admin sees every entry with user + time).
 */
function ensureProductionOrderRemarksSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready || !empty($_SESSION['_prod_order_remarks_schema_v1'])) {
        $ready = true;
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `production_order_remarks` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `production_order_id` int(11) NOT NULL,
            `remark` text NOT NULL,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_por_order` (`production_order_id`),
            KEY `idx_por_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    // One-time migrate legacy single remark column into log
    try {
        $pdo->query("SELECT remark FROM production_orders LIMIT 1");
        $rows = $pdo->query("
            SELECT id, remark, created_by
            FROM production_orders
            WHERE remark IS NOT NULL AND TRIM(remark) <> ''
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows) {
            $ins = $pdo->prepare("
                INSERT INTO production_order_remarks (production_order_id, remark, created_by)
                SELECT ?, ?, ?
                FROM DUAL
                WHERE NOT EXISTS (
                    SELECT 1 FROM production_order_remarks
                    WHERE production_order_id = ? AND remark = ? LIMIT 1
                )
            ");
            foreach ($rows as $r) {
                $oid = (int) $r['id'];
                $txt = trim((string) $r['remark']);
                $uid = (int) ($r['created_by'] ?? 0) ?: null;
                $ins->execute([$oid, $txt, $uid, $oid, $txt]);
            }
        }
    } catch (Throwable $e) {
    }
    $_SESSION['_prod_order_remarks_schema_v1'] = 1;
    $ready = true;
}

/**
 * Marshal / Super Admin can set Site Clearance on a production order.
 */
function canManageSiteClearance(PDO $pdo, ?int $userId = null): bool {
    $userId = $userId ?? (int) ($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }
    $roleSlug = (string) ($_SESSION['role_slug'] ?? '');
    if ($roleSlug === 'super_admin' || $roleSlug === 'measurement_inform_planning') {
        return true;
    }
    return canUpdatePlanningType($pdo, 'measurement_inform', $userId);
}

/**
 * Resolve display lead/dealer/customer name for an inquiry.
 */
function getLeadNameForInquiry(PDO $pdo, int $inquiryId): string {
    if ($inquiryId <= 0) {
        return 'Direct';
    }
    $st = $pdo->prepare("
        SELECT COALESCE(
            NULLIF(CASE
                WHEN i.lead_type = 'Dealer' THEN d.dealer_name
                WHEN i.lead_type = 'Architect' THEN a.architect_name
                WHEN i.lead_type = 'Customer' THEN c.customer_name
                WHEN i.lead_type = 'Other' THEN COALESCE(NULLIF(i.client_name, ''), a.architect_name, i.basic_customer_name)
                ELSE COALESCE(NULLIF(i.client_name, ''), i.basic_customer_name, c.customer_name, d.dealer_name, a.architect_name)
            END, ''),
            'Direct'
        ) AS lead_name
        FROM inquiries i
        LEFT JOIN dealers d ON i.dealer_id = d.id
        LEFT JOIN architects a ON i.architect_id = a.id
        LEFT JOIN customers c ON i.customer_id = c.id
        WHERE i.id = ?
        LIMIT 1
    ");
    $st->execute([$inquiryId]);
    return (string) ($st->fetchColumn() ?: 'Direct');
}

/**
 * Find existing production order id for an inquiry (if any).
 */
function getProductionOrderIdByInquiry(PDO $pdo, int $inquiryId): ?int {
    if ($inquiryId <= 0) {
        return null;
    }
    ensureProductionOrdersSchema($pdo);
    $st = $pdo->prepare("SELECT id FROM production_orders WHERE inquiry_id = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
    $st->execute([$inquiryId]);
    $id = $st->fetchColumn();
    return $id ? (int) $id : null;
}
?>
