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

function apiCan(PDO $pdo, array $user, string $module, string $action): bool {
    $roleSlug = (string)($user['role_slug'] ?? '');
    if ($roleSlug === 'super_admin') return true;

    $roleId = (int)($user['role_id'] ?? 0);
    if ($roleId <= 0) return false;

    $module = strtolower(trim($module));
    $action = strtolower(trim($action));
    if ($module === '' || $action === '') return false;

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
 * Require attendance check before accessing any module
 * Call this in protected APIs after validateApiToken()
 * Skip for: super_admin role, attendance API itself
 */
function apiRequireAttendance(PDO $pdo, array $user, string $currentApi = ''): void {
    // Skip attendance check for certain APIs
    $skipApis = ['attendance', 'login', 'logout', 'profile', 'permissions'];
    if (in_array($currentApi, $skipApis)) {
        return;
    }
    
    // Skip for super_admin
    $roleSlug = (string)($user['role_slug'] ?? '');
    if ($roleSlug === 'super_admin') {
        return;
    }
    
    $today = date('Y-m-d');
    $lastPunchDate = $user['last_punch_date'] ?? null;
    $hasPunchedIn = !empty($user['punch_in_datetime']) && $lastPunchDate === $today;
    
    if (!$hasPunchedIn) {
        apiJson(403, 'Please mark your attendance (punch in) first to access other modules', [
            'requires_attendance' => true,
            'attendance_required' => true,
            'action_required' => 'punch_in'
        ], 403);
    }
}
