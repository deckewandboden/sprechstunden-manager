'use strict';
// Let the existing initials show when a private portrait cannot be decoded.
// Capture also covers lazy images and rows added after filtering.
function restorePortraitInitials(image){
  if(!(image instanceof HTMLImageElement))return;
  if(image.matches('.dn-mini-avatar[data-initials] > img'))image.remove();
  if(image.matches('img.account-avatar[data-initials]')){
    const fallback=document.createElement('span');
    fallback.className='avatar account-avatar';
    fallback.setAttribute('aria-hidden','true');
    fallback.textContent=image.dataset.initials;
    image.replaceWith(fallback);
  }
}
document.addEventListener('error',event=>restorePortraitInitials(event.target),true);
for(const image of document.querySelectorAll('.dn-mini-avatar[data-initials] > img,img.account-avatar[data-initials]')){
  if(image.complete&&!image.naturalWidth)restorePortraitInitials(image);
}
// The parent controls the sandboxed preview. Only closing is interactive.
function prepareContactPreview(dialog,trigger){
  const firstLabel=dialog.querySelector('.contact-grid label');
  if(firstLabel){
    firstLabel.tabIndex=-1;
    firstLabel.setAttribute('autofocus','');
  }
  // A modal inside an iframe cannot restore focus to its parent toolbar.
  if(!dialog.dataset.previewFocus){
    dialog.dataset.previewFocus='1';
    dialog.addEventListener('close',()=>{
      if(dialog.open||!trigger?.isConnected||trigger.disabled)return;
      const active=document.activeElement;
      if(active!==dialog.ownerDocument.defaultView?.frameElement&&active!==document.body&&active!==trigger)return;
      trigger.focus({preventScroll:true});
      const box=trigger.getBoundingClientRect();
      const bar=document.querySelector('.workspace .topbar');
      const inset=bar&&['sticky','fixed'].includes(getComputedStyle(bar).position)?bar.getBoundingClientRect().bottom:0;
      if(box.top<inset||box.bottom>innerHeight)trigger.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'});
    });
  }
  for(const button of dialog.querySelectorAll('button')){
    button.hidden=false;
    const cancel=button.matches('button.step-back[type=button]');
    button.disabled=!cancel;
    if(cancel&&!button.dataset.previewClose){
      button.addEventListener('click',event=>{event.preventDefault();dialog.close();});
      button.dataset.previewClose='1';
    }
  }
}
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
  const templateName=editor.elements.namedItem('template_name');
  templateName?.addEventListener('keydown',e=>{
    if(e.key!=='Enter'||e.isComposing)return;
    e.preventDefault();
    const create=document.querySelector('button[form="theme-editor"][value="template_new"]');
    if(create)editor.requestSubmit(create);
  });
  const mode=document.getElementById('theme-preview-mode'),width=document.getElementById('theme-preview-width'),frame=document.getElementById('theme-preview-frame');
  const alignDesignerContact=()=>{
    const dialog=frame.contentDocument?.getElementById('theme-contact-preview');
    if(!dialog?.open||!frame.offsetWidth)return;
    const box=dialog.getBoundingClientRect(),outer=preview.getBoundingClientRect(),inner=frame.getBoundingClientRect();
    const scale=inner.width/frame.offsetWidth;
    const bottom=(dialog.querySelector('button.step-back')?.getBoundingClientRect().bottom??box.bottom)*scale;
    const center=(box.top+box.height/2)*scale;
    if(getComputedStyle(preview).overflowY==='clip'){
      const move=Math.max(inner.top+center-(window.innerHeight+82)/2,inner.top+bottom+12-window.innerHeight);
      window.scrollBy({top:move,behavior:'instant'});
    }else{
      const origin=inner.top-outer.top-preview.clientTop+preview.scrollTop;
      preview.scrollTop=Math.max(0,origin+center-preview.clientHeight/2,origin+bottom+12-preview.clientHeight);
      if(outer.top<0||outer.bottom>window.innerHeight)preview.scrollIntoView({block:'center',behavior:'instant'});
    }
  };
  const designerContact=document.getElementById('theme-preview-dialog');
  const contactStatus=document.getElementById('designer-contact-status');
  const syncContactState=()=>{
    const doc=frame.contentDocument;
    const dialog=doc?.getElementById('theme-contact-preview');
    const hiddenBy=[];
    if(dialog){
      if(doc.documentElement.dataset.messageAlign==='off')hiddenBy.push('„Nachrichtenfeld“');
      if(doc.documentElement.dataset.questionButtonAlign==='off')hiddenBy.push('„Button – Frage versenden“');
    }
    const available=!!dialog&&!hiddenBy.length;
    if(!available&&dialog?.open)dialog.close();
    const blocked=doc?.querySelector('[data-unavailable-section="questions"]');
    const message=available?'':hiddenBy.length?
      'Das Frageformular ist ausgeblendet. Wähle unter '+hiddenBy.join(' und ')+' eine sichtbare Position.':blocked?'Frageformular: '+blocked.textContent:doc?.getElementById('headline')?
      'Der Fragebereich ist ausgeblendet. Unter „Inhalte“ im Abschnitt „Formularzuordnung und öffentliche Module“ kannst du ihn einblenden.':
      'Die Vorschau konnte nicht geladen werden. Bitte lade die Seite erneut.';
    designerContact.disabled=!available;
    if(contactStatus.textContent!==message)contactStatus.textContent=message;
    contactStatus.hidden=available;
  };
  if(frame.contentDocument?.readyState==='complete'&&frame.contentDocument.URL!=='about:blank')syncContactState();
  designerContact.addEventListener('click',()=>{
    const dialog=frame.contentDocument?.getElementById('theme-contact-preview');
    if(!dialog)return;
    if(dialog.open){dialog.close();return;}
    prepareContactPreview(dialog,document.getElementById('theme-preview-dialog'));
    dialog.showModal();
    alignDesignerContact();
  });
  for(const [id,edge] of [['theme-preview-header','top'],['theme-preview-footer','bottom']]){
    document.getElementById(id)?.addEventListener('click',()=>{
      const top=edge==='top';
      if(getComputedStyle(preview).overflowY==='clip'){
        preview.scrollIntoView({block:top?'start':'end',inline:'nearest',behavior:'instant'});
      }else{
        // scrollHeight includes the unscaled iframe, even when its footer is much higher.
        preview.scrollTo({top:top?0:Math.max(0,frame.getBoundingClientRect().height-preview.clientHeight),behavior:'instant'});
      }
    });
  }
  const fonts={system:'Inter, Segoe UI, Arial, sans-serif',humanist:'"Segoe UI", Aptos, Arial, sans-serif',geometric:'Arial, Helvetica, sans-serif',serif:'Georgia, Times New Roman, serif',corporate:'SMCorporate, Inter, Segoe UI, Arial, sans-serif'};
  const get=key=>editor.elements.namedItem(key)?.value||'';
  const color=key=>/^#[a-f0-9]{6}$/i.test(get(key))?get(key):'#ffffff';
  const layout=()=>{
    const virtualWidth=({mobile:390,small:320,tablet:768})[width.value]||1366;
    preview.dataset.width=width.value;
    const scale=Math.min(1,preview.clientWidth/virtualWidth);
    frame.style.width=virtualWidth+'px';frame.style.height='1px';const h=Math.max(360,frame.contentDocument?.documentElement?.scrollHeight||0);frame.style.height=h+'px';
    frame.style.transform='scale('+scale+')';preview.style.height=Math.ceil(h*scale)+'px';
  };
  const render=()=>{
    frame.style.width=(({mobile:390,small:320,tablet:768})[width.value]||1366)+'px';
    const m=mode.value==='dark'?'dark':'light',bg=color(m+'_background'),panel=color(m+'_panel'),text=color(m+'_text'),primary=color('primary_color'),sidebar=color('secondary_color'),button=color('button_color');
    const header=get('header_surface')==='custom'?color('header_color'):get('header_surface')==='panel'?panel:sidebar;
    const footer=get('footer_surface')==='custom'?color('footer_color'):get('footer_surface')==='sidebar'?sidebar:panel;
    const originalPanel=m==='light'&&primary==='#014ba4'&&sidebar==='#041b4a'&&panel==='#ffffff'&&text==='#081b35';
    const originalFooter=originalPanel&&get('footer_surface')==='panel';
    const ranges={font_size:[12,26],heading_size:[16,60]};const px=(key,allowed,fallback)=>{const n=Number(get(key));return (ranges[key]?Number.isInteger(n)&&n>=ranges[key][0]&&n<=ranges[key][1]:allowed.includes(get(key)))?get(key)+'px':fallback+'px';};
    const props={'--hero-end':heroColor(primary),'--background':bg,'--panel':panel,'--body-ink':readable(bg,text),'--text':readable(panel,text),'--primary':primary,'--primary-ink':readable(primary,'#ffffff'),'--sidebar':sidebar,'--sidebar-ink':readable(sidebar,'#ffffff'),'--link':readable(panel,primary),'--body-link':readable(bg,primary),'--button-color':button,'--button-ink':readable(button,'#ffffff'),'--header-bg':header,'--header-ink':readable(header,text),'--footer-bg':footer,'--footer-ink':readable(footer,text), '--contact-title-ink':readable(panel,originalPanel?'#0c3265':text),'--contact-note-ink':readable(panel,originalPanel?'#52647a':text),'--contact-label-ink':readable(panel,originalPanel?'#29425e':text),'--footer-note-ink':readable(footer,originalFooter?'#607186':text),'--footer-link-ink':readable(footer,originalFooter?'#355575':text),'--theme-font':fonts[get('font_family')]||fonts.system,'--base-size':px('font_size',['14','15','16','17','18'],15),'--heading-size':px('heading_size',['24','27','30','34','38'],27),'--corner-radius':px('corner_radius',['0','4','8','12','16','24'],8),'--button-radius':px('button_radius',['0','4','6','8','12','24','999'],6),'--public-width':px('public_width',['640','850','1024','1200'],850),'--muted':readable(panel,m==='dark'?'#b3c2d6':'#52647a'),'--line':readable(panel,m==='dark'?'#304760':'#dce4ef')+'40'};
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
        if(style.choices[k]){v=Object.hasOwn(style.choices[k],v)?v:def;root.setAttribute('data-'+k.replaceAll('_','-'),v);}else if(style.modes.includes(k)){v=['original','custom'].includes(v)?v:def;root.setAttribute('data-'+k.replaceAll('_','-'),v);}
        else if(style.ranges[k]){const n=Number(v),[lo,hi]=style.ranges[k];v=v!==''&&Number.isInteger(n)&&n>=lo&&n<=hi?String(n):def;props['--ls-'+k.replaceAll('_','-')]=k==='avatar_scale'?String(Number(v)/100):v+(Object.hasOwn(style.extended,k)&&k.endsWith('_width')&&k!=='logo_width'?'%':'px');}
        else {v=/^#[a-f0-9]{6}$/i.test(v)?v:def;props['--ls-'+k.replaceAll('_','-')]=v;}
        effective[k]=v;
      }
      root.dataset.adjust=Object.keys(style.extended).filter(k=>effective[k]!==style.extended[k]).join(' ');
      syncContactState();
      for(const [bg,ink] of Object.entries(style.hovers||{}))props['--ls-'+bg.replaceAll('_','-')+'-ink']=readable(effective[bg],effective[ink]);

      const note=document.getElementById('layout-override-note');if(note)note.hidden=!root.dataset.userLayoutKeys;
      Object.assign(props,{'--hero-custom-start':color('hero_color'),'--hero-custom-end':color('hero_end_color'),'--hero-pattern-ink':color('hero_pattern_color'),'--portrait-custom-start':color('portrait_color'),'--portrait-custom-end':color('portrait_end_color'),'--portrait-pattern-ink':color('portrait_pattern_color'),'--portrait-custom-ink':readable(color('portrait_color'),'#0c3265')});
      for(const area of ['hero','portrait']){const raw=Number(get(area+'_pattern_scale'));props['--'+area+'-pattern-scale']=String(Number.isInteger(raw)&&raw>=25&&raw<=400?raw/100:1);}
      for(const [key,value] of Object.entries(props))root.style.setProperty(key,value);
      const logo=doc.querySelector('.brand-logo'),name=doc.querySelector('.public-brand-name');
      if(logo)logo.hidden=get('logo_mode')==='text';if(name)name.hidden=!!logo&&get('logo_mode')==='logo';
      const ht=doc.querySelector('.header-text'),ft=doc.querySelector('.footer-text');
      if(ht)ht.textContent=get('header_text');if(ft)ft.textContent=get('footer_text')||ft.dataset.default;
    }
    for(const input of editor.querySelectorAll('.theme-pattern-scale input[type=range]')){const output=input.parentElement.querySelector('output');if(output)output.value=input.value+' %';}
    // The master preview viewport is a white neutral canvas. The actual
    // landingpage background is applied to the iframe document above.
    preview.style.removeProperty('background-color');layout();
    const contrastNote=document.getElementById('theme-contrast-note');
    const lowContrast=contrast(bg,text)<4.5||contrast(panel,text)<4.5;
    contrastNote.hidden=!lowContrast;
    const warning=lowContrast?'Der Grundtext hat zu wenig Kontrast. Die Vorschau verwendet eine lesbare Textfarbe. Individuelle Bausteinfarben bleiben erhalten.':'';
    if(contrastNote.textContent!==warning)contrastNote.textContent=warning;
  };
  const selectMode=()=>{mode.value=get('theme')==='system'?(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):get('theme');};
  const loader=document.querySelector('#design-template-loader form.inline-select-action');
  if(loader){
    const snapshot=()=>JSON.stringify([...new FormData(editor)]);
    const saved=snapshot();
    loader.addEventListener('submit',event=>{
      if(event.defaultPrevented||saved===snapshot())return;
      event.preventDefault();
      const choice=loader.elements.namedItem('theme_template');
      portalConfirm('Beim Laden gehen deine ungespeicherten Änderungen an diesem Design verloren.','Änderungen verwerfen',()=>{
        HTMLFormElement.prototype.submit.call(loader);
      },event.submitter||choice,choice.selectedOptions[0]?.textContent||'');
    });
  }
  selectMode();editor.addEventListener('input',e=>{if(e.target.name==='theme')selectMode();render();});editor.addEventListener('change',render);
  mode.addEventListener('change',render);const resizeDesigner=()=>{render();alignDesignerContact();};
  width.addEventListener('change',resizeDesigner);frame.addEventListener('load',()=>{
    syncContactState();
    render();
    const doc=frame.contentDocument;
    doc?.fonts?.ready.then(()=>{
      if(frame.isConnected&&frame.contentDocument===doc)layout();
    });
  });window.addEventListener('resize',resizeDesigner);render();

}
{
 const trigger=document.getElementById('nav-toggle'),sidebar=document.getElementById('sidebar');
 const account=document.querySelector('.topbar details.user-menu');
 if(trigger&&sidebar){
  const closeMenu=restore=>{
   sidebar.classList.remove('open');
   trigger.setAttribute('aria-expanded','false');
   if(restore)trigger.focus({preventScroll:true});
  };
  const dismissOutside=event=>{
   if(account?.open&&!account.contains(event.target))account.open=false;
   if(sidebar.classList.contains('open')&&!sidebar.contains(event.target)&&!trigger.contains(event.target))closeMenu(false);
  };
  trigger.addEventListener('click',()=>{
   if(sidebar.classList.contains('open'))return closeMenu(true);
   if(account)account.open=false;
   sidebar.classList.add('open');
   trigger.setAttribute('aria-expanded','true');
   sidebar.querySelector('a[href]')?.focus({preventScroll:true});
  });
  document.addEventListener('keydown',event=>{
   if(event.key!=='Escape'||event.defaultPrevented||event.isComposing||document.querySelector('dialog[open]'))return;
   if(account?.open){
    event.preventDefault();
    account.open=false;
    account.querySelector('summary')?.focus({preventScroll:true});
   }else if(sidebar.classList.contains('open')){
    event.preventDefault();closeMenu(true);
   }
  });
  document.addEventListener('click',dismissOutside);
  document.addEventListener('focusin',dismissOutside);
  window.matchMedia('(max-width:850px)').addEventListener?.('change',event=>{
   closeMenu(event.matches&&sidebar.contains(document.activeElement));
  });
 }
}
const confirmedForms=new WeakSet();
// One confirmation component for all record operations. Names and messages are plain text.
const confirmationRecords={user_active:['Benutzerkonto deaktivieren',''],module_toggle:['Modul deaktivieren',''],type_delete:['Sprechstundentyp löschen','Verknüpfte Landingpages und bestehende Vorgänge verhindern das Löschen.'],topic_delete:['Beratungsthema löschen','Verknüpfte Vorgänge können das Löschen verhindern.'],landing_delete:['Landingpage löschen','Die Landingpage darf nicht veröffentlicht oder mit Sprechstunden verknüpft sein.'],landing_unpublish:['Veröffentlichung zurückziehen','Die Landingpage ist anschließend nicht mehr öffentlich erreichbar.'],profile_state:['Beraterprofil veröffentlichen',''],graph_remove:['Microsoft-Graph-Verbindung löschen',''],graph_unassign:['Postfachzuordnung entfernen',''],session_cancel_occurrence:['Einzeltermin absagen',''],session_cancel:['Sprechstundenserie absagen',''],hours_profile_delete:['Arbeitszeitprofil löschen',''],calendar_period_delete:['Kalendereintrag löschen',''],image_remove:['Bild entfernen',''],module_delete:['Modul löschen',''],user_delete:['Benutzer löschen','Verknüpfte Vorgänge und Administratorrechte werden berücksichtigt.'],advisor_delete:['Berater löschen','Verknüpfte Vorgänge und Administratorrechte werden berücksichtigt.'],session_delete:['Sprechstunde löschen','Bestehende Historie bleibt geschützt.'],session_occurrence_delete:['Einzeltermin löschen','Bestehende Historie bleibt geschützt.'],session_attendance_delete:['Anwesenheitsbericht löschen','Vorhandene Löschsperren werden berücksichtigt.'],profile_delete:['Profil löschen',''],contact_delete:['Kontakt löschen','Verknüpfte Vorgänge und Löschsperren werden berücksichtigt.'],question_delete:['Frage löschen','Bestehende Zustellungshistorie wird berücksichtigt.'],hours_remove:['Arbeitszeit löschen',''],block_remove:['Kalendereintrag löschen',''],subscription_revoke:['Einwilligung widerrufen',''],mail_cancel:['Nachricht verwerfen',''],portal_design_save_delete:['Farbprofil löschen','']};
function portalConfirm(message,actionLabel,onAccept,restoreFocus,record='',action='',blockedReason=''){
 const dialog=document.createElement('dialog');dialog.className='record-confirm-dialog';dialog.setAttribute('aria-labelledby','record-confirm-title');dialog.setAttribute('aria-describedby','record-confirm-message');
 const info=confirmationRecords[action];
 if(action==='topic_delete'&&blockedReason)dialog.classList.add('topic-blocked');
 if(action==='advisor_delete'||action==='user_delete')dialog.classList.add('account-delete');
 dialog.innerHTML='<header><h2 id="record-confirm-title"></h2><button class="confirm-close" type="button" aria-label="Schließen">×</button></header><div class="record-confirm-body"><div class="record-confirm-copy"><p class="record-confirm-name"></p><p id="record-confirm-message"></p></div><footer><button type="button" class="cancel">Abbrechen</button><button type="button" class="danger"></button></footer></div>';
 dialog.querySelector('h2').textContent=action==='profile_state'&&actionLabel==='Zurückziehen'?'Beraterprofil zurückziehen':info?.[0]||'Sicherheitsabfrage';
 const name=dialog.querySelector('.record-confirm-name');name.textContent=record;name.hidden=!record;
 name.id='record-confirm-name';
 if(record&&!blockedReason){
  dialog.setAttribute('aria-describedby','record-confirm-name record-confirm-message');
  // Publication state is already explicit in the heading and action.
  if(['session_occurrence_delete','question_delete','contact_delete','block_remove'].includes(action))dialog.classList.add('compact-record-delete');
  if(action==='profile_state'||action==='landing_unpublish'){
   dialog.classList.add('publication-confirm');
   // Explicitly referenced hidden text is still read by assistive technology.
   dialog.setAttribute('aria-describedby','record-confirm-name');
   dialog.querySelector('#record-confirm-message').hidden=true;
  }
 }
 dialog.querySelector('#record-confirm-message').textContent=info?.[1]&&message==='Wirklich löschen?'?info[1]:message;
 const cancel=dialog.querySelector('.cancel'),accept=dialog.querySelector('.danger');accept.textContent=actionLabel||'Bestätigen';
 // Keep master destructive confirmation red; non-destructive confirmations remain primary.
 dialog.classList.toggle('is-destructive',/^(Löschen|Absagen|Entfernen|Widerrufen|Verwerfen|Zurückziehen|Bild entfernen|Zuordnung entfernen|Schrift entfernen)$/i.test(accept.textContent)||/_(?:delete|remove|cancel)$/.test(action)||action==='session_cancel_occurrence'||((action==='user_active'||action==='module_toggle')&&actionLabel==='Deaktivieren'));
 const finish=()=>{dialog.close();dialog.remove();if(restoreFocus?.isConnected)restoreFocus.focus();};
 cancel.onclick=finish;dialog.querySelector('.confirm-close').onclick=finish;dialog.oncancel=e=>{e.preventDefault();finish();};
 if(blockedReason){
  dialog.classList.add('is-blocked');dialog.classList.remove('is-destructive');
  name.hidden=true;dialog.querySelector('#record-confirm-message').textContent=blockedReason;
  accept.remove();cancel.textContent='Schließen';
 }else accept.onclick=()=>{finish();onAccept();};
 document.body.append(dialog);dialog.showModal();cancel.focus();
}
document.addEventListener('submit',e=>{
 const form=e.target;if(!(form instanceof HTMLFormElement))return;
 if(confirmedForms.has(form)){confirmedForms.delete(form);return;}
 const button=e.submitter||([...form.querySelectorAll('button:not([type=button])')].every(b=>b.hasAttribute('data-confirm'))?form.querySelector('[data-confirm]'):null);
 if(!button?.dataset.confirm)return;
 e.preventDefault();
 const row=button.closest('tr'),record=button.dataset.confirmRecord||row?.querySelector('td .dn-usercell strong')?.textContent?.trim()||row?.querySelector('td')?.innerText?.trim();
 // A named submitter can override the form's default action (e.g. image_remove vs image_upload).
 const formValue=name=>button.name===name?button.value:(form.querySelector('input[name="'+name+'"]')?.value||'');
 const action=formValue('action'),operation=formValue('operation');
 portalConfirm(button.dataset.confirm,button.textContent.trim(),()=>{confirmedForms.add(form);try{form.requestSubmit(button);}finally{confirmedForms.delete(form);}},button,record||'',action+(operation==='delete'&&!action.endsWith('_delete')?'_delete':''),button.dataset.confirmBlocked||'');
});
// Only handle keys on the scroll region itself. Inputs, menus, and links
// retain their normal Home/End behaviour, including modified shortcuts.
document.addEventListener('keydown',event=>{
  if(event.defaultPrevented||event.isComposing||event.ctrlKey||event.altKey||event.metaKey||event.shiftKey)return;
  if(event.key!=='Home'&&event.key!=='End')return;
  const region=event.target;
  if(!region.matches?.('.table-scroll')||region.scrollWidth<=region.clientWidth)return;
  event.preventDefault();
  region.scrollLeft=event.key==='End'?region.scrollWidth:0;
});
document.querySelectorAll('.table-tools').forEach(tools=>{
  // Server-paginated tables submit the same toolbar to the server: search,
  // dates and sorting always cover the complete authorized result set.
  const columnChoice=tools.querySelector('.table-column'),containsInput=tools.querySelector('.table-column-value');
  const missingColumn='Bitte wählen Sie für „Enthält“ eine Spalte aus.';
  const validateColumn=()=>{
    const missing=!!(containsInput?.value.trim()&&columnChoice&&!columnChoice.value);
    if(columnChoice){
      columnChoice.setCustomValidity(missing?missingColumn:'');
      if(missing)columnChoice.setAttribute('aria-invalid','true');
      else columnChoice.removeAttribute('aria-invalid');
    }
    return !missing;
  };
  for(const field of [columnChoice,containsInput])if(field){
    field.addEventListener('input',validateColumn);
    field.addEventListener('change',validateColumn);
  }
  validateColumn();
  if(tools.hasAttribute?.('data-server-table')){
    // The requested page only applies to the rendered filter set. An edited
    // filter submitted through the pager must start with the first result.
    const filters=[...tools.querySelectorAll('input[name],select[name]')]
      .filter(field=>/^(?:q|column|contains|from|to|quick\[\d+\])$/.test(field.name))
      .map(field=>[field,field.tagName==='SELECT'
        ? ([...field.options].find(option=>option.defaultSelected)??field.options[0])?.value??''
        : field.defaultValue]);
    tools.addEventListener('formdata',({formData})=>{
      if(formData.has('p')&&filters.some(([field,value])=>formData.has(field.name)&&formData.get(field.name)!==value))
        formData.set('p','1');
    });
    return;
  }
  const table=tools.nextElementSibling.querySelector('table'),search=tools.querySelector('.table-search'),col=tools.querySelector('.table-column'),value=tools.querySelector('.table-column-value'),counter=tools.querySelector('.table-counter');
  if(!table||!search)return;
  const originalRows=[...table.tBodies[0].rows].filter(row=>!row.hasAttribute('data-empty'));
  const pager=tools.parentElement.querySelector(':scope > .table-pagination');
  const prev=pager?.querySelector('.table-prev'),next=pager?.querySelector('.table-next'),range=pager?.querySelector('.table-page-range');
  const pageSize=pager?Number(pager.dataset.pageSize):Infinity;
  let pageIndex=0,matchedRows=originalRows;
  const renderPage=()=>{
    if(!pager)return;
    const pages=Math.max(1,Math.ceil(matchedRows.length/pageSize));
    pageIndex=Math.max(0,Math.min(pageIndex,pages-1));
    const start=pageIndex*pageSize,end=Math.min(start+pageSize,matchedRows.length),visible=new Set(matchedRows.slice(start,end));
    for(const row of originalRows)row.hidden=!visible.has(row);
    pager.hidden=pages<=1;
    prev.disabled=pageIndex===0;next.disabled=pageIndex===pages-1;
    range.textContent=(matchedRows.length?start+1:0)+'–'+end+' von '+matchedRows.length+' Einträgen · Seite '+(pageIndex+1)+' / '+pages;
  };
  const changePage=step=>{
    pageIndex+=step;
    renderPage();
    // Move focus and the viewport together. Returning from a short last page
    // can otherwise leave the user tens of rows into the preceding page.
    const header=table.tHead;
    if(header?.scrollIntoView){
      const scrollBox=table.closest('.table-scroll');
      if(scrollBox)scrollBox.scrollLeft=0;
      const top=table.closest('.workspace')?.querySelector('.topbar');
      const inset=top&&['fixed','sticky'].includes(getComputedStyle(top).position)?Math.max(0,top.getBoundingClientRect().bottom):0;
      header.style.scrollMarginTop=Math.ceil(inset+8)+'px';
      header.tabIndex=-1;
      header.focus({preventScroll:true});
      header.scrollIntoView({block:'start',inline:'nearest',behavior:'instant'});
    }else if(step>0&&next.disabled&&!prev.disabled)prev.focus();
    else if(step<0&&prev.disabled&&!next.disabled)next.focus();
  };
  prev?.addEventListener('click',()=>changePage(-1));
  next?.addEventListener('click',()=>changePage(1));
  const lower=x=>String(x).toLocaleLowerCase('de');
  const quick=[...tools.querySelectorAll('.table-quick')],dateRow=tools.querySelector('.table-filter-dates'),from=tools.querySelector('.table-date-from'),to=tools.querySelector('.table-date-to');
  const dateKey=text=>{
    const d=text.trim().match(/^(\d{2})\.(\d{2})\.(\d{4})/);if(d)return d[3]+'-'+d[2]+'-'+d[1];
    const iso=text.trim().match(/^\d{4}-\d{2}-\d{2}/);return iso?iso[0]:'';
  };
  const filter=event=>{
    // Filtering returns to page one. Reveal its identifying columns as well,
    // except when sorting a column that may have keyboard focus further right.
    const viewport=table.closest?.('.table-scroll');
    if(viewport&&event?.type!=='table-sorted'&&viewport.scrollLeft)viewport.scrollLeft=0;
    const invalid=[from,to].some(n=>n?.r52Display&&!n.r52Display.validity.valid&&!n.r52Display.dataset.rangeError);
    const reversed=!invalid&&from?.value&&to?.value&&from.value>to.value;
    const dateMessage=invalid?'Bitte ein gültiges Datum im Format TT.MM.JJJJ eingeben.':reversed?'Das Bis-Datum darf nicht vor dem Von-Datum liegen.':'';
    const message=validateColumn()?dateMessage:missingColumn;
    if(to){
      to.setCustomValidity(reversed?dateMessage:'');
      const display=to.r52Display;
      if(display&&(reversed||display.dataset.rangeError)){
        display.setCustomValidity(reversed?dateMessage:'');
        display.dataset.rangeError=reversed?'1':'';
        display.setAttribute('aria-invalid',String(!!reversed));
      }
    }
    let n=0;matchedRows=[];pageIndex=0;const rows=[...table.tBodies[0].rows].filter(row=>!row.hasAttribute('data-empty')),term=lower(search.value.trim()),advanced=lower(value?.value.trim()||'');
    for(const row of rows){
      const cell=col?.value?row.cells[Number(col.value)]?.textContent||'':'';
      const quickMismatch=quick.some(field=>field.value&&field.value!==(row.cells[Number(field.dataset.column)]?.textContent.trim()||''));
      const date=dateRow?dateKey(row.cells[Number(dateRow.dataset.dateColumn)]?.textContent||''):'';
      row.hidden=!!message||!lower([...row.cells].filter(c=>!c.classList.contains('action-cell')).map(c=>c.textContent).join(' ')).includes(term)
        ||!!(advanced&&col?.value!==''&&!lower(cell).includes(advanced))
        ||quickMismatch
        ||!!(from?.value&&(!date||date<from.value))
        ||!!(to?.value&&(!date||date>to.value));
      if(!row.hidden){n++;matchedRows.push(row);}
    }
    let empty=table.querySelector('tbody tr[data-empty]');
    if(n===0){
      if(!empty){empty=table.tBodies[0].insertRow();empty.dataset.empty='';const cell=empty.insertCell();cell.colSpan=table.tHead.rows[0].cells.length;cell.className='empty table-empty';}
      empty.cells[0].textContent=message||(rows.length?'Keine Einträge entsprechen den Filtern.':'Keine Einträge vorhanden.');
    }else empty?.remove();
    if(counter)counter.textContent=n+' von '+rows.length+' Einträgen';
    renderPage();
    if(tools.closest?.('main')?.querySelector('.report-filter')){
      tools.toggleAttribute('data-report-narrowed',n<rows.length);
      tools.dispatchEvent(new Event('report-table-filter',{bubbles:true}));
    }
  };
  // Invalid typed dates never update the hidden date input. Clear stale results immediately.
  tools.addEventListener('input',event=>{
    if(event.target.matches('.r52-date-display')&&!event.target.validity.valid)filter();
  });
  table.addEventListener('table-sorted',filter);
  renderPage();
  for(const field of [search,value,col,...quick,from,to])if(field){field.addEventListener('input',filter);field.addEventListener('change',filter);}
  tools.querySelectorAll('.table-apply').forEach(b=>b.addEventListener('click',()=>{if(!validateColumn()){columnChoice.reportValidity();return;}for(const n of [from,to])if(n?.r52Display&&!n.r52Display.reportValidity())return;filter();if(to?.r52Display)to.r52Display.reportValidity();}));
  tools.querySelector('.table-reset')?.addEventListener('click',()=>{for(const field of [search,col,value,...quick,from,to])if(field){field.value='';field.r52Sync?.(true);}originalRows.forEach(row=>table.tBodies[0].append(row));for(const th of table.querySelectorAll('th')){if(th.querySelector('.sort'))th.setAttribute('aria-sort','none');const arrow=th.querySelector('.sort span');if(arrow){arrow.textContent='↕';arrow.closest('button').classList.remove('is-active');}}filter();});
});
// The portal displays local dates as DD.MM.YYYY; lexical/numeric collation is not chronological.
const weekdaySortOrder=['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'];
function cellSortKey(cell){
  const value=cell.textContent.trim();
  if(cell.dataset.label==='Wochentag'||cell.dataset.label==='Tag'){
    const day=weekdaySortOrder.indexOf(value);
    if(day>=0)return String(day+1);
  }
  const scheduled=cell.querySelector('time[data-scheduled-start]')?.dateTime;
  if(scheduled)return scheduled;
  // Split date and time columns represent one local start. A preceding
  // sort (e.g. by advisor) must not scramble the hours within each day.
  if(cell.dataset.label==='Datum'&&cell.nextElementSibling?.dataset.label==='Uhrzeit'&&/^\d{2}\.\d{2}\.\d{4}$/.test(value)){
    const start=cell.nextElementSibling.textContent.trim().match(/^([01]\d|2[0-3]):[0-5]\d\b/);
    if(start)return sortKey(value+' '+start[0]);
  }
  return sortKey(value);
}
function sortKey(text){
  const m=text.match(/^(\d{2})\.(\d{2})\.(\d{4})(?:(?:,\s*|\s+·\s+|\s+)(\d{2}):(\d{2})(?::(\d{2}))?)?(?:$|\s)/);
  if(m)return m[3]+'-'+m[2]+'-'+m[1]+' '+(m[4]||'00')+':'+(m[5]||'00')+(m[6]?':'+m[6]:'');
  return text;
}
document.querySelectorAll('th .sort').forEach(button=>button.addEventListener('click',()=>{const th=button.closest('th'),table=th.closest('table');if(table.hasAttribute('data-server-table'))return;const index=th.cellIndex,asc=th.getAttribute('aria-sort')!=='ascending';for(const h of table.querySelectorAll('th')){if(h.querySelector('.sort'))h.setAttribute('aria-sort','none');const arrow=h.querySelector('.sort span');if(arrow){arrow.textContent='↕';arrow.closest('button').classList.remove('is-active');}}th.setAttribute('aria-sort',asc?'ascending':'descending');button.querySelector('span').textContent=asc?'↑':'↓';button.classList.add('is-active');const rows=[...table.tBodies[0].rows].filter(row=>!row.hasAttribute('data-empty'));rows.sort((a,b)=>(asc?1:-1)*cellSortKey(a.cells[index]).localeCompare(cellSortKey(b.cells[index]),'de',{numeric:true}));rows.forEach(r=>table.tBodies[0].append(r));const empty=table.querySelector('tbody tr[data-empty]');if(empty)table.tBodies[0].append(empty);table.dispatchEvent(new Event('table-sorted'));}));
const consentToken=document.querySelector('form input[name="token"], form input[name="reset_token"]');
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
  // HTML email inputs accept a single-label host and consecutive local
  // dots. Reject those before navigation, just as ContactInput::email does.
