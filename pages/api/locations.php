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

    // ── POST: Add new Country / State / City ────────────────────────────────
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $postAction = $_POST['action'] ?? '';

        if ($postAction === 'add_country') {
            requirePermission('countries', 'add');
            $name = trim((string)($_POST['country_name'] ?? ''));
            if ($name === '') { echo json_encode(['ok' => false, 'msg' => 'Country name is required']); exit; }
            $stmt = $pdo->prepare("INSERT IGNORE INTO countries (country_name, is_active, created_by) VALUES (?, 1, ?)");
            $stmt->execute([$name, (int)($_SESSION['user_id'] ?? 0)]);
            $stmt2 = $pdo->prepare("SELECT id FROM countries WHERE country_name=?");
            $stmt2->execute([$name]);
            $id = (int)$stmt2->fetchColumn();
            echo json_encode(['ok' => true, 'id' => $id, 'name' => $name]);
            exit;
        }

        if ($postAction === 'add_state') {
            requirePermission('states', 'add');
            $name      = trim((string)($_POST['state_name'] ?? ''));
            $countryId = (int)($_POST['country_id'] ?? 0);
            if ($name === '')     { echo json_encode(['ok' => false, 'msg' => 'State name is required']); exit; }
            if ($countryId <= 0) { echo json_encode(['ok' => false, 'msg' => 'Country is required for adding a state']); exit; }
            $stmt = $pdo->prepare("INSERT IGNORE INTO states (country_id, state_name, is_active, created_by) VALUES (?, ?, 1, ?)");
            $stmt->execute([$countryId, $name, (int)($_SESSION['user_id'] ?? 0)]);
            $stmt2 = $pdo->prepare("SELECT id FROM states WHERE country_id=? AND state_name=?");
            $stmt2->execute([$countryId, $name]);
            $id = (int)$stmt2->fetchColumn();
            echo json_encode(['ok' => true, 'id' => $id, 'name' => $name]);
            exit;
        }

        if ($postAction === 'add_city') {
            requirePermission('cities', 'add');
            $name    = trim((string)($_POST['city_name'] ?? ''));
            $stateId = (int)($_POST['state_id'] ?? 0);
            if ($name === '')   { echo json_encode(['ok' => false, 'msg' => 'City name is required']); exit; }
            if ($stateId <= 0) { echo json_encode(['ok' => false, 'msg' => 'State is required for adding a city']); exit; }
            $stmt = $pdo->prepare("INSERT IGNORE INTO cities (state_id, city_name, is_active, created_by) VALUES (?, ?, 1, ?)");
            $stmt->execute([$stateId, $name, (int)($_SESSION['user_id'] ?? 0)]);
            $stmt2 = $pdo->prepare("SELECT id FROM cities WHERE state_id=? AND city_name=?");
            $stmt2->execute([$stateId, $name]);
            $id = (int)$stmt2->fetchColumn();
            echo json_encode(['ok' => true, 'id' => $id, 'name' => $name]);
            exit;
        }
    }

    echo json_encode(['ok' => false, 'rows' => [], 'msg' => 'Unknown action']);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'rows' => [], 'msg' => 'Request failed: ' . $e->getMessage()]);
}
