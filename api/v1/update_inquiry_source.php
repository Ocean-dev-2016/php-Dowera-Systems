<?php
/**
 * Dowera API v1 — Update Inquiry Source
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around inquiry_sources.php?action=update
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'update';
require __DIR__ . '/inquiry_sources.php';
