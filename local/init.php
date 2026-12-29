<?php
/**
 * Общие серверные правки нового дизайна.
 *
 * Файл лежит в /local, поэтому он в Git и приезжает на обе машины. Основной
 * init.php сайта (bitrix/php_interface/init.php) этим не заменяется: ядро
 * подключает оба и по разным путям — getLocalPath("init.php") и
 * getLocalPath("php_interface/init.php", BX_PERSONAL_ROOT), см.
 * bitrix/modules/main/include.php.
 *
 * Заводить вместо этого /local/php_interface/init.php НЕЛЬЗЯ: getLocalPath
 * нашёл бы его первым, и bitrix/php_interface/init.php перестал бы
 * подключаться совсем.
 */

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

require_once __DIR__.'/php_interface/include/order-crm/OrderCrm.php';

// REST-отправка формы TOORDER включается отдельно после миграции настроек.
require_once __DIR__.'/php_interface/include/latitudo_form_crm.php';

/**
 * Не даём модулю капчи ломать JSON-ответы.
 *
 * ceteralabs.smartcaptcha на OnEndBufferContent дописывает в ответ свои <style>
 * и <script> — двумя разными способами (lib/eventhandlers/main.php):
 *
 *   1. Запрос ajax'ный (есть bxajaxid или заголовок X-Requested-With) — блок
 *      идёт В НАЧАЛО ответа: $content = self::ajaxInlineInit(...).$content;
 *   2. Иначе — тег captcha.js дописывается перед </head>, а если </head> в
 *      ответе нет, то В КОНЕЦ: $content .= $script.$style;
 *
 * В html оба безобидны, в JSON — нет: ответ перестаёт разбираться.
 *
 * Сначала здесь закрыли только второй способ. Из-за него в корзине не
 * пересчитывались количество и сумма: компонент sale.basket.basket получал
 * ответ, JSON.parse падал на «Unexpected non-whitespace character after JSON»,
 * и до перерисовки итогов дело не доходило. Тем же ломалась цепочка после
 * «В корзину»: jQuery не мог разобрать ответ /ajax/item.php, и счётчик корзины
 * не обновлялся (Ирина, 19 августа 2026).
 *
 * Первый способ остался незакрытым, и это не теория — на боевом latitudo.ru
 * он воспроизводится одним запросом:
 *
 *   curl -d 'PRODUCT_ID=1' https://latitudo.ru/ajax/goals.php
 *   → {"ID":"1",…}                                                 320 байт
 *
 *   он же с -H 'X-Requested-With: XMLHttpRequest'
 *   → <style>.smart-captcha{…</script>{"ID":"1",…}                1018 байт
 *
 * jQuery шлёт X-Requested-With в любом $.ajax, так что под ударом любой наш
 * JSON-эндпоинт. На vrn.easydecking.ru по этой самой причине не работало
 * «В корзину» из списка товаров: разбор падал на нулевом символе, success не
 * вызывался, кнопка крутилась вечно. Здесь чиним до того, как выстрелит.
 *
 * Чиним снаружи, не трогая модуль: свой обработчик с большим весом сортировки
 * идёт после его собственного (модуль регистрируется весом по умолчанию) и
 * срезает дописанное с обоих концов. Режем только если после обрезки остаётся
 * разбираемый JSON — не разобралось, оставляем байт в байт.
 *
 * Из html-ответов не режем ничего: в ajax-формах (попапы приезжают разметкой,
 * а не JSON) этот же блок и рисует виджет капчи.
 *
 * Правка общая с easydecking (local/init.php, easydeckingKeepJsonResponsesValid).
 * Держать одинаковыми.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndKeepJsonResponsesValid', 9999);

function ndKeepJsonResponsesValid(&$content)
{
    if (defined('ADMIN_SECTION') || !is_string($content) || $content === '') {
        return;
    }

    $head    = '<style>.smart-captcha{';
    $headEnd = '})();</script>';
    $tail    = '<script src="https://smartcaptcha.yandexcloud.net/captcha.js"';

    /* Дешёвый отсев: смотрим только начало ответа, чтобы не копировать и не
       перебирать целиком каждую html-страницу. Тег captcha.js есть и в обычной
       странице (модуль вставляет его перед </head>), так что искать по нему
       нельзя — гейт только по началу. */
    $probe = ltrim(substr($content, 0, 64));

    if ($probe === '') {
        return;
    }

    $injectedHead = (strncmp($probe, $head, strlen($head)) === 0);

    if (!$injectedHead && $probe[0] !== '{' && $probe[0] !== '[') {
        return;
    }

    $body = $content;

    if ($injectedHead) {
        $end = strpos($body, $headEnd);

        if ($end === false) {
            return;
        }

        $body = substr($body, $end + strlen($headEnd));
    }

    /* Именно strrpos: дописанное всегда в самом конце, а такая же строка может
       встретиться и внутри JSON. */
    $tailPos = strrpos($body, $tail);

    if ($tailPos !== false) {
        $body = substr($body, 0, $tailPos);
    }

    $body = trim($body);

    if ($body === '' || $body === $content || ($body[0] !== '{' && $body[0] !== '[')) {
        return;
    }

    json_decode($body);

    if (json_last_error() !== JSON_ERROR_NONE) {
        return;
    }

    $content = $body;
}

/**
 * Приоритет своих марок в поиске: у каждого товара каталога держим числовой
 * вес марки (EasyDecking — 1, LATITUDO — 2, остальные — 3). По нему сортирует
 * выдачу bitrix:catalog.section: марка у товара — привязка к справочнику, и
 * сортировать по ней база умеет только по ID бренда, а нужный порядок из
 * номеров не выходит (Ирина, 2 сентября 2026).
 *
 * Пересчитываем при каждом сохранении товара — тогда смена марки в админке и
 * обмен с 1С не рассинхронизируют вес. Разовая заливка по каталогу —
 * tools/nd_brand_weight_fill.php.
 *
 * Логика в local/php_interface/include/latitudo_brand_weight.php.
 */
AddEventHandler('iblock', 'OnAfterIBlockElementAdd', 'ndSyncBrandWeight');
AddEventHandler('iblock', 'OnAfterIBlockElementUpdate', 'ndSyncBrandWeight');

function ndSyncBrandWeight(&$arFields)
{
    /* Инфоблок сверяем числом, а не константой класса: файл подключаем уже
       после проверки, чтобы на сохранении любого другого инфоблока (а их на
       сайте десяток) не тянуть его впустую. */
    if ((int)$arFields['IBLOCK_ID'] !== 19) {
        return;
    }

    require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_brand_weight.php';
    LatitudoBrandWeight::onAfterSave($arFields);
}

/**
 * Услуги у работ портфолио (ИБ 18): у новой работы — услуги её разделов и
 * «Расчет по вашим размерам», у существующей — только если услуг нет совсем
 * (Ирина, 18 сентября 2026).
 *
 * Логика и таблица «раздел → услуги» в local/php_interface/include/latitudo_portfolio_services.php.
 */
AddEventHandler('iblock', 'OnAfterIBlockElementAdd', 'ndPortfolioServicesOnAdd');
AddEventHandler('iblock', 'OnAfterIBlockElementUpdate', 'ndPortfolioServicesOnUpdate');

function ndPortfolioServicesOnAdd(&$arFields)
{
    ndPortfolioServices($arFields, true);
}

function ndPortfolioServicesOnUpdate(&$arFields)
{
    ndPortfolioServices($arFields, false);
}

function ndPortfolioServices(array $arFields, $isNew)
{
    if ((int)$arFields['IBLOCK_ID'] !== 18) {
        return;
    }

    require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_portfolio_services.php';
    LatitudoPortfolioServices::onAfterSave($arFields, $isNew);

    if (!isset($arFields['RESULT']) || $arFields['RESULT']) {
        LatitudoPortfolioServices::syncGoods($arFields['ID']);
    }
}

