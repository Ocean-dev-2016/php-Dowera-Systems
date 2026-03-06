<?php
define('BASEPATH', true);
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$userId = $_SESSION['user_id'];
$lat = (float)($_POST['latitude'] ?? 0);
$lng = (float)($_POST['longitude'] ?? 0);
$accuracy = (float)($_POST['accuracy'] ?? 0);

if ($lat == 0 || $lng == 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid location']);
    exit;
}

// 50m Distance Threshold Check
function getDistance($lat1, $lon1, $lat2, $lon2) {
    if (($lat1 == $lat2) && ($lon1 == $lon2)) return 0;
    $theta = $lon1 - $lon2;
    $dist = sin(deg2rad($lat1)) * sin(deg2rad($lat2)) +  cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos(deg2rad($theta));
    $dist = acos($dist);
    $dist = rad2deg($dist);
    $miles = $dist * 60 * 1.1515;
    return $miles * 1609.344;
}

$stmt = $pdo->prepare("SELECT latitude, longitude FROM user_locations WHERE user_id = ? ORDER BY created_at DESC LIMIT 1");
$stmt->execute([$userId]);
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
    $ins->execute([$userId, $lat, $lng, $accuracy]);
    echo json_encode(['success' => true, 'message' => 'Location updated', 'distance' => isset($distance) ? round($distance, 2) : 0]);
} else {
    echo json_encode(['success' => true, 'message' => 'Threshold not reached', 'distance' => round($distance, 2)]);
}
?>
