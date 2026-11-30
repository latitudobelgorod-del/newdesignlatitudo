<?php
if (PHP_SAPI !== 'cli') { exit; }
$path = '/var/www/u0916578/data/.latitudo_sms.php';
if (gethostname() !== 'vip125.hosting.reg.ru' || posix_getpwuid(posix_geteuid())['name'] !== 'u0916578') {
    throw new RuntimeException('Wrong target');
}
$before = file_get_contents($path);
$config = require $path;
$code = 'local.6b0d5ae12eeff6.41414561';
if ($config['enabled'] || !in_array($config['app_code'], ['', $code], true)) {
    throw new RuntimeException('Configuration changed; review required');
}
if ($config['app_code'] === $code) { echo "APP_CODE_ALREADY_SET; sending disabled\n"; exit; }
umask(0077);
$backup = '/var/www/u0916578/data/deal-sms/config-before-app-' . date('Ymd-His') . '.php';
if (file_put_contents($backup, $before, LOCK_EX) !== strlen($before) || hash_file('sha256', $backup) !== hash('sha256', $before)) {
    throw new RuntimeException('Backup verification failed');
}
$config['app_code'] = $code;
$next = "<?php\nreturn " . var_export($config, true) . ";\n";
$temp = $path . '.new-' . bin2hex(random_bytes(4));
if (file_put_contents($temp, $next, LOCK_EX) !== strlen($next)) { throw new RuntimeException('Write failed'); }
chmod($temp, 0600);
if (file_get_contents($path) !== $before || !rename($temp, $path)) { throw new RuntimeException('Concurrent change'); }
echo "APP_CODE_SET; sending disabled; backup=$backup\n";
