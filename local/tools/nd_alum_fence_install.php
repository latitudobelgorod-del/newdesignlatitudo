<?php
/**
 * Новый подраздел «Алюминиевая система для заборов» в каталоге (ИБ 19).
 *
 *     php local/tools/nd_alum_fence_install.php                     # прогон без записи
 *     php local/tools/nd_alum_fence_install.php --apply             # записать
 *     php local/tools/nd_alum_fence_install.php --apply --photos=<папка с jpg>
 *     php local/tools/nd_alum_fence_install.php --undo=<файл.json> --apply
 *
 * Что делает: создаёт подраздел под «Заборная доска из ДПК» (код zabor-iz-dpk),
 * заводит два товара с одним торговым предложением у каждого, ставит SEO раздела,
 * цепляет фото. Всё ищется по символьным кодам, поэтому ID на локальной копии
 * и на проде не важны. Без --apply ничего не пишет. При записи сохраняет файл
 * отката со всеми ID.
 *
 * Цены не ставит: у товаров без цены сайт показывает «Цена по запросу».
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);

$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

CModule::IncludeModule('iblock');
CModule::IncludeModule('catalog');

$opts = getopt('', ['apply', 'undo::', 'photos::', 'force-photos']);
$apply = isset($opts['apply']);
$forcePhotos = isset($opts['force-photos']);

$photosDir = '';
if (isset($opts['photos'])) {
    $photosDir = rtrim($opts['photos'], '/\\');
    if (!preg_match('/^([a-z]:[\\\\\/]|\/)/i', $photosDir)) {
        $photosDir = $_SERVER['DOCUMENT_ROOT'] . '/' . $photosDir;
    }
    if (!is_dir($photosDir)) {
        die("Папка с фото не найдена: {$photosDir}\n");
    }
}

/* ------------------------------------------------------------------ данные */

$SECTION = [
    'NAME' => 'Алюминиевая система для заборов',
    'CODE' => 'alyuminievaya-sistema-dlya-zaborov',
    'SORT' => 40,
    'DESCRIPTION' => 'Алюминиевый каркас для заборов из ДПК: стойка 68х68х2700 мм и опора 130х130х100 мм. '
        . 'Алюминий не ржавеет, не требует покраски и ухода, служит десятилетиями. '
        . 'Стойка входит в опору и фиксируется крепежом — забор собирается без сварки.',
    'SEO' => [
        'SECTION_PAGE_TITLE' => 'Алюминиевая система для заборов',
        'SECTION_META_TITLE' => 'Алюминиевые стойки и опоры для забора — купить в #REGION_NAME_DECLINE_PP# | Латитудо',
        'SECTION_META_DESCRIPTION' => 'Алюминиевая система для заборов: стойка 68х68х2700 мм и опора 130х130х100 мм. '
            . 'Прочный каркас для панелей и штакетника из ДПК — не ржавеет, не требует ухода. Доставка по России.',
    ],
    'PHOTO' => 'stoyka-1.jpg',
];

