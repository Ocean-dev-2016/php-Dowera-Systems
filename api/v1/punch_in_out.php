<?php
/**
 * Dowera API v1 — Punch In/Out
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around attendance.php?action=punch-in-out
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'punch-in-out';
require __DIR__ . '/attendance.php';
