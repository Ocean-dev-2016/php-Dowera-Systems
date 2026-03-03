<?php
/**
 * Dowera API v1 — Delete Visit
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around visits.php?action=delete
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'delete';
require __DIR__ . '/visits.php';
