<?php
/**
 * Контроль прайса Gardeck (Google Sheets) — HILST.
 *
 * Прайс всегда онлайн, об изменениях поставщик не уведомляет. Скрипт раз в сутки
 * забирает вкладки «Опоры»/«Опоры (копия)» лёгким CSV (gviz, ~20 КБ), сравнивает
 * с прошлым снимком и пишет письмо на content@latitudo.ru, если что-то поменялось.
 *
 * Запуск (крон, раз в сутки, 09:00):
 *     php local/tools/hilst_price_watch.php
 *
 * Служебные режимы:
 *     --dry               показать расхождения, не писать снимок и не слать письмо
 *     --baseline          записать текущее состояние как отправную точку (без письма)
 *     --install           создать почтовое событие HILST_PRICE_WATCH и шаблон письма
 *     --test-mail         отправить тестовое письмо
 *     --csv-dir=<dir>     читать CSV из папки (отладка без сети)
 *     --no-mail           не отправлять письмо (только лог и вывод)
 *     --state-dir=<dir>   где хранить снимок и лог (по умолчанию ~/price-watch)
 *
 * Что проверяет:
 *   - изменения цен в колонке «Розница»;
 *   - новые и исчезнувшие строки прайса;
 *   - расхождение между вкладками «Опоры» и «Опоры (копия)»;
 *   - изменение структуры листа (пропала колонка «Розница») — отдельное письмо;
 *   - недоступность прайса три запуска подряд — отдельное письмо.
 *
 * На сайте ничего не меняет: только читает прайс и уведомляет.
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
CModule::IncludeModule('main');

// CLI-php на проде живёт в UTC, а письма и лог читают люди в Москве
date_default_timezone_set('Europe/Moscow');

const HPW_SHEET_ID = '1SlyXhodZki71qmyxtCHEgVGDPtwmjEJ_kF1lYHeOeHc';
const HPW_TABS = ['Опоры', 'Опоры (копия)'];
const HPW_EVENT = 'HILST_PRICE_WATCH';
const HPW_EMAIL = 'content@latitudo.ru';
const HPW_SITE = 's1';
const HPW_TOLERANCE = 0.01;
const HPW_FAIL_LIMIT = 3;

$args = implode(' ', array_slice($argv, 1));
$dry = strpos($args, '--dry') !== false;
$baseline = strpos($args, '--baseline') !== false;
$install = strpos($args, '--install') !== false;
$testMail = strpos($args, '--test-mail') !== false;
$noMail = strpos($args, '--no-mail') !== false;

$csvDir = null;
if (preg_match('~--csv-dir=(\S+)~', $args, $m)) {
    $csvDir = rtrim($m[1], '/\\');
}

// снимок и лог держим ВНЕ www: DOCUMENT_ROOT = .../data/www/<сайт>
$stateDir = dirname(dirname($_SERVER['DOCUMENT_ROOT'])) . '/price-watch';
if (preg_match('~--state-dir=(\S+)~', $args, $m)) {
    $stateDir = rtrim($m[1], '/\\');
}
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0775, true);
}
$snapshotFile = $stateDir . '/hilst_last.json';
$logFile = $stateDir . '/watch.log';
$failFile = $stateDir . '/fail_count.txt';
$mapFile = __DIR__ . '/data/hilst_price_map.json';

function hpwLog($file, $msg)
{
    @file_put_contents($file, date('Y-m-d H:i:s') . ' ' . $msg . "\n", FILE_APPEND);
}

function hpwNorm($s)
{
    $s = str_replace(["\xc2\xa0", 'ё', 'Ё'], [' ', 'е', 'Е'], (string)$s);
    $s = preg_replace('~\s+~u', ' ', $s);
    return trim(mb_strtolower($s, 'UTF-8'));
}

/** Разбор CSV с учётом кавычек и переводов строк внутри ячеек. */
function hpwParseCsv($text)
{
    $rows = [];
    $row = [];
    $field = '';
    $inQuotes = false;
    $len = strlen($text);
    for ($i = 0; $i < $len; $i++) {
        $ch = $text[$i];
        if ($inQuotes) {
            if ($ch === '"') {
                if ($i + 1 < $len && $text[$i + 1] === '"') {
                    $field .= '"';
                    $i++;
                } else {
                    $inQuotes = false;
                }
            } else {
                $field .= $ch;
            }
        } elseif ($ch === '"') {
            $inQuotes = true;
        } elseif ($ch === ',') {
            $row[] = $field;
            $field = '';
        } elseif ($ch === "\n") {
            $row[] = $field;
            $rows[] = $row;
            $row = [];
            $field = '';
        } elseif ($ch !== "\r") {
            $field .= $ch;
        }
    }
    if ($field !== '' || $row) {
        $row[] = $field;
        $rows[] = $row;
    }
    return $rows;
}

