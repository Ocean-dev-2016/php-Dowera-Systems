<?php
/**
 * Dowera API v1 — Follow-up Types
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=list (default)
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);

// Require attendance check
apiRequireAttendance($pdo, $user, 'followups');

apiRequirePermission($pdo, $user, 'followups', 'view');

function followupTypesInput(): array {
    return apiRequestData();
}

$input = followupTypesInput();
$action = (string)($input['action'] ?? ($_GET['action'] ?? 'list'));

try {
    if ($action === 'list') {
        $types = [
            ['id' => 'Call', 'name' => 'Call'],
            ['id' => 'Meeting', 'name' => 'Meeting'],
            ['id' => 'Email', 'name' => 'Email'],
            ['id' => 'WhatsApp', 'name' => 'WhatsApp'],
            ['id' => 'Site Visit', 'name' => 'Site Visit'],
            ['id' => 'Other', 'name' => 'Other']
        ];

        apiJson(200, 'Data fetched', [
            'items' => $types
        ], 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