function checkPublicAddress(address){
    if(!address)return;
    address.setCustomValidity('');
    if(!address.value||address.validity.typeMismatch)return;
    const [local,host]=address.value.split('@');
    if(address.value.length>254||!host||!host.includes('.')||host.toLowerCase()==='privacy.invalid'||
       local.length>64||local.startsWith('.')||local.endsWith('.')||local.includes('..')||
       /^\d+$/.test(host.split('.').pop())){
      address.setCustomValidity('Bitte geben Sie eine gültige E-Mail-Adresse ein, zum Beispiel name@firma.de.');
    }
  }
function publicContactFields(form){
  if(!form||!['public_book','public_subscribe','group_request'].includes(form.elements?.namedItem('action')?.value))return null;
  return [form.elements.namedItem('name'),form.elements.namedItem('email')];
}
function containsContactText(value){
  return /[^\p{Z}\p{Cc}\p{Cf}]/u.test(value);
}
function checkPublicContact(field){
  if(field.name==='email')checkPublicAddress(field);
  else if(field.name==='name'){
    const value=field.value.trim();
    field.setCustomValidity(field.value&&!containsContactText(value)?'Bitte geben Sie Ihren Namen ein.':
      Array.from(value).length>190?'Der Name darf höchstens 190 Zeichen enthalten.':'');
  }
}
for(const kind of ['input','change'])document.addEventListener(kind,event=>{
  if(publicContactFields(event.target.form)?.includes(event.target))checkPublicContact(event.target);
});
document.addEventListener('reset',event=>{
  publicContactFields(event.target)?.forEach(el=>el?.setCustomValidity(''));
});
document.addEventListener('submit',event=>{
  const fields=publicContactFields(event.target);
  if(!fields)return;
  for(const field of fields){
    if(!field)continue;
    checkPublicContact(field);
    if(!field.reportValidity()){event.preventDefault();event.stopImmediatePropagation();return;}
  }
},true);
const questionForm=document.getElementById('reference-question-form');
if(questionForm){
  const address=questionForm.querySelector('input[type=email][name=email]');
  const checkAddress=()=>checkPublicAddress(address);
  address?.addEventListener('input',checkAddress);
  address?.addEventListener('change',checkAddress);
  questionForm.addEventListener('reset',()=>address?.setCustomValidity(''));
  if(address)checkAddress();
  const first=questionForm.querySelector('[data-step="1"]'),second=questionForm.querySelector('[data-step="2"]'),next=questionForm.querySelector('.step-next'),back=questionForm.querySelector('.step-back');
  if(typeof HTMLDialogElement!=='undefined'&&typeof HTMLDialogElement.prototype.showModal==='function'){
    const dialog=document.createElement('dialog');dialog.className='contact-dialog';dialog.setAttribute('aria-label','Wie können wir Sie erreichen?');second.before(dialog);dialog.append(second);
    next.hidden=false;back.hidden=false;questionForm.noValidate=true;
    const requiredText=questionForm.querySelectorAll('textarea[required],input[name=first_name],input[name=last_name]');
    const checkText=field=>field.setCustomValidity(field.value&&!containsContactText(field.value)?'Bitte geben Sie mehr als nur Leerzeichen ein.':'');
    for(const field of requiredText)field.addEventListener('input',()=>checkText(field));
    questionForm.addEventListener('reset',()=>{
      for(const field of requiredText)field.setCustomValidity('');
      if(dialog.open)dialog.close();
    });
    const valid=part=>{
      if(part===second)checkAddress();
      for(const field of requiredText)if(part.contains(field))checkText(field);
      return [...part.querySelectorAll('input,textarea,select')].every(el=>el.reportValidity());
    };
    const open=()=>{if(valid(first)&&!dialog.open)dialog.showModal();};
    next.addEventListener('click',open);back.addEventListener('click',()=>dialog.close());
    questionForm.addEventListener('submit',e=>{if(!dialog.open){e.preventDefault();open();}else if(!valid(second)){e.preventDefault();}else if([...first.querySelectorAll('input,textarea,select')].some(el=>!el.checkValidity())){e.preventDefault();dialog.close();valid(first);}});
  }
}
// Persist a reload guard across refreshes even when session storage is denied.
function allowCountdownRefresh(start,end,state,now){
  const page=location.search.match(/[?&]public=([0-9]+)(?:&|$)/)?.[1]||'default';
  const key='r02-reload-'+page+'-'+start+'-'+end+'-'+state;
  const recent=value=>Number.isFinite(value)&&value>0&&now>=value&&now-value<60000;
  try{
    if(recent(Number(sessionStorage.getItem(key))))return false;
    sessionStorage.setItem(key,String(now));
    return true;
  }catch{
    try{
      const data=history.state;
      if(data!=null&&(typeof data!=='object'||Array.isArray(data)))return false;
      if(data?.smCountdown?.key===key&&recent(data.smCountdown.at))return false;
      history.replaceState({...data,smCountdown:{key,at:now}},'');
      return true;
    }catch{return false;}
  }
}
function landingInputPending(){
  return [...document.querySelectorAll('form input:not([type=hidden]),form textarea,form select')].some(el=>{
    if(el.disabled)return false;
    if(el.type==='checkbox'||el.type==='radio')return el.checked!==el.defaultChecked;
    if(el.tagName==='SELECT'){
      const initial=Array.from(el.options).findIndex(o=>o.defaultSelected);
      return el.selectedIndex!==(initial<0?0:initial);
    }
    return !['submit','reset','button'].includes(el.type)&&el.value!==el.defaultValue;
  });
}
function showAppointmentRefresh(timer,state){
  const actions=timer.closest('.landing-appointment')?.nextElementSibling;
  if(!actions?.matches('.actions'))return;
  const group=actions.querySelector('a[href="#group-register"]');
  if(group&&state!=='before'){
    const form=document.querySelector('#group-register input[name="action"][value="group_request"]')?.form;
    if(form){
      const notice=form.previousElementSibling;
      const message='Anmeldung geschlossen. Ihre Eingaben wurden nicht übermittelt.';
      if(notice?.matches('p')){notice.setAttribute('role','status');notice.textContent=message;}
      for(const field of form.querySelectorAll('input:not([type=hidden]):not([type=checkbox])'))field.readOnly=true;
      for(const control of form.querySelectorAll('button,input[type=checkbox],input[type=submit]'))control.disabled=true;
      form.addEventListener('submit',event=>event.preventDefault());
    }
    if(state==='live'){
      const closed=document.createElement('button');
      closed.type='button';closed.className='btn btn-primary';closed.disabled=true;
      closed.textContent='Anmeldung geschlossen';
      actions.replaceChildren(closed);
      const note=actions.nextElementSibling;
      if(note?.matches('.availability'))note.textContent='Für die Teilnahme nutzen Sie bitte den Link aus Ihrer Anmeldebestätigung.';
      return;
    }
  }
  const link=document.createElement('a');
  const id=location.search.match(/[?&]public=([0-9]+)(?:&|$)/)?.[1];
  link.href=id?'?public='+id:location.pathname;
  link.target='_blank';link.rel='noopener noreferrer';link.className='btn btn-primary';
  link.textContent=state==='live'?'Termin öffnen ↗':'Aktuelle Termine ↗';
  if(state==='ended')actions.replaceChildren(link);
  else if(actions.querySelector('.btn-primary'))actions.querySelector('.btn-primary').replaceWith(link);
  else actions.prepend(link);
  const note=actions.nextElementSibling;
  if(note?.matches('.availability'))note.textContent='Öffnet die aktuelle Seite in einem neuen Tab. Ihre Eingaben bleiben hier erhalten.';
}
for(const timer of document.querySelectorAll('.count[data-start][data-end]')){
  const start=Number(timer.dataset.start)*1000,end=Number(timer.dataset.end)*1000;
  let previous=timer.dataset.live==='1'?'live':'before';
  const tick=()=>{
    const now=Date.now(),state=now>=end?'ended':now>=start?'live':'before';
    if(previous!==state&&timer.dataset.preview!=='1'){
      if(!landingInputPending()&&allowCountdownRefresh(start,end,state,now)){
        previous=state;location.reload();return;
      }
      showAppointmentRefresh(timer,state);
    }
    previous=state;const label=timer.querySelector('.count-label'),value=timer.querySelector('.count-value'),detail=timer.querySelector('.count-detail');
    if(state==='live'){label.textContent='Jetzt';value.textContent='Live';value.classList.add('live');detail.textContent='Sprechstunde läuft';}
    else if(state==='ended'){label.textContent='Termin';value.textContent='Beendet';value.classList.remove('live');detail.textContent='Sprechstunde beendet';}
    else{const secs=Math.max(0,Math.floor((start-now)/1000)),days=Math.floor(secs/86400),hours=Math.floor(secs%86400/3600),mins=Math.floor(secs%3600/60);label.textContent='Noch';const pad=n=>String(n).padStart(2,'0');value.textContent=days?days+' T '+pad(hours)+':'+pad(mins):pad(hours)+':'+pad(mins)+':'+pad(secs%60);detail.textContent='bis zum Start';}
  };tick();setInterval(tick,1000);
}
document.querySelectorAll('details.landing-more').forEach(more=>{
 more.addEventListener('invalid',()=>{more.open=true;},true);
});
document.querySelectorAll('[data-reference-preset]').forEach(button=>button.addEventListener('click',()=>{
  portalConfirm('Originaltexte und Modul-Auswahl R02 in diesen Entwurf übernehmen? Bestehende Eingaben in diesen Feldern werden ersetzt.','Original laden',()=>{
  const form=button.closest('form'),values={
    title:'Offene KI-Sprechstunde',lead:'Sie haben Fragen zu KI? Wir nehmen uns Zeit für Sie.',
    intro:'Stellen Sie Ihre Fragen rund um künstliche Intelligenz – von den ersten Schritten über den Einsatz im Unternehmen bis hin zur Automatisierung von Prozessen. Auch Unsicherheiten und Bedenken haben hier ihren Platz.',
    claim:'Kostenlos, unverbindlich und ohne Anmeldung.',privacy:'https://www.netstyle.de/datenschutzerklaerung/',imprint:'https://www.netstyle.de/impressum/',
    logo_tint:'primary',host_caption:'digital.navigator · netstyle',header_phone:'+49 2732 59 28 0',header_email:'info@netstyle.de',header_site:'https://www.netstyle.de/',
    footer_address:'netstyle Informationstechnik GmbH · Am Bühl 2 · 57223 Kreuztal',footer_contact_url:'https://www.netstyle.de/kontakt/',question_title:'Haben Sie bereits eine konkrete Frage?',
    question_intro:'Schicken Sie uns Ihr Anliegen gerne vorab. So können wir in der Sprechstunde direkt auf Ihre Fragen eingehen.',question_label:'Was möchten Sie über KI wissen?',join_label:'Zur KI-Sprechstunde',
    section_0:'appointment',section_1:'advisors',section_2:'questions',section_3:'none',section_4:'none',section_5:'none'
  };for(const [k,v] of Object.entries(values)){const input=form.elements.namedItem(k);if(input)input.value=v;}
  const publish=form.elements.namedItem('publish');if(publish)publish.checked=false;
  },button);
}));

