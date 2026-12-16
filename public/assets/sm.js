'use strict';
document.addEventListener('DOMContentLoaded',()=>{
  const params=new URLSearchParams(location.search);
  const collator=new Intl.Collator('de',{numeric:true,sensitivity:'base'});
  for(const box of document.querySelectorAll('[data-table]')){
    const table=box.querySelector('table'),body=table.tBodies[0],query=box.querySelector('[data-filter]'),col=box.querySelector('[data-column]'),count=box.querySelector('[data-count]');
    if(params.get('q'))query.value=params.get('q');
    function filter(){let n=0;const q=query.value.toLocaleLowerCase('de');for(const r of body.rows){const target=col.value===''?r.textContent:r.cells[Number(col.value)]?.textContent||'';r.hidden=!target.toLocaleLowerCase('de').includes(q);if(!r.hidden)n++;}count.textContent=n+' von '+body.rows.length+' Einträgen';box.querySelector('.sm-empty').hidden=n!==0;}
    query.addEventListener('input',filter); col.addEventListener('change',filter);box.querySelector('[data-clear]').addEventListener('click',()=>{query.value='';col.value='';filter();});
    for(const b of table.querySelectorAll('[data-sort]'))b.addEventListener('click',()=>{
      const i=Number(b.dataset.sort),th=b.closest('th'),dir=th.getAttribute('aria-sort')==='ascending'?-1:1;
      for(const h of table.querySelectorAll('[aria-sort]')){h.setAttribute('aria-sort','none');h.querySelector('span').textContent='↕';}th.setAttribute('aria-sort',dir===1?'ascending':'descending');b.querySelector('span').textContent=dir===1?'↑':'↓';
      [...body.rows].sort((a,c)=>dir*collator.compare(a.cells[i]?.dataset.sortValue??a.cells[i]?.textContent??'',c.cells[i]?.dataset.sortValue??c.cells[i]?.textContent??'')).forEach(r=>body.append(r));filter();
    });filter();
  }
  for(const form of document.querySelectorAll('form[data-confirm]'))form.addEventListener('submit',ev=>{if(!confirm(form.dataset.confirm))ev.preventDefault();});
  const menu=document.querySelector('[data-menu]');if(menu)menu.addEventListener('click',()=>{const open=document.body.classList.toggle('sm-menu-open');menu.setAttribute('aria-expanded',String(open));});
  for(const b of document.querySelectorAll('[data-move]'))b.addEventListener('click',()=>{const row=b.closest('[data-module-row]');const other=b.dataset.move==='up'?row.previousElementSibling:row.nextElementSibling;if(other&&other.matches('[data-module-row]')){if(b.dataset.move==='up')other.before(row);else other.after(row);}b.focus();});
  for(const f of document.querySelectorAll('[data-question]')){
    const next=f.querySelector('[data-next]'),first=f.querySelector('[data-question-text]'),details=f.querySelector('[data-details]');details.hidden=true;next.hidden=false;
    next.addEventListener('click',()=>{if(first.reportValidity()){details.hidden=false;next.hidden=true;details.querySelector('input').focus();}});
  }
  for(const el of document.querySelectorAll('[data-countdown]')){
    const update=()=>{const now=Math.floor(Date.now()/1000),start=Number(el.dataset.countdown),end=Number(el.dataset.end);
      if(now>=end){el.textContent='Sprechstunde beendet. Bitte Seite aktualisieren.';return;}
      if(now>=start){el.textContent='Die Sprechstunde läuft jetzt.';return;}
      const minutes=Math.ceil((start-now)/60),days=Math.floor(minutes/1440),hours=Math.floor((minutes%1440)/60),mins=minutes%60;
      el.textContent='Noch '+(days?days+(days===1?' Tag, ':' Tage, '):'')+(hours?hours+' Std. ':'')+mins+' Min.';
    };update();setInterval(update,15000);
  }
  function theme(){const mode=document.documentElement.dataset.themeMode;document.documentElement.dataset.theme=mode==='system'?(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):mode;}
  theme();matchMedia('(prefers-color-scheme: dark)').addEventListener('change',theme);
});
