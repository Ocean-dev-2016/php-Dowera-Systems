<?php
/**
 * Dowera API v1 — Architects (Master)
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
apiRequireAttendance($pdo, $user, 'architects');

apiRequirePermission($pdo, $user, 'architects', 'view');

function architectsInput(): array {
    return apiRequestData();
}

function architectsResolveLocation(PDO $pdo, int $countryId, int $stateId, int $cityId): array {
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

function architectsRow(array $r): array {
    $countryId = (int)($r['country_id'] ?? 0);
    $stateId = (int)($r['state_id'] ?? 0);
    $cityId = (int)($r['city_id'] ?? 0);
    $assignedTo = (int)($r['assigned_to'] ?? 0);

    return [
        'id' => (int)($r['id'] ?? 0),
        'architect_code' => (string)($r['architect_code'] ?? ''),
        'architect_name' => (string)($r['architect_name'] ?? ''),
        'firm_name' => (string)($r['firm_name'] ?? ''),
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
        'institute' => (string)($r['institute'] ?? ''),
        'assigned_to' => $assignedTo > 0 ? $assignedTo : null,
        'assigned_to_name' => (string)($r['assigned_to_name'] ?? ''),
        'remarks' => (string)($r['remarks'] ?? ''),
        'is_active' => (int)($r['is_active'] ?? 0) === 1,
        'created_by' => (int)($r['created_by'] ?? 0),
        'created_at' => (string)($r['created_at'] ?? ''),
    ];
}

$action = (string)((architectsInput()['action'] ?? null) ?? ($_GET['action'] ?? 'list'));
$roleSlug = (string)($user['role_slug'] ?? '');
$userId = (int)($user['id'] ?? 0);

try {
    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "SELECT a.*, u.name AS assigned_to_name
                FROM architects a
                LEFT JOIN users u ON u.id = a.assigned_to
                WHERE a.id=?";
        $params = [$id];
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'architects', 'view_all')) {
            // No restriction
        } else {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) apiJson(404, 'Architect not found', new stdClass(), 404);

        apiJson(200, 'OK', architectsRow($row), 200);
    }

    if ($action === 'list') {
        $in = architectsInput();
        $search = trim((string)($in['search'] ?? $_GET['search'] ?? ''));
        $status = (string)($in['status'] ?? $_GET['status'] ?? '1');
        if ($status === '') $status = '1';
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
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'architects', 'view_all')) {
            if ($reqUserId > 0) {
                $where[] = "a.assigned_to = ?";
                $params[] = $reqUserId;
            }
        } else {
            $where[] = "(a.assigned_to = ? OR a.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }
        if ($search !== '') {
            $where[] = "(a.architect_name LIKE ? OR a.architect_code LIKE ? OR a.phone LIKE ? OR a.firm_name LIKE ? OR a.contact_person LIKE ? OR a.email LIKE ?)";
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        if ($status === '1' || $status === '0') {
            $where[] = "a.is_active = ?";
            $params[] = (int)$status;
        }
        if ($fromDate !== '') {
            $where[] = "DATE(a.created_at) >= ?";
            $params[] = $fromDate;
        }
        if ($toDate !== '') {
            $where[] = "DATE(a.created_at) <= ?";
            $params[] = $toDate;
        }

        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $countSt = $pdo->prepare("SELECT COUNT(*) FROM architects a $whereSql");
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $listSt = $pdo->prepare("
            SELECT a.*, u.name AS assigned_to_name
            FROM architects a
            LEFT JOIN users u ON u.id = a.assigned_to
            $whereSql
            ORDER BY a.id DESC
            LIMIT $perPage OFFSET $offset
        ");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map('architectsRow', $rows);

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
        apiRequirePermission($pdo, $user, 'architects', 'add');

        $in = architectsInput();
        $architectName = sanitize((string)($in['architect_name'] ?? ''));
        if ($architectName === '') apiJson(400, 'Architect name is required', new stdClass(), 400);

        // Phone: required, digits only
        $phoneRaw = trim((string)($in['phone'] ?? ''));
        if ($phoneRaw === '') apiJson(400, 'Phone number is required', new stdClass(), 400);
        if (!preg_match('/^[0-9]+$/', $phoneRaw)) apiJson(400, 'Phone number must contain only digits', new stdClass(), 400);

        $architectCodeRaw = trim((string)($in['architect_code'] ?? ''));
        $countryId = (int)($in['country_id'] ?? 0);
        $stateId = (int)($in['state_id'] ?? 0);
        $cityId = (int)($in['city_id'] ?? 0);
        [$countryName, $stateName, $cityName] = architectsResolveLocation($pdo, $countryId, $stateId, $cityId);

        $stmt = $pdo->prepare("
            INSERT INTO architects
                (architect_code, architect_name, institute, firm_name, contact_person, phone, alternate_phone, email, address,
                 country, country_id, state_id, city_id, city, state, pincode,
                 assigned_to, remarks, is_active, created_by)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $instituteRaw = $in['institute'] ?? '';
        $instituteVal = is_array($instituteRaw) ? implode(',', $instituteRaw) : (string)$instituteRaw;

        try {
            $stmt->execute([
                $architectCodeRaw === '' ? null : sanitize($architectCodeRaw),
                $architectName,
                sanitize($instituteVal),
                sanitize((string)($in['firm_name'] ?? '')),
                sanitize((string)($in['contact_person'] ?? '')),
                sanitize((string)$phoneRaw),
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
                ($in['assigned_to'] ?? '') !== '' ? (int)$in['assigned_to'] : null,
                sanitize((string)($in['remarks'] ?? '')),
                (int)($in['is_active'] ?? 1) ? 1 : 0,
                $userId,
            ]);
        } catch (PDOException $e) {
            if (dbIsDuplicateKey($e) && str_contains($e->getMessage(), 'architect_code')) {
                apiJson(400, 'Architect code already exists', new stdClass(), 400);
            }
            throw $e;
        }

        $newId = (int)$pdo->lastInsertId();
        if (!empty($in['converted_from_inq_id'])) {
            $inqId = (int)$in['converted_from_inq_id'];
            if ($inqId > 0) {
                $up = $pdo->prepare("UPDATE inquiries SET lead_type='Architect', architect_id=? WHERE id=?");
                $up->execute([$newId, $inqId]);
            }
        }

        apiJson(200, 'Architect created', ['id' => $newId], 200);
    }

    if ($action === 'update') {
        apiRequirePermission($pdo, $user, 'architects', 'edit');

        $in = architectsInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);
        $set = [];
        $params = [];

        if (array_key_exists('architect_code', $in)) {
            $architectCodeRaw = trim((string)$in['architect_code']);
            $set[] = "architect_code=?";
            $params[] = $architectCodeRaw === '' ? null : sanitize($architectCodeRaw);
        }
        if (array_key_exists('architect_name', $in)) {
            $architectName = sanitize((string)$in['architect_name']);
            if ($architectName === '') apiJson(400, 'Architect name is required', new stdClass(), 400);
            $set[] = "architect_name=?";
            $params[] = $architectName;
        }
        if (array_key_exists('institute', $in)) {
            $instituteRaw = $in['institute'] ?? '';
            $instituteVal = is_array($instituteRaw) ? implode(',', $instituteRaw) : (string)$instituteRaw;
            $set[] = "institute=?";
            $params[] = sanitize($instituteVal);
        }
        if (array_key_exists('firm_name', $in)) {
            $set[] = "firm_name=?";
            $params[] = sanitize((string)$in['firm_name']);
        }
        if (array_key_exists('contact_person', $in)) {
            $set[] = "contact_person=?";
            $params[] = sanitize((string)$in['contact_person']);
        }
        if (array_key_exists('phone', $in)) {
            $phoneUpdateRaw = trim((string)$in['phone']);
            if ($phoneUpdateRaw === '') apiJson(400, 'Phone number is required', new stdClass(), 400);
            if (!preg_match('/^[0-9]+$/', $phoneUpdateRaw)) apiJson(400, 'Phone number must contain only digits', new stdClass(), 400);
            $set[] = "phone=?";
            $params[] = sanitize((string)$phoneUpdateRaw);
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
        $checkSql = "SELECT id FROM architects WHERE id=?";
        $checkParams = [$id];
        if ($roleSlug !== 'super_admin') {
            $checkSql .= " AND (assigned_to = ? OR created_by = ?)";
            $checkParams[] = $userId;
            $checkParams[] = $userId;
        }
        $checkSt = $pdo->prepare($checkSql);
        $checkSt->execute($checkParams);
        if (!$checkSt->fetch()) {
            apiJson(404, 'Architect not found', new stdClass(), 404);
        }

        $sql = "UPDATE architects SET " . implode(", ", $set) . " WHERE id=?";
        $params[] = $id;

        if ($roleSlug !== 'super_admin') {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        try {
            $st = $pdo->prepare($sql);
            $st->execute($params);
        } catch (PDOException $e) {
            // if (dbIsDuplicateKey($e) && str_contains($e->getMessage(), 'architect_code')) {
            //     apiJson(400, 'Architect code already exists', new stdClass(), 400);
            // }
            throw $e;
        }

        apiJson(200, 'Architect updated', new stdClass(), 200);
    }

    if ($action === 'delete') {
        apiRequirePermission($pdo, $user, 'architects', 'delete');

        $in = architectsInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "DELETE FROM architects WHERE id=?";
        $params = [$id];
        if ($roleSlug !== 'super_admin') {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() < 1) apiJson(404, 'Architect not found', new stdClass(), 404);

        apiJson(200, 'Architect deleted', new stdClass(), 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);
} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