document.querySelector('[data-r02-design]')?.addEventListener('click',event=>{
  portalConfirm('Originaldesign R02 laden? Die Änderungen werden erst beim Speichern übernommen.','Original laden',()=>resetElement(editor),event.currentTarget);
});
function resetElement(section){
  const values={...JSON.parse(editor.dataset.initial),...{hero_background:'original',hero_pattern:'none',hero_gradient_direction:'original',hero_pattern_scale:'100',hero_hotspot_palette:'original',portrait_background:'original',portrait_pattern:'none',portrait_gradient_direction:'original',portrait_pattern_scale:'100',portrait_hotspot_palette:'original',primary_color:'#014ba4',secondary_color:'#041b4a',button_color:'#014ba4',light_background:'#f5f7fa',light_panel:'#ffffff',light_text:'#081b35',theme:'light',font_family:'humanist',font_size:'16',heading_size:'27',corner_radius:'8',button_radius:'8',public_width:'850',header_layout:'split',header_surface:'panel',logo_mode:'logo',footer_layout:'split',footer_surface:'panel'}};
  for(const field of section.querySelectorAll('[name]')){
    if(Object.hasOwn(values,field.name)&&!field.name.startsWith('portal_')&&!['density','header_text','footer_text'].includes(field.name))field.value=values[field.name];
  }
  editor.elements.theme.dispatchEvent(new Event('input',{bubbles:true}));
}
if(editor){
  for(const b of editor.querySelectorAll('[data-element-reset]'))b.onclick=()=>resetElement(b.closest('details'));
  function depend({target:f}){
    const k=f.name;if(!k)return;
    const set=(name,value)=>{const el=editor.elements.namedItem(name);if(el)el.value=value};
    if(k==='header_color'||k==='footer_color')set(k.replace('_color','_surface'),'custom');
    if(k.startsWith('portal_')&&f.type==='color')set('portal_palette','custom');
    for(const area of ['hero','portrait']){
      const bg=area+'_background',pal=area+'_hotspot_palette',v=editor.elements[bg].value;
      if(k===area+'_gradient_direction')set(bg,'gradient');
      if(k===area+'_color'||k===area+'_end_color'){
        if(v.startsWith('hotspot_'))set(pal,'custom');
        else if(k.endsWith('_end_color')||v==='gradient')set(bg,'gradient');
        else set(bg,'solid');
      }
      if(k===area+'_pattern_color')set(pal,'custom');
    }
    const group=f.closest('details.element-settings');
    if(group&&['number','color'].includes(f.type)&&!/(?:_x|_y|_width)$/.test(k)){
      const mode=group.querySelector('select[name$="_style"]');
      if(mode)mode.value='custom';
    }
    if(['question_title_size','question_text_size'].includes(k))set('question_section_style','custom');
    if(k==='dialog_width')set('dialog_style','custom');
  }
  for(const e of ['input','change'])editor.addEventListener(e,depend,true);
}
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


