const {chromium}=require('playwright'),fs=require('node:fs/promises'),assert=require('node:assert/strict');
const base='http://127.0.0.1:8765/';
const f=require('/tmp/sm-r0856-fixture.json');
const sizes=[[1920,1080],[1366,900],[960,800],[768,800],[390,844],[320,760]];
(async()=>{
const browser=await chromium.launch({headless:true,executablePath:process.env.CHROME_BIN,args:['--no-sandbox','--disable-dev-shm-usage']});
const page=await browser.newPage({viewport:{width:1920,height:1080}});
const failures=[],errors=[],results=[];
page.on('pageerror',err=>errors.push(err.message));
page.on('dialog',d=>d.accept());
await fs.mkdir('/tmp/sm-r0856-browser',{recursive:true});
await page.goto(base);
await page.locator('input[name=email]').fill('webadmin@example.invalid');
await page.locator('input[name=password]').fill('CI-web-only-password-123!');
await page.locator('form:has(input[name=action][value=login]) button.save').click();
await page.locator('.app-shell').waitFor();
const routes=new Set(await page.locator('.app-shell nav a[href*="?page="]').evaluateAll(as=>as.map(a=>a.getAttribute('href'))));
for (const r of ['?page=types&edit=new','?page=types&edit='+f.type,'?page=landing&edit=new&from=theme','?page=landing&edit='+f.published,'?page=theme&theme_type='+f.published,'?page=profiles&advisor='+f.admin,'?page=sessions&month='+f.month,'?page=configuration','?page=portal_design'])routes.add(r);
for(const scheme of ['light','dark']){
 await page.emulateMedia({colorScheme:scheme});
 for(const [w,h] of sizes){
  await page.setViewportSize({width:w,height:h});
  for(const path of routes){
   const url=new URL(path,base),label=scheme+' '+w+'px '+url.search;
   try{
    const response=await page.goto(url.href);assert.equal(response.status(),200);
    await page.locator('.app-shell').waitFor({timeout:5000});
    const issues=await page.evaluate(()=>{
     const out=[],t=3,r=e=>e.getBoundingClientRect(),visible=e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden';
     if(document.documentElement.scrollWidth>innerWidth+t)out.push('document horizontal overflow');
     for(const cell of document.querySelectorAll('td.action-cell')){
       const buttons=[...cell.querySelectorAll('a.button,button')].filter(e=>visible(e)&&!e.closest('dialog'));
       const c=r(cell);
       for(const b of buttons){const q=r(b);if(q.left<c.left-t||q.right>c.right+t)out.push('action outside cell: '+b.textContent.trim());if(b.scrollWidth>b.clientWidth+t)out.push('button text clipped: '+b.textContent.trim());}
       if(innerWidth>=1366&&buttons.length>1&&Math.max(...buttons.map(b=>r(b).top))-Math.min(...buttons.map(b=>r(b).top))>t)out.push('desktop actions not aligned');
     }
     for(const p of document.querySelectorAll('.table-filter-fields,.table-tools')){
      const q=r(p);
      for(const field of p.querySelectorAll('input:not([type=hidden]),select'))if(visible(field)){const f=r(field);if(f.left<q.left-t||f.right>q.right+t)out.push('filter outside grid');}
     }
     for(const nav of document.querySelectorAll('.session-month-nav')){
       const a=nav.querySelector('.month-picker button'),b=nav.querySelector('a:last-child');
       if(a&&b&&b!==nav.querySelector('.month-picker a')&&innerWidth>=1366&&Math.abs(r(a).bottom-r(b).bottom)>t)out.push('calendar buttons not aligned');
     }
     return out;
    });
    for(const i of issues)failures.push(label+' '+i);
    results.push({label,issues});
    if(w===1920||w===390)await page.screenshot({path:'/tmp/sm-r0856-browser/'+label.replace(/[^\w-]/g,'_')+'.png',fullPage:true,timeout:10000});
   }catch(e){failures.push(label+' '+e.message);continue}
  }
 }
}
await page.setViewportSize({width:1920,height:1080});
await page.emulateMedia({colorScheme:'light'});
async function check(name,fn){try{await fn();console.log('PASS '+name)}catch(e){failures.push(name+' '+e.message)}}
await check('Independent landing creation in designer',async()=>{
 await page.goto(base+'?page=theme');await page.getByRole('link',{name:'+ Landingpage anlegen',exact:true}).click();
 const form=page.locator('form:has(input[name=action][value=landing_save])');
 await form.locator('input[name=title]').fill('Browser eigenständige Landingpage');
 assert.equal(await form.locator('select[name=type]').inputValue(),'0');
 await form.getByRole('button',{name:'Speichern',exact:true}).click();
 await page.waitForURL(/page=theme&theme_type=\d+/);
 await page.goto(base+'?page=theme');assert(await page.getByText('Browser eigenständige Landingpage',{exact:true}).count());
});
await check('Profile color preset, mode, advanced, contrast and preview',async()=>{
 await page.goto(base+'?page=portal_design');
 const cards=page.locator('[data-profile-preset]');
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
 const e=page.locator('.month-event').first();await e.click();await page.locator('#open-session-fields').waitFor();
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
});
await check('Table search, clear, date validation, calendar picker and sort',async()=>{
 await page.goto(base+'?page=dashboard');
 const tools=page.locator('.table-tools').first(),table=page.locator('.table-scroll table').first();
 const count=await table.locator('tbody tr').count();assert(count>0);
 await tools.locator('.table-search').fill('zz_no_such_entry_zz');
 assert.equal(await table.locator('tbody tr:not([hidden])').count(),0);
 await tools.locator('.table-reset').click();
 assert.equal(await table.locator('tbody tr:not([hidden])').count(),count);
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
});
await check('Public published page and private draft',async()=>{
 const guest=await browser.newPage();
 assert.equal((await guest.goto(base+'?public='+f.published)).status(),200);
 assert(await guest.locator('.landing-hero').count());
 assert.notEqual((await guest.goto(base+'?public='+f.unassigned)).status(),200);
 await guest.close();
});
await fs.writeFile('/tmp/sm-r0856-browser/results.json',JSON.stringify({routes:routes.size,viewports:sizes.length,schemes:2,checks:results.length,failures,errors,results},null,2));
console.log(JSON.stringify({routes:routes.size,viewports:sizes.length,schemes:2,checks:results.length,failures,errors},null,2));
await browser.close();
assert.equal(errors.length+failures.length,0);
})().catch(err=>{console.error(err);process.exit(1)});
