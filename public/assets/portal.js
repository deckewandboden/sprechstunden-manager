'use strict';
const colors=document.getElementById('brand-colors')?.dataset.colors||'';
for(const value of colors.split(';')){const [key,color]=value.split(':');if(['--primary','--sidebar'].includes(key)&&/^#[0-9a-f]{6}$/i.test(color||''))document.documentElement.style.setProperty(key,color);}
document.getElementById('nav-toggle')?.addEventListener('click',e=>{const open=document.getElementById('sidebar').classList.toggle('open');e.currentTarget.setAttribute('aria-expanded',String(open));});
document.querySelectorAll('[data-confirm]').forEach(button=>button.addEventListener('click',e=>{if(!window.confirm(button.dataset.confirm))e.preventDefault();}));
document.querySelectorAll('.table-search').forEach(input=>input.addEventListener('input',()=>{const table=input.closest('.table-tools').nextElementSibling.querySelector('table');for(const row of table.tBodies[0].rows)row.hidden=!row.textContent.toLocaleLowerCase('de').includes(input.value.toLocaleLowerCase('de'));}));
document.querySelectorAll('th .sort').forEach(button=>button.addEventListener('click',()=>{const th=button.closest('th'),table=th.closest('table'),index=th.cellIndex,asc=th.getAttribute('aria-sort')!=='ascending';for(const h of table.querySelectorAll('th')){h.removeAttribute('aria-sort');h.querySelector('span').textContent='↕';}th.setAttribute('aria-sort',asc?'ascending':'descending');button.querySelector('span').textContent=asc?'↑':'↓';const rows=[...table.tBodies[0].rows];rows.sort((a,b)=>(asc?1:-1)*a.cells[index].textContent.trim().localeCompare(b.cells[index].textContent.trim(),'de',{numeric:true}));rows.forEach(r=>table.tBodies[0].append(r));}));
const consentToken=document.querySelector('form input[name="token"]');
if(consentToken&&/^#[a-f0-9]{64}$/.test(location.hash)){
  consentToken.value=location.hash.slice(1);
  history.replaceState(null,'',location.pathname+location.search);
}
document.querySelectorAll('form:has(input[name="action"][value="public_question"])').forEach(form=>{
  const first=form.querySelector('[data-step="1"]'),second=form.querySelector('[data-step="2"]'),next=form.querySelector('.step-next'),back=form.querySelector('.step-back'),submit=form.querySelector('.actions');
  if(!first||!second||!next||!back||!submit)return;
  const validateFirst=()=>[...first.querySelectorAll('input,select,textarea')].every(el=>el.reportValidity());
  const show=step=>{first.hidden=step!==1;second.hidden=step!==2;submit.hidden=step!==2;};
  next.hidden=false;back.hidden=false;show(1);
  next.addEventListener('click',()=>{if(validateFirst()){show(2);second.querySelector('input,select,textarea')?.focus();}});
  back.addEventListener('click',()=>{show(1);first.querySelector('input')?.focus();});
  form.addEventListener('submit',e=>{if(second.hidden){e.preventDefault();if(validateFirst())show(2);}else if([...first.querySelectorAll('input,select,textarea')].some(el=>!el.checkValidity())){e.preventDefault();show(1);validateFirst();}});
});
