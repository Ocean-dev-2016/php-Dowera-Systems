<?php
/**
 * Dowera API v1 — Leave Delete
 * Endpoint: api/v1/leave/delete
 * Methods: POST, DELETE
 * Requires: Authorization: Bearer <token>
 */

require_once __DIR__ . '/_leave_common.php';
apiRequireMethod('POST', 'DELETE');

$user = validateApiToken($pdo);
ensureLeavesSchema($pdo);
apiRequireAttendance($pdo, $user, 'leaves');

$flags = leaveApiRoleFlags($pdo, $user);
$userId = $flags['user_id'];

$in = apiRequestData();
$id = (int)($in['id'] ?? $_GET['id'] ?? 0);
if ($id <= 0) {
    apiJson(400, 'Invalid leave id.', new stdClass(), 400);
}

$st = $pdo->prepare("SELECT id, user_id, status FROM leaves WHERE id = ? LIMIT 1");
$st->execute([$id]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    apiJson(404, 'Leave record not found.', new stdClass(), 404);
}

$isOwnPending = ((int)$row['user_id'] === $userId && (string)$row['status'] === 'Pending');
if (!$flags['can_delete'] && !$isOwnPending) {
    apiJson(403, 'You do not have permission to delete this leave.', new stdClass(), 403);
}

$pdo->prepare("DELETE FROM leaves WHERE id = ?")->execute([$id]);

apiJson(200, 'Leave deleted successfully.', ['id' => $id], 200);

