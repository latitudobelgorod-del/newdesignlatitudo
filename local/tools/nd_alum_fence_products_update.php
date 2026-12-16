<?php
/**
 * Раздел «Алюминиевая система для заборов»: натурные фото товаров и фото
 * заборов (общий вид) в MORE_PHOTO.
 *
 *   php local/tools/nd_alum_fence_products_update.php                  – сухой прогон
 *   php local/tools/nd_alum_fence_products_update.php --apply          – записать
 *   php local/tools/nd_alum_fence_products_update.php --apply --photos=<папка с jpg>
 *   php local/tools/nd_alum_fence_products_update.php --apply --undo=<файл.json>
 *
 * Товары ищутся по символьным кодам; свойства меняются через
 * SetPropertyValueCode, чтобы не затереть бренд, артикул и существующие фото.
 * Без --apply ничего не пишет. При записи сохраняет файл отката вне корня
 * сайта (в ~ или во временной папке).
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
    $photosDir = __DIR__ . '/data/alum-fence-products';
}
$photosDir = rtrim($photosDir, '/\\');

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
CModule::IncludeModule('iblock');
CModule::IncludeModule('catalog');

$IBLOCK_ID = 19;
$FENCES = ['fence-1.jpg', 'fence-2.jpg', 'fence-3.jpg'];
$PRODUCTS = [
    'alyuminievaya-stoyka-68kh68kh2700' => $FENCES,
    'alyuminievaya-opora-130kh130kh100' => array_merge(['opora-nature-1.jpg', 'opora-nature-2.jpg'], $FENCES),
    'nakladka-na-alyuminievuyu-stoyku-22-1kh7kh2700-mm' => array_merge(['nakladka-nature-1.jpg', 'nakladka-nature-2.jpg'], $FENCES),
    'neylonovaya-zaglushka-dlya-stoyki-68kh68kh50-mm' => $FENCES,
    'speyser-alyuminievyy-18kh22kh65-mm' => array_merge(['speyser-nature-1.jpg', 'speyser-nature-2.jpg'], $FENCES),
    'ugol-55kh55kh19kh3-mm' => $FENCES,
    'nabor-vintov-samonarezayushchikh-iz-otsinkovannoy-stali-m-4-2kh20mm' => array_merge(['vinty-m4-nature-1.jpg'], $FENCES),
    'nabor-vintov-samonarezayushchikh-iz-otsinkovannoy-stali-m-12kh100-mm' => array_merge(['vinty-m12-nature-1.jpg', 'vinty-m12-nature-2.jpg', 'vinty-m12-nature-3.jpg'], $FENCES),
];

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
        foreach ((array) ($undo['products'] ?? []) as $entry) {
            echo "  товар {$entry['id']}: убрать фото " . count((array) ($entry['added'] ?? [])) . "\n";
        }
        echo "Это прогон без записи, добавьте --apply.\n";
        exit(0);
    }
    $totalDeleted = 0;
    foreach ((array) ($undo['products'] ?? []) as $entry) {
        $elementId = (int) $entry['id'];
        $addedIds = array_map('intval', (array) ($entry['added'] ?? []));
        if (!$elementId || !$addedIds) {
            continue;
        }
        $del = [];
        foreach (ndReadMorePhoto($IBLOCK_ID, $elementId) as $valueId => $fileId) {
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
        $totalDeleted += count($del);
        echo "Товар {$elementId}: удалено фото " . count($del) . "\n";
    }
    echo "Готово, удалено значений MORE_PHOTO: {$totalDeleted}\n";
    exit(0);
}

/* -------------------------------------------------------------------- работа */

$work = [];
$hasWork = false;
foreach ($PRODUCTS as $code => $names) {
    $element = CIBlockElement::GetList(
        [],
        ['IBLOCK_ID' => $IBLOCK_ID, '=CODE' => $code],
        false,
        false,
        ['ID', 'NAME', 'CODE']
    )->Fetch();
    if (!$element) {
        fwrite(STDERR, "Не найден товар с кодом {$code}\n");
        exit(1);
    }
    $elementId = (int) $element['ID'];
    $curMore = ndReadMorePhoto($IBLOCK_ID, $elementId);
    $existingNames = [];
    foreach ($curMore as $fileId) {
        $fa = CFile::GetFileArray($fileId);
        if ($fa) {
            $existingNames[(string) $fa['ORIGINAL_NAME']] = true;
        }
    }
    $toAdd = [];
    foreach ($names as $name) {
        $path = $photosDir . '/' . $name;
        if (!is_file($path)) {
            fwrite(STDERR, "Не найден файл фото: {$path}\n");
            exit(1);
        }
        if (!isset($existingNames[$name])) {
            $toAdd[] = $name;
        }
    }
    if ($toAdd) {
        $hasWork = true;
    }
    $work[] = [
        'id' => $elementId,
        'name' => $element['NAME'],
        'code' => $code,
        'toAdd' => $toAdd,
        'curMore' => count($curMore),
    ];
}

foreach ($work as $w) {
    echo "Товар {$w['id']} «{$w['name']}»: MORE_PHOTO сейчас {$w['curMore']}\n";
    foreach ($w['toAdd'] as $name) {
        echo "  + {$name}\n";
    }
    if (!$w['toAdd']) {
        echo "  всё уже на месте\n";
    }
}

if (!$hasWork) {
    echo "Всё уже на месте, писать нечего.\n";
    exit(0);
}
if (!$apply) {
    echo "Сухой прогон – ничего не изменено. Записать: добавьте --apply\n";
    exit(0);
}

$undo = ['time' => date('c'), 'products' => []];
$totalAdded = 0;

foreach ($work as $w) {
    if (!$w['toAdd']) {
        continue;
    }
    $elementId = (int) $w['id'];
    $beforeIds = array_values(ndReadMorePhoto($IBLOCK_ID, $elementId));
    $new = [];
    foreach ($w['toAdd'] as $n => $name) {
        $arr = ndPhotoFile($photosDir . '/' . $name);
        if ($arr) {
            $new['n' . $n] = ['VALUE' => $arr];
        }
    }
    if (!$new) {
        continue;
    }
    CIBlockElement::SetPropertyValueCode($elementId, 'MORE_PHOTO', $new);
    ndClearElementCache($IBLOCK_ID, $elementId);

    $afterIds = array_values(ndReadMorePhoto($IBLOCK_ID, $elementId));
    $addedIds = [];
    foreach ($afterIds as $fid) {
        if (!in_array($fid, $beforeIds, true)) {
            $addedIds[] = $fid;
        }
    }
    $undo['products'][] = ['id' => $elementId, 'code' => $w['code'], 'added' => $addedIds];
    $totalAdded += count($addedIds);
    echo "Товар {$elementId}: добавлено фото " . count($addedIds) . "\n";
}

$undoDir = getenv('HOME');
if (!$undoDir || !is_dir($undoDir)) {
    $undoDir = sys_get_temp_dir();
}
$undoPath = rtrim($undoDir, '/\\') . DIRECTORY_SEPARATOR . 'nd_alum_fence_products_undo_' . date('Ymd_His') . '.json';
file_put_contents($undoPath, json_encode($undo, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "\nСохранено, добавлено фото: {$totalAdded}\n";
echo "Файл отката: {$undoPath}\n";
echo "Откат: php " . __FILE__ . " --apply --undo={$undoPath}" . ($root !== realpath(__DIR__ . '/../..') ? " --root={$root}" : '') . "\n";
