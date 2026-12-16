const fs=require('fs'),vm=require('vm');
const env=vm.createContext({console,Intl,Date,JSON,URL});
vm.runInContext(fs.readFileSync('r08/extracted_script1.js','utf8'),env);
const out=vm.runInContext(`(()=>{const views={},dialogs={};for(const [r,m] of [['Administrator',1],['Berater',2],['Leser',3]]){role=r;me=m;for(const [key,fn] of Object.entries(pages)){selectedPage=key;questionId=null;calendarUser=m;if(allowed(key))views[r+'/'+key]=fn();}for(const q of owned(db.questions)){selectedPage='questions';questionId=q.id;views[r+'/question-'+q.id]=questionDetail(q.id);}orgExpanded=true;views[r+'/nav']=navMarkup(menu.filter(x=>x[3]!=='admin'||isAdmin()));}role='Administrator';me=1;selectedPage='dashboard';questionId=null;
dialog=(title,html,save,label)=>{dialogs[title]=html;};for(const [a,id] of [['session','1'],['session-type','1'],['absence','1'],['hours','1'],['hours',''],['contact','1'],['user','1'],['topic','1'],['holiday','2027-01-01'],['period',''],['school','1'],['reminder-edit','1']])edit(a,id);
// Simulate the minimal form interfaces used when opening the booking dialog.
const slotElement={innerHTML:''}; const formMock={addEventListener(){},querySelector(){return slotElement;}};
globalThis.document={getElementById(){return {querySelector(){return formMock;}}}};
globalThis.FormData=class{*[Symbol.iterator](){yield ['advisor','1'];yield ['date','2027-01-13'];yield ['topic','KI im Unternehmen'];yield ['time','16:00'];}};
edit('booking','1');edit('booking','');
dialogs['Beratungstermin Details']=bookingDetail(db.bookings[0]);
return {views,dialogs};})()`,env);
fs.writeFileSync('r08/rendered-fragments.json',JSON.stringify(out,null,2));
