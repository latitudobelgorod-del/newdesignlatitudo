<? if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die(); ?>
<?
/**
 * Контакты региона (Москва, Воронеж, Белгород, Краснодар, Ростов) в новом дизайне.
 * Вариант 1Б: обложка с H1, галерея со стрелками, «Как нас найти», менеджеры
 * филиалов, способы связи, форма и частые вопросы, преимущества и нижний баннер.
 *
 * Данные, микроразметка и формы – из текущего инфоблока контактов. Подмена
 * телефона и почты по utm в шаблоне отключена (решение 24.11.2026), поэтому
 * выводим свойства PHONE / EMAIL как есть.
 *
 * Кнопка «Заказать пропуск» – только у московского офиса.
 * Карты 2ГИС (TWO_GIS_CONSTR_OFFICE / TWO_GIS_CONSTR_SKLAD) приходят готовыми
 * iframe из result_modifier; переключатель работает через script.js.
 */
$this->setFrameMode(true);

if (!$arResult['ITEMS']) {
	return;
}

$ndIco = SITE_TEMPLATE_PATH.'/images/newdesign/contacts/';
$ndIcoAdv = $ndIco.'icons/';
$ndTel = static function ($phone) {
	return 'tel:'.preg_replace('/[^0-9+]/', '', $phone);
};

