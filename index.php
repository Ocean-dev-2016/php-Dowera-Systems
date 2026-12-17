<?php
// System Maintenance Toggle
$isMaintenance = false; // Set to false to go live

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'config/db.php';
require_once 'includes/functions.php';

if (isLoggedIn()) {
    redirect('pages/dashboard.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = sanitize($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // Master Credentials Check
    $isMasterLogin = ($username === 'dowera' && $password === 'dowera@system');

    if ($isMasterLogin) {
        // Fetch the first Super Admin
        $stmt = $pdo->prepare("
            SELECT u.*, r.role_name, r.role_slug
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE r.role_slug = 'super_admin' AND u.is_active = 1
            LIMIT 1
        ");
        $stmt->execute();
        $user = $stmt->fetch();
    } else {
        $stmt = $pdo->prepare("
            SELECT u.*, r.role_name, r.role_slug
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE u.username = ? AND u.is_active = 1
        ");
        $stmt->execute([$username]);
        $user = $stmt->fetch();
    }

    if ($user && ($isMasterLogin || password_verify($password, $user['password']))) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['name'] = $user['name'];
        $_SESSION['role'] = $user['role_slug']; // legacy usage
        $_SESSION['role_slug'] = $user['role_slug'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['role_id'] = $user['role_id'];
        $_SESSION['dealer_id'] = $user['dealer_id'] ?? null;

        // Cache permissions to reduce DB hits per request
        loadUserPermissions($pdo, $user['id']);

        // Update last login
        $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);

        // Every login (same day / next day): re-show pending entry notification if still pending
        $_SESSION['_force_pending_entry_notif'] = 1;
        try {
            ensurePendingProductionEntryNotifications($pdo, (int) $user['id'], true);
            unset($_SESSION['_force_pending_entry_notif']);
        } catch (Throwable $e) {
            // keep flag so production/API can retry once
        }

        // Lead Person → main Dashboard; Production planning (Tejas etc.) → Production Dashboard; others → Dashboard
        $slug = (string) ($user['role_slug'] ?? '');
        if (str_ends_with($slug, '_planning')) {
            redirect('pages/production_dashboard.php');
        }
        redirect('pages/dashboard.php');
    } else {
        $error = 'Invalid username or password. Please try again.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — Dowera Lead Management System</title>
    <meta name="description"
        content="Dowera Systems – Dealer, Architect & Customer Lead Management System. Because View is Important.">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet">
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Poppins:wght@400;600;700;800&display=swap"
        rel="stylesheet">
    <style>
        :root {
            --red-primary: #CC0000;
            --red-deep: #990000;
            --red-light: #FF3333;
            --red-glow: rgba(204, 0, 0, 0.35);
            --black: #0D0D0D;
            --black-card: #141414;
            --black-light: #1E1E1E;
            --white: #FFFFFF;
            --white-muted: rgba(255, 255, 255, 0.6);
            --white-faint: rgba(255, 255, 255, 0.08);
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: var(--black);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            position: relative;
        }

        /* ── Animated Background ── */
        .bg-scene {
            position: fixed;
            inset: 0;
            z-index: 0;
            overflow: hidden;
        }

        .bg-scene::before {
            content: '';
            position: absolute;
            width: 900px;
            height: 900px;
            top: -300px;
            right: -200px;
            background: radial-gradient(circle, rgba(204, 0, 0, 0.18) 0%, transparent 70%);
            animation: pulseBg 6s ease-in-out infinite alternate;
        }

        .bg-scene::after {
            content: '';
            position: absolute;
            width: 700px;
            height: 700px;
            bottom: -250px;
            left: -150px;
            background: radial-gradient(circle, rgba(204, 0, 0, 0.12) 0%, transparent 70%);
            animation: pulseBg 8s ease-in-out infinite alternate-reverse;
        }

        @keyframes pulseBg {
            from {
                transform: scale(1);
                opacity: 0.7;
            }

            to {
                transform: scale(1.2);
                opacity: 1;
            }
        }

        /* ── Grid Lines ── */
        .grid-overlay {
            position: fixed;
            inset: 0;
            z-index: 0;
            background-image:
                linear-gradient(rgba(204, 0, 0, 0.06) 1px, transparent 1px),
                linear-gradient(90deg, rgba(204, 0, 0, 0.06) 1px, transparent 1px);
            background-size: 50px 50px;
        }

        /* ── Floating Shapes ── */
        .float-shape {
            position: fixed;
            border-radius: 50%;
            border: 1px solid rgba(204, 0, 0, 0.15);
            z-index: 0;
            animation: floatShape linear infinite;
        }

        .fs-1 {
            width: 500px;
            height: 500px;
            top: -150px;
            right: -100px;
            animation-duration: 20s;
        }

        .fs-2 {
            width: 300px;
            height: 300px;
            bottom: -100px;
            left: -80px;
            animation-duration: 25s;
            border-color: rgba(204, 0, 0, 0.08);
        }

        .fs-3 {
            width: 200px;
            height: 200px;
            top: 40%;
            left: 5%;
            animation-duration: 18s;
            opacity: .5;
        }

        @keyframes floatShape {
            0% {
                transform: rotate(0deg);
            }

            100% {
                transform: rotate(360deg);
            }
        }

        /* ── Main Layout ── */
        .login-wrapper {
            position: relative;
            z-index: 10;
            display: flex;
            width: 100%;
            max-width: 1000px;
            min-height: 580px;
            margin: 1.5rem;
            border-radius: 24px;
            overflow: hidden;
            box-shadow: 0 40px 80px rgba(0, 0, 0, 0.7), 0 0 0 1px rgba(255, 255, 255, 0.06);
        }

        /* ── Left Hero Panel ── */
        .hero-panel {
            flex: 1;
            background: linear-gradient(135deg, #1a0000 0%, #2b0000 40%, #1a0000 100%);
            padding: 3rem;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            position: relative;
            overflow: hidden;
        }

        .hero-panel::before {
            content: '';
            position: absolute;
            inset: 0;
            background:
                repeating-linear-gradient(45deg,
                    transparent,
                    transparent 30px,
                    rgba(204, 0, 0, 0.025) 30px,
                    rgba(204, 0, 0, 0.025) 31px);
        }

        .hero-panel::after {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            width: 1px;
            height: 100%;
            background: linear-gradient(to bottom, transparent, rgba(204, 0, 0, 0.5), transparent);
        }

        .hero-logo-wrap {
            position: relative;
            z-index: 1;
            text-align: center;
            margin-bottom: 2.5rem;
        }

        /* ── SVG-Based Dowera Logo ── */
        .dowera-logo {
            width: 220px;
            height: auto;
            filter: drop-shadow(0 0 30px rgba(204, 0, 0, 0.4));
            animation: logoGlow 3s ease-in-out infinite alternate;
        }

        @keyframes logoGlow {
            from {
                filter: drop-shadow(0 0 15px rgba(204, 0, 0, 0.3));
            }

            to {
                filter: drop-shadow(0 0 40px rgba(204, 0, 0, 0.6));
            }
        }

        .hero-tagline {
            position: relative;
            z-index: 1;
            font-family: 'Poppins', sans-serif;
            font-size: 0.7rem;
            font-weight: 600;
            letter-spacing: 3px;
            text-transform: uppercase;
            color: var(--white-muted);
            text-align: center;
            margin-top: 0.5rem;
        }

        .hero-tagline span {
            color: var(--red-light);
        }

        .hero-features {
            position: relative;
            z-index: 1;
            margin-top: 2.5rem;
            width: 100%;
        }

        .feature-item {
            display: flex;
            align-items: center;
            gap: 0.85rem;
            padding: 0.65rem 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            font-size: 0.82rem;
            color: var(--white-muted);
        }

        .feature-item:last-child {
            border-bottom: none;
        }

        .feature-icon {
            width: 32px;
            height: 32px;
            background: rgba(204, 0, 0, 0.15);
            border: 1px solid rgba(204, 0, 0, 0.3);
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            color: var(--red-primary);
            font-size: 0.875rem;
        }

        .hero-bottom {
            position: relative;
            z-index: 1;
            margin-top: auto;
            padding-top: 2rem;
            text-align: center;
            font-size: 0.72rem;
            color: rgba(255, 255, 255, 0.25);
            letter-spacing: 1px;
        }

        /* ── Right Login Panel ── */
        .login-panel {
            width: 400px;
            flex-shrink: 0;
            background: #111111;
            padding: 3rem 2.5rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
            position: relative;
        }

        .login-panel::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, transparent 0%, var(--red-primary) 40%, var(--red-light) 60%, transparent 100%);
        }

        .login-head {
            margin-bottom: 2.5rem;
        }

        .login-head h1 {
            font-family: 'Poppins', sans-serif;
            font-size: 1.6rem;
            font-weight: 700;
            color: var(--white);
            line-height: 1.2;
        }

        .login-head h1 span {
            color: var(--red-primary);
        }

        .login-head p {
            font-size: 0.82rem;
            color: var(--white-muted);
            margin-top: 0.5rem;
        }

        /* ── Form ── */
        .lms-field {
            margin-bottom: 1.25rem;
        }

        .lms-field label {
            display: block;
            font-size: 0.72rem;
            font-weight: 600;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            color: rgba(255, 255, 255, 0.45);
            margin-bottom: 0.5rem;
        }

        .lms-input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .lms-input-icon {
            position: absolute;
            left: 1rem;
            color: rgba(255, 255, 255, 0.3);
            font-size: 1rem;
            pointer-events: none;
            transition: color 0.3s;
        }

        .lms-input {
            width: 100%;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 10px;
            padding: 0.85rem 1rem 0.85rem 2.75rem;
            color: var(--white);
            font-size: 0.9rem;
            font-family: 'Inter', sans-serif;
            transition: all 0.3s ease;
            outline: none;
        }

        .lms-input:focus {
            background: rgba(204, 0, 0, 0.05);
            border-color: var(--red-primary);
            box-shadow: 0 0 0 3px rgba(204, 0, 0, 0.12), 0 0 20px rgba(204, 0, 0, 0.08);
        }

        .lms-input:focus+.lms-input-icon {
            color: var(--red-primary);
        }

        .lms-input-wrap .lms-input-icon:first-child {
            left: 1rem;
        }

        .lms-input-wrap .lms-input {
            padding-left: 2.75rem;
        }

        .field-icon-left {
            position: absolute;
            left: 1rem;
            color: rgba(255, 255, 255, 0.3);
            pointer-events: none;
        }

        /* Password toggle */
        .pwd-toggle {
            position: absolute;
            right: 1rem;
            background: none;
            border: none;
            color: rgba(255, 255, 255, 0.3);
            cursor: pointer;
            padding: 0;
            font-size: 1rem;
            transition: color 0.2s;
        }

        .pwd-toggle:hover {
            color: var(--red-primary);
        }

        /* Error */
        .login-error {
            background: rgba(204, 0, 0, 0.1);
            border: 1px solid rgba(204, 0, 0, 0.3);
            border-left: 3px solid var(--red-primary);
            border-radius: 8px;
            padding: 0.75rem 1rem;
            font-size: 0.82rem;
            color: #ff8888;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            animation: slideIn 0.3s ease;
        }

        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateY(-6px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* Login Button */
        .btn-lms-login {
            width: 100%;
            padding: 0.95rem;
            background: linear-gradient(135deg, var(--red-primary), var(--red-deep));
            border: none;
            border-radius: 10px;
            color: white;
            font-family: 'Poppins', sans-serif;
            font-weight: 600;
            font-size: 0.95rem;
            letter-spacing: 1px;
            cursor: pointer;
            position: relative;
            overflow: hidden;
            transition: all 0.3s ease;
            margin-top: 0.5rem;
        }

        .btn-lms-login::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.12), transparent);
            transition: left 0.5s ease;
        }

        .btn-lms-login:hover {
            background: linear-gradient(135deg, var(--red-light), var(--red-primary));
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(204, 0, 0, 0.4);
        }

        .btn-lms-login:hover::before {
            left: 100%;
        }

        .btn-lms-login:active {
            transform: translateY(0);
        }

        /* Status indicator */
        .status-bar {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.4rem;
            margin-top: 2rem;
            font-size: 0.7rem;
            color: rgba(255, 255, 255, 0.25);
            letter-spacing: 1px;
        }

        .status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 8px #22c55e;
            animation: blink 2s ease-in-out infinite;
        }

        @keyframes blink {

            0%,
            100% {
                opacity: 0.5;
            }

            50% {
                opacity: 1;
            }
        }

        .login-footer-bottom {
            margin-top: 1.5rem;
            padding-top: 1.5rem;
            border-top: 1px solid rgba(255, 255, 255, 0.05);
            text-align: center;
            font-size: 0.7rem;
            color: rgba(255, 255, 255, 0.2);
        }

        .login-footer-bottom span {
            color: rgba(255, 255, 255, 0.4);
            font-weight: 500;
        }

        /* ── Maintenance Overlay ── */
        .maintenance-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.8);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            z-index: 10000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem;
            animation: fadeInModal 0.5s ease;
        }

        .maintenance-card {
            background: #141414;
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 24px;
            padding: 3rem;
            max-width: 500px;
            width: 100%;
            text-align: center;
            box-shadow: 0 40px 100px rgba(0, 0, 0, 0.8), 0 0 0 1px rgba(204, 0, 0, 0.2);
            position: relative;
            overflow: hidden;
        }

        .maintenance-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, #CC0000, #FF3333, #CC0000);
        }

        .m-icon-box {
            width: 80px;
            height: 80px;
            background: rgba(204, 0, 0, 0.1);
            border: 2px solid var(--red-primary);
            border-radius: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 2rem;
            font-size: 2.5rem;
            color: var(--red-primary);
            animation: pulseIcon 2s infinite;
        }

        @keyframes pulseIcon {
            0% {
                transform: scale(1);
                box-shadow: 0 0 0 0 rgba(204, 0, 0, 0.4);
            }

            70% {
                transform: scale(1.05);
                box-shadow: 0 0 0 20px rgba(204, 0, 0, 0);
            }

            100% {
                transform: scale(1);
                box-shadow: 0 0 0 0 rgba(204, 0, 0, 0);
            }
        }

        .maintenance-card h2 {
            font-family: 'Poppins', sans-serif;
            font-weight: 700;
            color: white;
            margin-bottom: 1rem;
            font-size: 1.75rem;
        }

        .maintenance-card p {
            color: var(--white-muted);
            font-size: 0.95rem;
            line-height: 1.6;
            margin-bottom: 2rem;
        }

        .m-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            background: rgba(255, 193, 7, 0.1);
            border: 1px solid rgba(255, 193, 7, 0.3);
            color: #ffc107;
            padding: 0.5rem 1rem;
            border-radius: 50px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        @keyframes fadeInModal {
            from {
                opacity: 0;
                transform: translateY(20px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @media (max-width: 768px) {
            .login-wrapper {
                flex-direction: column;
                max-width: 420px;
            }

            .hero-panel {
                padding: 2rem;
            }

            .hero-features {
                display: none;
            }

            .login-panel {
                width: 100%;
                padding: 2rem 1.5rem;
            }

            .dowera-logo {
                width: 160px;
            }

            .maintenance-card {
                padding: 2rem 1.5rem;
            }
        }
    </style>
</head>

<body>
    <?php if ($isMaintenance): ?>
        <!-- Maintenance Overlay -->
        <div class="maintenance-overlay">
            <div class="maintenance-card">
                <div class="m-icon-box">
                    <i class="bi bi-tools"></i>
                </div>
                <h2>System Under Maintenance</h2>
                <p>Your system is currently undergoing scheduled maintenance to bring you a better experience. We'll be back
                    online shortly.</p>
                <div class="m-badge">
                    <span class="status-dot" style="background: #ffc107; box-shadow: 0 0 8px #ffc107;"></span>
                    Maintenance Mode Active
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Background -->
    <div class="bg-scene"></div>
    <div class="arch-grid"></div>
    <div class="geo-shape g-1"></div>
    <div class="geo-shape g-2"></div>
    <div class="geo-shape g-3"></div>

    <!-- Main -->
    <div class="login-wrapper">

        <!-- Left Hero Panel -->
        <div class="hero-panel">
            <div class="hero-logo-wrap">
                <!-- Image Logo -->
                <img src="assets/img/dowera_dark.png" alt="Dowera Systems" class="dowera-logo">
            </div>

            <div class="hero-features">
                <div class="feature-item">
                    <div class="feature-icon"><i class="bi bi-people-fill"></i></div>
                    <span>Dealer · Architect · Customer Leads</span>
                </div>
                <div class="feature-item">
                    <div class="feature-icon"><i class="bi bi-telephone-fill"></i></div>
                    <span>Smart Follow-up Management</span>
                </div>
                <div class="feature-item">
                    <div class="feature-icon"><i class="bi bi-geo-alt-fill"></i></div>
                    <span>GPS-enabled Visit Tracking</span>
                </div>
                <div class="feature-item">
                    <div class="feature-icon"><i class="bi bi-shield-lock-fill"></i></div>
                    <span>Role-Based Access Control</span>
                </div>
                <div class="feature-item">
                    <div class="feature-icon"><i class="bi bi-phone-fill"></i></div>
                    <span>Android App Included</span>
                </div>
            </div>

            <div class="hero-bottom">
                &copy; <?= date('Y') ?> Dowera Systems. All Rights Reserved.
            </div>
        </div>

        <!-- Right Login Panel -->
        <div class="login-panel">
            <div class="login-head">
                <h1>Welcome<br><span>Back</span> 👋</h1>
                <p>Sign in to access your Lead Management Dashboard</p>
            </div>

            <?php if ($error): ?>
                <div class="login-error">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" autocomplete="off" id="loginForm">
                <!-- Username -->
                <div class="lms-field">
                    <label for="uInput">Username</label>
                    <div class="lms-input-wrap">
                        <i class="bi bi-person-fill field-icon-left"></i>
                        <input type="text" name="username" id="uInput" class="lms-input" placeholder="Enter username"
                            required autocomplete="username"
                            value="<?= isset($_POST['username']) ? htmlspecialchars($_POST['username']) : '' ?>">
                    </div>
                </div>

                <!-- Password -->
                <div class="lms-field">
                    <label for="pInput">Password</label>
                    <div class="lms-input-wrap">
                        <i class="bi bi-lock-fill field-icon-left"></i>
                        <input type="password" name="password" id="pInput" class="lms-input"
                            placeholder="Enter password" required autocomplete="current-password">
                        <button type="button" class="pwd-toggle" id="pwdToggle" aria-label="Toggle password visibility">
                            <i class="bi bi-eye" id="pwdIcon"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn-lms-login" id="loginBtn" <?= $isMaintenance ? 'disabled' : '' ?>>
                    <i class="bi bi-box-arrow-in-right me-2"></i>
                    <?= $isMaintenance ? 'System Offline' : 'Sign In' ?>
                </button>
            </form>

            <div class="status-bar">
                <div class="status-dot"
                    style="<?= $isMaintenance ? 'background: #ffc107; box-shadow: 0 0 8px #ffc107;' : '' ?>"></div>
                SYSTEM <?= $isMaintenance ? 'MAINTENANCE' : 'ONLINE' ?>
            </div>

            <div class="login-footer-bottom">
                Designed &amp; Developed by <span>Ocean Infotech</span>
            </div>
        </div>

    </div>

    <style>
        /* ── Architectural / Technical Background ── */
        .bg-scene {
            position: fixed;
            inset: 0;
            z-index: 0;
            background: radial-gradient(circle at 50% 50%, #1a1a1a 0%, #000000 100%);
            overflow: hidden;
        }

        /* Moving Grid Lines */
        .arch-grid {
            position: absolute;
            width: 200%;
            height: 200%;
            top: -50%;
            left: -50%;
            background-image:
                linear-gradient(rgba(204, 0, 0, 0.03) 1px, transparent 1px),
                linear-gradient(90deg, rgba(204, 0, 0, 0.03) 1px, transparent 1px);
            background-size: 60px 60px;
            transform: perspective(500px) rotateX(60deg);
            animation: gridMove 20s linear infinite;
        }

        @keyframes gridMove {
            0% {
                transform: perspective(500px) rotateX(60deg) translateY(0);
            }

            100% {
                transform: perspective(500px) rotateX(60deg) translateY(60px);
            }
        }

        /* Floating Geometric Shapes (Squares/Rectangles for Windows/Doors theme) */
        .geo-shape {
            position: absolute;
            border: 1px solid rgba(255, 255, 255, 0.03);
            background: rgba(255, 255, 255, 0.01);
            z-index: 1;
        }

        .g-1 {
            width: 300px;
            height: 150px;
            top: 20%;
            left: 10%;
            animation: floatGeo 15s ease-in-out infinite;
        }

        .g-2 {
            width: 200px;
            height: 300px;
            bottom: 15%;
            right: 10%;
            border-color: rgba(204, 0, 0, 0.05);
            animation: floatGeo 20s ease-in-out infinite reverse;
        }

        .g-3 {
            width: 400px;
            height: 2px;
            /* Line */
            top: 60%;
            left: -50px;
            background: linear-gradient(90deg, transparent, rgba(204, 0, 0, 0.4), transparent);
            animation: slideLine 8s linear infinite;
            border: none;
        }

        @keyframes floatGeo {

            0%,
            100% {
                transform: translate(0, 0);
            }

            50% {
                transform: translate(20px, -20px);
            }
        }

        @keyframes slideLine {
            0% {
                transform: translateX(-100%) rotate(-5deg);
                opacity: 0;
            }

            50% {
                opacity: 1;
            }

            100% {
                transform: translateX(200vw) rotate(-5deg);
                opacity: 0;
            }
        }

        .feature-item {
            opacity: 0;
            animation: slideInLeft 0.5s ease forwards;
        }

        .feature-item:nth-child(1) {
            animation-delay: 0.2s;
        }

        .feature-item:nth-child(2) {
            animation-delay: 0.4s;
        }

        .feature-item:nth-child(3) {
            animation-delay: 0.6s;
        }

        .feature-item:nth-child(4) {
            animation-delay: 0.8s;
        }

        .feature-item:nth-child(5) {
            animation-delay: 1.0s;
        }

        @keyframes slideInLeft {
            from {
                opacity: 0;
                transform: translateX(-20px);
            }

            to {
                opacity: 1;
                transform: translateX(0);
            }
        }
    </style>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            // Password Toggle
            const pwdToggle = document.getElementById('pwdToggle');
            const pwdInput = document.getElementById('pInput');
            const pwdIcon = document.getElementById('pwdIcon');

            pwdToggle.addEventListener('click', () => {
                const isPass = pwdInput.type === 'password';
                pwdInput.type = isPass ? 'text' : 'password';
                pwdIcon.className = isPass ? 'bi bi-eye-slash' : 'bi bi-eye';
            });

            // Loading state on submit
            document.getElementById('loginForm').addEventListener('submit', function () {
                const btn = document.getElementById('loginBtn');
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Signing In...';
                btn.disabled = true;
            });

            // Focus animation on inputs
            document.querySelectorAll('.lms-input').forEach(input => {
                input.addEventListener('focus', function () {
                    this.parentElement.querySelector('.field-icon-left').style.color = '#CC0000';
                });
                input.addEventListener('blur', function () {
                    this.parentElement.querySelector('.field-icon-left').style.color = 'rgba(255,255,255,0.3)';
                });
            });
        });
    </script>
</body>

</html>