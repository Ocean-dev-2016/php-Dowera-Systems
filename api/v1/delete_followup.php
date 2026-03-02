<?php
/**
 * Dowera API v1 — Delete Follow-up
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around followups.php?action=delete
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'delete';
require __DIR__ . '/followups.php';
