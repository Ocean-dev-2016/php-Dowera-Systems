<?php
/**
 * Dowera API v1 — Add Customer
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around customers.php?action=create
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'create';
require __DIR__ . '/customers.php';

