<?php
/**
 * Dowera API v1 — Inquiry Sources (Master)
 * Methods: GET, POST
 * Requires: Authorization: Bearer <token>
 *
 * GET actions:
 * - action=list (default) : ?q=&page=1&per_page=20&active=1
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

// Require attendance check before accessing any module
apiRequireAttendance($pdo, $user, 'sources');

apiRequirePermission($pdo, $user, 'sources', 'view');

function sourcesInput(): array {
    return apiRequestData();
}

function sourcesRow(array $r): array {
    return [
        'id' => (int)($r['id'] ?? 0),
        'source_name' => (string)($r['source_name'] ?? ''),
        'description' => (string)($r['description'] ?? ''),
        'used_count' => (int)($r['used_count'] ?? 0),
        'is_active' => (int)($r['is_active'] ?? 0) === 1,
        'created_at' => (string)($r['created_at'] ?? ''),
    ];
}

$action = (string)((sourcesInput()['action'] ?? null) ?? ($_GET['action'] ?? 'list'));

try {
    if ($action === 'get') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $stmt = $pdo->prepare("
            SELECT s.*, COALESCE(x.used_count, 0) AS used_count
            FROM inquiry_sources s
            LEFT JOIN (
                SELECT source_id, COUNT(*) AS used_count
                FROM inquiries
                WHERE source_id IS NOT NULL
                GROUP BY source_id
            ) x ON x.source_id = s.id
            WHERE s.id = ?
        ");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) apiJson(404, 'Inquiry Source not found', new stdClass(), 404);

        apiJson(200, 'OK', sourcesRow($row), 200);
    }

    if ($action === 'list') {
        $in = sourcesInput();
        $q = trim((string)($in['q'] ?? $_GET['q'] ?? ''));
        $active = (string)($in['active'] ?? $_GET['active'] ?? '1');
        if ($active === '') $active = '1';
        $page = max(1, (int)($in['page'] ?? $_GET['page'] ?? 1));
        $perPage = (int)($in['per_page'] ?? $_GET['per_page'] ?? 20);

        if ($perPage < 1) $perPage = 20;
        if ($perPage > 50) $perPage = 50;
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];

        if ($q !== '') {
            $where[] = "(source_name LIKE ? OR description LIKE ?)";
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }

        if ($active === '1' || $active === '0') {
            $where[] = "is_active = ?";
            $params[] = (int)$active;
        }

        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $countSt = $pdo->prepare("SELECT COUNT(*) FROM inquiry_sources $whereSql");
        $countSt->execute($params);
        $total = (int)$countSt->fetchColumn();

        $listSt = $pdo->prepare("
            SELECT s.*, COALESCE(x.used_count, 0) AS used_count
            FROM inquiry_sources s
            LEFT JOIN (
                SELECT source_id, COUNT(*) AS used_count
                FROM inquiries
                WHERE source_id IS NOT NULL
                GROUP BY source_id
            ) x ON x.source_id = s.id
            $whereSql
            ORDER BY s.is_active DESC, s.source_name ASC
            LIMIT $perPage OFFSET $offset
        ");
        $listSt->execute($params);
        $rows = $listSt->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map('sourcesRow', $rows);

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
        apiRequirePermission($pdo, $user, 'sources', 'add');
        $in = sourcesInput();
        $name = sanitize(trim((string)($in['source_name'] ?? '')));
        $desc = sanitize(trim((string)($in['description'] ?? '')));

        if ($name === '') apiJson(400, 'Inquiry Source name is required', new stdClass(), 400);

        // Duplicate check
        $dup = $pdo->prepare("SELECT id FROM inquiry_sources WHERE LOWER(source_name) = LOWER(?) LIMIT 1");
        $dup->execute([$name]);
        if ($dup->fetchColumn()) apiJson(400, 'Inquiry Source name already exists', new stdClass(), 400);

        $stmt = $pdo->prepare("INSERT INTO inquiry_sources (source_name, description, is_active) VALUES (?, ?, 1)");
        $stmt->execute([$name, $desc]);

        apiJson(200, 'Inquiry Source created', ['id' => (int)$pdo->lastInsertId()], 200);
    }

    if ($action === 'update') {
        apiRequirePermission($pdo, $user, 'sources', 'edit');
        $in = sourcesInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        $set = [];
        $params = [];

        if (array_key_exists('source_name', $in)) {
            $name = sanitize(trim((string)$in['source_name']));
            if ($name === '') apiJson(400, 'Inquiry Source name is required', new stdClass(), 400);

            // Duplicate check
            $dup = $pdo->prepare("SELECT id FROM inquiry_sources WHERE LOWER(source_name) = LOWER(?) AND id <> ? LIMIT 1");
            $dup->execute([$name, $id]);
            if ($dup->fetchColumn()) apiJson(400, 'Inquiry Source name already exists', new stdClass(), 400);

            $set[] = "source_name=?";
            $params[] = $name;
        }

        if (array_key_exists('description', $in)) {
            $set[] = "description=?";
            $params[] = sanitize(trim((string)$in['description']));
        }

        if (array_key_exists('is_active', $in)) {
            $set[] = "is_active=?";
            $params[] = (int)$in['is_active'] ? 1 : 0;
        }

        if (count($set) < 1) apiJson(400, 'No fields to update', new stdClass(), 400);

        $params[] = $id;
        $stmt = $pdo->prepare("UPDATE inquiry_sources SET " . implode(", ", $set) . " WHERE id=?");
        $stmt->execute($params);

        if ($stmt->rowCount() < 1) {
            // Check if exists
            $check = $pdo->prepare("SELECT id FROM inquiry_sources WHERE id=?");
            $check->execute([$id]);
            if (!$check->fetch()) apiJson(404, 'Inquiry Source not found', new stdClass(), 404);
        }

        apiJson(200, 'Inquiry Source updated', new stdClass(), 200);
    }

    if ($action === 'delete') {
        apiRequirePermission($pdo, $user, 'sources', 'delete');
        $in = sourcesInput();
        $id = (int)($in['id'] ?? ($_POST['id'] ?? $_GET['id'] ?? 0));
        if ($id <= 0) apiJson(400, 'Invalid id', new stdClass(), 400);

        // Soft delete consistent with pages/sources.php
        $stmt = $pdo->prepare("UPDATE inquiry_sources SET is_active=0 WHERE id=?");
        $stmt->execute([$id]);

        if ($stmt->rowCount() < 1) {
            $check = $pdo->prepare("SELECT id FROM inquiry_sources WHERE id=?");
            $check->execute([$id]);
            if (!$check->fetch()) apiJson(404, 'Inquiry Source not found', new stdClass(), 404);
        }

        apiJson(200, 'Inquiry Source deleted (deactivated)', new stdClass(), 200);
    }

    apiJson(400, 'Unknown action', new stdClass(), 400);

} catch (Throwable $e) {
    apiJson(500, 'Internal Server Error', new stdClass(), 500);
}
