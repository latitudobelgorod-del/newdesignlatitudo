/* ============================================================================
   Список товаров раздела — новый дизайн.

   Разметку карточки даёт штатный шаблон Аспро, и порядок блоков в ней другой,
   чем в макете: сначала название, потом цена. Переставлять на сервере нельзя —
   на этой же разметке висят JCCatalogSection (смена оффера) и maxyss:measure_unit
   (единицы измерения, счётчик), они ищут узлы по своим селекторам. Поэтому
   переставляем в браузере, идемпотентно: если блок уже на месте — не трогаем.

   Порядок по макету:
     картинка → [цена + единицы] → [старая цена + скидка] → название →
     цвета → длины → счётчик с корзиной → общая стоимость

   Что ещё делает файл:
     - «В НАЛИЧИИ ▾» для товаров без торговых предложений (штатный
       JCCatalogSection строит эту плашку только при выборе оффера);
     - «руб» → «₽» в источнике данных, чтобы цена не мигала при смене длины;
     - строка «старая цена / скидка» из данных офферов;
     - плитка акции — в последнюю ячейку второго ряда сетки.
   ========================================================================= */
(function () {
    'use strict';

    var READY = 'nd-ready';

    function isMobile() {
        return window.matchMedia && window.matchMedia('(max-width: 767px)').matches;
    }

    /* ---------------------------------------------------------------------
       Перестановка блоков карточки
       ------------------------------------------------------------------ */
    function arrangeCard(card) {
        try {
            /* Товару с офферами счётчик и единицы строит measure_unit (~500мс).
               Переносить DOM раньше нельзя — сломаем сборку компонента.
               Есть ли офферы, видно сразу из разметки: .counter_block[data-offers]. */
            var cblock = card.querySelector('.counter_block');
            var willHaveUnits = !cblock || cblock.getAttribute('data-offers') === 'Y';
            if (willHaveUnits && !card.querySelector('.measure-block')) return;

            var units = card.querySelector('.measure-unit-block');
            var cwrap = card.querySelector('.counter_wrapp');
            if (cwrap) {
                /* нативный счётчик рабочий только там, где measure_unit не подключился */
                cwrap.classList.toggle('nd-native-counter', !!cblock && !cwrap.querySelector('.measure-wrapper'));
            }

            var info = card.querySelector('.item_info') || card.querySelector('.inner_wrap') || card;
            var price = card.querySelector('.cost.prices');
            var title = card.querySelector('.item-title');
            var sku = card.querySelector('.sku_props');
            var colors = card.querySelector('.list__catalog_sku');

            if (price) {
                var prow = info.querySelector('.nd-price-row');
                if (!prow) {
                    prow = document.createElement('div');
                    prow.className = 'nd-price-row';
                    price.parentNode.insertBefore(prow, price);
                }
                if (price.parentNode !== prow) prow.appendChild(price);
                /* На десктопе единицы измерения стоят в строке цены, на
                   мобильном по макету — отдельной строкой под длинами. */
                if (units && !isMobile() && units.parentNode !== prow) prow.appendChild(units);

                var orow = info.querySelector('.nd-old-row');
                if (!orow) {
                    orow = document.createElement('div');
                    orow.className = 'nd-old-row';
                    orow.style.display = 'none';
                    orow.innerHTML = '<span class="nd-old-row__old"></span><span class="nd-old-row__diff"></span>';
                    prow.parentNode.insertBefore(orow, prow.nextSibling);
                }

                if (title && title.previousElementSibling !== orow) info.insertBefore(title, orow.nextSibling);
                if (colors && title && colors.previousElementSibling !== title) info.insertBefore(colors, title.nextSibling);
                /* линейка опор (.nd-tline, соседние высоты) — сразу под названием и цветами */
                var tline = card.querySelector('.nd-tline');
                var beforeTline = colors || title;
                if (tline && beforeTline && tline.previousElementSibling !== beforeTline) info.insertBefore(tline, beforeTline.nextSibling);
                if (tline) collapseLine(tline);
                var beforeSku = tline || colors || title;
                if (sku && beforeSku && sku.previousElementSibling !== beforeSku) info.insertBefore(sku, beforeSku.nextSibling);

                /* мобильный: единицы измерения — своей строкой под длинами */
                if (units && isMobile()) {
                    var after = sku || tline || colors || title;
                    if (after && units.previousElementSibling !== after) info.insertBefore(units, after.nextSibling);
                }

                rublesToSign(price);
            }

            /* Строка «Общая стоимость». Штатный .total_summ темы рисуется только
               при смене количества и прячется при количестве 1 — в макете строка
               видна всегда, поэтому блок свой, а значение считаем как тема:
               цена из data-value кнопки × базовое количество (штуки). */
            if (cwrap && !cwrap.querySelector('.nd-total')) {
                var total = document.createElement('div');
                total.className = 'nd-total';
                total.innerHTML = '<span class="nd-total__label">Общая стоимость</span><span class="nd-total__value"></span>';
                cwrap.appendChild(total);

                /* Строка появляется, только когда покупатель тронул счётчик —
                   как в макете. Слушаем и свои кнопки компонента единиц, и
                   штатный счётчик Аспро, и ручной ввод. */
                var showTotal = function () {
                    cwrap.classList.add('nd-total-on');
                    updateTotal(card);
                    /* Значение в поле меняет скрипт, а не разметка — наблюдатель
                       карточки такое не ловит. Ширину поля под новое число
                       пересчитываем здесь же; с задержкой — потому что компонент
                       единиц измерения дописывает значение после клика. */
                    syncQtyUnit(card);
                    setTimeout(function () { syncQtyUnit(card); }, 60);
                };
                cwrap.addEventListener('click', function (e) {
                    if (e.target.closest('.measure-button, .counter_block .plus, .counter_block .minus')) showTotal();
                });
                cwrap.addEventListener('change', function (e) {
                    if (e.target.closest('.measure-field, .counter_block input')) showTotal();
                });
                cwrap.addEventListener('input', function (e) {
                    if (e.target.closest('.measure-field, .counter_block input')) showTotal();
                });
            }

            /* Дерево SKU с одним-единственным цветом не переключатель, а дубль:
               рядом уже стоит ряд .list__catalog_sku со всеми цветами товара.
               В макете ряд цветов один — лишний прячем. */
            var scu = card.querySelector('.item_info .bx_item_detail_scu');
            if (scu && scu.querySelectorAll('ul li').length < 2) scu.style.display = 'none';

            collapseCardTags(card);

            /* кнопка видео и плашка гарантии — внутрь блока картинки */
            var imgw = card.querySelector('.image_wrapper_block');
            var vid = card.querySelector('.colproduct_video');
            if (vid && imgw && vid.parentNode !== imgw) imgw.appendChild(vid);
            updateVideo(card);

            /* Артикул: в шаблоне два блока (для оффера и без) — оставляем заполненный,
               префикс «Артикул:» в макете не выводится. */
            var arts = card.querySelectorAll('.article_block.item-article, .article_block_nooffer');
            var picked = null;
            [].forEach.call(arts, function (a) {
                var t = (a.textContent || '').trim();
                if (t && !picked) {
                    picked = a;
                    a.style.display = '';
                } else {
                    a.style.display = 'none';
                }
            });
            if (picked) {
                var txt = (picked.textContent || '').replace(/^\s*Артикул\s*:?\s*/i, '').trim();
                if (txt !== picked.textContent) picked.textContent = txt;
            }

            card.classList.add(READY);
        } catch (e) { }
    }

    /* Метки на картинке. Карточка на мобильном вдвое уже, и три метки
       закрывают половину фото — по макету показываем те, что влезли в строку,
       остальные раскрывает круглая стрелка. На десктопе показываем все. */
    function collapseCardTags(card) {
        try {
            var box = card.querySelector('.nd-badges__tags');
            if (!box) return;

            var chips = [].slice.call(box.querySelectorAll('.nd-tag'));
            if (chips.length < 2) return;

            var btn = box.querySelector('.nd-badges__more');

            if (!isMobile() || box.classList.contains('is-open')) {
                chips.forEach(function (c) { c.style.display = ''; });
                if (btn && !isMobile()) btn.remove();
                return;
            }

            if (!btn) {
                btn = document.createElement('span');
                btn.className = 'nd-badges__more';
                btn.setAttribute('aria-label', 'Показать все метки');
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    box.classList.add('is-open');
                    chips.forEach(function (c) { c.style.display = ''; });
                    btn.remove();
                });
                box.appendChild(btn);
            }

            chips.forEach(function (c) { c.style.display = ''; });
            var top0 = chips[0].getBoundingClientRect().top;
            var hidden = 0;
            chips.forEach(function (c, i) {
                if (i === 0) return;
                if (c.getBoundingClientRect().top > top0 + 2) {
                    c.style.display = 'none';
                    hidden++;
                }
            });
            if (!hidden) btn.remove();
        } catch (e) { }
    }

    /* «руб» → «₽» в уже отрисованном узле */
    function rublesToSign(node) {
        try {
            var wk = document.createTreeWalker(node, NodeFilter.SHOW_TEXT, null);
            var tn;
            while ((tn = wk.nextNode())) {
                var t0 = tn.textContent, t1 = t0.replace(/руб\.?/gi, '₽');
                if (t1 !== t0) tn.textContent = t1;
            }
        } catch (e) { }
    }

    /* «руб» → «₽» в ИСТОЧНИКЕ данных: при смене длины Аспро перерисовывает цену
       из своих offers[], и замена в готовом DOM успевает мигнуть. */
    function patchOfferCurrency() {
        try {
            if (window.__ndCurPatched) return;
            window.__ndCurPatched = 1;
            var keys = ['PRINT_VALUE', 'PRINT_DISCOUNT_VALUE', 'PRINT_RATIO_PRICE', 'PRINT_DISCOUNT_DIFF',
                'PRINT_SUM', 'PRINT_PRICE', 'PRINT_BASE_PRICE', 'PRINT_RATIO_BASE_PRICE'];
            var fix = function (s) {
                return (typeof s === 'string' && /руб/i.test(s)) ? s.replace(/руб\.?/gi, '₽') : s;
            };
            var walk = function (o, depth) {
                if (!o || typeof o !== 'object' || depth > 4) return;
                for (var k in o) {
                    try {
                        var v = o[k];
                        if (typeof v === 'string') {
                            if (keys.indexOf(k) >= 0 || /руб/i.test(v)) o[k] = fix(v);
                        } else if (v && typeof v === 'object') {
                            walk(v, depth + 1);
                        }
                    } catch (e) { }
                }
            };
            for (var w in window) {
                try {
                    var obj = window[w];
                    if (obj && typeof obj === 'object' && obj.offers && obj.offers.length) walk(obj.offers, 0);
                } catch (e) { }
            }
        } catch (e) { }
    }

    /* ---------------------------------------------------------------------
       Плашка наличия для товаров БЕЗ торговых предложений.
       Штатный updateStoresList вызывается только при выборе оффера, поэтому
       у таких товаров остаётся плоский серверный список складов.
       ------------------------------------------------------------------ */
    function ensureStoresTrigger(card) {
        try {
            var box = card.querySelector('.product-item-stores');
            if (!box) return;
            var list = box.querySelector('.stores-list');
            if (!list || list.querySelector('.stores-trigger')) return;

            var badges = [].slice.call(list.children).filter(function (el) {
                return el.classList && el.classList.contains('store-badge');
            });
            if (!badges.length) return;

            /* Ни на одном складе нет положительного остатка — плашку не рисуем
               вовсе. Отличить «указан ноль» от «количество не заведено» в
               разметке нельзя: result_modifier подставляет 0 всем складам, где
               записи нет. Так же ведёт себя штатный updateStoresList у товаров
               с торговыми предложениями — он прячет блок при нулевой сумме. */
            var hasStock = badges.some(function (b) { return /store-badge-(green|orange)/.test(b.className); });
            if (!hasStock) {
                box.style.display = 'none';
                return;
            }

            var inner = badges.map(function (b) { return b.outerHTML; }).join('');
            list.innerHTML = '<div class="stores-trigger stores-trigger-green">В наличии'
                + ' <span class="stores-arrow">▼</span></div>'
                + '<div class="stores-dropdown" style="display:none;">' + inner + '</div>';

            /* блок скрыт стилями до готовности — показываем его сами */
            box.style.display = 'block';

            var ci = card.closest('.catalog_item');
            if (ci) ci.classList.add('has-stores-block');

            var trigger = list.querySelector('.stores-trigger');
            var dd = list.querySelector('.stores-dropdown');
            var arrow = trigger.querySelector('.stores-arrow');
            trigger.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var open = dd.style.display !== 'none';
                [].forEach.call(document.querySelectorAll('.stores-dropdown'), function (d) {
                    if (d !== dd) {
                        d.style.display = 'none';
                        var a = d.parentNode.querySelector('.stores-arrow');
                        if (a) a.style.transform = 'rotate(0deg)';
                    }
                });
                dd.style.display = open ? 'none' : '';
                if (arrow) arrow.style.transform = open ? 'rotate(0deg)' : 'rotate(180deg)';
            });

            if (!window.__ndStoresOutside) {
                window.__ndStoresOutside = 1;
                document.addEventListener('click', function () {
                    [].forEach.call(document.querySelectorAll('.stores-dropdown'), function (d) {
                        d.style.display = 'none';
                        var a = d.parentNode.querySelector('.stores-arrow');
                        if (a) a.style.transform = 'rotate(0deg)';
                    });
                });
            }
        } catch (e) { }
    }

    /* ---------------------------------------------------------------------
       Единица измерения в счётчике карточки — «0,45 м²» вместо голого «0,45».
       Так же подписан счётчик на детальной (js/newdesign-element.js,
       .nd-pd-qty-unit) и в корзине (.basket-item-amount-unit): в счётчике
       всегда видно, чего именно взяли столько.

       Внутрь <input> текст не положить, поэтому рядом с ним держим span.

       Пара «число + единица» стоит по центру плитки — как одна надпись.
       Поделить плитку пополам между полем и подписью нельзя: по центру
       оказывался бы стык, а не середина надписи, и «1,00 шт» заметно
       уезжало влево (у числа половина шире, чем у «шт»). Поэтому поле
       подгоняем под ширину значения (fitQtyInput), а центрирует пару CSS
       автоотступами у кнопок «−» и «+».

       Название единицы даёт переключатель «шт / м² / п.м» этой же карточки:
       у активной кнопки лежит data-unit-name (его ставит maxyss:measure_unit).
       Переключателя нет у товара с одной единицей — тогда берём приписку
       к цене, «₽/шт» в .price_measure. Искать строго внутри карточки: свой
       .price_measure есть у каждой из них, по документу попадётся чужой.
       ------------------------------------------------------------------ */
    function cardUnitName(card) {
        var active = card.querySelector('.measure-unit-block .measure-unit-active');
        var name = active && active.getAttribute('data-unit-name');
        if (name) return name.trim();

        var measure = card.querySelector('.price_measure');
        return measure ? (measure.textContent || '').replace(/[\s\/]/g, '') : '';
    }

    /* Ширина поля по содержимому. Своей ширины «по значению» у <input> нет
       (`width: auto` — это дефолтные ~20 символов), а без неё пару не
       центрировать. Меряем зеркальным span'ом тем же шрифтом; результат
       кэшируем на самом поле, чтобы не мерить на каждый тик наблюдателя. */
    var qtyRuler = null;

    function fitQtyInput(input) {
        var val = String(input.value == null ? '' : input.value);
        var cs = getComputedStyle(input);
        /* В ключ входит и шрифт: на телефоне у поля свой размер, и при смене
           ширины окна ту же величину нужно померить заново. */
        var key = val + '|' + cs.fontSize + '|' + cs.fontWeight + '|' + cs.fontFamily;
        if (input.__ndFitKey === key) return;

        if (!qtyRuler) {
            qtyRuler = document.createElement('span');
            qtyRuler.style.cssText = 'position:absolute;left:-9999px;top:-9999px;' +
                'white-space:pre;visibility:hidden;pointer-events:none';
            document.body.appendChild(qtyRuler);
        }
        qtyRuler.style.font = cs.font || (cs.fontWeight + ' ' + cs.fontSize + ' ' + cs.fontFamily);
        qtyRuler.style.letterSpacing = cs.letterSpacing;
        qtyRuler.textContent = val;

        input.__ndFitKey = key;
        /* +1px — на округление подпиксельной ширины, иначе последний знак
           изредка срезается */
        input.style.width = (Math.ceil(qtyRuler.getBoundingClientRect().width) + 1) + 'px';
    }

    /* «1,00 шт» в одной карточке и «1 шт» в соседней: количество печатают два
       разных счётчика. Компонент единиц гонит значение через toFixed(2), а
       штатный счётчик темы отдаёт целое как есть; у товаров без единиц
       компонента нет — отсюда и разнобой (Ирина, 19 августа 2026).
       Хвост из нулей снимаем, дробные значения (0,45 м²) не трогаем. Значение
       компонент читает через parseFloat, так что «1» ему равно «1.00»; события
       не шлём — пересчитывать нечего. Запятую вместо точки рисует сам браузер:
       поле type=number показывает значение по локали. */
    function trimQty(input) {
        var raw = String(input.value == null ? '' : input.value);
        if (!/^-?\d+(?:[.,]\d+)?$/.test(raw)) return;

        var num = parseFloat(raw.replace(',', '.'));
        if (!isFinite(num) || num !== Math.round(num)) return;

        var whole = String(Math.round(num));
        if (raw !== whole) input.value = whole;
    }

    function syncQtyUnit(card) {
        try {
            var name = cardUnitName(card);
            /* Счётчиков в карточке два — штатный .counter_block темы и
               .measure-block компонента единиц. Видно всегда один, но какой
               именно — решает компонент, поэтому подписываем оба. */
            [].forEach.call(card.querySelectorAll('.counter_wrapp .measure-block, .counter_wrapp .counter_block'), function (box) {
                var input = box.querySelector('input');
                if (!input) return;

                trimQty(input);

                var unit = box.querySelector('.nd-qty-unit');
                if (!name) {
                    if (unit) unit.parentNode.removeChild(unit);
                    input.style.width = '';
                    input.__ndFitKey = null;
                    return;
                }
                if (!unit) {
                    unit = document.createElement('span');
                    unit.className = 'nd-qty-unit';
                    input.parentNode.insertBefore(unit, input.nextSibling);
                }
                /* Клик по «м²» ставит курсор в поле: само поле шириной ровно
                   под значение, и попасть в него мимо подписи легко. Вешаем
                   один раз на span — syncQtyUnit зовётся на каждый тик
                   наблюдателя. */
                if (!unit.__ndFocusBound) {
                    unit.__ndFocusBound = 1;
                    unit.addEventListener('click', function () {
                        try {
                            input.focus();
                            input.select();
                        } catch (e) { }
                    });
                }
                /* только при реальном изменении: правка текста будит
                   MutationObserver карточки, а он зовёт syncState обратно */
                if (unit.textContent !== name) unit.textContent = name;
                fitQtyInput(input);
            });
        } catch (e) { }
    }

    /* Единица по умолчанию не подсвечена. Модуль единиц сначала помечает
       базовую, а потом, если у товара задано «показывать в единице»
       (BASE_KOEF), снимает пометку со всех и ищет чип с этим ID. У базового
       чипа ID нет, поэтому когда «показывать» указывает на саму базовую
       единицу (у винтов EasyDecking — «уп.»), не подсвечен ни один, хотя цена
       уже в базовой: «260 ₽/уп.» (Ирина, 15 сентября 2026, страница бренда).
       Тот же приём, что на детальной (syncMeasureActive в newdesign-element.js):
       ставим класс, только когда активной нет вовсе, — выбор посетителя
       не перебиваем, и наблюдатель на повторном вызове ничего не меняет. */
    function syncMeasureActive(card) {
        var box = card.querySelector('.measure-unit-block');
        if (!box || box.querySelector('.measure-unit-active')) return;
        var base = box.querySelector('.measure-unit[data-unit="1"]') || box.querySelector('.measure-unit');
        if (base) base.classList.add('measure-unit-active');
    }

    /* ---------------------------------------------------------------------
       Текст и состояния — без переносов DOM (иначе ломаются клики)
       ------------------------------------------------------------------ */
    function syncState(card) {
        try {
            syncMeasureActive(card);

            var price = card.querySelector('.cost.prices');
            if (price) rublesToSign(price);

            var tsum = card.querySelector('.total_summ');
            if (tsum) rublesToSign(tsum);

            updateOldPrice(card);
            updateTotal(card);
            updateVideo(card);
            syncQtyUnit(card);
            syncStoreBadges(card);

            var cw = card.querySelector('.counter_wrapp'),
                ic = card.querySelector('.in-cart'),
                tc = card.querySelector('.to-cart');

            if (cw && (ic || tc)) {
                cw.classList.toggle('nd-incart', isInBasket(currentItemId(card, tc, ic)));
            }
        } catch (e) { }
    }

    /* Плашка склада без числа («Москва: ») — остатка по городу нет, но пустую
       подпись оставлять нельзя: пишем «уточнить» (Ирина, 07.12.2026). */
    function syncStoreBadges(card) {
        [].forEach.call(card.querySelectorAll('.store-badge'), function (b) {
            var text = b.textContent || '';
            if (/:\s*$/.test(text)) b.textContent = text.replace(/:\s*$/, ': уточнить');
        });
    }

    /* ---------------------------------------------------------------------
       «В корзине»: чей это оффер и лежит ли он в корзине

       Состояние определяем ПО ДАННЫМ КОРЗИНЫ, а не по тому, что сейчас видно.
       Раньше смотрели на вычисленный display у .in-cart — и состояние
       защёлкивалось навсегда: класс .nd-incart сам показывает эту кнопку
       правилом с !important, поэтому следующая же проверка снова видела её
       «показанной». Добавив в корзину одну длину, вернуться к кнопке
       «в корзину» на других длинах было нельзя (Ирина, 4 сентября 2026).
       На детальной странице этого не было: там .nd-incart display не трогает.

       Истина — карта arBasketAspro.BASKET: тема наполняет её на сервере при
       загрузке страницы и обновляет ответом ajax после каждого добавления.
       Ключи — ID торговых предложений, поэтому и спрашиваем про ID текущего
       оффера карточки.
       ------------------------------------------------------------------ */
    function currentItemId(card, tc, ic) {
        var ob = findCardObject(card);
        if (ob && ob.offers && ob.offers[ob.offerNum] && ob.offers[ob.offerNum].ID) {
            return String(ob.offers[ob.offerNum].ID);
        }
        /* Товар без офферов: у него ID стоит на самой кнопке. */
        var el = tc || ic;
        return el ? String(el.getAttribute('data-item') || '') : '';
    }

    function isInBasket(id) {
        if (!id) return false;
        try {
            var map = window.arBasketAspro && window.arBasketAspro.BASKET;
            if (map && typeof map === 'object' && map[id] !== undefined) return true;
        } catch (e) { }
        /* Между кликом и ответом ajax карта ещё старая, а кнопку тема уже
           перерисовала — держим состояние сами, но недолго: если добавление
           не прошло, метка протухнет и карточка вернётся в исходный вид. */
        var t = window.__ndBasket && window.__ndBasket[id];
        return !!t && (Date.now() - t < 10000);
    }

    /* Кнопка «видео». Ссылку на ролик Аспро проставляет только при выборе
       торгового предложения (offers[].PROD_VIDEO); до этого в href лежит адрес
       товара, и fancybox честно пытается загрузить страницу — отсюда «The
       requested content cannot be loaded». Берём адрес сами, а без ролика
       кнопку прячем.
       Rutube переводим на embed-адрес и открываем во фрейме: обычную страницу
       ролика fancybox не распознаёт (YouTube и Vimeo он умеет сам). */
    function updateVideo(card) {
        try {
            var vid = card.querySelector('.colproduct_video');
            if (!vid) return;

            var obj = findCardObject(card);
            var offer = obj && obj.offers && obj.offers[obj.offerNum];
            var url = (offer && offer.PROD_VIDEO) || vid.getAttribute('data-nd-video') || '';

            /* href, оставшийся от Аспро, ссылкой на ролик не считаем */
            if (!/^https?:\/\//i.test(url)) {
                vid.style.display = 'none';
                return;
            }

            /* закрытые ролики — /video/private/<id>/, ключ доступа (?p=) несём в плеер */
            var rutube = /rutube\.ru\/(?:video|play\/embed|shorts)\/(?:private\/)?([0-9a-f]+)/i.exec(url);
            if (rutube) {
                var rutubeKey = /[?&]p=([\w-]+)/.exec(url);
                url = 'https://rutube.ru/play/embed/' + rutube[1] + (rutubeKey ? '/?p=' + rutubeKey[1] : '');
                vid.setAttribute('data-type', 'iframe');
            } else if (!/youtu|vimeo/i.test(url)) {
                vid.setAttribute('data-type', 'iframe');
            }

            vid.setAttribute('data-nd-video', url);
            vid.setAttribute('href', url);
            vid.style.display = '';
        } catch (e) { }
    }

    /* Писать в DOM только изменения. За карточкой следит MutationObserver
       (см. run), и любая запись innerHTML — даже того же текста — будила его,
       он через 60 мс звал syncState, тот снова писал… Цикл не кончался:
       на странице раздела 25 карточек переписывали строки цен ~400 раз
       в секунду, пока открыта вкладка (замер 27.09.2026). */
    function setHtml(el, html) {
        if (!el || el.__ndHtml === html) return;
        el.innerHTML = html;
        el.__ndHtml = html;
    }

    function setDisplay(el, value) {
        if (el && el.style.display !== value) el.style.display = value;
    }

    /* Значение строки «Общая стоимость»: как в теме (updateTotalSumm) —
       цена из data-value кнопки корзины × количество в базовых единицах.
       Базовое количество лежит в скрытом штатном счётчике .counter_block,
       его пересчитывает компонент единиц измерения при смене «шт / м² / п.м». */
    function updateTotal(card) {
        try {
            var box = card.querySelector('.nd-total');
            if (!box) return;

            var btn = card.querySelector('.to-cart');
            var qtyInput = card.querySelector('.counter_block input.text') || card.querySelector('.measure-field');
            if (!btn || !qtyInput) {
                setDisplay(box, 'none');
                return;
            }

            var value = parseFloat(btn.getAttribute('data-value'));
            var qty = parseFloat(String(qtyInput.value).replace(',', '.'));
            if (!value || !qty || qty < 0) {
                setDisplay(box, 'none');
                return;
            }

            var sum = value * qty;
            var text;
            try {
                text = BX.Currency.currencyFormat(sum, btn.getAttribute('data-currency') || 'RUB', true).replace(/руб\.?/gi, '₽');
            } catch (e) {
                text = Math.round(sum) + ' ₽';
            }
            setHtml(box.querySelector('.nd-total__value'), text);
            setDisplay(box, '');
        } catch (e) { }
    }

    /* Строка «старая цена + скидка». Данных о базовой цене в разметке нет —
       берём их из объекта JCCatalogSection карточки (offers[].ITEM_PRICES). */
    function updateOldPrice(card) {
        try {
            var row = card.querySelector('.nd-old-row');
            if (!row) return;

            var obj = findCardObject(card);
            var offer = obj && obj.offers && obj.offers[obj.offerNum];
            var prices = offer && offer.ITEM_PRICES && offer.ITEM_PRICES[offer.ITEM_PRICE_SELECTED || 0];
            /* Товар без предложений (кресла, мебель): объекта с ITEM_PRICES нет,
               а тема печатает матрицу цен — .price[data-value] (текущая) и
               .price.discount[data-value] (старая). Старая стояла в строке цены
               вплотную к «₽/шт» (Ирина, 2026-09-22) — берём цифры из разметки
               в ту же строку, что у товаров с предложениями. */
            if (!prices) {
                var pNow = card.querySelector('.cost.prices .price_matrix_wrapper > .price:not(.discount)[data-value]');
                var pOld = card.querySelector('.cost.prices .price_matrix_wrapper > .price.discount[data-value]');
                if (pNow && pOld) {
                    prices = {
                        BASE_PRICE: pOld.getAttribute('data-value'),
                        PRICE: pNow.getAttribute('data-value'),
                        CURRENCY: pOld.getAttribute('data-currency') || 'RUB'
                    };
                }
            }
            /* Карточка со скидкой красит цену в красный (класс nd-has-sale,
               стили — newdesign-catalog.css). Снимаем, если скидка ушла при
               смене длины. */
            var ndWrap = row.closest('.catalog_item_wrapp');
            if (!prices) {
                setDisplay(row, 'none');
                if (ndWrap) ndWrap.classList.remove('nd-has-sale');
                return;
            }

            var base = parseFloat(prices.RATIO_BASE_PRICE || prices.BASE_PRICE || 0);
            var now = parseFloat(prices.RATIO_PRICE || prices.PRICE || 0);
            if (!base || !now || base <= now) {
                setDisplay(row, 'none');
                if (ndWrap) ndWrap.classList.remove('nd-has-sale');
                return;
            }

            var fmt = function (v) {
                try {
                    return BX.Currency.currencyFormat(v, prices.CURRENCY || 'RUB', true).replace(/руб\.?/gi, '₽');
                } catch (e) {
                    return Math.round(v) + ' ₽';
                }
            };
            /* ITEM_PRICES хранит цены в БАЗОВОЙ единице (шт), а цена в карточке
               показана в выбранной покупателем (м², п.м) — без пересчёта старая
               цена и скидка расходились с ней в разы (Ирина, 2026-08-12).
               Коэффициент лежит у активной кнопки переключателя: тем же числом
               компонент единиц умножает и саму цену. */
            var ndKoef = 1;
            var ndActive = card.querySelector('.measure-unit.measure-unit-active');
            if (ndActive) {
                var k = parseFloat(ndActive.getAttribute('data-unit'));
                if (k > 0) ndKoef = k;
            }
            /* Округляем до рубля: после умножения на коэффициент выходят копейки
               (6 233.33), а тема в своей строке показывает целые. */
            setHtml(row.querySelector('.nd-old-row__old'), fmt(Math.round(base * ndKoef)));
            /* «−15%» красной плашкой и «выгода N ₽» — акцию в списке было
               не видно (Ирина, 06.10.2026). Процент — от цен, а не от
               коэффициента единиц: в любой единице он одинаковый. */
            var ndPct = Math.round((base - now) / base * 100);
            setHtml(row.querySelector('.nd-old-row__diff'),
                (ndPct > 0 ? '<span class="nd-old-row__pct">−' + ndPct + '%</span>' : '')
                + '<span class="nd-old-row__gain">выгода ' + fmt(Math.round((base - now) * ndKoef)) + '</span>');
            setDisplay(row, '');
            if (ndWrap) ndWrap.classList.add('nd-has-sale');
        } catch (e) { }
    }

    /* Объект JCCatalogSection карточки: имя переменной — ob + id карточки */
    function findCardObject(card) {
        try {
            var id = card.querySelector('[id^="bx_"][id$="_sku_tree"]') || card.querySelector('.catalog_item[id]');
            var main = card.querySelector('.catalog_item[id]');
            if (!main) return null;
            var ob = window['ob' + main.id];
            return (ob && ob.offers) ? ob : null;
        } catch (e) {
            return null;
        }
    }

    /* ---------------------------------------------------------------------
       Плитка акции — в каждом втором ряду (2, 4, 6…), сторона чередуется:
       первая последней ячейкой ряда, вторая первой, третья снова последней.
       При четырёх колонках это ячейки 8 и 13 — ровно как в макете Figma
       (Ирина, 2026-08-11). Было «через каждые четыре ряда» и всегда справа:
       в разделе с тремя акциями вторая и третья метили в 6-й и 10-й ряд —
       на странице из пяти рядов их нет, обе падали в конец сетки рядом.

       Акции, которым ряда пока не хватило, оставляем в пуле: после «Показать
       ещё» рядов становится больше, placePromo зовётся снова (по nd:appended)
       и ставит их на место. В конец сетки не сваливаем — так и получалась
       пара плиток подряд.

       Число колонок берём у самого грида, поэтому на мобильном (2 колонки)
       плитка встаёт туда же, что и в макете.
       ------------------------------------------------------------------ */
    function placePromo() {
        try {
            var grid = document.querySelector('.nd-catlist .catalog_block');
            if (!grid) return;
            var pool = document.getElementById('nd-promo-pool');
            if (!pool) return;

            var promos = [].slice.call(pool.querySelectorAll('.nd-promo-cell'));
            var placed = [].slice.call(grid.querySelectorAll('.nd-promo-cell'));
            var all = placed.concat(promos);
            if (!all.length) return;

            var cols = 1;
            try {
                cols = getComputedStyle(grid).gridTemplateColumns.split(' ').filter(Boolean).length || 1;
            } catch (e) { }
            if (grid.__ndCols === cols && !promos.length) return;
            grid.__ndCols = cols;

            /* Товары в текущем порядке. Считаем только ячейки .item_block:
               между ними лежат <script> компонента единиц измерения, и по
               общему списку детей позиция плитки уезжала вдвое. */
            var items = [].slice.call(grid.children).filter(function (el) {
                return el.classList.contains('item_block') && !el.classList.contains('nd-promo-cell');
            });

            all.forEach(function (promo, i) {
                /* Ряд у i-й плитки — каждый второй: 2, 4, 6… А сторона чередуется:
                   первая стоит ПОСЛЕДНЕЙ ячейкой ряда, следующая — ПЕРВОЙ, и так
                   по очереди (в макете это ячейки 8 и 13 при четырёх колонках). */
                var row = 2 * (i + 1);
                var cell = (i % 2 === 0) ? cols * row : cols * (row - 1) + 1;
                /* Перед i-й плиткой к этому моменту стоит i плиток, поэтому товаров
                   перед ней на i меньше — иначе каждая следующая уезжала на ряд ниже. */
                var itemsBefore = cell - 1 - i;
                var before = items[itemsBefore];
                if (!before) {
                    /* ряда ещё нет — ждём «Показать ещё», пока держим в пуле */
                    if (promo.parentNode !== pool) pool.appendChild(promo);
                    return;
                }
                if (promo.nextElementSibling !== before) grid.insertBefore(promo, before);
            });
        } catch (e) { }
    }

    /* ---------------------------------------------------------------------
       Ссылки на посадочные страницы из описания раздела — в ряд с сортировкой.

       У разных разделов эти ссылки приходят по-разному. Террасная доска
       набирает их блоком «верхние теги» (sprint.editor), и он печатается прямо
       в панели сортировки — .section_tag_top. У заборной доски такого блока
       нет, а ссылки лежат внутри описания раздела отдельным блоком
       .landings_list_inline: серые плашки под H2, а строка с сортировкой
       пустая (Ирина, 19 августа 2026).

       Собрать их на сервере не выходит: описание раздела печатает другой
       компонент и раньше, чем панель сортировки, а выдрать из него один блок
       нечем. Поэтому переносим ссылки на месте и оформляем как обычные чипы —
       дальше их подхватывает collapseTags и сворачивает в один ряд.
       ------------------------------------------------------------------ */
    function adoptLandingTags() {
        try {
            var box = document.querySelector('.nd-catlist-sort__tags .section_tag_top');
            if (!box || box.__ndAdopted) return;
            /* Свои теги у раздела есть — чужие не добавляем. */
            if (box.querySelector('.tag_ank')) return;

            var src = document.querySelector('.landings_list_inline');
            if (!src) return;

            var links = [].slice.call(src.querySelectorAll('.item a[href]'));
            if (!links.length) return;

            box.__ndAdopted = true;
            links.forEach(function (a) {
                var chip = document.createElement('div');
                chip.className = 'tag_ank';
                chip.appendChild(a);
                box.appendChild(chip);
            });
            src.style.display = 'none';
        } catch (e) { }
    }

    /* ---------------------------------------------------------------------
       Линейка опор в плитке (.nd-tline): не больше двух рядов, остальное —
       под кнопкой «ещё N» (Ирина, 14.10.2026: 11 высот занимали полкарточки).
       Текущая высота всегда видна: если она дальше второго ряда, видимое
       окно сдвигается к ней. Ссылки скрытых высот остаются в разметке.
       ------------------------------------------------------------------ */
    var TLINE_ROWS = 2;

    function collapseLine(box) {
        if (box.classList.contains('is-expanded')) return;
        var W = box.clientWidth;
        /* Считаем один раз на ширину: прежний вариант на каждую кнопку менял
           display и тут же читал offsetTop — браузер перекладывал страницу
           сотни раз, на телефоне это 12 с процессора и «кнопка долго думает». */
        if (!W || box.__ndW === W) return;
        var items = [].slice.call(box.querySelectorAll('.nd-tline__item:not(.nd-tline__more)'));
        if (items.length < 2) { box.classList.add('is-measured'); box.__ndW = W; return; }
        var more = box.querySelector('.nd-tline__more');
        if (!more) {
            more = document.createElement('button');
            more.type = 'button';
            more.className = 'nd-tline__item nd-tline__more';
            box.appendChild(more);
        }
        // замер — одним проходом: всё видно, «ещё» с самым длинным текстом
        items.forEach(function (el) { el.style.display = ''; });
        more.style.display = '';
        more.textContent = 'ещё ' + items.length;
        var widths = items.map(function (el) { return el.offsetWidth; });
        var moreW = more.offsetWidth;
        var GAP = 3;
        box.__ndW = W;
        box.classList.add('is-measured');

        // сколько высот с позиции start влезает в TLINE_ROWS рядов (с кнопкой «ещё» или без)
        function count(start, withMore) {
            var row = 0, x = 0, n = 0;
            for (var i = start; i < widths.length; i++) {
                var nx = x ? x + GAP + widths[i] : widths[i];
                if (nx > W) { row++; nx = widths[i]; if (row >= TLINE_ROWS) break; }
                x = nx; n++;
            }
            if (!withMore) return n;
            // кнопке «ещё» нужно место в последнем ряду — убираем высоты, пока не влезет
            while (n > 0) {
                row = 0; x = 0;
                for (var j = start; j < start + n; j++) {
                    var px = x ? x + GAP + widths[j] : widths[j];
                    if (px > W) { row++; px = widths[j]; }
                    x = px;
                }
                var mx = x ? x + GAP + moreW : moreW;
                if (mx > W) { row++; }
                if (row < TLINE_ROWS) break;
                n--;
            }
            return n;
        }

        var show = items.map(function () { return true; });
        if (count(0, false) < items.length) {
            var cur = 0;
            items.forEach(function (el, i) { if (el.classList.contains('is-current')) cur = i; });
            var start = 0, n = count(0, true);
            // окно сдвигаем, пока текущая высота не попадёт в видимые
            while (start + n <= cur && start < cur) { start++; n = count(start, true); }
            show = items.map(function (el, i) { return i >= start && i < start + n; });
            more.textContent = 'ещё ' + (items.length - n);
        }
        var hidden = 0;
        items.forEach(function (el, i) { el.style.display = show[i] ? '' : 'none'; if (!show[i]) hidden++; });
        more.style.display = hidden ? '' : 'none';
    }

    /* Клик ловим на документе: кнопка срабатывает, даже если плитку в этот
       момент перестраивают (14.10.2026: «кнопка ещё тупит»). */
    document.addEventListener('click', function (e) {
        if (!e.target.closest) return;
        var box = e.target.closest('.nd-tline');
        if (!box) return;
        var more = e.target.closest('.nd-tline__more');
        if (!more) {
            /* Второй клик подряд по «ещё» приходился уже на ссылку высоты, ставшую
               на место кнопки, и уводил на другой товар (14.10.2026) — полсекунды
               после раскрытия/сворачивания ссылки в этом ряду не срабатывают. */
            if (box.__ndToggledAt && Date.now() - box.__ndToggledAt < 500) e.preventDefault();
            return;
        }
        e.preventDefault();
        box.__ndToggledAt = Date.now();
        if (box.classList.contains('is-expanded')) {
            box.classList.remove('is-expanded');
            box.__ndW = 0;
            collapseLine(box);
            return;
        }
        box.classList.add('is-expanded');
        [].forEach.call(box.querySelectorAll('.nd-tline__item'), function (el) { el.style.display = ''; });
        more.textContent = 'свернуть';
        box.appendChild(more);
    }, true);

    function collapseLines() {
        try {
            [].forEach.call(document.querySelectorAll('.nd-tline'), collapseLine);
        } catch (e) { }
    }

    /* ---------------------------------------------------------------------
       Чипы тегов: в макете они свёрнуты в один ряд, остальные прячет «…»
       ------------------------------------------------------------------ */
    function collapseTags() {
        adoptLandingTags();
        try {
            var box = document.querySelector('.nd-catlist-sort__tags .section_tag_top');
            if (!box) return;
            /* Группы «Распродажи» на странице акции не сворачиваем: у остальных акций
               вкладки переносятся на новую строку (на телефоне — прокрутка).
               (Ирина, 25.11.2026: «сделай внешний вид как на остальных акциях».) */
            if (box.classList.contains('nd-promo-groups')) return;
            /* Список уже раскрыт посетителем — повторный пересчёт (он идёт при resize
               и после ajax-обновления списка) не должен сворачивать его обратно
               (Ирина, 23.09.2026: «нажимаем ещё — открываются и сразу прячутся»). */
            if (box.classList.contains('nd-tags-open')) return;

            var chips = [].slice.call(box.querySelectorAll('.tag_ank'));
            if (!chips.length) return;

            /* На телефоне показываем три строки: раньше в одну строку не влезал
               ни один длинный тег и посетитель видел только «…» (Ирина, 23.09.2026).
               На компьютере по макету по-прежнему одна строка. */
            var isMob = window.matchMedia && window.matchMedia('(max-width: 767px)').matches;
            var rows = isMob ? 3 : 1;

            /* Группы «Распродажи» (include/sale_groups_newdesign.php): на компьютере их мало –
               показываем все; на телефоне сворачиваем в две строки (Ирина, 16.11.2026). */
            var isSale = box.classList.contains('nd-sale-groups');
            if (isSale && !isMob) {
                var extra = box.querySelector('.nd-catlist-sort__more');
                if (extra) extra.remove();
                chips.forEach(function (c) { c.classList.remove('nd-tag-hidden'); });
                return;
            }
            if (isSale) rows = 2;

            var btn = box.querySelector('.nd-catlist-sort__more');
            if (!btn) {
                btn = document.createElement('span');
                btn.className = 'nd-catlist-sort__more';
                btn.addEventListener('click', function () {
                    if (box.classList.contains('nd-tags-open')) {
                        box.classList.remove('nd-tags-open');
                        collapseTags();                 // свернуть обратно
                    } else {
                        box.classList.add('nd-tags-open');
                        chips.forEach(function (c) { c.classList.remove('nd-tag-hidden'); });
                        btn.textContent = 'Свернуть';
                        btn.title = 'Свернуть список';
                    }
                });
                box.appendChild(btn);
            }

            /* Считаем по фактическому положению: сколько чипов укладывается
               в разрешённые строки. Кнопке оставляем место в последней строке. */
            box.classList.remove('nd-tags-open');
            chips.forEach(function (c) { c.classList.remove('nd-tag-hidden'); });
            btn.textContent = '…';
            btn.style.display = 'none';                 // не мешает измерению строк
            var top0 = chips[0].getBoundingClientRect().top;
            var rowTops = [];
            var cut = -1;
            for (var i = 0; i < chips.length; i++) {
                var t = chips[i].getBoundingClientRect().top;
                if (!rowTops.length || t > rowTops[rowTops.length - 1] + 2) rowTops.push(t);
                if (rowTops.length > rows) { cut = i; break; }
            }
            btn.style.display = '';
            if (cut < 0) {
                btn.remove();
                return;
            }
            btn.textContent = 'Ещё ' + (chips.length - cut);
            btn.title = 'Показать все теги';
            for (var j = cut; j < chips.length; j++) chips[j].classList.add('nd-tag-hidden');

            /* Кнопка не должна перескакивать на следующую строку: если перескочила,
               прячем ещё один чип. */
            for (var g = 0; g < chips.length && cut > 1; g++) {
                var last = chips[cut - 1].getBoundingClientRect();
                if (btn.getBoundingClientRect().top <= last.top + 2) break;
                cut--;
                chips[cut].classList.add('nd-tag-hidden');
                btn.textContent = 'Ещё ' + (chips.length - cut);
            }

            /* Выбранный чип (группа распродажи) под «Ещё» не прячем: показываем его вместо
               последнего видимого, и снова следим, чтобы кнопка не уехала на новую строку. */
            var act = -1;
            chips.forEach(function (c, k) { if (c.querySelector('a.active')) act = k; });
            if (act >= cut && cut > 1) {
                chips[act].classList.remove('nd-tag-hidden');
                var vis = function () { return chips.filter(function (c) { return !c.classList.contains('nd-tag-hidden'); }); };
                for (var h = cut - 1; h > 0; h--) {
                    chips[h].classList.add('nd-tag-hidden');
                    btn.textContent = 'Ещё ' + (chips.length - vis().length);
                    var lastVis = chips[act].getBoundingClientRect();
                    if (btn.getBoundingClientRect().top <= lastVis.top + 2) break;
                }
            }
        } catch (e) { }
    }
    /* Сворачивание чипов нужно и блоку групп «Распродажи» на странице акции, а он
       живёт в другой IIFE (ниже) — отдаём функцию наружу, чтобы не дублировать
       измерение строк (Ирина, 25.11.2026). */
    window.ndCollapseTags = collapseTags;

    /* ---------------------------------------------------------------------
       Сортировка — выпадающий список
       ------------------------------------------------------------------ */
    function initSort() {
        var sel = document.querySelector('.nd-catlist-sort__select');
        if (!sel || sel.__ndBound) return;
        sel.__ndBound = 1;
        var cur = sel.querySelector('.nd-catlist-sort__current');
        if (!cur) return;
        /* На телефоне вместо выпадашки — шторка снизу. Переносим её в body:
           внутри списка её перекрыл бы контекст наложения .wraps. */
        var sheet = sel.parentNode.querySelector('.nd-sortsheet');
        if (sheet) {
            /* список перерисовали аяксом — старая шторка в body уже не нужна */
            [].forEach.call(document.querySelectorAll('body > .nd-sortsheet'), function (s) { s.remove(); });
            document.body.appendChild(sheet);
        }
        var mobile = window.matchMedia ? window.matchMedia('(max-width: 767px)') : null;

        /* В шторке выбор пункта только отмечает кружок, переход — по «Применить»
           (Ирина, 23.09.2026): раньше касание сразу уводило на другую страницу,
           и было непонятно, что выбралось. Кнопку показываем только при JS. */
        if (sheet) {
            var apply = sheet.querySelector('[data-nd-sort-apply]');
            var opts = [].slice.call(sheet.querySelectorAll('.nd-sortsheet__opt'));
            if (apply && opts.length) {
                apply.hidden = false;
                var chosen = sheet.querySelector('.nd-sortsheet__opt.current') || opts[0];
                opts.forEach(function (o) {
                    o.addEventListener('click', function (e) {
                        e.preventDefault();
                        chosen = o;
                        opts.forEach(function (x) { x.classList.toggle('current', x === o); });
                    });
                });
                apply.addEventListener('click', function () {
                    var href = chosen && chosen.getAttribute('href');
                    if (href) window.location.href = href;
                });
            }
        }

        function closeSheet() {
            if (!sheet || sheet.hidden) return;
            sheet.hidden = true;
            document.body.classList.remove('nd-sheet-open');
        }
        cur.addEventListener('click', function (e) {
            e.stopPropagation();
            if (sheet && mobile && mobile.matches) {
                sheet.hidden = false;
                document.body.classList.add('nd-sheet-open');
                return;
            }
            sel.classList.toggle('opened');
        });
        document.addEventListener('click', function (e) {
            sel.classList.remove('opened');
            if (e.target.closest && e.target.closest('[data-nd-sort-close]')) {
                e.preventDefault();
                closeSheet();
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeSheet();
        });
        /* повернули телефон или раздвинули окно — шторку не оставляем */
        if (mobile && mobile.addEventListener) mobile.addEventListener('change', function (m) {
            if (!m.matches) closeSheet();
        });

        /* «Фильтры» на мобильном — штатный триггер темы лежит отдельным блоком
           над списком, а по макету кнопка стоит в строке сортировки */
        var fbtn = document.querySelector('[data-nd-filter-opener]');
        var opener = document.querySelector('.adaptive_filter .filter_opener');
        if (fbtn && opener) {
            fbtn.addEventListener('click', function (e) {
                e.preventDefault();
                opener.click();
            });
        } else if (fbtn) {
            fbtn.style.display = 'none';
        }
    }

    /* ------------------------------------------------------------------ */
    function run() {
        if (!window.__ndClickBound) {
            window.__ndClickBound = 1;
            window.__ndBasket = window.__ndBasket || {};
            /* Время клика, а не просто флаг: метка нужна лишь до обновления
               arBasketAspro.BASKET, дальше решает она (см. isInBasket). */
            document.addEventListener('click', function (e) {
                var t = e.target && e.target.closest && e.target.closest('.to-cart');
                if (!t) return;
                var id = t.getAttribute('data-item');
                if (id) window.__ndBasket[id] = Date.now();
            }, true);
        }

        patchOfferCurrency();
        initSort();
        collapseTags();
        placePromo();

        [].forEach.call(document.querySelectorAll('.nd-catlist .catalog_item_wrapp.item'), function (card) {
            /* аварийный предел: если компонент единиц вообще не отработает,
               карточку всё равно показываем (скелетон снимается по таймеру) */
            if (!card.__ndSkelT) {
                card.__ndSkelT = setTimeout(function () { card.classList.add(READY); }, 15000);
            }
            arrangeCard(card);
            ensureStoresTrigger(card);
            syncState(card);

            if (!card.__ndObs) {
                card.__ndObs = true;
                try {
                    new MutationObserver(function () {
                        if (card.__ndT) return;
                        card.__ndT = setTimeout(function () {
                            card.__ndT = 0;
                            /* РµРґРёРЅРёС†С‹ РјРѕРіСѓС‚ РїРѕСЏРІРёС‚СЊСЃСЏ РїРѕР·Р¶Рµ РіРѕС‚РѕРІРЅРѕСЃС‚Рё РєР°СЂС‚РѕС‡РєРё: РЅР° РґРµСЃРєС‚РѕРїРµ РёС…
                               РЅР°РґРѕ РїРµСЂРµРЅРµСЃС‚Рё РІ СЃС‚СЂРѕРєСѓ С†РµРЅС‹, РёРЅР°С‡Рµ РѕРЅРё РїР°РґР°СЋС‚ РїРѕРґ С†РµРЅСѓ */
                            var ndUnits = card.querySelector('.measure-unit-block');
                            var ndMisplaced = !!ndUnits && !isMobile() && !ndUnits.closest('.nd-price-row');
                            if (!card.classList.contains(READY) || ndMisplaced) arrangeCard(card);
                            syncState(card);
                        }, 60);
                    }).observe(card, {
                        childList: true, subtree: true, characterData: true,
                        attributes: true, attributeFilter: ['style', 'class']
                    });
                } catch (e) { }
            }
        });
        collapseLines();
    }

    if (document.readyState !== 'loading') run();
    else document.addEventListener('DOMContentLoaded', run);

    setTimeout(run, 150);
    setTimeout(run, 350);
    setTimeout(run, 600);
    setTimeout(run, 1400);
    setTimeout(run, 2600);
    setTimeout(run, 4200);
    setTimeout(run, 6000);

    /* При смене ширины карточку надо пересобрать: единицы измерения на
       мобильном стоят под длинами, на десктопе — в строке цены. */
    window.addEventListener('resize', function () {
        if (window.__ndRz) return;
        window.__ndRz = setTimeout(function () {
            window.__ndRz = 0;
            var mob = isMobile();
            if (window.__ndMob !== mob) {
                window.__ndMob = mob;
                run();
            } else {
                placePromo();
                collapseTags();
                collapseLines();
            }
        }, 200);
    });

    /* список перерисовывается ajax'ом (фильтр, «показать ещё») */
    if (window.BX && BX.addCustomEvent) {
        BX.addCustomEvent('onAjaxSuccess', function () { setTimeout(run, 100); });
    }

    /* Догруженные «Показать ещё» карточки приходят через DOMParser + importNode,
       а такие <script> браузер не выполняет: у карточки не появились бы ни
       JCCatalogSection (смена длины и цены), ни единицы измерения. Пересоздаём
       их — новый узел выполняется при вставке. */
    function runAppendedScripts() {
        try {
            var grid = document.querySelector('.nd-catlist .catalog_block');
            if (!grid) return;
            [].forEach.call(grid.querySelectorAll('script:not([data-nd-run])'), function (old) {
                old.setAttribute('data-nd-run', '1');
                var s = document.createElement('script');
                if (old.src) s.src = old.src; else s.textContent = old.textContent;
                old.parentNode.replaceChild(s, old);
                s.setAttribute('data-nd-run', '1');
            });
        } catch (e) { }
    }

    /* серверные скрипты первой страницы уже отработали — помечаем, чтобы не гонять их снова */
    function markInitialScripts() {
        try {
            var grid = document.querySelector('.nd-catlist .catalog_block');
            if (!grid) return;
            [].forEach.call(grid.querySelectorAll('script'), function (s) {
                s.setAttribute('data-nd-run', '1');
            });
        } catch (e) { }
    }


    /* ---------------------------------------------------------------------
       «С этим товаром покупают» — лента вместо сетки.

       Разметку блока печатает catalog.element/main6/component_epilog.php,
       карточки — тот же шаблон списка, поэтому здесь только стрелки и
       счётчик. Листаем на видимую страницу (ширину ленты), и счётчик тоже
       страничный: «какая страница из скольких», как в блоке «Проекты
       с товаром» (news.list/list_projects_product_newdesign/script.js).
       ------------------------------------------------------------------ */
    function pad2(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function initRelated(box) {
        if (box.ndRelatedReady) return;
        var track = box.querySelector('.catalog_block');
        if (!track) return;
        var items = track.querySelectorAll('.item_block');
        if (!items.length) return;

        box.ndRelatedReady = true;

        var counter = box.querySelector('.nd-related__counter');
        var prev = box.querySelector('.nd-related__arrow--prev');
        var next = box.querySelector('.nd-related__arrow--next');

        /* Страниц столько, сколько экранов в ленте. Скрытые карточки
           (в корзине лента подрезается, когда товар убирают из заказа)
           из потока выпадают, поэтому считать их отдельно не нужно —
           scrollWidth уже про оставшиеся. */
        function state() {
            var w = track.clientWidth || 1;
            /* Хвост в несколько пикселей (отступы, дробная ширина карточек) —
               не страница: иначе при ровно двух экранах товаров счётчик писал
               «/03», а третий шаг сдвигал ленту на 2–10px (15.10.2026). */
            var total = Math.max(1, Math.ceil((track.scrollWidth - 16) / w));
            /* Конец ленты ловим с запасом в 1px: при дробной ширине карточки
               scrollLeft не дотягивает до scrollWidth - clientWidth. */
            var atEnd = track.scrollLeft >= track.scrollWidth - w - 1;
            return {
                w: w,
                total: total,
                atStart: track.scrollLeft <= 1,
                atEnd: atEnd,
                /* Последняя страница почти всегда неполная — лента упирается
                   в край раньше, чем пройдёт целый экран, и по scrollLeft
                   номер выходил бы на единицу меньше. */
                current: atEnd ? total : Math.min(total, Math.floor(track.scrollLeft / w) + 1)
            };
        }

        function sync() {
            var s = state();
            if (counter) counter.textContent = pad2(s.current) + '/' + pad2(s.total);
            if (prev) prev.disabled = s.atStart;
            if (next) next.disabled = s.atEnd;
            box.classList.toggle('is-static', s.total <= 1);
        }

        function page(dir) {
            /* Прыгаем на номер страницы, а не сдвигаем ленту на экран:
               на последней странице лента стоит впритык к краю, и сдвиг
               назад промахивался мимо начала предыдущей. */
            var s = state();
            var target = Math.min(s.total, Math.max(1, s.current + dir));
            track.scrollLeft = Math.min((target - 1) * s.w, track.scrollWidth - s.w);
            /* scroll-behavior:smooth — событие scroll придёт позже, но
               счётчик обновляем и сразу, чтобы стрелка не мигала. */
            setTimeout(sync, 350);
        }

        if (prev) prev.addEventListener('click', function () { page(-1); });
        if (next) next.addEventListener('click', function () { page(1); });
        track.addEventListener('scroll', sync, { passive: true });
        window.addEventListener('resize', sync);
        sync();
    }

    /* ------------------------------------------------------------------
       На телефоне лента «С этим товаром покупают» — не карусель, а список
       2×2 с кнопкой «Показать ещё» (Ирина, 2 сентября 2026). Карточки уже
       все в разметке, догружать нечего: показываем первую порцию, лишние
       помечаем классом, по кнопке открываем следующие четыре.

       Пересчитываем и на смену ширины: с телефона на планшет лента снова
       становится каруселью, и спрятанные карточки надо вернуть.
       ------------------------------------------------------------------ */
    var RELATED_STEP = 4;

    function initRelatedList(box) {
        var track = box.querySelector('.catalog_block');
        var more = box.querySelector('.nd-related__more');
        if (!track || !more) return;

        var items = track.querySelectorAll('.item_block');
        if (!items.length) return;

        var isMobile = window.matchMedia('(max-width: 767px)').matches;

        if (!isMobile) {
            Array.prototype.forEach.call(items, function (el) {
                el.classList.remove('nd-related-hidden');
            });
            more.hidden = true;
            box.ndRelatedShown = 0;
            return;
        }

        /* Сколько уже открыто, помним на узле: при ресайзе внутри телефона
           порция не должна схлопываться обратно к четырём. */
        var shown = box.ndRelatedShown || RELATED_STEP;
        box.ndRelatedShown = shown;

        function apply() {
            Array.prototype.forEach.call(items, function (el, i) {
                el.classList.toggle('nd-related-hidden', i >= box.ndRelatedShown);
            });
            more.hidden = box.ndRelatedShown >= items.length;
        }

        if (!box.ndRelatedMoreBound) {
            box.ndRelatedMoreBound = true;
            more.addEventListener('click', function () {
                box.ndRelatedShown += RELATED_STEP;
                apply();
            });
        }

        apply();
    }

    /* Лента из блока редактора (вариант «Каталог товаров — слайдер»): своего
       заголовка у неё нет, его ставят отдельным блоком «Заголовок» прямо
       перед ней. По макету заголовок стоит в одной строке со стрелками —
       переносим его в шапку ленты. Служебные теги между ними (шаблон списка
       печатает перед сеткой свой <style>) пропускаем. */
    function pullEditorTitle(box) {
        if (box.ndTitleDone || !box.classList.contains('nd-related--editor')) return;
        box.ndTitleDone = true;
        var head = box.querySelector('.nd-related__head');
        var el = box.previousElementSibling;
        while (el && /^(STYLE|SCRIPT|LINK|BR)$/.test(el.tagName)) el = el.previousElementSibling;
        if (head && el && /^H[1-4]$/.test(el.tagName)) {
            el.classList.add('nd-related__title');
            head.insertBefore(el, head.firstChild);
        }
    }

    function initAllRelated() {
        Array.prototype.forEach.call(document.querySelectorAll('.nd-related'), function (box) {
            pullEditorTitle(box);
            initRelated(box);
            initRelatedList(box);
        });
    }

    var relatedRz;
    window.addEventListener('resize', function () {
        clearTimeout(relatedRz);
        relatedRz = setTimeout(function () {
            Array.prototype.forEach.call(document.querySelectorAll('.nd-related'), initRelatedList);
        }, 150);
    });

    if (document.readyState !== 'loading') initAllRelated();
    else document.addEventListener('DOMContentLoaded', initAllRelated);
    /* Блок приезжает отложенным component_epilog'ом — переспрашиваем. */
    setTimeout(initAllRelated, 800);
    setTimeout(initAllRelated, 2000);

    if (document.readyState !== 'loading') markInitialScripts();
    else document.addEventListener('DOMContentLoaded', markInitialScripts);

    document.addEventListener('nd:appended', function () {
        runAppendedScripts();
        setTimeout(run, 100);
        setTimeout(run, 900);
        setTimeout(run, 2000);
    });
})();

