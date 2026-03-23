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

// Set default for 'active' to '1' if not already specified
$_GET['active'] = $_GET['active'] ?? '1';

$_GET['action'] = 'list';
require __DIR__ . '/inquiry_statuses.php';
