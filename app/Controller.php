<?php
declare(strict_types=1);
namespace SM;
use PDO;

function savedContact(PDO $p,array $u,array $a): void {
    needAdmin($u);needModule($p,'contacts');$id=integer($a,'id',0);
    $first=text($a,'first_name',100);$last=text($a,'last_name',100);$company=text($a,'company',180,false);$email=email($a,'email');
    tx($p,function()use($p,$u,$id,$first,$last,$company,$email){
        if($id){if(!one($p,'SELECT id FROM sm_contacts WHERE id=? FOR UPDATE',[$id]))throw new InputError('Kontakt fehlt.');run($p,'UPDATE sm_contacts SET first_name=?,last_name=?,company=?,email=? WHERE id=?',[$first,$last,$company,$email,$id]);}
        else {run($p,'INSERT INTO sm_contacts(first_name,last_name,company,email) VALUES(?,?,?,?)',[$first,$last,$company,$email]);$id=(int)$p->lastInsertId();}
        audit($p,$u,'contact',$id,'saved');
    });
}
function deleteQuestion(PDO $p,array $u,int $id): void {needAdmin($u);needModule($p,'questions');tx($p,function()use($p,$u,$id){if(!one($p,'SELECT id FROM sm_questions WHERE id=? FOR UPDATE',[$id]))throw new InputError('Frage fehlt.');run($p,'DELETE FROM sm_questions WHERE id=?',[$id]);audit($p,$u,'question',$id,'deleted');});}
function logoUpdate(PDO $p,array $u,array $a,bool $remove): void {
    needAdmin($u);$kind=choice($a,'kind',['logo','logo_dark']);$name=$remove?'':imageUpload($_FILES['image']??[]);
    try{tx($p,function()use($p,$u,$kind,$name){setSetting($p,$kind,$name);audit($p,$u,'branding',null,'image_updated',['kind'=>$kind,'removed'=>$name==='']);});}catch(\Throwable $e){if($name)@unlink(imagePath($name));throw $e;}
}
function action(PDO $p,array $u,string $route,array $a): array {
    checkCsrf($a);$act=text($a,'action',50);$params=[];
    $allow=[
        'organization'=>['org','logo','logo-remove'],'users'=>['save-user','delete-user','image','image-remove'],'profile'=>['profile','password','image','image-remove','graph-connect','graph-check','graph-disconnect'],'integrations'=>['graph-config','graph-map'],'modules'=>['modules'],'types'=>['save-type','delete-type'],'topics'=>['save-topic','delete-topic'],'worktime'=>['save-worktime','delete-worktime','worktime-mode','save-org-worktime','delete-org-worktime'],'absences'=>['save-absence','delete-absence'],'closed'=>['save-closed','delete-closed','save-region','save-period','delete-period','import-holidays','import-school'],'sessions'=>['save-session','cancel-session','delete-session','create-series','remove-series'],'bookings'=>['request-booking','confirm-booking','cancel-booking','delete-booking','graph-retry','graph-abandon','reschedule-booking'],'contacts'=>['save-contact','delete-contact'],'questions'=>['save-question','delete-question'],'reminders'=>['pause-reminder','resume-reminder','withdraw-reminder','delete-reminder'],'landing-config'=>['save-landing']
    ];
    if(!in_array($act,$allow[$route]??[],true))throw new Denied('Aktion nicht zulässig.');
    switch($act){
        case 'org':saveOrganization($p,$u,$a);break;
        case 'logo':case 'logo-remove':logoUpdate($p,$u,$a,$act==='logo-remove');break;
        case 'save-user':$params=['id'=>saveUser($p,$u,$a)];break;
        case 'delete-user':deleteUser($p,$u,integer($a,'id'));break;
        case 'image':case 'image-remove':
            $id=integer($a,'id');if($route==='users')needAdmin($u);else if($id!==(int)$u['id']||($a['kind']??'')!=='profile_image')throw new Denied('Nur eigenes Profilbild.');
            setImage($p,$u,$id,choice($a,'kind',['profile_image','avatar_image']),$_FILES,$act==='image-remove');if($route==='users')$params=['id'=>$id];break;
        case 'graph-config':graphSaveConfig($p,$u,$a);break;
        case 'graph-map':graphMap($p,$u,$a);break;
        case 'graph-connect':graphBegin($p,$u);break;
        case 'graph-check':graphCheckOwn($p,$u);break;
        case 'graph-disconnect':graphDisconnect($p,$u);break;
        case 'graph-retry':graphRetry($p,$u,integer($a,'id'));break;
        case 'graph-abandon':graphAbandon($p,$u,integer($a,'id'));break;
        case 'profile':saveProfile($p,$u,$a);break;
        case 'password':changePassword($p,$u,$a);break;
        case 'modules':saveModules($p,$u,$a);break;
        case 'save-type':saveType($p,$u,$a);break;
        case 'delete-type':deleteMaster($p,$u,'type',integer($a,'id'));break;
        case 'save-topic':saveTopic($p,$u,$a);break;
        case 'delete-topic':deleteMaster($p,$u,'topic',integer($a,'id'));break;
        case 'worktime-mode':saveWorktimeMode($p,$u,$a);break;
        case 'save-org-worktime':case 'delete-org-worktime':orgWorktime($p,$u,$a,$act==='delete-org-worktime');break;
        case 'save-region':saveRegion($p,$u,$a);break;
        case 'save-period':savePeriod($p,$u,$a);break;
        case 'delete-period':deletePeriod($p,$u,integer($a,'id'));break;
        case 'import-holidays':importHolidays($p,$u,$a);break;
        case 'import-school':importSchool($p,$u,$a,$_FILES);break;
        case 'create-series':$params=['series'=>createSeries($p,$u,$a)];break;
        case 'remove-series':removeSeries($p,$u,integer($a,'id'));break;
        case 'reschedule-booking':rescheduleBooking($p,$u,$a);break;
        case 'save-worktime':saveWorktime($p,$u,$a);break;
        case 'delete-worktime':deleteWorktime($p,$u,$a);break;
        case 'save-absence':saveAbsence($p,$u,$a);break;
        case 'delete-absence':deleteAbsence($p,$u,integer($a,'id'));break;
        case 'save-closed':saveClosedDay($p,$u,$a);break;
        case 'delete-closed':deleteClosedDay($p,$u,$a);break;
        case 'save-session':saveSession($p,$u,$a);break;
        case 'cancel-session':case 'delete-session':changeSession($p,$u,integer($a,'id'),$act==='delete-session');break;
        case 'request-booking':requestBooking($p,$u,integer($a,'topic'),dateValue($a,'date'),clock($a,'time'),$a);break;
        case 'confirm-booking':confirmBooking($p,$u,integer($a,'id'));break;
        case 'cancel-booking':case 'delete-booking':cancelBooking($p,$u,integer($a,'id'),$act==='delete-booking');break;
        case 'save-contact':savedContact($p,$u,$a);break;
        case 'delete-contact':deleteMaster($p,$u,'contact',integer($a,'id'));break;
        case 'save-question':saveQuestion($p,$u,$a);$params=['id'=>integer($a,'id')];break;
        case 'delete-question':deleteQuestion($p,$u,integer($a,'id'));break;
        case 'save-landing':saveLanding($p,$u,$a);$params=['id'=>integer($a,'type_id')];break;
        case 'pause-reminder':case 'resume-reminder':case 'withdraw-reminder':case 'delete-reminder':reminderAction($p,$u,integer($a,'id'),explode('-',$act)[0]);break;
        default:throw new Denied('Aktion nicht verfügbar.');
    }
    return $params;
}
function csv(PDO $p,array $u): never {
    needAdmin($u);needModule($p,'contacts');
    header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="kontakte.csv"');
    $f=fopen('php://output','wb');fwrite($f,"\xEF\xBB\xBF");fputcsv($f,['Vorname','Nachname','Organisation','E-Mail'],';','"','');
    foreach(rows($p,'SELECT first_name,last_name,company,email FROM sm_contacts ORDER BY last_name,first_name') as $c)fputcsv($f,array_map(fn($x)=>csvCell($x),array_values($c)),';','"','');
    fclose($f);exit;
}
