const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const path=require('node:path');
const src=fs.readFileSync(path.join(__dirname,'../public/assets/portal.js'),'utf8');
const sandbox={document:{querySelectorAll:()=>[],querySelector:()=>null,getElementById:()=>null,addEventListener:()=>{},body:{}},window:{addEventListener:()=>{}},MutationObserver:class{observe(){}},location:{hash:''},setTimeout:()=>{},console,TextEncoder};
vm.createContext(sandbox);vm.runInContext(src,sandbox);
let count=0;function check(expr,expected){assert.deepEqual(vm.runInContext(expr,sandbox),expected,expr);count++;}
check("r52DateParse('29.02.2028')",'2028-02-29');check("r52DateParse('29.02.2027')",null);check("r52DateParse('31.04.2027')",null);check("r52DateParse('1.2.2027')",'2027-02-01');check("r52DateParse('2027-02-01')",'2027-02-01');check("r52DateParse('2027-99-31')",null);check("r52DateParse('')",null);check("r52DateLabel('2027-01-04')",'04.01.2027');check("r52DateLabel('invalid')",'');check("sortKey('31.12.2026 12:00')",'2026-12-31 12:00');check("sortKey('01.01.2027 09:00')",'2027-01-01 09:00');check("sortKey('Markus Wacker')",'Markus Wacker');check("contrast('#ffffff','#000000')",21);check("contrast('#ffffff','#ffffff')",1);check("readable('#ffffff','#fffffe')",'#000000');check("readable('#000000','#000001')",'#ffffff');check("contrast(heroColor('#ffffff'),'#ffffff')>=4.5",true);
check("sortKey('11.01.2027 11:58:37')",'2027-01-11 11:58:37');
check("sortKey('11.01.2027 11:58:02') < sortKey('11.01.2027 11:58:37')",true);
check("sortKey('11.01.2027 11:59:59') < sortKey('11.01.2027 12:00:00')",true);
check("sortKey('11.01.2027, 11:30 (Abgesagt)')",'2027-01-11 11:30');
check("sortKey('11.01.2027 · 11:30 – 12:00')",'2027-01-11 11:30');
console.log('PASS '+count+' JavaScript-Logikprüfungen (Node, DOM-Testdoubles; kein Browser)');
const field=(column='')=>({value:'',dataset:{column},handlers:{},addEventListener(ev,fn){this.handlers[ev]=fn;},setCustomValidity(x){this.error=x;},attributes:{},setAttribute(k,v){this.attributes[k]=v;},removeAttribute(k){delete this.attributes[k];},reportValidity(){return !this.error;},fire(event='change'){this.handlers[event]?.();}});
const s=field(), col=field(), val=field(), status=field('2'), host=field('1'), from=field(), to=field(), apply=field(), reset=field(), counter={textContent:''};
const rows=[['11.01.2027','Markus','Aktiv','Bearbeiten'],['18.01.2027','Alex','Entwurf','Bearbeiten'],['02.02.2027','Markus','Entwurf','Bearbeiten']].map(values=>({hidden:false,hasAttribute:()=>false,cells:values.map((textContent,i)=>({textContent,classList:{contains:x=>i===3&&x==='action-cell'}}))}));
const body={rows:rows.slice(),append(row){this.rows=this.rows.filter(r=>r!==row);this.rows.push(row);},insertRow(){
 const row={hidden:false,dataset:{},cells:[],hasAttribute(k){return k==='data-empty'&&Object.hasOwn(this.dataset,'empty')},insertCell(){const cell={textContent:''};this.cells.push(cell);return cell;},remove(){body.rows=body.rows.filter(r=>r!==this);}};this.rows.push(row);return row;
}},table={tBodies:[body],tHead:{rows:[{cells:rows[0].cells}]},handlers:{},addEventListener(k,fn){this.handlers[k]=fn;},querySelectorAll:()=>[],querySelector:k=>k==='tbody tr[data-empty]'?body.rows.find(r=>r.hasAttribute('data-empty')):null};
const sel={'.table-search':s,'.table-column':col,'.table-column-value':val,'.table-counter':counter,'.table-filter-dates':{dataset:{dateColumn:'0'}},'.table-date-from':from,'.table-date-to':to,'.table-reset':reset};
let activePager=null;
const toolbar={...field(),parentElement:{querySelector:()=>activePager},nextElementSibling:{querySelector:()=>table},querySelector:k=>sel[k],querySelectorAll:k=>k==='.table-quick'?[status,host]:k==='.table-apply'?[apply]:[]};
vm.runInNewContext(src.slice(src.indexOf("document.querySelectorAll('.table-tools').forEach"),src.indexOf('// The portal displays local dates')),{document:{querySelectorAll:()=>[toolbar]}});
function visible(n){assert.equal(body.rows.filter(r=>!r.hidden&&!r.hasAttribute('data-empty')).length,n);assert.equal(counter.textContent,n+' von 3 Einträgen');count++;}
apply.fire('click');visible(3);
val.value=' Mark ';val.fire('input');visible(0);
assert.equal(col.attributes['aria-invalid'],'true');assert.match(col.error,/Spalte/);
col.value='1';col.fire();visible(2);assert.equal(col.attributes['aria-invalid'],undefined);
reset.fire('click');visible(3);
status.value='Entwurf';status.fire();visible(2);
host.value='Markus';host.fire();visible(1);
from.value='2027-02-01';from.fire();visible(1);
to.value='2027-01-31';to.fire();assert.match(to.error,/Bis-Datum/);visible(0);count++;
reset.fire('click');visible(3);assert.equal(to.error,'');count++;
from.r52Display={validity:{valid:false},dataset:{},matches:selector=>selector==='.r52-date-display'};
toolbar.handlers.input({target:from.r52Display});visible(0);
assert.match(table.querySelector('tbody tr[data-empty]').cells[0].textContent,/gültiges Datum/);
delete from.r52Display;from.fire();visible(3);
s.value='Alex';s.fire('input');visible(1);
s.value='Bearbeiten';s.fire('input');visible(0);assert.match(table.querySelector('tbody tr[data-empty]').cells[0].textContent,/Keine Einträge entsprechen/);count++;
reset.fire('click');col.value='1';val.value='Mark';val.fire('input');visible(2);
body.rows.reverse();reset.fire('click');assert.deepEqual(body.rows,rows);count++;
// Exercise the same component with pagination enabled, without changing
// the existing small-table filter tests above.
const previous=Object.assign(field(),{disabled:false,focus(){this.focused=true;}}),following=Object.assign(field(),{disabled:false,focus(){this.focused=true;}}),range={textContent:''};
activePager={hidden:true,dataset:{pageSize:'2'},querySelector:k=>({'.table-prev':previous,'.table-next':following,'.table-page-range':range})[k]};
vm.runInNewContext(src.slice(src.indexOf("document.querySelectorAll('.table-tools').forEach"),src.indexOf('// The portal displays local dates')),{document:{querySelectorAll:()=>[toolbar]}});
assert.deepEqual(rows.map(r=>r.hidden),[false,false,true]);assert.equal(activePager.hidden,false);assert.equal(previous.disabled,true);count++;
following.fire('click');assert.deepEqual(rows.map(r=>r.hidden),[true,true,false]);assert.equal(following.disabled,true);assert.match(range.textContent,/3–3 von 3/);count++;
s.value='Markus';s.fire('input');assert.deepEqual(rows.map(r=>r.hidden),[false,true,false]);assert.equal(activePager.hidden,true);assert.equal(counter.textContent,'2 von 3 Einträgen');count++;
reset.fire('click');body.rows.reverse();table.handlers['table-sorted']();assert.deepEqual(rows.map(r=>r.hidden),[true,false,false]);count++;
reset.fire('click');assert.deepEqual(body.rows,rows);assert.deepEqual(rows.map(r=>r.hidden),[false,false,true]);count++;
const tree={hidden:false},button={textContent:'⌃',attrs:{'aria-controls':'tree','aria-expanded':'true'},getAttribute(k){return this.attrs[k]},setAttribute(k,v){this.attrs[k]=v},addEventListener(k,f){this.click=f}};
const treeStart=src.indexOf("document.querySelectorAll('.dn-tree-toggle')");
const treeEnd=src.indexOf('\n}));',treeStart);
assert(treeStart>=0 && treeEnd>treeStart,'Navigation event handler missing');
vm.runInNewContext(src.slice(treeStart,treeEnd+5),{document:{querySelectorAll:()=>[button],getElementById:()=>tree}});
button.click();assert.equal(tree.hidden,true);assert.equal(button.attrs['aria-expanded'],'false');count++;
button.click();assert.equal(tree.hidden,false);assert.equal(button.attrs['aria-expanded'],'true');count++;
{
 const storage=new Map();
 const ctx={location:{pathname:'/',search:'?public=1'},sessionStorage:{getItem:k=>storage.get(k),setItem:(k,v)=>storage.set(k,v)},history:{state:{keep:7},replaceState(v){this.state=v}}};
 vm.runInNewContext(src.slice(src.indexOf('function allowCountdownRefresh('),src.indexOf('for(const timer of document.querySelectorAll(\'.count')),ctx);
 const refresh=(state='live',now=100000)=>ctx.allowCountdownRefresh(80,120,state,now);
 assert.equal(refresh(),true);assert.equal(refresh(),false);
 ctx.location.search='?public=2&extra=ignore';assert.equal(refresh(),true);
 assert.equal([...storage.keys()].some(k=>k.includes('ignore')),false);
 ctx.location.search='?public=2';assert.equal(refresh(),false);
 Object.defineProperty(ctx,'sessionStorage',{get(){throw Error('blocked')}});
 assert.equal(refresh('ended'),true);assert.equal(ctx.history.state.keep,7);
 assert.equal(refresh('ended'),false);assert.equal(refresh('ended',160001),true);
 ctx.history.replaceState=()=>{throw Error('blocked')};assert.equal(refresh(),false);
 count+=10;
}
console.log('PASS '+count+' JavaScript-Logikprüfungen gesamt (einschließlich Filter, Reset, Datumsbereich und Menübaum; kein Browser)');