$PRODUCTS = [
    [
        'NAME' => 'Алюминиевая стойка 68х68х2700 мм',
        'CODE' => 'alyuminievaya-stoyka-68kh68kh2700',
        'SORT' => 100,
        'PREVIEW_TEXT' => 'Алюминиевая стойка 68х68 мм длиной 2700 мм — несущая основа забора из ДПК. '
            . 'Не ржавеет, не требует покраски, с пазами под панели и штакетник.',
        'DETAIL_TEXT' => '<p>Алюминиевая стойка сечением 68х68 мм и длиной 2700 мм — несущая основа забора из ДПК. '
            . 'Алюминий не ржавеет, не требует покраски и обслуживания, устойчив к влаге и перепадам температур.</p>'
            . '<p>В профиле есть пазы для крепления заборных панелей, штакетника и доборных элементов. '
            . 'Стойка устанавливается в опору 130х130х100 мм и фиксируется крепежом.</p>',
        'ATTRS' => [
            ['VALUE' => '68х68 мм', 'DESCRIPTION' => 'Сечение'],
            ['VALUE' => '2700 мм', 'DESCRIPTION' => 'Длина'],
            ['VALUE' => 'алюминий', 'DESCRIPTION' => 'Материал'],
            ['VALUE' => 'графит', 'DESCRIPTION' => 'Цвет'],
        ],
        'MATERIAL' => 'Алюминий',
        'DLINA' => '2700',
        'PHOTOS' => ['stoyka-1.jpg', 'stoyka-2.jpg', 'stoyka-3.jpg'],
    ],
    [
        'NAME' => 'Алюминиевая опора 130х130х100 мм',
        'CODE' => 'alyuminievaya-opora-130kh130kh100',
        'SORT' => 110,
        'PREVIEW_TEXT' => 'Опора 130х130х100 мм для монтажа стойки забора. Площадка крепится к бетонному основанию, '
            . 'стойка фиксируется через боковые отверстия.',
        'DETAIL_TEXT' => '<p>Опора 130х130х100 мм — закладной элемент для монтажа алюминиевой стойки забора. '
            . 'Площадка с четырьмя отверстиями крепится к бетонному основанию или закладной, '
            . 'стойка входит между лепестками и фиксируется через боковые отверстия.</p>'
            . '<p>Покрытие устойчиво к коррозии и атмосферным воздействиям. Подходит для заборов из ДПК '
            . 'и других секционных ограждений.</p>',
        'ATTRS' => [
            ['VALUE' => '130х130х100 мм', 'DESCRIPTION' => 'Размер'],
            ['VALUE' => 'алюминий', 'DESCRIPTION' => 'Материал'],
            ['VALUE' => 'чёрный', 'DESCRIPTION' => 'Цвет'],
        ],
        'MATERIAL' => 'Алюминий',
        'PHOTOS' => ['opora-1.jpg', 'opora-2.jpg', 'opora-3.jpg'],
    ],
];

/* ------------------------------------------------------------- вспомогательное */

function ndLog($msg)
{
    echo $msg . PHP_EOL;
}

function ndIblockByCode($code)
{
    $row = CIBlock::GetList([], ['=CODE' => $code, 'CHECK_PERMISSIONS' => 'N'])->Fetch();
    return $row ? (int) $row['ID'] : 0;
}

function ndSectionByCode($iblockId, $code)
{
    return CIBlockSection::GetList(
        [],
        ['IBLOCK_ID' => $iblockId, '=CODE' => $code],
        false,
        ['ID', 'NAME', 'CODE', 'PICTURE']
    )->Fetch() ?: null;
}

function ndElementByCode($iblockId, $code)
{
    return CIBlockElement::GetList(
        [],
        ['IBLOCK_ID' => $iblockId, '=CODE' => $code],
        false,
        ['ID', 'NAME', 'CODE', 'PREVIEW_PICTURE', 'DETAIL_PICTURE']
    )->Fetch() ?: null;
}

function ndPhotoFile($absPath)
{
    if (!is_file($absPath)) {
        ndLog("  ! нет файла {$absPath}");
        return null;
    }
    $arFile = CFile::MakeFileArray($absPath);
    $arFile['name'] = basename($absPath);
    return $arFile;
}

/** Запомнить ID картинок товара для файла отката. */
function ndRememberFiles($iblockId, $elementId, &$undo)
{
    $row = CIBlockElement::GetList([], ['IBLOCK_ID' => $iblockId, 'ID' => $elementId], false, false, ['ID', 'PREVIEW_PICTURE', 'DETAIL_PICTURE'])->Fetch();
    foreach (['PREVIEW_PICTURE', 'DETAIL_PICTURE'] as $f) {
        if (!empty($row[$f])) {
            $undo['files'][] = (int) $row[$f];
        }
    }
    $rs = CIBlockElement::GetProperty($iblockId, $elementId, [], ['CODE' => 'MORE_PHOTO']);
    while ($a = $rs->Fetch()) {
        if (!empty($a['VALUE'])) {
            $undo['files'][] = (int) $a['VALUE'];
        }
    }
    $undo['files'] = array_values(array_unique($undo['files']));
}

/* ------------------------------------------------------------------- откат */

