<?php
/**
 * Dowera API v1 — Visits (Master)
 * Supports: form-data file upload only
 */

require_once __DIR__ . '/_bootstrap.php';
apiRequireMethod('GET', 'POST');

$user = validateApiToken($pdo);
apiRequireAttendance($pdo, $user, 'visits');
apiRequirePermission($pdo, $user, 'visits', 'view');

function visitsInput(): array
{
    return $_POST; // important for form-data
}

/**
 * Save uploaded file (form-data only)
 */
function saveVisitPhoto($fileKey, $userId, $visitId)
{

    if (!isset($_FILES[$fileKey])) {
        return null;
    }

    if ($_FILES[$fileKey]['error'] !== UPLOAD_ERR_OK) {
        return null;
    }

    $uploadDir = __DIR__ . '/../../assets/uploads/visits/';

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    if (!file_exists($uploadDir . 'index.html')) {
        file_put_contents($uploadDir . 'index.html', '');
    }

    $tmpName = $_FILES[$fileKey]['tmp_name'];
    $originalName = $_FILES[$fileKey]['name'];
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    // Allow only images
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    if (!in_array($extension, $allowed)) {
        return null;
    }

    $fileName = 'visit_' . $visitId . '_' . $userId . '_' . time() . '.' . $extension;
    $filePath = $uploadDir . $fileName;

    if (move_uploaded_file($tmpName, $filePath)) {
        return $fileName;
    }

    return null;
}
$action = (string) ((visitsInput()['action'] ?? null) ?? ($_GET['action'] ?? 'list'));
$roleSlug = (string) ($user['role_slug'] ?? '');

$userId = (int) $user['id'];

