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
const formatPhone = value => {
    const digits = String(value || '').replace(/\D/g, '');
    if (digits.length === 11 && digits[0] === '7') return `+7 ${digits.slice(1, 4)} ${digits.slice(4, 7)}-${digits.slice(7, 9)}-${digits.slice(9, 11)}`;
    return String(value || '');
};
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
            } else { el('templates-popover').hidePopover(); applyTemplate(item); }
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
function openTemplatesPanel(anchor) {
    const pop = el('templates-popover');
    if (pop.matches(':popover-open')) { return; }
    pop.showPopover();
    const rect = (anchor || el('templates-open')).getBoundingClientRect();
    pop.style.left = Math.max(8, Math.min(rect.right - pop.offsetWidth, window.innerWidth - pop.offsetWidth - 8)) + 'px';
    pop.style.top = Math.max(8, Math.min(rect.bottom + 6, window.innerHeight - pop.offsetHeight - 8)) + 'px';
}
el('templates-close').addEventListener('click', () => el('templates-popover').hidePopover());
el('templates-open').addEventListener('click', () => {
    if (busy) return;
    el('templates-search').value = '';
    renderTemplates();
    openTemplatesPanel(el('templates-open'));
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
async function openInstallTemplates() {
    try {
        templates = await request('templates');
        el('templates-search').value = '';
        renderTemplates();
        openTemplatesPanel(el('install-templates'));
    } catch (error) { notice(error.message); }
}
el('install-access').addEventListener('click', openAccess);
el('install-templates').addEventListener('click', openInstallTemplates);
el('install-provider').addEventListener('click', async () => {
    el('install-provider').disabled = true;
    try {
        await request('provider_register');
        notice('SMS-провайдер подключён. В карточке появится родная кнопка «СМС/WhatsApp».');
    } catch (error) { notice(error.message); }
    finally { el('install-provider').disabled = false; }
});
el('replace-dialog').addEventListener('close', () => {
    const replace = el('replace-dialog').returnValue === 'replace';
    el('replace-dialog').returnValue = '';
    const item = pendingTemplate; pendingTemplate = null;
    if (replace && item && !busy) { el('templates-popover').hidePopover(); applyTemplate(item); }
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

const ENTITY_BY_ID = { 1: 'lead', 2: 'deal', 3: 'contact', 4: 'company' };
const counterText = text => {
    const c = SmsComposer.count(text);
    return `Символов: ${c.characters} / 1000 · Расчётно SMS: ${c.parts} · ${c.encoding}`;
};

async function builtIn(entityId, entityTypeId) {
    const layout = blocks => ({ blocks, primaryButton: { title: 'Отправить сообщение' }, secondaryButton: { title: 'Отмена' } });
    const fail = text => {
        BX24.placement.call('setLayout', { blocks: { error: { type: 'text', properties: { value: text, color: 'danger' } } }, primaryButton: { title: 'Закрыть' } });
        BX24.placement.call('bindPrimaryButtonClickCallback', null, () => BX24.placement.call('finish'));
    };
    const type = ENTITY_BY_ID[entityTypeId];
    if (!type || entityId < 1) { fail('Не удалось определить карточку CRM. Откройте её заново.'); return; }
    deal = entityId; entityType = type;
    const data = await request('load');
    let phone = data.recipients.length ? data.recipients[0].phone : '';
    let content = '';
    const recipientValues = {};
    for (const r of data.recipients) {
        const name = String(r.labels[0] || '').replace(/\s·\s[^·]*$/, '').trim();
        recipientValues[r.phone] = '👤 ' + (name ? name + ' ' : '') + formatPhone(r.phone);
    }
    const templateValues = {};
    for (const t of data.templates) { templateValues[String(t.id)] = t.title; }
    const top = {
        sender: { type: 'text', properties: { value: 'LATITUDO · ' + formatPhone(data.from), size: 'sm', color: 'base_70' } },
        recipient: { type: 'dropdownMenu', properties: { values: recipientValues, style: 'outline' } }
    };
    if (Object.keys(templateValues).length) {
        top.templates = { type: 'dropdownMenu', properties: { values: { '': 'Шаблоны', ...templateValues }, style: 'outline' } };
    }
    const blocks = {
        top: { type: 'lineOfBlocks', properties: { blocks: top } },
        hint: { type: 'text', properties: { value: 'Телефоны этой карточки. Некорректные номера исправьте в CRM.', size: 'xs', color: 'base_60' } },
        content: { type: 'textarea', properties: { title: 'Текст сообщения', value: content, placeholder: 'Введите текст SMS', rows: 3 } },
        counter: { type: 'text', properties: { value: counterText(content), color: 'base_60', size: 'xs' } }
    };
    blocks.note = { type: 'text', properties: { value: 'Отправим сообщение с номера LATITUDO · ' + formatPhone(data.from), size: 'xs', color: 'base_60' } };
    blocks.status = { type: 'text', properties: { value: '', color: 'base_70', size: 'sm' }, visible: false };
    const setItem = (id, properties, visible) => BX24.placement.call('setLayoutItemState', { id, properties, ...(visible === undefined ? {} : { visible }) });
    const setStatus = (text, color) => setItem('status', { value: text, color: color }, true);
    BX24.placement.call('setLayout', layout(blocks));
    BX24.placement.call('bindValueChangeCallback', null, change => {
        if (!change) return;
        if (change.id === 'recipient') { phone = change.value; }
        else if (change.id === 'content') { content = change.value || ''; setItem('counter', { value: counterText(content) }); }
        else if (change.id === 'templates' || change.id === 'choose') {
            const tpl = data.templates.find(item => String(item.id) === String(change.value));
            if (tpl) { content = tpl.text; setItem('content', { value: tpl.text }); setItem('counter', { value: counterText(content) }); }
        }
    });
    BX24.placement.call('bindPrimaryButtonClickCallback', null, async () => {
        if (!phone) { setStatus('Выберите получателя.', 'danger'); return; }
        const count = SmsComposer.count(content);
        if (!count.text) { setStatus('Введите текст сообщения.', 'danger'); return; }
        if (count.characters > 1000) { setStatus('Сократите текст до 1000 символов.', 'danger'); return; }
        if (!operation || operation.phone !== phone || operation.content !== count.text) operation = { id: crypto.randomUUID(), phone, content: count.text };
        BX24.placement.call('lock');
        setStatus('Отправляем…', 'base_70');
        try {
            const row = await request('send', operation);
            const ok = !['blocked', 'uncertain'].includes(String(row.state).toLowerCase());
            setStatus(row.status_label, ok ? 'success' : 'danger');
            if (ok) {
                operation = null; content = '';
                setItem('content', { value: '' });
                setItem('counter', { value: counterText('') });
            }
        } catch (error) { setStatus(error.message, 'danger'); }
        finally { BX24.placement.call('unlock'); }
    });
    BX24.placement.call('bindSecondaryButtonClickCallback', null, () => BX24.placement.call('finish'));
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
            const isActivity = placement.endsWith('_ACTIVITY');
            const title = isActivity ? 'SMS Латитудо' : 'SMS';
            const existing = bindings.find(item => (item.placement ?? item.PLACEMENT) === placement && (item.handler ?? item.HANDLER) === handler);
            const existingOptions = existing ? (existing.options ?? existing.OPTIONS ?? {}) : {};
            const hasBuiltIn = existingOptions && existingOptions.useBuiltInInterface === 'Y';
            try {
                if (existing && isActivity && !hasBuiltIn) {
                    await call('placement.unbind', { PLACEMENT: placement, HANDLER: handler });
                }
                if (!existing || (isActivity && !hasBuiltIn)) {
                    await call('placement.bind', { PLACEMENT: placement, HANDLER: handler, TITLE: title,
                        ...(isActivity ? { OPTIONS: { useBuiltInInterface: 'Y' } } : {}) });
                }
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
        const options = (placement && placement.options) || {};
        if (options.useBuiltInInterface === 'Y') { await builtIn(Number(options.entityId || 0), Number(options.entityTypeId || 0)); return; }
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
        el('sender').textContent = 'LATITUDO · ' + formatPhone(data.from);
        el('compose-hint').textContent = 'Отправим сообщение с номера LATITUDO · ' + formatPhone(data.from);
        el('phone-help').textContent = entityType === 'deal'
            ? 'Номера связанных контактов и компании. Номера без кода страны или с добавочным нужно исправить в CRM.'
            : 'Телефоны этой карточки. Номера без кода страны или с добавочным нужно исправить в CRM.';
        for (const recipient of data.recipients) {
            const option = document.createElement('option'); option.value = recipient.phone;
            option.textContent = recipient.labels.join(' / ') + ' — ' + recipient.phone; el('phone').append(option);
        }
        el('sms').hidden = !data.recipients.length;
        const appHeader = document.querySelector('main > header');
        if (appHeader) { appHeader.hidden = true; }
        el('journal').hidden = true;
        renderHistory(data.history);
        if (!data.recipients.length) notice(entityType === 'deal' ? 'Нет подходящих номеров. Добавьте телефон с кодом страны в связанный контакт или компанию.' : 'Нет подходящих номеров. Добавьте телефон с кодом страны в эту карточку.');
        else if (data.test_mode) notice('Тестовый режим: отправка только на согласованный номер.');
    } catch (error) { notice(error.message); }
});
