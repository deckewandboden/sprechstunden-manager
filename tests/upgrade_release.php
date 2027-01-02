<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Installer.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,Installer,Migrator,PortalStore,PortalAuth,ConsultationTypes,PortalImages,Users,Contacts,Questions,OpenConsultation};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1'||PHP_SAPI!=='cli')throw new RuntimeException('CI only');
$mode=$argv[1]??'';$root=dirname(__DIR__);
$c=['database'=>['dsn'=>'mysql:host=127.0.0.1;port=3306;dbname=sm_upgrade_test;charset=utf8mb4','username'=>'sm_upgrade_test','password'=>'ci-upgrade-only']];
if($mode==='restore')$c['database']['dsn']=str_replace('sm_upgrade_test','sm_upgrade_restore',$c['database']['dsn']);
$db=SprechstundenManager\database($c['database']);
if(!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['sm_upgrade_test','sm_upgrade_restore'],true))throw new RuntimeException('CI database only');
function ck(bool $b,string $label):void{if(!$b)throw new RuntimeException('FAIL '.$label);echo "PASS $label\n";}
function snapshots(PDO $db):array{
    $tables=['organizations','users','roles','user_roles','organization_settings','organization_modules','consultation_types','contacts','questions','consultation_slots','bookings','advisor_profiles','consultation_topics','type_topics','landing_page_versions','portal_image_files'];
    $ret=[];foreach($tables as $t){$rows=[];foreach($db->query('SELECT '.($t==='advisor_profiles'?'user_id,public_name,public_email,public_phone,bio,published':($t==='consultation_topics'?'id,organization_id,name,active':($t==='contacts'?'id,organization_id,email,display_name':'*'))).' FROM '.$t)->fetchAll() as $r)$rows[]=hash('sha256',serialize($r));sort($rows);$ret[$t]=$rows;}return $ret;
}
function auditSnapshot(PDO $db):array{return $db->query('SELECT id,actor_id,event_code,entity_type,entity_id,created_at FROM audit_events ORDER BY id')->fetchAll();}
if($mode==='seed'){
    $denied=false;
    try{Migrator::apply($db,true);}catch(PDOException $ex){$denied=$ex->getCode()==='42S02';}
    ck($denied&&!$db->query('SHOW TABLES')->fetchAll(),'upgrade path cannot bootstrap an empty database or write a ledger');
    Installer::initialize($db,'CI existing organization','upgrade-admin@example.invalid','CI-upgrade-admin-password-123!');
    Config::create($root.'/private/config.json',$c);
    $org=(int)$db->query('SELECT id FROM organizations')->fetchColumn();$admin=(int)$db->query('SELECT id FROM users')->fetchColumn();
    $s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'upgrade-admin@example.invalid','roles'=>PortalAuth::roles($db,$admin)]);
    $s->setModules(PortalStore::MODULES);
    $advisor=Users::create($db,$org,'upgrade-advisor@example.invalid','CI-upgrade-advisor-password-123!','advisor');
    $viewer=Users::create($db,$org,'upgrade-viewer@example.invalid','CI-upgrade-viewer-password-123!','viewer');
    $s->run('INSERT INTO advisor_profiles(user_id,public_name,bio,published) VALUES(?,?,?,1)',[$advisor,'Existing advisor','Existing bio']);
    $s->setting('company_phone','+49 0000 123');$s->setting('brand_name','Existing brand');
    $type=ConsultationTypes::create($db,$org,'Existing KI type',60);
    $s->run('INSERT INTO contacts(organization_id,email,display_name) VALUES(?,?,?)',[$org,'upgrade-contact@example.invalid','Existing customer']);$contact=$s->id();
    Questions::create($db,$org,$contact,$type,'Existing subject','Existing question');
    $s->run("INSERT INTO consultation_slots(organization_id,type_id,advisor_id,starts_at,ends_at,status) VALUES(?,?,?,'2026-01-05 13:00:00','2026-01-05 14:00:00','booked')",[$org,$type,$advisor]);
    $slot=$s->id();$s->run('INSERT INTO bookings(slot_id,contact_id) VALUES(?,?)',[$slot,$contact]);
    $s->run('INSERT INTO consultation_topics(organization_id,name) VALUES(?,?)',[$org,'Existing topic']);
    $s->run('INSERT INTO type_topics(type_id,topic_id) VALUES(?,?)',[$type,$s->id()]);
    $cfg=['host'=>$advisor,'first'=>'2027-01-11','last'=>'2027-04-05','start'=>'11:00','end'=>'12:00','repeat'=>'weekly','format'=>'online','place'=>'','link'=>'https://teams.microsoft.com/l/meetup-join/mock-only','exceptions'=>[]];
    $doc=['title'=>'Existing published page','intro'=>'Existing content','privacy'=>'https://example.invalid/privacy','imprint'=>'https://example.invalid/imprint','sections'=>['appointment'],'open'=>$cfg];
    $json=json_encode($doc,JSON_THROW_ON_ERROR);
    $s->run('INSERT INTO landing_page_records(id,organization_id,type_id,published_type_id,draft_json,published_json,published_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())',[$type,$org,$type,$type,$json,$json]);
    $s->run('INSERT INTO landing_page_versions(page_id,type_id,organization_id,actor_id,published_json) VALUES(?,?,?,?,?)',[$type,$type,$org,$admin,$json]);
    $s->run('INSERT INTO landing_page_records(organization_id,draft_json) VALUES(?,?)',[$org,json_encode(['title'=>'Independent draft'])]);$draft=$s->id();
    $logo=base64_decode(trim(file_get_contents(__DIR__.'/reference_logo.webp.b64')),true);
    PortalImages::save($s,'organization_logo',$org,$logo);
    require_once $root.'/app/MfaKey.php';
    require_once $root.'/app/Totp.php';
    $mfa=\SprechstundenManager\MfaKey::load($root.'/private/mfa.key',true);
    $secret=\SprechstundenManager\Totp::encode(random_bytes(20));
    $s->run('INSERT INTO user_mfa(user_id,encrypted_secret,last_counter) VALUES(?,?,0)',[$advisor,\SprechstundenManager\MfaKey::seal($secret,$advisor,$mfa)]);
    $s->run("INSERT INTO audit_events(actor_id,event_code,entity_type,entity_id) VALUES(NULL,'ci.legacy.public','contact',?)",[$contact]);
    $s->run("INSERT INTO audit_events(actor_id,event_code,entity_type,entity_id) VALUES(NULL,'ci.legacy.unmapped','legacy_removed_kind',?)",[999999]);
    $expected=['audit'=>auditSnapshot($db),'snapshot'=>snapshots($db),'page'=>$type,'draft'=>$draft,'doc'=>$doc,'org'=>$org,'admin'=>$admin,'advisor'=>$advisor,'config'=>hash_file('sha256',$root.'/private/config.json'),'mfa'=>hash_file('sha256',$root.'/private/mfa.key'),'logo'=>hash('sha256',PortalImages::read($s,'organization_logo',$org)['bytes'])];
    file_put_contents('/tmp/sm-upgrade-data.json',json_encode($expected,JSON_THROW_ON_ERROR));
    ck((int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===19,'R08.56/58 schema 001–019 initialized with existing records');
    exit;
}
$e=json_decode(file_get_contents('/tmp/sm-upgrade-data.json'),true,512,JSON_THROW_ON_ERROR);
$org=$e['org'];$admin=$e['admin'];
$s=new PortalStore($db,$org,['id'=>$admin,'organization_id'=>$org,'email'=>'upgrade-admin@example.invalid','roles'=>PortalAuth::roles($db,$admin)]);
if($mode==='restore'){
    ck((int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===19,'original backup restored into separate database');
    ck(snapshots($db)===$e['snapshot'],'restored backup row fingerprints exact');
    ck(auditSnapshot($db)===$e['audit'],'restored legacy audit records exact');
    exit;
}
if($mode==='pending'){
    $keyFile=$root.'/private/mfa.key';
    $savedKey=file_get_contents($keyFile);
    $imageFile=$root.'/private/'.$db->query('SELECT file_path FROM portal_image_files LIMIT 1')->fetchColumn();
    $savedImage=file_get_contents($imageFile);
    try{
        unlink($keyFile);
        $blocked=false;
        try{Migrator::apply($db,true);}catch(RuntimeException $ex){$blocked=$ex->getMessage()==='MFA key unavailable';}
        ck($blocked&&!file_exists($keyFile),'missing private key blocks update without regeneration');
        file_put_contents($keyFile,bin2hex(random_bytes(32)));chmod($keyFile,0600);
        $blocked=false;
        try{Migrator::apply($db,true);}catch(RuntimeException $ex){$blocked=$ex->getMessage()==='MFA credential unavailable';}
        ck($blocked,'unrelated installation key cannot unlock existing MFA credentials');
        file_put_contents($keyFile,$savedKey);
        file_put_contents($imageFile,$savedImage^str_repeat("\x01",strlen($savedImage)));
        $blocked=false;
        try{Migrator::apply($db,true);}catch(RuntimeException $ex){$blocked=$ex->getMessage()==='Stored image missing or different.';}
        ck($blocked,'damaged image of identical length blocks upgrade before DDL');
    }finally{
        file_put_contents($keyFile,$savedKey);chmod($keyFile,0600);
        file_put_contents($imageFile,$savedImage);
    }
    $out=[];$code=1;
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/bin/update.php').' --check',$out,$code);
    ck($code===0&&count($out)===30&&str_contains($out[0],'28'),'read-only CLI identifies all pending steps');
    $db->beginTransaction();
    try{
        $db->exec('UPDATE users SET active=0');
        $denied=false;
        try{Migrator::apply($db,true);}catch(RuntimeException $ex){$denied=$ex->getMessage()==='Existing active administrator required';}
        ck($denied&&$db->inTransaction(),'no DDL without active administrator');
    }finally{if($db->inTransaction())$db->rollBack();}
    $db->beginTransaction();
    try{
        $db->exec("INSERT INTO organizations(name) VALUES('Unexpected second organization')");
        $denied=false;
        try{Migrator::apply($db,true);}catch(RuntimeException $ex){$denied=$ex->getMessage()==='Exactly one organization required';}
        ck($denied&&$db->inTransaction(),'no DDL on ambiguous organization');
    }finally{if($db->inTransaction())$db->rollBack();}
    $db->beginTransaction();
    try{
        $db->exec('DELETE FROM schema_migrations');
        $denied=false;
        try{Migrator::apply($db,true);}catch(RuntimeException $ex){$denied=$ex->getMessage()==='Existing migration history required';}
        ck($denied&&$db->inTransaction(),'no DDL with erased migration ledger');
    }finally{if($db->inTransaction())$db->rollBack();}
    passthru('python3 '.escapeshellarg(__DIR__.'/upgrade_in_place.py'),$inPlaceStatus);
    ck($inPlaceStatus===0,'same-directory update and stale file detection');
    $copyConfig=$c['database'];$copyConfig['dsn']=str_replace('dbname=sm_upgrade_test;', 'dbname=sm_upgrade_restore;', $copyConfig['dsn']);
    $copy=SprechstundenManager\database($copyConfig);
    ck(snapshots($copy)===$e['snapshot']&&!Migrator::pending($copy),'in-place upgrade retains 16 business table fingerprints');
    ck(count(Migrator::pending($db))===28,'migration gate detects all twenty-eight pending migrations');
    ck(snapshots($db)===$e['snapshot'],'pre-update requests left existing business records unchanged');
    exit;
}
if($mode!=='verify')throw new RuntimeException('Unknown test mode');
ck(!Migrator::pending($db)&&(int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===47,'all 47 migrations valid and applied');
ck((int)$db->query('SELECT COUNT(*) FROM question_occurrences')->fetchColumn()===0,'upgrade does not fabricate session assignments for historic questions');
ck((int)$db->query('SELECT COUNT(*) FROM consultation_type_defaults')->fetchColumn()===0,'new type defaults do not infer standards from existing scheduled records');
ck((int)$db->query('SELECT COUNT(*) FROM absence_details')->fetchColumn()===0,'new absence metadata does not modify existing calendar blocks');
ck((int)$db->query('SELECT COUNT(*) FROM topic_defaults')->fetchColumn()===0,'new topic defaults do not assign existing advisors or reminders');
ck((int)$db->query('SELECT COUNT(*) FROM calendar_periods')->fetchColumn()===0,'new calendar period table does not fabricate records');
ck($s->calendarPolicy()===['holiday'=>true,'school'=>true],'legacy holiday semantics retained');
ck((int)$db->query('SELECT COUNT(*) FROM booking_details')->fetchColumn()===0,'new booking metadata does not fabricate topic or reminder on existing records');
ck(snapshots($db)===$e['snapshot'],'16 business tables retain exact original rows');
ck((int)$db->query("SELECT COUNT(*) FROM contacts WHERE company<>''")->fetchColumn()===0,'existing contacts retain identity and get an empty optional company');
ck(auditSnapshot($db)===$e['audit'],'migration preserves all original audit fields');
ck(!(int)$db->query('SELECT COUNT(*) FROM audit_events WHERE organization_id IS NULL')->fetchColumn(),'single-organization legacy system and public records retain their organization');
ck((int)$db->query('SELECT COUNT(*) FROM consultation_topics WHERE duration_minutes IS NOT NULL')->fetchColumn()===0,'existing topics retain legacy type duration');
$profile=$s->one('SELECT public_company,public_website,public_contact_visible FROM advisor_profiles WHERE user_id=?',[$e['advisor']]);ck($profile['public_company']===''&&$profile['public_website']===''&&(int)$profile['public_contact_visible']===1,'new profile metadata defaults preserve existing publication');
ck(hash_file('sha256',$root.'/private/config.json')===$e['config'],'private DB/Graph configuration byte identical');
ck(hash_file('sha256',$root.'/private/mfa.key')===$e['mfa'],'MFA key byte identical');
ck(hash('sha256',PortalImages::read($s,'organization_logo',$org)['bytes'])===$e['logo'],'stored logo byte identical');
$oldLogo=PortalImages::read($s,'organization_logo',$org)['bytes'];
PortalImages::save($s,'organization_logo_dark',$org,$oldLogo);
ck(PortalImages::exists($s,'organization_logo_dark',$org),'upgraded database accepts independent dark logo');
PortalImages::remove($s,'organization_logo_dark',$org);
ck(hash('sha256',PortalImages::read($s,'organization_logo',$org)['bytes'])===$e['logo'],'dark logo cleanup leaves existing standard logo intact');

$page=$s->landingRecord($e['page']);$doc=$e['doc'];unset($doc['open']);
ck(json_decode($page['published_json'],true)===$doc&&json_decode($page['draft_json'],true)===$doc,'published and draft landing content, ID and URL preserved');
ck(json_decode($s->landingRecord($e['draft'])['draft_json'],true)['title']==='Independent draft','unassigned draft retained');
$plans=$s->rows('SELECT * FROM open_session_plans WHERE organization_id=?',[$org]);
ck(count($plans)===1&&(int)$plans[0]['advisor_id']===$e['advisor']&&(int)$plans[0]['page_id']===$e['page']&&$plans[0]['status']==='planned','published schedule and relationships migrated');
ck((int)$s->one('SELECT COUNT(*) n FROM open_session_occurrences WHERE plan_id=?',[$plans[0]['id']])['n']===13,'all 13 recurring dates migrated');
ck((int)$db->query('SELECT COUNT(*) FROM open_session_reports')->fetchColumn()===0,'no fabricated historical attendance');
Migrator::apply($db);ck((int)$db->query('SELECT COUNT(*) FROM open_session_occurrences')->fetchColumn()===13,'second update idempotent, no duplicate dates');
// CI only: reproduce the immediate pre-043 table with real pre-existing periods.
// The original migration checksums are never changed.
$db->exec("ALTER TABLE calendar_periods ADD CONSTRAINT sm_ci_legacy_period_kind CHECK (kind IN ('school','special','company'))");
$db->exec('ALTER TABLE calendar_periods DROP CONSTRAINT sm_calendar_period_kind_v2');
$db->exec('ALTER TABLE calendar_periods DROP COLUMN notes');
$db->exec("DELETE FROM schema_migrations WHERE version IN ('043_calendar_period_details.sql','044_contact_details.sql','045_occurrence_calendar_sequence.sql','046_personal_connections.sql','047_personal_mail.sql')");
$s->run("INSERT INTO calendar_periods(organization_id,starts_at,ends_at,kind,label,region,closed) VALUES(?, '2027-05-17 22:00:00','2027-05-19 22:00:00','school','Existing school','Existing region',0)",[$org]);$oldPeriod=$s->id();
$s->run("INSERT INTO calendar_periods(organization_id,starts_at,ends_at,kind,label,region,closed) VALUES(?, '2027-05-20 22:00:00','2027-05-21 22:00:00','special','Existing special','',1)",[$org]);$oldSpecial=$s->id();
$beforePeriods=$db->query('SELECT id,organization_id,starts_at,ends_at,kind,label,region,closed FROM calendar_periods ORDER BY id')->fetchAll();
ck(count(Migrator::pending($db))===5,'42-to-47 migration gate detects exactly five pending migrations');
Migrator::apply($db);
ck($beforePeriods===$db->query('SELECT id,organization_id,starts_at,ends_at,kind,label,region,closed FROM calendar_periods ORDER BY id')->fetchAll(),'42-to-43 calendar records retain exact previous fields');
ck((int)$db->query("SELECT COUNT(*) FROM calendar_periods WHERE notes<>''")->fetchColumn()===0,'preexisting periods receive empty notes only');
$s->run("UPDATE calendar_periods SET kind='bridge',notes='CI saved note' WHERE id=?",[$oldSpecial]);
$afterPeriods=$db->query('SELECT * FROM calendar_periods ORDER BY id')->fetchAll();
// Simulate committed DDL with an interrupted ledger write.
$db->exec("DELETE FROM schema_migrations WHERE version IN ('043_calendar_period_details.sql','044_contact_details.sql','045_occurrence_calendar_sequence.sql','046_personal_connections.sql','047_personal_mail.sql')");
Migrator::apply($db);
ck($afterPeriods===$db->query('SELECT * FROM calendar_periods ORDER BY id')->fetchAll(),'restart-safe 043 retains completed calendar changes');
$rejected=false;try{$s->run("UPDATE calendar_periods SET closed=1 WHERE id=?",[$oldPeriod]);}catch(PDOException){$rejected=true;}
ck($rejected,'school period cannot become a blocking period even at database level');
$s->run('DELETE FROM calendar_periods WHERE id IN (?,?)',[$oldPeriod,$oldSpecial]);
ck(!Migrator::pending($db)&&(int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn()===47,'migration ledger complete after restart test');
// The new optional fields must not infer identity or assignment for existing contacts.
ck((int)$db->query("SELECT COUNT(*) FROM contacts WHERE first_name<>'' OR last_name<>'' OR source<>'unknown' OR owner_user_id IS NOT NULL OR notes IS NOT NULL")->fetchColumn()===0,'44 added no inferred names or assignments');
$db->exec("ALTER TABLE contacts DROP FOREIGN KEY sm_contact_owner");
$db->exec("ALTER TABLE contacts DROP COLUMN first_name,DROP COLUMN last_name,DROP COLUMN source,DROP COLUMN owner_user_id,DROP COLUMN notes");
$db->exec("DELETE FROM schema_migrations WHERE version IN ('044_contact_details.sql','045_occurrence_calendar_sequence.sql','046_personal_connections.sql','047_personal_mail.sql')");
$beforeContacts=$db->query('SELECT id,organization_id,email,display_name,company FROM contacts ORDER BY id')->fetchAll();
ck(count(Migrator::pending($db))===4,'43-to-47 migration gate detects exactly four pending migrations');
Migrator::apply($db);
ck($beforeContacts===$db->query('SELECT id,organization_id,email,display_name,company FROM contacts ORDER BY id')->fetchAll(),'43-to-44 contacts retain all legacy fields');
$cid=(int)$beforeContacts[0]['id'];
Contacts::details($db,$org,$cid,'Existing','customer','CI company','manual',$e['advisor'],'CI note');
$afterContacts=$db->query('SELECT * FROM contacts ORDER BY id')->fetchAll();
$db->exec("DELETE FROM schema_migrations WHERE version IN ('044_contact_details.sql','045_occurrence_calendar_sequence.sql','046_personal_connections.sql','047_personal_mail.sql')");
Migrator::apply($db);
ck($afterContacts===$db->query('SELECT * FROM contacts ORDER BY id')->fetchAll(),'interrupted ledger write preserves saved contact metadata');
$beforeOccurrences=$db->query('SELECT * FROM open_session_occurrences ORDER BY id')->fetchAll();
ck(count($beforeOccurrences)===13&&array_sum(array_column($beforeOccurrences,'calendar_sequence'))===0,'initial calendar revision is zero for all legacy occurrences');
$db->exec('ALTER TABLE open_session_occurrences DROP COLUMN calendar_sequence');
$db->exec("DELETE FROM schema_migrations WHERE version IN ('045_occurrence_calendar_sequence.sql','046_personal_connections.sql','047_personal_mail.sql')");
ck(count(Migrator::pending($db))===3,'44-to-47 upgrade detects missing revision column migration');
// The oldest fixture predates Teams attendance. Also exercise a populated
// revision-44 database with legal holds and irreversible redaction markers.
foreach(array_slice($beforeOccurrences,0,2) as $index=>$event){
    $oid=(int)$event['id'];
    $db->prepare('INSERT INTO open_session_reports(occurrence_id,report_key,received_at,meeting_start,meeting_end) VALUES(?,?,?,?,?)')
        ->execute([$oid,hash('sha256','archive-'.$oid),$event['ends_at'],$event['starts_at'],$event['ends_at']]);
    $db->prepare("INSERT INTO open_session_attendance_state(occurrence_id,revision,attempts,state,last_attempt_at) VALUES(?,7,0,'imported',?)")
        ->execute([$oid,$event['ends_at']]);
    if($index===0){
        $mail='historical-attendee@example.invalid';
        $end=PortalStore::utc(PortalStore::fromUtc($event['starts_at'])->modify('+10 minutes'));
        $intervals=json_encode([['join'=>$event['starts_at'],'leave'=>$end,'seconds'=>600]],JSON_THROW_ON_ERROR);
        $db->prepare('INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended,first_join_at,last_leave_at,intervals_json) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$oid,hash('sha256','record-'.$oid),hash('sha256',$mail),'Historical attendee',$mail,600,$event['starts_at'],$end,$intervals]);
        $db->prepare("INSERT INTO privacy_holds(organization_id,entity_kind,entity_id,reason) VALUES(?,'attendance',?,'CI preservation')")
            ->execute([$org,$oid]);
    }else{
        $db->prepare("INSERT INTO open_session_attendees(occurrence_id,record_key,participant_key,display_name,email,seconds_attended) VALUES(?,?,NULL,'Anonymisierte Teilnahme',NULL,0)")
            ->execute([$oid,hash('sha256','redacted-'.$oid)]);
        $db->prepare('INSERT INTO privacy_attendance_locked(organization_id,occurrence_id,fully_redacted) VALUES(?,?,1)')
            ->execute([$org,$oid]);
    }
}
$db->prepare("INSERT INTO open_session_attendance_state(occurrence_id,revision,attempts,state,last_attempt_at) VALUES(?,9,0,'deleted',UTC_TIMESTAMP())")
    ->execute([$beforeOccurrences[2]['id']]);
$archiveSnapshot=static function(PDO $db):array{
    $snapshot=[];
    foreach(['open_session_reports','open_session_attendees','open_session_attendance_state','privacy_attendance_locked','privacy_holds'] as $table){
        $snapshot[$table]=$db->query("SELECT * FROM ".$table." ORDER BY 1,2")->fetchAll(PDO::FETCH_ASSOC);
        ck(!empty($snapshot[$table]),'archive fixture populated '.$table);
    }
    return $snapshot;
};
$beforeArchive=$archiveSnapshot($db);
// Repeat the physical backup drill on the populated revision-44 schema.
// Only the two disposable databases created by upgrade-preservation are used.
// Never put a dump or any row values in job logs or uploaded artifacts.
$restoreConfig=$c['database'];
$restoreConfig['dsn']=str_replace('dbname=sm_upgrade_test;', 'dbname=sm_upgrade_restore;', $restoreConfig['dsn']);
$restored=SprechstundenManager\database($restoreConfig);
ck($db->query('SELECT DATABASE()')->fetchColumn()==='sm_upgrade_test' &&
    $restored->query('SELECT DATABASE()')->fetchColumn()==='sm_upgrade_restore','separate CI source and recovery databases');
$compareBackup=static function(PDO $source,PDO $copy):void {
    $tables=static function(PDO $connection):array{
        $names=$connection->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        sort($names,SORT_STRING);
        return $names;
    };
    $names=$tables($source);
    ck($names===$tables($copy),'backup restore has the same table set');
    foreach($names as $name){
        if(!preg_match('/^[a-zA-Z0-9_]+$/D',$name))throw new RuntimeException('Unexpected fixture table');
        $fingerprint=static function(PDO $connection)use($name):array{
            $hashes=[];
            foreach($connection->query("SELECT * FROM `".$name."`") as $row)$hashes[]=hash('sha256',serialize($row));
            sort($hashes,SORT_STRING);
            return $hashes;
        };
        if($fingerprint($source)!==$fingerprint($copy))throw new RuntimeException('Restore mismatch in '.$name);
    }
    ck(count($names)>0,'full row comparison passed for '.count($names).' restored tables');
};
$dump=tmpfile();
if(!$dump)throw new RuntimeException('Unable to create isolated backup stream');
try{
    $client=['--no-defaults','--protocol=tcp','--host=127.0.0.1','--port=3306','--user=sm_upgrade_test','--default-character-set=utf8mb4'];
    $run=static function(array $args,array $streams)use($restoreConfig):void{
        $process=proc_open($args,$streams,$pipes,null,['PATH'=>getenv('PATH'),'MYSQL_PWD'=>$restoreConfig['password']]);
        if(!is_resource($process)||proc_close($process)!==0)throw new RuntimeException('CI backup or restore failed');
    };
    $run(['mariadb-dump',...$client,'--single-transaction','--skip-lock-tables','--hex-blob','sm_upgrade_test'],[1=>$dump,2=>STDERR]);
    if(!rewind($dump))throw new RuntimeException('Cannot read test dump');
    $run(['mariadb',...$client,'sm_upgrade_restore'],[0=>$dump,1=>STDOUT,2=>STDERR]);
}finally{fclose($dump);}
$compareBackup($db,$restored);
ck($beforeArchive===$archiveSnapshot($restored),'physical restore retains attendance, holds, redactions and deletion revisions');
ck(Migrator::pending($restored)===Migrator::pending($db),'recovered migration ledger matches source');
Migrator::apply($restored);
ck(!Migrator::pending($restored)&&$beforeArchive===$archiveSnapshot($restored),'restored database upgrades with protected archive intact');
ck($beforeOccurrences===$restored->query('SELECT * FROM open_session_occurrences ORDER BY id')->fetchAll(),'restored calendar retains all occurrence identities and revisions');

Migrator::apply($db);
ck($beforeOccurrences===$db->query('SELECT * FROM open_session_occurrences ORDER BY id')->fetchAll(),'44-to-47 upgrade preserves occurrence identities, dates and status');
ck($beforeArchive===$archiveSnapshot($db),'44-to-47 preserves reports, attendance intervals, hold, deleted state and reimport lock');
$db->exec('UPDATE open_session_occurrences SET calendar_sequence=7 ORDER BY id LIMIT 1');
$afterOccurrences=$db->query('SELECT * FROM open_session_occurrences ORDER BY id')->fetchAll();
$db->exec("DELETE FROM schema_migrations WHERE version IN ('045_occurrence_calendar_sequence.sql','046_personal_connections.sql','047_personal_mail.sql')");
Migrator::apply($db);
ck(!Migrator::pending($db)&&$afterOccurrences===$db->query('SELECT * FROM open_session_occurrences ORDER BY id')->fetchAll(),'interrupted calendar revision migration preserves existing revisions');
ck($beforeArchive===$archiveSnapshot($db),'migration restart retains all archive fields and privacy protections');
$db->exec("DELETE FROM schema_migrations WHERE version IN ('045_occurrence_calendar_sequence.sql','046_personal_connections.sql','047_personal_mail.sql')");
$db->exec('ALTER TABLE open_session_occurrences MODIFY calendar_sequence INT UNSIGNED NULL DEFAULT 0');
$denied=false;
try{Migrator::apply($db,true);}catch(RuntimeException $ex){$denied=$ex->getMessage()==='Unexpected calendar revision column.';}
ck($denied&&count(Migrator::pending($db))===3,'unexpected calendar revision column cannot be marked migrated');
$db->exec('ALTER TABLE open_session_occurrences MODIFY calendar_sequence INT UNSIGNED NOT NULL DEFAULT 0');
Migrator::apply($db,true);
ck(!Migrator::checkUpgrade($db)&&$afterOccurrences===$db->query('SELECT * FROM open_session_occurrences ORDER BY id')->fetchAll(),'validated revision repair retains calendar data');
$db->beginTransaction();
try{
    $dedupe=bin2hex(random_bytes(32));
    $mailKey=hash_hmac('sha256','sm-notification-v1',\SprechstundenManager\MfaKey::load($root.'/private/mfa.key'),true);
    $iv=random_bytes(12);$tag='';
    $cipher=openssl_encrypt('test message','aes-256-gcm',$mailKey,OPENSSL_RAW_DATA,$iv,$tag,'sm-message-v1:'.$org.':'.$dedupe,16);
    $s->run("INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,sealed_body,guard_hash) VALUES(?,'test',1,?,'test@example.invalid','test',?,?)",[$org,$dedupe,$iv.$tag.$cipher,$dedupe]);
    ck(!Migrator::checkUpgrade($db),'existing encrypted queue verified without dispatch');
    $s->run('UPDATE message_outbox SET sealed_body=? WHERE dedupe=?',[random_bytes(48),$dedupe]);
    $blocked=false;
    try{Migrator::checkUpgrade($db);}catch(RuntimeException $ex){$blocked=$ex->getMessage()==='Nachricht konnte nicht entschlüsselt werden.';}
    ck($blocked&&$db->inTransaction(),'unreadable queued message blocks upgrade without writing');
}finally{$db->rollBack();}
echo "Upgrade preservation PASS\n";
