<?php
declare(strict_types=1);

/**
 * Разбор проблем поддоменов latitudo.ru и easydecking.ru по Яндекс Вебмастеру (API v4).
 *
 * Для каждого хоста из аккаунта берёт:
 *   - summary     — ИКС, страниц в поиске, исключённых страниц, счётчики проблем;
 *   - diagnostics — проблемы сайта (state = PRESENT);
 *   - sitemaps    — принятые файлы, ошибки в них.
 * Собирает сводку по семействам доменов, по типам проблем и по хостам.
 *
 * API только читает: ничего в Вебмастере не меняется.
 *
 * Запуск:
 *   C:\OSPanel\modules\PHP-8.2\php.exe local\tools\webmaster_problems.php
 *   ... --limit=5   — только первые 5 хостов (проверка)
 *   ... --json      — только JSON, без сводки и Markdown
 *
 * Токен: local/webmaster/token.txt (как получить — local/webmaster/README.md).
 * Коды возврата: 0 — ок, 2 — нет токена, 3 — ошибка API.
 */

const API_BASE = 'https://api.webmaster.yandex.net/v4';
const FAMILIES = ['latitudo.ru', 'easydecking.ru'];

/** Русские подписи к кодам проблем Вебмастера. */
const PROBLEM_LABELS = [
    'CONNECT_FAILED'                    => 'Роботы не смогли посетить сайт',
    'DISALLOWED_IN_ROBOTS'              => 'Сайт закрыт от индексирования в robots.txt',
    'DNS_ERROR'                         => 'Ошибка DNS',
    'MAIN_PAGE_ERROR'                   => 'Главная страница возвращает ошибку',
    'THREATS'                           => 'Нарушения или проблемы с безопасностью',
    'INSIGNIFICANT_CGI_PARAMETER'       => 'Страницы с GET-параметрами дублируют основные',
    'SLOW_AVG_RESPONSE_TIME'            => 'Долгий ответ сервера',
    'SSL_CERTIFICATE_ERROR'             => 'Некорректная настройка SSL-сертификата',
    'URL_ALERT_4XX'                     => 'Некоторые страницы отвечают 4xx',
    'URL_ALERT_5XX'                     => 'Некоторые страницы отвечают 5xx',
    'DISALLOWED_URLS_ALERT'             => 'Полезные страницы закрыты от индексирования',
    'DOCUMENTS_MISSING_DESCRIPTION'     => 'На многих страницах отсутствует Description',
    'DOCUMENTS_MISSING_TITLE'           => 'На многих страницах отсутствует title',
    'DUPLICATE_CONTENT_ATTRS'           => 'Одинаковые title и Description на страницах',
    'DUPLICATE_PAGES'                   => 'Страницы с одинаковым контентом',
    'ERROR_IN_ROBOTS_TXT'               => 'Ошибки в robots.txt',
    'ERRORS_IN_SITEMAPS'                => 'Ошибки в файлах Sitemap',
    'FAVICON_ERROR'                     => 'Недоступен файл favicon',
    'MAIN_MIRROR_IS_NOT_HTTPS'          => 'Сайт не использует HTTPS',
    'MAIN_PAGE_REDIRECTS'               => 'Главная страница перенаправляет на другой сайт',
    'NO_METRIKA_COUNTER_BINDING'        => 'К сайту не привязан счётчик Яндекс.Метрики',
    'NO_METRIKA_COUNTER_CRAWL_ENABLED'  => 'Не включён обход по счётчикам Метрики',
    'NO_ROBOTS_TXT'                     => 'Не найден robots.txt',
    'NO_SITEMAPS'                       => 'Нет файлов Sitemap',
    'NO_SITEMAP_MODIFICATIONS'          => 'Файлы Sitemap давно не обновлялись',
    'NON_WORKING_VIDEO'                 => 'Робот не смог проиндексировать видео',
    'SOFT_404'                          => 'Некорректно настроено отображение несуществующих страниц',
    'TOO_MANY_DOMAINS_ON_SEARCH'        => 'В поиске найдены поддомены сайта',
    'VIDEOHOST_OFFER_FAILED'            => 'Соглашение для видео отклонено',
    'VIDEOHOST_OFFER_IS_NEEDED'         => 'Нет пользовательского соглашения для видео',
    'VIDEOHOST_OFFER_NEED_PAPER'        => 'Нужно специальное соглашение для видео',
    'BIG_FAVICON_ABSENT'                => 'Нет крупного favicon (SVG или 120×120)',
    'FAVICON_PROBLEM'                   => 'Робот не смог загрузить favicon',
    'NO_METRIKA_COUNTER'                => 'Ошибка счётчика Яндекс.Метрики',
    'NO_REGIONS'                        => 'Не задана региональная принадлежность',
    'NOT_IN_SPRAV'                      => 'Сайт не зарегистрирован в Яндекс.Справочнике',
    'NOT_MOBILE_FRIENDLY'               => 'Сайт не оптимизирован для мобильных',
    'VYGODA_POSSIBLE_ACTIVATION'        => 'Не подключена Яндекс.Выгода',
];

