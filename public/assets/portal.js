'use strict';
function luminance(color){
  const rgb=color.slice(1).match(/../g).map(c=>{const x=parseInt(c,16)/255;return x<=.04045?x/12.92:((x+.055)/1.055)**2.4;});
  return rgb[0]*.2126+rgb[1]*.7152+rgb[2]*.0722;
}
function contrast(a,b){const x=luminance(a),y=luminance(b);return (Math.max(x,y)+.05)/(Math.min(x,y)+.05);}
function heroColor(primary){
  if(contrast(primary,'#ffffff')>=4.5)return primary;
  for(let n=9;n>=0;n--){const ratio=n/10;const hex='#'+[1,3,5].map(i=>Math.round(parseInt(primary.slice(i,i+2),16)*ratio+parseInt('#081b3e'.slice(i,i+2),16)*(1-ratio)).toString(16).padStart(2,'0')).join('');if(contrast(hex,'#ffffff')>=4.5)return hex;}
  return '#081b3e';
}
function readable(bg,preferred){return contrast(bg,preferred)>=4.5?preferred:contrast(bg,'#000000')>=contrast(bg,'#ffffff')?'#000000':'#ffffff';}
const editor=document.getElementById('theme-editor');
const preview=document.getElementById('theme-preview');
if(editor&&preview){
  const mode=document.getElementById('theme-preview-mode'),width=document.getElementById('theme-preview-width'),frame=document.getElementById('theme-preview-frame');
  document.getElementById('theme-preview-dialog')?.addEventListener('click',()=>{const dialog=frame.contentDocument?.getElementById('theme-contact-preview');if(dialog){if(dialog.open)dialog.close();else dialog.showModal();}});
  const fonts={system:'Inter, Segoe UI, Arial, sans-serif',humanist:'Segoe UI, Calibri, Arial, sans-serif',geometric:'Arial, Helvetica, sans-serif',serif:'Georgia, Times New Roman, serif',corporate:'SMCorporate, Inter, Segoe UI, Arial, sans-serif'};
  const get=key=>editor.elements.namedItem(key)?.value||'';
  const color=key=>/^#[a-f0-9]{6}$/i.test(get(key))?get(key):'#ffffff';
  const layout=()=>{
    const virtualWidth=width.value==='mobile'?390:1366;
    preview.dataset.width=width.value;
    const scale=Math.min(1,preview.clientWidth/virtualWidth);
    frame.style.width=virtualWidth+'px';frame.style.height='1450px';
    frame.style.transform='scale('+scale+')';preview.style.height=Math.round(1450*scale)+'px';
  };
  const render=()=>{
    const m=mode.value==='dark'?'dark':'light',bg=color(m+'_background'),panel=color(m+'_panel'),text=color(m+'_text'),primary=color('primary_color'),sidebar=color('secondary_color'),button=color('button_color');
    const header=get('header_surface')==='custom'?color('header_color'):get('header_surface')==='panel'?panel:sidebar;
    const footer=get('footer_surface')==='custom'?color('footer_color'):get('footer_surface')==='sidebar'?sidebar:panel;
    const ranges={font_size:[12,26],heading_size:[16,60]};const px=(key,allowed,fallback)=>{const n=Number(get(key));return (ranges[key]?Number.isInteger(n)&&n>=ranges[key][0]&&n<=ranges[key][1]:allowed.includes(get(key)))?get(key)+'px':fallback+'px';};
    const props={'--hero-end':heroColor(primary),'--background':bg,'--panel':panel,'--body-ink':readable(bg,text),'--text':readable(panel,text),'--primary':primary,'--primary-ink':readable(primary,'#ffffff'),'--sidebar':sidebar,'--sidebar-ink':readable(sidebar,'#ffffff'),'--link':readable(panel,primary),'--body-link':readable(bg,primary),'--button-color':button,'--button-ink':readable(button,'#ffffff'),'--header-bg':header,'--header-ink':readable(header,'#ffffff'),'--footer-bg':footer,'--footer-ink':readable(footer,text),'--theme-font':fonts[get('font_family')]||fonts.system,'--base-size':px('font_size',['14','15','16','17','18'],15),'--heading-size':px('heading_size',['24','27','30','34','38'],27),'--corner-radius':px('corner_radius',['0','4','8','12','16','24'],8),'--button-radius':px('button_radius',['0','4','6','8','12','24','999'],6),'--public-width':px('public_width',['640','850','1024','1200'],850),'--muted':readable(panel,m==='dark'?'#b3c2d6':'#52647a'),'--line':readable(panel,m==='dark'?'#304760':'#dce4ef')+'40'};
    const doc=frame.contentDocument,root=doc?.documentElement;
    if(root&&doc.querySelector('.landing-hero')){
      root.dataset.r02Palette=primary==='#014ba4'&&sidebar==='#041b4a'?'original':'custom';root.dataset.theme=m;root.dataset.headerLayout=get('header_layout');root.dataset.footerLayout=get('footer_layout');
      for(const key of ['hero_background','hero_pattern','portrait_background','portrait_pattern','hero_gradient_direction','portrait_gradient_direction','hero_hotspot_palette','portrait_hotspot_palette'])root.setAttribute('data-'+key.replaceAll('_','-'),get(key));
      const layoutKeys=Object.keys(root.dataset).filter(k=>['avatar','nameplate','heroContent','heroHeading','heroEyebrow','heroLead','heroIntro','heroClaim','heroAppointment','heroActions','questionLayout','questionHeading','headerBrand','headerContact','footerText','footerLinks'].some(prefix=>k.startsWith(prefix))).map(k=>k.replace(/[A-Z]/g,c=>'_'+c.toLowerCase()));
      const locked=new Set((root.dataset.userLayoutKeys||'').split(','));
      for(const key of layoutKeys)if(editor.elements.namedItem(key)&&!locked.has(key))root.setAttribute('data-'+key.replaceAll('_','-'),get(key));
      const style=JSON.parse(editor.dataset.landingStyle||'{}');
      const effective={};
      const stored=JSON.parse(root.dataset.landingStyleValues||'{}');
      for(const [k,def] of Object.entries(style.defaults||{})){
        let v=locked.has(k)?(stored[k]??def):get(k);
        if(style.modes.includes(k)){v=['original','custom'].includes(v)?v:def;root.setAttribute('data-'+k.replaceAll('_','-'),v);}
        else if(style.ranges[k]){const n=Number(v),[lo,hi]=style.ranges[k];v=v!==''&&Number.isInteger(n)&&n>=lo&&n<=hi?String(n):def;props['--ls-'+k.replaceAll('_','-')]=k==='avatar_scale'?String(Number(v)/100):v+'px';}
        else {v=/^#[a-f0-9]{6}$/i.test(v)?v:def;props['--ls-'+k.replaceAll('_','-')]=v;}
        effective[k]=v;
      }
      for(const [ink,bg] of Object.entries(style.pairs||{}))props['--ls-'+ink.replaceAll('_','-')]=readable(effective[bg],effective[ink]);
      for(const [bg,ink] of Object.entries(style.hovers||{}))props['--ls-'+bg.replaceAll('_','-')+'-ink']=readable(effective[bg],effective[ink]);

      const note=document.getElementById('layout-override-note');if(note)note.hidden=!root.dataset.userLayoutKeys;
      Object.assign(props,{'--hero-custom-start':heroColor(color('hero_color')),'--hero-custom-end':heroColor(color('hero_end_color')),'--hero-pattern-ink':color('hero_pattern_color'),'--portrait-custom-start':color('portrait_color'),'--portrait-custom-end':color('portrait_end_color'),'--portrait-pattern-ink':color('portrait_pattern_color'),'--portrait-custom-ink':readable(color('portrait_color'),'#0c3265')});
      for(const area of ['hero','portrait']){const raw=Number(get(area+'_pattern_scale'));props['--'+area+'-pattern-scale']=String(Number.isInteger(raw)&&raw>=25&&raw<=400?raw/100:1);}
      for(const [key,value] of Object.entries(props))root.style.setProperty(key,value);
      const logo=doc.querySelector('.brand-logo'),name=doc.querySelector('.public-brand-name');
      if(logo)logo.hidden=get('logo_mode')==='text';if(name)name.hidden=!!logo&&get('logo_mode')==='logo';
      const ht=doc.querySelector('.header-text'),ft=doc.querySelector('.footer-text');
      if(ht)ht.textContent=get('header_text');if(ft)ft.textContent=get('footer_text')||ft.dataset.default;
    }
    for(const input of editor.querySelectorAll('.theme-pattern-scale input[type=range]')){const output=input.parentElement.querySelector('output');if(output)output.value=input.value+' %';}
    preview.style.backgroundColor=bg;layout();
    document.getElementById('theme-contrast-note').textContent=(contrast(bg,text)<4.5||contrast(panel,text)<4.5)?'Die gewählte Textfarbe hat zu wenig Kontrast. Lesbare Textfarbe wird automatisch eingesetzt.':'Textkontrast im gewählten Modus ausreichend. Button-, Link- und Headerfarben werden automatisch kontrastiert.';
  };
  const selectMode=()=>{mode.value=get('theme')==='system'?(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):get('theme');};
  selectMode();editor.addEventListener('input',e=>{if(e.target.name==='theme')selectMode();render();});editor.addEventListener('change',render);
  mode.addEventListener('change',render);width.addEventListener('change',render);frame.addEventListener('load',render);window.addEventListener('resize',layout);render();

}
document.getElementById('nav-toggle')?.addEventListener('click',e=>{const open=document.getElementById('sidebar').classList.toggle('open');e.currentTarget.setAttribute('aria-expanded',String(open));});
document.querySelectorAll('form:has([data-confirm])').forEach(form=>form.addEventListener('submit',e=>{const button=e.submitter||([...form.querySelectorAll('button:not([type=button])')].every(b=>b.hasAttribute('data-confirm'))?form.querySelector('[data-confirm]'):null);if(button?.dataset.confirm&&!window.confirm(button.dataset.confirm))e.preventDefault();}));
document.querySelectorAll('.table-tools').forEach(tools=>{
  const table=tools.nextElementSibling.querySelector('table'),search=tools.querySelector('.table-search'),col=tools.querySelector('.table-column'),value=tools.querySelector('.table-column-value'),counter=tools.querySelector('.table-counter');
  if(!table||!search)return;
  const lower=x=>String(x).toLocaleLowerCase('de');
  const filter=()=>{let n=0;const rows=[...table.tBodies[0].rows];for(const row of rows){const term=lower(search.value),advanced=lower(value?.value||''),cell=col?.value!==''?row.cells[Number(col.value)]?.textContent||'':'';row.hidden=!lower(row.textContent).includes(term)||!!(advanced&&col?.value!==''&&!lower(cell).includes(advanced));if(!row.hidden)n++;}if(counter)counter.textContent=n+' von '+rows.length+' Einträgen';};
  search.addEventListener('input',filter);value?.addEventListener('input',filter);col?.addEventListener('change',filter);
  tools.querySelectorAll('.table-apply').forEach(b=>b.addEventListener('click',filter));tools.querySelector('.table-reset')?.addEventListener('click',()=>{search.value='';if(col)col.value='';if(value)value.value='';filter();});
});
// The portal displays local dates as DD.MM.YYYY; lexical/numeric collation is not chronological.
function sortKey(text){
  const m=text.match(/^(\d{2})\.(\d{2})\.(\d{4})(?: (\d{2}):(\d{2}))?(?:$|\s)/);
  if(m)return m[3]+'-'+m[2]+'-'+m[1]+' '+(m[4]||'00')+':'+(m[5]||'00');
  return text;
}
document.querySelectorAll('th .sort').forEach(button=>button.addEventListener('click',()=>{const th=button.closest('th'),table=th.closest('table'),index=th.cellIndex,asc=th.getAttribute('aria-sort')!=='ascending';for(const h of table.querySelectorAll('th')){h.removeAttribute('aria-sort');h.querySelector('span').textContent='↕';}th.setAttribute('aria-sort',asc?'ascending':'descending');button.querySelector('span').textContent=asc?'↑':'↓';const rows=[...table.tBodies[0].rows];rows.sort((a,b)=>(asc?1:-1)*sortKey(a.cells[index].textContent.trim()).localeCompare(sortKey(b.cells[index].textContent.trim()),'de',{numeric:true}));rows.forEach(r=>table.tBodies[0].append(r));}));
const consentToken=document.querySelector('form input[name="token"]');
if(consentToken&&/^#[a-f0-9]{64}$/.test(location.hash)){
  consentToken.value=location.hash.slice(1);
  history.replaceState(null,'',location.pathname+location.search);
}
document.querySelectorAll('form:not(#reference-question-form):has(input[name="action"][value="public_question"])').forEach(form=>{
  const first=form.querySelector('[data-step="1"]'),second=form.querySelector('[data-step="2"]'),next=form.querySelector('.step-next'),back=form.querySelector('.step-back'),submit=form.querySelector('.actions');
  if(!first||!second||!next||!back||!submit)return;
  const validate=step=>[...step.querySelectorAll('input,select,textarea')].every(el=>el.reportValidity());
  const validateFirst=()=>validate(first);
  // Native implicit submit must not try to focus required fields in a hidden step.
  form.noValidate=true;
  const show=step=>{first.hidden=step!==1;second.hidden=step!==2;submit.hidden=step!==2;};
  next.hidden=false;back.hidden=false;show(1);
  form.addEventListener('reset',()=>show(1));
  next.addEventListener('click',()=>{if(validateFirst()){show(2);second.querySelector('input,select,textarea')?.focus();}});
  back.addEventListener('click',()=>{show(1);first.querySelector('input')?.focus();});
  form.addEventListener('submit',e=>{if(second.hidden){e.preventDefault();if(validateFirst()){show(2);second.querySelector('input,select,textarea')?.focus();}}else if([...first.querySelectorAll('input,select,textarea')].some(el=>!el.checkValidity())){e.preventDefault();show(1);validateFirst();}else if(!validate(second))e.preventDefault();});
});
// Cancel never submits changes; close the row editor after resetting its fields.
document.querySelectorAll('.row-actions form').forEach(form=>form.addEventListener('reset',()=>{form.closest('.row-actions').open=false;}));

// Verified R02 landing: question first, contact modal second; the server remains the source of truth.
const questionForm=document.getElementById('reference-question-form');
if(questionForm){
  const first=questionForm.querySelector('[data-step="1"]'),second=questionForm.querySelector('[data-step="2"]'),next=questionForm.querySelector('.step-next'),back=questionForm.querySelector('.step-back');
  if(typeof HTMLDialogElement!=='undefined'&&typeof HTMLDialogElement.prototype.showModal==='function'){
    const dialog=document.createElement('dialog');dialog.className='contact-dialog';dialog.setAttribute('aria-label','Wie können wir Sie erreichen?');second.before(dialog);dialog.append(second);
    next.hidden=false;back.hidden=false;questionForm.noValidate=true;
    const valid=part=>[...part.querySelectorAll('input,textarea,select')].every(el=>el.reportValidity());
    const open=()=>{if(valid(first)&&!dialog.open)dialog.showModal();};
    next.addEventListener('click',open);back.addEventListener('click',()=>dialog.close());
    questionForm.addEventListener('submit',e=>{if(!dialog.open){e.preventDefault();open();}else if(!valid(second)){e.preventDefault();}else if([...first.querySelectorAll('input,textarea,select')].some(el=>!el.checkValidity())){e.preventDefault();dialog.close();valid(first);}});
  }
}
for(const timer of document.querySelectorAll('.count[data-start][data-end]')){
  const start=Number(timer.dataset.start)*1000,end=Number(timer.dataset.end)*1000;
  let previous=timer.dataset.live==='1'?'live':'before';
  const tick=()=>{
    const now=Date.now(),state=now>=end?'ended':now>=start?'live':'before';
    if(previous!==state&&timer.dataset.preview!=='1'&&(!sessionStorage.getItem('r02-reload-'+start+'-'+state)||Date.now()-Number(sessionStorage.getItem('r02-reload-'+start+'-'+state))>60000)){
      sessionStorage.setItem('r02-reload-'+start+'-'+state,String(Date.now()));location.reload();return;
    }
    previous=state;const label=timer.querySelector('.count-label'),value=timer.querySelector('.count-value'),detail=timer.querySelector('.count-detail');
    if(state==='live'){label.textContent='Jetzt';value.textContent='Live';value.classList.add('live');detail.textContent='Sprechstunde läuft';}
    else if(state==='ended'){label.textContent='Termin';value.textContent='Beendet';value.classList.remove('live');detail.textContent='Sprechstunde beendet';}
    else{const secs=Math.max(0,Math.floor((start-now)/1000)),days=Math.floor(secs/86400),hours=Math.floor(secs%86400/3600),mins=Math.floor(secs%3600/60);label.textContent='Noch';value.textContent=days?days+' T. '+hours+' Std.':hours?hours+' Std. '+mins+' Min.':mins+' Min. '+secs%60+' Sek.';detail.textContent='bis zum Start';}
  };tick();setInterval(tick,1000);
}
document.querySelectorAll('[data-reference-preset]').forEach(button=>button.addEventListener('click',()=>{
  if(!confirm('Originaltexte und Modul-Auswahl R02 in diesen Entwurf übernehmen? Bestehende Eingaben in diesen Feldern werden ersetzt.'))return;
  const form=button.closest('form'),values={
    title:'Offene KI-Sprechstunde',lead:'Sie haben Fragen zu KI? Wir nehmen uns Zeit für Sie.',
    intro:'Stellen Sie Ihre Fragen rund um künstliche Intelligenz – von den ersten Schritten über den Einsatz im Unternehmen bis hin zur Automatisierung von Prozessen. Auch Unsicherheiten und Bedenken haben hier ihren Platz.',
    claim:'Kostenlos, unverbindlich und ohne Anmeldung.',privacy:'https://www.netstyle.de/datenschutzerklaerung/',imprint:'https://www.netstyle.de/impressum/',
    logo_tint:'primary',host_caption:'digital.navigator · netstyle',header_phone:'+49 2732 59 28 0',header_email:'info@netstyle.de',header_site:'https://www.netstyle.de/',
    footer_address:'netstyle Informationstechnik GmbH · Am Bühl 2 · 57223 Kreuztal',question_title:'Haben Sie bereits eine konkrete Frage?',
    question_intro:'Schicken Sie uns Ihr Anliegen gerne vorab. So können wir in der Sprechstunde direkt auf Ihre Fragen eingehen.',question_label:'Was möchten Sie über KI wissen?',join_label:'Zur KI-Sprechstunde',
    section_0:'appointment',section_1:'advisors',section_2:'questions',section_3:'none',section_4:'none',section_5:'none'
  };for(const [k,v] of Object.entries(values)){const input=form.elements.namedItem(k);if(input)input.value=v;}
  const publish=form.elements.namedItem('publish');if(publish)publish.checked=false;
}));

document.querySelector('[data-r02-design]')?.addEventListener('click',()=>{
  for(const [k,v] of Object.entries(JSON.parse(editor?.dataset.landingStyle||'{}').defaults||{})){const f=editor.elements.namedItem(k);if(f)f.value=v;}
  for(const key of ['avatar_position','avatar_vertical','avatar_mobile','nameplate_position','nameplate_vertical','nameplate_area','hero_content_vertical','hero_heading_align','hero_eyebrow_align','hero_lead_align','hero_intro_align','hero_claim_align','hero_appointment_align','hero_actions_align','hero_appointment_position','question_layout','question_heading_align','header_brand_align','header_contact_align','footer_text_align','footer_links_align']){const field=editor?.elements.namedItem(key);if(field)field.value='original';}
  const values={hero_background:'original',hero_pattern:'none',hero_gradient_direction:'original',hero_pattern_scale:'100',hero_hotspot_palette:'original',portrait_background:'original',portrait_pattern:'none',portrait_gradient_direction:'original',portrait_pattern_scale:'100',portrait_hotspot_palette:'original',primary_color:'#014ba4',secondary_color:'#041b4a',button_color:'#014ba4',light_background:'#f5f7fa',light_panel:'#ffffff',light_text:'#081b35',theme:'light',font_family:'humanist',font_size:'16',heading_size:'27',corner_radius:'8',button_radius:'8',public_width:'850',header_layout:'split',header_surface:'panel',logo_mode:'logo',footer_layout:'split',footer_surface:'panel'};
  if(!confirm('Originalfarben R02 in die Bearbeitung laden? Noch nicht speichern.'))return;
  for(const [k,v] of Object.entries(values)){const input=editor.elements.namedItem(k);if(input)input.value=v;}
  editor.dispatchEvent(new Event('input',{bubbles:true}));document.getElementById('theme-preview-mode').value='light';document.getElementById('theme-preview-mode').dispatchEvent(new Event('change'));
});

// Corporate profiles are only loaded into the draft; the original R02 layout is untouched.
document.querySelectorAll('[data-portal-preset]').forEach(button=>button.addEventListener('click',()=>{
  for(const [key,value] of Object.entries(JSON.parse(button.dataset.portalPreset))){const field=editor?.elements.namedItem(key);if(field)field.value=value;}
  editor?.dispatchEvent(new Event('input',{bubbles:true}));
}));
const personalForm=document.querySelector('form:has(input[name=action][value=personal_preferences])');
if(personalForm){
  const root=document.documentElement;const renderPersonal=()=>{const fields=personalForm.elements;const mode=fields.namedItem('mode').value,density=fields.namedItem('density').value;root.dataset.theme=mode==='organization'?root.dataset.companyTheme:mode;root.dataset.personalColors=fields.namedItem('colors').value;root.dataset.density=density==='organization'?root.dataset.companyDensity:density;root.dataset.reducedMotion=fields.namedItem('motion').checked?'1':'0';};
  personalForm.addEventListener('change',renderPersonal);personalForm.addEventListener('reset',()=>queueMicrotask(renderPersonal));
}

// Keep the hexadecimal readout and colour-mode choice synchronized with the actual preview.
if(editor){
  const showColors=()=>editor.querySelectorAll('.color-field').forEach(label=>{const input=label.querySelector('input[type=color]'),out=label.querySelector('output');if(input&&out)out.textContent=input.value.toUpperCase();});
  editor.addEventListener('input',showColors);editor.addEventListener('change',showColors);showColors();
  const selectSurface=(key,surface)=>editor.elements.namedItem(key)?.addEventListener('input',()=>{editor.elements.namedItem(surface).value='custom';editor.dispatchEvent(new Event('input',{bubbles:true}));});
  selectSurface('footer_color','footer_surface');selectSurface('header_color','header_surface');
}

const portalProfile=document.querySelector('.portal-profile-form');
if(portalProfile){
  const readouts=()=>portalProfile.querySelectorAll('.color-field').forEach(l=>{l.querySelector('output').textContent=l.querySelector('input').value.toUpperCase();});
  portalProfile.addEventListener('input',readouts);
  portalProfile.querySelectorAll('[data-profile-preset]').forEach(b=>b.addEventListener('click',()=>{for(const [k,v] of Object.entries(JSON.parse(b.dataset.profilePreset)))if(portalProfile.elements[k])portalProfile.elements[k].value=v;readouts();}));
  portalProfile.querySelectorAll('input[type=color]').forEach(i=>i.addEventListener('input',()=>{portalProfile.elements.portal_palette.value='custom';}));
}
