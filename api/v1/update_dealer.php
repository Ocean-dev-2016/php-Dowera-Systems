<?php
/**
 * Dowera API v1 — Update Dealer
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around dealers.php?action=update
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'update';
require __DIR__ . '/dealers.php';

