/* Independent reference: restore the exact original workflow HTML R08.61 and verify its SHA256 before rendering. */
const {chromium,firefox}=require('playwright');
const {PNG}=require('pngjs');
const fs=require('node:fs/promises'),zlib=require('node:zlib'),path=require('node:path');
const assert=require('node:assert/strict'),crypto=require('node:crypto');
const out='/tmp/sm-r0856-browser/design-reference';
const f=require('/tmp/sm-r0856-fixture.json');
const history=require('/tmp/sm-r0873-reference.json');
const pairs={
 dashboard:'dashboard',sessions:'sessions',bookings:'bookings',calendar:'calendar&month='+f.month,questions:'questions',contacts:'contacts',reminders:'reminders',users:'users',organization:'organization',
 'session-types':'types',topics:'topics',landingpages:'landing',activities:'audit',mail:'mail',integrations:'integrations',branding:'portal_design',profiles:'profiles','theme-designer':'theme',modules:'modules',configuration:'configuration',reports:'reports&year=all',
 'my-sessions':'my_sessions',hours:'hours',absences:'absences','organization-calendar':'organization_calendar&year=2027','my-hours':'my_hours','my-absences':'my_absences',settings:'account&section=profile','reports/sessions':'reports&year=all&report_tab=sessions','reports/participants':'reports&year=all&report_tab=participants','reports/person/p1':'reports&year=all&report_tab=participants&report_person='+history.person,'reports/session/6':'reports&year=all&report_tab=sessions&report_session='+history.occurrence,'questions/1':'?question_detail='+history.question,
 'session-types/new':'types&edit=new','session-types/1':'types&edit='+f.type,'landingpages/new':'landing&edit=new','landingpages/1':'landing&edit='+f.published,'theme-designer/offer/1':'theme&theme_type='+f.published,'profiles/new':'profiles&edit=new','profiles/1':'profiles&advisor='+f.admin,'modules/new':'modules&edit=new','landing-preview/1/original':'?preview_frame='+f.published+'&variant=draft','landing-preview/1/public':'?preview_frame='+f.published+'&variant=live'
};
const selectors={logo:['.landing-page .header .logo','.landing-page .public-header .brand-logo'],portraitPanel:['.portrait-panel','.portrait-panel'],portraitImage:['.portrait-image','.portrait-image'],hero:['.hero','.landing-hero'],headline:['#headline','#headline'],lead:['.lead','.lead'],appointment:['.appointment','.appointment'],heroCopy:['.hero-content','.hero-content'],portrait:['.portrait','.portrait'],questionForm:['.question-form','.question-form'],publicHeader:['body > header','body > header'],publicFooter:['body > footer','body > footer'],themeGrid:['.dn-theme-layout','.theme-studio'],themeSection:['.dn-element-section','.theme-element-section'],accordion:['.dn-element-accordion summary','.element-settings summary'],previewToolbar:['.dn-theme-preview-toolbar','.theme-preview-switch'],previewViewport:['.dn-r02-viewport','.theme-preview,.landing-inspection-viewport'],dialog:['dialog[open]','dialog[open]'],dialogHeading:['dialog[open] h2,dialog[open] h3,dialog[open] header strong','dialog[open] h2,dialog[open] h3,dialog[open] header strong'],sidebar:['.sidebar','.sidebar'],topbar:['.topbar','.topbar'],heading:['.page-heading h1','.page-heading h1'],panel:['.panel','.panel'],table:['table','table'],tableHeader:['thead th','thead th'],field:['main input:not([type=hidden]):not([type=checkbox]):not([type=radio]),main select','main input:not([type=hidden]):not([type=checkbox]):not([type=radio]),main select'],primary:['.page-heading :is(.primary-button,.primary-action,.save)','.page-heading :is(.primary-button,.primary-action,.save)']};
const attrs=['fontFamily','fontSize','fontWeight','lineHeight','paddingTop','paddingRight','paddingBottom','paddingLeft','borderTopWidth','borderRadius','color','backgroundColor'];
const measurements=async(page,which)=>page.evaluate(({selectors,attrs,which})=>{const out={};for(const [name,sel] of Object.entries(selectors)){const e=[...document.querySelectorAll(sel[which])].find(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');if(!e)continue;const s=getComputedStyle(e),r=e.getBoundingClientRect();out[name]={left:Math.round(r.left),top:Math.round(r.top),width:Math.round(r.width),height:Math.round(r.height)};for(const k of attrs)out[name][k]=s[k];}return out},{selectors,attrs,which});
// Compare actual rendered RGBA values, not screenshot file bytes. Data and portrait
// fixture differences are intentionally NOT ignored or counted as a pass.
const pixelDifference=require('./rgba_difference.cjs');
// Remote-only review: publish small, unmasked side-by-side crops of
// explicitly selected synthetic fixture components. Original PNG evidence
// remains intact in the artifact; these thumbnails are for human inspection
// and never count as equality or replace the pixel gate.
function visualReview(label,reference,actual){
 const source=PNG.sync.read(reference),target=PNG.sync.read(actual);
 let scale=Math.min(1,520/Math.max(source.width,target.width),680/Math.max(source.height,target.height)),encoded='';
 for(let attempt=0;attempt<4;attempt++){
   const widths=[source,target].map(p=>Math.max(1,Math.round(p.width*scale))),heights=[source,target].map(p=>Math.max(1,Math.round(p.height*scale)));
   const gap=8,pair=new PNG({width:widths[0]+widths[1]+gap,height:Math.max(...heights)});
   pair.data.fill(255);
   [source,target].forEach((p,index)=>{const left=index?widths[0]+gap:0;for(let y=0;y<heights[index];y++)for(let x=0;x<widths[index];x++){
     const sx=Math.min(p.width-1,Math.floor((x+.5)*p.width/widths[index])),sy=Math.min(p.height-1,Math.floor((y+.5)*p.height/heights[index]));
     const from=(sy*p.width+sx)*4,to=(y*pair.width+left+x)*4;pair.data[to]=p.data[from];pair.data[to+1]=p.data[from+1];pair.data[to+2]=p.data[from+2];pair.data[to+3]=p.data[from+3];
   }});
   encoded=PNG.sync.write(pair,{deflateLevel:9}).toString('base64');if(encoded.length<=160000)break;scale*=.78;
 }
 if(encoded.length>160000){console.log('VISUAL_REVIEW_SKIP '+label+' size='+encoded.length);return;}
 const chunks=encoded.match(/.{1,2048}/g)||[];for(let i=0;i<chunks.length;i++)console.log('VISUAL_REVIEW '+label+' '+(i+1)+'/'+chunks.length+' '+chunks[i]);
}
// Diagnose genuine raw public-page pixel deltas at native scale. Keep
// the original unmodified screenshots and the exact same pixel gate.
function reviewPublicTiles(label,reference,actual){
 const a=PNG.sync.read(reference),b=PNG.sync.read(actual);
 if(a.width!==b.width||a.height!==b.height)return;
 const regions=[];
 for(let y=0;y<a.height;y+=200)for(let x=0;x<a.width;x+=320){
   const w=Math.min(320,a.width-x),h=Math.min(200,a.height-y);
   let changed=0,absolute=0;
   for(let j=y;j<y+h;j++)for(let k=x;k<x+w;k++){
     const pos=(j*a.width+k)*4;let delta=0;
     for(let c=0;c<4;c++)delta+=Math.abs(a.data[pos+c]-b.data[pos+c]);
     if(delta){changed++;absolute+=delta;}
   }
   if(changed)regions.push({x,y,w,h,changed,absolute});
 }
 regions.sort((a,b)=>b.absolute-a.absolute);
 console.log('PUBLIC PIXEL REGIONS '+JSON.stringify({label,regions:regions.slice(0,12)}));
 const crop=(im,r)=>{const c=new PNG({width:r.w,height:r.h});PNG.bitblt(im,c,r.x,r.y,r.w,r.h,0,0);return PNG.sync.write(c);};
 for(const [i,r] of regions.slice(0,3).entries())visualReview(label+'-tile-'+i+'-'+r.x+'-'+r.y,crop(a,r),crop(b,r));
}
(async()=>{
 await fs.mkdir(out,{recursive:true});
 const source=await fs.readFile(path.join(__dirname,'design_reference_r0861.html.gz.b64'),'utf8');
 const portraitDir=path.join(__dirname,'reference_original_portrait');
 const chunks=(await fs.readdir(portraitDir)).filter(x=>/^\d{2}\.b64$/.test(x)).sort();
 assert.equal(chunks.length,8,'original portrait transfer chunks');
 const portrait=(await Promise.all(chunks.map(x=>fs.readFile(path.join(portraitDir,x),'utf8')))).join('');
 const original=zlib.gunzipSync(Buffer.from(source.trim(),'base64')).toString('utf8').replaceAll('data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7','data:image/png;base64,'+portrait);
 const sourceSHA256=crypto.createHash('sha256').update(original).digest('hex');
 assert.equal(sourceSHA256,'8776f317fa9253234c4ce0379bec3dcabd030393ea2093cc58ffbefd2589f74a','exact approved source');
 const file=out+'/reference.html';await fs.writeFile(file,original);
 const browser=process.env.QA_BROWSER==='firefox'?await firefox.launch({headless:true}):await chromium.launch({headless:true,executablePath:process.env.CHROME_BIN,args:['--no-sandbox','--disable-dev-shm-usage']});
 const actual=await browser.newPage({viewport:{width:1920,height:1080}}),ref=await browser.newPage({viewport:{width:1920,height:1080}});
 const base='http://127.0.0.1:8765/';
 await actual.goto(base);await actual.locator('input[name=email]').fill('webadmin@example.invalid');await actual.locator('input[name=password]').fill('CI-web-only-password-123!');await actual.locator('form:has(input[name=action][value=login]) button.save').click();await actual.locator('.app-shell').waitFor();
 {
   await actual.goto(base+'?page=users');
   assert.equal(await actual.locator('.navigation a[href^="?page=account"]').count(),0);
   const own=actual.locator('tbody tr:not(:has(a[href*="reset_user="])) a[href^="?page=users&edit="]').first();
   await own.click();
   const shortcuts=actual.locator('#user-shortcuts');
   assert.equal(await shortcuts.locator('a[href="?page=account"]').count(),1);
   await shortcuts.locator('a[href$="#account-password"]').click();
   await actual.locator('#account-password input[name="old"]').waitFor();
   assert.equal(await actual.locator('.navigation [aria-current=page]').innerText().then(x=>x.includes('Benutzer & Rollen')),true);
   console.log('USER SETTINGS PASS: personal access via users, no duplicate sidebar item');
 }
 // The historical seed includes both individual participants and meetings.
 {
 const page=actual;
 await page.goto(base+'?page=reports&year=all');
 const overviewFilters=await page.locator('.report-filter').evaluate(form=>Object.fromEntries(new FormData(form)));
 for(const detail of ['report_session','report_person']){
   const overviewRecord=page.locator('tbody a[href*="'+detail+'="]:visible').first();
   await overviewRecord.click();
   await page.locator('.report-detail-shell').waitFor();
   assert.equal(new URL(page.url()).searchParams.get('via_overview'),'1');
   if(detail==='report_person'){
     const original=new URL(page.url()).searchParams.get('report_person');
     const heading=page.locator('.page-heading-actions');
     await page.locator('tbody a[href*="report_session="]:visible').first().click();
     const meeting=new URL(page.url()).searchParams.get('report_session');
     assert.ok(meeting);
     await page.locator('tbody a[href*="report_person="]:visible').first().click();
     await heading.getByRole('link',{name:/Zur Sprechstunde/}).click();
     assert.equal(new URL(page.url()).searchParams.get('report_session'),meeting);
     await heading.getByRole('link',{name:/Zum Teilnehmerverlauf/}).click();
     assert.equal(new URL(page.url()).searchParams.get('report_person'),original);
   }
   await page.locator('.page-heading-actions').getByRole('link',{name:/Zur Übersicht/}).click();
   await page.locator('.report-kpis').waitFor();
   assert.equal(await page.locator('.report-tabs [aria-current=page]').innerText(),'Übersicht');
   assert.deepEqual(await page.locator('.report-filter').evaluate(form=>Object.fromEntries(new FormData(form))),overviewFilters);
 }

 console.log('REPORT OVERVIEW RETURN PASS: both detail routes retain tab and filter values');
 }
 const approvedMobileHeadings=[];
 const listColumnAudit=[],listRowAudit=[];
 const results=[],recordLayouts=[],semanticActions=[],headerComponents=[],structuralGeometry={cases:[],failures:[]};
 const recordLayout=async(page,which)=>page.evaluate(which=>{
   const form=document.querySelector(which===0?'.r53-record-form':'.panel>.form:has(>fieldset.r52-section)');
   if(!form)return null;
   const panel=form.closest('.panel'),origin=panel.getBoundingClientRect();
   const rect=e=>{const r=e.getBoundingClientRect(),s=getComputedStyle(e);return {x:Math.round((r.x-origin.x)*100)/100,y:Math.round((r.y-origin.y)*100)/100,w:Math.round(r.width*100)/100,h:Math.round(r.height*100)/100,font:s.fontSize,weight:s.fontWeight,radius:s.borderRadius};};
   return {panel:{x:origin.x,y:origin.y,w:origin.width,h:origin.height},sections:[...form.querySelectorAll(':scope>fieldset.r52-section')].map(section=>({
     title:section.querySelector('legend')?.textContent.trim(),box:rect(section),
     fields:[...section.querySelectorAll('input:not([type=hidden],[type=file],[type=checkbox],[type=radio]),select,textarea')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden').map(e=>{
       const label=e.closest('label')||e.closest('.form-field')?.querySelector('label');
       return {name:e.name,label:label?[...label.childNodes].filter(n=>n.nodeType===3).map(n=>n.textContent).join(' ').trim():'',control:rect(e),labelBox:label?rect(label):null};
     })
   }))};
 },which);
 for(const [w,h] of [[1920,1080],[390,844]]){
   await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
   for(const [r,a] of Object.entries(pairs)){
     const id=w+'-'+r.replaceAll('/','-');
     try{
       await actual.setViewportSize({width:w,height:h});
       await ref.goto('file://'+file+'#'+r);await ref.reload();await ref.evaluate(()=>{readRoute();render();document.querySelectorAll(".dn-demo").forEach(e=>e.style.display="none");});const standalone=r.endsWith('/original')||r.endsWith('/public');
       let refContent=ref,actualContent=actual;
       if(standalone){
         await ref.locator('#approval-frame').waitFor({state:'visible',timeout:4000});
         refContent=await (await ref.locator('#approval-frame').elementHandle()).contentFrame();
         assert.ok(refContent,'reference public frame');
         await refContent.locator('#headline').waitFor({state:'visible',timeout:5000});
         const [rw,rh]=await refContent.evaluate(()=>[innerWidth,innerHeight]);
         await actual.setViewportSize({width:rw,height:rh});
       }else await ref.locator('.page-heading h1').first().waitFor({state:'visible',timeout:3000});
       const res=await actual.goto(base+(a.startsWith('?')?a:'?page='+a));assert.equal(res.status(),200);
       await actual.locator(standalone?'#headline':'.app-shell').waitFor({timeout:4000});
       await Promise.all([actual,ref].map(async p=>{
         await p.mouse.move(1,1);
         await p.evaluate(async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));});
       }));
       // New document/hash navigation must be compared from the same real
       // scroll location, not from a restored scroll position of a previous route.
       if(!standalone)await Promise.all([refContent,actualContent].map(p=>p.evaluate(()=>{window.scrollTo({top:0,left:0,behavior:'instant'});if(document.scrollingElement){document.scrollingElement.scrollTop=0;document.scrollingElement.scrollLeft=0;}})));
       const logicalViewports=standalone?{reference:await refContent.evaluate(()=>[innerWidth,innerHeight]),actual:await actualContent.evaluate(()=>[innerWidth,innerHeight])}:undefined;
       if(['session-types/new','session-types/1','landingpages/new','landingpages/1','profiles/new','profiles/1'].includes(r)){
         await Promise.all([ref.evaluate(()=>document.fonts.ready),actual.evaluate(()=>document.fonts.ready)]);
         const [referenceLayout,actualLayout]=await Promise.all([recordLayout(ref,0),recordLayout(actual,1)]);
         recordLayouts.push({route:r,width:w,referenceLayout,actualLayout});
         if(r==='profiles/new'){
           const describe=async (p,selector)=>p.locator(selector).first().evaluate(form=>{
            const root=form.closest('.panel').getBoundingClientRect();
            return [...form.querySelectorAll(':scope>fieldset,:scope>.actions,:scope>.r53-form-actions,.r53-graph-bar,.advisor-graph-check,fieldset:last-of-type input:not([type=hidden]),fieldset:last-of-type select')].map(n=>{
             const b=n.getBoundingClientRect(),s=getComputedStyle(n);
             return [n.name||n.querySelector('legend')?.textContent||n.className,b.x-root.x,b.y-root.y,b.width,b.height,s.padding,s.gap];
            });
           });
           const source=await describe(ref,'.r53-record-form'),target=await describe(actual,'#advisor-create form');
           const issues=[];
           if(source.length!==target.length||source.length!==12)issues.push('Missing advisor controls');
           for(const [i,expected] of source.entries()){
             const found=target[i];
             if(!found||expected.slice(1,5).some((v,j)=>Math.abs(found[j+1]-v)>1))issues.push({i,expected,found});
           }
           if(Math.abs(referenceLayout.panel.h-actualLayout.panel.h)>1)issues.push('Advisor panel height');
           console.log('ADVISOR SECTION FLOW '+JSON.stringify({w,source,target,panel:[referenceLayout.panel.h,actualLayout.panel.h],issues}));
           if(issues.length)structuralGeometry.failures.push({route:r,width:w,component:'advisor-section-flow',issues});
         }
         if(r.startsWith('landingpages/')){
           const more=actual.locator('details.landing-more');
           const extraHeight=actualLayout.panel.h-referenceLayout.panel.h;
           const issues=[];
           if(await more.count()!==1||await more.evaluate(e=>e.open)||extraHeight>100||extraHeight<0)issues.push('Additional landing controls');
           if(w===390){
             for(const width of [320,390]){
               await actual.setViewportSize({width,height:h});
               const footer=await more.evaluate(el=>[el.querySelector('summary'),...el.nextElementSibling.querySelectorAll('a,button')].map(e=>{
                 const b=e.getBoundingClientRect();
                 return [e.innerText,b.left,b.right,b.top,b.bottom,e.scrollWidth-e.clientWidth,e.scrollHeight-e.clientHeight];
               }));
               console.log('MOBILE LANDING FOOTER '+JSON.stringify({r,width,extraHeight,footer}));
               if(footer.length!==4||footer.some(([,l,x,t,b,dx,dy])=>l<0||x>width||b-t<41||dx>1||dy>1)
                 ||footer[0][2]>footer[1][1]||footer[2][2]>footer[3][1]||footer[0][4]>footer[2][3]
                 ||Math.abs(footer[0][3]-footer[1][3])>1||Math.abs(footer[2][3]-footer[3][3])>1)issues.push({width,footer});
             }
             if(Math.abs(extraHeight)>1)issues.push({extraHeight});
           }
           if(w===1920){
             const footer=await more.evaluate(el=>{
               const summary=el.querySelector('summary').getBoundingClientRect();
               const cancel=el.nextElementSibling.querySelector('.cancel').getBoundingClientRect();
               return {top:summary.top-cancel.top,bottom:summary.bottom-cancel.bottom,gap:cancel.left-summary.right};
             });
             console.log('LANDING FOOTER '+JSON.stringify({r,w,extraHeight,footer}));
             if(extraHeight>1||Math.abs(footer.top)>1||Math.abs(footer.bottom)>1||footer.gap<8)issues.push({footer,extraHeight});
           }
           await more.locator('summary').click();
           const visible=await more.evaluate(el=>{
             const b=el.getBoundingClientRect();
             return [...el.querySelectorAll('input,select,button')].map(n=>{
               const r=n.getBoundingClientRect();
               return {name:n.name||n.textContent.trim(),ok:r.width>0&&r.height>0&&r.left>=b.left-1&&r.right<=b.right+1};
             });
           });
           await more.locator('summary').click();
           if(!visible.some(n=>n.name==='type')||!visible.some(n=>n.name==='section_2')||visible.some(n=>!n.ok))issues.push(visible);
           console.log('LANDING ADVANCED CONTROLS '+JSON.stringify({r,w,extraHeight,controls:visible.length,issues}));
           if(issues.length)structuralGeometry.failures.push({route:r,width:w,component:'landing-advanced',issues});
           await actual.evaluate(()=>window.scrollTo(0,0));
         }
         if(r.startsWith('session-types/')){
           const buttons=await actual.locator('#type-editor > .actions > :is(a,button)').evaluateAll(es=>es.map(e=>{const b=e.getBoundingClientRect();return [b.x,b.y,b.width,b.height]}));
           console.log('TYPE RECORD '+JSON.stringify({route:r,w,buttons,expected:referenceLayout.panel.h,actual:actualLayout.panel.h}));
           if(Math.abs(referenceLayout.panel.h-actualLayout.panel.h)>0.5)throw Error('Type editor panel height differs at '+w);
           if(buttons.length!==2||Math.abs(buttons[0][1]-buttons[1][1])>1||buttons[0][0]+buttons[0][2]>buttons[1][0])throw Error('Type editor footer misaligned at '+w);
         }
       }
       if(r==='organization'){
         const measure=async(page,source)=>page.evaluate(source=>{
           const form=document.querySelector(source?'#organization-form':'.panel>.form:has(>input[name=action][value=organization])');
           const metric=(e,origin)=>{const r=e.getBoundingClientRect(),c=getComputedStyle(e);return {x:r.x-origin.x,y:r.y-origin.y,w:r.width,h:r.height,font:c.fontSize,weight:c.fontWeight,padding:c.padding,gap:c.gap,display:c.display};};
           return [...form.querySelectorAll(':scope>fieldset')].map(fieldset=>{
             const origin=fieldset.getBoundingClientRect();
             return {section:fieldset.querySelector('legend').textContent,box:metric(fieldset,origin),legend:metric(fieldset.querySelector('legend'),origin),fields:[...fieldset.querySelectorAll('input:not([type=hidden]),select')].map(e=>({name:e.name,tag:e.tagName,control:metric(e,origin),label:metric(e.closest('label')||e.closest('.form-field').querySelector('label'),origin)}))};
           });
         },source);
         const [source,target]=await Promise.all([measure(ref,true),measure(actual,false)]);
         const issues=[];
         const orgBoxes=p=>p.evaluate(()=>{
           const form=document.querySelector('#organization-form,form:has(>input[name=action][value=organization])');
           const head=form.closest('.panel').querySelector('.panel-header');
           return {title:head.innerText,header:head.getBoundingClientRect().height,formPadding:getComputedStyle(form).paddingTop,fieldOffset:form.querySelector('input:not([type=hidden])').getBoundingClientRect().top-head.getBoundingClientRect().top};
         });
         const [master,live]=await Promise.all([orgBoxes(ref),orgBoxes(actual)]);
         console.log('COMPANY PANEL METRICS '+JSON.stringify({w,master,live}));
         const companyFlow=async page=>page.evaluate(()=>{
           const form=document.querySelector('#organization-form,form:has(>input[name=action][value=organization])');
           const rect=n=>{const b=n.getBoundingClientRect(),s=getComputedStyle(n);return [b.x,b.y-form.closest('.panel').getBoundingClientRect().top,b.width,b.height,s.padding,s.gap,s.margin,s.lineHeight];};
           return [form.closest('.panel'),form,...form.querySelectorAll('fieldset,.structured-form-grid,input:not([type=hidden]),select,button')].map(n=>[n.name||n.tagName,...rect(n)]);
         });
         const expectedFlow=await companyFlow(ref),realFlow=await companyFlow(actual);
         const offsets=expectedFlow.flatMap((row,i)=>i===1?[]:row.slice(1,5).flatMap((value,j)=>Math.abs(realFlow[i]?.[j+1]-value)>1?[{name:row[0],dimension:j,reference:value,actual:realFlow[i]?.[j+1]}]:[]));
         console.log('COMPANY FIELD FLOW '+JSON.stringify({w,source:expectedFlow,target:realFlow,offsets}));
         if(offsets.length)issues.push({reason:'Organization panel, controls and submit alignment',offsets});
         if(source.length!==target.length||source.some((group,i)=>group.fields.length!==target[i]?.fields.length))issues.push({reason:'Company field count'});
         const brandBoxes=await actual.locator('form:has(input[value=organization_display_name])').evaluate(form=>{
           const items=[...form.querySelectorAll('input:not([type=hidden]),button')].map(n=>n.getBoundingClientRect());
           return items.length===3&&items.every((r,i)=>r.width>0&&r.left>=0&&r.right<=innerWidth&&items.slice(0,i).every(b=>b.right<=r.left||r.right<=b.left||b.bottom<=r.top||r.bottom<=b.top));
         });
         if(!brandBoxes)issues.push({reason:'Display name controls overlap or exceed viewport'});
         if(master.header!==live.header||Math.abs(master.fieldOffset-live.fieldOffset)>1)issues.push({reason:'Company title or first field offset',master,live});
         const controls=await actual.locator('.organization-design-links').evaluate(nav=>{
           const area=nav.getBoundingClientRect();
           const boxes=[...nav.querySelectorAll('a')].map(e=>e.getBoundingClientRect());
           return boxes.length===2&&boxes.every(b=>b.width>0&&b.height>0&&b.left>=area.left&&b.right<=area.right+0.5)&&(boxes[1].left>=boxes[0].right+7||boxes[1].top>=boxes[0].bottom+7);
         });
         if(!controls)issues.push({reason:'Organization design actions overlap, overflow or missing'});
         for(const [section,sourceName,targetName] of [[0,'region','company_region'],[1,'timezone','timezone']]){
           const a=source[section].fields.find(f=>f.name===sourceName),b=target[section].fields.find(f=>f.name===targetName);
           if(a?.tag!=='SELECT'||b?.tag!=='SELECT')issues.push({reason:'Missing original organization select',source:a,target:b});
         }
         structuralGeometry.cases.push({route:r,width:w,component:'organization-fields',source,target,issues});
         if(issues.length)structuralGeometry.failures.push({route:r,width:w,component:'organization-fields',issues});
       }
       if(r==='landingpages/1'){
         // Inspect equivalent controls in the unchanged publication component.
         // The live page legitimately exposes additional publication operations.
         const publication=(page,source)=>page.evaluate(source=>{
           const root=document.querySelector(source?'.r53-public-row':'.landing-link-bar'),group=root.querySelector(source?'.r53-url-group':'.landing-url-group'),actions=root.querySelector(source?'.r53-link-actions':'.inline-actions'),origin=root.getBoundingClientRect();
           const measure=e=>{const r=e.getBoundingClientRect(),c=getComputedStyle(e);return {x:r.x-origin.x,y:r.y-origin.y,w:r.width,h:r.height,font:c.fontSize,weight:c.fontWeight,line:c.lineHeight,color:c.color,background:c.backgroundColor,border:c.border,borderRadius:c.borderRadius,padding:c.padding};};
           const input=group.querySelector('input'),copy=group.querySelector('button'),status=actions.querySelector(source?'.status-badge':'.badge'),label=root.querySelector('label');
           return {panel:measure(root.closest('.panel')),root:measure(root),group:measure(group),copy:measure(copy),input:measure(input),label:measure(label),status:status?{text:status.textContent.trim(),...measure(status)}:null,gap:getComputedStyle(group).gap,columns:getComputedStyle(group).gridTemplateColumns.split(/\s+/).length,actionGap:getComputedStyle(actions).gap,actionAlign:getComputedStyle(actions).justifyContent};
         },source);
         const [source,target]=await Promise.all([publication(ref,true),publication(actual,false)]),problems=[];
         for(const key of ['x','y','w','h']){
           const outer=block=>block.panel[key]-(key==='h'?block.root.h:0);
           if(Math.abs(outer(source)-outer(target))>1)problems.push({part:'publication frame',property:key,source:outer(source),target:outer(target)});
         }
         for(const k of ['gap','columns','actionGap','actionAlign'])if(source[k]!==target[k])problems.push({part:'publication component',property:k,source:source[k],target:target[k]});
         for(const part of ['copy','input','label']){
           for(const k of ['font','weight','line','color','background','borderRadius','padding'])if(source[part][k]!==target[part][k])problems.push({part,property:k,source:source[part][k],target:target[part][k]});
           for(const k of ['x','y','w','h'])if(Math.abs(source[part][k]-target[part][k])>1)problems.push({part,property:k,source:source[part][k],target:target[part][k]});
         }
         for(const k of ['font','line','w'])if(source.root[k]!==target.root[k])problems.push({part:'publication root',property:k,source:source.root[k],target:target.root[k]});
         if(source.status&&target.status&&source.status.text===target.status.text){
           // Retain accessible stronger green text in production; do not
           // replace the live status with the reference's example value.
           for(const k of ['font','weight','line','background','borderRadius','padding'])if(source.status[k]!==target.status[k])problems.push({part:'publication status',property:k,source:source.status[k],target:target.status[k]});
           for(const k of ['w','h'])if(Math.abs(source.status[k]-target.status[k])>1)problems.push({part:'publication status',property:k,source:source.status[k],target:target.status[k]});
         }
         if(!target.status||!['Entwurf','Veröffentlicht','Änderungen offen'].includes(target.status.text))problems.push({part:'publication status',reason:'missing or invalid',target:target.status});
         structuralGeometry.cases.push({route:r,width:w,component:'publication-panel',reference:source,production:target,problems});
         if(problems.length)structuralGeometry.failures.push({route:r,width:w,component:'publication-panel',problems});
         console.log('LANDING PUBLICATION PANEL '+JSON.stringify({width:w,source,target,problems}));
         const rail=await actual.locator('.landing-link-bar>.inline-actions').evaluate(root=>{
           const box=root.getBoundingClientRect();
           const controls=[...root.querySelectorAll('a,button,.badge')].filter(n=>n.getClientRects().length).map(n=>{
             const r=n.getBoundingClientRect();
             return {label:n.textContent.trim(),x:r.x-box.x,y:r.y-box.y,w:r.width,h:r.height,clipped:n.scrollWidth>n.clientWidth+1||n.scrollHeight>n.clientHeight+1};
           });
           return {width:box.width,height:box.height,controls};
         });
         const bad=rail.controls.filter((a,i)=>a.clipped||a.x<-.5||a.x+a.w>rail.width+.5||rail.controls.slice(i+1).some(b=>
           Math.min(a.x+a.w,b.x+b.w)>Math.max(a.x,b.x)+.5&&Math.min(a.y+a.h,b.y+b.h)>Math.max(a.y,b.y)+.5));
         console.log('LANDING ACTIONS',JSON.stringify({w,rail,bad}));
         assert.deepEqual(bad,[],'All landing actions and the publication badge fit');
         assert.equal(rail.controls[0].label,'Löschen','First action matches the destructive action position');
         if(w===390&&target.status?.text==='Veröffentlicht')assert.equal(target.panel.h,source.panel.h,'Mobile public link panel height');
       }
       if(r==='calendar'){
         // Record independently measured calendar styling; data/line lengths
         // differ, so whole-card heights cannot serve as typography assertions.
         const eventStyle=(page,source)=>page.evaluate(source=>{
           const items=[...document.querySelectorAll(source?'.dn-calendar .dn-event':'.unified-month-grid .calendar-event')].filter(e=>e.getClientRects().length);
           const e=items[0];if(!e)return null;
           const cs=getComputedStyle(e),rect=e.getBoundingClientRect();
           const time=items.map(item=>item.querySelector(source?'.dn-event-time':'.calendar-entry-time')).find(Boolean);
           return {count:items.length,display:cs.display,width:rect.width,height:rect.height,fontSize:cs.fontSize,lineHeight:cs.lineHeight,paddingTop:cs.paddingTop,paddingRight:cs.paddingRight,paddingBottom:cs.paddingBottom,paddingLeft:cs.paddingLeft,borderLeftWidth:cs.borderLeftWidth,borderRadius:cs.borderRadius,timeWeight:time?getComputedStyle(time).fontWeight:null};
         },source);
         const [reference,production]=await Promise.all([eventStyle(ref,true),eventStyle(actual,false)]);
         console.log('CALENDAR ENTRY GEOMETRY '+JSON.stringify({width:w,reference,production}));
         structuralGeometry.cases.push({route:r,width:w,component:'calendar-entry',reference,production});
         if(!reference||!production||production.display!=='block')structuralGeometry.failures.push({route:r,width:w,component:'calendar-entry',reference,production});
         else if(w===1920){
           const properties=['fontSize','lineHeight','paddingTop','paddingRight','paddingBottom','paddingLeft','borderLeftWidth','borderRadius'];
           const differences=properties.filter(k=>{if(reference[k]===production[k])return false;const x=parseFloat(reference[k]),y=parseFloat(production[k]);return !Number.isFinite(x)||!Number.isFinite(y)||Math.abs(x-y)>0.5;});
           if(Math.abs(reference.width-production.width)>0.5)differences.push('width');
           if(reference.timeWeight!==production.timeWeight||production.timeWeight!=='700')differences.push('timeWeight');
           if(differences.length)structuralGeometry.failures.push({route:r,width:w,component:'calendar-entry',differences,reference,production});
         }
       }
       if(r==='dashboard'){
         // Same component semantics, not fabricated identical appointment data:
         // measure the date heading and metadata in the two real sidebar cards.
         const get=page=>page.evaluate(()=>{
           const cards=document.querySelectorAll('.dashboard-side > .panel');
           const date=cards[0]?.querySelector('.dn-pad h2'),time=cards[0]?.querySelector('.dn-pad p'),note=cards[0]?.querySelector('.dn-pad p.dn-muted'),absence=cards[1]?.querySelector('.dn-pad p');
           const style=e=>{if(!e)return null;const c=getComputedStyle(e);return {fontSize:c.fontSize,fontWeight:c.fontWeight,lineHeight:c.lineHeight,marginTop:c.marginTop,marginBottom:c.marginBottom,color:c.color};};
           return {date:style(date),time:style(time),note:style(note),absence:style(absence)};
         });
         const [reference,production]=await Promise.all([get(ref),get(actual)]);
         structuralGeometry.cases.push({route:r,width:w,component:'dashboard-side-typography',reference,production});
         const differences=[];
         for(const key of Object.keys(reference)){
           if(!reference[key]||!production[key]){differences.push(key+' missing');continue;}
           for(const prop of Object.keys(reference[key]))if(reference[key][prop]!==production[key][prop])differences.push(key+'.'+prop);
         }
         if(differences.length)structuralGeometry.failures.push({route:r,width:w,component:'dashboard-side-typography',differences,reference,production});
       }
       if(r==='questions/1'){
         const get=async(page,source)=>page.evaluate(source=>{
           const root=document.querySelector(source?'.dn-question-grid':'.question-detail-workspace');
           if(!root)return null;
           const panels=[...root.querySelectorAll('.panel')].slice(0,4).map(e=>e.getBoundingClientRect());
           return panels.slice(1).map((q,i)=>Math.round((q.top-panels[i].bottom)*100)/100);
         },source);
         const [reference,production]=await Promise.all([get(ref,true),get(actual,false)]);
         structuralGeometry.cases.push({route:r,width:w,reference,production});
         if(!reference||!production||reference.length!==3||production.length!==3||reference.some((n,i)=>Math.abs(n-production[i])>1))structuralGeometry.failures.push({route:r,width:w,reference,production});
         // The plain contact-detail table must not inherit the 16px mobile
         // management-table toolbar typographic scale.
         const contactTable=page=>page.evaluate(()=>{
           const table=document.querySelector('.dn-contact-columns');
           const header=table?.querySelector('th');if(!table||!header)return null;
           return {fontSize:getComputedStyle(table).fontSize,paddingLeft:getComputedStyle(header).paddingLeft,paddingRight:getComputedStyle(header).paddingRight};
         });
         const [referenceContact,productionContact]=await Promise.all([contactTable(ref),contactTable(actual)]);
         const questionFlow=(page,selector)=>page.locator(selector).first().evaluate(root=>{
           const origin=root.getBoundingClientRect().top;
           return [...root.querySelectorAll('.panel')].slice(0,4).map(panel=>{
             const metric=node=>{if(!node)return null;const r=node.getBoundingClientRect(),cs=getComputedStyle(node);return [r.y-origin,r.width,r.height,cs.padding,cs.lineHeight,cs.margin]};
             return {panel:metric(panel),header:metric(panel.querySelector('.panel-header,.panel-head')),body:metric(panel.querySelector('.dn-pad')),content:metric(panel.querySelector('.dn-question-text,.question-text,.dn-muted,.question-empty-notes,.dn-note,table,select')),action:metric(panel.querySelector('button,.button'))};
           });
         });
         const [originalFlow,liveFlow]=await Promise.all([questionFlow(ref,'.dn-question-grid'),questionFlow(actual,'.question-detail-workspace')]);
         console.log('QUESTION DETAIL FLOW '+JSON.stringify({width:w,originalFlow,liveFlow}));
         for(const [idx,part] of ['question','notes','contact','edit'].entries()){
           const dims=item=>[item.content[0]-item.panel[0],item.content[1],...(idx===2?item.action.slice(1,3):[item.content[2]])];
           const expected=dims(originalFlow[idx]),observed=dims(liveFlow[idx]);
           if(expected.some((value,j)=>Math.abs(value-observed[j])>1))structuralGeometry.failures.push({route:r,width:w,component:'question-'+part,expected,observed});
         }
         const summaryMetrics=page=>page.locator('.dn-question-summary').first().evaluate(el=>{
           const s=getComputedStyle(el);
           return [s.lineHeight,s.borderRadius,s.padding,s.gap,s.display,s.flexWrap,el.getBoundingClientRect().height];
         });
         const [left,right]=await Promise.all([summaryMetrics(ref),summaryMetrics(actual)]);
         // Independent same-content probe in disposable clones. Never alter either measured source node.
         const labels=await ref.locator('.dn-question-summary').first().evaluate(root=>[...root.children].map(c=>c.querySelector('small')?[c.querySelector('small').textContent,c.querySelector('strong').textContent]:[c.textContent]));
         const measureSame=page=>page.locator('.dn-question-summary').first().evaluate((el,labels)=>{
           const sample=el.cloneNode(true);
           try{
             if(sample.children.length!==labels.length)return {fieldCount:sample.children.length};
             [...sample.children].forEach((child,i)=>{
               if(labels[i].length===1)child.textContent=labels[i][0];
               else{child.querySelector('small').textContent=labels[i][0];child.querySelector('strong').textContent=labels[i][1];}
             });
             sample.style.visibility='hidden';
             el.after(sample);
             const b=sample.getBoundingClientRect();
             return {width:b.width,height:b.height,rows:[...sample.children].map(c=>{const r=c.getBoundingClientRect();return [r.left-b.left,r.top-b.top,r.width,r.height]})};
           }finally{sample.remove();}
         },labels);
         const [demo,live]=await Promise.all([measureSame(ref),measureSame(actual)]);
         console.log('SAME CONTENT QUESTION',JSON.stringify({w,demo,live}));
         const sameCase={route:r,width:w,component:'question-summary-same-content',reference:demo,production:live};
         structuralGeometry.cases.push(sameCase);
         if(!demo.rows||!live.rows||demo.rows.length!==live.rows.length||demo.width!==live.width||demo.height!==live.height||demo.rows.some((row,i)=>row.some((v,j)=>Math.abs(v-live.rows[i][j])>0.1)))structuralGeometry.failures.push(sameCase);
         const summaryCase={route:r,width:w,component:'question-summary',reference:left,production:right};
         structuralGeometry.cases.push(summaryCase);
         // Text varies between fixtures. Compare wrapping rules at both widths and the single-line desktop height.
         if(left.some((v,i)=>v!==right[i]&&(i<left.length-1||w===1920)))structuralGeometry.failures.push(summaryCase);
         console.log('QUESTION SUMMARY',JSON.stringify({w,left,right,referenceContact,productionContact}));
         structuralGeometry.cases.push({route:r,width:w,component:'question-contact-table',reference:referenceContact,production:productionContact});
         if(!referenceContact||!productionContact||Object.keys(referenceContact).some(k=>referenceContact[k]!==productionContact[k]))structuralGeometry.failures.push({route:r,width:w,component:'question-contact-table',reference:referenceContact,production:productionContact});
         const questionSelect=page=>page.evaluate(()=>{
           const el=document.querySelector('#question-form select,.question-edit-fields select');
           if(!el)return null;const s=getComputedStyle(el),b=el.getBoundingClientRect();
           return {height:b.height,paddingTop:s.paddingTop,paddingRight:s.paddingRight,paddingBottom:s.paddingBottom,paddingLeft:s.paddingLeft};
         });
         const [referenceSelect,productionSelect]=await Promise.all([questionSelect(ref),questionSelect(actual)]);
         structuralGeometry.cases.push({route:r,width:w,component:'question-edit-select',reference:referenceSelect,production:productionSelect});
         if(!referenceSelect||!productionSelect||Object.keys(referenceSelect).some(k=>referenceSelect[k]!==productionSelect[k]))structuralGeometry.failures.push({route:r,width:w,component:'question-edit-select',reference:referenceSelect,production:productionSelect});
       }
       if(r==='reports'||r.startsWith('reports/')){
         const measureTabs=page=>page.evaluate(()=>{
           const tabs=document.querySelector('.r59-tabs,.report-tabs'),panel=document.querySelector('.workspace .panel,main .panel'),heading=document.querySelector('.page-heading'),rect=e=>{if(!e)return null;const r=e.getBoundingClientRect(),s=getComputedStyle(e);return {x:r.x,y:r.y,width:r.width,height:r.height,margin:s.margin,padding:s.padding,color:s.color};};
           return {heading:rect(heading),tabs:rect(tabs),links:tabs?[...tabs.querySelectorAll('a')].map(rect):[],panel:rect(panel)};
         });
         const [referenceTabFlow,actualTabFlow]=await Promise.all([measureTabs(ref),measureTabs(actual)]);
         console.log('REPORT TAB FLOW '+JSON.stringify({route:r,width:w,reference:referenceTabFlow,actual:actualTabFlow}));
         if(w===390){
           const spacings=({heading,tabs,panel})=>[tabs.y-heading.y-heading.height,panel.y-tabs.y-tabs.height];
           const source=spacings(referenceTabFlow),target=spacings(actualTabFlow);
           if(source.some((v,i)=>!Number.isFinite(target[i])||Math.abs(v-target[i])>0.5))
             structuralGeometry.failures.push({route:r,width:w,component:'mobile-report-tab-spacing',source,target});
         }
         if(w===1920&&(!referenceTabFlow.tabs||!actualTabFlow.tabs||['x','y','width','height'].some(k=>Math.abs(referenceTabFlow.tabs[k]-actualTabFlow.tabs[k])>1)))structuralGeometry.failures.push({route:r,width:w,component:'report-tabs',reference:referenceTabFlow,actual:actualTabFlow});
       }
       if(r==='reports'||r.startsWith('reports/')||r==='landingpages/1'||r==='theme-designer/offer/1'){
         const tabs=page=>page.evaluate(()=>{
           const nav=document.querySelector('.r59-tabs,.report-tabs,.record-tabs[aria-label="Landingpage bearbeiten"]');
           if(!nav)return null;
           const origin=nav.getBoundingClientRect(),style=getComputedStyle(nav);
           const panel=nav.nextElementSibling,back=document.querySelector('.page-heading a.record-back,.page-heading a[href*="landingpages"],.page-heading a[href*="page=landing"]');
           const rect=panel?.getBoundingClientRect();
           return {gap:style.gap,x:origin.x,y:origin.y,panelGap:rect?rect.y-origin.bottom:null,back:back?.getAttribute('href')??null,width:origin.width,height:origin.height,overflow:document.documentElement.scrollWidth>innerWidth+2,links:[...nav.querySelectorAll('a')].map(a=>{
             const r=a.getBoundingClientRect(),s=getComputedStyle(a);
             return {label:a.textContent.trim(),x:r.x-origin.x,y:r.y-origin.y,w:r.width,h:r.height,font:s.fontSize,weight:s.fontWeight,padding:s.padding,color:s.color,border:s.borderBottomColor,active:a.matches('.is-active,[aria-current=page]'),target:a.target};
           })};
         });
         const [source,target]=await Promise.all([tabs(ref),tabs(actual)]);
         console.log('REFERENCE NAVIGATION TABS '+JSON.stringify({route:r,width:w,source,target}));
         const issues=[];
         if(!source||!target||source.links.length!==target.links.length)issues.push({source,target});
         else{
           if(source.gap!==target.gap||Math.abs(source.height-target.height)>1||target.overflow)issues.push({component:'tab-row',source,target});
           if(['landingpages/1','theme-designer/offer/1'].includes(r)){
             if(w===1920&&Math.abs(source.y-target.y)>1)issues.push({component:'landing-tab-page-position',reference:source.y,actual:target.y});
             if(source.panelGap===null||target.panelGap===null||Math.abs(source.panelGap-target.panelGap)>1)issues.push({component:'landing-tab-panel-gap',reference:source.panelGap,actual:target.panelGap});
             if(r==='theme-designer/offer/1'&&target.back!=='?page=landing')issues.push({component:'landing-designer-back-route',actual:target.back});
           }
           for(let i=0;i<source.links.length;i++){
             const a=source.links[i],b=target.links[i],delta={};
             for(const k of ['x','y','w','h','label','font','weight','padding','color','border','active','target'])if(typeof a[k]==='number'?Math.abs(a[k]-b[k])>1:a[k]!==b[k])delta[k]=[a[k],b[k]];
             if(Object.keys(delta).length)issues.push({component:'tab-link',label:a.label,delta});
           }
         }
         structuralGeometry.cases.push({route:r+'-record-tabs',width:w,source,target,issues});
         if(issues.length)structuralGeometry.failures.push({route:r,width:w,component:'navigation-tabs',issues});
       }

       if(r==='organization'){
         const measure=page=>page.evaluate(()=>{
           const input=document.querySelector('main .panel input[name=name]'),fieldset=input?.closest('fieldset'),grid=fieldset?.querySelector('.structured-form-grid');
           if(!input||!grid)return null;
           const a=input.getBoundingClientRect(),g=grid.getBoundingClientRect(),s=getComputedStyle(input);
           return {inset:a.x-g.x,width:a.width,gridWidth:g.width,height:a.height,font:s.fontSize,weight:s.fontWeight,padding:s.padding,overflow:document.documentElement.scrollWidth>innerWidth+2};
         });
         const [source,target]=await Promise.all([measure(ref),measure(actual)]);
         console.log('ORGANIZATION FIRST FIELD '+JSON.stringify({route:r,width:w,source,target}));
         const bad=!source||!target||target.overflow||Math.abs(target.width-target.gridWidth)>1||Math.abs(target.inset)>1||Math.abs(source.height-target.height)>1||source.font!==target.font||source.weight!==target.weight;
         structuralGeometry.cases.push({route:r+'-full-width-company-name',width:w,source,target});
         if(bad)structuralGeometry.failures.push({route:r,width:w,component:'company-name-field',source,target});
       }
       if(r==='hours'){
         const measureWeek=page=>page.locator('.dn-worktime-wrap').first().evaluate(grid=>{
           const form=grid.closest('form'),panel=form.closest('.panel'),rect=panel.getBoundingClientRect();
           const metric=el=>{
             const box=el.getBoundingClientRect(),style=getComputedStyle(el);
             return [box.x-rect.x,box.y-rect.y,box.width,box.height,style.lineHeight,style.margin,style.padding];
           };
           return {panel:metric(panel),header:metric(panel.querySelector('.panel-header,.panel-head')),form:metric(form),label:metric(form.querySelector('legend,label')),grid:metric(grid),hint:metric(grid.nextElementSibling),actions:metric(form.querySelector('.form-actions,.actions')),save:metric(form.querySelector('button.save,button[type=submit]'))};
         });
         const [source,target]=await Promise.all([measureWeek(ref),measureWeek(actual)]);
         for(const part of ['panel','header','form','label','grid','hint','actions','save']){
           if(source[part].slice(0,4).some((value,index)=>Math.abs(value-target[part][index])>1))
             structuralGeometry.failures.push({route:r,width:w,component:'organization-week-'+part,source:source[part],target:target[part]});
         }
         console.log('ORGANIZATION WEEK FLOW '+JSON.stringify({width:w,source,target}));
         structuralGeometry.cases.push({route:'organization-week-flow',width:w,reference:source,production:target});
       }
       if(r==='organization-calendar'){
         const cards=async(page)=>page.locator('.calendar-policy-grid').first().evaluate(e=>{
           const g=e.getBoundingClientRect(),f=e.closest('form'),fs=getComputedStyle(f),fr=f.getBoundingClientRect();
           const panel=e.closest('.panel'),header=panel.querySelector('.panel-header,.panel-head'),button=f.querySelector('button[type=submit],.actions>button.save'),pr=panel.getBoundingClientRect(),hr=header?.getBoundingClientRect(),br=button?.getBoundingClientRect();
           return {panelHeight:pr.height,gridInsetX:g.x-pr.x,gridInsetY:g.y-pr.y,headerGap:hr?g.y-hr.bottom:null,buttonInsetY:br?pr.bottom-br.bottom:null,buttonGap:br?br.top-g.bottom:null,buttonHeight:br?.height,formMargin:fs.margin,formPadding:fs.padding,width:g.width,formContentWidth:fr.width-parseFloat(fs.paddingLeft)-parseFloat(fs.paddingRight)-parseFloat(fs.borderLeftWidth)-parseFloat(fs.borderRightWidth),cards:[...e.querySelectorAll('.calendar-toggle-card')].map(c=>{const r=c.getBoundingClientRect();return {x:r.x-g.x,y:r.y-g.y,width:r.width,height:r.height};})};
         });
         const [referenceCards,productionCards]=await Promise.all([cards(ref),cards(actual)]);
         const fullWidth=Math.abs(productionCards.width-productionCards.formContentWidth)<=2&&Math.abs(referenceCards.width-productionCards.width)<=2;
         const sameDesktop=w!==1920||referenceCards.cards.every((c,i)=>Math.abs(c.width/referenceCards.width-productionCards.cards[i].width/productionCards.width)<.025&&Math.abs(c.height-productionCards.cards[i].height)<=2);
         const mobileFull=w>520||productionCards.cards.every(c=>Math.abs(c.width-productionCards.width)<=2);
         structuralGeometry.cases.push({route:'calendar-policy-cards',width:w,reference:referenceCards,production:productionCards});
         console.log('CALENDAR POLICY FLOW '+JSON.stringify({width:w,reference:referenceCards,actual:productionCards}));
         const spacingMatches=referenceCards.formPadding===productionCards.formPadding&&referenceCards.formMargin===productionCards.formMargin&&['gridInsetX','gridInsetY','buttonInsetY','buttonGap','buttonHeight','width'].every(k=>Math.abs(referenceCards[k]-productionCards[k])<=1);
         const cardsMatch=referenceCards.cards.length===productionCards.cards.length&&referenceCards.cards.every((c,i)=>['x','y','width','height'].every(k=>Math.abs(c[k]-productionCards.cards[i][k])<=1));
         if(!spacingMatches||!cardsMatch||!fullWidth||!sameDesktop||!mobileFull||Math.abs(referenceCards.headerGap-productionCards.headerGap)>2||Math.abs(referenceCards.panelHeight-productionCards.panelHeight)>2||productionCards.cards.length!==2)structuralGeometry.failures.push({route:'calendar-policy-cards',width:w,reference:referenceCards,production:productionCards});
         const v=await actual.locator('.calendar-year-form').evaluate(e=>{
           const input=e.querySelector('input[name=year]').getBoundingClientRect(),button=e.querySelector('button').getBoundingClientRect(),form=e.getBoundingClientRect();
           return {inputWidth:input.width,formWidth:form.width,centerDifference:Math.abs(input.top+input.height/2-button.top-button.height/2),inputBottom:input.bottom,buttonTop:button.top,overflow:document.documentElement.scrollWidth>innerWidth+2};
         });
         structuralGeometry.cases.push({route:r,width:w,production:v});
         if(v.overflow||(w>=850?(v.centerDifference>1||v.inputWidth<v.formWidth*.7):(v.buttonTop<v.inputBottom-1)))structuralGeometry.failures.push({route:r,width:w,production:v});
       }
       if(!standalone)await Promise.all([refContent,actualContent].map(p=>p.evaluate(()=>{window.scrollTo({top:0,left:0,behavior:'instant'});if(document.scrollingElement){document.scrollingElement.scrollTop=0;document.scrollingElement.scrollLeft=0;}})));
       if(r==='theme-designer/offer/1'){
         const inspect=page=>page.evaluate(sel=>[...document.querySelectorAll(sel)]
           .filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden')
           .filter((e,i)=>i===0||!e.closest('details:not([open])'))
           .slice(0,4).map(e=>({name:e.name||e.id,collapsed:!!e.closest('details:not([open])'),top:Math.round(e.getBoundingClientRect().top)})),selectors.field[0]);
         console.log('DESIGNER FIELD POSITIONS',JSON.stringify({w,reference:await inspect(refContent),actual:await inspect(actualContent)}));
       }
       const m=await measurements(refContent,0),n=await measurements(actualContent,1),diffs=[];
       if(w===1920&&['activities','settings'].includes(r)){
         for(const prop of ['left','width','top','height']){
           if(!m.heading||!n.heading||m.heading[prop]!==n.heading[prop])
             structuralGeometry.failures.push({route:r,width:w,component:'original heading bounds',prop,reference:m.heading,actual:n.heading});
         }
       }
       if(r==='theme-designer/offer/1'){
         const measureEditor=root=>root.evaluate(e=>{
           const box=e.getBoundingClientRect(),editor=e.querySelector('form'),actions=editor.querySelector('.unified-theme-actions,.dn-approval-actions:last-child');
           const rail=editor.querySelector(':scope > .dn-approval-actions,:scope > .unified-theme-actions')||actions;
           const controls=[...rail.querySelectorAll('button,a')].map(node=>{
             const css=getComputedStyle(node),r=node.getBoundingClientRect(),parent=rail.getBoundingClientRect();
             return {text:node.textContent.trim(),right:parent.right-r.right,top:r.top-parent.top,width:r.width,height:r.height,font:css.fontSize,weight:css.fontWeight,padding:css.padding,border:css.border,radius:css.borderRadius,background:css.backgroundColor,color:css.color,line:css.lineHeight,flex:css.flex};
           });
           return {controls,editor:editor.getBoundingClientRect().height,rail:rail.getBoundingClientRect().height,railY:rail.getBoundingClientRect().y-box.y,preview:e.querySelector('aside,.dn-theme-preview').getBoundingClientRect().height};
         });
         const pair=await Promise.all([measureEditor(refContent.locator('.dn-theme-layout').first()),measureEditor(actualContent.locator('.theme-studio').first())]);
         console.log('DESIGNER GRID RAIL '+JSON.stringify({w,pair}));
         if(Math.abs(pair[0].preview-pair[1].preview)>1)structuralGeometry.failures.push({route:r,width:w,component:'designer-preview-height',pair});
         if(pair[0].controls.length!==2||pair[0].controls.some((button,i)=>button.text!==pair[1].controls[i]?.text))structuralGeometry.failures.push({route:r,width:w,component:'designer-action-labels',pair});
         for(const [idx,control] of pair[0].controls.entries()){
           for(const [key,value] of Object.entries(control)){
             const observed=pair[1].controls[idx]?.[key];
             if(typeof value==='number'?typeof observed!=='number'||Math.abs(value-observed)>0.5:value!==observed)
               structuralGeometry.failures.push({route:r,width:w,component:'designer-action',idx,key,value,observed});
           }
         }
         if(['editor','rail','railY'].some(key=>Math.abs(pair[0][key]-pair[1][key])>1))structuralGeometry.failures.push({route:r,width:w,component:'designer-save-actions',pair});
         if(w===1920&&['panel','themeGrid'].some(key=>Math.abs(m[key].height-n[key].height)>1))structuralGeometry.failures.push({route:r,width:w,component:'designer-height',pair});
       }
       if(r==='profiles/1'||r==='profiles/new'){
         const profileKeys=['left','width','height','paddingTop','paddingBottom','paddingLeft','paddingRight','fontSize','fontWeight'];
         if(w>850)profileKeys.push('top');
         for(const key of profileKeys)if(!m.field||!n.field||m.field[key]!==n.field[key])
           structuralGeometry.failures.push({route:r,width:w,component:'profile-input-'+key,reference:m.field?.[key],actual:n.field?.[key]});
       }
       if(r==='organization-calendar'){
         const keys=['left','width','paddingTop','paddingRight','paddingBottom','paddingLeft','lineHeight'];
         if(w>850)keys.push('top','height');
         for(const key of keys)if(!m.field||!n.field||m.field[key]!==n.field[key])
           structuralGeometry.failures.push({route:r,width:w,component:'calendar-year-'+key,reference:m.field?.[key],actual:n.field?.[key]});
       }
       if(!standalone){
         // Check actual actions inside every visible table, including nested panels.
         // A clipped scroll viewport is fine only if the overflow is reachable.
         const rowAudit=await actualContent.evaluate(()=>{
           let rows=0,controls=0;
           const issues=[];
           for(const cell of document.querySelectorAll('main table tbody td')){
             const buttons=[...cell.querySelectorAll('a[href],button')].filter(el=>el.closest('td')===cell&&el.getClientRects().length&&getComputedStyle(el).visibility==='visible');
             if(!buttons.length)continue;
             rows++;
             const rect=cell.getBoundingClientRect(),previous=[];
             for(const button of buttons){
               controls++;
               const b=button.getBoundingClientRect(),label=button.textContent.trim().slice(0,45);
               const fail=reason=>issues.push({label,reason,cell:[rect.x,rect.width],control:[b.x,b.width,b.height]});
               if(b.left<rect.left-1||b.right>rect.right+1||b.top<rect.top-1||b.bottom>rect.bottom+1)fail('outside table cell');
               if(button.clientWidth&&button.scrollWidth>button.clientWidth+1)fail('text overflow');
               if(previous.some(a=>Math.min(a.right,b.right)>Math.max(a.left,b.left)+1&&Math.min(a.bottom,b.bottom)>Math.max(a.top,b.top)+1))fail('overlap');
               previous.push(b);
               for(let ancestor=button.parentElement;ancestor;ancestor=ancestor.parentElement){
                 const style=getComputedStyle(ancestor);
                 if(style.overflowX==='visible')continue;
                 if(style.overflowX==='auto'||style.overflowX==='scroll')break;
                 const bounds=ancestor.getBoundingClientRect();
                 if(b.left<bounds.left-1||b.right>bounds.right+1){fail('clipped by '+ancestor.className);break;}
               }
             }
           }
           return {rows,controls,count:issues.length,issues:issues.slice(0,3)};
         });
         if(rowAudit.controls||r==='bookings'){
           console.log('TABLE ACTION AUDIT '+JSON.stringify({r,w,...rowAudit}));
           const result={route:r,width:w,component:'table-action-bounds',...rowAudit};
           structuralGeometry.cases.push(result);
           if(rowAudit.count||!rowAudit.controls)structuralGeometry.failures.push(result);
         }
         const controls=async(page)=>page.evaluate(()=>{
           const heading=[...document.querySelectorAll('.page-heading')].find(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');if(!heading)return [];
           const origin=heading.getBoundingClientRect();
           return [...heading.querySelectorAll('button,a')].filter(b=>!b.hidden&&b.getClientRects().length&&getComputedStyle(b).visibility!=='hidden').map(b=>{
             const css=getComputedStyle(b),q=b.getBoundingClientRect(),label=b.textContent.trim().replace(/\\s+/g,' ');
             const mark=getComputedStyle(b,'::after');
             const portable=b.getAttribute('aria-label')===label.replace(/^＋ /,'+ ')&&mark.content==='"+"'&&mark.visibility==='visible'&&mark.display!=='none'&&parseFloat(mark.width)>0&&mark.color!==mark.backgroundColor;
             return {label,portable,role:b.matches('.primary-button,.primary-action,.save')?'primary':b.matches('.danger,.dn-danger')?'danger':'secondary',
               x:Math.round((q.x-origin.x)*100)/100,y:Math.round((q.y-origin.y)*100)/100,w:Math.round(q.width*100)/100,h:Math.round(q.height*100)/100,
               font:css.fontSize,weight:css.fontWeight,radius:css.borderRadius,padding:css.padding,line:css.lineHeight,color:css.color,bg:css.backgroundColor};
           }).filter(b=>b.label);
         });
         const source=await controls(refContent),target=await controls(actualContent);
         // R08.61 contains fullwidth plus signs that render as missing-glyph
         // boxes on a minimal browser. Actual controls use universal ASCII +.
         // Match the same human action semantically, retain raw labels and
         // unmodified reference images for full pixel comparisons.
         const actionKey=label=>label.replaceAll('\uFF0B','+');
         if(target.some(x=>x.label.includes('\uFF0B')&&!x.portable))structuralGeometry.failures.push({route:r,width:w,component:'portable-add-control',reason:'Non-portable fullwidth plus',target});
         const matches=source.flatMap(a=>{
           const candidates=target.filter(b=>actionKey(b.label)===actionKey(a.label)&&b.role===a.role);
           if(candidates.length!==1||source.filter(b=>actionKey(b.label)===actionKey(a.label)&&b.role===a.role).length!==1)return [];
           const b=candidates[0],delta={};for(const k of ['x','y','w','h','font','weight','radius','padding','line','color','bg'])if(typeof a[k]==='number'?Math.abs(a[k]-b[k])>1:a[k]!==b[k])delta[k]=[a[k],b[k]];
           return [{label:a.label,role:a.role,delta}];
         });
         semanticActions.push({route:r,width:w,source:source.map(({label,role})=>({label,role})),target:target.map(({label,role})=>({label,role})),matches});
         if(w===1920&&r==='my-sessions'){
           // The untouched R08.61 script aliases pages['my-sessions'] to
           // pages.sessions, including its generic heading and description.
           // The real, separately scoped account view is explicitly named
           // "Meine Sprechstunden". Record this content difference without
           // changing either rendered page or the raw pixel comparison.
           const sourceHeading=refContent.locator('#page .page-heading:visible').filter({has:refContent.getByRole('heading',{name:'Sprechstunden',exact:true,level:1})});
           const liveHeading=actualContent.locator('main > .page-heading:visible').filter({has:actualContent.getByRole('heading',{name:'Meine Sprechstunden',exact:true,level:1})});
           const sourceDescription=await sourceHeading.locator('p').innerText({timeout:4000});
           const liveDescription=await liveHeading.locator('p').innerText({timeout:4000});
           structuralGeometry.cases.push({route:r,width:w,component:'own-sessions-heading-description',sourceDescription,liveDescription,referenceTitle:'Sprechstunden',actualTitle:'Meine Sprechstunden'});
           if(sourceDescription!=='Einzeltermine und wiederkehrende Sprechstunden verwalten.'||liveDescription!=='Ihre zugeordneten Sprechstunden und Vertretungen.')structuralGeometry.failures.push({route:r,width:w,component:'own-sessions-heading-description',sourceDescription,liveDescription});
           for(const match of matches)if(Object.keys(match.delta).length)structuralGeometry.failures.push({route:r,width:w,component:'own-sessions-header-action',label:match.label,delta:match.delta});
         }
         // Matched controls must use the same design tokens even when a
         // responsive row wraps or a record has additional authorized actions.
         if(w===390){
           for(const match of matches){
             const delta=Object.fromEntries(Object.entries(match.delta).filter(([key])=>['font','weight','radius','padding','line','color','bg','h'].includes(key)));
             if(Object.keys(delta).length)structuralGeometry.failures.push({route:r,width:w,component:'header-action-style',label:match.label,delta});
           }
         }
         if(w===1920&&['sessions','my-sessions','users','session-types','topics','landingpages','profiles','modules','reports','reports/sessions','reports/participants','reports/person/p1','reports/session/6'].includes(r)){
           const a=m.panel,b=n.panel;
           if(!a||!b||Math.abs(a.top-b.top)>1)structuralGeometry.failures.push({route:r,width:w,component:'list-panel-baseline',reference:a?.top,actual:b?.top});
         }
         // Extra typography check. Keep the original reference and the production
         // screenshots and deltas intact. Measure a disposable copy with identical text.
         if(w===390&&['my-sessions','theme-designer','organization-calendar','questions/1'].includes(r)){
           const readHeading=(node,copy)=>{
             const original=node.closest('.page-heading');
             const header=copy?original.cloneNode(true):original;
             const heading=header.querySelector('h1'),description=header.querySelector('p');
             if(!heading||!description)throw Error('Missing visible title or description');
             if(copy){
               heading.textContent=copy.title;
               description.textContent=copy.description;
               original.after(header);
             }
             try{
               const rect=heading.getBoundingClientRect();
               return {title:heading.textContent,description:description.textContent,
                 left:rect.left,width:rect.width,height:rect.height,descriptionHeight:description.getBoundingClientRect().height};
             }finally{if(copy)header.remove();}
           };
           const reference=await refContent.locator('.page-heading h1:visible').first().evaluate(readHeading,null);
           const matched=await actualContent.locator('.page-heading h1:visible').first().evaluate(readHeading,reference);
           const check={route:r,width:w,component:'same-text-title',reference,matched,original:n.heading};
           structuralGeometry.cases.push(check);
           console.log('SAME TEXT TITLE',JSON.stringify({route:r,reference,matched}));
           if(['left','width','height','descriptionHeight'].some(key=>Math.abs(reference[key]-matched[key])>1))structuralGeometry.failures.push(check);
         }
         if(w===390&&['landingpages','profiles','session-types','topics','users','modules'].includes(r)){
           // R08.61 centers intrinsic titles. Only full-width titles start at the panel edge.
           const horizontal=({heading:h,panel:p})=>{
             if(![h?.left,h?.width,p?.left,p?.width].every(Number.isFinite))return null;
             return {left:h.left,width:h.width,start:h.left-p.left,end:p.left+p.width-h.left-h.width};
           };
           const reference=horizontal(m),actual=horizontal(n);
           const check={route:r,width:w,component:'mobile-title-panel-gutter',reference,actual};
           structuralGeometry.cases.push(check);
           if(!reference||!actual||actual.start< -1||actual.end< -1||
             Object.keys(reference).some(key=>Math.abs(reference[key]-actual[key])>1))structuralGeometry.failures.push(check);
         }
         if(w===390)for(const component of ['topbar','panel']){
           if(m[component]&&n[component]&&m[component].fontSize!==n[component].fontSize)structuralGeometry.failures.push({route:r,width:w,component,referenceFont:m[component].fontSize,actualFont:n[component].fontSize});
         }
         if(w===390&&['calendar','reports','reports/sessions','reports/participants'].includes(r)){
           // The first production field is a month picker that R08.61 lacks.
           // Check the equivalent advisor selectors and the full form edges;
           // preserve the unmodified first-field deltas in the route report below.
           const box=el=>{const r=el.getBoundingClientRect();return {width:r.width,left:r.left,height:r.height};};
           const a=r==='calendar'?await refContent.locator('#calendar-person').evaluate(box):m.field;
           const b=r==='calendar'?await actualContent.locator('.unified-month-filter select[name=advisor_filter]').evaluate(box):n.field;
           if(r==='calendar'){
             const form=await actualContent.locator('.unified-month-filter').evaluate(box);
             const check={route:r,width:w,component:'month-filter-edges',reference:a,advisor:b,form,month:n.field};
             structuralGeometry.cases.push(check);
             if(Math.abs(form.left-a.left)>1||Math.abs(form.width-a.width)>1||Math.abs(a.height-b.height)>1||
               n.field.width<160||Math.abs(n.field.left+n.field.width-a.left-a.width)>1||Math.abs(n.field.height-a.height)>1)
               structuralGeometry.failures.push(check);
           }
           if(!a||!b||Math.abs(a.width-b.width)>1||Math.abs(a.left-b.left)>1)structuralGeometry.failures.push({route:r,width:w,component:'mobile-filter-gutter',reference:a?{width:a.width,left:a.left}:null,actual:b?{width:b.width,left:b.left}:null});
         }
       }
       for(const [name,style] of Object.entries(m)){if(!n[name]){diffs.push({component:name,missing:'actual'});continue;}for(const [attr,value] of Object.entries(style)){const other=n[name][attr];if(typeof value==='number'?!Number.isFinite(other)||Math.abs(value-other)>1:value!==other)diffs.push({component:name,attribute:attr,reference:value,actual:other});}}
       const titleSelector=standalone?'#headline':'.page-heading h1';
       const refTitle=await refContent.locator(titleSelector).first().innerText(),actualTitle=await actualContent.locator(titleSelector).first().innerText();
       let refShot;
       if(standalone){
         await ref.screenshot({path:out+'/'+id+'-reference-wrapper.png',animations:'disabled'});
         refShot=await ref.locator('#approval-frame').screenshot({path:out+'/'+id+'-reference.png',animations:'disabled'});
       }else refShot=await ref.screenshot({path:out+'/'+id+'-reference.png',animations:'disabled'});
       const actualShot=await actual.screenshot({path:out+'/'+id+'-actual.png',animations:'disabled'});
       let logoPixels;
       if(standalone){
         const layout=page=>page.evaluate(()=>Object.fromEntries(['.ask','.ask-inner','.ask-form','.ask-form .field','.ask-form label','.ask-form textarea','.ask-form .form-help','.ask-form .form-submit','body > footer','.hero .btn-primary','.hero .btn-secondary','.footer-inner','.footer-text','.footer-inner nav'].map(k=>{const e=document.querySelector(k);if(!e)return [k,null];const r=e.getBoundingClientRect(),c=getComputedStyle(e);return [k,{x:r.x,y:r.y,width:r.width,height:r.height,display:c.display,padding:c.padding,border:c.border,borderBottomColor:c.borderBottomColor,margin:c.margin,gap:c.gap,lineHeight:c.lineHeight,font:c.fontSize,color:c.color,minHeight:c.minHeight,boxSizing:c.boxSizing}];})));
         const [referenceFlow,actualFlow]=await Promise.all([layout(refContent),layout(actualContent)]);
         console.log('PUBLIC FLOW '+JSON.stringify({route:r,width:w,reference:referenceFlow,actual:actualFlow}));
         for(const [component,a] of Object.entries(referenceFlow)){
           const b=actualFlow[component];
           if(a&&b&&['.hero .btn-primary','.hero .btn-secondary'].includes(component)&&(a.padding!==b.padding||a.gap!==b.gap)){
             structuralGeometry.failures.push({route:r,width:w,component:component+' inner spacing',reference:a,actual:b});
           }
           if(!a||!b||['x','y','width','height'].some(k=>Math.abs(a[k]-b[k])>1)||(component==='.ask-form label'&&(a.display!==b.display||a.lineHeight!==b.lineHeight||a.gap!==b.gap))||(['.ask-form label','.ask-form .form-help','.hero .btn-primary'].includes(component)&&a.color!==b.color)||(component==='.ask'&&a.borderBottomColor!==b.borderBottomColor)||(['.footer-inner','.footer-inner nav'].includes(component)&&a.gap!==b.gap)){
             structuralGeometry.failures.push({route:r,width:w,component,reference:a,actual:b});
           }
         }
         const logo=actual.locator('.brand-mask');
         if(await logo.count()){
           const box=await logo.boundingBox();
           const im=PNG.sync.read(actualShot);
           let colored=0,sampled=0;
           if(box)for(let y=Math.max(0,Math.ceil(box.y));y<Math.min(im.height,Math.floor(box.y+box.height));y++)for(let x=Math.max(0,Math.ceil(box.x));x<Math.min(im.width,Math.floor(box.x+box.width));x++){
             const i=(y*im.width+x)*4;sampled++;
             if(im.data[i+2]>im.data[i]+20 && im.data[i+2]>im.data[i+1]+10)colored++;
           }
           logoPixels={rect:box,sampled,colored,mask:await logo.evaluate(e=>({mask:getComputedStyle(e).maskImage,color:getComputedStyle(e).backgroundColor,width:getComputedStyle(e).width,height:getComputedStyle(e).height}))};
           if(colored<100)diffs.push({component:'logo',attribute:'visibleColoredPixels',reference:'>=100',actual:colored});
         }
       }
       if(w===1920 && r==='bookings'){
         for(const component of ['field','table','tableHeader']){
           const source=m[component]?.top,target=n[component]?.top;
           const issues=Number.isFinite(source)&&source===target?[]:['top'];
           const result={route:r,width:w,component,source,target,issues};
           structuralGeometry.cases.push(result);
           if(issues.length)structuralGeometry.failures.push(result);
         }
       }
       console.log('ROUTE STYLE DELTA '+JSON.stringify({route:r,w,changes:diffs.map(d=>[d.component,d.attribute||'missing',d.reference??null,d.actual??null])}));
       if(w===1920&&['bookings','contacts','users','session-types','topics','landingpages','profiles','modules','hours','absences','my-hours','my-absences'].includes(r)){
         const issues=['left','top','width','height'].filter(key=>!Number.isFinite(m.primary?.[key])||m.primary[key]!==n.primary?.[key]);
         const result={route:r,width:w,component:'create-action',source:m.primary,target:n.primary,issues};
         structuralGeometry.cases.push(result);
         if(issues.length)structuralGeometry.failures.push(result);
       }
       if(r==='reports'||r.startsWith('reports/')){
         if(w===1920){
           const source=m.table?.top,target=n.table?.top;
           const result={route:r,width:w,component:'report-table-start',source,target,issues:[]};
           if(!Number.isFinite(source)||source!==target)result.issues.push('top');
           structuralGeometry.cases.push(result);
           if(result.issues.length)structuralGeometry.failures.push(result);
         }
         const blocks=page=>page.evaluate(()=>Array.from(document.querySelectorAll('main .panel')).slice(0,12).map(e=>{
           const box=e.getBoundingClientRect();
           return [e.querySelector('h2,h3')?.textContent?.trim().slice(0,36),box.top,box.height];
         }));
         console.log('REPORT PANEL FLOW',JSON.stringify({r,w,source:await blocks(refContent),target:await blocks(actualContent)}));
         if(r==='reports'){
           const inspectReport=page=>page.evaluate(()=>{
             const box=el=>{
               const r=el.getBoundingClientRect(),s=getComputedStyle(el);
               return {width:r.width,height:r.height,font:s.fontSize,gap:s.gap,padding:s.padding,line:s.lineHeight};
             };
             const bars=document.querySelector('main .r60-bars, main .report-bars');
             const basis=Array.from(document.querySelectorAll('main .panel')).find(n=>n.querySelector('h2,h3')?.textContent.trim()==='Datenbasis');
             return {note:box(basis.querySelector('p')),bars:box(bars),rows:Array.from(bars.children,el=>[box(el),...Array.from(el.children,box)])};
           });
           const source=await inspectReport(refContent),target=await inspectReport(actualContent);
           console.log('MONTHLY REPORT LAYOUT',JSON.stringify({w,source,target}));
           const issues=[];
           for(const item of ['note','bars']){
             if(source[item].font!==target[item].font)issues.push(item+' font');
           }
           if(!target.rows.length||target.rows.some(row=>row.length!==5))issues.push('missing monthly values');
           for(const key of ['width','gap','padding'])if(target.bars[key]!==source.bars[key])issues.push('bar group '+key);
           if(target.rows.length!==source.rows.length)issues.push('monthly row count');
           target.rows.forEach((row,i)=>row.forEach((box,j)=>{
             const refBox=source.rows[i]?.[j];
             if(!refBox||Math.abs(refBox.width-box.width)>1||Math.abs(refBox.height-box.height)>1)issues.push('monthly cell '+i+'/'+j);
           }));
           const result={route:r,width:w,component:'monthly-report-typography',source,target,issues};
           structuralGeometry.cases.push(result);
           if(issues.length)structuralGeometry.failures.push(result);
         }
         if(['reports','reports/sessions','reports/participants'].includes(r)){
           const method=actualContent.locator('main details.report-method');
           const summary=method.locator('summary');
           await summary.focus();
           await summary.press('Enter');
           if(!await method.locator('p').first().isVisible()||!(await method.innerText()).includes('Lokale Zeitzone'))throw Error('Missing report scope '+r);
           await summary.press('Enter');
           if(await method.locator('p').first().isVisible())throw Error('Report method stayed open '+r);
           await actualContent.evaluate(()=>{document.activeElement.blur();window.scrollTo(0,0)});
         }
       }
       // Report single-pixel offsets separately from the established geometry and strict RGBA checks.
       const edges=[];
       for(const [name,style] of Object.entries(m)){
         for(const key of ['left','top','width','height']){
           const before=style[key],after=n[name]?.[key];
           if(Math.abs(before-after)===1)edges.push([name,key,before,after]);
         }
       }
       if(edges.length)console.log('ROUTE ONE PIXEL '+JSON.stringify({route:r,w,edges}));
       if(r==='activities'&&w===390){
         const auditSearch={route:r,width:w,component:'audit-search-width',reference:m.field?.width,production:n.field?.width};
         const filterBoxes=await actualContent.locator('#server-table-audit .dn-aligned-toolbar:not(.dn-advanced-toolbar) :is(.table-quick,button)').evaluateAll(elements=>elements.map(el=>{
           const box=el.getBoundingClientRect();
           return {left:box.left,right:box.right,top:box.top,clipped:el.tagName==='BUTTON'&&el.scrollWidth>el.clientWidth+1};
         }));
         auditSearch.controls=filterBoxes;
         if(filterBoxes.length!==3||filterBoxes.some((box,i)=>box.clipped||box.right>390||box.left<0||(i&&box.left<filterBoxes[i-1].right)||Math.abs(box.top-filterBoxes[0].top)>1))
           structuralGeometry.failures.push(auditSearch);
         structuralGeometry.cases.push(auditSearch);
         if(!(auditSearch.reference>0&&Math.abs(auditSearch.reference-auditSearch.production)<=1))structuralGeometry.failures.push(auditSearch);
       }
       if(diffs.length)console.log('ROUTE STYLE DELTAS '+JSON.stringify({route:r,width:w,diffs}));
       results.push({route:r,actual:a,width:w,referenceTitle:refTitle,actualTitle,components:Object.keys(m).length,logicalViewports,logoPixels,differences:diffs,pixels:pixelDifference(refShot,actualShot),status:diffs.length?'DIFFERENT':'COMPONENT_MATCH'});
       // The only approved mobile exception: the stacked title sizes to
       // its text with 12px row spacing. Preserve the raw master, actual
       // and every original comparison. No content replacement or masks.
       if(w===390&&!standalone){
         const layout=page=>page.locator('.page-heading:visible').first().evaluate(h=>{
           const title=h.firstElementChild,actions=title.nextElementSibling;
           const rect=title.getBoundingClientRect();
           return {titleHeight:rect.height,rowGap:getComputedStyle(h).rowGap,
             gap:actions?.getClientRects().length?actions.getBoundingClientRect().top-rect.bottom:null};
         });
         const before=await layout(refContent),live=await layout(actualContent);
         const issues=[];
         if(before.titleHeight!==320||before.rowGap!=='12px'||live.rowGap!=='12px'||(live.gap!==null&&live.gap!==12))issues.push('title spacing');
         const css=await refContent.addStyleTag({content:'.page-heading > :first-child {flex-basis:auto!important}'});
         try{
           const adjusted=await layout(refContent),sample=await measurements(refContent,0);
           const shot=await ref.screenshot({path:out+'/'+id+'-approved-mobile.png',animations:'disabled'});
           const residual=[];
           for(const [name,style] of Object.entries(sample)){
             if(!n[name]){residual.push([name,'missing']);continue;}
             for(const [attr,v] of Object.entries(style)){
               const other=n[name][attr];
               if(typeof v==='number'?typeof other!=='number'||Math.abs(v-other)>1:v!==other)residual.push([name,attr,v,other]);
             }
           }
           if(adjusted.titleHeight>=320||live.titleHeight>=320)issues.push('fixed mobile title track');
           if(r==='modules'||r==='modules/new'){
             const panelText=page=>page.locator('main .panel-header').first().evaluate(h=>h.innerText.replace(/\s+/g,' ').trim());
             const [expected,observed]=await Promise.all([panelText(refContent),panelText(actualContent)]);
             if(!expected||expected!==observed)issues.push({reason:'Module panel wording',expected,observed});
             if(r==='modules'&&(!sample.field||!n.field||sample.field.top!==n.field.top))issues.push('Module filter position');
           }
           if(r==='reports'||r.startsWith('reports/')||r==='users'||r==='topics'||r==='modules'){
             const layout=await actualContent.locator('main .panel').evaluateAll(nodes=>nodes.slice(0,3).map(panel=>{
               const info=el=>{const rect=el.getBoundingClientRect(),cs=getComputedStyle(el);return [el.tagName,rect.x,rect.y,rect.width,rect.height,cs.rowGap,cs.padding,cs.lineHeight]};
               return Array.from(panel.querySelectorAll('.panel-header,.panel-header h2,.panel-header a,.dn-toolbar-fields>select'),info);
             }));
             const source=sample.table?.top,target=n.table?.top;
             console.log('PHONE REPORT TABLE',JSON.stringify({r,source,target,layout}));
             const result={route:r,width:w,component:'mobile-table-start',source,target,issues:[]};
             if(!Number.isFinite(source)||source!==target)result.issues.push('top');
             structuralGeometry.cases.push(result);
             if(result.issues.length)structuralGeometry.failures.push(result);
           }
           // Compare the actual start of the first surface after the approved
           // mobile adjustment, irrespective of how many records it contains.
           if(['reports','reports/sessions','reports/participants','reports/session/6','reports/person/p1'].includes(r)
              &&(!sample.panel||!n.panel||Math.abs(sample.panel.top-n.panel.top)>1))issues.push('report panel offset');
           if(r==='dashboard'){
             const dashboardGaps=page=>page.locator('.kpi-grid').first().evaluate(grid=>{
               const title=document.querySelector('.page-heading').getBoundingClientRect();
               const panel=grid.nextElementSibling.getBoundingClientRect(),box=grid.getBoundingClientRect();
               return [box.top-title.bottom,panel.top-box.bottom];
             });
             const expected=await dashboardGaps(refContent),observed=await dashboardGaps(actualContent);
             console.log('DASHBOARD MOBILE GAPS '+JSON.stringify({expected,observed}));
             if(expected.some((v,i)=>!Number.isFinite(observed[i])||Math.abs(observed[i]-v)>0.5))issues.push('dashboard KPI gaps');
           }
           if(['calendar','organization','configuration','questions/1','session-types/new','session-types/1','landingpages/new','landingpages/1','theme-designer/offer/1','profiles/new','profiles/1','modules/new'].includes(r)
              &&(!sample.panel||!n.panel||Math.abs(sample.panel.top-n.panel.top)>1))issues.push('mobile content offset');
           const item={route:r,width:w,component:'approved-mobile-title',before,adjusted,live,issues,residual,pixels:pixelDifference(shot,actualShot)};
           approvedMobileHeadings.push(item);
           if(issues.length)structuralGeometry.failures.push(item);
           console.log('APPROVED MOBILE TITLE '+JSON.stringify(item));
         }finally{await css.evaluate(el=>el.remove());await css.dispose();}
       }
       // Measure the common shell separately without touching either rendering.
       if(r==='dashboard'){
         const controls=page=>page.evaluate(()=>[...document.querySelectorAll('.topbar *')].filter(e=>e.getClientRects().length&&e.getBoundingClientRect().width).slice(0,32).map(e=>{
           const r=e.getBoundingClientRect(),c=getComputedStyle(e);
           return {tag:e.tagName,cls:e.getAttribute('class'),box:[r.x,r.y,r.width,r.height],font:[c.fontSize,c.fontWeight,c.lineHeight],padding:c.padding,gap:c.gap,color:c.color,bg:c.backgroundColor,border:c.borderTop,radius:c.borderRadius};
         }));
         const [source,target]=await Promise.all([controls(ref),controls(actual)]);
         console.log('TOPBAR ELEMENTS '+JSON.stringify({w,source,target}));
         const issues=[];
         for(const [refClass,actualClass] of [['global-search','global-search'],['user-menu-trigger','user-menu-trigger'],['avatar','account-avatar'],['user-menu-chevron','user-menu-chevron'],...(w===1920?[[null,null],['user-data','user-data']]:[])]){
           const find=(items,cls)=>items.find(el=>cls?el.cls===cls:el.tag==='INPUT');
           const a=find(source,refClass),b=find(target,actualClass);
           if(!a||!b||Math.abs(a.box[3]-b.box[3])>1)issues.push({refClass,actualClass,a,b});
         }
         structuralGeometry.cases.push({route:r,width:w,component:'topbar-control-heights',source,target,issues});
         if(issues.length)structuralGeometry.failures.push({route:r,width:w,component:'topbar-control-heights',issues});
       }
       // Expose important live viewport pairs while they are still available
       // early in the remote log. These are the same unmodified buffers that
       // are also saved as the primary full-resolution pixel evidence.
       if(w===1920&&process.env.QA_BROWSER!=='firefox'&&['theme-designer/offer/1','landingpages/1','reports'].includes(r))
         visualReview('live-viewport-'+id,refShot,actualShot);
       if(r==='landing-preview/1/public'&&process.env.QA_BROWSER!=='firefox')reviewPublicTiles('public-'+w,refShot,actualShot);
       // Exercise the original generic heading renderer with the exact
       // title, description and action labels of the real PHP header.
       // The untouched full route screenshots above remain primary evidence.
       if(!standalone){
         const route='same-data-header-'+w+'-'+r.replaceAll('/','-');
         try{
           const live=actualContent.locator('.page-heading').first();
           const data=await live.evaluate(e=>({title:e.querySelector('h1')?.textContent??'',description:e.querySelector('p')?.textContent??'',actions:[...e.querySelectorAll('.page-heading-actions :is(a,button)')].filter(b=>b.getClientRects().length).map(b=>({label:b.textContent.trim(),originalPlus:b.matches('.dn-plan-action,[data-create-label]'),tag:b.tagName,primary:b.matches('.primary-action,.primary-button,.save'),danger:b.matches('.danger,.dn-danger'),disabled:b.disabled||b.getAttribute('aria-disabled')==='true'}))}));
           assert.ok(data.title,'real heading title');
           if(w===1920)for(const action of data.actions)if(action.originalPlus)assert.match(action.label,/^＋ \S/);
           await refContent.evaluate(data=>{
             const source=document.querySelector('.page-heading');
             const controls=data.actions.map((a,i)=>a.tag==='A'?'<a class="'+(a.primary?'primary-button':'secondary-button')+(a.danger?' dn-danger':'')+'" href="#dashboard">'+e(a.label)+'</a>':button(a.label,a.danger?'delete-header-fixture':'header-fixture',i,a.primary,a.disabled)).join('');
             // Keep the original route-specific layout when applying live labels.
             // Only the supplementary image is rendered with matching controls.
             if(data.route==='settings'){
               if(!source.closest('#settings')||source.children.length!==1||data.actions.length)throw Error('Unexpected R08.61 settings header');
               source.querySelector('h1').textContent=data.title;
               source.querySelector('p').textContent=data.description;
             }else if(data.route==='activities'){
               const group=source.querySelector('.dashboard-page-heading-actions .dn-actions');
               if(!group||group.children.length!==data.actions.length)throw Error('Unexpected R08.61 activity scope');
               source.querySelector('h1').textContent=data.title;
               source.querySelector('p').textContent=data.description;
               group.innerHTML=controls;
             }else source.outerHTML=head(data.title,data.description,controls);
           },{...data,route:r});
           const original=refContent.locator('.page-heading').first();
           const inspect=el=>{const root=el.getBoundingClientRect();return [el,...el.querySelectorAll('h1,p,.page-heading-actions,.dashboard-page-heading-actions,button,a')].map(n=>{const r=n.getBoundingClientRect(),css=getComputedStyle(n);return{tag:n.tagName,label:n.textContent.trim().replace(/\\s+/g,' '),x:r.x-root.x,y:r.y-root.y,w:r.width,h:r.height,font:css.fontSize,weight:css.fontWeight,padding:css.padding,radius:css.borderRadius,color:css.color,bg:css.backgroundColor};});};
           const [source,target]=await Promise.all([original.evaluate(inspect),live.evaluate(inspect)]);
           // Compare the full stacked heading including the original title track.
           if(w===390){
             const delta=target[0].h-source[0].h;
             const buttons=items=>items.filter(n=>['A','BUTTON'].includes(n.tag)).map(n=>n.y);
             const refY=buttons(source),liveY=buttons(target);
             const measureGap=el=>{const track=el.firstElementChild.getBoundingClientRect();return {height:track.height,gap:getComputedStyle(el).rowGap};};
             const [masterTrack,liveTrack]=await Promise.all([original.evaluate(measureGap),live.evaluate(measureGap)]);
             const offset=liveTrack.height-masterTrack.height;
             const exact=delta===0&&JSON.stringify(refY)===JSON.stringify(liveY);
             console.log('STACKED HEADING '+JSON.stringify({route,delta,refY,liveY,exact,masterTrack,liveTrack}));
             // Keep the absolute difference in the release comparison. Check
             // the original row gap and every button relative to its title.
             if(masterTrack.gap!==liveTrack.gap||Math.abs(delta-offset)>1||refY.length!==liveY.length||refY.some((y,i)=>Math.abs(y+offset-liveY[i])>1))
               structuralGeometry.failures.push({route,width:w,component:'stacked-heading-spacing',delta,refY,liveY,masterTrack,liveTrack});
           }
           if(w===1920){
             const checks=[...source.filter(n=>['H1','P','A','BUTTON'].includes(n.tag)&&n.label)];
             for(const a of checks){
               const expectedLabel=a.label;
               const b=target.find(n=>n.tag===a.tag&&n.label===expectedLabel);
               const dimensions=['x','y','w','h'];
               const differences=b?Object.fromEntries(dimensions.map(k=>[k,Math.abs(a[k]-b[k])])):{missing:true};
               if(!b||a.font!==b.font||a.weight!==b.weight||Object.values(differences).some(v=>v>1))structuralGeometry.failures.push({route:r,width:w,component:'same-content-heading',label:a.label,differences,sourceFont:a.font,targetFont:b?.font,sourceWeight:a.weight,targetWeight:b?.weight});
               if(b&&['A','BUTTON'].includes(a.tag)&&(a.color!==b.color||a.bg!==b.bg||a.padding!==b.padding||a.radius!==b.radius))structuralGeometry.failures.push({route:r,width:w,component:'same-content-heading-action-style',label:a.label,reference:{color:a.color,bg:a.bg,padding:a.padding,radius:a.radius},actual:{color:b.color,bg:b.bg,padding:b.padding,radius:b.radius}});

             }
           }
           let letterCase;
           if(w===1920&&data.actions.some(a=>a.originalPlus)){
             // Measure the actual lettering independently of the button box and plus glyph.
             const lettering=root=>{
               const walker=document.createTreeWalker(root,NodeFilter.SHOW_TEXT);
               for(let node;node=walker.nextNode();){
                 const anchor=node.parentElement.closest('a,button');
                 if(!anchor||!/^([＋+] | )\S/.test(node.data)||!/^[＋+] /.test(anchor.textContent))continue;
                 const offset=node.data.startsWith(' ')?1:2;
                 const range=document.createRange();
                 range.setStart(node,offset);range.setEnd(node,node.length);
                 const box=range.getBoundingClientRect(),base=root.getBoundingClientRect();
                 return {label:node.data.slice(offset),left:box.left-base.left,right:box.right-base.left,top:box.top-base.top};
               }
               return null;
             };
             const [a,b]=await Promise.all([original.evaluate(lettering),live.evaluate(lettering)]);
             const issues=!a||!b||a.label!==b.label?['label']:['left','right'].filter(k=>Math.abs(a[k]-b[k])>0.5);
             letterCase={route:r,width:w,component:'create-lettering',source:a,target:b,issues};
           }
           // Avoid a sticky header covering a crop after navigation to an
           // account subsection. Keep the untouched route image above.
           const location=el=>el.evaluate(e=>{const r=e.getBoundingClientRect(),hit=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);return {x:r.x,y:r.y,w:r.width,h:r.height,scrollY:scrollY,hit:hit?.className?.toString().slice(0,100),visible:!!hit&&e.contains(hit),background:[e,e.parentElement,e.parentElement.parentElement].map(n=>getComputedStyle(n).backgroundColor)};});
           const prior=[await location(original),await location(live)];
           if(prior.some(p=>!p.visible))for(const e of [original,live])await e.evaluate(n=>n.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
           const viewing=[await location(original),await location(live)];
           if(r==='settings'||viewing.some(p=>!p.visible))console.log('HEADER VIEWPORT '+JSON.stringify({route,width:w,prior,viewing}));
           const refImg=await original.screenshot({path:out+'/'+route+'-reference.png',animations:'disabled'}),actualImg=await live.screenshot({path:out+'/'+route+'-actual.png',animations:'disabled'});
           const pixels=pixelDifference(refImg,actualImg);
           if(letterCase){
             // A fallback font changes Firefox's Range.top even when the ink is
             // identical. Compare every rendered row in the text columns instead.
             const a=PNG.sync.read(refImg),b=PNG.sync.read(actualImg);
             const left=Math.floor(letterCase.source?.left),right=Math.ceil(letterCase.source?.right);
             if(a.width!==b.width||a.height!==b.height||!(left>=0&&right<=a.width&&right>left))letterCase.issues.push('bounds');
             else{
               let changed=0;
               for(let y=0;y<a.height;y++)for(let x=left;x<right;x++){
                 const pos=4*(y*a.width+x);
                 if(a.data.readUInt32BE(pos)!==b.data.readUInt32BE(pos))changed++;
               }
               letterCase.changed=changed;
               if(changed)letterCase.issues.push('lettering pixels');
             }
             structuralGeometry.cases.push(letterCase);
             if(letterCase.issues.length)structuralGeometry.failures.push(letterCase);
             console.log('CREATE LETTERING '+JSON.stringify(letterCase));

           }
           headerComponents.push({route,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target});
         }catch(e){
           headerComponents.push({route,width:w,status:'NOT_COMPARABLE',error:e.message});
           if(['settings','activities'].includes(r))structuralGeometry.failures.push({route,width:w,component:'route-specific-header',error:e.message});
         }
       }
     }catch(e){results.push({route:r,actual:a,width:w,status:'NOT_COMPARABLE',error:e.message});}
     // Preserve the legacy overview comparison above. The master resolves
     // #theme-designer directly to an editor. Exercise the real record path too.
     if(r==='theme-designer'){
       const route='landing-editor-workflow-'+w;
       try{
         await ref.goto('file://'+file+'#theme-designer');await ref.reload();
         await ref.evaluate(()=>{readRoute();render();});
         await ref.locator('.dn-theme-layout').first().waitFor({state:'visible'});
         await actual.goto(base+'?page=landing');
         await actual.locator('tbody a[href="?page=landing&edit='+f.published+'"]').first().click();
         await actual.locator('.record-tabs a[href="?page=theme&theme_type='+f.published+'"]').click();
         await actual.locator('#theme-editor').waitFor({state:'visible'});
         await Promise.all([[actual,'#theme-preview-frame'],[ref,'#approval-frame']].map(async ([p,selector])=>{
           await p.mouse.move(1,1);
           const headline=p.frameLocator(selector).locator('#headline');
           await headline.waitFor({state:'attached',timeout:10000});
           // On phones the frame is below the fold. Chromium may suspend
           // its animation callbacks until scrolled into view. The enclosing
           // page paints the measured boxes and owns the layout clock.
           const child=await (await p.locator(selector).elementHandle()).contentFrame();
           await child.waitForLoadState('load',{timeout:10000});
           await child.waitForFunction(()=>document.readyState==='complete'&&document.fonts.status==='loaded',null,{polling:100,timeout:10000});
           await p.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
         }));
         assert.equal(await actual.locator('#theme-editor input[name=theme_type]').inputValue(),String(f.published));
         await Promise.all([ref,actual].map(p=>p.evaluate(async()=>{await document.fonts.ready;scrollTo({top:0,left:0,behavior:'instant'});})));
         const source=await measurements(ref,0),target=await measurements(actual,1);
         const shots=await Promise.all([ref,actual].map((p,i)=>p.screenshot({path:out+'/'+route+(i?'-actual':'-reference')+'.png',animations:'disabled'})));
         const pixels=pixelDifference(...shots),differences=[];
         for(const name of ['themeGrid','themeSection','accordion','previewToolbar']){
           assert.ok(source[name]&&target[name],name+' missing on editor path');
           for(const [key,value] of Object.entries(source[name])){
             if(target[name][key]!==value)differences.push([name,key,value,target[name][key]]);
           }
         }
         console.log('LANDING EDITOR PATH '+JSON.stringify({route,differences,pixels}));
         headerComponents.push({route,width:w,status:pixels.status==='IDENTICAL'&&!differences.length?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target,differences});
         // Additional diagnostic only. Keep the unaltered screenshots and
         // all differences above. Use the existing banner policy and the
         // approved 12px mobile title flow for this separate measurement.
         await ref.evaluate(()=>document.querySelectorAll('.dn-demo').forEach(e=>e.style.display='none'));
         const noBanner=await measurements(ref,0);
         const adjustment=w===390?await ref.addStyleTag({content:'.page-heading > :first-child {flex-basis:auto!important}'}):null;
         try{
           const adjusted=await measurements(ref,0),remaining=[];
           for(const name of ['themeGrid','themeSection','accordion','previewToolbar']){
             for(const [key,value] of Object.entries(adjusted[name])){
               if(target[name][key]!==value)remaining.push([name,key,value,target[name][key]]);
             }
           }
           const detail={route,width:w,rawTop:source.themeGrid.top,bannerRemovedTop:noBanner.themeGrid.top,approvedTop:adjusted.themeGrid.top,actualTop:target.themeGrid.top,remaining};
           console.log('EDITOR GEOMETRY BREAKDOWN '+JSON.stringify(detail));
           structuralGeometry.cases.push(detail);
           if(remaining.length)structuralGeometry.failures.push(detail);
         }finally{if(adjustment)await adjustment.evaluate(e=>e.remove());}
         const unsaved=actual.locator('#design-template-name');
         await unsaved.fill('Entwurf vor Vorschau');
         const previewLink=actual.getByRole('link',{name:'Gespeicherten Entwurf ansehen',exact:true});
         assert.equal(await previewLink.getAttribute('target'),'_blank');
         assert.equal(await previewLink.getAttribute('rel'),'noopener');
         const [preview]=await Promise.all([actual.waitForEvent('popup',{timeout:10000}),previewLink.click()]);
         try{
           await preview.waitForLoadState('domcontentloaded');
           const query=new URL(preview.url()).searchParams;
           assert.equal(query.get('id'),String(f.published));assert.equal(query.get('variant'),'draft');
           assert.equal(await actual.locator('#theme-editor input[name=theme_type]').inputValue(),String(f.published));
           assert.equal(await unsaved.inputValue(),'Entwurf vor Vorschau');
         }finally{await preview.close();}
         await actual.locator('.record-tabs a[href="?page=landing&edit='+f.published+'"]').click();
         await actual.locator('.record-tabs a[aria-current=page]').waitFor({state:'visible'});
         assert.equal(new URL(actual.url()).searchParams.get('edit'),String(f.published));
       }catch(e){structuralGeometry.failures.push({route,width:w,error:e.message});}
     }
   }
 }


 // The same designer has two columns above 1300px and the editor before
 // the preview at smaller widths in the unchanged master. Verify the
 // actual flex/grid arrangement at both sides of the breakpoint and on
 // narrow devices, independently of additional editor controls.
 for(const [w,h] of [[1920,1080],[1301,900],[1300,900],[1200,900],[1024,768],[901,900],[900,900],[851,900],[850,900],[651,900],[650,900],[390,844],[320,700]]){
   const route='designer-responsive-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#theme-designer/offer/1');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     await actual.goto(base+'?page=theme&theme_type='+f.published);
     const original=ref.locator('.dn-theme-layout').first(),target=actual.locator('.theme-studio.dn-theme-layout').first();
     await Promise.all([original.waitFor(),target.waitFor()]);
     const measure=(root,reference)=>{
       const rect=e=>{const r=e.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height,bottom:r.bottom,right:r.right};};
       const form=root.querySelector('form'),preview=root.querySelector(reference?'.dn-theme-preview':'.theme-preview-panel'),toolbar=preview.querySelector(reference?'.dn-theme-preview-toolbar':'.theme-preview-switch');
       const controls=[...toolbar.querySelectorAll('select,button')].map(e=>({label:e.tagName==='SELECT'?e.selectedOptions[0].textContent:e.textContent.trim(),...rect(e),font:getComputedStyle(e).fontSize}));
       return {columns:getComputedStyle(root).gridTemplateColumns.split(/\s+/).filter(Boolean).length,root:rect(root),form:rect(form),preview:rect(preview),toolbar:rect(toolbar),controls,bodyOverflow:Math.max(document.body.scrollWidth,document.documentElement.scrollWidth)-innerWidth};
     };
     const [source,production]=await Promise.all([original.evaluate(measure,true),target.evaluate(measure,false)]);
     const problems=[];
     const measureTabSpacing=page=>page.evaluate(()=>{
       const nav=document.querySelector('.r59-tabs,.record-tabs[aria-label="Landingpage bearbeiten"]');
       if(!nav?.nextElementSibling)throw Error('Landing editor tab group or content missing');
       const a=nav.getBoundingClientRect(),b=nav.nextElementSibling.getBoundingClientRect();
       return {gap:b.y-a.bottom,x:a.x,height:a.height,width:a.width,overflow:nav.scrollWidth>nav.clientWidth+1};
     });
     const [sourceTabs,targetTabs]=await Promise.all([measureTabSpacing(ref),measureTabSpacing(actual)]);
     if(['gap','width','x','height'].some(k=>Math.abs(sourceTabs[k]-targetTabs[k])>1)||targetTabs.overflow)problems.push({reason:'Original landing editor tabs-to-content gap',source:sourceTabs,target:targetTabs});
     console.log('LANDING RESPONSIVE TAB GAP '+JSON.stringify({route,width:w,source:sourceTabs,target:targetTabs}));
     if(source.columns!==production.columns)problems.push({reason:'Original designer column breakpoint',source:source.columns,production:production.columns});
     if(source.columns===1&&production.preview.y+1<production.form.bottom)problems.push({reason:'Original editor before preview',form:production.form,preview:production.preview});
     if(source.columns===2&&production.preview.x+1<production.form.right)problems.push({reason:'Side-by-side designer overlaps',form:production.form,preview:production.preview});
     if(production.bodyOverflow>2)problems.push({reason:'Designer page horizontal overflow',overflow:production.bodyOverflow});
     if(source.controls.length!==production.controls.length||source.controls.some((c,i)=>c.label!==production.controls[i]?.label))problems.push({reason:'Shared preview control labels',source:source.controls,production:production.controls});
     // Compare identical controls in their own toolbar coordinates, not the
     // unrelated document height of the expanded production editor.
     for(let i=0;i<Math.min(source.controls.length,production.controls.length);i++){
       const a=source.controls[i],b=production.controls[i];
       const delta={x:(b.x-production.toolbar.x)-(a.x-source.toolbar.x),y:(b.y-production.toolbar.y)-(a.y-source.toolbar.y),w:b.w-a.w,h:b.h-a.h};
       if(a.font!==b.font||Object.values(delta).some(v=>Math.abs(v)>1.1))problems.push({reason:'Original preview control geometry',label:a.label,delta,sourceFont:a.font,productionFont:b.font});
     }
     for(const c of production.controls)if(c.x<production.toolbar.x-1||c.right>production.toolbar.right+1||c.y<production.toolbar.y-1||c.bottom>production.toolbar.bottom+1)problems.push({reason:'Preview control outside its toolbar',control:c,toolbar:production.toolbar});
     // Inspect the shared settings sections independently of the additional
     // production element fields and the visible publication controls.
     const accordions=root=>root.evaluate(e=>{
       const style=n=>{const v=n.getBoundingClientRect(),s=getComputedStyle(n);return {w:v.width,h:v.height,padding:s.padding,margin:s.margin,font:s.fontSize,weight:s.fontWeight,line:s.lineHeight,radius:s.borderRadius,border:s.borderWidth,gap:s.gap};};
       return [...e.querySelectorAll('.dn-element-section')].map(section=>({title:section.querySelector('h3')?.textContent.trim(),gap:getComputedStyle(section).gap,items:[...section.querySelectorAll('details.dn-element-accordion')].map(item=>({title:item.querySelector('summary>span')?.textContent.trim(),box:style(item),summary:style(item.querySelector('summary'))}))}));
     });
     const [sourceSections,targetSections]=await Promise.all([accordions(original),accordions(target)]);
     let comparedSections=0,comparedAccordions=0;
     for(const a of sourceSections){
       const b=targetSections.find(x=>x.title===a.title);
       if(!b){problems.push({reason:'designer section missing',title:a.title});continue;}
       comparedSections++;
       if(a.gap!==b.gap)problems.push({reason:'designer section gap',title:a.title,source:a.gap,target:b.gap});
       for(const x of a.items){
         const y=b.items.find(n=>n.title===x.title);
         if(!y){problems.push({reason:'original designer group missing',title:x.title});continue;}
         comparedAccordions++;
         for(const k of ['box','summary']){
           const keys=k==='box'?['padding','margin','radius','border']:['padding','font','weight','line'];
           if(keys.some(key=>x[k][key]!==y[k][key])||Math.abs(x[k].w-y[k].w)>1||Math.abs(x[k].h-y[k].h)>1)problems.push({reason:'original designer group geometry',title:x.title,part:k,source:x[k],target:y[k]});
         }
       }
     }
     if(!comparedSections||!comparedAccordions)problems.push({reason:'no shared designer groups measured'});
     if(production.columns===1&&Math.abs(source.preview.h-production.preview.h)>1)problems.push({reason:'Stacked preview height differs from R08.61',source:source.preview.h,target:production.preview.h});
     console.log('DESIGNER ACCORDIONS '+JSON.stringify({route,width:w,comparedSections,comparedAccordions,source:sourceSections[0],target:targetSections[0],problems}));
     structuralGeometry.cases.push({route,width:w,source,production,problems,sourceSections,targetSections});
     if(problems.length)structuralGeometry.failures.push({route,width:w,problems});
     console.log('DESIGNER RESPONSIVE '+JSON.stringify({route,width:w,source,production,problems}));
     if(w===390){
       const a=await original.screenshot({path:out+'/'+route+'-reference.png',animations:'disabled'}),b=await target.screenshot({path:out+'/'+route+'-actual.png',animations:'disabled'});
       visualReview(route,a,b);
     }
     if([1920,651,650,390,320].includes(w)){
       const fontBox=async root=>{
         const details=root.locator('details.dn-element-accordion').first();
         await details.locator('summary').click();
         const result=await details.evaluate(d=>{
           const f=d.querySelector('[name=font_family]'),box=d.getBoundingClientRect(),r=f.getBoundingClientRect(),g=d.querySelector('.dn-element-fields'),gr=g.getBoundingClientRect();
           return {open:d.open,x:r.x-box.x,y:r.y-box.y,width:r.width,height:r.height,grid:gr.y-box.y,padding:getComputedStyle(g).padding,fields:[...g.querySelectorAll('select,input:not([type=hidden])')].slice(0,6).map(el=>[el.name,el.getBoundingClientRect().y-box.y])};
         });
         await details.locator('summary').click();
         return result;
       };
       const [expectedFont,actualFont]=await Promise.all([fontBox(original),fontBox(target)]);
       console.log('OPEN FONT BOX '+JSON.stringify({w,expectedFont,actualFont}));
       if(!actualFont.open||actualFont.x<0||actualFont.height<32||actualFont.width<70||['x','y','width','height'].some(k=>Math.abs(actualFont[k]-expectedFont[k])>1))structuralGeometry.failures.push({route,width:w,component:'designer-font',actualFont});
       const group=(root,page)=>root.locator('details.dn-element-accordion').filter({has:page.locator('summary > span').filter({hasText:/^Überschrift$/})});
       const referenceGroup=group(original,ref),actualGroup=group(target,actual);
       await referenceGroup.locator('summary').click();await actualGroup.locator('summary').click();
       const expanded=loc=>loc.evaluate(e=>{
         const grid=e.querySelector('.dn-element-fields'),button=e.querySelector('[data-reset-element],[data-element-reset]'),r=grid.getBoundingClientRect(),b=button.getBoundingClientRect(),s=getComputedStyle(button),g=getComputedStyle(grid),range=document.createRange();
         range.selectNodeContents(button);const t=range.getBoundingClientRect();
         return {columns:g.gridTemplateColumns.split(/\s+/).filter(Boolean).length,gap:g.gap,width:r.width,button:{x:b.left-r.left,right:r.right-b.right,w:b.width,h:b.height,font:s.fontSize,padding:s.padding,radius:s.borderRadius,weight:s.fontWeight,clipped:b.left<r.left-1||b.right>r.right+1||t.left<b.left-1||t.right>b.right+1||t.top<b.top-1||t.bottom>b.bottom+1}};
       });
       const [sourceExpanded,targetExpanded]=await Promise.all([expanded(referenceGroup),expanded(actualGroup)]),issues=[];
       if(sourceExpanded.columns!==targetExpanded.columns||sourceExpanded.gap!==targetExpanded.gap||Math.abs(sourceExpanded.width-targetExpanded.width)>1)issues.push({reason:'expanded grid',source:sourceExpanded,target:targetExpanded});
       const a=sourceExpanded.button,b=targetExpanded.button;
       if(['font','padding','radius','weight'].some(k=>a[k]!==b[k])||Math.abs(a.h-b.h)>1||Math.abs(a.right-b.right)>1||b.clipped)issues.push({reason:'reset action',source:a,target:b});
       structuralGeometry.cases.push({route,width:w,component:'expanded-designer',source:sourceExpanded,target:targetExpanded,issues});
       console.log('DESIGNER OPEN GROUP '+JSON.stringify({route,width:w,source:sourceExpanded,target:targetExpanded,issues}));
       if(issues.length)structuralGeometry.failures.push({route,width:w,component:'expanded-designer',issues});
     }
   }catch(e){structuralGeometry.failures.push({route,width:w,error:e.message});}
 }
 // Approved dialog states: independently drive the source UI and the real application.
 // Never confirm a destructive action. A missing or differently styled dialog is a release blocker.
 const dialogCases=[
   {id:'date-picker',reference:'sessions',trigger:'.r52-date-toggle',actual:'sessions',actualTrigger:'.r52-date-toggle'},
   {id:'color-picker',reference:'theme-designer/offer/1',trigger:'input[name=nameplate_bg]+button.sm-color-trigger',actual:'theme&theme_type='+f.published,actualTrigger:'input[name=nameplate_bg]+button.sm-color-trigger'},
   {id:'booking-new',reference:'bookings',trigger:'[data-action="booking"][data-id=""]',actual:'bookings&edit=plan'},
   {id:'booking-edit',reference:'bookings',trigger:'[data-action="booking"][data-id]:not([data-id=""])',actual:'bookings&edit='+history.booking.bookingSlot},
   {id:'booking-detail',reference:'bookings',trigger:'[data-action="booking-info"]',actual:'bookings&edit='+history.booking.bookingSlot+'&record=details'},
   {id:'calendar-booking-detail',reference:'calendar',trigger:'[data-action="booking-info"]',actual:'calendar&month=2027-01',actualTrigger:'a.calendar-event[href*="slot_edit='+history.booking.bookingSlot+'"]'},
   {id:'absence-edit',reference:'absences',trigger:'[data-action="absence"][data-id]:not([data-id=""])',actual:'absences&edit='+history.booking.absenceBlock},
   {id:'plan-new',reference:'sessions',trigger:'[data-action="r59-plan"][data-id=""]',actual:'sessions&edit=new'},
   {id:'holiday-new',reference:'organization-calendar',trigger:'[data-action="holiday"][data-id=""]',actual:'organization_calendar&year=2027&edit=new'},
   {id:'special-period-new',reference:'organization-calendar',trigger:'[data-action="period"][data-id=""]',actual:'organization_calendar&year=2027&edit=period-new'},
   {id:'school-period-new',reference:'organization-calendar',trigger:'[data-action="school"][data-id=""]',actual:'organization_calendar&year=2027&edit=period-school'},
   {id:'absence-new',reference:'absences',trigger:'[data-action="absence"][data-id=""]',actual:'absences&edit=new'},
   {id:'topic-new',reference:'topics',trigger:'[data-action="topic"][data-id=""]',actual:'topics&edit=new'},
   {id:'hours-profile-new',reference:'hours',trigger:'[data-action="hours"][data-id=""]',actual:'hours&edit=profile-new'},
   {id:'delete-landingpage',reference:'landingpages',trigger:'[data-action="r59-delete-page"]',actual:'landing',actualTrigger:'form:has(input[name=action][value=landing_delete]) button[data-confirm]'},
   {id:'delete-advisor',reference:'profiles',trigger:'[data-action="delete-user"]',actual:'profiles',actualTrigger:'form:has(input[name=action][value=advisor_delete]) button[data-confirm]'},
   {id:'delete-user-account',reference:'users',trigger:'[data-action="delete-user"]',actual:'users',actualTrigger:'form:has(input[name=action][value=user_delete]) button[data-confirm]'},
   {id:'delete-type',reference:'session-types',trigger:'[data-action="delete-session-type"]',actual:'types',actualTrigger:'form:has(input[name=action][value=type_delete]) button[data-confirm]'},
   {id:'delete-module',reference:'modules',trigger:'[data-action="r59-remove-module"]',actual:'modules',actualTrigger:'form:has(input[name=action][value=module_delete]) button[data-confirm]'},
   {id:'delete-session',reference:'sessions',trigger:'[data-action="delete-session"]',actual:'sessions',actualTrigger:'form:has(input[name=action][value=session_occurrence_delete]) button[data-confirm]'},
   {id:'retract-landing',reference:'landingpages/1',trigger:'[data-action="r53-retract-page"]',actual:'landing&edit='+f.published,actualTrigger:'form:has(input[name=action][value=landing_unpublish]) button[data-confirm]'},
   {id:'publish-profile',reference:'profiles',referenceProfileAction:true,actual:'profiles',actualProfileStatus:'Entwurf',actualTrigger:'form:has(input[name=action][value=profile_state]):has(input[name=published][value="1"]) button[data-confirm]'},
   {id:'retract-profile',reference:'profiles',referenceProfileAction:false,actual:'profiles',actualProfileStatus:'Veröffentlicht',actualTrigger:'form:has(input[name=action][value=profile_state]):has(input[name=published][value="0"]) button[data-confirm]'},
   {id:'delete-topic',reference:'topics',trigger:'[data-action="delete-topic"]',actual:'topics',actualTrigger:'form:has(input[name=action][value=topic_delete]) button[data-confirm]'},
   {id:'contact-new',reference:'contacts',trigger:'[data-action="contact"][data-id=""]',actual:'contacts&edit=new'},
   {id:'delete-contact',reference:'contacts',trigger:'[data-action="delete-contact"]',actual:'contacts',actualTrigger:'form:has(input[name=action][value=contact_delete]) button[data-confirm]'},
   {id:'delete-question',reference:'questions',trigger:'[data-action="delete-question"]',actual:'questions',actualTrigger:'form:has(input[name=action][value=question_delete]) button[data-confirm]'},
   {id:'delete-absence',reference:'absences',trigger:'[data-action="delete-absence"]',actual:'absences',actualTrigger:'form:has(input[name=action][value=block_remove]):has(input[name=id][value="'+history.booking.absenceBlock+'"]) button[data-confirm]',recordContains:['Urlaub','25.01.2027','29.01.2027']},
   {id:'delete-holiday',reference:'organization-calendar',trigger:'[data-action="delete-holiday"]',actual:'organization_calendar&year=2027',actualTrigger:'form:has(input[name=action][value=block_remove]):has(input[name=id][value="'+history.fixture_holiday+'"]) button[data-confirm]',recordContains:['Neujahr (CI Referenz)','01.01.2027']},
   {id:'plan-existing',reference:'sessions',trigger:'[data-action="r59-plan"][data-id]:not([data-id=""])',actual:'sessions',actualTrigger:'tr:has(form input[name=action][value=session_occurrence_delete]) a[href*="page=sessions&edit="][href*="occurrence="]'}
 ];
 // R08.61 exposes these row actions but has no handler for them. Compare the
 // real production dialog with the unchanged master confirmation component,
 // not a fabricated successful reference click. Revoke has no destructive
 // counterpart in the master; verify the actual semantic styling separately.
 const additionalConfirmCases=[
   {id:'delete-hours-profile',reference:'hours',actual:'hours',actualTrigger:'form:has(input[name=action][value=hours_profile_delete]):has(input[name=advisor][value="'+history.booking.advisorId+'"]) button[data-confirm]',recordContains:['Individuelles Arbeitszeitprofil']},
   {id:'delete-hours-window',reference:'hours',actual:'hours&edit=windows-'+history.booking.advisorId,actualTrigger:'form:has(input[name=action][value=hours_remove]):has(input[name=id][value="'+history.booking.fixtureHours[0]+'"]) button[data-confirm]',recordContains:['09:00','17:00']},
   {id:'delete-company-period',reference:'organization-calendar',actual:'organization_calendar&year=2027',actualTrigger:'form:has(input[name=action][value=calendar_period_delete]):has(input[name=id][value="'+history.fixture_periods[1]+'"]) button[data-confirm]',recordContains:['Betriebsferien (Beispiel)','27.12.2027','30.12.2027']},
   {id:'delete-school-period',reference:'organization-calendar',actual:'organization_calendar&year=2027',actualTrigger:'form:has(input[name=action][value=calendar_period_delete]):has(input[name=id][value="'+history.fixture_periods[0]+'"]) button[data-confirm]',recordContains:['Beispiel-Schulferien','01.01.2027','06.01.2027']}
 ];
 const dialogs=[],dialogComponents=[];
 for(const [w,h] of [[1920,1080],[1024,768],[901,900],[900,900],[768,1024],[390,844],[320,700]]){
   await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
   for(const c of dialogCases){
     // Run all original cases, plus the newly corrected common booking
     // footer at intermediate and narrow viewport sizes. Keep both
     // supported ways of opening the real dialog.
     if(w!==1920&&w!==390&&!['booking-detail','calendar-booking-detail'].includes(c.id))continue;
     try{
       await ref.evaluate(()=>document.querySelectorAll('dialog[open]').forEach(d=>d.close()));
       await ref.goto('file://'+file+'#'+c.reference);await ref.reload();
       await ref.evaluate(()=>{readRoute();render();document.querySelectorAll(".dn-demo").forEach(e=>e.style.display="none");});
       // Some historical actions use a browser-native confirm. Dismiss, never accept.
       const dismiss=d=>d.dismiss().catch(()=>{});
       ref.on('dialog',dismiss);actual.on('dialog',dismiss);
       try{
         const prepare=async page=>{
           if(c.id==='date-picker'){
             const field=page.locator('.r52-date-display').first();
             await field.fill('01.01.2027');await field.press('Tab');
           }
           if(c.id==='color-picker'){
             const group=page.locator('details:has(input[name=nameplate_bg])').first();
             await group.locator('summary').click();
             const style=group.locator('select[name=nameplate_style]');
             if(await style.count())await style.selectOption('custom');
           }
         };
         await prepare(ref);
         if(c.referenceProfileAction!==undefined){
           // The final master replaced row-state buttons with a record editor.
           // Its original, unchanged confirmation action still exists in the
           // same HTML. Invoke that action without rewriting its markup or CSS.
           // No publish/retract is accepted on either side.
           await ref.evaluate(next=>{
             const u=r52Advisors().find(u=>r52Active(u)&&r52Profile(u)!==next);
             if(!u)throw new Error('Master has no advisor in the requested state');
             actionR07('r52-profile-state',u.id);
           },c.referenceProfileAction);
         }else await ref.locator(c.trigger).first().click({timeout:4000});
         if(c.actualTrigger){
           await actual.goto(base+'?page='+c.actual);await prepare(actual);
           if(c.actualProfileStatus){
             // Follow the real overview -> selected record -> further settings route.
             const row=actual.locator('tbody tr').filter({has:actual.locator('td[data-label="Profilstatus"]').getByText(c.actualProfileStatus,{exact:true})}).filter({has:actual.locator('td[data-label="Status"]').getByText('Aktiv',{exact:true})}).first();
             await row.getByRole('link',{name:'Bearbeiten',exact:true}).click({timeout:4000});
             await actual.locator('#profile-actions').waitFor({timeout:4000});
           }
           await actual.locator(c.actualTrigger).first().click({timeout:4000});
         }else await actual.goto(base+'?page='+c.actual);
         await Promise.all([ref.locator('dialog[open]').first().waitFor({timeout:4000}),actual.locator('dialog[open]').first().waitFor({timeout:4000})]);
         if(c.id==='absence-edit'){
           const editor=actual.locator('dialog[open]');
           assert.equal(await editor.locator('select[name=kind]').inputValue(),'vacation','legacy canonical Urlaub label resolves to its original reason');
           assert.equal(await editor.locator('input[name=label]').inputValue(),'Urlaub','original stored label survives');
           assert.equal(await editor.locator('.absence-options').getAttribute('open'),null,'standard existing absence opens without expanded optional fields');
         }
         // Populate both new-booking dialogs with the same explicit date and time
         // using their public editing controls. The original source bytes are unchanged.
         if(c.id==='booking-new'){
           const data={date:'13.01.2027',time:'14:00'};
           for(const view of [ref,actual]){
             const dialog=view.locator('dialog[open]').first();
             const date=dialog.locator('.r52-date-display').first();
             await date.fill(data.date);await date.press('Tab');
             await dialog.locator('input[name=time]').fill(data.time);
           }
           await actual.locator('dialog[open] select[name=advisor]').selectOption(String(f.admin));
           await actual.locator('dialog[open] select[name=contact]').selectOption(String(history.booking.bookingContact));
           // Select the real fixture corresponding to the existing reference topic.
           const topic=actual.locator('dialog[open] select[name=topic]');
           const match=await topic.locator('option').filter({hasText:/^KI im Unternehmen(?: \(|$)/}).first();
           if(await match.count())await topic.selectOption(await match.getAttribute('value'));
           await actual.locator('dialog[open] [data-refresh-availability]').click();
         }
         // Capture completed UI, not the transient loading frame after showModal.
         const availability=actual.locator('dialog[open] .booking-time-feedback');
         if(await availability.count())await actual.waitForFunction(()=>{const e=document.querySelector('dialog[open] .booking-time-feedback');return e&&!/werden geprüft|wird geprüft/i.test(e.textContent);},null,{timeout:15000});
         await Promise.all([ref.evaluate(()=>document.fonts.ready),actual.evaluate(()=>document.fonts.ready)]);
         // A real interaction may scroll a long mobile dialog to the chosen
         // availability field. Compare both dialogs from their initial top,
         // retaining the actual scrolled state in separate interaction tests.
         await Promise.all([ref,actual].map(p=>p.locator('dialog[open]').first().evaluate(async d=>{
           d.scrollTop=0;d.scrollLeft=0;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));d.scrollTop=0;
         })));
         const fieldLayout=async page=>page.locator('dialog[open]').first().evaluate(dialog=>{
           const d=dialog.getBoundingClientRect(),visible=e=>e&&e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden'&&(!e.closest('details:not([open])')||Boolean(e.closest('summary')));
           const rect=e=>{const r=e.getBoundingClientRect(),s=getComputedStyle(e);return {x:Math.round((r.x-d.x)*100)/100,y:Math.round((r.y-d.y)*100)/100,w:Math.round(r.width*100)/100,h:Math.round(r.height*100)/100,font:s.fontSize,weight:s.fontWeight,radius:s.borderRadius};};
           const fields=[...dialog.querySelectorAll('input:not([type=hidden]),select,textarea,.plan-topic-picker>summary')].filter(visible).map(e=>{
             const l=e.closest('label')||e.closest('.form-field')?.querySelector('label');
             const label=e.matches('.plan-topic-picker>summary')?'Beratungsthemen (optional)':l?[...l.childNodes].filter(n=>n.nodeType===3).map(n=>n.textContent).join(' ').trim():e.getAttribute('aria-label')||'';
             return {label,type:e.tagName.toLowerCase(),name:e.name||'',control:rect(e),labelBox:visible(l)?rect(l):null};
           });
           const buttons=[...dialog.querySelectorAll('button,a.button')].filter(visible).map(e=>{const css=getComputedStyle(e);return {label:e.textContent.trim(),...rect(e),padding:css.padding,border:css.borderWidth};});
           return {fields,buttons};
         });
         const [referenceLayout,actualLayout]=await Promise.all([fieldLayout(ref),fieldLayout(actual)]);
         if(['holiday-new','special-period-new','school-period-new','contact-new'].includes(c.id)){
           const footer=layout=>layout.buttons.filter(b=>['Abbrechen','Speichern'].includes(b.label));
           const source=footer(referenceLayout),target=footer(actualLayout),issues=[];
           if(source.length!==2||target.length!==2)issues.push({reason:'Missing dialog footer controls'});
           else for(let i=0;i<2;i++)for(const key of ['x','y','w','h'])if(Math.abs(source[i][key]-target[i][key])>1)issues.push({reason:'Reference dialog footer geometry',button:source[i].label,key,source:source[i][key],target:target[i][key]});
           const route='dialog-footer-'+c.id;
           structuralGeometry.cases.push({route,width:w,source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route,width:w,source,target,issues});
           console.log('MASTER EDITOR FOOTER '+JSON.stringify({route,width:w,issues}));
         }
         if(c.id==='hours-profile-new'){
           // The production hint must sit immediately under the week grid,
           // as in the original form-field. Its longer truthful content is
           // deliberately not replaced by the demo's outdated explanation.
           const layout=(d,reference)=>{
             const scroll=d.querySelector(reference?'.dn-worktime-wrap':'.organization-hours-scroll');
             const note=d.querySelector(reference?'.dn-worktime-wrap+small':'.organization-hours-hint');
             const footer=d.querySelector(reference?'.form-actions':'.hours-profile-form>.actions');
             const rect=e=>{const r=e.getBoundingClientRect(),s=getComputedStyle(e);return {x:r.x,y:r.y,w:r.width,h:r.height,bottom:r.bottom,font:s.fontSize,line:s.lineHeight,color:s.color};};
             if(!scroll||!note||!footer)throw Error('Missing worktime scroll, hint or action footer');
             const a=rect(scroll),b=rect(note);return {scroll:a,note:b,footer:rect(footer),gap:b.y-a.bottom};
           };
           const [source,target]=await Promise.all([ref.locator('dialog[open]').first().evaluate(layout,true),actual.locator('dialog[open]').first().evaluate(layout,false)]);
           const route='hours-profile-hint';
           const issues=[];
           if(Math.abs(source.gap-target.gap)>1)issues.push({reason:'Original adjacent hint spacing',source:source.gap,target:target.gap});
           if(Math.abs(target.scroll.x-target.note.x)>1||Math.abs(target.scroll.w-target.note.w)>1)issues.push({reason:'Hint spans the worktime grid width'});
           if(target.gap<0)issues.push({reason:'Hint overlaps scroll region'});
           for(const [part,keys] of [['scroll',['x','y','w','h']],['note',['x','y','w']],['footer',['x','y','w','h']]]){
             for(const key of keys)if(Math.abs(source[part][key]-target[part][key])>1.01)
               issues.push({reason:'Worktime '+part+' '+key,source:source[part][key],target:target[part][key]});
           }
           structuralGeometry.cases.push({route,width:w,source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route,width:w,source,target,issues});
           console.log('WORKTIME HINT LAYOUT '+JSON.stringify({route,width:w,source,target,issues}));
         }
         if(w===390&&['absence-new','absence-edit'].includes(c.id)){
           const measure=page=>page.locator('dialog[open]').first().evaluate(d=>{
             const r=d.getBoundingClientRect(),save=[...d.querySelectorAll('button')].find(e=>e.textContent.trim()==='Speichern'&&e.getClientRects().length);
             const summary=d.querySelector('.absence-options summary')?.getBoundingClientRect(),replacement=d.querySelector('select[name=replacement]')?.getBoundingClientRect();
             return {height:r.height,saveY:save?.getBoundingClientRect().top-r.top,summaryHeight:summary?.height,clearance:summary&&replacement?summary.top-replacement.bottom:null};
           });
           const [source,target]=await Promise.all([measure(ref),measure(actual)]),issues=[];
           if(Math.abs(source.height-target.height)>2||!Number.isFinite(source.saveY)||!Number.isFinite(target.saveY)||Math.abs(source.saveY-target.saveY)>2||!(target.summaryHeight>=36)||target.clearance===null||target.clearance<0)issues.push({reason:'Mobile absence controls misplaced or unavailable'});
           structuralGeometry.cases.push({route:c.id,width:w,component:'mobile-absence-footer',source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'mobile-absence-footer',source,target,issues});
           console.log('ABSENCE FOOTER '+JSON.stringify({route:c.id,source,target,issues}));
         }
         if(c.id.startsWith('delete-')||['retract-landing','publish-profile','retract-profile'].includes(c.id)){
           const actualConfirm=actual.locator('dialog.record-confirm-dialog[open]');
           await actualConfirm.waitFor({state:'visible',timeout:4000});
           const controls=await actualConfirm.evaluate(d=>{
             const r=d.getBoundingClientRect(),buttons=[...d.querySelectorAll('button')].filter(b=>b.getClientRects().length);
             return {width:r.width,x:r.x,viewport:innerWidth,buttons:buttons.map(b=>{
               const z=b.getBoundingClientRect(),s=getComputedStyle(b);
               return {label:b.textContent.trim(),danger:b.classList.contains('danger'),x:z.x,y:z.y,w:z.width,h:z.height,background:s.backgroundColor,color:s.color,clipped:z.left<r.left-1||z.right>r.right+1||b.scrollWidth>b.clientWidth+2};
             })};
           });
           const cancel=controls.buttons.find(b=>b.label==='Abbrechen'),danger=controls.buttons.find(b=>b.danger),issues=[];
           if(['delete-type','delete-landing','delete-module','delete-session','retract-landing','publish-profile','retract-profile'].includes(c.id)){
             const record=await actualConfirm.locator('.record-confirm-name').innerText();
             if(!record.trim())issues.push({reason:'Confirmation does not identify persisted record'});
             if(c.id==='delete-session'&&!/\d{2}\.\d{2}\.\d{4}.*\d{2}:\d{2}.*\d{2}:\d{2}/.test(record))issues.push({reason:'Occurrence requires date and time',record});
             if(['retract-landing','publish-profile','retract-profile'].includes(c.id)){
               const [source,target]=await Promise.all([ref.locator('dialog[open]').first(),actualConfirm].map(d=>d.boundingBox()));
               if(!source||!target||['x','y','width','height'].some(k=>Math.abs(source[k]-target[k])>1))issues.push({reason:'Publication dialog geometry differs from R08.61',source,target});
               if(!await actualConfirm.locator('.record-confirm-name').isVisible()||await actualConfirm.locator('#record-confirm-message').isVisible()||await actualConfirm.getAttribute('aria-describedby')!=='record-confirm-name')issues.push({reason:'Publication must identify its record visibly and in the accessible description'});
               console.log('PUBLICATION DIALOG '+JSON.stringify({route:c.id,width:w,source,target,issues}));
             }
             if(c.id==='publish-profile'&&await actualConfirm.evaluate(e=>e.classList.contains('is-destructive')))issues.push({reason:'Publishing is not a destructive action'});
             if(c.id!=='publish-profile'&&!await actualConfirm.evaluate(e=>e.classList.contains('is-destructive')))issues.push({reason:'Destructive action not marked'});
           }
           if(['delete-session','delete-contact','delete-question','delete-absence','delete-holiday','delete-user-account','delete-advisor','delete-topic'].includes(c.id)){
             const [source,target]=await Promise.all([ref.locator('dialog[open]').first(),actualConfirm].map(d=>d.boundingBox()));
             if(!await actualConfirm.locator('#record-confirm-message').isVisible()||!await actualConfirm.locator('#record-confirm-message').innerText())issues.push({reason:'Missing specific deletion warning'});
             if(c.id!=='delete-topic'&&(!await actualConfirm.locator('.record-confirm-name').isVisible()||!(await actualConfirm.locator('.record-confirm-name').innerText()).trim()))issues.push({reason:'Missing target of deletion'});
             if(!source||!target||['x','y','width','height'].some(k=>Math.abs(source[k]-target[k])>1))issues.push({reason:'Deletion dialog geometry differs from R08.61',source,target});
             console.log('DELETE DIALOG LAYOUT '+JSON.stringify({route:c.id,width:w,source,target,issues}));
           }
           if(c.id==='delete-topic'){
             if(!controls.buttons.some(b=>b.label==='Schließen')||danger||!await actualConfirm.evaluate(e=>e.classList.contains('is-blocked')))issues.push({reason:'Linked topic requires a read-only explanation, not a destructive action'});
           }else if(!cancel||!danger||cancel.background===danger.background&&cancel.color===danger.color)issues.push({reason:'Confirmation requires distinct safe and destructive actions'});
           if(controls.x< -1||controls.x+controls.width>controls.viewport+1||controls.buttons.some(b=>b.clipped||b.h<32))issues.push({reason:'Confirmation control clipped or outside viewport'});
           if(cancel&&danger&&Math.min(cancel.x+cancel.w,danger.x+danger.w)-Math.max(cancel.x,danger.x)>1&&Math.min(cancel.y+cancel.h,danger.y+danger.h)-Math.max(cancel.y,danger.y)>1)issues.push({reason:'Confirmation actions overlap'});
           structuralGeometry.cases.push({route:c.id,width:w,component:'branded-delete-confirmation',controls,issues});
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'branded-delete-confirmation',controls,issues});
         }

         if(['booking-detail','calendar-booking-detail'].includes(c.id)){
           const detail=actual.locator('#booking-record-dialog[open]');
           assert.equal(await detail.locator('.booking-record-footer a').count(),3,'both real queued recipient previews plus close');
           const graphRow=detail.locator('tbody tr').filter({hasText:'Outlook-Kalendereintrag'});
           assert.equal(await graphRow.count(),1,'persisted Graph retry is shown in the order table');
           assert.equal(await graphRow.getByRole('link',{name:'E-Mail-Vorschau'}).count(),0,'a Graph job has no email preview');
           assert.equal(await detail.getByRole('button',{name:'Teams-Besprechung öffnen'}).isDisabled(),true,'retry does not invent a Teams URL');
           assert.match(await detail.locator('.dn-data-table').innerText(),/thomas@example\.invalid/,'current pending recipient is visible');
         }
         if(c.id==='date-picker'){for(const view of [ref,actual])assert(await view.locator('dialog.r52-date-picker[open] button[data-date="2027-01-02"]').isVisible(),'same calendar month rendered');}
         if(c.id==='color-picker'){for(const view of [ref,actual])assert(await view.locator('dialog.sm-picker[open] .cp-code').isVisible(),'color editor is open');}
         if(/^(booking|absence|plan)-(new|edit|existing)$/.test(c.id)){
           const dateButtons=layout=>layout.buttons.filter(b=>b.label===''&&b.w===26&&b.h===26);
           const source=dateButtons(referenceLayout),target=dateButtons(actualLayout),issues=[];
           if(!source.length||source.length!==target.length)issues.push({reason:'Date controls missing',source:source.length,target:target.length});
           for(let i=0;i<source.length&&i<target.length;i++){
             const a=source[i],b=target[i];
             if(['font','weight','padding','border'].some(k=>a[k]!==b[k])||['x','y','w','h'].some(k=>Math.abs(a[k]-b[k])>1))issues.push({reason:'Shared date trigger',source:a,target:b});
           }
           structuralGeometry.cases.push({route:c.id,width:w,component:'date-trigger',source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'date-trigger',issues});
         }
         if(['plan-new','plan-existing'].includes(c.id)){
           const metrics=await actual.locator('#session-plan-dialog[open]').evaluate(d=>{
             const r=d.getBoundingClientRect();
             return [...d.querySelectorAll('.session-plan-body,.form:has(.plan-participation),.plan-participation,.plan-participation label,.plan-group:has(.plan-participation),.plan-meeting-hint,.form:has(.plan-participation)>.actions,.form:has(.plan-participation)>.actions button.save')].map(e=>{
               const b=e.getBoundingClientRect(),s=getComputedStyle(e);
               return [e.className,b.left-r.left,b.top-r.top,b.width,b.height,s.margin,s.padding,e.scrollWidth>e.clientWidth+1];
             });
           });
           console.log('PLAN PARTICIPATION '+JSON.stringify({route:c.id,width:w,metrics}));
           if(metrics.filter(m=>m[0]==='plan-participation').length!==1||metrics.some(m=>m[7]))structuralGeometry.failures.push({route:c.id,width:w,metrics});
         }
         if(['booking-new','booking-edit'].includes(c.id)){
           const inspect=(page,selector)=>page.locator('dialog[open] '+selector).evaluate(grid=>{
             const r=grid.getBoundingClientRect(),css=getComputedStyle(grid);
             return {width:r.width,gap:css.gap,columns:css.gridTemplateColumns,
               items:[...grid.querySelectorAll('button')].filter(b=>b.getClientRects().length).map(b=>{
                 const v=b.getBoundingClientRect(),s=getComputedStyle(b),range=document.createRange();range.selectNodeContents(b);const t=range.getBoundingClientRect();
                 return {label:b.textContent.trim(),x:v.left-r.left,w:v.width,h:v.height,font:s.fontSize,weight:s.fontWeight,padding:s.padding,border:s.borderWidth,radius:s.borderRadius,
                   clipped:v.left<r.left-1||v.right>r.right+1||t.left<v.left-1||t.right>v.right+1||t.top<v.top-1||t.bottom>v.bottom+1};
               })};
           });
           const [source,target]=await Promise.all([inspect(ref,'#dn-slots .dn-slot-grid'),inspect(actual,'.booking-time-grid')]);
           const issues=[];
           if(!source.items.length||!target.items.length)issues.push('time grid empty');
           if(Math.abs(source.width-target.width)>1||source.gap!==target.gap)issues.push({reason:'grid width/gap',source:{width:source.width,gap:source.gap},target:{width:target.width,gap:target.gap}});
           const matched=source.items.flatMap(a=>{const b=target.items.find(x=>x.label===a.label);return b?[{a,b}]:[];});
           if(!matched.length)issues.push('no shared time option');
           for(const {a,b} of matched){
             const keys=['font','weight','padding','border','radius'];
             if(keys.some(k=>a[k]!==b[k])||Math.abs(a.h-b.h)>1||(source.items.length===target.items.length&&Math.abs(a.w-b.w)>1))issues.push({reason:'shared time button style',source:a,target:b});
           }
           for(const b of target.items)if(b.clipped)issues.push({reason:'time button clipped',button:b});
           const controls=actual.locator('dialog[open] .booking-rules');
           const state=await controls.evaluate(r=>{
             const d=r.closest('dialog'),grid=d.querySelector('.booking-time-grid'),fb=d.querySelector('.booking-time-feedback');
             const save=[...d.querySelectorAll('button')].find(e=>e.textContent.trim()==='Speichern');
             const top=e=>e.getBoundingClientRect().top-d.getBoundingClientRect().top;
             return {grid:top(grid),save:top(save),feedback:fb.getBoundingClientRect().bottom<=grid.getBoundingClientRect().top+1,visible:r.querySelector('summary').getClientRects().length>0};
           });
           if(w===1920){
             const original=await ref.locator('dialog[open] #dn-slots .dn-slot-grid').evaluate(grid=>{
               const d=grid.closest('dialog'),save=[...d.querySelectorAll('button')].find(e=>e.textContent.trim()==='Speichern'&&e.getClientRects().length);
               const top=e=>e.getBoundingClientRect().top-d.getBoundingClientRect().top;
               return {grid:top(grid),save:top(save)};
             });
             if(Math.abs(original.grid-state.grid)>1||Math.abs(original.save-state.save)>1)issues.push({reason:'Desktop slot and save alignment',original,state});
           }
           if(!state.feedback||!state.visible)issues.push({reason:'Missing rules or availability feedback above slots',state});
           console.log('BOOKING CONTROL POSITION '+JSON.stringify({route:c.id,width:w,state}));
           structuralGeometry.cases.push({route:c.id,width:w,component:'booking-slot-grid',source,target,issues});
           console.log('BOOKING SLOT GRID '+JSON.stringify({route:c.id,width:w,matched:matched.length,source:source.items[0],target:target.items[0],issues}));
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'booking-slot-grid',issues});
         }
         const m=await measurements(ref,0),n=await measurements(actual,1),diffs=[];
         // Reference header width and close control are measured independently
         // from total dialog height, which can grow with additional fields.
         if(w===1920&&/^(plan-new|plan-existing|booking-new|booking-edit|absence-new|absence-edit|topic-new|hours-profile-new)$/.test(c.id)){
           const source=referenceLayout.buttons.find(b=>b.label==='×'),target=actualLayout.buttons.find(b=>b.label==='×');
           const reference=m.dialogHeading,production=n.dialogHeading;
           const differences=[];
           if(!reference||!production||Math.abs(reference.width-production.width)>1)differences.push('heading width');
           if(!source||!target)differences.push('close button missing');
           else for(const key of ['x','y','w','h','font','weight','padding','border','radius']){
             if(typeof source[key]==='number'?Math.abs(source[key]-target[key])>1:source[key]!==target[key])differences.push('close '+key);
           }
           structuralGeometry.cases.push({route:c.id,width:w,component:'dialog-header',reference,production,source,target});
           if(differences.length)structuralGeometry.failures.push({route:c.id,width:w,component:'dialog-header',differences,reference,production,source,target});
         }
         if([900,768].includes(w)&&['booking-detail','calendar-booking-detail'].includes(c.id)){
           const source=referenceLayout.buttons.find(b=>b.label==='×'),target=actualLayout.buttons.find(b=>b.label==='×');
           const reference=m.dialogHeading,production=n.dialogHeading,issues=[];
           if(!reference||!production||Math.abs(reference.width-production.width)>1||Math.abs(reference.top-production.top)>1)issues.push({reason:'Reference tablet heading',reference,production});
           if(!source||!target)issues.push({reason:'Reference tablet close control missing'});
           else for(const key of ['x','y','w','h','font','weight','padding','border','radius']){
             if(typeof source[key]==='number'?Math.abs(source[key]-target[key])>1:source[key]!==target[key])issues.push({reason:'Reference tablet close '+key,source,target});
           }
           structuralGeometry.cases.push({route:c.id,width:w,component:'booking-tablet-header',reference,production,source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'booking-tablet-header',issues});
           console.log('BOOKING TABLET HEADER '+JSON.stringify({route:c.id,width:w,reference,production,source,target,issues}));
         }
         // The outlined neutral actions use the original primary-color
         // contour on desktop and mobile, not the generic table-border gray.
         // Compare rendered RGB values across native color representations.
         if(/^(plan-new|plan-existing|booking-new|booking-edit|booking-detail|calendar-booking-detail|absence-new|absence-edit|topic-new|hours-profile-new|holiday-new|school-period-new|special-period-new|contact-new)$/.test(c.id)){
           const neutralColors=page=>page.locator('dialog[open]').first().evaluate(d=>{
             const cv=document.createElement('canvas');cv.width=cv.height=1;const ctx=cv.getContext('2d',{willReadFrequently:true});
             const rgba=v=>{ctx.clearRect(0,0,1,1);ctx.fillStyle=v;ctx.fillRect(0,0,1,1);return [...ctx.getImageData(0,0,1,1).data];};
             return [...d.querySelectorAll('button,a.button')].filter(b=>['×','Abbrechen'].includes(b.textContent.trim())).map(b=>{const s=getComputedStyle(b);return {label:b.textContent.trim(),color:rgba(s.color),border:rgba(s.borderTopColor)};});
           });
           const [source,target]=await Promise.all([neutralColors(ref),neutralColors(actual)]),issues=[];
           for(const a of source){const b=target.find(n=>n.label===a.label);if(!b||['color','border'].some(key=>a[key].some((v,i)=>Math.abs(v-b[key][i])>1)))issues.push({source:a,target:b??null});}
           const expectedCount=['booking-detail','calendar-booking-detail'].includes(c.id)?1:2;
           if(source.length!==expectedCount||target.length!==expectedCount)issues.push({reason:'Original neutral actions missing',source,target});
           structuralGeometry.cases.push({route:c.id,width:w,component:'neutral-dialog-colors',source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'neutral-dialog-colors',issues});
           console.log('NEUTRAL DIALOG COLORS '+JSON.stringify({route:c.id,width:w,source,target,issues}));
         }
         for(const name of ['dialog','dialogHeading']){
           for(const [key,value] of Object.entries(m[name]||{})){
             const other=n[name]?.[key];if(typeof value==='number'?typeof other!=='number'||Math.abs(value-other)>1:value!==other)diffs.push({component:name,attribute:key,reference:value,actual:other??null});
           }
         }
         const id=w+'-dialog-'+c.id;
         const refShot=await ref.screenshot({path:out+'/'+id+'-reference.png',animations:'disabled'});
         const actualShot=await actual.screenshot({path:out+'/'+id+'-actual.png',animations:'disabled'});
         dialogs.push({route:c.id,width:w,status:diffs.length?'DIFFERENT':'COMPONENT_MATCH',differences:diffs,referenceLayout,actualLayout,pixels:pixelDifference(refShot,actualShot)});
         // Also measure the open dialog itself, without unrelated list data
         // and navigation behind its backdrop. Full-page evidence is retained.
         const isolatedRef=await ref.locator('dialog[open]').first().screenshot({path:out+'/'+id+'-isolated-reference.png',animations:'disabled'});
         const isolatedActual=await actual.locator('dialog[open]').first().screenshot({path:out+'/'+id+'-isolated-actual.png',animations:'disabled'});
         const isolatedPixels=pixelDifference(isolatedRef,isolatedActual);
         if(c.id==='plan-existing'){
           const root=actual.locator('#session-plan-dialog[open]'),link=root.locator('input[name=open_link]');
           const preserved=await link.inputValue();
           if(!preserved||await link.isVisible()||await link.isDisabled())throw Error('Missing saved link or invalid collapsed link state');
           await root.locator('.edit-saved-link').click({timeout:5000});
           if(!await link.isVisible()||await link.inputValue()!==preserved)throw Error('Saved link could not be edited without losing the URL');
           console.log('SAVED TEAMS LINK EDIT '+w+' PASS');
         }
         if((c.id==='booking-detail'&&(w===1920||w===390))||(w===1920&&['color-picker','date-picker','plan-new','absence-edit','hours-profile-new'].includes(c.id)))visualReview(id,isolatedRef,isolatedActual);
         if(c.id==='date-picker'){
           // Compare the actual native month/year controls and every button to
           // the immutable master. The accessible focus indicator is intentionally
           // retained, and is not treated as a geometry error.
           const issues=[];
           if(referenceLayout.buttons.length!==actualLayout.buttons.length)issues.push('button count');
           for(const [index,a] of referenceLayout.buttons.entries()){
             const b=actualLayout.buttons[index];if(!b||a.label!==b.label){issues.push({reason:'button label',a,b});continue;}
             for(const key of ['x','y','w','h','radius','padding','font','weight']){
               if(typeof a[key]==='number'?Math.abs(a[key]-b[key])>1:a[key]!==b[key])issues.push({reason:key,label:a.label,reference:a[key],actual:b[key]});
             }
           }
           const styles=page=>page.locator('dialog.r52-date-picker .r52-date-nav').evaluate(el=>Object.fromEntries(['select','input'].map(tag=>{
             const s=getComputedStyle(el.querySelector(tag));return [tag,{appearance:s.appearance,borderStyle:s.borderTopStyle,borderWidth:s.borderTopWidth,borderColor:s.borderTopColor,backgroundImage:s.backgroundImage}];
           })));
           const [source,target]=await Promise.all([styles(ref),styles(actual)]);
           for(const tag of ['select','input'])for(const key of Object.keys(source[tag]))if(source[tag][key]!==target[tag][key])issues.push({reason:tag+' '+key,reference:source[tag][key],actual:target[tag][key]});
           structuralGeometry.cases.push({route:c.id,width:w,component:'date-picker-controls',source,target,issues});
           console.log('DATE PICKER CONTROLS '+JSON.stringify({width:w,source,target,issues}));
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'date-picker-controls',issues});
         }
         if(c.id==='color-picker'){
           // The immutable master has dark-on-dark inherited heading ink on
           // this dark picker. Keep actual text readable; record the raw
           // mismatch and verify contrast rather than copying the defect.
           const contrast=async page=>page.locator('dialog[open].sm-picker header').evaluate(header=>{
             const fg=getComputedStyle(header.querySelector('strong,h2,h3')).color,bg=getComputedStyle(header).backgroundColor;
             const lum=v=>v.match(/\d+(?:\.\d+)?/g).slice(0,3).map(Number).map(n=>n/255).map(n=>n<=.04045?n/12.92:((n+.055)/1.055)**2.4).reduce((a,v,i)=>a+v*[.2126,.7152,.0722][i],0);
             const a=lum(fg),b=lum(bg);return {foreground:fg,background:bg,ratio:(Math.max(a,b)+.05)/(Math.min(a,b)+.05)};
           });
           const [source,target]=await Promise.all([contrast(ref),contrast(actual)]);
           const issues=target.ratio<4.5?[{reason:'Color picker title has insufficient contrast',source,target}]:[];
           structuralGeometry.cases.push({route:c.id,width:w,component:'picker-heading-contrast',source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'picker-heading-contrast',issues});
           console.log('PICKER HEADING CONTRAST '+JSON.stringify({width:w,source,target,issues}));
           const hexGeometry=page=>page.locator('dialog[open].sm-picker').evaluate(dialog=>{
             const field=dialog.querySelector('.cp-code').getBoundingClientRect(),row=dialog.querySelector('.cp-hex').getBoundingClientRect(),sample=dialog.querySelector('.cp-sample').getBoundingClientRect(),sv=dialog.querySelector('.cp-sv').getBoundingClientRect();
             return {width:field.width,rowWidth:row.width,rightInset:row.right-field.right,gap:field.left-sample.right,svRightInset:sv.right-field.right};
           });
           const [sourceHex,targetHex]=await Promise.all([hexGeometry(ref),hexGeometry(actual)]);
           const hexIssues=Object.keys(sourceHex).filter(k=>Math.abs(sourceHex[k]-targetHex[k])>1).map(k=>({reason:k,reference:sourceHex[k],actual:targetHex[k]}));
           structuralGeometry.cases.push({route:c.id,width:w,component:'picker-hex-field',source:sourceHex,target:targetHex,issues:hexIssues});
           if(hexIssues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'picker-hex-field',issues:hexIssues});
           console.log('PICKER HEX FIELD '+JSON.stringify({width:w,source:sourceHex,target:targetHex,issues:hexIssues}));
           const picker=actual.locator('dialog[open].sm-picker'),channels=picker.locator('.cp-rgb input'),code=picker.locator('.cp-code');
           const modes=await picker.evaluate(dialog=>{
             const root=document.documentElement,original=[root.dataset.theme,root.dataset.personalColors],results=[];
             const lum=c=>c.match(/[\d.]+/g).slice(0,3).map(x=>Number(x)/255).map(x=>x<=.04045?x/12.92:((x+.055)/1.055)**2.4).reduce((sum,x,i)=>sum+x*[.2126,.7152,.0722][i],0);
             try{
               for(const theme of ['light','dark'])for(const colors of ['organization','monochrome','contrast']){
                 root.dataset.theme=theme;root.dataset.personalColors=colors;
                 const ratios=[...dialog.querySelectorAll('header strong,.cp-body strong,.cp-code,.cp-rgb input,footer button')].map(el=>{
                   let parent=el;
                   while(parent&&getComputedStyle(parent).backgroundColor==='rgba(0, 0, 0, 0)')parent=parent.parentElement;
                   const fg=lum(getComputedStyle(el).color),bg=lum(getComputedStyle(parent).backgroundColor);
                   return (Math.max(fg,bg)+.05)/(Math.min(fg,bg)+.05);
                 });
                 results.push({theme,colors,ratios});
               }
             }finally{[root.dataset.theme,root.dataset.personalColors]=original;}
             return results;
           });
           console.log('PICKER MODES '+JSON.stringify({w,modes}));
           assert(modes.length===6&&modes.every(m=>m.ratios.length===8&&m.ratios.every(r=>r>=4.5)),'Picker text must remain readable in all appearance modes');
           const applyColor=picker.locator('footer button').last();
           const savedColor=await actual.locator('input[name=nameplate_bg]').first().inputValue();
           const swatch=actual.locator('input[name=nameplate_bg]+button.sm-color-trigger').first();
           assert.equal(await swatch.getAttribute('aria-haspopup'),'dialog');
           assert.equal(await swatch.getAttribute('aria-description'),'Aktuelle Farbe '+savedColor.toUpperCase());
           for(const [index,wrong] of [[0,''],[1,'256'],[2,'1.5']]){
             const channel=channels.nth(index);
             await channel.fill(wrong);
             await applyColor.click();
             assert.ok(await channel.evaluate(x=>!x.validity.valid&&document.activeElement===x),'Invalid component focuses the RGB field');
             assert.ok(await code.evaluate(x=>x.validity.valid),'Valid HEX must not receive RGB errors');
             assert.equal(await actual.locator('input[name=nameplate_bg]').first().inputValue(),savedColor);
             await channel.fill(String(index+1));
           }
           assert.equal(await code.inputValue(),'#010203');
           await code.focus();
           await code.evaluate(el=>el.setSelectionRange(3,5));
           await actual.keyboard.type('af');
           assert.equal(await code.inputValue(),'#01AF03');
           assert.equal(await code.evaluate(el=>el.selectionStart),5,'HEX caret stays after the replaced channel');
           await actual.keyboard.press('Delete');
           await actual.keyboard.type('c');
           assert.equal(await code.inputValue(),'#01AFC3');
           assert.equal(await code.evaluate(el=>el.selectionStart),6);
           assert.deepEqual(await channels.evaluateAll(nodes=>nodes.map(n=>n.value)),['1','175','195']);
           const planeControl=picker.locator('.cp-sv');
           await planeControl.click({button:'right',position:{x:8,y:8}});
           assert.equal(await code.inputValue(),'#01AFC3','context click leaves the color unchanged');
           await planeControl.press('ArrowDown');
           const adjusted=await code.inputValue();
           assert.notEqual(adjusted,'#01AFC3');
           assert.ok((await planeControl.getAttribute('aria-label')).includes(adjusted));
           assert.equal(await actual.locator('input[name=nameplate_bg]').first().inputValue(),savedColor);
           console.log('PICKER HEX CARET PASS '+w);
           await channels.first().fill('');
           await code.fill('#123456');
           assert.deepEqual(await channels.evaluateAll(nodes=>nodes.map(n=>n.validity.valid?n.value:null)),['18','52','86']);
           await picker.locator('footer button').first().click();
           assert.equal(await actual.locator('input[name=nameplate_bg]').first().inputValue(),savedColor);
           console.log('PICKER RGB RECOVERY PASS '+w);
           const owner=actual.locator('input[name=nameplate_bg]').first();
           await actual.locator(c.actualTrigger).first().click();
           await picker.waitFor({state:'visible'});
           await code.fill('#AABBCC');
           await owner.evaluate(i=>i.disabled=true);
           await picker.waitFor({state:'hidden'});
           assert.equal(await owner.inputValue(),savedColor,'locked field discards pending edits');
           await owner.evaluate(i=>i.disabled=false);
           await actual.locator(c.actualTrigger).first().click();
           await picker.waitFor({state:'visible'});
           assert.equal(await code.inputValue(),savedColor.toUpperCase(),'reopened picker reads stored color');
           await actual.keyboard.press('Escape');
           await picker.waitFor({state:'hidden'});
           console.log('PICKER OWNER RECOVERY PASS '+w);
         }
         dialogComponents.push({route:'isolated-dialog-'+id,width:w,status:isolatedPixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:isolatedPixels,notes:'Real dialog only; values and historical extensions may differ; no masks applied.'});
         if(c.id==='booking-detail'||c.id==='calendar-booking-detail'){
           // Decompose the existing dialog after capturing the full raw pixels.
           // Operational details (topic, ICS, live jobs and edit controls) have
           // no counterpart in the demo. Compare the shared real components
           // without hiding or removing any production content.
           const inspect=(dialog,reference)=>dialog.evaluate((e,reference)=>{
             const root=e.querySelector('.dn-booking-detail'),r=root.getBoundingClientRect(),measure=n=>{
               const b=n.getBoundingClientRect(),s=getComputedStyle(n);return {x:b.x-r.x,y:b.y-r.y,w:b.width,h:b.height,padding:s.padding,gap:s.gap,margin:s.margin,radius:s.borderRadius,border:s.border,background:s.backgroundColor,font:s.fontSize,weight:s.fontWeight,color:s.color,grid:s.gridTemplateColumns};
             };
             const get=sel=>[...root.querySelectorAll(sel)].map(n=>({label:n.matches('h3')?n.textContent.trim():n.querySelector('strong,small')?.textContent?.trim()||'',...measure(n)}));
             const footer=e.querySelector(reference?'.dn-dialog-form>.form-actions':'.booking-record-footer');
             const body=e.querySelector(reference?'.dn-dialog-form':'.session-plan-body');
             return {bodyPadding:getComputedStyle(body).padding,root:measure(root),summary:get('.dn-question-summary'),people:get('.dn-detail-grid>div'),workflow:get('.dn-workflow>div'),headings:get('h3'),footer:footer?{...measure(footer),buttons:[...footer.querySelectorAll('button,a.button')].map(n=>({label:n.textContent.trim(),...measure(n)}))}:null};
           },reference);
           const source=await inspect(ref.locator('dialog[open]').first(),true),target=await inspect(actual.locator('dialog[open]').first(),false),issues=[];
           if(source.bodyPadding!==target.bodyPadding)issues.push({reason:'Booking detail dialog body inset',reference:source.bodyPadding,actual:target.bodyPadding});
           for(const key of ['summary','people','workflow']){
             if(source[key].length!==target[key].length){issues.push({key,reason:'Shared component missing',source:source[key].length,target:target[key].length});continue;}
             for(let i=0;i<source[key].length;i++){
               const a=source[key][i],b=target[key][i];
               if(['padding','gap','radius'].some(k=>a[k]!==b[k])||['x','w'].some(k=>Math.abs(a[k]-b[k])>1))issues.push({key,i,source:a,target:b});
             }
           }
           for(const a of source.headings){
             const b=target.headings.find(n=>n.label===a.label);
             if(!b||['font','weight','margin','color'].some(k=>a[k]!==b[k])||Math.abs(a.h-b.h)>1)
               issues.push({reason:'Original booking detail section heading',source:a,target:b});
           }
           const sourceOutlook=source.headings.find(h=>h.label==='Outlook & Teams'),targetOutlook=target.headings.find(h=>h.label==='Outlook & Teams');
           if(!sourceOutlook||!targetOutlook||Math.abs(sourceOutlook.y-targetOutlook.y)>2)issues.push({reason:'Outlook / Teams must immediately follow the original appointment and participant cards',reference:sourceOutlook,target:targetOutlook});
           const jobsHeading=target.headings.find(h=>h.label==='Versand- und Synchronisationsaufträge'),extensionHeading=target.headings.find(h=>h.label==='Weitere Termindaten');
           if(!jobsHeading||!extensionHeading||extensionHeading.y<=jobsHeading.y)issues.push({reason:'Additional appointment metadata must follow the original workflow',target:target.headings});
           if(!target.footer?.buttons.some(b=>b.label==='Schließen'))issues.push({reason:'No close action'});
           else{
             for(const b of target.footer.buttons)if(b.x<target.footer.x-1||b.x+b.w>target.footer.x+target.footer.w+1||b.h<32)issues.push({reason:'Footer action outside visible rail',button:b,footer:target.footer});
             for(const b of target.footer.buttons){
               const a=source.footer?.buttons.find(x=>x.label===b.label);if(!a)continue;
               const keys=['padding','radius','font','weight'];
               if(keys.some(k=>a[k]!==b[k])||Math.abs(a.h-b.h)>1||Math.abs(a.w-b.w)>1)
                 issues.push({reason:'Shared footer action geometry differs',source:a,target:b});
             }
             for(let i=0;i<target.footer.buttons.length;i++)for(let j=i+1;j<target.footer.buttons.length;j++){const a=target.footer.buttons[i],b=target.footer.buttons[j];if(Math.min(a.x+a.w,b.x+b.w)-Math.max(a.x,b.x)>1&&Math.min(a.y+a.h,b.y+b.h)-Math.max(a.y,b.y)>1)issues.push({reason:'Footer actions overlap',a,b});}
           }
           const extension=await actual.locator('dialog[open]').first().evaluate(d=>{
             const card=d.querySelector('.booking-meta'),actions=d.querySelector('.booking-detail-actions');
             const rect=n=>{const r=n.getBoundingClientRect();return {x:r.x,y:r.y,w:r.width,h:r.height};};
             const cancel=actions?.querySelector('.danger-outline'),edit=actions?.querySelector('.secondary-button');
             return {card:card?rect(card):null,fields:[...(card?.querySelectorAll('div')??[])].map(n=>({label:n.querySelector('dt')?.textContent,value:n.querySelector('dd')?.textContent,...rect(n),overflow:n.scrollWidth>n.clientWidth+1})),cancel:cancel?{color:getComputedStyle(cancel).color,background:getComputedStyle(cancel).backgroundColor,border:getComputedStyle(cancel).borderTopColor,...rect(cancel)}:null,edit:edit?{color:getComputedStyle(edit).color,background:getComputedStyle(edit).backgroundColor,...rect(edit)}:null};
           });
           if(!extension.card||extension.fields.map(x=>x.label).join('|')!=='Sprechstundentyp|Ende|Terminpuffer|Beratungsthema'||extension.fields.some(f=>!f.value||f.overflow||f.x<extension.card.x-1||f.x+f.w>extension.card.x+extension.card.w+1))
             issues.push({reason:'Booking metadata card missing, clipped or incomplete',extension});
           if(extension.cancel&&extension.edit){
             if(extension.cancel.color===extension.edit.color||extension.cancel.background!==extension.edit.background||extension.cancel.border===extension.edit.background)
               issues.push({reason:'Cancellation action must use distinct outlined danger styling',extension});
             if(Math.abs(extension.cancel.y-extension.edit.y)>1&&w>=600)
               issues.push({reason:'Booking actions are on different baselines',extension});
           }
           // Date filters are also real record-dialog controls. Unlike the
           // full-size date entry field, only the outer filter label has a frame.
           const filters=page=>page.locator('dialog[open] .dn-date-filter').evaluateAll(labels=>labels.map(el=>{
             const box=el.getBoundingClientRect(),outer=getComputedStyle(el),inner=getComputedStyle(el.querySelector('.r52-date-control')),input=getComputedStyle(el.querySelector('.r52-date-display'));
             const button=el.querySelector('.r52-date-toggle'),b=button.getBoundingClientRect();
             return {label:el.querySelector('span:first-child')?.textContent,height:box.height,outerRadius:outer.borderRadius,outerBorder:outer.borderTopWidth,outerPadding:outer.padding,innerBorder:inner.borderTopWidth,inputFontSize:input.fontSize,inputBorder:input.borderTopWidth,innerShadow:inner.boxShadow,buttonWidth:b.width,buttonHeight:b.height,buttonInside:b.left>=box.left&&b.right<=box.right+1};
           }));
           const [sourceDates,targetDates]=await Promise.all([filters(ref),filters(actual)]);
           const dateIssues=[];
           if(sourceDates.length!==targetDates.length||targetDates.length!==2)dateIssues.push('date filter count');
           for(const [i,a] of sourceDates.entries()){
             const b=targetDates[i];if(!b){dateIssues.push('missing '+a.label);continue;}
             for(const key of ['label','outerRadius','outerBorder','outerPadding','innerBorder','inputFontSize','inputBorder','innerShadow','buttonWidth','buttonHeight','height'])if(typeof a[key]==='number'?Math.abs(a[key]-b[key])>1:a[key]!==b[key])dateIssues.push({label:a.label,key,reference:a[key],actual:b[key]});
             if(!b.buttonInside)dateIssues.push('date control is clipped: '+b.label);
           }
           structuralGeometry.cases.push({route:c.id,width:w,component:'table-date-filters',source:sourceDates,target:targetDates,issues:dateIssues});
           console.log('TABLE DATE FILTERS '+JSON.stringify({route:c.id,width:w,source:sourceDates,target:targetDates,issues:dateIssues}));
           if(dateIssues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'table-date-filters',issues:dateIssues});
           console.log('BOOKING DETAIL COMPONENTS '+JSON.stringify({route:c.id,width:w,source,target,issues}));
           structuralGeometry.cases.push({route:c.id,width:w,component:'booking-detail-shared',source,target,issues});
           if(issues.length)structuralGeometry.failures.push({route:c.id,width:w,component:'booking-detail-shared',issues});
         }
       }finally{ref.off('dialog',dismiss);actual.off('dialog',dismiss);}
     }catch(e){dialogs.push({route:c.id,width:w,status:'NOT_COMPARABLE',error:e.message});}
   }
 }
 // Public contact/question dialog is a separate document in the preview.
 // Drive both existing controls and inspect the true dialog within each frame;
 // do not remove the actual read-only preview protection.
 for(const [w,h] of [[1920,1080],[390,844]]){
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#theme-designer/offer/1');await ref.reload();
     await ref.evaluate(()=>{readRoute();render();document.querySelectorAll('.dn-demo').forEach(e=>e.style.display='none');});
     await actual.goto(base+'?page=theme&theme_type='+f.published);
     const device=w===390?'mobile':'desktop';
     await ref.locator('#approval-width').selectOption(device);
     await actual.locator('#theme-preview-width').selectOption(device);
     const rf=ref.frameLocator('#approval-frame'),af=actual.frameLocator('#theme-preview-frame');
     await Promise.all([rf.locator('#headline').waitFor(),af.locator('#headline').waitFor()]);
     await ref.locator('#approval-contact').click();
     await actual.locator('#theme-preview-dialog').click();
     const rd=rf.locator('#contact-dialog[open]'),ad=af.locator('#theme-contact-preview[open]');
     await Promise.all([rd.waitFor(),ad.waitFor()]);
     const geometry=el=>el.evaluate(d=>{
       const q=d.getBoundingClientRect();
       const style=getComputedStyle(d);
       const buttons=[...d.querySelectorAll('button,a.button')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden');
       const parts=[...d.querySelectorAll('h2,p,.contact-grid label,.privacy,.dialog-actions')].map(e=>{const b=e.getBoundingClientRect(),cs=getComputedStyle(e);return [e.tagName,e.className,b.top-q.top,b.height,cs.fontSize,cs.lineHeight];});
       return {parts,width:q.width,height:q.height,viewport:innerWidth,borderRadius:style.borderRadius,
        boundsOk:q.left>=-1&&q.right<=innerWidth+1,
        buttons:buttons.map(b=>({text:b.textContent.trim(),height:b.getBoundingClientRect().height,clipped:b.scrollWidth>b.clientWidth+3}))};
     });
     const [referenceLayout,actualLayout]=await Promise.all([geometry(rd),geometry(ad)]);
     const paint=dialog=>dialog.evaluate(el=>{
       const root=el.ownerDocument.documentElement;
       const colors=['h2','p','.contact-grid label','.contact-grid input','.privacy','.dialog-actions button:first-child','.dialog-actions button:last-child'].map(selector=>{
         const css=getComputedStyle(el.querySelector(selector));return [selector,css.color,css.backgroundColor];
       });
       return {colors,palette:root.dataset.r02Palette,mode:root.dataset.theme,ink:getComputedStyle(el).getPropertyValue('--text').trim()};
     });
     const referencePaint=await paint(rd),actualPaint=await paint(ad);
     console.log('CONTACT DIALOG PAINT '+JSON.stringify({w,referencePaint,actualPaint}));
     assert.deepEqual(actualPaint.colors,referencePaint.colors,'Contact dialog foreground and background pairs at '+w);
     const id=w+'-dialog-contact-preview';
     console.log('CONTACT PREVIEW SIZE '+JSON.stringify({w,referenceLayout,actualLayout}));
     const issues=[];
     for(const key of ['width','height'])if(Math.abs(referenceLayout[key]-actualLayout[key])>1)issues.push({key,expected:referenceLayout[key],actual:actualLayout[key]});
     for(const [index,part] of referenceLayout.parts.entries()){
       const current=actualLayout.parts[index];
       if(!current||Math.abs(part[2]-current[2])>1||Math.abs(part[3]-current[3])>1||part[4]!==current[4]||part[5]!==current[5])issues.push({index,part,current});
     }
     if(issues.length)structuralGeometry.failures.push({route:'contact-preview-field-layout',width:w,issues});
     const privacy=ad.locator('label.check.privacy');
     assert.equal(await privacy.locator('a[href]').count(),0);
     assert(await ad.locator('button.save').isDisabled());
     assert(await privacy.locator('input[required][type=checkbox]').isVisible());
     assert(await privacy.evaluate(e=>{const box=e.getBoundingClientRect(),t=e.querySelector('span').getBoundingClientRect();return t.left>=box.left&&t.right<=box.right+1&&t.bottom<=box.bottom+1;}));
     // A tall scaled iframe can leave a modal outside the visible preview.
     // Scroll only, preserving the HTML, CSS and native controls on both sides.
     const centerPreview=async(page,frameSelector,selector)=>{
       await page.locator(frameSelector).evaluate(async (frame,selector)=>{
         const box=frame.closest('#approval-viewport,#theme-preview-viewport');
         const rect=()=>{const r=frame.getBoundingClientRect(),d=frame.contentDocument.querySelector(selector).getBoundingClientRect();return r.top+(d.top+d.height/2)*r.height/frame.offsetHeight;};
         if(box&&box.scrollHeight>box.clientHeight){
           const b=box.getBoundingClientRect();
           box.scrollBy({top:rect()-b.top-b.height/2,behavior:'instant'});
         }
         window.scrollBy({top:rect()-innerHeight/2,behavior:'instant'});
         await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
       },selector);
     };
     await Promise.all([centerPreview(ref,'#approval-frame','#contact-dialog'),centerPreview(actual,'#theme-preview-frame','#theme-contact-preview')]);
     assert(await ad.evaluate(el=>el.ownerDocument.activeElement===el.querySelector('.contact-grid label')),'Preview opens at the first contact field');
     const a=await rd.screenshot({path:out+'/'+id+'-reference.png',animations:'disabled'});
     const b=await ad.screenshot({path:out+'/'+id+'-actual.png',animations:'disabled'});
     const pixels=pixelDifference(a,b);
     visualReview(id,a,b);
     for(const [side,buffer] of [['reference',a],['actual',b]]){
       const shot=PNG.sync.read(buffer);let ink=0;
       for(let i=0;i<shot.data.length;i+=4)if(shot.data[i]<120&&shot.data[i+1]<150&&shot.data[i+2]<190)ink++;
       console.log('CONTACT PREVIEW INK '+JSON.stringify({w,side,ink,width:shot.width,height:shot.height}));
       if(ink<500)structuralGeometry.failures.push({route:id,side,issue:'Missing contact dialog pixels',ink});
     }
     // The designer preview may expose editable-looking fields to demonstrate
     // appearance. It is never a submitting form: the sandbox, response CSP and
     // absence of executable scripts independently enforce that boundary.
     assert.equal(await actual.locator('#theme-preview-frame').getAttribute('sandbox'),'allow-same-origin');
     const previewResponse=await actual.request.get(base+'?design_preview='+f.published);
     assert.match(previewResponse.headers()['content-security-policy']||'',/form-action 'none'/);
     assert.equal(await af.locator('script').count(),0);
     dialogs.push({route:'contact-preview',width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',referenceLayout,actualLayout,pixels,notes:'Actual preview is non-submitting (sandbox, CSP and no script); required privacy acknowledgement intentionally retained.'});
     if(!actualLayout.boundsOk||actualLayout.buttons.some(b=>b.clipped))structuralGeometry.failures.push({route:'contact-preview',width:w,actualLayout});
     await ad.locator('button.step-back').click();
     await ad.waitFor({state:'hidden',timeout:3000});
     await actual.locator('#theme-preview-dialog').click();
     await ad.waitFor({state:'visible',timeout:3000});
     await actual.locator('#theme-preview-dialog').click();await ref.locator('#approval-contact').click();
     await ad.waitFor({state:'hidden',timeout:3000});
   }catch(e){dialogs.push({route:'contact-preview',width:w,status:'NOT_COMPARABLE',error:e.message});}
 }
 // Match the real production tables with identical names, status values and
 // action labels rendered by the immutable reference's table helper. The
 // production table is never replaced, restyled, or reduced to a test fixture.
 for(const [w,h] of [[1920,1080],[390,844]]){
   await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
   for(const [key,route] of Object.entries({'session-types':'types',topics:'topics',landingpages:'landing',profiles:'profiles',modules:'modules',
     dashboard:'dashboard',sessions:'sessions','my-sessions':'my_sessions',bookings:'bookings',questions:'questions',contacts:'contacts',reminders:'reminders',users:'users',
     activities:'audit',integrations:'integrations',hours:'hours',absences:'absences','my-hours':'my_hours','my-absences':'my_absences',
     'organization-calendar':'organization_calendar&year=2027','reports/sessions':'reports&year=all&report_tab=sessions','reports/participants':'reports&year=all&report_tab=participants','theme-designer':'theme',branding:'portal_design'})){
     const name='live-data-table-'+w+'-'+key.replaceAll('/','-');
     try{
       await actual.goto(base+'?page='+route);await ref.goto('file://'+file+'#'+key);await ref.reload();
       const production=actual.locator('.dn-data-table').first();await production.waitFor({timeout:5000});
       if(['session-types','modules','users'].includes(key)){
         const review=await production.evaluate(root=>{
           const issues=[];let checked=0;
           for(const row of root.querySelectorAll('tbody tr:not([hidden])')){
             const buttons=[...row.querySelectorAll('form button[data-confirm]')].filter(b=>b.getClientRects().length);
             const toggle=buttons.find(b=>b.textContent.trim()==='Deaktivieren');
             if(!toggle)continue;
             checked++;
             const remove=buttons.find(b=>b.textContent.trim()==='Löschen');
             if(!toggle.dataset.confirmRecord?.trim()||!toggle.dataset.confirm.trim())issues.push('Missing named confirmation');
             if(toggle.matches('.danger,.danger-outline,.save')||!toggle.matches('.secondary-button'))issues.push('Incorrect status action');
             if(remove&&(!remove.dataset.confirmRecord?.trim()||getComputedStyle(remove).color===getComputedStyle(toggle).color))issues.push('Deletion indistinguishable or unnamed');
           }
           return {checked,issues};
         });
         console.log('STATUS ACTION REVIEW '+JSON.stringify({key,w,...review}));
         if(review.issues.length)structuralGeometry.failures.push({route:name,width:w,...review});
       }
       const data=await production.evaluate(root=>{
         const read=e=>(e.innerText??e.textContent).trim().replace(/\s+/g,' ');
         const headers=[...root.querySelectorAll('thead th')].map(th=>{let copy=th.cloneNode(true);copy.querySelectorAll('[aria-hidden=true]').forEach(n=>n.remove());return read(copy).replace(/\s*[↕↑↓]$/,'');});
         const rows=[...root.querySelectorAll('tbody tr:not([hidden]):not([data-empty])')].map(tr=>[...tr.cells].map(td=>{
           const controls=td.matches('.action-cell,.dn-action-col')?[...td.querySelectorAll('a.button,button')].filter(x=>x.getClientRects().length).map(b=>({label:read(b),danger:b.matches('.danger,.dn-danger'),primary:b.matches('.save,.primary-button'),toggle:/_(?:toggle|active)$/.test(b.closest('form')?.querySelector('input[name=action]')?.value??''),disabled:b.disabled||b.getAttribute('aria-disabled')==='true'})):[];
           const badge=td.querySelector('.status-badge,.pill,.badge');
           const person=td.querySelector('.dn-usercell'),name=person?.querySelector('strong')?.textContent?.trim(),img=person?.querySelector('img');
           let photo=null;
           if(img?.complete&&img.naturalWidth){try{const canvas=document.createElement('canvas');canvas.width=img.naturalWidth;canvas.height=img.naturalHeight;canvas.getContext('2d').drawImage(img,0,0);photo=canvas.toDataURL('image/png');}catch{}}
           // Preserve the semantic text layout when replaying live rows.
           // Flattening a contact's name + email or a topic's secondary
           // label into one line inflated the reference column widths.
           // Reconstruct only inert text tags; never copy app-specific
           // classes, styles, URLs, IDs, forms or event handlers.
           const escapeText=v=>v.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
           const richNode=n=>{
             if(n.nodeType===Node.TEXT_NODE)return escapeText(n.textContent);
             if(n.nodeType!==Node.ELEMENT_NODE)return '';
             const tag=n.tagName.toLowerCase(),body=[...n.childNodes].map(richNode).join('');
             if(tag==='br')return '<br>';
             if(['strong','b','small','em','i','div','p'].includes(tag))return '<'+tag+'>'+body+'</'+tag+'>';
             return body;
           };
           const rich=!controls.length&&!person&&!badge&&td.querySelector('br,strong,b,small,em,i,div,p')?[...td.childNodes].map(richNode).join(''):null;
           return {text:read(td),rich,badge:badge?read(badge):null,person:name?{name,photo}:null,controls};
         }));
         return {headers,rows};
       });
       assert.ok(data.headers.length,'real production table, populated or empty');
       await ref.evaluate(({data,name,key})=>{
         readRoute();pages[selectedPage]=()=>{const body=panel('Komponentenvergleich',table(data.headers,data.rows.map((row,index)=>row.map(cell=>cell.controls.length?actions(...cell.controls.map(a=>a.danger?danger(a.label,a.toggle?'toggle-fixture':'delete-fixture',index):button(a.label,a.toggle?'toggle-fixture':'fixture',index,a.primary,a.disabled))):cell.person?r52UserCell(cell.person):cell.badge===cell.text?badge(cell.text,cell.text==='Entwurf'||cell.text==='Änderungen offen'?'offen':cell.text==='Veröffentlicht'||cell.text==='Zugeordnet'?'abgeschlossen':cell.text==='Nicht zugeordnet'?'archiviert':undefined):(cell.rich??e(cell.text)))),{id:name}));return head('Komponentenvergleich','')+(key==='dashboard'?'<div class="dashboard-main"><div class="dn-stack">'+body+'</div><div class="dashboard-side dn-stack"></div></div>':body);};render();
         document.querySelectorAll('.dn-demo').forEach(n=>n.style.display='none');
       },{data,name,key});
       const original=ref.locator('.dn-data-table').first();await original.waitFor();
       const read=el=>[...el.querySelectorAll('tbody tr:not([hidden])')].map(tr=>[...tr.cells].map(td=>(td.querySelector('.dn-usercell strong')?.textContent??td.innerText??td.textContent).trim().replace(/\s+/g,' ')));
       const [referenceRows,actualRows]=await Promise.all([original.evaluate(read),production.evaluate(read)]);
       // Compare displayed sRGB channels, including colors expressed via color-mix().
       // A canvas resolves both computed style syntaxes without modifying either page.
       const statusPaint=root=>{
         const ctx=document.createElement('canvas').getContext('2d',{willReadFrequently:true});
         const rgb=value=>{ctx.clearRect(0,0,1,1);ctx.fillStyle=value;ctx.fillRect(0,0,1,1);return Array.from(ctx.getImageData(0,0,1,1).data);};
         return [...root.querySelectorAll('tbody tr:not([hidden]) :is(.status-badge,.badge)')].map(e=>{
           const css=getComputedStyle(e);
           return {label:e.textContent.trim(),bg:rgb(css.backgroundColor),fg:rgb(css.color)};
         });
       };
       const [sourceBadges,liveBadges]=await Promise.all([original.evaluate(statusPaint),production.evaluate(statusPaint)]);
       const checkedLabels=new Set(),badgeIssues=[];
       for(const badge of liveBadges){
         if(!['Abgelaufen','Läuft gerade','Verfügbar','Nicht eingerichtet','Importiert','Nicht vorgesehen','Demodaten','Inaktiv','Abgesagt','Entfällt','Storniert'].includes(badge.label))continue;
         const expected=sourceBadges.find(b=>b.label===badge.label);
         checkedLabels.add(badge.label);
         if(!expected||expected.bg.some((channel,i)=>Math.abs(channel-badge.bg[i])>1))badgeIssues.push({expected,badge});
       }
       if(checkedLabels.size){
         console.log('TABLE STATUS PAINT '+JSON.stringify({name,labels:[...checkedLabels],issues:badgeIssues.slice(0,3)}));
         structuralGeometry.cases.push({route:name,component:'status-background',labels:[...checkedLabels],issues:badgeIssues});
         if(badgeIssues.length)structuralGeometry.failures.push({route:name,component:'status-background',issues:badgeIssues});
       }
       if(key==='profiles'){
         const initials=el=>[...el.querySelectorAll('.dn-usercell')].map(cell=>({name:cell.querySelector('strong')?.textContent.trim(),initials:cell.querySelector('.dn-mini-avatar img')?null:(cell.querySelector('.dn-mini-avatar').dataset.initials??cell.querySelector('.dn-mini-avatar').textContent.trim())}));
         const [sourceInitials,targetInitials]=await Promise.all([original.evaluate(initials),production.evaluate(initials)]);
         for(const person of sourceInitials){const target=targetInitials.find(x=>x.name===person.name);if(person.initials!==null&&target?.initials!==null)assert.equal(target?.initials,person.initials,'original initials for '+person.name);}
       }

       assert.deepEqual(referenceRows.map(row=>row.map(v=>v.replace(/\s+/g,''))),actualRows.map(row=>row.map(v=>v.replace(/\s+/g,''))),'same table cell contents and action labels');
       const inspect=el=>{const r=el.getBoundingClientRect();return [...el.querySelectorAll('thead th,tbody td,tbody .action-cell :is(a.button,button),tbody .dn-action-col :is(a.button,button)')].filter(n=>n.getClientRects().length).map(n=>{const b=n.getBoundingClientRect(),c=getComputedStyle(n);return {label:(n.innerText??n.textContent).trim().replace(/\s+/g,' '),tag:n.tagName,x:b.x-r.x,y:b.y-r.y,w:b.width,h:b.height,font:c.fontSize,weight:c.fontWeight,padding:c.padding,radius:c.borderRadius,color:c.color,bg:c.backgroundColor,letterSpacing:c.letterSpacing};});};
       const [source,target]=await Promise.all([original.evaluate(inspect),production.evaluate(inspect)]);
       // Compare actual primary controls with the source helper separately
       // from variations in column widths, row content or vertical scroll.
       const primaryControls=await production.evaluate(root=>[...root.querySelectorAll('tbody tr:not([hidden]):not([data-empty]) :is(.action-cell,.dn-action-col) :is(a.button,button)')].filter(b=>b.getClientRects().length).map(b=>b.matches('.save,.primary-button')));
       const actionRows=rows=>rows.filter(cell=>['A','BUTTON'].includes(cell.tag));
       const expectedControls=actionRows(source),liveControls=actionRows(target);
       if(primaryControls.some(Boolean)){
         const issues=[];
         if(expectedControls.length!==primaryControls.length||liveControls.length!==primaryControls.length)issues.push({expected:expectedControls.length,live:liveControls.length,count:primaryControls.length});
         for(const [index,primary] of primaryControls.entries()){
           if(!primary)continue;
           const a=expectedControls[index],b=liveControls[index];
           if(!a||!b||a.label!==b.label||a.padding!==b.padding||Math.abs(a.w-b.w)>1||Math.abs(a.h-b.h)>1)
             issues.push({index,source:a&&[a.label,a.padding,a.w,a.h],live:b&&[b.label,b.padding,b.w,b.h]});
         }
         const entry={route:name,component:'primary-table-controls',count:primaryControls.filter(Boolean).length,issues};
         console.log('PRIMARY TABLE CONTROLS '+JSON.stringify(entry));
         structuralGeometry.cases.push(entry);
         if(issues.length)structuralGeometry.failures.push(entry);
       }
       if(w===390&&['contacts','users','profiles','reports/participants'].includes(key)){
         const headings=rows=>rows.filter(cell=>cell.tag==='TH').map(({label,x,w})=>({label,x,w}));
         const left=headings(source),right=headings(target);
         const issues=[];
         if(!left.length||left.length!==right.length)issues.push('missing column');
         // Measure the default reference view first. The same table also
         // has a wide reading mode with the original 200px minimum.
         const toggle=production.locator('td:is([data-label="E-Mail"],[data-label="Login-E-Mail"]) .dn-text-width:visible').first();
         const expanded=await toggle.evaluate(el=>{
           el.click();
           return [...el.closest('table').querySelectorAll('thead tr:first-child th')].map(th=>({w:th.getBoundingClientRect().width,x:th.getBoundingClientRect().left-th.closest('table').getBoundingClientRect().left}));
         });
         let emailExtra=0;
         for(const [index,column] of left.entries()){
           const current=expanded[index],email=/E-Mail/.test(column.label);
           if(!right[index]||Math.abs(column.w-right[index].w)>1/64)issues.push({index,column,compact:right[index]});
           const expectedWidth=email?Math.max(200,column.w):column.w;
           if(!current||Math.abs(expectedWidth-current.w)>1||Math.abs(column.x+emailExtra-current.x)>1)
             issues.push({index,column,current});
           if(email)emailExtra+=expectedWidth-column.w;
         }
         const cells=await production.evaluate(root=>[...root.querySelectorAll('td[data-label="E-Mail"],td[data-label="Login-E-Mail"]')].filter(el=>el.getClientRects().length).map(el=>({width:el.getBoundingClientRect().width,overflow:el.scrollWidth-el.clientWidth})));
         if(!cells.length||cells.some(cell=>cell.overflow>1||cell.width<198))issues.push({unreadable:cells});
         await toggle.evaluate(el=>{el.click();el.closest('.table-scroll').scrollLeft=0;});
         const result={route:name,component:'mobile-identity-columns',emailExtra,columns:right.length,addresses:cells.length,issues};
         console.log('IDENTITY COLUMN CHECK '+JSON.stringify(result));
         structuralGeometry.cases.push(result);
         if(issues.length)structuralGeometry.failures.push(result);
       }
       if(w===390&&['my-hours','hours','my-absences','absences','integrations'].includes(key)){
         const advisorWidths={route:name,reference:source[0]?.w,actual:target[0]?.w};
         console.log('MOBILE ADVISOR WIDTH '+JSON.stringify(advisorWidths));
         if(key==='my-hours'){
           const issues=[];
           if(!source.length||source.length!==target.length)issues.push('missing cells');
           for(const [index,cell] of source.entries()){
             if(!target[index]||Math.abs(cell.x-target[index].x)>1||Math.abs(cell.w-target[index].w)>1)
               issues.push({index,expected:[cell.x,cell.w],actual:[target[index]?.x,target[index]?.w]});
           }
           const entry={route:name,component:'mobile-personal-hours-columns',issues};
           structuralGeometry.cases.push(entry);
           if(issues.length)structuralGeometry.failures.push(entry);
         }
       }
       if(w===390&&key==='organization-calendar'){
         const issues=[];
         if(source.length!==target.length||!source.some(c=>c.label.startsWith('Bezeichnung'))||!source.some(c=>c.label==='Bearbeiten'))issues.push('missing holiday cells or actions');
         for(const [index,cell] of source.entries()){
           const actualCell=target[index];
           if(!actualCell||Math.abs(cell.x-actualCell.x)>0.1||Math.abs(cell.w-actualCell.w)>0.1)
             issues.push({index,expected:[cell.x,cell.w],actual:[actualCell?.x,actualCell?.w]});
         }
         const entry={route:name,component:'mobile-holiday-columns-and-actions',issues};
         structuralGeometry.cases.push(entry);
         if(issues.length)structuralGeometry.failures.push(entry);
       }
       // Compare the actual trailing table edge even on read-only lists.
       // The original helper applies this rule to every final column,
       // not merely to an action column.
       if(data.headers.length>1&&(w===1920||key==='activities')){
         const a=source.filter(e=>e.tag==='TH').at(-1),b=target.filter(e=>e.tag==='TH').at(-1);
         if(a&&b&&a.padding!==b.padding)structuralGeometry.failures.push({route:name,component:'final-table-header-gutter',sourcePadding:a.padding,targetPadding:b.padding});
       }
       // Real PHP submit controls may be direct children or wrapped in
       // div.actions. Check every visible semantic status action, not
       // only the synthetic wide table fixture.
       const toggles=await production.evaluate(root=>[...root.querySelectorAll('.dn-row-action-wrap form:has(>input[name=action])')].filter(form=>/_(?:toggle|active)$/.test(form.querySelector('input[name=action]').value)&&!form.closest('dialog')).flatMap(form=>[...form.querySelectorAll(':scope>button,:scope>.actions>button')].filter(n=>n.getClientRects().length).map(n=>({label:n.textContent.trim(),action:form.querySelector('input[name=action]').value,width:n.getBoundingClientRect().width,minWidth:getComputedStyle(n).minWidth}))));
       for(const toggle of toggles)if(toggle.width<111||parseFloat(toggle.minWidth)<112)structuralGeometry.failures.push({route:name,component:'live-status-toggle',toggle});
       if(toggles.length)console.log('LIVE STATUS ACTIONS '+JSON.stringify({route:name,actions:toggles}));
       const referenceHeaders=source.filter(e=>e.tag==='TH'),actualHeaders=target.filter(e=>e.tag==='TH');
       if(referenceHeaders.length===actualHeaders.length){
         for(let i=0;i<referenceHeaders.length;i++)if(referenceHeaders[i].letterSpacing!==actualHeaders[i].letterSpacing)structuralGeometry.failures.push({route:name,component:'table-header-tracking',label:referenceHeaders[i].label,expected:referenceHeaders[i].letterSpacing,actual:actualHeaders[i].letterSpacing});
         if(!data.rows.length||data.rows.every(row=>row.length===1)){
           for(let i=0;i<referenceHeaders.length;i++){
             const a=referenceHeaders[i],b=actualHeaders[i],delta=Object.fromEntries(['x','y','w','h'].map(k=>[k,Math.abs(a[k]-b[k])]));
             if(w===1920&&Object.values(delta).some(v=>v>1))structuralGeometry.failures.push({route:name,component:'empty-table-header',label:a.label,delta});
           }
         }
       }
       if(w===1920&&['session-types','topics','landingpages','profiles','modules','dashboard','sessions','contacts','users','hours','my-hours','reports/sessions','reports/participants','theme-designer','activities'].includes(key)){
         const sourceHeaders=source.filter(e=>e.tag==='TH'),targetHeaders=target.filter(e=>e.tag==='TH');
         assert.equal(sourceHeaders.length,targetHeaders.length,'same column count');
         for(let i=0;i<sourceHeaders.length;i++){
           const a=sourceHeaders[i],b=targetHeaders[i];
           const delta=Object.fromEntries(['x','y','w','h'].map(k=>[k,Math.abs(a[k]-b[k])]));
           if(Object.values(delta).some(v=>v>1)||a.padding!==b.padding)structuralGeometry.failures.push({route:name,component:'same-content-table-header',label:a.label,delta,sourcePadding:a.padding,targetPadding:b.padding});
         }
       }
       const a=await original.screenshot({path:out+'/'+name+'-reference.png',animations:'disabled'}),b=await production.screenshot({path:out+'/'+name+'-actual.png',animations:'disabled'});
       const pixels=pixelDifference(a,b);
       headerComponents.push({route:name,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target});
       // Compare unmodified screenshots, keeping the dominant colour changes
       // per table region separate from text and record-count differences.
       if(['absences','sessions','modules','users','topics','questions','contacts','reports/sessions'].includes(key)){
         const paint=root=>{
           const origin=root.getBoundingClientRect();
           const result={};
           for(const [role,selector] of Object.entries({search:'input[type=search],.table-search,.dn-search input',select:'select',filter:'button[type=submit],.dn-filter-button',head:'thead tr',label:'thead th',row:'tbody tr:not([hidden])',cell:'tbody tr:not([hidden]) td',action:'tbody tr:not([hidden]) :is(button,a.button)',badge:'tbody .badge'})){
             const node=root.querySelector(selector);
             if(!node)continue;
             const rect=node.getBoundingClientRect(),style=getComputedStyle(node);
             result[role]={x:rect.left-origin.left,y:rect.top-origin.top,w:rect.width,h:rect.height,bg:style.backgroundColor,fg:style.color,top:style.borderTop,bottom:style.borderBottom,left:style.borderLeft,shadow:style.boxShadow,font:style.fontSize,padding:style.padding,placeholder:node.tagName==='INPUT'?getComputedStyle(node,'::placeholder').color:''};
           }
           return result;
         };
         const [left,right]=await Promise.all([original.evaluate(paint),production.evaluate(paint)]);
         const styles={};
         for(const [role,props] of Object.entries(left)){
           if(!right[role])continue;
           for(const [prop,value] of Object.entries(props)){
             const other=right[role][prop];
             if(value!==other&&!([value,other].every(v=>typeof v==='string'&&v.startsWith('0px '))))(styles[role]??={})[prop]=[value,other];
           }
         }
         const first=PNG.sync.read(a),second=PNG.sync.read(b),regions={};
         for(let y=0;y<Math.min(first.height,second.height);y++){
           const band=y<left.head?.y?'filters':y<left.row?.y?'head':'body';
           const counts=regions[band]??=new Map();
           for(let x=0;x<Math.min(first.width,second.width);x++){
             const before=first.data.readUInt32BE((y*first.width+x)*4),after=second.data.readUInt32BE((y*second.width+x)*4);
             if(before===after)continue;
             const pair=before.toString(16).padStart(8,'0')+'>'+after.toString(16).padStart(8,'0');
             counts.set(pair,(counts.get(pair)||0)+1);
           }
         }
         for(const role of ['search','select']){
           if(left[role]?.shadow==='none'&&right[role]&&right[role].shadow!=='none')structuralGeometry.failures.push({route:name,component:role,issue:'Unexpected shadow on resting toolbar control',styles:styles[role]});
         }
         const pairs=Object.fromEntries(Object.entries(regions).map(([k,v])=>[k,[...v].sort((a,b)=>b[1]-a[1]).slice(0,5)]));
         console.log('TABLE PAINT '+JSON.stringify({name,styles,pairs}));
       }
       // Whole-list composition with the same production records, heading
       // content and action labels. Render the original helpers together,
       // not a CSS clone. Keep all actual controls and visible content in
       // the screenshot, including additional production-only controls.
       if(['session-types','topics','landingpages','profiles','modules','users','branding','theme-designer','sessions','my-sessions','bookings','questions','contacts','reminders','activities','integrations','hours','absences','my-hours','my-absences','organization-calendar','reports/sessions','reports/participants'].includes(key)){
         const composition='same-data-list-'+w+'-'+key;
         try{
           const liveMain=actual.locator('main#main'),refMain=ref.locator('main.content');
           const content=await production.evaluate(table=>{
             const read=e=>e?.textContent?.trim()??'';
             const controls=root=>[...(root?.querySelectorAll('a,button')??[])].filter(e=>e.getClientRects().length&&!e.hidden).map(e=>({label:read(e),tag:e.tagName,primary:e.matches('.primary-action,.primary-button,.save'),danger:e.matches('.danger,.dn-danger'),disabled:e.disabled||e.getAttribute('aria-disabled')==='true'}));
             const main=table.closest('main'),heading=main.querySelector('.page-heading'),panel=table.closest('.panel'),panelHead=panel.querySelector('.panel-header');
             return {heading:{title:read(heading.querySelector('h1')),description:read(heading.querySelector('p')),actions:controls(heading.querySelector('.page-heading-actions'))},
               panel:{title:read(panelHead.querySelector('h2')),description:read(panelHead.querySelector('p')),actions:controls(panelHead.querySelector('.enterprise-list-heading-actions'))},
               visiblePanels:[...main.querySelectorAll('.panel')].filter(e=>e.getClientRects().length).length};
           });
           assert.ok(content.heading.title&&content.panel.title,'real list heading and panel title');
           await ref.evaluate(content=>{
             const controls=items=>items.map((a,i)=>a.tag==='A'?'<a class="'+(a.primary?'primary-button':'secondary-button')+(a.danger?' dn-danger':'')+'" href="#dashboard">'+e(a.label)+'</a>':button(a.label,a.danger?'delete-composition-fixture':'composition-fixture',i,a.primary,a.disabled)).join('');
             const root=document.getElementById('page'),originalTable=root.querySelector('.dn-data-table');
             const headingControls=controls(content.heading.actions);
             // As in the original activity page, scope actions form a single group.
             const heading=head(content.heading.title,content.heading.description,content.route==='activities'?actions(headingControls):headingControls);
             root.innerHTML=heading+panel(content.panel.title,originalTable.outerHTML,controls(content.panel.actions),content.panel.description);
           },{...content,route:key});
           const regions=main=>{
             const origin=main.getBoundingClientRect(),measure=e=>{const r=e.getBoundingClientRect(),s=getComputedStyle(e);return {x:r.x-origin.x,y:r.y-origin.y,w:r.width,h:r.height,padding:s.padding,margin:s.margin,background:s.backgroundColor,radius:s.borderRadius,fontSize:s.fontSize,fontWeight:s.fontWeight,lineHeight:s.lineHeight};};
             const parts={heading:'.page-heading',headingTitle:'.page-heading h1',headingActions:'.page-heading-actions,.dashboard-page-heading-actions',panel:'.panel',panelHeader:'.panel-header',panelTitle:'.panel-header h2',toolbar:'.dn-data-toolbar,.table-tools',table:'.dn-data-table table',columns:'.dn-data-table thead',firstRow:'.dn-data-table tbody tr'};
             const table=main.querySelector('.dn-data-table'),panel=table?.closest('.panel');
             return Object.fromEntries(Object.entries(parts).flatMap(([name,selector])=>{
               const e=name==='panel'?panel:(name.startsWith('heading')?main:panel)?.querySelector(selector);
               return e&&e.getClientRects().length?[[name,measure(e)]]:[];
             }));
           };
           const [refRegions,liveRegions]=await Promise.all([refMain.evaluate(regions),liveMain.evaluate(regions)]);
           if(['bookings','profiles','organization-calendar'].includes(key)){
             const measureActions=main=>{
               const root=main.querySelector('.dn-data-table').closest('.panel').querySelector('.panel-header');
               const origin=root.getBoundingClientRect();
               return [...root.querySelectorAll('a,button')].filter(e=>e.getClientRects().length).map(e=>{
                 const r=e.getBoundingClientRect(),css=getComputedStyle(e);
                 return [e.textContent.trim(),r.left-origin.left,r.top-origin.top,r.width,r.height,css.padding,css.fontWeight,css.fontSize,css.lineHeight,css.borderWidth];
               });
             };
             const boxes={key,w,reference:await refMain.evaluate(measureActions),actual:await liveMain.evaluate(measureActions)};
             console.log('PANEL ACTION BOXES '+JSON.stringify(boxes));
             if(w===390&&key==='bookings'){
               const failures=await liveMain.evaluate(main=>{
                 const panel=main.querySelector('.dn-data-table').closest('.panel').querySelector('.panel-header');
                 const bounds=panel.getBoundingClientRect();
                 const controls=[...panel.querySelectorAll('a,button')].filter(node=>node.getClientRects().length);
                 return controls.filter((node,i)=>{
                   const a=node.getBoundingClientRect();
                   return a.left<bounds.left-1||a.right>bounds.right+1||a.top<bounds.top-1||a.bottom>bounds.bottom+1||
                     node.scrollWidth>node.clientWidth+1||node.scrollHeight>node.clientHeight+1||
                     controls.slice(i+1).some(other=>{
                       const b=other.getBoundingClientRect();
                       const sameRow=Math.min(a.bottom,b.bottom)>Math.max(a.top,b.top)+1;
                       return sameRow&&(Math.min(a.right,b.right)>Math.max(a.left,b.left)+1||
                         Math.abs(a.top-b.top)>1||Math.abs(a.bottom-b.bottom)>1);
                     });
                 }).map(node=>node.textContent.trim());
               });
               const [list,series,history,free,repeat,grid]=boxes.actual;
               if(!grid||boxes.actual.some(a=>Math.abs(a[4]-40)>0.5)||
                  Math.abs(list[2]-series[2])>.5||Math.abs(repeat[2]-grid[2])>.5||
                  Math.abs(history[3]-free[3])>.5||Math.abs(free[3]-repeat[3]-grid[3]-8)>.5||
                  [history[2]-list[2],free[2]-history[2],repeat[2]-free[2]].some(step=>Math.abs(step-48)>.5))
                 failures.push('Mobile booking navigation and actions require four aligned 40px rows');
               if(failures.length||boxes.actual.length!==boxes.reference.length)
                 structuralGeometry.failures.push({route:composition,component:'mobile-booking-actions',failures,...boxes});
             }
             if(w===1920||key==='profiles'||key==='organization-calendar'){
               const problems=boxes.reference.filter((r,i)=>{
                 const a=boxes.actual[i];
                 return !a||r.some((v,j)=>typeof v==='number'?Math.abs(v-a[j])>1:v!==a[j]);
               });
               if(!boxes.reference.length||problems.length||boxes.reference.length!==boxes.actual.length)
                 structuralGeometry.failures.push({route:composition,component:'panel-actions',...boxes});
             }
           }
           const issues=[];
           if(w===1920&&key==='activities'){
             for(const region of ['headingTitle','headingActions']){
               const a=refRegions[region],b=liveRegions[region];
               if(!a||!b||['x','y','w','h'].some(k=>a[k]!==b[k]))
                 issues.push({reason:'Activity scope group geometry',region,reference:a,actual:b});
             }
           }
           // Booking-specific layout is asserted against the original route.
           // Generic list construction has a different header in R08.61.
           if(w===1920&&key==='bookings')console.log('GENERIC BOOKING OFFSETS '+JSON.stringify(
             ['panelHeader','panelTitle','toolbar','table'].map(part=>[part,refRegions[part].y,liveRegions[part].y])));
           for(const region of ['heading','headingActions']){
             const a=refRegions[region],b=liveRegions[region];
             if(a&&b&&a.lineHeight!==b.lineHeight)issues.push({reason:'Original heading line metrics',region,reference:a.lineHeight,actual:b.lineHeight});
           }
           if(w===390&&!['hours','organization-calendar','reports/sessions','reports/participants'].includes(key)){
             // Measure from the bottom of the real heading, independent of
             // any wrapping and the prototype's oversized mobile title track.
             const gap=regions=>regions.panel.y-regions.heading.y-regions.heading.h;
             const reference=gap(refRegions),actualGap=gap(liveRegions);
             if(!Number.isFinite(actualGap)||!Number.isFinite(reference)||Math.abs(reference-actualGap)>0.5)
               issues.push({reason:'Mobile heading-to-list spacing',reference,actual:actualGap});
             console.log('MOBILE LIST GAP '+JSON.stringify({key,reference,actual:actualGap}));
           }
           if(w===390&&['modules','integrations','branding'].includes(key)){
             const metrics=region=>({height:region.panelHeader.h,titleWidth:region.panelTitle.w,offset:region.panelTitle.y-region.panelHeader.y,filterTop:region.toolbar.y-region.panelHeader.y});
             const expected=metrics(refRegions),actualMetrics=metrics(liveRegions);
             console.log('PHONE PANEL DESCRIPTION '+JSON.stringify({key,expected,actualMetrics,markup:await liveMain.locator('.panel-header').first().evaluate(h=>[h.nextElementSibling?.className,[...h.children].map(c=>[c.className,c.childElementCount,c.querySelectorAll('p').length])])}));
             if(Object.keys(expected).some(k=>Math.abs(expected[k]-actualMetrics[k])>.5))issues.push({reason:'Phone list description and filter alignment',expected,actualMetrics});
           }
           if(w===390&&['users','reminders','activities'].includes(key)){
             const geometry=await liveMain.locator('.dn-data-toolbar').first().evaluate(root=>{
               const rect=n=>n.getBoundingClientRect();
               const fields=[...root.querySelectorAll('.dn-toolbar-fields>*')].filter(n=>n.getClientRects().length);
               const overlap=fields.some((n,i)=>fields.slice(i+1).some(m=>{
                 const a=rect(n),b=rect(m);
                 return Math.min(a.right,b.right)>Math.max(a.left,b.left)+.5&&Math.min(a.bottom,b.bottom)>Math.max(a.top,b.top)+.5;
               }));
               const dates=[...root.querySelectorAll('.r52-date-display')].map(n=>{
                 const ctx=document.createElement('canvas').getContext('2d'),css=getComputedStyle(n);
                 ctx.font=css.fontWeight+' '+css.fontSize+' '+css.fontFamily;
                 return {available:n.clientWidth,required:Math.ceil(ctx.measureText('28.12.2027').width)};
               });
               return {overlap,dates,fields:fields.length,width:rect(root).width,table:root.parentNode.className,tableWidth:rect(root.parentNode).width,container:getComputedStyle(root.parentNode).container,grid:[...root.querySelectorAll('.dn-toolbar-fields')].map(n=>getComputedStyle(n).gridTemplateColumns),id:root.id};
             });
             const refH=refRegions.toolbar.h,liveH=liveRegions.toolbar.h;
             console.log('MOBILE EXTRA FILTERS '+JSON.stringify({key,refH,liveH,...geometry}));
             if(Math.abs(refH-liveH)>.5||geometry.overlap||geometry.fields!==(key==='users'?5:6)||geometry.dates.length!==(key==='users'?0:2)||geometry.dates.some(d=>d.available<d.required))
               issues.push({reason:'Phone filter height, overlap or date legibility',refH,liveH,...geometry});
           }
           if(w===390&&['topics','reminders','branding'].includes(key)){
             const a=refRegions.headingTitle,b=liveRegions.headingTitle;
             if(!a||!b||Math.abs(a.x-b.x)>0.5||Math.abs(a.w-b.w)>0.5)
               issues.push({reason:'Mobile list title alignment',reference:a,actual:b});
           }
           if(refRegions.headingActions&&liveRegions.headingActions&&refRegions.headingActions.margin!==liveRegions.headingActions.margin)
             issues.push({reason:'Heading action alignment',reference:refRegions.headingActions.margin,actual:liveRegions.headingActions.margin});
           if(content.heading.description&&refRegions.headingTitle&&liveRegions.headingTitle&&refRegions.headingTitle.margin!==liveRegions.headingTitle.margin)
             issues.push({reason:'Original title margin',reference:refRegions.headingTitle.margin,actual:liveRegions.headingTitle.margin});
           if(w===1920&&key==='integrations'&&Math.abs(refRegions.panel.y-liveRegions.panel.y)>1)
             issues.push({reason:'Original Graph overview heading-to-panel spacing',reference:refRegions.panel.y,actual:liveRegions.panel.y});
           // Native column sizing depends on content. Compare every heading
           // after loading the same records, in addition to the raw route.
           // Only this table was populated with matching records. Other lists
           // on the same page (archives, jobs, holidays) have their own schemas.
           const columnMetrics=main=>[...(main.querySelector('.dn-data-table table')?.tHead?.rows[0]?.cells??[])].map(cell=>{
             const rect=cell.getBoundingClientRect(),css=getComputedStyle(cell);
             return {w:rect.width,h:rect.height,min:css.minWidth,padding:css.padding,whiteSpace:css.whiteSpace};
           });
           const [sourceColumns,targetColumns]=await Promise.all([refMain.evaluate(columnMetrics),liveMain.evaluate(columnMetrics)]);
           if(key==='activities'&&w===1920){
             const measureDates=main=>{
               const source=main.querySelector('.dn-data-table table'),copy=source.cloneNode(true);
               const rows=Array.from(copy.tBodies[0].rows).filter(row=>row.cells.length>1);
               const stamps=rows.map(row=>row.cells[0]);
               copy.style.visibility='hidden';
               copy.setAttribute('inert','');
               source.after(copy);
               const widths=()=>Array.from(copy.tHead.rows[0].cells,c=>c.getBoundingClientRect().width);
               const snapshots=[];
               try{
                 for(const iso of ['2026-12-31 11:11:11','2027-08-08 08:08:08','2027-03-15 14:27:53']){
                   const [date,clock]=iso.split(' ');
                   for(const cell of stamps){
                     const parts=cell.querySelectorAll('.dn-time-token');
                     if(parts.length===2){parts[0].textContent=date;parts[1].textContent=clock;}
                     else cell.textContent=iso;
                   }
                   snapshots.push(widths());
                 }
               }finally{copy.remove();}
               return snapshots;
             };
             const [a,b]=await Promise.all([refMain.evaluate(measureDates),liveMain.evaluate(measureDates)]);
             console.log('UTC WIDTHS',JSON.stringify({a,b}));
             assert.equal(a.length,3,'Check all three timestamp variants');
             assert.ok(a.every(widths=>widths.length===5&&widths.every(value=>value>0)),'Measure all five visible audit columns');
             assert.deepEqual(b,a,'Desktop UTC timestamp variants preserve exact reference column widths');
           }
           console.log('SAME DATA COLUMNS '+JSON.stringify({route:composition,source:sourceColumns,target:targetColumns}));
           const comparable=sourceColumns.length>0&&sourceColumns.length===targetColumns.length;
           listColumnAudit.push({route:key,width:w,columns:sourceColumns.length,actualColumns:targetColumns.length,
             maxWidthDifference:comparable?Math.max(...sourceColumns.map((col,i)=>Math.abs(col.w-targetColumns[i].w))):null});
           // Compare every visible body row relative to its own table. A
           // differently sized heading must not hide a row-level regression.
           const dateTypography=main=>[...main.querySelectorAll('.dn-data-table .dn-date-filter .r52-date-display')].filter(el=>el.getClientRects().length).slice(0,2).map(el=>{
             const style=getComputedStyle(el);
             return [style.fontSize,style.fontWeight,style.lineHeight];
           });
           const [dateSource,dateTarget]=await Promise.all([refMain.evaluate(dateTypography),liveMain.evaluate(dateTypography)]);
           if(dateSource.length&&dateTarget.length){
             console.log('DATE TYPOGRAPHY '+JSON.stringify({key,w,dateSource,dateTarget}));
             if(JSON.stringify(dateSource)!==JSON.stringify(dateTarget))issues.push({reason:'Date filter typography',dateSource,dateTarget});
           }
           const bodyMetrics=main=>{
             const table=main.querySelector('.dn-data-table table');
             const origin=table.getBoundingClientRect().top;
             return [...table.querySelectorAll('tbody>tr')].filter(row=>row.getClientRects().length).map(row=>{
               const b=row.getBoundingClientRect();return {top:b.top-origin,height:b.height};
             });
           };
           const [beforeRows,afterRows]=await Promise.all([refMain.evaluate(bodyMetrics),liveMain.evaluate(bodyMetrics)]);
           const changedRows=[];
           for(let index=0;index<Math.max(beforeRows.length,afterRows.length);index++){
             const a=beforeRows[index],b=afterRows[index];
             if(!a||!b||Math.abs(a.top-b.top)>1||Math.abs(a.height-b.height)>1)
               changedRows.push({index,reference:a,actual:b});
           }
           listRowAudit.push({route:key,width:w,referenceCount:beforeRows.length,actualCount:afterRows.length,changedRows});
           if(['branding','absences','my-absences'].includes(key)&&(!beforeRows.length||changedRows.length))
             issues.push({reason:'Palette or absence table row height and position',changedRows});
           const landingTextList=['landingpages','theme-designer','sessions','my-sessions'].includes(key);
           if(w===390&&landingTextList){
             const cells=await liveMain.evaluate(main=>[...main.querySelectorAll('.dn-data-table table tbody td:is([data-label="Landingpage"],[data-label="Überschrift"],[data-label="Standardtyp (Formulare)"])')].filter(td=>td.getClientRects().length).map(td=>{
               const css=getComputedStyle(td);
               return {column:td.dataset.label,outerWidth:td.getBoundingClientRect().width,width:td.clientWidth-parseFloat(css.paddingLeft)-parseFloat(css.paddingRight),overflow:td.scrollWidth-td.clientWidth,wrap:css.overflowWrap,whiteSpace:css.whiteSpace};
             }));
             const clipped=cells.filter(c=>c.width<52||c.overflow>1||c.wrap!=='anywhere'||c.whiteSpace==='nowrap');
             if(!cells.length||clipped.length)issues.push({reason:'Landing text must fit the sortable column without clipping',cells:cells.length,clipped:clipped.slice(0,4)});
             console.log('MOBILE LANDING CELLS '+JSON.stringify({route:key,count:cells.length,clipped:clipped.length}));
           }
           const mobileText=['branding','questions','absences','my-absences'].includes(key);
           if(w===390&&mobileText){
             const audit=await liveMain.evaluate(main=>{
               const nodes=[...main.querySelectorAll('.dn-data-table :is(.profile-list-name,.prewrap,td.dn-date-only)')].filter(el=>el.getClientRects().length);
               const bad=[];
               for(const node of nodes){
                 const cell=node.closest('td').getBoundingClientRect();
                 const range=document.createRange();range.selectNodeContents(node);
                 const boxes=[...range.getClientRects()].filter(r=>r.width>0&&r.height>0);
                 const chips=[...node.querySelectorAll('.profile-list-swatches i')];
                 if(node.matches('.profile-list-name')&&(chips.length!==4||chips.some(chip=>{const b=chip.getBoundingClientRect();return b.width<10||b.height<6||b.top<node.firstElementChild.getBoundingClientRect().bottom+2;})))bad.push('palette');
                 if(node.matches('.dn-date-only')&&boxes.length!==1)bad.push('date');
                 if(boxes.some(r=>r.left<cell.left-1||r.right>cell.right+1||r.bottom>cell.bottom+1||r.top<cell.top-1))bad.push(node.className);
               }
               return {count:nodes.length,bad};
             });
             console.log('MOBILE CELL BOUNDS '+JSON.stringify({key,...audit}));
             if(!audit.count||audit.bad.length)issues.push({reason:'Mobile colour, question or date bounds',audit});
           }
           const utcList=['reminders','activities'].includes(key);
           if(w===390&&utcList){
             const stamps=await liveMain.evaluate(main=>[...main.querySelectorAll('.dn-data-table td.dn-utc-stamp')].filter(td=>td.getClientRects().length).map(td=>{
               const box=td.getBoundingClientRect();
               const tokens=[...td.querySelectorAll('.dn-time-token')];
               const parts=tokens.map(token=>{
                 const range=document.createRange();range.selectNodeContents(token);
                 return [...range.getClientRects()].filter(r=>r.width>0);
               });
               return parts.length===2&&parts.every(rects=>rects.length===1&&rects[0].left>=box.left-1&&rects[0].right<=box.right+1)&&
                 parts[0][0].bottom<=parts[1][0].top+1&&tokens.map(token=>token.textContent).join(' ')===td.textContent;
             }));
             console.log('MOBILE UTC RECORDS '+JSON.stringify({key,count:stamps.length,failed:stamps.filter(v=>!v).length}));
             if(!stamps.length||!stamps.every(Boolean))issues.push({reason:'Complete UTC date and clock on separate lines',stamps});
           }
           if(w===390&&key==='landingpages'){
             const expanded=await liveMain.evaluate(main=>{
               const el=main.querySelector('td[data-label="Landingpage"] .dn-text-width');
               el.click();
               const widths=[...el.closest('table').querySelectorAll('td:has(>.dn-text-width)')].filter(td=>td.getClientRects().length).map(td=>td.getBoundingClientRect().width);
               el.click();el.closest('.table-scroll').scrollLeft=0;return widths;
             });
             if(!expanded.length||expanded.some(x=>x<174))issues.push({reason:'Wide landing text',expanded});
           }
           if(w===1920||w===390){
             if(!sourceColumns.length||sourceColumns.length!==targetColumns.length)
               issues.push({reason:'Matching table column count',sourceColumns,targetColumns});
             sourceColumns.forEach((column,index)=>{
               if(!targetColumns[index]||Math.abs(column.w-targetColumns[index].w)>1/64)
                 issues.push({reason:'Matching record column width',index,reference:column.w,actual:targetColumns[index]?.w});
             });
           }
           // Preserve exact cell metrics for empty-state comparison, including
           // line-height and box sizing; the original row itself is unmodified.
           if(content.visiblePanels&&['absences','my-absences'].includes(key)){
             const empty=main=>[...main.querySelectorAll('.dn-data-table tbody tr:first-child>td')].map(e=>{const metrics=n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {tag:n.tagName,text:n.textContent.trim().slice(0,80),height:r.height,width:r.width,padding:s.padding,font:s.fontSize,lineHeight:s.lineHeight,minHeight:s.minHeight,display:s.display,boxSizing:s.boxSizing,color:s.color,border:s.border};};return {...metrics(e),children:[...e.querySelectorAll('a,button,.badge,.status-badge')].map(metrics)};});
             const [sourceCell,targetCell]=await Promise.all([refMain.evaluate(empty),liveMain.evaluate(empty)]);
             console.log('ABSENCE ROW CELLS '+JSON.stringify({route:composition,sourceCell,targetCell}));
             if(w===1920&&sourceCell.length&&targetCell.length===sourceCell.length&&Math.abs(sourceCell[0].height-targetCell[0].height)>1)
               issues.push({reason:'Original absence table row height',reference:sourceCell[0].height,actual:targetCell[0].height});
           }
           if(w===1920&&key==='reports/sessions'&&refRegions.toolbar&&liveRegions.toolbar&&Math.abs((refRegions.toolbar.y-refRegions.panelHeader.y)-(liveRegions.toolbar.y-liveRegions.panelHeader.y))>1.5)
             issues.push({reason:'Original report table toolbar immediately follows panel header',reference:refRegions.toolbar.y-refRegions.panelHeader.y,actual:liveRegions.toolbar.y-liveRegions.panelHeader.y});
           const listShadow=main=>main.locator('.dn-data-table').first().evaluate(t=>getComputedStyle(t.closest('.panel')).boxShadow);
           const [sourceShadow,liveShadow]=await Promise.all([listShadow(refMain),listShadow(liveMain)]);
           console.log('LIST PANEL SHADOW '+JSON.stringify({route:composition,sourceShadow,liveShadow}));
           if(sourceShadow!==liveShadow)issues.push({reason:'Original list shadow',sourceShadow,liveShadow});
           const a=refRegions.panelTitle,b=liveRegions.panelTitle,ah=refRegions.panelHeader,bh=liveRegions.panelHeader;
           if(!a||!b||!ah||!bh)issues.push({reason:'Shared list panel header missing',a,b,ah,bh});
           else{
             for(const property of ['fontSize','fontWeight','lineHeight'])if(a[property]!==b[property])issues.push({reason:'Original list panel title typography',property,reference:a[property],actual:b[property]});
             if(w===390&&content.panel.actions.length===0){
               const inset={route:composition,ref:a.y-ah.y,actual:b.y-bh.y,padding:[ah.padding,bh.padding],height:[ah.h,bh.h]};
               console.log('MOBILE LIST TITLE '+JSON.stringify(inset));
               if(Math.abs(inset.ref-inset.actual)>1/64||ah.padding!==bh.padding||Math.abs(ah.h-bh.h)>1/64)
                 issues.push({reason:'Mobile title rail geometry',inset});
             }
             if(w===1920&&Math.abs((a.y-ah.y)-(b.y-bh.y))>1.5)issues.push({reason:'Original desktop panel title vertical alignment',reference:a.y-ah.y,actual:b.y-bh.y});
             if(Math.abs((a.x-ah.x)-(b.x-bh.x))>1)issues.push({reason:'Original list panel title inset',reference:a.x-ah.x,actual:b.x-bh.x});
             // The source helper has a flexible 260px title rail. For
             // headers with no actions, both complete rail widths must
             // match, not merely the position of the first letter.
             if(content.panel.actions.length===0&&Math.abs(a.w-b.w)>1)issues.push({reason:'Original full-width panel title rail',reference:a.w,actual:b.w});
             if(a.h<=1.5*parseFloat(a.fontSize)&&b.h<=1.5*parseFloat(b.fontSize)&&Math.abs(a.h-b.h)>1)issues.push({reason:'Original single-line title height',reference:a.h,actual:b.h});
           }
           if(w===1920&&['session-types','topics','landingpages','bookings'].includes(key)){
             const [srcBox,dstBox]=await Promise.all([refMain.boundingBox(),liveMain.boundingBox()]);
             // The generic panel helper lacks the original booking tab container.
             // The unmodified bookings route checks the absolute table and field positions.
             // Check the space below the last panel independently on every short list.
             const bottom=(box,regions)=>box.height-regions.panel.y-regions.panel.h;
             if(!srcBox||!dstBox||Math.abs(bottom(srcBox,refRegions)-bottom(dstBox,liveRegions))>1)
               issues.push({reason:'Short list bottom inset',source:srcBox,target:dstBox});
             if(key!=='bookings'&&Math.abs(srcBox.height-dstBox.height)>1)
               issues.push({reason:'Short list must follow reference content height',source:srcBox,target:dstBox});
           }
           structuralGeometry.cases.push({route:composition+'-panel-title',width:w,issues});
           if(issues.length)structuralGeometry.failures.push({route:composition+'-panel-title',width:w,issues});
           const [refImage,liveImage]=await Promise.all([refMain.screenshot({path:out+'/'+composition+'-reference.png',animations:'disabled'}),liveMain.screenshot({path:out+'/'+composition+'-actual.png',animations:'disabled'})]);
           const comparison=pixelDifference(refImage,liveImage);
           // Both complete main-region screenshots remain the primary
           // evidence. Add the equal visible viewport independently so a
           // taller production list does not suppress all pixel diagnostics.
           await Promise.all([ref,actual].map(p=>p.evaluate(()=>{window.scrollTo({top:0,left:0,behavior:'instant'});})));
           const [rb,ab]=await Promise.all([refMain.boundingBox(),liveMain.boundingBox()]);
           let viewportPixels=null;
           if(rb&&ab){
             const width=Math.floor(Math.min(rb.width,ab.width,w-rb.x,w-ab.x)),height=Math.floor(Math.min(h-Math.max(0,rb.y),h-Math.max(0,ab.y)));
             if(width>0&&height>0){
               const [rp,ap]=await Promise.all([ref.screenshot({path:out+'/'+composition+'-viewport-reference.png',clip:{x:Math.max(0,rb.x),y:Math.max(0,rb.y),width,height},animations:'disabled'}),actual.screenshot({path:out+'/'+composition+'-viewport-actual.png',clip:{x:Math.max(0,ab.x),y:Math.max(0,ab.y),width,height},animations:'disabled'})]);
               viewportPixels=pixelDifference(rp,ap);
             }
           }

           const differences=Object.entries(refRegions).flatMap(([region,a])=>{const b=liveRegions[region];if(!b)return [{region,missing:true}];return Object.entries(a).filter(([k,v])=>typeof v==='number'?Math.abs(v-b[k])>1:v!==b[k]).map(([property,reference])=>({region,property,reference,actual:b[property]}));});
           headerComponents.push({route:composition,width:w,status:comparison.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:comparison,viewportPixels,reference:refRegions,actual:liveRegions,differences,visiblePanels:content.visiblePanels,notes:'Original generic list composition populated from real production records and labels; production-only elements remain visible.'});
           console.log('LIST COMPOSITION '+JSON.stringify({route:composition,pixels:comparison,viewportPixels,differences,visiblePanels:content.visiblePanels}));
           if(w===1920&&['session-types','activities','profiles','reminders'].includes(key))visualReview(composition,refImage,liveImage);
         }catch(e){headerComponents.push({route:composition,width:w,status:'NOT_COMPARABLE',error:e.message});console.log('LIST COMPOSITION ERROR '+composition+' '+e.message);}
       }

       if(['profiles','users'].includes(key)){
         // Run after unmodified screenshots. Exercise a broken image on a
         // temporary clone so no real portrait is removed during the check.
         const audit=await production.evaluate(root=>{
           const avatar=root.querySelector('.dn-mini-avatar[data-initials]');
           if(!avatar)return {issues:['missing portrait']};
           const sample=avatar.cloneNode(false),html=document.documentElement;
           const before=['data-theme','data-personal-colors'].map(k=>[k,html.getAttribute(k)]);
           const issues=[],samples=[];
           const luminance=rgb=>rgb.match(/[\d.]+/g).slice(0,3).reduce((sum,v,i)=>{
             const c=Number(v)/255;
             return sum+[.2126,.7152,.0722][i]*(c<=.04045?c/12.92:((c+.055)/1.055)**2.4);
           },0);
           try{
             avatar.after(sample);
             const broken=new Image();sample.append(broken);broken.dispatchEvent(new Event('error'));
             if(sample.querySelector('img')||!sample.dataset.initials||['none','normal','""'].includes(getComputedStyle(sample,'::before').content))issues.push('missing fallback');
             for(const mode of ['light','dark'])for(const colors of ['organization','monochrome','contrast']){
               html.dataset.theme=mode;html.dataset.personalColors=colors;
               const css=getComputedStyle(sample),a=luminance(css.color),b=luminance(css.backgroundColor);
               const ratio=(Math.max(a,b)+.05)/(Math.min(a,b)+.05);
               samples.push([mode,colors,css.backgroundColor,css.color,ratio.toFixed(2)]);
               if(!Number.isFinite(ratio)||ratio<4.5||sample.offsetHeight!==30||sample.offsetWidth!==30)issues.push([mode,colors,ratio]);
             }
           }finally{
             sample.remove();
             for(const [k,v] of before)if(v===null)html.removeAttribute(k);else html.setAttribute(k,v);
           }
           return {issues,samples};
         }).catch(error=>({issues:[error.message]}));
         console.log('PORTRAIT CHECK '+JSON.stringify({key,w,...audit}));
         if(audit.issues.length)structuralGeometry.failures.push({route:name,width:w,...audit});
       }
     }catch(e){headerComponents.push({route:name,width:w,status:'NOT_COMPARABLE',error:e.message});}
   }
 }
 // Independent same-data component comparison. It is additional evidence,
 // never a replacement for the real, unmodified full-page comparisons above.
 const componentResults=[...dialogComponents,...headerComponents];
 // Independent reports component comparison: actual filter fields and footer
 // positions, and the session / participant summaries, not merely the tabs.
 for(const [w,h] of [[1920,1080],[390,844]])for(const route of ['reports','reports/sessions','reports/participants','reports/person/p1','reports/session/6']){
   const title='report-component-'+w+'-'+route.replaceAll('/','-');
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#'+route);await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     await actual.goto(base+'?page='+pairs[route]);
     const detail=route.includes('/person/')||route.includes('/session/');
     const original=ref.locator(detail?'.r60-info':'#r60-filters').first(),production=actual.locator(detail?'.report-detail-info':'.report-filter').first();
     await Promise.all([original.waitFor(),production.waitFor()]);
     const measure=async(root)=>root.evaluate(n=>{
       const base=n.getBoundingClientRect(),rect=e=>{const b=e.getBoundingClientRect(),s=getComputedStyle(e);return {x:b.x-base.x,y:b.y-base.y,w:b.width,h:b.height,font:s.fontSize,radius:s.borderRadius,borderWidth:s.borderTopWidth,padding:s.padding,color:s.color,background:s.backgroundColor,overflow:e.scrollWidth>e.clientWidth+3};};
       // The reference uses separate label/control siblings; production wraps
       // each control in its label. Measure the six actual visible controls in
       // both DOMs, including the reference text/date wrapper.
       const boxes=[...n.querySelectorAll('input:not([type=hidden]),select')].filter(e=>e.getClientRects().length&&getComputedStyle(e).visibility!=='hidden'&&e.getBoundingClientRect().width>=30&&e.getBoundingClientRect().height>=20).map(e=>{
         const l=e.labels?.[0]||e.closest('label')||e.parentElement?.querySelector('label')||e.parentElement?.parentElement?.querySelector('label');
         const labelNode=l&&[...l.childNodes].find(node=>node.nodeType===Node.TEXT_NODE&&node.textContent.trim().length);
         let caption=null;
         if(labelNode){const range=document.createRange();range.selectNodeContents(labelNode);const b=range.getBoundingClientRect(),s=getComputedStyle(l);caption={x:b.x-base.x,y:b.y-base.y,w:b.width,h:b.height,font:s.fontSize,weight:s.fontWeight,lineHeight:s.lineHeight,color:s.color};}
         const outer=e.closest('.r52-date-control')||e;
         return {label:labelNode?.textContent?.trim()||e.getAttribute('aria-label')||e.name||'',...rect(outer),caption};
       });
       const actions=[...n.querySelectorAll('button,a.button')].filter(e=>e.getClientRects().length&&['Filtern','Zurücksetzen'].includes(e.textContent.trim())).map(e=>({label:e.textContent.trim(),...rect(e)}));
       const metrics=[...n.children].filter(e=>e.querySelector('small')&&e.querySelector('strong,.badge,.status-badge')).map(e=>({label:e.querySelector('small').textContent.trim(),value:e.querySelector('strong,.badge,.status-badge').textContent.trim(),...rect(e)}));
       return {root:rect(n),boxes,actions,metrics};
     });
     const source=await measure(original),target=await measure(production),issues=[];
     if(!detail){
       if(target.boxes.length!==6||target.actions.length!==2)issues.push({reason:'Report filter controls missing',target});
       if(source.boxes.length===6&&target.boxes.length===6){
         for(let i=0;i<source.boxes.length;i++){
           const a=source.boxes[i],b=target.boxes[i];
           if(a.label!==b.label||['x','y','w','h'].some(key=>Math.abs(a[key]-b[key])>1)||a.caption?.font!==b.caption?.font||a.caption?.weight!==b.caption?.weight||a.caption?.color!==b.caption?.color)issues.push({reason:'Shared report field positions or label typography',source:a,target:b});
           if(['Von','Bis'].includes(a.label)&&['radius','borderWidth','padding','background','font','color'].some(key=>a[key]!==b[key]))issues.push({reason:'Shared report date control style',source:a,target:b});
         }
       }else if(source.boxes.length!==6)issues.push({reason:'Original report filter fields not measured',source});

       if([...target.boxes,...target.actions].some(e=>e.x<0||e.x+e.w>target.root.w+1||e.w<50||e.h<32))issues.push({reason:'Report filter bounds',target});
       // R08.61 centers the 42px primary and 36px secondary action on mobile.
       // Validate both original boxes in full, allowing only subpixel float noise.
       if(source.actions.length!==2||target.actions.length!==2){
         issues.push({reason:'Report filter actions missing',source:source.actions,target:target.actions});
       }else{
         const center=e=>e.y+e.h/2;
         if(Math.abs(center(target.actions[0])-center(target.actions[1]))>0.001)issues.push({reason:'Report filter footer actions not centered',target});
         for(const [i,e] of target.actions.entries()){
           const ref=source.actions[i];
           if(['x','y','w','h'].some(k=>!Number.isFinite(e[k])||!Number.isFinite(ref[k])||Math.abs(e[k]-ref[k])>0.001)||
              ['label','radius','borderWidth','padding','font','color','background'].some(k=>e[k]!==ref[k])||e.overflow){
             issues.push({reason:'Report filter action metrics',source:ref,target:e});
           }
         }
       }

     }else{
       if(route.includes('/session/')){
         const status=actual.locator('.panel-header .report-session-status');
         await status.waitFor({state:'visible'});
         const geometry=await status.evaluate(n=>{
           const header=n.closest('.panel-header').getBoundingClientRect(),r=n.getBoundingClientRect();
           const link=n.nextElementSibling.getBoundingClientRect();
           return {label:n.querySelector('small').innerText,value:n.querySelector('strong').innerText,
             inside:r.left>=header.left&&r.right<=header.right&&r.top>=header.top&&r.bottom<=header.bottom&&n.scrollWidth<=n.clientWidth+1,
             separate:r.right<=link.left||link.right<=r.left||r.bottom<=link.top||link.bottom<=r.top};
         });
         if(geometry.label!=='Terminstatus'||geometry.value!=='Abgelaufen'||!geometry.inside||!geometry.separate)issues.push({reason:'Invalid session status in header',geometry});
         if(target.metrics.length!==5||Math.abs(source.root.h-target.root.h)>1)issues.push({reason:'Unexpected session summary row',source,target});
       }
       const labels=route.includes('/session/')?['Beratungsthema','Berater / Gastgeber','Landingpage','Teilnehmer','Berichtsstatus']:['Teilnahmen im gewählten Zeitraum','Gesamtanwesenheit'];
       if(labels.some(k=>!target.metrics.some(e=>e.label===k&&e.value.trim()!=='')))issues.push({reason:'Report detail fields missing',target});
       if(target.metrics.some(e=>e.x<0||e.x+e.w>target.root.w+1||e.overflow))issues.push({reason:'Report detail metric clipped',target});
       if(source.metrics.some((a,i)=>{const b=target.metrics[i];return !b||a.label!==b.label||['x','y','w','h'].some(k=>Math.abs(a[k]-b[k])>1.5)}))issues.push({reason:'Report summary shared reference columns',source:source.metrics,target:target.metrics});
       if(route.includes('/person/')){
         if(!target.metrics.some(e=>e.label==='Gesamtanwesenheit'&&e.value.endsWith(' Min.')))issues.push({reason:'Duration unit missing',target});
         const dates=async p=>p.locator('.panel').filter({has:p.getByRole('heading',{name:'Besuchte Sprechstunden',exact:true})}).locator('tbody td:first-child').allTextContents();
         const sourceDates=await dates(ref),targetDates=await dates(actual);
         if(sourceDates.length!==4||JSON.stringify(sourceDates)!==JSON.stringify(targetDates))issues.push({reason:'Participant history chronological order differs from identical historical fixture',sourceDates,targetDates});
       }
       if(route.includes('/session/')){
         const status=target.metrics.find(e=>e.label==='Berichtsstatus'),page=target.metrics.find(e=>e.label==='Landingpage');
         if(status?.value!=='Importiert'||!page||/^Landingpage #/.test(page.value))issues.push({reason:'Imported fixture report must resolve its landingpage and report status',target});
         if(!/\d{2}:\d{2} – \d{2}:\d{2} Uhr/.test(await actual.locator('.page-heading').innerText()))issues.push({reason:'Local appointment time missing in report heading'});
       }
     }
     if(issues.length)structuralGeometry.failures.push({route:title,width:w,issues});
     structuralGeometry.cases.push({route:title,width:w,source,target});
     const pixels=pixelDifference(await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'}));
     componentResults.push({route:title,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target});
     console.log('REPORT COMPONENT GEOMETRY '+JSON.stringify({route:title,width:w,pixels,source,target}));
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }

 // Independent stress check after the original page captures. Force wrapping
 // on a real creation link and restore its CSS before leaving this page.
 await actual.setViewportSize({width:390,height:844});
 await actual.goto(base+'?page=topics');
 const scroller=await actual.locator('main table tbody td').first().evaluateHandle(cell=>{
   for(let el=cell.parentElement;el;el=el.parentElement){
     if(['auto','scroll'].includes(getComputedStyle(el).overflowX)&&el.scrollWidth>el.clientWidth+1)return el;
   }
   return null;
 });
 const region=scroller.asElement();
 assert.ok(region,'Topic table has a reachable scroll area at 390px');
 await region.focus();
 assert.ok(await region.evaluate(el=>el.tabIndex===0&&document.activeElement===el&&(el.hasAttribute('aria-label')||el.hasAttribute('aria-labelledby'))),'Scrollable table is named and keyboard accessible');
 await actual.keyboard.press('ArrowRight');
 await actual.waitForFunction(el=>el.scrollLeft>0,region,{timeout:3000});
 await region.evaluate(el=>{el.scrollLeft=0;});
 const focusEdges=await region.evaluate(el=>{
   const actions=[...el.querySelectorAll('tbody tr:first-child td :is(a[href],button:enabled)')].filter(e=>e.getClientRects().length);
   const first=el.querySelector('thead button:enabled,thead a[href]');
   const pageX=window.scrollX,pageY=window.scrollY;
   return [actions.at(-1),first].map(target=>{
     if(!target)return null;
     target.focus({preventScroll:true});
     const box=target.getBoundingClientRect(),left=el.getBoundingClientRect().left+el.clientLeft;
     return {focused:document.activeElement===target,inside:box.left>=left-1&&box.right<=left+el.clientWidth+1,offset:el.scrollLeft,stable:window.scrollX===pageX&&window.scrollY===pageY};
   });
 });
 console.log('TABLE KEYBOARD EDGES '+JSON.stringify(focusEdges));
 assert(focusEdges.every(x=>x?.focused&&x.inside&&x.stable)&&focusEdges[0].offset>focusEdges[1].offset,'Keyboard focus must reveal both table edges without moving the page');
 // A focused row action stays focused through rotation. Do not generate
 // another focus event after narrowing the viewport.
 await actual.setViewportSize({width:1920,height:1080});
 await actual.waitForFunction(el=>el.scrollWidth<=el.clientWidth+1,region,{timeout:3000});
 const pinned=await region.evaluateHandle(el=>{
   const actions=[...el.querySelectorAll('tbody tr:first-child td :is(a[href],button:enabled)')].filter(e=>e.getClientRects().length);
   const last=actions.at(-1);
   last.focus({preventScroll:true});
   return last;
 });
 assert(await pinned.evaluate(e=>e.matches(':focus-visible')));
 for(const width of [480,320,390]){
   await actual.setViewportSize({width,height:844});
   await actual.waitForFunction(({el,action})=>{
     const left=el.getBoundingClientRect().left+el.clientLeft,box=action.getBoundingClientRect();
     return el.tabIndex===0&&el.scrollLeft>0&&document.activeElement===action&&
       box.left>=left-1&&box.right<=left+el.clientWidth+1&&window.scrollX===0;
   },{el:region,action:pinned},{timeout:3000});
 }
 await pinned.dispose();
 console.log('TABLE FOCUS AFTER RESIZE PASS');
 await region.focus();
 await region.evaluate(el=>{el.scrollLeft=0;el.blur();});
 await scroller.dispose();
 const plusProbe=await actual.locator('.page-heading-actions a.dn-plus-fallback').first().evaluate(async link=>{
   await document.fonts.ready;
   const before=link.style.cssText, measurements=[];
   for(const width of [118,310]){
     for(const prop of ['width','min-width','max-width'])link.style.setProperty(prop,width+'px','important');
     link.style.setProperty('white-space','normal','important');
     link.style.setProperty('overflow-wrap','anywhere','important');
     await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
     const range=document.createRange();
     range.selectNodeContents(link.firstChild);
     const lines=range.getClientRects().length;
     range.setEnd(link.firstChild,1);
     const glyph=range.getBoundingClientRect(),box=link.getBoundingClientRect(),mark=getComputedStyle(link,'::after');
     const x=box.left+link.clientLeft+parseFloat(mark.left),y=box.top+link.clientTop+parseFloat(mark.top);
     measurements.push({width,lines,dx:Math.abs(x-glyph.left),dy:Math.abs(y-glyph.top-glyph.height/2)});
   }
   link.style.cssText=before;return measurements;
 });
 console.log('CREATE GLYPH REFLOW '+JSON.stringify(plusProbe));
 assert.ok(plusProbe[0].lines>1&&plusProbe[1].lines===1&&plusProbe.every(x=>x.dx<1&&x.dy<1),'Creation symbol follows first line after reflow');
 const fixtures=JSON.parse(await fs.readFile('/tmp/sm-r0874-table-components.json','utf8'));
 // Separate, nonempty PHP render cases, independent of the mutable browser database.
 const temporalHtml=await fs.readFile('/tmp/sm-temporal-cells.html','utf8');
 await actual.goto(base+'?page=topics');
 await actual.locator('.workspace .panel').first().evaluate((node,html)=>{node.outerHTML=html;},temporalHtml);
 for(const width of [320,390,768]){
   await actual.setViewportSize({width,height:844});
   const result=await actual.locator('.workspace .temporal-fixture').evaluate(el=>{
     const items=[...el.querySelectorAll('td.dn-date-only,td .dn-time-token')];
     return items.map(node=>{
       const range=document.createRange();range.selectNodeContents(node);
       const rects=Array.from(range.getClientRects()).filter(r=>r.width>0);
       const cell=node.closest('td').getBoundingClientRect();
       return {text:node.textContent,ok:rects.length===1&&rects[0].left>=cell.left-1&&rects[0].right<=cell.right+1};
     });
   });
   console.log('TEMPORAL ENDPOINTS '+JSON.stringify({width,result}));
   assert.deepEqual(result.map(r=>r.text),['25.01.2027','29.01.2027','25.01.2027, 11:00']);
   assert(result.every(r=>r.ok),'Missing, wrapped or clipped absence or cancelled question date');
 }

 for(const [w,h] of [[1920,1080],[390,844]]){
   await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
   for(const [key,fixture] of Object.entries(fixtures)){
     try{
       await actual.goto(base+'?page=topics');
       await actual.locator('.workspace .panel').first().evaluate((el,html)=>{el.outerHTML=html;},fixture.html);
       await ref.goto('file://'+file+'#topics');
       // Hash navigation alone preserves the previously opened planning dialog.
       // Reload the exact original HTML before each independent component fixture.
       await ref.reload();
       assert.equal(await ref.locator('dialog[open]').count(),0,'reference fixture must not be obscured by a prior dialog');
       await ref.evaluate(fixture=>{
         readRoute();pages.topics=()=>head('Beratungsthemen','Identischer Komponenten-Testdatensatz')+panel('Beratungsthemen',table(fixture.headers,fixture.data.map((r,i)=>[...r.map((v,j)=>fixture.headers[j]==='Status'?badge(v):e(v)),actions(...fixture.actions.map(label=>label==='Löschen'?danger(label,'delete-topic',i+1):label==='Deaktivieren'?button(label,'toggle-topic',i+1):button(label,'topic',i+1)))]),{id:'identical-table-component-fixture'}));render();
       },fixture);
       const original=ref.locator('.dn-data-table').first(),production=actual.locator('.dn-data-table').first();
       await Promise.all([original.waitFor(),production.waitFor()]);
       assert.equal(await ref.locator('dialog[open]').count(),0,'reference screenshot must not contain a dialog overlay');
       assert.equal(await actual.locator('dialog[open]').count(),0,'production screenshot must not contain a dialog overlay');
       const read=e=>[...e.querySelectorAll('tbody tr')].map(tr=>[...tr.cells].map(td=>td.textContent.replace(/\s+/g,' ').trim()));
       const sourceData=await original.evaluate(read),targetData=await production.evaluate(read);
       assert.deepEqual(sourceData,targetData,'identical visible component data (including empty-state/action text)');
       const title='same-data-table-'+w+'-'+key;
       // A prior interaction can leave the cursor on just one of the filters.
       // Compare default and hover separately on the same visible fixture.
       const clearPointer=async()=>{await Promise.all([ref.mouse.move(1,1),actual.mouse.move(1,1)]);};
       await clearPointer();
       if(key==='records'){
         const sampleFilter=async root=>{
           const button=root.locator('.enterprise-filter-button').first();
           const sample=()=>button.evaluate(el=>{
             const s=getComputedStyle(el),b=el.getBoundingClientRect();
             return {hover:el.matches(':hover'),width:b.width,height:b.height,bg:s.backgroundColor,fg:s.color,filter:s.filter,configured:s.getPropertyValue('--tp-button-primary-hover').trim()};
           });
           const idle=await sample();
           await button.hover({timeout:5000});
           await button.evaluate(el=>Promise.all(el.getAnimations().filter(a=>a.effect?.getTiming().iterations===1).map(a=>a.finished.catch(()=>{}))));
           const hover=await sample();
           return {idle,hover};
         };
         const source=await sampleFilter(original),target=await sampleFilter(production);
         console.log('TABLE FILTER STATES '+JSON.stringify({w,source,target}));
         for(const state of ['idle','hover']){
           const differences=['width','height','bg','fg','filter'].filter(k=>source[state][k]!==target[state][k]);
           if(differences.length)structuralGeometry.failures.push({route:title,component:'filter-'+state,differences,source,target});
         }
         if([source,target].some(({idle,hover})=>idle.hover||!hover.hover||idle.width!==hover.width||idle.height!==hover.height||idle.bg===hover.bg&&idle.filter===hover.filter))
           structuralGeometry.failures.push({route:title,component:'filter-hover',source,target});
         await clearPointer();
         await Promise.all([original,production].map(root=>root.locator('.enterprise-filter-button').first().evaluate(el=>Promise.all(el.getAnimations().filter(a=>a.effect?.getTiming().iterations===1).map(a=>a.finished.catch(()=>{}))))));
       }
       const contrastResults=await production.evaluate(root=>{
         const ratio=el=>{
           let bg=el;
           while(bg&&getComputedStyle(bg).backgroundColor==='rgba(0, 0, 0, 0)')bg=bg.parentElement;
           const lum=value=>value.match(/[\d.]+/g).slice(0,3).map(x=>Number(x)/255).map(x=>x<=.04045?x/12.92:((x+.055)/1.055)**2.4).reduce((sum,x,i)=>sum+x*[.2126,.7152,.0722][i],0);
           const a=lum(getComputedStyle(el).color),b=lum(bg?getComputedStyle(bg).backgroundColor:'rgb(255,255,255)');
           return (Math.max(a,b)+.05)/(Math.min(a,b)+.05);
         };
         return {count:ratio(root.querySelector('.dn-table-count')),sort:[...root.querySelectorAll('.workorder-table .table-sort span')].filter(el=>el.getClientRects().length).map(ratio)};
       });
       console.log('TABLE CONTRAST '+JSON.stringify({title,...contrastResults}));
       if(!(contrastResults.count>=4.5&&contrastResults.sort.every(value=>value>=3)))structuralGeometry.failures.push({route:title,component:'table-contrast',contrastResults});
       const refShot=await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'});
       const actualShot=await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'});
       const pix=pixelDifference(refShot,actualShot);
       // Also align the component's fractional screen origin to a whole
       // CSS pixel. The original, unaligned images are retained. The isolated
       // measurement identifies rasterization differences from page placement
       // without changing dimensions, contents, styles or the release gate.
       const normalizedCapture=async(locator,name)=>{
         await locator.scrollIntoViewIfNeeded();
         const previous=await locator.evaluate(e=>{const r=e.getBoundingClientRect(),old=e.style.translate;e.style.translate=(Math.round(r.x)-r.x)+'px '+(Math.round(r.y)-r.y)+'px';return old;});
         try{return await locator.screenshot({path:out+'/'+title+'-integer-origin-'+name+'.png',animations:'disabled'});}
         finally{await locator.evaluate((e,previous)=>{e.style.translate=previous;},previous);}
       };
       const normalizedPixels=pixelDifference(await normalizedCapture(original,'reference'),await normalizedCapture(production,'actual'));
       // Capture matched elements relative to the table component, not the
       // unrelated position of the surrounding page. Preserve pixel proof.
       const inspect=el=>{
         const root=el.getBoundingClientRect(),out={};
         const selectors={root:':scope',toolbar:'.dn-data-toolbar',filterRow:'.dn-aligned-toolbar',fields:'.dn-toolbar-fields',search:'.enterprise-list-search .portal-input',quick:'.dn-toolbar-fields select',filterButton:'.enterprise-filter-button',resetButton:'.enterprise-reset-button',advanced:'.dn-advanced-toolbar',advancedSelect:'.dn-advanced-toolbar .dn-toolbar-fields>select',advancedValue:'.dn-advanced-toolbar .dn-toolbar-fields>input[type=search]',applyButton:'.dn-advanced-toolbar>button',dateFrom:'.dn-advanced-toolbar .dn-date-filter:nth-of-type(1)',dateTo:'.dn-advanced-toolbar .dn-date-filter:nth-of-type(2)',count:'.dn-table-count',table:'.workorder-table',th:'.workorder-table th',td:'.workorder-table td',status:'.workorder-table .dn-status-col span',actions:'.dn-row-action-wrap',edit:'.dn-row-action-wrap :is(button,a)',delete:'.dn-row-action-wrap :is(button,a):last-child'};
         for(const [key,selector] of Object.entries(selectors)){
           const node=key==='root'?el:key==='delete'?[...el.querySelectorAll('.dn-row-action-wrap :is(button,a)')].find(n=>n.textContent.trim()==='Löschen'):key==='status'?el.querySelector('tbody td.dn-status-col span'):el.querySelector(selector);if(!node)continue;
           const r=node.getBoundingClientRect(),css=getComputedStyle(node),style={x:Math.round((r.left-root.left)*100)/100,y:Math.round((r.top-root.top)*100)/100,w:Math.round(r.width*100)/100,h:Math.round(r.height*100)/100};
           for(const prop of ['display','fontSize','fontWeight','fontFamily','lineHeight','padding','margin','border','borderRadius','gap','gridTemplateColumns','backgroundColor','color','boxSizing','alignItems','justifyContent','whiteSpace','textAlign','tableLayout','minWidth','maxWidth'])style[prop]=css[prop];
           out[key]=style;
         }return out;
       };
       const sourceStyles=await original.evaluate(inspect),targetStyles=await production.evaluate(inspect),differences=[];
       const filterIssues=[];
       for(const component of ['advancedSelect','advancedValue','applyButton',...(key==='dated'?['dateFrom','dateTo']:[])]){
         const a=sourceStyles[component],b=targetStyles[component];
         if(!a||!b||(component==='applyButton'&&Math.abs(a.y-b.y)>.05)||(component==='advancedValue'&&['gap','display','alignItems'].some(k=>a[k]!==b[k]))||['x','y','w','h'].some(k=>Math.abs(a[k]-b[k])>1.25)||['fontSize','fontWeight','borderRadius'].some(k=>a[k]!==b[k]))filterIssues.push({component,reference:a??null,actual:b??null});
       }
       structuralGeometry.cases.push({route:title,width:w,component:'advanced-filter-fields',filterIssues});
       if(filterIssues.length)structuralGeometry.failures.push({route:title,width:w,component:'advanced-filter-fields',filterIssues});
       console.log('ADVANCED TABLE FILTERS '+JSON.stringify({route:title,width:w,source:Object.fromEntries(['advancedSelect','advancedValue','applyButton','dateFrom','dateTo'].map(k=>[k,sourceStyles[k]])),target:Object.fromEntries(['advancedSelect','advancedValue','applyButton','dateFrom','dateTo'].map(k=>[k,targetStyles[k]])),issues:filterIssues}));
       if(key==='wide'){
         const actions=el=>[...el.querySelectorAll('tbody tr:first-child .dn-row-action-wrap :is(button,a)')].map(n=>{const r=n.getBoundingClientRect(),root=el.getBoundingClientRect();return {label:n.textContent.trim(),x:r.x-root.x,w:r.width,h:r.height};});
         const [referenceActions,actualActions]=await Promise.all([original.evaluate(actions),production.evaluate(actions)]);
         const issues=[];
         const toggle=referenceActions.find(a=>a.label==='Deaktivieren'),actualToggle=actualActions.find(a=>a.label==='Deaktivieren');
         if(!toggle||!actualToggle||Math.abs(toggle.w-actualToggle.w)>1)issues.push({reason:'Original status-toggle width',reference:toggle,actual:actualToggle});
         if(w===1920){
           for(const a of referenceActions){const b=actualActions.find(x=>x.label===a.label);if(!b||Math.abs(a.x-b.x)>1||Math.abs(a.w-b.w)>1||Math.abs(a.h-b.h)>1)issues.push({reason:'Original wide-table action rail position/size',reference:a,actual:b});}
         }
         structuralGeometry.cases.push({route:title+'-wide-action-rail',width:w,referenceActions,actualActions,issues});
         if(issues.length)structuralGeometry.failures.push({route:title+'-wide-action-rail',width:w,issues});
       }
       if(key==='dated'&&sourceStyles.status?.backgroundColor!==targetStyles.status?.backgroundColor)
         structuralGeometry.failures.push({route:title,width:w,component:'corporate-progress-badge-surface',expected:sourceStyles.status?.backgroundColor,actual:targetStyles.status?.backgroundColor});
       for(const [component,style] of Object.entries(sourceStyles))for(const [attribute,value] of Object.entries(style)){const other=targetStyles[component]?.[attribute];if(typeof value==='number'?typeof other!=='number'||Math.abs(value-other)>.5:value!==other)differences.push({component,attribute,reference:value,actual:other??null});}
       if(w===390&&key!=='empty'){
         const mobile=await production.evaluate(el=>{
           const wrap=el.querySelector('.table-wrapper'),table=el.querySelector('table'),actions=[...el.querySelectorAll('tbody .dn-row-action-wrap :is(a,button)')];
           wrap.scrollLeft=wrap.scrollWidth;
           const scrolled=wrap.scrollLeft,edge=wrap.getBoundingClientRect().right,last=actions.at(-1)?.getBoundingClientRect();
           wrap.scrollLeft=0;
           return {tableWidth:table.getBoundingClientRect().width,wrapperWidth:wrap.clientWidth,scrollWidth:wrap.scrollWidth,scrolled,lastActionReachable:!last||last.right<=edge+2,buttonHeights:actions.map(a=>a.getBoundingClientRect().height)};
         });
         const referenceWidth=sourceStyles.table.w;
         // Intact dates need narrower insets on mobile. Check the full rendered
         // column geometry so the action buttons cannot drift to the right.
         if(key==='dated'){
           const drift=differences.filter(d=>['table','th','td','status','actions','edit','delete'].includes(d.component)&&['x','w'].includes(d.attribute));
           if(drift.length)structuralGeometry.failures.push({route:title,width:w,component:'dated-table-columns',drift});
         }
         structuralGeometry.cases.push({route:title,width:w,referenceWidth,production:mobile});
         if(mobile.tableWidth>referenceWidth+75||!mobile.lastActionReachable||mobile.buttonHeights.some(h=>h<31))structuralGeometry.failures.push({route:title,width:w,referenceWidth,production:mobile});
         console.log('NARROW TABLE '+JSON.stringify({route:title,referenceWidth,production:mobile}));
       }
       componentResults.push({route:title,width:w,status:pix.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:pix,normalizedPixels,data:fixture.data,differences,sourceStyles,targetStyles});
     }catch(e){componentResults.push({route:'same-data-table-'+w+'-'+key,width:w,status:'NOT_COMPARABLE',error:e.message});}
   }
 }
 // The original section stack uses 16px between groups, not the
 // outer form's 12px gap. Verify the headings' actual computed color
 // and spacing against the unchanged R08.61 HTML in both viewports.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='designer-element-sections-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#theme-designer/offer/1');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     await actual.goto(base+'?page=theme&theme_type='+f.published);
     const original=ref.locator('.dn-element-list').first(),production=actual.locator('#theme-editor .dn-element-list');
     await Promise.all([original.waitFor(),production.waitFor()]);
     const geometry=e=>{
       const groups=[...e.querySelectorAll(':scope > .dn-element-section')];
       return {gap:getComputedStyle(e).rowGap,groups:groups.map((g,i)=>{
         const r=g.getBoundingClientRect(),h=g.querySelector('h3'),s=getComputedStyle(h);
         return {label:h.textContent.trim(),color:s.color,font:s.fontSize,weight:s.fontWeight,after:i? r.top-groups[i-1].getBoundingClientRect().bottom:null};
       })};
     };
     const [source,target]=await Promise.all([original.evaluate(geometry),production.evaluate(geometry)]);
     const raw=pixelDifference(await original.locator('.dn-element-section').nth(1).screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),await production.locator('.dn-element-section').nth(1).screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'}));
     const issues=[];
     if(source.gap!==target.gap)issues.push({attribute:'section-grid-gap',reference:source.gap,actual:target.gap});
     if(source.groups.length!==target.groups.length)issues.push({attribute:'group-count',reference:source.groups.length,actual:target.groups.length});
     for(let i=0;i<Math.min(source.groups.length,target.groups.length);i++){
       const a=source.groups[i],b=target.groups[i];
       for(const k of ['label','color','font','weight'])if(a[k]!==b[k])issues.push({group:i,attribute:k,reference:a[k],actual:b[k]});
       if(i&&Math.abs(a.after-b.after)>1)issues.push({group:i,attribute:'gap',reference:a.after,actual:b.after});
     }
     // Compare buttons relative to their own toolbar, with no
     // raw screenshot masking or change to the full page comparisons.
     const barRef=ref.locator('.r59-designer-bar').first(),barActual=actual.locator('.theme-designer-bar');
     const buttonMetrics=e=>{const r=e.getBoundingClientRect();return [...e.querySelectorAll('button')].map(b=>{const q=b.getBoundingClientRect(),s=getComputedStyle(b);return {label:b.textContent.trim(),right:r.right-q.right,y:q.y-r.y,w:q.width,h:q.height,font:s.fontSize,weight:s.fontWeight,radius:s.borderTopLeftRadius};});};
     const [referenceButtons,actualButtons]=await Promise.all([barRef.evaluate(buttonMetrics),barActual.evaluate(buttonMetrics)]);
     if(referenceButtons.length!==actualButtons.length)issues.push({attribute:'toolbar-action-count',reference:referenceButtons.length,actual:actualButtons.length});
     for(let i=0;i<Math.min(referenceButtons.length,actualButtons.length);i++){
       const a=referenceButtons[i],b=actualButtons[i];
       for(const k of ['label','font','weight','radius'])if(a[k]!==b[k])issues.push({action:i,attribute:k,reference:a[k],actual:b[k]});
       for(const k of ['w','h','right','y'])if(Math.abs(a[k]-b[k])>1.5)issues.push({action:i,attribute:k,reference:a[k],actual:b[k]});
       if(Math.abs((a.y-referenceButtons[0].y)-(b.y-actualButtons[0].y))>1.5)issues.push({action:i,attribute:'row-offset',reference:a.y-referenceButtons[0].y,actual:b.y-actualButtons[0].y});
     }
     console.log('DESIGNER TOOLBAR BUTTONS '+JSON.stringify({width:w,referenceButtons,actualButtons,issues}));
     componentResults.push({route:title,width:w,status:raw.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:raw,source,target});
     structuralGeometry.cases.push({route:title,width:w,source,target,issues});
     if(issues.length)structuralGeometry.failures.push({route:title,width:w,issues});
     console.log('DESIGNER ELEMENT SECTIONS '+JSON.stringify({width:w,raw,source,target,issues}));
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }
 // The work-profile link card is shared by the independent account profile
 // and the original settings screen. Compare its original unmasked geometry.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='personal-work-profile-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#settings');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     await actual.goto(base+'?page=account&section=profile');
     const accountOrder=await actual.locator('main').evaluate(root=>{
       const parts=['.master-profile-grid','input[name=action][value=password]','.dn-profile-work','.personal-settings-card'];
       const nodes=parts.map(sel=>root.querySelector(sel)?.closest('.panel'));
       return nodes.every((node,i)=>node&&node.getClientRects().length&&(!i||nodes[i-1].getBoundingClientRect().bottom<=node.getBoundingClientRect().top)) &&
         root.querySelectorAll('.personal-settings-form input[name=action][value=personal_preferences]').length===1;
     });
     assert(accountOrder,'profile, password, work and appearance available together in reference order');
     const original=ref.locator('.dn-profile-work'),production=actual.locator('.dn-profile-work');
     await Promise.all([original.waitFor(),production.waitFor()]);
     for(const el of [original,production])await el.evaluate(e=>e.scrollIntoView({block:'center',behavior:'instant'}));
     const geometry=e=>{const root=e.getBoundingClientRect();return [e,...e.querySelectorAll('h2,p,a')].map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {tag:n.tagName,text:n.textContent.trim().slice(0,65),x:r.x-root.x,y:r.y-root.y,w:r.width,h:r.height,font:s.fontSize,weight:s.fontWeight,padding:s.padding,margin:s.margin,color:s.color};});};
     const [source,target]=await Promise.all([original.evaluate(geometry),production.evaluate(geometry)]);
     const raw=pixelDifference(await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'}));
     componentResults.push({route:title,width:w,status:raw.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:raw,source,target});
     const issues=[];
     if(source.length!==target.length)issues.push({missing:[source.length,target.length]});
     for(let i=0;i<Math.min(source.length,target.length);i++){
       const a=source[i],b=target[i];for(const k of ['x','y','w','h'])if(Math.abs(a[k]-b[k])>1.5)issues.push({tag:a.tag,attribute:k,reference:a[k],actual:b[k]});
       if(i&&a.font!==b.font)issues.push({tag:a.tag,attribute:'font',reference:a.font,actual:b.font});
     }
     structuralGeometry.cases.push({route:title,width:w,source,target,issues});
     if(issues.length)structuralGeometry.failures.push({route:title,width:w,issues});
     console.log('PERSONAL WORK PROFILE '+JSON.stringify({width:w,raw,source,target,issues}));
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }
 // Reference settings combines profile and appearance; the production UI intentionally
 // exposes them as two independent pages, as requested in the NewsRadar screenshot.
 // Compare the actual appearance component independently; do not hide discrepancies.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='personal-appearance-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#settings');await ref.reload();
     await ref.evaluate(()=>{readRoute();render();});
     await actual.goto(base+'?page=account');
     const original=ref.locator('.personal-settings-panel').filter({visible:true}).first(),production=actual.locator('.personal-settings-card');
     await Promise.all([original.waitFor(),production.waitFor()]);
     const refShot=await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),actualShot=await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'});
     const pix=pixelDifference(refShot,actualShot);
     const geometry=e=>{const root=e.getBoundingClientRect();return [e,...e.querySelectorAll('fieldset,legend,h2,h3,button,input[type=radio],input[type=checkbox],.personal-choice-grid,.personal-choice,.personal-save')].filter(n=>n.getClientRects().length).map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {tag:n.tagName,cls:n.className,text:(n.innerText||n.name||'').trim().slice(0,65),x:Math.round(r.x-root.x),y:Math.round(r.y-root.y),w:Math.round(r.width),h:Math.round(r.height),padding:s.padding,margin:s.margin,gap:s.gap,font:s.fontSize,bg:s.backgroundColor,color:s.color};});};
     const source=await original.evaluate(geometry),target=await production.evaluate(geometry);
     const groups=async(root,selector)=>root.evaluate((e,selector)=>[...e.querySelectorAll(selector)].map(g=>{
       const outer=g.getBoundingClientRect(),cards=[...g.querySelectorAll('label:has(input[type=radio])')].map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {x:r.x-outer.x,y:r.y-outer.y,w:r.width,h:r.height,margin:s.margin,gap:s.gap};});
       return {cards,stride:cards.length>1?cards[1].y-cards[0].y:0};
     }),selector);
     const sourceGroups=await groups(original,'.settings-choice-grid'),targetGroups=await groups(production,'.personal-choice-grid');
     console.log('PERSONAL CHOICE GROUPS '+JSON.stringify({width:w,source:sourceGroups,target:targetGroups}));
     if(w===390){
       const problems=sourceGroups.flatMap((g,i)=>Math.abs(g.stride-targetGroups[i]?.stride)>1.5?[{group:i,source:g.stride,target:targetGroups[i]?.stride}]:[]);
       structuralGeometry.cases.push({route:title+'-choice-stride',width:w,source:sourceGroups,target:targetGroups});
       if(problems.length)structuralGeometry.failures.push({route:title+'-choice-stride',width:w,problems});
     }
     componentResults.push({route:title,width:w,status:pix.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:pix,source,target});
     const sourceSave=source.find(x=>x.tag==='BUTTON'),targetSave=target.find(x=>x.tag==='BUTTON'),sourceGroup=source.find(x=>x.tag==='FIELDSET'),targetGroup=target.find(x=>x.tag==='FIELDSET');
     const buttonFrame={source:sourceSave,target:targetSave,sourceGroup,targetGroup};
     const sourceInputs=source.filter(x=>x.tag==='INPUT'),targetInputs=target.filter(x=>x.tag==='INPUT');
     const sharedControls=[...sourceInputs.map((a,i)=>[a,targetInputs[i]]),[sourceSave,targetSave],[sourceGroup,targetGroup]];
     const positionDifferences=sharedControls.flatMap(([a,b],i)=>!a||!b?[{control:i,missing:true}]:['x','y','w','h'].filter(k=>Math.abs(a[k]-b[k])>1).map(k=>({control:i,attribute:k,reference:a[k],actual:b[k]})));
     if(sourceInputs.length!==targetInputs.length)positionDifferences.push({inputCount:[sourceInputs.length,targetInputs.length]});
     structuralGeometry.cases.push({route:title+'-shared-control-positions',width:w,sourceInputs,targetInputs,buttonFrame});
     if(positionDifferences.length)structuralGeometry.failures.push({route:title+'-shared-control-positions',width:w,positionDifferences});

     structuralGeometry.cases.push({route:title+'-save-action',width:w,...buttonFrame});
     if(!sourceSave||!targetSave||!targetGroup||Math.abs(sourceSave.h-targetSave.h)>1||Math.abs(targetSave.x+targetSave.w-(targetGroup.x+targetGroup.w))>1||(w<=650&&(Math.abs(targetSave.x-targetGroup.x)>1||Math.abs(targetSave.w-targetGroup.w)>1)))structuralGeometry.failures.push({route:title+'-save-action',width:w,...buttonFrame});
     console.log('PERSONAL SAVE BUTTON '+JSON.stringify({route:title,width:w,...buttonFrame}));
     // Sticky headers can cover a locator screenshot when the browser scrolls
     // it just to the viewport edge. Center the real card before taking a crop;
     // check hit-testing, without masking or altering the reference DOM/CSS.
     const centeredCardShot=async(locator,path)=>{
       await locator.evaluate(e=>e.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
       const coverage=await locator.evaluate(e=>{
         const r=e.getBoundingClientRect();
         const points=[[r.left+r.width/2,r.top+3],[r.left+r.width/2,r.top+r.height/2],[r.left+r.width/2,r.bottom-3]];
         return points.map(([x,y])=>e.contains(document.elementFromPoint(x,y)));
       });
       assert(coverage.every(Boolean),'card crop covered by another surface: '+path+' '+coverage.join(','));
       return locator.screenshot({path,animations:'disabled'});
     };
     // The approved master includes choice-specific visual previews. Compare
     // the real radio cards independently of the additional help text and
     // separate user-profile route. Preserve exact raw screenshots above.
     for(const [masterName,actualName,values] of [['modus','mode',[['hell','light'],['dunkel','dark'],['system','system']]],['farbdarstellung','colors',[['unternehmen','organization'],['monochrom','monochrome'],['kontrast','contrast']]],['dichte','density',[['standard','comfortable'],['kompakt','compact']]]]){
       for(const [m,a] of values){
         const rc=original.locator('label:has(input[name='+masterName+'][value='+m+'])'),ac=production.locator('label:has(input[name='+actualName+'][value='+a+'])');
         const card=e=>{const root=e.getBoundingClientRect(),measure=n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {x:r.x-root.x,y:r.y-root.y,w:r.width,h:r.height,radius:s.borderRadius,font:s.fontSize};};return {card:measure(e),radio:measure(e.querySelector('input[type=radio]')),preview:measure(e.querySelector('.dn-theme-mini,.dn-option-symbol')),label:measure(e.querySelector('span:last-child'))};};
         const [referenceLayout,actualLayout]=await Promise.all([rc.evaluate(card),ac.evaluate(card)]);
         const key=title+'-'+a;
         const pixels=pixelDifference(await centeredCardShot(rc,out+'/'+key+'-reference.png'),await centeredCardShot(ac,out+'/'+key+'-actual.png'));
         const problems=[];
         const label=await rc.locator('strong').innerText(),liveLabel=await ac.locator('strong').innerText();
         if(label!==liveLabel)problems.push({part:'visible choice label',reference:label,actual:liveLabel});
         for(const n of ['radio','preview','label'])for(const k of ['x','y','h'])if(Math.abs(referenceLayout[n][k]-actualLayout[n][k])>1)problems.push({part:n,attribute:k,ref:referenceLayout[n][k],actual:actualLayout[n][k]});
         if(Math.abs(referenceLayout.card.w-actualLayout.card.w)>2||Math.abs(referenceLayout.card.h-actualLayout.card.h)>2)problems.push({part:'card',reference:referenceLayout.card,actual:actualLayout.card});
         if(problems.length)structuralGeometry.failures.push({route:key,width:w,problems});
         componentResults.push({route:key,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,referenceLayout,actualLayout});
       }
     }
     // The initial state is not necessarily the same in the independently
     // seeded fixtures. Also exercise matched, unsaved appearance selections
     // via their real radio controls, retaining the unaltered raw comparison.
     const stateNames=[['modus','mode'],['farbdarstellung','colors'],['dichte','density']];
     const sv=await Promise.all(stateNames.map(([a])=>original.locator('input[name='+a+']:checked').getAttribute('value')));
     const av=await Promise.all(stateNames.map(([,b])=>production.locator('input[name='+b+']:checked').getAttribute('value')));
     const choose=async(root,index,values)=>{for(const [i,n] of stateNames.entries())await root.locator('input[name='+n[index]+'][value='+values[i]+']').check();await root.locator('h2').click();};
     for(const state of [
       ['light-company-standard',['hell','unternehmen','standard'],['light','organization','comfortable']],
       ['dark-monochrome-compact',['dunkel','monochrom','kompakt'],['dark','monochrome','compact']],
       ['system-contrast-standard',['system','kontrast','standard'],['system','contrast','comfortable']]]){
       await choose(original,0,state[1]);await choose(production,1,state[2]);
       await Promise.all([ref.mouse.move(0,0),actual.mouse.move(0,0)]);
       const name='same-state-'+title+'-'+state[0];
       const pixels=pixelDifference(await original.screenshot({path:out+'/'+name+'-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+name+'-actual.png',animations:'disabled'}));
       const selected=async(root,index)=>Promise.all(stateNames.map(n=>root.locator('input[name='+n[index]+']:checked').getAttribute('value')));
       assert.deepEqual(await selected(original,0),state[1]);assert.deepEqual(await selected(production,1),state[2]);
       componentResults.push({route:name,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,referenceState:state[1],actualState:state[2]});
       if(state[0]==='light-company-standard'){
         for(const [g,choices] of [[0,[['hell','light'],['dunkel','dark'],['system','system']]],[1,[['unternehmen','organization'],['monochrom','monochrome'],['kontrast','contrast']]],[2,[['standard','comfortable'],['kompakt','compact']]]]){
           for(const [m,a] of choices){
             const rc=original.locator('label:has(input[name='+stateNames[g][0]+'][value='+m+'])'),ac=production.locator('label:has(input[name='+stateNames[g][1]+'][value='+a+'])');
             const key='same-state-card-'+title+'-'+a;
             const [referenceChecked,actualChecked]=await Promise.all([rc.locator('input').isChecked(),ac.locator('input').isChecked()]);
             assert.equal(referenceChecked,actualChecked,'same-state card selection '+key);
             const exact=pixelDifference(await centeredCardShot(rc,out+'/'+key+'-reference.png'),await centeredCardShot(ac,out+'/'+key+'-actual.png'));
             componentResults.push({route:key,width:w,status:exact.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:exact,referenceChecked,actualChecked});
           }
         }
       }
       // Record effective theme and selection geometry/styles independently;
       // a checked radio alone does not prove that the chosen theme was applied.
       const appearanceDetails=(e,reference)=>{
         const html=document.documentElement,outer=e.getBoundingClientRect(),measure=n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {x:r.x-outer.x,y:r.y-outer.y,w:r.width,h:r.height,padding:s.padding,margin:s.margin,background:s.backgroundColor,color:s.color,border:s.border,shadow:s.boxShadow,font:s.fontSize,weight:s.fontWeight,line:s.lineHeight,gap:s.gap};};
         return {theme:html.dataset[reference?'themeMode':'theme'],palette:html.dataset[reference?'colorMode':'personalColors'],density:html.dataset.density,documentY:outer.y+scrollY,legends:[...e.querySelectorAll(reference?'fieldset>legend,.form-field>label':'fieldset>legend')].map(measure),panel:measure(e),groups:[...e.querySelectorAll(reference?'.settings-choice-grid':'.personal-choice-grid')].map(g=>({frame:measure(g),cards:[...g.querySelectorAll('label:has(input[type=radio])')].map(n=>({selected:n.querySelector('input').checked,frame:measure(n),label:measure(n.querySelector('span:last-child')),radio:measure(n.querySelector('input')),preview:measure(n.querySelector('.dn-theme-mini,.dn-option-symbol'))}))})),save:measure(e.querySelector('button[type=submit],button.btn-primary,.personal-save button')||e.querySelector('button'))};
       };
       const sourceDetail=await original.evaluate(appearanceDetails,true),targetDetail=await production.evaluate(appearanceDetails,false);
       const weightProblems=[];
       for(let g=0;g<sourceDetail.groups.length;g++)for(let c=0;c<sourceDetail.groups[g].cards.length;c++){
         const a=sourceDetail.groups[g].cards[c],b=targetDetail.groups[g]?.cards[c];
         for(const part of ['frame','label','preview'])if(!b||a[part].weight!==b[part].weight)weightProblems.push({group:g,card:c,part,reference:a[part].weight,actual:b?.[part]?.weight});
       }
       structuralGeometry.cases.push({route:name+'-choice-weight',width:w,weightProblems});
       if(weightProblems.length)structuralGeometry.failures.push({route:name+'-choice-weight',width:w,weightProblems});
       if(state[0]==='dark-monochrome-compact'){
         const problems=[];
         for(const key of ['background','color','border'])if(sourceDetail.panel[key]!==targetDetail.panel[key])problems.push({part:'panel',key,source:sourceDetail.panel[key],target:targetDetail.panel[key]});
         for(let g=0;g<sourceDetail.groups.length;g++){
           const a=sourceDetail.groups[g],b=targetDetail.groups[g];
           for(let c=0;c<a.cards.length;c++){
             for(const key of ['background','color','border','shadow'])if(a.cards[c].frame[key]!==b.cards[c].frame[key])problems.push({part:'card',g,c,key,source:a.cards[c].frame[key],target:b.cards[c].frame[key]});
             for(const key of ['x','y','w','h'])if(Math.abs(a.cards[c].frame[key]-b.cards[c].frame[key])>1)problems.push({part:'card',g,c,key,source:a.cards[c].frame[key],target:b.cards[c].frame[key]});
           }
         }
         if(sourceDetail.save.color!==targetDetail.save.color)problems.push({part:'save-ink',source:sourceDetail.save.color,target:targetDetail.save.color});
         if(Math.abs(sourceDetail.panel.h-targetDetail.panel.h)>1||Math.abs(sourceDetail.save.h-targetDetail.save.h)>1)problems.push({part:'frame',source:sourceDetail.panel.h,target:targetDetail.panel.h,sourceSave:sourceDetail.save.h,targetSave:targetDetail.save.h});
         structuralGeometry.cases.push({route:name+'-monochrome-contract',width:w,problems});
         if(problems.length)structuralGeometry.failures.push({route:name+'-monochrome-contract',width:w,problems});
       }
       {
         const problems=[];
         for(const i of [1,2,3]){
           for(const key of ['font','weight','color','line']){
             const source=sourceDetail.legends[i][key],target=targetDetail.legends[i]?.[key];
             if(source!==target)problems.push({part:'legend-'+i,key,source,target});
           }
         }
         if(sourceDetail.save.line!==targetDetail.save.line)problems.push({part:'save-line',source:sourceDetail.save.line,target:targetDetail.save.line});
         const check={route:name+'-typography',width:w,problems};
         structuralGeometry.cases.push(check);
         if(problems.length)structuralGeometry.failures.push(check);
       }
       console.log('PERSONAL STATE DETAILS '+JSON.stringify({route:name,source:sourceDetail,target:targetDetail}));
       // Preserve the full raw raster result: matching tokens or dimensions are
       // supporting evidence, not a visual acceptance substitute.
       componentResults[componentResults.length-1].sourceDetail=sourceDetail;
       componentResults[componentResults.length-1].targetDetail=targetDetail;
       console.log('SAME STATE PERSONAL '+JSON.stringify({route:name,pixels}));
       // When the mobile panel is taller than the viewport, a sticky chrome
       // overlap or a one-pixel raster origin shift can dominate the full
       // comparison. Retain its result above; inspect each actual subgroup
       // in its own viewport as additional evidence, never replacing it.
       if(w===390){
         const parts=[
           ['heading','.panel-header','.panel-header',0],
           ['mode','.settings-choice-grid','.personal-choice-grid',0],
           ['colors','.settings-choice-grid','.personal-choice-grid',1],
           ['density','.settings-choice-grid','.personal-choice-grid',2],
           ['motion','.calendar-toggle-card','.personal-motion',0],
           ['save','.form-actions','.personal-save',0]
         ];
         for(const [part,aSelector,bSelector,index] of parts){
           const a=original.locator(aSelector).nth(index),b=production.locator(bSelector).nth(index),route=name+'-'+part;
           await Promise.all([a.waitFor(),b.waitFor()]);
           for(const element of [a,b])await element.evaluate(n=>n.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
           const captureA=await a.screenshot({path:out+'/'+route+'-reference.png',animations:'disabled'}),captureB=await b.screenshot({path:out+'/'+route+'-actual.png',animations:'disabled'});
           const subPixels=pixelDifference(captureA,captureB);
           if(part==='motion'&&name.includes('dark-monochrome'))visualReview(route,captureA,captureB);
           const pa=PNG.sync.read(captureA),pb=PNG.sync.read(captureB),delta=new Map();
           for(let y=0;y<Math.min(pa.height,pb.height);y++)for(let x=0;x<Math.min(pa.width,pb.width);x++){
             const av=pa.data.readUInt32BE((y*pa.width+x)*4),bv=pb.data.readUInt32BE((y*pb.width+x)*4);
             if(av!==bv){const k=av.toString(16)+'→'+bv.toString(16);delta.set(k,(delta.get(k)||0)+1);}
           }
           const details=async(root)=>root.evaluate(n=>{const r=n.getBoundingClientRect();return [n,...n.querySelectorAll('h2,legend,strong,small,input,span,i,b')].filter(e=>e.getClientRects().length).map(e=>{const a=e.getBoundingClientRect(),s=getComputedStyle(e);return {tag:e.tagName,cls:e.className,text:(e.tagName==='STRONG'||e.tagName==='SMALL'||e.tagName==='H2')?e.textContent.trim():undefined,x:a.x-r.x,y:a.y-r.y,w:a.width,h:a.height,font:s.fontSize,weight:s.fontWeight,color:s.color,background:s.background,border:s.border,radius:s.borderRadius,padding:s.padding,shadow:s.boxShadow,filter:s.filter,accentColor:s.accentColor};});});
           const source=await details(a),target=await details(b),colors=[...delta].sort((a,b)=>b[1]-a[1]).slice(0,12);
           const problems=[];
           if(part==='motion'){
             const originalSmall=source.find(e=>e.tag==='SMALL'),actualSmall=target.find(e=>e.tag==='SMALL');
             if(!originalSmall||!actualSmall||originalSmall.font!==actualSmall.font||['x','y','w','h'].some(k=>Math.abs(originalSmall[k]-actualSmall[k])>0.5))problems.push({reason:'Motion caption geometry',originalSmall,actualSmall});
             if(name.includes('light-company')&&source[0].background!==target[0].background)problems.push({reason:'Motion surface',source:source[0].background,target:target[0].background});
             if(source[0].filter!==target[0].filter||source[0].weight!==target[0].weight)problems.push({reason:'Motion card typography or dark filter',source:source[0],target:target[0]});
             const origStrong=source.find(e=>e.tag==='STRONG'),actualStrong=target.find(e=>e.tag==='STRONG');
             if(origStrong?.weight!==actualStrong?.weight||originalSmall?.color!==actualSmall?.color)problems.push({reason:'Motion heading weight or caption color',origStrong,actualStrong,originalSmall,actualSmall});
           }
           if(['mode','colors','density'].includes(part)){
             const a=source.filter(e=>e.tag==='INPUT'),b=target.filter(e=>e.tag==='INPUT');
             const titles=source.filter(e=>e.tag==='STRONG'),liveTitles=target.filter(e=>e.tag==='STRONG');
             if(titles.length!==(part==='density'?2:3)||titles.length!==liveTitles.length||
                titles.some((e,i)=>e.text!==liveTitles[i].text||['x','y','w','h'].some(k=>Math.abs(e[k]-liveTitles[i][k])>0.5)))
               problems.push({reason:'Appearance choice title geometry',titles,liveTitles});
             if(part==='colors'&&name.includes('dark-monochrome')){
               const firstSample=source.find(e=>e.tag==='I'),actualSample=target.find(e=>e.tag==='I');
               if(!firstSample||firstSample.background!==actualSample?.background)problems.push({reason:'Monochrome company sample',firstSample,actualSample});
             }
             if(a.length!==b.length)problems.push({reason:'Appearance choice radio count',source:a.length,target:b.length});
             else for(let i=0;i<a.length;i++){
               if(['font','weight','background','color'].some(k=>a[i][k]!==b[i][k]))problems.push({reason:'Appearance radio typography or surface',source:a[i],target:b[i]});
             }
           }
           if(part==='density'){
             const sourceBars=source.filter(e=>e.tag==='I'),bars=target.filter(e=>e.tag==='I');
             if(sourceBars.length!==6||bars.length!==6||bars.some((e,i)=>e.background!==sourceBars[i].background))problems.push({reason:'Density decorative bars differ from the unchanged reference rendering',sourceBars,bars});
           }
           if((part==='save'||part==='heading')&&name.includes('light-company')){
             const side=part==='save'?'Top':'Bottom';
             const [sourceColor,targetColor]=await Promise.all([a.evaluate((n,k)=>getComputedStyle(n)['border'+k+'Color'],side),b.evaluate((n,k)=>getComputedStyle(n)['border'+k+'Color'],side)]);
             if(sourceColor!==targetColor)problems.push({reason:'Appearance separator color',sourceColor,targetColor});
           }
           if(part==='save'&&(source[0].h!==target[0].h||source[0].padding!==target[0].padding))problems.push({reason:'Save footer geometry',source:source[0],target:target[0]});
           if(part==='heading'){
             const a=source.find(e=>e.tag==='H2'),b=target.find(e=>e.tag==='H2');
             if(!a||!b||['x','y','w','h'].some(k=>Math.abs(a[k]-b[k])>0.5))problems.push({reason:'Heading geometry',a,b});
           }
           if(problems.length)structuralGeometry.failures.push({route,width:w,problems});
           componentResults.push({route,width:w,status:subPixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:subPixels,source,target,colors});
           console.log('PERSONAL MOBILE PART '+JSON.stringify({route,pixels:subPixels,colors,source,target}));
         }
       }

     }
     await choose(original,0,sv);await choose(production,1,av);
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }

 // Independently compare the original and actual account identity/upload component.
 // No production field or image is replaced; only the isolated demo values are aligned.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='account-identity-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await actual.goto(base+'?page=account&section=profile');
     await ref.goto('file://'+file+'#settings');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     const original=ref.locator('#profile-form .dn-profile-grid');
     const production=actual.locator('.master-profile-grid').filter({has:actual.locator('input[name=action][value=personal_name]')}).first();
     await Promise.all([original.waitFor(),production.waitFor()]);
     const values={name:await production.locator('input[name=name]').inputValue(),email:await production.locator('input[type=email]').inputValue()};
     await original.evaluate((e,v)=>{e.querySelector('[name=profileName]').value=v.name;e.querySelector('[name=profileEmail]').value=v.email;},values);
     const measure=async(e)=>e.evaluate(n=>{
       const r=n.getBoundingClientRect();const geometry=el=>{const b=el.getBoundingClientRect(),s=getComputedStyle(el);return {x:b.x-r.x,y:b.y-r.y,w:b.width,h:b.height,font:s.fontSize,radius:s.borderRadius,color:s.color,background:s.backgroundColor,overflow:el.scrollWidth>el.clientWidth+3};};
       return {width:r.width,height:r.height,columns:getComputedStyle(n).gridTemplateColumns,gap:getComputedStyle(n).gap,children:[...n.children].map(geometry),fields:[...n.querySelectorAll('input:not([type=hidden],[type=file])')].filter(el=>el.getClientRects().length).map(el=>({...geometry(el),type:el.type,label:el.labels?.[0]?.textContent.trim()||'',readOnly:el.readOnly}))};
     });
     const contactMetrics=el=>el.evaluate(n=>{
       const panel=n.closest('.panel'),rect=panel.getBoundingClientRect();
       const box=e=>{const b=e.getBoundingClientRect(),cs=getComputedStyle(e);return [e.name||e.tagName,Math.round(b.x-rect.x),Math.round(b.y-rect.y),b.width,b.height,cs.fontSize,cs.lineHeight,cs.padding,cs.gap]};
       return {top:rect.top+scrollY,height:rect.height,fields:[...panel.querySelectorAll('.structured-form-grid :is(input,textarea,select),.account-public-fields :is(input,textarea,select)')].filter(e=>e.type!=='hidden').map(box)};
     });
     const profilePanel=loc=>loc.evaluate(n=>{
       const style=getComputedStyle(n.closest('.panel'));
       return [style.paddingTop,style.paddingRight,style.paddingBottom,style.paddingLeft,style.lineHeight];
     });
     assert.deepEqual(await profilePanel(production),await profilePanel(original),'Account panel insets and line height '+w);
     const publication=actual.locator('#account-public-fields select[name="show_contact"]');
     await publication.waitFor();
     assert.equal(await publication.evaluate(el=>el.labels[0].firstChild.textContent.trim()),(await ref.locator('#profile-form label[for="profile-public"]').textContent()).trim(),'Public contact disclosure label '+w);
     const refContact=await contactMetrics(original),appContact=await contactMetrics(production);
     console.log('ACCOUNT CONTACT METRICS '+JSON.stringify({w,refContact,appContact}));
     for(const [name,refName] of [['phone','phone'],['email','publicEmail'],['website','website'],['function','jobTitle']]){
       const f=appContact.fields.find(a=>a[0]===name),r=refContact.fields.find(a=>a[0]===refName);
       assert.ok(f&&r&&[1,3,4].every(k=>Math.abs(f[k]-r[k])<1)&&f[5]===r[5]&&f[7]===r[7],'Account field geometry '+name+' '+JSON.stringify([f,r]));
     }
     if(w===1920){
       // Public identity and status share the reference visibility row.
       // Check each row's position within the entire panel, including the bio.
       for(const [i,field] of appContact.fields.entries()){
         const row=i<4?i:field[0]==='bio'?5:4;
         const expected=refContact.fields[row];
         assert.ok(Math.abs(field[2]-expected[2])<=1,'Desktop account row '+JSON.stringify({field,expected}));
       }
     }
     // Compare relative offsets independently of extra account controls above the grid.
     const relativeRows=fields=>fields.slice(0,4).map(field=>field[2]-fields[0][2]);
     const sourceRows=relativeRows(refContact.fields),targetRows=relativeRows(appContact.fields);
     assert.ok(sourceRows.every((v,i)=>Math.abs(v-targetRows[i])<=1),'Account contact spacing '+JSON.stringify({w,sourceRows,targetRows}));
     const selectPadding=refContact.fields.find(a=>a[0]==='publicContact')[7];
     for(const key of ['show_contact','published'])
       assert.equal(appContact.fields.find(a=>a[0]===key)[7],selectPadding,'Account dropdown arrow inset '+key);
     assert.equal(await actual.locator('.account-public-fields textarea[name=bio]').getAttribute('rows'),'3');
     assert.ok(appContact.fields.findIndex(f=>f[0]==='published')>=0 && appContact.fields.at(-1)[0]==='bio','profile status precedes full-width bio');
     const source=await measure(original),target=await measure(production);
     assert.equal(target.fields.length,2,'two visible account identity fields');
     assert.equal(target.fields[1].type,'email','account email field');
     assert.deepEqual(target.fields.map(a=>a.label),source.fields.map(a=>a.label),'Identity labels follow R08.61');
     assert.equal(target.children[1].font,source.children[1].font,'Identity column typography');
     const issues=[];
     // Position common identity fields relative to the identity column, not
     // the independently persisted image card whose visible actions differ.
     for(let i=0;i<source.fields.length;i++){
       const a=source.fields[i],b=target.fields[i];
       const shared={x:Math.abs((a.x-source.children[1].x)-(b.x-target.children[1].x)),y:Math.abs((a.y-source.children[1].y)-(b.y-target.children[1].y)),w:Math.abs(a.w-b.w),h:Math.abs(a.h-b.h)};
       if(Object.values(shared).some(n=>n>0.1))issues.push({field:i,shared});
     }
     const photo=production.locator('.account-profile-photo');
     assert(await photo.locator('button.save').isHidden(),'no empty image submission action');
     await photo.locator('input[type=file]').setInputFiles({name:'portrait.webp',mimeType:'image/webp',buffer:Buffer.from((await fs.readFile(path.join(__dirname,'reference_logo.webp.b64'),'utf8')).trim(),'base64')});
     await photo.locator('canvas.local-image-preview').waitFor({state:'visible',timeout:8000});
     assert(await photo.locator('button.save').isVisible(),'image save remains independently actionable after selection');
     await photo.locator('button.cancel').click();
     assert(await photo.locator('button.save').isHidden()&&await photo.locator('input[type=file]').evaluate(e=>!e.files.length),'reset restores initial photo view');
     const uploadGeometry=async(root,selector)=>root.locator(selector).evaluate(n=>{const r=n.getBoundingClientRect();return [...n.children,...n.querySelectorAll('.portal-dropzone,form>.actions,.dn-upload-pick,button')].filter(e=>e.getClientRects().length&&getComputedStyle(e).clipPath==='none').map(e=>{const b=e.getBoundingClientRect(),s=getComputedStyle(e);return {tag:e.tagName,cls:e.className,text:e.tagName==='BUTTON'?e.textContent.trim():undefined,x:b.x-r.x,y:b.y-r.y,w:b.width,h:b.height,margin:s.margin,padding:s.padding,gap:s.gap,display:s.display};});});
     const referenceUpload=await uploadGeometry(original,'.dn-upload-card'),actualUpload=await uploadGeometry(production,'.account-profile-photo');
     const sourceZone=referenceUpload.find(e=>e.cls.includes('dn-upload-zone')),targetZone=actualUpload.find(e=>e.cls.includes('dn-upload-zone'));
     const sourceBrowse=referenceUpload.find(e=>e.text==='Datei auswählen'),targetBrowse=actualUpload.find(e=>e.text==='Datei auswählen');
     for(const [label,a,b,keys] of [['photo dropzone',sourceZone,targetZone,['x','y','w','h']],['photo browse',sourceBrowse,targetBrowse,['y','w','h']]]){
       if(!a||!b||keys.some(k=>Math.abs(a[k]-b[k])>1)||a.padding!==b.padding||a.gap!==b.gap)issues.push({reason:'Shared '+label+' geometry',source:a,target:b});
     }
     const sourceRemove=referenceUpload.find(e=>e.text==='Entfernen'),targetRemove=actualUpload.find(e=>e.text==='Entfernen');
     if(targetRemove&&(!sourceRemove||['x','y','w','h'].some(k=>Math.abs(sourceRemove[k]-targetRemove[k])>1)||!await production.locator('.account-profile-photo button[value=image_remove]').getAttribute('data-confirm')))issues.push({reason:'Photo removal geometry or confirmation',sourceRemove,targetRemove});
     console.log('ACCOUNT UPLOAD GEOMETRY '+JSON.stringify({width:w,reference:referenceUpload,actual:actualUpload,issues}));
     if(target.fields.some(f=>f.x<0||f.x+f.w>target.width+1||f.w<100||f.h<32||!f.label))issues.push('account identity control outside its layout or without label');
     if(w===390&&target.children.length===2&&target.children[0].y+target.children[0].h>target.children[1].y+1)issues.push('account identity mobile upload and fields overlap');
     if(w===1920&&target.children.length===2&&target.children[0].x+target.children[0].w>target.children[1].x+1)issues.push('account identity desktop upload and fields overlap');
     if(issues.length)structuralGeometry.failures.push({route:title,width:w,issues,target});
     structuralGeometry.cases.push({route:title,width:w,source,target});
     const pixels=pixelDifference(await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'}));
     componentResults.push({route:title,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target,notes:'Separate internal identity, public profile and image persistence preserved; login email follows server authorization.'});
     console.log('ACCOUNT IDENTITY GEOMETRY '+JSON.stringify({width:w,pixels,source,target}));
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }

 // The reference Brand page combines logo upload and palette editing, whereas
 // the agreed production organization page owns the logos and the separate
 // palette page owns the CRUD list. Compare the actual equivalent logo cards
 // on their true production route without replacing that full-page evidence.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='organization-logos-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#branding');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     await actual.goto(base+'?page=organization');
     const sourceRoot=ref.locator('#logos-form'),targetRoot=actual.locator('#firm-logos');
     await Promise.all([sourceRoot.waitFor(),targetRoot.waitFor()]);
     const sourceCards=sourceRoot.locator('.logo-variant-card'),targetCards=targetRoot.locator('.dn-upload-card');
     assert.equal(await sourceCards.count(),2);assert.equal(await targetCards.count(),2);
     const measure=async(root)=>root.evaluate(n=>{
       const root=n.getBoundingClientRect();
       const rect=e=>{const b=e.getBoundingClientRect(),s=getComputedStyle(e);return {tag:e.tagName,cls:e.className,x:b.x-root.x,y:b.y-root.y,w:b.width,h:b.height,font:s.fontSize,weight:s.fontWeight,radius:s.borderRadius,background:s.backgroundColor,padding:s.padding,margin:s.margin,gap:s.gap,display:s.display,overflow:e.scrollWidth>e.clientWidth+3};};
       return {card:rect(n),parts:[...n.querySelectorAll('.logo-variant-head,h3,p.muted,.organisation-logo-preview,.logo-stage,.portal-dropzone,.portal-dropzone-title,.portal-dropzone>strong,.portal-dropzone small,.dn-upload-pick,.dn-actions,.image-upload-status,form>.actions,button')].filter(e=>e.getClientRects().length&&getComputedStyle(e).clipPath==='none').map(rect),images:[...n.querySelectorAll('.organisation-logo-preview img,.logo-stage img')].map(e=>({...rect(e),loaded:e.complete&&e.naturalWidth>0,naturalWidth:e.naturalWidth,naturalHeight:e.naturalHeight})),buttons:[...n.querySelectorAll('button')].filter(e=>e.getClientRects().length).map(e=>({...rect(e),label:e.textContent.trim()}))};
     });
     for(let i=0;i<2;i++){
       const original=sourceCards.nth(i),production=targetCards.nth(i),route=title+'-'+(i?'dark':'standard');
       await Promise.all([original.evaluate(e=>e.scrollIntoView({block:'center'})),production.evaluate(e=>e.scrollIntoView({block:'center'}))]);
       const source=await measure(original),target=await measure(production),issues=[];
       const expectedKind=i?'organization_logo_dark':'organization_logo';
       assert.equal(await production.getAttribute('data-image-kind'),expectedKind);
       if(target.card.overflow||target.buttons.some(e=>e.overflow||e.w<32||e.h<32||e.x<0||e.x+e.w>target.card.w+1))issues.push({reason:'Logo upload controls clipped',target});
       if(!target.buttons.some(e=>e.label==='Bild speichern')||!target.buttons.some(e=>e.label==='Datei auswählen'))issues.push({reason:'Logo upload actions missing',target});
       if(target.images.some(e=>!e.loaded))issues.push({reason:'Logo preview failed to load',target});
       const a=source.parts.find(e=>e.cls.includes('dn-logo-preview')),b=target.parts.find(e=>e.cls.includes('logo-stage'));
       if(Math.abs(source.card.w-target.card.w)>1||!a||!b||['x','w'].some(k=>Math.abs(a[k]-b[k])>1)||a.radius!==b.radius)issues.push({reason:'Logo card / preview shared geometry',source:source.card,target:target.card,a,b});
       if(a&&b&&source.images.length&&target.images.length&&source.images[0].naturalWidth===target.images[0].naturalWidth&&source.images[0].naturalHeight===target.images[0].naturalHeight&&Math.abs(a.h-b.h)>1)issues.push({reason:'Same logo preview height',a,b});
       const sourceHead=source.parts.find(e=>e.cls==='logo-variant-head'),targetHead=target.parts.find(e=>e.cls==='logo-variant-head');
       const sourceZone=source.parts.find(e=>e.cls.includes('dn-upload-zone')),targetZone=target.parts.find(e=>e.cls.includes('dn-upload-zone'));
       const sourceBrowse=source.buttons.find(e=>e.label==='Datei auswählen'),targetBrowse=target.buttons.find(e=>e.label==='Datei auswählen');
       for(const [label,l,r,keys] of [['logo header',sourceHead,targetHead,['x','y','w','h']],['logo preview',a,b,['x','y','w']],['logo dropzone',sourceZone,targetZone,['x','y','w','h']],['logo selector',sourceBrowse,targetBrowse,['y','w','h']]]){
         if(!l||!r||keys.some(k=>Math.abs(l[k]-r[k])>1)||l.radius!==r.radius)issues.push({reason:'Shared '+label+' geometry',source:l,target:r});
       }
       if(sourceZone?.background!==targetZone?.background)issues.push({reason:'Light company logo dropzone surface',source:sourceZone?.background,target:targetZone?.background});
       const remove=target.buttons.find(e=>e.label==='Entfernen'),sourceRemove=source.buttons.find(e=>e.label==='Entfernen');
       if(remove&&(!sourceRemove||remove.radius!==sourceRemove.radius||Math.abs(remove.w-sourceRemove.w)>1||Math.abs(remove.h-sourceRemove.h)>1||!await production.locator('button.logo-remove').getAttribute('data-confirm')))issues.push({reason:'Logo removal style or confirmation missing',remove,sourceRemove});
       if(w<=850&&targetBrowse&&Math.abs(targetBrowse.h-sourceBrowse.h)>1)issues.push({reason:'Mobile logo selector height differs from master',targetBrowse});

       if(issues.length)structuralGeometry.failures.push({route,width:w,issues});
       structuralGeometry.cases.push({route,width:w,source,target});
       const pixels=pixelDifference(await original.screenshot({path:out+'/'+route+'-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+route+'-actual.png',animations:'disabled'}));
       componentResults.push({route,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target,notes:'Actual upload limits, separate explicit save actions and dark fallback are retained.'});
       console.log('ORGANIZATION LOGO GEOMETRY '+JSON.stringify({route,width:w,pixels,source,target}));
     }
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }
 // These are inline sections, not modal dialogs. Capture both entire panels
 // before matching any sample data. Keep the system-view comparison below.
 const accountMapping=[];
 for(const [w,h] of [[1920,1080],[390,844]]){
   await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
   await actual.goto(base+'?page=account&section=profile');
   await ref.goto('file://'+file+'#settings');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
   for(const [key,selector,action,names] of [
     ['profile','#profile-form','personal_name',[['profileName','name'],['profileEmail','login_email']]],
     ['password','#own-password','password',[['currentPassword','old'],['newPassword','new'],['confirmPassword','confirm']]]
   ]){
     const route='settings-panel-'+key+'-'+w;
     try{
       const source=ref.locator('.panel').filter({has:ref.locator(selector)}).last();
       const target=actual.locator('.panel').filter({has:actual.locator('form>input[name=action][value='+action+']')}).last();
       // The offline demo hides #password-section when serverMode is false.
       // Expose only this existing section, never switch on API calls or change styles.
       if(key==='password')await ref.locator('#password-section').evaluate(el=>{el.hidden=false;});
       await Promise.all([source.waitFor(),target.waitFor()]);
       const inspect=(panel,fields)=>panel.evaluate((el,keys)=>{
         const rect=el.getBoundingClientRect();
         return {width:rect.width,height:rect.height,dialog:!!el.closest('dialog,[role=dialog]'),fields:keys.map(name=>{
           const input=el.querySelector('input[name="'+name+'"]');
           if(!input)throw Error('Missing '+name);
           const r=input.getBoundingClientRect();
           return {name,type:input.type,required:input.required,autocomplete:input.autocomplete,
             label:input.labels[0]?.textContent.trim(),x:r.x-rect.x,y:r.y-rect.y,w:r.width,h:r.height};
         })};
       },fields);
       const left=await inspect(source,names.map(n=>n[0])),right=await inspect(target,names.map(n=>n[1]));
       assert(!left.dialog&&!right.dialog);
       for(const [i,b] of right.fields.entries()){
         const a=left.fields[i];
         assert.equal(b.type,a.type);assert.equal(b.required,a.required);
         assert(b.label&&b.w>0&&b.h>0&&b.x>=0&&b.x+b.w<=right.width+1,b.name);
         if(key==='password')assert.equal(b.autocomplete,a.autocomplete);
       }
       const pixels=pixelDifference(await source.screenshot({path:out+'/'+route+'-reference.png',animations:'disabled'}),await target.screenshot({path:out+'/'+route+'-actual.png',animations:'disabled'}));
       const result={route,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,left,right,sourceState:key==='password'?'existing server-only panel revealed offline':'unchanged settings panel'};
       console.log('ACCOUNT PANEL',JSON.stringify(result));componentResults.push(result);accountMapping.push(route);
     }catch(e){
       componentResults.push({route,width:w,status:'NOT_COMPARABLE',error:e.message});
       structuralGeometry.failures.push({route,width:w,error:e.message});
     }
   }
 }
 // The old demo groups login, installation and security in one illustrative
 // system view. Real authenticated password management is a separate account
 // panel. Compare its real controls with those of the source, retaining both
 // screenshots; MFA-dependent additional controls are never fabricated.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='account-password-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await ref.goto('file://'+file+'#system-views');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     await actual.goto(base+'?page=account&section=profile');
     const original=ref.locator('.panel').filter({has:ref.locator('input[name="old_password"]')}).first();
     const production=actual.locator('.panel').filter({has:actual.locator('form>input[name=action][value=password]')}).first();
     await Promise.all([original.waitFor(),production.waitFor()]);
     const measure=e=>{const root=e.getBoundingClientRect();return [...e.querySelectorAll('input[type=password],button')].filter(n=>n.getClientRects().length).map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {name:n.name||n.textContent.trim(),height:r.height,width:r.width,x:r.x-root.x,y:r.y-root.y,fontSize:s.fontSize,radius:s.borderRadius,clipped:n.scrollWidth>n.clientWidth+3};});};
     const referenceLayout=await original.evaluate(measure),actualLayout=await production.evaluate(measure);
     // Snapshot the untouched MFA state before adapting the separate no-MFA example.
     const otp=await original.locator('input[name=otp]').evaluate(n=>{
       const r=n.getBoundingClientRect(),b=n.closest('.panel').getBoundingClientRect(),s=getComputedStyle(n);
       return {name:n.name,x:r.x-b.x,y:r.y-b.y,height:r.height,width:r.width,fontSize:s.fontSize,radius:s.borderRadius};
     });
     await fs.writeFile(out+'/mfa-source-'+w+'.json',JSON.stringify({sourceSHA256,controls:[...referenceLayout,otp],panel:await original.evaluate(e=>{
       const b=e.getBoundingClientRect();return {width:b.width,height:b.height,top:b.top+scrollY};
     })}));
     const panelGeometry=e=>{const root=e.getBoundingClientRect();return [...e.querySelectorAll('.panel-header,form,form>label,.form-field,form>.actions')].slice(0,12).map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {tag:n.tagName,cls:n.className,x:r.x-root.x,y:r.y-root.y,w:r.width,h:r.height,padding:s.padding,margin:s.margin,grid:s.gridTemplateColumns,gap:s.rowGap,display:s.display};});};
     console.log('ACCOUNT PASSWORD GEOMETRY',JSON.stringify({width:w,referenceLayout,actualLayout,referencePanel:await original.evaluate(panelGeometry),actualPanel:await production.evaluate(panelGeometry)}));
     assert.equal(actualLayout.filter(e=>['old','new','confirm'].includes(e.name)).length,3);
     assert(actualLayout.some(e=>e.name==='Passwort ändern'),'real password change action');
     assert(actualLayout.every(e=>!e.clipped),'account password controls not clipped');
     const actualFields=actualLayout.filter(e=>['old','new','confirm'].includes(e.name)),sourceFields=referenceLayout.filter(e=>['old_password','new_password','new_password_again'].includes(e.name));
     const problems=[];for(let i=0;i<actualFields.length;i++){const a=actualFields[i],r=sourceFields[i];if(Math.abs(a.height-r.height)>1||Math.abs(a.width-r.width)>2||Math.abs(a.x-r.x)>2||Math.abs(a.y-r.y)>1||a.radius!==r.radius)problems.push({field:a.name,reference:r,actual:a});}
     if(w<=650&&actualFields.some((a,i)=>i>0&&Math.abs(a.x-actualFields[0].x)>1))problems.push({mobile:'fields not stacked'});
     if(problems.length)structuralGeometry.failures.push({route:title,width:w,problems});
     const pixels=pixelDifference(await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'}));
     componentResults.push({route:title,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,referenceLayout,actualLayout,notes:'Source system view is demonstrative. Actual password policy and MFA-dependent fields remain enforced.'});
     // Additional same-content evidence: adapt only the demonstration data in
     // an independent runtime state; never alter the master HTML file or replace
     // the original screenshots above. In particular an unused MFA field must
     // not be manufactured in production just to match the illustration.
     const actualContent=await production.evaluate(e=>({title:e.querySelector('.panel-header h2,.panel-header h3,h2,h3')?.textContent?.trim(),labels:[...e.querySelectorAll('form>label')].map(l=>l.textContent.trim()),mfa:!!e.querySelector('input[name=second]')}));
     await original.evaluate((e,data)=>{
       const h=e.querySelector('.panel-header h2,.panel-header h3,h2,h3');if(h&&data.title)h.textContent=data.title;
       const otp=e.querySelector('input[name=otp]');if(otp&&!data.mfa)otp.closest('.form-field').remove();
       [...e.querySelectorAll('.form-field>label')].forEach((l,i)=>{if(data.labels[i])l.textContent=data.labels[i];});
     },actualContent);
     const comparableLayout=await original.evaluate(measure);const referenceButtons=comparableLayout.filter(e=>['Passwort ändern','Abbrechen'].includes(e.name)),actualButtons=actualLayout.filter(e=>['Passwort ändern','Abbrechen'].includes(e.name));
     const footerProblems=actualButtons.filter(a=>{const r=referenceButtons.find(n=>n.name===a.name);return !r||['height','width','x','y'].some(k=>Math.abs(a[k]-r[k])>1)||a.radius!==r.radius;});
     if(footerProblems.length)structuralGeometry.failures.push({route:'same-data-'+title,width:w,footerProblems,referenceButtons});
     const same=pixelDifference(await original.screenshot({path:out+'/'+title+'-same-content-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+title+'-same-content-actual.png',animations:'disabled'}));
     componentResults.push({route:'same-data-'+title,width:w,status:same.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels:same,referenceLayout:await original.evaluate(measure),actualLayout,notes:'Additional same-content account panel; raw comparison retained separately.'});

   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});}
 }
 // The mandated table-first portal design overview cannot be equated to
 // the old single-screen editor. Keep the full-page comparison, and compare
 // the original palette and worktime components on their real editor routes.
 for(const [w,h] of [[1920,1080],[390,844]]){
   await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
   for(const c of [
     {name:'portal-palette-preset',route:'branding',actual:'portal_design&edit=active',sourceSel:'.approval-preset[data-preset="netstyle"]',targetSel:'.branding-preset-card',label:/^netstyle blau$/i},
     {name:'worktime-active-row',route:'hours',actual:'hours',sourceSel:'.dn-worktime-table .worktime-row:not(.worktime-row--head)',targetSel:'.organization-hours-grid .organization-hours-row',label:/Montag/},
     {name:'worktime-inactive-row',route:'hours',actual:'hours',sourceSel:'.dn-worktime-table .worktime-row:not(.worktime-row--head)',targetSel:'.organization-hours-grid .organization-hours-row',label:/Samstag/}
   ]){
     const title=c.name+'-'+w;
     try{
       await ref.goto('file://'+file+'#'+c.route);await ref.reload();
       await ref.evaluate(()=>{readRoute();render();});
       await actual.goto(base+'?page='+c.actual);
       const original=ref.locator(c.sourceSel).filter({hasText:c.label}).first(),production=actual.locator(c.targetSel).filter({hasText:c.label}).first();
       await Promise.all([original.waitFor({timeout:5000}),production.waitFor({timeout:5000})]);
       const state=e=>{const origin=e.getBoundingClientRect();const style=n=>{const c=getComputedStyle(n),r=n.getBoundingClientRect();return {x:r.x-origin.x,y:r.y-origin.y,width:r.width,height:r.height,padding:c.padding,gap:c.gap,fontSize:c.fontSize,fontWeight:c.fontWeight,lineHeight:c.lineHeight,borderRadius:c.borderRadius,gridTemplateColumns:c.gridTemplateColumns,display:c.display,appearance:c.appearance,opacity:c.opacity,backgroundColor:c.backgroundColor,color:c.color,border:c.border,accentColor:c.accentColor};};return {text:e.innerText.replace(/\s+/g,' ').trim(),fields:[...e.querySelectorAll('input,select')].map(i=>({type:i.type,value:i.type==='checkbox'?(i.checked?'checked':'unchecked'):i.value,checked:i.checked,disabled:i.disabled})),width:e.getBoundingClientRect().width,height:e.getBoundingClientRect().height,style:style(e),controlGeometry:[...e.querySelectorAll('input,select,.dn-swatches,.branding-preset-swatches')].map(style)};};
       const source=await original.evaluate(state),target=await production.evaluate(state);
       if(c.name.startsWith('worktime-')){
         const problems=[];
         if(JSON.stringify(source.fields)!==JSON.stringify(target.fields))problems.push({fields:[source.fields,target.fields]});
         for(const key of ['width','height'])if(Math.abs(source[key]-target[key])>1)problems.push({key,reference:source[key],actual:target[key]});
         for(const key of ['backgroundColor','color','border','accentColor']){
           const reference=source.controlGeometry[0][key],actual=target.controlGeometry[0]?.[key];
           if(reference!==actual)problems.push({reason:'Workday checkbox paint',key,reference,actual});
         }
         if(source.style.fontSize!==target.style.fontSize)problems.push({reason:'Original worktime row typography',reference:source.style.fontSize,actual:target.style.fontSize});
         for(let i=0;i<source.controlGeometry.length;i++)for(const key of ['x','y','width','height','fontSize','borderRadius','opacity']){const a=source.controlGeometry[i][key],b=target.controlGeometry[i]?.[key];if(typeof a==='number'?Math.abs(a-b)>1:a!==b)problems.push({control:i,key,reference:a,actual:b});}
         if(problems.length)structuralGeometry.failures.push({route:title,width:w,problems});
       }
       const refShot=await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),actualShot=await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'});
       const pix=pixelDifference(refShot,actualShot);
       if(w===390&&c.name==='worktime-active-row')visualReview(title,refShot,actualShot);
       componentResults.push({route:title,width:w,status:pix.status==='IDENTICAL'&&JSON.stringify(source.fields)===JSON.stringify(target.fields)?'COMPONENT_MATCH':'DIFFERENT',pixels:pix,source,target});
       if(c.route==='branding')await actual.screenshot({path:out+'/portal-design-editor-'+w+'-actual.png',animations:'disabled',fullPage:true});
       if(c.name==='worktime-active-row'){
         // Independently apply matching display states to these actual and
         // reference pages. Existing preference tests exercise real form saving;
         // this matrix isolates presentation without changing saved preferences.
         const prior=await Promise.all([ref,actual].map(p=>p.evaluate(()=>Object.fromEntries(['data-theme-mode','data-color-mode','data-theme','data-personal-colors'].map(k=>[k,document.documentElement.getAttribute(k)])))));
         try{
           for(const system of ['light','dark']){
             await Promise.all([ref,actual].map(p=>p.emulateMedia({colorScheme:system})));
             for(const mode of system==='light'?['light','dark','system']:['system']){
               for(const [sourceColor,targetColor] of [['unternehmen','organization'],['monochrom','monochrome'],['kontrast','contrast']]){
                 await ref.evaluate(([mode,sourceColor])=>{document.documentElement.dataset.themeMode=mode;document.documentElement.dataset.colorMode=sourceColor;},[mode,sourceColor]);
                 await actual.evaluate(([mode,targetColor])=>{document.documentElement.dataset.theme=mode;document.documentElement.dataset.personalColors=targetColor;},[mode,targetColor]);
                 const rgba=e=>{const s=getComputedStyle(e),canvas=document.createElement('canvas');canvas.width=canvas.height=1;const ctx=canvas.getContext('2d');ctx.fillStyle=s.backgroundColor;ctx.fillRect(0,0,1,1);return {color:s.backgroundColor,rgba:[...ctx.getImageData(0,0,1,1).data]};};
                 const [a,b]=await Promise.all([original.evaluate(rgba),production.evaluate(rgba)]);
                 const [fieldA,fieldB]=await Promise.all([original.locator('input[type=time]').first().evaluate(rgba),production.locator('input[type=time]').first().evaluate(rgba)]);
                 const route='worktime-surface-'+w+'-'+mode+'-'+targetColor+'-'+system;
                 const result={route,width:w,reference:a,actual:b,referenceField:fieldA,actualField:fieldB};
                 if(mode==='system'&&system==='dark'){
                   result.actualTheme=await production.locator('input[type=time]').first().evaluate(e=>{const h=document.documentElement,s=getComputedStyle(e);return {theme:h.dataset.theme,colors:h.dataset.personalColors,systemDark:matchMedia('(prefers-color-scheme: dark)').matches,worktimeSurface:s.getPropertyValue('--ref-worktime-surface').trim(),matchedSystemRule:e.matches('html[data-portal-palette][data-theme=system]:is([data-personal-colors=monochrome],[data-personal-colors=organization]) .app-shell .workspace .organization-hours-table .organization-hours-row input:not([type=checkbox])')};});
                 }
                 if(targetColor==='organization'&&mode==='dark'){
                   // The production control animates border-color over 150ms. Wait for
                   // its real CSS transition to finish rather than measuring
                   // an interpolated in-flight color after a theme switch.
                   const settle=async e=>{const elements=[e,...e.querySelectorAll('input')];for(const n of elements)void getComputedStyle(n).borderTopColor;const animations=elements.flatMap(n=>n.getAnimations()).filter(a=>a.playState!=='finished'&&a.playState!=='idle');if(animations.length)await Promise.race([Promise.all(animations.map(a=>a.finished)),new Promise((_,reject)=>setTimeout(()=>reject(new Error('Worktime border transition did not settle')),2000))]);};
                   await Promise.all([original.evaluate(settle),production.evaluate(settle)]);
                   const outline=e=>{const s=getComputedStyle(e),canvas=document.createElement('canvas');canvas.width=canvas.height=1;const ctx=canvas.getContext('2d');ctx.fillStyle=s.backgroundColor;ctx.fillRect(0,0,1,1);ctx.fillStyle=s.borderTopColor;ctx.fillRect(0,0,1,1);return {border:s.borderTopColor,rgba:[...ctx.getImageData(0,0,1,1).data]};};
                   const [referenceRowBorder,actualRowBorder,referenceInputBorder,actualInputBorder]=await Promise.all([original.evaluate(outline),production.evaluate(outline),original.locator('input[type=time]').first().evaluate(outline),production.locator('input[type=time]').first().evaluate(outline)]);
                   result.referenceRowBorder=referenceRowBorder;result.actualRowBorder=actualRowBorder;result.referenceInputBorder=referenceInputBorder;result.actualInputBorder=actualInputBorder;
                   if(JSON.stringify(referenceRowBorder.rgba)!==JSON.stringify(actualRowBorder.rgba)||JSON.stringify(referenceInputBorder.rgba)!==JSON.stringify(actualInputBorder.rgba))structuralGeometry.failures.push({route,width:w,component:'worktime-night-borders',referenceRowBorder,actualRowBorder,referenceInputBorder,actualInputBorder});
                 }
                 if(targetColor==='contrast'&&(mode==='dark'||(mode==='system'&&system==='dark'))){
                   const checkboxAccent=e=>getComputedStyle(e).accentColor;
                   const [referenceAccent,actualAccent]=await Promise.all([original.locator('input[type=checkbox]').first().evaluate(checkboxAccent),production.locator('input[type=checkbox]').first().evaluate(checkboxAccent)]);
                   result.referenceAccent=referenceAccent;result.actualAccent=actualAccent;
                   if(referenceAccent!==actualAccent)structuralGeometry.failures.push({route,width:w,component:'worktime-checkbox-accent',referenceAccent,actualAccent});
                 }
                 structuralGeometry.cases.push(result);
                 if(JSON.stringify(a.rgba)!==JSON.stringify(b.rgba)||JSON.stringify(fieldA.rgba)!==JSON.stringify(fieldB.rgba))structuralGeometry.failures.push(result);
                 console.log('WORKTIME PALETTE '+JSON.stringify(result));
                 if(w===1920&&mode!=='system'){
                   const pixels=pixelDifference(await original.screenshot({path:out+'/'+route+'-reference.png',animations:'disabled'}),await production.screenshot({path:out+'/'+route+'-actual.png',animations:'disabled'}));
                   componentResults.push({route,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,reference:a,actual:b});
                 }
               }
             }
           }
         }finally{
           for(const [i,p] of [ref,actual].entries()){
             await p.emulateMedia({colorScheme:null});
             await p.evaluate(attrs=>{for(const [k,v] of Object.entries(attrs)){if(v===null)document.documentElement.removeAttribute(k);else document.documentElement.setAttribute(k,v);}},prior[i]);
           }
         }
       }
     }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});}
   }
 }
 // Same-data confirmation and palette: independently execute the exact
 // master renderer on values read from the unmodified production component.
 // Do not change source styles or suppress the source's remaining differences.
 const compareComponent=async(title,w,original,production)=>{
   const inspect=e=>{const root=e.getBoundingClientRect();return [...[e],...e.querySelectorAll('h2,p,button,strong,.dn-swatches,i,header,footer,.panel-header,.structured-form-grid,.record-confirm-body,.form-actions')].map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return{tag:n.tagName,text:n.textContent.replace(/\s+/g,' ').trim().slice(0,200),x:r.x-root.x,y:r.y-root.y,width:r.width,height:r.height,fontSize:s.fontSize,fontWeight:s.fontWeight,lineHeight:s.lineHeight,padding:s.padding,margin:s.margin,gap:s.gap,border:s.border,borderRadius:s.borderRadius,color:s.color,background:s.backgroundColor};});};
   const source=await original.evaluate(inspect),target=await production.evaluate(inspect);
   const refShot=await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),actualShot=await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'});
   const pixels=pixelDifference(refShot,actualShot);
   componentResults.push({route:title,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target});
 };
 // The shipping mail workspace is table-first. Retain the raw mail route
 // result and compare the actual reminder editors separately with R08.61.
 for(const [w,h] of [[1920,1080],[390,844]]){
   for(const [key,selector,query] of [['announcement','#mail-form','announcement='+f.type],['reminder','#booking-mail-form','edit=reminder']]){
     const title='mail-editor-'+key+'-'+w;
     try{
       await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
       await ref.goto('file://'+file+'#mail');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
       await actual.goto(base+'?page=mail&'+query);
       const original=ref.locator(selector+' .structured-form-grid');
       const production=actual.locator('form.mail-template-editor .mail-editor-grid');
       await Promise.all([original.waitFor(),production.waitFor()]);
       const fields=root=>root.evaluate(grid=>{
         const rect=grid.getBoundingClientRect();
         return [...grid.querySelectorAll('input:not([type=hidden]),select,textarea')].map(n=>{
           const b=n.getBoundingClientRect(),css=getComputedStyle(n);
           return {name:n.name,type:n.type,x:b.x-rect.x,y:b.y-rect.y,w:b.width,h:b.height,font:css.fontSize,padding:css.padding,radius:css.borderRadius};
         });
       });
       const left=await fields(original),right=await fields(production);
       console.log('MAIL EDITOR FIELDS '+JSON.stringify({title,left,right}));
       assert.equal(left.length,key==='announcement'?4:2);
       assert.equal(left.length,right.length);
       assert.deepEqual(right.map(n=>n.name),key==='announcement'?['','subject','send_at','body']:['subject','body']);
       for(const action of ['HTML-Vorschau','Testversand simulieren']){
         assert(await actual.locator('form.mail-template-editor').getByRole('link',{name:action,exact:true}).isVisible());
       }
       await compareComponent(title,w,original,production);
       Object.assign(componentResults.at(-1),{left,right});
       for(let j=0;j<left.length;j++){
         const deviations=['x','y','w','h'].filter(prop=>Math.abs(left[j][prop]-right[j][prop])>1);
         if(deviations.length)structuralGeometry.failures.push({route:title,width:w,field:right[j].name,deviations,source:left[j],target:right[j]});
       }
     }catch(e){
       componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});
       structuralGeometry.failures.push({route:title,width:w,error:e.message});
     }
   }
 }
 // The four dashboard metrics have the same renderer structure in R08.61.
 // Compare actual fixture text in that unchanged component, rather than
 // treating differing sample counts/dates as styling defects.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='same-data-dashboard-kpis-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await actual.goto(base+'?page=dashboard');
     const production=actual.locator('.kpi-grid').first();await production.waitFor();
     const data=await production.evaluate(e=>[...e.querySelectorAll('.kpi-card')].map(c=>({icon:c.querySelector('.kpi-icon').textContent,label:c.querySelector('.kpi-label').textContent,value:c.querySelector('strong').textContent,sub:c.querySelector('small').textContent,available:!c.classList.contains('metric-unavailable'),href:c.getAttribute('href')})));
     assert.equal(data.length,4,'All four actual metrics are rendered');
     assert(data.every(c=>c.available),'Fixture dashboard must enable all four metrics for an equivalent comparison');
     await ref.goto('file://'+file+'#dashboard');await ref.reload();await ref.evaluate(()=>{readRoute();render();});
     const original=ref.locator('.kpi-grid').first();await original.waitFor();
     const originalLabels=await original.locator('.kpi-label').allTextContents();
     assert.deepEqual(originalLabels,data.map(c=>c.label),'Shared KPI order and labels');
     await original.evaluate((e,data)=>[...e.querySelectorAll('.kpi-card')].forEach((c,i)=>{for(const [selector,key] of [['.kpi-icon','icon'],['.kpi-label','label'],['strong','value'],['small','sub']])c.querySelector(selector).textContent=data[i][key];}),data);
     await Promise.all([ref.mouse.move(0,0),actual.mouse.move(0,0)]);
     const sourceShot=await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'}),targetShot=await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'});
     const pixels=pixelDifference(sourceShot,targetShot);
     const measure=e=>{const root=e.getBoundingClientRect();return [e,...e.querySelectorAll('.kpi-card,.kpi-icon,.kpi-label,strong,small')].map(n=>{const r=n.getBoundingClientRect(),s=getComputedStyle(n);return {tag:n.tagName,text:n.textContent.trim().replace(/\s+/g,' ').slice(0,120),x:r.x-root.x,y:r.y-root.y,w:r.width,h:r.height,font:s.fontSize,weight:s.fontWeight,line:s.lineHeight,background:s.backgroundColor,color:s.color,border:s.border,radius:s.borderRadius,padding:s.padding,gap:s.gap,shadow:s.boxShadow};});};
     const source=await original.evaluate(measure),target=await production.evaluate(measure);
     const problems=target.filter(c=>c.w<=0||c.h<=0);
     // Compare the genuine positions; source KPI label color is deliberately
     // not enforced because the actual muted token must remain legible.
     for(const [i,a] of source.entries()){
       const b=target[i];if(!b){problems.push({index:i,missing:true});continue;}
       for(const key of ['x','y','w','h'])if(Math.abs(a[key]-b[key])>1)problems.push({index:i,tag:a.tag,key,source:a[key],target:b[key]});
       if(a.radius!==b.radius)problems.push({index:i,key:'radius',source:a.radius,target:b.radius});
     }
     structuralGeometry.cases.push({route:title+'-kpi-geometry',width:w,problems});
     if(problems.length)structuralGeometry.failures.push({route:title,width:w,problems});
     console.log('SAME DATA DASHBOARD KPI '+JSON.stringify({width:w,pixels,source,target}));
     componentResults.push({route:title,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target,data});
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }
 // Same-data calendar: the original source file remains unchanged, but
 // its isolated in-memory fixture receives the real rendered test-calendar
 // records. Raw full-page comparisons have already been recorded above.
 for(const [w,h] of [[1920,1080],[390,844]]){
   const title='same-data-calendar-grid-'+w;
   try{
     await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
     await actual.goto(base+'?page=calendar&month='+f.month);
     const production=actual.locator('.unified-month-scroll');await production.waitFor();
     const data=await production.evaluate(e=>[...e.querySelectorAll('.unified-month-cell')].map((cell,i)=>{
       const [day,month,year]=cell.getAttribute('aria-label').split('.');
       return {date:year+'-'+month+'-'+day,day:cell.querySelector('.unified-month-day').textContent.trim(),events:[...cell.querySelectorAll('.calendar-event')].map((event,j)=>{
         const time=event.querySelector('.calendar-entry-time')?.textContent.trim()||'';
         const clone=event.cloneNode(true);clone.querySelector('.calendar-entry-time')?.remove();
         const kind=event.classList.contains('status-session')?'session':event.classList.contains('status-outlook')?'outlook':event.matches('.status-block,.status-hint')?'absence':'booking';
         return {id:i+'-'+j,kind,type:kind==='absence'?'holiday-info':kind,time,title:clone.textContent.replace(/\s+/g,' ').trim(),text:event.textContent.replace(/\s+/g,' ').trim()};
       })};
     }));
     assert.equal(data.length,42,'calendar fixture has all six displayed weeks');
     assert.ok(data.some(x=>x.events.length),'calendar fixture has real events');
     await ref.goto('file://'+file+'#calendar');await ref.reload();
     await ref.evaluate(({data,month})=>{
       const days=Object.fromEntries(data.map(x=>[x.date,x.events]));
       calendarEntries=(_person,day)=>days[day]||[];
       readRoute();calendarMonth=month;calendarUser=0;render();
     },{data,month:f.month});
     const original=ref.locator('.dn-calendar');await original.waitFor();
     const sourceData=await original.evaluate(e=>[...e.querySelectorAll('.dn-cell')].map(cell=>({day:cell.querySelector('strong').textContent.trim(),events:[...cell.querySelectorAll('.dn-event')].map(event=>event.textContent.replace(/\s+/g,' ').trim())})));
     assert.deepEqual(sourceData,data.map(x=>({day:x.day,events:x.events.map(event=>event.text)})),'same calendar day/entry content as real application');
     const spillover=async(loc,selector,eventSelector)=>loc.locator(selector).evaluateAll((cells,eventSelector)=>cells.map(e=>{
       const style=getComputedStyle(e);
       return {day:e.querySelector('strong').textContent.trim(),background:style.backgroundColor,opacity:style.opacity,eventOpacity:[...e.querySelectorAll(eventSelector)].map(x=>getComputedStyle(x).opacity)};
     }),eventSelector);
     const originalSpill=await spillover(original,'.dn-cell.dn-other','.dn-event'),actualSpill=await spillover(production,'.unified-month-cell.other-month','.calendar-event');
     const spillIssues=[];
     if(originalSpill.length!==actualSpill.length||originalSpill.some((x,i)=>x.day!==actualSpill[i]?.day||x.background!==actualSpill[i]?.background))spillIssues.push('Spillover day background and calendar order do not match R08.61');
     if(actualSpill.some(x=>x.opacity!=='1'||x.eventOpacity.some(o=>o!=='1')))spillIssues.push('Spillover event must retain full contrast');
     structuralGeometry.cases.push({route:title,width:w,component:'calendar-spillover',source:originalSpill,target:actualSpill,issues:spillIssues});
     if(spillIssues.length)structuralGeometry.failures.push({route:title,width:w,component:'calendar-spillover',issues:spillIssues,source:originalSpill,target:actualSpill});
     console.log('CALENDAR SPILLOVER '+JSON.stringify({width:w,source:originalSpill,target:actualSpill,issues:spillIssues}));
     const sourceShot=await original.screenshot({path:out+'/'+title+'-reference.png',animations:'disabled'});
     const targetShot=await production.screenshot({path:out+'/'+title+'-actual.png',animations:'disabled'});
     const pixels=pixelDifference(sourceShot,targetShot);
     // Keep the full raw pixel result. Diagnose fractional crop origins by
     // measuring the same interior at each integer offset, never as a pass criterion.
     const cropOffsets=(()=>{
       const a=PNG.sync.read(sourceShot),b=PNG.sync.read(targetShot);
       return [-2,-1,0,1,2].map(dy=>{
         let changed=0,absolute=0;
         for(let y=2;y<Math.min(a.height,b.height)-2;y++)for(let x=0;x<Math.min(a.width,b.width);x++){
           const i=4*(y*a.width+x),j=4*((y+dy)*b.width+x);
           let delta=0;
           for(let c=0;c<4;c++)delta+=Math.abs(a.data[i+c]-b.data[j+c]);
           if(delta)changed++;
           absolute+=delta;
         }
         return {dy,changed,absolute};
       });
     })();
     console.log('CALENDAR CROP '+JSON.stringify({w,cropOffsets}));
     const measure=(loc,selector)=>loc.evaluate((e,selector)=>[...e.querySelectorAll(selector)].map(cell=>{const r=cell.getBoundingClientRect();return {width:r.width,height:r.height};}),selector);
     const source=await measure(original,'.dn-cell'),target=await measure(production,'.unified-month-cell');
     componentResults.push({route:title,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,source,target,records:data.reduce((n,x)=>n+x.events.length,0)});
     const header=async(loc,selector)=>loc.locator(selector).first().evaluate(e=>{const s=getComputedStyle(e),r=e.getBoundingClientRect();return {width:r.width,height:r.height,font:s.fontSize,weight:s.fontWeight,lineHeight:s.lineHeight,padding:s.padding,border:s.borderWidth,background:s.backgroundColor,color:s.color};});
     const headers={source:await header(original,':scope > strong'),target:await header(production,'.unified-month-weekday')};
     if(w===1920){
       const differences=[];
       for(const key of ['width','height','font','weight','lineHeight','padding','border','color']){
         const a=headers.source[key],b=headers.target[key];
         if(typeof a==='number'?Math.abs(a-b)>1:a!==b)differences.push(key);
       }
       structuralGeometry.cases.push({route:title,width:w,component:'calendar-weekday-header',headers});
       if(differences.length)structuralGeometry.failures.push({route:title,width:w,component:'calendar-weekday-header',differences,headers});
     }
     console.log('SAME DATA CALENDAR '+JSON.stringify({width:w,pixels,records:data.reduce((n,x)=>n+x.events.length,0),firstDay:{source:source[0],target:target[0]},headers,rowHeights:Array.from({length:6},(_,i)=>[source[i*7]?.height,target[i*7]?.height])}));
     // The month chooser, advisor selector and submit action are one
     // functional toolbar. In particular the action must not float above
     // or below the two inputs while the viewport is wide enough.
     const toolbar=await actual.locator('.unified-month-filter').evaluate(form=>{
       const measure=e=>{const r=e.getBoundingClientRect(),s=getComputedStyle(e);return {x:r.x,y:r.y,right:r.right,bottom:r.bottom,width:r.width,height:r.height,padding:s.padding,radius:s.borderRadius,font:s.fontSize};};
       return {form:measure(form),month:measure(form.querySelector('input[type=month]')),advisor:measure(form.querySelector('select')),submit:measure(form.querySelector('button'))};
     });
     const toolbarIssues=[];
     const referencePadding=await ref.locator('#calendar-person').evaluate(el=>getComputedStyle(el).padding);
     assert.equal(toolbar.advisor.padding,referencePadding,'Calendar host field padding');
     const hostBox=await ref.locator('#calendar-person').evaluate(el=>{
       const box=el.getBoundingClientRect();
       return {width:box.width,height:box.height};
     });
     console.log('CALENDAR HOST FIELD '+JSON.stringify({w,reference:hostBox,actual:toolbar.advisor}));
     const calendarGeometry=async (root,reference)=>root.evaluate((el,ref)=>{
       const panel=(el.closest('.panel')||el.ownerDocument.body).getBoundingClientRect();
       const selectors=ref?['.dn-calendar-toolbar','.dn-calendar-toolbar h3','#calendar-person','.dn-calendar-legend','.dn-calendar']:['.unified-month-toolbar','.unified-month-toolbar h3','.unified-month-filter select','.unified-month-legend','.unified-month-grid'];
       return selectors.map(selector=>{
         const item=(el.closest('.panel')||el.ownerDocument.body).querySelector(selector);
         if(!item)return null;
         const box=item.getBoundingClientRect(),css=getComputedStyle(item);
         return [selector,box.left-panel.left,box.top-panel.top,box.width,box.height,css.fontSize,css.lineHeight];
       });
     },reference);
     const referenceInsets=await calendarGeometry(ref.locator('#calendar-person'),true);
     const actualInsets=await calendarGeometry(actual.locator('.unified-month-filter select'),false);
     console.log('CALENDAR PANEL INSETS '+JSON.stringify({w,reference:referenceInsets,actual:actualInsets}));
     assert.ok(Math.abs(parseFloat(referenceInsets[1][5])-parseFloat(actualInsets[1][5]))<0.1,'Month title typography');
     if(w===1920){
       for(const index of [1,2,3,4]){
         assert.ok(Math.abs(referenceInsets[index][2]-actualInsets[index][2])<=1,'Calendar vertical alignment '+actualInsets[index][0]);
       }
     }
     for(const dimension of ['width','height'])
       assert.ok(Math.abs(toolbar.advisor[dimension]-hostBox[dimension])<=1,'Calendar host field '+dimension+' at '+w);
     const gridBox=loc=>loc.evaluate(el=>{
       const r=el.getBoundingClientRect(),s=getComputedStyle(el),panel=el.closest('.panel')?.getBoundingClientRect();
       return {top:r.y+scrollY,left:r.x,height:r.height,border:s.borderColor,inset:panel?r.x-panel.x:null};
     });
     console.log('CALENDAR GRID BOX '+JSON.stringify({w,reference:await gridBox(original),actual:await gridBox(production)}));
     if(w===390){
       const compact=await production.evaluate(root=>{
         const entries=[...root.querySelectorAll('.calendar-event')];
         return {width:root.clientWidth,scroll:root.scrollWidth,clipped:entries.filter(e=>e.scrollWidth>e.clientWidth+1||e.scrollHeight>e.clientHeight+1).length,
           hiddenLinks:entries.filter(e=>e.matches('a')&&(!e.href||!e.getClientRects().length||getComputedStyle(e).pointerEvents==='none')).length};
       });
       assert.ok(compact.scroll<=compact.width+1&&!compact.clipped&&!compact.hiddenLinks,'Compact month overflow '+JSON.stringify(compact));
       assert.equal(target.length,42);
       for(let i=0;i<42;i++)assert.ok(Math.abs(source[i].width-target[i].width)<=1,'Compact weekday width '+i);
     }
     for(const field of ['month','advisor','submit']){
       const a=toolbar[field],b=toolbar.form;
       if(a.width<=0||a.height<=0||a.x<b.x-1||a.right>b.right+1||a.y<b.y-1||a.bottom>b.bottom+1)toolbarIssues.push({field,reason:'Month toolbar control clipped',a,b});
     }
     if(w>520&&Math.max(...['month','advisor','submit'].map(k=>toolbar[k].bottom))-Math.min(...['month','advisor','submit'].map(k=>toolbar[k].bottom))>1)
       toolbarIssues.push({reason:'Aligned month toolbar control baseline',toolbar});
     if(w<=520&&!(toolbar.month.bottom<=toolbar.advisor.y&&toolbar.advisor.bottom<=toolbar.submit.y))
       toolbarIssues.push({reason:'Mobile month toolbar control order',toolbar});
     for(let i=0;i<source.length;i++)if(Math.abs(source[i].width-target[i].width)>1||Math.abs(source[i].height-target[i].height)>1)
       toolbarIssues.push({reason:'Original calendar cell geometry',i,source:source[i],target:target[i]});
     const events=async(loc,selector)=>loc.evaluate((root,selector)=>[...root.querySelectorAll(selector)].map(e=>{
       const r=e.getBoundingClientRect(),s=getComputedStyle(e),parent=e.parentElement.getBoundingClientRect();
       return {text:e.textContent.trim().replace(/\s+/g,' '),x:r.x-parent.x,y:r.y-parent.y,w:r.width,h:r.height,padding:s.padding,radius:s.borderRadius,font:s.fontSize,line:s.lineHeight,weight:s.fontWeight,color:s.color,background:s.backgroundColor,border:s.borderWidth,borderLeft:s.borderLeftColor};}),selector);
     const sourceEvents=await events(original,'.dn-event'),targetEvents=await events(production,'.calendar-event');
     if(w===1920||w===390){
       assert.equal(sourceEvents.length,targetEvents.length,'same number of calendar events');
       for(let i=0;i<sourceEvents.length;i++){
         const a=sourceEvents[i],b=targetEvents[i];
         for(const key of ['x','y','w','h','padding','radius','font','line','weight','color','background','border','borderLeft']){
           if(typeof a[key]==='number'?Math.abs(a[key]-b[key])>1:a[key]!==b[key])
             toolbarIssues.push({reason:'Original calendar event appearance',i,key,reference:a[key],actual:b[key]});
         }
       }
     }
     if(w===390){
       for(const width of [320,390,520]){
         await actual.setViewportSize({width,height:h});
         const shortcuts=await actual.locator('.unified-month-controls>.inline-actions').evaluate(group=>{
           const outer=group.getBoundingClientRect();
           return [...group.querySelectorAll('a')].map(a=>{
             const r=a.getBoundingClientRect();
             return {name:a.textContent.trim(),x:r.x,y:r.y,width:r.width,height:r.height,clipped:r.left<outer.left-1||r.right>outer.right+1||r.right>innerWidth||a.scrollWidth>a.clientWidth+1||a.scrollHeight>a.clientHeight+1};
           });
         });
         console.log('MONTH SHORTCUTS '+JSON.stringify({width,shortcuts}));
         if(width>=390){
           const layout=await actual.locator('.unified-month-toolbar').evaluate(bar=>{
             const r=n=>n.getBoundingClientRect(),heading=r(bar.firstElementChild),month=r(bar.querySelector('input[type=month]').closest('label')),advisor=r(bar.querySelector('select')),grid=r(bar.closest('.month-body').querySelector('.unified-month-grid'));
             const input=bar.querySelector('input[type=month]'),field=input.getBoundingClientRect();
             return {clipped:input.scrollWidth>input.clientWidth+1||field.left<month.left-1||field.right>month.right+1||heading.right>month.left,gap:month.left-heading.right,overlap:Math.min(month.bottom,heading.bottom)-Math.max(month.top,heading.top),below:advisor.top-Math.max(month.bottom,heading.bottom),beforeGrid:grid.top-r(bar).top};
           });
           console.log('COMPACT MONTH LAYOUT '+JSON.stringify({width,layout}));
           assert(!layout.clipped&&layout.gap>=7&&layout.overlap>0&&layout.below>=7,'Keep month selector alongside heading and above advisor '+JSON.stringify(layout));
           if(shortcuts.length===3){
             assert(shortcuts.every(a=>Math.abs(a.y-shortcuts[0].y)<1&&a.height<=44),'Single line for the three standard shortcuts');
             assert(layout.beforeGrid<320,'Calendar visible above unnecessary wrapping '+layout.beforeGrid);
           }
         }
         assert.ok(shortcuts.length>=3&&shortcuts.every(a=>a.height>=42&&!a.clipped),'Month action sizing at '+width);
         for(let i=1;i<shortcuts.length;i++){
           const a=shortcuts[i-1],b=shortcuts[i];
           assert.ok(b.y>=a.y+a.height+7||b.x>=a.x+a.width+7,'Month shortcut spacing at '+width);
         }
       }
       await actual.setViewportSize({width:w,height:h});
     }
     console.log('CALENDAR CONTROL REVIEW '+JSON.stringify({width:w,toolbar,toolbarIssues,sourceEvents,targetEvents}));
     structuralGeometry.cases.push({route:title+'-month-toolbar',width:w,toolbar,issues:toolbarIssues});
     if(toolbarIssues.length)structuralGeometry.failures.push({route:title+'-month-toolbar',width:w,toolbarIssues});
   }catch(e){componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});structuralGeometry.failures.push({route:title,width:w,error:e.message});}
 }
 for(const [w,h] of [[1920,1080],[390,844]]){
   await Promise.all([actual.setViewportSize({width:w,height:h}),ref.setViewportSize({width:w,height:h})]);
   const paletteTitle='same-data-palette-'+w;
   try{
     await actual.goto(base+'?page=portal_design&edit=active');
     const production=actual.locator('.portal-profile-form .dn-palettes');await production.waitFor();
     const data=await production.evaluate(e=>[...e.querySelectorAll('.dn-palette')].map((c,i)=>({key:i===0?'netstyle':'fixture_'+i,name:c.querySelector('strong').textContent.trim(),colors:[...c.querySelectorAll('i')].map(n=>getComputedStyle(n).backgroundColor),selected:c.getAttribute('aria-pressed')==='true'})));
     assert.ok(data.length>=2,'actual preset plus individual profile');
     await ref.goto('file://'+file+'#branding');await ref.reload();
     await ref.evaluate(data=>{const template=structuredClone(PALETTES.netstyle);for(const k of Object.keys(PALETTES))delete PALETTES[k];for(const d of data){const p=structuredClone(template);p.name=d.name;for(const [i,k] of ['nav_bg','primary','accent','surface_page'].entries())p.palette.light[k]='#'+(d.colors[i].match(/\d+/g)||[]).slice(0,3).map(n=>Number(n).toString(16).padStart(2,'0')).join('');PALETTES[d.key]=p;} portalTokens=structuredClone(template.palette);readRoute();render();for(const d of data){const b=document.querySelector('[data-preset="'+d.key+'"]');b?.classList.toggle('is-active',d.selected);}},data);
     const original=ref.locator('.dn-palettes').first();await original.waitFor();
     assert.deepEqual(await original.evaluate(e=>[...e.querySelectorAll('.dn-palette')].map(c=>({name:c.querySelector('strong').textContent.trim(),colors:[...c.querySelectorAll('i')].map(n=>getComputedStyle(n).backgroundColor)}))),data.map(({name,colors})=>({name,colors})),'identical palette labels and swatches');
     // Place the whole palette in the visible scroll area as a user would.
     // Locator screenshots otherwise may capture a sticky header over the first row.
     for(const el of [original,production])await el.evaluate(e=>e.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'}));
     const visibility=async(el)=>el.evaluate(e=>{const r=e.getBoundingClientRect();return {rect:[r.x,r.y,r.width,r.height],viewport:[innerWidth,innerHeight],occluded:[...e.querySelectorAll('button')].map(b=>{const z=b.getBoundingClientRect(),x=z.left+z.width/2,y=z.top+z.height/2,hit=document.elementFromPoint(x,y);return {text:b.textContent.trim(),visible:!!hit&&b.contains(hit),hit:hit?.className?.toString().slice(0,120)};}).filter(b=>!b.visible)};});
     const positions=[await visibility(original),await visibility(production)];
     console.log('PALETTE VIEWPORT '+JSON.stringify({width:w,reference:positions[0],actual:positions[1]}));
     if(positions[1].occluded.length)structuralGeometry.failures.push({route:paletteTitle,width:w,problems:[{occluded:positions[1].occluded}]});
     // Both engines can render equal bounding boxes with different ink.
     // Preserve the raw comparison and identify exact style / RGBA deltas.
     await Promise.all([ref.evaluate(()=>document.fonts.ready),actual.evaluate(()=>document.fonts.ready)]);
     const inspectPaint=el=>[el,...el.querySelectorAll('*')].map(n=>{const cs=getComputedStyle(n);return {tag:n.tagName,style:Object.fromEntries(Array.from(cs).filter(k=>!k.startsWith('--')).map(k=>[k,cs.getPropertyValue(k)])),className:n.className?.toString(),active:n.getAttribute('aria-pressed')};});
     const paintSource=await original.evaluate(inspectPaint),paintTarget=await production.evaluate(inspectPaint);
     const paintDeltas=new Map();
     for(let i=0;i<paintSource.length;i++)for(const [key,value] of Object.entries(paintSource[i].style)){
       const other=paintTarget[i]?.style[key];if(value!==other){const k=JSON.stringify([paintSource[i].tag,key,value,other??null]);paintDeltas.set(k,(paintDeltas.get(k)||0)+1);}
     }
     console.log('PALETTE PAINT DELTAS '+JSON.stringify({width:w,deltas:[...paintDeltas].sort((a,b)=>b[1]-a[1]).slice(0,60).map(([k,count])=>({values:JSON.parse(k),count}))}));
     await compareComponent(paletteTitle,w,original,production);
     // Capture the original viewport without changing scroll position or applying
     // a transform. Compare all cards and swatches, including keyboard targets.
     const capturePalette=async(page,grid,side)=>{
       const geometry=await grid.evaluate(root=>{
         const base=root.getBoundingClientRect();
         const box=e=>{const r=e.getBoundingClientRect();return [r.x-base.x,r.y-base.y,r.width,r.height];};
         const heading=root.previousElementSibling,style=getComputedStyle(heading);
         return {rect:[base.x,base.y,base.width,base.height],heading:[heading.innerText,style.fontSize,style.lineHeight,style.margin,...box(heading)],
           cards:[...root.querySelectorAll('button')].map(b=>({box:box(b),text:b.innerText.trim(),title:box(b.querySelector('strong')),colors:[...b.querySelectorAll('i')].map(box)}))};
       });
       const [x,y,width,height]=geometry.rect.map(Math.round);
       const image=PNG.sync.read(await page.screenshot({animations:'disabled'}));
       const area=new PNG({width,height});
       PNG.bitblt(image,area,x,y,width,height,0,0);
       const bytes=PNG.sync.write(area);
       await fs.writeFile(out+'/'+paletteTitle+'-screen-'+side+'.png',bytes);
       return {geometry,bytes};
     };
     const screenRef=await capturePalette(ref,original,'reference'),screenLive=await capturePalette(actual,production,'actual');
     const screenPixels=pixelDifference(screenRef.bytes,screenLive.bytes);
     console.log('PALETTE SCREEN '+JSON.stringify({w,source:screenRef.geometry.heading,target:screenLive.geometry.heading,positions:[screenRef.geometry.rect,screenLive.geometry.rect],screenPixels}));
     assert.deepEqual(screenLive.geometry.heading,screenRef.geometry.heading,'Palette heading and space to first row match R08.61 at '+w);
     const sample=screenRef.geometry.cards,obtained=screenLive.geometry.cards;
     assert.ok(sample.length>=7&&sample.every(c=>c.colors.length===4),'At least seven palettes with four swatches each');
     assert.deepEqual(obtained,sample,'All preset, title and swatch boxes match R08.61 at '+w);
     structuralGeometry.cases.push({route:paletteTitle+'-cards',width:w,source:screenRef.geometry,target:screenLive.geometry,screenPixels});
     // Additional diagnostic: the two screenshots may start at different
     // subpixel screen origins even when all relative CSS boxes coincide.
     // Align the isolated component to a whole CSS pixel, and grab a
     // viewport crop without Playwright scrolling the locator again.
     const cropAtIntegerOrigin=async(page,el,name)=>{
       const old=await el.evaluate(e=>{const r=e.getBoundingClientRect(),old=e.style.translate;e.style.translate=(Math.round(r.x)-r.x)+'px '+(Math.round(r.y)-r.y)+'px';return old;});
       try{
         const rect=await el.boundingBox();
         assert.ok(rect&&rect.x>=0&&rect.y>=0&&rect.x+rect.width<=w&&rect.y+rect.height<=h,'palette fully in viewport');
         return await page.screenshot({clip:{x:Math.round(rect.x),y:Math.round(rect.y),width:Math.round(rect.width),height:Math.round(rect.height)},animations:'disabled',path:out+'/'+paletteTitle+'-integer-origin-'+name+'.png'});
       }finally{await el.evaluate((e,old)=>e.style.translate=old,old);}
     };
     const integerPixels=pixelDifference(await cropAtIntegerOrigin(ref,original,'reference'),await cropAtIntegerOrigin(actual,production,'actual'));
     componentResults.find(c=>c.route===paletteTitle).normalizedPixels=integerPixels;
     console.log('PALETTE INTEGER ORIGIN '+JSON.stringify({width:w,pixels:integerPixels}));
     const [imgA,imgB]=await Promise.all([fs.readFile(out+'/'+paletteTitle+'-reference.png'),fs.readFile(out+'/'+paletteTitle+'-actual.png')]).then(a=>a.map(b=>PNG.sync.read(b)));
     // Identify an integer raster-origin shift without editing either PNG.
     // This is diagnostic only; unchanged raw evidence is still mandatory.
     const shifts=[];
     for(let dy=-2;dy<=2;dy++)for(let dx=-2;dx<=2;dx++){
       let pixels=0,changed=0,abs=0;
       for(let y=2;y<Math.min(imgA.height,imgB.height)-2;y++)for(let x=2;x<Math.min(imgA.width,imgB.width)-2;x++){
         let a=(y*imgA.width+x)*4,b=((y+dy)*imgB.width+x+dx)*4;let d=0;
         for(let c=0;c<4;c++)d+=Math.abs(imgA.data[a+c]-imgB.data[b+c]);
         pixels++;if(d)changed++;abs+=d;
       }
       shifts.push({dx,dy,pixels,changed,percent:Math.round(changed/pixels*10000)/100,mean:Math.round(abs/pixels/4*1000)/1000});
     }
     shifts.sort((a,b)=>a.mean-b.mean);
     console.log('PALETTE RASTER SHIFT '+JSON.stringify({width:w,best:shifts.slice(0,3),zero:shifts.find(x=>!x.dx&&!x.dy)}));
     if(imgA.width===imgB.width&&imgA.height===imgB.height){const histogram=new Map();for(let i=0;i<imgA.data.length;i+=4){const a=imgA.data.readUInt32BE(i),b=imgB.data.readUInt32BE(i);if(a!==b){const k=a.toString(16)+'→'+b.toString(16);histogram.set(k,(histogram.get(k)||0)+1);}}console.log('PALETTE PIXEL DELTAS '+JSON.stringify({width:w,colors:[...histogram].sort((a,b)=>b[1]-a[1]).slice(0,16)}));}
   }catch(e){
     const issue={route:paletteTitle,width:w,error:e.message};
     structuralGeometry.failures.push(issue);
     if(!componentResults.some(c=>c.route===paletteTitle))componentResults.push({...issue,status:'NOT_COMPARABLE'});
   }
   for(const c of [...dialogCases.filter(c=>c.id.startsWith('delete-')),...additionalConfirmCases]){
     const title='same-data-confirm-'+c.id+'-'+w;
     try{
       await actual.goto(base+'?page='+c.actual);await actual.locator(c.actualTrigger).first().click();
       const production=actual.locator('.record-confirm-dialog');await production.waitFor();
       if(c.id==='delete-hours-window'){
         const windows=actual.locator('main .dn-data-table').filter({has:actual.locator('td[data-label="Tag"]')}).first();
         assert.equal(await windows.count(),1);
         assert.equal(await windows.locator('.table-date-from,.table-date-to').count(),0,'No date picker for weekly hours');
       }
       if(c.id==='delete-topic'){
         assert.equal(await production.locator('.danger').count(),0,'the linked topic cannot be deleted');
         await ref.goto('file://'+file+'#'+c.reference);await ref.reload();
         await ref.evaluate(()=>{readRoute();render();});
         await ref.locator(c.trigger).first().click();
         const original=ref.locator('dialog[open]').first();await original.waitFor();
         await compareComponent(title,w,original,production);
         await production.getByRole('button',{name:'Schließen',exact:true}).last().click();
         await original.locator('[data-action="close"]').last().click();
         assert.equal(await production.count(),0,'no deletion performed');
         continue;
       }
       const data=await production.evaluate(d=>({title:d.querySelector('h2').textContent,name:d.querySelector('.record-confirm-name').textContent,message:d.querySelector('#record-confirm-message').textContent,action:d.querySelector('.danger').textContent}));
       assert.ok(data.name&&data.message&&data.action==='Löschen','actual deletion confirmation with record and message');
       for(const item of c.recordContains||[])assert.ok(data.name.includes(item),'confirmation identifies exact record: '+item);
       assert.ok(await production.evaluate(d=>d.classList.contains('is-destructive')),'destructive styling');
       await ref.goto('file://'+file+'#'+c.reference);await ref.reload();
       await ref.evaluate(data=>{dialog(data.title,'<p class="form-field-full"><strong>'+e(data.name)+'</strong></p><p class="form-field-full">'+e(data.message)+'</p>',()=>{},data.action);},data);
       const original=ref.locator('dialog[open]').first();await original.waitFor();
       await compareComponent(title,w,original,production);
       if(c.id==='delete-landingpage'){
         const inspect=d=>[...d.querySelectorAll('button')].map(e=>{
           const s=getComputedStyle(e),r=e.getBoundingClientRect();
           return {label:e.innerText,background:s.backgroundColor,color:s.color,border:s.border,borderRadius:s.borderRadius,padding:s.padding,font:s.font,line:s.lineHeight,outline:s.outline,shadow:s.boxShadow,box:[r.x,r.y,r.width,r.height]};
         });
         console.log('CONFIRM BUTTON STYLES '+JSON.stringify({w,source:await original.evaluate(inspect),target:await production.evaluate(inspect)}));
       }
       await production.locator('.cancel').click();await original.locator('[data-action="close"]').last().click();
       const trigger=actual.locator(c.actualTrigger).first();
       assert(await trigger.evaluate(b=>b===document.activeElement),'Cancel restores focus to '+title);
       await trigger.press('Enter');
       await production.waitFor();
       assert(await production.locator('.cancel').evaluate(b=>b===document.activeElement),'Safe default focus on '+title);
       await actual.keyboard.press('Escape');
       await production.waitFor({state:'detached'});
       assert(await trigger.evaluate(b=>b===document.activeElement),'Escape restores focus to '+title);
       assert.equal(await production.count(),0,'no deletion performed');
       assert.equal(await actual.locator(c.actualTrigger).count()>0,true,'record action remains after cancel');
     }catch(e){
       componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});
       structuralGeometry.failures.push({route:title,width:w,error:e.message});
     }
   }
   // Extra status transitions use the original generic confirmation with
   // identical payload. Exercise the real PHP forms without submitting them.
   for(const [route,view,action,label,heading,notice] of [
     ['sessions','sessions','session_cancel_occurrence','Absagen','Einzeltermin absagen','Weitere Termine'],
     ['users','users','user_active','Deaktivieren','Benutzerkonto deaktivieren','Daten bleiben erhalten'],
     ['modules','modules','module_toggle','Deaktivieren','Modul deaktivieren','Abhängige Module']
   ]){
     const title='status-confirm-'+action+'-'+w;
     try{
       await actual.goto(base+'?page='+view);
       const trigger=actual.locator('form:has(input[name=action][value="'+action+'"]) button[data-confirm]:visible').filter({hasText:label}).first();
       const record=await trigger.getAttribute('data-confirm-record');
       assert(record?.trim(),title+' identifies the record');
       await trigger.click();
       const modal=actual.locator('dialog.record-confirm-dialog[open]');
       await modal.waitFor();
       assert.equal(await modal.locator('h2').innerText(),heading);
       assert.equal(await modal.locator('.record-confirm-name').textContent(),record);
       const message=await modal.locator('#record-confirm-message').innerText();
       assert.ok(message.includes(notice),message);
       assert.equal(await modal.locator('.danger').innerText(),label);
       assert(await modal.evaluate(d=>d.classList.contains('is-destructive')&&document.activeElement===d.querySelector('.cancel')));
       await ref.goto('file://'+file+'#'+route);await ref.reload();
       await ref.evaluate(({heading,record,message,label})=>{
         dialog(heading,'<p class="form-field-full"><strong>'+e(record)+'</strong></p><p class="form-field-full">'+e(message)+'</p>',()=>{},label);
       },{heading,record,message,label});
       const original=ref.locator('dialog[open]').first();await original.waitFor();
       await compareComponent(title,w,original,modal);
       await original.locator('[data-action="close"]').last().click();
       await actual.keyboard.press('Escape');
       await modal.waitFor({state:'detached'});
       assert(await trigger.evaluate(b=>b===document.activeElement),'Restore status action focus');
       assert.equal(await trigger.getAttribute('data-confirm-record'),record);
     }catch(e){
       if(!componentResults.some(c=>c.route===title))componentResults.push({route:title,width:w,status:'NOT_COMPARABLE',error:e.message});
       structuralGeometry.failures.push({route:title,width:w,error:e.message});
     }
   }
   const revokeTitle='consent-withdrawal-confirm-'+w;
   try{
     await actual.goto(base+'?page=reminders');
     const trigger=actual.locator('form:has(input[name=action][value=subscription_revoke]):has(input[name=id][value="'+history.fixture_subscription+'"]) button[data-confirm]');
     await trigger.click();const modal=actual.locator('.record-confirm-dialog');await modal.waitFor();
     assert.equal(await modal.locator('h2').textContent(),'Einwilligung widerrufen');
     assert.match(await modal.locator('.record-confirm-name').textContent(),/Thomas Beispiel.*thomas@example\.invalid/);
     assert.equal(await modal.locator('.danger').textContent(),'Widerrufen');
     const style=await modal.evaluate(d=>{const b=d.getBoundingClientRect(),yes=d.querySelector('.danger'),no=d.querySelector('.cancel'),y=yes.getBoundingClientRect(),n=no.getBoundingClientRect(),css=getComputedStyle(yes),rgb=css.backgroundColor.match(/\d+/g).map(Number);return{destructive:d.classList.contains('is-destructive'),red:rgb[0]>rgb[1]*1.3&&rgb[0]>rgb[2]*1.3,inside:b.left>=0&&b.right<=innerWidth+1&&b.top>=0&&b.bottom<=innerHeight+1,buttonsSeparate:y.left>=n.right-1||y.top>=n.bottom-1};});
     assert.ok(Object.values(style).every(Boolean),JSON.stringify(style));
     await modal.screenshot({path:out+'/'+revokeTitle+'-actual.png',animations:'disabled'});
     await modal.locator('.cancel').click();assert.equal(await trigger.count(),1,'withdrawal not performed on cancel');
     console.log('CONSENT WITHDRAWAL CONFIRM '+JSON.stringify({width:w,...style}));
   }catch(e){componentResults.push({route:revokeTitle,width:w,status:'NOT_COMPARABLE',error:e.message});}
 }
 // Real question record navigation: keep status and note actions within
 // the record, preserve server-side state and keep contact access scoped.
 await actual.goto(base+'?question_detail='+history.question);
 assert.equal(await actual.locator('.dn-question-summary').count(),1);
 assert.deepEqual((await actual.locator('.question-detail-workspace .panel-header h2').allTextContents()).slice(0,4),['Fragestellung','Interne Notizen','Kontakt','Bearbeitung']);
 assert.deepEqual(await actual.locator('.question-contact th').allTextContents(),['Name','Unternehmen','E-Mail']);assert.equal(await actual.locator('.question-contact tbody td').nth(1).innerText(),'CI Beispiel GmbH');
 const qform=actual.locator('form:has(input[name=action][value=question])');
 const originalStatus=await qform.locator('[name=status]').inputValue();
 const currentType=await qform.locator('[name=type]').inputValue();
 const matchingOccurrence=qform.locator('select[name=occurrence] option[data-type="'+currentType+'"]:not([disabled])').first();
 assert(await matchingOccurrence.count(),'existing type has a selectable actual session');
 const actualOccurrence=await matchingOccurrence.getAttribute('value');
 await qform.locator('[name=occurrence]').selectOption(actualOccurrence);
 await qform.getByRole('button',{name:'Speichern',exact:true}).click();
 await actual.locator('.dn-question-summary').waitFor();assert.equal(await qform.locator('[name=occurrence]').inputValue(),actualOccurrence,'persisted actual session association');
 await qform.locator('[name=occurrence]').selectOption('0');
 await qform.getByRole('button',{name:'Speichern',exact:true}).click();
 await actual.locator('.dn-question-summary').waitFor();assert.equal(await qform.locator('[name=occurrence]').inputValue(),'0','explicitly removed association');

 await qform.locator('[name=status]').selectOption('in_progress');await qform.getByRole('button',{name:'Speichern',exact:true}).click();
 await actual.locator('.dn-question-summary').waitFor();assert.equal(await qform.locator('[name=status]').inputValue(),'in_progress');
 await qform.locator('[name=status]').selectOption(originalStatus);await qform.getByRole('button',{name:'Speichern',exact:true}).click();
 await actual.locator('.dn-question-summary').waitFor();
 const noteForm=actual.locator('form:has(input[name=action][value=question_note])');await noteForm.locator('[name=note]').fill('CI Referenzprüfung Notiz');await noteForm.getByRole('button',{name:'Notiz hinzufügen'}).click();
 await actual.locator('.question-notes').getByText('CI Referenzprüfung Notiz',{exact:true}).waitFor();
 await actual.getByRole('link',{name:'Kontakt öffnen',exact:true}).click();await actual.getByRole('heading',{name:'Kontaktakte',exact:true}).waitFor();
 // The new privacy screen and newer functionality do not have a historical counterpart.
 await actual.setViewportSize({width:1920,height:1080});await actual.goto(base+'?page=privacy');await actual.screenshot({path:out+'/privacy-new-no-reference.png'});
 const p=actual.locator('form:has(input[name=action][value=privacy_save])');
 assert.equal(await p.locator('input[type=number]').count(),8);await p.locator('input[name=days_contacts]').fill('30');await p.locator('button').first().click();
 await actual.locator('form:has(input[name=action][value=privacy_save])').waitFor();
 assert.equal(await actual.locator('input[name=days_contacts]').inputValue(),'30');
 await actual.locator('input[name=days_contacts]').fill('0');await actual.locator('form:has(input[name=action][value=privacy_save]) button').first().click();
 const counts={};for(const r of results)counts[r.status]=(counts[r.status]||0)+1;
 // Strict independent geometry regression for the shared controls. The
 // report continues to expose all pixel differences and unmatched screens.
 // Later mandatory extension fields remain present and are not compared
 // against nonexistent reference fields. Never count them as pixel matches.
 const expectedShared={'booking-new':7,'booking-edit':7,'absence-new':5,'absence-edit':5,'topic-new':4,'plan-new':10,'plan-existing':9,'hours-profile-new':30,'holiday-new':2,'special-period-new':7,'school-period-new':6,'contact-new':7};
 const sharedGeometry={toleranceCssPixels:1,compared:0,failures:[],cases:[]};
 for(const width of [1920,390])for(const [route,n] of Object.entries(expectedShared)){
   const d=dialogs.find(x=>x.route===route&&x.width===width);
   const a=d?.referenceLayout?.fields??[],b=d?.actualLayout?.fields??[];
   if(a.length!==n||b.length<n){sharedGeometry.failures.push({route,width,expected:n,reference:a.length,actual:b.length});continue;}
   let compared=0;
   for(let i=0;i<n;i++){
     const source=a[i],target=b[i];
     const alias=(route.startsWith('plan-')&&source.label==='Beratungsthema (optional)')?'Beratungsthemen (optional)':(route==='plan-existing'&&source.label==='Datum / erster Termin')?'Datum':source.label;
     const worktimeRow=route==='hours-profile-new'&&i>=2;
     if(!worktimeRow&&alias!==target.label){sharedGeometry.failures.push({route,width,i,reference:source.label,actual:target.label});continue;}
     const differences=Object.fromEntries(['x','y','w','h'].map(k=>[k,Math.abs(source.control[k]-target.control[k])]));
     if(Object.values(differences).some(v=>!Number.isFinite(v)||v>1))sharedGeometry.failures.push({route,width,i,field:source.label,differences,reference:source.control,actual:target.control});
     compared++;
   }
   if(width===390&&['plan-new','booking-new','booking-edit'].includes(route)){
     for(const label of ['×','Abbrechen','Speichern']){
       const source=d.referenceLayout.buttons.find(e=>e.label===label),target=d.actualLayout.buttons.find(e=>e.label===label);
       if(!source||!target||['x','y','w','h'].some(k=>Math.abs(source[k]-target[k])>1.01)||['font','weight','padding','border'].some(k=>source[k]!==target[k]))sharedGeometry.failures.push({route,width,button:label,source,target});
       else compared++;
     }
   }
   sharedGeometry.compared+=compared;sharedGeometry.cases.push({route,width,compared,expected:n});
 }
 const recordGeometry={compared:0,cases:[],failures:[]};
 for(const {route,width,referenceLayout,actualLayout} of recordLayouts){
   if(!referenceLayout||!actualLayout){recordGeometry.failures.push({route,width,missing:'record layout'});continue;}
   const sections=route==='profiles/new'?3:route==='profiles/1'?2:referenceLayout.sections.length;
   if(route==='profiles/1'){
     const compact=layout=>layout.sections.map(s=>[s.title,s.box.y,s.box.h,s.fields.map(f=>[f.name,f.control.y,f.control.h])]);
     console.log('EDIT ADVISOR COMPARISON '+JSON.stringify({width,source:compact(referenceLayout),target:compact(actualLayout)}));
     if(actualLayout.sections.length!==2||actualLayout.sections.some((s,i)=>Math.abs(s.box.y-referenceLayout.sections[i].box.y)>1))
       recordGeometry.failures.push({route,width,reason:'Account and public profile section positions'});
   }
   let compared=0;
   for(let i=0;i<sections;i++){
     const a=referenceLayout.sections[i],b=actualLayout.sections[i];
     if(!a||!b||a.title!==b.title||a.fields.length!==b.fields.length){recordGeometry.failures.push({route,width,i,reference:a?.title,actual:b?.title,fields:[a?.fields.length,b?.fields.length]});continue;}
     for(let j=0;j<a.fields.length;j++){
       const source=a.fields[j],target=b.fields[j];
       const differences=Object.fromEntries(['x','y','w','h'].map(k=>[k,Math.abs(source.control[k]-target.control[k])]));
       if(source.label!==target.label||Object.values(differences).some(v=>!Number.isFinite(v)||v>1))recordGeometry.failures.push({route,width,section:a.title,field:source.label,actual:target.label,differences});
       compared++;
     }
   }
   recordGeometry.compared+=compared;recordGeometry.cases.push({route,width,compared});
 }
 // Independently map the actual authentication and setup controls to the
 // original combined system view. Preserve the complete source and screenshots;
 // its demonstrative wide panels are not the user's explicitly requested split login.
 const systemSource=new Map();
 const systemFieldMap={
   login:{login_email:'email',login_password:'password'},
   installation:{database_host:'db_host',database_name:'db_name',database_user:'db_user',database_password:'db_password',install_key:'setup_key',admin_email:'admin_email'}
 };
 const measureSystemPanel=e=>{
   const b=e.getBoundingClientRect();
   return {width:b.width,height:b.height,fields:[...e.querySelectorAll('input:not([type=hidden]),button')].filter(n=>n.getClientRects().length).map(n=>{
     const r=n.getBoundingClientRect(),s=getComputedStyle(n),label=n.closest('label')??n.parentElement?.querySelector('label');
     return {name:n.name||n.textContent.trim(),label:label?.textContent.trim()??'',type:n.type,required:n.required??false,x:r.x-b.x,y:r.y-b.y,w:r.width,h:r.height,font:s.fontSize,weight:s.fontWeight,padding:s.padding,radius:s.borderRadius,border:s.borderColor,color:s.color,clipped:r.left<b.left-1||r.right>b.right+1||(n.tagName==='BUTTON'&&n.scrollWidth>n.clientWidth+2)};
   })};
 };
 for(const [w,h] of [[1920,1080],[390,844]]){
   await ref.setViewportSize({width:w,height:h});await ref.goto('file://'+file+'#system-views');await ref.reload();await ref.evaluate(()=>{readRoute();render();});await ref.evaluate(()=>document.fonts.ready);
   for(const [kind,map] of Object.entries(systemFieldMap)){
     const panel=ref.locator('.panel').filter({has:ref.locator('input[name="'+Object.keys(map)[0]+'"]')}).first();
     await panel.waitFor();
     const source=await panel.evaluate(measureSystemPanel);
     assert(Object.keys(map).every(name=>source.fields.some(e=>e.name===name)),'original system fields: '+kind);
     systemSource.set(kind+'-'+w,{source,raw:await panel.screenshot({path:out+'/system-'+kind+'-'+w+'-reference.png',animations:'disabled'})});
   }
 }
 const compareSystemPanel=async(p,kind,w)=>{
   const original=systemSource.get(kind+'-'+w);if(!original)return;
   const panel=p.locator('.auth-card'),actualLayout=await panel.evaluate(measureSystemPanel),route='system-'+kind+'-'+w;
   const fields=Object.entries(systemFieldMap[kind]).map(([sourceName,name])=>({reference:original.source.fields.find(e=>e.name===sourceName),actual:actualLayout.fields.find(e=>e.name===name)}));
   const problems=fields.filter(({reference,actual})=>!actual||actual.type!==reference.type||actual.clipped||!actual.required||
     ['font','padding','radius','weight','h'].some(key=>actual[key]!==reference[key]));
   if(problems.length)structuralGeometry.failures.push({route,width:w,problems});
   const pixels=pixelDifference(original.raw,await panel.screenshot({path:out+'/'+route+'-actual.png',animations:'disabled'}));
   const sourceNames=new Set(Object.values(systemFieldMap[kind]));
   componentResults.push({route,width:w,status:pixels.status==='IDENTICAL'?'COMPONENT_MATCH':'DIFFERENT',pixels,fields,source:original.source,actualLayout,additionalActual:actualLayout.fields.filter(e=>!sourceNames.has(e.name)),notes:'Original combined system view and real separate branded authentication panels; no normalization or suppression of pixel differences.'});
   console.log('SYSTEM FIELD COMPARISON '+JSON.stringify({route,width:w,pixels,fields,additionalActual:actualLayout.fields.filter(e=>!sourceNames.has(e.name))}));
 };
 if(approvedMobileHeadings.length!==41)structuralGeometry.failures.push({route:'mobile-heading-coverage',width:390,count:approvedMobileHeadings.length});
 // Preserve the unmodified route and screenshot verdicts. Separately expose
 // comparisons with identical records and detect missing or duplicate lists.
 const expectedLists='session-types topics landingpages profiles modules sessions my-sessions bookings questions contacts reminders users activities integrations hours absences my-hours my-absences organization-calendar reports/sessions reports/participants theme-designer branding'.split(' ');
 for(const width of [390,1920]){
   const sample=listColumnAudit.filter(row=>row.width===width);
   for(const route of expectedLists){
     const rows=sample.filter(row=>row.route===route);
     if(rows.length!==1||!Number.isFinite(rows[0].maxWidthDifference))
       structuralGeometry.failures.push({route,width,component:'list-column-coverage',rows});
   }
   console.log('LIST COLUMN COVERAGE '+JSON.stringify({width,count:sample.length,
     withinLayoutUnit:sample.filter(x=>x.maxWidthDifference!==null&&x.maxWidthDifference<=1/64).length,
     different:sample.filter(x=>x.maxWidthDifference>1/64).map(x=>x.route)}));
 }
 // Supplemental counts never change the original screenshot or release verdict.
 for(const width of [390,1920]){
   const rows=listRowAudit.filter(x=>x.width===width);
   const missing=expectedLists.filter(k=>rows.filter(x=>x.route===k).length!==1);
   if(missing.length)structuralGeometry.failures.push({route:'body-row-coverage',width,missing});
   console.log('LIST ROW COVERAGE '+JSON.stringify({width,lists:rows.length,
     referenceRows:rows.reduce((n,x)=>n+x.referenceCount,0),actualRows:rows.reduce((n,x)=>n+x.actualCount,0),
     changed:rows.filter(x=>x.changedRows.length).map(x=>[x.route,x.changedRows.length,x.changedRows[0]])}));
 }
 const mobileResidualAudit=approvedMobileHeadings.map(({route,residual,pixels})=>({
   route,remainingGeometry:residual.length,changedPixels:pixels.changed,
   attributes:[...new Set(residual.map(([component,attribute])=>component+'.'+attribute))]
 }));
 console.log('MOBILE RESIDUAL SUMMARY '+JSON.stringify({count:mobileResidualAudit.length,
   geometryMatched:mobileResidualAudit.filter(r=>!r.remainingGeometry).map(r=>r.route),
   pixelMatched:mobileResidualAudit.filter(r=>r.changedPixels===0).map(r=>r.route)}));
 // Group raw measurements for triage only. Never exclude differences from the gate.
 const routeBreakdown={};
 for(const {route,width,differences} of results){
   if(!differences?.length)continue;
   const rest=differences.filter(d=>d.attribute!=='top');
   const offsets=differences.map(d=>d.reference-d.actual);
   let group='other';
   if(!rest.length&&width===390&&Math.max(...offsets)-Math.min(...offsets)<=1)group='mobileOffset';
   else if(rest.length&&rest.every(d=>['table','tableHeader'].includes(d.component)&&d.attribute==='width'))group='tableWidthAndOffsets';
   else if(rest.length&&rest.every(d=>['table','tableHeader','panel'].includes(d.component)&&['height','width'].includes(d.attribute)))group='panelTableSizeAndOffsets';
   (routeBreakdown[group]??=[]).push({route,width});
 }
 console.log('ROUTE DIFFERENCE BREAKDOWN '+JSON.stringify(routeBreakdown));
 const report={routeBreakdown,mobileResidualAudit,listRowAudit,listColumnAudit,approvedMobileHeadings,browser:browser.browserType().name(),commit:process.env.GITHUB_SHA||null,source:'R08.61 original reference SHA256 8776f317fa9253234c4ce0379bec3dcabd030393ea2093cc58ffbefd2589f74a; original bytes restored and SHA256 verified; demo-only banner excluded from production comparison; seed data differs',sourceSHA256,sharedGeometry,recordGeometry,recordLayouts,structuralGeometry,semanticActions,exactPixelEquivalence:'NOT CERTIFIED',counts,unmappedReference:['system-views'],newActual:['privacy','individual booking confirmation and management','newer admin editors and integration dialogs'],accountMapping,unmappedDialogs:[...(accountMapping.length===4?[]:['personal profile and password dialogs']),'other confirmations',...['color-picker','date-picker','contact-preview'].filter(id=>dialogs.filter(d=>d.route===id&&d.status!=='NOT_COMPARABLE').length!==2)],dialogs,results,componentResults};
 const allVisualCases=[...results,...dialogs,...componentResults];
 report.exactPixelEquivalence=allVisualCases.length>0&&allVisualCases.every(c=>c.status==='COMPONENT_MATCH'&&c.pixels?.status==='IDENTICAL')&&['unmappedReference','newActual','unmappedDialogs'].every(key=>report[key].length===0)?'CERTIFIED':'NOT CERTIFIED';
 await fs.writeFile(out+'/comparison.json',JSON.stringify(report,null,2));await fs.unlink(file);
 for(const d of dialogs.filter(d=>d.status==='DIFFERENT'))console.log('DIALOG GEOMETRY '+JSON.stringify({route:d.route,width:d.width,differences:d.differences}));
 // Compact field-level evidence suitable for the GitHub log as well as the
 // complete raw comparison.json. Relative coordinates make the common fields
 // comparable even when required additional controls change dialog height.
 for(const d of dialogs.filter(d=>/^(absence-|plan-|booking-new|booking-edit|holiday-new|special-period-new|school-period-new|contact-new)/.test(d.route)&&d.referenceLayout?.fields&&d.actualLayout?.fields)){
   const compact=layout=>({fields:layout.fields.map(e=>[e.label,e.name,e.control.x,e.control.y,e.control.w,e.control.h,e.control.font,e.control.radius]),buttons:layout.buttons.map(e=>[e.label,e.x,e.y,e.w,e.h,e.font,e.weight,e.padding,e.border])});
   if(d.width===390){
     const close=layout=>layout.buttons.find(button=>button.label==='×');
     const expected=close(d.referenceLayout),actualClose=close(d.actualLayout);
     const issues=['x','y','w','h'].filter(k=>!Number.isFinite(expected?.[k])||!Number.isFinite(actualClose?.[k])||Math.abs(expected[k]-actualClose[k])>0.1);
     if(issues.length)structuralGeometry.failures.push({route:d.route,width:d.width,component:'mobile-close-action',issues,expected,actualClose});
   }
   if(d.route==='plan-existing'||d.route==='plan-new'){
     for(const label of ['Abbrechen','Speichern']){
       const expected=d.referenceLayout.buttons.find(b=>b.label===label);
       const current=d.actualLayout.buttons.find(b=>b.label===label);
       const issues=['x','y','w','h'].filter(k=>!Number.isFinite(expected?.[k])||!Number.isFinite(current?.[k])||Math.abs(expected[k]-current[k])>0.1);
       if(issues.length)structuralGeometry.failures.push({route:d.route,width:d.width,component:'planning-footer',label,issues,expected,current});
     }
   }
   console.log('DIALOG FIELD LAYOUT '+JSON.stringify({route:d.route,width:d.width,reference:compact(d.referenceLayout),actual:compact(d.actualLayout)}));
 }
 for(const c of componentResults.filter(c=>/^worktime-|^personal-appearance-|^same-data-palette-/.test(c.route)))console.log('COMPONENT GEOMETRY '+JSON.stringify({route:c.route,pixels:c.pixels,source:c.source,target:c.target}));
 for(const c of componentResults.filter(c=>/^same-data-table-/.test(c.route))){
   const differences=c.differences?.filter(d=>['x','y','w','h','fontSize','fontWeight','padding','margin','gap','gridTemplateColumns','color','backgroundColor'].includes(d.attribute))??[];
   if(/^same-data-table-390-(records|wide)$/.test(c.route)){
     const offsets=differences.filter(d=>['actions','edit','delete'].includes(d.component)&&['x','y','w','h'].includes(d.attribute));
     if(offsets.length)structuralGeometry.failures.push({route:c.route,width:390,component:'mobile-table-actions',differences:offsets});
   }
   console.log('TABLE GEOMETRY '+JSON.stringify({route:c.route,pixels:c.pixels,normalizedPixels:c.normalizedPixels,differenceCount:differences.length,differences:differences.slice(0,24)}));
 }
 // Review thumbnails are additional diagnostic images, not pixel acceptance.
 // Keep the original raw PNGs untouched in the private CI artifact. The small
 // side-by-side images make actual visual inspection possible even when the
 // local development executor is disconnected.
 for(const group of [
   {name:'core-desktop',ids:['1920-dashboard','1920-landingpages','1920-profiles'],width:768,height:432},
   {name:'core-mobile',ids:['390-landingpages','390-profiles'],width:390,height:844},
   {name:'plan-desktop',ids:['1920-dialog-plan-new','1920-reports'],width:768,height:432},
   {name:'settings-desktop',ids:['1920-settings','1920-branding'],width:640,height:360},
   {name:'administration-desktop',ids:['1920-users','1920-modules'],width:640,height:360},
   {name:'calendar-desktop',ids:['1920-calendar','1920-bookings'],width:640,height:360},
   {name:'editors-desktop',ids:['1920-profiles-1','1920-theme-designer-offer-1'],width:640,height:360},
   {name:'integrations-desktop',ids:['1920-integrations','1920-organization-calendar'],width:640,height:360},
   {name:'public-desktop',ids:['1920-landing-preview-1-original','1920-landing-preview-1-public'],width:640,height:360}
 ]){
   try{
     const sheet=new PNG({width:group.width*2,height:(group.height+5)*group.ids.length});
     sheet.data.fill(255);
     for(let row=0;row<group.ids.length;row++)for(let col=0;col<2;col++){
       const image=PNG.sync.read(await fs.readFile(out+'/'+group.ids[row]+'-'+(col?'actual':'reference')+'.png'));
       const scale=Math.min(group.width/image.width,group.height/image.height);
       const width=Math.floor(image.width*scale),height=Math.floor(image.height*scale);
       const dx=col*group.width,dy=row*(group.height+5);
       // Area average, not an alteration to the production screenshots.
       for(let y=0;y<height;y++)for(let x=0;x<width;x++){
         const l=Math.floor(x/scale),r=Math.min(image.width,Math.max(l+1,Math.ceil((x+1)/scale)));
         const t=Math.floor(y/scale),b=Math.min(image.height,Math.max(t+1,Math.ceil((y+1)/scale)));
         const sum=[0,0,0,0];let n=0;
         for(let yy=t;yy<b;yy++)for(let xx=l;xx<r;xx++){const i=(yy*image.width+xx)*4;for(let c=0;c<4;c++)sum[c]+=image.data[i+c];n++;}
         const k=((dy+y)*sheet.width+dx+x)*4;for(let c=0;c<4;c++)sheet.data[k+c]=Math.round(sum[c]/n);
       }
     }
     const raw=PNG.sync.write(sheet);
     await fs.writeFile(out+'/review-'+group.name+'.png',raw);
     // Bounded output, chromium only; the saved images exist for both engines.
     if(process.env.QA_EMIT_REVIEW_SHEETS==='1'&&process.env.QA_BROWSER!=='firefox'&&!['core-desktop','core-mobile','plan-desktop'].includes(group.name)){
       const b64=raw.toString('base64'),chunks=b64.match(/.{1,7000}/g);
       for(let n=0;n<chunks.length;n++)console.log('VISUAL_REVIEW '+group.name+' '+n+'/'+chunks.length+' '+chunks[n]);
     }
   }catch(error){console.log('VISUAL_REVIEW ERROR '+group.name+' '+error.message);}
 }
 // Login/recovery are independent production views, not screens in the
 // reference workflow HTML. Capture genuine browser views for comparison
 // with the user-supplied NewsRadar branding screenshot; no fabricated pair.
 const guest=await browser.newPage({viewport:{width:1920,height:1080},colorScheme:'light'});
 try{
   for(const kind of ['login','recovery'])for(const [w,h] of [[1920,1080],[768,1024],[390,844],[320,700]]){
     await guest.setViewportSize({width:w,height:h});await guest.goto(base+(kind==='recovery'?'?recover=1':''));
     await guest.locator('.auth-card').waitFor();await guest.evaluate(()=>document.fonts.ready);
     const mode=()=>guest.evaluate(()=>document.documentElement.dataset.theme==='dark'||(document.documentElement.dataset.theme==='system'&&matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light');
     for(const theme of ['light','dark']){
       if(await mode()!==theme)await guest.locator('.auth-theme-toggle').click();
       assert.equal(await mode(),theme,'Authentication theme toggle did not switch');
       const measured=await guest.evaluate(()=>{
         const rect=e=>{const r=e.getBoundingClientRect();return {x:r.x,y:r.y,width:r.width,height:r.height,right:r.right,bottom:r.bottom};};
         const card=document.querySelector('.auth-card'),brand=document.querySelector('.auth-brand'),logo=document.querySelector('.auth-logo'),headline=document.querySelector('.auth-headline'),form=card.querySelector('form'),inputs=[...form.querySelectorAll('input:not([type=hidden])')],button=form.querySelector('.actions button');
         return {viewport:innerWidth,overflow:document.documentElement.scrollWidth>innerWidth+2,card:rect(card),brand:rect(brand),logo:logo?{...rect(logo),loaded:logo.complete&&logo.naturalWidth>0}:null,headline:getComputedStyle(headline).color,background:getComputedStyle(card).backgroundColor,inputs:inputs.map(rect),button:button?rect(button):null,buttonInk:button?getComputedStyle(button).color:null,buttonBackground:button?getComputedStyle(button).backgroundColor:null};
       });
       const route='auth-'+kind+'-'+theme;
       structuralGeometry.cases.push({route,width:w,production:measured});
       const {card,brand,logo,inputs,button}=measured;
       if(measured.overflow||!logo?.loaded||measured.headline!=='rgb(255, 255, 255)'||!button||inputs.some(r=>r.width<200||Math.abs(r.x-button.x)>1||Math.abs(r.width-button.width)>1)||card.right>w+1||(w===1920?brand.right>card.x:brand.bottom>card.y))structuralGeometry.failures.push({route,width:w,production:measured});
       console.log('AUTH LAYOUT '+JSON.stringify({route,width:w,production:measured}));
       if(kind==='login'&&theme==='light')await compareSystemPanel(guest,'login',w);
       const label=kind+(theme==='dark'?'-dark':'');
       const raw=await guest.screenshot({path:out+'/review-auth-'+label+'-'+w+'-actual.png',animations:'disabled'});
       if(process.env.QA_EMIT_REVIEW_SHEETS==='1'&&process.env.QA_BROWSER!=='firefox'&&(w===1920||w===390)){
         const src=PNG.sync.read(raw),factor=w===1920?3:1,scaled=new PNG({width:Math.floor(src.width/factor),height:Math.floor(src.height/factor)});
         for(let y=0;y<scaled.height;y++)for(let x=0;x<scaled.width;x++){
           const sum=[0,0,0,0];for(let dy=0;dy<factor;dy++)for(let dx=0;dx<factor;dx++){const i=((y*factor+dy)*src.width+x*factor+dx)*4;for(let c=0;c<4;c++)sum[c]+=src.data[i+c];}
           const i=(y*scaled.width+x)*4;for(let c=0;c<4;c++)scaled.data[i+c]=Math.round(sum[c]/(factor*factor));
         }
         const b64=PNG.sync.write(scaled).toString('base64'),chunks=b64.match(/.{1,7000}/g);
         for(let n=0;n<chunks.length;n++)console.log('VISUAL_REVIEW auth-'+label+'-'+w+' '+n+'/'+chunks.length+' '+chunks[n]);
       }
     }
   }
 }finally{await guest.close();}
 // The two master audit scope controls are functional read-only filters.
 const auditPage=await browser.newPage({viewport:{width:1920,height:1080}});
 try{
   // Copy the authenticated fixture session, not any production credential.
   await auditPage.context().addCookies(await actual.context().cookies());
   await auditPage.goto(base+'?page=audit&scope=all');
   const allButton=auditPage.getByRole('link',{name:'Alle Aktivitäten',exact:true});
   const mineButton=auditPage.getByRole('link',{name:'Meine Aktivitäten',exact:true});
   assert.equal(await allButton.getAttribute('aria-current'),'page');
   const emails=()=>auditPage.locator('table tbody tr td:nth-child(2)').allTextContents();
   const all=await emails();
   assert.ok(all.length>0,'Audit fixture has no events');
   await mineButton.click();await auditPage.waitForURL('**scope=mine');
   assert.equal(await mineButton.getAttribute('aria-current'),'page');
   const own=await emails();
   assert.ok(own.length>0&&new Set(own).size===1&&own[0]!=='Öffentlich/System'&&all.includes(own[0]),'Own activity scope did not restrict actor');
   await allButton.click();await auditPage.waitForURL('**scope=all');
   assert.deepEqual(await emails(),all,'All activity scope did not restore the full table');
   const eventFilter=auditPage.locator('select[name="quick[2]"]');
   const eventCode=(await auditPage.locator('table tbody tr td:nth-child(3)').first().innerText()).trim();
   assert.ok(eventCode);
   await eventFilter.selectOption(eventCode);
   await Promise.all([auditPage.waitForURL(u=>u.searchParams.get('quick[2]')===eventCode),auditPage.getByRole('button',{name:'Filtern',exact:true}).click()]);
   assert.equal(await eventFilter.inputValue(),eventCode);
   assert.deepEqual([...new Set((await auditPage.locator('table tbody tr td:nth-child(3)').allTextContents()).map(x=>x.trim()))],[eventCode]);
   console.log('PASS audit activity scope links and actor filtering');
 }finally{await auditPage.close();}
 // Fresh installation is a separate, non-production instance. Exercise its
 // actual PHP GET and failed POST without access to the running fixture DB.
 const installRoot=await fs.mkdtemp('/tmp/sm-install-layout-');
 let installerServer,installerGuest;
 try{
   await fs.cp(path.resolve(__dirname,'../app'),path.join(installRoot,'app'),{recursive:true});
   await fs.cp(path.resolve(__dirname,'../public'),path.join(installRoot,'public'),{recursive:true});
   await fs.mkdir(path.join(installRoot,'private'),{mode:0o700});
   await fs.writeFile(path.join(installRoot,'private','setup.key'),'temporary-test-key-not-a-real-secret-'+crypto.randomBytes(16).toString('hex'),{mode:0o600});
   installerServer=require('node:child_process').spawn('php',['-S','127.0.0.1:8766','-t',path.join(installRoot,'public')],{env:{...process.env,SM_TEST_HTTP:'1'},stdio:'ignore'});
   const url='http://127.0.0.1:8766/';
   installerGuest=await browser.newPage({viewport:{width:1920,height:1080},colorScheme:'light'});
   let response;
   for(let attempt=0;attempt<40;attempt++){
     try{response=await installerGuest.goto(url);break;}catch{await new Promise(resolve=>setTimeout(resolve,200));}
   }
   assert.equal(response?.status(),200,'Fresh webspace installer could not load');
   const expected=['setup_key','db_host','db_port','db_name','db_user','db_password','organization','admin_email','admin_password','confirm_password'];
   const measureInstall=()=>installerGuest.evaluate(()=>{
     const form=document.querySelector('.installation-form'),rect=e=>{const r=e.getBoundingClientRect();return {x:r.x,y:r.y,width:r.width,height:r.height,right:r.right,bottom:r.bottom};};
     const inputs=[...form.querySelectorAll('input:not([type=hidden])')].map(e=>({name:e.name,required:e.required,rect:rect(e)}));
     const overflowElements=[...document.querySelectorAll('body *')].filter(e=>e.getClientRects().length&&e.getBoundingClientRect().right>innerWidth+2).map(e=>({tag:e.tagName,className:String(e.className),right:e.getBoundingClientRect().right,scrollWidth:e.scrollWidth,clientWidth:e.clientWidth}));
     return {theme:document.documentElement.dataset.theme,overflow:document.documentElement.scrollWidth>innerWidth+2,overflowElements,card:rect(document.querySelector('.auth-card')),brand:rect(document.querySelector('.auth-brand')),button:rect(form.querySelector('button[type=submit]')),headline:getComputedStyle(document.querySelector('.auth-headline')).color,inputs};
   });
   for(const [w,h] of [[1920,1080],[1024,768],[768,1024],[390,844],[320,700]]){
     await installerGuest.setViewportSize({width:w,height:h});await installerGuest.locator('.installation-form').waitFor();await installerGuest.evaluate(()=>document.fonts.ready);
     for(const theme of ['light','dark']){
       const effective=()=>installerGuest.evaluate(()=>document.documentElement.dataset.theme==='dark'||(document.documentElement.dataset.theme==='system'&&matchMedia('(prefers-color-scheme:dark)').matches)?'dark':'light');
       if(await effective()!==theme)await installerGuest.locator('.auth-theme-toggle').click();
       assert.equal(await effective(),theme);
       const m=await measureInstall(),route='auth-installation-'+theme;
       structuralGeometry.cases.push({route,width:w,production:m});
       if(m.overflow||m.headline!=='rgb(255, 255, 255)'||m.card.right>w+1||m.inputs.map(x=>x.name).join(',')!==expected.join(',')||m.inputs.some(x=>!x.required||x.rect.height!==44||x.rect.width<100||x.rect.x<m.card.x||x.rect.right>m.card.right)||m.button.right>m.card.right||(w>850?m.brand.right>m.card.x:m.brand.bottom>m.card.y))structuralGeometry.failures.push({route,width:w,production:m});
       console.log('INSTALLATION LAYOUT '+JSON.stringify({route,width:w,production:m}));
       if(theme==='light')await compareSystemPanel(installerGuest,'installation',w);
       await installerGuest.screenshot({path:out+'/review-installation-'+theme+'-'+w+'-actual.png',animations:'disabled',fullPage:true});
     }
   }
   const adminPassword=installerGuest.locator('input[name=admin_password]');
   const passwordAgain=installerGuest.locator('input[name=confirm_password]');
   const databaseHost=installerGuest.locator('input[name=db_host]');
   await databaseHost.fill('database.example.invalid');
   for(const [value,valid] of [['a'.repeat(13),false],['ü'.repeat(7),true],['a'.repeat(72),true],['ä'.repeat(36)+'X',false]]){
     await adminPassword.fill(value);await passwordAgain.fill(value);
     assert.equal(await adminPassword.evaluate(el=>el.validity.valid),valid);
     assert.equal(await installerGuest.locator('[data-password-error]').isVisible(),!valid);
   }
   await adminPassword.fill('installation-password');
   assert.equal(await passwordAgain.evaluate(el=>el.validity.valid),false);
   assert.equal(await databaseHost.inputValue(),'database.example.invalid');
   for(const name of expected){
     if(name==='db_port')continue;
     await installerGuest.locator('[name="'+name+'"]').fill(name==='admin_email'?'qa@example.invalid':name==='setup_key'?'wrong-test-key':name==='admin_password'||name==='confirm_password'?'test-password-not-real':'qa-test');
   }
   const [invalid]=await Promise.all([installerGuest.waitForNavigation(),installerGuest.locator('.installation-form button[type=submit]').click()]);
   assert.equal(invalid.status(),422);
   assert.match(await installerGuest.locator('.auth-card [role=alert]').innerText(),/Installationsschlüssel ungültig/);
   assert.equal(await installerGuest.locator('.installation-form [name=setup_key]').inputValue(),'');
   assert.equal(await installerGuest.locator('.installation-form [name=admin_password]').inputValue(),'');
   await assert.rejects(fs.access(path.join(installRoot,'private','config.json')));
   console.log('PASS invalid installation stays in branded form and creates no configuration');
 }finally{
   if(installerGuest)await installerGuest.close();
   if(installerServer)installerServer.kill();
   await fs.rm(installRoot,{recursive:true,force:true});
 }
 // Persist the authentication geometry checks in the same evidence report.
 const completedVisualCases=[...results,...dialogs,...componentResults];
 report.exactPixelEquivalence=completedVisualCases.length>0&&completedVisualCases.every(c=>c.status==='COMPONENT_MATCH'&&c.pixels?.status==='IDENTICAL')&&['unmappedReference','newActual','unmappedDialogs'].every(key=>report[key].length===0)?'CERTIFIED':'NOT CERTIFIED';
 await fs.writeFile(out+'/comparison.json',JSON.stringify(report,null,2));
 require('node:child_process').execFileSync('python3',['-B','tests/check_release_coverage.py',out+'/comparison.json'],{stdio:'inherit'});
 // Aggregate genuine per-route computed-style deltas so remote CI logs remain actionable.
 const routeDeltas=new Map();
 for(const result of results)for(const d of result.differences??[]){
   const key=JSON.stringify([result.width,d.component,d.attribute??'missing',d.reference??null,d.actual??null,d.missing??null]);
   if(!routeDeltas.has(key))routeDeltas.set(key,[]);
   routeDeltas.get(key).push(result.route);
 }
 const ranked=[...routeDeltas.entries()].map(([key,routes])=>({delta:JSON.parse(key),count:routes.length,routes})).sort((a,b)=>b.count-a.count);
 for(const item of ranked)console.log('ROUTE DELTA '+JSON.stringify(item));
 // Publish complete counts before per-table diagnostics, so a failing
 // geometry gate cannot hide its decision behind megabytes of row data.
 console.log('REFERENCE COMPARISON '+JSON.stringify(counts));
 // Full, untouched route comparisons are retained in the artifact. Expose
 // the actual pixel metrics per route rather than only aggregate counts.
 // This allows selecting the worst remaining desktop screen from measured
 // results, not assumptions about which component still differs.
 const rawRanking=results.map(({route,width,status,pixels,error,differences})=>({route,width,status,pixels,error,geometryDifferences:differences?.length??null}));
 for(const entry of rawRanking)console.log('ROUTE PIXELS '+JSON.stringify(entry));
 console.log('REFERENCE GEOMETRY FAILURES '+JSON.stringify({structural:structuralGeometry.failures.length,record:recordGeometry.failures.length,shared:sharedGeometry.failures.length}));
 // Expose all failures in remote logs as well as the unabridged artifact.
 for(const [kind,geometry] of Object.entries({structural:structuralGeometry,record:recordGeometry,shared:sharedGeometry})){
   for(const failure of geometry.failures)console.log('REFERENCE GEOMETRY FAILURE '+kind+' '+JSON.stringify(failure));
 }

 console.log('REFERENCE COMPONENTS '+JSON.stringify(componentResults.map(({route,status,pixels,error})=>({route,status,pixels,error}))));
 console.log('REFERENCE DIALOGS '+JSON.stringify(dialogs.map(({route,width,status})=>({route,width,status}))));
 if(process.env.QA_BROWSER!=='firefox'){
   const worst=rawRanking.filter(x=>x.width===1920&&!x.route.endsWith('/original')&&!x.route.endsWith('/public')&&Number.isFinite(x.pixels?.meanAbsoluteChannelDifference)).sort((a,b)=>b.pixels.meanAbsoluteChannelDifference-a.pixels.meanAbsoluteChannelDifference)[0];
   if(worst){
     const id=worst.width+'-'+worst.route.replaceAll('/','-');
     console.log('RAW REVIEW TARGET '+JSON.stringify(worst));
     visualReview('raw-worst-desktop-'+id,await fs.readFile(out+'/'+id+'-reference.png'),await fs.readFile(out+'/'+id+'-actual.png'));
     // The raw viewport pairs for all routes are retained in the artifact.
     // Additional log images are opt-in so the default remote log does not
     // exceed the connector's output limit before reporting failed assertions.
     if(process.env.QA_VERBOSE_REFERENCE==='1'){
       for(const route of ['1920-branding','1920-settings','1920-calendar','1920-theme-designer-offer-1','1920-landingpages-1','1920-dashboard','1920-reports','1920-configuration','1920-mail','390-branding','390-organization-calendar']){
         if(route===id)continue;
         visualReview('raw-review-'+route,await fs.readFile(out+'/'+route+'-reference.png'),await fs.readFile(out+'/'+route+'-actual.png'));
       }
     }

   }
 }

 for(const c of headerComponents){
   // Complete paired measurements and raw PNGs are always persisted in
   // comparison.json/the artifact. Expose a bounded actionable sample of
   // distinct geometry/style deltas in the default CI log as well.
   if(process.env.QA_VERBOSE_REFERENCE==='1'||!Array.isArray(c.source)||!Array.isArray(c.target)){
     console.log('SAME DATA HEADER '+JSON.stringify(c));continue;
   }
   const diffs=[],geometryKeys=['x','y','w','h'],styleKeys=['tag','label','font','weight','padding','radius','color','bg','letterSpacing'];
   for(let i=0;i<Math.min(c.source.length,c.target.length);i++){
     const a=c.source[i],b=c.target[i],delta={};
     for(const key of geometryKeys)if(typeof a[key]==='number'&&typeof b[key]==='number'&&Math.abs(a[key]-b[key])>0.25)delta[key]=[a[key],b[key]];
     for(const key of styleKeys)if(a[key]!==b[key])delta[key]=[a[key],b[key]];
     if(Object.keys(delta).length)diffs.push({index:i,label:a.label,delta});
   }
   console.log('SAME DATA DELTAS '+JSON.stringify({route:c.route,width:c.width,status:c.status,pixels:c.pixels,sourceCount:c.source.length,targetCount:c.target.length,deltaCount:diffs.length,first:diffs.slice(0,12),evidence:'comparison.json contains all coordinates and computed styles'}));
 }
 for(const r of semanticActions)console.log('MATCHED HEADER ACTIONS '+JSON.stringify(r));
 console.log('PASS privacy rule editor persisted value; default restored');await browser.close();
 if(!results.some(r=>r.status!=='NOT_COMPARABLE'))throw Error('No reference comparison executed');
 assert.equal(structuralGeometry.failures.length,0,'Reference structural geometry: '+JSON.stringify({count:structuralGeometry.failures.length,first:structuralGeometry.failures.slice(0,5),evidence:'comparison.json'}));
 assert.equal(recordGeometry.failures.length,0,'Record reference control geometry: '+JSON.stringify({count:recordGeometry.failures.length,first:recordGeometry.failures.slice(0,5),evidence:'comparison.json'}));
 assert.equal(sharedGeometry.failures.length,0,'Shared reference control geometry: '+JSON.stringify({count:sharedGeometry.failures.length,first:sharedGeometry.failures.slice(0,5),evidence:'comparison.json'}));
})().catch(err=>{console.error(err);process.exit(1)});
