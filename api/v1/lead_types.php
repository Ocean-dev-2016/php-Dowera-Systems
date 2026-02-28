<?php
/**
 * Dowera API v1 — Lead Types
 * Method: GET
 * Requires: Authorization: Bearer <token>
 * 
 * Returns a hardcoded list of lead types used in inquiries.
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('POST');

// Authenticate Token
$user = validateApiToken($pdo);

// Lead types as seen in inquiries.php
$types = [
    ['id' => 'Dealer', 'name' => 'Dealer'],
    ['id' => 'Architect', 'name' => 'Architect'],
    ['id' => 'Customer', 'name' => 'Customer'],
    ['id' => 'Other', 'name' => 'Other']
];

apiJson(200, 'Lead types retrieved', $types);
