# Письмо об изменениях раздела «Распродажа» после сверки с фидом (nd_sale_sync.php → report.json).
# --print – показать, не отправляя; --only-new – только письмо со списком новых; --daily – суточный прогон
# (04:25): тогда письмо уходит и без изменений, если в разделе есть товары без фото (Ирина, 07.12.2026).
# Шлём только когда есть что сказать: новые товары, выключенные/включённые, ошибка (Ирина, 26.10.2026).
# Цены и остатки меняются часто — они в журнале на сервере, в письмо идут, только если письмо и так уходит.
import io, json, subprocess, sys
from email.mime.text import MIMEText
from email.header import Header

TO = 'content@latitudo.ru'
# список новых товаров – ещё и всем продавцам (Ирина, 13.11.2026); --to=<адрес> – только на этот адрес
TO_NEW = 'content@latitudo.ru, sales-team@latitudo.ru'
FROM = 'info@latitudo.ru'
# ссылки на товар: на сайте (Ирина, 13.11.2026) и в админке
SITE = 'https://latitudo.ru/catalog/rasprodazha/%s/'
ADMIN = 'https://latitudo.ru/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=19&type=aspro_next_catalog&ID=%s'
rep = json.load(io.open(sys.argv[1], encoding='utf-8'))
daily = '--daily' in sys.argv
nophoto = rep.get('nophoto') or []
if not (rep['created'] or rep['deactivated'] or rep['activated'] or rep['error'] or (daily and nophoto)):
    sys.exit(0)

L = ['Сверка раздела «Распродажа» (https://latitudo.ru/catalog/rasprodazha/) с фидом',
     'https://metatool.ru/api/feeds/latitudo-rasprodazha.json — ' + rep['date'] + '.', '']
if rep['error']:
    L += ['ОШИБКА: ' + rep['error'], 'На сайте ничего не изменено.', '']
if rep['created']:
    L += ['Заведены новые товары: %d (добавлены в акцию «Распродажа остатков»)' % len(rep['created'])]
    for c in rep['created']:
        L.append('  %s %s — %s ₽ → %s ₽, остаток %s%s' % (c['id'], c['name'], c['price'], c['sale'], c['total'],
                 ', фото с товара ' + c['photo'] if c['photo'] else ', БЕЗ ФОТО — нужно подобрать'))
        if c['id']:
            if c.get('code'):
                L.append('    на сайте: ' + SITE % c['code'])
            L.append('    в админке: ' + ADMIN % c['id'])
    L.append('')
# выключенный товар на сайте не открывается (404) — ему ссылка в админку
if rep['deactivated']:
    L += ['Выключены: %d' % len(rep['deactivated'])]
    for c in rep['deactivated']:
        L += ['  %s %s — %s' % (c['id'], c['name'], c['why']), '    в админке: ' + ADMIN % c['id']]
    L.append('')
if rep['activated']:
    L += ['Включены снова: %d' % len(rep['activated'])]
    for c in rep['activated']:
        L.append('  %s %s — %s' % (c['id'], c['name'], c['why']))
        if c.get('code'):
            L.append('    на сайте: ' + SITE % c['code'])
    L.append('')
if rep['updated'] or rep['discounts']:
    L += ['Другие изменения:'] + ['  ' + x for x in rep['updated'] + rep['discounts']] + ['']
if nophoto:
    L += ['Товары в разделе без фото: %d — карточки и плитки в списке без картинки' % len(nophoto),
          'Подобрать фото: tools/sale-feed/nd_sale_photos.php (таблица источников XML_ID → ID товара).', '']
    for c in nophoto:
        L.append('  %s %s' % (c['id'], c['name'].replace('[Распродажа] ', '', 1)))
        if c.get('code'):
            L.append('    на сайте: ' + SITE % c['code'])
        L.append('    в админке: ' + ADMIN % c['id'])
    L.append('')
L += ['Отчёт на сервере: ' + rep['out']]

subj = 'Распродажа %s: новых %d, выключено %d, включено %d%s%s' % (
    rep['date'], len(rep['created']), len(rep['deactivated']), len(rep['activated']),
    ' — ОШИБКА' if rep['error'] else '', ', без фото %d' % len(nophoto) if (daily and nophoto) else '')


def money(v, kop=True):
    # 11600.5 -> «11 600,5»: тысячи через неразрывный пробел (Ирина, 13.11.2026), копейки без лишних нулей
    whole, frac = ('%.2f' % v).split('.')
    whole = '{:,}'.format(int(whole)).replace(',', ' ')
    frac = '' if frac == '00' else (frac if kop else frac.rstrip('0'))  # цена – 2 знака копеек, остаток – как есть
    return whole + (',' + frac if frac else '')


# Второе письмо – только список новых товаров со ссылками на сайт, чтобы переслать дальше (Ирина, 13.11.2026)
new = [c for c in rep['created'] if c['id'] and c.get('code')]
N = ['Новые товары в разделе «Распродажа» (https://latitudo.ru/catalog/rasprodazha/) – %s, %d шт.' % (rep['date'], len(new)), '']
for n, c in enumerate(new, 1):
    price = money(c['price']) + ' ₽' + ('' if c['sale'] == c['price'] else ', со скидкой ' + money(c['sale']) + ' ₽')
    N += ['%d. %s' % (n, c['name'].replace('[Распродажа] ', '', 1)), '   %s, остаток %s' % (price, money(c['total'], False)),
          '   ' + SITE % c['code'], '']
subjNew = 'Распродажа %s: новые товары на сайте latitudo.ru (%d)' % (rep['date'], len(new))
letters = ([] if '--only-new' in sys.argv else [(subj, L, TO)]) + ([(subjNew, N, TO_NEW)] if new else [])
force = next((a[5:] for a in sys.argv if a.startswith('--to=')), '')

for sj, body, to in letters:
    to = force or to
    if '--print' in sys.argv:  # проверка без отправки
        print('Кому: ' + to + '\n' + sj + '\n\n' + '\n'.join(body) + '\n' + '=' * 40)
        continue
    msg = MIMEText('\n'.join(body), 'plain', 'utf-8')
    msg['From'] = FROM
    msg['To'] = to
    msg['Subject'] = Header(sj, 'utf-8')
    subprocess.run(['/usr/sbin/sendmail', '-t', '-i', '-f', FROM], input=msg.as_bytes(), check=False)
