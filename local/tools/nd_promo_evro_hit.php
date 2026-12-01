<?php
/**
 * Акция «-15% на террасную доску Latitudo Евро» — метка «Акция» у её товаров
 * (Ирина, 01.12.2026: во вкладке «Акции» на главной карточки Евро есть, а плашки
 * «Акция» нет — раньше метку ставили только ноябрьской акции и CM Decking).
 *
 * Метка — значение «Акция» (XML_ID AKCIYA) свойства «Наши предложения» (HIT)
 * товаров каталога: рисуется плашкой в карточке и участвует в умном фильтре.
 * Остальные значения HIT у товара не трогаем. Состав берём из самой акции —
 * элемента ИБ 17 (свойство LINK_GOODS), поэтому добавленные туда позиции
 * подхватятся повторным запуском.
 *
 * Кому метку добавили, записываем в ~/nd_promo_evro_hit.json (вне www) —
 * rollback снимет её только с них: у кого «Акция» стояла раньше, останется.
 *
 * Акция идёт до 31.12.2026 15:00 — после окончания снять метку:
 *   php nd_promo_evro_hit.php <DOCROOT> rollback
 *
 *   php nd_promo_evro_hit.php <DOCROOT>            — показать, кому добавится
 *   php nd_promo_evro_hit.php <DOCROOT> --apply    — добавить
 *   php nd_promo_evro_hit.php <DOCROOT> rollback   — снять
 */
$_SERVER['DOCUMENT_ROOT'] = rtrim($argv[1] ?? '', '/');
if (!is_dir($_SERVER['DOCUMENT_ROOT'] . '/bitrix')) {
	exit("usage: см. шапку файла\n");
}
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

\Bitrix\Main\Loader::includeModule('iblock');

const ND_PROMO_IBLOCK = 17;
const ND_PROMO_ID = 34816; // «-15% на террасную доску Latitudo Евро»
const ND_CATALOG_IBLOCK = 19;
const ND_PROP = 'HIT';
const ND_XML = 'AKCIYA';

$mode = $argv[2] ?? '';
$log = (getenv('HOME') ?: dirname($_SERVER['DOCUMENT_ROOT'], 2)) . '/nd_promo_evro_hit.json';

$enum = CIBlockPropertyEnum::GetList([], ['IBLOCK_ID' => ND_CATALOG_IBLOCK, 'CODE' => ND_PROP, 'XML_ID' => ND_XML])->Fetch();
if (!$enum) {
	exit("нет значения «Акция» у свойства HIT\n");
}
$akciya = (int)$enum['ID'];

$hitOf = function (int $id): array {
	$vals = [];
	$rs = CIBlockElement::GetProperty(ND_CATALOG_IBLOCK, $id, [], ['CODE' => ND_PROP]);
	while ($v = $rs->Fetch()) {
		if ((int)$v['VALUE'] > 0) {
			$vals[] = (int)$v['VALUE'];
		}
	}
	return $vals;
};
$save = function (int $id, array $vals) {
	CIBlockElement::SetPropertyValuesEx($id, ND_CATALOG_IBLOCK, [ND_PROP => $vals ?: false]);
	\Bitrix\Iblock\PropertyIndex\Manager::updateElementIndex(ND_CATALOG_IBLOCK, $id);
};

if ($mode === 'rollback') {
	$added = is_file($log) ? (array)json_decode(file_get_contents($log), true) : [];
	if (!$added) {
		exit("снимать нечего ($log)\n");
	}
	foreach ($added as $id) {
		$save((int)$id, array_values(array_diff($hitOf((int)$id), [$akciya])));
	}
	CIBlock::clearIblockTagCache(ND_CATALOG_IBLOCK);
	unlink($log);
	exit('метка снята у ' . count($added) . " товаров\n");
}

// товары акции — из её свойства LINK_GOODS
$products = [];
$rs = CIBlockElement::GetProperty(ND_PROMO_IBLOCK, ND_PROMO_ID, [], ['CODE' => 'LINK_GOODS']);
while ($v = $rs->Fetch()) {
	if ((int)$v['VALUE'] > 0) {
		$products[(int)$v['VALUE']] = true;
	}
}
if (!$products) {
	exit("у акции " . ND_PROMO_ID . " не заполнены «Элементы, участвующие в акции»\n");
}

$toAdd = [];
foreach (array_keys($products) as $id) {
	$el = CIBlockElement::GetList([], ['ID' => $id], false, false, ['ID', 'NAME', 'ACTIVE'])->Fetch();
	if (!$el) {
		printf("  !! %d — товара нет\n", $id);
		continue;
	}
	$has = in_array($akciya, $hitOf($id), true);
	printf("  %d %s%s — метка %s\n", $id, trim($el['NAME']),
		$el['ACTIVE'] === 'Y' ? '' : ' [ВЫКЛ]', $has ? 'уже есть' : 'добавится');
	if (!$has) {
		$toAdd[] = $id;
	}
}
echo 'товаров в акции: ' . count($products) . ', добавится: ' . count($toAdd) . "\n";
if ($mode !== '--apply') {
	exit("Прогон без записи. Для записи добавьте --apply\n");
}

$added = is_file($log) ? (array)json_decode(file_get_contents($log), true) : [];
foreach ($toAdd as $id) {
	$save($id, array_merge($hitOf($id), [$akciya]));
	$added[] = $id;
}
file_put_contents($log, json_encode(array_values(array_unique($added))));
CIBlock::clearIblockTagCache(ND_CATALOG_IBLOCK);
echo "готово, список для отката: $log\n";
