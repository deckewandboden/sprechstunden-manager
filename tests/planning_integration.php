<?php
declare(strict_types=1);
namespace SM;
if(PHP_SAPI!=='cli'||getenv('SM_TEST_ISOLATED')!=='1'||getenv('SM_TEST_DB_NAME')!=='sm_test')throw new \RuntimeException('Isolated CI only');
foreach(['Core','Install','Users','Schedule','Domain','Graph'] as $f)require __DIR__.'/../app/'.$f.'.php';
$p=db(getConfig());$cfg=getConfig();if($cfg['database']!=='sm_test'||$cfg['host']!=='127.0.0.1')throw new \RuntimeException('Unexpected test DB');
$n=0;
function verify(bool $ok,string $label): void {global $n;if(!$ok)throw new \RuntimeException('FAIL '.$label);$n++;echo "PASS $label\n";}
function mustReject(callable $f): bool {try{$f();return false;}catch(InputError|Denied){return true;}}
// Test an actual R09 -> R10 migration using only the isolated regression database.
$before=[scalar($p,'SELECT COUNT(*) FROM sm_users'),scalar($p,'SELECT COUNT(*) FROM sm_worktime'),scalar($p,'SELECT COUNT(*) FROM sm_bookings'),scalar($p,'SELECT COUNT(*) FROM sm_graph_jobs')];
foreach(['sm_series_days','sm_series','sm_calendar_periods','sm_worktime_modes','sm_org_worktime'] as $t)$p->exec('DROP TABLE '.$t);
run($p,"DELETE FROM sm_migrations WHERE version='003'");migrate($p);migrate($p);
verify((string)scalar($p,'SELECT MAX(version) FROM sm_migrations')==='003'&&$before===[scalar($p,'SELECT COUNT(*) FROM sm_users'),scalar($p,'SELECT COUNT(*) FROM sm_worktime'),scalar($p,'SELECT COUNT(*) FROM sm_bookings'),scalar($p,'SELECT COUNT(*) FROM sm_graph_jobs')]&&worktimeMode($p,2)==='individual','R09 upgrade preserves accounts, dates, Graph jobs, explicit worktime and is idempotent');
// Synthetic data only. Do not remove prior unresolved jobs: verify they remain protected.
run($p,"UPDATE sm_graph_config SET mode='off' WHERE id=1");
$u=userById($p,1);$advisor=userById($p,2);$reader=userById($p,3);
$tz=zone($p);$first=new \DateTimeImmutable('+21 days',$tz);$day=$first->format('Y-m-d');$next=$first->modify('+7 days')->format('Y-m-d');$third=$first->modify('+14 days')->format('Y-m-d');$fourth=$first->modify('+21 days')->format('Y-m-d');$weekday=(string)$first->format('N');
$work=['weekday'=>$weekday,'starts'=>'09:00','ends'=>'18:00','pause_start'=>'12:00','pause_end'=>'13:00'];
orgWorktime($p,$u,$work);verify(mustReject(fn()=>orgWorktime($p,$advisor,$work)),'organization worktime admin only');
run($p,"INSERT INTO sm_users(name,login_email,password_hash,role,bio) VALUES('Synthetic substitute','substitute@example.invalid',?,'advisor','')",[password_hash('Test-only-12345!',PASSWORD_DEFAULT)]);
$rep=(int)$p->lastInsertId();$rp=userById($p,$rep);
verify(worktimeMode($p,$rep)==='organization'&&effectiveWorktime($p,$rep,(int)$weekday)['starts']==='09:00:00','new advisor inherits organization');
saveWorktime($p,$rp,['user_id'=>(string)$rep]+array_replace($work,['starts'=>'10:00']));
verify(worktimeMode($p,$rep)==='individual'&&effectiveWorktime($p,$rep,(int)$weekday)['starts']==='10:00:00','individual override');
saveWorktimeMode($p,$rp,['user_id'=>(string)$rep,'mode'=>'organization']);
verify(effectiveWorktime($p,$rep,(int)$weekday)['starts']==='09:00:00','switch back to organization without deleting individual profile');
saveRegion($p,$u,['region'=>'NW']);
$period=['id'=>'0','region'=>'NW','starts'=>$day,'ends'=>$day,'title'=>'Test Schulferien','source'=>'','kind'=>'school'];
savePeriod($p,$u,$period);
verify(!periodBlocks($p,$day),'school holiday never blocks');
savePeriod($p,$u,array_replace($period,['kind'=>'closure','starts'=>$next,'ends'=>$next,'title'=>'Test Betrieb geschlossen']));
verify(periodBlocks($p,$next)&&!periodBlocks($p,$day),'regional closure blocks dates');
verify(mustReject(fn()=>saveRegion($p,$advisor,['region'=>'BE'])),'advisor cannot change holiday region');
$absence=['id'=>'0','user_id'=>'2','starts'=>$third,'ends'=>$third,'reason'=>'holiday','replacement_id'=>(string)$rep];
saveAbsence($p,$u,$absence);
verify(effectiveAdvisor($p,2,$third)===$rep&&effectiveAdvisor($p,2,$day)===2,'absence resolves distinct substitute only during period');
verify(mustReject(fn()=>saveAbsence($p,$u,$absence)),'overlapping absence rejected');
$series=['type_id'=>'1','advisor_id'=>'2','first_day'=>$day,'last_day'=>$third,'every_weeks'=>'1','start'=>'11:00','end'=>'12:00','location'=>'Test room'];
verify(mustReject(fn()=>createSeries($p,$u,$series))&&(int)scalar($p,'SELECT COUNT(*) FROM sm_series')===0,'strict series atomic rollback on closure');
$id=createSeries($p,$u,$series+['skip_blocked'=>'1']);
$ds=rows($p,'SELECT d.*,s.advisor_id FROM sm_series_days d LEFT JOIN sm_sessions s ON s.id=d.session_id WHERE d.series_id=? ORDER BY day',[$id]);
verify(count($ds)===3&&$ds[0]['result']==='scheduled'&&(int)$ds[0]['advisor_id']===2&&$ds[1]['result']==='blocked'&&$ds[2]['result']==='scheduled'&&(int)$ds[2]['advisor_id']===$rep,'series logs closure and uses replacement');
verify(mustReject(fn()=>createSeries($p,$u,$series+['skip_blocked'=>'1']))&&mustReject(fn()=>createSeries($p,$advisor,$series)),'series duplicate and role guard');
verify(mustReject(fn()=>removeSeries($p,$u,$id)),'series with upcoming dates cannot disappear');
$topic=one($p,'SELECT * FROM sm_topics WHERE id=1');$times=slots($p,$topic,$third);
verify(in_array('14:00',$times,true)&&!in_array('11:00',$times,true)&&!in_array('12:30',$times,true),'replacement slots use own booked time and inherited pause');
$c=['first_name'=>'Plan','last_name'=>'Test','email'=>'plan-only@example.invalid','company'=>'Synthetic'];
verify(mustReject(fn()=>requestBooking($p,$advisor,1,$third,'14:00',$c))&&mustReject(fn()=>requestBooking($p,$u,1,$third,'14:00',$c+['expected_advisor'=>'2'])),'unauthorized or stale substitute assignment blocked');
$b=requestBooking($p,$u,1,$third,'14:00',$c+['expected_advisor'=>(string)$rep]);confirmBooking($p,$rp,$b);
verify((int)scalar($p,'SELECT advisor_id FROM sm_bookings WHERE id=?',[$b])===$rep,'actual replacement owns booking');
$move=['id'=>(string)$b,'advisor_id'=>'2','date'=>$fourth,'time'=>'14:30'];
verify(mustReject(fn()=>rescheduleBooking($p,$advisor,$move))&&mustReject(fn()=>rescheduleBooking($p,$reader,$move)),'foreign and reader rescheduling denied');
rescheduleBooking($p,$u,$move);
$row=one($p,'SELECT * FROM sm_bookings WHERE id=?',[$b]);
verify($row['status']==='requested'&&(int)$row['advisor_id']===2&&$row['sync_status']==='local','local reschedule preserves ID and resets confirmation');
verify(mustReject(fn()=>savePeriod($p,$u,array_replace($period,['kind'=>'closure','title'=>'Conflicting closure','starts'=>$fourth,'ends'=>$fourth])))&&!periodBlocks($p,$fourth),'calendar change conflicting with booking rolls back');
$abs=array_replace($absence,['starts'=>$fourth,'ends'=>$fourth,'reason'=>'ill']);
verify(mustReject(fn()=>saveAbsence($p,$u,$abs))&&effectiveAdvisor($p,2,$fourth)===2,'absence with existing booking blocked unless explicit transfer');
saveAbsence($p,$u,$abs+['transfer_local'=>'1']);
verify((int)scalar($p,'SELECT advisor_id FROM sm_bookings WHERE id=?',[$b])===$rep,'approved local absence transfer');
verify(mustReject(fn()=>orgWorktime($p,$u,['weekday'=>$weekday],true))&&effectiveWorktime($p,$rep,(int)$weekday)!==null,'inherited worktime conflict rolls back');
$protected=one($p,"SELECT id FROM sm_bookings WHERE sync_status='error' LIMIT 1");
verify($protected!==null&&mustReject(fn()=>rescheduleBooking($p,$u,['id'=>(string)$protected['id'],'advisor_id'=>'2','date'=>$fourth,'time'=>'15:00'])),'uncertain Graph bookings remain protected');
// Local next session selection never treats skipped date as real.
$earlier=nextSession($p,1);verify($earlier!==null&&$earlier['status']==='scheduled','next session is a real scheduled entry');
$h=germanHolidays(2027,'NW');verify($h['2027-03-26']==='Karfreitag'&&isset($h['2027-05-27'])&&!isset($h['2027-03-08']),'state holiday dates');
$ics="BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20270610\r\nDTEND;VALUE=DATE:20270612\r\nSUMMARY:Testferien\r\nEND:VEVENT\r\nEND:VCALENDAR";
verify(schoolIcs($ics)===[['2027-06-10','2027-06-11','Testferien']]&&mustReject(fn()=>schoolIcs(str_replace('SUMMARY:','RRULE:FREQ=YEARLY'."\r\n".'SUMMARY:',$ics))),'school ICS exclusive end and recurrence rejection');
// Verify actual new calendar routes cannot fall back to local availability when the substitute has no token.
run($p,"UPDATE sm_graph_config SET mode='read' WHERE id=1");
verify(mustReject(fn()=>slots($p,$topic,$third)),'substitute calendar connection missing blocks availability');
$beforeSeries=(int)scalar($p,'SELECT COUNT(*) FROM sm_series');
verify(mustReject(fn()=>createSeries($p,$u,array_replace($series,['first_day'=>$third,'last_day'=>$third,'start'=>'15:00','end'=>'16:00'])))&&(int)scalar($p,'SELECT COUNT(*) FROM sm_series')===$beforeSeries,'Graph series preflight failure rolls back even if dates otherwise available');
run($p,"UPDATE sm_graph_config SET mode='off' WHERE id=1");
echo "$n planning integration groups PASS\n";
