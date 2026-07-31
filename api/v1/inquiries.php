<?php
/**
 * Dowera API v1 — Inquiries (Master)
 * Methods: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=list (default) : ?q=&page=1&per_page=20&status=&type=&from_date=&to_date=
 * - action=get&id=123
 *
 * POST actions:
 * - action=create
 * - action=update&id=123
 * - action=delete&id=123
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);

// Require attendance check
apiRequireAttendance($pdo, $user, 'inquiries');

apiRequirePermission($pdo, $user, 'inquiries', 'view');

function inquiriesInput(): array
{
    return apiRequestData();
}

/**
 * Determine dynamic column names for budget and notes (compatibility with various schemas)
 */
function inquiriesResolveDynamicCols(PDO $pdo): array
{
    static $cols = null;
    if ($cols !== null)
        return $cols;

    $budget = 'budget';
    try {
        $pdo->query("SELECT budget FROM inquiries LIMIT 1");
    } catch (Throwable $e) {
        $budget = 'estimated_value';
    }
    $notes = 'notes';
    try {
        $pdo->query("SELECT notes FROM inquiries LIMIT 1");
    } catch (Throwable $e) {
        $notes = 'remarks';
    }

    $cols = ['budget' => $budget, 'notes' => $notes];
    return $cols;
}

function inquiriesRow(array $r): array
{
    $dynamic = inquiriesResolveDynamicCols($GLOBALS['pdo'] ?? null);

    $basicCountryId = (int) ($r['basic_country_id'] ?? 0);
    $basicStateId = (int) ($r['basic_state_id'] ?? 0);
    $basicCityId = (int) ($r['basic_city_id'] ?? 0);
    $assignedTo = (int) ($r['assigned_to'] ?? 0);
    $createdBy = (int) ($r['created_by'] ?? 0);

    return [
        'id' => (int) ($r['id'] ?? 0),
        'inquiry_no' => (string) ($r['inquiry_no'] ?? ''),
        'lead_type' => (string) ($r['lead_type'] ?? ''),
        'dealer_id' => (int) ($r['dealer_id'] ?? 0),
        'dealer_name' => (string) ($r['dealer_name'] ?? ''),
        'architect_id' => (int) ($r['architect_id'] ?? 0),
        'architect_name' => (string) ($r['architect_name'] ?? ''),
        'customer_id' => (int) ($r['customer_id'] ?? 0),
        'customer_name' => (string) ($r['customer_name'] ?? ''),
        'site_type_id' => (int) ($r['site_type_id'] ?? 0),
        'site_type_name' => (string) ($r['site_type_name'] ?? ''),
        'source_id' => (int) ($r['source_id'] ?? 0),
        'source_name' => (string) ($r['source_name'] ?? ''),
        'assigned_to' => $assignedTo > 0 ? $assignedTo : null,
        'assigned_name' => (string) ($r['assigned_name'] ?? ''),
        'status_id' => (int) ($r['status_id'] ?? 0),
        'status' => (string) ($r['status'] ?? ''),
        'status_color1' => (string) ($r['status_color1'] ?? ''),
        'status_color2' => (string) ($r['status_color2'] ?? ''),
        'status_text_color' => (string) ($r['status_text_color'] ?? ''),
        'priority' => (string) ($r['priority'] ?? 'Medium'),
        'budget' => (float) ($r[$dynamic['budget']] ?? 0),
        'notes' => (string) ($r[$dynamic['notes']] ?? ''),
        'lost_reason' => (string) ($r['lost_reason'] ?? ''),
        'inquiry_date' => (string) ($r['inquiry_date'] ?? ''),
        'basic_customer_name' => (string) ($r['basic_customer_name'] ?? ''),
        'basic_contact_person' => (string) ($r['basic_contact_person'] ?? ''),
        'basic_mobile' => (string) ($r['basic_mobile'] ?? ''),
        'basic_alt_mobile' => (string) ($r['basic_alt_mobile'] ?? ''),
        'basic_email' => (string) ($r['basic_email'] ?? ''),
        'basic_address' => (string) ($r['basic_address'] ?? ''),
        'basic_country_id' => $basicCountryId > 0 ? $basicCountryId : '',
        'basic_country_name' => (string) ($r['basic_country_name'] ?? ''),
        'basic_state_id' => $basicStateId > 0 ? $basicStateId : '',
        'basic_state_name' => (string) ($r['basic_state_name'] ?? ''),
        'basic_city_id' => $basicCityId > 0 ? $basicCityId : '',
        'basic_city_name' => (string) ($r['basic_city_name'] ?? ''),
        'basic_pincode' => (string) ($r['basic_pincode'] ?? ''),
        'client_name' => (string) ($r['client_name'] ?? ''),
        'client_mobile_no' => (string) ($r['client_mobile_no'] ?? ($r['client_mobile'] ?? '')),
        'client_contact_person' => (string) ($r['client_contact_person'] ?? ''),
        'client_contact_person_mobile_no' => (string) ($r['client_contact_person_mobile_no'] ?? ''),
        'is_active' => (int) ($r['is_active'] ?? 0) === 1,
        'created_by' => $createdBy > 0 ? $createdBy : null,
        'created_by_name' => (string) ($r['created_by_name'] ?? ''),
        'created_at' => (string) ($r['created_at'] ?? ''),
    ];
}

