<?
/**
 * Панель над списком товаров — новый дизайн.
 * Макет: Figma «Категория» 20464:371289 — слева чипы посадочных страниц,
 * справа выпадающий список сортировки.
 *
 * Копия sort.php: логика сортировки (параметры sort/order, подмена адреса
 * через sotbit.seometa, перевод PRICE → PROPERTY_MINIMUM_PRICE) прежняя,
 * поменялась только разметка. Здесь же выбирается шаблон карточек.
 */
$display = "blockcolors";
$template = "catalog_blockcolors_newdesign";

$sort = "sort";
$sort_order = 'asc';

if($_REQUEST["sort"]){
	$sort = ToUpper($_REQUEST["sort"]);
}
if($_REQUEST["order"]){
	$sort_order = $_REQUEST["order"];
}

$sortArr = array(
	'CHEAPER' => array(
		'title' => 'Сначала дешёвые',
		'key' => 'PRICE',
		'order' => 'asc',
	),
	'EXPENSIVE' => array(
		'title' => 'Сначала дорогие',
		'key' => 'PRICE',
		'order' => 'desc',
	),
);

$bSotbit = \Bitrix\Main\Loader::includeModule('sotbit.seometa');

/**
 * Адрес с параметрами сортировки. Если у страницы есть ЧПУ-двойник из
 * sotbit.seometa, подменяем путь — иначе сортировка уводит с посадочной.
 */
$ndSortUrl = function($params) use ($APPLICATION, $bSotbit){
	$url = $APPLICATION->GetCurPageParam($params, array('sort', 'order'));
	$url = str_replace('+', '%2B', $url);
	$urlPath = parse_url($url, PHP_URL_PATH);

	if($bSotbit && $urlPath){
		$row = \Sotbit\Seometa\Orm\SeometaUrlTable::getRow(array(
			'filter' => array('=REAL_URL' => $urlPath),
			'select' => array('NEW_URL'),
			'cache' => array('ttl' => 300),
		));

		if($row && $row['NEW_URL']){
			$url = str_replace($urlPath, $row['NEW_URL'], $url);
		}
	}

	return $url;
};

// текущий выбор — заголовок выпадашки
$ndCurrentSortTitle = 'По популярности';
foreach($sortArr as $value){
	if($sort == $value['key'] && $sort_order == $value['order']){
		$ndCurrentSortTitle = $value['title'];
	}
}

