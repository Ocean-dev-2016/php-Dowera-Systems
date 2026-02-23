<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/functions.php';

requireAuth();

header('Content-Type: application/json; charset=UTF-8');

$action = $_GET['action'] ?? '';

try {
    if ($action === 'states') {
        $countryId = (int)($_GET['country_id'] ?? 0);
        if ($countryId <= 0) {
            echo json_encode(['ok' => true, 'rows' => []]);
            exit;
        }
        $stmt = $pdo->prepare("SELECT id, state_name FROM states WHERE is_active=1 AND country_id=? ORDER BY state_name");
        $stmt->execute([$countryId]);
        $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['state_name']], $stmt->fetchAll(PDO::FETCH_ASSOC));
        echo json_encode(['ok' => true, 'rows' => $rows]);
        exit;
    }

    if ($action === 'cities') {
        $stateId = (int)($_GET['state_id'] ?? 0);
        if ($stateId <= 0) {
            echo json_encode(['ok' => true, 'rows' => []]);
            exit;
        }
        $stmt = $pdo->prepare("SELECT id, city_name FROM cities WHERE is_active=1 AND state_id=? ORDER BY city_name");
        $stmt->execute([$stateId]);
        $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['city_name']], $stmt->fetchAll(PDO::FETCH_ASSOC));
        echo json_encode(['ok' => true, 'rows' => $rows]);
        exit;
    }

    echo json_encode(['ok' => false, 'rows' => [], 'msg' => 'Unknown action']);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'rows' => [], 'msg' => 'Request failed']);
}

