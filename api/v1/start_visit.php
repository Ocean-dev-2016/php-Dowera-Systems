<?php
/**
 * Dowera API v1 — Start Visit
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around visits.php?action=start
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'start';
require __DIR__ . '/visits.php';
