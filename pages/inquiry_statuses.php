<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Inquiry Status Master';
$activeNav = 'inquiry_statuses';

requireAuth();

// Ensure inquiry-status-master permissions exist in DB for role mapping.
try {
    $permSeed = [
        ['inquiry_statuses','view','View Inquiry Status Master'],
        ['inquiry_statuses','edit','Manage Inquiry Status Master'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (module, permission_key, label) VALUES (?,?,?)");
    foreach ($permSeed as $p) $ins->execute($p);
} catch (Throwable $e) {}

requirePermission('inquiry_statuses', 'view');
$canManageInqStatus = can('inquiry_statuses', 'edit');

// ── Auto-create table if not exists ──────────────────────────
$pdo->exec("
CREATE TABLE IF NOT EXISTS `inquiry_statuses` (
    `id`            int(11)      NOT NULL AUTO_INCREMENT,
    `type`          enum('Inquiry','Followup') NOT NULL DEFAULT 'Inquiry',
    `status_name`   varchar(100) NOT NULL,
    `display_order` int(11)      DEFAULT 1,
    `color1`        varchar(20)  DEFAULT '#3b82f6',
    `color2`        varchar(20)  DEFAULT '#1d4ed8',
    `text_color`    varchar(20)  DEFAULT '#ffffff',
    `is_default`    tinyint(1)   DEFAULT 0,
    `is_active`     tinyint(1)   DEFAULT 1,
    `created_at`    timestamp    DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    timestamp    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// ── Seed defaults if empty, also fix stale names ─────────────
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM inquiry_statuses")->fetchColumn();
// Check for stale seeds (old "New Lead" or "Proposal" that don't match DB enum)
$staleCheck = (int)$pdo->query("SELECT COUNT(*) FROM inquiry_statuses WHERE status_name IN ('New Lead','Proposal')")->fetchColumn();
if ($staleCheck > 0) {
    // Reset to correct values matching the inquiries.status enum
    $pdo->exec("TRUNCATE TABLE inquiry_statuses");
    $cnt = 0;
}
if ($cnt === 0) {
    $seeds = [
        // Inquiry statuses — MUST match inquiries.status enum exactly
        ['Inquiry',  'New',         1, '#1d4ed8', '#1e3a8a', '#ffffff', 1],
        ['Inquiry',  'In Progress', 2, '#d97706', '#92400e', '#ffffff', 0],
        ['Inquiry',  'Qualified',   3, '#7c3aed', '#5b21b6', '#ffffff', 0],
        ['Inquiry',  'Won',         4, '#059669', '#064e3b', '#ffffff', 0],
        ['Inquiry',  'Lost',        5, '#dc2626', '#7f1d1d', '#ffffff', 0],
        ['Inquiry',  'On Hold',     6, '#f97316', '#7c2d12', '#ffffff', 0],
        ['Inquiry',  'Unqualified', 7, '#6b7280', '#374151', '#ffffff', 0],
        // Followup statuses
        ['Followup', 'Connected',   1, '#10b981', '#064e3b', '#ffffff', 0],
        ['Followup', 'Open',        2, '#3b82f6', '#1e3a8a', '#ffffff', 1],
        ['Followup', 'Closed',      3, '#ef4444', '#7f1d1d', '#ffffff', 0],
    ];
    $ins = $pdo->prepare("INSERT INTO inquiry_statuses (type,status_name,display_order,color1,color2,text_color,is_default) VALUES (?,?,?,?,?,?,?)");
    foreach ($seeds as $s) $ins->execute($s);
}

// ── AJAX handlers ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $a = $_POST['ajax_action'];

    if ($a === 'save') {
        if (!$canManageInqStatus) { echo json_encode(['ok'=>false,'msg'=>'Permission denied']); exit; }
        $id     = (int)($_POST['id'] ?? 0);
        $type   = $_POST['type']   ?? 'Inquiry';
        $name   = trim($_POST['status_name'] ?? '');
        $order  = (int)($_POST['display_order'] ?? 1);
        $c1     = $_POST['color1']      ?? '#3b82f6';
        $c2     = $_POST['color2']      ?? '#1d4ed8';
        $tc     = $_POST['text_color']  ?? '#ffffff';
        $active = (int)($_POST['is_active'] ?? 1);
        $def    = (int)($_POST['is_default'] ?? 0);

        if (!$name) { echo json_encode(['ok'=>false,'msg'=>'Status name is required']); exit; }

        if ($id > 0) {
            $pdo->prepare("UPDATE inquiry_statuses SET type=?,status_name=?,display_order=?,color1=?,color2=?,text_color=?,is_active=?,is_default=? WHERE id=?")
                ->execute([$type,$name,$order,$c1,$c2,$tc,$active,$def,$id]);
            echo json_encode(['ok'=>true,'msg'=>"Status '$name' updated"]);
        } else {
            $pdo->prepare("INSERT INTO inquiry_statuses (type,status_name,display_order,color1,color2,text_color,is_active,is_default) VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$type,$name,$order,$c1,$c2,$tc,$active,$def]);
            echo json_encode(['ok'=>true,'msg'=>"Status '$name' created"]);
        }
        exit;
    }

    if ($a === 'delete') {
        if (!$canManageInqStatus) { echo json_encode(['ok'=>false,'msg'=>'Permission denied']); exit; }
        $id = (int)($_POST['id'] ?? 0);
        $def = (int)$pdo->query("SELECT is_default FROM inquiry_statuses WHERE id=$id")->fetchColumn();
        if ($def) { echo json_encode(['ok'=>false,'msg'=>'Cannot delete a default status']); exit; }
        $pdo->prepare("DELETE FROM inquiry_statuses WHERE id=?")->execute([$id]);
        echo json_encode(['ok'=>true,'msg'=>'Status deleted']);
        exit;
    }

    if ($a === 'toggle_active') {
        if (!$canManageInqStatus) { echo json_encode(['ok'=>false,'msg'=>'Permission denied']); exit; }
        $id  = (int)($_POST['id'] ?? 0);
        $cur = (int)$pdo->query("SELECT is_active FROM inquiry_statuses WHERE id=$id")->fetchColumn();
        $pdo->prepare("UPDATE inquiry_statuses SET is_active=? WHERE id=?")->execute([1-$cur,$id]);
        echo json_encode(['ok'=>true,'is_active'=>1-$cur]);
        exit;
    }

    if ($a === 'get') {
        $id = (int)($_POST['id'] ?? 0);
        $r  = $pdo->prepare("SELECT * FROM inquiry_statuses WHERE id=?");
        $r->execute([$id]);
        echo json_encode($r->fetch(PDO::FETCH_ASSOC));
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']);
    exit;
}

// ── Fetch all statuses ────────────────────────────────────────
$statuses = $pdo->query("SELECT * FROM inquiry_statuses ORDER BY type, display_order ASC")->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<style>
/* ══════════════════════════════════════
   INQUIRY STATUS MASTER
   ══════════════════════════════════════ */

/* Toolbar */
.ism-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 0.75rem;
    margin-bottom: 1.25rem;
}

/* Status Table */
.ism-table-wrap { overflow-x: auto; }
.ism-table { width: 100%; border-collapse: collapse; font-size: 0.84rem; }
.ism-table thead tr { border-bottom: 2px solid var(--border); }
.ism-table thead th {
    padding: 0.85rem 1rem;
    text-align: left;
    font-size: 0.67rem;
    font-weight: 800;
    letter-spacing: 1.2px;
    text-transform: uppercase;
    color: var(--red-primary);
    white-space: nowrap;
    background: rgba(204,0,0,0.04);
}
.ism-table tbody tr { border-bottom: 1px solid var(--border); transition: background 0.15s; }
.ism-table tbody tr:last-child { border-bottom: none; }
.ism-table tbody tr:hover { background: rgba(255,255,255,0.02); }
[data-theme="light"] .ism-table tbody tr:hover { background: rgba(0,0,0,0.02); }
.ism-table td { padding: 0.85rem 1rem; vertical-align: middle; color: var(--text-primary); }

/* Type badge */
.type-badge-inq  { background: rgba(59,130,246,0.12);  color: #60a5fa; border:1px solid rgba(59,130,246,0.2);  padding:3px 10px; border-radius:6px; font-size:0.7rem; font-weight:700; }
.type-badge-fol  { background: rgba(16,185,129,0.12);  color: #34d399; border:1px solid rgba(16,185,129,0.2);  padding:3px 10px; border-radius:6px; font-size:0.7rem; font-weight:700; }

/* Color swatch */
.color-swatch-row { display: flex; align-items: center; gap: 0.4rem; }
.color-swatch {
    width: 80px; height: 18px;
    border-radius: 4px;
    border: 1px solid rgba(255,255,255,0.08);
    display: inline-block;
    flex-shrink: 0;
}
.color-swatch-val { font-family: monospace; font-size: 0.72rem; color: var(--text-faint); }

/* Preview badge */
.preview-badge {
    padding: 5px 14px;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 700;
    display: inline-block;
    white-space: nowrap;
    letter-spacing: 0.4px;
}

/* Default tag */
.default-tag {
    background: rgba(204,0,0,0.1); color: #CC0000;
    border: 1px solid rgba(204,0,0,0.2);
    padding: 2px 8px; border-radius: 5px;
    font-size: 0.65rem; font-weight: 700;
    margin-left: 6px; vertical-align: middle;
    text-transform: uppercase; letter-spacing: 0.5px;
}

/* Active toggle */
.ism-toggle {
    position: relative; width: 40px; height: 20px;
    display: inline-block; cursor: pointer;
}
.ism-toggle input { opacity: 0; width: 0; height: 0; }
.ism-toggle-slider {
    position: absolute; inset: 0;
    background: rgba(255,255,255,0.1);
    border-radius: 999px;
    transition: background 0.2s;
}
.ism-toggle-slider::before {
    content: '';
    position: absolute;
    width: 14px; height: 14px;
    left: 3px; top: 3px;
    border-radius: 50%;
    background: #fff;
    transition: transform 0.2s;
}
.ism-toggle input:checked + .ism-toggle-slider { background: #10b981; }
.ism-toggle input:checked + .ism-toggle-slider::before { transform: translateX(20px); }

/* Action buttons */
.ism-actions { display: flex; gap: 0.4rem; }
.ism-btn {
    width: 30px; height: 30px;
    border-radius: 7px; border: 1px solid transparent;
    display: flex; align-items: center; justify-content: center;
    cursor: pointer; font-size: 0.85rem;
    transition: all 0.18s; background: none;
}
.ism-btn-edit { border-color: rgba(59,130,246,0.3); color:#60a5fa; }
.ism-btn-edit:hover { background:rgba(59,130,246,0.15); border-color:#3b82f6; }
.ism-btn-del  { border-color: rgba(239,68,68,0.3); color:#f87171; }
.ism-btn-del:hover  { background:rgba(239,68,68,0.15); border-color:#ef4444; }

/* Modal */
.ism-modal-overlay {
    position: fixed; inset: 0;
    background: rgba(0,0,0,0.7);
    z-index: 2000;
    display: flex; align-items: center; justify-content: center;
    padding: 1rem;
    opacity: 0; visibility: hidden;
    transition: all 0.25s ease;
}
.ism-modal-overlay.open { opacity: 1; visibility: visible; }
.ism-modal {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    width: 100%; max-width: 600px;
    box-shadow: 0 30px 70px rgba(0,0,0,0.6);
    transform: translateY(30px) scale(0.97);
    transition: transform 0.25s ease;
    overflow: hidden;
}
.ism-modal-overlay.open .ism-modal { transform: translateY(0) scale(1); }
.ism-modal-topbar { height: 3px; background: linear-gradient(90deg,#CC0000,#FF4444,#CC0000); }
.ism-modal-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 1.1rem 1.4rem;
    border-bottom: 1px solid var(--border);
}
.ism-modal-title { font-family:'Poppins',sans-serif; font-size:1rem; font-weight:700; color:var(--text-primary); display:flex;align-items:center;gap:0.5rem; }
.ism-modal-close {
    width:28px;height:28px;border-radius:50%;
    background:rgba(255,255,255,0.05);border:1px solid var(--border);
    color:var(--text-muted);display:flex;align-items:center;justify-content:center;
    cursor:pointer;transition:all 0.2s;font-size:1rem;
}
.ism-modal-close:hover { background:rgba(204,0,0,0.15);border-color:#CC0000;color:#CC0000; }
.ism-modal-body { padding: 1.4rem; }
.ism-modal-foot { padding: 1rem 1.4rem; border-top:1px solid var(--border); display:flex;justify-content:flex-end;gap:0.75rem; }

/* Color picker group */
.color-pick-group {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.color-pick-input {
    width: 40px; height: 36px;
    border-radius: 7px;
    border: 1px solid var(--border);
    background: none;
    padding: 2px;
    cursor: pointer;
}
.color-pick-hex {
    flex: 1;
    background: var(--bg-body);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 0.45rem 0.7rem;
    color: var(--text-primary);
    font-family: monospace;
    font-size: 0.82rem;
    outline: none;
}
.color-pick-hex:focus { border-color: var(--red-primary); }

/* Live preview box */
.live-preview-box {
    margin-top: 1.25rem;
    padding: 1rem 1.25rem;
    background: var(--bg-body);
    border-radius: 10px;
    border: 1px solid var(--border);
    display: flex; align-items: center; gap: 1rem;
}
.live-preview-label { font-size: 0.75rem; color: var(--text-faint); font-weight: 600; text-transform: uppercase; letter-spacing: 1px; }

/* Toast */
.toast-wrap { position:fixed;top:1rem;right:1rem;z-index:9999;display:flex;flex-direction:column;gap:0.5rem;pointer-events:none; }
.toast-msg {
    background:var(--bg-card);border:1px solid var(--border);border-radius:10px;
    padding:0.8rem 1.2rem;min-width:240px;
    display:flex;align-items:center;gap:0.6rem;
    box-shadow:0 8px 25px rgba(0,0,0,0.5);pointer-events:all;
    font-size:0.83rem;animation:toastIn 0.3s ease;
}
.toast-msg.ok  { border-left:3px solid #10b981; }
.toast-msg.err { border-left:3px solid #ef4444; }
@keyframes toastIn { from{opacity:0;transform:translateX(20px)} to{opacity:1;transform:translateX(0)} }

/* Form grid */
.fg2 { display:grid;grid-template-columns:1fr 1fr;gap:1rem; }
@media(max-width:540px) { .fg2 { grid-template-columns:1fr; } }
</style>

<!-- Toast -->
<div class="toast-wrap" id="toastWrap"></div>

<!-- Page Header -->
<div class="page-header">
    <div class="page-title-wrap">
        <h2>Inquiry Status Master</h2>
        <div class="page-breadcrumb">Home / Settings / <span>Inquiry Statuses</span></div>
    </div>
    <?php if ($canManageInqStatus): ?>
    <button class="btn-lms btn-lms-primary" id="btnAddStatus">
        <i class="bi bi-plus-lg"></i> Add Status
    </button>
    <?php endif; ?>
</div>

<!-- Info banner -->
<div style="background:rgba(204,0,0,0.06);border:1px solid rgba(204,0,0,0.15);border-radius:10px;padding:0.75rem 1.1rem;margin-bottom:1.25rem;display:flex;align-items:center;gap:0.75rem;font-size:0.82rem;color:var(--text-muted);">
    <i class="bi bi-info-circle-fill text-red"></i>
    Colors set here are applied directly to badges on the <a href="<?= BASE_URL ?>pages/inquiries.php" style="color:#CC0000;font-weight:600;">Inquiries</a> page. Changes reflect immediately.
</div>

<!-- Table Card -->
<div class="lms-card">
    <div class="ism-table-wrap">
        <table class="ism-table" id="ismTable">
            <thead>
                <tr>
                    <th>SR NO.</th>
                    <th>Type</th>
                    <th>Name</th>
                    <th>Order</th>
                    <th>Status Color</th>
                    <th>Status Color 2</th>
                    <th>Text Color</th>
                    <th>Preview</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($statuses as $i => $s): ?>
            <tr id="ism-row-<?= $s['id'] ?>">
                <td style="color:var(--text-faint);font-size:0.78rem;"><?= $i+1 ?></td>
                <td>
                    <span class="<?= $s['type']==='Inquiry' ? 'type-badge-inq' : 'type-badge-fol' ?>">
                        <?= $s['type'] ?>
                    </span>
                </td>
                <td>
                    <span style="font-weight:600;"><?= htmlspecialchars($s['status_name']) ?></span>
                    <?php if ($s['is_default']): ?><span class="default-tag">Default</span><?php endif; ?>
                </td>
                <td style="font-size:0.82rem;color:var(--text-muted);"><?= $s['display_order'] ?></td>
                <td>
                    <div class="color-swatch-row">
                        <span class="color-swatch" style="background:<?= htmlspecialchars($s['color1']) ?>;"></span>
                        <span class="color-swatch-val"><?= htmlspecialchars($s['color1']) ?></span>
                    </div>
                </td>
                <td>
                    <div class="color-swatch-row">
                        <span class="color-swatch" style="background:<?= htmlspecialchars($s['color2']) ?>;"></span>
                        <span class="color-swatch-val"><?= htmlspecialchars($s['color2']) ?></span>
                    </div>
                </td>
                <td>
                    <div class="color-swatch-row">
                        <span class="color-swatch" style="background:<?= htmlspecialchars($s['text_color']) ?>;border:1px solid var(--border);"></span>
                        <span class="color-swatch-val"><?= htmlspecialchars($s['text_color']) ?></span>
                    </div>
                </td>
                <td>
                    <span class="preview-badge"
                        style="background:linear-gradient(135deg,<?= htmlspecialchars($s['color1']) ?>,<?= htmlspecialchars($s['color2']) ?>);color:<?= htmlspecialchars($s['text_color']) ?>;">
                        <?= htmlspecialchars($s['status_name']) ?>
                    </span>
                </td>
                <td>
                    <label class="ism-toggle" title="Toggle Active">
                        <input type="checkbox" <?= $s['is_active'] ? 'checked' : '' ?>
                            onchange="toggleActive(<?= $s['id'] ?>, this)">
                        <span class="ism-toggle-slider"></span>
                    </label>
                </td>
                <td>
                    <div class="ism-actions">
                        <?php if ($canManageInqStatus): ?>
                        <button class="ism-btn ism-btn-edit" title="Edit" onclick="openEdit(<?= $s['id'] ?>)">
                            <i class="bi bi-pencil-fill"></i>
                        </button>
                        <?php endif; ?>
                        <?php if ($canManageInqStatus): ?>
                            <?php if (!$s['is_default']): ?>
                            <button class="ism-btn ism-btn-del" title="Delete" onclick="deleteStatus(<?= $s['id'] ?>, '<?= htmlspecialchars($s['status_name']) ?>')">
                                <i class="bi bi-trash-fill"></i>
                            </button>
                            <?php else: ?>
                            <button class="ism-btn" style="border-color:rgba(255,255,255,0.05);color:var(--text-faint);cursor:not-allowed;" title="Default — cannot delete">
                                <i class="bi bi-lock-fill"></i>
                            </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ════════════════════════════════════
     ADD / EDIT MODAL
     ════════════════════════════════════ -->
<div class="ism-modal-overlay" id="ismModal">
  <div class="ism-modal">
    <div class="ism-modal-topbar"></div>
    <div class="ism-modal-head">
        <div class="ism-modal-title"><i class="bi bi-palette-fill text-red"></i> <span id="ismModalTitle">Add Status</span></div>
        <button class="ism-modal-close" onclick="closeModal()"><i class="bi bi-x-lg"></i></button>
    </div>
    <div class="ism-modal-body">
        <form id="ismForm">
        <input type="hidden" id="ism_id" name="id" value="0">

        <!-- Row 1: type + name -->
        <div class="fg2" style="margin-bottom:1rem;">
            <div>
                <label class="lms-label">Type <span class="required">*</span></label>
                <select class="lms-control" name="type" id="ism_type">
                    <option value="Inquiry">Inquiry</option>
                    <option value="Followup">Followup</option>
                </select>
            </div>
            <div>
                <label class="lms-label">Status Name <span class="required">*</span></label>
                <input type="text" class="lms-control" name="status_name" id="ism_name" placeholder="e.g. New Lead" required>
            </div>
        </div>

        <!-- Row 2: order + default -->
        <div class="fg2" style="margin-bottom:1rem;">
            <div>
                <label class="lms-label">Display Order</label>
                <input type="number" class="lms-control" name="display_order" id="ism_order" value="1" min="1">
            </div>
            <div style="display:flex;align-items:flex-end;gap:0.75rem;padding-bottom:0.15rem;">
                <label style="display:flex;align-items:center;gap:0.6rem;cursor:pointer;font-size:0.83rem;color:var(--text-muted);">
                    <input type="checkbox" name="is_default" id="ism_default" value="1" style="accent-color:#CC0000;width:16px;height:16px;">
                    Mark as Default
                </label>
                <label style="display:flex;align-items:center;gap:0.6rem;cursor:pointer;font-size:0.83rem;color:var(--text-muted);">
                    <input type="checkbox" name="is_active" id="ism_active" value="1" checked style="accent-color:#10b981;width:16px;height:16px;">
                    Active
                </label>
            </div>
        </div>

        <!-- Row 3: Color pickers -->
        <div style="margin-bottom:1rem;">
            <label class="lms-label">Status Color (Background 1)</label>
            <div class="color-pick-group">
                <input type="color" class="color-pick-input" id="ism_color1_picker" value="#1d4ed8" oninput="syncColor('ism_color1','ism_color1_picker');updatePreview()">
                <input type="text"  class="color-pick-hex"  id="ism_color1" name="color1" value="#1d4ed8" placeholder="#rrggbb" oninput="syncColor('ism_color1_picker','ism_color1');updatePreview()">
            </div>
        </div>
        <div style="margin-bottom:1rem;">
            <label class="lms-label">Status Color 2 (Background 2 / Gradient End)</label>
            <div class="color-pick-group">
                <input type="color" class="color-pick-input" id="ism_color2_picker" value="#1e3a8a" oninput="syncColor('ism_color2','ism_color2_picker');updatePreview()">
                <input type="text"  class="color-pick-hex"  id="ism_color2" name="color2" value="#1e3a8a" placeholder="#rrggbb" oninput="syncColor('ism_color2_picker','ism_color2');updatePreview()">
            </div>
        </div>
        <div style="margin-bottom:1rem;">
            <label class="lms-label">Text Color</label>
            <div class="color-pick-group">
                <input type="color" class="color-pick-input" id="ism_tc_picker" value="#ffffff" oninput="syncColor('ism_tc','ism_tc_picker');updatePreview()">
                <input type="text"  class="color-pick-hex"  id="ism_tc" name="text_color" value="#ffffff" placeholder="#rrggbb" oninput="syncColor('ism_tc_picker','ism_tc');updatePreview()">
            </div>
        </div>

        <!-- Live Preview -->
        <div class="live-preview-box">
            <div class="live-preview-label">Preview</div>
            <span class="preview-badge" id="livePreview" style="background:linear-gradient(135deg,#1d4ed8,#1e3a8a);color:#ffffff;">
                New Lead
            </span>
        </div>

        </form>
    </div>
    <div class="ism-modal-foot">
        <button class="btn-lms btn-lms-ghost" onclick="closeModal()">Cancel</button>
        <button class="btn-lms btn-lms-primary" onclick="saveStatus()">
            <i class="bi bi-check-lg"></i> <span id="ismSaveText">Save Status</span>
        </button>
    </div>
  </div>
</div>

<script>
const modal = document.getElementById('ismModal');

// ── Open/Close ─────────────────────────────────────────────────
function openAdd() {
    document.getElementById('ismForm').reset();
    document.getElementById('ism_id').value = 0;
    document.getElementById('ismModalTitle').textContent = 'Add Status';
    document.getElementById('ismSaveText').textContent   = 'Save Status';
    document.getElementById('ism_color1_picker').value   = '#1d4ed8';
    document.getElementById('ism_color1').value          = '#1d4ed8';
    document.getElementById('ism_color2_picker').value   = '#1e3a8a';
    document.getElementById('ism_color2').value          = '#1e3a8a';
    document.getElementById('ism_tc_picker').value       = '#ffffff';
    document.getElementById('ism_tc').value              = '#ffffff';
    document.getElementById('ism_active').checked        = true;
    document.getElementById('ism_default').checked       = false;
    updatePreview();
    modal.classList.add('open');
}

function closeModal() { modal.classList.remove('open'); }
modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
document.getElementById('btnAddStatus').addEventListener('click', openAdd);

// ── Edit ────────────────────────────────────────────────────────
function openEdit(id) {
    const fd = new FormData();
    fd.append('ajax_action','get');
    fd.append('id', id);
    fetch('', {method:'POST',body:fd})
        .then(r=>r.json())
        .then(d=>{
            if (!d) return;
            document.getElementById('ism_id').value            = d.id;
            document.getElementById('ism_type').value          = d.type;
            document.getElementById('ism_name').value          = d.status_name;
            document.getElementById('ism_order').value         = d.display_order;
            document.getElementById('ism_active').checked      = !!parseInt(d.is_active);
            document.getElementById('ism_default').checked     = !!parseInt(d.is_default);

            ['color1','color2'].forEach((k,i)=>{
                const hex = d[k] || '#000000';
                document.getElementById(`ism_${k}_picker`).value = hex;
                document.getElementById(`ism_${k}`).value        = hex;
            });
            const tc = d.text_color || '#ffffff';
            document.getElementById('ism_tc_picker').value = tc;
            document.getElementById('ism_tc').value        = tc;

            document.getElementById('ismModalTitle').textContent = 'Edit Status';
            document.getElementById('ismSaveText').textContent   = 'Update Status';
            updatePreview();
            modal.classList.add('open');
        });
}

// ── Color sync ──────────────────────────────────────────────────
function syncColor(targetId, sourceId) {
    const src = document.getElementById(sourceId);
    const tgt = document.getElementById(targetId);
    if (src && tgt && /^#[0-9a-fA-F]{6}$/.test(src.value)) {
        tgt.value = src.value;
    }
}

// ── Live Preview ─────────────────────────────────────────────────
function updatePreview() {
    const c1   = document.getElementById('ism_color1').value  || '#1d4ed8';
    const c2   = document.getElementById('ism_color2').value  || '#1e3a8a';
    const tc   = document.getElementById('ism_tc').value      || '#ffffff';
    const name = document.getElementById('ism_name').value    || 'Preview';
    const prev = document.getElementById('livePreview');
    prev.style.background = `linear-gradient(135deg,${c1},${c2})`;
    prev.style.color      = tc;
    prev.textContent      = name;
}

// Update preview when name changes
document.getElementById('ism_name').addEventListener('input', updatePreview);

// ── Save ────────────────────────────────────────────────────────
function saveStatus() {
    const fd = new FormData(document.getElementById('ismForm'));
    fd.append('ajax_action','save');
    // checkboxes
    if (!document.getElementById('ism_active').checked)  fd.set('is_active','0');
    if (!document.getElementById('ism_default').checked) fd.set('is_default','0');

    fetch('', {method:'POST',body:fd})
        .then(r=>r.json())
        .then(d=>{
            showToast(d.msg, d.ok?'ok':'err');
            if (d.ok) { closeModal(); setTimeout(()=>location.reload(), 900); }
        });
}

// ── Delete ───────────────────────────────────────────────────────
function deleteStatus(id, name) {
    if (!confirm(`Delete status "${name}"?`)) return;
    const fd = new FormData();
    fd.append('ajax_action','delete');
    fd.append('id', id);
    fetch('', {method:'POST',body:fd})
        .then(r=>r.json())
        .then(d=>{
            showToast(d.msg, d.ok?'ok':'err');
            if (d.ok) {
                const row = document.getElementById('ism-row-'+id);
                if (row) { row.style.opacity='0';row.style.transition='opacity 0.4s';setTimeout(()=>row.remove(),400); }
            }
        });
}

// ── Toggle Active ────────────────────────────────────────────────
function toggleActive(id, cb) {
    const fd = new FormData();
    fd.append('ajax_action','toggle_active');
    fd.append('id', id);
    fetch('', {method:'POST',body:fd})
        .then(r=>r.json())
        .then(d=>{
            showToast(d.ok ? (d.is_active ? 'Activated' : 'Deactivated') : 'Failed', d.ok?'ok':'err');
            if (!d.ok) cb.checked = !cb.checked; // revert
        });
}

// ── Toast ────────────────────────────────────────────────────────
function showToast(msg, type='ok') {
    const wrap = document.getElementById('toastWrap');
    const t = document.createElement('div');
    t.className = `toast-msg ${type}`;
    t.innerHTML = `<i class="bi bi-${type==='ok'?'check-circle-fill text-success':'exclamation-circle-fill text-danger'}"></i> ${msg}`;
    wrap.appendChild(t);
    setTimeout(()=>{ t.style.opacity='0';t.style.transition='opacity 0.4s';setTimeout(()=>t.remove(),400); }, 3000);
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