/**
 * Фильтр по одному бренду → раздел этого бренда, 301 (Ирина, 18 сентября 2026):
 * /catalog/terrasnaya-doska-iz-dpk/filter/brand-is-nextwood/ дублирует раздел
 * «Террасная доска Nextwood» и отнимает у него запросы.
 *
 * Здесь только дешёвая проверка адреса — в базу (и то через суточный кеш) идём
 * лишь для /catalog/…/filter/brand-is-…/. Логика в
 * local/php_interface/include/latitudo_filter_redirect.php.
 */
AddEventHandler('main', 'OnBeforeProlog', 'ndFilterBrandToSection', 50);

function ndFilterBrandToSection()
{
    if (defined('ADMIN_SECTION') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
        || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
        return;
    }

    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (strpos($path, '/catalog/') !== 0) {
        return;
    }

    require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_filter_redirect.php';

    /* Сюда попадают уже только старые/внешние ссылки: кнопка фильтра сама ведёт
       на раздел (шаблон catalog.smart.filter main_newdesign). Посадочные
       SEO-подборок на таком же фильтре разбираются там же, по REAL_URL. */
    $target = LatitudoFilterRedirect::sectionForFilterUrl($path);
    if ($target === '' || $target === $path) {
        return;
    }

    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    LocalRedirect($target . ($query !== '' ? '?' . $query : ''), true, '301 Moved permanently');
}

/**
 * Проекты в карточке товара (LINK_PORTFOLIO) — зеркало товаров работы (LINK_GOODS):
 * при сохранении работы оно обновляется выше, при удалении работа снимается
 * со всех товаров (Ирина, 18 сентября 2026).
 */
AddEventHandler('iblock', 'OnAfterIBlockElementDelete', 'ndPortfolioGoodsOnDelete');

function ndPortfolioGoodsOnDelete($arFields)
{
    if ((int)$arFields['IBLOCK_ID'] !== 18) {
        return;
    }

    require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_portfolio_services.php';
    LatitudoPortfolioServices::syncGoods($arFields['ID'], true);
}

/**
 * Сквозной баннер: сервис и защита от второй записи.
 *
 * На сайте всегда ровно один текущий баннер — новый запускается заменой данных
 * в существующей записи, а не созданием второй. Штатного способа запретить
 * «Добавить элемент» в админке нет, поэтому ставим обработчик: он рубит
 * добавление второго элемента в инфоблок баннера с внятным текстом ошибки.
 *
 * Сам класс подключаем лениво, уже после сверки инфоблока: на сохранении любого
 * другого инфоблока (а их на сайте десяток) тянуть его незачем.
 *
 * Логика в local/php_interface/include/latitudo_banner.php.
 */
/* Класс подключаем сразу, а не лениво в обработчике: его зовут шаблоны —
   блок главной и список товаров, — а там require делать неоткуда. Файл
   маленький и без побочных эффектов, на каждый хит это ничего не стоит. */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_banner.php';

/**
 * Микроразметка страниц марок, портфолио и «Материалов».
 *
 * Класс зовут шаблоны компонентов — там require делать неоткуда, поэтому
 * подключаем сразу. Файл без побочных эффектов: одни статические методы.
 *
 * Логика в local/php_interface/include/latitudo_schema.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_schema.php';

/**
 * SEO раздела «Террасная доска»: ссылка «Вся террасная доска ДПК» с карточек
 * товаров и из материалов проектов, цена «от … ₽/м²» в title раздела через
 * метку #ND_PRICE_M2_FROM_<ID>#. Функции зовут шаблоны — подключаем сразу.
 *
 * Логика в local/php_interface/include/latitudo_seo_links.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_seo_links.php';
AddEventHandler('main', 'OnEndBufferContent', 'ndPriceFromTokens', 10040);

/**
 * Кеш каталога (включён 28 сентября 2026): что остаётся живым поверх него —
 * хост поддомена и акции карточки метками, склад города в ключе кеша, сброс
 * кеша по остаткам из 1С (не чаще раза в 10 минут), без двойного подключения
 * стилей и скриптов нового дизайна. Функции зовут шаблоны — подключаем сразу.
 *
 * Логика в local/php_interface/include/latitudo_catalog_cache.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_catalog_cache.php';
AddEventHandler('main', 'OnPageStart', 'ndStockCacheFlush');
AddEventHandler('main', 'OnEndBufferContent', 'ndCatalogCacheTokens', 10030);
// склады в плитках списков — из базы, мимо кеша (10.11.2026)
AddEventHandler('main', 'OnEndBufferContent', 'ndLiveListStores', 10040);
AddEventHandler('main', 'OnEndBufferContent', 'ndDedupNewdesignAssets', 10070);

/**
 * Сравнение товаров (15.10.2026): пока скрытый тест — только группа
 * «Тестирование сравнения». В кешируемых шаблонах карточки и плитки стоит
 * метка-комментарий, кнопку на её место ставит ndCompareTokens — только группе.
 *
 * Логика в local/php_interface/include/latitudo_compare.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_compare.php';
AddEventHandler('main', 'OnEndBufferContent', 'ndCompareTokens', 10035);

/**
 * Видео о продукции (28.10.2026): инфоблок «Видео» (videos) — ролик без дублей.
 * Ссылку по-прежнему вводят в товар («Видео в попапе») или предложение («Товарное
 * видео»); при сохранении ролик заводится и товар к нему привязывается.
 * Выборку зовёт компонент latitudo:video.rail — подключаем сразу.
 *
 * Логика в local/php_interface/include/latitudo_videos.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_videos.php';
AddEventHandler('iblock', 'OnAfterIBlockElementAdd', ['LatitudoVideoSync', 'onElementSave']);
AddEventHandler('iblock', 'OnAfterIBlockElementUpdate', ['LatitudoVideoSync', 'onElementSave']);
AddEventHandler('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', ['LatitudoVideoSync', 'onSetPropertyValuesEx']);
AddEventHandler('iblock', 'OnAfterIBlockElementDelete', ['LatitudoVideoSync', 'onElementDelete']);

/**
 * «Цена по запросу» (16.11.2026): у товара без цены (4SIS «под заказ») над
 * кнопкой «Узнать цену» вместо «Заказать». Новый дизайн, все шаблоны сразу.
 *
 * Логика в local/php_interface/include/latitudo_price_request.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_price_request.php';
AddEventHandler('aspro.next', 'OnAsproGetBuyBlockElement', 'ndPriceRequestBuyBlock');

/**
 * Расчёт доставки из корзины (фрейм LATITUDO, галочка «С доставкой») —
 * в комментарий нового заказа, если состав с расчёта не менялся. Сумма
 * заказа не меняется: цена из браузера, для менеджера — «предварительно».
 * Файл подключаем только на сохранении заказа.
 *
 * Логика в local/php_interface/include/latitudo_delivery_quote.php.
 */
\Bitrix\Main\EventManager::getInstance()->addEventHandler('sale', 'OnSaleOrderBeforeSaved', function (\Bitrix\Main\Event $event) {
    require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_delivery_quote.php';
    ndDeliveryQuoteToOrder($event);
});

/**
 * Калькулятор террасы: «Рассчитать с менеджером» открывает общую форму, а PDF
 * расчёта уходит вложением в письмо и агентом в ленту лида Битрикс24.
 * Подключаем всегда: агент Latitudo_TerraceCalcAttach запускается на любом хите.
 *
 * Логика в local/php_interface/include/latitudo_terrace_calc_crm.php.
 */
require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_terrace_calc_crm.php';

/**
 * «Полный товарный фид <город>» в модуле «Маркет для продавцов»: наполнение
 * карточки — доп. фото, видео, характеристики, описание, бренд латиницей.
 *
 * Событие модуля yandex.market: узел <offer> уже собран, дописываем в него
 * (сам модуль выводит только теги из настроек прайс-листа). Касается только
 * прайс-листов «Полный товарный фид…» и «Фид бренд …» — дилерские и «для
 * вебмастера» не трогает. Выгрузку модуль гоняет агентами из cron, на
 * обычных хитах обработчик не срабатывает — файл подключаем лениво.
 *
 * Цену не трогаем: она идёт за штуку, как в каталоге. Обработчик
 * onExportOfferExtendData, который домножал её на множитель основной
 * единицы, снят 16 сентября 2026 — Яндекс Товары читают со страницы именно
 * цену за штуку и считали расхождением цену за м² в фиде.
 *
 * Логика в local/php_interface/include/latitudo_market_feed.php.
 */
