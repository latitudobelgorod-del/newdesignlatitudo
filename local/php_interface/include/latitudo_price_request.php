<?php
/**
 * «Цена по запросу» у товаров без цены (Ирина, 16.11.2026; кнопка «Заказать» — 09.12.2026).
 *
 * Зачем. У 4SIS на 4sis.ru у товаров «Под заказ от 10 дней» цены нет, а в фиде
 * для них приходят случайные числа (у «Эспрессо–150 S» коричневого – 57 800 вместо
 * 218 700). Решение Ирины: если у поставщика на сайте цены нет – убираем цену и у
 * нас (ночная сверка ~/4sis-sync, tools/4sis-price-sync), а покупателю показываем
 * «Цена по запросу».
 *
 * Как. Товар без цены Аспро и так не даёт положить в корзину: вместо кнопки
 * корзины – «Заказать» (форма TOORDER, название товара подставляется). Кнопку
 * собирает CNext::GetAddToBasketArray для всех шаблонов (плитка, список, карточка,
 * акции, поиск), в конце он зовёт событие OnAsproGetBuyBlockElement – здесь
 * ставим над кнопкой «Цена по запросу».
 *
 * 09.12.2026, алюминиевая система для заборов: у товара С ТОРГОВЫМИ ПРЕДЛОЖЕНИЯМИ
 * и без цены Аспро ставит «Подробнее» (ACTION=MORE) – в плитке получалась карточка
 * без цены и без кнопки. Для такого случая тоже выводим «Цена по запросу» и
 * «Заказать» (как на latitudo.org). У торгового предложения без цены (карточка
 * товара) подпись кнопки тоже «Заказать» – решение Ирины 09.12.2026.
 *
 * Шаблоны кешируются – после выкладки снести кеш catalog.section / catalog.element.
 */

function ndPriceRequestBuyBlock($arItem, $totalCount, $arParams, &$arOptions)
{
	if (!defined('SITE_TEMPLATE_ID') || SITE_TEMPLATE_ID !== 'aspro_next_newdesign') {
		return;
	}

	$price = isset($arItem['MIN_PRICE']['VALUE']) ? (float) $arItem['MIN_PRICE']['VALUE'] : 0.0;
	if ($price > 0) {
		return;
	}

	$action = (string) ($arOptions['ACTION'] ?? '');
	$nameJs = htmlspecialcharsbx((string) $arItem['NAME']);
	$id = (int) $arItem['ID'];
	$isOffer = (($arItem['IS_OFFER'] ?? 'N') === 'Y');
	$label = $isOffer ? 'Заказать' : 'Узнать цену';

	/* простой товар без цены: Аспро уже дал кнопку «Заказать» */
	if ($action === 'ORDER') {
		if (!empty($arItem['OFFERS'])) {
			return;
		}
		$old = (string) ($arOptions['TEXT'][0] ?? '');
		if ($old === '' || strpos($arOptions['HTML'], 'to-order') === false) {
			return;
		}
		$arOptions['TEXT'][0] = $label;
		$arOptions['HTML'] = '<div class="nd-price-request">Цена по запросу</div>'
			. str_replace('<span>' . $old . '</span>', '<span>' . $label . '</span>', $arOptions['HTML']);
		return;
	}

	/* товар с предложениями без цены: вместо «Подробнее» – «Заказать» */
	if ($action === 'MORE' && !empty($arItem['OFFERS'])) {
		$arOptions['ACTION'] = 'ORDER';
		$arOptions['TEXT'] = ['Заказать'];
		$arOptions['HTML'] = '<div class="nd-price-request">Цена по запросу</div>'
			. '<span class="btn btn-default white grey transition_bg transparent animate-load to-order"'
			. ' data-event="jqm" data-param-form_id="TOORDER" data-name="toorder"'
			. ' data-autoload-product_name="' . $nameJs . '" data-autoload-product_id="' . $id . '">'
			. '<i></i><span>Заказать</span></span>'
			. '<span class="hidden" data-js-item-name="' . $nameJs . '"></span>';
	}
}