global $arRegion;
?>
<? foreach ($arResult['ITEMS'] as $arItem): ?>
	<?
	$this->AddEditAction($arItem['ID'], $arItem['EDIT_LINK'], CIBlock::GetArrayByID($arItem['IBLOCK_ID'], 'ELEMENT_EDIT'));

	$props = $arItem['DISPLAY_PROPERTIES'];
	$ndId = (int) $arItem['ID'];

	$phones = [];
	if (!empty($props['PHONE']['VALUE'])) {
		$phones = (array) $props['PHONE']['VALUE'];
	}

	$ndMail = $props['EMAIL']['DISPLAY_VALUE'] ?? '';
	$city = (string) ($arItem['ND_CITY'] ?? '');
	$ndCityLower = mb_strtolower(trim($city));
	$ndIsMoscow = ($ndCityLower === 'москва');
	$hasStore = !empty($props['ADDRESS_SKLAD']) || !empty($props['SCHEDULE_SKLAD']);
	$maps = $arItem['ND_MAPS'] ?? [];
	$gallery = $arItem['ND_GALLERY'] ?? [];
	$galleryFull = $arItem['ND_GALLERY_FULL'] ?? [];
	$heroSrc = $galleryFull[0] ?? ($gallery[0] ?? '');

	/* Микроразметка: абсолютный адрес сайта, первое фото офиса и координаты. */
	$ndHost = 'https://'.$_SERVER['HTTP_HOST'];
	$ndOrgImage = !empty($galleryFull) ? $ndHost.reset($galleryFull)
		: (!empty($gallery) ? $ndHost.reset($gallery) : '');
	$ndGeo = [];
	$ndMapValue = trim((string) ($arItem['PROPERTIES']['MAP']['VALUE'] ?? ''));
	if (preg_match('/^(-?\d+\.?\d*)\s*,\s*(-?\d+\.?\d*)$/', $ndMapValue, $m)) {
		$ndGeo = [$m[1], $m[2]];
	}

	$ndTitle = $arItem['IPROPERTY_VALUES']['ELEMENT_PAGE_TITLE'] ?: $arItem['NAME'];
	$ndOfficeLead = $ndIsMoscow
		? 'Офис и шоурум находятся в бизнес-парке Румянцево, склад – в Домодедово. Переключите точку на карте, чтобы посмотреть схему проезда.'
		: 'Офис и склад компании в г. '.$city.'. Переключите точку на карте, чтобы посмотреть схему проезда.';

	$ndMapLabels = [];
	foreach ($maps as $map) {
		$ndIsStoreMap = (($map['TYPE'] ?? '') === 'store');
		if ($ndIsMoscow) {
			$ndMapLabels[] = $ndIsStoreMap ? 'Склад в Домодедово' : 'Офис в Румянцево';
		} else {
			$ndMapLabels[] = ($ndIsStoreMap ? 'Склад' : 'Офис').($city ? ' в г. '.$city : '');
		}
	}

	$ndStoreAddress = trim(strip_tags(html_entity_decode((string) ($props['ADDRESS_SKLAD']['DISPLAY_VALUE'] ?? ''))));
	$ndOfficeAddress = trim(strip_tags(html_entity_decode((string) ($arItem['PROPERTIES']['ADDRESS']['VALUE'] ?? ''))));

	$ndCoverLabel = $ndIsMoscow
		? 'Москва · Бизнес-парк Румянцево'
		: ($city ? $city.' · офис и шоурум' : 'Офис и шоурум');
	$ndCoverDesc = 'Покажем образцы материалов, поможем подобрать ДПК и рассчитать проект.';
	$ndCoverChips = [];
	$ndScheduleHtml = (string) ($props['SCHEDULE']['VALUE']['TEXT'] ?? '');
	if ($ndScheduleHtml !== '') {
		$ndScheduleHtml = html_entity_decode($ndScheduleHtml, ENT_QUOTES, 'UTF-8');
		$ndScheduleText = strip_tags(preg_replace('/<br\s*\/?>|<\/(p|div|li)>/i', "\n", $ndScheduleHtml));
		foreach (preg_split('/\r\n|\r|\n/', $ndScheduleText) as $ndLine) {
			$ndLine = trim($ndLine);
			if ($ndLine !== '') {
				$ndCoverChips[] = $ndLine;
			}
		}
	}
	if ($ndIsMoscow) {
		$ndCoverChips[] = 'Киевское шоссе, 22-й км';
	}

	$ndFaq = [];
	if ($ndIsMoscow) {
		$ndFaq[] = [
			'q' => 'Как добраться до офиса?',
			'a' => 'Офис находится в бизнес-парке Румянцево на Киевском шоссе, 22-й км, корпус Г, этаж 6, офис 635Г. Удобнее всего ехать от станций метро Румянцево, Солнцево, Саларьево или Говорово.',
		];
		$ndFaq[] = [
			'q' => 'Нужен ли пропуск для въезда?',
			'a' => 'Да, для въезда в бизнес-парк нужен пропуск. Закажите его на этой странице заранее, а с собой возьмите паспорт или водительские права.',
		];
	} else {
		$ndFaq[] = [
			'q' => 'Как добраться до офиса?',
			'a' => 'Адрес офиса: '.($ndOfficeAddress ?: $city).'. Схема проезда есть на карте выше.',
		];
	}
	$ndFaq[] = [
		'q' => 'Можно ли приехать без записи?',
		'a' => 'В рабочее время офис открыт для посетителей. Чтобы вас встретил свободный менеджер, лучше позвонить заранее и договориться о визите.',
	];
	$ndFaq[] = [
		'q' => 'Как получить образцы материалов?',
		'a' => 'Образцы можно посмотреть в шоуруме или обсудить отправку с менеджером по телефону. Подскажем, какие образцы подойдут под вашу задачу.',
	];
	if ($hasStore) {
		$ndFaq[] = [
			'q' => 'Можно ли забрать заказ со склада?',
			'a' => 'Склад находится по адресу: '.($ndStoreAddress ?: 'адрес склада уточняйте у менеджера').'. Самовывоз согласуйте с менеджером заранее, чтобы заказ подготовили к вашему приезду.',
		];
	}

	$ndStaff = [
		['name' => 'Надежда Иванова', 'role' => 'Менеджер по продажам', 'img' => 'nadezhda-ivanova.jpg'],
		['name' => 'Максим Галайчук', 'role' => 'Менеджер по продажам', 'img' => 'maksim-galaychuk.jpg'],
		['name' => 'Евгений Корнилов', 'role' => 'Менеджер по продажам', 'img' => 'evgeniy-kornilov.jpg'],
		['name' => 'Валентина Гаврикова', 'role' => 'Менеджер по продажам', 'img' => 'valentina-gavrikova.jpg'],
		['name' => 'Евгений Епишкин', 'role' => 'Менеджер по продажам', 'img' => 'evgeniy-epishkin.jpg'],
		['name' => 'Ольга Малёваная', 'role' => 'Менеджер по продажам', 'img' => 'olga-malevanaya.jpg'],
		['name' => 'Максим Жданов', 'role' => 'Менеджер по продажам', 'img' => 'maksim-zhdanov.jpg'],
		['name' => 'Александр Стребков', 'role' => 'Менеджер по продажам', 'img' => 'aleksandr-strebkov.jpg'],
		['name' => 'Соня Абу Шинар', 'role' => 'Менеджер по продажам', 'img' => 'sonya-abu-shinar.jpg'],
		['name' => 'Елена Королева', 'role' => 'Менеджер по продажам', 'img' => 'elena-koroleva.jpg'],
		['name' => 'Ксения Пантелеева', 'role' => 'Менеджер по продажам', 'img' => ''],
		['name' => 'Арина Педяш', 'role' => 'Менеджер по продажам', 'img' => 'arina-pedyash.jpg'],
		['name' => 'Сергей Коваленко', 'role' => 'Менеджер по продажам', 'img' => 'sergey-kovalenko.jpg'],
		['name' => 'Роман Полищук', 'role' => 'Менеджер по продажам', 'img' => 'roman-polishchuk.jpg'],
		['name' => 'Татьяна Ткачук', 'role' => 'Менеджер по продажам', 'img' => 'tatyana-tkachuk.jpg'],
		['name' => 'Вера Чуркина', 'role' => 'Менеджер по продажам', 'img' => ''],
		['name' => 'Михаил Бабенко', 'role' => 'Менеджер по продажам', 'img' => 'mikhail-babenko.jpg'],
		['name' => 'Марина Кучерова', 'role' => 'Менеджер по продажам', 'img' => ''],
		['name' => 'Микаэлла Лялина', 'role' => 'Менеджер по продажам', 'img' => 'mikaela-lyalina.jpg'],
		['name' => 'Эльвира Палютина', 'role' => 'Менеджер по продажам', 'img' => 'elvira-palyutina.jpg'],
	];
	$ndStaff = array_merge(
		array_values(array_filter($ndStaff, static function ($person) {
			return !empty($person['img']);
		})),
		array_values(array_filter($ndStaff, static function ($person) {
			return empty($person['img']);
		}))
	);

	$ndAdvantages = [
		['icon' => 'Shield_1.svg', 'title' => 'Гарантия лучшей цены', 'text' => 'Гарантия лучшей цены на продукцию из ДПК.'],
		['icon' => 'Shield_2.svg', 'title' => 'Качественные материалы', 'text' => 'Проверенные временем, качественные материалы.'],
		['icon' => 'Shield_3.svg', 'title' => 'Опытные специалисты', 'text' => 'Опытные технические специалисты и монтажники.'],
		['icon' => 'Shield_4.svg', 'title' => 'Сервис полного цикла', 'text' => 'Замер, расчет, доставка и монтаж в одной компании.'],
	];
	?>
	<?/* Обёртка maxwidth-theme обязательна: у /contacts/ в .section.php стоит WIDE_PAGE=Y. */?>
	<div class="maxwidth-theme">
		<div class="nd-region" id="<?= $this->GetEditAreaId($arItem['ID']) ?>" itemscope itemtype="https://schema.org/LocalBusiness">
			<meta itemprop="name" content="Латитудо">
			<meta itemprop="description" content="<?= htmlspecialcharsbx($ndTitle) ?>">
			<link itemprop="url" href="<?= $ndHost.$APPLICATION->GetCurPage(false) ?>">
			<link itemprop="logo" href="<?= $ndHost ?>/images/company/logo.svg">
			<? if ($ndOrgImage): ?><link itemprop="image" href="<?= $ndOrgImage ?>"><? endif; ?>
			<? if ($ndGeo): ?>
				<span itemprop="geo" itemscope itemtype="https://schema.org/GeoCoordinates" class="nd-region__geo">
					<meta itemprop="latitude" content="<?= $ndGeo[0] ?>">
					<meta itemprop="longitude" content="<?= $ndGeo[1] ?>">
				</span>
			<? endif; ?>

			<? if ($heroSrc): ?>
				<div class="nd-region__cover">
					<img class="nd-region__cover-img" src="<?= $heroSrc ?>" alt="<?= htmlspecialcharsbx($arItem['NAME']) ?> – фото офиса" fetchpriority="high">
					<div class="nd-region__cover-body">
						<div class="nd-region__cover-text">
							<span class="nd-region__cover-label"><?= htmlspecialcharsbx($ndCoverLabel) ?></span>
							<h1 id="pagetitle" class="nd-region__h1 nd-region__cover-title"><?= $ndTitle ?></h1>
							<p class="nd-region__cover-desc"><?= htmlspecialcharsbx($ndCoverDesc) ?></p>
							<? if ($ndCoverChips): ?>
								<div class="nd-region__cover-chips">
									<? foreach ($ndCoverChips as $ndChip): ?>
										<span class="nd-region__chip"><?= htmlspecialcharsbx($ndChip) ?></span>
									<? endforeach; ?>
								</div>
							<? endif; ?>
						</div>
						<div class="nd-region__cover-actions">
							<? if ($phones): ?><a class="nd-region__btn nd-region__btn--red" href="<?= $ndTel($phones[0]) ?>">Позвонить</a><? endif; ?>
							<button class="nd-region__btn nd-region__btn--white animate-load" type="button" data-event="jqm" data-param-form_id="MAINFORM" data-name="ndContactsCoverCall" data-nd-form-title="Заказать звонок">Заказать звонок</button>
						</div>
						<? if ($phones): ?>
							<div class="nd-region__cover-contact">
								<span class="nd-region__cover-label">Свяжитесь с нами</span>
								<a class="nd-region__cover-phone" href="<?= $ndTel($phones[0]) ?>"><?= htmlspecialcharsbx($phones[0]) ?></a>
							</div>
						<? endif; ?>
					</div>
				</div>
			<? else: ?>
				<div class="nd-region__head">
					<h1 id="pagetitle" class="nd-region__h1"><?= $ndTitle ?></h1>
				</div>
			<? endif; ?>

			<? if ($gallery): ?>
				<div class="nd-region__gallery-block" data-nd-gallery>
					<div class="nd-region__gallery-head">
						<span class="nd-region__gallery-label">Фото офиса и шоурума</span>
						<div class="nd-region__gallery-controls">
							<span class="nd-region__gallery-counter"><span data-nd-gallery-current>1</span>/<span><?= count($gallery) ?></span> фото</span>
							<span class="nd-region__gallery-sep" aria-hidden="true">·</span>
							<button type="button" class="nd-region__view-btn is-active" data-nd-gallery-view="slider" aria-label="Показать по одному фото" aria-pressed="true" title="Слайдер">
								<svg width="18" height="18" viewBox="0 0 18 18" fill="none" aria-hidden="true"><rect x="1" y="3" width="16" height="12" rx="1" stroke="currentColor" stroke-width="1.5"/></svg>
							</button>
							<button type="button" class="nd-region__view-btn" data-nd-gallery-view="grid" aria-label="Показать все фото сеткой" aria-pressed="false" title="Сетка">
								<svg width="18" height="18" viewBox="0 0 18 18" fill="none" aria-hidden="true"><rect x="1" y="1" width="7" height="7" rx="1" stroke="currentColor" stroke-width="1.5"/><rect x="10" y="1" width="7" height="7" rx="1" stroke="currentColor" stroke-width="1.5"/><rect x="1" y="10" width="7" height="7" rx="1" stroke="currentColor" stroke-width="1.5"/><rect x="10" y="10" width="7" height="7" rx="1" stroke="currentColor" stroke-width="1.5"/></svg>
							</button>
						</div>
					</div>
					<div class="nd-region__gallery-view nd-region__gallery-view--slider" data-nd-gallery-slider>
						<div class="nd-region__slides">
							<? foreach ($gallery as $ndShotIdx => $src): ?>
								<a class="nd-region__slide<?= $ndShotIdx === 0 ? ' is-active' : '' ?> popup_video various" href="<?= $galleryFull[$ndShotIdx] ?? $src ?>" data-fancybox="office-<?= $ndId ?>" data-nd-gallery-slide="<?= $ndShotIdx ?>">
									<img src="<?= $src ?>" alt="<?= htmlspecialcharsbx($arItem['NAME']) ?> – фото <?= $ndShotIdx + 1 ?>" loading="lazy">
								</a>
							<? endforeach; ?>
						</div>
						<button type="button" class="nd-region__gnav nd-region__gnav--prev" data-nd-gallery-prev aria-label="Предыдущее фото">
							<svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M15 5l-7 7 7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
						</button>
						<button type="button" class="nd-region__gnav nd-region__gnav--next" data-nd-gallery-next aria-label="Следующее фото">
							<svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M9 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
						</button>
						<div class="nd-region__gallery-dots" data-nd-gallery-dots>
							<? foreach ($gallery as $ndShotIdx => $src): ?>
								<button type="button" class="nd-region__gallery-dot<?= $ndShotIdx === 0 ? ' is-active' : '' ?>" data-nd-gallery-dot="<?= $ndShotIdx ?>" aria-label="Фото <?= $ndShotIdx + 1 ?>"></button>
							<? endforeach; ?>
						</div>
					</div>
					<div class="nd-region__gallery-view nd-region__gallery-view--grid" data-nd-gallery-grid hidden>
						<? foreach ($gallery as $ndShotIdx => $src): ?>
							<a class="nd-region__grid-item popup_video various" href="<?= $galleryFull[$ndShotIdx] ?? $src ?>" data-fancybox="office-<?= $ndId ?>">
								<img src="<?= $src ?>" alt="<?= htmlspecialcharsbx($arItem['NAME']) ?> – фото <?= $ndShotIdx + 1 ?>" loading="lazy">
							</a>
						<? endforeach; ?>
					</div>
				</div>
			<? endif; ?>

			<section class="nd-region__section" aria-labelledby="nd-office-title-<?= $ndId ?>">
				<div class="nd-region__section-head">
					<span class="nd-region__eyebrow">Офис и склад</span>
					<h2 class="nd-region__h2" id="nd-office-title-<?= $ndId ?>">Как нас найти</h2>
					<p class="nd-region__lead"><?= htmlspecialcharsbx($ndOfficeLead) ?></p>
				</div>

				<div class="nd-region__place-grid">
					<article class="nd-region__place-card">
						<div class="nd-region__place-head">
							<span class="nd-region__place-ico"><img src="<?= $ndIco ?>pin.svg" alt="" width="18" height="18" loading="lazy"></span>
							<h3 class="nd-region__place-label">Адрес офиса</h3>
						</div>
						<div class="nd-region__place-value" itemprop="address" itemscope itemtype="https://schema.org/PostalAddress">
							<meta itemprop="addressCountry" content="RU">
							<? if ($city): ?><meta itemprop="addressLocality" content="<?= htmlspecialcharsbx($city) ?>"><? endif; ?>
							<span itemprop="streetAddress"><?= html_entity_decode($arItem['PROPERTIES']['ADDRESS']['VALUE'] ?? '') ?></span>
						</div>
					</article>

					<article class="nd-region__place-card">
						<? if ($phones): ?>
							<div class="nd-region__place-head">
								<span class="nd-region__place-ico"><img src="<?= $ndIco ?>phone.svg" alt="" width="18" height="18" loading="lazy"></span>
								<h3 class="nd-region__place-label">Телефоны для связи</h3>
							</div>
							<div class="nd-region__place-links">
								<? foreach ($phones as $phone): ?>
									<a itemprop="telephone" rel="nofollow" href="<?= $ndTel($phone) ?>"><?= htmlspecialcharsbx($phone) ?></a>
								<? endforeach; ?>
							</div>
						<? endif; ?>
						<? if ($ndMail): ?>
							<div class="nd-region__place-head nd-region__place-head--sub">
								<span class="nd-region__place-ico"><img src="<?= $ndIco ?>mail.svg" alt="" width="18" height="18" loading="lazy"></span>
								<h4 class="nd-region__place-label">Электронная почта</h4>
							</div>
							<a class="nd-region__place-mail" itemprop="email" href="mailto:<?= $ndMail ?>"><?= $ndMail ?></a>
						<? endif; ?>
					</article>

					<article class="nd-region__place-card">
						<? if (!empty($props['SCHEDULE'])): ?>
							<div class="nd-region__place-head">
								<span class="nd-region__place-ico"><img src="<?= $ndIco ?>clock.svg" alt="" width="18" height="18" loading="lazy"></span>
								<h3 class="nd-region__place-label">Режим работы офиса</h3>
							</div>
							<? $ndHours = ndSchemaOpeningHours($props['SCHEDULE']['VALUE']['TEXT']); ?>
							<? if ($ndHours): ?><meta itemprop="openingHours" content="<?= $ndHours ?>"><? endif; ?>
							<div class="nd-region__place-value"><?= htmlspecialcharsBack($props['SCHEDULE']['VALUE']['TEXT']) ?></div>
						<? endif; ?>
						<? if ($ndIsMoscow): ?>
							<div class="nd-region__place-actions">
								<a class="nd-region__btn nd-region__btn--red nd-region__btn--sm nd-region__btn--full animate-load"
								   data-event="jqm" data-param-form_id="PROPUSK"
								   data-name="spbuttonPROPUSKcontact<?= $ndId ?>" data-nd-form-title="Заказать пропуск">Заказать пропуск</a>
								<p class="nd-region__place-note">Для пропуска нужен паспорт или права</p>
							</div>
						<? endif; ?>
					</article>
				</div>

				<? if ($hasStore): ?>
					<div class="nd-region__place-grid nd-region__place-grid--second">
						<article class="nd-region__place-card nd-region__place-card--wide">
							<div class="nd-region__place-head">
								<span class="nd-region__place-ico"><img src="<?= $ndIco ?>store.svg" alt="" width="18" height="18" loading="lazy"></span>
								<h3 class="nd-region__place-label">Адрес склада</h3>
							</div>
							<p class="nd-region__place-value"><?= $props['ADDRESS_SKLAD']['DISPLAY_VALUE'] ?? '' ?></p>
						</article>
						<? if (!empty($props['SCHEDULE_SKLAD'])): ?>
							<article class="nd-region__place-card">
								<div class="nd-region__place-head">
									<span class="nd-region__place-ico"><img src="<?= $ndIco ?>clock.svg" alt="" width="18" height="18" loading="lazy"></span>
									<h3 class="nd-region__place-label">Режим работы склада</h3>
								</div>
								<div class="nd-region__place-value"><?= htmlspecialcharsBack($props['SCHEDULE_SKLAD']['VALUE']['TEXT']) ?></div>
							</article>
						<? endif; ?>
					</div>
				<? endif; ?>

				<? if ($maps): ?>
					<div class="nd-region__maps" data-nd-maps>
						<? if (count($maps) > 1): ?>
							<div class="nd-region__mapnav" role="group" aria-label="Выбор точки на карте">
								<? foreach ($ndMapLabels as $i => $label): ?>
									<button type="button" class="nd-region__mapbtn<?= $i ? '' : ' is-active' ?>" data-nd-map-btn="<?= $i ?>" aria-pressed="<?= $i ? 'false' : 'true' ?>">
										<span class="nd-region__mapbtn-small">Схема проезда</span>
										<span class="nd-region__mapbtn-title"><?= htmlspecialcharsbx($label) ?></span>
									</button>
								<? endforeach; ?>
							</div>
						<? endif; ?>
						<? foreach ($maps as $i => $map): ?>
							<div class="nd-region__map<?= $i ? '' : ' is-active' ?>" data-nd-map="<?= $i ?>">
								<?= str_replace(['width=', 'height='], ['data-width=', 'data-height='], $map['HTML']) ?>
							</div>
						<? endforeach; ?>
					</div>
				<? endif; ?>
			</section>

			<section class="nd-region__section" aria-labelledby="nd-staff-title-<?= $ndId ?>">
				<div class="nd-region__section-head">
					<span class="nd-region__eyebrow">Менеджеры филиалов</span>
					<h2 class="nd-region__h2" id="nd-staff-title-<?= $ndId ?>">На связи с вами</h2>
					<p class="nd-region__lead">Наши менеджеры помогут подобрать материал, рассчитать заказ и оформить доставку.</p>
				</div>
				<div class="nd-region__staff-grid">
					<? foreach ($ndStaff as $person): ?>
						<article class="nd-region__person">
							<div class="nd-region__person-photo<?= $person['img'] ? '' : ' nd-region__person-photo--empty' ?>">
								<? if ($person['img']): ?>
									<img src="<?= $ndIco ?>staff/<?= $person['img'] ?>?v=5" alt="<?= htmlspecialcharsbx($person['name'].', '.mb_strtolower($person['role'])) ?>" width="312" height="400" loading="lazy" decoding="async">
								<? else: ?>
									<img src="<?= $ndIco ?>staff/placeholder.svg" alt="" width="312" height="400" loading="lazy" decoding="async">
								<? endif; ?>
							</div>
							<h3 class="nd-region__person-name"><?= htmlspecialcharsbx($person['name']) ?></h3>
							<p class="nd-region__person-role"><?= htmlspecialcharsbx($person['role']) ?></p>
						</article>
					<? endforeach; ?>
				</div>
			</section>

			<section class="nd-region__section" aria-labelledby="nd-ways-title-<?= $ndId ?>">
				<div class="nd-region__ways-head">
					<span class="nd-region__eyebrow">На связи каждый день</span>
					<div class="nd-region__ways-row">
						<h2 class="nd-region__h2" id="nd-ways-title-<?= $ndId ?>">Свяжитесь удобным способом</h2>
						<button class="nd-region__btn nd-region__btn--red nd-region__btn--wide animate-load" type="button" data-event="jqm" data-param-form_id="MAINFORM" data-name="ndContactsCall" data-nd-form-title="Заказать звонок">Заказать звонок</button>
					</div>
					<p class="nd-region__lead">Позвоните, напишите в мессенджер или оставьте заявку. Ответим в рабочее время офиса.</p>
				</div>
				<div class="nd-region__contact-layout">
					<div class="nd-region__grid nd-region__grid--2">
						<article class="nd-region__waycard">
							<img class="nd-region__waycard-ico" src="<?= $ndIco ?>phone.svg" alt="" width="56" height="56" loading="lazy">
							<h3 class="nd-region__waycard-title">Позвонить</h3>
							<p class="nd-region__waycard-text">Подскажем по наличию, ценам и доставке.<? if ($phones): ?> <a class="nd-region__link" href="<?= $ndTel($phones[0]) ?>"><?= htmlspecialcharsbx($phones[0]) ?></a><? endif; ?></p>
						</article>
						<article class="nd-region__waycard">
							<img class="nd-region__waycard-ico" src="<?= $ndIco ?>users.svg" alt="" width="56" height="56" loading="lazy">
							<h3 class="nd-region__waycard-title">Написать в мессенджер</h3>
							<p class="nd-region__waycard-text">Telegram, WhatsApp или MAX.
								<button class="nd-region__link animate-load" type="button" data-event="jqm" data-param-form_id="TELEGRAM" data-name="ndContactsTelegram" data-nd-form-title="Написать в Telegram">Telegram</button>,
								<button class="nd-region__link animate-load" type="button" data-event="jqm" data-param-form_id="WHATSAPP" data-name="ndContactsWhatsapp" data-nd-form-title="Написать в WhatsApp">WhatsApp</button>,
								<button class="nd-region__link animate-load" type="button" data-event="jqm" data-param-form_id="MAX" data-name="ndContactsMax" data-nd-form-title="Написать в MAX">MAX</button>
							</p>
						</article>
						<article class="nd-region__waycard">
							<img class="nd-region__waycard-ico" src="<?= $ndIco ?>mail.svg" alt="" width="56" height="56" loading="lazy">
							<h3 class="nd-region__waycard-title">Отправить письмо</h3>
							<p class="nd-region__waycard-text">Для вопросов по заказам и документам.<? if ($ndMail): ?> <a class="nd-region__link" href="mailto:<?= $ndMail ?>"><?= $ndMail ?></a><? endif; ?></p>
						</article>
						<article class="nd-region__waycard">
							<img class="nd-region__waycard-ico" src="<?= $ndIco ?>clock.svg" alt="" width="56" height="56" loading="lazy">
							<h3 class="nd-region__waycard-title">Обратный звонок</h3>
							<p class="nd-region__waycard-text">Оставьте номер, и менеджер перезвонит в рабочее время.
								<button class="nd-region__link animate-load" type="button" data-event="jqm" data-param-form_id="MAINFORM" data-name="ndContactsCallback" data-nd-form-title="Заказать звонок">Заказать звонок</button>
							</p>
						</article>
					</div>
					<div class="nd-region__faq-col">
						<h2 class="nd-region__h2 nd-region__faq-title">Частые вопросы</h2>
						<div class="nd-region__faq">
							<? foreach ($ndFaq as $faq): ?>
								<details>
									<summary><?= htmlspecialcharsbx($faq['q']) ?></summary>
									<p><?= htmlspecialcharsbx($faq['a']) ?></p>
								</details>
							<? endforeach; ?>
						</div>
					</div>
				</div>
			</section>

			<section class="nd-region__section" aria-labelledby="nd-advantages-title-<?= $ndId ?>">
				<div class="nd-region__section-head">
					<span class="nd-region__eyebrow">Почему Латитудо</span>
					<h2 class="nd-region__h2" id="nd-advantages-title-<?= $ndId ?>">Причина работы с нами</h2>
				</div>
				<div class="nd-region__grid nd-region__grid--4">
					<? foreach ($ndAdvantages as $adv): ?>
						<article class="nd-region__advantage">
							<img class="nd-region__advantage-ico" src="<?= $ndIcoAdv ?><?= $adv['icon'] ?>" alt="" width="64" height="64" loading="lazy">
							<h3 class="nd-region__advantage-title"><?= htmlspecialcharsbx($adv['title']) ?></h3>
							<p class="nd-region__advantage-text"><?= htmlspecialcharsbx($adv['text']) ?></p>
						</article>
					<? endforeach; ?>
				</div>
			</section>

			<section class="nd-region__section nd-region__section--last" aria-labelledby="nd-cta-title-<?= $ndId ?>">
				<div class="nd-region__cta">
					<img class="nd-region__cta-img" src="<?= $ndIco ?>cta-team.jpg" alt="Команда Латитудо в шоуруме" width="882" height="588" loading="lazy">
					<div class="nd-region__cta-body">
						<h2 class="nd-region__cta-title" id="nd-cta-title-<?= $ndId ?>"><?= $ndIsMoscow ? 'Приезжайте в шоурум или позвоните нам' : 'Приезжайте в офис или позвоните нам' ?></h2>
						<p class="nd-region__cta-text">Покажем материалы вживую, ответим на вопросы и поможем с расчётом.</p>
						<div class="nd-region__cta-actions">
							<button class="nd-region__btn nd-region__btn--red animate-load" type="button" data-event="jqm" data-param-form_id="MAINFORM" data-name="ndContactsCtaCall" data-nd-form-title="Заказать звонок">Заказать звонок</button>
							<? if ($phones): ?><a class="nd-region__cta-phone" href="<?= $ndTel($phones[0]) ?>"><?= htmlspecialcharsbx($phones[0]) ?></a><? endif; ?>
						</div>
					</div>
				</div>
			</section>
		</div>
	</div>
<? endforeach; ?>
