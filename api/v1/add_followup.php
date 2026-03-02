<?php
/**
 * Dowera API v1 — Add Follow-up
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around followups.php?action=create
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'create';
require __DIR__ . '/followups.php';
