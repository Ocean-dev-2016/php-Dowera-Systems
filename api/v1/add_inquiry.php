<?php
/**
 * Dowera API v1 — Add Inquiry (Wrapper)
 * Method: POST
 * Usage: POST JSON or form-data
 */
require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');
$_POST['action'] = 'create';
require_once __DIR__ . '/inquiries.php';
