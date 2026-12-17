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
  const mode=document.getElementById('theme-preview-mode'),width=document.getElementById('theme-preview-width');
  const fonts={system:'Inter, Segoe UI, Arial, sans-serif',humanist:'Segoe UI, Calibri, Arial, sans-serif',geometric:'Arial, Helvetica, sans-serif',serif:'Georgia, Times New Roman, serif',corporate:'SMCorporate, Inter, Segoe UI, Arial, sans-serif'};
  const get=key=>editor.elements.namedItem(key)?.value||'';
  const color=key=>/^#[a-f0-9]{6}$/i.test(get(key))?get(key):'#ffffff';
  const render=()=>{
    const m=mode.value==='dark'?'dark':'light',bg=color(m+'_background'),panel=color(m+'_panel'),text=color(m+'_text'),primary=color('primary_color'),sidebar=color('secondary_color'),button=color('button_color');
    const header=get('header_surface')==='custom'?color('header_color'):get('header_surface')==='panel'?panel:sidebar;
    const footer=get('footer_surface')==='custom'?color('footer_color'):get('footer_surface')==='sidebar'?sidebar:panel;
    const px=(key,allowed,fallback)=>allowed.includes(get(key))?get(key)+'px':fallback+'px';
    const props={'--preview-hero-end':heroColor(primary),'--preview-bg':bg,'--preview-panel':panel,'--preview-body-ink':readable(bg,text),'--preview-ink':readable(panel,text),'--preview-link':readable(panel,primary),'--preview-button':button,'--preview-button-ink':readable(button,'#ffffff'),'--preview-header':header,'--preview-header-ink':readable(header,'#ffffff'),'--preview-footer':footer,'--preview-footer-ink':readable(footer,text),'--preview-font':fonts[get('font_family')]||fonts.system,'--preview-size':px('font_size',['14','15','16','17','18'],15),'--preview-heading':px('heading_size',['24','27','30','34','38'],27),'--preview-radius':px('corner_radius',['0','4','8','12','16','24'],8),'--preview-button-radius':px('button_radius',['0','4','6','8','12','24','999'],6),'--preview-content':({640:'72%',850:'84%',1024:'92%',1200:'100%'})[get('public_width')]||'84%'};
    for(const [key,value] of Object.entries(props))preview.style.setProperty(key,value);
    preview.dataset.header=get('header_layout');preview.dataset.footer=get('footer_layout');preview.dataset.width=width.value;
    const logo=preview.querySelector('.theme-preview-logo'),name=preview.querySelector('.theme-preview-brand strong');
    if(logo)logo.hidden=get('logo_mode')==='text';name.hidden=!!logo&&get('logo_mode')==='logo';
    preview.querySelector('.theme-preview-header-text').textContent=get('header_text');
    preview.querySelector('.theme-preview-footer-text').textContent=get('footer_text');
    document.getElementById('theme-contrast-note').textContent=(contrast(bg,text)<4.5||contrast(panel,text)<4.5)?'Die gewählte Textfarbe hat zu wenig Kontrast. Lesbare Textfarbe wird automatisch eingesetzt.':'Textkontrast im gewählten Modus ausreichend. Button-, Link- und Headerfarben werden automatisch kontrastiert.';
  };
  const selectMode=()=>{mode.value=get('theme')==='system'?(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):get('theme');};
  selectMode();editor.addEventListener('input',e=>{if(e.target.name==='theme')selectMode();render();});editor.addEventListener('change',render);
  mode.addEventListener('change',render);width.addEventListener('change',render);render();
}
document.getElementById('nav-toggle')?.addEventListener('click',e=>{const open=document.getElementById('sidebar').classList.toggle('open');e.currentTarget.setAttribute('aria-expanded',String(open));});
document.querySelectorAll('form:has([data-confirm])').forEach(form=>form.addEventListener('submit',e=>{const button=e.submitter||([...form.querySelectorAll('button:not([type=button])')].every(b=>b.hasAttribute('data-confirm'))?form.querySelector('[data-confirm]'):null);if(button?.dataset.confirm&&!window.confirm(button.dataset.confirm))e.preventDefault();}));
document.querySelectorAll('.table-search').forEach(input=>input.addEventListener('input',()=>{const table=input.closest('.table-tools').nextElementSibling.querySelector('table');for(const row of table.tBodies[0].rows)row.hidden=!row.textContent.toLocaleLowerCase('de').includes(input.value.toLocaleLowerCase('de'));}));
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
document.querySelectorAll('form:has(input[name="action"][value="public_question"])').forEach(form=>{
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
