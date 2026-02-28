<?php
/**
 * Dowera API v1 — Profile List
 * Method: GET
 * Requires: Authorization: Bearer <token>
 * 
 * Wrapper around profile.php?action=list
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

$_GET['action'] = 'list';
require __DIR__ . '/profile.php';