function hpwHttp($url, &$error)
{
    $error = '';
    for ($try = 1; $try <= 3; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 40,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; latitudo-price-watch)',
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code === 200 && is_string($body) && strlen($body) > 500) {
            return $body;
        }
        $error = 'HTTP ' . $code . ($err ? ' ' . $err : '');
        sleep(2);
    }
    return null;
}

function hpwFetchTab($tab, $csvDir, &$error)
{
    $error = '';
    if ($csvDir) {
        $file = $csvDir . '/' . preg_replace('~[^\wА-Яа-яЁё ()\-]~u', '', $tab) . '.csv';
        if (!is_file($file)) {
            $error = 'нет файла ' . $file;
            return null;
        }
        return file_get_contents($file);
    }
    $url = 'https://docs.google.com/spreadsheets/d/' . HPW_SHEET_ID
        . '/gviz/tq?tqx=out:csv&sheet=' . rawurlencode($tab);
    return hpwHttp($url, $error);
}

/** Разбор вкладки: у каждой секции своя шапка, поэтому колонки определяем по каждой шапке. */
function hpwParseTab($text, &$structureOk, &$error)
{
    $structureOk = false;
    $error = '';
    $rows = hpwParseCsv($text);

    $nameIdx = $modelIdx = $packIdx = $dimsIdx = $priceIdx = null;
    $items = [];
    $section = '';
    $headersFound = 0;

    foreach ($rows as $r) {
        $norm = array_map('hpwNorm', $r);
        $isHeader = false;
        foreach ($norm as $cell) {
            if (mb_strpos($cell, 'розница') === 0) {
                $isHeader = true;
                break;
            }
        }
        if ($isHeader) {
            $headersFound++;
            $nameIdx = $modelIdx = $packIdx = $dimsIdx = $priceIdx = null;
            foreach ($norm as $idx => $cell) {
                if ($nameIdx === null && in_array($cell, ['наименование', 'тип', 'описание'], true)) {
                    $nameIdx = $idx;
                }
                if ($modelIdx === null && $cell === 'модель') {
                    $modelIdx = $idx;
                }
                if ($packIdx === null && mb_strpos($cell, 'в упаковке') !== false) {
                    $packIdx = $idx;
                }
                if ($dimsIdx === null && (mb_strpos($cell, 'размер') === 0 || mb_strpos($cell, 'внешние габариты') === 0)) {
                    $dimsIdx = $idx;
                }
                if ($priceIdx === null && mb_strpos($cell, 'розница') === 0) {
                    $priceIdx = $idx;
                }
            }
            continue;
        }

        if ($nameIdx === null || $priceIdx === null) {
            // шапки ещё не было — запоминаем заголовок секции
            foreach (array_slice($r, 0, 3) as $cell) {
                $cand = trim((string)$cell);
                if ($cand !== '' && mb_strlen($cand) > 10) {
                    $section = $cand;
                    break;
                }
            }
            continue;
        }

        $name = trim((string)($r[$nameIdx] ?? ''));
        $priceRaw = trim((string)($r[$priceIdx] ?? ''));
        if ($name === '' || $priceRaw === '') {
            continue;
        }

        $price = null;
        if (preg_match('~(\d[\d\s\xa0]*)(?:[.,](\d+))?~u', $priceRaw, $pm)) {
            $price = (float)str_replace([' ', "\xc2\xa0"], '', $pm[1]);
            if (!empty($pm[2])) {
                $price += (float)('0.' . $pm[2]);
            }
        }
        if ($price === null) {
            continue;
        }

        $model = $modelIdx !== null ? trim((string)($r[$modelIdx] ?? '')) : '';
        $pack = $packIdx !== null ? trim((string)($r[$packIdx] ?? '')) : '';
        $dims = $dimsIdx !== null ? trim((string)($r[$dimsIdx] ?? '')) : '';

        $key = md5(hpwNorm($name) . '|' . hpwNorm($model) . '|' . hpwNorm($pack));
        $items[$key] = [
            'name' => $name,
            'model' => $model,
            'pack' => $pack,
            'dims' => $dims,
            'price' => $price,
            'section' => $section,
        ];
    }

    if (!$headersFound) {
        $error = 'не найдена ни одна шапка с колонкой «Розница»';
        return [];
    }
    if (!$items) {
        $error = 'шапки найдены, но строк с ценой нет';
        return [];
    }
    $structureOk = true;
    return $items;
}

