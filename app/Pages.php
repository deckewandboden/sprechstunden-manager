<?php
declare(strict_types=1);
namespace SM;
use PDO;
use DateTimeImmutable;
require_once __DIR__.'/PlanningView.php';

function advisorOptions(PDO $p,array $u,bool $includeNone=false): array {
    $q="SELECT id,name FROM sm_users WHERE enabled=1 AND role IN ('admin','advisor')";$args=[];
    if(!admin($u)){$q.=' AND id=?';$args[]=$u['id'];}
    $list=array_column(rows($p,$q.' ORDER BY name',$args),'name','id');return $includeNone?[0=>'Keine']+$list:$list;
}
function scoped(PDO $p,array $u,string $sql,string $field='advisor_id',array $a=[]): array {
    if(!admin($u)){$sql.=" WHERE $field=?";$a[]=$u['id'];}return rows($p,$sql,$a);
}
function getId(): int {return integer($_GET+['id'=>0],'id',0);}
function activeTypeOptions(PDO $p): array {return array_column(rows($p,'SELECT id,title FROM sm_types WHERE enabled=1 ORDER BY title'),'title','id');}
function activeTopicOptions(PDO $p,array $u): array {return array_column(rows($p,'SELECT id,title FROM sm_topics WHERE enabled=1'.(admin($u)?'':' AND advisor_id=?').' ORDER BY title',admin($u)?[]:[$u['id']]),'title','id');}
function statusLabel(string $s): string {return ['scheduled'=>'Geplant','cancelled'=>'Abgesagt','requested'=>'Angefragt','confirmed'=>'Lokal bestätigt','open'=>'Offen','working'=>'In Bearbeitung','done'=>'Erledigt','pending'=>'Bestätigung ausstehend','active'=>'Aktiv','paused'=>'Pausiert','withdrawn'=>'Widerrufen'][$s]??$s;}
function profileFields(array $v): string {
    return field('company','Unternehmen / Partner',$v['company']??'',required:false).field('job_title','Funktion',$v['job_title']??'',required:false).field('phone','Telefon (öffentlich)',$v['phone']??'','tel',false).field('public_email','Öffentliche E-Mail',$v['public_email']??'','email',false).field('website','Website',$v['website']??'','url',false).tick('public_contact','Kontaktdaten und Kurzprofil öffentlich freigeben',!empty($v['public_contact'])).area('bio','Kurzprofil',$v['bio']??'');
}
function imageEditor(array $u,string $kind,string $route,array $v): string {
    $id=(int)$v['id'];$label=$kind==='profile_image'?'Profilbild':'Öffentlicher Avatar';
    $preview=$kind==='profile_image'&&!empty($v[$kind])?'<img src="'.e(url('profile-image',['id'=>$id])).'" alt="">':'';
    if($kind==='avatar_image'&&!empty($v[$kind]))$preview='<img src="'.e(url('admin-avatar',['id'=>$id])).'" alt="">';
    $f=formStart($route,'image',['id'=>$id],true).hidden('id',$id).hidden('kind',$kind).'<div class="sm-upload">'.$preview.'</div>'.field('image',$label,'','file',true,'accept="image/png,image/jpeg,image/webp"').formEnd('Hochladen');
    return $f.(!empty($v[$kind])?actionForm($route,'image-remove',$id,'Bild entfernen',true,['kind'=>$kind]):'');
}
function dashboardPage(PDO $p,array $u): string {
    $stats=[];$q=admin($u)?[]:[$u['id']];$suffix=admin($u)?'':' AND advisor_id=?';
    if(moduleOn($p,'sessions')){
        $s=one($p,"SELECT starts_at FROM sm_sessions WHERE status='scheduled' AND ends_at>UTC_TIMESTAMP()".$suffix.' ORDER BY starts_at LIMIT 1',$q);
        $stats[]=['Nächste Sprechstunde',$s?localString($p,$s['starts_at']):'Kein Termin','sessions'];
    }
    if(moduleOn($p,'bookings'))$stats[]=['Offene Beratungsanfragen',(string)scalar($p,"SELECT COUNT(*) FROM sm_bookings WHERE status='requested'".$suffix,$q),'bookings'];
    if(moduleOn($p,'questions'))$stats[]=['Offene Fragen',(string)scalar($p,"SELECT COUNT(*) FROM sm_questions WHERE status<>'done'".$suffix,$q),'questions'];
    if(moduleOn($p,'contacts'))$stats[]=['Kontakte',count(contactsFor($p,$u)),'contacts'];
    $html=title('Dashboard','Übersicht über Sprechstunden, Beratungstermine und Kontakte.').'<div class="sm-grid">';
    foreach($stats as [$l,$v,$r])$html.='<a class="sm-stat" href="'.e(url($r)).'"><span>'.e($l).'</span><strong>'.e($v).'</strong></a>';
    $html.='</div>';
    if(moduleOn($p,'sessions'))$html.=panel('Nächste Sprechstunden',sessionsTable($p,$u,true),linkBtn('Alle Sprechstunden','sessions'));
    if(admin($u))$html.=panel('Systemstatus','<p>'.pill('Lokale PHP-/Datenbankanwendung','good').' '.pill(graphModeLabel(graphMode($p)),'warn').'</p><p>Beratungsanfragen und Microsoft-Konnektor haben getrennte Zustände. SMTP ist noch nicht angebunden.</p>',linkBtn('Systemdiagnose','system'));
    return $html;
}
function organizationPage(PDO $p,array $u): string {
    needAdmin($u);$s=settings($p);
    $f=formStart('organization','org').field('organization','Name der Organisation',$s['organization']).field('public_email','Öffentliche Kontakt-E-Mail',$s['public_email'],'email',false).field('phone','Telefon',$s['phone'],'tel',false).field('website','Website',$s['website'],'url',false).field('imprint','Impressum (HTTPS)',$s['imprint'],'url',false).field('privacy','Datenschutz (HTTPS)',$s['privacy'],'url',false).selectField('timezone','Zeitzone',['Europe/Berlin'=>'Deutschland / Berlin','Europe/Vienna'=>'Österreich / Wien','Europe/Zurich'=>'Schweiz / Zürich','UTC'=>'UTC'],$s['timezone']).field('accent','Landingpage-Markenfarbe',$s['accent'],'color').formEnd();
    $logos='';foreach(['logo'=>'Standardlogo','logo_dark'=>'Logo für dunkle Flächen'] as $k=>$label){$logos.='<div class="sm-upload">'.(!empty($s[$k])?'<img src="'.e(url('logo',['variant'=>$k==='logo_dark'?'dark':'light'])).'" alt="">':'').'</div>'.formStart('organization','logo',[],true).hidden('kind',$k).field('image',$label,'','file',true,'accept="image/png,image/jpeg,image/webp"').formEnd('Logo speichern').(!empty($s[$k])?actionForm('organization','logo-remove',0,'Entfernen',true,['kind'=>$k]):'');}
    return title('Organisation & Stammdaten').panel('Unternehmensdaten',$f).panel('Design & Branding',$logos);
}
function usersPage(PDO $p,array $u): string {
    needAdmin($u);$id=getId();$v=$id?userById($p,$id):['id'=>0,'role'=>'advisor','enabled'=>1];
    $list=[];foreach(rows($p,'SELECT id,name,login_email,role,enabled,company,phone FROM sm_users ORDER BY name') as $x){
        $list[]=[$x['name'],$x['company'],$x['login_email'],roleName($x['role']),raw(pill($x['enabled']?'Aktiv':'Gesperrt',$x['enabled']?'good':'off')),$x['phone'],raw(linkBtn('Bearbeiten','users',['id'=>$x['id']]).((int)$x['id']!==(int)$u['id']?actionForm('users','delete-user',(int)$x['id'],'Löschen',true):''))];
    }
    $f=formStart('users','save-user').hidden('id',$id).field('name','Name',$v['name']??'').field('login_email','Anmelde-E-Mail',$v['login_email']??'','email').selectField('role','Rolle',['admin'=>'Administrator','advisor'=>'Berater','reader'=>'Leser'],$v['role']).tick('enabled','Anmeldung aktiv',(bool)$v['enabled']).profileFields($v);
    if($id!==(int)$u['id'])$f.=field('new_password',$id?'Neues Passwort (optional)':'Initiales Passwort','','password',!$id,'autocomplete="new-password"');
    $f.=formEnd($id?'Änderungen speichern':'Benutzer anlegen','users');
    $h=title('Benutzer & Rollen','Anmeldung und persönliche bzw. öffentliche Stammdaten.',linkBtn('Benutzer anlegen','users',['id'=>0],'primary-button')).panel('Benutzer',table(['Name','Firma','Anmelde-E-Mail','Rolle','Status','Telefon','Aktionen'],$list,'users')).panel($id?'Benutzer bearbeiten':'Neuen Benutzer anlegen',$f);
    if($id)$h.=panel('Profilbild und Avatar',imageEditor($u,'profile_image','users',$v).imageEditor($u,'avatar_image','users',$v));
    return $h;
}
function profilePage(PDO $p,array $u): string {
    $f=formStart('profile','profile').field('name','Name',$u['name']).field('display_email','Anmelde-E-Mail',$u['login_email'],'email',false,'disabled').profileFields($u).selectField('theme','Darstellung',['system'=>'System','light'=>'Hell','dark'=>'Dunkel'],$u['theme']).formEnd();
    $pw=formStart('profile','password').field('current','Aktuelles Passwort','','password',true,'autocomplete="current-password"').field('password','Neues Passwort','','password',true,'autocomplete="new-password"').field('confirm','Wiederholung','','password',true,'autocomplete="new-password"').formEnd('Passwort ändern');
    return title('Meine Einstellungen','Persönliches Profil und Anmeldesicherheit.').panel('Profil',$f.imageEditor($u,'profile_image','profile',$u)).panel('Passwort',$pw).($u['role']!=='reader'?panel('Microsoft-365-Kalender',graphProfilePanel($p,$u)):'');
}
function modulesPage(PDO $p,array $u): string {
    needAdmin($u);$m=moduleMap($p);$h=formStart('modules','modules').'<div class="sm-modules">';
    foreach(moduleRegistry() as $code=>$d)$h.='<div class="sm-module">'.tick($code,$d[0],!empty($m[$code])).'<small>'.e($d[1]?'Benötigt: '.implode(', ',array_map(fn($x)=>moduleRegistry()[$x][0],$d[1])):'').'</small></div>';
    $h.='</div>'.formEnd();return title('Module','Deaktivierung blendet Funktionen aus und sperrt direkte Zugriffe. Daten bleiben erhalten.').panel('Verfügbare Module',$h);
}
function typesPage(PDO $p,array $u): string {
    needAdmin($u);needModule($p,'sessions');$id=getId();$v=$id?one($p,'SELECT * FROM sm_types WHERE id=?',[$id]):null;$opts=advisorOptions($p,$u);
    $list=[];foreach(rows($p,'SELECT t.*,u.name advisor FROM sm_types t JOIN sm_users u ON u.id=t.advisor_id ORDER BY t.title') as $x)$list[]=[$x['title'],$x['slug'],$x['advisor'],raw(pill($x['enabled']?'Aktiv':'Inaktiv',$x['enabled']?'good':'off')),raw(linkBtn('Bearbeiten','types',['id'=>$x['id']]).actionForm('types','delete-type',(int)$x['id'],'Löschen',true).(moduleOn($p,'landing')?linkBtn('Landingpage','landing-config',['id'=>$x['id']]):''))];
    $form=$opts?formStart('types','save-type').hidden('id',$id).field('title','Bezeichnung',$v['title']??'').field('slug','URL-Kennung',$v['slug']??'','text',true,'placeholder="offene-ki-sprechstunde"').selectField('advisor_id','Standardberater',$opts,$v['advisor_id']??'').tick('enabled','Aktiv',!$v||!empty($v['enabled'])).area('description','Beschreibung',$v['description']??'').formEnd('Speichern','types'):'<p>Bitte zuerst einen aktiven Berater anlegen.</p>';
    return title('Sprechstundentypen').panel('Typen',table(['Bezeichnung','URL-Kennung','Standardberater','Status','Aktionen'],$list,'types')).panel($id?'Typ bearbeiten':'Typ anlegen',$form);
}
function topicsPage(PDO $p,array $u): string {
    needAdmin($u);needModule($p,'bookings');$id=getId();$v=$id?one($p,'SELECT * FROM sm_topics WHERE id=?',[$id]):null;$opts=advisorOptions($p,$u);
    $list=[];foreach(rows($p,'SELECT t.*,u.name advisor FROM sm_topics t JOIN sm_users u ON u.id=t.advisor_id ORDER BY t.title') as $x)$list[]=[$x['title'],raw(e($x['duration']).' Min.',(string)$x['duration']),$x['advisor'],raw(pill($x['enabled']?'Aktiv':'Inaktiv',$x['enabled']?'good':'off')),raw(linkBtn('Bearbeiten','topics',['id'=>$x['id']]).actionForm('topics','delete-topic',(int)$x['id'],'Löschen',true))];
    $form=$opts?formStart('topics','save-topic').hidden('id',$id).field('title','Beratungsthema',$v['title']??'').field('duration','Dauer (Minuten)',$v['duration']??30,'number',true,'min="15" max="180" step="15"').selectField('advisor_id','Standardberater',$opts,$v['advisor_id']??'').tick('enabled','Aktiv',!$v||!empty($v['enabled'])).formEnd('Speichern','topics'):'<p>Bitte zuerst einen Berater anlegen.</p>';
    return title('Beratungsthemen').panel('Themen',table(['Thema','Dauer','Standardberater','Status','Aktionen'],$list,'topics')).panel($id?'Thema bearbeiten':'Thema anlegen',$form);
}
function worktimePage(PDO $p,array $u): string {
    needModule($p,'calendar');$opts=advisorOptions($p,$u);$who=isset($_GET['user_id'])?integer($_GET,'user_id'):(int)$u['id'];own($u,$who);$day=isset($_GET['weekday'])?integer($_GET,'weekday',1,7):1;
    $days=[1=>'Montag',2=>'Dienstag',3=>'Mittwoch',4=>'Donnerstag',5=>'Freitag',6=>'Samstag',7=>'Sonntag'];
    $list=[];foreach(scoped($p,$u,'SELECT w.*,u.name FROM sm_worktime w JOIN sm_users u ON u.id=w.user_id','w.user_id') as $x)$list[]=[$x['name'],$days[$x['weekday']],substr($x['starts'],0,5),substr($x['ends'],0,5),$x['pause_start']?substr($x['pause_start'],0,5).' – '.substr($x['pause_end'],0,5):'–',raw($u['role']==='reader'?'':linkBtn('Bearbeiten','worktime',['user_id'=>$x['user_id'],'weekday'=>$x['weekday']]).actionForm('worktime','delete-worktime',0,'Löschen',true,['user_id'=>$x['user_id'],'weekday'=>$x['weekday']]))];
    $h=title('Arbeitszeiten','Organisationsprofil oder individueller Wochenplan. Nicht eingetragene Tage sind arbeitsfrei.').orgWorktimePanel($p,$u,$days).panel('Gespeicherte individuelle Wochenprofile',table(['Berater','Wochentag','Von','Bis','Pause','Aktionen'],$list,'hours'));
    if($u['role']!=='reader'&&$opts){
        $effective=[];foreach($days as $n=>$label){$x=effectiveWorktime($p,$who,$n);$effective[]=[$label,$x?substr($x['starts'],0,5):'Arbeitsfrei',$x?substr($x['ends'],0,5):'–',$x&&!empty($x['pause_start'])?substr($x['pause_start'],0,5).' – '.substr($x['pause_end'],0,5):'–'];}
        $h.=panel('Wirksamer Wochenplan · '.($opts[$who]??''),(admin($u)?'<form method="get" action="index.php" class="sm-form">'.hidden('r','worktime').selectField('user_id','Berater anzeigen',$opts,$who).btn('Anzeigen','sm-secondary').'</form>':'').table(['Wochentag','Von','Bis','Pause'],$effective,'effective-hours').formStart('worktime','worktime-mode').selectField('user_id','Berater',$opts,$who).selectField('mode','Arbeitszeitmodell',['organization'=>'Organisation übernehmen','individual'=>'Individueller Wochenplan'],worktimeMode($p,$who)).formEnd('Modell speichern'));
        $v=effectiveWorktime($p,$who,$day);$h.=panel('Individuellen Arbeitstag bearbeiten','<p>Speichern aktiviert den individuellen Wochenplan des gewählten Beraters.</p>'.formStart('worktime','save-worktime').selectField('user_id','Berater',$opts,$who).selectField('weekday','Wochentag',$days,$day).field('starts','Beginn',substr($v['starts']??'09:00',0,5),'time').field('ends','Ende',substr($v['ends']??'17:00',0,5),'time').field('pause_start','Pausenbeginn',substr($v['pause_start']??'',0,5),'time',false).field('pause_end','Pausenende',substr($v['pause_end']??'',0,5),'time',false).formEnd());}
    return $h;
}
function absencesPage(PDO $p,array $u): string {
    needModule($p,'calendar');$id=getId();$v=$id?one($p,'SELECT * FROM sm_absences WHERE id=?',[$id]):null;if($v)own($u,(int)$v['user_id']);$opts=advisorOptions($p,$u);$rep=advisorOptions($p,['role'=>'admin'],true);
    $reason=['holiday'=>'Urlaub','ill'=>'Krank','other'=>'Sonstige'];$list=[];
    foreach(scoped($p,$u,'SELECT a.*,u.name advisor, r.name replacement FROM sm_absences a JOIN sm_users u ON u.id=a.user_id LEFT JOIN sm_users r ON r.id=a.replacement_id','a.user_id') as $x)$list[]=[$x['advisor'],$x['starts'],$x['ends'],$reason[$x['reason']],$x['replacement']??'–',raw($u['role']==='reader'?'':linkBtn('Bearbeiten','absences',['id'=>$x['id']]).actionForm('absences','delete-absence',(int)$x['id'],'Löschen',true))];
    $h=title('Abwesenheiten & Vertretung','Neue Termine verwenden eine verfügbare Vertretung. Bestehende Termine werden nur nach ausdrücklicher Freigabe und vollständiger Konfliktprüfung übertragen.').panel('Abwesenheiten',table(['Berater','Von','Bis','Art','Vertretung','Aktionen'],$list,'absences'));
    if($u['role']!=='reader'&&$opts)$h.=panel($id?'Abwesenheit bearbeiten':'Abwesenheit anlegen',formStart('absences','save-absence').hidden('id',$id).selectField('user_id','Berater',$opts,$v['user_id']??$u['id']).field('starts','Von',$v['starts']??gmdate('Y-m-d'),'date').field('ends','Bis',$v['ends']??gmdate('Y-m-d'),'date').selectField('reason','Art',$reason,$v['reason']??'holiday').(admin($u)?selectField('replacement_id','Vertretung',$rep,$v['replacement_id']??0):hidden('replacement_id',0)).(admin($u)?tick('transfer_local','Betroffene lokale Termine an Vertretung übertragen (keine externen Termine oder Links).'):'').formEnd('Speichern','absences'));
    return $h;
}
function closedPage(PDO $p,array $u): string {
    needAdmin($u);needModule($p,'calendar');$list=[];foreach(rows($p,'SELECT * FROM sm_closed_days ORDER BY day') as $x)$list[]=[$x['day'],$x['title'],raw(actionForm('closed','delete-closed',0,'Löschen',true,['day'=>$x['day']]))];
    return title('Feiertage & Ferien','Feiertage, informative Schulferien und arbeitsfreie Sondertage.').periodPanels($p,$u).panel('Sperrtage',table(['Datum','Bezeichnung','Aktionen'],$list,'closed')).panel('Sperrtag anlegen / ändern',formStart('closed','save-closed').field('day','Datum',gmdate('Y-m-d'),'date').field('title','Bezeichnung').formEnd());
}
function sessionsTable(PDO $p,array $u,bool $upcoming=false): string {
    $sql='SELECT s.*,t.title,u.name advisor FROM sm_sessions s JOIN sm_types t ON t.id=s.type_id JOIN sm_users u ON u.id=s.advisor_id';$where=[];$args=[];
    if(!admin($u)){$where[]='s.advisor_id=?';$args[]=$u['id'];}if($upcoming){$where[]="s.status='scheduled' AND s.ends_at>UTC_TIMESTAMP()";}
    $list=[];foreach(rows($p,$sql.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY s.starts_at LIMIT 1000',$args) as $x){
        $actions='';if($u['role']!=='reader'&&!$upcoming){if($x['status']==='scheduled')$actions=linkBtn('Bearbeiten','sessions',['id'=>$x['id']]).actionForm('sessions','cancel-session',(int)$x['id'],'Absagen',true);else $actions=actionForm('sessions','delete-session',(int)$x['id'],'Löschen',true);}
        $list[]=[$x['title'],raw(e(localString($p,$x['starts_at'])), $x['starts_at']),raw(e(localString($p,$x['ends_at'])),$x['ends_at']),$x['advisor'],raw(pill(statusLabel($x['status']),$x['status']==='scheduled'?'good':'off').($x['join_url']?pill('Link vorhanden'):'')),raw($actions)];
    }return table(['Sprechstundentyp','Beginn','Ende','Berater','Status','Aktionen'],$list,$upcoming?'next-sessions':'sessions');
}
function sessionsPage(PDO $p,array $u): string {
    needModule($p,'sessions');$id=getId();$v=$id?one($p,'SELECT * FROM sm_sessions WHERE id=?',[$id]):null;if($v)own($u,(int)$v['advisor_id']);
    $types=activeTypeOptions($p);$opts=advisorOptions($p,$u);$h=title('Sprechstunden','Einzeltermine und Serien mit Kalenderprüfung.').panel('Termine',sessionsTable($p,$u));
    if($u['role']!=='reader'){
        if(!$types||!$opts)$h.=panel('Neuer Termin','<p>Bitte zuerst Sprechstundentyp, Berater und Arbeitszeiten anlegen.</p>');
        else{
            $d=$v?(new DateTimeImmutable($v['starts_at'],utc()))->setTimezone(zone($p)):new DateTimeImmutable('tomorrow 11:00',zone($p));
            $end=$v?(new DateTimeImmutable($v['ends_at'],utc()))->setTimezone(zone($p)):$d->modify('+1 hour');
            $h.=panel($id?'Termin bearbeiten':'Neuen Termin anlegen',formStart('sessions','save-session').hidden('id',$id).selectField('type_id','Sprechstundentyp',$types,$v['type_id']??'').selectField('advisor_id','Berater / Vertretung',$opts,$v['advisor_id']??$u['id']).field('date','Datum',$d->format('Y-m-d'),'date').field('start','Beginn',$d->format('H:i'),'time').field('end','Ende',$end->format('H:i'),'time').field('join_url','Teilnahmelink (HTTPS)',$v['join_url']??'','url',false).field('location','Ort / Raum',$v['location']??'',required:false).formEnd('Speichern','sessions'));
        }
    }return $h.seriesPanel($p,$u,$types,$opts);
}
function contactFields(array $v=[]): string {return field('first_name','Vorname',$v['first_name']??'').field('last_name','Nachname',$v['last_name']??'').field('company','Firma / Organisation',$v['company']??'',required:false).field('email','E-Mail',$v['email']??'','email');}
function bookingPage(PDO $p,array $u): string {
    needModule($p,'bookings');$list=[];$opts=activeTopicOptions($p,$u);
    foreach(scoped($p,$u,'SELECT b.*,t.title,u.name advisor,c.first_name,c.last_name FROM sm_bookings b JOIN sm_topics t ON t.id=b.topic_id JOIN sm_users u ON u.id=b.advisor_id JOIN sm_contacts c ON c.id=b.contact_id','b.advisor_id') as $x){
        $act='';$sync=$x['sync_status'];$job=graphJobStatus($p,(int)$x['id']);$id=(int)$x['id'];$label=$sync==='synced'&&$x['status']==='confirmed'?'Outlook bestätigt':statusLabel($x['status']);
        if($u['role']!=='reader'){
            if($sync==='local'&&$x['status']!=='cancelled'&&!$job&&$x['starts_at']>gmdate('Y-m-d H:i:s'))$act.=linkBtn('Umbuchen','bookings',['move'=>$id]);
            if($sync==='local'&&$x['status']==='requested')$act.=actionForm('bookings','confirm-booking',$id,graphMode($p)==='write'?'Outlook-Einladung freigeben':'Lokal bestätigen',graphMode($p)==='write');
            if(in_array($sync,['local','synced'],true)){
                if($x['status']!=='cancelled')$act.=actionForm('bookings','cancel-booking',$id,'Absagen',true);else $act.=actionForm('bookings','delete-booking',$id,'Löschen',true);
            }
            if($job&&$job['status']==='failed')$act.=actionForm('bookings','graph-retry',$id,'Erneut versuchen').actionForm('bookings','graph-abandon',$id,'Auftrag verwerfen',true);
        }
        if($x['join_url']&&$sync==='synced'&&$x['status']==='confirmed')$act.='<a class="secondary-button" target="_blank" rel="noopener noreferrer" href="'.e($x['join_url']).'">Teams öffnen</a>';
        $syncLabel=match($sync){'local'=>'Lokal','pending'=>'Microsoft-Auftrag vorgemerkt','synced'=>'Outlook synchronisiert','error'=>$job&&$job['status']==='uncertain'?'Ausgang unklar – manuell prüfen':'Synchronisierung fehlgeschlagen',default=>$sync};
        if($job&&$job['result_code'])$syncLabel.=' · '.graphResultLabel($job['result_code']);
        $list[]=[$x['title'],$x['first_name'].' '.$x['last_name'],raw(e(localString($p,$x['starts_at'])),$x['starts_at']),$x['advisor'],raw(pill($label,$x['status']==='requested'?'warn':'good')),raw(pill($syncLabel,$sync==='synced'?'good':'warn')),raw($act)];
    }
    $h=title('Beratungstermine',graphModeLabel(graphMode($p)).'. Persönliche Anfragen werden bis zur erfolgreichen Outlook-Einladung nicht als extern bestätigt angezeigt.').panel('Termine',table(['Thema','Kontakt','Beginn','Berater','Status','Kalendersynchronisierung','Aktionen'],$list,'bookings'));
    $h.=reschedulePanel($p,$u);
    if($u['role']!=='reader'&&$opts){
        $topic=isset($_GET['topic'])?integer($_GET,'topic'):array_key_first($opts);if(!isset($opts[$topic]))$topic=array_key_first($opts);$date=isset($_GET['day'])?dateValue($_GET,'day'):(new DateTimeImmutable('tomorrow',zone($p)))->format('Y-m-d');$t=one($p,'SELECT * FROM sm_topics WHERE id=?',[$topic]);$availabilityError=false;try{$slots=$t?slots($p,$t,$date):[];}catch(GraphFailure){$slots=[];$availabilityError=true;}
        $f='<form method="get" class="sm-form" action="index.php">'.hidden('r','bookings').selectField('topic','Thema',$opts,$topic).field('day','Datum',$date,'date').btn('Verfügbarkeit prüfen','sm-secondary').'</form>';
        if($slots&&($assigned=effectiveAdvisor($p,(int)$t['advisor_id'],$date))&&(admin($u)||$assigned===(int)$u['id']))$f.='<p>Berater: '.e(counselor($p,$assigned)['name']).'</p>'.formStart('bookings','request-booking').hidden('topic',$topic).hidden('date',$date).hidden('expected_advisor',$assigned).selectField('time','Verfügbare Uhrzeit',array_combine($slots,$slots)).contactFields().formEnd('Termin vormerken');else $f.='<p>'.($availabilityError?'Outlook-Verfügbarkeit nicht prüfbar.':'Keine freien Zeitfenster an diesem Tag.').'</p>';
        $h.=panel('Persönlichen Termin vormerken',$f);
    }return $h;
}
function calendarPage(PDO $p,array $u): string {
    needModule($p,'calendar');$opt=advisorOptions($p,$u,admin($u));$who=admin($u)?(isset($_GET['who'])?integer($_GET,'who',0):0):(int)$u['id'];if($who&&!isset($opt[$who]))throw new Denied('Berater nicht verfügbar.');
    $month=isset($_GET['month'])?text($_GET,'month',7):(new DateTimeImmutable('now',zone($p)))->format('Y-m');if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month))throw new InputError('Monat ungültig.');
    $from=localDateTime($month.'-01','00:00',zone($p));$to=$from->modify('+1 month');$args=[utcString($to),utcString($from)];$where=$who?' AND s.advisor_id=?':'';if($who)$args[]=$who;
    $list=[];foreach(rows($p,"SELECT s.starts_at,s.ends_at,t.title,u.name FROM sm_sessions s JOIN sm_types t ON t.id=s.type_id JOIN sm_users u ON u.id=s.advisor_id WHERE s.status='scheduled' AND s.starts_at<? AND s.ends_at>?".$where,$args) as $x)$list[]=[raw(e(localString($p,$x['starts_at'])),$x['starts_at']),localString($p,$x['ends_at']),moduleOn($p,'sessions')?$x['title']:'Termin reserviert',$x['name'],'Sprechstunde'];
    foreach(rows($p,"SELECT s.starts_at,s.ends_at,t.title,u.name FROM sm_bookings s JOIN sm_topics t ON t.id=s.topic_id JOIN sm_users u ON u.id=s.advisor_id WHERE s.status<>'cancelled' AND s.starts_at<? AND s.ends_at>?".$where,$args) as $x)$list[]=[raw(e(localString($p,$x['starts_at'])),$x['starts_at']),localString($p,$x['ends_at']),moduleOn($p,'bookings')?$x['title']:'Termin reserviert',$x['name'],'Beratung'];
    $localFirst=$from->format('Y-m-d');$localLast=$to->modify('-1 day')->format('Y-m-d');
    foreach(rows($p,"SELECT * FROM sm_calendar_periods WHERE starts<=? AND ends>=? AND (region='' OR region=?)",[$localLast,$localFirst,calendarRegion($p)]) as $x)$list[]=[raw(e($x['starts']),$x['starts'].' 00:00:00'),$x['ends'],$x['title'],'–',$x['kind']==='school'?'Schulferien · Information':'Sperrtag'];
    foreach(rows($p,'SELECT * FROM sm_closed_days WHERE day BETWEEN ? AND ?',[$localFirst,$localLast]) as $x)$list[]=[raw(e($x['day']),$x['day'].' 00:00:00'),$x['day'],$x['title'],'–','Sperrtag'];
    $messages=[];$mode=graphMode($p);
    if($mode!=='off'){
        $counselors=$who?[$who=>$opt[$who]]:array_filter($opt,fn($k)=>$k!==0,ARRAY_FILTER_USE_KEY);
        if(count($counselors)>5){$messages[]='Bei mehr als fünf Beratern bitte einen Berater auswählen, um dessen Outlook-Kalender abzurufen.';$counselors=[];}
        foreach($counselors as $id=>$name){
            try{$own=(int)$id===(int)$u['id'];$events=graphEvents(graphToken($p,(int)$id),$args[0],$args[1],$own);
                foreach($events as $x)$list[]=[raw(e(localString($p,$x['start'])),$x['start']),localString($p,$x['end']),$x['title'],$name,$x['busy']?'Outlook · Belegt':'Outlook · Frei'];
            }catch(InputError){$messages[]=$name.': Outlook-Verfügbarkeit nicht abrufbar.';}
        }
    }
    usort($list,fn($a,$b)=>strcmp($a[0][1],$b[0][1]));$f='<form method="get" class="sm-form" action="index.php">'.hidden('r','calendar').(admin($u)?selectField('who','Berater',[0=>'Alle Berater']+$opt,$who):'').field('month','Monat',$month,'month').btn('Anzeigen','sm-secondary').'</form>';
    $notice=$messages?'<ul class="sm-errors">'.implode('',array_map(fn($m)=>'<li>'.e($m).'</li>',$messages)).'</ul>':'';
    return title('Kalender',graphModeLabel($mode).'. Fremde Outlook-Termine ausschließlich als reservierte Zeit.').panel('Zeitraum',$f.$notice).panel('Terminübersicht',table(['Beginn','Ende','Titel','Berater','Art'],$list,'calendar'));

}
function contactsPage(PDO $p,array $u): string {
    needModule($p,'contacts');$list=[];foreach(contactsFor($p,$u) as $x)$list[]=[$x['first_name'],$x['last_name'],$x['company'],$x['email'],raw(admin($u)?linkBtn('Bearbeiten','contacts',['id'=>$x['id']]).actionForm('contacts','delete-contact',(int)$x['id'],'Löschen',true):'')];
    $h=title('Kontakte','Erfasste Kontaktdaten aus Fragen, Buchungen und Vormerkungen.',admin($u)?linkBtn('CSV exportieren','csv'):'').panel('Kontaktbestand',table(['Vorname','Nachname','Organisation','E-Mail','Aktionen'],$list,'contacts'));
    if(admin($u)){$id=getId();$v=$id?(one($p,'SELECT * FROM sm_contacts WHERE id=?',[$id])??[]):[];$h.=panel($id?'Kontakt bearbeiten':'Kontakt anlegen',formStart('contacts','save-contact').hidden('id',$id).contactFields($v).formEnd('Speichern','contacts'));}
    return $h;
}
function questionsPage(PDO $p,array $u): string {
    needModule($p,'questions');$list=[];foreach(scoped($p,$u,'SELECT q.*, t.title,u.name advisor,c.first_name,c.last_name FROM sm_questions q JOIN sm_types t ON t.id=q.type_id JOIN sm_users u ON u.id=q.advisor_id JOIN sm_contacts c ON c.id=q.contact_id','q.advisor_id') as $x)$list[]=[$x['title'],$x['first_name'].' '.$x['last_name'],mb_substr($x['body'],0,110),$x['advisor'],raw(pill(statusLabel($x['status']),$x['status']==='done'?'good':'warn')),raw(linkBtn('Details','questions',['id'=>$x['id']]).(admin($u)?actionForm('questions','delete-question',(int)$x['id'],'Löschen',true):''))];
    $h=title('Fragen','Zuständigkeit, Status und Änderungsverlauf.').panel('Eingegangene Fragen',table(['Sprechstundentyp','Kontakt','Frage','Zuständig','Status','Aktionen'],$list,'questions'));
    if($id=getId()){
        $v=one($p,'SELECT q.*,c.first_name,c.last_name,c.email FROM sm_questions q JOIN sm_contacts c ON c.id=q.contact_id WHERE q.id=?',[$id]);if(!$v)throw new InputError('Frage fehlt.');own($u,(int)$v['advisor_id']);
        $details='<p><strong>'.e($v['first_name'].' '.$v['last_name']).'</strong> · '.e($v['email']).'</p><p class="sm-description">'.e($v['body']).'</p>';
        if($u['role']!=='reader')$details.=formStart('questions','save-question').hidden('id',$id).selectField('advisor_id','Zuständig',advisorOptions($p,$u),$v['advisor_id']).selectField('status','Status',['open'=>'Offen','working'=>'In Bearbeitung','done'=>'Erledigt'],$v['status']).formEnd('Speichern','questions');
        $hist=[];foreach(rows($p,"SELECT * FROM sm_audit WHERE entity='question' AND entity_id=? ORDER BY id DESC",[$id]) as $a)$hist[]=[$a['created_at'].' UTC',$a['actor'],$a['action'],$a['changes']];
        $h.=panel('Frage bearbeiten',$details).panel('Historie',table(['Datum','Bearbeiter','Aktion','Änderung'],$hist,'question-history'));
    }return $h;
}
function remindersPage(PDO $p,array $u): string {
    needAdmin($u);needModule($p,'reminders');$list=[];foreach(rows($p,'SELECT r.*,t.title,c.first_name,c.last_name,c.email FROM sm_reminders r JOIN sm_types t ON t.id=r.type_id JOIN sm_contacts c ON c.id=r.contact_id ORDER BY r.id DESC') as $x){
        $act=match($x['status']){'active'=>actionForm('reminders','pause-reminder',(int)$x['id'],'Erinnerungen pausieren'),'paused'=>actionForm('reminders','resume-reminder',(int)$x['id'],'Erinnerungen fortsetzen'),default=>''};
        if($x['status']!=='withdrawn')$act.=actionForm('reminders','withdraw-reminder',(int)$x['id'],'Widerrufen',true);
        $act.=actionForm('reminders','delete-reminder',(int)$x['id'],'Löschen',true);
        $list[]=[$x['title'],$x['first_name'].' '.$x['last_name'],$x['email'],raw(pill(statusLabel($x['status']),'warn')),raw($act)];
    }
    return title('Erinnerungen','Vormerkungen sind noch nicht für einen echten Versand freigegeben. Einwilligungsbestätigung per E-Mail und Versandjob folgen.').panel('Vorgemerkte Kontakte',table(['Sprechstundentyp','Kontakt','E-Mail','Status','Aktionen'],$list,'reminders'));
}
function landingConfigPage(PDO $p,array $u): string {
    needAdmin($u);needModule($p,'landing');$types=array_column(rows($p,'SELECT id,title FROM sm_types ORDER BY title'),'title','id');$h=title('Landingpages','Entwurf und öffentliche Version sind getrennt. Änderungen werden erst durch Veröffentlichen sichtbar.');
    if(!$types)return $h.panel('Landingpages','<p>Bitte zuerst einen Sprechstundentyp anlegen.</p>');
    $id=getId()?:array_key_first($types);if(!isset($types[$id]))throw new InputError('Typ fehlt.');
    $t=one($p,'SELECT * FROM sm_types WHERE id=?',[$id]);$row=one($p,'SELECT * FROM sm_landingpages WHERE type_id=?',[$id]);$c=landingConfig($p,$id);
    $sel='<form class="sm-form" method="get" action="index.php">'.hidden('r','landing-config').selectField('id','Sprechstundentyp',$types,$id).btn('Öffnen','sm-secondary').'</form>';
    $f=formStart('landing-config','save-landing',['id'=>$id]).hidden('type_id',$id).field('title','Überschrift',$c['title']).field('claim','Zusatz',$c['claim'],required:false).area('intro','Beschreibung',$c['intro']).'<div class="sm-modules">';
    $map=landingModules();$order=array_values(array_unique(array_merge(array_diff($c['modules'],['footer']),array_diff(array_keys($map),['footer']))));
    foreach($order as $m)$f.='<div class="sm-module" data-module-row>'.hidden('module_order[]',$m).'<label class="sm-check"><input type="checkbox" name="modules[]" value="'.e($m).'"'.(in_array($m,$c['modules'],true)?' checked':'').'>'.e($map[$m]).'</label><span><button type="button" class="secondary-button" data-move="up" aria-label="Nach oben">↑</button> <button type="button" class="secondary-button" data-move="down" aria-label="Nach unten">↓</button></span></div>';
    $f.='<div class="sm-module">Impressum &amp; Datenschutz (fest)</div><h3>Beratungsthemen</h3>';
    foreach(rows($p,'SELECT id,title FROM sm_topics WHERE enabled=1 ORDER BY title') as $x)$f.='<label class="sm-check"><input type="checkbox" name="topic_ids[]" value="'.e($x['id']).'"'.(in_array((int)$x['id'],$c['topic_ids'],true)?' checked':'').'>'.e($x['title']).'</label>';
    $f.='</div><div class="form-actions sm-actions">'.btn('Entwurf speichern','sm-save','name="mode" value="draft"').btn('Veröffentlichen','sm-secondary','name="mode" value="publish"').($row&&$row['published_json']?btn('Veröffentlichung zurücknehmen','sm-delete','name="mode" value="unpublish" formnovalidate'):'').'</div></form>';
    $status=$row&&$row['published_json']?pill('Veröffentlichung gespeichert','good'):pill('Entwurf','warn');
    $links=linkBtn('Gespeicherten Entwurf ansehen','landing-preview',['id'=>$id]).($row&&$row['published_json']?linkBtn('Öffentliche Seite','landing',['slug'=>$t['slug']]):'');
    return $h.panel('Auswahl',$sel).panel('Konfiguration',$f,$status).panel('Vorschau',$links);
}
function auditPage(PDO $p,array $u): string {
    needAdmin($u);$list=[];foreach(rows($p,'SELECT * FROM sm_audit ORDER BY id DESC LIMIT 1000') as $x)$list[]=[$x['created_at'].' UTC',$x['actor'],$x['entity'],$x['entity_id']??'–',$x['action'],$x['changes']];
    return title('Änderungsprotokoll','Letzte 1.000 protokollierte Aktionen.').panel('Verlauf',table(['Datum','Bearbeiter','Bereich','Datensatz','Aktion','Änderungen'],$list,'audit'));
}
function systemPage(PDO $p,array $u): string {
    needAdmin($u);$info=[['Anwendung',VERSION],['PHP',PHP_VERSION],['Datenbank',(string)scalar($p,'SELECT VERSION()')],['Schema',(string)scalar($p,'SELECT MAX(version) FROM sm_migrations')],['Zeitzone',settings($p)['timezone']],['Microsoft Graph',graphModeLabel(graphMode($p))],['Graph-Aufträge', (string)scalar($p,"SELECT COUNT(*) FROM sm_graph_jobs WHERE status IN ('queued','running','failed','uncertain')")],['SMTP','Kein Versand aktiv'],['Betrieb','Staging / lokale Vormerkungen']];
    return title('Systemstatus','Statusmeldungen zeigen ausschließlich tatsächlich vorhandene Funktionen.').panel('Umgebung',table(['Bereich','Status'],$info,'system'));
}
function pageFor(PDO $p,array $u,string $route): string {
    return match($route){
        'dashboard'=>dashboardPage($p,$u),'organization'=>organizationPage($p,$u),'users'=>usersPage($p,$u),'profile'=>profilePage($p,$u),'modules'=>modulesPage($p,$u),'types'=>typesPage($p,$u),'topics'=>topicsPage($p,$u),'worktime'=>worktimePage($p,$u),'absences'=>absencesPage($p,$u),'closed'=>closedPage($p,$u),'sessions'=>sessionsPage($p,$u),'bookings'=>bookingPage($p,$u),'calendar'=>calendarPage($p,$u),'contacts'=>contactsPage($p,$u),'questions'=>questionsPage($p,$u),'reminders'=>remindersPage($p,$u),'landing-config'=>landingConfigPage($p,$u),'audit'=>auditPage($p,$u),'integrations'=>graphAdminPage($p,$u),'system'=>systemPage($p,$u),default=>throw new InputError('Seite nicht gefunden.')
    };
}
function graphModeLabel(string $mode): string {return ['off'=>'Microsoft Graph deaktiviert (nur lokal)','read'=>'Microsoft Graph: Kalenderabgleich','write'=>'Microsoft Graph: Kalenderabgleich und freigegebene Einladungen'][$mode]??'Microsoft Graph unbekannt';}
function graphResultLabel(string $code): string {return [''=>'–','created'=>'Einladung erstellt','created_no_teams_link'=>'Einladung erstellt, Teams-Link fehlt','cancelled'=>'Absage erstellt','interrupted'=>'Unterbrochener Auftrag','outlook_conflict'=>'Outlook-Zeitfenster mittlerweile belegt','local_conflict'=>'Lokale Kollision','disabled'=>'Integration deaktiviert','not_connected'=>'Konto nicht verbunden','transport'=>'Verbindung unterbrochen','booking_changed'=>'Buchung geändert','event_id_missing'=>'Keine eindeutige Termin-ID','scope_missing'=>'Berechtigung fehlt','internal'=>'Interner Fehler'][$code]??'Microsoft-Auftrag prüfen';}
function graphAccountLabel(?array $a): string {return !$a?'Nicht zugeordnet':(!$a['token_box']?'Nicht verbunden':(graphScopeAllows($a['scope'],true)?'Verbunden · Lesen/Schreiben':'Verbunden · Lesen'));}
function graphProfilePanel(PDO $p,array $u): string {
    $id=(int)$u['id'];$a=graphAccount($p,$id);$cfg=graphConfig($p);
    $h='<p>'.e(graphAccountLabel($a)).'</p>';
    if(!$a)return $h.'<p>Der Administrator muss zuerst Ihr Microsoft-Konto zuordnen.</p>';
    $h.='<p>Microsoft-Konto: <strong>'.e($a['expected_upn']).'</strong></p><p>Letzter erfolgreicher Verbindungs-/Kalendertest: '.e($a['checked_at']?$a['checked_at'].' UTC':'Noch kein Test').'</p>';
    if($cfg['mode']!=='off')$h.=actionForm('profile','graph-connect',$id,$a['token_box']?'Erneut mit Microsoft verbinden':'Mit Microsoft verbinden');
    if($a['token_box'])$h.=($cfg['mode']!=='off'?actionForm('profile','graph-check',$id,'Kalenderverbindung testen'):'').actionForm('profile','graph-disconnect',$id,'Verbindung trennen',true);
    return $h.'<p>Nur Sie verbinden Ihr eigenes Microsoft-Konto. Die Verbindung dient der Verfügbarkeit und – bei freigegebenem Schreibmodus – Ihren Beratungseinladungen. Fremde Kalendereinträge erscheinen ohne Betreff.</p>';
}
function graphAdminPage(PDO $p,array $u): string {
    needAdmin($u);$c=graphConfig($p);$id=getId();$accounts=rows($p,"SELECT u.id,u.name,a.expected_upn,a.token_box IS NOT NULL has_token,a.scope,a.checked_at FROM sm_users u LEFT JOIN sm_graph_accounts a ON a.user_id=u.id WHERE u.enabled=1 AND u.role IN ('admin','advisor') ORDER BY u.name");$data=[];
    foreach($accounts as $a){$st=$a['expected_upn']===null?'Nicht zugeordnet':(!$a['has_token']?'Nicht verbunden':(graphScopeAllows($a['scope'],true)?'Lesen / Schreiben':'Lesen'));$data[]=[$a['name'],$a['expected_upn']??'–',raw(pill($st,$a['has_token']?'good':'warn')),$a['checked_at']??'–',raw(linkBtn('Zuordnen','integrations',['id'=>$a['id']]))];}
    $opts=advisorOptions($p,$u);if($id&&!isset($opts[$id]))throw new InputError('Berater nicht verfügbar.');$a=$id?graphAccount($p,$id):null;
    $form=formStart('integrations','graph-config').selectField('mode','Betriebsmodus',['off'=>'Aus – nur lokale Termine','read'=>'Lesend – Outlook-Verfügbarkeit erforderlich','write'=>'Lesen und Schreiben – Einladungen nach Freigabe'],$c['mode']).field('tenant','Mandanten-ID oder organizations',$c['tenant'],required:false).field('client_id','Anwendungs-ID (Client)',$c['client_id'],required:false).field('redirect_uri','Exakte HTTPS-Callback-URL',$c['redirect_uri'],'url',false,'placeholder="https://staging.example.org/graph-callback.php"').field('client_secret',$c['secret_box']?'Neues Client Secret (optional; derzeit gespeichert)':'Client Secret','','password',false,'autocomplete="new-password"').tick('approve_write','Ich gebe reale Kalendereinträge, Einladungen und Absagen ausdrücklich frei.',false).formEnd();
    $mapping=$opts?($id?formStart('integrations','graph-map').hidden('id',$id).'<p>Berater: <strong>'.e($opts[$id]).'</strong></p>'.field('upn','Microsoft-Anmeldename (UPN, leer = Zuordnung entfernen)',$a['expected_upn']??'','email',false).formEnd('Zuordnung speichern'):'<p>Wählen Sie in der Tabelle den Berater aus, dessen Microsoft-Konto zugeordnet werden soll.</p>'):'<p>Keine Berater vorhanden.</p>';
    $jobs=[];foreach(rows($p,'SELECT j.id,j.booking_id,j.kind,j.status,j.result_code,j.attempts,j.created_at FROM sm_graph_jobs j ORDER BY j.id DESC LIMIT 200') as $j)$jobs[]=[$j['id'],$j['booking_id'],$j['kind']==='create'?'Einladung':'Absage',$j['status'],graphResultLabel($j['result_code']),$j['attempts'],$j['created_at']];
    return title('Integrationen & Konnektoren','Microsoft 365 und Outlook. Der Schreibmodus ist standardmäßig deaktiviert.').panel('Microsoft Graph', '<p>'.e(graphModeLabel($c['mode'])).' · PHP cURL: '.(extension_loaded('curl')?'vorhanden':'fehlt').'</p>'.$form).panel('Kalenderzuordnung',table(['Berater','Microsoft-UPN','Verbindung','Letzter Test (UTC)','Aktionen'],$data,'graph-accounts').$mapping).panel('Auftragswarteschlange','<p>Nur der private PHP-CLI-Worker verarbeitet freigegebene Einladungen und Absagen. Unklare Ausgänge werden nicht automatisch wiederholt.</p><code>php bin/graph-worker.php</code>'.table(['Auftrag','Buchung','Aktion','Status','Ergebnis','Versuche','Erstellt (UTC)'],$jobs,'graph-jobs'));
}
