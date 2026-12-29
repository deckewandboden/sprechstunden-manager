<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{PortalStore,PortalAuth,PortalDenied,PortalController,Users,ConsultationTypes,LandingSections,ContactLifecycle,QuestionWorkflow,ReminderConsent,CalendarRules};
$db=SprechstundenManager\database(['dsn'=>getenv('TEST_DSN'),'username'=>getenv('TEST_DB_USER'),'password'=>getenv('TEST_DB_PASSWORD')]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_test')throw new RuntimeException('CI only');
$n=0;function ck(bool $b,string $label):void{global $n;if(!$b)throw new RuntimeException('FAIL '.$label);echo 'PASS '.(++$n).' '.$label.PHP_EOL;}
function denied(callable $f,string $label):void{try{$f();}catch(InvalidArgumentException|PortalDenied){ck(true,$label);return;}throw new RuntimeException('FAIL accepted '.$label);}
$org=(int)$db->query('SELECT id FROM organizations ORDER BY id LIMIT 1')->fetchColumn();
$user=fn($email)=>(int)$db->query("SELECT id FROM users WHERE email=".$db->quote($email))->fetchColumn();
$admin=$user('admin@example.invalid');$advisor=$user('workflow-advisor@example.invalid');$other=$user('workflow-other@example.invalid');$viewer=$user('portal-viewer@example.invalid');$editor=$user('portal-editor@example.invalid');
$make=fn($id)=>new PortalStore($db,$org,['id'=>$id,'organization_id'=>$org,'email'=>'test@example.invalid','roles'=>PortalAuth::roles($db,$id)]);
$s=$make($admin);$a=$make($advisor);$o=$make($other);$v=$make($viewer);$e=$make($editor);$p=new PortalStore($db,$org);
$c=new PortalController($s);$pc=new PortalController($p);$w=new QuestionWorkflow($s);$aw=new QuestionWorkflow($a);$archive=new ContactLifecycle($s);
$s->setModules(PortalStore::MODULES);
$type=ConsultationTypes::create($db,$org,'Content CI consultation',30);
$otherType=ConsultationTypes::create($db,$org,'Content other consultation',30);
$base=['title'=>'Content original','intro'=>'Public original content','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint'];
$draft=$base+['sections'=>['questions','topics','bookings']];
ck(LandingSections::get([])===LandingSections::DEFAULT,'legacy page default order');
ck(LandingSections::normalize(['none','topics','none'])===['topics'],'unused positions omitted');
ck(LandingSections::normalize([])===[],'all sections hidden');
denied(fn()=>LandingSections::normalize(['topics','topics']),'duplicate rejected');
denied(fn()=>LandingSections::normalize(['invalid']),'unknown section rejected');
denied(fn()=>LandingSections::normalize([['topics']]),'nested section rejected');
denied(fn()=>LandingSections::normalize('topics'),'non-array rejected');
denied(fn()=>LandingSections::normalize(array_fill(0,7,'none')),'too many positions rejected');
$topic=fn($name,$active=1)=>($s->run('INSERT INTO consultation_topics(organization_id,name,active) VALUES(?,?,?)',[$org,$name,$active])?$s->id():0);
$assigned=$topic('Content assigned');$unassigned=$topic('Content unassigned');$disabled=$topic('Content disabled',0);
foreach([$assigned,$disabled] as $t)$s->run('INSERT INTO type_topics(type_id,topic_id) VALUES(?,?)',[$type,$t]);
$s->saveLanding($type,$draft,true);
$first=(int)$s->one('SELECT id FROM landing_page_versions WHERE type_id=?',[$type])['id'];
ck($first>0,'first version saved');
ck($p->publicLanding($type)['sections']===$draft['sections'],'ordered published sections');
$page=$pc->publicPage($type);
ck(strpos($page,'Haben Sie bereits eine konkrete Frage?')<strpos($page,'Beratungsthemen')&&strpos($page,'Beratungsthemen')<strpos($page,'Persönlichen Beratungstermin vereinbaren'),'public ordered sections');
ck(str_contains($page,'Content assigned')&&!str_contains($page,'Content unassigned')&&!str_contains($page,'Content disabled'),'active assigned themes only');
ck(!str_contains($page,'Erinnern Sie mich an die Sprechstunde'),'hidden section absent');
ck(str_contains($page,'data-step="1"')&&str_contains($page,'data-step="2"'),'two step form rendered');
denied(fn()=>(new ReminderConsent($p))->request($type,'hidden@example.invalid','CI'),'hidden consent direct POST denied');
$next=array_replace($draft,['title'=>'Content changed','sections'=>['bookings','questions']]);
$e->saveLanding($type,$next,false);
ck($p->publicLanding($type)['title']===$base['title'],'draft isolated');
$preview=(new PortalController($e))->publicPage($type,true);
ck(str_contains($preview,'Content changed')&&strpos($preview,'Persönlichen Beratungstermin vereinbaren')<strpos($preview,'Haben Sie bereits eine konkrete Frage?'),'preview reflects draft order');
ck(!str_contains($preview,'value="public_question"')&&!str_contains($preview,'value="public_book"'),'preview cannot submit');
$e->saveLanding($type,$next,true);
ck($p->publicLanding($type)['title']==='Content changed','new version public');
ck(count($s->rows('SELECT id FROM landing_page_versions WHERE type_id=?',[$type]))===2,'second version stored');
$e->saveLanding($type,$next,true);
ck(count($s->rows('SELECT id FROM landing_page_versions WHERE type_id=?',[$type]))===2,'identical publication not duplicated');
$revision=PortalStore::landingRevision($e->landingRecord($type));
$e->restoreLanding($type,$first,$revision);
denied(fn()=>$e->saveLanding($type,$next,true,$type,$revision),'stale editor cannot publish over restored draft');
denied(fn()=>$e->restoreLanding($type,$first,$revision),'stale editor cannot replace latest draft');

foreach(['landing_publish','landing_unpublish','landing_delete'] as $action){
    try{$c->act($action,['id'=>(string)$type,'landing_revision'=>$revision]);throw new RuntimeException('Unexpected stale landing action');}
    catch(InvalidArgumentException $error){ck(str_contains($error->getMessage(),'inzwischen geändert'),'stale table action rejected '.$action);}
}
ck($p->publicLanding($type)['title']==='Content changed','restore draft only');
ck(str_contains($c->publicPage($type,true),'Content original'),'restored content visible in preview');
$db->beginTransaction();
try {
    $record=(int)$s->one('SELECT page_id FROM landing_page_versions WHERE id=? AND organization_id=?',[$first,$org])['page_id'];
    for($i=0;$i<55;$i++){
        $when=(new DateTimeImmutable('2097-01-01 10:00:00',new DateTimeZone('UTC')))->modify('+'.$i.' minutes')->format('Y-m-d H:i:s');
        $s->run('INSERT INTO landing_page_versions(page_id,type_id,organization_id,actor_id,published_json,published_at) VALUES(?,?,?,?,?,?)',[$record,$type,$org,$admin,json_encode($draft,JSON_THROW_ON_ERROR),$when]);$newest=$s->id();
    }
    $versions=$c->page('landing','',false,['edit'=>(string)$record]);
    ck(str_contains($versions,'57 von 57 Einträgen')&&str_contains($versions,'data-label="Version">'.$first.'<')&&str_contains($versions,'data-label="Version">'.$newest.'<'),'all published landing versions available past old twenty ceiling');
    ck(str_contains($versions,'data-page-size="50"')&&str_contains($versions,'Veröffentlicht (UTC)'),'landing version table local pagination and date filter');
    ck(str_contains($versions,'data-confirm-record="Version '.$first.' · ')&&str_contains($versions,'Der aktuelle Entwurf wird durch diese Fassung ersetzt.'),'restore requires themed explicit confirmation');
    $editorVersions=(new PortalController($e))->page('landing','',false,['edit'=>(string)$record]);
    ck(str_contains($editorVersions,'data-label="Version">'.$first.'<')&&str_contains($editorVersions,'data-label="Version">'.$newest.'<'),'authorized editor retains full version history');
}finally{$db->rollBack();}

denied(fn()=>$e->restoreLanding($otherType,$first),'foreign type version denied');
denied(fn()=>$v->restoreLanding($type,$first),'viewer restore denied');
denied(fn()=>$a->saveLanding($type,$draft,true),'advisor publish denied');
$s->saveLanding($type,array_replace($draft,['sections'=>[]]),true);
denied(fn()=>$p->publicSlots($type),'hidden available slots denied');
denied(fn()=>$p->book($type,99999,'hidden@example.invalid','Hidden'),'hidden booking denied');
denied(fn()=>$p->intake($type,'hidden@example.invalid','Hidden','Question','Body'),'hidden question denied');
$s->saveLanding($type,$draft,true);
denied(fn()=>$p->intake($type,'content@example.invalid','CI','Question','Body',$unassigned),'unassigned topic rejected');
denied(fn()=>$p->intake($type,'content@example.invalid','CI','Question','Body',$disabled),'inactive topic rejected');
$q=$p->intake($type,'content@example.invalid','Content contact','Question','Body',$assigned);
$cid=(int)$w->question($q)['contact_id'];
ck((int)$s->one('SELECT topic_id FROM question_topics WHERE question_id=?',[$q])['topic_id']===$assigned,'topic saved with question');
ck($w->question($q)['topic_name']==='Content assigned','topic in detail');
denied(fn()=>$aw->question($q),'unassigned detail denied');
denied(fn()=>$aw->note($q,'Not allowed'),'unassigned note denied');
$s->question($q,'in_progress',$advisor);
ck((int)$aw->question($q)['id']===$q,'assigned detail allowed');
$pageRecord=(int)$s->one('SELECT id FROM landing_page_records WHERE organization_id=? AND type_id=? ORDER BY id LIMIT 1',[$org,$type])['id'];
$s->run("INSERT INTO open_session_plans(organization_id,type_id,page_id,advisor_id,status,config_json) VALUES(?,?,?,?,'planned','{}')",[$org,$type,$pageRecord,$advisor]);
$plan=$s->id();$s->run("INSERT INTO open_session_occurrences(plan_id,local_date,starts_at,ends_at) VALUES(?, '2098-01-10','2098-01-10 10:00:00','2098-01-10 11:00:00')",[$plan]);$occ=$s->id();
$a->question($q,'in_progress',null,$type,$occ);
ck((int)$w->question($q)['occurrence_id']===$occ,'question linked to concrete session');
ck(str_contains($c->questionDetail($q),'10.01.2098'),'linked session shown');
ck(str_contains($c->questionDetail($q),'Content contact · Kontakt aus Anfrageformular'),'no email fallback in question heading');
$privacyDoc=['privacy'=>'https://example.invalid/privacy'];
foreach([true,false] as $isPreview){
    $questionHtml=\SprechstundenManager\LandingReference::question($type,$privacyDoc,'',$isPreview);
    ck(substr_count($questionHtml,'href="https://example.invalid/privacy"')===($isPreview?0:2),'privacy links only in public form');
    ck(str_contains($questionHtml,'name="privacy" value="1" required'),'privacy acknowledgement retained');
}

 // Exercise historical questions outside the old 300-row ceiling and
 // verify administrator / assigned-advisor scopes, filters and local dates.
$db->beginTransaction();
try {
    for($i=0;$i<305;$i++){
        $subject='CI-Inbox-History '.str_pad((string)$i,3,'0',STR_PAD_LEFT);
        $qid=SprechstundenManager\Questions::create($db,$org,$cid,$type,$subject,'Historical question body');
        $s->run('INSERT INTO question_assignments(question_id,advisor_id) VALUES(?,?)',[$qid,$i===304?$other:$advisor]);
        if($i===0){
            $oldQuestion=$qid;
            $s->run("UPDATE questions SET status='closed' WHERE id=?",[$qid]);
            $s->run('INSERT INTO question_occurrences(question_id,occurrence_id) VALUES(?,?)',[$qid,$occ]);
        }
    }
    $baseFilter=['scope'=>'inbox','q'=>'CI-Inbox-History'];
    $adminList=$c->page('questions','',false,$baseFilter);
    ck(str_contains($adminList,'305 von ')&&str_contains($adminList,'CI-Inbox-History 304')&&!str_contains($adminList,'CI-Inbox-History 000'),'question history first page');
    $last=$c->page('questions','',false,$baseFilter+['p'=>'7']);
    ck(str_contains($last,'Seite 7 / 7')&&str_contains($last,'CI-Inbox-History 000'),'question history oldest page');
    $advisorController=new PortalController($a);
    $advisorList=$advisorController->page('questions','',false,$baseFilter);
    ck(str_contains($advisorList,'304 von ')&&!str_contains($advisorList,'CI-Inbox-History 304')&&str_contains($advisorList,'CI-Inbox-History 303'),'question history advisor restricted');
    $otherList=(new PortalController($o))->page('questions','',false,$baseFilter);
    ck(str_contains($otherList,'1 von ')&&str_contains($otherList,'CI-Inbox-History 304')&&!str_contains($otherList,'CI-Inbox-History 303'),'question history other advisor restricted');
    $localDate=PortalStore::fromUtc('2098-01-10 10:00:00')->setTimezone(CalendarRules::timezone($s->organization()['timezone']))->format('Y-m-d');
    $filtered=$advisorController->page('questions','',false,$baseFilter+['quick'=>[5=>'Abgeschlossen'],'from'=>$localDate,'to'=>$localDate,'column'=>'3','contains'=>'000']);
    ck(str_contains($filtered,'1 von ')&&str_contains($filtered,'CI-Inbox-History 000')&&!str_contains($filtered,'CI-Inbox-History 001')&&str_contains($filtered,'?question_detail='.$oldQuestion),'question history combined local date state and column filters');
    $shownTime=PortalStore::fromUtc('2098-01-10 10:00:00')->setTimezone(CalendarRules::timezone($s->organization()['timezone']))->format('d.m.Y, H:i');
    $byTime=$advisorController->page('questions','',false,$baseFilter+['column'=>'1','contains'=>$shownTime]);
    ck(str_contains($byTime,'CI-Inbox-History 000')&&!str_contains($byTime,'CI-Inbox-History 001'),'column filter matches displayed local time on oldest page');
    $byTime=$advisorController->page('questions','',false,['scope'=>'inbox','q'=>$shownTime]);
    ck(str_contains($byTime,'CI-Inbox-History 000'),'full-text filter matches displayed local time');
    $s->run('UPDATE open_session_occurrences SET cancelled=1 WHERE id=?',[$occ]);
    $byTime=$advisorController->page('questions','',false,$baseFilter+['column'=>'1','contains'=>$shownTime.' (Abgesagt)']);
    ck(str_contains($byTime,'CI-Inbox-History 000'),'cancelled label searchable alongside local time');
    $sorted=$c->page('questions','',false,$baseFilter+['order'=>'3.asc']);
    ck(str_contains($sorted,'CI-Inbox-History 000')&&!str_contains($sorted,'CI-Inbox-History 304'),'question history full-result sorting');
    denied(fn()=>(new PortalController($v))->page('questions','',false,$baseFilter),'question history viewer denied');
}finally{$db->rollBack();}

denied(fn()=>$s->question($q,'in_progress',null,$otherType,$occ),'incompatible question type and topic rejected');
denied(fn()=>$s->question($q,'in_progress',null,$type,99999999),'unknown occurrence rejected');
denied(fn()=>(new SprechstundenManager\OpenSessionPlans($s))->remove($plan,'delete_occurrence',$occ),'linked future occurrence deletion rejected');
$s->question($q,'in_progress',null,$type,0);
ck($w->question($q)['occurrence_id']===null,'explicit unlink preserved');
$s->run('DELETE FROM open_session_plans WHERE id=?',[$plan]);
denied(fn()=>(new QuestionWorkflow($o))->answer($q,'Denied',true),'foreign answer rejected');
denied(fn()=>(new QuestionWorkflow($v))->question($q),'viewer detail rejected');
denied(fn()=>$aw->note($q,' '),'empty note rejected');
ck($aw->note($q,'Private <note>')>0,'advisor note saved');
ck($w->note($q,'Admin note')>0,'admin note saved');
ck(count($aw->notes($q))===2,'both notes visible');
$db->beginTransaction();
try {
    for($i=0;$i<205;$i++)$s->run('INSERT INTO question_notes(question_id,actor_id,note_body) VALUES(?,?,?)',[$q,$advisor,'CI-History-Note-'.str_pad((string)$i,3,'0',STR_PAD_LEFT)]);
    $notesFirst=$aw->notesPage($q);
    ck($notesFirst['total']===207&&count($notesFirst['notes'])===50&&$notesFirst['pages']===5&&$notesFirst['notes'][0]['note_body']==='CI-History-Note-204','all notes counted and first page bounded');
    $notesLast=$aw->notesPage($q,99);
    ck($notesLast['page']===5&&count($notesLast['notes'])===7&&in_array('CI-History-Note-000',array_column($notesLast['notes'],'note_body'),true),'oldest notes returned and page clamped');
    ck(count($w->notes($q))===207,'complete internal notes history available');
    $lastPage=$c->questionDetail($q,'',false,['notes_page'=>'5','scope'=>'question-history','q'=>'question.note']);
    ck(str_contains($lastPage,'von 207 Notizen · Seite 5 / 5')&&str_contains($lastPage,'CI-History-Note-000')&&str_contains($lastPage,'Private &lt;note&gt;')&&!str_contains($lastPage,'CI-History-Note-204'),'complete note pagination in record');
    ck(str_contains($lastPage,'question_detail='.$q.'&amp;scope=question-history&amp;q=question.note&amp;notes_page=4')&&str_contains($lastPage,'name="notes_page" value="5"'),'note and audit filters keep record and page context');
    denied(fn()=>(new QuestionWorkflow($o))->notesPage($q),'other advisor notes denied');
    denied(fn()=>(new QuestionWorkflow($v))->notesPage($q),'viewer notes denied');
}finally{$db->rollBack();}
denied(fn()=>$w->delete($q),'note history blocks deletion');

$jobsBefore=count($s->rows('SELECT id FROM delivery_jobs'));
$aw->answer($q,'First draft',false);
ck($w->draft($q)['state']==='draft','draft saved');
$aw->answer($q,'Prepared reply',true);
ck($w->draft($q)['state']==='prepared','prepared answer state');
ck(count($s->rows('SELECT id FROM delivery_jobs'))===$jobsBefore,'no external answer delivery queued');
$aw->answer($q,'Edited reply',false);
ck($w->draft($q)['state']==='draft'&&$w->draft($q)['draft_body']==='Edited reply','edit resets preparation');
$detail=$c->questionDetail($q);
ck(str_contains($detail,'Private &lt;note&gt;')&&!str_contains($detail,'Private <note>'),'note HTML escaped');
ck(str_contains($detail,'Edited reply')&&str_contains($detail,'Content assigned'),'detail content rendered');
$db->beginTransaction();
try {
    for($i=0;$i<205;$i++)$s->audit('ci.question.history.'.str_pad((string)$i,3,'0',STR_PAD_LEFT),'question',$q);
    $historyFilters=['scope'=>'question-history','q'=>'ci.question.history.'];
    $record=$c->questionDetail($q,'',false,$historyFilters);
    ck(str_contains($record,'205 von ')&&str_contains($record,'data-label="Aktion">ci.question.history.204<')&&!str_contains($record,'data-label="Aktion">ci.question.history.000<'),'question audit first page');
    ck(str_contains($record,'name="question_detail" value="'.$q.'"'),'question audit submits to same question record');
    $oldest=$c->questionDetail($q,'',false,$historyFilters+['p'=>'5']);
    ck(str_contains($oldest,'Seite 5 / 5')&&str_contains($oldest,'data-label="Aktion">ci.question.history.000<')&&!str_contains($oldest,'data-label="Aktion">ci.question.history.204<'),'question audit full history oldest page');
    $advisorController=new PortalController($a);
    $filtered=$advisorController->questionDetail($q,'',false,$historyFilters+['column'=>'2','contains'=>'000']);
    ck(str_contains($filtered,'1 von ')&&str_contains($filtered,'data-label="Aktion">ci.question.history.000<')&&!str_contains($filtered,'data-label="Aktion">ci.question.history.204<'),'assigned advisor audit filters');
    $sorted=$advisorController->questionDetail($q,'',false,$historyFilters+['order'=>'2.asc']);
    ck(str_contains($sorted,'data-label="Aktion">ci.question.history.000<')&&!str_contains($sorted,'data-label="Aktion">ci.question.history.204<'),'question audit full-result sorting');
    denied(fn()=>(new PortalController($o))->questionDetail($q,'',false,$historyFilters),'other advisor question history denied');
    denied(fn()=>(new PortalController($v))->questionDetail($q,'',false,$historyFilters),'viewer question history denied');
}finally{$db->rollBack();}

denied(fn()=>$archive->archive($cid),'open question blocks archive');
$s->question($q,'closed',null);
$archive->archive($cid);
ck((bool)$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$cid]),'contact archived');
ck(count($w->notes($q))===2,'archive preserves notes');
ck(str_contains($c->page('contacts'),'Archivierte Kontakte'),'archive UI');
denied(fn()=>$archive->archive($cid),'duplicate archive rejected');
denied(fn()=>$a->question($q,'open',null),'archived contact reopen denied');
denied(fn()=>(new ContactLifecycle($a))->restore($cid),'advisor restore denied');
denied(fn()=>$c->act('contact_rename',['id'=>(string)$cid,'name'=>'No']),'archived contact rename denied');
$archive->restore($cid);
ck(!$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$cid]),'admin restores identity');
denied(fn()=>$archive->restore($cid),'nonarchived restore rejected');
$archive->archive($cid);
$q2=$p->intake($type,'content@example.invalid','Returning contact','Another question','Body');
ck((int)$w->question($q2)['contact_id']===$cid,'returning visitor preserves identity');
ck(!$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$cid]),'returning contact active');
ck(!$s->one('SELECT topic_id FROM question_topics WHERE question_id=?',[$q2]),'optional topic may be absent');
ck(count($w->notes($q))===2,'returning visitor preserves historical notes');
$s->question($q2,'closed',null);
$s->saveLanding($type,$base,true);
$consent=new ReminderConsent($p);$token=$consent->request($type,'content@example.invalid','Content contact');
denied(fn()=>$archive->archive($cid),'pending consent blocks archival');
$revoke=$consent->confirm($token);
denied(fn()=>$archive->archive($cid),'active consent blocks archival');
$consent->revoke($revoke);
$archive->archive($cid);
$archive->restore($cid);
ck($s->one('SELECT status FROM reminder_subscriptions WHERE contact_id=?',[$cid])['status']==='revoked','restore never restores consent');
$future=(new DateTimeImmutable('today',CalendarRules::timezone($s->organization()['timezone'])))->modify('+42 days')->setTime(16,0);
$slot=$s->createSlot($type,$advisor,$future->format('Y-m-d\TH:i'));
$p->book($type,$slot,'content@example.invalid','Contact');
denied(fn()=>$archive->archive($cid),'future booked slot blocks archival');
$s->cancelSlot($slot,'CI only');
$archive->archive($cid);
ck((bool)$s->one('SELECT contact_id FROM contact_archives WHERE contact_id=?',[$cid]),'cancelled booking permits archival');
ck(count($s->rows('SELECT id FROM landing_page_versions WHERE type_id=?',[$type]))>=4,'version history retained');
echo "Content workflows $n checks PASS\n";
