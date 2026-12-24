<?php
/**
 * Свойства «Схема проезда к офису» и «Схема проезда к складу» в инфоблоке
 * «Магазины» (ИБ 10). Картинки схем открываются во всплывающем окне на
 * странице контактов по ссылке «Схема проезда».
 *
 * Скрипт идемпотентен: существующие свойства не пересоздаются.
 *
 *     php local/tools/nd_contacts_scheme_props.php --dry
 *     php local/tools/nd_contacts_scheme_props.php
 */

if (PHP_SAPI !== 'cli') {
    die('CLI only');
}

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);

$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

if (!CModule::IncludeModule('iblock')) {
    die("Модуль iblock не подключён\n");
}

$dry = isset(getopt('', ['dry'])['dry']);

$IBLOCK_ID = 10;
$props = [
    [
        'CODE' => 'SCHEME_OFFICE',
        'NAME' => 'Схема проезда к офису',
        'SORT' => 670,
    ],
    [
        'CODE' => 'SCHEME_SKLAD',
        'NAME' => 'Схема проезда к складу',
        'SORT' => 671,
    ],
];

foreach ($props as $prop) {
    $exists = CIBlockProperty::GetList([], ['IBLOCK_ID' => $IBLOCK_ID, 'CODE' => $prop['CODE']])->Fetch();
    if ($exists) {
        echo "Есть: {$prop['CODE']} (ID {$exists['ID']})\n";
        continue;
    }
    echo ($dry ? '[dry] ' : '') . "Создать: {$prop['CODE']} – {$prop['NAME']}\n";
    if ($dry) {
        continue;
    }
    $arFields = [
        'IBLOCK_ID' => $IBLOCK_ID,
        'NAME' => $prop['NAME'],
        'ACTIVE' => 'Y',
        'SORT' => $prop['SORT'],
        'CODE' => $prop['CODE'],
        'PROPERTY_TYPE' => 'F',
        'MULTIPLE' => 'N',
        'FILE_TYPE' => 'jpg, jpeg, png, webp, gif',
        'HINT' => 'Открывается во всплывающем окне на странице контактов по ссылке «Схема проезда».',
    ];
    $el = new CIBlockProperty();
    $id = $el->Add($arFields);
    if (!$id) {
        echo "Ошибка {$prop['CODE']}: {$el->LAST_ERROR}\n";
        exit(1);
    }
    echo "  создано, ID {$id}\n";
}
