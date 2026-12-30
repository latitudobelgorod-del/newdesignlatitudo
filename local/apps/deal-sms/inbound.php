<?php
declare(strict_types=1);
// httpSMS webhook: message.phone.received. The request is authenticated by the
// HS256 JWT in the Authorization header (signing key from the app config).
use Latitudo\DealSms\Inbound;

require __DIR__ . '/Service.php';
require __DIR__ . '/InboundHandler.php';
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$config = null;
try {
    $path = getenv('LATITUDO_SMS_CONFIG') ?: '/var/www/u0916578/data/.latitudo_sms.php';
    if (!is_file($path)) { http_response_code(503); echo '{"ok":false}'; exit; }
    $config = require $path;
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string)$name, 'Authorization') === 0) { $auth = (string)$value; break; }
        }
    }
    $result = (new Inbound($config))->handle((string)file_get_contents('php://input', false, null, 0, 65537), $auth);
    http_response_code($result['ok'] ? 200 : ($result['reason'] === 'signature' ? 401 : 400));
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo '{"ok":false}';
    // Diagnose without leaking the webhook or the signing key.
    $file = is_array($config) && !empty($config['database'])
        ? dirname((string)$config['database']) . '/inbound.log'
        : '/var/www/u0916578/data/deal-sms/inbound.log';
    $message = (string)preg_replace('~https?://\S+~', '[url]', $e->getMessage());
    @file_put_contents($file, date('c') . ' error ' . get_class($e) . ': ' . mb_substr($message, 0, 300) . "\n", FILE_APPEND);
}