/* Страница бренда: «Показать ещё» в разделе.

   Раздел показывает первые несколько карточек, остальное лежит за кнопкой:
   у Millargo 295 товаров, и вся сетка с полным JS карточек весит под два
   мегабайта. Ответ /local/ajax/brand_products.php — голые карточки вместе со
   своими <script>, которые считают цены, размеры и остатки. Скрипты, попавшие
   в документ через innerHTML, браузер не выполняет, поэтому пересоздаём их
   узлами; дальше nd:appended — на него подписан пересчёт цен и раскладка
   карточки выше в этом же файле. */
(function () {
    'use strict';


    /* Подпись кнопки после догрузки — та же, что печатает шаблон списка. */
    function goodsWord(n) {
        var last = n % 10, two = n % 100;
        if (last === 1 && two !== 11) return 'товар';
        if (last >= 2 && last <= 4 && (two < 12 || two > 14)) return 'товара';
        return 'товаров';
    }

    /* Пересоздаём <script> уже после вставки в документ: сработает он только
       на месте, в живом дереве. data-nd-run — метка для runAppendedScripts(),
       чтобы тот не запустил их по второму разу. */
    function runScripts(nodes) {
        nodes.forEach(function (node) {
            if (node.nodeType !== 1) return;
            var scripts = node.tagName === 'SCRIPT' ? [node] : [].slice.call(node.querySelectorAll('script'));
            scripts.forEach(function (old) {
                /* Внешний скрипт, который уже стоит на странице (капча Яндекса
                   приходит с каждым разделом), второй раз не грузим. */
                if (old.src && [].some.call(document.scripts, function (s) {
                    return s !== old && s.src === old.src;
                })) {
                    old.parentNode.removeChild(old);
                    return;
                }
                var fresh = document.createElement('script');
                if (old.src) fresh.src = old.src;
                else fresh.textContent = old.textContent;
                fresh.setAttribute('data-nd-run', '1');
                old.parentNode.replaceChild(fresh, old);
            });
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-nd-brand-more]') : null;
        if (btn) loadMore(btn);
    });

    /* Догрузить порцию раздела по кнопке. Возвращает обещание (или null, если
       грузить нечего) — по нему очередь ленивых разделов берёт следующий. */
    function loadMore(btn) {
        // блокировка — на кнопку: раздел не запрашиваем дважды
        if (btn.classList.contains('is-loading')) return null;

        var box = btn.closest('.nd-brandsect__more');
        var grid = box ? box.previousElementSibling : null;
        var url = btn.getAttribute('data-url');
        if (!box || !url || !grid || !grid.classList.contains('catalog_block')) return null;

        btn.classList.add('is-loading');
        btn.classList.remove('is-waiting');
        /* ленивый раздел: вместо бледной кнопки «Показать N товаров» — понятная надпись */
        var label = btn.getAttribute('data-label') || btn.textContent;
        if (btn.hasAttribute('data-nd-brand-lazy')) btn.textContent = 'Загружаем товары…';

        return fetch(url, { credentials: 'same-origin' })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(function (html) {
                var holder = document.createElement('div');
                holder.innerHTML = html;
                placePortion(btn, [].slice.call(holder.childNodes));
            })
            .catch(function (err) {
                btn.classList.remove('is-loading');
                btn.textContent = label;
                console.log('brand more: ' + err.message);
            });
    }

    /* Пришедшую порцию карточек — в сетку раздела кнопки btn. */
    function placePortion(btn, added) {
        var box = btn.closest('.nd-brandsect__more');
        var grid = box.previousElementSibling;
        var url = btn.getAttribute('data-url');
        /* Карточки прячем, пока их скрипты не отработали: без них видны
           «Артикул:», нет длин, единиц и счётчика (Ирина, 28.10.2026:
           «при быстром листании — вот что видим»). */
        added.forEach(function (node) {
            if (node.nodeType === 1) node.classList.add('nd-appending');
            grid.appendChild(node);
        });
        runScripts(added);

        /* Метку с остатком печатает шаблон списка. Раздел приходит
           хвостом целиком (остатка нет, кнопка уходит), сплошной
           список бренда — порциями, и кнопка сдвигается на следующую. */
        var next = grid.querySelector('[data-nd-brand-next]');
        var left = next ? parseInt(next.getAttribute('data-left'), 10) || 0 : 0;
        var offset = next ? parseInt(next.getAttribute('data-offset'), 10) || 0 : 0;
        if (next) next.parentNode.removeChild(next);

        /* Ленивый раздел получил первую порцию — дальше кнопка
           работает как обычная: весь остаток раздела разом. */
        if (btn.hasAttribute('data-nd-brand-lazy')) {
            btn.removeAttribute('data-nd-brand-lazy');
            btn.classList.remove('is-waiting');
            url = url.replace(/&limit=1/, '');
        }

        if (left > 0) {
            btn.setAttribute('data-url', url.replace(/([?&]offset=)\d+/, '$1' + offset));
            btn.textContent = 'Показать еще ' + left + ' ' + goodsWord(left);
            btn.classList.remove('is-loading');
        } else {
            box.parentNode.removeChild(box);
        }
        document.dispatchEvent(new CustomEvent('nd:appended'));
        setTimeout(function () {
            added.forEach(function (node) {
                if (node.nodeType === 1) node.classList.remove('nd-appending');
            });
        }, 150);
    }

    /* Первые порции нескольких ленивых разделов бренда — одним запросом
       (local/ajax/brand_products.php?sections=…): десять запросов по разделу
       хостинг ставил в очередь, последний раздел приходил через 3 с после
       разметки (Ирина, 05.11.2026: «так тоже медленно»). Ответ — порции в
       обёртках data-nd-batch="<раздел>". Раздел, которого в ответе нет,
       остаётся ленивым — его возьмёт обычная очередь по одному. */
    function lazyBatch(btns) {
        var ids = btns.map(function (b) {
            return (b.getAttribute('data-url').match(/[?&]section=(\d+)/) || [])[1];
        });
        var url = btns[0].getAttribute('data-url')
            .replace(/&(section|offset|limit)=\d+/g, '') + '&sections=' + ids.join(',');
        btns.forEach(function (b) {
            if (!b.hasAttribute('data-label')) b.setAttribute('data-label', b.textContent);
            b.textContent = 'Загружаем товары…';
            b.classList.add('is-loading');
        });
        var release = function (b) {
            b.classList.remove('is-loading');
            if (b.hasAttribute('data-nd-brand-lazy')) b.textContent = b.getAttribute('data-label');
        };
        return fetch(url, { credentials: 'same-origin' })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(function (html) {
                var holder = document.createElement('div');
                holder.innerHTML = html;
                btns.forEach(function (b, i) {
                    var part = holder.querySelector('[data-nd-batch="' + ids[i] + '"]');
                    if (!part || !b.isConnected) return release(b);
                    placePortion(b, [].slice.call(part.childNodes));
                });
            })
            .catch(function (err) {
                btns.forEach(release);
                console.log('brand batch: ' + err.message);
            })
            .then(function () { lazyNext(); });
    }

    /* Разделы бренда, которые страница не напечатала сразу (LD_EAGER_SECTIONS):
       первую порцию грузим сами.

       Не больше двух разом: хостинг обрабатывает разом около пяти запросов, и
       когда к экрану подъезжали сразу все разделы, последний ждал очереди до
       двух секунд — человек видел заголовок и пустое место под ним (Ирина,
       05.11.2026: «на странице производителя долго подгружается»). Первым
       берём раздел на экране; остальные подгружаем заранее, сверху вниз, сразу
       как готова разметка (ждать load нельзя: картинки и чаты тянут его до
       3–4 с, Ирина: «всё также тормозит»), — к прокрутке они готовы. */
    var LAZY_MAX = 2;
    var lazyWanted = [];
    var lazyBusy = 0;
    var lazyPreload = false;

    function lazyPending(btn) {
        return btn.isConnected && btn.hasAttribute('data-nd-brand-lazy') && !btn.classList.contains('is-loading');
    }

    function lazyPick() {
        lazyWanted = lazyWanted.filter(lazyPending);
        if (lazyWanted.length) {
            /* сначала раздел на экране, потом ниже экрана, а те, что выше, —
               последними, от ближнего: выросший раздел над экраном сдвигает то,
               что человек смотрит */
            var h = window.innerHeight;
            var rank = function (btn) {
                var top = btn.getBoundingClientRect().top;
                if (top >= 0 && top < h) return top;
                if (top >= h) return h + top;
                return 1e7 - top;
            };
            return lazyWanted.slice().sort(function (a, b) { return rank(a) - rank(b); })[0];
        }
        if (!lazyPreload) return null;
        return [].slice.call(document.querySelectorAll('[data-nd-brand-lazy]')).filter(lazyPending)[0] || null;
    }

    function lazyNext() {
        if (lazyBusy >= LAZY_MAX) return;
        var btn = lazyPick();
        if (!btn) return;
        var job = loadMore(btn);
        if (!job) return;
        lazyBusy++;
        lazyNext();
        job.then(function () {
            lazyBusy--;
            // не загрузился — в очередь больше не берём, остаётся кнопка
            if (btn.hasAttribute('data-nd-brand-lazy')) {
                btn.removeAttribute('data-nd-brand-lazy');
                btn.classList.remove('is-waiting');
            }
            // пауза — чтобы между порциями браузер успел нарисовать карточки
            setTimeout(lazyNext, 50);
        });
    }

    /* Раздел нужен сейчас (подъехал к экрану, открыли вкладку акции): вне
       очереди, но в те же два потока. Пока ждёт — та же надпись «Загружаем». */
    function lazyLoad(btn) {
        if (!lazyPending(btn)) return;
        if (lazyWanted.indexOf(btn) < 0) lazyWanted.push(btn);
        if (!btn.hasAttribute('data-label')) btn.setAttribute('data-label', btn.textContent);
        btn.textContent = 'Загружаем товары…';
        btn.classList.add('is-waiting');
        lazyNext();
    }

    function initLazy() {
        var btns = [].slice.call(document.querySelectorAll('[data-nd-brand-lazy]'));
        if (!btns.length) return;
        // initLazy зовётся по DOMContentLoaded — разметка уже есть
        lazyPreload = true;

        /* Разделы бренда — двумя запросами на все сразу: сначала те, что ближе
           к экрану (первая половина), остальные — вторым запросом параллельно. */
        var brand = btns.filter(function (b) {
            return /\/local\/ajax\/brand_products\.php\?/.test(b.getAttribute('data-url') || '');
        });
        if (brand.length > 1) {
            brand.sort(function (a, b) {
                var ta = a.getBoundingClientRect().top, tb = b.getBoundingClientRect().top;
                return (ta < 0 ? 1e7 - ta : ta) - (tb < 0 ? 1e7 - tb : tb);
            });
            var half = Math.ceil(brand.length / 2);
            lazyBatch(brand.slice(0, half));
            lazyBatch(brand.slice(half));
        }
        if (!('IntersectionObserver' in window)) {
            lazyNext();
            return;
        }
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (!en.isIntersecting) return;
                io.unobserve(en.target);
                lazyLoad(en.target);
            });
        }, { rootMargin: '800px 0px' });
        btns.forEach(function (b) { io.observe(b); });
        // наблюдатель отзывается к следующему кадру — тогда видимые разделы уже в очереди первыми
        setTimeout(lazyNext, 100);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initLazy);
    else initLazy();

    /* Вкладки разделов у товаров акции (news.detail/news_newdesign, больше
       10 товаров). Список печатается по разделам: заголовок раздела, сетка,
       кнопка — соседями. Вкладка оставляет видимым свой раздел, заголовок
       прячет (его называет сама вкладка); «Все товары» показывает всё, и
       ленивые разделы грузятся при прокрутке, как у бренда. Скрытый раздел
       IntersectionObserver не видит — его первую порцию грузим по клику. */
    function initPromoTabs() {
        [].slice.call(document.querySelectorAll('[data-nd-promo-tabs]')).forEach(function (bar) {
            var list = bar.parentNode.querySelector('.nd-catlist');
            if (!list) return;
            var groups = [];
            [].slice.call(list.children).forEach(function (node) {
                if (node.classList.contains('nd-brandsect__title')) groups.push({ code: node.id, nodes: [node] });
                else if (groups.length) groups[groups.length - 1].nodes.push(node);
            });
            if (groups.length < 2) return;

            var tabs = [].slice.call(bar.querySelectorAll('[data-nd-promo-tab]'));
            // раздел мог не попасть в список (например, все его товары скрыты) — вкладку убираем
            tabs.forEach(function (tab) {
                var code = tab.getAttribute('data-nd-promo-tab');
                if (code && !groups.some(function (g) { return g.code === code; })) tab.parentNode.removeChild(tab);
            });
            tabs = [].slice.call(bar.querySelectorAll('[data-nd-promo-tab]'));

            function select(code) {
                tabs.forEach(function (tab) {
                    tab.classList.toggle('is-active', tab.getAttribute('data-nd-promo-tab') === code);
                });
                groups.forEach(function (g) {
                    var on = code === '' || g.code === code;
                    g.nodes.forEach(function (node, i) {
                        node.classList.toggle('nd-promo-off', !on || (i === 0 && code !== ''));
                    });
                    if (on && code !== '') {
                        g.nodes.forEach(function (node) {
                            var lazy = node.querySelector && node.querySelector('[data-nd-brand-lazy]');
                            if (lazy) lazyLoad(lazy);
                        });
                    }
                });
            }

            bar.addEventListener('click', function (e) {
                var tab = e.target.closest ? e.target.closest('[data-nd-promo-tab]') : null;
                if (tab) select(tab.getAttribute('data-nd-promo-tab'));
            });

            // вкладки — под заголовком «Товары по акции»
            var head = list.querySelector(':scope > h5');
            if (head) head.parentNode.insertBefore(bar, head.nextSibling);
            bar.hidden = false;
            var active = bar.querySelector('.is-active') || tabs[0];
            select(active.getAttribute('data-nd-promo-tab'));

            /* Остальные разделы подгружаются заранее, по одному, когда страница
               уже загрузилась (очередь ленивых разделов выше, initLazy): иначе
               по клику на вкладку человек видел пустое место и «Загружаем
               товары…» (Ирина, 05.11.2026: «какое-то подвисание»). */
        });
    }

    /* Группы «Распродажи» на странице акции: чипы печатает include/promo_groups.php
       в разметке каталога (.section_tag_top .tag_ank), лишние прячет collapseTags()
       с кнопкой «Ещё N» — без горизонтальной прокрутки (Ирина, 25.11.2026).
       Клик подменяет список без перезагрузки, адрес меняется на ?group=…;
       без скрипта те же ссылки работают серверным фильтром. */
    function initPromoGroups() {
        [].forEach.call(document.querySelectorAll('[data-nd-promo-groups]'), function (bar) {
            var wrap = (bar.closest && bar.closest('.nd-catlist-sort__tags')) || bar;
            var block = wrap.parentNode;
            var list = block && block.querySelector('.nd-catlist');
            var grid = list && list.querySelector('.catalog_block');
            if (!list || !grid) return;
            var head = list.querySelector('h5');
            if (head) head.parentNode.insertBefore(wrap, head.nextSibling);
            bar.hidden = false;
            if (window.ndCollapseTags) window.ndCollapseTags();

            var chips = [].slice.call(bar.querySelectorAll('a[data-nd-promo-group]'));
            var busy = false;
            var message = document.createElement('p');
            message.className = 'nd-promo-groups__msg';
            message.setAttribute('role', 'status');
            message.hidden = true;
            wrap.parentNode.insertBefore(message, wrap.nextSibling);

            wrap.addEventListener('click', function (e) {
                var link = e.target.closest ? e.target.closest('a[data-nd-promo-group]') : null;
                if (!link || busy) return;
                e.preventDefault();
                if (link.classList.contains('active')) return;
                busy = true;
                message.hidden = true;
                grid.setAttribute('aria-busy', 'true');
                var group = link.getAttribute('data-nd-promo-group');
                var oldMore = grid.nextElementSibling;
                if (oldMore && !oldMore.classList.contains('nd-brandsect__more')) oldMore = null;
                var oldButton = oldMore && oldMore.querySelector('button');
                if (oldButton) oldButton.disabled = true;
                var url = '/local/ajax/promo_products.php?promo=' + bar.getAttribute('data-nd-promo-groups') +
                    '&group=' + encodeURIComponent(group) + '&offset=0&per=20';
                fetch(url, { credentials: 'same-origin' }).then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.text();
                }).then(function (html) {
                    var holder = document.createElement('div');
                    holder.innerHTML = html;
                    if (!holder.querySelector('.item')) throw new Error('Empty product response');
                    if (oldMore) oldMore.remove();
                    grid.textContent = '';
                    var more = document.createElement('div');
                    more.className = 'nd-brandsect__more';
                    var button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'nd-brandsect__more-btn';
                    button.setAttribute('data-nd-brand-more', '');
                    button.setAttribute('data-url', url);
                    more.appendChild(button);
                    grid.parentNode.insertBefore(more, grid.nextSibling);
                    placePortion(button, [].slice.call(holder.childNodes));
                    chips.forEach(function (c) {
                        var on = c === link;
                        c.classList.toggle('active', on);
                        if (on) c.setAttribute('aria-current', 'true');
                        else c.removeAttribute('aria-current');
                    });
                    /* Адрес не меняем: компонент кэшируется без учёта ?group=,
                       и после перезагрузки фильтр всё равно сбросился бы. */
                    if (window.ndCollapseTags) window.ndCollapseTags();
                }).catch(function () {
                    message.textContent = 'Не удалось загрузить товары. Попробуйте выбрать группу ещё раз.';
                    message.hidden = false;
                }).then(function () {
                    busy = false;
                    grid.removeAttribute('aria-busy');
                    if (oldButton) oldButton.disabled = false;
                });
            });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initPromoGroups);
    else initPromoGroups();

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initPromoTabs);
    else initPromoTabs();
})();

