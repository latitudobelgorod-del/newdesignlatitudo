<?php
/**
 * Заглушка для стойки 68х68х50 мм в разделе «Алюминиевая система для заборов»:
 * описание и характеристики как у стойки 68х68х2700, плюс натурные фото.
 *
 *   php local/tools/nd_alum_fence_plug_update.php                  – сухой прогон
 *   php local/tools/nd_alum_fence_plug_update.php --apply          – записать
 *   php local/tools/nd_alum_fence_plug_update.php --apply --photos=<папка с jpg>
 *   php local/tools/nd_alum_fence_plug_update.php --apply --undo=<файл.json>
 *
 * Товар ищется по символьному коду, поэтому ID локальной копии и прода не важны.
 * Свойства меняются через SetPropertyValuesEx, чтобы не затереть бренд, артикул
 * и уже загруженные фото. Без --apply ничего не пишет. При записи сохраняет
 * файл отката вне корня сайта (в ~ или во временной папке).
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);

$opts = getopt('', ['apply', 'undo:', 'photos:', 'root:']);
$apply = isset($opts['apply']);
$undoFile = (string) ($opts['undo'] ?? '');

$root = (string) ($opts['root'] ?? '');
if ($root === '') {
    $root = realpath(__DIR__ . '/../..');
}
$root = rtrim($root, '/\\');
if (!$root || !is_file($root . '/bitrix/modules/main/include/prolog_before.php')) {
    fwrite(STDERR, "Не найден корень сайта с Битриксом: {$root}\n");
    exit(1);
}
$_SERVER['DOCUMENT_ROOT'] = $root;

$photosDir = (string) ($opts['photos'] ?? '');
if ($photosDir === '') {
    $photosDir = __DIR__ . '/data/alum-fence';
}
$photosDir = rtrim($photosDir, '/\\');

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
CModule::IncludeModule('iblock');
CModule::IncludeModule('catalog');

$IBLOCK_ID = 19;
$CODE = 'neylonovaya-zaglushka-dlya-stoyki-68kh68kh50-mm';

$PREVIEW_TEXT = 'Нейлоновая заглушка 68х68х50 мм закрывает верх алюминиевой стойки забора. '
    . 'Защищает профиль от влаги и мусора, придаёт каркасу аккуратный законченный вид.';
$DETAIL_TEXT = '<p>Нейлоновая заглушка сечением 68х68 мм и высотой 50 мм устанавливается сверху '
    . 'на алюминиевую стойку забора из ДПК. Закрывает открытый срез профиля: внутрь не попадают '
    . 'влага и мусор, кромка защищена от повреждений.</p>'
    . '<p>Заглушка выполнена из нейлона графитового цвета и подходит к алюминиевой системе '
    . 'для заборов. Устанавливается вручную, без дополнительного крепежа.</p>';
$ATTRS = [
    ['VALUE' => '68х68х50 мм', 'DESCRIPTION' => 'Размер'],
    ['VALUE' => 'нейлон', 'DESCRIPTION' => 'Материал'],
    ['VALUE' => 'графит', 'DESCRIPTION' => 'Цвет'],
];

$element = CIBlockElement::GetList(
    [],
    ['IBLOCK_ID' => $IBLOCK_ID, '=CODE' => $CODE],
    false,
    false,
    ['ID', 'NAME', 'CODE', 'PREVIEW_TEXT', 'PREVIEW_TEXT_TYPE', 'DETAIL_TEXT', 'DETAIL_TEXT_TYPE']
)->Fetch();
if (!$element) {
    fwrite(STDERR, "Не найден товар с кодом {$CODE}\n");
    exit(1);
}
$elementId = (int) $element['ID'];

function ndReadAttrs($iblockId, $elementId)
{
    $out = [];
    $rs = CIBlockElement::GetProperty($iblockId, $elementId, ['sort' => 'asc', 'id' => 'asc'], ['CODE' => 'CML2_ATTRIBUTES']);
    while ($p = $rs->Fetch()) {
        if (trim((string) $p['VALUE']) === '' && trim((string) $p['DESCRIPTION']) === '') {
            continue;
        }
        $out[] = ['VALUE' => (string) $p['VALUE'], 'DESCRIPTION' => (string) $p['DESCRIPTION']];
    }
    return $out;
}

function ndReadMorePhoto($iblockId, $elementId)
{
    $out = [];
    $rs = CIBlockElement::GetProperty($iblockId, $elementId, ['sort' => 'asc', 'id' => 'asc'], ['CODE' => 'MORE_PHOTO']);
    while ($p = $rs->Fetch()) {
        if (!empty($p['VALUE'])) {
            $out[(int) $p['PROPERTY_VALUE_ID']] = (int) $p['VALUE'];
        }
    }
    return $out;
}

function ndPhotoFile($absPath)
{
    $arr = CFile::MakeFileArray($absPath);
    if (!$arr) {
        return null;
    }
    $arr['name'] = basename($absPath);
    return $arr;
}

function ndClearElementCache($iblockId, $elementId)
{
    CIBlock::clearIblockTagCache($iblockId);
    if (isset($GLOBALS['CACHE_MANAGER'])) {
        $GLOBALS['CACHE_MANAGER']->ClearByTag('iblock_id_' . $iblockId);
        $GLOBALS['CACHE_MANAGER']->ClearByTag('iblock_id_20');
        $GLOBALS['CACHE_MANAGER']->ClearByTag('catalog');
    }
    if (class_exists('\Bitrix\Iblock\InheritedProperty\ValuesQueue')) {
        \Bitrix\Iblock\InheritedProperty\ValuesQueue::deleteAll();
    }
}

/* ------------------------------------------------------------------- откат */