\Bitrix\Main\EventManager::getInstance()->addEventHandler(
    'yandex.market',
    'onExportOfferWriteData',
    function (\Bitrix\Main\Event $event) {
        require_once $_SERVER['DOCUMENT_ROOT'].'/local/php_interface/include/latitudo_market_feed.php';
        LatitudoMarketFeed::onOfferWriteData($event);
    }
);

AddEventHandler('iblock', 'OnBeforeIBlockElementAdd', 'ndBannerSingleRecordGuard');

function ndBannerSingleRecordGuard(&$arFields)
{
    $iblockId = LatitudoBanner::iblockId();
    if (!$iblockId || (int)$arFields['IBLOCK_ID'] !== $iblockId) {
        return true;
    }

    $exists = CIBlockElement::GetList(
        [],
        ['IBLOCK_ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N'],
        false,
        ['nTopCount' => 1],
        ['ID']
    )->Fetch();

    if ($exists) {
        global $APPLICATION;
        $APPLICATION->throwException(
            'Сквозной баннер на сайте один. Новый баннер запускается заменой данных '
            . 'в существующей записи (элемент #'.$exists['ID'].'), а не созданием второй.'
        );

        return false;
    }

    return true;
}

/**
 * Ложные страницы пагинации отдают 404.
 *
 * Проблема: к ЛЮБОМУ адресу можно дописать ?PAGEN_1=17, ?PAGEN_5=17,
 * ?PAGEN_55555=5648586858 — и страница отвечает 200. Битрикс при неверном
 * номере молча показывает первую страницу (CDBResult::calculatePageNumber:
 * если PAGEN вне диапазона, NavPageNomer сбрасывается в 1), поэтому дубли
 * попадают в индекс. Яндекс.Вебмастер их и нашёл (Ирина, 3 сентября 2026).
 *
 * Проверять приходится ПОСЛЕ отрисовки: сколько на странице навигаций и
 * сколько у каждой страниц, до вывода не знает никто. Поэтому висим на
 * OnEndBufferContent — буфер ещё не отдан, заголовок поставить можно.
 *
 * Страница считается настоящей, если выполняется хотя бы одно:
 *   - запрошена первая страница (PAGEN_i=1) — это сам раздел;
 *   - в разметке есть пейджер, и его ТЕКУЩАЯ страница равна запрошенной
 *     (у нового дизайна это .nd-pager__page--current, у темы — .nav-current-page);
 *   - запрошенный номер не больше самого большого номера в ссылках пейджера
 *     (страховка на случай шаблона с незнакомой разметкой — лучше пропустить
 *     лишнее, чем отдать 404 на живой странице).
 * Плюс сама навигация должна существовать: номер после PAGEN_ не может быть
 * больше числа навигаций на странице ($GLOBALS['NavNum'] считает их сам
 * Битрикс в CDBResult::NavStart).
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndFakePagination404');

function ndFakePagination404(&$content)
{
    static $done = false;
    if ($done) {
        return;
    }

    // Только обычные GET-страницы: ajax-ответы и файлы не трогаем.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || defined('PUBLIC_AJAX_MODE')) {
        return;
    }
    if (!is_string($content) || stripos($content, '<html') === false) {
        return;
    }

    $pagen = [];
    foreach ($_GET as $key => $value) {
        if (preg_match('/^PAGEN_(.+)$/', $key, $m)) {
            $pagen[$m[1]] = is_array($value) ? '' : (string)$value;
        }
    }
    if (!$pagen) {
        return;
    }

    $navCount = (int)($GLOBALS['NavNum'] ?? 0);
    $fake = false;

    foreach ($pagen as $index => $value) {
        // Номер навигации и номер страницы — только целые положительные.
        if (!preg_match('/^\d+$/', (string)$index) || !preg_match('/^\d+$/', $value)) {
            $fake = true;
            break;
        }

        $index = (int)$index;
        $page = (int)$value;

        if ($index < 1 || $page < 1) {
            $fake = true;
            break;
        }
        // Такой навигации на странице нет вовсе.
        if ($index > $navCount) {
            $fake = true;
            break;
        }
        // Первая страница — это сам раздел, она есть всегда.
        if ($page === 1) {
            continue;
        }

        // Текущая страница по разметке пейджера.
        $current = 0;
        if (preg_match('/nd-pager__page--current[^>]*>\s*(\d+)/u', $content, $m)) {
            $current = (int)$m[1];
        } elseif (preg_match('/nav-current-page[^>]*>\s*(\d+)/u', $content, $m)) {
            $current = (int)$m[1];
        }
        if ($current === $page) {
            continue;
        }

        /* Страховка: номер в пределах ссылок пейджера считаем настоящим.
           Сам запрошенный номер из подсчёта выбрасываем — он попадает в
           разметку из текущего адреса (canonical, ссылки сортировки, «Показать
           ещё»), и без этого ?PAGEN_1=999 сам себя объявлял бы настоящим.
           Настоящая текущая страница ссылкой всё равно не печатается: пейджер
           помечает её как current, а этот случай проверен выше. */
        $maxLinked = 0;
        if (preg_match_all('/PAGEN_'.$index.'=(\d+)/', $content, $mm)) {
            $linked = array_diff(array_map('intval', $mm[1]), [$page]);
            $maxLinked = $linked ? max($linked) : 0;
        }
        if ($page > $maxLinked) {
            $fake = true;
            break;
        }
    }

    if (!$fake) {
        return;
    }

    $done = true;
    CHTTP::SetStatus('404 Not Found');

    /* Показываем человеку страницу «404 — страница не найдена», а не первую
       страницу списка.

       Разметку берём из page_blocks/error404_body.php — это тело корневого
       404.php, чтобы ложные адреса выглядели ровно как любая другая
       ненайденная страница. Собрать 404.php целиком отсюда нельзя: проверка
       срабатывает уже после отрисовки, а повторный заход в пролог из
       обработчика буфера кладёт ответ в ноль (проверено, откатывал).

       Ничего НЕ вырезаем: первая попытка резала разметку от .middle до
       <footer> и уносила закрывающие теги — подвал разъезжался (Ирина,
       3 сентября 2026). Поэтому блок вставляем сразу после открывающего
       .middle, а прежнее содержимое просто прячем стилем: теги остаются
       сбалансированными, шапка и подвал не страдают. */
    $bodyFile = $_SERVER['DOCUMENT_ROOT'].SITE_TEMPLATE_PATH.'/page_blocks/error404_body.php';
    $open = strpos($content, '<div class="middle ');
    $openEnd = $open === false ? false : strpos($content, '>', $open);

    if ($openEnd !== false && is_file($bodyFile)) {
        ob_start();
        include $bodyFile;
        $body = ob_get_clean();

        if (is_string($body) && $body !== '') {
            /* Прячем прежнее содержимое страницы. Одного правила по .middle
               мало: у страниц с боковым меню (например /info/dostavka/)
               заголовок и левая колонка лежат ВЫШЕ, прямо в .wrapper_inner, и
               на скриншоте Ирины остались видны рядом с блоком ошибки
               (3 сентября 2026). Правая колонку заодно растягиваем во всю
               ширину — так же делает и сам 404.php своим инлайновым стилем. */
            $inject = '<style>'
                .'.middle > *:not(.nd-404):not(style){display:none !important;}'
                .'.nd-page-head-wrap,.left_block{display:none !important;}'
                .'.right_block{float:none !important;width:100% !important;}'
                .'</style>'
                .'<div class="nd-404">'.$body.'</div>';
            $content = substr($content, 0, $openEnd + 1).$inject.substr($content, $openEnd + 1);
        }
    }

    $content = str_ireplace('</head>', '<meta name="robots" content="noindex, follow"></head>', $content);
}


