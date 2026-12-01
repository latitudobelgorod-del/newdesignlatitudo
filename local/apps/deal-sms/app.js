'use strict';
const el = id => document.getElementById(id);
let deal = 0;
let entityType = 'deal';
const placements = {
    CRM_DEAL_DETAIL_TAB: 'deal', CRM_CONTACT_DETAIL_TAB: 'contact',
    CRM_COMPANY_DETAIL_TAB: 'company', CRM_LEAD_DETAIL_TAB: 'lead',
    CRM_DEAL_DETAIL_ACTIVITY: 'deal', CRM_CONTACT_DETAIL_ACTIVITY: 'contact',
    CRM_COMPANY_DETAIL_ACTIVITY: 'company', CRM_LEAD_DETAIL_ACTIVITY: 'lead'
};
let busy = false;
let operation = null;
let templates = [];
let pendingTemplate = null;
let editingTemplateId = 0;
const notice = text => { el('notice').textContent = text; };
function updateCount() {
    const count = SmsComposer.count(el('content').value);
    el('length').textContent = `Символов: ${count.characters} / 1000 · Расчётно SMS: ${count.parts} · ${count.encoding}`;
    return count;
}
function applyTemplate(item) {
    if (busy) return;
    el('content').value = item.text;
    el('content').setCustomValidity('');
    updateCount();
    notice('Шаблон вставлен. Проверьте текст и получателя перед отправкой.');
}
function renderTemplates() {
    const query = el('templates-search').value.trim().toLocaleLowerCase('ru-RU');
    const matches = templates.filter(item => (item.title + ' ' + item.text).toLocaleLowerCase('ru-RU').includes(query));
    el('templates-list').replaceChildren();
    el('templates-empty').textContent = matches.length ? '' : templates.length ? 'По вашему запросу шаблоны не найдены.' : 'Шаблоны пока не добавлены.';
    for (const item of matches) {
        const row = document.createElement('div'); row.className = 'template-item';
        const button = document.createElement('button'); button.type = 'button'; button.className = 'template-option';
        const title = document.createElement('strong'); title.textContent = item.title;
        const preview = document.createElement('span'); preview.textContent = Array.from(item.text).slice(0, 140).join('') + (Array.from(item.text).length > 140 ? '…' : '');
        button.append(title, preview);
        button.addEventListener('click', () => {
            if (busy) return;
            if (el('content').value.trim() && el('content').value !== item.text) {
                pendingTemplate = item;
                el('template-preview').textContent = item.text;
                el('replace-dialog').returnValue = '';
                el('replace-dialog').showModal();
            } else { el('templates-dialog').close(); applyTemplate(item); }
        });
        const actions = document.createElement('div'); actions.className = 'template-actions';
        const edit = document.createElement('button'); edit.type = 'button'; edit.className = 'link-button'; edit.textContent = 'Изменить';
        edit.addEventListener('click', () => openTemplateEditor(item));
        const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'link-button danger'; remove.textContent = 'Удалить';
        remove.addEventListener('click', () => removeTemplate(item));
        actions.append(edit, remove);
        row.append(button, actions);
        el('templates-list').append(row);
    }
}

function openTemplateEditor(item) {
    editingTemplateId = item ? Number(item.id) || 0 : 0;
    el('template-edit-title').textContent = editingTemplateId ? 'Изменить шаблон' : 'Новый шаблон';
    el('template-title').value = item ? item.title : '';
    el('template-text').value = item ? item.text : '';
    el('template-error').textContent = '';
    el('template-edit-dialog').showModal();
    el('template-title').focus();
}

