# Техпаспорт Latitudo Солид-152 152х20: карточки товара и страница бренда (28.12.2026)

Задача Ирины: добавить PDF «Технический паспорт Террасная доска Latitudo Солид-152 152×20.pdf»
во все четыре цвета линии Солид-152 и на страницу бренда LATITUDO.

## Что сделано

Документ заведён в ИБ 13 «Лицензии и сертификаты» — как паспорта Евро (35641) и Нео (35626):

- ID документа: 35658, ID файла: 169696.
- Файл: `upload/iblock/a61/fxqmv2h190ps2s896pvrngfcyhi9azas.pdf`, 171 939 байт,
  md5 `c5f9d4181c3969860d08373e1681855a` (исходник Ирины с рабочего стола).
- Название: «Технический паспорт Террасная доска Latitudo Солид-152 152х20»;
  код `tekhnicheskiy-pasport-terrasnaya-doska-latitudo-solid-152-152kh20`.
- `SORT=2` (после «Гарантии», SORT=1), `BRAND=24936` (LATITUDO) — попал в блок «Документация»
  на `/brands/latitudo/`.
- `INSTRUCTIONS_FILE` дописан четырём товарам ИБ 19, не заменяя прежние документы:
  28005 Венге, 28006 Графит, 28007 Орех, 28008 Серый (в карточках стало по 4 документа).

Скрипт: `tools/nd_solid_passport.php` (check | apply | rollback), повторяет
`tools/nd_euro_passport.php`. На проде лежит вне www:
`/var/www/u0916578/data/nd_solid_passport/`.

## Проверки

- Все 4 карточки и `/brands/latitudo/`: на страницах есть «Технический паспорт Террасная
  доска Latitudo Солид-152 152х20», у карточек по 4 ссылки «Скачать PDF», у бренда 11.
- PDF по ссылке с прода: HTTP 200, Content-Type application/pdf, 171 939 байт, md5 совпал.
- Кеш компонентов чистить не потребовалось: хватило `CIBlock::clearIblockTagCache(13/19)`.

## Откат

Бэкап связей: `/var/www/u0916578/data/nd_solid_passport/backup-20261228.json`
(списки `INSTRUCTIONS_FILE` четырёх товаров, ID элемента и файла).

```
cd /var/www/u0916578/data/nd_solid_passport
php nd_solid_passport.php /var/www/u0916578/data/www/latitudo.ru rollback backup-20261228.json
```
