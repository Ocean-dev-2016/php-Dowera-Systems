<?php
/**
 * Dowera API v1 — Follow-ups (Master)
 * Methods: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=list (default) : ?q=&type=inquiry|customer&inquiry_id=&customer_id=&status=&workflow_status=&followup_status_id=&from_date=&to_date=&page=1&per_page=20
 * - action=get&id=123
 *
 * POST actions:
 * - action=create (requires: type=inquiry|customer, inquiry_id or customer_id)
 * - action=update&id=123
 * - action=delete&id=123
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);

// Require attendance check
apiRequireAttendance($pdo, $user, 'followups');

apiRequirePermission($pdo, $user, 'followups', 'view');

function followupsInput(): array {
    return apiRequestData();
}

function followupsRow(array $r): array {
    return [
        'id'                 => (int)($r['id'] ?? 0),
        'type'               => (string)($r['type'] ?? 'inquiry'),
        'inquiry_id'         => (int)($r['inquiry_id'] ?? 0),
        'customer_id'        => (int)($r['customer_id'] ?? 0),
        'inquiry_no'         => (string)($r['inquiry_no'] ?? ''),
        'customer_name'      => (string)($r['customer_name'] ?? ''),
        'customer_code'      => (string)($r['customer_code'] ?? ''),
        'contact_person'     => (string)($r['contact_person'] ?? ''),
        'phone'              => (string)($r['phone'] ?? ''),
        'email'              => (string)($r['email'] ?? ''),
        'lead_name'          => (string)($r['lead_name'] ?? ''),
        'lead_type'          => (string)($r['lead_type'] ?? ''),
        'followup_date'      => (string)($r['followup_date'] ?? ''),
        'followup_time'      => (string)($r['followup_time'] ?? ''),
        'followup_type'      => (string)($r['followup_type'] ?? 'Call'),
        'remarks'            => (string)($r['remarks'] ?? ''),
        'outcome'            => (string)($r['outcome'] ?? ''),
        'followup_status_id' => (int)($r['followup_status_id'] ?? 0),
        'followup_status_name' => (string)($r['followup_status_name'] ?? ''),
        'followup_status_color1' => (string)($r['followup_status_color1'] ?? ''),
        'followup_status_color2' => (string)($r['followup_status_color2'] ?? ''),
        'followup_status_text_color' => (string)($r['followup_status_text_color'] ?? ''),
        'status'             => (string)($r['status'] ?? 'Scheduled'),
        'next_followup_date' => (string)($r['next_followup_date'] ?? ''),
        'next_followup_time' => (string)($r['next_followup_time'] ?? ''),
        'done_by'            => (int)($r['done_by'] ?? 0),
        'done_by_name'       => (string)($r['done_by_name'] ?? ''),
        'created_by'         => (int)($r['created_by'] ?? 0),
        'created_by_name'    => (string)($r['created_by_name'] ?? ''),
        'created_at'         => (string)($r['created_at'] ?? ''),
    ];
}

/**
 * Sync inquiries.next_followup_date
 */