// чипы посадочных страниц собираются в list_elements_1.php — здесь только печатаем
$ndTagsHtml = isset($GLOBALS['ND_CATALOG_TAGS_HTML']) ? trim($GLOBALS['ND_CATALOG_TAGS_HTML']) : '';
?>
<div class="sort_header nd-catlist-sort view_<?=$display?><?=(!empty($GLOBALS['ND_VIEW_SWITCH']) ? ' nd-catlist-sort--viewsw' : '')?>">
	<?/* «Найдено N» на поиске (Ирина, 2026-08-12): по макету стоит в этой же
	   строке слева, на одном уровне с сортировкой. Цифру печатает список —
	   отдаёт её в отложенную область `nd_search_count`; флаг ND_SEARCH_COUNT
	   поднимает шаблон catalog.search/main, так что в разделе каталога тут
	   по-прежнему ничего не появляется. */?>
	<?if(!empty($GLOBALS['ND_SEARCH_COUNT'])):?>
		<div class="nd-catlist-sort__found"><?$APPLICATION->ShowViewContent('nd_search_count');?></div>
	<?endif;?>

	<div class="nd-catlist-sort__tags"><?=$ndTagsHtml?></div>

	<?/* Кнопка «Фильтры» из мобильного макета. Своей панели фильтра не заводим —
	   жмём штатный триггер темы (.filter_opener), он открывает ту же шторку. */?>
	<?/* Раздел без фильтра — флаг ставит page_blocks/list_elements_1.php. */?>
	<?if(empty($GLOBALS['ND_HIDE_FILTER'])):?>
	<span class="nd-catlist-sort__filter" data-nd-filter-opener>Фильтры</span>
	<?endif;?>

	<?/* На поиске сортировки нет (Ирина, 7 сентября 2026): выдачу там строит
	   свой поиск по релевантности, и «сначала дешёвые» ломало бы этот
	   порядок. Флаг ставит шаблон catalog.search/main; сами переменные
	   сортировки ниже считаются как обычно — список без них не соберётся. */?>
	<?/* «Плитка / список» – пока только в «Распродаже» (флаг ставит include/sale_groups_newdesign.php).
	   Вид – класс nd-view-list на <html>, плитка по умолчанию. Выбор запоминался в localStorage
	   и применялся на всех разделах при каждом заходе — Ирина 08.12.2026 попросила не запоминать:
	   каждая страница открывается плиткой, переключение действует только до перезагрузки.
	   Клик – js/newdesign-catalog.js. */?>
	<?if(!empty($GLOBALS['ND_VIEW_SWITCH'])):?>
	<div class="nd-viewsw" role="group" aria-label="Вид списка">
		<button type="button" class="nd-viewsw__btn nd-viewsw__btn--tile" data-nd-view="tile" title="Плиткой" aria-label="Плиткой">
			<svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true"><path fill="currentColor" d="M2 2h7v7H2zm9 0h7v7h-7zM2 11h7v7H2zm9 0h7v7h-7z"/></svg>
		</button>
		<button type="button" class="nd-viewsw__btn nd-viewsw__btn--list" data-nd-view="list" title="Списком" aria-label="Списком">
			<svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true"><path fill="currentColor" d="M2 3h4v4H2zm6 1h10v2H8zM2 8h4v4H2zm6 1h10v2H8zM2 13h4v4H2zm6 1h10v2H8z"/></svg>
		</button>
	</div>
	<script data-skip-moving="true">try{localStorage.removeItem('nd_sale_view')}catch(e){}</script>
	<?endif;?>

	<?if(empty($GLOBALS['ND_HIDE_SORT'])):?>
	<div class="nd-catlist-sort__select">
		<span class="nd-catlist-sort__current"><?=$ndCurrentSortTitle?></span>
		<div class="nd-catlist-sort__list">
			<a href="<?=$ndSortUrl("")?>" class="<?=($sort !== 'PRICE' ? 'current' : '')?>" rel="nofollow">По популярности</a>
			<?foreach($sortArr as $value):?>
				<a href="<?=$ndSortUrl('sort='.$value["key"].'&order='.$value['order'])?>"
				   class="<?=(($sort == $value['key'] && $sort_order == $value['order']) ? 'current' : '')?>" rel="nofollow"><?=$value['title']?></a>
			<?endforeach;?>
		</div>
	</div>

	<?/* Мобильная шторка «Сортировка» (макет 22.09.2026: снизу, радиокнопки,
	   «Закрыть»). Те же ссылки, что в выпадашке; скрипт переносит шторку
	   в body и открывает её вместо выпадашки на ширине до 767px. */?>
	<div class="nd-sheet nd-sheet--bottom nd-sortsheet" id="nd-sheet-sort" hidden>
		<div class="nd-sheet__overlay" data-nd-sort-close></div>
		<div class="nd-sheet__panel">
			<div class="nd-sheet__head">
				<span class="nd-sheet__grip"></span>
				<div class="nd-sheet__headrow">
					<span class="nd-sheet__title">Сортировка</span>
					<button class="nd-sheet__closetext" type="button" data-nd-sort-close>Закрыть</button>
				</div>
			</div>
			<?/* Выбор отмечает кружок, переход — по кнопке «Применить» (Ирина, 23.09.2026):
			     раньше касание пункта сразу перезагружало страницу, и было неясно,
			     что выбралось. Без JS ссылки работают как прежде. */?>
			<div class="nd-sortsheet__list">
				<a href="<?=$ndSortUrl("")?>" class="nd-sortsheet__opt<?=($sort !== 'PRICE' ? ' current' : '')?>" rel="nofollow">По популярности</a>
				<?foreach($sortArr as $value):?>
					<a href="<?=$ndSortUrl('sort='.$value["key"].'&order='.$value['order'])?>"
					   class="nd-sortsheet__opt<?=(($sort == $value['key'] && $sort_order == $value['order']) ? ' current' : '')?>" rel="nofollow"><?=$value['title']?></a>
				<?endforeach;?>
			</div>
			<button class="nd-sortsheet__apply" type="button" data-nd-sort-apply hidden>Применить</button>
		</div>
	</div>
	<?endif;?>
</div>
<?
if($sort == "PRICE"){
	$sort = 'PROPERTY_MINIMUM_PRICE';
}
?>
