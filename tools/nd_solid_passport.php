<?php
/**
 * Технический паспорт Latitudo Солид-152 152х20 — документ в карточках товара и у бренда.
 *
 * Документы карточки — элементы ИБ 13 «Лицензии и сертификаты», привязанные
 * к товару (ИБ 19) свойством INSTRUCTIONS_FILE. Скрипт создаёт элемент
 * с PDF, ставит SORT=2 (сразу после «Гарантии», SORT=1), привязывает его
 * к бренду LATITUDO (страница /brands/latitudo/, блок «Документация») и
 * дописывает в списки четырёх цветов линии, не трогая существующие документы.
 *
 *   php nd_solid_passport.php <DOCUMENT_ROOT> check <backup.json> <pdf>
 *   php nd_solid_passport.php <DOCUMENT_ROOT> apply <backup.json> <pdf>
 *   php nd_solid_passport.php <DOCUMENT_ROOT> rollback <backup.json>
 *
 * Бэкап — вне каталога сайта: списки INSTRUCTIONS_FILE четырёх товаров, ID
 * созданного элемента и файла. Откат удаляет элемент и файл, возвращает списки.
 */

$_SERVER['DOCUMENT_ROOT'] = rtrim($argv[1] ?? '', '/');
if (!is_dir($_SERVER['DOCUMENT_ROOT'] . '/bitrix')) {
	fwrite(STDERR, "usage: php nd_solid_passport.php <DOCUMENT_ROOT> check|apply|rollback <backup.json> [pdf]\n");
	exit(1);
}
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
CModule::IncludeModule('iblock');

const ND_DOC_IB = 13;
const ND_PRODUCT_IB = 19;
const ND_BRAND_LATITUDO = 24936;

const ND_DOC_NAME = 'Технический паспорт Террасная доска Latitudo Солид-152 152х20';
const ND_DOC_CODE = 'tekhnicheskiy-pasport-terrasnaya-doska-latitudo-solid-152-152kh20';
const ND_DOC_SORT = 2;
const ND_FILE_NAME = 'Техпаспорт_Latitudo_Солид-152_152х20.pdf';

$products = [
	28005 => 'Террасная доска Latitudo Солид-152 152х20 Венге Полнотелая',
	28006 => 'Террасная доска Latitudo Солид-152 152х20 Графит Полнотелая',
	28007 => 'Террасная доска Latitudo Солид-152 152х20 Орех Полнотелая',
	28008 => 'Террасная доска Latitudo Солид-152 152х20 Серый Полнотелая',
];

$mode = $argv[2] ?? '';
$backupFile = $argv[3] ?? '';
$pdf = $argv[4] ?? '';
if (!in_array($mode, ['check', 'apply', 'rollback'], true) || $backupFile === '') {
	fwrite(STDERR, "usage: php nd_solid_passport.php <DOCUMENT_ROOT> check|apply|rollback <backup.json> [pdf]\n");
	exit(1);
}

/** Элемент по CODE в ИБ 13 (или 0). */
function ndDocByCode(string $code): int
{
	$r = CIBlockElement::GetList([], ['IBLOCK_ID' => ND_DOC_IB, 'CODE' => $code], false, false, ['ID']);
	$row = $r->GetNext();
	return $row ? (int)$row['ID'] : 0;
}

/** Привязанные документы товара: [ID, ...]. */
function ndProductDocs(int $productId): array
{
	$ids = [];
	$r = CIBlockElement::GetProperty(ND_PRODUCT_IB, $productId, ['sort' => 'asc'], ['CODE' => 'INSTRUCTIONS_FILE']);
	while ($row = $r->Fetch()) {
		$id = (int)($row['VALUE'] ?? 0);
		if ($id > 0) $ids[] = $id;
	}
	return $ids;
}

/** Файлы документа: [['ID'=>..., 'FILE_SIZE'=>..., 'ORIGINAL_NAME'=>...], ...]. */
function ndDocFiles(int $elementId): array
{
	$files = [];
	$r = CIBlockElement::GetProperty(ND_DOC_IB, $elementId, ['sort' => 'asc'], ['CODE' => 'INSTRUCTIONS']);
	while ($row = $r->Fetch()) {
		if (empty($row['VALUE'])) continue;
		$file = CFile::GetFileArray((int)$row['VALUE']);
		$files[] = [
			'ID' => (int)$row['VALUE'],
			'FILE_SIZE' => (int)($file['FILE_SIZE'] ?? 0),
			'ORIGINAL_NAME' => (string)($file['ORIGINAL_NAME'] ?? ''),
		];
	}
	return $files;
}

