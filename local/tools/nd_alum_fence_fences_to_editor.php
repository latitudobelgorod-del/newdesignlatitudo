<?php
/**
 * Раздел «Алюминиевая система для заборов»: три фото заборов (fence-1..3.jpg)
 * убираются из ленты товара (MORE_PHOTO) и дописываются в галерею блока
 * редактора (EDITOR1), где уже лежат фото общего вида 9163/9182.
 *
 *   php local/tools/nd_alum_fence_fences_to_editor.php                  – сухой прогон
 *   php local/tools/nd_alum_fence_fences_to_editor.php --apply          – записать
 *   php local/tools/nd_alum_fence_fences_to_editor.php --apply --photos=<папка с jpg>
 *   php local/tools/nd_alum_fence_fences_to_editor.php --apply --undo=<файл.json>
 *
 * Товары ищутся по символьным кодам. Повторный прогон не дублирует: заборы
 * ищутся в MORE_PHOTO по ORIGINAL_NAME, в галерее EDITOR1 — по ORIGINAL_NAME
 * картинок блока. Без --apply ничего не пишет. Файл отката сохраняется вне
 * корня сайта (в ~ или во временной папке).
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
$CODES = [
    'alyuminievaya-stoyka-68kh68kh2700',
    'alyuminievaya-opora-130kh130kh100',
    'nakladka-na-alyuminievuyu-stoyku-22-1kh7kh2700-mm',
    'neylonovaya-zaglushka-dlya-stoyki-68kh68kh50-mm',
    'speyser-alyuminievyy-18kh22kh65-mm',
    'ugol-55kh55kh19kh3-mm',
    'nabor-vintov-samonarezayushchikh-iz-otsinkovannoy-stali-m-4-2kh20mm',
    'nabor-vintov-samonarezayushchikh-iz-otsinkovannoy-stali-m-12kh100-mm',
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

function ndReadEditorRaw($iblockId, $elementId)
{
    $rs = CIBlockElement::GetProperty($iblockId, $elementId, [], ['CODE' => 'EDITOR1']);
    $p = $rs->Fetch();
    if (!$p) {
        return '';
    }
    return is_array($p['VALUE'] ?? null) ? (string) ($p['VALUE']['TEXT'] ?? '') : (string) ($p['VALUE'] ?? '');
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

function ndFindGalleryIndex($data)
{
    if (!is_array($data) || empty($data['blocks'])) {
        return -1;
    }
    foreach ($data['blocks'] as $i => $b) {
        if (($b['name'] ?? '') === 'gallery' && isset($b['images']) && is_array($b['images'])) {
            return $i;
        }
    }
    foreach ($data['blocks'] as $i => $b) {
        if (isset($b['images']) && is_array($b['images'])) {
            return $i;
        }
    }
    return -1;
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
            echo "  товар {$entry['id']}: вернуть MORE_PHOTO " . count((array) ($entry['more_removed'] ?? []))
                . ", убрать из EDITOR1 " . count((array) ($entry['editor_added'] ?? [])) . "\n";
        }
        echo "Это прогон без записи, добавьте --apply.\n";
        exit(0);
    }
    foreach ((array) ($undo['products'] ?? []) as $entry) {
        $elementId = (int) $entry['id'];
        if (!$elementId) {
            continue;
        }
        CIBlockElement::SetPropertyValuesEx($elementId, $IBLOCK_ID, ['EDITOR1' => (string) ($entry['editor_before'] ?? '')]);
        foreach ((array) ($entry['editor_added'] ?? []) as $fid) {
            CFile::Delete((int) $fid);
        }
        $moreNames = (array) ($entry['more_removed_names'] ?? []);
        if ($moreNames) {
            $new = [];
            foreach ($moreNames as $n => $name) {
                $path = $photosDir . '/' . $name;
                if (!is_file($path)) {
                    fwrite(STDERR, "Не найден файл фото: {$path}\n");
                    exit(1);
                }
                $arr = CFile::MakeFileArray($path);
                if ($arr) {
                    $arr['name'] = basename($path);
                    $new['n' . $n] = ['VALUE' => $arr];
                }
            }
            if ($new) {
                CIBlockElement::SetPropertyValueCode($elementId, 'MORE_PHOTO', $new);
            }
        }
        ndClearElementCache($IBLOCK_ID, $elementId);
        echo "Товар {$elementId}: откачено\n";
    }
    echo "Готово.\n";
    exit(0);
}

/* -------------------------------------------------------------------- работа */

