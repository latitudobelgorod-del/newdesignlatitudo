<?if(!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();?>
<?
/**
 * Страница «Калькулятор ограждений» (/info/kalkulyator-ograzhdeniy/), 21.10.2026.
 *
 * Подключается так же, как калькулятор террасы: элемент инфоблока «Информация» (ИБ 25), в редакторе
 * блоков компонент bitrix:main.include «из файла», путь
 * ={SITE_DIR."include/newdesign/calc/fence_calc_page.php"} — однострочная обёртка вне git,
 * которая подключает этот файл.
 *
 * Внешний вид — стили калькулятора террасы (классы ltd-*), свои дополнения — css/newdesign-fence-calc.css.
 * Данные каталога (серии, цвета, детали, цены) — снимок js/newdesign-fence-calc-data.js,
 * пересборка — tools/fence-calc/build.py. Правила сборки серий — RULES в js/newdesign-fence-calc.js.
 * «Рассчитать с менеджером» — та же общая форма и тот же обработчик PDF, что у террасы (data.kind = 'fence').
 *
 * 22.10.2026: открыт всем (до этого — только администраторам, остальным 404). Ссылки: меню шапки,
 * подвал «Клиентам», кнопка в карточках раздела «Ограждения из ДПК» (?series=).
 */

$ndCalcBase = '/local/templates/aspro_next_newdesign';

// Серии — плитками, как подразделы на странице «Ограждения из ДПК»: название и картинка раздела каталога
// (ИБ 19, ветка раздела 104). Плитку без картинки калькулятор рисует с фото столба серии.
$ndFenceSections = [];
if (\Bitrix\Main\Loader::includeModule('iblock') && ($ndFenceRoot = CIBlockSection::GetByID(104)->Fetch())) {
	$ndRes = CIBlockSection::GetList([], ['IBLOCK_ID' => 19, '>LEFT_MARGIN' => $ndFenceRoot['LEFT_MARGIN'], '<RIGHT_MARGIN' => $ndFenceRoot['RIGHT_MARGIN']], false, ['ID', 'NAME', 'PICTURE']);
	while ($ndSec = $ndRes->Fetch()) {
		$ndImg = $ndSec['PICTURE'] ? CFile::ResizeImageGet($ndSec['PICTURE'], ['width' => 240, 'height' => 160], BX_RESIZE_IMAGE_PROPORTIONAL) : null;
		$ndFenceSections[(int)$ndSec['ID']] = ['n' => trim(preg_replace('/\s+/u', ' ', $ndSec['NAME'])), 'img' => $ndImg ? $ndImg['src'] : ''];
	}
}
foreach (['css/newdesign-terrace-calc.css', 'css/newdesign-fence-calc.css'] as $ndCalcFile) {
	$ndCalcPath = $_SERVER['DOCUMENT_ROOT'].$ndCalcBase.'/'.$ndCalcFile;
	?><link href="<?=$ndCalcBase.'/'.$ndCalcFile.'?'.(file_exists($ndCalcPath) ? filemtime($ndCalcPath) : '')?>" rel="stylesheet"><?
}
?>
<div class="ltd-calc lfc" id="lfcCalc">
  <?/* 15.12.2026 (Ирина): переход между калькуляторами — под заголовком страницы, на обоих калькуляторах. */?>
  <nav class="ltd-calc-nav" aria-label="Калькуляторы">
    <a href="/info/kalkulyator-terrasy/">Калькулятор террасы</a>
    <a href="/info/kalkulyator-ograzhdeniy/" aria-current="page">Калькулятор ограждений</a>
  </nav>
  <p class="ltd-lead">Выберите, что считаем: ограждение с перилами или глухой забор из панелей между бетонными столбами. Для ограждения укажите длину в погонных метрах или форму и размеры террасы и отметьте стороны, где оно нужно. Калькулятор расставит столбы, посчитает панели или балясины, перила, крепёж, крышки и соберёт смету по ценам сайта.</p>

  <div class="ltd-grid">
    <form class="ltd-form" id="lfcForm" novalidate>
      <section class="ltd-step">
        <div class="ltd-step-h"><b>1</b><span id="lfcStep1Title">Ограждение</span></div>
        <?/* 11.12.2026 (Ирина): на входе выбор «Ограждение / Забор». Забор — глухие панели шип-паз
             между бетонными столбами или стенами; остальные виды и схема террасы — только у ограждения. */?>
        <div class="ltd-field"><span>Что считаем</span>
          <div class="ltd-tiles lfc-kind" role="radiogroup" aria-label="Что считаем">
            <label><input type="radio" name="lfcKind" value="rail" checked><span><svg viewBox="0 0 48 34" aria-hidden="true"><path d="M3 24h42M7 12v18M24 12v18M41 12v18M7 15h34"/></svg>Ограждение</span></label>
            <label><input type="radio" name="lfcKind" value="fence"><span><svg viewBox="0 0 48 34" aria-hidden="true"><path d="M4 10h40v16H4zM4 15h40M4 20h40M14 10v16M24 10v16M34 10v16"/></svg>Забор</span></label>
          </div>
        </div>
        <?/* 23.10.2026 (менеджеры через Ирину): кроме длины в погонных метрах — по схеме террасы: форма как в калькуляторе
             террасы, стороны с ограждением включаются кликом на плане или галочкой. */?>
        <div class="ltd-field" id="lfcModeBox"><span>Как считать</span>
          <div class="ltd-tiles lfc-mode" role="radiogroup" aria-label="Как считать ограждение">
            <label><input type="radio" name="lfcMode" value="len" checked><span><svg viewBox="0 0 48 34" aria-hidden="true"><path d="M3 24h42M7 12v18M24 12v18M41 12v18M7 15h34"/></svg>По длине, пог. м</span></label>
            <label><input type="radio" name="lfcMode" value="plan"><span><svg viewBox="0 0 48 34" aria-hidden="true"><path d="M4 5h26v10h14v14H4z"/></svg>По схеме террасы</span></label>
          </div>
        </div>
        <div class="ltd-sub lfc-planbox" id="lfcPlanBox" hidden>
          <div class="ltd-tiles" role="radiogroup" aria-label="Форма террасы" id="lfcShapes"></div>
          <div class="ltd-row2">
            <label class="ltd-field" data-f="PL"><span>Длина террасы, м</span><input type="number" id="lfcPL" inputmode="decimal" min="0.5" max="100" step="0.1" value="6"><em class="ltd-err"></em></label>
            <label class="ltd-field" data-f="PW"><span>Ширина террасы, м</span><input type="number" id="lfcPW" inputmode="decimal" min="0.5" max="100" step="0.1" value="4"><em class="ltd-err"></em></label>
          </div>
          <div class="ltd-row2" id="lfcCutBox" hidden>
            <label class="ltd-field" data-f="Pa"><span id="lfcALabel">a, м</span><input type="number" id="lfcPa" inputmode="decimal" min="0.1" step="0.1" value="2"><em class="ltd-err"></em></label>
            <label class="ltd-field" data-f="Pb" id="lfcBField"><span id="lfcBLabel">b, м</span><input type="number" id="lfcPb" inputmode="decimal" min="0.1" step="0.1" value="1.5"><em class="ltd-err"></em></label>
          </div>
          <small class="ltd-hint" id="lfcCutHint"></small>
          <div class="ltd-field" data-f="sides"><span>Стороны с ограждением — отметьте здесь или нажмите на сторону на плане</span>
            <div class="lfc-sides" id="lfcSides"></div><em class="ltd-err"></em>
          </div>
        </div>
        <label class="ltd-field" id="lfcEndsField"><span>По краям</span><select class="iks-ignore" id="lfcEnds">
          <option value="posts" selected>столбы ДПК</option>
          <option value="walls">бетонные столбы или стены</option>
        </select></label>
        <?/* 11.12.2026 (Ирина): в заборе бетонные столбы бывают только по краям, а бывают на каждом стыке секций.
             Второй вариант - без стоек ДПК: бетонные столбы ставит клиент, в смете их нет. */?>
        <label class="ltd-field" id="lfcConcreteBox" style="display:none"><span>Бетонные столбы</span><select class="iks-ignore" id="lfcConcrete">
          <option value="edges" selected>только по краям</option>
          <option value="all">на каждом стыке секций</option>
        </select></label>
        <?/* Ширина бетонного столба нужна, чтобы посчитать просвет секции между столбами (11.12.2026). */?>
        <label class="ltd-field" data-f="IW" id="lfcConcreteWBox" style="display:none"><span>Ширина бетонного столба, мм</span><input type="number" id="lfcConcreteW" inputmode="numeric" min="50" max="400" step="10" value="100"><em class="ltd-err"></em></label>
        <div class="ltd-row2">
          <label class="ltd-field" data-f="L"><span id="lfcLLabel">Длина ограждения, пог. м</span><input type="number" id="lfcL" inputmode="decimal" min="0.5" max="500" step="0.1" value="6"><em class="ltd-err"></em></label>
          <label class="ltd-field" data-f="step"><span>Шаг столбов, м</span><input type="number" id="lfcStep" inputmode="decimal" min="0.5" step="0.05" value="1.5"><em class="ltd-err"></em></label>
        </div>
        <div class="ltd-row2">
          <label class="ltd-field" data-f="N" id="lfcNField" style="display:none"><span>Количество проёмов</span><input type="number" id="lfcN" inputmode="numeric" min="1" max="100" step="1" value="1"><em class="ltd-err"></em></label>
          <label class="ltd-field" data-f="H"><span id="lfcHLabel">Высота ограждения, мм</span><input type="number" id="lfcH" inputmode="numeric" min="600" max="1500" step="10" value="1100"><em class="ltd-err"></em></label>
        </div>
        <small class="ltd-hint" id="lfcStepHint"></small>
        <div class="ltd-field" id="lfcTypesBox"><span>Вид ограждения</span>
          <div class="ltd-tiles lfc-types" role="radiogroup" aria-label="Вид ограждения" id="lfcTypes"></div>
        </div>
      </section>

      <section class="ltd-step">
        <div class="ltd-step-h"><b>2</b><span id="lfcStep2Title">Серия ограждения</span></div>
        <label class="ltd-field"><span>Производитель</span><select class="iks-ignore" id="lfcBrand"></select></label>
        <div class="ltd-tiles lfc-series" role="radiogroup" aria-label="Серии ограждений" id="lfcList"></div>
        <label class="ltd-field"><span>Цвет</span><select class="iks-ignore" id="lfcColor"></select></label>
        <div class="lfc-opts" id="lfcOpts"></div>
        <div class="ltd-prod" id="lfcSeriesInfo"></div>
      </section>
    </form>

    <section class="ltd-out" id="lfcOut" aria-live="polite">
      <div class="ltd-head ltd-dim">
        <div class="ltd-big" id="lfcBig">—</div>
        <p id="lfcBigSub">&nbsp;</p>
        <div class="ltd-sum" id="lfcSumBox" hidden><div>Итого по смете</div><strong id="lfcSum"></strong></div>
      </div>

      <div class="ltd-note bad" id="lfcInvalid" hidden></div>

      <?/* 15.12.2026 (Ирина): «План террасы» и «Схема секций» - вкладки в одной карточке, как планы в калькуляторе
           террасы: переключение, лупа «Увеличить» у активной вкладки. Вкладка «План террасы» - только в режиме
           «По схеме террасы». На плане террасы стороны включаются кликом, размеры - перетаскиванием точек. */?>
      <div class="ltd-plans ltd-dim">
        <figure class="ltd-main lfc-planfig" id="lfcPlanFig">
          <div class="ltd-tabs">
            <div class="lfc-tablist" role="tablist" aria-label="Планы">
              <button type="button" role="tab" data-tab="plan" id="lfcTabPlan" aria-selected="false" tabindex="-1" hidden>План террасы</button>
              <button type="button" role="tab" data-tab="sections" id="lfcTabSections" aria-selected="true" tabindex="0">Схема секций</button>
            </div>
            <button type="button" class="ltd-zoom" id="lfcZoom" title="Увеличить" aria-label="Увеличить план"></button>
            <em id="lfcCap"></em>
          </div>
          <div data-pane="plan" role="tabpanel" aria-labelledby="lfcTabPlan" tabindex="-1" hidden>
            <svg id="lfcPlan" viewBox="0 0 640 360" role="img" aria-label="План террасы со сторонами ограждения"></svg>
            <div class="ltd-legend"><span><i style="background:var(--ltd-accent);height:5px"></i>ограждение</span><span><i style="background:var(--ltd-muted);height:2px;opacity:.6"></i>без ограждения</span><span><i style="background:var(--ltd-joist);width:8px;height:8px;border-radius:2px"></i>столб</span><span><i style="background:var(--ltd-accent);border-radius:50%;width:8px"></i>изменить размер</span></div>
          </div>
          <div data-pane="sections" role="tabpanel" aria-labelledby="lfcTabSections" tabindex="0">
            <svg id="lfcSvg" viewBox="0 0 640 300" role="img" aria-label="Схема секций ограждения"></svg>
            <div class="ltd-legend"><span><i style="background:var(--ltd-joist);height:8px"></i>столб</span><span><i style="background:var(--ltd-joist);opacity:.55;width:12px;height:6px;border-radius:1px"></i>юбка столба</span><span><i style="background:var(--ltd-board);height:4px"></i>перила, поручень</span><span><i style="background:var(--ltd-board-2);width:4px;height:12px"></i>балясина</span><span id="lfcLegendNote"></span></div>
          </div>
        </figure>
      </div>

      <div class="ltd-tbl ltd-dim">
        <table>
          <thead><tr><th>Позиция</th><th style="text-align:right">Кол-во</th><th style="text-align:right">Цена</th><th style="text-align:right">Сумма</th></tr></thead>
          <tbody id="lfcTable"></tbody>
          <tfoot id="lfcFoot"></tfoot>
        </table>
      </div>

      <div class="ltd-cart">
        <button type="button" class="ltd-btn" id="lfcCart">Добавить всё в корзину</button>
        <span class="ltd-hint" id="lfcCartMsg" aria-live="polite">Положим в корзину все отмеченные позиции сметы с ценой в нужном количестве — заказ можно оформить сразу.</span>
      </div>

      <div class="ltd-note info" id="lfcRules"></div>
      <p class="ltd-disclaimer">Расчёт ориентировочный, уточните у менеджера. Цены взяты из каталога сайта. Метизы (саморезы, анкеры) в смету не входят.</p>

      <div class="ltd-pdf">
        <?/* Общая форма MAINFORM, как у калькулятора террасы: по подписи «Рассчитать с менеджером» сервер
             прикладывает PDF расчёта к письму и лиду (latitudo_terrace_calc_crm.php). */?>
        <button type="button" class="ltd-btn animate-load" id="lfcPdfOpen" data-event="jqm" data-param-form_id="MAINFORM" data-name="question" data-nd-form-title="Рассчитать с менеджером">Рассчитать с менеджером</button>
        <span class="ltd-hint">Отправим ваш расчёт менеджеру: он проверит смету, пришлёт PDF со схемой и ответит на вопросы.</span>
      </div>
    </section>
  </div>
<script>window.LFC_LEAD_URL = '/local/ajax/nd_terrace_calc_lead.php'; window.LFC_IMG = '<?=$ndCalcBase?>/images/fence-calc/'; window.LFC_SECTIONS = <?=json_encode($ndFenceSections, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)?>;</script>
<script src="<?=$ndCalcBase?>/js/newdesign-fence-calc-data.js?<?=filemtime($_SERVER['DOCUMENT_ROOT'].$ndCalcBase.'/js/newdesign-fence-calc-data.js')?>"></script>
<script src="<?=$ndCalcBase?>/js/newdesign-calc-basket.js?<?=filemtime($_SERVER['DOCUMENT_ROOT'].$ndCalcBase.'/js/newdesign-calc-basket.js')?>"></script>
<script src="<?=$ndCalcBase?>/js/newdesign-fence-calc.js?<?=filemtime($_SERVER['DOCUMENT_ROOT'].$ndCalcBase.'/js/newdesign-fence-calc.js')?>"></script>
</div>
