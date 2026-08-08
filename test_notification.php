<?php
/**
 * Dowera Systems — FCM Push Notification Tester
 * A utility to test sending push notifications via Firebase (Legacy & HTTP v1).
 */

// Basic error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Define BASEPATH to allow including firebase.php
define('BASEPATH', true);

// Include database config
$root = __DIR__;
require_once $root . '/config/db.php';

// Check if we have $pdo from config/db.php
if (!isset($pdo)) {
    die("<h1 style='color:red; font-family:sans-serif; text-align:center; margin-top:50px;'>Configuration Error: \$pdo variable not found.</h1>");
}

// Check if config/firebase.json exists and read it
$firebaseConfig = null;
$configFile = __DIR__ . '/config/firebase.json';
if (file_exists($configFile)) {
    $firebaseConfig = json_decode(file_get_contents($configFile), true);
}

// Set defaults
$defaultServerKey = $firebaseConfig['server_key'] ?? (defined('FCM_SERVER_KEY') ? FCM_SERVER_KEY : '');
$hasServiceAccount = isset($firebaseConfig['type']) && $firebaseConfig['type'] === 'service_account';

// Helper to generate Google OAuth2 Access Token using Service Account (No external dependencies)
function getGoogleAccessToken($config) {
    if (!isset($config['private_key']) || !isset($config['client_email'])) {
        throw new Exception("Missing private_key or client_email in firebase.json");
    }
    
    $privateKey = $config['private_key'];
    $clientEmail = $config['client_email'];
    
    $header = json_encode(['alg' => 'RS256', 'typ' => 'JWT']);
    $now = time();
    $payload = json_encode([
        'iss' => $clientEmail,
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => 'https://oauth2.googleapis.com/token',
        'exp' => $now + 3600,
        'iat' => $now
    ]);
    
    $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
    $base64UrlPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));
    
    $signature = '';
    if (!openssl_sign($base64UrlHeader . "." . $base64UrlPayload, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new Exception("Failed to sign JWT with openssl. Check if your private_key is valid.");
    }
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    
    $jwt = $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;
    
    // Exchange JWT for access token
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, 'https://oauth2.googleapis.com/token');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt
    ]));
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    
    if ($response === false) {
        throw new Exception("OAuth cURL request failed: " . $curlError);
    }
    
    $data = json_decode($response, true);
    if ($httpCode !== 200) {
        throw new Exception("Google OAuth returned status " . $httpCode . ": " . ($data['error_description'] ?? $response));
    }
    
    return $data['access_token'] ?? null;
}