try {

    /* =====================================================
       START VISIT (NO ID REQUIRED)
    ======================================================*/


    /* =====================================================
   LIST VISITS WITH OPTIONAL DATE FILTER
   (Response format unchanged)
=====================================================*/
    if ($action === 'list') {

        $fromDate = $_GET['from_date'] ?? $_POST['from_date'] ?? '';
        $toDate = $_GET['to_date'] ?? $_POST['to_date'] ?? '';
        $type = $_GET['type'] ?? $_POST['type'] ?? '';
        $page = max(1, (int) ($_GET['page'] ?? $_POST['page'] ?? 1));
        $perPage = (int) ($_GET['per_page'] ?? $_POST['per_page'] ?? 20);

        if ($perPage < 1)
            $perPage = 20;
        if ($perPage > 50)
            $perPage = 50;
        $offset = ($page - 1) * $perPage;

        if ($roleSlug === 'super_admin' || $roleSlug === 'admin' || apiCan($pdo, $user, 'visits', 'view_all')) {
            $where = "WHERE 1=1";
            $params = [];
        } else {
            $where = "WHERE v.created_by = ?";
            $params = [$userId];
        }

        // Apply type filter
        if (!empty($type)) {
            if (!in_array($type, ['inquiry', 'customer'])) {
                apiJson(400, 'Invalid type. Use "inquiry" or "customer"', new stdClass(), 400);
            }
            $where .= " AND v.type = ?";
            $params[] = $type;
        }

        // Apply date filter only if both provided
        if (!empty($fromDate) && !empty($toDate)) {

            // Validate YYYY-MM-DD
            if (
                !preg_match("/^\d{4}-\d{2}-\d{2}$/", $fromDate) ||
                !preg_match("/^\d{4}-\d{2}-\d{2}$/", $toDate)
            ) {
                apiJson(400, 'Invalid date format. Use YYYY-MM-DD', new stdClass(), 400);
            }

            $where .= " AND DATE(v.visit_start_date) BETWEEN ? AND ?";
            $params[] = $fromDate;
            $params[] = $toDate;
        }

        // Get total count
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM visits v $where");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $pdo->prepare("
        SELECT v.*,
               i.inquiry_no, i.lead_type,
               COALESCE(
                   CASE
                       WHEN i.lead_type='Dealer' THEN d.dealer_name
                       WHEN i.lead_type='Architect' THEN a.architect_name
                       WHEN i.lead_type='Customer' THEN c.customer_name
                       ELSE i.basic_customer_name
                   END,
                   'Direct'
               ) AS lead_name,
               cust.customer_name, cust.customer_code, cust.contact_person, cust.phone, cust.email
        FROM visits v
        LEFT JOIN inquiries i ON v.inquiry_id = i.id
        LEFT JOIN dealers d ON i.dealer_id = d.id
        LEFT JOIN architects a ON i.architect_id = a.id
        LEFT JOIN customers c ON i.customer_id = c.id
        LEFT JOIN customers cust ON v.customer_id = cust.id
        $where
        ORDER BY v.id DESC
        LIMIT $perPage OFFSET $offset
    ");

        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $history = [];

        foreach ($rows as $r) {
            $history[] = [
                'id' => (int) $r['id'],
                'type' => $r['type'],
                'inquiry_id' => (int) $r['inquiry_id'],
                'customer_id' => (int) $r['customer_id'],
                'inquiry_no' => (string) ($r['inquiry_no'] ?? ''),
                'customer_name' => (string) ($r['customer_name'] ?? ''),
                'customer_code' => (string) ($r['customer_code'] ?? ''),
                'contact_person' => (string) ($r['contact_person'] ?? ''),
                'phone' => (string) ($r['phone'] ?? ''),
                'email' => (string) ($r['email'] ?? ''),
                'lead_name' => (string) ($r['lead_name'] ?? ''),
                'lead_type' => (string) ($r['lead_type'] ?? ''),
                'visit_contact_person' => (string) ($r['visit_contact_person'] ?? ''),
                'visit_start_date' => $r['visit_start_date'],
                'visit_start_remark' => (string) ($r['visit_start_remark'] ?? ''),
                'visit_stop_date' => $r['visit_stop_date'],
                'visit_stop_remark' => (string) ($r['visit_stop_remark'] ?? ''),
                'visit_start_latitude' => $r['visit_start_latitude'],
                'visit_start_longitude' => $r['visit_start_longitude'],
                'visit_start_address' => $r['visit_start_address'],
                'visit_stop_latitude' => $r['visit_stop_latitude'],
                'visit_stop_longitude' => $r['visit_stop_longitude'],
                'visit_stop_address' => $r['visit_stop_address'],
                'start_image' => !empty($r['start_image'])
                    ? BASE_URL . 'assets/uploads/visits/' . $r['start_image']
                    : null,
                'stop_image' => !empty($r['stop_image'])
                    ? BASE_URL . 'assets/uploads/visits/' . $r['stop_image']
                    : null,
                'status' => $r['status']
            ];
        }

        apiJson(200, 'Visit history', [
            'history' => $history,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => ceil($total / $perPage),
            ]
        ], 200);
    }
    if ($action === 'start') {

        apiRequirePermission($pdo, $user, 'visits', 'add');

        $now = date('Y-m-d H:i:s');

        $type = $_POST['type'] ?? 'inquiry';
        $inquiryId = (int) ($_POST['inquiry_id'] ?? 0);
        $customerId = (int) ($_POST['customer_id'] ?? 0);

        if (!in_array($type, ['inquiry', 'customer']))
            apiJson(400, 'Invalid type', new stdClass(), 400);

        if ($type === 'inquiry' && $inquiryId <= 0)
            apiJson(400, 'Inquiry ID required', new stdClass(), 400);

        if ($type === 'customer' && $customerId <= 0)
            apiJson(400, 'Customer ID required', new stdClass(), 400);

        $remarks = trim($_POST['remarks'] ?? '');
        $latitude = $_POST['latitude'] ?? '';
        $longitude = $_POST['longitude'] ?? '';
        $address = $_POST['address'] ?? '';
        $remark = $_POST['remark'] ?? '';
        $visitContactPerson = trim($_POST['visit_contact_person'] ?? '');
        $addFollowup = (int) ($_POST['add_followup'] ?? 0);

        // Validate visit_contact_person is required
        if (empty($visitContactPerson)) {
            apiJson(400, 'Visit contact person is required', new stdClass(), 400);
        }

        // Insert visit first
        $stmt = $pdo->prepare("
            INSERT INTO visits
            (type,inquiry_id,customer_id,remarks,visit_contact_person,
             visit_start_date,visit_start_latitude,visit_start_longitude,
             visit_start_address,visit_start_remark,
             start_image,visited_by,status,created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,NULL,?,'In Progress',?)
        ");

        $stmt->execute([
            $type,
            $type === 'inquiry' ? $inquiryId : null,
            $type === 'customer' ? $customerId : null,
            sanitize($remarks),
            sanitize($visitContactPerson),
            $now,
            $latitude,
            $longitude,
            sanitize($address),
            sanitize($remark),
            $userId,
            $userId
        ]);

        $newId = $pdo->lastInsertId();

        // Save image
        $startImagePath = saveVisitPhoto('start_image', $userId, $newId);

        if ($startImagePath) {
            $pdo->prepare("UPDATE visits SET start_image=? WHERE id=?")
                ->execute([$startImagePath, $newId]);
        }

        // Add followup if requested
        if ($addFollowup == 1) {
            if ($type === 'inquiry' && $inquiryId > 0) {

                $fStmt = $pdo->prepare("
                    INSERT INTO followups
                    (type, inquiry_id, followup_date, followup_time, followup_type, remarks, status, created_by)
                    VALUES ('inquiry', ?, ?, ?, '', ?, 'Completed', ?)
                ");
                $fStmt->execute([$inquiryId, date('Y-m-d'), date('H:i:s'), 'Visit started: ' . sanitize($remarks), $userId]);
            } elseif ($type === 'customer' && $customerId > 0) {
                $fStmt = $pdo->prepare("
                    INSERT INTO followups
                    (type, customer_id, followup_date, followup_time, followup_type, remarks, status, created_by)
                    VALUES ('customer', ?, ?, ?, '', ?, 'Completed', ?)
                ");
                $fStmt->execute([$customerId, date('Y-m-d'), date('H:i:s'), 'Visit started: ' . sanitize($remarks), $userId]);
            }
        }

        apiJson(200, 'Visit started', [
            'id' => $newId,
            'visit_start_date' => $now,
            'start_image' => $startImagePath
                ? BASE_URL . 'assets/uploads/visits/' . $startImagePath
                : null
        ], 200);
    }

    /* =====================================================
       END VISIT (ID REQUIRED)
    ======================================================*/
    if ($action === 'end') {

        apiRequirePermission($pdo, $user, 'visits', 'add');

        $id = (int) ($_POST['id'] ?? 0);

        if ($id <= 0)
            apiJson(400, 'Visit ID required', new stdClass(), 400);

        $check = $pdo->prepare("SELECT visit_start_date, type, inquiry_id, customer_id, remarks FROM visits WHERE id=? AND created_by=?");
        $check->execute([$id, $userId]);
        $visit = $check->fetch(PDO::FETCH_ASSOC);

        if (!$visit)
            apiJson(404, 'Visit not found', new stdClass(), 404);

        if (empty($visit['visit_start_date']))
            apiJson(400, 'Visit not started yet', new stdClass(), 400);

        $now = date('Y-m-d H:i:s');

        $latitude = $_POST['latitude'] ?? '';
        $longitude = $_POST['longitude'] ?? '';
        $address = $_POST['address'] ?? '';
        $remark = $_POST['remark'] ?? '';
        $addFollowup = (int) ($_POST['add_followup'] ?? 0);

        $stopImagePath = saveVisitPhoto('stop_image', $userId, $id);

        $stmt = $pdo->prepare("
            UPDATE visits SET
                visit_stop_date=?,
                visit_stop_latitude=?,
                visit_stop_longitude=?,
                visit_stop_address=?,
                visit_stop_remark=?,
                stop_image=?,
                status='Completed'
            WHERE id=? AND created_by=?
        ");

        $stmt->execute([
            $now,
            $latitude,
            $longitude,
            sanitize($address),
            sanitize($remark),
            $stopImagePath,
            $id,
            $userId
        ]);

        // Add followup if requested
        if ($addFollowup == 1) {
            $visitType = $visit['type'];
            $visitInquiryId = (int) $visit['inquiry_id'];
            $visitCustomerId = (int) $visit['customer_id'];
            $visitRemarks = $visit['remarks'];

            if ($visitType === 'inquiry' && $visitInquiryId > 0) {
                $fStmt = $pdo->prepare("
                    INSERT INTO followups
                    (type, inquiry_id, followup_date, followup_time, followup_type, remarks, status, created_by)
                    VALUES ('inquiry', ?, ?, ?, 'Site Visit', ?, 'Completed', ?)
                ");
                $fStmt->execute([$visitInquiryId, date('Y-m-d'), date('H:i:s'), 'Visit ended: ' . sanitize($visitRemarks), $userId]);
            } elseif ($visitType === 'customer' && $visitCustomerId > 0) {
                $fStmt = $pdo->prepare("
                    INSERT INTO followups
                    (type, customer_id, followup_date, followup_time, followup_type, remarks, status, created_by)
                    VALUES ('customer', ?, ?, ?, 'Site Visit', ?, 'Completed', ?)
                ");
                $fStmt->execute([$visitCustomerId, date('Y-m-d'), date('H:i:s'), 'Visit ended: ' . sanitize($visitRemarks), $userId]);
            }
        }

        // Duration calculation
        $startTime = new DateTime($visit['visit_start_date']);
        $endTime = new DateTime($now);
        $interval = $startTime->diff($endTime);
        $duration = $interval->format('%H:%I:%S');

        apiJson(200, 'Visit ended', [
            'id' => $id,
            'visit_stop_date' => $now,
            'visit_duration' => $duration,
            'stop_image' => $stopImagePath
                ? BASE_URL . 'assets/uploads/visits/' . $stopImagePath
                : null
        ], 200);
    }

    /* =====================================================
       DELETE VISIT
    ======================================================*/
    if ($action === 'delete') {

        apiRequirePermission($pdo, $user, 'visits', 'delete');

        $id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);

        if ($id <= 0)
            apiJson(400, 'Visit ID required', new stdClass(), 400);

        $stmt = $pdo->prepare("DELETE FROM visits WHERE id=? AND created_by=?");
        $stmt->execute([$id, $userId]);

        if ($stmt->rowCount() < 1)
            apiJson(404, 'Visit not found', new stdClass(), 404);

        apiJson(200, 'Visit deleted', new stdClass(), 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', ['error' => $e->getMessage()], 500);
}