function ndDocNames(array $ids): string
{
	if (!$ids) return '—';
	$names = [];
	$r = CIBlockElement::GetList([], ['ID' => $ids, 'IBLOCK_ID' => ND_DOC_IB], false, false, ['ID', 'NAME']);
	while ($row = $r->Fetch()) $names[$row['ID']] = $row['NAME'];
	$out = [];
	foreach ($ids as $id) $out[] = $id . ' ' . ($names[$id] ?? '(не найден)');
	return implode('; ', $out);
}

/** Сверка товаров перед записью. */
function ndPassportGuard(array $products): void
{
	$errors = [];
	foreach ($products as $id => $name) {
		$r = CIBlockElement::GetList([], ['ID' => $id, 'IBLOCK_ID' => ND_PRODUCT_IB], false, false, ['ID', 'NAME', 'ACTIVE']);
		$el = $r->GetNext();
		if (!$el) { $errors[] = "не найден товар $id"; continue; }
		if ($el['NAME'] !== $name) $errors[] = "товар $id называется «{$el['NAME']}», ожидали «{$name}»";
		if ($el['ACTIVE'] !== 'Y') $errors[] = "товар $id не активен";
	}
	if ($errors) {
		fwrite(STDERR, "Отказ, ничего не меняю:\n  " . implode("\n  ", $errors) . "\n");
		exit(2);
	}
}

/** Проверка PDF до загрузки. */
function ndPdfCheck(string $path): void
{
	if ($path === '' || !is_file($path)) {
		fwrite(STDERR, "нет файла PDF: $path\n");
		exit(1);
	}
	$size = filesize($path);
	$head = (string)file_get_contents($path, false, null, 0, 5);
	if ($head !== '%PDF-' || $size < 100000) {
		fwrite(STDERR, "это не похоже на PDF: $path ($size байт)\n");
		exit(1);
	}
}

if ($mode === 'rollback') {
	$backup = json_decode((string)file_get_contents($backupFile), true);
	if (!is_array($backup) || empty($backup['products'])) {
		fwrite(STDERR, "бэкап не прочитан: $backupFile\n");
		exit(1);
	}
	foreach ($backup['products'] as $id => $docs) {
		CIBlockElement::SetPropertyValuesEx((int)$id, ND_PRODUCT_IB, ['INSTRUCTIONS_FILE' => $docs ?: false]);
		echo "товар $id: документов " . count($docs) . "\n";
	}
	$docId = (int)($backup['element_id'] ?? 0);
	$fileId = (int)($backup['file_id'] ?? 0);
	if ($docId > 0) {
		// Штатное удаление может упасть на отсутствующей таблице каталога
		// b_catalog_exported_product (её нет и на проде — общая проблема БД,
		// к этой задаче отношения не имеет). Тогда документ деактивируем:
		// из карточек, поиска и списков он исчезает, файл остаётся для разбора.
		$deleted = false;
		$error = '';
		try {
			$el = new CIBlockElement();
			$deleted = (bool)$el->Delete($docId);
		} catch (\Throwable $e) {
			$error = trim(strip_tags($e->getMessage()));
			$error = preg_replace('/\s+/', ' ', mb_substr($error, 0, 200));
		}
		$still = CIBlockElement::GetList([], ['ID' => $docId, 'IBLOCK_ID' => ND_DOC_IB], false, false, ['ID'])->GetNext();
		if (!$still) {
			echo "удалён документ $docId\n";
			if ($fileId > 0) {
				CFile::Delete($fileId);
				echo "удалён файл $fileId\n";
			}
		} else {
			$elUpdate = new CIBlockElement();
			$deactivated = $elUpdate->Update($docId, [
				'ACTIVE' => 'N',
				'CODE' => ND_DOC_CODE . '-otkat',
				'NAME' => ND_DOC_NAME . ' (откат)',
			]);
			if ($deactivated) {
				CIBlockElement::SetPropertyValuesEx($docId, ND_DOC_IB, ['BRAND' => false]);
				echo "документ $docId деактивирован (штатное удаление недоступно"
					. ($error !== '' ? ": $error" : '') . "), файл $fileId оставлен\n";
			} else {
				fwrite(STDERR, "документ $docId не удалён и не деактивирован: {$elUpdate->LAST_ERROR}\n");
			}
		}
	}
	CIBlock::clearIblockTagCache(ND_DOC_IB);
	CIBlock::clearIblockTagCache(ND_PRODUCT_IB);
	echo "Откат выполнен, кеш инфоблоков сброшен.\n";
	exit(0);
}