$input = inquiriesInput();
$action = (string) ($input['action'] ?? ($_GET['action'] ?? 'list'));
$roleSlug = (string) ($user['role_slug'] ?? '');
$userId = (int) ($user['id'] ?? 0);
$dynamicCols = inquiriesResolveDynamicCols($pdo);

try {
    if ($action === 'get') {
        $id = (int) ($input['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0)
            apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "
            SELECT i.*,
                   d.dealer_name, a.architect_name, c.customer_name,
                   u.name AS assigned_name, src.source_name,
                   ist.id AS status_id,
                   ist.color1 AS status_color1, ist.color2 AS status_color2, ist.text_color AS status_text_color,
                   st.site_type_name,
                   bc.country_name AS basic_country_name,
                   bs.state_name AS basic_state_name,
                   bci.city_name AS basic_city_name,
                   creator.name AS created_by_name
            FROM inquiries i
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN users u ON i.assigned_to = u.id
            LEFT JOIN users creator ON i.created_by = creator.id
            LEFT JOIN inquiry_sources src ON i.source_id = src.id
            LEFT JOIN inquiry_statuses ist ON i.status = ist.status_name AND ist.type = 'Inquiry'
            LEFT JOIN countries bc ON i.basic_country_id = bc.id
            LEFT JOIN states bs ON i.basic_state_id = bs.id
            LEFT JOIN cities bci ON i.basic_city_id = bci.id
            LEFT JOIN site_types st ON i.site_type_id = st.id
            WHERE i.id = ?
        ";
        $params = [$id];

        // Role-based visibility
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'inquiries', 'view_all')) {
            // No restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int) ($user['dealer_id'] ?? 0);
            $sql .= " AND (i.assigned_to = ? OR i.dealer_id = ? OR i.created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
        } else {
            // sales_executive, support, etc.
            $sql .= " AND (i.assigned_to = ? OR i.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row)
            apiJson(404, 'Inquiry not found', new stdClass(), 404);

        apiJson(200, 'OK', inquiriesRow($row), 200);
    }

    if ($action === 'list') {
        $in = inquiriesInput();
        $q = trim((string) ($in['q'] ?? $_GET['q'] ?? ''));
        $status = trim((string) ($in['status'] ?? $_GET['status'] ?? ''));
        $lostReason = trim((string) ($in['lost_reason'] ?? $in['lost reason'] ?? $_GET['lost_reason'] ?? $_GET['lost reason'] ?? ''));
        $type = trim((string) ($in['type'] ?? $_GET['type'] ?? ''));
        $fromDate = trim((string) ($in['from_date'] ?? $in['from'] ?? $_GET['from_date'] ?? $_GET['from'] ?? ''));
        $toDate = trim((string) ($in['to_date'] ?? $in['to'] ?? $_GET['to_date'] ?? $_GET['to'] ?? ''));
        $page = max(1, (int) ($in['page'] ?? $_GET['page'] ?? 1));
        $perPage = (int) ($in['per_page'] ?? $_GET['per_page'] ?? 20);

        if ($perPage < 1)
            $perPage = 20;
        if ($perPage > 50)
            $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $where = ["i.is_active = 1"];
        $params = [];

        // Role-based visibility
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'inquiries', 'view_all')) {
            // No extra restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int) ($user['dealer_id'] ?? 0);
            $where[] = "(i.assigned_to = ? OR i.dealer_id = ? OR i.created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
        } else {
            // sales_executive, user, support, etc.
            $where[] = "(i.assigned_to = ? OR i.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        if ($status !== '') {
            $resolvedStatus = $status;
            if (($status)) {
                $st = $pdo->prepare("SELECT status_name FROM inquiry_statuses WHERE id = ?");
                $st->execute([$status]);
                $found = $st->fetchColumn();
                if ($found) {
                    $resolvedStatus = (string) $found;
                    // Compatibility mapping: if master is "New Lead" but enum in inquiries is "New"
                    if ($resolvedStatus === 'New Lead') {
                        // Check if "New Lead" exists in inquiries, if not use "New"
                        $check = $pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE status = 'New Lead'");
                        $check->execute();
                        if ((int) $check->fetchColumn() === 0) {
                            $resolvedStatus = 'New';
                        }
                    }
                }
            }
            $where[] = "i.status = ?";
            $params[] = $resolvedStatus;
        }
        if ($lostReason !== '') {
            $where[] = "i.lost_reason LIKE ?";
            $params[] = '%' . $lostReason . '%';
        }
        if ($type !== '') {
            $where[] = "i.lead_type = ?";
            $params[] = $type;
        }
        if ($fromDate !== '') {
            $where[] = "i.inquiry_date >= ?";
            $params[] = $fromDate;
        }
        if ($toDate !== '') {
            $where[] = "i.inquiry_date <= ?";
            $params[] = $toDate;
        }
        $assignedToFilter = trim((string) ($in['assigned_to'] ?? $in['employee_id'] ?? $_GET['assigned_to'] ?? $_GET['employee_id'] ?? ''));
        if ($assignedToFilter !== '') {
            $where[] = "i.assigned_to = ?";
            $params[] = (int) $assignedToFilter;
        }
        if (isset($in['site_type_id']) && $in['site_type_id'] !== '') {
            $where[] = "i.site_type_id = ?";
            $params[] = (int) $in['site_type_id'];
        }
        if (isset($in['client_name']) && $in['client_name'] !== '') {
            $where[] = "i.client_name LIKE ?";
            $params[] = '%' . $in['client_name'] . '%';
        }
        if (isset($in['client_mobile_no']) && $in['client_mobile_no'] !== '') {
            $where[] = "i.client_mobile_no LIKE ?";
            $params[] = '%' . $in['client_mobile_no'] . '%';
        }
        if (isset($in['client_contact_person']) && $in['client_contact_person'] !== '') {
            $where[] = "i.client_contact_person LIKE ?";
            $params[] = '%' . $in['client_contact_person'] . '%';
        }
        if (isset($in['client_contact_person_mobile_no']) && $in['client_contact_person_mobile_no'] !== '') {
            $where[] = "i.client_contact_person_mobile_no LIKE ?";
            $params[] = '%' . $in['client_contact_person_mobile_no'] . '%';
        }
        if ($q !== '') {
            $where[] = "(
                i.inquiry_no LIKE ?
                OR d.dealer_name LIKE ? OR d.contact_person LIKE ? OR d.phone LIKE ? OR d.email LIKE ? OR d.address LIKE ?
                OR a.architect_name LIKE ? OR a.contact_person LIKE ? OR a.phone LIKE ? OR a.email LIKE ? OR a.address LIKE ?
                OR c.customer_name LIKE ? OR c.contact_person LIKE ? OR i.basic_mobile LIKE ? OR i.basic_email LIKE ? OR i.basic_address LIKE ?
                OR i.basic_customer_name LIKE ? OR i.basic_contact_person LIKE ? OR i.basic_mobile LIKE ? OR i.basic_email LIKE ? OR i.basic_address LIKE ?
                OR i.client_name LIKE ? OR i.client_mobile_no LIKE ? OR i.client_contact_person LIKE ? OR i.client_contact_person_mobile_no LIKE ?
            )";
            $like = '%' . $q . '%';
            // 21 (previous) + 4 (new client fields) = 25 params
            for ($i = 0; $i < 25; $i++)
                $params[] = $like;
        }

        $whereSql = "WHERE " . implode(' AND ', $where);

        $countSt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM inquiries i
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            $whereSql
        ");
        $countSt->execute($params);
        $total = (int) $countSt->fetchColumn();

        $listSt = $pdo->prepare("
            SELECT i.*,
                   d.dealer_name, a.architect_name, c.customer_name,
                   u.name AS assigned_name, src.source_name,
                   ist.id AS status_id,
                   ist.color1 AS status_color1, ist.color2 AS status_color2, ist.text_color AS status_text_color,
                   st.site_type_name,
                   bc.country_name AS basic_country_name,
                   bs.state_name AS basic_state_name,
                   bci.city_name AS basic_city_name,
                   i.lost_reason
            FROM inquiries i
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN users u ON i.assigned_to = u.id
            LEFT JOIN users creator ON i.created_by = creator.id
            LEFT JOIN inquiry_sources src ON i.source_id = src.id
            LEFT JOIN inquiry_statuses ist ON i.status = ist.status_name AND ist.type = 'Inquiry'
            LEFT JOIN countries bc ON i.basic_country_id = bc.id
            LEFT JOIN states bs ON i.basic_state_id = bs.id
            LEFT JOIN cities bci ON i.basic_city_id = bci.id
            LEFT JOIN site_types st ON i.site_type_id = st.id
            $whereSql
            ORDER BY i.id DESC
            LIMIT $perPage OFFSET $offset
        ");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map('inquiriesRow', $rows);

        apiJson(200, count($items) > 0 ? 'OK' : 'No inquiries found', [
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
        apiRequirePermission($pdo, $user, 'inquiries', 'add');

        $leadType = trim((string) ($input['lead_type'] ?? ''));
        $sourceId = (int) ($input['source_id'] ?? 0);
        if ($leadType === '')
            apiJson(400, 'Lead type is required', new stdClass(), 400);
        if ($sourceId <= 0)
            apiJson(400, 'Inquiry source is required', new stdClass(), 400);

        $dealerId = !empty($input['dealer_id']) ? (int) $input['dealer_id'] : null;
        $archId = !empty($input['architect_id']) ? (int) $input['architect_id'] : null;
        $custId = !empty($input['customer_id']) ? (int) $input['customer_id'] : null;
        $siteTypeId = !empty($input['site_type_id']) ? (int) $input['site_type_id'] : null;
        $assigned = !empty($input['assigned_to']) ? (int) $input['assigned_to'] : null;

        // Auto-set dealer_id and assigned_to for logged-in dealers
        $roleSlug = $user['role_slug'] ?? '';
        if ($roleSlug === 'dealer') {
            if (!empty($user['dealer_id'])) {
                $dealerId = (int) $user['dealer_id'];
            }
            $assigned = (int) $userId; // Assign to themselves if dealer
        }

        $status = trim((string) ($input['status'] ?? 'New'));
        $lostReason = trim((string) ($input['reasonForLostStatus'] ?? $input['lost_reason'] ?? ''));

        // Resolve status ID to name
        if (is_numeric($status)) {
            $stRes = $pdo->prepare("SELECT status_name FROM inquiry_statuses WHERE id = ?");
            $stRes->execute([$status]);
            $foundName = $stRes->fetchColumn();
            if ($foundName) {
                $status = (string) $foundName;
                if ($status === 'New Lead') {
                    $check = $pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE status = 'New Lead'");
                    $check->execute();
                    if ((int) $check->fetchColumn() === 0)
                        $status = 'New';
                }
            }
        }

        $priority = trim((string) ($input['priority'] ?? 'Medium'));
        $budget = (float) ($input['budget'] ?? 0);
        $notes = trim((string) ($input['notes'] ?? ''));
        $inqDate = trim((string) ($input['inquiry_date'] ?? date('Y-m-d')));

        $basicName = sanitize((string) ($input['basic_customer_name'] ?? ''));
        $basicContact = sanitize((string) ($input['basic_contact_person'] ?? ''));
        $basicMobile = sanitize((string) ($input['basic_mobile'] ?? ''));
        $basicAltMobile = sanitize((string) ($input['basic_alt_mobile'] ?? ''));
        $basicEmail = sanitize((string) ($input['basic_email'] ?? ''));
        $basicAddress = sanitize((string) ($input['basic_address'] ?? ''));
        $basicCountry = !empty($input['basic_country_id']) ? (int) $input['basic_country_id'] : null;
        $basicState = !empty($input['basic_state_id']) ? (int) $input['basic_state_id'] : null;
        $basicCity = !empty($input['basic_city_id']) ? (int) $input['basic_city_id'] : null;
        $basicPincode = sanitize((string) ($input['basic_pincode'] ?? ''));
        $clientName = sanitize((string) ($input['client_name'] ?? ''));
        $clientMobile = sanitize((string) ($input['client_mobile_no'] ?? ($input['client_mobile'] ?? '')));
        $clientContactPerson = sanitize((string) ($input['client_contact_person'] ?? ''));
        $clientContactPersonMobileNo = sanitize((string) ($input['client_contact_person_mobile_no'] ?? ''));

        // Location existence validation
        if ($basicCountry !== null) {
            $stCheck = $pdo->prepare("SELECT COUNT(*) FROM countries WHERE id = ?");
            $stCheck->execute([$basicCountry]);
            if ((int) $stCheck->fetchColumn() === 0)
                apiJson(400, "Invalid country id: $basicCountry", new stdClass(), 400);
        }
        if ($basicState !== null) {
            $stCheck = $pdo->prepare("SELECT COUNT(*) FROM states WHERE id = ?");
            $stCheck->execute([$basicState]);
            if ((int) $stCheck->fetchColumn() === 0)
                apiJson(400, "Invalid state id: $basicState", new stdClass(), 400);
        }
        if ($basicCity !== null) {
            $stCheck = $pdo->prepare("SELECT COUNT(*) FROM cities WHERE id = ?");
            $stCheck->execute([$basicCity]);
            if ((int) $stCheck->fetchColumn() === 0)
                apiJson(400, "Invalid city id: $basicCity", new stdClass(), 400);
        }

        /*
        if ($leadType === 'Other' && $basicName === '') {
            apiJson(400, 'Customer name is required for Direct inquiries', new stdClass(), 400);
        }
        */

        // Generate inquiry number
        $inqNo = null;
        for ($i = 0; $i < 3; $i++) {
            $inqNo = generateInquiryNo($pdo);
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO inquiries
                    (inquiry_no, lead_type, dealer_id, architect_id, customer_id,
                     basic_customer_name, basic_contact_person, basic_mobile, basic_alt_mobile, basic_email, basic_address,
                     basic_country_id, basic_state_id, basic_city_id, basic_pincode,
                     source_id, site_type_id, assigned_to, status, lost_reason, priority,
                     {$dynamicCols['budget']}, {$dynamicCols['notes']}, inquiry_date, is_active, created_by, client_name, client_mobile_no, client_contact_person, client_contact_person_mobile_no)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $inqNo,
                    $leadType,
                    $dealerId,
                    $archId,
                    $custId,
                    $basicName,
                    $basicContact,
                    $basicMobile,
                    $basicAltMobile,
                    $basicEmail,
                    $basicAddress,
                    $basicCountry,
                    $basicState,
                    $basicCity,
                    $basicPincode,
                    $sourceId,
                    $siteTypeId,
                    $assigned,
                    $status,
                    $lostReason,
                    $priority,
                    $budget,
                    $notes,
                    $inqDate,
                    $userId,
                    $clientName,
                    $clientMobile,
                    $clientContactPerson,
                    $clientContactPersonMobileNo
                ]);
                $newId = (int) $pdo->lastInsertId();
                break;
            } catch (PDOException $e) {
                if ($i === 2)
                    throw $e;
                if (!dbIsDuplicateKey($e))
                    throw $e;
            }
        }

        if (!isset($newId))
            apiJson(500, 'Failed to generate unique inquiry number', new stdClass(), 500);

        // Notify assigned user
        if ($assigned && $assigned !== $userId) {
            $displayNo = normalizeInquiryNo($inqNo, $newId);
            pushNotification($pdo, $assigned, 'Inquiry Assigned', "$displayNo assigned to you", 'Inquiry Assigned', 'inquiry', $newId, BASE_URL . 'pages/inquiries.php#row-' . $newId, $userId);
        }

        apiJson(200, 'Inquiry created', ['id' => $newId, 'inquiry_no' => $inqNo], 200);
    }

    if ($action === 'update') {
        apiRequirePermission($pdo, $user, 'inquiries', 'edit');

        $id = (int) ($input['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0)
            apiJson(400, 'Invalid id', new stdClass(), 400);

        // Fetch current state for notification checks
        $oldInq = $pdo->prepare("SELECT inquiry_no, assigned_to, status FROM inquiries WHERE id = ?");
        $oldInq->execute([$id]);
        $oldRow = $oldInq->fetch(PDO::FETCH_ASSOC);
        if (!$oldRow)
            apiJson(404, 'Inquiry not found', new stdClass(), 404);

        $allowedFields = [
            'lead_type',
            'dealer_id',
            'architect_id',
            'customer_id',
            'basic_customer_name',
            'basic_contact_person',
            'basic_mobile',
            'basic_alt_mobile',
            'basic_email',
            'basic_address',
            'basic_country_id',
            'basic_state_id',
            'basic_city_id',
            'basic_pincode',
            'source_id',
            'site_type_id',
            'assigned_to',
            'status',
            'lost_reason',
            'priority',
            'inquiry_date',
            'budget',
            'notes',
            'client_name',
            'client_mobile_no',
            'client_contact_person',
            'client_contact_person_mobile_no'
        ];

        if (isset($input['reasonForLostStatus']) && !isset($input['lost_reason'])) {
            $input['lost_reason'] = $input['reasonForLostStatus'];
        }
        if (isset($input['client_mobile']) && !isset($input['client_mobile_no'])) {
            $input['client_mobile_no'] = $input['client_mobile'];
        }

        $set = [];
        $params = [];
        foreach ($allowedFields as $f) {
            if (array_key_exists($f, $input)) {
                $val = $input[$f];
                if ($f === 'status' && is_numeric($val)) {
                    $stRes = $pdo->prepare("SELECT status_name FROM inquiry_statuses WHERE id = ?");
                    $stRes->execute([$val]);
                    $foundName = $stRes->fetchColumn();
                    if ($foundName) {
                        $val = (string) $foundName;
                        if ($val === 'New Lead') {
                            $check = $pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE status = 'New Lead'");
                            $check->execute();
                            if ((int) $check->fetchColumn() === 0)
                                $val = 'New';
                        }
                    }
                }

                if ($f === 'budget') {
                    $set[] = "{$dynamicCols['budget']} = ?";
                    $params[] = (float) $val;
                } elseif ($f === 'notes') {
                    $set[] = "{$dynamicCols['notes']} = ?";
                    $params[] = sanitize((string) $val);
                } elseif (in_array($f, ['dealer_id', 'architect_id', 'customer_id', 'assigned_to', 'basic_country_id', 'basic_state_id', 'basic_city_id', 'site_type_id'])) {
                    // Safe ID conversion: 0, negative or empty string becomes null for database integrity
                    $setVal = ($val === '' || $val === null || (int) $val <= 0) ? null : (int) $val;
                    if (in_array($f, ['basic_country_id', 'basic_state_id', 'basic_city_id']) && $setVal !== null) {
                        $tableMap = [
                            'basic_country_id' => 'countries',
                            'basic_state_id' => 'states',
                            'basic_city_id' => 'cities'
                        ];
                        $table = $tableMap[$f];
                        $stCheck = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE id = ?");
                        $stCheck->execute([$setVal]);
                        if ((int) $stCheck->fetchColumn() === 0)
                            apiJson(400, "Invalid $f: $setVal", new stdClass(), 400);
                    }
                    $set[] = "$f = ?";
                    $params[] = $setVal;
                } else {
                    $set[] = "$f = ?";
                    $params[] = sanitize((string) $val);
                }
            }
        }

        if (empty($set))
            apiJson(400, 'No fields to update', new stdClass(), 400);

        $sql = "UPDATE inquiries SET " . implode(', ', $set) . " WHERE id = ?";
        $params[] = $id;

        // Role-based visibility
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin') {
            // No restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int) ($user['dealer_id'] ?? 0);
            $sql .= " AND (assigned_to = ? OR dealer_id = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
        } else {
            // sales_executive, support, etc.
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $pdo->prepare($sql)->execute($params);

        // Activity log
        $act = $pdo->prepare("INSERT INTO inquiry_activities (inquiry_id, activity_type, old_value, new_value, description, done_by) VALUES (?, 'Update', ?, ?, 'Inquiry updated', ?)");
        $act->execute([$id, (string) $oldRow['status'], (string) ($input['status'] ?? $oldRow['status']), $userId]);

        // Notification checks
        $newAssigned = isset($input['assigned_to']) ? (int) $input['assigned_to'] : (int) $oldRow['assigned_to'];

        // Re-resolve new status for notification check if it was an ID
        $newStatus = (string) $oldRow['status'];
        if (isset($input['status'])) {
            $newStatus = (string) $input['status'];
            if (is_numeric($newStatus)) {
                $stRes = $pdo->prepare("SELECT status_name FROM inquiry_statuses WHERE id = ?");
                $stRes->execute([$newStatus]);
                $foundName = $stRes->fetchColumn();
                if ($foundName) {
                    $newStatus = (string) $foundName;
                    if ($newStatus === 'New Lead') {
                        $check = $pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE status = 'New Lead'");
                        $check->execute();
                        if ((int) $check->fetchColumn() === 0)
                            $newStatus = 'New';
                    }
                }
            }
        }

        $displayNo = normalizeInquiryNo((string) $oldRow['inquiry_no'], $id);
        $inquiryUrl = BASE_URL . 'pages/inquiries.php#row-' . $id;

        if ($newAssigned && $newAssigned !== $userId && $newAssigned !== (int) $oldRow['assigned_to']) {
            pushNotification($pdo, $newAssigned, 'Inquiry Assigned', "$displayNo assigned to you", 'Inquiry Assigned', 'inquiry', $id, $inquiryUrl, $userId);
        }
        if ($newAssigned && $newAssigned !== $userId && $newStatus !== $oldRow['status']) {
            pushNotification($pdo, $newAssigned, 'Inquiry Status Updated', "$displayNo moved to $newStatus", 'System', 'inquiry', $id, $inquiryUrl, $userId);
        }

        apiJson(200, 'Inquiry updated', new stdClass(), 200);
    }

    if ($action === 'update_status') {
        apiRequirePermission($pdo, $user, 'inquiries', 'edit');

        $id = (int) ($input['id'] ?? ($_GET['id'] ?? 0));
        $status = trim((string) ($input['status'] ?? ''));
        $lostReason = trim((string) ($input['reasonForLostStatus'] ?? $input['lost_reason'] ?? ''));

        if ($id <= 0)
            apiJson(400, 'Invalid id', new stdClass(), 400);
        if ($status === '')
            apiJson(400, 'Status is required', new stdClass(), 400);

        // Fetch current state
        $oldInq = $pdo->prepare("SELECT inquiry_no, assigned_to, status FROM inquiries WHERE id = ?");
        $oldInq->execute([$id]);
        $oldRow = $oldInq->fetch(PDO::FETCH_ASSOC);
        if (!$oldRow)
            apiJson(404, 'Inquiry not found', new stdClass(), 404);

        // Resolve status ID to name
        if (is_numeric($status)) {
            $stRes = $pdo->prepare("SELECT status_name FROM inquiry_statuses WHERE id = ?");
            $stRes->execute([$status]);
            $foundName = $stRes->fetchColumn();
            if ($foundName) {
                $status = (string) $foundName;
                if ($status === 'New Lead') {
                    $check = $pdo->prepare("SELECT COUNT(*) FROM inquiries WHERE status = 'New Lead'");
                    $check->execute();
                    if ((int) $check->fetchColumn() === 0)
                        $status = 'New';
                }
            }
        }

        $sql = "UPDATE inquiries SET status = ?, lost_reason = ? WHERE id = ?";
        $params = [$status, $lostReason, $id];

        // Role-based visibility
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin') {
            // No restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int) ($user['dealer_id'] ?? 0);
            $sql .= " AND (assigned_to = ? OR dealer_id = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
        } else {
            // sales_executive, support, etc.
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $pdo->prepare($sql)->execute($params);

        // Activity log
        $act = $pdo->prepare("INSERT INTO inquiry_activities (inquiry_id, activity_type, old_value, new_value, description, done_by) VALUES (?, 'Status Update', ?, ?, ?, ?)");
        $act->execute([$id, (string) $oldRow['status'], $status, 'Status updated via fast-update API', $userId]);

        // Notification if status changed
        if ($status !== $oldRow['status'] && $oldRow['assigned_to'] > 0 && $oldRow['assigned_to'] !== $userId) {
            $displayNo = normalizeInquiryNo((string) $oldRow['inquiry_no'], $id);
            $inquiryUrl = BASE_URL . 'pages/inquiries.php#row-' . $id;
            pushNotification($pdo, (int) $oldRow['assigned_to'], 'Inquiry Status Updated', "$displayNo moved to $status", 'System', 'inquiry', $id, $inquiryUrl, $userId);
        }

        apiJson(200, 'Status updated', ['id' => $id, 'status' => $status], 200);
    }

    if ($action === 'delete') {
        apiRequirePermission($pdo, $user, 'inquiries', 'delete');

        $id = (int) ($input['id'] ?? ($_GET['id'] ?? 0));
        if ($id <= 0)
            apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "UPDATE inquiries SET is_active = 0 WHERE id = ?";
        $params = [$id];

        // Role-based visibility
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin') {
            // No restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int) ($user['dealer_id'] ?? 0);
            $sql .= " AND (assigned_to = ? OR dealer_id = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
        } else {
            // sales_executive, support, etc.
            $sql .= " AND (assigned_to = ? OR created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
        }

        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() < 1)
            apiJson(404, 'Inquiry not found', new stdClass(), 404);

        apiJson(200, 'Inquiry deleted', new stdClass(), 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', ['error' => $e->getMessage()], 500);
}
