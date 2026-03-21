<?php
/**
 * Dowera API v1 Bootstrap
 * - Sets common headers (CORS + JSON)
 * - Handles OPTIONS preflight
 * - Loads DB + shared functions
 * - Provides consistent response helpers
 */

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");
date_default_timezone_set('Asia/Kolkata');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

define('BASEPATH', true);
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/functions.php';

function apiJson(int $status, string $message = '', mixed $data = null, ?int $httpStatus = null): void {
    $http = $httpStatus ?? $status;
    if ($http < 100 || $http > 599) $http = 500;
    http_response_code($http);

    if ($data === null) $data = new stdClass();

    echo json_encode([
        'status' => $status,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function apiRequireMethod(string ...$allowed): void {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
    $allowed = array_values(array_unique(array_map('strtoupper', $allowed)));
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        apiJson(405, 'Method Not Allowed', new stdClass(), 405);
    }
}

function apiBearerToken(): ?string {
    $headers = getallheaders();
    $authHeader = (string)($headers['Authorization'] ?? $headers['authorization'] ?? '');
    if (preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        return $matches[1];
    }
    return null;
}

/**
 * Read raw request body once (php://input is not reliably re-readable).
 */
function apiRawBody(): string {
    static $raw = null;
    if ($raw === null) {
        $raw = (string)file_get_contents('php://input');
    }
    return $raw;
}

/**
 * Decode request JSON body (array only).
 */
function apiJsonBody(): ?array {
    $raw = apiRawBody();
    if ($raw === '') return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/**
 * Unified request input for POST APIs.
 * - If JSON body is present, returns decoded JSON array
 * - Else returns $_POST
 */
function apiRequestData(): array {
    $json = apiJsonBody();
    return is_array($json) ? $json : $_POST;
}

/**
 * Core permission check function (Direct DB check)
 */
function apiCheckDirectPermission(PDO $pdo, int $roleId, string $module, string $action): bool {
    if ($roleId <= 0) return false;
    static $cache = [];
    $key = $roleId . '|' . $module . '|' . $action;
    if (array_key_exists($key, $cache)) return $cache[$key];

    $stmt = $pdo->prepare("
        SELECT 1
        FROM role_permissions rp
        JOIN permissions p ON rp.permission_id = p.id
        WHERE rp.role_id = ?
          AND LOWER(TRIM(p.module)) = ?
          AND LOWER(TRIM(p.permission_key)) = ?
        LIMIT 1
    ");
    $stmt->execute([$roleId, $module, $action]);
    $cache[$key] = (bool)$stmt->fetchColumn();
    return $cache[$key];
}

/**
 * Check if user has permission, including implicit dependencies for masters.
 */
function apiCan(PDO $pdo, array $user, string $module, string $action): bool {
    $roleSlug = (string)($user['role_slug'] ?? '');
    if ($roleSlug === 'super_admin') return true;

    $roleId = (int)($user['role_id'] ?? 0);
    if ($roleId <= 0) return false;

    $module = strtolower(trim($module));
    $action = strtolower(trim($action));

    // 1. Direct permission check
    if (apiCheckDirectPermission($pdo, $roleId, $module, $action)) return true;

    // 2. Implicit permission mapping for dropdowns / masters
    if ($action === 'view') {
        $dependencies = [
            'sources'           => ['inquiries'],
            'site_types'        => ['inquiries'],
            'inquiry_statuses'  => ['inquiries'],
            'followup_statuses' => ['inquiries', 'followups'],
            'countries'         => ['inquiries', 'dealers', 'architects', 'customers'],
            'states'            => ['inquiries', 'dealers', 'architects', 'customers'],
            'cities'            => ['inquiries', 'dealers', 'architects', 'customers'],
        ];

        if (isset($dependencies[$module])) {
            foreach ($dependencies[$module] as $parent) {
                // If user can view or add the parent module, allow viewing of the master list
                if (apiCheckDirectPermission($pdo, $roleId, $parent, 'view') || 
                    apiCheckDirectPermission($pdo, $roleId, $parent, 'add')) {
                    return true;
                }
            }
        }
    }

    return false;
}

function apiRequirePermission(PDO $pdo, array $user, string $module, string $action): void {
    if (!apiCan($pdo, $user, $module, $action)) {
        apiJson(403, 'Forbidden', new stdClass(), 403);
    }
}

function apiUserPermissions(PDO $pdo, array $user): array {
    $roleSlug = (string)($user['role_slug'] ?? '');
    $roleId = (int)($user['role_id'] ?? 0);

    if ($roleSlug === 'super_admin') {
        $rows = $pdo->query("SELECT module, permission_key FROM permissions")->fetchAll(PDO::FETCH_ASSOC);
    } elseif ($roleId > 0) {
        $stmt = $pdo->prepare("
            SELECT p.module, p.permission_key
            FROM role_permissions rp
            JOIN permissions p ON rp.permission_id = p.id
            WHERE rp.role_id = ?
        ");
        $stmt->execute([$roleId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rows = [];
    }

    $map = [];
    foreach ($rows as $row) {
        $module = strtolower(trim((string)($row['module'] ?? '')));
        $key = strtolower(trim((string)($row['permission_key'] ?? '')));
        if ($module === '' || $key === '') continue;
        $map[$module][$key] = true;
    }

    // Add implicit "view" permissions for masters if user has parent access
    if ($roleSlug !== 'super_admin') {
        $dependencies = [
            'sources'           => ['inquiries'],
            'site_types'        => ['inquiries'],
            'inquiry_statuses'  => ['inquiries'],
            'followup_statuses' => ['inquiries', 'followups'],
            'countries'         => ['inquiries', 'dealers', 'architects', 'customers'],
            'states'            => ['inquiries', 'dealers', 'architects', 'customers'],
            'cities'            => ['inquiries', 'dealers', 'architects', 'customers'],
        ];

        foreach ($dependencies as $master => $parents) {
            if (empty($map[$master]['view'])) {
                foreach ($parents as $parent) {
                    if (!empty($map[$parent]['view']) || !empty($map[$parent]['add'])) {
                        $map[$master]['view'] = true;
                        break;
                    }
                }
            }
        }
    }

    return $map;
}

function apiUserPermissionsFlat(array $permMap): array {
    $flat = [];
    foreach ($permMap as $module => $keys) {
        if (!is_array($keys)) continue;
        foreach ($keys as $key => $v) {
            if ($v) $flat[] = $module . '.' . $key;
        }
    }
    sort($flat);
    return $flat;
}

/**
 * Returns permissions as an array of objects:
 * [ { "module_name": "architects", "view": true, "add": true, "edit": true, "delete": true, "assign": false }, ... ]
 */
function apiUserPermissionsStructured(PDO $pdo, array $user): array {
    $roleSlug = (string)($user['role_slug'] ?? '');
    $roleId = (int)($user['role_id'] ?? 0);

    // 1. Get all available modules and permission keys from master table
    $allPerms = $pdo->query("SELECT module, permission_key FROM permissions ORDER BY module, CASE permission_key WHEN 'view' THEN 1 WHEN 'add' THEN 2 WHEN 'edit' THEN 3 WHEN 'delete' THEN 4 ELSE 5 END")->fetchAll(PDO::FETCH_ASSOC);

    // 2. Identify all possible modules and ensure standard keys are present
    $structure = [];
    $standardKeys = ['view', 'add', 'edit', 'delete', 'assign'];

    foreach ($allPerms as $p) {
        $mod = strtolower(trim($p['module']));
        $key = strtolower(trim($p['permission_key']));
        if ($mod === '') continue;

        // Ensure module exists in structure
        if (!isset($structure[$mod])) {
            foreach ($standardKeys as $sk) {
                $structure[$mod][$sk] = false;
            }
        }

        if ($key !== '') {
            $structure[$mod][$key] = false;
        }
    }

    // 3. Fetch user's actual permissions
    $userMap = apiUserPermissions($pdo, $user);

    // 4. Fill the structure
    $result = [];
    foreach ($structure as $moduleName => $keys) {
        $moduleObj = ['module_name' => $moduleName];
        foreach ($keys as $key => $val) {
            $moduleObj[$key] = isset($userMap[$moduleName][$key]) ? (bool)$userMap[$moduleName][$key] : false;
        }
        $result[] = $moduleObj;
    }

    return $result;
}

/**
 * Auto Punch-Out: silently close any open attendance record when
 * the user's configured punch_out_time has passed,
 * then delete the user's token to force logout.
 *
 * Handles two cases:
 *  1. Open record from a PREVIOUS day  → always close (office hours obviously ended)
 *  2. Open record from TODAY           → close only if currentTime >= punch_out_time
 *
 * Called automatically from apiRequireAttendance() — no per-API changes needed.
 */
function apiAutoPunchOut(PDO $pdo, array $user): bool {

    // Skip auto logout if user has it disabled
    if (isset($user['disable_auto_logout']) && (int)$user['disable_auto_logout'] === 1) {
        return false;
    }

   

    $today              = date('Y-m-d');
    $currentTime        = date('H:i:s');
    $punchOutTimeConfig = (string)($user['punch_out_time'] ?? '18:00:00');
    $now                = date('Y-m-d H:i:s');

    // ── Case 1: Open record from a PREVIOUS day ──────────────────────────────
    // If user punched in yesterday (or earlier) and forgot to punch out,
    // auto-close it using that day's date and the configured punch-out time.
    $stPrev = $pdo->prepare("
        SELECT id, attendance_in_date FROM attendance
        WHERE user_id = ? AND attendance_in_date < ? AND check_out_time IS NULL
        ORDER BY id DESC LIMIT 1
    ");
    $stPrev->execute([$user['id'], $today]);
    $prevRow = $stPrev->fetch(PDO::FETCH_ASSOC);

    if ($prevRow) {
        $prevDate = (string)$prevRow['attendance_in_date'];

        // Close the old attendance record using the previous day's date
        $pdo->prepare("
            UPDATE attendance SET
                attendance_out_date = ?,
                check_out_time      = ?,
                check_out_lat       = 0,
                check_out_lng       = 0,
                check_out_photo     = NULL,
                check_out_address   = 'Auto punch out',
                updated_at          = ?
            WHERE id = ?
        ")->execute([$prevDate, $punchOutTimeConfig, $now, $prevRow['id']]);

        // Update users table
        $pdo->prepare("
            UPDATE users SET
                punch_out_datetime  = ?,
                punch_out_latitude  = 0,
                punch_out_longitude = 0,
                punch_out_photo     = NULL,
                punch_out_address   = 'Auto punch out'
            WHERE id = ?
        ")->execute([$now, $user['id']]);

        // Auto logout: delete the current Bearer token
        $token = apiBearerToken();
        if ($token !== null) {
            $pdo->prepare("DELETE FROM users_tokens WHERE token = ?")
                ->execute([$token]);
        }

        return true; // Fired for previous day's record
    }
    
    // ── Case 2: Open record from TODAY ────────────────────────────────────────
    // Only close if current time has passed the configured punch-out time
    if ($currentTime < $punchOutTimeConfig) return false;

    $stToday = $pdo->prepare("
        SELECT id FROM attendance
        WHERE user_id = ? AND attendance_in_date = ? AND check_out_time IS NULL
        ORDER BY id DESC LIMIT 1
    ");
    $stToday->execute([$user['id'], $today]);
    $openId = $stToday->fetchColumn();

    if (!$openId) return false; // Nothing to close

    // Close today's attendance record
    $pdo->prepare("
        UPDATE attendance SET
            attendance_out_date = ?,
            check_out_time      = ?,
            check_out_lat       = 0,
            check_out_lng       = 0,
            check_out_photo     = NULL,
            check_out_address   = 'Auto punch out',
            updated_at          = ?
        WHERE id = ?
    ")->execute([$today, $punchOutTimeConfig, $now, $openId]);

    // Update users table
    $pdo->prepare("
        UPDATE users SET
            punch_out_datetime  = ?,
            punch_out_latitude  = 0,
            punch_out_longitude = 0,
            punch_out_photo     = NULL,
            punch_out_address   = 'Auto punch out'
        WHERE id = ?
    ")->execute([$now, $user['id']]);

    // Auto logout: delete the current Bearer token
    $token = apiBearerToken();
    if ($token !== null) {
        $pdo->prepare("DELETE FROM users_tokens WHERE token = ?")
            ->execute([$token]);
    }
     
    return true; // Auto punch-out + logout fired
}

/**
 * Require attendance check before accessing any module.
 * Call this in protected APIs after validateApiToken().
 * Skip for: super_admin role, attendance API itself.
 *
 * Also triggers auto punch-out when office hours have ended.
 */
/**
 * Heartbeat Location Tracking
 * Automatically called by apiRequireAttendance to capture locations from ANY API request.
 */
function apiAutoTrackLocation(PDO $pdo, array $user): void {
    $data = apiRequestData();
    $lat  = (float)($data['tracking_latitude']  ?? $data['latitude']  ?? 0);
    $lng  = (float)($data['tracking_longitude'] ?? $data['longitude'] ?? 0);
    
    if ($lat == 0 || $lng == 0) return;

    $address  = trim($data['tracking_address']  ?? $data['address']  ?? '');
    $accuracy = (float)($data['accuracy']       ?? 0);
    $platform = trim($data['platform']          ?? 'web');

    // Haversine helper
    $getDist = function($l1, $o1, $l2, $o2) {
        if ($l1 == $l2 && $o1 == $o2) return 0;
        $theta = $o1 - $o2;
        $dist = sin(deg2rad($l1)) * sin(deg2rad($l2)) + cos(deg2rad($l1)) * cos(deg2rad($l2)) * cos(deg2rad($theta));
        return rad2deg(acos(min(1, max(-1, $dist)))) * 60 * 1.1515 * 1609.344;
    };

    // Check last point
    $stmt = $pdo->prepare("SELECT latitude, longitude FROM user_locations WHERE user_id = ? ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$user['id']]);
    $last = $stmt->fetch();

    if ($last) {
        // Only skip if the coordinates are exactly the same as the last captured point
        if ($lat == (float)$last['latitude'] && $lng == (float)$last['longitude']) {
            return;
        }
    }

    // Save
    $ins = $pdo->prepare("INSERT INTO user_locations (user_id, latitude, longitude, accuracy, address, platform) VALUES (?, ?, ?, ?, ?, ?)");
    $ins->execute([$user['id'], $lat, $lng, $accuracy, $address ?: null, $platform]);
}

function apiRequireAttendance(PDO $pdo, array $user, string $currentApi = ''): void {
    // 1. Heartbeat Tracking: Capture location from any API if coordinates exist
    // Skip if this IS the explicit tracking API to avoid double-insertion
    if ($currentApi !== 'tracking') {
        apiAutoTrackLocation($pdo, $user);
    }

    // Skip attendance check for certain APIs
    $skipApis = ['attendance', 'login', 'logout', 'profile', 'permissions', 'dashboard'];
    if (in_array($currentApi, $skipApis)) {
        return;
    }

    // Auto punch-out + logout fires for ALL roles (including super_admin) if open record exists
    if (apiAutoPunchOut($pdo, $user)) {
        apiJson(401, 'Your session has ended. Office hours are over, you have been punched out and logged out automatically.', [
            'force_logout'   => true,
            'action_required'=> 'login'
        ], 401);
    }

    // super_admin does not need to punch in to access APIs
    $roleSlug = (string)($user['role_slug'] ?? '');
    if ($roleSlug === 'super_admin') {
        return;
    }

    $today = date('Y-m-d');
    $lastPunchDate = $user['last_punch_date'] ?? null;
    $hasPunchedIn = !empty($user['punch_in_datetime']) && $lastPunchDate === $today;

    /*
    if (!$hasPunchedIn) {
        apiJson(403, 'Please mark your attendance (punch in) first to access other modules', [
            'requires_attendance' => true,
            'attendance_required' => true,
            'action_required'     => 'punch_in'
        ], 403);
    }
    */
}
