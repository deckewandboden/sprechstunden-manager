<?php
declare(strict_types=1);
namespace SM;
use PDO;
use DateTimeImmutable;
function orgWorktimePanel(PDO $p,array $u,array $days): string {
    if(!admin($u))return '';
    $list=[];foreach(rows($p,'SELECT * FROM sm_org_worktime ORDER BY weekday') as $x)$list[]=[$days[$x['weekday']],substr($x['starts'],0,5),substr($x['ends'],0,5),$x['pause_start']?substr($x['pause_start'],0,5).' – '.substr($x['pause_end'],0,5):'–',raw(linkBtn('Bearbeiten','worktime',['org_day'=>$x['weekday']]).actionForm('worktime','delete-org-worktime',0,'Löschen',true,['weekday'=>$x['weekday']]))];
    $day=isset($_GET['org_day'])?integer($_GET,'org_day',1,7):1;$v=one($p,'SELECT * FROM sm_org_worktime WHERE weekday=?',[$day]);
    $f=formStart('worktime','save-org-worktime').selectField('weekday','Wochentag',$days,$day).field('starts','Beginn',substr($v['starts']??'09:00',0,5),'time').field('ends','Ende',substr($v['ends']??'17:00',0,5),'time').field('pause_start','Pausenbeginn',substr($v['pause_start']??'',0,5),'time',false).field('pause_end','Pausenende',substr($v['pause_end']??'',0,5),'time',false).formEnd();
    return panel('Organisationsweiter Wochenplan',table(['Wochentag','Von','Bis','Pause','Aktionen'],$list,'org-worktime').$f);
}
function periodPanels(PDO $p,array $u): string {
    $region=calendarRegion($p);$options=regions();$kinds=['holiday'=>'Feiertag','school'=>'Schulferien (Information)','closure'=>'Betriebsferien / Sperrtag'];
    $id=isset($_GET['period'])?integer($_GET,'period',0):0;$v=$id?(one($p,'SELECT * FROM sm_calendar_periods WHERE id=?',[$id])??throw new InputError('Zeitraum fehlt.')):[];
    $list=[];foreach(rows($p,'SELECT * FROM sm_calendar_periods ORDER BY starts,id') as $x){
        $active=$x['region']===''||$x['region']===$region;
        $list[]=[$x['starts'],$x['ends'],$x['title'],$x['region']?($options[$x['region']]??$x['region']):'Alle Standorte',$kinds[$x['kind']],raw(pill($x['kind']==='school'?'Informativ':($active?'Blockiert':'Andere Region'),$x['kind']==='school'?'':($active?'warn':'off'))),raw(linkBtn('Bearbeiten','closed',['period'=>$x['id']]).actionForm('closed','delete-period',(int)$x['id'],'Löschen',true))];
    }
    $form=formStart('closed','save-period').hidden('id',$id).selectField('kind','Art',$kinds,$v['kind']??'closure').selectField('region','Geltungsbereich',[''=>'Alle Standorte']+array_filter($options,fn($k)=>$k!=='',ARRAY_FILTER_USE_KEY),$v['region']??'').field('starts','Von',$v['starts']??gmdate('Y-m-d'),'date').field('ends','Bis einschließlich',$v['ends']??gmdate('Y-m-d'),'date').field('title','Bezeichnung',$v['title']??'').field('source','Quelle (HTTPS, optional)',$v['source']??'','url',false).formEnd('Speichern','closed');
    $regionForm=formStart('closed','save-region').selectField('region','Bundesland',$options,$region).formEnd('Bundesland speichern');
    $select=array_filter($options,fn($k)=>$k!=='',ARRAY_FILTER_USE_KEY);
    $holiday=formStart('closed','import-holidays').selectField('region','Bundesland',$select,$region).field('year','Kalenderjahr',max(2026,(int)gmdate('Y')),'number',true,'min="2026" max="2035"').tick('confirm_import','Landesweite Feiertage geprüft; örtliche und einmalige Sondertage separat erfassen.').formEnd('Feiertage berechnen & importieren');
    $school=formStart('closed','import-school',[],true).selectField('region','Bundesland der Datei',$select,$region).field('ics','KMK-Ferienkalender (.ics)','','file',true,'accept=".ics,text/calendar"').formEnd('Schulferien importieren');
    return panel('Bundesland der Organisation',$regionForm.'<p>Nur gespeicherte landesweite und manuelle Sperrtage der gewählten Region blockieren Termine. Schulferien sind nie automatisch arbeitsfrei.</p>')
      .panel('Feiertage & Schulferien importieren','<p>Landesweite wiederkehrende Feiertage werden berechnet. Örtliche Sonderfälle (z. B. Bayern, Sachsen/Thüringen) und Gesetzesänderungen separat abgleichen. <a href="https://www.dgb.de/service/ratgeber/feiertage/" target="_blank" rel="noopener noreferrer">Feiertagsübersicht</a></p>'.$holiday.'<p><a href="https://www.kmk.org/service/ferienregelung/ferienkalender.html" target="_blank" rel="noopener noreferrer">Offiziellen Ferienkalender der KMK herunterladen</a>. Die Datei des richtigen Bundeslands auswählen. Der Import ergänzt Einträge; bei geänderten Ferienterminen alte Einträge bearbeiten oder löschen.</p>'.$school)
      .panel('Kalenderzeiträume',table(['Von','Bis','Bezeichnung','Region','Art','Wirkung','Aktionen'],$list,'calendar-periods'))
      .panel($id?'Zeitraum bearbeiten':'Zeitraum anlegen',$form);
}
function seriesPanel(PDO $p,array $u,array $types,array $opts): string {
    if(!admin($u))return '';
    $list=[];foreach(rows($p,'SELECT s.*,t.title,u.name FROM sm_series s JOIN sm_types t ON t.id=s.type_id JOIN sm_users u ON u.id=s.advisor_id ORDER BY first_day DESC,id DESC') as $x){
        $list[]=[$x['title'],$x['name'],$x['first_day'],$x['last_day'],$x['every_weeks'].' W. ',substr($x['starts'],0,5).' – '.substr($x['ends'],0,5),raw(linkBtn('Termine & Ausnahmen','sessions',['series'=>$x['id']]).actionForm('sessions','remove-series',(int)$x['id'],'Serie entfernen',true))];
    }
    $h=panel('Terminserien',table(['Typ','Standardberater','Von','Bis','Intervall','Uhrzeit','Aktionen'],$list,'series'));
    if(isset($_GET['series'])){$id=integer($_GET,'series');$list=[];foreach(rows($p,'SELECT d.*,s.status,s.starts_at,s.ends_at,u.name FROM sm_series_days d LEFT JOIN sm_sessions s ON s.id=d.session_id LEFT JOIN sm_users u ON u.id=s.advisor_id WHERE d.series_id=? ORDER BY d.day',[$id]) as $x)$list[]=[$x['day'],$x['starts_at']?localString($p,$x['starts_at']):'–',$x['name']??'–',raw(pill($x['status']?statusLabel($x['status']):($x['result']==='blocked'?'Übersprungen':'Entfernt'),$x['status']==='scheduled'?'good':'warn')),$x['note'],raw($x['session_id']?linkBtn('Termin öffnen','sessions',['id'=>$x['session_id']]):'')];$h.=panel('Seriendetails',table(['Serientag','Aktueller Beginn','Berater','Status','Hinweis','Aktionen'],$list,'series-details'));}
    if(!$types||!$opts)return $h;
    $d=new DateTimeImmutable('next Monday',zone($p));
    $f=formStart('sessions','create-series').selectField('type_id','Sprechstundentyp',$types).selectField('advisor_id','Standardberater',$opts).field('first_day','Erster Termin',$d->format('Y-m-d'),'date').field('last_day','Letzter möglicher Termin',$d->modify('+12 weeks')->format('Y-m-d'),'date').selectField('every_weeks','Intervall',[1=>'Wöchentlich',2=>'Alle 2 Wochen',3=>'Alle 3 Wochen',4=>'Alle 4 Wochen'],1).field('start','Beginn','11:00','time').field('end','Ende','12:00','time').field('location','Ort / Raum','','text',false).tick('skip_blocked','Nicht verfügbare Tage überspringen und im Serienprotokoll anzeigen.').formEnd('Serie erstellen','sessions');
    return $h.panel('Terminserie anlegen','<p>Erstellt bis zu ein Jahr im Voraus einzelne Sprechstunden mit Urlaub/Krankheit, Vertretung, Feiertagen, Arbeitszeit und – falls aktiviert – Outlook-Belegung. Keine Teams-Links oder Einladungen werden automatisch erstellt. Ohne Auswahl „überspringen“ wird bei einem Konflikt die gesamte Serie abgelehnt.</p>'.$f);
}
function reschedulePanel(PDO $p,array $u): string {
    if(!isset($_GET['move']))return '';$id=integer($_GET,'move');$b=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$id])??throw new InputError('Buchung fehlt.');needWrite($u);own($u,(int)$b['advisor_id']);
    if($b['status']==='cancelled'||$b['starts_at']<=gmdate('Y-m-d H:i:s')||$b['sync_status']!=='local'||graphJobStatus($p,$id))throw new InputError('Nur bevorstehende lokale Termine ohne externen Vorgang sind umbuchbar.');
    $d=(new DateTimeImmutable($b['starts_at'],utc()))->setTimezone(zone($p));$opts=advisorOptions($p,$u);
    return panel('Beratungstermin umbuchen / neu zuweisen','<p>Neue Zeit und Berater werden serverseitig geprüft. Der Status wird wieder „Angefragt“. Es erfolgt kein automatischer Versand.</p>'.formStart('bookings','reschedule-booking').hidden('id',$id).selectField('advisor_id','Berater',$opts,$b['advisor_id']).field('date','Datum',$d->format('Y-m-d'),'date').field('time','Uhrzeit',$d->format('H:i'),'time').formEnd('Umbuchung speichern','bookings'));
}
