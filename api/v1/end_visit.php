<?php
/**
 * Dowera API v1 — End Visit
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around visits.php?action=end
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'end';
require __DIR__ . '/visits.php';
