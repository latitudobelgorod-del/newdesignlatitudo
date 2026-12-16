<?php
/**
 * Раздел «Алюминиевая система для заборов»: замена фото заборов (fence-1..3.jpg)
 * в галерее блока редактора EDITOR1 на обновлённые файлы из data/alum-fence-products.
 * Фото приводятся к 1448×1086 и ≤300 КБ, как фото общего вида 9163/9182.
 *
 *   php local/tools/nd_alum_fence_fences_resize.php                  – сухой прогон
 *   php local/tools/nd_alum_fence_fences_resize.php --apply          – записать
 *   php local/tools/nd_alum_fence_fences_resize.php --apply --photos=<папка с jpg>
 *   php local/tools/nd_alum_fence_fences_resize.php --apply --root=<корень сайта>
 *
 * Товары ищутся по символьным кодам. Картинка в блоке gallery заменяется, если
 * md5 файла на диске не совпадает с md5 нового исходника; повторный прогон
 * ничего не меняет. Без --apply ничего не пишет.
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);

$opts = getopt('', ['apply', 'photos:', 'root:']);
$apply = isset($opts['apply']);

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

function ndReadEditorRaw($iblockId, $elementId)
{
    $rs = CIBlockElement::GetProperty($iblockId, $elementId, [], ['CODE' => 'EDITOR1']);
    $p = $rs->Fetch();
    if (!$p) {
        return '';
    }
    return is_array($p['VALUE'] ?? null) ? (string) ($p['VALUE']['TEXT'] ?? '') : (string) ($p['VALUE'] ?? '');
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
    return -1;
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

$srcMd5 = [];
foreach ($FENCES as $name) {
    $path = $photosDir . '/' . $name;
    if (!is_file($path)) {
        fwrite(STDERR, "Не найден файл фото: {$path}\n");
        exit(1);
    }
    $srcMd5[$name] = md5_file($path);
}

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
    $raw = ndReadEditorRaw($IBLOCK_ID, $elementId);
    $data = $raw !== '' ? json_decode($raw, true) : null;
    $galleryIdx = ndFindGalleryIndex($data);
    $replace = [];
    $missing = [];
    if ($galleryIdx >= 0) {
        foreach ($data['blocks'][$galleryIdx]['images'] as $idx => $im) {
            $name = (string) ($im['file']['ORIGINAL_NAME'] ?? '');
            if (!in_array($name, $FENCES, true)) {
                continue;
            }
            $fid = (int) ($im['file']['ID'] ?? 0);
            $fa = $fid ? CFile::GetFileArray($fid) : null;
            $disk = $fa ? $root . $fa['SRC'] : '';
            if ($disk && is_file($disk) && md5_file($disk) === $srcMd5[$name]) {
                $missing[$name] = true;
                continue;
            }
            $replace[$idx] = ['fid' => $fid, 'name' => $name];
            $missing[$name] = true;
        }
    }
    foreach ($FENCES as $name) {
        if (!isset($missing[$name])) {
            fwrite(STDERR, "У товара {$elementId} в галерее EDITOR1 нет фото {$name}\n");
            exit(1);
        }
    }
    if ($replace) {
        $hasWork = true;
    }
    $work[] = [
        'id' => $elementId,
        'name' => $element['NAME'],
        'code' => $code,
        'replace' => $replace,
        'galleryIdx' => $galleryIdx,
        'images' => $galleryIdx >= 0 ? count($data['blocks'][$galleryIdx]['images']) : 0,
    ];
}

foreach ($work as $w) {
    echo "Товар {$w['id']} «{$w['name']}»: галерея EDITOR1 {$w['images']} фото\n";
    foreach ($w['replace'] as $r) {
        echo "  ~ заменить {$r['name']} (файл #{$r['fid']})\n";
    }
    if (!$w['replace']) {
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

$total = 0;
foreach ($work as $w) {
    if (!$w['replace']) {
        continue;
    }
    $elementId = (int) $w['id'];
    $raw = ndReadEditorRaw($IBLOCK_ID, $elementId);
    $data = json_decode($raw, true);
    $galleryIdx = ndFindGalleryIndex($data);
    if ($galleryIdx < 0) {
        fwrite(STDERR, "У товара {$elementId} не найдена галерея EDITOR1\n");
        exit(1);
    }
    $oldFids = [];
    foreach ($w['replace'] as $idx => $r) {
        $name = $r['name'];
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
        $fa = CFile::GetFileArray($fid);
        $fa['ORIGIN_SRC'] = $fa['SRC'];
        $desc = (string) ($data['blocks'][$galleryIdx]['images'][$idx]['desc'] ?? '');
        $data['blocks'][$galleryIdx]['images'][$idx] = ['file' => $fa, 'desc' => $desc];
        if ($r['fid']) {
            $oldFids[] = (int) $r['fid'];
        }
        echo "Товар {$elementId}: {$name} -> файл #{$fid} ({$fa['WIDTH']}x{$fa['HEIGHT']}, {$fa['FILE_SIZE']} байт)\n";
        $total++;
    }
    CIBlockElement::SetPropertyValuesEx($elementId, $IBLOCK_ID, [
        'EDITOR1' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    foreach ($oldFids as $oldFid) {
        CFile::Delete($oldFid);
    }
    ndClearElementCache($IBLOCK_ID, $elementId);
}

echo "\nСохранено, заменено картинок: {$total}\n";
