<?php
/**
 * Dowera API v1 â€” Locations
 * Method: GET
 * Public: Yes
 *
 * Query:
 * - action=states&country_id=1
 * - action=cities&state_id=1
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET');

$action = (string)($_GET['action'] ?? '');

try {
    if ($action === 'states') {
        $countryId = (int)($_GET['country_id'] ?? 0);
        if ($countryId <= 0) apiJson(200, 'No data found', [], 200);

        $stmt = $pdo->prepare("SELECT id, state_name FROM states WHERE is_active=1 AND country_id=? ORDER BY state_name");
        $stmt->execute([$countryId]);
        $rows = array_map(
            fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['state_name']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
        $msg = count($rows) > 0 ? 'Data fetched' : 'No data found';
        apiJson(200, $msg, $rows, 200);
    }

    if ($action === 'cities') {
        $stateId = (int)($_GET['state_id'] ?? 0);
        if ($stateId <= 0) apiJson(200, 'No data found', [], 200);

        $stmt = $pdo->prepare("SELECT id, city_name FROM cities WHERE is_active=1 AND state_id=? ORDER BY city_name");
        $stmt->execute([$stateId]);
        $rows = array_map(
            fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['city_name']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
        $msg = count($rows) > 0 ? 'Data fetched' : 'No data found';
        apiJson(200, $msg, $rows, 200);
    }

    apiJson(400, 'Unknown action', [], 400);
} catch (Throwable $e) {
    apiJson(500, 'Request failed', new stdClass(), 500);
}
