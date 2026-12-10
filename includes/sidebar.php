<?php
$current_page = basename($_SERVER['PHP_SELF']);
?>
<div class="sidebar d-print-none" id="sidebar">
    <div class="brand">
        <!-- If user uploads logo, this will show. Alt text acts as fallback -->
        <img src="../assets/img/dowera_logo.png" alt="Dowera" class="sidebar-logo">

        <!-- Text Wrapper -->
        <!-- <div class="brand-text-wrapper">
            <span class="sidebar-brand-title">Matru Krupa ERP</span>
            <span class="sidebar-brand-subtitle">Production Suite</span>
        </div> -->

        <button class="btn btn-link text-white p-0 sidebar-toggle-btn ms-auto" id="sidebarToggle"
            title="Toggle Sidebar">
            <i class="bi bi-chevron-left"></i>
        </button>
    </div>
    <nav class="mt-4 sidebar-nav">
        <a href="dashboard.php" class="nav-link <?php echo $current_page == 'dashboard.php' ? 'active' : ''; ?>">
            <i class="bi bi-speedometer2"></i> <span>Dashboard</span>
        </a>

        <?php if (can('inquiries', 'view') || can('followups', 'view') || can('visits', 'view')): ?>
            <div class="text-uppercase text-muted fs-7 fw-bold px-4 mt-3 mb-2"><span>Lead Management</span></div>
        <?php endif; ?>

        <?php if (can('inquiries', 'view')): ?>
            <a href="inquiries.php" class="nav-link <?php echo $current_page == 'inquiries.php' ? 'active' : ''; ?>">
                <i class="bi bi-diagram-3-fill"></i> <span>All Inquiries</span>
            </a>
        <?php endif; ?>

        <?php if (can('followups', 'view')): ?>
            <a href="followups.php" class="nav-link <?php echo $current_page == 'followups.php' ? 'active' : ''; ?>">
                <i class="bi bi-telephone-fill"></i> <span>Follow-ups</span>
            </a>
        <?php endif; ?>

        <?php if (can('visits', 'view')): ?>
            <a href="visits.php" class="nav-link <?php echo $current_page == 'visits.php' ? 'active' : ''; ?>">
                <i class="bi bi-geo-alt-fill"></i> <span>Visits</span>
            </a>
        <?php endif; ?>

        <?php if (can('dealers', 'view') || can('architects', 'view') || can('customers', 'view') || can('sources', 'view') || can('site_types', 'view') || can('coating_shades', 'view')): ?>
            <div class="text-uppercase text-muted fs-7 fw-bold px-4 mt-3 mb-2"><span>Masters</span></div>
        <?php endif; ?>

        <?php if (can('dealers', 'view')): ?>
            <a href="dealers.php" class="nav-link <?php echo $current_page == 'dealers.php' ? 'active' : ''; ?>">
                <i class="bi bi-shop"></i> <span>Dealers</span>
            </a>
        <?php endif; ?>

        <?php if (can('architects', 'view')): ?>
            <a href="architects.php" class="nav-link <?php echo $current_page == 'architects.php' ? 'active' : ''; ?>">
                <i class="bi bi-building"></i> <span>Architects</span>
            </a>
        <?php endif; ?>

        <?php if (can('customers', 'view')): ?>
            <a href="customers.php" class="nav-link <?php echo $current_page == 'customers.php' ? 'active' : ''; ?>">
                <i class="bi bi-people"></i> <span>Customers</span>
            </a>
        <?php endif; ?>

        <?php if (can('sources', 'view')): ?>
            <a href="sources.php"
                class="nav-link <?php echo in_array($current_page, ['sources.php', 'inquiry_sources.php'], true) ? 'active' : ''; ?>">
                <i class="bi bi-funnel-fill"></i> <span>Inquiry Sources</span>
            </a>
        <?php endif; ?>

        <?php if (can('site_types', 'view')): ?>
            <a href="site_types.php" class="nav-link <?php echo $current_page == 'site_types.php' ? 'active' : ''; ?>">
                <i class="bi bi-grid-3x3-gap-fill"></i> <span>Site Types</span>
            </a>
        <?php endif; ?>

        <?php if (can('coating_shades', 'view')): ?>
            <a href="coating_shades.php" class="nav-link <?php echo $current_page == 'coating_shades.php' ? 'active' : ''; ?>">
                <i class="bi bi-palette2"></i> <span>Coating Shades</span>
            </a>
        <?php endif; ?>

        <div class="text-uppercase text-muted fs-7 fw-bold px-4 mt-3 mb-2"><span>Production</span></div>
        <a href="production.php"
            class="nav-link <?php echo in_array($current_page, ['production.php', 'production_order_create.php'], true) ? 'active' : ''; ?>">
            <i class="bi bi-hammer"></i> <span>Production Orders</span>
        </a>

        <div class="text-uppercase text-muted fs-7 fw-bold px-4 mt-3 mb-2"><span>HR &amp; Attendance</span></div>
        <a href="attendance.php" class="nav-link <?php echo $current_page == 'attendance.php' ? 'active' : ''; ?>">
            <i class="bi bi-person-check-fill"></i> <span>Attendance</span>
        </a>

        <div class="text-uppercase text-muted fs-7 fw-bold px-4 mt-3 mb-2"><span>Reports</span></div>
        <a href="reports.php" class="nav-link <?php echo $current_page == 'reports.php' ? 'active' : ''; ?>">
            <i class="bi bi-graph-up-arrow"></i> <span>Reports</span>
        </a>

        <div class="text-uppercase text-muted fs-7 fw-bold px-4 mt-3 mb-2"><span>Settings</span></div>
        <?php if (can('inquiry_statuses', 'view')): ?>
            <a href="inquiry_statuses.php"
                class="nav-link <?php echo $current_page == 'inquiry_statuses.php' ? 'active' : ''; ?>">
                <i class="bi bi-palette-fill"></i> <span>Inquiry Status Master</span>
            </a>
        <?php endif; ?>
        <?php if (can('followup_statuses', 'view')): ?>
            <a href="followup_statuses.php"
                class="nav-link <?php echo $current_page == 'followup_statuses.php' ? 'active' : ''; ?>">
                <i class="bi bi-telephone-forward-fill"></i> <span>Follow-up Status Master</span>
            </a>
        <?php endif; ?>
        <?php
        // Show Role master link for admins / super admins
        $roleSlug = $_SESSION['role_slug'] ?? ($_SESSION['role'] ?? null);
        if (in_array($roleSlug, ['super_admin', 'admin'])): ?>
            <a href="roles.php" class="nav-link <?php echo $current_page == 'roles.php' ? 'active' : ''; ?>">
                <i class="bi bi-shield-lock-fill"></i> <span>Roles &amp; Permissions</span>
            </a>
        <?php endif; ?>
        <?php if (in_array($roleSlug, ['super_admin', 'admin'])): ?>
            <a href="users.php" class="nav-link <?php echo $current_page == 'users.php' ? 'active' : ''; ?>">
                <i class="bi bi-person-badge"></i> <span>Users</span>
            </a>
            <a href="manage_apps.php" class="nav-link <?php echo $current_page == 'manage_apps.php' ? 'active' : ''; ?>">
                <i class="bi bi-cloud-arrow-up-fill"></i> <span>Manage Apps &amp; APIs</span>
            </a>
        <?php endif; ?>
    </nav>

