<?php
/**
 * Production & Recent Schema Migration Script
 * Run via browser: http://localhost/php-Dowera-Systems/production_migration_2026_12.php
 * Safe & idempotent — can be run multiple times on local or live DB.
 */

defined('BASEPATH') or define('BASEPATH', true);
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';

$results = [];

function runMigrationStep(PDO $pdo, string $label, callable $fn, array &$results): void {
    try {
        $msg = $fn($pdo);
        $results[] = ['ok' => true, 'label' => $label, 'msg' => $msg ?: 'OK'];
    } catch (Throwable $e) {
        $results[] = ['ok' => false, 'label' => $label, 'msg' => $e->getMessage()];
    }
}

function ensureColumnExists(PDO $pdo, string $table, string $column, string $alterSql): string {
    try {
        $pdo->query("SELECT `$column` FROM `$table` LIMIT 1");
        return "Already exists";
    } catch (Throwable $e) {
        $pdo->exec($alterSql);
        return "Added column `$column`";
    }
}

// 0. production_orders.installation_client_scope & silicon_color_id
runMigrationStep($pdo, 'production_orders.installation_client_scope', fn($p) =>
    ensureColumnExists($p, 'production_orders', 'installation_client_scope',
        "ALTER TABLE `production_orders` ADD COLUMN `installation_client_scope` TINYINT(1) NOT NULL DEFAULT 0 AFTER `site_clearance`"),
    $results
);
runMigrationStep($pdo, 'production_orders.silicon_color_id', fn($p) =>
    ensureColumnExists($p, 'production_orders', 'silicon_color_id',
        "ALTER TABLE `production_orders` ADD COLUMN `silicon_color_id` INT(11) DEFAULT NULL AFTER `coating_shade_id`"),
    $results
);
runMigrationStep($pdo, 'silicon_colors table & defaults', function ($p) {
    ensureSiliconColorsSchema($p);
    return 'Ready (Black, White, Grey, Brown, Sales person will inform, Transparent)';
}, $results);
runMigrationStep($pdo, 'leave_types & leaves tables + permissions', function ($p) {
    ensureLeavesSchema($p);
    return 'Ready (Emergency Leave + notifications.reference_type=leave)';
}, $results);

// 1. production_order_planning: Check List Sign (pending_side) + lifting columns + reason
runMigrationStep($pdo, 'production_order_planning.reason', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'reason',
        "ALTER TABLE `production_order_planning` ADD COLUMN `reason` TEXT DEFAULT NULL AFTER `estimation_no`"),
    $results
);
runMigrationStep($pdo, 'production_order_planning.site_order_date', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'site_order_date',
        "ALTER TABLE `production_order_planning` ADD COLUMN `site_order_date` DATE DEFAULT NULL AFTER `estimation_no`"),
    $results
);
runMigrationStep($pdo, 'production_order_planning.site_vendor_id', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'site_vendor_id',
        "ALTER TABLE `production_order_planning` ADD COLUMN `site_vendor_id` INT(11) DEFAULT NULL AFTER `site_order_date`"),
    $results
);
runMigrationStep($pdo, 'production_order_planning.site_estimation_no', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'site_estimation_no',
        "ALTER TABLE `production_order_planning` ADD COLUMN `site_estimation_no` VARCHAR(120) DEFAULT NULL AFTER `site_vendor_id`"),
    $results
);
runMigrationStep($pdo, 'planning_type_roles.glass_received -> Gautam', function ($p) {
    $fmRoleId = (int) ($p->query("SELECT id FROM roles WHERE role_slug = 'final_measurement_planning' LIMIT 1")->fetchColumn() ?: 0);
    if ($fmRoleId > 0) {
        $p->prepare("INSERT IGNORE INTO planning_type_roles (planning_type, role_id) VALUES ('glass_received', ?)")->execute([$fmRoleId]);
        return 'Mapped glass_received to Gautam';
    }
    return 'Role not found (skipped)';
}, $results);

