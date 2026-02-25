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
apiRequireMethod('GET', 'POST');

$requestData = array_merge($_GET, apiRequestData());
$action = (string)($requestData['action'] ?? '');

try {
    if ($action === 'countries') {
        $stmt = $pdo->query("SELECT id, country_name FROM countries WHERE is_active=1 ORDER BY country_name");
        $rows = array_map(
            fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['country_name']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
        $msg = count($rows) > 0 ? 'Data fetched' : 'No data found';
        apiJson(200, $msg, $rows, 200);
    }

    if ($action === 'states') {
        $countryId = (int)($requestData['country_id'] ?? 0);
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
        $stateId = (int)($requestData['state_id'] ?? 0);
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

    if ($action === 'full_list') {
        // Fetch all countries
        $countries = $pdo->query("SELECT id, country_name FROM countries WHERE is_active=1 ORDER BY country_name")->fetchAll(PDO::FETCH_ASSOC);
        
        $result = [];
        foreach ($countries as $c) {
            $countryId = (int)$c['id'];
            // Fetch states for this country
            $stmtS = $pdo->prepare("SELECT id, state_name FROM states WHERE is_active=1 AND country_id=? ORDER BY state_name");
            $stmtS->execute([$countryId]);
            $states = $stmtS->fetchAll(PDO::FETCH_ASSOC);
            
            $statesList = [];
            foreach ($states as $s) {
                $stateId = (int)$s['id'];
                // Fetch cities for this state
                $stmtCi = $pdo->prepare("SELECT id, city_name FROM cities WHERE is_active=1 AND state_id=? ORDER BY city_name");
                $stmtCi->execute([$stateId]);
                $cities = $stmtCi->fetchAll(PDO::FETCH_ASSOC);
                
                $statesList[] = [
                    'id' => $stateId,
                    'name' => (string)$s['state_name'],
                    'cities' => array_map(fn($ci) => ['id' => (int)$ci['id'], 'name' => (string)$ci['city_name']], $cities)
                ];
            }
            
            $result[] = [
                'id' => $countryId,
                'name' => (string)$c['country_name'],
                'states' => $statesList
            ];
        }
        apiJson(200, 'Full hierarchy fetched', $result, 200);
    }

    apiJson(400, 'Unknown action', [], 400);
} catch (Throwable $e) {
    apiJson(500, 'Request failed: ' . $e->getMessage(), new stdClass(), 500);
}
