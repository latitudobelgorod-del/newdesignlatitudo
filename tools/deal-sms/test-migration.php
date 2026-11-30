<?php
declare(strict_types=1);
require __DIR__ . '/migrate-journal.php';
require dirname(__DIR__, 2) . '/local/apps/deal-sms/Service.php';
$file = tempnam(__DIR__, 'test-db-');
if (!$file) { throw new RuntimeException('Cannot create test database'); }
$backup = $file . '.backup';
try {
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE messages (id TEXT PRIMARY KEY, deal INTEGER NOT NULL, employee INTEGER NOT NULL,
        phone TEXT NOT NULL, content TEXT NOT NULL, fingerprint TEXT NOT NULL, created INTEGER NOT NULL,
        state TEXT NOT NULL, provider_id TEXT, comment_id INTEGER, timeline_ok INTEGER NOT NULL DEFAULT 0)');
    $fingerprint = hash('sha256', "1\n+79000000002\nТест");
    $stmt = $db->prepare('INSERT INTO messages VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute(['00000000-0000-4000-8000-000000000001', 1, 42, '+79000000002', 'Тест', $fingerprint, 1, 'uncertain', null, 100, 0]);
    $original = $db->query('SELECT * FROM messages')->fetchAll(PDO::FETCH_ASSOC);
    if (!migrateSmsJournal($file, $backup)) throw new RuntimeException('Migration did not run');
    if (migrateSmsJournal($file, $backup)) throw new RuntimeException('Migration ran twice');
    $copy = new PDO('sqlite:' . $backup);
    if ($copy->query('SELECT * FROM messages')->fetchAll(PDO::FETCH_ASSOC) !== $original) throw new RuntimeException('Backup changed');
    $row = $db->query('SELECT * FROM messages')->fetch(PDO::FETCH_ASSOC);
    if ($row['entity_type'] !== 'deal') throw new RuntimeException('Wrong entity');
    unset($row['entity_type']);
    if ($row !== $original[0]) throw new RuntimeException('Data changed');
    $config = ['enabled'=>true, 'portal'=>'latitudo.bitrix24.ru', 'app_code'=>'test', 'api_key'=>'fake',
        'from'=>'+79000000001', 'database'=>$file, 'allowed_users'=>[42], 'test_numbers'=>[], 'hourly_limit'=>30];
    $transport = static function($url) {
        if (str_contains($url, 'app.info')) return ['result'=>['CODE'=>'test']];
        if (str_contains($url, 'profile')) return ['result'=>['ID'=>42]];
        if (str_contains($url, 'crm.deal.get')) return ['result'=>['TITLE'=>'Сделка']];
        throw new RuntimeException('Unexpected network operation');
    };
    $service = new Latitudo\DealSms\Service($config, 'fake-test-token', $transport);
    if (count($service->history(1)) !== 1) throw new RuntimeException('Historical row invisible');
    $result = $service->send(1, '00000000-0000-4000-8000-000000000001', '+79000000002', 'Тест');
    if ($result['state'] !== 'uncertain') throw new RuntimeException('Legacy retry protection lost');
    echo "PASS: legacy backup, data preservation, entity default, idempotent migration, history and retry protection.\n";
} finally {
    unset($service, $db, $copy, $stmt);
    foreach ([$file, $backup] as $path) { if (is_file($path)) unlink($path); }
}
