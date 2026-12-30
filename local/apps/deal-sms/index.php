<?php
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://api.bitrix24.com; connect-src 'self' https://latitudo.bitrix24.ru https://*.bitrix24.com; style-src 'self'; frame-ancestors https://latitudo.bitrix24.ru; base-uri 'none'; form-action 'self'");
// Hosting serves *.js and *.css with Cache-Control: max-age=2592000 (30 days).
// A versioned URL is the only reliable way to deliver a fresh script after a
// release without changing the site-wide cache. The hash follows every change.
$assetVersion = static function (string $file): string {
    $path = __DIR__ . '/' . $file;
    return is_file($path) ? substr((string)hash_file('sha256', $path), 0, 12) : '0';
};
?>
<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>SMS из CRM</title><link rel="stylesheet" href="app.css?v=<?= $assetVersion('app.css') ?>">
<script src="https://api.bitrix24.com/api/v1/" defer></script><script src="composer.js?v=<?= $assetVersion('composer.js') ?>" defer></script><script src="app.js?v=<?= $assetVersion('app.js') ?>" defer></script></head>
<body><main>
<header><p class="eyebrow">ЛАТИТУДО · БИТРИКС24</p><h1>SMS клиенту</h1><p id="context">Подключаемся к карточке…</p><button id="access-open" type="button" class="secondary" hidden>Доступ сотрудников</button></header>
<noscript>Для работы внутри Битрикс24 включите JavaScript. Без него отправка недоступна.</noscript>
<p id="notice" role="status" aria-live="polite"></p>
<section id="install" hidden><h2>Установка SMS в карточки CRM</h2><p>Добавьте вкладку и пункт «SMS Latitudo» в меню «Ещё» над историей сделок, контактов, компаний и лидов.</p><p id="app-code"></p><button id="bind" type="button">Добавить SMS в карточки</button><h2>Настройки</h2><div class="dialog-toolbar"><button id="install-access" type="button" class="secondary">Доступ сотрудников</button><button id="install-templates" type="button" class="secondary">Шаблоны SMS</button><button id="install-provider" type="button" class="secondary">Подключить SMS-провайдера</button></div></section>
<form id="sms" action="api.php" method="post" hidden>
<div class="compose-top">
<p id="sender" class="sender" role="status"></p>
<select id="phone" name="phone" required aria-label="Получатель" aria-describedby="phone-help"><option value="">Выберите номер</option></select>
<button id="templates-open" type="button" aria-haspopup="dialog" aria-controls="templates-popover"><svg class="icon" viewBox="0 0 20 20" aria-hidden="true" focusable="false"><path d="M6 2.75h5.4L15.25 6.6v10.65H6z" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/><path d="M11.4 2.75V6.6h3.85" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/><path d="M8.2 10.2h4.6M8.2 13.2h4.6" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>Шаблоны</button>
</div>
<p id="selected-phone" role="status"></p>
<p id="phone-help" class="hint">Номера контактов и компании. Некорректные номера исправьте в CRM.</p>
<label for="content" class="hint">Текст сообщения</label>
<textarea id="content" name="content" rows="4" maxlength="2000" required aria-describedby="length count-help" placeholder="Введите текст SMS"></textarea>
<div class="counter-row"><p id="length" class="counter">Символов: 0 / 1000 · Расчётно SMS: 0</p><button id="length-help" type="button" class="link-button" aria-haspopup="dialog" aria-controls="length-dialog">Памятка про длину SMS</button></div>
<p id="count-help" class="hint">Кириллица и эмодзи занимают больше места. Число SMS ориентировочное — зависит от телефона и оператора.</p>
<div class="compose-bottom">
<button id="send" type="submit">Отправить</button>
<p id="compose-hint" class="hint"></p>
</div>
</form>
<section id="journal" hidden><div class="section-heading"><h2>Переписка по SMS</h2><button id="reload" class="secondary" type="button">Обновить список</button></div><p class="hint">Входящие приходят, пока телефон-шлюз в сети. Статус доставки проверяется кнопкой у отправленного сообщения.</p><div id="history"></div></section>
</main>
<div id="templates-popover" popover role="dialog" aria-labelledby="templates-title">
<div class="section-heading"><h2 id="templates-title">Шаблоны SMS</h2><div class="dialog-toolbar"><button id="template-add" type="button">Новый шаблон</button><button id="templates-close" type="button" class="secondary">Закрыть</button></div></div>
<label for="templates-search">Поиск по названию и тексту</label><input type="search" id="templates-search" autofocus>
<div id="templates-list"></div><p id="templates-empty" class="hint" role="status"></p>
</div>
<dialog id="replace-dialog" aria-labelledby="replace-title" aria-describedby="replace-help">
<h1 id="replace-title">Заменить введённый текст?</h1><p id="replace-help">Ваш текст будет заменён выбранным шаблоном. Сообщение не отправится автоматически.</p>
<p id="template-preview"></p><form method="dialog" class="dialog-actions"><button value="cancel" class="secondary" autofocus>Оставить мой текст</button><button value="replace">Заменить текст</button></form>
</dialog>
<dialog id="length-dialog" aria-labelledby="length-title">
<h1 id="length-title">Памятка про длину SMS</h1>
<p>По международному стандарту 1 SMS — это 160 латинских символов или 70 русских. Если сообщение длиннее, оно разбивается на несколько SMS: тогда в каждой части помещается 153 латинских или 67 русских символов.</p>
<p>Считаются все символы: пробелы, знаки препинания, переносы строк. На телефоне получателя части склеиваются в одно сообщение, но оператор тарифицирует их как отдельные SMS.</p>
<p>Пример: 161 латинский символ — уже 2 SMS, 71 русский — тоже 2 SMS. Число в счётчике ориентировочное и зависит от набора символов.</p>
<p>Одно сообщение в приложении может занимать не больше 5 SMS: при длинном тексте приложение попросит его сократить.</p>
<form method="dialog" class="dialog-actions"><button>Закрыть</button></form>
</dialog>
<dialog id="template-edit-dialog" aria-labelledby="template-edit-title">
<h1 id="template-edit-title">Шаблон SMS</h1>
<label for="template-title">Название</label><input id="template-title" maxlength="200" required>
<label for="template-text">Текст</label><textarea id="template-text" rows="5" maxlength="1000" required></textarea>
<p id="template-error" class="hint" role="status"></p>
<div class="dialog-actions"><button id="template-cancel" type="button" class="secondary">Отмена</button><button id="template-save" type="button">Сохранить</button></div>
</dialog>
<dialog id="access-dialog" aria-labelledby="access-title">
<div class="section-heading"><h1 id="access-title">Доступ сотрудников</h1><form method="dialog"><button value="cancel" class="secondary">Закрыть</button></form></div>
<fieldset class="access-mode"><legend>Кому можно отправлять SMS</legend>
<label><input type="radio" name="access-mode" value="allowlist"> Только выбранным сотрудникам</label>
<label><input type="radio" name="access-mode" value="all_employees"> Всем активным сотрудникам</label>
</fieldset>
<p id="access-error" class="hint" role="status"></p>
<div id="access-list"></div>
</dialog>
</body></html>
