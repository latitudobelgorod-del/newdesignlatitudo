<?php
declare(strict_types=1);
use Latitudo\DealSms\Service;
require __DIR__ . '/Service.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        http_response_code(405);
        throw new RuntimeException('Используйте интерфейс приложения.');
    }
    $path = getenv('LATITUDO_SMS_CONFIG') ?: '/var/www/u0916578/data/.latitudo_sms.php';
    if (!is_file($path)) { throw new RuntimeException('Ожидается настройка приложения на сервере.'); }
    $webRoot = strtolower(str_replace('\\', '/', (string)realpath($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__, 3))));
    $privatePath = strtolower(str_replace('\\', '/', (string)realpath($path)));
    if ($webRoot !== '' && str_starts_with($privatePath, rtrim($webRoot, '/') . '/')) {
        throw new RuntimeException('Конфигурация должна храниться вне публичного каталога.');
    }
    $config = require $path;
    $dbParent = strtolower(str_replace('\\', '/', (string)realpath(dirname($config['database'] ?? ''))));
    if ($dbParent === '' || $dbParent === $webRoot || ($webRoot !== '' && str_starts_with($dbParent, rtrim($webRoot, '/') . '/'))) {
        throw new RuntimeException('Журнал SMS должен храниться вне публичного каталога.');
    }
    $origin = parse_url($config['public_url'], PHP_URL_SCHEME) . '://' . parse_url($config['public_url'], PHP_URL_HOST);
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
        http_response_code(403);
        throw new RuntimeException('Недопустимый источник запроса.');
    }
    // Credentials are explicit bearer tokens, never ambient cookies; JSON + Origin blocks CSRF.
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if (strlen($raw) > 16384) { throw new RuntimeException('Слишком большой запрос.'); }
    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $service = new Service($config, (string)($input['token'] ?? ''), null, (string)($input['entity_type'] ?? 'deal'));
    $deal = (int)($input['entity_id'] ?? $input['deal'] ?? 0);
    switch ($input['action'] ?? '') {
        case 'load': $result = $service->recipients($deal); $result['history'] = $service->history($deal); break;
        case 'send': $result = $service->send($deal, (string)($input['id'] ?? ''), (string)($input['phone'] ?? ''), (string)($input['content'] ?? '')); break;
        case 'history': $result = $service->history($deal); break;
        case 'refresh': $result = $service->refresh($deal, (string)($input['id'] ?? '')); break;
        case 'refresh_pending': $result = $service->refreshPending($deal); break;
        case 'templates': $result = $service->templatesList(); break;
        case 'templates_save': $result = $service->saveTemplate((int)($input['id'] ?? 0), (string)($input['title'] ?? ''), (string)($input['text'] ?? '')); break;
        case 'templates_delete': $service->deleteTemplate((int)($input['id'] ?? 0)); $result = ['deleted' => true]; break;
        case 'access_list': $result = $service->employeesList(); break;
        case 'access_set': $result = $service->setAccess((int)($input['employee'] ?? 0), (bool)($input['allowed'] ?? false)); break;
        case 'access_admin': $result = $service->setAdmin((int)($input['employee'] ?? 0), (bool)($input['admin'] ?? false)); break;
        case 'access_mode': $result = $service->setAccessMode((string)($input['mode'] ?? '')); break;
        case 'provider_register': $result = $service->registerProvider(); break;
        default: throw new RuntimeException('Неизвестное действие.');
    }
    echo json_encode(['data' => $result], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if (http_response_code() < 400) { http_response_code(400); }
    $message = $e instanceof RuntimeException && !($e instanceof PDOException)
        ? $e->getMessage() : 'Ошибка конфигурации или запроса. Обратитесь к администратору.';
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
}