const SEVERITY_ORDER = ['FATAL' => 4, 'CRITICAL' => 3, 'POSSIBLE_PROBLEM' => 2, 'RECOMMENDATION' => 1];
const SEVERITY_TITLES = [
    'FATAL'            => 'ФАТАЛЬНЫЕ',
    'CRITICAL'         => 'КРИТИЧНЫЕ',
    'POSSIBLE_PROBLEM' => 'ВОЗМОЖНЫЕ ПРОБЛЕМЫ',
    'RECOMMENDATION'   => 'РЕКОМЕНДАЦИИ',
];

/** Ошибка API с кодом из ответа. */
final class ApiError extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = '',
        public readonly int $httpCode = 0
    ) {
        parent::__construct($message);
    }
}

$root = str_replace('\\', '/', dirname(__DIR__)); // local/
$tokenFile = $root . '/webmaster/token.txt';
$reportDir = $root . '/webmaster/reports';

$opts = $argv ?? [];
$jsonOnly = in_array('--json', $opts, true);
$limit = null;
foreach ($opts as $o) {
    if (preg_match('/^--limit=(\d+)$/', (string)$o, $m)) {
        $limit = (int)$m[1];
    }
}

// --- токен -----------------------------------------------------------------

if (!is_file($tokenFile)) {
    fwrite(STDERR, "Нет файла с токеном: {$tokenFile}\nКак получить — local/webmaster/README.md\n");
    exit(2);
}
$token = trim((string)preg_replace('/\s+/u', '', (string)file_get_contents($tokenFile)));
if ($token === '') {
    fwrite(STDERR, "Файл токена пуст: {$tokenFile}\n");
    exit(2);
}

// --- HTTP ------------------------------------------------------------------

/** GET к API. Повторяет 429/5xx до трёх попыток. */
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
            CURLOPT_TIMEOUT        => 40,
        ]);
        $body  = (string)curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            if ($attempt < 3) {
                sleep($attempt);
                continue;
            }
            throw new ApiError("Сеть недоступна: {$error} ({$path})");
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
            throw new ApiError('Токен не принят — он недействителен или истёк. Получите новый (README, п. 1).', $errCode, $code);
        }

        throw new ApiError("HTTP {$code}" . ($errCode !== '' ? " {$errCode}" : '') . " ({$path})", $errCode, $code);
    }
}

/** Домен из хоста: без схемы, порта и www. */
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

/** Семейство домена (latitudo.ru / easydecking.ru) или null. */
function familyOf(string $domain): ?string
{
    foreach (FAMILIES as $f) {
        if ($domain === $f || str_ends_with($domain, '.' . $f)) {
            return $f;
        }
    }

    return null;
}

/** Все sitemap-файлы хоста, включая дочерние (ширина в ширину). */
function fetchSitemaps(string $base, string $token): array
{
    $all = [];
    $queue = [null];
    $seen = [];
    while ($queue) {
        $parent = array_shift($queue);
        $from = null;
        for ($page = 0; $page < 20; $page++) {
            $path = $base . '/sitemaps?limit=100';
            if ($parent !== null) {
                $path .= '&parent_id=' . rawurlencode((string)$parent);
            }
            if ($from !== null) {
                $path .= '&from=' . rawurlencode($from);
            }
            $data = apiGet($path, $token);
            $items = is_array($data['sitemaps'] ?? null) ? $data['sitemaps'] : [];
            foreach ($items as $s) {
                $all[] = $s;
                $sid = (string)($s['sitemap_id'] ?? '');
                if (!empty($s['children_count']) && $sid !== '' && !isset($seen[$sid])) {
                    $seen[$sid] = true;
                    $queue[] = $sid;
                }
            }
            if (count($items) < 100) {
                break;
            }
            $last = (string)($items[count($items) - 1]['sitemap_id'] ?? '');
            if ($last === '' || $last === $from) {
                break;
            }
            $from = $last;
        }
    }

    return $all;
}