</div>

<script>
    // Sidebar Logic
    document.addEventListener('DOMContentLoaded', function () {
        const sidebar = document.getElementById('sidebar');
        const menuToggle = document.getElementById('menu-toggle');
        const sidebarToggle = document.getElementById('sidebarToggle');

        // Check local storage only for Desktop preference. On mobile, default is always closed.
        const isMobile = window.innerWidth <= 768;
        const isCollapsedPreference = localStorage.getItem('sidebarCollapsed') === 'true';

        function setSidebarState(collapsed) {
            if (collapsed) {
                sidebar.classList.add('collapsed');
                document.body.classList.add('sidebar-collapsed');
                if (sidebarToggle) {
                    const icon = sidebarToggle.querySelector('i');
                    if (icon) icon.className = 'bi bi-chevron-right';
                }
            } else {
                sidebar.classList.remove('collapsed');
                document.body.classList.remove('sidebar-collapsed');
                if (sidebarToggle) {
                    const icon = sidebarToggle.querySelector('i');
                    if (icon) icon.className = 'bi bi-chevron-left';
                }
            }
        }

        function toggleSidebar() {
            if (!sidebar) return;
            const isCurrentlyCollapsed = sidebar.classList.contains('collapsed');
            const newState = !isCurrentlyCollapsed;

            setSidebarState(newState);
            localStorage.setItem('sidebarCollapsed', newState);
        }

        // Initialize
        if (sidebar) {
            // On Desktop: Restore preference. On Mobile: Start closed (which is default CSS, unless 'collapsed' class implies OPEN on mobile).
            // My CSS for mobile: .sidebar (hidden), .sidebar.collapsed (visible).
            // Wait, if CSS mobile .collapsed = visible, then we want to start with NO 'collapsed' class on mobile to be hidden.

            if (!isMobile) {
                // Desktop behavior: collapsed means shrunk
                if (isCollapsedPreference) {
                    setSidebarState(true);
                }
            } else {
                // Mobile behavior: 
                // We want it hidden by default.
                // If the user previously "collapsed" the sidebar on desktop, we don't want that to mean "Open" on mobile.
                // So we explicitly ensure it is closed (no 'collapsed' class) on load for mobile.
                setSidebarState(false);
            }
        }

        // Toggle Button (Header)
        if (menuToggle) {
            menuToggle.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                toggleSidebar();
            });
        } else {
            console.error('Menu toggle button not found');
        }

        // Sidebar Internal Toggle
        if (sidebarToggle) {
            sidebarToggle.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                toggleSidebar();
            });
        }

        // Close sidebar when clicking outside on mobile
        document.addEventListener('click', function (e) {
            if (window.innerWidth <= 768) {
                const isClickInsideSidebar = sidebar.contains(e.target);
                const isClickOnToggle = menuToggle && menuToggle.contains(e.target);

                // If sidebar is 'open' (which in my confusing CSS mobile logic is having class .collapsed)
                if (sidebar.classList.contains('collapsed') && !isClickInsideSidebar && !isClickOnToggle) {
                    setSidebarState(false); // Close it
                }
            }
        });
    });
</script>