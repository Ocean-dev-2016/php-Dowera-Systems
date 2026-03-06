<?php
/**
 * Dowera API v1 — Add Current Location (Flutter Optimized)
 * 
 * Specifically requested for Live Location Status and Heartbeat.
 * URL: POST /api/v1/add-current-location.php
 * Accepts: tracking_latitude, tracking_longitude, tracking_address, platform
 */

require_once __DIR__ . '/_bootstrap.php';

// Allow POST requests
apiRequireMethod('POST');

// Validate Authentication
$user = validateApiToken($pdo);

// Get Request Data
$data = apiRequestData();
$lat      = (float)($data['tracking_latitude']  ?? $data['latitude']  ?? 0);
$lng      = (float)($data['tracking_longitude'] ?? $data['longitude'] ?? 0);
$address  = trim($data['tracking_address']  ?? $data['address']  ?? '');
$platform = trim($data['platform']          ?? 'android');

// 1. Process Location (Uses common heartbeat logic with 50m threshold)
apiAutoTrackLocation($pdo, $user);

// 2. Fetch Current Status for "Status changes" (Pagarbook style)
// Check if user is punched in for today
$stmtAtt = $pdo->prepare("SELECT id, check_in_time FROM attendance WHERE user_id = ? AND attendance_in_date = CURRENT_DATE AND attendance_out_date IS NULL LIMIT 1");
$stmtAtt->execute([$user['id']]);
$attendance = $stmtAtt->fetch();
$isPunchedIn = $attendance ? true : false;

// Check if user is currently on an active visit
$stmtVisit = $pdo->prepare("SELECT id, inquiry_id FROM visits WHERE created_by = ? AND visit_stop_date IS NULL LIMIT 1");
$stmtVisit->execute([$user['id']]);
$activeVisit = $stmtVisit->fetch();
$isOnVisit = $activeVisit ? true : false;

// 3. Prepare Simplified Response (Extra parameters hidden for now)
/*
$extraData = [
    'status'          => 200,
    'message'         => 'Location and status updated successfully',
    'tracking_status' => 'Active',
    'timestamp'       => date('Y-m-d H:i:s'),
    'user_info' => [
        'id'   => $user['id'],
        'name' => $user['name']
    ],
    'duty_status' => [
        'is_punched_in'  => $isPunchedIn,
        'is_on_visit'    => $isOnVisit,
        'punch_in_time'  => $attendance ? $attendance['check_in_time'] : null,
        'active_visit_id'=> $activeVisit ? (int)$activeVisit['id'] : null
    ],
    'received_location' => [
        'lat'     => $lat,
        'lng'     => $lng,
        'address' => $address,
        'platform'=> $platform
    ],
    'message_detail' => 'Heartbeat received. Live location and duty status are synchronized.'
];
*/

// Return EXACTLY status and message only (as requested)
header('Content-Type: application/json');
echo json_encode([
    'status'  => 200,
    'message' => 'Location and status updated successfully'
]);
exit;
?>