/**
 * Метки визита живут не только в сессии, но и в куке.
 *
 * Обработчик темы (PageHandler::OnBeforeProlog в bitrix/php_interface/init.php)
 * складывает utm-метки в $_SESSION. Сессия на этом хостинге живёт 24 минуты
 * (session.gc_maxlifetime = 1440) — посетитель отвлёкся, вернулся к вкладке, и
 * подмена уже не работает, хотя пришёл он по рекламе: ровно это Ирина и
 * заметила 4 сентября 2026 («ходишь по сайту — метка как будто слетает»).
 *
 * Поэтому дублируем метки в куку. Домен ставим общий для поддоменов:
 * региональные сайты живут на *.latitudo.ru, и метка не должна теряться при
 * переходе между ними.
 *
 * Два срока (Ирина, 18 сентября 2026):
 * - МЕТКА хранится 30 дней с последнего рекламного перехода (кука ND_UTM).
 *   Она уходит в скрытые поля заявок — клиент из рекламы, написавший через
 *   неделю, остаётся рекламным;
 * - ПОДМЕНА контактов — сутки с рекламного перехода (кука ND_UTM_VISIT на
 *   24 часа, не продлевается; в сессии — время перехода на случай, если кука
 *   не дошла). Сначала сделали визит как в Метрике (30 минут бездействия), но
 *   тогда клиент, открывший вкладку вечером после перезапуска браузера, видел
 *   уже настоящий номер — Ирина выбрала сутки. Новый рекламный переход
 *   отсчитывает сутки заново.
 * До 18.09 подмена жила все 30 дней, и однажды открывший ссылку с меткой
 * (в том числе сотрудник) месяц видел подменные номера.
 *
 * ?utm_reset=1 — сбросить и метку, и подмену сразу (для сотрудников).
 */
const ND_UTM_COOKIE = 'ND_UTM';
const ND_UTM_COOKIE_DAYS = 30;
const ND_UTM_VISIT_COOKIE = 'ND_UTM_VISIT';
const ND_UTM_VISIT_SECONDS = 86400;

AddEventHandler('main', 'OnBeforeProlog', 'ndUtmRemember', 100);

