<?php
/**
 * Dowera API v1 — Update Inquiry (Wrapper)
 * Method: POST
 * Usage: POST JSON or form-data with id
 */
require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');
$_POST['action'] = 'update';
require_once __DIR__ . '/inquiries.php';
