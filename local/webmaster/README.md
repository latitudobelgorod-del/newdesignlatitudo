# Яндекс Вебмастер: подключение по API

Читаем данные Вебмастера по API v4 и сверяем со списком поддоменов проекта.
Скрипт **только читает** — ничего в Вебмастере не меняет.

## 1. Получить токен

1. Открыть <https://oauth.yandex.ru/client/new> и заполнить:
   - **Название** — любое, например `latitudo-webmaster`;
   - **Платформа** — веб-сервисы;
   - **Redirect URI** — `https://oauth.yandex.ru/verification_code`;
   - **Доступ к данным** — `webmaster:hostinfo` и `webmaster:verify`.
2. Создать приложение и скопировать **ClientID**.
3. Открыть в браузере под аккаунтом-владельцем:
   `https://oauth.yandex.ru/authorize?response_type=token&client_id=<ClientID>`
4. Скопировать `access_token` со страницы и сохранить его в файл
   `local/webmaster/token.txt` (одна строка, без кавычек и пробелов).

Токен живёт **6 месяцев**. Продлить — открыть ссылку из п. 3 ещё раз.
Файл `token.txt` в Git не попадает (см. `.gitignore`).

## 2. Запустить аудит

```powershell
C:\OSPanel\modules\PHP-8.2\php.exe local\tools\webmaster_audit.php
```

Ключи:

| Ключ | Что делает |
|---|---|
| `--owners` | дополнительно запрашивает владельцев каждого сайта (+1 запрос на сайт) |
| `--json` | печатает только машинный отчёт, без таблицы |

Отчёт сохраняется в `local/webmaster/reports/audit-<дата>.json` и `latest.json`
(папка вне Git). Код возврата: `0` — ок, `2` — нет токена, `3` — ошибка API.

## 3. Разбор проблем по поддоменам

```powershell
C:\OSPanel\modules\PHP-8.2\php.exe local\tools\webmaster_problems.php
```

Скрипт берёт из аккаунта хосты семейств **latitudo.ru** и **easydecking.ru**,
для каждого запрашивает `summary`, `diagnostics` и дерево `sitemaps` (включая
дочерние файлы), считает агрегаты и пишет:

- `local/webmaster/reports/problems-<дата>.md` — сводка для человека;
- `local/webmaster/reports/problems-<дата>.json` и `problems-latest.json` — данные.

Ключи: `--limit=5` (только первые 5 хостов), `--json` (только JSON в stdout).
Скрипт только читает; запросы идут по одному хосту с паузами.

## 4. Чего API не умеет

Выдать права пользователю на сайт через API **нельзя**: в v4 есть только
`GET /user/{id}/hosts/{host-id}/owners` — список тех, кто уже подтвердил права.
Делегирование делается в интерфейсе: **Настройки → Права доступа → логин → роль →
Добавить**.

Важно: выданные права активируются, когда получатель сам добавит сайт в свой
Вебмастер (при уже выданных правах подтверждение мгновенное).

## 5. Excel со ссылками «Права доступа»

`tools/webmaster-access/build_access_xlsx.py` собирает файл
`Права доступа — Вебмастер.xlsx` из `local/webmaster/reports/problems-latest.json`:
по строке на каждый хост семейств latitudo.ru и easydecking.ru, ссылка вида
`https://webmaster.yandex.ru/site/<host_id>/settings/access/` (хост-специфичный адрес
раздела «Настройки → Права доступа»).

```powershell
python tools/webmaster-access/build_access_xlsx.py
```

Нужен `openpyxl`. Запускать после свежего `webmaster_problems.php`, чтобы в файл
попал актуальный список хостов. Сам `.xlsx` лежит в корне рабочей копии и в Git
не попадает.