ndPassportGuard($products);

$existingId = ndDocByCode(ND_DOC_CODE);
$existingName = 0;
$r = CIBlockElement::GetList([], ['IBLOCK_ID' => ND_DOC_IB, 'NAME' => ND_DOC_NAME], false, false, ['ID']);
if ($row = $r->GetNext()) $existingName = (int)$row['ID'];

echo "== ТОВАРЫ ==\n";
foreach ($products as $id => $name) {
	echo "$id  $name\n    документы: " . ndDocNames(ndProductDocs($id)) . "\n";
}
echo "\n== НОВЫЙ ДОКУМЕНТ ==\n";
echo "Название: " . ND_DOC_NAME . "\nКод: " . ND_DOC_CODE . "\nSORT: " . ND_DOC_SORT . " (после «Гарантии», SORT=1)\n";
echo "Бренд: LATITUDO #" . ND_BRAND_LATITUDO . " (блок «Документация» на /brands/latitudo/)\n";
echo "Файл: " . ($pdf ?: '—') . ($pdf && is_file($pdf) ? ' (' . number_format(filesize($pdf) / 1048576, 1, ',', ' ') . ' МБ)' : '') . "\n";
echo "Уже есть по коду: " . ($existingId ? "#$existingId" : 'нет') . "; по названию: " . ($existingName ? "#$existingName" : 'нет') . "\n";

if ($mode === 'check') {
	ndPdfCheck($pdf);
	exit(0);
}

if ($existingId || $existingName) {
	fwrite(STDERR, "Документ с таким кодом или названием уже существует — ничего не меняю.\n");
	exit(2);
}
ndPdfCheck($pdf);

$el = new CIBlockElement();
$fileArray = CFile::MakeFileArray($pdf);
$fileArray['name'] = ND_FILE_NAME;
$docId = (int)$el->Add([
	'IBLOCK_ID' => ND_DOC_IB,
	'ACTIVE' => 'Y',
	'NAME' => ND_DOC_NAME,
	'CODE' => ND_DOC_CODE,
	'SORT' => ND_DOC_SORT,
	'PROPERTY_VALUES' => [
		'INSTRUCTIONS' => [$fileArray],
		'BRAND' => [ND_BRAND_LATITUDO],
	],
]);
if ($docId <= 0) {
	fwrite(STDERR, "не создан документ: {$el->LAST_ERROR}\n");
	exit(3);
}
$el->Update($docId, ['XML_ID' => (string)$docId]);
$files = ndDocFiles($docId);
$fileId = (int)($files[0]['ID'] ?? 0);
echo "\nсоздан документ #$docId, файл #$fileId\n";

$backup = [
	'created' => date('c'),
	'host' => gethostname(),
	'name' => ND_DOC_NAME,
	'element_id' => $docId,
	'file_id' => $fileId,
	'products' => [],
];
foreach (array_keys($products) as $id) $backup['products'][$id] = ndProductDocs($id);
$dir = dirname($backupFile);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
	fwrite(STDERR, "не создать каталог для бэкапа: $dir\n");
	exit(1);
}
file_put_contents($backupFile, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo "бэкап связей: $backupFile\n";

foreach (array_keys($products) as $id) {
	$docs = ndProductDocs($id);
	if (!in_array($docId, $docs, true)) $docs[] = $docId;
	CIBlockElement::SetPropertyValuesEx($id, ND_PRODUCT_IB, ['INSTRUCTIONS_FILE' => $docs]);
	echo "товар $id: документов " . count($docs) . "\n";
}

CIBlock::clearIblockTagCache(ND_DOC_IB);
CIBlock::clearIblockTagCache(ND_PRODUCT_IB);

echo "\n== ПРОВЕРКА ПОСЛЕ ЗАПИСИ ==\n";
$bad = [];
foreach (array_keys($products) as $id) {
	$docs = ndProductDocs($id);
	$ok = in_array($docId, $docs, true);
	printf("%d  документов %d, паспорт %s\n", $id, count($docs), $ok ? 'привязан' : 'НЕ ПРИВЯЗАН');
	if (!$ok) $bad[] = $id;
}
$files = ndDocFiles($docId);
printf("документ %d: файлов %d, размер %d байт\n", $docId, count($files), $files[0]['FILE_SIZE'] ?? 0);
if ($bad || !$files) {
	fwrite(STDERR, "\nПроблемы; откат: php " . __FILE__ . " " . $_SERVER['DOCUMENT_ROOT'] . " rollback $backupFile\n");
	exit(3);
}
echo "\nГотово. Кеш инфоблоков сброшен.\n";