function apiSyncInquiryNextFollowup(PDO $pdo, int $inquiryId): void {
    $stmt = $pdo->prepare("
        SELECT followup_date
        FROM followups
        WHERE inquiry_id = ? AND status IN ('Scheduled','Rescheduled')
        ORDER BY followup_date ASC, COALESCE(followup_time, '23:59:59') ASC
        LIMIT 1
    ");
    $stmt->execute([$inquiryId]);
    $nextDate = $stmt->fetchColumn() ?: null;
    $up = $pdo->prepare("UPDATE inquiries SET next_followup_date = ? WHERE id = ?");
    $up->execute([$nextDate, $inquiryId]);
}

/**
 * Get context for notifications
 */
function apiGetInquiryNotifContext(PDO $pdo, int $inquiryId): ?array {
    $st = $pdo->prepare("
        SELECT
            i.id,
            i.inquiry_no,
            i.assigned_to,
            COALESCE(
                CASE
                    WHEN i.lead_type='Dealer' THEN d.dealer_name
                    WHEN i.lead_type='Architect' THEN a.architect_name
                    WHEN i.lead_type='Customer' THEN c.customer_name
                    ELSE i.basic_customer_name
                END,
                'Direct'
            ) AS lead_name
        FROM inquiries i
        LEFT JOIN dealers d ON i.dealer_id = d.id
        LEFT JOIN architects a ON i.architect_id = a.id
        LEFT JOIN customers c ON i.customer_id = c.id
        WHERE i.id = ?
        LIMIT 1
    ");
    $st->execute([$inquiryId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

$action = (string)((followupsInput()['action'] ?? null) ?? ($_GET['action'] ?? 'list'));
$roleSlug = (string)($user['role_slug'] ?? '');
$userId = (int)($user['id'] ?? 0);

try {
    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? (followupsInput()['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $sql = "
            SELECT f.*,
                   i.inquiry_no, i.lead_type,
                   (CASE
                        WHEN f.type = 'inquiry' THEN
                            COALESCE(
                                CASE
                                    WHEN i.lead_type='Dealer' THEN d.dealer_name
                                    WHEN i.lead_type='Architect' THEN a.architect_name
                                    WHEN i.lead_type='Customer' THEN c.customer_name
                                    ELSE i.basic_customer_name
                                END,
                                'Inquiry'
                            )
                        WHEN f.type = 'customer' THEN
                            COALESCE(NULLIF(cust.customer_name, ''), cust.contact_person, 'Customer')
                        ELSE 'Direct'
                   END) AS lead_name,
                   cust.customer_name, cust.customer_code, cust.contact_person, cust.phone, cust.email,
                   fs.status_name AS followup_status_name, fs.color1 AS followup_status_color1, fs.color2 AS followup_status_color2, fs.text_color AS followup_status_text_color,
                   done.name AS done_by_name, cre.name AS created_by_name
            FROM followups f
            LEFT JOIN inquiries i ON f.inquiry_id = i.id
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN customers cust ON f.customer_id = cust.id
            LEFT JOIN inquiry_statuses fs ON fs.id = f.followup_status_id
            LEFT JOIN users done ON done.id = f.done_by
            LEFT JOIN users cre ON cre.id = f.created_by
            WHERE f.id = ?
        ";
        $params = [$id];

        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'followups', 'view_all')) {
            // No restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int)($user['dealer_id'] ?? 0);
            $sql .= " AND (i.assigned_to = ? OR i.dealer_id = ? OR cust.assigned_to = ? OR f.created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
            $params[] = $userId;
        } else {
            // sales_executive, user, support, etc.
            $sql .= " AND (i.assigned_to = ? OR cust.assigned_to = ? OR f.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
            $params[] = $userId;
        }
        $sql .= " AND (i.is_active = 1 OR f.type = 'customer')";

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) apiJson(404, 'Follow-up not found', new stdClass(), 404);

        apiJson(200, 'OK', followupsRow($row), 200);
    }

    if ($action === 'list') {
        $in = followupsInput();
        $q = trim((string)($in['q'] ?? $_GET['q'] ?? ''));
        $type = trim((string)($in['type'] ?? $_GET['type'] ?? ''));
        $inquiryId = (int)($in['inquiry_id'] ?? $_GET['inquiry_id'] ?? 0);
        $customerId = (int)($in['customer_id'] ?? $_GET['customer_id'] ?? 0);
        $status    = trim((string)($in['workflow_status'] ?? $in['status'] ?? $_GET['workflow_status'] ?? $_GET['status'] ?? ''));
        $fStatusId = (int)($in['followup_status_id'] ?? $_GET['followup_status_id'] ?? 0);
        $fromDate  = trim((string)($in['from_date'] ?? $in['from'] ?? $_GET['from_date'] ?? $_GET['from'] ?? ''));
        $toDate    = trim((string)($in['to_date'] ?? $in['to'] ?? $_GET['to_date'] ?? $_GET['to'] ?? ''));
        $page      = max(1, (int)($in['page'] ?? $_GET['page'] ?? 1));
        $perPage   = (int)($in['per_page'] ?? $_GET['per_page'] ?? 20);

        if ($perPage < 1) $perPage = 20;
        if ($perPage > 50) $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $where = ["(i.is_active = 1 OR f.type = 'customer')"];
        $params = [];

        // Role-based visibility
        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'followups', 'view_all')) {
            // No extra restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int)($user['dealer_id'] ?? 0);
            $where[] = "(i.assigned_to = ? OR i.dealer_id = ? OR cust.assigned_to = ? OR f.created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
            $params[] = $userId;
        } else {
            // sales_executive, user, support, etc.
            $where[] = "(i.assigned_to = ? OR cust.assigned_to = ? OR f.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
            $params[] = $userId;
        }

        if ($type !== '') {
            if (!in_array($type, ['inquiry', 'customer'])) {
                apiJson(400, 'Invalid type. Use "inquiry" or "customer"', new stdClass(), 400);
            }
            $where[] = "f.type = ?";
            $params[] = $type;
        }

        if ($q !== '') {
            $where[] = "(f.remarks LIKE ? OR f.outcome LIKE ? OR
                        i.inquiry_no LIKE ? OR
                        cust.customer_name LIKE ? OR
                        cust.contact_person LIKE ? OR
                        COALESCE(CASE WHEN i.lead_type='Dealer' THEN d.dealer_name WHEN i.lead_type='Architect' THEN a.architect_name WHEN i.lead_type='Customer' THEN c.customer_name ELSE i.basic_customer_name END, '') LIKE ?)";
            $qParam = '%' . $q . '%';
            $params[] = $qParam;
            $params[] = $qParam;
            $params[] = $qParam;
            $params[] = $qParam;
            $params[] = $qParam;
            $params[] = $qParam;
        }

        if ($inquiryId > 0) {
            $where[] = "f.inquiry_id = ?";
            $params[] = $inquiryId;
        }
        if ($customerId > 0) {
            $where[] = "f.customer_id = ?";
            $params[] = $customerId;
        }
        if ($status !== '') {
            $where[] = "f.status = ?";
            $params[] = $status;
        }
        if ($fStatusId > 0) {
            $where[] = "f.followup_status_id = ?";
            $params[] = $fStatusId;
        }
        if ($fromDate !== '') {
            $where[] = "f.followup_date >= ?";
            $params[] = $fromDate;
        }
        if ($toDate !== '') {
            $where[] = "f.followup_date <= ?";
            $params[] = $toDate;
        }

        $whereSql = "WHERE " . implode(' AND ', $where);

        $countSt = $pdo->prepare("
            SELECT COUNT(*)
            FROM followups f
            LEFT JOIN inquiries i ON f.inquiry_id = i.id
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN customers cust ON f.customer_id = cust.id
            $whereSql
        ");
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $listSt = $pdo->prepare("
            SELECT f.*,
                   i.inquiry_no, i.lead_type,
                   (CASE
                        WHEN f.type = 'inquiry' THEN
                            COALESCE(
                                CASE
                                    WHEN i.lead_type='Dealer' THEN d.dealer_name
                                    WHEN i.lead_type='Architect' THEN a.architect_name
                                    WHEN i.lead_type='Customer' THEN c.customer_name
                                    ELSE i.basic_customer_name
                                END,
                                'Inquiry'
                            )
                        WHEN f.type = 'customer' THEN
                            COALESCE(NULLIF(cust.customer_name, ''), cust.contact_person, 'Customer')
                        ELSE 'Direct'
                   END) AS lead_name,
                   cust.customer_name, cust.customer_code, cust.contact_person, cust.phone, cust.email,
                   fs.status_name AS followup_status_name, fs.color1 AS followup_status_color1, fs.color2 AS followup_status_color2, fs.text_color AS followup_status_text_color,
                   done.name AS done_by_name, cre.name AS created_by_name
            FROM followups f
            LEFT JOIN inquiries i ON f.inquiry_id = i.id
            LEFT JOIN dealers d ON i.dealer_id = d.id
            LEFT JOIN architects a ON i.architect_id = a.id
            LEFT JOIN customers c ON i.customer_id = c.id
            LEFT JOIN customers cust ON f.customer_id = cust.id
            LEFT JOIN inquiry_statuses fs ON fs.id = f.followup_status_id
            LEFT JOIN users done ON done.id = f.done_by
            LEFT JOIN users cre ON cre.id = f.created_by
            $whereSql
            ORDER BY f.id DESC
            LIMIT $perPage OFFSET $offset
        ");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map('followupsRow', $rows);

        apiJson(200, count($items) > 0 ? 'Data fetched' : 'No data found', [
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
        apiRequirePermission($pdo, $user, 'followups', 'add');

        $in = followupsInput();
        $type = trim((string)($in['type'] ?? 'inquiry'));

        // Validate type
        if (!in_array($type, ['inquiry', 'customer'])) {
            apiJson(400, 'Invalid type. Use "inquiry" or "customer"', new stdClass(), 400);
        }

        $inquiryId = (int)($in['inquiry_id'] ?? 0);
        $customerId = (int)($in['customer_id'] ?? 0);
        $fDate     = trim((string)($in['followup_date'] ?? ''));

        // Validate based on type
        if ($type === 'inquiry') {
            if ($inquiryId <= 0) apiJson(400, 'Inquiry ID is required for inquiry type', new stdClass(), 400);
            $customerId = null;
        } else {
            if ($customerId <= 0) apiJson(400, 'Customer ID is required for customer type', new stdClass(), 400);
            $inquiryId = null;
        }

        if ($fDate === '') apiJson(400, 'Follow-up date is required', new stdClass(), 400);

        $fTime     = ($in['followup_time'] ?? null) ?: null;
        $fType     = trim((string)($in['followup_type'] ?? 'Call'));
        $remarks   = trim((string)($in['remarks'] ?? ''));
        $outcome   = trim((string)($in['outcome'] ?? ''));
        $status    = trim((string)($in['status'] ?? 'Scheduled'));
        $fStatusId = (int)($in['followup_status_id'] ?? 0) ?: null;
        $nextFDate = ($in['next_followup_date'] ?? null) ?: null;
        $nextFTime = ($in['next_followup_time'] ?? null) ?: null;
        $doneBy    = ($status === 'Completed') ? $userId : null;

        $stmt = $pdo->prepare("
            INSERT INTO followups
            (type, inquiry_id, customer_id, followup_date, followup_time, followup_type, remarks, outcome,
             followup_status_id, status, next_followup_date, next_followup_time, done_by, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $type, $inquiryId, $customerId, $fDate, $fTime, $fType, sanitize($remarks), sanitize($outcome),
            $fStatusId, $status, $nextFDate, $nextFTime, $doneBy, $userId
        ]);
        $newId = (int)$pdo->lastInsertId();

        // Activity log and sync only for inquiry type
        if ($type === 'inquiry' && $inquiryId > 0) {
            $act = $pdo->prepare("INSERT INTO inquiry_activities (inquiry_id, activity_type, new_value, description, done_by) VALUES (?, 'Follow-up', ?, ?, ?)");
            $act->execute([$inquiryId, $status, 'Follow-up added', $userId]);

            apiSyncInquiryNextFollowup($pdo, $inquiryId);

            // Notify assigned user
            $ctx = apiGetInquiryNotifContext($pdo, $inquiryId);
            if ($ctx && (int)$ctx['assigned_to'] > 0 && (int)$ctx['assigned_to'] !== $userId) {
                $inquiryNo = normalizeInquiryNo((string)$ctx['inquiry_no'], (int)$ctx['id']);
                $msg = $inquiryNo . ' follow-up scheduled on ' . $fDate . ' for ' . (string)$ctx['lead_name'];
                pushNotification($pdo, (int)$ctx['assigned_to'], 'Follow-up Reminder', $msg, 'Followup Reminder', 'followup', $newId, BASE_URL . 'pages/followups.php?inquiry_id=' . $inquiryId, $userId);
            }
        }

        apiJson(200, 'Follow-up created', ['id' => $newId], 200);
    }

    if ($action === 'update') {
        apiRequirePermission($pdo, $user, 'followups', 'edit');

        $in = followupsInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $old = $pdo->prepare("SELECT inquiry_id, customer_id, status, type FROM followups WHERE id = ?");
        $old->execute([$id]);
        $oldRow = $old->fetch(PDO::FETCH_ASSOC);
        if (!$oldRow) apiJson(404, 'Follow-up not found', new stdClass(), 404);

        $allowedFields = [
            'type', 'inquiry_id', 'customer_id', 'followup_date', 'followup_time', 'followup_type',
            'remarks', 'outcome', 'followup_status_id', 'status',
            'next_followup_date', 'next_followup_time'
        ];

        $set = [];
        $params = [];
        foreach ($allowedFields as $f) {
            if (array_key_exists($f, $in)) {
                $val = $in[$f];
                if ($f === 'type') {
                    if (!in_array($val, ['inquiry', 'customer'])) {
                        apiJson(400, 'Invalid type. Use "inquiry" or "customer"', new stdClass(), 400);
                    }
                    $set[] = "$f = ?";
                    $params[] = (string)$val;
                } elseif ($f === 'inquiry_id' || $f === 'customer_id' || $f === 'followup_status_id') {
                    $set[] = "$f = ?";
                    $params[] = ($val === '' || $val === null || (int)$val <= 0) ? null : (int)$val;
                } elseif (in_array($f, ['remarks', 'outcome'])) {
                    $set[] = "$f = ?";
                    $params[] = sanitize((string)$val);
                } else {
                    $set[] = "$f = ?";
                    $params[] = ($val === '' || $val === null) ? null : (string)$val;
                }
            }
        }

        if (empty($set)) apiJson(400, 'No fields to update', new stdClass(), 400);

        // Validate type and ID consistency
        $newType = (string)($in['type'] ?? $oldRow['type']);
        $newInquiryId = (int)($in['inquiry_id'] ?? $oldRow['inquiry_id']);
        $newCustomerId = (int)($in['customer_id'] ?? $oldRow['customer_id']);

        if ($newType === 'inquiry' && $newInquiryId <= 0) {
            apiJson(400, 'Inquiry ID is required for inquiry type', new stdClass(), 400);
        }
        if ($newType === 'customer' && $newCustomerId <= 0) {
            apiJson(400, 'Customer ID is required for customer type', new stdClass(), 400);
        }

        // Automatic done_by if completing
        if (isset($in['status']) && $in['status'] === 'Completed') {
            $set[] = "done_by = ?";
            $params[] = $userId;
        }

        // Role-based visibility for update
        $where = "WHERE f.id = ?";
        $params[] = $id;

        if ($roleSlug === 'super_admin' || $roleSlug === 'admin') {
            // No restriction
        } elseif ($roleSlug === 'dealer') {
            $dealerId = (int)($user['dealer_id'] ?? 0);
            $where .= " AND (i.assigned_to = ? OR i.dealer_id = ? OR cust.assigned_to = ? OR f.created_by = ?)";
            $params[] = $userId;
            $params[] = $dealerId;
            $params[] = $userId;
            $params[] = $userId;
        } else {
            $where .= " AND (i.assigned_to = ? OR cust.assigned_to = ? OR f.created_by = ?)";
            $params[] = $userId;
            $params[] = $userId;
            $params[] = $userId;
        }

        $pdo->prepare("UPDATE followups f LEFT JOIN inquiries i ON f.inquiry_id = i.id LEFT JOIN customers cust ON f.customer_id = cust.id SET " . implode(', ', array_map(fn($s) => "f.$s", $set)) . " $where")->execute($params);

        $newStatus = (string)($in['status'] ?? $oldRow['status']);

        // Log activity and sync only for inquiry type
        if ($newType === 'inquiry' && $newInquiryId > 0) {
            $act = $pdo->prepare("INSERT INTO inquiry_activities (inquiry_id, activity_type, old_value, new_value, description, done_by) VALUES (?, 'Follow-up', ?, ?, ?, ?)");
            $act->execute([$newInquiryId, (string)$oldRow['status'], $newStatus, 'Follow-up updated', $userId]);

            apiSyncInquiryNextFollowup($pdo, (int)$oldRow['inquiry_id']);
            if ($newInquiryId !== (int)$oldRow['inquiry_id']) {
                apiSyncInquiryNextFollowup($pdo, $newInquiryId);
            }

            // Notify
            $ctx = apiGetInquiryNotifContext($pdo, $newInquiryId);
            if ($ctx && (int)$ctx['assigned_to'] > 0 && (int)$ctx['assigned_to'] !== $userId) {
                $inquiryNo = normalizeInquiryNo((string)$ctx['inquiry_no'], (int)$ctx['id']);
                $msg = $inquiryNo . ' follow-up updated (' . $newStatus . ') for ' . (string)$ctx['lead_name'];
                pushNotification($pdo, (int)$ctx['assigned_to'], 'Follow-up Updated', $msg, 'Followup Reminder', 'followup', $id, BASE_URL . 'pages/followups.php?inquiry_id=' . $newInquiryId, $userId);
            }
        }

        apiJson(200, 'Follow-up updated', new stdClass(), 200);
    }

    if ($action === 'delete') {
        apiRequirePermission($pdo, $user, 'followups', 'delete');

        $in = followupsInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $st = $pdo->prepare("SELECT inquiry_id FROM followups WHERE id = ?");
        $st->execute([$id]);
        $inquiryId = $st->fetchColumn();

        if ($inquiryId || $oldRow['customer_id']) {
            $sql = "DELETE f FROM followups f LEFT JOIN inquiries i ON f.inquiry_id = i.id LEFT JOIN customers cust ON f.customer_id = cust.id WHERE f.id = ?";
            $params = [$id];

            if ($roleSlug === 'super_admin' || $roleSlug === 'admin') {
                // No restriction
            } elseif ($roleSlug === 'dealer') {
                $dealerId = (int)($user['dealer_id'] ?? 0);
                $sql .= " AND (i.assigned_to = ? OR i.dealer_id = ? OR cust.assigned_to = ? OR f.created_by = ?)";
                $params[] = $userId;
                $params[] = $dealerId;
                $params[] = $userId;
                $params[] = $userId;
            } else {
                $sql .= " AND (i.assigned_to = ? OR cust.assigned_to = ? OR f.created_by = ?)";
                $params[] = $userId;
                $params[] = $userId;
                $params[] = $userId;
            }

            $pdo->prepare($sql)->execute($params);
            apiSyncInquiryNextFollowup($pdo, (int)$inquiryId);
            apiJson(200, 'Follow-up deleted', new stdClass(), 200);
        } else {
            apiJson(404, 'Follow-up not found', new stdClass(), 404);
        }
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', ['error' => $e->getMessage()], 500);
}
