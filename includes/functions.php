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
        SELECT p.module, p.permission_key
        FROM role_permissions rp
        JOIN permissions p ON rp.permission_id = p.id
        JOIN users u ON rp.role_id = u.role_id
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
    if (!isset($_SESSION['permissions']) || (int)($_SESSION['permissions_version'] ?? 0) !== 1) {
        global $pdo;
        if ($pdo instanceof PDO) {
            loadUserPermissions($pdo, $_SESSION['user_id']);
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
function timeAgo(string $datetime): string {
    $now  = new DateTime();
    $past = new DateTime($datetime);
    $diff = $now->diff($past);
    if ($diff->y > 0) return $diff->y . 'y ago';
    if ($diff->m > 0) return $diff->m . 'mo ago';
    if ($diff->d > 0) return $diff->d . 'd ago';
    if ($diff->h > 0) return $diff->h . 'h ago';
    if ($diff->i > 0) return $diff->i . 'm ago';
    return 'Just now';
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

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `notifications` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `user_id` int(11) NOT NULL,
            `title` varchar(200) NOT NULL,
            `message` text NOT NULL,
            `type` enum('Followup Reminder','Inquiry Assigned','Visit Reminder','System','Other') DEFAULT 'Other',
            `reference_type` enum('inquiry','followup','visit','attendance') DEFAULT NULL,
            `reference_id` int(11) DEFAULT NULL,
            `link_url` varchar(255) DEFAULT NULL,
            `is_read` tinyint(1) DEFAULT 0,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_notifications_user_read` (`user_id`,`is_read`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
    try { $pdo->query("SELECT link_url FROM notifications LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec("ALTER TABLE notifications ADD COLUMN link_url VARCHAR(255) NULL AFTER reference_id"); } catch (Throwable $e2) {} }
    try { $pdo->query("SELECT created_by FROM notifications LIMIT 1"); }
    catch (Throwable $e) { try { $pdo->exec("ALTER TABLE notifications ADD COLUMN created_by INT(11) NULL AFTER is_read"); } catch (Throwable $e2) {} }
    try { $pdo->exec("ALTER TABLE notifications ADD INDEX idx_notifications_user_read (user_id, is_read)"); } catch (Throwable $e) {}

    $ready = true;
}

// Ensure followups table exists for reminder generation and counts.
function ensureFollowupsSchema(PDO $pdo): void {
    static $ready = false;
    if ($ready) return;

    try {
        $pdo->query("SELECT id FROM followups LIMIT 1");
        $ready = true;
        return;
    } catch (Throwable $e) {
        // continue
    }

    // Create a compatible followups table (without foreign keys for legacy DB safety).
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `followups` (
              `id` int(11) NOT NULL AUTO_INCREMENT,
              `inquiry_id` int(11) NOT NULL,
              `followup_date` date NOT NULL,
              `followup_time` time DEFAULT NULL,
              `followup_type` varchar(30) DEFAULT 'Call',
              `remarks` text DEFAULT NULL,
              `outcome` text DEFAULT NULL,
              `followup_status_id` int(11) DEFAULT NULL,
              `status` varchar(30) DEFAULT 'Scheduled',
              `next_followup_date` date DEFAULT NULL,
              `next_followup_time` time DEFAULT NULL,
              `reminder_sent` tinyint(1) DEFAULT 0,
              `done_by` int(11) DEFAULT NULL,
              `created_by` int(11) DEFAULT NULL,
              `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_followups_inquiry` (`inquiry_id`),
              KEY `idx_followups_status` (`status`),
              KEY `idx_followups_date` (`followup_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    } catch (Throwable $e) {
        // If DB doesn't allow, stop trying.
        $ready = true;
        return;
    }

    // Ensure commonly used columns exist (safe on older DBs).
    $cols = [
        'followup_status_id' => "ALTER TABLE followups ADD COLUMN followup_status_id INT(11) NULL AFTER outcome",
        'reminder_sent'      => "ALTER TABLE followups ADD COLUMN reminder_sent tinyint(1) DEFAULT 0 AFTER next_followup_time",
        'created_by'         => "ALTER TABLE followups ADD COLUMN created_by INT(11) NULL AFTER done_by",
        'created_at'         => "ALTER TABLE followups ADD COLUMN created_at timestamp DEFAULT CURRENT_TIMESTAMP",
        'updated_at'         => "ALTER TABLE followups ADD COLUMN updated_at timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
    ];
    foreach ($cols as $col => $ddl) {
        try { $pdo->query("SELECT $col FROM followups LIMIT 1"); }
        catch (Throwable $e) { try { $pdo->exec($ddl); } catch (Throwable $e2) {} }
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

    $allowedRefs = ['inquiry', 'followup', 'visit', 'attendance'];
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
?>
