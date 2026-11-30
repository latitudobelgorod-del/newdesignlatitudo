// Isolated UI: every HTTP request is intercepted; no portal or SMS service is contacted.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const puppeteer = require('../css-purge/node_modules/puppeteer-core');
const root = path.resolve(__dirname, '../../local/apps/deal-sms');
const sdk = `window.BX24 = {
 init: fn => fn(), getAuth: () => ({domain:'latitudo.bitrix24.ru',access_token:'fake-test-token'}),
 placement: {info: () => ({placement:'CRM_' + (new URLSearchParams(location.search).get('type') || 'deal').toUpperCase() + '_DETAIL_TAB',options:{ID:1}})},
 callMethod: (method, params, cb) => {
   window.bindCalls ||= [];
   if (method === 'placement.bind') window.bindCalls.push(params.PLACEMENT);
   cb({error:()=>false,data:()=> method === 'placement.get' ? [{placement:'CRM_DEAL_DETAIL_TAB',handler:'https://sms.test/index.php'}] : ({CODE:'test.sms'})});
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
     {phone:'+79000000003',labels:['Компания · рабочий']}],history};
    if (input.action === 'send') {
     sends++; await new Promise(resolve => setTimeout(resolve,200));
     history = [{id:input.id,phone:input.phone,content:input.content,employee:42,created:1796030000,state:'PENDING',status_label:'Принято сервисом, ожидает телефон',timeline_ok:1}];
     data = history[0];
    }
    if (input.action === 'history') data = history;
    if (input.action === 'refresh') { history[0].status_label='Доставлено'; data=history[0]; }
    return req.respond({contentType:'application/json',body:JSON.stringify({data})});
   }
   const file = path.basename(url.pathname);
   if (['index.php','app.js','app.css'].includes(file)) {
    let body = fs.readFileSync(path.join(root,file),'utf8');
    if (file === 'index.php') body=body.replace(/^<\?php[\s\S]*?\?>/,'');
    return req.respond({contentType:file.endsWith('.js')?'text/javascript':file.endsWith('.css')?'text/css':'text/html',body});
   }
   return req.abort();
  });
  for (const type of ['deal', 'contact', 'company', 'lead']) {
  expectedType = type; sends = 0; history = [];
  await page.setViewport({width:1100,height:1000});
  await page.goto('https://sms.test/index.php?type=' + type);
  await page.waitForSelector('#sms:not([hidden])');
  await page.click('#send'); assert.equal(sends,0,'Empty form must not send');
  await page.select('#phone','+79000000002');
  await page.type('#content','Латитудо: тест <img src=x onerror=alert(1)>');
  await page.click('#send');
  assert.equal(await page.$eval('#send', e=>e.disabled),true,'Busy state');
  await page.waitForFunction(()=>document.querySelector('#history').textContent.includes('Принято сервисом'));
  assert.equal(sends,1); assert.equal(await page.$$eval('#history img',e=>e.length),0,'No HTML injection');
  await page.click('#history button');
  await page.waitForFunction(()=>document.querySelector('#history').textContent.includes('Доставлено'));
  assert.equal(sends,1,'Status check cannot send');
  await page.screenshot({path:path.join(__dirname,'preview-desktop.png'),fullPage:true});
  await page.setViewport({width:360,height:900});
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'No mobile overflow');
  await page.screenshot({path:path.join(__dirname,'preview-mobile.png'),fullPage:true});
  assert.deepEqual(errors,[]);
  }
  await page.goto('https://sms.test/index.php?type=install');
  await page.waitForSelector('#install:not([hidden])');
  await page.click('#bind');
  await page.waitForFunction(()=>window.installDone);
  assert.deepEqual(await page.evaluate(()=>window.bindCalls), ['CRM_CONTACT_DETAIL_TAB','CRM_COMPANY_DETAIL_TAB','CRM_LEAD_DETAIL_TAB']);
  assert.deepEqual(errors,[]);
  console.log('PASS: all 4 entity contexts, validation, busy state, send, status, XSS text, 360px layout; installs only missing tabs; no real network.');
 } finally { await browser.close(); }
})().catch(e=>{console.error(e);process.exitCode=1;});
