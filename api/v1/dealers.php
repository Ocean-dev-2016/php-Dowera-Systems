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
apiRequirePermission($pdo, $user, 'dealers', 'view');

function dealersInput(): array {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : $_POST;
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
        'country_id' => (int)($r['country_id'] ?? 0),
        'state_id' => (int)($r['state_id'] ?? 0),
        'city_id' => (int)($r['city_id'] ?? 0),
        'state' => (string)($r['state'] ?? ''),
        'city' => (string)($r['city'] ?? ''),
        'pincode' => (string)($r['pincode'] ?? ''),
        'gst_no' => (string)($r['gst_no'] ?? ''),
        'territory' => (string)($r['territory'] ?? ''),
        'assigned_to' => (int)($r['assigned_to'] ?? 0),
        'remarks' => (string)($r['remarks'] ?? ''),
        'is_active' => (int)($r['is_active'] ?? 0) === 1,
        'created_by' => (int)($r['created_by'] ?? 0),
        'created_at' => (string)($r['created_at'] ?? ''),
    ];
}

$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'list');
$roleSlug = (string)($user['role_slug'] ?? '');
$userId = (int)($user['id'] ?? 0);

try {
    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "SELECT * FROM dealers WHERE id=?";
        $params = [$id];
        if ($roleSlug !== 'super_admin') {
            $sql .= " AND assigned_to = ?";
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) apiJson(404, 'Dealer not found', new stdClass(), 404);

        apiJson(200, 'OK', dealersRow($row), 200);
    }

    if ($action === 'list') {
        $q = trim((string)($_GET['q'] ?? ''));
        $active = (string)($_GET['active'] ?? '');
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = (int)($_GET['per_page'] ?? 20);
        if ($perPage < 1) $perPage = 20;
        if ($perPage > 50) $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];
        if ($roleSlug !== 'super_admin') {
            $where[] = "assigned_to = ?";
            $params[] = $userId;
        }
        if ($q !== '') {
            $where[] = "(dealer_name LIKE ? OR dealer_code LIKE ? OR phone LIKE ?)";
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        if ($active === '1' || $active === '0') {
            $where[] = "is_active = ?";
            $params[] = (int)$active;
        }

        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $countSt = $pdo->prepare("SELECT COUNT(*) FROM dealers $whereSql");
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $listSt = $pdo->prepare("SELECT * FROM dealers $whereSql ORDER BY id DESC LIMIT $perPage OFFSET $offset");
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

        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $in = dealersInput();
        $dealerName = sanitize((string)($in['dealer_name'] ?? ''));
        if ($dealerName === '') apiJson(400, 'Dealer name is required', new stdClass(), 400);

        $dealerCodeRaw = trim((string)($in['dealer_code'] ?? ''));
        $countryId = (int)($in['country_id'] ?? 0);
        $stateId = (int)($in['state_id'] ?? 0);
        $cityId = (int)($in['city_id'] ?? 0);
        [$countryName, $stateName, $cityName] = dealersResolveLocation($pdo, $countryId, $stateId, $cityId);

        $sql = "
            UPDATE dealers SET
                dealer_code=?,
                dealer_name=?,
                contact_person=?,
                phone=?,
                alternate_phone=?,
                email=?,
                address=?,
                country=?,
                country_id=?,
                state_id=?,
                city_id=?,
                city=?,
                state=?,
                pincode=?,
                gst_no=?,
                territory=?,
                assigned_to=?,
                remarks=?,
                is_active=?
            WHERE id=?
        ";
        $params = [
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
            $id,
        ];

        if ($roleSlug !== 'super_admin') {
            $sql .= " AND assigned_to = ?";
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() < 1) apiJson(404, 'Dealer not found', new stdClass(), 404);

        apiJson(200, 'Dealer updated', new stdClass(), 200);
    }

    if ($action === 'delete') {
        apiRequirePermission($pdo, $user, 'dealers', 'delete');

        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "DELETE FROM dealers WHERE id=?";
        $params = [$id];
        if ($roleSlug !== 'super_admin') {
            $sql .= " AND assigned_to = ?";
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
