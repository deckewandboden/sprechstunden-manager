<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PersonalPortal,PortalStore,PortalAuth,PortalDenied,PortalController,Users,ConsultationTypes,Organization,Security,CalendarRules};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;
function check(bool $ok,string $label):void{global $n;if(!$ok)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$n).' '.$label.PHP_EOL;}
function rejects(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|PortalDenied $e){check(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$org=(int)$db->query('SELECT id FROM organizations ORDER BY id LIMIT 1')->fetchColumn();
$admin=(int)$db->query("SELECT id FROM users WHERE email='admin@example.invalid'")->fetchColumn();
$advisor=Users::create($db,$org,'portal-advisor@example.invalid','CI-only-password-123!','advisor');
$viewer=Users::create($db,$org,'portal-viewer@example.invalid','CI-only-password-123!','viewer');
$editor=Users::create($db,$org,'portal-editor@example.invalid','CI-only-password-123!','editor');
$other=Users::create($db,$org,'second-portal-advisor@example.invalid','CI-only-password-123!','advisor');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'test@example.invalid','roles'=>PortalAuth::roles($db,$id)]);
$s=$make($admin);$a=$make($advisor);$v=$make($viewer);$e=$make($editor);$p=new PortalStore($db,$org);
$c=new PortalController($s);$vc=new PortalController($v);$ec=new PortalController($e);$ac=new PortalController($a);
$s->setModules(PortalStore::MODULES);
// Commit the other browser's edit just before this request acquires its lock.
// A pre-transaction read would replay stale values deterministically.
$parallelDb=new class(getenv('TEST_DSN'),getenv('TEST_DB_USER'),getenv('TEST_DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]) extends PDO {
    public ?Closure $beforeBegin=null;
    public function beginTransaction():bool {
        $hook=$this->beforeBegin;
        $this->beforeBegin=null;
        if($hook)$hook();
        return parent::beginTransaction();
    }
};
if($parallelDb->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$parallel=new PortalStore($parallelDb,$org,$v->user);
$appearanceToken=static function($store){
    if(!preg_match('/name="appearance_revision" value="([a-f0-9]{64})"/',PersonalPortal::render($store),$m))throw new RuntimeException('Missing appearance revision');
    return $m[1];
};
$appearance=['appearance_revision'=>$appearanceToken($v),'appearance_only'=>'1','mode'=>'dark','colors'=>'contrast','density'=>'compact','motion'=>'1'];
$parallelDb->beforeBegin=fn()=>PersonalPortal::saveName($v,'Vorname Nachname');
PersonalPortal::save($parallel,$appearance);
check(PersonalPortal::get($v)['name']==='Vorname Nachname','appearance update preserves concurrent profile rename');
rejects(fn()=>PersonalPortal::save($v,$appearance),'outdated appearance form rejected');
$appearance['appearance_revision']=$appearanceToken($v);
$parallelDb->beforeBegin=fn()=>PersonalPortal::save($v,array_replace($appearance,['colors'=>'monochrome','motion'=>'0']));
PersonalPortal::saveName($parallel,'Neuer Name');
$mergedPrefs=PersonalPortal::get($v);
check($mergedPrefs['name']==='Neuer Name'&&$mergedPrefs['colors']==='monochrome'&&$mergedPrefs['motion']==='0','profile rename preserves concurrent appearance edit');
PersonalPortal::save($v,PersonalPortal::DEFAULT);
check($s->enabled('calendar'),'module dependencies enabled');
check($s->enabled('reminders'),'reminder dependencies enabled');
check(!$vc->allowed('contacts'),'viewer denied contacts');
check(!$vc->allowed('bookings'),'viewer denied bookings');
check($vc->allowed('reports'),'viewer allowed reports');
check($ec->allowed('landing'),'editor allowed landing');
check(!$ec->allowed('users'),'editor denied users');
check(!$ac->allowed('contacts'),'advisor denied global contacts');
rejects(fn()=>$v->setModules([]),'viewer cannot write modules');
rejects(fn()=>$c->act('user_role',['id'=>(string)$admin,'role'=>'viewer']),'own admin role protected');
rejects(fn()=>$s->setUser($admin,false),'own admin deactivation protected');
$type=ConsultationTypes::create($db,$org,'Portal CI consultation',30);
$next=(new DateTimeImmutable('now',CalendarRules::timezone($s->organization()['timezone'])))->modify('+14 days')->setTime(10,0);
$start=$next->format('Y-m-d\TH:i');$day=(int)$next->format('N');
rejects(fn()=>$s->publicLanding($type),'unpublished page denied');
rejects(fn()=>$s->saveLanding($type,['title'=>'Draft','intro'=>'Intro','privacy'=>'javascript:alert(1)','imprint'=>'https://example.invalid/imprint'],true),'unsafe legal link rejected');
$d=['title'=>'Original title','intro'=>'Test introduction','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'];
$s->saveLanding($type,$d,true);
check($s->publicLanding($type)['title']==='Original title','landing published');
$d['title']='New draft';$s->saveLanding($type,$d,false);
check($s->publicLanding($type)['title']==='Original title','draft is isolated');
check(str_contains($c->publicPage($type,true),'New draft'),'preview shows draft');
check(!str_contains($c->publicPage($type),'New draft'),'public does not show draft');
rejects(fn()=>$s->createSlot($type,$advisor,$start),'working hours required');
$hours=$s->addHours($advisor,$day,'09:00','17:00');
check($hours>0,'working hours created');
rejects(fn()=>$s->addHours($advisor,$day,'16:00','18:00'),'overlapping hours rejected');
rejects(fn()=>$a->addHours($other,$day,'09:00','17:00'),'advisor cannot edit other schedule');
$slot=$s->createSlot($type,$advisor,$start);
check($slot>0,'slot created');
rejects(fn()=>$s->createSlot($type,$advisor,$start),'slot collision rejected');
check($c->allowed('hours')&&$c->allowed('absences')&&$c->allowed('organization_calendar'),'administrative calendar record lists');
check($ac->allowed('my_hours')&&$ac->allowed('my_absences')&&!$ac->allowed('hours')&&!$ac->allowed('absences')&&!$ac->allowed('organization_calendar'),'advisor personal calendar scope');
check(str_contains($ac->page('my_hours'),'name="return_calendar" value="my_hours"')&&str_contains($c->page('hours'),'Bearbeiten'),'working hours lists expose edit/delete');
check(!str_contains($c->page('calendar'),'Arbeitszeitfenster'),'calendar is not a combined settings screen');
$cal=new \SprechstundenManager\CalendarWorkspace($s);
$crossYear=$cal->render('2027-01-01',$advisor);
check(str_contains($crossYear,'?page=calendar&amp;month=2027-01&amp;advisor_filter='.$advisor.'"')&&str_contains($crossYear,'name="week" type="date" value="2027-01-01"'),'week retains selected month and advisor across year boundary');
$firstWeek=$cal->render('2000-01-01');
check(!str_contains($firstWeek,'Vorwoche')&&!str_contains($firstWeek,'month=1999')&&str_contains($cal->render('2000-01-03'),'week=2000-01-01'),'first partial week navigable without invalid year');
check(!str_contains($cal->render('2100-12-31'),'Folgewoche'),'no next week outside supported years');
foreach(['2000-01'=>'1999-12','2100-12'=>'2101-01'] as $edge=>$outside){
    check(!str_contains($cal->renderMonth($edge),'month='.$outside)&&!str_contains((new \SprechstundenManager\SessionWorkspace($s))->render(false,$edge,'calendar'),'month='.$outside),'no out-of-range calendar link '.$edge);
}
check($s->addHours($advisor,$day,'08:00','17:00',$hours)===$hours,'working hours edit retains stable identity');
rejects(fn()=>$s->addHours($advisor,$day,'11:00','17:00',$hours),'working hours edit cannot invalidate existing booking');
check(substr($s->one('SELECT start_time FROM working_hours WHERE id=?',[$hours])['start_time'],0,5)==='08:00','failed edit is rolled back');
rejects(fn()=>$a->addHours($other,$day,'08:00','17:00',$hours),'cannot reassign working hours to another advisor');
check($c->calendarReturnPage('hours_add',['return_calendar'=>'hours'])==='hours'&&$ac->calendarReturnPage('hours_add',['return_calendar'=>'hours'])==='calendar','return target whitelisted and authorized');

rejects(fn()=>$s->removeHours($hours),'working hour removal protects existing slots');
rejects(fn()=>$s->addBlock($advisor,$start,$next->modify('+1 hour')->format('Y-m-d\TH:i'),'absence','Private'),'block cannot invalidate existing slots');
$block=$s->addBlock($advisor,$next->modify('+2 hours')->format('Y-m-d\TH:i'),$next->modify('+3 hours')->format('Y-m-d\TH:i'),'external','Confidential subject');
check($s->one('SELECT label FROM calendar_blocks WHERE id=?',[$block])['label']==='Belegt (manuell)','external details minimized');
check($s->addBlock($advisor,$next->modify('+2 hours')->format('Y-m-d\TH:i'),$next->modify('+3 hours')->format('Y-m-d\TH:i'),'external','Another private subject',$block)===$block,'block update keeps ID');
rejects(fn()=>$s->addBlock($advisor,$start,$next->modify('+1 hour')->format('Y-m-d\TH:i'),'absence','Conflict',$block),'block update cannot overwrite existing booking');
rejects(fn()=>$make($other)->addBlock($other,$next->modify('+2 hours')->format('Y-m-d\TH:i'),$next->modify('+3 hours')->format('Y-m-d\TH:i'),'absence','Foreign',$block),'advisor cannot take over another block');
check(str_contains($ac->page('my_absences'),'Belegt (manuell)')&&!str_contains((new PortalController($make($other)))->page('my_absences'),'Belegt (manuell)'),'personal absence list is scoped');

rejects(fn()=>$s->createSlot($type,$advisor,$next->modify('+2 hours')->format('Y-m-d\TH:i')),'blocked slot rejected');
$s->removeBlock($block);
$leave=$next->modify('+40 days')->format('Y-m-d');$last=$next->modify('+42 days')->format('Y-m-d');
$coverLeave=$s->saveAbsence($other,'vacation','time',$last,$last,'14:00','16:00','CI cover unavailable',0,null);
rejects(fn()=>$a->saveAbsence($advisor,'vacation','days',$leave,$last,'','','CI vacation',0,$other),'cover unavailable during last afternoon');
$s->removeBlock($coverLeave);
$leaveId=$a->saveAbsence($advisor,'vacation','days',$leave,$last,'','','CI vacation',0,$other);
$details=$s->one('SELECT b.*,d.reason,d.replacement_id FROM calendar_blocks b JOIN absence_details d ON d.block_id=b.id WHERE b.id=?',[$leaveId]);
$zone=CalendarRules::timezone($s->organization()['timezone']);
check($details['reason']==='vacation'&&(int)$details['replacement_id']===$other,'personal absence with active replacement');
rejects(fn()=>$s->saveAbsence($other,'vacation','time',$last,$last,'14:00','16:00','CI conflict',0,null),'new personal absence cannot invalidate existing cover');
rejects(fn()=>$s->setUser($other,false),'cannot deactivate upcoming cover');
rejects(fn()=>$s->changeRole($other,'viewer'),'cannot demote upcoming cover');
rejects(fn()=>$s->deleteUser($other),'cannot delete upcoming cover');
$afterCover=(new DateTimeImmutable($last,$zone))->modify('+1 day')->format('Y-m-d');
$adjacent=$s->saveAbsence($other,'vacation','days',$afterCover,$afterCover,'','','CI adjacent',0,null);
rejects(fn()=>$s->saveAbsence($other,'vacation','time',$last,$afterCover,'23:59','00:30','CI overlap',$adjacent,null),'one minute cover overlap blocked on edit');
check($s->one('SELECT label FROM calendar_blocks WHERE id=?',[$adjacent])['label']==='CI adjacent','adjacent absence allowed and rejected edit preserves original');
$s->removeBlock($adjacent);
check(PortalStore::fromUtc($details['starts_at'])->setTimezone($zone)->format('Y-m-d H:i')===$leave.' 00:00'&&PortalStore::fromUtc($details['ends_at'])->setTimezone($zone)->format('Y-m-d H:i')===(new DateTimeImmutable($last,$zone))->modify('+1 day')->format('Y-m-d').' 00:00','whole-day end is inclusive in local time');
check($s->blockConflict($advisor,$s->local($leave.'T11:00'),$s->local($leave.'T12:00'))&&!$s->blockConflict($other,$s->local($leave.'T11:00'),$s->local($leave.'T12:00')),'only absent advisor is blocked; replacement not assumed booked');
check(str_contains($ac->page('my_absences'),'CI vacation')&&str_contains($ac->page('my_absences'),'second-portal-advisor@example.invalid')&&!str_contains((new PortalController($make($other)))->page('my_absences'),'CI vacation'),'personal absence table with replacement and correct scope');
check(str_contains($ac->page('my_absences','',false,['edit'=>(string)$leaveId]),'id="absence-editor-dialog"'),'absence editor is modal');
$monthFilter=['month'=>substr($leave,0,7)];
check(str_contains($c->page('calendar','',false,$monthFilter),'&amp;block_edit='.$leaveId.'"'),'administrator can open absence editor directly from month');
check(str_contains($ac->page('calendar','',false,$monthFilter),'&amp;block_edit='.$leaveId.'"'),'advisor can open own absence editor directly from month');
check(!str_contains((new PortalController($make($other)))->page('calendar','',false,$monthFilter),'block_edit='.$leaveId.'"'),'another advisor has no edit link for absence');
$calendarModal=$ac->page('calendar','',false,$monthFilter+['block_edit'=>(string)$leaveId]);
check(str_contains($calendarModal,'id="absence-editor-dialog"')&&str_contains($calendarModal,'unified-month-grid')&&str_contains($calendarModal,'name="return_absence_calendar"'),'absence editor opens over calendar with return context');
rejects(fn()=>(new PortalController($make($other)))->page('calendar','',false,$monthFilter+['block_edit'=>(string)$leaveId]),'foreign absence direct calendar link rejected');


rejects(fn()=>$a->saveAbsence($advisor,'vacation','days',$leave,$last,'','','CI duplicate',0,$other),'overlapping absence rejected');
rejects(fn()=>$a->saveAbsence($advisor,'sickness','days',$leave,$last,'','','Self',$leaveId,$advisor),'self substitution rejected');
rejects(fn()=>$a->saveAbsence($advisor,'sickness','days',$leave,$last,'','','Viewer',$leaveId,$viewer),'non-advisor substitution rejected');
rejects(fn()=>$a->saveAbsence($other,'sickness','days',$leave,$last,'','','Other',$leaveId,$advisor),'cannot edit other advisor');
rejects(fn()=>$s->saveAbsence(null,'vacation','days',$leave,$last,'','','Organization',0,$other),'organization cannot have a personal replacement');
rejects(fn()=>$a->saveAbsence($advisor,'vacation','days','2099-02-31','2099-03-03','','','Bad date',$leaveId,null),'impossible calendar date rejected');
check($s->one('SELECT reason,replacement_id FROM absence_details WHERE block_id=?',[$leaveId])['reason']==='vacation','invalid edits keep original absence');
check($a->saveAbsence($advisor,'sickness','time',$leave,$last,'10:00','11:00','CI changed',$leaveId,$other)===$leaveId,'timed edit preserves identity');
$details=$s->one('SELECT reason,replacement_id FROM absence_details WHERE block_id=?',[$leaveId]);
check($details['reason']==='sickness'&&(int)$details['replacement_id']===$other,'edited subtype and replacement saved');
$a->removeBlock($leaveId);
check(!$s->one('SELECT block_id FROM absence_details WHERE block_id=?',[$leaveId]),'deleting absence cascades metadata');

$second=$a->createSlot($type,$advisor,$next->modify('+2 hours')->format('Y-m-d\TH:i'));
check($second>0,'advisor can create own slot');
check(count($p->publicSlots($type))===2,'published availability contains valid slots');
rejects(fn()=>$p->book($type,$slot,'not-an-email','CI visitor'),'invalid public contact rejected');
$booking=$p->book($type,$slot,'portal-visitor@example.invalid','CI visitor');
check($booking>0,'public booking created');
check($s->one('SELECT status FROM consultation_slots WHERE id=?',[$slot])['status']==='booked','slot marked booked');
rejects(fn()=>$p->book($type,$slot,'other@example.invalid','Other'),'double booking blocked');
check(count($p->publicSlots($type))===1,'booked slot no longer public');
check(count($s->rows('SELECT id FROM delivery_jobs WHERE booking_id=?',[$booking]))===3,'confirmation and independent participant and advisor reminders created once');
check($s->processJobs()>=1,'confirmation processed test-only');
check($s->processJobs()===0,'repeat job run idempotent');
$q=$p->intake($type,'portal-visitor@example.invalid','Visitor replacement','Question','Body');
check($q>0,'public question saved');
$address='structured-question@example.invalid';
$firstQuestion=$p->intake($type,$address,'Anna Maria von Beispiel','Anfrage','Text',null,'Firma A','Anna Maria','von Beispiel');
$p->intake($type,$address,'Anderer Name','Folgefrage','Antwort',null,'Firma B','Anderer','Name');
$person=$s->one('SELECT c.company,c.first_name,c.last_name,c.source FROM contacts c JOIN questions q ON q.contact_id=c.id WHERE q.id=? AND c.organization_id=?',[$firstQuestion,$org]);
check($person['company']==='Firma A'&&$person['first_name']==='Anna Maria'&&$person['last_name']==='von Beispiel'&&$person['source']==='question','question creates structured contact and later submissions cannot change identity');
rejects(fn()=>$p->intake($type,$address,'Falscher Name','Anfrage','Text',null,'Firma B','Anderer','Name'),'mismatched contact identity rejected');
check(count($s->rows("SELECT id FROM contacts WHERE organization_id=? AND email='portal-visitor@example.invalid'",[$org]))===1,'contact deduplicated');
rejects(fn()=>$a->question($q,'in_progress',null),'unassigned question denied');
$s->question($q,'in_progress',$advisor);
check($s->one('SELECT advisor_id FROM question_assignments WHERE question_id=?',[$q])['advisor_id']==$advisor,'question assigned');
$a->question($q,'closed',null);
check($s->one('SELECT status FROM questions WHERE id=?',[$q])['status']==='closed','assigned advisor closes question');
rejects(fn()=>$make($other)->question($q,'open',null),'foreign advisor cannot reopen');
rejects(fn()=>$make($other)->cancelSlot($slot,'Foreign cancellation'),'foreign advisor cannot cancel');
$a->cancelSlot($slot,'Test cancellation');
check($s->one('SELECT status FROM consultation_slots WHERE id=?',[$slot])['status']==='cancelled','slot cancelled');
check($s->one("SELECT state FROM delivery_jobs WHERE booking_id=? AND kind='reminder'",[$booking])['state']==='cancelled','pending reminder cancelled');
check($s->one("SELECT state FROM delivery_jobs WHERE booking_id=? AND kind='advisor_reminder'",[$booking])['state']==='cancelled','pending advisor reminder cancelled');
$seriesStart=$next->modify('+7 days')->format('Y-m-d\TH:i');
$series=$s->series($type,$advisor,$seriesStart,$next->modify('+21 days')->format('Y-m-d'),1);
check(count($s->rows('SELECT slot_id FROM series_slots WHERE series_id=?',[$series]))===3,'weekly series generated');
$before=count($s->rows('SELECT id FROM session_series WHERE organization_id=?',[$org]));
rejects(fn()=>$s->series($type,$advisor,$seriesStart,$next->modify('+28 days')->format('Y-m-d'),1),'series conflict rejected');
check(count($s->rows('SELECT id FROM session_series WHERE organization_id=?',[$org]))===$before,'series rollback complete');
rejects(fn()=>$s->setUser($advisor,false),'advisor with future appointments protected');
$version=PortalAuth::version($db,$viewer);$s->setUser($viewer,false);
check(PortalAuth::version($db,$viewer)>$version,'deactivation revokes sessions');
check(!PortalAuth::roles($db,$viewer),'inactive role not usable');
$s->setUser($viewer,true);
check((bool)PortalAuth::roles($db,$viewer),'reactivation restores roles');
$s->setModules(['consultations','contacts','questions']);
check(!$s->enabled('appointments'),'appointment module disabled');
rejects(fn()=>$p->book($type,$second,'portal-visitor@example.invalid','Visitor'),'disabled booking rejected');
$disabledCalendar=$c->page('calendar');
check(str_contains($disabledCalendar,'Monatskalender')&&!str_contains($disabledCalendar,'value="hours_add"'),'consultation calendar remains visible, working hours disabled');
check(!preg_match('/<a[^>]+href="\\?page=(?:hours|absences|my_hours|my_absences|calendar&amp;week=)[^"]*"/',$disabledCalendar),'no dead worktime or week controls when calendar module is disabled');
rejects(fn()=>$c->act('hours_add',['advisor'=>(string)$advisor,'weekday'=>'1','start'=>'09:00','end'=>'10:00']),'disabled working hour mutation rejected');
$s->setModules(PortalStore::MODULES);
foreach(array_keys(PortalController::PAGES) as $page){
    if(in_array($page,['my_hours','my_absences'],true)){
        check(!$c->allowed($page)&&$ac->allowed($page)&&str_contains($ac->page($page),'<h1>'),'personal advisor page renders for advisor only: '.$page);
        continue;
    }
    check(str_contains($c->page($page),'<h1>'),'admin page renders '.$page);
}
check(str_contains($ac->page('bookings'),'Termine'),'advisor page renders');
check(str_contains($ec->page('landing'),'New draft'),'editor page renders');
check(str_contains($vc->page('reports'),'Nach Sprechstundentyp'),'viewer page renders');
check(PortalAuth::rate($db,'portal-test-rate',1,60),'first rate request');
check(!PortalAuth::rate($db,'portal-test-rate',1,60),'rate limit blocks');
$s->addHours($other,$day,'09:00','17:00');
rejects(fn()=>$a->transfer($second,$other),'advisor cannot transfer');
$s->transfer($second,$other);
check((int)$s->one('SELECT advisor_id FROM consultation_slots WHERE id=?',[$second])['advisor_id']===$other,'administrator transfers slot to substitute');
rejects(fn()=>$a->cancelSlot($second,'Old advisor'),'old advisor lost access');
$s->transfer($second,$advisor);
check((int)$s->one('SELECT advisor_id FROM consultation_slots WHERE id=?',[$second])['advisor_id']===$advisor,'transfer reversible');
$imgService=\SprechstundenManager\PortalImages::class;
$img=imagecreatetruecolor(8,8);ob_start();imagepng($img);$bytes=ob_get_clean();imagedestroy($img);
// Simulate prior release's stored BLOB and verify automatic, lossless upgrade.
$s->run("INSERT INTO portal_images(organization_id,owner_id,kind,mime,image_data,updated_at) VALUES(?,?,?,'image/png',?,UTC_TIMESTAMP())",[$org,$org,'organization_logo',$bytes]);
$imgService::upgrade($db);$imgService::upgrade($db);
$legacy=$s->one('SELECT * FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind=?',[$org,$org,'organization_logo']);
$legacyPath=dirname(__DIR__).'/private/'.$legacy['file_path'];
check(is_file($legacyPath)&&file_get_contents($legacyPath)===$bytes,'legacy image migrated byte-exact to webspace');
check(!$s->one('SELECT owner_id FROM portal_images WHERE organization_id=?',[$org]),'legacy BLOB record removed only after file verified');
check(!array_key_exists('image_data',$legacy)&&$legacy['sha256']===hash('sha256',$bytes),'active image table holds metadata only');
check($imgService::read($p,'organization_logo',$org)['bytes']===$bytes,'actual public image read from disk after migration');
$imgService::save($s,'organization_logo',$org,$bytes);
$stored=$s->one('SELECT * FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind=?',[$org,$org,'organization_logo']);
$storedPath=dirname(__DIR__).'/private/'.$stored['file_path'];
check(is_file($storedPath)&&!is_file($legacyPath),'replace writes new file and retires old path');
check(hash_file('sha256',$storedPath)===$stored['sha256']&&filesize($storedPath)===(int)$stored['byte_count'],'file metadata accurate');
$rolled='';
try{$imgService::transaction($s,function(array &$files)use($imgService,$s,$org,$bytes,&$rolled){$imgService::saveLocked($s,'organization_logo',$org,$imgService::normalize($bytes),$files);$rolled=$files[0];throw new RuntimeException('fixture rollback');});}catch(RuntimeException $e){if($e->getMessage()!=='fixture rollback')throw $e;}
check($rolled!==''&&!is_file(dirname(__DIR__).'/private/'.$rolled)&&is_file($storedPath),'rollback retains original and cleans new file');
check($s->one('SELECT file_path FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind=?',[$org,$org,'organization_logo'])['file_path']===$stored['file_path'],'rollback preserves original stored path');
check($imgService::read($p,'organization_logo',$org)['mime']==='image/png','logo stored and public');
rejects(fn()=>$imgService::save($a,'organization_logo',$org,$bytes),'advisor cannot change organization logo');
$logoBefore=$imgService::read($p,'organization_logo',$org)['bytes'];
$img=imagecreatetruecolor(5,9);imagefill($img,0,0,imagecolorallocate($img,240,240,240));ob_start();imagepng($img);$darkBytes=ob_get_clean();imagedestroy($img);
$imgService::save($s,'organization_logo_dark',$org,$darkBytes);
check($imgService::read($p,'organization_logo_dark',$org)['bytes']!==$logoBefore,'dark logo has independent public file');
check($imgService::read($p,'organization_logo',$org)['bytes']===$logoBefore,'dark logo upload preserves original logo');
rejects(fn()=>$imgService::save($a,'organization_logo_dark',$org,$darkBytes),'advisor cannot change organization dark logo');
$imgService::remove($s,'organization_logo_dark',$org);
check(!$imgService::exists($s,'organization_logo_dark',$org)&&$imgService::read($p,'organization_logo',$org)['bytes']===$logoBefore,'removing dark logo preserves standard fallback');

$imgService::save($a,'internal_avatar',$advisor,$bytes);
check($imgService::exists($a,'internal_avatar',$advisor),'internal avatar persisted');
rejects(fn()=>$imgService::read($p,'internal_avatar',$advisor),'internal avatar anonymous access denied');
$imgService::save($a,'public_avatar',$advisor,$bytes);
rejects(fn()=>$imgService::read($p,'public_avatar',$advisor),'unpublished avatar denied');
$profileToken=static function($store,$id,$route='profiles'){
    $html=PortalController::profileFields($store,$id,$route);
    if(!preg_match('/name="profile_revision" value="([a-f0-9]{64})"/',$html,$match))throw new RuntimeException('missing profile revision');
    return $match[1];
};
$ac->act('profile',['profile_revision'=>$profileToken($a,$advisor),'id'=>(string)$advisor,'name'=>'Public CI Advisor','email'=>'','phone'=>'','bio'=>'Public contact profile','published'=>'1']);
check($imgService::read($p,'public_avatar',$advisor)['mime']==='image/png','published avatar accessible');
rejects(fn()=>$imgService::save($a,'public_avatar',$other,$bytes),'foreign avatar write denied');
rejects(fn()=>$imgService::normalize('<svg xmlns="http://www.w3.org/2000/svg"></svg>'),'SVG upload rejected');
$avatarFile=$s->one('SELECT file_path FROM portal_image_files WHERE organization_id=? AND owner_id=? AND kind=?',[$org,$advisor,'public_avatar'])['file_path'];
check(is_file(dirname(__DIR__).'/private/'.$avatarFile),'public avatar is separate physical file');
$imgService::remove($a,'public_avatar',$advisor);
check(!$imgService::exists($a,'public_avatar',$advisor),'public avatar removed');
check(!is_file(dirname(__DIR__).'/private/'.$avatarFile),'deleted avatar file removed from disk');
check($imgService::exists($a,'internal_avatar',$advisor),'internal avatar unaffected');
$consent=new \SprechstundenManager\ReminderConsent($p);
$noticeUrl=$p->publicSection($type,'reminders')['privacy'];
$revision=PortalStore::noticeRevision($p->publicPageId,$type,'reminders',$noticeUrl);
foreach(['',PortalStore::noticeRevision($p->publicPageId,$type,'questions',$noticeUrl),
    PortalStore::noticeRevision($p->publicPageId+1,$type,'reminders',$noticeUrl),
    PortalStore::noticeRevision($p->publicPageId,$type,'reminders','https://example.invalid/outdated')] as $obsolete){
    rejects(fn()=>$consent->request($type,'obsolete-ci@example.invalid','Stale notice',$obsolete),'missing, unrelated or outdated reminder consent rejected');
}
check(!$s->one("SELECT id FROM contacts WHERE organization_id=? AND email='obsolete-ci@example.invalid'",[$org]),'rejected forms create no contact');
$token=$consent->request($type,'consent-ci@example.invalid','Separate consent',$revision);
check(is_string($token)&&strlen($token)===64,'subscription token generated');
$sub=$s->one("SELECT r.id,r.status,r.token_hash FROM reminder_subscriptions r JOIN contacts c ON c.id=r.contact_id WHERE c.email='consent-ci@example.invalid'");
check($sub['status']==='pending'&&$sub['token_hash']!==$token,'consent pending, only token hash stored');
rejects(fn()=>$consent->confirm(str_repeat('a',64)),'invalid confirmation denied');
$revoke=$consent->confirm($token);
check($s->one('SELECT status FROM reminder_subscriptions WHERE id=?',[$sub['id']])['status']==='active','confirmation activates only verified token');
rejects(fn()=>$consent->confirm($token),'confirmation replay denied');
check($consent->request($type,'consent-ci@example.invalid','Separate consent')===null,'repeat opt-in preserves existing consent');
$s->setModules(['consultations','contacts']);
$consent->revoke($revoke);
check($s->one('SELECT status FROM reminder_subscriptions WHERE id=?',[$sub['id']])['status']==='revoked','withdrawal works while module disabled');
rejects(fn()=>$consent->revoke($revoke),'revoke replay denied');
$s->setModules(PortalStore::MODULES);
$race=$s->createSlot($type,$advisor,$next->modify('+4 hours')->format('Y-m-d\TH:i'));
$spawn=function(string $email)use($org,$type,$race){
    $proc=proc_open([PHP_BINARY,__DIR__.'/race_worker.php',(string)$org,(string)$type,(string)$race,$email],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('Race worker failed to start');
    fclose($pipes[0]);fclose($pipes[1]);fclose($pipes[2]);return $proc;
};
$first=$spawn('race-first@example.invalid');$secondProc=$spawn('race-second@example.invalid');
$results=[proc_close($first),proc_close($secondProc)];sort($results);
check($results===[0,2],'two independent processes: exactly one succeeds');
check(count($s->rows('SELECT id FROM bookings WHERE slot_id=?',[$race]))===1,'parallel booking persisted exactly once');
// Audit paging/search operates on the complete authorized data, not the
// first page of a client table. Roll back the temporary audit entries.
$db->beginTransaction();
try{
    for($i=1;$i<=55;$i++)$s->audit('ci.audit.server','ci_pagination',$i);
    $a->audit('ci.audit.server','ci_pagination',9999);
    $a->audit('ci.other.only','ci_pagination',9000);
    $choice=['scope'=>'mine','quick'=>[2=>'ci.audit.server']];
    $html=$c->page('audit','',false,$choice+['p'=>'2']);
    check(str_contains($html,'51–55 von 55 Einträgen')&&str_contains($html,'value="ci.audit.server" selected')&&!str_contains($html,'ci.other.only'),'event filter spans pages and respects actor scope');
    $html=$c->page('audit','',false,$choice+['reset'=>'1']);
    check(!str_contains($html,'value="ci.audit.server" selected'),'reset clears event filter');
    $filters=['scope'=>'mine','q'=>'ci.audit.server'];
    $html=$c->page('audit','',false,$filters);
    check(str_contains($html,'1–50 von 55 Einträgen')&&substr_count($html,'data-label="Ereignis">ci.audit.server')===50,'server audit first page contains all 50 own matches');
    $html=$c->page('audit','',false,$filters+['p'=>'2']);
    check(str_contains($html,'51–55 von 55 Einträgen')&&substr_count($html,'data-label="Ereignis">ci.audit.server')===5,'server audit second page contains five remaining own matches');
    $html=$c->page('audit','',false,['scope'=>'all','q'=>'ci.audit.server']);
    check(str_contains($html,'1–50 von 56 Einträgen'),'server audit all activities includes other organization user');
    $html=$c->page('audit','',false,$filters+['column'=>'2','contains'=>'never-found']);
    check(str_contains($html,'Keine Einträge entsprechen den Filtern.')&&!str_contains($html,'server-pagination'),'server audit advanced search covers full matching scope');
    $html=$c->page('audit','',false,$filters+['order'=>'4.asc']);
    check(str_contains($html,'aria-sort="ascending"')&&str_contains($html,'1–50 von 55 Einträgen'),'server audit sort keeps search and resets page');
}finally{$db->rollBack();}
/* The contact manager may contain more than one UI page. Both list
 * scopes must query the full organization and never hide a matching record. */
$db->beginTransaction();
try{
    for($i=1;$i<=51;$i++)\SprechstundenManager\Contacts::createOrFind($db,$org,'ci-paged-contact-'.$i.'@example.invalid','CI Paged Contact '.str_pad((string)$i,2,'0',STR_PAD_LEFT));
    $html=$c->page('contacts','',false,['scope'=>'active','q'=>'ci-paged-contact-','p'=>'2']);
    check(str_contains($html,'51–51 von 51 Einträgen')&&str_contains($html,'ci-paged-contact-51@example.invalid'),'Contact server second page');
    $html=$c->page('contacts','',false,['scope'=>'active','column'=>'1','contains'=>'ci-paged-contact-51@example.invalid']);
    check(str_contains($html,'ci-paged-contact-51@example.invalid')&&!str_contains($html,'ci-paged-contact-1@example.invalid'),'Contact server column search');
}finally{$db->rollBack();}
// Actor-less public/worker audit records must never appear in another organization.
// Re-run the exact backfill UPDATE statements on rollback-only historical fixtures.
$db->beginTransaction();
try{
    $db->exec("INSERT INTO organizations(name,timezone) VALUES('CI private audit tenant','Europe/Berlin')");
    $foreignOrg=(int)$db->lastInsertId();
    $foreignAdmin=Users::create($db,$foreignOrg,'ci-audit-tenant@example.invalid','CI-only-audit-password-123!','administrator');
    $foreign=new PortalStore($db,$foreignOrg,['id'=>$foreignAdmin,'roles'=>PortalAuth::roles($db,$foreignAdmin)]);
    $publicForeign=new PortalStore($db,$foreignOrg);$ownPublic=new PortalStore($db,$org);
    $foreignContact=\SprechstundenManager\Contacts::createOrFind($db,$foreignOrg,'ci-audit-foreign-contact@example.invalid','CI foreign audit contact');
    $localContact=\SprechstundenManager\Contacts::createOrFind($db,$org,'ci-audit-local-contact@example.invalid','CI local audit contact');
    $ownPublic->audit('ci.isolation.own','contact',$localContact);
    $publicForeign->audit('ci.isolation.foreign_public','contact',$foreignContact);
    $foreign->audit('ci.isolation.foreign_actor','contact',$foreignContact);
    $db->prepare("INSERT INTO audit_events(actor_id,event_code,entity_type,entity_id) VALUES(NULL,'ci.isolation.foreign_legacy','contact',?)")->execute([$foreignContact]);
    $db->prepare("INSERT INTO audit_events(actor_id,event_code,entity_type,entity_id) VALUES(NULL,'ci.isolation.own_legacy','contact',?)")->execute([$localContact]);
    $db->exec("INSERT INTO audit_events(actor_id,event_code,entity_type,entity_id) VALUES(NULL,'ci.isolation.unassigned','legacy_deleted_kind',99999999)");
    foreach(explode(';',file_get_contents(dirname(__DIR__).'/database/migrations/041_audit_organization_scope.sql')) as $statement){
        $statement=trim($statement);
        if(str_starts_with($statement,'UPDATE '))$db->exec($statement);
    }
    $html=$c->page('audit','',false,['scope'=>'all','q'=>'ci.isolation.']);
    check(str_contains($html,'ci.isolation.own')&&str_contains($html,'ci.isolation.own_legacy'),'own actor-less and historical audit records visible');
    check(!str_contains($html,'ci.isolation.foreign_')&&!str_contains($html,'ci.isolation.unassigned'),'foreign and unassignable records never leak into tenant audit');
    $html=(new PortalController($foreign))->page('audit','',false,['scope'=>'all','q'=>'ci.isolation.']);
    check(str_contains($html,'ci.isolation.foreign_public')&&str_contains($html,'ci.isolation.foreign_actor')&&str_contains($html,'ci.isolation.foreign_legacy')&&!str_contains($html,'ci.isolation.own'),'other tenant sees only its own public, actor and legacy records');
    check((bool)$db->query("SELECT id FROM audit_events WHERE event_code='ci.isolation.unassigned' AND organization_id IS NULL")->fetchColumn(),'unassignable historic record preserved without cross-tenant exposure');
}finally{$db->rollBack();}
// Test the account action against a separate identity so session revocation is observable.
$selfId=Users::create($db,$org,'account-test@example.invalid','CI-only-password-123!','administrator');
$self=$make($selfId);
$self->user['email']='account-test@example.invalid';
$accountController=new PortalController($self);
$appearance['appearance_revision']=$appearanceToken($self);
PersonalPortal::save($self,$appearance);
$oldPreferences=PersonalPortal::get($self);
$oldVersion=PortalAuth::version($db,$selfId);
$publicFields=['profile_revision'=>$profileToken($self,$selfId,'account'),'id'=>(string)$selfId,'name'=>'Öffentlicher Testname','email'=>'','phone'=>'','bio'=>'Test','published'=>'0'];
$accountController->act('profile_self',$publicFields);
foreach(['profile_self','profile_user','profile','profile_state'] as $profileAction){
    rejects(fn()=>$accountController->act($profileAction,array_replace($publicFields,['published'=>'1','name'=>'Veraltet'])),'stale public profile denied '.$profileAction);
}
$publicFields['profile_revision']=$profileToken($self,$selfId);
check($publicFields['profile_revision']===$profileToken($self,$selfId,'users'),'user and advisor profile forms share a snapshot');
$profileBefore=$self->one('SELECT * FROM advisor_profiles WHERE user_id=?',[$selfId]);
$staleFields=array_replace($publicFields,['name'=>'Veralteter Name','login_email'=>'other-login@example.invalid','original_login_email'=>'previous@example.invalid']);
rejects(fn()=>$accountController->act('profile',$staleFields),'stale advisor form must not overwrite current login');
rejects(fn()=>$accountController->act('profile_self',array_replace($staleFields,['original_login_email'=>'account-test@example.invalid'])),'public contact form cannot change login');
check($self->one('SELECT * FROM advisor_profiles WHERE user_id=?',[$selfId])===$profileBefore&&$self->one('SELECT email FROM users WHERE id=?',[$selfId])['email']==='account-test@example.invalid'&&PortalAuth::version($db,$selfId)===$oldVersion,'stale form preserves public fields, login and sessions');
$accountController->act('profile',array_replace($staleFields,['original_login_email'=>'account-test@example.invalid','login_email'=>'account-test@example.invalid','name'=>'Aktueller Name']));
check($self->one('SELECT public_name FROM advisor_profiles WHERE user_id=?',[$selfId])['public_name']==='Aktueller Name','current advisor form accepted');
$identityHtml=PersonalPortal::identity($self);
check(preg_match('/name="identity_revision" value="([a-f0-9]{64})"/',$identityHtml,$identityMatch)===1,'own profile supplies identity revision');
$identityRevision=$identityMatch[1];
rejects(fn()=>$accountController->act('personal_name',['name'=>'Ohne Revision']),'missing identity revision denied');
rejects(fn()=>$accountController->act('personal_name',['identity_revision'=>str_repeat('0',64),'name'=>'Veraltet','login_email'=>'account-edited@example.invalid']),'stale login change denied');
rejects(fn()=>$accountController->act('personal_name',['identity_revision'=>$identityRevision,'name'=>'Nicht übernommen','login_email'=>'portal-viewer@example.invalid']),'duplicate email rejected for own admin profile');
check(PersonalPortal::get($self)===$oldPreferences&&PortalAuth::version($db,$selfId)===$oldVersion,'failed email change preserves preferences, name and session');
$accountController->act('personal_name',['identity_revision'=>$identityRevision,'name'=>'Neuer Anzeigename','login_email'=>'account-edited@example.invalid']);
check($self->one('SELECT email FROM users WHERE id=?',[$selfId])['email']==='account-edited@example.invalid'&&PortalAuth::version($db,$selfId)!==$oldVersion,'own email updated and old sessions invalidated');
check(PersonalPortal::get($self)===array_replace($oldPreferences,['name'=>'Neuer Anzeigename']),'renaming own account retains personal appearance');
rejects(fn()=>$vc->act('personal_name',['name'=>'Unzulässig','login_email'=>'wrong@example.invalid']),'viewer cannot bypass readonly login field');
echo "Portal integration $n checks PASS\n";