function hpwMoney($v)
{
    return number_format((float)$v, 0, ',', ' ') . ' ₽';
}

// ---------- установка почтового события ----------
if ($install) {
    if (!CEventType::GetList(['TYPE_ID' => HPW_EVENT])->Fetch()) {
        (new CEventType)->Add([
            'LID' => 'ru',
            'EVENT_NAME' => HPW_EVENT,
            'NAME' => 'Прайс поставщика изменился',
            'DESCRIPTION' => "#SUBJECT# — тема письма\n#TEXT# — html-тело письма",
        ]);
        echo "event type added\n";
    }
    if (!CEventMessage::GetList($o = 'ID', $b = 'asc', ['EVENT_NAME' => HPW_EVENT])->Fetch()) {
        (new CEventMessage)->Add([
            'EVENT_NAME' => HPW_EVENT,
            'LID' => HPW_SITE,
            'EMAIL_FROM' => '#DEFAULT_EMAIL_FROM#',
            'EMAIL_TO' => HPW_EMAIL,
            'SUBJECT' => '#SUBJECT#',
            'MESSAGE' => '#TEXT#',
            'BODY_TYPE' => 'html',
            'ACTIVE' => 'Y',
        ]);
        echo "mail template added\n";
    }
    exit(0);
}

// ---------- загрузка прайса ----------
$snapshot = is_file($snapshotFile) ? json_decode((string)file_get_contents($snapshotFile), true) : [];
$now = ['meta' => ['updated' => date('c'), 'tabs' => []], 'tabs' => []];

$errors = [];
$structureErrors = [];
foreach (HPW_TABS as $tab) {
    $text = hpwFetchTab($tab, $csvDir, $err);
    if ($text === null) {
        $errors[] = $tab . ': ' . $err;
        continue;
    }
    $ok = false;
    $items = hpwParseTab($text, $ok, $perr);
    if (!$ok) {
        $structureErrors[] = $tab . ': ' . $perr;
        continue;
    }
    $now['tabs'][$tab] = $items;
    $now['meta']['tabs'][$tab] = count($items);
}

$fails = is_file($failFile) ? (int)file_get_contents($failFile) : 0;
if ($errors || $structureErrors) {
    $fails++;
    file_put_contents($failFile, (string)$fails);
    hpwLog($logFile, 'ERROR ' . implode('; ', array_merge($errors, $structureErrors)) . ' (подряд: ' . $fails . ')');
} else {
    file_put_contents($failFile, '0');
    $fails = 0;
}

