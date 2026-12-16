'use strict';
function luminance(color){
  const rgb=color.slice(1).match(/../g).map(c=>{const x=parseInt(c,16)/255;return x<=.04045?x/12.92:((x+.055)/1.055)**2.4;});
  return rgb[0]*.2126+rgb[1]*.7152+rgb[2]*.0722;
}
function applyBrand(key,color){
  const style=document.documentElement.style,light=luminance(color);
  style.setProperty(key,color);
  if(key==='--primary'){
    style.setProperty('--primary-ink',light>.179?'#000000':'#ffffff');
    // Keep links legible on both light and dark panel/background surfaces.
    style.setProperty('--link-light',light<=.15?color:'#144b8f');
    style.setProperty('--link-dark',light>=.45?color:'#80baff');
  }else if(key==='--sidebar'){
    style.setProperty('--sidebar-ink',light>.179?'#000000':'#ffffff');
    style.setProperty('--sidebar-hover',light>.179?'#00000014':'#ffffff24');
  }
}
const colors=document.getElementById('brand-colors')?.dataset.colors||'';
for(const value of colors.split(';')){const [key,color]=value.split(':');if(['--primary','--sidebar'].includes(key)&&/^#[0-9a-f]{6}$/i.test(color||''))applyBrand(key,color);}
document.getElementById('nav-toggle')?.addEventListener('click',e=>{const open=document.getElementById('sidebar').classList.toggle('open');e.currentTarget.setAttribute('aria-expanded',String(open));});
document.querySelectorAll('form:has([data-confirm])').forEach(form=>form.addEventListener('submit',e=>{const button=e.submitter||form.querySelector('[data-confirm]');if(button?.dataset.confirm&&!window.confirm(button.dataset.confirm))e.preventDefault();}));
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
  next.addEventListener('click',()=>{if(validateFirst()){show(2);second.querySelector('input,select,textarea')?.focus();}});
  back.addEventListener('click',()=>{show(1);first.querySelector('input')?.focus();});
  form.addEventListener('submit',e=>{if(second.hidden){e.preventDefault();if(validateFirst()){show(2);second.querySelector('input,select,textarea')?.focus();}}else if([...first.querySelectorAll('input,select,textarea')].some(el=>!el.checkValidity())){e.preventDefault();show(1);validateFirst();}else if(!validate(second))e.preventDefault();});
});
