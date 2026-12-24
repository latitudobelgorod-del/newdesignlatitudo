<?
use Bitrix\Main\Type\Collection;
use Bitrix\Currency\CurrencyTable;
use Bitrix\Iblock;
use Bitrix\Highloadblock as HL;


if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED!==true) die();

if (!CModule::IncludeModule('highloadblock')) {
    return;
}

// Убирает из галереи одинаковые картинки (09.11.2026). Один и тот же файл часто
// загружен дважды под разными ID: главное фото ТП + первое доп. фото, фото товара
// + фото ТП. Сравниваем по содержимому файла, запасной ключ — имя+размер+габариты.
if (!function_exists('ndUniqueSlider')) {
	function ndUniqueSlider(array $slider)
	{
		$seen = array();
		$out = array();
		foreach ($slider as $img) {
			$id = (int)$img['ID'];
			if ($id <= 0) { $out[] = $img; continue; }
			$keys = array('id:'.$id);
			$f = CFile::GetFileArray($id);
			if ($f) {
				$keys[] = 'n:'.$f['ORIGINAL_NAME'].'|'.$f['FILE_SIZE'].'|'.$f['WIDTH'].'x'.$f['HEIGHT'];
				$path = $_SERVER['DOCUMENT_ROOT'].$f['SRC'];
				if (is_file($path) && filesize($path) < 15 * 1024 * 1024) {
					$keys[] = 'md5:'.md5_file($path);
				}
			}
			$dup = false;
			foreach ($keys as $k) { if (isset($seen[$k])) { $dup = true; break; } }
			if ($dup) continue;
			foreach ($keys as $k) $seen[$k] = true;
			$out[] = $img;
		}
		return $out;
	}
}

$HL_BLOCK_ID = 9; // Ваш ID

// ОСНОВНОЙ ЦВЕТ ТЕКУЩЕГО ЭЛЕМЕНТА (одиночное значение)
if (!empty($arResult["PROPERTIES"]["COLOR_MAIN_EL"]["VALUE"])) {
    $xmlId = $arResult["PROPERTIES"]["COLOR_MAIN_EL"]["VALUE"];
    
    $hlBlock = HL\HighloadBlockTable::getById($HL_BLOCK_ID)->fetch();
    if ($hlBlock) {
        $entity = HL\HighloadBlockTable::compileEntity($hlBlock);
        $entityDataClass = $entity->getDataClass();
        
        $result = $entityDataClass::getList([
            'select' => ['UF_XML_ID', 'UF_NAME', 'UF_FILE'],
            'filter' => ['UF_XML_ID' => $xmlId],
            'limit' => 1
        ]);
        
        if ($hlItem = $result->Fetch()) {
            $arResult["MAIN_COLOR"] = [
                'NAME' => $hlItem['UF_NAME'] ?? $hlItem['UF_XML_ID'],
                'XML_ID' => $hlItem['UF_XML_ID'],
                'FILE_PATH' => CFile::GetPath($hlItem['UF_FILE']),
                'FILE_ID' => $hlItem['UF_FILE']
            ];
        }
    }
}
/* Цвет без свотча в справочнике (Millargo «Грецкий орех», «Цитрус», 15.10.2026) —
   название из свойства цвета ротанга/ясеня, иначе после «Цвет ротанга:» пусто. */
if (empty($arResult["MAIN_COLOR"]["NAME"])) {
    foreach (['ROTANG_COLOR', 'ASH_COLOR'] as $ndColorCode) {
        if (!empty($arResult["PROPERTIES"][$ndColorCode]["VALUE"])) {
            $arResult["MAIN_COLOR"]["NAME"] = $arResult["PROPERTIES"][$ndColorCode]["VALUE"];
            break;
        }
    }
}

// ПРИВЯЗАННЫЕ ЭЛЕМЕНТЫ (у них COLOR_MAIN_EL тоже одиночное)
if (!empty($arResult["PROPERTIES"]["ASSOCIATED"]["VALUE"])) {
    
    $associatedIds = (array)$arResult["PROPERTIES"]["ASSOCIATED"]["VALUE"];
    
    // Получаем данные привязанных элементов
    $arFilter = [
        "IBLOCK_ID" => $arResult["IBLOCK_ID"],
        "ID" => $associatedIds,
        "ACTIVE" => "Y"
    ];
    
    // Добавляем PREVIEW_PICTURE в выборку
    $arSelect = ["ID", "NAME", "DETAIL_PAGE_URL", "PREVIEW_PICTURE", "PROPERTY_COLOR_MAIN_EL"];
    
    $associatedElements = [];
    $res = CIBlockElement::GetList([], $arFilter, false, false, $arSelect);
    while ($ob = $res->GetNextElement()) {
        $arFields = $ob->GetFields();
        $arProps = $ob->GetProperties();
        
        // Получаем путь к картинке анонса, если она есть
        $previewPicturePath = '';
        if (!empty($arFields['PREVIEW_PICTURE'])) {
            $previewPicturePath = CFile::GetPath($arFields['PREVIEW_PICTURE']);
        }
        
        $associatedElements[] = [
            "ID" => $arFields["ID"],
            "NAME" => $arFields["NAME"],
            "DETAIL_PAGE_URL" => $arFields["DETAIL_PAGE_URL"],
            "PREVIEW_PICTURE" => $arFields['PREVIEW_PICTURE'],
            "PREVIEW_PICTURE_PATH" => $previewPicturePath,
            "COLOR_XML_ID" => $arProps["COLOR_MAIN_EL"]["VALUE"] ?? '', // Одно значение
            // цвет ротанга/ясеня Millargo — подпись кружка без свотча
            "COLOR_NAME" => ($arProps["ROTANG_COLOR"]["VALUE"] ?? '') ?: ($arProps["ASH_COLOR"]["VALUE"] ?? ''),
        ];
    }
    
    // Собираем все XML_ID цветов привязанных элементов
    $allXmlIds = [];
    foreach ($associatedElements as $element) {
        if (!empty($element["COLOR_XML_ID"])) {
            $allXmlIds[] = $element["COLOR_XML_ID"];
        }
    }
    
    // Получаем данные из HL-блока
    $hlData = [];
    if (!empty($allXmlIds)) {
        $hlBlock = HL\HighloadBlockTable::getById($HL_BLOCK_ID)->fetch();
        if ($hlBlock) {
            $entity = HL\HighloadBlockTable::compileEntity($hlBlock);
            $entityDataClass = $entity->getDataClass();
            
            $result = $entityDataClass::getList([
                'select' => ['UF_XML_ID', 'UF_NAME', 'UF_FILE'],
                'filter' => ['UF_XML_ID' => array_unique($allXmlIds)]
            ]);
            
            while ($hlItem = $result->Fetch()) {
                $hlData[$hlItem['UF_XML_ID']] = [
                    'NAME' => $hlItem['UF_NAME'] ?? $hlItem['UF_XML_ID'],
                    'FILE_PATH' => CFile::GetPath($hlItem['UF_FILE']),
                    'FILE_ID' => $hlItem['UF_FILE']
                ];
            }
        }
    }
    
    // Формируем итоговый массив
    $arResult["ASSOCIATED_WITH_COLORS"] = [];
    foreach ($associatedElements as $element) {
        $colorData = null;
        
        // Проверяем наличие картинки из справочника
        $hasColorImage = false;
        if (!empty($element["COLOR_XML_ID"]) && isset($hlData[$element["COLOR_XML_ID"]])) {
            $colorData = $hlData[$element["COLOR_XML_ID"]];
            // Проверяем, существует ли файл картинки цвета
            if (!empty($colorData['FILE_PATH']) && file_exists($_SERVER['DOCUMENT_ROOT'] . $colorData['FILE_PATH'])) {
                $hasColorImage = true;
            }
        }
        
        // Если картинки цвета нет, используем картинку анонса
        if (!$hasColorImage && !empty($element["PREVIEW_PICTURE_PATH"])) {
            $colorData = [
                'NAME' => $element["COLOR_NAME"] ?: $element["NAME"],
                'FILE_PATH' => $element["PREVIEW_PICTURE_PATH"],
                'FILE_ID' => $element["PREVIEW_PICTURE"],
                'IS_PREVIEW' => true // Флаг, что это картинка анонса
            ];
        }
        
        $arResult["ASSOCIATED_WITH_COLORS"][] = [
            "ID" => $element["ID"],
            "NAME" => $element["NAME"],
            "DETAIL_PAGE_URL" => $element["DETAIL_PAGE_URL"],
            "COLOR" => $colorData,
            "HAS_COLOR_IMAGE" => $hasColorImage
        ];
    }
}






foreach($arResult['OFFERS'] as $offer_key=>$arOffer){
   if(intval($arParams["SELECTED_OFFER_ID"]) == intval($arOffer['ID'])){
      $arResult["SELECTED_OFFER"] = $offer_key;
      break;
   }
}


/** @var CBitrixComponentTemplate $this */
/** @var array $arParams */
/** @var array $arResult */
$displayPreviewTextMode = array(
	'H' => true,
	'E' => true,
	'S' => true
);
$detailPictMode = array(
	'IMG' => true,
	'POPUP' => true,
	'MAGNIFIER' => true,
	'GALLERY' => true
);

$arDefaultParams = array(
	'TYPE_SKU' => 'Y',
	'ADD_PICT_PROP' => '-',
	'OFFER_ADD_PICT_PROP' => '-',
	'OFFER_TREE_PROPS' => array('-'),
	'ADD_TO_BASKET_ACTION' => 'ADD',
	'DEFAULT_COUNT' => '1',
);
$arParams = array_merge($arDefaultParams, $arParams);
if ('TYPE_1' != $arParams['TYPE_SKU'] )
	$arParams['TYPE_SKU'] = 'N';

$arParams['ADD_PICT_PROP'] = trim($arParams['ADD_PICT_PROP']);
if ('-' == $arParams['ADD_PICT_PROP'])
	$arParams['ADD_PICT_PROP'] = '';
$arParams['LABEL_PROP'] = trim($arParams['LABEL_PROP']);
if ('-' == $arParams['LABEL_PROP'])
	$arParams['LABEL_PROP'] = '';
$arParams['OFFER_ADD_PICT_PROP'] = trim($arParams['OFFER_ADD_PICT_PROP']);
if ('-' == $arParams['OFFER_ADD_PICT_PROP'])
	$arParams['OFFER_ADD_PICT_PROP'] = '';
if (!is_array($arParams['OFFER_TREE_PROPS']))
	$arParams['OFFER_TREE_PROPS'] = array($arParams['OFFER_TREE_PROPS']);
foreach ($arParams['OFFER_TREE_PROPS'] as $key => $value)
{
	$value = (string)$value;
	if ('' == $value || '-' == $value)
		unset($arParams['OFFER_TREE_PROPS'][$key]);
}
if (empty($arParams['OFFER_TREE_PROPS']) && isset($arParams['OFFERS_CART_PROPERTIES']) && is_array($arParams['OFFERS_CART_PROPERTIES']))
{
	$arParams['OFFER_TREE_PROPS'] = $arParams['OFFERS_CART_PROPERTIES'];
	foreach ($arParams['OFFER_TREE_PROPS'] as $key => $value)
	{
		$value = (string)$value;
		if ('' == $value || '-' == $value)
			unset($arParams['OFFER_TREE_PROPS'][$key]);
	}
}
if ('N' != $arParams['DISPLAY_NAME'])
	$arParams['DISPLAY_NAME'] = 'Y';
if (!isset($detailPictMode[$arParams['DETAIL_PICTURE_MODE']]))
	$arParams['DETAIL_PICTURE_MODE'] = 'IMG';
if ('Y' != $arParams['ADD_DETAIL_TO_SLIDER'])
	$arParams['ADD_DETAIL_TO_SLIDER'] = 'N';
if (!isset($displayPreviewTextMode[$arParams['DISPLAY_PREVIEW_TEXT_MODE']]))
	$arParams['DISPLAY_PREVIEW_TEXT_MODE'] = 'E';
if ('Y' != $arParams['PRODUCT_SUBSCRIPTION'])
	$arParams['PRODUCT_SUBSCRIPTION'] = 'N';
if ('Y' != $arParams['SHOW_DISCOUNT_PERCENT'])
	$arParams['SHOW_DISCOUNT_PERCENT'] = 'N';