// --- сбор ------------------------------------------------------------------

try {
    $user = apiGet('/user', $token);
    $userId = (int)($user['user_id'] ?? 0);
    if ($userId <= 0) {
        throw new ApiError('API не вернул user_id');
    }

    $hostsData = apiGet("/user/{$userId}/hosts", $token);
    $allHosts = is_array($hostsData['hosts'] ?? null) ? $hostsData['hosts'] : [];

    $targets = [];
    foreach ($allHosts as $h) {
        $domain = hostDomain($h);
        $family = familyOf($domain);
        if ($family === null) {
            continue;
        }
        $targets[] = [
            'host_id'  => (string)($h['host_id'] ?? ''),
            'domain'   => $domain,
            'family'   => $family,
            'verified' => (bool)($h['verified'] ?? false),
            'url'      => (string)($h['unicode_host_url'] ?? $h['ascii_host_url'] ?? ''),
        ];
    }
    usort($targets, static function (array $a, array $b): int {
        return [$a['family'], $a['domain'], $a['url']] <=> [$b['family'], $b['domain'], $b['url']];
    });
    if ($limit !== null) {
        $targets = array_slice($targets, 0, max(1, $limit));
    }

    $results = [];
    foreach ($targets as $i => $t) {
        $base = "/user/{$userId}/hosts/" . rawurlencode($t['host_id']);
        $rec = $t + ['summary' => null, 'problems' => [], 'sitemaps' => null, 'errors' => []];

        try {
            $rec['summary'] = apiGet($base . '/summary', $token);
        } catch (ApiError $e) {
            $rec['errors'][] = 'summary: ' . ($e->errorCode !== '' ? $e->errorCode : $e->getMessage());
        }
        try {
            $diag = apiGet($base . '/diagnostics', $token);
            $problems = is_array($diag['problems'] ?? null) ? $diag['problems'] : [];
            foreach ($problems as $code => $p) {
                if (!is_array($p)) {
                    continue;
                }
                if (($p['state'] ?? '') !== 'PRESENT') {
                    continue;
                }
                $rec['problems'][(string)$code] = [
                    'severity' => (string)($p['severity'] ?? ''),
                    'last_state_update' => (string)($p['last_state_update'] ?? ''),
                ];
            }
        } catch (ApiError $e) {
            $rec['errors'][] = 'diagnostics: ' . ($e->errorCode !== '' ? $e->errorCode : $e->getMessage());
        }
        try {
            $sitemaps = fetchSitemaps($base, $token);
            $errors = 0;
            $urls = 0;
            $errorUrls = [];
            foreach ($sitemaps as $s) {
                $e = (int)($s['errors_count'] ?? 0);
                $errors += $e;
                $urls += (int)($s['urls_count'] ?? 0);
                if ($e > 0) {
                    $errorUrls[] = [
                        'url' => (string)($s['sitemap_url'] ?? ''),
                        'errors' => $e,
                    ];
                }
            }
            $rec['sitemaps'] = [
                'count' => count($sitemaps),
                'errors_total' => $errors,
                'urls_total' => $urls,
                'error_urls' => $errorUrls,
            ];
        } catch (ApiError $e) {
            $rec['errors'][] = 'sitemaps: ' . ($e->errorCode !== '' ? $e->errorCode : $e->getMessage());
        }

        $results[] = $rec;
        if (!$jsonOnly && ($i + 1) % 20 === 0) {
            fwrite(STDERR, sprintf("... %d/%d\n", $i + 1, count($targets)));
        }
        usleep(120000); // ~8 запросов в секунду на один поток
    }
} catch (ApiError $e) {
    fwrite(STDERR, 'Ошибка API: ' . $e->getMessage() . "\n");
    exit(3);
}

// --- сводки ----------------------------------------------------------------

$agg = [
    'families' => [],
    'problems' => [],   // code => ['severity'=>..., 'hosts'=>[domain...]]
    'zero_search' => [],
    'sitemap_errors' => [],
    'top_excluded' => [],
    'errors' => [],
];

foreach (FAMILIES as $f) {
    $agg['families'][$f] = [
        'hosts' => 0,
        'with_fatal_or_critical' => 0,
        'zero_search' => 0,
        'sitemap_error_hosts' => 0,
        'errors' => 0,
    ];
}