function ndUtmSetCookie($name, $value, $expires)
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $domain = preg_match('/([a-z0-9-]+\.[a-z]{2,})$/i', $host, $m) ? '.'.$m[1] : '';

    @setcookie($name, $value, [
        'expires' => $expires,
        'path' => '/',
        'domain' => $domain,
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function ndUtmRemember()
{
    $keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_geo'];
    $now = time();
    $GLOBALS['ND_UTM_VISIT_ACTIVE'] = false;

    if (!empty($_REQUEST['utm_reset'])) {
        unset($_SESSION['UTM'], $_SESSION['ND_UTM_TS']);
        ndUtmSetCookie(ND_UTM_COOKIE, '', $now - 3600);
        ndUtmSetCookie(ND_UTM_VISIT_COOKIE, '', $now - 3600);
        return;
    }

    $fresh = [];
    foreach ($keys as $key) {
        if (!empty($_REQUEST[$key]) && is_string($_REQUEST[$key])) {
            /* Длину режем и оставляем безобидные символы: метка попадёт в куку и
               в наши сравнения, лишнего в ней быть не должно. */
            $fresh[$key] = mb_substr(preg_replace('/[^\w\-.:| ]+/u', '', $_REQUEST[$key]), 0, 100);
        }
    }

    if ($fresh) {
        /* Новый рекламный переход — новые метки вместо прежних, сутки подмены заново. */
        $_SESSION['UTM'] = $fresh;
        $_SESSION['ND_UTM_TS'] = $now;
        ndUtmSetCookie(ND_UTM_COOKIE, json_encode($fresh, JSON_UNESCAPED_UNICODE), $now + ND_UTM_COOKIE_DAYS * 86400);
        ndUtmSetCookie(ND_UTM_VISIT_COOKIE, '1', $now + ND_UTM_VISIT_SECONDS);
        $visit = true;
    } else {
        /* Метки в адресе нет — поднимаем их из куки: сессия на сервере живёт
           24 минуты, а метка нужна заявкам все 30 дней. */
        if (empty($_SESSION['UTM']) && !empty($_COOKIE[ND_UTM_COOKIE])) {
            $saved = json_decode((string)$_COOKIE[ND_UTM_COOKIE], true);
            if (is_array($saved) && $saved) {
                $_SESSION['UTM'] = array_intersect_key($saved, array_flip($keys));
            }
        }

        /* Сутки подмены не истекли: кука жива или переход был меньше суток назад. */
        $visit = !empty($_SESSION['UTM']) && (
            !empty($_COOKIE[ND_UTM_VISIT_COOKIE])
            || $now - (int)($_SESSION['ND_UTM_TS'] ?? 0) <= ND_UTM_VISIT_SECONDS
        );
    }

    $GLOBALS['ND_UTM_VISIT_ACTIVE'] = $visit;
}

/**
 * Показывать ли подменные контакты: посетитель пришёл по ссылке с utm-меткой
 * (любой) меньше суток назад — см. ndUtmRemember.
 *
 * Метки складывает в сессию обработчик PageHandler::OnBeforeProlog из
 * bitrix/php_interface/init.php и ndUtmRemember: utm_source, utm_medium,
 * utm_campaign, utm_content, utm_term, utm_geo.
 *
 * По этому признаку показываем подменные контакты — и почту, и телефон.
 * Раньше правилом был список источников (ya/tg/vk/maps), но подменять просили
 * при любой метке (Ирина, 4 сентября 2026): рекламные ссылки бывают и из
 * рассылок, и из прайс-агрегаторов, и перечислять их все — заведомо отставать.
 */
function ndIsUtmVisit(): bool
{
    return !empty($GLOBALS['ND_UTM_VISIT_ACTIVE'])
        && !empty($_SESSION['UTM']) && is_array($_SESSION['UTM']) && array_filter($_SESSION['UTM']);
}

/**
 * 23.11.2026: рекламная подмена контактов отключена по решению владельца.
 * Шаблоны и обработчики вывода используют это правило. Сбор UTM,
 * срок хранения меток и передача в CRM остаются независимыми.
 */
function ndShouldReplaceContacts(): bool
{
    return false;
}

/**
 * Узкий признак «источник из списка колл-трекинга» — ya / tg / vk / maps.
 *
 * СЕЙЧАС НЕ ИСПОЛЬЗУЕТСЯ: и почта, и телефон подменяются при любой метке
 * (ndIsUtmVisit). Оставлен на случай, если для телефона снова понадобится
 * сузить правило до конкретных каналов — тогда достаточно вернуть его вызов
 * в места подмены телефона.
 */
function ndIsAdSource(): bool
{
    $source = !empty($_SESSION['UTM']['utm_source']) ? (string)$_SESSION['UTM']['utm_source'] : '';

    return strpos($source, 'ya') !== false
        || strpos($source, 'tg') !== false
        || strpos($source, 'vk') !== false
        || strpos($source, 'maps') !== false;
}

/**
 * Подмена почты региона на подменную во ВСЁМ выводе страницы.
 *
 * Правило сайта: пришёл посетитель с рекламной utm-меткой (ya / tg / vk / maps)
 * — показываем подменные контакты, по ним считается эффективность рекламы.
 * В шаблонах это сделано точечно (шапка, контакты, шоу-румы, «О компании»), но
 * настоящие адреса остаются в ТЕКСТАХ, которые набирают в админке: статьи
 * раздела «Материалы», страницы «Правила возврата», «Заявить рекламацию» и
 * прочие (найдено обходом сайта 4 сентября 2026, восемь страниц).
 *
 * Поэтому подменяем на выходе: берём все почты регионов (свойство
 * REGION_TAG_MAIL инфоблока «Регионы») и заменяем их подменным адресом
 * текущего региона. Так закрываются и уже написанные тексты, и те, что
 * напишут завтра, — контент-менеджеру ничего помнить не нужно.
 *
 * Осознанно НЕ трогаем hr@ (резюме) и info@ (юридические тексты): просьба
 * Ирины 4 сентября 2026 — меняются только почты регионов.
 *
 * Осторожности две:
 * - не лезем в админку и в ответы, которые не являются HTML (ajax, картинки):
 *   ровно на этом обжигался модуль Яндекс-капчи, дописывавший свой скрипт в
 *   JPEG капчи (см. память latitudo-captcha-handler-sort);
 * - список почт кешируем на сутки с тегом инфоблока регионов, иначе выборка
 *   уходила бы в базу на каждый хит.
 */
/* SORT=10000 — обработчик должен отработать ПОСЛЕДНИМ.
   Реальные адреса появляются в буфере не сразу: в текстах статей стоят теги
   вида #REGION_TAG_MAIL#, и разворачивает их обработчик из
   bitrix/php_interface/init.php. Наш local/init.php подключается раньше
   (bitrix/modules/main/include.php: сначала local/init.php, потом
   php_interface/init.php), поэтому при одинаковом весе мы бежали первыми и
   видели ещё теги, а не почту — на страницах «Материалов» подмена не срабатывала. */
AddEventHandler('main', 'OnEndBufferContent', 'ndRegionMailPodmena', 10000);

function ndRegionMailPodmena(&$content)
{
    if (defined('ADMIN_SECTION') || !is_string($content) || $content === '') {
        return;
    }

    /* Ответ не HTML — не трогаем. Пустой Content-Type считаем страницей:
       у обычных страниц Битрикса он к этому моменту ещё не отправлен. */
    foreach (headers_list() as $header) {
        if (stripos($header, 'content-type:') === 0) {
            $type = strtolower(trim(substr($header, 13)));
            if ($type !== '' && strpos($type, 'text/html') === false) {
                return;
            }
            break;
        }
    }

    if (!ndShouldReplaceContacts()) {
        return;
    }

    global $arRegion;
    $podmena = trim((string)($arRegion['PROPERTY_REGION_TAG_EMAIL_PODMENA_VALUE'] ?? ''));
    if ($podmena === '') {
        return;                          // у региона подменного адреса нет
    }

    $mails = ndRegionMailList();
    if (!$mails) {
        return;
    }

    /* str_ireplace, а не регулярка: адреса — обычные строки, и замена должна
       достать их и из текста, и из href="mailto:…". Сам подменный адрес из
       списка убираем, иначе заменяли бы его на самого себя. */
    $mails = array_values(array_filter($mails, static function ($mail) use ($podmena) {
        return strcasecmp($mail, $podmena) !== 0;
    }));
    if (!$mails) {
        return;
    }

    $content = str_ireplace($mails, $podmena, $content);
}

/**
 * Телефоны офисов на подменные — во всём выводе страницы.
 *
 * Зачем отдельно от почты. Номера набраны текстом в местах, где шаблон их не
 * строит: список филиалов под акцией, тексты страниц. Заменять их в шаблонах
 * поштучно бессмысленно — проще один раз на выходе, как с почтой
 * (Ирина, 4 сентября 2026: «на детальной акций выводятся контакты по филиалам,
 * сделай в них тоже подмену»).
 *
 * Правило то же, что у почты: любая utm-метка (ndIsUtmVisit). До 4 сентября
 * 2026 телефон реагировал только на ya / tg / vk / maps, но рекламные ссылки
 * бывают и из рассылок, и из агрегаторов — перечислять источники значит
 * заведомо отставать (решение Ирины).
 *
 * Соответствие «номер офиса → его подменный» берём из инфоблока контактов, а не
 * из текущего региона: в списке филиалов на акции рядом стоят номера пяти
 * городов, и каждый должен смениться на свой.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndOfficePhonePodmena', 10001);

function ndOfficePhonePodmena(&$content)
{
    if (defined('ADMIN_SECTION') || !is_string($content) || $content === '' || !ndShouldReplaceContacts()) {
        return;
    }

    /* Ответ не HTML — не трогаем (та же осторожность, что у почты: модуль капчи
       когда-то дописывал скрипт в JPEG). */
    foreach (headers_list() as $header) {
        if (stripos($header, 'content-type:') === 0) {
            $type = strtolower(trim(substr($header, 13)));
            if ($type !== '' && strpos($type, 'text/html') === false) {
                return;
            }
            break;
        }
    }

    $map = ndOfficePhoneMap();
    if (!$map) {
        return;
    }

    $content = strtr($content, $map);
}

/**
 * Карта замен телефонов: «как написано» => «подменный», плюс варианты для
 * ссылок tel:.
 *
 * Один и тот же номер на странице встречается в двух видах: человеческом
 * («+7 (495) 135-93-05») и цифрами в href («+74951359305», иногда с 8 вместо
 * +7). Готовим оба, иначе текст сменится, а ссылка поведёт на старый номер.
 *
 * @return array<string,string>
 */
function ndOfficePhoneMap(): array
{
    static $map = null;
    if ($map !== null) {
        return $map;
    }

    $map = [];
    if (!\CModule::IncludeModule('iblock')) {
        return $map;
    }

    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'nd_office_phones', '/nd/office_phones')) {
        $map = (array)$cache->getVars();

        return $map;
    }

    $cache->startDataCache();
    $taggedCache = \Bitrix\Main\Application::getInstance()->getTaggedCache();
    $taggedCache->startTagCache('/nd/office_phones');
    $taggedCache->registerTag('iblock_id_10');

    /* Цифровой вид номера: +7XXXXXXXXXX. Восьмёрку в начале приводим к семёрке,
       чтобы «8 (495)…» и «+7 (495)…» считались одним номером. */
    $digits = static function ($phone) {
        $only = preg_replace('/\D+/', '', (string)$phone);
        if (strlen($only) === 11 && $only[0] === '8') {
            $only = '7'.substr($only, 1);
        }

        return strlen($only) === 11 ? $only : '';
    };

    $rs = \CIBlockElement::GetList(
        [],
        ['IBLOCK_ID' => 10, 'ACTIVE' => 'Y', '!PROPERTY_PHONE_PODMENA' => false, 'CHECK_PERMISSIONS' => 'N'],
        false,
        false,
        ['ID', 'IBLOCK_ID', 'NAME', 'PROPERTY_PHONE', 'PROPERTY_PHONE_PODMENA']
    );

    $pairs = [];
    while ($row = $rs->GetNext()) {
        $target = trim((string)$row['~PROPERTY_PHONE_PODMENA_VALUE']);
        $targetDigits = $digits($target);
        if ($target === '' || $targetDigits === '') {
            continue;
        }

        foreach ((array)$row['~PROPERTY_PHONE_VALUE'] as $phone) {
            $phone = trim((string)$phone);
            $phoneDigits = $digits($phone);
            if ($phone === '' || $phoneDigits === '' || $phoneDigits === $targetDigits) {
                continue;
            }

            /* Человеческое написание — как в базе, оно же стоит в текстах. */
            $pairs[$phone] = $target;
            /* Ссылки tel: и любые цифровые формы. */
            $pairs['+'.$phoneDigits] = '+'.$targetDigits;
            $pairs['8'.substr($phoneDigits, 1)] = '8'.substr($targetDigits, 1);
        }
    }

    /* Длинные строки заменяем первыми: strtr() и так берёт самое длинное
       совпадение, но порядок делает карту понятной при отладке. */
    uksort($pairs, static function ($a, $b) {
        return strlen($b) <=> strlen($a);
    });

    $map = $pairs;

    $taggedCache->endTagCache();
    $cache->endDataCache($map);

    return $map;
}

/**
 * Почты всех регионов: свойство REGION_TAG_MAIL инфоблока «Регионы».
 *
 * @return string[]
 */
