<?php
declare(strict_types=1);
namespace Latitudo\DealSms;

use PDO;
use RuntimeException;

/** Incoming SMS from the httpSMS gateway: find the client in CRM and log the reply. */
final class Inbound
{
    private PDO $db;
    private $transport;
    private array $config;

    public function __construct(array $config, ?callable $transport = null)
    {
        $this->config = $config;
        $this->transport = $transport ?? [Service::class, 'http'];
        if (empty($config['comment_webhook'])) { throw new RuntimeException('Не настроен вебхук администратора.'); }
        if (empty($config['database'])) { throw new RuntimeException('Не настроен журнал SMS.'); }
        $this->db = new PDO('sqlite:' . $config['database'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS inbound (
            message_id TEXT PRIMARY KEY, phone TEXT NOT NULL, content TEXT NOT NULL,
            received INTEGER NOT NULL, entity TEXT, entity_id INTEGER, state TEXT NOT NULL DEFAULT \'pending\')');
    }

    /** @return array{ok:bool,reason?:string,entity?:string,id?:int,created?:bool} */
    public function handle(string $rawBody, string $authorization): array
    {
        if (!$this->verify($authorization)) {
            $this->logFailure($authorization);
            return ['ok' => false, 'reason' => 'signature'];
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event) || ($event['type'] ?? '') !== 'message.phone.received') { return ['ok' => false, 'reason' => 'event']; }
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $content = trim((string)($data['content'] ?? ''));
        $messageId = (string)($data['message_id'] ?? '');
        if ($messageId === '' || $content === '' || mb_strlen($content, 'UTF-8') > 2000) { return ['ok' => false, 'reason' => 'payload']; }
        try {
            $owner = Service::phone((string)($data['owner'] ?? ''));
            $phone = Service::phone((string)($data['contact'] ?? ''));
        } catch (\Throwable $e) { return ['ok' => false, 'reason' => 'phone']; }
        if (!hash_equals(Service::phone((string)$this->config['from']), $owner)) { return ['ok' => false, 'reason' => 'owner']; }

        $now = time();
        $insert = $this->db->prepare('INSERT OR IGNORE INTO inbound(message_id, phone, content, received, state) VALUES(?,?,?,?,\'pending\')');
        $insert->execute([$messageId, $phone, $content, $now]);
        $existing = $this->db->prepare('SELECT state FROM inbound WHERE message_id = ?');
        $existing->execute([$messageId]);
        $state = (string)$existing->fetchColumn();
        if ($insert->rowCount() === 0 && $state === 'done') { return ['ok' => true, 'reason' => 'duplicate']; }

        // A failed attempt keeps its progress: httpSMS retries the delivery, and
        // the retry must not duplicate comments or the to-do already created.
        $done = [];
        if (str_starts_with($state, 'progress:')) {
            foreach (explode(',', substr($state, 9)) as $key) { if ($key !== '') { $done[$key] = true; } }
        }
        $mark = function (string $key) use ($messageId, &$done): void {
            $done[$key] = true;
            $this->db->prepare('UPDATE inbound SET state = ? WHERE message_id = ?')
                ->execute(['progress:' . implode(',', array_keys($done)), $messageId]);
        };
        // Save the card before the slow CRM calls: the card list must show the
        // reply even if a later step fails and the row never reaches "done".
        $target = function (string $entity, int $id) use ($messageId): void {
            $this->db->prepare('UPDATE inbound SET entity = ?, entity_id = ? WHERE message_id = ?')
                ->execute([$entity, $id, $messageId]);
        };

        $result = $this->route($phone, $content, $now, $done, $mark, $target);
        $this->db->prepare('UPDATE inbound SET state = \'done\', entity = ?, entity_id = ? WHERE message_id = ?')
            ->execute([(string)($result['entity'] ?? ''), (int)($result['id'] ?? 0), $messageId]);
        return ['ok' => true] + $result;
    }

    private function route(string $phone, string $content, int $now, array $done, callable $mark, callable $target): array
    {
        $found = $this->crm('crm.duplicate.findbycomm', ['TYPE' => 'PHONE', 'VALUES' => [$phone]]);
        $contacts = array_values(array_unique(array_filter(array_map('intval', (array)($found['CONTACT'] ?? [])))));
        $companies = array_values(array_unique(array_filter(array_map('intval', (array)($found['COMPANY'] ?? [])))));
        $leads = array_values(array_unique(array_filter(array_map('intval', (array)($found['LEAD'] ?? [])))));

        $deal = null;
        if ($contacts) { $deal = $this->latestDeal(['CONTACT_ID' => $contacts]); }
        if (!$deal && $companies) { $deal = $this->latestDeal(['COMPANY_ID' => $companies]); }
        $text = $this->message($phone, $content, $now);

        if ($deal) {
            $dealId = (int)$deal['ID'];
            $target('deal', $dealId);
            $this->once($done, $mark, 'deal-' . $dealId, fn() => $this->comment('deal', $dealId, $text));
            foreach ($contacts as $contactId) {
                $this->once($done, $mark, 'contact-' . $contactId, fn() => $this->comment('contact', $contactId, $text));
            }
            $this->once($done, $mark, 'todo-2-' . $dealId,
                fn() => $this->safeTodo(2, $dealId, (int)($deal['ASSIGNED_BY_ID'] ?? 0), $phone, $content));
            return ['entity' => 'deal', 'id' => $dealId];
        }
        if ($contacts) {
            $target('contact', $contacts[0]);
            foreach ($contacts as $contactId) {
                $this->once($done, $mark, 'contact-' . $contactId, fn() => $this->comment('contact', $contactId, $text));
            }
            $this->once($done, $mark, 'todo-3-' . $contacts[0],
                fn() => $this->safeTodo(3, $contacts[0], $this->ownerResponsible('contact', $contacts[0]), $phone, $content));
            return ['entity' => 'contact', 'id' => $contacts[0]];
        }
        if ($companies) {
            $target('company', $companies[0]);
            foreach ($companies as $companyId) {
                $this->once($done, $mark, 'company-' . $companyId, fn() => $this->comment('company', $companyId, $text));
            }
            return ['entity' => 'company', 'id' => $companies[0]];
        }
        if ($leads) {
            $target('lead', $leads[0]);
            foreach ($leads as $leadId) {
                $this->once($done, $mark, 'lead-' . $leadId, fn() => $this->comment('lead', $leadId, $text));
            }
            return ['entity' => 'lead', 'id' => $leads[0]];
        }
        // An unknown number leaves CRM untouched (owner's decision 11.12.2026):
        // the reply stays in the inbound log and the SMS monitor.
        return ['entity' => '', 'id' => 0, 'unknown' => true];
    }

    private function once(array $done, callable $mark, string $key, callable $step): void
    {
        if (isset($done[$key])) { return; }
        $step();
        $mark($key);
    }

    private function latestDeal(array $filter): ?array
    {
        $rows = $this->crm('crm.deal.list', [
            'filter' => $filter + ['CLOSED' => 'N'],
            'order' => ['ID' => 'DESC'],
            'select' => ['ID', 'TITLE', 'ASSIGNED_BY_ID'],
            'start' => 0,
        ]);
        return is_array($rows) && $rows ? $rows[0] : null;
    }

    /** The manager responsible for the card, so the to-do lands in their list. */
    private function ownerResponsible(string $type, int $id): int
    {
        try {
            $card = $this->crm('crm.' . $type . '.get', ['id' => $id]);
            return is_array($card) ? (int)($card['ASSIGNED_BY_ID'] ?? 0) : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function comment(string $type, int $id, string $text): void
    {
        $this->crm('crm.timeline.comment.add', ['fields' => [
            'ENTITY_ID' => $id, 'ENTITY_TYPE' => $type, 'COMMENT' => $text,
        ]]);
    }

    /**
     * The reminder task is best-effort: the reply and its card comment are the
     * record of the message. A rejected to-do must not leave the reply stuck in
     * "processing" forever, so log it and finish.
     */
    private function safeTodo(int $ownerType, int $ownerId, int $responsible, string $phone, string $content): void
    {
        try {
            $this->todo($ownerType, $ownerId, $responsible, $phone, $content);
        } catch (\Throwable $e) {
            $this->logStep('todo', $e);
        }
    }

    private function logStep(string $step, \Throwable $e): void
    {
        $file = dirname((string)$this->config['database']) . '/inbound.log';
        $message = (string)preg_replace('~https?://\S+~', '[url]', $e->getMessage());
        @file_put_contents($file, date('c') . ' ' . $step . ' ' . get_class($e) . ': ' . mb_substr($message, 0, 400) . "\n", FILE_APPEND);
    }

    private function todo(int $ownerType, int $ownerId, int $responsible, string $phone, string $content): void
    {
        // crm.activity.todo.add takes a flat body: a nested "fields" object
        // hides the required deadline and Bitrix answers HTTP 400 error 100.
        $params = [
            'ownerTypeId' => $ownerType,
            'ownerId' => $ownerId,
            'deadline' => (new \DateTimeImmutable('+1 hour'))->format('c'),
            'title' => 'Проверьте входящее SMS от клиента',
            'description' => 'Телефон: ' . Service::prettyPhone($phone) . "\n" . $content,
            'pingOffsets' => [0],
        ];
        if ($responsible > 0) { $params['responsibleId'] = $responsible; }
        $this->crm('crm.activity.todo.add', $params);
    }

    private function message(string $phone, string $content, int $now): string
    {
        $text = str_replace(['[', ']'], ['［', '］'], $content);
        return "[B]SMS от клиента[/B] · [B]" . Service::prettyPhone($phone) . "[/B]\n"
            . 'Время: ' . date('d.m.Y, H:i', $now) . "\n\n"
            . "[B]Текст сообщения[/B]\n{$text}";
    }

    private function crm(string $method, array $params = [])
    {
        $hook = rtrim((string)$this->config['comment_webhook'], '/') . '/';
        $result = ($this->transport)($hook . $method . '.json', 'POST', $params, []);
        if (isset($result['error']) || !array_key_exists('result', $result)) {
            throw new RuntimeException('Битрикс24 отклонил операцию: ' . (string)($result['error'] ?? ''));
        }
        return $result['result'];
    }

    private function verify(string $authorization): bool
    {
        // httpSMS documents "Bearer <jwt>", but accept a bare token as well:
        // some proxies strip the scheme.
        $token = trim(preg_replace('/^Bearer\s+/i', '', trim($authorization)));
        if ($token === '' || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token)) { return false; }
        $parts = explode('.', $token);
        if (count($parts) !== 3) { return false; }
        $key = (string)($this->config['inbound_signing_key'] ?? '');
        if (strlen($key) < 16) { return false; }
        $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $key, true);
        $given = $this->b64decode($parts[2]);
        if ($given === null || !hash_equals($expected, $given)) { return false; }
        $claims = json_decode((string)$this->b64decode($parts[1]), true);
        if (!is_array($claims)) { return false; }
        if (isset($claims['exp']) && (int)$claims['exp'] < time()) { return false; }
        return true;
    }

    private function b64decode(string $value): ?string
    {
        $rest = strlen($value) % 4;
        if ($rest) { $value .= str_repeat('=', 4 - $rest); }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }

    /** Diagnostic only: never writes the token itself. */
    private function logFailure(string $authorization): void
    {
        $value = trim($authorization);
        $kind = $value === '' ? 'none'
            : (preg_match('/^Bearer\s+\S+/i', $value) ? 'bearer'
                : (substr_count($value, '.') === 2 ? 'jwt' : 'other'));
        $file = dirname((string)$this->config['database']) . '/inbound.log';
        @file_put_contents($file, date('c') . ' signature-rejected kind=' . $kind . ' len=' . strlen($value) . "\n", FILE_APPEND);
    }
}