/* ---------------------------------------------------------------------------
   Живой поиск на странице /catalog/?q=

   Ирина, 7 сентября 2026: «при вводе в строку поиска товары сразу показывались
   ниже». Набрали — через паузу подгружаем ту же страницу с новым запросом и
   подменяем содержимое .middle: там и счётчик «Найдено», и фильтр, и список,
   и сообщение «Ничего не найдено». Сама строка поиска лежит ВЫШЕ .middle,
   поэтому фокус и каретка не сбиваются.

   Приём тот же, что у «Показать ещё» (newdesign-ui.js): fetch → DOMParser →
   подмена узлов → событие nd:appended, по которому переинициализируются
   фильтр и карточки.
   ------------------------------------------------------------------------ */
(function () {
	'use strict';

	var DELAY = 400;  // пауза после последнего нажатия
	var MIN = 2;      // по одной букве не ищем — выдача бессмысленная

	function init() {
		var input = document.getElementById('nd-searchpage-input');
		var middle = document.querySelector('.middle');

		if (!input || !middle || input.getAttribute('data-nd-live') === 'Y') {
			return;
		}

		input.setAttribute('data-nd-live', 'Y');

		var timer = 0;
		var ctrl = null;
		var last = input.value.trim();

		function apply(html, url) {
			var doc = new DOMParser().parseFromString(html, 'text/html');
			var fresh = doc.querySelector('.middle');

			if (!fresh) {
				return false;
			}

			middle.innerHTML = fresh.innerHTML;

			/* Заголовок «Результаты поиска: «…»» живёт выше и меняется вместе
			   с запросом. */
			var title = document.getElementById('pagetitle');
			var freshTitle = doc.getElementById('pagetitle');

			if (title && freshTitle) {
				title.innerHTML = freshTitle.innerHTML;
			}

			if (doc.title) {
				document.title = doc.title;
			}

			document.dispatchEvent(new CustomEvent('nd:appended'));
			window.dispatchEvent(new Event('resize'));

			if (window.history && window.history.replaceState) {
				window.history.replaceState(null, '', url);
			}

			return true;
		}

		function run() {
			var q = input.value.trim();

			if (q === last) {
				return;
			}

			last = q;

			if (q.length < MIN) {
				return;
			}

			var url = window.location.pathname + '?q=' + encodeURIComponent(q);

			/* Печатают быстро — предыдущий ответ уже не нужен. */
			if (ctrl) {
				ctrl.abort();
			}

			ctrl = window.AbortController ? new AbortController() : null;
			middle.classList.add('nd-search-loading');

			fetch(url, {
				credentials: 'same-origin',
				signal: ctrl ? ctrl.signal : undefined
			})
				.then(function (r) {
					if (!r.ok) {
						throw new Error('HTTP ' + r.status);
					}
					return r.text();
				})
				.then(function (html) {
					if (!apply(html, url)) {
						throw new Error('в ответе нет .middle');
					}
					middle.classList.remove('nd-search-loading');
				})
				.catch(function (e) {
					middle.classList.remove('nd-search-loading');
					/* Отменённый запрос — обычное дело при быстром наборе,
					   на него не реагируем. Всё остальное отдаём обычному
					   переходу: лучше перезагрузка, чем застывший список. */
					if (!e || e.name !== 'AbortError') {
						window.location.href = url;
					}
				});
		}

		input.addEventListener('input', function () {
			clearTimeout(timer);
			timer = setTimeout(run, DELAY);
		});

		/* Enter — обычная отправка формы, отложенный запрос тогда не нужен. */
		if (input.form) {
			input.form.addEventListener('submit', function () {
				clearTimeout(timer);
			});
		}
	}

	init();
	document.addEventListener('DOMContentLoaded', init);
})();

