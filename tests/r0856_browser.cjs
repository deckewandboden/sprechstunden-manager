const {chromium,firefox}=require('playwright'),fs=require('node:fs/promises'),assert=require('node:assert/strict');
const base='http://127.0.0.1:8765/';
const f=require('/tmp/sm-r0856-fixture.json');
const sizes=[[1920,1080],[1366,900],[960,800],[768,800],[390,844],[320,760]];
(async()=>{
const engine=process.env.QA_BROWSER||'chromium';
const launchBrowser=()=>engine==='firefox'?firefox.launch({headless:true}):chromium.launch({headless:true,executablePath:process.env.CHROME_BIN,args:['--no-sandbox','--disable-dev-shm-usage']});
let browser=await launchBrowser();
const failures=[],errors=[],results=[];
async function openPage(storageState,viewport={width:1920,height:1080}){
 const p=await browser.newPage({viewport,acceptDownloads:true,...(storageState?{storageState}:{})});
 p.context().setDefaultTimeout(30000);p.context().setDefaultNavigationTimeout(30000);
 p.on('pageerror',err=>errors.push(err.message));
 p.on('dialog',d=>d.accept());
 return p;
}
let page=await openPage();
await fs.mkdir('/tmp/sm-r0856-browser',{recursive:true});
const verifyAssetVersions=async()=>{
 const urls=await page.locator('link[rel=stylesheet][href^="assets/"],script[src^="assets/"]').evaluateAll(es=>es.map(e=>e.getAttribute('href')||e.getAttribute('src')));
 assert(urls.some(u=>u.startsWith('assets/portal-master-components.css?')));
 assert(urls.some(u=>u.startsWith('assets/portal.js?')));
 for(const raw of urls){
  const u=new URL(raw,base),file='public'+u.pathname;
  const bytes=await fs.readFile(file),hash=require('node:crypto').createHash('sha256').update(bytes).digest('hex').slice(0,20);
  assert.equal(u.searchParams.get('v'),hash,'version equals installed asset bytes: '+u.pathname);
  const served=await page.request.get(u.href);
  assert.equal(served.status(),200);
  assert.deepEqual(await served.body(),bytes,'HTTP serves the exact fingerprinted asset');
 }
};
await page.goto(base);await verifyAssetVersions();
for(const [w,h] of sizes){
 await page.setViewportSize({width:w,height:h});
 assert(await page.locator('.auth-logo').evaluate(e=>e.complete&&e.naturalWidth>0),'uploaded logo loads');
 assert.equal(await page.locator('.auth-brand .auth-headline').evaluate(e=>getComputedStyle(e).color),'rgb(255, 255, 255)');
 assert(await page.locator('.auth-page').evaluate(()=>document.documentElement.scrollWidth<=innerWidth+2),'auth does not overflow');
 const email=await page.locator('input[name=email]').boundingBox(),pass=await page.locator('input[name=password]').boundingBox(),submit=await page.locator('.auth-card button.save').boundingBox();
 assert(Math.abs(email.x-pass.x)<2&&Math.abs(email.width-pass.width)<2&&Math.abs(email.width-submit.width)<2&&pass.y>email.y+email.height,'stacked form controls');
 assert.equal(await page.locator('.auth-card button.cancel').count(),0);
 if(w===1920||w===390)await page.screenshot({path:'/tmp/sm-r0856-browser/auth-'+w+'.png',fullPage:true});
}
await page.setViewportSize({width:1920,height:1080});
const initial=await page.locator('html').getAttribute('data-theme');await page.locator('.auth-theme-toggle').click();assert.notEqual(await page.locator('html').getAttribute('data-theme'),initial);
// Authentication views are separate from the portal shell, and the approved
// system-views mock is not the requested split-screen login itself. Exercise
// both real views, both appearances and every supported viewport independently.
for(const authView of ['login','recovery']){
 await page.goto(base+(authView==='recovery'?'?recover=1':''));
 for(const mode of ['light','dark']){
  // A configured system appearance first toggles to its opposite; at most
  // two clicks select either explicit appearance without changing the tenant.
  for(let attempt=0;attempt<2&&await page.locator('html').getAttribute('data-theme')!==mode;attempt++)await page.locator('.auth-theme-toggle').click();
  assert.equal(await page.locator('html').getAttribute('data-theme'),mode);
  for(const [w,h] of sizes){
   await page.setViewportSize({width:w,height:h});
   const report=await page.locator('.auth-card').evaluate(card=>{
    const root=document.documentElement,rect=e=>e.getBoundingClientRect(),c=rect(card);
    const controls=[...card.querySelectorAll('input:not([type=hidden]),select,textarea,button,a.button')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');
    const overflow=controls.filter(e=>{const b=rect(e);return b.left<c.left-1||b.right>c.right+1||((e.tagName==='BUTTON'||e.tagName==='A')&&e.scrollWidth>e.clientWidth+2);}).map(e=>e.name||e.textContent.trim());
    const overlaps=[];for(let i=0;i<controls.length;i++)for(let j=i+1;j<controls.length;j++){const a=rect(controls[i]),b=rect(controls[j]);if(Math.min(a.right,b.right)-Math.max(a.left,b.left)>2&&Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top)>2)overlaps.push([controls[i].name,controls[j].name]);}
    return {bounds:c.left>=-1&&c.right<=innerWidth+1,scroll:root.scrollWidth,viewport:innerWidth,overflow,overlaps,headline:getComputedStyle(document.querySelector('.auth-headline')).color};
   });
   assert(report.bounds&&report.scroll<=report.viewport+2&&!report.overflow.length&&!report.overlaps.length&&report.headline==='rgb(255, 255, 255)',authView+' '+mode+' '+w+' '+JSON.stringify(report));
   if(w===1920||w===390||w===320)await page.screenshot({path:'/tmp/sm-r0856-browser/auth-'+authView+'-'+mode+'-'+w+'.png',fullPage:true,animations:'disabled'});
  }
 }
}
await page.setViewportSize({width:1920,height:1080});
assert(await page.locator('.auth-card input[name=reset_token]').isVisible());await page.getByText('Zur Anmeldung',{exact:true}).click();
await page.locator('input[name=email]').fill('webadmin@example.invalid');
await page.locator('input[name=password]').fill('definitely-invalid-123');
await page.locator('.auth-card button.save').click();assert.equal(await page.getByRole('alert').innerText(),'Anmeldung fehlgeschlagen.');
await page.locator('input[name=email]').fill('webadmin@example.invalid');
await page.locator('input[name=password]').fill('CI-web-only-password-123!');
await page.locator('form:has(input[name=action][value=login]) button.save').click();
await page.locator('.app-shell').waitFor();await verifyAssetVersions();
await page.emulateMedia({colorScheme:'light'});
assert.equal(await page.locator('html').getAttribute('data-portal-palette'),'custom');
assert.equal(await page.locator('.sidebar').evaluate(e=>getComputedStyle(e).color),'rgb(215, 229, 245)','reference default sidebar ink');
assert.equal(await page.locator('.workspace .page-heading h1').evaluate(e=>getComputedStyle(e).color),'rgb(16, 24, 40)','reference default heading ink');
assert.equal(await page.locator('.topbar').evaluate(e=>getComputedStyle(e).color),'rgb(23, 32, 51)','reference default text ink');

assert.equal(await page.locator('.dn-tree-toggle').getAttribute('aria-expanded'),'false');
assert.equal(await page.locator('#dn-org-nav').isVisible(),false);
await page.locator('.dn-tree-toggle').click();assert.equal(await page.locator('#dn-org-nav').isVisible(),true);
await page.locator('.dn-tree-toggle').click();assert.equal(await page.locator('#dn-org-nav').isVisible(),false);

const routes=new Set(await page.locator('.app-shell nav a[href*="?page="]').evaluateAll(as=>as.map(a=>a.getAttribute('href'))));
for (const r of ['?page=sessions&edit=new','?page=types&edit=new','?page=types&edit='+f.type,'?page=landing&edit=new&from=theme','?page=landing&edit='+f.published,'?page=theme&theme_type='+f.published,'?page=profiles&advisor='+f.admin,'?page=sessions&month='+f.month,'?page=configuration','?page=portal_design','?page=portal_design&edit=active','?page=topics&edit=new','?page=users&edit=new','?page=users&edit='+f.admin,'?page=account','?page=portal_design&edit=profile&profile=netstyle%20Blau','?page=profiles&edit=new','?page=contacts&edit=new','?page=bookings&edit=new','?page=bookings&edit=plan','?page=calendar&edit=hours','?page=integrations&graph_connection=new','?page=account&section=profile','?page=modules&edit=new','?page=organization&section=design','?page=mail&edit=confirmation','?page=contacts&contact='+f.contact])routes.add(r);
routes.add('?page=landing_preview&id='+f.published+'&variant=draft');routes.add('?page=landing_preview&id='+f.published+'&variant=live');
routes.add('?booking=confirm');routes.add('?booking=manage');routes.add('?group=confirm');routes.add('?group=manage');routes.add('?page=my_hours');routes.add('?page=my_absences');
// Verify alternative color modes through the actual saved account setting,
// not synthetic HTML/CSS overrides. Test all routes at desktop and mobile
// in both themes; keep the original six-width organization audit intact.
for(const colors of ['organization','monochrome','contrast']){
 if(colors!=='organization'){
  await page.setViewportSize({width:1920,height:1080});
  await page.goto(base+'?page=account');
  await page.locator('input[name=colors][value='+colors+']').check();
  await page.locator('.personal-save button').click();
  await page.waitForLoadState('domcontentloaded');
  assert.equal(await page.locator('html').getAttribute('data-personal-colors'),colors,'saved color mode');
 }
 for(const scheme of ['light','dark']){
 await page.emulateMedia({colorScheme:scheme});
 for(const [w,h] of colors==='organization'?sizes:sizes.filter(([w])=>[1920,390].includes(w))){
  await page.setViewportSize({width:w,height:h});
  for(const path of routes){
   const url=new URL(path,base),label=(colors==='organization'?'':colors+' ')+scheme+' '+w+'px '+url.search;
   try{
    const response=await page.goto(url.href);assert.equal(response.status(),200);
    const shellWaitStart=Date.now();
    await page.locator((url.searchParams.has('booking')||url.searchParams.has('group'))?'main':'.app-shell').waitFor({state:'visible',timeout:10000});
    const shellWaitMs=Date.now()-shellWaitStart;
    if(shellWaitMs>=5000)console.warn('SLOW SHELL',label,shellWaitMs);
    // Exercise both real portal token sets regardless of the fixture's saved account mode.
    if(await page.locator('.app-shell').count())await page.locator('html').evaluate((e,mode)=>e.setAttribute('data-theme',mode),scheme);
    if(url.searchParams.get('page')==='sessions'&&url.searchParams.get('edit')) await page.locator('#session-plan-dialog[open]').waitFor({state:'visible',timeout:10000});
    if(url.searchParams.get('page')==='bookings'&&url.searchParams.get('edit')==='plan') await page.locator('#booking-plan-dialog[open]').waitFor({state:'visible',timeout:10000});
    // Deterministically exercise the real hover that exposed unreadable
    // monochrome dark column headings, not only accidental pointer position.
    if(colors==='monochrome'&&scheme==='dark'&&w===1920&&!url.searchParams.has('edit')&&['topics','organization_calendar'].includes(url.searchParams.get('page'))){
      const name=url.searchParams.get('page')==='topics'?'Thema':'Herkunft';
      const sorter=page.locator('th button.sort').filter({hasText:name}).first();
      await sorter.hover();
      assert(await sorter.evaluate(e=>e.matches(':hover')),'real sort hover');
    }
    const issues=await page.evaluate(()=>{
     const out=[],t=3,r=e=>e.getBoundingClientRect(),visible=e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden';
     if(document.documentElement.scrollWidth>innerWidth+t)out.push('document horizontal overflow');
     for(const dialog of document.querySelectorAll('dialog[open]')){
      const q=r(dialog);
      if(q.left<-t||q.right>innerWidth+t||q.top<-t||q.bottom>innerHeight+t)out.push('open dialog outside viewport');
      for(const b of dialog.querySelectorAll('button:not([hidden]),a.button'))if(visible(b)){const x=r(b);if(x.left<q.left-t||x.right>q.right+t)out.push('dialog button outside horizontal bounds: '+b.textContent.trim());if(b.scrollWidth>b.clientWidth+t)out.push('dialog button text clipped: '+b.textContent.trim());}
     }
     for(const wrapper of document.querySelectorAll('.workspace .table-scroll')){
       if(!visible(wrapper))continue;
       const table=wrapper.querySelector(':scope > table');if(!table)continue;
       if(wrapper.tabIndex<0)out.push('table not keyboard scrollable');
       if(getComputedStyle(table).display!=='table')out.push('table presentation lost');
       for(const [tag,display] of [['thead','table-header-group'],['tbody','table-row-group']]){
         const section=table.querySelector(tag);if(section&&getComputedStyle(section).display!==display)out.push('table '+tag+' presentation lost');
       }
       if(innerWidth<=850){
         const cell=table.querySelector('tbody td');
         if(cell&&getComputedStyle(cell,'::before').content!=='none')out.push('duplicate mobile field label');
         if(wrapper.scrollWidth>wrapper.clientWidth+t&&!['auto','scroll'].includes(getComputedStyle(wrapper).overflowX))out.push('table scroll not available');
       }
     }
     // Audit text on opaque or composited solid backgrounds, including transparent
     // buttons. Gradient/image-backed and disabled states need separate checks.
     const colorCache=new Map(),backgroundCache=new WeakMap(),ctx=document.createElement('canvas').getContext('2d');
     const rgba=value=>{if(colorCache.has(value))return colorCache.get(value);ctx.clearRect(0,0,1,1);ctx.fillStyle=value;ctx.fillRect(0,0,1,1);const c=[...ctx.getImageData(0,0,1,1).data];colorCache.set(value,c);return c;};
     const luminance=rgb=>rgb.slice(0,3).map(v=>v/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4).reduce((sum,v,i)=>sum+v*[.2126,.7152,.0722][i],0);
     const blend=(fg,bg)=>fg.slice(0,3).map((v,i)=>(v*fg[3]+bg[i]*(255-fg[3]))/255).concat(255);
     const solidBackground=el=>{if(!el)return [255,255,255,255];if(backgroundCache.has(el))return backgroundCache.get(el);
       const style=getComputedStyle(el),bg=rgba(style.backgroundColor);let c=null;
       if(style.backgroundImage==='none'&&Number(style.opacity)===1){if(bg[3]===255)c=bg;else{const parent=solidBackground(el.parentElement);if(parent)c=blend(bg,parent);}}
       backgroundCache.set(el,c);return c;};
     // Check every actual button or action link, not only table rows and headings.
     // Local horizontal scrolling is allowed, clipped button labels and overlapping
     // controls are not. This covers the older isolated editor/toolbars, too.
     for(const button of document.querySelectorAll('.workspace :is(button,a.button),dialog[open] :is(button,a.button)')){
       if(!visible(button)||button.closest('dialog:not([open])'))continue;
       const rect=r(button),label=button.textContent.trim(),style=getComputedStyle(button);
       if(/^(Löschen|Entfernen|Bild entfernen|Schrift entfernen|Farbprofil löschen|Verbindung löschen)$/i.test(label)&&!button.disabled&&button.getAttribute('aria-disabled')!=='true'&&!button.hasAttribute('data-confirm')&&!button.closest('[data-confirm]'))out.push('destructive action lacks confirmation: '+label);
       if(label.length>1&&!button.disabled&&button.getAttribute('aria-disabled')!=='true'&&style.backgroundImage==='none'&&Number(style.opacity)===1){const surface=solidBackground(button);if(surface){const fg=luminance(blend(rgba(style.color),surface)),bg=luminance(surface);const ratio=(Math.max(fg,bg)+.05)/(Math.min(fg,bg)+.05);if(ratio<4.5)out.push('action text contrast: '+label+' '+ratio.toFixed(2)+' '+style.color+' / '+style.backgroundColor+' (effective '+surface.slice(0,3).map(x=>Math.round(x)).join(',')+')');}}
       if(rect.width>0&&rect.height>0&&button.textContent.trim()){if(button.scrollWidth>button.clientWidth+t)out.push('visible action label horizontally clipped: '+button.textContent.trim());if(button.scrollHeight>button.clientHeight+t)out.push('visible action label vertically clipped: '+button.textContent.trim()+' ('+button.scrollHeight+'/'+button.clientHeight+'px)');}
     }
     // Status text is information, not decoration. Check its contrast under
     // the effective palette, monochrome and high-contrast settings, and
     // verify that long state labels remain contained.
     for(const badge of document.querySelectorAll('.workspace .badge,dialog[open] .badge')){
       if(!visible(badge)||badge.closest('dialog:not([open])'))continue;
       const label=badge.textContent.trim(),style=getComputedStyle(badge),surface=solidBackground(badge);
       if(label&&surface&&style.backgroundImage==='none'&&Number(style.opacity)===1){
         const fg=luminance(blend(rgba(style.color),surface)),bg=luminance(surface),ratio=(Math.max(fg,bg)+.05)/(Math.min(fg,bg)+.05);
         if(ratio<4.5)out.push('status text contrast: '+label+' '+ratio.toFixed(2)+' '+style.color+' / '+style.backgroundColor);
       }
       if(label&&badge.clientWidth>0){if(badge.scrollWidth>badge.clientWidth+t)out.push('status label horizontally clipped: '+label);if(badge.clientHeight>0&&badge.scrollHeight>badge.clientHeight+t)out.push('status label vertically clipped: '+label);}
     }
     // Header actions must sit with the associated page title, without
     // the fixed-height blank mobile area present in the older demo.
     for(const heading of document.querySelectorAll('.workspace .page-heading')){
       if(!visible(heading))continue;
       const title=heading.querySelector('h1'),group=heading.querySelector('.page-heading-actions');
       if(!title||!group||!visible(group))continue;
       const description=heading.querySelector('p'),textBottom=Math.max(r(title).bottom,description&&visible(description)?r(description).bottom:0),g=r(group);
       const buttons=[...group.querySelectorAll('a,button')].filter(visible);
       if(innerWidth<=620&&g.top-textBottom>32)out.push('page actions separated from heading by '+Math.round(g.top-textBottom)+'px');
       if(innerWidth>=1366&&buttons.length>1&&Math.max(...buttons.map(b=>r(b).bottom))-Math.min(...buttons.map(b=>r(b).bottom))>t)out.push('page heading actions have different baselines');
       if(buttons.length&&g.right>r(heading).right+t)out.push('page heading actions protrude from heading');
     }
     for(const group of document.querySelectorAll('.workspace :is(.actions,.form-actions,.panel-actions,.r53-form-actions,.r53-link-actions,.calendar-year-actions,.theme-preview-switch,.report-filter-actions),dialog[open] :is(.actions,.form-actions)')){
       if(!visible(group)||group.closest('dialog:not([open])'))continue;
       const buttons=[...group.querySelectorAll(':scope > button,:scope > a.button,:scope > form > button,:scope > form > a.button')].filter(visible);
       const bounds=r(group);
       for(const b of buttons){const q=r(b);if(q.left<bounds.left-t||q.right>bounds.right+t)out.push('action outside toolbar: '+b.textContent.trim());}
       for(let i=0;i<buttons.length;i++)for(let j=i+1;j<buttons.length;j++){
         const a=r(buttons[i]),b=r(buttons[j]);
         if(Math.min(a.right,b.right)-Math.max(a.left,b.left)>t&&Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top)>t)out.push('overlapping actions: '+buttons[i].textContent.trim()+' / '+buttons[j].textContent.trim());
       }
     }
     // All persisted image cards use a shared secondary-before-primary footer.
     // At small sizes wrapping is permitted, but never a clipped or detached action.
     for(const footer of document.querySelectorAll('.workspace .image-upload-form>.dn-upload-actions')){
       if(!visible(footer))continue;
       const buttons=[...footer.querySelectorAll(':scope>button')],box=r(footer),card=r(footer.closest('.dn-upload-card'));
       if(buttons.length!==2||buttons[0]?.type!=='reset'||!buttons[0]?.classList.contains('cancel')||buttons[1]?.type!=='submit'||!buttons[1]?.classList.contains('save')){
         out.push('image upload action order or semantics');continue;
       }
       const a=r(buttons[0]),b=r(buttons[1]),height=innerWidth<=850?42:36,radius=innerWidth<=850?'9px':'8px';
       if(Math.abs(a.height-height)>t||Math.abs(b.height-height)>t||getComputedStyle(buttons[0]).borderRadius!==radius||getComputedStyle(buttons[1]).borderRadius!==radius)out.push('image upload footer metrics');
       if(Math.abs(a.top-b.top)<=t&&(b.left-a.right<8-t||Math.abs(a.bottom-b.bottom)>t))out.push('image upload actions misaligned');
       if(a.top>b.top+t||Math.abs(b.right-box.right)>t||box.left<card.left-t||box.right>card.right+t)out.push('image upload action placement');
     }
     for(const cell of document.querySelectorAll('td.action-cell')){
       const buttons=[...cell.querySelectorAll('a.button,button')].filter(e=>visible(e)&&!e.closest('dialog'));
       const c=r(cell);
       for(const b of buttons){const q=r(b);if(q.left<c.left-t||q.right>c.right+t)out.push('action outside cell: '+b.textContent.trim());if(b.scrollWidth>b.clientWidth+t)out.push('button text clipped: '+b.textContent.trim());}
       if(innerWidth>=1366&&buttons.length>1&&Math.max(...buttons.map(b=>r(b).top))-Math.min(...buttons.map(b=>r(b).top))>t)out.push('desktop actions not aligned');
       if(innerWidth>=1366&&buttons.length>1&&Math.max(...buttons.map(b=>r(b).height))-Math.min(...buttons.map(b=>r(b).height))>t)out.push('desktop action heights inconsistent');
       if(innerWidth>=1366&&buttons.length&&Math.abs(Math.max(...buttons.map(b=>r(b).right))-(c.right-parseFloat(getComputedStyle(cell).paddingRight)))>t)out.push('desktop action group not right aligned');
     }
     for(const checkbox of document.querySelectorAll('.workspace :is(.theme-field-grid,.form)>label.check>input[type=checkbox]')){
       if(!visible(checkbox))continue;
       const q=r(checkbox),label=checkbox.parentElement,l=r(label);
       if(q.width>22||q.height>22||q.width<12||q.height<12||Math.abs(q.width-q.height)>t)out.push('checkbox geometry invalid: '+label.textContent.trim());
       if(getComputedStyle(label).flexDirection!=='row'||q.left<l.left-t||q.bottom>l.bottom+t)out.push('checkbox row invalid: '+label.textContent.trim());
     }
     // The original record component distinguishes bold field labels from normal values.
     for(const field of document.querySelectorAll('.workspace :is(.r52-section,.profile-section) .theme-field-grid>label>:is(input[type=text],input[type=email],input[type=number],input[type=password],select,textarea)')){
       if(!visible(field))continue;
       const style=getComputedStyle(field),q=r(field),label=r(field.parentElement);
       if(style.fontWeight!=='400')out.push('master record field font weight: '+field.name+' '+style.fontWeight);
       if(style.borderRadius!=='8px')out.push('master record field radius: '+field.name+' '+style.borderRadius);
       if(q.left<label.left-t||q.right>label.right+t)out.push('master record field outside label: '+field.name);
     }
     for(const p of document.querySelectorAll('.table-filter-fields,.table-tools')){
      const q=r(p);
      for(const field of p.querySelectorAll('input:not([type=hidden]),select'))if(visible(field)){const f=r(field);if(f.left<q.left-t||f.right>q.right+t)out.push('filter outside grid');}
     }
     for(const head of document.querySelectorAll('.page-heading:has(.page-heading-actions)')){
       const actions=head.querySelector('.page-heading-actions'),title=head.firstElementChild;
       const a=r(actions),h=r(title),outer=r(head);
       if(innerWidth>=1366&&Math.abs((a.top+a.bottom)-(h.top+h.bottom))>2*t)out.push('page heading actions not vertically centered');
       if(innerWidth>=1366&&Math.abs(a.right-outer.right)>t)out.push('page heading actions not right aligned');
       for(const b of actions.querySelectorAll('a,button'))if(visible(b)){const x=r(b);if(x.left<outer.left-t||x.right>outer.right+t||b.scrollWidth>b.clientWidth+t)out.push('page heading action clipped: '+b.textContent.trim());}
     }
     for(const nav of document.querySelectorAll('.session-month-nav')){
       const a=nav.querySelector('.month-picker button'),b=nav.querySelector('a:last-child');
       if(a&&b&&b!==nav.querySelector('.month-picker a')&&innerWidth>=1366&&Math.abs(r(a).bottom-r(b).bottom)>t)out.push('calendar buttons not aligned');
     }
     for(const form of document.querySelectorAll('.report-filter')){
       const fields=[...form.querySelectorAll('select,.r52-date-display,input[type=date],.report-filter-actions button,.report-filter-actions a')].filter(visible);
       if(innerWidth>=1366){const rows=fields.reduce((m,e)=>{const k=Math.round(r(e).top/10)*10;(m[k]??=[]).push(e);return m;},{});for(const row of Object.values(rows))if(Math.max(...row.map(e=>r(e).bottom))-Math.min(...row.map(e=>r(e).bottom))>t)out.push('report filter baseline not aligned');}
       for(const field of fields){const f=r(field),p=r(form);if(f.left<p.left-t||f.right>p.right+t)out.push('report filter overflow');}
     }
     return out;
    });
    for(const i of issues)failures.push(label+' '+i);
    results.push({label,issues});
    if((w===1920||w===390)&&(colors==='organization'||issues.length))await page.screenshot({path:'/tmp/sm-r0856-browser/'+label.replace(/[^\w-]/g,'_')+'.png',fullPage:true,timeout:10000});
   }catch(e){
    const diagnostic=await page.evaluate(()=>({state:document.readyState,shell:!!document.querySelector('.app-shell'),login:!!document.querySelector('input[name=password]'),preview:!!document.querySelector('#theme-preview-frame'),navigation:Math.round(performance.now())})).catch(()=>null);
    failures.push(label+' '+e.message+' '+JSON.stringify(diagnostic));
    const slug='route-failure-'+label.replace(/[^\w-]/g,'_');
    await fs.writeFile('/tmp/sm-r0856-browser/'+slug+'.txt',JSON.stringify({requested:url.href,actual:page.url(),title:await page.title().catch(()=>''),body:await page.locator('body').innerText({timeout:3000}).catch(()=>''),message:e.message},null,2));
    await page.screenshot({path:'/tmp/sm-r0856-browser/'+slug+'.png',fullPage:true,timeout:10000}).catch(()=>{});
    continue;
   }
  }
 }
 }
}
await page.setViewportSize({width:1920,height:1080});
await page.emulateMedia({colorScheme:'light'});
await page.goto(base+'?page=account');
await page.locator('input[name=colors][value=organization]').check();
await page.locator('.personal-save button').click();
await page.waitForLoadState('domcontentloaded');
assert.equal(await page.locator('html').getAttribute('data-personal-colors'),'organization','organization mode restored');
// The exhaustive layout matrix alone navigates and resizes this tab hundreds
// of times. Begin the independent mutation suite in a fresh browser process,
// not a tab in the previous process. Preserve the authenticated browser
// state and the actual DB, all accumulated failures and measured layouts.
// This is an unconditional phase boundary for both engines, never a retry.
console.log('STAGE browser: fresh process for mutation suite after layout matrix');
const authenticatedState=await page.context().storageState();
await browser.close();
browser=await launchBrowser();
page=await openPage(authenticatedState);
await page.emulateMedia({colorScheme:'light'});
await page.goto(base+'?page=dashboard',{waitUntil:'load'});
assert(await page.locator('.app-shell').isVisible(),'authenticated state survived phase boundary');
assert.equal(await page.locator('html').getAttribute('data-personal-colors'),'organization');
console.log('STAGE browser: authenticated mutation suite ready');
// Playwright library calls such as evaluate(), viewport changes or events can
// wait indefinitely if the browser's protocol stops responding. A timeout is
// a real failure, never a skipped case or an automatic retry of a mutation.
async function check(name,fn){
 console.log('START '+name);
 let deadline;let expired=false;
 try{
  await Promise.race([Promise.resolve().then(async()=>{
   // A test case is a complete business workflow. Isolate browser processes
   // at every case boundary, preserving the real authenticated session,
   // persisted database and prior viewport. This is unconditional in both
   // engines; a failed action is never repeated in a fresh process.
   console.log('STAGE browser: independent case process '+name);
   const viewport=page.viewportSize()||{width:1920,height:1080};
   const storageState=await page.context().storageState();
   await browser.close();
   browser=await launchBrowser();
   page=await openPage(storageState,viewport);
   await page.emulateMedia({colorScheme:'light'});
   await fn();
  }),new Promise((_,reject)=>{deadline=setTimeout(()=>{expired=true;reject(new Error('Case deadline exceeded (180 s): '+name));},180000);})]);
  console.log('PASS '+name);
 }catch(e){
  const slug=name.toLowerCase().replace(/[^a-z0-9]+/g,'-').slice(0,90);
  failures.push(name+' '+e.stack+' URL: '+page.url());
  console.error('FAIL '+name+' '+e.message+' URL: '+page.url());
  if(expired){
   // Preserve the last server-side request history on a protocol timeout.
   // The server here is exclusively the seeded isolated fixture, not production.
   const httpTail=await fs.readFile('/tmp/sm-r0856-browser/http.log','utf8').then(log=>log.trimEnd().split('\n').slice(-36).join('\n')).catch(e=>'HTTP log unavailable: '+e.message);
   console.error('DIAGNOSTIC isolated HTTP tail after deadline:\n'+httpTail);
   await fs.writeFile('/tmp/sm-r0856-browser/results.json',JSON.stringify({routes:routes.size,viewports:sizes.length,schemes:2,checks:results.length,failures,errors,results,aborted:true,failedCase:name},null,2));
   throw e; // stop the run; an interrupted mutation must not continue in parallel
  }
  await page.screenshot({path:'/tmp/sm-r0856-browser/failure-'+slug+'.png',fullPage:true,timeout:5000}).catch(()=>{});
  await fs.writeFile('/tmp/sm-r0856-browser/failure-'+slug+'.txt',await page.locator('body').innerText({timeout:5000}).catch(()=>''));
 }finally{clearTimeout(deadline);}
}
await check('Approved topbar activity shortcut opens the actual admin log',async()=>{
 await page.setViewportSize({width:1920,height:1080});await page.goto(base+'?page=dashboard');
 const shortcut=page.locator('.topbar-audit-link');assert(await shortcut.isVisible());
 const box=await shortcut.boundingBox();assert(Math.abs(box.width-32)<=1&&Math.abs(box.height-32)<=1);
 await shortcut.click();await page.waitForURL(/page=audit/);assert(await page.getByRole('heading',{name:'Änderungsprotokoll',exact:true}).first().isVisible());
 await page.setViewportSize({width:390,height:844});assert(!(await shortcut.isVisible()));
 await page.setViewportSize({width:1920,height:1080});
});
await check('Organization legal defaults are validated, exported and inherited only by new landing drafts',async()=>{
 await page.setViewportSize({width:1920,height:1080});
 await page.goto(base+'?page=landing&edit='+f.published);
 const original=[await page.locator('[name=imprint]').inputValue(),await page.locator('[name=privacy]').inputValue()];
 await page.goto(base+'?page=organization');
 const form=page.locator('form:has(>input[name=action][value=organization])');
 const names=['company_imprint','company_privacy'],values=['https://example.invalid/impressum-test','https://example.invalid/datenschutz-test'];
 const initial=await Promise.all(names.map(n=>form.locator('[name='+n+']').inputValue()));
 const save=async vals=>{
   for(let i=0;i<names.length;i++)await form.locator('[name='+names[i]+']').fill(vals[i]);
   await form.locator('button.save').click();
   await form.waitFor();
 };
 try{
  await save(values);
  for(let i=0;i<names.length;i++)assert.equal(await form.locator('[name='+names[i]+']').inputValue(),values[i]);
  const exported=await page.request.get(base+'?export=configuration');assert.equal(exported.status(),200);
  const config=await exported.json();for(let i=0;i<names.length;i++)assert.equal(config.organization[names[i]],values[i]);
  const posted=await form.evaluate(e=>Object.fromEntries(new FormData(e)));
  posted.company_privacy='http://example.invalid/insecure';
  await page.request.post(base+'?page=organization',{form:posted});
  await page.reload();assert.equal(await form.locator('[name=company_privacy]').inputValue(),values[1],'insecure URL does not replace stored setting');
  await page.goto(base+'?page=landing&edit=new');
  assert.deepEqual([await page.locator('[name=imprint]').inputValue(),await page.locator('[name=privacy]').inputValue()],values);
  await page.goto(base+'?page=landing&edit='+f.published);
  assert.deepEqual([await page.locator('[name=imprint]').inputValue(),await page.locator('[name=privacy]').inputValue()],original,'existing landing remains untouched');
 }finally{await page.goto(base+'?page=organization');await save(initial);}
});
await check('One organization logo workspace, independent dark logo and immutable asset versions',async()=>{
 await page.setViewportSize({width:1920,height:1080});await page.goto(base+'?page=organization');
 const cards=page.locator('#firm-logos .dn-upload-card');
 assert.equal(await cards.count(),2);
 const standard=cards.filter({has:page.locator('input[name=kind][value=organization_logo]')});
 const dark=cards.filter({has:page.locator('input[name=kind][value=organization_logo_dark]')});
 const standardURL=await standard.locator('img.preview-image').getAttribute('src');
 assert.equal(await dark.locator('img.preview-image').getAttribute('src'),standardURL,'fallback displays existing standard logo');
 const standardBytes=await (await page.request.get(new URL(standardURL,base).href)).body();
 assert.equal(await page.locator('form:has(input[name=action][value=branding])').count(),0,'no duplicate legacy color editor');
 await page.getByRole('link',{name:'Portal-Design & Farbprofile',exact:true}).last().click();
 await page.locator('.dn-data-table').first().waitFor();assert.match(page.url(),/page=portal_design/);
 await page.goto(base+'?page=organization&section=design');assert.equal(await cards.count(),2,'legacy route resolves to same company workspace');
 const bytes=Buffer.from((await fs.readFile('tests/reference_logo.webp.b64','utf8')).trim(),'base64');
 await dark.locator('input[type=file]').setInputFiles({name:'logo-dark.webp',mimeType:'image/webp',buffer:bytes});
 await dark.locator('canvas:not([hidden])').waitFor();
 await dark.getByRole('button',{name:'Bild speichern',exact:true}).click();
 await page.waitForURL(/page=organization#firm-logos/);
 const darkURL=await dark.locator('img.preview-image').getAttribute('src');assert.match(darkURL,/image=organization_logo_dark/);
 assert.deepEqual(await (await page.request.get(new URL(standardURL,base).href)).body(),standardBytes);
 await page.locator('html').evaluate(e=>e.setAttribute('data-theme','dark'));
 assert(await page.locator('.brand-logo-dark').isVisible());assert(!(await page.locator('.brand-logo-standard').isVisible()));
 await page.locator('html').evaluate(e=>e.setAttribute('data-theme','light'));
 assert(await page.locator('.brand-logo-standard').isVisible());assert(!(await page.locator('.brand-logo-dark').isVisible()));
 const guest=await browser.newPage({viewport:{width:390,height:844}});
 try{await guest.goto(base);assert.match(await guest.locator('.auth-logo').getAttribute('src'),/organization_logo_dark/);await guest.locator('.auth-logo').evaluate(e=>e.decode());}finally{await guest.close()}
 for(const [w,h] of sizes){
  await page.setViewportSize({width:w,height:h});
  assert(await cards.first().evaluate(e=>document.documentElement.scrollWidth<=innerWidth+2),'company logo editor does not overflow');
  if(w===1920||w===390)await page.screenshot({path:'/tmp/sm-r0856-browser/organization-logos-'+w+'.png',fullPage:true});
 }
 assert.deepEqual(await dark.getByRole('button',{name:'Bild entfernen',exact:true}).evaluate(b=>[b.form.querySelector('input[name=action]')?.value,b.name,b.value]),['image_upload','action','image_remove'],'The submitter overrides the upload form action');
 await dark.getByRole('button',{name:'Bild entfernen',exact:true}).click();
 const confirm=page.locator('.record-confirm-dialog');await confirm.waitFor();
 // Moving the mouse off the invoking row prevents a centered dialog from
 // opening directly beneath the pointer and inadvertently measuring hover.
 await page.mouse.move(0,0);
 const colors=await confirm.evaluate(e=>{const cancel=e.querySelector('footer button.cancel'),close=e.querySelector('.confirm-close'),del=e.querySelector('footer button.danger');return [getComputedStyle(cancel).color,getComputedStyle(close).color,getComputedStyle(del).backgroundColor]});assert.equal(colors[0],colors[1],'Cancel is a neutral portal action');assert.equal(colors[2],'rgb(180, 35, 24)','Delete base is red');
 await confirm.locator('.danger').hover();
 await page.waitForFunction(()=>getComputedStyle(document.querySelector('.record-confirm-dialog .danger')).backgroundColor==='rgb(146, 26, 18)');
 await page.mouse.move(0,0);
 await confirm.getByRole('button',{name:'Abbrechen',exact:true}).click();assert.match(await dark.locator('img.preview-image').getAttribute('src'),/organization_logo_dark/);
 await dark.getByRole('button',{name:'Bild entfernen',exact:true}).click();await confirm.locator('.danger').click();
 await page.waitForURL(/page=organization#firm-logos/);
 await dark.locator('img.preview-image[src*="image=organization_logo&"]').waitFor();
 assert.equal(await dark.locator('img.preview-image').getAttribute('src'),standardURL);
 assert.deepEqual(await (await page.request.get(new URL(standardURL,base).href)).body(),standardBytes);
 await page.setViewportSize({width:1366,height:900});
});
await check('Mobile identity columns remain readable and role filter available',async()=>{
 await page.setViewportSize({width:390,height:844});await page.goto(base+'?page=users');
 const table=page.locator('main .table-scroll').first();await table.waitFor();
 const email=table.locator('tbody td[data-label="E-Mail"]').first();const name=table.locator('tbody td[data-label="Name"]').first();
 assert.ok(await email.count(),'email field exists');assert.ok((await email.boundingBox()).width>=198,'mobile email column does not collapse');
 if(await name.count())assert.ok((await name.boundingBox()).width>=130,'mobile name column remains legible');
 assert.ok(await page.locator('select.table-quick option').filter({hasText:'Alle Rollen'}).count(),'role filter');
 assert.ok(await table.evaluate(e=>e.scrollWidth>e.clientWidth&&document.documentElement.scrollWidth<=innerWidth+2),'scroll local, not document');
 await page.setViewportSize({width:1920,height:1080});
});
await check('Mobile landing titles remain readable and profile shortcut opens user administration',async()=>{
 await page.setViewportSize({width:390,height:844});
 await page.goto(base+'?page=landing');
 assert.equal(await page.locator('.page-heading p').innerText(),'Inhalte und Gestaltung unabhängig von der Terminplanung verwalten.');
 assert.equal(await page.locator('.panel-header h2').first().innerText(),'Landingpages');
 assert.equal(await page.locator('.workorder-table th.dn-action-col').first().innerText(),'AKTIONEN');
 for(const label of ['Landingpage','Überschrift','Standardtyp (Formulare)']){
  const cell=page.locator('.workorder-table tbody td[data-label="'+label+'"]').first();
  assert(await cell.count(),label+' column exists');
  const metric=await cell.evaluate(e=>({width:e.getBoundingClientRect().width,wordBreak:getComputedStyle(e).wordBreak,overflowWrap:getComputedStyle(e).overflowWrap}));
  assert(metric.width>=174&&metric.wordBreak==='normal'&&metric.overflowWrap==='break-word',label+' '+JSON.stringify(metric));
 }
 assert(await page.locator('.table-scroll').first().evaluate(e=>e.scrollWidth>e.clientWidth&&document.documentElement.scrollWidth<=innerWidth+2),'table scrolls locally');
 await page.goto(base+'?page=profiles');
 const shortcut=page.locator('.panel-header').getByRole('link',{name:'Benutzer & Rollen',exact:true});
 assert(await shortcut.isVisible(),'approved direct link to user administration');
 await shortcut.click();await page.waitForURL('**/?page=users');assert(await page.locator('.workspace .workorder-table').first().isVisible());
 await page.setViewportSize({width:1920,height:1080});
});
await check('Reference controls and mobile table actions remain visible and keyboard reachable',async()=>{
 await page.goto(base+'?page=sessions');
 const scroll=page.locator('.workspace .table-scroll').first();
 const header=scroll.locator('thead th').first();
 const box=await header.boundingBox(); assert(box.height>=38&&box.height<=49,'reference table header: '+box.height);
 const search=page.locator('.table-search-field').first();
 assert(await search.locator('span[aria-hidden=true]').isVisible(),'reference search icon is visible');
 assert.equal(await search.evaluate(e=>getComputedStyle(e,'::before').content),'none','no duplicate search glyph');
 const select=page.locator('.table-tools select').first();
 assert.notEqual(await select.evaluate(e=>getComputedStyle(e).backgroundImage),'none');
 await page.setViewportSize({width:390,height:844});
 const result=await scroll.evaluate(e=>{
   const right=e.querySelector('tbody tr:first-child .action-cell .r52-inline-actions > :last-child');
   e.focus();e.scrollLeft=e.scrollWidth;
   const box=e.getBoundingClientRect(),end=right?.getBoundingClientRect();
   return {scrollable:e.scrollWidth>e.clientWidth,focused:document.activeElement===e,reached:!!end&&end.right<=box.right+3,documentOverflow:document.documentElement.scrollWidth>innerWidth+3};
 });
 assert(result.scrollable&&result.focused&&result.reached&&!result.documentOverflow,JSON.stringify(result));
 await page.setViewportSize({width:1920,height:1080});
});
await check('Personal working hours profile CRUD, weekly editor, security confirmation and calendar separation',async()=>{
 await page.setViewportSize({width:1366,height:900});await page.goto(base+'?page=my_hours');
 const table=page.locator('main .table-scroll').first();await table.waitFor();
 assert.equal(await table.locator('tbody tr').count(),1);
 await page.getByRole('link',{name:'+ Arbeitszeitprofil',exact:true}).click();
 await page.locator('#hours-profile-dialog[open]').waitFor();
 assert.equal(await page.locator('main .table-scroll').count(),1);
 const form=page.locator('#hours-profile-dialog form:has(input[name=action][value=hours_profile_save])');
 assert.equal(await form.locator('[name=mode]').inputValue(),'standard');
 assert.equal(await form.locator('[name=work_active_1]').isDisabled(),true,'inherited days cannot be edited');
 assert.equal(await form.locator('[name=work_start_1]').isDisabled(),true,'inherited time cannot be edited');
 await form.locator('[name=mode]').selectOption('individual');
 assert.equal(await form.locator('[name=work_active_1]').isEnabled(),true,'individual days can be enabled');
 for(let d=1;d<=7;d++)await form.locator('[name=work_active_'+d+']').check();
 // All days must cover the existing scheduled open consultations.
 await form.locator('[name=work_start_7]').fill('06:10');await form.locator('[name=work_end_7]').fill('06:20');
 await form.locator('button.save').click();await page.waitForURL(/page=my_hours$/);
 const row=page.locator('main tbody tr').filter({hasText:'06:10'});await row.waitFor();
 const worktimeLines=row.locator('td').nth(3).locator(':scope > div');
 assert.equal(await worktimeLines.count(),7,'one visible line per workday as in the master');
 assert.match(await worktimeLines.last().innerText(),/^So 06:10–06:20$/);
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 assert.equal(await form.locator('[name=work_start_7]').inputValue(),'06:10');
 await form.locator('[name=work_end_7]').fill('06:30');
 await form.locator('button.save').click();await page.waitForURL(/page=my_hours$/);
 assert.match(await row.innerText(),/06:30/);
 await row.getByRole('link',{name:'Zeitfenster',exact:true}).click();
 assert.equal(await page.locator('main tbody tr').count(),7);
 await page.getByRole('link',{name:'+ Zeitfenster',exact:true}).click();
 await page.locator('[name=weekday]').selectOption('7');
 await page.locator('[name=start]').fill('07:10');await page.locator('[name=end]').fill('07:20');
 await page.locator('form:has(input[name=action][value=hours_add]) button.save').click();
 await page.waitForURL(new RegExp('page=my_hours&edit=windows-'+f.admin+'$'));
 assert.equal(await page.locator('main tbody tr').count(),8);
 await page.goto(base+'?page=my_hours');await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 assert.equal(await form.locator('[name="extra[0][start_time]"]').inputValue(),'07:10');
 await form.locator('button.save').click();await page.waitForURL(/page=my_hours$/);assert.match(await row.innerText(),/07:10/);
 assert.equal(await worktimeLines.count(),7,'additional windows remain grouped under their workday');
 assert.match(await worktimeLines.last().innerText(),/^So 06:10–06:30, 07:10–07:20$/);
 await row.getByRole('button',{name:'Löschen'}).click();
 await page.locator('.record-confirm-dialog').getByRole('button',{name:'Abbrechen'}).click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen'}).click();
 await page.locator('.record-confirm-dialog').getByRole('button',{name:'Löschen',exact:true}).click();
 await page.waitForURL(/page=my_hours$/);assert.equal(await row.count(),0);assert.equal(await page.locator('main tbody tr').count(),1);
 await page.goto(base+'?page=calendar');assert.equal(await page.locator('main').getByText('Arbeitszeitprofile',{exact:true}).count(),0);
});
await check('Absence modal: inclusive dates, substitute assignment, validation, timed edit, delete',async()=>{
 await page.goto(base+'?page=my_absences');
 await page.getByRole('link',{name:'+ Abwesenheit',exact:true}).click();
 const dialog=page.locator('#absence-editor-dialog[open]');await dialog.waitFor();
 assert.equal(await page.locator('main .table-scroll').count(),1);
 const form=dialog.locator('form');
 assert.equal(await form.locator('[name=absence_mode]').inputValue(),'days');
 assert(await form.locator('[name=start_time]').isHidden());
 const more=form.locator('.absence-options');assert.equal(await more.getAttribute('open'),null);assert(await form.locator('[name=label]').isHidden());
 const closedHeight=(await dialog.boundingBox()).height;
 await more.locator('summary').click();assert(await form.locator('[name=label]').isVisible());assert((await dialog.boundingBox()).height>closedHeight);
 const replacement=await form.locator('[name=replacement] option').evaluateAll(os=>os.filter(o=>!o.disabled&&o.value!=='0').map(o=>({id:o.value,name:o.textContent}))[0]);assert(replacement);
 await form.locator('label:has(input[name=start_day]) .r52-date-display').fill('21.01.2099');await form.locator('label:has(input[name=end_day]) .r52-date-display').fill('20.01.2099');
 await form.locator('[name=replacement]').selectOption(replacement.id);
 await form.locator('[name=label]').fill('CI browser Urlaub');
 await form.locator('button.save').click();
 await dialog.waitFor();assert(await dialog.locator('.plan-errors .error').isVisible());assert(await more.getAttribute('open')!==null);
 assert.equal(await form.locator('[name=label]').inputValue(),'CI browser Urlaub');
 assert.equal(await form.locator('[name=replacement]').inputValue(),replacement.id);
 await form.locator('label:has(input[name=end_day]) .r52-date-display').fill('23.01.2099');
 await form.locator('button.save').click();await page.waitForURL(/page=my_absences$/);
 const row=page.locator('main tbody tr').filter({hasText:'CI browser Urlaub'});await row.waitFor();
 assert.match(await row.innerText(),/21\.01\.2099/);assert.match(await row.innerText(),/23\.01\.2099/);assert((await row.innerText()).includes(replacement.name));
 const absenceEdit=await row.getByRole('link',{name:'Bearbeiten',exact:true}).getAttribute('href');
 const absenceId=new URL(absenceEdit,base).searchParams.get('edit');
 await page.goto(base+'?page=calendar&month=2099-01');
 const calendarAbsence=page.locator('.unified-month-grid a.status-block').filter({hasText:'CI browser Urlaub'}).first();
 await calendarAbsence.click();await dialog.waitFor();assert.equal(await dialog.locator('input[name=id]').inputValue(),absenceId);
 assert.equal(await dialog.locator('input[name=label]').inputValue(),'CI browser Urlaub');
 assert(await page.locator('.unified-month-grid').isVisible(),'calendar stays behind the absence editor');
 await dialog.getByRole('link',{name:'Abbrechen',exact:true}).click();await page.waitForURL(/page=calendar&month=2099-01&advisor_filter=0$/);
 await page.locator('.unified-month-grid a.status-block').filter({hasText:'CI browser Urlaub'}).first().click();await dialog.waitFor();
 assert(await more.getAttribute('open')!==null);await form.locator('[name=absence_mode]').selectOption('time');
 await form.locator('[name=start_time]').fill('09:00');await form.locator('[name=end_time]').fill('13:00');
 await form.locator('label:has(input[name=end_day]) .r52-date-display').fill('20.01.2099');
 await form.locator('button.save').click();await dialog.waitFor();
 assert(await dialog.locator('.plan-errors .error').isVisible());assert(await page.locator('.unified-month-grid').isVisible());
 assert.equal(await form.locator('input[name=label]').inputValue(),'CI browser Urlaub');
 await form.locator('label:has(input[name=end_day]) .r52-date-display').fill('23.01.2099');
 await form.locator('button.save').click();await page.waitForURL(/page=calendar&month=2099-01&advisor_filter=0$/);
 await page.goto(base+'?page=my_absences');assert.match(await row.innerText(),/09:00/);assert.match(await row.innerText(),/13:00/);
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
});
await check('Unified reference save and cancel colors in record editors',async()=>{
 for(const route of ['types','topics','profiles','hours','organization_calendar','users']){
  await page.goto(base+'?page='+route+'&edit=new');
  const buttons=page.locator('main .form > .actions:has(.save):has(.cancel)').first();await buttons.waitFor();
  const colors=await buttons.evaluate(e=>{
   const probe=document.createElement('span');e.append(probe);
   const get=(variable)=>{probe.style.backgroundColor='var('+variable+')';return getComputedStyle(probe).backgroundColor};
   const out={save:getComputedStyle(e.querySelector('.save')).backgroundColor,cancel:getComputedStyle(e.querySelector('.cancel')).backgroundColor,primary:get('--ref-primary'),secondary:get('--ref-secondary')};probe.remove();return out;
  });
  assert.equal(colors.save,colors.primary,route+' primary action');assert.equal(colors.cancel,colors.secondary,route+' non-destructive cancel');
 }
});
await check('Organization work hours reference grid and responsive alignment',async()=>{
 await page.setViewportSize({width:1920,height:1080});await page.goto(base+'?page=hours');
 const grid=page.locator('.organization-hours-grid');assert.equal(await grid.locator('.organization-hours-row').count(),7);
 assert.equal(await grid.locator('input[type=checkbox]').count(),7);
 const day=grid.locator('[name=work_active_6]'),time=grid.locator('[name=work_start_6]'),wasChecked=await day.isChecked();
 const initial=await time.inputValue();await day.uncheck();
 assert.equal(await time.isDisabled(),true,'inactive days are disabled');
 assert.equal(await grid.evaluate(e=>new FormData(e.closest('form')).get('work_start_6')),initial,'disabled day retains persisted value');
 await day.check();assert.equal(await time.isEnabled(),true,'reactivated day is editable');
 if(!wasChecked)await day.uncheck();
 for(const row of await grid.locator('.organization-hours-row').all()){
  const bounds=await row.locator('input:not([type=checkbox])').evaluateAll(es=>es.map(e=>e.getBoundingClientRect()));
  assert.equal(bounds.length,3);assert(Math.max(...bounds.map(r=>r.bottom))-Math.min(...bounds.map(r=>r.bottom))<=3,'weekly hours input baseline');
 }
 await page.setViewportSize({width:390,height:844});assert.equal(await grid.locator('input[type=time]').count(),14);assert((await grid.boundingBox()).width<=390);
 const scrolling=await grid.locator('.organization-hours-scroll').evaluate(e=>({width:e.clientWidth,scrollWidth:e.scrollWidth,tabIndex:e.tabIndex,overflow:getComputedStyle(e).overflowX,rows:[...e.querySelectorAll('.organization-hours-row')].map(r=>r.getBoundingClientRect().height)}));
 assert(scrolling.scrollWidth>=510&&scrolling.scrollWidth>scrolling.width&&scrolling.tabIndex===0&&scrolling.overflow==='auto','original worktime grid scrolls locally by keyboard');
 assert(await grid.locator('.organization-hours-scroll').evaluate(e=>{e.scrollLeft=e.scrollWidth;const r=e.getBoundingClientRect();const ok=e.scrollLeft>0&&r.right<=innerWidth+1&&document.documentElement.scrollWidth<=innerWidth+1;e.scrollLeft=0;return ok;}),'weekday table must scroll locally without expanding the document');
 assert(scrolling.rows.every(h=>Math.abs(h-74)<=1),'original row height');
 await page.setViewportSize({width:1920,height:1080});
});
await check('Organization calendar policy, annual filtering, school holiday CRUD and confirmation',async()=>{
 console.log('STAGE calendar policy: responsive annual filter and school holiday dialog');
 const year=f.date.slice(0,4);await page.setViewportSize({width:1920,height:1080});await page.goto(base+'?page=organization_calendar&year='+year);
 const policy=page.locator('.calendar-policy-grid');assert.equal(await policy.locator('input').count(),2);
 const yearForm=page.locator('.calendar-year-form');
 const coords=await yearForm.locator('input[type=number],button').evaluateAll(es=>es.map(e=>e.getBoundingClientRect().bottom));assert(Math.abs(coords[0]-coords[1])<=3,'year control baseline');
 await page.setViewportSize({width:390,height:844});assert((await policy.boundingBox()).width<=390);
 await page.setViewportSize({width:1920,height:1080});await page.getByRole('link',{name:'+ Schulferien',exact:true}).click();
 const periodDialog=page.locator('#period-editor-dialog[open]');await periodDialog.waitFor();
 const periodLayout=async()=>periodDialog.locator('form>.form-field-full,form>label').evaluateAll(es=>es.filter(e=>e.tagName==='LABEL').map(e=>({label:e.textContent.trim(),x:e.getBoundingClientRect().x,y:e.getBoundingClientRect().y,w:e.getBoundingClientRect().width})));
 let layout=await periodLayout();assert(Math.abs(layout[0].y-layout[1].y)<=1&&layout[1].x>layout[0].x&&Math.abs(layout[0].w-layout[1].w)<=1,'reference two-column period layout');
 await page.setViewportSize({width:390,height:844});layout=await periodLayout();assert(Math.abs(layout[0].x-layout[1].x)<=1&&layout[1].y>layout[0].y,'mobile period fields stack');
 await page.setViewportSize({width:1920,height:1080});

 assert.match(await periodDialog.locator('h2').innerText(),/Schulferien/);
 assert.equal(await periodDialog.getByRole('link',{name:'Abbrechen',exact:true}).getAttribute('href'),'?page=organization_calendar&year='+year);
 console.log('STAGE calendar policy: create school holiday');
 const form=periodDialog.locator('form:has(input[name=action][value=calendar_period_save])');
 await form.locator('[name=label]').fill('Browser Ferien Test');await form.locator('[name=region]').selectOption('Nordrhein-Westfalen');await form.locator('[name=notes]').fill('CI interne Feriennotiz');
 for(const name of ['start','end'])await form.locator('label:has(input[name='+name+']) .r52-date-display').fill(f.date.split('-').reverse().join('.'));
 await form.locator('button.save').click();await page.waitForURL(/page=organization_calendar&year=/);
 const row=page.locator('main tbody tr').filter({hasText:'Browser Ferien Test'});await row.waitFor();assert(await row.getByText('Nordrhein-Westfalen',{exact:true}).isVisible());
 console.log('STAGE calendar policy: calendar hint and edit');
 await page.goto(base+'?page=calendar&month='+f.date.slice(0,7));
 const hint=page.locator('.unified-month-grid a.status-hint').filter({hasText:'Browser Ferien Test'}).first();
 await hint.click();await form.waitFor();assert.equal(await form.locator('[name=label]').inputValue(),'Browser Ferien Test');assert.equal(await form.locator('[name=region]').inputValue(),'Nordrhein-Westfalen');assert.equal(await form.locator('[name=notes]').inputValue(),'CI interne Feriennotiz');
 await form.locator('[name=label]').fill('Browser Ferien Test geändert');await form.locator('button.save').click();await page.waitForURL(/page=organization_calendar&year=/);
 console.log('STAGE calendar policy: cancel and confirm school holiday removal');
 await row.getByRole('button',{name:'Löschen'}).click();await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen'}).click();await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
 console.log('STAGE calendar policy: create and edit bridge day');
 await page.getByRole('link',{name:'+ Sondertag / Betriebsferien',exact:true}).click();await form.waitFor();
 assert.equal(await form.locator('[name=closed]').inputValue(),'1');
 await form.locator('[name=label]').fill('Browser Brückentag Test');await form.locator('[name=kind]').selectOption('bridge');
 await form.locator('[name=region]').selectOption('Hessen');await form.locator('[name=closed]').selectOption('0');await form.locator('[name=notes]').fill('Brückentag ohne Sperre');
 for(const name of ['start','end'])await form.locator('label:has(input[name='+name+']) .r52-date-display').fill(f.date.split('-').reverse().join('.'));
 await form.locator('button.save').click();await page.waitForURL(/page=organization_calendar&year=/);
 const bridge=page.locator('main tbody tr').filter({hasText:'Browser Brückentag Test'});await bridge.waitFor();assert(await bridge.getByText('Brückentag',{exact:true}).isVisible());assert(await bridge.getByText('Planungshinweis',{exact:true}).isVisible());
 await bridge.getByRole('link',{name:'Bearbeiten',exact:true}).click();await form.waitFor();assert.equal(await form.locator('[name=notes]').inputValue(),'Brückentag ohne Sperre');assert.equal(await form.locator('[name=region]').inputValue(),'Hessen');assert.equal(await form.locator('[name=kind]').inputValue(),'bridge');
 await page.setViewportSize({width:390,height:844});const note=await form.locator('[name=notes]').boundingBox(),dialog=await periodDialog.boundingBox();assert(note.x>=dialog.x-1&&note.x+note.width<=dialog.x+dialog.width+1);
 console.log('STAGE calendar policy: final bridge day removal: cancel mobile editor');
 await form.getByRole('link',{name:'Abbrechen',exact:true}).click();
 await page.waitForURL(base+'?page=organization_calendar&year='+year,{waitUntil:'load'});
 await bridge.waitFor({state:'visible'});
 assert.equal(await page.locator('#period-editor-dialog[open]').count(),0,'cancel returns to table, record remains');
 console.log('STAGE calendar policy: final bridge day removal: resize table after committed navigation');
 await page.setViewportSize({width:1920,height:1080});
 assert.equal(await page.evaluate(()=>innerWidth),1920);
 console.log('STAGE calendar policy: final bridge day removal: open confirmation');
 await bridge.getByRole('button',{name:'Löschen',exact:true}).click();
 assert.match(await page.locator('.record-confirm-dialog .record-confirm-name').innerText(),/Browser Brückentag Test/);
 console.log('STAGE calendar policy: final bridge day removal: confirm POST and persisted disappearance');
 const [deletedResponse]=await Promise.all([
  page.waitForResponse(r=>r.request().method()==='POST'&&new URL(r.url()).searchParams.get('page')==='organization_calendar',{timeout:15000}),
  page.locator('.record-confirm-dialog .danger').click(),
 ]);
 assert.equal(deletedResponse.status(),303,'actual server redirect after confirmed deletion');
 await bridge.waitFor({state:'detached'});
 console.log('STAGE calendar policy: final bridge day removal: completed');
});
await check('Holiday dialog follows master, whole-day date, duplicate validation and destructive confirmation',async()=>{
 const year='2032',date='28.03.2032';
 await page.goto(base+'?page=organization_calendar&year='+year);
 await page.getByRole('link',{name:'+ Feiertag',exact:true}).click();
 const d=page.locator('#holiday-editor-dialog[open]');await d.waitFor();
 const form=d.locator('form');assert.equal(await form.locator('input[name=label]').count(),1);assert.equal(await form.locator('[name=advisor],[name=start],[name=end],[name=kind]').count(),0,'no unrelated adviser or interval inputs');
 await form.locator('.r52-date-display').fill(date);await form.locator('[name=label]').fill('CI Feiertag DST');
 await page.setViewportSize({width:390,height:844});assert((await d.boundingBox()).width<=390);
 await d.getByRole('button',{name:'Speichern',exact:true}).click();await page.waitForURL(/page=organization_calendar&year=2032$/);
 const row=page.locator('tbody tr').filter({hasText:'CI Feiertag DST'});await row.waitFor();assert.match(await row.innerText(),/28\.03\.2032/);
 await page.getByRole('link',{name:'+ Feiertag',exact:true}).click();await d.waitFor();await form.locator('.r52-date-display').fill(date);await form.locator('[name=label]').fill('CI Doppelter Feiertag');await d.getByRole('button',{name:'Speichern',exact:true}).click();
 await d.locator('.notice.error').waitFor();assert.match(await d.locator('.notice.error').innerText(),/bereits ein Feiertag/);assert.equal(await form.locator('[name=label]').inputValue(),'CI Doppelter Feiertag');
 await d.getByRole('link',{name:'Abbrechen',exact:true}).click();await page.waitForURL(/page=organization_calendar&year=2032$/);
 await row.getByRole('link',{name:'Bearbeiten'}).click();await d.waitFor();assert.equal(await form.locator('[name=label]').inputValue(),'CI Feiertag DST');await form.locator('[name=label]').fill('CI Feiertag DST geändert');await d.getByRole('button',{name:'Speichern',exact:true}).click();await row.waitFor();
 await row.getByRole('button',{name:'Löschen',exact:true}).click();assert.match(await page.locator('.record-confirm-dialog').innerText(),/CI Feiertag DST geändert.*28\.03\.2032/s);await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
});
await check('Direct personal booking, conflict rollback, calendar modal and cancellation',async()=>{
 console.log("STAGE booking: prepare working window");
 await page.setViewportSize({width:1366,height:900});
 const day=new Date(f.date+'T12:00:00Z').getUTCDay()||7;
 await page.goto(base+'?page=my_hours&edit=new');
 await page.locator('[name=weekday]').selectOption(String(day));
 // The existing weekly 11–12 open session must remain inside this first working window.
 await page.locator('[name=start]').fill('10:00');await page.locator('[name=end]').fill('17:00');
 await page.locator('form:has(input[name=action][value=hours_add]) button.save').click();
 await page.waitForURL(/page=my_hours$/);
 console.log("STAGE booking: open new appointment");
 await page.goto(base+'?page=bookings');await page.getByRole('link',{name:'+ Termin buchen',exact:true}).click();
 let d=page.locator('#booking-plan-dialog[open]');await d.waitFor();
 const fill=async()=>{
  await d.locator('[name=advisor]').selectOption(String(f.admin));
  await d.locator('[name=contact]').selectOption(String(f.contact));
  assert.equal(await d.locator('.booking-new-contact').isVisible(),false);
  await d.locator('[name=type]').selectOption(String(f.type));
  await d.locator('[name=topic]').selectOption({label:'KI im Unternehmen (30 Min.)'});
  await d.locator('[name=reminder]').selectOption('30');
  await d.locator('.r52-date-control input[type=text]').fill(f.date.split('-').reverse().join('.'));
  await d.locator('[name=time]').fill('15:00');
 };
 console.log("STAGE booking: populate inputs and wait for availability");
 await fill();await d.locator('.booking-time-grid button[value="15:00"]').waitFor();
 assert.equal(await d.locator('.booking-time-grid button[value="11:00"]').count(),0,'open session prevents simultaneous consultation');
 const originalViewport=page.viewportSize();
 console.log("STAGE booking: responsive time choices");
 for(const width of [1920,1366,1024,768,390,320]){
  await page.setViewportSize({width,height:900});
  const geometry=await d.locator('.booking-time-grid').evaluate(e=>{
   const r=e.getBoundingClientRect();
   return [...e.querySelectorAll('button')].map(b=>{const q=b.getBoundingClientRect(),range=document.createRange();range.selectNodeContents(b);const t=range.getBoundingClientRect();return {time:b.textContent.trim(),valid:q.height>=35&&q.left>=r.left-1&&q.right<=r.right+1&&t.left>=q.left-1&&t.right<=q.right+1&&t.top>=q.top-1&&t.bottom<=q.bottom+1};});
  });
  assert(geometry.length>0&&geometry.every(x=>x.valid),'Time choices contained and text readable at '+width+': '+JSON.stringify(geometry.filter(x=>!x.valid)));
 }
 await page.setViewportSize(originalViewport);
 console.log("STAGE booking: select available slot");
 const bookingRules=d.locator('.booking-rules');
 await bookingRules.locator('summary').click();
 assert(await bookingRules.locator('.booking-policy-note').isVisible());
 await bookingRules.locator('summary').click();
 assert(!(await bookingRules.locator('.booking-policy-note').isVisible()));
 assert(await bookingRules.locator('.booking-availability-detail').isVisible());
 await d.locator('.booking-time-grid button[value="15:00"]').click();
 assert.equal(await d.locator('[name=time]').inputValue(),'15:00');assert.equal(await d.locator('.booking-time-grid button[value="15:00"]').getAttribute('aria-pressed'),'true');
 console.log("STAGE booking: first persisted appointment");
 await d.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=bookings$/);
 const row=page.locator('main tbody tr').filter({hasText:'workflow-contact@example.invalid'});await row.waitFor();assert.equal(await row.count(),1);
 assert.match(await row.innerText(),/KI im Unternehmen/);
 console.log("STAGE booking: second appointment conflict");
 await page.getByRole('link',{name:'+ Termin buchen',exact:true}).click();d=page.locator('#booking-plan-dialog[open]');await d.waitFor();await fill();
 await d.getByText('Gewähltes Zeitfenster nicht verfügbar.',{exact:true}).waitFor();
 assert.equal(await d.locator('.booking-time-grid button[value="15:00"]').count(),0);
 await d.getByRole('button',{name:'Speichern',exact:true}).click();
 await d.locator('.plan-errors .notice.error').waitFor();
 assert.equal(await d.locator('[name=reminder]').inputValue(),'30');
 console.log("STAGE booking: cancel rejected duplicate");
 await d.getByRole('link',{name:'Abbrechen',exact:true}).click();await page.waitForURL(/page=bookings$/);assert.equal(await row.count(),1);
 console.log("STAGE booking: open saved record");
 await row.getByRole('link',{name:'Details',exact:true}).click();
 let details=page.locator('#booking-record-dialog[open]');await details.waitFor();assert.match(await details.innerText(),/KI im Unternehmen/);
 assert.equal(await details.locator('form:has(input[name=action][value=slot_reschedule])').count(),0);
 assert.equal(await details.locator('.dn-workflow > div').count(),3,'separate Outlook, Teams and reminders cards');
 assert.equal(await details.locator('.dn-detail-grid > div').count(),2);
 // Nested filter grids react to their actual width, not the viewport.
 console.log("STAGE booking: details responsive grids");
 for(const [width,height] of sizes){
  await page.setViewportSize({width,height});
  const workflowLayout=await details.locator('.dn-workflow').evaluate(root=>{
   const card=root.querySelector('.booking-outlook'),a=card.querySelector('a.button').getBoundingClientRect(),b=card.getBoundingClientRect();
   const caption=card.querySelector('small').getBoundingClientRect();
   return a.left>=b.left&&a.right<=b.right&&a.bottom<=b.bottom&&
     (root.clientWidth>=540 ? a.left>=caption.right && a.top<caption.bottom : a.top>=caption.bottom);
  });
  assert(workflowLayout,'calendar download aligned inside Outlook card '+width);
  const m=await details.locator('.dn-data-table').evaluate(t=>{
   const tools=t.querySelector('.dn-data-toolbar'),advanced=t.querySelector('.dn-advanced-toolbar'),f=advanced.querySelector('.dn-toolbar-fields'),r=t.getBoundingClientRect();
   const dates=[...f.querySelectorAll('.r52-date-display')].map(e=>{const b=e.getBoundingClientRect();return {width:b.width,left:b.left,right:b.right};});
   return {width:r.width,tracks:getComputedStyle(f).gridTemplateColumns.split(' ').length,dates,contained:dates.every(x=>x.left>=r.left-1&&x.right<=r.right+1),toolbarInset:tools.querySelector('.enterprise-list-search').getBoundingClientRect().left-r.left};
  });
  assert.equal(m.tracks,m.width<=440?1:m.width<=1100?2:4,'nested toolbar tracks '+JSON.stringify(m));
  assert.equal(m.dates.length,2);
  assert(m.contained&&m.dates.every(d=>d.width>=92),'editable date value in nested toolbar '+JSON.stringify(m));
  assert(Math.abs(m.toolbarInset-16)<=1,'reference toolbar inset '+JSON.stringify(m));
 }
 await page.setViewportSize({width:1920,height:1080});
 assert.equal(await details.locator('.booking-record-footer a').count(),3,'actual recipient-specific previews and close');
 assert.match(await details.locator('.dn-workflow > div').last().innerText(),/30 Minuten vor Beginn · beide Teilnehmer/);
 assert.match(await details.locator('.dn-data-table').innerText(),/@example\.invalid/,'pending job shows the actual current recipient rather than a generic role');
 assert.equal(await details.getByRole('button',{name:'Teams-Besprechung öffnen',exact:true}).isDisabled(),true,'no synthetic Teams link');
 const card=await details.locator('.booking-record-footer').boundingBox();
 for(const button of await details.locator('.booking-record-footer a').all()){const b=await button.boundingBox();assert.ok(b.x>=card.x-1&&b.x+b.width<=card.x+card.width+1,'footer action contained');}
 console.log("STAGE booking: real recipient preview");
 await details.getByRole('link',{name:'E-Mail-Vorschau · Teilnehmer',exact:true}).click();
 await page.locator('main').getByText('Nur Vorschau – nicht versendet',{exact:true}).waitFor();await page.getByRole('link',{name:'Zurück zum Termin',exact:true}).click();details=page.locator('#booking-record-dialog[open]');await details.waitFor();assert.equal(new URL(page.url()).searchParams.get('record'),'details');
 const returnedToBookingList=u=>u.searchParams.get('page')==='bookings'&&!u.searchParams.has('record')&&!u.searchParams.has('edit');
 console.log('STAGE booking: close preview-linked record and wait for committed booking list');
 await Promise.all([page.waitForURL(returnedToBookingList,{waitUntil:'load'}),details.getByRole('link',{name:'Schließen',exact:true}).last().click()]);
 await row.waitFor({state:'visible'});
 // Verify both visible close controls and Escape on the actual booked
 // record, including all three mobile footer actions when jobs exist.
 console.log("STAGE booking: mobile details close controls");
 for(const [width,height] of [[320,700],[390,844]]){
  console.log('STAGE booking: mobile details resize '+width);
  await page.setViewportSize({width,height});
  console.log('STAGE booking: mobile details resized '+width);
  for(const method of ['header','escape','footer']){
   console.log('STAGE booking: mobile details open '+width+' '+method);
   await row.getByRole('link',{name:'Details',exact:true}).click();await details.waitFor();
   const geometry=await details.locator('.booking-record-footer').evaluate(rail=>{
    const r=rail.getBoundingClientRect(),buttons=[...rail.querySelectorAll('a.button')];
    return {width:r.width,actions:buttons.map(b=>{const x=b.getBoundingClientRect(),s=getComputedStyle(b);return {name:b.textContent.trim(),x:x.left-r.left,y:x.top-r.top,w:x.width,h:x.height,radius:s.borderRadius,font:s.fontSize,clipped:b.scrollWidth>b.clientWidth+2||b.scrollHeight>b.clientHeight+2};})};
   });
   assert.equal(geometry.actions.length,3,'real participant/organizer previews and close');
   assert.ok(geometry.actions.every(b=>Math.abs(b.x)<1&&Math.abs(b.w-geometry.width)<1&&b.h>=36&&b.radius==='9px'&&b.font==='16px'&&!b.clipped),'mobile booking footer '+JSON.stringify(geometry));
   for(let i=1;i<geometry.actions.length;i++)assert.ok(geometry.actions[i].y>=geometry.actions[i-1].y+geometry.actions[i-1].h+7,'mobile footer buttons overlap');
   console.log('STAGE booking: mobile details close '+width+' '+method);
   const closing=()=>method==='header'?details.locator('header a[aria-label="Schließen"]').click():method==='escape'?page.keyboard.press('Escape'):details.locator('.booking-record-footer').getByRole('link',{name:'Schließen',exact:true}).click();
   await Promise.all([page.waitForURL(returnedToBookingList,{waitUntil:'load'}),closing()]);
   await row.waitFor({state:'visible'});
   assert.equal(await row.count(),1,'closing details must not change the booked record');
   console.log('STAGE booking: mobile details closed '+width+' '+method);
  }
 }
 await page.setViewportSize({width:1920,height:1080});
 console.log("STAGE booking: verify history protection");
 await row.getByRole('link',{name:'Löschen',exact:true}).click();
 let protectedRecord=page.locator('#booking-record-dialog[open]');await protectedRecord.waitFor();
 assert.match(await protectedRecord.innerText(),/Buchungs- und Auswertungshistorie/);
 assert.equal(await protectedRecord.locator('form:has(input[name=action][value=slot_delete])').count(),0);
 await protectedRecord.getByRole('link',{name:'Schließen',exact:true}).last().click();
 console.log("STAGE booking: switch record tables");
 await page.locator('.record-tabs').getByRole('link',{name:'Terminserien'}).click();
 assert.equal(await page.locator('.record-tabs [aria-current=page]').innerText(),'Terminserien');
 assert.equal(await page.locator('main tbody').count(),1);
 await page.locator('.record-tabs').getByRole('link',{name:'Buchungen'}).click();
 console.log("STAGE booking: existing appointment editor");
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 const editUrl=new URL(page.url()),id=editUrl.searchParams.get('edit');
 let editor=page.locator('#booking-plan-dialog[open]');await editor.waitFor();
 // A real existing appointment must also be usable in every supported
 // viewport, not only the new-booking route in the initial layout sweep.
 console.log("STAGE booking: existing appointment theme and responsive matrix");
 for(const scheme of ['light','dark']){
  await page.emulateMedia({colorScheme:scheme});
  for(const [width,height] of sizes){
   await page.setViewportSize({width,height});
   const issues=await editor.evaluate(dialog=>{
    const d=dialog.getBoundingClientRect(),t=3,problems=[];
    if(d.left<-t||d.right>innerWidth+t||d.top<-t||d.bottom>innerHeight+t)problems.push('dialog outside viewport');
    if(document.documentElement.scrollWidth>innerWidth+t)problems.push('document overflow');
    for(const el of dialog.querySelectorAll('input:not([type=hidden]),select,button,a.button')){
     if(!el.getClientRects().length||getComputedStyle(el).visibility==='hidden')continue;
     const r=el.getBoundingClientRect();
     if(r.left<d.left-t||r.right>d.right+t)problems.push('control outside dialog: '+(el.name||el.textContent));
     if(el.matches('button,a.button')&&el.scrollWidth>el.clientWidth+t)problems.push('action text clipped: '+el.textContent);
    }
    const actions=[...dialog.querySelectorAll('.form>.actions :is(button,a.button)')].map(e=>e.getBoundingClientRect());
    if(innerWidth>=1366&&actions.length>1&&Math.max(...actions.map(a=>a.y))-Math.min(...actions.map(a=>a.y))>t)problems.push('footer baseline mismatch');
    return problems;
   });
   assert.deepEqual(issues,[],scheme+' '+width+'px appointment edit');
   if(width===320||width===1920)await editor.screenshot({path:'/tmp/sm-r0856-browser/appointment-edit-'+scheme+'-'+width+'.png',animations:'disabled'});
  }
 }
 await page.emulateMedia({colorScheme:'light'});await page.setViewportSize({width:1366,height:900});
 assert.equal(await editor.locator('h2').innerText(),'Beratungstermin bearbeiten');
 assert.equal(await editor.locator('[name=action]').inputValue(),'booking_update');
 assert.equal(await editor.locator('[name=time]').inputValue(),'15:00');
 assert.equal(await editor.locator('[name=reminder]').inputValue(),'30');
 await editor.locator('.booking-time-grid button[value="15:00"]').waitFor(); // current slot excluded from conflict check
 assert.equal(await editor.locator('.booking-time-grid button[value="15:00"]').getAttribute('aria-pressed'),'true');
 console.log("STAGE booking: reject invalid edit");
 await editor.locator('[name=time]').fill('00:00');await editor.locator('[name=reminder]').selectOption('60');
 await editor.getByRole('button',{name:'Speichern',exact:true}).click();await editor.locator('.plan-errors .notice.error').waitFor();
 assert.equal(await editor.locator('[name=reminder]').inputValue(),'60','invalid edit redisplays proposed value only');
 console.log("STAGE booking: persist rescheduled appointment");
 await editor.locator('.booking-time-grid button[value="15:15"]').waitFor();await editor.locator('.booking-time-grid button[value="15:15"]').click();
 await editor.getByRole('button',{name:'Speichern',exact:true}).click();await page.waitForURL(/page=bookings$/);
 assert.match(await row.innerText(),/15:15 Uhr/);
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();await editor.waitFor();
 assert.equal(await editor.locator('[name=reminder]').inputValue(),'60');
 assert.equal(await editor.locator('[name=time]').inputValue(),'15:15');
 await editor.getByRole('link',{name:'Abbrechen',exact:true}).click();
 let record;
 console.log("STAGE booking: calendar click-through");
 await page.goto(base+'?page=calendar&month='+f.date.slice(0,7)+'&advisor_filter='+f.admin);
 assert.equal(await page.locator('.unified-month-cell').count(),42);
 await page.locator('a.calendar-event[href*="slot_edit='+id+'"]').click();record=page.locator('#booking-record-dialog[open]');await record.waitFor();
 assert.match(page.url(),/page=calendar/);assert.equal(new URL(page.url()).searchParams.get('month'),f.date.slice(0,7));
 await page.setViewportSize({width:390,height:844});
 for(const method of ['header','escape','footer']){
  if(method==='header')await record.locator('header a[aria-label="Schließen"]').click();
  else if(method==='escape')await page.keyboard.press('Escape');
  else await record.locator('.booking-record-footer').getByRole('link',{name:'Schließen',exact:true}).click();
  await page.waitForURL(u=>u.searchParams.get('page')==='calendar'&&!u.searchParams.has('slot_edit'));
  const back=new URL(page.url());
  assert.equal(back.searchParams.get('month'),f.date.slice(0,7),'calendar month retained on close');
  assert.equal(back.searchParams.get('advisor_filter'),String(f.admin),'calendar advisor filter retained on close');
  await page.locator('a.calendar-event[href*="slot_edit='+id+'"]').click();await record.waitFor();
 }
 await page.setViewportSize({width:1366,height:900});
 console.log("STAGE booking: cancel appointment");
 await record.getByRole('link',{name:'Absagen',exact:true}).click();await record.waitFor();
 await record.locator('form:has(input[name=action][value=slot_cancel]) input[name=reason]').fill('CI cancellation');
 await record.locator('form:has(input[name=action][value=slot_cancel]) button.danger').click();
 await page.locator('.record-confirm-dialog .danger').click();
 await page.locator('#booking-record-dialog[open]').getByText('Abgesagt',{exact:true}).waitFor({timeout:5000}).catch(async()=>{assert.match(await page.locator('#booking-record-dialog[open]').innerText(),/Storniert|Abgesagt|cancelled/i);});
 await page.goto(base+'?page=bookings&edit='+id+'&record=details');
 await record.locator('.dn-workflow').waitFor();
 assert.equal(await record.locator('.dn-workflow a[href*="calendar_export"],.dn-workflow a[target="_blank"]').count(),0);
 assert.doesNotMatch(await record.locator('.dn-workflow').innerText(),/Link ausstehend|Teams-Besprechung öffnen|erfolgreicher Terminanlage/);
 assert.match(await record.locator('.booking-outlook').innerText(),/abgesagt/);
 // A free record may be removed, but only after explicit confirmation.
 console.log("STAGE booking: create and delete free slot");
 await page.goto(base+'?page=bookings&edit=new');
 const freeForm=page.locator('form:has(input[name=action][value=slot_create])');
 await freeForm.locator('[name=type]').selectOption(String(f.type));await freeForm.locator('[name=advisor]').selectOption(String(f.admin));
 await freeForm.locator('.r54-datetime-control .r52-date-display').fill(f.date.split('-').reverse().join('.'));
 await freeForm.locator('.r54-datetime-control input[type=time]').fill('16:00');
 assert.equal(await freeForm.locator('[name=start]').inputValue(),f.date+'T16:00');
 await freeForm.locator('button.save').click();await page.waitForURL(/page=bookings$/);
 const freeRow=page.locator('main tbody tr').filter({hasText:'16:00 Uhr'});assert.equal(await freeRow.count(),1);
 await freeRow.getByRole('link',{name:'Löschen',exact:true}).click();let freeDialog=page.locator('#booking-record-dialog[open]');await freeDialog.waitFor();
 await freeDialog.locator('form:has(input[name=action][value=slot_delete]) .danger').click();
 await page.locator('.record-confirm-dialog .danger').click();await page.waitForURL(/page=bookings$/);assert.equal(await freeRow.count(),0);
 console.log("STAGE booking: clean up working window");
 await page.goto(base+'?page=my_hours&edit=windows-'+f.admin);const hours=page.locator('main tbody tr').filter({hasText:'10:00'}).filter({hasText:'17:00'});await hours.getByRole('button',{name:'Löschen'}).click();await page.locator('.record-confirm-dialog .danger').click();
 await page.waitForURL(new RegExp('page=my_hours&edit=windows-'+f.admin+'
});
await check('Landingpage content/design reference tabs and copy control; calendar filter alignment',async()=>{
 await page.goto(base+'?page=landing&edit='+f.published);
 const tabs=page.locator('.record-tabs');assert.equal(await tabs.locator('[aria-current=page]').innerText(),'Inhalte');
 const link=page.locator('.landing-link-bar');const a=await link.locator('.public-url').boundingBox(),b=await link.locator('.copy-public-url').boundingBox();
 assert(Math.abs(a.y+a.height-b.y-b.height)<=3,'URL and copy button baseline');
 assert.match(await link.locator('.inline-actions>.badge').innerText(),/^(Veröffentlicht|Änderungen offen)$/);
 assert(await link.locator('.public-url').evaluate(e=>e.readOnly&&e.value.startsWith(location.origin)&&e.value.includes('?public=')));
 for(const name of ['URL kopieren','Entwurf öffnen','Veröffentlichte Fassung','Öffentlich öffnen','Design bearbeiten']){
  const ctrl=link.getByRole(name==='URL kopieren'?'button':'link',{name,exact:true});
  assert(await ctrl.evaluate(e=>e.classList.contains('secondary-button')&&getComputedStyle(e).backgroundColor!==getComputedStyle(document.querySelector('.landing-content-editor button.save[name=publish]')).backgroundColor),name+' must be a secondary action');
 }
 for(const action of ['landing_unpublish','landing_delete']){
  const remove=link.locator('form:has(input[name=action][value='+action+']) button');
  assert(await remove.evaluate(e=>e.classList.contains('danger-outline')&&e.hasAttribute('data-confirm')),action+' requires the branded confirmation');
  const recordName=await page.locator('#landing-edit input[name=internal_name]').inputValue();
  assert.equal(await remove.getAttribute('data-confirm-record'),recordName,'confirmation identifies persisted landingpage');
  await remove.click();
  const confirm=page.locator('dialog.record-confirm-dialog[open]');
  assert.equal(await confirm.locator('.record-confirm-name').innerText(),recordName);
  assert.equal(await confirm.locator('h2').innerText(),action==='landing_delete'?'Landingpage löschen':'Veröffentlichung zurückziehen');
  assert(await confirm.evaluate(e=>e.classList.contains('is-destructive')&&e.querySelector('.danger').textContent.trim().length>0));
  await confirm.getByRole('button',{name:'Abbrechen',exact:true}).click();
  assert.equal(await confirm.count(),0,'cancellation dismisses the branded dialog without submitting');
  assert(await remove.evaluate(e=>e===document.activeElement),'focus restored to actual operation');
 }
 await link.locator('.copy-public-url').click();
 await page.waitForFunction(()=>/^(Kopiert|URL markiert)$/.test(document.querySelector('.landing-link-bar .copy-public-url')?.textContent||''));
 for(const width of [390,320]){
  await page.setViewportSize({width,height:844});
  const layout=await link.evaluate(root=>{
   const box=root.getBoundingClientRect(),controls=[...root.querySelectorAll('button,a.button,input.public-url')].filter(n=>n.getClientRects().length);
   return {overflow:document.documentElement.scrollWidth>innerWidth+2,clipped:controls.filter(n=>{const r=n.getBoundingClientRect();return r.left<box.left-1||r.right>box.right+1||(!n.matches('input')&&n.scrollWidth>n.clientWidth+2);}).map(n=>n.textContent)};
  });
  assert(!layout.overflow&&!layout.clipped.length,'publication controls at '+width+' '+JSON.stringify(layout));
 }
 await page.setViewportSize({width:1920,height:1080});

 await tabs.getByRole('link',{name:'Design',exact:true}).click();
 await page.locator('#theme-editor').waitFor();
 assert.equal(await tabs.locator('[aria-current=page]').innerText(),'Design');
 await tabs.getByRole('link',{name:'Inhalte',exact:true}).click();
 await page.locator('#landing-edit').waitFor();
 await page.goto(base+'?page=calendar');
 assert.equal(await page.locator('.unified-month-cell').count(),42);
 const monthly=page.locator('.unified-month-filter');const monthFields=await monthly.locator('select,input[type=month],button').evaluateAll(es=>es.map(e=>e.getBoundingClientRect().bottom));
 assert(monthFields.length===3&&Math.max(...monthFields)-Math.min(...monthFields)<=3,'month calendar filter alignment');
 const compactEvents=await page.locator('.unified-month-grid .calendar-event').evaluateAll(es=>es.map(e=>({display:getComputedStyle(e).display,text:e.textContent,weight:e.querySelector('.calendar-entry-time')?getComputedStyle(e.querySelector('.calendar-entry-time')).fontWeight:null,status:e.classList.contains('status-session'),hint:e.classList.contains('status-hint')})));
 assert(compactEvents.every(e=>e.display==='block'&&(!e.status||(Number(e.weight)>=700&&e.text.includes('·')))&&(!e.hint||e.text.endsWith('· Hinweis'))),'Compact calendar entries retain time and status '+JSON.stringify(compactEvents));

 await page.getByRole('link',{name:'Wochenansicht',exact:true}).click();
 const filter=page.locator('.calendar-week-filter');
 await filter.locator('.r52-date-control .r52-date-display').waitFor();
 await page.evaluate(()=>document.fonts.ready);
 const fields=await filter.locator('select,.r52-date-control,button:has-text("Zeigen")').evaluateAll(es=>es.map(e=>({bottom:e.getBoundingClientRect().bottom,height:e.getBoundingClientRect().height})));
 assert(fields.length===3&&fields.every(f=>Math.abs(f.height-40)<=1)&&Math.max(...fields.map(f=>f.bottom))-Math.min(...fields.map(f=>f.bottom))<=1,'calendar filter baseline '+JSON.stringify(fields));
 const dateBox=await filter.locator('.r52-date-control').boundingBox(),dateInput=await filter.locator('.r52-date-display').boundingBox();
 assert(dateInput.x>=dateBox.x&&dateInput.y>=dateBox.y&&dateInput.y+dateInput.height<=dateBox.y+dateBox.height,'date input inside control');
});
await check('Personal settings reference layout and persisted choices, separate security profile',async()=>{
 const workProfileActions=async(mode)=>{
  const prior=page.viewportSize();
  await page.goto(base+'?page=account&section=profile');
  assert.equal(await page.locator('html').getAttribute('data-theme'),mode);
  try{
   for(const width of [320,360,390]){
    await page.setViewportSize({width,height:844});
    const g=await page.locator('.dn-profile-work-actions').evaluate(rail=>{
     const root=rail.getBoundingClientRect();
     const actions=[...rail.querySelectorAll('a.button')].map(a=>{
      const r=a.getBoundingClientRect(),range=document.createRange();range.selectNodeContents(a);
      const lines=[...range.getClientRects()];
      return {text:a.textContent.trim(),x:r.x-root.x,y:r.y-root.y,w:r.width,h:r.height,clipped:a.scrollWidth>a.clientWidth+1||a.scrollHeight>a.clientHeight+1||!lines.length||lines.some(t=>t.left<r.left-1||t.right>r.right+1||t.top<r.top-1||t.bottom>r.bottom+1)};
     });
     return {w:root.width,actions};
    });
    assert.equal(g.actions.length,2);
    assert(g.actions.every(a=>a.h>=36&&!a.clipped&&a.x>=-1&&a.x+a.w<=g.w+1),mode+' '+width+' work profile actions fully contained '+JSON.stringify(g));
    if(width<=360){assert(g.actions.every(a=>Math.abs(a.x)<=1&&Math.abs(a.w-g.w)<=1),mode+' narrow work profile actions use full width');assert(g.actions[1].y>=g.actions[0].y+g.actions[0].h+7,mode+' narrow actions do not overlap');}
    else assert(Math.abs((g.actions[0].y+g.actions[0].h/2)-(g.actions[1].y+g.actions[1].h/2))<=2&&Math.abs(g.actions[0].w-g.actions[1].w)<=1&&g.actions[1].x>=g.actions[0].x+g.actions[0].w+7,mode+' 390px retains reference centered equal-width action row');
   }
  }finally{await page.setViewportSize(prior);}
  await page.goto(base+'?page=account');
 };
 await page.goto(base+'?page=account');
 assert.equal(await page.locator('h1').innerText(),'Meine Einstellungen');
 for(const [name,count] of [['mode',3],['colors',3],['density',2]]){
  const cards=page.locator('.personal-choice:has(input[name='+name+'])');assert.equal(await cards.count(),count);
  assert.equal(await cards.locator(name==='mode'?'.dn-theme-mini':'.dn-option-symbol').count(),count,'approved choice previews: '+name);
  const rects=await cards.evaluateAll(e=>e.map(n=>{const r=n.getBoundingClientRect();return [r.x,r.y,r.width,r.height]}));
  assert(rects.every(r=>Math.abs(r[1]-rects[0][1])<=2&&Math.abs(r[2]-rects[0][2])<=2&&r[3]>=85),'radio cards align: '+name);
 }
 assert.equal(await page.locator('.personal-choice input:checked').count(),3);
 for(const viewport of [390,320]){
  const prior=page.viewportSize();await page.setViewportSize({width:viewport,height:844});
  for(const [name,count] of [['mode',3],['colors',3],['density',2]]){
   const rects=await page.locator('.personal-choice:has(input[name='+name+'])').evaluateAll(es=>es.map(n=>{let r=n.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height,inside:r.x>=0&&r.right<=innerWidth};}));
   assert.equal(rects.length,count);
   assert(rects.every((r,i)=>r.inside&&r.w>0&&Math.abs(r.x-rects[0].x)<2&&(!i||r.y>=rects[i-1].y+rects[i-1].h)),'mobile appearance cards stacked: '+name);
  }
  await page.setViewportSize(prior);
 }
 assert.equal(await page.locator('input[name=old]').count(),0);
 await page.locator('input[name=mode][value=dark]').check();await page.locator('input[name=colors][value=contrast]').check();await page.locator('input[name=density][value=compact]').check();await page.locator('input[name=motion]').check();
 await page.locator('.personal-save button').click();
 assert.equal(await page.locator('html').getAttribute('data-theme'),'dark');assert.equal(await page.locator('html').getAttribute('data-personal-colors'),'contrast');assert.equal(await page.locator('html').getAttribute('data-density'),'compact');assert.equal(await page.locator('html').getAttribute('data-reduced-motion'),'1');
 await workProfileActions('dark');
 await page.locator('input[name=mode][value=light]').check();await page.locator('input[name=colors][value=organization]').check();await page.locator('input[name=density][value=comfortable]').check();await page.locator('input[name=motion]').uncheck();await page.locator('.personal-save button').click();
 await workProfileActions('light');
 await page.goto(base+'?page=account&section=profile');
 assert(await page.locator('input[name=old]').isVisible());
 const appearance=page.locator('.personal-settings-form');
 assert.equal(await appearance.count(),1);
 assert.equal(await appearance.locator('input[type=password],input[name=name],input[type=email]').count(),0);
 const identity=page.locator('form:has(input[value=personal_name]) input[name=name]');
 const savedName=await identity.inputValue();
 await identity.fill('Ungespeicherte Änderung');
 await appearance.locator('input[name=motion]').check();
 await appearance.locator('.personal-save button').click();
 await page.goto(base+'?page=account&section=profile');
 assert.equal(await identity.inputValue(),savedName);
 assert(await appearance.locator('input[name=motion]').isChecked());
 await appearance.locator('input[name=motion]').uncheck();
 await appearance.locator('.personal-save button').click();
 await page.goto(base+'?page=account&section=profile');
 assert.equal(await identity.inputValue(),savedName);
 assert.equal(await appearance.locator('input[name=motion]').isChecked(),false);
});
await check('Sprechstundentyp reminder templates: edit, persistence, preview, simulation and safe reset',async()=>{
 await page.goto(base+'?page=mail&announcement='+f.type);
 const form=page.locator('form:has(input[name=action][value=mail_announcement_save])');
 assert(await form.locator('input[readonly]').isVisible(),'selected session type displayed');
 const initialViewport=page.viewportSize();
 try{
  for(const [w,h] of [[1920,1080],[390,844],[320,760]]){
   await page.setViewportSize({width:w,height:h});
   const g=await form.evaluate(el=>{
    const rect=n=>{const r=n.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height,right:r.right,bottom:r.bottom};};
    const q=s=>rect(el.querySelector(s)), grid=q('.mail-editor-grid');
    return {grid,type:q('input[readonly]'),subject:q('input[name=subject]'),send:q('input[name=send_at]'),body:q('textarea[name=body]'),actions:q('.actions'),buttons:[...el.querySelectorAll('.actions>a,.actions>button')].map(rect)};
   });
   assert.equal(g.buttons.length,4,'all editor actions available at '+w);
   for(const a of g.buttons){
    assert(a.w>0&&a.h>=35&&a.x>=g.actions.x-1&&a.right<=g.actions.right+1,'unclipped editor action '+w+' '+JSON.stringify(a));
   }
   assert(g.body.x>=g.grid.x-1&&g.body.right<=g.grid.right+1,'message bounds '+w);
   if(w>1100){assert(Math.abs(g.type.y-g.subject.y)<=1&&Math.abs(g.type.w-g.subject.w)<=1,'aligned type/subject at '+w);assert(Math.abs(g.send.x-g.type.x)<=1&&g.send.y>g.type.bottom,'send time second row');}
   else{assert(g.subject.y>=g.type.bottom&&g.send.y>=g.subject.bottom&&g.body.y>=g.send.bottom,'mobile order '+w);}
  }
 }finally{await page.setViewportSize(initialViewport);}

 await form.locator('input[name=subject]').fill('CI individuelle Erinnerung');
 await form.locator('input[name=send_at]').fill('08:15');
 await form.locator('textarea[name=body]').fill('CI Typtext');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Speichern',exact:true}).click()]);
 await page.waitForURL(/page=mail$/);
 const row=page.locator('tbody tr').filter({hasText:'CI individuelle Erinnerung'});
 assert(await row.isVisible());
 assert(await row.getByText('08:15 Uhr am Termintag').isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),row.getByRole('link',{name:'Bearbeiten',exact:true}).click()]);
 assert.equal(await form.locator('input[name=send_at]').inputValue(),'08:15');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.locator('.sm-mail-html').getByRole('heading',{name:'CI individuelle Erinnerung',exact:true}).isVisible());
 assert.equal(await page.locator('.sm-mail-html a').count(),0,'preview links cannot navigate');
 assert.match(await page.locator('.sm-mail-html .sm-mail-text').innerText(),/CI Typtext/);
 assert(await page.getByText(/Einwilligung widerrufen:/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Zurück zur Vorlage',exact:true}).click()]);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'Testversand simulieren',exact:true}).click()]);
 assert(await page.getByText(/MIME-Aufbereitung erfolgreich/).isVisible());
 await page.goto(base+'?page=mail');
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 await page.locator('dialog[open]').getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 const d=page.locator('dialog[open]');await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),d.locator('footer button.danger').click()]);
 await page.waitForURL(/page=mail$/);
 await row.waitFor({state:'detached'});
 await page.goto(base+'?page=reminders');assert(await page.getByText('Sprechstunden · Terminerinnerung',{exact:true}).isVisible());
});
await check('Mail templates and contact history: edit, save, reset, modal, return',async()=>{
 await page.goto(base+'?page=mail&edit=confirmation');
 const form=page.locator('form:has(input[name=action][value=mail_template_save])');
 await form.locator('input[name=subject]').fill('CI {{betreff}}');
 await form.locator('textarea[name=body]').fill('Guten Tag,\n{{inhalt}}');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Speichern',exact:true}).click()]);
 await page.waitForURL(/page=mail$/);
 const row=page.locator('tbody tr').filter({hasText:'Buchungsbestätigung'}).filter({hasText:'Individuell'});
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 await page.waitForURL(/edit=confirmation/);
 assert.equal(await form.locator('input[name=subject]').inputValue(),'CI {{betreff}}');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.getByText('CI Terminbestätigung',{exact:true}).isVisible());
 assert(await page.getByText(/Microsoft Teams: https:\/\/example.invalid/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Ohne Teams-Link / Kalenderanhang',exact:true}).click()]);
 assert(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Zurück zur Vorlage',exact:true}).click()]);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'Testversand simulieren',exact:true}).click()]);
 assert(await page.getByText(/MIME-Aufbereitung erfolgreich/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Zurück zur Vorlage',exact:true}).click()]);
 await form.locator('input[name=subject]').fill('Fehler');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Speichern',exact:true}).click()]);
 await form.locator('input[name=subject]').waitFor();
 assert.equal(await form.locator('input[name=subject]').inputValue(),'Fehler');
 await page.goto(base+'?page=mail');
 await row.getByRole('button',{name:'Zurücksetzen',exact:true}).click();
 await page.locator('dialog[open]').waitFor();
 await page.locator('dialog[open]').getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await row.isVisible());
  await page.goto(base+'?page=mail&edit=cancellation');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.getByText('Terminabsage',{exact:true}).isVisible());
 assert.equal(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).count(),0);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Mit Kalenderanhang',exact:true}).click()]);
 assert(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Ohne Kalenderanhang (Graph-Absage)',exact:true}).click()]);
 assert.equal(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).count(),0);
 await page.goto(base+'?page=mail&edit=advisor_reminder');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.getByText('berater@example.invalid',{exact:true}).isVisible());
 assert(await page.getByText(/Microsoft Teams: https:\/\/example.invalid/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Ohne Teams-Link',exact:true}).click()]);
 assert.equal(await page.getByText(/Microsoft Teams: https:\/\/example.invalid/).count(),0);
 await page.goto(base+'?page=contacts&contact='+f.contact);
 assert(await page.getByText('Kontaktakte',{exact:true}).isVisible());
 assert(await page.getByText('CI Kontakt',{exact:true}).isVisible());
 await page.getByRole('link',{name:'‹ Zur Übersicht',exact:true}).click();
 await page.waitForURL(/page=contacts$/);
 const contactTable=page.locator('.dn-data-table:has(#server-table-contacts-active)');
 // Hidden GET fields must not cause the primary action to become an
 // outlined secondary button. Check both server tables in every size.
 for(const [w,h] of sizes){
  await page.setViewportSize({width:w,height:h});
  const actions=await page.locator('form[data-server-table]').evaluateAll(forms=>forms.map(f=>{
   const style=n=>{const s=getComputedStyle(n);return {bg:s.backgroundColor,fg:s.color,h:n.getBoundingClientRect().height};};
   return {filter:style(f.querySelector('.enterprise-filter-button')),reset:style(f.querySelector('.table-reset')),apply:style(f.querySelector('.table-filter-advanced>.table-apply'))};
  }));
  const createColor=await page.getByRole('link',{name:/Kontakt anlegen/}).evaluate(e=>getComputedStyle(e).backgroundColor);
  assert.equal(actions.length,2);
  for(const a of actions){assert.equal(a.filter.bg,createColor,'Server table Filter primary at '+w);assert.notEqual(a.filter.bg,a.reset.bg,'Server table Reset secondary at '+w);assert.equal(a.reset.bg,a.apply.bg,'Server table secondary consistency at '+w);assert.equal(a.filter.h,a.reset.h,'Filter/Reset height at '+w);}
 }
 await page.setViewportSize({width:1366,height:900});
 const contactFilter=contactTable.locator('input[name=q]');
 await contactFilter.fill('CI Kontakt');
 await Promise.all([page.waitForURL(url=>url.searchParams.get('scope')==='active'&&url.searchParams.get('q')==='CI Kontakt',{waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Filtern',exact:true}).click()]);
 await contactTable.locator('tbody tr').filter({hasText:'CI Kontakt'}).first().waitFor();
 assert(await contactTable.locator('tbody tr').filter({hasText:'CI Kontakt'}).first().getByRole('link',{name:'Bearbeiten',exact:true}).isVisible());
 await contactTable.getByRole('button',{name:/^Name/}).click();
 await contactTable.locator('th[aria-sort=descending]').waitFor();
 await Promise.all([page.waitForURL(url=>url.searchParams.get('reset')==='1',{waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Zurücksetzen',exact:true}).click()]);
 await contactTable.locator('input[name=q]').waitFor();
 assert.equal(await contactTable.locator('input[name=q]').inputValue(),'');
 // Remote quick filters apply to the entire selected contact scope, persist
 // across a new document and compose with search, then reset together.
 const contactRow=contactTable.locator('tbody tr:not([data-empty])').filter({hasText:'CI Kontakt'}).first();
 const sourceValue=(await contactRow.locator('td[data-label=Quelle]').innerText()).trim();
 const ownerValue=(await contactRow.locator('td[data-label=Zuständig]').innerText()).trim();
 const sourceQuick=contactTable.locator('select[name="quick[3]"]'),ownerQuick=contactTable.locator('select[name="quick[4]"]');
 await sourceQuick.selectOption(sourceValue);await ownerQuick.selectOption(ownerValue);
 await contactFilter.fill('CI Kontakt');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Filtern',exact:true}).click()]);
 assert.equal(new URL(page.url()).searchParams.get('quick[3]'),sourceValue);
 assert.equal(new URL(page.url()).searchParams.get('quick[4]'),ownerValue);
 assert.equal(await sourceQuick.inputValue(),sourceValue);assert.equal(await ownerQuick.inputValue(),ownerValue);
 assert(await contactRow.isVisible());
 assert(await contactTable.locator('tbody tr:not([data-empty])').evaluateAll((rows,values)=>rows.every(r=>r.querySelector('td[data-label=Quelle]').textContent.trim()===values[0]&&r.querySelector('td[data-label=Zuständig]').textContent.trim()===values[1]),[sourceValue,ownerValue]));
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Zurücksetzen',exact:true}).click()]);
 assert.equal(await sourceQuick.inputValue(),'');assert.equal(await ownerQuick.inputValue(),'');

});
await check('Contact company: create, edit, filter, sort, search, CSV and responsive form',async()=>{
 await page.setViewportSize({width:1366,height:900});
 await page.goto(base+'?page=contacts');
 await page.getByRole('link',{name:/Kontakt anlegen/}).click();
 const create=page.locator('form:has(input[name=action][value=contact_create])');
 await page.locator('#contact-editor-dialog[open]').waitFor();
 await create.locator('input[name=first_name]').fill('CI');await create.locator('input[name=last_name]').fill('Firmenkontakt');
 await create.locator('select[name=source]').selectOption('manual');await create.locator('select[name=owner_user_id]').selectOption(String(f.admin));await create.locator('textarea[name=notes]').fill('CI Kontaktvermerk');
 await create.locator('input[name=company]').fill('CI Firmenname A');
 await create.locator('input[name=email]').fill('company-browser@example.invalid');
 await create.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=contacts$/);
 const table=page.locator('.dn-data-table:has(#server-table-contacts-active)');
 const row=table.locator('tbody tr').filter({hasText:'company-browser@example.invalid'});
 await row.waitFor();assert.match(await row.innerText(),/CI Firmenname A/);assert.match(await row.innerText(),/Manuell/);
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 const edit=page.locator('form:has(input[name=action][value=contact_rename])');
 await page.locator('#contact-editor-dialog[open]').waitFor();
 assert.equal(await edit.locator('input[name=company]').inputValue(),'CI Firmenname A');assert.equal(await edit.locator('input[name=first_name]').inputValue(),'CI');assert.equal(await edit.locator('input[name=last_name]').inputValue(),'Firmenkontakt');assert.equal(await edit.locator('textarea[name=notes]').inputValue(),'CI Kontaktvermerk');assert.equal(await edit.locator('select[name=owner_user_id]').inputValue(),String(f.admin));
 for(const [w,h] of sizes){
  await page.setViewportSize({width:w,height:h});
  const metrics=await edit.evaluate(root=>{const r=root.getBoundingClientRect(),controls=[...root.querySelectorAll('input:not([type=hidden]),select,textarea,button,a.button')].filter(e=>e.getClientRects().length);return {overflow:document.documentElement.scrollWidth>innerWidth+2,clipped:controls.filter(e=>{const b=e.getBoundingClientRect();return b.left<r.left-1||b.right>r.right+1||b.right>innerWidth+1}).length};});
  assert(!metrics.overflow&&!metrics.clipped,w+' '+JSON.stringify(metrics));
 }
 await page.setViewportSize({width:1366,height:900});
 await edit.locator('input[name=company]').fill('CI Firmenname B');
 await edit.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=contacts$/);assert.match(await row.innerText(),/CI Firmenname B/);
 const search=page.locator('.global-search input[name=q]');await search.fill('CI Firmenname B');
 await page.locator('.global-search button[type=submit]').click();
 await page.waitForURL(url=>url.searchParams.get('q')==='CI Firmenname B');
 assert(await row.isVisible());
 await table.getByRole('button',{name:/^Firma/}).click();
 assert.equal(await table.locator('thead th').filter({hasText:'Firma'}).getAttribute('aria-sort'),'ascending');
 // Archived timestamp remains sortable after adding the reference metadata columns.
 await row.getByRole('button',{name:'Archivieren',exact:true}).click();
 await page.locator('dialog[open]').getByRole('button',{name:'Archivieren',exact:true}).click();
 const archive=page.locator('.dn-data-table:has(#server-table-contacts-archived)');
 const archivedRow=archive.locator('tbody tr').filter({hasText:'company-browser@example.invalid'});
 await archivedRow.waitFor();
 const archivedHeader=archive.locator('th').filter({hasText:'Archiviert (UTC)'});
 await archivedHeader.locator('button').click();
 assert.equal(await archivedHeader.getAttribute('aria-sort'),'ascending');
 await archivedHeader.locator('button').click();
 assert.equal(await archivedHeader.getAttribute('aria-sort'),'descending');
 await archivedRow.getByRole('button',{name:'Reaktivieren',exact:true}).click();
 await row.waitFor();
 const response=await page.request.get(base+'?export=contacts');
 assert(response.ok());assert.match(await response.text(),/"?CI Firmenkontakt"?;"?CI Firmenname B"?;company-browser@example.invalid/);
 const historyLink=row.getByRole('link',{name:'Verlauf',exact:true});
 const historyTarget=new URL(await historyLink.getAttribute('href'),page.url());
 // Firefox can finish the click before the document's first visible paint.
 // Require the specific record URL and the persisted company in the real
 // contact panel, rather than an immediate non-waiting visibility probe.
 await Promise.all([page.waitForURL(url=>url.searchParams.get('contact')===historyTarget.searchParams.get('contact'),{waitUntil:'domcontentloaded'}),historyLink.click()]);
 const identity=page.locator('.panel').filter({has:page.getByRole('heading',{name:'Kontaktakte',exact:true})});
 await identity.getByText('CI Firmenname B',{exact:true}).waitFor({state:'visible'});
 assert.equal(await identity.getByText('CI Firmenname B',{exact:true}).innerText(),'CI Firmenname B');
 // Exercise the actual contact data-rights controls; the organization-wide
 // retention engine's destructive operations are covered by isolated PHP tests.
 const contactUrl=page.url(),form=action=>page.locator('form:has(input[name=action][value='+action+'])');
 const hold=form('privacy_hold'),correct=form('privacy_correct'),exp=form('privacy_export_contact');
 const contactId=await hold.locator('input[name=id]').inputValue();
 await hold.locator('input[name=reason]').fill('CI Test der Löschsperre');
 await hold.getByRole('button',{name:'Löschsperre setzen',exact:true}).click();
 await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).waitFor();
 assert.equal(page.url(),contactUrl,'contact hold returns to its contact');
 await correct.locator('input[name=company]').fill('CI Firmenname C');
 await correct.locator('input[name=verified]').check();
 await correct.getByRole('button',{name:'Daten berichtigen',exact:true}).click();
 await page.locator('.notice.error').filter({hasText:'Löschsperre'}).waitFor();
 assert.equal(await correct.locator('input[name=company]').inputValue(),'CI Firmenname C','invalid correction retains form draft');
 await identity.getByText('CI Firmenname B',{exact:true}).waitFor({state:'visible'});assert.equal(await identity.getByText('CI Firmenname B',{exact:true}).innerText(),'CI Firmenname B','stored identity remains unchanged');
 await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).click();
 const confirmation=page.locator('.record-confirm-dialog[open]');
 await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).isVisible());
 await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).click();
 await confirmation.locator('button.danger').click();
 await hold.getByRole('button',{name:'Löschsperre setzen',exact:true}).waitFor();
 assert.equal(page.url(),contactUrl);
 await correct.locator('input[name=company]').fill('CI Firmenname C');
 await correct.locator('input[name=verified]').check();
 await correct.getByRole('button',{name:'Daten berichtigen',exact:true}).click();
 await identity.getByText('CI Firmenname C',{exact:true}).waitFor({state:'visible'});
 assert.equal(page.url(),contactUrl);
 await exp.locator('input[name=verified]').check();
 const [file]=await Promise.all([page.waitForEvent('download',{timeout:15000}),exp.getByRole('button',{name:'Datenauszug (JSON)',exact:true}).click()]);
 const data=JSON.parse(await fs.readFile(await file.path(),'utf8'));
 assert.equal(data.contact.company,'CI Firmenname C');assert.equal(data.contact.email,'company-browser@example.invalid');assert.equal(data.contact.first_name,'CI');assert.equal(data.contact.last_name,'Firmenkontakt');assert.equal(data.contact.source,'Manuell');assert.equal(data.contact.notes,'CI Kontaktvermerk');assert.equal(Number(data.contact.owner_user_id),Number(f.admin));
 // Verify server validation independently of required/checkbox constraints.
 const csrf=await exp.locator('input[name=csrf]').inputValue();
 const bad=await page.request.post(contactUrl,{form:{csrf,action:'privacy_export_contact',id:contactId,return_contact:1,verified:0}});
 assert.equal(bad.status(),422);assert.match(await bad.text(),/Identität der betroffenen Person bestätigen/);
 const good=await page.request.get(base+'?page=contacts&contact='+contactId);assert(good.ok());
 await page.goto(base+'?page=contacts&edit=new');await page.locator('#contact-editor-dialog[open]').waitFor();await create.locator('input[name=first_name]').fill('Duplicate');await create.locator('input[name=last_name]').fill('CI');await create.locator('input[name=email]').fill('company-browser@example.invalid');await create.getByRole('button',{name:'Speichern',exact:true}).click();await page.locator('#contact-editor-dialog[open] .notice.error').waitFor();assert.match(await page.locator('#contact-editor-dialog .notice.error').innerText(),/bereits im Kontaktbuch/);assert.equal(await create.locator('input[name=first_name]').inputValue(),'Duplicate');await create.getByRole('link',{name:'Abbrechen',exact:true}).click();await row.waitFor();assert.equal(await row.count(),1);
});
await check('Privacy rules: persisted manual policy, preview and no implicit erasure',async()=>{
 await page.goto(base+'?page=privacy');
 const form=page.locator('form:has(input[name=action][value=privacy_save])');
 await form.waitFor();
 const previous=await form.evaluate(e=>Object.fromEntries([...e.querySelectorAll('input[name^=days_],select[name=automatic]')].map(n=>[n.name,n.value])));
 assert.equal(Object.keys(previous).length,9);
 // Manual preview only: never enable automated removal in this shared fixture.
 await form.locator('select[name=automatic]').selectOption('0');
 await form.locator('input[name=days_contacts]').fill('30');
 await form.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert.equal(await form.locator('input[name=days_contacts]').inputValue(),previous.days_contacts);
 await form.locator('input[name=days_contacts]').fill('30');await form.locator('select[name=automatic]').selectOption('0');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Regeln speichern',exact:true}).click()]);
 assert.equal(await form.locator('input[name=days_contacts]').inputValue(),'30');
 assert.equal(await form.locator('select[name=automatic]').inputValue(),'0');
 const preview=page.locator('.panel').filter({has:page.getByRole('heading',{name:'Vorschau der nächsten Bereinigung',exact:true})});
 assert.equal(await preview.locator('tbody tr').count(),9);
 assert(await preview.getByText(/Nur Vorschau; keine Daten geändert/).isVisible());
 for(const [w,h] of [[1920,1080],[390,844],[320,760]]){
  await page.setViewportSize({width:w,height:h});
  assert(await form.evaluate(e=>{const r=e.getBoundingClientRect();return document.documentElement.scrollWidth<=innerWidth+2&&[...e.querySelectorAll('input:not([type=hidden]),select,button')].every(n=>{const b=n.getBoundingClientRect();return b.left>=r.left-1&&b.right<=r.right+1;});}),'privacy form controls remain inside the form at '+w);
  await page.screenshot({path:'/tmp/sm-r0856-browser/privacy-policy-'+w+'.png',fullPage:true,animations:'disabled'});
 }
 await page.setViewportSize({width:1366,height:900});
 for(const [name,value] of Object.entries(previous))if(name==='automatic')await form.locator('select[name=automatic]').selectOption(value);else await form.locator('input[name='+name+']').fill(value);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Regeln speichern',exact:true}).click()]);
 assert.deepEqual(await form.evaluate(e=>Object.fromEntries([...e.querySelectorAll('input[name^=days_],select[name=automatic]')].map(n=>[n.name,n.value]))),previous);
});
await check('User management: own and other accounts, identity, roles, images, profile and Graph context',async()=>{
 await page.goto(base+'?page=users');
 const self=page.locator('tbody tr').filter({hasText:'webadmin@example.invalid'});
 await self.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 assert.match(page.url(),new RegExp('page=users&edit='+f.admin));
 const own=page.locator('form:has(input[name=action][value=user_identity])');
 await own.locator('input[name=name]').fill('CI Eigenes Konto');
 await own.getByRole('button',{name:'Speichern',exact:true}).click();
 assert.equal(await own.locator('input[name=name]').inputValue(),'CI Eigenes Konto');
 assert.equal(await page.locator('form:has(input[name=action][value=user_roles])').count(),0);
 assert.equal(await page.locator('form:has(input[name=action][value=graph_save])').count(),0);
 await page.locator('#graph-assignment').getByRole('link',{name:'+ Verbindung anlegen'}).click();
 assert.equal(await page.locator('form:has(input[name=action][value=graph_save]) input[name=return_advisor]').inputValue(),String(f.admin));
 assert.equal(await page.locator('select[name=graph_connection]').count(),0);
 await page.locator('#graph-edit').getByRole('link',{name:'Abbrechen'}).click();
 assert.equal(await page.locator('#graph-edit').count(),0);
 await Promise.all([page.waitForURL(/page=account&section=profile/),page.locator('nav a[href="?page=account&section=profile"]').click()]);
 await page.locator('input[name=old]').waitFor({state:'visible'});
 assert.equal(await page.locator('form:has(input[name=action][value=personal_name]) input[name=name]').inputValue(),'CI Eigenes Konto');
 assert.equal(await page.locator('.master-profile-grid').count(),2);
 assert.equal(await page.locator('.master-profile-grid form form').count(),0,'no nested image/identity/profile forms');
 assert.equal(await page.locator('.master-profile-grid').first().locator('input[type=file]').count(),1,'one private image with identity');
 assert.equal(await page.locator('.master-profile-grid').last().locator('input[type=file]').count(),1,'one public image with public profile');
 await page.goto(base+'?page=users');await page.getByRole('link',{name:'+ Benutzer anlegen'}).click();
 const create=page.locator('form:has(input[name=action][value=user_create])');
 await create.locator('input[name=name]').fill('CI Benutzer neu');
 await create.locator('input[name=email]').fill('browser-crud@example.invalid');
 await create.locator('select[name=role]').selectOption('advisor');
 await create.locator('input[name=password]').fill('kurz');
 assert.match(await create.locator('[data-password-error]').innerText(),/14–72/);
 await create.locator('input[name=password]').fill('CI-browser-password-123!');
 await create.locator('input[name=confirm_password]').fill('CI-browser-password-123!');
 await create.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=users&edit=\d+/);
 const id=await page.locator('form:has(input[name=action][value=user_identity]) input[name=id]').inputValue();
 const identity=page.locator('form:has(input[name=action][value=user_identity])');
 await identity.locator('input[name=name]').fill('CI Benutzer geändert');
 await identity.getByRole('button',{name:'Speichern',exact:true}).click();
 const roles=page.locator('form:has(input[name=action][value=user_roles])');
 await roles.locator('input[value=viewer]').check();await roles.getByRole('button',{name:'Rollen speichern'}).click();
 assert.equal(await roles.locator('input[value=advisor]').isChecked(),true);
 assert.equal(await roles.locator('input[value=viewer]').isChecked(),true);
 const profile=page.locator('form:has(input[name=action][value=profile_user])');
 await profile.locator('input[name=name]').fill('CI Öffentlich');
 await profile.locator('input[name=function]').fill('Trainer');
 await profile.locator('input[name=company]').fill('CI Partnerunternehmen');
 await profile.locator('input[name=website]').fill('https://ci-advisor.example.invalid/');
 await profile.locator('select[name=show_contact]').selectOption('0');
 await profile.getByRole('button',{name:'Speichern',exact:true}).click();
 assert.equal(await profile.locator('input[name=name]').inputValue(),'CI Öffentlich');
 assert.equal(await profile.locator('input[name=company]').inputValue(),'CI Partnerunternehmen');
 assert.equal(await profile.locator('input[name=website]').inputValue(),'https://ci-advisor.example.invalid/');
 assert.equal(await profile.locator('select[name=show_contact]').inputValue(),'0');
 await page.locator('#graph-assignment').getByRole('link',{name:'+ Verbindung anlegen'}).click();
 const graph=page.locator('form:has(input[name=action][value=graph_save])');
 assert.equal(await graph.locator('input[name=return_advisor]').inputValue(),id);
 assert.equal(await graph.locator('input[name=return_page]').inputValue(),'users');
 assert.equal(await graph.locator('input[name="mailboxes['+id+']"]').count(),1);
 assert.equal(await graph.locator('input[name=client_secret]').inputValue(),'');
 // Reject a malformed configuration locally; never send a live Microsoft request.
 await graph.locator('input[name=connection_name]').fill('CI invalid connection');
 await graph.locator('input[name=tenant_id]').fill('invalid-tenant');
 await graph.locator('input[name=client_id]').fill('invalid-client');
 await graph.locator('input[name=client_secret]').fill('test-secret-not-to-be-displayed');
 await graph.locator('input[name="mailboxes['+id+']"]').fill('browser-crud@example.invalid');
 await graph.locator('input[name=confirm]').check();
 await graph.getByRole('button',{name:'Verbindung prüfen und speichern'}).click();
 assert.equal(await graph.locator('input[name=return_advisor]').inputValue(),id);
 assert.equal(await graph.locator('input[name=client_secret]').inputValue(),'');
 assert.equal(await page.getByText('test-secret-not-to-be-displayed',{exact:true}).count(),0);

 const pic=page.locator('form.image-upload-form:has(input[name=kind][value=internal_avatar])');
 const bytes=Buffer.from((await fs.readFile('tests/reference_logo.webp.b64','utf8')).trim(),'base64');
 const imageCard=page.locator('.dn-upload-card:has(form input[name=kind][value=internal_avatar])');
 await pic.locator('input[type=file]').setInputFiles({name:'bad.txt',mimeType:'text/plain',buffer:Buffer.from('not an image')});
 assert.equal(await pic.locator('input[type=file]').evaluate(e=>e.validity.valid),false);
 assert.match(await pic.locator('.image-upload-status').innerText(),/PNG, JPEG oder WebP/);
 const [chooser]=await Promise.all([page.waitForEvent('filechooser',{timeout:15000}),pic.getByRole('button',{name:'Datei auswählen',exact:true}).click()]);
 await chooser.setFiles({name:'portrait.webp',mimeType:'image/webp',buffer:bytes});
 await imageCard.locator('canvas.local-image-preview').waitFor({state:'visible'});
 assert.match(await pic.locator('.image-upload-status').innerText(),/portrait.webp/);
 await pic.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert.equal(await pic.locator('input[type=file]').evaluate(e=>e.files.length),0);
 assert.equal(await imageCard.locator('canvas.local-image-preview').isVisible(),false);
 // Drop a real file into the same native upload control. No server save until submit.
 await imageCard.evaluate((card,data)=>{const transfer=new DataTransfer();transfer.items.add(new File([Uint8Array.from(data)],'portrait.webp',{type:'image/webp'}));card.dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:transfer}));},Array.from(bytes));
 await imageCard.locator('canvas.local-image-preview').waitFor({state:'visible'});
 assert.equal(await pic.locator('input[type=file]').evaluate(e=>e.files.length),1);
 await pic.getByRole('button',{name:'Bild speichern'}).click();
 await pic.getByRole('button',{name:'Bild entfernen'}).waitFor();
 assert(await page.locator('.image-control:has(form input[name=kind][value=internal_avatar]) img.preview-image').evaluate(e=>e.complete&&e.naturalWidth>0));
 await page.goto(base+'?page=users');
 const avatarRow=page.locator('tbody tr').filter({hasText:'browser-crud@example.invalid'});
 const avatar=avatarRow.locator('.dn-usercell .dn-mini-avatar img');
 await avatar.waitFor({state:'visible'});
 assert.match(await avatar.getAttribute('src'),/image=internal_avatar/);
 await avatar.evaluate(img=>img.decode());
 assert(await avatar.evaluate(img=>img.naturalWidth>0));
 assert.equal(await avatarRow.locator('.dn-usercell').innerText(),'CI Benutzer geändert');
 await avatarRow.getByRole('link',{name:'Bearbeiten'}).click();
 await pic.getByRole('button',{name:'Bild entfernen'}).click();
 await page.locator('.record-confirm-dialog .danger').click();
 await pic.getByRole('button',{name:'Bild entfernen'}).waitFor({state:'detached'});
 await page.goto(base+'?page=users');
 const row=page.locator('tbody tr').filter({hasText:'browser-crud@example.invalid'});
 assert.match(await row.innerText(),/CI Benutzer geändert/);
 assert.match(await row.innerText(),/Berater/);
 // Immutable R08.61 initials(u) uses the first two words, not first and last.
 assert.equal(await row.locator('.dn-mini-avatar').getAttribute('data-initials'),'CB');
 assert.equal(await row.locator('.dn-mini-avatar img').count(),0);
 assert.equal(await row.locator('.dn-usercell').innerText(),'CI Benutzer geändert');
 const other=await browser.newPage();
 await other.goto(base);await other.locator('input[name=email]').fill('browser-crud@example.invalid');await other.locator('input[name=password]').fill('CI-browser-password-123!');await other.locator('form:has(input[name=action][value=login]) button.save').click();
 await other.locator('.app-shell').waitFor();
 assert.equal((await other.goto(base+'?page=users&edit='+f.admin)).status(),403);
 await other.goto(base+'?page=account&section=profile');
 assert.equal(await other.locator('form:has(input[name=action][value=personal_name]) input[name=name]').inputValue(),'CI Benutzer geändert');
 await other.close();
 await row.getByRole('button',{name:'Deaktivieren',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();
 await row.getByRole('button',{name:'Aktivieren',exact:true}).waitFor();
 await row.getByRole('link',{name:'Bearbeiten'}).click();
 await page.locator('form:has(input[name=action][value=profile_user])').waitFor({state:'visible'});
 assert(await page.getByText('Zur Postfachzuordnung das Benutzerkonto zuerst aktivieren.').isVisible());
 await page.goto(base+'?page=users');await row.getByRole('button',{name:'Aktivieren',exact:true}).click();
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
});
await check('Color profiles: editable presets, new, change, activate and confirmed deletion',async()=>{
 console.log('STAGE color profiles: open list at desktop width');
 await page.setViewportSize({width:1920,height:1080});
 await page.goto(base+'?page=portal_design');
 const preset=page.locator('tbody tr').filter({hasText:'netstyle Blau'});
 assert.equal(await preset.locator('.profile-list-swatches i').count(),4);
 assert.equal(await preset.locator('.profile-list-swatches i').nth(1).evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(23, 105, 210)');
 assert(await preset.getByRole('link',{name:'Bearbeiten'}).isVisible());
 await page.getByRole('link',{name:'+ Farbprofil anlegen'}).click();
 await page.waitForLoadState('load');
 const form=page.locator('.portal-profile-form');await form.waitFor();

 // The actual editor is exercised at each viewport. A separate read-only
 // browser context avoids resizing a freshly navigated document while its
 // color-picker controls are being initialized. All widths, all original
 // assertions and the subsequent real CRUD/transfer actions are retained.
 const editorState=await page.context().storageState();
 for(const width of [1920,390,320]){
   console.log('STAGE color profiles: actual editor geometry '+width);
   const measurementPage=width===1920?page:await openPage(editorState,{width,height:844});
   try{
   if(width!==1920)await measurementPage.goto(page.url(),{waitUntil:'load'});
   const geometry=await measurementPage.locator('.portal-profile-form').evaluate(e=>{
     const box=n=>{const r=n.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom};};
     const name=e.querySelector('[name=profile_name]'),save=e.querySelector('button[value=profile]'),file=e.querySelector('[data-profile-import]'),exporter=e.querySelector('[data-profile-export]');
     return {name:box(name),save:box(save),file:box(file),exporter:box(exporter),nameRow:box(name.closest('.branding-profile-name-row')),transfer:box(file.closest('.branding-profile-transfer')),statusHidden:getComputedStyle(e.querySelector('[data-profile-result]')).display==='none'};
   });
   assert(geometry.statusHidden,'empty status must not create vertical whitespace');
   for(const [field,button,row] of [['name','save','nameRow'],['file','exporter','transfer']]){
     assert(geometry[field].left>=geometry[row].left-1&&geometry[button].right<=geometry[row].right+1,'all profile controls inside their own row');
     if(width===1920){assert(Math.abs(geometry[field].bottom-geometry[button].bottom)<=1,'desktop field and action bottom alignment');assert(geometry[button].left>=geometry[field].right,'desktop field and action on same row');}
     else assert(geometry[button].top>=geometry[field].bottom-1,'mobile action follows its input without overlap');
   }
   }finally{if(measurementPage!==page)await measurementPage.close();}
 }
 console.log('STAGE color profiles: real profile JSON download');
 assert(await form.locator('a[href="?page=portal_design"]').evaluate(e=>e.classList.contains('secondary-button')),'cancel is a secondary action');
 // Real JSON download, valid import, invalid import and restoration of the
 // original form values before saving the independent profile.
 const [jsonDownload]=await Promise.all([page.waitForEvent('download',{timeout:15000}),form.locator('[data-profile-export]').click()]);
 assert.equal(jsonDownload.suggestedFilename(),'netstyle-farbprofil.json');
 const exported=JSON.parse(await fs.readFile(await jsonDownload.path(),'utf8'));
 console.log('STAGE color profiles: valid and invalid file import');
 assert.equal(exported.format,'sprechstunden-manager/portal-palette/v1');
 const color=form.locator('input[name=portal_light_primary]'),originalColor=await color.inputValue();
 const candidate=structuredClone(exported);candidate.values.portal_light_primary='#234567';
 const importInput=form.locator('[data-profile-import]');
 async function importProfile(doc){await importInput.setInputFiles({name:'profil.json',mimeType:'application/json',buffer:Buffer.from(JSON.stringify(doc))});}
 await importProfile(candidate);await form.locator('[data-profile-result]').filter({hasText:'Profil geladen'}).waitFor();
 assert.equal(await color.inputValue(),'#234567');
 await importProfile({format:'invalid'});await form.locator('[data-profile-result]').filter({hasText:'Ungültiges Profilformat'}).waitFor();
 assert.equal(await color.inputValue(),'#234567','invalid import leaves current values unchanged');
 await importProfile(exported);await form.locator('[data-profile-result]').filter({hasText:'Profil geladen'}).waitFor();assert.equal(await color.inputValue(),originalColor);
 console.log('STAGE color profiles: save, edit, activate and remove');
 await form.locator('input[name=profile_name]').fill('CI Browser Palette');
 await form.getByRole('button',{name:'Farbprofil speichern',exact:true}).click();
 const row=page.locator('tbody tr').filter({hasText:'CI Browser Palette'});
 await row.getByRole('link',{name:'Bearbeiten'}).click();
 await form.locator('input[name=portal_light_primary]+button.sm-color-trigger').click();
 await page.locator('.sm-picker .cp-palette button[aria-label="#9254d4"]').click();
 await page.locator('.sm-picker').getByRole('button',{name:'Farbe übernehmen'}).click();
 await form.getByRole('button',{name:'Farbprofil speichern',exact:true}).click();
 await row.getByRole('link',{name:'Bearbeiten'}).click();
 assert.equal(await form.locator('input[name=portal_light_primary]').inputValue(),'#9254d4');
 await page.goto(base+'?page=portal_design');await row.getByRole('button',{name:'Übernehmen'}).click();
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
 await page.goto(base+'?page=portal_design&edit=active');assert.equal(await form.locator('input[name=portal_light_primary]').inputValue(),'#9254d4');
 await page.goto(base+'?page=portal_design');await preset.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await preset.waitFor({state:'detached'});
 await page.reload();assert.equal(await preset.count(),0);
});
await check('Module deletion, cancellation, catalog and reactivation',async()=>{
 await page.goto(base+'?page=modules');const row=page.locator('tbody tr').filter({hasText:'Auswertungen'});
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();assert(await page.locator('.record-confirm-dialog').getByText(/Fach- und Konfigurationsdaten/).isVisible());await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
 assert.equal((await page.goto(base+'?page=reports')).status(),200);
 assert(await page.getByRole('button',{name:'Auswertungen hinzufügen'}).isVisible());
 await page.goto(base+'?page=modules');await page.getByRole('link',{name:'+ Modul hinzufügen'}).click();await row.getByRole('button',{name:'Hinzufügen'}).click();await row.getByText('Inaktiv',{exact:true}).first().waitFor();
 await page.goto(base+'?page=reports');await page.getByRole('button',{name:'Auswertungen aktivieren'}).click();await page.locator('.report-tabs').waitFor();assert.match(page.url(),/page=reports/);
});
await check('Advisor invalid password stays on separate form; create, edit, publish, disable, enable, delete',async()=>{
 await page.goto(base+'?page=profiles');
 assert.equal(await page.locator('.table-scroll tbody tr').count(),11);
 await page.getByRole('link',{name:'+ Berater anlegen'}).click();
 const d=page.locator('#advisor-create');
 await d.locator('[name=name]').fill('CI Browser Trainer');
 await d.locator('[name=function]').fill('Trainer');
 await d.locator('[name=email]').fill('browser-trainer@example.invalid');
 await d.locator('[name=company]').fill('CI Testunternehmen');
 await d.locator('[name=phone]').fill('+49 123 456');
 await d.locator('[name=public_email]').fill('public-trainer@example.invalid');
 await d.locator('[name=website]').fill('https://example.invalid/trainer');
 await d.locator('[name=bio]').fill('CI Kurzprofil');
 await d.locator('[name=show_contact]').selectOption('0');
 assert.equal(await d.locator('[name=active]').inputValue(),'1');
 assert.equal(await d.locator('[name=published]').inputValue(),'0');
 assert.deepEqual(await d.locator('form>.actions :is(button,a)').allTextContents(),['Abbrechen','Speichern']);
 await d.locator('[name=password]').fill('kurz');
 await d.locator('[name=confirm_password]').fill('kurz');
 assert(await d.locator('[data-password-error]').isVisible());
 assert(!(await d.locator('[name=password]').evaluate(e=>e.validity.valid)));
 await d.locator('[name=password]').fill('CI-Browser-trainer-password-123!');
 await d.locator('[name=confirm_password]').fill('CI-Browser-trainer-password-123!');
 // Force a real server validation error (the browser accepts http URLs);
 // all non-secret fields are retained and no password is reflected.
 await d.locator('[name=website]').fill('http://example.invalid/trainer');
 await d.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.locator('main .notice.error').waitFor();
 assert.equal(await d.locator('[name=company]').inputValue(),'CI Testunternehmen');
 assert.equal(await d.locator('[name=public_email]').inputValue(),'public-trainer@example.invalid');
 assert.equal(await d.locator('[name=website]').inputValue(),'http://example.invalid/trainer');
 assert.equal(await d.locator('[name=password]').inputValue(),'');
 assert.equal(await d.locator('[name=confirm_password]').inputValue(),'');
 await d.locator('[name=website]').fill('https://example.invalid/trainer');
 const imageBytes=Buffer.from((await fs.readFile('tests/reference_logo.webp.b64','utf8')).trim(),'base64');
 const internal=d.locator('[data-image-kind=internal_avatar]'),external=d.locator('[data-image-kind=public_avatar]');
 const csrf=await d.locator('input[name=csrf]').inputValue();
 const failedUpload=await page.request.post(base,{multipart:{csrf,action:'advisor_create',name:'CI Invalid Image',email:'invalid-image@example.invalid',password:'CI-Invalid-image-password-123!',confirm_password:'CI-Invalid-image-password-123!',role:'advisor',internal_avatar_file:{name:'valid.webp',mimeType:'image/webp',buffer:imageBytes},public_avatar_file:{name:'invalid.webp',mimeType:'image/webp',buffer:Buffer.from('invalid image bytes')}}});
 assert.equal(failedUpload.status(),422);
 assert(!((await failedUpload.text()).includes('CI-Invalid-image-password-123!')));
 const before=await page.request.get(base+'?page=profiles');assert(!((await before.text()).includes('invalid-image@example.invalid')));
 await internal.locator('input[type=file]').setInputFiles({name:'profile.webp',mimeType:'image/webp',buffer:imageBytes});
 await internal.locator('canvas:not([hidden])').waitFor();
 await internal.getByRole('button',{name:'Entfernen',exact:true}).click();
 assert.equal(await internal.locator('input[type=file]').evaluate(e=>e.files.length),0);
 // A source exceeding the existing server pixel cap and PHP request
 // budget is optimized locally. Keep transparency and submit both real
 // files together rather than bypassing the server upload restrictions.
 const original=await internal.locator('input[type=file]').evaluate(async input=>{
  const c=document.createElement('canvas');c.width=2600;c.height=1900;
  const ctx=c.getContext('2d'),im=ctx.createImageData(c.width,c.height);
  let state=1337;for(let i=0;i<im.data.length;i+=4){state=(Math.imul(state,1664525)+1013904223)>>>0;im.data[i]=state>>>24;im.data[i+1]=state>>>16;im.data[i+2]=state>>>8;im.data[i+3]=(i/4%c.width<250&&Math.floor(i/4/c.width)<250)?0:255;}
  ctx.putImageData(im,0,0);const blob=await new Promise(resolve=>c.toBlob(resolve,'image/png'));
  const transfer=new DataTransfer();transfer.items.add(new File([blob],'grosses-profilbild.png',{type:'image/png'}));input.files=transfer.files;input.dispatchEvent(new Event('change',{bubbles:true}));return {size:blob.size,w:c.width,h:c.height};
 });
 assert(original.w*original.h>4000000&&original.size<20*1024*1024);
 await internal.locator('canvas:not([hidden])').waitFor();
 const optimized=await internal.locator('input[type=file]').evaluate(async input=>{const file=input.files[0],bm=await createImageBitmap(file),c=document.createElement('canvas');c.width=bm.width;c.height=bm.height;const ctx=c.getContext('2d');ctx.drawImage(bm,0,0);const out={size:file.size,w:bm.width,h:bm.height,alpha:ctx.getImageData(0,0,1,1).data[3],budget:Number(input.closest('[data-image-upload-limit]').dataset.imageUploadLimit),valid:input.validity.valid};bm.close();return out;});
 assert(optimized.size<=optimized.budget&&optimized.size<original.size&&optimized.w<=768&&optimized.h<=768&&optimized.alpha===0&&optimized.valid,'large source optimized within transfer budget with transparency');
 assert.match(await internal.locator('.image-upload-status').innerText(),/für Upload optimiert/);
 await external.locator('input[type=file]').setInputFiles({name:'avatar.webp',mimeType:'image/webp',buffer:imageBytes});
 await external.locator('canvas:not([hidden])').waitFor();
 await d.locator('[name=password]').fill('CI-Browser-trainer-password-123!');
 await d.locator('[name=confirm_password]').fill('CI-Browser-trainer-password-123!');
 await d.locator('[name=configure_graph]').selectOption('1');
 await d.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.locator('#graph-assignment').waitFor();
 assert.match(page.url(),/page=profiles&advisor=\d+#graph-assignment/);
 await page.goto(base+'?page=profiles');
 const row=page.locator('tbody tr').filter({hasText:'browser-trainer@example.invalid'});
 await row.waitFor();assert.equal(await page.locator('.table-scroll tbody tr').count(),12);
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 const imageUrls=[];
 for(const kind of ['internal_avatar','public_avatar']){
  const img=page.locator('[data-image-kind='+kind+'] img.preview-image');await img.waitFor();
  const imageUrl=new URL(await img.getAttribute('src'),page.url()).href;imageUrls.push(imageUrl);
  const response=await page.request.get(imageUrl);
  assert.equal(response.status(),200);assert.match(response.headers()['content-type'],/image\/png/);
 }
 const edit=page.locator('form:has(input[name=action][value=profile])');
 for(const [name,value] of [['company','CI Testunternehmen'],['phone','+49 123 456'],['email','public-trainer@example.invalid'],['website','https://example.invalid/trainer'],['bio','CI Kurzprofil'],['show_contact','0']])assert.equal(await edit.locator('[name='+name+']').inputValue(),value,'saved advisor '+name);
 assert.deepEqual(await edit.locator('.actions :is(button,a)').allTextContents(),['Abbrechen','Speichern']);
 await edit.locator('[name=function]').fill('Coach');
 assert.equal(await edit.locator('select[name=published]').inputValue(),'0');
 await edit.locator('select[name=published]').selectOption('1');
 await edit.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.goto(base+'?page=profiles');
 assert(await row.getByText('Coach',{exact:true}).isVisible());
 assert(await row.getByText('Veröffentlicht',{exact:true}).isVisible());
 assert.deepEqual(await row.locator('td.action-cell :is(a,button)').allTextContents(),['Bearbeiten','Löschen'],'master overview has only edit and delete');
 const actionPanel=page.locator('#profile-actions');
 for(const [action,title,start,end,destructive] of [['Zurückziehen','Beraterprofil zurückziehen','Veröffentlicht','Entwurf',true],['Veröffentlichen','Beraterprofil veröffentlichen','Entwurf','Veröffentlicht',false]]){
  await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
  const trigger=actionPanel.getByRole('button',{name:action,exact:true});await trigger.click();
  const confirmation=page.locator('dialog.record-confirm-dialog[open]');
  assert.equal(await confirmation.locator('h2').innerText(),title);
  assert.equal(await confirmation.locator('.record-confirm-name').innerText(),'CI Browser Trainer');
  assert.equal(await confirmation.evaluate(e=>e.classList.contains('is-destructive')),destructive);
  await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
  assert.equal(await page.locator('form:has(input[name=action][value=profile]) select[name=published]').inputValue(),start==='Veröffentlicht'?'1':'0');
  assert(await trigger.evaluate(e=>e===document.activeElement));
  await trigger.click();await confirmation.locator('button.danger').click();await row.getByText(end,{exact:true}).waitFor();
 }
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 await actionPanel.getByRole('button',{name:'Deaktivieren',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();
 await row.getByText('Inaktiv',{exact:true}).waitFor();
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 await page.locator('form:has(input[name=action][value=profile_user])').waitFor();
 assert.equal(await page.locator('form:has(input[name=action][value=user_identity]) input[name=name]').inputValue(),'CI Browser Trainer');
 assert.equal(await page.locator('form:has(input[name=action][value=profile_user]) input[name=company]').inputValue(),'CI Testunternehmen');
 await page.locator('form:has(input[name=action][value=user_active])').getByRole('button',{name:'Aktivieren',exact:true}).click();
 await page.goto(base+'?page=profiles');
 await row.getByText('Aktiv',{exact:true}).waitFor();
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();
 await row.waitFor({state:'detached'});
 assert.equal(await page.locator('.table-scroll tbody tr').count(),11);
 for(const url of imageUrls)assert((await page.request.get(url)).status()>=400,'deleted advisor image no longer accessible');
});
await check('Every management entry is a table, dedicated editors and actual type/topic CRUD',async()=>{
 for(const [route,action] of [['types','type_create'],['topics','topic_create'],['profiles','advisor_create'],['users','user_create'],['landing','landing_save'],['contacts','contact_create'],['bookings','slot_create'],['hours','hours_add'],['absences','block_add'],['organization_calendar','block_add'],['my_hours','hours_add'],['my_absences','block_add'],['integrations','graph_save'],['theme','theme_save'],['portal_design','portal_design_save']]){
  await page.goto(base+'?page='+route);
  if(await page.locator('.app-shell nav a[href="?page='+route+'"]').count()===0)continue;
  await page.locator('.workspace .table-scroll').first().waitFor();
  assert.equal(await page.locator(route==='portal_design'?'.portal-profile-form':'main form:has(input[name=action][value='+action+'])').count(),0,route+' entry exposes editor');
 }
 for(const [route,label,action,name] of [['types','+ Sprechstundentyp anlegen','type','CI Browser Typ R0857'],['topics','+ Thema anlegen','topic','CI Browser Thema R0857']]){
  await page.goto(base+'?page='+route);
  await page.getByRole('link',{name:label,exact:true}).click();
  const form=page.locator('form:has(input[name=action][value='+action+'_create])');
  if(route==='topics')await page.locator('#topic-editor-dialog[open]').waitFor();else assert.equal(await page.locator('main .table-scroll').count(),0);
  await form.locator('[name=name]').fill(name);
  if(route==='types'){
   assert.deepEqual(await form.locator('fieldset').first().locator('input:not([type=hidden]),select,textarea').evaluateAll(es=>es.map(e=>e.name)),['name','duration','active','description']);
   assert.equal(await form.locator('[name=duration]').inputValue(),'60');
   assert.deepEqual(await form.locator(':scope > .actions > :is(button,a)').allTextContents(),['Abbrechen','Speichern']);
   await form.locator('[name=duration]').fill('45');await form.locator('[name=description]').fill('CI Standardbeschreibung');await form.locator('[name=weekday]').selectOption('1');await form.locator('[name=default_advisor]').selectOption(String(f.admin));await form.locator('[name=default_start]').fill('11:30');await form.locator('[name=default_end]').fill('12:15');
  }
  else {await form.locator('[name=default_advisor]').selectOption(String(f.admin));await form.locator('[name=reminder]').selectOption('30');}
  await form.getByRole('button',{name:'Speichern',exact:true}).click();
  const row=page.locator('tbody tr').filter({hasText:name});await row.waitFor();
  if(route==='types'){
   assert.deepEqual(await page.locator('thead th').allTextContents().then(xs=>xs.map(x=>x.replace(/[↕↑↓]/g,'').trim())),['Sprechstundentyp','Dauer (Min.)','Status','Aktionen']);
   assert.equal((await row.locator('td').nth(1).innerText()).trim(),'45');
   assert.deepEqual(await row.locator('td.action-cell :is(a,button)').allTextContents(),['Bearbeiten','Deaktivieren','Löschen']);
   await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
   const duplicate=page.locator('form:has(input[name=action][value=offer_duplicate])');
   await duplicate.locator('[name=name]').fill('CI Typkopie R0857');await duplicate.getByRole('button',{name:'Duplizieren',exact:true}).click();
   await page.goto(base+'?page=types');
   const copied=page.locator('tbody tr').filter({hasText:'CI Typkopie R0857'});
   assert.equal((await copied.locator('td').nth(1).innerText()).trim(),'45');
   await copied.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await copied.waitFor({state:'detached'});
   await page.goto(base+'?page=sessions&edit=new');const plan=page.locator('#session-plan-dialog[open]');await plan.waitFor();
   const type=plan.locator('[name=type]'),value=await type.locator('option').filter({hasText:name}).getAttribute('value');
   await type.selectOption(value);
   assert.equal(await plan.locator('[name=open_host]').inputValue(),String(f.admin));
   assert.equal(await plan.locator('[name=open_start]').inputValue(),'11:30');assert.equal(await plan.locator('[name=open_end]').inputValue(),'12:15');
   const starting=await plan.locator('[name=open_first]').inputValue();assert.equal(new Date(starting+'T00:00:00Z').getUTCDay(),1);
   await plan.locator('[name=open_start]').fill('11:45');await type.selectOption(String(f.type));await type.selectOption(value);assert.equal(await plan.locator('[name=open_start]').inputValue(),'11:45');
   await page.goto(base+'?page=types');await row.waitFor();
  }
  if(route==='topics'){
   assert.match(await row.innerText(),/Markus Wacker/);assert.match(await row.innerText(),/30 Minuten vorher/);
   assert.equal(await page.locator('main .table-scroll').count(),1,'topic overview contains only its own table');
   assert.deepEqual(await row.locator('td.action-cell :is(a,button)').allTextContents(),['Bearbeiten','Löschen']);
   await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
   const topicDialog=page.locator('#topic-editor-dialog[open]');await topicDialog.waitFor();
   await topicDialog.locator('.topic-related-settings summary').click();
   await topicDialog.getByRole('link',{name:'Zuordnungen verwalten',exact:true}).click();
   const assignment=page.locator('form:has(input[name=action][value=topic_link])');
   await assignment.locator('select[name=type]').selectOption(String(f.type));
   await assignment.getByRole('button',{name:'Zuordnen',exact:true}).click();
   const assigned=page.locator('tbody tr').filter({has:page.locator('input[name=type][value="'+f.type+'"]')});
   await assigned.waitFor();
   const assignmentURL=page.url();
   await page.goto(base+'?page=topics');await row.waitFor();
   await row.getByRole('button',{name:'Löschen',exact:true}).click();
   const blocked=page.locator('.record-confirm-dialog[open]');await blocked.waitFor();
   assert.equal(await blocked.locator('button.danger').count(),0,'linked topic cannot be destructively confirmed');
   assert.match(await blocked.locator('#record-confirm-message').innerText(),/Zuordnungen entfernen oder das Thema archivieren/);
   await blocked.locator('footer .cancel').click();assert(await row.isVisible());
   await page.goto(assignmentURL);await assigned.waitFor();await assigned.getByRole('button',{name:'Entfernen',exact:true}).click();
   await page.locator('.record-confirm-dialog .danger').click();await assigned.waitFor({state:'detached'});
   await page.getByRole('link',{name:'‹ Zurück zum Beratungsthema'}).click();await topicDialog.waitFor();
   assert(await topicDialog.locator('.topic-related-settings').evaluate(e=>e.open));
   await topicDialog.getByRole('button',{name:'Archivieren',exact:true}).click();
   await page.locator('.record-confirm-dialog .danger').click();await topicDialog.getByRole('button',{name:'Aktivieren',exact:true}).waitFor();
   await topicDialog.getByRole('button',{name:'Aktivieren',exact:true}).click();await topicDialog.getByRole('button',{name:'Archivieren',exact:true}).waitFor();
   await page.goto(base+'?page=bookings&edit=plan');const plan=page.locator('#booking-plan-dialog[open]');await plan.waitFor();
   const topic=plan.locator('[name=topic]');const value=await topic.locator('option').filter({hasText:name}).getAttribute('value');
   const other=await plan.locator('[name=advisor] option').evaluateAll((xs,admin)=>xs.find(x=>x.value!==admin)?.value,String(f.admin));
   assert(other);await plan.locator('[name=advisor]').selectOption(other);await topic.selectOption(value);
   assert.equal(await plan.locator('[name=advisor]').inputValue(),String(f.admin));assert.match(await plan.locator('[name=reminder] option[value=default]').innerText(),/30 Min/);
   await plan.locator('[name=advisor]').selectOption(other);assert.equal(await plan.locator('[name=advisor]').inputValue(),other);
   await page.goto(base+'?page=topics');await row.waitFor();
  }
  await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
  const edit=page.locator('form:has(input[name=action][value='+action+'_update])');
  await edit.locator('[name=name]').fill(name+' geändert');
  if(route==='types'){assert.equal(await edit.locator('[name=description]').inputValue(),'CI Standardbeschreibung');assert.equal(await edit.locator('[name=weekday]').inputValue(),'1');assert.equal(await edit.locator('[name=default_start]').inputValue(),'11:30');await edit.locator('[name=active]').selectOption('0');}
  if(route==='topics'){assert.equal(await edit.locator('[name=default_advisor]').inputValue(),String(f.admin));assert.equal(await edit.locator('[name=reminder]').inputValue(),'30');await edit.locator('[name=reminder]').selectOption('0');}
  await edit.getByRole('button',{name:'Speichern',exact:true}).click();
  const changed=page.locator('tbody tr').filter({hasText:name+' geändert'});
  await changed.getByRole('button',{name:'Löschen',exact:true}).click();
  assert(await page.locator('.record-confirm-dialog').isVisible());
  assert.equal(await page.locator('.record-confirm-dialog h2').innerText(),route==='types'?'Sprechstundentyp löschen':'Beratungsthema löschen');
  assert.equal(await page.locator('.record-confirm-name').innerText(),name+' geändert');
  assert(await page.locator('.record-confirm-dialog.is-destructive').isVisible());
  assert.equal(await page.locator('.record-confirm-dialog .danger').evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(180, 35, 24)','master destructive confirmation color');
  assert.equal(await page.locator('.record-confirm-dialog .record-confirm-name').evaluate(e=>getComputedStyle(e).fontWeight),'700','record name visibly distinguished');
  assert.equal(await page.locator('.record-confirm-dialog header').evaluate(e=>getComputedStyle(e).padding),'18px 21px','master header padding');
  assert.equal(await page.locator('.record-confirm-copy').evaluate(e=>getComputedStyle(e).gap),'14px','master record/message gap');
  assert.equal(await page.locator('.record-confirm-dialog footer').evaluate(e=>getComputedStyle(e).marginTop),'18px','master action separation');
  await page.locator('.record-confirm-dialog .confirm-close').click();assert(await changed.isVisible());
  assert(await changed.getByRole('button',{name:'Löschen',exact:true}).evaluate(e=>e===document.activeElement));
  await changed.getByRole('button',{name:'Löschen',exact:true}).click();
  await page.locator('.record-confirm-dialog .cancel').click();
  assert(await changed.isVisible());
  await changed.getByRole('button',{name:'Löschen',exact:true}).click();
  await page.locator('.record-confirm-dialog .danger').click();await changed.waitFor({state:'detached'});
 }
});
await check('Designer toolbar and advisor override fields aligned in two columns',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 const form=page.locator('.inline-select-action').first();
 const b=await form.locator('button').boundingBox(),a=await form.locator('select').boundingBox();
 assert(Math.abs(a.y+a.height-b.y-b.height)<=2,'template button alignment');
 await page.goto(base+'?page=profiles&advisor='+f.admin);
 const fields=page.locator('#profile-design details').first();await fields.locator('summary').first().click();
 await fields.locator('details > summary').first().click();
 // Inspect geometry of real opened field groups, not computed style serialization
 // of collapsed details (Firefox may report the authored repeat() expression).
 const grids=await fields.locator('.theme-field-grid').evaluateAll(nodes=>nodes.filter(n=>!n.closest('details:not([open])')).map(n=>{
  const labels=[...n.querySelectorAll(':scope > label')];
  const rects=labels.map(l=>l.getBoundingClientRect());
  return {legend:n.parentElement.querySelector('legend,summary')?.textContent,columns:getComputedStyle(n).gridTemplateColumns,rects:rects.map(r=>({x:r.x,y:r.y,w:r.width,h:r.height})),aligned:rects.length<2||Math.abs(rects[0].width-rects[1].width)<=2&&rects[1].left>rects[0].right&&Math.abs(rects[0].bottom-rects[1].bottom)<=2};
 }));
 assert(grids.length>=2&&grids.every(x=>x.aligned),'personal design field groups have two fluchtende columns: '+JSON.stringify(grids));
});
await check('Independent landing creation in designer',async()=>{
 await page.goto(base+'?page=theme');await page.getByRole('link',{name:'+ Landingpage anlegen',exact:true}).click();
 const form=page.locator('form:has(input[name=action][value=landing_save])');
 await form.locator('input[name=internal_name]').fill('Browser eigenständige Landingpage · intern');
 await form.locator('input[name=title]').fill('Browser eigenständige Landingpage');
 assert.deepEqual(await form.locator('fieldset.r52-section legend').allTextContents(),['Allgemein','Header & Footer','Fragebereich','Weitere Inhalte und Originalvorlage R02','Formularzuordnung und öffentliche Module']);
 assert.equal(await form.locator('input[name=title]').count(),1);assert.equal(await form.locator('input[name=join_label]').count(),1);
 assert.equal(await form.getByRole('button',{name:'Veröffentlichen',exact:true}).getAttribute('value'),'1');
 assert.equal(await form.locator('select[name=type]').inputValue(),'0');
 await form.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=theme&theme_type=\d+/);
 const pageId=new URL(page.url()).searchParams.get('theme_type');
 await page.goto(base+'?page=theme');const row=page.locator('tbody tr').filter({hasText:'Browser eigenständige Landingpage · intern'});
 assert.equal(await row.count(),1);assert.equal(await row.getByText('Browser eigenständige Landingpage',{exact:true}).count(),1);
 await page.goto(base+'?page=landing&edit='+pageId);
 assert.equal(await page.locator('input[name=internal_name]').inputValue(),'Browser eigenständige Landingpage · intern');
 assert.equal(await page.locator('input[name=title]').inputValue(),'Browser eigenständige Landingpage');
 await page.goto(base+'?page=sessions&edit=new');
 assert.equal(await page.locator('#session-plan-dialog select[name=landing_id] option[value="'+pageId+'"]').innerText(),'Browser eigenständige Landingpage · intern');
 // Independent content can be published, changed and restored without touching planning or the live version.
 const editorUrl=base+'?page=landing&edit='+pageId;
 await page.goto(editorUrl);
 const editor=page.locator('form:has(input[name=action][value=landing_save])');
 await editor.locator('textarea[name=intro]').fill('Erste veröffentlichte Fassung.');
 await editor.locator('input[name=privacy]').fill('https://example.invalid/datenschutz');
 await editor.locator('input[name=imprint]').fill('https://example.invalid/impressum');
 await Promise.all([page.waitForNavigation(),editor.getByRole('button',{name:'Veröffentlichen',exact:true}).click()]);
 await page.goto(editorUrl);
 const history=page.locator('details').filter({has:page.locator('summary',{hasText:'Veröffentlichte Versionen'})});
 await history.locator('summary').click();
 const firstVersion=await history.locator('input[name=version]').first().inputValue();
 await editor.locator('input[name=title]').fill('Zweite veröffentlichte Fassung');
 await Promise.all([page.waitForNavigation(),editor.getByRole('button',{name:'Änderungen veröffentlichen',exact:true}).click()]);
 await page.goto(editorUrl);
 await history.locator('summary').click();
 const restore=history.locator('form:has(input[name=version][value="'+firstVersion+'"])').getByRole('button',{name:'Als Entwurf übernehmen',exact:true});
 await editor.locator('input[name=title]').fill('Noch ungespeicherte Eingabe');
 await restore.click();
 const confirmation=page.locator('.record-confirm-dialog');
 assert.match(await confirmation.innerText(),/Die veröffentlichte Landingpage bleibt unverändert/);
 assert.equal(await confirmation.evaluate(e=>e.classList.contains('is-destructive')),false);
 await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert.equal(await editor.locator('input[name=title]').inputValue(),'Noch ungespeicherte Eingabe');
 await restore.click();
 await Promise.all([page.waitForNavigation(),confirmation.getByRole('button',{name:'Als Entwurf übernehmen',exact:true}).click()]);
 await page.goto(editorUrl);
 assert.equal(await editor.locator('input[name=title]').inputValue(),'Browser eigenständige Landingpage','restored first version as draft');
 await page.goto(base+'?preview_frame='+pageId+'&variant=live');
 assert.equal((await page.locator('#headline').innerText()).replace(/\s+/g,' '),'Zweite veröffentlichte Fassung','restoring a draft must not change the live landing page');

});
await check('Landingpage designer sections and original reset safety dialog',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 assert.equal(await page.locator('.sidebar a[aria-current=page][href="?page=landing"]').count(),1,'landingpages remains selected in design editor');
 const inherit=page.locator('form:has(input[name=action][value=theme_inherit]) button[data-confirm]');assert.equal(await inherit.evaluate(e=>e.classList.contains('secondary-button')&&!e.classList.contains('danger')),true);
 await inherit.click();await page.locator('.record-confirm-dialog').getByRole('button',{name:'Abbrechen'}).click();assert.equal(await page.locator('.record-confirm-dialog').count(),0,'inherit cancels without applying anything');
 const form=page.locator('#theme-editor');
 assert.deepEqual(await form.locator('.theme-element-section>h3').allTextContents(),['Seite','Header','Hauptbereich','Fragen & Nachrichten','Footer']);
 await form.locator('.theme-element-section').first().locator('summary').first().click();
 await form.locator('input[name=primary_color]').evaluate(e=>{e.value='#abcdef';e.dispatchEvent(new Event('input',{bubbles:true}));});
 const original=page.locator('[data-r02-design]');
 await original.click();
 await page.locator('.record-confirm-dialog').getByRole('button',{name:'Abbrechen'}).click();
 assert.equal(await form.locator('input[name=primary_color]').inputValue(),'#abcdef');
 await original.click();
 await page.locator('.record-confirm-dialog').getByRole('button',{name:'Original laden'}).click();
 assert.equal(await form.locator('input[name=primary_color]').inputValue(),'#014ba4');
});
await check('Profile color preset, mode, advanced, contrast and preview',async()=>{
 await page.goto(base+'?page=portal_design&edit=active');
 const cards=page.locator('[data-profile-preset]');
 assert.equal(await cards.first().locator('.branding-preset-swatches i').count(),4);
 const bg=await cards.first().evaluate(e=>getComputedStyle(e).backgroundColor);
 const surface=await page.locator('.portal-profile-form').evaluate(e=>getComputedStyle(e).getPropertyValue('--portal-surface').trim());
 assert.equal(bg,await page.evaluate(v=>{const e=document.createElement('span');e.style.backgroundColor=v;document.body.append(e);const x=getComputedStyle(e).backgroundColor;e.remove();return x;},surface));
 await cards.first().click();
 assert.equal(await cards.first().getAttribute('aria-pressed'),'true');
 await page.locator('[data-palette-mode=dark]').click();
 await page.locator('[data-palette-advanced]').click();
 await page.locator('[data-palette-contrast]').click();
 await page.locator('[data-preview-mode=dark]').click();
 assert.equal(await page.locator('[data-preview-mode=dark]').getAttribute('aria-pressed'),'true');
});
await check('Monthly calendar event opens editor',async()=>{
 await page.goto(base+'?page=sessions&month='+f.month);
 const e=page.locator('.month-event').first();await e.click();await page.locator('#session-occurrence-fields').waitFor();assert.match(page.url(),/page=sessions&edit=\d+&occurrence=\d+/);
});
await check('Reports are reachable and tabs and year filter work',async()=>{
 await page.goto(base+'?page=reports&year=all');
 const yearSelect=page.locator('.report-filter select[name=year]');
 const lowerDate=page.locator('.report-filter .r52-date-display').first();
 await yearSelect.selectOption('2026');
 await lowerDate.fill('01.01.2027');
 assert(await lowerDate.evaluate(n=>!n.validity.valid),'dates outside selected year blocked');
 await yearSelect.selectOption('all');
 assert(await lowerDate.evaluate(n=>n.validity.valid&&n.value===''),'all years clears invalid date and limits');
 const overview=page.locator('.report-kpis>.r60-kpi');
 assert.equal(await overview.count(),6);
 assert.deepEqual(await overview.locator('span').allTextContents(),['Abgelaufene Sprechstunden','Beratungsthemen','Teilnahmen','Identifizierte Teilnehmer','Wiederkehrende Teilnehmer','Fehlende Berichte']);
 assert.equal(await page.locator('.page-heading-actions a[href*="export=report_sessions"]').count(),1);
 assert(await page.locator('.report-data-basis').evaluate(e=>e.closest('.panel').nextElementSibling.matches('.report-kpis')));
 assert(await page.locator('.report-kpis').evaluate(e=>[...e.parentElement.children].findIndex(x=>x.innerText.includes('Automatische Teams-Archivierung'))>[...e.parentElement.children].indexOf(e)));
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.locator('.report-tabs').getByRole('link',{name:'Sprechstunden',exact:true}).click()]);
 assert.equal(await page.locator('.report-tabs [aria-current=page]').innerText(),'Sprechstunden');
 const sessionTable=page.locator('.dn-data-table:has(th:has-text("Berichtsstatus"))');
 await sessionTable.waitFor();
 const headers=await sessionTable.locator('thead th').allTextContents();
 const reportColumn=headers.findIndex(x=>x.startsWith('Berichtsstatus')),termColumn=headers.findIndex(x=>x.startsWith('Status'));
 assert(reportColumn>=0&&termColumn>=0&&reportColumn!==termColumn,'independent report and appointment status columns');
 const reportRows=sessionTable.locator('tbody tr:not([data-empty])');
 assert(await reportRows.count()>0,'actual report data available');
 const reportState=(await reportRows.first().locator('td').nth(reportColumn).innerText()).trim();
 assert(['Importiert','Bericht fehlt','Ausstehend','Nicht vorgesehen'].includes(reportState),'valid actual report status '+reportState);
 await sessionTable.locator('.table-column').selectOption({label:'Berichtsstatus'});
 await sessionTable.locator('.table-column-value').fill(reportState);
 await sessionTable.getByRole('button',{name:'Anwenden',exact:true}).click();
 const filtered=await sessionTable.locator('tbody tr:not([data-empty]):visible').evaluateAll((rs,i)=>rs.map(r=>r.cells[i].textContent.trim()),reportColumn);
 assert(filtered.length&&filtered.every(x=>x===reportState),'column filter applies to actual report status');
 await sessionTable.getByRole('button',{name:'Zurücksetzen',exact:true}).click();
 const sessionExport=page.locator('.page-heading-actions a[href*="export=report_sessions"]');
 assert.equal(await page.locator('a[href*="export=report_sessions"]').count(),1,'one report CSV action');
 assert.equal(await sessionExport.count(),1,'export in the approved page heading');
 const [sessionDownload]=await Promise.all([page.waitForEvent('download',{timeout:15000}),sessionExport.click()]);
 assert.equal(sessionDownload.suggestedFilename(),'auswertung-sessions.csv');
 assert.match(await fs.readFile(await sessionDownload.path(),'utf8'),/Berichtsstatus/);

 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.locator('.report-tabs').getByRole('link',{name:'Teilnehmer',exact:true}).click()]);
 assert.equal(await page.locator('.report-tabs [aria-current=page]').innerText(),'Teilnehmer');
 const form=page.locator('.report-filter');await form.locator('select[name=year]').selectOption('2027');
 assert.equal(await form.locator('input[name=from]').inputValue(),'2027-01-01');
 assert.equal(await form.locator('input[name=until]').inputValue(),'2027-12-31');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Filtern',exact:true}).click()]);
 assert.match(page.url(),/year=2027/);
 await form.locator('select[name=year]').selectOption('all');
 assert.equal(await form.locator('input[name=from]').inputValue(),'');
 assert.equal(await form.locator('input[name=until]').inputValue(),'');
 const reportDate=form.locator('.r52-date-display').first(),dateOuter=reportDate.locator('xpath=..');
 await reportDate.focus();
 const focusBorder=await dateOuter.evaluate(el=>getComputedStyle(el).borderColor);
 await reportDate.fill('31.02.2027');
 assert.equal(await reportDate.getAttribute('aria-invalid'),'true');
 assert.equal(await reportDate.evaluate(el=>el.validity.valid),false);
 assert.notEqual(await dateOuter.evaluate(el=>getComputedStyle(el).borderColor),focusBorder,'Invalid date remains visible on outer border');
 await reportDate.fill('12.01.2027');
 await reportDate.blur();
 assert.equal(await reportDate.evaluate(el=>el.validity.valid),true);
 assert.equal(await form.locator('input[name=from]').inputValue(),'2027-01-12');
 await reportDate.fill('');await reportDate.blur();
 assert.equal(await form.locator('input[name=from]').inputValue(),'');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Filtern',exact:true}).click()]);
 assert.match(page.url(),/year=all/);
 const participantExport=page.locator('.page-heading-actions a[href*="export=report_participants"]');
 assert.equal(await page.locator('a[href*="export=report_participants"]').count(),1,'one participant CSV action');
 const [download]=await Promise.all([page.waitForEvent('download',{timeout:15000}),participantExport.click()]);assert.equal(download.suggestedFilename(),'auswertung-participants.csv');
 const csv=await fs.readFile(await download.path(),'utf8');assert.match(csv,/Teilnehmer;E-Mail;Teilnahmen/);

});
await check('Independent session planning: conflict, input retention, single occurrence move and confirmed deletion',async()=>{
 await page.goto(base+'?page=sessions');
 for(const heading of ['Berater','Landingpage','Wiederholung'])await page.getByRole('columnheader',{name:new RegExp(heading)}).first().waitFor();
 await page.getByRole('link',{name:'+ Sprechstunde planen'}).click();
 const form=page.locator('form:has(input[name=action][value=session_save])');
 await page.waitForURL(/page=sessions&edit=new/);
 assert.equal(await page.locator('.page-heading-actions a[href="?page=calendar"]').count(),1,'one calendar action, unchanged behind planning dialog');
 assert.equal(await page.locator('.page-heading-actions a[href="?page=sessions&edit=new"]').count(),1,'planning action remains on the underlying list');
 {const mode=form.locator('select[name=open_meeting_mode]'),link=form.locator('input[name=open_link]');assert.equal(await mode.locator('option[value=graph]').textContent(),'Neues Teams-Meeting je Termin');await mode.selectOption('graph');assert.equal(await link.isVisible(),false);assert.equal(await link.isDisabled(),true);await form.locator('.plan-meeting-hint').waitFor();assert.match(await form.locator('.plan-meeting-hint').innerText(),/Integrationsmodul|Berater auswählen|Microsoft Graph|Separates Teams/);await mode.selectOption('manual');assert.equal(await link.isVisible(),false);assert(await link.isDisabled());await mode.selectOption('existing');assert(await link.evaluate(e=>e.required&&!e.checkValidity()));await link.fill('https://teams.microsoft.com/l/meetup-join/test');await mode.selectOption('graph');assert(await link.isDisabled());await mode.selectOption('existing');assert.equal(await link.inputValue(),'https://teams.microsoft.com/l/meetup-join/test');await link.fill('');assert.equal(await link.isVisible(),true);assert.equal(await link.isDisabled(),false);assert.match(await form.locator('.plan-meeting-hint').innerText(),/nur für diesen Termin/);}
 await page.locator('#session-plan-dialog[open]').waitFor({state:'visible',timeout:10000});
 assert(await page.locator('#session-plan-dialog').evaluate(x=>x.open));
 await form.locator('select[name=type]').selectOption(String(f.type));await form.locator('select[name=landing_id]').selectOption(String(f.published));
 await form.locator('select[name=open_host]').selectOption(String(f.admin));
 {const mode=form.locator('select[name=open_meeting_mode]'),hint=form.locator('.plan-meeting-hint');await mode.selectOption('graph');const state=await hint.evaluate(e=>({enabled:e.dataset.graphModule==='1',mapped:JSON.parse(e.dataset.graphHosts).includes(String(e.closest('form').elements.open_host.value)),text:e.textContent}));assert.match(state.text,!state.enabled?/Integrationsmodul/:state.mapped?/Freigabe und erfolgreicher Synchronisierung/:/Graph für diesen Berater einrichten/);await mode.selectOption('manual');}
 const topicPicker=form.locator('.plan-topic-picker');assert.equal(await topicPicker.locator('input[type=checkbox]').first().isVisible(),false);
 await topicPicker.locator('summary').click();await topicPicker.locator('input[type=checkbox]').first().check();await topicPicker.locator('input[type=checkbox]').nth(1).check();assert.match(await topicPicker.locator('summary').innerText(),/2 Themen ausgewählt/);await topicPicker.locator('summary').click();
 const actionColors=await form.locator('.actions').evaluate(el=>{const test=document.createElement('span');el.append(test);test.style.backgroundColor='var(--ref-primary)';const primary=getComputedStyle(test).backgroundColor;test.style.backgroundColor='var(--ref-surface)';const surface=getComputedStyle(test).backgroundColor;test.remove();return {order:[...el.children].map(c=>c.textContent.trim()),save:getComputedStyle(el.querySelector('.save')).backgroundColor,cancel:getComputedStyle(el.querySelector('.cancel')).backgroundColor,primary,surface};});assert.deepEqual(actionColors.order,['Abbrechen','Speichern']);assert.equal(actionColors.save,actionColors.primary);assert.equal(actionColors.cancel,actionColors.surface);
 assert.equal(await form.locator('select[name=open_repeat]').inputValue(),'once');
 const startDate=f.date.split('-').reverse().join('.');
 await form.locator('label:has(input[name=open_first]) .r52-date-display').fill(startDate);
 await form.locator('select[name=open_meeting_mode]').selectOption('existing');
 await form.locator('select[name=open_repeat]').selectOption('biweekly');
 assert.match(await form.locator('.plan-meeting-hint').innerText(),/Teams-Link gilt für alle Termine der Serie/);
 const endDate=new Date(f.date+'T00:00:00Z');endDate.setUTCDate(endDate.getUTCDate()+28);
 await form.locator('label:has(input[name=open_last]) .r52-date-display').fill(endDate.toISOString().slice(0,10).split('-').reverse().join('.'));
 assert.equal(await form.locator('[data-plan-date]').count(),3);
 await form.locator('[data-plan-date]').last().uncheck();
 assert.equal(await form.locator('input[name=open_exceptions]').inputValue(),endDate.toISOString().slice(0,10));
 await form.locator('select[name=open_repeat]').selectOption('once');
 assert.match(await form.locator('.plan-meeting-hint').innerText(),/nur für diesen Termin/);
 await form.locator('select[name=open_meeting_mode]').selectOption('manual');
 assert.equal(await form.locator('input[name=open_exceptions]').inputValue(),'');

 const date=f.date.split('-').reverse().join('.');
 await form.locator('label:has(input[name=open_first]) .r52-date-display').fill(date);
 await form.locator('input[name=open_start]').fill('11:00');await form.locator('input[name=open_end]').fill('12:00');
 await form.locator('.session-plan-preview[data-preflight=complete]').getByText(/Berater belegt · Sprechstunde/).waitFor();
 await form.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.getByText(/bereits für eine andere Sprechstunde eingeplant/).waitFor();
 assert.equal(await form.locator('select[name=landing_id]').inputValue(),String(f.published));
 assert.equal(await form.locator('input[name=open_first]').inputValue(),f.date);
 await form.locator('input[name=open_start]').fill('12:00');await form.locator('input[name=open_end]').fill('13:00');await page.waitForFunction(()=>{const e=document.querySelector('.session-plan-preview');return e?.dataset.preflight==='complete'&&e.hidden;});await form.locator('input[name=open_capacity]').fill('5');await form.locator('select[name=open_meeting_mode]').selectOption('manual');assert(await form.locator('input[name=open_link]').isDisabled());await form.locator('select[name=status]').selectOption('planned');await form.getByRole('button',{name:'Speichern',exact:true}).click();
 const row=page.locator('tbody tr').filter({hasText:'12:00 – 13:00 Uhr'});await row.waitFor();assert(await row.getByText('Link fehlt',{exact:true}).isVisible());await row.getByRole('link',{name:'Bearbeiten'}).click();
 await page.locator('#session-plan-dialog[open]').waitFor({state:'visible',timeout:10000});
 const edit=page.locator('form:has(input[name=action][value=session_edit_occurrence])');assert.equal(await edit.locator('input[name=open_capacity]').inputValue(),'5');
 assert.equal(await edit.evaluate(e=>e.parentElement.classList.contains('session-plan-body')),true,'direct reference editor, not a nested panel');
 const format=edit.locator('select[name=open_format]'),previousFormat=await format.inputValue();
 assert.match(await edit.locator('.plan-meeting-hint').innerText(),/Noch kein Teams-Link für diesen Termin/);
 await format.selectOption('onsite');assert(await edit.locator('input[name=open_place]').isVisible());assert(!(await edit.locator('input[name=open_link]').isVisible()));assert(await edit.locator('input[name=open_place]').evaluate(e=>e.required));
 assert.equal(await edit.locator('select[name=open_meeting_mode]').evaluate(e=>e.labels[0].firstChild.textContent),'Outlook-Termin erstellen');
 assert.equal(await edit.locator('select[name=open_meeting_mode] option[value=graph]').textContent(),'Outlook-Termin automatisch anlegen');
 await edit.locator('input[name=open_place]').fill('CI old meeting room');
 await format.selectOption('online');assert(!(await edit.locator('input[name=open_place]').isVisible()));assert(!(await edit.locator('input[name=open_place]').evaluate(e=>e.required)));
 assert(await edit.locator('input[name=open_place]').isDisabled());
 assert.equal(await edit.locator('select[name=open_meeting_mode]').evaluate(e=>e.labels[0].firstChild.textContent),'Teams-Link erstellen');
 assert.equal(await edit.locator('select[name=open_meeting_mode] option[value=graph]').textContent(),'Neues Teams-Meeting je Termin');
 assert.equal(await edit.evaluate(e=>new FormData(e).has('open_place')),false,'hidden venue is never submitted');
 await format.selectOption(previousFormat);await page.locator('#session-plan-dialog').getByRole('heading',{name:'Gruppenanmeldungen'}).waitFor();await edit.locator('input[name=start]').fill('13:00');await edit.locator('input[name=end]').fill('14:00');await edit.getByRole('button',{name:'Einzeltermin speichern'}).click();
 await page.locator('#session-occurrence-fields').getByText(/13:00 – 14:00/).waitFor();
 const occurrenceTools=page.locator('#session-occurrence-fields');
 assert(await occurrenceTools.getByRole('link',{name:'Serie bearbeiten'}).isVisible());
 const cancelOne=occurrenceTools.getByRole('button',{name:'Einzeltermin absagen'});
 assert.equal(await cancelOne.evaluate(e=>e.form.elements.action.value),'session_cancel_occurrence');
 await cancelOne.click();
 const confirmOne=page.locator('dialog[open]').filter({has:page.getByRole('heading',{name:'Einzeltermin absagen',exact:true})});
 await confirmOne.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await occurrenceTools.isVisible());
 assert.equal(await page.locator('#session-plan-dialog').getByRole('link',{name:'Zurück zur Übersicht',exact:true}).count(),0);await page.locator('#session-plan-dialog form:has(input[name=action][value=session_edit_occurrence])').getByRole('link',{name:'Abbrechen',exact:true}).click();
 const changed=page.locator('tbody tr').filter({hasText:'13:00 – 14:00 Uhr'});
 await changed.waitFor();
 await page.goto(base+'?page=dashboard');
 const dash=page.locator('.dashboard-main .panel').filter({has:page.getByRole('heading',{name:'Nächste Sprechstunden',exact:true})});
 const dr=dash.locator('tbody tr').filter({hasText:'13:00 – 14:00 Uhr'});
 await dr.waitFor();assert(await dr.getByText('Link fehlt',{exact:true}).isVisible());
 assert.deepEqual(await dr.locator('td.dn-action-col').locator('a,button').allTextContents(),['Bearbeiten','Absagen','Löschen']);
 await dr.getByRole('button',{name:'Absagen',exact:true}).click();
 const cancelDialog=page.locator('dialog.record-confirm-dialog[open]');
 assert.equal(await cancelDialog.locator('h2').innerText(),'Einzeltermin absagen');
 assert.match(await cancelDialog.locator('.record-confirm-name').innerText(),/13:00 – 14:00 Uhr/);
 await cancelDialog.locator('.cancel').click();assert(await dr.isVisible());
 await dr.getByRole('button',{name:'Absagen',exact:true}).click();await cancelDialog.locator('.danger').click();
 await page.waitForURL(/page=sessions/);await changed.getByText('Abgesagt',{exact:true}).waitFor();
 assert.equal(await changed.getByRole('button',{name:'Absagen',exact:true}).count(),0);
 await changed.getByRole('button',{name:'Löschen',exact:true}).click();
 const deleteConfirmation=page.locator('dialog.record-confirm-dialog[open]');
 assert.match(await deleteConfirmation.locator('.record-confirm-name').innerText(),/\d{2}\.\d{2}\.\d{4} · 13:00 – 14:00 Uhr · /);
 assert.equal(await deleteConfirmation.locator('h2').innerText(),'Einzeltermin löschen');
 await deleteConfirmation.locator('.cancel').click();assert(await changed.isVisible());
 await changed.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await changed.waitFor({state:'detached'});
});
await check('Landing designer exact nameplate colors, reset and contact dialog',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 const studio=page.locator('#theme-editor'),group=studio.locator('details').filter({has:page.locator('summary').getByText('Namensschild',{exact:true})});
 await group.locator('summary').click();
 const frame=page.frameLocator('#theme-preview-frame');
 await frame.locator('.landing-hero').waitFor();
 await group.locator('select[name=nameplate_style]').selectOption('custom');
 await group.locator('select[name=nameplate_position]').selectOption('right');
 await group.locator('select[name=nameplate_area]').selectOption('hero');
 const original=await group.locator('[name=nameplate_bg]').inputValue();
 const swatch=group.locator('input[name=nameplate_bg]+button.sm-color-trigger');
 const sourceColor=group.locator('input[name=nameplate_bg]');
 const picker=page.locator('dialog.sm-picker[open]');
 await sourceColor.evaluate(e=>e.disabled=true);
 await page.waitForFunction(()=>document.querySelector('input[name=nameplate_bg]+button.sm-color-trigger').disabled);
 await sourceColor.evaluate(e=>e.disabled=false);
 await swatch.click();
 await picker.locator('.cp-code').fill('#123XYZ');
 await picker.getByRole('button',{name:'Farbe übernehmen'}).click();
 assert(await picker.isVisible());assert.equal(await sourceColor.inputValue(),original);
 await picker.locator('.cp-code').fill('0123ab');
 assert.deepEqual(await picker.locator('.cp-rgb input').evaluateAll(nodes=>nodes.map(e=>e.value)),['1','35','171']);
 await picker.locator('.cp-rgb input').first().fill('256');
 await picker.getByRole('button',{name:'Farbe übernehmen'}).click();
 assert(await picker.isVisible());
 await picker.locator('.cp-rgb input').first().fill('255');
 assert.equal(await picker.locator('.cp-code').inputValue(),'#FF23AB');
 await page.keyboard.press('Escape');
 assert.equal(await sourceColor.inputValue(),original);
 assert(await swatch.evaluate(e=>document.activeElement===e));
 await swatch.click();
 await picker.locator('.cp-code').fill('#123456');
 await sourceColor.evaluate(e=>e.disabled=true);
 await picker.getByRole('button',{name:'Farbe übernehmen'}).click();
 assert.equal(await sourceColor.inputValue(),original);
 assert.equal(await picker.count(),0);
 await sourceColor.evaluate(e=>e.disabled=false);
 await group.locator('input[name=nameplate_bg]+button.sm-color-trigger').click();
 await page.locator('.sm-picker .cp-palette button[aria-label="#9254d4"]').click();
 await page.locator('.sm-picker').getByRole('button',{name:'Farbe übernehmen'}).click();
 await group.locator('input[name=nameplate_ink]+button.sm-color-trigger').click();
 await page.locator('.sm-picker .cp-palette button[aria-label="#00b9e8"]').click();
 await page.locator('.sm-picker').getByRole('button',{name:'Farbe übernehmen'}).click();
 const name=frame.locator('.hero-nameplate');
 assert.equal(await name.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(146, 84, 212)');
 assert.equal(await name.evaluate(e=>getComputedStyle(e).color),'rgb(0, 185, 232)');
 await group.locator('[data-element-reset]').click();
 assert.equal(await group.locator('[name=nameplate_bg]').inputValue(),JSON.parse(await studio.getAttribute('data-initial')).nameplate_bg);
 await page.locator('#theme-preview-width').selectOption('mobile');
 assert.equal(await page.locator('#theme-preview-frame').evaluate(e=>e.style.width),'390px');
 await page.locator('#theme-preview-mode').selectOption('dark');
 assert.equal(await frame.locator('html').getAttribute('data-theme'),'dark');
 await page.locator('#theme-preview-dialog').click();
 assert(await frame.locator('#theme-contact-preview').evaluate(e=>e.open));
 await page.locator('#theme-preview-dialog').click();
 assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
 await page.locator('#theme-preview-dialog').click();
 assert(await frame.locator('#theme-contact-preview button.save').isDisabled());
 await frame.locator('#theme-contact-preview button.step-back').click();
 assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
});
await check('Landingpage preview navigation, saved snapshots, responsive viewport and read-only contact dialog',async()=>{
 const listUrl=base+'?page=landing';
 const editorUrl=base+'?page=landing&edit='+f.published;
 async function openPreview(link){
  assert.equal(await link.getAttribute('target'),'_blank');
  assert((await link.getAttribute('rel')).split(/\s+/).includes('noopener'));
  const before=page.url();
  const [preview]=await Promise.all([page.waitForEvent('popup',{timeout:15000}),link.click()]);
  await preview.locator('#landing-preview-frame').waitFor();
  assert.equal(page.url(),before,'preview must leave its source page open');
  return preview;
 }
 await page.goto(listUrl);
 const tableLink=page.locator('a[href="?page=landing_preview&id='+f.published+'&variant=draft"]').first();
 const fromList=await openPreview(tableLink);
 await fromList.frameLocator('#landing-preview-frame').locator('h1#headline').waitFor();
 await fromList.close();
 await page.goto(editorUrl);
 const preview=await openPreview(page.locator('.record-tabs a[href*="page=landing_preview"]'));
 try {
 const frame=preview.frameLocator('#landing-preview-frame');
 await frame.locator('h1#headline').waitFor();
 assert.equal(await preview.locator('#landing-preview-frame').getAttribute('sandbox'),'allow-same-origin');
 assert.equal(await frame.locator('script').count(),0);
 await preview.locator('#landing-preview-width').selectOption('mobile');
 assert.equal(await preview.locator('#landing-preview-frame').evaluate(e=>e.style.width),'390px');
 await preview.locator('#landing-preview-mode').selectOption('dark');
 assert.equal(await frame.locator('html').getAttribute('data-theme'),'dark');
 if(await frame.locator('#theme-contact-preview').count()){
  await preview.locator('#landing-preview-dialog').click();
  assert(await frame.locator('#theme-contact-preview').evaluate(e=>e.open));
  assert.equal(await frame.locator('#theme-contact-preview input:not(:disabled)').count(),0);
  await preview.locator('#landing-preview-dialog').click();
  assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
 await preview.locator('#landing-preview-dialog').click();
 assert(await frame.locator('#theme-contact-preview button.save').isDisabled());
 await frame.locator('#theme-contact-preview button.step-back').click();
 assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
 }else assert(await preview.locator('#landing-preview-dialog').isDisabled());
 await preview.locator('#landing-preview-footer').click();
 assert(await preview.locator('#landing-preview-viewport').evaluate(e=>Math.abs(e.scrollHeight-e.clientHeight-e.scrollTop)<=2));
 await preview.locator('#landing-preview-header').click();
 assert.equal(await preview.locator('#landing-preview-viewport').evaluate(e=>e.scrollTop),0);
 await preview.getByRole('link',{name:'Zur Bearbeitung',exact:true}).click();
 await preview.locator('.record-tabs').waitFor();
 } finally {await preview.close();}
 const draft=await openPreview(page.getByRole('link',{name:'Entwurf öffnen',exact:true}));
 await draft.frameLocator('#landing-preview-frame').locator('h1#headline').waitFor();await draft.close();
 const published=await openPreview(page.getByRole('link',{name:'Veröffentlichte Fassung',exact:true}));
 await published.frameLocator('#landing-preview-frame').locator('h1#headline').waitFor();
 assert((await published.locator('h1').first().innerText()).includes('Veröffentlicht'));
 await published.close();
 const invalid=await page.request.get(base+'?page=landing_preview&id='+f.unassigned+'&variant=live');assert.equal(invalid.status(),403);
 const guest=await browser.newPage();const unauthorized=await guest.goto(base+'?preview_frame='+f.published+'&variant=draft');
 assert(!(await guest.locator('#headline').count()),'anonymous visitor cannot inspect a draft');await guest.close();
});
await check('Table search, clear, date validation, calendar picker and sort',async()=>{
 await page.goto(base+'?page=dashboard');
 const tools=page.locator('.table-tools').first(),table=page.locator('.table-scroll table').first();
 assert.equal(await tools.locator('xpath=..').evaluate(e=>e.matches('.dn-data-table.r52-table.r53-table')),true);
 assert(await tools.locator('.dn-aligned-toolbar>.dn-toolbar-fields>.enterprise-list-search>.portal-input').isVisible());
 assert(await table.evaluate(e=>e.matches('.table-wrapper>.workorder-table')));
 const count=await table.locator('tbody tr:not([data-empty])').count();assert(count>0);
 await tools.locator('.table-search').fill('zz_no_such_entry_zz');
 assert.equal(await table.locator('tbody tr:not([hidden]):not([data-empty])').count(),0);assert(await table.locator('tbody tr[data-empty]').isVisible());assert.match(await table.locator('tbody tr[data-empty]').innerText(),/Keine Einträge entsprechen/);
 await tools.locator('.table-reset').click();
 assert.equal(await table.locator('tbody tr:not([hidden]):not([data-empty])').count(),count);assert.equal(await table.locator('tbody tr[data-empty]').count(),0);
 const from=tools.locator('.r52-date-display').first();
 await from.fill('31.02.2027');assert(!(await from.evaluate(e=>e.validity.valid)));
 await from.fill('01.01.2027');assert(await from.evaluate(e=>e.validity.valid));
 assert.equal(await tools.locator('.table-date-from').inputValue(),'2027-01-01');
 await tools.locator('.r52-date-toggle').first().click();
 await page.locator('.r52-date-picker button[data-date="2027-01-02"]').click();
 assert.equal(await from.inputValue(),'02.01.2027');
 await tools.locator('.table-reset').click();
 assert.equal(await from.inputValue(),'');
 await table.locator('th').nth(1).locator('button').click();
 assert.equal(await table.locator('th').nth(1).getAttribute('aria-sort'),'ascending');
 await page.setViewportSize({width:390,height:844});await tools.locator('.table-search').fill('zz_no_mobile_match');
 assert.equal(await table.locator('tbody tr[hidden]').count(),count);
 assert.equal(await table.locator('tbody tr[hidden]').evaluateAll(rs=>rs.every(r=>getComputedStyle(r).display==='none')),true);
 assert(await table.locator('tbody tr[data-empty]').isVisible());
 await tools.locator('.table-reset').click();assert.equal(await table.locator('tbody tr:not([hidden]):not([data-empty])').count(),count);
 await page.setViewportSize({width:1920,height:1080});
});
await check('Every distinct visible destructive record action opens a branded confirmation and cancels without mutation',async()=>{
 const routes=['sessions','types','topics','landing','profiles','users','contacts','questions','bookings','calendar','hours','absences','my_hours','my_absences','organization_calendar','portal_design','modules','integrations','theme&theme_type='+f.published,'account&section=profile','mail','configuration','reports'];
 for(const width of [1920,390]){
  await page.setViewportSize({width,height:width===1920?1080:844});
  const seen=new Set();
  for(const route of routes){
   await page.goto(base+'?page='+route);
   const buttons=page.locator('.workspace button[data-confirm]:visible,.workspace a.button[data-confirm]:visible');
   for(let i=0;i<await buttons.count();i++){
    const b=buttons.nth(i);
    const meta=await b.evaluate(e=>({label:e.textContent.trim(),action:e.name==='action'?e.value:e.closest('form')?.querySelector('input[name=action]')?.value||e.getAttribute('href')||e.dataset.confirm,disabled:e.disabled||e.getAttribute('aria-disabled')==='true'}));
    if(meta.disabled||!/löschen|entfernen|deaktivieren|archivieren|zurückziehen/i.test(meta.label)||seen.has(meta.action))continue;
    seen.add(meta.action);
    const before=page.url();await b.click();
    const d=page.locator('.record-confirm-dialog[open]');await d.waitFor({timeout:3000});
    const geometry=await d.evaluate(e=>{const r=e.getBoundingClientRect(),buttons=[...e.querySelectorAll('footer button')];return {inside:r.left>=-1&&r.top>=-1&&r.right<=innerWidth+1&&r.bottom<=innerHeight+1,clipped:buttons.some(b=>b.scrollWidth>b.clientWidth+3),count:buttons.length};});
    assert(geometry.inside&&!geometry.clipped&&geometry.count>=2,meta.action+' '+JSON.stringify(geometry));
    await d.getByRole('button',{name:'Abbrechen',exact:true}).click();
    assert.equal(page.url(),before,meta.action+' cancelled without navigation');
    assert.equal(await d.count(),0,meta.action+' confirmation closed');
    assert(await b.isVisible(),meta.action+' record action retained');
   }
  }
  assert(seen.size>=8,'expected broad distinct record confirmation coverage, got '+seen.size);
  console.log('PASS '+width+'px destructive confirmations '+JSON.stringify([...seen]));
 }
 await page.setViewportSize({width:1920,height:1080});
});
await check('Date and color pickers: responsive bounds, legibility and actual selection',async()=>{
 const pickerChecks=async selector=>page.locator(selector).evaluate(d=>{
  const q=d.getBoundingClientRect(),controls=[...d.querySelectorAll('button,input,select')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');
  const rgb=v=>{const el=document.createElement('span');el.style.color=v;document.body.append(el);const c=document.createElement('canvas').getContext('2d');c.fillStyle=getComputedStyle(el).color;c.fillRect(0,0,1,1);const a=[...c.getImageData(0,0,1,1).data].slice(0,3);el.remove();return a;};
  const lum=v=>rgb(v).map(n=>n/255).map(n=>n<=.04045?n/12.92:((n+.055)/1.055)**2.4).reduce((a,n,i)=>a+n*[.2126,.7152,.0722][i],0);
  const ratio=e=>{const s=getComputedStyle(e);let bg=s.backgroundColor;const transparent=v=>v==='transparent'||/^rgba\([^)]*,\s*0\s*\)$/.test(v);for(let p=e.parentElement;transparent(bg)&&p;p=p.parentElement)bg=getComputedStyle(p).backgroundColor;const a=lum(s.color),b=lum(bg);return (Math.max(a,b)+.05)/(Math.min(a,b)+.05);};
  return {bounds:q.left>=-1&&q.right<=innerWidth+1&&q.top>=-1&&q.bottom<=innerHeight+1,
   clipped:controls.filter(e=>e.matches('button')&&e.textContent.trim()&&e.scrollWidth>e.clientWidth+3).map(e=>e.textContent.trim()),
   contrast:[...d.querySelectorAll('footer button')].map(e=>({label:e.textContent.trim(),foreground:getComputedStyle(e).color,background:getComputedStyle(e).backgroundColor,ratio:ratio(e)}))};
 });
 for(const width of [1920,390,320]){
  for(const scheme of ['light','dark']){
   await page.setViewportSize({width,height:width===1920?1080:844});await page.emulateMedia({colorScheme:scheme});
   await page.goto(base+'?page=dashboard');await page.locator('html').evaluate((e,scheme)=>e.setAttribute('data-theme',scheme),scheme);
   const filter=page.locator('.table-tools').first(),from=filter.locator('.r52-date-display').first();
   await from.fill('01.01.2027');await from.press('Tab');
   await filter.locator('.r52-date-toggle').first().click();
   const date=page.locator('dialog.r52-date-picker[open]');await date.waitFor();
   let measure=await pickerChecks('dialog.r52-date-picker[open]');assert(measure.bounds&&!measure.clipped.length&&measure.contrast.every(x=>x.ratio>=4.5),'date picker '+width+' '+scheme+' '+JSON.stringify(measure));
   assert(await date.locator('button[data-date="2027-01-02"]').isVisible());
   await date.locator('button[data-date="2027-01-02"]').click();assert.equal(await from.inputValue(),'02.01.2027');
   await page.goto(base+'?page=theme&theme_type='+f.published);await page.locator('html').evaluate((e,scheme)=>e.setAttribute('data-theme',scheme),scheme);
   const group=page.locator('#theme-editor details:has(input[name=nameplate_bg])');await group.locator('summary').click();
   await group.locator('[name=nameplate_style]').selectOption('custom');
   await group.locator('input[name=nameplate_bg]+button.sm-color-trigger').click();
   const color=page.locator('dialog.sm-picker[open]');await color.waitFor();
   measure=await pickerChecks('dialog.sm-picker[open]');assert(measure.bounds&&!measure.clipped.length&&measure.contrast.every(x=>x.ratio>=4.5),'color picker '+width+' '+scheme+' '+JSON.stringify(measure));
   await color.locator('.cp-palette button[aria-label="#9254d4"]').click();await color.getByRole('button',{name:'Farbe übernehmen'}).click();
   assert.equal(await group.locator('input[name=nameplate_bg]').inputValue(),'#9254d4');
  }
 }
 await page.setViewportSize({width:1920,height:1080});await page.emulateMedia({colorScheme:'light'});
});
await check('Extended original R02 layout, patterns, gradients and components',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 await page.frameLocator('#theme-preview-frame').locator('.landing-hero').waitFor();
 await page.waitForFunction(()=>document.querySelector('#theme-preview-frame')?.contentDocument?.querySelector('.portrait-image')?.naturalWidth>0);
 const evaluate=expr=>page.evaluate(expr),sleep=ms=>page.waitForTimeout(ms);
 const shot=name=>page.screenshot({path:'/tmp/sm-r0856-browser/'+name+'.png',fullPage:true});
 let detailedChecks=0; const detailCheck=(ok,label)=>{assert(ok,label);console.log('PASS R02 '+(++detailedChecks)+' '+label)};
 // The actual original portrait is available in this reference fixture. Exercise every source motif and surface on BOTH regions.
 const field=(values)=>evaluate("(()=>{const e=document.getElementById('theme-editor');for(const [k,v] of Object.entries("+JSON.stringify(values)+"))e.elements.namedItem(k).value=v;e.dispatchEvent(new Event('input',{bubbles:true}));})()");
 const styles=()=>evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,h=d.querySelector('.landing-hero'),p=d.querySelector('.portrait-panel'),w=d.defaultView,a=w.getComputedStyle(h,'::before'),b=w.getComputedStyle(p,'::before');return {hero:a.backgroundImage,portrait:b.backgroundImage,hs:a.backgroundSize,ps:b.backgroundSize,ho:a.opacity,po:b.opacity,shadow:a.boxShadow,pshadow:b.boxShadow,hbg:w.getComputedStyle(h).backgroundImage,pbg:w.getComputedStyle(p).backgroundImage};})()");
 await field({hero_pattern:'hotspot_circles',portrait_pattern:'hotspot_halo',hero_pattern_scale:'100',portrait_pattern_scale:'100'});
 let st=await styles();detailCheck(st.hero.includes('repeating-radial-gradient')&&st.hero.includes('72% 40%')&&st.hero.includes('57px')&&st.hero.includes('88px')&&st.ho==='0.88','Hotspot original outer concentric rings geometry and opacity');
 detailCheck(st.portrait.includes('radial-gradient')&&st.pshadow.includes('18px')&&st.pshadow.includes('42px')&&st.po==='1','Hotspot original stage glow');
 await field({hero_pattern_scale:'200',portrait_pattern_scale:'50'});st=await styles();detailCheck(st.hero.includes('114px')&&st.hero.includes('176px')&&st.pshadow.includes('9px')&&st.pshadow.includes('21px'),'independent live motif scale');
 detailCheck(await evaluate("document.querySelector('output[for=hero_pattern_scale]').value==='200 %'&&document.querySelector('output[for=portrait_pattern_scale]').value==='50 %'"),'slider outputs match live scales');
 await field({hero_pattern_scale:'100',portrait_pattern_scale:'100',hero_background:'hotspot_outer',portrait_background:'hotspot_stage'});
 for(const [pat,fragment,size] of [['hotspot_lines','repeating-linear-gradient','auto'],['hotspot_diagonal','135deg','auto'],['hotspot_triangles','315deg','70px 70px'],['hotspot_grid','linear-gradient','37px 37px'],['hotspot_dots','radial-gradient','28px 28px']]){
   await field({hero_pattern:pat,portrait_pattern:pat});st=await styles();detailCheck(st.hero.includes(fragment)&&st.portrait.includes(fragment)&&st.hs.split(', ').every(x=>x===size||x===size+' auto')&&st.ps.split(', ').every(x=>x===size||x===size+' auto'),'actual Hotspot both surfaces '+pat);
 }
 for(const surface of ['hotspot_outer','hotspot_stage','hotspot_contact','hotspot_details']){
   await field({hero_background:surface,portrait_background:surface});st=await styles();detailCheck(st.hbg!=='none'&&st.hbg===st.pbg,'original source background both surfaces '+surface);
 }
 await field({hero_hotspot_palette:'custom',portrait_hotspot_palette:'custom',hero_pattern:'hotspot_grid',portrait_pattern:'hotspot_grid',hero_pattern_color:'#ff0000',portrait_pattern_color:'#00ff00',hero_pattern_scale:'200',portrait_pattern_scale:'50'});st=await styles();detailCheck(st.hs.split(', ').every(x=>x==='74px 74px')&&st.ps.split(', ').every(x=>x==='18.5px 18.5px')&&st.hero!==st.portrait,'custom motif color and scaled original grid on both surfaces');
 await field({hero_background:'gradient',portrait_background:'gradient',hero_color:'#123456',hero_end_color:'#081c30',portrait_color:'#123456',portrait_end_color:'#081c30'});
 const seen=new Set();for(const dir of ['right','left','bottom','top','radial']){await field({hero_gradient_direction:dir,portrait_gradient_direction:dir});st=await styles();detailCheck(st.hbg===st.pbg&&!seen.has(st.hbg),'computed independent gradient direction '+dir);seen.add(st.hbg);}
 await field({hero_background:'hotspot_outer',portrait_background:'hotspot_stage',hero_pattern:'hotspot_circles',portrait_pattern:'hotspot_halo',hero_pattern_scale:'100',portrait_pattern_scale:'100',hero_hotspot_palette:'original',portrait_hotspot_palette:'original'});
 await shot('Hotspot-Original-Muster-ThemeDesigner');

 // Modular arrangement on the real published-layout preview, including responsive variants.
 const measure=()=>evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,w=d.defaultView,h=d.querySelector('.hero-content'),p=d.querySelector('.portrait-panel'),a=d.querySelector('.portrait-image'),n=d.querySelector('.portrait-caption'),r=x=>{const b=x.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,bottom:b.bottom,width:b.width,height:b.height};};return {h:r(h),p:r(p),a:r(a),n:r(n),hero:r(d.querySelector('.landing-hero')),hd:w.getComputedStyle(h.querySelector('h1')).textAlign,nd:w.getComputedStyle(n).textAlign,ad:w.getComputedStyle(a).display,nv:w.getComputedStyle(n).display,ps:w.getComputedStyle(p).display,ask:r(d.querySelector('.ask-form')),askTitle:r(d.querySelector('.ask-inner>div:first-child')),width:w.innerWidth,scroll:d.documentElement.scrollWidth};})()");
 await field({avatar_position:'left',avatar_vertical:'center',nameplate_position:'center',nameplate_vertical:'top',hero_heading_align:'center',question_layout:'form-left'});
 let lm=await measure();detailCheck(lm.p.left<lm.h.left&&lm.p.right<=lm.h.left+30,'left portrait and right content');detailCheck(lm.hd==='center'&&lm.nd==='center','individual content and nameplate alignment');detailCheck(lm.ask.left<lm.askTitle.left,'left question form');
 await field({avatar_position:'center',nameplate_vertical:'bottom',question_layout:'form-top'});lm=await measure();detailCheck(lm.p.top>=lm.h.bottom-2&&Math.abs((lm.a.left+lm.a.right)/2-(lm.p.left+lm.p.right)/2)<3,'center portrait below main content');detailCheck(lm.ask.top<=lm.askTitle.top,'question form above heading');
 await field({avatar_position:'off',nameplate_position:'right'});lm=await measure();detailCheck(lm.ad==='none'&&lm.nv!=='none'&&lm.nd==='right','avatar off retains independent nameplate');
 await field({nameplate_position:'off'});lm=await measure();detailCheck(lm.ps==='none','both portrait and nameplate off');
 await field({avatar_position:'right',nameplate_position:'left',avatar_mobile:'top',avatar_vertical:'top',question_layout:'form-bottom'});
 await evaluate("document.getElementById('theme-preview-width').value='mobile';document.getElementById('theme-preview-width').dispatchEvent(new Event('change'))");await sleep(250);
 lm=await measure();detailCheck(lm.p.top<lm.h.top&&lm.scroll<=lm.width+2,'mobile portrait top without overflow');detailCheck(lm.ask.top>lm.askTitle.top,'mobile form below title');
 await shot('R08.42-Modular-Mobile');
 await field({avatar_position:'left',avatar_mobile:'bottom',nameplate_position:'center',question_layout:'form-left'});lm=await measure();detailCheck(lm.p.top>=lm.h.bottom-2&&lm.scroll<=lm.width+2,'mobile portrait bottom without overflow');
 await evaluate("document.getElementById('theme-preview-width').value='desktop';document.getElementById('theme-preview-width').dispatchEvent(new Event('change'))");await sleep(250);
 await shot('R08.42-Modular-Desktop');

 // R08.43: actual iframe styles and source-based portal geometry.
 const fonts=await evaluate("(()=>[document.documentElement,document.querySelector('main h1'),document.querySelector('.nav-item')].map(e=>getComputedStyle(e).fontSize))()");
 detailCheck(fonts.join('/')==='13px/24px/12.5px','actual Technikportal master font sizes '+fonts.join('/'));
 await field({question_section_style:'custom',question_bg:'#123456',question_ink:'#ffffff',question_field_style:'custom',question_field_bg:'#fefefe',question_field_radius:'19',question_field_height:'180',question_button_style:'custom',question_button_bg:'#112233',question_button_radius:'21',avatar_offset_x:'27',avatar_offset_y:'-15',nameplate_offset_x:'-10',nameplate_offset_y:'16',avatar_scale:'120'});
 await sleep(250); // CSS background-color transition must settle before measurement.
 const detail=await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,w=d.defaultView,g=q=>w.getComputedStyle(d.querySelector(q));return {bg:g('.ask').backgroundColor,field:g('.ask-form textarea').backgroundColor,r:g('.ask-form textarea').borderRadius,h:g('.ask-form textarea').minHeight,btn:g('.form-submit').backgroundColor,br:g('.form-submit').borderRadius,a:g('.portrait-image').translate,s:g('.portrait-image').scale,n:g('.portrait-caption').translate};})()");
 detailCheck(detail.bg==='rgb(18, 52, 86)'&&detail.field==='rgb(254, 254, 254)'&&detail.r==='19px'&&detail.h==='180px','actual question styling');
 detailCheck(detail.btn==='rgb(17, 34, 51)'&&detail.br==='21px','actual question send button style '+JSON.stringify(detail));
 detailCheck(detail.a.includes('27px')&&detail.s==='1.2'&&detail.n.includes('16px'),'actual signed positioning and avatar scale');
 await field({dialog_style:'custom',dialog_bg:'#123456',dialog_ink:'#ffffff',dialog_button_bg:'#114411',dialog_radius:'22',dialog_width:'600'});
 await evaluate("document.getElementById('theme-preview-dialog').click()");
 await sleep(250);
 detailCheck(await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,x=d.getElementById('theme-contact-preview'),w=d.defaultView;return x.open&&w.getComputedStyle(x).backgroundColor==='rgb(18, 52, 86)'&&w.getComputedStyle(x.querySelector('.save')).backgroundColor==='rgb(17, 68, 17)';})()"),'actual themed contact dialog in live preview');
 await evaluate("document.getElementById('theme-preview-dialog').click()");
 // R08.46: section-wide anchors and custom nameplate color must affect the real iframe.
 await field({nameplate_area:'hero',nameplate_position:'right',nameplate_vertical:'center',nameplate_style:'custom',nameplate_bg:'#808080',nameplate_ink:'#000000',nameplate_offset_x:'0',nameplate_offset_y:'0'});
 await sleep(250);
 const globalName=await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,h=d.querySelector('.landing-hero'),n=d.querySelector('.hero-nameplate'),g=d.defaultView.getComputedStyle(n),a=h.getBoundingClientRect(),b=n.getBoundingClientRect();return {right:a.right-b.right,middle:Math.abs((a.top+a.bottom-b.top-b.bottom)/2),bg:g.backgroundColor,shown:g.display,portrait:d.defaultView.getComputedStyle(d.querySelector('.portrait-panel .portrait-caption')).display};})()");
 detailCheck(globalName.right>=14&&globalName.right<=18&&globalName.middle<=2&&globalName.bg==='rgb(128, 128, 128)'&&globalName.shown!=='none'&&globalName.portrait==='none','whole hero right/middle and exact custom gray '+JSON.stringify(globalName));
 await shot('R08.46-Nameplate-Global');

});
await check('Public published page and private draft',async()=>{
 const guest=await browser.newPage();
 assert.equal((await guest.goto(base+'?public='+f.published)).status(),200);
 assert(await guest.locator('.landing-hero').count());
 assert(await guest.locator('#reference-question-form').isVisible());
 await page.goto(base+'?page=modules');
 const contacts=page.locator('tbody tr').filter({has:page.locator('td').filter({hasText:/^Kontakte$/})});
 const questions=page.locator('tbody tr').filter({has:page.locator('td').filter({hasText:/^Fragen$/})});
 await contacts.getByRole('button',{name:'Deaktivieren',exact:true}).click();
 await page.locator('.record-confirm-dialog .danger').click();
 await questions.getByText('Blockiert',{exact:true}).waitFor();
 await guest.reload();assert.equal(await guest.locator('#reference-question-form').count(),0);
 await questions.getByRole('button',{name:'Voraussetzungen aktivieren'}).click();
 await questions.getByText('Aktiv',{exact:true}).waitFor();
 await guest.reload();assert(await guest.locator('#reference-question-form').isVisible());
 const ask=guest.locator('#reference-question-form');
 await ask.locator('[name=body]').fill('Können wir eine Sprechstunde vereinbaren?');
 await ask.locator('.step-next').click();
 await ask.locator('[name=first_name]').fill('Anna Maria');
 await ask.locator('[name=last_name]').fill('von Beispiel');
 await ask.locator('[name=company]').fill('CI Frageunternehmen');
 await ask.locator('[name=email]').fill('ci-question-company@example.invalid');
 await ask.locator('[name=privacy]').check();
 await Promise.all([guest.waitForNavigation({waitUntil:'domcontentloaded'}),ask.locator('.contact-dialog button[type=submit]').click()]);
 await guest.getByText('Ihre Frage wurde gespeichert.',{exact:false}).first().waitFor();
 await page.goto(base+'?page=contacts&scope=active&q=ci-question-company');
 const record=page.locator('.dn-data-table:has(#server-table-contacts-active) tbody tr').filter({hasText:'ci-question-company@example.invalid'});
 await record.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 const saved=page.locator('#contact-editor-dialog[open]');
 for(const [name,value] of Object.entries({first_name:'Anna Maria',last_name:'von Beispiel',company:'CI Frageunternehmen'})){
   assert.equal(await saved.locator('input[name='+name+']').inputValue(),value);
 }
 assert.notEqual((await guest.goto(base+'?public='+f.unassigned)).status(),200);
 await guest.close();
});
await check('Graph navigation: empty state, new, cancel, existing connection, individual assignment and detach',async()=>{
 const panel=page.locator('#graph-assignment'), editor=page.locator('#graph-edit');
 for(const route of ['?page=profiles&advisor='+f.admin,'?page=users&edit='+f.admin,'?page=account&section=profile']){
   await page.goto(base+route);
   assert.match(await panel.innerText(),/Keine Graph-Verbindung eingerichtet/);
   assert.equal(await editor.count(),0);
   await panel.getByRole('link',{name:'+ Verbindung anlegen'}).click();
   assert.match(await editor.innerText(),/Neue Microsoft-Graph-Verbindung anlegen/);
   assert.equal(await editor.locator('input[name=connection_id]').inputValue(),'new');
   assert.equal(await editor.locator('input[name=return_advisor]').inputValue(),String(f.admin));
   assert.equal(await panel.locator('select[name=graph_connection]').count(),0);
   await editor.getByRole('link',{name:'Abbrechen'}).click();
   assert.equal(await editor.count(),0);
 }
 await page.goto(base+'?page=integrations');
 const overview=page.locator('#graph-overview'),registrations=page.locator('#graph-registrations');
 assert(await overview.isVisible()&&await registrations.isVisible());
 const overviewBox=await overview.boundingBox(),registrationsBox=await registrations.boundingBox();
 assert(overviewBox.y<registrationsBox.y,'individual advisor overview precedes shared registrations');
 await page.locator('.page-heading').getByRole('link',{name:'Beraterprofile'}).click();assert(page.url().includes('page=profiles'));
 await page.goto(base+'?page=integrations');
 await Promise.all([
   page.waitForURL(url=>url.searchParams.get('page')==='profiles'&&url.searchParams.get('advisor')===String(f.admin)&&url.hash==='#graph-assignment',{waitUntil:'domcontentloaded'}),
   overview.locator('a[href$="advisor='+f.admin+'#graph-assignment"]').click()
 ]);
 await panel.waitFor({state:'visible',timeout:5000});
 assert.match(await panel.innerText(),/Keine Graph-Verbindung eingerichtet/);
 await page.goto(base+'?page=integrations');
 await registrations.getByRole('link',{name:'+ Verbindung anlegen'}).click();
 assert.match(await editor.innerText(),/Neue Microsoft-Graph-Verbindung anlegen/);
 await editor.getByRole('link',{name:'Abbrechen'}).click();
 assert.equal(await editor.count(),0);
 // Test the rendered UI against persisted synthetic registrations. No real Microsoft endpoint is invoked.
 const configPath='private/config.json', original=await fs.readFile(configPath,'utf8');
 const cfg=JSON.parse(original), a='111111111111111111111111', b='222222222222222222222222';
 const connection=(name,mailboxes)=>({name,readonly_enabled:true,tenant_id:'00000000-0000-0000-0000-000000000001',client_id:'00000000-0000-0000-0000-000000000002',client_secret:'ci-fixture-only-not-a-real-secret',mailboxes,mailbox_users:[],verified_at:'2026-12-01 10:00:00'});
 cfg.graph={readonly_enabled:true,revision:'a'.repeat(32),connections:{[a]:connection('Test-Mandant A',[]),[b]:connection('Test-Mandant B',[])}};
 try{
   await fs.writeFile(configPath,JSON.stringify(cfg));
   await page.goto(base+'?page=profiles&advisor='+f.admin);
   assert.equal(await editor.count(),0);
   for(const [name,id] of [['Test-Mandant A',a],['Test-Mandant B',b]]){
     await panel.locator('tr').filter({hasText:name}).getByRole('link',{name:'Zuordnen'}).click();
     assert.equal(await editor.locator('input[name=connection_id]').inputValue(),id);
     assert.equal(await editor.locator('input[name=tenant_id],input[name=client_secret]').count(),0);
     assert.match(await editor.innerText(),new RegExp(name));
     await editor.getByRole('link',{name:'Abbrechen'}).click();
     assert.equal(await editor.count(),0);
   }
   await page.goto(base+'?page=integrations');
   await registrations.locator('tr').filter({hasText:'Test-Mandant B'}).getByRole('link',{name:'Bearbeiten'}).click();
   assert.equal(await editor.locator('input[name=connection_name]').inputValue(),'Test-Mandant B');
   assert.equal(await editor.locator('input[name=client_secret]').inputValue(),'');
   await editor.getByRole('link',{name:'Abbrechen'}).click();
   cfg.graph.connections[a].mailboxes={[f.admin]:'admin-calendar@example.invalid'};
   await fs.writeFile(configPath,JSON.stringify(cfg));
   await page.goto(base+'?page=integrations');
   const personalRow=overview.locator('tr').filter({hasText:'admin-calendar@example.invalid'});
   assert.equal(await personalRow.count(),1);
   assert.match(await personalRow.innerText(),/Test-Mandant A/);
   assert.match(await personalRow.innerText(),/00000000-0000-0000-0000-000000000001/);
   await personalRow.getByRole('link',{name:'Bearbeiten'}).click();
   assert.match(await panel.innerText(),/admin-calendar@example.invalid/);
   assert.equal(await panel.getByRole('link',{name:'+ Verbindung anlegen'}).count(),0);
   assert.equal(await panel.getByText('Test-Mandant B',{exact:true}).count(),0);
   await panel.getByRole('link',{name:'Bearbeiten',exact:true}).click();
   assert.equal(await editor.locator('input[name="mailboxes['+f.admin+']"]').inputValue(),'admin-calendar@example.invalid');
   await editor.getByRole('link',{name:'Abbrechen'}).click();
   await panel.getByRole('button',{name:'Zuordnung entfernen'}).click();
   const dialog=page.locator('.record-confirm-dialog');
   assert(await dialog.isVisible());
   await dialog.getByRole('button',{name:'Abbrechen'}).click();
   assert.match(await panel.innerText(),/admin-calendar@example.invalid/);
   await panel.getByRole('button',{name:'Zuordnung entfernen'}).click();
   await dialog.locator('.danger').click();
   await panel.getByRole('link',{name:'+ Verbindung anlegen'}).waitFor();
   const after=JSON.parse(await fs.readFile(configPath,'utf8'));
   assert.equal(Object.keys(after.graph.connections).length,2);
   assert.equal(Object.keys(after.graph.connections[a].mailboxes).length,0);
   assert.deepEqual(after.graph.connections[b],cfg.graph.connections[b]);
   assert.equal(await panel.getByText('Test-Mandant B',{exact:true}).count(),1);
   await page.screenshot({path:'/tmp/sm-r0856-browser/graph-connections.png',fullPage:true});
 }finally{await fs.writeFile(configPath,original)}
});
await check('Verified group reschedule through actual public form, confirmation and persisted history',async()=>{
 const configPath='private/config.json',original=await fs.readFile(configPath,'utf8');
 const cfg=JSON.parse(original);cfg.mode='staging';cfg.public_base_url='https://example.invalid/sm/';
 cfg.smtp_delivery={enabled:true,live_approved:true,host:'smtp.example.invalid',port:587,username:'fixture',password:'fixture-only',sender:'sender@example.invalid',test_recipient:'group-move-browser@example.invalid'};
 const guest=await browser.newPage({viewport:{width:390,height:844}});
 try{
  await fs.writeFile(configPath,JSON.stringify(cfg,null,2));
  const g=JSON.parse(require('node:child_process').execFileSync('php',['tests/group_move_http_fixture.php'],{encoding:'utf8'}));
  await guest.goto(base+'?group=manage');await guest.locator('input[name=token]').fill(g.token);
  await guest.getByRole('button',{name:'Anmeldung öffnen',exact:true}).click();
  const move=guest.locator('form:has(input[name=action][value=group_move])');
  await move.locator('select[name=occurrence]').selectOption(String(g.to));
  await move.getByRole('button',{name:'Umbuchung bestätigen'}).click();
  const confirmation=guest.locator('.record-confirm-dialog');await confirmation.waitFor();
  assert(await confirmation.evaluate(e=>{const r=e.getBoundingClientRect();return r.left>=0&&r.right<=innerWidth+1&&r.top>=0&&r.bottom<=innerHeight+1}));
  await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
  assert(await move.isVisible());
  await move.getByRole('button',{name:'Umbuchung bestätigen'}).click();await confirmation.locator('button.danger').click();
  await guest.getByText('Umbuchung bestätigt.',{exact:true}).waitFor();assert((await guest.locator('main').innerText()).includes(g.date));
  const newToken=await guest.locator('form:has(input[name=action][value=group_cancel]) input[name=token]').inputValue();assert.notEqual(newToken,g.token);
  await guest.screenshot({path:'/tmp/sm-r0856-browser/group-reschedule.png',fullPage:true});
  await guest.goto(base+'?group=manage');await guest.locator('input[name=token]').fill(g.token);await guest.getByRole('button',{name:'Anmeldung öffnen',exact:true}).click();
  assert((await guest.locator('main').innerText()).includes('Status: Abgesagt'));assert.equal(await guest.locator('form:has(input[name=action][value=group_move])').count(),0);
 }finally{await guest.close();await fs.writeFile(configPath,original)}
});
await check('Own sessions exposes the approved planning shortcut to administrators',async()=>{
 await page.goto(base+'?page=my_sessions');
 const buttons=page.locator('.page-heading-actions');
 assert.deepEqual(await buttons.locator('a').allTextContents(),['Kalender','＋ Sprechstunde planen']);
 await buttons.getByRole('link',{name:'+ Sprechstunde planen',exact:true}).click();
 await page.locator('#session-plan-dialog[open]').waitFor();
 assert.match(page.url(),/page=sessions&edit=new/);
 assert.equal(await page.locator('#session-plan-dialog select[name=open_host]').count(),1);
});
await check('Complete mobile date and time cells, local table scroll and no document overflow',async()=>{
 const ctx=await browser.newContext({viewport:{width:390,height:844},storageState:await page.context().storageState()}),tab=await ctx.newPage();
 tab.on('pageerror',err=>errors.push(err.message));
 try{
  for(const route of ['sessions','bookings','reports&year=all&report_tab=sessions','audit']){
   await tab.goto(base+'?page='+route);
   for(const width of [768,390,320]){
    await tab.setViewportSize({width,height:844});
    const result=await tab.evaluate(()=>{
     const cells=[...document.querySelectorAll('main .dn-data-table td.dn-chronology-cell')].filter(e=>e.getClientRects().length);
     const bad=cells.map(e=>{
      const measure=n=>{const r=document.createRange();r.selectNodeContents(n);return [...r.getClientRects()].filter(x=>x.width>0&&x.height>0);};
      const rects=measure(e),b=e.getBoundingClientRect(),tokens=[...e.querySelectorAll('.dn-time-token')],range=e.classList.contains('dn-time-range'),unitOK=n=>new Set(measure(n).map(x=>Math.round(x.top))).size===1&&getComputedStyle(n).whiteSpace==='nowrap';
      return {text:e.textContent.trim(),range,valid:range?tokens.length===2&&tokens.every(unitOK):unitOK(e),clipped:rects.some(x=>x.left<b.left-1||x.right>b.right+1)};
     }).filter(x=>!x.valid||x.clipped);
     return {count:cells.length,bad,documentOverflow:document.documentElement.scrollWidth>innerWidth+1};
    });
    console.log('TABLE DATE READABILITY '+JSON.stringify({route,width,...result}));
    if(route==='sessions'||route.startsWith('reports'))assert(result.count>0,route+' lacks real temporal cells');
    assert(!result.documentOverflow&&!result.bad.length,route+' '+width+' '+JSON.stringify(result));
   }
  }
  await tab.screenshot({path:'/tmp/sm-r0856-browser/date-readability-mobile.png',fullPage:true});
 }finally{await ctx.close();}
});
await check('Management table pagination, filtering, sorting and responsive controls with real persisted records',async()=>{
 const ctx=await browser.newContext({viewport:{width:1366,height:900},storageState:await page.context().storageState()}),testPage=await ctx.newPage(),prefix='CI Pagination ';
 testPage.on('pageerror',err=>errors.push(err.message));
 try{
  await testPage.goto(base+'?page=topics');
  const list=testPage.locator('.dn-data-table').first(),token=await list.locator('input[name=csrf]').first().inputValue();
  for(let i=1;i<=55;i++){
   const response=await testPage.request.post(base+'?page=topics',{form:{csrf:token,action:'topic_create',name:prefix+String(i).padStart(3,'0'),duration:'30'}});
   assert(response.ok(),'create topic '+i+' HTTP '+response.status());
  }
  await testPage.goto(base+'?page=topics');
  const pager=list.locator('.table-pagination'),rows=list.locator('tbody tr:not([data-empty])'),visibleRows=list.locator('tbody tr:not([data-empty]):visible');
  assert((await rows.count())>=55);
  assert.equal(await visibleRows.count(),50);
  assert(await pager.isVisible());
  assert(await pager.locator('.table-prev').isDisabled());
  await pager.locator('.table-next').click();
  assert(await pager.locator('.table-next').isDisabled());
  assert(await rows.filter({hasText:prefix+'055'}).isVisible());
  await list.locator('.table-search').fill(prefix+'055');
  assert.equal(await visibleRows.count(),1);
  assert(await rows.filter({hasText:prefix+'055'}).isVisible());
  assert(!(await pager.isVisible()));
  await list.locator('.table-reset').click();
  assert.equal(await visibleRows.count(),50);
  const sort=list.locator('th').first().locator('button');
  await sort.click();await sort.click();
  // Filter must work across all rows, not only the currently visible page.
  await list.locator('.table-search').fill(prefix);
  assert.equal(await visibleRows.count(),50);
  assert.match(await visibleRows.first().innerText(),/CI Pagination 055/);
  assert.match(await list.locator('.table-counter').innerText(),/^55 von /);
  for(const w of [1366,768,390,320]){
   await testPage.setViewportSize({width:w,height:900});
   const box=await pager.evaluate(node=>{const r=node.getBoundingClientRect();return {outside:r.left<0||r.right>innerWidth+1,buttons:[...node.querySelectorAll('button')].map(b=>{const v=b.getBoundingClientRect();return {height:v.height,clipped:v.left<r.left-1||v.right>r.right+1}})}});
   assert(!box.outside&&box.buttons.every(x=>x.height>=35&&!x.clipped),w+' '+JSON.stringify(box));
  }
  await pager.locator('.table-next').click();
  assert.equal(await visibleRows.count(),5);
  await pager.locator('.table-prev').click();
  assert.equal(await visibleRows.count(),50);
  await testPage.screenshot({path:'/tmp/sm-r0856-browser/pagination-mobile.png',fullPage:true});
  // These real topic mutations produced more than 50 activity records.
  // Audit search and ordering must address ALL records on the server, not
  // merely the latest 200 or the currently visible client page.
  await testPage.setViewportSize({width:1366,height:900});
  await testPage.goto(base+'?page=audit&scope=mine');
  const audit=testPage.locator('.dn-data-table').first(),auditForm=audit.locator('form[data-server-table]'),auditPager=audit.locator('.server-pagination');
  await auditForm.locator('input[name=q]').fill('topic.created');await auditForm.getByRole('button',{name:'Filtern',exact:true}).click();
  await testPage.waitForURL(/q=topic.created/);await testPage.waitForLoadState('domcontentloaded');
  // Report the actual page and response if a server-side filter fails.
  // The previous timeout did not distinguish a query error, wrong scope, or
  // navigation to an unintended route.
  const auditDiagnostics=await testPage.evaluate(()=>({url:location.href,title:document.title,heading:document.querySelector('h1')?.textContent,counter:document.querySelector('main .table-counter')?.textContent,notices:[...document.querySelectorAll('main .notice,main .error,main h2')].map(e=>e.textContent?.trim()).slice(0,6),body:document.querySelector('main')?.innerText.slice(0,450),events:[...document.querySelectorAll('main tbody td[data-label=Ereignis]')].map(e=>e.textContent).slice(0,8),pagination:!!document.querySelector('main .server-pagination')}));
  console.log('AUDIT FILTER DIAGNOSTICS '+JSON.stringify(auditDiagnostics));
  assert.equal(new URL(testPage.url()).searchParams.get('page'),'audit');
  assert.equal(new URL(testPage.url()).searchParams.get('scope'),'mine');
  assert.equal(await auditPager.count(),1,JSON.stringify(auditDiagnostics));
  assert.match(await auditPager.locator('.table-page-range').innerText(),/^1–50 von /);
  assert.equal(await audit.locator('tbody tr:not([data-empty])').count(),50);
  assert(await audit.locator('tbody tr:not([data-empty]) td[data-label=Ereignis]').evaluateAll(es=>es.every(e=>e.textContent==='topic.created')));
  await auditPager.locator('.table-next').click();await testPage.waitForURL(/(?:\?|&)p=2/);
  assert.match(await auditPager.locator('.table-page-range').innerText(),/^51–/);
  assert((await audit.locator('tbody tr:not([data-empty])').count())>0);
  await audit.locator('th').last().locator('button').click();
  assert.equal(await audit.locator('th').last().getAttribute('aria-sort'),'ascending');
  assert.match(await auditPager.locator('.table-page-range').innerText(),/^1–50 von /);
  await auditForm.locator('select[name=column]').selectOption('2');await auditForm.locator('input[name=contains]').fill('CI-event-not-found-897');
  await auditForm.getByRole('button',{name:'Anwenden',exact:true}).click();
  await audit.getByText('Keine Einträge entsprechen den Filtern.',{exact:true}).waitFor();
  assert(!(await auditPager.count()));
  await auditForm.getByRole('button',{name:'Zurücksetzen',exact:true}).click();
  assert.equal(await auditForm.locator('input[name=q]').inputValue(),'');
  assert.equal(await auditForm.locator('input[name=scope]').inputValue(),'mine');
  // Invalid column indexes sent through the URL must not break the audit page.
  const invalid=await testPage.goto(base+'?page=audit&scope=mine&order=5.asc');
  assert(invalid.ok(),'out-of-range audit sort should fall back');
  assert.equal(await audit.locator('thead th[aria-sort=descending]').count(),1);
  assert.equal(await audit.locator('thead th').first().getAttribute('aria-sort'),'descending');
 }finally{await ctx.close();}
});
await check('MFA browser lifecycle: setup, challenge, single-use recovery, renewal and confirmed disable',async()=>{
 const email='mfa-browser@example.invalid',password='CI-mfa-browser-password-123!';
 await page.goto(base+'?page=users');await page.getByRole('link',{name:'+ Benutzer anlegen'}).click();
 const create=page.locator('form:has(input[name=action][value=user_create])');
 await create.locator('input[name=name]').fill('CI MFA Browser');
 await create.locator('input[name=email]').fill(email);
 await create.locator('select[name=role]').selectOption('viewer');
 await create.locator('input[name=password]').fill(password);
 await create.locator('input[name=confirm_password]').fill(password);
 await create.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=users&edit=\d+/);
 const guest=await browser.newPage({viewport:{width:1366,height:900}});
 guest.on('pageerror',e=>errors.push(e.message));
 const form=action=>guest.locator('form:has(input[name=action][value='+action+'])');
 const signIn=async()=>{await guest.goto(base);await form('login').locator('input[name=email]').fill(email);await form('login').locator('input[name=password]').fill(password);await form('login').getByRole('button',{name:'Anmelden',exact:true}).click();};
 const profile=async()=>{await guest.goto(base+'?page=account&section=profile');};
 const submitSecond=async(action,code)=>{const f=form(action);if(await f.locator('input[name=password]').count())await f.locator('input[name=password]').fill(password);await f.locator('input[name=second]').fill(code);await f.locator('button[type=submit],button.save,button.danger').first().click();};
 const geometry=async(locator,label)=>{
  for(const [w,h] of sizes){
   await guest.setViewportSize({width:w,height:h});
   const info=await locator.evaluate(card=>{
    const c=card.getBoundingClientRect(),controls=[...card.querySelectorAll('input:not([type=hidden]),button,a.button')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden'),overflow=[],overlaps=[];
    for(let i=0;i<controls.length;i++){
     const a=controls[i],r=a.getBoundingClientRect();
     if(r.left<c.left-1||r.right>c.right+1||r.left< -1||r.right>innerWidth+1||((a.tagName==='BUTTON'||a.tagName==='A')&&a.scrollWidth>a.clientWidth+2))overflow.push(a.name||a.textContent.trim());
     for(let j=i+1;j<controls.length;j++){const b=controls[j].getBoundingClientRect();if(Math.min(r.right,b.right)-Math.max(r.left,b.left)>2&&Math.min(r.bottom,b.bottom)-Math.max(r.top,b.top)>2)overlaps.push([i,j]);}
    }
    return {overflow,overlaps,scroll:document.documentElement.scrollWidth,width:innerWidth,bounds:c.left>=-1&&c.right<=innerWidth+1};
   });
   assert(info.bounds&&info.scroll<=info.width+2&&!info.overflow.length&&!info.overlaps.length,label+' '+w+' '+JSON.stringify(info));
  }
  await guest.setViewportSize({width:1366,height:900});
 };
 const begin=async()=>{const f=form('mfa_begin');await f.locator('input[name=password]').fill(password);await f.getByRole('button',{name:'Einrichten',exact:true}).click();await form('mfa_enable').waitFor();};
 const recoveryCodes=async()=>{await guest.locator('.recovery-codes').waitFor();const codes=await guest.locator('.recovery-codes code').allTextContents();assert(codes.length===10&&new Set(codes).size===10&&codes.every(x=>/^[a-f0-9]{8}-[a-f0-9]{8}$/.test(x)),'ten unique one-time codes');return codes;};
 const totp=(secret,counter)=>{
  const alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',bytes=[];let buffer=0,bits=0;
  for(const ch of secret){buffer=(buffer<<5)|alphabet.indexOf(ch);bits+=5;if(bits>=8){bits-=8;bytes.push((buffer>>bits)&255);buffer&=(1<<bits)-1;}}
  const msg=Buffer.alloc(8);msg.writeBigUInt64BE(BigInt(counter));
  const digest=require('node:crypto').createHmac('sha1',Buffer.from(bytes)).update(msg).digest(),off=digest[19]&15;
  return String((digest.readUInt32BE(off)&0x7fffffff)%1000000).padStart(6,'0');
 };
 try{
  await signIn();await guest.waitForURL(/page=dashboard/);await profile();
  await begin();
  const enrollment=guest.locator('.panel').filter({has:form('mfa_enable')});
  await geometry(enrollment,'enrollment');
  // Cancellation is non-destructive, returns to the same profile and removes the ephemeral key.
  await form('mfa_cancel').getByRole('button',{name:'Abbrechen',exact:true}).click();
  await form('mfa_begin').waitFor();assert.equal(await guest.locator('.secret-value').count(),0);
  await begin();
  const secret=(await enrollment.locator('.secret-value code').innerText()).trim();
  assert(/^[A-Z2-7]{32}$/.test(secret),'valid authenticator enrollment key');
  const step=Math.floor(Date.now()/30000);
  await submitSecond('mfa_enable',totp(secret,step));
  const original=await recoveryCodes();
  await geometry(guest.locator('.auth-card'),'recovery codes');
  // Account changes invalidate the enrollment session.
  await guest.goto(base+'?page=account&section=profile');await form('login').waitFor();
  await signIn();await guest.waitForURL(/mfa=1/);
  for(const mode of ['light','dark']){
   for(let n=0;n<2&&await guest.locator('html').getAttribute('data-theme')!==mode;n++)await guest.locator('.auth-theme-toggle').click();
   assert.equal(await guest.locator('html').getAttribute('data-theme'),mode);
   await geometry(guest.locator('.auth-card'),'challenge '+mode);
   await guest.setViewportSize({width:390,height:844});
   await guest.screenshot({path:'/tmp/sm-r0856-browser/mfa-challenge-'+mode+'.png',fullPage:true,animations:'disabled'});
  }
  await submitSecond('mfa_login','invalid');
  await guest.getByRole('alert').filter({hasText:'Code ungültig oder bereits verwendet.'}).waitFor();
  await submitSecond('mfa_login',original[0]);await guest.waitForURL(/page=dashboard/);await profile();
  assert.equal(await form('password').locator('input[name=second]').count(),1);
  await form('mfa_regenerate').waitFor();
  await geometry(guest.locator('.panel').filter({has:form('password')}),'password with second factor');
  await submitSecond('mfa_regenerate',original[1]);
  const renewed=await recoveryCodes();assert(renewed.every(x=>!original.includes(x)),'previous codes replaced');
  await signIn();await guest.waitForURL(/mfa=1/);
  await submitSecond('mfa_login',original[2]);
  await guest.getByRole('alert').filter({hasText:'Code ungültig oder bereits verwendet.'}).waitFor();
  await submitSecond('mfa_login',renewed[0]);await guest.waitForURL(/page=dashboard/);await profile();
  const disable=form('mfa_disable');
  await disable.locator('input[name=password]').fill(password);await disable.locator('input[name=second]').fill(renewed[1]);
  await disable.getByRole('button',{name:'Deaktivieren',exact:true}).click();
  const confirm=guest.locator('.record-confirm-dialog[open]');await confirm.waitFor();
  await confirm.getByRole('button',{name:'Abbrechen',exact:true}).click();assert(await disable.isVisible());
  await disable.getByRole('button',{name:'Deaktivieren',exact:true}).click();await confirm.locator('button.danger').click();
  await form('login').waitFor();await signIn();await guest.waitForURL(/page=dashboard/);await profile();
  await form('mfa_begin').waitFor();assert.equal(await form('password').locator('input[name=second]').count(),0);
 }finally{await guest.close();}
});
await check('Historical mail tables: actual server filters, complete pagination, status, date and reset beyond 300 records',async()=>{
 const run=(...args)=>require('node:child_process').execFileSync('php',['tests/r0856_history_fixture.php',...args],{stdio:'pipe'});
 run();
 try{
  await page.setViewportSize({width:1920,height:1080});
  await page.goto(base+'?page=mail');
  const wrapper=page.locator('.dn-data-table:has(form#server-table-mail-messages)'),form=wrapper.locator('form#server-table-mail-messages');
  const navigate=async action=>Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),action()]);
  const rows=wrapper.locator('tbody tr:not([data-empty])');
  await form.locator('input[name=q]').fill('CI Archivserie Browser');
  await navigate(()=>form.getByRole('button',{name:'Filtern',exact:true}).click());
  assert.equal(await rows.count(),50);
  assert.match(await wrapper.locator('.table-page-range').innerText(),/1–50 von 305/);
  assert.equal(await rows.filter({hasText:'ci-archive-browser-000@example.invalid'}).count(),0);
  for(let n=0;n<6;n++)await navigate(()=>wrapper.locator('.table-next').click());
  assert.equal(await rows.count(),5);
  assert.match(await wrapper.locator('.table-page-range').innerText(),/301–305 von 305/);
  assert.equal(await rows.filter({hasText:'ci-archive-browser-000@example.invalid'}).count(),1);
  // All status options are loaded from the tenant, regardless of current page.
  await form.locator('select[name="quick[3]"]').selectOption('Versandstatus unklar');
  await form.locator('select[name="quick[2]"]').selectOption('Antwort auf Frage');
  const dates=form.locator('.dn-date-filter .r52-date-display');
  assert.equal(await dates.count(),2);
  await dates.nth(0).fill('01.01.2020');await dates.nth(0).press('Tab');
  await dates.nth(1).fill('01.01.2020');await dates.nth(1).press('Tab');
  await navigate(()=>form.getByRole('button',{name:'Anwenden',exact:true}).click());
  assert.equal(await rows.count(),1);
  assert.match(await rows.first().innerText(),/ci-archive-browser-000@example\.invalid/);
  assert.equal(await form.locator('select[name="quick[3]"]').inputValue(),'Versandstatus unklar');
  await navigate(()=>form.getByRole('button',{name:'Zurücksetzen',exact:true}).click());
  assert.equal(await form.locator('input[name=q]').inputValue(),'');
  assert.equal(await form.locator('select[name="quick[3]"]').inputValue(),'');
  // The reminders archive exposes the same historical data read-only.
  await page.goto(base+'?page=reminders');
  const reminders=page.locator('.dn-data-table:has(form#server-table-reminders-messages)'),rf=reminders.locator('form#server-table-reminders-messages');
  await rf.locator('input[name=q]').fill('ci-archive-browser-000@example.invalid');
  await navigate(()=>rf.getByRole('button',{name:'Filtern',exact:true}).click());
  assert.equal(await reminders.locator('tbody tr:not([data-empty])').count(),1);
  assert.match(await reminders.locator('tbody').innerText(),/CI Archivserie Browser 0/);
  assert.equal(await reminders.locator('tbody form').count(),0,'read-only history');
 }finally{run('cleanup');}
});
await fs.writeFile('/tmp/sm-r0856-browser/results.json',JSON.stringify({routes:routes.size,viewports:sizes.length,schemes:2,checks:results.length,failures,errors,results},null,2));
console.log(JSON.stringify({routes:routes.size,viewports:sizes.length,schemes:2,checks:results.length,failures,errors},null,2));
await browser.close();
assert.equal(errors.length+failures.length,0);
})().catch(err=>{console.error(err);process.exit(1)});
));await hours.waitFor({state:'detached'});await page.reload();assert.equal(await hours.count(),0,'working window removal persists after reload');await page.setViewportSize({width:1920,height:1080});
});
await check('Landingpage content/design reference tabs and copy control; calendar filter alignment',async()=>{
 await page.goto(base+'?page=landing&edit='+f.published);
 const tabs=page.locator('.record-tabs');assert.equal(await tabs.locator('[aria-current=page]').innerText(),'Inhalte');
 const link=page.locator('.landing-link-bar');const a=await link.locator('.public-url').boundingBox(),b=await link.locator('.copy-public-url').boundingBox();
 assert(Math.abs(a.y+a.height-b.y-b.height)<=3,'URL and copy button baseline');
 assert.match(await link.locator('.inline-actions>.badge').innerText(),/^(Veröffentlicht|Änderungen offen)$/);
 assert(await link.locator('.public-url').evaluate(e=>e.readOnly&&e.value.startsWith(location.origin)&&e.value.includes('?public=')));
 for(const name of ['URL kopieren','Entwurf öffnen','Veröffentlichte Fassung','Öffentlich öffnen','Design bearbeiten']){
  const ctrl=link.getByRole(name==='URL kopieren'?'button':'link',{name,exact:true});
  assert(await ctrl.evaluate(e=>e.classList.contains('secondary-button')&&getComputedStyle(e).backgroundColor!==getComputedStyle(document.querySelector('.landing-content-editor button.save[name=publish]')).backgroundColor),name+' must be a secondary action');
 }
 for(const action of ['landing_unpublish','landing_delete']){
  const remove=link.locator('form:has(input[name=action][value='+action+']) button');
  assert(await remove.evaluate(e=>e.classList.contains('danger-outline')&&e.hasAttribute('data-confirm')),action+' requires the branded confirmation');
  const recordName=await page.locator('#landing-edit input[name=internal_name]').inputValue();
  assert.equal(await remove.getAttribute('data-confirm-record'),recordName,'confirmation identifies persisted landingpage');
  await remove.click();
  const confirm=page.locator('dialog.record-confirm-dialog[open]');
  assert.equal(await confirm.locator('.record-confirm-name').innerText(),recordName);
  assert.equal(await confirm.locator('h2').innerText(),action==='landing_delete'?'Landingpage löschen':'Veröffentlichung zurückziehen');
  assert(await confirm.evaluate(e=>e.classList.contains('is-destructive')&&e.querySelector('.danger').textContent.trim().length>0));
  await confirm.getByRole('button',{name:'Abbrechen',exact:true}).click();
  assert.equal(await confirm.count(),0,'cancellation dismisses the branded dialog without submitting');
  assert(await remove.evaluate(e=>e===document.activeElement),'focus restored to actual operation');
 }
 await link.locator('.copy-public-url').click();
 await page.waitForFunction(()=>/^(Kopiert|URL markiert)$/.test(document.querySelector('.landing-link-bar .copy-public-url')?.textContent||''));
 for(const width of [390,320]){
  await page.setViewportSize({width,height:844});
  const layout=await link.evaluate(root=>{
   const box=root.getBoundingClientRect(),controls=[...root.querySelectorAll('button,a.button,input.public-url')].filter(n=>n.getClientRects().length);
   return {overflow:document.documentElement.scrollWidth>innerWidth+2,clipped:controls.filter(n=>{const r=n.getBoundingClientRect();return r.left<box.left-1||r.right>box.right+1||(!n.matches('input')&&n.scrollWidth>n.clientWidth+2);}).map(n=>n.textContent)};
  });
  assert(!layout.overflow&&!layout.clipped.length,'publication controls at '+width+' '+JSON.stringify(layout));
 }
 await page.setViewportSize({width:1920,height:1080});

 await tabs.getByRole('link',{name:'Design',exact:true}).click();
 await page.locator('#theme-editor').waitFor();
 assert.equal(await tabs.locator('[aria-current=page]').innerText(),'Design');
 await tabs.getByRole('link',{name:'Inhalte',exact:true}).click();
 await page.locator('#landing-edit').waitFor();
 await page.goto(base+'?page=calendar');
 assert.equal(await page.locator('.unified-month-cell').count(),42);
 const monthly=page.locator('.unified-month-filter');const monthFields=await monthly.locator('select,input[type=month],button').evaluateAll(es=>es.map(e=>e.getBoundingClientRect().bottom));
 assert(monthFields.length===3&&Math.max(...monthFields)-Math.min(...monthFields)<=3,'month calendar filter alignment');
 const compactEvents=await page.locator('.unified-month-grid .calendar-event').evaluateAll(es=>es.map(e=>({display:getComputedStyle(e).display,text:e.textContent,weight:e.querySelector('.calendar-entry-time')?getComputedStyle(e.querySelector('.calendar-entry-time')).fontWeight:null,status:e.classList.contains('status-session'),hint:e.classList.contains('status-hint')})));
 assert(compactEvents.every(e=>e.display==='block'&&(!e.status||(Number(e.weight)>=700&&e.text.includes('·')))&&(!e.hint||e.text.endsWith('· Hinweis'))),'Compact calendar entries retain time and status '+JSON.stringify(compactEvents));

 await page.getByRole('link',{name:'Wochenansicht',exact:true}).click();
 const filter=page.locator('.calendar-week-filter');
 await filter.locator('.r52-date-control .r52-date-display').waitFor();
 await page.evaluate(()=>document.fonts.ready);
 const fields=await filter.locator('select,.r52-date-control,button:has-text("Zeigen")').evaluateAll(es=>es.map(e=>({bottom:e.getBoundingClientRect().bottom,height:e.getBoundingClientRect().height})));
 assert(fields.length===3&&fields.every(f=>Math.abs(f.height-40)<=1)&&Math.max(...fields.map(f=>f.bottom))-Math.min(...fields.map(f=>f.bottom))<=1,'calendar filter baseline '+JSON.stringify(fields));
 const dateBox=await filter.locator('.r52-date-control').boundingBox(),dateInput=await filter.locator('.r52-date-display').boundingBox();
 assert(dateInput.x>=dateBox.x&&dateInput.y>=dateBox.y&&dateInput.y+dateInput.height<=dateBox.y+dateBox.height,'date input inside control');
});
await check('Personal settings reference layout and persisted choices, separate security profile',async()=>{
 const workProfileActions=async(mode)=>{
  const prior=page.viewportSize();
  await page.goto(base+'?page=account&section=profile');
  assert.equal(await page.locator('html').getAttribute('data-theme'),mode);
  try{
   for(const width of [320,360,390]){
    await page.setViewportSize({width,height:844});
    const g=await page.locator('.dn-profile-work-actions').evaluate(rail=>{
     const root=rail.getBoundingClientRect();
     const actions=[...rail.querySelectorAll('a.button')].map(a=>{
      const r=a.getBoundingClientRect(),range=document.createRange();range.selectNodeContents(a);
      const lines=[...range.getClientRects()];
      return {text:a.textContent.trim(),x:r.x-root.x,y:r.y-root.y,w:r.width,h:r.height,clipped:a.scrollWidth>a.clientWidth+1||a.scrollHeight>a.clientHeight+1||!lines.length||lines.some(t=>t.left<r.left-1||t.right>r.right+1||t.top<r.top-1||t.bottom>r.bottom+1)};
     });
     return {w:root.width,actions};
    });
    assert.equal(g.actions.length,2);
    assert(g.actions.every(a=>a.h>=36&&!a.clipped&&a.x>=-1&&a.x+a.w<=g.w+1),mode+' '+width+' work profile actions fully contained '+JSON.stringify(g));
    if(width<=360){assert(g.actions.every(a=>Math.abs(a.x)<=1&&Math.abs(a.w-g.w)<=1),mode+' narrow work profile actions use full width');assert(g.actions[1].y>=g.actions[0].y+g.actions[0].h+7,mode+' narrow actions do not overlap');}
    else assert(Math.abs((g.actions[0].y+g.actions[0].h/2)-(g.actions[1].y+g.actions[1].h/2))<=2&&Math.abs(g.actions[0].w-g.actions[1].w)<=1&&g.actions[1].x>=g.actions[0].x+g.actions[0].w+7,mode+' 390px retains reference centered equal-width action row');
   }
  }finally{await page.setViewportSize(prior);}
  await page.goto(base+'?page=account');
 };
 await page.goto(base+'?page=account');
 assert.equal(await page.locator('h1').innerText(),'Meine Einstellungen');
 for(const [name,count] of [['mode',3],['colors',3],['density',2]]){
  const cards=page.locator('.personal-choice:has(input[name='+name+'])');assert.equal(await cards.count(),count);
  assert.equal(await cards.locator(name==='mode'?'.dn-theme-mini':'.dn-option-symbol').count(),count,'approved choice previews: '+name);
  const rects=await cards.evaluateAll(e=>e.map(n=>{const r=n.getBoundingClientRect();return [r.x,r.y,r.width,r.height]}));
  assert(rects.every(r=>Math.abs(r[1]-rects[0][1])<=2&&Math.abs(r[2]-rects[0][2])<=2&&r[3]>=85),'radio cards align: '+name);
 }
 assert.equal(await page.locator('.personal-choice input:checked').count(),3);
 for(const viewport of [390,320]){
  const prior=page.viewportSize();await page.setViewportSize({width:viewport,height:844});
  for(const [name,count] of [['mode',3],['colors',3],['density',2]]){
   const rects=await page.locator('.personal-choice:has(input[name='+name+'])').evaluateAll(es=>es.map(n=>{let r=n.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height,inside:r.x>=0&&r.right<=innerWidth};}));
   assert.equal(rects.length,count);
   assert(rects.every((r,i)=>r.inside&&r.w>0&&Math.abs(r.x-rects[0].x)<2&&(!i||r.y>=rects[i-1].y+rects[i-1].h)),'mobile appearance cards stacked: '+name);
  }
  await page.setViewportSize(prior);
 }
 assert.equal(await page.locator('input[name=old]').count(),0);
 await page.locator('input[name=mode][value=dark]').check();await page.locator('input[name=colors][value=contrast]').check();await page.locator('input[name=density][value=compact]').check();await page.locator('input[name=motion]').check();
 await page.locator('.personal-save button').click();
 assert.equal(await page.locator('html').getAttribute('data-theme'),'dark');assert.equal(await page.locator('html').getAttribute('data-personal-colors'),'contrast');assert.equal(await page.locator('html').getAttribute('data-density'),'compact');assert.equal(await page.locator('html').getAttribute('data-reduced-motion'),'1');
 await workProfileActions('dark');
 await page.locator('input[name=mode][value=light]').check();await page.locator('input[name=colors][value=organization]').check();await page.locator('input[name=density][value=comfortable]').check();await page.locator('input[name=motion]').uncheck();await page.locator('.personal-save button').click();
 await workProfileActions('light');
 await page.goto(base+'?page=account&section=profile');
 assert(await page.locator('input[name=old]').isVisible());
 const appearance=page.locator('.personal-settings-form');
 assert.equal(await appearance.count(),1);
 assert.equal(await appearance.locator('input[type=password],input[name=name],input[type=email]').count(),0);
 const identity=page.locator('form:has(input[value=personal_name]) input[name=name]');
 const savedName=await identity.inputValue();
 await identity.fill('Ungespeicherte Änderung');
 await appearance.locator('input[name=motion]').check();
 await appearance.locator('.personal-save button').click();
 await page.goto(base+'?page=account&section=profile');
 assert.equal(await identity.inputValue(),savedName);
 assert(await appearance.locator('input[name=motion]').isChecked());
 await appearance.locator('input[name=motion]').uncheck();
 await appearance.locator('.personal-save button').click();
 await page.goto(base+'?page=account&section=profile');
 assert.equal(await identity.inputValue(),savedName);
 assert.equal(await appearance.locator('input[name=motion]').isChecked(),false);
});
await check('Sprechstundentyp reminder templates: edit, persistence, preview, simulation and safe reset',async()=>{
 await page.goto(base+'?page=mail&announcement='+f.type);
 const form=page.locator('form:has(input[name=action][value=mail_announcement_save])');
 assert(await form.locator('input[readonly]').isVisible(),'selected session type displayed');
 const initialViewport=page.viewportSize();
 try{
  for(const [w,h] of [[1920,1080],[390,844],[320,760]]){
   await page.setViewportSize({width:w,height:h});
   const g=await form.evaluate(el=>{
    const rect=n=>{const r=n.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height,right:r.right,bottom:r.bottom};};
    const q=s=>rect(el.querySelector(s)), grid=q('.mail-editor-grid');
    return {grid,type:q('input[readonly]'),subject:q('input[name=subject]'),send:q('input[name=send_at]'),body:q('textarea[name=body]'),actions:q('.actions'),buttons:[...el.querySelectorAll('.actions>a,.actions>button')].map(rect)};
   });
   assert.equal(g.buttons.length,4,'all editor actions available at '+w);
   for(const a of g.buttons){
    assert(a.w>0&&a.h>=35&&a.x>=g.actions.x-1&&a.right<=g.actions.right+1,'unclipped editor action '+w+' '+JSON.stringify(a));
   }
   assert(g.body.x>=g.grid.x-1&&g.body.right<=g.grid.right+1,'message bounds '+w);
   if(w>1100){assert(Math.abs(g.type.y-g.subject.y)<=1&&Math.abs(g.type.w-g.subject.w)<=1,'aligned type/subject at '+w);assert(Math.abs(g.send.x-g.type.x)<=1&&g.send.y>g.type.bottom,'send time second row');}
   else{assert(g.subject.y>=g.type.bottom&&g.send.y>=g.subject.bottom&&g.body.y>=g.send.bottom,'mobile order '+w);}
  }
 }finally{await page.setViewportSize(initialViewport);}

 await form.locator('input[name=subject]').fill('CI individuelle Erinnerung');
 await form.locator('input[name=send_at]').fill('08:15');
 await form.locator('textarea[name=body]').fill('CI Typtext');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Speichern',exact:true}).click()]);
 await page.waitForURL(/page=mail$/);
 const row=page.locator('tbody tr').filter({hasText:'CI individuelle Erinnerung'});
 assert(await row.isVisible());
 assert(await row.getByText('08:15 Uhr am Termintag').isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),row.getByRole('link',{name:'Bearbeiten',exact:true}).click()]);
 assert.equal(await form.locator('input[name=send_at]').inputValue(),'08:15');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.locator('.sm-mail-html').getByRole('heading',{name:'CI individuelle Erinnerung',exact:true}).isVisible());
 assert.equal(await page.locator('.sm-mail-html a').count(),0,'preview links cannot navigate');
 assert.match(await page.locator('.sm-mail-html .sm-mail-text').innerText(),/CI Typtext/);
 assert(await page.getByText(/Einwilligung widerrufen:/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Zurück zur Vorlage',exact:true}).click()]);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'Testversand simulieren',exact:true}).click()]);
 assert(await page.getByText(/MIME-Aufbereitung erfolgreich/).isVisible());
 await page.goto(base+'?page=mail');
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 await page.locator('dialog[open]').getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 const d=page.locator('dialog[open]');await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),d.locator('footer button.danger').click()]);
 await page.waitForURL(/page=mail$/);
 await row.waitFor({state:'detached'});
 await page.goto(base+'?page=reminders');assert(await page.getByText('Sprechstunden · Terminerinnerung',{exact:true}).isVisible());
});
await check('Mail templates and contact history: edit, save, reset, modal, return',async()=>{
 await page.goto(base+'?page=mail&edit=confirmation');
 const form=page.locator('form:has(input[name=action][value=mail_template_save])');
 await form.locator('input[name=subject]').fill('CI {{betreff}}');
 await form.locator('textarea[name=body]').fill('Guten Tag,\n{{inhalt}}');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Speichern',exact:true}).click()]);
 await page.waitForURL(/page=mail$/);
 const row=page.locator('tbody tr').filter({hasText:'Buchungsbestätigung'}).filter({hasText:'Individuell'});
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 await page.waitForURL(/edit=confirmation/);
 assert.equal(await form.locator('input[name=subject]').inputValue(),'CI {{betreff}}');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.getByText('CI Terminbestätigung',{exact:true}).isVisible());
 assert(await page.getByText(/Microsoft Teams: https:\/\/example.invalid/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Ohne Teams-Link / Kalenderanhang',exact:true}).click()]);
 assert(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Zurück zur Vorlage',exact:true}).click()]);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'Testversand simulieren',exact:true}).click()]);
 assert(await page.getByText(/MIME-Aufbereitung erfolgreich/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Zurück zur Vorlage',exact:true}).click()]);
 await form.locator('input[name=subject]').fill('Fehler');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Speichern',exact:true}).click()]);
 await form.locator('input[name=subject]').waitFor();
 assert.equal(await form.locator('input[name=subject]').inputValue(),'Fehler');
 await page.goto(base+'?page=mail');
 await row.getByRole('button',{name:'Zurücksetzen',exact:true}).click();
 await page.locator('dialog[open]').waitFor();
 await page.locator('dialog[open]').getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await row.isVisible());
  await page.goto(base+'?page=mail&edit=cancellation');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.getByText('Terminabsage',{exact:true}).isVisible());
 assert.equal(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).count(),0);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Mit Kalenderanhang',exact:true}).click()]);
 assert(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Ohne Kalenderanhang (Graph-Absage)',exact:true}).click()]);
 assert.equal(await page.getByText('termin.ics (Kalendereintrag)',{exact:true}).count(),0);
 await page.goto(base+'?page=mail&edit=advisor_reminder');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('link',{name:'HTML-Vorschau',exact:true}).click()]);
 assert(await page.getByText('berater@example.invalid',{exact:true}).isVisible());
 assert(await page.getByText(/Microsoft Teams: https:\/\/example.invalid/).isVisible());
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.getByRole('link',{name:'Ohne Teams-Link',exact:true}).click()]);
 assert.equal(await page.getByText(/Microsoft Teams: https:\/\/example.invalid/).count(),0);
 await page.goto(base+'?page=contacts&contact='+f.contact);
 assert(await page.getByText('Kontaktakte',{exact:true}).isVisible());
 assert(await page.getByText('CI Kontakt',{exact:true}).isVisible());
 await page.getByRole('link',{name:'‹ Zur Übersicht',exact:true}).click();
 await page.waitForURL(/page=contacts$/);
 const contactTable=page.locator('.dn-data-table:has(#server-table-contacts-active)');
 // Hidden GET fields must not cause the primary action to become an
 // outlined secondary button. Check both server tables in every size.
 for(const [w,h] of sizes){
  await page.setViewportSize({width:w,height:h});
  const actions=await page.locator('form[data-server-table]').evaluateAll(forms=>forms.map(f=>{
   const style=n=>{const s=getComputedStyle(n);return {bg:s.backgroundColor,fg:s.color,h:n.getBoundingClientRect().height};};
   return {filter:style(f.querySelector('.enterprise-filter-button')),reset:style(f.querySelector('.table-reset')),apply:style(f.querySelector('.table-filter-advanced>.table-apply'))};
  }));
  const createColor=await page.getByRole('link',{name:/Kontakt anlegen/}).evaluate(e=>getComputedStyle(e).backgroundColor);
  assert.equal(actions.length,2);
  for(const a of actions){assert.equal(a.filter.bg,createColor,'Server table Filter primary at '+w);assert.notEqual(a.filter.bg,a.reset.bg,'Server table Reset secondary at '+w);assert.equal(a.reset.bg,a.apply.bg,'Server table secondary consistency at '+w);assert.equal(a.filter.h,a.reset.h,'Filter/Reset height at '+w);}
 }
 await page.setViewportSize({width:1366,height:900});
 const contactFilter=contactTable.locator('input[name=q]');
 await contactFilter.fill('CI Kontakt');
 await Promise.all([page.waitForURL(url=>url.searchParams.get('scope')==='active'&&url.searchParams.get('q')==='CI Kontakt',{waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Filtern',exact:true}).click()]);
 await contactTable.locator('tbody tr').filter({hasText:'CI Kontakt'}).first().waitFor();
 assert(await contactTable.locator('tbody tr').filter({hasText:'CI Kontakt'}).first().getByRole('link',{name:'Bearbeiten',exact:true}).isVisible());
 await contactTable.getByRole('button',{name:/^Name/}).click();
 await contactTable.locator('th[aria-sort=descending]').waitFor();
 await Promise.all([page.waitForURL(url=>url.searchParams.get('reset')==='1',{waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Zurücksetzen',exact:true}).click()]);
 await contactTable.locator('input[name=q]').waitFor();
 assert.equal(await contactTable.locator('input[name=q]').inputValue(),'');
 // Remote quick filters apply to the entire selected contact scope, persist
 // across a new document and compose with search, then reset together.
 const contactRow=contactTable.locator('tbody tr:not([data-empty])').filter({hasText:'CI Kontakt'}).first();
 const sourceValue=(await contactRow.locator('td[data-label=Quelle]').innerText()).trim();
 const ownerValue=(await contactRow.locator('td[data-label=Zuständig]').innerText()).trim();
 const sourceQuick=contactTable.locator('select[name="quick[3]"]'),ownerQuick=contactTable.locator('select[name="quick[4]"]');
 await sourceQuick.selectOption(sourceValue);await ownerQuick.selectOption(ownerValue);
 await contactFilter.fill('CI Kontakt');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Filtern',exact:true}).click()]);
 assert.equal(new URL(page.url()).searchParams.get('quick[3]'),sourceValue);
 assert.equal(new URL(page.url()).searchParams.get('quick[4]'),ownerValue);
 assert.equal(await sourceQuick.inputValue(),sourceValue);assert.equal(await ownerQuick.inputValue(),ownerValue);
 assert(await contactRow.isVisible());
 assert(await contactTable.locator('tbody tr:not([data-empty])').evaluateAll((rows,values)=>rows.every(r=>r.querySelector('td[data-label=Quelle]').textContent.trim()===values[0]&&r.querySelector('td[data-label=Zuständig]').textContent.trim()===values[1]),[sourceValue,ownerValue]));
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),contactTable.getByRole('button',{name:'Zurücksetzen',exact:true}).click()]);
 assert.equal(await sourceQuick.inputValue(),'');assert.equal(await ownerQuick.inputValue(),'');

});
await check('Contact company: create, edit, filter, sort, search, CSV and responsive form',async()=>{
 await page.setViewportSize({width:1366,height:900});
 await page.goto(base+'?page=contacts');
 await page.getByRole('link',{name:/Kontakt anlegen/}).click();
 const create=page.locator('form:has(input[name=action][value=contact_create])');
 await page.locator('#contact-editor-dialog[open]').waitFor();
 await create.locator('input[name=first_name]').fill('CI');await create.locator('input[name=last_name]').fill('Firmenkontakt');
 await create.locator('select[name=source]').selectOption('manual');await create.locator('select[name=owner_user_id]').selectOption(String(f.admin));await create.locator('textarea[name=notes]').fill('CI Kontaktvermerk');
 await create.locator('input[name=company]').fill('CI Firmenname A');
 await create.locator('input[name=email]').fill('company-browser@example.invalid');
 await create.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=contacts$/);
 const table=page.locator('.dn-data-table:has(#server-table-contacts-active)');
 const row=table.locator('tbody tr').filter({hasText:'company-browser@example.invalid'});
 await row.waitFor();assert.match(await row.innerText(),/CI Firmenname A/);assert.match(await row.innerText(),/Manuell/);
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 const edit=page.locator('form:has(input[name=action][value=contact_rename])');
 await page.locator('#contact-editor-dialog[open]').waitFor();
 assert.equal(await edit.locator('input[name=company]').inputValue(),'CI Firmenname A');assert.equal(await edit.locator('input[name=first_name]').inputValue(),'CI');assert.equal(await edit.locator('input[name=last_name]').inputValue(),'Firmenkontakt');assert.equal(await edit.locator('textarea[name=notes]').inputValue(),'CI Kontaktvermerk');assert.equal(await edit.locator('select[name=owner_user_id]').inputValue(),String(f.admin));
 for(const [w,h] of sizes){
  await page.setViewportSize({width:w,height:h});
  const metrics=await edit.evaluate(root=>{const r=root.getBoundingClientRect(),controls=[...root.querySelectorAll('input:not([type=hidden]),select,textarea,button,a.button')].filter(e=>e.getClientRects().length);return {overflow:document.documentElement.scrollWidth>innerWidth+2,clipped:controls.filter(e=>{const b=e.getBoundingClientRect();return b.left<r.left-1||b.right>r.right+1||b.right>innerWidth+1}).length};});
  assert(!metrics.overflow&&!metrics.clipped,w+' '+JSON.stringify(metrics));
 }
 await page.setViewportSize({width:1366,height:900});
 await edit.locator('input[name=company]').fill('CI Firmenname B');
 await edit.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=contacts$/);assert.match(await row.innerText(),/CI Firmenname B/);
 const search=page.locator('.global-search input[name=q]');await search.fill('CI Firmenname B');
 await page.locator('.global-search button[type=submit]').click();
 await page.waitForURL(url=>url.searchParams.get('q')==='CI Firmenname B');
 assert(await row.isVisible());
 await table.getByRole('button',{name:/^Firma/}).click();
 assert.equal(await table.locator('thead th').filter({hasText:'Firma'}).getAttribute('aria-sort'),'ascending');
 // Archived timestamp remains sortable after adding the reference metadata columns.
 await row.getByRole('button',{name:'Archivieren',exact:true}).click();
 await page.locator('dialog[open]').getByRole('button',{name:'Archivieren',exact:true}).click();
 const archive=page.locator('.dn-data-table:has(#server-table-contacts-archived)');
 const archivedRow=archive.locator('tbody tr').filter({hasText:'company-browser@example.invalid'});
 await archivedRow.waitFor();
 const archivedHeader=archive.locator('th').filter({hasText:'Archiviert (UTC)'});
 await archivedHeader.locator('button').click();
 assert.equal(await archivedHeader.getAttribute('aria-sort'),'ascending');
 await archivedHeader.locator('button').click();
 assert.equal(await archivedHeader.getAttribute('aria-sort'),'descending');
 await archivedRow.getByRole('button',{name:'Reaktivieren',exact:true}).click();
 await row.waitFor();
 const response=await page.request.get(base+'?export=contacts');
 assert(response.ok());assert.match(await response.text(),/"?CI Firmenkontakt"?;"?CI Firmenname B"?;company-browser@example.invalid/);
 const historyLink=row.getByRole('link',{name:'Verlauf',exact:true});
 const historyTarget=new URL(await historyLink.getAttribute('href'),page.url());
 // Firefox can finish the click before the document's first visible paint.
 // Require the specific record URL and the persisted company in the real
 // contact panel, rather than an immediate non-waiting visibility probe.
 await Promise.all([page.waitForURL(url=>url.searchParams.get('contact')===historyTarget.searchParams.get('contact'),{waitUntil:'domcontentloaded'}),historyLink.click()]);
 const identity=page.locator('.panel').filter({has:page.getByRole('heading',{name:'Kontaktakte',exact:true})});
 await identity.getByText('CI Firmenname B',{exact:true}).waitFor({state:'visible'});
 assert.equal(await identity.getByText('CI Firmenname B',{exact:true}).innerText(),'CI Firmenname B');
 // Exercise the actual contact data-rights controls; the organization-wide
 // retention engine's destructive operations are covered by isolated PHP tests.
 const contactUrl=page.url(),form=action=>page.locator('form:has(input[name=action][value='+action+'])');
 const hold=form('privacy_hold'),correct=form('privacy_correct'),exp=form('privacy_export_contact');
 const contactId=await hold.locator('input[name=id]').inputValue();
 await hold.locator('input[name=reason]').fill('CI Test der Löschsperre');
 await hold.getByRole('button',{name:'Löschsperre setzen',exact:true}).click();
 await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).waitFor();
 assert.equal(page.url(),contactUrl,'contact hold returns to its contact');
 await correct.locator('input[name=company]').fill('CI Firmenname C');
 await correct.locator('input[name=verified]').check();
 await correct.getByRole('button',{name:'Daten berichtigen',exact:true}).click();
 await page.locator('.notice.error').filter({hasText:'Löschsperre'}).waitFor();
 assert.equal(await correct.locator('input[name=company]').inputValue(),'CI Firmenname C','invalid correction retains form draft');
 await identity.getByText('CI Firmenname B',{exact:true}).waitFor({state:'visible'});assert.equal(await identity.getByText('CI Firmenname B',{exact:true}).innerText(),'CI Firmenname B','stored identity remains unchanged');
 await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).click();
 const confirmation=page.locator('.record-confirm-dialog[open]');
 await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).isVisible());
 await hold.getByRole('button',{name:'Löschsperre aufheben',exact:true}).click();
 await confirmation.locator('button.danger').click();
 await hold.getByRole('button',{name:'Löschsperre setzen',exact:true}).waitFor();
 assert.equal(page.url(),contactUrl);
 await correct.locator('input[name=company]').fill('CI Firmenname C');
 await correct.locator('input[name=verified]').check();
 await correct.getByRole('button',{name:'Daten berichtigen',exact:true}).click();
 await identity.getByText('CI Firmenname C',{exact:true}).waitFor({state:'visible'});
 assert.equal(page.url(),contactUrl);
 await exp.locator('input[name=verified]').check();
 const [file]=await Promise.all([page.waitForEvent('download',{timeout:15000}),exp.getByRole('button',{name:'Datenauszug (JSON)',exact:true}).click()]);
 const data=JSON.parse(await fs.readFile(await file.path(),'utf8'));
 assert.equal(data.contact.company,'CI Firmenname C');assert.equal(data.contact.email,'company-browser@example.invalid');assert.equal(data.contact.first_name,'CI');assert.equal(data.contact.last_name,'Firmenkontakt');assert.equal(data.contact.source,'Manuell');assert.equal(data.contact.notes,'CI Kontaktvermerk');assert.equal(Number(data.contact.owner_user_id),Number(f.admin));
 // Verify server validation independently of required/checkbox constraints.
 const csrf=await exp.locator('input[name=csrf]').inputValue();
 const bad=await page.request.post(contactUrl,{form:{csrf,action:'privacy_export_contact',id:contactId,return_contact:1,verified:0}});
 assert.equal(bad.status(),422);assert.match(await bad.text(),/Identität der betroffenen Person bestätigen/);
 const good=await page.request.get(base+'?page=contacts&contact='+contactId);assert(good.ok());
 await page.goto(base+'?page=contacts&edit=new');await page.locator('#contact-editor-dialog[open]').waitFor();await create.locator('input[name=first_name]').fill('Duplicate');await create.locator('input[name=last_name]').fill('CI');await create.locator('input[name=email]').fill('company-browser@example.invalid');await create.getByRole('button',{name:'Speichern',exact:true}).click();await page.locator('#contact-editor-dialog[open] .notice.error').waitFor();assert.match(await page.locator('#contact-editor-dialog .notice.error').innerText(),/bereits im Kontaktbuch/);assert.equal(await create.locator('input[name=first_name]').inputValue(),'Duplicate');await create.getByRole('link',{name:'Abbrechen',exact:true}).click();await row.waitFor();assert.equal(await row.count(),1);
});
await check('Privacy rules: persisted manual policy, preview and no implicit erasure',async()=>{
 await page.goto(base+'?page=privacy');
 const form=page.locator('form:has(input[name=action][value=privacy_save])');
 await form.waitFor();
 const previous=await form.evaluate(e=>Object.fromEntries([...e.querySelectorAll('input[name^=days_],select[name=automatic]')].map(n=>[n.name,n.value])));
 assert.equal(Object.keys(previous).length,9);
 // Manual preview only: never enable automated removal in this shared fixture.
 await form.locator('select[name=automatic]').selectOption('0');
 await form.locator('input[name=days_contacts]').fill('30');
 await form.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert.equal(await form.locator('input[name=days_contacts]').inputValue(),previous.days_contacts);
 await form.locator('input[name=days_contacts]').fill('30');await form.locator('select[name=automatic]').selectOption('0');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Regeln speichern',exact:true}).click()]);
 assert.equal(await form.locator('input[name=days_contacts]').inputValue(),'30');
 assert.equal(await form.locator('select[name=automatic]').inputValue(),'0');
 const preview=page.locator('.panel').filter({has:page.getByRole('heading',{name:'Vorschau der nächsten Bereinigung',exact:true})});
 assert.equal(await preview.locator('tbody tr').count(),9);
 assert(await preview.getByText(/Nur Vorschau; keine Daten geändert/).isVisible());
 for(const [w,h] of [[1920,1080],[390,844],[320,760]]){
  await page.setViewportSize({width:w,height:h});
  assert(await form.evaluate(e=>{const r=e.getBoundingClientRect();return document.documentElement.scrollWidth<=innerWidth+2&&[...e.querySelectorAll('input:not([type=hidden]),select,button')].every(n=>{const b=n.getBoundingClientRect();return b.left>=r.left-1&&b.right<=r.right+1;});}),'privacy form controls remain inside the form at '+w);
  await page.screenshot({path:'/tmp/sm-r0856-browser/privacy-policy-'+w+'.png',fullPage:true,animations:'disabled'});
 }
 await page.setViewportSize({width:1366,height:900});
 for(const [name,value] of Object.entries(previous))if(name==='automatic')await form.locator('select[name=automatic]').selectOption(value);else await form.locator('input[name='+name+']').fill(value);
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Regeln speichern',exact:true}).click()]);
 assert.deepEqual(await form.evaluate(e=>Object.fromEntries([...e.querySelectorAll('input[name^=days_],select[name=automatic]')].map(n=>[n.name,n.value]))),previous);
});
await check('User management: own and other accounts, identity, roles, images, profile and Graph context',async()=>{
 await page.goto(base+'?page=users');
 const self=page.locator('tbody tr').filter({hasText:'webadmin@example.invalid'});
 await self.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 assert.match(page.url(),new RegExp('page=users&edit='+f.admin));
 const own=page.locator('form:has(input[name=action][value=user_identity])');
 await own.locator('input[name=name]').fill('CI Eigenes Konto');
 await own.getByRole('button',{name:'Speichern',exact:true}).click();
 assert.equal(await own.locator('input[name=name]').inputValue(),'CI Eigenes Konto');
 assert.equal(await page.locator('form:has(input[name=action][value=user_roles])').count(),0);
 assert.equal(await page.locator('form:has(input[name=action][value=graph_save])').count(),0);
 await page.locator('#graph-assignment').getByRole('link',{name:'+ Verbindung anlegen'}).click();
 assert.equal(await page.locator('form:has(input[name=action][value=graph_save]) input[name=return_advisor]').inputValue(),String(f.admin));
 assert.equal(await page.locator('select[name=graph_connection]').count(),0);
 await page.locator('#graph-edit').getByRole('link',{name:'Abbrechen'}).click();
 assert.equal(await page.locator('#graph-edit').count(),0);
 await Promise.all([page.waitForURL(/page=account&section=profile/),page.locator('nav a[href="?page=account&section=profile"]').click()]);
 await page.locator('input[name=old]').waitFor({state:'visible'});
 assert.equal(await page.locator('form:has(input[name=action][value=personal_name]) input[name=name]').inputValue(),'CI Eigenes Konto');
 assert.equal(await page.locator('.master-profile-grid').count(),2);
 assert.equal(await page.locator('.master-profile-grid form form').count(),0,'no nested image/identity/profile forms');
 assert.equal(await page.locator('.master-profile-grid').first().locator('input[type=file]').count(),1,'one private image with identity');
 assert.equal(await page.locator('.master-profile-grid').last().locator('input[type=file]').count(),1,'one public image with public profile');
 await page.goto(base+'?page=users');await page.getByRole('link',{name:'+ Benutzer anlegen'}).click();
 const create=page.locator('form:has(input[name=action][value=user_create])');
 await create.locator('input[name=name]').fill('CI Benutzer neu');
 await create.locator('input[name=email]').fill('browser-crud@example.invalid');
 await create.locator('select[name=role]').selectOption('advisor');
 await create.locator('input[name=password]').fill('kurz');
 assert.match(await create.locator('[data-password-error]').innerText(),/14–72/);
 await create.locator('input[name=password]').fill('CI-browser-password-123!');
 await create.locator('input[name=confirm_password]').fill('CI-browser-password-123!');
 await create.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=users&edit=\d+/);
 const id=await page.locator('form:has(input[name=action][value=user_identity]) input[name=id]').inputValue();
 const identity=page.locator('form:has(input[name=action][value=user_identity])');
 await identity.locator('input[name=name]').fill('CI Benutzer geändert');
 await identity.getByRole('button',{name:'Speichern',exact:true}).click();
 const roles=page.locator('form:has(input[name=action][value=user_roles])');
 await roles.locator('input[value=viewer]').check();await roles.getByRole('button',{name:'Rollen speichern'}).click();
 assert.equal(await roles.locator('input[value=advisor]').isChecked(),true);
 assert.equal(await roles.locator('input[value=viewer]').isChecked(),true);
 const profile=page.locator('form:has(input[name=action][value=profile_user])');
 await profile.locator('input[name=name]').fill('CI Öffentlich');
 await profile.locator('input[name=function]').fill('Trainer');
 await profile.locator('input[name=company]').fill('CI Partnerunternehmen');
 await profile.locator('input[name=website]').fill('https://ci-advisor.example.invalid/');
 await profile.locator('select[name=show_contact]').selectOption('0');
 await profile.getByRole('button',{name:'Speichern',exact:true}).click();
 assert.equal(await profile.locator('input[name=name]').inputValue(),'CI Öffentlich');
 assert.equal(await profile.locator('input[name=company]').inputValue(),'CI Partnerunternehmen');
 assert.equal(await profile.locator('input[name=website]').inputValue(),'https://ci-advisor.example.invalid/');
 assert.equal(await profile.locator('select[name=show_contact]').inputValue(),'0');
 await page.locator('#graph-assignment').getByRole('link',{name:'+ Verbindung anlegen'}).click();
 const graph=page.locator('form:has(input[name=action][value=graph_save])');
 assert.equal(await graph.locator('input[name=return_advisor]').inputValue(),id);
 assert.equal(await graph.locator('input[name=return_page]').inputValue(),'users');
 assert.equal(await graph.locator('input[name="mailboxes['+id+']"]').count(),1);
 assert.equal(await graph.locator('input[name=client_secret]').inputValue(),'');
 // Reject a malformed configuration locally; never send a live Microsoft request.
 await graph.locator('input[name=connection_name]').fill('CI invalid connection');
 await graph.locator('input[name=tenant_id]').fill('invalid-tenant');
 await graph.locator('input[name=client_id]').fill('invalid-client');
 await graph.locator('input[name=client_secret]').fill('test-secret-not-to-be-displayed');
 await graph.locator('input[name="mailboxes['+id+']"]').fill('browser-crud@example.invalid');
 await graph.locator('input[name=confirm]').check();
 await graph.getByRole('button',{name:'Verbindung prüfen und speichern'}).click();
 assert.equal(await graph.locator('input[name=return_advisor]').inputValue(),id);
 assert.equal(await graph.locator('input[name=client_secret]').inputValue(),'');
 assert.equal(await page.getByText('test-secret-not-to-be-displayed',{exact:true}).count(),0);

 const pic=page.locator('form.image-upload-form:has(input[name=kind][value=internal_avatar])');
 const bytes=Buffer.from((await fs.readFile('tests/reference_logo.webp.b64','utf8')).trim(),'base64');
 const imageCard=page.locator('.dn-upload-card:has(form input[name=kind][value=internal_avatar])');
 await pic.locator('input[type=file]').setInputFiles({name:'bad.txt',mimeType:'text/plain',buffer:Buffer.from('not an image')});
 assert.equal(await pic.locator('input[type=file]').evaluate(e=>e.validity.valid),false);
 assert.match(await pic.locator('.image-upload-status').innerText(),/PNG, JPEG oder WebP/);
 const [chooser]=await Promise.all([page.waitForEvent('filechooser',{timeout:15000}),pic.getByRole('button',{name:'Datei auswählen',exact:true}).click()]);
 await chooser.setFiles({name:'portrait.webp',mimeType:'image/webp',buffer:bytes});
 await imageCard.locator('canvas.local-image-preview').waitFor({state:'visible'});
 assert.match(await pic.locator('.image-upload-status').innerText(),/portrait.webp/);
 await pic.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert.equal(await pic.locator('input[type=file]').evaluate(e=>e.files.length),0);
 assert.equal(await imageCard.locator('canvas.local-image-preview').isVisible(),false);
 // Drop a real file into the same native upload control. No server save until submit.
 await imageCard.evaluate((card,data)=>{const transfer=new DataTransfer();transfer.items.add(new File([Uint8Array.from(data)],'portrait.webp',{type:'image/webp'}));card.dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:transfer}));},Array.from(bytes));
 await imageCard.locator('canvas.local-image-preview').waitFor({state:'visible'});
 assert.equal(await pic.locator('input[type=file]').evaluate(e=>e.files.length),1);
 await pic.getByRole('button',{name:'Bild speichern'}).click();
 await pic.getByRole('button',{name:'Bild entfernen'}).waitFor();
 assert(await page.locator('.image-control:has(form input[name=kind][value=internal_avatar]) img.preview-image').evaluate(e=>e.complete&&e.naturalWidth>0));
 await page.goto(base+'?page=users');
 const avatarRow=page.locator('tbody tr').filter({hasText:'browser-crud@example.invalid'});
 const avatar=avatarRow.locator('.dn-usercell .dn-mini-avatar img');
 await avatar.waitFor({state:'visible'});
 assert.match(await avatar.getAttribute('src'),/image=internal_avatar/);
 await avatar.evaluate(img=>img.decode());
 assert(await avatar.evaluate(img=>img.naturalWidth>0));
 assert.equal(await avatarRow.locator('.dn-usercell').innerText(),'CI Benutzer geändert');
 await avatarRow.getByRole('link',{name:'Bearbeiten'}).click();
 await pic.getByRole('button',{name:'Bild entfernen'}).click();
 await page.locator('.record-confirm-dialog .danger').click();
 await pic.getByRole('button',{name:'Bild entfernen'}).waitFor({state:'detached'});
 await page.goto(base+'?page=users');
 const row=page.locator('tbody tr').filter({hasText:'browser-crud@example.invalid'});
 assert.match(await row.innerText(),/CI Benutzer geändert/);
 assert.match(await row.innerText(),/Berater/);
 // Immutable R08.61 initials(u) uses the first two words, not first and last.
 assert.equal(await row.locator('.dn-mini-avatar').getAttribute('data-initials'),'CB');
 assert.equal(await row.locator('.dn-mini-avatar img').count(),0);
 assert.equal(await row.locator('.dn-usercell').innerText(),'CI Benutzer geändert');
 const other=await browser.newPage();
 await other.goto(base);await other.locator('input[name=email]').fill('browser-crud@example.invalid');await other.locator('input[name=password]').fill('CI-browser-password-123!');await other.locator('form:has(input[name=action][value=login]) button.save').click();
 await other.locator('.app-shell').waitFor();
 assert.equal((await other.goto(base+'?page=users&edit='+f.admin)).status(),403);
 await other.goto(base+'?page=account&section=profile');
 assert.equal(await other.locator('form:has(input[name=action][value=personal_name]) input[name=name]').inputValue(),'CI Benutzer geändert');
 await other.close();
 await row.getByRole('button',{name:'Deaktivieren',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();
 await row.getByRole('button',{name:'Aktivieren',exact:true}).waitFor();
 await row.getByRole('link',{name:'Bearbeiten'}).click();
 await page.locator('form:has(input[name=action][value=profile_user])').waitFor({state:'visible'});
 assert(await page.getByText('Zur Postfachzuordnung das Benutzerkonto zuerst aktivieren.').isVisible());
 await page.goto(base+'?page=users');await row.getByRole('button',{name:'Aktivieren',exact:true}).click();
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
});
await check('Color profiles: editable presets, new, change, activate and confirmed deletion',async()=>{
 console.log('STAGE color profiles: open list at desktop width');
 await page.setViewportSize({width:1920,height:1080});
 await page.goto(base+'?page=portal_design');
 const preset=page.locator('tbody tr').filter({hasText:'netstyle Blau'});
 assert.equal(await preset.locator('.profile-list-swatches i').count(),4);
 assert.equal(await preset.locator('.profile-list-swatches i').nth(1).evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(23, 105, 210)');
 assert(await preset.getByRole('link',{name:'Bearbeiten'}).isVisible());
 await page.getByRole('link',{name:'+ Farbprofil anlegen'}).click();
 await page.waitForLoadState('load');
 const form=page.locator('.portal-profile-form');await form.waitFor();

 // The actual editor is exercised at each viewport. A separate read-only
 // browser context avoids resizing a freshly navigated document while its
 // color-picker controls are being initialized. All widths, all original
 // assertions and the subsequent real CRUD/transfer actions are retained.
 const editorState=await page.context().storageState();
 for(const width of [1920,390,320]){
   console.log('STAGE color profiles: actual editor geometry '+width);
   const measurementPage=width===1920?page:await openPage(editorState,{width,height:844});
   try{
   if(width!==1920)await measurementPage.goto(page.url(),{waitUntil:'load'});
   const geometry=await measurementPage.locator('.portal-profile-form').evaluate(e=>{
     const box=n=>{const r=n.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom};};
     const name=e.querySelector('[name=profile_name]'),save=e.querySelector('button[value=profile]'),file=e.querySelector('[data-profile-import]'),exporter=e.querySelector('[data-profile-export]');
     return {name:box(name),save:box(save),file:box(file),exporter:box(exporter),nameRow:box(name.closest('.branding-profile-name-row')),transfer:box(file.closest('.branding-profile-transfer')),statusHidden:getComputedStyle(e.querySelector('[data-profile-result]')).display==='none'};
   });
   assert(geometry.statusHidden,'empty status must not create vertical whitespace');
   for(const [field,button,row] of [['name','save','nameRow'],['file','exporter','transfer']]){
     assert(geometry[field].left>=geometry[row].left-1&&geometry[button].right<=geometry[row].right+1,'all profile controls inside their own row');
     if(width===1920){assert(Math.abs(geometry[field].bottom-geometry[button].bottom)<=1,'desktop field and action bottom alignment');assert(geometry[button].left>=geometry[field].right,'desktop field and action on same row');}
     else assert(geometry[button].top>=geometry[field].bottom-1,'mobile action follows its input without overlap');
   }
   }finally{if(measurementPage!==page)await measurementPage.close();}
 }
 console.log('STAGE color profiles: real profile JSON download');
 assert(await form.locator('a[href="?page=portal_design"]').evaluate(e=>e.classList.contains('secondary-button')),'cancel is a secondary action');
 // Real JSON download, valid import, invalid import and restoration of the
 // original form values before saving the independent profile.
 const [jsonDownload]=await Promise.all([page.waitForEvent('download',{timeout:15000}),form.locator('[data-profile-export]').click()]);
 assert.equal(jsonDownload.suggestedFilename(),'netstyle-farbprofil.json');
 const exported=JSON.parse(await fs.readFile(await jsonDownload.path(),'utf8'));
 console.log('STAGE color profiles: valid and invalid file import');
 assert.equal(exported.format,'sprechstunden-manager/portal-palette/v1');
 const color=form.locator('input[name=portal_light_primary]'),originalColor=await color.inputValue();
 const candidate=structuredClone(exported);candidate.values.portal_light_primary='#234567';
 const importInput=form.locator('[data-profile-import]');
 async function importProfile(doc){await importInput.setInputFiles({name:'profil.json',mimeType:'application/json',buffer:Buffer.from(JSON.stringify(doc))});}
 await importProfile(candidate);await form.locator('[data-profile-result]').filter({hasText:'Profil geladen'}).waitFor();
 assert.equal(await color.inputValue(),'#234567');
 await importProfile({format:'invalid'});await form.locator('[data-profile-result]').filter({hasText:'Ungültiges Profilformat'}).waitFor();
 assert.equal(await color.inputValue(),'#234567','invalid import leaves current values unchanged');
 await importProfile(exported);await form.locator('[data-profile-result]').filter({hasText:'Profil geladen'}).waitFor();assert.equal(await color.inputValue(),originalColor);
 console.log('STAGE color profiles: save, edit, activate and remove');
 await form.locator('input[name=profile_name]').fill('CI Browser Palette');
 await form.getByRole('button',{name:'Farbprofil speichern',exact:true}).click();
 const row=page.locator('tbody tr').filter({hasText:'CI Browser Palette'});
 await row.getByRole('link',{name:'Bearbeiten'}).click();
 await form.locator('input[name=portal_light_primary]+button.sm-color-trigger').click();
 await page.locator('.sm-picker .cp-palette button[aria-label="#9254d4"]').click();
 await page.locator('.sm-picker').getByRole('button',{name:'Farbe übernehmen'}).click();
 await form.getByRole('button',{name:'Farbprofil speichern',exact:true}).click();
 await row.getByRole('link',{name:'Bearbeiten'}).click();
 assert.equal(await form.locator('input[name=portal_light_primary]').inputValue(),'#9254d4');
 await page.goto(base+'?page=portal_design');await row.getByRole('button',{name:'Übernehmen'}).click();
 await row.getByRole('button',{name:'Löschen',exact:true}).click();
 await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
 await page.goto(base+'?page=portal_design&edit=active');assert.equal(await form.locator('input[name=portal_light_primary]').inputValue(),'#9254d4');
 await page.goto(base+'?page=portal_design');await preset.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await preset.waitFor({state:'detached'});
 await page.reload();assert.equal(await preset.count(),0);
});
await check('Module deletion, cancellation, catalog and reactivation',async()=>{
 await page.goto(base+'?page=modules');const row=page.locator('tbody tr').filter({hasText:'Auswertungen'});
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());
 await row.getByRole('button',{name:'Löschen',exact:true}).click();assert(await page.locator('.record-confirm-dialog').getByText(/Fach- und Konfigurationsdaten/).isVisible());await page.locator('.record-confirm-dialog .danger').click();await row.waitFor({state:'detached'});
 assert.equal((await page.goto(base+'?page=reports')).status(),200);
 assert(await page.getByRole('button',{name:'Auswertungen hinzufügen'}).isVisible());
 await page.goto(base+'?page=modules');await page.getByRole('link',{name:'+ Modul hinzufügen'}).click();await row.getByRole('button',{name:'Hinzufügen'}).click();await row.getByText('Inaktiv',{exact:true}).first().waitFor();
 await page.goto(base+'?page=reports');await page.getByRole('button',{name:'Auswertungen aktivieren'}).click();await page.locator('.report-tabs').waitFor();assert.match(page.url(),/page=reports/);
});
await check('Advisor invalid password stays on separate form; create, edit, publish, disable, enable, delete',async()=>{
 await page.goto(base+'?page=profiles');
 assert.equal(await page.locator('.table-scroll tbody tr').count(),11);
 await page.getByRole('link',{name:'+ Berater anlegen'}).click();
 const d=page.locator('#advisor-create');
 await d.locator('[name=name]').fill('CI Browser Trainer');
 await d.locator('[name=function]').fill('Trainer');
 await d.locator('[name=email]').fill('browser-trainer@example.invalid');
 await d.locator('[name=company]').fill('CI Testunternehmen');
 await d.locator('[name=phone]').fill('+49 123 456');
 await d.locator('[name=public_email]').fill('public-trainer@example.invalid');
 await d.locator('[name=website]').fill('https://example.invalid/trainer');
 await d.locator('[name=bio]').fill('CI Kurzprofil');
 await d.locator('[name=show_contact]').selectOption('0');
 assert.equal(await d.locator('[name=active]').inputValue(),'1');
 assert.equal(await d.locator('[name=published]').inputValue(),'0');
 assert.deepEqual(await d.locator('form>.actions :is(button,a)').allTextContents(),['Abbrechen','Speichern']);
 await d.locator('[name=password]').fill('kurz');
 await d.locator('[name=confirm_password]').fill('kurz');
 assert(await d.locator('[data-password-error]').isVisible());
 assert(!(await d.locator('[name=password]').evaluate(e=>e.validity.valid)));
 await d.locator('[name=password]').fill('CI-Browser-trainer-password-123!');
 await d.locator('[name=confirm_password]').fill('CI-Browser-trainer-password-123!');
 // Force a real server validation error (the browser accepts http URLs);
 // all non-secret fields are retained and no password is reflected.
 await d.locator('[name=website]').fill('http://example.invalid/trainer');
 await d.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.locator('main .notice.error').waitFor();
 assert.equal(await d.locator('[name=company]').inputValue(),'CI Testunternehmen');
 assert.equal(await d.locator('[name=public_email]').inputValue(),'public-trainer@example.invalid');
 assert.equal(await d.locator('[name=website]').inputValue(),'http://example.invalid/trainer');
 assert.equal(await d.locator('[name=password]').inputValue(),'');
 assert.equal(await d.locator('[name=confirm_password]').inputValue(),'');
 await d.locator('[name=website]').fill('https://example.invalid/trainer');
 const imageBytes=Buffer.from((await fs.readFile('tests/reference_logo.webp.b64','utf8')).trim(),'base64');
 const internal=d.locator('[data-image-kind=internal_avatar]'),external=d.locator('[data-image-kind=public_avatar]');
 const csrf=await d.locator('input[name=csrf]').inputValue();
 const failedUpload=await page.request.post(base,{multipart:{csrf,action:'advisor_create',name:'CI Invalid Image',email:'invalid-image@example.invalid',password:'CI-Invalid-image-password-123!',confirm_password:'CI-Invalid-image-password-123!',role:'advisor',internal_avatar_file:{name:'valid.webp',mimeType:'image/webp',buffer:imageBytes},public_avatar_file:{name:'invalid.webp',mimeType:'image/webp',buffer:Buffer.from('invalid image bytes')}}});
 assert.equal(failedUpload.status(),422);
 assert(!((await failedUpload.text()).includes('CI-Invalid-image-password-123!')));
 const before=await page.request.get(base+'?page=profiles');assert(!((await before.text()).includes('invalid-image@example.invalid')));
 await internal.locator('input[type=file]').setInputFiles({name:'profile.webp',mimeType:'image/webp',buffer:imageBytes});
 await internal.locator('canvas:not([hidden])').waitFor();
 await internal.getByRole('button',{name:'Entfernen',exact:true}).click();
 assert.equal(await internal.locator('input[type=file]').evaluate(e=>e.files.length),0);
 // A source exceeding the existing server pixel cap and PHP request
 // budget is optimized locally. Keep transparency and submit both real
 // files together rather than bypassing the server upload restrictions.
 const original=await internal.locator('input[type=file]').evaluate(async input=>{
  const c=document.createElement('canvas');c.width=2600;c.height=1900;
  const ctx=c.getContext('2d'),im=ctx.createImageData(c.width,c.height);
  let state=1337;for(let i=0;i<im.data.length;i+=4){state=(Math.imul(state,1664525)+1013904223)>>>0;im.data[i]=state>>>24;im.data[i+1]=state>>>16;im.data[i+2]=state>>>8;im.data[i+3]=(i/4%c.width<250&&Math.floor(i/4/c.width)<250)?0:255;}
  ctx.putImageData(im,0,0);const blob=await new Promise(resolve=>c.toBlob(resolve,'image/png'));
  const transfer=new DataTransfer();transfer.items.add(new File([blob],'grosses-profilbild.png',{type:'image/png'}));input.files=transfer.files;input.dispatchEvent(new Event('change',{bubbles:true}));return {size:blob.size,w:c.width,h:c.height};
 });
 assert(original.w*original.h>4000000&&original.size<20*1024*1024);
 await internal.locator('canvas:not([hidden])').waitFor();
 const optimized=await internal.locator('input[type=file]').evaluate(async input=>{const file=input.files[0],bm=await createImageBitmap(file),c=document.createElement('canvas');c.width=bm.width;c.height=bm.height;const ctx=c.getContext('2d');ctx.drawImage(bm,0,0);const out={size:file.size,w:bm.width,h:bm.height,alpha:ctx.getImageData(0,0,1,1).data[3],budget:Number(input.closest('[data-image-upload-limit]').dataset.imageUploadLimit),valid:input.validity.valid};bm.close();return out;});
 assert(optimized.size<=optimized.budget&&optimized.size<original.size&&optimized.w<=768&&optimized.h<=768&&optimized.alpha===0&&optimized.valid,'large source optimized within transfer budget with transparency');
 assert.match(await internal.locator('.image-upload-status').innerText(),/für Upload optimiert/);
 await external.locator('input[type=file]').setInputFiles({name:'avatar.webp',mimeType:'image/webp',buffer:imageBytes});
 await external.locator('canvas:not([hidden])').waitFor();
 await d.locator('[name=password]').fill('CI-Browser-trainer-password-123!');
 await d.locator('[name=confirm_password]').fill('CI-Browser-trainer-password-123!');
 await d.locator('[name=configure_graph]').selectOption('1');
 await d.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.locator('#graph-assignment').waitFor();
 assert.match(page.url(),/page=profiles&advisor=\d+#graph-assignment/);
 await page.goto(base+'?page=profiles');
 const row=page.locator('tbody tr').filter({hasText:'browser-trainer@example.invalid'});
 await row.waitFor();assert.equal(await page.locator('.table-scroll tbody tr').count(),12);
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 const imageUrls=[];
 for(const kind of ['internal_avatar','public_avatar']){
  const img=page.locator('[data-image-kind='+kind+'] img.preview-image');await img.waitFor();
  const imageUrl=new URL(await img.getAttribute('src'),page.url()).href;imageUrls.push(imageUrl);
  const response=await page.request.get(imageUrl);
  assert.equal(response.status(),200);assert.match(response.headers()['content-type'],/image\/png/);
 }
 const edit=page.locator('form:has(input[name=action][value=profile])');
 for(const [name,value] of [['company','CI Testunternehmen'],['phone','+49 123 456'],['email','public-trainer@example.invalid'],['website','https://example.invalid/trainer'],['bio','CI Kurzprofil'],['show_contact','0']])assert.equal(await edit.locator('[name='+name+']').inputValue(),value,'saved advisor '+name);
 assert.deepEqual(await edit.locator('.actions :is(button,a)').allTextContents(),['Abbrechen','Speichern']);
 await edit.locator('[name=function]').fill('Coach');
 assert.equal(await edit.locator('select[name=published]').inputValue(),'0');
 await edit.locator('select[name=published]').selectOption('1');
 await edit.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.goto(base+'?page=profiles');
 assert(await row.getByText('Coach',{exact:true}).isVisible());
 assert(await row.getByText('Veröffentlicht',{exact:true}).isVisible());
 assert.deepEqual(await row.locator('td.action-cell :is(a,button)').allTextContents(),['Bearbeiten','Löschen'],'master overview has only edit and delete');
 const actionPanel=page.locator('#profile-actions');
 for(const [action,title,start,end,destructive] of [['Zurückziehen','Beraterprofil zurückziehen','Veröffentlicht','Entwurf',true],['Veröffentlichen','Beraterprofil veröffentlichen','Entwurf','Veröffentlicht',false]]){
  await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
  const trigger=actionPanel.getByRole('button',{name:action,exact:true});await trigger.click();
  const confirmation=page.locator('dialog.record-confirm-dialog[open]');
  assert.equal(await confirmation.locator('h2').innerText(),title);
  assert.equal(await confirmation.locator('.record-confirm-name').innerText(),'CI Browser Trainer');
  assert.equal(await confirmation.evaluate(e=>e.classList.contains('is-destructive')),destructive);
  await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
  assert.equal(await page.locator('form:has(input[name=action][value=profile]) select[name=published]').inputValue(),start==='Veröffentlicht'?'1':'0');
  assert(await trigger.evaluate(e=>e===document.activeElement));
  await trigger.click();await confirmation.locator('button.danger').click();await row.getByText(end,{exact:true}).waitFor();
 }
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 await actionPanel.getByRole('button',{name:'Deaktivieren',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();
 await row.getByText('Inaktiv',{exact:true}).waitFor();
 await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 await page.locator('form:has(input[name=action][value=profile_user])').waitFor();
 assert.equal(await page.locator('form:has(input[name=action][value=user_identity]) input[name=name]').inputValue(),'CI Browser Trainer');
 assert.equal(await page.locator('form:has(input[name=action][value=profile_user]) input[name=company]').inputValue(),'CI Testunternehmen');
 await page.locator('form:has(input[name=action][value=user_active])').getByRole('button',{name:'Aktivieren',exact:true}).click();
 await page.goto(base+'?page=profiles');
 await row.getByText('Aktiv',{exact:true}).waitFor();
 await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .cancel').click();assert(await row.isVisible());await row.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();
 await row.waitFor({state:'detached'});
 assert.equal(await page.locator('.table-scroll tbody tr').count(),11);
 for(const url of imageUrls)assert((await page.request.get(url)).status()>=400,'deleted advisor image no longer accessible');
});
await check('Every management entry is a table, dedicated editors and actual type/topic CRUD',async()=>{
 for(const [route,action] of [['types','type_create'],['topics','topic_create'],['profiles','advisor_create'],['users','user_create'],['landing','landing_save'],['contacts','contact_create'],['bookings','slot_create'],['hours','hours_add'],['absences','block_add'],['organization_calendar','block_add'],['my_hours','hours_add'],['my_absences','block_add'],['integrations','graph_save'],['theme','theme_save'],['portal_design','portal_design_save']]){
  await page.goto(base+'?page='+route);
  if(await page.locator('.app-shell nav a[href="?page='+route+'"]').count()===0)continue;
  await page.locator('.workspace .table-scroll').first().waitFor();
  assert.equal(await page.locator(route==='portal_design'?'.portal-profile-form':'main form:has(input[name=action][value='+action+'])').count(),0,route+' entry exposes editor');
 }
 for(const [route,label,action,name] of [['types','+ Sprechstundentyp anlegen','type','CI Browser Typ R0857'],['topics','+ Thema anlegen','topic','CI Browser Thema R0857']]){
  await page.goto(base+'?page='+route);
  await page.getByRole('link',{name:label,exact:true}).click();
  const form=page.locator('form:has(input[name=action][value='+action+'_create])');
  if(route==='topics')await page.locator('#topic-editor-dialog[open]').waitFor();else assert.equal(await page.locator('main .table-scroll').count(),0);
  await form.locator('[name=name]').fill(name);
  if(route==='types'){
   assert.deepEqual(await form.locator('fieldset').first().locator('input:not([type=hidden]),select,textarea').evaluateAll(es=>es.map(e=>e.name)),['name','duration','active','description']);
   assert.equal(await form.locator('[name=duration]').inputValue(),'60');
   assert.deepEqual(await form.locator(':scope > .actions > :is(button,a)').allTextContents(),['Abbrechen','Speichern']);
   await form.locator('[name=duration]').fill('45');await form.locator('[name=description]').fill('CI Standardbeschreibung');await form.locator('[name=weekday]').selectOption('1');await form.locator('[name=default_advisor]').selectOption(String(f.admin));await form.locator('[name=default_start]').fill('11:30');await form.locator('[name=default_end]').fill('12:15');
  }
  else {await form.locator('[name=default_advisor]').selectOption(String(f.admin));await form.locator('[name=reminder]').selectOption('30');}
  await form.getByRole('button',{name:'Speichern',exact:true}).click();
  const row=page.locator('tbody tr').filter({hasText:name});await row.waitFor();
  if(route==='types'){
   assert.deepEqual(await page.locator('thead th').allTextContents().then(xs=>xs.map(x=>x.replace(/[↕↑↓]/g,'').trim())),['Sprechstundentyp','Dauer (Min.)','Status','Aktionen']);
   assert.equal((await row.locator('td').nth(1).innerText()).trim(),'45');
   assert.deepEqual(await row.locator('td.action-cell :is(a,button)').allTextContents(),['Bearbeiten','Deaktivieren','Löschen']);
   await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
   const duplicate=page.locator('form:has(input[name=action][value=offer_duplicate])');
   await duplicate.locator('[name=name]').fill('CI Typkopie R0857');await duplicate.getByRole('button',{name:'Duplizieren',exact:true}).click();
   await page.goto(base+'?page=types');
   const copied=page.locator('tbody tr').filter({hasText:'CI Typkopie R0857'});
   assert.equal((await copied.locator('td').nth(1).innerText()).trim(),'45');
   await copied.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await copied.waitFor({state:'detached'});
   await page.goto(base+'?page=sessions&edit=new');const plan=page.locator('#session-plan-dialog[open]');await plan.waitFor();
   const type=plan.locator('[name=type]'),value=await type.locator('option').filter({hasText:name}).getAttribute('value');
   await type.selectOption(value);
   assert.equal(await plan.locator('[name=open_host]').inputValue(),String(f.admin));
   assert.equal(await plan.locator('[name=open_start]').inputValue(),'11:30');assert.equal(await plan.locator('[name=open_end]').inputValue(),'12:15');
   const starting=await plan.locator('[name=open_first]').inputValue();assert.equal(new Date(starting+'T00:00:00Z').getUTCDay(),1);
   await plan.locator('[name=open_start]').fill('11:45');await type.selectOption(String(f.type));await type.selectOption(value);assert.equal(await plan.locator('[name=open_start]').inputValue(),'11:45');
   await page.goto(base+'?page=types');await row.waitFor();
  }
  if(route==='topics'){
   assert.match(await row.innerText(),/Markus Wacker/);assert.match(await row.innerText(),/30 Minuten vorher/);
   assert.equal(await page.locator('main .table-scroll').count(),1,'topic overview contains only its own table');
   assert.deepEqual(await row.locator('td.action-cell :is(a,button)').allTextContents(),['Bearbeiten','Löschen']);
   await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
   const topicDialog=page.locator('#topic-editor-dialog[open]');await topicDialog.waitFor();
   await topicDialog.locator('.topic-related-settings summary').click();
   await topicDialog.getByRole('link',{name:'Zuordnungen verwalten',exact:true}).click();
   const assignment=page.locator('form:has(input[name=action][value=topic_link])');
   await assignment.locator('select[name=type]').selectOption(String(f.type));
   await assignment.getByRole('button',{name:'Zuordnen',exact:true}).click();
   const assigned=page.locator('tbody tr').filter({has:page.locator('input[name=type][value="'+f.type+'"]')});
   await assigned.waitFor();
   const assignmentURL=page.url();
   await page.goto(base+'?page=topics');await row.waitFor();
   await row.getByRole('button',{name:'Löschen',exact:true}).click();
   const blocked=page.locator('.record-confirm-dialog[open]');await blocked.waitFor();
   assert.equal(await blocked.locator('button.danger').count(),0,'linked topic cannot be destructively confirmed');
   assert.match(await blocked.locator('#record-confirm-message').innerText(),/Zuordnungen entfernen oder das Thema archivieren/);
   await blocked.locator('footer .cancel').click();assert(await row.isVisible());
   await page.goto(assignmentURL);await assigned.waitFor();await assigned.getByRole('button',{name:'Entfernen',exact:true}).click();
   await page.locator('.record-confirm-dialog .danger').click();await assigned.waitFor({state:'detached'});
   await page.getByRole('link',{name:'‹ Zurück zum Beratungsthema'}).click();await topicDialog.waitFor();
   assert(await topicDialog.locator('.topic-related-settings').evaluate(e=>e.open));
   await topicDialog.getByRole('button',{name:'Archivieren',exact:true}).click();
   await page.locator('.record-confirm-dialog .danger').click();await topicDialog.getByRole('button',{name:'Aktivieren',exact:true}).waitFor();
   await topicDialog.getByRole('button',{name:'Aktivieren',exact:true}).click();await topicDialog.getByRole('button',{name:'Archivieren',exact:true}).waitFor();
   await page.goto(base+'?page=bookings&edit=plan');const plan=page.locator('#booking-plan-dialog[open]');await plan.waitFor();
   const topic=plan.locator('[name=topic]');const value=await topic.locator('option').filter({hasText:name}).getAttribute('value');
   const other=await plan.locator('[name=advisor] option').evaluateAll((xs,admin)=>xs.find(x=>x.value!==admin)?.value,String(f.admin));
   assert(other);await plan.locator('[name=advisor]').selectOption(other);await topic.selectOption(value);
   assert.equal(await plan.locator('[name=advisor]').inputValue(),String(f.admin));assert.match(await plan.locator('[name=reminder] option[value=default]').innerText(),/30 Min/);
   await plan.locator('[name=advisor]').selectOption(other);assert.equal(await plan.locator('[name=advisor]').inputValue(),other);
   await page.goto(base+'?page=topics');await row.waitFor();
  }
  await row.getByRole('link',{name:'Bearbeiten',exact:true}).click();
  const edit=page.locator('form:has(input[name=action][value='+action+'_update])');
  await edit.locator('[name=name]').fill(name+' geändert');
  if(route==='types'){assert.equal(await edit.locator('[name=description]').inputValue(),'CI Standardbeschreibung');assert.equal(await edit.locator('[name=weekday]').inputValue(),'1');assert.equal(await edit.locator('[name=default_start]').inputValue(),'11:30');await edit.locator('[name=active]').selectOption('0');}
  if(route==='topics'){assert.equal(await edit.locator('[name=default_advisor]').inputValue(),String(f.admin));assert.equal(await edit.locator('[name=reminder]').inputValue(),'30');await edit.locator('[name=reminder]').selectOption('0');}
  await edit.getByRole('button',{name:'Speichern',exact:true}).click();
  const changed=page.locator('tbody tr').filter({hasText:name+' geändert'});
  await changed.getByRole('button',{name:'Löschen',exact:true}).click();
  assert(await page.locator('.record-confirm-dialog').isVisible());
  assert.equal(await page.locator('.record-confirm-dialog h2').innerText(),route==='types'?'Sprechstundentyp löschen':'Beratungsthema löschen');
  assert.equal(await page.locator('.record-confirm-name').innerText(),name+' geändert');
  assert(await page.locator('.record-confirm-dialog.is-destructive').isVisible());
  assert.equal(await page.locator('.record-confirm-dialog .danger').evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(180, 35, 24)','master destructive confirmation color');
  assert.equal(await page.locator('.record-confirm-dialog .record-confirm-name').evaluate(e=>getComputedStyle(e).fontWeight),'700','record name visibly distinguished');
  assert.equal(await page.locator('.record-confirm-dialog header').evaluate(e=>getComputedStyle(e).padding),'18px 21px','master header padding');
  assert.equal(await page.locator('.record-confirm-copy').evaluate(e=>getComputedStyle(e).gap),'14px','master record/message gap');
  assert.equal(await page.locator('.record-confirm-dialog footer').evaluate(e=>getComputedStyle(e).marginTop),'18px','master action separation');
  await page.locator('.record-confirm-dialog .confirm-close').click();assert(await changed.isVisible());
  assert(await changed.getByRole('button',{name:'Löschen',exact:true}).evaluate(e=>e===document.activeElement));
  await changed.getByRole('button',{name:'Löschen',exact:true}).click();
  await page.locator('.record-confirm-dialog .cancel').click();
  assert(await changed.isVisible());
  await changed.getByRole('button',{name:'Löschen',exact:true}).click();
  await page.locator('.record-confirm-dialog .danger').click();await changed.waitFor({state:'detached'});
 }
});
await check('Designer toolbar and advisor override fields aligned in two columns',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 const form=page.locator('.inline-select-action').first();
 const b=await form.locator('button').boundingBox(),a=await form.locator('select').boundingBox();
 assert(Math.abs(a.y+a.height-b.y-b.height)<=2,'template button alignment');
 await page.goto(base+'?page=profiles&advisor='+f.admin);
 const fields=page.locator('#profile-design details').first();await fields.locator('summary').first().click();
 await fields.locator('details > summary').first().click();
 // Inspect geometry of real opened field groups, not computed style serialization
 // of collapsed details (Firefox may report the authored repeat() expression).
 const grids=await fields.locator('.theme-field-grid').evaluateAll(nodes=>nodes.filter(n=>!n.closest('details:not([open])')).map(n=>{
  const labels=[...n.querySelectorAll(':scope > label')];
  const rects=labels.map(l=>l.getBoundingClientRect());
  return {legend:n.parentElement.querySelector('legend,summary')?.textContent,columns:getComputedStyle(n).gridTemplateColumns,rects:rects.map(r=>({x:r.x,y:r.y,w:r.width,h:r.height})),aligned:rects.length<2||Math.abs(rects[0].width-rects[1].width)<=2&&rects[1].left>rects[0].right&&Math.abs(rects[0].bottom-rects[1].bottom)<=2};
 }));
 assert(grids.length>=2&&grids.every(x=>x.aligned),'personal design field groups have two fluchtende columns: '+JSON.stringify(grids));
});
await check('Independent landing creation in designer',async()=>{
 await page.goto(base+'?page=theme');await page.getByRole('link',{name:'+ Landingpage anlegen',exact:true}).click();
 const form=page.locator('form:has(input[name=action][value=landing_save])');
 await form.locator('input[name=internal_name]').fill('Browser eigenständige Landingpage · intern');
 await form.locator('input[name=title]').fill('Browser eigenständige Landingpage');
 assert.deepEqual(await form.locator('fieldset.r52-section legend').allTextContents(),['Allgemein','Header & Footer','Fragebereich','Weitere Inhalte und Originalvorlage R02','Formularzuordnung und öffentliche Module']);
 assert.equal(await form.locator('input[name=title]').count(),1);assert.equal(await form.locator('input[name=join_label]').count(),1);
 assert.equal(await form.getByRole('button',{name:'Veröffentlichen',exact:true}).getAttribute('value'),'1');
 assert.equal(await form.locator('select[name=type]').inputValue(),'0');
 await form.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=theme&theme_type=\d+/);
 const pageId=new URL(page.url()).searchParams.get('theme_type');
 await page.goto(base+'?page=theme');const row=page.locator('tbody tr').filter({hasText:'Browser eigenständige Landingpage · intern'});
 assert.equal(await row.count(),1);assert.equal(await row.getByText('Browser eigenständige Landingpage',{exact:true}).count(),1);
 await page.goto(base+'?page=landing&edit='+pageId);
 assert.equal(await page.locator('input[name=internal_name]').inputValue(),'Browser eigenständige Landingpage · intern');
 assert.equal(await page.locator('input[name=title]').inputValue(),'Browser eigenständige Landingpage');
 await page.goto(base+'?page=sessions&edit=new');
 assert.equal(await page.locator('#session-plan-dialog select[name=landing_id] option[value="'+pageId+'"]').innerText(),'Browser eigenständige Landingpage · intern');
 // Independent content can be published, changed and restored without touching planning or the live version.
 const editorUrl=base+'?page=landing&edit='+pageId;
 await page.goto(editorUrl);
 const editor=page.locator('form:has(input[name=action][value=landing_save])');
 await editor.locator('textarea[name=intro]').fill('Erste veröffentlichte Fassung.');
 await editor.locator('input[name=privacy]').fill('https://example.invalid/datenschutz');
 await editor.locator('input[name=imprint]').fill('https://example.invalid/impressum');
 await Promise.all([page.waitForNavigation(),editor.getByRole('button',{name:'Veröffentlichen',exact:true}).click()]);
 await page.goto(editorUrl);
 const history=page.locator('details').filter({has:page.locator('summary',{hasText:'Veröffentlichte Versionen'})});
 await history.locator('summary').click();
 const firstVersion=await history.locator('input[name=version]').first().inputValue();
 await editor.locator('input[name=title]').fill('Zweite veröffentlichte Fassung');
 await Promise.all([page.waitForNavigation(),editor.getByRole('button',{name:'Änderungen veröffentlichen',exact:true}).click()]);
 await page.goto(editorUrl);
 await history.locator('summary').click();
 const restore=history.locator('form:has(input[name=version][value="'+firstVersion+'"])').getByRole('button',{name:'Als Entwurf übernehmen',exact:true});
 await editor.locator('input[name=title]').fill('Noch ungespeicherte Eingabe');
 await restore.click();
 const confirmation=page.locator('.record-confirm-dialog');
 assert.match(await confirmation.innerText(),/Die veröffentlichte Landingpage bleibt unverändert/);
 assert.equal(await confirmation.evaluate(e=>e.classList.contains('is-destructive')),false);
 await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert.equal(await editor.locator('input[name=title]').inputValue(),'Noch ungespeicherte Eingabe');
 await restore.click();
 await Promise.all([page.waitForNavigation(),confirmation.getByRole('button',{name:'Als Entwurf übernehmen',exact:true}).click()]);
 await page.goto(editorUrl);
 assert.equal(await editor.locator('input[name=title]').inputValue(),'Browser eigenständige Landingpage','restored first version as draft');
 await page.goto(base+'?preview_frame='+pageId+'&variant=live');
 assert.equal((await page.locator('#headline').innerText()).replace(/\s+/g,' '),'Zweite veröffentlichte Fassung','restoring a draft must not change the live landing page');

});
await check('Landingpage designer sections and original reset safety dialog',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 assert.equal(await page.locator('.sidebar a[aria-current=page][href="?page=landing"]').count(),1,'landingpages remains selected in design editor');
 const inherit=page.locator('form:has(input[name=action][value=theme_inherit]) button[data-confirm]');assert.equal(await inherit.evaluate(e=>e.classList.contains('secondary-button')&&!e.classList.contains('danger')),true);
 await inherit.click();await page.locator('.record-confirm-dialog').getByRole('button',{name:'Abbrechen'}).click();assert.equal(await page.locator('.record-confirm-dialog').count(),0,'inherit cancels without applying anything');
 const form=page.locator('#theme-editor');
 assert.deepEqual(await form.locator('.theme-element-section>h3').allTextContents(),['Seite','Header','Hauptbereich','Fragen & Nachrichten','Footer']);
 await form.locator('.theme-element-section').first().locator('summary').first().click();
 await form.locator('input[name=primary_color]').evaluate(e=>{e.value='#abcdef';e.dispatchEvent(new Event('input',{bubbles:true}));});
 const original=page.locator('[data-r02-design]');
 await original.click();
 await page.locator('.record-confirm-dialog').getByRole('button',{name:'Abbrechen'}).click();
 assert.equal(await form.locator('input[name=primary_color]').inputValue(),'#abcdef');
 await original.click();
 await page.locator('.record-confirm-dialog').getByRole('button',{name:'Original laden'}).click();
 assert.equal(await form.locator('input[name=primary_color]').inputValue(),'#014ba4');
});
await check('Profile color preset, mode, advanced, contrast and preview',async()=>{
 await page.goto(base+'?page=portal_design&edit=active');
 const cards=page.locator('[data-profile-preset]');
 assert.equal(await cards.first().locator('.branding-preset-swatches i').count(),4);
 const bg=await cards.first().evaluate(e=>getComputedStyle(e).backgroundColor);
 const surface=await page.locator('.portal-profile-form').evaluate(e=>getComputedStyle(e).getPropertyValue('--portal-surface').trim());
 assert.equal(bg,await page.evaluate(v=>{const e=document.createElement('span');e.style.backgroundColor=v;document.body.append(e);const x=getComputedStyle(e).backgroundColor;e.remove();return x;},surface));
 await cards.first().click();
 assert.equal(await cards.first().getAttribute('aria-pressed'),'true');
 await page.locator('[data-palette-mode=dark]').click();
 await page.locator('[data-palette-advanced]').click();
 await page.locator('[data-palette-contrast]').click();
 await page.locator('[data-preview-mode=dark]').click();
 assert.equal(await page.locator('[data-preview-mode=dark]').getAttribute('aria-pressed'),'true');
});
await check('Monthly calendar event opens editor',async()=>{
 await page.goto(base+'?page=sessions&month='+f.month);
 const e=page.locator('.month-event').first();await e.click();await page.locator('#session-occurrence-fields').waitFor();assert.match(page.url(),/page=sessions&edit=\d+&occurrence=\d+/);
});
await check('Reports are reachable and tabs and year filter work',async()=>{
 await page.goto(base+'?page=reports&year=all');
 const yearSelect=page.locator('.report-filter select[name=year]');
 const lowerDate=page.locator('.report-filter .r52-date-display').first();
 await yearSelect.selectOption('2026');
 await lowerDate.fill('01.01.2027');
 assert(await lowerDate.evaluate(n=>!n.validity.valid),'dates outside selected year blocked');
 await yearSelect.selectOption('all');
 assert(await lowerDate.evaluate(n=>n.validity.valid&&n.value===''),'all years clears invalid date and limits');
 const overview=page.locator('.report-kpis>.r60-kpi');
 assert.equal(await overview.count(),6);
 assert.deepEqual(await overview.locator('span').allTextContents(),['Abgelaufene Sprechstunden','Beratungsthemen','Teilnahmen','Identifizierte Teilnehmer','Wiederkehrende Teilnehmer','Fehlende Berichte']);
 assert.equal(await page.locator('.page-heading-actions a[href*="export=report_sessions"]').count(),1);
 assert(await page.locator('.report-data-basis').evaluate(e=>e.closest('.panel').nextElementSibling.matches('.report-kpis')));
 assert(await page.locator('.report-kpis').evaluate(e=>[...e.parentElement.children].findIndex(x=>x.innerText.includes('Automatische Teams-Archivierung'))>[...e.parentElement.children].indexOf(e)));
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.locator('.report-tabs').getByRole('link',{name:'Sprechstunden',exact:true}).click()]);
 assert.equal(await page.locator('.report-tabs [aria-current=page]').innerText(),'Sprechstunden');
 const sessionTable=page.locator('.dn-data-table:has(th:has-text("Berichtsstatus"))');
 await sessionTable.waitFor();
 const headers=await sessionTable.locator('thead th').allTextContents();
 const reportColumn=headers.findIndex(x=>x.startsWith('Berichtsstatus')),termColumn=headers.findIndex(x=>x.startsWith('Status'));
 assert(reportColumn>=0&&termColumn>=0&&reportColumn!==termColumn,'independent report and appointment status columns');
 const reportRows=sessionTable.locator('tbody tr:not([data-empty])');
 assert(await reportRows.count()>0,'actual report data available');
 const reportState=(await reportRows.first().locator('td').nth(reportColumn).innerText()).trim();
 assert(['Importiert','Bericht fehlt','Ausstehend','Nicht vorgesehen'].includes(reportState),'valid actual report status '+reportState);
 await sessionTable.locator('.table-column').selectOption({label:'Berichtsstatus'});
 await sessionTable.locator('.table-column-value').fill(reportState);
 await sessionTable.getByRole('button',{name:'Anwenden',exact:true}).click();
 const filtered=await sessionTable.locator('tbody tr:not([data-empty]):visible').evaluateAll((rs,i)=>rs.map(r=>r.cells[i].textContent.trim()),reportColumn);
 assert(filtered.length&&filtered.every(x=>x===reportState),'column filter applies to actual report status');
 await sessionTable.getByRole('button',{name:'Zurücksetzen',exact:true}).click();
 const sessionExport=page.locator('.page-heading-actions a[href*="export=report_sessions"]');
 assert.equal(await page.locator('a[href*="export=report_sessions"]').count(),1,'one report CSV action');
 assert.equal(await sessionExport.count(),1,'export in the approved page heading');
 const [sessionDownload]=await Promise.all([page.waitForEvent('download',{timeout:15000}),sessionExport.click()]);
 assert.equal(sessionDownload.suggestedFilename(),'auswertung-sessions.csv');
 assert.match(await fs.readFile(await sessionDownload.path(),'utf8'),/Berichtsstatus/);

 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.locator('.report-tabs').getByRole('link',{name:'Teilnehmer',exact:true}).click()]);
 assert.equal(await page.locator('.report-tabs [aria-current=page]').innerText(),'Teilnehmer');
 const form=page.locator('.report-filter');await form.locator('select[name=year]').selectOption('2027');
 assert.equal(await form.locator('input[name=from]').inputValue(),'2027-01-01');
 assert.equal(await form.locator('input[name=until]').inputValue(),'2027-12-31');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Filtern',exact:true}).click()]);
 assert.match(page.url(),/year=2027/);
 await form.locator('select[name=year]').selectOption('all');
 assert.equal(await form.locator('input[name=from]').inputValue(),'');
 assert.equal(await form.locator('input[name=until]').inputValue(),'');
 const reportDate=form.locator('.r52-date-display').first(),dateOuter=reportDate.locator('xpath=..');
 await reportDate.focus();
 const focusBorder=await dateOuter.evaluate(el=>getComputedStyle(el).borderColor);
 await reportDate.fill('31.02.2027');
 assert.equal(await reportDate.getAttribute('aria-invalid'),'true');
 assert.equal(await reportDate.evaluate(el=>el.validity.valid),false);
 assert.notEqual(await dateOuter.evaluate(el=>getComputedStyle(el).borderColor),focusBorder,'Invalid date remains visible on outer border');
 await reportDate.fill('12.01.2027');
 await reportDate.blur();
 assert.equal(await reportDate.evaluate(el=>el.validity.valid),true);
 assert.equal(await form.locator('input[name=from]').inputValue(),'2027-01-12');
 await reportDate.fill('');await reportDate.blur();
 assert.equal(await form.locator('input[name=from]').inputValue(),'');
 await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),form.getByRole('button',{name:'Filtern',exact:true}).click()]);
 assert.match(page.url(),/year=all/);
 const participantExport=page.locator('.page-heading-actions a[href*="export=report_participants"]');
 assert.equal(await page.locator('a[href*="export=report_participants"]').count(),1,'one participant CSV action');
 const [download]=await Promise.all([page.waitForEvent('download',{timeout:15000}),participantExport.click()]);assert.equal(download.suggestedFilename(),'auswertung-participants.csv');
 const csv=await fs.readFile(await download.path(),'utf8');assert.match(csv,/Teilnehmer;E-Mail;Teilnahmen/);

});
await check('Independent session planning: conflict, input retention, single occurrence move and confirmed deletion',async()=>{
 await page.goto(base+'?page=sessions');
 for(const heading of ['Berater','Landingpage','Wiederholung'])await page.getByRole('columnheader',{name:new RegExp(heading)}).first().waitFor();
 await page.getByRole('link',{name:'+ Sprechstunde planen'}).click();
 const form=page.locator('form:has(input[name=action][value=session_save])');
 await page.waitForURL(/page=sessions&edit=new/);
 assert.equal(await page.locator('.page-heading-actions a[href="?page=calendar"]').count(),1,'one calendar action, unchanged behind planning dialog');
 assert.equal(await page.locator('.page-heading-actions a[href="?page=sessions&edit=new"]').count(),1,'planning action remains on the underlying list');
 {const mode=form.locator('select[name=open_meeting_mode]'),link=form.locator('input[name=open_link]');assert.equal(await mode.locator('option[value=graph]').textContent(),'Neues Teams-Meeting je Termin');await mode.selectOption('graph');assert.equal(await link.isVisible(),false);assert.equal(await link.isDisabled(),true);await form.locator('.plan-meeting-hint').waitFor();assert.match(await form.locator('.plan-meeting-hint').innerText(),/Integrationsmodul|Berater auswählen|Microsoft Graph|Separates Teams/);await mode.selectOption('manual');assert.equal(await link.isVisible(),false);assert(await link.isDisabled());await mode.selectOption('existing');assert(await link.evaluate(e=>e.required&&!e.checkValidity()));await link.fill('https://teams.microsoft.com/l/meetup-join/test');await mode.selectOption('graph');assert(await link.isDisabled());await mode.selectOption('existing');assert.equal(await link.inputValue(),'https://teams.microsoft.com/l/meetup-join/test');await link.fill('');assert.equal(await link.isVisible(),true);assert.equal(await link.isDisabled(),false);assert.match(await form.locator('.plan-meeting-hint').innerText(),/nur für diesen Termin/);}
 await page.locator('#session-plan-dialog[open]').waitFor({state:'visible',timeout:10000});
 assert(await page.locator('#session-plan-dialog').evaluate(x=>x.open));
 await form.locator('select[name=type]').selectOption(String(f.type));await form.locator('select[name=landing_id]').selectOption(String(f.published));
 await form.locator('select[name=open_host]').selectOption(String(f.admin));
 {const mode=form.locator('select[name=open_meeting_mode]'),hint=form.locator('.plan-meeting-hint');await mode.selectOption('graph');const state=await hint.evaluate(e=>({enabled:e.dataset.graphModule==='1',mapped:JSON.parse(e.dataset.graphHosts).includes(String(e.closest('form').elements.open_host.value)),text:e.textContent}));assert.match(state.text,!state.enabled?/Integrationsmodul/:state.mapped?/Freigabe und erfolgreicher Synchronisierung/:/Graph für diesen Berater einrichten/);await mode.selectOption('manual');}
 const topicPicker=form.locator('.plan-topic-picker');assert.equal(await topicPicker.locator('input[type=checkbox]').first().isVisible(),false);
 await topicPicker.locator('summary').click();await topicPicker.locator('input[type=checkbox]').first().check();await topicPicker.locator('input[type=checkbox]').nth(1).check();assert.match(await topicPicker.locator('summary').innerText(),/2 Themen ausgewählt/);await topicPicker.locator('summary').click();
 const actionColors=await form.locator('.actions').evaluate(el=>{const test=document.createElement('span');el.append(test);test.style.backgroundColor='var(--ref-primary)';const primary=getComputedStyle(test).backgroundColor;test.style.backgroundColor='var(--ref-surface)';const surface=getComputedStyle(test).backgroundColor;test.remove();return {order:[...el.children].map(c=>c.textContent.trim()),save:getComputedStyle(el.querySelector('.save')).backgroundColor,cancel:getComputedStyle(el.querySelector('.cancel')).backgroundColor,primary,surface};});assert.deepEqual(actionColors.order,['Abbrechen','Speichern']);assert.equal(actionColors.save,actionColors.primary);assert.equal(actionColors.cancel,actionColors.surface);
 assert.equal(await form.locator('select[name=open_repeat]').inputValue(),'once');
 const startDate=f.date.split('-').reverse().join('.');
 await form.locator('label:has(input[name=open_first]) .r52-date-display').fill(startDate);
 await form.locator('select[name=open_meeting_mode]').selectOption('existing');
 await form.locator('select[name=open_repeat]').selectOption('biweekly');
 assert.match(await form.locator('.plan-meeting-hint').innerText(),/Teams-Link gilt für alle Termine der Serie/);
 const endDate=new Date(f.date+'T00:00:00Z');endDate.setUTCDate(endDate.getUTCDate()+28);
 await form.locator('label:has(input[name=open_last]) .r52-date-display').fill(endDate.toISOString().slice(0,10).split('-').reverse().join('.'));
 assert.equal(await form.locator('[data-plan-date]').count(),3);
 await form.locator('[data-plan-date]').last().uncheck();
 assert.equal(await form.locator('input[name=open_exceptions]').inputValue(),endDate.toISOString().slice(0,10));
 await form.locator('select[name=open_repeat]').selectOption('once');
 assert.match(await form.locator('.plan-meeting-hint').innerText(),/nur für diesen Termin/);
 await form.locator('select[name=open_meeting_mode]').selectOption('manual');
 assert.equal(await form.locator('input[name=open_exceptions]').inputValue(),'');

 const date=f.date.split('-').reverse().join('.');
 await form.locator('label:has(input[name=open_first]) .r52-date-display').fill(date);
 await form.locator('input[name=open_start]').fill('11:00');await form.locator('input[name=open_end]').fill('12:00');
 await form.locator('.session-plan-preview[data-preflight=complete]').getByText(/Berater belegt · Sprechstunde/).waitFor();
 await form.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.getByText(/bereits für eine andere Sprechstunde eingeplant/).waitFor();
 assert.equal(await form.locator('select[name=landing_id]').inputValue(),String(f.published));
 assert.equal(await form.locator('input[name=open_first]').inputValue(),f.date);
 await form.locator('input[name=open_start]').fill('12:00');await form.locator('input[name=open_end]').fill('13:00');await page.waitForFunction(()=>{const e=document.querySelector('.session-plan-preview');return e?.dataset.preflight==='complete'&&e.hidden;});await form.locator('input[name=open_capacity]').fill('5');await form.locator('select[name=open_meeting_mode]').selectOption('manual');assert(await form.locator('input[name=open_link]').isDisabled());await form.locator('select[name=status]').selectOption('planned');await form.getByRole('button',{name:'Speichern',exact:true}).click();
 const row=page.locator('tbody tr').filter({hasText:'12:00 – 13:00 Uhr'});await row.waitFor();assert(await row.getByText('Link fehlt',{exact:true}).isVisible());await row.getByRole('link',{name:'Bearbeiten'}).click();
 await page.locator('#session-plan-dialog[open]').waitFor({state:'visible',timeout:10000});
 const edit=page.locator('form:has(input[name=action][value=session_edit_occurrence])');assert.equal(await edit.locator('input[name=open_capacity]').inputValue(),'5');
 assert.equal(await edit.evaluate(e=>e.parentElement.classList.contains('session-plan-body')),true,'direct reference editor, not a nested panel');
 const format=edit.locator('select[name=open_format]'),previousFormat=await format.inputValue();
 assert.match(await edit.locator('.plan-meeting-hint').innerText(),/Noch kein Teams-Link für diesen Termin/);
 await format.selectOption('onsite');assert(await edit.locator('input[name=open_place]').isVisible());assert(!(await edit.locator('input[name=open_link]').isVisible()));assert(await edit.locator('input[name=open_place]').evaluate(e=>e.required));
 assert.equal(await edit.locator('select[name=open_meeting_mode]').evaluate(e=>e.labels[0].firstChild.textContent),'Outlook-Termin erstellen');
 assert.equal(await edit.locator('select[name=open_meeting_mode] option[value=graph]').textContent(),'Outlook-Termin automatisch anlegen');
 await edit.locator('input[name=open_place]').fill('CI old meeting room');
 await format.selectOption('online');assert(!(await edit.locator('input[name=open_place]').isVisible()));assert(!(await edit.locator('input[name=open_place]').evaluate(e=>e.required)));
 assert(await edit.locator('input[name=open_place]').isDisabled());
 assert.equal(await edit.locator('select[name=open_meeting_mode]').evaluate(e=>e.labels[0].firstChild.textContent),'Teams-Link erstellen');
 assert.equal(await edit.locator('select[name=open_meeting_mode] option[value=graph]').textContent(),'Neues Teams-Meeting je Termin');
 assert.equal(await edit.evaluate(e=>new FormData(e).has('open_place')),false,'hidden venue is never submitted');
 await format.selectOption(previousFormat);await page.locator('#session-plan-dialog').getByRole('heading',{name:'Gruppenanmeldungen'}).waitFor();await edit.locator('input[name=start]').fill('13:00');await edit.locator('input[name=end]').fill('14:00');await edit.getByRole('button',{name:'Einzeltermin speichern'}).click();
 await page.locator('#session-occurrence-fields').getByText(/13:00 – 14:00/).waitFor();
 const occurrenceTools=page.locator('#session-occurrence-fields');
 assert(await occurrenceTools.getByRole('link',{name:'Serie bearbeiten'}).isVisible());
 const cancelOne=occurrenceTools.getByRole('button',{name:'Einzeltermin absagen'});
 assert.equal(await cancelOne.evaluate(e=>e.form.elements.action.value),'session_cancel_occurrence');
 await cancelOne.click();
 const confirmOne=page.locator('dialog[open]').filter({has:page.getByRole('heading',{name:'Einzeltermin absagen',exact:true})});
 await confirmOne.getByRole('button',{name:'Abbrechen',exact:true}).click();
 assert(await occurrenceTools.isVisible());
 assert.equal(await page.locator('#session-plan-dialog').getByRole('link',{name:'Zurück zur Übersicht',exact:true}).count(),0);await page.locator('#session-plan-dialog form:has(input[name=action][value=session_edit_occurrence])').getByRole('link',{name:'Abbrechen',exact:true}).click();
 const changed=page.locator('tbody tr').filter({hasText:'13:00 – 14:00 Uhr'});
 await changed.waitFor();
 await page.goto(base+'?page=dashboard');
 const dash=page.locator('.dashboard-main .panel').filter({has:page.getByRole('heading',{name:'Nächste Sprechstunden',exact:true})});
 const dr=dash.locator('tbody tr').filter({hasText:'13:00 – 14:00 Uhr'});
 await dr.waitFor();assert(await dr.getByText('Link fehlt',{exact:true}).isVisible());
 assert.deepEqual(await dr.locator('td.dn-action-col').locator('a,button').allTextContents(),['Bearbeiten','Absagen','Löschen']);
 await dr.getByRole('button',{name:'Absagen',exact:true}).click();
 const cancelDialog=page.locator('dialog.record-confirm-dialog[open]');
 assert.equal(await cancelDialog.locator('h2').innerText(),'Einzeltermin absagen');
 assert.match(await cancelDialog.locator('.record-confirm-name').innerText(),/13:00 – 14:00 Uhr/);
 await cancelDialog.locator('.cancel').click();assert(await dr.isVisible());
 await dr.getByRole('button',{name:'Absagen',exact:true}).click();await cancelDialog.locator('.danger').click();
 await page.waitForURL(/page=sessions/);await changed.getByText('Abgesagt',{exact:true}).waitFor();
 assert.equal(await changed.getByRole('button',{name:'Absagen',exact:true}).count(),0);
 await changed.getByRole('button',{name:'Löschen',exact:true}).click();
 const deleteConfirmation=page.locator('dialog.record-confirm-dialog[open]');
 assert.match(await deleteConfirmation.locator('.record-confirm-name').innerText(),/\d{2}\.\d{2}\.\d{4} · 13:00 – 14:00 Uhr · /);
 assert.equal(await deleteConfirmation.locator('h2').innerText(),'Einzeltermin löschen');
 await deleteConfirmation.locator('.cancel').click();assert(await changed.isVisible());
 await changed.getByRole('button',{name:'Löschen',exact:true}).click();await page.locator('.record-confirm-dialog .danger').click();await changed.waitFor({state:'detached'});
});
await check('Landing designer exact nameplate colors, reset and contact dialog',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 const studio=page.locator('#theme-editor'),group=studio.locator('details').filter({has:page.locator('summary').getByText('Namensschild',{exact:true})});
 await group.locator('summary').click();
 const frame=page.frameLocator('#theme-preview-frame');
 await frame.locator('.landing-hero').waitFor();
 await group.locator('select[name=nameplate_style]').selectOption('custom');
 await group.locator('select[name=nameplate_position]').selectOption('right');
 await group.locator('select[name=nameplate_area]').selectOption('hero');
 const original=await group.locator('[name=nameplate_bg]').inputValue();
 const swatch=group.locator('input[name=nameplate_bg]+button.sm-color-trigger');
 const sourceColor=group.locator('input[name=nameplate_bg]');
 const picker=page.locator('dialog.sm-picker[open]');
 await sourceColor.evaluate(e=>e.disabled=true);
 await page.waitForFunction(()=>document.querySelector('input[name=nameplate_bg]+button.sm-color-trigger').disabled);
 await sourceColor.evaluate(e=>e.disabled=false);
 await swatch.click();
 await picker.locator('.cp-code').fill('#123XYZ');
 await picker.getByRole('button',{name:'Farbe übernehmen'}).click();
 assert(await picker.isVisible());assert.equal(await sourceColor.inputValue(),original);
 await picker.locator('.cp-code').fill('0123ab');
 assert.deepEqual(await picker.locator('.cp-rgb input').evaluateAll(nodes=>nodes.map(e=>e.value)),['1','35','171']);
 await picker.locator('.cp-rgb input').first().fill('256');
 await picker.getByRole('button',{name:'Farbe übernehmen'}).click();
 assert(await picker.isVisible());
 await picker.locator('.cp-rgb input').first().fill('255');
 assert.equal(await picker.locator('.cp-code').inputValue(),'#FF23AB');
 await page.keyboard.press('Escape');
 assert.equal(await sourceColor.inputValue(),original);
 assert(await swatch.evaluate(e=>document.activeElement===e));
 await swatch.click();
 await picker.locator('.cp-code').fill('#123456');
 await sourceColor.evaluate(e=>e.disabled=true);
 await picker.getByRole('button',{name:'Farbe übernehmen'}).click();
 assert.equal(await sourceColor.inputValue(),original);
 assert.equal(await picker.count(),0);
 await sourceColor.evaluate(e=>e.disabled=false);
 await group.locator('input[name=nameplate_bg]+button.sm-color-trigger').click();
 await page.locator('.sm-picker .cp-palette button[aria-label="#9254d4"]').click();
 await page.locator('.sm-picker').getByRole('button',{name:'Farbe übernehmen'}).click();
 await group.locator('input[name=nameplate_ink]+button.sm-color-trigger').click();
 await page.locator('.sm-picker .cp-palette button[aria-label="#00b9e8"]').click();
 await page.locator('.sm-picker').getByRole('button',{name:'Farbe übernehmen'}).click();
 const name=frame.locator('.hero-nameplate');
 assert.equal(await name.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(146, 84, 212)');
 assert.equal(await name.evaluate(e=>getComputedStyle(e).color),'rgb(0, 185, 232)');
 await group.locator('[data-element-reset]').click();
 assert.equal(await group.locator('[name=nameplate_bg]').inputValue(),JSON.parse(await studio.getAttribute('data-initial')).nameplate_bg);
 await page.locator('#theme-preview-width').selectOption('mobile');
 assert.equal(await page.locator('#theme-preview-frame').evaluate(e=>e.style.width),'390px');
 await page.locator('#theme-preview-mode').selectOption('dark');
 assert.equal(await frame.locator('html').getAttribute('data-theme'),'dark');
 await page.locator('#theme-preview-dialog').click();
 assert(await frame.locator('#theme-contact-preview').evaluate(e=>e.open));
 await page.locator('#theme-preview-dialog').click();
 assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
 await page.locator('#theme-preview-dialog').click();
 assert(await frame.locator('#theme-contact-preview button.save').isDisabled());
 await frame.locator('#theme-contact-preview button.step-back').click();
 assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
});
await check('Landingpage preview navigation, saved snapshots, responsive viewport and read-only contact dialog',async()=>{
 const listUrl=base+'?page=landing';
 const editorUrl=base+'?page=landing&edit='+f.published;
 async function openPreview(link){
  assert.equal(await link.getAttribute('target'),'_blank');
  assert((await link.getAttribute('rel')).split(/\s+/).includes('noopener'));
  const before=page.url();
  const [preview]=await Promise.all([page.waitForEvent('popup',{timeout:15000}),link.click()]);
  await preview.locator('#landing-preview-frame').waitFor();
  assert.equal(page.url(),before,'preview must leave its source page open');
  return preview;
 }
 await page.goto(listUrl);
 const tableLink=page.locator('a[href="?page=landing_preview&id='+f.published+'&variant=draft"]').first();
 const fromList=await openPreview(tableLink);
 await fromList.frameLocator('#landing-preview-frame').locator('h1#headline').waitFor();
 await fromList.close();
 await page.goto(editorUrl);
 const preview=await openPreview(page.locator('.record-tabs a[href*="page=landing_preview"]'));
 try {
 const frame=preview.frameLocator('#landing-preview-frame');
 await frame.locator('h1#headline').waitFor();
 assert.equal(await preview.locator('#landing-preview-frame').getAttribute('sandbox'),'allow-same-origin');
 assert.equal(await frame.locator('script').count(),0);
 await preview.locator('#landing-preview-width').selectOption('mobile');
 assert.equal(await preview.locator('#landing-preview-frame').evaluate(e=>e.style.width),'390px');
 await preview.locator('#landing-preview-mode').selectOption('dark');
 assert.equal(await frame.locator('html').getAttribute('data-theme'),'dark');
 if(await frame.locator('#theme-contact-preview').count()){
  await preview.locator('#landing-preview-dialog').click();
  assert(await frame.locator('#theme-contact-preview').evaluate(e=>e.open));
  assert.equal(await frame.locator('#theme-contact-preview input:not(:disabled)').count(),0);
  await preview.locator('#landing-preview-dialog').click();
  assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
 await preview.locator('#landing-preview-dialog').click();
 assert(await frame.locator('#theme-contact-preview button.save').isDisabled());
 await frame.locator('#theme-contact-preview button.step-back').click();
 assert(!(await frame.locator('#theme-contact-preview').evaluate(e=>e.open)));
 }else assert(await preview.locator('#landing-preview-dialog').isDisabled());
 await preview.locator('#landing-preview-footer').click();
 assert(await preview.locator('#landing-preview-viewport').evaluate(e=>Math.abs(e.scrollHeight-e.clientHeight-e.scrollTop)<=2));
 await preview.locator('#landing-preview-header').click();
 assert.equal(await preview.locator('#landing-preview-viewport').evaluate(e=>e.scrollTop),0);
 await preview.getByRole('link',{name:'Zur Bearbeitung',exact:true}).click();
 await preview.locator('.record-tabs').waitFor();
 } finally {await preview.close();}
 const draft=await openPreview(page.getByRole('link',{name:'Entwurf öffnen',exact:true}));
 await draft.frameLocator('#landing-preview-frame').locator('h1#headline').waitFor();await draft.close();
 const published=await openPreview(page.getByRole('link',{name:'Veröffentlichte Fassung',exact:true}));
 await published.frameLocator('#landing-preview-frame').locator('h1#headline').waitFor();
 assert((await published.locator('h1').first().innerText()).includes('Veröffentlicht'));
 await published.close();
 const invalid=await page.request.get(base+'?page=landing_preview&id='+f.unassigned+'&variant=live');assert.equal(invalid.status(),403);
 const guest=await browser.newPage();const unauthorized=await guest.goto(base+'?preview_frame='+f.published+'&variant=draft');
 assert(!(await guest.locator('#headline').count()),'anonymous visitor cannot inspect a draft');await guest.close();
});
await check('Table search, clear, date validation, calendar picker and sort',async()=>{
 await page.goto(base+'?page=dashboard');
 const tools=page.locator('.table-tools').first(),table=page.locator('.table-scroll table').first();
 assert.equal(await tools.locator('xpath=..').evaluate(e=>e.matches('.dn-data-table.r52-table.r53-table')),true);
 assert(await tools.locator('.dn-aligned-toolbar>.dn-toolbar-fields>.enterprise-list-search>.portal-input').isVisible());
 assert(await table.evaluate(e=>e.matches('.table-wrapper>.workorder-table')));
 const count=await table.locator('tbody tr:not([data-empty])').count();assert(count>0);
 await tools.locator('.table-search').fill('zz_no_such_entry_zz');
 assert.equal(await table.locator('tbody tr:not([hidden]):not([data-empty])').count(),0);assert(await table.locator('tbody tr[data-empty]').isVisible());assert.match(await table.locator('tbody tr[data-empty]').innerText(),/Keine Einträge entsprechen/);
 await tools.locator('.table-reset').click();
 assert.equal(await table.locator('tbody tr:not([hidden]):not([data-empty])').count(),count);assert.equal(await table.locator('tbody tr[data-empty]').count(),0);
 const from=tools.locator('.r52-date-display').first();
 await from.fill('31.02.2027');assert(!(await from.evaluate(e=>e.validity.valid)));
 await from.fill('01.01.2027');assert(await from.evaluate(e=>e.validity.valid));
 assert.equal(await tools.locator('.table-date-from').inputValue(),'2027-01-01');
 await tools.locator('.r52-date-toggle').first().click();
 await page.locator('.r52-date-picker button[data-date="2027-01-02"]').click();
 assert.equal(await from.inputValue(),'02.01.2027');
 await tools.locator('.table-reset').click();
 assert.equal(await from.inputValue(),'');
 await table.locator('th').nth(1).locator('button').click();
 assert.equal(await table.locator('th').nth(1).getAttribute('aria-sort'),'ascending');
 await page.setViewportSize({width:390,height:844});await tools.locator('.table-search').fill('zz_no_mobile_match');
 assert.equal(await table.locator('tbody tr[hidden]').count(),count);
 assert.equal(await table.locator('tbody tr[hidden]').evaluateAll(rs=>rs.every(r=>getComputedStyle(r).display==='none')),true);
 assert(await table.locator('tbody tr[data-empty]').isVisible());
 await tools.locator('.table-reset').click();assert.equal(await table.locator('tbody tr:not([hidden]):not([data-empty])').count(),count);
 await page.setViewportSize({width:1920,height:1080});
});
await check('Every distinct visible destructive record action opens a branded confirmation and cancels without mutation',async()=>{
 const routes=['sessions','types','topics','landing','profiles','users','contacts','questions','bookings','calendar','hours','absences','my_hours','my_absences','organization_calendar','portal_design','modules','integrations','theme&theme_type='+f.published,'account&section=profile','mail','configuration','reports'];
 for(const width of [1920,390]){
  await page.setViewportSize({width,height:width===1920?1080:844});
  const seen=new Set();
  for(const route of routes){
   await page.goto(base+'?page='+route);
   const buttons=page.locator('.workspace button[data-confirm]:visible,.workspace a.button[data-confirm]:visible');
   for(let i=0;i<await buttons.count();i++){
    const b=buttons.nth(i);
    const meta=await b.evaluate(e=>({label:e.textContent.trim(),action:e.name==='action'?e.value:e.closest('form')?.querySelector('input[name=action]')?.value||e.getAttribute('href')||e.dataset.confirm,disabled:e.disabled||e.getAttribute('aria-disabled')==='true'}));
    if(meta.disabled||!/löschen|entfernen|deaktivieren|archivieren|zurückziehen/i.test(meta.label)||seen.has(meta.action))continue;
    seen.add(meta.action);
    const before=page.url();await b.click();
    const d=page.locator('.record-confirm-dialog[open]');await d.waitFor({timeout:3000});
    const geometry=await d.evaluate(e=>{const r=e.getBoundingClientRect(),buttons=[...e.querySelectorAll('footer button')];return {inside:r.left>=-1&&r.top>=-1&&r.right<=innerWidth+1&&r.bottom<=innerHeight+1,clipped:buttons.some(b=>b.scrollWidth>b.clientWidth+3),count:buttons.length};});
    assert(geometry.inside&&!geometry.clipped&&geometry.count>=2,meta.action+' '+JSON.stringify(geometry));
    await d.getByRole('button',{name:'Abbrechen',exact:true}).click();
    assert.equal(page.url(),before,meta.action+' cancelled without navigation');
    assert.equal(await d.count(),0,meta.action+' confirmation closed');
    assert(await b.isVisible(),meta.action+' record action retained');
   }
  }
  assert(seen.size>=8,'expected broad distinct record confirmation coverage, got '+seen.size);
  console.log('PASS '+width+'px destructive confirmations '+JSON.stringify([...seen]));
 }
 await page.setViewportSize({width:1920,height:1080});
});
await check('Date and color pickers: responsive bounds, legibility and actual selection',async()=>{
 const pickerChecks=async selector=>page.locator(selector).evaluate(d=>{
  const q=d.getBoundingClientRect(),controls=[...d.querySelectorAll('button,input,select')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');
  const rgb=v=>{const el=document.createElement('span');el.style.color=v;document.body.append(el);const c=document.createElement('canvas').getContext('2d');c.fillStyle=getComputedStyle(el).color;c.fillRect(0,0,1,1);const a=[...c.getImageData(0,0,1,1).data].slice(0,3);el.remove();return a;};
  const lum=v=>rgb(v).map(n=>n/255).map(n=>n<=.04045?n/12.92:((n+.055)/1.055)**2.4).reduce((a,n,i)=>a+n*[.2126,.7152,.0722][i],0);
  const ratio=e=>{const s=getComputedStyle(e);let bg=s.backgroundColor;const transparent=v=>v==='transparent'||/^rgba\([^)]*,\s*0\s*\)$/.test(v);for(let p=e.parentElement;transparent(bg)&&p;p=p.parentElement)bg=getComputedStyle(p).backgroundColor;const a=lum(s.color),b=lum(bg);return (Math.max(a,b)+.05)/(Math.min(a,b)+.05);};
  return {bounds:q.left>=-1&&q.right<=innerWidth+1&&q.top>=-1&&q.bottom<=innerHeight+1,
   clipped:controls.filter(e=>e.matches('button')&&e.textContent.trim()&&e.scrollWidth>e.clientWidth+3).map(e=>e.textContent.trim()),
   contrast:[...d.querySelectorAll('footer button')].map(e=>({label:e.textContent.trim(),foreground:getComputedStyle(e).color,background:getComputedStyle(e).backgroundColor,ratio:ratio(e)}))};
 });
 for(const width of [1920,390,320]){
  for(const scheme of ['light','dark']){
   await page.setViewportSize({width,height:width===1920?1080:844});await page.emulateMedia({colorScheme:scheme});
   await page.goto(base+'?page=dashboard');await page.locator('html').evaluate((e,scheme)=>e.setAttribute('data-theme',scheme),scheme);
   const filter=page.locator('.table-tools').first(),from=filter.locator('.r52-date-display').first();
   await from.fill('01.01.2027');await from.press('Tab');
   await filter.locator('.r52-date-toggle').first().click();
   const date=page.locator('dialog.r52-date-picker[open]');await date.waitFor();
   let measure=await pickerChecks('dialog.r52-date-picker[open]');assert(measure.bounds&&!measure.clipped.length&&measure.contrast.every(x=>x.ratio>=4.5),'date picker '+width+' '+scheme+' '+JSON.stringify(measure));
   assert(await date.locator('button[data-date="2027-01-02"]').isVisible());
   await date.locator('button[data-date="2027-01-02"]').click();assert.equal(await from.inputValue(),'02.01.2027');
   await page.goto(base+'?page=theme&theme_type='+f.published);await page.locator('html').evaluate((e,scheme)=>e.setAttribute('data-theme',scheme),scheme);
   const group=page.locator('#theme-editor details:has(input[name=nameplate_bg])');await group.locator('summary').click();
   await group.locator('[name=nameplate_style]').selectOption('custom');
   await group.locator('input[name=nameplate_bg]+button.sm-color-trigger').click();
   const color=page.locator('dialog.sm-picker[open]');await color.waitFor();
   measure=await pickerChecks('dialog.sm-picker[open]');assert(measure.bounds&&!measure.clipped.length&&measure.contrast.every(x=>x.ratio>=4.5),'color picker '+width+' '+scheme+' '+JSON.stringify(measure));
   await color.locator('.cp-palette button[aria-label="#9254d4"]').click();await color.getByRole('button',{name:'Farbe übernehmen'}).click();
   assert.equal(await group.locator('input[name=nameplate_bg]').inputValue(),'#9254d4');
  }
 }
 await page.setViewportSize({width:1920,height:1080});await page.emulateMedia({colorScheme:'light'});
});
await check('Extended original R02 layout, patterns, gradients and components',async()=>{
 await page.goto(base+'?page=theme&theme_type='+f.published);
 await page.frameLocator('#theme-preview-frame').locator('.landing-hero').waitFor();
 await page.waitForFunction(()=>document.querySelector('#theme-preview-frame')?.contentDocument?.querySelector('.portrait-image')?.naturalWidth>0);
 const evaluate=expr=>page.evaluate(expr),sleep=ms=>page.waitForTimeout(ms);
 const shot=name=>page.screenshot({path:'/tmp/sm-r0856-browser/'+name+'.png',fullPage:true});
 let detailedChecks=0; const detailCheck=(ok,label)=>{assert(ok,label);console.log('PASS R02 '+(++detailedChecks)+' '+label)};
 // The actual original portrait is available in this reference fixture. Exercise every source motif and surface on BOTH regions.
 const field=(values)=>evaluate("(()=>{const e=document.getElementById('theme-editor');for(const [k,v] of Object.entries("+JSON.stringify(values)+"))e.elements.namedItem(k).value=v;e.dispatchEvent(new Event('input',{bubbles:true}));})()");
 const styles=()=>evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,h=d.querySelector('.landing-hero'),p=d.querySelector('.portrait-panel'),w=d.defaultView,a=w.getComputedStyle(h,'::before'),b=w.getComputedStyle(p,'::before');return {hero:a.backgroundImage,portrait:b.backgroundImage,hs:a.backgroundSize,ps:b.backgroundSize,ho:a.opacity,po:b.opacity,shadow:a.boxShadow,pshadow:b.boxShadow,hbg:w.getComputedStyle(h).backgroundImage,pbg:w.getComputedStyle(p).backgroundImage};})()");
 await field({hero_pattern:'hotspot_circles',portrait_pattern:'hotspot_halo',hero_pattern_scale:'100',portrait_pattern_scale:'100'});
 let st=await styles();detailCheck(st.hero.includes('repeating-radial-gradient')&&st.hero.includes('72% 40%')&&st.hero.includes('57px')&&st.hero.includes('88px')&&st.ho==='0.88','Hotspot original outer concentric rings geometry and opacity');
 detailCheck(st.portrait.includes('radial-gradient')&&st.pshadow.includes('18px')&&st.pshadow.includes('42px')&&st.po==='1','Hotspot original stage glow');
 await field({hero_pattern_scale:'200',portrait_pattern_scale:'50'});st=await styles();detailCheck(st.hero.includes('114px')&&st.hero.includes('176px')&&st.pshadow.includes('9px')&&st.pshadow.includes('21px'),'independent live motif scale');
 detailCheck(await evaluate("document.querySelector('output[for=hero_pattern_scale]').value==='200 %'&&document.querySelector('output[for=portrait_pattern_scale]').value==='50 %'"),'slider outputs match live scales');
 await field({hero_pattern_scale:'100',portrait_pattern_scale:'100',hero_background:'hotspot_outer',portrait_background:'hotspot_stage'});
 for(const [pat,fragment,size] of [['hotspot_lines','repeating-linear-gradient','auto'],['hotspot_diagonal','135deg','auto'],['hotspot_triangles','315deg','70px 70px'],['hotspot_grid','linear-gradient','37px 37px'],['hotspot_dots','radial-gradient','28px 28px']]){
   await field({hero_pattern:pat,portrait_pattern:pat});st=await styles();detailCheck(st.hero.includes(fragment)&&st.portrait.includes(fragment)&&st.hs.split(', ').every(x=>x===size||x===size+' auto')&&st.ps.split(', ').every(x=>x===size||x===size+' auto'),'actual Hotspot both surfaces '+pat);
 }
 for(const surface of ['hotspot_outer','hotspot_stage','hotspot_contact','hotspot_details']){
   await field({hero_background:surface,portrait_background:surface});st=await styles();detailCheck(st.hbg!=='none'&&st.hbg===st.pbg,'original source background both surfaces '+surface);
 }
 await field({hero_hotspot_palette:'custom',portrait_hotspot_palette:'custom',hero_pattern:'hotspot_grid',portrait_pattern:'hotspot_grid',hero_pattern_color:'#ff0000',portrait_pattern_color:'#00ff00',hero_pattern_scale:'200',portrait_pattern_scale:'50'});st=await styles();detailCheck(st.hs.split(', ').every(x=>x==='74px 74px')&&st.ps.split(', ').every(x=>x==='18.5px 18.5px')&&st.hero!==st.portrait,'custom motif color and scaled original grid on both surfaces');
 await field({hero_background:'gradient',portrait_background:'gradient',hero_color:'#123456',hero_end_color:'#081c30',portrait_color:'#123456',portrait_end_color:'#081c30'});
 const seen=new Set();for(const dir of ['right','left','bottom','top','radial']){await field({hero_gradient_direction:dir,portrait_gradient_direction:dir});st=await styles();detailCheck(st.hbg===st.pbg&&!seen.has(st.hbg),'computed independent gradient direction '+dir);seen.add(st.hbg);}
 await field({hero_background:'hotspot_outer',portrait_background:'hotspot_stage',hero_pattern:'hotspot_circles',portrait_pattern:'hotspot_halo',hero_pattern_scale:'100',portrait_pattern_scale:'100',hero_hotspot_palette:'original',portrait_hotspot_palette:'original'});
 await shot('Hotspot-Original-Muster-ThemeDesigner');

 // Modular arrangement on the real published-layout preview, including responsive variants.
 const measure=()=>evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,w=d.defaultView,h=d.querySelector('.hero-content'),p=d.querySelector('.portrait-panel'),a=d.querySelector('.portrait-image'),n=d.querySelector('.portrait-caption'),r=x=>{const b=x.getBoundingClientRect();return {left:b.left,right:b.right,top:b.top,bottom:b.bottom,width:b.width,height:b.height};};return {h:r(h),p:r(p),a:r(a),n:r(n),hero:r(d.querySelector('.landing-hero')),hd:w.getComputedStyle(h.querySelector('h1')).textAlign,nd:w.getComputedStyle(n).textAlign,ad:w.getComputedStyle(a).display,nv:w.getComputedStyle(n).display,ps:w.getComputedStyle(p).display,ask:r(d.querySelector('.ask-form')),askTitle:r(d.querySelector('.ask-inner>div:first-child')),width:w.innerWidth,scroll:d.documentElement.scrollWidth};})()");
 await field({avatar_position:'left',avatar_vertical:'center',nameplate_position:'center',nameplate_vertical:'top',hero_heading_align:'center',question_layout:'form-left'});
 let lm=await measure();detailCheck(lm.p.left<lm.h.left&&lm.p.right<=lm.h.left+30,'left portrait and right content');detailCheck(lm.hd==='center'&&lm.nd==='center','individual content and nameplate alignment');detailCheck(lm.ask.left<lm.askTitle.left,'left question form');
 await field({avatar_position:'center',nameplate_vertical:'bottom',question_layout:'form-top'});lm=await measure();detailCheck(lm.p.top>=lm.h.bottom-2&&Math.abs((lm.a.left+lm.a.right)/2-(lm.p.left+lm.p.right)/2)<3,'center portrait below main content');detailCheck(lm.ask.top<=lm.askTitle.top,'question form above heading');
 await field({avatar_position:'off',nameplate_position:'right'});lm=await measure();detailCheck(lm.ad==='none'&&lm.nv!=='none'&&lm.nd==='right','avatar off retains independent nameplate');
 await field({nameplate_position:'off'});lm=await measure();detailCheck(lm.ps==='none','both portrait and nameplate off');
 await field({avatar_position:'right',nameplate_position:'left',avatar_mobile:'top',avatar_vertical:'top',question_layout:'form-bottom'});
 await evaluate("document.getElementById('theme-preview-width').value='mobile';document.getElementById('theme-preview-width').dispatchEvent(new Event('change'))");await sleep(250);
 lm=await measure();detailCheck(lm.p.top<lm.h.top&&lm.scroll<=lm.width+2,'mobile portrait top without overflow');detailCheck(lm.ask.top>lm.askTitle.top,'mobile form below title');
 await shot('R08.42-Modular-Mobile');
 await field({avatar_position:'left',avatar_mobile:'bottom',nameplate_position:'center',question_layout:'form-left'});lm=await measure();detailCheck(lm.p.top>=lm.h.bottom-2&&lm.scroll<=lm.width+2,'mobile portrait bottom without overflow');
 await evaluate("document.getElementById('theme-preview-width').value='desktop';document.getElementById('theme-preview-width').dispatchEvent(new Event('change'))");await sleep(250);
 await shot('R08.42-Modular-Desktop');

 // R08.43: actual iframe styles and source-based portal geometry.
 const fonts=await evaluate("(()=>[document.documentElement,document.querySelector('main h1'),document.querySelector('.nav-item')].map(e=>getComputedStyle(e).fontSize))()");
 detailCheck(fonts.join('/')==='13px/24px/12.5px','actual Technikportal master font sizes '+fonts.join('/'));
 await field({question_section_style:'custom',question_bg:'#123456',question_ink:'#ffffff',question_field_style:'custom',question_field_bg:'#fefefe',question_field_radius:'19',question_field_height:'180',question_button_style:'custom',question_button_bg:'#112233',question_button_radius:'21',avatar_offset_x:'27',avatar_offset_y:'-15',nameplate_offset_x:'-10',nameplate_offset_y:'16',avatar_scale:'120'});
 await sleep(250); // CSS background-color transition must settle before measurement.
 const detail=await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,w=d.defaultView,g=q=>w.getComputedStyle(d.querySelector(q));return {bg:g('.ask').backgroundColor,field:g('.ask-form textarea').backgroundColor,r:g('.ask-form textarea').borderRadius,h:g('.ask-form textarea').minHeight,btn:g('.form-submit').backgroundColor,br:g('.form-submit').borderRadius,a:g('.portrait-image').translate,s:g('.portrait-image').scale,n:g('.portrait-caption').translate};})()");
 detailCheck(detail.bg==='rgb(18, 52, 86)'&&detail.field==='rgb(254, 254, 254)'&&detail.r==='19px'&&detail.h==='180px','actual question styling');
 detailCheck(detail.btn==='rgb(17, 34, 51)'&&detail.br==='21px','actual question send button style '+JSON.stringify(detail));
 detailCheck(detail.a.includes('27px')&&detail.s==='1.2'&&detail.n.includes('16px'),'actual signed positioning and avatar scale');
 await field({dialog_style:'custom',dialog_bg:'#123456',dialog_ink:'#ffffff',dialog_button_bg:'#114411',dialog_radius:'22',dialog_width:'600'});
 await evaluate("document.getElementById('theme-preview-dialog').click()");
 await sleep(250);
 detailCheck(await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,x=d.getElementById('theme-contact-preview'),w=d.defaultView;return x.open&&w.getComputedStyle(x).backgroundColor==='rgb(18, 52, 86)'&&w.getComputedStyle(x.querySelector('.save')).backgroundColor==='rgb(17, 68, 17)';})()"),'actual themed contact dialog in live preview');
 await evaluate("document.getElementById('theme-preview-dialog').click()");
 // R08.46: section-wide anchors and custom nameplate color must affect the real iframe.
 await field({nameplate_area:'hero',nameplate_position:'right',nameplate_vertical:'center',nameplate_style:'custom',nameplate_bg:'#808080',nameplate_ink:'#000000',nameplate_offset_x:'0',nameplate_offset_y:'0'});
 await sleep(250);
 const globalName=await evaluate("(()=>{const d=document.querySelector('#theme-preview-frame').contentDocument,h=d.querySelector('.landing-hero'),n=d.querySelector('.hero-nameplate'),g=d.defaultView.getComputedStyle(n),a=h.getBoundingClientRect(),b=n.getBoundingClientRect();return {right:a.right-b.right,middle:Math.abs((a.top+a.bottom-b.top-b.bottom)/2),bg:g.backgroundColor,shown:g.display,portrait:d.defaultView.getComputedStyle(d.querySelector('.portrait-panel .portrait-caption')).display};})()");
 detailCheck(globalName.right>=14&&globalName.right<=18&&globalName.middle<=2&&globalName.bg==='rgb(128, 128, 128)'&&globalName.shown!=='none'&&globalName.portrait==='none','whole hero right/middle and exact custom gray '+JSON.stringify(globalName));
 await shot('R08.46-Nameplate-Global');

});
await check('Public published page and private draft',async()=>{
 const guest=await browser.newPage();
 assert.equal((await guest.goto(base+'?public='+f.published)).status(),200);
 assert(await guest.locator('.landing-hero').count());
 assert(await guest.locator('#reference-question-form').isVisible());
 await page.goto(base+'?page=modules');
 const contacts=page.locator('tbody tr').filter({has:page.locator('td').filter({hasText:/^Kontakte$/})});
 const questions=page.locator('tbody tr').filter({has:page.locator('td').filter({hasText:/^Fragen$/})});
 await contacts.getByRole('button',{name:'Deaktivieren',exact:true}).click();
 await page.locator('.record-confirm-dialog .danger').click();
 await questions.getByText('Blockiert',{exact:true}).waitFor();
 await guest.reload();assert.equal(await guest.locator('#reference-question-form').count(),0);
 await questions.getByRole('button',{name:'Voraussetzungen aktivieren'}).click();
 await questions.getByText('Aktiv',{exact:true}).waitFor();
 await guest.reload();assert(await guest.locator('#reference-question-form').isVisible());
 const ask=guest.locator('#reference-question-form');
 await ask.locator('[name=body]').fill('Können wir eine Sprechstunde vereinbaren?');
 await ask.locator('.step-next').click();
 await ask.locator('[name=first_name]').fill('Anna Maria');
 await ask.locator('[name=last_name]').fill('von Beispiel');
 await ask.locator('[name=company]').fill('CI Frageunternehmen');
 await ask.locator('[name=email]').fill('ci-question-company@example.invalid');
 await ask.locator('[name=privacy]').check();
 await Promise.all([guest.waitForNavigation({waitUntil:'domcontentloaded'}),ask.locator('.contact-dialog button[type=submit]').click()]);
 await guest.getByText('Ihre Frage wurde gespeichert.',{exact:false}).first().waitFor();
 await page.goto(base+'?page=contacts&scope=active&q=ci-question-company');
 const record=page.locator('.dn-data-table:has(#server-table-contacts-active) tbody tr').filter({hasText:'ci-question-company@example.invalid'});
 await record.getByRole('link',{name:'Bearbeiten',exact:true}).click();
 const saved=page.locator('#contact-editor-dialog[open]');
 for(const [name,value] of Object.entries({first_name:'Anna Maria',last_name:'von Beispiel',company:'CI Frageunternehmen'})){
   assert.equal(await saved.locator('input[name='+name+']').inputValue(),value);
 }
 assert.notEqual((await guest.goto(base+'?public='+f.unassigned)).status(),200);
 await guest.close();
});
await check('Graph navigation: empty state, new, cancel, existing connection, individual assignment and detach',async()=>{
 const panel=page.locator('#graph-assignment'), editor=page.locator('#graph-edit');
 for(const route of ['?page=profiles&advisor='+f.admin,'?page=users&edit='+f.admin,'?page=account&section=profile']){
   await page.goto(base+route);
   assert.match(await panel.innerText(),/Keine Graph-Verbindung eingerichtet/);
   assert.equal(await editor.count(),0);
   await panel.getByRole('link',{name:'+ Verbindung anlegen'}).click();
   assert.match(await editor.innerText(),/Neue Microsoft-Graph-Verbindung anlegen/);
   assert.equal(await editor.locator('input[name=connection_id]').inputValue(),'new');
   assert.equal(await editor.locator('input[name=return_advisor]').inputValue(),String(f.admin));
   assert.equal(await panel.locator('select[name=graph_connection]').count(),0);
   await editor.getByRole('link',{name:'Abbrechen'}).click();
   assert.equal(await editor.count(),0);
 }
 await page.goto(base+'?page=integrations');
 const overview=page.locator('#graph-overview'),registrations=page.locator('#graph-registrations');
 assert(await overview.isVisible()&&await registrations.isVisible());
 const overviewBox=await overview.boundingBox(),registrationsBox=await registrations.boundingBox();
 assert(overviewBox.y<registrationsBox.y,'individual advisor overview precedes shared registrations');
 await page.locator('.page-heading').getByRole('link',{name:'Beraterprofile'}).click();assert(page.url().includes('page=profiles'));
 await page.goto(base+'?page=integrations');
 await Promise.all([
   page.waitForURL(url=>url.searchParams.get('page')==='profiles'&&url.searchParams.get('advisor')===String(f.admin)&&url.hash==='#graph-assignment',{waitUntil:'domcontentloaded'}),
   overview.locator('a[href$="advisor='+f.admin+'#graph-assignment"]').click()
 ]);
 await panel.waitFor({state:'visible',timeout:5000});
 assert.match(await panel.innerText(),/Keine Graph-Verbindung eingerichtet/);
 await page.goto(base+'?page=integrations');
 await registrations.getByRole('link',{name:'+ Verbindung anlegen'}).click();
 assert.match(await editor.innerText(),/Neue Microsoft-Graph-Verbindung anlegen/);
 await editor.getByRole('link',{name:'Abbrechen'}).click();
 assert.equal(await editor.count(),0);
 // Test the rendered UI against persisted synthetic registrations. No real Microsoft endpoint is invoked.
 const configPath='private/config.json', original=await fs.readFile(configPath,'utf8');
 const cfg=JSON.parse(original), a='111111111111111111111111', b='222222222222222222222222';
 const connection=(name,mailboxes)=>({name,readonly_enabled:true,tenant_id:'00000000-0000-0000-0000-000000000001',client_id:'00000000-0000-0000-0000-000000000002',client_secret:'ci-fixture-only-not-a-real-secret',mailboxes,mailbox_users:[],verified_at:'2026-12-01 10:00:00'});
 cfg.graph={readonly_enabled:true,revision:'a'.repeat(32),connections:{[a]:connection('Test-Mandant A',[]),[b]:connection('Test-Mandant B',[])}};
 try{
   await fs.writeFile(configPath,JSON.stringify(cfg));
   await page.goto(base+'?page=profiles&advisor='+f.admin);
   assert.equal(await editor.count(),0);
   for(const [name,id] of [['Test-Mandant A',a],['Test-Mandant B',b]]){
     await panel.locator('tr').filter({hasText:name}).getByRole('link',{name:'Zuordnen'}).click();
     assert.equal(await editor.locator('input[name=connection_id]').inputValue(),id);
     assert.equal(await editor.locator('input[name=tenant_id],input[name=client_secret]').count(),0);
     assert.match(await editor.innerText(),new RegExp(name));
     await editor.getByRole('link',{name:'Abbrechen'}).click();
     assert.equal(await editor.count(),0);
   }
   await page.goto(base+'?page=integrations');
   await registrations.locator('tr').filter({hasText:'Test-Mandant B'}).getByRole('link',{name:'Bearbeiten'}).click();
   assert.equal(await editor.locator('input[name=connection_name]').inputValue(),'Test-Mandant B');
   assert.equal(await editor.locator('input[name=client_secret]').inputValue(),'');
   await editor.getByRole('link',{name:'Abbrechen'}).click();
   cfg.graph.connections[a].mailboxes={[f.admin]:'admin-calendar@example.invalid'};
   await fs.writeFile(configPath,JSON.stringify(cfg));
   await page.goto(base+'?page=integrations');
   const personalRow=overview.locator('tr').filter({hasText:'admin-calendar@example.invalid'});
   assert.equal(await personalRow.count(),1);
   assert.match(await personalRow.innerText(),/Test-Mandant A/);
   assert.match(await personalRow.innerText(),/00000000-0000-0000-0000-000000000001/);
   await personalRow.getByRole('link',{name:'Bearbeiten'}).click();
   assert.match(await panel.innerText(),/admin-calendar@example.invalid/);
   assert.equal(await panel.getByRole('link',{name:'+ Verbindung anlegen'}).count(),0);
   assert.equal(await panel.getByText('Test-Mandant B',{exact:true}).count(),0);
   await panel.getByRole('link',{name:'Bearbeiten',exact:true}).click();
   assert.equal(await editor.locator('input[name="mailboxes['+f.admin+']"]').inputValue(),'admin-calendar@example.invalid');
   await editor.getByRole('link',{name:'Abbrechen'}).click();
   await panel.getByRole('button',{name:'Zuordnung entfernen'}).click();
   const dialog=page.locator('.record-confirm-dialog');
   assert(await dialog.isVisible());
   await dialog.getByRole('button',{name:'Abbrechen'}).click();
   assert.match(await panel.innerText(),/admin-calendar@example.invalid/);
   await panel.getByRole('button',{name:'Zuordnung entfernen'}).click();
   await dialog.locator('.danger').click();
   await panel.getByRole('link',{name:'+ Verbindung anlegen'}).waitFor();
   const after=JSON.parse(await fs.readFile(configPath,'utf8'));
   assert.equal(Object.keys(after.graph.connections).length,2);
   assert.equal(Object.keys(after.graph.connections[a].mailboxes).length,0);
   assert.deepEqual(after.graph.connections[b],cfg.graph.connections[b]);
   assert.equal(await panel.getByText('Test-Mandant B',{exact:true}).count(),1);
   await page.screenshot({path:'/tmp/sm-r0856-browser/graph-connections.png',fullPage:true});
 }finally{await fs.writeFile(configPath,original)}
});
await check('Verified group reschedule through actual public form, confirmation and persisted history',async()=>{
 const configPath='private/config.json',original=await fs.readFile(configPath,'utf8');
 const cfg=JSON.parse(original);cfg.mode='staging';cfg.public_base_url='https://example.invalid/sm/';
 cfg.smtp_delivery={enabled:true,live_approved:true,host:'smtp.example.invalid',port:587,username:'fixture',password:'fixture-only',sender:'sender@example.invalid',test_recipient:'group-move-browser@example.invalid'};
 const guest=await browser.newPage({viewport:{width:390,height:844}});
 try{
  await fs.writeFile(configPath,JSON.stringify(cfg,null,2));
  const g=JSON.parse(require('node:child_process').execFileSync('php',['tests/group_move_http_fixture.php'],{encoding:'utf8'}));
  await guest.goto(base+'?group=manage');await guest.locator('input[name=token]').fill(g.token);
  await guest.getByRole('button',{name:'Anmeldung öffnen',exact:true}).click();
  const move=guest.locator('form:has(input[name=action][value=group_move])');
  await move.locator('select[name=occurrence]').selectOption(String(g.to));
  await move.getByRole('button',{name:'Umbuchung bestätigen'}).click();
  const confirmation=guest.locator('.record-confirm-dialog');await confirmation.waitFor();
  assert(await confirmation.evaluate(e=>{const r=e.getBoundingClientRect();return r.left>=0&&r.right<=innerWidth+1&&r.top>=0&&r.bottom<=innerHeight+1}));
  await confirmation.getByRole('button',{name:'Abbrechen',exact:true}).click();
  assert(await move.isVisible());
  await move.getByRole('button',{name:'Umbuchung bestätigen'}).click();await confirmation.locator('button.danger').click();
  await guest.getByText('Umbuchung bestätigt.',{exact:true}).waitFor();assert((await guest.locator('main').innerText()).includes(g.date));
  const newToken=await guest.locator('form:has(input[name=action][value=group_cancel]) input[name=token]').inputValue();assert.notEqual(newToken,g.token);
  await guest.screenshot({path:'/tmp/sm-r0856-browser/group-reschedule.png',fullPage:true});
  await guest.goto(base+'?group=manage');await guest.locator('input[name=token]').fill(g.token);await guest.getByRole('button',{name:'Anmeldung öffnen',exact:true}).click();
  assert((await guest.locator('main').innerText()).includes('Status: Abgesagt'));assert.equal(await guest.locator('form:has(input[name=action][value=group_move])').count(),0);
 }finally{await guest.close();await fs.writeFile(configPath,original)}
});
await check('Own sessions exposes the approved planning shortcut to administrators',async()=>{
 await page.goto(base+'?page=my_sessions');
 const buttons=page.locator('.page-heading-actions');
 assert.deepEqual(await buttons.locator('a').allTextContents(),['Kalender','＋ Sprechstunde planen']);
 await buttons.getByRole('link',{name:'+ Sprechstunde planen',exact:true}).click();
 await page.locator('#session-plan-dialog[open]').waitFor();
 assert.match(page.url(),/page=sessions&edit=new/);
 assert.equal(await page.locator('#session-plan-dialog select[name=open_host]').count(),1);
});
await check('Complete mobile date and time cells, local table scroll and no document overflow',async()=>{
 const ctx=await browser.newContext({viewport:{width:390,height:844},storageState:await page.context().storageState()}),tab=await ctx.newPage();
 tab.on('pageerror',err=>errors.push(err.message));
 try{
  for(const route of ['sessions','bookings','reports&year=all&report_tab=sessions','audit']){
   await tab.goto(base+'?page='+route);
   for(const width of [768,390,320]){
    await tab.setViewportSize({width,height:844});
    const result=await tab.evaluate(()=>{
     const cells=[...document.querySelectorAll('main .dn-data-table td.dn-chronology-cell')].filter(e=>e.getClientRects().length);
     const bad=cells.map(e=>{
      const measure=n=>{const r=document.createRange();r.selectNodeContents(n);return [...r.getClientRects()].filter(x=>x.width>0&&x.height>0);};
      const rects=measure(e),b=e.getBoundingClientRect(),tokens=[...e.querySelectorAll('.dn-time-token')],range=e.classList.contains('dn-time-range'),unitOK=n=>new Set(measure(n).map(x=>Math.round(x.top))).size===1&&getComputedStyle(n).whiteSpace==='nowrap';
      return {text:e.textContent.trim(),range,valid:range?tokens.length===2&&tokens.every(unitOK):unitOK(e),clipped:rects.some(x=>x.left<b.left-1||x.right>b.right+1)};
     }).filter(x=>!x.valid||x.clipped);
     return {count:cells.length,bad,documentOverflow:document.documentElement.scrollWidth>innerWidth+1};
    });
    console.log('TABLE DATE READABILITY '+JSON.stringify({route,width,...result}));
    if(route==='sessions'||route.startsWith('reports'))assert(result.count>0,route+' lacks real temporal cells');
    assert(!result.documentOverflow&&!result.bad.length,route+' '+width+' '+JSON.stringify(result));
   }
  }
  await tab.screenshot({path:'/tmp/sm-r0856-browser/date-readability-mobile.png',fullPage:true});
 }finally{await ctx.close();}
});
await check('Management table pagination, filtering, sorting and responsive controls with real persisted records',async()=>{
 const ctx=await browser.newContext({viewport:{width:1366,height:900},storageState:await page.context().storageState()}),testPage=await ctx.newPage(),prefix='CI Pagination ';
 testPage.on('pageerror',err=>errors.push(err.message));
 try{
  await testPage.goto(base+'?page=topics');
  const list=testPage.locator('.dn-data-table').first(),token=await list.locator('input[name=csrf]').first().inputValue();
  for(let i=1;i<=55;i++){
   const response=await testPage.request.post(base+'?page=topics',{form:{csrf:token,action:'topic_create',name:prefix+String(i).padStart(3,'0'),duration:'30'}});
   assert(response.ok(),'create topic '+i+' HTTP '+response.status());
  }
  await testPage.goto(base+'?page=topics');
  const pager=list.locator('.table-pagination'),rows=list.locator('tbody tr:not([data-empty])'),visibleRows=list.locator('tbody tr:not([data-empty]):visible');
  assert((await rows.count())>=55);
  assert.equal(await visibleRows.count(),50);
  assert(await pager.isVisible());
  assert(await pager.locator('.table-prev').isDisabled());
  await pager.locator('.table-next').click();
  assert(await pager.locator('.table-next').isDisabled());
  assert(await rows.filter({hasText:prefix+'055'}).isVisible());
  await list.locator('.table-search').fill(prefix+'055');
  assert.equal(await visibleRows.count(),1);
  assert(await rows.filter({hasText:prefix+'055'}).isVisible());
  assert(!(await pager.isVisible()));
  await list.locator('.table-reset').click();
  assert.equal(await visibleRows.count(),50);
  const sort=list.locator('th').first().locator('button');
  await sort.click();await sort.click();
  // Filter must work across all rows, not only the currently visible page.
  await list.locator('.table-search').fill(prefix);
  assert.equal(await visibleRows.count(),50);
  assert.match(await visibleRows.first().innerText(),/CI Pagination 055/);
  assert.match(await list.locator('.table-counter').innerText(),/^55 von /);
  for(const w of [1366,768,390,320]){
   await testPage.setViewportSize({width:w,height:900});
   const box=await pager.evaluate(node=>{const r=node.getBoundingClientRect();return {outside:r.left<0||r.right>innerWidth+1,buttons:[...node.querySelectorAll('button')].map(b=>{const v=b.getBoundingClientRect();return {height:v.height,clipped:v.left<r.left-1||v.right>r.right+1}})}});
   assert(!box.outside&&box.buttons.every(x=>x.height>=35&&!x.clipped),w+' '+JSON.stringify(box));
  }
  await pager.locator('.table-next').click();
  assert.equal(await visibleRows.count(),5);
  await pager.locator('.table-prev').click();
  assert.equal(await visibleRows.count(),50);
  await testPage.screenshot({path:'/tmp/sm-r0856-browser/pagination-mobile.png',fullPage:true});
  // These real topic mutations produced more than 50 activity records.
  // Audit search and ordering must address ALL records on the server, not
  // merely the latest 200 or the currently visible client page.
  await testPage.setViewportSize({width:1366,height:900});
  await testPage.goto(base+'?page=audit&scope=mine');
  const audit=testPage.locator('.dn-data-table').first(),auditForm=audit.locator('form[data-server-table]'),auditPager=audit.locator('.server-pagination');
  await auditForm.locator('input[name=q]').fill('topic.created');await auditForm.getByRole('button',{name:'Filtern',exact:true}).click();
  await testPage.waitForURL(/q=topic.created/);await testPage.waitForLoadState('domcontentloaded');
  // Report the actual page and response if a server-side filter fails.
  // The previous timeout did not distinguish a query error, wrong scope, or
  // navigation to an unintended route.
  const auditDiagnostics=await testPage.evaluate(()=>({url:location.href,title:document.title,heading:document.querySelector('h1')?.textContent,counter:document.querySelector('main .table-counter')?.textContent,notices:[...document.querySelectorAll('main .notice,main .error,main h2')].map(e=>e.textContent?.trim()).slice(0,6),body:document.querySelector('main')?.innerText.slice(0,450),events:[...document.querySelectorAll('main tbody td[data-label=Ereignis]')].map(e=>e.textContent).slice(0,8),pagination:!!document.querySelector('main .server-pagination')}));
  console.log('AUDIT FILTER DIAGNOSTICS '+JSON.stringify(auditDiagnostics));
  assert.equal(new URL(testPage.url()).searchParams.get('page'),'audit');
  assert.equal(new URL(testPage.url()).searchParams.get('scope'),'mine');
  assert.equal(await auditPager.count(),1,JSON.stringify(auditDiagnostics));
  assert.match(await auditPager.locator('.table-page-range').innerText(),/^1–50 von /);
  assert.equal(await audit.locator('tbody tr:not([data-empty])').count(),50);
  assert(await audit.locator('tbody tr:not([data-empty]) td[data-label=Ereignis]').evaluateAll(es=>es.every(e=>e.textContent==='topic.created')));
  await auditPager.locator('.table-next').click();await testPage.waitForURL(/(?:\?|&)p=2/);
  assert.match(await auditPager.locator('.table-page-range').innerText(),/^51–/);
  assert((await audit.locator('tbody tr:not([data-empty])').count())>0);
  await audit.locator('th').last().locator('button').click();
  assert.equal(await audit.locator('th').last().getAttribute('aria-sort'),'ascending');
  assert.match(await auditPager.locator('.table-page-range').innerText(),/^1–50 von /);
  await auditForm.locator('select[name=column]').selectOption('2');await auditForm.locator('input[name=contains]').fill('CI-event-not-found-897');
  await auditForm.getByRole('button',{name:'Anwenden',exact:true}).click();
  await audit.getByText('Keine Einträge entsprechen den Filtern.',{exact:true}).waitFor();
  assert(!(await auditPager.count()));
  await auditForm.getByRole('button',{name:'Zurücksetzen',exact:true}).click();
  assert.equal(await auditForm.locator('input[name=q]').inputValue(),'');
  assert.equal(await auditForm.locator('input[name=scope]').inputValue(),'mine');
  // Invalid column indexes sent through the URL must not break the audit page.
  const invalid=await testPage.goto(base+'?page=audit&scope=mine&order=5.asc');
  assert(invalid.ok(),'out-of-range audit sort should fall back');
  assert.equal(await audit.locator('thead th[aria-sort=descending]').count(),1);
  assert.equal(await audit.locator('thead th').first().getAttribute('aria-sort'),'descending');
 }finally{await ctx.close();}
});
await check('MFA browser lifecycle: setup, challenge, single-use recovery, renewal and confirmed disable',async()=>{
 const email='mfa-browser@example.invalid',password='CI-mfa-browser-password-123!';
 await page.goto(base+'?page=users');await page.getByRole('link',{name:'+ Benutzer anlegen'}).click();
 const create=page.locator('form:has(input[name=action][value=user_create])');
 await create.locator('input[name=name]').fill('CI MFA Browser');
 await create.locator('input[name=email]').fill(email);
 await create.locator('select[name=role]').selectOption('viewer');
 await create.locator('input[name=password]').fill(password);
 await create.locator('input[name=confirm_password]').fill(password);
 await create.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=users&edit=\d+/);
 const guest=await browser.newPage({viewport:{width:1366,height:900}});
 guest.on('pageerror',e=>errors.push(e.message));
 const form=action=>guest.locator('form:has(input[name=action][value='+action+'])');
 const signIn=async()=>{await guest.goto(base);await form('login').locator('input[name=email]').fill(email);await form('login').locator('input[name=password]').fill(password);await form('login').getByRole('button',{name:'Anmelden',exact:true}).click();};
 const profile=async()=>{await guest.goto(base+'?page=account&section=profile');};
 const submitSecond=async(action,code)=>{const f=form(action);if(await f.locator('input[name=password]').count())await f.locator('input[name=password]').fill(password);await f.locator('input[name=second]').fill(code);await f.locator('button[type=submit],button.save,button.danger').first().click();};
 const geometry=async(locator,label)=>{
  for(const [w,h] of sizes){
   await guest.setViewportSize({width:w,height:h});
   const info=await locator.evaluate(card=>{
    const c=card.getBoundingClientRect(),controls=[...card.querySelectorAll('input:not([type=hidden]),button,a.button')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden'),overflow=[],overlaps=[];
    for(let i=0;i<controls.length;i++){
     const a=controls[i],r=a.getBoundingClientRect();
     if(r.left<c.left-1||r.right>c.right+1||r.left< -1||r.right>innerWidth+1||((a.tagName==='BUTTON'||a.tagName==='A')&&a.scrollWidth>a.clientWidth+2))overflow.push(a.name||a.textContent.trim());
     for(let j=i+1;j<controls.length;j++){const b=controls[j].getBoundingClientRect();if(Math.min(r.right,b.right)-Math.max(r.left,b.left)>2&&Math.min(r.bottom,b.bottom)-Math.max(r.top,b.top)>2)overlaps.push([i,j]);}
    }
    return {overflow,overlaps,scroll:document.documentElement.scrollWidth,width:innerWidth,bounds:c.left>=-1&&c.right<=innerWidth+1};
   });
   assert(info.bounds&&info.scroll<=info.width+2&&!info.overflow.length&&!info.overlaps.length,label+' '+w+' '+JSON.stringify(info));
  }
  await guest.setViewportSize({width:1366,height:900});
 };
 const begin=async()=>{const f=form('mfa_begin');await f.locator('input[name=password]').fill(password);await f.getByRole('button',{name:'Einrichten',exact:true}).click();await form('mfa_enable').waitFor();};
 const recoveryCodes=async()=>{await guest.locator('.recovery-codes').waitFor();const codes=await guest.locator('.recovery-codes code').allTextContents();assert(codes.length===10&&new Set(codes).size===10&&codes.every(x=>/^[a-f0-9]{8}-[a-f0-9]{8}$/.test(x)),'ten unique one-time codes');return codes;};
 const totp=(secret,counter)=>{
  const alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',bytes=[];let buffer=0,bits=0;
  for(const ch of secret){buffer=(buffer<<5)|alphabet.indexOf(ch);bits+=5;if(bits>=8){bits-=8;bytes.push((buffer>>bits)&255);buffer&=(1<<bits)-1;}}
  const msg=Buffer.alloc(8);msg.writeBigUInt64BE(BigInt(counter));
  const digest=require('node:crypto').createHmac('sha1',Buffer.from(bytes)).update(msg).digest(),off=digest[19]&15;
  return String((digest.readUInt32BE(off)&0x7fffffff)%1000000).padStart(6,'0');
 };
 try{
  await signIn();await guest.waitForURL(/page=dashboard/);await profile();
  await begin();
  const enrollment=guest.locator('.panel').filter({has:form('mfa_enable')});
  await geometry(enrollment,'enrollment');
  // Cancellation is non-destructive, returns to the same profile and removes the ephemeral key.
  await form('mfa_cancel').getByRole('button',{name:'Abbrechen',exact:true}).click();
  await form('mfa_begin').waitFor();assert.equal(await guest.locator('.secret-value').count(),0);
  await begin();
  const secret=(await enrollment.locator('.secret-value code').innerText()).trim();
  assert(/^[A-Z2-7]{32}$/.test(secret),'valid authenticator enrollment key');
  const step=Math.floor(Date.now()/30000);
  await submitSecond('mfa_enable',totp(secret,step));
  const original=await recoveryCodes();
  await geometry(guest.locator('.auth-card'),'recovery codes');
  // Account changes invalidate the enrollment session.
  await guest.goto(base+'?page=account&section=profile');await form('login').waitFor();
  await signIn();await guest.waitForURL(/mfa=1/);
  for(const mode of ['light','dark']){
   for(let n=0;n<2&&await guest.locator('html').getAttribute('data-theme')!==mode;n++)await guest.locator('.auth-theme-toggle').click();
   assert.equal(await guest.locator('html').getAttribute('data-theme'),mode);
   await geometry(guest.locator('.auth-card'),'challenge '+mode);
   await guest.setViewportSize({width:390,height:844});
   await guest.screenshot({path:'/tmp/sm-r0856-browser/mfa-challenge-'+mode+'.png',fullPage:true,animations:'disabled'});
  }
  await submitSecond('mfa_login','invalid');
  await guest.getByRole('alert').filter({hasText:'Code ungültig oder bereits verwendet.'}).waitFor();
  await submitSecond('mfa_login',original[0]);await guest.waitForURL(/page=dashboard/);await profile();
  assert.equal(await form('password').locator('input[name=second]').count(),1);
  await form('mfa_regenerate').waitFor();
  await geometry(guest.locator('.panel').filter({has:form('password')}),'password with second factor');
  await submitSecond('mfa_regenerate',original[1]);
  const renewed=await recoveryCodes();assert(renewed.every(x=>!original.includes(x)),'previous codes replaced');
  await signIn();await guest.waitForURL(/mfa=1/);
  await submitSecond('mfa_login',original[2]);
  await guest.getByRole('alert').filter({hasText:'Code ungültig oder bereits verwendet.'}).waitFor();
  await submitSecond('mfa_login',renewed[0]);await guest.waitForURL(/page=dashboard/);await profile();
  const disable=form('mfa_disable');
  await disable.locator('input[name=password]').fill(password);await disable.locator('input[name=second]').fill(renewed[1]);
  await disable.getByRole('button',{name:'Deaktivieren',exact:true}).click();
  const confirm=guest.locator('.record-confirm-dialog[open]');await confirm.waitFor();
  await confirm.getByRole('button',{name:'Abbrechen',exact:true}).click();assert(await disable.isVisible());
  await disable.getByRole('button',{name:'Deaktivieren',exact:true}).click();await confirm.locator('button.danger').click();
  await form('login').waitFor();await signIn();await guest.waitForURL(/page=dashboard/);await profile();
  await form('mfa_begin').waitFor();assert.equal(await form('password').locator('input[name=second]').count(),0);
 }finally{await guest.close();}
});
await check('Historical mail tables: actual server filters, complete pagination, status, date and reset beyond 300 records',async()=>{
 const run=(...args)=>require('node:child_process').execFileSync('php',['tests/r0856_history_fixture.php',...args],{stdio:'pipe'});
 run();
 try{
  await page.setViewportSize({width:1920,height:1080});
  await page.goto(base+'?page=mail');
  const wrapper=page.locator('.dn-data-table:has(form#server-table-mail-messages)'),form=wrapper.locator('form#server-table-mail-messages');
  const navigate=async action=>Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),action()]);
  const rows=wrapper.locator('tbody tr:not([data-empty])');
  await form.locator('input[name=q]').fill('CI Archivserie Browser');
  await navigate(()=>form.getByRole('button',{name:'Filtern',exact:true}).click());
  assert.equal(await rows.count(),50);
  assert.match(await wrapper.locator('.table-page-range').innerText(),/1–50 von 305/);
  assert.equal(await rows.filter({hasText:'ci-archive-browser-000@example.invalid'}).count(),0);
  for(let n=0;n<6;n++)await navigate(()=>wrapper.locator('.table-next').click());
  assert.equal(await rows.count(),5);
  assert.match(await wrapper.locator('.table-page-range').innerText(),/301–305 von 305/);
  assert.equal(await rows.filter({hasText:'ci-archive-browser-000@example.invalid'}).count(),1);
  // All status options are loaded from the tenant, regardless of current page.
  await form.locator('select[name="quick[3]"]').selectOption('Versandstatus unklar');
  await form.locator('select[name="quick[2]"]').selectOption('Antwort auf Frage');
  const dates=form.locator('.dn-date-filter .r52-date-display');
  assert.equal(await dates.count(),2);
  await dates.nth(0).fill('01.01.2020');await dates.nth(0).press('Tab');
  await dates.nth(1).fill('01.01.2020');await dates.nth(1).press('Tab');
  await navigate(()=>form.getByRole('button',{name:'Anwenden',exact:true}).click());
  assert.equal(await rows.count(),1);
  assert.match(await rows.first().innerText(),/ci-archive-browser-000@example\.invalid/);
  assert.equal(await form.locator('select[name="quick[3]"]').inputValue(),'Versandstatus unklar');
  await navigate(()=>form.getByRole('button',{name:'Zurücksetzen',exact:true}).click());
  assert.equal(await form.locator('input[name=q]').inputValue(),'');
  assert.equal(await form.locator('select[name="quick[3]"]').inputValue(),'');
  // The reminders archive exposes the same historical data read-only.
  await page.goto(base+'?page=reminders');
  const reminders=page.locator('.dn-data-table:has(form#server-table-reminders-messages)'),rf=reminders.locator('form#server-table-reminders-messages');
  await rf.locator('input[name=q]').fill('ci-archive-browser-000@example.invalid');
  await navigate(()=>rf.getByRole('button',{name:'Filtern',exact:true}).click());
  assert.equal(await reminders.locator('tbody tr:not([data-empty])').count(),1);
  assert.match(await reminders.locator('tbody').innerText(),/CI Archivserie Browser 0/);
  assert.equal(await reminders.locator('tbody form').count(),0,'read-only history');
 }finally{run('cleanup');}
});
await fs.writeFile('/tmp/sm-r0856-browser/results.json',JSON.stringify({routes:routes.size,viewports:sizes.length,schemes:2,checks:results.length,failures,errors,results},null,2));
console.log(JSON.stringify({routes:routes.size,viewports:sizes.length,schemes:2,checks:results.length,failures,errors},null,2));
await browser.close();
assert.equal(errors.length+failures.length,0);
})().catch(err=>{console.error(err);process.exit(1)});