if (!empty($opts['undo'])) {
    $undoFile = $opts['undo'];
    if (!is_file($undoFile)) {
        die("Файл отката не найден: {$undoFile}\n");
    }
    $data = json_decode((string) file_get_contents($undoFile), true);
    if (!is_array($data)) {
        die("Файл отката не читается: {$undoFile}\n");
    }
    ndLog('Откат: ' . $undoFile);
    foreach (($data['offers'] ?? []) as $id) {
        ndLog("  удаляю ТП {$id}" . ($apply ? (CIBlockElement::Delete($id) ? ' — ок' : ' — ошибка') : ''));
    }
    foreach (($data['elements'] ?? []) as $id) {
        ndLog("  удаляю товар {$id}" . ($apply ? (CIBlockElement::Delete($id) ? ' — ок' : ' — ошибка') : ''));
    }
    if (!empty($data['section'])) {
        ndLog("  удаляю раздел {$data['section']}" . ($apply ? (CIBlockSection::Delete($data['section']) ? ' — ок' : ' — ошибка') : ''));
    }
    ndLog($apply ? 'Готово.' : 'Это прогон без записи, добавьте --apply.');
    exit;
}

/* -------------------------------------------------------------------- работа */

$iblockId = ndIblockByCode('aspro_next_catalog') ?: 19;
$skuIblockId = ndIblockByCode('aspro_next_sku') ?: 20;
$brandIblockId = ndIblockByCode('aspro_next_brands');

$parent = ndSectionByCode($iblockId, 'zabor-iz-dpk');
if (!$parent) {
    die("Не найден раздел zabor-iz-dpk\n");
}
ndLog("ИБ каталога: {$iblockId}, ИБ ТП: {$skuIblockId}");
ndLog("Родительский раздел: {$parent['ID']} {$parent['NAME']}");

$brandId = 0;
if ($brandIblockId) {
    $b = CIBlockElement::GetList([], ['IBLOCK_ID' => $brandIblockId, '=CODE' => 'easydecking'], false, ['ID', 'NAME'])->Fetch();
    if ($b) {
        $brandId = (int) $b['ID'];
        ndLog("Бренд EasyDecking: {$brandId}");
    }
}

$undo = ['section' => 0, 'elements' => [], 'offers' => [], 'files' => []];

/* раздел */
$section = ndSectionByCode($iblockId, $SECTION['CODE']);
if ($section) {
    ndLog("Раздел уже есть: {$section['ID']} {$section['NAME']}");
    $sectionId = (int) $section['ID'];
} else {
    ndLog("Создаю раздел «{$SECTION['NAME']}»");
    $sectionId = 0;
    if ($apply) {
        $bs = new CIBlockSection;
        $sectionId = (int) $bs->Add([
            'IBLOCK_ID' => $iblockId,
            'IBLOCK_SECTION_ID' => (int) $parent['ID'],
            'NAME' => $SECTION['NAME'],
            'CODE' => $SECTION['CODE'],
            'ACTIVE' => 'Y',
            'SORT' => $SECTION['SORT'],
            'DESCRIPTION' => $SECTION['DESCRIPTION'],
            'DESCRIPTION_TYPE' => 'text',
            'IPROPERTY_TEMPLATES' => $SECTION['SEO'],
        ]);
        if (!$sectionId) {
            die("Не удалось создать раздел: {$bs->LAST_ERROR}\n");
        }
        $undo['section'] = $sectionId;
        ndLog("  создан раздел {$sectionId}");
    }
}

/* SEO раздела (обновляем и у существующего) */
if ($sectionId && $apply) {
    (new CIBlockSection)->Update($sectionId, ['IPROPERTY_TEMPLATES' => $SECTION['SEO']]);
    ndLog('  SEO раздела обновлено');
}

/* фото раздела */
if ($sectionId && $apply && $photosDir && !empty($SECTION['PHOTO'])) {
    $cur = CIBlockSection::GetByID($sectionId)->Fetch();
    if ($forcePhotos || empty($cur['PICTURE'])) {
        $file = ndPhotoFile($photosDir . '/' . $SECTION['PHOTO']);
        if ($file) {
            (new CIBlockSection)->Update($sectionId, ['PICTURE' => $file]);
            $cur = CIBlockSection::GetByID($sectionId)->Fetch();
            if (!empty($cur['PICTURE'])) {
                ndLog("  фото раздела: {$cur['PICTURE']}");
            }
        }
    }
}

