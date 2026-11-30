# Ночная сверка 4SIS, шаг «что делать с товарами, которых нет в фиде» (правило Ирины 23.10.2026, переписано 30.11.2026).
#
# Включённый у нас товар, которого нет в фиде, ищем на живом 4sis.ru в таком порядке:
#   1) поиск 4sis.ru /store/?q=<модель>, точное название;
#   2) артикул производителя из последнего обхода сайта (воскресный, ~/nd_4sis/out_part_*.tsv);
#   3) название из того же обхода;
#   4) адрес карточки из старого обхода (~/4sis-sync/site_goods*.json, 23.10.2026) — на случай, если 4SIS
#      переименовал товар в обходе, а карточка жива;
#   5) тот же вариант по артикулу: модель + RAL + ткань (у 4SIS бывают опечатки в артикулах:
#      «Mua D-grey» против «Me Mua grey» — точное сравнение их не ловит).
#
# Дальше смотрим карточку:
#   - 404 — товара нет;
#   - наличие по видимой надписи у цены (schema.org у 4SIS врёт: 23.10.2026 «OutOfStock» стоял у «Достаточно»);
#     «Нет в наличии» — товара нет;
#   - карточка жива, но её нет в листинге своего раздела 4sis.ru и поиск её не находит — это «призрак»:
#     товар убран из каталога, страница осталась (так у 4SIS выглядели «Мальдивы»: карточка с «Достаточно»,
#     а в каталоге и поиске — только лаунж-зоны). Призраков НЕ выключаем автоматически: пишем в отдельный
#     список на решение человека. Иначе они снова попадали бы в «в продаже» и висели месяцами;
#   - всё в порядке — оставляем и берём цену с карточки (без акции).
#
# Предохранитель: если 4sis.ru не отвечает или не разобралось больше 20% карточек — это сбой, ничего не меняем.
# Больше 40 товаров «нет на 4sis.ru» за ночь — тоже не выключаем (пишем список в журнал, решает человек).
#
#   python3 check_missing_4sis.py <report.csv от sync_4sis.php> <файл ID на выключение> <файл ID<TAB>цена>
#                                  [<файл акций>] [<ours.tsv от export_cmp.php>] [<файл призраков>]
#   <файл призраков> — строки «ID<TAB>название<TAB>как нашли<TAB>адрес карточки» для письма и таблицы.
#   Флаг --force снимает предохранитель 40 (ручной запуск после проверки списка).
import csv, glob, html, io, json, os, re, sys, time, urllib.error, urllib.parse, urllib.request

LIMIT = 40
FORCE = '--force' in sys.argv
args = [a for a in sys.argv[1:] if not a.startswith('--')]
# ID товаров, цену которых не трогаем (решение по ним за людьми), — ~/4sis-sync/price_hold.txt, по одному ID в строке
try:
    HOLD = {l.split()[0] for l in io.open(os.path.expanduser('~/4sis-sync/price_hold.txt'), encoding='utf-8') if l.strip() and not l.startswith('#')}
except IOError:
    HOLD = set()


def norm(s):
    # «(К)» 4SIS дописывает к названиям части товаров — на сопоставление не влияет
    s = s.lower().replace('ё', 'е').replace('(к)', ' ')
    return ' '.join(re.sub(r'[^\w]+', ' ', s).split())


def normart(s):
    # артикул как строка: у 4SIS регистр и пробелы гуляют; «OLD» в конце — старая поставка, для сверки не важно
    s = (s or '').upper().replace('\u00a0', ' ').replace('(C)', '').replace('(K)', '')
    s = re.sub(r'\s+OLD\s*$', '', s)
    return s.replace(' ', '')


def artkey(s):
    # модель + RAL + ткань в скобках: ловит опечатки 4SIS в артикуле, но не путает цвета
    a = (s or '').upper().replace('\u00a0', ' ')
    model = a.split()[0] if a.split() else ''
    ral = (re.search(r'RAL\s?(\d{4})', a) or [None, ''])[1]
    fab = (re.search(r'\(([^)]+)\)', a) or [None, ''])[1].replace(' ', '')
    return model, ral, fab


def get(u):
    req = urllib.request.Request(u, headers={'User-Agent': 'Mozilla/5.0'})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read().decode('utf-8', 'replace'), r.geturl()


def stock_and_price(s):
    i = s.find('cost prices detail')
    blk = s[i:i + 8000] if i >= 0 else ''
    m = re.search(r'class="item-stock[^>]*>.*?<span class="value[^"]*">(.*?)</div>', blk, re.S)
    st = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', '', m.group(1))).strip() if m else ''
    cur = re.search(r'price_matrix_wrapper "?>\s*<div class="price font-bold[^"]*"[^>]*data-value="([0-9.]+)"', blk)
    old = re.search(r'strike_block">\s*<div class="price[^"]*"[^>]*data-value="([0-9.]+)"', blk)
    cur = float(cur.group(1)) if cur else 0
    old = float(old.group(1)) if old else 0
    return st, max(cur, old), cur, old


