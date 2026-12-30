<?php
// Explicitly authorized one-off SMS. Durable guard prevents a second send.
if (PHP_SAPI !== 'cli') { exit; }
$base = '/var/www/u0916578/data';
if (gethostname() !== 'vip125.hosting.reg.ru' || posix_getpwuid(posix_geteuid())['name'] !== 'u0916578') { throw new RuntimeException('Wrong server'); }
require $base . '/www/latitudo.ru/local/apps/deal-sms/Service.php';
$config = require $base . '/.latitudo_sms.php';
$to = '+79511446626';
if ($config['test_numbers'] !== [$to] || !$config['enabled']) { throw new RuntimeException('Unexpected test configuration'); }
$journal = $base . '/deal-sms/setup-test-20261130.json';
umask(0077);
if (($argv[1] ?? '') === 'status') {
    $state = json_decode(file_get_contents($journal), true, 16, JSON_THROW_ON_ERROR);
    if (empty($state['provider_id'])) { echo "RESULT_UNCERTAIN; do not resend\n"; exit; }
    $result = Latitudo\DealSms\Service::http('https://api.httpsms.com/v1/messages/' . rawurlencode($state['provider_id']), 'GET', [], ['x-api-key: ' . $config['api_key']]);
    echo json_encode(['status' => $result['data']['status'] ?? 'unknown', 'sent_at' => $result['data']['sent_at'] ?? null, 'delivered_at' => $result['data']['delivered_at'] ?? null], JSON_UNESCAPED_UNICODE) . "\n";
    exit;
}
$handle = @fopen($journal, 'x');
if (!$handle) { throw new RuntimeException('Test already attempted; use status, never repeat send'); }
$state = ['request_id' => 'latitudo-setup-20261130-1', 'state' => 'sending', 'to' => $to];
$initial = json_encode($state, JSON_THROW_ON_ERROR);
if (fwrite($handle, $initial) !== strlen($initial) || !fflush($handle)) { throw new RuntimeException('Journal failed'); }
fclose($handle);
try {
    $result = Latitudo\DealSms\Service::http('https://api.httpsms.com/v1/messages/send', 'POST', [
        'from' => $config['from'], 'to' => $to, 'content' => 'Латитудо: тест SMS. Проверка подключения.', 'request_id' => $state['request_id']
    ], ['x-api-key: ' . $config['api_key']]);
    $state['provider_id'] = $result['data']['id'] ?? null;
    $state['state'] = $result['data']['status'] ?? 'unknown';
    file_put_contents($journal, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    echo json_encode(['status' => $state['state'], 'provider_id' => $state['provider_id']]) . "\n";
} catch (Throwable $e) {
    echo "RESULT_UNCERTAIN; do not resend; check httpSMS\n";
    exit(1);
}