foreach ($results as $r) {
    $fam = $agg['families'][$r['family']];
    $agg['families'][$r['family']]['hosts']++;

    $hasFatal = false;
    foreach ($r['problems'] as $code => $p) {
        $sev = $p['severity'];
        if (isset(SEVERITY_ORDER[$sev]) && SEVERITY_ORDER[$sev] >= SEVERITY_ORDER['CRITICAL']) {
            $hasFatal = true;
        }
        if (!isset($agg['problems'][$code])) {
            $agg['problems'][$code] = ['severity' => $sev, 'hosts' => []];
        }
        $agg['problems'][$code]['hosts'][] = $r['domain'];
    }
    if ($hasFatal) {
        $agg['families'][$r['family']]['with_fatal_or_critical']++;
    }

    $searchable = (int)($r['summary']['searchable_pages_count'] ?? 0);
    $excluded = (int)($r['summary']['excluded_pages_count'] ?? 0);
    if ($r['summary'] !== null && $searchable === 0) {
        $agg['zero_search'][] = $r['domain'];
        $agg['families'][$r['family']]['zero_search']++;
    }
    if (($r['sitemaps']['errors_total'] ?? 0) > 0) {
        $errFiles = [];
        foreach ($r['sitemaps']['error_urls'] ?? [] as $eu) {
            $path = parse_url($eu['url'], PHP_URL_PATH);
            $name = is_string($path) ? basename($path) : $eu['url'];
            $errFiles[] = $name . '(' . $eu['errors'] . ')';
        }
        $agg['sitemap_errors'][] = $r['domain'] . ' (' . $r['sitemaps']['errors_total']
            . ' ош.' . ($errFiles ? ': ' . implode(', ', array_slice($errFiles, 0, 5)) : '') . ')';
        $agg['families'][$r['family']]['sitemap_error_hosts']++;
    }
    if ($excluded > 0) {
        $total = $searchable + $excluded;
        $agg['top_excluded'][] = [
            'domain' => $r['domain'],
            'searchable' => $searchable,
            'excluded' => $excluded,
            'ratio' => $total > 0 ? $excluded / $total : 0.0,
        ];
    }
    if ($r['errors']) {
        $agg['errors'][$r['domain']] = $r['errors'];
        $agg['families'][$r['family']]['errors']++;
    }
}
usort($agg['top_excluded'], static fn(array $a, array $b): int => $b['ratio'] <=> $a['ratio']);
$agg['top_excluded'] = array_slice($agg['top_excluded'], 0, 10);
$agg['zero_search'] = array_values(array_unique($agg['zero_search']));

$problems = $agg['problems'];
uksort($problems, static function (string $a, string $b) use ($problems): int {
    $sa = SEVERITY_ORDER[$problems[$a]['severity']] ?? 0;
    $sb = SEVERITY_ORDER[$problems[$b]['severity']] ?? 0;

    return [$sb, count($problems[$b]['hosts'])] <=> [$sa, count($problems[$a]['hosts'])];
});
$agg['problems'] = $problems;

$report = [
    'generated_at' => date('c'),
    'user_id' => $userId,
    'families' => FAMILIES,
    'hosts_total' => count($results),
    'results' => $results,
    'aggregates' => $agg,
];

// --- отчёты ----------------------------------------------------------------

if (!is_dir($reportDir) && !mkdir($reportDir, 0775, true) && !is_dir($reportDir)) {
    fwrite(STDERR, "Не удалось создать папку отчётов: {$reportDir}\n");
    exit(3);
}
$json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
file_put_contents($reportDir . '/problems-latest.json', $json . "\n");

if ($jsonOnly) {
    echo $json, "\n";
    exit(0);
}