# --- источники: свежий обход сайта 4sis.ru (название, артикул → адрес карточки)
name2url, art2url, key2url, model2url = {}, {}, {}, {}
crawl_cards = []  # (имя, адрес) карточек из обхода — для поиска похожего, когда совпадения нет вовсе
cardname = {}
for f in [os.path.expanduser('~/nd_4sis/4sis.tsv')] + sorted(glob.glob(os.path.expanduser('~/nd_4sis/out_part_*.tsv'))):
    try:
        for l in io.open(f, encoding='utf-8'):
            c = l.rstrip('\n').split('\t')
            if len(c) < 7 or c[1] != '200' or not c[2]:
                continue
            u = c[0]
            n = norm(c[2])
            if n:
                name2url.setdefault(n, u)
            crawl_cards.append((c[2], u))
            cardname.setdefault(u, c[2])
            a = normart(c[6])
            if a and a not in ('Б/А', 'НЕТ', '-'):
                art2url.setdefault(a, u)
            k = artkey(c[6])
            if k[0]:
                key2url.setdefault(k, u)
                model2url.setdefault(k[0], u)
    except IOError:
        pass


def toks(s):
    s = (s or '').lower().replace('ё', 'е')
    return [w for w in re.findall(r'[a-zа-я0-9]+', s) if len(w) > 1]


def similar_name(name):
    # ближайшее название среди карточек 4sis.ru: для «наш цвет снят, модель есть» и переименований
    A = set(toks(name))
    if not A:
        return '', ''
    best, url, bs = '', '', 0.0
    for n, u in crawl_cards:
        B = set(toks(n))
        if not B:
            continue
        s = len(A & B) / len(A | B)
        if s > bs:
            best, url, bs = n, u, s
    return (best, url) if bs >= 0.8 else ('', '')

# старый обход (23.10.2026): адреса товаров, которых больше нет в свежем обходе, но карточка могла остаться
known = {}
for f in glob.glob(os.path.expanduser('~/4sis-sync/site_goods*.json')):
    try:
        for u, x in json.load(io.open(f, encoding='utf-8')).items():
            if isinstance(x, dict) and x.get('name'):
                known.setdefault(norm(x['name']), u)
    except (ValueError, IOError):
        pass

# --- наши товары: артикул производителя (CML2_ATTRIBUTES) по ID из выгрузки export_cmp.php
ours_art = {}
if len(args) > 4 and args[4]:
    try:
        for l in io.open(args[4], encoding='utf-8', errors='replace'):
            c = l.rstrip('\n').split('\t')
            if len(c) > 6 and c[0].isdigit():
                ours_art[c[0]] = c[6]
    except IOError:
        # выгрузки нет (export_cmp.php не отработал) — сверяем только по названию, но не падаем
        print('нет файла артикулов %s — сверяю только по названию' % args[4])

cand = []
for r in csv.reader(io.open(args[0], encoding='utf-8-sig'), delimiter=';'):
    if r and r[0].startswith('нет в фиде') and r[2] == 'Y':
        cand.append((r[1], r[4]))
print('Включённых у нас, но нет в фиде: %d' % len(cand))

# --- проверка «есть ли карточка в листинге своего раздела 4sis.ru»
_listing = {}


def in_listing(url):
    path = urllib.parse.urlparse(url).path
    cat = path.rstrip('/').rsplit('/', 1)[0]
    if cat not in _listing:
        hrefs, ok = set(), True
        try:
            s, _ = get('https://4sis.ru' + cat + '/')
            allpages = {int(n) for n in re.findall(r'PAGEN_1=(\d+)', s) if n.isdigit()}
            if allpages and max(allpages) > 10:
                return None  # раздел больше 10 страниц — не проверяем, чтобы не записать живой товар в призраки
            pages = allpages or {1}
            hrefs |= set(re.findall(r'<div class="item-title">\s*<a href="([^"]+)"', s))
            for p in sorted(pages - {1}):
                try:
                    s2, _ = get('https://4sis.ru' + cat + '/?PAGEN_1=%d' % p)
                    hrefs |= set(re.findall(r'<div class="item-title">\s*<a href="([^"]+)"', s2))
                    time.sleep(0.5)
                except Exception:
                    ok = False
        except Exception:
            ok = False
        if ok and not hrefs:
            ok = False  # листинг пустой или разметка другая — не считаем призраком
        _listing[cat] = (hrefs, ok)
    hrefs, ok = _listing[cat]
    if not ok:
        return None  # раздел не открылся — не считаем призраком
    return path in hrefs


