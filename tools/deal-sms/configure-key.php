<?php
if (PHP_SAPI !== 'cli') { exit; }
$base = '/var/www/u0916578/data';
if (gethostname() !== 'vip125.hosting.reg.ru' || posix_getpwuid(posix_geteuid())['name'] !== 'u0916578') {
    throw new RuntimeException('Wrong server');
}
$path = $base . '/.latitudo_sms.php';
$keyPath = $base . '/deal-sms-deploy-b37e5e86/key-input.txt';
$key = trim(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($keyPath)));
if (strlen($key) < 16 || strlen($key) > 2048 || preg_match('/\s/', $key)) {
    throw new RuntimeException('Invalid key format; value hidden');
}
$before = file_get_contents($path);
$config = require $path;
if ($config['enabled'] || $config['app_code'] !== 'local.6b0d5ae12eeff6.41414561') {
    throw new RuntimeException('Unexpected configuration');
}
umask(0077);
$backup = $base . '/deal-sms/config-before-key-' . date('Ymd-His') . '.php';
if (file_put_contents($backup, $before, LOCK_EX) !== strlen($before) || hash_file('sha256', $backup) !== hash('sha256', $before)) {
    throw new RuntimeException('Backup verification failed');
}
$config['api_key'] = $key;
$config['allowed_users'] = [1];
$config['test_numbers'] = ['+79511446626'];
$config['enabled'] = true;
$next = "<?php\nreturn " . var_export($config, true) . ";\n";
$temp = $path . '.new-' . bin2hex(random_bytes(4));
if (file_put_contents($temp, $next, LOCK_EX) !== strlen($next)) { throw new RuntimeException('Write failed'); }
chmod($temp, 0600);
if (file_get_contents($path) !== $before || !rename($temp, $path)) { throw new RuntimeException('Concurrent change'); }
unlink($keyPath);
echo "CONFIGURED: user 1; test recipient only; key hidden; backup=$backup\n";
