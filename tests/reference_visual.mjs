/** Real Chromium browser regression in GitHub CI, using only CDP and Node. */
import fs from 'node:fs/promises';
const output=process.env.BROWSER_ARTIFACTS||'/tmp/sm-browser';
const ref=(await fs.readFile('/tmp/sm-reference-type','utf8')).trim();
const base='http://127.0.0.1:8765/';
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
let count=0;
function check(value,label){if(!value)throw new Error(label);console.log('PASS '+(++count)+' '+label);}
let target;
for(let i=0;i<240;i++){try{const list=await (await fetch('http://127.0.0.1:9222/json/list')).json();target=list.find(x=>x.type==='page');if(target)break;}catch{}await sleep(250);}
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
 for(const w of [1366,1920,768,390,320]){
   await resize(w,w<769?844:1080);await navigate('?public='+ref);
   await wait("document.querySelector('.portrait-image')?.complete && document.querySelector('.portrait-image')?.naturalWidth>0");
   check(await evaluate("document.documentElement.scrollWidth<=innerWidth+2"),'Original R02 viewport '+w);
   check(await evaluate("document.querySelector('.hero h1').innerText.includes('KI-Sprechstunde') && document.querySelector('.hero .portrait-caption').innerText.includes('Markus Wacker') && document.querySelector('.hero .appt')!==null && document.querySelector('.ask #reference-question')!==null && document.querySelector('.brand-mask')!==null"),'Original assets, hero and question '+w);
   check(await evaluate("(()=>{const a=document.querySelector('.appt').getBoundingClientRect(),b=document.querySelector('.hero-content').getBoundingClientRect();return a.left>=b.left-2&&a.right<=b.right+2;})()"),'Appointment fits '+w);
   check(await evaluate("document.querySelector('.hero .btn-primary').disabled && document.querySelector('.hero a.btn-secondary').href.includes('open_calendar=')"),'Pre-start join closed and calendar link '+w);
   await shot('R02-Original-Landingpage-'+w);
 }
 await resize(1366,1080);await navigate('?public='+ref);
 check(await evaluate("fetch('?open_calendar='+location.search.split('=')[1]).then(async r=>r.status===200&&(await r.text()).includes('BEGIN:VCALENDAR'))"),'Actual iCalendar download');
 await evaluate("document.querySelector('#reference-question').value='CI R02 Frage';document.querySelector('.step-next').click()");
 check(await evaluate("document.querySelector('.contact-dialog').open"),'Original question-first modal');await shot('R02-Original-Kontaktmodal');
 await evaluate("document.querySelector('.step-back').click()");
 await navigate('?page=theme&theme_type='+ref);
 await wait("document.querySelector('#theme-preview-frame')?.contentDocument?.querySelector('.portrait-image')?.naturalWidth>0");
 check(await evaluate("document.querySelector('#theme-preview-frame').contentDocument.querySelector('.hero h1').innerText.includes('KI-Sprechstunde')"),'Theme designer actual R02 reference');
 await shot('R02-Original-ThemeDesigner');
 // The actual original portrait is available in this reference fixture. Exercise every source motif and surface on BOTH regions.
 const field=(values)=>evaluate("(()=>{const e=document.getElementById('theme-editor');for(const [k,v] of Object.entries("+JSON.stringify(values)+"))e.elements.namedItem(k).value=v;e.dispatchEvent(new Event('input',{bubbles:true}));})()");
 const styles=()=>evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,h=d.querySelector('.landing-hero'),p=d.querySelector('.portrait-panel'),w=d.defaultView,a=w.getComputedStyle(h,'::before'),b=w.getComputedStyle(p,'::before');return {hero:a.backgroundImage,portrait:b.backgroundImage,hs:a.backgroundSize,ps:b.backgroundSize,ho:a.opacity,po:b.opacity,shadow:a.boxShadow,pshadow:b.boxShadow,hbg:w.getComputedStyle(h).backgroundImage,pbg:w.getComputedStyle(p).backgroundImage};})()");
 await field({hero_pattern:'hotspot_circles',portrait_pattern:'hotspot_halo',hero_pattern_scale:'100',portrait_pattern_scale:'100'});
 let st=await styles();check(st.hero.includes('repeating-radial-gradient')&&st.hero.includes('72% 40%')&&st.hero.includes('57px')&&st.hero.includes('88px')&&st.ho==='0.88','Hotspot original outer concentric rings geometry and opacity');
 check(st.portrait.includes('radial-gradient')&&st.pshadow.includes('18px')&&st.pshadow.includes('42px')&&st.po==='1','Hotspot original stage glow');
 await field({hero_pattern_scale:'200',portrait_pattern_scale:'50'});st=await styles();check(st.hero.includes('114px')&&st.hero.includes('176px')&&st.pshadow.includes('9px')&&st.pshadow.includes('21px'),'independent live motif scale');
 check(await evaluate("document.querySelector('output[for=hero_pattern_scale]').value==='200 %'&&document.querySelector('output[for=portrait_pattern_scale]').value==='50 %'"),'slider outputs match live scales');
 await field({hero_pattern_scale:'100',portrait_pattern_scale:'100',hero_background:'hotspot_outer',portrait_background:'hotspot_stage'});
 for(const [pat,fragment,size] of [['hotspot_lines','repeating-linear-gradient','auto'],['hotspot_diagonal','135deg','auto'],['hotspot_triangles','315deg','70px 70px'],['hotspot_grid','linear-gradient','37px 37px'],['hotspot_dots','radial-gradient','28px 28px']]){
   await field({hero_pattern:pat,portrait_pattern:pat});st=await styles();check(st.hero.includes(fragment)&&st.portrait.includes(fragment)&&st.hs.split(', ').every(x=>x===size||x===size+' auto')&&st.ps.split(', ').every(x=>x===size||x===size+' auto'),'actual Hotspot both surfaces '+pat);
 }
 for(const surface of ['hotspot_outer','hotspot_stage','hotspot_contact','hotspot_details']){
   await field({hero_background:surface,portrait_background:surface});st=await styles();check(st.hbg!=='none'&&st.hbg===st.pbg,'original source background both surfaces '+surface);
 }
 await field({hero_hotspot_palette:'custom',portrait_hotspot_palette:'custom',hero_pattern:'hotspot_grid',portrait_pattern:'hotspot_grid',hero_pattern_color:'#ff0000',portrait_pattern_color:'#00ff00',hero_pattern_scale:'200',portrait_pattern_scale:'50'});st=await styles();check(st.hs.split(', ').every(x=>x==='74px 74px')&&st.ps.split(', ').every(x=>x==='18.5px 18.5px')&&st.hero!==st.portrait,'custom motif color and scaled original grid on both surfaces');
 await field({hero_background:'gradient',portrait_background:'gradient',hero_color:'#123456',hero_end_color:'#081c30',portrait_color:'#123456',portrait_end_color:'#081c30'});
 const seen=new Set();for(const dir of ['right','left','bottom','top','radial']){await field({hero_gradient_direction:dir,portrait_gradient_direction:dir});st=await styles();check(st.hbg===st.pbg&&!seen.has(st.hbg),'computed independent gradient direction '+dir);seen.add(st.hbg);}
 await field({hero_background:'hotspot_outer',portrait_background:'hotspot_stage',hero_pattern:'hotspot_circles',portrait_pattern:'hotspot_halo',hero_pattern_scale:'100',portrait_pattern_scale:'100',hero_hotspot_palette:'original',portrait_hotspot_palette:'original'});
 await shot('Hotspot-Original-Muster-ThemeDesigner');

 // Modular arrangement on the real published-layout preview, including responsive variants.
 const measure=()=>evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,w=d.defaultView,h=d.querySelector('.hero-content'),p=d.querySelector('.portrait-panel'),a=d.querySelector('.portrait-image'),n=d.querySelector('.portrait-caption'),r=x=>{const b=x.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,bottom:b.bottom,width:b.width,height:b.height};};return {h:r(h),p:r(p),a:r(a),n:r(n),hero:r(d.querySelector('.landing-hero')),hd:w.getComputedStyle(h.querySelector('h1')).textAlign,nd:w.getComputedStyle(n).textAlign,ad:w.getComputedStyle(a).display,nv:w.getComputedStyle(n).display,ps:w.getComputedStyle(p).display,ask:r(d.querySelector('.ask-form')),askTitle:r(d.querySelector('.ask-inner>div:first-child')),width:w.innerWidth,scroll:d.documentElement.scrollWidth};})()");
 await field({avatar_position:'left',avatar_vertical:'center',nameplate_position:'center',nameplate_vertical:'top',hero_heading_align:'center',question_layout:'form-left'});
 let lm=await measure();check(lm.p.left<lm.h.left&&lm.p.right<=lm.h.left+30,'left portrait and right content');check(lm.hd==='center'&&lm.nd==='center','individual content and nameplate alignment');check(lm.ask.left<lm.askTitle.left,'left question form');
 await field({avatar_position:'center',nameplate_vertical:'bottom',question_layout:'form-top'});lm=await measure();check(lm.p.top>=lm.h.bottom-2&&Math.abs((lm.a.left+lm.a.right)/2-(lm.p.left+lm.p.right)/2)<3,'center portrait below main content');check(lm.ask.top<=lm.askTitle.top,'question form above heading');
 await field({avatar_position:'off',nameplate_position:'right'});lm=await measure();check(lm.ad==='none'&&lm.nv!=='none'&&lm.nd==='right','avatar off retains independent nameplate');
 await field({nameplate_position:'off'});lm=await measure();check(lm.ps==='none','both portrait and nameplate off');
 await field({avatar_position:'right',nameplate_position:'left',avatar_mobile:'top',avatar_vertical:'top',question_layout:'form-bottom'});
 await evaluate("document.getElementById('theme-preview-width').value='mobile';document.getElementById('theme-preview-width').dispatchEvent(new Event('change'))");await sleep(250);
 lm=await measure();check(lm.p.top<lm.h.top&&lm.scroll<=lm.width+2,'mobile portrait top without overflow');check(lm.ask.top>lm.askTitle.top,'mobile form below title');
 await shot('R08.42-Modular-Mobile');
 await field({avatar_position:'left',avatar_mobile:'bottom',nameplate_position:'center',question_layout:'form-left'});lm=await measure();check(lm.p.top>=lm.h.bottom-2&&lm.scroll<=lm.width+2,'mobile portrait bottom without overflow');
 await evaluate("document.getElementById('theme-preview-width').value='desktop';document.getElementById('theme-preview-width').dispatchEvent(new Event('change'))");await sleep(250);
 await shot('R08.42-Modular-Desktop');

 // R08.43: actual iframe styles and source-based portal geometry.
 check(await evaluate("getComputedStyle(document.documentElement).fontSize==='13px' && getComputedStyle(document.querySelector('main h1')).fontSize==='24px' && getComputedStyle(document.querySelector('.nav-item')).fontSize==='12.5px'"),'actual Technikportal master font sizes');
 await field({question_section_style:'custom',question_bg:'#123456',question_ink:'#ffffff',question_field_style:'custom',question_field_bg:'#fefefe',question_field_radius:'19',question_field_height:'180',question_button_style:'custom',question_button_bg:'#112233',question_button_radius:'21',avatar_offset_x:'27',avatar_offset_y:'-15',nameplate_offset_x:'-10',nameplate_offset_y:'16',avatar_scale:'120'});
 await sleep(250); // CSS background-color transition must settle before measurement.
 const detail=await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,w=d.defaultView,g=q=>w.getComputedStyle(d.querySelector(q));return {bg:g('.ask').backgroundColor,field:g('.ask-form textarea').backgroundColor,r:g('.ask-form textarea').borderRadius,h:g('.ask-form textarea').minHeight,btn:g('.form-submit').backgroundColor,br:g('.form-submit').borderRadius,a:g('.portrait-image').translate,s:g('.portrait-image').scale,n:g('.portrait-caption').translate};})()");
 check(detail.bg==='rgb(18, 52, 86)'&&detail.field==='rgb(254, 254, 254)'&&detail.r==='19px'&&detail.h==='180px','actual question styling');
 check(detail.btn==='rgb(17, 34, 51)'&&detail.br==='21px','actual question send button style '+JSON.stringify(detail));
 check(detail.a.includes('27px')&&detail.s==='1.2'&&detail.n.includes('16px'),'actual signed positioning and avatar scale');
 await field({dialog_style:'custom',dialog_bg:'#123456',dialog_ink:'#ffffff',dialog_button_bg:'#114411',dialog_radius:'22',dialog_width:'600'});
 await evaluate("document.getElementById('theme-preview-dialog').click()");
 await sleep(250);
 check(await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,x=d.getElementById('theme-contact-preview'),w=d.defaultView;return x.open&&w.getComputedStyle(x).backgroundColor==='rgb(18, 52, 86)'&&w.getComputedStyle(x.querySelector('.save')).backgroundColor==='rgb(17, 68, 17)';})()"),'actual themed contact dialog in live preview');
 await evaluate("document.getElementById('theme-preview-dialog').click()");
 // R08.46: section-wide anchors and custom nameplate color must affect the real iframe.
 await field({nameplate_area:'hero',nameplate_position:'right',nameplate_vertical:'center',nameplate_style:'custom',nameplate_bg:'#808080',nameplate_ink:'#000000',nameplate_offset_x:'0',nameplate_offset_y:'0'});
 await sleep(250);
 const globalName=await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,h=d.querySelector('.landing-hero'),n=d.querySelector('.hero-nameplate'),g=d.defaultView.getComputedStyle(n),a=h.getBoundingClientRect(),b=n.getBoundingClientRect();return {right:a.right-b.right,middle:Math.abs((a.top+a.bottom-b.top-b.bottom)/2),bg:g.backgroundColor,shown:g.display,portrait:d.defaultView.getComputedStyle(d.querySelector('.portrait-panel .portrait-caption')).display};})()");
 check(globalName.right>=14&&globalName.right<=18&&globalName.middle<=2&&globalName.bg==='rgb(128, 128, 128)'&&globalName.shown!=='none'&&globalName.portrait==='none','whole hero right/middle and exact custom gray '+JSON.stringify(globalName));
 await shot('R08.46-Nameplate-Global');
 // The import panel is deliberately absent. Verify normal database duplicate/delete.
 await navigate('?page=types');
 check(await evaluate("!document.querySelector('input[value=offer_demo_import]') && !document.body.innerText.includes('Vollständiges Angebot importieren')"),'one-time demo import not present in daily UI');
 const copied=await evaluate("(async()=>{const d=new URLSearchParams({csrf:document.querySelector('input[name=csrf]').value,action:'offer_duplicate',id:"+JSON.stringify(ref)+",name:'CI HTTP demo copy'});const r=await fetch('./',{method:'POST',body:d});return r.status===200&&(await r.text()).includes('CI HTTP demo copy');})()");
 check(copied,'actual duplicate action from database');
 await navigate('?page=types');
 const copyId=await evaluate("(()=>{const row=[...document.querySelectorAll('tbody tr')].find(x=>x.cells[0].textContent==='CI HTTP demo copy');return row.querySelector('input[name=id]').value;})()");
 const deleted=await evaluate("(async()=>{const d=new URLSearchParams({csrf:document.querySelector('input[name=csrf]').value,action:'offer_delete',id:"+JSON.stringify(copyId)+"});const r=await fetch('./',{method:'POST',body:d});return r.status===200&&!(await r.text()).includes('CI HTTP demo copy');})()");
 check(deleted,'actual deletion of unused copied offer');
 console.log('Original R02 visual and functional acceptance '+count+' checks PASS');
}finally{ws.close();}
