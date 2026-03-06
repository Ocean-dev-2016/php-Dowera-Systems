<?php
/**
 * Dowera API v1 — Live Tracking
 * 
 * Accepts both Flutter app fields:
 *   tracking_latitude, tracking_longitude, tracking_address, platform
 * And web/fallback fields:
 *   latitude, longitude, accuracy, address
 *
 * Stores location only if moved >= 50m from last recorded point.
 * URL: POST /api/v1/tracking.php
 * Auth: Bearer token required
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$user = validateApiToken($pdo);
// Do NOT block tracking even if attendance check fails — 
// tracking must always work during the day
// apiRequireAttendance($pdo, $user, 'tracking');

$data = apiRequestData();

// --- Accept both Flutter field names AND fallback web fields ---
$lat      = (float)($data['tracking_latitude']  ?? $data['latitude']  ?? 0);
$lng      = (float)($data['tracking_longitude'] ?? $data['longitude'] ?? 0);
$address  = trim($data['tracking_address']  ?? $data['address']  ?? '');
$accuracy = (float)($data['accuracy']       ?? 0);
$platform = trim($data['platform']          ?? 'web');

// --- Validate coordinates ---
if ($lat == 0 || $lng == 0) {
    apiJson(400, 'Invalid latitude or longitude. Both must be non-zero.', [
        'received' => ['lat' => $lat, 'lng' => $lng]
    ]);
}

// --- Haversine distance formula (returns meters) ---
function haversineDistance(float $lat1, float $lon1, float $lat2, float $lon2): float {
    if ($lat1 == $lat2 && $lon1 == $lon2) return 0.0;
    $theta = $lon1 - $lon2;
    $dist  = sin(deg2rad($lat1)) * sin(deg2rad($lat2))
           + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos(deg2rad($theta));
    $dist  = acos(min(1.0, max(-1.0, $dist)));
    return rad2deg($dist) * 60 * 1.1515 * 1609.344; // miles → meters
}

// --- Check distance from last recorded point ---
$stmt = $pdo->prepare("
    SELECT latitude, longitude, created_at 
    FROM user_locations 
    WHERE user_id = ? 
    ORDER BY created_at DESC 
    LIMIT 1
");
$stmt->execute([$user['id']]);
$lastLoc = $stmt->fetch();

$distance   = 0;
$shouldSave = true;

if ($lastLoc) {
    $distance = haversineDistance(
        $lat, $lng,
        (float)$lastLoc['latitude'],
        (float)$lastLoc['longitude']
    );
    if ($distance < 50) {
        $shouldSave = false;
    }
}

// --- Save if moved enough ---
if ($shouldSave) {
    // Ensure address column exists (safe ALTER IGNORE if already exists)
    try {
        $pdo->exec("ALTER TABLE user_locations ADD COLUMN address VARCHAR(500) NULL AFTER accuracy");
    } catch (\Exception $e) { /* Column already exists — ignore */ }
    try {
        $pdo->exec("ALTER TABLE user_locations ADD COLUMN platform VARCHAR(20) NULL DEFAULT 'web' AFTER address");
    } catch (\Exception $e) { /* Column already exists — ignore */ }

    $ins = $pdo->prepare("
        INSERT INTO user_locations (user_id, latitude, longitude, accuracy, address, platform)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([$user['id'], $lat, $lng, $accuracy, $address ?: null, $platform]);

    apiJson(201, 'Location saved successfully', [
        'id'        => (int)$pdo->lastInsertId(),
        'user_id'   => $user['id'],
        'latitude'  => $lat,
        'longitude' => $lng,
        'address'   => $address,
        'platform'  => $platform,
        'distance_moved' => round($distance, 2),
        'saved'     => true
    ]);
} else {
    apiJson(200, 'Location unchanged — threshold not reached', [
        'latitude'  => $lat,
        'longitude' => $lng,
        'distance_moved'  => round($distance, 2),
        'threshold' => 50,
        'saved'     => false
    ]);
}
?>
