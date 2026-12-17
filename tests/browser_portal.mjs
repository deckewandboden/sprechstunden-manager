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
   for(const page of ['dashboard','organization','types','bookings','calendar','questions','contacts','landing','reports','users','modules','profiles','reminders','audit','account','configuration']){
      await navigate('?page='+page);
      check(await evaluate("document.querySelector('h1')!==null && document.documentElement.scrollWidth <= innerWidth+2"),page+' no viewport overflow '+width);
      check(await evaluate("[...document.querySelectorAll('td .cell-content')].every(e=>e.scrollWidth<=e.clientWidth+2)"),page+' cell content fits '+width);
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
 await wait("getComputedStyle(document.documentElement).getPropertyValue('--primary').trim()==='#ffffff'");
 check(await evaluate("getComputedStyle(document.querySelector('.sidebar')).color==='rgb(0, 0, 0)'"),'light corporate sidebar uses dark foreground');
 check(await evaluate("getComputedStyle(document.documentElement).getPropertyValue('--primary-ink').trim()==='#000000'"),'light corporate button uses dark foreground');
 check(await evaluate("getComputedStyle(document.querySelector('.save')).color==='rgb(255, 255, 255)'"),'semantic save retains white foreground');
 await evaluate("document.querySelector('input[name=primary_color]').value="+JSON.stringify(savedColors[0])+";document.querySelector('input[name=secondary_color]').value="+JSON.stringify(savedColors[1])+";document.querySelector('input[name=primary_color]').closest('form').requestSubmit()");
 await wait("getComputedStyle(document.documentElement).getPropertyValue('--primary').trim()==="+JSON.stringify(savedColors[0]));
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
 check(await evaluate("document.querySelector('.landing-hero h1')!==null && getComputedStyle(document.querySelector('.landing-hero')).backgroundImage.includes('radial-gradient')"),'reference layout restored');
 check(await evaluate("document.querySelector('.landing-hero').getBoundingClientRect().width>=document.documentElement.clientWidth-2 && document.querySelectorAll('h1').length===1"),'full-width hero and single page title');
 await shot('landing-staging-originalstruktur-desktop');
 await resize(390,844);
 check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2 && document.querySelector('.landing-hero h1').getBoundingClientRect().width<=innerWidth"),'reference landing mobile');
 await shot('landing-staging-originalstruktur-mobile');
 await resize(1366,900);
 check(await evaluate("document.querySelector('#reference-question')!==null && !document.querySelector('.contact-dialog').open"),'question wizard starts with question');
 await evaluate("document.querySelector('.step-next').click()");
 check(await evaluate("!document.querySelector('.contact-dialog').open"),'empty question prevented');
 await evaluate("document.querySelector('#reference-question').value='CI Browser question';document.querySelector('.step-next').click()");
 check(await evaluate("document.querySelector('.contact-dialog').open"),'contact modal opens after valid question');
 await evaluate("document.querySelector('#reference-question-form').requestSubmit()");
 check(await evaluate("document.querySelector('.contact-dialog').open && document.querySelector('input[name=first_name]').matches(':invalid')"),'empty contact prevented');
 await shot('question-step-two');
 await evaluate("document.querySelector('.step-back').click()");
 check(await evaluate("!document.querySelector('.contact-dialog').open && document.querySelector('#reference-question').value==='CI Browser question'"),'question retained on cancel');
 await navigate('?page=account');
 check(await evaluate("document.querySelector('input[name=old][type=password]')!==null"),'password form displayed');
 check(await evaluate("[...document.querySelectorAll('input[name=action]')].some(e=>e.value==='mfa_begin')"),'MFA setup form displayed');
 check(await evaluate("document.querySelector('input[name=new]').autocomplete==='new-password'"),'password change autocomplete semantics');
 check(await evaluate("document.querySelector('input[name=kind][value=internal_avatar]')!==null&&document.querySelector('input[name=kind][value=public_avatar]')!==null"),'admin own profile and public avatar upload controls');
 await shot('account-security');
 await navigate('?page=configuration');
 check(await evaluate("document.querySelector('input[name=configuration][type=file]')!==null"),'configuration JSON upload control');
 check(await evaluate("[...document.links].some(a=>a.getAttribute('href')==='?export=configuration')"),'configuration download action');
 check(await evaluate("document.body.innerText.includes('Import gesperrt')"),'populated installation warning');
 await shot('configuration-transfer');
 await navigate('?page=users');
 check(await evaluate("[...document.links].some(a=>a.getAttribute('href').startsWith('?reset_user='))"),'admin reset action visible');

 // Actual browser-loadable corporate font fixture was installed by the HTTP tests.
 await resize(1366,900);await navigate('?page=theme');
 check(await evaluate("document.querySelector('input[name=font_file][type=file]')!==null"),'custom WOFF2 upload control');
 const originalFamily=await evaluate("document.querySelector('#theme-editor select[name=font_family]').value");
 await evaluate("(()=>{const f=document.querySelector('#theme-editor');f.elements.namedItem('font_family').value='corporate';f.requestSubmit(f.querySelector('button[value=save]'));})()");
 await wait("getComputedStyle(document.documentElement).fontFamily.includes('SMCorporate')");
 check(await evaluate("document.fonts.load('16px SMCorporate','ABC').then(faces=>faces.length>0&&faces.every(f=>f.status==='loaded'))"),'actual self-hosted WOFF2 loads in Chromium');
 await evaluate("(()=>{const f=document.querySelector('#theme-editor');f.elements.namedItem('font_family').value="+JSON.stringify(originalFamily)+";f.requestSubmit(f.querySelector('button[value=save]'));})()");
 await wait("!getComputedStyle(document.documentElement).fontFamily.includes('SMCorporate')");
 check(true,'corporate font choice restored');
 // Theme designer: real controls, live preview, mobile widths, separate draft and published output.
 await resize(1366,900);await navigate('?page=theme');
 check(await evaluate("document.querySelector('#theme-preview-frame')?.contentDocument?.querySelector('.landing-hero')!==null && document.querySelector('#theme-editor')!==null && document.querySelector('#theme-preview')!==null"),'designer and live preview available');
 await evaluate("(()=>{const f=document.querySelector('#theme-editor');f.elements.namedItem('light_background').value='#ffeecc';f.elements.namedItem('light_panel').value='#112233';f.elements.namedItem('font_family').value='serif';f.elements.namedItem('header_text').value='Live preview only';f.elements.namedItem('button_color').value='#ffee00';f.dispatchEvent(new Event('input',{bubbles:true}));})()");
 await evaluate("document.querySelector('#theme-preview-mode').value='light';document.querySelector('#theme-preview-mode').dispatchEvent(new Event('change'))");
 check(await evaluate("getComputedStyle(document.querySelector('#theme-preview')).backgroundColor==='rgb(255, 238, 204)'"),'live changing page background');
 check(await evaluate("getComputedStyle(document.querySelector('#theme-preview-frame').contentDocument.querySelector('.ask textarea')).backgroundColor==='rgb(17, 34, 51)'"),'live changing card color');
 check(await evaluate("getComputedStyle(document.querySelector('#theme-preview-frame').contentDocument.querySelector('.landing-cta')).backgroundColor==='rgb(255, 238, 0)' && getComputedStyle(document.querySelector('#theme-preview-frame').contentDocument.querySelector('.landing-cta')).color==='rgb(0, 0, 0)'"),'preview CTA color and contrast');
 check(await evaluate("document.querySelector('#theme-preview-frame').contentDocument.querySelector('.header-text').textContent==='Live preview only' && getComputedStyle(document.querySelector('#theme-preview-frame').contentDocument.documentElement).fontFamily.includes('Georgia')"),'live header and font');
 await evaluate("document.querySelector('#theme-preview-mode').value='dark';document.querySelector('#theme-preview-mode').dispatchEvent(new Event('change'));document.querySelector('#theme-preview-width').value='mobile';document.querySelector('#theme-preview-width').dispatchEvent(new Event('change'))");
 check(await evaluate("document.querySelector('#theme-preview').getBoundingClientRect().width<=391 && document.querySelector('#theme-preview').dataset.width==='mobile'"),'mobile preview mode');
 check(await evaluate("document.querySelector('#theme-preview-frame').contentDocument.documentElement.dataset.theme==='dark'"),'actual preview document dark');
 await shot('theme-designer-dark-preview');
 await navigate('?page=theme');
 check(await evaluate("document.querySelector('#theme-editor input[name=header_text]').value!=='Live preview only'"),'unsaved preview does not persist');
 for(const w of [320,390,768,1366,1920]){
   await resize(w,900);await navigate('?page=theme');
   check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2 && document.querySelector('#theme-editor')!==null"),'theme designer no overflow '+w);
   if(w===390||w===1366)await shot('theme-designer-'+w);
   if(w===1920)await shot('theme-designer-1920');
 }
 await navigate('?page=landing');
 const themeLink=await evaluate("[...document.links].find(a=>a.getAttribute('href').startsWith('?page=theme&theme_type=')).getAttribute('href')");
 const publicId=themeLink.split('theme_type=')[1];
 await navigate(themeLink);
 await evaluate("(()=>{const f=document.querySelector('#theme-editor');f.elements.namedItem('header_text').value='Browser draft only';f.elements.namedItem('footer_text').value='Browser footer';f.elements.namedItem('header_layout').value='center';f.elements.namedItem('footer_layout').value='split';f.elements.namedItem('public_width').value='640';f.elements.namedItem('button_color').value='#ffee00';f.elements.namedItem('font_family').value='serif';f.requestSubmit(f.querySelector('button[value=save]'));})()");
 await wait("document.querySelector('#theme-editor input[name=header_text]')?.value==='Browser draft only' && document.body.innerText.includes('Designänderungen gespeichert')");
 await navigate('?preview='+publicId);
 check(await evaluate("document.querySelector('.header-text').textContent==='Browser draft only' && document.documentElement.dataset.headerLayout==='center'"),'actual preview header design saved');
 check(await evaluate("getComputedStyle(document.querySelector('main.public')).getPropertyValue('--public-width').trim()==='640px' && getComputedStyle(document.documentElement).fontFamily.includes('Georgia')"),'actual preview width and font');
 check(await evaluate("document.querySelector('.public-footer').textContent.includes('Browser footer') && document.querySelector('.public-legal').textContent.includes('Impressum')"),'custom footer preserves legal links');
 await shot('qa-theme-override-landing-desktop');
 await resize(390,844);
 check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2"),'custom landing responsive');
 await shot('qa-theme-override-landing-mobile');
 await navigate('?public='+publicId);
 check(await evaluate("!document.body.innerText.includes('Browser draft only')"),'unpublished theme isolated from public page');
 // Verify the live setup form in real Chromium without sending Microsoft requests.
 await resize(1366,900);await navigate('?page=modules');
 await evaluate("document.querySelector('input[name=\"modules[]\"][value=integrations]').checked=true;document.querySelector('input[name=\"modules[]\"][value=integrations]').closest('form').requestSubmit()");
 await wait("document.body.innerText.includes('Änderungen gespeichert')");
 for(const w of [320,390,768,1366,1920]){
   await resize(w,900);await navigate('?page=integrations');
   check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2 && document.querySelector('input[name=client_secret]').type==='password'"),'Graph setup responsive '+w);
   if(w===390||w===1366)await shot('graph-setup-'+w);
 }
 check(await evaluate("document.querySelector('input[name=client_secret]').value==='' && document.querySelector('input[name=tenant_id]')!==null && document.querySelector('input[name=client_id]')!==null"),'Graph credential form blank secret');
 await navigate('?page=modules');
 await evaluate("document.querySelector('input[name=\"modules[]\"][value=integrations]').checked=false;document.querySelector('input[name=\"modules[]\"][value=integrations]').closest('form').requestSubmit()");
 await wait("document.body.innerText.includes('Änderungen gespeichert')");
 // 200% zoom approximated by a 683 CSS px viewport (responsive layout and accessibility).
 await resize(683,450);await navigate('?page=bookings');
 check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2"),'200 percent equivalent CSS viewport');
 console.log('Chromium browser '+count+' checks PASS');
}finally{ws.close();}