cache, off, prices, promos, ghosts, similar = {}, [], [], [], [], []
errors = 0
for id_, name in cand:
    m = re.match(r'\s*"([^"]+)"', name)
    q = m.group(1) if m else ' '.join(name.split()[:4])
    how, card = '', ''
    try:
        # 1) поиск 4sis.ru по названию
        if q not in cache:
            found = {}
            for page in range(1, 6):
                s, _ = get('https://4sis.ru/store/?q=' + urllib.parse.quote(q) + ('&PAGEN_1=%d' % page if page > 1 else ''))
                new = 0
                for href, t in re.findall(r'<div class="item-title">\s*<a href="([^"]+)"[^>]*><span>([^<]*)</span>', s):
                    t = html.unescape(t).strip()
                    if t not in found:
                        found[t] = 'https://4sis.ru' + href
                        new += 1
                time.sleep(1)
                if not new or 'PAGEN_1=%d' % (page + 1) not in s:
                    break
            cache[q] = found
        exact = [u for t, u in cache[q].items() if norm(t) == norm(name)]
        if exact:
            card, how = exact[0], 'поиск'
        if not card:
            # 2) артикул производителя из свежего обхода
            a = normart(ours_art.get(id_, ''))
            if a and a in art2url:
                card, how = art2url[a], 'артикул'
        if not card:
            # 3) название в свежем обходе
            card = name2url.get(norm(name), '')
            how = 'название в обходе' if card else ''
        if not card:
            # 4) адрес из обхода 23.10
            card = known.get(norm(name), '')
            how = 'адрес из старого обхода' if card else ''
        if not card:
            # 5) тот же вариант по артикулу (модель + RAL + ткань)
            k = artkey(ours_art.get(id_, ''))
            if k[0] and k in key2url:
                card, how = key2url[k], 'похожий артикул'
        if not card:
            # 6) совпадения нет вовсе, но на 4sis.ru есть похожий товар: та же модель в другом цвете
            #    или другое написание названия/артикула. Это не «нет товара» — решает человек.
            k = artkey(ours_art.get(id_, ''))
            cand_name, cand_url = similar_name(name)
            if not cand_name and k[0] and k[0] in model2url:
                cand_url = model2url[k[0]]
                cand_name = cardname.get(cand_url, '')
            if cand_name:
                similar.append((id_, name, cand_name, cand_url))
                print('  похожий %s %s — на 4sis.ru есть похожее: %s' % (id_, name, cand_name))
                continue
            off.append((id_, name, 'нет на 4sis.ru'))
            continue
        try:
            s, _ = get(card)
            time.sleep(1)
        except urllib.error.HTTPError as e:
            if e.code == 404:
                off.append((id_, name, 'нет на 4sis.ru (карточка удалена)'))
                continue
            raise
        st, price, cur_p, old_p = stock_and_price(s)
        if old_p > cur_p > 0:
            promos.append((id_, cur_p, old_p))
        if st == '':
            errors += 1
            print('  не проверен %s %s — не разобрала наличие на %s' % (id_, name, card))
        elif 'нет в наличии' in st.lower():
            off.append((id_, name, 'на 4sis.ru «%s»' % st))
        elif how != 'поиск' and in_listing(card) is False:
            # карточка жива, но товара нет в каталоге 4sis.ru — призрак, решает человек
            ghosts.append((id_, name, how, card))
            print('  призрак %s %s — карточка есть, в каталоге 4sis.ru нет (%s)' % (id_, name, how))
        else:
            print('  оставляем %s %s — на 4sis.ru «%s», %d ₽ (%s)' % (id_, name, st, price, how))
            if price > 0 and id_ not in HOLD and how != 'похожий артикул':
                prices.append((id_, price))
    except Exception as e:
        errors += 1
        print('  не проверен %s %s — 4sis.ru не ответил: %s' % (id_, name, e))

# --- сбой 4sis.ru: не разобралось больше 20% карточек — ничего не меняем
if errors > max(10, len(cand) // 5):
    print('ОШИБКА: не проверено %d из %d — 4sis.ru не отвечает, ничего не выключаю' % (errors, len(cand)))
    off = []

if len(off) > LIMIT and not FORCE:
    print('ОШИБКА: на выключение %d товаров — больше %d, похоже на сбой, ничего не выключаю' % (len(off), LIMIT))
    for id_, name, why in off:
        print('  %s %s — %s' % (id_, name, why))
    off = []
for id_, name, why in off:
    print('  выключить %s %s — %s' % (id_, name, why))
io.open(args[1], 'w', encoding='utf-8').write(','.join(i for i, _, _ in off))
io.open(args[2], 'w', encoding='utf-8').write(''.join('%s\t%d\n' % p for p in prices))
if len(args) > 3:
    io.open(args[3], 'w', encoding='utf-8').write(''.join('%s\t%d\t%d\n' % p for p in promos))
if len(args) > 5:
    with io.open(args[5], 'w', encoding='utf-8') as fh:
        for g in ghosts:
            fh.write('%s\t%s\tпризрак\t%s\t%s\n' % (g[0], g[1], g[3], g[2]))
        for s in similar:
            fh.write('%s\t%s\tпохожий\t%s\t%s\n' % (s[0], s[1], s[3], s[2]))
print('Итого: выключить %d, призраков %d, похожих %d, цен %d, не проверено %d' % (len(off), len(ghosts), len(similar), len(prices), errors))