;
(()=>{let modal=null;const controls=new WeakMap();const colors=['#00328c','#17438e','#245db5','#303c89','#9500a6','#ffffff','#000000','#0b2235','#102b40','#2778ad','#00b9e8','#39d7ed','#20c9aa','#42ae83','#8bd43c','#ffdf59','#ff994d','#ff565e','#c64b91','#9254d4','#7b8598','#aebbc9','#dce6ef','#f5f8fc','#ff942b'];function open(i,b){if(modal||!i.isConnected||controls.get(i)!==b||i.matches(':disabled'))return;let baseline=i.value,h=0,sv=0,v=0;const d=modal=document.createElement('dialog');
 // A detached or locked field must never retain an active modal editor.
 const ownerWatch=new MutationObserver(()=>{
   if(!i.isConnected||i.matches(':disabled')||!b.isConnected||i.nextElementSibling!==b)close();
 });
 ownerWatch.observe(document.body,{subtree:true,childList:true,attributes:true,attributeFilter:['disabled']});
 d.className='sm-picker';d.setAttribute('aria-label','Farbe wählen');d.innerHTML=`<header><strong>Farbe</strong><button type="button" aria-label="Schließen">×</button></header><div class="cp-body"><div><div class="cp-sv" tabindex="0" role="group" aria-description="Pfeile links und rechts ändern die Sättigung, oben und unten die Helligkeit."><i class="cp-dot"></i></div><input class="cp-hue" type="range" min="0" max="359" aria-label="Farbton"><div class="cp-hex"><div class="cp-sample"></div><label style="flex:1">HEX<input class="cp-code" autocomplete="off" spellcheck="false"></label></div><div class="cp-rgb">${['Rot','Grün','Blau'].map(n=>`<label>${n}<input type="number" min="0" max="255" required></label>`).join('')}</div></div><div><strong>netstyle Farben &amp;<br>Vorlagenfarben</strong><div class="cp-palette"></div></div></div><footer><button type="button">Abbrechen</button><button type="button">Farbe übernehmen</button></footer>`;document.body.append(d);const q=x=>d.querySelector(x),rgb=[...d.querySelectorAll('.cp-rgb input')],hex=q('.cp-code'),plane=q('.cp-sv'),hue=q('.cp-hue');let selected=i.value;function paint(){hex.setCustomValidity('');let f=n=>{let k=(n+h/60)%6;return Math.round(255*(v-v*sv*Math.max(0,Math.min(k,4-k,1))))};let a=[f(5),f(3),f(1)];selected='#'+a.map(x=>x.toString(16).padStart(2,'0')).join('');hex.value=selected.toUpperCase();
 for(const chip of d.querySelectorAll('.cp-palette button'))chip.setAttribute('aria-pressed',String(chip.title===selected));
 rgb.forEach((x,j)=>{x.setCustomValidity('');x.value=a[j]});q('.cp-sample').style.background=selected;plane.style.backgroundColor=`hsl(${h},100%,50%)`;plane.setAttribute('aria-label','Sättigung '+Math.round(sv*100)+' %, Helligkeit '+Math.round(v*100)+' %, Farbe '+hex.value);q('.cp-dot').style.left=sv*100+'%';q('.cp-dot').style.top=(1-v)*100+'%';hue.value=h}function from(c){if(!/^#[0-9a-f]{6}$/i.test(c))return false;let [r,g,b]=[1,3,5].map(j=>parseInt(c.slice(j,j+2),16)/255),max=Math.max(r,g,b),min=Math.min(r,g,b),delta=max-min;v=max;sv=max?delta/max:0;if(delta)h=((max===r?(g-b)/delta:max===g?2+(b-r)/delta:4+(r-g)/delta)*60+360)%360;paint();return true}from(i.value);hue.oninput=()=>{h=+hue.value;paint()};function pick(e){let r=plane.getBoundingClientRect();sv=Math.max(0,Math.min(1,(e.clientX-r.left)/r.width));v=1-Math.max(0,Math.min(1,(e.clientY-r.top)/r.height));paint()}let drag=null;
plane.onpointerdown=e=>{
 if(!e.isPrimary||e.button!==0||drag!==null)return;
 plane.setPointerCapture(e.pointerId);
 drag=e.pointerId;
 pick(e);
};
plane.onpointermove=e=>{
 if(drag===e.pointerId&&plane.hasPointerCapture(e.pointerId))pick(e);
};
plane.onpointerup=plane.onpointercancel=plane.onlostpointercapture=e=>{
 if(drag===e.pointerId)drag=null;
};
plane.onkeydown=e=>{if(!['ArrowLeft','ArrowRight','ArrowUp','ArrowDown'].includes(e.key))return;e.preventDefault();sv=Math.max(0,Math.min(1,sv+(e.key==='ArrowRight'?.01:e.key==='ArrowLeft'?-.01:0)));v=Math.max(0,Math.min(1,v+(e.key==='ArrowUp'?.01:e.key==='ArrowDown'?-.01:0)));paint()};hex.oninput=()=>{
 const raw=hex.value,offset=raw.startsWith('#')?0:1;
 const start=hex.selectionStart,end=hex.selectionEnd,direction=hex.selectionDirection;
 const valid=from(offset?'#'+raw:raw);
 hex.setCustomValidity(valid?'':'Bitte sechs HEX-Zeichen eingeben, zum Beispiel #00328C. Transparenz wird nicht unterstützt.');
 // Normalizing case and prefix replaces the whole value, which otherwise
 // moves the caret past all following digits on an in-place correction.
 if(valid&&start!==null&&end!==null)hex.setSelectionRange(start+offset,end+offset,direction);
};function readRGB(){if(rgb.some(y=>y.value===''||!Number.isInteger(+y.value)||+y.value<0||+y.value>255))return false;return from('#'+rgb.map(y=>(+y.value).toString(16).padStart(2,'0')).join(''))}rgb.forEach(x=>{x.oninput=()=>{
 x.setCustomValidity('');
 if(!x.validity.valid){x.setCustomValidity('Eine ganze Zahl von 0 bis 255 eingeben.');return;}
 readRGB();
};});colors.forEach(c=>{let a=document.createElement('button');a.type='button';a.style.background=c;a.title=c;a.setAttribute('aria-label',c);a.setAttribute('aria-pressed',String(c===selected));a.onclick=()=>{from(c);hex.setCustomValidity('')};q('.cp-palette').append(a)});function close(){
 if(modal!==d)return;
 ownerWatch.disconnect();
 if(d.open)d.close();
 d.remove();modal=null;refresh();
 if(i.isConnected)controls.get(i)?.focus();
}
// Native close() also runs when the surrounding editor dismisses dialogs.
// A delayed event from a previous picker must never clear a new instance.
d.addEventListener('close',close,{once:true});
q('header button').onclick=close;q('footer button').onclick=close;q('footer button:last-child').onclick=()=>{if(!i.isConnected||i.matches(':disabled')){close();return}
 if(i.value!==baseline){
   baseline=i.value;
   from(baseline);
   let notice=q('[role=alert]');
   if(!notice){notice=document.createElement('p');notice.setAttribute('role','alert');q('header').after(notice);}
   notice.textContent='Die Farbe wurde zwischenzeitlich geändert. Der aktuelle Wert '+hex.value+' wurde geladen. Bitte die Auswahl erneut prüfen.';
   hex.focus();hex.select();return;
 }
 if(!rgb.every(x=>x.reportValidity())||!hex.reportValidity())return;i.value=selected;i.dispatchEvent(new Event('input',{bubbles:true}));i.dispatchEvent(new Event('change',{bubbles:true}));close()};d.oncancel=e=>{e.preventDefault();close()};
 for(const field of [hex,...rgb])field.addEventListener('keydown',e=>{
  if(e.key!=='Enter'||e.isComposing||e.repeat)return;
  e.preventDefault();
  q('footer button:last-child').click();
 });
 d.showModal()}function refresh(){document.querySelectorAll('input[type=color]').forEach(i=>{if(!controls.has(i)||controls.get(i)!==i.nextElementSibling){
 // A copied control includes the enhancement marker but loses its event handlers.
 if(i.dataset.smPicker&&i.nextElementSibling?.matches('button.sm-color-trigger'))i.nextElementSibling.remove();
 controls.get(i)?.remove();
 i.dataset.smPicker='1';i.style.setProperty('display','none','important');let b=document.createElement('button');b.type='button';b.className='sm-color-trigger';b.innerHTML='<i></i><span></span>';b.setAttribute('aria-label',(i.labels?.[0]?.textContent?.trim()||i.name||'Farbe')+' – Farbe wählen');b.setAttribute('aria-haspopup','dialog');b.onclick=ev=>{ev.preventDefault();open(i,b)};controls.set(i,b);i.after(b)}let b=i.nextElementSibling;if(b?.classList.contains('sm-color-trigger')){const locked=i.matches(':disabled');if(b.disabled!==locked)b.disabled=locked;if(b.lastChild.textContent!==i.value.toUpperCase()||!b.firstChild.style.background){
 b.firstChild.style.background=i.value;b.lastChild.textContent=i.value.toUpperCase();b.setAttribute('aria-description','Aktuelle Farbe '+i.value.toUpperCase());
}}})}new MutationObserver(records=>{
 // Replacing just the native input leaves its sibling trigger attached.
 // Moved inputs are handled by refresh after all nodes have settled.
 for(const record of records)for(const node of record.removedNodes){
  if(node.nodeType===1&&!node.isConnected&&controls.has(node)){
   controls.get(node).remove();
   controls.delete(node);
  }
 }
 const touchesColor=r=>{
  if(r.type==='attributes')return r.target.matches('input[type=color]')||(r.attributeName==='disabled'&&r.target.matches('fieldset')&&r.target.querySelector('input[type=color]'));
  return [...r.removedNodes].some(n=>n.nodeType===1&&n.matches('button.sm-color-trigger'))||[...r.addedNodes].some(n=>n.nodeType===1&&(n.matches('input[type=color]')||n.querySelector('input[type=color]')));
 };
 if(records.some(touchesColor))refresh();
}).observe(document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['disabled','value']});
document.addEventListener('reset',()=>requestAnimationFrame(refresh));
let pending=false;
function scheduleRefresh(){if(pending)return;pending=true;requestAnimationFrame(()=>{pending=false;refresh();});}
document.addEventListener('input',e=>{if(e.target.matches('input[type=color]'))refresh();else scheduleRefresh();});
document.addEventListener('change',scheduleRefresh);document.addEventListener('click',scheduleRefresh);refresh()})();


// Resolve shareable links against the actual installation path (including subdirectories).
document.querySelectorAll('.public-url').forEach(input=>{
  try{input.value=new URL(input.value,location.href).href;}catch{}
});
function showLiveAddress(value){
 const dialog=document.createElement('dialog');
 dialog.className='record-confirm-dialog live-address-dialog';
 dialog.setAttribute('aria-labelledby','live-address-title');
 dialog.innerHTML='<header><h2 id="live-address-title">Live-URL kopieren</h2></header><div class="record-confirm-body"><div class="record-confirm-copy"><label>Öffentliche URL<input class="portal-input" readonly></label><p>Automatisches Kopieren ist gesperrt. Kopiere die markierte Adresse über das Kontextmenü oder die Tastatur.</p></div><footer><button type="button" class="cancel">Schließen</button></footer></div>';
 const field=dialog.querySelector('input');
 field.value=value;
 dialog.querySelector('button').onclick=()=>dialog.close();
 dialog.addEventListener('close',()=>dialog.remove(),{once:true});
 document.body.append(dialog);
 dialog.showModal();
 field.focus();
 field.select();
}
document.querySelectorAll('.copy-public-url').forEach(button=>{
 const input=button.closest('.landing-link-bar')?.querySelector('.public-url');
 const live=button.hasAttribute('data-copy-live')?button.closest('tr')?.querySelector('a[href^="?public="]'):null;
 if(!input&&!live)return;
 const address=()=>live?live.href:input.value;
 const label=button.textContent;
 const message=document.createElement('span');
 message.textContent=label;
 message.setAttribute('aria-live','polite');
 button.setAttribute('aria-label',label);
 button.dataset.copyCaption=label;
 button.replaceChildren(message);
 let sequence=0,timeout;
 button.addEventListener('click',async()=>{
   const request=++sequence,value=address(),focus=document.activeElement;
   clearTimeout(timeout);
   message.textContent=label;
   let copied=false;
   try{await navigator.clipboard.writeText(value);copied=true;}catch{}
   if(request!==sequence||!button.isConnected||!(live||input).isConnected||address()!==value)return;
   if(!copied){
     // A delayed permission response must not take focus away from another field.
     if(document.activeElement!==focus&&document.activeElement!==button)return;
     if(live){
       if(!button.getClientRects().length||document.querySelector('.live-address-dialog[open]'))return;
       showLiveAddress(value);
       return;
     }
     input.focus({preventScroll:true});
     input.select();
   }
   message.textContent=copied?'Kopiert':'URL markiert';
   timeout=setTimeout(()=>{if(sequence===request)message.textContent=label;},3000);
 });
});
if(location.hash.startsWith('#slot-')){
  const target=document.getElementById(location.hash.slice(1));
  if(target){const row=target.closest('tr');if(row){row.querySelector('details.row-actions')?.setAttribute('open','');row.classList.add('selected-row');}target.scrollIntoView({block:'center'});}
}

// R08.52: real server-rendered forms; direct buttons and accessible modal dialogs.
document.querySelectorAll('.r52-open-dialog').forEach(button=>button.addEventListener('click',()=>{const dialog=document.getElementById(button.dataset.dialog);if(dialog&&!dialog.open)dialog.showModal();}));
document.querySelectorAll('.r52-row-dialog').forEach(dialog=>{
 if(dialog.dataset.reopen){dialog.close();dialog.showModal();}
 const closeRow=dialog.querySelector(':scope > header > .r52-close-dialog');
 if(closeRow){
  const discard=()=>{
   const ownForm=[...dialog.querySelectorAll('form')].find(form=>form.closest('dialog')===dialog);
   ownForm?.reset();
   if(dialog.open)dialog.close();
  };
  closeRow.addEventListener('click',discard);
  dialog.addEventListener('cancel',event=>{
   if(event.target!==dialog)return;
   event.preventDefault();
   discard();
  });
 }
 // A nested editor owns its reset. Keep the underlying planning dialog open.
 dialog.querySelectorAll('form').forEach(form=>{
  if(form.closest('dialog')===dialog)form.addEventListener('reset',()=>{if(dialog.open)dialog.close();});
 });
});
// Do not truncate a password to a potentially valid prefix. Existing accounts
// retain their original minimum length until a password change.
// Keep pasted credentials intact so a valid prefix cannot silently be submitted.
document.querySelectorAll('input[data-code-limit]').forEach(field=>{
 const validate=()=>{
   const tooLong=field.value.length>Number(field.dataset.codeLimit);
   field.setCustomValidity(tooLong?'Der Code ist zu lang. Bitte prüfen Sie die Eingabe.':'');
   if(tooLong)field.setAttribute('aria-invalid','true');else field.removeAttribute('aria-invalid');
 };
 for(const event of ['input','change'])field.addEventListener(event,validate);
 field.form?.addEventListener('reset',()=>queueMicrotask(validate));
 window.addEventListener('pageshow',validate);
 validate();
});
document.querySelectorAll('input[autocomplete="current-password"]').forEach(field=>{
 const validate=()=>{
   const invalid=new TextEncoder().encode(field.value).length>72||field.value.includes(String.fromCharCode(0));
   field.setCustomValidity(invalid?'Das Passwort darf höchstens 72 UTF-8-Bytes umfassen und kein Nullzeichen enthalten.':'');
   if(invalid)field.setAttribute('aria-invalid','true');else field.removeAttribute('aria-invalid');
 };
 for(const event of ['input','change'])field.addEventListener(event,validate);
 field.form?.addEventListener('reset',()=>queueMicrotask(validate));
 window.addEventListener('pageshow',validate);
 validate();
});
document.querySelectorAll('form:has([data-password-error])').forEach(form=>{
 const pw=form.elements.namedItem('new')||form.elements.namedItem('admin_password')||form.elements.namedItem('password');
 const confirm=form.elements.namedItem('confirm')||form.elements.namedItem('confirm_password');
 const error=form.querySelector('[data-password-error]');
 if(!pw||!confirm)return;
 const validate=()=>{const n=new TextEncoder().encode(pw.value).length,pm=n<14||n>72||pw.value.includes(String.fromCharCode(0))?'Das Passwort muss 14–72 UTF-8-Bytes umfassen.':'',cm=pw.value!==confirm.value?'Die Passwörter stimmen nicht überein.':'';pw.setCustomValidity(pm);confirm.setCustomValidity(cm);pw.setAttribute('aria-invalid',String(!!pm));confirm.setAttribute('aria-invalid',String(!!cm));error.textContent=pm||cm;error.hidden=!error.textContent;return !pm&&!cm;};
 for(const field of [pw,confirm]){
  field.addEventListener('input',validate);
  field.addEventListener('change',validate);
 }
 // The deferred script can run after a browser has already filled the fields.
 const checkExisting=()=>{if(pw.value||confirm.value)validate();};
 checkExisting();
 window.addEventListener('pageshow',checkExisting);
 form.addEventListener('submit',e=>{if(!validate()){e.preventDefault();form.reportValidity();}});
 form.addEventListener('reset',e=>queueMicrotask(()=>{
  if(e.defaultPrevented)return;
  for(const field of [pw,confirm]){field.setCustomValidity('');field.removeAttribute('aria-invalid');}
  error.textContent='';error.hidden=true;
  checkExisting();
 }));
});
/* Locale-independent German date control: every date field uses the same visual component. */
const r52DateLabel=iso=>/^\d{4}-\d{2}-\d{2}$/.test(iso)?iso.slice(8,10)+'.'+iso.slice(5,7)+'.'+iso.slice(0,4):'';
const r52DateParse=s=>{const m=/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/.exec(s.trim());const v=m?m[3]+'-'+m[2].padStart(2,'0')+'-'+m[1].padStart(2,'0'):s.trim();if(!/^\d{4}-\d{2}-\d{2}$/.test(v)||v<'1900-01-01'||v>'2199-12-31')return null;const t=new Date(v+'T12:00:00Z');return Number.isFinite(t.getTime())&&t.toISOString().slice(0,10)===v?v:null;};
let r52DateDialog=null;
function r52DatePicker(native,display,btn){
 if(r52DateDialog)return;
 const localDay=()=>{const x=new Date();return [x.getFullYear(),String(x.getMonth()+1).padStart(2,'0'),String(x.getDate()).padStart(2,'0')].join('-');};
 const min=r52DateParse(native.min)||'1900-01-01',max=r52DateParse(native.max)||'2199-12-31';
 const allowed=date=>date>=min&&date<=max;
 const initial=r52DateParse(native.value)||localDay();
 const v=initial<min?min:initial>max?max:initial;
 let year=+v.slice(0,4),month=+v.slice(5,7)-1;
 const dlg=document.createElement('dialog');dlg.className='r52-date-picker';r52DateDialog=dlg;document.body.append(dlg);
 const finish=()=>{dlg.close();dlg.remove();r52DateDialog=null;btn.focus();};
 const pick=val=>{native.value=val;display.value=r52DateLabel(val);display.setCustomValidity('');display.setAttribute('aria-invalid',String(display.required&&!val));native.r52Sync?.(true);native.dispatchEvent(new Event('input',{bubbles:true}));native.dispatchEvent(new Event('change',{bubbles:true}));finish();};
 const draw=()=>{const mNames=Array.from({length:12},(_,i)=>new Date(2027,i,1).toLocaleDateString('de-DE',{month:'long'}));const start=(new Date(year,month,1).getDay()+6)%7,days=new Date(year,month+1,0).getDate();dlg.innerHTML='<header><strong>Datum auswählen</strong><button type="button" class="secondary-button" data-cal="close" aria-label="Schließen">×</button></header><div class="r52-date-nav"><button type="button" class="secondary-button" data-cal="prev" aria-label="Vorheriger Monat">‹</button><select aria-label="Monat" data-cal="month">'+mNames.map((x,i)=>'<option value="'+i+'"'+(i===month?' selected':'')+'>'+x+'</option>').join('')+'</select><input aria-label="Jahr" type="number" min="1900" max="2199" value="'+year+'" data-cal="year"><button type="button" class="secondary-button" data-cal="next" aria-label="Nächster Monat">›</button></div><div class="r52-date-grid">'+['Mo','Di','Mi','Do','Fr','Sa','So'].map(x=>'<small>'+x+'</small>').join('')+'<span></span>'.repeat(start)+Array.from({length:days},(_,i)=>{const date=year+'-'+String(month+1).padStart(2,'0')+'-'+String(i+1).padStart(2,'0'),off=!allowed(date);return '<button type="button" aria-label="'+r52DateLabel(date)+'" data-date="'+date+'"'+(date===native.value?' class="selected"':'')+(off?' disabled':'')+'>'+(i+1)+'</button>';}).join('')+'</div><footer><button type="button" class="secondary-button" data-cal="clear">Leeren</button><button type="button" class="secondary-button" data-cal="today">Heute</button><button type="button" class="secondary-button" data-cal="close">Abbrechen</button></footer>';
 dlg.querySelector('[data-cal=today]').disabled=!allowed(localDay());
 dlg.querySelector('[data-cal=prev]').disabled=year===1900&&month===0;
 dlg.querySelector('[data-cal=next]').disabled=year===2199&&month===11;
 dlg.querySelector('[data-cal=month]').onchange=ev=>{month=+ev.target.value;draw();};dlg.querySelector('[data-cal=year]').onchange=ev=>{const next=ev.target.valueAsNumber;if(Number.isInteger(next))year=Math.max(1900,Math.min(2199,next));draw();};
 dlg.onclick=ev=>{const b=ev.target.closest('button');if(!b)return;if(b.dataset.date)return pick(b.dataset.date);const k=b.dataset.cal;if(k==='close')return finish();if(k==='clear')return pick('');if(k==='today'){const date=localDay();if(allowed(date))pick(date);else draw();return;}if(k==='prev'||k==='next'){const d=new Date(year,month+(k==='prev'?-1:1),1);if(d.getFullYear()<1900||d.getFullYear()>2199)return;year=d.getFullYear();month=d.getMonth();draw();}};};
 dlg.oncancel=ev=>{ev.preventDefault();finish();};draw();dlg.showModal();
}
function r52UpgradeDates(){
 document.querySelectorAll('input[type=date]:not([data-r52-date])').forEach(n=>{
  n.dataset.r52Date='1';const required=n.required;n.required=false;
  const w=document.createElement('span');w.className='r52-date-control';const display=document.createElement('input');display.type='text';display.placeholder='TT.MM.JJJJ';display.inputMode='numeric';display.autocomplete='off';display.className='r52-date-display';display.required=required;display.value=r52DateLabel(n.value);display.setAttribute('aria-label',n.getAttribute('aria-label')||n.labels?.[0]?.textContent?.trim()||'Datum');if(n.id){display.id=n.id+'-display';for(const lab of [...n.labels])lab.htmlFor=display.id;}
  const b=document.createElement('button');b.type='button';b.className='r52-date-toggle';b.setAttribute('aria-label','Kalender öffnen');b.innerHTML='<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><rect x="4" y="6" width="16" height="15" rx="2"/><path d="M8 3v6M16 3v6M4 11h16"/></svg>';
  n.r52Display=display;n.after(w);w.append(display,b);n.hidden=true;n.style.setProperty('display','none','important');let last=n.value;
  const update=()=>{display.dataset.rangeError='';const val=r52DateParse(display.value);let message='';if(display.value.trim()&&!val)message='Bitte ein gültiges Datum im Format TT.MM.JJJJ eingeben.';else if(val&&((n.min&&val<n.min)||(n.max&&val>n.max)))message='Das Datum liegt außerhalb des zulässigen Bereichs.';display.setCustomValidity(message);display.setAttribute('aria-invalid',String(!!message||display.required&&!val));if(message)return;n.value=val||'';last=n.value;n.dispatchEvent(new Event('input',{bubbles:true}));n.dispatchEvent(new Event('change',{bubbles:true}));};
  display.addEventListener('change',()=>{update();if(display.validity.valid&&n.value)display.value=r52DateLabel(n.value);});display.addEventListener('input',()=>{if(display.value===''||r52DateParse(display.value))update();else {display.dataset.rangeError='';display.setCustomValidity('Bitte ein gültiges Datum im Format TT.MM.JJJJ eingeben.');display.setAttribute('aria-invalid','true');}});
  display.addEventListener('keydown',ev=>{if(ev.key==='Enter'&&n.closest('.table-tools')){ev.preventDefault();update();if(display.reportValidity())n.closest('.table-tools').querySelector('.table-apply')?.click();}});
  b.onclick=()=>r52DatePicker(n,display,b);
  n.r52Sync=(force=false)=>{if(force||last!==n.value){last=n.value;display.value=r52DateLabel(last);display.setCustomValidity('');display.setAttribute('aria-invalid',String(display.required&&!last));}display.disabled=b.disabled=n.disabled||n.dataset.dateInactive==='1';};
 });
 document.querySelectorAll('input[type=date][data-r52-date]').forEach(n=>n.r52Sync?.());
}
new MutationObserver(()=>r52UpgradeDates()).observe(document.body,{subtree:true,childList:true});
document.addEventListener('change',()=>setTimeout(r52UpgradeDates,0));
r52UpgradeDates();
document.addEventListener('input',()=>setTimeout(r52UpgradeDates,0));
document.querySelectorAll('.profile-list-swatches [data-swatch]').forEach(s=>{if(/^#[a-f0-9]{6}$/i.test(s.dataset.swatch))s.style.backgroundColor=s.dataset.swatch;});
document.querySelectorAll('.portal-profile-form').forEach(form=>{
 let mode='light',previewMode='light',advanced=false,individual=false;
 const colors=[...form.querySelectorAll('input[type=color]')];
 const field=(m,k)=>form.elements.namedItem('portal_'+m+'_'+k);
 const get=(m,k)=>field(m,k).value;
 const presets=[...form.querySelectorAll('[data-profile-preset]')];
 let preferred=presets.find(b=>b.dataset.profileName&&b.dataset.profileName===form.elements.namedItem('selected_profile')?.value);
 const custom=form.querySelector('[data-profile-custom]');
 const preview=form.querySelector('.branding-live-preview');
 const pairs=[['text','surface_card'],['heading','surface_card'],['text_secondary','surface_card'],['link','surface_card'],['nav_text','nav_bg'],['nav_active_text','nav_active_bg'],['button_primary_text','button_primary_bg'],['button_secondary_text','button_secondary_bg']];
 const swatches=(card,values)=>card.querySelectorAll('i').forEach((i,j)=>i.style.backgroundColor=values[j]);
 const refresh=()=>{
  form.querySelectorAll('[data-palette-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.paletteMode===mode)));
  form.querySelectorAll('[data-preview-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.previewMode===previewMode)));
  form.querySelectorAll('[data-palette-pane]').forEach(p=>p.hidden=p.dataset.palettePane!==mode);
  form.querySelectorAll('[data-advanced-color]').forEach(p=>p.hidden=!advanced);
  form.querySelector('[data-palette-advanced]').setAttribute('aria-expanded',String(advanced));
  colors.forEach(i=>{i.closest('label').querySelector('output').textContent=i.value.toUpperCase();const trigger=i.nextElementSibling;if(trigger?.classList.contains('sm-color-trigger')){trigger.firstChild.style.background=i.value;trigger.lastChild.textContent=i.value.toUpperCase();}});
  const matches=presets.filter(b=>{
   const values=JSON.parse(b.dataset.profilePreset);
   swatches(b,['nav_bg','primary','accent','surface_page'].map(k=>values['portal_light_'+k]));
   return !individual&&Object.entries(values).every(([k,v])=>k==='portal_palette'||form.elements.namedItem(k)?.value.toLowerCase()===String(v).toLowerCase());
  });
  const matched=matches.includes(preferred)?preferred:matches[0];
  presets.forEach(b=>b.setAttribute('aria-pressed',String(b===matched)));
  swatches(custom,['nav_bg','primary','accent','surface_page'].map(k=>get(mode,k)));custom.setAttribute('aria-pressed',String(!matched));
  for(const [to,from] of Object.entries({'page':'surface_page','card':'surface_card','raised':'surface_raised','border':'border','nav':'nav_bg','nav-text':'nav_text','nav-active':'nav_active_bg','nav-active-text':'nav_active_text','text':'text','heading':'heading','link':'link','primary':'button_primary_bg','primary-text':'button_primary_text','secondary':'button_secondary_bg','secondary-text':'button_secondary_text','secondary-border':'button_secondary_border'}))preview.style.setProperty('--pv-'+to,get(previewMode,from));
  const fonts={system:'Inter, Segoe UI, Arial, sans-serif',humanist:'"Segoe UI", Aptos, Arial, sans-serif',geometric:'Arial, Helvetica, sans-serif',serif:'Georgia, Times New Roman, serif',corporate:'SMCorporate, Inter, Segoe UI, Arial, sans-serif'};
  preview.style.setProperty('--pv-font',fonts[form.elements.portal_font_family.value]||fonts.system);
  preview.style.setProperty('--pv-size',form.elements.portal_font_size.value+'px');
  preview.style.setProperty('--pv-heading-size',form.elements.portal_heading_size.value+'px');
  preview.setAttribute('data-preview-density',form.elements.density.value);
  const failed=pairs.filter(([a,b])=>contrast(get(mode,a),get(mode,b))<4.5);
  form.querySelector('.r52-contrast-result').textContent=failed.length?failed.length+' von '+pairs.length+' Kontrastpaaren unter 4,5:1.':'Alle '+pairs.length+' Kontrastpaare mindestens 4,5:1.';
 };
 const enableCustom=()=>{form.elements.portal_palette.value='custom';individual=true;};
 presets.forEach(b=>b.addEventListener('click',()=>{for(const [k,v] of Object.entries(JSON.parse(b.dataset.profilePreset)))if(form.elements.namedItem(k))form.elements.namedItem(k).value=v;preferred=b;individual=false;refresh();}));
 custom.addEventListener('click',()=>{enableCustom();refresh();});
 colors.forEach(i=>i.addEventListener('input',()=>{enableCustom();refresh();}));
 form.querySelectorAll('[data-palette-mode]').forEach(b=>b.addEventListener('click',()=>{mode=b.dataset.paletteMode;refresh();}));
 form.querySelectorAll('[data-preview-mode]').forEach(b=>b.addEventListener('click',()=>{previewMode=b.dataset.previewMode;refresh();}));
 form.querySelector('[data-palette-advanced]').addEventListener('click',()=>{advanced=!advanced;refresh();});
 form.querySelector('[data-palette-contrast]').addEventListener('click',()=>{enableCustom();for(const m of ['light','dark'])for(const [a,b] of pairs)field(m,a).value=readable(get(m,b),get(m,a));refresh();});
 ['portal_font_family','portal_font_size','portal_heading_size','density','theme'].forEach(k=>{form.elements.namedItem(k).addEventListener('input',refresh);form.elements.namedItem(k).addEventListener('change',refresh);});
 const result=form.querySelector('[data-profile-result]');
 const settings=['portal_font_family','portal_font_size','portal_heading_size','theme','density','portal_palette'];
 const values=()=>Object.fromEntries([...settings,...colors.map(i=>i.name)].map(k=>[k,form.elements.namedItem(k).value]));
 // A slower file must never overwrite a later choice or a manual change.
 const importer=form.querySelector('[data-profile-import]');
 let pendingImport=null;
 const cancelPending=()=>{
   if(!pendingImport)return;
   pendingImport=null;
   result.textContent='Import abgebrochen. Die neueren Änderungen bleiben erhalten.';
 };
 form.addEventListener('input',e=>{if(e.target!==importer)cancelPending();},true);
 form.addEventListener('change',e=>{if(e.target!==importer)cancelPending();},true);
 form.addEventListener('click',e=>{
   if(e.target.closest('[data-profile-preset],[data-profile-custom],[data-palette-contrast]'))cancelPending();
 },true);
 form.addEventListener('submit',e=>{
   if(!pendingImport)return;
   e.preventDefault();
   e.stopImmediatePropagation();
   result.textContent='Bitte warte, bis das Farbprofil geladen ist, und wiederhole den Vorgang.';
 },true);
 importer.addEventListener('change',async()=>{
   const file=importer.files[0];
   if(!file)return;
   const request={};
   pendingImport=request;
   importer.value='';
   result.textContent='Farbprofil wird geladen …';
   try{
     if(file.size>65536)throw Error('Datei ist zu groß.');
     const raw=await file.text();
     if(pendingImport!==request)return;
     const doc=JSON.parse(raw),current=values();
     if(!doc||doc.format!=='sprechstunden-manager/portal-palette/v1'||!doc.values||Object.keys(doc.values).length!==Object.keys(current).length)throw Error('Ungültiges Profilformat.');for(const k of Object.keys(current)){const v=doc.values[k],i=form.elements.namedItem(k);if(typeof v!=='string'||(i.type==='color'&&!/^#[0-9a-f]{6}$/i.test(v))||(i.tagName==='SELECT'&&![...i.options].some(o=>o.value===v))||(i.type==='number'&&(!/^\d+$/.test(v)||+v<+i.min||+v>+i.max))||(k==='portal_palette'&&!['legacy','custom'].includes(v)))throw Error('Ungültiger Profilwert: '+k);}for(const [k,v] of Object.entries(doc.values))form.elements.namedItem(k).value=v;individual=true;refresh();result.textContent='Profil geladen. Erst Speichern übernimmt das Unternehmensdesign.';
   }catch(err){
     if(pendingImport===request)result.textContent=err.message;
   }finally{
     if(pendingImport===request)pendingImport=null;
   }
 });
 refresh();
});

document.querySelectorAll('form').forEach(f=>f.addEventListener('reset',()=>setTimeout(()=>{f.querySelectorAll('input[type=date]').forEach(n=>n.r52Sync?.(true));},0)));

/* Dedicated editors: cancel returns to the list; row dialogs continue to reset and close. */
document.querySelectorAll('.workspace form').forEach(form=>{
 const action=form.elements.namedItem('action')?.value;
 const routes={landing_save:'landing',type_create:'types',type_update:'types',type_policy:'types',profile:'profiles'};
 const cancel=form.querySelector('button.cancel');
 if(cancel&&routes[action]&&!form.closest('dialog'))cancel.addEventListener('click',e=>{e.preventDefault();location.href='?page='+(action==='landing_save'&&form.elements.namedItem('from')?.value==='theme'?'theme':routes[action]);});
});

function r54UpgradeDateTimes(){
 document.querySelectorAll('input[type="datetime-local"]:not([data-r54-datetime])').forEach(n=>{
   n.dataset.r54Datetime='1';
   const required=n.required,wrap=document.createElement('span'),day=document.createElement('input'),time=document.createElement('input');
   wrap.className='r54-datetime-control';day.type='date';time.type='time';time.step='60';day.required=time.required=required;
   day.setAttribute('aria-label',(n.labels?.[0]?.textContent?.trim()||'Zeitpunkt')+' – Datum');
   time.setAttribute('aria-label',(n.labels?.[0]?.textContent?.trim()||'Zeitpunkt')+' – Uhrzeit');
   day.value=n.value.slice(0,10);time.value=n.value.slice(11,16);day.defaultValue=day.value;time.defaultValue=time.value;
   if(n.min)day.min=n.min.slice(0,10);if(n.max)day.max=n.max.slice(0,10);
   n.required=false;n.hidden=true;n.style.setProperty('display','none','important');n.after(wrap);wrap.append(day,time);
   const update=()=>{
     const d=day.value,t=time.value,combined=d&&t?d+'T'+t:'';
     const missing=!!d!==!!t?'Datum und Uhrzeit vollständig eingeben.':'';
     const range=combined&&(n.min&&combined<n.min||n.max&&combined>n.max)?'Zeitpunkt liegt außerhalb des zulässigen Bereichs.':'';
     time.setCustomValidity(missing||range);n.value=missing||range?'':combined;
   };
   day.addEventListener('change',update);time.addEventListener('input',update);time.addEventListener('change',update);
   n.form?.addEventListener('reset',()=>setTimeout(()=>{day.value=n.value.slice(0,10);time.value=n.value.slice(11,16);day.r52Sync?.(true);update();},0));
   day.disabled=time.disabled=n.disabled;update();
 });
 r52UpgradeDates();
}
r54UpgradeDateTimes();

// Reference navigation: independent button toggles the organization tree.
document.querySelectorAll('.dn-tree-toggle').forEach(button=>button.addEventListener('click',()=>{
  const tree=document.getElementById(button.getAttribute('aria-controls'));if(!tree)return;
  tree.hidden=!tree.hidden;button.setAttribute('aria-expanded',String(!tree.hidden));button.textContent=tree.hidden?'⌄':'⌃';
}));

// Keep an explicit guest choice across login, MFA and password recovery in this tab.
{
 const toggle=document.querySelector?.('.auth-theme-toggle');
 if(toggle){
  const root=document.documentElement, key='sm.auth.appearance';
  const scheme=window.matchMedia('(prefers-color-scheme: dark)');
  try{
   const saved=sessionStorage.getItem(key);
   if(saved==='dark'||saved==='light')root.dataset.theme=saved;
  }catch{} // Private browsing may block storage.
  const isDark=()=>root.dataset.theme==='dark'||(root.dataset.theme==='system'&&scheme.matches);
  function syncToggle(){
   toggle.setAttribute('aria-label','Dunkle Darstellung');
   toggle.setAttribute('aria-pressed',String(isDark()));
   toggle.title=isDark()?'Helle Darstellung aktivieren':'Dunkle Darstellung aktivieren';
  }
  syncToggle();
  scheme.addEventListener?.('change',syncToggle);
  toggle.addEventListener('click',()=>{
   root.dataset.theme=isDark()?'light':'dark';
   syncToggle();
   try{sessionStorage.setItem(key,root.dataset.theme)}catch{}
  });
 }
}

// Existing appointments open in the same modal shell, including from the calendar.
document.addEventListener('DOMContentLoaded',()=>{
 const dialog=document.querySelector('#booking-record-dialog');if(!dialog)return;
 const error=document.querySelector('.workspace .notice.error');if(error)dialog.querySelector('.plan-errors').append(error);
 dialog.showModal();dialog.addEventListener('cancel',e=>{e.preventDefault();location.href=dialog.dataset.return;});
});
// Direct booking uses the reference modal; new-contact fields are only required for manual entry.
document.addEventListener('DOMContentLoaded',()=>{
 const dialog=document.querySelector('#booking-plan-dialog');if(!dialog)return;
 const error=document.querySelector('.workspace .notice.error');if(error)dialog.querySelector('.plan-errors').append(error);
 const form=dialog.querySelector('form'),fields=dialog.querySelector('.booking-new-contact'),sync=()=>{
  if(!fields)return;const manual=form.elements.contact.value==='0';fields.hidden=!manual;fields.querySelectorAll('input').forEach(e=>{e.disabled=!manual;e.required=manual;});
 };
 form.elements.contact.addEventListener('change',sync);sync();dialog.showModal();
 const grid=form.querySelector('.booking-time-grid'),feedback=form.querySelector('.booking-time-feedback'),detail=form.querySelector('.booking-availability-detail');
 const refreshButton=form.querySelector('[data-refresh-availability]');
 const day=form.elements.namedItem('date');
 // The localized editor retains its last valid ISO date during partial edits.
 const invalidDay=()=>!(day.r52Display||day).validity.valid||!day.value;
 const dayMessage='Bitte ein gültiges Datum im Format TT.MM.JJJJ eingeben.';
 let timer,request,revision=0,times=[],checked=false,checkedDay='',requestedTime='',requestedFree=false;
 const customTime=()=>/^\d{2}:\d{2}$/.test(form.elements.time.value)&&Number(form.elements.time.value.slice(-2))%15!==0?form.elements.time.value:'';
 const showSelection=()=>{
  grid.querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',String(b.value===form.elements.time.value)));
  if(!checked)return;
  const value=form.elements.time.value;
  feedback.textContent=!value?(times.length?'Bitte ein verfügbares Zeitfenster auswählen.':'Keine verfügbaren Zeitfenster für diese Auswahl.'):(times.includes(value)||(value===requestedTime&&requestedFree))?'Gewähltes Zeitfenster verfügbar.':'Gewähltes Zeitfenster nicht verfügbar.';
 };
 const refresh=async()=>{
  const version=++revision;request?.abort();const controller=new AbortController();request=controller;checked=false;times=[];grid.replaceChildren();detail.textContent='';
  if(invalidDay()){feedback.textContent=dayMessage;return;}
  const data=new URLSearchParams({booking_availability:'1',advisor:form.elements.advisor.value,contact:form.elements.contact.value,type:form.elements.type.value,topic:form.elements.topic.value,date:form.elements.date.value});
  if(dialog.dataset.editBooking)data.set('slot',dialog.dataset.editBooking);
  const typed=customTime();
  if(typed)data.set('requested_time',typed);
  if(!data.get('advisor')||!data.get('type')||!data.get('date')){feedback.textContent='Berater, Sprechstundentyp und Datum auswählen.';return;}
  feedback.textContent='Verfügbarkeit wird geprüft …';
  const deadline=setTimeout(()=>controller.abort(),20000);
  try{
   const response=await fetch('?'+data,{signal:controller.signal,credentials:'same-origin',cache:'no-store'});
   const result=await response.json();if(version!==revision)return;
   if(!response.ok)throw Error(result.error||'Verfügbarkeit konnte nicht geprüft werden.');
   if(!Array.isArray(result.times)||!result.times.every(t=>typeof t==='string'&&/^\d{2}:\d{2}$/.test(t)))throw Error('Ungültige Verfügbarkeitsantwort.');
   detail.textContent='Dauer: '+(result.duration_label||result.duration+' Min.')+' · Terminpuffer: '+result.buffer+' Min. · '+result.graph;
   if(!result.available){feedback.textContent='Verfügbarkeit konnte nicht sicher geprüft werden.';return;}
   if(typed&&typeof result.requested_available!=='boolean')throw Error('Uhrzeit konnte nicht geprüft werden.');
   requestedTime=typed;requestedFree=result.requested_available===true;
   times=result.times;checked=true;checkedDay=data.get('date');
   for(const time of times){const b=document.createElement('button');b.type='button';b.className='button';b.value=time;b.textContent=time;b.addEventListener('click',()=>{form.elements.time.value=time;showSelection();});grid.append(b);}
   showSelection();
  }catch(e){
   if(version===revision)feedback.textContent=controller.signal.aborted?'Zeitüberschreitung. Bitte die Verfügbarkeit erneut prüfen.':(e instanceof SyntaxError||e instanceof TypeError?'Verfügbarkeit konnte nicht geprüft werden. Bitte erneut versuchen.':e.message||'Verfügbarkeit konnte nicht geprüft werden.');
  }finally{clearTimeout(deadline);if(request===controller)request=null;}
 };
 const schedule=event=>{
  // The localized date emits input and change again on blur. Removing a
  // validated grid during pointerdown can move the submit button before click.
  if(event?.target===day&&checked&&!invalidDay()&&day.value===checkedDay)return;
  clearTimeout(timer);request?.abort();revision++;checked=false;times=[];
  grid.replaceChildren();detail.textContent='';
  if(invalidDay()){feedback.textContent=dayMessage;return;}
  feedback.textContent='Verfügbarkeit wird geprüft …';timer=setTimeout(refresh,250);
 };
 for(const event of ['input','change'])form.addEventListener(event,e=>{
  if(e.target===day.r52Display&&invalidDay())schedule();
 });
 const topicDefaults=JSON.parse(form.elements.topic.dataset.topicDefaults||'{}');
 const updateTopicDefault=()=>{
  const setting=topicDefaults[form.elements.topic.value]||{};
  if(setting.advisor&&Array.from(form.elements.advisor.options).some(o=>o.value===String(setting.advisor)))form.elements.advisor.value=String(setting.advisor);
  const option=form.elements.reminder.querySelector('option[value="default"]');
  if(option)option.textContent=setting.reminder==null?'Vorgabe des Sprechstundentyps':(setting.reminder===0?'Themenvorgabe: keine Erinnerung':'Themenvorgabe: '+setting.reminder+' Min. vorher');
 };
 form.elements.topic.addEventListener('change',updateTopicDefault);
 // Redisplay an invalid submission without overwriting the advisor selected by the user.
 const initial=topicDefaults[form.elements.topic.value]||{};
 const defaultOption=form.elements.reminder.querySelector('option[value="default"]');
 if(defaultOption&&initial.reminder!=null)defaultOption.textContent=initial.reminder===0?'Themenvorgabe: keine Erinnerung':'Themenvorgabe: '+initial.reminder+' Min. vorher';
 for(const name of ['advisor','contact','type','topic','date']){form.elements[name].addEventListener('change',schedule);form.elements[name].addEventListener('input',schedule);}
 form.elements.time.addEventListener('input',()=>{
  if(customTime()&&(!checked||requestedTime!==customTime()))schedule();
  else showSelection();
 });refreshButton.addEventListener('click',()=>{clearTimeout(timer);refresh();});schedule();
 dialog.addEventListener('cancel',e=>{e.preventDefault();location.href=dialog.dataset.return||'?page=bookings';});
});

// Planning editor: one date for a single occurrence, explicit end date for a series.
document.addEventListener('DOMContentLoaded',()=>{
 const dialog=document.querySelector('#session-plan-dialog');
 if(dialog){const error=document.querySelector('.workspace .notice.error');if(error)dialog.querySelector('.plan-errors').append(error);dialog.showModal();dialog.addEventListener('cancel',e=>{e.preventDefault();location.href=dialog.querySelector('header a.cancel').href;});}
 // The same location and integration controls are used in new and existing plans.
 const syncLocation=(format,place,link,meetingMode)=>{
  if(meetingMode?.dataset.personalRooms){
   const host=meetingMode.form.elements.open_host?.value||'';
   const scope=format.value==='onsite'?'onsite':host;
   if(meetingMode.dataset.roomScope!==scope){
    const first=meetingMode.dataset.roomScope===undefined;
    const value=meetingMode.value;
    const rooms=scope==='onsite'?{}:(JSON.parse(meetingMode.dataset.personalRooms)[host]||{});
    for(const o of Array.from(meetingMode.options))if(o.value.startsWith('room:'))o.remove();
    for(const [key,name] of Object.entries(rooms))meetingMode.add(new Option(name,key));
    if(first&&rooms[value])meetingMode.value=value;
    else if(meetingMode.dataset.newPlan==='1'&&(value==='manual'||value.startsWith('room:'))&&scope!=='onsite'){
     meetingMode.value=Object.keys(rooms).find(k=>rooms[k].endsWith(' (Standard)'))||'manual';
    }else if(value.startsWith('room:'))meetingMode.value='manual';
    meetingMode.dataset.roomScope=scope;
   }
  }
  if(format.value!=='onsite'&&meetingMode?.dataset.restoreLink){
   if(meetingMode.value==='manual')meetingMode.value='existing';
   delete meetingMode.dataset.restoreLink;
  }
  const online=format.value==='online',onsite=format.value==='onsite',hideLink=onsite||meetingMode?.value!=='existing';
  link.required=!hideLink;
  place.required=!online;place.disabled=online;place.closest('label').hidden=online;place.closest('label').style.display=online?'none':'';
  link.closest('label').hidden=hideLink;link.closest('label').style.display=hideLink?'none':'';link.disabled=hideLink;
  if(meetingMode){
   const label=meetingMode.closest('label'),text=[...label.childNodes].find(node=>node.nodeType===Node.TEXT_NODE);
   if(text)text.textContent=onsite?'Outlook-Termin erstellen':(meetingMode.querySelector('option[value^="room:"]')?'Meeting auswählen':'Teams-Link erstellen');
   const manual=meetingMode.querySelector('option[value="manual"]');
   if(manual)manual.textContent=onsite?'Keine automatische Anlage':'Meeting-Link später ergänzen';
   const existing=meetingMode.querySelector('option[value="existing"]');
   if(existing){
    existing.disabled=existing.hidden=onsite;
    if(onsite&&meetingMode.value==='existing'){meetingMode.dataset.restoreLink='1';meetingMode.value='manual';}
   }
   const automatic=meetingMode.querySelector('option[value="graph"]');
   if(automatic)automatic.textContent=onsite?'Outlook-Termin automatisch anlegen':'Neues Teams-Meeting je Termin';
   const hint=meetingMode.form?.querySelector('.plan-meeting-hint');
   if(hint){
    const host=meetingMode.form.elements.open_host?.value||'',mapped=JSON.parse(hint.dataset.graphHosts||'[]');
    if(meetingMode.value==='manual'&&!onsite)hint.textContent=(meetingMode.form.elements.open_repeat?.value||'once')==='once'?'Noch kein Meeting-Link für diesen Termin. Ohne Link ist keine Online-Teilnahme möglich.':'Noch kein Meeting-Link für diese Serie. Ohne Link ist keine Online-Teilnahme möglich.';
    else if(meetingMode.value.startsWith('room:'))hint.textContent='Der persönliche Teilnahme-Link wird beim Speichern für diesen Termin oder die gesamte Serie übernommen.';
    else if(meetingMode.value!=='graph')hint.textContent=onsite?'Keine automatische Outlook-Terminanlage.':((meetingMode.form.elements.open_repeat?.value||'once')==='once'?'Der Meeting-Link wird nur für diesen Termin gespeichert. Ohne Link ist keine Online-Teilnahme möglich.':'Ein vorhandener Meeting-Link gilt für alle Termine der Serie. Ohne Link ist keine Online-Teilnahme möglich.');
    else if(hint.dataset.graphModule!=='1')hint.textContent='Das Integrationsmodul ist nicht aktiv. Microsoft Graph kann noch nicht verwendet werden.';
    else if(!host)hint.textContent='Bitte zuerst einen Berater auswählen.';
    else if(!mapped.includes(host))hint.textContent='Zuerst Microsoft Graph für diesen Berater einrichten.';
    else hint.textContent=onsite?'Outlook-Termin je Termin. Anlage erst nach Freigabe und erfolgreicher Synchronisierung.':'Separates Teams-Meeting je Termin. Der Link wird nach Freigabe und erfolgreicher Synchronisierung bereitgestellt.';
   }
  }
 };
 // The single-occurrence editor shares the production location/link
 // rules without touching dates, recurrence or series settings.
 const occurrence=document.querySelector('form:has(input[name=action][value=session_edit_occurrence])');
 if(occurrence){
  // On narrow screens keep all primary fields together before the series actions.
  const tools=occurrence.querySelector('.occurrence-tools');
  if(tools){
   const timeGrid=tools.parentElement,participation=occurrence.querySelector('.plan-participation');
   const narrow=window.matchMedia('(max-width:900px)');
   const positionTools=()=>{
    if(narrow.matches&&participation)participation.after(tools);
    else timeGrid.append(tools);
   };
   narrow.addEventListener('change',positionTools);
   positionTools();
  }
  const format=occurrence.elements.open_format,place=occurrence.elements.open_place,link=occurrence.elements.open_link,meetingMode=occurrence.elements.open_meeting_mode;
  if(format&&place&&link){
   const hint=occurrence.querySelector('.plan-meeting-hint'),wrapper=link.closest('label');
   let folded=!!link.value&&meetingMode?.value==='existing'&&link.validity.valid&&!dialog.querySelector('.plan-errors .error');
   const reveal=()=>{
    folded=false;wrapper.hidden=false;wrapper.style.display='';syncLocation(format,place,link,meetingMode);
   };
   const syncOccurrence=()=>{
    syncLocation(format,place,link,meetingMode);
    if(link.disabled||!hint||!folded)return;
    wrapper.hidden=true;wrapper.style.display='none';
    const edit=document.createElement('button');edit.type='button';edit.className='edit-saved-link';
    edit.textContent='Meeting-Link anzeigen und bearbeiten';
    edit.addEventListener('click',()=>{reveal();link.focus();});
    hint.replaceChildren('Für diesen Einzeltermin ist ein Link hinterlegt. ',edit);
   };
   link.addEventListener('invalid',()=>{if(folded)reveal()});
   format.addEventListener('change',syncOccurrence);meetingMode?.addEventListener('change',syncOccurrence);occurrence.elements.open_host?.addEventListener('change',syncOccurrence);syncOccurrence();
  }
 }
 const form=occurrence||document.querySelector('form:has(input[name=action][value=session_save])');if(!form)return;
 const occurrenceStatus=occurrence?document.createElement('div'):null;
 if(occurrenceStatus){
  occurrenceStatus.className='occurrence-conflicts';
  occurrenceStatus.setAttribute('aria-live','polite');
  occurrenceStatus.hidden=true;
  occurrence.elements.namedItem('date').closest('fieldset').append(occurrenceStatus);
 }
 const first=form.elements.open_first,last=form.elements.open_last,repeat=form.elements.open_repeat,format=form.elements.open_format,place=form.elements.open_place,link=form.elements.open_link,meetingMode=form.elements.open_meeting_mode,exceptions=form.elements.open_exceptions,preview=occurrenceStatus||form.querySelector('.session-plan-preview');
 if(!occurrence&&(!first||!last||!repeat||!format||!place||!link))return;
 const excluded=new Set((exceptions?.value||'').split(/[\s,;]+/).filter(Boolean));
 const day=86400000,iso=d=>d.toISOString().slice(0,10),parse=v=>new Date(v+'T00:00:00Z');
 let previewTimer=null,previewRequest=null,previewSequence=0;
 const preflight=(dates,statuses,single)=>{
  const seq=previewSequence;
  const keys=['csrf','id','type','landing_id','open_host','open_first','open_last','open_repeat','open_start','open_end'];
  const query=new URLSearchParams({action:'session_plan_preview'});
  for(const key of keys)query.set(key,form.elements[key]?.value||'');
  if(occurrence){
   query.set('occurrence',form.elements.namedItem('occurrence').value);
   query.set('open_repeat','once');
   for(const [key,name] of Object.entries({open_first:'date',open_last:'date',open_start:'start',open_end:'end'}))
    query.set(key,form.elements.namedItem(name).value);
  }
  if(!['type','landing_id','open_host'].every(k=>/^[1-9]\d*$/.test(query.get(k))))return;
  const validTimes=['open_start','open_end'].every(k=>/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(query.get(k)));
  if(!validTimes||query.get('open_start')>=query.get('open_end')){
   const warning=document.createElement('p');warning.className='plan-conflict';
   warning.textContent=validTimes?'Das Ende muss nach dem Beginn liegen.':'Bitte Beginn und Ende vollständig eingeben.';
   preview.hidden=false;preview.prepend(warning);
   return;
  }
  const showError=()=>{
   if(seq!==previewSequence)return;
   preview.dataset.preflight='error';
   if(single){preview.hidden=false;preview.textContent='Lokale Vorprüfung nicht möglich. Der Termin wird beim Speichern verbindlich geprüft.';}
   else for(const status of statuses.values()){status.textContent='Nicht geprüft';status.className='muted';}
  };
  previewTimer=setTimeout(async()=>{
   if(seq!==previewSequence||!form.isConnected)return;
   const controller=new AbortController();previewRequest=controller;
   const deadline=setTimeout(()=>controller.abort(),20000);
   try{
    const response=await fetch(location.pathname,{method:'POST',body:query,credentials:'same-origin',cache:'no-store',signal:controller.signal});
    if(!response.ok||!response.headers.get('content-type')?.includes('application/json'))throw Error('preview unavailable');
    const {conflicts}=await response.json();
    if(seq!==previewSequence||!form.isConnected)return;
    if(!conflicts||dates.some(d=>!Object.hasOwn(conflicts,d)||(conflicts[d]!==null&&typeof conflicts[d]!=='string')))throw Error('incomplete preview');
    preview.dataset.preflight='complete';
    if(single){
     const reason=conflicts[dates[0]];
     if(reason){const alert=document.createElement('p');alert.className='plan-conflict';alert.textContent=reason+' · wird beim Speichern verbindlich geprüft.';preview.replaceChildren(alert);preview.hidden=false;}
    }else{
     for(const [d,status] of statuses){
      status.className=conflicts[d]?'plan-conflict':'muted';
      status.textContent=conflicts[d]||'Lokal frei';
     }
    }
   }catch(error){showError();}
   finally{clearTimeout(deadline);if(previewRequest===controller)previewRequest=null;}
  },220);
 };
 if(occurrence){
  const checkOccurrence=()=>{
   clearTimeout(previewTimer);previewRequest?.abort();previewRequest=null;previewSequence++;
   preview.hidden=true;preview.replaceChildren();delete preview.dataset.preflight;
   const dayField=form.elements.namedItem('date');
   // The localized editor retains its last valid ISO value while typing.
   // Invalidate even a pending request before consulting that value.
   if(!dayField.value||!(dayField.r52Display||dayField).validity.valid){
    preview.hidden=false;
    preview.textContent='Bitte ein gültiges Datum im Format TT.MM.JJJJ eingeben.';
    return;
   }
   preflight([dayField.value],new Map(),true);
  };
  for(const name of ['type','landing_id','open_host','date','start','end']){
   const input=form.elements.namedItem(name);
   input.addEventListener('change',checkOccurrence);
   input.addEventListener('input',checkOccurrence);
  }
  const display=form.elements.namedItem('date').r52Display;
  display?.addEventListener('input',()=>{if(!display.validity.valid)checkOccurrence();});
  checkOccurrence();return;
 }
 // Switching to a single appointment must submit only its own day.
 // Keep the series draft in this dialog until it is closed or saved.
 let savedSeriesEnd=null,savedInvalidEnd=null,previousRepeat=repeat.value;
 const mayAdjustEnd=()=>!last.r52Display||last.r52Display.validity.valid;
 const sync=()=>{
  clearTimeout(previewTimer);previewRequest?.abort();previewRequest=null;previewSequence++;
  const single=repeat.value==='once';
  if(single){
   if(previousRepeat!=='once'){
    savedSeriesEnd=last.value;
    savedInvalidEnd=mayAdjustEnd()?null:last.r52Display.value;
   }
   last.value=first.value;last.r52Sync?.(true);
  }else if(previousRepeat==='once'&&savedSeriesEnd!==null){
   last.value=savedInvalidEnd===null&&savedSeriesEnd<first.value?first.value:savedSeriesEnd;
   last.r52Sync?.(true);
   if(savedInvalidEnd!==null){
    last.r52Display.value=savedInvalidEnd;
    last.r52Display.setCustomValidity('Bitte ein gültiges Datum im Format TT.MM.JJJJ eingeben.');
    last.r52Display.setAttribute('aria-invalid','true');
   }
  }
  previousRepeat=repeat.value;
  repeat.setCustomValidity('');
  repeat.removeAttribute('aria-invalid');
  const endLabel=last.closest('label');if(endLabel){endLabel.hidden=single;endLabel.style.display=single?'none':'';}
  if(last.r52Display){last.r52Display.required=!single;last.dataset.dateInactive=single?'1':'0';last.r52Sync();}
  else last.required=!single;
  syncLocation(format,place,link,meetingMode);
  if(!preview)return;
  preview.hidden=single;preview.replaceChildren();delete preview.dataset.preflight;
  // The localized control retains its last native value during incomplete edits.
  if([first,...(single?[]:[last])].some(n=>n.r52Display&&!n.r52Display.validity.valid)){
   preview.hidden=false;
   preview.textContent='Bitte ein gültiges Datum im Format TT.MM.JJJJ eingeben.';
   return;
  }
  const a=parse(first.value),b=parse(last.value);
  if(!Number.isFinite(+a)||!Number.isFinite(+b)||b<a||(+b-+a)/day>730){if(!single)preview.textContent='Bitte einen gültigen Zeitraum von höchstens 730 Tagen wählen.';return;}
  if(single){exceptions.value='';preflight([first.value],new Map(),true);return;}
  const dates=[],originalDay=a.getUTCDate();
  for(let d=new Date(a);d<=b;){
   dates.push(iso(d));
   if(repeat.value==='monthly'){const n=new Date(Date.UTC(d.getUTCFullYear(),d.getUTCMonth()+1,1));const max=new Date(Date.UTC(n.getUTCFullYear(),n.getUTCMonth()+1,0)).getUTCDate();n.setUTCDate(Math.min(originalDay,max));d=n;}
   else d=new Date(+d+day*(repeat.value==='weekly'?7:14));
  }
  // Keep exclusions in memory while the period changes, but post only dates in this series.
  const activeExclusions=dates.filter(d=>excluded.has(d));
  exceptions.value=activeExclusions.join('\n');
  const summary=document.createElement('p');summary.textContent=(dates.length-activeExclusions.length)+' von '+dates.length+' Terminen ausgewählt. Lokale Vorprüfung; Outlook und Überschneidungen werden beim Speichern verbindlich geprüft.';preview.append(summary);
  const list=document.createElement('div');list.className='plan-series-dates';preview.append(list);
  const statuses=new Map();
  for(const d of dates){
   const label=document.createElement('label'),check=document.createElement('input');check.type='checkbox';check.checked=!excluded.has(d);check.dataset.planDate=d;
   const txt=document.createElement('span');txt.textContent=new Intl.DateTimeFormat('de-DE',{weekday:'short',day:'2-digit',month:'2-digit',year:'numeric',timeZone:'UTC'}).format(parse(d));label.append(check,txt);
   const status=document.createElement('span');status.className='muted';status.textContent='Nicht geprüft';label.append(status);statuses.set(d,status);
   list.append(label);check.addEventListener('change',()=>{check.checked?excluded.delete(d):excluded.add(d);sync();preview.querySelector('[data-plan-date="'+d+'"]')?.focus();});
  }
  if(activeExclusions.length===dates.length){
   const message='Mindestens einen Termin auswählen.';
   repeat.setCustomValidity(message);
   repeat.setAttribute('aria-invalid','true');
   summary.className='plan-conflict';
   summary.textContent='0 von '+dates.length+' Terminen ausgewählt. '+message;
   return;
  }
  preflight(dates,statuses,false);
 };
 for(const n of [first,last])n.r52Display?.addEventListener('input',()=>{if(!n.r52Display.validity.valid)sync();});
 first.addEventListener('change',()=>{if(repeat.value!=='once'&&mayAdjustEnd()&&last.value<first.value){last.value=first.value;last.r52Sync?.(true);}sync();});
 // Type standards are suggestions for unmodified fields in a new plan only.
 const standards=JSON.parse(preview?.dataset.typeDefaults||'{}');
 if(Object.keys(standards).length){
  const tracked=['open_host','open_first','open_start','open_end'],initial=Object.fromEntries(tracked.map(n=>[n,form.elements[n].value]));
  const touched=new Set();
  // A partially typed local date does not yet update the hidden ISO field.
  first.r52Display?.addEventListener('input',()=>touched.add('open_first'));
  for(const n of tracked){const el=form.elements[n];el.addEventListener('input',()=>touched.add(n));el.addEventListener('change',()=>touched.add(n));}
  form.elements.type.addEventListener('change',()=>{
   const d=standards[form.elements.type.value]||{},values={open_host:d.host==null?initial.open_host:String(d.host),open_start:d.start??initial.open_start,open_end:d.end??initial.open_end,open_first:initial.open_first};
   if(d.weekday!=null){const date=parse(preview.dataset.firstDate);date.setUTCDate(date.getUTCDate()+(Number(d.weekday)-date.getUTCDay()+7)%7);values.open_first=iso(date);}
   for(const n of tracked){if(touched.has(n))continue;const el=form.elements[n];el.value=values[n];el.r52Sync?.(true);}
   if(mayAdjustEnd()&&last.value<first.value){last.value=first.value;last.r52Sync?.(true);}
   sync();
  });
 }
 last.addEventListener('change',sync);repeat.addEventListener('change',sync);format.addEventListener('change',sync);meetingMode?.addEventListener('change',sync);for(const n of ['type','open_host','landing_id','open_start','open_end'])form.elements[n]?.addEventListener('change',sync);
 // Invalidate the previous response immediately, even before the time field loses focus.
 for(const n of ['open_start','open_end'])form.elements[n]?.addEventListener('input',sync);
 sync();
});
document.addEventListener('DOMContentLoaded',()=>{
 const form=document.querySelector('.report-filter');if(!form)return;const year=form.elements.year,from=form.elements.from,until=form.elements.until;
 const restrictDates=()=>{
   for(const date of [from,until]){
     date.min=(year.value==='all'?'2000':year.value)+'-01-01';
     date.max=(year.value==='all'?'2100':year.value)+'-12-31';
   }
 };
 const checkReportRange=()=>{
   const start=from.r52Display||from,end=until.r52Display||until;
   if(end.dataset.rangeError==='report'){
     end.setCustomValidity('');
     end.dataset.rangeError='';
     end.setAttribute('aria-invalid',String(!end.validity.valid));
   }
   // A malformed visible date can leave the previous ISO date in the hidden field.
   if(!start.validity.valid||!end.validity.valid)return;
   if(from.value&&until.value&&until.value<from.value){
     end.dataset.rangeError='report';
     end.setCustomValidity('Das Bis-Datum darf nicht vor dem Von-Datum liegen.');
     end.setAttribute('aria-invalid','true');
   }
 };
 for(const event of ['input','change'])form.addEventListener(event,e=>{
   if([from,until,from.r52Display,until.r52Display].includes(e.target))checkReportRange();
 });
 restrictDates();
 checkReportRange();
 year?.addEventListener('change',()=>{restrictDates();from.value=year.value==='all'?'':year.value+'-01-01';until.value=year.value==='all'?'':year.value+'-12-31';from.r52Sync?.(true);until.r52Sync?.(true);checkReportRange();});
 // A tab opens a new report, so use the currently visible criteria.
 // Do not let an invalid display date submit the last valid hidden ISO value.
 const tabs=[...document.querySelectorAll('.report-tabs a[href]')].map(link=>[link,new URL(link.href)]);
 const reportFields=[year,form.elements.type_filter,form.elements.topic_filter,form.elements.advisor_filter,from,until];
 const invalidCriterion=()=>reportFields.map(el=>el.r52Display||el).find(el=>!el.validity.valid);
 const syncTabs=()=>{
   const invalid=invalidCriterion();
   for(const [link,original] of tabs){
     if(invalid){
       link.removeAttribute('href');
       link.setAttribute('aria-disabled','true');
       link.setAttribute('role','link');
       link.tabIndex=0;
       continue;
     }
     const target=new URL(original);
     for(const field of reportFields)target.searchParams.set(field.name,field.value);
     link.setAttribute('href',target.search);
     link.removeAttribute('aria-disabled');link.removeAttribute('role');link.removeAttribute('tabindex');
   }
 };
 for(const [link] of tabs){
   const validateTab=e=>{
     const invalid=invalidCriterion();
     if(invalid){e.preventDefault();invalid.focus();invalid.reportValidity();}
   };
   link.addEventListener('click',validateTab);
   link.addEventListener('keydown',e=>{if(e.key==='Enter')validateTab(e);});
 }
 form.addEventListener('input',syncTabs);
 form.addEventListener('change',syncTabs);
 window.addEventListener('pageshow',syncTabs);
 syncTabs();
 // The tables and CSV URLs represent the last submitted filter, not pending edits.
 const exports=[...document.querySelectorAll('a[href*="export=report_"]')].map(a=>[a,a.getAttribute('href')]);
 if(exports.length){
   const criteria=reportFields;
   const applied=criteria.map(el=>el.tagName==='SELECT'?[...el.options].find(o=>o.defaultSelected)?.value??el.options[0].value:el.defaultValue);
   const notice=document.createElement('p');
   notice.setAttribute('role','status');notice.hidden=true;
   notice.textContent='Filter geändert. Bitte „Filtern“ wählen, um die Auswertung zu aktualisieren und den CSV-Export freizugeben.';
   const scope=document.createElement('p');
   scope.className='report-export-scope muted';
   scope.id='report-export-scope';
   scope.setAttribute('role','status');
   scope.textContent='Tabellenfilter gelten nur für die Anzeige. Jede CSV enthält alle Seiten des jeweiligen Berichts mit den angewendeten Berichtsfiltern.';
   scope.hidden=true;
   form.after(notice,scope);
   const syncExport=()=>{
     const pending=criteria.some((el,i)=>el.value!==applied[i]||!(el.r52Display||el).validity.valid);
     notice.hidden=!pending;
     scope.hidden=pending||!document.querySelector('main .table-tools[data-report-narrowed]');
     for(const [link,url] of exports){
       if(scope.hidden)link.removeAttribute('aria-describedby');
       else link.setAttribute('aria-describedby',scope.id);
       if(pending){
         link.removeAttribute('href');link.setAttribute('aria-disabled','true');link.setAttribute('role','link');
         link.title=notice.textContent;
       }else{
         link.setAttribute('href',url);link.removeAttribute('aria-disabled');link.removeAttribute('role');
         if(scope.hidden)link.removeAttribute('title');
         else link.title=scope.textContent;
       }
     }
   };
   form.addEventListener('input',syncExport);form.addEventListener('change',syncExport);
   document.addEventListener('report-table-filter',syncExport);
   window.addEventListener('pageshow',syncExport);syncExport();
 }
});

// A read-only preview uses the saved draft or published snapshot, never test data.
{
  const frame=document.getElementById('landing-preview-frame');
  if(frame){
    const viewport=document.getElementById('landing-preview-viewport'),canvas=viewport.querySelector('.landing-inspection-canvas');
    const width=document.getElementById('landing-preview-width'),mode=document.getElementById('landing-preview-mode'),contact=document.getElementById('landing-preview-dialog');
    const alignContact=()=>{
      const d=frame.contentDocument?.getElementById('theme-contact-preview');
      if(!d?.open||!frame.offsetWidth)return;
      const scale=frame.getBoundingClientRect().width/frame.offsetWidth;
      const box=d.getBoundingClientRect(),close=d.querySelector('button.step-back')?.getBoundingClientRect();
      const bottom=(close?.bottom??box.bottom)*scale;
      const center=(box.top+box.height/2)*scale-viewport.clientHeight/2;
      viewport.scrollTop=Math.max(0,center,bottom+12-viewport.clientHeight);
    };
    const layout=()=>{
      const doc=frame.contentDocument;if(!doc?.documentElement)return;
      const virtualWidth=({desktop:1366,tablet:768,mobile:390,small:320})[width.value]||1366;
      const scale=Math.min(1,viewport.clientWidth/virtualWidth);
      frame.style.width=virtualWidth+'px';frame.style.height='1px';
      const height=Math.max(360,doc.documentElement.scrollHeight);
      frame.style.height=height+'px';frame.style.transform='scale('+scale+')';
      canvas.style.width=Math.floor(virtualWidth*scale)+'px';canvas.style.height=Math.ceil(height*scale)+'px';
      alignContact();
    };
    const dialog=()=>frame.contentDocument?.getElementById('theme-contact-preview');
    const initialize=()=>{
      const doc=frame.contentDocument;if(!doc?.documentElement?.hasAttribute('data-theme'))return;
      mode.value=doc.documentElement.dataset.theme==='dark'?'dark':'light';
      contact.disabled=!dialog();contact.title=contact.disabled?'Für diese Landingpage ist kein Frageformular vorhanden.':'';
      doc.addEventListener('click',e=>{if(e.target.closest('a,button'))e.preventDefault()},true);
      doc.addEventListener('submit',e=>e.preventDefault(),true);
      layout();doc.fonts?.ready.then(layout);
      for(const img of doc.images)if(!img.complete)img.addEventListener('load',layout,{once:true});
    };
    frame.addEventListener('load',initialize);
    if(frame.contentDocument?.readyState==='complete')initialize();
    width.addEventListener('change',layout);
    mode.addEventListener('change',()=>{if(frame.contentDocument?.documentElement)frame.contentDocument.documentElement.dataset.theme=mode.value;layout()});
    contact.addEventListener('click',()=>{const d=dialog();if(!d)return;if(d.open)d.close();else{
      prepareContactPreview(d,contact);
      d.showModal();
      alignContact();
      viewport.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'});
    }});
    const revealEdge=top=>{
      viewport.scrollTop=top?0:viewport.scrollHeight;
      // The saved preview can start below the fold, especially with wrapped mobile controls.
      const bounds=viewport.getBoundingClientRect();
      const bar=document.querySelector('.workspace .topbar');
      const inset=bar&&['fixed','sticky'].includes(getComputedStyle(bar).position)?Math.max(0,bar.getBoundingClientRect().bottom):0;
      if(bounds.top<inset||bounds.bottom>window.innerHeight){
        const free=Math.max(0,window.innerHeight-inset-bounds.height);
        const offset=top?bounds.top-inset-free/2:bounds.bottom-window.innerHeight+free/2;
        window.scrollBy({top:offset,behavior:'instant'});
      }
    };
    document.getElementById('landing-preview-header').addEventListener('click',()=>revealEdge(true));
    document.getElementById('landing-preview-footer').addEventListener('click',()=>revealEdge(false));
    window.addEventListener('resize',layout);
  }
}

// Native disclosure keeps all topic checkboxes available without expanding the default dialog.
document.querySelectorAll('.plan-topic-picker').forEach(picker=>{
 const summary=picker.querySelector('summary span');
 const update=()=>{const selected=[...picker.querySelectorAll('input[name="topics[]"]:checked')];summary.textContent=selected.length>1?`${selected.length} Themen ausgewählt`:selected[0]?.closest('label')?.querySelector('span')?.textContent||'Kein Thema';};
 picker.addEventListener('change',update);update();
});

/* Weekly work-profile modal: same navigation and focus semantics as booking dialogs. */
(()=>{
 const dialog=document.querySelector('#hours-profile-dialog,#topic-editor-dialog,#absence-editor-dialog,#holiday-editor-dialog,#period-editor-dialog,#contact-editor-dialog');if(!dialog)return;
 const error=document.querySelector('.workspace .notice.error');if(error)dialog.querySelector('.plan-errors').append(error);
 dialog.showModal();dialog.addEventListener('cancel',e=>{e.preventDefault();location.href=dialog.dataset.return;});
})();

// Preserve the date-only reference form while allowing previously saved hourly blocks.
(()=>{
 const form=document.querySelector('#absence-editor-dialog form');if(!form)return;
 const time=form.querySelector('.absence-time-fields'),replacement=form.elements.replacement;
 const more=form.querySelector('.absence-options');
 // An invalid timed field must be reachable even if the user closed details.
 form.addEventListener('invalid',event=>{if(more?.contains(event.target))more.open=true;},true);
 const update=()=>{
  const timed=form.elements.absence_mode.value==='time';
  time.hidden=!timed;for(const e of time.querySelectorAll('input'))e.disabled=!timed;
  const personal=form.elements.advisor.value!=='0'&&['vacation','sickness','other','absence'].includes(form.elements.kind.value);
  replacement.disabled=!personal;
  for(const opt of replacement.options)opt.disabled=opt.value!=='0'&&opt.value===form.elements.advisor.value;
  if(!personal||replacement.selectedOptions[0]?.disabled)replacement.value='0';
 };
 for(const name of ['absence_mode','kind','advisor'])form.elements[name].addEventListener('change',update);
 update();
})();

// Real image selection and local preview. The server remains authoritative
// for MIME, byte/dimension limits, re-encoding, ownership and CSRF.
document.querySelectorAll('.dn-upload-card[data-image-upload-limit]').forEach((card,index)=>{
 const form=card.querySelector('.image-upload-form,.dn-create-image-fields'),input=form?.querySelector('input[type=file]'),stage=card.querySelector('.dn-editor-image'),canvas=stage?.querySelector('canvas'),status=form?.querySelector('.image-upload-status');
 if(!form||!input||!stage||!canvas||!status)return;
 const browse=form.querySelector('.dn-image-browse'),remove=form.querySelector('.dn-image-clear');
 if(browse){
  browse.hidden=false;input.tabIndex=-1;
  browse.addEventListener('click',()=>input.click());
  input.addEventListener('invalid',event=>{
   event.preventDefault();
   status.hidden=false;status.textContent=input.validationMessage||'Bitte eine Bilddatei auswählen.';
   browse.focus();
  });
  const hints=[form.querySelector('[data-image-limit-label]'),status].filter(Boolean);
  hints.forEach((hint,n)=>{if(!hint.id)hint.id='image-picker-'+index+'-hint-'+n;});
  browse.setAttribute('aria-describedby',hints.map(hint=>hint.id).join(' '));
  form.classList.add('dn-enhanced-upload');
 }
 const existing=[...stage.children].filter(e=>e!==canvas);
 const uploadBudget=Number(card.dataset.imageUploadLimit);
 const canOptimize=typeof createImageBitmap==='function'&&typeof DataTransfer==='function'&&typeof File==='function'&&typeof HTMLCanvasElement.prototype.toBlob==='function'&&uploadBudget>=65536;
 const sourceLimit=canOptimize?Number(card.dataset.imageSourceLimit)||uploadBudget:uploadBudget;
 const limitLabel=card.querySelector('[data-image-limit-label]');
 if(canOptimize&&limitLabel){
  limitLabel.textContent='PNG, JPG, WebP · max. '+Math.floor(sourceLimit/1048576)+' MiB';
  limitLabel.title='Große Bilder werden vor dem Upload im Browser optimiert; die serverseitigen Dateigrenzen bleiben erhalten.';
 }
 const imageSignature=async file=>{
  const b=new Uint8Array(await file.slice(0,12).arrayBuffer());
  if(b.length<12)return '';
  if([137,80,78,71,13,10,26,10].every((n,i)=>b[i]===n))return 'image/png';
  if(b[0]===255&&b[1]===216&&b[2]===255)return 'image/jpeg';
  if(String.fromCharCode(...b.slice(0,4))==='RIFF'&&String.fromCharCode(...b.slice(8,12))==='WEBP')return 'image/webp';
  return '';
 };
 const optimize=async(bitmap,original,mime)=>{
  // The browser is permitted to decode a larger source; the server only
  // ever receives its existing bounded PNG/JPEG input, preserving alpha.
  const maxDim=card.dataset.imageKind==='internal_avatar'?768:2048;
  let scale=Math.min(1,maxDim/Math.max(bitmap.width,bitmap.height),Math.sqrt(4000000/(bitmap.width*bitmap.height)));
  const output=document.createElement('canvas'),type=mime==='image/jpeg'?'image/jpeg':'image/png';
  for(let attempt=0;attempt<7;attempt++){
   output.width=Math.max(1,Math.floor(bitmap.width*scale));output.height=Math.max(1,Math.floor(bitmap.height*scale));
   const ctx=output.getContext('2d');if(!ctx)throw Error('Image canvas unavailable');
   ctx.drawImage(bitmap,0,0,output.width,output.height);
   const blob=await new Promise(resolve=>output.toBlob(resolve,type,.90));
   if(!blob)throw Error('Image encoding failed');
   if(blob.size<=uploadBudget){
    const transfer=new DataTransfer();transfer.items.add(new File([blob],original.name.replace(/\.[^.]+$/,'')+(type==='image/jpeg'?'.jpg':'.png'),{type,lastModified:original.lastModified}));return transfer.files;
   }
   scale*=Math.min(.85,Math.sqrt(uploadBudget/blob.size)*.90);
  }
  throw Error('Image exceeds upload budget');
 };
 let generation=0;
 const photoActions=card.classList.contains('account-profile-photo')?form.querySelector('.dn-upload-actions'):null;
 const deleteSaved=form.querySelector('button[name=action][value=image_remove]');
 const syncPhotoActions=()=>{
  const selected=!!input.files?.length;
  if(photoActions)photoActions.hidden=!selected;
  if(deleteSaved){
   deleteSaved.disabled=selected;
   if(selected)deleteSaved.title='Zuerst die neue Bildauswahl abbrechen, um das gespeicherte Bild zu entfernen.';
   else deleteSaved.removeAttribute('title');
  }
 };
 syncPhotoActions();
 if(photoActions||deleteSaved)window.addEventListener('pageshow',syncPhotoActions);
 const clear=()=>{generation++;if(photoActions)photoActions.hidden=true;if(deleteSaved){deleteSaved.disabled=false;deleteSaved.removeAttribute('title');}canvas.hidden=true;existing.forEach(e=>e.hidden=false);input.setCustomValidity('');status.hidden=false;status.textContent='Keine neue Datei ausgewählt';if(remove)remove.hidden=true;};
 if(remove)remove.addEventListener('click',()=>{input.value='';clear();browse?.focus();});
 const show=message=>{status.hidden=false;status.textContent=message;};
 const select=async()=>{
  clear();const file=input.files?.[0];if(!file)return;
  syncPhotoActions();
  if(remove)remove.hidden=false;
  const ticket=generation;
  if(file.size>sourceLimit||(file.type&&!['image/png','image/jpeg','image/webp'].includes(file.type))){
   const message='Bitte PNG, JPEG oder WebP innerhalb des angegebenen Dateilimits auswählen.';
   input.setCustomValidity(message);show(message);return;
  }
  show('Ausgewählt: '+file.name);
  if(typeof createImageBitmap!=='function')return;
  input.setCustomValidity('Das Bild wird vorbereitet. Bitte kurz warten.');
  try{
   const mime=await imageSignature(file);
   if(ticket!==generation)return;
   if(!mime){const message='Bitte eine gültige PNG-, JPEG- oder WebP-Bilddatei auswählen.';input.setCustomValidity(message);show(message);return;}
   const bitmap=await createImageBitmap(file);
   try{
    if(ticket!==generation)return;
    if(bitmap.width>12000||bitmap.height>12000||bitmap.width*bitmap.height>40000000){
      const message='Das Originalbild überschreitet die zulässigen 40 Megapixel.';input.setCustomValidity(message);show(message);return;
    }
    const needsOptimization=file.size>uploadBudget||bitmap.width>4096||bitmap.height>4096||bitmap.width*bitmap.height>4000000;
    if(needsOptimization){
      if(!canOptimize){const message='Das Bild überschreitet das Uploadlimit oder die zulässigen 4 Megapixel.';input.setCustomValidity(message);show(message);return;}
      show('Bild wird für den Upload optimiert: '+file.name);
      const files=await optimize(bitmap,file,mime);
      if(ticket!==generation)return;
      input.files=files;
      show('Ausgewählt: '+file.name+' · für Upload optimiert');
    }
    const scale=Math.min(1,300/Math.max(bitmap.width,bitmap.height));
    canvas.width=Math.max(1,Math.round(bitmap.width*scale));canvas.height=Math.max(1,Math.round(bitmap.height*scale));
    const context=canvas.getContext('2d');if(context){context.drawImage(bitmap,0,0,canvas.width,canvas.height);existing.forEach(e=>e.hidden=true);canvas.hidden=false;}
    input.setCustomValidity('');
   }finally{bitmap.close();}
  }catch{
   if(ticket===generation){const message='Die Bilddatei konnte nicht gelesen oder für den Upload optimiert werden.';input.setCustomValidity(message);show(message);}
  }
 };
 input.addEventListener('change',select);
 input.form?.addEventListener('reset',()=>{const returnFocus=photoActions?.contains(document.activeElement);clear();if(returnFocus)browse?.focus();});
 card.addEventListener('dragover',event=>{if(Array.from(event.dataTransfer?.types||[]).includes('Files')){event.preventDefault();card.classList.add('is-dragover');}});
 card.addEventListener('dragleave',event=>{if(!card.contains(event.relatedTarget))card.classList.remove('is-dragover');});
 card.addEventListener('drop',event=>{
  if(!event.dataTransfer?.files?.length)return;
  event.preventDefault();card.classList.remove('is-dragover');
  // A rejected drop must not leave the previous file ready to submit.
  const rejectDrop=message=>{
   input.value='';clear();show(message);
   if(input.required)input.setCustomValidity(message);
  };
  if(event.dataTransfer.files.length!==1){rejectDrop('Bitte genau eine Bilddatei auswählen.');return;}
  try{input.files=event.dataTransfer.files;void select();}catch{rejectDrop('Bitte die Datei über das Dateiauswahlfeld auswählen.');}
 });
});

// R08.61 weekly editor: disabled days are not editable. Restore their
// initial values into native FormData so the server keeps its complete,
// validated seven-day organization configuration without fake hidden fields.
// Native time controls vary by browser, locale and operating system. Measure
// the intrinsic control (including its clock affordance) outside the layout.
// Unknown or 12-hour formats retain the larger CSS safety allowance.
function sizeWorktimeClocks(form){
 const field=form.querySelector('.organization-hours-grid input[type=time]');
 if(!field||field.type!=='time'||typeof Intl==='undefined')return;
 const cycle=new Intl.DateTimeFormat(undefined,{hour:'numeric'}).resolvedOptions().hourCycle;
 if(cycle!=='h23'&&cycle!=='h24')return;
 const probe=document.createElement('input');
 probe.type='time';probe.value='23:58';probe.tabIndex=-1;
 probe.setAttribute('aria-hidden','true');
 const measure=()=>{
   if(!field.isConnected)return;
   const style=getComputedStyle(field);
   probe.style.cssText='all:revert!important;position:fixed!important;visibility:hidden!important;pointer-events:none!important;inset:0 auto auto 0!important;width:auto!important;padding:0!important;border:0!important';
   for(const prop of ['font-size','font-weight','font-family','letter-spacing','color-scheme'])probe.style.setProperty(prop,style.getPropertyValue(prop),'important');
   document.body.append(probe);
   const width=Math.ceil(probe.getBoundingClientRect().width);
   probe.remove();
   if(width>0)form.style.setProperty('--worktime-clock-half',Math.max(39,Math.min(50,Math.ceil(width/2)+2))+'px');
 };
 measure();
 document.fonts?.ready.then(measure);
 window.addEventListener('resize',measure);
}
document.querySelectorAll('form:has(.organization-hours-grid)').forEach(form=>{
 sizeWorktimeClocks(form);
 const mode=form.querySelector('select[name=mode]');
 const rows=[...form.querySelectorAll('.organization-hours-grid .organization-hours-row')].map(row=>({
  row,check:row.querySelector('input[type=checkbox]'),fields:[...row.querySelectorAll('input:not([type=checkbox])')]
 })).filter(r=>r.check);
 const extra=[...form.querySelectorAll('[name^="extra["]')];
 const sync=()=>{
  const standard=mode?.value==='standard';
  for(const {row,check,fields} of rows){
   check.disabled=standard;const inactive=standard||!check.checked;
   row.classList.toggle('is-disabled',inactive);
   for(const input of fields)input.disabled=inactive;
  }
  for(const input of extra)input.disabled=standard;
 };
 form.addEventListener('change',sync);
 form.addEventListener('reset',()=>setTimeout(sync,0));
 window.addEventListener('pageshow',sync);
 form.addEventListener('formdata',event=>{
  for(const {fields} of rows)for(const input of fields)if(input.disabled)event.formData.set(input.name,input.defaultValue);
 });
 sync();
});

/* A question belongs to one type and optionally one occurrence of that type. */
document.querySelectorAll('select[data-question-occurrence]').forEach(select=>{
 const type=select.form?.elements.type;if(!type)return;
 const sync=()=>{for(const opt of select.options){const mismatched=opt.dataset.type!==undefined&&opt.dataset.type!==type.value;opt.hidden=mismatched;opt.disabled=mismatched;}if(select.selectedOptions[0]?.disabled)select.value='0';};
 type.addEventListener('change',sync);
 select.form.addEventListener('reset',()=>setTimeout(sync,0));
 window.addEventListener('pageshow',sync);
 sync();
});

/* Render the same portable plus even with fallback fonts that display
   a code-point box instead of a missing-glyph marker. */
for(const link of document.querySelectorAll('.page-heading-actions a:is(.dn-plan-action,[data-create-label])')){
  if(!link.firstChild?.nodeValue?.startsWith('＋ '))continue;
  const updatePlus=()=>{
    const range=document.createRange();range.setStart(link.firstChild,0);range.setEnd(link.firstChild,1);
    const box=range.getBoundingClientRect();
    if(!box.width)return;
    const bounds=link.getBoundingClientRect();
    link.style.setProperty('--plus-start',(box.left-bounds.left-link.clientLeft)+'px');
    // Follow the first line even when the label wraps or the font changes.
    link.style.setProperty('--plus-center',(box.top-bounds.top-link.clientTop+box.height/2)+'px');
    link.style.setProperty('--plus-width',box.width+'px');
    link.classList.add('dn-plus-fallback');
  };
  updatePlus();
  new ResizeObserver(updatePlus).observe(link);
  document.fonts.ready.then(updatePlus);
}

// Firefox can resolve the fragment before the final form layout is available.
// Correct only covered management targets, leaving restored scroll positions alone.
function revealPortalAnchor(){
  const hash=location.hash;
  if(!/^#(?:profile-edit|profile-design|profile-layout-\d+|graph-assignment|graph-edit|user-images|account-password|user-shortcuts|room-editor|firm-logos|reminder-monitor|landing-edit|advisor-create|open-session-fields)$/.test(hash))return;
  const target=document.getElementById(hash.slice(1));
  const header=document.querySelector('.workspace .topbar');
  if(!target||!header||target.closest('dialog'))return;
  if(hash==='#profile-design'){
    const panel=target.querySelector('details.personal-layout-panel');
    if(panel){
      panel.open=true;
      // Preserve a previously chosen offer when returning to the editor.
      if(!panel.querySelector(':scope > details[open]')){
        const defaults=panel.querySelector('#profile-layout-0');
        if(defaults)defaults.open=true;
      }
    }
  }
  if(target.matches('.personal-layout-panel > details')){
    target.parentElement.open=true;
    target.open=true;
    target.scrollIntoView({block:'start',behavior:'instant'});
  }
  const adjust=()=>{
    if(location.hash!==hash||!target.isConnected||!target.getClientRects().length)return;
    const top=target.getBoundingClientRect().top;
    const edge=header.getBoundingClientRect().bottom;
    if(top<edge&&edge>0)window.scrollBy({top:Math.floor(top-edge-14),behavior:'instant'});
  };
  adjust();
  requestAnimationFrame(adjust);
}
// The deferred script runs after parsing and before DOMContentLoaded.
 // Open nested profile sections immediately, even while images are loading.
if(/^#profile-(?:design|layout-\d+)$/.test(location.hash))revealPortalAnchor();
// Browsers omit hashchange when clicking the same fragment a second time.
document.querySelector('#profile-actions a[href="#profile-design"]')?.addEventListener('click',event=>{
  if(location.hash!=='#profile-design'||event.defaultPrevented||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
  revealPortalAnchor();
});
window.addEventListener('pageshow',event=>{if(!event.persisted)revealPortalAnchor();});
window.addEventListener('hashchange',revealPortalAnchor);

// Keep keyboard focus rings inside the table viewport, even for partially
// visible buttons. Never move the page or shift a pointer target on press.
function revealTableAction(target){
 if(!target?.matches?.('.app-shell main table :is(a[href],button,input,select,textarea,summary):focus-visible'))return;
 for(let el=target.parentElement;el&&el.tagName!=='MAIN';el=el.parentElement){
   if(el.scrollWidth<=el.clientWidth+1||!['auto','scroll'].includes(getComputedStyle(el).overflowX))continue;
   const rect=target.getBoundingClientRect(),start=el.getBoundingClientRect().left+el.clientLeft;
   const pad=Math.min(4,Math.max(0,(el.clientWidth-rect.width)/2));
   const left=rect.left-start-pad,right=rect.right-start-el.clientWidth+pad;
   const delta=left<0?Math.floor(left):right>0?Math.ceil(right):0;
   if(delta)el.scrollBy({left:delta,behavior:'instant'});
   break;
 }
}
document.addEventListener('focusin',event=>revealTableAction(event.target));

// Make horizontally scrolling table wrappers reachable without a pointer.
// Preserve author-defined roles, names and tab order.
(()=>{
 if(typeof ResizeObserver==='undefined')return;
 const tracked=new Map();
 const measure=()=>{
   for(const [region,managed] of tracked){
     const overflow=region.clientWidth>0&&region.scrollWidth>region.clientWidth+1;
     if(overflow&&!managed.active){
       if(!region.hasAttribute('tabindex')){region.tabIndex=0;managed.tab=true;}
       if(!region.hasAttribute('role')){region.setAttribute('role','region');managed.role=true;}
       if(!region.hasAttribute('aria-label')&&!region.hasAttribute('aria-labelledby')){
         const title=region.closest('.panel')?.querySelector('h2,h3')?.textContent.trim();
         region.setAttribute('aria-label',(title||'Tabelle')+' – mit Pfeiltasten horizontal verschieben');managed.label=true;
       }
       managed.active=true;
     }else if(!overflow&&managed.active){
       if(managed.tab)region.removeAttribute('tabindex');
       if(managed.role)region.removeAttribute('role');
       if(managed.label)region.removeAttribute('aria-label');
       tracked.set(region,{});
     }
   }
 };
 // Rotation, zoom or a sidebar change can hide an already focused action.
 // Only real layout changes should reveal it. Manual scrolling remains free.
 const observer=new ResizeObserver(entries=>{
   measure();
   const active=document.activeElement;
   if(active&&entries.some(({target})=>target.contains(active)))revealTableAction(active);
 });
 for(const table of document.querySelectorAll('.app-shell main table')){
   for(let el=table.parentElement;el&&el.tagName!=='MAIN';el=el.parentElement){
     if(!['auto','scroll'].includes(getComputedStyle(el).overflowX))continue;
     if(!tracked.has(el))tracked.set(el,{});
     observer.observe(table);observer.observe(el);break;
   }
 }
 measure();
})();

// Use the reference widths on phones. Preserve the wide, no-script layout
// until the reader can actually switch modes. Keep text selectable.
(()=>{
 if(typeof window.matchMedia!=='function')return;
 const narrow=window.matchMedia('(max-width:850px)');
 const groups=new Map();
 function sync(){
   if(!narrow.matches){
     for(const [table,items] of groups){
       table.classList.remove('dn-text-compact');
       for(const item of items)if(item.isConnected)item.replaceWith(...item.childNodes);
     }
     groups.clear();return;
   }
   for(const table of document.querySelectorAll('.dn-data-table .workorder-table')){
     if(groups.has(table))continue;
     const selector=table.querySelector('td[data-label="Standardtyp (Formulare)"]')
       ?'td[data-label="Landingpage"],td[data-label="Überschrift"],td[data-label="Standardtyp (Formulare)"]'
       :'td[data-label="E-Mail"],td[data-label="Login-E-Mail"]';
     const items=[];
     const update=(wide,anchor)=>{
       const y=anchor?.getBoundingClientRect().top;
       table.classList.toggle('dn-text-compact',!wide);
       for(const item of items){
         item.setAttribute('aria-pressed',String(wide));
         item.title=wide?'Spalten verkleinern':'Spalten zum Lesen verbreitern';
       }
       if(anchor){
         const delta=anchor.getBoundingClientRect().top-y;
         if(delta)window.scrollBy({top:delta,behavior:'instant'});
         anchor.scrollIntoView({block:'nearest',inline:'nearest',behavior:'instant'});
       }
     };
     for(const cell of table.querySelectorAll(selector)){
       if(!cell.textContent.trim()||cell.querySelector('a,button,input,select,textarea,summary,[tabindex]'))continue;
       const item=document.createElement('span');
       item.className='dn-text-width';item.tabIndex=0;
       item.setAttribute('role','button');
       item.setAttribute('aria-description','Breite Lesespalten für diese Tabelle umschalten');
       item.append(...cell.childNodes);cell.append(item);items.push(item);
       const toggle=()=>update(table.classList.contains('dn-text-compact'),item);
       item.addEventListener('click',()=>{
         if(!getSelection()?.isCollapsed&&item.contains(getSelection()?.anchorNode))return;
         toggle();
       });
       item.addEventListener('keydown',e=>{
         if(e.key==='Enter'||e.key===' '){e.preventDefault();if(!e.repeat)toggle();}
         if(e.key==='Escape'&&!table.classList.contains('dn-text-compact')){
           e.preventDefault();e.stopPropagation();update(false,item);
         }
       });
     }
     if(items.length){groups.set(table,items);update(false);}
   }
 }
 narrow.addEventListener('change',sync);
 sync();
})();

/* Make reset available as soon as company fields are edited. */
document.querySelectorAll('form:has(>input[name=action][value=organization])').forEach(form=>{
 const cancel=form.querySelector('.actions button[type=reset]');
 if(!cancel)return;
 const update=()=>{cancel.hidden=![...form.querySelectorAll('input:not([type=hidden]), select')].some(field=>{
  if(field.tagName!=='SELECT')return field.value!==field.defaultValue;
  const index=[...field.options].findIndex(option=>option.defaultSelected);
  return field.selectedIndex!==Math.max(index,0);
 });};
 form.addEventListener('input',update);
 form.addEventListener('change',update);
 // Native reset restores values after dispatch, which can outlast a microtask.
 form.addEventListener('reset',()=>window.setTimeout(update,0));
 window.addEventListener('pageshow',update);
 update();
});

document.querySelectorAll('[data-advisor-graph]').forEach(group=>{
 const choice=group.querySelector('select[name=configure_graph]');
 const fields=[...group.querySelectorAll('input[name]')];
 const check=group.querySelector('[data-check-graph-input]'),status=group.querySelector('[role=status]');
 const initial=status.textContent;
 const refresh=()=>{
  check.disabled=choice.value!=='1';
  for(const field of fields){
   field.disabled=check.disabled;
   const invalid=!field.disabled&&field.type!=='email'&&field.value.trim()&&!/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i.test(field.value.trim());
   field.setCustomValidity(invalid?'Bitte eine gültige GUID eingeben.':'');
  }
  group.querySelector('[data-graph-stage]').textContent=check.disabled?'Inaktiv':'Entwurf';
  status.textContent=check.disabled?'Später im Beraterprofil einrichten.':initial;
 };
 check.hidden=false;
 group.addEventListener('input',refresh);
 choice.addEventListener('change',refresh);
 choice.form.addEventListener('reset',()=>setTimeout(refresh,0));
 window.addEventListener('pageshow',refresh);
 check.addEventListener('click',()=>{
  const bad=fields.find(field=>!field.validity.valid);
  if(bad){status.textContent=bad.validationMessage;bad.reportValidity();return;}
  status.textContent=fields.some(field=>field.value.trim())?'Eingabeformat gültig. Verbindungstest nach dem Speichern im Beraterprofil.':'Keine Angaben. Nach dem Speichern eine Verbindung auswählen.';
 });
 refresh();
});

const profileRetryNotice=document.querySelector('[data-profile-retry]');
if(profileRetryNotice){
 profileRetryNotice.focus({preventScroll:true});
 profileRetryNotice.scrollIntoView({block:'center'});
}

// UTC values use one continuous text node on desktop so font shaping and
// intrinsic table widths agree with ordinary timestamps. Retain the native
// no-script markup on phones, where only the space may wrap.
(()=>{
 const cells=[...document.querySelectorAll('td.dn-utc-stamp')].filter(cell=>cell.querySelectorAll(':scope > .dn-time-token').length===2);
 if(!cells.length)return;
 const narrow=matchMedia('(max-width:850px)');
 const sync=()=>{
   for(const cell of cells){
     const value=cell.textContent;
     if(!/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(value))continue;
     if(!narrow.matches){
       if(cell.children.length)cell.textContent=value;
     }else if(!cell.children.length){
       const tokens=value.split(' ').map(text=>{
         const part=document.createElement('span');
         part.className='dn-time-token';part.textContent=text;return part;
       });
       cell.replaceChildren(tokens[0],' ',tokens[1]);
     }
   }
 };
 narrow.addEventListener('change',sync);
 sync();
})();

// Saved-template previews must not replace a draft, including a rejected POST.
document.querySelectorAll('form.mail-template-editor').forEach(form=>{
 const links=form.querySelectorAll('a[href*="mail_preview_mode="]');
 const fields=[...form.querySelectorAll('[name=subject],[name=body],[name=send_at]')];
 const note=document.createElement('p');
 note.className='muted';
 note.setAttribute('role','status');
 note.hidden=true;
 note.textContent='Ungespeicherte Änderungen bleiben hier erhalten. Vorschau und Simulation öffnen die gespeicherte Vorlage in einem neuen Tab.';
 form.querySelector('.actions')?.before(note);
 const update=()=>{
   const dirty=form.dataset.mailRetry==='1'||fields.some(field=>field.value!==field.defaultValue);
   note.hidden=!dirty;
   for(const link of links){
     if(dirty){link.target='_blank';link.rel='noopener noreferrer';link.title=note.textContent;}
     else{link.removeAttribute('target');link.removeAttribute('rel');link.removeAttribute('title');}
   }
 };
 for(const event of ['input','change'])form.addEventListener(event,update);
 form.addEventListener('reset',()=>queueMicrotask(update));
 window.addEventListener('pageshow',update);
 for(const link of links)link.addEventListener('click',update);
 update();
});

document.querySelectorAll('.personal-layout-panel select[name="layout_mode"]').forEach(mode=>{
  const form=mode.form;
  if(!form)return;
  const fields=[...form.querySelectorAll('.theme-field-grid :is(input,select,textarea)')].filter(el=>el!==mode&&!el.disabled);
  const hint=document.createElement('p');
  hint.className='layout-mode-note muted';
  hint.id=mode.closest('details').id+'-note';
  hint.setAttribute('role','status');
  mode.setAttribute('aria-describedby',hint.id);
  mode.closest('fieldset').append(hint);
  const sync=()=>{
    const inherited=mode.value==='default';
    for(const field of fields)field.disabled=inherited;
    hint.textContent=inherited
      ? (mode.querySelector('option[value="individual"]').defaultSelected
        ? 'Beim Speichern werden die individuellen Einstellungen für diesen Bereich entfernt.'
        : 'Wähle „Individuell“, um eigene Einstellungen vorzunehmen.')
      : 'Nur geänderte Felder überschreiben die übergeordneten Einstellungen.';
  };
  mode.addEventListener('change',sync);
  form.addEventListener('reset',()=>queueMicrotask(sync));
  window.addEventListener('pageshow',sync);
  sync();
});
