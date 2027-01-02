<?php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/functions.php';
checkLogin();

function parseGlassOrderHistoryLabel(string $raw): array {
    $raw = trim($raw);
    $out = [
        'status' => ($raw === '' ? '—' : $raw),
        'plant_date' => '',
        'plant_vendor' => '',
        'plant_est' => '',
        'plant_qty' => '',
        'site_date' => '',
        'site_vendor' => '',
        'site_est' => '',
        'site_qty' => '',
    ];
    if ($raw === '' || $raw === '—') {
        return $out;
    }
    $parts = array_values(array_filter(array_map('trim', explode('|', $raw)), static fn($p) => $p !== ''));
    if (!$parts) {
        return $out;
    }
    $out['status'] = $parts[0];
    $seenPlantDate = false;
    for ($i = 1, $n = count($parts); $i < $n; $i++) {
        $p = $parts[$i];
        if (preg_match('/^(?:Plant\s+Date|Plant\s+Dt|Dt)\s+(.+)$/i', $p, $m)) {
            $out['plant_date'] = trim($m[1]);
            $seenPlantDate = true;
            continue;
        }
        if (preg_match('/^(?:Plant\s+Vendor)\s+(.+)$/i', $p, $m)) {
            $out['plant_vendor'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^(?:Plant\s+Est|Est)\s+(.+)$/i', $p, $m)) {
            $out['plant_est'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Plant\s+Qty\s+(.+)$/i', $p, $m)) {
            $out['plant_qty'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^(?:Site\s+Date|Site\s+Dt)\s+(.+)$/i', $p, $m)) {
            $out['site_date'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Site\s+Vendor\s+(.+)$/i', $p, $m)) {
            $out['site_vendor'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Site\s+Est\s+(.+)$/i', $p, $m)) {
            $out['site_est'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Site\s+Qty\s+(.+)$/i', $p, $m)) {
            $out['site_qty'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Plant\s+(\d+)$/i', $p, $m)) {
            $out['plant_qty'] = $m[1];
            continue;
        }
        if (preg_match('/^Site\s+(\d+)$/i', $p, $m)) {
            $out['site_qty'] = $m[1];
            continue;
        }
        if (preg_match('/^Site\s+(.+)$/i', $p, $m)) {
            $out['site_vendor'] = trim($m[1]);
            continue;
        }
        if (preg_match('/^Plant\s+(.+)$/i', $p, $m)) {
            $out['plant_vendor'] = trim($m[1]);
            continue;
        }
        if ($seenPlantDate && $out['plant_vendor'] === '') {
            $out['plant_vendor'] = $p;
            continue;
        }
    }
    return $out;
}

function formatGlassOrderHistoryLabel(string $raw): string {
    $parsed = parseGlassOrderHistoryLabel($raw);
    $parts = [$parsed['status'] !== '' ? $parsed['status'] : '—'];
    if ($parsed['plant_date'] !== '') $parts[] = 'Plant Date ' . $parsed['plant_date'];
    if ($parsed['plant_vendor'] !== '') $parts[] = 'Plant Vendor ' . $parsed['plant_vendor'];
    if ($parsed['plant_est'] !== '') $parts[] = 'Plant Est ' . $parsed['plant_est'];
    if ($parsed['plant_qty'] !== '') $parts[] = 'Plant Qty ' . $parsed['plant_qty'];
    if ($parsed['site_date'] !== '') $parts[] = 'Site Date ' . $parsed['site_date'];
    if ($parsed['site_vendor'] !== '') $parts[] = 'Site Vendor ' . $parsed['site_vendor'];
    if ($parsed['site_est'] !== '') $parts[] = 'Site Est ' . $parsed['site_est'];
    if ($parsed['site_qty'] !== '') $parts[] = 'Site Qty ' . $parsed['site_qty'];
    return implode(' | ', $parts);
}

function renderGlassOrderHistoryHtml(string $raw): string {
    $parsed = parseGlassOrderHistoryLabel($raw);
    $html = htmlspecialchars($parsed['status'] !== '' ? $parsed['status'] : '—');
    $plant = [];
    if ($parsed['plant_date'] !== '') $plant[] = 'Plant Date: ' . $parsed['plant_date'];
    if ($parsed['plant_vendor'] !== '') $plant[] = 'Plant Vendor: ' . $parsed['plant_vendor'];
    if ($parsed['plant_est'] !== '') $plant[] = 'Plant Est: ' . $parsed['plant_est'];
    if ($parsed['plant_qty'] !== '') $plant[] = 'Plant Qty: ' . $parsed['plant_qty'];
    $site = [];
    if ($parsed['site_date'] !== '') $site[] = 'Site Date: ' . $parsed['site_date'];
    if ($parsed['site_vendor'] !== '') $site[] = 'Site Vendor: ' . $parsed['site_vendor'];
    if ($parsed['site_est'] !== '') $site[] = 'Site Est: ' . $parsed['site_est'];
    if ($parsed['site_qty'] !== '') $site[] = 'Site Qty: ' . $parsed['site_qty'];
    if ($plant) {
        $html .= '<div class="prod-hist-side">' . htmlspecialchars(implode(' · ', $plant)) . '</div>';
    }
    if ($site) {
        $html .= '<div class="prod-hist-side">' . htmlspecialchars(implode(' · ', $site)) . '</div>';
    }
    return $html;
}

function glassOrderHistoryVendorName(PDO $pdo, $vendorId): string {
    $vendorId = (int) $vendorId;
    if ($vendorId <= 0) {
        return '';
    }
    try {
        $st = $pdo->prepare("SELECT vendor_name FROM glass_vendors WHERE id = ? LIMIT 1");
        $st->execute([$vendorId]);
        return trim((string) ($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

function productionViewerIsGautam(): bool {
    $role = (string) ($_SESSION['role_slug'] ?? '');
    if (in_array($role, ['super_admin', 'admin'], true)) {
        return false;
    }
    return strcasecmp(trim((string) ($_SESSION['username'] ?? '')), 'GAUTAM') === 0
        || $role === 'final_measurement_planning';
}

function filterGlassReceivedHistorySides(string $raw, int $orderedPlant, int $orderedSite): string {
    $raw = trim($raw);
    if ($raw === '' || $raw === '—') {
        return $raw === '' ? '—' : $raw;
    }
    $sides = glassReceivedOrderedSides($orderedPlant, $orderedSite);
    if (!empty($sides['plant']) && !empty($sides['site'])) {
        return $raw;
    }
    $parts = preg_split('/\s*[|·]\s*/u', $raw) ?: [];
    $kept = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        if (empty($sides['plant']) && preg_match('/^Plant\b/i', $part)) {
            continue;
        }
        if (empty($sides['site']) && preg_match('/^Site\b/i', $part)) {
            continue;
        }
        if (preg_match('/^Total\b/i', $part)) {
            continue;
        }
        $kept[] = $part;
    }
    return $kept ? implode(' | ', $kept) : '—';
}

function stripGlassReceivedPlantHistory(string $raw): string {
    $raw = trim($raw);
    if ($raw === '' || $raw === '—') {
        return $raw === '' ? '—' : $raw;
    }
    $parts = preg_split('/\s*[|·]\s*/u', $raw) ?: [];
    $kept = [];
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        if (preg_match('/^(?:Plant|Total)\b/i', $part)) {
            continue;
        }
        if (preg_match('/^QTY\s+\d+/i', $part)) {
            continue;
        }
        $kept[] = $part;
    }
    return $kept ? implode(' · ', $kept) : '—';
}

function glassReceivedStatusIds(PDO $pdo): array {
    static $ids = null;
    if (is_array($ids)) {
        return $ids;
    }
    $ids = ['partial' => 0, 'receive' => 0];
    try {
        $st = $pdo->query("SELECT id, status_name FROM planning_status_masters WHERE type = 'glass_received' AND is_active = 1");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $name = strtolower(trim((string) ($row['status_name'] ?? '')));
            if ($name === 'partial receive') {
                $ids['partial'] = (int) $row['id'];
            } elseif ($name === 'receive') {
                $ids['receive'] = (int) $row['id'];
            }
        }
    } catch (Throwable $e) {
    }
    return $ids;
}

function glassReceivedStatusNameById(PDO $pdo, int $statusId): string {
    if ($statusId <= 0) {
        return '';
    }
    try {
        $st = $pdo->prepare("SELECT status_name FROM planning_status_masters WHERE id = ? AND type = 'glass_received' LIMIT 1");
        $st->execute([$statusId]);
        return trim((string) ($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

/** Which Glass received sides to show, based on Glass Type ordered qty. */
function glassReceivedOrderedSides(int $orderedPlant, int $orderedSite): array {
    return [
        'plant' => $orderedPlant > 0 || $orderedSite <= 0,
        'site' => $orderedSite > 0 || $orderedPlant <= 0,
    ];
}

/** Grid label for one Glass received side. Empty entry stays a short unchecked label. */
function glassReceivedSideHeadLabel(string $side, string $statusName, bool $entered): string {
    $sideName = $side === 'site' ? 'Site' : 'Plant';
    $statusName = trim($statusName);
    if ($entered && $statusName !== '' && strcasecmp($statusName, 'Not set') !== 0 && stripos($statusName, 'partial') !== false) {
        return $sideName . ' Glass Partial Received';
    }
    return $sideName . ' Glass Received';
}

function glassReceivedSideEntered(int $rawStatusId, int $otherRawStatusId, bool $combinedSet, bool $sideOrdered): bool {
    if (!$sideOrdered) {
        return false;
    }
    if ($rawStatusId > 0) {
        return true;
    }
    return $combinedSet && $otherRawStatusId <= 0;
}

/** Overall Glass received status: Receive only when every ordered side is Receive. */
function glassReceivedCombinedStatus(PDO $pdo, int $plantStatusId, int $siteStatusId, int $orderedPlant, int $orderedSite): array {
    $ids = glassReceivedStatusIds($pdo);
    $plantName = glassReceivedStatusNameById($pdo, $plantStatusId);
    $siteName = glassReceivedStatusNameById($pdo, $siteStatusId);
    $needPlant = $orderedPlant > 0 || $orderedSite <= 0;
    $needSite = $orderedSite > 0 || $orderedPlant <= 0;
    $allReceive = true;
    $anySet = false;
    if ($needPlant) {
        if ($plantStatusId <= 0 || $plantName === '') {
            $allReceive = false;
        } else {
            $anySet = true;
            if (strcasecmp($plantName, 'Receive') !== 0) {
                $allReceive = false;
            }
        }
    }
    if ($needSite) {
        if ($siteStatusId <= 0 || $siteName === '') {
            $allReceive = false;
        } else {
            $anySet = true;
            if (strcasecmp($siteName, 'Receive') !== 0) {
                $allReceive = false;
            }
        }
    }
    $useReceive = $anySet && $allReceive && $ids['receive'] > 0;
    $id = $useReceive ? $ids['receive'] : ($ids['partial'] > 0 ? $ids['partial'] : ($plantStatusId ?: $siteStatusId));
    $name = $useReceive ? 'Receive' : 'Partial Receive';
    if ($id > 0 && !$useReceive) {
        $resolved = glassReceivedStatusNameById($pdo, $id);
        if ($resolved !== '') {
            $name = $resolved;
        }
    }
    return ['id' => (int) $id, 'name' => $name];
}

function glassOrderStatusLetter(string $statusName): string {
    $statusName = trim($statusName);
    if ($statusName === '') {
        return '';
    }
    return strtoupper(substr($statusName, 0, 1));
}

function glassOrderSideNeeded(int $orderedPlant, int $orderedSite, string $side): bool {
    if ($side === 'site') {
        return $orderedSite > 0;
    }
    return $orderedPlant > 0 || $orderedSite <= 0;
}

function glassOrderSideStatusName(string $side, array $glassOrder, int $orderedPlant, int $orderedSite): string {
    $plantName = trim((string) ($glassOrder['plant_status_name'] ?? ''));
    $siteName = trim((string) ($glassOrder['site_status_name'] ?? ''));
    $shared = trim((string) ($glassOrder['status_name'] ?? ($glassOrder['status'] ?? '')));
    if (strcasecmp($shared, 'Not set') === 0) {
        $shared = '';
    }
    $plantRaw = (int) ($glassOrder['plant_status_id_raw'] ?? 0);
    $siteRaw = (int) ($glassOrder['site_status_id_raw'] ?? 0);
    if ($side === 'plant') {
        if ($plantName !== '') {
            return $plantName;
        }
        if ($plantRaw <= 0 && $siteRaw <= 0 && glassOrderSideNeeded($orderedPlant, $orderedSite, 'plant')) {
            return $shared;
        }
        return '';
    }
    if ($siteRaw > 0 && $siteName !== '') {
        return $siteName;
    }
    if ($siteRaw <= 0 && glassOrderSideNeeded($orderedPlant, $orderedSite, 'site')) {
        if (!glassOrderSideNeeded($orderedPlant, $orderedSite, 'plant')) {
            return $shared !== '' ? $shared : $plantName;
        }
        if ($plantRaw <= 0) {
            return $shared;
        }
    }
    return '';
}

function glassOrderSideHeadLabel(string $side, string $statusName, bool $entered): string {
    return $side === 'site' ? 'Site Glass Ordered' : 'Plant Glass Ordered';
}

function glassTypeOrderedSideLocks(PDO $pdo, int $orderId): array {
    $locks = ['plant' => false, 'site' => false];
    if ($orderId <= 0) {
        return $locks;
    }
    try {
        $st = $pdo->prepare("
            SELECT COALESCE(gt.plant_qty, 0) AS plant_qty,
                   COALESCE(gt.site_qty, 0) AS site_qty,
                   go.status_id,
                   go.plant_status_id,
                   go.site_status_id,
                   gos.status_name AS status_name,
                   gop.status_name AS plant_status_name,
                   gost.status_name AS site_status_name
            FROM production_orders po
            LEFT JOIN production_order_planning gt
              ON gt.production_order_id = po.id AND gt.planning_type = 'glass_type_plant_site'
            LEFT JOIN production_order_planning go
              ON go.production_order_id = po.id AND go.planning_type = 'glass_order'
            LEFT JOIN planning_status_masters gos ON gos.id = go.status_id
            LEFT JOIN planning_status_masters gop ON gop.id = go.plant_status_id
            LEFT JOIN planning_status_masters gost ON gost.id = go.site_status_id
            WHERE po.id = ?
            LIMIT 1
        ");
        $st->execute([$orderId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $orderedPlant = (int) ($row['plant_qty'] ?? 0);
        $orderedSite = (int) ($row['site_qty'] ?? 0);
        $go = [
            'status_name' => (string) ($row['status_name'] ?? ''),
            'plant_status_name' => (string) ($row['plant_status_name'] ?? ''),
            'site_status_name' => (string) ($row['site_status_name'] ?? ''),
            'plant_status_id_raw' => (int) ($row['plant_status_id'] ?? 0),
            'site_status_id_raw' => (int) ($row['site_status_id'] ?? 0),
        ];
        $locks['plant'] = glassOrderSideNeeded($orderedPlant, $orderedSite, 'plant')
            && glassOrderSideStatusName('plant', $go, $orderedPlant, $orderedSite) !== '';
        $locks['site'] = glassOrderSideNeeded($orderedPlant, $orderedSite, 'site')
            && glassOrderSideStatusName('site', $go, $orderedPlant, $orderedSite) !== '';
    } catch (Throwable $eGtLock) {
    }
    return $locks;
}

function glassTypeOrderedLockMessage(array $locks): string {
    $plant = !empty($locks['plant']);
    $site = !empty($locks['site']);
    if ($plant && $site) {
        return 'Glass Ordered is done. Order Qty cannot be updated.';
    }
    if ($plant) {
        return 'Plant Glass Ordered is done. Plant Order Qty cannot be updated.';
    }
    if ($site) {
        return 'Site Glass Ordered is done. Site Order Qty cannot be updated.';
    }
    return 'Glass Ordered is done. Order Qty cannot be updated.';
}

function glassTypeExpYmd($value): string {
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }
    return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : $value;
}

function productionUserIsAdminRole(PDO $pdo, int $userId): bool {
    if ($userId <= 0) {
        return false;
    }
    try {
        $st = $pdo->prepare("SELECT r.role_slug FROM users u INNER JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1");
        $st->execute([$userId]);
        return in_array((string) ($st->fetchColumn() ?: ''), ['super_admin', 'admin'], true);
    } catch (Throwable $eAdminRole) {
        return false;
    }
}

function glassOrderLetterStatus(string $plantName, string $siteName, string $fallback = ''): string {
    $plantName = trim($plantName);
    $siteName = trim($siteName);
    $fallback = trim($fallback);
    if (strcasecmp($fallback, 'Not set') === 0) {
        $fallback = '';
    }
    if ($plantName !== '' && $siteName !== '') {
        return 'Plant: ' . $plantName . ' · Site: ' . $siteName;
    }
    if ($plantName !== '') {
        return 'Plant: ' . $plantName;
    }
    if ($siteName !== '') {
        return 'Site: ' . $siteName;
    }
    return $fallback !== '' ? $fallback : 'Not set';
}

function glassReceivedDisplayStatus(string $combined, string $plantStatus, string $siteStatus, $plantQty, $siteQty, $qty, bool $gautamOnly, int $orderedPlant = 0, int $orderedSite = 0): string {
    $combined = trim($combined);
    if ($combined === '') {
        return 'Not set';
    }
    $sides = glassReceivedOrderedSides($orderedPlant, $orderedSite);
    $showPlant = !empty($sides['plant']);
    $showSite = !empty($sides['site']);
    $hasSplit = ($plantQty !== null && $plantQty !== '') || ($siteQty !== null && $siteQty !== '');
    if ($gautamOnly && $showSite) {
        $siteLabel = trim($siteStatus) !== '' ? trim($siteStatus) : $combined;
        return $hasSplit ? ($siteLabel . ' · Site ' . (int) ($siteQty ?? 0)) : $siteLabel;
    }
    $parts = [];
    if ($showPlant && trim($plantStatus) !== '') {
        $parts[] = 'Plant ' . trim($plantStatus);
    }
    if ($showSite && trim($siteStatus) !== '') {
        $parts[] = 'Site ' . trim($siteStatus);
    }
    if (!$parts) {
        $parts[] = $combined;
    }
    if ($hasSplit) {
        if ($showPlant) {
            $parts[] = 'Plant ' . (int) ($plantQty ?? 0);
        }
        if ($showSite) {
            $parts[] = 'Site ' . (int) ($siteQty ?? 0);
        }
    } elseif ($qty !== null && $qty !== '') {
        $parts[] = 'QTY ' . (int) $qty;
    }
    return implode(' · ', $parts);
}

function glassReceivedHistoryLabel(string $plantStatus, string $siteStatus, $plantQty, $siteQty, bool $gautamOnly, int $orderedPlant = 0, int $orderedSite = 0): string {
    $sides = glassReceivedOrderedSides($orderedPlant, $orderedSite);
    $showPlant = !empty($sides['plant']);
    $showSite = !empty($sides['site']);
    if ($gautamOnly && $showSite) {
        return 'Site ' . (trim($siteStatus) !== '' ? trim($siteStatus) : '—') . ' | Site ' . (int) $siteQty;
    }
    $parts = [];
    if ($showPlant && trim($plantStatus) !== '') {
        $parts[] = 'Plant ' . trim($plantStatus);
    }
    if ($showSite && trim($siteStatus) !== '') {
        $parts[] = 'Site ' . trim($siteStatus);
    }
    if ($showPlant) {
        $parts[] = 'Plant ' . (int) $plantQty;
    }
    if ($showSite) {
        $parts[] = 'Site ' . (int) $siteQty;
    }
    if ($showPlant && $showSite) {
        $parts[] = 'Total ' . ((int) $plantQty + (int) $siteQty);
    }
    return implode(' | ', $parts);
}

function buildGlassOrderHistoryLabel(
    string $statusName,
    $plantDate,
    string $plantVendor,
    $plantEst,
    $plantQty,
    $siteDate,
    string $siteVendor,
    $siteEst,
    $siteQty
): string {
    $parts = [trim($statusName) !== '' ? trim($statusName) : '—'];
    $plantDate = trim((string) $plantDate);
    $siteDate = trim((string) $siteDate);
    if ($plantDate !== '' && $plantDate !== '0000-00-00') {
        $ts = strtotime($plantDate);
        $parts[] = 'Plant Date ' . ($ts ? date('d M Y', $ts) : $plantDate);
    }
    if ($plantVendor !== '') {
        $parts[] = 'Plant Vendor ' . $plantVendor;
    }
    if ($plantEst !== null && trim((string) $plantEst) !== '') {
        $parts[] = 'Plant Est ' . trim((string) $plantEst);
    }
    if ($plantQty !== null && $plantQty !== '') {
        $parts[] = 'Plant Qty ' . $plantQty;
    }
    if ($siteDate !== '' && $siteDate !== '0000-00-00') {
        $ts = strtotime($siteDate);
        $parts[] = 'Site Date ' . ($ts ? date('d M Y', $ts) : $siteDate);
    }
    if ($siteVendor !== '') {
        $parts[] = 'Site Vendor ' . $siteVendor;
    }
    if ($siteEst !== null && trim((string) $siteEst) !== '') {
        $parts[] = 'Site Est ' . trim((string) $siteEst);
    }
    if ($siteQty !== null && $siteQty !== '') {
        $parts[] = 'Site Qty ' . $siteQty;
    }
    return implode(' | ', $parts);
}

$isAjaxLive = isset($_GET['ajax']) && $_GET['ajax'] === 'planning_live';
$isAjaxQuickVendor = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'quick_glass_vendor'));
$isAjaxSiteClearance = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'toggle_site_clearance'));
$isAjaxOrderRemark = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'save_order_remark'));
$isAjaxHoldAction = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'save_hold_action'));
$isAjaxOrderSchedule = ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'update_order_schedule'));
$isAjaxPost = ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['update_planning', 'quick_glass_vendor', 'toggle_site_clearance', 'save_order_remark', 'save_hold_action', 'update_order_schedule'], true) && (!empty($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || $isAjaxQuickVendor || $isAjaxSiteClearance || $isAjaxOrderRemark || $isAjaxHoldAction || $isAjaxOrderSchedule));

// Lead Person: update coating shade + start/end (dispatch) dates on own orders
if ($isAjaxOrderSchedule) {
    header('Content-Type: application/json');
    try {
        ensureProductionOrdersSchema($pdo);
        ensureRawMaterialPlanners($pdo);
        if (!empty($_SESSION['user_id'])) {
            loadUserPermissions($pdo, (int) $_SESSION['user_id']);
        }
        $roleSlug = (string) ($_SESSION['role_slug'] ?? '');
        $isAdminSched = in_array($roleSlug, ['super_admin', 'admin'], true);
        $isSalesSched = ($roleSlug === 'sales_executive');
        if (!$isAdminSched && !$isSalesSched) {
            echo json_encode(['ok' => false, 'msg' => 'Not allowed.']);
            exit;
        }
        if (!can('production', 'view')) {
            echo json_encode(['ok' => false, 'msg' => 'You are not allowed to do this.']);
            exit;
        }
        $oid = (int) ($_POST['order_id'] ?? 0);
        if ($oid <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Production order is required.']);
            exit;
        }
        $st = $pdo->prepare("SELECT id, inquiry_id, lead_name FROM production_orders WHERE id = ? LIMIT 1");
        $st->execute([$oid]);
        $ord = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ord) {
            echo json_encode(['ok' => false, 'msg' => 'Production order not found.']);
            exit;
        }
        if ($isSalesSched) {
            $uid = (int) ($_SESSION['user_id'] ?? 0);
            $uname = trim((string) ($_SESSION['username'] ?? ''));
            $nname = trim((string) ($_SESSION['name'] ?? ''));
            $allowed = false;
            $inqId = (int) ($ord['inquiry_id'] ?? 0);
            if ($inqId > 0) {
                $chk = $pdo->prepare("SELECT assigned_to FROM inquiries WHERE id = ? LIMIT 1");
                $chk->execute([$inqId]);
                $allowed = ((int) $chk->fetchColumn() === $uid);
            }
            if (!$allowed) {
                $lead = trim((string) ($ord['lead_name'] ?? ''));
                $allowed = ($lead !== '' && (
                    strcasecmp($lead, $nname) === 0 || strcasecmp($lead, $uname) === 0
                ));
            }
            if (!$allowed) {
                $stOwn = $pdo->prepare("SELECT created_by, customer_id FROM production_orders WHERE id = ? LIMIT 1");
                $stOwn->execute([$oid]);
                $ownRow = $stOwn->fetch(PDO::FETCH_ASSOC) ?: [];
                $allowed = ((int) ($ownRow['created_by'] ?? 0) === $uid);
                $custId = (int) ($ownRow['customer_id'] ?? 0);
                if (!$allowed && $custId > 0) {
                    $custOwn = $pdo->prepare("SELECT id FROM customers WHERE id = ? AND (assigned_to = ? OR created_by = ?) LIMIT 1");
                    $custOwn->execute([$custId, $uid, $uid]);
                    $allowed = (bool) $custOwn->fetchColumn();
                }
            }
            if (!$allowed) {
                echo json_encode(['ok' => false, 'msg' => 'You can only update your own lead projects.']);
                exit;
            }
        }
        $shadeId = (int) ($_POST['coating_shade_id'] ?? 0);
        $startDate = trim((string) ($_POST['start_date'] ?? ''));
        $endDate = trim((string) ($_POST['dispatch_date'] ?? ''));
        if ($shadeId <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Please select Coating Shade.']);
            exit;
        }
        $sh = $pdo->prepare("SELECT id, shade_name FROM coating_shades WHERE id = ? AND is_active = 1 LIMIT 1");
        $sh->execute([$shadeId]);
        $shadeRow = $sh->fetch(PDO::FETCH_ASSOC);
        if (!$shadeRow) {
            echo json_encode(['ok' => false, 'msg' => 'Invalid Coating Shade.']);
            exit;
        }
        if ($startDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            echo json_encode(['ok' => false, 'msg' => 'Start Date is required.']);
            exit;
        }
        if ($endDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            echo json_encode(['ok' => false, 'msg' => 'End / Dispatch Date is required.']);
            exit;
        }
        if (strtotime($endDate) < strtotime($startDate)) {
            echo json_encode(['ok' => false, 'msg' => 'End Date cannot be before Start Date.']);
            exit;
        }
        $pdo->prepare("UPDATE production_orders SET coating_shade_id = ?, start_date = ?, dispatch_date = ? WHERE id = ?")
            ->execute([$shadeId, $startDate, $endDate, $oid]);
        echo json_encode([
            'ok' => true,
            'order_id' => $oid,
            'coating_shade_id' => $shadeId,
            'coating_shade_name' => (string) ($shadeRow['shade_name'] ?? ''),
            'start_date' => $startDate,
            'dispatch_date' => $endDate,
            'start_label' => date('d M Y', strtotime($startDate)),
            'dispatch_label' => date('d M Y', strtotime($endDate)),
            'msg' => 'Schedule saved.',
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Append order remark (any production user); admin/all see full list
if ($isAjaxOrderRemark) {
    header('Content-Type: application/json');
    try {
        ensureProductionOrdersSchema($pdo);
        ensureProductionOrderRemarksSchema($pdo);
        if (!can('production', 'view')) {
            echo json_encode(['ok' => false, 'msg' => 'You are not allowed to do this.']);
            exit;
        }
        $oid = (int) ($_POST['order_id'] ?? 0);
        if ($oid <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Production order is required.']);
            exit;
        }
        $remark = trim((string) ($_POST['remark'] ?? ''));
        if ($remark === '') {
            echo json_encode(['ok' => false, 'msg' => 'Remark is required.']);
            exit;
        }
        if (strlen($remark) > 2000) {
            echo json_encode(['ok' => false, 'msg' => 'Remark cannot exceed 2000 characters.']);
            exit;
        }
        $chk = $pdo->prepare("SELECT id FROM production_orders WHERE id = ? LIMIT 1");
        $chk->execute([$oid]);
        if (!(int) $chk->fetchColumn()) {
            echo json_encode(['ok' => false, 'msg' => 'Production order not found.']);
            exit;
        }
        $uid = (int) ($_SESSION['user_id'] ?? 0) ?: null;
        $pdo->prepare("INSERT INTO production_order_remarks (production_order_id, remark, created_by) VALUES (?, ?, ?)")
            ->execute([$oid, $remark, $uid]);
        $rid = (int) $pdo->lastInsertId();
        // Keep latest text on order for quick display / edit form
        $pdo->prepare("UPDATE production_orders SET remark = ? WHERE id = ?")->execute([$remark, $oid]);
        $byName = trim((string) ($_SESSION['name'] ?? '')) ?: trim((string) ($_SESSION['username'] ?? '')) ?: 'User';
        echo json_encode([
            'ok' => true,
            'order_id' => $oid,
            'remark' => [
                'id' => $rid,
                'remark' => $remark,
                'by' => $byName,
                'at' => date('d M Y, h:i A'),
            ],
            'msg' => 'Remark added.',
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Hold: the user who entered a stage can save Action Taken as per Hold. The original entry stays unchanged.
if ($isAjaxHoldAction) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        ensureProductionPlanningSchema($pdo);
        ensureProductionPlanningExtraCols($pdo);
        $oid = (int) ($_POST['order_id'] ?? 0);
        $ptype = trim((string) ($_POST['planning_type'] ?? ''));
        $text = trim((string) ($_POST['hold_action'] ?? ''));
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($oid <= 0 || $ptype === '' || $ptype === 'final_production_approval') {
            throw new Exception('Invalid order or stage.');
        }
        if ($uid <= 0) {
            throw new Exception('Please login.');
        }
        if ($text === '') {
            throw new Exception('Please enter the action taken as per hold.');
        }
        $textLen = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($textLen > 500) {
            throw new Exception('Action cannot exceed 500 characters.');
        }
        $holdSt = $pdo->prepare("
            SELECT pps.status_name
            FROM production_order_planning pop
            LEFT JOIN planning_status_masters pps ON pps.id = pop.status_id
            WHERE pop.production_order_id = ? AND pop.planning_type = 'final_production_approval'
            ORDER BY pop.updated_at DESC
            LIMIT 1
        ");
        $holdSt->execute([$oid]);
        if (strtolower(trim((string) ($holdSt->fetchColumn() ?: ''))) !== 'hold') {
            throw new Exception('This order is not on Hold.');
        }
        $rowSt = $pdo->prepare("
            SELECT status_id, measured_qty, status_date, complete_date, plant_qty, site_qty, frame_lifting, glass_lifting, updated_by
            FROM production_order_planning
            WHERE production_order_id = ? AND planning_type = ?
            ORDER BY updated_at DESC
            LIMIT 1
        ");
        $rowSt->execute([$oid, $ptype]);
        $row = $rowSt->fetch(PDO::FETCH_ASSOC) ?: null;
        $entered = $row && (
            (int) ($row['status_id'] ?? 0) > 0
            || ($row['measured_qty'] !== null && $row['measured_qty'] !== '')
            || !empty($row['status_date'])
            || !empty($row['complete_date'])
            || ($row['plant_qty'] !== null && $row['plant_qty'] !== '')
            || ($row['site_qty'] !== null && $row['site_qty'] !== '')
            || trim((string) ($row['frame_lifting'] ?? '')) !== ''
            || trim((string) ($row['glass_lifting'] ?? '')) !== ''
        );
        if (!$entered) {
            throw new Exception('You have not entered this stage.');
        }
        if ((int) ($row['updated_by'] ?? 0) !== $uid) {
            throw new Exception('Only the user who entered this stage can save the action taken.');
        }
        $pdo->prepare("
            UPDATE production_order_planning
            SET hold_action = ?
            WHERE production_order_id = ? AND planning_type = ? AND updated_by = ?
        ")->execute([$text, $oid, $ptype, $uid]);
        echo json_encode(['ok' => true, 'msg' => 'Action taken as per hold saved.', 'hold_action' => $text], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Marshal / Super Admin: Site Clearance checkbox
if ($isAjaxSiteClearance) {
    header('Content-Type: application/json');
    try {
        ensureProductionOrdersSchema($pdo);
        if (!canManageSiteClearance($pdo)) {
            echo json_encode(['ok' => false, 'msg' => 'Only Marshal / Admin can update Site Clearance.']);
            exit;
        }
        $oid = (int) ($_POST['order_id'] ?? 0);
        if ($oid <= 0) {
            echo json_encode(['ok' => false, 'msg' => 'Production order is required.']);
            exit;
        }
        $chk = $pdo->prepare("SELECT id, site_clearance FROM production_orders WHERE id = ? LIMIT 1");
        $chk->execute([$oid]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'msg' => 'Production order not found.']);
            exit;
        }
        $newVal = !empty($_POST['site_clearance']) && (string) $_POST['site_clearance'] !== '0' ? 1 : 0;
        // If client sent explicit value use it; else toggle
        if (!isset($_POST['site_clearance'])) {
            $newVal = ((int) ($row['site_clearance'] ?? 0) === 1) ? 0 : 1;
        }
        $pdo->prepare("UPDATE production_orders SET site_clearance = ? WHERE id = ?")->execute([$newVal, $oid]);
        echo json_encode([
            'ok' => true,
            'order_id' => $oid,
            'site_clearance' => $newVal,
            'msg' => $newVal ? 'Site Clearance marked.' : 'Site Clearance unmarked.',
        ]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Quick add glass vendor (Jyoti modal)
if ($isAjaxQuickVendor) {
    header('Content-Type: application/json');
    try {
        ensureGlassVendorsSchema($pdo);
        if (!can('glass_vendors', 'add') && !can('production', 'edit') && !canUpdatePlanningType($pdo, 'glass_order')) {
            echo json_encode(['ok' => false, 'msg' => 'You are not allowed to do this.']);
            exit;
        }
        $name = trim((string) ($_POST['vendor_name'] ?? ''));
        $contactPerson = trim((string) ($_POST['contact_person'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        if ($name === '') {
            echo json_encode(['ok' => false, 'msg' => 'Vendor name is required.']);
            exit;
        }
        $dup = $pdo->prepare("SELECT id, vendor_name FROM glass_vendors WHERE LOWER(vendor_name) = LOWER(?) LIMIT 1");
        $dup->execute([$name]);
        $existing = $dup->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ((int) ($pdo->query("SELECT is_active FROM glass_vendors WHERE id=" . (int) $existing['id'])->fetchColumn() ?: 0) !== 1) {
                $pdo->prepare("UPDATE glass_vendors SET is_active=1 WHERE id=?")->execute([(int) $existing['id']]);
            }
            echo json_encode(['ok' => true, 'id' => (int) $existing['id'], 'vendor_name' => (string) $existing['vendor_name'], 'msg' => 'Vendor already exists.']);
            exit;
        }
        $pdo->prepare("INSERT INTO glass_vendors (vendor_name, contact_person, phone, address, is_active, created_by) VALUES (?, ?, ?, ?, 1, ?)")
            ->execute([
                sanitize($name),
                $contactPerson !== '' ? sanitize($contactPerson) : null,
                $phone !== '' ? sanitize($phone) : null,
                $address !== '' ? sanitize($address) : null,
                (int) ($_SESSION['user_id'] ?? 0) ?: null
            ]);
        $newId = (int) $pdo->lastInsertId();
        echo json_encode(['ok' => true, 'id' => $newId, 'vendor_name' => $name, 'msg' => 'Vendor added.']);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// Fast AJAX path: skip heavy schema/seed work
if ($isAjaxLive) {
    header('Content-Type: application/json');
    if (!can('production', 'view')) {
        echo json_encode(['ok' => false, 'rows' => [], 'msg' => 'You are not allowed to view this.']);
        exit;
    }
    ensureProductionPlanningExtraCols($pdo);
    ensureGlassVendorsSchema($pdo);
    $orderIdsRaw = trim((string) ($_GET['order_ids'] ?? ''));
    $orderIds = [];
    if ($orderIdsRaw !== '') {
        foreach (explode(',', $orderIdsRaw) as $oid) {
            $oid = (int) $oid;
            if ($oid > 0) $orderIds[] = $oid;
        }
        $orderIds = array_values(array_unique($orderIds));
    }
    $withHistory = (int) ($_GET['with_history'] ?? 0) === 1;
    [$isAdminAjax, $ajaxMappedTypes] = getUserPlanningAccess($pdo);
    $ajaxVisibleTypes = $isAdminAjax
        ? []
        : array_values(array_unique(array_merge($ajaxMappedTypes, planningSharedViewTypes())));
    $ajaxTypeFilter = '';
    if (!$isAdminAjax && $ajaxVisibleTypes) {
        $inList = implode(',', array_map(static fn($t) => $pdo->quote($t), $ajaxVisibleTypes));
        $ajaxTypeFilter = " AND planning_type IN ($inList) ";
    }
    try {
        if ($orderIds) {
            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            $st = $pdo->prepare("
                SELECT production_order_id, planning_type, status_id, plant_status_id, site_status_id, measured_qty, status_date, complete_date,
                       plant_exp_date, site_exp_date, plant_order_date, plant_vendor_id, plant_estimation_no,
                       plant_qty, site_qty, vendor_id, estimation_no, site_order_date, site_vendor_id, site_estimation_no,
                       reason, frame_lifting, glass_lifting, pending_side, hold_action, updated_by, updated_at
                FROM production_order_planning
                WHERE production_order_id IN ($ph)
                $ajaxTypeFilter
            ");
            $st->execute($orderIds);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $rows = $pdo->query("
                SELECT production_order_id, planning_type, status_id, plant_status_id, site_status_id, measured_qty, status_date, complete_date,
                       plant_exp_date, site_exp_date, plant_order_date, plant_vendor_id, plant_estimation_no,
                       plant_qty, site_qty, vendor_id, estimation_no, site_order_date, site_vendor_id, site_estimation_no,
                       reason, frame_lifting, glass_lifting, pending_side, hold_action, updated_by, updated_at
                FROM production_order_planning
                WHERE 1=1
                $ajaxTypeFilter
                ORDER BY id DESC
                LIMIT 120
            ")->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($rows as &$livePlanRow) {
            if ((string) ($livePlanRow['planning_type'] ?? '') !== 'glass_order') {
                continue;
            }
            $livePlanRow['status_date'] = !empty($livePlanRow['plant_order_date']) ? $livePlanRow['plant_order_date'] : ($livePlanRow['status_date'] ?? null);
            $livePlanRow['vendor_id'] = !empty($livePlanRow['plant_vendor_id']) ? $livePlanRow['plant_vendor_id'] : ($livePlanRow['vendor_id'] ?? null);
            $livePlanRow['estimation_no'] = (isset($livePlanRow['plant_estimation_no']) && trim((string) $livePlanRow['plant_estimation_no']) !== '')
                ? $livePlanRow['plant_estimation_no']
                : ($livePlanRow['estimation_no'] ?? null);
        }
        unset($livePlanRow);

        $lookups = productionPlanningLookupMaps($pdo, $rows);
        $gtOrderedMap = [];
        $liveOrderIds = [];
        foreach ($rows as $liveRow) {
            $liveOid = (int) ($liveRow['production_order_id'] ?? 0);
            if ($liveOid > 0) {
                $liveOrderIds[$liveOid] = $liveOid;
            }
        }
        if ($liveOrderIds) {
            $phGt = implode(',', array_fill(0, count($liveOrderIds), '?'));
            $gtSt = $pdo->prepare("
                SELECT production_order_id, COALESCE(plant_qty, 0) AS plant_qty, COALESCE(site_qty, 0) AS site_qty
                FROM production_order_planning
                WHERE planning_type = 'glass_type_plant_site' AND production_order_id IN ($phGt)
            ");
            $gtSt->execute(array_values($liveOrderIds));
            foreach ($gtSt->fetchAll(PDO::FETCH_ASSOC) as $gtRow) {
                $gtOrderedMap[(int) $gtRow['production_order_id']] = [
                    'plant' => (int) ($gtRow['plant_qty'] ?? 0),
                    'site' => (int) ($gtRow['site_qty'] ?? 0),
                ];
            }
        }

        $histMap = [];
        if ($withHistory && $orderIds) {
            $ph = implode(',', array_fill(0, count($orderIds), '?'));
            $typeSql = '';
            if (!$isAdminAjax && $ajaxVisibleTypes) {
                $inList = implode(',', array_map(static fn($t) => $pdo->quote($t), $ajaxVisibleTypes));
                $typeSql = " AND planning_type IN ($inList) ";
            }
            $histStmt = $pdo->prepare("
                SELECT production_order_id, planning_type, old_status_name, new_status_name, created_at, changed_by
                FROM production_planning_history
                WHERE production_order_id IN ($ph)
                $typeSql
                ORDER BY id DESC
            ");
            $histStmt->execute($orderIds);
            $histRows = $histStmt->fetchAll(PDO::FETCH_ASSOC);
            $histUserIds = [];
            foreach ($histRows as $hr) {
                $cuid = (int) ($hr['changed_by'] ?? 0);
                if ($cuid > 0) $histUserIds[$cuid] = $cuid;
            }
            $histUsers = [];
            if ($histUserIds) {
                $phU = implode(',', array_fill(0, count($histUserIds), '?'));
                $uSt = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($phU)");
                $uSt->execute(array_values($histUserIds));
                foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $histUsers[(int) $ur['id']] = $ur;
                }
            }
            $liveGautamOnly = productionViewerIsGautam();
            $liveUid = (int) ($_SESSION['user_id'] ?? 0);
            foreach ($histRows as $hr) {
                $oid = (int) $hr['production_order_id'];
                $ptype = (string) $hr['planning_type'];
                $cuid = (int) ($hr['changed_by'] ?? 0);
                if ($liveGautamOnly && $ptype === 'glass_received' && $cuid !== $liveUid) {
                    continue;
                }
                if (!isset($histMap[$oid][$ptype])) $histMap[$oid][$ptype] = [];
                $uby = trim((string) ($histUsers[$cuid]['name'] ?? '')) ?: trim((string) ($histUsers[$cuid]['username'] ?? '')) ?: '—';
                $fromLive = (string) ($hr['old_status_name'] ?? '');
                $toLive = (string) ($hr['new_status_name'] ?? '');
                if ($ptype === 'glass_order') {
                    $fromLive = formatGlassOrderHistoryLabel($fromLive !== '' ? $fromLive : '—');
                    $toLive = formatGlassOrderHistoryLabel($toLive !== '' ? $toLive : '—');
                }
                if ($ptype === 'glass_received') {
                    $fromLive = filterGlassReceivedHistorySides(
                        $fromLive !== '' ? $fromLive : '—',
                        (int) ($gtOrderedMap[$oid]['plant'] ?? 0),
                        (int) ($gtOrderedMap[$oid]['site'] ?? 0)
                    );
                    $toLive = filterGlassReceivedHistorySides(
                        $toLive !== '' ? $toLive : '—',
                        (int) ($gtOrderedMap[$oid]['plant'] ?? 0),
                        (int) ($gtOrderedMap[$oid]['site'] ?? 0)
                    );
                }
                if ($liveGautamOnly && $ptype === 'glass_received' && ((int) ($gtOrderedMap[$oid]['site'] ?? 0) > 0 || (int) ($gtOrderedMap[$oid]['plant'] ?? 0) <= 0)) {
                    $fromLive = stripGlassReceivedPlantHistory($fromLive !== '' ? $fromLive : '—');
                    $toLive = stripGlassReceivedPlantHistory($toLive !== '' ? $toLive : '—');
                }
                $histMap[$oid][$ptype][] = [
                    'from' => $fromLive,
                    'to' => $toLive,
                    'by' => $uby,
                    'at' => !empty($hr['created_at']) ? date('d M Y, h:i A', strtotime($hr['created_at'])) : '—',
                ];
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $oid = (int) $r['production_order_id'];
            $ptype = (string) $r['planning_type'];
            if ($ptype === 'glass_type_plant_site') {
                $r['status_date'] = !empty($r['plant_exp_date']) ? $r['plant_exp_date'] : ($r['status_date'] ?? null);
                $r['complete_date'] = !empty($r['site_exp_date']) ? $r['site_exp_date'] : ($r['complete_date'] ?? null);
            }
            if ($ptype === 'glass_order') {
                $r['status_date'] = !empty($r['plant_order_date']) ? $r['plant_order_date'] : ($r['status_date'] ?? null);
                $r['vendor_id'] = !empty($r['plant_vendor_id']) ? $r['plant_vendor_id'] : ($r['vendor_id'] ?? null);
                $r['estimation_no'] = (isset($r['plant_estimation_no']) && trim((string) $r['plant_estimation_no']) !== '')
                    ? $r['plant_estimation_no']
                    : ($r['estimation_no'] ?? null);
            }
            $sid = (int) ($r['status_id'] ?? 0);
            $uid = (int) ($r['updated_by'] ?? 0);
            $vid = (int) ($r['vendor_id'] ?? 0);
            $statusName = $sid > 0 ? (string) ($lookups['status'][$sid] ?? '') : '';
            $userName = (string) ($lookups['user'][$uid]['name'] ?? '');
            $userUsername = (string) ($lookups['user'][$uid]['username'] ?? '');
            $vendorName = $vid > 0 ? (string) ($lookups['vendor'][$vid] ?? '') : '';
            $windowQty = (int) ($lookups['window'][$oid] ?? 0);
            $by = trim($userName) ?: trim($userUsername);
            $plantQtyAjax = isset($r['plant_qty']) && $r['plant_qty'] !== null && $r['plant_qty'] !== '' ? (int) $r['plant_qty'] : null;
            $siteQtyAjax = isset($r['site_qty']) && $r['site_qty'] !== null && $r['site_qty'] !== '' ? (int) $r['site_qty'] : null;
            $statusTxt = trim($statusName) !== '' ? trim($statusName) : 'Not set';
            if ($ptype === 'glass_type_plant_site' && ($plantQtyAjax !== null || $siteQtyAjax !== null)) {
                $statusTxt = 'Entered';
            } elseif ($ptype === 'expected_completion' && !empty($r['status_date'])) {
                $statusTxt = date('d M Y', strtotime($r['status_date']));
            } elseif ($ptype === 'dispatch' && trim($statusName) !== '') {
                $statusTxt = trim($statusName);
                if (!empty($r['status_date'])) {
                    $statusTxt .= ' · ' . date('d M Y', strtotime($r['status_date']));
                }
            } elseif ($ptype === 'installation') {
                $frameAjax = trim((string) ($r['frame_lifting'] ?? ''));
                $glassAjax = trim((string) ($r['glass_lifting'] ?? ''));
                $pendSideAjax = trim((string) ($r['pending_side'] ?? ''));
                $partsAjax = [];
                if ($frameAjax !== '') {
                    $partsAjax[] = 'Frame ' . $frameAjax;
                }
                if ($glassAjax !== '') {
                    $partsAjax[] = 'Glass ' . $glassAjax;
                }
                if (isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                    $compAjax = (int) $r['measured_qty'];
                    $pendAjax = max(0, $windowQty - $compAjax);
                    $partsAjax[] = 'Completed ' . $compAjax;
                    $pendLabel = 'Pending ' . $pendAjax;
                    if ($pendSideAjax === 'client') {
                        $pendLabel .= ' (Yes)';
                    } elseif ($pendSideAjax === 'own') {
                        $pendLabel .= ' (No)';
                    }
                    $partsAjax[] = $pendLabel;
                }
                if ($partsAjax) {
                    $statusTxt = implode(' · ', $partsAjax);
                }
            } elseif ($ptype === 'glass_received' && trim($statusName) !== '') {
                $grPlant = isset($r['plant_qty']) && $r['plant_qty'] !== null && $r['plant_qty'] !== '' ? (int) $r['plant_qty'] : null;
                $grSite = isset($r['site_qty']) && $r['site_qty'] !== null && $r['site_qty'] !== '' ? (int) $r['site_qty'] : null;
                $grPlantSid = (int) ($r['plant_status_id'] ?? 0);
                $grSiteSid = (int) ($r['site_status_id'] ?? 0);
                if ($grPlantSid <= 0) {
                    $grPlantSid = $sid;
                }
                if ($grSiteSid <= 0) {
                    $grSiteSid = $sid;
                }
                $grPlantStatus = $grPlantSid > 0 ? (string) ($lookups['status'][$grPlantSid] ?? '') : '';
                $grSiteStatus = $grSiteSid > 0 ? (string) ($lookups['status'][$grSiteSid] ?? '') : '';
                $statusTxt = glassReceivedDisplayStatus(
                    trim($statusName),
                    $grPlantStatus,
                    $grSiteStatus,
                    $grPlant,
                    $grSite,
                    $r['measured_qty'] ?? null,
                    productionViewerIsGautam(),
                    (int) ($gtOrderedMap[$oid]['plant'] ?? 0),
                    (int) ($gtOrderedMap[$oid]['site'] ?? 0)
                );
            } elseif ($ptype === 'final_measurement' && isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                $compAjax = (int) $r['measured_qty'];
                $pendAjax = max(0, $windowQty - $compAjax);
                if (strtolower(trim($statusName)) === 'partial') {
                    $statusTxt = 'Partial · Measured ' . $compAjax . ' · Pending ' . $pendAjax;
                } elseif (trim($statusName) !== '') {
                    $statusTxt = trim($statusName) . ' · Qty ' . $compAjax;
                }
            } elseif ($ptype === 'glass_order' && trim($statusName) !== '') {
                $goOrderedPlantLive = (int) ($gtOrderedMap[$oid]['plant'] ?? 0);
                $goOrderedSiteLive = (int) ($gtOrderedMap[$oid]['site'] ?? 0);
                $goLiveRow = [
                    'plant_status_name' => ((int) ($r['plant_status_id'] ?? 0)) > 0 ? trim((string) ($lookups['status'][(int) $r['plant_status_id']] ?? '')) : '',
                    'site_status_name' => ((int) ($r['site_status_id'] ?? 0)) > 0 ? trim((string) ($lookups['status'][(int) $r['site_status_id']] ?? '')) : '',
                    'status_name' => trim($statusName),
                    'plant_status_id_raw' => (int) ($r['plant_status_id'] ?? 0),
                    'site_status_id_raw' => (int) ($r['site_status_id'] ?? 0),
                ];
                $goPlantLive = glassOrderSideNeeded($goOrderedPlantLive, $goOrderedSiteLive, 'plant')
                    ? glassOrderSideStatusName('plant', $goLiveRow, $goOrderedPlantLive, $goOrderedSiteLive)
                    : '';
                $goSiteLive = glassOrderSideNeeded($goOrderedPlantLive, $goOrderedSiteLive, 'site')
                    ? glassOrderSideStatusName('site', $goLiveRow, $goOrderedPlantLive, $goOrderedSiteLive)
                    : '';
                $statusTxt = glassOrderLetterStatus($goPlantLive, $goSiteLive, '');
            }
            $ajaxUserId = (int) ($_SESSION['user_id'] ?? 0);
            $reasonRaw = trim((string) ($r['reason'] ?? ''));
            $canSeeReasonAjax = $reasonRaw !== '' && ($isAdminAjax || ($uid > 0 && $uid === $ajaxUserId));
            $ajaxAdminRole = in_array((string) ($_SESSION['role_slug'] ?? ''), ['super_admin', 'admin'], true);
            $canSeeHoldAction = $ajaxAdminRole || ($uid > 0 && $uid === $ajaxUserId);
            $item = [
                'order_id' => $oid,
                'planning_type' => $ptype,
                'status_id' => $sid,
                'status' => $statusTxt,
                'measured_qty' => isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '' ? (int) $r['measured_qty'] : null,
                'status_date' => !empty($r['status_date']) ? date('Y-m-d', strtotime($r['status_date'])) : '',
                'status_date_disp' => !empty($r['status_date']) ? date('d M Y', strtotime($r['status_date'])) : '',
                'complete_date' => !empty($r['complete_date']) ? date('Y-m-d', strtotime($r['complete_date'])) : '',
                'complete_date_disp' => !empty($r['complete_date']) ? date('d M Y', strtotime($r['complete_date'])) : '',
                'plant_qty' => $plantQtyAjax,
                'site_qty' => $siteQtyAjax,
                'frame_lifting' => trim((string) ($r['frame_lifting'] ?? '')),
                'glass_lifting' => trim((string) ($r['glass_lifting'] ?? '')),
                'pending_side' => trim((string) ($r['pending_side'] ?? '')),
                'vendor_id' => $vid > 0 ? $vid : null,
                'vendor_name' => $vendorName,
                'estimation_no' => trim((string) ($r['estimation_no'] ?? '')),
                'site_order_date' => !empty($r['site_order_date']) ? date('Y-m-d', strtotime($r['site_order_date'])) : '',
                'site_order_date_disp' => !empty($r['site_order_date']) ? date('d M Y', strtotime($r['site_order_date'])) : '',
                'site_vendor_id' => !empty($r['site_vendor_id']) ? (int) $r['site_vendor_id'] : null,
                'site_vendor_name' => !empty($r['site_vendor_id']) ? (string) ($lookups['vendor'][(int) $r['site_vendor_id']] ?? '') : '',
                'site_estimation_no' => trim((string) ($r['site_estimation_no'] ?? '')),
                'plant_status_id' => ((int) ($r['plant_status_id'] ?? 0)) ?: $sid,
                'site_status_id' => ((int) ($r['site_status_id'] ?? 0)) ?: $sid,
                'plant_status_id_raw' => (int) ($r['plant_status_id'] ?? 0),
                'site_status_id_raw' => (int) ($r['site_status_id'] ?? 0),
                'plant_status_name' => $ptype === 'glass_order'
                    ? (string) ($lookups['status'][(int) ($r['plant_status_id'] ?? 0)] ?? '')
                    : (string) ($lookups['status'][((int) ($r['plant_status_id'] ?? 0)) ?: $sid] ?? ''),
                'site_status_name' => (string) ($lookups['status'][($ptype === 'glass_order') ? (int) ($r['site_status_id'] ?? 0) : (((int) ($r['site_status_id'] ?? 0)) ?: $sid)] ?? ''),
                'ordered_plant_qty' => (int) ($gtOrderedMap[$oid]['plant'] ?? 0),
                'ordered_site_qty' => (int) ($gtOrderedMap[$oid]['site'] ?? 0),
                'status_name' => trim($statusName),
                'reason' => $canSeeReasonAjax ? $reasonRaw : '',
                'hold_action' => $canSeeHoldAction ? trim((string) ($r['hold_action'] ?? '')) : '',
                'updated_by_id' => $uid,
                'by' => $by,
                'at' => !empty($r['updated_at']) ? date('d M Y, h:i A', strtotime($r['updated_at'])) : '',
            ];
            if ($ptype === 'installation') {
                $item['window_qty'] = $windowQty;
                if (isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                    $item['completed_qty'] = (int) $r['measured_qty'];
                    $item['pending_qty'] = max(0, $windowQty - $item['completed_qty']);
                }
            }
            if ($ptype === 'final_measurement') {
                $item['status_name'] = trim($statusName);
                $item['window_qty'] = $windowQty;
                if (isset($r['measured_qty']) && $r['measured_qty'] !== null && $r['measured_qty'] !== '') {
                    $item['pending_qty'] = max(0, $windowQty - (int) $r['measured_qty']);
                }
            }
            if ($withHistory) {
                $item['history'] = $histMap[$oid][$ptype] ?? [];
            }
            $out[] = $item;
        }
        $fpaHolds = [];
        $fpaApproved = [];
        if ($orderIds) {
            foreach ($orderIds as $fpaOid) {
                $fpaApproved[(string) $fpaOid] = 0;
            }
            $phHold = implode(',', array_fill(0, count($orderIds), '?'));
            $holdLive = $pdo->prepare("
                SELECT pop.production_order_id, pps.status_name, pop.updated_at
                FROM production_order_planning pop
                LEFT JOIN planning_status_masters pps ON pps.id = pop.status_id
                WHERE pop.production_order_id IN ($phHold)
                  AND pop.planning_type = 'final_production_approval'
                ORDER BY pop.updated_at ASC
            ");
            $holdLive->execute($orderIds);
            foreach ($holdLive->fetchAll(PDO::FETCH_ASSOC) ?: [] as $holdRow) {
                $holdOid = (int) ($holdRow['production_order_id'] ?? 0);
                if ($holdOid <= 0) {
                    continue;
                }
                $fpaLiveName = strtolower(trim((string) ($holdRow['status_name'] ?? '')));
                $fpaHolds[(string) $holdOid] = ($fpaLiveName === 'hold') ? 1 : 0;
                $fpaApproved[(string) $holdOid] = in_array($fpaLiveName, ['go ahead', 'priority'], true) ? 1 : 0;
            }
        }
        echo json_encode(['ok' => true, 'rows' => $out, 'fpa_holds' => $fpaHolds, 'fpa_approved' => $fpaApproved, 'ts' => time()]);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'rows' => [], 'msg' => $e->getMessage()]);
    }
    exit;
}

if (!$isAjaxPost) {
    ensureProductionPermissions($pdo);
    ensureProductionOrdersSchema($pdo);
    ensureProductionOrderRemarksSchema($pdo);
    ensureProductionPlanningSchema($pdo);
    ensureRawMaterialPlanners($pdo);
    ensureGlassVendorsSchema($pdo);

    if (empty($_SESSION['_coating_shades_ready'])) {
        $pdo->exec("
        CREATE TABLE IF NOT EXISTS `coating_shades` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `shade_name` varchar(100) NOT NULL,
            `description` text DEFAULT NULL,
            `is_active` tinyint(1) DEFAULT 1,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `shade_name` (`shade_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
        $_SESSION['_coating_shades_ready'] = 1;
    }

    // Refresh role/permissions once per session (or when missing)
    if (!empty($_SESSION['user_id']) && empty($_SESSION['_prod_perm_loaded'])) {
        $ru = $pdo->prepare("SELECT role_id FROM users WHERE id = ? LIMIT 1");
        $ru->execute([(int) $_SESSION['user_id']]);
        $uRoleId = (int) ($ru->fetchColumn() ?: 0);
        if ($uRoleId > 0) {
            $rStmt = $pdo->prepare("SELECT role_slug, role_name FROM roles WHERE id = ? LIMIT 1");
            $rStmt->execute([$uRoleId]);
            $roleRow = $rStmt->fetch(PDO::FETCH_ASSOC);
            if ($roleRow) {
                $_SESSION['role_id'] = $uRoleId;
                $_SESSION['role_slug'] = $roleRow['role_slug'];
                $_SESSION['role'] = $roleRow['role_slug'];
                $_SESSION['role_name'] = $roleRow['role_name'];
            }
        }
        loadUserPermissions($pdo, (int) $_SESSION['user_id']);
        $_SESSION['_prod_perm_loaded'] = 1;
    }
}

requirePermission('production', 'view');

/**
 * Compare planned production_orders.dispatch_date vs actual Dispatch stage date.
 * @return array{label:string,tone:string}|null
 */
if (!function_exists('productionDispatchTiming')) {
    function productionDispatchTiming(?string $plannedDate, ?string $actualDate = null): ?array
    {
        $plannedDate = trim((string) $plannedDate);
        if ($plannedDate === '') {
            return null;
        }
        $plannedTs = strtotime(date('Y-m-d', strtotime($plannedDate)));
        if ($plannedTs === false) {
            return null;
        }
        $dayWord = static function (int $n): string {
            $n = abs($n);
            return $n . ' ' . ($n === 1 ? 'day' : 'days');
        };
        $actualDate = trim((string) $actualDate);
        if ($actualDate !== '') {
            $actualTs = strtotime(date('Y-m-d', strtotime($actualDate)));
            if ($actualTs === false) {
                return null;
            }
            $diff = (int) round(($actualTs - $plannedTs) / 86400);
            if ($diff < 0) {
                return ['label' => 'Early ' . $dayWord($diff), 'tone' => 'early'];
            }
            if ($diff > 0) {
                return ['label' => 'Late ' . $dayWord($diff), 'tone' => 'late'];
            }
            return ['label' => 'On time', 'tone' => 'ontime'];
        }
        $todayTs = strtotime(date('Y-m-d'));
        $diff = (int) round(($plannedTs - $todayTs) / 86400);
        if ($diff > 0) {
            return ['label' => 'Due in ' . $dayWord($diff), 'tone' => 'due'];
        }
        if ($diff < 0) {
            return ['label' => 'Overdue ' . $dayWord($diff), 'tone' => 'overdue'];
        }
        return ['label' => 'Due today', 'tone' => 'due'];
    }
}

$pageTitle = 'Production Orders';
$activeNav = 'production';
$isAdminRole = in_array((string) ($_SESSION['role_slug'] ?? ''), ['super_admin', 'admin'], true);
unset($_SESSION['_po_order_created'], $_SESSION['_sub_order_created']);
$isSalesLead = ((string) ($_SESSION['role_slug'] ?? '') === 'sales_executive');
$prodUsername = trim((string) ($_SESSION['username'] ?? ''));
if ($prodUsername === '' && !empty($_SESSION['user_id'])) {
    try {
        $unSt = $pdo->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
        $unSt->execute([(int) $_SESSION['user_id']]);
        $prodUsername = trim((string) ($unSt->fetchColumn() ?: ''));
    } catch (Throwable $eProdUser) {
        $prodUsername = '';
    }
}
$isDollyUser = (strcasecmp($prodUsername, 'DOLLY') === 0);
$canUseSiteStatusFilters = $isAdminRole || $isDollyUser;
$isGautamUser = (!$isAdminRole && (strcasecmp($prodUsername, 'GAUTAM') === 0 || (string) ($_SESSION['role_slug'] ?? '') === 'final_measurement_planning'));
$hasAnyClientScopeLeadAccess = false;

if (!function_exists('isAssignedLeadForProductionOrder')) {
    function isAssignedLeadForProductionOrder(PDO $pdo, array $order, int $userId): bool {
        if ($userId <= 0) return false;
        static $userMetaCache = [];
        if (!isset($userMetaCache[$userId])) {
            $stU = $pdo->prepare("SELECT name, username FROM users WHERE id = ? LIMIT 1");
            $stU->execute([$userId]);
            $userMetaCache[$userId] = $stU->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'username' => ''];
        }
        $uName = trim((string) ($userMetaCache[$userId]['name'] ?? ''));
        $uUser = trim((string) ($userMetaCache[$userId]['username'] ?? ''));
        $leadName = trim((string) ($order['lead_name'] ?? ''));
        if ($leadName !== '' && (
            ($uName !== '' && strcasecmp($leadName, $uName) === 0)
            || ($uUser !== '' && strcasecmp($leadName, $uUser) === 0)
        )) {
            return true;
        }
        $custId = (int) ($order['customer_id'] ?? 0);
        if ($custId > 0) {
            static $custAssignCache = [];
            if (!array_key_exists($custId, $custAssignCache)) {
                $stC = $pdo->prepare("SELECT assigned_to FROM customers WHERE id = ? LIMIT 1");
                $stC->execute([$custId]);
                $custAssignCache[$custId] = (int) ($stC->fetchColumn() ?: 0);
            }
            if ($custAssignCache[$custId] === $userId) return true;
        }
        $inqId = (int) ($order['inquiry_id'] ?? 0);
        if ($inqId > 0) {
            static $inqAssignCache = [];
            if (!array_key_exists($inqId, $inqAssignCache)) {
                $stI = $pdo->prepare("SELECT assigned_to FROM inquiries WHERE id = ? LIMIT 1");
                $stI->execute([$inqId]);
                $inqAssignCache[$inqId] = (int) ($stI->fetchColumn() ?: 0);
            }
            if ($inqAssignCache[$inqId] === $userId) return true;
        }
        return false;
    }
}
$canAdd = $isAdminRole && can('production', 'add');
$canCreateOrder = canCreateProductionOrder();
$canEdit = can('production', 'edit');
$canDelete = $isAdminRole && can('production', 'delete');
// Admin can clear mistaken stage entries (rights: production edit)
$canClearPlanningEntry = $isAdminRole && can('production', 'edit');
$canEditOrderSchedule = $isAdminRole || $isSalesLead;
$isSuperAdmin = (($_SESSION['role_slug'] ?? '') === 'super_admin');
$canSiteClearance = canManageSiteClearance($pdo);
[$isAdminView, $mappedPlanningTypes] = getUserPlanningAccess($pdo);
// Staff: pending own stages → bell notification (replaces popup)
if (!$isAdminView && !empty($_SESSION['user_id'])) {
    try {
        $forcePending = !empty($_SESSION['_force_pending_entry_notif']);
        ensurePendingProductionEntryNotifications($pdo, (int) $_SESSION['user_id'], $forcePending);
        if ($forcePending) {
            unset($_SESSION['_force_pending_entry_notif']);
        }
    } catch (Throwable $e) {
    }
}
$sharedViewTypes = planningSharedViewTypes();
$visiblePlanningTypes = $isAdminView
    ? null // all
    : array_values(array_unique(array_merge($mappedPlanningTypes, $sharedViewTypes)));

$planningColumns = [
    'raw_material' => 'Raw Material Planning',
    'hardware' => 'Hardware Planning',
    'measurement_inform' => 'Informing to take Measurements',
    'final_measurement' => 'Final Measurement Status & Date',
    'final_production_approval' => 'Final Production Approval',
    'final_production_size' => 'Final Production Size',
    'production_report_print' => 'Production Report Print',
    'production_report_cross_check' => 'Production Report Cross check',
    'production_planning_report' => 'Production Planning as per Report',
    'plited_integrated_order' => 'Plited & Integrated Order Status',
    'material_coating' => 'Material Coating',
    'hardware_status' => 'Hardware Status',
    'glass_order_intimation' => 'Glass Order Intimation status',
    'glass_type_plant_site' => 'Glass Type / Ordered Qty / Exp. Delivery',
    'glass_order' => 'Glass Order Status',
    'glass_received' => 'Glass received Status',
    'fabrication' => 'Fabrication',
    'expected_completion' => 'Expected Completion Date',
    'quality_check' => 'Quality Check',
    'packing' => 'Packing',
    'dispatch' => 'Dispatch Status & Date',
    'installation' => 'Installation / Frame & Glass Lifting',
];
$planningStageOwners = [
    'raw_material' => 'Tejas & Jyoti',
    'hardware' => 'Sagar & Jyoti',
    'measurement_inform' => 'Marshal / Lead',
    'final_measurement' => 'Gautam',
    'final_production_approval' => 'Marshal',
    'final_production_size' => 'Dolly',
    'production_report_print' => 'Disha',
    'production_report_cross_check' => 'Marshal',
    'production_planning_report' => 'Jay',
    'plited_integrated_order' => 'Jyoti & Jay',
    'material_coating' => 'Tejas',
    'hardware_status' => 'Sagar',
    'glass_order_intimation' => 'Jay',
    'glass_type_plant_site' => 'Jay',
    'glass_order' => 'Jyoti',
    'glass_received' => 'Jay & Gautam',
    'fabrication' => 'Tejas',
    'expected_completion' => 'Jay & Tejas',
    'quality_check' => 'Tejas & Sagar',
    'packing' => 'Jay',
    'dispatch' => 'Jay',
    'installation' => 'Gautam',
];
$qcPriorTypes = [];
foreach ($planningColumns as $qcPriorKey => $_qcPriorLbl) {
    if ($qcPriorKey === 'quality_check') {
        break;
    }
    $qcPriorTypes[] = $qcPriorKey;
}
$dateOnlyStages = ['final_production_size', 'production_report_print', 'production_report_cross_check'];
$dispatchGateStages = ['installation'];
// Every stage after Final Production Approval waits for Go ahead / Priority
$planningColumnKeys = array_keys($planningColumns);
$fpaGateStages = array_slice($planningColumnKeys, (int) array_search('final_production_approval', $planningColumnKeys, true) + 1);

/** First missing stage before Quality Check (null = all set). Glass order path skipped for NA / Customer Scope. */
$findQcMissingPrior = static function (array $planCellsAll) use ($qcPriorTypes, $planningColumns, $planningStageOwners): ?array {
    $goiRaw = strtolower(trim((string) ($planCellsAll['glass_order_intimation']['status_name']
        ?? $planCellsAll['glass_order_intimation']['status']
        ?? '')));
    $goiBase = strtolower(trim((string) preg_split('/[·|]/u', $goiRaw)[0]));
    $skipGlassFollow = in_array($goiBase, ['na', 'customer scope'], true);
    foreach ($qcPriorTypes as $t) {
        if ($skipGlassFollow && in_array($t, ['glass_type_plant_site', 'glass_order', 'glass_received'], true)) {
            continue;
        }
        if (empty($planCellsAll[$t]['set'] ?? null)) {
            return [
                'type' => $t,
                'label' => $planningColumns[$t] ?? $t,
                'owner' => trim((string) ($planningStageOwners[$t] ?? 'Person')) ?: 'Person',
            ];
        }
    }
    return null;
};

/**
 * All planning stages entered + installation fully done → order can move to Completed.
 * Glass Type / Order / Receive skipped when Glass Order Intimation is NA or Customer Scope.
 */
$isProductionOrderFullyEntered = static function (PDO $pdo, int $orderId, int $windowQty) use ($planningColumns): bool {
    if ($orderId <= 0) {
        return false;
    }
    $st = $pdo->prepare("
        SELECT planning_type, status_id, measured_qty, status_date, complete_date, plant_exp_date, site_exp_date,
               plant_qty, site_qty, frame_lifting, glass_lifting, pending_side
        FROM production_order_planning
        WHERE production_order_id = ?
    ");
    $st->execute([$orderId]);
    $byType = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byType[(string) $row['planning_type']] = $row;
    }

    $goiSid = (int) ($byType['glass_order_intimation']['status_id'] ?? 0);
    $goiBase = '';
    if ($goiSid > 0) {
        $sn = $pdo->prepare("SELECT status_name FROM planning_status_masters WHERE id = ? LIMIT 1");
        $sn->execute([$goiSid]);
        $goiRaw = strtolower(trim((string) ($sn->fetchColumn() ?: '')));
        $goiBase = strtolower(trim((string) preg_split('/[·|]/u', $goiRaw)[0]));
    }
    $skipGlassFollow = in_array($goiBase, ['na', 'customer scope'], true);

    foreach ($planningColumns as $ptype => $_lbl) {
        if ($skipGlassFollow && in_array($ptype, ['glass_type_plant_site', 'glass_order', 'glass_received'], true)) {
            continue;
        }
        $row = $byType[$ptype] ?? null;
        if (!$row) {
            return false;
        }
        if ($ptype === 'expected_completion') {
            if (empty($row['status_date'])) {
                return false;
            }
            continue;
        }
        if ($ptype === 'dispatch') {
            if ((int) ($row['status_id'] ?? 0) <= 0 || empty($row['status_date'])) {
                return false;
            }
            continue;
        }
        if ($ptype === 'glass_type_plant_site') {
            $hasPlant = $row['plant_qty'] !== null && $row['plant_qty'] !== '';
            $hasSite = $row['site_qty'] !== null && $row['site_qty'] !== '';
            if (!$hasPlant && !$hasSite) {
                return false;
            }
            continue;
        }
        if ($ptype === 'installation') {
            $frame = trim((string) ($row['frame_lifting'] ?? ''));
            $glass = trim((string) ($row['glass_lifting'] ?? ''));
            $comp = ($row['measured_qty'] !== null && $row['measured_qty'] !== '')
                ? (int) $row['measured_qty']
                : null;
            if ($frame === '' || $glass === '' || $comp === null) {
                return false;
            }
            // Pending install qty → order stays Pending until fully completed
            if ($windowQty > 0 && $comp < $windowQty) {
                return false;
            }
            continue;
        }
        if ((int) ($row['status_id'] ?? 0) <= 0) {
            return false;
        }
    }
    return true;
};

/** Sync production_orders.status: Completed only when every required entry is done. */
$applyProductionOrderWorkStatus = static function (PDO $pdo, int $orderId, int $windowQty) use ($isProductionOrderFullyEntered): string {
    $ready = $isProductionOrderFullyEntered($pdo, $orderId, $windowQty);
    if ($ready) {
        $pdo->prepare("UPDATE production_orders SET status = 'Completed', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([$orderId]);
        return 'Completed';
    }
    $pdo->prepare("UPDATE production_orders SET status = 'Pending', updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'Completed'")
        ->execute([$orderId]);
    $st = $pdo->prepare("SELECT status FROM production_orders WHERE id = ? LIMIT 1");
    $st->execute([$orderId]);
    return trim((string) ($st->fetchColumn() ?: 'Pending'));
};
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
$canUpdatePlanning = [];
foreach ($planningColumns as $ptype => $plabel) {
    $canUpdatePlanning[$ptype] = canUpdatePlanningType($pdo, $ptype);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'delete') {
        if (!$isAdminRole) {
            setFlash('danger', 'Only admin can delete production orders.');
            redirect('pages/production.php');
        }
        requirePermission('production', 'delete');
        try {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                throw new Exception('Invalid order.');
            }
            // Only delete selected order — sub orders (e.g. 2-1) stay; unlink from parent
            $pdo->prepare("UPDATE production_orders SET parent_order_id = NULL WHERE parent_order_id = ?")
                ->execute([$id]);
            $pdo->prepare("DELETE FROM production_order_planning WHERE production_order_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM production_planning_history WHERE production_order_id = ?")->execute([$id]);
            try {
                $pdo->prepare("DELETE FROM production_order_remarks WHERE production_order_id = ?")->execute([$id]);
            } catch (Throwable $eR) {
            }
            $pdo->prepare("DELETE FROM production_orders WHERE id = ?")->execute([$id]);
            setFlash('success', 'Production order deleted.');
        } catch (Throwable $e) {
            setFlash('danger', 'Error: ' . $e->getMessage());
        }
        // Stay on the same list page after delete
        if (isset($_GET['page']) || isset($_GET['per_page'])) {
            $backQs = array_filter(
                array_intersect_key($_GET, array_flip(['site_clearance', 'clearance', 'q', 'order_type', 'work', 'status', 'fpa', 'sort', 'date_from', 'date_to', 'per_page', 'page'])),
                'is_string'
            );
            redirect('pages/production.php?' . http_build_query($backQs));
        }
        redirect('pages/production.php');
    }

    // Admin: clear mistaken planning stage entry (history kept + "Deleted" log)
    if ($action === 'clear_planning_entry') {
        $orderId = (int) ($_POST['production_order_id'] ?? 0);
        $type = trim((string) ($_POST['planning_type'] ?? ''));
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $isAjaxClear = !empty($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');
        try {
            if (!$isAdminRole || !can('production', 'edit')) {
                throw new Exception('Only admin with production edit rights can clear stage entries.');
            }
            if ($orderId <= 0 || $type === '' || !isset($planningColumns[$type])) {
                throw new Exception('Invalid order or planning stage.');
            }
            ensureProductionPlanningExtraCols($pdo);
            $cur = $pdo->prepare("
                SELECT status_id, measured_qty, status_date, complete_date, plant_order_date, plant_vendor_id, plant_estimation_no,
                       plant_qty, site_qty, vendor_id, estimation_no,
                       site_order_date, site_vendor_id, site_estimation_no,
                       reason, frame_lifting, glass_lifting, pending_side, updated_by
                FROM production_order_planning
                WHERE production_order_id = ? AND planning_type = ?
                LIMIT 1
            ");
            $cur->execute([$orderId, $type]);
            $curRow = $cur->fetch(PDO::FETCH_ASSOC);
            if ($type === 'glass_order' && $curRow) {
                $curRow['status_date'] = !empty($curRow['plant_order_date']) ? $curRow['plant_order_date'] : ($curRow['status_date'] ?? null);
                $curRow['vendor_id'] = !empty($curRow['plant_vendor_id']) ? $curRow['plant_vendor_id'] : ($curRow['vendor_id'] ?? null);
                $curRow['estimation_no'] = (isset($curRow['plant_estimation_no']) && trim((string) $curRow['plant_estimation_no']) !== '')
                    ? $curRow['plant_estimation_no']
                    : ($curRow['estimation_no'] ?? null);
            }
            if (!$curRow || (int) ($curRow['status_id'] ?? 0) <= 0) {
                throw new Exception('No entry to clear for this stage.');
            }
            $entryByUserId = (int) ($curRow['updated_by'] ?? 0);
            $oldStatusId = (int) ($curRow['status_id'] ?? 0);
            $oldStatusName = '';
            try {
                $sn = $pdo->prepare("SELECT status_name FROM planning_status_masters WHERE id = ? LIMIT 1");
                $sn->execute([$oldStatusId]);
                $oldStatusName = trim((string) ($sn->fetchColumn() ?: ''));
            } catch (Throwable $eSn) {
            }
            if ($oldStatusName === '') {
                $oldStatusName = 'Entered';
            }
            // Enrich old name with key extras (short)
            $extraBits = [];
            if ($type === 'installation') {
                if (trim((string) ($curRow['frame_lifting'] ?? '')) !== '') {
                    $extraBits[] = 'Frame ' . trim((string) $curRow['frame_lifting']);
                }
                if (trim((string) ($curRow['glass_lifting'] ?? '')) !== '') {
                    $extraBits[] = 'Glass ' . trim((string) $curRow['glass_lifting']);
                }
                if ($curRow['measured_qty'] !== null && $curRow['measured_qty'] !== '') {
                    $extraBits[] = 'Completed ' . (int) $curRow['measured_qty'];
                }
            } elseif (in_array($type, ['final_measurement', 'glass_received', 'glass_type_plant_site'], true)) {
                if ($curRow['measured_qty'] !== null && $curRow['measured_qty'] !== '') {
                    $extraBits[] = 'Qty ' . (int) $curRow['measured_qty'];
                }
                if ($curRow['plant_qty'] !== null && $curRow['plant_qty'] !== '') {
                    $extraBits[] = 'Plant ' . (int) $curRow['plant_qty'];
                }
                if ($curRow['site_qty'] !== null && $curRow['site_qty'] !== '') {
                    $extraBits[] = 'Site ' . (int) $curRow['site_qty'];
                }
            }
            if ($extraBits) {
                $oldStatusName = $oldStatusName . ' · ' . implode(' · ', $extraBits);
            }
            if ($type === 'glass_order') {
                $oldStatusName = buildGlassOrderHistoryLabel(
                    $oldStatusName,
                    $curRow['status_date'] ?? null,
                    glassOrderHistoryVendorName($pdo, $curRow['vendor_id'] ?? 0),
                    $curRow['estimation_no'] ?? null,
                    $curRow['plant_qty'] ?? null,
                    $curRow['site_order_date'] ?? null,
                    glassOrderHistoryVendorName($pdo, $curRow['site_vendor_id'] ?? 0),
                    $curRow['site_estimation_no'] ?? null,
                    $curRow['site_qty'] ?? null
                );
            }
            if (strlen($oldStatusName) > 990) {
                $oldStatusName = substr($oldStatusName, 0, 987) . '...';
            }

            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO production_planning_history
                    (production_order_id, planning_type, old_status_id, new_status_id, old_status_name, new_status_name, changed_by)
                VALUES (?, ?, ?, NULL, ?, ?, ?)
            ")->execute([
                $orderId,
                $type,
                $oldStatusId,
                $oldStatusName,
                'Deleted by admin',
                $userId
            ]);
            $pdo->prepare("DELETE FROM production_order_planning WHERE production_order_id = ? AND planning_type = ?")
                ->execute([$orderId, $type]);

            $winQtyClear = 0;
            try {
                $wqSt = $pdo->prepare("SELECT total_window_qty FROM production_orders WHERE id = ? LIMIT 1");
                $wqSt->execute([$orderId]);
                $winQtyClear = (int) ($wqSt->fetchColumn() ?: 0);
            } catch (Throwable $eWq) {
            }
            $orderStatusOut = $applyProductionOrderWorkStatus($pdo, $orderId, $winQtyClear);
        $pdo->commit();

            $changer = trim((string) ($_SESSION['name'] ?? '')) ?: trim((string) ($_SESSION['username'] ?? '')) ?: 'Admin';
            $label = $planningColumns[$type] ?? 'Planning';
            $successMsg = $label . ' entry cleared.';

            // Notify entry user + stage-mapped users (admin cleared mistaken entry)
            try {
                $orderProjectNo = '';
                $stProj = $pdo->prepare("SELECT project_no FROM production_orders WHERE id = ? LIMIT 1");
                $stProj->execute([$orderId]);
                $orderProjectNo = trim((string) ($stProj->fetchColumn() ?: ''));
                if ($orderProjectNo === '') {
                    $orderProjectNo = 'Order #' . $orderId;
                }
                $notifTitle = 'Entry Delete by Admin';
                $notifMsg = $orderProjectNo . ' — ' . $label . ' entry deleted by ' . $changer
                    . '. Please re-enter if needed.';
                $linkProd = BASE_URL . 'pages/production.php';
                $notifyIds = [];
                if ($entryByUserId > 0) {
                    $notifyIds[$entryByUserId] = $entryByUserId;
                }
                // Stage owners via planning_type_roles
                $stOwn = $pdo->prepare("
                    SELECT DISTINCT u.id
                    FROM planning_type_roles ptr
                    INNER JOIN users u ON u.role_id = ptr.role_id AND u.is_active = 1
                    WHERE ptr.planning_type = ?
                ");
                $stOwn->execute([$type]);
                foreach ($stOwn->fetchAll(PDO::FETCH_COLUMN) ?: [] as $oidN) {
                    $oidN = (int) $oidN;
                    if ($oidN > 0) {
                        $notifyIds[$oidN] = $oidN;
                    }
                }
                foreach ($notifyIds as $nid) {
                    $nid = (int) $nid;
                    if ($nid <= 0 || $nid === $userId) {
                        continue;
                    }
                    pushNotification(
                        $pdo,
                        $nid,
                        $notifTitle,
                        $notifMsg,
                        'System',
                        'production',
                        $orderId,
                        $linkProd,
                        $userId
                    );
                }
            } catch (Throwable $eNotif) {
            }

            $histOut = [];
            try {
                if ($type === 'glass_received' && productionViewerIsGautam()) {
                    $hSt = $pdo->prepare("
                        SELECT old_status_name, new_status_name, created_at, changed_by
                        FROM production_planning_history
                        WHERE production_order_id = ? AND planning_type = ? AND changed_by = ?
                        ORDER BY id DESC
                        LIMIT 8
                    ");
                    $hSt->execute([$orderId, $type, $userId]);
                } else {
                    $hSt = $pdo->prepare("
                        SELECT old_status_name, new_status_name, created_at, changed_by
                        FROM production_planning_history
                        WHERE production_order_id = ? AND planning_type = ?
                        ORDER BY id DESC
                        LIMIT 8
                    ");
                    $hSt->execute([$orderId, $type]);
                }
                $hRows = $hSt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $grOrderedPlant = 0;
                $grOrderedSite = 0;
                if ($type === 'glass_received') {
                    $gtClear = $pdo->prepare("SELECT COALESCE(plant_qty, 0), COALESCE(site_qty, 0) FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site' LIMIT 1");
                    $gtClear->execute([$orderId]);
                    $gtClearRow = $gtClear->fetch(PDO::FETCH_NUM) ?: [0, 0];
                    $grOrderedPlant = (int) ($gtClearRow[0] ?? 0);
                    $grOrderedSite = (int) ($gtClearRow[1] ?? 0);
                }
                $hUids = [];
                foreach ($hRows as $hr) {
                    $cuid = (int) ($hr['changed_by'] ?? 0);
                    if ($cuid > 0) {
                        $hUids[$cuid] = $cuid;
                    }
                }
                $hUsers = [];
                if ($hUids) {
                    $phU = implode(',', array_fill(0, count($hUids), '?'));
                    $uSt = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($phU)");
                    $uSt->execute(array_values($hUids));
                    foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                        $hUsers[(int) $ur['id']] = $ur;
                    }
                }
                foreach ($hRows as $hr) {
                    $cuid = (int) ($hr['changed_by'] ?? 0);
                    $hBy = trim((string) ($hUsers[$cuid]['name'] ?? '')) ?: trim((string) ($hUsers[$cuid]['username'] ?? '')) ?: '—';
                    $fromHist = trim((string) ($hr['old_status_name'] ?? '')) ?: '—';
                    $toHist = trim((string) ($hr['new_status_name'] ?? '')) ?: '—';
                    if ($type === 'glass_order') {
                        $fromHist = formatGlassOrderHistoryLabel($fromHist);
                        $toHist = formatGlassOrderHistoryLabel($toHist);
                    }
                    if ($type === 'glass_received') {
                        $fromHist = filterGlassReceivedHistorySides($fromHist, $grOrderedPlant, $grOrderedSite);
                        $toHist = filterGlassReceivedHistorySides($toHist, $grOrderedPlant, $grOrderedSite);
                    }
                    if ($type === 'glass_received' && productionViewerIsGautam() && ($grOrderedSite > 0 || $grOrderedPlant <= 0)) {
                        $fromHist = stripGlassReceivedPlantHistory($fromHist);
                        $toHist = stripGlassReceivedPlantHistory($toHist);
                    }
                    $histOut[] = [
                        'from' => $fromHist,
                        'to' => $toHist,
                        'by' => $hBy,
                        'at' => !empty($hr['created_at']) ? date('d M Y, h:i A', strtotime($hr['created_at'])) : '—',
                    ];
                }
            } catch (Throwable $eH) {
            }

            if ($isAjaxClear) {
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => true,
                    'msg' => $successMsg,
                    'cleared' => true,
                    'order_id' => $orderId,
                    'planning_type' => $type,
                    'status_id' => 0,
                    'status' => 'Not set',
                    'status_name' => '',
                    'measured_qty' => null,
                    'ordered_qty' => null,
                    'completed_qty' => null,
                    'pending_qty' => null,
                    'window_qty' => null,
                    'status_date' => '',
                    'status_date_disp' => '',
                    'complete_date' => '',
                    'complete_date_disp' => '',
                    'plant_qty' => null,
                    'site_qty' => null,
                    'frame_lifting' => '',
                    'glass_lifting' => '',
                    'pending_side' => '',
                    'vendor_id' => null,
                    'vendor_name' => '',
                    'estimation_no' => '',
                    'reason' => '',
                    'updated_by_id' => $userId,
                    'by' => '',
                    'at' => '',
                    'order_status' => $orderStatusOut,
                    'history' => $histOut,
                ]);
                exit;
            }
            setFlash('success', $successMsg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
        $pdo->rollBack();
            }
            if ($isAjaxClear) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
                exit;
            }
        setFlash('danger', 'Error: ' . $e->getMessage());
    }
        redirect('pages/production.php');
    }

    if ($action === 'update_planning') {
        $orderId = (int) ($_POST['production_order_id'] ?? 0);
        $type = trim((string) ($_POST['planning_type'] ?? 'raw_material'));
        $statusId = (int) ($_POST['status_id'] ?? 0);
        $userId = (int) ($_SESSION['user_id'] ?? 0);

        try {
            $ordScopeSt = $pdo->prepare("SELECT id, customer_id, inquiry_id, lead_name, COALESCE(installation_client_scope, 0) AS installation_client_scope FROM production_orders WHERE id = ? LIMIT 1");
            $ordScopeSt->execute([$orderId]);
            $ordScopeRow = $ordScopeSt->fetch(PDO::FETCH_ASSOC) ?: [];
            $isClientScopeOrder = !empty($ordScopeRow['installation_client_scope']);
            if ($isClientScopeOrder && $isGautamUser) {
                throw new Exception('This order is Installation in Client Scope (handled by Lead Person).');
            }
            $allowClientScopeLeadStage = ($isClientScopeOrder && in_array($type, ['final_measurement', 'installation'], true) && isAssignedLeadForProductionOrder($pdo, $ordScopeRow, $userId));
            if (!$allowClientScopeLeadStage && !canUpdatePlanningType($pdo, $type, $userId)) {
                throw new Exception('You are not allowed to update this planning status.');
            }
            // After Final Production Approval is Hold, only admin / super admin may update entries
            $holdAdminRole = in_array((string) ($_SESSION['role_slug'] ?? ''), ['super_admin', 'admin'], true);
            if (!$holdAdminRole && $orderId > 0) {
                $holdSt = $pdo->prepare("
                    SELECT pps.status_name
                    FROM production_order_planning pop
                    LEFT JOIN planning_status_masters pps ON pps.id = pop.status_id
                    WHERE pop.production_order_id = ?
                      AND pop.planning_type = 'final_production_approval'
                    ORDER BY pop.updated_at DESC
                    LIMIT 1
                ");
                $holdSt->execute([$orderId]);
                $holdStatusName = strtolower(trim((string) ($holdSt->fetchColumn() ?: '')));
                if ($holdStatusName === 'hold') {
                    throw new Exception('Final Production Approval is on Hold. You cannot update entries.');
                }
            }
            // Stages after Final Production Approval unlock only on Go ahead / Priority
            // Super admin may bypass stage gates (UI already unlocks for them)
            $bypassGates = (($_SESSION['role_slug'] ?? '') === 'super_admin');
            // Gautam Final Measurement unlocks only after Marshal/Lead Informing to take Measurements (ignored for Client Scope orders)
            if (!$bypassGates && $type === 'final_measurement' && !$isClientScopeOrder) {
                $miChk = $pdo->prepare("SELECT status_id FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'measurement_inform' AND status_id IS NOT NULL LIMIT 1");
                $miChk->execute([$orderId]);
                if (!(int) $miChk->fetchColumn()) {
                    throw new Exception('Informing to take Measurements must be set before Final Measurement entry.');
                }
            }
            if (!$bypassGates && in_array($type, $fpaGateStages, true)) {
                $fpaChk = $pdo->prepare("
                    SELECT pps.status_name
                    FROM production_order_planning pop
                    JOIN planning_status_masters pps ON pps.id = pop.status_id
                    WHERE pop.production_order_id = ? AND pop.planning_type = 'final_production_approval'
                    ORDER BY pop.updated_at DESC
                    LIMIT 1
                ");
                $fpaChk->execute([$orderId]);
                $fpaChkName = strtolower(trim((string) ($fpaChk->fetchColumn() ?: '')));
                if (!in_array($fpaChkName, ['go ahead', 'priority'], true)) {
                    throw new Exception('Final Production Approval must be Go ahead or Priority before this entry.');
                }
            }
            if (!$bypassGates && $type === 'production_report_print') {
                $fpsCompChk = $pdo->prepare("
                    SELECT p.complete_date, s.status_name
                    FROM production_order_planning p
                    LEFT JOIN planning_status_masters s ON s.id = p.status_id
                    WHERE p.production_order_id = ? AND p.planning_type = 'final_production_size'
                    LIMIT 1
                ");
                $fpsCompChk->execute([$orderId]);
                $fpsCompRow = $fpsCompChk->fetch(PDO::FETCH_ASSOC) ?: [];
                $fpsIsComplete = !empty($fpsCompRow['complete_date'])
                    || strcasecmp(trim((string) ($fpsCompRow['status_name'] ?? '')), 'Complete') === 0;
                if (!$fpsIsComplete) {
                    throw new Exception('Final Production Size must be marked Complete before Production Report Print entry.');
                }
            }
            // Marshal Production Report Cross check unlocks only after Dolly + Disha entries
            if (!$bypassGates && $type === 'production_report_cross_check') {
                $preChk = $pdo->prepare("
                    SELECT
                        SUM(CASE WHEN planning_type = 'final_production_size' AND status_id IS NOT NULL THEN 1 ELSE 0 END) AS dolly_ok,
                        SUM(CASE WHEN planning_type = 'production_report_print' AND status_id IS NOT NULL THEN 1 ELSE 0 END) AS disha_ok
                    FROM production_order_planning
                    WHERE production_order_id = ?
                      AND planning_type IN ('final_production_size', 'production_report_print')
                ");
                $preChk->execute([$orderId]);
                $preRow = $preChk->fetch(PDO::FETCH_ASSOC) ?: [];
                if ((int) ($preRow['dolly_ok'] ?? 0) < 1 || (int) ($preRow['disha_ok'] ?? 0) < 1) {
                    throw new Exception('Final Production Size and Production Report Print must be completed first.');
                }
            }
            // Jay Production Planning as per Report unlocks only after Production Report Cross check
            if (!$bypassGates && $type === 'production_planning_report') {
                $ccChk = $pdo->prepare("SELECT status_id FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'production_report_cross_check' AND status_id IS NOT NULL LIMIT 1");
                $ccChk->execute([$orderId]);
                if (!(int) $ccChk->fetchColumn()) {
                    throw new Exception('Production Report Cross check must be completed first.');
                }
            }
            // Material Coating unlocks only after Production Planning as per Report (Jay)
            if (!$bypassGates && $type === 'material_coating') {
                $pprChk = $pdo->prepare("SELECT status_id FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'production_planning_report' AND status_id IS NOT NULL LIMIT 1");
                $pprChk->execute([$orderId]);
                if (!(int) $pprChk->fetchColumn()) {
                    $pprProjLabel = '';
                    try {
                        $stP = $pdo->prepare("SELECT project_no, project_name FROM production_orders WHERE id = ? LIMIT 1");
                        $stP->execute([$orderId]);
                        $pr = $stP->fetch(PDO::FETCH_ASSOC) ?: [];
                        $pn = trim((string) ($pr['project_no'] ?? ''));
                        $pm = trim((string) ($pr['project_name'] ?? ''));
                        $pprProjLabel = $pn !== '' ? ($pn . ($pm !== '' ? (' — ' . $pm) : '')) : $pm;
                    } catch (Throwable $eP) {
                    }
                    throw new Exception(
                        'Jay has not entered Production Planning as per Report yet'
                        . ($pprProjLabel !== '' ? (' for ' . $pprProjLabel) : '')
                        . '.'
                    );
                }
            }
            // Quality Check: all prior stage cards must be entered
            if (!$bypassGates && $type === 'quality_check') {
                $qcSetMap = [];
                $stQc = $pdo->prepare("
                    SELECT planning_type, status_id
                    FROM production_order_planning
                    WHERE production_order_id = ? AND status_id IS NOT NULL
                ");
                $stQc->execute([$orderId]);
                foreach ($stQc->fetchAll(PDO::FETCH_ASSOC) ?: [] as $qr) {
                    $qcSetMap[(string) $qr['planning_type']] = [
                        'set' => true,
                        'status_name' => '',
                    ];
                }
                // Need GOI status name for glass skip
                try {
                    $stGoi = $pdo->prepare("
                        SELECT pps.status_name
                        FROM production_order_planning pop
                        LEFT JOIN planning_status_masters pps ON pps.id = pop.status_id
                        WHERE pop.production_order_id = ? AND pop.planning_type = 'glass_order_intimation'
                        LIMIT 1
                    ");
                    $stGoi->execute([$orderId]);
                    $goiNm = trim((string) ($stGoi->fetchColumn() ?: ''));
                    if ($goiNm !== '') {
                        $qcSetMap['glass_order_intimation'] = ['set' => true, 'status_name' => $goiNm, 'status' => $goiNm];
                    }
                } catch (Throwable $eGoi) {
                }
                $qcMiss = $findQcMissingPrior($qcSetMap);
                if ($qcMiss) {
                    $qcProjLabel = '';
                    try {
                        $stP = $pdo->prepare("SELECT project_no, project_name FROM production_orders WHERE id = ? LIMIT 1");
                        $stP->execute([$orderId]);
                        $pr = $stP->fetch(PDO::FETCH_ASSOC) ?: [];
                        $pn = trim((string) ($pr['project_no'] ?? ''));
                        $pm = trim((string) ($pr['project_name'] ?? ''));
                        $qcProjLabel = $pn !== '' ? ($pn . ($pm !== '' ? (' — ' . $pm) : '')) : $pm;
                    } catch (Throwable $eP) {
                    }
                    throw new Exception(
                        $qcMiss['owner'] . ' has not entered ' . $qcMiss['label'] . ' yet'
                        . ($qcProjLabel !== '' ? (' for ' . $qcProjLabel) : '')
                        . '.'
                    );
                }
            }
            // Installation / Frame & Glass Lifting unlock after Jay Dispatch
            if (!$bypassGates && in_array($type, $dispatchGateStages, true)) {
                $dispChk = $pdo->prepare("
                    SELECT status_id, status_date
                    FROM production_order_planning
                    WHERE production_order_id = ? AND planning_type = 'dispatch'
                    LIMIT 1
                ");
                $dispChk->execute([$orderId]);
                $dispRow = $dispChk->fetch(PDO::FETCH_ASSOC) ?: [];
                if (!(int) ($dispRow['status_id'] ?? 0) || empty($dispRow['status_date'])) {
                    throw new Exception('Dispatch Status & Date must be set before this entry.');
                }
            }
            if ($orderId <= 0) {
                throw new Exception('Production order is required.');
            }

            $orderChk = $pdo->prepare("SELECT id, project_no, total_window_qty, dispatch_date FROM production_orders WHERE id = ?");
            $orderChk->execute([$orderId]);
            $orderRow = $orderChk->fetch(PDO::FETCH_ASSOC);
            if (!$orderRow) {
                throw new Exception('Production order not found.');
            }
            $orderProjectNo = (string) ($orderRow['project_no'] ?? '');
            $orderWindowQty = (int) ($orderRow['total_window_qty'] ?? 0);
            $orderPlannedDispatch = !empty($orderRow['dispatch_date']) ? (string) $orderRow['dispatch_date'] : '';

            ensureProductionPlanningExtraCols($pdo);

            $plantStatusId = 0;
            $siteStatusId = 0;
            $grOrderedPlant = 0;
            $grOrderedSite = 0;
            $goOrdP = 0;
            $goOrdS = 0;
            if ($type === 'glass_received') {
                $orderedChkEarly = $pdo->prepare("
                    SELECT COALESCE(plant_qty, 0) AS ordered_plant, COALESCE(site_qty, 0) AS ordered_site
                    FROM production_order_planning
                    WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
                    LIMIT 1
                ");
                $orderedChkEarly->execute([$orderId]);
                $orderedEarly = $orderedChkEarly->fetch(PDO::FETCH_ASSOC) ?: [];
                $grOrderedPlant = (int) ($orderedEarly['ordered_plant'] ?? 0);
                $grOrderedSite = (int) ($orderedEarly['ordered_site'] ?? 0);

                $prevGrSt = $pdo->prepare("
                    SELECT status_id, plant_status_id, site_status_id
                    FROM production_order_planning
                    WHERE production_order_id = ? AND planning_type = 'glass_received'
                    LIMIT 1
                ");
                $prevGrSt->execute([$orderId]);
                $prevGr = $prevGrSt->fetch(PDO::FETCH_ASSOC) ?: [];
                $prevPlantStatusId = (int) ($prevGr['plant_status_id'] ?? 0);
                $prevSiteStatusId = (int) ($prevGr['site_status_id'] ?? 0);
                $postedPlantStatusId = (int) ($_POST['plant_status_id'] ?? 0);
                $postedSiteStatusId = (int) ($_POST['site_status_id'] ?? 0);
                $needPlantSide = $grOrderedPlant > 0 || $grOrderedSite <= 0;
                $needSiteSide = $grOrderedSite > 0 || $grOrderedPlant <= 0;

                if ($isGautamUser && !$isAdminRole) {
                    $plantStatusId = $prevPlantStatusId;
                    $siteStatusId = $needSiteSide ? $postedSiteStatusId : $prevSiteStatusId;
                } else {
                    $plantStatusId = $needPlantSide ? $postedPlantStatusId : $prevPlantStatusId;
                    $siteStatusId = $needSiteSide ? $postedSiteStatusId : $prevSiteStatusId;
                }
                if ($needPlantSide && $plantStatusId > 0 && glassReceivedStatusNameById($pdo, $plantStatusId) === '') {
                    throw new Exception('Selected plant status is invalid.');
                }
                if ($needSiteSide && $siteStatusId > 0 && glassReceivedStatusNameById($pdo, $siteStatusId) === '') {
                    throw new Exception('Selected site status is invalid.');
                }
                if (!$needPlantSide) {
                    $plantStatusId = 0;
                }
                if (!$needSiteSide) {
                    $siteStatusId = 0;
                }
                $combinedGr = glassReceivedCombinedStatus($pdo, $plantStatusId, $siteStatusId, $grOrderedPlant, $grOrderedSite);
                $statusId = (int) ($combinedGr['id'] ?? 0);
            } elseif ($type === 'glass_order') {
                $orderedGoEarlySt = $pdo->prepare("
                    SELECT COALESCE(plant_qty, 0) AS ordered_plant, COALESCE(site_qty, 0) AS ordered_site
                    FROM production_order_planning
                    WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
                    LIMIT 1
                ");
                $orderedGoEarlySt->execute([$orderId]);
                $orderedGoEarly = $orderedGoEarlySt->fetch(PDO::FETCH_ASSOC) ?: [];
                $goOrdP = (int) ($orderedGoEarly['ordered_plant'] ?? 0);
                $goOrdS = (int) ($orderedGoEarly['ordered_site'] ?? 0);
                $needGoPlant = $goOrdP > 0 || $goOrdS <= 0;
                $needGoSite = $goOrdS > 0;

                $postedGoPlantSid = (int) ($_POST['plant_status_id'] ?? 0);
                $postedGoSiteSid = (int) ($_POST['site_status_id'] ?? 0);
                if ($postedGoPlantSid <= 0 && $needGoPlant && $statusId > 0) {
                    $postedGoPlantSid = $statusId;
                }
                if ($postedGoSiteSid <= 0 && $needGoSite && $statusId > 0 && !$needGoPlant) {
                    $postedGoSiteSid = $statusId;
                }
                $goStChk = $pdo->prepare("SELECT id, status_name FROM planning_status_masters WHERE id = ? AND type = 'glass_order' AND is_active = 1 LIMIT 1");
                $plantStatusId = 0;
                $siteStatusId = 0;
                $goPlantStatusName = '';
                $goSiteStatusName = '';
                if ($needGoPlant && $postedGoPlantSid > 0) {
                    $goStChk->execute([$postedGoPlantSid]);
                    $pRowGo = $goStChk->fetch(PDO::FETCH_ASSOC);
                    if (!$pRowGo) {
                        throw new Exception('Selected plant status is invalid.');
                    }
                    $plantStatusId = (int) $pRowGo['id'];
                    $goPlantStatusName = (string) $pRowGo['status_name'];
                }
                if ($needGoSite && $postedGoSiteSid > 0) {
                    $goStChk->execute([$postedGoSiteSid]);
                    $sRowGo = $goStChk->fetch(PDO::FETCH_ASSOC);
                    if (!$sRowGo) {
                        throw new Exception('Selected site status is invalid.');
                    }
                    $siteStatusId = (int) $sRowGo['id'];
                    $goSiteStatusName = (string) $sRowGo['status_name'];
                }
                if ($plantStatusId <= 0 && $siteStatusId <= 0) {
                    throw new Exception('Please select at least one status.');
                }
                $statusId = $plantStatusId > 0 ? $plantStatusId : $siteStatusId;
            }

            // Qty/date-only stages: auto status "Entered"
            if (in_array($type, ['glass_type_plant_site', 'expected_completion', 'installation'], true) && $statusId <= 0) {
                $autoSt = $pdo->prepare("SELECT id FROM planning_status_masters WHERE type = ? AND status_name = 'Entered' AND is_active = 1 LIMIT 1");
                $autoSt->execute([$type]);
                $statusId = (int) ($autoSt->fetchColumn() ?: 0);
                if ($statusId <= 0) {
                    $pdo->prepare("INSERT IGNORE INTO planning_status_masters (type, status_name, display_order, is_active) VALUES (?, 'Entered', 1, 1)")->execute([$type]);
                    $autoSt->execute([$type]);
                    $statusId = (int) ($autoSt->fetchColumn() ?: 0);
                }
            }
            if ($statusId <= 0) {
                throw new Exception('Production order and status are required.');
            }

            $statusChk = $pdo->prepare("SELECT id, status_name FROM planning_status_masters WHERE id = ? AND type = ? AND is_active = 1");
            $statusChk->execute([$statusId, $type]);
            $newStatus = $statusChk->fetch(PDO::FETCH_ASSOC);
            if (!$newStatus) {
                throw new Exception('Selected planning status is invalid.');
            }

            $measuredQty = null;
            $statusDate = null;
            $completeDate = null;
            $plantQty = null;
            $siteQty = null;
            if (!isset($plantStatusId)) {
                $plantStatusId = 0;
            }
            if (!isset($siteStatusId)) {
                $siteStatusId = 0;
            }
            $vendorId = null;
            $estimationNo = null;
            $siteOrderDate = null;
            $siteVendorId = null;
            $siteEstimationNo = null;
            $vendorNameHist = '';
            $siteVendorNameHist = '';
            $frameLifting = null;
            $glassLifting = null;
            $pendingSide = null;
            $orderStatusOut = null;
            // Installation reason (stored on planning row); order Remarks stay separate
            $reason = null;
            if ($type === 'glass_order') {
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                if ($sd !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Glass order date is invalid.');
                }
                $statusDate = $sd !== '' ? $sd : null;
                $vendorIdRaw = (int) ($_POST['vendor_id'] ?? 0);
                if ($vendorIdRaw > 0) {
                    ensureGlassVendorsSchema($pdo);
                    $vChk = $pdo->prepare("SELECT id FROM glass_vendors WHERE id = ? AND is_active = 1 LIMIT 1");
                    $vChk->execute([$vendorIdRaw]);
                    if (!(int) $vChk->fetchColumn()) {
                        throw new Exception('Selected glass vendor is invalid.');
                    }
                    $vendorId = $vendorIdRaw;
                } else {
                    $vendorId = null;
                }
                $estRaw = trim((string) ($_POST['estimation_no'] ?? ''));
                if (strlen($estRaw) > 120) {
                    throw new Exception('Estimation number is too long.');
                }
                $estimationNo = $estRaw !== '' ? $estRaw : null;
                $pqGo = trim((string) ($_POST['plant_qty'] ?? ''));
                $sqGo = trim((string) ($_POST['site_qty'] ?? ''));
                if ($pqGo !== '' && !ctype_digit($pqGo)) {
                    throw new Exception('Plant quantity is invalid.');
                }
                if ($sqGo !== '' && !ctype_digit($sqGo)) {
                    throw new Exception('Site quantity is invalid.');
                }
                $plantQty = $pqGo !== '' ? (int) $pqGo : null;
                $siteQty = $sqGo !== '' ? (int) $sqGo : null;
                if (($plantQty !== null && $plantQty > 0) || ($siteQty !== null && $siteQty > 0)) {
                    $orderedGoChk = $pdo->prepare("
                        SELECT COALESCE(plant_qty, 0) AS ordered_plant, COALESCE(site_qty, 0) AS ordered_site
                        FROM production_order_planning
                        WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
                        LIMIT 1
                    ");
                    $orderedGoChk->execute([$orderId]);
                    $orderedGoRow = $orderedGoChk->fetch(PDO::FETCH_ASSOC);
                    if ($orderedGoRow !== false) {
                        $orderedGoPlant = (int) ($orderedGoRow['ordered_plant'] ?? 0);
                        $orderedGoSite = (int) ($orderedGoRow['ordered_site'] ?? 0);
                        if ($plantQty !== null && $plantQty > $orderedGoPlant) {
                            throw new Exception('Plant qty (' . $plantQty . ') cannot exceed Ordered Plant Qty (' . $orderedGoPlant . ').');
                        }
                        if ($siteQty !== null && $siteQty > $orderedGoSite) {
                            throw new Exception('Site qty (' . $siteQty . ') cannot exceed Ordered Site Qty (' . $orderedGoSite . ').');
                        }
                    }
                }
                $sod = trim((string) ($_POST['site_order_date'] ?? ''));
                if ($sod !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sod)) {
                    throw new Exception('Site glass order date is invalid.');
                }
                $siteOrderDate = $sod !== '' ? $sod : null;
                $svidRaw = (int) ($_POST['site_vendor_id'] ?? 0);
                if ($svidRaw > 0) {
                    ensureGlassVendorsSchema($pdo);
                    $svChk = $pdo->prepare("SELECT id FROM glass_vendors WHERE id = ? AND is_active = 1 LIMIT 1");
                    $svChk->execute([$svidRaw]);
                    if (!(int) $svChk->fetchColumn()) {
                        throw new Exception('Selected site glass vendor is invalid.');
                    }
                    $siteVendorId = $svidRaw;
                } else {
                    $siteVendorId = null;
                }
                $sestRaw = trim((string) ($_POST['site_estimation_no'] ?? ''));
                if (strlen($sestRaw) > 120) {
                    throw new Exception('Site estimation number is too long.');
                }
                $siteEstimationNo = $sestRaw !== '' ? $sestRaw : null;
                $plantIsOrderDone = strcasecmp(trim((string) ($goPlantStatusName ?? '')), 'Order Done') === 0;
                $siteIsOrderDone = strcasecmp(trim((string) ($goSiteStatusName ?? '')), 'Order Done') === 0;
                if ($plantIsOrderDone && !empty($needGoPlant)) {
                    if (!$vendorId) {
                        throw new Exception('Plant Glass Vendor is required when Plant status is Order Done.');
                    }
                    if ($estimationNo === null || $estimationNo === '') {
                        throw new Exception('Plant Glass Estimation No. is required when Plant status is Order Done.');
                    }
                }
                if ($siteIsOrderDone && !empty($needGoSite)) {
                    if (!$siteVendorId) {
                        throw new Exception('Site Glass Vendor is required when Site status is Order Done.');
                    }
                    if ($siteEstimationNo === null || $siteEstimationNo === '') {
                        throw new Exception('Site Glass Estimation No. is required when Site status is Order Done.');
                    }
                }
            } elseif ($type === 'glass_type_plant_site') {
                $gtLocksEarly = glassTypeOrderedSideLocks($pdo, $orderId);
                $gtAdminCanEdit = productionUserIsAdminRole($pdo, (int) ($_SESSION['user_id'] ?? 0));
                if (!$gtAdminCanEdit && (!empty($gtLocksEarly['plant']) || !empty($gtLocksEarly['site']))) {
                    $gtKeep = $pdo->prepare("SELECT plant_qty, site_qty, plant_exp_date, site_exp_date, status_date, complete_date FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site' LIMIT 1");
                    $gtKeep->execute([$orderId]);
                    $gtKeepRow = $gtKeep->fetch(PDO::FETCH_ASSOC) ?: [];
                    $postedPlantQty = trim((string) ($_POST['plant_qty'] ?? ''));
                    $postedSiteQty = trim((string) ($_POST['site_qty'] ?? ''));
                    $postedPlantExp = glassTypeExpYmd($_POST['plant_exp_date'] ?? ($_POST['status_date'] ?? ''));
                    $postedSiteExp = glassTypeExpYmd($_POST['site_exp_date'] ?? ($_POST['complete_date'] ?? ''));
                    $keptPlantQty = (int) ($gtKeepRow['plant_qty'] ?? 0);
                    $keptSiteQty = (int) ($gtKeepRow['site_qty'] ?? 0);
                    $keptPlantExp = glassTypeExpYmd(($gtKeepRow['plant_exp_date'] ?? '') !== '' ? $gtKeepRow['plant_exp_date'] : ($gtKeepRow['status_date'] ?? ''));
                    $keptSiteExp = glassTypeExpYmd(($gtKeepRow['site_exp_date'] ?? '') !== '' ? $gtKeepRow['site_exp_date'] : ($gtKeepRow['complete_date'] ?? ''));
                    $plantChanged = !empty($gtLocksEarly['plant']) && (
                        (int) ($postedPlantQty !== '' ? $postedPlantQty : 0) !== $keptPlantQty
                        || $postedPlantExp !== $keptPlantExp
                    );
                    $siteChanged = !empty($gtLocksEarly['site']) && (
                        (int) ($postedSiteQty !== '' ? $postedSiteQty : 0) !== $keptSiteQty
                        || $postedSiteExp !== $keptSiteExp
                    );
                    if ($plantChanged || $siteChanged) {
                        throw new Exception(glassTypeOrderedLockMessage([
                            'plant' => $plantChanged,
                            'site' => $siteChanged,
                        ]));
                    }
                }
                // Plant / Site ordered qty optional (not compulsory)
                $pq = trim((string) ($_POST['plant_qty'] ?? ''));
                $sq = trim((string) ($_POST['site_qty'] ?? ''));
                if ($pq !== '' && !ctype_digit($pq)) {
                    throw new Exception('Glass ordered plant quantity is invalid.');
                }
                if ($sq !== '' && !ctype_digit($sq)) {
                    throw new Exception('Glass ordered site quantity is invalid.');
                }
                $plantQty = $pq !== '' ? (int) $pq : 0;
                $siteQty = $sq !== '' ? (int) $sq : 0;
                $measuredQty = null;
                // Plant/Site expected delivery dates (merged from glass_exp_delivery)
                $plantExp = trim((string) ($_POST['plant_exp_date'] ?? ($_POST['status_date'] ?? '')));
                $siteExp = trim((string) ($_POST['site_exp_date'] ?? ($_POST['complete_date'] ?? '')));
                if ($plantQty > 0) {
                    if ($plantExp === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $plantExp)) {
                        throw new Exception('Glass expected delivery date Plant is required when Plant Qty is greater than 0.');
                    }
                    $statusDate = $plantExp;
                } else {
                    $statusDate = null;
                }
                if ($siteQty > 0) {
                    if ($siteExp === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $siteExp)) {
                        throw new Exception('Glass expected delivery date Site is required when Site Qty is greater than 0.');
                    }
                    $completeDate = $siteExp;
                } else {
                    $completeDate = null;
                }
            } elseif ($type === 'glass_exp_delivery') {
                throw new Exception('Glass exp.delivery is merged into Glass Type / Ordered Qty / Exp. Delivery. Please update that stage.');
            } elseif ($type === 'expected_completion') {
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                if ($sd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Expected Completion Date is required.');
                }
                $statusDate = $sd;
            } elseif ($type === 'dispatch') {
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                if ($sd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Dispatch date is required.');
                }
                $statusDate = $sd;
            } elseif ($type === 'installation') {
                $frameLifting = trim((string) ($_POST['frame_lifting'] ?? ''));
                $glassLifting = trim((string) ($_POST['glass_lifting'] ?? ''));
                $liftOk = ['Complete', 'Pending'];
                if ($frameLifting !== '' && !in_array($frameLifting, $liftOk, true)) {
                    throw new Exception('Frame Lifting status is invalid.');
                }
                if ($glassLifting !== '' && !in_array($glassLifting, $liftOk, true)) {
                    throw new Exception('Glass Lifting status is invalid.');
                }
                $mq = trim((string) ($_POST['measured_qty'] ?? ''));
                if ($mq === '' || !ctype_digit($mq)) {
                    throw new Exception('Completed quantity is required.');
                }
                $measuredQty = (int) $mq;
                if ($measuredQty < 0) {
                    throw new Exception('Completed quantity is invalid.');
                }
                if ($orderWindowQty > 0 && $measuredQty > $orderWindowQty) {
                    throw new Exception('Completed quantity cannot exceed total windows (' . $orderWindowQty . ').');
                }
                $pendingQtyChk = max(0, $orderWindowQty - $measuredQty);
                $pendingSideRaw = trim((string) ($_POST['pending_side'] ?? ''));
                $pendingSide = in_array($pendingSideRaw, ['client', 'own'], true) ? $pendingSideRaw : null;
                $reasonRaw = trim((string) ($_POST['reason'] ?? $_POST['remark'] ?? ''));
                if (strlen($reasonRaw) > 500) {
                    throw new Exception('Reason cannot exceed 500 characters.');
                }
                $reason = $reasonRaw !== '' ? $reasonRaw : null;
                if ($pendingQtyChk === 0) {
                    // Full completed qty → installation complete (lifting auto Complete)
                    $frameLifting = 'Complete';
                    $glassLifting = 'Complete';
                }
            } elseif ($type === 'material_lifting' || $type === 'glass_lifting') {
                throw new Exception('Material/Glass Lifting is merged into Installation / Frame & Glass Lifting. Please update that stage.');
            } elseif ($type === 'glass_received') {
                // Plant / Site received qty optional (not compulsory)
                $pq = trim((string) ($_POST['plant_qty'] ?? ''));
                $sq = trim((string) ($_POST['site_qty'] ?? ''));
                if ($pq !== '' && !ctype_digit($pq)) {
                    throw new Exception('Plant received quantity is invalid.');
                }
                if ($sq !== '' && !ctype_digit($sq)) {
                    throw new Exception('Site received quantity is invalid.');
                }
                $plantQty = $pq !== '' ? (int) $pq : 0;
                $siteQty = $sq !== '' ? (int) $sq : 0;
                if ($isGautamUser && !$isAdminRole) {
                    $prevPlantSt = $pdo->prepare("SELECT COALESCE(plant_qty, 0) FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'glass_received' LIMIT 1");
                    $prevPlantSt->execute([$orderId]);
                    $plantQty = (int) ($prevPlantSt->fetchColumn() ?: 0);
                }
                if ($plantQty < 0 || $siteQty < 0) {
                    throw new Exception('Received quantities are invalid.');
                }
                $measuredQty = $plantQty + $siteQty; // total for legacy display
                $orderedChk = $pdo->prepare("
                    SELECT COALESCE(plant_qty, 0) AS ordered_plant, COALESCE(site_qty, 0) AS ordered_site
                    FROM production_order_planning
                    WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
                    LIMIT 1
                ");
                $orderedChk->execute([$orderId]);
                $orderedRow = $orderedChk->fetch(PDO::FETCH_ASSOC);
                if ($orderedRow !== false) {
                    $orderedPlant = (int) ($orderedRow['ordered_plant'] ?? 0);
                    $orderedSite = (int) ($orderedRow['ordered_site'] ?? 0);
                    if ($plantQty > $orderedPlant) {
                        throw new Exception('Plant received (' . $plantQty . ') cannot exceed Ordered Plant Qty (' . $orderedPlant . ').');
                    }
                    if ($siteQty > $orderedSite) {
                        throw new Exception('Site received (' . $siteQty . ') cannot exceed Ordered Site Qty (' . $orderedSite . ').');
                    }
                }
            } elseif ($type === 'final_measurement') {
                $mq = trim((string) ($_POST['measured_qty'] ?? ''));
                $sd = trim((string) ($_POST['status_date'] ?? ''));
                $statusNameLower = strtolower(trim((string) $newStatus['status_name']));

                // Complete → always full window qty (even after Partial entry)
                if ($statusNameLower === 'complete') {
                    if ($orderWindowQty <= 0) {
                        throw new Exception('Total window quantity is missing for this order.');
                    }
                    $measuredQty = $orderWindowQty;
                } else {
                    // Partial → qty must be less than full Windows (full qty = use Complete)
                    if ($mq === '' || !ctype_digit($mq)) {
                        throw new Exception('Measured window quantity is required.');
                    }
                    $measuredQty = (int) $mq;
                    if ($measuredQty <= 0) {
                        throw new Exception('For Partial status, measured quantity must be greater than 0.');
                    }
                    if ($orderWindowQty > 0 && $measuredQty >= $orderWindowQty) {
                        throw new Exception('For Partial status, measured quantity must be less than total windows (' . $orderWindowQty . '). Select Complete for full quantity.');
                    }
                }
                if ($sd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd)) {
                    throw new Exception('Final measurement date is required.');
                }
                $statusDate = $sd;
            } elseif (in_array($type, $dateOnlyStages, true)) {
                // One date field: Received → status_date, Complete → complete_date
                $statusNameLower = strtolower(trim((string) $newStatus['status_name']));
                $oneDate = trim((string) ($_POST['status_date'] ?? ''));
                if ($oneDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $oneDate)) {
                    throw new Exception('Date is required.');
                }
                $curPeek = $pdo->prepare("SELECT status_date, complete_date FROM production_order_planning WHERE production_order_id = ? AND planning_type = ?");
                $curPeek->execute([$orderId, $type]);
                $peek = $curPeek->fetch(PDO::FETCH_ASSOC) ?: [];
                $prevReceived = !empty($peek['status_date']) ? date('Y-m-d', strtotime((string) $peek['status_date'])) : null;
                $prevComplete = !empty($peek['complete_date']) ? date('Y-m-d', strtotime((string) $peek['complete_date'])) : null;

                if ($statusNameLower === 'received') {
                    $statusDate = $oneDate;
                    $completeDate = $prevComplete;
                } elseif ($statusNameLower === 'complete') {
                    $completeDate = $oneDate;
                    $statusDate = $prevReceived;
                } else {
                    throw new Exception('Invalid status. Please select Received or Complete.');
                }
            }

            $cur = $pdo->prepare("SELECT status_id, plant_status_id, site_status_id, measured_qty, status_date, complete_date, plant_exp_date, site_exp_date, plant_order_date, plant_vendor_id, plant_estimation_no, plant_qty, site_qty, vendor_id, estimation_no, site_order_date, site_vendor_id, site_estimation_no, reason, frame_lifting, glass_lifting, pending_side, updated_by FROM production_order_planning WHERE production_order_id = ? AND planning_type = ?");
            $cur->execute([$orderId, $type]);
            $curRow = $cur->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($type === 'glass_order' && $curRow) {
                $curRow['status_date'] = !empty($curRow['plant_order_date']) ? $curRow['plant_order_date'] : ($curRow['status_date'] ?? null);
                $curRow['vendor_id'] = !empty($curRow['plant_vendor_id']) ? $curRow['plant_vendor_id'] : ($curRow['vendor_id'] ?? null);
                $curRow['estimation_no'] = (isset($curRow['plant_estimation_no']) && trim((string) $curRow['plant_estimation_no']) !== '')
                    ? $curRow['plant_estimation_no']
                    : ($curRow['estimation_no'] ?? null);
            }
            if ($type === 'glass_type_plant_site' && !productionUserIsAdminRole($pdo, (int) ($_SESSION['user_id'] ?? 0))) {
                $gtLocks = glassTypeOrderedSideLocks($pdo, $orderId);
                if (!empty($gtLocks['plant'])) {
                    $plantQty = (int) ($curRow['plant_qty'] ?? 0);
                    $keptPlantExp = glassTypeExpYmd(($curRow['plant_exp_date'] ?? '') !== '' ? $curRow['plant_exp_date'] : ($curRow['status_date'] ?? ''));
                    $statusDate = $plantQty > 0 && $keptPlantExp !== '' ? $keptPlantExp : null;
                }
                if (!empty($gtLocks['site'])) {
                    $siteQty = (int) ($curRow['site_qty'] ?? 0);
                    $keptSiteExp = glassTypeExpYmd(($curRow['site_exp_date'] ?? '') !== '' ? $curRow['site_exp_date'] : ($curRow['complete_date'] ?? ''));
                    $completeDate = $siteQty > 0 && $keptSiteExp !== '' ? $keptSiteExp : null;
                }
            }
            $oldStatusId = $curRow ? (int) ($curRow['status_id'] ?? 0) : null;
            if ($oldStatusId === 0) $oldStatusId = null;

            $fpaBecameHold = false;
            $holdEntryUserIds = [];
            if ($type === 'final_production_approval') {
                $prevFpaName = '';
                if ($oldStatusId) {
                    $prevFpaSt = $pdo->prepare("SELECT status_name FROM planning_status_masters WHERE id = ? LIMIT 1");
                    $prevFpaSt->execute([$oldStatusId]);
                    $prevFpaName = strtolower(trim((string) ($prevFpaSt->fetchColumn() ?: '')));
                }
                $newFpaName = strtolower(trim((string) ($newStatus['status_name'] ?? '')));
                if ($newFpaName === 'hold' && $prevFpaName !== 'hold') {
                    $fpaBecameHold = true;
                    $entryUserSt = $pdo->prepare("
                        SELECT DISTINCT updated_by
                        FROM production_order_planning
                        WHERE production_order_id = ?
                          AND planning_type <> 'final_production_approval'
                          AND updated_by IS NOT NULL
                          AND updated_by > 0
                    ");
                    $entryUserSt->execute([$orderId]);
                    foreach ($entryUserSt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $entryUid) {
                        $entryUid = (int) $entryUid;
                        if ($entryUid > 0 && $entryUid !== $userId) {
                            $holdEntryUserIds[$entryUid] = $entryUid;
                        }
                    }
                }
            }

            $oldStatusName = null;
            if ($oldStatusId) {
                $os = $pdo->prepare("SELECT status_name FROM planning_status_masters WHERE id = ?");
                $os->execute([$oldStatusId]);
                $oldStatusName = $os->fetchColumn() ?: null;
            }
            if ($type === 'glass_received' && $oldStatusId && $curRow) {
                $oldPlantSid = (int) ($curRow['plant_status_id'] ?? 0) ?: (int) ($curRow['status_id'] ?? 0);
                $oldSiteSid = (int) ($curRow['site_status_id'] ?? 0) ?: (int) ($curRow['status_id'] ?? 0);
                $oldStatusName = glassReceivedHistoryLabel(
                    glassReceivedStatusNameById($pdo, $oldPlantSid),
                    glassReceivedStatusNameById($pdo, $oldSiteSid),
                    $curRow['plant_qty'] ?? 0,
                    $curRow['site_qty'] ?? 0,
                    $isGautamUser && !$isAdminRole,
                    $grOrderedPlant,
                    $grOrderedSite
                );
            }
            if ($type === 'glass_order' && $oldStatusId && $curRow) {
                $oldStatusName = buildGlassOrderHistoryLabel(
                    (string) ($oldStatusName ?: 'Entered'),
                    $curRow['status_date'] ?? null,
                    glassOrderHistoryVendorName($pdo, $curRow['vendor_id'] ?? 0),
                    $curRow['estimation_no'] ?? null,
                    $curRow['plant_qty'] ?? null,
                    $curRow['site_order_date'] ?? null,
                    glassOrderHistoryVendorName($pdo, $curRow['site_vendor_id'] ?? 0),
                    $curRow['site_estimation_no'] ?? null,
                    $curRow['site_qty'] ?? null
                );
            }

            $sameStatus = ($oldStatusId === (int) $newStatus['id']);
            $sameExtras = true;
            if ($type === 'glass_order') {
                $sameExtras = ((string) ($curRow['status_date'] ?? '') === (string) $statusDate)
                    && ((int) ($curRow['vendor_id'] ?? 0) === (int) $vendorId)
                    && (trim((string) ($curRow['estimation_no'] ?? '')) === (string) $estimationNo)
                    && ((string) ($curRow['plant_qty'] ?? '') === (string) ($plantQty ?? ''))
                    && ((string) ($curRow['site_qty'] ?? '') === (string) ($siteQty ?? ''))
                    && ((string) ($curRow['site_order_date'] ?? '') === (string) $siteOrderDate)
                    && ((int) ($curRow['site_vendor_id'] ?? 0) === (int) $siteVendorId)
                    && (trim((string) ($curRow['site_estimation_no'] ?? '')) === (string) $siteEstimationNo)
                    && ((int) ($curRow['plant_status_id'] ?? 0) === (int) $plantStatusId)
                    && ((int) ($curRow['site_status_id'] ?? 0) === (int) $siteStatusId);
            } elseif ($type === 'glass_type_plant_site') {
                $sameExtras = ((int) ($curRow['plant_qty'] ?? -1) === (int) $plantQty)
                    && ((int) ($curRow['site_qty'] ?? -1) === (int) $siteQty)
                    && ((string) (($curRow['plant_exp_date'] ?? '') !== '' ? $curRow['plant_exp_date'] : ($curRow['status_date'] ?? '')) === (string) ($statusDate ?? ''))
                    && ((string) (($curRow['site_exp_date'] ?? '') !== '' ? $curRow['site_exp_date'] : ($curRow['complete_date'] ?? '')) === (string) ($completeDate ?? ''));
            } elseif ($type === 'installation') {
                $sameExtras = ((int) ($curRow['measured_qty'] ?? -1) === (int) $measuredQty)
                    && (trim((string) ($curRow['frame_lifting'] ?? '')) === (string) $frameLifting)
                    && (trim((string) ($curRow['glass_lifting'] ?? '')) === (string) $glassLifting)
                    && (trim((string) ($curRow['pending_side'] ?? '')) === (string) ($pendingSide ?? ''))
                    && (trim((string) ($curRow['reason'] ?? '')) === (string) ($reason ?? ''));
            } elseif ($type === 'glass_received') {
                $sameExtras = ((int) ($curRow['plant_qty'] ?? -1) === (int) $plantQty)
                    && ((int) ($curRow['site_qty'] ?? -1) === (int) $siteQty)
                    && ((int) ($curRow['measured_qty'] ?? -1) === (int) $measuredQty)
                    && ((int) ($curRow['plant_status_id'] ?? 0) === (int) $plantStatusId)
                    && ((int) ($curRow['site_status_id'] ?? 0) === (int) $siteStatusId);
            } elseif ($type === 'expected_completion' || $type === 'dispatch') {
                $sameExtras = ((string) ($curRow['status_date'] ?? '') === (string) $statusDate);
            } elseif ($type === 'final_measurement') {
                $sameExtras = ((int) ($curRow['measured_qty'] ?? -1) === (int) $measuredQty)
                    && ((string) ($curRow['status_date'] ?? '') === (string) $statusDate);
            } elseif (in_array($type, $dateOnlyStages, true)) {
                $sameExtras = ((string) ($curRow['status_date'] ?? '') === (string) $statusDate)
                    && ((string) ($curRow['complete_date'] ?? '') === (string) $completeDate);
            }
            if ($sameStatus && $sameExtras) {
                throw new Exception('No changes to save.');
            }

            $histStatusName = (string) $newStatus['status_name'];
            if ($type === 'glass_order') {
                $goHistStatus = trim((string) $newStatus['status_name']);
                if (trim((string) ($goPlantStatusName ?? '')) !== '' || trim((string) ($goSiteStatusName ?? '')) !== '') {
                    $goHistBits = [];
                    if (trim((string) ($goPlantStatusName ?? '')) !== '') {
                        $goHistBits[] = 'Plant ' . trim((string) $goPlantStatusName);
                    }
                    if (trim((string) ($goSiteStatusName ?? '')) !== '') {
                        $goHistBits[] = 'Site ' . trim((string) $goSiteStatusName);
                    }
                    $goHistStatus = implode(' · ', $goHistBits);
                }
                $histStatusName = buildGlassOrderHistoryLabel(
                    $goHistStatus,
                    $statusDate,
                    glassOrderHistoryVendorName($pdo, $vendorId),
                    $estimationNo,
                    $plantQty,
                    $siteOrderDate,
                    glassOrderHistoryVendorName($pdo, $siteVendorId),
                    $siteEstimationNo,
                    $siteQty
                );
            } elseif ($type === 'glass_type_plant_site') {
                $histParts = ['Plant ' . $plantQty, 'Site ' . $siteQty];
                if ($statusDate) {
                    $histParts[] = 'Plant Exp ' . date('d M Y', strtotime((string) $statusDate));
                }
                if ($completeDate) {
                    $histParts[] = 'Site Exp ' . date('d M Y', strtotime((string) $completeDate));
                }
                $histStatusName = implode(' | ', $histParts);
            } elseif ($type === 'expected_completion') {
                $histStatusName = date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'dispatch') {
                $histStatusName = $newStatus['status_name'] . ' | Dt ' . date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'installation') {
                $pendingQtyHist = max(0, $orderWindowQty - (int) $measuredQty);
                $pendSideHist = '';
                if ($pendingSide === 'client') {
                    $pendSideHist = ' (Yes)';
                } elseif ($pendingSide === 'own') {
                    $pendSideHist = ' (No)';
                }
                $histStatusName = 'Frame ' . ($frameLifting !== '' ? $frameLifting : '—')
                    . ' | Glass ' . ($glassLifting !== '' ? $glassLifting : '—')
                    . ' | Completed ' . $measuredQty . ' | Pending ' . $pendingQtyHist . $pendSideHist
                    . ($reason !== null && $reason !== '' ? (' | Reason: ' . $reason) : '');
            } elseif ($type === 'glass_received') {
                $histStatusName = glassReceivedHistoryLabel(
                    glassReceivedStatusNameById($pdo, (int) $plantStatusId),
                    glassReceivedStatusNameById($pdo, (int) $siteStatusId),
                    $plantQty,
                    $siteQty,
                    $isGautamUser && !$isAdminRole,
                    $grOrderedPlant,
                    $grOrderedSite
                );
            } elseif ($type === 'final_measurement') {
                $pendHist = max(0, $orderWindowQty - (int) $measuredQty);
                $snHist = strtolower(trim((string) $newStatus['status_name']));
                if ($snHist === 'partial') {
                    $histStatusName .= ' | Measured ' . $measuredQty . ' | Pending ' . $pendHist . ' | Dt ' . date('d M Y', strtotime((string) $statusDate));
                } else {
                    $histStatusName .= ' | Qty ' . $measuredQty . ' | Dt ' . date('d M Y', strtotime((string) $statusDate));
                }
            } elseif (in_array($type, $dateOnlyStages, true)) {
                $sn = strtolower(trim((string) $newStatus['status_name']));
                if ($sn === 'received' && $statusDate) {
                    $histStatusName .= ' | Rec ' . date('d M Y', strtotime((string) $statusDate));
                } elseif ($sn === 'complete' && $completeDate) {
                    $histStatusName .= ' | Comp ' . date('d M Y', strtotime((string) $completeDate));
                }
            }
            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO production_order_planning (production_order_id, planning_type, status_id, measured_qty, status_date, complete_date, plant_qty, site_qty, vendor_id, estimation_no, site_order_date, site_vendor_id, site_estimation_no, reason, frame_lifting, glass_lifting, pending_side, updated_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    status_id = VALUES(status_id),
                    measured_qty = VALUES(measured_qty),
                    status_date = VALUES(status_date),
                    complete_date = VALUES(complete_date),
                    plant_qty = VALUES(plant_qty),
                    site_qty = VALUES(site_qty),
                    vendor_id = VALUES(vendor_id),
                    estimation_no = VALUES(estimation_no),
                    site_order_date = VALUES(site_order_date),
                    site_vendor_id = VALUES(site_vendor_id),
                    site_estimation_no = VALUES(site_estimation_no),
                    reason = VALUES(reason),
                    frame_lifting = VALUES(frame_lifting),
                    glass_lifting = VALUES(glass_lifting),
                    pending_side = VALUES(pending_side),
                    updated_by = VALUES(updated_by),
                    updated_at = CURRENT_TIMESTAMP
            ")->execute([$orderId, $type, (int) $newStatus['id'], $measuredQty, $statusDate, $completeDate, $plantQty, $siteQty, $vendorId, $estimationNo, $siteOrderDate, $siteVendorId, $siteEstimationNo, $reason, $frameLifting, $glassLifting, $pendingSide, $userId]);

            if (in_array($type, ['glass_received', 'glass_order'], true)) {
                $pdo->prepare("
                    UPDATE production_order_planning
                    SET plant_status_id = ?, site_status_id = ?
                    WHERE production_order_id = ? AND planning_type = ?
                ")->execute([
                    $plantStatusId > 0 ? $plantStatusId : null,
                    $siteStatusId > 0 ? $siteStatusId : null,
                    $orderId,
                    $type,
                ]);
            }

            if ($type === 'glass_type_plant_site') {
                $pdo->prepare("
                    UPDATE production_order_planning
                    SET plant_exp_date = ?, site_exp_date = ?, status_date = NULL, complete_date = NULL
                    WHERE production_order_id = ? AND planning_type = 'glass_type_plant_site'
                ")->execute([
                    $statusDate,
                    $completeDate,
                    $orderId,
                ]);
            }

            if ($type === 'glass_order') {
                $pdo->prepare("
                    UPDATE production_order_planning
                    SET plant_order_date = ?, plant_vendor_id = ?, plant_estimation_no = ?,
                        status_date = NULL, vendor_id = NULL, estimation_no = NULL
                    WHERE production_order_id = ? AND planning_type = 'glass_order'
                ")->execute([
                    $statusDate,
                    $vendorId,
                    $estimationNo,
                    $orderId,
                ]);
            }

            $grPlantRawOut = null;
            $grSiteRawOut = null;
            $grCombinedSetOut = null;
            if ($type === 'glass_type_plant_site') {
                $oldPlantQty = (int) ($curRow['plant_qty'] ?? 0);
                $oldSiteQty = (int) ($curRow['site_qty'] ?? 0);
                $newPlantQty = (int) $plantQty;
                $newSiteQty = (int) $siteQty;
                $grRecvSt = $pdo->prepare("SELECT status_id, plant_status_id, site_status_id FROM production_order_planning WHERE production_order_id = ? AND planning_type = 'glass_received' LIMIT 1");
                $grRecvSt->execute([$orderId]);
                $grRecvRow = $grRecvSt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($grRecvRow) {
                    $plantSidKeep = (int) ($grRecvRow['plant_status_id'] ?? 0);
                    $siteSidKeep = (int) ($grRecvRow['site_status_id'] ?? 0);
                    if ($newPlantQty <= 0 || ($oldPlantQty <= 0 && $newPlantQty > 0)) {
                        $plantSidKeep = 0;
                    }
                    if ($newSiteQty <= 0 || ($oldSiteQty <= 0 && $newSiteQty > 0)) {
                        $siteSidKeep = 0;
                    }
                    $combinedKeep = glassReceivedCombinedStatus($pdo, $plantSidKeep, $siteSidKeep, $newPlantQty, $newSiteQty);
                    $combinedIdKeep = (int) ($combinedKeep['id'] ?? 0);
                    if ($plantSidKeep <= 0 && $siteSidKeep <= 0) {
                        $combinedIdKeep = 0;
                    }
                    $pdo->prepare("
                        UPDATE production_order_planning
                        SET plant_status_id = ?, site_status_id = ?, status_id = ?
                        WHERE production_order_id = ? AND planning_type = 'glass_received'
                    ")->execute([
                        $plantSidKeep > 0 ? $plantSidKeep : null,
                        $siteSidKeep > 0 ? $siteSidKeep : null,
                        $combinedIdKeep > 0 ? $combinedIdKeep : null,
                        $orderId,
                    ]);
                    $grPlantRawOut = $plantSidKeep;
                    $grSiteRawOut = $siteSidKeep;
                    $grCombinedSetOut = $combinedIdKeep > 0 ? 1 : 0;
                } else {
                    $grPlantRawOut = 0;
                    $grSiteRawOut = 0;
                    $grCombinedSetOut = 0;
                }
            }

            // All required stage entries done (+ installation full qty) → Completed Work
            $orderStatusOut = $applyProductionOrderWorkStatus($pdo, $orderId, $orderWindowQty);

            if (!$sameStatus || $type === 'final_measurement' || $type === 'glass_type_plant_site' || $type === 'installation' || $type === 'glass_received' || $type === 'expected_completion' || $type === 'dispatch' || $type === 'glass_order' || in_array($type, $dateOnlyStages, true)) {
                $pdo->prepare("
                    INSERT INTO production_planning_history
                        (production_order_id, planning_type, old_status_id, new_status_id, old_status_name, new_status_name, changed_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $orderId,
                    $type,
                    $oldStatusId,
                    (int) $newStatus['id'],
                    $oldStatusName,
                    $histStatusName,
                    $userId
                ]);
            }
        $pdo->commit();
            $label = $planningColumns[$type] ?? 'Planning';
            $changer = trim((string) ($_SESSION['name'] ?? '')) ?: trim((string) ($_SESSION['username'] ?? '')) ?: 'User';

            // Any user entry → Admin notification
            try {
                $adminNotifTitle = 'Production Entry';
                $adminNotifMsg = $orderProjectNo . ' — ' . $label . ': ' . $histStatusName
                    . ' (by ' . $changer . ').';
                $linkProd = BASE_URL . 'pages/production.php';
                $adminRoleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('super_admin', 'admin')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                $adminIds = [];
                if ($adminRoleIds) {
                    $phAdmin = implode(',', array_fill(0, count($adminRoleIds), '?'));
                    $stAdmin = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phAdmin)");
                    $stAdmin->execute(array_map('intval', $adminRoleIds));
                    $adminIds = $stAdmin->fetchAll(PDO::FETCH_COLUMN) ?: [];
                }
                foreach ($adminIds as $nid) {
                    $nid = (int) $nid;
                    if ($nid <= 0 || $nid === $userId) {
                        continue;
                    }
                    pushNotification(
                        $pdo,
                        $nid,
                        $adminNotifTitle,
                        $adminNotifMsg,
                        'System',
                        'production',
                        $orderId,
                        $linkProd,
                        $userId
                    );
                }
            } catch (Throwable $eNotif) {
            }

            // Marshal / Lead: Informing to take Measurements → only Gautam
            if ($type === 'measurement_inform') {
                try {
                    $notifTitle = 'Measurements Update';
                    $notifMsg = $orderProjectNo . ' — Informing to take Measurements: ' . $newStatus['status_name'] . ' (by ' . $changer . ')';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stGautam = $pdo->prepare("
                        SELECT u.id
                        FROM users u
                        LEFT JOIN roles r ON r.id = u.role_id
                        WHERE u.is_active = 1
                          AND (
                                UPPER(u.username) = 'GAUTAM'
                             OR r.role_slug = 'final_measurement_planning'
                          )
                    ");
                    $stGautam->execute();
                    foreach ($stGautam->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Final Production Approval → only Disha + Dolly
            if ($type === 'final_production_approval') {
                try {
                    $fpaStatusName = trim((string) ($newStatus['status_name'] ?? ''));
                    $notifTitle = 'Final Production Approval';
                    $notifMsg = $orderProjectNo . ' — Final Production Approval: ' . $fpaStatusName . ' (by ' . $changer . ').';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stDd = $pdo->prepare("
                        SELECT u.id
                        FROM users u
                        LEFT JOIN roles r ON r.id = u.role_id
                        WHERE u.is_active = 1
                          AND (
                                UPPER(u.username) IN ('DISHA', 'DOLLY')
                             OR r.role_slug IN ('production_report_print_planning', 'final_production_size_planning')
                          )
                    ");
                    $stDd->execute();
                    foreach ($stDd->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Hold: notify users who already entered this production so they can record the action taken
            if (!empty($fpaBecameHold) && !empty($holdEntryUserIds)) {
                try {
                    $holdTitle = 'Action Taken as per Hold';
                    $holdMsg = ($orderProjectNo !== '' ? $orderProjectNo . ' — ' : '')
                        . 'Final Production Approval is on Hold. Please enter the action taken for this production.';
                    $holdLink = BASE_URL . 'pages/production.php' . ($orderProjectNo !== '' ? ('?q=' . rawurlencode($orderProjectNo)) : '');
                    foreach ($holdEntryUserIds as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $holdTitle,
                            $holdMsg,
                            'System',
                            'production',
                            $orderId,
                            $holdLink,
                            $userId
                        );
                    }
                } catch (Throwable $eHoldNotif) {
                }
            }

            // Production Report Cross check → Jay + Jyoti notification
            if ($type === 'production_report_cross_check') {
                try {
                    $notifTitle = 'Production Report Cross check';
                    $notifMsg = $orderProjectNo . ' — Production Report Cross check: ' . $histStatusName . ' (by ' . $changer . ').';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stJj = $pdo->prepare("
                        SELECT id FROM users
                        WHERE is_active = 1 AND UPPER(username) IN ('JAY', 'JYOTI')
                    ");
                    $stJj->execute();
                    foreach ($stJj->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Jyoti: Glass Order Status → Jay (Glass received Status)
            if ($type === 'glass_order') {
                try {
                    $notifTitle = 'Glass received Status';
                    $notifMsg = $orderProjectNo . ' — Glass Order Status updated to "' . $newStatus['status_name']
                        . '" (by ' . $changer . '). Please update Glass received Status.';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stPtr = $pdo->prepare("SELECT role_id FROM planning_type_roles WHERE planning_type = 'glass_received'");
                    $stPtr->execute();
                    $ptrRoleIds = array_values(array_unique(array_map('intval', $stPtr->fetchAll(PDO::FETCH_COLUMN) ?: [])));
                    $jayIds = [];
                    if ($ptrRoleIds) {
                        $phPtr = implode(',', array_fill(0, count($ptrRoleIds), '?'));
                        $stJay = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phPtr)");
                        $stJay->execute($ptrRoleIds);
                        $jayIds = $stJay->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    }
                    foreach ($jayIds as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Tejas: Fabrication Done → Jay (Expected Completion Date)
            if ($type === 'fabrication' && strcasecmp(trim((string) ($newStatus['status_name'] ?? '')), 'Done') === 0) {
                try {
                    $notifTitle = 'Expected Completion Date';
                    $notifMsg = $orderProjectNo . ' — Fabrication: Done (by ' . $changer
                        . '). Please enter Expected Completion Date.';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stPtr = $pdo->prepare("SELECT role_id FROM planning_type_roles WHERE planning_type = 'expected_completion'");
                    $stPtr->execute();
                    $ptrRoleIds = array_values(array_unique(array_map('intval', $stPtr->fetchAll(PDO::FETCH_COLUMN) ?: [])));
                    $jayIds = [];
                    if ($ptrRoleIds) {
                        $phPtr = implode(',', array_fill(0, count($ptrRoleIds), '?'));
                        $stJay = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phPtr)");
                        $stJay->execute($ptrRoleIds);
                        $jayIds = $stJay->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    }
                    foreach ($jayIds as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Tejas & Sagar: Quality Check Done → Jay (Packing)
            if ($type === 'quality_check' && strcasecmp(trim((string) ($newStatus['status_name'] ?? '')), 'Done') === 0) {
                try {
                    $notifTitle = 'Packing';
                    $notifMsg = $orderProjectNo . ' — Quality Check: Done (by ' . $changer
                        . '). Please update Packing.';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $stPtr = $pdo->prepare("SELECT role_id FROM planning_type_roles WHERE planning_type = 'packing'");
                    $stPtr->execute();
                    $ptrRoleIds = array_values(array_unique(array_map('intval', $stPtr->fetchAll(PDO::FETCH_COLUMN) ?: [])));
                    $jayIds = [];
                    if ($ptrRoleIds) {
                        $phPtr = implode(',', array_fill(0, count($ptrRoleIds), '?'));
                        $stJay = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role_id IN ($phPtr)");
                        $stJay->execute($ptrRoleIds);
                        $jayIds = $stJay->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    }
                    foreach ($jayIds as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            // Jay: Dispatch Status & Date → Marshal + Gautam (admin already notified above)
            if ($type === 'dispatch') {
                try {
                    $notifTitle = 'Dispatch Status & Date';
                    $notifMsg = $orderProjectNo . ' — Dispatch: ' . $newStatus['status_name']
                        . ($statusDate ? (' · ' . date('d M Y', strtotime((string) $statusDate))) : '')
                        . ' (by ' . $changer . ').';
                    $linkProd = BASE_URL . 'pages/production.php';
                    $mgRoleIds = $pdo->query("SELECT id FROM roles WHERE role_slug IN ('measurement_inform_planning', 'final_measurement_planning')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    $mgRoleIds = array_values(array_unique(array_map('intval', $mgRoleIds)));
                    if ($mgRoleIds) {
                        $phMg = implode(',', array_fill(0, count($mgRoleIds), '?'));
                        $stMg = $pdo->prepare("
                            SELECT id FROM users
                            WHERE is_active = 1
                              AND (role_id IN ($phMg) OR UPPER(username) IN ('MARSHAL', 'GAUTAM'))
                        ");
                        $stMg->execute($mgRoleIds);
                    } else {
                        $stMg = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND UPPER(username) IN ('MARSHAL', 'GAUTAM')");
                        $stMg->execute();
                    }
                    foreach ($stMg->fetchAll(PDO::FETCH_COLUMN) ?: [] as $nid) {
                        $nid = (int) $nid;
                        if ($nid <= 0 || $nid === $userId) {
                            continue;
                        }
                        pushNotification(
                            $pdo,
                            $nid,
                            $notifTitle,
                            $notifMsg,
                            'System',
                            'production',
                            $orderId,
                            $linkProd,
                            $userId
                        );
                    }
                } catch (Throwable $eNotif) {
                }
            }

            if ($type === 'glass_order') {
                $goStatusSummary = trim((string) $newStatus['status_name']);
                if (!empty($goPlantStatusName) && !empty($goSiteStatusName)) {
                    $goStatusSummary = 'Plant: ' . $goPlantStatusName . ' · Site: ' . $goSiteStatusName;
                } elseif (!empty($goPlantStatusName)) {
                    $goStatusSummary = 'Plant: ' . $goPlantStatusName;
                } elseif (!empty($goSiteStatusName)) {
                    $goStatusSummary = 'Site: ' . $goSiteStatusName;
                }
                $successMsg = $label . ' updated (' . $goStatusSummary . ').';
                $statusOut = glassOrderLetterStatus((string) ($goPlantStatusName ?? ''), (string) ($goSiteStatusName ?? ''), (string) ($newStatus['status_name'] ?? ''));
            } elseif ($type === 'glass_type_plant_site') {
                $outParts = ['Plant ' . $plantQty, 'Site ' . $siteQty];
                if ($statusDate) {
                    $outParts[] = 'Plant Exp ' . date('d M Y', strtotime((string) $statusDate));
                }
                if ($completeDate) {
                    $outParts[] = 'Site Exp ' . date('d M Y', strtotime((string) $completeDate));
                }
                $successMsg = $label . ' saved — ' . implode(', ', $outParts) . '.';
                $statusOut = 'Entered';
            } elseif ($type === 'expected_completion') {
                $successMsg = $label . ' saved — ' . date('d M Y', strtotime((string) $statusDate)) . '.';
                $statusOut = date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'dispatch') {
                $successMsg = $label . ' updated to "' . $newStatus['status_name'] . '".';
                $statusOut = $newStatus['status_name'] . ' · ' . date('d M Y', strtotime((string) $statusDate));
            } elseif ($type === 'installation') {
                $pendingQtyOut = max(0, $orderWindowQty - (int) $measuredQty);
                $pendSideOut = '';
                if ($pendingSide === 'client') {
                    $pendSideOut = ' (Yes)';
                } elseif ($pendingSide === 'own') {
                    $pendSideOut = ' (No)';
                }
                $successMsg = $label . ' saved — Frame ' . $frameLifting . ', Glass ' . $glassLifting
                    . ', Completed ' . $measuredQty . ', Pending ' . $pendingQtyOut . $pendSideOut . '.';
                if ($orderStatusOut === 'Completed') {
                    $successMsg .= ' All entries done — order moved to Completed Work.';
                }
                $statusOut = 'Frame ' . $frameLifting . ' · Glass ' . $glassLifting
                    . ' · Completed ' . $measuredQty . ' · Pending ' . $pendingQtyOut . $pendSideOut;
            } elseif ($type === 'glass_received') {
                $plantStatusNameOut = glassReceivedStatusNameById($pdo, (int) $plantStatusId);
                $siteStatusNameOut = glassReceivedStatusNameById($pdo, (int) $siteStatusId);
                $statusOut = glassReceivedDisplayStatus(
                    (string) ($newStatus['status_name'] ?? ''),
                    $plantStatusNameOut,
                    $siteStatusNameOut,
                    $plantQty,
                    $siteQty,
                    $measuredQty,
                    $isGautamUser && !$isAdminRole,
                    $grOrderedPlant,
                    $grOrderedSite
                );
                $grSidesOut = glassReceivedOrderedSides($grOrderedPlant, $grOrderedSite);
                if ($isGautamUser && !$isAdminRole && !empty($grSidesOut['site'])) {
                    $successMsg = $label . ' updated — Site ' . ($siteStatusNameOut !== '' ? $siteStatusNameOut : $newStatus['status_name'])
                        . ', Site ' . (int) $siteQty . '.';
                } else {
                    $successBits = [];
                    if (!empty($grSidesOut['plant'])) {
                        $successBits[] = 'Plant ' . ($plantStatusNameOut !== '' ? $plantStatusNameOut : '—');
                        $successBits[] = 'Plant ' . (int) $plantQty;
                    }
                    if (!empty($grSidesOut['site'])) {
                        $successBits[] = 'Site ' . ($siteStatusNameOut !== '' ? $siteStatusNameOut : '—');
                        $successBits[] = 'Site ' . (int) $siteQty;
                    }
                    if (!empty($grSidesOut['plant']) && !empty($grSidesOut['site'])) {
                        $successBits[] = 'Total ' . (int) $measuredQty;
                    }
                    $successMsg = $label . ' updated — ' . implode(', ', $successBits) . '.';
                }
            } elseif ($type === 'final_measurement') {
                $pendingQtyOut = max(0, $orderWindowQty - (int) $measuredQty);
                $snFm = strtolower(trim((string) $newStatus['status_name']));
                if ($snFm === 'partial') {
                    $successMsg = $label . ' saved — Partial: Measured ' . $measuredQty . ', Pending ' . $pendingQtyOut . '.';
                    $statusOut = 'Partial · Measured ' . $measuredQty . ' · Pending ' . $pendingQtyOut;
                } else {
                    $successMsg = $label . ' updated to "' . $newStatus['status_name'] . '".';
                    $statusOut = (string) $newStatus['status_name'] . ' · Qty ' . $measuredQty;
                }
            } else {
                $successMsg = $label . ' updated to "' . $newStatus['status_name'] . '".';
                $statusOut = (string) $newStatus['status_name'];
            }
            if ($orderStatusOut === 'Completed' && $type !== 'installation') {
                $successMsg .= ' All entries done — order moved to Completed Work.';
            }
            if (!empty($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                header('Content-Type: application/json');
                $pendingQtyAjax = (in_array($type, ['installation', 'final_measurement'], true) && $measuredQty !== null)
                    ? max(0, $orderWindowQty - (int) $measuredQty)
                    : null;
                $vendorNameHist = glassOrderHistoryVendorName($pdo, $vendorId ?? 0);
                $siteVendorNameHist = glassOrderHistoryVendorName($pdo, $siteVendorId ?? 0);
                echo json_encode([
                    'ok' => true,
                    'msg' => $successMsg,
                    'order_id' => $orderId,
                    'planning_type' => $type,
                    'status_id' => (int) $newStatus['id'],
                    'status' => $statusOut,
                    'status_name' => (string) ($newStatus['status_name'] ?? ''),
                    'measured_qty' => $measuredQty,
                    'ordered_qty' => null,
                    'completed_qty' => $type === 'installation' ? $measuredQty : null,
                    'pending_qty' => $pendingQtyAjax,
                    'window_qty' => $orderWindowQty,
                    'status_date' => $statusDate,
                    'status_date_disp' => $statusDate ? date('d M Y', strtotime((string) $statusDate)) : '',
                    'complete_date' => $completeDate,
                    'complete_date_disp' => $completeDate ? date('d M Y', strtotime((string) $completeDate)) : '',
                    'plant_qty' => $plantQty,
                    'site_qty' => $siteQty,
                    'ordered_plant_qty' => $type === 'glass_received' ? (int) $grOrderedPlant : ($type === 'glass_order' ? (int) $goOrdP : null),
                    'ordered_site_qty' => $type === 'glass_received' ? (int) $grOrderedSite : ($type === 'glass_order' ? (int) $goOrdS : null),
                    'plant_status_id' => in_array($type, ['glass_received', 'glass_order'], true) ? (int) $plantStatusId : null,
                    'site_status_id' => in_array($type, ['glass_received', 'glass_order'], true) ? (int) $siteStatusId : null,
                    'plant_status_id_raw' => in_array($type, ['glass_received', 'glass_order'], true) ? (int) $plantStatusId : null,
                    'site_status_id_raw' => in_array($type, ['glass_received', 'glass_order'], true) ? (int) $siteStatusId : null,
                    'plant_status_name' => $type === 'glass_order'
                        ? (string) ($goPlantStatusName ?? '')
                        : ($type === 'glass_received' ? glassReceivedStatusNameById($pdo, (int) $plantStatusId) : ''),
                    'site_status_name' => $type === 'glass_order'
                        ? (string) ($goSiteStatusName ?? '')
                        : ($type === 'glass_received' ? glassReceivedStatusNameById($pdo, (int) $siteStatusId) : ''),
                    'gr_plant_status_id_raw' => $type === 'glass_type_plant_site' ? $grPlantRawOut : null,
                    'gr_site_status_id_raw' => $type === 'glass_type_plant_site' ? $grSiteRawOut : null,
                    'gr_plant_status_name' => $type === 'glass_type_plant_site' ? glassReceivedStatusNameById($pdo, (int) $grPlantRawOut) : '',
                    'gr_site_status_name' => $type === 'glass_type_plant_site' ? glassReceivedStatusNameById($pdo, (int) $grSiteRawOut) : '',
                    'gr_combined_set' => $type === 'glass_type_plant_site' ? $grCombinedSetOut : null,
                    'frame_lifting' => $frameLifting,
                    'glass_lifting' => $glassLifting,
                    'pending_side' => $pendingSide,
                    'vendor_id' => $vendorId,
                    'vendor_name' => $vendorNameHist,
                    'estimation_no' => $estimationNo,
                    'site_order_date' => $siteOrderDate,
                    'site_order_date_disp' => $siteOrderDate ? date('d M Y', strtotime((string) $siteOrderDate)) : '',
                    'site_vendor_id' => $siteVendorId,
                    'site_vendor_name' => $siteVendorNameHist,
                    'site_estimation_no' => $siteEstimationNo,
                    'reason' => $reason ?? '',
                    'updated_by_id' => $userId,
                    'by' => $changer,
                    'at' => date('d M Y, h:i A'),
                    'order_status' => $orderStatusOut,
                    'planned_dispatch_date' => $orderPlannedDispatch !== '' ? date('Y-m-d', strtotime($orderPlannedDispatch)) : '',
                    'dispatch_timing' => ($type === 'dispatch' && $orderPlannedDispatch !== '')
                        ? productionDispatchTiming($orderPlannedDispatch, $statusDate ?: null)
                        : null,
                ]);
                exit;
            }
            setFlash('success', $successMsg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
        $pdo->rollBack();
            }
            if (!empty($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
                exit;
            }
            setFlash('danger', $e->getMessage());
        }
        redirect('pages/production.php');
    }
}

$isSiteClearancePendingView = strcasecmp(trim((string) ($_GET['site_clearance'] ?? '')), 'pending') === 0;
// Admin-only list: Site Clearance Pending
if ($isSiteClearancePendingView) {
    $roleSlugSc = (string) ($_SESSION['role_slug'] ?? '');
    if (!in_array($roleSlugSc, ['super_admin', 'admin'], true)) {
        setFlash('danger', 'Only Admin can view Site Clearance Pending.');
        redirect('pages/production.php');
    }
}

$filterWork = trim((string) ($_GET['work'] ?? ''));
if (!$canUseSiteStatusFilters || $filterWork === '' || strcasecmp($filterWork, 'All') === 0) {
    $filterWork = 'All';
}
$dispatchFilterOptions = [];
$filterDispatchStatus = 'All';
if ($isGautamUser && !$isAdminRole) {
    try {
        $dispatchFilterOptions = $pdo->query("SELECT id, status_name FROM planning_status_masters WHERE type = 'dispatch' AND is_active = 1 ORDER BY display_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $eDf) {
        $dispatchFilterOptions = [];
    }
    $rawDs = trim((string) ($_GET['dispatch_status'] ?? 'All'));
    if ($rawDs === 'none') {
        $filterDispatchStatus = 'none';
    } elseif ($rawDs !== '' && ctype_digit($rawDs)) {
        $validDsIds = array_map(static fn($r) => (int) $r['id'], $dispatchFilterOptions);
        if (in_array((int) $rawDs, $validDsIds, true)) {
            $filterDispatchStatus = $rawDs;
        }
    }
}
// Legacy: old Site Type "Completed Work" → Status Completed
if ($filterWork === 'Completed Work' || $filterWork === 'Completed') {
    if (!isset($_GET['status']) || trim((string) $_GET['status']) === '') {
        $_GET['status'] = 'Completed';
    }
    $filterWork = 'All';
}
// Default: Pending orders (Site Clearance Pending view shows all active statuses)
$filterStatus = trim((string) ($_GET['status'] ?? ($isSiteClearancePendingView ? 'All' : 'Pending')));
if (strcasecmp($filterStatus, 'All') === 0) {
    $filterStatus = 'All';
} elseif ($filterStatus === '' || strcasecmp($filterStatus, 'Pending') === 0) {
    $filterStatus = 'Pending';
} elseif (in_array(strtolower($filterStatus), ['completed', 'complete'], true)) {
    $filterStatus = 'Completed';
} else {
    $filterStatus = $isSiteClearancePendingView ? 'All' : 'Pending';
}
if (!$canUseSiteStatusFilters && empty($isSiteClearancePendingView)) {
    $filterStatus = 'Pending';
}
$q = trim((string) ($_GET['q'] ?? ''));
$filterOrderType = trim((string) ($_GET['order_type'] ?? ''));
$orderTypeFilterOptions = ['Project', 'Retail'];
if ($filterOrderType === '' || strcasecmp($filterOrderType, 'All') === 0) {
    $filterOrderType = 'All';
} elseif (!in_array($filterOrderType, $orderTypeFilterOptions, true)) {
    $filterOrderType = 'All';
}
$fpaFilterOptions = [
    'done' => 'Done',
    'none' => 'Pending',
];
$filterFpa = trim((string) ($_GET['fpa'] ?? ''));
if (!isset($fpaFilterOptions[$filterFpa])) {
    $filterFpa = 'All';
}
$sortBy = trim((string) ($_GET['sort'] ?? 'order_no_desc'));
$allowedSorts = ['order_no_asc', 'order_no_desc'];
if (!in_array($sortBy, $allowedSorts, true)) {
    $sortBy = 'order_no_desc';
}
$orderNoSortDir = $sortBy === 'order_no_asc' ? 'ASC' : 'DESC';
$filterDateFrom = trim((string) ($_GET['date_from'] ?? ''));
$filterDateTo = trim((string) ($_GET['date_to'] ?? ''));
// Legacy single `date` → treat as both from & to
$filterDateLegacy = trim((string) ($_GET['date'] ?? ''));
if ($filterDateFrom === '' && $filterDateTo === '' && $filterDateLegacy !== '') {
    $filterDateFrom = $filterDateLegacy;
    $filterDateTo = $filterDateLegacy;
}
if ($filterDateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterDateFrom)) {
    $filterDateFrom = '';
}
if ($filterDateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterDateTo)) {
    $filterDateTo = '';
}
if ($filterDateFrom !== '' && $filterDateTo !== '' && $filterDateFrom > $filterDateTo) {
    $tmpDt = $filterDateFrom;
    $filterDateFrom = $filterDateTo;
    $filterDateTo = $tmpDt;
}
// Site Clearance filter — only on ?site_clearance=pending URL (All / Yes / No)
$filterSiteClearance = 'All';
if (!empty($isSiteClearancePendingView)) {
    $scRaw = trim((string) ($_GET['clearance'] ?? 'No'));
    if (strcasecmp($scRaw, 'All') === 0) {
        $filterSiteClearance = 'All';
    } elseif (strcasecmp($scRaw, 'Yes') === 0 || $scRaw === '1') {
        $filterSiteClearance = 'Yes';
    } else {
        $filterSiteClearance = 'No'; // default: pending (No)
    }
}

$siteTypesFilter = [];
try {
    $siteTypesFilter = $pdo->query("SELECT id, site_type_name FROM site_types WHERE is_active = 1 ORDER BY site_type_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $siteTypesFilter = [];
}
$siteTypeFilterMap = [];
foreach ($siteTypesFilter as $stRow) {
    $siteTypeFilterMap[(int) $stRow['id']] = (string) $stRow['site_type_name'];
}

$where = ['COALESCE(is_active, 1) = 1'];
$params = [];
// Site Type filter
if ($filterWork !== 'All') {
    $filterSiteTypeId = 0;
    if (ctype_digit($filterWork)) {
        $filterSiteTypeId = (int) $filterWork;
    } else {
        foreach ($siteTypeFilterMap as $stid => $stname) {
            if (strcasecmp($stname, $filterWork) === 0) {
                $filterSiteTypeId = (int) $stid;
                break;
            }
        }
    }
    if ($filterSiteTypeId > 0 && isset($siteTypeFilterMap[$filterSiteTypeId])) {
        $where[] = 'site_type_id = ?';
        $params[] = $filterSiteTypeId;
        $filterWork = (string) $filterSiteTypeId;
    } else {
        $filterWork = 'All';
    }
}
// Status filter: Pending / Completed
if ($filterStatus === 'Pending') {
    $where[] = "status = 'Pending'";
} elseif ($filterStatus === 'Completed') {
    $where[] = "status = 'Completed'";
}
// Site Clearance Pending page — clearance filter All / Yes / No
if ($isSiteClearancePendingView) {
    if ($filterSiteClearance === 'Yes') {
        $where[] = 'COALESCE(site_clearance, 0) = 1';
    } elseif ($filterSiteClearance === 'No') {
        $where[] = 'COALESCE(site_clearance, 0) = 0';
    }
    if ($filterStatus === 'All') {
        $where[] = "status <> 'Completed'";
    }
}
// Order Type All = no filter
if ($filterOrderType !== '' && $filterOrderType !== 'All') {
    $where[] = 'order_type = ?';
    $params[] = $filterOrderType;
}
if ($filterFpa !== 'All') {
    $fpaExists = $filterFpa === 'done' ? 'EXISTS' : 'NOT EXISTS';
    $where[] = "$fpaExists (
        SELECT 1 FROM production_order_planning fpa
        JOIN planning_status_masters fpas ON fpas.id = fpa.status_id
        WHERE fpa.production_order_id = production_orders.id
          AND fpa.planning_type = 'final_production_approval'
    )";
}
if ($isGautamUser && !$isAdminRole && $filterDispatchStatus !== 'All') {
    if ($filterDispatchStatus === 'none') {
        $where[] = "NOT EXISTS (
            SELECT 1 FROM production_order_planning ds
            WHERE ds.production_order_id = production_orders.id
              AND ds.planning_type = 'dispatch'
              AND ds.status_id IS NOT NULL
        )";
    } elseif (ctype_digit($filterDispatchStatus) && (int) $filterDispatchStatus > 0) {
        $where[] = "EXISTS (
            SELECT 1 FROM production_order_planning ds
            WHERE ds.production_order_id = production_orders.id
              AND ds.planning_type = 'dispatch'
              AND ds.status_id = ?
        )";
        $params[] = (int) $filterDispatchStatus;
    }
}
// Date range filter: Dispatch Date (fallback Start Date)
// From / To Date → Created Date (created_at)
if ($filterDateFrom !== '' && $filterDateTo !== '') {
    $where[] = 'DATE(created_at) BETWEEN ? AND ?';
    $params[] = $filterDateFrom;
    $params[] = $filterDateTo;
} elseif ($filterDateFrom !== '') {
    $where[] = 'DATE(created_at) >= ?';
    $params[] = $filterDateFrom;
} elseif ($filterDateTo !== '') {
    $where[] = 'DATE(created_at) <= ?';
    $params[] = $filterDateTo;
}
if ($q !== '') {
    $where[] = '(project_no LIKE ? OR project_name LIKE ? OR lead_name LIKE ? OR order_no LIKE ?
        OR EXISTS (SELECT 1 FROM inquiries i WHERE i.id = production_orders.inquiry_id AND i.inquiry_no LIKE ?)
        OR EXISTS (SELECT 1 FROM users u WHERE u.id = production_orders.created_by AND (u.name LIKE ? OR u.username LIKE ?))
        OR EXISTS (
            SELECT 1 FROM production_order_planning popx
            WHERE popx.production_order_id = production_orders.id
              AND popx.status_id IN (SELECT id FROM planning_status_masters WHERE status_name LIKE ?)
        ))';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
}

// Gautam: hide Installation in Client Scope orders (handled by Lead Person)
if ($isGautamUser) {
    $where[] = 'COALESCE(installation_client_scope, 0) = 0';
}

// Lead Person: only own assigned / lead projects
if ($isSalesLead) {
    $salesUid = (int) ($_SESSION['user_id'] ?? 0);
    $salesName = trim((string) ($_SESSION['name'] ?? ''));
    $salesUser = trim((string) ($_SESSION['username'] ?? ''));
    $where[] = '(
        EXISTS (SELECT 1 FROM inquiries i WHERE i.id = production_orders.inquiry_id AND i.assigned_to = ?)
        OR (? <> \'\' AND UPPER(TRIM(production_orders.lead_name)) = UPPER(?))
        OR (? <> \'\' AND UPPER(TRIM(production_orders.lead_name)) = UPPER(?))
        OR production_orders.created_by = ?
        OR EXISTS (
            SELECT 1 FROM customers c
            WHERE c.id = production_orders.customer_id
              AND (c.assigned_to = ? OR c.created_by = ?)
        )
    )';
    array_push($params, $salesUid, $salesName, $salesName, $salesUser, $salesUser, $salesUid, $salesUid, $salesUid);
}

// No JOIN list query — related names + planning hydrated via lookup maps
// Sort by Order No. family; parents before their subs; then 4-1, 4-2…
$sql = "
    SELECT *
    FROM production_orders
    WHERE " . implode(' AND ', $where) . "
    ORDER BY
        CAST(NULLIF(TRIM(SUBSTRING_INDEX(order_no, '-', 1)), '') AS UNSIGNED) {$orderNoSortDir},
        (COALESCE(parent_order_id, 0) = 0) DESC,
        CAST(NULLIF(TRIM(SUBSTRING_INDEX(order_no, '-', -1)), '') AS UNSIGNED) ASC,
        id ASC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Site Clearance Pending: keep parent + sub family together (same nesting as Production Orders)
if (!empty($isSiteClearancePendingView) && $orders && $filterFpa === 'All') {
    $haveIds = [];
    foreach ($orders as $oFam) {
        $hid = (int) ($oFam['id'] ?? 0);
        if ($hid > 0) {
            $haveIds[$hid] = true;
        }
    }
    $extraIds = [];
    foreach ($orders as $oFam) {
        $pid = (int) ($oFam['parent_order_id'] ?? 0);
        if ($pid > 0 && empty($haveIds[$pid])) {
            $extraIds[$pid] = $pid;
        }
        $oid = (int) ($oFam['id'] ?? 0);
        if ($oid > 0 && (int) ($oFam['parent_order_id'] ?? 0) <= 0) {
            try {
                $scFamSql = '';
                if ($filterSiteClearance === 'Yes') {
                    $scFamSql = ' AND COALESCE(site_clearance, 0) = 1';
                } elseif ($filterSiteClearance === 'No') {
                    $scFamSql = ' AND COALESCE(site_clearance, 0) = 0';
                }
                $chSt = $pdo->prepare("
                    SELECT id FROM production_orders
                    WHERE parent_order_id = ?
                      {$scFamSql}
                      AND status <> 'Completed'
                ");
                $chSt->execute([$oid]);
                foreach ($chSt->fetchAll(PDO::FETCH_COLUMN) as $cidExtra) {
                    $cidExtra = (int) $cidExtra;
                    if ($cidExtra > 0 && empty($haveIds[$cidExtra])) {
                        $extraIds[$cidExtra] = $cidExtra;
                    }
                }
            } catch (Throwable $eFam) {
            }
        }
    }
    if ($extraIds) {
        $phExtra = implode(',', array_fill(0, count($extraIds), '?'));
        try {
            $exSt = $pdo->prepare("SELECT * FROM production_orders WHERE id IN ($phExtra)");
            $exSt->execute(array_values($extraIds));
            foreach ($exSt->fetchAll(PDO::FETCH_ASSOC) as $exRow) {
                $exId = (int) ($exRow['id'] ?? 0);
                if ($exId > 0 && empty($haveIds[$exId])) {
                    $orders[] = $exRow;
                    $haveIds[$exId] = true;
                }
            }
        } catch (Throwable $eEx) {
        }
    }
}

$coatingShadeOptions = [];
try {
    $coatingShadeOptions = $pdo->query("SELECT id, shade_name FROM coating_shades WHERE is_active = 1 ORDER BY shade_name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $coatingShadeOptions = [];
}

$planningReasonMap = [];
if ($orders) {
    $oidList = array_values(array_unique(array_map(static fn($o) => (int) $o['id'], $orders)));
    $inquiryIds = [];
    $customerIds = [];
    $shadeIds = [];
    $siliconColorIds = [];
    $creatorIds = [];
    $siteTypeIds = [];
    foreach ($orders as $o) {
        $iid = (int) ($o['inquiry_id'] ?? 0);
        if ($iid > 0) $inquiryIds[$iid] = $iid;
        $cid = (int) ($o['customer_id'] ?? 0);
        if ($cid > 0) $customerIds[$cid] = $cid;
        $sid = (int) ($o['coating_shade_id'] ?? 0);
        if ($sid > 0) $shadeIds[$sid] = $sid;
        $scid = (int) ($o['silicon_color_id'] ?? 0);
        if ($scid > 0) $siliconColorIds[$scid] = $scid;
        $uid = (int) ($o['created_by'] ?? 0);
        if ($uid > 0) $creatorIds[$uid] = $uid;
        $stid = (int) ($o['site_type_id'] ?? 0);
        if ($stid > 0) {
            $siteTypeIds[$stid] = $stid;
        }
    }
    $siteTypeMap = [];
    if ($siteTypeIds) {
        $ph = implode(',', array_fill(0, count($siteTypeIds), '?'));
        $st = $pdo->prepare("SELECT id, site_type_name FROM site_types WHERE id IN ($ph)");
        $st->execute(array_values($siteTypeIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $siteTypeMap[(int) $row['id']] = (string) ($row['site_type_name'] ?? '');
        }
    } else {
        $siteTypeMap = [];
    }
    $inquiryMap = [];
    $inquiryAssignMap = [];
    if ($inquiryIds) {
        $ph = implode(',', array_fill(0, count($inquiryIds), '?'));
        $st = $pdo->prepare("SELECT id, inquiry_no, assigned_to FROM inquiries WHERE id IN ($ph)");
        $st->execute(array_values($inquiryIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $inquiryMap[(int) $row['id']] = (string) ($row['inquiry_no'] ?? '');
            $inquiryAssignMap[(int) $row['id']] = (int) ($row['assigned_to'] ?? 0);
        }
    }
    $customerMap = [];
    $customerAssignMap = [];
    if ($customerIds) {
        $ph = implode(',', array_fill(0, count($customerIds), '?'));
        $st = $pdo->prepare("SELECT id, customer_name, assigned_to FROM customers WHERE id IN ($ph)");
        $st->execute(array_values($customerIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $customerMap[(int) $row['id']] = (string) ($row['customer_name'] ?? '');
            $customerAssignMap[(int) $row['id']] = (int) ($row['assigned_to'] ?? 0);
        }
    }
    $assignedUserIds = array_values(array_unique(array_filter(array_merge(
        array_values($inquiryAssignMap),
        array_values($customerAssignMap)
    ), static fn($v) => $v > 0)));
    $assignedUserMap = [];
    $leadPersonMap = [];
    foreach ($pdo->query("
        SELECT u.id, u.name, u.username
        FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE r.role_slug = 'sales_executive'
    ")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $lpName = trim((string) ($row['name'] ?? '')) ?: trim((string) ($row['username'] ?? ''));
        if ($lpName === '') {
            continue;
        }
        $leadPersonMap['id:' . (int) $row['id']] = $lpName;
        $leadPersonMap['n:' . strtolower($lpName)] = $lpName;
        if (trim((string) ($row['username'] ?? '')) !== '') {
            $leadPersonMap['n:' . strtolower(trim((string) $row['username']))] = $lpName;
        }
    }
    if ($assignedUserIds) {
        $ph = implode(',', array_fill(0, count($assignedUserIds), '?'));
        $st = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($ph)");
        $st->execute($assignedUserIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $assignedUserMap[(int) $row['id']] = trim((string) ($row['name'] ?? '')) ?: trim((string) ($row['username'] ?? ''));
        }
    }
    $shadeMap = [];
    if ($shadeIds) {
        $ph = implode(',', array_fill(0, count($shadeIds), '?'));
        $st = $pdo->prepare("SELECT id, shade_name FROM coating_shades WHERE id IN ($ph)");
        $st->execute(array_values($shadeIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $shadeMap[(int) $row['id']] = (string) ($row['shade_name'] ?? '');
        }
    }
    $siliconColorMap = [];
    if ($siliconColorIds) {
        ensureSiliconColorsSchema($pdo);
        $ph = implode(',', array_fill(0, count($siliconColorIds), '?'));
        $st = $pdo->prepare("SELECT id, color_name FROM silicon_colors WHERE id IN ($ph)");
        $st->execute(array_values($siliconColorIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $siliconColorMap[(int) $row['id']] = (string) ($row['color_name'] ?? '');
        }
    }
    $creatorMap = [];
    if ($creatorIds) {
        $ph = implode(',', array_fill(0, count($creatorIds), '?'));
        $st = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($ph)");
        $st->execute(array_values($creatorIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $creatorMap[(int) $row['id']] = $row;
        }
    }

    ensureProductionPlanningExtraCols($pdo);
    $ph = implode(',', array_fill(0, count($oidList), '?'));
    $pSt = $pdo->prepare("
        SELECT production_order_id, planning_type, status_id, plant_status_id, site_status_id, measured_qty, status_date, complete_date,
               plant_exp_date, site_exp_date, plant_order_date, plant_vendor_id, plant_estimation_no,
               plant_qty, site_qty, vendor_id, estimation_no, site_order_date, site_vendor_id, site_estimation_no,
               reason, frame_lifting, glass_lifting, pending_side, hold_action, updated_by, updated_at
        FROM production_order_planning
        WHERE production_order_id IN ($ph)
    ");
    $pSt->execute($oidList);
    $planRows = $pSt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($planRows as &$pagePlanRow) {
        if ((string) ($pagePlanRow['planning_type'] ?? '') !== 'glass_order') {
            continue;
        }
        $pagePlanRow['status_date'] = !empty($pagePlanRow['plant_order_date']) ? $pagePlanRow['plant_order_date'] : ($pagePlanRow['status_date'] ?? null);
        $pagePlanRow['vendor_id'] = !empty($pagePlanRow['plant_vendor_id']) ? $pagePlanRow['plant_vendor_id'] : ($pagePlanRow['vendor_id'] ?? null);
        $pagePlanRow['estimation_no'] = (isset($pagePlanRow['plant_estimation_no']) && trim((string) $pagePlanRow['plant_estimation_no']) !== '')
            ? $pagePlanRow['plant_estimation_no']
            : ($pagePlanRow['estimation_no'] ?? null);
    }
    unset($pagePlanRow);
    $lookups = productionPlanningLookupMaps($pdo, $planRows);

    $flatByOrder = [];
    foreach ($planRows as $pr) {
        $oid = (int) $pr['production_order_id'];
        $ptype = (string) $pr['planning_type'];
        $sid = (int) ($pr['status_id'] ?? 0);
        $uid = (int) ($pr['updated_by'] ?? 0);
        if ($ptype === 'glass_order') {
            $pr['status_date'] = !empty($pr['plant_order_date']) ? $pr['plant_order_date'] : ($pr['status_date'] ?? null);
            $pr['vendor_id'] = !empty($pr['plant_vendor_id']) ? $pr['plant_vendor_id'] : ($pr['vendor_id'] ?? null);
            $pr['estimation_no'] = (isset($pr['plant_estimation_no']) && trim((string) $pr['plant_estimation_no']) !== '')
                ? $pr['plant_estimation_no']
                : ($pr['estimation_no'] ?? null);
        }
        $vid = (int) ($pr['vendor_id'] ?? 0);
        $prefix = $ptype;
        $flatByOrder[$oid][$prefix . '_status_id'] = $sid;
        $flatByOrder[$oid][$prefix . '_status_name'] = $sid > 0 ? (string) ($lookups['status'][$sid] ?? '') : '';
        $flatByOrder[$oid][$prefix . '_updated_at'] = $pr['updated_at'] ?? null;
        $flatByOrder[$oid][$prefix . '_updated_by_name'] = (string) ($lookups['user'][$uid]['name'] ?? '');
        $flatByOrder[$oid][$prefix . '_updated_by_username'] = (string) ($lookups['user'][$uid]['username'] ?? '');
        $flatByOrder[$oid][$prefix . '_reason'] = trim((string) ($pr['reason'] ?? ''));
        $flatByOrder[$oid][$prefix . '_hold_action'] = trim((string) ($pr['hold_action'] ?? ''));
        $flatByOrder[$oid][$prefix . '_updated_by'] = $uid;

        if ($ptype === 'final_measurement') {
            $flatByOrder[$oid]['final_measurement_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['final_measurement_date'] = $pr['status_date'];
        } elseif ($ptype === 'final_production_size') {
            $flatByOrder[$oid]['final_production_size_date'] = $pr['status_date'];
            $flatByOrder[$oid]['final_production_size_complete_date'] = $pr['complete_date'];
        } elseif ($ptype === 'production_report_print') {
            $flatByOrder[$oid]['production_report_print_date'] = $pr['status_date'];
            $flatByOrder[$oid]['production_report_print_complete_date'] = $pr['complete_date'];
        } elseif ($ptype === 'production_report_cross_check') {
            $flatByOrder[$oid]['production_report_cross_check_date'] = $pr['status_date'];
            $flatByOrder[$oid]['production_report_cross_check_complete_date'] = $pr['complete_date'];
        } elseif ($ptype === 'glass_type_plant_site') {
            $flatByOrder[$oid]['glass_type_plant_qty'] = $pr['plant_qty'];
            $flatByOrder[$oid]['glass_type_site_qty'] = $pr['site_qty'];
            $flatByOrder[$oid]['glass_type_ordered_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['glass_type_plant_exp_date'] = !empty($pr['plant_exp_date']) ? $pr['plant_exp_date'] : $pr['status_date'];
            $flatByOrder[$oid]['glass_type_site_exp_date'] = !empty($pr['site_exp_date']) ? $pr['site_exp_date'] : $pr['complete_date'];
        } elseif ($ptype === 'glass_order') {
            $svid = (int) ($pr['site_vendor_id'] ?? 0);
            $flatByOrder[$oid]['glass_order_date'] = $pr['status_date'];
            $flatByOrder[$oid]['glass_order_vendor_id'] = $pr['vendor_id'];
            $flatByOrder[$oid]['glass_order_vendor_name'] = $vid > 0 ? (string) ($lookups['vendor'][$vid] ?? '') : '';
            $flatByOrder[$oid]['glass_order_estimation_no'] = (string) ($pr['estimation_no'] ?? '');
            $flatByOrder[$oid]['glass_order_plant_qty'] = $pr['plant_qty'];
            $flatByOrder[$oid]['glass_order_site_qty'] = $pr['site_qty'];
            $flatByOrder[$oid]['glass_order_site_date'] = $pr['site_order_date'];
            $flatByOrder[$oid]['glass_order_site_vendor_id'] = $pr['site_vendor_id'];
            $flatByOrder[$oid]['glass_order_site_vendor_name'] = $svid > 0 ? (string) ($lookups['vendor'][$svid] ?? '') : '';
            $flatByOrder[$oid]['glass_order_site_estimation_no'] = (string) ($pr['site_estimation_no'] ?? '');
            $goPlantRawFlat = (int) ($pr['plant_status_id'] ?? 0);
            $goSiteSidFlat = (int) ($pr['site_status_id'] ?? 0);
            $goPlantSidFlat = $goPlantRawFlat > 0 ? $goPlantRawFlat : ($goSiteSidFlat <= 0 ? $sid : 0);
            $flatByOrder[$oid]['glass_order_plant_status_id_raw'] = $goPlantRawFlat;
            $flatByOrder[$oid]['glass_order_site_status_id_raw'] = $goSiteSidFlat;
            $flatByOrder[$oid]['glass_order_plant_status_name'] = $goPlantSidFlat > 0 ? (string) ($lookups['status'][$goPlantSidFlat] ?? '') : '';
            $flatByOrder[$oid]['glass_order_site_status_name'] = $goSiteSidFlat > 0 ? (string) ($lookups['status'][$goSiteSidFlat] ?? '') : '';
        } elseif ($ptype === 'expected_completion') {
            $flatByOrder[$oid]['expected_completion_date'] = $pr['status_date'];
        } elseif ($ptype === 'dispatch') {
            // Do not overwrite production_orders.dispatch_date (PO schedule meta)
            $flatByOrder[$oid]['planning_dispatch_date'] = $pr['status_date'];
        } elseif ($ptype === 'installation') {
            $flatByOrder[$oid]['installation_completed_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['installation_frame_lifting'] = trim((string) ($pr['frame_lifting'] ?? ''));
            $flatByOrder[$oid]['installation_glass_lifting'] = trim((string) ($pr['glass_lifting'] ?? ''));
            $flatByOrder[$oid]['installation_pending_side'] = trim((string) ($pr['pending_side'] ?? ''));
        } elseif ($ptype === 'glass_received') {
            $flatByOrder[$oid]['glass_received_qty'] = $pr['measured_qty'];
            $flatByOrder[$oid]['glass_received_plant_qty'] = $pr['plant_qty'];
            $flatByOrder[$oid]['glass_received_site_qty'] = $pr['site_qty'];
            $flatByOrder[$oid]['glass_received_plant_status_id_raw'] = (int) ($pr['plant_status_id'] ?? 0);
            $flatByOrder[$oid]['glass_received_site_status_id_raw'] = (int) ($pr['site_status_id'] ?? 0);
            $grPlantStatusIdFlat = (int) ($pr['plant_status_id'] ?? 0) ?: $sid;
            $grSiteStatusIdFlat = (int) ($pr['site_status_id'] ?? 0) ?: $sid;
            $flatByOrder[$oid]['glass_received_plant_status_id'] = $grPlantStatusIdFlat;
            $flatByOrder[$oid]['glass_received_site_status_id'] = $grSiteStatusIdFlat;
            $flatByOrder[$oid]['glass_received_plant_status_name'] = $grPlantStatusIdFlat > 0 ? (string) ($lookups['status'][$grPlantStatusIdFlat] ?? '') : '';
            $flatByOrder[$oid]['glass_received_site_status_name'] = $grSiteStatusIdFlat > 0 ? (string) ($lookups['status'][$grSiteStatusIdFlat] ?? '') : '';
        }

        $rsn = trim((string) ($pr['reason'] ?? ''));
        if ($rsn !== '') {
            $planningReasonMap[$oid][$ptype] = [
                'reason' => $rsn,
                'updated_by' => $uid,
            ];
        }
    }

    foreach ($orders as &$ordRow) {
        $oid = (int) $ordRow['id'];
        $iid = (int) ($ordRow['inquiry_id'] ?? 0);
        $cid = (int) ($ordRow['customer_id'] ?? 0);
        $shid = (int) ($ordRow['coating_shade_id'] ?? 0);
        $scid = (int) ($ordRow['silicon_color_id'] ?? 0);
        $crid = (int) ($ordRow['created_by'] ?? 0);
        $stid = (int) ($ordRow['site_type_id'] ?? 0);
        $ordRow['inquiry_no'] = $inquiryMap[$iid] ?? '';
        $ordRow['customer_name'] = $customerMap[$cid] ?? '';
        $ordRow['coating_shade_name'] = $shadeMap[$shid] ?? '';
        $ordRow['silicon_color_name'] = $siliconColorMap[$scid] ?? '';
        $ordRow['site_type_name'] = $siteTypeMap[$stid] ?? '';
        $ordRow['created_by_name'] = (string) ($creatorMap[$crid]['name'] ?? '');
        $ordRow['created_by_username'] = (string) ($creatorMap[$crid]['username'] ?? '');
        $assignUid = ($iid > 0 && !empty($inquiryAssignMap[$iid]))
            ? (int) $inquiryAssignMap[$iid]
            : (($cid > 0 && !empty($customerAssignMap[$cid])) ? (int) $customerAssignMap[$cid] : 0);
        $ordRow['assigned_lead_name'] = $assignUid > 0 ? (string) ($assignedUserMap[$assignUid] ?? '') : '';
        $ordRow['measurement_lead_name'] = $assignUid > 0
            ? (string) ($leadPersonMap['id:' . $assignUid] ?? '')
            : (string) ($leadPersonMap['n:' . strtolower(trim((string) ($ordRow['lead_name'] ?? '')))] ?? '');
        if (!empty($flatByOrder[$oid])) {
            $ordRow = array_merge($ordRow, $flatByOrder[$oid]);
        }
    }
    unset($ordRow);
}

// Nest sub-orders under parents for list display (1 level)
$ordersById = [];
$childrenByParent = [];
foreach ($orders as $ordNest) {
    $nid = (int) ($ordNest['id'] ?? 0);
    if ($nid <= 0) {
        continue;
    }
    $ordersById[$nid] = $ordNest;
    $ppid = (int) ($ordNest['parent_order_id'] ?? 0);
    if ($ppid > 0) {
        $childrenByParent[$ppid][] = $nid;
    }
}
$displayOrders = [];
$placedIds = [];
foreach ($orders as $ordNest) {
    $nid = (int) ($ordNest['id'] ?? 0);
    $ppid = (int) ($ordNest['parent_order_id'] ?? 0);
    // Skip children here — attached under parent (or shown as orphan root if parent missing)
    if ($ppid > 0 && isset($ordersById[$ppid])) {
        continue;
    }
    $kids = $childrenByParent[$nid] ?? [];
    if (count($kids) > 1) {
        usort($kids, static function (int $a, int $b) use ($ordersById): int {
            return strnatcasecmp(
                (string) ($ordersById[$a]['order_no'] ?? ''),
                (string) ($ordersById[$b]['order_no'] ?? '')
            );
        });
    }
    $ordNest['_is_sub'] = false;
    $ordNest['_has_children'] = !empty($kids);
    $ordNest['_child_count'] = count($kids);
    $ordNest['_parent_label'] = '';
    $displayOrders[] = $ordNest;
    $placedIds[$nid] = true;
    foreach ($kids as $kidId) {
        if (!isset($ordersById[$kidId]) || isset($placedIds[$kidId])) {
            continue;
        }
        $kid = $ordersById[$kidId];
        $kid['_is_sub'] = true;
        $kid['_has_children'] = false;
        $kid['_child_count'] = 0;
        $kid['_parent_label'] = trim((string) ($ordNest['project_no'] ?? ''))
            ?: (trim((string) ($ordNest['order_no'] ?? '')) ?: ('#' . $nid));
        $displayOrders[] = $kid;
        $placedIds[$kidId] = true;
    }
}
// Orphans: parent filtered out / missing
foreach ($orders as $ordNest) {
    $nid = (int) ($ordNest['id'] ?? 0);
    if ($nid <= 0 || isset($placedIds[$nid])) {
        continue;
    }
    $ordNest['_is_sub'] = (int) ($ordNest['parent_order_id'] ?? 0) > 0;
    $ordNest['_has_children'] = !empty($childrenByParent[$nid] ?? []);
    $ordNest['_child_count'] = count($childrenByParent[$nid] ?? []);
    $ordNest['_parent_label'] = '';
    $displayOrders[] = $ordNest;
}
$orders = $displayOrders;

// Admin: Installation-pending families pin to top of grid (idea turat aavi jay)
if (!empty($isAdminView) && $orders) {
    $orderHasInstallPending = static function (array $row): bool {
        $frame = trim((string) ($row['installation_frame_lifting'] ?? ''));
        $glass = trim((string) ($row['installation_glass_lifting'] ?? ''));
        $comp = isset($row['installation_completed_qty']) && $row['installation_completed_qty'] !== null && $row['installation_completed_qty'] !== ''
            ? (int) $row['installation_completed_qty']
            : null;
        if ($frame === '' || $glass === '' || $comp === null) {
            return false;
        }
        $win = (int) ($row['total_window_qty'] ?? 0);
        return max(0, $win - $comp) > 0;
    };
    $pendingBlocks = [];
    $normalBlocks = [];
    $nOrd = count($orders);
    $iOrd = 0;
    while ($iOrd < $nOrd) {
        $block = [$orders[$iOrd]];
        $iOrd++;
        // Keep parent + its subs together
        while ($iOrd < $nOrd && !empty($orders[$iOrd]['_is_sub'])) {
            $block[] = $orders[$iOrd];
            $iOrd++;
        }
        $blockPending = false;
        foreach ($block as $bRow) {
            if ($orderHasInstallPending($bRow)) {
                $blockPending = true;
                break;
            }
        }
        // Pink highlight only on orders that actually have install pending
        // (new / empty sub keep normal white color)
        foreach ($block as &$bMark) {
            $bMark['_install_pending_top'] = $orderHasInstallPending($bMark);
        }
        unset($bMark);
        if ($blockPending) {
            foreach ($block as $bRow) {
                $pendingBlocks[] = $bRow;
            }
        } else {
            foreach ($block as $bRow) {
                $normalBlocks[] = $bRow;
            }
        }
    }
    $orders = array_merge($pendingBlocks, $normalBlocks);
}

// Pagination after final ordering. Parent + sub-orders always stay on the same page.
$prodPerPageOptions = ['10', '25', '50', '100', 'all'];
$prodPerPage = is_string($_GET['per_page'] ?? null) ? strtolower(trim($_GET['per_page'])) : '10';
if (!in_array($prodPerPage, $prodPerPageOptions, true)) {
    $prodPerPage = '10';
}
$prodTotalOrders = count($orders);
$prodPages = [];
if ($orders) {
    if ($prodPerPage === 'all') {
        $prodPages[] = $orders;
    } else {
        $prodLimit = (int) $prodPerPage;
        $prodFamilies = [];
        $prodFamRoot = 0;
        foreach ($orders as $pgRow) {
            $pgParent = (int) ($pgRow['parent_order_id'] ?? 0);
            if ($prodFamilies && !empty($pgRow['_is_sub']) && $pgParent > 0 && $pgParent === $prodFamRoot) {
                $prodFamilies[count($prodFamilies) - 1][] = $pgRow;
            } else {
                $prodFamilies[] = [$pgRow];
                $prodFamRoot = (int) ($pgRow['id'] ?? 0);
            }
        }
        $prodBucket = [];
        foreach ($prodFamilies as $pgFam) {
            if ($prodBucket && count($prodBucket) + count($pgFam) > $prodLimit) {
                $prodPages[] = $prodBucket;
                $prodBucket = [];
            }
            foreach ($pgFam as $pgRow) {
                $prodBucket[] = $pgRow;
            }
        }
        if ($prodBucket) {
            $prodPages[] = $prodBucket;
        }
    }
}
$prodTotalPages = max(1, count($prodPages));
$prodPage = is_string($_GET['page'] ?? null) ? (int) $_GET['page'] : 1;
$prodPage = max(1, min($prodPage, $prodTotalPages));
$prodOffset = 0;
for ($pgI = 0; $pgI < $prodPage - 1; $pgI++) {
    $prodOffset += count($prodPages[$pgI]);
}
$orders = $prodPages[$prodPage - 1] ?? [];
unset($prodPages, $prodFamilies, $prodBucket);

$prodPageQuery = array_filter([
    'site_clearance' => !empty($isSiteClearancePendingView) ? 'pending' : '',
    'clearance' => !empty($isSiteClearancePendingView) ? $filterSiteClearance : '',
    'q' => $q,
    'order_type' => $filterOrderType !== 'All' ? $filterOrderType : '',
    'work' => $filterWork !== 'All' ? $filterWork : '',
    'status' => $filterStatus,
    'fpa' => $filterFpa !== 'All' ? $filterFpa : '',
    'sort' => $sortBy !== 'order_no_desc' ? $sortBy : '',
    'date_from' => $filterDateFrom,
    'date_to' => $filterDateTo,
], static fn($v) => (string) $v !== '');
$prodPageUrl = static function (int $p, ?string $size = null) use ($prodPageQuery, $prodPerPage): string {
    $qs = $prodPageQuery;
    $size = $size ?? $prodPerPage;
    if ($size !== '10') {
        $qs['per_page'] = $size;
    }
    if ($p > 1) {
        $qs['page'] = $p;
    }
    return BASE_URL . 'pages/production.php?' . http_build_query($qs);
};

$wonAvailable = [];
if ($canCreateOrder) {
    $usedInqIds = $pdo->query("SELECT DISTINCT inquiry_id FROM production_orders WHERE inquiry_id IS NOT NULL AND COALESCE(is_active, 1) = 1")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $usedInqIds = array_values(array_filter(array_map('intval', $usedInqIds), fn($v) => $v > 0));
    if ($usedInqIds) {
        $phInq = implode(',', array_fill(0, count($usedInqIds), '?'));
        $stWon = $pdo->prepare("
            SELECT i.id, i.inquiry_no, i.client_name, i.basic_customer_name,
                   c.customer_name, d.dealer_name, a.architect_name
            FROM inquiries i
            LEFT JOIN customers c ON c.id = i.customer_id
            LEFT JOIN dealers d ON d.id = i.dealer_id
            LEFT JOIN architects a ON a.id = i.architect_id
            WHERE i.status = 'Won' AND i.is_active = 1 AND i.id NOT IN ($phInq)
            ORDER BY i.id DESC
            LIMIT 100
        ");
        $stWon->execute($usedInqIds);
        $wonAvailable = $stWon->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $wonAvailable = $pdo->query("
            SELECT i.id, i.inquiry_no, i.client_name, i.basic_customer_name,
                   c.customer_name, d.dealer_name, a.architect_name
            FROM inquiries i
            LEFT JOIN customers c ON c.id = i.customer_id
            LEFT JOIN dealers d ON d.id = i.dealer_id
            LEFT JOIN architects a ON a.id = i.architect_id
            WHERE i.status = 'Won' AND i.is_active = 1
            ORDER BY i.id DESC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}

$planningStatusesByType = [];
try {
    foreach (array_keys($planningColumns) as $ptype) {
        $st = $pdo->prepare("
            SELECT id, status_name FROM planning_status_masters
            WHERE type = ? AND is_active = 1
            ORDER BY display_order ASC, status_name ASC
        ");
        $st->execute([$ptype]);
        $planningStatusesByType[$ptype] = $st->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
}
$planningStatusesJson = json_encode($planningStatusesByType, JSON_UNESCAPED_UNICODE);

// Default = previous static colors (fallback if DB empty)
$planAccentStatic = [
    'raw_material' => ['top' => '#ffffff', 'bottom' => '#fecdd3', 'accent' => '#e11d48'],
    'hardware' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'measurement_inform' => ['top' => '#ffffff', 'bottom' => '#93c5fd', 'accent' => '#1d4ed8'],
    'final_measurement' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
    'final_production_approval' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'final_production_size' => ['top' => '#ffffff', 'bottom' => '#f9a8d4', 'accent' => '#be185d'],
    'production_report_print' => ['top' => '#ffffff', 'bottom' => '#c4b5fd', 'accent' => '#6d28d9'],
    'production_report_cross_check' => ['top' => '#ffffff', 'bottom' => '#67e8f9', 'accent' => '#0e7490'],
    'production_planning_report' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'plited_integrated_order' => ['top' => '#ffffff', 'bottom' => '#fed7aa', 'accent' => '#ea580c'],
    'material_coating' => ['top' => '#ffffff', 'bottom' => '#fde68a', 'accent' => '#b45309'],
    'hardware_status' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'glass_order_intimation' => ['top' => '#ffffff', 'bottom' => '#a5f3fc', 'accent' => '#0891b2'],
    'glass_type_plant_site' => ['top' => '#ffffff', 'bottom' => '#bfdbfe', 'accent' => '#1d4ed8'],
    'glass_order' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#ea580c'],
    'glass_received' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
    'fabrication' => ['top' => '#ffffff', 'bottom' => '#fdba74', 'accent' => '#c2410c'],
    'expected_completion' => ['top' => '#ffffff', 'bottom' => '#c4b5fd', 'accent' => '#6d28d9'],
    'quality_check' => ['top' => '#ffffff', 'bottom' => '#93c5fd', 'accent' => '#1d4ed8'],
    'packing' => ['top' => '#ffffff', 'bottom' => '#fde68a', 'accent' => '#b45309'],
    'dispatch' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
    'installation' => ['top' => '#ffffff', 'bottom' => '#86efac', 'accent' => '#15803d'],
];
$planAccent = $planAccentStatic;
try {
    foreach ([
        'card_color' => "ALTER TABLE planning_master_types ADD COLUMN card_color VARCHAR(20) DEFAULT NULL AFTER display_order",
        'card_accent' => "ALTER TABLE planning_master_types ADD COLUMN card_accent VARCHAR(20) DEFAULT NULL AFTER card_color",
    ] as $col => $ddl) {
        try {
            $pdo->query("SELECT `$col` FROM planning_master_types LIMIT 1");
        } catch (Throwable $e) {
            try {
                $pdo->exec($ddl);
            } catch (Throwable $e2) {
            }
        }
    }
    // Seed missing DB colors once per session (avoid slow UPDATEs every page load)
    if (empty($_SESSION['_plan_card_color_seeded'])) {
        $seedRows = $pdo->query("SELECT id, type_key, card_color, card_accent FROM planning_master_types")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $seedUpd = $pdo->prepare("UPDATE planning_master_types SET card_color = ?, card_accent = ? WHERE id = ?");
        foreach ($seedRows as $sr) {
            $key = (string) ($sr['type_key'] ?? '');
            $def = $planAccentStatic[$key] ?? null;
            if (!$def) {
                continue;
            }
            $c = trim((string) ($sr['card_color'] ?? ''));
            $a = trim((string) ($sr['card_accent'] ?? ''));
            if ($c === '' || $a === '') {
                $seedUpd->execute([
                    $c !== '' ? $c : $def['bottom'],
                    $a !== '' ? $a : $def['accent'],
                    (int) $sr['id'],
                ]);
            }
        }
        $_SESSION['_plan_card_color_seeded'] = 1;
    }
    $dbColors = $pdo->query("
        SELECT type_key, card_color, card_accent
        FROM planning_master_types
        WHERE is_active = 1
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($dbColors as $dc) {
        $tk = (string) ($dc['type_key'] ?? '');
        if ($tk === '') {
            continue;
        }
        $bottom = trim((string) ($dc['card_color'] ?? ''));
        $accent = trim((string) ($dc['card_accent'] ?? ''));
        $fallback = $planAccentStatic[$tk] ?? ['top' => '#ffffff', 'bottom' => '#e2e8f0', 'accent' => '#64748b'];
        $planAccent[$tk] = [
            'top' => '#ffffff',
            'bottom' => ($bottom !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $bottom)) ? $bottom : $fallback['bottom'],
            'accent' => ($accent !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $accent)) ? $accent : $fallback['accent'],
        ];
    }
} catch (Throwable $e) {
    $planAccent = $planAccentStatic;
}

$glassVendors = [];
try {
    ensureGlassVendorsSchema($pdo);
    $glassVendors = $pdo->query("SELECT id, vendor_name FROM glass_vendors WHERE is_active = 1 ORDER BY vendor_name ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $glassVendors = [];
}
$glassVendorsJson = json_encode($glassVendors, JSON_UNESCAPED_UNICODE);

// Preload planning history (Admin: all; others: shared Marshal stages visible to everyone)
$planningHistoryMap = [];
if ($orders) {
    try {
        $orderIds = array_values(array_unique(array_map('intval', array_column($orders, 'id'))));
        $orderIds = array_filter($orderIds, fn($id) => $id > 0);
        if ($orderIds) {
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $histParams = $orderIds;
            $typeFilterSql = '';
            if (!$isAdminView && is_array($visiblePlanningTypes) && $visiblePlanningTypes) {
                $inList = implode(',', array_map(static fn($t) => $pdo->quote($t), $visiblePlanningTypes));
                $typeFilterSql = " AND planning_type IN ($inList) ";
            }
            $histSql = "
                SELECT production_order_id, planning_type, old_status_name, new_status_name, created_at, changed_by
                FROM production_planning_history
                WHERE production_order_id IN ($placeholders)
                $typeFilterSql
                ORDER BY id DESC
            ";
            $histStmt = $pdo->prepare($histSql);
            $histStmt->execute($histParams);
            $histRows = $histStmt->fetchAll(PDO::FETCH_ASSOC);
            $histUserIds = [];
            foreach ($histRows as $hr) {
                $cuid = (int) ($hr['changed_by'] ?? 0);
                if ($cuid > 0) $histUserIds[$cuid] = $cuid;
            }
            $histUsers = [];
            if ($histUserIds) {
                $phU = implode(',', array_fill(0, count($histUserIds), '?'));
                $uSt = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($phU)");
                $uSt->execute(array_values($histUserIds));
                foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $histUsers[(int) $ur['id']] = $ur;
                }
            }
            $pageHistUid = (int) ($_SESSION['user_id'] ?? 0);
            foreach ($histRows as $hr) {
                $oid = (int) $hr['production_order_id'];
                $ptype = (string) $hr['planning_type'];
                $cuidCheck = (int) ($hr['changed_by'] ?? 0);
                if ($isGautamUser && $ptype === 'glass_received' && $cuidCheck !== $pageHistUid) {
                    continue;
                }
                if (!isset($planningHistoryMap[$oid][$ptype])) {
                    $planningHistoryMap[$oid][$ptype] = [];
                }
                $cuid = (int) ($hr['changed_by'] ?? 0);
                $hr['changed_by_name'] = (string) ($histUsers[$cuid]['name'] ?? '');
                $hr['changed_by_username'] = (string) ($histUsers[$cuid]['username'] ?? '');
                $planningHistoryMap[$oid][$ptype][] = $hr;
            }
        }
    } catch (Throwable $e) {
    }
}

// Order remarks log (all users' entries visible to everyone with production view)
$orderRemarksMap = [];
if ($orders) {
    try {
        $orderIds = array_values(array_unique(array_map('intval', array_column($orders, 'id'))));
        $orderIds = array_filter($orderIds, static fn($id) => $id > 0);
        if ($orderIds) {
            $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
            $rmStmt = $pdo->prepare("
                SELECT id, production_order_id, remark, created_by, created_at
                FROM production_order_remarks
                WHERE production_order_id IN ($placeholders)
                ORDER BY id DESC
            ");
            $rmStmt->execute(array_values($orderIds));
            $rmRows = $rmStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $rmUserIds = [];
            foreach ($rmRows as $rr) {
                $uid = (int) ($rr['created_by'] ?? 0);
                if ($uid > 0) {
                    $rmUserIds[$uid] = $uid;
                }
            }
            $rmUsers = [];
            if ($rmUserIds) {
                $phU = implode(',', array_fill(0, count($rmUserIds), '?'));
                $uSt = $pdo->prepare("SELECT id, name, username FROM users WHERE id IN ($phU)");
                $uSt->execute(array_values($rmUserIds));
                foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $rmUsers[(int) $ur['id']] = $ur;
                }
            }
            foreach ($rmRows as $rr) {
                $oid = (int) $rr['production_order_id'];
                $uid = (int) ($rr['created_by'] ?? 0);
                $by = trim((string) ($rmUsers[$uid]['name'] ?? ''))
                    ?: trim((string) ($rmUsers[$uid]['username'] ?? ''))
                    ?: 'User';
                $atRaw = (string) ($rr['created_at'] ?? '');
                $at = $atRaw !== '' ? date('d M Y, h:i A', strtotime($atRaw)) : '';
                if (!isset($orderRemarksMap[$oid])) {
                    $orderRemarksMap[$oid] = [];
                }
                $orderRemarksMap[$oid][] = [
                    'id' => (int) $rr['id'],
                    'remark' => (string) ($rr['remark'] ?? ''),
                    'by' => $by,
                    'at' => $at,
                ];
            }
        }
    } catch (Throwable $e) {
    }
}

if (!empty($isSiteClearancePendingView)) {
    $pageTitle = 'Site Clearance Pending';
    $activeNav = 'production_site_clearance';
}
include dirname(__DIR__) . '/includes/header.php';
?>

<style>
.prod-sc-brief .prod-order-head {
    cursor: default;
    align-items: center;
    gap: 12px 16px;
    width: 100%;
}
.prod-sc-brief .prod-head-checklist,
.prod-sc-brief .prod-stage-grid,
.prod-sc-brief .prod-order-remarks,
.prod-sc-brief .prod-order-body {
    display: none !important;
}
.prod-sc-brief .prod-order-head-side {
    flex-direction: row;
    align-items: center;
    flex-wrap: nowrap;
    gap: 12px 16px;
    min-width: 0;
    flex: 1 1 auto;
    width: 100%;
    margin-left: 0;
}
.prod-sc-brief .prod-sc-inline-meta {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    align-items: start;
    gap: 8px 12px;
    min-width: 0;
    flex: 1 1 auto;
    width: 100%;
}
.prod-sc-brief .prod-sc-inline-meta > div {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
}
.prod-sc-brief .prod-sc-inline-meta > div span {
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .02em;
    text-transform: uppercase;
    color: #94a3b8;
    line-height: 1.2;
}
.prod-sc-brief .prod-sc-inline-meta > div strong {
    font-size: 12px;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.25;
    word-break: break-word;
}
.prod-sc-brief .prod-sc-inline-meta .prod-dispatch-timing {
    margin-top: 2px;
    align-self: flex-start;
}
.prod-sc-brief .prod-sc-head-actions {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    margin-left: 0;
}
.prod-sc-brief .prod-site-clearance {
    min-width: 0;
}
.prod-sc-brief .prod-sc-check {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin: 0;
}
@media (max-width: 1100px) {
    .prod-sc-brief .prod-sc-inline-meta {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}
@media (max-width: 700px) {
    .prod-sc-brief .prod-order-head-side {
        flex-wrap: wrap;
    }
    .prod-sc-brief .prod-sc-inline-meta {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
    }
    .prod-sc-brief .prod-sc-head-actions {
        margin-left: auto;
    }
}
.prod-card-grid {
    display: grid;
    grid-template-columns: 1fr;
    gap: 1.25rem;
    width: 100%;
}
/* Open filter list wrapper is moved onto body and gets width 100%,
   so the page grows sideways and a horizontal scroll appears. */
body > .select2-container.select2-container--bootstrap-5 {
    width: auto !important;
    max-width: calc(100vw - 24px);
}
.prod-pagination {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 1.5rem;
    font-size: 13px;
    color: var(--text-muted);
}
.prod-pagination-info,
.prod-pagination-links {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}
.prod-pagination-info {
    gap: 16px;
}
.prod-pagination-size {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin: 0;
}
.prod-pagination-size select {
    padding: 4px 8px;
    border-radius: 7px;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--text-primary);
    font-size: 13px;
}
.prod-page-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 34px;
    min-height: 34px;
    padding: 4px 10px;
    border-radius: 7px;
    border: 1px solid var(--border);
    background: var(--bg-card);
    color: var(--text-primary);
    text-decoration: none;
    font-weight: 600;
}
a.prod-page-btn:hover,
a.prod-page-btn:focus-visible {
    background: rgba(204, 0, 0, 0.14);
    border-color: #cc0000;
    color: #cc0000;
}
.prod-page-btn.is-current {
    background: linear-gradient(135deg, #cc0000, #990000);
    border-color: #cc0000;
    color: #fff;
}
.prod-page-btn.is-disabled {
    opacity: .45;
    cursor: default;
}
.prod-page-gap {
    padding: 0 4px;
}
.prod-order-card {
    width: 100%;
    max-width: 100%;
    background: #fff;
    border: 1px solid #e8edf3;
    border-radius: 14px;
    box-shadow: 0 8px 24px rgba(15, 23, 42, .04);
    overflow: hidden;
    display: flex;
    flex-direction: column;
}
.prod-order-card.is-sub-order {
    margin-left: 1.5rem;
    width: calc(100% - 1.5rem);
    border-left: 3px solid #0d6efd;
    box-shadow: 0 4px 16px rgba(13, 110, 253, .08);
}
.prod-order-card.is-parent-group {
    border-color: #cbd5e1;
    background: linear-gradient(180deg, #f8fafc 0%, #fff 40%);
}
html:not([data-theme="light"]) .prod-order-card.is-sub-order {
    border-left-color: #60a5fa;
    background: #0f172a;
}
html:not([data-theme="light"]) .prod-order-card.is-parent-group {
    background: linear-gradient(180deg, #1e293b 0%, #0f172a 40%);
}
/* Install-pending pink must win over parent-group / brief card base */
.prod-order-card.is-install-pending-top,
.prod-order-card.is-parent-group.is-install-pending-top,
.prod-order-card.prod-sc-brief.is-install-pending-top {
    border-color: #fecaca;
    box-shadow: 0 0 0 2px rgba(220, 38, 38, .18), 0 10px 28px rgba(220, 38, 38, .12);
    background: linear-gradient(180deg, #fef2f2 0%, #fff 38%);
}
.prod-order-card.is-install-pending-top .prod-order-head,
.prod-order-card.is-parent-group.is-install-pending-top .prod-order-head,
.prod-order-card.prod-sc-brief.is-install-pending-top .prod-order-head {
    background: linear-gradient(90deg, #fee2e2 0%, #fff5f5 50%, #fff 100%);
    border-bottom-color: #fecaca;
}
html:not([data-theme="light"]) .prod-order-card.is-install-pending-top,
html:not([data-theme="light"]) .prod-order-card.is-parent-group.is-install-pending-top,
html:not([data-theme="light"]) .prod-order-card.prod-sc-brief.is-install-pending-top {
    border-color: #7f1d1d;
    background: linear-gradient(180deg, #450a0a 0%, #0f172a 42%);
    box-shadow: 0 0 0 2px rgba(239, 68, 68, .28), 0 10px 28px rgba(127, 29, 29, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-install-pending-top .prod-order-head,
html:not([data-theme="light"]) .prod-order-card.is-parent-group.is-install-pending-top .prod-order-head,
html:not([data-theme="light"]) .prod-order-card.prod-sc-brief.is-install-pending-top .prod-order-head {
    background: linear-gradient(90deg, #7f1d1d 0%, #1e293b 55%, #0f172a 100%);
    border-bottom-color: #991b1b;
}
@media (max-width: 768px) {
    .prod-order-card.is-sub-order {
        margin-left: .75rem;
        width: calc(100% - .75rem);
    }
}
.prod-order-card.is-priority {
    border: 2px solid #dc2626;
    box-shadow: 0 0 0 3px rgba(220, 38, 38, .16), 0 10px 28px rgba(220, 38, 38, .14);
    background: linear-gradient(180deg, #fef2f2 0%, #fff 42%);
    animation: prod-card-priority-blink 1.4s ease-in-out infinite;
}
@keyframes prod-card-priority-blink {
    0%, 100% {
        border-color: #dc2626;
        box-shadow: 0 0 0 4px rgba(220, 38, 38, .38), 0 10px 28px rgba(220, 38, 38, .28);
    }
    50% {
        border-color: rgba(220, 38, 38, .35);
        box-shadow: 0 0 0 1px rgba(220, 38, 38, .12), 0 4px 12px rgba(220, 38, 38, .08);
    }
}
.prod-order-card.is-priority .prod-order-head {
    background: linear-gradient(90deg, #fee2e2 0%, #fff5f5 55%, #fff 100%);
    border-bottom-color: #fecaca;
}
/* Whole project highlight by Dispatch status */
.prod-order-card.is-dispatch-done {
    border: 2px solid #059669;
    box-shadow: 0 0 0 3px rgba(5, 150, 105, .18), 0 10px 28px rgba(5, 150, 105, .12);
    background: linear-gradient(180deg, #ecfdf5 0%, #fff 48%);
}
.prod-order-card.is-dispatch-done .prod-order-head {
    background: linear-gradient(90deg, #d1fae5 0%, #ecfdf5 55%, #fff 100%);
    border-bottom-color: #a7f3d0;
}
.prod-order-card.is-dispatch-ready {
    border: 2px solid #ca8a04;
    box-shadow: 0 0 0 3px rgba(202, 138, 4, .2), 0 10px 28px rgba(202, 138, 4, .12);
    background: linear-gradient(180deg, #fefce8 0%, #fff 48%);
}
.prod-order-card.is-dispatch-ready .prod-order-head {
    background: linear-gradient(90deg, #fef08a 0%, #fefce8 55%, #fff 100%);
    border-bottom-color: #fde047;
}
.prod-order-card.is-dispatch-partial {
    border: 2px solid #ea580c;
    box-shadow: 0 0 0 3px rgba(234, 88, 12, .2), 0 10px 28px rgba(234, 88, 12, .12);
    background: linear-gradient(180deg, #fff7ed 0%, #fff 48%);
}
.prod-order-card.is-dispatch-partial .prod-order-head {
    background: linear-gradient(90deg, #fed7aa 0%, #fff7ed 55%, #fff 100%);
    border-bottom-color: #fdba74;
}
/* Priority border wins when both apply */
.prod-order-card.is-priority.is-dispatch-done,
.prod-order-card.is-priority.is-dispatch-ready,
.prod-order-card.is-priority.is-dispatch-partial {
    border-color: #dc2626;
    box-shadow: 0 0 0 3px rgba(220, 38, 38, .16), 0 10px 28px rgba(220, 38, 38, .14);
}
.prod-order-head {
    display: flex;
    justify-content: flex-start;
    gap: 12px;
    padding: 1rem 1rem .75rem;
    border-bottom: 1px solid #f1f5f9;
    align-items: flex-start;
    user-select: none;
}
/* User view: compact head, own stage chips only — title left, actions right */
.prod-order-card.is-user-view-card .prod-order-head {
    align-items: center;
}
.prod-order-card.is-user-view-card .prod-order-head-main {
    flex: 0 1 auto;
    max-width: 260px;
    min-width: 0;
}
.prod-order-card.is-user-view-card .prod-head-checklist {
    flex: 1 1 280px;
}
.prod-order-head[data-role="order-toggle"] {
    cursor: pointer;
}
.prod-order-head.is-static {
    cursor: default;
}
.prod-order-head[data-role="order-toggle"]:hover {
    background: rgba(37, 99, 235, .03);
}
.prod-order-card.is-collapsed .prod-order-head {
    border-bottom: 0;
}
.prod-order-body {
    display: block;
}
.prod-order-card.is-collapsed .prod-order-body {
    display: none;
}
.prod-expand-btn {
    transition: transform .2s ease;
}
.prod-order-card.is-expanded .prod-expand-btn {
    transform: rotate(180deg);
}
.prod-order-card.is-collapsed {
    opacity: .96;
}
.prod-schedule-fields {
    grid-column: 1 / -1;
}
.prod-schedule-grid {
    display: grid;
    grid-template-columns: minmax(160px, 1.4fr) repeat(2, minmax(130px, 1fr)) auto;
    gap: 10px 12px;
    align-items: end;
}
.prod-schedule-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}
.prod-schedule-item > span {
    display: block;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .04em;
    text-transform: uppercase;
    color: var(--text-muted, #64748b);
}
.prod-schedule-item .form-select,
.prod-schedule-item .form-control {
    width: 100%;
    max-width: none;
}
.prod-schedule-save .btn {
    min-width: 72px;
}
@media (max-width: 767px) {
    .prod-schedule-grid {
        grid-template-columns: 1fr 1fr;
    }
    .prod-schedule-item:first-child,
    .prod-schedule-save {
        grid-column: 1 / -1;
    }
}
.prod-order-sr {
    flex: 0 0 auto;
    min-width: 34px;
    height: 34px;
    padding: 0 8px;
    border-radius: 10px;
    background: #0f172a;
    color: #fff;
    font-size: 13px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
    box-shadow: 0 2px 8px rgba(15, 23, 42, .25);
}
.prod-order-card.is-priority .prod-order-sr {
    background: #dc2626;
    box-shadow: 0 2px 8px rgba(220, 38, 38, .3);
}
html:not([data-theme="light"]) .prod-order-sr {
    background: #1e293b;
    color: #fff;
    box-shadow: 0 0 0 1px rgba(255, 255, 255, .12), 0 2px 10px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-priority .prod-order-sr {
    background: #dc2626;
}
.prod-order-head-main { flex: 0 1 auto; min-width: 0; max-width: 260px; }
.prod-order-head-meta {
    margin-top: 4px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 6px;
    font-size: 11px;
    color: #64748b;
    line-height: 1.3;
}
.prod-order-head-meta strong {
    color: #0f172a;
    font-weight: 700;
}
.prod-head-meta-sep {
    opacity: .45;
}
html:not([data-theme="light"]) .prod-order-head-meta {
    color: rgba(255, 255, 255, .5);
}
html:not([data-theme="light"]) .prod-order-head-meta strong {
    color: #f8fafc;
}
.prod-head-checklist {
    flex: 1 1 280px;
    display: flex;
    flex-wrap: wrap;
    gap: 6px 10px;
    align-items: center;
    align-content: center;
    min-width: 0;
    padding: 2px 4px;
}
/* First paint: Dispatch Done / Ready → only Dispatch + Installation + Check List Sign (no flash) */
.prod-order-card.is-admin-view-card[data-dispatch-head-focus="1"] .prod-head-check:not([data-check-type="dispatch"]):not([data-check-type="installation"]):not([data-check-type="check_list_sign"]) {
    display: none !important;
}
.prod-head-check {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    margin: 0;
    padding: 3px 8px 3px 6px;
    border-radius: 8px;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    font-size: 11px;
    font-weight: 600;
    color: #64748b;
    line-height: 1.2;
    cursor: default;
    user-select: none;
    white-space: nowrap;
}
.prod-head-reason {
    display: inline-flex;
    align-items: center;
    max-width: 220px;
    padding: 3px 8px;
    border-radius: 8px;
    border: 1px solid #fde68a;
    background: #fffbeb;
    font-size: 11px;
    font-weight: 600;
    color: #92400e;
    line-height: 1.2;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
html:not([data-theme="light"]) .prod-head-reason {
    border-color: rgba(251, 191, 36, .35);
    background: rgba(251, 191, 36, .12);
    color: #fcd34d;
}
.prod-head-check input {
    width: 14px;
    height: 14px;
    margin: 0;
    pointer-events: none;
    flex-shrink: 0;
    appearance: none;
    -webkit-appearance: none;
    border: 1.5px solid #94a3b8;
    border-radius: 3px;
    background: #fff;
    position: relative;
}
.prod-head-check.is-on {
    background: #16a34a;
    border-color: #15803d;
    color: #ffffff;
    box-shadow: 0 1px 4px rgba(22, 163, 74, .35);
    font-weight: 700;
}
/* Check List Sign — Yes: red highlight */
.prod-head-check[data-check-type="check_list_sign"].is-checklist-yes {
    background: #dc2626;
    border-color: #b91c1c;
    color: #ffffff;
    font-weight: 800;
    font-size: 12px;
    padding: 5px 11px 5px 8px;
    letter-spacing: .01em;
    transform: scale(1.05);
    z-index: 2;
    box-shadow: 0 0 0 0 rgba(220, 38, 38, .55);
    animation: prod-checklist-yes-glow 1.4s ease-in-out infinite;
}
.prod-head-check[data-check-type="check_list_sign"].is-checklist-yes input {
    border-color: #ffffff;
    background: #7f1d1d;
}
@keyframes prod-checklist-yes-glow {
    0%, 100% {
        box-shadow: 0 2px 10px rgba(220, 38, 38, .4), 0 0 0 0 rgba(220, 38, 38, .5);
        filter: brightness(1);
        transform: scale(1.05);
    }
    50% {
        box-shadow: 0 2px 14px rgba(220, 38, 38, .55), 0 0 0 6px rgba(220, 38, 38, 0);
        filter: brightness(1.12);
        transform: scale(1.08);
    }
}
html:not([data-theme="light"]) .prod-head-check[data-check-type="check_list_sign"].is-checklist-yes {
    background: #ef4444;
    border-color: #fca5a5;
    color: #ffffff;
    box-shadow: 0 0 0 1px rgba(248, 113, 113, .5), 0 4px 16px rgba(220, 38, 38, .45);
}
.prod-head-check.is-on input {
    border-color: #000000;
    background: #000000;
    opacity: 1;
}
.prod-head-check.is-on input:checked::after {
    content: '';
    position: absolute;
    left: 3px;
    top: 0px;
    width: 4px;
    height: 8px;
    border: solid #ffffff;
    border-width: 0 2px 2px 0;
    transform: rotate(45deg);
}
.prod-head-check.is-off {
    background: #f1f5f9;
    border-color: #cbd5e1;
    color: #94a3b8;
    box-shadow: none;
    font-weight: 600;
}
.prod-head-check.is-off input {
    opacity: .45;
}
.prod-head-check.is-pending-blink {
    background: #dc2626;
    border-color: #b91c1c;
    color: #ffffff;
    font-weight: 800;
    font-size: 12px;
    padding: 5px 11px 5px 8px;
    letter-spacing: .01em;
    box-shadow: 0 0 0 0 rgba(220, 38, 38, .65);
    transform: scale(1.06);
    z-index: 2;
    animation: prod-install-pending-blink 1s ease-in-out infinite;
}
.prod-head-check.is-pending-blink input {
    border-color: #ffffff;
    background: #7f1d1d;
    opacity: 1;
}
.prod-head-check.is-pending-blink input:checked::after {
    content: '';
    position: absolute;
    left: 3px;
    top: 0px;
    width: 4px;
    height: 8px;
    border: solid #ffffff;
    border-width: 0 2px 2px 0;
    transform: rotate(45deg);
}
@keyframes prod-install-pending-blink {
    0%, 100% {
        opacity: 1;
        box-shadow: 0 2px 10px rgba(220, 38, 38, .45), 0 0 0 0 rgba(220, 38, 38, .55);
        filter: brightness(1);
        transform: scale(1.06);
    }
    50% {
        opacity: .85;
        box-shadow: 0 2px 14px rgba(220, 38, 38, .55), 0 0 0 7px rgba(220, 38, 38, 0);
        filter: brightness(1.15);
        transform: scale(1.1);
    }
}
html:not([data-theme="light"]) .prod-head-check.is-pending-blink {
    background: #ef4444;
    border-color: #fca5a5;
    color: #ffffff;
    box-shadow: 0 0 0 1px rgba(248, 113, 113, .5), 0 4px 16px rgba(220, 38, 38, .45);
}
html:not([data-theme="light"]) .prod-head-check {
    background: rgba(255, 255, 255, .05);
    border-color: rgba(255, 255, 255, .14);
    color: rgba(255, 255, 255, .42);
}
html:not([data-theme="light"]) .prod-head-check.is-on {
    background: #16a34a;
    border-color: #4ade80;
    color: #ffffff;
    box-shadow: 0 0 0 1px rgba(74, 222, 128, .35), 0 2px 10px rgba(22, 163, 74, .45);
}
html:not([data-theme="light"]) .prod-head-check.is-on input {
    border-color: #000000;
    background: #000000;
}
html:not([data-theme="light"]) .prod-head-check.is-off input {
    background: rgba(255, 255, 255, .08);
    border-color: rgba(255, 255, 255, .35);
}
html:not([data-theme="light"]) .prod-head-check.is-off {
    background: rgba(255, 255, 255, .04);
    border-color: rgba(255, 255, 255, .12);
    color: rgba(255, 255, 255, .38);
    box-shadow: none;
}
@media (max-width: 991px) {
    .prod-order-head {
        flex-wrap: wrap;
    }
    .prod-order-head-main {
        max-width: none;
        flex: 1 1 calc(100% - 120px);
    }
    .prod-head-checklist {
        flex: 1 1 100%;
        order: 3;
        padding-top: 4px;
    }
    .prod-order-head-side {
        order: 2;
    }
}
.prod-order-no {
    font-size: 12px;
    font-weight: 700;
    color: #2563eb;
    letter-spacing: .02em;
}
.prod-order-card.is-priority .prod-order-no {
    color: #b91c1c;
}
.prod-priority-badge {
    display: inline-block;
    margin-left: 6px;
    vertical-align: middle;
    background: #dc2626;
    color: #fff;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .05em;
    text-transform: uppercase;
    border-radius: 999px;
    padding: 2px 7px;
    line-height: 1.2;
    animation: prod-priority-pulse 1.8s ease-in-out infinite;
}
.prod-fpa-badge {
    display: inline-block;
    margin-left: 6px;
    vertical-align: middle;
    color: #fff;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .05em;
    text-transform: uppercase;
    border-radius: 999px;
    padding: 2px 7px;
    line-height: 1.2;
}
.prod-fpa-badge.is-hold { background: #d97706; }
.prod-fpa-badge.is-go-ahead { background: #059669; }
@keyframes prod-priority-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(220, 38, 38, .45); }
    50% { box-shadow: 0 0 0 6px rgba(220, 38, 38, 0); }
}
.prod-order-title {
    margin: 2px 0 0;
    font-size: 1rem;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.3;
}
.prod-order-title.text-priority,
.prod-order-card.is-priority .prod-order-title {
    color: #dc2626 !important;
}
@media (min-width: 768px) {
    .prod-stage-grid:not(.is-single) .prod-stage-card[data-planning-type="installation"] {
        grid-column: span 2;
    }
}
.prod-install-grid {
    width: 100%;
    border-collapse: collapse;
    font-size: 10.5px;
    margin-top: 4px;
    table-layout: auto;
}
.prod-install-grid th {
    background: transparent;
    color: inherit;
    font-weight: 800;
    text-align: center;
    padding: 3px 4px;
    border: 1px solid #e2e8f0;
    white-space: normal;
    line-height: 1.2;
}
.prod-install-grid td {
    border: 1px solid #e2e8f0;
    padding: 3px 4px;
    color: #334155;
    background: #fff;
    line-height: 1.25;
}
.prod-install-grid td:nth-child(even) {
    font-weight: 700;
    text-align: center;
    color: #0f172a;
}
.prod-install-grid td[rowspan],
.prod-install-grid .prod-install-qty-lbl,
.prod-install-grid .prod-install-qty-val {
    vertical-align: middle;
    font-weight: 700;
    text-align: center;
}
.prod-install-form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
@media (max-width: 767px) {
    #pu_go_plant_col.is-go-plant-spacer {
        display: none !important;
    }
}
.prod-install-form-col {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 10px;
    background: #fff;
}
.prod-install-form-head {
    background: transparent;
    color: inherit;
    font-weight: 800;
    font-size: 12px;
    text-align: center;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
    padding: 6px 8px;
    margin-bottom: 10px;
}
#pu_install_pending_qty {
    cursor: default;
}
html:not([data-theme="light"]) .prod-install-grid th,
html:not([data-theme="light"]) .prod-install-form-head {
    background: transparent;
    color: inherit;
    border-color: rgba(255,255,255,.08);
}
html:not([data-theme="light"]) .prod-install-grid td {
    background: #1a1a1a;
    border-color: rgba(255,255,255,.08);
    color: #e2e8f0;
}
html:not([data-theme="light"]) .prod-install-form-col {
    background: #1a1a1a;
    border-color: rgba(255,255,255,.08);
}
html:not([data-theme="light"]) #pu_install_pending_qty {
    background: #222 !important;
    color: #e2e8f0;
}
@media (max-width: 576px) {
    .prod-install-form-grid { grid-template-columns: 1fr; }
}
.prod-order-title.text-dispatch-done {
    color: #047857 !important;
}
.prod-order-title.text-dispatch-ready {
    color: #a16207 !important;
}
.prod-order-title.text-dispatch-partial {
    color: #c2410c !important;
}
.prod-order-lead {
    margin-top: 4px;
    font-size: 12px;
    color: #64748b;
}
.prod-order-head-side {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 8px;
    flex-shrink: 0;
    margin-left: auto;
}
.prod-order-card.is-user-view-card .prod-order-head-side {
    flex-direction: row;
    align-items: center;
    gap: 8px;
}
.prod-status-badge {
    display: inline-flex;
    align-items: center;
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 11px;
    font-weight: 700;
}
.prod-dispatch-timing {
    display: inline-block !important;
    margin-top: 4px;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.3;
    white-space: nowrap;
    text-transform: none;
    letter-spacing: 0;
}
.prod-dispatch-timing.is-early,
.prod-dispatch-timing.is-ontime {
    background: #dcfce7;
    color: #166534;
}
.prod-dispatch-timing.is-due {
    background: #fef3c7;
    color: #92400e;
}
.prod-dispatch-timing.is-late,
.prod-dispatch-timing.is-overdue {
    background: #fee2e2;
    color: #991b1b;
}
.prod-order-remark {
    margin: .85rem 1rem 1rem;
    padding: .75rem .85rem;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    background: #f8fafc;
}
.prod-order-remark-label {
    display: block;
    font-size: 11px;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: .04em;
    margin-bottom: 6px;
}
.prod-order-remark-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 220px;
    overflow-y: auto;
    margin-bottom: 8px;
}
.prod-order-remark-empty {
    font-size: 12px;
    padding: 4px 0;
}
.prod-order-remark-item {
    padding: 8px 10px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    background: #fff;
}
.prod-order-remark-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 10px;
    align-items: baseline;
    margin-bottom: 4px;
    font-size: 11px;
    color: #64748b;
}
.prod-order-remark-meta strong {
    color: #0f172a;
    font-size: 12px;
}
.prod-order-remark-text {
    font-size: 13px;
    color: #334155;
    white-space: pre-wrap;
    word-break: break-word;
}
.prod-order-remark-row {
    display: flex;
    gap: 8px;
    align-items: flex-start;
}
.prod-order-remark-row textarea {
    flex: 1 1 auto;
    min-height: 58px;
    resize: vertical;
}
.prod-order-remark-row .btn {
    flex: 0 0 auto;
    white-space: nowrap;
}
.prod-site-clearance {
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.prod-sc-check {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    cursor: pointer;
    user-select: none;
}
.prod-sc-check .form-check-input {
    margin: 0;
    width: 1.1rem;
    height: 1.1rem;
    cursor: pointer;
}
.prod-status-pending { background: #fef3c7; color: #92400e; }
.prod-status-progress { background: #dbeafe; color: #1e40af; }
.prod-status-done { background: #dcfce7; color: #166534; }
.prod-status-other { background: #f1f5f9; color: #475569; }
.prod-order-actions { display: flex; gap: 4px; }
.prod-order-meta {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 8px;
    padding: .75rem 1rem;
    background: #f8fafc;
}
.prod-order-meta div { min-width: 0; }
.prod-order-meta span {
    display: block;
    font-size: 10px;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #94a3b8;
    font-weight: 700;
}
.prod-order-meta strong {
    display: block;
    margin-top: 2px;
    font-size: 12px;
    color: #1e293b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.prod-stage-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 10px;
    padding: 1rem;
    width: 100%;
}
.prod-stage-grid.is-single {
    grid-template-columns: 1fr;
}
.prod-stage-card {
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    overflow: hidden;
    background: var(--stage-top);
    box-shadow: 0 1px 2px rgba(15, 23, 42, .04);
    transition: box-shadow .15s ease, border-color .15s ease;
}
.prod-stage-card.is-admin-view.is-entered {
    border-color: var(--stage-accent);
    box-shadow: 0 0 0 2px color-mix(in srgb, var(--stage-accent) 28%, transparent), 0 4px 12px rgba(15, 23, 42, .08);
}
.prod-stage-card.is-admin-view.is-pending {
    opacity: .72;
    border-style: dashed;
}
/* Other stages softer; user's own stages pop */
.prod-stage-grid:has(.is-my-stage:not(.is-admin-view)) .prod-stage-card:not(.is-my-stage):not(.is-admin-view) {
    opacity: .72;
}
/* User stage — not entered yet: red highlight (action needed) */
.prod-stage-card.is-my-stage:not(.is-admin-view).is-pending {
    border: 2px solid #dc2626;
    background: linear-gradient(180deg, #fef2f2 0%, #fecaca 100%);
    box-shadow: 0 0 0 3px rgba(220, 38, 38, .22), 0 6px 16px rgba(220, 38, 38, .14);
    position: relative;
    opacity: 1;
    z-index: 1;
    animation: prod-need-pulse 2.4s ease-in-out infinite;
}
.prod-stage-card.is-my-stage:not(.is-admin-view).is-pending::before {
    content: '';
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 5px;
    background: #dc2626;
    border-radius: 9px 0 0 9px;
}
/* User stage — entry done: calm green */
.prod-stage-card.is-my-stage:not(.is-admin-view).is-entered {
    border: 2px solid #059669;
    background: linear-gradient(180deg, #ecfdf5 0%, #d1fae5 100%);
    box-shadow: 0 0 0 3px rgba(5, 150, 105, .18), 0 4px 12px rgba(5, 150, 105, .1);
    position: relative;
    opacity: 1;
    z-index: 1;
    animation: none;
}
.prod-stage-card.is-my-stage:not(.is-admin-view).is-entered::before {
    content: '';
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 5px;
    background: #059669;
    border-radius: 9px 0 0 9px;
}
@keyframes prod-need-pulse {
    0%, 100% { box-shadow: 0 0 0 3px rgba(220, 38, 38, .22), 0 6px 16px rgba(220, 38, 38, .14); }
    50% { box-shadow: 0 0 0 5px rgba(220, 38, 38, .34), 0 8px 18px rgba(220, 38, 38, .22); }
}
.prod-my-badge {
    display: inline-block;
    vertical-align: middle;
    color: #fff;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .04em;
    text-transform: uppercase;
    border-radius: 999px;
    padding: 2px 7px;
    line-height: 1.2;
}
.prod-my-badge.is-need-entry {
    background: #dc2626;
}
.prod-my-badge.is-done-entry {
    background: #059669;
}
.prod-entered-flag {
    display: inline-flex;
    align-items: center;
    color: var(--stage-accent);
    font-size: 15px;
    line-height: 1;
    padding: 0 2px;
}
.prod-stage-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 6px;
    padding: 10px 10px 8px;
    background: #fff;
}
.prod-stage-owners {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 6px;
    font-size: 13px;
    font-weight: 700;
    color: #0f172a;
    line-height: 1.25;
}
.prod-stage-btns { display: flex; gap: 2px; }
.prod-stage-icon {
    border: 0;
    background: transparent;
    color: #64748b;
    padding: 0 3px;
    line-height: 1;
}
.prod-stage-icon:hover { color: var(--stage-accent); }
.prod-stage-card.is-stage-locked {
    cursor: pointer;
}
.prod-stage-card.is-stage-locked:hover {
    outline: 1px solid rgba(245, 158, 11, 0.45);
}
.prod-stage-icon.is-locked {
    opacity: 0.7;
    cursor: pointer;
    pointer-events: auto !important;
}
.prod-stage-icon.is-clear { color: #b91c1c; }
.prod-stage-icon.is-clear:hover { color: #991b1b; }
.prod-stage-icon:disabled {
    opacity: .35;
    cursor: not-allowed;
    color: #94a3b8;
}
#planningUpdateModal.is-glass-type-modal .modal-dialog {
    max-width: 680px;
}
#pu_plant_site_fields.is-glass-type > .row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 12px 16px;
    margin-left: 0;
    margin-right: 0;
}
#pu_plant_site_fields.is-glass-type > .row > [class*="col-"] {
    width: auto;
    max-width: none;
    flex: none;
    padding-left: 0;
    padding-right: 0;
    display: block;
}
.prod-stage-lock {
    margin-top: 4px;
    font-size: 11px;
    line-height: 1.3;
}
.prod-stage-bottom {
    background: var(--stage-bottom);
    padding: 10px;
    border-top: 1px solid rgba(15, 23, 42, .06);
}
.prod-stage-name {
    font-size: 13px;
    font-weight: 700;
    color: #0f172a;
}
.prod-stage-status {
    margin-top: 4px;
    font-size: 11px;
    font-weight: 600;
    color: #64748b;
}
.prod-stage-status.is-set { color: #0f172a; }
.prod-stage-card.is-admin-view.is-entered .prod-stage-status.is-set {
    color: var(--stage-accent);
    font-weight: 800;
}
/* Dispatch status colors */
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-done {
    border: 2px solid #059669 !important;
    background: linear-gradient(180deg, #ecfdf5 0%, #bbf7d0 100%) !important;
    box-shadow: 0 0 0 3px rgba(5, 150, 105, .2), 0 4px 12px rgba(5, 150, 105, .12);
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-done .prod-stage-status.is-set {
    color: #047857;
    font-weight: 800;
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-ready {
    border: 2px solid #ca8a04 !important;
    background: linear-gradient(180deg, #fefce8 0%, #fef08a 100%) !important;
    box-shadow: 0 0 0 3px rgba(202, 138, 4, .22), 0 4px 12px rgba(202, 138, 4, .12);
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-ready .prod-stage-status.is-set {
    color: #a16207;
    font-weight: 800;
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-partial {
    border: 2px solid #ea580c !important;
    background: linear-gradient(180deg, #fff7ed 0%, #fdba74 100%) !important;
    box-shadow: 0 0 0 3px rgba(234, 88, 12, .22), 0 4px 12px rgba(234, 88, 12, .12);
}
.prod-stage-card[data-planning-type="dispatch"].dispatch-tone-partial .prod-stage-status.is-set {
    color: #c2410c;
    font-weight: 800;
}
html:not([data-theme="light"]) .prod-order-card {
    background: var(--bg-card, #181818);
    border-color: var(--border, rgba(255, 255, 255, .08));
    box-shadow: 0 8px 24px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-priority {
    background: linear-gradient(180deg, rgba(220, 38, 38, .18) 0%, #181818 42%);
}
html:not([data-theme="light"]) .prod-order-card.is-priority .prod-order-head {
    background: linear-gradient(90deg, rgba(220, 38, 38, .22) 0%, rgba(220, 38, 38, .06) 55%, #181818 100%);
    border-bottom-color: rgba(220, 38, 38, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-done {
    border-color: #10b981;
    background: linear-gradient(180deg, rgba(16, 185, 129, .2) 0%, #181818 48%);
    box-shadow: 0 0 0 3px rgba(16, 185, 129, .18), 0 10px 28px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-done .prod-order-head {
    background: linear-gradient(90deg, rgba(16, 185, 129, .24) 0%, rgba(16, 185, 129, .06) 55%, #181818 100%);
    border-bottom-color: rgba(16, 185, 129, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-ready {
    border-color: #eab308;
    background: linear-gradient(180deg, rgba(234, 179, 8, .2) 0%, #181818 48%);
    box-shadow: 0 0 0 3px rgba(234, 179, 8, .18), 0 10px 28px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-ready .prod-order-head {
    background: linear-gradient(90deg, rgba(234, 179, 8, .24) 0%, rgba(234, 179, 8, .06) 55%, #181818 100%);
    border-bottom-color: rgba(234, 179, 8, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-partial {
    border-color: #f97316;
    background: linear-gradient(180deg, rgba(249, 115, 22, .2) 0%, #181818 48%);
    box-shadow: 0 0 0 3px rgba(249, 115, 22, .18), 0 10px 28px rgba(0, 0, 0, .35);
}
html:not([data-theme="light"]) .prod-order-card.is-dispatch-partial .prod-order-head {
    background: linear-gradient(90deg, rgba(249, 115, 22, .24) 0%, rgba(249, 115, 22, .06) 55%, #181818 100%);
    border-bottom-color: rgba(249, 115, 22, .35);
}
html:not([data-theme="light"]) .prod-order-head {
    border-bottom-color: rgba(255, 255, 255, .07);
}
html:not([data-theme="light"]) .prod-order-sr {
    background: #272d38;
    color: #f8fafc;
}
html:not([data-theme="light"]) .prod-order-no {
    color: #60a5fa;
}
html:not([data-theme="light"]) .prod-order-title {
    color: #f1f5f9;
}
html:not([data-theme="light"]) .prod-order-lead {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-meta {
    background: #131313;
    border-top: 1px solid rgba(255, 255, 255, .06);
    border-bottom: 1px solid rgba(255, 255, 255, .06);
}
html:not([data-theme="light"]) .prod-order-meta span {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-meta strong {
    color: #e2e8f0;
}
html:not([data-theme="light"]) .prod-order-remark {
    background: #131313;
    border-color: rgba(255, 255, 255, .08);
}
html:not([data-theme="light"]) .prod-order-remark-label {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-remark-item {
    background: #1e1e1e;
    border-color: rgba(255, 255, 255, .08);
}
html:not([data-theme="light"]) .prod-order-remark-meta {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-order-remark-meta strong {
    color: #f1f5f9;
}
html:not([data-theme="light"]) .prod-order-remark-text {
    color: #cbd5e1;
}
html:not([data-theme="light"]) .prod-stage-card {
    border-color: rgba(255, 255, 255, .1);
}
html:not([data-theme="light"]) .prod-stage-top {
    background: #1f242d;
}
html:not([data-theme="light"]) .prod-stage-owners {
    color: #f1f5f9;
}
html:not([data-theme="light"]) .prod-stage-icon {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-stage-card.is-my-stage:not(.is-admin-view) .prod-stage-top {
    background: #fff;
}
html:not([data-theme="light"]) .prod-stage-card.is-my-stage:not(.is-admin-view) .prod-stage-owners {
    color: #0f172a;
}
html:not([data-theme="light"]) .prod-stage-lock {
    color: #94a3b8 !important;
}
html:not([data-theme="light"]) .prod-stage-by {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-entry-at {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-stage-history {
    background: #131313;
    border-color: rgba(255, 255, 255, .08);
}
html:not([data-theme="light"]) .prod-stage-history-title,
html:not([data-theme="light"]) .prod-stage-history-empty,
html:not([data-theme="light"]) .prod-hist-meta {
    color: #94a3b8;
}
html:not([data-theme="light"]) .prod-hist-change {
    color: #e2e8f0;
}
html:not([data-theme="light"]) .prod-dispatch-timing.is-early,
html:not([data-theme="light"]) .prod-dispatch-timing.is-ontime {
    background: rgba(22, 163, 74, .2);
    color: #86efac;
}
html:not([data-theme="light"]) .prod-dispatch-timing.is-due {
    background: rgba(245, 158, 11, .2);
    color: #fcd34d;
}
html:not([data-theme="light"]) .prod-dispatch-timing.is-late,
html:not([data-theme="light"]) .prod-dispatch-timing.is-overdue {
    background: rgba(220, 38, 38, .22);
    color: #fca5a5;
}
html:not([data-theme="light"]) #planningUpdateModal .alert-warning {
    background: rgba(245, 158, 11, .12);
    border-color: rgba(245, 158, 11, .35);
    color: #fde68a;
}
html:not([data-theme="light"]) #planningUpdateModal .alert-warning .text-danger {
    color: #fca5a5 !important;
}
.prod-stage-extra {
    margin-top: 4px;
    font-size: 11px;
    color: #166534;
    font-weight: 600;
}
.prod-stage-by {
    margin-top: 4px;
    font-size: 10px;
    color: #475569;
}
.prod-stage-by.is-admin-entry {
    margin-top: 8px;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}
.prod-entry-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    background: #0f172a;
    color: #fff;
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.2;
}
.prod-entry-chip i { font-size: 12px; opacity: .9; }
.prod-entry-at {
    font-size: 10px;
    color: #64748b;
    font-weight: 600;
}
.prod-stage-history {
    background: #fff;
    border-top: 1px dashed #e2e8f0;
    padding: 8px 10px 10px;
}
.prod-stage-history-title {
    font-size: 10px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .04em;
    color: #64748b;
    margin-bottom: 6px;
    display: flex;
    align-items: center;
    gap: 4px;
}
.prod-stage-history-empty {
    font-size: 11px;
    color: #94a3b8;
}
.prod-stage-history-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    max-height: 140px;
    overflow: auto;
}
.prod-stage-history-list li {
    padding-left: 8px;
    border-left: 2px solid var(--stage-accent);
}
.prod-hist-change {
    font-size: 11px;
    color: #334155;
    line-height: 1.3;
}
.prod-hist-change span { color: #94a3b8; }
.prod-hist-side {
    display: block;
    margin-top: 2px;
    font-size: 10px;
    font-weight: 600;
    line-height: 1.35;
    color: #166534;
}
.prod-hist-change span .prod-hist-side {
    color: #64748b;
    font-weight: 600;
}
.prod-hist-change strong .prod-hist-side {
    color: #166534;
}
.prod-stage-card[data-planning-type="glass_order"] .prod-stage-history-list {
    max-height: 180px;
}
.prod-hist-meta {
    font-size: 10px;
    color: #64748b;
    margin-top: 1px;
}
@media (max-width: 576px) {
    .prod-card-grid { grid-template-columns: 1fr; }
    .prod-order-meta { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .prod-stage-grid { grid-template-columns: 1fr; }
}
.prod-sc-brief .prod-order-head-main {
    max-width: 150px;
    flex: 0 0 auto;
}
html:not([data-theme="light"]) .prod-sc-brief .prod-sc-inline-meta > div span {
    color: rgba(255, 255, 255, .45);
}
html:not([data-theme="light"]) .prod-sc-brief .prod-sc-inline-meta > div strong {
    color: #f8fafc;
}

/* ——— Production module responsive (all screens) ——— */
#prodFilterForm {
    row-gap: .65rem;
}
@media (max-width: 1199px) {
    .prod-filter-search { max-width: 220px; }
    .prod-filter-ordertype,
    .prod-filter-ordertype .select2-container { max-width: 120px; }
    .prod-filter-sitetype,
    .prod-filter-sitetype .select2-container { max-width: 150px; }
    .prod-filter-sort,
    .prod-filter-sort .select2-container { max-width: 155px; }
    .prod-filter-status,
    .prod-filter-status .select2-container { max-width: 120px; }
    .prod-filter-clearance,
    .prod-filter-clearance .select2-container { max-width: 120px; }
    .prod-filter-date { max-width: 150px; }
    .prod-filter-reset-wrap { max-width: 90px; }
    .prod-order-meta {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
    .prod-stage-grid {
        grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    }
}
@media (max-width: 991px) {
    .prod-order-meta {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
    .prod-order-head-side {
        flex-wrap: wrap;
        justify-content: flex-end;
        gap: 6px;
    }
    .prod-head-check {
        font-size: 10px;
        padding: 2px 6px 2px 4px;
    }
    .prod-head-reason {
        max-width: 160px;
        font-size: 10px;
    }
    .prod-sc-brief .prod-order-head {
        flex-wrap: wrap;
    }
    .prod-sc-brief .prod-order-head-main {
        max-width: none;
        flex: 1 1 auto;
    }
    .prod-sc-brief .prod-order-head-side {
        flex: 1 1 100%;
        width: 100%;
    }
    .prod-sc-brief .prod-sc-inline-meta {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}
@media (max-width: 767px) {
    .prod-order-card {
        border-radius: 12px;
    }
    .prod-order-card.is-sub-order {
        margin-left: .5rem;
        width: calc(100% - .5rem);
    }
    .prod-order-head {
        padding: .75rem .75rem .6rem;
        gap: 8px;
    }
    .prod-order-title {
        font-size: .95rem;
    }
    .prod-order-meta {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        padding: .65rem .75rem;
        gap: 8px 10px;
    }
    .prod-order-meta strong {
        white-space: normal;
    }
    .prod-stage-grid {
        grid-template-columns: 1fr;
        padding: .75rem;
        gap: 8px;
    }
    .prod-stage-grid:not(.is-single) .prod-stage-card[data-planning-type="installation"] {
        grid-column: auto;
    }
    .prod-head-checklist {
        gap: 4px 6px;
    }
    .prod-order-actions .btn {
        padding: .25rem .4rem;
    }
    .prod-sc-brief .prod-sc-inline-meta {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .prod-sc-brief .prod-sc-head-actions {
        width: 100%;
        justify-content: flex-end;
        margin-top: 4px;
    }
    #planningUpdateModal .modal-dialog,
    #planningUpdateModal.is-glass-type-modal .modal-dialog {
        margin: .5rem;
        max-width: calc(100% - 1rem);
    }
}
@media (max-width: 480px) {
    .prod-order-sr {
        min-width: 30px;
        height: 30px;
        font-size: 11px;
        padding: 0 6px;
    }
    .prod-order-meta {
        grid-template-columns: 1fr 1fr;
    }
    .prod-filter-search,
    .prod-filter-ordertype,
    .prod-filter-sitetype,
    .prod-filter-sort,
    .prod-filter-status,
    .prod-filter-clearance,
    .prod-filter-date {
        max-width: none;
        flex: 1 1 100%;
    }
    .prod-sc-brief .prod-sc-inline-meta {
        grid-template-columns: 1fr 1fr;
    }
}
.prod-hold-action {
    margin-top: 6px;
    padding: 6px;
    border-radius: 6px;
    background: #fff7ed;
    border: 1px solid #fdba74;
    color: #9a3412;
}
.prod-hold-action-label {
    display: block;
    font-size: 10px;
    font-weight: 700;
    margin-bottom: 4px;
}
.prod-hold-action-input {
    width: 100%;
    min-height: 44px;
    border: 1px solid #fdba74;
    border-radius: 6px;
    padding: 4px 6px;
    font-size: 11px;
    resize: vertical;
    background: #fff;
    color: #0f172a;
}
.prod-hold-action-save {
    margin-top: 4px;
    border: 0;
    border-radius: 6px;
    background: #c2410c;
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    padding: 3px 8px;
}
.prod-hold-action-text {
    font-size: 11px;
    font-weight: 600;
    color: #0f172a;
    white-space: pre-wrap;
}
html:not([data-theme="light"]) .prod-hold-action-text {
    color: #f8fafc;
}
</style>


<div class="d-flex justify-content-between align-items-center mb-4 fade-in flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-1" style="color: var(--text-primary);"><?= !empty($isSiteClearancePendingView) ? 'Site Clearance Pending' : 'Production Orders' ?></h4>
        <p class="mb-0" style="color: var(--text-muted);"><?= !empty($isSiteClearancePendingView) ? 'Active production orders waiting for site clearance.' : 'Won inquiries and manual projects for production.' ?></p>
            </div>
    <?php if ($canCreateOrder && empty($isSiteClearancePendingView)): ?>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($wonAvailable): ?>
            <div class="dropdown">
                <button class="btn-lms btn-lms-ghost dropdown-toggle" type="button" data-bs-toggle="dropdown">
                    <i class="bi bi-trophy"></i> From Won Inquiry
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0" style="max-height:280px;overflow:auto;min-width:280px;">
                    <?php foreach ($wonAvailable as $w): ?>
                        <?php
                        $wonName = trim((string) ($w['client_name'] ?? ''));
                        if ($wonName === '') {
                            $wonName = trim((string) ($w['customer_name'] ?? ''));
                        }
                        if ($wonName === '') {
                            $wonName = trim((string) ($w['basic_customer_name'] ?? ''));
                        }
                        if ($wonName === '') {
                            $wonName = trim((string) ($w['dealer_name'] ?? ''));
                        }
                        if ($wonName === '') {
                            $wonName = trim((string) ($w['architect_name'] ?? ''));
                        }
                        $wonNameShort = $wonName;
                        if ($wonNameShort !== '' && mb_strlen($wonNameShort) > 28) {
                            $wonNameShort = rtrim(mb_substr($wonNameShort, 0, 28)) . '…';
                        }
                        $wonLabel = normalizeInquiryNo((string) $w['inquiry_no'], (int) $w['id']);
                        if ($wonNameShort !== '') {
                            $wonLabel .= ' · ' . $wonNameShort;
                        }
                        ?>
                        <li>
                            <a class="dropdown-item" href="<?= BASE_URL ?>pages/production_order_create.php?inquiry_id=<?= (int) $w['id'] ?>" title="<?= htmlspecialchars($wonName !== '' ? $wonName : $wonLabel) ?>">
                                <?= htmlspecialchars($wonLabel) ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>pages/production_order_create.php" class="btn-lms btn-lms-primary">
            <i class="bi bi-plus-lg"></i> Create Manual
        </a>
    </div>
    <?php endif; ?>
                    </div>

<div class="card border-0 shadow-sm fade-in mb-4">
            <div class="card-body">
        <form method="GET" id="prodFilterForm" class="row g-2 align-items-end">
            <?php if (!empty($isSiteClearancePendingView)): ?>
                <input type="hidden" name="site_clearance" value="pending">
            <?php endif; ?>
            <?php if ($prodPerPage !== '10'): ?>
                <input type="hidden" name="per_page" value="<?= htmlspecialchars($prodPerPage) ?>">
            <?php endif; ?>
            <div class="col-md-3 col-12 prod-filter-search">
                <label class="form-label text-muted small fw-bold mb-1">Search</label>
                <input type="text" name="q" id="prodFilterQ" value="<?= htmlspecialchars($q) ?>" class="form-control" placeholder="Search by project no, name">
            </div>
            <div class="col-md-1 col-6 prod-filter-ordertype">
                <label class="form-label text-muted small fw-bold mb-1">Order Type</label>
                <select name="order_type" id="prodFilterOrderType" class="form-select js-select2" data-placeholder="Select order type" data-search="off" data-allow-clear="off">
                    <option value="All" <?= $filterOrderType === 'All' ? 'selected' : '' ?>>All</option>
                    <?php foreach ($orderTypeFilterOptions as $otOpt): ?>
                        <option value="<?= htmlspecialchars($otOpt) ?>" <?= $filterOrderType === $otOpt ? 'selected' : '' ?>>
                            <?= htmlspecialchars($otOpt) ?>
                        </option>
                    <?php endforeach; ?>
                        </select>
                    </div>
            <?php if (empty($isSiteClearancePendingView)): ?>
                <?php if ($isGautamUser && !$isAdminRole): ?>
            <div class="col-md-2 col-6 prod-filter-sitetype">
                <label class="form-label text-muted small fw-bold mb-1">Dispatch Status</label>
                <select name="dispatch_status" id="prodFilterDispatchStatus" class="form-select js-select2" data-placeholder="Dispatch Status" data-search="off" data-allow-clear="off">
                    <option value="All" <?= $filterDispatchStatus === 'All' ? 'selected' : '' ?>>All</option>
                    <?php foreach ($dispatchFilterOptions as $dsOpt): ?>
                        <option value="<?= (int) $dsOpt['id'] ?>" <?= (string) $filterDispatchStatus === (string) (int) $dsOpt['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dsOpt['status_name']) ?>
                        </option>
                            <?php endforeach; ?>
                    <option value="none" <?= $filterDispatchStatus === 'none' ? 'selected' : '' ?>>In Production</option>
                        </select>
                    </div>
                <?php elseif ($canUseSiteStatusFilters): ?>
            <div class="col-md-2 col-6 prod-filter-sitetype">
                <label class="form-label text-muted small fw-bold mb-1">Site Type</label>
                <select name="work" id="prodFilterWork" class="form-select js-select2" data-placeholder="Select site type" data-allow-clear="off">
                    <option value="All" <?= $filterWork === 'All' ? 'selected' : '' ?>>All</option>
                    <?php foreach ($siteTypesFilter as $stOpt): ?>
                        <option value="<?= (int) $stOpt['id'] ?>" <?= (string) $filterWork === (string) (int) $stOpt['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($stOpt['site_type_name']) ?>
                        </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            <?php else: ?>
            <div class="col-md-1 col-6 prod-filter-clearance">
                <label class="form-label text-muted small fw-bold mb-1">Site Clearance</label>
                <select name="clearance" id="prodFilterClearance" class="form-select js-select2" data-placeholder="Site Clearance" data-search="off" data-allow-clear="off">
                    <option value="All" <?= $filterSiteClearance === 'All' ? 'selected' : '' ?>>All</option>
                    <option value="Yes" <?= $filterSiteClearance === 'Yes' ? 'selected' : '' ?>>Yes</option>
                    <option value="No" <?= $filterSiteClearance === 'No' ? 'selected' : '' ?>>No</option>
                        </select>
            </div>
            <?php endif; ?>
            <?php if ($canUseSiteStatusFilters): ?>
            <div class="col-md-1 col-6 prod-filter-status">
                <label class="form-label text-muted small fw-bold mb-1">Status</label>
                <select name="status" id="prodFilterStatus" class="form-select js-select2" data-placeholder="Status" data-search="off" data-allow-clear="off">
                    <option value="All" <?= $filterStatus === 'All' ? 'selected' : '' ?>>All</option>
                    <option value="Pending" <?= $filterStatus === 'Pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="Completed" <?= $filterStatus === 'Completed' ? 'selected' : '' ?>>Completed</option>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-md-2 col-6 prod-filter-fpa">
                <label class="form-label text-muted small fw-bold mb-1">Final Approval</label>
                <select name="fpa" id="prodFilterFpa" class="form-select js-select2" data-placeholder="Final Approval" data-search="off" data-allow-clear="off">
                    <option value="All" <?= $filterFpa === 'All' ? 'selected' : '' ?>>All</option>
                    <?php foreach ($fpaFilterOptions as $fpaOptKey => $fpaOptName): ?>
                        <option value="<?= $fpaOptKey ?>" <?= $filterFpa === $fpaOptKey ? 'selected' : '' ?>><?= $fpaOptName ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 col-6 prod-filter-sort">
                <label class="form-label text-muted small fw-bold mb-1">Sort by Order No.</label>
                <select name="sort" id="prodFilterSort" class="form-select js-select2" data-placeholder="Sort" data-search="off" data-allow-clear="off">
                    <option value="order_no_desc" <?= $sortBy === 'order_no_desc' ? 'selected' : '' ?>>Order No Recent</option>
                    <option value="order_no_asc" <?= $sortBy === 'order_no_asc' ? 'selected' : '' ?>>Order No Older</option>
                </select>
            </div>
            <div class="col-md-2 col-6 prod-filter-date">
                <label class="form-label text-muted small fw-bold mb-1">From Date</label>
                <input type="date" name="date_from" id="prodFilterDateFrom" class="form-control"
                       value="<?= htmlspecialchars($filterDateFrom) ?>" title="From Date" aria-label="From Date"
                       min="1900-01-01" max="9999-12-31">
            </div>
            <div class="col-md-2 col-6 prod-filter-date">
                <label class="form-label text-muted small fw-bold mb-1">To Date</label>
                <input type="date" name="date_to" id="prodFilterDateTo" class="form-control"
                       value="<?= htmlspecialchars($filterDateTo) ?>" title="To Date" aria-label="To Date"
                       min="1900-01-01" max="9999-12-31">
            </div>
            <div class="col-md-1 col-6 d-flex gap-2 align-items-end prod-filter-reset-wrap">
                <a href="<?= BASE_URL ?>pages/production.php<?= !empty($isSiteClearancePendingView) ? '?site_clearance=pending' : '?status=Pending' ?>" id="prodFilterReset" class="btn btn-outline-secondary prod-filter-reset is-idle" aria-disabled="true">Reset</a>
            </div>
        </form>
        <style>
        /* Production page: hide Select2 clear (X) icons */
        .lms-main .select2-selection__clear {
            display: none !important;
        }
        .prod-filter-reset.is-idle {
            cursor: default !important;
            opacity: .55;
            pointer-events: none;
        }
        .prod-filter-reset.is-active {
            cursor: pointer !important;
            opacity: 1;
            pointer-events: auto;
        }
        /* Search — slightly compact */
        .prod-filter-search {
            max-width: 260px;
        }
        /* Order Type / Site Type — compact widths */
        .prod-filter-ordertype {
            max-width: 140px;
        }
        .prod-filter-ordertype .select2-container {
            width: 100% !important;
            max-width: 140px;
        }
        .prod-filter-sitetype {
            max-width: 180px;
        }
        .prod-filter-sitetype .select2-container {
            width: 100% !important;
            max-width: 180px;
        }
        .prod-filter-sort {
            max-width: 185px;
        }
        .prod-filter-sort .select2-container {
            width: 100% !important;
            max-width: 185px;
        }
        .prod-filter-status {
            max-width: 140px;
        }
        .prod-filter-status .select2-container {
            width: 100% !important;
            max-width: 140px;
        }
        .prod-filter-fpa {
            max-width: 165px;
        }
        .prod-filter-fpa .select2-container {
            width: 100% !important;
            max-width: 165px;
        }
        .prod-filter-clearance {
            max-width: 140px;
        }
        .prod-filter-clearance .select2-container {
            width: 100% !important;
            max-width: 140px;
        }
        /* From / To Date — same compact pattern as Site Type */
        .prod-filter-date {
            max-width: 180px;
        }
        .prod-filter-date .form-control {
            width: 100%;
            min-height: 38px;
        }
        .prod-filter-reset-wrap {
            max-width: 100px;
        }
        @media (max-width: 767px) {
            .prod-filter-search,
            .prod-filter-ordertype,
            .prod-filter-sitetype,
            .prod-filter-sort,
            .prod-filter-status,
            .prod-filter-clearance,
            .prod-filter-fpa,
            .prod-filter-fpa .select2-container,
            .prod-filter-date,
            .prod-filter-reset-wrap { max-width: none; }
            .prod-filter-ordertype .select2-container,
            .prod-filter-sitetype .select2-container,
            .prod-filter-sort .select2-container,
            .prod-filter-status .select2-container,
            .prod-filter-clearance .select2-container { max-width: none; }
        }
        </style>
        <script>
        (function () {
            var DEFAULTS = {
                q: '',
                order_type: 'All',
                work: 'All',
                dispatch_status: 'All',
                clearance: <?= !empty($isSiteClearancePendingView) ? "'No'" : "''" ?>,
                status: <?= !empty($isSiteClearancePendingView) ? "'All'" : "'Pending'" ?>,
                fpa: 'All',
                sort: 'order_no_desc',
                date_from: '',
                date_to: ''
            };
            var searchTimer = null;
            function val(el) {
                if (!el) return '';
                return String(el.value || '').trim();
            }
            function isDirty() {
                var q = val(document.getElementById('prodFilterQ'));
                var ot = val(document.getElementById('prodFilterOrderType')) || 'All';
                var work = val(document.getElementById('prodFilterWork')) || 'All';
                var ds = val(document.getElementById('prodFilterDispatchStatus')) || 'All';
                var clearance = val(document.getElementById('prodFilterClearance')) || 'All';
                var statusEl = document.getElementById('prodFilterStatus');
                var status = statusEl ? (val(statusEl) || DEFAULTS.status) : DEFAULTS.status;
                var fpa = val(document.getElementById('prodFilterFpa')) || 'All';
                var sort = val(document.getElementById('prodFilterSort')) || 'order_no_desc';
                var df = val(document.getElementById('prodFilterDateFrom'));
                var dt = val(document.getElementById('prodFilterDateTo'));
                if (ot === '') ot = 'All';
                if (work === '') work = 'All';
                if (ds === '') ds = 'All';
                if (clearance === '') clearance = 'All';
                if (status === '') status = 'All';
                return q !== DEFAULTS.q
                    || ot !== DEFAULTS.order_type
                    || work !== DEFAULTS.work
                    || ds !== DEFAULTS.dispatch_status
                    || (DEFAULTS.clearance !== '' && clearance !== DEFAULTS.clearance)
                    || status !== DEFAULTS.status
                    || fpa !== DEFAULTS.fpa
                    || sort !== DEFAULTS.sort
                    || df !== DEFAULTS.date_from
                    || dt !== DEFAULTS.date_to;
            }
            function syncReset() {
                var btn = document.getElementById('prodFilterReset');
                if (!btn) return;
                var dirty = isDirty();
                btn.classList.toggle('is-idle', !dirty);
                btn.classList.toggle('is-active', dirty);
                btn.setAttribute('aria-disabled', dirty ? 'false' : 'true');
                if (dirty) {
                    btn.removeAttribute('tabindex');
                } else {
                    btn.setAttribute('tabindex', '-1');
                }
            }
            function submitForm() {
                var form = document.getElementById('prodFilterForm');
                if (form) form.submit();
            }
            function bind() {
                var form = document.getElementById('prodFilterForm');
                if (!form) return;
                var q = document.getElementById('prodFilterQ');
                if (q) {
                    q.addEventListener('input', function () {
                        syncReset();
                        if (searchTimer) clearTimeout(searchTimer);
                        searchTimer = setTimeout(submitForm, 1500);
                    });
                    q.addEventListener('keydown', function (e) {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            if (searchTimer) clearTimeout(searchTimer);
                            submitForm();
                        }
                    });
                }
                ['prodFilterOrderType', 'prodFilterWork', 'prodFilterDispatchStatus', 'prodFilterClearance', 'prodFilterStatus', 'prodFilterFpa', 'prodFilterSort', 'prodFilterDateFrom', 'prodFilterDateTo'].forEach(function (id) {
                    var el = document.getElementById(id);
                    if (!el) return;
                    el.addEventListener('change', function () {
                        syncReset();
                        submitForm();
                    });
                });
                if (window.jQuery) {
                    jQuery('#prodFilterOrderType, #prodFilterWork, #prodFilterDispatchStatus, #prodFilterClearance, #prodFilterStatus, #prodFilterFpa, #prodFilterSort')
                        .on('change select2:select select2:clear', function () {
                            syncReset();
                            submitForm();
                        });
                }
                syncReset();
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function () {
                    setTimeout(bind, 50);
                });
            } else {
                setTimeout(bind, 50);
            }
        })();
        </script>
    </div>
                    </div>

<?php
$planShort = [
    'raw_material' => 'Raw Material',
    'hardware' => 'Hardware',
    'measurement_inform' => 'Measurements',
    'final_measurement' => 'Final Measurement',
    'final_production_approval' => 'Final Production Approval',
    'final_production_size' => 'Final Production Size',
    'production_report_print' => 'Prod. Report Print',
    'production_report_cross_check' => 'Prod. Cross check',
    'production_planning_report' => 'Prod. Planning Report',
    'plited_integrated_order' => 'Plited & Integrated Order Status',
    'material_coating' => 'Material Coating',
    'hardware_status' => 'Hardware Status',
    'glass_order_intimation' => 'Glass Order Intimation',
    'glass_type_plant_site' => 'Glass Type / Ordered Qty / Exp. Delivery',
    'glass_order' => 'Glass Order Status',
    'glass_received' => 'Glass received Status',
    'fabrication' => 'Fabrication',
    'expected_completion' => 'Expected Completion',
    'quality_check' => 'Quality Check',
    'packing' => 'Packing',
    'dispatch' => 'Dispatch Status & Date',
    'installation' => 'Installation / Frame & Glass Lifting',
];
$planOwners = [
    'raw_material' => 'Tejas & Jyoti',
    'hardware' => 'Sagar & Jyoti',
    'measurement_inform' => 'Marshal / Lead',
    'final_measurement' => 'Gautam',
    'final_production_approval' => 'Marshal',
    'final_production_size' => 'Dolly',
    'production_report_print' => 'Disha',
    'production_report_cross_check' => 'Marshal',
    'production_planning_report' => 'Jay',
    'plited_integrated_order' => 'Jyoti & Jay',
    'material_coating' => 'Tejas',
    'hardware_status' => 'Sagar',
    'glass_order_intimation' => 'Jay',
    'glass_type_plant_site' => 'Jay',
    'glass_order' => 'Jyoti',
    'glass_received' => 'Jay & Gautam',
    'fabrication' => 'Tejas',
    'expected_completion' => 'Jay & Tejas',
    'quality_check' => 'Tejas & Sagar',
    'packing' => 'Jay',
    'dispatch' => 'Jay',
    'installation' => 'Gautam',
];
?>

<?php if (!$orders): ?>
    <div class="card border-0 shadow-sm fade-in">
        <div class="card-body text-center text-muted py-5">No production orders yet.</div>
                    </div>
<?php else: ?>
<div class="prod-card-grid fade-in">
    <?php $srNo = $prodOffset; foreach ($orders as $o):
        $srNo++;
        $statusClass = match ($o['status']) {
            'Pending' => 'prod-status-pending',
            'In Production' => 'prod-status-progress',
            'Completed' => 'prod-status-done',
            default => 'prod-status-other'
        };
        $leadDisplay = trim((string) ($o['lead_name'] ?: ($o['customer_name'] ?? ''))) ?: '—';
        $createdBy = trim((string) ($o['created_by_name'] ?? '')) ?: trim((string) ($o['created_by_username'] ?? '')) ?: '—';
        $startTxt = !empty($o['start_date']) ? date('d M Y', strtotime($o['start_date'])) : '—';
        $dispatchTxt = !empty($o['dispatch_date']) ? date('d M Y', strtotime($o['dispatch_date'])) : '—';
        $inqNo = !empty($o['inquiry_no']) ? normalizeInquiryNo((string) $o['inquiry_no'], (int) ($o['inquiry_id'] ?? 0)) : '';

        // Site Clearance Pending module: brief card only (no stage checklist / planning grid)
        if (!empty($isSiteClearancePendingView)) {
            $plannedDispatchYmdSc = !empty($o['dispatch_date']) ? date('Y-m-d', strtotime((string) $o['dispatch_date'])) : '';
            $dispatchTimingSc = ($plannedDispatchYmdSc !== '')
                ? productionDispatchTiming($plannedDispatchYmdSc, null)
                : null;
            $scOnBrief = (int) ($o['site_clearance'] ?? 0) === 1;
            $isSubOrderSc = !empty($o['_is_sub']);
            $isParentGroupSc = !empty($o['_has_children']);
            $installPendingTopSc = !empty($o['_install_pending_top']) && !empty($isAdminView);
            ?>
    <article class="prod-order-card prod-sc-brief is-expanded<?= $isSubOrderSc ? ' is-sub-order' : '' ?><?= $isParentGroupSc ? ' is-parent-group' : '' ?><?= $installPendingTopSc ? ' is-install-pending-top' : '' ?>" data-order-id="<?= (int) $o['id'] ?>"<?= $isSubOrderSc ? ' data-is-sub="1"' : '' ?><?= $isParentGroupSc ? ' data-has-children="1"' : '' ?>>
        <div class="prod-order-head is-static">
            <div class="prod-order-sr" title="Order No."><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></div>
            <div class="prod-order-head-main">
                <div class="prod-order-no"><?= htmlspecialchars((string) $o['project_no']) ?></div>
                <h5 class="prod-order-title"><?= htmlspecialchars((string) $o['project_name']) ?></h5>
                        </div>
            <div class="prod-order-head-side">
                <div class="prod-sc-inline-meta">
                    <div><span>Order No.</span><strong><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></strong></div>
                    <div><span>Order Type</span><strong><?= htmlspecialchars(trim((string) ($o['order_type'] ?? '')) ?: '—') ?></strong></div>
                    <div><span>Windows</span><strong><?= (int) $o['total_window_qty'] ?></strong></div>
                    <div><span>Start</span><strong><?= htmlspecialchars($startTxt) ?></strong></div>
                    <div data-role="dispatch-meta">
                        <span>Dispatch</span>
                        <strong><?= htmlspecialchars($dispatchTxt) ?></strong>
                        <?php if ($dispatchTimingSc): ?>
                            <span class="prod-dispatch-timing is-<?= htmlspecialchars($dispatchTimingSc['tone']) ?>"><?= htmlspecialchars($dispatchTimingSc['label']) ?></span>
                        <?php endif; ?>
                        </div>
                    <?php if ($canSiteClearance): ?>
                    <div class="prod-site-clearance" data-role="site-clearance-wrap">
                        <span>Site Clearance</span>
                        <label class="prod-sc-check">
                            <input type="checkbox" class="form-check-input"
                                   data-role="site-clearance"
                                   data-order-id="<?= (int) $o['id'] ?>"
                                   <?= $scOnBrief ? 'checked' : '' ?>
                                   onchange="toggleSiteClearance(this)">
                            <strong data-role="site-clearance-label"><?= $scOnBrief ? 'Yes' : 'No' ?></strong>
                        </label>
                        </div>
                    <?php else: ?>
                    <div><span>Site Clearance</span><strong><?= $scOnBrief ? 'Yes' : 'No' ?></strong></div>
                    <?php endif; ?>
                    </div>
                <div class="prod-sc-head-actions">
                    <span class="prod-status-badge <?= $statusClass ?>"><?= htmlspecialchars((string) $o['status']) ?></span>
                    <?php if ($canEdit): ?>
                        <a href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $o['id'] ?>" class="btn btn-sm btn-light border" title="Edit">
                            <i class="bi bi-pencil"></i>
                        </a>
                    <?php endif; ?>
                    </div>
            </div>
        </div>
    </article>
            <?php
            continue;
        }

        $planCellsAll = [
            'raw_material' => [
                'status' => trim((string) ($o['raw_material_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['raw_material_status_id'] ?? 0),
                'by' => trim((string) ($o['raw_material_updated_by_name'] ?? '')) ?: trim((string) ($o['raw_material_updated_by_username'] ?? '')),
                'at' => !empty($o['raw_material_updated_at']) ? date('d M Y, h:i A', strtotime($o['raw_material_updated_at'])) : '',
                'set' => trim((string) ($o['raw_material_status_name'] ?? '')) !== '',
            ],
            'hardware' => [
                'status' => trim((string) ($o['hardware_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['hardware_status_id'] ?? 0),
                'by' => trim((string) ($o['hardware_updated_by_name'] ?? '')) ?: trim((string) ($o['hardware_updated_by_username'] ?? '')),
                'at' => !empty($o['hardware_updated_at']) ? date('d M Y, h:i A', strtotime($o['hardware_updated_at'])) : '',
                'set' => trim((string) ($o['hardware_status_name'] ?? '')) !== '',
            ],
            'measurement_inform' => [
                'status' => trim((string) ($o['measurement_inform_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['measurement_inform_status_id'] ?? 0),
                'by' => trim((string) ($o['measurement_inform_updated_by_name'] ?? '')) ?: trim((string) ($o['measurement_inform_updated_by_username'] ?? '')),
                'at' => !empty($o['measurement_inform_updated_at']) ? date('d M Y, h:i A', strtotime($o['measurement_inform_updated_at'])) : '',
                'set' => trim((string) ($o['measurement_inform_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'final_measurement' => (static function () use ($o) {
                $fmStatus = trim((string) ($o['final_measurement_status_name'] ?? ''));
                $fmQty = isset($o['final_measurement_qty']) && $o['final_measurement_qty'] !== null && $o['final_measurement_qty'] !== ''
                    ? (int) $o['final_measurement_qty']
                    : null;
                $win = (int) ($o['total_window_qty'] ?? 0);
                $pend = ($fmQty !== null) ? max(0, $win - $fmQty) : null;
                $statusShow = $fmStatus !== '' ? $fmStatus : 'Not set';
                if (strtolower($fmStatus) === 'partial' && $fmQty !== null) {
                    $statusShow = 'Partial · Measured ' . $fmQty . ' · Pending ' . $pend;
                } elseif (strtolower($fmStatus) === 'complete' && $fmQty !== null) {
                    $statusShow = 'Complete · Qty ' . $fmQty;
                }
                return [
                    'status' => $statusShow,
                    'status_name' => $fmStatus,
                    'status_id' => (int) ($o['final_measurement_status_id'] ?? 0),
                    'by' => trim((string) ($o['final_measurement_updated_by_name'] ?? '')) ?: trim((string) ($o['final_measurement_updated_by_username'] ?? '')),
                    'at' => !empty($o['final_measurement_updated_at']) ? date('d M Y, h:i A', strtotime($o['final_measurement_updated_at'])) : '',
                    'set' => $fmStatus !== '',
                    'measured_qty' => $fmQty,
                    'pending_qty' => $pend,
                    'status_date' => !empty($o['final_measurement_date']) ? date('Y-m-d', strtotime($o['final_measurement_date'])) : '',
                    'status_date_disp' => !empty($o['final_measurement_date']) ? date('d M Y', strtotime($o['final_measurement_date'])) : '',
                ];
            })(),
            'final_production_approval' => [
                'status' => trim((string) ($o['final_production_approval_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['final_production_approval_status_id'] ?? 0),
                'by' => trim((string) ($o['final_production_approval_updated_by_name'] ?? '')) ?: trim((string) ($o['final_production_approval_updated_by_username'] ?? '')),
                'at' => !empty($o['final_production_approval_updated_at']) ? date('d M Y, h:i A', strtotime($o['final_production_approval_updated_at'])) : '',
                'set' => trim((string) ($o['final_production_approval_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'final_production_size' => [
                'status' => trim((string) ($o['final_production_size_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['final_production_size_status_id'] ?? 0),
                'by' => trim((string) ($o['final_production_size_updated_by_name'] ?? '')) ?: trim((string) ($o['final_production_size_updated_by_username'] ?? '')),
                'at' => !empty($o['final_production_size_updated_at']) ? date('d M Y, h:i A', strtotime($o['final_production_size_updated_at'])) : '',
                'set' => trim((string) ($o['final_production_size_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => !empty($o['final_production_size_date']) ? date('Y-m-d', strtotime($o['final_production_size_date'])) : '',
                'status_date_disp' => !empty($o['final_production_size_date']) ? date('d M Y', strtotime($o['final_production_size_date'])) : '',
                'complete_date' => !empty($o['final_production_size_complete_date']) ? date('Y-m-d', strtotime($o['final_production_size_complete_date'])) : '',
                'complete_date_disp' => !empty($o['final_production_size_complete_date']) ? date('d M Y', strtotime($o['final_production_size_complete_date'])) : '',
            ],
            'production_report_print' => [
                'status' => trim((string) ($o['production_report_print_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['production_report_print_status_id'] ?? 0),
                'by' => trim((string) ($o['production_report_print_updated_by_name'] ?? '')) ?: trim((string) ($o['production_report_print_updated_by_username'] ?? '')),
                'at' => !empty($o['production_report_print_updated_at']) ? date('d M Y, h:i A', strtotime($o['production_report_print_updated_at'])) : '',
                'set' => trim((string) ($o['production_report_print_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => !empty($o['production_report_print_date']) ? date('Y-m-d', strtotime($o['production_report_print_date'])) : '',
                'status_date_disp' => !empty($o['production_report_print_date']) ? date('d M Y', strtotime($o['production_report_print_date'])) : '',
                'complete_date' => !empty($o['production_report_print_complete_date']) ? date('Y-m-d', strtotime($o['production_report_print_complete_date'])) : '',
                'complete_date_disp' => !empty($o['production_report_print_complete_date']) ? date('d M Y', strtotime($o['production_report_print_complete_date'])) : '',
            ],
            'production_report_cross_check' => [
                'status' => trim((string) ($o['production_report_cross_check_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['production_report_cross_check_status_id'] ?? 0),
                'by' => trim((string) ($o['production_report_cross_check_updated_by_name'] ?? '')) ?: trim((string) ($o['production_report_cross_check_updated_by_username'] ?? '')),
                'at' => !empty($o['production_report_cross_check_updated_at']) ? date('d M Y, h:i A', strtotime($o['production_report_cross_check_updated_at'])) : '',
                'set' => trim((string) ($o['production_report_cross_check_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => !empty($o['production_report_cross_check_date']) ? date('Y-m-d', strtotime($o['production_report_cross_check_date'])) : '',
                'status_date_disp' => !empty($o['production_report_cross_check_date']) ? date('d M Y', strtotime($o['production_report_cross_check_date'])) : '',
                'complete_date' => !empty($o['production_report_cross_check_complete_date']) ? date('Y-m-d', strtotime($o['production_report_cross_check_complete_date'])) : '',
                'complete_date_disp' => !empty($o['production_report_cross_check_complete_date']) ? date('d M Y', strtotime($o['production_report_cross_check_complete_date'])) : '',
            ],
            'production_planning_report' => [
                'status' => trim((string) ($o['production_planning_report_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['production_planning_report_status_id'] ?? 0),
                'by' => trim((string) ($o['production_planning_report_updated_by_name'] ?? '')) ?: trim((string) ($o['production_planning_report_updated_by_username'] ?? '')),
                'at' => !empty($o['production_planning_report_updated_at']) ? date('d M Y, h:i A', strtotime($o['production_planning_report_updated_at'])) : '',
                'set' => trim((string) ($o['production_planning_report_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'plited_integrated_order' => [
                'status' => trim((string) ($o['plited_integrated_order_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['plited_integrated_order_status_id'] ?? 0),
                'by' => trim((string) ($o['plited_integrated_order_updated_by_name'] ?? '')) ?: trim((string) ($o['plited_integrated_order_updated_by_username'] ?? '')),
                'at' => !empty($o['plited_integrated_order_updated_at']) ? date('d M Y, h:i A', strtotime($o['plited_integrated_order_updated_at'])) : '',
                'set' => trim((string) ($o['plited_integrated_order_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'material_coating' => [
                'status' => trim((string) ($o['material_coating_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['material_coating_status_id'] ?? 0),
                'by' => trim((string) ($o['material_coating_updated_by_name'] ?? '')) ?: trim((string) ($o['material_coating_updated_by_username'] ?? '')),
                'at' => !empty($o['material_coating_updated_at']) ? date('d M Y, h:i A', strtotime($o['material_coating_updated_at'])) : '',
                'set' => trim((string) ($o['material_coating_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'hardware_status' => [
                'status' => trim((string) ($o['hardware_status_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['hardware_status_status_id'] ?? 0),
                'by' => trim((string) ($o['hardware_status_updated_by_name'] ?? '')) ?: trim((string) ($o['hardware_status_updated_by_username'] ?? '')),
                'at' => !empty($o['hardware_status_updated_at']) ? date('d M Y, h:i A', strtotime($o['hardware_status_updated_at'])) : '',
                'set' => trim((string) ($o['hardware_status_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'glass_order_intimation' => [
                'status' => trim((string) ($o['glass_order_intimation_status_name'] ?? '')) ?: 'Not set',
                'status_name' => trim((string) ($o['glass_order_intimation_status_name'] ?? '')),
                'status_id' => (int) ($o['glass_order_intimation_status_id'] ?? 0),
                'by' => trim((string) ($o['glass_order_intimation_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_order_intimation_updated_by_username'] ?? '')),
                'at' => !empty($o['glass_order_intimation_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_order_intimation_updated_at'])) : '',
                'set' => trim((string) ($o['glass_order_intimation_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'glass_type_plant_site' => (static function () use ($o) {
                $plant = isset($o['glass_type_plant_qty']) && $o['glass_type_plant_qty'] !== null && $o['glass_type_plant_qty'] !== ''
                    ? (int) $o['glass_type_plant_qty'] : null;
                $site = isset($o['glass_type_site_qty']) && $o['glass_type_site_qty'] !== null && $o['glass_type_site_qty'] !== ''
                    ? (int) $o['glass_type_site_qty'] : null;
                $plantExp = !empty($o['glass_type_plant_exp_date']) ? (string) $o['glass_type_plant_exp_date'] : '';
                $siteExp = !empty($o['glass_type_site_exp_date']) ? (string) $o['glass_type_site_exp_date'] : '';
                $hasPlantSite = ($plant !== null || $site !== null);
                return [
                    'status' => $hasPlantSite ? 'Entered' : 'Not set',
                    'status_id' => (int) ($o['glass_type_plant_site_status_id'] ?? 0),
                    'by' => trim((string) ($o['glass_type_plant_site_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_type_plant_site_updated_by_username'] ?? '')),
                    'at' => !empty($o['glass_type_plant_site_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_type_plant_site_updated_at'])) : '',
                    'set' => $hasPlantSite,
                    'measured_qty' => null,
                    'status_date' => $plantExp !== '' ? date('Y-m-d', strtotime($plantExp)) : '',
                    'status_date_disp' => $plantExp !== '' ? date('d M Y', strtotime($plantExp)) : '',
                    'complete_date' => $siteExp !== '' ? date('Y-m-d', strtotime($siteExp)) : '',
                    'complete_date_disp' => $siteExp !== '' ? date('d M Y', strtotime($siteExp)) : '',
                    'plant_qty' => $plant,
                    'site_qty' => $site,
                ];
            })(),
            'glass_order' => (static function ($o) {
                $st = trim((string) ($o['glass_order_status_name'] ?? ''));
                $orderedPlantGo = (int) ($o['glass_type_plant_qty'] ?? 0);
                $orderedSiteGo = (int) ($o['glass_type_site_qty'] ?? 0);
                $goNameRow = [
                    'plant_status_name' => trim((string) ($o['glass_order_plant_status_name'] ?? '')),
                    'site_status_name' => trim((string) ($o['glass_order_site_status_name'] ?? '')),
                    'status_name' => $st,
                    'plant_status_id_raw' => (int) ($o['glass_order_plant_status_id_raw'] ?? 0),
                    'site_status_id_raw' => (int) ($o['glass_order_site_status_id_raw'] ?? 0),
                ];
                $pSt = glassOrderSideNeeded($orderedPlantGo, $orderedSiteGo, 'plant')
                    ? glassOrderSideStatusName('plant', $goNameRow, $orderedPlantGo, $orderedSiteGo)
                    : '';
                $sSt = glassOrderSideNeeded($orderedPlantGo, $orderedSiteGo, 'site')
                    ? glassOrderSideStatusName('site', $goNameRow, $orderedPlantGo, $orderedSiteGo)
                    : '';
                $set = $st !== '' || $pSt !== '' || $sSt !== '';
                $statusShow = glassOrderLetterStatus($pSt, $sSt, '');
                return [
                    'status' => $set ? $statusShow : 'Not set',
                    'status_name' => $st,
                    'status_id' => (int) ($o['glass_order_status_id'] ?? 0),
                    'plant_status_id_raw' => ((int) ($o['glass_order_plant_status_id_raw'] ?? 0) > 0)
                        ? (int) $o['glass_order_plant_status_id_raw']
                        : (((int) ($o['glass_order_site_status_id_raw'] ?? 0) > 0) ? 0 : (int) ($o['glass_order_status_id'] ?? 0)),
                    'site_status_id_raw' => (int) ($o['glass_order_site_status_id_raw'] ?? 0),
                    'plant_status_name' => $pSt,
                    'site_status_name' => $sSt,
                    'by' => trim((string) ($o['glass_order_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_order_updated_by_username'] ?? '')),
                    'at' => !empty($o['glass_order_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_order_updated_at'])) : '',
                    'set' => $set,
                    'measured_qty' => null,
                    'status_date' => !empty($o['glass_order_date']) ? date('Y-m-d', strtotime($o['glass_order_date'])) : '',
                    'status_date_disp' => !empty($o['glass_order_date']) ? date('d M Y', strtotime($o['glass_order_date'])) : '',
                    'vendor_id' => (int) ($o['glass_order_vendor_id'] ?? 0),
                    'vendor_name' => trim((string) ($o['glass_order_vendor_name'] ?? '')),
                    'estimation_no' => trim((string) ($o['glass_order_estimation_no'] ?? '')),
                    'plant_qty' => isset($o['glass_order_plant_qty']) && $o['glass_order_plant_qty'] !== null && $o['glass_order_plant_qty'] !== '' ? (int) $o['glass_order_plant_qty'] : null,
                    'site_qty' => isset($o['glass_order_site_qty']) && $o['glass_order_site_qty'] !== null && $o['glass_order_site_qty'] !== '' ? (int) $o['glass_order_site_qty'] : null,
                    'site_order_date' => !empty($o['glass_order_site_date']) ? date('Y-m-d', strtotime($o['glass_order_site_date'])) : '',
                    'site_order_date_disp' => !empty($o['glass_order_site_date']) ? date('d M Y', strtotime($o['glass_order_site_date'])) : '',
                    'site_vendor_id' => (int) ($o['glass_order_site_vendor_id'] ?? 0),
                    'site_vendor_name' => trim((string) ($o['glass_order_site_vendor_name'] ?? '')),
                    'site_estimation_no' => trim((string) ($o['glass_order_site_estimation_no'] ?? '')),
                ];
            })($o),
            'glass_received' => (static function () use ($o, $isGautamUser, $isAdminRole) {
                $st = trim((string) ($o['glass_received_status_name'] ?? ''));
                $plant = isset($o['glass_received_plant_qty']) && $o['glass_received_plant_qty'] !== null && $o['glass_received_plant_qty'] !== ''
                    ? (int) $o['glass_received_plant_qty'] : null;
                $site = isset($o['glass_received_site_qty']) && $o['glass_received_site_qty'] !== null && $o['glass_received_site_qty'] !== ''
                    ? (int) $o['glass_received_site_qty'] : null;
                $qty = isset($o['glass_received_qty']) && $o['glass_received_qty'] !== null && $o['glass_received_qty'] !== ''
                    ? (int) $o['glass_received_qty'] : null;
                $plantStatusId = (int) ($o['glass_received_plant_status_id'] ?? 0) ?: (int) ($o['glass_received_status_id'] ?? 0);
                $siteStatusId = (int) ($o['glass_received_site_status_id'] ?? 0) ?: (int) ($o['glass_received_status_id'] ?? 0);
                $plantStatusName = trim((string) ($o['glass_received_plant_status_name'] ?? ''));
                $siteStatusName = trim((string) ($o['glass_received_site_status_name'] ?? ''));
                $orderedPlantShow = isset($o['glass_type_plant_qty']) && $o['glass_type_plant_qty'] !== null && $o['glass_type_plant_qty'] !== ''
                    ? (int) $o['glass_type_plant_qty'] : 0;
                $orderedSiteShow = isset($o['glass_type_site_qty']) && $o['glass_type_site_qty'] !== null && $o['glass_type_site_qty'] !== ''
                    ? (int) $o['glass_type_site_qty'] : 0;
                $statusShow = $st !== ''
                    ? glassReceivedDisplayStatus($st, $plantStatusName, $siteStatusName, $plant, $site, $qty, $isGautamUser && !$isAdminRole, $orderedPlantShow, $orderedSiteShow)
                    : 'Not set';
                return [
                    'status' => $statusShow,
                    'status_name' => $st,
                    'status_id' => (int) ($o['glass_received_status_id'] ?? 0),
                    'plant_status_id' => $plantStatusId,
                    'site_status_id' => $siteStatusId,
                    'plant_status_id_raw' => (int) ($o['glass_received_plant_status_id_raw'] ?? 0),
                    'site_status_id_raw' => (int) ($o['glass_received_site_status_id_raw'] ?? 0),
                    'plant_status_name' => $plantStatusName,
                    'site_status_name' => $siteStatusName,
                    'by' => trim((string) ($o['glass_received_updated_by_name'] ?? '')) ?: trim((string) ($o['glass_received_updated_by_username'] ?? '')),
                    'at' => !empty($o['glass_received_updated_at']) ? date('d M Y, h:i A', strtotime($o['glass_received_updated_at'])) : '',
                    'set' => $st !== '',
                    'measured_qty' => $qty,
                    'plant_qty' => $plant,
                    'site_qty' => $site,
                    'status_date' => '',
                ];
            })(),
            'fabrication' => [
                'status' => trim((string) ($o['fabrication_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['fabrication_status_id'] ?? 0),
                'by' => trim((string) ($o['fabrication_updated_by_name'] ?? '')) ?: trim((string) ($o['fabrication_updated_by_username'] ?? '')),
                'at' => !empty($o['fabrication_updated_at']) ? date('d M Y, h:i A', strtotime($o['fabrication_updated_at'])) : '',
                'set' => trim((string) ($o['fabrication_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'expected_completion' => [
                'status' => !empty($o['expected_completion_date'])
                    ? date('d M Y', strtotime($o['expected_completion_date']))
                    : 'Not set',
                'status_id' => (int) ($o['expected_completion_status_id'] ?? 0),
                'by' => trim((string) ($o['expected_completion_updated_by_name'] ?? '')) ?: trim((string) ($o['expected_completion_updated_by_username'] ?? '')),
                'at' => !empty($o['expected_completion_updated_at']) ? date('d M Y, h:i A', strtotime($o['expected_completion_updated_at'])) : '',
                'set' => !empty($o['expected_completion_date']),
                'measured_qty' => null,
                'status_date' => !empty($o['expected_completion_date']) ? date('Y-m-d', strtotime($o['expected_completion_date'])) : '',
                'status_date_disp' => !empty($o['expected_completion_date']) ? date('d M Y', strtotime($o['expected_completion_date'])) : '',
            ],
            'quality_check' => [
                'status' => trim((string) ($o['quality_check_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['quality_check_status_id'] ?? 0),
                'by' => trim((string) ($o['quality_check_updated_by_name'] ?? '')) ?: trim((string) ($o['quality_check_updated_by_username'] ?? '')),
                'at' => !empty($o['quality_check_updated_at']) ? date('d M Y, h:i A', strtotime($o['quality_check_updated_at'])) : '',
                'set' => trim((string) ($o['quality_check_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'packing' => [
                'status' => trim((string) ($o['packing_status_name'] ?? '')) ?: 'Not set',
                'status_id' => (int) ($o['packing_status_id'] ?? 0),
                'by' => trim((string) ($o['packing_updated_by_name'] ?? '')) ?: trim((string) ($o['packing_updated_by_username'] ?? '')),
                'at' => !empty($o['packing_updated_at']) ? date('d M Y, h:i A', strtotime($o['packing_updated_at'])) : '',
                'set' => trim((string) ($o['packing_status_name'] ?? '')) !== '',
                'measured_qty' => null,
                'status_date' => '',
            ],
            'dispatch' => (static function () use ($o) {
                $planDt = !empty($o['planning_dispatch_date']) ? $o['planning_dispatch_date'] : null;
                $st = trim((string) ($o['dispatch_status_name'] ?? ''));
                $set = $st !== '' && !empty($planDt);
                return [
                    'status' => $set
                        ? ($st . ' · ' . date('d M Y', strtotime($planDt)))
                        : 'Not set',
                    'status_name' => $st,
                    'status_id' => (int) ($o['dispatch_status_id'] ?? 0),
                    'by' => trim((string) ($o['dispatch_updated_by_name'] ?? '')) ?: trim((string) ($o['dispatch_updated_by_username'] ?? '')),
                    'at' => !empty($o['dispatch_updated_at']) ? date('d M Y, h:i A', strtotime($o['dispatch_updated_at'])) : '',
                    'set' => $set,
                    'measured_qty' => null,
                    'status_date' => $planDt ? date('Y-m-d', strtotime($planDt)) : '',
                    'status_date_disp' => $planDt ? date('d M Y', strtotime($planDt)) : '',
                ];
            })(),
            'installation' => (static function () use ($o) {
                $comp = isset($o['installation_completed_qty']) && $o['installation_completed_qty'] !== null && $o['installation_completed_qty'] !== ''
                    ? (int) $o['installation_completed_qty']
                    : null;
                $frame = trim((string) ($o['installation_frame_lifting'] ?? ''));
                $glass = trim((string) ($o['installation_glass_lifting'] ?? ''));
                $pendSide = trim((string) ($o['installation_pending_side'] ?? ''));
                $win = (int) ($o['total_window_qty'] ?? 0);
                $pend = $comp !== null ? max(0, $win - $comp) : null;
                $set = $frame !== '' && $glass !== '' && $comp !== null;
                $parts = [];
                if ($frame !== '') {
                    $parts[] = 'Frame ' . $frame;
                }
                if ($glass !== '') {
                    $parts[] = 'Glass ' . $glass;
                }
                if ($comp !== null) {
                    $parts[] = 'Completed ' . $comp;
                    $pendLabel = 'Pending ' . (int) $pend;
                    if ($pend > 0 && $pendSide === 'client') {
                        $pendLabel .= ' (Yes)';
                    } elseif ($pend > 0 && $pendSide === 'own') {
                        $pendLabel .= ' (No)';
                    }
                    $parts[] = $pendLabel;
                }
                return [
                    'status' => $set ? 'Entered' : 'Not set',
                    'status_id' => (int) ($o['installation_status_id'] ?? 0),
                    'by' => trim((string) ($o['installation_updated_by_name'] ?? '')) ?: trim((string) ($o['installation_updated_by_username'] ?? '')),
                    'at' => !empty($o['installation_updated_at']) ? date('d M Y, h:i A', strtotime($o['installation_updated_at'])) : '',
                    'set' => $set,
                    'measured_qty' => $comp,
                    'completed_qty' => $comp,
                    'pending_qty' => $pend,
                    'pending_side' => $pendSide,
                    'frame_lifting' => $frame,
                    'glass_lifting' => $glass,
                    'status_date' => '',
                    'reason' => trim((string) ($o['installation_reason'] ?? '')),
                    'updated_by_id' => (int) ($o['installation_updated_by'] ?? 0),
                ];
            })(),
        ];
        foreach ($planCellsAll as $holdType => &$holdCell) {
            if (!isset($holdCell['updated_by_id'])) {
                $holdCell['updated_by_id'] = (int) ($o[$holdType . '_updated_by'] ?? 0);
            }
            $holdCell['hold_action'] = trim((string) ($o[$holdType . '_hold_action'] ?? ''));
        }
        unset($holdCell);
        // Admin: all stages. Role-mapped staff: mapped + shared view stages.
        $isClientScopeInstall = !empty($o['installation_client_scope']);
        $isAssignedLeadOrder = $isClientScopeInstall && isAssignedLeadForProductionOrder($pdo, $o, (int) ($_SESSION['user_id'] ?? 0));
        if ($isAssignedLeadOrder) {
            $hasAnyClientScopeLeadAccess = true;
        }
        $planCells = [];
        foreach ($planCellsAll as $ptype => $pc) {
            if ($isClientScopeInstall && in_array($ptype, ['measurement_inform', 'installation'], true)) {
                continue; // Hide Informing to take Measurements and Installation for everyone
            }
            $canSeeClientScopeLeadStage = ($isClientScopeInstall && in_array($ptype, ['final_measurement', 'installation'], true) && $isAssignedLeadOrder);
            if (
                $isAdminView
                || $canSeeClientScopeLeadStage
                || (is_array($visiblePlanningTypes) && in_array($ptype, $visiblePlanningTypes, true))
            ) {
                $planCells[$ptype] = $pc;
            }
        }
        $measurementInformUnlocked = !empty($planCellsAll['measurement_inform']['set']) || $isSuperAdmin || $isClientScopeInstall;
        $fpaUnlocked = in_array(strtolower(trim((string) ($o['final_production_approval_status_name'] ?? ''))), ['go ahead', 'priority'], true) || $isSuperAdmin;
        $fpsCompleteDone = !empty($planCellsAll['final_production_size']['complete_date'])
            || strcasecmp(trim((string) ($planCellsAll['final_production_size']['status'] ?? '')), 'Complete') === 0
            || $isSuperAdmin;
        $dollyDishaDone = (!empty($planCellsAll['final_production_size']['set']) && !empty($planCellsAll['production_report_print']['set'])) || $isSuperAdmin;
        $crossCheckDone = !empty($planCellsAll['production_report_cross_check']['set']) || $isSuperAdmin;
        $pprUnlocked = !empty($planCellsAll['production_planning_report']['set']) || $isSuperAdmin;
        $dispatchUnlocked = !empty($planCellsAll['dispatch']['set']) || $isSuperAdmin;
        $qcMissingPrior = $isSuperAdmin ? null : $findQcMissingPrior($planCellsAll);
        $qcPriorsUnlocked = ($qcMissingPrior === null);
    ?>
    <?php
        $fpaRawStatus = strtolower(trim((string) ($o['final_production_approval_status_name'] ?? '')));
        $isPriorityProject = ($fpaRawStatus === 'priority');
        $isHoldProject = ($fpaRawStatus === 'hold');
        $fpaHoldLock = $isHoldProject && !$isAdminRole;
        $fpaHoldMsg = 'Final Production Approval is on Hold. You cannot update entries.';
        $isGoAheadProject = ($fpaRawStatus === 'go ahead');
        $dispatchStatusName = strtolower(trim((string) ($o['dispatch_status_name'] ?? '')));
        $titleDispatchClass = '';
        $dispatchProjectClass = '';
        if ($dispatchStatusName === 'dispatch done') {
            $titleDispatchClass = ' text-dispatch-done';
            $dispatchProjectClass = ' is-dispatch-done';
        } elseif ($dispatchStatusName === 'ready for dispatch') {
            $titleDispatchClass = ' text-dispatch-ready';
            $dispatchProjectClass = ' is-dispatch-ready';
        } elseif ($dispatchStatusName === 'partial dispatch') {
            $titleDispatchClass = ' text-dispatch-partial';
            $dispatchProjectClass = ' is-dispatch-partial';
        }
        // Priority (red) wins over dispatch title color
        if ($isPriorityProject) {
            $titleDispatchClass = ' text-priority';
        }
        $plannedDispatchYmd = !empty($o['dispatch_date']) ? date('Y-m-d', strtotime((string) $o['dispatch_date'])) : '';
        $actualDispatchYmd = !empty($o['planning_dispatch_date']) ? date('Y-m-d', strtotime((string) $o['planning_dispatch_date'])) : '';
        $dispatchTiming = ($isAdminView && $plannedDispatchYmd !== '')
            ? productionDispatchTiming($plannedDispatchYmd, $actualDispatchYmd !== '' ? $actualDispatchYmd : null)
            : null;
    ?>
    <?php
        // Admin and staff: start collapsed. Header click opens / closes the grid.
        $cardExpanded = false;
        $isSubOrder = !empty($o['_is_sub']);
        $isParentGroup = !empty($o['_has_children']);
        $childCount = (int) ($o['_child_count'] ?? 0);
        // Parent keeps its own stages; subs also have their own
        $hideStages = false;
        // Same sequence as stage cards (planningColumns / grid)
        $headChecklist = [
            'raw_material' => 'Raw Material',
            'hardware' => 'Hardware',
            'measurement_inform' => 'Measurements',
            'final_measurement' => 'Final Measurement',
            'final_production_approval' => 'Final Approval',
            'final_production_size' => 'Final Prod. Size',
            'production_report_print' => 'Prod. Report Print',
            'production_report_cross_check' => 'Prod. Cross check',
            'production_planning_report' => 'Prod. Planning Report',
            'plited_integrated_order' => 'Plited & Integrated',
            'material_coating' => 'Material Coating',
            'hardware_status' => 'Hardware Status',
            'glass_order_intimation' => 'Glass Order Intimation Please Order',
            'glass_order_hold' => 'Glass Order Intimation Hold',
            'glass_order_na' => 'Glass Order Intimation NA',
            'glass_order_customer_scope' => 'Glass Order Intimation Customer Scope',
            'glass_type_plant_site' => 'Glass Type',
            'glass_type_plant_intimated' => 'Plant qty intimated',
            'glass_type_site_intimated' => 'Site qty intimated',
            'glass_order' => 'Glass Order Status',
            'glass_order_plant' => 'Plant Glass Ordered',
            'glass_order_site' => 'Site Glass Ordered',
            'glass_received' => 'Glass Receive',
            'glass_received_plant' => 'Plant Glass Received',
            'glass_received_site' => 'Site Glass Received',
            'fabrication' => 'Fabrication',
            'expected_completion' => 'Exp. Completion',
            'quality_check' => 'Quality Check',
            'packing' => 'Packing',
            'dispatch' => 'Dispatch',
            'installation' => 'Installation',
            'check_list_sign' => 'Check List Sign',
        ];
        // Parent checklist = all subs complete for each key
        $parentCheckSet = [];
        $parentGoLetters = [];
        $parentInstallPending = false;
        if ($isParentGroup) {
            $childIds = $childrenByParent[(int) $o['id']] ?? [];
            foreach ($headChecklist as $hcType => $_lbl) {
                $allOn = $childIds !== [];
                $goSideNeededAny = false;
                foreach ($childIds as $cidChk) {
                    $childRow = $ordersById[$cidChk] ?? null;
                    if (!$childRow) {
                        $allOn = false;
                        break;
                    }
                    if ($hcType === 'installation') {
                        $cFrame = trim((string) ($childRow['installation_frame_lifting'] ?? ''));
                        $cGlass = trim((string) ($childRow['installation_glass_lifting'] ?? ''));
                        $cComp = isset($childRow['installation_completed_qty']) && $childRow['installation_completed_qty'] !== null && $childRow['installation_completed_qty'] !== ''
                            ? (int) $childRow['installation_completed_qty']
                            : null;
                        $cWin = (int) ($childRow['total_window_qty'] ?? 0);
                        $cPend = $cComp !== null ? max(0, $cWin - $cComp) : null;
                        $cSet = $cFrame !== '' && $cGlass !== '' && $cComp !== null;
                        if ($cPend !== null && $cPend > 0) {
                            $parentInstallPending = true;
                        }
                        if (!$cSet || ($cPend !== null && $cPend > 0)) {
                            $allOn = false;
                            break;
                        }
                    } elseif ($hcType === 'check_list_sign') {
                        $cSide = trim((string) ($childRow['installation_pending_side'] ?? ''));
                        if ($cSide !== 'client') {
                            $allOn = false;
                            break;
                        }
                    } elseif ($hcType === 'glass_order_intimation') {
                        $cGoi = strtolower(trim((string) ($childRow['glass_order_intimation_status_name'] ?? '')));
                        if ($cGoi !== 'please order') {
                            $allOn = false;
                            break;
                        }
                    } elseif ($hcType === 'glass_order_hold') {
                        $cGoiH = strtolower(trim((string) ($childRow['glass_order_intimation_status_name'] ?? '')));
                        if ($cGoiH !== 'hold') {
                            $allOn = false;
                            break;
                        }
                    } elseif ($hcType === 'glass_order_na') {
                        $cGoiN = strtolower(trim((string) ($childRow['glass_order_intimation_status_name'] ?? '')));
                        if ($cGoiN !== 'na') {
                            $allOn = false;
                            break;
                        }
                    } elseif ($hcType === 'glass_order_customer_scope') {
                        $cGoiCs = strtolower(trim((string) ($childRow['glass_order_intimation_status_name'] ?? '')));
                        if ($cGoiCs !== 'customer scope') {
                            $allOn = false;
                            break;
                        }
                    } elseif ($hcType === 'glass_type_plant_site') {
                        $cPlant = $childRow['glass_type_plant_qty'] ?? null;
                        $cSite = $childRow['glass_type_site_qty'] ?? null;
                        $cGlassTypeSet = ($cPlant !== null && $cPlant !== '') || ($cSite !== null && $cSite !== '');
                        if (!$cGlassTypeSet) {
                            $allOn = false;
                            break;
                        }
                    } elseif ($hcType === 'glass_order_plant' || $hcType === 'glass_order_site') {
                        $cOrderedPlant = (int) ($childRow['glass_type_plant_qty'] ?? 0);
                        $cOrderedSite = (int) ($childRow['glass_type_site_qty'] ?? 0);
                        $cSide = $hcType === 'glass_order_site' ? 'site' : 'plant';
                        if (!glassOrderSideNeeded($cOrderedPlant, $cOrderedSite, $cSide)) {
                            continue;
                        }
                        $goSideNeededAny = true;
                        $cGo = [
                            'plant_status_name' => (string) ($childRow['glass_order_plant_status_name'] ?? ''),
                            'site_status_name' => (string) ($childRow['glass_order_site_status_name'] ?? ''),
                            'status_name' => (string) ($childRow['glass_order_status_name'] ?? ''),
                            'plant_status_id_raw' => (int) ($childRow['glass_order_plant_status_id_raw'] ?? 0),
                            'site_status_id_raw' => (int) ($childRow['glass_order_site_status_id_raw'] ?? 0),
                        ];
                        $cGoStatus = glassOrderSideStatusName($cSide, $cGo, $cOrderedPlant, $cOrderedSite);
                        if ($cGoStatus === '') {
                            $allOn = false;
                            break;
                        }
                        $cGoLetter = glassOrderStatusLetter($cGoStatus);
                        if ($cGoLetter !== '') {
                            $parentGoLetters[$hcType][$cGoLetter] = true;
                        }
                    } elseif ($hcType === 'glass_received_plant' || $hcType === 'glass_received_site') {
                        $cOrderedPlant = (int) ($childRow['glass_type_plant_qty'] ?? 0);
                        $cOrderedSite = (int) ($childRow['glass_type_site_qty'] ?? 0);
                        $cSides = glassReceivedOrderedSides($cOrderedPlant, $cOrderedSite);
                        $cSideOrdered = $hcType === 'glass_received_plant' ? !empty($cSides['plant']) && $cOrderedPlant > 0 : !empty($cSides['site']) && $cOrderedSite > 0;
                        if (!$cSideOrdered) {
                            continue;
                        }
                        $cRaw = $hcType === 'glass_received_plant'
                            ? (int) ($childRow['glass_received_plant_status_id_raw'] ?? 0)
                            : (int) ($childRow['glass_received_site_status_id_raw'] ?? 0);
                        $cOther = $hcType === 'glass_received_plant'
                            ? (int) ($childRow['glass_received_site_status_id_raw'] ?? 0)
                            : (int) ($childRow['glass_received_plant_status_id_raw'] ?? 0);
                        $cCombined = trim((string) ($childRow['glass_received_status_name'] ?? '')) !== '';
                        if (!glassReceivedSideEntered($cRaw, $cOther, $cCombined, true)) {
                            $allOn = false;
                            break;
                        }
                    } else {
                        $setName = trim((string) ($childRow[$hcType . '_status_name'] ?? ''));
                        if ($setName === '') {
                            $allOn = false;
                            break;
                        }
                    }
                }
                if (($hcType === 'glass_order_plant' || $hcType === 'glass_order_site') && !$goSideNeededAny) {
                    $allOn = false;
                }
                $parentCheckSet[$hcType] = $allOn;
            }
        }
        $selfInstallPending = false;
        $selfInstallPartial = false;
        $selfPendQty = isset($planCellsAll['installation']['pending_qty']) ? (int) $planCellsAll['installation']['pending_qty'] : 0;
        $selfCompQty = isset($planCellsAll['installation']['completed_qty']) && $planCellsAll['installation']['completed_qty'] !== null && $planCellsAll['installation']['completed_qty'] !== ''
            ? (int) $planCellsAll['installation']['completed_qty']
            : (isset($planCellsAll['installation']['measured_qty']) && $planCellsAll['installation']['measured_qty'] !== null && $planCellsAll['installation']['measured_qty'] !== ''
                ? (int) $planCellsAll['installation']['measured_qty']
                : 0);
        $selfInstallPending = !empty($planCellsAll['installation']['set']) && $selfPendQty > 0;
        $selfInstallPartial = $selfInstallPending && $selfCompQty > 0;
        $parentInstallPartial = false;
        if ($isParentGroup && $parentInstallPending) {
            $cIdsInstP = $childrenByParent[(int) $o['id']] ?? [];
            foreach ($cIdsInstP as $cidInstP) {
                $cRowInstP = $ordersById[$cidInstP] ?? null;
                if (!$cRowInstP) {
                    continue;
                }
                $cCompP = isset($cRowInstP['installation_completed_qty']) && $cRowInstP['installation_completed_qty'] !== null && $cRowInstP['installation_completed_qty'] !== ''
                    ? (int) $cRowInstP['installation_completed_qty']
                    : 0;
                $cWinP = (int) ($cRowInstP['total_window_qty'] ?? 0);
                $cPendP = max(0, $cWinP - $cCompP);
                if ($cPendP > 0 && $cCompP > 0) {
                    $parentInstallPartial = true;
                    break;
                }
            }
        }
        // Red blink + move-to-front: admin only
        $installHeadPending = $isAdminView && $selfInstallPending;
        $installHeadPartial = $installHeadPending && $selfInstallPartial;
        $installHeadPendingLabel = $installHeadPartial ? 'Installation-Partial' : 'Installation-Pending';
        $pprName = strtolower(trim((string) ($planCellsAll['production_planning_report']['status'] ?? ($planCellsAll['production_planning_report']['status_name'] ?? ''))));
        $pprTakenInProcess = in_array($pprName, ['taken in process', 'received'], true);
        $hwStVal = trim((string) ($planCellsAll['hardware_status']['status'] ?? ($planCellsAll['hardware_status']['status_name'] ?? '')));
        $hwStatusSet = ($hwStVal !== '' && strcasecmp($hwStVal, 'Not set') !== 0);
        $fmHeadState = '';
        $fmRawFull = trim((string) ($planCellsAll['final_measurement']['status'] ?? ($planCellsAll['final_measurement']['status_name'] ?? '')));
        $fmBase = strtolower(trim((string) preg_split('/[·|]/u', $fmRawFull)[0]));
        if ($fmBase === 'partial' || $fmBase === 'complete') {
            $fmHeadState = $fmBase;
        }
        $fpsHeadSet = !empty($planCellsAll['final_production_size']['set']);
        $prpHeadSet = !empty($planCellsAll['production_report_print']['set']);
        $prccHeadSet = !empty($planCellsAll['production_report_cross_check']['set']);
        $pprPlanHeadSet = !empty($planCellsAll['production_planning_report']['set']);
        $mcHeadSet = !empty($planCellsAll['material_coating']['set']);
        $fabHeadSet = !empty($planCellsAll['fabrication']['set']);
        // Hardware Status head chip stays until Fabrication = Done
        $fabDoneRaw = strtolower(trim((string) preg_split(
            '/[·|]/u',
            (string) ($planCellsAll['fabrication']['status'] ?? ($planCellsAll['fabrication']['status_name'] ?? ''))
        )[0]));
        $fabDoneHead = ($fabDoneRaw === 'done');
        // Plited & Integrated head chip: hide when status is NA
        $pioNaRaw = strtolower(trim((string) preg_split(
            '/[·|]/u',
            (string) ($planCellsAll['plited_integrated_order']['status'] ?? ($planCellsAll['plited_integrated_order']['status_name'] ?? ''))
        )[0]));
        $pioHeadNa = ($pioNaRaw === 'na');
        $qcHeadSet = !empty($planCellsAll['quality_check']['set']);
        $packHeadSet = !empty($planCellsAll['packing']['set']);
        $dispatchHeadSet = !empty($planCellsAll['dispatch']['set']);
        $goiHeadPlease = false;
        $goiHeadHold = false;
        $goiHeadNa = false;
        $goiHeadCustomerScope = false;
        $goiBase = strtolower(trim((string) ($planCellsAll['glass_order_intimation']['status_name'] ?? '')));
        if ($goiBase === '' || $goiBase === 'not set') {
            $goiRawFull = trim((string) ($planCellsAll['glass_order_intimation']['status'] ?? ''));
            $goiBase = strtolower(trim((string) preg_split('/[·|]/u', $goiRawFull)[0]));
        }
        $goiHeadPlease = ($goiBase === 'please order');
        $goiHeadHold = ($goiBase === 'hold');
        $goiHeadNa = ($goiBase === 'na');
        $goiHeadCustomerScope = ($goiBase === 'customer scope');
        $goHeadSet = !empty($planCellsAll['glass_order']['set']);
        $gtHeadSet = !empty($planCellsAll['glass_type_plant_site']['set']);
        $grHeadSet = !empty($planCellsAll['glass_received']['set']);
        $goQtyPlantHead = (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0);
        $goQtySiteHead = (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0);
        $goPlantHeadSet = glassOrderSideNeeded($goQtyPlantHead, $goQtySiteHead, 'plant')
            && glassOrderSideStatusName('plant', $planCellsAll['glass_order'] ?? [], $goQtyPlantHead, $goQtySiteHead) !== '';
        $goSiteHeadSet = glassOrderSideNeeded($goQtyPlantHead, $goQtySiteHead, 'site')
            && glassOrderSideStatusName('site', $planCellsAll['glass_order'] ?? [], $goQtyPlantHead, $goQtySiteHead) !== '';
        $grPlantRawHead = (int) ($planCellsAll['glass_received']['plant_status_id_raw'] ?? 0);
        $grSiteRawHead = (int) ($planCellsAll['glass_received']['site_status_id_raw'] ?? 0);
        $grCombinedHead = !empty($planCellsAll['glass_received']['set']);
        $grPlantHeadSet = glassReceivedSideEntered($grPlantRawHead, $grSiteRawHead, $grCombinedHead, $goQtyPlantHead > 0);
        $grSiteHeadSet = glassReceivedSideEntered($grSiteRawHead, $grPlantRawHead, $grCombinedHead, $goQtySiteHead > 0);
        // Dispatch Done / Ready for Dispatch → head shows only Dispatch + Installation + Check List Sign
        $dispFocusBase = strtolower(trim((string) ($planCellsAll['dispatch']['status_name'] ?? '')));
        if ($dispFocusBase === '') {
            $dispFocusRaw = trim((string) ($planCellsAll['dispatch']['status'] ?? ''));
            $dispFocusBase = strtolower(trim((string) preg_split('/[·|]/u', $dispFocusRaw)[0]));
        }
        $dispatchHeadFocus = in_array($dispFocusBase, ['dispatch done', 'ready for dispatch'], true);
    ?>
    <article class="prod-order-card<?= $isAdminView ? ' is-admin-view-card' : ' is-user-view-card' ?><?= $isPriorityProject ? ' is-priority' : '' ?><?= $dispatchProjectClass ?><?= $cardExpanded ? ' is-expanded' : ' is-collapsed' ?><?= $isSubOrder ? ' is-sub-order' : '' ?><?= $isParentGroup ? ' is-parent-group' : '' ?><?= (!empty($o['_install_pending_top']) && $isAdminView) ? ' is-install-pending-top' : '' ?>" data-order-id="<?= (int) $o['id'] ?>" data-window-qty="<?= (int) $o['total_window_qty'] ?>" data-gt-plant-qty="<?= (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0) ?>" data-gt-site-qty="<?= (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0) ?>" data-go-plant-status-raw="<?= (int) ($planCellsAll['glass_order']['plant_status_id_raw'] ?? 0) ?>" data-go-site-status-raw="<?= (int) ($planCellsAll['glass_order']['site_status_id_raw'] ?? 0) ?>" data-go-plant-status-name="<?= htmlspecialchars((string) ($planCellsAll['glass_order']['plant_status_name'] ?? ''), ENT_QUOTES) ?>" data-go-site-status-name="<?= htmlspecialchars((string) ($planCellsAll['glass_order']['site_status_name'] ?? ''), ENT_QUOTES) ?>" data-go-status-name="<?= htmlspecialchars((string) ($planCellsAll['glass_order']['status_name'] ?? ''), ENT_QUOTES) ?>" data-goi-set="<?= !empty($planCellsAll['glass_order_intimation']['set']) ? '1' : '0' ?>" data-gr-plant-status-raw="<?= (int) ($planCellsAll['glass_received']['plant_status_id_raw'] ?? 0) ?>" data-gr-site-status-raw="<?= (int) ($planCellsAll['glass_received']['site_status_id_raw'] ?? 0) ?>" data-gr-combined-set="<?= !empty($planCellsAll['glass_received']['set']) ? '1' : '0' ?>" data-gr-plant-status-name="<?= htmlspecialchars((string) ($planCellsAll['glass_received']['plant_status_name'] ?? ''), ENT_QUOTES) ?>" data-gr-site-status-name="<?= htmlspecialchars((string) ($planCellsAll['glass_received']['site_status_name'] ?? ''), ENT_QUOTES) ?>" data-parent-id="<?= (int) ($o['parent_order_id'] ?? 0) ?>" data-measurement-inform-set="<?= $measurementInformUnlocked ? '1' : '0' ?>" data-fpa-set="<?= $fpaUnlocked ? '1' : '0' ?>" data-fps-complete-set="<?= $fpsCompleteDone ? '1' : '0' ?>" data-dolly-disha-set="<?= $dollyDishaDone ? '1' : '0' ?>" data-cross-check-set="<?= $crossCheckDone ? '1' : '0' ?>" data-ppr-set="<?= $pprUnlocked ? '1' : '0' ?>" data-qc-priors-set="<?= $qcPriorsUnlocked ? '1' : '0' ?>" data-entered-types="<?= htmlspecialchars(implode(',', array_keys(array_filter($planCellsAll, static fn($pc) => !empty($pc['set'])))), ENT_QUOTES) ?>" data-dispatch-set="<?= $dispatchUnlocked ? '1' : '0' ?>" data-fpa-hold="<?= $isHoldProject ? '1' : '0' ?>" data-dispatch-head-focus="<?= $dispatchHeadFocus ? '1' : '0' ?>" data-planned-dispatch="<?= htmlspecialchars($plannedDispatchYmd) ?>" data-actual-dispatch="<?= htmlspecialchars($actualDispatchYmd) ?>">
        <div class="prod-order-head" role="button" tabindex="0" data-role="order-toggle" aria-expanded="<?= $cardExpanded ? 'true' : 'false' ?>" title="Expand / collapse project">
            <div class="prod-order-sr" title="Order No."><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></div>
            <div class="prod-order-head-main">
                <div class="prod-order-no">
                    <?= htmlspecialchars($o['project_no']) ?><?php if ($isPriorityProject): ?> <span class="prod-priority-badge" data-role="priority-badge">Priority</span><?php elseif ($isHoldProject): ?> <span class="prod-fpa-badge is-hold" data-role="fpa-badge">Hold</span><?php elseif ($isGoAheadProject): ?> <span class="prod-fpa-badge is-go-ahead" data-role="fpa-badge">Go ahead</span><?php endif; ?>
                </div>
                <h5 class="prod-order-title<?= $titleDispatchClass ?>" data-role="order-title"><?= htmlspecialchars($o['project_name']) ?></h5>
                <?php
                $headRemarks = $orderRemarksMap[(int) $o['id']] ?? [];
                $headLatestRm = $headRemarks ? $headRemarks[0] : null;
                $headRmTooltip = '';
                if ($headRemarks) {
                    $tipLines = [];
                    foreach ($headRemarks as $hrm) {
                        $tipLines[] = ($hrm['by'] ?: 'User') . ': ' . $hrm['remark'] . ($hrm['at'] ? ' (' . $hrm['at'] . ')' : '');
                    }
                    $headRmTooltip = implode("\n", $tipLines);
                }
                ?>
                <?php if ($isAdminView): ?>
                <div class="prod-order-head-meta">
                    <span>Order Type <strong><?= htmlspecialchars(trim((string) ($o['order_type'] ?? '')) ?: '—') ?></strong></span>
                    <span class="prod-head-meta-sep" data-role="head-remark-sep">·</span>
                    <span class="prod-head-remark" data-role="head-remark"<?= $headRemarks ? (' title="' . htmlspecialchars($headRmTooltip) . '"') : '' ?>>
                        Remark
                        <?php if ($headRemarks): ?>
                            <?php foreach ($headRemarks as $hIdx => $hrm): ?>
                                <?= $hIdx > 0 ? ' <span class="text-muted">|</span> ' : ' ' ?><strong><?= htmlspecialchars($hrm['by'] ?: 'User') ?>:</strong> <?= htmlspecialchars($hrm['remark']) ?>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <strong></strong>
                        <?php endif; ?>
                    </span>
                </div>
                <?php endif; ?>
                        </div>
            <?php
            $headUserTypes = $isAdminView
                ? []
                : array_values(array_unique(array_merge(
                    is_array($mappedPlanningTypes) ? $mappedPlanningTypes : [],
                    is_array($visiblePlanningTypes) ? $visiblePlanningTypes : []
                )));
            ?>
            <?php if ($isAdminView || !empty($headUserTypes)): ?>
            <div class="prod-head-checklist" data-role="head-checklist">
                <?php foreach ($headChecklist as $hcType => $hcLabel):
                    if (!empty($o['installation_client_scope']) && in_array($hcType, ['measurement_inform', 'installation', 'check_list_sign'], true)) {
                        continue;
                    }
                    if ($isAdminView && $hcType === 'glass_type_plant_site') {
                        continue;
                    }
                    if ($hcType === 'glass_received' || $hcType === 'glass_order') {
                        continue;
                    }
                    if (!$isAdminView) {
                        if (in_array($hcType, ['glass_order_hold', 'glass_order_na', 'glass_order_customer_scope'], true)) {
                            continue;
                        }
                        $hcOwnerType = ($hcType === 'check_list_sign') ? 'installation' : $hcType;
                        if (in_array($hcType, ['glass_received_plant', 'glass_received_site'], true)) {
                            $hcOwnerType = 'glass_received';
                        } elseif (in_array($hcType, ['glass_type_plant_intimated', 'glass_type_site_intimated'], true)) {
                            $hcOwnerType = 'glass_type_plant_site';
                        } elseif (in_array($hcType, ['glass_order_plant', 'glass_order_site'], true)) {
                            $hcOwnerType = 'glass_order';
                        }
                        if (!in_array($hcOwnerType, $headUserTypes, true)) {
                            continue;
                        }
                    }
                    $hcPendingBlink = ($hcType === 'installation' && $installHeadPending);
                    $hcSideOrdered = true;
                    $hcSet = !empty($planCellsAll[$hcType]['set']);
                        if ($hcType === 'installation' && $hcPendingBlink) {
                            $hcSet = false;
                            $hcLabel = $installHeadPendingLabel;
                            $hcTitle = $installHeadPendingLabel;
                        } elseif ($hcType === 'check_list_sign') {
                            $clsSide = trim((string) ($planCellsAll['installation']['pending_side'] ?? ''));
                            // Yes → green head chip (same as before)
                            $hcSet = ($clsSide === 'client');
                            if ($hcSet) {
                                $hcLabel = 'Check List Sign - Yes';
                            } elseif ($clsSide === 'own') {
                                $hcLabel = 'Check List Sign - No';
                            }
                            $hcTitle = 'Check List Sign — ' . ($hcSet ? 'Yes (Checked)' : ($clsSide === 'own' ? 'No' : 'Not set'));
                        } elseif ($hcType === 'final_production_size') {
                            $fpsRaw = trim((string) ($planCellsAll['final_production_size']['status'] ?? ($planCellsAll['final_production_size']['status_name'] ?? '')));
                            $fpsBase = trim((string) preg_split('/[·|]/u', $fpsRaw)[0]);
                            if ($hcSet && $fpsBase !== '' && strcasecmp($fpsBase, 'Not set') !== 0) {
                                $hcLabel = 'Final Prod. Size - ' . $fpsBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'production_report_print') {
                            $prpRaw = trim((string) ($planCellsAll['production_report_print']['status'] ?? ($planCellsAll['production_report_print']['status_name'] ?? '')));
                            $prpBase = trim((string) preg_split('/[·|]/u', $prpRaw)[0]);
                            if ($hcSet && $prpBase !== '' && strcasecmp($prpBase, 'Not set') !== 0) {
                                $hcLabel = 'Prod. Report Print - ' . $prpBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'production_report_cross_check') {
                            $prccRaw = trim((string) ($planCellsAll['production_report_cross_check']['status'] ?? ($planCellsAll['production_report_cross_check']['status_name'] ?? '')));
                            $prccBase = trim((string) preg_split('/[·|]/u', $prccRaw)[0]);
                            if ($hcSet && $prccBase !== '' && strcasecmp($prccBase, 'Not set') !== 0) {
                                $hcLabel = 'Prod. Cross check - ' . $prccBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'production_planning_report') {
                            $pprRaw = trim((string) ($planCellsAll['production_planning_report']['status'] ?? ($planCellsAll['production_planning_report']['status_name'] ?? '')));
                            $pprBase = trim((string) preg_split('/[·|]/u', $pprRaw)[0]);
                            if ($hcSet && $pprBase !== '' && strcasecmp($pprBase, 'Not set') !== 0) {
                                $hcLabel = 'Prod. Planning Report - ' . $pprBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'plited_integrated_order') {
                            $pioRaw = trim((string) ($planCellsAll['plited_integrated_order']['status'] ?? ($planCellsAll['plited_integrated_order']['status_name'] ?? '')));
                            $pioBase = trim((string) preg_split('/[·|]/u', $pioRaw)[0]);
                            if ($hcSet && $pioBase !== '' && strcasecmp($pioBase, 'Not set') !== 0) {
                                $hcLabel = 'Plited & Integrated - ' . $pioBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'material_coating') {
                            $mcRaw = trim((string) ($planCellsAll['material_coating']['status'] ?? ($planCellsAll['material_coating']['status_name'] ?? '')));
                            $mcBase = trim((string) preg_split('/[·|]/u', $mcRaw)[0]);
                            if ($hcSet && $mcBase !== '' && strcasecmp($mcBase, 'Not set') !== 0) {
                                $hcLabel = 'Material Coating - ' . $mcBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'hardware_status') {
                            $hwRaw = trim((string) ($planCellsAll['hardware_status']['status'] ?? ($planCellsAll['hardware_status']['status_name'] ?? '')));
                            $hwBase = trim((string) preg_split('/[·|]/u', $hwRaw)[0]);
                            if ($hcSet && $hwBase !== '' && strcasecmp($hwBase, 'Not set') !== 0) {
                                $hcLabel = 'Hardware Status - ' . $hwBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'fabrication') {
                            $fabRaw = trim((string) ($planCellsAll['fabrication']['status'] ?? ($planCellsAll['fabrication']['status_name'] ?? '')));
                            $fabBase = trim((string) preg_split('/[·|]/u', $fabRaw)[0]);
                            if ($hcSet && $fabBase !== '' && strcasecmp($fabBase, 'Not set') !== 0) {
                                $hcLabel = 'Fabrication - ' . $fabBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'quality_check') {
                            $qcRaw = trim((string) ($planCellsAll['quality_check']['status'] ?? ($planCellsAll['quality_check']['status_name'] ?? '')));
                            $qcBase = trim((string) preg_split('/[·|]/u', $qcRaw)[0]);
                            if ($hcSet && $qcBase !== '' && strcasecmp($qcBase, 'Not set') !== 0) {
                                $hcLabel = 'Quality Check - ' . $qcBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'packing') {
                            $packRaw = trim((string) ($planCellsAll['packing']['status'] ?? ($planCellsAll['packing']['status_name'] ?? '')));
                            $packBase = trim((string) preg_split('/[·|]/u', $packRaw)[0]);
                            if ($hcSet && $packBase !== '' && strcasecmp($packBase, 'Not set') !== 0) {
                                $hcLabel = 'Packing - ' . $packBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'dispatch') {
                            $dispRaw = trim((string) ($planCellsAll['dispatch']['status'] ?? ($planCellsAll['dispatch']['status_name'] ?? '')));
                            $dispBase = trim((string) preg_split('/[·|]/u', $dispRaw)[0]);
                            if ($hcSet && $dispBase !== '' && strcasecmp($dispBase, 'Not set') !== 0) {
                                $hcLabel = $dispBase;
                            }
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'glass_order_intimation') {
                            $hcSet = $goiHeadPlease;
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'glass_order_hold') {
                            $hcSet = $goiHeadHold;
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'glass_order_na') {
                            $hcSet = $goiHeadNa;
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'glass_order_customer_scope') {
                            $hcSet = $goiHeadCustomerScope;
                            $hcTitle = $hcLabel;
                        }
                        if (!$isAdminView && $hcType === 'glass_order_intimation') {
                            $goiUserRaw = trim((string) ($planCellsAll['glass_order_intimation']['status_name'] ?? ''));
                            if ($goiUserRaw === '' || strcasecmp($goiUserRaw, 'Not set') === 0) {
                                $goiUserRaw = trim((string) ($planCellsAll['glass_order_intimation']['status'] ?? ''));
                            }
                            $goiUserBase = trim((string) preg_split('/[·|]/u', $goiUserRaw)[0]);
                            $hcSet = ($goiUserBase !== '' && strcasecmp($goiUserBase, 'Not set') !== 0);
                            $hcLabel = $hcSet ? ('Glass Order Intimation - ' . $goiUserBase) : 'Glass Order Intimation';
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'glass_order_plant' || $hcType === 'glass_order_site') {
                            $goSide = $hcType === 'glass_order_site' ? 'site' : 'plant';
                            $goOrderedPlant = (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0);
                            $goOrderedSite = (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0);
                            $goSideStatus = glassOrderSideStatusName(
                                $goSide,
                                $planCellsAll['glass_order'] ?? [],
                                $goOrderedPlant,
                                $goOrderedSite
                            );
                            $hcSet = glassOrderSideNeeded($goOrderedPlant, $goOrderedSite, $goSide) && $goSideStatus !== '';
                            $hcLabel = glassOrderSideHeadLabel($goSide, $goSideStatus, $hcSet);
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'glass_type_plant_site') {
                            $hcSet = !empty($planCellsAll['glass_type_plant_site']['set']);
                            $hcLabel = $hcSet ? 'Glass Type - Entered' : 'Glass Type';
                            $hcTitle = 'Glass Type / Ordered Qty / Exp. Delivery' . ($hcSet ? ' — Entered' : ' — Not entered');
                        } elseif ($hcType === 'glass_type_plant_intimated') {
                            $hcSet = ((int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0)) > 0;
                            $hcLabel = 'Plant qty intimated';
                            $hcTitle = 'Plant qty intimated (' . (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0) . ')';
                        } elseif ($hcType === 'glass_type_site_intimated') {
                            $hcSet = ((int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0)) > 0;
                            $hcLabel = 'Site qty intimated';
                            $hcTitle = 'Site qty intimated (' . (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0) . ')';
                        } elseif ($hcType === 'glass_received_plant' || $hcType === 'glass_received_site') {
                            $grSide = $hcType === 'glass_received_site' ? 'site' : 'plant';
                            $grOrderedPlant = (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0);
                            $grOrderedSite = (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0);
                            $grSides = glassReceivedOrderedSides($grOrderedPlant, $grOrderedSite);
                            $grSideOrdered = $grSide === 'plant'
                                ? (!empty($grSides['plant']) && $grOrderedPlant > 0)
                                : (!empty($grSides['site']) && $grOrderedSite > 0);
                            $grRawId = $grSide === 'plant'
                                ? (int) ($planCellsAll['glass_received']['plant_status_id_raw'] ?? 0)
                                : (int) ($planCellsAll['glass_received']['site_status_id_raw'] ?? 0);
                            $grOtherId = $grSide === 'plant'
                                ? (int) ($planCellsAll['glass_received']['site_status_id_raw'] ?? 0)
                                : (int) ($planCellsAll['glass_received']['plant_status_id_raw'] ?? 0);
                            $grCombinedSet = !empty($planCellsAll['glass_received']['set']);
                            $hcSet = glassReceivedSideEntered($grRawId, $grOtherId, $grCombinedSet, $grSideOrdered);
                            $grSideStatus = $grSide === 'plant'
                                ? trim((string) ($planCellsAll['glass_received']['plant_status_name'] ?? ''))
                                : trim((string) ($planCellsAll['glass_received']['site_status_name'] ?? ''));
                            if ($grSideStatus === '') {
                                $grSideStatus = trim((string) ($planCellsAll['glass_received']['status_name'] ?? ''));
                            }
                            $hcLabel = glassReceivedSideHeadLabel($grSide, $grSideStatus, $hcSet);
                            $hcTitle = $hcLabel;
                        } elseif ($hcType === 'expected_completion') {
                            $expDt = trim((string) ($planCellsAll['expected_completion']['status_date_disp'] ?? ($planCellsAll['expected_completion']['status'] ?? '')));
                            if ($expDt !== '' && strcasecmp($expDt, 'Not set') !== 0) {
                                $hcTitle = $expDt;
                            } else {
                                $hcTitle = '';
                            }
                        } elseif ($hcType === 'final_measurement') {
                            $hcSet = ($fmHeadState !== '');
                            if ($fmHeadState === 'partial') {
                                $hcLabel = 'Final Measurement - Partial';
                            } elseif ($fmHeadState === 'complete') {
                                $hcLabel = 'Final Measurement - Complete';
                            }
                            $hcTitle = $hcLabel;
                        } else {
                            $hcTitle = ($planningColumns[$hcType] ?? $hcLabel) . ($hcSet ? ' — Entered' : ' — Not entered');
                        }
                    if ($isParentGroup && $hcType === 'glass_order_intimation') {
                        $hcSet = $goiHeadPlease;
                        $hcTitle = $hcLabel;
                    }
                    if ($isParentGroup && $hcType === 'glass_order_hold') {
                        $hcSet = $goiHeadHold;
                        $hcTitle = $hcLabel;
                    }
                    if ($isParentGroup && $hcType === 'glass_order_na') {
                        $hcSet = $goiHeadNa;
                        $hcTitle = $hcLabel;
                    }
                    if ($isParentGroup && $hcType === 'glass_order_customer_scope') {
                        $hcSet = $goiHeadCustomerScope;
                        $hcTitle = $hcLabel;
                    }
                    if ($hcType === 'final_measurement') {
                        $hcSet = ($fmHeadState !== '');
                        if ($fmHeadState === 'partial') {
                            $hcLabel = 'Final Measurement - Partial';
                        } elseif ($fmHeadState === 'complete') {
                            $hcLabel = 'Final Measurement - Complete';
                        } else {
                            $hcLabel = 'Final Measurement';
                        }
                        $hcTitle = $hcLabel;
                    }
                    if ($isParentGroup && $hcType === 'hardware_status') {
                        $hwRawP = trim((string) ($planCellsAll['hardware_status']['status'] ?? ($planCellsAll['hardware_status']['status_name'] ?? '')));
                        $hwBaseP = trim((string) preg_split('/[·|]/u', $hwRawP)[0]);
                        if ($hwBaseP !== '' && strcasecmp($hwBaseP, 'Not set') !== 0) {
                            $hcSet = true;
                            $hcLabel = 'Hardware Status - ' . $hwBaseP;
                            $hcTitle = $hcLabel;
                        }
                    }
                    if ($hcType === 'glass_received_plant' || $hcType === 'glass_received_site') {
                        $grSide = $hcType === 'glass_received_site' ? 'site' : 'plant';
                        $grOrderedPlant = (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0);
                        $grOrderedSite = (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0);
                        $grSides = glassReceivedOrderedSides($grOrderedPlant, $grOrderedSite);
                        $hcSideOrdered = $grSide === 'plant'
                            ? (!empty($grSides['plant']) && $grOrderedPlant > 0)
                            : (!empty($grSides['site']) && $grOrderedSite > 0);
                        $grRawId = $grSide === 'plant'
                            ? (int) ($planCellsAll['glass_received']['plant_status_id_raw'] ?? 0)
                            : (int) ($planCellsAll['glass_received']['site_status_id_raw'] ?? 0);
                        $grOtherId = $grSide === 'plant'
                            ? (int) ($planCellsAll['glass_received']['site_status_id_raw'] ?? 0)
                            : (int) ($planCellsAll['glass_received']['plant_status_id_raw'] ?? 0);
                        $grCombinedSet = !empty($planCellsAll['glass_received']['set']);
                        $hcSet = glassReceivedSideEntered($grRawId, $grOtherId, $grCombinedSet, $hcSideOrdered);
                        $grSideStatus = $grSide === 'plant'
                            ? trim((string) ($planCellsAll['glass_received']['plant_status_name'] ?? ''))
                            : trim((string) ($planCellsAll['glass_received']['site_status_name'] ?? ''));
                        if ($grSideStatus === '') {
                            $grSideStatus = trim((string) ($planCellsAll['glass_received']['status_name'] ?? ''));
                        }
                        $hcLabel = glassReceivedSideHeadLabel($grSide, $grSideStatus, $hcSet);
                        $hcTitle = $hcLabel;
                    }
                    $hcClass = $hcPendingBlink ? 'is-pending-blink' : ($hcSet ? 'is-on' : 'is-off');
                    if ($hcType === 'check_list_sign' && $hcSet) {
                        $hcClass .= ' is-checklist-yes';
                    }
                    $hcHideStyle = (
                        ($hcType === 'glass_type_plant_intimated' && (!$hcSet || $dispatchHeadFocus || $grPlantHeadSet || $goPlantHeadSet))
                        || ($hcType === 'glass_type_site_intimated' && (!$hcSet || $dispatchHeadFocus || $grSiteHeadSet || $goSiteHeadSet))
                        || (in_array($hcType, ['glass_order_plant', 'glass_order_site'], true))
                        || (in_array($hcType, ['glass_received_plant', 'glass_received_site'], true) && (!$hcSet || $dispatchHeadFocus))
                        || (!$isAdminView && $hcType === 'glass_type_plant_site' && (((int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0)) > 0 || ((int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0)) > 0))
                        || ($isAdminView && (
                            ($dispatchHeadFocus && !in_array($hcType, ['dispatch', 'installation', 'check_list_sign'], true))
                            || ($hcType === 'raw_material' && $pprTakenInProcess)
                            || ($hcType === 'hardware' && $hwStatusSet)
                            || ($hcType === 'measurement_inform' && ($fmHeadState !== '' || $isClientScopeInstall))
                            || ($hcType === 'final_measurement' && ($fmHeadState === '' || $fpsHeadSet))
                            || ($hcType === 'final_production_size' && $prpHeadSet)
                            || ($hcType === 'production_report_print' && (!$hcSet || $prccHeadSet))
                            || ($hcType === 'production_report_cross_check' && (!$hcSet || $pprPlanHeadSet))
                            || ($hcType === 'production_planning_report' && (!$hcSet || $mcHeadSet))
                            || ($hcType === 'material_coating' && (!$hcSet || $fabHeadSet))
                            || ($hcType === 'hardware_status' && (!$hcSet || $fabDoneHead))
                            || ($hcType === 'plited_integrated_order' && $pioHeadNa)
                            || ($hcType === 'fabrication' && (!$hcSet || $qcHeadSet))
                            || ($hcType === 'quality_check' && (!$hcSet || $packHeadSet))
                            || ($hcType === 'packing' && (!$hcSet || $dispatchHeadSet))
                            || ($hcType === 'dispatch' && !$hcSet)
                            || ($hcType === 'glass_order_intimation' && (!$goiHeadPlease || $goHeadSet || $gtHeadSet))
                            || ($hcType === 'glass_order_hold' && (!$goiHeadHold || $goHeadSet || $gtHeadSet))
                            || ($hcType === 'glass_order_na' && (!$goiHeadNa || $goHeadSet || $gtHeadSet))
                            || ($hcType === 'glass_order_customer_scope' && (!$goiHeadCustomerScope || $goHeadSet || $gtHeadSet))
                            || ($hcType === 'glass_order_plant' && (!$hcSet || $grPlantHeadSet))
                            || ($hcType === 'glass_order_site' && (!$hcSet || $grSiteHeadSet))
                            || ($hcType === 'final_production_approval' && ($isPriorityProject || $isHoldProject || $isGoAheadProject))
                        ))
                    ) ? ' style="display:none;"' : '';
                ?>
                <label class="prod-head-check <?= $hcClass ?>" data-check-type="<?= htmlspecialchars($hcType) ?>" title="<?= htmlspecialchars($hcTitle) ?>"<?= $hcHideStyle ?>>
                    <input type="checkbox" <?= ($hcSet || $hcPendingBlink) ? 'checked' : '' ?> disabled tabindex="-1">
                    <span><?= htmlspecialchars($hcLabel) ?></span>
                </label>
                <?php if ($hcType === 'check_list_sign'):
                    $headInstallReason = trim((string) ($planCellsAll['installation']['reason'] ?? ''));
                ?>
                <span class="prod-head-reason" data-role="head-install-reason" title="<?= $headInstallReason !== '' ? htmlspecialchars('Reason: ' . $headInstallReason) : 'Reason' ?>">Reason<?php if ($headInstallReason !== ''): ?>: <?= htmlspecialchars($headInstallReason) ?><?php endif; ?></span>
                <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="prod-order-head-side">
                <span class="prod-status-badge <?= $statusClass ?>"><?= htmlspecialchars($o['status']) ?></span>
                <div class="prod-order-actions" data-role="order-actions">
                    <?php if ($canCreateOrder && !$isSubOrder): ?>
                        <a href="<?= BASE_URL ?>pages/production_order_create.php?parent_id=<?= (int) $o['id'] ?>" class="btn btn-sm btn-light border" title="Add sub order" data-no-toggle="1">
                            <i class="bi bi-diagram-3"></i>
                        </a>
                    <?php endif; ?>
                    <?php if ($canEdit): ?>
                        <a href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $o['id'] ?>" class="btn btn-sm btn-light border" title="Edit" data-no-toggle="1">
                            <i class="bi bi-pencil"></i>
                        </a>
                    <?php endif; ?>
                    <?php if ($canDelete): ?>
                        <form method="POST" class="d-inline" data-no-toggle="1" onsubmit="return confirm('<?= $isParentGroup ? 'Delete this parent and all its sub-orders?' : 'Delete this production order?' ?>');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-light border text-danger" title="<?= $isParentGroup ? 'Delete parent + sub-orders' : 'Delete' ?>">
                                <i class="bi bi-trash"></i>
                            </button>
                </form>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm btn-light border prod-expand-btn" data-role="expand-btn" data-no-toggle="1" title="Expand / collapse" aria-label="Expand or collapse" onclick="toggleProdOrderCard(this.closest('.prod-order-card')); return false;">
                        <i class="bi bi-chevron-down"></i>
                    </button>
            </div>
        </div>
    </div>

        <div class="prod-order-body" data-role="order-body">
        <div class="prod-order-meta">
            <div><span>Order No.</span><strong><?= htmlspecialchars(trim((string) ($o['order_no'] ?? '')) ?: '—') ?></strong></div>
            <div><span>Order Type</span><strong><?= htmlspecialchars(trim((string) ($o['order_type'] ?? '')) ?: '—') ?></strong></div>
            <div><span>Site Type</span><strong><?= htmlspecialchars(trim((string) ($o['site_type_name'] ?? '')) ?: '—') ?></strong></div>
            <div><span>Windows</span><strong><?= (int) $o['total_window_qty'] ?></strong></div>
            <?php if ($isSalesLead): ?>
            <div class="prod-schedule-fields" data-role="schedule-wrap" data-order-id="<?= (int) $o['id'] ?>">
                <div class="prod-schedule-grid">
                    <div class="prod-schedule-item">
                        <span>Coating Shade</span>
                        <select class="form-select form-select-sm" data-role="schedule-shade">
                            <option value="">Select Coating Shade</option>
                            <?php foreach ($coatingShadeOptions as $shOpt): ?>
                                <option value="<?= (int) $shOpt['id'] ?>" <?= (int) ($o['coating_shade_id'] ?? 0) === (int) $shOpt['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($shOpt['shade_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
            </div>
                    <div class="prod-schedule-item">
                        <span>Start Date</span>
                        <input type="date" class="form-control form-control-sm" data-role="schedule-start"
                               value="<?= htmlspecialchars((string) ($o['start_date'] ?? '')) ?>" title="Start Date">
                    </div>
                    <div class="prod-schedule-item">
                        <span>Dispatch Date</span>
                        <input type="date" class="form-control form-control-sm" data-role="schedule-end"
                               value="<?= htmlspecialchars((string) ($o['dispatch_date'] ?? '')) ?>" title="Dispatch Date">
                    </div>
                    <div class="prod-schedule-item prod-schedule-save">
                        <span>&nbsp;</span>
                        <button type="button" class="btn btn-sm btn-primary" onclick="saveOrderSchedule(<?= (int) $o['id'] ?>, this)">Save</button>
                    </div>
                </div>
            </div>
            <?php else: ?>
            <div><span>Shade</span><strong><?= htmlspecialchars($o['coating_shade_name'] ?? '—') ?></strong></div>
            <div><span>Start</span><strong><?= htmlspecialchars($startTxt) ?></strong></div>
            <div data-role="dispatch-meta">
                <span>Dispatch</span>
                <strong data-role="planned-dispatch-label"><?= htmlspecialchars($dispatchTxt) ?></strong>
                <?php if ($isAdminView): ?>
                    <span class="prod-dispatch-timing<?= $dispatchTiming ? ' is-' . htmlspecialchars($dispatchTiming['tone']) : '' ?>"
                          data-role="dispatch-timing"
                          <?= $dispatchTiming ? '' : ' hidden' ?>><?= $dispatchTiming ? htmlspecialchars($dispatchTiming['label']) : '' ?></span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <div><span>Created</span><strong><?= htmlspecialchars($createdBy) ?></strong></div>
            <?php if ($canSiteClearance): ?>
            <div class="prod-site-clearance" data-role="site-clearance-wrap">
                <span>Site Clearance</span>
                <?php $scOn = (int) ($o['site_clearance'] ?? 0) === 1; ?>
                <label class="prod-sc-check">
                    <input type="checkbox" class="form-check-input"
                           data-role="site-clearance"
                           data-order-id="<?= (int) $o['id'] ?>"
                           <?= $scOn ? 'checked' : '' ?>
                           onchange="toggleSiteClearance(this)">
                    <strong data-role="site-clearance-label"><?= $scOn ? 'Yes' : 'No' ?></strong>
                </label>
            </div>
            <?php endif; ?>
            <?php if (empty($isSiteClearancePendingView)): ?>
            <div>
                <span>Created Date</span>
                <strong><?= !empty($o['created_at']) ? htmlspecialchars(date('d M Y', strtotime((string) $o['created_at']))) : '—' ?></strong>
            </div>
            <?php if (strcasecmp(trim((string) ($o['order_type'] ?? '')), 'Retail') === 0): ?>
            <div>
                <span>Silicon Color</span>
                <strong><?= htmlspecialchars(trim((string) ($o['silicon_color_name'] ?? '')) ?: '—') ?></strong>
            </div>
            <?php else: ?>
            <div>
                <span>Installation in Client Scope</span>
                <strong><?= !empty($o['installation_client_scope']) ? 'Yes' : 'No' ?></strong>
            </div>
            <?php endif; ?>
            <?php endif; ?>
                    </div>

        <?php if (!$hideStages): ?>
        <div class="prod-stage-grid<?= count($planCells) === 1 ? ' is-single' : '' ?>">
            <?php foreach ($planCells as $ptype => $pc):
                $acc = $planAccent[$ptype] ?? ['top' => '#fff', 'bottom' => '#e2e8f0', 'accent' => '#64748b'];
                $short = $planShort[$ptype] ?? ($planningColumns[$ptype] ?? $ptype);
                $owners = $planOwners[$ptype] ?? '';
                $assignedLeadDisplay = trim((string) ($o['assigned_lead_name'] ?? '')) ?: $leadDisplay;
                if ($isClientScopeInstall) {
                    if ($ptype === 'final_measurement' && $assignedLeadDisplay !== '—') {
                        $owners = $assignedLeadDisplay;
                    } elseif ($ptype === 'installation' && $assignedLeadDisplay !== '—') {
                        $owners = $assignedLeadDisplay;
                    }
                } elseif ($ptype === 'measurement_inform' && !empty($o['measurement_lead_name'])) {
                    $owners = $o['measurement_lead_name'];
                } elseif ($ptype === 'final_measurement' && !empty($o['measurement_lead_name'])) {
                    $owners = $o['measurement_lead_name'] . ' / ' . $owners;
                } elseif ($ptype === 'measurement_inform' && $assignedLeadDisplay !== '' && $assignedLeadDisplay !== '—') {
                    $owners = 'Marshal / ' . $assignedLeadDisplay;
                } elseif ($ptype === 'installation' && $assignedLeadDisplay !== '' && $assignedLeadDisplay !== '—') {
                    $owners = 'Gautam / ' . $assignedLeadDisplay;
                }
                $showMeta = $isAdminView
                    || (is_array($visiblePlanningTypes) && in_array($ptype, $visiblePlanningTypes, true));
                $histRows = $showMeta ? ($planningHistoryMap[(int) $o['id']][$ptype] ?? []) : [];
                $needsMeasurementInform = ($ptype === 'final_measurement');
                $needsFpa = in_array($ptype, $fpaGateStages, true);
                $needsFpsComplete = ($ptype === 'production_report_print');
                $needsDollyDisha = ($ptype === 'production_report_cross_check');
                $needsCrossCheck = ($ptype === 'production_planning_report');
                $needsPpr = ($ptype === 'material_coating');
                $needsQcPriors = ($ptype === 'quality_check');
                $needsDispatch = in_array($ptype, $dispatchGateStages, true);
                $stageLocked = ($needsMeasurementInform && !$measurementInformUnlocked)
                    || ($needsFpa && !$fpaUnlocked)
                    || ($needsFpsComplete && !$fpsCompleteDone)
                    || ($needsDollyDisha && !$dollyDishaDone)
                    || ($needsCrossCheck && !$crossCheckDone)
                    || ($needsPpr && !$pprUnlocked)
                    || ($needsQcPriors && !$qcPriorsUnlocked)
                    || ($needsDispatch && !$dispatchUnlocked);
                $pprOwnerName = trim((string) ($planOwners['production_planning_report'] ?? 'Jay')) ?: 'Jay';
                $lockProjectNo = trim((string) ($o['project_no'] ?? ''));
                $lockProjectName = trim((string) ($o['project_name'] ?? ''));
                $lockProjectLabel = $lockProjectNo !== ''
                    ? ($lockProjectNo . ($lockProjectName !== '' ? (' — ' . $lockProjectName) : ''))
                    : ($lockProjectName !== '' ? $lockProjectName : '');
                $qcLockOwner = $qcMissingPrior ? (string) $qcMissingPrior['owner'] : '';
                $qcLockLabel = $qcMissingPrior ? (string) $qcMissingPrior['label'] : '';
                $toastLock = false;
                $lockPerson = '';
                $lockMsg = '';
                if ($needsFpa && !$fpaUnlocked) {
                    $toastLock = true;
                    $lockPerson = trim((string) ($planOwners['final_production_approval'] ?? 'Marshal')) ?: 'Marshal';
                    $lockMsg = $lockPerson . ' has not made the entry for Final Production Approval yet'
                        . ($lockProjectLabel !== '' ? (' for ' . $lockProjectLabel) : '') . '.';
                } elseif ($needsPpr && !$pprUnlocked) {
                    $toastLock = true;
                    $lockPerson = $pprOwnerName;
                    $lockMsg = $pprOwnerName . ' has not made the entry for Production Planning as per Report yet'
                        . ($lockProjectLabel !== '' ? (' for ' . $lockProjectLabel) : '') . '.';
                } elseif ($needsQcPriors && !$qcPriorsUnlocked && $qcMissingPrior) {
                    $toastLock = true;
                    $lockPerson = $qcLockOwner;
                    $lockMsg = $qcLockOwner . ' has not made the entry for ' . $qcLockLabel . ' yet'
                        . ($lockProjectLabel !== '' ? (' for ' . $lockProjectLabel) : '') . '.';
                } elseif ($needsFpsComplete && !$fpsCompleteDone) {
                    $toastLock = true;
                    $lockPerson = trim((string) ($planOwners['final_production_size'] ?? 'Dolly')) ?: 'Dolly';
                    $lockMsg = 'Final Production Size is not Complete.';
                } elseif ($needsDispatch && !$dispatchUnlocked) {
                    $toastLock = true;
                    $lockPerson = trim((string) ($planOwners['dispatch'] ?? 'Jay')) ?: 'Jay';
                    $lockMsg = 'Dispatch is not set.';
                } elseif ($needsCrossCheck && !$crossCheckDone) {
                    $toastLock = true;
                    $lockPerson = trim((string) ($planOwners['production_report_cross_check'] ?? 'Marshal')) ?: 'Marshal';
                    $lockMsg = 'Production Report Cross check is not set.';
                } elseif ($needsDollyDisha && !$dollyDishaDone) {
                    $toastLock = true;
                    $lockMsg = 'Final Production Size and Production Report Print are not set.';
                } elseif ($needsMeasurementInform && !$measurementInformUnlocked) {
                    $toastLock = true;
                    $lockPerson = trim((string) ($planOwners['measurement_inform'] ?? 'Marshal')) ?: 'Marshal';
                    $lockMsg = 'Informing to take Measurements is not set.';
                }
                if (!empty($fpaHoldLock)) {
                    $stageLocked = true;
                    $toastLock = true;
                    $lockPerson = '';
                    $lockMsg = $fpaHoldMsg;
                }
                $isMyStage = !empty($canUpdatePlanning[$ptype]) || ($isClientScopeInstall && in_array($ptype, ['final_measurement', 'installation'], true) && $isAssignedLeadOrder);
                $dispatchTone = '';
                if ($ptype === 'dispatch') {
                    $dn = strtolower(trim((string) ($pc['status_name'] ?? '')));
                    if ($dn === 'dispatch done') {
                        $dispatchTone = ' dispatch-tone-done';
                    } elseif ($dn === 'ready for dispatch') {
                        $dispatchTone = ' dispatch-tone-ready';
                    } elseif ($dn === 'partial dispatch') {
                        $dispatchTone = ' dispatch-tone-partial';
                    }
                }
            ?>
            <div class="prod-stage-card<?= !empty($pc['set']) ? ' is-entered' : ' is-pending' ?><?= $isAdminView ? ' is-admin-view' : '' ?><?= $isMyStage ? ' is-my-stage' : '' ?><?= $toastLock ? ' is-stage-locked' : '' ?><?= $dispatchTone ?>" data-order-id="<?= (int) $o['id'] ?>" data-planning-type="<?= htmlspecialchars($ptype) ?>" data-show-meta="<?= $showMeta ? '1' : '0' ?>" data-my-stage="<?= $isMyStage ? '1' : '0' ?>" data-needs-measurement-inform="<?= $needsMeasurementInform ? '1' : '0' ?>" data-needs-fpa="<?= $needsFpa ? '1' : '0' ?>" data-needs-fps-complete="<?= $needsFpsComplete ? '1' : '0' ?>" data-needs-dolly-disha="<?= $needsDollyDisha ? '1' : '0' ?>" data-needs-cross-check="<?= $needsCrossCheck ? '1' : '0' ?>" data-needs-ppr="<?= $needsPpr ? '1' : '0' ?>" data-needs-qc-priors="<?= $needsQcPriors ? '1' : '0' ?>" data-needs-dispatch="<?= $needsDispatch ? '1' : '0' ?>" data-lock-person="<?= $toastLock ? htmlspecialchars($lockPerson, ENT_QUOTES) : '' ?>" data-lock-msg="<?= $toastLock ? htmlspecialchars($lockMsg, ENT_QUOTES) : '' ?>" data-entry-by="<?= (int) ($pc['updated_by_id'] ?? 0) ?>"<?php if ($ptype === 'installation'): ?> data-frame-lifting="<?= htmlspecialchars((string) ($pc['frame_lifting'] ?? ''), ENT_QUOTES) ?>" data-glass-lifting="<?= htmlspecialchars((string) ($pc['glass_lifting'] ?? ''), ENT_QUOTES) ?>" data-pending-side="<?= htmlspecialchars((string) ($pc['pending_side'] ?? ''), ENT_QUOTES) ?>" data-reason="<?= htmlspecialchars((string) ($pc['reason'] ?? ''), ENT_QUOTES) ?>"<?php elseif ($ptype === 'glass_order'): ?> data-plant-status-id="<?= (int) ($pc['plant_status_id_raw'] ?? 0) ?>" data-site-status-id="<?= (int) ($pc['site_status_id_raw'] ?? 0) ?>" data-site-order-date="<?= htmlspecialchars((string) ($pc['site_order_date'] ?? ''), ENT_QUOTES) ?>" data-site-vendor-id="<?= (int) ($pc['site_vendor_id'] ?? 0) ?>" data-site-estimation-no="<?= htmlspecialchars((string) ($pc['site_estimation_no'] ?? ''), ENT_QUOTES) ?>"<?php elseif ($ptype === 'glass_received'): ?> data-plant-status-id="<?= (int) ($pc['plant_status_id_raw'] ?? 0) ?>" data-site-status-id="<?= (int) ($pc['site_status_id_raw'] ?? 0) ?>" data-plant-qty="<?= ($pc['plant_qty'] ?? null) !== null && ($pc['plant_qty'] ?? '') !== '' ? (int) $pc['plant_qty'] : '' ?>" data-site-qty="<?= ($pc['site_qty'] ?? null) !== null && ($pc['site_qty'] ?? '') !== '' ? (int) $pc['site_qty'] : '' ?>"<?php endif; ?> style="--stage-top:<?= htmlspecialchars($acc['top']) ?>;--stage-bottom:<?= htmlspecialchars($acc['bottom']) ?>;--stage-accent:<?= htmlspecialchars($acc['accent']) ?>;">
                <div class="prod-stage-top">
                    <div class="prod-stage-owners">
                        <?= htmlspecialchars($owners !== '' ? $owners : $short) ?>
                        <?php if ($isMyStage && !$isAdminView): ?>
                            <span class="prod-my-badge<?= empty($pc['set']) ? ' is-need-entry' : ' is-done-entry' ?>" data-role="my-badge"><?= empty($pc['set']) ? 'Need entry' : 'Entry Done' ?></span>
                        <?php endif; ?>
            </div>
                    <div class="prod-stage-btns">
                        <?php if ($isAdminView && !empty($pc['set'])): ?>
                            <span class="prod-entered-flag" title="Entry done" data-role="entered-flag"><i class="bi bi-check2-circle"></i></span>
                        <?php endif; ?>
                        <?php if ($isMyStage): ?>
                            <?php
                            $openStageCall = "openPlanningUpdate(" . (int) $o['id'] . ", '" . htmlspecialchars($o['project_no'], ENT_QUOTES) . "', '" . htmlspecialchars($ptype, ENT_QUOTES) . "', " . (int) $pc['status_id'] . ", " . (int) ($pc['measured_qty'] ?? ($pc['ordered_qty'] ?? 0)) . ", '" . htmlspecialchars((string) ($pc['status_date'] ?? ''), ENT_QUOTES) . "', " . (int) $o['total_window_qty'] . ", '" . htmlspecialchars((string) ($pc['complete_date'] ?? ''), ENT_QUOTES) . "', " . (int) ($pc['plant_qty'] ?? 0) . ", " . (int) ($pc['site_qty'] ?? 0) . ", " . (int) ($pc['vendor_id'] ?? 0) . ", '" . htmlspecialchars((string) ($pc['estimation_no'] ?? ''), ENT_QUOTES) . "')";
                            ?>
                            <?php if ($stageLocked && $toastLock): ?>
                            <button type="button" class="prod-stage-icon is-locked" title="<?= htmlspecialchars($lockMsg) ?>"
                                    data-role="lock-toast-btn"
                                    data-open-call="<?= $openStageCall ?>"
                                    onclick="return false;">
                                <i class="bi bi-pencil-square"></i>
                            </button>
                            <?php else: ?>
                            <button type="button" class="prod-stage-icon" title="<?= $stageLocked ? htmlspecialchars($lockMsg) : 'Update' ?>"
                                    <?= $stageLocked ? 'disabled' : '' ?>
                                    data-open-call="<?= $openStageCall ?>"
                                    onclick="<?= $stageLocked ? 'return false;' : '' ?><?= $openStageCall ?>">
                                <i class="bi bi-pencil-square"></i>
                            </button>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($canClearPlanningEntry && !empty($pc['set'])): ?>
                            <button type="button" class="prod-stage-icon is-clear" title="Clear mistaken entry"
                                    data-role="clear-entry"
                                    onclick="clearPlanningEntry(<?= (int) $o['id'] ?>, '<?= htmlspecialchars($ptype, ENT_QUOTES) ?>', '<?= htmlspecialchars($planningColumns[$ptype] ?? $ptype, ENT_QUOTES) ?>')">
                                <i class="bi bi-trash3"></i>
                            </button>
                        <?php endif; ?>
        </div>
    </div>
                <div class="prod-stage-bottom">
                    <div class="prod-stage-name"><?= htmlspecialchars($planningColumns[$ptype] ?? ($short . ' Planning')) ?></div>
                    <?php
                        $stageStatusText = (string) ($pc['status'] ?? '');
                        $hideGlassTypeEntered = ($ptype === 'glass_type_plant_site' && !empty($pc['set']));
                        if ($hideGlassTypeEntered) {
                            $stageStatusText = '';
                        }
                    ?>
                    <div class="prod-stage-status<?= $pc['set'] ? ' is-set' : '' ?>" data-role="status"<?= $hideGlassTypeEntered ? ' style="display:none;"' : '' ?>><?= htmlspecialchars($stageStatusText) ?></div>
                    <?php
                        $holdEntryBy = (int) ($pc['updated_by_id'] ?? 0);
                        $showHoldAction = !empty($isHoldProject)
                            && $ptype !== 'final_production_approval'
                            && !empty($pc['set'])
                            && $holdEntryBy > 0
                            && $holdEntryBy === $currentUserId;
                        $showHoldActionAdmin = !empty($isHoldProject)
                            && !empty($isAdminRole)
                            && $ptype !== 'final_production_approval'
                            && !empty($pc['set'])
                            && !$showHoldAction;
                    ?>
                    <?php if ($showHoldAction): ?>
                        <div class="prod-hold-action" data-role="hold-action-wrap">
                            <label class="prod-hold-action-label">Action Taken as per Hold</label>
                            <textarea class="prod-hold-action-input" data-role="hold-action-input" maxlength="500" rows="2" placeholder="Enter action taken"><?= htmlspecialchars((string) ($pc['hold_action'] ?? '')) ?></textarea>
                            <button type="button" class="prod-hold-action-save" data-role="hold-action-save" onclick="saveHoldAction(this)">Save</button>
                        </div>
                    <?php elseif ($showHoldActionAdmin): ?>
                        <div class="prod-hold-action is-readonly" data-role="hold-action-view">
                            <div class="prod-hold-action-label">Action Taken as per Hold</div>
                            <div class="prod-hold-action-text"><?= htmlspecialchars(trim((string) ($pc['hold_action'] ?? '')) !== '' ? (string) $pc['hold_action'] : 'Not entered yet') ?></div>
                        </div>
                    <?php endif; ?>
                    <div class="prod-stage-extra" data-role="extra"<?= (
                        ($ptype === 'final_measurement' && ($pc['measured_qty'] !== null || ($pc['status_date_disp'] ?? '') !== ''))
                        || (in_array($ptype, $dateOnlyStages, true) && (($pc['status_date_disp'] ?? '') !== '' || ($pc['complete_date_disp'] ?? '') !== ''))
                        || ($ptype === 'glass_type_plant_site' && (($pc['plant_qty'] ?? null) !== null || ($pc['site_qty'] ?? null) !== null || ($pc['status_date_disp'] ?? '') !== '' || ($pc['complete_date_disp'] ?? '') !== ''))
                        || ($ptype === 'installation' && (!empty($pc['frame_lifting']) || !empty($pc['glass_lifting']) || ($pc['measured_qty'] ?? null) !== null))
                        || ($ptype === 'glass_received' && (($pc['plant_qty'] ?? null) !== null || ($pc['site_qty'] ?? null) !== null || ($pc['measured_qty'] ?? null) !== null))
                        || ($ptype === 'expected_completion' && ($pc['status_date_disp'] ?? '') !== '')
                        || ($ptype === 'dispatch' && ($pc['status_date_disp'] ?? '') !== '')
                        || ($ptype === 'glass_order' && !empty($pc['set']))
                    ) ? '' : ' style="display:none;"' ?>>
                        <?php if ($ptype === 'final_measurement'): ?>
                            <?php if ($pc['measured_qty'] !== null): ?>
                                Measured: <strong data-role="qty"><?= (int) $pc['measured_qty'] ?></strong>
                                <?php if (strtolower((string) ($pc['status_name'] ?? '')) === 'partial'): ?>
                                    · Pending: <strong data-role="pending-qty" class="text-danger"><?= (int) ($pc['pending_qty'] ?? 0) ?></strong>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (($pc['status_date_disp'] ?? '') !== ''): ?><?= $pc['measured_qty'] !== null ? ' · ' : '' ?>Date: <strong data-role="date"><?= htmlspecialchars($pc['status_date_disp']) ?></strong><?php endif; ?>
                        <?php elseif ($ptype === 'glass_type_plant_site'): ?>
                            Plant: <strong data-role="plant-qty"><?= (int) ($pc['plant_qty'] ?? 0) ?></strong>
                            · Site: <strong data-role="site-qty"><?= (int) ($pc['site_qty'] ?? 0) ?></strong>
                            <?php if (($pc['status_date_disp'] ?? '') !== ''): ?>
                                <br>Plant Exp: <strong data-role="plant-exp-date"><?= htmlspecialchars((string) $pc['status_date_disp']) ?></strong>
                            <?php endif; ?>
                            <?php if (($pc['complete_date_disp'] ?? '') !== ''): ?>
                                · Site Exp: <strong data-role="site-exp-date"><?= htmlspecialchars((string) $pc['complete_date_disp']) ?></strong>
                            <?php endif; ?>
                        <?php elseif ($ptype === 'installation'): ?>
                            <?php if ($isSalesLead): ?>
                                <?php /* Lead person: installation status only */ ?>
                            <?php else: ?>
                            <?php
                                $instComp = ($pc['measured_qty'] ?? null) !== null ? (int) ($pc['completed_qty'] ?? $pc['measured_qty']) : null;
                                $instPend = isset($pc['pending_qty']) && $pc['pending_qty'] !== null ? (int) $pc['pending_qty'] : null;
                                $showInstPend = $instPend !== null && $instPend > 0;
                                $instPendSide = trim((string) ($pc['pending_side'] ?? ''));
                                $instPendSideLbl = $instPendSide === 'client' ? 'Yes' : ($instPendSide === 'own' ? 'No' : '');
                            ?>
                            <table class="prod-install-grid no-datatable" data-role="install-grid" data-no-datatable="1">
                                <thead>
                                    <tr>
                                        <th colspan="2">Material Lifting</th>
                                        <th colspan="2">Installation Status</th>
                            </tr>
                        </thead>
                        <tbody>
                                    <tr>
                                        <td>Frame Lifting</td>
                                        <td data-role="frame-lifting"><?= htmlspecialchars((string) ($pc['frame_lifting'] ?? '—')) ?></td>
                                        <?php if ($showInstPend): ?>
                                            <td class="prod-install-qty-lbl">Completed</td>
                                            <td class="prod-install-qty-val" data-role="qty"><?= $instComp !== null ? $instComp : '—' ?></td>
                                        <?php else: ?>
                                            <td rowspan="2" class="prod-install-qty-lbl">Completed</td>
                                            <td rowspan="2" class="prod-install-qty-val" data-role="qty"><?= $instComp !== null ? $instComp : '—' ?></td>
                                        <?php endif; ?>
                            </tr>
                                    <tr>
                                        <td>Glass Lifting</td>
                                        <td data-role="glass-lifting"><?= htmlspecialchars((string) ($pc['glass_lifting'] ?? '—')) ?></td>
                                        <?php if ($showInstPend): ?>
                                            <td class="prod-install-qty-lbl" data-role="pending-lbl">Pending<?= $instPendSideLbl !== '' ? ' (' . htmlspecialchars($instPendSideLbl) . ')' : '' ?></td>
                                            <td class="prod-install-qty-val" data-role="pending-qty"><?= (int) $instPend ?></td>
                                        <?php endif; ?>
                                    </tr>
                        </tbody>
                    </table>
                            <?php endif; ?>
                        <?php elseif ($ptype === 'glass_received'): ?>
                            <?php
                                $grShowSides = glassReceivedOrderedSides(
                                    (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0),
                                    (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0)
                                );
                                $grShowPlantQty = !empty($grShowSides['plant']);
                                $grShowSiteQty = !empty($grShowSides['site']);
                                $grGautamSiteOnly = $isGautamUser && !$isAdminRole && $grShowSiteQty;
                            ?>
                            <?php if ($grGautamSiteOnly): ?>
                                Site: <strong data-role="site-qty"><?= (int) ($pc['site_qty'] ?? 0) ?></strong>
                            <?php else: ?>
                                <?php if ($grShowPlantQty): ?>
                                    Plant: <strong data-role="plant-qty"><?= (int) ($pc['plant_qty'] ?? 0) ?></strong>
                                <?php endif; ?>
                                <?php if ($grShowSiteQty): ?>
                                    <?= $grShowPlantQty ? ' · ' : '' ?>Site: <strong data-role="site-qty"><?= (int) ($pc['site_qty'] ?? 0) ?></strong>
                                <?php endif; ?>
                                <?php if ($grShowPlantQty && $grShowSiteQty && ($pc['measured_qty'] ?? null) !== null): ?>
                                    · Total: <strong data-role="qty"><?= (int) $pc['measured_qty'] ?></strong>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php elseif ($ptype === 'expected_completion'): ?>
                            Expected: <strong data-role="date"><?= htmlspecialchars((string) ($pc['status_date_disp'] ?? '')) ?></strong>
                        <?php elseif ($ptype === 'dispatch'): ?>
                            Date: <strong data-role="date"><?= htmlspecialchars((string) ($pc['status_date_disp'] ?? '')) ?></strong>
                        <?php elseif ($ptype === 'glass_order'): ?>
                            <?php
                                $pFirst = true;
                                $hasPlantBits = (($pc['status_date_disp'] ?? '') !== '')
                                    || (($pc['vendor_name'] ?? '') !== '')
                                    || (($pc['estimation_no'] ?? '') !== '')
                                    || (($pc['plant_qty'] ?? null) !== null);
                            ?>
                            <?php if ($hasPlantBits): ?>
                                <?php if (($pc['status_date_disp'] ?? '') !== ''): ?>Plant Date: <strong data-role="date"><?= htmlspecialchars($pc['status_date_disp']) ?></strong><?php $pFirst = false; endif; ?>
                                <?php if (($pc['vendor_name'] ?? '') !== ''): ?><?= !$pFirst ? ' · ' : '' ?>Plant Vendor: <strong data-role="vendor"><?= htmlspecialchars($pc['vendor_name']) ?></strong><?php $pFirst = false; endif; ?>
                                <?php if (($pc['estimation_no'] ?? '') !== ''): ?><?= !$pFirst ? ' · ' : '' ?>Plant Est: <strong data-role="estimation"><?= htmlspecialchars($pc['estimation_no']) ?></strong><?php $pFirst = false; endif; ?>
                                <?php if (($pc['plant_qty'] ?? null) !== null): ?><?= !$pFirst ? ' · ' : '' ?>Plant Qty: <strong data-role="plant-qty"><?= (int) $pc['plant_qty'] ?></strong><?php endif; ?>
                            <?php endif; ?>
                            <?php if (($pc['site_order_date_disp'] ?? '') !== '' || ($pc['site_vendor_name'] ?? '') !== '' || ($pc['site_estimation_no'] ?? '') !== '' || ($pc['site_qty'] ?? null) !== null): ?>
                                <?= $hasPlantBits ? '<br>' : '' ?>
                                <?php $sFirst = true; ?>
                                <?php if (($pc['site_order_date_disp'] ?? '') !== ''): ?>Site Date: <strong><?= htmlspecialchars($pc['site_order_date_disp']) ?></strong><?php $sFirst = false; endif; ?>
                                <?php if (($pc['site_vendor_name'] ?? '') !== ''): ?><?= !$sFirst ? ' · ' : '' ?>Site Vendor: <strong><?= htmlspecialchars($pc['site_vendor_name']) ?></strong><?php $sFirst = false; endif; ?>
                                <?php if (($pc['site_estimation_no'] ?? '') !== ''): ?><?= !$sFirst ? ' · ' : '' ?>Site Est: <strong><?= htmlspecialchars($pc['site_estimation_no']) ?></strong><?php $sFirst = false; endif; ?>
                                <?php if (($pc['site_qty'] ?? null) !== null): ?><?= !$sFirst ? ' · ' : '' ?>Site Qty: <strong data-role="site-qty"><?= (int) $pc['site_qty'] ?></strong><?php endif; ?>
                            <?php endif; ?>
                        <?php elseif (in_array($ptype, $dateOnlyStages, true)): ?>
                            <?php
                                $rd = (string) ($pc['status_date_disp'] ?? '');
                                $cd = (string) ($pc['complete_date_disp'] ?? '');
                            ?>
                            <?php if ($rd !== ''): ?>Received: <strong data-role="date"><?= htmlspecialchars($rd) ?></strong><?php endif; ?>
                            <?php if ($cd !== ''): ?><?= $rd !== '' ? ' · ' : '' ?>Complete: <strong data-role="complete-date"><?= htmlspecialchars($cd) ?></strong><?php endif; ?>
                        <?php endif; ?>
                </div>
                    <div class="prod-stage-by<?= $isAdminView ? ' is-admin-entry' : '' ?>" data-role="by"<?= ($showMeta && $pc['by'] !== '') ? '' : ' style="display:none;"' ?>>
                        <?php if ($showMeta && $pc['by'] !== ''): ?>
                            <?php if ($isAdminView): ?>
                                <span class="prod-entry-chip"><i class="bi bi-person-fill"></i> <?= htmlspecialchars($pc['by']) ?></span>
                                <?php if ($pc['at'] !== ''): ?><span class="prod-entry-at"><?= htmlspecialchars($pc['at']) ?></span><?php endif; ?>
                            <?php else: ?>
                                Latest: <strong><?= htmlspecialchars($pc['by']) ?></strong><?php if ($pc['at'] !== ''): ?> · <?= htmlspecialchars($pc['at']) ?><?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?>
            </div>
        </div>
                <?php if ($showMeta): ?>
                <div class="prod-stage-history" data-role="history">
                    <div class="prod-stage-history-title"><i class="bi bi-clock-history"></i> History</div>
                    <div class="prod-stage-history-empty" data-role="history-empty"<?= $histRows ? ' style="display:none;"' : '' ?>>No updates yet</div>
                    <ul class="prod-stage-history-list" data-role="history-list"<?= $histRows ? '' : ' style="display:none;"' ?>>
                            <?php foreach ($histRows as $hr):
                                $hBy = trim((string) ($hr['changed_by_name'] ?? '')) ?: trim((string) ($hr['changed_by_username'] ?? '')) ?: '—';
                                $hAt = !empty($hr['created_at']) ? date('d M Y, h:i A', strtotime($hr['created_at'])) : '—';
                                $from = trim((string) ($hr['old_status_name'] ?? '')) ?: '—';
                                $to = trim((string) ($hr['new_status_name'] ?? '')) ?: '—';
                                if ($ptype === 'glass_order') {
                                    $from = formatGlassOrderHistoryLabel($from);
                                    $to = formatGlassOrderHistoryLabel($to);
                                }
                                if ($ptype === 'glass_received') {
                                    $from = filterGlassReceivedHistorySides(
                                        $from,
                                        (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0),
                                        (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0)
                                    );
                                    $to = filterGlassReceivedHistorySides(
                                        $to,
                                        (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0),
                                        (int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0)
                                    );
                                }
                                if ($isGautamUser && !$isAdminRole && $ptype === 'glass_received' && ((int) ($planCellsAll['glass_type_plant_site']['site_qty'] ?? 0) > 0 || (int) ($planCellsAll['glass_type_plant_site']['plant_qty'] ?? 0) <= 0)) {
                                    $from = stripGlassReceivedPlantHistory($from);
                                    $to = stripGlassReceivedPlantHistory($to);
                                }
                                if ($ptype === 'glass_type_plant_site' && strcasecmp($from, 'Entered') === 0) {
                                    $from = '—';
                                }
                            ?>
                            <li>
                                <div class="prod-hist-change">
                                    <?php if ($ptype === 'glass_order'): ?>
                                        <span><?= ($from === '—' || $from === '') ? '—' : '' ?></span>
                                        →
                                        <strong><?= $to === '—' ? '—' : renderGlassOrderHistoryHtml($to) ?></strong>
                                    <?php elseif ($ptype === 'glass_type_plant_site'): ?>
                                        <strong><?= htmlspecialchars($to) ?></strong>
                                    <?php else: ?>
                                        <span><?= htmlspecialchars($from) ?></span> → <strong><?= htmlspecialchars($to) ?></strong>
                                    <?php endif; ?>
    </div>
                                <div class="prod-hist-meta"><?= htmlspecialchars($hBy) ?> · <?= htmlspecialchars($hAt) ?></div>
                            </li>
                            <?php endforeach; ?>
                    </ul>
</div>
                <?php endif; ?>
</div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php $remarksList = $orderRemarksMap[(int) $o['id']] ?? []; ?>
        <div class="prod-order-remark" data-role="order-remark-wrap" data-order-id="<?= (int) $o['id'] ?>">
            <label class="prod-order-remark-label">Remarks</label>
            <div class="prod-order-remark-list" data-role="order-remark-list">
                <?php if (!$remarksList): ?>
                    <div class="prod-order-remark-empty text-muted" data-role="order-remark-empty">No remarks yet.</div>
                <?php else: ?>
                    <?php foreach ($remarksList as $rm): ?>
                        <div class="prod-order-remark-item" data-remark-id="<?= (int) $rm['id'] ?>">
                            <div class="prod-order-remark-meta">
                                <strong><?= htmlspecialchars($rm['by']) ?></strong>
                                <span><?= htmlspecialchars($rm['at']) ?></span>
                            </div>
                            <div class="prod-order-remark-text"><?= htmlspecialchars($rm['remark']) ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <div class="prod-order-remark-row">
                <textarea class="form-control form-control-sm" rows="2" maxlength="2000"
                          data-role="order-remark"
                          placeholder="Add remark..."></textarea>
                <button type="button" class="btn btn-sm btn-outline-primary" onclick="saveOrderRemark(<?= (int) $o['id'] ?>, this)">Add</button>
            </div>
        </div>
        </div><!-- /.prod-order-body -->
    </article>
    <?php endforeach; ?>
    </div>

<?php if ($prodTotalPages > 1 || $prodPerPage !== '10'): ?>
<nav class="prod-pagination fade-in" aria-label="Production orders pagination">
    <div class="prod-pagination-info">
        <span>Showing <?= $prodOffset + 1 ?> to <?= $prodOffset + count($orders) ?> of <?= $prodTotalOrders ?> orders</span>
        <label class="prod-pagination-size">
            Show
            <select aria-label="Orders per page" onchange="window.location.href=this.value">
                <?php foreach ($prodPerPageOptions as $pgOpt): ?>
                    <option value="<?= htmlspecialchars($prodPageUrl(1, $pgOpt)) ?>" <?= $pgOpt === $prodPerPage ? 'selected' : '' ?>><?= $pgOpt === 'all' ? 'All' : $pgOpt ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <?php if ($prodTotalPages > 1): ?>
    <div class="prod-pagination-links">
        <?php if ($prodPage > 1): ?>
            <a class="prod-page-btn" href="<?= htmlspecialchars($prodPageUrl($prodPage - 1)) ?>" rel="prev">Prev</a>
        <?php else: ?>
            <span class="prod-page-btn is-disabled" aria-disabled="true">Prev</span>
        <?php endif; ?>
        <?php
        $pgLast = 0;
        for ($pgI = 1; $pgI <= $prodTotalPages; $pgI++):
            if ($prodTotalPages > 7 && $pgI !== 1 && $pgI !== $prodTotalPages && abs($pgI - $prodPage) > 1) {
                continue;
            }
            if ($pgI - $pgLast > 1): ?>
            <span class="prod-page-gap">…</span>
        <?php endif;
            $pgLast = $pgI;
            if ($pgI === $prodPage): ?>
            <span class="prod-page-btn is-current" aria-current="page"><?= $pgI ?></span>
        <?php else: ?>
            <a class="prod-page-btn" href="<?= htmlspecialchars($prodPageUrl($pgI)) ?>"><?= $pgI ?></a>
        <?php endif;
        endfor; ?>
        <?php if ($prodPage < $prodTotalPages): ?>
            <a class="prod-page-btn" href="<?= htmlspecialchars($prodPageUrl($prodPage + 1)) ?>" rel="next">Next</a>
        <?php else: ?>
            <span class="prod-page-btn is-disabled" aria-disabled="true">Next</span>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>


<?php if (in_array(true, $canUpdatePlanning, true) || $isSalesLead || !empty($hasAnyClientScopeLeadAccess)): ?>
<!-- Update Planning Modal (Raw Material / Hardware) -->
<div class="modal fade" id="planningUpdateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="update_planning">
            <input type="hidden" name="planning_type" id="pu_planning_type" value="raw_material">
            <input type="hidden" name="production_order_id" id="pu_order_id" value="">
            <input type="hidden" id="pu_window_qty" value="0">
            <div class="modal-header">
                <h5 class="modal-title" id="pu_modal_title">Update Planning</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
</div>
            <div class="modal-body">
                <p class="text-muted small mb-3">Project: <strong id="pu_project_no"></strong> · Windows: <strong id="pu_modal_window_qty">0</strong></p>
                <div class="mb-3" id="pu_status_wrap">
                    <label class="form-label fw-bold small">Status <span class="text-danger">*</span></label>
                    <select name="status_id" id="pu_status_id" class="form-select js-select2" data-placeholder="Select status" required>
                        <option value="">Select status</option>
                    </select>
                </div>
                <div id="pu_install_lift_fields" style="display:none;">
                    <div class="prod-install-form-grid mb-2">
                        <div class="prod-install-form-col">
                            <div class="prod-install-form-head">Material Lifting</div>
                            <div class="mb-2">
                                <label class="form-label fw-bold small">Frame Lifting</label>
                                <select name="frame_lifting" id="pu_frame_lifting" class="form-select js-select2" data-placeholder="Select frame lifting">
                                    <option value="">Select</option>
                                    <option value="Complete">Complete</option>
                                    <option value="Pending">Pending</option>
                                </select>
                            </div>
                            <div class="mb-0">
                                <label class="form-label fw-bold small">Glass Lifting</label>
                                <select name="glass_lifting" id="pu_glass_lifting" class="form-select js-select2" data-placeholder="Select glass lifting">
                                    <option value="">Select</option>
                                    <option value="Complete">Complete</option>
                                    <option value="Pending">Pending</option>
                                </select>
                            </div>
                        </div>
                        <div class="prod-install-form-col">
                            <div class="prod-install-form-head">Installation Status</div>
                            <div class="mb-2">
                                <label class="form-label fw-bold small" for="pu_install_completed_qty">Completed QTY <span class="text-danger">*</span></label>
                                <input type="number" min="0" step="1" name="measured_qty" id="pu_install_completed_qty" class="form-control" placeholder="Enter completed quantity" oninput="syncInstallationPending()">
                            </div>
                            <div class="mb-2">
                                <label class="form-label fw-bold small" for="pu_install_pending_qty">Pending QTY</label>
                                <input type="number" id="pu_install_pending_qty" class="form-control bg-light" value="0" readonly tabindex="-1">
                            </div>
                            <div id="pu_pending_side_wrap" style="display:none;">
                                <div class="form-label fw-bold small mb-1">Check List Sign</div>
                                <div class="d-flex flex-wrap gap-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="pu_pending_client" value="client">
                                        <label class="form-check-label" for="pu_pending_client">Yes</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="pu_pending_own" value="own">
                                        <label class="form-check-label" for="pu_pending_own">No</label>
                                    </div>
                                </div>
                                <input type="hidden" name="pending_side" id="pu_pending_side" value="">
                                <div id="pu_pending_reason_wrap" class="mt-2">
                                    <label class="form-label fw-bold small mb-1" for="pu_pending_reason">Reason</label>
                                    <textarea name="reason" id="pu_pending_reason" class="form-control form-control-sm" rows="2" maxlength="500" placeholder="Enter reason (optional)"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div id="pu_date_fields" style="display:none;">
                    <div class="mb-3" id="pu_date_wrap">
                        <label class="form-label fw-bold small" id="pu_date_label">Date <span class="text-danger">*</span></label>
                        <input type="date" name="status_date" id="pu_status_date" class="form-control" min="1900-01-01" max="9999-12-31">
                    </div>
                    <div class="mb-0" id="pu_qty_wrap" style="display:none;">
                        <label class="form-label fw-bold small" id="pu_qty_label">Measured Window Qty <span class="text-danger">*</span></label>
                        <input type="number" min="0" step="1" name="measured_qty" id="pu_measured_qty" class="form-control" placeholder="Enter measured quantity">
                        <div class="alert alert-warning border py-2 mt-2 mb-0 small" id="pu_fm_pending_wrap" style="display:none;">
                            Windows: <strong id="pu_fm_window_qty">0</strong>
                            · Measured: <strong id="pu_fm_measured_qty">0</strong>
                            · Pending: <strong id="pu_fm_pending_qty" class="text-danger">0</strong>
                        </div>
                        <div class="alert alert-info border py-2 mt-2 mb-0 small" id="pu_gr_ordered_wrap" style="display:none;">
                            Ordered — Plant: <strong id="pu_gr_plant_qty">0</strong>
                            · Site: <strong id="pu_gr_site_qty">0</strong>
                            · Total: <strong id="pu_gr_total_qty">0</strong>
                        </div>
                    </div>
                </div>
                <div id="pu_plant_site_fields" style="display:none;">
                    <div class="row g-3">
                        <div class="col-6">
                            <div class="mb-2" id="pu_gr_plant_status_wrap" style="display:none;">
                                <label class="form-label fw-bold small" for="pu_plant_status_id">Plant Status</label>
                                <select name="plant_status_id" id="pu_plant_status_id" class="form-select" data-placeholder="Select plant status" disabled>
                                    <option value="">Select plant status</option>
                                </select>
                            </div>
                            <label class="form-label fw-bold small" id="pu_plant_qty_label">Glass Ordered Plant Qty</label>
                            <input type="number" min="0" step="1" name="plant_qty" id="pu_plant_qty" class="form-control" placeholder="Enter plant quantity" oninput="syncGlassPlantSiteExpFields()">
                            <div class="mt-2" id="pu_plant_exp_wrap" style="display:none;">
                                <label class="form-label fw-bold small" for="pu_plant_exp_date">Glass expected delivery date Plant <span class="text-danger">*</span></label>
                                <input type="date" name="plant_exp_date" id="pu_plant_exp_date" class="form-control" min="1900-01-01" max="9999-12-31">
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="mb-2" id="pu_gr_site_status_wrap" style="display:none;">
                                <label class="form-label fw-bold small" for="pu_site_status_id">Site Status</label>
                                <select name="site_status_id" id="pu_site_status_id" class="form-select" data-placeholder="Select site status" disabled>
                                    <option value="">Select site status</option>
                                </select>
                            </div>
                            <label class="form-label fw-bold small" id="pu_site_qty_label">Glass Ordered Site Qty</label>
                            <input type="number" min="0" step="1" name="site_qty" id="pu_site_qty" class="form-control" placeholder="Enter site quantity" oninput="syncGlassPlantSiteExpFields()">
                            <div class="mt-2" id="pu_site_exp_wrap" style="display:none;">
                                <label class="form-label fw-bold small" for="pu_site_exp_date">Glass expected delivery date Site <span class="text-danger">*</span></label>
                                <input type="date" name="site_exp_date" id="pu_site_exp_date" class="form-control" min="1900-01-01" max="9999-12-31">
                            </div>
                        </div>
                    </div>
                </div>
                <div id="pu_glass_order_fields" style="display:none;">
                    <div class="row g-3">
                        <div id="pu_go_plant_col" class="col-md-6">
                            <div id="pu_go_plant_heading" class="fw-bold small text-primary mb-2" style="display:none;">Plant Glass Order Details</div>
                            <div id="pu_go_plant_date_slot"></div>
                            <div class="mb-3">
                                <label class="form-label fw-bold small d-flex justify-content-between align-items-center">
                                    <span id="pu_go_vendor_label">Plant Glass Vendor</span>
                                    <a href="#" class="text-primary small fw-normal ms-1 text-decoration-none" id="pu_quick_vendor_btn" onclick="quickAddGlassVendor();return false;"><i class="bi bi-plus-circle"></i> Add</a>
                                </label>
                                <select name="vendor_id" id="pu_vendor_id" class="form-select js-select2-vendor" data-placeholder="Select glass vendor">
                                    <option value="">Select glass vendor</option>
                                </select>
                                <div id="pu_quick_vendor_box" class="border rounded bg-light p-2 mt-2" style="display:none;">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="fw-bold small text-primary">New Glass Vendor</span>
                                        <button type="button" class="btn-close btn-sm" aria-label="Close" onclick="toggleQuickGlassVendor(false)"></button>
                                    </div>
                                    <div class="row g-2">
                                        <div class="col-12">
                                            <input type="text" id="qv_vendor_name" class="form-control form-control-sm" maxlength="150" placeholder="Vendor Name *">
                                        </div>
                                        <div class="col-6">
                                            <input type="text" id="qv_contact_person" class="form-control form-control-sm" maxlength="150" placeholder="Contact Person">
                                        </div>
                                        <div class="col-6">
                                            <input type="text" id="qv_phone" class="form-control form-control-sm" maxlength="30" placeholder="Phone / Mobile">
                                        </div>
                                        <div class="col-12">
                                            <textarea id="qv_address" class="form-control form-control-sm" rows="2" placeholder="Address"></textarea>
                                        </div>
                                        <div class="col-12 d-flex justify-content-end gap-2">
                                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleQuickGlassVendor(false)">Cancel</button>
                                            <button type="button" class="btn btn-sm btn-primary" id="qv_save_btn" onclick="saveQuickGlassVendor()">Save Vendor</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold small" id="pu_go_est_label">Plant Glass Estimation No.</label>
                                <input type="text" name="estimation_no" id="pu_estimation_no" class="form-control" maxlength="120" placeholder="Enter estimation number">
                            </div>
                        </div>
                        <div id="pu_go_site_section" class="col-md-6 border-start" style="display:none;">
                            <div class="fw-bold small text-primary mb-2">Site Glass Order Details</div>
                            <div class="mb-3">
                                <label class="form-label fw-bold small" for="pu_site_order_date">Site Glass Order Date</label>
                                <input type="date" name="site_order_date" id="pu_site_order_date" class="form-control" min="1900-01-01" max="9999-12-31">
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold small" for="pu_site_vendor_id" id="pu_go_site_vendor_label">Site Glass Vendor</label>
                                <select name="site_vendor_id" id="pu_site_vendor_id" class="form-select js-select2-vendor" data-placeholder="Select glass vendor">
                                    <option value="">Select glass vendor</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-bold small" for="pu_site_estimation_no" id="pu_go_site_est_label">Site Glass Estimation No.</label>
                                <input type="text" name="site_estimation_no" id="pu_site_estimation_no" class="form-control" maxlength="120" placeholder="Enter estimation number">
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Save Status</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
const PLANNING_STATUSES = <?= $planningStatusesJson ?: '{}' ?>;
const PLANNING_LABELS = <?= json_encode($planningColumns, JSON_UNESCAPED_UNICODE) ?>;
const PLANNING_OWNERS = <?= json_encode($planningStageOwners ?? ($planOwners ?? []), JSON_UNESCAPED_UNICODE) ?>;
const QC_PRIOR_TYPES = <?= json_encode($qcPriorTypes ?? [], JSON_UNESCAPED_UNICODE) ?>;
const PLANNING_LIVE_URL = '<?= BASE_URL ?>pages/production.php?ajax=planning_live';
const CURRENT_USER_ID = <?= (int) $currentUserId ?>;
const IS_ADMIN_VIEW = <?= $isAdminView ? 'true' : 'false' ?>;
const IS_ADMIN_ROLE = <?= $isAdminRole ? 'true' : 'false' ?>;
const IS_SUPER_ADMIN = <?= $isSuperAdmin ? 'true' : 'false' ?>;
const FPA_GATE_STAGES = <?= json_encode(array_values($fpaGateStages)) ?>;
const IS_GAUTAM_USER = <?= $isGautamUser ? 'true' : 'false' ?>;
const FPA_HOLD_MSG = 'Final Production Approval is on Hold. You cannot update entries.';
const CAN_CLEAR_PLANNING = <?= !empty($canClearPlanningEntry) ? 'true' : 'false' ?>;
window.CURRENT_WORK_FILTER = <?= json_encode($filterWork, JSON_UNESCAPED_UNICODE) ?>;

/** Expand / collapse project card (admin + users). */
function setProdOrderCardOpen(card, open) {
    if (!card) return;
    open = !!open;
    card.classList.toggle('is-expanded', open);
    card.classList.toggle('is-collapsed', !open);
    const head = card.querySelector('[data-role="order-toggle"]');
    if (head) head.setAttribute('aria-expanded', open ? 'true' : 'false');
    try {
        const id = card.getAttribute('data-order-id') || '';
        if (id) {
            if (open) {
                sessionStorage.setItem('prod_card_open_' + id, '1');
                sessionStorage.removeItem('prod_card_closed_' + id);
            } else {
                sessionStorage.removeItem('prod_card_open_' + id);
                sessionStorage.setItem('prod_card_closed_' + id, '1');
            }
        }
    } catch (e) {}
}

function toggleProdOrderCard(card, forceOpen) {
    if (!card) return;
    const willOpen = typeof forceOpen === 'boolean'
        ? forceOpen
        : !card.classList.contains('is-expanded');
    setProdOrderCardOpen(card, willOpen);
}

document.addEventListener('click', function (e) {
    const head = e.target.closest('.prod-order-head[data-role="order-toggle"]');
    if (!head) return;
    // Skip Edit / Delete / Add-sub / expand button (button has its own onclick)
    if (e.target.closest('[data-no-toggle="1"]')) return;
    e.preventDefault();
    toggleProdOrderCard(head.closest('.prod-order-card'));
});
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const head = e.target.closest('.prod-order-head[data-role="order-toggle"]');
    if (!head) return;
    if (e.target.closest('[data-no-toggle="1"]')) return;
    e.preventDefault();
    toggleProdOrderCard(head.closest('.prod-order-card'));
});
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.prod-order-card[data-order-id]').forEach(function (card) {
        if (card.classList.contains('prod-sc-brief')) return;
        const id = card.getAttribute('data-order-id') || '';
        if (!id) return;
        try {
            if (sessionStorage.getItem('prod_card_closed_' + id) === '1') {
                setProdOrderCardOpen(card, false);
            } else if (sessionStorage.getItem('prod_card_open_' + id) === '1') {
                setProdOrderCardOpen(card, true);
            }
        } catch (e) {}
    });
});

function dayWord(n) {
    n = Math.abs(Number(n) || 0);
    return n + ' ' + (n === 1 ? 'day' : 'days');
}

function ymdToUtcMs(ymd) {
    if (!ymd) return null;
    const m = String(ymd).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (!m) return null;
    return Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
}

function computeDispatchTiming(plannedYmd, actualYmd) {
    const plannedMs = ymdToUtcMs(plannedYmd);
    if (plannedMs == null) return null;
    const actualMs = ymdToUtcMs(actualYmd);
    if (actualMs != null) {
        const diff = Math.round((actualMs - plannedMs) / 86400000);
        if (diff < 0) return { label: 'Early ' + dayWord(diff), tone: 'early' };
        if (diff > 0) return { label: 'Late ' + dayWord(diff), tone: 'late' };
        return { label: 'On time', tone: 'ontime' };
    }
    const now = new Date();
    const todayMs = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());
    const diff = Math.round((plannedMs - todayMs) / 86400000);
    if (diff > 0) return { label: 'Due in ' + dayWord(diff), tone: 'due' };
    if (diff < 0) return { label: 'Overdue ' + dayWord(diff), tone: 'overdue' };
    return { label: 'Due today', tone: 'due' };
}

function applyDispatchTimingBadge(orderCard, plannedYmd, actualYmd) {
    if (!IS_ADMIN_VIEW || !orderCard) return;
    const badge = orderCard.querySelector('[data-role="dispatch-timing"]');
    if (!badge) return;
    const planned = plannedYmd != null ? plannedYmd : (orderCard.getAttribute('data-planned-dispatch') || '');
    const actual = actualYmd != null ? actualYmd : (orderCard.getAttribute('data-actual-dispatch') || '');
    if (plannedYmd != null) orderCard.setAttribute('data-planned-dispatch', planned || '');
    if (actualYmd != null) orderCard.setAttribute('data-actual-dispatch', actual || '');
    const timing = computeDispatchTiming(planned || '', actual || '');
    badge.className = 'prod-dispatch-timing';
    if (!timing) {
        badge.textContent = '';
        badge.hidden = true;
        return;
    }
    badge.textContent = timing.label;
    badge.classList.add('is-' + timing.tone);
    badge.hidden = false;
}

async function saveOrderRemark(orderId, btn) {
    const wrap = document.querySelector('[data-role="order-remark-wrap"][data-order-id="' + orderId + '"]');
    const ta = wrap ? wrap.querySelector('[data-role="order-remark"]') : null;
    if (!ta) return;
    const text = (ta.value || '').trim();
    if (!text) {
        if (typeof showToast === 'function') showToast('Remark is required.', 'error', 2500);
        else alert('Remark is required.');
        return;
    }
    if (btn) btn.disabled = true;
    try {
        const fd = new FormData();
        fd.set('action', 'save_order_remark');
        fd.set('ajax', '1');
        fd.set('order_id', String(orderId));
        fd.set('remark', text);
        const res = await fetch(window.location.href, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Update failed.');
        const list = wrap.querySelector('[data-role="order-remark-list"]');
        const empty = wrap.querySelector('[data-role="order-remark-empty"]');
        if (empty) empty.remove();
        const r = data.remark || {};
        if (list) {
            const item = document.createElement('div');
            item.className = 'prod-order-remark-item';
            item.setAttribute('data-remark-id', String(r.id || ''));
            const meta = document.createElement('div');
            meta.className = 'prod-order-remark-meta';
            const byEl = document.createElement('strong');
            byEl.textContent = r.by || 'User';
            const atEl = document.createElement('span');
            atEl.textContent = r.at || '';
            meta.appendChild(byEl);
            meta.appendChild(atEl);
            const textEl = document.createElement('div');
            textEl.className = 'prod-order-remark-text';
            textEl.textContent = r.remark || text;
            item.appendChild(meta);
            item.appendChild(textEl);
            list.prepend(item);
        }
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard) {
            const sepEl = orderCard.querySelector('[data-role="head-remark-sep"]');
            const rmHeadEl = orderCard.querySelector('[data-role="head-remark"]');
            if (sepEl) sepEl.style.display = '';
            if (rmHeadEl) {
                const items = list ? Array.from(list.querySelectorAll('.prod-order-remark-item')) : [];
                if (items.length) {
                    const parts = items.map(it => {
                        const byTxt = it.querySelector('.prod-order-remark-meta strong')?.textContent || 'User';
                        const rmTxt = it.querySelector('.prod-order-remark-text')?.textContent || '';
                        return '<strong>' + escHtml(byTxt) + ':</strong> ' + escHtml(rmTxt);
                    });
                    rmHeadEl.innerHTML = 'Remark ' + parts.join(' <span class="text-muted">|</span> ');
                } else {
                    rmHeadEl.innerHTML = 'Remark <strong>' + escHtml(r.by || 'User') + ':</strong> ' + escHtml(r.remark || text);
                }
            }
        }
        ta.value = '';
        if (typeof showToast === 'function') showToast(data.msg || 'Remark added.', 'success', 2000);
    } catch (err) {
        if (typeof showToast === 'function') showToast(err.message || 'Update failed', 'error', 3000);
        else alert(err.message || 'Update failed.');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function saveOrderSchedule(orderId, btn) {
    const wrap = btn ? btn.closest('[data-role="schedule-wrap"]') : null;
    if (!wrap) return;
    const shade = wrap.querySelector('[data-role="schedule-shade"]');
    const start = wrap.querySelector('[data-role="schedule-start"]');
    const end = wrap.querySelector('[data-role="schedule-end"]');
    const fd = new FormData();
    fd.append('action', 'update_order_schedule');
    fd.append('ajax', '1');
    fd.append('order_id', String(orderId));
    fd.append('coating_shade_id', shade ? shade.value : '');
    fd.append('start_date', start ? start.value : '');
    fd.append('dispatch_date', end ? end.value : '');
    if (btn) btn.disabled = true;
    try {
        const res = await fetch(window.location.pathname, {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        const data = await res.json();
        if (!data || !data.ok) {
            alert((data && data.msg) ? data.msg : 'Save failed.');
            return;
        }
        if (btn) {
            const old = btn.textContent;
            btn.textContent = 'Saved';
            setTimeout(function () { btn.textContent = old || 'Save'; }, 1200);
        }
    } catch (err) {
        alert('Save failed.');
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function toggleSiteClearance(el) {
    if (!el) return;
    const orderId = Number(el.getAttribute('data-order-id') || 0);
    const checked = !!el.checked;
    const label = el.closest('[data-role="site-clearance-wrap"]')?.querySelector('[data-role="site-clearance-label"]');
    el.disabled = true;
    try {
        const fd = new FormData();
        fd.set('action', 'toggle_site_clearance');
        fd.set('ajax', '1');
        fd.set('order_id', String(orderId));
        fd.set('site_clearance', checked ? '1' : '0');
        const res = await fetch(window.location.href, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Update failed.');
        if (label) {
            label.textContent = Number(data.site_clearance) === 1 ? 'Yes' : 'No';
            label.classList.toggle('text-success', Number(data.site_clearance) === 1);
            label.classList.toggle('text-muted', Number(data.site_clearance) !== 1);
        }
        // Site Clearance Pending list: remove card once cleared — only when filter is No (pending)
        if (Number(data.site_clearance) === 1) {
            const params = new URLSearchParams(window.location.search || '');
            if (String(params.get('site_clearance') || '').toLowerCase() === 'pending') {
                const scFilter = String(params.get('clearance') || 'No').toLowerCase();
                if (scFilter === 'no' || scFilter === '') {
                    const card = el.closest('article.prod-order-card');
                    if (card) card.remove();
                }
            }
        }
        if (typeof showToast === 'function') showToast(data.msg || 'Updated', 'success', 2000);
    } catch (err) {
        el.checked = !checked;
        if (typeof showToast === 'function') showToast(err.message || 'Update failed', 'error', 3000);
        else alert(err.message || 'Update failed.');
    } finally {
        el.disabled = false;
    }
}
let GLASS_VENDORS = <?= $glassVendorsJson ?: '[]' ?>;
let planningLiveTick = 0;

function glassTypeSideLocksFromCard(orderId) {
    const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
    const orderedPlant = Number(orderCard ? (orderCard.getAttribute('data-gt-plant-qty') || 0) : 0);
    const orderedSite = Number(orderCard ? (orderCard.getAttribute('data-gt-site-qty') || 0) : 0);
    const statusRow = {
        plant_status_id_raw: orderCard ? (orderCard.getAttribute('data-go-plant-status-raw') || 0) : 0,
        site_status_id_raw: orderCard ? (orderCard.getAttribute('data-go-site-status-raw') || 0) : 0,
        plant_status_name: orderCard ? (orderCard.getAttribute('data-go-plant-status-name') || '') : '',
        site_status_name: orderCard ? (orderCard.getAttribute('data-go-site-status-name') || '') : '',
        status_name: orderCard ? (orderCard.getAttribute('data-go-status-name') || '') : ''
    };
    return {
        plant: glassOrderSideNeeded(orderedPlant, orderedSite, 'plant') && glassOrderSideStatusName('plant', statusRow, orderedPlant, orderedSite) !== '',
        site: glassOrderSideNeeded(orderedPlant, orderedSite, 'site') && glassOrderSideStatusName('site', statusRow, orderedPlant, orderedSite) !== ''
    };
}

function glassTypeOrderedLockMessage(locks) {
    const plant = !!(locks && locks.plant);
    const site = !!(locks && locks.site);
    if (plant && site) return 'Glass Ordered is done. Order Qty cannot be updated.';
    if (plant) return 'Plant Glass Ordered is done. Plant Order Qty cannot be updated.';
    if (site) return 'Site Glass Ordered is done. Site Order Qty cannot be updated.';
    return 'Glass Ordered is done. Order Qty cannot be updated.';
}

function setGlassTypeSideLock(side, locked) {
    const qtyEl = document.getElementById(side === 'site' ? 'pu_site_qty' : 'pu_plant_qty');
    const expEl = document.getElementById(side === 'site' ? 'pu_site_exp_date' : 'pu_plant_exp_date');
    const msg = glassTypeOrderedLockMessage(side === 'site' ? { site: true } : { plant: true });
    [qtyEl, expEl].forEach(function (el) {
        if (!el) return;
        el.readOnly = !!locked;
        el.classList.toggle('bg-light', !!locked);
        el.title = locked ? msg : '';
    });
}

function syncGlassPlantSiteExpFields(opts) {
    const clearHidden = !(opts && opts.keepHiddenValues);
    const type = document.getElementById('pu_planning_type')?.value || '';
    // Glass received uses plant/site qty only — no exp dates
    if (type === 'glass_received') {
        const plantExpWrap = document.getElementById('pu_plant_exp_wrap');
        const siteExpWrap = document.getElementById('pu_site_exp_wrap');
        const plantExpEl = document.getElementById('pu_plant_exp_date');
        const siteExpEl = document.getElementById('pu_site_exp_date');
        if (plantExpWrap) plantExpWrap.style.display = 'none';
        if (siteExpWrap) siteExpWrap.style.display = 'none';
        if (plantExpEl) { plantExpEl.required = false; if (clearHidden) plantExpEl.value = ''; }
        if (siteExpEl) { siteExpEl.required = false; if (clearHidden) siteExpEl.value = ''; }
        return;
    }
    const plantEl = document.getElementById('pu_plant_qty');
    const siteEl = document.getElementById('pu_site_qty');
    const plantExpWrap = document.getElementById('pu_plant_exp_wrap');
    const siteExpWrap = document.getElementById('pu_site_exp_wrap');
    const plantExpEl = document.getElementById('pu_plant_exp_date');
    const siteExpEl = document.getElementById('pu_site_exp_date');
    const plantQty = plantEl && String(plantEl.value || '').trim() !== '' ? Number(plantEl.value) : 0;
    const siteQty = siteEl && String(siteEl.value || '').trim() !== '' ? Number(siteEl.value) : 0;
    const showPlantExp = Number.isFinite(plantQty) && plantQty > 0;
    const showSiteExp = Number.isFinite(siteQty) && siteQty > 0;
    if (plantExpWrap) plantExpWrap.style.display = showPlantExp ? '' : 'none';
    if (siteExpWrap) siteExpWrap.style.display = showSiteExp ? '' : 'none';
    if (plantExpEl) {
        plantExpEl.required = showPlantExp;
        if (!showPlantExp && clearHidden) plantExpEl.value = '';
    }
    if (siteExpEl) {
        siteExpEl.required = showSiteExp;
        if (!showSiteExp && clearHidden) siteExpEl.value = '';
    }
}

function syncInstallPendingSide(side) {
    const clientEl = document.getElementById('pu_pending_client');
    const ownEl = document.getElementById('pu_pending_own');
    const hiddenEl = document.getElementById('pu_pending_side');
    if (!clientEl || !ownEl || !hiddenEl) return;
    if (side === 'client') {
        clientEl.checked = true;
        ownEl.checked = false;
        hiddenEl.value = 'client';
    } else if (side === 'own') {
        ownEl.checked = true;
        clientEl.checked = false;
        hiddenEl.value = 'own';
    } else {
        clientEl.checked = false;
        ownEl.checked = false;
        hiddenEl.value = '';
    }
}

function setInstallLiftSelect(el, value) {
    if (!el) return;
    el.value = value;
    if (window.jQuery && jQuery.fn.select2 && jQuery(el).hasClass('js-select2')) {
        try { jQuery(el).val(value).trigger('change.select2'); } catch (e) {}
    }
}

function syncInstallationPending() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    const fmWrap = document.getElementById('pu_fm_pending_wrap');
    const winEl = document.getElementById('pu_window_qty');
    const pendShow = document.getElementById('pu_install_pending_qty');
    const installQtyEl = document.getElementById('pu_install_completed_qty');
    const fmQtyEl = document.getElementById('pu_measured_qty');
    const pendSideWrap = document.getElementById('pu_pending_side_wrap');
    const frameLiftEl = document.getElementById('pu_frame_lifting');
    const glassLiftEl = document.getElementById('pu_glass_lifting');
    const wq = Number(winEl?.value || 0);
    // Completed QTY cannot exceed total windows
    if (type === 'installation' && installQtyEl && wq > 0) {
        installQtyEl.max = String(wq);
        const raw = String(installQtyEl.value || '').trim();
        if (raw !== '') {
            const n = Number(raw);
            if (Number.isFinite(n) && n > wq) {
                installQtyEl.value = String(wq);
                if (typeof showToast === 'function') {
                    showToast('Completed quantity cannot exceed total windows (' + wq + ').', 'warning', 3000);
                }
            }
        }
    }
    const cq = Number((type === 'installation' ? installQtyEl : fmQtyEl)?.value || 0);
    const pending = Math.max(0, wq - cq);

    if (type === 'installation' && pendShow) {
        pendShow.value = String(pending);
    }
    // Full completed qty → Frame/Glass auto Complete; if reduced back to pending > 0, restore previous value
    if (type === 'installation' && wq > 0 && pending === 0 && String(installQtyEl?.value || '') !== '') {
        if (frameLiftEl && frameLiftEl.dataset.autoComplete !== '1') {
            frameLiftEl.dataset.prevVal = frameLiftEl.value || '';
            frameLiftEl.dataset.autoComplete = '1';
        }
        if (glassLiftEl && glassLiftEl.dataset.autoComplete !== '1') {
            glassLiftEl.dataset.prevVal = glassLiftEl.value || '';
            glassLiftEl.dataset.autoComplete = '1';
        }
        setInstallLiftSelect(frameLiftEl, 'Complete');
        setInstallLiftSelect(glassLiftEl, 'Complete');
    } else if (type === 'installation' && pending > 0) {
        if (frameLiftEl && frameLiftEl.dataset.autoComplete === '1') {
            setInstallLiftSelect(frameLiftEl, frameLiftEl.dataset.prevVal || 'Pending');
            frameLiftEl.dataset.autoComplete = '';
        }
        if (glassLiftEl && glassLiftEl.dataset.autoComplete === '1') {
            setInstallLiftSelect(glassLiftEl, glassLiftEl.dataset.prevVal || 'Pending');
            glassLiftEl.dataset.autoComplete = '';
        }
    }
    if (pendSideWrap) {
        if (type === 'installation') {
            pendSideWrap.style.display = '';
        } else {
            pendSideWrap.style.display = 'none';
        }
    }

    // Final Measurement + Partial → live pending under qty
    if (fmWrap) {
        let showFm = false;
        if (type === 'final_measurement') {
            showFm = (getSelectedPlanningStatusName() === 'partial');
        }
        if (showFm) {
            fmWrap.style.display = '';
            const fmWin = document.getElementById('pu_fm_window_qty');
            const fmMeas = document.getElementById('pu_fm_measured_qty');
            const fmPend = document.getElementById('pu_fm_pending_qty');
            if (fmWin) fmWin.textContent = String(wq);
            if (fmMeas) fmMeas.textContent = String(cq);
            if (fmPend) fmPend.textContent = String(pending);
        } else {
            fmWrap.style.display = 'none';
        }
    }
}

function fillGlassVendorSelect(selectedId, selectedSiteId) {
    ['pu_vendor_id', 'pu_site_vendor_id'].forEach(function (elId, idx) {
        const sel = document.getElementById(elId);
        if (!sel) return;
        const curVal = idx === 0
            ? (selectedId !== undefined ? selectedId : Number(sel.value || 0))
            : (selectedSiteId !== undefined ? selectedSiteId : Number(sel.value || 0));
        sel.innerHTML = '<option value="">Select vendor</option>';
        (GLASS_VENDORS || []).forEach(v => {
            const opt = document.createElement('option');
            opt.value = String(v.id);
            opt.textContent = v.vendor_name;
            sel.appendChild(opt);
        });
        if (curVal > 0) sel.value = String(curVal);
    });
}

function toggleQuickGlassVendor(show) {
    const box = document.getElementById('pu_quick_vendor_box');
    if (!box) return;
    if (show) {
        box.style.display = '';
        const nameEl = document.getElementById('qv_vendor_name');
        if (nameEl) nameEl.focus();
    } else {
        box.style.display = 'none';
        ['qv_vendor_name', 'qv_contact_person', 'qv_phone', 'qv_address'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
    }
}

function quickAddGlassVendor() {
    const box = document.getElementById('pu_quick_vendor_box');
    const isVisible = box && box.style.display !== 'none';
    toggleQuickGlassVendor(!isVisible);
}

async function saveQuickGlassVendor() {
    const nameEl = document.getElementById('qv_vendor_name');
    const cpEl = document.getElementById('qv_contact_person');
    const phoneEl = document.getElementById('qv_phone');
    const addrEl = document.getElementById('qv_address');
    const saveBtn = document.getElementById('qv_save_btn');

    const trimmed = String(nameEl ? nameEl.value : '').trim();
    if (!trimmed) {
        alert('Vendor name is required.');
        if (nameEl) nameEl.focus();
        return;
    }

    if (saveBtn) saveBtn.disabled = true;
    try {
        const body = new URLSearchParams();
        body.set('action', 'quick_glass_vendor');
        body.set('vendor_name', trimmed);
        body.set('contact_person', String(cpEl ? cpEl.value : '').trim());
        body.set('phone', String(phoneEl ? phoneEl.value : '').trim());
        body.set('address', String(addrEl ? addrEl.value : '').trim());
        body.set('ajax', '1');
        const res = await fetch('<?= BASE_URL ?>pages/production.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        });
        const data = await res.json();
        if (!data || !data.ok) {
            alert((data && data.msg) || 'Could not add vendor.');
            return;
        }
        const exists = (GLASS_VENDORS || []).some(v => Number(v.id) === Number(data.id));
        if (!exists) {
            GLASS_VENDORS = [...(GLASS_VENDORS || []), { id: data.id, vendor_name: data.vendor_name }];
            GLASS_VENDORS.sort((a, b) => String(a.vendor_name).localeCompare(String(b.vendor_name)));
        }
        fillGlassVendorSelect(Number(data.id));
        if (window.jQuery && jQuery.fn.select2) {
            jQuery('#pu_vendor_id, #pu_site_vendor_id').each(function () {
                const $v = jQuery(this);
                if ($v.hasClass('select2-hidden-accessible')) $v.trigger('change');
            });
        }
        toggleQuickGlassVendor(false);
    } catch (e) {
        alert('Could not add vendor.');
    } finally {
        if (saveBtn) saveBtn.disabled = false;
    }
}

function getVisibleOrderIds() {
    return Array.from(document.querySelectorAll('.prod-order-card[data-order-id]'))
        .map(el => Number(el.getAttribute('data-order-id') || 0))
        .filter(id => id > 0);
}

function escHtml(str) {
    return String((str === null || str === undefined) ? '' : str).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function glassOrderSideNeeded(orderedPlant, orderedSite, side) {
    orderedPlant = Number(orderedPlant || 0);
    orderedSite = Number(orderedSite || 0);
    if (side === 'site') return orderedSite > 0;
    return orderedPlant > 0 || orderedSite <= 0;
}

function glassOrderSideStatusName(side, row, orderedPlant, orderedSite) {
    const plantRaw = Number((row && row.plant_status_id_raw) || 0);
    const siteRaw = Number((row && row.site_status_id_raw) || 0);
    const plantName = String((row && row.plant_status_name) || '').trim();
    const siteName = String((row && row.site_status_name) || '').trim();
    let shared = String((row && (row.status_name || row.status)) || '').trim();
    if (shared.toLowerCase() === 'not set') shared = '';
    if (side === 'plant') {
        if (plantRaw > 0 && plantName) return plantName;
        if (plantName && glassOrderSideNeeded(orderedPlant, orderedSite, 'plant') && plantRaw <= 0 && siteRaw <= 0) return plantName;
        if (plantRaw <= 0 && siteRaw <= 0 && glassOrderSideNeeded(orderedPlant, orderedSite, 'plant')) return shared;
        return '';
    }
    if (siteRaw > 0 && siteName) return siteName;
    if (siteRaw <= 0 && glassOrderSideNeeded(orderedPlant, orderedSite, 'site')) {
        if (!glassOrderSideNeeded(orderedPlant, orderedSite, 'plant')) return shared || plantName;
        if (plantRaw <= 0) return shared;
    }
    return '';
}

function glassOrderSideHeadLabel(side, statusName, entered) {
    return side === 'site' ? 'Site Glass Ordered' : 'Plant Glass Ordered';
}

function syncGlassOrderHeadChips(orderCard, row) {
    if (!orderCard) return;
    const goRow = !!(row && row.planning_type === 'glass_order');
    const orderedPlant = Number(goRow && row.ordered_plant_qty != null ? row.ordered_plant_qty : (orderCard.getAttribute('data-gt-plant-qty') || 0));
    const orderedSite = Number(goRow && row.ordered_site_qty != null ? row.ordered_site_qty : (orderCard.getAttribute('data-gt-site-qty') || 0));
    if (goRow && !row.cleared) {
        orderCard.setAttribute('data-go-plant-status-raw', String(row.plant_status_id_raw || 0));
        orderCard.setAttribute('data-go-site-status-raw', String(row.site_status_id_raw || 0));
        orderCard.setAttribute('data-go-plant-status-name', String(row.plant_status_name || ''));
        orderCard.setAttribute('data-go-site-status-name', String(row.site_status_name || ''));
        orderCard.setAttribute('data-go-status-name', String(row.status_name || ''));
    }
    if (goRow && row.cleared) {
        orderCard.setAttribute('data-go-plant-status-raw', '0');
        orderCard.setAttribute('data-go-site-status-raw', '0');
        orderCard.setAttribute('data-go-plant-status-name', '');
        orderCard.setAttribute('data-go-site-status-name', '');
        orderCard.setAttribute('data-go-status-name', '');
    }
    const statusRow = goRow ? row : {
        plant_status_id_raw: orderCard.getAttribute('data-go-plant-status-raw') || 0,
        site_status_id_raw: orderCard.getAttribute('data-go-site-status-raw') || 0,
        plant_status_name: orderCard.getAttribute('data-go-plant-status-name') || '',
        site_status_name: orderCard.getAttribute('data-go-site-status-name') || '',
        status_name: orderCard.getAttribute('data-go-status-name') || ''
    };
    const hideForDispatch = typeof IS_ADMIN_VIEW !== 'undefined' && IS_ADMIN_VIEW && orderCard.getAttribute('data-dispatch-head-focus') === '1';
    [['plant', 'glass_order_plant', 'glass_received_plant'], ['site', 'glass_order_site', 'glass_received_site']].forEach(function (side) {
        const chip = orderCard.querySelector('.prod-head-check[data-check-type="' + side[1] + '"]');
        if (!chip) return;
        const statusName = glassOrderSideStatusName(side[0], statusRow, orderedPlant, orderedSite);
        const entered = !(goRow && row.cleared) && glassOrderSideNeeded(orderedPlant, orderedSite, side[0]) && statusName !== '';
        const receivedOn = !!orderCard.querySelector('.prod-head-check[data-check-type="' + side[2] + '"].is-on');
        const label = glassOrderSideHeadLabel(side[0], statusName, entered);
        const span = chip.querySelector('span');
        const cb = chip.querySelector('input[type="checkbox"]');
        if (span) span.textContent = label;
        chip.title = label;
        if (cb) cb.checked = entered;
        chip.classList.toggle('is-on', entered);
        chip.classList.toggle('is-off', !entered);
        chip.style.display = 'none';
    });
    const goSet = !!orderCard.querySelector('.prod-head-check[data-check-type="glass_order_plant"].is-on, .prod-head-check[data-check-type="glass_order_site"].is-on');
    if (typeof IS_ADMIN_VIEW !== 'undefined' && IS_ADMIN_VIEW && goSet) {
        ['glass_order_intimation', 'glass_order_hold', 'glass_order_na', 'glass_order_customer_scope'].forEach(function (t) {
            const el = orderCard.querySelector('.prod-head-check[data-check-type="' + t + '"]');
            if (el) el.style.display = 'none';
        });
    }
    syncQtyIntimatedHeadChips(orderCard, goRow ? row : null);
}

function glassOrderStatusRowFromCard(orderCard, row) {
    if (row && row.planning_type === 'glass_order') return row;
    return {
        plant_status_id_raw: orderCard.getAttribute('data-go-plant-status-raw') || 0,
        site_status_id_raw: orderCard.getAttribute('data-go-site-status-raw') || 0,
        plant_status_name: orderCard.getAttribute('data-go-plant-status-name') || '',
        site_status_name: orderCard.getAttribute('data-go-site-status-name') || '',
        status_name: orderCard.getAttribute('data-go-status-name') || ''
    };
}

function syncQtyIntimatedHeadChips(orderCard, row) {
    if (!orderCard) return;
    const gtRow = !!(row && row.planning_type === 'glass_type_plant_site');
    const orderedPlant = gtRow && row.cleared ? 0 : Number(gtRow && row.plant_qty != null && row.plant_qty !== '' ? row.plant_qty : (orderCard.getAttribute('data-gt-plant-qty') || 0));
    const orderedSite = gtRow && row.cleared ? 0 : Number(gtRow && row.site_qty != null && row.site_qty !== '' ? row.site_qty : (orderCard.getAttribute('data-gt-site-qty') || 0));
    const statusRow = glassOrderStatusRowFromCard(orderCard, row);
    const goCleared = !!(row && row.planning_type === 'glass_order' && row.cleared);
    const plantOrdered = !goCleared && glassOrderSideNeeded(orderedPlant, orderedSite, 'plant') && glassOrderSideStatusName('plant', statusRow, orderedPlant, orderedSite) !== '';
    const siteOrdered = !goCleared && glassOrderSideNeeded(orderedPlant, orderedSite, 'site') && glassOrderSideStatusName('site', statusRow, orderedPlant, orderedSite) !== '';
    const hideForDispatch = typeof IS_ADMIN_VIEW !== 'undefined' && IS_ADMIN_VIEW && orderCard.getAttribute('data-dispatch-head-focus') === '1';
    const plantReceivedOn = !!orderCard.querySelector('.prod-head-check[data-check-type="glass_received_plant"].is-on');
    const siteReceivedOn = !!orderCard.querySelector('.prod-head-check[data-check-type="glass_received_site"].is-on');
    const pInt = orderCard.querySelector('.prod-head-check[data-check-type="glass_type_plant_intimated"]');
    if (pInt) {
        const pOn = orderedPlant > 0;
        pInt.classList.toggle('is-on', pOn);
        pInt.classList.toggle('is-off', !pOn);
        const pcb = pInt.querySelector('input[type="checkbox"]');
        if (pcb) pcb.checked = pOn;
        pInt.title = 'Plant qty intimated (' + orderedPlant + ')';
        pInt.style.display = (pOn && !hideForDispatch && !plantReceivedOn && !plantOrdered) ? '' : 'none';
    }
    const sInt = orderCard.querySelector('.prod-head-check[data-check-type="glass_type_site_intimated"]');
    if (sInt) {
        const sOn = orderedSite > 0;
        sInt.classList.toggle('is-on', sOn);
        sInt.classList.toggle('is-off', !sOn);
        const scb = sInt.querySelector('input[type="checkbox"]');
        if (scb) scb.checked = sOn;
        sInt.title = 'Site qty intimated (' + orderedSite + ')';
        sInt.style.display = (sOn && !hideForDispatch && !siteReceivedOn && !siteOrdered) ? '' : 'none';
    }
}

function glassReceivedSideHeadLabel(side, statusName, entered) {
    const sideName = side === 'site' ? 'Site' : 'Plant';
    const status = String(statusName || '').trim();
    if (entered && status && status.toLowerCase() !== 'not set' && status.toLowerCase().indexOf('partial') !== -1) {
        return sideName + ' Glass Partial Received';
    }
    return sideName + ' Glass Received';
}

function glassReceivedSideEntered(rawStatusId, otherRawStatusId, combinedSet, sideOrdered) {
    if (!sideOrdered) return false;
    if (Number(rawStatusId || 0) > 0) return true;
    return !!combinedSet && Number(otherRawStatusId || 0) <= 0;
}

function syncGlassReceivedHeadChips(orderCard, row) {
    if (!orderCard) return;
    const gtRow = !!(row && row.planning_type === 'glass_type_plant_site');
    const orderedPlant = Number(gtRow && row.plant_qty != null && row.plant_qty !== '' ? row.plant_qty : (row && row.ordered_plant_qty != null ? row.ordered_plant_qty : (orderCard.getAttribute('data-gt-plant-qty') || 0)));
    const orderedSite = Number(gtRow && row.site_qty != null && row.site_qty !== '' ? row.site_qty : (row && row.ordered_site_qty != null ? row.ordered_site_qty : (orderCard.getAttribute('data-gt-site-qty') || 0)));
    const plantRaw = Number(row && row.planning_type === 'glass_received' && row.plant_status_id_raw != null ? row.plant_status_id_raw : (row && row.planning_type === 'glass_received' && row.plant_status_id != null ? row.plant_status_id : (orderCard.getAttribute('data-gr-plant-status-raw') || 0)));
    const siteRaw = Number(row && row.planning_type === 'glass_received' && row.site_status_id_raw != null ? row.site_status_id_raw : (row && row.planning_type === 'glass_received' && row.site_status_id != null ? row.site_status_id : (orderCard.getAttribute('data-gr-site-status-raw') || 0)));
    const grRow = !!(row && row.planning_type === 'glass_received');
    const grStatus = grRow ? String(row.status_name || row.status || '').trim() : '';
    const combinedSet = grRow
        ? (!row.cleared && grStatus !== '' && grStatus.toLowerCase() !== 'not set')
        : orderCard.getAttribute('data-gr-combined-set') === '1';
    if (grRow) {
        orderCard.setAttribute('data-gr-plant-status-raw', String(row.cleared ? 0 : plantRaw));
        orderCard.setAttribute('data-gr-site-status-raw', String(row.cleared ? 0 : siteRaw));
        orderCard.setAttribute('data-gr-combined-set', combinedSet ? '1' : '0');
        if (row.cleared) {
            orderCard.setAttribute('data-gr-plant-status-name', '');
            orderCard.setAttribute('data-gr-site-status-name', '');
        }
    }
    const plantStatus = String((grRow && row.plant_status_name) || orderCard.getAttribute('data-gr-plant-status-name') || (grRow ? grStatus : '') || '');
    const siteStatus = String((grRow && row.site_status_name) || orderCard.getAttribute('data-gr-site-status-name') || (grRow ? grStatus : '') || '');
    if (grRow) {
        if (row.plant_status_name) orderCard.setAttribute('data-gr-plant-status-name', String(row.plant_status_name));
        if (row.site_status_name) orderCard.setAttribute('data-gr-site-status-name', String(row.site_status_name));
    }
    const hideForDispatch = typeof IS_ADMIN_VIEW !== 'undefined' && IS_ADMIN_VIEW && orderCard.getAttribute('data-dispatch-head-focus') === '1';
    [['plant', 'glass_received_plant', orderedPlant > 0, plantRaw, siteRaw, plantStatus], ['site', 'glass_received_site', orderedSite > 0, siteRaw, plantRaw, siteStatus]].forEach(function (side) {
        const chip = orderCard.querySelector('.prod-head-check[data-check-type="' + side[1] + '"]');
        if (!chip) return;
        const entered = side[2] && ! (grRow && row.cleared) && glassReceivedSideEntered(side[3], side[4], combinedSet, side[2]);
        const label = glassReceivedSideHeadLabel(side[0], side[5], entered);
        const span = chip.querySelector('span');
        const cb = chip.querySelector('input[type="checkbox"]');
        if (span) span.textContent = label;
        chip.title = label;
        if (cb) cb.checked = entered;
        chip.classList.toggle('is-on', entered);
        chip.classList.toggle('is-off', !entered);
        chip.style.display = (entered && !hideForDispatch) ? '' : 'none';
    });
    const plantReceivedOn = !!orderCard.querySelector('.prod-head-check[data-check-type="glass_received_plant"].is-on');
    const siteReceivedOn = !!orderCard.querySelector('.prod-head-check[data-check-type="glass_received_site"].is-on');
    if (plantReceivedOn) {
        ['glass_order_plant', 'glass_type_plant_intimated'].forEach(function (t) {
            const goLbl = orderCard.querySelector('.prod-head-check[data-check-type="' + t + '"]');
            if (goLbl) goLbl.style.display = 'none';
        });
    }
    if (siteReceivedOn) {
        ['glass_order_site', 'glass_type_site_intimated'].forEach(function (t) {
            const goLbl = orderCard.querySelector('.prod-head-check[data-check-type="' + t + '"]');
            if (goLbl) goLbl.style.display = 'none';
        });
    }
    if (plantReceivedOn || siteReceivedOn) {
        ['glass_order_intimation', 'glass_order_hold', 'glass_order_na', 'glass_order_customer_scope'].forEach(function (t) {
            const goLbl = orderCard.querySelector('.prod-head-check[data-check-type="' + t + '"]');
            if (goLbl) goLbl.style.display = 'none';
        });
    }
    syncQtyIntimatedHeadChips(orderCard, row && row.planning_type === 'glass_type_plant_site' ? row : null);
    syncGlassOrderHeadChips(orderCard, null);
}

function glassReceivedHeadLabel(statusName, orderedPlant, orderedSite, receivedPlant, receivedSite) {
    const status = String(statusName || '').trim();
    if (!status || status.toLowerCase() === 'not set') return 'Glass Receive';
    const showPlant = orderedPlant > 0 || orderedSite <= 0;
    const showSite = orderedSite > 0 || orderedPlant <= 0;
    let plantOnly = (showPlant && !showSite) || (Number(receivedPlant || 0) > 0 && Number(receivedSite || 0) <= 0);
    let siteOnly = (showSite && !showPlant) || (Number(receivedSite || 0) > 0 && Number(receivedPlant || 0) <= 0);
    if (plantOnly && siteOnly) {
        plantOnly = false;
        siteOnly = false;
    }
    const partial = status.toLowerCase() === 'partial receive';
    if (plantOnly) return partial ? 'Plant Glass Receive Partial' : 'Plant Glass Received';
    if (siteOnly) return partial ? 'Site Glass Receive Partial' : 'Site Glass Received';
    if (partial) return 'Glass Receive Partial';
    if (status.toLowerCase() === 'receive') return 'Glass Receive';
    return 'Glass Receive - ' + status;
}

function filterGlassReceivedHistorySides(raw, orderCard) {
    const text = String(raw || '').trim();
    if (!text || text === '—') return text || '—';
    const orderedPlant = Number(orderCard ? (orderCard.getAttribute('data-gt-plant-qty') || 0) : 0);
    const orderedSite = Number(orderCard ? (orderCard.getAttribute('data-gt-site-qty') || 0) : 0);
    const showPlant = orderedPlant > 0 || orderedSite <= 0;
    const showSite = orderedSite > 0 || orderedPlant <= 0;
    if (showPlant && showSite) return text;
    const kept = text.split(/\s*[|·]\s*/).map(part => String(part || '').trim()).filter(part => {
        if (!part) return false;
        if (!showPlant && /^Plant\b/i.test(part)) return false;
        if (!showSite && /^Site\b/i.test(part)) return false;
        if (/^Total\b/i.test(part)) return false;
        return true;
    });
    return kept.length ? kept.join(' | ') : '—';
}

function stripGlassReceivedPlantHistory(raw) {
    const text = String(raw || '').trim();
    if (!text || text === '—') return text || '—';
    const kept = text.split(/\s*[|·]\s*/).map(part => String(part || '').trim()).filter(part => {
        if (!part) return false;
        if (/^(?:Plant|Total)\b/i.test(part)) return false;
        if (/^QTY\s+\d+/i.test(part)) return false;
        return true;
    });
    return kept.length ? kept.join(' · ') : '—';
}

function fillGlassReceivedStatusSelect(sel, selectedId, planType) {
    if (!sel) return;
    const statuses = PLANNING_STATUSES[planType || 'glass_received'] || [];
    sel.innerHTML = '<option value="">Select status</option>';
    statuses.forEach(s => {
        const opt = document.createElement('option');
        opt.value = String(s.id);
        opt.textContent = s.status_name;
        sel.appendChild(opt);
    });
    sel.value = Number(selectedId || 0) > 0 ? String(selectedId) : '';
}

function syncGlassReceivedStatusSelect2(sel, enabled) {
    if (!sel || !window.jQuery || !jQuery.fn.select2) return;
    const $sel = jQuery(sel);
    if ($sel.hasClass('select2-hidden-accessible')) {
        $sel.select2('destroy');
    }
    if (!enabled) return;
    $sel.select2({
        theme: 'bootstrap-5',
        width: '100%',
        placeholder: sel.getAttribute('data-placeholder') || 'Select status',
        allowClear: false,
        dropdownParent: jQuery('#planningUpdateModal')
    });
    $sel.val(sel.value || null).trigger('change');
}

function parseGlassOrderHistoryLabel(raw) {
    const text = String(raw || '').trim();
    const out = {
        status: text || '—',
        plant_date: '',
        plant_vendor: '',
        plant_est: '',
        plant_qty: '',
        site_date: '',
        site_vendor: '',
        site_est: '',
        site_qty: ''
    };
    if (!text || text === '—') return out;
    const parts = text.split('|').map(p => String(p || '').trim()).filter(Boolean);
    if (!parts.length) return out;
    out.status = parts[0];
    let seenPlantDate = false;
    for (let i = 1; i < parts.length; i++) {
        const p = parts[i];
        let m;
        if ((m = p.match(/^(?:Plant\s+Date|Plant\s+Dt|Dt)\s+(.+)$/i))) { out.plant_date = m[1].trim(); seenPlantDate = true; continue; }
        if ((m = p.match(/^(?:Plant\s+Vendor)\s+(.+)$/i))) { out.plant_vendor = m[1].trim(); continue; }
        if ((m = p.match(/^(?:Plant\s+Est|Est)\s+(.+)$/i))) { out.plant_est = m[1].trim(); continue; }
        if ((m = p.match(/^Plant\s+Qty\s+(.+)$/i))) { out.plant_qty = m[1].trim(); continue; }
        if ((m = p.match(/^(?:Site\s+Date|Site\s+Dt)\s+(.+)$/i))) { out.site_date = m[1].trim(); continue; }
        if ((m = p.match(/^Site\s+Vendor\s+(.+)$/i))) { out.site_vendor = m[1].trim(); continue; }
        if ((m = p.match(/^Site\s+Est\s+(.+)$/i))) { out.site_est = m[1].trim(); continue; }
        if ((m = p.match(/^Site\s+Qty\s+(.+)$/i))) { out.site_qty = m[1].trim(); continue; }
        if ((m = p.match(/^Plant\s+(\d+)$/i))) { out.plant_qty = m[1]; continue; }
        if ((m = p.match(/^Site\s+(\d+)$/i))) { out.site_qty = m[1]; continue; }
        if ((m = p.match(/^Site\s+(.+)$/i))) { out.site_vendor = m[1].trim(); continue; }
        if ((m = p.match(/^Plant\s+(.+)$/i))) { out.plant_vendor = m[1].trim(); continue; }
        if (seenPlantDate && !out.plant_vendor) { out.plant_vendor = p; }
    }
    return out;
}

function renderGlassOrderHistoryHtml(raw) {
    const parsed = parseGlassOrderHistoryLabel(raw);
    let html = escHtml(parsed.status || '—');
    const plant = [];
    if (parsed.plant_date) plant.push('Plant Date: ' + parsed.plant_date);
    if (parsed.plant_vendor) plant.push('Plant Vendor: ' + parsed.plant_vendor);
    if (parsed.plant_est) plant.push('Plant Est: ' + parsed.plant_est);
    if (parsed.plant_qty) plant.push('Plant Qty: ' + parsed.plant_qty);
    const site = [];
    if (parsed.site_date) site.push('Site Date: ' + parsed.site_date);
    if (parsed.site_vendor) site.push('Site Vendor: ' + parsed.site_vendor);
    if (parsed.site_est) site.push('Site Est: ' + parsed.site_est);
    if (parsed.site_qty) site.push('Site Qty: ' + parsed.site_qty);
    if (plant.length) html += '<div class="prod-hist-side">' + escHtml(plant.join(' · ')) + '</div>';
    if (site.length) html += '<div class="prod-hist-side">' + escHtml(site.join(' · ')) + '</div>';
    return html;
}

function syncGlassOrderRequiredFields() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    const isGlassOrder = (type === 'glass_order');
    const star = ' <span class="text-danger">*</span>';
    const pStatusSel = document.getElementById('pu_plant_status_id');
    const sStatusSel = document.getElementById('pu_site_status_id');
    const getOptText = (sel) => {
        if (!sel || sel.disabled) return '';
        const opt = sel.options[sel.selectedIndex];
        return opt ? String(opt.textContent || '').trim().toLowerCase() : '';
    };
    const plantDone = isGlassOrder && getOptText(pStatusSel) === 'order done';
    const siteDone = isGlassOrder && getOptText(sStatusSel) === 'order done';
    const vEl = document.getElementById('pu_vendor_id');
    const eEl = document.getElementById('pu_estimation_no');
    const svEl = document.getElementById('pu_site_vendor_id');
    const seEl = document.getElementById('pu_site_estimation_no');
    if (vEl) vEl.required = plantDone && !vEl.disabled;
    if (eEl) eEl.required = plantDone && !eEl.disabled;
    if (svEl) svEl.required = siteDone && !svEl.disabled;
    if (seEl) seEl.required = siteDone && !seEl.disabled;
    const vLbl = document.getElementById('pu_go_vendor_label');
    const eLbl = document.getElementById('pu_go_est_label');
    const svLbl = document.getElementById('pu_go_site_vendor_label');
    const seLbl = document.getElementById('pu_go_site_est_label');
    if (vLbl) vLbl.innerHTML = 'Plant Glass Vendor' + (plantDone ? star : '');
    if (eLbl) eLbl.innerHTML = 'Plant Glass Estimation No.' + (plantDone ? star : '');
    if (svLbl) svLbl.innerHTML = 'Site Glass Vendor' + (siteDone ? star : '');
    if (seLbl) seLbl.innerHTML = 'Site Glass Estimation No.' + (siteDone ? star : '');
}

function getSelectedPlanningStatusName() {
    const sel = document.getElementById('pu_status_id');
    const type = document.getElementById('pu_planning_type')?.value || '';
    if (!sel) return '';
    const id = Number(sel.value || 0);
    const statuses = PLANNING_STATUSES[type] || [];
    const found = statuses.find(s => Number(s.id) === id);
    if (found) return String(found.status_name || '').trim().toLowerCase();
    const opt = sel.options[sel.selectedIndex];
    return opt ? String(opt.textContent || '').trim().toLowerCase() : '';
}

let _fmStatusFromQtyLock = false;

function findFmStatusIdByName(name) {
    const statuses = PLANNING_STATUSES.final_measurement || [];
    const hit = statuses.find(s => String(s.status_name || '').trim().toLowerCase() === name);
    return hit ? String(hit.id) : '';
}

/** Typing full Windows qty (e.g. 9) → auto Status Complete; less → Partial */
function syncFinalMeasurementStatusFromQty() {
    if (_fmStatusFromQtyLock) return;
    const type = document.getElementById('pu_planning_type')?.value || '';
    if (type !== 'final_measurement') return;
    const qtyEl = document.getElementById('pu_measured_qty');
    const winEl = document.getElementById('pu_window_qty');
    const sel = document.getElementById('pu_status_id');
    if (!qtyEl || !winEl || !sel || qtyEl.readOnly) return;

    let wq = Number(winEl.value || 0);
    if (!wq) {
        const orderId = document.getElementById('pu_order_id')?.value || '';
        const card = orderId ? document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]') : null;
        if (card) {
            wq = Number(card.getAttribute('data-window-qty') || 0);
            if (wq > 0) winEl.value = String(wq);
        }
    }
    if (wq <= 0 || String(qtyEl.value).trim() === '') {
        syncInstallationPending();
        return;
    }
    const cq = Number(qtyEl.value || 0);
    if (!Number.isFinite(cq) || cq < 0) {
        syncInstallationPending();
        return;
    }

    let targetId = '';
    if (cq >= wq) {
        targetId = findFmStatusIdByName('complete');
        qtyEl.value = String(wq);
    } else if (cq > 0) {
        targetId = findFmStatusIdByName('partial');
    }
    if (!targetId || String(sel.value) === targetId) {
        syncInstallationPending();
        return;
    }

    _fmStatusFromQtyLock = true;
    sel.value = targetId;
    if (window.jQuery && jQuery.fn.select2 && jQuery(sel).hasClass('select2-hidden-accessible')) {
        jQuery(sel).val(targetId).trigger('change');
    } else {
        sel.dispatchEvent(new Event('change', { bubbles: true }));
    }
    _fmStatusFromQtyLock = false;
    syncFinalMeasurementFields();
}

function syncFinalMeasurementFields() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    const qtyEl = document.getElementById('pu_measured_qty');
    const winEl = document.getElementById('pu_window_qty');
    if (!qtyEl || !winEl) return;
    if (type !== 'final_measurement') {
        qtyEl.readOnly = false;
        qtyEl.classList.remove('bg-light');
        return;
    }
    const name = getSelectedPlanningStatusName();
    let wq = Number(winEl.value || 0);
    if (!wq) {
        const orderId = document.getElementById('pu_order_id')?.value || '';
        const card = orderId ? document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]') : null;
        if (card) {
            wq = Number(card.getAttribute('data-window-qty') || 0);
            if (wq > 0) winEl.value = String(wq);
        }
    }
    if (name === 'complete') {
        // Complete → auto fill full Windows qty
        if (wq > 0) qtyEl.value = String(wq);
        qtyEl.readOnly = true;
        qtyEl.classList.add('bg-light');
        qtyEl.removeAttribute('max');
        qtyEl.placeholder = 'Enter measured quantity';
    } else {
        // Partial: editable qty, must stay below full Windows
        qtyEl.readOnly = false;
        qtyEl.classList.remove('bg-light');
        qtyEl.placeholder = 'Enter measured quantity';
        if (wq > 1) {
            qtyEl.max = String(wq - 1);
        } else if (wq > 0) {
            qtyEl.max = '0';
        } else {
            qtyEl.removeAttribute('max');
        }
        const cq = Number(qtyEl.value || 0);
        if (wq > 0 && cq >= wq) {
            qtyEl.value = '';
        }
    }
    syncInstallationPending();
}

function validateFinalMeasurementPartialQty() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    if (type !== 'final_measurement') return true;
    const name = getSelectedPlanningStatusName();
    if (name !== 'partial') return true;
    const qtyEl = document.getElementById('pu_measured_qty');
    const winEl = document.getElementById('pu_window_qty');
    const wq = Number(winEl?.value || 0);
    const cq = Number(qtyEl?.value || 0);
    if (!qtyEl || String(qtyEl.value).trim() === '') {
        alert('Measured window quantity is required for Partial status.');
        qtyEl?.focus();
        return false;
    }
    if (!Number.isFinite(cq) || cq <= 0) {
        alert('For Partial status, measured quantity must be greater than 0.');
        qtyEl.focus();
        return false;
    }
    if (wq > 0 && cq >= wq) {
        alert('For Partial status, measured quantity must be less than total windows (' + wq + '). Select Complete for full quantity.');
        qtyEl.focus();
        return false;
    }
    return true;
}

function syncStatusWiseDateFields() {
    const type = document.getElementById('pu_planning_type')?.value || '';
    const isDual = (type === 'final_production_size' || type === 'production_report_print' || type === 'production_report_cross_check');
    const dateWrap = document.getElementById('pu_date_wrap');
    const dateEl = document.getElementById('pu_status_date');
    const dateLabel = document.getElementById('pu_date_label');
    const sel = document.getElementById('pu_status_id');
    if (!isDual || !dateEl) return;
    const opt = sel?.options?.[sel.selectedIndex];
    const name = opt ? String(opt.textContent || '').trim().toLowerCase() : '';
    const today = new Date().toISOString().slice(0, 10);
    if (dateWrap) dateWrap.style.display = '';
    if (name === 'received') {
        if (dateLabel) dateLabel.innerHTML = 'Received Date <span class="text-danger">*</span>';
        dateEl.required = true;
        dateEl.value = dateEl.dataset.received || today;
    } else if (name === 'complete') {
        if (dateLabel) dateLabel.innerHTML = 'Complete Date <span class="text-danger">*</span>';
        dateEl.required = true;
        dateEl.value = dateEl.dataset.complete || today;
    } else {
        if (dateLabel) dateLabel.innerHTML = 'Date <span class="text-danger">*</span>';
        dateEl.required = false;
        dateEl.value = '';
    }
}

function stageOwnerName(planningType) {
    const n = PLANNING_OWNERS && PLANNING_OWNERS[planningType] ? String(PLANNING_OWNERS[planningType]).trim() : '';
    return n || 'Person';
}

function projectLabelFromOrderCard(orderCard) {
    if (!orderCard) return '';
    const noEl = orderCard.querySelector('.prod-order-no');
    let projectNo = '';
    if (noEl) {
        projectNo = String(noEl.childNodes[0]?.textContent || noEl.textContent || '')
            .replace(/\s+/g, ' ')
            .replace(/\b(Priority|Hold|Go ahead)\b/gi, '')
            .trim();
    }
    const nameEl = orderCard.querySelector('.prod-order-title, [data-role="order-title"]');
    const projectName = nameEl ? String(nameEl.textContent || '').trim() : '';
    if (projectNo && projectName) return projectNo + ' — ' + projectName;
    return projectNo || projectName || '';
}

function stageLockPendingMsg(personOrMsg, projectLabel) {
    const raw = String(personOrMsg || '').trim();
    if (raw && /cannot update entries/i.test(raw)) return raw;
    if (raw && /has not (?:entered|made the entry for)/i.test(raw)) return raw;
    if (raw && /[.!]$/.test(raw)) return raw;
    const who = raw || 'This person';
    const proj = String(projectLabel || '').trim();
    return who + ' has not made the entry for Production Planning as per Report yet'
        + (proj ? (' for ' + proj) : '') + '.';
}

function fpaPendingLockMsg(orderCard) {
    const person = stageOwnerName('final_production_approval');
    const proj = projectLabelFromOrderCard(orderCard);
    return person + ' has not made the entry for Final Production Approval yet' + (proj ? (' for ' + proj) : '') + '.';
}

function fpsPendingLockMsg() {
    return 'Final Production Size is not Complete.';
}

function miPendingLockMsg() {
    return 'Informing to take Measurements is not set.';
}

function dollyDishaPendingLockMsg() {
    return 'Final Production Size and Production Report Print are not set.';
}

function crossCheckPendingLockMsg() {
    return 'Production Report Cross check is not set.';
}

function dispatchPendingLockMsg() {
    return 'Dispatch is not set.';
}

function orderFpsComplete(orderCard) {
    if (!orderCard) return false;
    if (IS_SUPER_ADMIN) return true;
    const fpsFlag = orderCard.getAttribute('data-fps-complete-set');
    if (fpsFlag !== null) return fpsFlag === '1';
    const fpsCard = orderCard.querySelector('.prod-stage-card[data-planning-type="final_production_size"]');
    if (!fpsCard) return false;
    if (String(fpsCard.getAttribute('data-fps-complete') || '') === '1') return true;
    const st = fpsCard.querySelector('[data-role="status"]');
    const txt = st ? String(st.textContent || '').trim().toLowerCase() : '';
    return txt.indexOf('complete') === 0;
}

function clearStageToastLock(stageCard) {
    if (!stageCard) return;
    stageCard.classList.remove('is-stage-locked');
    stageCard.removeAttribute('data-lock-person');
    stageCard.removeAttribute('data-lock-msg');
    const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
    if (!btn) return;
    btn.classList.remove('is-locked');
    if (btn.getAttribute('data-role') === 'lock-toast-btn') btn.removeAttribute('data-role');
    const openCall = btn.getAttribute('data-open-call');
    if (openCall) btn.setAttribute('onclick', openCall);
}

function syncFpaGateLocks(orderCard) {
    if (!orderCard || IS_SUPER_ADMIN) return;
    if (!IS_ADMIN_ROLE && orderCard.getAttribute('data-fpa-hold') === '1') return;
    const fpaOk = orderCard.getAttribute('data-fpa-set') === '1';
    const proj = projectLabelFromOrderCard(orderCard);
    orderCard.querySelectorAll('.prod-stage-card[data-needs-fpa="1"]').forEach(stageCard => {
        const needs = (name) => stageCard.getAttribute('data-needs-' + name) === '1';
        const done = (name) => orderCard.getAttribute('data-' + name) === '1';
        if (!fpaOk) {
            setStageToastLock(stageCard, fpaPendingLockMsg(orderCard), stageOwnerName('final_production_approval'));
        } else if (needs('ppr') && !done('ppr-set')) {
            const who = stageOwnerName('production_planning_report');
            setStageToastLock(stageCard, stageLockPendingMsg(who, proj), who);
        } else if (needs('qc-priors')) {
            syncQualityCheckLock(orderCard);
        } else if (needs('fps-complete') && !orderFpsComplete(orderCard)) {
            setStageToastLock(stageCard, fpsPendingLockMsg(), stageOwnerName('final_production_size'));
        } else if (needs('dispatch') && !done('dispatch-set')) {
            setStageToastLock(stageCard, dispatchPendingLockMsg(), stageOwnerName('dispatch'));
        } else if (needs('cross-check') && !done('cross-check-set')) {
            setStageToastLock(stageCard, crossCheckPendingLockMsg(), stageOwnerName('production_report_cross_check'));
        } else if (needs('dolly-disha') && !done('dolly-disha-set')) {
            setStageToastLock(stageCard, dollyDishaPendingLockMsg(), '');
        } else {
            clearStageToastLock(stageCard);
            const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
            if (btn) {
                btn.disabled = false;
                btn.title = 'Update';
            }
        }
    });
}

function setStageToastLock(stageCard, msg, person) {
    if (!stageCard) return;
    stageCard.classList.add('is-stage-locked');
    stageCard.setAttribute('data-lock-person', person || '');
    stageCard.setAttribute('data-lock-msg', msg || '');
    const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
    if (lockEl) lockEl.remove();
    const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
    if (!btn) return;
    btn.disabled = false;
    btn.classList.add('is-locked');
    btn.title = msg || '';
    btn.setAttribute('data-role', 'lock-toast-btn');
    btn.setAttribute('onclick', 'return false;');
}

function showStageLockToast(personOrMsg, projectLabel) {
    const text = stageLockPendingMsg(personOrMsg, projectLabel);
    try {
        if (typeof showToast === 'function') showToast(text, 'warning', 4500);
        else if (typeof window.showToast === 'function') window.showToast(text, 'warning', 4500);
        else alert(text);
    } catch (e) {
        alert(text);
    }
}

// Locked stage click → toast only (Material Coating / Quality Check priors)
document.addEventListener('click', function (e) {
    const card = e.target && e.target.closest ? e.target.closest('.prod-stage-card.is-stage-locked') : null;
    if (!card) return;
    if (e.target.closest('[data-role="clear-entry"]')) return;
    if (e.target.closest('[data-role="hold-action-wrap"]')) return;
    e.preventDefault();
    e.stopPropagation();
    const orderCard = card.closest('.prod-order-card');
    const msg = card.getAttribute('data-lock-msg')
        || stageLockPendingMsg(
            card.getAttribute('data-lock-person') || 'This person',
            projectLabelFromOrderCard(orderCard)
        );
    showStageLockToast(msg);
}, true);

function getOrderEnteredTypes(orderCard) {
    const raw = String(orderCard?.getAttribute('data-entered-types') || '');
    const set = {};
    raw.split(',').forEach(t => {
        t = String(t || '').trim();
        if (t) set[t] = true;
    });
    // Merge visible stage card state
    orderCard.querySelectorAll('.prod-stage-card[data-planning-type]').forEach(sc => {
        const t = sc.getAttribute('data-planning-type');
        if (!t) return;
        if (sc.classList.contains('is-entered')) set[t] = true;
        else delete set[t];
    });
    return set;
}

function markOrderEnteredType(orderCard, planningType, isEntered) {
    if (!orderCard || !planningType) return;
    const set = getOrderEnteredTypes(orderCard);
    if (isEntered) set[planningType] = true;
    else delete set[planningType];
    orderCard.setAttribute('data-entered-types', Object.keys(set).join(','));
}

function findQcMissingPriorFromOrder(orderCard) {
    if (!orderCard || !Array.isArray(QC_PRIOR_TYPES)) return null;
    const entered = getOrderEnteredTypes(orderCard);
    let goiBase = '';
    const goiCard = orderCard.querySelector('.prod-stage-card[data-planning-type="glass_order_intimation"] [data-role="status"]');
    if (goiCard) {
        goiBase = String(goiCard.textContent || '').split(/[·|]/)[0].trim().toLowerCase();
    } else if (entered['glass_order_intimation']) {
        // status text unknown when card not visible — do not skip glass follow-ups
        goiBase = '';
    }
    const skipGlass = (goiBase === 'na' || goiBase === 'customer scope');
    for (let i = 0; i < QC_PRIOR_TYPES.length; i++) {
        const t = QC_PRIOR_TYPES[i];
        if (skipGlass && (t === 'glass_type_plant_site' || t === 'glass_order' || t === 'glass_received')) continue;
        if (!entered[t]) {
            return {
                type: t,
                owner: stageOwnerName(t),
                label: (PLANNING_LABELS && PLANNING_LABELS[t]) ? PLANNING_LABELS[t] : t
            };
        }
    }
    return null;
}

function syncQualityCheckLock(orderCard) {
    if (!orderCard) return;
    const qcCard = orderCard.querySelector('.prod-stage-card[data-planning-type="quality_check"]');
    if (!qcCard || qcCard.getAttribute('data-needs-qc-priors') !== '1') return;
    const miss = findQcMissingPriorFromOrder(orderCard);
    const unlocked = !miss;
    orderCard.setAttribute('data-qc-priors-set', unlocked ? '1' : '0');
    const btn = qcCard.querySelector('.prod-stage-icon:not(.is-clear)');
    const proj = projectLabelFromOrderCard(orderCard);
    if (!IS_SUPER_ADMIN && qcCard.getAttribute('data-needs-fpa') === '1' && orderCard.getAttribute('data-fpa-set') !== '1') {
        setStageToastLock(qcCard, fpaPendingLockMsg(orderCard), stageOwnerName('final_production_approval'));
        return;
    }
    if (unlocked) {
        qcCard.classList.remove('is-stage-locked');
        qcCard.removeAttribute('data-lock-person');
        qcCard.removeAttribute('data-lock-msg');
        if (btn) {
            btn.disabled = false;
            btn.classList.remove('is-locked');
            btn.removeAttribute('data-role');
            btn.title = 'Update';
            const projectNo = orderCard.querySelector('.prod-order-no')?.childNodes?.[0]?.textContent?.trim()
                || String(orderCard.querySelector('.prod-order-no')?.textContent || '').trim();
            const wq = Number(orderCard.getAttribute('data-window-qty') || 0);
            const oid = Number(orderCard.getAttribute('data-order-id') || 0);
            btn.setAttribute('onclick', btn.getAttribute('data-open-call') || (
                "openPlanningUpdate(" + oid + ", '" + String(projectNo).replace(/'/g, "\\'") + "', 'quality_check', 0, 0, '', " + wq + ", '', 0, 0, 0, '')"
            ));
        }
    } else {
        const msg = miss.owner + ' has not entered ' + miss.label + ' yet' + (proj ? (' for ' + proj) : '') + '.';
        qcCard.classList.add('is-stage-locked');
        qcCard.setAttribute('data-lock-person', miss.owner);
        qcCard.setAttribute('data-lock-msg', msg);
        if (btn) {
            btn.disabled = false;
            btn.classList.add('is-locked');
            btn.setAttribute('data-role', 'lock-toast-btn');
            btn.title = msg;
            btn.setAttribute('onclick', 'return false;');
        }
        const lockEl = qcCard.querySelector('[data-role="stage-lock"]');
        if (lockEl) lockEl.remove();
    }
}

async function clearPlanningEntry(orderId, planningType, label) {
    if (!CAN_CLEAR_PLANNING) return;
    const stageName = label || planningType || 'this stage';
    const ok = window.confirm('Clear mistaken entry for "' + stageName + '"?\n\nHistory will keep a Deleted log.');
    if (!ok) return;
    const fd = new FormData();
    fd.set('action', 'clear_planning_entry');
    fd.set('production_order_id', String(orderId));
    fd.set('planning_type', String(planningType));
    fd.set('ajax', '1');
    try {
        const res = await fetch(window.location.href, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Clear failed');
        applyPlanningLiveRow(data);
        if (typeof showToast === 'function') showToast(data.msg || 'Entry cleared.', 'success', 3000);
        else alert(data.msg || 'Entry cleared.');
    } catch (err) {
        const msg = (err && err.message) ? err.message : 'Clear failed';
        if (typeof showToast === 'function') showToast(msg, 'error', 3500);
        else alert(msg);
    }
}

function syncFpaHoldLocks(orderCard) {
    if (!orderCard || IS_ADMIN_ROLE) return;
    if (orderCard.getAttribute('data-fpa-hold') !== '1') return;
    orderCard.querySelectorAll('.prod-stage-card').forEach(function (card) {
        if (card.getAttribute('data-my-stage') !== '1') return;
        card.classList.add('is-stage-locked');
        card.setAttribute('data-lock-msg', FPA_HOLD_MSG);
        const btn = card.querySelector('.prod-stage-icon:not(.is-clear)');
        if (!btn) return;
        btn.disabled = false;
        btn.classList.add('is-locked');
        btn.title = FPA_HOLD_MSG;
        btn.setAttribute('data-role', 'lock-toast-btn');
        btn.setAttribute('onclick', 'return false;');
    });
}

function openPlanningUpdate(orderId, projectNo, planningType, currentStatusId, measuredQty, statusDate, windowQty, completeDate, plantQty, siteQty, vendorId, estimationNo) {
    const type = planningType || 'raw_material';
    const label = PLANNING_LABELS[type] || 'Planning';
    if (type === 'glass_type_plant_site' && !IS_ADMIN_ROLE) {
        const gtLocks = glassTypeSideLocksFromCard(orderId);
        if (gtLocks.plant && gtLocks.site) {
            showStageLockToast(glassTypeOrderedLockMessage(gtLocks));
            return;
        }
    }
    if (!IS_ADMIN_ROLE) {
        const holdCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (holdCard && holdCard.getAttribute('data-fpa-hold') === '1') {
            showStageLockToast(FPA_HOLD_MSG);
            return;
        }
    }
    if (type === 'final_measurement') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-measurement-inform-set') !== '1') {
            showStageLockToast(miPendingLockMsg());
            return;
        }
    }
    if (!IS_SUPER_ADMIN && FPA_GATE_STAGES.includes(type)) {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-fpa-set') !== '1') {
            showStageLockToast(fpaPendingLockMsg(orderCard));
            return;
        }
        if (type === 'production_report_print' && orderCard && !orderFpsComplete(orderCard)) {
            showStageLockToast(fpsPendingLockMsg());
            return;
        }
    }
    if (type === 'production_report_cross_check') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-dolly-disha-set') !== '1') {
            showStageLockToast(dollyDishaPendingLockMsg());
            return;
        }
    }
    if (type === 'production_planning_report') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-cross-check-set') !== '1') {
            showStageLockToast(crossCheckPendingLockMsg());
            return;
        }
    }
    if (type === 'material_coating') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-ppr-set') !== '1') {
            showStageLockToast(
                stageOwnerName('production_planning_report'),
                projectLabelFromOrderCard(orderCard)
            );
            return;
        }
    }
    if (type === 'quality_check') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard) {
            const miss = findQcMissingPriorFromOrder(orderCard);
            if (miss) {
                const proj = projectLabelFromOrderCard(orderCard);
                showStageLockToast(miss.owner + ' has not entered ' + miss.label + ' yet' + (proj ? (' for ' + proj) : '') + '.');
                return;
            }
        }
    }
    if (type === 'installation') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (orderCard && orderCard.getAttribute('data-dispatch-set') !== '1') {
            showStageLockToast(dispatchPendingLockMsg());
            return;
        }
    }
    document.getElementById('pu_order_id').value = orderId;
    document.getElementById('pu_project_no').innerText = projectNo;
    document.getElementById('pu_planning_type').value = type;
    document.getElementById('pu_modal_title').innerText = 'Update ' + label;

    let wq = Number(windowQty || 0);
    if (!wq) {
        const card = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        if (card) wq = Number(card.getAttribute('data-window-qty') || 0);
    }
    document.getElementById('pu_window_qty').value = String(wq > 0 ? wq : 0);
    const modalWinEl = document.getElementById('pu_modal_window_qty');
    if (modalWinEl) modalWinEl.textContent = String(wq > 0 ? wq : 0);

    const qtyPlaceholderEl = document.getElementById('pu_measured_qty');
    const installQtyPlaceholderEl = document.getElementById('pu_install_completed_qty');
    const grOrderedWrapEarly = document.getElementById('pu_gr_ordered_wrap');
    if (grOrderedWrapEarly) grOrderedWrapEarly.style.display = 'none';
    if (qtyPlaceholderEl) {
        if (type === 'final_measurement') {
            qtyPlaceholderEl.placeholder = 'Enter measured quantity';
        } else {
            qtyPlaceholderEl.placeholder = 'Enter quantity';
        }
        if (wq > 0 && type === 'final_measurement') {
            qtyPlaceholderEl.max = String(wq);
        } else {
            qtyPlaceholderEl.removeAttribute('max');
        }
    }
    // Reset plant/site max — leftover max="0" from glass_received breaks Glass Type Ordered Qty entry
    const plantInputReset = document.getElementById('pu_plant_qty');
    const siteInputReset = document.getElementById('pu_site_qty');
    if (plantInputReset) {
        plantInputReset.removeAttribute('max');
        plantInputReset.disabled = false;
        const pCol = plantInputReset.closest('.col-6, .col-12, .pu-plant-qty-col');
        const psRow = document.querySelector('#pu_plant_site_fields > .row');
        if (pCol) {
            pCol.classList.remove('pu-plant-qty-col', 'col-12', 'mb-3', 'mb-0');
            pCol.classList.add('col-6');
            pCol.style.display = '';
            if (psRow && pCol.parentElement !== psRow) {
                psRow.insertBefore(pCol, psRow.firstChild);
            }
        }
    }
    const dateWrapReset = document.getElementById('pu_date_wrap');
    const dateFieldsReset = document.getElementById('pu_date_fields');
    if (dateWrapReset && dateFieldsReset && dateWrapReset.parentElement !== dateFieldsReset) {
        dateFieldsReset.insertBefore(dateWrapReset, dateFieldsReset.firstChild);
    }
    const vendorElReset = document.getElementById('pu_vendor_id');
    const estElReset = document.getElementById('pu_estimation_no');
    const dateElReset = document.getElementById('pu_status_date');
    const selResetGlass = document.getElementById('pu_status_id');
    if (selResetGlass) selResetGlass.disabled = false;
    const plantStatusReset = document.getElementById('pu_plant_status_id');
    const siteStatusReset = document.getElementById('pu_site_status_id');
    if (plantStatusReset) { plantStatusReset.disabled = true; plantStatusReset.required = false; plantStatusReset.value = ''; }
    if (siteStatusReset) { siteStatusReset.disabled = true; siteStatusReset.required = false; siteStatusReset.value = ''; }
    const plantStatusWrapReset = document.getElementById('pu_gr_plant_status_wrap');
    const siteStatusWrapReset = document.getElementById('pu_gr_site_status_wrap');
    const plantColReset = plantInputReset ? plantInputReset.closest('.col-6, .col-12, .pu-plant-qty-col') : null;
    const siteColReset = siteInputReset ? siteInputReset.closest('.col-6, .col-12, .pu-site-qty-col') : null;
    if (plantStatusWrapReset) {
        plantStatusWrapReset.style.display = 'none';
        if (plantColReset && plantStatusWrapReset.parentElement !== plantColReset) {
            plantColReset.insertBefore(plantStatusWrapReset, plantColReset.firstChild);
        }
    }
    if (siteStatusWrapReset) {
        siteStatusWrapReset.style.display = 'none';
        if (siteColReset && siteStatusWrapReset.parentElement !== siteColReset) {
            siteColReset.insertBefore(siteStatusWrapReset, siteColReset.firstChild);
        }
    }
    if (vendorElReset) vendorElReset.disabled = false;
    if (estElReset) estElReset.disabled = false;
    if (dateElReset) dateElReset.disabled = false;
    const puDlg = document.querySelector('#planningUpdateModal .modal-dialog');
    if (puDlg) puDlg.classList.remove('modal-lg');
    const puModalEl = document.getElementById('planningUpdateModal');
    if (puModalEl) puModalEl.classList.remove('is-glass-type-modal');
    const plantSiteWrapReset = document.getElementById('pu_plant_site_fields');
    if (plantSiteWrapReset) plantSiteWrapReset.classList.remove('is-glass-type');
    const psRowOrderReset = document.querySelector('#pu_plant_site_fields > .row');
    const plantColOrderReset = plantInputReset ? plantInputReset.closest('.col-6, .col-12, .pu-plant-qty-col') : null;
    const siteColOrderReset = siteInputReset ? siteInputReset.closest('.col-6, .col-12, .pu-site-qty-col') : null;
    if (psRowOrderReset && plantColOrderReset && siteColOrderReset) {
        psRowOrderReset.insertBefore(plantColOrderReset, siteColOrderReset);
    }
    if (siteInputReset) {
        siteInputReset.removeAttribute('max');
        siteInputReset.disabled = false;
        const sCol = siteInputReset.closest('.col-6, .col-12, .pu-site-qty-col');
        const psRow = document.querySelector('#pu_plant_site_fields > .row');
        if (sCol) {
            sCol.classList.remove('pu-site-qty-col', 'col-12', 'mt-3', 'mb-0');
            sCol.classList.add('col-6');
            sCol.style.display = '';
            if (psRow && sCol.parentElement !== psRow) {
                psRow.appendChild(sCol);
            }
        }
    }
    // Glass received & Glass order: read ordered plant/site caps from Jay's stage
    let goOrderedPlant = 0;
    let goOrderedSite = 0;
    if (type === 'glass_received' || type === 'glass_order') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + orderId + '"]');
        const gtCard = orderCard ? orderCard.querySelector('.prod-stage-card[data-planning-type="glass_type_plant_site"]') : null;
        const pqEl = gtCard ? gtCard.querySelector('[data-role="plant-qty"]') : null;
        const sqEl = gtCard ? gtCard.querySelector('[data-role="site-qty"]') : null;
        const pqVal = pqEl ? Number(pqEl.textContent || 0) : Number(orderCard ? (orderCard.getAttribute('data-gt-plant-qty') || 0) : 0);
        const sqVal = sqEl ? Number(sqEl.textContent || 0) : Number(orderCard ? (orderCard.getAttribute('data-gt-site-qty') || 0) : 0);
        goOrderedPlant = Number.isFinite(pqVal) ? pqVal : 0;
        goOrderedSite = Number.isFinite(sqVal) ? sqVal : 0;
        if (grOrderedWrapEarly) {
            const orderedBits = [];
            if (!(type === 'glass_received' && IS_GAUTAM_USER) && (goOrderedPlant > 0 || goOrderedSite <= 0)) {
                orderedBits.push('Plant: <strong id="pu_gr_plant_qty">' + goOrderedPlant + '</strong>');
            }
            if (goOrderedSite > 0 || goOrderedPlant <= 0) {
                orderedBits.push('Site: <strong id="pu_gr_site_qty">' + goOrderedSite + '</strong>');
            }
            if (orderedBits.length > 1) {
                orderedBits.push('Total: <strong id="pu_gr_total_qty">' + (goOrderedPlant + goOrderedSite) + '</strong>');
            }
            grOrderedWrapEarly.innerHTML = 'Ordered — ' + orderedBits.join(' · ');
            if (type === 'glass_received') {
                grOrderedWrapEarly.style.display = '';
            }
        }
        const plantInput = document.getElementById('pu_plant_qty');
        const siteInput = document.getElementById('pu_site_qty');
        if (plantInput && Number.isFinite(goOrderedPlant) && goOrderedPlant >= 0) plantInput.max = String(goOrderedPlant);
        if (siteInput && Number.isFinite(goOrderedSite) && goOrderedSite >= 0) siteInput.max = String(goOrderedSite);
    }
    if (installQtyPlaceholderEl) {
        if (wq > 0 && type === 'installation') installQtyPlaceholderEl.max = String(wq);
        else installQtyPlaceholderEl.removeAttribute('max');
    }

    const sel = document.getElementById('pu_status_id');
    const statusWrap = document.getElementById('pu_status_wrap');
    const statuses = PLANNING_STATUSES[type] || [];
    sel.innerHTML = '<option value="">Select status</option>';
    statuses.forEach(s => {
        const opt = document.createElement('option');
        opt.value = String(s.id);
        opt.textContent = s.status_name;
        sel.appendChild(opt);
    });
    sel.value = currentStatusId > 0 ? String(currentStatusId) : '';

    const dateWrap = document.getElementById('pu_date_fields');
    const qtyWrap = document.getElementById('pu_qty_wrap');
    const plantSiteWrap = document.getElementById('pu_plant_site_fields');
    const glassOrderWrap = document.getElementById('pu_glass_order_fields');
    const installLiftWrap = document.getElementById('pu_install_lift_fields');
    toggleQuickGlassVendor(false);
    const dateEl = document.getElementById('pu_status_date');
    const dateLabel = document.getElementById('pu_date_label');
    const qtyEl = document.getElementById('pu_measured_qty');
    const installQtyEl = document.getElementById('pu_install_completed_qty');
    const qtyLabel = document.getElementById('pu_qty_label');
    const plantEl = document.getElementById('pu_plant_qty');
    const siteEl = document.getElementById('pu_site_qty');
    const vendorEl = document.getElementById('pu_vendor_id');
    const estEl = document.getElementById('pu_estimation_no');
    const frameLiftEl = document.getElementById('pu_frame_lifting');
    const glassLiftEl = document.getElementById('pu_glass_lifting');
    const isPlantSite = (type === 'glass_type_plant_site');
    const isInstallation = (type === 'installation');
    const isGlassReceived = (type === 'glass_received');
    const isGlassOrder = (type === 'glass_order');
    const isExpCompletion = (type === 'expected_completion');
    const isDispatch = (type === 'dispatch');
    const hideStatus = isPlantSite || isExpCompletion || isInstallation || isGlassReceived || isGlassOrder;
    const isDualDate = (type === 'final_production_size' || type === 'production_report_print' || type === 'production_report_cross_check');
    const needsDate = (type === 'final_measurement' || isDualDate || isGlassOrder || isExpCompletion || isDispatch);
    const needsQty = (type === 'final_measurement'); // glass_received uses plant/site split
    const needsPlantSiteQty = isPlantSite || isGlassReceived;
    const plantLabelEl = document.getElementById('pu_plant_qty_label');
    const siteLabelEl = document.getElementById('pu_site_qty_label');
    if (plantLabelEl) {
        plantLabelEl.innerHTML = isGlassReceived
            ? 'Plant Received Qty'
            : (isGlassOrder ? 'Plant Qty (Max: ' + goOrderedPlant + ')' : 'Glass Ordered Plant Qty');
    }
    if (siteLabelEl) {
        siteLabelEl.innerHTML = isGlassReceived
            ? 'Site Received Qty'
            : (isGlassOrder ? 'Site Qty (Max: ' + goOrderedSite + ')' : 'Glass Ordered Site Qty');
    }
    if (plantEl) {
        plantEl.placeholder = isGlassReceived ? 'Enter plant received quantity' : 'Enter glass ordered plant quantity';
    }
    if (siteEl) {
        siteEl.placeholder = isGlassReceived ? 'Enter site received quantity' : 'Enter glass ordered site quantity';
    }
    const plantExpEl = document.getElementById('pu_plant_exp_date');
    const siteExpEl = document.getElementById('pu_site_exp_date');
    if (plantExpEl) plantExpEl.value = isPlantSite && statusDate ? String(statusDate) : '';
    if (siteExpEl) siteExpEl.value = isPlantSite && completeDate ? String(completeDate) : '';
    const dateOnlyWrap = document.getElementById('pu_date_wrap');
    if (statusWrap) statusWrap.style.display = hideStatus ? 'none' : '';
    if (sel) {
        sel.required = !hideStatus;
        sel.disabled = isGlassReceived;
    }
    // Outer wrap holds date + measured qty; show if either needed
    if (dateWrap) dateWrap.style.display = (needsDate || needsQty) ? '' : 'none';
    if (dateOnlyWrap) dateOnlyWrap.style.display = needsDate ? '' : 'none';
    if (qtyWrap) qtyWrap.style.display = needsQty ? '' : 'none';
    if (plantSiteWrap) {
        plantSiteWrap.style.display = needsPlantSiteQty ? '' : 'none';
        plantSiteWrap.classList.toggle('is-glass-type', !!isPlantSite);
    }
    const puModalGlass = document.getElementById('planningUpdateModal');
    if (puModalGlass) puModalGlass.classList.toggle('is-glass-type-modal', !!isPlantSite);
    if (isPlantSite) {
        const gtRow = document.querySelector('#pu_plant_site_fields > .row');
        const gtPlantCol = plantEl ? plantEl.closest('.col-6, .col-12, .pu-plant-qty-col') : null;
        const gtSiteCol = siteEl ? siteEl.closest('.col-6, .col-12, .pu-site-qty-col') : null;
        if (gtPlantCol) {
            gtPlantCol.classList.remove('col-12', 'pu-plant-qty-col');
            gtPlantCol.classList.add('col-6');
            gtPlantCol.style.display = '';
        }
        if (gtSiteCol) {
            gtSiteCol.classList.remove('col-12', 'pu-site-qty-col', 'mt-3');
            gtSiteCol.classList.add('col-6');
            gtSiteCol.style.display = '';
        }
        if (gtRow && gtPlantCol && gtSiteCol) {
            gtRow.insertBefore(gtPlantCol, gtSiteCol);
        }
        if (plantEl) plantEl.disabled = false;
        if (siteEl) siteEl.disabled = false;
    }
    if (glassOrderWrap) glassOrderWrap.style.display = isGlassOrder ? '' : 'none';
    if (installLiftWrap) installLiftWrap.style.display = isInstallation ? '' : 'none';
    // Only one measured_qty field should submit
    if (qtyEl) {
        if (isInstallation) {
            qtyEl.removeAttribute('name');
            qtyEl.required = false;
            qtyEl.value = '';
        } else {
            qtyEl.setAttribute('name', 'measured_qty');
            qtyEl.required = needsQty;
        }
    }
    if (installQtyEl) {
        if (isInstallation) {
            installQtyEl.setAttribute('name', 'measured_qty');
            installQtyEl.required = true;
            const wqCap = Number(document.getElementById('pu_window_qty')?.value || windowQty || 0);
            if (wqCap > 0) installQtyEl.max = String(wqCap);
            else installQtyEl.removeAttribute('max');
            const stageCardPre = document.querySelector('.prod-stage-card[data-order-id="' + orderId + '"][data-planning-type="installation"]');
            const hasSaved = currentStatusId > 0
                || !!(stageCardPre && (stageCardPre.getAttribute('data-frame-lifting') || stageCardPre.getAttribute('data-glass-lifting')));
            let initQty = hasSaved ? Number(measuredQty || 0) : NaN;
            if (Number.isFinite(initQty) && wqCap > 0 && initQty > wqCap) initQty = wqCap;
            installQtyEl.value = Number.isFinite(initQty) ? String(initQty) : '';
        } else {
            installQtyEl.removeAttribute('name');
            installQtyEl.removeAttribute('max');
            installQtyEl.required = false;
            installQtyEl.value = '';
        }
    }
    if (isInstallation) {
        const stageCard = document.querySelector('.prod-stage-card[data-order-id="' + orderId + '"][data-planning-type="installation"]');
        const frameVal = stageCard ? (stageCard.getAttribute('data-frame-lifting') || '') : '';
        const glassVal = stageCard ? (stageCard.getAttribute('data-glass-lifting') || '') : '';
        const pendSideVal = stageCard ? (stageCard.getAttribute('data-pending-side') || '') : '';
        if (frameLiftEl) {
            frameLiftEl.required = false;
            frameLiftEl.value = frameVal;
            frameLiftEl.dataset.prevVal = frameVal;
            frameLiftEl.dataset.autoComplete = '';
        }
        if (glassLiftEl) {
            glassLiftEl.required = false;
            glassLiftEl.value = glassVal;
            glassLiftEl.dataset.prevVal = glassVal;
            glassLiftEl.dataset.autoComplete = '';
        }
        syncInstallationPending();
        syncInstallPendingSide(pendSideVal === 'client' || pendSideVal === 'own' ? pendSideVal : '');
        const reasonEl = document.getElementById('pu_pending_reason');
        if (reasonEl) reasonEl.value = stageCard ? (stageCard.getAttribute('data-reason') || '') : '';
    } else {
        if (frameLiftEl) { frameLiftEl.required = false; frameLiftEl.value = ''; }
        if (glassLiftEl) { glassLiftEl.required = false; glassLiftEl.value = ''; }
        syncInstallPendingSide('');
        const pendSideWrapOff = document.getElementById('pu_pending_side_wrap');
        if (pendSideWrapOff) pendSideWrapOff.style.display = 'none';
        const reasonElOff = document.getElementById('pu_pending_reason');
        if (reasonElOff) reasonElOff.value = '';
    }
    if (vendorEl) vendorEl.required = false;
    if (estEl) {
        estEl.required = false;
        estEl.value = isGlassOrder ? String(estimationNo || '') : '';
    }
    if (isGlassOrder) fillGlassVendorSelect(Number(vendorId || 0));
    if (plantEl) {
        plantEl.required = false; // ordered + received: optional
        const hasSavedPlantSite = currentStatusId > 0
            || Number(plantQty || 0) > 0
            || Number(siteQty || 0) > 0
            || String(statusDate || '') !== ''
            || String(completeDate || '') !== '';
        plantEl.value = needsPlantSiteQty && hasSavedPlantSite
            ? String(Number(plantQty || 0))
            : (needsPlantSiteQty ? '' : '');
    }
    if (siteEl) {
        siteEl.required = false; // ordered + received: optional
        const hasSavedPlantSite2 = currentStatusId > 0
            || Number(plantQty || 0) > 0
            || Number(siteQty || 0) > 0
            || String(statusDate || '') !== ''
            || String(completeDate || '') !== '';
        siteEl.value = needsPlantSiteQty && hasSavedPlantSite2
            ? String(Number(siteQty || 0))
            : (needsPlantSiteQty ? '' : '');
    }
    // Glass received & Glass order: keep ordered caps alert visible near plant/site inputs, and for Glass Order only show Plant/Site if Jay entered it
    if (isGlassOrder) {
        const goPlantCol = document.getElementById('pu_go_plant_col');
        const goPlantDateSlot = document.getElementById('pu_go_plant_date_slot');
        const dateWrapGo = document.getElementById('pu_date_wrap');
        if (goPlantDateSlot && dateWrapGo) {
            goPlantDateSlot.appendChild(dateWrapGo);
        }
        const showPlantSec = (goOrderedPlant > 0 || goOrderedSite <= 0);
        const showSiteSec = goOrderedSite > 0;
        if (goPlantCol) {
            // Keep the left column in place so Site always stays on the right.
            goPlantCol.style.display = '';
            goPlantCol.style.visibility = showPlantSec ? '' : 'hidden';
            goPlantCol.classList.toggle('is-go-plant-spacer', !showPlantSec && showSiteSec);
            goPlantCol.classList.toggle('col-md-6', showSiteSec);
            goPlantCol.classList.toggle('col-12', !showSiteSec);
        }
        if (vendorEl) vendorEl.disabled = !showPlantSec;
        if (estEl) estEl.disabled = !showPlantSec;
        if (dateEl) dateEl.disabled = !showPlantSec;
        if (puDlg && showSiteSec) {
            puDlg.classList.add('modal-lg');
        }
        if (plantEl) {
            const pCol = plantEl.closest('.col-6, .pu-plant-qty-col');
            if (pCol) pCol.style.display = 'none';
            plantEl.value = '';
            plantEl.disabled = true;
        }
        if (siteEl) {
            const sCol = siteEl.closest('.col-6, .pu-site-qty-col');
            if (sCol) sCol.style.display = 'none';
            siteEl.value = '';
            siteEl.disabled = true;
        }
        if (plantSiteWrap) plantSiteWrap.style.display = 'none';
        if (dateWrap) dateWrap.style.display = (goOrderedPlant > 0 || goOrderedSite <= 0) ? '' : 'none';
    }
    const grPlantStatusWrap = document.getElementById('pu_gr_plant_status_wrap');
    const grSiteStatusWrap = document.getElementById('pu_gr_site_status_wrap');
    const grPlantStatusSel = document.getElementById('pu_plant_status_id');
    const grSiteStatusSel = document.getElementById('pu_site_status_id');
    const grCard = document.querySelector('.prod-stage-card[data-order-id="' + orderId + '"][data-planning-type="' + (isGlassOrder ? 'glass_order' : 'glass_received') + '"]');
    const savedPlantStatusId = grCard ? Number(grCard.getAttribute('data-plant-status-id') || 0) : 0;
    const savedSiteStatusId = grCard ? Number(grCard.getAttribute('data-site-status-id') || 0) : 0;
    const showGrPlant = isGlassReceived && !(IS_GAUTAM_USER && !IS_ADMIN_ROLE) && (goOrderedPlant > 0 || goOrderedSite <= 0);
    const showGrSite = isGlassReceived && (goOrderedSite > 0 || goOrderedPlant <= 0);
    const showGoPlant = isGlassOrder && (goOrderedPlant > 0 || goOrderedSite <= 0);
    const showGoSite = isGlassOrder && (goOrderedSite > 0);
    const showDualPlantStatus = showGrPlant || showGoPlant;
    const showDualSiteStatus = showGrSite || showGoSite;
    if (isGlassOrder) {
        const goPlantColMove = document.getElementById('pu_go_plant_col');
        const goSiteSecMove = document.getElementById('pu_go_site_section');
        if (grPlantStatusWrap && goPlantColMove && showGoPlant) {
            const plantHead = goPlantColMove.firstElementChild;
            if (plantHead && plantHead.nextSibling) {
                goPlantColMove.insertBefore(grPlantStatusWrap, plantHead.nextSibling);
            } else {
                goPlantColMove.appendChild(grPlantStatusWrap);
            }
            grPlantStatusWrap.classList.remove('mb-2');
            grPlantStatusWrap.classList.add('mb-3');
        }
        if (grSiteStatusWrap && goSiteSecMove && showGoSite) {
            const siteHead = goSiteSecMove.firstElementChild;
            if (siteHead && siteHead.nextSibling) {
                goSiteSecMove.insertBefore(grSiteStatusWrap, siteHead.nextSibling);
            } else {
                goSiteSecMove.appendChild(grSiteStatusWrap);
            }
            grSiteStatusWrap.classList.remove('mb-2');
            grSiteStatusWrap.classList.add('mb-3');
        }
    } else {
        if (grPlantStatusWrap) { grPlantStatusWrap.classList.remove('mb-3'); grPlantStatusWrap.classList.add('mb-2'); }
        if (grSiteStatusWrap) { grSiteStatusWrap.classList.remove('mb-3'); grSiteStatusWrap.classList.add('mb-2'); }
    }
    if (grPlantStatusWrap) grPlantStatusWrap.style.display = showDualPlantStatus ? '' : 'none';
    if (grSiteStatusWrap) grSiteStatusWrap.style.display = showDualSiteStatus ? '' : 'none';
    fillGlassReceivedStatusSelect(grPlantStatusSel, savedPlantStatusId, isGlassOrder ? 'glass_order' : 'glass_received');
    fillGlassReceivedStatusSelect(grSiteStatusSel, savedSiteStatusId, isGlassOrder ? 'glass_order' : 'glass_received');
    if (grPlantStatusSel) {
        grPlantStatusSel.required = false;
        grPlantStatusSel.disabled = !showDualPlantStatus;
        const pLbl = document.querySelector('label[for="pu_plant_status_id"]');
        if (pLbl) pLbl.innerHTML = 'Plant Status';
    }
    if (grSiteStatusSel) {
        grSiteStatusSel.required = false;
        grSiteStatusSel.disabled = !showDualSiteStatus;
        const sLbl = document.querySelector('label[for="pu_site_status_id"]');
        if (sLbl) sLbl.innerHTML = 'Site Status';
    }
    if (isGlassReceived && grCard) {
        const cardPlantQty = grCard.getAttribute('data-plant-qty');
        const cardSiteQty = grCard.getAttribute('data-site-qty');
        if (plantEl && cardPlantQty !== null && cardPlantQty !== '') plantEl.value = String(Number(cardPlantQty || 0));
        if (siteEl && cardSiteQty !== null && cardSiteQty !== '') siteEl.value = String(Number(cardSiteQty || 0));
    }
    if (isGlassReceived && !showGrPlant) {
        if (plantEl) {
            const pCol = plantEl.closest('.col-6, .col-12, .pu-plant-qty-col');
            if (pCol) pCol.style.display = 'none';
            plantEl.disabled = true;
        }
    }
    if (isGlassReceived && showGrPlant && !showGrSite) {
        if (plantEl) {
            const pCol = plantEl.closest('.col-6, .col-12, .pu-plant-qty-col');
            if (pCol) {
                pCol.classList.remove('col-6');
                pCol.classList.add('col-12');
                pCol.style.display = '';
            }
            plantEl.disabled = false;
        }
        if (siteEl) {
            const sCol = siteEl.closest('.col-6, .col-12, .pu-site-qty-col');
            if (sCol) sCol.style.display = 'none';
            siteEl.disabled = true;
        }
    }
    if (isGlassReceived && showGrSite && !showGrPlant) {
        if (siteEl) {
            const sCol = siteEl.closest('.col-6, .col-12, .pu-site-qty-col');
            if (sCol) {
                sCol.classList.remove('col-6');
                sCol.classList.add('col-12');
                sCol.style.display = '';
            }
            siteEl.disabled = false;
        }
    }
    if (isGlassReceived && IS_GAUTAM_USER && !IS_ADMIN_ROLE) {
        if (plantEl) {
            const pCol = plantEl.closest('.col-6, .col-12, .pu-plant-qty-col');
            if (pCol) pCol.style.display = 'none';
            plantEl.value = '';
            plantEl.disabled = true;
        }
        if (showGrSite && siteEl) {
            const sCol = siteEl.closest('.col-6, .col-12, .pu-site-qty-col');
            if (sCol) {
                sCol.classList.remove('col-6');
                sCol.classList.add('col-12');
                sCol.style.display = '';
            }
            siteEl.disabled = false;
        } else if (siteEl) {
            const sCol = siteEl.closest('.col-6, .col-12, .pu-site-qty-col');
            if (sCol) sCol.style.display = 'none';
            siteEl.disabled = true;
        }
    }
    if (isGlassReceived && plantSiteWrap && grOrderedWrapEarly) {
        try {
            plantSiteWrap.appendChild(grOrderedWrapEarly);
            grOrderedWrapEarly.classList.remove('mt-2');
            grOrderedWrapEarly.classList.add('mt-3');
            grOrderedWrapEarly.style.display = '';
        } catch (e) {}
    } else if (grOrderedWrapEarly) {
        grOrderedWrapEarly.style.display = 'none';
    }
    if (hideStatus && statuses.length) {
        sel.value = currentStatusId > 0 ? String(currentStatusId) : String(statuses[0].id);
    }
    if (dateEl) {
        dateEl.dataset.received = statusDate ? String(statusDate) : '';
        dateEl.dataset.complete = completeDate ? String(completeDate) : '';
        dateEl.required = needsDate && !isGlassOrder;
    }
    const goPlantHeadingEl = document.getElementById('pu_go_plant_heading');
    if (goPlantHeadingEl) goPlantHeadingEl.style.display = (isGlassOrder && goOrderedPlant > 0) ? '' : 'none';
    if (dateLabel && !isDualDate) {
        dateLabel.innerHTML = isDispatch
            ? 'Dispatch Date <span class="text-danger">*</span>'
            : (isExpCompletion
                ? 'Expected Completion Date <span class="text-danger">*</span>'
                : (isGlassOrder
                    ? 'Plant Glass Order Date'
                    : 'Final Measurement Date <span class="text-danger">*</span>'));
        if (dateEl) dateEl.value = (!isPlantSite && statusDate) ? String(statusDate) : '';
    }
    if (isGlassOrder) {
        const goCard = document.querySelector('.prod-stage-card[data-order-id="' + orderId + '"][data-planning-type="glass_order"]');
        const siteDtEl = document.getElementById('pu_site_order_date');
        const siteVendorEl = document.getElementById('pu_site_vendor_id');
        const siteEstEl = document.getElementById('pu_site_estimation_no');
        const goSiteSec = document.getElementById('pu_go_site_section');
        const goVendorLbl = document.getElementById('pu_go_vendor_label');
        const goEstLbl = document.getElementById('pu_go_est_label');
        if (goVendorLbl) goVendorLbl.textContent = 'Plant Glass Vendor';
        if (goEstLbl) goEstLbl.textContent = 'Plant Glass Estimation No.';
        const savedSiteDt = goCard ? (goCard.getAttribute('data-site-order-date') || '') : '';
        const savedSiteVid = goCard ? Number(goCard.getAttribute('data-site-vendor-id') || 0) : 0;
        const savedSiteEst = goCard ? (goCard.getAttribute('data-site-estimation-no') || '') : '';
        fillGlassVendorSelect(vendorId || 0, savedSiteVid);
        if (goSiteSec) {
            goSiteSec.classList.remove('col-12');
            goSiteSec.classList.add('col-md-6');
            goSiteSec.style.display = (goOrderedSite > 0) ? '' : 'none';
        }
        if (siteDtEl) { siteDtEl.disabled = !(goOrderedSite > 0); siteDtEl.value = (goOrderedSite > 0) ? savedSiteDt : ''; }
        if (siteVendorEl) {
            siteVendorEl.disabled = !(goOrderedSite > 0);
            siteVendorEl.value = (goOrderedSite > 0 && savedSiteVid > 0) ? String(savedSiteVid) : '';
            siteVendorEl.dataset.manualChanged = (goOrderedSite > 0 && savedSiteVid > 0) ? '1' : '0';
        }
        if (siteEstEl) { siteEstEl.disabled = !(goOrderedSite > 0); siteEstEl.value = (goOrderedSite > 0) ? savedSiteEst : ''; }
    }
    setGlassTypeSideLock('plant', false);
    setGlassTypeSideLock('site', false);
    if (isPlantSite) {
        // Keep loaded dates while showing/hiding wraps (qty input handlers still clear when qty→0)
        syncGlassPlantSiteExpFields({ keepHiddenValues: true });
        if (plantExpEl && !(Number(plantEl?.value || 0) > 0)) plantExpEl.value = '';
        if (siteExpEl && !(Number(siteEl?.value || 0) > 0)) siteExpEl.value = '';
        const gtLocksOpen = glassTypeSideLocksFromCard(orderId);
        setGlassTypeSideLock('plant', !IS_ADMIN_ROLE && !!gtLocksOpen.plant);
        setGlassTypeSideLock('site', !IS_ADMIN_ROLE && !!gtLocksOpen.site);
    } else {
        const plantExpWrap = document.getElementById('pu_plant_exp_wrap');
        const siteExpWrap = document.getElementById('pu_site_exp_wrap');
        if (plantExpWrap) plantExpWrap.style.display = 'none';
        if (siteExpWrap) siteExpWrap.style.display = 'none';
        if (plantExpEl) { plantExpEl.required = false; plantExpEl.value = ''; }
        if (siteExpEl) { siteExpEl.required = false; siteExpEl.value = ''; }
    }
    if (qtyLabel) {
        qtyLabel.innerHTML = isGlassReceived
            ? 'Received QTY <span class="text-danger">*</span>'
            : 'Measured Window Qty <span class="text-danger">*</span>';
    }
    if (qtyEl && !isInstallation) {
        qtyEl.readOnly = false;
        qtyEl.classList.remove('bg-light');
        qtyEl.value = needsQty && (measuredQty > 0 || (isGlassReceived && currentStatusId > 0))
            ? String(Number(measuredQty || 0))
            : '';
        if (isGlassReceived && (measuredQty > 0 || currentStatusId > 0)) {
            qtyEl.value = String(Number(measuredQty || 0));
        }
    }
    if (needsQty && !isGlassReceived) syncFinalMeasurementFields();
    if (isDualDate) syncStatusWiseDateFields();
    syncInstallationPending();
    syncGlassOrderRequiredFields();
    if (window.jQuery && jQuery.fn.select2) {
        const $sel = jQuery(sel);
        if ($sel.hasClass('select2-hidden-accessible')) {
            $sel.select2('destroy');
        }
        if (!hideStatus) {
            $sel.select2({
                theme: 'bootstrap-5',
                width: '100%',
                placeholder: sel.getAttribute('data-placeholder') || 'Select status',
                allowClear: false,
                dropdownParent: jQuery('#planningUpdateModal')
            });
            $sel.off('change.fmSync select2:select.fmSync select2:clear.fmSync')
                .on('change.fmSync select2:select.fmSync select2:clear.fmSync', function () {
                    syncFinalMeasurementFields();
                    syncStatusWiseDateFields();
                    syncInstallationPending();
                    syncGlassOrderRequiredFields();
                });
            $sel.val(sel.value || null).trigger('change');
            // Ensure Complete → full qty after Select2 settles
            setTimeout(syncFinalMeasurementFields, 0);
        }
        ['#pu_vendor_id', '#pu_site_vendor_id'].forEach(function (vSel) {
            const $vendor = jQuery(vSel);
            if ($vendor.length) {
                $vendor.off('.goAutoFill');
                if ($vendor.hasClass('select2-hidden-accessible')) $vendor.select2('destroy');
                if (isGlassOrder && !($vendor[0].disabled)) {
                    $vendor.select2({
                        theme: 'bootstrap-5',
                        width: '100%',
                        placeholder: vSel === '#pu_site_vendor_id' ? 'Select site glass vendor' : 'Select glass vendor',
                        allowClear: false,
                        dropdownParent: jQuery('#planningUpdateModal')
                    });
                    $vendor.val($vendor[0].value || null).trigger('change');
                    if (vSel === '#pu_site_vendor_id') {
                        $vendor.on('select2:select.goAutoFill', function () {
                            this.dataset.manualChanged = '1';
                        });
                    } else if (vSel === '#pu_vendor_id') {
                        $vendor.on('change.goAutoFill select2:select.goAutoFill', function () {
                            const sv = document.getElementById('pu_site_vendor_id');
                            if (!sv || sv.disabled) return;
                            if (!sv.value || sv.dataset.manualChanged !== '1') {
                                jQuery(sv).val(this.value || null).trigger('change.select2');
                            }
                        });
                    }
                }
            }
        });
        const dualStatusOn = (isGlassReceived || isGlassOrder);
        syncGlassReceivedStatusSelect2(document.getElementById('pu_plant_status_id'), dualStatusOn && !document.getElementById('pu_plant_status_id')?.disabled);
        syncGlassReceivedStatusSelect2(document.getElementById('pu_site_status_id'), dualStatusOn && !document.getElementById('pu_site_status_id')?.disabled);
        let _syncingGoDual = false;
        jQuery('#pu_plant_status_id, #pu_site_status_id').off('change.goReq select2:select.goReq').on('change.goReq select2:select.goReq', function (e) {
            if (_syncingGoDual) return;
            const curType = document.getElementById('pu_planning_type')?.value || '';
            if (curType === 'glass_order') {
                const val = (e && e.params && e.params.data && e.params.data.id != null)
                    ? String(e.params.data.id)
                    : String(this.value || '');
                const txt = (e && e.params && e.params.data && e.params.data.text != null)
                    ? String(e.params.data.text).trim().toLowerCase()
                    : ((this.options[this.selectedIndex] ? this.options[this.selectedIndex].textContent : '') || '').trim().toLowerCase();
                if (val !== '' && txt !== '' && txt !== 'order done') {
                    const otherId = (this.id === 'pu_plant_status_id') ? 'pu_site_status_id' : 'pu_plant_status_id';
                    const otherEl = document.getElementById(otherId);
                    if (otherEl && !otherEl.disabled && String(otherEl.value || '') !== val) {
                        _syncingGoDual = true;
                        otherEl.value = val;
                        jQuery(otherEl).val(val).trigger('change');
                        _syncingGoDual = false;
                    }
                } else if (val !== '' && txt === 'order done') {
                    const otherId = (this.id === 'pu_plant_status_id') ? 'pu_site_status_id' : 'pu_plant_status_id';
                    const otherEl = document.getElementById(otherId);
                    if (otherEl && !otherEl.disabled && String(otherEl.value || '') !== '' && String(otherEl.value || '') !== val) {
                        _syncingGoDual = true;
                        otherEl.value = '';
                        jQuery(otherEl).val(null).trigger('change');
                        _syncingGoDual = false;
                    }
                }
            }
            syncGlassOrderRequiredFields();
        });
        ['#pu_frame_lifting', '#pu_glass_lifting'].forEach(function (liftSel) {
            const $lift = jQuery(liftSel);
            if (!$lift.length) return;
            if ($lift.hasClass('select2-hidden-accessible')) $lift.select2('destroy');
            if (isInstallation) {
                $lift.select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    placeholder: $lift.attr('data-placeholder') || 'Select',
                    allowClear: false,
                    dropdownParent: jQuery('#planningUpdateModal')
                });
                $lift.val($lift.val() || null).trigger('change');
            }
        });
    }
    new bootstrap.Modal(document.getElementById('planningUpdateModal')).show();
}

const DISPATCH_HEAD_FOCUS_TYPES = ['dispatch', 'installation', 'check_list_sign'];

function isDispatchHeadFocusCard(orderCard) {
    return !!(IS_ADMIN_VIEW && orderCard && orderCard.getAttribute('data-dispatch-head-focus') === '1');
}

function setDispatchHeadFocus(orderCard, focus) {
    if (!orderCard) return;
    // CSS [data-dispatch-head-focus="1"] handles hide — Partial Dispatch keeps chips as-is
    orderCard.setAttribute('data-dispatch-head-focus', focus ? '1' : '0');
}

function setHeadCheckDisplay(el, show) {
    if (!el) return;
    const orderCard = el.closest('.prod-order-card');
    const t = el.getAttribute('data-check-type') || '';
    if (show && isDispatchHeadFocusCard(orderCard) && DISPATCH_HEAD_FOCUS_TYPES.indexOf(t) === -1) {
        el.style.display = 'none';
        return;
    }
    el.style.display = show ? '' : 'none';
}

function applyPlanningLiveRow(row) {
    if (!row) return;
    applyPlanningLiveRowState(row);
    if (IS_SUPER_ADMIN) return;
    const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
    if (!orderCard) return;
    if (!IS_ADMIN_ROLE && orderCard.getAttribute('data-fpa-hold') === '1') {
        syncFpaHoldLocks(orderCard);
    } else if (orderCard.getAttribute('data-fpa-set') !== '1') {
        syncFpaGateLocks(orderCard);
    }
}

function applyPlanningLiveRowState(row) {
    if (row.order_status) {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const badge = orderCard.querySelector('.prod-status-badge');
            if (badge) {
                badge.textContent = row.order_status;
                badge.className = 'prod-status-badge ' + (
                    row.order_status === 'Completed' ? 'prod-status-done'
                        : (row.order_status === 'In Production' ? 'prod-status-progress' : 'prod-status-pending')
                );
            }
            const workFilter = String(window.CURRENT_WORK_FILTER || 'All');
            const shouldHide = (row.order_status === 'Completed' && workFilter !== 'All' && workFilter !== 'Completed Work')
                || (row.order_status !== 'Completed' && workFilter === 'Completed Work');
            if (shouldHide) {
                orderCard.style.transition = 'opacity .35s ease, transform .35s ease';
                orderCard.style.opacity = '0';
                orderCard.style.transform = 'translateY(-8px)';
                setTimeout(() => orderCard.remove(), 380);
            }
        }
    }
    if (row.planning_type === 'measurement_inform') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const miSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            orderCard.setAttribute('data-measurement-inform-set', miSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-measurement-inform="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (miSet) {
                    clearStageToastLock(stageCard);
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else {
                    setStageToastLock(stageCard, miPendingLockMsg(), stageOwnerName('measurement_inform'));
                }
            });
        }
    }
    if (row.planning_type === 'final_production_approval') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const fpaBase = String(row.status_name || row.status || '').split('·')[0].trim().toLowerCase();
            const isPriority = fpaBase === 'priority';
            const isHold = fpaBase === 'hold';
            const isGoAhead = fpaBase === 'go ahead';
            orderCard.classList.toggle('is-priority', isPriority);
            const titleEl = orderCard.querySelector('.prod-order-title');
            if (titleEl) titleEl.classList.toggle('text-priority', isPriority);
            const noEl = orderCard.querySelector('.prod-order-no');
            if (noEl) {
                let badge = noEl.querySelector('[data-role="priority-badge"]');
                if (isPriority) {
                    if (!badge) {
                        badge = document.createElement('span');
                        badge.className = 'prod-priority-badge';
                        badge.setAttribute('data-role', 'priority-badge');
                        badge.textContent = 'Priority';
                        noEl.appendChild(document.createTextNode(' '));
                        noEl.appendChild(badge);
                    }
                } else if (badge) {
                    badge.remove();
                }
                let fpaBadge = noEl.querySelector('[data-role="fpa-badge"]');
                if (isHold || isGoAhead) {
                    if (!fpaBadge) {
                        fpaBadge = document.createElement('span');
                        fpaBadge.setAttribute('data-role', 'fpa-badge');
                        noEl.appendChild(document.createTextNode(' '));
                        noEl.appendChild(fpaBadge);
                    }
                    fpaBadge.className = 'prod-fpa-badge ' + (isHold ? 'is-hold' : 'is-go-ahead');
                    fpaBadge.textContent = isHold ? 'Hold' : 'Go ahead';
                } else if (fpaBadge) {
                    fpaBadge.remove();
                }
            }
            const fpaHeadLbl = orderCard.querySelector('.prod-head-check[data-check-type="final_production_approval"]');
            if (fpaHeadLbl) fpaHeadLbl.style.display = (isPriority || isHold || isGoAhead) ? 'none' : '';
            const fpaSet = IS_SUPER_ADMIN || (!row.cleared && (isGoAhead || isPriority));
            orderCard.setAttribute('data-fpa-set', fpaSet ? '1' : '0');
            orderCard.setAttribute('data-fpa-hold', isHold ? '1' : '0');
            if (isHold) syncFpaHoldLocks(orderCard);
            orderCard.querySelectorAll('.prod-stage-card').forEach(function (stageCard) {
                syncHoldActionField(stageCard, null);
            });
            syncFpaGateLocks(orderCard);
        }
    }
    if (row.planning_type === 'final_production_size' || row.planning_type === 'production_report_print') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            if (row.planning_type === 'final_production_size') {
                const fpsComplete = !row.cleared && !!(row.complete_date_disp || row.complete_date || String(row.status || '').trim().toLowerCase().startsWith('complete'));
                orderCard.setAttribute('data-fps-complete-set', (fpsComplete || IS_SUPER_ADMIN) ? '1' : '0');
                const fpaCardSet = orderCard.getAttribute('data-fpa-set') !== '0';
                orderCard.querySelectorAll('.prod-stage-card[data-needs-fps-complete="1"]').forEach(stageCard => {
                    const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
                    const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                    if (fpsComplete && fpaCardSet) {
                        clearStageToastLock(stageCard);
                        if (btn) {
                            btn.disabled = false;
                            btn.title = 'Update';
                            const oc = btn.getAttribute('onclick') || '';
                            btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                        }
                        if (lockEl) lockEl.remove();
                    } else if (!fpaCardSet) {
                        setStageToastLock(stageCard, fpaPendingLockMsg(orderCard), stageOwnerName('final_production_approval'));
                    } else {
                        setStageToastLock(stageCard, fpsPendingLockMsg(), stageOwnerName('final_production_size'));
                    }
                });
            }
            const dollyCard = orderCard.querySelector('.prod-stage-card[data-planning-type="final_production_size"]');
            const dishaCard = orderCard.querySelector('.prod-stage-card[data-planning-type="production_report_print"]');
            const dollyHeadOn = !!(orderCard.querySelector('.prod-head-check[data-check-type="final_production_size"].is-on'));
            const dollySet = dollyHeadOn || (dollyCard && dollyCard.querySelector('[data-role="status"]') && !['not set', '—', ''].includes(String(dollyCard.querySelector('[data-role="status"]').textContent || '').trim().toLowerCase()));
            const dishaSet = dishaCard && dishaCard.querySelector('[data-role="status"]') && !['not set', '—', ''].includes(String(dishaCard.querySelector('[data-role="status"]').textContent || '').trim().toLowerCase());
            // Current row may not be reflected in DOM yet — treat incoming update as set
            const incomingSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            const bothSet = (row.planning_type === 'final_production_size' ? incomingSet : dollySet)
                && (row.planning_type === 'production_report_print' ? incomingSet : dishaSet);
            orderCard.setAttribute('data-dolly-disha-set', bothSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-dolly-disha="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (bothSet) {
                    clearStageToastLock(stageCard);
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else {
                    setStageToastLock(stageCard, dollyDishaPendingLockMsg(), '');
                }
            });
        }
    }
    if (row.planning_type === 'production_report_cross_check') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const ccSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            orderCard.setAttribute('data-cross-check-set', ccSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-cross-check="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (ccSet) {
                    clearStageToastLock(stageCard);
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else {
                    setStageToastLock(stageCard, crossCheckPendingLockMsg(), stageOwnerName('production_report_cross_check'));
                }
            });
        }
    }
    if (row.planning_type === 'dispatch') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const dispSet = String(row.status || '').trim() !== ''
                && String(row.status || '').trim().toLowerCase() !== 'not set'
                && !!(row.status_date || row.status_date_disp);
            orderCard.setAttribute('data-dispatch-set', dispSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-dispatch="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (dispSet) {
                    clearStageToastLock(stageCard);
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else {
                    setStageToastLock(stageCard, dispatchPendingLockMsg(), stageOwnerName('dispatch'));
                }
            });
            // Whole project + title color follow Dispatch status (Priority keeps red title)
            const titleEl = orderCard.querySelector('.prod-order-title, [data-role="order-title"]');
            const raw = String(row.status_name || row.status || '').split('·')[0].trim().toLowerCase();
            orderCard.classList.remove('is-dispatch-done', 'is-dispatch-ready', 'is-dispatch-partial');
            if (raw === 'dispatch done') orderCard.classList.add('is-dispatch-done');
            else if (raw === 'ready for dispatch') orderCard.classList.add('is-dispatch-ready');
            else if (raw === 'partial dispatch') orderCard.classList.add('is-dispatch-partial');
            if (titleEl && !orderCard.classList.contains('is-priority')) {
                titleEl.classList.remove('text-dispatch-done', 'text-dispatch-ready', 'text-dispatch-partial', 'text-priority');
                if (raw === 'dispatch done') titleEl.classList.add('text-dispatch-done');
                else if (raw === 'ready for dispatch') titleEl.classList.add('text-dispatch-ready');
                else if (raw === 'partial dispatch') titleEl.classList.add('text-dispatch-partial');
            }
            // Admin Early/Late/Due badge vs planned Dispatch date
            if (IS_ADMIN_VIEW) {
                const planned = row.planned_dispatch_date || orderCard.getAttribute('data-planned-dispatch') || '';
                const actual = row.status_date || '';
                if (row.dispatch_timing && row.dispatch_timing.label) {
                    const badge = orderCard.querySelector('[data-role="dispatch-timing"]');
                    if (badge) {
                        orderCard.setAttribute('data-planned-dispatch', planned || '');
                        orderCard.setAttribute('data-actual-dispatch', actual || '');
                        badge.className = 'prod-dispatch-timing is-' + (row.dispatch_timing.tone || 'due');
                        badge.textContent = row.dispatch_timing.label;
                        badge.hidden = false;
                    }
                } else {
                    applyDispatchTimingBadge(orderCard, planned, actual);
                }
            }
        }
    }
    const card = document.querySelector('.prod-stage-card[data-order-id="' + row.order_id + '"][data-planning-type="' + row.planning_type + '"]');
    if (!card) return;

    const statusEl = card.querySelector('[data-role="status"]');
    let statusTxt = row.status || 'Not set';
    if (row.planning_type === 'glass_order' && !row.cleared) {
        const goOrderCard = card.closest('.prod-order-card');
        const goOrderedPlantLive = Number(row.ordered_plant_qty != null ? row.ordered_plant_qty : (goOrderCard ? (goOrderCard.getAttribute('data-gt-plant-qty') || 0) : 0));
        const goOrderedSiteLive = Number(row.ordered_site_qty != null ? row.ordered_site_qty : (goOrderCard ? (goOrderCard.getAttribute('data-gt-site-qty') || 0) : 0));
        const goPlantName = glassOrderSideNeeded(goOrderedPlantLive, goOrderedSiteLive, 'plant')
            ? glassOrderSideStatusName('plant', row, goOrderedPlantLive, goOrderedSiteLive)
            : '';
        const goSiteName = glassOrderSideNeeded(goOrderedPlantLive, goOrderedSiteLive, 'site')
            ? glassOrderSideStatusName('site', row, goOrderedPlantLive, goOrderedSiteLive)
            : '';
        if (goPlantName && goSiteName) statusTxt = 'Plant: ' + goPlantName + ' · Site: ' + goSiteName;
        else if (goPlantName) statusTxt = 'Plant: ' + goPlantName;
        else if (goSiteName) statusTxt = 'Site: ' + goSiteName;
    }
    let isEntered = !row.cleared && statusTxt !== 'Not set' && statusTxt !== '—';
    if (row.planning_type === 'glass_type_plant_site') {
        const gtSet = (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '')
            || (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '')
            || statusTxt === 'Entered';
        isEntered = !row.cleared && gtSet;
    }
    if (statusEl) {
        if (row.planning_type === 'glass_type_plant_site' && isEntered) {
            statusEl.textContent = '';
            statusEl.style.display = 'none';
            statusEl.classList.add('is-set');
        } else {
            statusEl.style.display = '';
            statusEl.textContent = isEntered ? statusTxt : 'Not set';
            statusEl.classList.toggle('is-set', isEntered);
        }
    }
    card.classList.toggle('is-entered', isEntered);
    card.classList.toggle('is-pending', !isEntered);
    if (row.planning_type === 'glass_received') {
        const plantStatusRaw = row.plant_status_id_raw != null ? Number(row.plant_status_id_raw) : Number(row.plant_status_id || 0);
        const siteStatusRaw = row.site_status_id_raw != null ? Number(row.site_status_id_raw) : Number(row.site_status_id || 0);
        if (plantStatusRaw > 0) card.setAttribute('data-plant-status-id', String(plantStatusRaw));
        else card.removeAttribute('data-plant-status-id');
        if (siteStatusRaw > 0) card.setAttribute('data-site-status-id', String(siteStatusRaw));
        else card.removeAttribute('data-site-status-id');
        if (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') card.setAttribute('data-plant-qty', String(row.plant_qty));
        if (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') card.setAttribute('data-site-qty', String(row.site_qty));
    }
    const orderCardEntered = card.closest('.prod-order-card');
    if (orderCardEntered) {
        markOrderEnteredType(orderCardEntered, row.planning_type, isEntered);
        syncQualityCheckLock(orderCardEntered);
    }
    if (row.cleared || !isEntered) {
        const extraClear = card.querySelector('[data-role="extra"]');
        if (extraClear) {
            extraClear.style.display = 'none';
            extraClear.innerHTML = '';
        }
        if (row.planning_type === 'installation') {
            card.removeAttribute('data-frame-lifting');
            card.removeAttribute('data-glass-lifting');
            card.removeAttribute('data-pending-side');
            card.removeAttribute('data-reason');
        }
    }
    // Collapsed-row checklist: sync entered / not-entered for key stages
    const headCheckTypes = ['raw_material', 'hardware', 'measurement_inform', 'final_measurement', 'final_production_approval', 'final_production_size', 'production_report_print', 'production_report_cross_check', 'production_planning_report', 'plited_integrated_order', 'material_coating', 'hardware_status', 'fabrication', 'quality_check', 'packing', 'dispatch', 'glass_order_intimation', 'glass_type_plant_site', 'glass_order', 'glass_received', 'expected_completion', 'installation'];
    if (row.planning_type === 'glass_received') {
        const orderCardGrHead = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        syncGlassReceivedHeadChips(orderCardGrHead, row);
    }
    if (row.planning_type === 'glass_order') {
        const orderCardGoHead = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        syncGlassOrderHeadChips(orderCardGoHead, row);
    }
    if (row.planning_type === 'glass_type_plant_site') {
        const orderCardGtHead = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCardGtHead) {
            if (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') {
                orderCardGtHead.setAttribute('data-gt-plant-qty', String(row.plant_qty));
            }
            if (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') {
                orderCardGtHead.setAttribute('data-gt-site-qty', String(row.site_qty));
            }
            const gtPqHead = Number(row.plant_qty || 0);
            const gtSqHead = Number(row.site_qty || 0);
            syncQtyIntimatedHeadChips(orderCardGtHead, row);
            if (!row.cleared && (gtPqHead > 0 || gtSqHead > 0)) {
                ['glass_order_intimation', 'glass_order_hold', 'glass_order_na', 'glass_order_customer_scope'].forEach(function (t) {
                    const el = orderCardGtHead.querySelector('.prod-head-check[data-check-type="' + t + '"]');
                    if (el) el.style.display = 'none';
                });
            }
            if (row.gr_plant_status_id_raw !== null && row.gr_plant_status_id_raw !== undefined) {
                orderCardGtHead.setAttribute('data-gr-plant-status-raw', String(row.gr_plant_status_id_raw));
            }
            if (row.gr_site_status_id_raw !== null && row.gr_site_status_id_raw !== undefined) {
                orderCardGtHead.setAttribute('data-gr-site-status-raw', String(row.gr_site_status_id_raw));
            }
            if (row.gr_combined_set !== null && row.gr_combined_set !== undefined) {
                orderCardGtHead.setAttribute('data-gr-combined-set', String(row.gr_combined_set));
            }
            if (row.gr_plant_status_name !== undefined) {
                orderCardGtHead.setAttribute('data-gr-plant-status-name', String(row.gr_plant_status_name || ''));
            }
            if (row.gr_site_status_name !== undefined) {
                orderCardGtHead.setAttribute('data-gr-site-status-name', String(row.gr_site_status_name || ''));
            }
            syncGlassReceivedHeadChips(orderCardGtHead, row);
        }
    }
    if (headCheckTypes.includes(row.planning_type)) {
        const orderCardForCheck = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        const checkLbl = orderCardForCheck
            ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="' + row.planning_type + '"]')
            : null;
        if (checkLbl) {
            const cb = checkLbl.querySelector('input[type="checkbox"]');
            const baseTitle = checkLbl.querySelector('span') ? checkLbl.querySelector('span').textContent : row.planning_type;
            let on = !!isEntered;
            let blink = false;
            if (row.planning_type === 'installation') {
                const pendNum = row.pending_qty != null ? Number(row.pending_qty) : null;
                const compNum = row.completed_qty != null ? Number(row.completed_qty)
                    : (row.measured_qty != null ? Number(row.measured_qty) : 0);
                blink = IS_ADMIN_VIEW && on && pendNum !== null && pendNum > 0;
                on = on && !blink;
                const spanEl = checkLbl.querySelector('span');
                if (blink) {
                    const instLbl = (compNum > 0) ? 'Installation-Partial' : 'Installation-Pending';
                    checkLbl.title = instLbl;
                    if (spanEl) spanEl.textContent = instLbl;
                } else {
                    checkLbl.title = baseTitle + (on ? ' — Entered' : ' — Not entered');
                    if (spanEl) spanEl.textContent = 'Installation';
                }
            } else if (row.planning_type === 'final_production_size') {
                const fpsBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const fpsSet = on && fpsBase !== '' && fpsBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = fpsSet ? ('Final Prod. Size - ' + fpsBase) : 'Final Prod. Size';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                // Head checklist only: hide Final Measurement chip after Final Prod. Size (stage cards stay)
                const fmLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="final_measurement"]')
                    : null;
                if (fmLbl) {
                    if (fpsSet) fmLbl.style.display = 'none';
                    else if (fmLbl.classList.contains('is-on')) fmLbl.style.display = '';
                }
                const prpAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="production_report_print"].is-on');
                if (prpAlready) checkLbl.style.display = 'none';
                else checkLbl.style.display = '';
            } else if (row.planning_type === 'production_report_print') {
                const prpBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const prpSet = on && prpBase !== '' && prpBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = prpSet ? ('Prod. Report Print - ' + prpBase) : 'Prod. Report Print';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const prccAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="production_report_cross_check"].is-on');
                checkLbl.style.display = (prpSet && !prccAlready) ? '' : 'none';
                on = prpSet;
                // Head checklist only: hide Final Prod. Size chip after Print entry (stage cards stay)
                const fpsLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="final_production_size"]')
                    : null;
                if (fpsLbl) fpsLbl.style.display = prpSet ? 'none' : '';
            } else if (row.planning_type === 'production_report_cross_check') {
                const prccBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const prccSet = on && prccBase !== '' && prccBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = prccSet ? ('Prod. Cross check - ' + prccBase) : 'Prod. Cross check';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const pprAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="production_planning_report"].is-on');
                checkLbl.style.display = (prccSet && !pprAlready) ? '' : 'none';
                on = prccSet;
                // Head checklist only: hide Production Report Print chip after Cross check entry
                const prpLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="production_report_print"]')
                    : null;
                if (prpLbl) prpLbl.style.display = prccSet ? 'none' : '';
            } else if (row.planning_type === 'production_planning_report') {
                const pprBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const pprSet = on && pprBase !== '' && pprBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = pprSet ? ('Prod. Planning Report - ' + pprBase) : 'Prod. Planning Report';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const mcAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="material_coating"].is-on');
                checkLbl.style.display = (pprSet && !mcAlready) ? '' : 'none';
                on = pprSet;
                // Head checklist only: hide Cross check chip after Planning Report entry
                const prccLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="production_report_cross_check"]')
                    : null;
                if (prccLbl) prccLbl.style.display = pprSet ? 'none' : '';
            } else if (row.planning_type === 'plited_integrated_order') {
                const pioBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const pioSet = on && pioBase !== '' && pioBase.toLowerCase() !== 'not set';
                const pioNa = pioBase.toLowerCase() === 'na';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = pioSet ? ('Plited & Integrated - ' + pioBase) : 'Plited & Integrated';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                // NA → hide Plited & Integrated from head/grid
                checkLbl.style.display = pioNa ? 'none' : '';
                on = pioSet && !pioNa;
            } else if (row.planning_type === 'glass_order_intimation' && !IS_ADMIN_VIEW) {
                const goiPretty = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const goiSet = goiPretty !== '' && goiPretty.toLowerCase() !== 'not set' && !!isEntered;
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = goiSet ? ('Glass Order Intimation - ' + goiPretty) : 'Glass Order Intimation';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                checkLbl.style.display = '';
                on = goiSet;
            } else if (row.planning_type === 'glass_order_intimation') {
                const goiBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim().toLowerCase();
                const isPlease = goiBase === 'please order';
                const isHold = goiBase === 'hold';
                const isNa = goiBase === 'na';
                const isCustomerScope = goiBase === 'customer scope';
                const goAlready = orderCardForCheck
                    && (
                        orderCardForCheck.querySelector('.prod-head-check[data-check-type="glass_order_plant"].is-on, .prod-head-check[data-check-type="glass_order_site"].is-on')
                        || Number(orderCardForCheck.getAttribute('data-gt-plant-qty') || 0) > 0
                        || Number(orderCardForCheck.getAttribute('data-gt-site-qty') || 0) > 0
                    );
                const spanEl = checkLbl.querySelector('span');
                if (spanEl) spanEl.textContent = 'Glass Order Intimation Please Order';
                checkLbl.title = 'Glass Order Intimation Please Order';
                checkLbl.style.display = (isPlease && !goAlready) ? '' : 'none';
                on = isPlease;
                // Hold / NA / Customer Scope: show matching chip (unless Glass Order Status already set)
                const syncGoiChip = (type, onChip, label) => {
                    const el = orderCardForCheck
                        ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="' + type + '"]')
                        : null;
                    if (!el) return;
                    const show = onChip && !goAlready;
                    const cb = el.querySelector('input[type="checkbox"]');
                    if (cb) cb.checked = show;
                    el.classList.toggle('is-on', show);
                    el.classList.toggle('is-off', !show);
                    el.style.display = show ? '' : 'none';
                    el.title = label;
                    const sp = el.querySelector('span');
                    if (sp) sp.textContent = label;
                };
                syncGoiChip('glass_order_hold', isHold, 'Glass Order Intimation Hold');
                syncGoiChip('glass_order_na', isNa, 'Glass Order Intimation NA');
                syncGoiChip('glass_order_customer_scope', isCustomerScope, 'Glass Order Intimation Customer Scope');
                if (orderCardForCheck) {
                    orderCardForCheck.setAttribute('data-goi-set', (!row.cleared && (isPlease || isHold || isNa || isCustomerScope || on)) ? '1' : '0');
                    syncGlassReceivedHeadChips(orderCardForCheck, null);
                }
            } else if (row.planning_type === 'glass_order') {
                const goOrderedPlantHead = Number(row.ordered_plant_qty != null ? row.ordered_plant_qty : (orderCardForCheck ? (orderCardForCheck.getAttribute('data-gt-plant-qty') || 0) : 0));
                const goOrderedSiteHead = Number(row.ordered_site_qty != null ? row.ordered_site_qty : (orderCardForCheck ? (orderCardForCheck.getAttribute('data-gt-site-qty') || 0) : 0));
                const goPlantHeadName = glassOrderSideNeeded(goOrderedPlantHead, goOrderedSiteHead, 'plant')
                    ? glassOrderSideStatusName('plant', row, goOrderedPlantHead, goOrderedSiteHead)
                    : '';
                const goSiteHeadName = glassOrderSideNeeded(goOrderedPlantHead, goOrderedSiteHead, 'site')
                    ? glassOrderSideStatusName('site', row, goOrderedPlantHead, goOrderedSiteHead)
                    : '';
                let goBase = String(row.status || row.status_name || '').trim();
                if (goPlantHeadName && goSiteHeadName) goBase = 'Plant: ' + goPlantHeadName + ' · Site: ' + goSiteHeadName;
                else if (goPlantHeadName) goBase = 'Plant: ' + goPlantHeadName;
                else if (goSiteHeadName) goBase = 'Site: ' + goSiteHeadName;
                const goSet = on && goBase !== '' && goBase.toLowerCase() !== 'not set';
                const grAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="glass_received_plant"].is-on, .prod-head-check[data-check-type="glass_received_site"].is-on');
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = goSet ? ('Glass Order Status - ' + goBase) : 'Glass Order Status';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                checkLbl.style.display = 'none';
                on = goSet;
                // Hide all Glass Order Intimation chips once Glass Order Status is entered
                if (IS_ADMIN_VIEW && goSet && orderCardForCheck) {
                    ['glass_order_intimation', 'glass_order_hold', 'glass_order_na', 'glass_order_customer_scope'].forEach(function (t) {
                        const el = orderCardForCheck.querySelector('.prod-head-check[data-check-type="' + t + '"]');
                        if (el) el.style.display = 'none';
                    });
                }
            } else if (row.planning_type === 'glass_type_plant_site') {
                const gtSet = (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '')
                    || (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '');
                const gtPq = Number(row.plant_qty || 0);
                const gtSq = Number(row.site_qty || 0);
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = gtSet ? 'Glass Type - Entered' : 'Glass Type';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = 'Glass Type / Ordered Qty / Exp. Delivery' + (gtSet ? ' — Entered' : ' — Not entered');
                checkLbl.style.display = (!IS_ADMIN_VIEW && (gtPq <= 0 && gtSq <= 0)) ? '' : 'none';
                on = gtSet;
                if (orderCardForCheck) {
                    syncQtyIntimatedHeadChips(orderCardForCheck, row);
                }
                if (orderCardForCheck) {
                    if (gtSet) {
                        ['glass_order_intimation', 'glass_order_hold', 'glass_order_na', 'glass_order_customer_scope'].forEach(function (t) {
                            const el = orderCardForCheck.querySelector('.prod-head-check[data-check-type="' + t + '"]');
                            if (el) el.style.display = 'none';
                        });
                    }
                    if (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') {
                        orderCardForCheck.setAttribute('data-gt-plant-qty', String(row.plant_qty));
                    }
                    if (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') {
                        orderCardForCheck.setAttribute('data-gt-site-qty', String(row.site_qty));
                    }
                    if (row.gr_plant_status_id_raw !== null && row.gr_plant_status_id_raw !== undefined) {
                        orderCardForCheck.setAttribute('data-gr-plant-status-raw', String(row.gr_plant_status_id_raw));
                    }
                    if (row.gr_site_status_id_raw !== null && row.gr_site_status_id_raw !== undefined) {
                        orderCardForCheck.setAttribute('data-gr-site-status-raw', String(row.gr_site_status_id_raw));
                    }
                    if (row.gr_combined_set !== null && row.gr_combined_set !== undefined) {
                        orderCardForCheck.setAttribute('data-gr-combined-set', String(row.gr_combined_set));
                    }
                    if (row.gr_plant_status_name !== undefined) {
                        orderCardForCheck.setAttribute('data-gr-plant-status-name', String(row.gr_plant_status_name || ''));
                    }
                    if (row.gr_site_status_name !== undefined) {
                        orderCardForCheck.setAttribute('data-gr-site-status-name', String(row.gr_site_status_name || ''));
                    }
                    syncGlassReceivedHeadChips(orderCardForCheck, row);
                }
            } else if (row.planning_type === 'glass_received') {
                syncGlassReceivedHeadChips(orderCardForCheck, row);
                on = !!orderCardForCheck && !!orderCardForCheck.querySelector('.prod-head-check[data-check-type="glass_received_plant"].is-on, .prod-head-check[data-check-type="glass_received_site"].is-on');
            } else if (row.planning_type === 'material_coating') {
                const mcBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const mcSet = on && mcBase !== '' && mcBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = mcSet ? ('Material Coating - ' + mcBase) : 'Material Coating';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const fabAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="fabrication"].is-on');
                checkLbl.style.display = (mcSet && !fabAlready) ? '' : 'none';
                on = mcSet;
                // Head checklist only: hide Prod. Planning Report chip after Coating entry
                const pprLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="production_planning_report"]')
                    : null;
                if (pprLbl) pprLbl.style.display = mcSet ? 'none' : '';
            } else if (row.planning_type === 'hardware_status') {
                const hwBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const hwSet = on && hwBase !== '' && hwBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = hwSet ? ('Hardware Status - ' + hwBase) : 'Hardware Status';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                // Show until Fabrication = Done (In Process / Pending keep Hardware Status visible)
                let fabDoneLive = false;
                const fabLblLive = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="fabrication"]')
                    : null;
                if (fabLblLive && fabLblLive.classList.contains('is-on')) {
                    const fabSpan = fabLblLive.querySelector('span');
                    const fabTxt = String(fabSpan ? fabSpan.textContent : '').toLowerCase();
                    fabDoneLive = fabTxt.indexOf('done') !== -1;
                }
                checkLbl.style.display = (hwSet && !fabDoneLive) ? '' : 'none';
                on = hwSet;
            } else if (row.planning_type === 'fabrication') {
                const fabBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const fabSet = on && fabBase !== '' && fabBase.toLowerCase() !== 'not set';
                const fabDone = fabSet && fabBase.toLowerCase() === 'done';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = fabSet ? ('Fabrication - ' + fabBase) : 'Fabrication';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const qcAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="quality_check"].is-on');
                checkLbl.style.display = (fabSet && !qcAlready) ? '' : 'none';
                on = fabSet;
                // Head checklist only: hide Material Coating chip after Fabrication entry
                const mcLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="material_coating"]')
                    : null;
                if (mcLbl) mcLbl.style.display = fabSet ? 'none' : '';
                // Hardware Status stays until Fabrication Done
                const hwStLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="hardware_status"]')
                    : null;
                if (hwStLbl) {
                    if (fabDone) {
                        hwStLbl.style.display = 'none';
                    } else if (hwStLbl.classList.contains('is-on')) {
                        hwStLbl.style.display = '';
                    }
                }
            } else if (row.planning_type === 'quality_check') {
                const qcBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const qcSet = on && qcBase !== '' && qcBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = qcSet ? ('Quality Check - ' + qcBase) : 'Quality Check';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const packAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="packing"].is-on');
                checkLbl.style.display = (qcSet && !packAlready) ? '' : 'none';
                on = qcSet;
                // Head checklist only: hide Fabrication chip after Quality Check entry
                const fabLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="fabrication"]')
                    : null;
                if (fabLbl) fabLbl.style.display = qcSet ? 'none' : '';
            } else if (row.planning_type === 'packing') {
                const packBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const packSet = on && packBase !== '' && packBase.toLowerCase() !== 'not set';
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = packSet ? ('Packing - ' + packBase) : 'Packing';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const dispAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="dispatch"].is-on');
                checkLbl.style.display = (packSet && !dispAlready) ? '' : 'none';
                on = packSet;
                // Head checklist only: hide Quality Check chip after Packing entry
                const qcLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="quality_check"]')
                    : null;
                if (qcLbl) qcLbl.style.display = packSet ? 'none' : '';
            } else if (row.planning_type === 'dispatch') {
                const dispBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim();
                const dispLow = dispBase.toLowerCase();
                const dispSet = on && dispBase !== '' && dispLow !== 'not set';
                const dispFocus = (dispLow === 'dispatch done' || dispLow === 'ready for dispatch');
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = dispSet ? dispBase : 'Dispatch';
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                checkLbl.style.display = dispSet ? '' : 'none';
                on = dispSet;
                // Head checklist only: hide Packing chip after Dispatch entry
                const packLbl = orderCardForCheck
                    ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="packing"]')
                    : null;
                if (packLbl) packLbl.style.display = dispSet ? 'none' : '';
                // Done / Ready → focus hide via CSS. Partial Dispatch → as-is (no focus)
                if (orderCardForCheck) {
                    setDispatchHeadFocus(orderCardForCheck, dispFocus);
                }
            } else if (row.planning_type === 'final_measurement') {
                const fmBase = String(row.status_name || row.status || '').split(/[·|]/)[0].trim().toLowerCase();
                const isPart = fmBase === 'partial';
                const isComp = fmBase === 'complete';
                const hasFm = isPart || isComp;
                on = hasFm;
                const spanEl = checkLbl.querySelector('span');
                const lblTxt = isPart ? 'Final Measurement - Partial' : (isComp ? 'Final Measurement - Complete' : 'Final Measurement');
                if (spanEl) spanEl.textContent = lblTxt;
                checkLbl.title = lblTxt;
                const fpsAlready = orderCardForCheck
                    && orderCardForCheck.querySelector('.prod-head-check[data-check-type="final_production_size"].is-on');
                checkLbl.style.display = (hasFm && !fpsAlready) ? '' : 'none';
                const miLbl = orderCardForCheck ? orderCardForCheck.querySelector('.prod-head-check[data-check-type="measurement_inform"]') : null;
                if (miLbl) miLbl.style.display = hasFm ? 'none' : '';
            } else if (row.planning_type === 'expected_completion') {
                // Hover tooltip: show entered date (not "Entered"); empty if no date
                let expTip = '';
                const rawDt = String(row.status_date_disp || row.status || row.status_date || '').trim();
                if (rawDt && rawDt.toLowerCase() !== 'not set') {
                    if (/^\d{4}-\d{2}-\d{2}/.test(rawDt)) {
                        const p = rawDt.slice(0, 10).split('-');
                        const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
                        const mi = parseInt(p[1], 10) - 1;
                        expTip = (parseInt(p[2], 10) + ' ' + (months[mi] || '') + ' ' + p[0]).trim();
                    } else {
                        expTip = rawDt.split(/[·|]/)[0].trim();
                    }
                }
                checkLbl.title = expTip;
            } else {
                checkLbl.title = baseTitle + (on ? ' — Entered' : ' — Not entered');
            }
            if (cb) cb.checked = !!(on || blink);
            checkLbl.classList.toggle('is-on', !!on);
            checkLbl.classList.toggle('is-off', !on && !blink);
            checkLbl.classList.toggle('is-pending-blink', !!blink);
        }
        if (!IS_ADMIN_VIEW && orderCardForCheck) {
            orderCardForCheck.querySelectorAll('.prod-head-check').forEach(function (el) {
                el.style.display = '';
            });
            syncGlassReceivedHeadChips(orderCardForCheck, row.planning_type === 'glass_received' || row.planning_type === 'glass_type_plant_site' ? row : null);
            syncQtyIntimatedHeadChips(orderCardForCheck, row.planning_type === 'glass_order' || row.planning_type === 'glass_type_plant_site' ? row : null);
        }
        if (row.planning_type === 'installation' && orderCardForCheck) {
            const clsLbl = orderCardForCheck.querySelector('.prod-head-check[data-check-type="check_list_sign"]');
            if (clsLbl) {
                const clsCb = clsLbl.querySelector('input[type="checkbox"]');
                const clsSpan = clsLbl.querySelector('span');
                const side = String(row.pending_side || '');
                const reason = String(row.reason || '').trim();
                const clsOn = (side === 'client');
                if (clsCb) clsCb.checked = clsOn;
                clsLbl.classList.toggle('is-on', clsOn);
                clsLbl.classList.toggle('is-off', !clsOn);
                clsLbl.classList.toggle('is-checklist-yes', clsOn);
                clsLbl.classList.remove('is-pending-blink');
                if (clsSpan) {
                    clsSpan.textContent = clsOn ? 'Check List Sign - Yes' : (side === 'own' ? 'Check List Sign - No' : 'Check List Sign');
                }
                clsLbl.title = 'Check List Sign — ' + (clsOn ? 'Yes (Checked)' : (side === 'own' ? 'No' : 'Not set'));
                clsLbl.style.display = '';
                let reasonEl = orderCardForCheck.querySelector('[data-role="head-install-reason"]');
                if (!reasonEl) {
                    reasonEl = document.createElement('span');
                    reasonEl.className = 'prod-head-reason';
                    reasonEl.setAttribute('data-role', 'head-install-reason');
                    clsLbl.insertAdjacentElement('afterend', reasonEl);
                }
                reasonEl.textContent = reason ? ('Reason: ' + reason) : 'Reason';
                reasonEl.title = reason ? ('Reason: ' + reason) : 'Reason';
                reasonEl.style.display = '';
            }
        }
    }
    if (row.planning_type === 'production_planning_report') {
        const orderCardPpr = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCardPpr) {
            const pprSt = String(row.status_name || row.status || '').trim().toLowerCase();
            const isTip = (pprSt === 'taken in process' || pprSt === 'received');
            const rmpLbl = orderCardPpr.querySelector('.prod-head-check[data-check-type="raw_material"]');
            if (IS_ADMIN_VIEW && rmpLbl) rmpLbl.style.display = isTip ? 'none' : '';
            const pprSetLive = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set' && !row.cleared;
            orderCardPpr.setAttribute('data-ppr-set', pprSetLive ? '1' : '0');
            orderCardPpr.querySelectorAll('.prod-stage-card[data-needs-ppr="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (pprSetLive) {
                    stageCard.classList.remove('is-stage-locked');
                    stageCard.removeAttribute('data-lock-person');
                    stageCard.removeAttribute('data-lock-msg');
                    if (btn) {
                        btn.disabled = false;
                        btn.classList.remove('is-locked');
                        btn.removeAttribute('data-role');
                        btn.title = 'Update';
                        const projectNo = orderCardPpr.querySelector('.prod-order-no')?.textContent?.trim() || '';
                        const wq = Number(orderCardPpr.getAttribute('data-window-qty') || 0);
                        btn.setAttribute('onclick',
                            "openPlanningUpdate(" + Number(row.order_id) + ", '" + String(projectNo).replace(/'/g, "\\'") + "', 'material_coating', 0, 0, '', " + wq + ", '', 0, 0, 0, '')"
                        );
                    }
                    if (lockEl) lockEl.remove();
                } else if (btn) {
                    btn.disabled = false;
                    btn.classList.add('is-locked');
                    const pprPerson = stageOwnerName('production_planning_report');
                    const pprLockMsg = stageLockPendingMsg(pprPerson, projectLabelFromOrderCard(orderCardPpr));
                    stageCard.classList.add('is-stage-locked');
                    btn.title = pprLockMsg;
                    btn.classList.add('is-locked');
                    btn.setAttribute('data-role', 'lock-toast-btn');
                    btn.setAttribute('onclick', 'return false;');
                    stageCard.setAttribute('data-lock-person', pprPerson);
                    stageCard.setAttribute('data-lock-msg', pprLockMsg);
                    // Toast only — do not show lock text on Material Coating card
                    if (lockEl) lockEl.remove();
                }
            });
        }
    }
    if (row.planning_type === 'hardware_status') {
        const orderCardHw = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCardHw) {
            const hwSt = String(row.status_name || row.status || '').trim().toLowerCase();
            const isHwSet = hwSt !== '' && hwSt !== 'not set' && hwSt !== '—';
            const hwLbl = orderCardHw.querySelector('.prod-head-check[data-check-type="hardware"]');
            if (IS_ADMIN_VIEW && hwLbl) hwLbl.style.display = isHwSet ? 'none' : '';
        }
    }
    if (row.planning_type === 'production_report_cross_check') {
        const orderCard = document.querySelector('.prod-order-card[data-order-id="' + row.order_id + '"]');
        if (orderCard) {
            const ccSet = String(row.status || '').trim() !== '' && String(row.status || '').trim().toLowerCase() !== 'not set';
            orderCard.setAttribute('data-cross-check-set', ccSet ? '1' : '0');
            orderCard.querySelectorAll('.prod-stage-card[data-needs-cross-check="1"]').forEach(stageCard => {
                const btn = stageCard.querySelector('.prod-stage-icon:not(.is-clear)');
                const lockEl = stageCard.querySelector('[data-role="stage-lock"]');
                if (ccSet) {
                    clearStageToastLock(stageCard);
                    if (btn) {
                        btn.disabled = false;
                        btn.title = 'Update';
                        const oc = btn.getAttribute('onclick') || '';
                        btn.setAttribute('onclick', oc.replace(/^return false;/, ''));
                    }
                    if (lockEl) lockEl.remove();
                } else {
                    setStageToastLock(stageCard, crossCheckPendingLockMsg(), stageOwnerName('production_report_cross_check'));
                }
            });
        }
    }
    if (row.planning_type === 'dispatch') {
        card.classList.remove('dispatch-tone-done', 'dispatch-tone-ready', 'dispatch-tone-partial');
        const raw = String(row.status_name || statusTxt || '').split('·')[0].trim().toLowerCase();
        if (raw === 'dispatch done') card.classList.add('dispatch-tone-done');
        else if (raw === 'ready for dispatch') card.classList.add('dispatch-tone-ready');
        else if (raw === 'partial dispatch') card.classList.add('dispatch-tone-partial');
    }
    const myBadge = card.querySelector('[data-role="my-badge"]');
    if (myBadge) {
        myBadge.textContent = isEntered ? 'Entry Done' : 'Need entry';
        myBadge.classList.toggle('is-need-entry', !isEntered);
        myBadge.classList.toggle('is-done-entry', isEntered);
    }
    if (IS_ADMIN_VIEW) {
        card.classList.add('is-admin-view');
        let flag = card.querySelector('[data-role="entered-flag"]');
        const btns = card.querySelector('.prod-stage-btns');
        if (isEntered) {
            if (!flag && btns) {
                flag = document.createElement('span');
                flag.className = 'prod-entered-flag';
                flag.setAttribute('data-role', 'entered-flag');
                flag.title = 'Entry done';
                flag.innerHTML = '<i class="bi bi-check2-circle"></i>';
                btns.insertBefore(flag, btns.firstChild);
            }
        } else if (flag) {
            flag.remove();
        }
    }
    // Admin clear-entry button (mistaken entry)
    if (CAN_CLEAR_PLANNING) {
        const btnsClear = card.querySelector('.prod-stage-btns');
        let clearBtn = card.querySelector('[data-role="clear-entry"]');
        if (isEntered) {
            if (!clearBtn && btnsClear) {
                clearBtn = document.createElement('button');
                clearBtn.type = 'button';
                clearBtn.className = 'prod-stage-icon is-clear';
                clearBtn.setAttribute('data-role', 'clear-entry');
                clearBtn.title = 'Clear mistaken entry';
                clearBtn.innerHTML = '<i class="bi bi-trash3"></i>';
                clearBtn.setAttribute('onclick', 'clearPlanningEntry(' + Number(row.order_id) + ', ' + JSON.stringify(String(row.planning_type || '')) + ')');
                btnsClear.appendChild(clearBtn);
            }
        } else if (clearBtn) {
            clearBtn.remove();
        }
    }

    const extraEl = card.querySelector('[data-role="extra"]');
    if (extraEl && (row.planning_type === 'final_measurement' || row.planning_type === 'final_production_size' || row.planning_type === 'production_report_print' || row.planning_type === 'production_report_cross_check' || row.planning_type === 'glass_type_plant_site' || row.planning_type === 'installation' || row.planning_type === 'glass_received' || row.planning_type === 'expected_completion' || row.planning_type === 'dispatch' || row.planning_type === 'glass_order')) {
        const qty = row.measured_qty;
        const dt = row.status_date_disp || row.status_date || '';
        const cdt = row.complete_date_disp || row.complete_date || '';
        const fmt = (v) => /^\d{4}-\d{2}-\d{2}$/.test(String(v))
            ? new Date(String(v) + 'T00:00:00').toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' })
            : String(v);
        let parts = [];
        if (row.planning_type === 'glass_type_plant_site') {
            const orderCardGt = card.closest('.prod-order-card');
            if (orderCardGt) {
                if (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') {
                    orderCardGt.setAttribute('data-gt-plant-qty', String(row.plant_qty));
                }
                if (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') {
                    orderCardGt.setAttribute('data-gt-site-qty', String(row.site_qty));
                }
            }
            if (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') {
                parts.push('Plant: <strong data-role="plant-qty">' + escHtml(row.plant_qty) + '</strong>');
            }
            if (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') {
                parts.push('Site: <strong data-role="site-qty">' + escHtml(row.site_qty) + '</strong>');
            }
            if (dt) parts.push('Plant Exp: <strong data-role="plant-exp-date">' + escHtml(fmt(dt)) + '</strong>');
            if (cdt) parts.push('Site Exp: <strong data-role="site-exp-date">' + escHtml(fmt(cdt)) + '</strong>');
        } else if (row.planning_type === 'installation') {
            if (row.frame_lifting) card.setAttribute('data-frame-lifting', String(row.frame_lifting));
            if (row.glass_lifting) card.setAttribute('data-glass-lifting', String(row.glass_lifting));
            if (row.pending_side) card.setAttribute('data-pending-side', String(row.pending_side));
            else card.removeAttribute('data-pending-side');
            if (row.reason) card.setAttribute('data-reason', String(row.reason));
            else card.removeAttribute('data-reason');
            const orderCard = card.closest('.prod-order-card');
            const wq = Number(row.window_qty != null ? row.window_qty : (orderCard ? orderCard.getAttribute('data-window-qty') : 0) || 0);
            const frameTxt = row.frame_lifting ? escHtml(row.frame_lifting) : '—';
            const glassTxt = row.glass_lifting ? escHtml(row.glass_lifting) : '—';
            const qtyTxt = (qty !== null && qty !== undefined && qty !== '') ? escHtml(qty) : '—';
            const pendNum = (qty !== null && qty !== undefined && qty !== '')
                ? (row.pending_qty != null ? Number(row.pending_qty) : Math.max(0, wq - Number(qty)))
                : null;
            const showPend = pendNum !== null && pendNum > 0;
            const pendSideLbl = row.pending_side === 'client' ? 'Yes' : (row.pending_side === 'own' ? 'No' : '');
            const pendLblTxt = 'Pending' + (showPend && pendSideLbl ? (' (' + pendSideLbl + ')') : '');
            extraEl.style.display = '';
            let installBody = '';
            if (showPend) {
                installBody = '<tr><td>Frame Lifting</td><td data-role="frame-lifting">' + frameTxt + '</td>'
                    + '<td class="prod-install-qty-lbl">Completed</td><td class="prod-install-qty-val" data-role="qty">' + qtyTxt + '</td></tr>'
                    + '<tr><td>Glass Lifting</td><td data-role="glass-lifting">' + glassTxt + '</td>'
                    + '<td class="prod-install-qty-lbl" data-role="pending-lbl">' + escHtml(pendLblTxt) + '</td><td class="prod-install-qty-val" data-role="pending-qty">' + escHtml(pendNum) + '</td></tr>';
            } else {
                installBody = '<tr><td>Frame Lifting</td><td data-role="frame-lifting">' + frameTxt + '</td>'
                    + '<td rowspan="2" class="prod-install-qty-lbl">Completed</td><td rowspan="2" class="prod-install-qty-val" data-role="qty">' + qtyTxt + '</td></tr>'
                    + '<tr><td>Glass Lifting</td><td data-role="glass-lifting">' + glassTxt + '</td></tr>';
            }
            extraEl.innerHTML = '<table class="prod-install-grid no-datatable" data-role="install-grid" data-no-datatable="1">'
                + '<thead><tr><th colspan="2">Material Lifting</th><th colspan="2">Installation Status</th></tr></thead>'
                + '<tbody>' + installBody + '</tbody></table>';
            parts = null;
            if (statusEl && (row.frame_lifting || row.glass_lifting || (qty !== null && qty !== undefined && qty !== ''))) {
                statusEl.textContent = 'Entered';
                statusEl.classList.add('is-set');
            }
        } else if (row.planning_type === 'glass_received') {
            const grP = (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') ? Number(row.plant_qty) : null;
            const grS = (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') ? Number(row.site_qty) : null;
            const orderCardGr = card.closest('.prod-order-card');
            const orderedPlantLive = Number(row.ordered_plant_qty != null ? row.ordered_plant_qty : (orderCardGr ? (orderCardGr.getAttribute('data-gt-plant-qty') || 0) : 0));
            const orderedSiteLive = Number(row.ordered_site_qty != null ? row.ordered_site_qty : (orderCardGr ? (orderCardGr.getAttribute('data-gt-site-qty') || 0) : 0));
            const showPlantLive = orderedPlantLive > 0 || orderedSiteLive <= 0;
            const showSiteLive = orderedSiteLive > 0 || orderedPlantLive <= 0;
            if (grP !== null || grS !== null) {
                if (IS_GAUTAM_USER && !IS_ADMIN_ROLE && showSiteLive) {
                    parts.push('Site: <strong data-role="site-qty">' + escHtml(grS || 0) + '</strong>');
                } else {
                    if (showPlantLive) parts.push('Plant: <strong data-role="plant-qty">' + escHtml(grP || 0) + '</strong>');
                    if (showSiteLive) parts.push('Site: <strong data-role="site-qty">' + escHtml(grS || 0) + '</strong>');
                    if (showPlantLive && showSiteLive) {
                        const tot = (grP || 0) + (grS || 0);
                        parts.push('Total: <strong data-role="qty">' + escHtml(tot) + '</strong>');
                    }
                }
            } else if (qty !== null && qty !== undefined && qty !== '') {
                parts.push('QTY: <strong data-role="qty">' + escHtml(qty) + '</strong>');
            }
        } else if (row.planning_type === 'expected_completion' && dt) {
            parts.push('Expected: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
        } else if (row.planning_type === 'dispatch' && dt) {
            parts.push('Date: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
        } else if (row.planning_type === 'glass_order') {
            if (row.plant_status_id_raw != null) card.setAttribute('data-plant-status-id', String(row.plant_status_id_raw));
            else if (row.plant_status_id != null) card.setAttribute('data-plant-status-id', String(row.plant_status_id));
            if (row.site_status_id_raw != null) card.setAttribute('data-site-status-id', String(row.site_status_id_raw));
            else if (row.site_status_id != null) card.setAttribute('data-site-status-id', String(row.site_status_id));
            if (row.site_order_date) card.setAttribute('data-site-order-date', String(row.site_order_date));
            else card.removeAttribute('data-site-order-date');
            if (row.site_vendor_id) card.setAttribute('data-site-vendor-id', String(row.site_vendor_id));
            else card.removeAttribute('data-site-vendor-id');
            if (row.site_estimation_no) card.setAttribute('data-site-estimation-no', String(row.site_estimation_no));
            else card.removeAttribute('data-site-estimation-no');
            const plantParts = [];
            if (dt) plantParts.push('Plant Date: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
            if (row.vendor_name) plantParts.push('Plant Vendor: <strong data-role="vendor">' + escHtml(row.vendor_name) + '</strong>');
            if (row.estimation_no) plantParts.push('Plant Est: <strong data-role="estimation">' + escHtml(row.estimation_no) + '</strong>');
            if (row.plant_qty !== null && row.plant_qty !== undefined && row.plant_qty !== '') {
                plantParts.push('Plant Qty: <strong data-role="plant-qty">' + escHtml(row.plant_qty) + '</strong>');
            }
            if (plantParts.length) {
                parts.push(plantParts.join(' · '));
            }
            const sdt = row.site_order_date_disp || row.site_order_date || '';
            const siteParts = [];
            if (sdt) siteParts.push('Site Date: <strong>' + escHtml(fmt(sdt)) + '</strong>');
            if (row.site_vendor_name) siteParts.push('Site Vendor: <strong>' + escHtml(row.site_vendor_name) + '</strong>');
            if (row.site_estimation_no) siteParts.push('Site Est: <strong>' + escHtml(row.site_estimation_no) + '</strong>');
            if (row.site_qty !== null && row.site_qty !== undefined && row.site_qty !== '') {
                siteParts.push('Site Qty: <strong data-role="site-qty">' + escHtml(row.site_qty) + '</strong>');
            }
            if (siteParts.length) {
                parts.push((plantParts.length ? '<br>' : '') + siteParts.join(' · '));
            }
        } else if (row.planning_type === 'final_measurement' && qty !== null && qty !== undefined && qty !== '') {
            parts.push('Measured: <strong data-role="qty">' + escHtml(qty) + '</strong>');
            const sn = String(row.status_name || statusTxt || '').split('·')[0].trim().toLowerCase();
            if (sn === 'partial') {
                const orderCard = card.closest('.prod-order-card');
                const wq = Number(row.window_qty != null ? row.window_qty : (orderCard?.getAttribute('data-window-qty') || 0));
                const pending = row.pending_qty != null ? Number(row.pending_qty) : Math.max(0, wq - Number(qty));
                parts.push('Pending: <strong data-role="pending-qty" class="text-danger">' + escHtml(pending) + '</strong>');
            }
        }
        if (row.planning_type === 'final_measurement' && dt) {
            parts.push('Date: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
        } else if (row.planning_type !== 'final_measurement' && row.planning_type !== 'glass_type_plant_site' && row.planning_type !== 'installation' && row.planning_type !== 'glass_received' && row.planning_type !== 'expected_completion' && row.planning_type !== 'dispatch' && row.planning_type !== 'glass_order') {
            if (dt) parts.push('Received: <strong data-role="date">' + escHtml(fmt(dt)) + '</strong>');
            if (cdt) parts.push('Complete: <strong data-role="complete-date">' + escHtml(fmt(cdt)) + '</strong>');
        }
        if (parts && parts.length) {
            extraEl.style.display = '';
            extraEl.innerHTML = parts.join(' · ');
        }
    }

    const editBtn = card.querySelector('.prod-stage-icon');
    if (editBtn) {
        const orderCard = card.closest('.prod-order-card');
        const projectNo = orderCard?.querySelector?.('.prod-order-no')?.textContent?.trim() || '';
        const mq = Number(row.measured_qty || 0);
        const sd = String(row.status_date || '');
        const cd = String(row.complete_date || '');
        const pq = Number(row.plant_qty || 0);
        const sq = Number(row.site_qty || 0);
        const vid = Number(row.vendor_id || 0);
        const est = String(row.estimation_no || '').replace(/'/g, "\\'");
        const wq = orderCard ? Number(orderCard.getAttribute('data-window-qty') || 0) : 0;
        const needsMi = card.getAttribute('data-needs-measurement-inform') === '1';
        const needsFpa = card.getAttribute('data-needs-fpa') === '1';
        const needsFpsComp = card.getAttribute('data-needs-fps-complete') === '1';
        const needsDd = card.getAttribute('data-needs-dolly-disha') === '1';
        const needsCc = card.getAttribute('data-needs-cross-check') === '1';
        const needsPpr = card.getAttribute('data-needs-ppr') === '1';
        const needsQcPriors = card.getAttribute('data-needs-qc-priors') === '1';
        const needsDisp = card.getAttribute('data-needs-dispatch') === '1';
        const miOk = !needsMi || (orderCard && orderCard.getAttribute('data-measurement-inform-set') === '1');
        const fpaOk = !needsFpa || (orderCard && orderCard.getAttribute('data-fpa-set') === '1');
        const fpsOk = !needsFpsComp || orderFpsComplete(orderCard);
        const ddOk = !needsDd || (orderCard && orderCard.getAttribute('data-dolly-disha-set') === '1');
        const ccOk = !needsCc || (orderCard && orderCard.getAttribute('data-cross-check-set') === '1');
        const pprOk = !needsPpr || (orderCard && orderCard.getAttribute('data-ppr-set') === '1');
        const qcOk = !needsQcPriors || (orderCard && orderCard.getAttribute('data-qc-priors-set') === '1');
        const dispOk = !needsDisp || (orderCard && orderCard.getAttribute('data-dispatch-set') === '1');
        const unlocked = miOk && fpaOk && fpsOk && ddOk && ccOk && pprOk && qcOk && dispOk;
        const openCall = "openPlanningUpdate(" + Number(row.order_id) + ", '" + String(projectNo).replace(/'/g, "\\'") + "', '" + String(row.planning_type).replace(/'/g, "\\'") + "', " + Number(row.status_id || 0) + ", " + mq + ", '" + sd.replace(/'/g, "\\'") + "', " + wq + ", '" + cd.replace(/'/g, "\\'") + "', " + pq + ", " + sq + ", " + vid + ", '" + est + "')";
        if (!editBtn.classList.contains('is-clear')) editBtn.setAttribute('data-open-call', openCall);
        if (needsFpa && !fpaOk) {
            setStageToastLock(card, fpaPendingLockMsg(orderCard), stageOwnerName('final_production_approval'));
        } else if (needsPpr && !pprOk) {
            const pprPerson = stageOwnerName('production_planning_report');
            const pprLockMsg = stageLockPendingMsg(pprPerson, projectLabelFromOrderCard(orderCard));
            card.classList.add('is-stage-locked');
            card.setAttribute('data-lock-person', pprPerson);
            card.setAttribute('data-lock-msg', pprLockMsg);
            editBtn.disabled = false;
            editBtn.classList.add('is-locked');
            editBtn.title = pprLockMsg;
            editBtn.setAttribute('data-role', 'lock-toast-btn');
            editBtn.setAttribute('onclick', 'return false;');
        } else if (needsQcPriors && !qcOk) {
            syncQualityCheckLock(orderCard);
        } else if (needsFpsComp && !fpsOk) {
            setStageToastLock(card, fpsPendingLockMsg(), stageOwnerName('final_production_size'));
        } else if (needsDisp && !dispOk) {
            setStageToastLock(card, dispatchPendingLockMsg(), stageOwnerName('dispatch'));
        } else if (needsCc && !ccOk) {
            setStageToastLock(card, crossCheckPendingLockMsg(), stageOwnerName('production_report_cross_check'));
        } else if (needsDd && !ddOk) {
            setStageToastLock(card, dollyDishaPendingLockMsg(), '');
        } else if (needsMi && !miOk) {
            setStageToastLock(card, miPendingLockMsg(), stageOwnerName('measurement_inform'));
        } else {
            if (!needsQcPriors) {
                card.classList.remove('is-stage-locked');
                card.removeAttribute('data-lock-person');
                card.removeAttribute('data-lock-msg');
            }
            editBtn.classList.remove('is-locked');
            editBtn.disabled = !unlocked;
            editBtn.title = unlocked ? 'Update' : '';
            editBtn.setAttribute('onclick', (unlocked ? '' : 'return false;') + openCall);
        }
    }

    if (card.getAttribute('data-show-meta') === '1') {
        const byEl = card.querySelector('[data-role="by"]');
        if (byEl) {
            if (row.by) {
                byEl.style.display = '';
                if (IS_ADMIN_VIEW) {
                    byEl.classList.add('is-admin-entry');
                    byEl.innerHTML = '<span class="prod-entry-chip"><i class="bi bi-person-fill"></i> ' + escHtml(row.by) + '</span>'
                        + (row.at ? ('<span class="prod-entry-at">' + escHtml(row.at) + '</span>') : '');
                } else {
                    byEl.innerHTML = 'Latest: <strong>' + escHtml(row.by) + '</strong>' + (row.at ? (' · ' + escHtml(row.at)) : '');
                }
            } else {
                byEl.style.display = 'none';
                byEl.innerHTML = '';
            }
        }
        // Only rewrite history when payload includes it (avoid wiping on light polls)
        if (Object.prototype.hasOwnProperty.call(row, 'history')) {
            const histEmpty = card.querySelector('[data-role="history-empty"]');
            const histList = card.querySelector('[data-role="history-list"]');
            const hist = Array.isArray(row.history) ? row.history : [];
            if (histList && histEmpty) {
                if (!hist.length) {
                    histEmpty.style.display = '';
                    histList.style.display = 'none';
                    histList.innerHTML = '';
                } else {
                    histEmpty.style.display = 'none';
                    histList.style.display = '';
                    const isGlassOrderHist = card.getAttribute('data-planning-type') === 'glass_order';
                    const isGlassTypeHist = card.getAttribute('data-planning-type') === 'glass_type_plant_site';
                    const isGlassReceivedHist = card.getAttribute('data-planning-type') === 'glass_received';
                    const histOrderCard = card.closest('.prod-order-card');
                    const orderedSiteHist = Number(histOrderCard ? (histOrderCard.getAttribute('data-gt-site-qty') || 0) : 0);
                    const orderedPlantHist = Number(histOrderCard ? (histOrderCard.getAttribute('data-gt-plant-qty') || 0) : 0);
                    const hidePlantHist = isGlassReceivedHist && IS_GAUTAM_USER && !IS_ADMIN_ROLE && (orderedSiteHist > 0 || orderedPlantHist <= 0);
                    histList.innerHTML = hist.map(h => {
                        let fromRaw = isGlassReceivedHist ? filterGlassReceivedHistorySides(h.from || '—', histOrderCard) : (h.from || '—');
                        let toRaw = isGlassReceivedHist ? filterGlassReceivedHistorySides(h.to || '—', histOrderCard) : (h.to || '—');
                        if (hidePlantHist) fromRaw = stripGlassReceivedPlantHistory(fromRaw);
                        if (hidePlantHist) toRaw = stripGlassReceivedPlantHistory(toRaw);
                        if (isGlassTypeHist && String(fromRaw).trim().toLowerCase() === 'entered') fromRaw = '—';
                        const fromHtml = isGlassOrderHist
                            ? ((fromRaw && fromRaw !== '—') ? '' : '—')
                            : escHtml(fromRaw);
                        const toHtml = isGlassOrderHist
                            ? ((toRaw && toRaw !== '—') ? renderGlassOrderHistoryHtml(toRaw) : '—')
                            : escHtml(toRaw);
                        const changeHtml = isGlassTypeHist
                            ? `<strong>${toHtml}</strong>`
                            : `<span>${fromHtml}</span> → <strong>${toHtml}</strong>`;
                        return `
                        <li>
                            <div class="prod-hist-change">${changeHtml}</div>
                            <div class="prod-hist-meta">${escHtml(h.by || '—')} · ${escHtml(h.at || '—')}</div>
                        </li>`;
                    }).join('');
                }
            }
        }
    }

    if (card) {
        if (row.updated_by_id) card.setAttribute('data-entry-by', String(row.updated_by_id));
        syncHoldActionField(card, row);
    }
}

function syncHoldActionField(card, row) {
    if (!card) return;
    const orderCard = card.closest('.prod-order-card');
    const hold = !!(orderCard && orderCard.getAttribute('data-fpa-hold') === '1');
    const byId = Number(card.getAttribute('data-entry-by') || 0);
    const type = card.getAttribute('data-planning-type') || '';
    const entered = card.classList.contains('is-entered');
    const isOwner = byId > 0 && byId === CURRENT_USER_ID;
    const showEdit = hold && entered && type !== 'final_production_approval' && isOwner;
    const showAdmin = hold && entered && type !== 'final_production_approval' && IS_ADMIN_ROLE && !isOwner;
    let editEl = card.querySelector('[data-role="hold-action-wrap"]');
    let viewEl = card.querySelector('[data-role="hold-action-view"]');
    if (showEdit) {
        if (viewEl) viewEl.remove();
        if (!editEl) {
            editEl = document.createElement('div');
            editEl.className = 'prod-hold-action';
            editEl.setAttribute('data-role', 'hold-action-wrap');
            editEl.innerHTML = '<label class="prod-hold-action-label">Action Taken as per Hold</label>'
                + '<textarea class="prod-hold-action-input" data-role="hold-action-input" maxlength="500" rows="2" placeholder="Enter action taken"></textarea>'
                + '<button type="button" class="prod-hold-action-save" data-role="hold-action-save" onclick="saveHoldAction(this)">Save</button>';
            const statusEl = card.querySelector('[data-role="status"]');
            if (statusEl && statusEl.parentNode) statusEl.insertAdjacentElement('afterend', editEl);
            const ta = editEl.querySelector('[data-role="hold-action-input"]');
            if (ta && row && row.hold_action) ta.value = String(row.hold_action);
        }
    } else if (editEl) {
        editEl.remove();
    }
    if (showAdmin) {
        if (!viewEl) {
            viewEl = document.createElement('div');
            viewEl.className = 'prod-hold-action is-readonly';
            viewEl.setAttribute('data-role', 'hold-action-view');
            viewEl.innerHTML = '<div class="prod-hold-action-label">Action Taken as per Hold</div><div class="prod-hold-action-text">Not entered yet</div>';
            const statusEl = card.querySelector('[data-role="status"]');
            if (statusEl && statusEl.parentNode) statusEl.insertAdjacentElement('afterend', viewEl);
        }
        const textEl = viewEl.querySelector('.prod-hold-action-text');
        if (textEl && row && Object.prototype.hasOwnProperty.call(row, 'hold_action')) {
            const saved = String(row.hold_action || '').trim();
            textEl.textContent = saved !== '' ? saved : 'Not entered yet';
        }
    } else if (viewEl) {
        viewEl.remove();
    }
}

async function saveHoldAction(btn) {
    const card = btn && btn.closest ? btn.closest('.prod-stage-card') : null;
    const ta = card ? card.querySelector('[data-role="hold-action-input"]') : null;
    if (!card || !ta) return;
    const text = String(ta.value || '').trim();
    if (!text) {
        if (typeof showToast === 'function') showToast('Please enter the action taken as per hold.', 'warning', 2500);
        else alert('Please enter the action taken as per hold.');
        return;
    }
    btn.disabled = true;
    try {
        const fd = new FormData();
        fd.set('action', 'save_hold_action');
        fd.set('ajax', '1');
        fd.set('order_id', card.getAttribute('data-order-id') || '');
        fd.set('planning_type', card.getAttribute('data-planning-type') || '');
        fd.set('hold_action', text);
        const res = await fetch(window.location.href, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();
        if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Could not save.');
        if (typeof showToast === 'function') showToast(data.msg || 'Action taken as per hold saved.', 'success', 2500);
    } catch (err) {
        const msg = (err && err.message) ? err.message : 'Could not save.';
        if (typeof showToast === 'function') showToast(msg, 'error', 3000);
        else alert(msg);
    } finally {
        btn.disabled = false;
    }
}

async function refreshPlanningLive(forceHistory) {
    try {
        planningLiveTick += 1;
        const ids = getVisibleOrderIds();
        if (!ids.length) return;
        const withHistory = forceHistory || (planningLiveTick % 3 === 0) ? '1' : '0';
        const url = PLANNING_LIVE_URL + '&order_ids=' + encodeURIComponent(ids.join(',')) + '&with_history=' + withHistory;
        const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
        const data = await res.json();
        if (!data || !data.ok || !Array.isArray(data.rows)) return;
        const fpaApprovedMap = (data.fpa_approved && typeof data.fpa_approved === 'object') ? data.fpa_approved : {};
        if (!IS_SUPER_ADMIN) {
            Object.keys(fpaApprovedMap).forEach(function (oid) {
                const orderCard = document.querySelector('.prod-order-card[data-order-id="' + oid + '"]');
                if (!orderCard) return;
                const next = String(fpaApprovedMap[oid]) === '1' ? '1' : '0';
                if (orderCard.getAttribute('data-fpa-set') === next) return;
                orderCard.setAttribute('data-fpa-set', next);
                syncFpaGateLocks(orderCard);
            });
        }
        data.rows.forEach(applyPlanningLiveRow);
        document.querySelectorAll('.prod-order-card').forEach(function (orderCard) {
            syncQtyIntimatedHeadChips(orderCard, null);
        });
        let holdReleased = false;
        const holdMap = (data.fpa_holds && typeof data.fpa_holds === 'object') ? data.fpa_holds : {};
        Object.keys(holdMap).forEach(function (oid) {
            const orderCard = document.querySelector('.prod-order-card[data-order-id="' + oid + '"]');
            if (!orderCard) return;
            const wasHold = orderCard.getAttribute('data-fpa-hold') === '1';
            const isHold = String(holdMap[oid]) === '1';
            orderCard.setAttribute('data-fpa-hold', isHold ? '1' : '0');
            if (!IS_ADMIN_ROLE && isHold) syncFpaHoldLocks(orderCard);
            if (!IS_ADMIN_ROLE && wasHold && !isHold) holdReleased = true;
        });
        if (holdReleased) {
            location.reload();
            return;
        }
        document.querySelectorAll('.prod-order-card[data-fpa-hold="1"]').forEach(syncFpaHoldLocks);
    } catch (e) {}
}

(function () {
    const statusSel = document.getElementById('pu_status_id');
    if (statusSel) {
        statusSel.addEventListener('change', function () {
            syncFinalMeasurementFields();
            syncStatusWiseDateFields();
            syncInstallationPending();
        });
        if (window.jQuery) {
            jQuery(statusSel).on('select2:select select2:clear change', function () {
                syncFinalMeasurementFields();
                syncStatusWiseDateFields();
                syncInstallationPending();
            });
        }
    }
    const qtyInput = document.getElementById('pu_measured_qty');
    if (qtyInput) {
        qtyInput.addEventListener('input', function () {
            syncFinalMeasurementStatusFromQty();
            syncInstallationPending();
        });
        qtyInput.addEventListener('change', function () {
            syncFinalMeasurementStatusFromQty();
            syncInstallationPending();
        });
    }

    const pendClientEl = document.getElementById('pu_pending_client');
    const pendOwnEl = document.getElementById('pu_pending_own');
    if (pendClientEl) {
        pendClientEl.addEventListener('change', function () {
            if (pendClientEl.checked) syncInstallPendingSide('client');
            else if (!pendOwnEl?.checked) syncInstallPendingSide('');
        });
    }
    if (pendOwnEl) {
        pendOwnEl.addEventListener('change', function () {
            if (pendOwnEl.checked) syncInstallPendingSide('own');
            else if (!pendClientEl?.checked) syncInstallPendingSide('');
        });
    }

    const form = document.querySelector('#planningUpdateModal form');
    if (form) {
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            if (!validateFinalMeasurementPartialQty()) return;
            const planType = document.getElementById('pu_planning_type')?.value || '';
            if (planType === 'installation') {
                syncInstallationPending();
                const wq = Number(document.getElementById('pu_window_qty')?.value || 0);
                const cqEl = document.getElementById('pu_install_completed_qty');
                const cq = Number(cqEl?.value || 0);
                if (wq > 0 && cq > wq) {
                    if (cqEl) cqEl.value = String(wq);
                    if (typeof showToast === 'function') {
                        showToast('Completed quantity cannot exceed total windows (' + wq + ').', 'warning', 3000);
                    } else {
                        alert('Completed quantity cannot exceed total windows (' + wq + ').');
                    }
                    return;
                }
                const cEl = document.getElementById('pu_pending_client');
                const oEl = document.getElementById('pu_pending_own');
                if (cEl?.checked) syncInstallPendingSide('client');
                else if (oEl?.checked) syncInstallPendingSide('own');
            }
            const fd = new FormData(form);
            fd.set('ajax', '1');
            const btn = form.querySelector('button[type="submit"]');
            if (btn) btn.disabled = true;
            try {
                const res = await fetch(window.location.href, {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await res.json();
                if (!data || !data.ok) throw new Error((data && data.msg) ? data.msg : 'Update failed');
                applyPlanningLiveRow(data);
                const modalEl = document.getElementById('planningUpdateModal');
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
                if (typeof showToast === 'function') showToast(data.msg || 'Updated', 'success', 2500);
                refreshPlanningLive(true);
                if (typeof window._syncPendingEntryNotif === 'function') window._syncPendingEntryNotif();
            } catch (err) {
                if (typeof showToast === 'function') showToast(err.message || 'Update failed', 'error', 3000);
                else alert(err.message || 'Update failed.');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    // Pending entry → bell notification (no popup)
    if (!IS_ADMIN_VIEW) {
        window._syncPendingEntryNotif = function () {
            if (typeof window.refreshTopbarNotifications === 'function') {
                window.refreshTopbarNotifications(true);
            }
        };
        setTimeout(() => window._syncPendingEntryNotif(), 900);
    }

    refreshPlanningLive(true);
    setInterval(() => refreshPlanningLive(false), 8000);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') refreshPlanningLive(true);
    });
})();
</script>

<?php include dirname(__DIR__) . '/includes/footer.php'; ?>