function ndRegionMailList(): array
{
    static $list = null;
    if ($list !== null) {
        return $list;
    }

    $list = [];
    if (!\CModule::IncludeModule('iblock')) {
        return $list;
    }

    $cache = \Bitrix\Main\Data\Cache::createInstance();
    if ($cache->initCache(86400, 'nd_region_mails', '/nd/region_mails')) {
        $list = (array)$cache->getVars();

        return $list;
    }

    $iblock = \CIBlock::GetList([], ['CODE' => 'aspro_next_regions', 'CHECK_PERMISSIONS' => 'N'])->Fetch();
    if (!$iblock) {
        return $list;
    }

    $cache->startDataCache();
    $taggedCache = \Bitrix\Main\Application::getInstance()->getTaggedCache();
    $taggedCache->startTagCache('/nd/region_mails');
    $taggedCache->registerTag('iblock_id_'.$iblock['ID']);

    $rs = \CIBlockElement::GetList(
        [],
        ['IBLOCK_ID' => $iblock['ID'], 'ACTIVE' => 'Y', 'CHECK_PERMISSIONS' => 'N'],
        false,
        false,
        ['ID', 'IBLOCK_ID', 'PROPERTY_REGION_TAG_MAIL']
    );
    while ($row = $rs->Fetch()) {
        $mail = trim((string)$row['PROPERTY_REGION_TAG_MAIL_VALUE']);
        /* Длину проверяем не из вредности: пустое или мусорное значение в
           str_ireplace превратилось бы в замену половины страницы. */
        if ($mail !== '' && strpos($mail, '@') !== false && strlen($mail) > 5) {
            $list[$mail] = $mail;
        }
    }

    $list = array_values($list);

    $taggedCache->endTagCache();
    $cache->endDataCache($list);

    return $list;
}

/**
 * Режим работы из свойства офиса — в формате schema.org (openingHours).
 *
 * В инфоблоке 10 расписание лежит свободным текстом («С понедельника по
 * пятницу: с 9:00 до 18:00, суббота и воскресенье: выходные дни»), а поисковики
 * ждут машинный вид «Mo-Fr 09:00-18:00». Разбираем только этот, самый частый,
 * шаблон: дни недели по-русски плюс «с ЧЧ:ММ до ЧЧ:ММ». Не разобрали —
 * возвращаем пустую строку, и разметки просто не будет: лучше ничего, чем
 * неверные часы (Ирина, 4 сентября 2026, проверка микроразметки).
 */
function ndSchemaOpeningHours($text)
{
    $text = mb_strtolower(strip_tags((string) $text));
    if (!$text) {
        return '';
    }

    if (!preg_match('/с\s*(\d{1,2})[:.](\d{2})\s*до\s*(\d{1,2})[:.](\d{2})/u', $text, $time)) {
        return '';
    }
    $hours = sprintf('%02d:%s-%02d:%s', $time[1], $time[2], $time[3], $time[4]);

    $days = array(
        'понедельник' => 'Mo', 'вторник' => 'Tu', 'сред' => 'We', 'четверг' => 'Th',
        'пятниц' => 'Fr', 'суббот' => 'Sa', 'воскресень' => 'Su',
    );

    /* «с понедельника по пятницу» — диапазон; иначе берём первый названный день. */
    if (preg_match('/(?:с|со)\s+(\S+?)\s+по\s+(\S+?)[\s:,]/u', $text, $range)) {
        $from = $to = '';
        foreach ($days as $ru => $en) {
            if (mb_strpos($range[1], $ru) === 0) {
                $from = $en;
            }
            if (mb_strpos($range[2], $ru) === 0) {
                $to = $en;
            }
        }
        if ($from && $to) {
            return $from.'-'.$to.' '.$hours;
        }
    }

    return '';
}

/**
 * Переехавший товар или раздел каталога — 301 на новый адрес.
 *
 * 4 сентября 2026 у «Уличных диванов» появились подразделы по цветам, и 161
 * товар переехал из раздела в подраздел: адрес карточки строится по основному
 * разделу, поэтому прежние ссылки стали отдавать 404 — а они в индексе
 * поисковиков, в рекламе и в чужих статьях.
 *
 * Списком такие переезды вести бессмысленно: он устареет на следующем
 * перемещении. Вместо этого разбираем сам адрес: последний кусок пути — это
 * символьный код товара (или раздела). Если элемент с таким кодом жив, а
 * настоящий его адрес другой — отправляем 301 туда. Работает и для будущих
 * переносов, и для тех, что уже случились раньше.
 *
 * Вызывается ТОЛЬКО из /404.php, то есть когда страница и так не найдена:
 * на обычных запросах ни одного лишнего обращения к базе не делается.
 */
function ndMovedElementRedirect()
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    if (!class_exists('CIBlockElement') || !CModule::IncludeModule('iblock')) {
        return;
    }

    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $path = '/'.trim($path, '/').'/';

    /* Только каталог: в остальных разделах сайта коды не уникальны и можно
       увести человека не туда. */
    if (strpos($path, '/catalog/') !== 0) {
        return;
    }

    $parts = array_values(array_filter(explode('/', $path), 'strlen'));
    $code = end($parts);

    /* Служебные куски пути (фильтр, пагинация, сравнение) кодами не бывают. */
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{4,}$/', (string) $code)) {
        return;
    }

    $iblockId = 19;   // «Каталог» — тот же инфоблок, что и у карточек товара
    $target = '';

    $rs = CIBlockElement::GetList(
        array(),
        array('IBLOCK_ID' => $iblockId, '=CODE' => $code, 'ACTIVE' => 'Y'),
        false,
        array('nTopCount' => 1),
        array('ID', 'IBLOCK_ID', 'DETAIL_PAGE_URL')
    );
    if ($row = $rs->GetNext()) {
        $target = (string) $row['DETAIL_PAGE_URL'];
    }

    /* Не товар — вдруг переехал раздел. */
    if (!$target) {
        $section = CIBlockSection::GetList(
            array(),
            array('IBLOCK_ID' => $iblockId, '=CODE' => $code, 'ACTIVE' => 'Y', 'GLOBAL_ACTIVE' => 'Y'),
            false,
            array('ID', 'IBLOCK_ID', 'SECTION_PAGE_URL')
        )->GetNext();
        if ($section) {
            $target = (string) $section['SECTION_PAGE_URL'];
        }
    }

    if (!$target) {
        return;
    }

    $target = '/'.trim((string) parse_url($target, PHP_URL_PATH), '/').'/';
    if ($target === $path || $target === '//') {
        return;   // адрес тот же — значит 404 по другой причине, не зацикливаемся
    }

    /* Метки и прочие параметры переносим на новый адрес: по ним считают рекламу. */
    $query = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
    if ($query !== '') {
        $target .= '?'.$query;
    }

    LocalRedirect($target, false, '301 Moved Permanently');
}

