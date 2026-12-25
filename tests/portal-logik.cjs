const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const path=require('node:path');
const src=fs.readFileSync(path.join(__dirname,'../public/assets/portal.js'),'utf8');
const sandbox={document:{querySelectorAll:()=>[],querySelector:()=>null,getElementById:()=>null,addEventListener:()=>{},body:{}},window:{addEventListener:()=>{}},MutationObserver:class{observe(){}},location:{hash:''},setTimeout:()=>{},console,TextEncoder};
vm.createContext(sandbox);vm.runInContext(src,sandbox);
let count=0;function check(expr,expected){assert.deepEqual(vm.runInContext(expr,sandbox),expected,expr);count++;}
check("r52DateParse('29.02.2028')",'2028-02-29');check("r52DateParse('29.02.2027')",null);check("r52DateParse('31.04.2027')",null);check("r52DateParse('1.2.2027')",'2027-02-01');check("r52DateParse('2027-02-01')",'2027-02-01');check("r52DateParse('2027-99-31')",null);check("r52DateParse('')",null);check("r52DateLabel('2027-01-04')",'04.01.2027');check("r52DateLabel('invalid')",'');check("sortKey('31.12.2026 12:00')",'2026-12-31 12:00');check("sortKey('01.01.2027 09:00')",'2027-01-01 09:00');check("sortKey('Markus Wacker')",'Markus Wacker');check("contrast('#ffffff','#000000')",21);check("contrast('#ffffff','#ffffff')",1);check("readable('#ffffff','#fffffe')",'#000000');check("readable('#000000','#000001')",'#ffffff');check("contrast(heroColor('#ffffff'),'#ffffff')>=4.5",true);
console.log('PASS '+count+' JavaScript-Logikprüfungen (Node, DOM-Testdoubles; kein Browser)');
const field=(column='')=>({value:'',dataset:{column},handlers:{},addEventListener(ev,fn){this.handlers[ev]=fn;},setCustomValidity(x){this.error=x;},fire(event='change'){this.handlers[event]?.();}});
const s=field(), col=field(), val=field(), status=field('2'), host=field('1'), from=field(), to=field(), apply=field(), reset=field(), counter={textContent:''};
const rows=[['11.01.2027','Markus','Aktiv','Bearbeiten'],['18.01.2027','Alex','Entwurf','Bearbeiten'],['02.02.2027','Markus','Entwurf','Bearbeiten']].map(values=>({hidden:false,hasAttribute:()=>false,cells:values.map((textContent,i)=>({textContent,classList:{contains:x=>i===3&&x==='action-cell'}}))}));
const body={rows:rows.slice(),append(row){this.rows=this.rows.filter(r=>r!==row);this.rows.push(row);},insertRow(){
 const row={hidden:false,dataset:{},cells:[],hasAttribute(k){return k==='data-empty'&&Object.hasOwn(this.dataset,'empty')},insertCell(){const cell={textContent:''};this.cells.push(cell);return cell;},remove(){body.rows=body.rows.filter(r=>r!==this);}};this.rows.push(row);return row;
}},table={tBodies:[body],tHead:{rows:[{cells:rows[0].cells}]},querySelectorAll:()=>[],querySelector:k=>k==='tbody tr[data-empty]'?body.rows.find(r=>r.hasAttribute('data-empty')):null};
const sel={'.table-search':s,'.table-column':col,'.table-column-value':val,'.table-counter':counter,'.table-filter-dates':{dataset:{dateColumn:'0'}},'.table-date-from':from,'.table-date-to':to,'.table-reset':reset};
const toolbar={nextElementSibling:{querySelector:()=>table},querySelector:k=>sel[k],querySelectorAll:k=>k==='.table-quick'?[status,host]:k==='.table-apply'?[apply]:[]};
vm.runInNewContext(src.slice(src.indexOf("document.querySelectorAll('.table-tools').forEach"),src.indexOf('// The portal displays local dates')),{document:{querySelectorAll:()=>[toolbar]}});
function visible(n){assert.equal(body.rows.filter(r=>!r.hidden&&!r.hasAttribute('data-empty')).length,n);assert.equal(counter.textContent,n+' von 3 Einträgen');count++;}
apply.fire('click');visible(3);
status.value='Entwurf';status.fire();visible(2);
host.value='Markus';host.fire();visible(1);
from.value='2027-02-01';from.fire();visible(1);
to.value='2027-01-31';to.fire();assert.match(to.error,/Bis-Datum/);count++;
reset.fire('click');visible(3);assert.equal(to.error,'');count++;
s.value='Alex';s.fire('input');visible(1);
s.value='Bearbeiten';s.fire('input');visible(0);assert.match(table.querySelector('tbody tr[data-empty]').cells[0].textContent,/Keine Einträge entsprechen/);count++;
reset.fire('click');col.value='1';val.value='Mark';val.fire('input');visible(2);
body.rows.reverse();reset.fire('click');assert.deepEqual(body.rows,rows);count++;
const tree={hidden:false},button={textContent:'⌃',attrs:{'aria-controls':'tree','aria-expanded':'true'},getAttribute(k){return this.attrs[k]},setAttribute(k,v){this.attrs[k]=v},addEventListener(k,f){this.click=f}};
vm.runInNewContext(src.slice(src.indexOf("document.querySelectorAll('.dn-tree-toggle')"),src.indexOf("// Authentication appearance")),{document:{querySelectorAll:()=>[button],getElementById:()=>tree}});
button.click();assert.equal(tree.hidden,true);assert.equal(button.attrs['aria-expanded'],'false');count++;
button.click();assert.equal(tree.hidden,false);assert.equal(button.attrs['aria-expanded'],'true');count++;
console.log('PASS '+count+' JavaScript-Logikprüfungen gesamt (einschließlich Filter, Reset, Datumsbereich und Menübaum; kein Browser)');