if ('Y' != $arParams['SHOW_OLD_PRICE'])
	$arParams['SHOW_OLD_PRICE'] = 'N';
if ('Y' != $arParams['SHOW_MAX_QUANTITY'])
	$arParams['SHOW_MAX_QUANTITY'] = 'N';
if ($arParams['SHOW_BASIS_PRICE'] != 'Y')
	$arParams['SHOW_BASIS_PRICE'] = 'N';
if (!is_array($arParams['ADD_TO_BASKET_ACTION']))
	$arParams['ADD_TO_BASKET_ACTION'] = array($arParams['ADD_TO_BASKET_ACTION']);
$arParams['ADD_TO_BASKET_ACTION'] = array_filter($arParams['ADD_TO_BASKET_ACTION'], 'CIBlockParameters::checkParamValues');
if (empty($arParams['ADD_TO_BASKET_ACTION']) || (!in_array('ADD', $arParams['ADD_TO_BASKET_ACTION']) && !in_array('BUY', $arParams['ADD_TO_BASKET_ACTION'])))
	$arParams['ADD_TO_BASKET_ACTION'] = array('BUY');
if ($arParams['SHOW_CLOSE_POPUP'] != 'Y')
	$arParams['SHOW_CLOSE_POPUP'] = 'N';

$arParams['MESS_BTN_BUY'] = trim($arParams['MESS_BTN_BUY']);
$arParams['MESS_BTN_ADD_TO_BASKET'] = trim($arParams['MESS_BTN_ADD_TO_BASKET']);
$arParams['MESS_BTN_SUBSCRIBE'] = trim($arParams['MESS_BTN_SUBSCRIBE']);
$arParams['MESS_BTN_COMPARE'] = trim($arParams['MESS_BTN_COMPARE']);
$arParams['MESS_NOT_AVAILABLE'] = trim($arParams['MESS_NOT_AVAILABLE']);
if ('Y' != $arParams['USE_VOTE_RATING'])
	$arParams['USE_VOTE_RATING'] = 'N';
if ('vote_avg' != $arParams['VOTE_DISPLAY_AS_RATING'])
	$arParams['VOTE_DISPLAY_AS_RATING'] = 'rating';
if ('Y' != $arParams['USE_COMMENTS'])
	$arParams['USE_COMMENTS'] = 'N';
if ('Y' != $arParams['BLOG_USE'])
	$arParams['BLOG_USE'] = 'N';
if ('Y' != $arParams['VK_USE'])
	$arParams['VK_USE'] = 'N';
if ('Y' != $arParams['FB_USE'])
	$arParams['FB_USE'] = 'N';
if ('Y' == $arParams['USE_COMMENTS'])
{
	if ('N' == $arParams['BLOG_USE'] && 'N' == $arParams['VK_USE'] && 'N' == $arParams['FB_USE'])
		$arParams['USE_COMMENTS'] = 'N';
}

$arEmptyPreview = false;
$strEmptyPreview = SITE_TEMPLATE_PATH.'/images/no_photo_medium.png';
if (file_exists($_SERVER['DOCUMENT_ROOT'].$strEmptyPreview))
{
	$arSizes = getimagesize($_SERVER['DOCUMENT_ROOT'].$strEmptyPreview);
	if (!empty($arSizes))
	{
		$arEmptyPreview = array(
			'SRC' => $strEmptyPreview,
			'WIDTH' => (int)$arSizes[0],
			'HEIGHT' => (int)$arSizes[1]
		);
	}
	unset($arSizes);
}
unset($strEmptyPreview);

$arSKUPropList = array();
$arSKUPropIDs = array();
$arSKUPropKeys = array();
$boolSKU = false;
$strBaseCurrency = '';
$boolConvert = isset($arResult['CONVERT_CURRENCY']['CURRENCY_ID']);

if(is_array($arResult['PROPERTIES']['CML2_ARTICLE']['VALUE']))
{
	$arResult['PROPERTIES']['CML2_ARTICLE']['VALUE'] = reset($arResult['PROPERTIES']['CML2_ARTICLE']['VALUE']);
	$arResult['DISPLAY_PROPERTIES']['CML2_ARTICLE']['VALUE'] = reset($arResult['DISPLAY_PROPERTIES']['CML2_ARTICLE']['VALUE']);
}

if ($arResult['MODULES']['catalog'])
{
	if (!$boolConvert)
		$strBaseCurrency = CCurrency::GetBaseCurrency();

	$arSKU = CCatalogSKU::GetInfoByProductIBlock($arParams['IBLOCK_ID']);
	$boolSKU = !empty($arSKU) && is_array($arSKU);

	if ($boolSKU && !empty($arParams['OFFER_TREE_PROPS']))
	{
		$arSKUPropList = CIBlockPriceTools::getTreeProperties(
			$arSKU,
			$arParams['OFFER_TREE_PROPS'],
			array(
				//'PICT' => $arEmptyPreview,
				'NAME' => '-'
			)
		);
		$arResult["SKU_IBLOCK_ID"]=$arSKU["IBLOCK_ID"];
		$arSKUPropIDs = array_keys($arSKUPropList);

	}
}
$arConvertParams = array();
if ('Y' == $arParams['CONVERT_CURRENCY'])
{
	if (!CModule::IncludeModule('currency'))
	{
		$arParams['CONVERT_CURRENCY'] = 'N';
		$arParams['CURRENCY_ID'] = '';
	}
	else
	{
		$arResultModules['currency'] = true;
		$arCurrencyInfo = CCurrency::GetByID($arParams['CURRENCY_ID']);
		if (!(is_array($arCurrencyInfo) && !empty($arCurrencyInfo)))
		{
			$arParams['CONVERT_CURRENCY'] = 'N';
			$arParams['CURRENCY_ID'] = '';
		}
		else
		{
			$arParams['CURRENCY_ID'] = $arCurrencyInfo['CURRENCY'];
			$arConvertParams['CURRENCY_ID'] = $arCurrencyInfo['CURRENCY'];
		}
	}
}

$arResult['CHECK_QUANTITY'] = false;
if (!isset($arResult['CATALOG_MEASURE_RATIO']))
	$arResult['CATALOG_MEASURE_RATIO'] = 1;
if (!isset($arResult['CATALOG_QUANTITY']))
	$arResult['CATALOG_QUANTITY'] = 0;
$arResult['CATALOG_QUANTITY'] = (
	0 < $arResult['CATALOG_QUANTITY'] && is_float($arResult['CATALOG_MEASURE_RATIO'])
	? (float)$arResult['CATALOG_QUANTITY']
	: (int)$arResult['CATALOG_QUANTITY']
);
$arResult['CATALOG'] = false;
if (!isset($arResult['CATALOG_SUBSCRIPTION']) || 'Y' != $arResult['CATALOG_SUBSCRIPTION'])
	$arResult['CATALOG_SUBSCRIPTION'] = 'N';

// CIBlockPriceTools::getLabel($arResult, $arParams['LABEL_PROP']);

if('Y' !== $arParams['ADD_DETAIL_TO_SLIDER'] && $arResult['DETAIL_PICTURE']){
	// CIBlockPriceTools :: getSliderForItem() gibt ein Array DETAIL_PICTURE wenn WEITERE FOTOS leer, auch wenn ADD_DETAIL_TO_SLIDER == N
	// unset($arResult['DETAIL_PICTURE']);
}
$arResult['ALT_TITLE_GET'] = $arParams['ALT_TITLE_GET'];
/* У простых товаров раздела «Алюминиевая система для заборов» (винты 35656,
   35657) главное фото должно оставаться первым в ленте, когда в MORE_PHOTO
   появляются натурные фото и фото заборов: тема включает DETAIL_PICTURE только
   при пустом MORE_PHOTO (16.12.2026). */
$ndAddDetailToSlider = ('Y' == $arParams['ADD_DETAIL_TO_SLIDER'])
	|| in_array((int) $arResult['ID'], array(35656, 35657), true);
$productSlider = CNext::getSliderForItemExt($arResult, $arParams['ADD_PICT_PROP'], $ndAddDetailToSlider);

if (empty($productSlider))
{
	if($arResult['PREVIEW_PICTURE'] && 'Y' == $arParams['ADD_DETAIL_TO_SLIDER']){
		$productSlider = array(
			0 => $arResult['PREVIEW_PICTURE'],
		);
	}
	else{
		$productSlider = array(
			0 => $arEmptyPreview
		);
	}
}

$arResult['SHOW_SLIDER'] = true;
if($productSlider){
	foreach($productSlider as $i => $arImage){
		$productSlider[$i] = array_merge(
			$arImage, array(
				"BIG" => array('src' => CFile::GetPath($arImage["ID"])),
				"SMALL" => CFile::ResizeImageGet($arImage["ID"], array("width" => 500, "height" => 500), BX_RESIZE_IMAGE_PROPORTIONAL, true, array()),
				"THUMB" => CFile::ResizeImageGet($arImage["ID"], array("width" => 90, "height" => 90), BX_RESIZE_IMAGE_EXACT, true, array()),
			)
		);
	}
}

$productSlider = ndUniqueSlider((array)$productSlider);
$productSliderCount = count($productSlider);
$arResult['MORE_PHOTO'] = $productSlider;
$arResult['MORE_PHOTO_COUNT'] = count($productSlider);

if ($arResult['MODULES']['catalog'])
{
	$arResult['CATALOG'] = true;
	if (!isset($arResult['CATALOG_TYPE']))
		$arResult['CATALOG_TYPE'] = CCatalogProduct::TYPE_PRODUCT;
	if (
		(CCatalogProduct::TYPE_PRODUCT == $arResult['CATALOG_TYPE'] || CCatalogProduct::TYPE_SKU == $arResult['CATALOG_TYPE'])
		&& !empty($arResult['OFFERS'])
	)
	{
		$arResult['CATALOG_TYPE'] = CCatalogProduct::TYPE_SKU;
	}
	switch ($arResult['CATALOG_TYPE'])
	{
		case CCatalogProduct::TYPE_SET:
			$arResult['OFFERS'] = array();
			$arResult['CHECK_QUANTITY'] = ('Y' == $arResult['CATALOG_QUANTITY_TRACE'] && 'N' == $arResult['CATALOG_CAN_BUY_ZERO']);
			break;
		case CCatalogProduct::TYPE_SKU:
			break;
		case CCatalogProduct::TYPE_PRODUCT:
		default:
			$arResult['CHECK_QUANTITY'] = ('Y' == $arResult['CATALOG_QUANTITY_TRACE'] && 'N' == $arResult['CATALOG_CAN_BUY_ZERO']);
			break;
	}
}
else
{
	$arResult['CATALOG_TYPE'] = 0;
	$arResult['OFFERS'] = array();
}

