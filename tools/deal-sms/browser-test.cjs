// Isolated UI: every HTTP request is intercepted; no portal or SMS service is contacted.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const puppeteer = require('../css-purge/node_modules/puppeteer-core');
const root = path.resolve(__dirname, '../../local/apps/deal-sms');
const sdk = `window.BX24 = {
 init: fn => fn(), getAuth: () => ({domain:'latitudo.bitrix24.ru',access_token:'fake-test-token'}),
 placement: {info: () => ({placement:'CRM_' + (new URLSearchParams(location.search).get('type') || 'deal').toUpperCase() + '_DETAIL_' + (new URLSearchParams(location.search).get('placement') || 'TAB'),options:{ID:new URLSearchParams(location.search).get('id') || '1'}})},
 callMethod: (method, params, cb) => {
   window.bindCalls ||= [];
   window.bindings ||= [{placement:'CRM_DEAL_DETAIL_TAB',handler:'https://sms.test/index.php'}];
   if (method === 'placement.bind') { window.bindCalls.push(params); window.bindings.push(params); }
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
     history = [{id:input.id,phone:input.phone,content:input.content,employee:42,created:1796030000,state:'PENDING',status_label:'Принято сервисом, ожидает телефон',timeline_ok:1}];
     data = history[0];
    }
    if (input.action === 'history') data = history;
    if (input.action === 'refresh') { history[0].status_label='Доставлено'; data=history[0]; }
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
  expectedType = type; sends = 0; history = [];
  await page.setViewport({width:1100,height:1000});
  await page.goto('https://sms.test/index.php?type=' + type + '&placement=' + placement);
  await page.waitForSelector('#sms:not([hidden])');
  await page.click('#send'); assert.equal(sends,0,'Empty form must not send');
  await page.select('#phone','+79000000002');
  await page.click('#templates-open');
  await page.waitForFunction(()=>document.querySelector('#templates-popover')?.matches(':popover-open'));
  assert.equal(await page.$eval('#templates-search',e=>e===document.activeElement),true,'Search receives focus');
  await page.type('#templates-search','не найдено');
  assert.equal(await page.$$eval('.template-option',e=>e.length),0);
  await page.$eval('#templates-search',e=>{e.value='LATITUDO';e.dispatchEvent(new Event('input'));});
  await page.click('.template-option');
  assert.equal(await page.$eval('#content',e=>e.value.startsWith('LATITUDO')),true);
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
  await page.$eval('#content',e=>{e.value='';e.dispatchEvent(new Event('input'));});
  await page.type('#content','Латитудо: тест <img src=x onerror=alert(1)>');
  await page.click('#send');
  assert.equal(await page.$eval('#send', e=>e.disabled),true,'Busy state');
  await page.waitForFunction(()=>document.querySelector('#history').textContent.includes('Принято сервисом'));
  assert.equal(sends,1); assert.equal(await page.$$eval('#history img',e=>e.length),0,'No HTML injection');
  await page.evaluate(()=>document.querySelector('#history button').click());
  await page.waitForFunction(()=>document.querySelector('#history').textContent.includes('Доставлено'));
  assert.equal(sends,1,'Status check cannot send');
  await page.screenshot({path:path.join(__dirname,'preview-desktop.png'),fullPage:true});
  await page.setViewport({width:360,height:900});
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'No mobile overflow');
  await page.screenshot({path:path.join(__dirname,'preview-mobile.png'),fullPage:true});
  assert.deepEqual(errors,[]);
  }
  }
  await page.goto('https://sms.test/index.php?type=contact&placement=ACTIVITY&id=-1');
  await page.waitForFunction(()=>document.querySelector('#notice').textContent.includes('Сначала сохраните'));
  assert.equal(await page.$eval('#sms', e=>e.hidden),true,'Invalid activity ID cannot open form');
  await page.goto('https://sms.test/index.php?type=install');
  await page.waitForSelector('#install:not([hidden])');
  await page.click('#bind');
  await page.waitForFunction(()=>window.installDone);
  const bindings = await page.evaluate(()=>window.bindCalls);
  assert.deepEqual(bindings.map(item=>item.PLACEMENT), ['CRM_CONTACT_DETAIL_TAB','CRM_COMPANY_DETAIL_TAB','CRM_LEAD_DETAIL_TAB',
   'CRM_DEAL_DETAIL_ACTIVITY','CRM_CONTACT_DETAIL_ACTIVITY','CRM_COMPANY_DETAIL_ACTIVITY','CRM_LEAD_DETAIL_ACTIVITY']);
  for (const binding of bindings) {
   assert.equal(binding.TITLE,binding.PLACEMENT.endsWith('_ACTIVITY')?'SMS Латитудо':'SMS');
   assert.equal(binding.HANDLER,'https://sms.test/index.php');
   if (binding.PLACEMENT.endsWith('_ACTIVITY')) {
    assert.equal(binding.OPTIONS && binding.OPTIONS.useBuiltInInterface,'Y','Activity uses the built-in timeline interface');
   } else {
    assert.equal(binding.OPTIONS,undefined,'Tabs keep the full slider form');
   }
  }
  await page.evaluate(()=>{window.installDone=false;document.querySelector('#bind').disabled=false;});
  await page.click('#bind'); await page.waitForFunction(()=>window.installDone);
  assert.equal(await page.evaluate(()=>window.bindCalls.length),7,'Repeated installation does not duplicate bindings');
  assert.deepEqual(errors,[]);
  console.log('PASS: 8 placements, template search/insertion/cancel/replace, focus, counter, length validation, send/status, XSS, 360px layout, invalid activity ID and idempotent installation; no real network.');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
