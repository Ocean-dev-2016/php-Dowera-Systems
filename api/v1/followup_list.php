<?php
/**
 * Dowera API v1 — Follow-up List
 * Method: GET
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around followups.php?action=list
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$_GET['action'] = 'list';
require __DIR__ . '/followups.php';
