<?php
/**
 * Dowera API v1 — Update Follow-up
 * Method: POST
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around followups.php?action=update
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'update';
require __DIR__ . '/followups.php';