/* ADDITIONAL GALLERY */
if($arParams['USE_ADDITIONAL_GALLERY'] === 'Y'){
	$arResult['ADDITIONAL_GALLERY'] = $arElementAdditionalGallery = $arOffersAdditionalGallery = array();

	if($arResult['OFFERS'] && $arParams['ADDITIONAL_GALLERY_OFFERS_PROPERTY_CODE']){
		foreach($arResult['OFFERS'] as &$arOffer){
			if('TYPE_1' === $arParams['TYPE_SKU']){
				$arOffersAdditionalGallery[$arOffer['ID']] = array();
			}
			if($arOffer['PROPERTIES'] && isset($arOffer['PROPERTIES'][$arParams['ADDITIONAL_GALLERY_OFFERS_PROPERTY_CODE']]) && $arOffer['PROPERTIES'][$arParams['ADDITIONAL_GALLERY_OFFERS_PROPERTY_CODE']]['VALUE']){
				foreach($arOffer['PROPERTIES'][$arParams['ADDITIONAL_GALLERY_OFFERS_PROPERTY_CODE']]['VALUE'] as $img){
					$alt = (strlen($arPhoto['DESCRIPTION']) ? $arPhoto['DESCRIPTION'] : (strlen($arResult['DETAIL_PICTURE']['ALT']) ? $arResult['DETAIL_PICTURE']['ALT']  : (strlen($arPhoto['ALT']) ? $arPhoto['ALT'] : $arResult['NAME'])));
                	$title = (strlen($arPhoto['DESCRIPTION']) ? $arPhoto['DESCRIPTION'] : (strlen($arResult['DETAIL_PICTURE']['TITLE']) ? $arResult['DETAIL_PICTURE']['TITLE']  :(strlen($arPhoto['TITLE']) ? $arPhoto['TITLE'] : $arResult['NAME'])));
                	if($arParams['ALT_TITLE_GET'] == 'SEO')
                	{
                		$alt = (strlen($arResult['DETAIL_PICTURE']['ALT']) ? $arResult['DETAIL_PICTURE']['ALT']  : (strlen($arPhoto['ALT']) ? $arPhoto['ALT'] : $arResult['NAME']));
                		$title = (strlen($arResult['DETAIL_PICTURE']['TITLE']) ? $arResult['DETAIL_PICTURE']['TITLE']  :(strlen($arPhoto['TITLE']) ? $arPhoto['TITLE'] : $arResult['NAME']));
                	}
					$arPhoto = array(
						'DETAIL' => ($arPhoto = CFile::GetFileArray($img)),
						'PREVIEW' => CFile::ResizeImageGet($img, array('width' => 1500, 'height' => 1500), BX_RESIZE_IMAGE_PROPORTIONAL_ALT, true),
						'THUMB' => CFile::ResizeImageGet($img , array('width' => 60, 'height' => 60), BX_RESIZE_IMAGE_EXACT, true),
						'TITLE' => $title,
						'ALT' => $alt,
					);
					if('TYPE_1' === $arParams['TYPE_SKU']){
						$arOffersAdditionalGallery[$arOffer['ID']][] = $arPhoto;
					}
					else{
						$arOffersAdditionalGallery[] = $arPhoto;
					}
				}
			}
		}
		unset($arOffer);
	}

	if($arParams['ADDITIONAL_GALLERY_PROPERTY_CODE'] && isset($arResult['PROPERTIES'][$arParams['ADDITIONAL_GALLERY_PROPERTY_CODE']]) && $arResult['PROPERTIES'][$arParams['ADDITIONAL_GALLERY_PROPERTY_CODE']]['VALUE']){
		foreach($arResult['PROPERTIES'][$arParams['ADDITIONAL_GALLERY_PROPERTY_CODE']]['VALUE'] as $img){
			$alt = (strlen($arPhoto['DESCRIPTION']) ? $arPhoto['DESCRIPTION'] : (strlen($arResult['DETAIL_PICTURE']['ALT']) ? $arResult['DETAIL_PICTURE']['ALT']  : (strlen($arPhoto['ALT']) ? $arPhoto['ALT'] : $arResult['NAME'])));
        	$title = (strlen($arPhoto['DESCRIPTION']) ? $arPhoto['DESCRIPTION'] : (strlen($arResult['DETAIL_PICTURE']['TITLE']) ? $arResult['DETAIL_PICTURE']['TITLE']  :(strlen($arPhoto['TITLE']) ? $arPhoto['TITLE'] : $arResult['NAME'])));
        	if($arParams['ALT_TITLE_GET'] == 'SEO')
        	{
        		$alt = (strlen($arResult['DETAIL_PICTURE']['ALT']) ? $arResult['DETAIL_PICTURE']['ALT']  : (strlen($arPhoto['ALT']) ? $arPhoto['ALT'] : $arResult['NAME']));
        		$title = (strlen($arResult['DETAIL_PICTURE']['TITLE']) ? $arResult['DETAIL_PICTURE']['TITLE']  :(strlen($arPhoto['TITLE']) ? $arPhoto['TITLE'] : $arResult['NAME']));
        	}
			$arElementAdditionalGallery[] = array(
				'DETAIL' => ($arPhoto = CFile::GetFileArray($img)),
				'PREVIEW' => CFile::ResizeImageGet($img, array('width' => 1500, 'height' => 1500), BX_RESIZE_IMAGE_PROPORTIONAL_ALT, true),
				'THUMB' => CFile::ResizeImageGet($img , array('width' => 60, 'height' => 60), BX_RESIZE_IMAGE_EXACT, true),
				'TITLE' => $title,
				'ALT' => $alt,
			);
		}
	}

	if($arResult['OFFERS']){
		if('TYPE_1' !== $arParams['TYPE_SKU']){
			$arResult['ADDITIONAL_GALLERY'] = $arOffersAdditionalGallery ? array_merge($arOffersAdditionalGallery, $arElementAdditionalGallery) : $arElementAdditionalGallery;
		}
		else{
			foreach($arOffersAdditionalGallery as $offerID => $arGallery){
				$arResult['ADDITIONAL_GALLERY'][$offerID] = $arOffersAdditionalGallery[$offerID] ? array_merge($arOffersAdditionalGallery[$offerID], $arElementAdditionalGallery) : $arElementAdditionalGallery;
			}
		}
	}
	else{
		$arResult['ADDITIONAL_GALLERY'] = $arElementAdditionalGallery;
	}

	unset($arElementAdditionalGallery, $arOffersAdditionalGallery);
}

$arResult["TMP_OFFERS_PROP"] = array();

$hasVideo = false;

