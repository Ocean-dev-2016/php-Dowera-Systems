<?php
/**
 * Dowera API v1 — Inquiry List (Wrapper)
 * Method: GET, POST
 * Usage: ?q=&status=&type=&page=1&per_page=20
 */
require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');
$_GET['action'] = 'list';
require_once __DIR__ . '/inquiries.php';
