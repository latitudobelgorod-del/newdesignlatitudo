'use strict';
const el = id => document.getElementById(id);
let deal = 0;
let entityType = 'deal';
const placements = {
    CRM_DEAL_DETAIL_TAB: 'deal', CRM_CONTACT_DETAIL_TAB: 'contact',
    CRM_COMPANY_DETAIL_TAB: 'company', CRM_LEAD_DETAIL_TAB: 'lead'
};
let busy = false;
let operation = null;
const notice = text => { el('notice').textContent = text; };
el('phone').addEventListener('change', () => {
    el('selected-phone').textContent = el('phone').value ? 'SMS будет отправлено на ' + el('phone').value : '';
});
const call = (method, params = {}) => new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('Битрикс24 не ответил. Откройте вкладку заново.')), 20000);
    BX24.callMethod(method, params, result => {
        clearTimeout(timer);
        if (result.error()) reject(new Error('Битрикс24 отклонил действие. Проверьте права приложения.'));
        else resolve(result.data());
    });
});
async function request(action, fields = {}) {
    let auth = BX24.getAuth();
    if (!auth) { await call('app.info'); auth = BX24.getAuth(); }
    if (!auth || auth.domain !== 'latitudo.bitrix24.ru') throw new Error('Откройте приложение в latitudo.bitrix24.ru.');
    const response = await fetch('api.php', { method: 'POST', credentials: 'omit',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ...fields, action, entity_id: deal, entity_type: entityType, token: auth.access_token }) });
    let result;
    try { result = await response.json(); } catch { throw new Error('Нет ответа сервера. Проверьте историю перед повтором.'); }
    if (!response.ok || result.error) throw new Error(result.error || 'Ошибка сервера.');
    return result.data;
}
function renderHistory(rows) {
    el('history').replaceChildren();
    if (!rows.length) { el('history').textContent = 'Из этого приложения SMS ещё не отправлялись.'; return; }
    for (const row of rows) {
        const article = document.createElement('article'); article.className = 'message';
        const title = document.createElement('strong'); title.textContent = row.phone + ' · ' + row.status_label;
        const meta = document.createElement('small'); meta.textContent = new Date(Number(row.created) * 1000).toLocaleString('ru-RU') + ' · сотрудник #' + row.employee;
        const body = document.createElement('p'); body.textContent = row.content;
        article.append(title, meta, body);
        if (!Number(row.timeline_ok)) {
            const warning = document.createElement('p'); warning.textContent = 'Обновление истории карточки не подтверждено. Проверка статуса повторит обновление без отправки SMS.'; article.append(warning);
        }
        const button = document.createElement('button'); button.type = 'button'; button.className = 'secondary'; button.textContent = 'Проверить статус';
        button.addEventListener('click', async () => {
            button.disabled = true;
            try { const result = await request('refresh', { id: row.id }); notice(result.status_label); await history(); }
            catch (error) { notice(error.message); } finally { button.disabled = false; }
        });
        article.append(button); el('history').append(article);
    }
}
async function history() { renderHistory(await request('history')); }
el('reload').addEventListener('click', async () => {
    el('reload').disabled = true;
    try { await history(); } catch (error) { notice(error.message); } finally { el('reload').disabled = false; }
});
el('sms').addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !el('sms').reportValidity()) return;
    const phone = el('phone').value, content = el('content').value.trim();
    if (!content) { el('content').setCustomValidity('Введите текст сообщения.'); el('content').reportValidity(); return; }
    // Keep the same key after a lost response; no automatic POST retries.
    if (!operation || operation.phone !== phone || operation.content !== content) operation = { id: crypto.randomUUID(), phone, content };
    busy = true; el('send').disabled = true; el('phone').disabled = true; el('content').disabled = true;
    notice('Передаём сообщение…');
    try {
        const row = await request('send', operation);
        notice(row.status_label + (Number(row.timeline_ok) ? '' : '. Обновление истории карточки не подтверждено.'));
        await history();
    } catch (error) { notice(error.message); }
    finally { busy = false; el('send').disabled = false; el('phone').disabled = false; el('content').disabled = false; }
});
el('content').addEventListener('input', () => el('content').setCustomValidity(''));
el('bind').addEventListener('click', async () => {
    el('bind').disabled = true;
    try {
        const handler = new URL('index.php', location.href).href;
        const bindings = await call('placement.get');
        for (const placement of Object.keys(placements)) {
            if (!bindings.some(item => (item.placement ?? item.PLACEMENT) === placement && (item.handler ?? item.HANDLER) === handler)) {
                await call('placement.bind', { PLACEMENT: placement, HANDLER: handler, TITLE: 'SMS' });
            }
        }
        notice('Вкладки установлены в сделках, контактах, компаниях и лидах. Откройте карточку заново.'); BX24.installFinish();
    } catch (error) { notice(error.message); el('bind').disabled = false; }
});
if (!window.BX24) notice('Не загрузилась библиотека Битрикс24. Проверьте соединение и откройте приложение заново.');
else BX24.init(async () => {
    try {
        const auth = BX24.getAuth();
        if (!auth || auth.domain !== 'latitudo.bitrix24.ru') throw new Error('Откройте приложение в вашем Битрикс24.');
        const placement = BX24.placement.info();
        deal = Number(placement.options?.ID || 0);
        entityType = placements[placement.placement];
        if (!entityType) {
            const app = await call('app.info');
            el('context').textContent = 'Настройка приложения';
            el('app-code').textContent = 'Код приложения для настройки сервера: ' + app.CODE;
            el('install').hidden = false; return;
        }
        if (!Number.isSafeInteger(deal) || deal < 1) throw new Error('Сначала сохраните карточку CRM, затем откройте вкладку SMS.');
        const data = await request('load');
        el('context').textContent = data.title;
        el('sender').textContent = 'Отправитель: ' + data.from;
        el('phone-help').textContent = entityType === 'deal'
            ? 'Номера связанных контактов и компании. Номера без кода страны или с добавочным нужно исправить в CRM.'
            : 'Телефоны этой карточки. Номера без кода страны или с добавочным нужно исправить в CRM.';
        for (const recipient of data.recipients) {
            const option = document.createElement('option'); option.value = recipient.phone;
            option.textContent = recipient.labels.join(' / ') + ' — ' + recipient.phone; el('phone').append(option);
        }
        el('sms').hidden = !data.recipients.length; el('journal').hidden = false;
        renderHistory(data.history);
        if (!data.recipients.length) notice(entityType === 'deal' ? 'Нет подходящих номеров. Добавьте телефон с кодом страны в связанный контакт или компанию.' : 'Нет подходящих номеров. Добавьте телефон с кодом страны в эту карточку.');
        else if (data.test_mode) notice('Тестовый режим: отправка только на согласованный номер.');
    } catch (error) { notice(error.message); }
});