/* «Длина, мм» в торговых предложениях: значение в списке (enum) и строкой */
$dlinaEnumPropId = 0;
$r = CIBlockProperty::GetList([], ['IBLOCK_ID' => $skuIblockId, 'CODE' => 'DLINA']);
if ($row = $r->Fetch()) {
    $dlinaEnumPropId = (int) $row['ID'];
}
$dlinaEnumId = 0;
if ($dlinaEnumPropId) {
    $e = CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $dlinaEnumPropId, 'VALUE' => '2700'])->Fetch();
    if ($e) {
        $dlinaEnumId = (int) $e['ID'];
    } elseif ($apply) {
        $dlinaEnumId = (int) CIBlockPropertyEnum::Add(['PROPERTY_ID' => $dlinaEnumPropId, 'VALUE' => '2700', 'SORT' => 500]);
    }
}

/* товары */
foreach ($PRODUCTS as $p) {
    ndLog("\nТовар «{$p['NAME']}»");
    $element = ndElementByCode($iblockId, $p['CODE']);

    $photos = [];
    if ($apply && $photosDir) {
        foreach ($p['PHOTOS'] as $f) {
            $file = ndPhotoFile($photosDir . '/' . $f);
            if ($file) {
                $photos[] = $file;
            }
        }
    }

    $propValues = [
        'CML2_ATTRIBUTES' => $p['ATTRS'],
        'PROP_2083' => $p['MATERIAL'],
    ];
    if ($brandId) {
        $propValues['BRAND'] = $brandId;
    }
    if (!empty($p['DLINA'])) {
        $propValues['DLINA'] = $p['DLINA'];
    }

    if ($element) {
        ndLog("  уже есть: {$element['ID']}");
        $elementId = (int) $element['ID'];
        if ($apply) {
            $upd = [
                'NAME' => $p['NAME'],
                'SORT' => $p['SORT'],
                'PREVIEW_TEXT' => $p['PREVIEW_TEXT'],
                'DETAIL_TEXT' => $p['DETAIL_TEXT'],
                'PREVIEW_TEXT_TYPE' => 'text',
                'DETAIL_TEXT_TYPE' => 'html',
                'PROPERTY_VALUES' => $propValues,
            ];
            $needPhotos = $forcePhotos || empty($element['PREVIEW_PICTURE']);
            if ($needPhotos && $photos) {
                $upd['PREVIEW_PICTURE'] = $photos[0];
                $upd['DETAIL_PICTURE'] = $photos[0];
                $upd['PROPERTY_VALUES']['MORE_PHOTO'] = array_slice($photos, 1);
            }
            (new CIBlockElement)->Update($elementId, $upd);
            if ($needPhotos && $photos) {
                ndRememberFiles($iblockId, $elementId, $undo);
            }
        }
    } else {
        if (!$apply) {
            ndLog('  будет создан');
            continue;
        }
        $fields = [
            'IBLOCK_ID' => $iblockId,
            'IBLOCK_SECTION_ID' => $sectionId,
            'NAME' => $p['NAME'],
            'CODE' => $p['CODE'],
            'ACTIVE' => 'Y',
            'SORT' => $p['SORT'],
            'PREVIEW_TEXT' => $p['PREVIEW_TEXT'],
            'DETAIL_TEXT' => $p['DETAIL_TEXT'],
            'PREVIEW_TEXT_TYPE' => 'text',
            'DETAIL_TEXT_TYPE' => 'html',
            'PROPERTY_VALUES' => $propValues,
        ];
        if ($photos) {
            $fields['PREVIEW_PICTURE'] = $photos[0];
            $fields['DETAIL_PICTURE'] = $photos[0];
            $fields['PROPERTY_VALUES']['MORE_PHOTO'] = array_slice($photos, 1);
        }
        $el = new CIBlockElement;
        $elementId = (int) $el->Add($fields);
        if (!$elementId) {
            ndLog("  ! ошибка: {$el->LAST_ERROR}");
            continue;
        }
        $undo['elements'][] = $elementId;
        ndRememberFiles($iblockId, $elementId, $undo);
        ndLog("  создан товар {$elementId}");
    }

    if (!$elementId) {
        continue;
    }

    /* торговое предложение */
    $offerProps = [
        'CML2_LINK' => $elementId,
        'CML2_ARTICLE' => (string) $elementId,
    ];
    if (!empty($p['DLINA']) && $dlinaEnumId) {
        $offerProps['DLINA'] = $dlinaEnumId;       // «Длина, мм» — список
        $offerProps['DLINA_STR'] = $p['DLINA'];    // «Длина, мм» — строка
    }
    $offer = CIBlockElement::GetList([], ['IBLOCK_ID' => $skuIblockId, 'XML_ID' => (string) $elementId], false, ['ID', 'NAME'])->Fetch();
    if ($offer) {
        ndLog("  ТП уже есть: {$offer['ID']}");
        if ($apply) {
            (new CIBlockElement)->Update((int) $offer['ID'], [
                'NAME' => $p['NAME'],
                'ACTIVE' => 'Y',
                'PROPERTY_VALUES' => $offerProps,
            ]);
        }
    } elseif ($apply) {
        $oe = new CIBlockElement;
        $offerId = (int) $oe->Add([
            'IBLOCK_ID' => $skuIblockId,
            'NAME' => $p['NAME'],
            'XML_ID' => (string) $elementId,
            'ACTIVE' => 'Y',
            'SORT' => 100,
            'PROPERTY_VALUES' => $offerProps,
        ]);
        if ($offerId) {
            $undo['offers'][] = $offerId;
            ndLog("  создано ТП {$offerId}");
            if (!CCatalogProduct::GetByID($offerId)) {
                CCatalogProduct::Add([
                    'ID' => $offerId,
                    'QUANTITY' => 0,
                    'QUANTITY_TRACE' => 'N',
                    'CAN_BUY_ZERO' => 'Y',
                ]);
            }
        } else {
            ndLog("  ! ошибка ТП: {$oe->LAST_ERROR}");
        }
    } else {
        ndLog('  будет создано ТП');
    }
}

