<?php
/**
 * Dowera API v1 â€” Template
 *
 * Copy this file to create new endpoints and update:
 * - docblock title
 * - allowed methods
 * - auth requirement (token or public)
 * - response payload inside apiJson()
 */

require_once __DIR__ . '/_bootstrap.php';

// Example: allow GET only
apiRequireMethod('GET');

// Example: require token
// $user = validateApiToken($pdo);

// Your logic here...
apiJson(200, 'OK', new stdClass(), 200);

