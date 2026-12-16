<?php
declare(strict_types=1);

/**
 * Аудит поддоменов latitudo.ru в Яндекс Вебмастере через API v4.
 *
 * Что делает:
 *   1. GET /v4/user — проверяет токен и получает user_id;
 *   2. GET /v4/user/{id}/hosts — список сайтов аккаунта;
 *   3. сверяет его с картой регионов проекта
 *      (local/php_interface/include/sitemap_handler1.php);
 *   4. печатает сводку и пишет JSON-отчёт в local/webmaster/reports/.
 *
 * API только читает: права, сайты и настройки не меняются.
 *
 * Запуск:
 *   C:\OSPanel\modules\PHP-8.2\php.exe local\tools\webmaster_audit.php
 *   ... --owners   — ещё и владельцы каждого сайта (+1 запрос на сайт)
 *   ... --json     — только машинный отчёт
 *
 * Токен: local/webmaster/token.txt (вне Git, как получить — local/webmaster/README.md).
 * Коды возврата: 0 — ок, 2 — нет токена, 3 — ошибка API.
 */

const API_BASE = 'https://api.webmaster.yandex.net/v4';
const APEX = 'latitudo.ru';

$root = str_replace('\\', '/', dirname(__DIR__)); // local/
$tokenFile = $root . '/webmaster/token.txt';
$mapFile = $root . '/php_interface/include/sitemap_handler1.php';
$reportDir = $root . '/webmaster/reports';

$opts = $argv ?? [];
$wantOwners = in_array('--owners', $opts, true);
$jsonOnly = in_array('--json', $opts, true);

// --- токен -----------------------------------------------------------------

if (!is_file($tokenFile)) {
    fwrite(STDERR, "Нет файла с токеном: {$tokenFile}\n"
        . "Как получить — local/webmaster/README.md\n");
    exit(2);
}
$token = trim((string)preg_replace('/\s+/u', '', (string)file_get_contents($tokenFile)));
if ($token === '') {
    fwrite(STDERR, "Файл токена пуст: {$tokenFile}\n");
    exit(2);
}

// --- поддомены проекта -----------------------------------------------------

if (!is_file($mapFile)) {
    fwrite(STDERR, "Нет карты регионов: {$mapFile}\n");
    exit(3);
}
preg_match_all("/'([a-z0-9\-]+)\.latitudo\.ru'\s*=>/u", (string)file_get_contents($mapFile), $m);
$ourDomains = array_values(array_unique($m[1] ?? []));
sort($ourDomains);
$ourSet = [];
foreach ($ourDomains as $d) {
    $ourSet[$d . '.' . APEX] = true;
}
$ourSet[APEX] = true;

// --- HTTP ------------------------------------------------------------------

/** Запрос к API. Бросает RuntimeException с понятным текстом. */
function apiGet(string $path, string $token): array
{
    $attempt = 0;
    while (true) {
        $attempt++;
        $ch = curl_init(API_BASE . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: OAuth ' . $token,
                'Accept: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $body  = (string)curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            throw new RuntimeException("Сеть недоступна: {$error} ({$path})");
        }
        if ($code >= 200 && $code < 300) {
            $data = json_decode($body, true);

            return is_array($data) ? $data : [];
        }
        if (($code === 429 || $code >= 500) && $attempt < 3) {
            sleep(2 * $attempt); // 2 с, затем 4 с
            continue;
        }

        $decoded = json_decode($body, true);
        $errCode = is_array($decoded) ? (string)($decoded['error_code'] ?? '') : '';
        if ($code === 401 || $errCode === 'INVALID_OAUTH_TOKEN') {
            throw new RuntimeException(
                "Токен не принят (HTTP {$code} {$errCode}) — он недействителен или истёк. "
                . 'Получите новый: local/webmaster/README.md, п. 1.'
            );
        }

        throw new RuntimeException(
            "HTTP {$code}" . ($errCode !== '' ? " {$errCode}" : '') . " ({$path})"
        );
    }
}

/** Домен из URL хоста: без схемы, порта и www. */
function hostDomain(array $host): string
{
    $url = (string)($host['unicode_host_url'] ?? $host['ascii_host_url'] ?? '');
    $name = parse_url($url, PHP_URL_HOST);
    if (!is_string($name) || $name === '') {
        return '';
    }
    $name = mb_strtolower($name, 'UTF-8');

    return preg_replace('/^www\./u', '', $name) ?? $name;
}

// --- сбор данных -----------------------------------------------------------

