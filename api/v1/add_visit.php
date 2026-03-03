<?php
/**
 * Dowera API v1 — Add Visit
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around visits.php?action=create
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'create';
require __DIR__ . '/visits.php';
