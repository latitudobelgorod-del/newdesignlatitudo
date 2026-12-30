<?php
declare(strict_types=1);
// Isolated tests for the incoming-SMS handler: no network, no CRM changes.
require dirname(__DIR__, 2) . '/local/apps/deal-sms/Service.php';
require dirname(__DIR__, 2) . '/local/apps/deal-sms/InboundHandler.php';

use Latitudo\DealSms\Inbound;

$checks = 0;
function check(bool $ok, string $label): void
{
    global $checks;
    $checks++;
    if (!$ok) { fwrite(STDERR, "FAIL: $label\n"); exit(1); }
}

$dir = sys_get_temp_dir() . '/inb-' . bin2hex(random_bytes(6));
mkdir($dir);
$file = $dir . '/messages.sqlite';
$key = 'test-signing-key-0123456789abcdef';
$config = [
    'comment_webhook' => 'https://latitudo.bitrix24.ru/rest/1/fake/',
    'inbound_signing_key' => $key,
    'inbound_lead_responsible' => 0,
    'from' => '+79000000001',
    'database' => $file,
];
$calls = [];
$mode = '';
$failTodo = false;
$todosOk = 0;
$transport = function ($url, $method, $params, $headers) use (&$calls, &$mode, &$failTodo, &$todosOk) {
    $name = basename((string)parse_url($url, PHP_URL_PATH), '.json');
    $calls[] = [$name, $params];
    switch ($name) {
        case 'crm.duplicate.findbycomm':
            return ['result' => $mode === 'unknown'
                ? ['CONTACT' => [], 'COMPANY' => [], 'LEAD' => []]
                : ['CONTACT' => [7], 'COMPANY' => [], 'LEAD' => []]];
        case 'crm.deal.list':
            return ['result' => $mode === 'contactOnly' ? [] : [['ID' => 10, 'ASSIGNED_BY_ID' => 45]]];
        case 'crm.contact.get': return ['result' => ['ID' => 7, 'ASSIGNED_BY_ID' => 46]];
        case 'crm.timeline.comment.add': return ['result' => 100 + count($calls)];
        case 'crm.activity.todo.add':
            if ($failTodo) { throw new RuntimeException('CRM is unavailable'); }
            $todosOk++;
            return ['result' => ['id' => 55]];
        case 'crm.lead.add': return ['result' => 77];
        default: throw new RuntimeException('Unexpected method ' . $name);
    }
};

function b64url(array $value): string
{
    return rtrim(strtr(base64_encode((string)json_encode($value)), '+/', '-_'), '=');
}
function jwt(array $payload, string $key): string
{
    $head = b64url(['alg' => 'HS256', 'typ' => 'JWT']);
    $body = b64url($payload);
    $sig = hash_hmac('sha256', $head . '.' . $body, $key, true);
    return $head . '.' . $body . '.' . rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
}
function event(string $id, string $contact, string $content, string $owner = '+79000000001'): string
{
    return (string)json_encode(['specversion' => '1.0', 'id' => $id, 'type' => 'message.phone.received', 'data' => [
        'message_id' => $id, 'owner' => $owner, 'contact' => $contact, 'content' => $content,
        'timestamp' => date('c'),
    ]], JSON_UNESCAPED_UNICODE);
}
function names(array $calls): array { return array_map(static fn($c) => $c[0], $calls); }

