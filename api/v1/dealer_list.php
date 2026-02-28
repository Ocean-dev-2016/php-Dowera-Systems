<?php
/**
 * Dowera API v1 — Dealer List
 * Method: GET
 * Requires: Authorization: Bearer <token>
 *
 * Wrapper around dealers.php?action=list
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$_GET['action'] = 'list';
require __DIR__ . '/dealers.php';

