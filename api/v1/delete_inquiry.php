<?php
/**
 * Dowera API v1 — Delete Inquiry (Wrapper)
 * Method: POST
 * Usage: POST JSON or form-data with id
 */
require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');
$_POST['action'] = 'delete';
require_once __DIR__ . '/inquiries.php';