// Handle Form Submission
$message = '';
$messageType = ''; // 'success' or 'error'
$logDetails = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $apiMode = trim((string)($_POST['api_mode'] ?? 'v1'));
    $token = trim((string)($_POST['token'] ?? ''));
    $title = trim((string)($_POST['title'] ?? ''));
    $body = trim((string)($_POST['body'] ?? ''));
    $serverKey = trim((string)($_POST['server_key'] ?? ''));
    $extraDataJson = trim((string)($_POST['extra_data'] ?? ''));
    
    // Parse custom JSON payload if provided
    $extraData = [];
    if (!empty($extraDataJson)) {
        $decoded = json_decode($extraDataJson, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $extraData = $decoded;
        } else {
            $message = 'Invalid Extra Data JSON format. Please check your JSON syntax.';
            $messageType = 'error';
        }
    }

    if ($messageType !== 'error') {
        if (empty($token)) {
            $message = 'FCM Token is required.';
            $messageType = 'error';
        } elseif ($apiMode === 'legacy' && empty($serverKey)) {
            $message = 'FCM Server Key is required for Legacy API mode.';
            $messageType = 'error';
        } elseif (empty($title) || empty($body)) {
            $message = 'Notification Title and Body are required.';
            $messageType = 'error';
        } else {
            try {
                if ($apiMode === 'v1') {
                    // Modern FCM HTTP v1 API
                    if (!$firebaseConfig || !$hasServiceAccount) {
                        throw new Exception("Service Account credentials not found in config/firebase.json. Please upload/create a valid service account JSON.");
                    }
                    
                    $logDetails .= "Generating Google OAuth2 Access Token using firebase.json Service Account...\n";
                    $accessToken = getGoogleAccessToken($firebaseConfig);
                    $logDetails .= "Access Token successfully generated!\n\n";
                    
                    $projectId = $firebaseConfig['project_id'] ?? '';
                    $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
                    
                    $payload = [
                        'message' => [
                            'token' => $token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body
                            ],
                            'data' => array_merge([
                                'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                                'title' => $title,
                                'body' => $body
                            ], array_map('strval', $extraData))
                        ]
                    ];
                    
                    $headers = [
                        'Authorization: Bearer ' . $accessToken,
                        'Content-Type: application/json'
                    ];
                    
                    $logDetails .= "Sending POST Request to FCM HTTP v1 API: " . $url . "\n";
                    $logDetails .= "Payload:\n" . json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n\n";
                    
                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $url);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
                    
                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlError = curl_error($ch);
                    curl_close($ch);
                    
                    $logDetails .= "HTTP Response Code: " . $httpCode . "\n";
                    if ($curlError) {
                        $logDetails .= "cURL Error: " . $curlError . "\n";
                    }
                    $logDetails .= "Response Body:\n" . ($response ?: "No response body received") . "\n";
                    
                    if ($response !== false && $httpCode === 200) {
                        $message = 'Notification fired successfully using modern FCM HTTP v1 API!';
                        $messageType = 'success';
                    } else {
                        $message = 'FCM Server rejected the message. Check response body below.';
                        $messageType = 'error';
                    }
                } else {
                    // Legacy FCM API
                    $url = 'https://fcm.googleapis.com/fcm/send';
                    $payload = [
                        'to' => $token,
                        'notification' => [
                            'title' => $title,
                            'body' => $body,
                            'sound' => 'default',
                            'badge' => 1
                        ],
                        'data' => array_merge([
                            'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                            'title' => $title,
                            'body' => $body
                        ], $extraData),
                        'priority' => 'high'
                    ];

                    $headers = [
                        'Authorization: key=' . $serverKey,
                        'Content-Type: application/json'
                    ];

                    $logDetails .= "Sending POST Request to Legacy FCM API: " . $url . "\n";
                    $logDetails .= "Payload:\n" . json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n\n";

                    $ch = curl_init();
                    curl_setopt($ch, CURLOPT_URL, $url);
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));

                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $curlError = curl_error($ch);
                    curl_close($ch);

                    $logDetails .= "HTTP Response Code: " . $httpCode . "\n";
                    if ($curlError) {
                        $logDetails .= "cURL Error: " . $curlError . "\n";
                    }
                    $logDetails .= "Response Body:\n" . ($response ?: "No response body received") . "\n";

                    if ($response !== false && $httpCode === 200) {
                        $resData = json_decode($response, true);
                        if (isset($resData['success']) && $resData['success'] > 0) {
                            $message = 'Notification fired successfully using legacy FCM API!';
                            $messageType = 'success';
                        } else {
                            $message = 'FCM Server rejected the message or token. Check response body below.';
                            $messageType = 'error';
                        }
                    } else {
                        $message = 'Failed to send notification. HTTP status is ' . $httpCode . '.';
                        $messageType = 'error';
                    }
                }
            } catch (Exception $ex) {
                $message = $ex->getMessage();
                $messageType = 'error';
                $logDetails .= "\nException occurred:\n" . $ex->getTraceAsString();
            }
        }
    }
}

