<?php
/**
 * Dowera API v1 — Update Customer
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around customers.php?action=update
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'update';
require __DIR__ . '/customers.php';