if ($arResult['CATALOG'] && isset($arResult['OFFERS']) && !empty($arResult['OFFERS']))
{
	$boolSKUDisplayProps = false;

	$arResultSKUPropIDs = array();
	$arFilterProp = array();
	$arNeedValues = array();
	if('TYPE_1' == $arParams['TYPE_SKU'] && $arResult['OFFERS'] ){
		foreach ($arResult['OFFERS'] as &$arOffer)
		{
			foreach ($arSKUPropIDs as &$strOneCode)
			{
				if (isset($arOffer['DISPLAY_PROPERTIES'][$strOneCode]))
				{
					$arResultSKUPropIDs[$strOneCode] = true;
					if (!isset($arNeedValues[$arSKUPropList[$strOneCode]['ID']]))
						$arNeedValues[$arSKUPropList[$strOneCode]['ID']] = array();
					$valueId = (
						$arSKUPropList[$strOneCode]['PROPERTY_TYPE'] == Iblock\PropertyTable::TYPE_LIST
						? $arOffer['DISPLAY_PROPERTIES'][$strOneCode]['VALUE_ENUM_ID']
						: $arOffer['DISPLAY_PROPERTIES'][$strOneCode]['VALUE']
					);
					$arNeedValues[$arSKUPropList[$strOneCode]['ID']][$valueId] = $valueId;
					unset($valueId);
					if (!isset($arFilterProp[$strOneCode]))
						$arFilterProp[$strOneCode] = $arSKUPropList[$strOneCode];
				}
			}
			unset($strOneCode);
		}
		unset($arOffer);

		CIBlockPriceTools::getTreePropertyValues($arSKUPropList, $arNeedValues);
		$arResult["TMP_OFFERS_PROP"] = $arSKUPropList;
	}

	$arSKUPropIDs = array_keys($arSKUPropList);
	$arSKUPropKeys = array_fill_keys($arSKUPropIDs, false);


	$arMatrixFields = $arSKUPropKeys;
	$arMatrix = array();

	$arNewOffers = array();

	$arIDS = array($arResult['ID']);
	$offerSet = array();
	$arResult['OFFER_GROUP'] = false;
	$arResult['OFFERS_PROP'] = false;

	$arDouble = array();

	foreach ($arResult['OFFERS'] as $keyOffer => $arOffer)
	{
		$arOffer['ID'] = (int)$arOffer['ID'];
		if (isset($arDouble[$arOffer['ID']]))
			continue;
		$arIDS[] = $arOffer['ID'];
		$boolSKUDisplayProperties = false;
		$arOffer['OFFER_GROUP'] = false;
		$arRow = array();
		foreach ($arSKUPropIDs as $propkey => $strOneCode)
		{
			$arCell = array(
				'VALUE' => 0,
				'SORT' => PHP_INT_MAX,
				'NA' => true
			);
			if (isset($arOffer['DISPLAY_PROPERTIES'][$strOneCode]))
			{
				$arMatrixFields[$strOneCode] = true;
				$arCell['NA'] = false;
				if ('directory' == $arSKUPropList[$strOneCode]['USER_TYPE'])
				{
					$intValue = $arSKUPropList[$strOneCode]['XML_MAP'][$arOffer['DISPLAY_PROPERTIES'][$strOneCode]['VALUE']];
					$arCell['VALUE'] = $intValue;
				}
				elseif ('L' == $arSKUPropList[$strOneCode]['PROPERTY_TYPE'])
				{
					$arCell['VALUE'] = (int)$arOffer['DISPLAY_PROPERTIES'][$strOneCode]['VALUE_ENUM_ID'];
				}
				elseif ('E' == $arSKUPropList[$strOneCode]['PROPERTY_TYPE'])
				{
					$arCell['VALUE'] = (int)$arOffer['DISPLAY_PROPERTIES'][$strOneCode]['VALUE'];
				}
				$arCell['SORT'] = $arSKUPropList[$strOneCode]['VALUES'][$arCell['VALUE']]['SORT'];
			}
			$arRow[$strOneCode] = $arCell;
		}
		$arMatrix[$keyOffer] = $arRow;

		CIBlockPriceTools::setRatioMinPrice($arOffer, false);

		$arOffer['PREVIEW_PICTURE_FIELD'] = $arOffer['PREVIEW_PICTURE'];

		$arOffer['MORE_PHOTO'] = array();
		$arOffer['MORE_PHOTO_COUNT'] = 0;
		$arOffer['ALT_TITLE_GET'] = $arParams['ALT_TITLE_GET'];
		$offerSlider = CNext::getSliderForItemExt($arOffer, $arParams['OFFER_ADD_PICT_PROP'], true); // $arParams['ADD_DETAIL_TO_SLIDER'] == 'Y'

		$arOffer['MORE_PHOTO'] = $offerSlider;

		if($arOffer['MORE_PHOTO']){
			foreach($arOffer['MORE_PHOTO'] as $i => $arImage){
				if($arImage["ID"]){
					$arOffer['MORE_PHOTO'][$i]["BIG"]['src'] = CFile::GetPath($arImage["ID"]);
					$arOffer['MORE_PHOTO'][$i]["SMALL"] = CFile::ResizeImageGet($arImage["ID"], array("width" => 500, "height" => 500), BX_RESIZE_IMAGE_PROPORTIONAL, true, array());
					$arOffer['MORE_PHOTO'][$i]["THUMB"] = CFile::ResizeImageGet($arImage["ID"], array("width" => 92, "height" => 92), BX_RESIZE_IMAGE_PROPORTIONAL, true, array());
				}
			}
		}
		if($arResult['MORE_PHOTO']){
			foreach($arResult['MORE_PHOTO'] as $i => $arImage){
				if($arImage["ID"]){
					// product detail&galery
					$j = count($arOffer['MORE_PHOTO']);
					$arOffer['MORE_PHOTO'][$j] = $productSlider[$i];
				}
				elseif(strlen($arImage["SRC"])){
					// product noimage
					if($j = 0){
						$arOffer['MORE_PHOTO'][$j]["BIG"]['src'] = $arOffer['MORE_PHOTO'][$j]["SMALL"]['src'] = $arImage["SRC"];
					}
				}
			}
		}

		$arOffer['MORE_PHOTO'] = ndUniqueSlider((array)$arOffer['MORE_PHOTO']);
		$arOffer['MORE_PHOTO_COUNT'] = count($arOffer['MORE_PHOTO']);

		/*if (CIBlockPriceTools::clearProperties($arOffer['DISPLAY_PROPERTIES'], $arParams['OFFER_TREE_PROPS']))
		{
			$boolSKUDisplayProps = true;
		}*/
		$boolSKUDisplayProps = !empty($arOffer['DISPLAY_PROPERTIES']);

		$arDouble[$arOffer['ID']] = true;
		$arNewOffers[$keyOffer] = $arOffer;
	}
	$arResult['OFFERS'] = $arNewOffers;
	$arResult['SHOW_OFFERS_PROPS'] = $boolSKUDisplayProps;

	$arUsedFields = $arSortFields = $arPropSKU = array();

	foreach ($arSKUPropIDs as $propkey => $strOneCode)
	{
		$boolExist = $arMatrixFields[$strOneCode];
		foreach ($arMatrix as $keyOffer => $arRow)
		{
			if ($boolExist)
			{
				if (!isset($arResult['OFFERS'][$keyOffer]['TREE']))
					$arResult['OFFERS'][$keyOffer]['TREE'] = array();
				$arResult['OFFERS'][$keyOffer]['TREE']['PROP_'.$arSKUPropList[$strOneCode]['ID']] = $arMatrix[$keyOffer][$strOneCode]['VALUE'];
				$arResult['OFFERS'][$keyOffer]['SKU_SORT_'.$strOneCode] = $arMatrix[$keyOffer][$strOneCode]['SORT'];
				$arUsedFields[$strOneCode] = true;
				$arSortFields['SKU_SORT_'.$strOneCode] = SORT_NUMERIC;

				$arPropSKU[$strOneCode][$arMatrix[$keyOffer][$strOneCode]["VALUE"]] = $arSKUPropList[$strOneCode]["VALUES"][$arMatrix[$keyOffer][$strOneCode]["VALUE"]];
			}
			else
			{
				unset($arMatrix[$keyOffer][$strOneCode]);
			}
		}

		if($arPropSKU[$strOneCode]){
			// sort sku prop values
			Collection::sortByColumn($arPropSKU[$strOneCode], array("SORT" => array(SORT_NUMERIC, SORT_ASC), "NAME" => array(SORT_STRING, SORT_ASC)));
			$arSKUPropList[$strOneCode]["VALUES"] = $arPropSKU[$strOneCode];
		}
	}
	$arResult['OFFERS_PROP'] = $arUsedFields;
	$arResult['OFFERS_PROP_CODES'] = (!empty($arUsedFields) ? base64_encode(serialize(array_keys($arUsedFields))) : '');

	unset($arPropSKU);

	if('TYPE_1' != $arParams['TYPE_SKU'] )
		$arSortFields[strtoupper($arParams["OFFERS_SORT_FIELD"])] = ($arParams["OFFERS_SORT_ORDER"] == "asc" ? SORT_ASC : SORT_DESC);

	Collection::sortByColumn($arResult['OFFERS'], $arSortFields);

	/*offers & nabor*/
	$offerSet = array();
	if (!empty($arIDS) && CBXFeatures::IsFeatureEnabled('CatCompleteSet'))
	{
		$offerSet = array_fill_keys($arIDS, false);
		$rsSets = CCatalogProductSet::getList(
			array(),
			array(
				'@OWNER_ID' => $arIDS,
				'=SET_ID' => 0,
				'=TYPE' => CCatalogProductSet::TYPE_GROUP
			),
			false,
			false,
			array('ID', 'OWNER_ID')
		);
		while ($arSet = $rsSets->Fetch())
		{
			$arSet['OWNER_ID'] = (int)$arSet['OWNER_ID'];
			$offerSet[$arSet['OWNER_ID']] = true;
			$arResult['OFFER_GROUP'] = true;
		}
		if ($offerSet[$arResult['ID']])
		{
			foreach ($offerSet as &$setOfferValue)
			{
				if ($setOfferValue === false)
				{
					$setOfferValue = true;
				}
			}
			unset($setOfferValue);
			unset($offerSet[$arResult['ID']]);
		}
		if ($arResult['OFFER_GROUP'])
		{
			$offerSet = array_filter($offerSet);
			$arResult['OFFER_GROUP_VALUES'] = array_keys($offerSet);
		}
	}

	$arMatrix = array();
	$intSelected = -1;
	$arResult['MIN_PRICE'] = false;
	$arResult['MIN_BASIS_PRICE'] = false;
	$arPropsSKU=array();
	$arOfferProps = implode(';', (array)$arParams['OFFERS_CART_PROPERTIES']);

	$postfix = '';
	global $arSite;
	if(\Bitrix\Main\Config\Option::get("aspro.next", "HIDE_SITE_NAME_TITLE", "N")=="N")
		$postfix = ' - '.$arSite['SITE_NAME'];

	$bChangeTitleItem = \Bitrix\Main\Config\Option::get('aspro.next', 'CHANGE_TITLE_ITEM_DETAIL', 'N') === 'Y';


	if('TYPE_1' == $arParams['TYPE_SKU'] && $arResult['OFFERS'] ){
		foreach ($arResult['OFFERS'] as $keyOffer => $arOffer)
		{
			/*if ($arItem['OFFER_ID_SELECTED'] > 0 || $arOffer['CAN_BUY'] && $intSelected < 0){
				$intSelected = $keyOffer;
			}*/

			if ($arResult['OFFER_ID_SELECTED'] > 0)
				$foundOffer = ($arResult['OFFER_ID_SELECTED'] == $arOffer['ID']);
			if ($foundOffer)
				$intSelected = $keyOffer;

			/* Беречь цену первого предложения: в Aspro здесь проверялось
			   $arItem['MIN_PRICE'], но $arItem не заполняется, и MIN_PRICE
			   каждый раз перезаписывался ценой последнего предложения (24.12.2026). */
			if (empty($arResult['MIN_PRICE']))
			{
				//$arItem['MIN_PRICE'] = (isset($arOffer['RATIO_PRICE']) ? $arOffer['RATIO_PRICE'] : $arOffer['MIN_PRICE']);
				$arResult['MIN_PRICE'] = $arOffer['MIN_PRICE'];
				$arItem['MIN_BASIS_PRICE'] = $arOffer['MIN_PRICE'];
			}
			$arSKUProps = false;
			if (!empty($arOffer['DISPLAY_PROPERTIES']))
			{
				$boolSKUDisplayProps = true;
				$arSKUProps = array();
				foreach ($arOffer['DISPLAY_PROPERTIES'] as &$arOneProp)
				{
					if ('F' == $arOneProp['PROPERTY_TYPE'] || ($arParams['OFFER_TREE_PROPS'] && in_array($arOneProp['CODE'], $arParams['OFFER_TREE_PROPS'])))
						continue;
					$arOneProp['SHOW_HINTS'] = $arParams['SHOW_HINTS'];
					$arSKUProps[] = array(
						'NAME' => $arOneProp['NAME'],
						'VALUE' => $arOneProp['DISPLAY_VALUE'],
						'CODE' => $arOneProp['CODE'],
						'SHOW_HINTS' => $arParams['SHOW_HINTS'],
						'HINT' => $arOneProp['HINT'],
					);
					$arPropsSKU[]=$arOneProp;
				}
				unset($arOneProp);
			}

			if (isset($offerSet[$arOffer['ID']]))
			{
				$arOffer['OFFER_GROUP'] = true;
				$arResult['OFFERS'][$keyOffer]['OFFER_GROUP'] = true;
			}
			reset($arOffer['MORE_PHOTO']);

			$totalCount = CNext::GetTotalCount($arOffer, $arParams);
			$arOffer['IS_OFFER'] = 'Y';
			$arOffer['IBLOCK_ID'] = $arResult['IBLOCK_ID'];
			$arPriceTypeID = array();
			if($arOffer['PRICES'])
			{
				foreach($arOffer['PRICES'] as $priceKey => $arOfferPrice)
				{
					if($arOfferPrice['CAN_BUY'] == 'Y')
						$arPriceTypeID[] = $arOfferPrice['PRICE_ID'];
					if($arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']])
						$arOffer['PRICES'][$priceKey]['GROUP_NAME'] = $arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']];
				}
			}
			//format offer prices when USE_PRICE_COUNT
			$sPriceMatrix = '';
			if($arParams['USE_PRICE_COUNT'] == 'Y')
			{
				if(function_exists('CatalogGetPriceTableEx') && (isset($arOffer['PRICE_MATRIX'])) && !$arOffer['PRICE_MATRIX'] && $arPriceTypeID)
				{
					$arOffer['PRICE_MATRIX'] = CatalogGetPriceTableEx($arOffer["ID"], 0, $arPriceTypeID, 'Y', $arConvertParams);
					if(count($arOffer['PRICE_MATRIX']['ROWS']) <= 1)
					{
						$arOffer['PRICE_MATRIX'] = '';
					}
					$arResult['OFFERS'][$keyOffer]['PRICE_MATRIX'] = $arOffer['PRICE_MATRIX'];
				}

				$arOffer = array_merge($arOffer, CNext::formatPriceMatrix($arOffer));
				$sPriceMatrix = CNext::showPriceMatrix($arOffer, $arParams, $arOffer['~CATALOG_MEASURE_NAME']);
			}

			$arAddToBasketData = CNext::GetAddToBasketArray($arOffer, $totalCount, $arParams["DEFAULT_COUNT"], $arParams["BASKET_URL"], true, $arItemIDs["ALL_ITEM_IDS"], 'btn-lg w_icons', $arParams);
			$arAddToBasketData["HTML"] = str_replace('data-item', 'data-props="'.$arOfferProps.'" data-item', $arAddToBasketData["HTML"]);

			$firstPhoto = current($arOffer['MORE_PHOTO']);
			$arOneRow = array(
				'ID' => $arOffer['ID'],
				'NAME' => $arOffer['~NAME'],
				'IBLOCK_ID' => $arOffer['IBLOCK_ID'],
				'TREE' => $arOffer['TREE'],
				'PRICE' => $arOffer['MIN_PRICE'],
				'PRICES' => $arOffer['PRICES'],
				'POSTFIX' => $postfix,
				'USE_PRICE_COUNT' => $arParams['USE_PRICE_COUNT'],
				"SHOW_DISCOUNT_TIME_EACH_SKU" => $arParams["SHOW_DISCOUNT_TIME_EACH_SKU"],
				'SHOW_ARTICLE_SKU' => $arParams['SHOW_ARTICLE_SKU'],
				'ARTICLE_SKU' => ($arParams['SHOW_ARTICLE_SKU'] == 'Y' ? (isset($arResult['PROPERTIES']['CML2_ARTICLE']['VALUE']) && $arResult['PROPERTIES']['CML2_ARTICLE']['VALUE'] ? '<span class="block_title" itemprop="name">'.GetMessage('ITEM_ARTICLE').'</span><span class="value" itemprop="value">'.$arResult['PROPERTIES']['CML2_ARTICLE']['VALUE'].'</span>' : '') : ''),
				'PRICE_MATRIX' => $sPriceMatrix,
				'BASIS_PRICE' => $arOffer['MIN_PRICE'],
				'DISPLAY_PROPERTIES' => $arSKUProps,
				'PREVIEW_PICTURE' => $arOffer["PREVIEW_PICTURE"],
				'PREVIEW_TEXT' => $arOffer["PREVIEW_TEXT"],
				'POPUP_VIDEO' => (isset($arOffer['PROPERTIES']['POPUP_VIDEO']) && $arOffer['PROPERTIES']['POPUP_VIDEO']['VALUE'] ? $arOffer['PROPERTIES']['POPUP_VIDEO']['VALUE'] : $arResult['PROPERTIES']['POPUP_VIDEO']['VALUE']),
				'DETAIL_PICTURE' => $firstPhoto,
				'CHECK_QUANTITY' => $arOffer['CHECK_QUANTITY'],
				'MAX_QUANTITY' => $totalCount,
				'STEP_QUANTITY' => $arOffer['CATALOG_MEASURE_RATIO'],
				'QUANTITY_FLOAT' => is_double($arOffer['CATALOG_MEASURE_RATIO']),
				'WEIGHT' => $arOffer['~CATALOG_WEIGHT'],
				'WIDTH' => $arOffer['~CATALOG_WIDTH'],
				'HEIGHT' => $arOffer['~CATALOG_HEIGHT'],
				'LENGTH' => $arOffer['~CATALOG_LENGTH'],
				'MEASURE' => $arOffer['~CATALOG_MEASURE_NAME'],
				'OFFER_GROUP' => (isset($offerSet[$arOffer['ID']]) && $offerSet[$arOffer['ID']]),
				'CAN_BUY' => ($arAddToBasketData['CAN_BUY'] ? 'Y' : $arOffer['CAN_BUY']),
				'CATALOG_SUBSCRIBE' => $arOffer['CATALOG_SUBSCRIBE'],
				'SLIDER' => $arOffer['MORE_PHOTO'],
				'SLIDER_COUNT' => $arOffer['MORE_PHOTO_COUNT'],
				'AVAILIABLE' => CNext::GetQuantityArray($totalCount, array(), "Y"),
				'URL' => $arOffer['DETAIL_PAGE_URL'],
				'CONFIG' => $arAddToBasketData,
				'HTML' => $arAddToBasketData["HTML"],
				'PRODUCT_QUANTITY_VARIABLE' => $arParams["PRODUCT_QUANTITY_VARIABLE"],
				'TYPE_SKU' => $arParams["TYPE_SKU"],
				'SHOW_ONE_CLICK_BUY' => $arParams["SHOW_ONE_CLICK_BUY"],
				'ONE_CLICK_BUY' => GetMessage("ONE_CLICK_BUY"),
				'OFFER_PROPS' => $arOfferProps,
				'TYPE_PROP' => $arParams["PROPERTIES_DISPLAY_TYPE"],
				'NO_PHOTO' => $arEmptyPreview,
				'SHOW_MEASURE' => ($arParams["SHOW_MEASURE"]=="Y" ? "Y" : "N"),
				'PRODUCT_ID' => $arResult['ID'],
				'PARENT_PICTURE' => $arResult["PREVIEW_PICTURE"],
				'ACTIVE' => $arOffer['ACTIVE'],
				'SUBSCRIPTION' => true,
				'ITEM_PRICE_MODE' => $arOffer['ITEM_PRICE_MODE'],
				'ITEM_PRICES' => $arOffer['ITEM_PRICES'],
				'ITEM_PRICE_SELECTED' => $arOffer['ITEM_PRICE_SELECTED'],
				'ITEM_QUANTITY_RANGES' => $arOffer['ITEM_QUANTITY_RANGES'],
				'ITEM_QUANTITY_RANGE_SELECTED' => $arOffer['ITEM_QUANTITY_RANGE_SELECTED'],
				'ITEM_MEASURE_RATIOS' => $arOffer['ITEM_MEASURE_RATIOS'],
				'ITEM_MEASURE_RATIO_SELECTED' => $arOffer['ITEM_MEASURE_RATIO_SELECTED'],
				'ADDITIONAL_GALLERY' => $arResult['ADDITIONAL_GALLERY'][$arOffer['ID']],
			);
			
			
			if($arOffer['PROPERTIES']['PRODUCT_VIDEO']['VALUE'] || $arResult['PROPERTIES']['POPUP_VIDEO']['VALUE']){
                $hasVideo = true;
                $arOneRow['PROD_VIDEO'] = ($arOffer['PROPERTIES']['PRODUCT_VIDEO']['VALUE'])?$arOffer['PROPERTIES']['PRODUCT_VIDEO']['VALUE']:$arResult['PROPERTIES']['POPUP_VIDEO']['VALUE'];
            }
			if($arOneRow["PRICE"]["DISCOUNT_DIFF"]){
				$percent=round(($arOneRow["PRICE"]["DISCOUNT_DIFF"]/$arOneRow["PRICE"]["VALUE"])*100, 2);
				$arOneRow["PRICE"]["DISCOUNT_DIFF_PERCENT_RAW"]="-".$percent."%";
			}

			if($bChangeTitleItem){
				$ipropValues = new \Bitrix\Iblock\InheritedProperty\ElementValues($arResult["SKU_IBLOCK_ID"], $arOffer['ID']);
				$arOneRow['IPROPERTY_VALUES'] = $ipropValues->getValues();
			}

			$arMatrix[$keyOffer] = $arOneRow;
		}
	}
	/*set min_price_id*/
	if('TYPE_1' != $arParams['TYPE_SKU'] && $arResult['OFFERS'] ){
		$arResult['MIN_PRICE'] = CNext::getMinPriceFromOffersExt(
			$arResult['OFFERS'],
			$boolConvert ? $arResult['CONVERT_CURRENCY']['CURRENCY_ID'] : $strBaseCurrency
		);
		$arTmpProps=array();

		$minItemPriceID = 0;
		$minItemPrice = 0;
		$minItemPriceFormat = "";
		$imgOffers=true;
		foreach ($arResult['OFFERS'] as $keyOffer => $arOffer){
			$imgID=($arOffer['PREVIEW_PICTURE'] ? $arOffer['PREVIEW_PICTURE'] : ($arOffer['DETAIL_PICTURE'] ? $arOffer['DETAIL_PICTURE'] : false));
			if(!$imgID){
				$imgOffers=false;
			}
			if($arOffer["MIN_PRICE"]["CAN_ACCESS"]){
				if($arOffer["MIN_PRICE"]["DISCOUNT_VALUE"] < $arOffer["MIN_PRICE"]["VALUE"]){
					$minOfferPrice = $arOffer["MIN_PRICE"]["DISCOUNT_VALUE"];
					$minOfferPriceFormat = $arOffer["MIN_PRICE"]["PRINT_DISCOUNT_VALUE"];
					$minOfferPriceID = $arOffer["MIN_PRICE"]["PRICE_ID"];
				}
				else{
					$minOfferPrice = $arOffer["MIN_PRICE"]["VALUE"];
					$minOfferPriceFormat = $arOffer["MIN_PRICE"]["PRINT_VALUE"];
					$minOfferPriceID = $arOffer["MIN_PRICE"]["PRICE_ID"];
				}

				if($minItemPrice > 0 && $minOfferPrice < $minItemPrice){
					$minItemPrice = $minOfferPrice;
					$minItemPriceFormat = $minOfferPriceFormat;
					$minItemPriceID = $minOfferPriceID;
					$minItemID = $arOffer["ID"];
				}
				elseif($minItemPrice == 0){
					$minItemPrice = $minOfferPrice;
					$minItemPriceFormat = $minOfferPriceFormat;
					$minItemPriceID = $minOfferPriceID;
					$minItemID = $arOffer["ID"];
				}
			}
			if($arParams["OFFERS_PROPERTY_CODE"])
			{
				foreach($arParams["OFFERS_PROPERTY_CODE"] as $code)
				{
					if(!isset($arTmpProps[$code]))
					{
						$arTmpProps[$code] = array(
							"NAME" => $arOffer["PROPERTIES"][$code]["NAME"],
							"CODE" => $code,
							"HINT" => $arOffer["PROPERTIES"][$code]["HINT"],
							"ID" => $arOffer["PROPERTIES"][$code]["ID"],
							"PROPERTY_TYPE" => $arOffer["PROPERTIES"][$code]["PROPERTY_TYPE"],
							"IS_EMPTY" => true
						);
					}

					if (!$arOffer["PROPERTIES"][$code]["VALUE"])
					{
						$arResult['OFFERS'][$keyOffer][] = GetMessage("EMPTY_VALUE_SKU");
						continue;
					}

					$arTmpProps[$code]["IS_EMPTY"] = false;

					if(is_array($arOffer["PROPERTIES"][$code]["VALUE"]))
					{
						if($arOffer["PROPERTIES"][$code]['PROPERTY_TYPE'] == 'E')
							$arResult['OFFERS'][$keyOffer][] = implode('/', (array)$arOffer["PROPERTIES"][$code]["DISPLAY_VALUE"]);
						else
							$arResult['OFFERS'][$keyOffer][] = implode("/", (array)$arOffer["PROPERTIES"][$code]["VALUE"]);
					}
					else
					{
						if($arOffer["PROPERTIES"][$code]['PROPERTY_TYPE'] == 'E')
							$arResult['OFFERS'][$keyOffer][] = $arOffer["PROPERTIES"][$code]["DISPLAY_VALUE"];
						else
							$arResult['OFFERS'][$keyOffer][] = $arOffer["PROPERTIES"][$code]["VALUE"];
					}
				}
			}

			//format offer prices when USE_PRICE_COUNT
			if($arParams['USE_PRICE_COUNT'] == 'Y')
			{
				$arPriceTypeID = array();
				if($arOffer['PRICES'])
				{
					foreach($arOffer['PRICES'] as $priceKey => $arOfferPrice)
					{
						if($arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']])
						{
							$arPriceTypeID[] = $arOfferPrice['PRICE_ID'];
							$arOffer['PRICES'][$priceKey]['GROUP_NAME'] = $arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']];
						}
					}
				}
				if(function_exists('CatalogGetPriceTableEx') && (isset($arOffer['PRICE_MATRIX'])) && !$arOffer['PRICE_MATRIX'])
					$arOffer["PRICE_MATRIX"] = CatalogGetPriceTableEx($arOffer["ID"], 0, $arPriceTypeID, 'Y', $arConvertParams);

				if(count($arOffer['PRICE_MATRIX']['ROWS']) <= 1)
				{
					$arOffer['PRICE_MATRIX'] = '';
				}

				$arResult['OFFERS'][$keyOffer] = array_merge($arOffer, CNext::formatPriceMatrix($arOffer));
			}
		}
		$arResult['MIN_PRICE']["MIN_PRICE_ID"]=$minItemPriceID;
		$arResult['MIN_PRICE']["MIN_ITEM_ID"]=$minItemID;

		$arResult["SKU_PROPERTIES"]=$arTmpProps;
		$arResult["SKU_IMD"]=$imgOffers;
	}

	if (-1 == $intSelected){
		$intSelected = 0;
	}
	if($arIDS && count($arIDS)>1){
		if(isset($arParams["SKU_DETAIL_ID"]) && strlen($arParams["SKU_DETAIL_ID"])>0){
			foreach($arMatrix as $key=>$arItem){
				if($arItem["ID"]==$arParams["SKU_DETAIL_ID"]){
					$intSelected=$key;
					break;
				}
			}
		}
	}
	$arResult['JS_OFFERS'] = $arMatrix;
	$arResult['OFFERS_SELECTED'] = $intSelected;

	/* Цена выбранного ?oid= предложения — в MIN_PRICE, чтобы серверная цена и
	   og:price:amount совпадали с длиной в адресе (24.12.2026). */
	if ('TYPE_1' === $arParams['TYPE_SKU'] && !empty($arResult['OFFERS'][$intSelected]['MIN_PRICE'])) {
		$arResult['MIN_PRICE'] = $arResult['OFFERS'][$intSelected]['MIN_PRICE'];
	}

	$arResult['OFFERS_IBLOCK'] = $arSKU['IBLOCK_ID'];
			
	if ('TYPE_1' === $arParams['TYPE_SKU'] && $arResult['OFFERS'] ) {
		//more photo for current offer
		if( isset($arResult['OFFERS'][$arResult['OFFERS_SELECTED']]) && is_array($arResult['OFFERS'][$arResult['OFFERS_SELECTED']]['MORE_PHOTO']) ){
			$arResult['MORE_PHOTO'] = $bEmptyPictureProduct && $arResult['OFFERS'][$arResult['OFFERS_SELECTED']]['MORE_PHOTO_COUNT'] > 0 ? $arResult['OFFERS'][$arResult['OFFERS_SELECTED']]['MORE_PHOTO'] : array_merge($arResult['OFFERS'][$arResult['OFFERS_SELECTED']]['MORE_PHOTO'], $arResult['MORE_PHOTO']);
			$arResult['MORE_PHOTO'] = ndUniqueSlider((array)$arResult['MORE_PHOTO']);
			$arResult['MORE_PHOTO_COUNT'] = count($arResult['MORE_PHOTO']);
		}
	}
}

if ($arResult['MODULES']['catalog'] && $arResult['CATALOG'])
{
	if ($arResult['CATALOG_TYPE'] == CCatalogProduct::TYPE_PRODUCT || $arResult['CATALOG_TYPE'] == CCatalogProduct::TYPE_SET)
	{
		CIBlockPriceTools::setRatioMinPrice($arResult, false);
		$arResult['MIN_BASIS_PRICE'] = $arResult['MIN_PRICE'];
	}
	if (CBXFeatures::IsFeatureEnabled('CatCompleteSet') && $arResult['CATALOG_TYPE'] == CCatalogProduct::TYPE_PRODUCT)
	{
		$rsSets = CCatalogProductSet::getList(
			array(),
			array(
				'@OWNER_ID' => $arResult['ID'],
				'=SET_ID' => 0,
				'=TYPE' => CCatalogProductSet::TYPE_GROUP
			),
			false,
			false,
			array('ID', 'OWNER_ID')
		);
		if ($arSet = $rsSets->Fetch())
		{
			$arResult['OFFER_GROUP'] = true;
		}
	}
	if($arParams['USE_PRICE_COUNT'] == 'Y')
	{
		if($arResult['OFFERS'])
		{
			foreach($arResult['OFFERS'] as $keyOffer => $arOffer)
			{
				//format prices when USE_PRICE_COUNT
				if($arOffer['PRICES'])
				{
					foreach($arOffer['PRICES'] as $priceKey => $arOfferPrice)
					{
						if($arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']])
						{
							$arPriceTypeID[] = $arOfferPrice['PRICE_ID'];
							$arOffer['PRICES'][$priceKey]['GROUP_NAME'] = $arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']];
						}
					}
				}
				if(function_exists('CatalogGetPriceTableEx') && (isset($arOffer['PRICE_MATRIX'])) && !$arOffer['PRICE_MATRIX'])
				{
					$arPriceTypeID = array();
					if($arOffer['PRICES'])
					{
						foreach($arOffer['PRICES'] as $priceKey => $arOfferPrice)
						{
							if($arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']])
							{
								$arPriceTypeID[] = $arOfferPrice['PRICE_ID'];
								$arOffer['PRICES'][$priceKey]['GROUP_NAME'] = $arOffer['CATALOG_GROUP_NAME_'.$arOfferPrice['PRICE_ID']];
							}
						}
					}
					$arOffer["PRICE_MATRIX"] = CatalogGetPriceTableEx($arOffer["ID"], 0, $arPriceTypeID, 'Y', $arConvertParams);
				}
				$arOffer["FIX_PRICE_MATRIX"] = CNext::checkPriceRangeExt($arOffer);
				$arResult['OFFERS'][$keyOffer] = array_merge($arOffer, CNext::formatPriceMatrix($arOffer));
			}
			$arResult['MIN_PRICE'] = CNext::getMinPriceFromOffersExt(
				$arResult['OFFERS'],
				$boolConvert ? $arResult['CONVERT_CURRENCY']['CURRENCY_ID'] : $strBaseCurrency
			);
		}
		else
		{
			$arResult["FIX_PRICE_MATRIX"] = CNext::checkPriceRangeExt($arResult);
		}
	}

	if($arResult['OFFERS']) {
		$arResult['MAX_PRICE'] = CNext::getMaxPriceFromOffersExt(
			$arResult['OFFERS'],
			$boolConvert ? $arResult['CONVERT_CURRENCY']['CURRENCY_ID'] : $strBaseCurrency
		);
	}

	//format prices when USE_PRICE_COUNT
	$arResult = array_merge($arResult, CNext::formatPriceMatrix($arResult));
}




/*complect*/
if(true || $arParams["SHOW_KIT_PARTS"] == "Y"){
	//const TYPE_SET = 1;
	//const TYPE_GROUP = 2;
	$arSetItems = $arSetItemsOtherID = array();

	$arSets = CCatalogProductSet::getAllSetsByProduct($arResult["ID"], 1);

	if (is_array($arSets) && !empty($arSets))
	{
		foreach( $arSets as $key => $set) {
			\Bitrix\Main\Type\Collection::sortByColumn($set["ITEMS"], array('SORT' => SORT_ASC));
			foreach($set["ITEMS"] as $i=>$val) {
				$arSetItems[] = $val["ITEM_ID"];
				$arSetItemsOtherID[$val["ITEM_ID"]]["SORT"] = $val["SORT"];
				$arSetItemsOtherID[$val["ITEM_ID"]]["QUANTITY"] = $val["QUANTITY"];
			}
		}
	}
	$arResultPrices = CIBlockPriceTools::GetCatalogPrices($arParams["IBLOCK_ID"], $arParams["PRICE_CODE"]);

	$arSelect = Array("ID", "IBLOCK_ID", "NAME", "DETAIL_PAGE_URL", "PREVIEW_PICTURE", "DETAIL_PICTURE");
	$arPriceTypeID = array();
	foreach($arResultPrices as &$value)
	{
		if ($value['CAN_VIEW'] && $value['CAN_BUY'])
		{
			$arSelect[] = $value["SELECT"];
			$arPriceTypeID[]=  $value["ID"];
		}
	}
	if (!empty($arSetItems))
	{
		$db_res = CIBlockElement::GetList(Array("SORT"=>"ASC"), Array("ID"=>$arSetItems), false, false, $arSelect);
		$bShowQuantity = false;
		while ($res = $db_res->GetNext())
		{
			$res["SORT"] = $arSetItemsOtherID[$res["ID"]]["SORT"];
			$res["QUANTITY"] = $arSetItemsOtherID[$res["ID"]]["QUANTITY"];
			$arResult["SET_ITEMS"][$res['ID']] = $res;
			if($arSetItemsOtherID[$res["ID"]]["QUANTITY"] > 1)
				$bShowQuantity = true;
		}
		$arResult["SET_ITEMS_QUANTITY"] = $bShowQuantity;
		$arResult["SET_ITEMS"] = array_values($arResult["SET_ITEMS"]);
		\Bitrix\Main\Type\Collection::sortByColumn($arResult["SET_ITEMS"], array('SORT' => SORT_ASC));
	}

	$bCatalog = CModule::IncludeModule('catalog');

	if (is_array($arResult["SET_ITEMS"]) && !empty($arResult["SET_ITEMS"]))
	{
		foreach($arResult["SET_ITEMS"] as $key => $setItem)
		{
			$arResult["SET_ITEMS"][$key]["MEASURE"] = \Bitrix\Catalog\ProductTable::getCurrentRatioWithMeasure($setItem['ID']);
			if($arParams["USE_PRICE_COUNT"])
			{
				if($bCatalog)
				{
					$arResult["SET_ITEMS"][$key]["PRICE_MATRIX"] = CatalogGetPriceTableEx($arResult["SET_ITEMS"][$key]["ID"], 0, $arPriceTypeID, 'Y', $arConvertParams);
					foreach($arResult["SET_ITEMS"][$key]["PRICE_MATRIX"]["COLS"] as $keyColumn=>$arColumn)
						$arResult["SET_ITEMS"][$key]["PRICE_MATRIX"]["COLS"][$keyColumn]["NAME_LANG"] = htmlspecialcharsbx($arColumn["NAME_LANG"]);
				}
			}
			else
			{
				$arResult["SET_ITEMS"][$key]["PRICES"] = CIBlockPriceTools::GetItemPrices($arParams["IBLOCK_ID"], $arResultPrices, $arResult["SET_ITEMS"][$key], $arParams['PRICE_VAT_INCLUDE'], $arConvertParams);
				if (!empty($arResult["SET_ITEMS"][$key]["PRICES"]))
				{
					foreach ($arResult["SET_ITEMS"][$key]['PRICES'] as &$arOnePrice)
					{ if ('Y' == $arOnePrice['MIN_PRICE']) { $arResult["SET_ITEMS"][$key]['MIN_PRICE'] = $arOnePrice; break;} }
					unset($arOnePrice);
				}

			}
		}
	}
}

if (!empty($arResult['DISPLAY_PROPERTIES'])){
	foreach ($arResult['DISPLAY_PROPERTIES'] as $propKey => $arDispProp){
		if ('F' == $arDispProp['PROPERTY_TYPE'])
			unset($arResult['DISPLAY_PROPERTIES'][$propKey]);
	}
}

$arResult['VISIBLE_PROPS'] = array();
if (!empty($arResult['DISPLAY_PROPERTIES'])){

	foreach ($arResult['DISPLAY_PROPERTIES'] as $propKey => $arDispProp){
		if ('F' == $arDispProp['PROPERTY_TYPE'])
			unset($arResult['DISPLAY_PROPERTIES'][$propKey]);
		elseif(!in_array($propKey, array("SERVICES", "BRAND", "HIT", "RECOMMEND", "NEW", "STOCK", "VIDEO", "VIDEO_YOUTUBE", "CML2_ARTICLE", "POPUP_VIDEO")))
			$arResult['VISIBLE_PROPS'][$propKey] = $arDispProp;
	}
}


if($arSKUPropList)
{
	foreach($arSKUPropList as $keySKU => $arPropSKU)
	{
		if(!$arPropSKU['HINT'])
		{
			$arTmp = CIBlockProperty::GetByID($arPropSKU["ID"], $arResult["SKU_IBLOCK_ID"])->Fetch();
			$arSKUPropList[$keySKU]['HINT'] = $arTmp['HINT'];
		}
		$arSKUPropList[$keySKU]['SHOW_HINTS'] = $arParams['SHOW_HINTS'];
	}
}

$arResult['SKU_PROPS'] = $arSKUPropList;
$arResult['DEFAULT_PICTURE'] = $arEmptyPreview;

$arResult['CURRENCIES'] = array();
if ($arResult['MODULES']['currency']){
	if ($boolConvert){
		$currencyFormat = CCurrencyLang::GetFormatDescription($arResult['CONVERT_CURRENCY']['CURRENCY_ID']);
		$arResult['CURRENCIES'] = array(
			array(
				'CURRENCY' => $arResult['CONVERT_CURRENCY']['CURRENCY_ID'],
				'FORMAT' => array(
					'FORMAT_STRING' => $currencyFormat['FORMAT_STRING'],
					'DEC_POINT' => $currencyFormat['DEC_POINT'],
					'THOUSANDS_SEP' => $currencyFormat['THOUSANDS_SEP'],
					'DECIMALS' => $currencyFormat['DECIMALS'],
					'THOUSANDS_VARIANT' => $currencyFormat['THOUSANDS_VARIANT'],
					'HIDE_ZERO' => $currencyFormat['HIDE_ZERO']
				)
			)
		);
		unset($currencyFormat);
	}else{
		$currencyIterator = CurrencyTable::getList(array(
			'select' => array('CURRENCY'),
			'filter' => array('BASE' => 'Y')
		));
		while ($currency = $currencyIterator->fetch()){
			$currencyFormat = CCurrencyLang::GetFormatDescription($currency['CURRENCY']);
			$arResult['CURRENCIES'][] = array(
				'CURRENCY' => $currency['CURRENCY'],
				'FORMAT' => array(
					'FORMAT_STRING' => $currencyFormat['FORMAT_STRING'],
					'DEC_POINT' => $currencyFormat['DEC_POINT'],
					'THOUSANDS_SEP' => $currencyFormat['THOUSANDS_SEP'],
					'DECIMALS' => $currencyFormat['DECIMALS'],
					'THOUSANDS_VARIANT' => $currencyFormat['THOUSANDS_VARIANT'],
					'HIDE_ZERO' => $currencyFormat['HIDE_ZERO']
				)
			);
		}
		unset($currencyFormat, $currency, $currencyIterator);
	}
}


/*akc*/
if (intVal($arParams["IBLOCK_STOCK_ID"])){
	$arSelect = array("ID", "IBLOCK_ID", "IBLOCK_SECTION_ID", "NAME", "PREVIEW_PICTURE", "PREVIEW_TEXT", "DETAIL_PAGE_URL", "DATE_ACTIVE_TO");
	$arResult["STOCK"]=CNextCache::CIBLockElement_GetList(array('CACHE' => array("TAG" => CNextCache::GetIBlockCacheTag($arParams["IBLOCK_STOCK_ID"]))), array("IBLOCK_ID" => $arParams["IBLOCK_STOCK_ID"], "ACTIVE"=>"Y", "ACTIVE_DATE" => "Y", "PROPERTY_LINK_GOODS" => $arResult["ID"]), false, false, $arSelect);
}

/*ASSOCIATED*/
if( !empty($arResult["PROPERTIES"]["ASSOCIATED"]["VALUE"]) ){
	$arSelect = array("ID", "IBLOCK_ID", "IBLOCK_SECTION_ID", "NAME", "PREVIEW_PICTURE", "PREVIEW_TEXT", "DETAIL_PAGE_URL");
	$arResult["ASSOCIATED"]=CNextCache::CIBLockElement_GetList(array('CACHE' => array("TAG" => CNextCache::GetIBlockCacheTag($arResult["PROPERTIES"]["ASSOCIATED"]["LINK_IBLOCK_ID"]))), array("IBLOCK_ID" => $arResult["PROPERTIES"]["ASSOCIATED"]["LINK_IBLOCK_ID"], "ACTIVE"=>"Y", "ACTIVE_DATE" => "Y", "ID" => $arResult["PROPERTIES"]["ASSOCIATED"]["VALUE"]), false, false, $arSelect);
}
/*expandables*/
if( !empty($arResult["PROPERTIES"]["EXPANDABLES"]["VALUE"]) ){
	$arSelect = array("ID", "IBLOCK_ID", "IBLOCK_SECTION_ID", "NAME", "PREVIEW_PICTURE", "PREVIEW_TEXT", "DETAIL_PAGE_URL");
	$arResult["EXPANDABLES"]=CNextCache::CIBLockElement_GetList(array('CACHE' => array("TAG" => CNextCache::GetIBlockCacheTag($arResult["PROPERTIES"]["EXPANDABLES"]["LINK_IBLOCK_ID"]))), array("IBLOCK_ID" => $arResult["PROPERTIES"]["EXPANDABLES"]["LINK_IBLOCK_ID"], "ACTIVE"=>"Y", "ACTIVE_DATE" => "Y", "ID" => $arResult["PROPERTIES"]["EXPANDABLES"]["VALUE"]), false, false, $arSelect);

	/* Порядок ленты «С этим товаром покупают» — по разделам, как в меню каталога
	   (меню строится деревом разделов, то есть по LEFT_MARGIN). Внутри раздела —
	   как расставили в админке. Ленте уходит списком ID (ND_ORDER_IDS). */
	$ndExpPos = array_flip(array_map('intval', array_values((array)$arResult["PROPERTIES"]["EXPANDABLES"]["VALUE"])));
	// основной раздел товара; CNextCache в IBLOCK_SECTION_ID отдаёт все разделы разом, поэтому свой запрос
	$ndExpSect = array();
	$ndRs = CIBlockElement::GetList(array(), array("IBLOCK_ID" => $arResult["PROPERTIES"]["EXPANDABLES"]["LINK_IBLOCK_ID"], "ACTIVE" => "Y", "ID" => array_keys($ndExpPos)), false, false, array("ID", "IBLOCK_SECTION_ID"));
	while ($ndExp = $ndRs->Fetch()) {
		$ndExpSect[(int)$ndExp["ID"]] = (int)$ndExp["IBLOCK_SECTION_ID"];
	}
	$ndSectMargin = array();
	$ndSectIds = array_values(array_unique(array_filter($ndExpSect)));
	if ($ndSectIds) {
		$ndRs = CIBlockSection::GetList(array(), array("IBLOCK_ID" => $arResult["PROPERTIES"]["EXPANDABLES"]["LINK_IBLOCK_ID"], "ID" => $ndSectIds), false, array("ID", "LEFT_MARGIN"));
		while ($ndSect = $ndRs->Fetch()) {
			$ndSectMargin[(int)$ndSect["ID"]] = (int)$ndSect["LEFT_MARGIN"];
		}
	}
	$ndOrder = array_keys($ndExpSect);
	usort($ndOrder, function ($a, $b) use ($ndExpSect, $ndSectMargin, $ndExpPos) {
		$ma = $ndSectMargin[$ndExpSect[$a]] ?? PHP_INT_MAX;
		$mb = $ndSectMargin[$ndExpSect[$b]] ?? PHP_INT_MAX;
		return $ma <=> $mb ?: (($ndExpPos[$a] ?? PHP_INT_MAX) <=> ($ndExpPos[$b] ?? PHP_INT_MAX));
	});
	$arResult["ND_EXPANDABLES_ORDER"] = $ndOrder;
}

/*services*/
if( !empty($arResult["PROPERTIES"]["SERVICES"]["VALUE"]) ){
	$arSelect = array("ID", "IBLOCK_ID", "IBLOCK_SECTION_ID", "NAME", "PREVIEW_PICTURE", "PREVIEW_TEXT", "DETAIL_PAGE_URL");
	$arResult["SERVICES"]=CNextCache::CIBLockElement_GetList(array('CACHE' => array("TAG" => CNextCache::GetIBlockCacheTag($arResult["PROPERTIES"]["SERVICES"]["LINK_IBLOCK_ID"]))), array("IBLOCK_ID" => $arResult["PROPERTIES"]["SERVICES"]["LINK_IBLOCK_ID"], "ACTIVE"=>"Y", "ACTIVE_DATE" => "Y", "ID" => $arResult["PROPERTIES"]["SERVICES"]["VALUE"]), false, false, $arSelect);
}

/*LINK_PORTFOLIO*/
if( !empty($arResult["PROPERTIES"]["LINK_PORTFOLIO"]["VALUE"]) ){
	$arSelect = array("ID", "IBLOCK_ID", "IBLOCK_SECTION_ID", "NAME", "PREVIEW_PICTURE", "PREVIEW_TEXT", "DETAIL_PAGE_URL");
	$arResult["LINK_PORTFOLIO"]=CNextCache::CIBLockElement_GetList(array('CACHE' => array("TAG" => CNextCache::GetIBlockCacheTag($arResult["PROPERTIES"]["LINK_PORTFOLIO"]["LINK_IBLOCK_ID"]))), array("IBLOCK_ID" => $arResult["PROPERTIES"]["LINK_PORTFOLIO"]["LINK_IBLOCK_ID"], "ACTIVE"=>"Y", "ACTIVE_DATE" => "Y", "ID" => $arResult["PROPERTIES"]["LINK_PORTFOLIO"]["VALUE"]), false, false, $arSelect);
}






/*brand item*/
$arBrand = array();
if(strlen($arResult["DISPLAY_PROPERTIES"]["BRAND"]["VALUE"]) && $arResult["PROPERTIES"]["BRAND"]["LINK_IBLOCK_ID"]){
	// BRAND_ENGLISH_NAME — название бренда латиницей для микроразметки (как в справочнике Яндекса: «B-fire»), см. template.php
	$arBrand = CNextCache::CIBLockElement_GetList(array('CACHE' => array("MULTI" =>"N", "TAG" => CNextCache::GetIBlockCacheTag($arResult["PROPERTIES"]["BRAND"]["LINK_IBLOCK_ID"]))), array("IBLOCK_ID" => $arResult["PROPERTIES"]["BRAND"]["LINK_IBLOCK_ID"], "ACTIVE"=>"Y", "ID" => $arResult["DISPLAY_PROPERTIES"]["BRAND"]["VALUE"]), false, false, array("ID", "NAME", "DETAIL_PAGE_URL", "PREVIEW_PICTURE", "PREVIEW_TEXT", "PROPERTY_BRAND_ENGLISH_NAME"));
	if($arBrand){
		if($arParams["SHOW_BRAND_PICTURE"] == "Y" && ($arBrand["PREVIEW_PICTURE"] || $arBrand["DETAIL_PICTURE"])){
			$picture = ($arBrand["PREVIEW_PICTURE"] ? $arBrand["PREVIEW_PICTURE"] : $arBrand["DETAIL_PICTURE"]);
			$arBrand["IMAGE"] = CFile::ResizeImageGet($picture, array("width" => 120, "height" => 40), BX_RESIZE_IMAGE_PROPORTIONAL_ALT, true);
			$arBrand["IMAGE"]["ALT"] = $arBrand["IMAGE"]["TITLE"] = $arBrand["NAME"];
			if($arBrand["DETAIL_PICTURE"])
			{
				$arBrand["IMAGE"]["INFO"] = CFile::GetFileArray($arBrand["DETAIL_PICTURE"]);

				$ipropValues = new \Bitrix\Iblock\InheritedProperty\ElementValues($arBrand["IBLOCK_ID"], $arBrand["ID"]);
				$arBrand["IMAGE"]["IPROPERTY_VALUES"] = $ipropValues->getValues();
				if($arBrand["IMAGE"]["IPROPERTY_VALUES"]["ELEMENT_DETAIL_PICTURE_FILE_TITLE"])
					$arBrand["IMAGE"]["TITLE"] = $arBrand["IMAGE"]["IPROPERTY_VALUES"]["ELEMENT_DETAIL_PICTURE_FILE_TITLE"];
				if($arBrand["IMAGE"]["IPROPERTY_VALUES"]["ELEMENT_DETAIL_PICTURE_FILE_ALT"])
					$arBrand["IMAGE"]["ALT"] = $arBrand["IMAGE"]["IPROPERTY_VALUES"]["ELEMENT_DETAIL_PICTURE_FILE_ALT"];

				if($arBrand["IMAGE"]["INFO"]["DESCRIPTION"])
					$arBrand["IMAGE"]["ALT"] = $arBrand["IMAGE"]["TITLE"] = $arBrand["IMAGE"]["INFO"]["DESCRIPTION"];
			}
		}
	}
}

$arResult["BRAND_ITEM"]=$arBrand;

/*stores product*/
$arStores=CNextCache::CCatalogStore_GetList(array(), array("ACTIVE" => "Y"), false, false, array());
$arResult["STORES_COUNT"] = count($arStores);

/*video block*/
if(!empty($arResult['DISPLAY_PROPERTIES']))
{
	$arVideo = array();
	if(strlen($arResult["DISPLAY_PROPERTIES"]["VIDEO"]["VALUE"])){
		$arVideo[] = $arResult["DISPLAY_PROPERTIES"]["VIDEO"]["~VALUE"];
	}
	if(isset($arResult["DISPLAY_PROPERTIES"]["VIDEO_YOUTUBE"]["VALUE"])){
		if(is_array($arResult["DISPLAY_PROPERTIES"]["VIDEO_YOUTUBE"]["VALUE"])){
			$arVideo = $arVideo + $arResult["DISPLAY_PROPERTIES"]["VIDEO_YOUTUBE"]["~VALUE"];
		}
		elseif(strlen($arResult["DISPLAY_PROPERTIES"]["VIDEO_YOUTUBE"]["VALUE"])){
			$arVideo[] = $arResult["DISPLAY_PROPERTIES"]["VIDEO_YOUTUBE"]["~VALUE"];
		}
	}
	if(strlen($arResult["SECTION_FULL"]["UF_VIDEO"])){
		$arVideo[] = $arResult["SECTION_FULL"]["~UF_VIDEO"];
	}
	if(strlen($arResult["SECTION_FULL"]["UF_VIDEO_YOUTUBE"])){
		$arVideo[] = $arResult["SECTION_FULL"]["~UF_VIDEO_YOUTUBE"];
	}

	//add video from file
	$arVideoPropCode = (array)$arParams["ADDITIONAL_VIDEO_PROPERTY_CODE"] ?? [];
	foreach ($arVideoPropCode as $videoPropCode) {
		if($videoPropCode == '-') continue;
		
		if($arResult["PROPERTIES"][$videoPropCode]){
			$arPropVideo = $arResult["PROPERTIES"][$videoPropCode];
			if (is_array($arPropVideo['PROPERTY_VALUE_ID']) && count($arPropVideo['PROPERTY_VALUE_ID'])) {
				foreach ($arPropVideo['VALUE'] as $val) {
					if ($val['path']) {
						$arVideo[] = $val;
					}
				}
			} elseif (!empty($arPropVideo['VALUE']['path'])) {
				$arVideo[] = $arPropVideo['VALUE'];
			}
			if(isset($arResult["DISPLAY_PROPERTIES"][$videoPropCode])){
				unset($arResult["DISPLAY_PROPERTIES"]);
			}
		}
	}

	$arResult["VIDEO"] = $arVideo;
}

$arGroupsProp = array();
if($arResult["DISPLAY_PROPERTIES"])
{
	foreach($arResult["DISPLAY_PROPERTIES"] as $propCode => $arProp)
	{
		if(!in_array($arProp["CODE"], array("SERVICES", "BRAND", "HIT", "RECOMMEND", "NEW", "STOCK", "VIDEO", "VIDEO_YOUTUBE", "CML2_ARTICLE")))
			$arGroupsProp[$propCode] = $arProp;
	}
}
$arResult["GROUPS_PROPS"] = $arGroupsProp;

/*get section table sizes*/
$tmpTableSizes = $tableSizes = '';
if($arResult["SECTION"])
{
	$arSection = CNextCache::CIBlockSection_GetList(array('CACHE' => array("MULTI" =>"N", "TAG" => CNextCache::GetIBlockCacheTag($arParams["IBLOCK_ID"]))), array('GLOBAL_ACTIVE' => 'Y', "ID" => $arResult["SECTION"]["ID"], "IBLOCK_ID" => $arParams["IBLOCK_ID"]), false, array("ID", "IBLOCK_ID", "LEFT_MARGIN", "RIGHT_MARGIN", "NAME", "UF_TABLE_SIZES", "UF_COMMENT_PRICE"));
	if($arSection['UF_TABLE_SIZES'])
		$tmpTableSizes = $arSection['UF_TABLE_SIZES'];
	if(!$tmpTableSizes)
	{
		if($arResult["SECTION"]["DEPTH_LEVEL"] > 1)
		{
			$sectionRoot = CNextCache::CIBlockSection_GetList(array('CACHE' => array("MULTI" =>"N", "TAG" => CNextCache::GetIBlockCacheTag($arParams["IBLOCK_ID"]))), array('GLOBAL_ACTIVE' => 'Y', "<=LEFT_BORDER" => $arSection["LEFT_MARGIN"], ">=RIGHT_BORDER" => $arSection["RIGHT_MARGIN"], "DEPTH_LEVEL" => 1, "IBLOCK_ID" => $arParams["IBLOCK_ID"]), false, array("ID", "IBLOCK_ID", "NAME", "UF_TABLE_SIZES"));
			if($sectionRoot['UF_TABLE_SIZES'])
				$tmpTableSizes = $sectionRoot['UF_TABLE_SIZES'];
		}
	}
	if($tmpTableSizes)
	{
		$rsTypes = CUserFieldEnum::GetList(array(), array("ID" => $tmpTableSizes));
		if($arType = $rsTypes->GetNext())
			$tableSizes = $arType['XML_ID'];
		if($tableSizes)
		{
			$arResult["SIZE_PATH"] = SITE_DIR."/include/table_sizes/detail_".strtolower($tableSizes).".php";
			$arResult["SIZE_PATH"] = str_replace("//", "/", $arResult["SIZE_PATH"]);
		}
	}
	$arResult['UF_COMMENT_PRICE'] = $arSection['UF_COMMENT_PRICE'] ?? null;
}

/*get tizers section*/
if(is_array($arParams["SECTION_TIZER"]) && $arParams["SECTION_TIZER"]){
	$arTizersData = array();
	$tizerCacheID = array('IBLOCK_ID' => $arParams['IBLOCK_ID'], 'IDS'=>$arParams["SECTION_TIZER"]);
	$obCache = new CPHPCache();
	if ($obCache->InitCache(3600000, serialize($tizerCacheID), "/hlblock/tizers")){
		$arTizersData = $obCache->GetVars();
	}elseif ($obCache->StartDataCache()){
		$arItems=array();
		$rsData = \Bitrix\Highloadblock\HighloadBlockTable::getList(array('filter'=>array('=TABLE_NAME'=>'next_tizers_reference')));
		if ($arData = $rsData->fetch()){
		    $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($arData);
			$entityDataClass = $entity->getDataClass();
			$fieldsList = $entityDataClass::getMap();
			if (count($fieldsList) === 1 && isset($fieldsList['ID']))
				$fieldsList = $entityDataClass::getEntity()->getFields();

			$directoryOrder = array();
			if (isset($fieldsList['UF_SORT']))
				$directoryOrder['UF_SORT'] = 'ASC';
			$directoryOrder['ID'] = 'ASC';

			$arFilter = array(
				'order' => $directoryOrder,
				'limit' => 4,
				'filter' => array(
					'=ID' => $arParams["SECTION_TIZER"]
				)
			);

			$rsPropEnums = $entityDataClass::getList($arFilter);
			while ($arEnum = $rsPropEnums->fetch()){
				if($arEnum["UF_FILE"]){
					$arEnum['PREVIEW_PICTURE'] = CFile::ResizeImageGet(
						$arEnum['UF_FILE'],
						array("width" => 50, "height" => 50),
						BX_RESIZE_IMAGE_PROPORTIONAL_ALT,
						true
					);

				}
				$arItems[]=$arEnum;
			}
		}
		$arTizersData=$arItems;
		$obCache->EndDataCache($arTizersData);
	}
	$arResult["TIZERS_ITEMS"]=$arTizersData;
}





$measureUnits = [];
$res_measure = CCatalogMeasure::getList(array(), array());
while ($measure = $res_measure->Fetch()) {
    $measureUnits[$measure['ID']] = $measure;
};
$arResult['MEASURE_ALL'] = $measureUnits;



foreach ($arResult['JS_OFFERS'] as $k => $item):
$ids[] = $item['ID'];
endforeach;

$arSelect = Array("ID", "NAME", "DATE_ACTIVE_FROM", "QUANTITY");
$arFilter = Array("IBLOCK_ID" => 20, "ACTIVE" => "Y", "=ID" => $ids);
$res = CIBlockElement::GetList(Array(), $arFilter, false, Array(), $arSelect);
while ($ob = $res->GetNextElement()) {
$arFields = $ob->GetFields();
$ar_predl[$arFields['ID']] = $arFields;
}

foreach ($arResult['JS_OFFERS'] as $k => $item):
$arResult['JS_OFFERS'][$k]['QUANTITY'] = $ar_predl[$item['ID']]['QUANTITY'];
endforeach;




/*canonical*/
$arElement = CIblockElement::GetById($arResult["ID"])->GetNext();
$arResult['DETAIL_PAGE_URL'] = $arElement['DETAIL_PAGE_URL'];
$cp = $this->__component;
if (is_object($cp))
$cp->SetResultCacheKeys(array('DETAIL_PAGE_URL'));
/*canonical*/
/* Товар без торговых предложений: перебора предложений выше не было, и
   «Видео в попапе» не включало кнопку ▶ (перголы, 16.10.2026). Адрес — в
   ND_VIDEO, шаблон кладёт его в data-nd-video кнопки (newdesign-element.js,
   syncVideo). */
$arResult['ND_VIDEO'] = '';
if (empty($arResult['OFFERS']) && trim((string)($arResult['PROPERTIES']['POPUP_VIDEO']['VALUE'] ?? '')) !== '') {
	$hasVideo = true;
	$arResult['ND_VIDEO'] = trim((string)$arResult['PROPERTIES']['POPUP_VIDEO']['VALUE']);
}
$arResult['HAS_VIDEO'] = false;
if($hasVideo){
    $arResult['HAS_VIDEO'] = true;
}

/* Разметка VideoObject роликов товара (сеошники, 28.10.2026): те же записи
   инфоблока «Видео», что и на /video/, — товар привязан к ролику свойством
   PRODUCTS. Шаблон печатает JSON-LD; хост превью — меткой #ND_HOST#.
   Тег инфоблока роликов — чтобы новый или выключенный ролик сбрасывал кеш карточки. */
$arResult['ND_VIDEO_LD'] = [];
if (class_exists('LatitudoVideoSync') && ($ndVideosIb = LatitudoVideoSync::iblockId())) {
	CIBlock::registerWithTagCache($ndVideosIb);
	$ndVideos = [];
	$ndRes = CIBlockElement::GetList(['SORT' => 'ASC', 'ID' => 'DESC'],
		['IBLOCK_ID' => $ndVideosIb, 'ACTIVE' => 'Y', 'ACTIVE_DATE' => 'Y', 'PROPERTY_PRODUCTS' => (int)$arResult['ID'], 'CHECK_PERMISSIONS' => 'N'],
		false, ['nTopCount' => 10], ['ID', 'NAME', 'PREVIEW_TEXT', 'PREVIEW_PICTURE', 'DATE_CREATE']);
	while ($ndV = $ndRes->Fetch()) {
		$ndVideos[(int)$ndV['ID']] = $ndV;
	}
	if ($ndVideos) {
		$ndProps = [];
		CIBlockElement::GetPropertyValuesArray($ndProps, $ndVideosIb, ['ID' => array_keys($ndVideos)], ['CODE' => ['URL', 'DURATION', 'UPLOAD_DATE']]);
		foreach ($ndVideos as $ndId => $ndV) {
			$ndParsed = LatitudoVideoUrl::parse((string)($ndProps[$ndId]['URL']['VALUE'] ?? ''));
			// превью того же размера, что на /video/ (latitudo:video.rail), — файл в resize_cache общий
			$ndPic = (int)$ndV['PREVIEW_PICTURE'] > 0
				? CFile::ResizeImageGet($ndV['PREVIEW_PICTURE'], ['width' => 640, 'height' => 360], BX_RESIZE_IMAGE_EXACT, true, false, false, 75)
				: null;
			if (!$ndParsed || empty($ndPic['src'])) {
				continue; // без превью VideoObject невалиден
			}
			$ndSec = LatitudoVideoRepository::durationSeconds((string)($ndProps[$ndId]['DURATION']['VALUE'] ?? ''));
			$ndDate = trim((string)($ndProps[$ndId]['UPLOAD_DATE']['VALUE'] ?? ''));
			$ndDesc = trim(strip_tags((string)$ndV['PREVIEW_TEXT']));
			$arResult['ND_VIDEO_LD'][] = array_filter([
				'@context' => 'https://schema.org',
				'@type' => 'VideoObject',
				'name' => $ndV['NAME'],
				'description' => $ndDesc !== '' ? $ndDesc : $arResult['NAME'],
				'thumbnailUrl' => 'https://#ND_HOST#' . $ndPic['src'],
				'uploadDate' => $ndDate !== '' ? $ndDate : date('c', MakeTimeStamp($ndV['DATE_CREATE'])),
				'duration' => $ndSec ? 'PT' . intdiv($ndSec, 60) . 'M' . ($ndSec % 60) . 'S' : '',
				'embedUrl' => $ndParsed['EMBED'],
			]);
		}
	}
}

/* Линейка высот — блок «Диапазон высоты, мм» у опор (ТЗ сеошников, п. 3.4,
   13.10.2026). Каждая высота — отдельный товар со своим адресом; связывает их
   свойство «Линейка» (LINE), подпись кнопки — «Диапазон высоты, мм»
   (HEIGHT_RANGE), порядок — по первому числу диапазона. Заполняет
   контент-менеджер; скрипт первичного заполнения — local/tools/nd_line_fill.php.
   Все кнопки одинаковые, как чипы длины доски: цену и наличие на них не
   показываем (решение Ирины 13.10.2026).

   Результат лежит в кеше компонента, а кеш тегированный (iblock_id_19): любое
   сохранение товара каталога в админке его сбрасывает, поэтому выключенная
   высота пропадает со всех карточек линейки. */
$arResult['ND_LINE'] = [];
$ndLineEnum = (int) ($arResult['PROPERTIES']['LINE']['VALUE_ENUM_ID'] ?? 0);
// Подпись блока: у опор — диапазон высоты, у муфт Level кнопки — размер («103х90»)
$arResult['ND_LINE_TITLE'] = (($arResult['PROPERTIES']['LINE']['VALUE_XML_ID'] ?? '') === 'LEVEL_MUFTA')
	? 'Размер' : 'Диапазон высоты';
if ($ndLineEnum > 0) {
	$ndLineItems = [];
	$ndRes = CIBlockElement::GetList([], [
		'IBLOCK_ID' => $arResult['IBLOCK_ID'],
		'ACTIVE' => 'Y',
		'ACTIVE_DATE' => 'Y',
		'PROPERTY_LINE' => $ndLineEnum,
	], false, false, ['ID', 'IBLOCK_ID', 'DETAIL_PAGE_URL', 'PROPERTY_HEIGHT_RANGE']);
	while ($ndEl = $ndRes->GetNext()) {
		$ndRange = trim((string) $ndEl['PROPERTY_HEIGHT_RANGE_VALUE']);
		if ($ndRange === '' || isset($ndLineItems[$ndEl['ID']])) {
			continue;
		}
		$ndLineItems[$ndEl['ID']] = [
			'ID' => (int) $ndEl['ID'],
			'RANGE' => $ndRange,
			'MIN' => (int) $ndRange, // «35-50» → 35, «103х90» → 103
			'URL' => $ndEl['DETAIL_PAGE_URL'],
		];
	}
	// Блок нужен, только если в линейке есть кто-то кроме самого товара
	if (count($ndLineItems) > 1 && isset($ndLineItems[$arResult['ID']])) {
		uasort($ndLineItems, static function ($a, $b) {
			return [$a['MIN'], $a['RANGE']] <=> [$b['MIN'], $b['RANGE']];
		});
		$arResult['ND_LINE'] = array_values($ndLineItems);
	}
}


?>
