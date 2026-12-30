<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/local/apps/deal-sms/Service.php';
use Latitudo\DealSms\Service;

$checks = 0;
function check(bool $ok, string $message): void {
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL: ' . $message); }
    $checks++;
}
function denied(callable $fn, string $message): void {
    try { $fn(); } catch (RuntimeException $e) { check(true, $message); return; }
    check(false, $message);
}
function uuid(int $i): string { return sprintf('00000000-0000-4000-8000-%012d', $i); }
$file = tempnam(__DIR__, 'test-db-');
if ($file === false) { throw new RuntimeException('Cannot create test database'); }
$config = ['enabled' => true, 'portal' => 'latitudo.bitrix24.ru', 'app_code' => 'test.sms',
    'api_key' => 'fake-key', 'from' => '+79000000001', 'database' => $file,
    'allowed_users' => [42], 'test_numbers' => [], 'hourly_limit' => 30];
$mode = ''; $sent = 0; $updates = 0; $comments = 0; $user = 42; $removed = false; $audit = []; $urls = [];
$employeeActive = true; $employeeType = 'employee';
$transport = function ($url, $method, $params, $headers) use (&$mode, &$sent, &$updates, &$comments, &$user, &$removed, &$audit, &$employeeActive, &$employeeType, &$urls) {
    $urls[] = $url;
    if (str_contains($url, '/v1/messages')) {
        if ($method === 'GET') return ['data' => ['id' => 'provider-1', 'status' => 'DELIVERED']];
        $sent++;
        if ($mode === 'timeout') throw new RuntimeException('Simulated lost response');
        return ['data' => ['id' => 'provider-1', 'status' => 'PENDING']];
    }
    $name = basename(parse_url($url, PHP_URL_PATH), '.json');
    if ($mode === 'denied' && in_array($name, ['crm.deal.get', 'crm.contact.get', 'crm.company.get', 'crm.lead.get'], true)) return ['error' => 'ACCESS_DENIED'];
    switch ($name) {
        case 'app.info': return ['result' => ['CODE' => $mode === 'wrong-app' ? 'other.app' : 'test.sms']];
        case 'profile': return ['result' => ['ID' => $user]];
        case 'user.get':
            if ($mode === 'missing-user-scope') return ['error' => 'insufficient_scope'];
            return ['result' => [['ID' => $user, 'ACTIVE' => $employeeActive, 'USER_TYPE' => $employeeType]]];
        case 'crm.deal.get': return $mode === 'denied' ? ['error' => 'ACCESS_DENIED'] : ['result' => ['ID' => 1, 'TITLE' => 'Тест', 'COMPANY_ID' => 3]];
        case 'crm.deal.contact.items.get': return ['result' => [['CONTACT_ID' => 1], ['CONTACT_ID' => 2]]];
        case 'crm.contact.get': return ['result' => ['NAME' => 'Иван', 'LAST_NAME' => 'Петров', 'PHONE' => $removed ? [] : [
            ['VALUE' => '8 (900) 000-00-02', 'VALUE_TYPE' => 'MOBILE'], ['VALUE' => '12345 доб. 8', 'VALUE_TYPE' => 'WORK']]]];
        case 'crm.company.get': return ['result' => ['TITLE' => 'Компания', 'PHONE' => [['VALUE' => '+79000000003', 'VALUE_TYPE' => 'WORK']]]];
        case 'crm.lead.get': return ['result' => ['TITLE' => 'Лид', 'COMPANY_ID' => 3, 'PHONE' => [['VALUE' => '+79000000004', 'VALUE_TYPE' => 'MOBILE']]]];
        case 'crm.timeline.comment.add':
            $comments++; if ($mode === 'no-edit') return ['error' => 'ACCESS_DENIED'];
            if ($mode === 'link-fail' && ($params['fields']['ENTITY_TYPE'] ?? '') !== 'deal') return ['error' => 'ACCESS_DENIED'];
            $audit[] = $params['fields'];
            return ['result' => 100 + $comments];
        case 'crm.timeline.comment.update':
            $updates++; if ($mode === 'timeline-fail') throw new RuntimeException('Simulated failure');
            return ['result' => true];
        default: throw new RuntimeException('Unexpected API method ' . $name);
    }
};
try {
    check(Service::phone('8 (915) 123-45-67') === '+79151234567', 'Russian phone normalization');
    check(Service::parts(str_repeat('Я', 335)) === 5, 'Five SMS parts counted');
    check(Service::parts(str_repeat('Я', 336)) === 6, 'Sixth SMS part counted');
    check(Service::parts('LATITUDO') === 1, 'Latin text fits one part');
    denied(fn() => Service::phone('9151234567'), 'No guessed country code');
    denied(fn() => Service::phone('+79151234567 доб. 1'), 'Extensions rejected');
    $service = new Service($config, 'fake-token-for-tests', $transport);
    $sentBefore = $sent;
    denied(fn() => $service->send(1, uuid(91), '+79000000002', str_repeat('Я', 400)), 'More than five SMS rejected');
    check($sent === $sentBefore, 'Overlength text never reaches the provider');
    $recipients = $service->recipients(1)['recipients'];
    check(count($recipients) === 2 && count($recipients[0]['labels']) === 2, 'All contacts plus company, duplicate phone merged');
    denied(fn() => $service->send(1, uuid(1), '+79000000009', 'Тест'), 'Foreign number rejected');
    check($sent === 0, 'No provider request for foreign number');
    $commentsBefore = $comments;
    $row = $service->send(1, uuid(2), '+79000000002', 'Тест');
    check($row['state'] === 'PENDING' && $sent === 1 && (int)$row['timeline_ok'] === 1, 'Send with audit');
    check($comments === $commentsBefore + 3, 'Deal SMS copied to both linked contacts');
    $linkedTypes = array_column(array_slice($audit, -3), 'ENTITY_TYPE');
    check($linkedTypes === ['deal', 'contact', 'contact'], 'Timeline copy targets deal and contacts');
    $updatesBefore = $updates;
    $service->send(1, uuid(2), '+79000000002', 'Тест');
    check($updates === $updatesBefore && $comments === $commentsBefore + 3, 'Repeat click adds no timeline copies');
    $service->send(1, uuid(2), '+79000000002', 'Тест');
    $service->send(1, uuid(3), '+79000000002', 'Тест');
    check($sent === 1, 'Same operation and duplicate click do not resend');
    denied(fn() => $service->send(1, uuid(2), '+79000000002', 'Другой текст'), 'Key reuse rejected');
    $mode = 'link-fail';
    $row = $service->send(1, uuid(21), '+79000000002', 'Сбой копии в контакт');
    check($row['state'] === 'PENDING' && (int)$row['timeline_ok'] === 0 && $sent === 2, 'Contact copy failure does not block SMS');
    $mode = '';
    $row = $service->refresh(1, uuid(2));
    check($row['status_label'] === 'Доставлено' && $sent === 2, 'Delivery check never resends');
    $mode = 'timeout';
    $row = $service->send(1, uuid(4), '+79000000002', 'Потерянный ответ');
    check($row['state'] === 'uncertain' && $sent === 3, 'Lost response recorded');
    $db = new PDO('sqlite:' . $file); $db->exec("UPDATE messages SET created = 1 WHERE state = 'uncertain'");
    $service->send(1, uuid(5), '+79000000002', 'Потерянный ответ');
    check($sent === 3, 'Uncertain result blocked even after reload and cooldown');
    $mode = 'no-edit';
    $row = $service->send(1, uuid(6), '+79000000002', 'Нет прав');
    check($row['state'] === 'blocked' && $sent === 3, 'CRM edit denial prevents SMS');
    $mode = 'timeline-fail';
    $row = $service->send(1, uuid(7), '+79000000002', 'Сбой обновления истории');
    check($row['state'] === 'PENDING' && (int)$row['timeline_ok'] === 0 && $sent === 4, 'Timeline failure separate from accepted SMS');
    $mode = ''; $service->refresh(1, uuid(7));
    check($sent === 4, 'Timeline recovery without resend');
    $removed = true;
    denied(fn() => $service->send(1, uuid(8), '+79000000002', 'Удалённый номер'), 'Recipients rechecked before send');
    $removed = false; $mode = 'denied';
    denied(fn() => $service->history(1), 'Deal access checked for history');
    $mode = 'wrong-app';
    denied(fn() => new Service($config, 'fake-token-for-tests', $transport), 'Other application token denied');
    $mode = ''; $user = 99;
    denied(fn() => new Service($config, 'fake-token-for-tests', $transport), 'Unlisted employee denied');
    $user = 42; $limited = $config; $limited['hourly_limit'] = 1;
    $limitedService = new Service($limited, 'fake-token-for-tests', $transport);
    denied(fn() => $limitedService->send(1, uuid(9), '+79000000002', 'Лимит'), 'Rate limit');
    $limited['hourly_limit'] = 30; $limited['test_numbers'] = ['+79000000003'];
    $limitedService = new Service($limited, 'fake-token-for-tests', $transport);
    denied(fn() => $limitedService->send(1, uuid(10), '+79000000002', 'Только тест'), 'Test recipient allowlist');
    check($sent === 4, 'Denied scenarios never contacted provider');
    denied(fn() => new Service($config, 'fake-token-for-tests', $transport, 'user'), 'Unsupported entity rejected');
    $entityServices = [];
    $i = 100;
    foreach (['contact' => '+79000000002', 'company' => '+79000000003', 'lead' => '+79000000004'] as $type => $phone) {
        $current = new Service($config, 'fake-token-for-tests', $transport, $type);
        $entityServices[] = $current;
        check(count($current->recipients(1)['recipients']) === 1, "$type uses only own numbers");
        $pre = $current->history(1);
        if ($type === 'contact') {
            $preIds = array_column($pre, 'id');
            check(count($pre) === 5 && in_array(uuid(2), $preIds, true), 'Contact history shows deal SMS for its phone');
            check(array_unique(array_column($pre, 'phone')) === [$phone], 'Contact history filters by its phone');
            check($current->refresh(1, uuid(2))['status_label'] === 'Доставлено', 'Contact can refresh deal SMS for its phone');
        } else {
            check($pre === [], "$type cannot see deal history with same ID");
            denied(fn() => $current->refresh(1, uuid(2)), "$type cannot refresh deal SMS");
        }
        denied(fn() => $current->send(1, uuid(2), $phone, 'Тест'), "$type cannot reuse deal operation ID");
        $id = uuid($i++);
        $row = $current->send(1, $id, $phone, 'Тест');
        check($row['entity_type'] === $type && $row['state'] === 'PENDING', "$type sends and records its own type");
        check(end($audit)['ENTITY_TYPE'] === $type && end($audit)['ENTITY_ID'] === 1, "$type timeline uses correct owner");
        $before = $sent;
        $current->send(1, $id, $phone, 'Тест');
        $current->send(1, uuid($i++), $phone, 'Тест');
        check($sent === $before, "$type repeat protection");
        check(count($current->history(1)) === count($pre) + 1, "$type history includes own and phone-matched messages");
        check($current->refresh(1, $id)['status_label'] === 'Доставлено', "$type status refresh");
        $mode = 'denied';
        denied(fn() => $current->history(1), "$type read permission checked");
        denied(fn() => $current->send(1, uuid($i++), $phone, 'Закрытая карточка'), "$type denied read prevents send");
        $mode = 'no-edit';
        check($current->send(1, uuid($i++), $phone, 'Нет прав записи')['state'] === 'blocked', "$type edit permission checked");
        check($sent === $before, "$type permission failures never send");
        $mode = '';
    }
    check(count($service->history(1)) === 5, 'Deal history unchanged by new entity sends');
    $db = new PDO('sqlite:' . $file);
    $db->exec('CREATE TABLE IF NOT EXISTS inbound (message_id TEXT PRIMARY KEY, phone TEXT NOT NULL, content TEXT NOT NULL, received INTEGER NOT NULL, entity TEXT, entity_id INTEGER, state TEXT NOT NULL DEFAULT \'pending\')');
    $db->prepare('INSERT INTO inbound(message_id, phone, content, received, entity, entity_id, state) VALUES(?,?,?,?,?,?,?)')
        ->execute(['in-test-1', '+79000000002', 'Ответ клиента', time() + 10, 'deal', 1, 'done']);
    $merged = $service->history(1);
    check(count($merged) === 6, 'Client reply appears in the card history');
    check($merged[0]['direction'] === 'in' && $merged[0]['status_label'] === 'Входящее' && $merged[0]['content'] === 'Ответ клиента', 'Client reply is newest and marked as incoming');
    check($merged[1]['direction'] === 'out', 'Sent messages stay marked as outgoing');
    $db->prepare('INSERT INTO inbound(message_id, phone, content, received, entity, entity_id, state) VALUES(?,?,?,?,?,?,?)')
        ->execute(['in-test-2', '+79000000002', 'Ответ с карточки контакта', time() + 11, 'contact', 999, 'progress:contact-999']);
    $merged = $service->history(1);
    check(count($merged) === 7, 'Reply stored on a contact card is visible in the deal by phone');
    check($merged[0]['content'] === 'Ответ с карточки контакта' && $merged[0]['direction'] === 'in', 'Phone-matched reply is newest');
    $db = null;
    $allConfig = $config; $allConfig['access_mode'] = 'all_employees'; $allConfig['test_numbers'] = ['+79000000002'];
    $user = 99;
    $allService = new Service($allConfig, 'fake-token-for-tests', $transport, 'contact');
    check($allService->recipients(1)['title'] === 'Иван  Петров', 'Active unlisted employee allowed');
    check(count($allService->recipients(1)['templates']) === 1, 'Approved default template available');
    $before = $sent; $mode = 'no-edit';
    check($allService->send(1, uuid(200), '+79000000002', 'Общий доступ без прав записи')['state'] === 'blocked', 'All employees mode still checks edit rights');
    check($sent === $before, 'No send without write permission');
    $mode = 'denied'; denied(fn() => $allService->history(1), 'All employees mode checks read rights');
    $mode = ''; denied(fn() => $allService->send(1, uuid(201), '+79000000009', 'Чужой номер'), 'All employees mode checks recipients');
    $allCompany = new Service($allConfig, 'fake-token-for-tests', $transport, 'company');
    denied(fn() => $allCompany->send(1, uuid(202), '+79000000003', 'Не тестовый номер'), 'All employees mode preserves test number restriction');
    $row = $allService->send(1, uuid(203), '+79000000002', 'Сотрудник с правами');
    check($row['state'] === 'PENDING' && (int)$row['employee'] === 99 && $sent === $before + 1, 'Unlisted employee sends under own identity');
    $employeeActive = false;
    denied(fn() => new Service($allConfig, 'fake-token-for-tests', $transport), 'Dismissed employee denied');
    $employeeActive = true; $employeeType = 'extranet';
    denied(fn() => new Service($allConfig, 'fake-token-for-tests', $transport), 'External user denied');
    $employeeType = '';
    denied(fn() => new Service($allConfig, 'fake-token-for-tests', $transport), 'Missing user type denied');
    $employeeType = 'employee'; $mode = 'missing-user-scope';
    denied(fn() => new Service($allConfig, 'fake-token-for-tests', $transport), 'Missing scope denies access');
    $mode = ''; $allConfig['access_mode'] = 'unknown';
    denied(fn() => new Service($allConfig, 'fake-token-for-tests', $transport), 'Invalid access mode denies access');
    $user = 42; $custom = $config; $custom['api_url'] = 'https://sms.example.test/'; $urls = [];
    $customService = new Service($custom, 'fake-token-for-tests', $transport);
    $row = $customService->send(1, uuid(300), '+79000000002', 'Свой сервер');
    check($row['state'] === 'PENDING' && in_array('https://sms.example.test/v1/messages/send', $urls, true), 'Custom api_url used without double slash');
    $customService->refresh(1, uuid(300));
    check(in_array('https://sms.example.test/v1/messages/provider-1', $urls, true), 'Custom api_url used for status');
    $bad = $config; $bad['api_url'] = 'http://sms.example.test';
    denied(fn() => new Service($bad, 'fake-token-for-tests', $transport), 'Non-HTTPS api_url rejected');
    $hook = $config; $hook['comment_webhook'] = 'https://latitudo.bitrix24.ru/rest/45/hook-secret/'; $urls = [];
    $hookService = new Service($hook, 'fake-token-for-tests', $transport);
    $row = $hookService->send(1, uuid(301), '+79000000002', 'Вебхук');
    check($row['state'] === 'PENDING' && in_array('https://latitudo.bitrix24.ru/rest/45/hook-secret/crm.timeline.comment.add.json', $urls, true), 'Timeline entry is authored by the administrator webhook');
    $hookService->refresh(1, uuid(301));
    check(in_array('https://latitudo.bitrix24.ru/rest/45/hook-secret/crm.timeline.comment.update.json', $urls, true), 'Timeline status update uses the administrator webhook');
    $badHook = $config; $badHook['comment_webhook'] = 'https://evil.example/rest/45/x/';
    denied(fn() => new Service($badHook, 'fake-token-for-tests', $transport), 'Foreign comment webhook rejected');
    $user = 42;
    $tplService = new Service($config, 'fake-token-for-tests', $transport);
    $seeded = count($tplService->templatesList());
    check($seeded >= 1, 'Default templates seeded');
    $made = $tplService->saveTemplate(0, 'Свой шаблон', 'Текст своего шаблона');
    check($made['id'] > 0 && count($tplService->templatesList()) === $seeded + 1, 'Template created');
    $tplService->saveTemplate($made['id'], 'Изменённый', 'Изменённый текст');
    $updated = array_values(array_filter($tplService->templatesList(), fn($t) => $t['id'] === $made['id']));
    check(count($updated) === 1 && $updated[0]['title'] === 'Изменённый', 'Template updated');
    denied(fn() => $tplService->saveTemplate(0, '', 'x'), 'Empty template title rejected');
    denied(fn() => $tplService->saveTemplate(0, 'x', ''), 'Empty template text rejected');
    $tplService->deleteTemplate($made['id']);
    check(count($tplService->templatesList()) === $seeded, 'Template deleted');
    $user = 99; $editConfig = $config; $editConfig['access_mode'] = 'all_employees';
    $employeeTpl = new Service($editConfig, 'fake-token-for-tests', $transport);
    denied(fn() => $employeeTpl->saveTemplate(0, 'x', 'y'), 'Employee cannot edit templates');
    $user = 42; $mode = '';
    $rpService = new Service($config, 'fake-token-for-tests', $transport);
    $rpRow = $rpService->send(1, uuid(400), '+79000000002', 'Проверка автостатуса');
    check($rpRow['state'] === 'PENDING', 'Pending message recorded');
    $beforeSent = $sent;
    $rpRows = $rpService->refreshPending(1);
    $rpFound = array_values(array_filter($rpRows, fn($r) => $r['id'] === uuid(400)));
    check(count($rpFound) === 1 && $rpFound[0]['status_label'] === 'Доставлено' && $sent === $beforeSent, 'Pending status refreshed without resend');
    $user = 42;
    $accessService = new Service($config, 'fake-token-for-tests', $transport);
    $list = $accessService->employeesList();
    check($list['mode'] === 'allowlist' && count($list['employees']) === 1 && $list['employees'][0]['id'] === 42 && $list['employees'][0]['allowed'] === true, 'Access list shows admin');
    denied(fn() => $accessService->setAccess(42, false), 'Admin cannot revoke own access');
    $accessService->setAccess(99, true);
    $user = 99;
    $granted = new Service($config, 'fake-token-for-tests', $transport);
    check($granted->recipients(1)['title'] === 'Тест', 'Granted employee allowed');
    denied(fn() => $granted->employeesList(), 'Non-admin cannot manage access');
    $user = 42;
    $accessService->setAccess(99, false);
    $user = 99;
    denied(fn() => new Service($config, 'fake-token-for-tests', $transport), 'Revoked employee denied');
    $user = 42;
    $accessService->setAccessMode('all_employees');
    $user = 100;
    $allMode = new Service($config, 'fake-token-for-tests', $transport);
    check($allMode->recipients(1)['title'] === 'Тест', 'All employees mode allows unlisted');
    $user = 42;
    $accessService->setAccessMode('allowlist');
    $accessService->setAdmin(99, true);
    $user = 99;
    $asAdmin = new Service($config, 'fake-token-for-tests', $transport);
    check(count($asAdmin->employeesList()['employees']) >= 1, 'Appointed admin can manage access');
    $user = 42;
    $accessService->setAdmin(99, false);
    $user = 99;
    denied(fn() => (new Service($config, 'fake-token-for-tests', $transport))->employeesList(), 'Demoted admin cannot manage access');
    $user = 42;
    denied(fn() => (new Service($config, 'fake-token-for-tests', $transport))->setAdmin(42, false), 'Last admin cannot be removed');
    echo "PASS: $checks checks; no network requests, real SMS, or CRM changes.\n";
} finally {
    unset($service, $limitedService, $db, $current, $entityServices, $allService, $allCompany, $customService, $hookService, $tplService, $employeeTpl, $rpService, $accessService, $granted, $allMode, $asAdmin);
    if (is_file($file)) unlink($file);
}
