<?php
/**
 * Dowera API v1 — Live Tracking
 * Receives location updates and stores them if distance threshold exceeded.
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$user = validateApiToken($pdo);
apiRequireAttendance($pdo, $user, 'tracking');

$data = apiRequestData();
$lat = (float)($data['latitude'] ?? 0);
$lng = (float)($data['longitude'] ?? 0);
$accuracy = (float)($data['accuracy'] ?? 0);

if ($lat == 0 || $lng == 0) {
    apiJson(400, 'Invalid latitude or longitude');
}

// 50m Distance Threshold Check (Haversine formula)
function getDistance($lat1, $lon1, $lat2, $lon2) {
    if (($lat1 == $lat2) && ($lon1 == $lon2)) return 0;
    $theta = $lon1 - $lon2;
    $dist = sin(deg2rad($lat1)) * sin(deg2rad($lat2)) +  cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos(deg2rad($theta));
    $dist = acos($dist);
    $dist = rad2deg($dist);
    $miles = $dist * 60 * 1.1515;
    return $miles * 1609.344; // to meters
}

// Get last recorded location
$stmt = $pdo->prepare("SELECT latitude, longitude FROM user_locations WHERE user_id = ? ORDER BY created_at DESC LIMIT 1");
$stmt->execute([$user['id']]);
$lastLoc = $stmt->fetch();

$shouldSave = true;
if ($lastLoc) {
    $distance = getDistance($lat, $lng, (float)$lastLoc['latitude'], (float)$lastLoc['longitude']);
    if ($distance < 50) {
        $shouldSave = false;
    }
}

if ($shouldSave) {
    $ins = $pdo->prepare("INSERT INTO user_locations (user_id, latitude, longitude, accuracy) VALUES (?, ?, ?, ?)");
    $ins->execute([$user['id'], $lat, $lng, $accuracy]);
    
    apiJson(201, 'Location updated', [
        'id' => $pdo->lastInsertId(),
        'latitude' => $lat,
        'longitude' => $lng,
        'distance' => isset($distance) ? round($distance, 2) : 0
    ]);
} else {
    apiJson(200, 'Location unchanged (threshold not reached)', [
        'distance' => round($distance, 2)
    ]);
}
?>
