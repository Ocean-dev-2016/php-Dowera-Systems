<?php
/**
 * Dowera API v1 — Add Architect
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around architects.php?action=create
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'create';
require __DIR__ . '/architects.php';

