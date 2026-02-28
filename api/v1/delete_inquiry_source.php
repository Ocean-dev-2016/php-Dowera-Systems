<?php
/**
 * Dowera API v1 — Delete Inquiry Source
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around inquiry_sources.php?action=delete
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'delete';
require __DIR__ . '/inquiry_sources.php';