if ($apply) {
    if (isset($GLOBALS['CACHE_MANAGER'])) {
        $GLOBALS['CACHE_MANAGER']->ClearByTag('iblock_id_' . $iblockId);
        $GLOBALS['CACHE_MANAGER']->ClearByTag('iblock_id_' . $skuIblockId);
        $GLOBALS['CACHE_MANAGER']->ClearByTag('catalog');
    }
    /* Кеш готовых SEO-значений: b_iblock_section_iprop / b_iblock_element_iprop.
       Без его очистки страница может отдавать старые title/h1 даже после правки. */
    if ($sectionId) {
        $DB->Query('DELETE FROM b_iblock_section_iprop WHERE IBLOCK_ID=' . (int) $iblockId . ' AND SECTION_ID=' . (int) $sectionId);
    }
    $changedIds = array_merge($undo['elements'], $undo['offers']);
    if ($changedIds) {
        $DB->Query('DELETE FROM b_iblock_element_iprop WHERE ELEMENT_ID IN (' . implode(',', array_map('intval', $changedIds)) . ')');
    }
    if (class_exists('\Bitrix\Iblock\InheritedProperty\ValuesQueue')) {
        \Bitrix\Iblock\InheritedProperty\ValuesQueue::deleteAll();
    }

    $undoDir = getenv('HOME') ?: dirname($_SERVER['DOCUMENT_ROOT']);
    $undoPath = rtrim($undoDir, '/\\') . '/nd_alum_fence_undo_' . date('Ymd_His') . '.json';
    file_put_contents($undoPath, json_encode($undo, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    ndLog("\nФайл отката: {$undoPath}");
    ndLog('Готово.');
} else {
    ndLog("\nЭто прогон БЕЗ записи. Для записи добавьте --apply.");
}
