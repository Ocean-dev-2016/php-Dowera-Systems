<?php
defined('BASEPATH') or define('BASEPATH', true);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Set dynamic upload limits if supported by the server environment
@ini_set('upload_max_filesize', '500M');
@ini_set('post_max_size', '510M');
@ini_set('memory_limit', '1024M');
@ini_set('max_execution_time', '600');

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

$pageTitle = 'Manage Apps & APIs';
$activeNav = 'manage_apps';

requireAuth();

// Restrict access to admin/super_admin only
$roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? null);
if (!in_array($roleSlug, ['super_admin', 'admin'])) {
    http_response_code(403);
    include __DIR__ . '/403.php';
    exit();
}

// Auto-create uploads directory
$uploadDir = __DIR__ . '/../uploads/apps/';
if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0777, true);
}

// Auto-create database table if not exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS `app_management` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `app_name` varchar(255) NOT NULL,
    `version` varchar(50) DEFAULT NULL,
    `app_file_path` varchar(255) DEFAULT NULL,
    `app_file_name` varchar(255) DEFAULT NULL,
    `app_file_size` bigint(20) DEFAULT NULL,
    `postman_file_path` varchar(255) DEFAULT NULL,
    `postman_file_name` varchar(255) DEFAULT NULL,
    `postman_raw_json` mediumtext DEFAULT NULL,
    `notes` text DEFAULT NULL,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// Helper to format file sizes
function formatBytes($bytes, $precision = 2)
{
    if ($bytes <= 0)
        return '0 B';
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, $precision) . ' ' . $units[$pow];
}

// Parse PHP post/upload limits for warning displays
function parseShortHandSize($val)
{
    $val = trim($val);
    $last = strtolower($val[strlen($val) - 1]);
    $val = (int) $val;
    switch ($last) {
        case 'g':
            $val *= 1024;
        case 'm':
            $val *= 1024;
        case 'k':
            $val *= 1024;
    }
    return $val;
}

$uploadMaxFileVal = ini_get('upload_max_filesize');
$postMaxVal = ini_get('post_max_size');
$uploadMaxFileBytes = parseShortHandSize($uploadMaxFileVal);
$postMaxBytes = parseShortHandSize($postMaxVal);
$isLimitWarning = ($uploadMaxFileBytes < 500 * 1024 * 1024 || $postMaxBytes < 500 * 1024 * 1024);