/**
 * Канонический адрес разделов и списков.
 *
 * Карточка товара (main6_newdesign/component_epilog) и главная свой canonical
 * ставят, а разделы каталога, «Акции», «Отзывы», «Портфолио», «Материалы» —
 * нет. Из-за этого Яндекс считает самостоятельными страницами адреса с
 * техническими параметрами: /catalog/?newdesign=Y&z=1,
 * /catalog/sadovaya-mebel/?bx_sender_conversion_id=766857,
 * /company/reviews/?photo=y, /projects/?brand[]=988 (Яндекс.Вебмастер,
 * 68 страниц с одинаковым title, 16 сентября 2026).
 *
 * Из параметров оставляем только номер страницы: постраничная навигация —
 * самостоятельная страница со своим заголовком (ndPaginationTitles ниже).
 * Метки, фильтры и сортировки дают дубль раздела, поэтому отбрасываются.
 *
 * Хост берём текущий: у региональных поддоменов канониклом должна быть их
 * собственная страница, иначе регионы выпадут из индекса. Там, где canonical
 * уже есть, не трогаем — порядок атрибутов у тега бывает любой, карточка
 * печатает href раньше rel.
 *
 * Порядок 10045 — до ndOpenGraphFallback (10050): он берёт og:url из canonical.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndCanonicalFallback', 10045);

function ndCanonicalFallback(&$content)
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || defined('PUBLIC_AJAX_MODE')) {
        return;
    }
    if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
        return;
    }
    if (!is_string($content) || $content === '' || stripos($content, '</head>') === false) {
        return;   // не html-страница (ajax, xml, картинка) — уходим
    }
    if (preg_match('/<link[^>]+rel\s*=\s*["\']?canonical["\']?/i', $content)) {
        return;
    }

    // Страницу, закрытую от индексации (ложная пагинация из ndFakePagination404
    // отдаёт 404 и noindex), в индекс никто не возьмёт: канонический адрес,
    // указывающий на несуществующую страницу, ей только во вред.
    if (preg_match('/<meta[^>]+name=["\']robots["\'][^>]*content=["\'][^"\']*noindex/i', $content)) {
        return;
    }

    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($path === '') {
        $path = '/';
    }
    // Технические разделы закрыты в robots.txt, канонические адреса им ни к чему.
    $arSkip = array('/bitrix/', '/ajax/', '/search/', '/basket/', '/order/', '/personal/', '/auth/', '/dev/');
    foreach ($arSkip as $sSkip) {
        if (strpos($path, $sSkip) === 0) {
            return;
        }
    }

    // Посадочная Сотбит (ЧПУ): модуль ещё до страницы подменяет REQUEST_URI на технический
    // адрес фильтра, и canonical указывал на /…/filter/…/ — а тот отдаёт 301 обратно на
    // посадочную (21.09.2026). Канонический адрес посадочной — её красивый адрес.
    if (strpos($path, '/filter/') !== false && \Bitrix\Main\Loader::includeModule('sotbit.seometa')) {
        $arChpu = \Sotbit\Seometa\Orm\SeometaUrlTable::getList(array(
            'filter' => array('=REAL_URL' => $path, '=ACTIVE' => 'Y'),
            'select' => array('NEW_URL'),
            'limit'  => 1,
        ))->fetch();
        if ($arChpu && $arChpu['NEW_URL'] !== '') {
            $path = $arChpu['NEW_URL'];
        }
    }

    $arKeep = array();
    foreach ($_GET as $sKey => $sValue) {
        if (!is_array($sValue) && preg_match('/^PAGEN_\d+$/i', $sKey) && (int) $sValue > 1) {
            $arKeep[$sKey] = (int) $sValue;
        }
    }
    ksort($arKeep);

    $url = (CMain::IsHTTPS() ? 'https://' : 'http://').$_SERVER['HTTP_HOST'].$path
        .($arKeep ? '?'.http_build_query($arKeep) : '');

    $pos = stripos($content, '</head>');
    $content = substr($content, 0, $pos)
        ."\n".'<link rel="canonical" href="'.htmlspecialcharsbx($url).'" />'."\n"
        .substr($content, $pos);
}

/**
 * «Страница N» в заголовке и описании постраничной навигации.
 *
 * Вторая и дальше страницы разделов отдают тот же title и description, что и
 * первая: /company/reviews/?PAGEN_1=2, /projects/?PAGEN_1=5, /materials/?PAGEN_1=2 —
 * Вебмастер считает их дублями. Приписка делает заголовки различимыми.
 *
 * Правим в буфере по той же причине, что и og:title: заголовок ставит
 * компонент, то есть уже после вывода <head>.
 *
 * Порядок 10046 — после canonical и до Open Graph, чтобы og:title получил
 * готовый заголовок.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndPaginationTitles', 10046);

function ndPaginationTitles(&$content)
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || defined('PUBLIC_AJAX_MODE')) {
        return;
    }
    if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
        return;
    }
    if (!is_string($content) || $content === '' || stripos($content, '</head>') === false) {
        return;
    }

    $page = 0;
    foreach ($_GET as $sKey => $sValue) {
        if (!is_array($sValue) && preg_match('/^PAGEN_\d+$/i', $sKey) && (int) $sValue > 1) {
            $page = (int) $sValue;
            break;
        }
    }
    if ($page < 2) {
        return;
    }

    $suffix = ' — страница '.$page;

    $content = preg_replace_callback(
        '/<title[^>]*>(.*?)<\/title>/is',
        function ($m) use ($suffix) {
            $title = trim($m[1]);
            if ($title === '' || mb_strpos($title, $suffix) !== false) {
                return $m[0];
            }

            return '<title>'.$title.$suffix.'</title>';
        },
        $content,
        1
    );

    $content = preg_replace_callback(
        '/<meta[^>]+name=["\']description["\'][^>]*>/i',
        function ($m) use ($suffix) {
            if (!preg_match('/content=(["\'])(.*?)\1/is', $m[0], $c) || trim($c[2]) === '') {
                return $m[0];
            }
            if (mb_strpos($c[2], $suffix) !== false) {
                return $m[0];
            }

            return str_replace($c[0], 'content='.$c[1].$c[2].$suffix.$c[1], $m[0]);
        },
        $content,
        1
    );
}

/**
 * «руб» → «₽» в новом дизайне (Ирина, 22 сентября 2026: «замени руб на символ
 * рубля везде в каталоге»). Раньше символ ставили скрипты уже в браузере
 * (rublesToSign, fixMoney) — при загрузке мелькало «руб», а в корзине его не
 * меняли вовсе.
 *
 * Не через формат валюты в настройках: он общий для сайта, а по нему живут
 * старый дизайн, письма и oneclickbuy.next/script.php — тот вырезает из суммы
 * заказа «руб» перед отправкой лида в Битрикс24.
 *
 * Здесь — готовый ответ нового дизайна, в том числе ajax (фильтр, «Показать
 * ещё»): вместе с текстом меняется и формат валюты, вшитый в страницу
 * (BX.Currency, '# руб'), поэтому и пересчёт на лету печатает «₽». Меняем
 * только «руб» отдельным словом: «рублей», «рубль» не трогаем; точку после
 * «руб.» съедаем, если за ней не начинается новое предложение. Корзину, у
 * которой ajax идёт мимо шаблона сайта, правит её mutator.php.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndRubleSign', 10047);

function ndRubleSign(&$content)
{
    if (!defined('SITE_TEMPLATE_ID') || SITE_TEMPLATE_ID !== 'aspro_next_newdesign') {
        return;
    }
    if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
        return;
    }
    if (!is_string($content) || $content === '' || mb_strpos($content, 'руб') === false) {
        return;
    }
    $res = preg_replace('/(?<![а-яёА-ЯЁa-zA-Z])руб(?:\.(?!\s+[А-ЯЁA-Z]))?(?![а-яёА-ЯЁa-zA-Z])/u', '₽', $content);
    if (is_string($res)) {
        $content = $res;
    }
}

/**
 * Выдача поиска /catalog/?q=... (в том числе ?s=&q= и ?set_filter=Y&...&q=) —
 * не для индекса. Canonical у неё уже есть (на /catalog/), но Яндекс считает
 * такие страницы дублями title/description (Вебмастер, 29.12.2026).
 * Правило robots.txt «Disallow: /*?q*» ловит только q первым параметром,
 * а ссылки поиска собираются с s= и set_filter= впереди.
 *
 * Ставим meta robots в буфере, а не в шаблоне: каталог с 28.09.2026 кешируется,
 * шаблон на попадании в кеш не выполняется. Порядок 10048 — после
 * ndCanonicalFallback (10045), иначе он не поставит canonical из-за noindex.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndSearchNoindex', 10048);

function ndSearchNoindex(&$content)
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || defined('PUBLIC_AJAX_MODE')) {
        return;
    }
    if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
        return;
    }
    if (!defined('SITE_TEMPLATE_ID') || SITE_TEMPLATE_ID !== 'aspro_next_newdesign') {
        return;
    }
    if (!is_string($content) || $content === '' || stripos($content, '</head>') === false) {
        return;
    }
    if (!isset($_GET['q'])) {
        return;
    }
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ('/'.trim($path, '/').'/' !== '/catalog/') {
        return;
    }
    if (preg_match('/<meta[^>]+name=["\']robots["\'][^>]*content=["\'][^"\']*noindex/i', $content)) {
        return;
    }
    $pos = stripos($content, '</head>');
    $content = substr($content, 0, $pos)
        ."\n".'<meta name="robots" content="noindex, follow" />'."\n"
        .substr($content, $pos);
}

/**
 * Open Graph: дописываем og:title, og:type и og:url там, где их нет.
 *
 * Тема печатает только og:image и og:description, а og:title/type/url ставит
 * лишь карточка товара (main6_newdesign). На разделах каталога, статьях и
 * прочих страницах их не было вовсе — валидатор Яндекса ругается «поле
 * отсутствует или пусто», а соцсети и мессенджеры показывают в превью адрес
 * вместо заголовка (Ирина, 4 сентября 2026).
 *
 * Делаем в буфере, а не в шапке: заголовок страницы часто ставит компонент,
 * то есть уже ПОСЛЕ вывода <head>. Здесь готовая страница, и <title> можно
 * просто прочитать.
 *
 * Порядок 10050 — после подмен почты и телефона: пусть в og:title попадёт
 * тот же текст, что и в заголовке.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndOpenGraphFallback', 10050);

// Скрипт старого редактора кешируется на 30 дней; его ETag учитывает только
// исходники редактора, но не обработчики буфера. Обходим уже испорченный кеш.
AddEventHandler('main', 'OnEndBufferContent', 'ndAdminEditorScriptCacheVersion', 10051);

function ndAdminEditorScriptCacheVersion(&$content)
{
    if (!defined('ADMIN_SECTION') || ADMIN_SECTION !== true || !is_string($content)) {
        return;
    }

    $content = str_replace(
        '<script src="/bitrix/admin/fileman_common_js.php?s=',
        '<script src="/bitrix/admin/fileman_common_js.php?nd_og_fix=20261119&amp;s=',
        $content
    );
}

function ndOpenGraphFallback(&$content)
{
    // В админке HTML встречается внутри JS визуального редактора.
    // Вставка метатегов в такую строку ломает скрипт и запуск вкладок формы.
    if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
        return;
    }

    if (!is_string($content) || $content === '' || stripos($content, '</head>') === false) {
        return;   // не html-страница (ajax, xml, картинка) — уходим
    }

    $add = array();

    if (stripos($content, 'property="og:title"') === false) {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $content, $m)) {
            $title = trim(strip_tags($m[1]));
            if ($title !== '') {
                $add[] = '<meta property="og:title" content="'.htmlspecialcharsbx(html_entity_decode($title, ENT_QUOTES, 'UTF-8')).'" />';
            }
        }
    }

    if (stripos($content, 'property="og:type"') === false) {
        $add[] = '<meta property="og:type" content="website" />';
    }

    if (stripos($content, 'property="og:url"') === false) {
        /* Канонический адрес, если он на странице есть, — иначе текущий путь без
           параметров: с метками og:url плодил бы дубли в шарах. */
        if (preg_match('/<link[^>]+rel=["\']canonical["\'][^>]+href=["\']([^"\']+)/i', $content, $m)) {
            $url = $m[1];
        } else {
            $url = (CMain::IsHTTPS() ? 'https://' : 'http://').$_SERVER['HTTP_HOST']
                .(string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        }
        $add[] = '<meta property="og:url" content="'.htmlspecialcharsbx($url).'" />';
    }

    if (!$add) {
        return;
    }

    $pos = stripos($content, '</head>');
    $content = substr($content, 0, $pos)."
