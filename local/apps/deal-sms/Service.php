<?php
declare(strict_types=1);

namespace Latitudo\DealSms;

use PDO;
use RuntimeException;
use Throwable;

final class Service
{
    private PDO $db;
    private $transport;
    private array $config;
    private string $token;
    private string $timelineUrl = '';
    private string $apiUrl;
    private string $userName = '';
    private array $names = [];
    private int $user;
    private string $entityType;

    public function __construct(array $config, string $token, ?callable $transport = null, string $entityType = 'deal')
    {
        if (!in_array($entityType, ['deal', 'contact', 'company', 'lead'], true)) {
            throw new RuntimeException('Неподдерживаемый тип карточки CRM.');
        }
        $this->entityType = $entityType;
        $this->config = $config;
        $this->token = $token;
        $this->transport = $transport ?? [self::class, 'http'];
        $this->apiUrl = rtrim((string)($config['api_url'] ?? 'https://api.httpsms.com'), '/');
        $api = parse_url($this->apiUrl);
        if (!is_array($api) || ($api['scheme'] ?? '') !== 'https' || empty($api['host'])) {
            throw new RuntimeException('Некорректный адрес API сервиса SMS.');
        }
        if (!$config['enabled'] || $config['portal'] !== 'latitudo.bitrix24.ru' || !$config['app_code'] || !$config['api_key']) {
            throw new RuntimeException('Приложение ещё не настроено или отключено.');
        }
        if (strlen($token) < 10 || strlen($token) > 2048) {
            throw new RuntimeException('Откройте приложение из Битрикс24.');
        }
        // Entries in the timeline are written by an administrator's incoming
        // webhook: REST sets the author from the token, so a manager's token
        // would make the record editable by that manager.
        $hook = trim((string)($config['comment_webhook'] ?? ''));
        if ($hook !== '') {
            $parts = parse_url($hook);
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || ($parts['host'] ?? '') !== $config['portal'] || !str_contains((string)($parts['path'] ?? ''), '/rest/')) {
                throw new RuntimeException('Некорректный вебхук администратора для записи в ленту.');
            }
            $this->timelineUrl = rtrim($hook, '/') . '/';
        }
        $app = $this->crm('app.info');
        if (!hash_equals($config['app_code'], (string)($app['CODE'] ?? ''))) {
            throw new RuntimeException('Авторизация другого приложения.');
        }
        $profile = $this->crm('profile');
        $this->user = (int)($profile['ID'] ?? 0);
        $this->userName = trim(($profile['NAME'] ?? '') . ' ' . ($profile['LAST_NAME'] ?? ''));
        $configMode = $config['access_mode'] ?? 'allowlist';
        if (!in_array($configMode, ['allowlist', 'all_employees'], true)) {
            throw new RuntimeException('Некорректная настройка доступа SMS.');
        }
        self::phone($config['from']);
        if (empty($config['database']) || !is_dir(dirname($config['database']))) {
            throw new RuntimeException('Не настроен каталог журнала SMS.');
        }
        $this->db = new PDO('sqlite:' . $config['database'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('PRAGMA synchronous = FULL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS messages (
            id TEXT PRIMARY KEY, deal INTEGER NOT NULL, employee INTEGER NOT NULL,
            phone TEXT NOT NULL, content TEXT NOT NULL, fingerprint TEXT NOT NULL,
            created INTEGER NOT NULL, state TEXT NOT NULL, provider_id TEXT,
            comment_id INTEGER, timeline_ok INTEGER NOT NULL DEFAULT 0,
            entity_type TEXT NOT NULL DEFAULT \'deal\')');
        $this->db->exec('CREATE INDEX IF NOT EXISTS messages_deal ON messages(deal, created)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS messages_fingerprint ON messages(fingerprint, created)');
        // Migration is explicit: never silently alter an existing production journal.
        $columns = $this->query('PRAGMA table_info(messages)');
        if (!in_array('entity_type', array_column($columns, 'name'), true)) {
            throw new RuntimeException('Требуется обновление журнала SMS администратором.');
        }
        $this->db->exec('CREATE INDEX IF NOT EXISTS messages_entity ON messages(entity_type, deal, created)');
        // A deal SMS is also written to the linked contact/company timeline.
        // These copies have their own comment ids and are updated with the main entry.
        $this->db->exec('CREATE TABLE IF NOT EXISTS timeline_links (
            message_id TEXT NOT NULL, entity_type TEXT NOT NULL, entity_id INTEGER NOT NULL,
            comment_id INTEGER NOT NULL, PRIMARY KEY(message_id, entity_type, entity_id))');
        // Editable templates live in the journal database (additive table; messages untouched).
        $this->db->exec('CREATE TABLE IF NOT EXISTS templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, text TEXT NOT NULL,
            created INTEGER NOT NULL, updated INTEGER NOT NULL, author INTEGER NOT NULL)');
        // Access and administrator flags live in the database; the app settings are the source of truth.
        $this->db->exec('CREATE TABLE IF NOT EXISTS access_users (
            employee INTEGER PRIMARY KEY, allowed INTEGER NOT NULL,
            admin INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $accessColumns = array_column($this->query('PRAGMA table_info(access_users)'), 'name');
        if (!in_array('admin', $accessColumns, true)) {
            $this->db->exec('ALTER TABLE access_users ADD COLUMN admin INTEGER NOT NULL DEFAULT 0');
            foreach (array_values(array_unique(array_map('intval', (array)($this->config['allowed_users'] ?? [])))) as $bootstrapAdmin) {
                $this->query('UPDATE access_users SET admin = 1 WHERE employee = ?', [$bootstrapAdmin]);
            }
        }
        $this->seedAccess();
        if (!$this->user || !$this->accessAllowed()) {
            throw new RuntimeException('Вам не предоставлен доступ к отправке SMS.' . ($this->user ? ' Ваш ID в Битрикс24: ' . $this->user . '. Попросите администратора выдать доступ в «Доступ сотрудников».' : ''));
        }
    }

    private function accessMode(): string
    {
        $row = $this->query('SELECT value FROM settings WHERE key = ?', ['access_mode'])[0] ?? null;
        $mode = $row ? $row['value'] : ($this->config['access_mode'] ?? 'allowlist');
        return in_array($mode, ['allowlist', 'all_employees'], true) ? $mode : 'allowlist';
    }

    private function seedAccess(): void
    {
        if ($this->query('SELECT 1 FROM settings WHERE key = ?', ['access_seeded'])) { return; }
        $now = time();
        foreach (array_values(array_unique(array_map('intval', (array)($this->config['allowed_users'] ?? [])))) as $id) {
            $this->query('INSERT OR REPLACE INTO access_users(employee, allowed, admin, updated) VALUES(?, 1, 1, ?)', [$id, $now]);
        }
        $this->query('INSERT OR REPLACE INTO settings(key, value) VALUES(?, ?)', ['access_seeded', '1']);
    }

    private function accessAllowed(): bool
    {
        if (!$this->user) { return false; }
        $mode = $this->accessMode();
        $override = $this->query('SELECT allowed, admin FROM access_users WHERE employee = ?', [$this->user])[0] ?? null;
        $isAdmin = $override !== null && (int)$override['admin'] === 1;
        if ($mode === 'allowlist') {
            return $isAdmin || ($override !== null && (int)$override['allowed'] === 1);
        }
        if ($override !== null && (int)$override['allowed'] === 0 && !$isAdmin) { return false; }
        try {
            $employees = $this->crm('user.get', ['filter' => ['ID' => $this->user], 'select' => ['ID', 'ACTIVE', 'USER_TYPE']]);
        } catch (RuntimeException $e) {
            throw new RuntimeException('Не удалось проверить сотрудника. Администратору нужно проверить право приложения «Пользователи (user)».');
        }
        $employee = $employees[0] ?? [];
        return (int)($employee['ID'] ?? 0) === $this->user
            && in_array($employee['ACTIVE'] ?? false, [true, 'Y', 'true', 1, '1'], true)
            && ($employee['USER_TYPE'] ?? '') === 'employee';
    }

    public function employeesList(): array
    {
        $this->assertAccessAdmin();
        $mode = $this->accessMode();
        $overrides = [];
        foreach ($this->query('SELECT employee, allowed, admin FROM access_users') as $row) {
            $overrides[(int)$row['employee']] = ['allowed' => (int)$row['allowed'] === 1, 'admin' => (int)$row['admin'] === 1];
        }
        try {
            $employees = $this->crm('user.get', ['filter' => ['ACTIVE' => 'Y', 'USER_TYPE' => 'employee'], 'select' => ['ID', 'NAME', 'LAST_NAME', 'ACTIVE', 'USER_TYPE'], 'sort' => 'LAST_NAME']);
        } catch (RuntimeException $e) {
            throw new RuntimeException('Не удалось получить список сотрудников. Проверьте право приложения «Пользователи (user)».');
        }
        $list = [];
        foreach ($employees as $employee) {
            $id = (int)($employee['ID'] ?? 0);
            if ($id < 1) { continue; }
            $name = trim(($employee['NAME'] ?? '') . ' ' . ($employee['LAST_NAME'] ?? '')) ?: ('Сотрудник #' . $id);
            $entry = $overrides[$id] ?? null;
            $allowed = $entry !== null ? $entry['allowed'] : ($mode === 'all_employees');
            $admin = $entry !== null ? $entry['admin'] : false;
            $list[] = ['id' => $id, 'name' => $name, 'allowed' => $allowed, 'admin' => $admin];
        }
        return ['mode' => $mode, 'employees' => $list];
    }

    public function setAccess(int $employee, bool $allowed): array
    {
        $this->assertAccessAdmin();
        if ($employee < 1) { throw new RuntimeException('Некорректный сотрудник.'); }
        if ($employee === $this->user && !$allowed) {
            throw new RuntimeException('Нельзя снять доступ у самого себя.');
        }
        if ($this->query('SELECT employee FROM access_users WHERE employee = ?', [$employee])) {
            $this->query('UPDATE access_users SET allowed = ?, updated = ? WHERE employee = ?', [$allowed ? 1 : 0, time(), $employee]);
        } else {
            $this->query('INSERT INTO access_users(employee, allowed, admin, updated) VALUES(?, ?, 0, ?)', [$employee, $allowed ? 1 : 0, time()]);
        }
        return ['employee' => $employee, 'allowed' => $allowed];
    }

    public function setAdmin(int $employee, bool $admin): array
    {
        $this->assertAccessAdmin();
        if ($employee < 1) { throw new RuntimeException('Некорректный сотрудник.'); }
        if (!$admin) {
            $row = $this->query('SELECT admin FROM access_users WHERE employee = ?', [$employee])[0] ?? null;
            if ($row !== null && (int)$row['admin'] === 1) {
                $count = $this->query('SELECT COUNT(*) AS n FROM access_users WHERE admin = 1');
                if ((int)($count[0]['n'] ?? 0) <= 1) {
                    throw new RuntimeException('Нельзя убрать последнего администратора.');
                }
            }
        }
        if ($this->query('SELECT employee FROM access_users WHERE employee = ?', [$employee])) {
            $this->query('UPDATE access_users SET admin = ?, updated = ? WHERE employee = ?', [$admin ? 1 : 0, time(), $employee]);
            if ($admin) { $this->query('UPDATE access_users SET allowed = 1 WHERE employee = ?', [$employee]); }
        } else {
            $this->query('INSERT INTO access_users(employee, allowed, admin, updated) VALUES(?, 1, ?, ?)', [$employee, $admin ? 1 : 0, time()]);
        }
        return ['employee' => $employee, 'admin' => $admin];
    }

    public function setAccessMode(string $mode): string
    {
        $this->assertAccessAdmin();
        if (!in_array($mode, ['allowlist', 'all_employees'], true)) {
            throw new RuntimeException('Некорректный режим доступа.');
        }
        $this->query('INSERT OR REPLACE INTO settings(key, value) VALUES(?, ?)', ['access_mode', $mode]);
        return $mode;
    }

    private function isAccessAdmin(): bool
    {
        if (!$this->user) { return false; }
        $row = $this->query('SELECT admin FROM access_users WHERE employee = ?', [$this->user])[0] ?? null;
        return $row !== null && (int)$row['admin'] === 1;
    }

    private function assertAccessAdmin(): void
    {
        if (!$this->isAccessAdmin()) {
            throw new RuntimeException('Настройки доступа доступны только администратору.');
        }
    }

    public static function phone(string $raw): string
    {
        $raw = trim($raw);
        if (!preg_match('/^\+?[0-9 ()\-.]+$/D', $raw)) {
            throw new RuntimeException('Некорректный номер телефона.');
        }
        $digits = preg_replace('/\D/', '', $raw);
        if (strlen($digits) === 11 && $digits[0] === '8' && $raw[0] !== '+') {
            $digits = '7' . substr($digits, 1);
        } elseif ($raw[0] !== '+' && !(strlen($digits) === 11 && $digits[0] === '7')) {
            throw new RuntimeException('Укажите номер с кодом страны в карточке CRM.');
        }
        if (!preg_match('/^[1-9][0-9]{7,14}$/D', $digits)) {
            throw new RuntimeException('Некорректная длина номера.');
        }
        return '+' . $digits;
    }

    /** SMS parts by the GSM-7 rules the composer shows; the app allows at most 5. */
    public static function parts(string $text): int
    {
        $basic = '@£$¥èéùìòÇ' . "\n" . 'Øø' . "\r" . 'ÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡'
            . 'ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
        $extended = "\f^{}\\[~]|€";
        $chars = mb_str_split($text, 1, 'UTF-8');
        $gsm = true;
        foreach ($chars as $char) {
            if (!str_contains($basic, $char) && !str_contains($extended, $char)) { $gsm = false; break; }
        }
        $weight = static fn(string $char): int => $gsm
            ? (str_contains($extended, $char) ? 2 : 1)
            : mb_strlen($char, 'UTF-8');
        $units = array_sum(array_map($weight, $chars));
        if ($units === 0) { return 0; }
        if ($units <= ($gsm ? 160 : 70)) { return 1; }
        $parts = 1;
        $used = 0;
        foreach ($chars as $char) {
            $w = $weight($char);
            if ($used + $w > ($gsm ? 153 : 67)) { $parts++; $used = 0; }
            $used += $w;
        }
        return $parts;
    }

    public static function http(string $url, string $method, array $data, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers)]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        // Never include remote response bodies, URLs with auth, or tokens in errors.
        if ($raw === false || $code < 200 || $code >= 300) {
            // Only the error code from a JSON body: never bodies, URLs or tokens.
            $detail = '';
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && isset($decoded['error']) && is_scalar($decoded['error'])) {
                $detail = ': ' . substr((string)$decoded['error'], 0, 80);
                if (isset($decoded['error_description']) && is_scalar($decoded['error_description'])) {
                    $detail .= ' ' . substr((string)$decoded['error_description'], 0, 120);
                }
            }
            throw new RuntimeException('Сервис не подтвердил операцию (HTTP ' . $code . $detail . '). Проверьте статус перед повтором.');
        }
        $result = json_decode($raw, true);
        if (!is_array($result)) {
            throw new RuntimeException('Сервис вернул некорректный ответ.');
        }
        return $result;
    }

    private function crm(string $method, array $params = [])
    {
        $result = ($this->transport)('https://' . $this->config['portal'] . '/rest/' . $method . '.json',
            'POST', array_merge($params, ['auth' => $this->token]), []);
        if (isset($result['error']) || !array_key_exists('result', $result)) {
            throw new RuntimeException('Битрикс24 отклонил операцию: проверьте права и повторно откройте вкладку.');
        }
        return $result['result'];
    }

    private function timeline(string $method, array $params = [])
    {
        if ($this->timelineUrl === '') { return $this->crm($method, $params); }
        $result = ($this->transport)($this->timelineUrl . $method . '.json', 'POST', $params, []);
        if (isset($result['error']) || !array_key_exists('result', $result)) {
            throw new RuntimeException('Битрикс24 не подтвердил запись в ленту: проверьте вебхук администратора.');
        }
        return $result['result'];
    }

    private function entity(int $deal): array
    {
        if ($deal < 1) {
            throw new RuntimeException('Откройте вкладку SMS внутри карточки CRM.');
        }
        return $this->crm('crm.' . $this->entityType . '.get', ['id' => $deal]);
    }

    public function recipients(int $deal): array
    {
        $entity = $this->entity($deal);
        $title = $this->entityType === 'contact'
            ? trim(($entity['NAME'] ?? '') . ' ' . ($entity['SECOND_NAME'] ?? '') . ' ' . ($entity['LAST_NAME'] ?? ''))
            : (string)($entity['TITLE'] ?? '');
        $title = trim($title) ?: 'Карточка #' . $deal;
        $contacts = $this->entityType === 'deal' ? $this->crm('crm.deal.contact.items.get', ['id' => $deal]) : [];
        $people = [];
        if ($this->entityType !== 'deal') { $people[] = ['label' => $title, 'data' => $entity]; }
        foreach ($contacts as $link) {
            $contact = $this->crm('crm.contact.get', ['id' => (int)$link['CONTACT_ID']]);
            $people[] = ['label' => trim(($contact['NAME'] ?? '') . ' ' . ($contact['LAST_NAME'] ?? '')) ?: 'Контакт #' . $link['CONTACT_ID'], 'data' => $contact];
        }
        if ($this->entityType === 'deal' && !empty($entity['COMPANY_ID'])) {
            $company = $this->crm('crm.company.get', ['id' => (int)$entity['COMPANY_ID']]);
            $people[] = ['label' => $company['TITLE'] ?? 'Компания', 'data' => $company];
        }
        $numbers = [];
        $types = ['WORK' => 'рабочий', 'MOBILE' => 'мобильный', 'HOME' => 'домашний', 'OTHER' => 'другой', 'FAX' => 'факс'];
        foreach ($people as $person) {
            foreach ($person['data']['PHONE'] ?? [] as $field) {
                try { $phone = self::phone((string)$field['VALUE']); } catch (RuntimeException $e) { continue; }
                $label = $person['label'] . ' · ' . ($types[$field['VALUE_TYPE'] ?? ''] ?? 'телефон');
                if (!isset($numbers[$phone])) { $numbers[$phone] = ['phone' => $phone, 'labels' => []]; }
                $numbers[$phone]['labels'][] = $label;
            }
        }
        return ['title' => $title, 'entity_type' => $this->entityType, 'from' => $this->config['from'], 'recipients' => array_values($numbers),
            'test_mode' => !empty($this->config['test_numbers']), 'templates' => $this->templates(),
            'can_manage_access' => $this->isAccessAdmin()];
    }

    private function templates(): array
    {
        $this->seedTemplates();
        $templates = [];
        foreach ($this->query('SELECT id, title, text FROM templates ORDER BY updated DESC, id DESC') as $row) {
            if (!is_string($row['title']) || !is_string($row['text'])) { continue; }
            $title = trim($row['title']); $text = trim($row['text']);
            if ($title === '' || $text === '' || mb_strlen($text, 'UTF-8') > 1000) { continue; }
            $templates[] = ['id' => (int)$row['id'], 'title' => $title, 'text' => $text];
        }
        return $templates;
    }

    private function seedTemplates(): void
    {
        $count = $this->query('SELECT COUNT(*) AS n FROM templates');
        if ((int)($count[0]['n'] ?? 0) > 0) { return; }
        $defaults = $this->config['templates'] ?? (require __DIR__ . '/templates.php');
        $now = time();
        foreach (is_array($defaults) ? $defaults : [] as $item) {
            if (!is_array($item) || !is_string($item['title'] ?? null) || !is_string($item['text'] ?? null)) { continue; }
            $title = trim($item['title']); $text = trim($item['text']);
            if ($title === '' || $text === '' || mb_strlen($text, 'UTF-8') > 1000) { continue; }
            $this->query('INSERT INTO templates(title, text, created, updated, author) VALUES(?,?,?,?,?)', [$title, $text, $now, $now, 0]);
        }
    }

    public function templatesList(): array
    {
        return $this->templates();
    }

    public function saveTemplate(int $id, string $title, string $text): array
    {
        $this->assertTemplateEditor();
        $title = trim($title);
        $text = trim($text);
        if ($title === '' || mb_strlen($title, 'UTF-8') > 200) {
            throw new RuntimeException('Название шаблона — от 1 до 200 символов.');
        }
        if ($text === '' || mb_strlen($text, 'UTF-8') > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) {
            throw new RuntimeException('Текст шаблона — от 1 до 1000 символов.');
        }
        $now = time();
        if ($id > 0) {
            if (!$this->query('SELECT id FROM templates WHERE id = ?', [$id])) {
                throw new RuntimeException('Шаблон не найден.');
            }
            $this->query('UPDATE templates SET title = ?, text = ?, updated = ?, author = ? WHERE id = ?', [$title, $text, $now, $this->user, $id]);
        } else {
            $this->query('INSERT INTO templates(title, text, created, updated, author) VALUES(?,?,?,?,?)', [$title, $text, $now, $now, $this->user]);
            $id = (int)$this->db->lastInsertId();
        }
        return ['id' => $id, 'title' => $title, 'text' => $text];
    }

    public function deleteTemplate(int $id): void
    {
        $this->assertTemplateEditor();
        if ($id < 1) { throw new RuntimeException('Некорректный шаблон.'); }
        $this->query('DELETE FROM templates WHERE id = ?', [$id]);
    }

    private function assertTemplateEditor(): void
    {
        if (!in_array($this->user, $this->config['allowed_users'] ?? [], true)) {
            throw new RuntimeException('Редактировать шаблоны может только администратор приложения.');
        }
    }

    private function query(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function update(string $id, array $fields): void
    {
        $sets = array_map(static fn($key) => $key . ' = ?', array_keys($fields));
        $this->query('UPDATE messages SET ' . implode(', ', $sets) . ' WHERE id = ?', array_merge(array_values($fields), [$id]));
    }

    public static function stateLabel(string $state): string
    {
        return ['preparing' => 'Подготовка: SMS ещё не отправлено', 'sending' => 'Результат уточняется — не отправляйте повторно',
            'uncertain' => 'Результат неизвестен — проверьте httpSMS перед новой отправкой', 'blocked' => 'Не отправлено: CRM не подтвердила запись в истории',
            'pending' => 'Принято сервисом, ожидает телефон', 'scheduled' => 'Телефон принял, готовит к отправке', 'queued' => 'В очереди', 'sent' => 'Отправлено телефоном',
            'delivered' => 'Доставлено', 'failed' => 'Ошибка отправки', 'expired' => 'Истекло время отправки'][strtolower($state)] ?? 'Ожидает подтверждения';
    }

    private function employeeName(int $id): string
    {
        if ($id < 1) { return 'Сотрудник'; }
        if ($id === $this->user && $this->userName !== '') { return $this->userName; }
        if (!isset($this->names[$id])) {
            $name = '';
            try {
                $employees = $this->crm('user.get', ['filter' => ['ID' => $id], 'select' => ['ID', 'NAME', 'LAST_NAME']]);
                $employee = $employees[0] ?? [];
                $name = trim(($employee['NAME'] ?? '') . ' ' . ($employee['LAST_NAME'] ?? ''));
            } catch (Throwable $e) { $name = ''; }
            $this->names[$id] = $name !== '' ? $name : ('Сотрудник #' . $id);
        }
        return $this->names[$id];
    }

    private function comment(array $row): string
    {
        // CRM comments accept BBCode; neutralize its delimiters in user content.
        $text = str_replace(['[', ']'], ['［', '］'], $row['content']);
        $label = self::stateLabel($row['state']);
        $ok = !in_array(strtolower($row['state']), ['blocked', 'uncertain'], true);
        $head = $ok ? 'SMS отправлено' : 'SMS';
        $footer = $this->employeeName((int)$row['employee']);
        return "[B]{$head}[/B] · [B]" . self::prettyPhone($row['phone']) . "[/B]\n"
            . "Статус: [B]{$label}[/B]\n\n"
            . "Текст сообщения:\n{$text}\n\n"
            . "[I]Отправитель: {$footer}[/I]";
    }

    public static function prettyPhone(string $phone): string
    {
        return preg_match('/^\+7(\d{3})(\d{3})(\d{2})(\d{2})$/D', $phone, $m)
            ? '+7 ' . $m[1] . ' ' . $m[2] . '-' . $m[3] . '-' . $m[4]
            : $phone;
    }

    private function linkedCards(int $deal, string $phone): array
    {
        if ($this->entityType !== 'deal') { return []; }
        $entity = $this->entity($deal);
        $targets = [];
        $add = static function (string $type, int $id, array $card) use (&$targets, $phone): void {
            foreach ((array)($card['PHONE'] ?? []) as $field) {
                try {
                    if (self::phone((string)($field['VALUE'] ?? '')) !== $phone) { continue; }
                    $targets[$type . '-' . $id] = ['type' => $type, 'id' => $id];
                    return;
                } catch (Throwable $e) {}
            }
        };
        foreach ($this->crm('crm.deal.contact.items.get', ['id' => $deal]) as $link) {
            $contactId = (int)$link['CONTACT_ID'];
            $add('contact', $contactId, $this->crm('crm.contact.get', ['id' => $contactId]));
        }
        if (!empty($entity['COMPANY_ID'])) {
            $companyId = (int)$entity['COMPANY_ID'];
            $add('company', $companyId, $this->crm('crm.company.get', ['id' => $companyId]));
        }
        return array_values($targets);
    }

    private function addLinkedComments(int $deal, string $phone, array $row): bool
    {
        $ok = true;
        foreach ($this->linkedCards($deal, $phone) as $target) {
            $comment = 0;
            try {
                $comment = (int)$this->timeline('crm.timeline.comment.add', ['fields' => [
                    'ENTITY_ID' => $target['id'], 'ENTITY_TYPE' => $target['type'], 'COMMENT' => $this->comment($row),
                ]]);
            } catch (Throwable $e) {}
            if (!$comment) { $ok = false; }
            $this->query('INSERT OR REPLACE INTO timeline_links(message_id, entity_type, entity_id, comment_id) VALUES(?,?,?,?)',
                [$row['id'], $target['type'], $target['id'], $comment]);
        }
        return $ok;
    }

    private function syncTimeline(array $row): void
    {
        if (!$row['comment_id']) { return; }
        $ok = true;
        try {
            $updated = $this->timeline('crm.timeline.comment.update', ['id' => (int)$row['comment_id'], 'fields' => ['COMMENT' => $this->comment($row)]]);
            if (!$updated) { $ok = false; }
        } catch (Throwable $e) { $ok = false; }
        foreach ($this->query('SELECT comment_id FROM timeline_links WHERE message_id = ?', [$row['id']]) as $link) {
            if ((int)$link['comment_id'] < 1) { $ok = false; continue; }
            try {
                $updated = $this->timeline('crm.timeline.comment.update', ['id' => (int)$link['comment_id'], 'fields' => ['COMMENT' => $this->comment($row)]]);
                if (!$updated) { $ok = false; }
            } catch (Throwable $e) { $ok = false; }
        }
        $this->update($row['id'], ['timeline_ok' => $ok ? 1 : 0]);
    }

    public function send(int $deal, string $id, string $phone, string $content): array
    {
        $this->entity($deal);
        if (!preg_match('/^[a-f0-9-]{36}$/D', $id)) { throw new RuntimeException('Некорректный идентификатор операции.'); }
        $phone = self::phone($phone);
        $content = trim($content);
        if ($content === '' || mb_strlen($content, 'UTF-8') > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $content)) {
            throw new RuntimeException('Введите текст SMS от 1 до 1000 символов.');
        }
        if (self::parts($content) > 5) {
            throw new RuntimeException('Сообщение длиннее 5 SMS. Сократите текст.');
        }
        // Preserve historical deal fingerprints and their duplicate protection.
        $prefix = $this->entityType === 'deal' ? '' : $this->entityType . ':';
        $fingerprint = hash('sha256', $prefix . $deal . "\n" . $phone . "\n" . $content);
        $existing = $this->query('SELECT * FROM messages WHERE id = ?', [$id]);
        if ($existing) {
            if ($existing[0]['entity_type'] !== $this->entityType || (int)$existing[0]['deal'] !== $deal || $existing[0]['fingerprint'] !== $fingerprint || (int)$existing[0]['employee'] !== $this->user) {
                throw new RuntimeException('Идентификатор уже использован для другого сообщения.');
            }
            return $this->present($existing[0]);
        }
        $recipients = $this->recipients($deal);
        if (!in_array($phone, array_column($recipients['recipients'], 'phone'), true)) {
            throw new RuntimeException('Номер больше не связан с этой карточкой. Обновите вкладку.');
        }
        if ($this->config['test_numbers'] && !in_array($phone, $this->config['test_numbers'], true)) {
            throw new RuntimeException('Тестовый режим: отправка разрешена только на согласованный номер.');
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $dupe = $this->query("SELECT * FROM messages WHERE id = ? OR (fingerprint = ? AND (created > ? OR state IN ('sending','uncertain','preparing'))) ORDER BY created DESC LIMIT 1", [$id, $fingerprint, time() - 120]);
            if ($dupe) {
                if ($dupe[0]['entity_type'] !== $this->entityType || (int)$dupe[0]['deal'] !== $deal || $dupe[0]['fingerprint'] !== $fingerprint) { throw new RuntimeException('Операция уже существует.'); }
                $this->db->exec('COMMIT');
                return $this->present($dupe[0]);
            }
            $count = $this->query('SELECT COUNT(*) AS n FROM messages WHERE employee = ? AND created > ?', [$this->user, time() - 3600]);
            if ((int)$count[0]['n'] >= (int)$this->config['hourly_limit']) { throw new RuntimeException('Достигнут часовой лимит отправок.'); }
            $this->query('INSERT INTO messages(id, deal, employee, phone, content, fingerprint, created, state, entity_type) VALUES(?,?,?,?,?,?,?,?,?)',
                [$id, $deal, $this->user, $phone, $content, $fingerprint, time(), 'preparing', $this->entityType]);
            $this->db->exec('COMMIT');
        } catch (Throwable $e) { $this->db->exec('ROLLBACK'); throw $e; }
        $row = $this->query('SELECT * FROM messages WHERE id = ?', [$id])[0];
        try {
            // This write also checks edit permission BEFORE the SMS request
            // when no administrator webhook is configured.
            $comment = (int)$this->timeline('crm.timeline.comment.add', ['fields' => ['ENTITY_ID' => $deal, 'ENTITY_TYPE' => $this->entityType, 'COMMENT' => $this->comment($row)]]);
            if (!$comment) { throw new RuntimeException('Нет подтверждения CRM.'); }
            try { $linkedOk = $this->addLinkedComments($deal, $phone, $row); }
            catch (Throwable $e) { $linkedOk = false; }
            $this->update($id, ['comment_id' => $comment, 'state' => 'sending', 'timeline_ok' => $linkedOk ? 1 : 0]);
        } catch (Throwable $e) {
            $this->update($id, ['state' => 'blocked']);
            return $this->present($this->query('SELECT * FROM messages WHERE id = ?', [$id])[0]);
        }
        try {
            $response = ($this->transport)($this->apiUrl . '/v1/messages/send', 'POST',
                ['from' => $this->config['from'], 'to' => $phone, 'content' => $content, 'request_id' => $id], ['x-api-key: ' . $this->config['api_key']]);
            $data = $response['data'] ?? [];
            if (empty($data['id']) || !is_string($data['id'])) { throw new RuntimeException('Нет ID сообщения.'); }
            $this->update($id, ['provider_id' => $data['id'], 'state' => (string)($data['status'] ?? 'pending')]);
        } catch (Throwable $e) {
            // Includes 4xx/5xx: deliberately no automatic resend of a potentially accepted SMS.
            $this->update($id, ['state' => 'uncertain']);
        }
        $this->syncTimeline($this->query('SELECT * FROM messages WHERE id = ?', [$id])[0]);
        return $this->present($this->query('SELECT * FROM messages WHERE id = ?', [$id])[0]);
    }

    private function cardPhones(int $deal): array
    {
        if ($this->entityType === 'deal') { return []; }
        $recipients = $this->recipients($deal)['recipients'];
        return array_values(array_unique(array_column($recipients, 'phone')));
    }

    private function historyRows(int $deal): array
    {
        if ($this->entityType === 'deal') {
            return $this->query('SELECT * FROM messages WHERE deal = ? AND entity_type = ? ORDER BY created DESC, rowid DESC LIMIT 30', [$deal, $this->entityType]);
        }
        // Messages sent from a deal are part of the client's conversation on
        // the contact/company/lead card with the same phone.
        $phones = $this->cardPhones($deal);
        $sql = 'SELECT * FROM messages WHERE (deal = ? AND entity_type = ?)';
        $params = [$deal, $this->entityType];
        if ($phones) {
            $sql .= ' OR phone IN (' . implode(',', array_fill(0, count($phones), '?')) . ')';
            $params = array_merge($params, $phones);
        }
        $sql .= ' ORDER BY created DESC, rowid DESC LIMIT 30';
        return $this->query($sql, $params);
    }

    public function history(int $deal): array
    {
        $this->entity($deal);
        $rows = array_map([$this, 'present'], $this->historyRows($deal));
        $rows = array_merge($rows, $this->incoming($deal));
        usort($rows, static fn(array $a, array $b) => ((int)$b['created'] <=> (int)$a['created']) ?: strcmp((string)$b['id'], (string)$a['id']));
        return array_slice($rows, 0, 30);
    }

    /** Replies from the client, stored by the httpSMS webhook (InboundHandler). */
    private function incoming(int $deal): array
    {
        // A reply can be attached to another card of the same client (for
        // example a contact without an open deal), so the card's own phone
        // numbers also match.
        $sql = 'SELECT message_id, phone, content, received FROM inbound WHERE (entity = ? AND entity_id = ?)';
        $params = [$this->entityType, $deal];
        try {
            $phones = array_values(array_unique(array_column($this->recipients($deal)['recipients'], 'phone')));
            if ($phones) {
                $sql .= ' OR phone IN (' . implode(',', array_fill(0, count($phones), '?')) . ')';
                $params = array_merge($params, $phones);
            }
        } catch (\Throwable $e) {
            // No read access or CRM outage: keep the direct card match only.
        }
        $sql .= ' ORDER BY received DESC LIMIT 30';
        try {
            $rows = $this->query($sql, $params);
        } catch (\PDOException $e) {
            return [];
        }
        return array_map(fn(array $row) => [
            'id' => 'in-' . $row['message_id'],
            'deal' => $deal,
            'entity_type' => $this->entityType,
            'employee' => 0,
            'phone' => $row['phone'],
            'content' => $row['content'],
            'created' => (int)$row['received'],
            'state' => 'received',
            'status_label' => 'Входящее',
            'timeline_ok' => 1,
            'provider_id' => null,
            'direction' => 'in',
        ], $rows);
    }

    public function refresh(int $deal, string $id): array
    {
        $this->entity($deal);
        $rows = $this->query('SELECT * FROM messages WHERE id = ?', [$id]);
        if (!$rows) { throw new RuntimeException('Операция не найдена.'); }
        $row = $rows[0];
        $mine = $row['entity_type'] === $this->entityType && (int)$row['deal'] === $deal;
        if (!$mine && ($this->entityType === 'deal' || !in_array($row['phone'], $this->cardPhones($deal), true))) {
            throw new RuntimeException('Операция не найдена.');
        }
        if ($row['provider_id']) {
            $response = ($this->transport)($this->apiUrl . '/v1/messages/' . rawurlencode($row['provider_id']), 'GET', [], ['x-api-key: ' . $this->config['api_key']]);
            $data = $response['data'] ?? [];
            if (($data['id'] ?? '') !== $row['provider_id'] || !is_string($data['status'] ?? null)) {
                throw new RuntimeException('Не удалось подтвердить статус сообщения.');
            }
            $this->update($id, ['state' => $data['status'], 'timeline_ok' => 0]);
            $row = $this->query('SELECT * FROM messages WHERE id = ?', [$id])[0];
        }
        $this->syncTimeline($row);
        return $this->present($this->query('SELECT * FROM messages WHERE id = ?', [$id])[0]);
    }

    public function refreshPending(int $deal): array
    {
        $this->entity($deal);
        if ($this->entityType === 'deal') {
            $rows = $this->query("SELECT id FROM messages WHERE deal = ? AND entity_type = ? AND provider_id IS NOT NULL AND state NOT IN ('delivered', 'failed', 'expired') ORDER BY created DESC LIMIT 10", [$deal, $this->entityType]);
        } else {
            $phones = $this->cardPhones($deal);
            $sql = "SELECT id FROM messages WHERE ((deal = ? AND entity_type = ?)";
            $params = [$deal, $this->entityType];
            if ($phones) {
                $sql .= ' OR phone IN (' . implode(',', array_fill(0, count($phones), '?')) . ')';
                $params = array_merge($params, $phones);
            }
            $sql .= ") AND provider_id IS NOT NULL AND state NOT IN ('delivered', 'failed', 'expired') ORDER BY created DESC LIMIT 10";
            $rows = $this->query($sql, $params);
        }
        foreach ($rows as $row) {
            try { $this->refresh($deal, $row['id']); } catch (Throwable $e) { /* keep refreshing the rest */ }
        }
        return $this->history($deal);
    }

    public function registerProvider(): array
    {
        $this->assertAccessAdmin();
        $base = rtrim((string)($this->config['public_url'] ?? ''), '/');
        if ($base === '' || !str_starts_with($base, 'https://')) { throw new RuntimeException('Не задан HTTPS-адрес приложения (public_url).'); }
        $handler = $base . '/provider.php?key=' . rawurlencode($this->providerSecret());
        $this->crm('messageservice.sender.add', [
            'CODE' => 'latitudo_sms',
            'TYPE' => 'SMS',
            'NAME' => 'LATITUDO',
            'HANDLER' => $handler,
        ]);
        return ['registered' => true];
    }

    private function providerSecret(): string
    {
        $rows = $this->query('SELECT value FROM settings WHERE key = ?', ['provider_secret']);
        $value = (string)($rows[0]['value'] ?? '');
        if ($value !== '') { return $value; }
        $secret = bin2hex(random_bytes(32));
        $this->query('INSERT OR REPLACE INTO settings(key, value) VALUES(?, ?)', ['provider_secret', $secret]);
        return $secret;
    }

    private function present(array $row): array
    {
        unset($row['fingerprint']);
        $row['status_label'] = self::stateLabel($row['state']);
        $row['direction'] = 'out';
        return $row;
    }
}
