<?php
/**
 * Dowera API v1 — Delete Architect
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around architects.php?action=delete
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'delete';
require __DIR__ . '/architects.php';

