<?php
/**
 * Dowera API v1 — Customers (Master)
 * Methods: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=list (default) : ?q=&page=1&per_page=20&active=1
 * - action=get&id=123
 *
 * POST actions (JSON or form-data):
 * - action=create
 * - action=update&id=123
 * - action=delete&id=123
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);

// Require attendance check before accessing any module
apiRequireAttendance($pdo, $user, 'customers');

apiRequirePermission($pdo, $user, 'customers', 'view');

function customersInput(): array {
    return apiRequestData();
}

function customersHasReferenceName(PDO $pdo): bool {
    static $has = null;
    if ($has !== null) return $has;
    try {
        $pdo->query("SELECT reference_name FROM customers LIMIT 1");
        $has = true;
    } catch (Throwable $e) {
        $has = false;
    }
    return $has;
}

function customersResolveLocation(PDO $pdo, int $countryId, int $stateId, int $cityId): array {
    $countryName = '';
    $stateName = '';
    $cityName = '';

    if ($countryId > 0) {
        $st = $pdo->prepare("SELECT country_name FROM countries WHERE id=?");
        $st->execute([$countryId]);
        $countryName = (string)($st->fetchColumn() ?: '');
    }
    if ($stateId > 0) {
        $st = $pdo->prepare("SELECT state_name FROM states WHERE id=?");
        $st->execute([$stateId]);
        $stateName = (string)($st->fetchColumn() ?: '');
    }
    if ($cityId > 0) {
        $st = $pdo->prepare("SELECT city_name FROM cities WHERE id=?");
        $st->execute([$cityId]);
        $cityName = (string)($st->fetchColumn() ?: '');
    }

    return [$countryName, $stateName, $cityName];
}

function customersRow(array $r, bool $hasReferenceName): array {
    $countryId = (int)($r['country_id'] ?? 0);
    $stateId = (int)($r['state_id'] ?? 0);
    $cityId = (int)($r['city_id'] ?? 0);
    $assignedTo = (int)($r['assigned_to'] ?? 0);

    return [
        'id' => (int)($r['id'] ?? 0),
        'customer_code' => (string)($r['customer_code'] ?? ''),
        'customer_name' => (string)($r['customer_name'] ?? ''),
        'reference_name' => $hasReferenceName ? (string)($r['reference_name'] ?? '') : '',
        'contact_person' => (string)($r['contact_person'] ?? ''),
        'phone' => (string)($r['phone'] ?? ''),
        'alternate_phone' => (string)($r['alternate_phone'] ?? ''),
        'email' => (string)($r['email'] ?? ''),
        'address' => (string)($r['address'] ?? ''),
        'country' => (string)($r['country'] ?? ''),
        'country_id' => $countryId > 0 ? $countryId : '',
        'state_id' => $stateId > 0 ? $stateId : '',
        'city_id' => $cityId > 0 ? $cityId : '',
        'state' => (string)($r['state'] ?? ''),
        'city' => (string)($r['city'] ?? ''),
        'pincode' => (string)($r['pincode'] ?? ''),
        'gst_no' => (string)($r['gst_no'] ?? ''),
        'assigned_to' => $assignedTo > 0 ? $assignedTo : null,
        'assigned_to_name' => (string)($r['assigned_to_name'] ?? ''),
        'remarks' => (string)($r['remarks'] ?? ''),
        'is_active' => (int)($r['is_active'] ?? 0) === 1,
        'created_by' => (int)($r['created_by'] ?? 0),
        'created_at' => (string)($r['created_at'] ?? ''),
    ];
}

$action = (string)((customersInput()['action'] ?? null) ?? ($_GET['action'] ?? 'list'));
$roleSlug = (string)($user['role_slug'] ?? '');
$userId = (int)($user['id'] ?? 0);
$hasReferenceName = customersHasReferenceName($pdo);

try {
    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        //$sql = "SELECT * FROM customers WHERE id=?";
        $sql = "SELECT c.*, u.name as assigned_to_name
                FROM customers c
                LEFT JOIN users u ON c.assigned_to = u.id
                WHERE c.id=?";
        $params = [$id];
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'customers', 'view_all')) {
            // No restriction
        } else {
            $sql .= " AND (c.assigned_to = ? OR c.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) apiJson(404, 'Customer not found', new stdClass(), 404);

        apiJson(200, 'OK', customersRow($row, $hasReferenceName), 200);
    }

    if ($action === 'list') {
        $in = customersInput();
        $search = trim((string)($in['search'] ?? $_GET['search'] ?? ''));
        $status = (string)($in['status'] ?? $_GET['status'] ?? '');
        $page = max(1, (int)($in['page'] ?? $_GET['page'] ?? 1));
        $perPage = (int)($in['per_page'] ?? $_GET['per_page'] ?? 20);
        $reqUserId = (int)($in['user_id'] ?? $in['id'] ?? $_GET['user_id'] ?? $_GET['id'] ?? 0);
        $fromDate = trim((string)($in['from_date'] ?? $_GET['from_date'] ?? ''));
        $toDate = trim((string)($in['to_date'] ?? $_GET['to_date'] ?? ''));

        if ($perPage < 1) $perPage = 20;
        if ($perPage > 50) $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'customers', 'view_all')) {
            if ($reqUserId > 0) {
                $where[] = "c.assigned_to = ?";
                $params[] = $reqUserId;
            }
        } else {
            $where[] = "(c.assigned_to = ? OR c.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }
        if ($search !== '') {
            $where[] = "(c.customer_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ? OR c.contact_person LIKE ? OR c.email LIKE ? OR c.gst_no LIKE ?)";
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        if ($status === '1' || $status === '0') {
            $where[] = "c.is_active = ?";
            $params[] = (int)$status;
        }
        if ($fromDate !== '') {
            $where[] = "DATE(c.created_at) >= ?";
            $params[] = $fromDate;
        }
        if ($toDate !== '') {
            $where[] = "DATE(c.created_at) <= ?";
            $params[] = $toDate;
        }

        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $countSt = $pdo->prepare("SELECT COUNT(*) FROM customers c $whereSql");
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

       // $listSt = $pdo->prepare("SELECT * FROM customers $whereSql ORDER BY id DESC LIMIT $perPage OFFSET $offset");
       $listSt = $pdo->prepare("
            SELECT c.*, u.name AS assigned_to_name
            FROM customers c
            LEFT JOIN users u ON u.id = c.assigned_to
            $whereSql
            ORDER BY c.id DESC
            LIMIT $perPage OFFSET $offset
        ");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map(fn($r) => customersRow($r, $hasReferenceName), $rows);

        $msg = count($items) > 0 ? 'Data fetched' : 'No data found';
        apiJson(200, $msg, [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => ceil($total / $perPage),
            ],
        ], 200);
    }

    apiRequireMethod('POST');

    if ($action === 'create') {
        apiRequirePermission($pdo, $user, 'customers', 'add');

        $in = customersInput();
        $customerName = sanitize((string)($in['customer_name'] ?? ''));
        if ($customerName === '') apiJson(400, 'Customer name is required', new stdClass(), 400);

        $customerCodeRaw = trim((string)($in['customer_code'] ?? ''));
        $countryId = (int)($in['country_id'] ?? 0);
        $stateId = (int)($in['state_id'] ?? 0);
        $cityId = (int)($in['city_id'] ?? 0);
        [$countryName, $stateName, $cityName] = customersResolveLocation($pdo, $countryId, $stateId, $cityId);

        if ($hasReferenceName) {
            $stmt = $pdo->prepare("
                INSERT INTO customers
                    (customer_code, customer_name, reference_name, contact_person, phone, alternate_phone, email, address,
                     country, country_id, state_id, city_id, city, state, pincode,
                     gst_no, assigned_to, remarks, is_active, created_by)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            try {
                $stmt->execute([
                    $customerCodeRaw === '' ? null : sanitize($customerCodeRaw),
                    $customerName,
                    sanitize((string)($in['reference_name'] ?? '')),
                    sanitize((string)($in['contact_person'] ?? '')),
                    sanitize((string)($in['phone'] ?? '')),
                    sanitize((string)($in['alternate_phone'] ?? '')),
                    sanitize((string)($in['email'] ?? '')),
                    sanitize((string)($in['address'] ?? '')),
                    sanitize($countryName),
                    $countryId > 0 ? $countryId : null,
                    $stateId > 0 ? $stateId : null,
                    $cityId > 0 ? $cityId : null,
                    sanitize($cityName ?: (string)($in['city'] ?? '')),
                    sanitize($stateName ?: (string)($in['state'] ?? '')),
                    sanitize((string)($in['pincode'] ?? '')),
                    sanitize((string)($in['gst_no'] ?? '')),
                    ($in['assigned_to'] ?? '') !== '' ? (int)$in['assigned_to'] : null,
                    sanitize((string)($in['remarks'] ?? '')),
                    (int)($in['is_active'] ?? 1) ? 1 : 0,
                    $userId,
                ]);
            } catch (PDOException $e) {
                if (dbIsDuplicateKey($e) && str_contains($e->getMessage(), 'customer_code')) {
                    apiJson(400, 'Customer code already exists', new stdClass(), 400);
                }
                throw $e;
            }
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO customers
                    (customer_code, customer_name, contact_person, phone, alternate_phone, email, address,
                     country, country_id, state_id, city_id, city, state, pincode,
                     gst_no, assigned_to, remarks, is_active, created_by)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            try {
                $stmt->execute([
                    $customerCodeRaw === '' ? null : sanitize($customerCodeRaw),
                    $customerName,
                    sanitize((string)($in['contact_person'] ?? '')),
                    sanitize((string)($in['phone'] ?? '')),
                    sanitize((string)($in['alternate_phone'] ?? '')),
                    sanitize((string)($in['email'] ?? '')),
                    sanitize((string)($in['address'] ?? '')),
                    sanitize($countryName),
                    $countryId > 0 ? $countryId : null,
                    $stateId > 0 ? $stateId : null,
                    $cityId > 0 ? $cityId : null,
                    sanitize($cityName ?: (string)($in['city'] ?? '')),
                    sanitize($stateName ?: (string)($in['state'] ?? '')),
                    sanitize((string)($in['pincode'] ?? '')),
                    sanitize((string)($in['gst_no'] ?? '')),
                    ($in['assigned_to'] ?? '') !== '' ? (int)$in['assigned_to'] : null,
                    sanitize((string)($in['remarks'] ?? '')),
                    (int)($in['is_active'] ?? 1) ? 1 : 0,
                    $userId,
                ]);
            } catch (PDOException $e) {
                if (dbIsDuplicateKey($e) && str_contains($e->getMessage(), 'customer_code')) {
                    apiJson(400, 'Customer code already exists', new stdClass(), 400);
                }
                throw $e;
            }
        }

        $newId = (int)$pdo->lastInsertId();
        if (!empty($in['converted_from_inq_id'])) {
            $inqId = (int)$in['converted_from_inq_id'];
            if ($inqId > 0) {
                $up = $pdo->prepare("UPDATE inquiries SET lead_type='Customer', customer_id=? WHERE id=?");
                $up->execute([$newId, $inqId]);
            }
        }

        apiJson(200, 'Customer created', ['id' => $newId], 200);
    }

    if ($action === 'update') {
        apiRequirePermission($pdo, $user, 'customers', 'edit');

        $in = customersInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);
        $set = [];
        $params = [];

        if (array_key_exists('customer_code', $in)) {
            $customerCodeRaw = trim((string)$in['customer_code']);
            $set[] = "customer_code=?";
            $params[] = $customerCodeRaw === '' ? null : sanitize($customerCodeRaw);
        }
        if (array_key_exists('customer_name', $in)) {
            $customerName = sanitize((string)$in['customer_name']);
            if ($customerName === '') apiJson(400, 'Customer name is required', new stdClass(), 400);
            $set[] = "customer_name=?";
            $params[] = $customerName;
        }
        if ($hasReferenceName && array_key_exists('reference_name', $in)) {
            $set[] = "reference_name=?";
            $params[] = sanitize((string)$in['reference_name']);
        }
        if (array_key_exists('contact_person', $in)) {
            $set[] = "contact_person=?";
            $params[] = sanitize((string)$in['contact_person']);
        }
        if (array_key_exists('phone', $in)) {
            $set[] = "phone=?";
            $params[] = sanitize((string)$in['phone']);
        }
        if (array_key_exists('alternate_phone', $in)) {
            $set[] = "alternate_phone=?";
            $params[] = sanitize((string)$in['alternate_phone']);
        }
        if (array_key_exists('email', $in)) {
            $set[] = "email=?";
            $params[] = sanitize((string)$in['email']);
        }
        if (array_key_exists('address', $in)) {
            $set[] = "address=?";
            $params[] = sanitize((string)$in['address']);
        }
        if (array_key_exists('pincode', $in)) {
            $set[] = "pincode=?";
            $params[] = sanitize((string)$in['pincode']);
        }
        if (array_key_exists('gst_no', $in)) {
            $set[] = "gst_no=?";
            $params[] = sanitize((string)$in['gst_no']);
        }
        if (array_key_exists('remarks', $in)) {
            $set[] = "remarks=?";
            $params[] = sanitize((string)$in['remarks']);
        }
        if (array_key_exists('assigned_to', $in)) {
            $set[] = "assigned_to=?";
            $v = $in['assigned_to'];
            $params[] = ($v === '' || $v === null) ? null : (int)$v;
        }
        if (array_key_exists('is_active', $in)) {
            $set[] = "is_active=?";
            $params[] = (int)$in['is_active'] ? 1 : 0;
        }

        // Locations: update only fields provided (avoid clearing other fields).
        if (array_key_exists('country_id', $in)) {
            $countryId = (int)$in['country_id'];
            $countryName = '';
            if ($countryId > 0) {
                $st = $pdo->prepare("SELECT country_name FROM countries WHERE id=?");
                $st->execute([$countryId]);
                $countryName = (string)($st->fetchColumn() ?: '');
            }
            $set[] = "country_id=?";
            $params[] = $countryId > 0 ? $countryId : null;
            $set[] = "country=?";
            $params[] = sanitize($countryName);
        } elseif (array_key_exists('country', $in)) {
            $set[] = "country=?";
            $params[] = sanitize((string)$in['country']);
        }

        if (array_key_exists('state_id', $in)) {
            $stateId = (int)$in['state_id'];
            $stateName = '';
            if ($stateId > 0) {
                $st = $pdo->prepare("SELECT state_name FROM states WHERE id=?");
                $st->execute([$stateId]);
                $stateName = (string)($st->fetchColumn() ?: '');
            }
            $set[] = "state_id=?";
            $params[] = $stateId > 0 ? $stateId : null;
            $set[] = "state=?";
            $params[] = sanitize($stateName);
        } elseif (array_key_exists('state', $in)) {
            $set[] = "state=?";
            $params[] = sanitize((string)$in['state']);
        }

        if (array_key_exists('city_id', $in)) {
            $cityId = (int)$in['city_id'];
            $cityName = '';
            if ($cityId > 0) {
                $st = $pdo->prepare("SELECT city_name FROM cities WHERE id=?");
                $st->execute([$cityId]);
                $cityName = (string)($st->fetchColumn() ?: '');
            }
            $set[] = "city_id=?";
            $params[] = $cityId > 0 ? $cityId : null;
            $set[] = "city=?";
            $params[] = sanitize($cityName);
        } elseif (array_key_exists('city', $in)) {
            $set[] = "city=?";
            $params[] = sanitize((string)$in['city']);
        }

        if (count($set) < 1) {
            apiJson(400, 'No fields to update', new stdClass(), 400);
        }

        // Check if the record exists first to distinguish between "not found" and "no changes"
        $checkSql = "SELECT id FROM customers WHERE id=?";
        $checkParams = [$id];
        if ($roleSlug !== 'super_admin') {
            $checkSql .= " AND (assigned_to = ? OR created_by = ?)";
            $checkParams[] = $userId;
            $checkParams[] = $userId;
        }
        $checkSt = $pdo->prepare($checkSql);
        $checkSt->execute($checkParams);
        if (!$checkSt->fetch()) {
            apiJson(404, 'Customer not found', new stdClass(), 404);
        }

        $sql = "UPDATE customers SET " . implode(", ", $set) . " WHERE id=?";
        $updateParams = array_merge($params, [$id]);

        if ($roleSlug !== 'super_admin') {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $updateParams[] = $userId;
            $updateParams[] = $userId;
        }

        try {
            $st = $pdo->prepare($sql);
            $st->execute($updateParams);
        } catch (PDOException $e) {
            // if (dbIsDuplicateKey($e) && str_contains($e->getMessage(), 'customer_code')) {
            //     apiJson(400, 'Customer code already exists', new stdClass(), 400);
            // }
            throw $e;
        }

        apiJson(200, 'Customer updated', new stdClass(), 200);
    }

    if ($action === 'delete') {
        apiRequirePermission($pdo, $user, 'customers', 'delete');

        $in = customersInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "DELETE FROM customers WHERE id=?";
        $params = [$id];
        if ($roleSlug !== 'super_admin') {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() < 1) apiJson(404, 'Customer not found', new stdClass(), 404);

        apiJson(200, 'Customer deleted', new stdClass(), 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);
} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