if ($undoFile !== '') {
    if (!is_file($undoFile)) {
        fwrite(STDERR, "Файл отката не найден: {$undoFile}\n");
        exit(1);
    }
    $undo = json_decode((string) file_get_contents($undoFile), true);
    if (!is_array($undo)) {
        fwrite(STDERR, "Файл отката не читается: {$undoFile}\n");
        exit(1);
    }
    if (!$apply) {
        echo "Откат (сухой прогон): {$undoFile}\n";
        echo "Вернуть описание: " . mb_substr((string) ($undo['before']['DETAIL_TEXT'] ?? ''), 0, 80) . "...\n";
        echo "Вернуть характеристик: " . count((array) ($undo['before']['attrs'] ?? [])) . "\n";
        echo "Убрать добавленных фото: " . count((array) ($undo['added'] ?? [])) . "\n";
        echo "Это прогон без записи, добавьте --apply.\n";
        exit(0);
    }
    $b = $undo['before'];
    if ($b) {
        (new CIBlockElement)->Update($elementId, [
            'PREVIEW_TEXT' => (string) $b['PREVIEW_TEXT'],
            'PREVIEW_TEXT_TYPE' => (string) $b['PREVIEW_TEXT_TYPE'],
            'DETAIL_TEXT' => (string) $b['DETAIL_TEXT'],
            'DETAIL_TEXT_TYPE' => (string) $b['DETAIL_TEXT_TYPE'],
        ]);
        CIBlockElement::SetPropertyValuesEx($elementId, $IBLOCK_ID, ['CML2_ATTRIBUTES' => $b['attrs'] ?: false]);
    }
    $del = [];
    $current = ndReadMorePhoto($IBLOCK_ID, $elementId);
    $addedIds = array_map('intval', (array) ($undo['added'] ?? []));
    foreach ($current as $valueId => $fileId) {
        if (in_array($fileId, $addedIds, true)) {
            $del[$valueId] = ['VALUE' => ['del' => 'Y']];
        }
    }
    if ($del) {
        CIBlockElement::SetPropertyValueCode($elementId, 'MORE_PHOTO', $del);
    }
    foreach ($addedIds as $fileId) {
        CFile::Delete($fileId);
    }
    ndClearElementCache($IBLOCK_ID, $elementId);
    echo "Заглушка {$elementId} возвращена, удалено фото: " . count($del) . "\n";
    exit(0);
}

/* -------------------------------------------------------------------- работа */

$curAttrs = ndReadAttrs($IBLOCK_ID, $elementId);
$curMore = ndReadMorePhoto($IBLOCK_ID, $elementId);

$files = glob($photosDir . '/*.{jpg,jpeg,png,webp}', GLOB_BRACE);
if ($files === false) {
    $files = [];
}
sort($files, SORT_NATURAL);

echo "Товар {$elementId} «{$element['NAME']}»\n";
echo "Сейчас: описание " . mb_strlen((string) $element['DETAIL_TEXT']) . " символов, "
    . count($curAttrs) . " характеристик, " . count($curMore) . " фото в MORE_PHOTO\n";
