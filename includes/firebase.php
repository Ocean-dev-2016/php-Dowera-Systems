<?php
/**
 * Dowera API v1 — Firebase Cloud Messaging Helper
 */

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Send Firebase Push Notification using Legacy FCM HTTP API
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
    if (defined('FCM_SERVER_KEY')) {
        $serverKey = FCM_SERVER_KEY;
    } else {
        $configFile = __DIR__ . '/../config/firebase.json';
        if (file_exists($configFile)) {
            $config = json_decode(file_get_contents($configFile), true);
            $serverKey = $config['server_key'] ?? '';
        }
    }

    if (empty($serverKey)) {
        error_log("FCM Notification Error: Firebase Server Key (FCM_SERVER_KEY) is not defined in config or config/firebase.json");
        return false;
    }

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
