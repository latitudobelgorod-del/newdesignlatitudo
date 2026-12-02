<?php
declare(strict_types=1);
// Bitrix24 message-service provider handler. Bitrix24 calls this URL when a user
// sends an SMS from the native "СМС/WhatsApp" button or a robot. We forward the
// message to httpSMS and return 200 so Bitrix24 records the outgoing activity.
use Latitudo\DealSms\Service;
require __DIR__ . '/Service.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    $path = getenv('LATITUDO_SMS_CONFIG') ?: '/var/www/u0916578/data/.latitudo_sms.php';
    if (!is_file($path)) { http_response_code(500); echo 'NO_CONFIG'; exit; }
    $config = require $path;
    $db = new PDO('sqlite:' . $config['database'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $row = $db->query("SELECT value FROM settings WHERE key = 'provider_secret'")->fetch(PDO::FETCH_ASSOC);
    $secret = (string)($row['value'] ?? '');
    if ($secret === '' || !hash_equals($secret, (string)($_GET['key'] ?? ''))) { http_response_code(403); echo 'FORBIDDEN'; exit; }
    $to = trim((string)($_POST['message_to'] ?? $_POST['to'] ?? ''));
    $body = (string)($_POST['message_body'] ?? $_POST['body'] ?? '');
    $messageId = trim((string)($_POST['message_id'] ?? $_POST['id'] ?? ''));
    try { $to = Service::phone($to); } catch (Throwable $e) { http_response_code(422); echo 'BAD_PHONE'; exit; }
    $body = trim($body);
    if ($body === '' || mb_strlen($body, 'UTF-8') > 1000) { http_response_code(422); echo 'BAD_BODY'; exit; }
    $db->exec('CREATE TABLE IF NOT EXISTS provider_messages (
        message_id TEXT PRIMARY KEY, provider_id TEXT NOT NULL, phone TEXT NOT NULL, created INTEGER NOT NULL)');
    if ($messageId !== '') {
        $done = $db->prepare('SELECT 1 FROM provider_messages WHERE message_id = ?');
        $done->execute([$messageId]);
        if ($done->fetchColumn()) { http_response_code(200); echo 'OK'; exit; }
    }
    $base = rtrim((string)($config['api_url'] ?? 'https://api.httpsms.com'), '/');
    $ch = curl_init($base . '/v1/messages/send');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['from' => $config['from'], 'to' => $to, 'content' => $body, 'request_id' => $messageId !== '' ? $messageId : bin2hex(random_bytes(8))], JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['x-api-key: ' . $config['api_key'], 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) { http_response_code(502); echo 'PROVIDER_ERROR'; exit; }
    $data = json_decode((string)$raw, true);
    $providerId = (string)($data['data']['id'] ?? '');
    if ($messageId !== '' && $providerId !== '') {
        $db->prepare('INSERT OR REPLACE INTO provider_messages(message_id, provider_id, phone, created) VALUES(?,?,?,?)')
            ->execute([$messageId, $providerId, $to, time()]);
    }
    http_response_code(200);
    echo 'OK';
} catch (Throwable $e) {
    http_response_code(500);
    echo 'ERROR';
}
