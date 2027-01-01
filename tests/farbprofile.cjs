const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),path=require('node:path');
const src=fs.readFileSync(path.join(__dirname,'../public/assets/portal.js'),'utf8');
const sandbox={document:{querySelectorAll:()=>[],querySelector:()=>null,getElementById:()=>null,addEventListener:()=>{},body:{}},window:{addEventListener:()=>{}},MutationObserver:class{observe(){}},location:{hash:''},setTimeout:()=>{},console,TextEncoder};
vm.createContext(sandbox);vm.runInContext(src,sandbox);
function el(props={}){return{handlers:{},attrs:{},style:{setProperty(k,v){this[k]=v}},hidden:false,addEventListener(k,f){this.handlers[k]=f},setAttribute(k,v){this.attrs[k]=v},async fire(k,e={}){return this.handlers[k]?.(e)},...props}}
const keys=['primary','accent','link','nav_bg','nav_text','nav_active_bg','nav_active_text','button_primary_bg','button_primary_text','button_primary_hover','button_secondary_bg','button_secondary_text','button_secondary_border','heading','text','text_secondary','surface_page','surface_card','surface_raised','border','focus'];
const fields={portal_palette:el({value:'legacy',type:'hidden'}),portal_font_family:el({value:'Arial',tagName:'SELECT',options:[{value:'Arial'}]}),portal_font_size:el({value:'14',type:'number',min:'12',max:'20'}),portal_heading_size:el({value:'24',type:'number',min:'18',max:'40'}),theme:el({value:'system',tagName:'SELECT',options:[{value:'system'},{value:'dark'}]}),density:el({value:'comfortable',tagName:'SELECT',options:[{value:'comfortable'}]})};
const colors=[];for(const m of ['light','dark'])for(const k of keys){const name='portal_'+m+'_'+k,output={textContent:''},i=el({name,type:'color',value:m==='light'?'#ffffff':'#000000',closest:()=>({querySelector:()=>output}),output});fields[name]=i;colors.push(i)}
const swatches=()=>[el(),el(),el()];
const a=el({dataset:{profilePreset:JSON.stringify({portal_palette:'custom',theme:'dark',portal_font_size:'16',...Object.fromEntries(colors.map(i=>[i.name,'#123456']))})},querySelectorAll:swatches});
const duplicate=el({dataset:{...a.dataset},querySelectorAll:swatches});
const custom=el({querySelectorAll:swatches}),modes=['light','dark'].map(x=>el({dataset:{paletteMode:x}})),previewModes=['light','dark'].map(x=>el({dataset:{previewMode:x}})),panes=['light','dark'].map(x=>el({dataset:{palettePane:x}})),advanced=[el(),el()],adv=el(),auto=el(),preview=el(),status=el(),result=el(),exp=el(),imp=el();
const single={'[data-profile-custom]':custom,'.branding-live-preview':preview,'[data-palette-advanced]':adv,'[data-palette-contrast]':auto,'.r52-contrast-result':status,'[data-profile-result]':result,'[data-profile-export]':exp,'[data-profile-import]':imp};
const many={'input[type=color]':colors,'[data-profile-preset]':[a,duplicate],'[data-palette-mode]':modes,'[data-preview-mode]':previewModes,'[data-palette-pane]':panes,'[data-advanced-color]':advanced};
const form=el({elements:{...fields,namedItem:k=>fields[k]},querySelector:k=>single[k],querySelectorAll:k=>many[k]||[]});
sandbox.document.querySelectorAll=k=>k==='.portal-profile-form'?[form]:[];
vm.runInContext(src.slice(src.indexOf("document.querySelectorAll('.portal-profile-form').forEach"),src.indexOf("\n\ndocument.querySelectorAll('form')",src.indexOf("document.querySelectorAll('.portal-profile-form').forEach"))),sandbox);
(async()=>{
let n=0;function eq(x,y){assert.equal(x,y);n++}
eq(panes[0].hidden,false);eq(panes[1].hidden,true);eq(advanced[0].hidden,true);
await modes[1].fire('click');eq(panes[0].hidden,true);eq(panes[1].hidden,false);eq(previewModes[0].attrs['aria-pressed'],'true');
await previewModes[1].fire('click');eq(preview.style['--pv-page'],'#000000');eq(modes[1].attrs['aria-pressed'],'true');
await adv.fire('click');eq(advanced[0].hidden,false);eq(adv.attrs['aria-expanded'],'true');
await adv.fire('click');eq(advanced[0].hidden,true);
await a.fire('click');eq(fields.portal_palette.value,'custom');eq(a.attrs['aria-pressed'],'true');eq(custom.attrs['aria-pressed'],'false');eq(preview.style['--pv-page'],'#123456');eq(colors[0].output.textContent,'#123456'.toUpperCase());
eq(duplicate.attrs['aria-pressed'],'false');eq(fields.theme.value,'dark');eq(fields.portal_font_size.value,'16');
await duplicate.fire('click');eq(duplicate.attrs['aria-pressed'],'true');eq(a.attrs['aria-pressed'],'false');
fields.theme.value='system';await fields.theme.fire('change');eq(custom.attrs['aria-pressed'],'true');
await a.fire('click');eq(fields.theme.value,'dark');
fields.portal_dark_nav_bg.value='#abcdef';await fields.portal_dark_nav_bg.fire('input');eq(a.attrs['aria-pressed'],'false');eq(custom.attrs['aria-pressed'],'true');eq(preview.style['--pv-nav'],'#abcdef');
await auto.fire('click');for(const m of ['light','dark'])for(const [a,b] of [['text','surface_card'],['heading','surface_card'],['text_secondary','surface_card'],['link','surface_card'],['nav_text','nav_bg'],['nav_active_text','nav_active_bg'],['button_primary_text','button_primary_bg'],['button_secondary_text','button_secondary_bg']]){assert.ok(vm.runInContext('contrast',sandbox)(fields['portal_'+m+'_'+a].value,fields['portal_'+m+'_'+b].value)>=4.5);n++}
const values=Object.fromEntries(Object.entries(fields).map(([k,v])=>[k,v.value]));values.portal_light_primary='#abcdef';
const file={size:2000,text:async()=>JSON.stringify({format:'sprechstunden-manager/portal-palette/v1',values})};
imp.files=[file];await imp.fire('change',{target:imp});eq(fields.portal_light_primary.value,'#abcdef');assert.match(result.textContent,/Profil geladen/);n++;
values.portal_dark_primary='BAD';imp.files=[file];await imp.fire('change',{target:imp});eq(fields.portal_dark_primary.value,'#123456');assert.match(result.textContent,/Ungültiger Profilwert/);n++;
let resume;
imp.files=[{size:2000,text:()=>new Promise(resolve=>{resume=resolve;})}];
const pending=imp.fire('change',{target:imp});
let blocked=false;
await form.fire('submit',{preventDefault(){blocked=true;},stopImmediatePropagation(){}});
eq(blocked,true);
await form.fire('input',{target:fields.portal_light_primary});
resume('invalid stale data');
await pending;
assert.match(result.textContent,/Import abgebrochen/);n++;
console.log('PASS '+n+' Farbprofil-Logikprüfungen (Testdoubles, kein Browser)');
})().catch(err=>{console.error(err);process.exit(1)});
