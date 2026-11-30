<?php
if (PHP_SAPI !== 'cli') { exit; }
$base = '/var/www/u0916578/data';
$root = $base . '/www/latitudo.ru/local/apps/deal-sms';
$stage = $base . '/deal-sms-update-b9ca0b05';
if (gethostname() !== 'vip125.hosting.reg.ru' || posix_getpwuid(posix_geteuid())['name'] !== 'u0916578'
    || realpath($root) !== $root) { throw new RuntimeException('Wrong target'); }
$expected = [
    'Service.php' => '09f3ecb2145866bef75309a9fd53c3b5435f177e4d671ad7b797a368347fbd49',
    'api.php' => '5b74e1d93915c3f5073de19c9d7dc0a68e18a73c4ace5224e811724fe4ef685c',
    'app.js' => '8303b8caf2d8b5ce70cd438a8947c684fb2401f28845115988ebb6efb50fd278',
    'index.php' => 'd620adbbeb195598307692f73669e3c892f09c6e01f722600210ceb4fe7f4598',
];
foreach ($expected as $file => $hash) {
    if (hash_file('sha256', $root . '/' . $file) !== $hash) { throw new RuntimeException('Live code changed: ' . $file); }
}
$configPath = $base . '/.latitudo_sms.php';
$before = file_get_contents($configPath);
$config = require $configPath;
if ($config['app_code'] !== 'local.6b0d5ae12eeff6.41414561' || $config['allowed_users'] !== [1]
    || $config['test_numbers'] !== ['+79511446626']) { throw new RuntimeException('Unexpected configuration'); }
umask(0077);
$backupDir = $base . '/deal-sms/update-b9ca0b05-' . date('Ymd-His');
if (!mkdir($backupDir, 0700)) { throw new RuntimeException('Cannot create backup directory'); }
if (file_put_contents($backupDir . '/config.php', $before, LOCK_EX) !== strlen($before)
    || hash_file('sha256', $backupDir . '/config.php') !== hash('sha256', $before)) { throw new RuntimeException('Config backup failed'); }
$disabled = $config;
$disabled['enabled'] = false;
$disabledText = "<?php\nreturn " . var_export($disabled, true) . ";\n";
function replaceConfig(string $path, string $old, string $new): void {
    if (file_get_contents($path) !== $old) { throw new RuntimeException('Concurrent config change'); }
    $temp = $path . '.new-' . bin2hex(random_bytes(4));
    if (file_put_contents($temp, $new, LOCK_EX) !== strlen($new)) { throw new RuntimeException('Config write failed'); }
    chmod($temp, 0600);
    if (!rename($temp, $path)) { throw new RuntimeException('Config rename failed'); }
}
replaceConfig($configPath, $before, $disabledText);
echo "Sending temporarily disabled; config backup verified.\n";
sleep(30);
require $stage . '/tools/deal-sms/migrate-journal.php';
if (is_file($config['database'])) {
    $db = new PDO('sqlite:' . $config['database']);
    if ((int)$db->query("SELECT COUNT(*) FROM messages WHERE state IN ('sending','preparing')")->fetchColumn()) {
        throw new RuntimeException('Active/uncertain operation; left disabled for review');
    }
    unset($db);
    migrateSmsJournal($config['database'], $backupDir . '/messages.sqlite');
    echo "Existing journal backed up and migrated.\n";
} else { echo "No existing journal; new schema will be created on first use.\n"; }
$manifest = [];
foreach ($expected as $file => $hash) {
    if (hash_file('sha256', $root . '/' . $file) !== $hash) { throw new RuntimeException('Live code changed before publish'); }
    $source = $stage . '/local/apps/deal-sms/' . $file;
    $nextHash = hash_file('sha256', $source);
    $temp = $root . '/' . $file . '.new-' . bin2hex(random_bytes(4));
    if (!copy($source, $temp) || hash_file('sha256', $temp) !== $nextHash) { throw new RuntimeException('Copy failed'); }
    chmod($temp, 0644);
    if (!rename($temp, $root . '/' . $file) || hash_file('sha256', $root . '/' . $file) !== $nextHash) { throw new RuntimeException('Publish verification failed'); }
    $manifest[$file] = ['old' => $hash, 'new' => $nextHash];
}
file_put_contents($backupDir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
replaceConfig($configPath, $disabledText, $before);
echo "UPDATED; original config restored; user/test limits unchanged; backup=$backupDir\n";