$auth = 'Bearer ' . jwt(['exp' => time() + 60], $key);
try {
    $inbound = new Inbound($config, $transport);

    $result = $inbound->handle(event('m0', '+79000000002', 'test'), 'Bearer a.b.c');
    check(!$result['ok'] && $result['reason'] === 'signature', 'Forged or missing signature rejected');
    check($calls === [], 'No CRM calls without a valid signature');

    $result = $inbound->handle(event('m1', '+79000000002', 'Здравствуйте, [B]срочно[/B]'), $auth);
    check($result['ok'] && $result['entity'] === 'deal' && (int)$result['id'] === 10, 'Reply attached to the latest open deal');
    check(count(array_filter(names($calls), fn($n) => $n === 'crm.timeline.comment.add')) === 2, 'Comment added to the deal and its contact');
    $comments = array_values(array_filter($calls, fn($c) => $c[0] === 'crm.timeline.comment.add'));
    $text = (string)($comments[0][1]['fields']['COMMENT'] ?? '');
    check(str_contains($text, 'SMS от клиента') && str_contains($text, '［B］срочно［/B］'), 'Reply text rendered and BBCode neutralized');
    check($comments[0][1]['fields']['ENTITY_TYPE'] === 'deal', 'Deal comment uses the deal entity');
    $todo = array_values(array_filter($calls, fn($c) => $c[0] === 'crm.activity.todo.add'));
    check(count($todo) === 1 && $todo[0][1]['ownerTypeId'] === 2 && $todo[0][1]['ownerId'] === 10
        && $todo[0][1]['responsibleId'] === 45 && str_contains($todo[0][1]['title'], 'входящее SMS')
        && isset($todo[0][1]['deadline'], $todo[0][1]['pingOffsets']) && !isset($todo[0][1]['fields']),
        'To-do uses the flat body crm.activity.todo.add expects');

    $before = count($calls);
    $result = $inbound->handle(event('m1', '+79000000002', 'Здравствуйте, [B]срочно[/B]'), $auth);
    check($result['ok'] && $result['reason'] === 'duplicate' && count($calls) === $before, 'Repeated delivery is not logged twice');

    $result = $inbound->handle(event('m2', '+79000000002', 'test', '+79000000009'), $auth);
    check(!$result['ok'] && $result['reason'] === 'owner', 'Reply to another SIM is rejected');

    $result = $inbound->handle(event('m4', '+79000000002', 'Без схемы Bearer'), jwt(['exp' => time() + 60], $key));
    check($result['ok'], 'Bare JWT without the Bearer scheme is accepted');

    // A rejected reminder task must not leave the reply stuck in "processing".
    $commentsBefore = count(array_filter(names($calls), fn($n) => $n === 'crm.timeline.comment.add'));
    $todosBefore = $todosOk;
    $failTodo = true;
    $result = $inbound->handle(event('m5', '+79000000002', 'Повтор доставки'), $auth);
    check($result['ok'] && $result['entity'] === 'deal', 'A rejected to-do does not block the reply');
    $afterFailure = count(array_filter(names($calls), fn($n) => $n === 'crm.timeline.comment.add'));
    check($afterFailure === $commentsBefore + 2, 'First attempt wrote the deal and contact comments');
    $db = new PDO('sqlite:' . $file);
    $pending = $db->query("SELECT entity, entity_id, state FROM inbound WHERE message_id = 'm5'")->fetch(PDO::FETCH_ASSOC);
    $db = null;
    check($pending && $pending['entity'] === 'deal' && (int)$pending['entity_id'] === 10
        && $pending['state'] === 'done', 'Card is saved and the reply is marked done');
    check($todosOk === $todosBefore, 'A rejected to-do is not counted as created');
    check(str_contains((string)@file_get_contents($dir . '/inbound.log'), 'todo RuntimeException'),
        'A rejected to-do is logged for later diagnosis');
    $failTodo = false;
    $result = $inbound->handle(event('m5', '+79000000002', 'Повтор доставки'), $auth);
    check($result['ok'] && $result['reason'] === 'duplicate', 'Repeated delivery after done is a duplicate');
    $afterRetry = count(array_filter(names($calls), fn($n) => $n === 'crm.timeline.comment.add'));
    check($afterRetry === $afterFailure, 'Duplicate does not add comments');
    check($todosOk === $todosBefore, 'Duplicate does not retry the to-do');

    $mode = 'unknown';
    $beforeUnknown = count($calls);
    $result = $inbound->handle(event('m3', '+79000000003', 'Новый клиент'), $auth);
    check($result['ok'] && ($result['unknown'] ?? false) === true, 'Unknown number is recorded');
    check(count(array_filter(names($calls), fn($n) => $n === 'crm.lead.add')) === 0, 'Unknown number creates no lead');
    check(count($calls) === $beforeUnknown + 1, 'Unknown number makes no CRM writes');

    $mode = 'contactOnly';
    $result = $inbound->handle(event('m6', '+79000000002', 'Без сделки'), $auth);
    check($result['ok'] && $result['entity'] === 'contact' && (int)$result['id'] === 7, 'Reply without an open deal lands on the contact');
    $contactTodo = array_values(array_filter($calls, fn($c) => $c[0] === 'crm.activity.todo.add' && (int)($c[1]['ownerTypeId'] ?? 0) === 3));
    check(count($contactTodo) === 1 && (int)($contactTodo[0][1]['responsibleId'] ?? 0) === 46, 'To-do is assigned to the contact responsible');
    $mode = '';

    echo "PASS: $checks checks; no network requests or CRM changes.\n";
} finally {
    unset($inbound);
    if (is_file($file)) { @unlink($file); }
    @unlink($dir . '/inbound.log');
    @rmdir($dir);
}