// Fetch users with fcm_token from database to display in dropdown
$users = [];
try {
    $stmt = $pdo->query("SELECT id, name, username, fcm_token FROM users WHERE fcm_token IS NOT NULL AND fcm_token != '' ORDER BY name ASC");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Silent fail if table/column does not exist yet
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FCM Push Notification Tester</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-color: #0f172a;
            --card-bg: #1e293b;
            --text-primary: #f8fafc;
            --text-secondary: #94a3b8;
            --accent: #3b82f6;
            --accent-hover: #2563eb;
            --border-color: #334155;
            --success: #10b981;
            --error: #ef4444;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Inter', sans-serif;
            background-color: var(--bg-color);
            color: var(--text-primary);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
        }

        .container {
            width: 100%;
            max-width: 650px;
            background-color: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.3), 0 8px 10px -6px rgba(0, 0, 0, 0.3);
            overflow: hidden;
        }

        .header {
            padding: 24px 32px;
            background: linear-gradient(135deg, #1e3a8a 0%, #0f172a 100%);
            border-bottom: 1px solid var(--border-color);
        }

        .header h1 {
            font-size: 20px;
            font-weight: 600;
            color: var(--text-primary);
            letter-spacing: -0.025em;
        }

        .header p {
            font-size: 13px;
            color: var(--text-secondary);
            margin-top: 4px;
        }

        .form-body {
            padding: 32px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 500;
            color: var(--text-secondary);
            margin-bottom: 6px;
        }

        .input-control {
            width: 100%;
            padding: 10px 14px;
            background-color: #0f172a;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            color: var(--text-primary);
            font-family: inherit;
            font-size: 14px;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .input-control:focus {
            outline: none;
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.15);
        }

        select.input-control {
            cursor: pointer;
            appearance: none;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%2394a3b8'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M19 9l-7 7-7-7'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 14px center;
            background-size: 16px;
            padding-right: 40px;
        }

        textarea.input-control {
            resize: vertical;
            min-height: 80px;
        }

        .json-textarea {
            font-family: monospace;
            font-size: 13px;
        }

        .alert {
            padding: 14px 16px;
            border-radius: 8px;
            font-size: 14px;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
        }

        .alert-success {
            background-color: rgba(16, 185, 129, 0.1);
            border: 1px solid rgba(16, 185, 129, 0.2);
            color: var(--success);
        }

        .alert-error {
            background-color: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.2);
            color: var(--error);
        }

        .btn-submit {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            width: 100%;
            padding: 12px 20px;
            background-color: var(--accent);
            border: none;
            border-radius: 8px;
            color: white;
            font-size: 14px;
            font-weight: 500;
            cursor: pointer;
            transition: background-color 0.2s;
        }

        .btn-submit:hover {
            background-color: var(--accent-hover);
        }

        .logs-section {
            margin-top: 24px;
            padding: 16px;
            background-color: #0f172a;
            border: 1px solid var(--border-color);
            border-radius: 8px;
        }

        .logs-section h3 {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 8px;
        }

        .logs-section pre {
            font-family: monospace;
            font-size: 12px;
            color: #38bdf8;
            white-space: pre-wrap;
            word-break: break-all;
        }

        .hidden {
            display: none;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>FCM Push Notification Tester</h1>
            <p>Test sending real-time push notifications using Legacy FCM or modern HTTP v1 API</p>
        </div>
        <div class="form-body">
            <?php if (!empty($message)): ?>
                <div class="alert alert-<?php echo $messageType; ?>">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <form action="" method="POST">
                <div class="form-group">
                    <label for="api_mode">FCM API Protocol Mode</label>
                    <select id="api_mode" name="api_mode" class="input-control" onchange="toggleApiMode(this.value)">
                        <option value="v1" <?php echo (!isset($_POST['api_mode']) || $_POST['api_mode'] === 'v1') ? 'selected' : ''; ?>>
                            FCM HTTP v1 API (Auto using config/firebase.json)
                        </option>
                        <option value="legacy" <?php echo (isset($_POST['api_mode']) && $_POST['api_mode'] === 'legacy') ? 'selected' : ''; ?>>
                            Legacy FCM HTTP API (Requires Server Key starting with AAAA...)
                        </option>
                    </select>
                </div>

                <?php if (!empty($users)): ?>
                    <div class="form-group">
                        <label for="user_select">Quick Select Active User</label>
                        <select id="user_select" class="input-control" onchange="fillToken(this.value)">
                            <option value="">-- Select a User --</option>
                            <?php foreach ($users as $u): ?>
                                <option value="<?php echo htmlspecialchars($u['fcm_token']); ?>">
                                    <?php echo htmlspecialchars($u['name'] . ' (@' . $u['username'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div class="form-group" id="server_key_group">
                    <label for="server_key">FCM Server Key *</label>
                    <input type="password" id="server_key" name="server_key" class="input-control"
                        placeholder="Enter Firebase Legacy Server Key (starts with AAAA...)"
                        value="<?php echo isset($_POST['server_key']) ? htmlspecialchars($_POST['server_key']) : htmlspecialchars($defaultServerKey); ?>">
                </div>

                <div class="form-group">
                    <label for="token">FCM Device Token *</label>
                    <input type="text" id="token" name="token" class="input-control" required placeholder="Paste the FCM device token here" value="<?php echo isset($_POST['token']) ? htmlspecialchars($_POST['token']) : ''; ?>">
                </div>

                <div class="form-group">
                    <label for="title">Notification Title *</label>
                    <input type="text" id="title" name="title" class="input-control" required placeholder="e.g. New Inquiry Received" value="<?php echo isset($_POST['title']) ? htmlspecialchars($_POST['title']) : 'Test Notification'; ?>">
                </div>

                <div class="form-group">
                    <label for="body">Notification Body *</label>
                    <textarea id="body" name="body" class="input-control" required placeholder="e.g. You have a new follow-up scheduled for today."><?php echo isset($_POST['body']) ? htmlspecialchars($_POST['body']) : 'This is a test push notification from Dowera Systems.'; ?></textarea>
                </div>

                <div class="form-group">
                    <label for="extra_data">Extra Data (JSON Payload - Optional)</label>
                    <textarea id="extra_data" name="extra_data" class="input-control json-textarea" placeholder='{"type": "inquiry", "id": "123"}'><?php echo isset($_POST['extra_data']) ? htmlspecialchars($_POST['extra_data']) : ''; ?></textarea>
                </div>

                <button type="submit" class="btn-submit">Fire Notification 🔥</button>
            </form>

            <?php if (!empty($logDetails)): ?>
                <div class="logs-section">
                    <h3>Execution Output / Logs</h3>
                    <pre><?php echo htmlspecialchars($logDetails); ?></pre>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        function fillToken(val) {
            if (val) {
                document.getElementById('token').value = val;
            }
        }

        function toggleApiMode(mode) {
            const keyGroup = document.getElementById('server_key_group');
            const keyInput = document.getElementById('server_key');
            if (mode === 'v1') {
                keyGroup.classList.add('hidden');
                keyInput.removeAttribute('required');
            } else {
                keyGroup.classList.remove('hidden');
                keyInput.setAttribute('required', 'required');
            }
        }

        // Initialize display state
        toggleApiMode(document.getElementById('api_mode').value);
    </script>
</body>
</html>