$work = [];
$hasWork = false;
foreach ($CODES as $code) {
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

    $removeValues = [];
    foreach (ndReadMorePhoto($IBLOCK_ID, $elementId) as $valueId => $fileId) {
        $fa = CFile::GetFileArray($fileId);
        if ($fa && in_array((string) $fa['ORIGINAL_NAME'], $FENCES, true)) {
            $removeValues[$valueId] = ['fileId' => $fileId, 'name' => (string) $fa['ORIGINAL_NAME']];
        }
    }

    $raw = ndReadEditorRaw($IBLOCK_ID, $elementId);
    $data = $raw !== '' ? json_decode($raw, true) : null;
    $galleryIdx = ndFindGalleryIndex($data);
    $existing = [];
    if ($galleryIdx >= 0) {
        foreach ($data['blocks'][$galleryIdx]['images'] as $im) {
            $name = (string) ($im['file']['ORIGINAL_NAME'] ?? '');
            if ($name !== '') {
                $existing[$name] = true;
            }
        }
    }
    $toAdd = [];
    foreach ($FENCES as $name) {
        $path = $photosDir . '/' . $name;
        if (!is_file($path)) {
            fwrite(STDERR, "Не найден файл фото: {$path}\n");
            exit(1);
        }
        if (!isset($existing[$name])) {
            $toAdd[] = $name;
        }
    }

    if ($removeValues || $toAdd) {
        $hasWork = true;
    }
    $work[] = [
        'id' => $elementId,
        'name' => $element['NAME'],
        'code' => $code,
        'remove' => $removeValues,
        'toAdd' => $toAdd,
        'editorRaw' => $raw,
        'galleryIdx' => $galleryIdx,
        'editorImages' => $galleryIdx >= 0 ? count($data['blocks'][$galleryIdx]['images']) : 0,
        'moreCount' => count(ndReadMorePhoto($IBLOCK_ID, $elementId)),
    ];
}

foreach ($work as $w) {
    echo "Товар {$w['id']} «{$w['name']}»: MORE_PHOTO сейчас {$w['moreCount']}, галерея редактора {$w['editorImages']} фото\n";
    foreach ($w['remove'] as $v) {
        echo "  - из MORE_PHOTO: {$v['name']} (файл #{$v['fileId']})\n";
    }
    foreach ($w['toAdd'] as $name) {
        echo "  + в галерею EDITOR1: {$name}\n";
    }
    if (!$w['remove'] && !$w['toAdd']) {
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
$totalRemoved = 0;

foreach ($work as $w) {
    if (!$w['remove'] && !$w['toAdd']) {
        continue;
    }
    $elementId = (int) $w['id'];

    $raw = ndReadEditorRaw($IBLOCK_ID, $elementId);
    $data = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($data) || empty($data['layouts'])) {
        $data = ['version' => 2, 'blocks' => [], 'layouts' => [['settings' => [], 'columns' => [['css' => '']]]]];
    }
    $galleryIdx = ndFindGalleryIndex($data);
    $addedFids = [];
    if ($w['toAdd']) {
        $images = [];
        foreach ($w['toAdd'] as $name) {
            $arr = CFile::MakeFileArray($photosDir . '/' . $name);
            if (!$arr) {
                fwrite(STDERR, "Не прочитался файл фото: {$name}\n");
                exit(1);
            }
            $arr['name'] = $name;
            $arr['MODULE_ID'] = 'sprint.editor';
            $fid = (int) CFile::SaveFile($arr, 'sprint.editor');
            if (!$fid) {
                fwrite(STDERR, "Не сохранился файл фото: {$name}\n");
                exit(1);
            }
            $addedFids[] = $fid;
            $fa = CFile::GetFileArray($fid);
            $fa['ORIGIN_SRC'] = $fa['SRC'];
            $images[] = ['file' => $fa, 'desc' => ''];
        }
        if ($galleryIdx >= 0) {
            $data['blocks'][$galleryIdx]['images'] = array_merge($data['blocks'][$galleryIdx]['images'], $images);
        } else {
            $data['blocks'][] = [
                'images' => $images,
                'name' => 'gallery',
                'settings' => [],
                'layout' => (count($data['layouts']) - 1) . ',0',
                'meta' => [],
            ];
        }
        CIBlockElement::SetPropertyValuesEx($elementId, $IBLOCK_ID, [
            'EDITOR1' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $totalAdded += count($addedFids);
    }

    $removedNames = [];
    if ($w['remove']) {
        $del = [];
        foreach ($w['remove'] as $valueId => $info) {
            $del[$valueId] = ['VALUE' => ['del' => 'Y']];
            $removedNames[] = $info['name'];
        }
        CIBlockElement::SetPropertyValueCode($elementId, 'MORE_PHOTO', $del);
        foreach ($w['remove'] as $info) {
            CFile::Delete((int) $info['fileId']);
        }
        $totalRemoved += count($w['remove']);
    }

    ndClearElementCache($IBLOCK_ID, $elementId);
    $undo['products'][] = [
        'id' => $elementId,
        'code' => $w['code'],
        'editor_before' => $w['editorRaw'],
        'editor_added' => $addedFids,
        'more_removed_names' => $removedNames,
    ];
    echo "Товар {$elementId}: в EDITOR1 добавлено " . count($addedFids) . " шт, из MORE_PHOTO убрано " . count($w['remove']) . " шт\n";
}

$undoDir = getenv('HOME');
if (!$undoDir || !is_dir($undoDir)) {
    $undoDir = sys_get_temp_dir();
}
$undoPath = rtrim($undoDir, '/\\') . DIRECTORY_SEPARATOR . 'nd_alum_fence_fences_undo_' . date('Ymd_His') . '.json';
file_put_contents($undoPath, json_encode($undo, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo "\nСохранено: в EDITOR1 добавлено {$totalAdded}, из MORE_PHOTO убрано {$totalRemoved}\n";
echo "Файл отката: {$undoPath}\n";
echo "Откат: php " . __FILE__ . " --apply --undo={$undoPath}" . ($root !== realpath(__DIR__ . '/../..') ? " --root={$root}" : '') . "\n";
