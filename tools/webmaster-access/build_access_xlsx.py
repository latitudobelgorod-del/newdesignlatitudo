# -*- coding: utf-8 -*-
"""Сборка Excel-файла со ссылками «Права доступа» по всем сайтам из отчёта Вебмастера.

Источник: local/webmaster/reports/problems-latest.json (то, что отдал API v4).
Результат: Права доступа — Вебмастер.xlsx в корне рабочей копии.
Запуск: python tools/webmaster-access/build_access_xlsx.py
"""
import json
from pathlib import Path

from openpyxl import Workbook
from openpyxl.formatting.rule import CellIsRule
from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
from openpyxl.utils import get_column_letter
from openpyxl.worksheet.datavalidation import DataValidation

ROOT = Path(__file__).resolve().parents[2]
SRC = ROOT / 'local' / 'webmaster' / 'reports' / 'problems-latest.json'
OUT = ROOT / 'Права доступа — Вебмастер.xlsx'

FAMILY_ORDER = ['latitudo.ru', 'easydecking.ru']
FAMILY_TITLES = {'latitudo.ru': 'latitudo.ru', 'easydecking.ru': 'easydecking.ru'}
EMAIL = 'as@latitudo.ru'
ROLE = 'Редактирование'

HEADER_FILL = PatternFill('solid', fgColor='1F3864')
HEADER_FONT = Font(color='FFFFFF', bold=True, size=11)
TITLE_FONT = Font(bold=True, size=16)
BOLD = Font(bold=True)
LINK_FONT = Font(color='0563C1', underline='single')
THIN = Side(style='thin', color='B4B4B4')
BORDER = Border(left=THIN, right=THIN, top=THIN, bottom=THIN)


def load_rows():
    data = json.loads(SRC.read_text(encoding='utf-8'))
    results = data['results']
    rows = []
    for r in results:
        fam = r['family']
        if fam not in FAMILY_ORDER:
            continue
        rows.append(r)
    rows.sort(key=lambda r: (
        FAMILY_ORDER.index(r['family']),
        0 if r['domain'] == r['family'] else 1,
        r['domain'],
    ))
    return data, rows


