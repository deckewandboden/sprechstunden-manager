/** Real Chromium browser regression in GitHub CI, using only CDP and Node. */
import fs from 'node:fs/promises';
const output=process.env.BROWSER_ARTIFACTS||'/tmp/sm-browser';
const base='http://127.0.0.1:8765/';
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
let count=0;
function check(value,label){if(!value)throw new Error(label);console.log('PASS '+(++count)+' '+label);}
let target;
for(let i=0;i<60;i++){try{const list=await (await fetch('http://127.0.0.1:9222/json/list')).json();target=list.find(x=>x.type==='page');if(target)break;}catch{}await sleep(250);}
if(!target)throw new Error('Chromium debugging endpoint not available');
const ws=new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve,reject)=>{ws.addEventListener('open',resolve,{once:true});ws.addEventListener('error',reject,{once:true});});
let id=0;const pending=new Map();
ws.addEventListener('message',e=>{const data=JSON.parse(String(e.data));if(!data.id)return;const p=pending.get(data.id);if(!p)return;pending.delete(data.id);data.error?p.reject(new Error(data.error.message)):p.resolve(data.result);});
function cdp(method,params={}){return new Promise((resolve,reject)=>{const key=++id;pending.set(key,{resolve,reject});ws.send(JSON.stringify({id:key,method,params}));setTimeout(()=>{if(pending.delete(key))reject(new Error('CDP timeout '+method));},15000).unref();});}
async function evaluate(expression){const r=await cdp('Runtime.evaluate',{expression,returnByValue:true,awaitPromise:true});if(r.exceptionDetails)throw new Error('Browser JavaScript exception: '+expression);return r.result.value;}
async function wait(expression){for(let i=0;i<80;i++){try{if(await evaluate(expression))return;}catch{}await sleep(125);}throw new Error('Browser condition not met: '+expression);}
async function navigate(path){await cdp('Page.navigate',{url:base+path});await wait("document.readyState==='complete' && location.href=== "+JSON.stringify(base+path));}
async function resize(width,height){await cdp('Emulation.setDeviceMetricsOverride',{width,height,deviceScaleFactor:1,mobile:false});await sleep(120);}
async function shot(name){const {data}=await cdp('Page.captureScreenshot',{format:'png'});await fs.writeFile(output+'/'+name+'.png',Buffer.from(data,'base64'));}
await fs.mkdir(output,{recursive:true});
try{
 await cdp('Page.enable');await cdp('Runtime.enable');
 await resize(1366,900);await navigate('');
 check(await evaluate("document.querySelector('input[name=email]')!==null"),'login rendered');
 await evaluate("document.querySelector('input[name=email]').value='webadmin@example.invalid';document.querySelector('input[name=password]').value='CI-web-only-password-123!';document.querySelector('form').requestSubmit()");
 await wait("location.search==='?page=dashboard' && document.querySelector('h1')?.textContent==='Dashboard'");
 check(true,'real browser login');
 for(const width of [320,390,768,1366,1920]){
   await resize(width,900);
   for(const page of ['dashboard','organization','types','bookings','calendar','questions','contacts','landing','reports']){
      await navigate('?page='+page);
      check(await evaluate("document.querySelector('h1')!==null && document.documentElement.scrollWidth <= innerWidth+2"),page+' no viewport overflow '+width);
      if(width===390&&['dashboard','bookings','landing'].includes(page))await shot(page+'-'+width);
      if(width===1366&&['organization','calendar','questions'].includes(page))await shot(page+'-'+width);
   }
 }
 await resize(390,844);await navigate('?page=dashboard');
 await evaluate("document.getElementById('nav-toggle').click()");
 check(await evaluate("document.getElementById('sidebar').classList.contains('open') && document.getElementById('nav-toggle').getAttribute('aria-expanded')==='true'"),'mobile navigation opens');
 await evaluate("document.getElementById('nav-toggle').click()");
 check(await evaluate("!document.getElementById('sidebar').classList.contains('open')"),'mobile navigation closes');
 await resize(1366,900);await navigate('?page=contacts');
 await evaluate("(()=>{const s=document.querySelector('.table-search');s.value='zzzzz-no-matches';s.dispatchEvent(new Event('input',{bubbles:true}));})()");
 check(await evaluate("[...document.querySelectorAll('tbody tr')].every(r=>r.hidden)"),'table search filters');
 await evaluate("(()=>{const s=document.querySelector('.table-search');s.value='';s.dispatchEvent(new Event('input',{bubbles:true}));document.querySelector('th button.sort').click();})()");
 check(await evaluate("document.querySelector('th').getAttribute('aria-sort')==='ascending'"),'ascending sort');
 await evaluate("document.querySelector('th button.sort').click()");
 check(await evaluate("document.querySelector('th').getAttribute('aria-sort')==='descending'"),'descending sort');
 for(const theme of ['dark','light','system']){
   await navigate('?page=organization');
   await evaluate("document.querySelector('select[name=theme]').value="+JSON.stringify(theme)+";document.querySelector('select[name=theme]').closest('form').requestSubmit()");
   await wait("document.documentElement.dataset.theme==="+JSON.stringify(theme));
   check(true,'theme persisted '+theme);
   await shot('theme-'+theme);
 }
 // High-contrast organization theme (restore the fixture colors after the check).
 await navigate('?page=organization');
 const savedColors=await evaluate("[document.querySelector('input[name=primary_color]').value,document.querySelector('input[name=secondary_color]').value]");
 await evaluate("document.querySelector('input[name=primary_color]').value='#ffffff';document.querySelector('input[name=secondary_color]').value='#ffffff';document.querySelector('input[name=primary_color]').closest('form').requestSubmit()");
 await wait("document.documentElement.style.getPropertyValue('--primary')==='#ffffff'");
 check(await evaluate("getComputedStyle(document.querySelector('.sidebar')).color==='rgb(0, 0, 0)'"),'light corporate sidebar uses dark foreground');
 check(await evaluate("document.documentElement.style.getPropertyValue('--primary-ink')==='#000000'"),'light corporate button uses dark foreground');
 check(await evaluate("getComputedStyle(document.querySelector('.save')).color==='rgb(255, 255, 255)'"),'semantic save retains white foreground');
 await evaluate("document.querySelector('input[name=primary_color]').value="+JSON.stringify(savedColors[0])+";document.querySelector('input[name=secondary_color]').value="+JSON.stringify(savedColors[1])+";document.querySelector('input[name=primary_color]').closest('form').requestSubmit()");
 await wait("document.documentElement.style.getPropertyValue('--primary')==="+JSON.stringify(savedColors[0]));
 await navigate('?page=bookings');
 await evaluate("(()=>{const t=[...document.querySelectorAll('table')].find(t=>t.tHead.rows[0].cells[0].textContent.includes('Beginn'));const b=t.tBodies[0];b.replaceChildren();for(const date of ['31.12.2026 10:00','01.01.2027 08:00','01.12.2026 12:00']){const r=b.insertRow();for(let i=0;i<t.tHead.rows[0].cells.length;i++)r.insertCell().textContent=i===0?date:'';}t.querySelector('th button.sort').click();})()");
 check(await evaluate("[...document.querySelectorAll('table')].find(t=>t.tHead.rows[0].cells[0].textContent.includes('Beginn')).tBodies[0].rows[0].cells[0].textContent==='01.12.2026 12:00'"),'German date column ascending chronological order');
 await evaluate("[...document.querySelectorAll('table')].find(t=>t.tHead.rows[0].cells[0].textContent.includes('Beginn')).querySelector('th button.sort').click()");
 check(await evaluate("[...document.querySelectorAll('table')].find(t=>t.tHead.rows[0].cells[0].textContent.includes('Beginn')).tBodies[0].rows[0].cells[0].textContent==='01.01.2027 08:00'"),'German date column descending chronological order');
 await navigate('?page=calendar');
 check(await evaluate("document.querySelectorAll('.calendar-day').length===7"),'week has seven rendered day columns');
 check(await evaluate("document.querySelector('input[name=week]')!==null"),'week jump form');
 await resize(390,844);
 check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2 && document.querySelectorAll('.calendar-day').length===7"),'responsive calendar layout');
 await shot('weekly-calendar-mobile');
 await resize(1366,900);await navigate('?page=reminders');
 check(await evaluate("[...document.links].some(a=>a.getAttribute('href').startsWith('?mail_preview='))"),'mail preview link');
 await shot('delivery-queue');
 check(await evaluate("document.body.innerText.includes('Letzter Cron-Aufruf') && document.body.innerText.includes('Testlauf abgeschlossen')"),'Cron telemetry rendered');
 await navigate('?page=reports');
 check(await evaluate("document.querySelector('input[name=from]')!==null && document.querySelector('select[name=type_filter]')!==null"),'Report date and type filters rendered');
 check(await evaluate("[...document.links].some(a=>a.getAttribute('href').startsWith('?export=report_appointments'))"),'Report CSV action rendered');
 await shot('reports-desktop');
 await resize(390,844);
 check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2"),'Report mobile layout');
 await shot('reports-mobile');
 await resize(1366,900);

 await navigate('?page=types');
 check(await evaluate("document.querySelector('input[name=lead_hours]').value==='12' && document.querySelector('input[name=buffer_minutes]').value==='10'"),'persisted booking policy controls');
 await navigate('?page=landing');
 const publicLink=await evaluate("[...document.links].find(a=>a.getAttribute('href').startsWith('?public=')).getAttribute('href')");
 await navigate(publicLink);
 check(await evaluate("!document.querySelector('[data-step=\"1\"]').hidden && document.querySelector('[data-step=\"2\"]').hidden"),'question wizard starts at contact step');
 await evaluate("document.querySelector('.step-next').click()");
 check(await evaluate("document.querySelector('[data-step=\"2\"]').hidden"),'question wizard validates contact');
 await evaluate("(()=>{const f=document.querySelector('.question-step');f.querySelector('input[name=name]').value='CI Browser';f.querySelector('input[name=email]').value='browser@example.invalid';f.querySelector('input[name=privacy]').checked=true;f.querySelector('.step-next').click()})()");
 check(await evaluate("document.querySelector('[data-step=\"1\"]').hidden && !document.querySelector('[data-step=\"2\"]').hidden"),'question wizard proceeds');
 check(await evaluate("document.querySelector('[data-step=\"2\"]').closest('form').noValidate"),'enhanced wizard validates only visible step');
 await evaluate("document.querySelector('[data-step=\"2\"]').closest('form').requestSubmit()");
 check(await evaluate("!document.querySelector('[data-step=\"2\"]').hidden && document.querySelector('input[name=subject]').matches(':invalid')"),'empty question prevented on second step');
 await shot('question-step-two');
 await evaluate("document.querySelector('.step-back').click()");
 check(await evaluate("!document.querySelector('[data-step=\"1\"]').hidden && document.querySelector('.question-step input[name=name]').value==='CI Browser'"),'question wizard retains values on back');
 await navigate('?page=account');
 check(await evaluate("document.querySelector('input[name=old][type=password]')!==null"),'password form displayed');
 check(await evaluate("[...document.querySelectorAll('input[name=action]')].some(e=>e.value==='mfa_begin')"),'MFA setup form displayed');
 check(await evaluate("document.querySelector('input[name=new]').autocomplete==='new-password'"),'password change autocomplete semantics');
 await shot('account-security');
 await navigate('?page=configuration');
 check(await evaluate("document.querySelector('input[name=configuration][type=file]')!==null"),'configuration JSON upload control');
 check(await evaluate("[...document.links].some(a=>a.getAttribute('href')==='?export=configuration')"),'configuration download action');
 check(await evaluate("document.body.innerText.includes('Import gesperrt')"),'populated installation warning');
 await shot('configuration-transfer');
 await navigate('?page=users');
 check(await evaluate("[...document.links].some(a=>a.getAttribute('href').startsWith('?reset_user='))"),'admin reset action visible');

 // 200% zoom approximated by a 683 CSS px viewport (responsive layout and accessibility).
 await resize(683,450);await navigate('?page=bookings');
 check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2"),'200 percent equivalent CSS viewport');
 console.log('Chromium browser '+count+' checks PASS');
}finally{ws.close();}
