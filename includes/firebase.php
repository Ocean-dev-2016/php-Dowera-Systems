<?php
/**
 * Dowera API v1 — Firebase Cloud Messaging Helper
 */

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Send Firebase Push Notification using HTTP v1 (with auto OAuth2 fallback) or Legacy FCM HTTP API
 * 
 * @param string|null $token Target device token
 * @param string $title Notification title
 * @param string $body Notification message body
 * @param array $data Extra payload parameters
 * @return bool True if notification sent successfully
 */
function sendFirebaseNotification(?string $token, string $title, string $body, array $data = []): bool
{
    if (empty($token)) {
        return false;
    }

    // Load server key from constant or JSON config file
    $serverKey = '';
    $firebaseConfig = null;
    $configFile = __DIR__ . '/../config/firebase.json';

    if (defined('FCM_SERVER_KEY')) {
        $serverKey = FCM_SERVER_KEY;
    } elseif (file_exists($configFile)) {
        $firebaseConfig = json_decode(file_get_contents($configFile), true);
        $serverKey = $firebaseConfig['server_key'] ?? '';
    }

    // If serverKey exists, use Legacy FCM HTTP API
    if (!empty($serverKey)) {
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
            ], $data),
            'priority' => 'high'
        ];

        $headers = [
            'Authorization: key=' . $serverKey,
            'Content-Type: application/json'
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            error_log("FCM Curl Failed: " . curl_error($ch));
            return false;
        }

        if ($httpCode !== 200) {
            error_log("FCM HTTP Error: Status " . $httpCode . ", Response: " . $response);
            return false;
        }

        return true;
    }

    // Fallback: If no serverKey but service_account config exists, use FCM HTTP v1 API
    if ($firebaseConfig && isset($firebaseConfig['type']) && $firebaseConfig['type'] === 'service_account') {
        try {
            $privateKey = $firebaseConfig['private_key'];
            $clientEmail = $firebaseConfig['client_email'];
            $projectId = $firebaseConfig['project_id'];

            $header = json_encode(['alg' => 'RS256', 'typ' => 'JWT']);
            $now = time();
            $jwtPayload = json_encode([
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'exp' => $now + 3600,
                'iat' => $now
            ]);

            $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
            $base64UrlPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($jwtPayload));

            $signature = '';
            if (!openssl_sign($base64UrlHeader . "." . $base64UrlPayload, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
                error_log("FCM HTTP v1 Error: Failed to sign JWT with openssl");
                return false;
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

            $oauthResponse = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($oauthResponse === false || $httpCode !== 200) {
                error_log("FCM HTTP v1 OAuth Error: Code " . $httpCode . ", Response: " . $oauthResponse);
                return false;
            }

            $oauthData = json_decode($oauthResponse, true);
            $accessToken = $oauthData['access_token'] ?? null;

            if (empty($accessToken)) {
                error_log("FCM HTTP v1 OAuth Error: Access token is empty");
                return false;
            }

            // Post notification to HTTP v1 endpoint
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
                    ], array_map('strval', $data))
                ]
            ];

            $headers = [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json'
            ];

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response === false || $httpCode !== 200) {
                error_log("FCM HTTP v1 Sending Error: Code " . $httpCode . ", Response: " . $response);
                return false;
            }

            return true;
        } catch (Throwable $e) {
            error_log("FCM HTTP v1 Exception: " . $e->getMessage());
            return false;
        }
    }

    error_log("FCM Notification Error: Firebase Server Key or Service Account Config is not defined");
    return false;
}