// первый запуск без снимка — просто запоминаем состояние
if (!$snapshot && !$testMail) {
    file_put_contents($snapshotFile, json_encode($now, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    hpwLog($logFile, 'BASELINE создан, позиций: ' . array_sum($now['meta']['tabs']));
    echo "baseline created: " . array_sum($now['meta']['tabs']) . " позиций\n";
    exit(0);
}

if ($baseline) {
    file_put_contents($snapshotFile, json_encode($now, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    hpwLog($logFile, 'BASELINE обновлён, позиций: ' . array_sum($now['meta']['tabs']));
    echo "baseline updated: " . array_sum($now['meta']['tabs']) . " позиций\n";
    exit(0);
}

$hasChanges = false;
$html = [];

if ($structureErrors) {
    $hasChanges = true;
    $html[] = '<h2 style="color:#9C2C1E;margin:0 0 8px">Структура прайса изменилась</h2>'
        . '<p>' . htmlspecialchars(implode('; ', $structureErrors), ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p>Проверьте, не переименовали ли вкладку или колонку «Розница».</p>';
}

if ($errors && $fails >= HPW_FAIL_LIMIT) {
    $hasChanges = true;
    $html[] = '<h2 style="color:#9C2C1E;margin:0 0 8px">Прайс недоступен</h2>'
        . '<p>' . htmlspecialchars(implode('; ', $errors), ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p>Подряд неудачных попыток: ' . $fails . '.</p>';
}

$map = [];
if (is_file($mapFile)) {
    foreach ((array)json_decode((string)file_get_contents($mapFile), true) as $row) {
        $map[hpwNorm($row['name'])] = $row;
    }
}

$base = $snapshot['tabs'] ?? [];
$tabDiff = [];
foreach ($now['tabs'] as $tab => $items) {
    $old = $base[$tab] ?? [];
    if (!$old) {
        continue;
    }

    $changed = $added = $removed = [];
    foreach ($items as $key => $it) {
        if (!isset($old[$key])) {
            $added[] = $it;
            continue;
        }
        $before = $old[$key]['price'];
        $after = $it['price'];
        if ($before === null || $after === null || abs($after - $before) <= HPW_TOLERANCE) {
            continue;
        }
        $changed[] = ['item' => $it, 'before' => $before, 'after' => $after, 'mapped' => $map[hpwNorm($it['name'])] ?? null];
    }
    foreach ($old as $key => $it) {
        if (!isset($items[$key])) {
            $removed[] = $it;
        }
    }
    if ($changed || $added || $removed) {
        $hasChanges = true;
        $tabDiff[$tab] = ['changed' => $changed, 'added' => $added, 'removed' => $removed];
    }
}

// расхождение между вкладками
$t1 = $now['tabs'][HPW_TABS[0]] ?? [];
$t2 = $now['tabs'][HPW_TABS[1]] ?? [];
$tabMismatch = [];
foreach ($t1 as $key => $it) {
    if (isset($t2[$key]) && $it['price'] !== null && $t2[$key]['price'] !== null
        && abs($it['price'] - $t2[$key]['price']) > HPW_TOLERANCE) {
        $tabMismatch[] = $it['name'] . ' — «Опоры» ' . hpwMoney($it['price']) . ', «Опоры (копия)» ' . hpwMoney($t2[$key]['price']);
    }
}

foreach ($tabDiff as $tab => $diff) {
    $html[] = '<h3 style="margin:18px 0 6px">' . htmlspecialchars($tab, ENT_QUOTES, 'UTF-8') . '</h3>';
    if ($diff['changed']) {
        $html[] = '<p style="margin:8px 0 4px"><b>Изменилась цена — ' . count($diff['changed']) . '</b></p>';
        $html[] = '<table cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px">'
            . '<tr style="background:#EEF3F7"><th align="left">Позиция</th><th align="right">Было</th><th align="right">Стало</th>'
            . '<th align="right">Δ</th><th align="right">Δ%</th><th align="left">Наш товар</th></tr>';
        foreach ($diff['changed'] as $c) {
            $d = $c['after'] - $c['before'];
            $pct = $c['before'] ? round($d / $c['before'] * 100, 1) : 0;
            $color = $d > 0 ? '#9C2C1E' : '#2F6F4E';
            $link = $c['mapped']
                ? '<a href="' . htmlspecialchars($c['mapped']['url'], ENT_QUOTES, 'UTF-8') . '">есть на сайте</a>'
                : '<span style="color:#9C2C1E">нет в сопоставлении</span>';
            $html[] = '<tr style="border-top:1px solid #E3E8ED">'
                . '<td>' . htmlspecialchars($c['item']['name'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td align="right">' . hpwMoney($c['before']) . '</td>'
                . '<td align="right"><b>' . hpwMoney($c['after']) . '</b></td>'
                . '<td align="right" style="color:' . $color . '">' . ($d > 0 ? '+' : '') . hpwMoney($d) . '</td>'
                . '<td align="right" style="color:' . $color . '">' . ($d > 0 ? '+' : '') . str_replace('.', ',', (string)$pct) . '%</td>'
                . '<td>' . $link . '</td></tr>';
        }
        $html[] = '</table>';
    }
    if ($diff['added']) {
        $html[] = '<p style="margin:12px 0 4px"><b>Новые строки — ' . count($diff['added']) . '</b> (на сайте пока нет)</p><ul style="margin:4px 0 0 18px;padding:0">';
        foreach ($diff['added'] as $a) {
            $html[] = '<li>' . htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8') . ' — ' . hpwMoney($a['price']) . '</li>';
        }
        $html[] = '</ul>';
    }
    if ($diff['removed']) {
        $html[] = '<p style="margin:12px 0 4px"><b>Пропали из прайса — ' . count($diff['removed']) . '</b></p><ul style="margin:4px 0 0 18px;padding:0">';
        foreach ($diff['removed'] as $a) {
            $html[] = '<li>' . htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8') . '</li>';
        }
        $html[] = '</ul>';
    }
}

if ($tabMismatch) {
    $html[] = '<p style="margin:16px 0 4px"><b>Вкладки расходятся между собой — ' . count($tabMismatch) . '</b></p><ul style="margin:4px 0 0 18px;padding:0">';
    foreach ($tabMismatch as $line) {
        $html[] = '<li>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    $html[] = '</ul>';
}

$subject = 'Латитудо: прайс HILST изменился (' . date('d.m.Y') . ')';
if (!$hasChanges && $testMail) {
    $subject = 'Латитудо: тест письма о прайсе HILST';
    $html[] = '<p>Это тестовое письмо. В рабочем режиме здесь будет список изменений прайса.</p>';
}

if (!$hasChanges && !$testMail) {
    hpwLog($logFile, 'OK без изменений (позиций: ' . array_sum($now['meta']['tabs']) . ')');
    echo "no changes\n";
    exit(0);
}

$body = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1F2933">'
    . '<p style="margin:0 0 4px">Прайс Gardeck, вкладки «Опоры» и «Опоры (копия)». Сверка ' . date('d.m.Y H:i') . '.</p>'
    . '<p style="margin:0 0 12px;color:#52606D;font-size:13px">Проверено позиций: ' . array_sum($now['meta']['tabs']) . '.</p>'
    . implode("\n", $html)
    . '<p style="margin:18px 0 0;color:#52606D;font-size:12px">Источник: '
    . '<a href="https://docs.google.com/spreadsheets/d/' . HPW_SHEET_ID . '/edit">прайс-лист Gardeck</a>. '
    . 'Письмо отправлено автоматически, скрипт local/tools/hilst_price_watch.php.</p></div>';

if ($dry || $noMail) {
    echo strip_tags(str_replace(['</tr>', '</p>', '</li>', '</h3>'], "\n", $body));
    echo "\n[dry] письмо не отправлено, снимок не обновлён\n";
    exit(0);
}

$sent = CEvent::Send(HPW_EVENT, HPW_SITE, ['SUBJECT' => $subject, 'TEXT' => $body], 'N');
if (!$sent) {
    // письмо не ушло — снимок не двигаем, чтобы изменения не потерялись
    hpwLog($logFile, 'MAIL FAIL ' . $subject);
    echo "mail FAILED, снимок не обновлён\n";
    exit(1);
}
hpwLog($logFile, 'MAIL ' . $subject);
file_put_contents($snapshotFile, json_encode($now, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo "mail sent: $subject\n";