/* ---------------------------------------------------------------------------
   Ряд фильтров на поиске держим в одну строку: что не влезло — под «…»
   (Ирина, 7 сентября 2026, «должно быть типа этого» — как чипы тегов в
   каталоге). Плашку с выбранным значением не прячем никогда: иначе не видно,
   какой фильтр стоит.
   ------------------------------------------------------------------------ */
(function () {
	'use strict';

	function collapseFilter() {
		var box = document.querySelector('.nd-filter--horizontal');

		if (!box || box.getAttribute('data-nd-opened') === 'Y') {
			return;
		}

		var pills = Array.prototype.filter.call(box.children, function (el) {
			return el.classList && el.classList.contains('nd-filter__drop');
		});

		/* В мобильной шторке группы идут столбиком — прятать под «…» нечего. */
		if (box.closest('.nd-hfsheet')) {
			pills.forEach(function (p) { p.classList.remove('nd-filter-hidden'); });
			var extra = box.querySelector('.nd-filter__more');
			if (extra) {
				extra.remove();
			}
			return;
		}

		if (!pills.length) {
			return;
		}

		var reset = box.querySelector('.nd-filter__reset');
		var more = box.querySelector('.nd-filter__more');

		if (!more) {
			more = document.createElement('span');
			more.className = 'nd-filter__more';
			more.textContent = '…';
			more.title = 'Показать все фильтры';
			more.addEventListener('click', function () {
				box.setAttribute('data-nd-opened', 'Y');

				/* Раскрытые плашки уводим на новую строку, а не вклиниваем в
				   первую: иначе они сдвигали кнопку «Сбросить фильтры»
				   (Ирина, 7 сентября 2026). Перенос делает пустой блок во всю
				   ширину, сами плашки переставляем в конец — после кнопки. */
				var hidden = pills.filter(function (p) {
					return p.classList.contains('nd-filter-hidden');
				});

				if (hidden.length) {
					var brk = document.createElement('span');
					brk.className = 'nd-filter__break';
					box.appendChild(brk);
				}

				hidden.forEach(function (p) {
					p.classList.remove('nd-filter-hidden');
					box.appendChild(p);
				});

				more.remove();
			});
		}

		if (more.parentNode !== box) {
			box.insertBefore(more, reset || null);
		}

		pills.forEach(function (p) { p.classList.remove('nd-filter-hidden'); });
		more.hidden = true;

		var rowH = pills[0].getBoundingClientRect().height;

		/* Ряд уложился сам — «…» не нужна. */
		if (box.getBoundingClientRect().height <= rowH + 6) {
			more.remove();
			return;
		}

		more.hidden = false;

		/* Прячем с конца, пока ряд не станет одной строкой. */
		for (var i = pills.length - 1; i >= 0; i--) {
			if (box.getBoundingClientRect().height <= rowH + 6) {
				break;
			}

			if (!pills[i].classList.contains('is-selected')) {
				pills[i].classList.add('nd-filter-hidden');
			}
		}

		/* Ничего не спрятали — значит и кнопка ни к чему. */
		if (!box.querySelector('.nd-filter-hidden')) {
			more.remove();
		}
	}

	var timer = 0;

	function schedule() {
		clearTimeout(timer);
		timer = setTimeout(collapseFilter, 120);
	}

	if (document.readyState !== 'loading') {
		collapseFilter();
	}

	document.addEventListener('DOMContentLoaded', collapseFilter);
	document.addEventListener('nd:appended', schedule);
	window.addEventListener('resize', schedule);
})();

