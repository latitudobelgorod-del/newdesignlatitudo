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
    const over = count.parts > 5;
    el('length').textContent = `Символов: ${count.characters} / 1000 · Расчётно SMS: ${count.parts} · ${count.encoding}`
        + (over ? ' · больше 5 SMS, отправка заблокирована' : '');
    el('length').classList.toggle('over-limit', over);
    el('content').setCustomValidity(over ? 'Сократите текст до 5 SMS.' : '');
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
        edit.setAttribute('aria-label', 'Изменить шаблон «' + item.title + '»');
        edit.addEventListener('click', () => openTemplateEditor(item));
        const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'link-button danger'; remove.textContent = 'Удалить';
        remove.setAttribute('aria-label', 'Удалить шаблон «' + item.title + '»');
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
    const noticeLayout = (text, color) => {
        BX24.placement.call('setLayout', { blocks: { error: { type: 'text', properties: { value: text, color } } }, primaryButton: { title: 'Закрыть' } });
        BX24.placement.call('bindPrimaryButtonClickCallback', null, () => BX24.placement.call('finish'));
    };
    const type = ENTITY_BY_ID[entityTypeId];
    if (!type || entityId < 1) { noticeLayout('Не удалось определить карточку CRM. Откройте её заново.', 'danger'); return; }
    deal = entityId; entityType = type;
    const data = await request('load');
    if (!data.recipients.length) {
        noticeLayout(entityType === 'deal'
            ? 'Нет подходящих номеров. Добавьте телефон с кодом страны в связанный контакт или компанию.'
            : 'Нет подходящих номеров. Добавьте телефон с кодом страны в эту карточку.', 'danger');
        return;
    }
    let phone = data.recipients[0].phone;
    let content = '';
    const recipientValues = {};
    for (const r of data.recipients) {
        const name = String(r.labels[0] || '').replace(/\s·\s[^·]*$/, '').trim();
        recipientValues[r.phone] = (name ? name + ' ' : '') + formatPhone(r.phone);
    }
    const templateValues = {};
    for (const t of data.templates) { templateValues[String(t.id)] = t.title; }
    // lineOfBlocks has no gap control; trailing NBSPs keep the recipient away
    // from the sender text.
    const top = {
        sender: { type: 'text', properties: { value: 'LATITUDO · ' + formatPhone(data.from) + '      ', size: 'sm', color: 'base_70' } },
        recipient: { type: 'dropdownMenu', properties: { values: recipientValues, style: 'outline' } }
    };
    const templatesBlock = Object.keys(templateValues).length
        ? { type: 'dropdownMenu', properties: { values: { '': 'Шаблоны', ...templateValues }, style: 'outline' } }
        : null;
    // Same NBSP trick as the top row: keep the templates menu off the caption.
    const noteText = 'Отправим сообщение с номера LATITUDO · ' + formatPhone(data.from) + '      ';
    const buildBlocks = value => ({
        top: { type: 'lineOfBlocks', properties: { blocks: top } },
        hint: { type: 'text', properties: { value: 'Телефоны этой карточки. Некорректные номера исправьте в CRM.', size: 'xs', color: 'base_60' } },
        content: { type: 'textarea', properties: { title: 'Текст сообщения', value, placeholder: 'Введите текст SMS', rows: 4 } },
        // Native layout has no right alignment; this row is the closest slot to
        // "down-right" for the templates menu, after the counter and caption.
        meta: { type: 'lineOfBlocks', properties: { blocks: {
            counter: { type: 'text', properties: { value: counterText(value), size: 'xs', color: 'base_60' } },
            status: { type: 'text', properties: { value: noteText, size: 'xs', color: 'base_60' } },
            ...(templatesBlock ? { templates: templatesBlock } : {})
        } } }
    });
    const render = value => BX24.placement.call('setLayout', { blocks: buildBlocks(value), primaryButton: { title: 'Отправить' }, secondaryButton: { title: 'Отмена' } });
    const setItem = (id, properties, visible) => BX24.placement.call('setLayoutItemState', { id, properties, ...(visible === undefined ? {} : { visible }) });
    let statusIsResult = false;
    const setStatus = (text, color) => { statusIsResult = true; setItem('status', { value: text, color: color }, true); };
    let pollRun = 0;
    const resetStatus = () => { pollRun++; if (statusIsResult) { statusIsResult = false; setItem('status', { value: noteText, color: 'base_60' }, true); } };
    // A successful result must not stay under the cleared form. Keep it as a
    // short confirmation, then return the hint; errors stay visible.
    const hideStatusLater = () => {
        const run = pollRun;
        setTimeout(() => { if (run === pollRun) resetStatus(); }, 4000);
    };
    const finalStates = ['delivered', 'failed', 'expired'];
    const statusColor = state => {
        const s = String(state || '').toLowerCase();
        if (s === 'delivered') return 'success';
        if (finalStates.includes(s) || s === 'blocked' || s === 'uncertain') return 'danger';
        return 'base_70';
    };
    // The provider reports "pending" at send time even when the phone delivers
    // seconds later, so the card would keep a stale status until reload.
    const followStatus = (id, attempt = 0) => {
        const run = pollRun;
        if (attempt >= 5) return;
        setTimeout(async () => {
            if (run !== pollRun) return;
            try {
                const fresh = await request('refresh', { id });
                if (run !== pollRun) return;
                const state = String(fresh.state || '').toLowerCase();
                setStatus(fresh.status_label, statusColor(fresh.state));
                if (!finalStates.includes(state)) followStatus(id, attempt + 1);
                else if (state === 'delivered') hideStatusLater();
            } catch (error) { /* keep the status reported at send time */ }
        }, [3000, 5000, 10000, 20000, 30000][attempt]);
    };
    render(content);
    BX24.placement.call('bindValueChangeCallback', null, change => {
        if (!change) return;
        if (change.id === 'recipient') { phone = change.value; }
        else if (change.id === 'content') {
            content = change.value || '';
            setItem('counter', { value: counterText(content) });
            resetStatus();
            // Warn while typing: the send button is blocked, but the manager
            // should see why before pressing it.
            if (SmsComposer.count(content).parts > 5) setStatus('Слишком длинный текст: не больше 5 SMS. Отправка заблокирована.', 'danger');
        }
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
        if (count.parts > 5) { setStatus('Сократите текст до 5 SMS.', 'danger'); return; }
        if (!operation || operation.phone !== phone || operation.content !== count.text) operation = { id: crypto.randomUUID(), phone, content: count.text };
        BX24.placement.call('lock');
        pollRun++;
        setStatus('Отправляем…', 'base_70');
        try {
            const row = await request('send', operation);
            const ok = !['blocked', 'uncertain'].includes(String(row.state).toLowerCase());
            setStatus(row.status_label, statusColor(row.state));
            if (ok && row.provider_id && !finalStates.includes(String(row.state).toLowerCase())) followStatus(row.id);
            if (ok) {
                operation = null; content = '';
                // Bitrix applies non-empty values only: an empty string leaves the
                // sent text in the field. A single space looks empty and the
                // composer trims it, so it never reaches the SMS.
                setItem('content', { value: ' ' });
                setItem('counter', { value: counterText('') });
                if (String(row.state || '').toLowerCase() === 'delivered') hideStatusLater();
                // Make the new timeline comment visible without a page reload.
                BX24.placement.call('reloadData', {}, () => {});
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

const statusKind = state => {
    const s = String(state || '').toLowerCase();
    if (s === 'delivered') return 'success';
    if (['failed', 'expired', 'blocked', 'uncertain'].includes(s)) return 'danger';
    return 'pending';
};
// The full label ("Принято сервисом, ожидает телефон") would squeeze the text column.
const shortStatus = state => {
    const s = String(state || '').toLowerCase();
    if (s === 'delivered') return 'Доставлено';
    if (['failed', 'expired'].includes(s)) return 'Не доставлено';
    if (['blocked', 'uncertain'].includes(s)) return 'Не отправлено';
    return 'Ожидает';
};
function renderHistory(rows) {
    lastRows = rows;
    el('history').replaceChildren();
    if (!rows.length) { el('history').textContent = 'SMS по этой карточке ещё не было.'; ensurePolling(); return; }
    const table = document.createElement('table'); table.className = 'history-table';
    const head = document.createElement('thead'); const headRow = document.createElement('tr');
    for (const label of ['Дата и время', 'Направление', 'Телефон', 'Статус', 'Текст сообщения']) {
        const th = document.createElement('th'); th.scope = 'col'; th.textContent = label; headRow.append(th);
    }
    head.append(headRow);
    const body = document.createElement('tbody');
    for (const row of rows) {
        const incoming = row.direction === 'in';
        const tr = document.createElement('tr'); tr.dataset.direction = incoming ? 'in' : 'out';
        const moment = new Date(Number(row.created) * 1000);
        const tdTime = document.createElement('td'); tdTime.className = 'history-time';
        const time = document.createElement('time'); time.dateTime = moment.toISOString();
        time.textContent = moment.toLocaleString('ru-RU', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
        tdTime.append(time);
        const tdDir = document.createElement('td');
        const kind = document.createElement('span');
        // The arrow repeats the meaning of the color, so direction is not color-only.
        kind.className = 'message-kind ' + (incoming ? 'in' : 'out');
        kind.textContent = incoming ? '← Входящее' : '→ Отправлено';
        tdDir.append(kind);
        const tdPhone = document.createElement('td'); tdPhone.className = 'history-phone';
        const phone = document.createElement('strong'); phone.textContent = formatPhone(row.phone); tdPhone.append(phone);
        const tdStatus = document.createElement('td'); tdStatus.className = 'history-status';
        if (incoming) {
            const status = document.createElement('span'); status.className = 'message-status success';
            status.textContent = 'Получено'; tdStatus.append(status);
        } else {
            const status = document.createElement('span'); status.className = 'message-status ' + statusKind(row.state);
            status.textContent = shortStatus(row.state);
            status.title = row.status_label;
            tdStatus.append(status);
            // Once the provider gives a final answer there is nothing more to check.
            if (!['delivered', 'failed', 'expired'].includes(String(row.state || '').toLowerCase())) {
                const button = document.createElement('button'); button.type = 'button'; button.className = 'link-button history-check'; button.textContent = 'проверить';
                button.addEventListener('click', async () => {
                    button.disabled = true;
                    try { await request('refresh', { id: row.id }); await history(); }
                    catch (error) { notice(error.message); } finally { button.disabled = false; }
                });
                tdStatus.append(' ', button);
            }
            if (!Number(row.timeline_ok)) {
                const warning = document.createElement('span'); warning.className = 'history-warning';
                warning.textContent = 'лента не обновлена'; tdStatus.append(' ', warning);
            }
        }
        const tdText = document.createElement('td'); tdText.className = 'history-text'; tdText.textContent = row.content;
        tr.append(tdTime, tdDir, tdPhone, tdStatus, tdText);
        body.append(tr);
    }
    table.append(head, body);
    el('history').append(table);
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
    el('content').setCustomValidity(count.parts > 5 ? 'Сократите текст до 5 SMS.'
        : count.characters > 1000 ? 'Сократите текст до 1000 символов.' : '');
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
        // The list below shows the status; the notice would only duplicate it.
        notice(Number(row.timeline_ok) ? '' : 'SMS принято, но обновление истории карточки не подтверждено.');
        await history();
        // The provider reports "pending" at send time; check again soon instead of waiting for the poll.
        setTimeout(pollOnce, 4000);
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
        const tabs = Object.keys(placements).filter(placement => placement.endsWith('_DETAIL_TAB'));
        const activities = Object.keys(placements).filter(placement => placement.endsWith('_DETAIL_ACTIVITY'));
        // The timeline row can draw only native blocks: the activity gets
        // Bitrix's built-in layout, while the full design lives in the tab.
        const title = 'SMS Latitudo';
        // Rename stale bindings too. placement.get may omit the title, so a
        // missing title also counts as a reason to rebind.
        const differs = existing => existing ? (existing.title ?? existing.TITLE) !== title : false;
        for (const placement of activities) {
            const existing = bindings.find(item => (item.placement ?? item.PLACEMENT) === placement && (item.handler ?? item.HANDLER) === handler);
            const existingOptions = existing ? (existing.options ?? existing.OPTIONS ?? {}) : {};
            const hasBuiltIn = existingOptions.useBuiltInInterface === 'Y';
            const rename = differs(existing);
            try {
                if (existing && (!hasBuiltIn || rename)) {
                    await call('placement.unbind', { PLACEMENT: placement, HANDLER: handler });
                }
                if (!existing || !hasBuiltIn || rename) {
                    await call('placement.bind', { PLACEMENT: placement, HANDLER: handler, TITLE: title, OPTIONS: { useBuiltInInterface: 'Y' } });
                }
                done.push(placement);
            } catch (error) { failed.push(placement + ' (' + error.message + ')'); }
        }
        for (const placement of tabs) {
            const existing = bindings.find(item => (item.placement ?? item.PLACEMENT) === placement && (item.handler ?? item.HANDLER) === handler);
            const rename = differs(existing);
            try {
                if (existing && rename) {
                    await call('placement.unbind', { PLACEMENT: placement, HANDLER: handler });
                }
                if (!existing || rename) {
                    await call('placement.bind', { PLACEMENT: placement, HANDLER: handler, TITLE: title });
                }
                done.push(placement);
            } catch (error) { failed.push(placement + ' (' + error.message + ')'); }
        }
        if (failed.length) {
            notice('Установлено ' + done.length + ' из ' + (tabs.length + activities.length) + '. Не удалось: ' + failed.join('; '));
            el('bind').disabled = false;
            return;
        }
        notice('Вкладки и пункты «SMS Latitudo» установлены (' + done.length + ' из ' + (tabs.length + activities.length) + '). Откройте карточку заново.');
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
        if (options.useBuiltInInterface === 'Y') { await builtIn(Number(options.entityId || options.ENTITY_ID || 0), Number(options.entityTypeId || options.ENTITY_TYPE_ID || 0)); return; }
        deal = Number(options.ID || options.ENTITY_ID || 0);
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
            const name = String(recipient.labels[0] || '').replace(/\s·\s[^·]*$/, '').trim();
            option.textContent = (name ? name + ' ' : '') + formatPhone(recipient.phone);
            el('phone').append(option);
        }
        el('sms').hidden = !data.recipients.length;
        const appHeader = document.querySelector('main > header');
        if (appHeader) { appHeader.hidden = true; }
        el('journal').hidden = false;
        renderHistory(data.history);
        if (!data.recipients.length) notice(entityType === 'deal' ? 'Нет подходящих номеров. Добавьте телефон с кодом страны в связанный контакт или компанию.' : 'Нет подходящих номеров. Добавьте телефон с кодом страны в эту карточку.');
    } catch (error) { notice(error.message); }
});
