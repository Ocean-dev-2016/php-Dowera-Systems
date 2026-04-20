<?php
/**
 * Dowera API v1 — Dealers (Master)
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
apiRequireAttendance($pdo, $user, 'dealers');

apiRequirePermission($pdo, $user, 'dealers', 'view');

function dealersInput(): array {
    return apiRequestData();
}

function dealersResolveLocation(PDO $pdo, int $countryId, int $stateId, int $cityId): array {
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

function dealersRow(array $r): array {
    $dealerCode = (string)($r['dealer_code'] ?? '');
    $dealerName = (string)($r['dealer_name'] ?? '');
    $countryId = (int)($r['country_id'] ?? 0);
    $stateId = (int)($r['state_id'] ?? 0);
    $cityId = (int)($r['city_id'] ?? 0);
    $assignedTo = (int)($r['assigned_to'] ?? 0);

    return [
        'id' => (int)($r['id'] ?? 0),
        'dealer_code' => $dealerCode,
        'dealer_name' => $dealerName,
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
        'territory' => (string)($r['territory'] ?? ''),
        'assigned_to' => $assignedTo > 0 ? $assignedTo : null,
        'assigned_to_name' => (string)($r['assigned_to_name'] ?? ''),
        'remarks' => (string)($r['remarks'] ?? ''),
        'is_active' => (int)($r['is_active'] ?? 0) === 1,
        'created_by' => (int)($r['created_by'] ?? 0),
        'created_at' => (string)($r['created_at'] ?? ''),
    ];
}

$action = (string)((dealersInput()['action'] ?? null) ?? ($_GET['action'] ?? 'list'));
$roleSlug = (string)($user['role_slug'] ?? '');
$userId = (int)($user['id'] ?? 0);

try {
    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "SELECT d.*, u.name AS assigned_to_name
                FROM dealers d
                LEFT JOIN users u ON u.id = d.assigned_to
                WHERE d.id=?";
        $params = [$id];
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'dealers', 'view_all')) {
            // No restriction
        } else {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) apiJson(404, 'Dealer not found', new stdClass(), 404);

        apiJson(200, 'OK', dealersRow($row), 200);
    }

    if ($action === 'list') {
        $in = dealersInput();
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
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'dealers', 'view_all')) {
            if ($reqUserId > 0) {
                $where[] = "d.assigned_to = ?";
                $params[] = $reqUserId;
            }
        } else {
            $where[] = "(d.assigned_to = ? OR d.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }
        if ($search !== '') {
            $where[] = "(d.dealer_name LIKE ? OR d.dealer_code LIKE ? OR d.phone LIKE ? OR d.contact_person LIKE ? OR d.email LIKE ? OR d.gst_no LIKE ?)";
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        if ($status === '1' || $status === '0') {
            $where[] = "d.is_active = ?";
            $params[] = (int)$status;
        }
        if ($fromDate !== '') {
            $where[] = "DATE(d.created_at) >= ?";
            $params[] = $fromDate;
        }
        if ($toDate !== '') {
            $where[] = "DATE(d.created_at) <= ?";
            $params[] = $toDate;
        }

        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $countSt = $pdo->prepare("SELECT COUNT(*) FROM dealers d $whereSql");
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $listSt = $pdo->prepare("
            SELECT d.*, u.name AS assigned_to_name
            FROM dealers d
            LEFT JOIN users u ON u.id = d.assigned_to
            $whereSql
            ORDER BY d.id DESC
            LIMIT $perPage OFFSET $offset
        ");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map('dealersRow', $rows);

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
        apiRequirePermission($pdo, $user, 'dealers', 'add');

        $in = dealersInput();
        $dealerName = sanitize((string)($in['dealer_name'] ?? ''));
        if ($dealerName === '') apiJson(400, 'Dealer name is required', new stdClass(), 400);

        $dealerCodeRaw = trim((string)($in['dealer_code'] ?? ''));
        $countryId = (int)($in['country_id'] ?? 0);
        $stateId = (int)($in['state_id'] ?? 0);
        $cityId = (int)($in['city_id'] ?? 0);
        [$countryName, $stateName, $cityName] = dealersResolveLocation($pdo, $countryId, $stateId, $cityId);

        $stmt = $pdo->prepare("
            INSERT INTO dealers
                (dealer_code, dealer_name, contact_person, phone, alternate_phone, email, address,
                 country, country_id, state_id, city_id, city, state, pincode,
                 gst_no, territory, assigned_to, remarks, is_active, created_by)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        try {
            $stmt->execute([
                $dealerCodeRaw === '' ? null : sanitize($dealerCodeRaw),
                $dealerName,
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
                sanitize((string)($in['territory'] ?? '')),
                ($in['assigned_to'] ?? '') !== '' ? (int)$in['assigned_to'] : null,
                sanitize((string)($in['remarks'] ?? '')),
                (int)($in['is_active'] ?? 1) ? 1 : 0,
                $userId,
            ]);
        } catch (PDOException $e) {
            if (dbIsDuplicateKey($e) && str_contains($e->getMessage(), 'dealer_code')) {
                apiJson(400, 'Dealer code already exists', new stdClass(), 400);
            }
            throw $e;
        }

        $newId = (int)$pdo->lastInsertId();
        if (!empty($in['converted_from_inq_id'])) {
            $inqId = (int)$in['converted_from_inq_id'];
            if ($inqId > 0) {
                $up = $pdo->prepare("UPDATE inquiries SET lead_type='Dealer', dealer_id=? WHERE id=?");
                $up->execute([$newId, $inqId]);
            }
        }

        apiJson(200, 'Dealer created', ['id' => $newId], 200);
    }

    if ($action === 'update') {
        apiRequirePermission($pdo, $user, 'dealers', 'edit');

        $in = dealersInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $set = [];
        $params = [];

        if (array_key_exists('dealer_code', $in)) {
            $dealerCodeRaw = trim((string)$in['dealer_code']);
            $set[] = "dealer_code=?";
            $params[] = $dealerCodeRaw === '' ? null : sanitize($dealerCodeRaw);
        }
        if (array_key_exists('dealer_name', $in)) {
            $dealerName = sanitize((string)$in['dealer_name']);
            if ($dealerName === '') apiJson(400, 'Dealer name is required', new stdClass(), 400);
            $set[] = "dealer_name=?";
            $params[] = $dealerName;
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
        if (array_key_exists('territory', $in)) {
            $set[] = "territory=?";
            $params[] = sanitize((string)$in['territory']);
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
        $checkSql = "SELECT id FROM dealers WHERE id=?";
        $checkParams = [$id];
        if ($roleSlug !== 'super_admin') {
            $checkSql .= " AND (assigned_to = ? OR created_by = ?)";
            $checkParams[] = $userId;
            $checkParams[] = $userId;
        }
        $checkSt = $pdo->prepare($checkSql);
        $checkSt->execute($checkParams);
        if (!$checkSt->fetch()) {
            apiJson(404, 'Dealer not found', new stdClass(), 404);
        }

        $sql = "UPDATE dealers SET " . implode(", ", $set) . " WHERE id=?";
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
            // if (dbIsDuplicateKey($e) && str_contains($e->getMessage(), 'dealer_code')) {
            //     apiJson(400, 'Dealer code already exists', new stdClass(), 400);
            // }
            throw $e;
        }

        apiJson(200, 'Dealer updated', new stdClass(), 200);
    }

    if ($action === 'delete') {
        apiRequirePermission($pdo, $user, 'dealers', 'delete');

        $in = dealersInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "DELETE FROM dealers WHERE id=?";
        $params = [$id];
        if ($roleSlug !== 'super_admin') {
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() < 1) apiJson(404, 'Dealer not found', new stdClass(), 404);

        apiJson(200, 'Dealer deleted', new stdClass(), 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);
} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