// POST requests handling
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $appName = trim($_POST['app_name'] ?? '');
        $version = trim($_POST['version'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $postmanOption = $_POST['postman_option'] ?? 'none';
        $postmanRawJson = $_POST['postman_raw_json'] ?? '';

        if (empty($appName)) {
            setFlash('err', 'Application Name is required');
            redirect('pages/manage_apps.php');
        }

        // Handle File Uploads
        $appFilePath = null;
        $appFileName = null;
        $appFileSize = null;
        $postmanFilePath = null;
        $postmanFileName = null;

        // If editing, get existing row first to preserve or replace files
        $existingRow = null;
        if ($id > 0) {
            $stmt = $pdo->prepare("SELECT * FROM app_management WHERE id = ?");
            $stmt->execute([$id]);
            $existingRow = $stmt->fetch();
            if ($existingRow) {
                $appFilePath = $existingRow['app_file_path'];
                $appFileName = $existingRow['app_file_name'];
                $appFileSize = $existingRow['app_file_size'];
                $postmanFilePath = $existingRow['postman_file_path'];
                $postmanFileName = $existingRow['postman_file_name'];
                if ($postmanOption === 'none') {
                    $postmanRawJson = $existingRow['postman_raw_json'];
                }
            }
        }

        // Upload Application File
        if (isset($_FILES['app_file']) && $_FILES['app_file']['error'] === UPLOAD_ERR_OK) {
            $fileTmp = $_FILES['app_file']['tmp_name'];
            $origName = $_FILES['app_file']['name'];
            $fileSize = $_FILES['app_file']['size'];
            $ext = pathinfo($origName, PATHINFO_EXTENSION);

            // Size validation: 500MB limit
            if ($fileSize > 500 * 1024 * 1024) {
                setFlash('err', 'Application file exceeds the maximum limit of 500 MB.');
                redirect('pages/manage_apps.php');
            }

            // Generate clean target filename
            $cleanAppName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $appName);
            $newFileName = $cleanAppName . '_' . time() . '.' . $ext;
            $targetPath = $uploadDir . $newFileName;

            if (move_uploaded_file($fileTmp, $targetPath)) {
                // Delete previous file if replacing
                if (!empty($existingRow['app_file_path']) && file_exists(__DIR__ . '/../' . $existingRow['app_file_path'])) {
                    @unlink(__DIR__ . '/../' . $existingRow['app_file_path']);
                }
                $appFilePath = 'uploads/apps/' . $newFileName;
                $appFileName = $origName;
                $appFileSize = $fileSize;
            } else {
                setFlash('err', 'Failed to upload application file.');
                redirect('pages/manage_apps.php');
            }
        } elseif (isset($_FILES['app_file']) && $_FILES['app_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $errCode = $_FILES['app_file']['error'];
            setFlash('err', 'Application file upload error code: ' . $errCode . '. Ensure the file is less than PHP upload limits.');
            redirect('pages/manage_apps.php');
        }

        // Upload Postman File
        if ($postmanOption === 'file') {
            if (isset($_FILES['postman_file']) && $_FILES['postman_file']['error'] === UPLOAD_ERR_OK) {
                $fileTmp = $_FILES['postman_file']['tmp_name'];
                $origName = $_FILES['postman_file']['name'];
                $ext = pathinfo($origName, PATHINFO_EXTENSION);

                if (strtolower($ext) !== 'json') {
                    setFlash('err', 'Postman collection must be a valid JSON file.');
                    redirect('pages/manage_apps.php');
                }

                $cleanAppName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $appName);
                $newFileName = 'postman_' . $cleanAppName . '_' . time() . '.json';
                $targetPath = $uploadDir . $newFileName;

                if (move_uploaded_file($fileTmp, $targetPath)) {
                    // Delete previous file if replacing
                    if (!empty($existingRow['postman_file_path']) && file_exists(__DIR__ . '/../' . $existingRow['postman_file_path'])) {
                        @unlink(__DIR__ . '/../' . $existingRow['postman_file_path']);
                    }
                    $postmanFilePath = 'uploads/apps/' . $newFileName;
                    $postmanFileName = $origName;
                    $postmanRawJson = null; // Clear raw json since file is uploaded
                } else {
                    setFlash('err', 'Failed to upload Postman collection file.');
                    redirect('pages/manage_apps.php');
                }
            }
        } elseif ($postmanOption === 'raw') {
            // Delete postman file if we switched to raw JSON
            if (!empty($postmanFilePath) && file_exists(__DIR__ . '/../' . $postmanFilePath)) {
                @unlink(__DIR__ . '/../' . $postmanFilePath);
            }
            $postmanFilePath = null;
            $postmanFileName = null;
        }

        // DB save / update
        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE app_management 
                SET app_name = ?, version = ?, app_file_path = ?, app_file_name = ?, app_file_size = ?, 
                    postman_file_path = ?, postman_file_name = ?, postman_raw_json = ?, notes = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $appName,
                $version,
                $appFilePath,
                $appFileName,
                $appFileSize,
                $postmanFilePath,
                $postmanFileName,
                $postmanRawJson,
                $notes,
                $id
            ]);
            setFlash('ok', 'Application details updated successfully.');
        } else {
            // New Upload check: requires at least one file or name
            $stmt = $pdo->prepare("
                INSERT INTO app_management 
                (app_name, version, app_file_path, app_file_name, app_file_size, postman_file_path, postman_file_name, postman_raw_json, notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $appName,
                $version,
                $appFilePath,
                $appFileName,
                $appFileSize,
                $postmanFilePath,
                $postmanFileName,
                $postmanRawJson,
                $notes,
                (int) ($_SESSION['user_id'] ?? 0)
            ]);
            setFlash('ok', 'New application package and/or Postman collection uploaded successfully.');
        }

        redirect('pages/manage_apps.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare("SELECT * FROM app_management WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row) {
                // Delete physical files
                if (!empty($row['app_file_path']) && file_exists(__DIR__ . '/../' . $row['app_file_path'])) {
                    @unlink(__DIR__ . '/../' . $row['app_file_path']);
                }
                if (!empty($row['postman_file_path']) && file_exists(__DIR__ . '/../' . $row['postman_file_path'])) {
                    @unlink(__DIR__ . '/../' . $row['postman_file_path']);
                }

                // Delete DB record
                $pdo->prepare("DELETE FROM app_management WHERE id = ?")->execute([$id]);
                setFlash('ok', 'Application history entry and files deleted successfully.');
            } else {
                setFlash('err', 'Record not found.');
            }
        }
        redirect('pages/manage_apps.php');
    }
}

