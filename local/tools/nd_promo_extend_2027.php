<?php
/**
 * Продление действующих акций до 31.01.2027 (решение Ирины 24.12.2026).
 *
 * Меняет три вещи:
 *  1) дату окончания (ACTIVE_TO) у акций в ИБ 17: бесплатная доставка
 *     EasyDecking (5 регионов), распродажа остатков, беседка-пергола, Latitudo Евро;
 *  2) правила работы с корзиной: №264 (Евро −15%) и комплект пергола+мебель
 *     (XML_ID nd_set_pergola_34833_34834) — им ставится дата окончания 31.01.2027;
 *  3) текст «Срок действия акции» / «Акция действует …» в блоке редактора
 *     (свойство EDITOR1) у бесплатной доставки и Евро.
 *
 * Время окончания сохраняется: Евро — 15:00, остальные — 18:00.
 * Распродажные правила nd_sale_* дат не имеют (живут по ленте metatool) — их не трогаем.
 *
 *   php nd_promo_extend_2027.php <DOCROOT>                  — показать, что будет
 *   php nd_promo_extend_2027.php <DOCROOT> --apply          — применить (с бэкапом)
 *   php nd_promo_extend_2027.php <DOCROOT> rollback         — вернуть значения из бэкапа
 *   ... --backup=/путь/файл.json                            — свой файл бэкапа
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
\Bitrix\Main\Loader::includeModule('catalog');
\Bitrix\Main\Loader::includeModule('sale');

const ND_PROMO_IBLOCK = 17;
const ND_DATE = '31.01.2027';

$promoIds = [27631, 27632, 27633, 27634, 27635, 35265, 33807, 34816];
$evroIds = [34816];

$mode = $argv[2] ?? '';
$backupFile = null;
foreach ($argv as $arg) {
	if (strpos($arg, '--backup=') === 0) {
		$backupFile = substr($arg, 9);
	}
}
$home = getenv('HOME') ?: dirname($_SERVER['DOCUMENT_ROOT'], 2);
$backupFile = $backupFile ?: $home . '/nd_promo_extend_2027_backup.json';

$ruleIds = [264, 265];

$getEditor = function (int $id): string {
	$rs = CIBlockElement::GetProperty(ND_PROMO_IBLOCK, $id, [], ['CODE' => 'EDITOR1']);
	$v = $rs->Fetch();
	return isset($v['VALUE']) ? (string)$v['VALUE'] : '';
};

$newEditor = function (int $id, string $value, ?string &$note = null) use ($evroIds): string {
	if (!in_array($id, [27631, 27632, 27633, 27634, 27635], true) && !in_array($id, $evroIds, true)) {
		return $value;
	}
	if ($value === '') {
		$note = 'текст пуст';
		return '';
	}
	$res = $value;
	if (in_array($id, [27631, 27632, 27633, 27634, 27635], true)) {
		// «Срок действия акции: до 31 декабря 2026 года включительно»
		$res = preg_replace(
			'~до\s+\d{1,2}\s+[а-яё]+\s+20\d{2}(\s*(?:<[^>]+>|&nbsp;|[^\d])*?года включительно)~u',
			'до 31 января 2027$1',
			$value,
			1,
			$cnt
		);
		if (!$cnt) {
			$note = 'не нашла «… года включительно»';
			return $value;
		}
	} elseif (in_array($id, $evroIds, true)) {
		// «Акция действует с 6 по 31 декабря.» → «до конца января 2027» (Ирина, 24.12.2026)
		$res = preg_replace(
			'~Акция действует (?:с 6 по \d{1,2}\s+[а-яё]+(?:\s+\d{4})?|до конца\s+[а-яё]+\s+\d{4})\.?~u',
			'Акция действует до конца января 2027.',
			$value,
			1,
			$cnt
		);
		if (!$cnt) {
			$note = 'не нашла «Акция действует …»';
			return $value;
		}
	}
	return $res;
};

$ruleBy = function (int $id): ?array {
	$r = \Bitrix\Sale\Internals\DiscountTable::getList([
		'select' => ['ID', 'NAME', 'XML_ID', 'ACTIVE', 'ACTIVE_FROM', 'ACTIVE_TO'],
		'filter' => ['=ID' => $id, '=LID' => 's1'],
	])->fetch();
	return $r ?: null;
};

$fmt = function ($dt): string {
	if (!$dt) return 'нет';
	if ($dt instanceof \Bitrix\Main\Type\DateTime) return $dt->format('Y-m-d H:i:s');
	return (string)$dt;
};
$targetForRule = function (int $id, ?array $rule): string {
	if ($id === 264) return ND_DATE . ' 15:00:00';
	if ($rule && !empty($rule['ACTIVE_TO'])) {
		$time = (new DateTime($fmt($rule['ACTIVE_TO'])))->format('H:i:s');
		return ND_DATE . ' ' . $time;
	}
	return ND_DATE . ' 18:00:00';
};

// --- rollback ---
if ($mode === 'rollback') {
	if (!is_file($backupFile)) {
		exit("нет файла бэкапа: $backupFile\n");
	}
	$data = json_decode(file_get_contents($backupFile), true);
	$el = new CIBlockElement();
	foreach ($data['elements'] ?? [] as $id => $row) {
		$r = CIBlockElement::GetList([], ['ID' => (int)$id], false, false, ['ID', 'ACTIVE_TO'])->Fetch();
		if (!$r) {
			echo "элемент $id не найден\n";
			continue;
		}
		$before = (string)$r['ACTIVE_TO'];
		if ($before !== $row['ACTIVE_TO']) {
			$fields = ['ACTIVE_TO' => $row['ACTIVE_TO']];
			if ($row['ACTIVE_TO'] === '') $fields['ACTIVE_TO'] = false;
			if (!$el->Update((int)$id, $fields)) {
				echo "ошибка элемента $id\n";
				continue;
			}
		}
		if (($row['EDITOR1'] ?? '') !== '' && $getEditor((int)$id) !== $row['EDITOR1']) {
			CIBlockElement::SetPropertyValuesEx((int)$id, ND_PROMO_IBLOCK, ['EDITOR1' => $row['EDITOR1']]);
		}
		echo "элемент $id: ACTIVE_TO $before → {$row['ACTIVE_TO']}\n";
	}
	foreach ($data['rules'] ?? [] as $id => $row) {
		$cur = $ruleBy((int)$id);
		if (!$cur) {
			echo "правило $id не найдено\n";
			continue;
		}
		$toSite = $row['ACTIVE_TO'] ? date('d.m.Y H:i:s', strtotime($row['ACTIVE_TO'])) : false;
		$fields = ['ACTIVE_TO' => $toSite];
		$fromBefore = $row['ACTIVE_FROM'] ? date('d.m.Y H:i:s', strtotime($row['ACTIVE_FROM'])) : false;
		if (($row['ACTIVE_FROM'] ?? '') !== $fmt($cur['ACTIVE_FROM'])) {
			$fields['ACTIVE_FROM'] = $fromBefore;
		}
		if (!CSaleDiscount::Update((int)$id, $fields)) {
			global $APPLICATION;
			$ex = $APPLICATION->GetException();
			echo "ошибка правила $id: " . ($ex ? $ex->GetString() : '?') . "\n";
			continue;
		}
		echo "правило $id: → окончание " . ($row['ACTIVE_TO'] ?: 'нет') . "\n";
	}
	foreach ([ND_PROMO_IBLOCK, 19, 20] as $ib) {
		CIBlock::clearIblockTagCache($ib);
	}
	$rs = \Bitrix\Catalog\CatalogIblockTable::getList(['select' => ['IBLOCK_ID']]);
	while ($row = $rs->fetch()) {
		CIBlock::clearIblockTagCache((int)$row['IBLOCK_ID']);
	}
	echo "откат из $backupFile выполнен, кеш сброшен\n";
	exit(0);
}

// --- показать план ---
$planElements = [];
echo "== Акции (ИБ 17)\n";
foreach ($promoIds as $id) {
	$r = CIBlockElement::GetList([], ['ID' => $id, 'IBLOCK_ID' => ND_PROMO_IBLOCK], false, false, ['ID', 'NAME', 'ACTIVE', 'ACTIVE_TO'])->Fetch();
	if (!$r) {
		echo "  !! $id — элемента нет\n";
		continue;
	}
	$to = (string)$r['ACTIVE_TO'];
	$time = $to !== '' ? (new DateTime($to))->format('H:i:s') : '18:00:00';
	$target = ND_DATE . ' ' . $time;
	$editorBefore = $getEditor($id);
	$note = null;
	$editorAfter = $newEditor($id, $editorBefore, $note);
	$planElements[$id] = [
		'name' => $r['NAME'],
		'before' => $to,
		'ACTIVE_TO' => $target,
		'EDITOR1' => $editorAfter,
		'editor_before' => $editorBefore,
	];
	echo "  {$id} {$r['NAME']} [{$r['ACTIVE']}]: $to → $target";
	if ($editorAfter !== $editorBefore) {
		echo " + текст («до …» → 31 января 2027)";
	} elseif ($note) {
		echo " (текст: $note)";
	}
	echo "\n";
}

echo "\n== Правила работы с корзиной (s1)\n";
$planRules = [];
foreach ($ruleIds as $id) {
	$rule = $ruleBy($id);
	if (!$rule) {
		echo "  !! правило $id — не найдено\n";
		continue;
	}
	$target = $targetForRule($id, $rule);
	$planRules[$id] = [
		'name' => $rule['NAME'],
		'ACTIVE_FROM' => $fmt($rule['ACTIVE_FROM']),
		'ACTIVE_TO' => $fmt($rule['ACTIVE_TO']),
		'target' => $target,
		'ACTIVE' => $rule['ACTIVE'],
	];
	echo "  {$id} {$rule['NAME']} [{$rule['ACTIVE']}]: окончание {$fmt($rule['ACTIVE_TO'])} → $target\n";
}
if ($planRules[265]['ACTIVE_TO'] === 'нет') {
	echo "  (у правила 265 даты окончания не было — станет 31.01.2027 18:00:00)\n";
}
echo "  распродажные правила nd_sale_* (лента metatool) дат не имеют — не меняю\n";

if ($mode !== '--apply') {
	exit("\nПрогон без записи. Для записи: --apply\n");
}

// --- запись ---
$backup = ['done_at' => date('c'), 'elements' => [], 'rules' => []];
foreach ($planElements as $id => $p) {
	$backup['elements'][$id] = ['ACTIVE_TO' => $p['before'], 'EDITOR1' => $p['editor_before']];
}
foreach ($planRules as $id => $p) {
	$backup['rules'][$id] = ['ACTIVE_FROM' => $p['ACTIVE_FROM'], 'ACTIVE_TO' => $p['ACTIVE_TO'] === 'нет' ? '' : $p['ACTIVE_TO']];
}
if (!@file_put_contents($backupFile, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))) {
	exit("не смогла записать бэкап $backupFile — ничего не меняю\n");
}
echo "\nбэкап: $backupFile\n";

global $APPLICATION;
$el = new CIBlockElement();
$errors = 0;
foreach ($planElements as $id => $p) {
	if ($p['before'] !== $p['ACTIVE_TO']) {
		if (!$el->Update($id, ['ACTIVE_TO' => $p['ACTIVE_TO']])) {
			echo "  !! ошибка элемента $id: " . $el->LAST_ERROR . "\n";
			$errors++;
			continue;
		}
		echo "элемент $id: окончание {$p['ACTIVE_TO']}\n";
	}
	if ($p['EDITOR1'] !== $p['editor_before'] && $p['EDITOR1'] !== '') {
		CIBlockElement::SetPropertyValuesEx($id, ND_PROMO_IBLOCK, ['EDITOR1' => $p['EDITOR1']]);
		echo "элемент $id: текст обновлён\n";
	}
}
foreach ($planRules as $id => $p) {
	$cur = $ruleBy($id);
	if (!$cur) continue;
	if ($fmt($cur['ACTIVE_TO']) === $p['target']) {
		echo "правило $id: уже до {$p['target']}\n";
		continue;
	}
	if (!CSaleDiscount::Update($id, ['ACTIVE_TO' => $p['target']])) {
		$ex = $APPLICATION->GetException();
		echo "  !! ошибка правила $id: " . ($ex ? $ex->GetString() : '?') . "\n";
		$errors++;
		continue;
	}
	echo "правило $id: окончание {$p['target']}\n";
}

foreach ([ND_PROMO_IBLOCK, 19, 20] as $ib) {
	CIBlock::clearIblockTagCache($ib);
}
$rs = \Bitrix\Catalog\CatalogIblockTable::getList(['select' => ['IBLOCK_ID']]);
while ($row = $rs->fetch()) {
	CIBlock::clearIblockTagCache((int)$row['IBLOCK_ID']);
}
echo "кеш инфоблоков сброшен\n";
if ($errors) {
	exit("готово с ошибками: $errors\n");
}
echo "готово\n";
