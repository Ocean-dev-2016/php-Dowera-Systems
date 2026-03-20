<?php
/**
 * Dowera API v1 — Site Type List
 * Method: GET
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around site_types.php?action=list
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$_GET['action'] = 'list';
require __DIR__ . '/site_types.php';