runMigrationStep($pdo, 'production_order_planning.remark→reason', function ($p) {
    try {
        $p->query("SELECT `reason` FROM production_order_planning LIMIT 1");
    } catch (Throwable $e) {
        try {
            $p->query("SELECT `remark` FROM production_order_planning LIMIT 1");
            $p->exec("ALTER TABLE `production_order_planning` CHANGE COLUMN `remark` `reason` TEXT DEFAULT NULL");
            return "Renamed remark → reason";
        } catch (Throwable $e2) {
            throw $e2;
        }
    }
    try {
        $p->query("SELECT `remark` FROM production_order_planning LIMIT 1");
        $p->exec("UPDATE production_order_planning SET reason = remark WHERE (reason IS NULL OR reason = '') AND remark IS NOT NULL AND remark <> ''");
        $p->exec("ALTER TABLE `production_order_planning` DROP COLUMN `remark`");
        return "Migrated remark data into reason";
    } catch (Throwable $e) {
        return "Already migrated";
    }
}, $results);

runMigrationStep($pdo, 'production_order_planning.frame_lifting', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'frame_lifting',
        "ALTER TABLE `production_order_planning` ADD COLUMN `frame_lifting` VARCHAR(40) DEFAULT NULL AFTER `reason`"),
    $results
);

runMigrationStep($pdo, 'production_order_planning.glass_lifting', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'glass_lifting',
        "ALTER TABLE `production_order_planning` ADD COLUMN `glass_lifting` VARCHAR(40) DEFAULT NULL AFTER `frame_lifting`"),
    $results
);

runMigrationStep($pdo, 'production_order_planning.pending_side (Check List Sign)', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'pending_side',
        "ALTER TABLE `production_order_planning` ADD COLUMN `pending_side` VARCHAR(20) DEFAULT NULL AFTER `glass_lifting`"),
    $results
);

runMigrationStep($pdo, 'production_order_planning.hold_action', fn($p) =>
    ensureColumnExists($p, 'production_order_planning', 'hold_action',
        "ALTER TABLE `production_order_planning` ADD COLUMN `hold_action` TEXT DEFAULT NULL AFTER `pending_side`"),
    $results
);

