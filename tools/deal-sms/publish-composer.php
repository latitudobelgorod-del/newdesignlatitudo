<?php
// One-time release; run from its private staging directory. No SMS or CRM calls.
if (PHP_SAPI !== 'cli') { exit; }
$base = '/var/www/u0916578/data';
$root = $base . '/www/latitudo.ru/local/apps/deal-sms';
$stage = $base . '/deal-sms-release-be3ef31d';
if (gethostname() !== 'vip125.hosting.reg.ru' || posix_getpwuid(posix_geteuid())['name'] !== 'u0916578'
    || realpath($root) !== $root || realpath(__DIR__) !== $stage) { throw new RuntimeException('Wrong target'); }
$expected = json_decode(file_get_contents($stage . '/release-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
function normalizedHash(string $path): string { return hash('sha256', str_replace("\r\n", "\n", file_get_contents($path))); }
foreach ($expected as $file => $hash) {
    if (normalizedHash($root . '/' . $file) !== $hash) { throw new RuntimeException('Live divergence: ' . $file); }
}
foreach (['composer.js', 'templates.php'] as $file) {
    if (file_exists($root . '/' . $file)) { throw new RuntimeException('Unexpected existing file'); }
}
$path = $base . '/.latitudo_sms.php';
$before = file_get_contents($path);
$config = require $path;
if ($config['portal'] !== 'latitudo.bitrix24.ru' || $config['from'] !== '+79155759990'
    || $config['test_numbers'] !== ['+79511446626']) { throw new RuntimeException('Unexpected configuration'); }
umask(0077);
$backup = $base . '/deal-sms/release-be3ef31d-' . date('Ymd-His');
if (!mkdir($backup, 0700) || file_put_contents($backup . '/config.php', $before) !== strlen($before)
    || hash_file('sha256', $backup . '/config.php') !== hash('sha256', $before)) { throw new RuntimeException('Backup failed'); }
function writeConfig(string $path, string $expected, string $next): void {
    if (file_get_contents($path) !== $expected) { throw new RuntimeException('Config changed'); }
    $temp = $path . '.release-new';
    if (file_put_contents($temp, $next, LOCK_EX) !== strlen($next)) { throw new RuntimeException('Write failed'); }
    chmod($temp, 0600);
    if (!rename($temp, $path)) { throw new RuntimeException('Rename failed'); }
}
$off = $config; $off['enabled'] = false;
$disabled = "<?php\nreturn " . var_export($off, true) . ";\n";
writeConfig($path, $before, $disabled);
echo "Target and old version verified; private config backed up; waiting for active requests.\n";
sleep(30);
$manifest = [];
// Dependencies first; entry page last. Leave sending disabled if publication fails.
foreach (['.htaccess','templates.php','composer.js','Service.php','api.php','config.example.php','app.css','app.js','index.php'] as $file) {
    if (isset($expected[$file]) && normalizedHash($root . '/' . $file) !== $expected[$file]) { throw new RuntimeException('Concurrent change'); }
    $source = $stage . '/local/apps/deal-sms/' . $file;
    $nextHash = hash_file('sha256', $source);
    $temp = $root . '/.' . $file . '.release-new';
    if (!copy($source, $temp) || hash_file('sha256', $temp) !== $nextHash) { throw new RuntimeException('Copy failed'); }
    chmod($temp, 0644);
    if (!rename($temp, $root . '/' . $file) || hash_file('sha256', $root . '/' . $file) !== $nextHash) { throw new RuntimeException('Verification failed'); }
    $manifest[$file] = $nextHash;
}
file_put_contents($backup . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
writeConfig($path, $disabled, $before);
echo "Published be3ef31d; exact configuration restored; database untouched; backup=$backup\n";
