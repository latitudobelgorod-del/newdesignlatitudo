<?php
/**
 * SEO-правки по итогам аудита 28.12.2026:
 *   1) раздел 98 «Террасная доска (декинг) из ДПК»: чип Bruggan в верхних тегах
 *      (UF_EDITOR3_TOP_DEFAULT) вёл на старый адрес посадочной
 *      /catalog/terrasnaya-doska-iz-dpk/terrasnaya-doska-dpk-bruggan/ (301),
 *      меняем на раздел бренда /catalog/terrasnaya-doska-iz-dpk/terrasnaya-doska-bruggan/;
 *   2) раздел проектов 350 «Перголы»: H1 совпадал с разделом каталога «Перголы» —
 *      задаём SECTION_PAGE_TITLE «Перголы: реализованные проекты» (у остальных
 *      разделов проектов свои SECTION_PAGE_TITLE уже есть).
 *
 *   php local/tools/nd_seo_fixes_20261228.php            — показать, что поменяется
 *   php local/tools/nd_seo_fixes_20261228.php --apply    — записать (бэкап ~/nd_seo_fixes_20261228_backup_<время>.json)
 *   php local/tools/nd_seo_fixes_20261228.php rollback <бэкап>
 */
$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
\Bitrix\Main\Loader::includeModule('iblock');

$home = getenv('HOME') ?: getenv('USERPROFILE') ?: sys_get_temp_dir();

const ND_SECTION_TERRACE = 98;
const ND_SECTION_PROJECT_PERGOLY = 350;
const ND_IBLOCK_PROJECTS = 18;
const ND_OLD_BRUGGAN = '/catalog/terrasnaya-doska-iz-dpk/terrasnaya-doska-dpk-bruggan/';
const ND_NEW_BRUGGAN = '/catalog/terrasnaya-doska-iz-dpk/terrasnaya-doska-bruggan/';
const ND_PERGOLY_H1 = 'Перголы: реализованные проекты';

function ndSeoClearCache(): void
{
    $cache = \Bitrix\Main\Application::getInstance()->getTaggedCache();
    foreach (['iblock_id_19', 'iblock_id_18', 'iblock_section_98', 'iblock_section_350'] as $tag) {
        $cache->clearByTag($tag);
    }
}

function ndSeoGetUf98(): string
{
    $rs = CIBlockSection::GetList([], ['ID' => ND_SECTION_TERRACE, 'IBLOCK_ID' => 19], false, ['ID', 'UF_EDITOR3_TOP_DEFAULT']);
    $row = $rs->Fetch();
    return (string)($row['UF_EDITOR3_TOP_DEFAULT'] ?? '');
}

function ndSeoSetUf98(string $value): bool
{
    global $USER_FIELD_MANAGER;
    return (bool)$USER_FIELD_MANAGER->Update('IBLOCK_19_SECTION', ND_SECTION_TERRACE, ['UF_EDITOR3_TOP_DEFAULT' => $value]);
}

function ndSeoGetPergolyTemplates(): array
{
    $conn = \Bitrix\Main\Application::getConnection();
    $sql = "SELECT CODE, TEMPLATE FROM b_iblock_iproperty WHERE IBLOCK_ID = " . ND_IBLOCK_PROJECTS
        . " AND ENTITY_TYPE = 'S' AND ENTITY_ID = " . ND_SECTION_PROJECT_PERGOLY;
    $res = $conn->query($sql);
    $out = [];
    while ($row = $res->fetch()) {
        $out[(string)$row['CODE']] = (string)$row['TEMPLATE'];
    }
    return $out;
}

function ndSeoSetPergolyTemplates(array $templates): bool
{
    $sec = new CIBlockSection();
    return (bool)$sec->Update(ND_SECTION_PROJECT_PERGOLY, ['IPROPERTY_TEMPLATES' => $templates]);
}

if (($argv[1] ?? '') === 'rollback') {
    $file = $argv[2] ?? '';
    $bk = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($bk)) {
        exit("не читается бэкап: {$file}\n");
    }
    if (isset($bk['uf98_old'])) {
        ndSeoSetUf98((string)$bk['uf98_old']);
        echo "откат UF_EDITOR3_TOP_DEFAULT раздела 98\n";
    }
    if (!empty($bk['iproperty350']['existed']) && isset($bk['iproperty350']['templates'])) {
        ndSeoSetPergolyTemplates($bk['iproperty350']['templates']);
        echo "откат SECTION_PAGE_TITLE раздела 350\n";
    } elseif (empty($bk['iproperty350']['existed'])) {
        $conn = \Bitrix\Main\Application::getConnection();
        $conn->queryExecute("DELETE FROM b_iblock_iproperty WHERE IBLOCK_ID = " . ND_IBLOCK_PROJECTS
            . " AND ENTITY_TYPE = 'S' AND ENTITY_ID = " . ND_SECTION_PROJECT_PERGOLY
            . " AND CODE = 'SECTION_PAGE_TITLE'");
        echo "удалена добавленная SECTION_PAGE_TITLE раздела 350\n";
    }
    ndSeoClearCache();
    exit("откат выполнен\n");
}

$apply = in_array('--apply', $argv, true);

// 1. Чип Bruggan в разделе 98
$ufOld = ndSeoGetUf98();
$ufNew = str_replace(ND_OLD_BRUGGAN, ND_NEW_BRUGGAN, $ufOld);
$ufChanged = ($ufOld !== '' && strpos($ufOld, ND_OLD_BRUGGAN) !== false);
echo "раздел 98, UF_EDITOR3_TOP_DEFAULT: " . ($ufChanged ? "заменить " . ND_OLD_BRUGGAN . " на " . ND_NEW_BRUGGAN : "менять нечего") . "\n";
if ($ufOld === '') {
    echo "  ВНИМАНИЕ: поле пустое или не прочиталось — не трогаем\n";
    $ufChanged = false;
}

// 2. SECTION_PAGE_TITLE для проектов пергол
$templatesOld = ndSeoGetPergolyTemplates();
$templatesNew = $templatesOld;
$templatesNew['SECTION_PAGE_TITLE'] = ND_PERGOLY_H1;
$pergChanged = (($templatesOld['SECTION_PAGE_TITLE'] ?? '') !== ND_PERGOLY_H1);
echo "раздел 350: SECTION_PAGE_TITLE было «" . ($templatesOld['SECTION_PAGE_TITLE'] ?? '(нет)')
    . "», станет «" . ND_PERGOLY_H1 . "» (всего шаблонов " . count($templatesNew) . ")\n";

if (!$apply) {
    echo "прогон без записи, для записи --apply\n";
    exit(0);
}

$backup = [
    'uf98_old' => $ufOld,
    'iproperty350' => [
        'existed' => isset($templatesOld['SECTION_PAGE_TITLE']),
        'templates' => $templatesOld,
    ],
];
$ok = true;
if ($ufChanged) {
    if (!ndSeoSetUf98($ufNew)) {
        fwrite(STDERR, "ошибка записи UF_EDITOR3_TOP_DEFAULT\n");
        $ok = false;
    }
}
if ($pergChanged && $ok) {
    if (!ndSeoSetPergolyTemplates($templatesNew)) {
        fwrite(STDERR, "ошибка записи SECTION_PAGE_TITLE\n");
        $ok = false;
    }
}
if (!$ok) {
    exit(1);
}
ndSeoClearCache();
$f = "$home/nd_seo_fixes_20261228_backup_" . date('Ymd-His') . '.json';
file_put_contents($f, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo "записано, бэкап: $f\n";