".implode("
", $add)."
".substr($content, $pos);
}

/**
 * Обязательное согласие на обработку персональных данных в веб-формах.
 *
 * Сам чекбокс в форме уже есть: шаблон form.result.new/popup печатает
 * `licenses_popup` с атрибутом required, текст берётся из включаемой области
 * include/licenses_text.php со ссылкой на политику. Но required — это только
 * браузер: POST без галки (выключенный JS, свой запрос, автозаполнение чужой
 * программой) модуль форм принимал, сохранял результат и отправлял письмо.
 *
 * Точка входа выбрана штатная — событие form/onBeforeResultAdd. Если бросить
 * из него исключение, модуль форм не вставляет запись в b_form_result и
 * подставляет текст в FORM_ERRORS_TEXT, а его шаблон уже рисует своим блоком
 * ошибок. То есть ни ajax, ни формат ответа, ни письма, ни существующая
 * валидация не меняются: до отправки письма дело просто не доходит.
 *
 * Проверяем только настоящую отправку публичной формы:
 *  - админку не трогаем: там результаты добавляют руками, чекбокса нет;
 *  - маркер web_form_submit/web_form_apply печатает шаблон формы, по нему
 *    отличаем отправку от программного CFormResult::Add;
 *  - выключённая в теме настройка SHOW_LICENCE убирает чекбокс из формы —
 *    тогда и проверять нечего, иначе форма перестала бы отправляться совсем.
 */
AddEventHandler('form', 'onBeforeResultAdd', 'ndRequirePersonalDataConsent');

function ndRequirePersonalDataConsent($webFormId, &$arFields, &$arrVALUES)
{
    global $APPLICATION;

    if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
        return;
    }

    if (empty($_POST['web_form_submit']) && empty($_POST['web_form_apply'])) {
        return;
    }

    if (!\Bitrix\Main\Loader::includeModule('aspro.next')
        || CNext::GetFrontParametrValue('SHOW_LICENCE') !== 'Y'
    ) {
        return;
    }

    /* Имён у галки в шаблонах темы три: всплывающие формы печатают
       licenses_popup (рядом закомментированная ветка с licenses_popup_OCB),
       встроенные в страницу (form.result.new/inline, inline2) —
       licenses_inline. Принимаем все, иначе встроенная форма не отправилась
       бы и с отмеченной галкой (найдено при проверке 10 сентября 2026). */
    foreach (array('licenses_popup', 'licenses_popup_OCB', 'licenses_inline') as $ndConsentField) {
        if (isset($_POST[$ndConsentField]) && $_POST[$ndConsentField] === 'Y') {
            return;
        }
    }

    $APPLICATION->ThrowException('Подтвердите согласие на обработку персональных данных.');
}

/**
 * Урезанная CSS-сборка шаблона нового дизайна (22.09.2026, ускорение мобильной).
 *
 * Сборка template_<hash>_v1.css — ~1,5 МБ (старая тема Аспро + newdesign*.css), и пока она не скачана
 * и не разобрана, телефон не рисует ничего. На страницах нового дизайна срабатывает ~15% её правил.
 * tools/css-purge/purge.js собирает только их в css/purged/template_<hash>.css. Здесь, если такая копия
 * есть, ссылку на сборку заменяем двумя: копия — обычным стилем (её и ждёт отрисовка), полная сборка —
 * на ТОМ ЖЕ месте, но без ожидания (media=print → all по onload). Место важно: порядок стилей в каскаде
 * тот же, что был, поэтому правила newdesign-catalog.css и прочих, подключённых позже, по-прежнему
 * перебивают сборку. Чего нет в копии (всплывающие формы, открытые меню), придёт из полной сборки.
 *
 * Нет копии под текущий <hash> (правили CSS и не пересобрали) — страница получает сборку как раньше.
 * ?nd_nopurge=1 — страница по-старому, для сравнения.
 */
AddEventHandler('main', 'OnEndBufferContent', 'ndPurgedCss', 10060);

function ndPurgedCss(&$content)
{
    if (!defined('SITE_TEMPLATE_ID') || SITE_TEMPLATE_ID !== 'aspro_next_newdesign') {
        return;
    }
    if ((defined('ADMIN_SECTION') && ADMIN_SECTION === true) || !empty($_GET['nd_nopurge'])) {
        return;
    }
    if (!is_string($content) || stripos($content, '</head>') === false) {
        return;   // ajax, json, xml — не трогаем
    }
    $content = preg_replace_callback(
        '~<link href="(/bitrix/cache/css/s1/aspro_next_newdesign/template_([0-9a-f]{32})/template_\2_v1\.css\?\d+)"[^>]*>~',
        function ($m) {
            $rel = SITE_TEMPLATE_PATH . '/css/purged/template_' . $m[2] . '.css';
            $abs = $_SERVER['DOCUMENT_ROOT'] . $rel;
            if (!is_file($abs)) {
                return $m[0];
            }
            $full = htmlspecialchars($m[1], ENT_QUOTES);
            return '<link href="' . $rel . '?' . filemtime($abs) . '" rel="stylesheet">'
                . '<link href="' . $full . '" rel="stylesheet" media="print" onload="this.media=\'all\'">'
                . '<noscript><link href="' . $full . '" rel="stylesheet"></noscript>';
        },
        $content,
        1
    );
}