runMigrationStep($pdo, 'planning_type_users table', function (PDO $p): string {
    $p->exec("
        CREATE TABLE IF NOT EXISTS `planning_type_users` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `planning_type` varchar(50) NOT NULL,
            `user_id` int(11) NOT NULL,
            `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_planning_user` (`planning_type`, `user_id`),
            KEY `idx_ptu_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    return 'Ready';
}, $results);

runMigrationStep($pdo, 'Production Dashboard view + Production Orders add rights', function (PDO $p): string {
    ensureProductionMenuRights($p);
    $dash = $p->query("SELECT id FROM permissions WHERE module = 'production_dashboard' AND permission_key = 'view' LIMIT 1")->fetchColumn();
    if (!$dash) {
        throw new Exception('Production Dashboard view permission missing');
    }
    $addLabel = $p->query("SELECT label FROM permissions WHERE module = 'production' AND permission_key = 'add' ORDER BY id DESC LIMIT 1")->fetchColumn();
    return 'Dashboard view ready. Production Orders add: ' . (string) $addLabel;
}, $results);

// 2. glass_vendors: contact_person, phone, address + drop gst_number
runMigrationStep($pdo, 'glass_vendors.contact_person', fn($p) =>
    ensureColumnExists($p, 'glass_vendors', 'contact_person',
        "ALTER TABLE `glass_vendors` ADD COLUMN `contact_person` VARCHAR(150) DEFAULT NULL AFTER `vendor_name`"),
    $results
);

runMigrationStep($pdo, 'glass_vendors.phone', fn($p) =>
    ensureColumnExists($p, 'glass_vendors', 'phone',
        "ALTER TABLE `glass_vendors` ADD COLUMN `phone` VARCHAR(30) DEFAULT NULL AFTER `contact_person`"),
    $results
);

runMigrationStep($pdo, 'glass_vendors.address', fn($p) =>
    ensureColumnExists($p, 'glass_vendors', 'address',
        "ALTER TABLE `glass_vendors` ADD COLUMN `address` TEXT DEFAULT NULL AFTER `phone`"),
    $results
);

runMigrationStep($pdo, 'glass_vendors drop gst_number (if exists)', function (PDO $p): string {
    try {
        $p->query("SELECT `gst_number` FROM `glass_vendors` LIMIT 1");
        $p->exec("ALTER TABLE `glass_vendors` DROP COLUMN `gst_number`");
        return "Dropped column `gst_number`";
    } catch (Throwable $e) {
        return "Already removed";
    }
}, $results);

// 3. notifications.read_at (for 10-min reminder cooldown)
runMigrationStep($pdo, 'notifications.read_at', fn($p) =>
    ensureColumnExists($p, 'notifications', 'read_at',
        "ALTER TABLE `notifications` ADD COLUMN `read_at` DATETIME NULL DEFAULT NULL AFTER `is_read`"),
    $results
);

// 4. planning_status_masters: color1, color2, text_color
runMigrationStep($pdo, 'planning_status_masters.color1', fn($p) =>
    ensureColumnExists($p, 'planning_status_masters', 'color1',
        "ALTER TABLE `planning_status_masters` ADD COLUMN `color1` VARCHAR(20) DEFAULT '#3b82f6' AFTER `display_order`"),
    $results
);

runMigrationStep($pdo, 'planning_status_masters.color2', fn($p) =>
    ensureColumnExists($p, 'planning_status_masters', 'color2',
        "ALTER TABLE `planning_status_masters` ADD COLUMN `color2` VARCHAR(20) DEFAULT '#1d4ed8' AFTER `color1`"),
    $results
);

runMigrationStep($pdo, 'planning_status_masters.text_color', fn($p) =>
    ensureColumnExists($p, 'planning_status_masters', 'text_color',
        "ALTER TABLE `planning_status_masters` ADD COLUMN `text_color` VARCHAR(20) DEFAULT '#ffffff' AFTER `color2`"),
    $results
);

// 5. planning_status_masters: Capitalize "Sent for coating"
runMigrationStep($pdo, 'planning_status_masters.material_coating capitalization', function (PDO $p): string {
    $st = $p->prepare("UPDATE `planning_status_masters` SET `status_name` = 'Sent for coating' WHERE `type` = 'material_coating' AND BINARY `status_name` = 'sent for coating'");
    $st->execute();
    return $st->rowCount() > 0 ? "Updated {$st->rowCount()} row(s)" : "Already up to date";
}, $results);

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Dowera Production Migration</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; background: #0f172a; color: #e2e8f0; padding: 2rem; }
        .box { max-width: 760px; margin: 0 auto; background: #1e293b; border: 1px solid #334155; border-radius: 12px; padding: 1.5rem; }
        h2 { margin-top: 0; font-size: 1.25rem; }
        table { width: 100%; border-collapse: collapse; margin-top: 1rem; font-size: 0.9rem; }
        th, td { padding: 0.6rem 0.75rem; border-bottom: 1px solid #334155; text-align: left; }
        .ok { color: #4ade80; font-weight: 600; }
        .err { color: #f87171; font-weight: 600; }
    </style>
</head>
<body>
<div class="box">
    <h2>Database Migration Result (<?= htmlspecialchars($db_name) ?>)</h2>
    <table>
        <thead>
            <tr>
                <th>Migration Step</th>
                <th>Status</th>
                <th>Detail</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($results as $r): ?>
            <tr>
                <td><?= htmlspecialchars($r['label']) ?></td>
                <td class="<?= $r['ok'] ? 'ok' : 'err' ?>"><?= $r['ok'] ? 'PASS' : 'FAIL' ?></td>
                <td><?= htmlspecialchars($r['msg']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</body>
</html>

