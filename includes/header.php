<?php
// includes/header.php
// Usage: require_once 'includes/header.php'; at top of each page
// Variables expected: $pageTitle (string), $activeNav (string)
defined('BASEPATH') or die('No direct script access.');
requireAuth();
if (isset($pdo) && $pdo instanceof PDO) {
    ensureLeaveModuleRights($pdo);
    $leaveNavRole = (string) ($_SESSION['role_slug'] ?? ($_SESSION['role'] ?? ''));
    if ($leaveNavRole !== 'super_admin' && !empty($_SESSION['user_id'])) {
        loadUserPermissions($pdo, (int) $_SESSION['user_id']);
    }
}
$currentUser = getCurrentUser($pdo);
$activeNav = $activeNav ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle ?? 'Dashboard') ?> — Dowera LMS</title>
    <meta name="description" content="Dowera Systems Lead Management System">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&family=Poppins:wght@500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
    <style>
    /* Select2 — same height + vertical center as Bootstrap .form-control / .form-select */
    .select2-container--bootstrap-5 { width: 100% !important; }
    .select2-container--bootstrap-5 .select2-selection--single {
        min-height: 38px !important;
        height: 38px !important;
        display: flex !important;
        align-items: center !important;
        padding: 0 2.25rem 0 0.75rem !important;
        background-color: var(--bg-input) !important;
        border-color: var(--border) !important;
        color: var(--text-primary) !important;
    }
    .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered {
        line-height: 1.5 !important;
        padding: 0 !important;
        margin: 0 !important;
        color: var(--text-primary) !important;
        display: flex !important;
        align-items: center !important;
        width: 100%;
    }
    .select2-container--bootstrap-5 .select2-selection--single .select2-selection__placeholder {
        line-height: 1.5 !important;
        color: var(--text-muted) !important;
    }
    .select2-container--bootstrap-5 .select2-selection--single .select2-selection__arrow {
        height: 100% !important;
        top: 0 !important;
        right: 0.35rem !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
    }
    .select2-container--bootstrap-5 .select2-selection--single .select2-selection__clear {
        height: auto !important;
        margin-right: 1.35rem;
        display: flex;
        align-items: center;
    }
    .select2-container--bootstrap-5 .select2-dropdown {
        z-index: 2100 !important;
        background-color: var(--bg-card) !important;
        border-color: var(--border) !important;
        color: var(--text-primary) !important;
    }
    .select2-container--bootstrap-5 .select2-results__option {
        color: var(--text-primary) !important;
        padding: 0.45rem 0.75rem !important;
    }
    .select2-container--bootstrap-5 .select2-results__option--highlighted,
    .select2-container--bootstrap-5 .select2-results__option--selected {
        background-color: var(--red-primary) !important;
        color: #fff !important;
    }
    .select2-container--bootstrap-5 .select2-search--dropdown .select2-search__field {
        background-color: var(--bg-input) !important;
        color: var(--text-primary) !important;
        border-color: var(--border) !important;
        min-height: 38px;
        padding: 0.375rem 0.75rem;
    }
    .modal .select2-container { width: 100% !important; }
    /* Native selects — match Select2 / form-control height */
    .form-select {
        min-height: 38px;
        padding-top: 0.375rem;
        padding-bottom: 0.375rem;
    }
    </style>
    <style>
    /* DataTable theme styling */
    .dataTables_wrapper .dataTables_length label,
    .dataTables_wrapper .dataTables_filter label,
    .dataTables_wrapper .dataTables_info {
        color: var(--text-muted);
        font-size: 0.8rem;
    }
    .dataTables_wrapper .dataTables_filter input,
    .dataTables_wrapper .dataTables_length select {
        background: var(--bg-card);
        color: var(--text-primary);
        border: 1px solid var(--border);
        border-radius: 8px;
        min-height: 34px;
        padding: 0.25rem 0.55rem;
    }
    .dataTables_wrapper .dataTables_filter input:focus,
    .dataTables_wrapper .dataTables_length select:focus {
        outline: none;
        border-color: #cc0000;
        box-shadow: 0 0 0 0.15rem rgba(204, 0, 0, 0.2);
    }
    .dataTables_wrapper .dataTables_paginate .paginate_button {
        border-radius: 7px !important;
        border: 1px solid var(--border) !important;
        background: var(--bg-card) !important;
        color: var(--text-primary) !important;
        margin-left: 4px !important;
        min-width: 32px;
        min-height: 32px;
        line-height: 20px;
    }
    .dataTables_wrapper .dataTables_paginate .paginate_button.current {
        background: linear-gradient(135deg, #cc0000, #990000) !important;
        border-color: #cc0000 !important;
        color: #fff !important;
    }
    .dataTables_wrapper .dataTables_paginate .paginate_button:hover {
        background: rgba(204, 0, 0, 0.14) !important;
        border-color: #cc0000 !important;
        color: #cc0000 !important;
    }
    .dt-theme-filters {
        margin-bottom: 0.55rem;
    }
    .dt-theme-filters .dt-col-filter {
        min-width: 140px;
        max-width: 260px;
        width: auto;
        background: var(--bg-card);
        color: var(--text-primary);
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: 0.35rem 0.5rem;
        font-size: 0.78rem;
    }
    .dt-theme-filters .dt-col-filter:focus {
        outline: none;
        border-color: #cc0000;
        box-shadow: 0 0 0 0.15rem rgba(204, 0, 0, 0.2);
    }
    .dt-theme-filters .dt-col-filter-wrap {
        display: inline-flex;
    }
    .dataTables_wrapper .dataTables_processing {
        background: var(--bg-card);
        border: 1px solid var(--border);
        color: var(--text-primary);
        border-radius: 8px;
    }
    @media (max-width: 768px) {
        .dataTables_wrapper .row {
            row-gap: 0.5rem;
        }
        .dataTables_wrapper .dataTables_filter,
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_info,
        .dataTables_wrapper .dataTables_paginate {
            text-align: left !important;
            justify-content: flex-start !important;
        }
        .dataTables_wrapper .dataTables_filter input {
            width: 100%;
            min-width: 0;
        }
        .dataTables_wrapper .pagination {
            flex-wrap: wrap;
            gap: 0.25rem;
        }
    }
    </style>
    <!-- Anti-FOUC: apply saved theme BEFORE paint -->
    <script>try{var t=localStorage.getItem('dowera_theme');if(t)document.documentElement.setAttribute('data-theme',t);}catch(e){}</script>
</head>
<body>
<div class="lms-app">

<!-- ━━━━━━━━━━━━━━━━━━━━━━━━━━ SIDEBAR ━━━━━━━━━━━━━━━━━━━━━━━━━━ -->
<aside class="lms-sidebar" id="lmsSidebar">

    <!-- Brand Logo -->
    <div class="sidebar-brand">
        <!-- Default / Dark Theme Logo -->
        <img src="<?= BASE_URL ?>assets/img/dowera_dark.png" alt="Dowera" class="sidebar-logo theme-dark-logo">
        <!-- Light Theme Logo -->
        <img src="<?= BASE_URL ?>assets/img/dowera_logo.png" alt="Dowera" class="sidebar-logo theme-light-logo">
    </div>

    <!-- Navigation -->
    <nav class="sidebar-nav">

        <?php if (can('dashboard','view')): ?>
        <div class="nav-section-label">Main</div>
        <a href="<?= BASE_URL ?>pages/dashboard.php" class="nav-item <?= ($activeNav==='dashboard') ? 'active' : '' ?>">
            <div class="nav-icon"><i class="bi bi-grid-fill"></i></div>
            Dashboard
        </a>
        <?php endif; ?>

        <?php
        if (isset($pdo) && $pdo instanceof PDO) {
            ensureProductionMenuRights($pdo);
        }
        $canProdDashboard = can('production_dashboard', 'view');
        $canProdOrders = can('production', 'view');
        $prodNavRole = (string) ($_SESSION['role_slug'] ?? '');
        $isProdAdminNav = in_array($prodNavRole, ['super_admin', 'admin'], true);
        ?>
        <?php if ($canProdDashboard || $canProdOrders): ?>
        <div class="nav-section-label mt-3">Production</div>
        <?php if ($canProdDashboard): ?>
        <a href="<?= BASE_URL ?>pages/production_dashboard.php" class="nav-item <?= ($activeNav==='production_dashboard') ? 'active' : '' ?>">
            <div class="nav-icon"><i class="bi bi-speedometer2"></i></div>
            Production Dashboard
        </a>
        <?php endif; ?>
        <?php if ($canProdOrders): ?>
        <a href="<?= BASE_URL ?>pages/production.php" class="nav-item <?= ($activeNav==='production') ? 'active' : '' ?>">
            <div class="nav-icon"><i class="bi bi-hammer"></i></div>
            Production Orders
        </a>
        <?php endif; ?>
        <?php if ($isProdAdminNav && $canProdOrders): ?>
        <a href="<?= BASE_URL ?>pages/production.php?site_clearance=pending" class="nav-item <?= ($activeNav==='production_site_clearance') ? 'active' : '' ?>">
            <div class="nav-icon"><i class="bi bi-clipboard2-check"></i></div>
            Site Clearance Pending
        </a>
        <?php endif; ?>
        <?php endif; ?>

        <?php if (can('inquiries','view') || can('followups','view') || can('visits','view')): ?>
        <div class="nav-section-label mt-3">Lead Management</div>
            <?php if (can('inquiries','view')): ?>
            <a href="<?= BASE_URL ?>pages/inquiries.php" class="nav-item <?= ($activeNav==='inquiries') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-diagram-3-fill"></i></div>
                All Inquiries
                <span class="badge-count" id="sidebarPendingBadge" style="display:none;"></span>
            </a>
            <?php endif; ?>
            <?php if (can('followups','view')): ?>
            <a href="<?= BASE_URL ?>pages/followups.php" class="nav-item <?= ($activeNav==='followups') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-telephone-fill"></i></div>
                Follow-ups
                <span class="badge-count" id="sidebarDueFollowupsBadge" style="display:none;"></span>
            </a>
            <?php endif; ?>
            <?php if (can('visits','view')): ?>
            <a href="<?= BASE_URL ?>pages/visits.php" class="nav-item <?= ($activeNav==='visits') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-geo-alt-fill"></i></div>
                All Visits
            </a>
            <a href="<?= BASE_URL ?>pages/tracking.php" class="nav-item <?= ($activeNav==='tracking') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-geo-fill"></i></div>
                Live Tracking
            </a>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (can('dealers','view') || can('architects','view') || can('customers','view') || can('countries','view') || can('states','view') || can('cities','view') || can('sources','view') || can('site_types','view') || can('coating_shades','view') || can('silicon_colors','view') || can('glass_vendors','view') || can('planning_statuses','view') || can('leave_types','view')): ?>
        <div class="nav-section-label mt-3">Masters</div>
            <?php if (can('dealers','view')): ?>
            <a href="<?= BASE_URL ?>pages/dealers.php" class="nav-item <?= ($activeNav==='dealers') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-shop"></i></div>
                Dealers
            </a>
            <?php endif; ?>
            <?php if (can('architects','view')): ?>
            <a href="<?= BASE_URL ?>pages/architects.php" class="nav-item <?= ($activeNav==='architects') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-building"></i></div>
                Architects
            </a>
            <?php endif; ?>
            <?php if (can('customers','view')): ?>
            <a href="<?= BASE_URL ?>pages/customers.php" class="nav-item <?= ($activeNav==='customers') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-person-fill"></i></div>
                Customers
            </a>
            <?php endif; ?>
            <?php if (can('countries','view')): ?>
            <a href="<?= BASE_URL ?>pages/countries.php" class="nav-item <?= ($activeNav==='countries') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-globe2"></i></div>
                Countries
            </a>
            <?php endif; ?>
            <?php if (can('states','view')): ?>
            <a href="<?= BASE_URL ?>pages/states.php" class="nav-item <?= ($activeNav==='states') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-map"></i></div>
                States
            </a>
            <?php endif; ?>
            <?php if (can('cities','view')): ?>
            <a href="<?= BASE_URL ?>pages/cities.php" class="nav-item <?= ($activeNav==='cities') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-geo-alt"></i></div>
                Cities
            </a>
            <?php endif; ?>
            <?php if (can('sources','view')): ?>
            <a href="<?= BASE_URL ?>pages/inquiry_sources.php" class="nav-item <?= ($activeNav==='sources') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-funnel-fill"></i></div>
                Inquiry Sources
            </a>
            <?php endif; ?>
            <?php if (can('site_types','view')): ?>
            <a href="<?= BASE_URL ?>pages/site_types.php" class="nav-item <?= ($activeNav==='site_types') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-grid-3x3-gap-fill"></i></div>
                Site Types
            </a>
            <?php endif; ?>
            <?php if (can('coating_shades','view')): ?>
            <a href="<?= BASE_URL ?>pages/coating_shades.php" class="nav-item <?= ($activeNav==='coating_shades') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-palette2"></i></div>
                Coating Shades
            </a>
            <?php endif; ?>
            <?php if (can('silicon_colors','view')): ?>
            <a href="<?= BASE_URL ?>pages/silicon_colors.php" class="nav-item <?= ($activeNav==='silicon_colors') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-droplet-half"></i></div>
                Silicon Colors
            </a>
            <?php endif; ?>
            <?php if (can('leave_types','view')): ?>
            <a href="<?= BASE_URL ?>pages/leave_types.php" class="nav-item <?= ($activeNav==='leave_types') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-calendar-check"></i></div>
                Leave Types
            </a>
            <?php endif; ?>
            <?php if (can('glass_vendors','view')): ?>
            <a href="<?= BASE_URL ?>pages/glass_vendors.php" class="nav-item <?= ($activeNav==='glass_vendors') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-building"></i></div>
                Glass Vendors
            </a>
            <?php endif; ?>
            <?php if (can('planning_statuses','view')): ?>
            <a href="<?= BASE_URL ?>pages/planning_statuses.php" class="nav-item <?= ($activeNav==='planning_statuses') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-list-check"></i></div>
                Planning Statuses
            </a>
            <?php endif; ?>
            <?php if (can('inquiry_statuses','view')): ?>
            <a href="<?= BASE_URL ?>pages/inquiry_statuses.php" class="nav-item <?= ($activeNav==='inquiry_statuses') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-palette-fill"></i></div>
                Inquiry Status Master
            </a>
            <?php endif; ?>
            <?php if (can('followup_statuses','view')): ?>
            <a href="<?= BASE_URL ?>pages/followup_statuses.php" class="nav-item <?= ($activeNav==='followup_statuses') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-telephone-forward-fill"></i></div>
                Follow-up Master
            </a>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (can('attendance','view') || can('leaves','view')): ?>
        <div class="nav-section-label mt-3">HR & Attendance</div>
        <?php if (can('attendance','view')): ?>
        <a href="<?= BASE_URL ?>pages/attendance.php" class="nav-item <?= ($activeNav==='attendance') ? 'active' : '' ?>">
            <div class="nav-icon"><i class="bi bi-clock-fill"></i></div>
            Attendance
        </a>
        <?php endif; ?>
        <?php if (can('leaves','view')): ?>
        <a href="<?= BASE_URL ?>pages/leaves.php" class="nav-item <?= ($activeNav==='leaves') ? 'active' : '' ?>">
            <div class="nav-icon"><i class="bi bi-calendar2-minus-fill"></i></div>
            Leaves
        </a>
        <?php endif; ?>
        <?php endif; ?>

        <?php if (can('reports','view')): ?>
        <div class="nav-section-label mt-3">Reports</div>
        <a href="<?= BASE_URL ?>pages/reports.php" class="nav-item <?= ($activeNav==='reports') ? 'active' : '' ?>">
            <div class="nav-icon"><i class="bi bi-bar-chart-fill"></i></div>
            Reports
        </a>
        <?php endif; ?>

        <?php if (can('users','view') || can('roles','view')): ?>
        <div class="nav-section-label mt-3">Administration</div>
            <?php if (can('users','view')): ?>
            <a href="<?= BASE_URL ?>pages/users.php" class="nav-item <?= ($activeNav==='users') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-people-fill"></i></div>
                Users
            </a>
            <?php endif; ?>
            <?php if (can('roles','view')): ?>
            <a href="<?= BASE_URL ?>pages/roles.php" class="nav-item <?= ($activeNav==='roles') ? 'active' : '' ?>">
                <div class="nav-icon"><i class="bi bi-shield-lock-fill"></i></div>
                Roles & Permissions
            </a>
            <?php endif; ?>
        <?php endif; ?>

    </nav>

    <!-- User Info -->
    <div class="sidebar-user">
        <div class="user-avatar">
            <?php if (!empty($currentUser['profile_photo'])): ?>
                <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($currentUser['profile_photo']) ?>" alt="Avatar" style="width:100%; height:100%; object-fit:cover; border-radius:50%;">
            <?php else: ?>
                <?= strtoupper(substr($currentUser['name'], 0, 1)) ?>
            <?php endif; ?>
        </div>
        <div class="user-info">
            <div class="user-name fw-bold" style="font-size: 0.85rem;"><?= ucwords(htmlspecialchars($currentUser['name'])) ?></div>
            <div class="user-role opacity-50" style="font-size: 0.7rem;">@<?= htmlspecialchars($currentUser['username']) ?> • <?= ucwords(htmlspecialchars($currentUser['role_name'])) ?></div>
        </div>
        <a href="<?= BASE_URL ?>logout.php" title="Logout" style="color:rgba(255,255,255,0.3); font-size:1rem; transition:color 0.2s;" onmouseover="this.style.color='#CC0000'" onmouseout="this.style.color='rgba(255,255,255,0.3)'">
            <i class="bi bi-box-arrow-right"></i>
        </a>
    </div>

</aside>
<!-- ━━━━━━━━━━━━━━━━━━━━━━━━━━ END SIDEBAR ━━━━━━━━━━━━━━━━━━━━━━ -->

<!-- Main Content Wrapper -->
<div class="lms-main">

    <!-- Top Bar -->
    <div class="lms-topbar">
        <!-- Sidebar Toggle -->
        <button class="topbar-btn" id="sidebarToggle" aria-label="Toggle sidebar" title="Toggle sidebar">
            <i class="bi bi-chevron-double-left"></i>
        </button>

        <div class="topbar-title"><?= htmlspecialchars($pageTitle ?? 'Dashboard') ?></div>

        <div class="topbar-actions">

            <!-- Live Date & Time -->
            <div class="topbar-datetime d-none d-md-flex align-items-center gap-2">
                <i class="bi bi-calendar3 topbar-datetime-icon"></i>
                <span id="topbarDateTime" class="topbar-datetime-text"></span>
            </div>

            <!-- ☀️🌙 Theme Toggle -->
            <button class="topbar-btn theme-toggle-btn" id="themeToggleBtn" title="Toggle Light/Dark Theme" aria-label="Toggle theme">
                <i class="bi bi-sun-fill icon-sun"></i>
                <i class="bi bi-moon-fill icon-moon"></i>
            </button>

            <!-- Notifications -->
            <div class="topbar-notif-wrap" id="notifWrap" style="position:relative;">
                <button class="topbar-btn" id="notifBtn" title="Notifications" aria-label="Notifications">
                    <i class="bi bi-bell-fill"></i>
                    <span class="topbar-notif-badge" id="topbarUnreadNotifBadge" style="display:none;"></span>
                </button>
                <div class="topbar-notif-dropdown" id="notifDropdown">
                    <div class="notif-dd-head">
                        <div class="notif-dd-title">Notifications</div>
                        <button type="button" class="notif-mark-all" id="notifMarkAllBtn">Mark all read</button>
                    </div>
                    <div class="notif-dd-list" id="notifList">
                        <div class="notif-dd-empty">No notifications yet.</div>
                    </div>
                </div>
            </div>

            <!-- ⚙️ Settings Gear Icon with Dropdown -->
            <div class="topbar-settings-wrap" style="position:relative;">
                <button class="topbar-btn topbar-settings-btn" id="settingsGearBtn" title="Settings" aria-label="Quick Settings">
                    <i class="bi bi-gear-fill" id="settingsGearIcon"></i>
                </button>

                <!-- Settings Dropdown Panel -->
                <div class="settings-dropdown" id="settingsDropdown">
                    <div class="sd-header">
                        <div class="sd-title"><i class="bi bi-gear-fill text-red"></i> Quick Settings</div>
                        <button class="sd-close" id="settingsClose"><i class="bi bi-x"></i></button>
                    </div>
                    <div class="sd-user">
                        <div class="sd-avatar">
                            <?php if (!empty($currentUser['profile_photo'])): ?>
                                <img src="<?= BASE_URL ?>assets/uploads/profiles/<?= htmlspecialchars($currentUser['profile_photo']) ?>" alt="Avatar" style="width:100%; height:100%; object-fit:cover; border-radius:50%;">
                            <?php else: ?>
                                <?= strtoupper(substr($currentUser['name'],0,1)) ?>
                            <?php endif; ?>
                        </div>
                        <div>
                            <div class="sd-uname fw-bold"><?= ucwords(htmlspecialchars($currentUser['name'])) ?></div>
                            <div class="sd-uinfo small opacity-50">@<?= htmlspecialchars($currentUser['username']) ?></div>
                            <div class="sd-urole small" style="color: var(--text-primary); opacity: 0.6;"><?= ucwords(htmlspecialchars($currentUser['role_name'])) ?></div>
                        </div>
                    </div>
                    <div class="sd-divider"></div>
                    <a href="<?= BASE_URL ?>pages/profile.php" class="sd-item">
                        <i class="bi bi-person-circle"></i> My Profile
                    </a>
                    <?php if (can('users','view')): ?>
                    <a href="<?= BASE_URL ?>pages/users.php" class="sd-item">
                        <i class="bi bi-people-fill"></i> User Management
                    </a>
                    <?php endif; ?>

                    <?php if (can('roles','view')): ?>
                    <a href="<?= BASE_URL ?>pages/roles.php" class="sd-item">
                        <i class="bi bi-shield-lock-fill"></i> Roles & Permissions
                    </a>
                    <?php endif; ?>

                    <?php if (can('sources','view')): ?>
                    <a href="<?= BASE_URL ?>pages/inquiry_sources.php" class="sd-item">
                        <i class="bi bi-funnel-fill"></i> Inquiry Sources
                    </a>
                    <?php endif; ?>
    <?php if (can('followup_statuses','view')): ?>
    <a href="<?= BASE_URL ?>pages/followup_statuses.php" class="sd-item">
        <i class="bi bi-telephone-forward-fill"></i> Follow-up Statuses
    </a>
    <?php endif; ?>
    <div class="sd-divider"></div>
    <a href="<?= BASE_URL ?>pages/settings.php" class="sd-item">
        <i class="bi bi-sliders"></i> System Settings
    </a>
    <div class="sd-divider"></div>
    <a href="<?= BASE_URL ?>logout.php" class="sd-item sd-logout">
        <i class="bi bi-box-arrow-right"></i> Sign Out
    </a>
                </div>
            </div>
        </div>

        <style>
        /* ── Settings Gear Animation ── */
        .topbar-settings-btn { transition: all 0.2s; }
        .topbar-settings-btn.active { background: rgba(204,0,0,0.15); border-color: rgba(204,0,0,0.4); color: #CC0000; }
        #settingsGearIcon { transition: transform 0.5s ease; }
        .topbar-settings-btn.active #settingsGearIcon { transform: rotate(90deg); color: #CC0000; }

        /* ── Settings Dropdown ── */
        .settings-dropdown {
            position: absolute;
            top: calc(100% + 10px);
            right: 0;
            width: 240px;
            background: #161616;
            border: 1px solid rgba(255,255,255,0.08);
            border-radius: 12px;
            box-shadow: 0 20px 50px rgba(0,0,0,0.7), 0 0 0 1px rgba(204,0,0,0.1);
            z-index: 999;
            overflow: hidden;
            opacity: 0;
            visibility: hidden;
            transform: translateY(-8px) scale(0.97);
            transition: all 0.2s ease;
            transform-origin: top right;
        }
        .settings-dropdown.open {
            opacity: 1;
            visibility: visible;
            transform: translateY(0) scale(1);
        }
        .settings-dropdown::before {
            content: '';
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 2px;
            background: linear-gradient(90deg, #CC0000, #FF3333, #CC0000);
        }
        .sd-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.75rem 1rem 0.5rem;
        }
        .sd-title {
            font-size: 0.78rem;
            font-weight: 700;
            color: rgba(255,255,255,0.7);
            letter-spacing: 0.5px;
            display: flex;
            align-items: center;
            gap: 0.4rem;
        }
        .sd-close {
            width: 22px; height: 22px;
            border-radius: 50%;
            background: rgba(255,255,255,0.05);
            border: 1px solid rgba(255,255,255,0.08);
            color: rgba(255,255,255,0.4);
            display: flex; align-items: center; justify-content: center;
            cursor: pointer; font-size: 0.9rem;
            transition: all 0.2s;
        }
        .sd-close:hover { background: rgba(204,0,0,0.15); color: #CC0000; border-color: #CC0000; }
        .sd-user {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding: 0.6rem 1rem 0.75rem;
            background: rgba(255,255,255,0.02);
            margin: 0 0.5rem;
            border-radius: 8px;
        }
        .sd-avatar {
            width: 34px; height: 34px;
            border-radius: 50%;
            background: linear-gradient(135deg, #CC0000, #990000);
            color: white;
            display: flex; align-items: center; justify-content: center;
            font-size: 0.85rem; font-weight: 700;
            border: 2px solid rgba(204,0,0,0.3);
            flex-shrink: 0;
        }
        .sd-uname { font-size: 0.82rem; font-weight: 600; color: #F5F5F5; }
        .sd-urole { font-size: 0.68rem; color: rgba(255,255,255,0.4); margin-top: 1px; }
        .sd-divider { height: 1px; background: rgba(255,255,255,0.05); margin: 0.3rem 0; }
        .sd-item {
            display: flex;
            align-items: center;
            gap: 0.65rem;
            padding: 0.55rem 1rem;
            font-size: 0.8rem;
            color: rgba(255,255,255,0.55);
            text-decoration: none;
            transition: all 0.15s;
            cursor: pointer;
        }
        .sd-item i { width: 16px; text-align: center; font-size: 0.85rem; }
        .sd-item:hover { background: rgba(204,0,0,0.07); color: #F5F5F5; padding-left: 1.25rem; }
        .sd-item:hover i { color: #CC0000; }
        .sd-logout { color: rgba(204,0,0,0.7) !important; }
        .sd-logout:hover { background: rgba(204,0,0,0.1) !important; color: #FF3333 !important; }
        </style>

        <script>
        // ── Live DateTime Display ──
        function updateTopbarTime() {
            const now = new Date();
            const days = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
            const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
            const day = days[now.getDay()];
            const date = String(now.getDate()).padStart(2,'0');
            const month = months[now.getMonth()];
            const year = now.getFullYear();
            let h = now.getHours(), m = String(now.getMinutes()).padStart(2,'0');
            const ampm = h >= 12 ? 'PM' : 'AM';
            h = h % 12 || 12;
            const el = document.getElementById('topbarDateTime');
            if (el) el.textContent = `${day}, ${date} ${month} ${year} — ${h}:${m} ${ampm}`;
        }
        updateTopbarTime();
        setInterval(updateTopbarTime, 60000);

        // ── Settings Gear Toggle ──
        const settingsBtn  = document.getElementById('settingsGearBtn');
        const settingsDrop = document.getElementById('settingsDropdown');
        const settingsClose= document.getElementById('settingsClose');

        function closeNotifications() {
            const notifDrop = document.getElementById('notifDropdown');
            if (notifDrop) notifDrop.classList.remove('open');
        }
        function openSettings()  {
            closeNotifications();
            settingsBtn.classList.add('active');
            settingsDrop.classList.add('open');
        }
        function closeSettings() { settingsBtn.classList.remove('active'); settingsDrop.classList.remove('open'); }
        window.closeTopbarSettings = closeSettings;

        settingsBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            settingsDrop.classList.contains('open') ? closeSettings() : openSettings();
        });
        settingsClose.addEventListener('click', closeSettings);
        document.addEventListener('click', (e) => {
            if (!settingsBtn.contains(e.target) && !settingsDrop.contains(e.target)) closeSettings();
        });

        // ── Theme Toggle (Light ↔ Dark) ──
        const themeToggleBtn = document.getElementById('themeToggleBtn');
        const htmlEl = document.documentElement;

        // Sync button label to current theme
        function syncThemeBtn() {
            const isLight = htmlEl.getAttribute('data-theme') === 'light';
            themeToggleBtn.title = isLight ? 'Switch to Dark Mode' : 'Switch to Light Mode';
        }
        syncThemeBtn();

        themeToggleBtn.addEventListener('click', () => {
            const isLight = htmlEl.getAttribute('data-theme') === 'light';
            if (isLight) {
                htmlEl.removeAttribute('data-theme');
                localStorage.setItem('dowera_theme', 'dark');
            } else {
                htmlEl.setAttribute('data-theme', 'light');
                localStorage.setItem('dowera_theme', 'light');
            }
            syncThemeBtn();
        });

        // ── Real-Time Location Tracking (for Sales/Field Staff) ──
        <?php if (isLoggedIn()): ?>
            (function() {
                if (!navigator.geolocation) return;

                function sendLocation(pos) {
                    const params = new URLSearchParams();
                    params.append('latitude', pos.coords.latitude);
                    params.append('longitude', pos.coords.longitude);
                    params.append('accuracy', pos.coords.accuracy);

                    fetch('<?= BASE_URL ?>ajax/save_location.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: params
                    })
                    .then(r => r.json())
                    .then(d => { if (d.success) console.log('📍 Tracking:', d.message); })
                    .catch(e => console.error('Tracking Error:', e));
                }

                function track() {
                    navigator.geolocation.getCurrentPosition(sendLocation, null, {
                        enableHighAccuracy: true,
                        timeout: 10000
                    });
                }

                // Initial track + interval (60s)
                track();
                setInterval(track, 60000);
            })();
        <?php endif; ?>
        </script>
    </div>

    <!-- Page Content starts below -->
    <div class="lms-content">