echo "Будет:\n";
echo "  Описание: {$PREVIEW_TEXT}\n";
echo "  Характеристики:\n";
foreach ($ATTRS as $a) {
    echo "    {$a['DESCRIPTION']}: {$a['VALUE']}\n";
}
$existingNames = [];
foreach ($curMore as $fileId) {
    $fa = CFile::GetFileArray($fileId);
    if ($fa) {
        $existingNames[(string) $fa['ORIGINAL_NAME']] = true;
    }
}
$toAdd = [];
echo "  Фото из {$photosDir}:\n";
foreach ($files as $f) {
    $name = basename($f);
    $skip = isset($existingNames[$name]);
    echo '    ' . ($skip ? '= ' : '+ ') . $name . ', ' . round(filesize($f) / 1024) . " КБ"
        . ($skip ? ' (уже есть)' : '') . "\n";
    if (!$skip) {
        $toAdd[] = $f;
    }
}
if (!$toAdd && $element['DETAIL_TEXT'] === $DETAIL_TEXT && $curAttrs == $ATTRS) {
    echo "Всё уже на месте, писать нечего.\n";
    exit(0);
}
if (!$apply) {
    echo "Сухой прогон – ничего не изменено. Записать: добавьте --apply\n";
    exit(0);
}

$undo = [
    'id' => $elementId,
    'time' => date('c'),
    'before' => [
        'PREVIEW_TEXT' => (string) $element['PREVIEW_TEXT'],
        'PREVIEW_TEXT_TYPE' => (string) $element['PREVIEW_TEXT_TYPE'],
        'DETAIL_TEXT' => (string) $element['DETAIL_TEXT'],
        'DETAIL_TEXT_TYPE' => (string) $element['DETAIL_TEXT_TYPE'],
        'attrs' => $curAttrs,
        'more_photo' => $curMore,
    ],
    'added' => [],
];

$upd = new CIBlockElement;
$ok = $upd->Update($elementId, [
    'PREVIEW_TEXT' => $PREVIEW_TEXT,
    'PREVIEW_TEXT_TYPE' => 'text',
    'DETAIL_TEXT' => $DETAIL_TEXT,
    'DETAIL_TEXT_TYPE' => 'html',
]);
if (!$ok) {
    fwrite(STDERR, 'Ошибка сохранения описания: ' . $upd->LAST_ERROR . "\n");
    exit(1);
}

CIBlockElement::SetPropertyValuesEx($elementId, $IBLOCK_ID, ['CML2_ATTRIBUTES' => $ATTRS]);

if ($toAdd) {
    $new = [];
    foreach ($toAdd as $n => $f) {
        $arr = ndPhotoFile($f);
        if ($arr) {
            $new['n' . $n] = ['VALUE' => $arr];
        }
    }
    if ($new) {
        CIBlockElement::SetPropertyValueCode($elementId, 'MORE_PHOTO', $new);
    }
}

ndClearElementCache($IBLOCK_ID, $elementId);

$afterAttrs = ndReadAttrs($IBLOCK_ID, $elementId);
$afterMore = ndReadMorePhoto($IBLOCK_ID, $elementId);
$beforeFileIds = array_values($curMore);
$addedFileIds = [];
foreach ($afterMore as $vid => $fid) {
    if (!in_array($fid, $beforeFileIds, true)) {
        $addedFileIds[] = $fid;
    }
}
$undo['added'] = $addedFileIds;

$undoDir = getenv('HOME');
if (!$undoDir || !is_dir($undoDir)) {
    $undoDir = sys_get_temp_dir();
}
$undoPath = rtrim($undoDir, '/\\') . DIRECTORY_SEPARATOR . 'nd_alum_fence_plug_undo_' . date('Ymd_His') . '.json';
file_put_contents($undoPath, json_encode($undo, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "\nСохранено.\n";
echo 'Характеристик сейчас: ' . count($afterAttrs) . ' (было ' . count($curAttrs) . ")\n";
foreach ($afterAttrs as $a) {
    echo "  {$a['DESCRIPTION']}: {$a['VALUE']}\n";
}
echo 'MORE_PHOTO сейчас: ' . count($afterMore) . ' (было ' . count($curMore) . ', добавлено ' . count($addedFileIds) . ")\n";
echo "Файл отката: {$undoPath}\n";
echo "Откат: php " . __FILE__ . " --apply --undo={$undoPath}" . ($root !== realpath(__DIR__ . '/../..') ? " --root={$root}" : '') . "\n";