// Fetch all records sorted by created_at DESC (timeline/history)
$apps = $pdo->query("
    SELECT am.*, u.name as uploader_name 
    FROM app_management am
    LEFT JOIN users u ON am.created_by = u.id
    ORDER BY am.created_at DESC
")->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-content">
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h4 class="mb-1"><i class="bi bi-cloud-arrow-up-fill text-danger me-2"></i>Manage Apps &amp; APIs</h4>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item"><a href="dashboard.php"
                            class="text-muted text-decoration-none">Dashboard</a></li>
                    <li class="breadcrumb-item active text-danger" aria-current="page">Manage Apps</li>
                </ol>
            </nav>
        </div>
        <button class="btn btn-danger btn-sm d-flex align-items-center gap-2" data-bs-toggle="modal"
            data-bs-target="#uploadModal" onclick="resetForm()">
            <i class="bi bi-plus-circle"></i> Upload New Version / Package
        </button>
    </div>

    <!-- Alert / Flash Messages -->
    <?php foreach (getFlash() as $flash): ?>
        <div class="alert alert-<?= $flash['type'] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show border-0 shadow-sm"
            role="alert">
            <i class="bi <?= $flash['type'] === 'ok' ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' ?> me-2"></i>
            <?= htmlspecialchars($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endforeach; ?>

    <!-- PHP Settings Warning for large files -->
    <?php if ($isLimitWarning): ?>
        <div class="alert alert-warning border-0 shadow-sm" role="alert">
            <div class="d-flex gap-2">
                <i class="bi bi-exclamation-octagon-fill fs-5"></i>
                <div>
                    <h6 class="alert-heading mb-1 fw-bold">PHP Max Upload Configuration Warning</h6>
                    <p class="mb-0 fs-7">
                        Current PHP settings restrict file sizes
                        (<code>upload_max_filesize = <?= $uploadMaxFileVal ?></code>,
                        <code>post_max_size = <?= $postMaxVal ?></code>).
                        To successfully upload files up to 500MB, edit your <strong>php.ini</strong> configuration file and
                        restart Apache server.
                    </p>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Main Content Layout -->
    <div class="row g-4">
        <!-- History Table List -->
        <div class="col-lg-12">
            <div class="card shadow-sm">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><i class="bi bi-clock-history me-2 text-danger"></i>Upload History &amp; CRUD</h5>
                </div>
                <div class="card-body px-4 pb-4">
                    <?php if (empty($apps)): ?>
                        <div class="text-center py-5">
                            <i class="bi bi-cloud-slash text-muted" style="font-size: 3rem;"></i>
                            <h5 class="text-muted mt-3">No applications uploaded yet</h5>
                            <p class="text-muted fs-7">Get started by uploading your first application package or Postman
                                collection above.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle" id="appsTable">
                                <thead>
                                    <tr class="text-muted fs-7">
                                        <th>Date &amp; Time</th>
                                        <th>App Name</th>
                                        <th>Version</th>
                                        <th>App File</th>
                                        <th>Postman Collection</th>
                                        <th>Uploader</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($apps as $app): ?>
                                        <tr>
                                            <td class="fs-7 text-nowrap">
                                                <i class="bi bi-calendar3 me-1 text-danger"></i>
                                                <?= date('d-M-Y H:i', strtotime($app['created_at'])) ?>
                                            </td>
                                            <td>
                                                <span class="fw-bold"><?= htmlspecialchars($app['app_name']) ?></span>
                                            </td>
                                            <td>
                                                <span
                                                    class="badge bg-danger bg-opacity-10 text-danger border border-danger-subtle px-2.5 py-1">
                                                    v<?= htmlspecialchars($app['version'] ?: '1.0.0') ?>
                                                </span>
                                            </td>
                                            <td class="fs-7">
                                                <?php if ($app['app_file_path']): ?>
                                                    <a href="<?= BASE_URL . htmlspecialchars($app['app_file_path']) ?>"
                                                        class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1.5 fs-8 py-1 px-2.5 rounded-3"
                                                        download>
                                                        <i class="bi bi-download text-danger"></i>
                                                        <?= htmlspecialchars($app['app_file_name']) ?>
                                                        <span
                                                            class="text-muted font-monospace">(<?= formatBytes($app['app_file_size']) ?>)</span>
                                                    </a>
                                                <?php else: ?>
                                                    <span class="text-muted italic">No Binary</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="fs-7">
                                                <?php if ($app['postman_file_path']): ?>
                                                    <a href="<?= BASE_URL . htmlspecialchars($app['postman_file_path']) ?>"
                                                        class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1.5 fs-8 py-1 px-2.5 rounded-3"
                                                        download>
                                                        <i class="bi bi-filetype-json text-danger"></i>
                                                        Download Collection JSON
                                                    </a>
                                                <?php elseif (!empty($app['postman_raw_json'])): ?>
                                                    <button
                                                        class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1.5 fs-8 py-1 px-2.5 rounded-3"
                                                        onclick="copyRawJson(this)"
                                                        data-json="<?= htmlspecialchars($app['postman_raw_json']) ?>">
                                                        <i class="bi bi-clipboard2 text-danger"></i>
                                                        Copy Collection JSON
                                                    </button>
                                                <?php else: ?>
                                                    <span class="text-muted italic">No API Collection</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="fs-7 text-muted">
                                                <?= htmlspecialchars($app['uploader_name'] ?: 'System') ?>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-2">
                                                    <!-- Details / Notes Button -->
                                                    <?php if (!empty($app['notes'])): ?>
                                                        <button class="btn btn-sm btn-outline-secondary rounded-3"
                                                            title="View Changelog/Notes"
                                                            onclick="showNotesModal(<?= htmlspecialchars(json_encode($app['notes'])) ?>, '<?= htmlspecialchars($app['app_name']) ?> v<?= htmlspecialchars($app['version']) ?>')">
                                                            <i class="bi bi-journal-text text-info"></i>
                                                        </button>
                                                    <?php endif; ?>

                                                    <!-- Edit Button -->
                                                    <button class="btn btn-sm btn-outline-secondary rounded-3"
                                                        title="Edit Details"
                                                        onclick='populateEditModal(<?= json_encode($app) ?>)'>
                                                        <i class="bi bi-pencil text-warning"></i>
                                                    </button>

                                                    <!-- Delete Button -->
                                                    <form method="POST" action=""
                                                        onsubmit="return confirm('Are you sure you want to delete this version? All associated uploaded files will be permanently deleted.');"
                                                        class="m-0">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id" value="<?= $app['id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-secondary rounded-3"
                                                            title="Delete Entry">
                                                            <i class="bi bi-trash text-danger"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Upload / Edit Modal -->
<div class="modal fade" id="uploadModal" tabindex="-1" aria-labelledby="uploadModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content shadow-lg border-0" style="background: var(--bg-card); color: var(--text-primary);">
            <form id="uploadForm" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" id="edit_id" value="0">

                <div class="modal-header" style="border-bottom-color: var(--border);">
                    <h5 class="modal-title d-flex align-items-center gap-2" id="uploadModalLabel">
                        <i class="bi bi-cloud-arrow-up text-danger"></i> Upload New Version / Package
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body px-4 py-4">
                    <div class="row g-3">
                        <!-- App Name -->
                        <div class="col-md-8">
                            <label for="app_name" class="lms-label">Application / Package Name <span
                                    class="text-danger">*</span></label>
                            <input type="text" class="lms-control" id="app_name" name="app_name"
                                placeholder="e.g. Dowera Field Agent App" required>
                        </div>
                        <!-- Version -->
                        <div class="col-md-4">
                            <label for="version" class="lms-label">Version</label>
                            <input type="text" class="lms-control" id="version" name="version" placeholder="e.g. 1.2.4">
                        </div>

                        <!-- App File Upload -->
                        <div class="col-12 mt-4">
                            <label class="lms-label d-flex justify-content-between">
                                <span>Application File Binary (APK, IPA, ZIP, EXE)</span>
                                <span class="text-danger fs-8 font-monospace">Max: 500 MB</span>
                            </label>
                            <input type="file" class="lms-control" id="app_file" name="app_file">
                            <div class="form-text text-muted fs-8">Upload a new application binary. Leaves unchanged
                                when editing unless new file is selected.</div>
                            <!-- Validation warning display -->
                            <div id="fileSizeWarning" class="alert alert-danger p-2 fs-8 mt-2 d-none">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i> Selected file exceeds the 500MB
                                limit.
                            </div>
                        </div>

                        <!-- Postman Option Selector -->
                        <div class="col-12 mt-4">
                            <label class="lms-label d-block">Postman Collection Integration</label>
                            <div class="d-flex gap-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="postman_option" id="pm_opt_none"
                                        value="none" checked onchange="togglePostmanOptions()">
                                    <label class="form-check-label fs-7" for="pm_opt_none">No collection change / Keep
                                        current</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="postman_option" id="pm_opt_file"
                                        value="file" onchange="togglePostmanOptions()">
                                    <label class="form-check-label fs-7" for="pm_opt_file">Upload Collection File
                                        (JSON)</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="postman_option" id="pm_opt_raw"
                                        value="raw" onchange="togglePostmanOptions()">
                                    <label class="form-check-label fs-7" for="pm_opt_raw">Paste Raw Collection
                                        JSON</label>
                                </div>
                            </div>
                        </div>

                        <!-- Postman JSON File Upload -->
                        <div class="col-12 d-none" id="pm_file_container">
                            <label for="postman_file" class="lms-label">Upload Postman Collection (JSON)</label>
                            <input type="file" class="lms-control" id="postman_file" name="postman_file" accept=".json">
                        </div>

                        <!-- Postman Raw JSON Text Area -->
                        <div class="col-12 d-none" id="pm_raw_container">
                            <label for="postman_raw_json" class="lms-label">Paste Postman Collection JSON Text</label>
                            <textarea class="lms-control font-monospace fs-8" id="postman_raw_json"
                                name="postman_raw_json" rows="6"
                                placeholder='{ "info": { "name": "Dowera API Collection", ... } }'></textarea>
                        </div>

                        <!-- Changelog / Notes -->
                        <div class="col-12 mt-4">
                            <label for="notes" class="lms-label">Changelog &amp; Description Notes</label>
                            <textarea class="lms-control" id="notes" name="notes" rows="4"
                                placeholder="Mention key changes, bug fixes, or instructions in this build..."></textarea>
                        </div>
                    </div>
                </div>

                <div class="modal-footer px-4" style="border-top-color: var(--border);">
                    <button type="button" class="btn btn-outline-secondary rounded-3 fs-7"
                        data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger rounded-3 fs-7 px-4">Save Entry</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- View Notes Modal -->
<div class="modal fade" id="notesModal" tabindex="-1" aria-labelledby="notesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg border-0" style="background: var(--bg-card); color: var(--text-primary);">
            <div class="modal-header" style="border-bottom-color: var(--border);">
                <h5 class="modal-title d-flex align-items-center gap-2" id="notesModalLabel">
                    <i class="bi bi-journal-text text-info"></i> Version Changelog
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body px-4 py-4">
                <h6 id="notesModalSub" class="text-danger mb-3"></h6>
                <div class="p-3 rounded-3" style="background: var(--bg-card-alt); border: 1px solid var(--border);">
                    <p id="notesContent" class="mb-0 fs-7" style="white-space: pre-wrap;"></p>
                </div>
            </div>
            <div class="modal-footer" style="border-top-color: var(--border);">
                <button type="button" class="btn btn-outline-secondary rounded-3 fs-7"
                    data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Clipboard Copy Toast Notification -->
<div class="toast-container position-fixed bottom-0 end-0 p-3" style="z-index: 1100;">
    <div id="copyToast" class="toast align-items-center text-white bg-success border-0 rounded-3 shadow-sm" role="alert"
        aria-live="assertive" aria-atomic="true">
        <div class="d-flex text-white py-1">
            <div class="toast-body d-flex align-items-center gap-2 text-white">
                <i class="bi bi-check-circle-fill"></i> Postman JSON copied to clipboard!
            </div>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        // Validate File Upload size on client-side
        const fileInput = document.getElementById('app_file');
        const warningDiv = document.getElementById('fileSizeWarning');

        if (fileInput) {
            fileInput.addEventListener('change', function () {
                if (this.files && this.files[0]) {
                    const size = this.files[0].size;
                    const maxSize = 500 * 1024 * 1024; // 500MB
                    if (size > maxSize) {
                        warningDiv.classList.remove('d-none');
                        this.value = ''; // Reset input
                    } else {
                        warningDiv.classList.add('d-none');
                    }
                }
            });
        }
    });

    function togglePostmanOptions() {
        const optNone = document.getElementById('pm_opt_none').checked;
        const optFile = document.getElementById('pm_opt_file').checked;
        const optRaw = document.getElementById('pm_opt_raw').checked;

        const fileContainer = document.getElementById('pm_file_container');
        const rawContainer = document.getElementById('pm_raw_container');

        if (optNone) {
            fileContainer.classList.add('d-none');
            rawContainer.classList.add('d-none');
        } else if (optFile) {
            fileContainer.classList.remove('d-none');
            rawContainer.classList.add('d-none');
        } else if (optRaw) {
            fileContainer.classList.add('d-none');
            rawContainer.classList.remove('d-none');
        }
    }

    function resetForm() {
        document.getElementById('uploadModalLabel').innerHTML = '<i class="bi bi-cloud-arrow-up text-danger"></i> Upload New Version / Package';
        document.getElementById('uploadForm').reset();
        document.getElementById('edit_id').value = '0';
        document.getElementById('pm_opt_none').checked = true;
        togglePostmanOptions();
    }

    function populateEditModal(app) {
        resetForm();

        document.getElementById('uploadModalLabel').innerHTML = '<i class="bi bi-pencil text-warning"></i> Edit Version &amp; Files';
        document.getElementById('edit_id').value = app.id;
        document.getElementById('app_name').value = app.app_name;
        document.getElementById('version').value = app.version;
        document.getElementById('notes').value = app.notes;

        if (app.postman_raw_json) {
            document.getElementById('pm_opt_raw').checked = true;
            document.getElementById('postman_raw_json').value = app.postman_raw_json;
        } else {
            document.getElementById('pm_opt_none').checked = true;
        }

        togglePostmanOptions();

        // Show Modal
        const myModal = new bootstrap.Modal(document.getElementById('uploadModal'));
        myModal.show();
    }

    function showNotesModal(notes, subtitle) {
        document.getElementById('notesModalSub').innerText = subtitle;
        document.getElementById('notesContent').innerText = notes;
        const myModal = new bootstrap.Modal(document.getElementById('notesModal'));
        myModal.show();
    }

    function copyRawJson(btn) {
        const rawJson = btn.getAttribute('data-json');
        if (rawJson) {
            navigator.clipboard.writeText(rawJson).then(function () {
                // Show toast feedback
                const toastEl = document.getElementById('copyToast');
                const toast = new bootstrap.Toast(toastEl, { delay: 2500 });
                toast.show();
            }).catch(function (err) {
                console.error('Could not copy JSON: ', err);
            });
        }
    }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>