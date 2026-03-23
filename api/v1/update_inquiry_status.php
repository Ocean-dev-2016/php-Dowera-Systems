<?php
/**
 * Dowera API v1 — Update Inquiry Status (Wrapper)
 * Method: POST
 * Usage: POST JSON or form-data with id, status, reasonForLostStatus
 */
require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');
$_POST['action'] = 'update_status';
require_once __DIR__ . '/inquiries.php';
