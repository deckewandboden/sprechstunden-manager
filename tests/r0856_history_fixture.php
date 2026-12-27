<?php
declare(strict_types=1);
// Synthetic, non-dispatchable records only; run after the visual fixture.
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/PortalController.php';
use SprechstundenManager\{Config,PortalStore};
if(getenv('CI')!=='true'||getenv('SM_TEST_ISOLATED')!=='1')throw new RuntimeException('CI only');
$c=Config::load(dirname(__DIR__).'/private/config.json');
$db=\SprechstundenManager\database($c['database']);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='sm_web_test')throw new RuntimeException('Isolated database required');
$f=json_decode(file_get_contents('/tmp/sm-r0856-fixture.json'),true,512,JSON_THROW_ON_ERROR);
$org=(int)$db->query('SELECT organization_id FROM users WHERE email=\'webadmin@example.invalid\'')->fetchColumn();
$s=new PortalStore($db,$org);
if(($argv[1]??'')==='cleanup'){
    $s->run("DELETE FROM message_outbox WHERE organization_id=? AND subject LIKE 'CI Archivserie Browser %' AND recipient LIKE 'ci-archive-browser-%@example.invalid' AND sealed_body IS NULL AND state IN ('sent','unknown')",[$org]);
    exit;
}
if($s->one("SELECT id FROM message_outbox WHERE organization_id=? AND subject LIKE 'CI Archivserie Browser %' AND recipient LIKE 'ci-archive-browser-%@example.invalid' LIMIT 1",[$org]))throw new RuntimeException('History fixture already exists');
$db->beginTransaction();
try{
    for($i=0;$i<305;$i++){
        $old=$i===0;
        $s->run('INSERT INTO message_outbox(organization_id,kind,entity_id,dedupe,recipient,subject,guard_hash,state,created_at) VALUES(?,?,?,?,?,?,?,?,?)',[$org,'question_reply',$f['contact'],hash('sha256','ci-archive-browser-'.$i),sprintf('ci-archive-browser-%03d@example.invalid',$i),'CI Archivserie Browser '.$i,hash('sha256','ci-archive-browser-guard-'.$i),$old?'unknown':'sent',$old?'2020-01-01 23:59:59':'2021-01-01 10:00:00']);
    }
    $db->commit();
}catch(Throwable $e){$db->rollBack();throw $e;}