/** Собрать Markdown-отчёт. */
function buildMarkdown(array $report): string
{
    $md = "# Проблемы поддоменов по данным Яндекс Вебмастера\n\n";
    $md .= '- Сформировано: ' . $report['generated_at'] . "\n";
    $md .= '- Хостов проверено: ' . $report['hosts_total'] . "\n\n";

    $md .= "## По семействам\n\n";
    $md .= "| Семейство | Хостов | С фатальными/критичными | Нет страниц в поиске | Sitemap с ошибками | Ошибки запросов |\n";
    $md .= "|---|---:|---:|---:|---:|---:|\n";
    foreach ($report['aggregates']['families'] as $fam => $a) {
        $md .= "| {$fam} | {$a['hosts']} | {$a['with_fatal_or_critical']} | {$a['zero_search']} | {$a['sitemap_error_hosts']} | {$a['errors']} |\n";
    }

    $md .= "\n## Проблемы по типам\n\n";
    $problems = $report['aggregates']['problems'];
    uksort($problems, static function (string $a, string $b) use ($problems): int {
        $sa = SEVERITY_ORDER[$problems[$a]['severity']] ?? 0;
        $sb = SEVERITY_ORDER[$problems[$b]['severity']] ?? 0;
        return [$sb, count($problems[$b]['hosts'])] <=> [$sa, count($problems[$a]['hosts'])];
    });
    if (!$problems) {
        $md .= "Активных проблем диагностики нет.\n";
    } else {
        $md .= "| Важность | Код | Что значит | Хостов |\n|---|---|---|---:|\n";
        foreach ($problems as $code => $p) {
            $label = PROBLEM_LABELS[$code] ?? '';
            $md .= '| ' . $p['severity'] . ' | `' . $code . '` | ' . $label . ' | ' . count($p['hosts']) . " |\n";
        }
        $md .= "\n### Где какие проблемы\n\n";
        foreach ($problems as $code => $p) {
            $hosts = array_values(array_unique($p['hosts']));
            $md .= '- **' . $code . '** (' . $p['severity'] . ', ' . count($hosts) . '): ' . implode(', ', $hosts) . "\n";
        }
    }

    $md .= "\n## Нет страниц в поиске (searchable_pages_count = 0)\n\n";
    $md .= $report['aggregates']['zero_search'] ? implode(', ', $report['aggregates']['zero_search']) . "\n" : "—\n";

    $md .= "\n## Sitemap с ошибками\n\n";
    $md .= $report['aggregates']['sitemap_errors'] ? implode(', ', $report['aggregates']['sitemap_errors']) . "\n" : "—\n";

    $md .= "\n## Хосты с наибольшей долей исключённых страниц\n\n";
    if ($report['aggregates']['top_excluded']) {
        $md .= "| Хост | В поиске | Исключено | Доля исключённых |\n|---|---:|---:|---:|\n";
        foreach ($report['aggregates']['top_excluded'] as $e) {
            $md .= sprintf("| %s | %d | %d | %.0f%% |\n", $e['domain'], $e['searchable'], $e['excluded'], $e['ratio'] * 100);
        }
    } else {
        $md .= "Исключённых страниц нет.\n";
    }

    if ($report['aggregates']['errors']) {
        $md .= "\n## Ошибки запросов по хостам\n\n";
        foreach ($report['aggregates']['errors'] as $domain => $errs) {
            $md .= '- ' . $domain . ': ' . implode('; ', $errs) . "\n";
        }
    }

    return $md;
}

$stamp = date('Y-m-d_Hi');
file_put_contents($reportDir . '/problems-' . $stamp . '.json', $json . "\n");
$md = buildMarkdown($report);
file_put_contents($reportDir . '/problems-' . $stamp . '.md', $md);
file_put_contents($reportDir . '/problems-latest.md', $md);

// --- консоль ---------------------------------------------------------------

echo "Проблемы поддоменов по Яндекс Вебмастеру (API v4, только чтение)\n";
echo str_repeat('-', 72), "\n";
foreach ($report['aggregates']['families'] as $fam => $a) {
    printf(
        "%-16s хостов %3d · фат./крит. %2d · без страниц в поиске %2d · sitemap с ошибками %2d\n",
        $fam, $a['hosts'], $a['with_fatal_or_critical'], $a['zero_search'], $a['sitemap_error_hosts']
    );
}
echo "\nПРОБЛЕМЫ ПО ТИПАМ (по важности):\n";
if (!$report['aggregates']['problems']) {
    echo "  активных проблем диагностики нет\n";
}
foreach ($problems as $code => $p) {
    printf(
        "  [%-15s] %-35s %3d хост(ов) — %s\n",
        $p['severity'], $code, count(array_unique($p['hosts'])), PROBLEM_LABELS[$code] ?? ''
    );
}
echo "\nОтчёт: local/webmaster/reports/problems-{$stamp}.md\n";
echo "JSON:  local/webmaster/reports/problems-{$stamp}.json\n";
exit(0);