/* ---------------------------------------------------------------------------
   Фильтры поиска на телефоне — панелью, как фильтр каталога (Ирина, 24.09.2026).

   Над выдачей поиска стоял ряд плашек фильтра, а в строке «Найдено N» ещё и
   кнопка «Фильтры», которая не делала ничего: она жмёт штатную шторку темы,
   а на поиске левой колонки с фильтром нет. Теперь на телефоне плашек над
   списком нет, форма фильтра переезжает в панель и открывается кнопкой.

   Вид — как у мобильного фильтра каталога (css/newdesign-filter-mobile.css,
   макет «Фильтры» 21408:72598): на весь экран, шапка «‹ Фильтры ✕», группы
   раскрыты, значения плашками, у длинных групп «Все», снизу «Сбросить
   фильтры» и «Применить». Сам механизм каталога сюда не годится — он живёт
   на шторке темы и её пересчёте smartFilter, а форма поиска — простая
   GET-форма (шаблон catalog.smart.filter/horizontal_newdesign). Поэтому
   переносим форму как есть и только перекладываем её вид; применяется она
   кнопкой (сразу после выбора её отправляет newdesign-ui.js — в панели он
   это пропускает).

   Панель пересобираем после каждой живой перерисовки выдачи (nd:appended):
   вместе со списком приходят новые форма и кнопка.
   ------------------------------------------------------------------------ */
