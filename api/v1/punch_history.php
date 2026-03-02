<?php
/**
 * Dowera API v1 — Attendance Status
 * Method: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around attendance.php?action=punch-history
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$_GET['action'] = 'punch-history';
require __DIR__ . '/attendance.php';
