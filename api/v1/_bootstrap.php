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
