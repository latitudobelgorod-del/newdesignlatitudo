<?php
declare(strict_types=1);

/**
 * Поиск пользователя среди владельцев сайтов в аккаунте Яндекс Вебмастера (API v4).
 *
 * ВАЖНО: метод /owners возвращает только тех, кто ПОДТВЕРДИЛ права на сайт (роль
 * «Владелец»). Пользователи с делегированными ролями «Редактирование», «Просмотр»
 * и «Частичный доступ» в этом списке не видны — их показывает только интерфейс.
 *
 * Запуск:
 *   C:\OSPanel\modules\PHP-8.2\php.exe local\tools\webmaster_find_user.php alaev
 *   ... --family=latitudo.ru   — только хосты этого семейства
 *   ... --family=easydecking.ru
 *
 * Токен: local/webmaster/token.txt.
 */

const API_BASE = 'https://api.webmaster.yandex.net/v4';
$tokenFile = dirname(__DIR__) . '/webmaster/token.txt';
$needle = null;
$family = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--family=')) {
        $family = substr($a, strlen('--family='));
    } elseif (!str_starts_with($a, '--')) {
        $needle = mb_strtolower($a, 'UTF-8');
    }
}
if ($needle === null || $needle === '') {
    fwrite(STDERR, "Укажите логин или его часть: webmaster_find_user.php alaev\n");
    exit(2);
}
$token = trim((string)file_get_contents($tokenFile));

function api(string $path, string $token): array
{
    $attempt = 0;
    while (true) {
        $attempt++;
        $ch = curl_init(API_BASE . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: OAuth ' . $token, 'Accept: application/json'],
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code >= 200 && $code < 300) {
            $d = json_decode($body, true);
            return is_array($d) ? $d : [];
        }
        if (($code === 429 || $code >= 500) && $attempt < 3) {
            sleep(2 * $attempt);
            continue;
        }
        $d = json_decode($body, true);
        throw new RuntimeException('HTTP ' . $code . ' ' . ($d['error_code'] ?? ''));
    }
}

try {
    $uid = (int)(api('/user', $token)['user_id'] ?? 0);
    $hosts = api("/user/{$uid}/hosts", $token)['hosts'] ?? [];
    $matches = [];
    $byLogin = [];
    $checked = 0;
    foreach ($hosts as $h) {
        $hid = (string)($h['host_id'] ?? '');
        $domain = parse_url((string)($h['unicode_host_url'] ?? $h['ascii_host_url'] ?? ''), PHP_URL_HOST) ?: $hid;
        if ($family !== null && $domain !== $family && !str_ends_with($domain, '.' . $family)) {
            continue;
        }
        $checked++;
        try {
            $owners = api("/user/{$uid}/hosts/" . rawurlencode($hid) . '/owners', $token);
            foreach ($owners['users'] ?? [] as $u) {
                $login = (string)($u['user_login'] ?? '');
                if ($login === '') {
                    continue;
                }
                $byLogin[$login][] = $domain;
                if (mb_stripos($login, $needle, 0, 'UTF-8') !== false) {
                    $matches[$domain] = $login;
                }
            }
        } catch (RuntimeException $e) {
            // сайт не подтверждён или нет доступа — пропускаем
        }
        usleep(120000);
    }
    echo "Проверено хостов: {$checked}\n";
    echo "Логинов-владельцев (подтвердивших права): " . count($byLogin) . "\n\n";
    if (!$matches) {
        echo "Совпадений с «{$needle}» среди подтвердивших права нет.\n";
        echo "(Пользователи с делегированными ролями через API не видны.)\n";
    } else {
        echo "Найдено доменов: " . count($matches) . "\n";
        foreach ($matches as $domain => $login) {
            echo "{$domain} — {$login}\n";
        }
    }
    echo "\nВсе владельцы:\n";
    foreach ($byLogin as $login => $doms) {
        echo "  {$login}: " . count(array_unique($doms)) . " хост(ов)\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка API: ' . $e->getMessage() . "\n");
    exit(3);
}
