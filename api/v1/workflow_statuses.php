<?php
/**
 * Dowera API v1 — Workflow Statuses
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

function workflowStatusesInput(): array {
    return apiRequestData();
}

$input = workflowStatusesInput();
$action = (string)($input['action'] ?? ($_GET['action'] ?? 'list'));

try {
    if ($action === 'list') {
        $statuses = [
            ['id' => 'Scheduled', 'name' => 'Scheduled'],
            ['id' => 'Completed', 'name' => 'Completed'],
            ['id' => 'Cancelled', 'name' => 'Cancelled'],
            ['id' => 'Rescheduled', 'name' => 'Rescheduled']
        ];

        apiJson(200, 'Data fetched', [
            'items' => $statuses
        ], 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
