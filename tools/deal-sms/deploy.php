<?php
// One-time deployment of the reviewed b37e5e86 package. CLI only.
if (PHP_SAPI !== 'cli') { exit; }
$base = '/var/www/u0916578/data';
$root = $base . '/www/latitudo.ru';
$stage = $base . '/deal-sms-deploy-b37e5e86';
if (gethostname() !== 'vip125.hosting.reg.ru' || posix_getpwuid(posix_geteuid())['name'] !== 'u0916578'
    || realpath($root) !== $root || !is_dir($root . '/bitrix')) { throw new RuntimeException('Wrong server'); }
if (hash_file('sha256', $stage . '/deploy.tar') !== 'f4c83a1866bf0b9ffef93a468ed44f69057528218d38cc0afa9461d5067a2af8') {
    throw new RuntimeException('Package checksum mismatch');
}
$target = $root . '/local/apps/deal-sms';
$configPath = $base . '/.latitudo_sms.php';
if (file_exists($target) || file_exists($configPath) || file_exists($base . '/deal-sms')) {
    throw new RuntimeException('Target changed: will not overwrite');
}
umask(0077);
if (!mkdir($base . '/deal-sms', 0700)) { throw new RuntimeException('Private directory failed'); }
$config = require $stage . '/local/apps/deal-sms/config.example.php';
$config['from'] = '+79155759990';
$handle = fopen($configPath, 'x');
if (!$handle) { throw new RuntimeException('Config already exists'); }
$text = "<?php\nreturn " . var_export($config, true) . ";\n";
if (fwrite($handle, $text) !== strlen($text)) { throw new RuntimeException('Config write failed'); }
fclose($handle);
chmod($configPath, 0600);
$source = $stage . '/local/apps/deal-sms';
foreach (glob($source . '/*') as $file) { chmod($file, 0644); }
chmod($source . '/.htaccess', 0644);
chmod($source, 0755);
if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755)) { throw new RuntimeException('Apps directory failed'); }
chmod(dirname($target), 0755);
if (!rename($source, $target)) { throw new RuntimeException('Publish failed'); }
echo "DEPLOYED; enabled=false; config outside www; existing site code unchanged\n";
