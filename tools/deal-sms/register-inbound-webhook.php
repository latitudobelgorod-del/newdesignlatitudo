<?php
declare(strict_types=1);
// Registers the incoming-SMS webhook in httpSMS and stores the signing key.
// Run on the server: php register-inbound-webhook.php [/path/to/.latitudo_sms.php]
$path = $argv[1] ?? '/var/www/u0916578/data/.latitudo_sms.php';
if (!is_file($path)) { fwrite(STDERR, "NO_CONFIG\n"); exit(2); }
$config = require $path;
if (!is_array($config) || empty($config['api_key'])) { fwrite(STDERR, "BAD_CONFIG\n"); exit(2); }

$changed = false;
if (strlen((string)($config['inbound_signing_key'] ?? '')) < 16) {
    $config['inbound_signing_key'] = bin2hex(random_bytes(24));
    $changed = true;
}
if ($changed) {
    if (!copy($path, $path . '.bak')) { fwrite(STDERR, "NO_BACKUP\n"); exit(2); }
    if (file_put_contents($path, "<?php\n// Managed by the SMS app. Backup: .bak next to this file.\nreturn " . var_export($config, true) . ";\n") === false) {
        fwrite(STDERR, "NO_WRITE\n"); exit(2);
    }
}
$key = (string)$config['inbound_signing_key'];
$api = rtrim((string)($config['api_url'] ?? 'https://api.httpsms.com'), '/');
$url = rtrim((string)($config['public_url'] ?? 'https://latitudo.ru/local/apps/deal-sms'), '/') . '/inbound.php';

function request(string $url, string $method, array $headers, ?array $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode((string)$raw, true)];
}

$headers = ['x-api-key: ' . $config['api_key'], 'Content-Type: application/json', 'Accept: application/json'];
[$code, $data] = request($api . '/v1/webhooks', 'GET', $headers);
if ($code < 200 || $code >= 300) { fwrite(STDERR, "LIST_FAILED " . $code . "\n"); exit(3); }
foreach ((array)($data['data'] ?? []) as $webhook) {
    if ((string)($webhook['url'] ?? '') === $url) { echo 'EXISTS ' . (string)($webhook['id'] ?? '') . "\n"; exit(0); }
}
[$code, $data] = request($api . '/v1/webhooks', 'POST', $headers, [
    'url' => $url,
    'events' => ['message.phone.received'],
    'phone_numbers' => [$config['from']],
    'signing_key' => $key,
]);
if ($code < 200 || $code >= 300) {
    fwrite(STDERR, 'CREATE_FAILED ' . $code . ' ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n");
    exit(4);
}
echo 'CREATED ' . (string)($data['data']['id'] ?? '') . "\n";
