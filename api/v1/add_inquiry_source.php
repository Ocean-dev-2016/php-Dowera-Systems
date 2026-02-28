<?php
/**
 * Dowera API v1 — Add Inquiry Source
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around inquiry_sources.php?action=create
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'create';
require __DIR__ . '/inquiry_sources.php';