async function removeTemplate(item) {
    if (!window.confirm('Удалить шаблон «' + item.title + '»?')) return;
    try {
        await request('templates_delete', { id: item.id });
        templates = await request('templates');
        renderTemplates();
        notice('Шаблон удалён.');
    } catch (error) { notice(error.message); }
}
el('templates-open').addEventListener('click', () => {
    if (busy) return;
    el('templates-search').value = '';
    renderTemplates();
    el('templates-dialog').showModal();
});
el('templates-search').addEventListener('input', renderTemplates);
el('length-help').addEventListener('click', () => el('length-dialog').showModal());
el('template-add').addEventListener('click', () => openTemplateEditor(null));
el('template-cancel').addEventListener('click', () => el('template-edit-dialog').close());
el('template-save').addEventListener('click', async () => {
    const title = el('template-title').value.trim();
    const text = el('template-text').value.trim();
    if (!title || !text) { el('template-error').textContent = 'Заполните название и текст шаблона.'; return; }
    el('template-save').disabled = true;
    el('template-error').textContent = '';
    try {
        await request('templates_save', { id: editingTemplateId, title, text });
        el('template-edit-dialog').close();
        templates = await request('templates');
        renderTemplates();
        notice('Шаблон сохранён.');
    } catch (error) { el('template-error').textContent = error.message; }
    finally { el('template-save').disabled = false; }
});

async function openAccess() {
    try { renderAccess(await request('access_list')); el('access-dialog').showModal(); }
    catch (error) { notice(error.message); }
}
function renderAccess(data) {
    el('access-error').textContent = '';
    for (const input of document.querySelectorAll('input[name="access-mode"]')) {
        input.checked = input.value === data.mode;
    }
    el('access-list').replaceChildren();
    for (const employee of data.employees) {
        const row = document.createElement('div'); row.className = 'access-row';
        const allowed = document.createElement('label'); allowed.className = 'access-check';
        const allowedInput = document.createElement('input'); allowedInput.type = 'checkbox'; allowedInput.checked = !!employee.allowed;
        allowedInput.addEventListener('change', async () => {
            allowedInput.disabled = true;
            try { await request('access_set', { employee: employee.id, allowed: allowedInput.checked }); el('access-error').textContent = ''; }
            catch (error) { el('access-error').textContent = error.message; allowedInput.checked = !allowedInput.checked; }
            finally { allowedInput.disabled = false; }
        });
        const name = document.createElement('span'); name.textContent = employee.name;
        allowed.append(allowedInput, name);
        const admin = document.createElement('label'); admin.className = 'access-check access-admin';
        const adminInput = document.createElement('input'); adminInput.type = 'checkbox'; adminInput.checked = !!employee.admin;
        adminInput.addEventListener('change', async () => {
            adminInput.disabled = true;
            try {
                await request('access_admin', { employee: employee.id, admin: adminInput.checked });
                el('access-error').textContent = '';
                renderAccess(await request('access_list'));
            } catch (error) { el('access-error').textContent = error.message; adminInput.checked = !adminInput.checked; }
            finally { adminInput.disabled = false; }
        });
        const adminText = document.createElement('span'); adminText.textContent = 'администратор';
        admin.append(adminInput, adminText);
        row.append(allowed, admin);
        el('access-list').append(row);
    }
}
el('access-open').addEventListener('click', openAccess);
for (const accessMode of document.querySelectorAll('input[name="access-mode"]')) {
    accessMode.addEventListener('change', async () => {
        if (!accessMode.checked) return;
        try {
            await request('access_mode', { mode: accessMode.value });
            el('access-error').textContent = '';
            renderAccess(await request('access_list'));
        } catch (error) { el('access-error').textContent = error.message; }
    });
}
el('replace-dialog').addEventListener('close', () => {
    const replace = el('replace-dialog').returnValue === 'replace';
    el('replace-dialog').returnValue = '';
    const item = pendingTemplate; pendingTemplate = null;
    if (replace && item && !busy) { el('templates-dialog').close(); applyTemplate(item); }
});
updateCount();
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
let lastRows = [];
let pollTimer = null;
const POLL_MS = 20000;
function isPending(row) {
    if (!(Number(row.provider_id || 0) > 0)) return false;
    if (['delivered', 'failed', 'expired'].includes(String(row.state || '').toLowerCase())) return false;
    return Number(row.created || 0) > Math.floor(Date.now() / 1000) - 3600;
}
function ensurePolling() {
    const pending = lastRows.some(isPending);
    if (pending && !pollTimer) { pollTimer = setInterval(pollOnce, POLL_MS); }
    if (!pending && pollTimer) { clearInterval(pollTimer); pollTimer = null; }
}
async function pollOnce() {
    if (document.visibilityState !== 'visible' || busy) return;
    try { renderHistory(await request('refresh_pending')); } catch (error) { /* manual refresh is still available */ }
}
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') pollOnce(); });