(function () {
	'use strict';

	/* Сколько значений в группе видно до «Все» — как в каталоге. */
	var VISIBLE = 6;

	var mq = window.matchMedia ? window.matchMedia('(max-width: 767px)') : null;
	var sheet = null;
	var form = null;
	var home = null;

	function icon(kind) {
		var d = kind === 'back' ? 'M15 6l-6 6 6 6' : 'M6 6l12 12M18 6L6 18';
		return '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true">'
			+ '<path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="' + d + '"/></svg>';
	}

	function drops() {
		return form ? [].slice.call(form.querySelectorAll('.nd-filter__drop')) : [];
	}

	function close() {
		if (sheet && !sheet.hidden) {
			sheet.hidden = true;
			document.body.classList.remove('nd-sheet-open');
		}
	}

	/* Группы в панели раскрыты все сразу; длинные — первые VISIBLE значений
	   и «Все». Отмеченные значения не прячем никогда. */
	function syncChecked() {
		[].forEach.call(form.querySelectorAll('.nd-filter__opt'), function (o) {
			var input = o.querySelector('input');
			o.classList.toggle('is-checked', !!(input && input.checked));
		});
	}

	function prepare() {
		drops().forEach(function (d) {
			d.open = true;
			var opts = [].slice.call(d.querySelectorAll('.nd-filter__opt'));
			if (opts.length <= VISIBLE || d.querySelector('.nd-hf-all')) {
				return;
			}
			opts.forEach(function (o, i) {
				var input = o.querySelector('input');
				if (i >= VISIBLE && !(input && input.checked)) {
					o.classList.add('nd-hf-extra');
				}
			});
			var all = document.createElement('span');
			all.className = 'nd-hf-all';
			all.textContent = 'Все';
			var head = d.querySelector('.nd-filter__head');
			head.appendChild(all);
		});
	}

	function place() {
		if (!sheet || !form) {
			return;
		}
		var body = sheet.querySelector('.nd-hfsheet__body');
		if (mq && mq.matches) {
			if (form.parentNode !== body) {
				body.appendChild(form);
			}
			prepare();
		} else {
			close();
			if (form.parentNode === body && home && home.parentNode) {
				home.parentNode.insertBefore(form, home);
			}
			drops().forEach(function (d) { d.open = false; });
		}
	}

	function resetAll() {
		[].forEach.call(form.querySelectorAll('input[type="checkbox"]'), function (i) { i.checked = false; });
		[].forEach.call(form.querySelectorAll('.nd-filter__num'), function (i) { i.value = ''; });
		form.submit();
	}

	function init() {
		var btn = document.querySelector('.middle [data-nd-filter-opener]');
		var box = document.querySelector('.middle .nd-filter--horizontal');
		if (!btn || !box || btn.__ndHf) {
			return;
		}
		btn.__ndHf = 1;

		/* от прежней выдачи — панель с её формой уже не нужна */
		if (sheet) {
			close();
			sheet.remove();
		}

		form = box;
		home = document.createComment('nd-filter');
		form.parentNode.insertBefore(home, form);

		sheet = document.createElement('div');
		sheet.className = 'nd-hfsheet';
		sheet.hidden = true;
		sheet.innerHTML =
			'<div class="nd-hfsheet__head">' +
				'<button type="button" class="nd-hfsheet__btn" data-nd-hf-close aria-label="Назад">' + icon('back') + '</button>' +
				'<span class="nd-hfsheet__title">Фильтры</span>' +
				'<button type="button" class="nd-hfsheet__btn" data-nd-hf-close aria-label="Закрыть">' + icon('close') + '</button>' +
			'</div>' +
			'<div class="nd-hfsheet__body"></div>' +
			'<div class="nd-hfsheet__bar">' +
				'<button type="button" class="nd-hfsheet__reset">Сбросить фильтры</button>' +
				'<button type="button" class="nd-hfsheet__apply">Применить</button>' +
			'</div>';
		/* в body: внутри списка панель перекрыл бы контекст наложения .wraps */
		document.body.appendChild(sheet);

		sheet.addEventListener('click', function (e) {
			var t = e.target;
			if (!t.closest) {
				return;
			}
			if (t.closest('[data-nd-hf-close]')) {
				e.preventDefault();
				close();
				return;
			}
			if (t.closest('.nd-hfsheet__apply')) {
				form.submit();
				return;
			}
			if (t.closest('.nd-hfsheet__reset')) {
				resetAll();
				return;
			}
			var all = t.closest('.nd-hf-all');
			if (all) {
				e.preventDefault();
				var d = all.closest('.nd-filter__drop');
				var open = d.classList.toggle('nd-hf-open');
				all.textContent = open ? 'Свернуть' : 'Все';
				return;
			}
			/* заголовок группы в панели ничего не сворачивает; крестик «снять»
			   внутри него — обычная ссылка, её пропускаем */
			if (t.closest('.nd-filter__head') && !t.closest('a')) {
				e.preventDefault();
			}
		});

		/* выделение выбранной плашки — классом: :has() знают не все телефоны */
		form.addEventListener('change', syncChecked);
		syncChecked();

		btn.addEventListener('click', function (e) {
			e.preventDefault();
			e.stopPropagation();
			if (!mq || !mq.matches) {
				return;
			}
			place();
			sheet.hidden = false;
			document.body.classList.add('nd-sheet-open');
		});

		place();
	}

	if (mq && mq.addEventListener) {
		mq.addEventListener('change', place);
	}
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			close();
		}
	});

	if (document.readyState !== 'loading') {
		init();
	}
	document.addEventListener('DOMContentLoaded', init);
	document.addEventListener('nd:appended', init);
})();

