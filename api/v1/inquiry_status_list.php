<?php
/**
 * Dowera API v1 — Inquiry Status List
 * Method: GET
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around inquiry_statuses.php?action=list
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$_GET['action'] = 'list';
require __DIR__ . '/inquiry_statuses.php';