function renderHistory(rows) {
    lastRows = rows;
    el('history').replaceChildren();
    if (!rows.length) { el('history').textContent = 'Из этого приложения SMS ещё не отправлялись.'; ensurePolling(); return; }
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
    ensurePolling();
}
async function history() { renderHistory(await request('history')); }
el('reload').addEventListener('click', async () => {
    el('reload').disabled = true;
    try { await history(); } catch (error) { notice(error.message); } finally { el('reload').disabled = false; }
});
el('sms').addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    const count = updateCount();
    el('content').setCustomValidity(count.characters > 1000 ? 'Сократите текст до 1000 символов.' : '');
    if (!el('sms').reportValidity()) return;
    const phone = el('phone').value, content = count.text;
    if (!content) { el('content').setCustomValidity('Введите текст сообщения.'); el('content').reportValidity(); return; }
    // Keep the same key after a lost response; no automatic POST retries.
    if (!operation || operation.phone !== phone || operation.content !== content) operation = { id: crypto.randomUUID(), phone, content };
    busy = true; el('send').disabled = true; el('phone').disabled = true; el('content').disabled = true; el('templates-open').disabled = true;
    notice('Передаём сообщение…');
    let clearAfter = false;
    try {
        const row = await request('send', operation);
        notice(row.status_label + (Number(row.timeline_ok) ? '' : '. Обновление истории карточки не подтверждено.'));
        await history();
        clearAfter = !['blocked', 'uncertain'].includes(String(row.state).toLowerCase());
    } catch (error) { notice(error.message); }
    finally {
        busy = false; el('send').disabled = false; el('phone').disabled = false; el('content').disabled = false; el('templates-open').disabled = false;
        // Never leave a sent text ready for an accidental repeat; keep it on failures.
        if (clearAfter) { operation = null; el('content').value = ''; updateCount(); el('content').focus(); }
    }
});
el('content').addEventListener('input', () => { el('content').setCustomValidity(''); updateCount(); });
el('bind').addEventListener('click', async () => {
    el('bind').disabled = true;
    notice('Устанавливаем привязки…');
    const done = [];
    const failed = [];
    try {
        const handler = new URL('index.php', location.href).href;
        const bindings = await call('placement.get');
        for (const placement of Object.keys(placements)) {
            if (bindings.some(item => (item.placement ?? item.PLACEMENT) === placement && (item.handler ?? item.HANDLER) === handler)) { done.push(placement); continue; }
            try {
                await call('placement.bind', { PLACEMENT: placement, HANDLER: handler,
                    TITLE: placement.endsWith('_ACTIVITY') ? 'SMS Латитудо' : 'SMS' });
                done.push(placement);
            } catch (error) { failed.push(placement + ' (' + error.message + ')'); }
        }
        if (failed.length) {
            notice('Установлено ' + done.length + ' из ' + Object.keys(placements).length + '. Не удалось: ' + failed.join('; '));
            el('bind').disabled = false;
            return;
        }
        notice('Вкладки SMS и пункты «SMS Латитудо» в меню «Ещё» установлены (' + done.length + ' из ' + Object.keys(placements).length + '). Откройте карточку заново.');
        BX24.installFinish();
    } catch (error) {
        notice('Ошибка установки: ' + error.message + (failed.length ? '. Не удалось: ' + failed.join('; ') : ''));
        el('bind').disabled = false;
    }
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
        templates = (data.templates || []).filter(item => typeof item.title === 'string' && typeof item.text === 'string');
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
        el('access-open').hidden = !data.can_manage_access;
        renderHistory(data.history);
        if (!data.recipients.length) notice(entityType === 'deal' ? 'Нет подходящих номеров. Добавьте телефон с кодом страны в связанный контакт или компанию.' : 'Нет подходящих номеров. Добавьте телефон с кодом страны в эту карточку.');
        else if (data.test_mode) notice('Тестовый режим: отправка только на согласованный номер.');
    } catch (error) { notice(error.message); }
});
