<?php
require_once __DIR__ . '/api/v1/_bootstrap.php';

// Mock a user with some permissions
$mockUser = [
    'role_slug' => 'test_role',
    'role_id' => 1
];

// Mock the database results
// Let's say the user ONLY has view and add permissions for 'inquiries'
// and only 'view' for 'dashboard'

class MockPDOStatement {
    public function execute($params) {}
    public function fetchAll($mode) {
        return [
            ['module' => 'inquiries', 'permission_key' => 'view'],
            ['module' => 'inquiries', 'permission_key' => 'add'],
            ['module' => 'dashboard', 'permission_key' => 'view']
        ];
    }
}

class MockPDO {
    public function prepare($sql) {
        return new MockPDOStatement();
    }
    public function query($sql) {
        return new MockPDOStatement();
    }
}

$mockPdo = new MockPDO();

$permissions = apiUserPermissions($mockPdo, $mockUser);

echo json_encode($permissions, JSON_PRETTY_PRINT);