/* ---------------------------------------------------------------------------
   «Распродажа»: чипы групп (Все · Террасная доска · Ступени · …) переключают
   список без перезагрузки и без смены адреса (Ирина, 16.11.2026: «чтобы url
   не менялся, страница пересобиралась не обновляясь»).

   Чипы печатает include/sale_groups_newdesign.php обычными ссылками ?group=…:
   без JS, в новой вкладке и для робота они работают как раньше. По клику
   берём ту же страницу с группой и подменяем два узла — строку сортировки
   (там чипы и ссылки сортировки с группой) и .ajax_load (карточки
   и постраничка, «Показать ещё» уже с группой). Скрипты карточек
   пересоздаём сами, дальше nd:appended: по нему перепривязываются
   сортировка (старая шторка из body убирается) и раскладка карточек.
   ------------------------------------------------------------------------ */
(function () {
	'use strict';

	var ctrl = null;
	var loaded = null; // адреса внешних скриптов, уже загруженных на странице

	/* Скрипты, попавшие через импорт узлов, браузер не выполняет — пересоздаём.
	   Атрибуты копируем все: у JSON-LD type="application/ld+json", без него
	   разметка товара выполнилась бы как JS. data-nd-run — чтобы
	   runAppendedScripts() не запустил их второй раз.
	   Внешние скрипты, которые уже стоят на странице, второй раз не грузим:
	   шаблон списка сам подключает newdesign-catalog.js и newdesign-ui.js,
	   и повторная загрузка навешивала обработчики заново – «Показать ещё»
	   добавлял каждую порцию по три раза. */
	function runScripts(root, loaded) {
		[].forEach.call(root.querySelectorAll('script'), function (old) {
			if (old.src && loaded.indexOf(old.src) !== -1) {
				old.parentNode.removeChild(old);
				return;
			}
			if (old.src) loaded.push(old.src);
			var s = document.createElement('script');
			[].forEach.call(old.attributes, function (at) { s.setAttribute(at.name, at.value); });
			s.textContent = old.textContent;
			s.setAttribute('data-nd-run', '1');
			old.parentNode.replaceChild(s, old);
		});
	}

	/* «Плитка / список» (кнопки – sort_newdesign.php, вид – css/nd-sale-list.css). Вид держит класс
	   на <html>: он переживает подмену списка по группам и «Показать ещё». Выбор НЕ запоминаем
	   (Ирина, 08.12.2026): каждая новая страница открывается плиткой, переключение живёт до
	   перезагрузки. */
	document.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('[data-nd-view]') : null;
		if (!btn) return;
		var list = btn.getAttribute('data-nd-view') === 'list';
		document.documentElement.classList.toggle('nd-view-list', list);
		/* раскладка карточек (цены, счётчик) считает ширины – пусть пересчитает */
		window.dispatchEvent(new Event('resize'));
	});

	document.addEventListener('click', function (e) {
		var chip = e.target.closest ? e.target.closest('.nd-sale-groups a[href]') : null;
		/* Ctrl/Shift/колёсико — пусть открывается новая вкладка, как обычная ссылка */
		if (!chip || e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;

		var sort = chip.closest('.nd-catlist-sort');
		var list = document.querySelector('.ajax_load');
		var href = chip.getAttribute('href');
		if (!sort || !list || !href) return;

		e.preventDefault();
		if (chip.classList.contains('active')) return;

		/* Сразу отмечаем выбранный чип — ответ идёт до секунды */
		[].forEach.call(sort.querySelectorAll('.nd-sale-groups a'), function (a) {
			a.classList.toggle('active', a === chip);
		});

		if (ctrl) ctrl.abort();
		ctrl = window.AbortController ? new AbortController() : null;
		list.classList.add('nd-sale-loading');

		fetch(href, { credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined })
			.then(function (r) {
				if (!r.ok) throw new Error('HTTP ' + r.status);
				return r.text();
			})
			.then(function (html) {
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var freshSort = doc.querySelector('.nd-catlist-sort');
				var freshList = doc.querySelector('.ajax_load');
				if (!freshSort || !freshList) throw new Error('в ответе нет списка');

				/* Адреса загруженных скриптов запоминаем один раз, до первой подмены, и дальше
				   только пополняем: старый список уносит свои теги, и со второго переключения
				   по document.scripts повтор уже не видно – «Показать ещё» добавлял порцию трижды. */
				if (!loaded) loaded = [].map.call(document.scripts, function (x) { return x.src; }).filter(Boolean);
				var newSort = document.importNode(freshSort, true);
				var newList = document.importNode(freshList, true);
				sort.parentNode.replaceChild(newSort, sort);
				list.parentNode.replaceChild(newList, list);
				runScripts(newList, loaded);

				document.dispatchEvent(new CustomEvent('nd:appended'));
				window.dispatchEvent(new Event('resize'));
			})
			.catch(function (err) {
				if (err && err.name === 'AbortError') return;
				/* не вышло — обычный переход: лучше перезагрузка, чем застывший список */
				window.location.href = href;
			});
	});
})();

/* Артикул в виде списком копируется по клику – как на детальной (newdesign-element.js, .nd-pd__article):
   значок перед номером, после клика на секунду «Скопировано». Номер в момент клика – тот, что
   стоит сейчас (при смене длины его переписывает catalog.section/script.js). Ирина, 16.11.2026. */
(function () {
    'use strict';
    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0;';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy') ? resolve() : reject(); } catch (e) { reject(e); }
            document.body.removeChild(ta);
        });
    }
    document.addEventListener('click', function (e) {
        var el = e.target && e.target.closest ? e.target.closest('.nd-lrow-art__num') : null;
        if (!el) return;
        var text = (el.textContent || '').trim();
        if (!text) return;
        e.preventDefault();
        e.stopPropagation(); // не открывать карточку товара
        copyText(text).then(function () {
            el.classList.add('nd-art-copied');
            clearTimeout(el.__ndCopied);
            el.__ndCopied = setTimeout(function () { el.classList.remove('nd-art-copied'); }, 1500);
        }, function () {});
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var el = e.target && e.target.closest ? e.target.closest('.nd-lrow-art__num') : null;
        if (!el) return;
        e.preventDefault();
        el.click();
    });
})();