try {
    $user = apiGet('/user', $token);
    $userId = (int)($user['user_id'] ?? 0);
    if ($userId <= 0) {
        throw new RuntimeException('API не вернул user_id');
    }

    $hostsData = apiGet("/user/{$userId}/hosts", $token);
    $hosts = is_array($hostsData['hosts'] ?? null) ? $hostsData['hosts'] : [];

    $byDomain = [];   // domain => [ ['host_id','verified','url'], ... ]
    foreach ($hosts as $h) {
        $domain = hostDomain($h);
        if ($domain === '') {
            continue;
        }
        $byDomain[$domain][] = [
            'host_id'  => (string)($h['host_id'] ?? ''),
            'verified' => (bool)($h['verified'] ?? false),
            'url'      => (string)($h['unicode_host_url'] ?? $h['ascii_host_url'] ?? ''),
            'mirror'   => (string)($h['main_mirror']['host_id'] ?? ''),
        ];
    }

    $inWebmaster = [];
    $missing     = [];
    $notVerified = [];
    $duplicates  = [];

    foreach ($ourDomains as $d) {
        $domain = $d . '.' . APEX;
        if (!isset($byDomain[$domain])) {
            $missing[] = $domain;
            continue;
        }
        $variants = $byDomain[$domain];
        $inWebmaster[$domain] = [
            'verified' => (bool)array_filter(array_column($variants, 'verified')),
            'hosts'    => $variants,
        ];
        if (!$inWebmaster[$domain]['verified']) {
            $notVerified[] = $domain;
        }
        if (count($variants) > 1) {
            $duplicates[$domain] = array_column($variants, 'url');
        }
    }

    $extra = [];
    foreach ($byDomain as $domain => $variants) {
        if (!isset($ourSet[$domain])) {
            $extra[$domain] = array_column($variants, 'url');
        }
    }
    ksort($extra);

    // Владельцы — по флагу: +1 запрос на сайт.
    $owners = [];
    if ($wantOwners) {
        foreach ($inWebmaster as $domain => $info) {
            foreach ($info['hosts'] as $h) {
                try {
                    $o = apiGet("/user/{$userId}/hosts/" . rawurlencode($h['host_id']) . '/owners', $token);
                    $logins = array_values(array_filter(array_map(
                        static fn(array $u): string => (string)($u['user_login'] ?? ''),
                        is_array($o['users'] ?? null) ? $o['users'] : []
                    )));
                    $owners[$domain] = $logins;
                } catch (RuntimeException $e) {
                    $owners[$domain] = [];
                }
                usleep(150000);
            }
        }
        ksort($owners);
    }

    $report = [
        'generated_at'       => date('c'),
        'user_id'            => $userId,
        'hosts_total'        => count($hosts),
        'our_domains_total'  => count($ourDomains),
        'in_webmaster'       => $inWebmaster,
        'missing'            => $missing,
        'not_verified'       => $notVerified,
        'duplicates'         => $duplicates,
        'extra_hosts'        => $extra,
        'owners'             => $owners ?: null,
        'read_only'          => true,
    ];
} catch (RuntimeException $e) {
    fwrite(STDERR, 'Ошибка API: ' . $e->getMessage() . "\n");
    exit(3);
}

// --- отчёт -----------------------------------------------------------------

if (!is_dir($reportDir) && !mkdir($reportDir, 0775, true) && !is_dir($reportDir)) {
    fwrite(STDERR, "Не удалось создать папку отчётов: {$reportDir}\n");
    exit(3);
}
$json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
$stamp = date('Y-m-d_Hi');
file_put_contents($reportDir . '/audit-' . $stamp . '.json', $json . "\n");
file_put_contents($reportDir . '/latest.json', $json . "\n");

if ($jsonOnly) {
    echo $json, "\n";
    exit(0);
}

// --- сводка ----------------------------------------------------------------

$found = count($inWebmaster);
$verified = $found - count($notVerified);
$line = static function (string $label, string $value): void {
    printf("%-34s %s\n", $label . ':', $value);
};

echo "Яндекс Вебмастер, API v4 (только чтение)\n";
echo str_repeat('-', 72), "\n";
$line('Пользователь', 'user_id ' . $userId);
$line('Сайтов в аккаунте', (string)$report['hosts_total']);
$line('Поддоменов в карте проекта', (string)$report['our_domains_total']);
$line('Из них есть в Вебмастере', "{$found} (подтверждено {$verified})");
echo "\n";

if ($missing) {
    echo 'НЕТ В ВЕБМАСТЕРЕ (' . count($missing) . "):\n  " . implode(', ', $missing) . "\n\n";
}
if ($notVerified) {
    echo 'НЕ ПОДТВЕРЖДЕНЫ (' . count($notVerified) . "):\n  " . implode(', ', $notVerified) . "\n\n";
}
if ($duplicates) {
    echo 'НЕСКОЛЬКО ХОСТОВ НА ОДИН ДОМЕН (' . count($duplicates) . "):\n";
    foreach ($duplicates as $domain => $urls) {
        echo '  ', $domain, ': ', implode(', ', $urls), "\n";
    }
    echo "\n";
}
if ($extra) {
    echo 'В АККАУНТЕ, НО НЕ В КАРТЕ ПРОЕКТА (' . count($extra) . "):\n  " . implode(', ', array_keys($extra)) . "\n\n";
}
if ($wantOwners) {
    $without = array_keys(array_filter($owners, static fn(array $l): bool => $l === []));
    $line('Владельцы запрошены по', count($owners) . ' сайтам');
    if ($without) {
        echo '  без списка владельцев: ' . count($without) . "\n";
    }
    echo "\n";
}

echo 'Отчёт: local/webmaster/reports/audit-' . $stamp . ".json\n";
exit(0);
