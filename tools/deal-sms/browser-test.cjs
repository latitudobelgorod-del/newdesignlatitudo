// Isolated UI: every HTTP request is intercepted; no portal or SMS service is contacted.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const puppeteer = require('../css-purge/node_modules/puppeteer-core');
const root = path.resolve(__dirname, '../../local/apps/deal-sms');
const sdk = `window.BX24 = {
 init: fn => fn(), getAuth: () => ({domain:'latitudo.bitrix24.ru',access_token:'fake-test-token'}),
 placement: {
  info: () => {
   const q = new URLSearchParams(location.search);
   const options = q.get('builtin') === '1'
    ? {useBuiltInInterface:'Y', entityId:'1', entityTypeId:'2'}
    : {ID:q.get('id') || '1'};
   return {placement:'CRM_' + (q.get('type') || 'deal').toUpperCase() + '_DETAIL_' + (q.get('placement') || 'TAB'), options};
  },
  call: (method, params, cb) => {
   window.placementCalls ||= [];
   window.placementCalls.push({method, params});
   if (typeof params === 'function') { cb = params; }
   if (method === 'bindPrimaryButtonClickCallback' && typeof cb === 'function') { window.primaryClick = cb; }
   if (method === 'bindValueChangeCallback' && typeof cb === 'function') { window.valueChange = cb; }
  }
 },
 callMethod: (method, params, cb) => {
   window.bindCalls ||= []; window.unbindCalls ||= [];
   window.bindings ||= [
     {placement:'CRM_DEAL_DETAIL_TAB',handler:'https://sms.test/index.php'},
     {placement:'CRM_DEAL_DETAIL_ACTIVITY',handler:'https://sms.test/index.php',OPTIONS:{useBuiltInInterface:'Y'}},
     {placement:'CRM_CONTACT_DETAIL_ACTIVITY',handler:'https://sms.test/index.php',OPTIONS:{}}
   ];
   if (method === 'placement.bind') { window.bindCalls.push(params); window.bindings.push(params); }
   if (method === 'placement.unbind') {
     window.unbindCalls.push(params);
     window.bindings = window.bindings.filter(item => !((item.placement ?? item.PLACEMENT) === params.PLACEMENT && (item.handler ?? item.HANDLER) === params.HANDLER));
   }
   cb({error:()=>false,data:()=> method === 'placement.get' ? window.bindings : ({CODE:'test.sms'})});
 }, installFinish: () => {window.installDone=true;}
};`;
(async () => {
 const browser = await puppeteer.launch({executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe',headless:true});
 try {
  const page = await browser.newPage();
  const errors = []; page.on('pageerror', e => errors.push(e.message));
  let sends = 0, history = [], expectedType = 'deal';
  await page.setRequestInterception(true);
  page.on('request', async req => {
   const url = new URL(req.url());
   if (url.hostname === 'api.bitrix24.com') return req.respond({contentType:'text/javascript',body:sdk});
   if (url.pathname.endsWith('/api.php')) {
    const input = JSON.parse(req.postData()); let data;
    assert.equal(input.entity_type, expectedType); assert.equal(input.entity_id, 1);
    if (input.action === 'load') data = {title:'Тестовая сделка',from:'+79000000001',test_mode:true,recipients:[
     {phone:'+79000000002',labels:['Иван Петров · мобильный']},
     {phone:'+79000000003',labels:['Компания · рабочий']}],history,templates:[{title:'Контакты LATITUDO',text:'LATITUDO\nTG https://t.me/latitudo\nMAX https://clc.li/siDps / MAX2 https://maxln.ru/PVQrn3\nWhatsApp https://wa.me/79155759990'}]};
    if (input.action === 'send') {
     sends++; await new Promise(resolve => setTimeout(resolve,200));
     history = [{id:input.id,phone:input.phone,content:input.content,employee:42,created:1796030000,state:'PENDING',status_label:'Принято сервисом, ожидает телефон',provider_id:'provider-1',timeline_ok:1}];
     data = history[0];
    }
    if (input.action === 'history') data = history;
    if (input.action === 'refresh') { history[0].state='DELIVERED'; history[0].status_label='Доставлено'; data=history[0]; }
    if (input.action === 'refresh_pending') data = history;
    return req.respond({contentType:'application/json',body:JSON.stringify({data})});
   }
   const file = path.basename(url.pathname);
   if (['index.php','app.js','app.css','composer.js'].includes(file)) {
    let body = fs.readFileSync(path.join(root,file),'utf8');
    if (file === 'index.php') body=body.replace(/^<\?php[\s\S]*?\?>/,'');
    return req.respond({contentType:file.endsWith('.js')?'text/javascript':file.endsWith('.css')?'text/css':'text/html',body});
   }
   return req.abort();
  });
  for (const placement of ['TAB', 'ACTIVITY']) {
  for (const type of ['deal', 'contact', 'company', 'lead']) {
  expectedType = type; sends = 0;
  history = [{id:'in-1',direction:'in',phone:'+79000000098',content:'Ответ клиента',employee:0,created:1796029000,state:'received',status_label:'Входящее',provider_id:null,timeline_ok:1}];
  await page.setViewport({width:1100,height:1000});
  await page.goto('https://sms.test/index.php?type=' + type + '&placement=' + placement);
  await page.waitForSelector('#sms:not([hidden])');
  assert.equal(await page.$eval('#journal', e=>e.hidden), false, 'SMS list is visible under the form');
  assert.equal(await page.$$eval('#history tr[data-direction="in"]', e=>e.length), 1, 'Client reply is listed');
  assert.equal(await page.$eval('#history .message-kind.in', e=>e.textContent), '← Входящее', 'Incoming is labeled, not color-only');
  await page.screenshot({path:path.join(__dirname,'preview-journal.png'),fullPage:true});
  await page.click('#send'); assert.equal(sends,0,'Empty form must not send');
  await page.select('#phone','+79000000002');
  await page.click('#templates-open');
  await page.waitForFunction(()=>document.querySelector('#templates-popover')?.matches(':popover-open'));
  await page.screenshot({path:path.join(__dirname,'preview-templates.png')});
  assert.equal(await page.$eval('#templates-search',e=>e===document.activeElement),true,'Search receives focus');
  await page.type('#templates-search','не найдено');
  assert.equal(await page.$$eval('.template-option',e=>e.length),0);
  await page.$eval('#templates-search',e=>{e.value='LATITUDO';e.dispatchEvent(new Event('input'));});
  await page.click('.template-option');
  assert.equal(await page.$eval('#content',e=>e.value.startsWith('LATITUDO')),true);
  // Screenshot for the user guide: a filled form and a clean journal, before test text is typed.
  await page.$eval('#notice', e=>{e.textContent='';});
  await page.screenshot({path:path.join(__dirname,'preview-desktop.png'),fullPage:true});
  assert.equal(sends,0,'Template selection never sends');
  await page.$eval('#content',e=>{e.value='Мой текст';e.dispatchEvent(new Event('input'));});
  await page.click('#templates-open'); await page.click('.template-option');
  await page.waitForSelector('#replace-dialog[open]');
  await page.keyboard.press('Escape');
  await page.waitForFunction(()=>!document.querySelector('#replace-dialog').open && pendingTemplate === null);
  assert.equal(await page.$eval('#content',e=>e.value),'Мой текст','Escape preserves draft');
  if (!(await page.$eval('#templates-popover',e=>e.matches(':popover-open')))) { await page.click('#templates-open'); }
  await page.click('.template-option');
  await page.click('#replace-dialog button[value="replace"]');
  await page.waitForFunction(()=>!document.querySelector('#replace-dialog').open && document.querySelector('#content').value.startsWith('LATITUDO'));
  assert.equal(await page.$eval('#content',e=>e.value.startsWith('LATITUDO')),true);
  await page.click('#templates-open'); await page.keyboard.press('Escape');
  await page.waitForFunction(()=>!document.querySelector('#templates-popover')?.matches(':popover-open'));
  assert.equal(await page.$eval('#templates-popover',e=>e.matches(':popover-open')),false,'Escape closes the templates panel');
  await page.$eval('#content',e=>{e.value='Я'.repeat(71);e.dispatchEvent(new Event('input'));});
  assert.equal(await page.$eval('#length',e=>e.textContent.includes('SMS: 2')),true);
  await page.$eval('#content',e=>{e.value='Я'.repeat(1001);e.dispatchEvent(new Event('input'));});
  await page.click('#send'); assert.equal(sends,0,'Overlength text blocked');
  await page.$eval('#content',e=>{e.value='Я'.repeat(336);e.dispatchEvent(new Event('input'));});
  assert.equal(await page.$eval('#length',e=>e.textContent.includes('SMS: 6')),true,'Counter shows six parts');
  assert.equal(await page.$eval('#length',e=>e.classList.contains('over-limit')),true,'Over-limit counter is marked');
  assert.equal(await page.$eval('#length',e=>e.textContent.includes('больше 5 SMS')),true,'Warning is visible before sending');
  await page.click('#send'); assert.equal(sends,0,'More than five SMS blocked');
  await page.$eval('#content',e=>{e.value='';e.dispatchEvent(new Event('input'));});
  await page.type('#content','Латитудо: тест <img src=x onerror=alert(1)>');
  await page.click('#send');
  assert.equal(await page.$eval('#send', e=>e.disabled),true,'Busy state');
  await page.waitForFunction(()=>document.querySelector('#history').textContent.includes('Ожидает'));
  assert.equal(await page.$eval('#history .message-status.pending', e=>e.title), 'Принято сервисом, ожидает телефон', 'Short status keeps the full text as a tooltip');
  assert.equal(sends,1); assert.equal(await page.$$eval('#history img',e=>e.length),0,'No HTML injection');
  assert.equal(await page.$eval('#history .message-kind.out', e=>e.textContent), '→ Отправлено', 'Sent message is labeled as outgoing');
  await page.evaluate(()=>document.querySelector('#history button').click());
  await page.waitForFunction(()=>document.querySelector('#history').textContent.includes('Доставлено'));
  assert.equal(sends,1,'Status check cannot send');
  await page.setViewport({width:360,height:900});
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'No mobile overflow');
  await page.screenshot({path:path.join(__dirname,'preview-mobile.png'),fullPage:true});
  assert.deepEqual(errors,[]);
  }
  }
  expectedType = 'deal'; sends = 0; history = [];
  await page.goto('https://sms.test/index.php?type=deal&placement=ACTIVITY&builtin=1');
  await page.waitForFunction(()=>window.primaryClick && window.placementCalls.some(c=>c.method==='setLayout'));
  await page.evaluate(()=>window.valueChange({id:'content', value:'Тест'}));
  await page.evaluate(()=>window.primaryClick());
  await page.waitForFunction(()=>window.placementCalls.some(c=>c.method==='setLayoutItemState' && c.params.id==='status' && c.params.properties.value==='Принято сервисом, ожидает телефон'));
  assert.equal(await page.evaluate(()=>window.placementCalls.find(c=>c.method==='setLayoutItemState' && c.params.id==='status' && c.params.properties.value==='Принято сервисом, ожидает телефон').params.properties.color),'base_70','Pending is not shown as success');
  await page.waitForFunction(()=>window.placementCalls.some(c=>c.method==='setLayoutItemState' && c.params.id==='status' && c.params.properties.value==='Доставлено'),{timeout:15000});
  assert.equal(sends,1,'Built-in block sends once');
  assert.equal(await page.evaluate(()=>window.placementCalls.some(c=>c.method==='setLayoutItemState' && c.params.id==='content' && c.params.properties.value===' ')),true,'Sent text is replaced with a trimmed space');
  assert.equal(await page.evaluate(()=>window.placementCalls.some(c=>c.method==='reloadData')),true,'Timeline refresh requested after send');
  await page.evaluate(()=>window.valueChange({id:'content', value:'Я'.repeat(400)}));
  await page.waitForFunction(()=>window.placementCalls.some(c=>c.method==='setLayoutItemState' && c.params.id==='status' && String(c.params.properties.value).includes('5 SMS')));
  assert.equal(await page.evaluate(()=>window.placementCalls.find(c=>c.method==='setLayoutItemState' && c.params.id==='status' && String(c.params.properties.value).includes('5 SMS')).params.properties.color),'danger','Over-limit warning is shown while typing');
  assert.deepEqual(errors,[]);
  await page.goto('https://sms.test/index.php?type=contact&placement=ACTIVITY&id=-1');
  await page.waitForFunction(()=>document.querySelector('#notice').textContent.includes('Сначала сохраните'));
  assert.equal(await page.$eval('#sms', e=>e.hidden),true,'Invalid activity ID cannot open form');
  await page.goto('https://sms.test/index.php?type=install');
  await page.waitForSelector('#install:not([hidden])');
  await page.click('#bind');
  await page.waitForFunction(()=>window.installDone);
  const bindings = await page.evaluate(()=>window.bindCalls);
  assert.deepEqual(bindings.map(item=>item.PLACEMENT), [
   'CRM_DEAL_DETAIL_ACTIVITY','CRM_CONTACT_DETAIL_ACTIVITY','CRM_COMPANY_DETAIL_ACTIVITY','CRM_LEAD_DETAIL_ACTIVITY',
   'CRM_DEAL_DETAIL_TAB','CRM_CONTACT_DETAIL_TAB','CRM_COMPANY_DETAIL_TAB','CRM_LEAD_DETAIL_TAB']);
  for (const binding of bindings) {
   const isActivity = binding.PLACEMENT.endsWith('_ACTIVITY');
   assert.equal(binding.TITLE, 'SMS Latitudo');
   assert.equal(binding.HANDLER,'https://sms.test/index.php');
   if (isActivity) assert.equal(binding.OPTIONS.useBuiltInInterface,'Y','Activity uses the native block');
   else assert.equal(binding.OPTIONS,undefined,'Tabs open the full form');
  }
  const unbound = await page.evaluate(()=>window.unbindCalls);
  assert.deepEqual(unbound.map(item=>item.PLACEMENT), ['CRM_DEAL_DETAIL_ACTIVITY','CRM_CONTACT_DETAIL_ACTIVITY','CRM_DEAL_DETAIL_TAB'],'Stale bindings are replaced to get the native block and the shared title');
  await page.evaluate(()=>{window.installDone=false;document.querySelector('#bind').disabled=false;});
  await page.click('#bind'); await page.waitForFunction(()=>window.installDone);
  assert.equal(await page.evaluate(()=>window.bindCalls.length),8,'Repeated installation does not duplicate bindings');
  assert.equal(await page.evaluate(()=>window.unbindCalls.length),3,'Repeated installation does not repeat unbinds');
  assert.deepEqual(errors,[]);
  console.log('PASS: 4 SMS tabs, native timeline block, template search/insertion/cancel/replace, focus, counter, length validation, send/status, XSS, 360px layout, invalid activity ID and idempotent installation; no real network.');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