def build():
    data, rows = load_rows()
    wb = Workbook()

    # --- Инструкция ---------------------------------------------------------
    ws = wb.active
    ws.title = 'Инструкция'
    ws.column_dimensions['A'].width = 118
    ws['A1'] = f'Права доступа {EMAIL} в Яндекс Вебмастере'
    ws['A1'].font = TITLE_FONT
    ws['A1'].alignment = Alignment(vertical='center')
    ws.row_dimensions[1].height = 28

    lines = [
        ('', ''),
        ('Что это', 'b'),
        (f'Список {len(rows)} сайтов из аккаунта Вебмастера: latitudo.ru (основной домен и 77 поддоменов) '
         'и easydecking.ru (основной домен и 61 поддомен). Для каждого сайта — прямая ссылка на страницу '
         '«Настройки → Права доступа» этого сайта.', ''),
        ('', ''),
        ('Как выдать доступ', 'b'),
        (f'1. На листе «Права доступа» нажмите «Открыть» в колонке D (ссылка ведёт на страницу прав доступа '
         f'конкретного сайта). Колонка E содержит тот же адрес текстом.', ''),
        (f'2. В блоке «Список пользователей» введите логин или почту {EMAIL}.', ''),
        (f'3. Выберите роль «{ROLE}» и нажмите «Добавить».', ''),
        ('4. Отметьте результат в колонке F «Доступ выдан» — да / нет (в колонке есть выпадающий список).', ''),
        (f'5. Повторите для остальных строк. Удобно отфильтровать колонку F (пусто) или семейство в колонке B.', ''),
        ('', ''),
        ('Важно', 'b'),
        (f'После выдачи прав {EMAIL} должен сам войти в Вебмастер под своим Яндекс ID и добавить сайт в свои сайты '
         '(в разделе «Мои сайты»). Тогда права подтвердятся автоматически. Пока сайт не добавлен, в его аккаунте '
         'сайта не будет, хотя роль уже назначена.', ''),
        ('', ''),
        ('Общая страница прав доступа (текущий выбранный сайт)', 'b'),
        ('https://webmaster.yandex.ru/site/settings/access/', ''),
        ('', ''),
        ('Источник данных', 'b'),
        (f'Ответ API Яндекс Вебмастера v4 при аудите {data.get("generated_at", "")[:10]}. '
         'Отчёт: local/webmaster/reports/problems-latest.json. Сопоставление — по host_id из API.', ''),
        ('', ''),
        ('Примечание', 'b'),
        ('armavir.latitudo.ru есть в карте регионов проекта, но отсутствует в аккаунте Вебмастера (сейчас '
         'отдаёт главную latitudo.ru), поэтому в список не включён. В листе «Права доступа» — все сайты '
         'обоих семейств, которые есть в Вебмастере.', ''),
    ]
    r_idx = 3
    for text, kind in lines:
        if kind == 'b':
            ws.cell(row=r_idx, column=1, value=text).font = BOLD
        elif text:
            c = ws.cell(row=r_idx, column=1, value=text)
            c.alignment = Alignment(wrap_text=True, vertical='top')
            ws.row_dimensions[r_idx].height = None
        r_idx += 1

    # --- Лист со ссылками ---------------------------------------------------
    wl = wb.create_sheet('Права доступа')
    headers = [
        '№',
        'Семейство',
        'Домен',
        'Ссылка «Права доступа»',
        'URL страницы «Права доступа»',
        f'Доступ {EMAIL} выдан',
        'Роль',
        'Подтверждён в Вебмастере',
        'Страниц в поиске',
        'Исключено',
        'Проблемы по Вебмастеру',
    ]
    widths = [6, 16, 34, 24, 78, 26, 15, 24, 16, 12, 52]
    for i, (h, w) in enumerate(zip(headers, widths), start=1):
        c = wl.cell(row=1, column=i, value=h)
        c.fill = HEADER_FILL
        c.font = HEADER_FONT
        c.alignment = Alignment(wrap_text=True, vertical='center', horizontal='center')
        c.border = BORDER
        wl.column_dimensions[get_column_letter(i)].width = w
    wl.row_dimensions[1].height = 34
    wl.freeze_panes = 'A2'

    for n, r in enumerate(rows, start=1):
        row = n + 1
        url = f"https://webmaster.yandex.ru/site/{r['host_id']}/settings/access/"
        summary = r.get('summary') or {}
        probs = ', '.join(sorted((r.get('problems') or {}).keys())) or '—'
        values = [
            n,
            FAMILY_TITLES.get(r['family'], r['family']),
            r['domain'],
            'Открыть',
            url,
            None,
            ROLE,
            'да' if r.get('verified') else 'нет',
            summary.get('searchable_pages_count'),
            summary.get('excluded_pages_count'),
            probs,
        ]
        for i, v in enumerate(values, start=1):
            c = wl.cell(row=row, column=i, value=v)
            c.border = BORDER
            c.alignment = Alignment(vertical='center', wrap_text=(i == 11))
        link_cell = wl.cell(row=row, column=4)
        link_cell.hyperlink = url
        link_cell.font = LINK_FONT
        link_cell.alignment = Alignment(horizontal='center', vertical='center')
        wl.cell(row=row, column=5).font = Font(color='595959', size=9)
        wl.cell(row=row, column=9).alignment = Alignment(horizontal='center', vertical='center')
        wl.cell(row=row, column=10).alignment = Alignment(horizontal='center', vertical='center')
        wl.cell(row=row, column=8).alignment = Alignment(horizontal='center', vertical='center')
        if len(probs) > 42:
            wl.row_dimensions[row].height = 30

    last = len(rows) + 1
    wl.auto_filter.ref = f'A1:K{last}'

    # Выпадающий список «да/нет» в колонке F
    dv = DataValidation(type='list', formula1='"да,нет"', allow_blank=True, showDropDown=False)
    dv.error = 'Выберите «да» или «нет»'
    dv.errorTitle = 'Недопустимое значение'
    dv.prompt = 'Отметьте, выдан ли доступ as@latitudo.ru'
    dv.promptTitle = 'Доступ выдан'
    wl.add_data_validation(dv)
    dv.add(f'F2:F{last}')

    # Подсветка: "да" — зелёным, страниц в поиске 0 — красным текстом
    green = PatternFill('solid', fgColor='C6EFCE')
    green_font = Font(color='006100')
    wl.conditional_formatting.add(
        f'F2:F{last}',
        CellIsRule(operator='equal', formula=['"да"'], fill=green, font=green_font),
    )
    red_font = Font(color='C00000', bold=True)
    wl.conditional_formatting.add(
        f'I2:I{last}',
        CellIsRule(operator='equal', formula=['0'], font=red_font),
    )

    OUT.parent.mkdir(parents=True, exist_ok=True)
    wb.save(OUT)
    print(f'Сохранено: {OUT}')
    print(f'Строк: {len(rows)}')


if __name__ == '__main__':
    build()
