<?php
declare(strict_types=1);
namespace SM;
use PDO;
use DateTimeImmutable;
function publicForm(string $slug,string $action): string {
    return formStart('landing',$action,['slug'=>$slug]).'<label class="sm-trap" aria-hidden="true">Feld leer lassen<input name="website_trap" tabindex="-1" autocomplete="off"></label>';
}
function landingRender(PDO $p,int $type,array $cfg,bool $preview=false,string $message=''): void {
    $s=settings($p);$t=one($p,'SELECT * FROM sm_types WHERE id=?',[$type]);if(!$t)throw new InputError('Sprechstundentyp fehlt.');
    $up=nextSession($p,$type);$who=(int)($up['advisor_id']??$t['advisor_id']);$pr=publicProfile($p,$who);$slug=$t['slug'];
    $accent=preg_match('/^#[0-9a-f]{6}$/iD',$s['accent'])?$s['accent']:'#0054a6';
    $photo=$pr['avatar']?'<img src="'.e($preview?url('admin-avatar',['id'=>$who]):url('public-avatar',['slug'=>$slug])).'" alt="'.e($pr['name']).'">':'';
    headHtml($cfg['title']);echo '<body class="sm-public" style="--sm-accent:'.e($accent).'"><header>'.brand($s).'<div>'.e(implode(' · ',array_filter([$pr['phone'],$pr['email']]))).'</div></header>';
    if($preview)echo '<div class="notice">Gespeicherter Entwurf · keine Formularübermittlung '.linkBtn('Zur Konfiguration','landing-config',['id'=>$type]).'</div>';
    else echo '<div class="notice">'.e(graphMode($p)==='off'?'Testbetrieb: Termine und Fragen werden lokal erfasst. Kein automatischer E-Mail-Versand.':'Beratungsanfragen werden mit der Outlook-Verfügbarkeit abgeglichen. Eine Einladung erfolgt erst nach Freigabe.').'</div>';
    if($message)echo '<div class="notice" role="status">'.e($message).'</div>';
    foreach($cfg['modules'] as $m){
        switch($m){
            case 'hero':
                echo '<section class="hero"><div><h1>'.e($cfg['title']).'</h1><p class="sm-description">'.e($cfg['intro']).'</p><strong>'.e($cfg['claim']).'</strong></div>'.($photo&&in_array('advisor',$cfg['modules'],true)?'<div class="sm-portrait">'.$photo.'</div>':'').'</section>';break;
            case 'appointment':
                echo '<section class="block"><h2>Nächste Sprechstunde</h2>';
                if($up){$local=(new DateTimeImmutable($up['starts_at'],utc()))->setTimezone(zone($p));$weekday=['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'][(int)$local->format('N')-1];
                    echo '<h3>'.e($weekday.', '.$local->format('d.m.Y · H:i')).' – '.e((new DateTimeImmutable($up['ends_at'],utc()))->setTimezone(zone($p))->format('H:i')).' Uhr</h3>';
                    if(!$preview){$start=(new DateTimeImmutable($up['starts_at'],utc()))->getTimestamp();$end=(new DateTimeImmutable($up['ends_at'],utc()))->getTimestamp();echo '<p class="sm-countdown" data-countdown="'.e($start).'" data-end="'.e($end).'"></p>'.linkBtn('Termin speichern','session-ics',['slug'=>$slug]);}
                    if($up['location'])echo '<p>Ort: '.e($up['location']).'</p>';
                    if(!$preview&&$up['join_url']&&$up['starts_at']<=gmdate('Y-m-d H:i:s')&&$up['ends_at']>gmdate('Y-m-d H:i:s'))echo '<a class="primary-button" target="_blank" rel="noopener noreferrer" href="'.e($up['join_url']).'">Jetzt teilnehmen</a>';
                    elseif($up['join_url']||!$up['location'])echo '<button disabled>Teilnahme noch nicht geöffnet</button>';
                    echo ' <small>Zeitzone: '.e($s['timezone']).'</small>';
                }else echo '<p>Der nächste Termin wird bekannt gegeben.</p>';
                echo '</section>';break;
            case 'advisor':
                echo '<section class="block"><div class="public-profile">'.$photo.'<div><h2>'.e($pr['name']?:'Berater wird bekannt gegeben').'</h2><p>'.e(implode(' · ',array_filter([$pr['job_title'],$pr['company']]))).'</p><p>'.e($pr['bio']).'</p>';
                if($pr['website'])echo '<a href="'.e($pr['website']).'" target="_blank" rel="noopener noreferrer">Website</a>';
                echo '</div></div></section>';break;
            case 'question':
                if(!moduleOn($p,'questions'))break;
                echo '<section class="block"><h2>Haben Sie bereits eine konkrete Frage?</h2><p>Was möchten Sie wissen?</p>';
                if($preview){echo '<p>Frageformular (in Vorschau gesperrt)</p>'; }else{
                    $f=publicForm($slug,'public-question');
                    // Progressive enhancement: without JS both steps are visible.
                    $f=str_replace('class="portal-form sm-form"','class="portal-form sm-form" data-question',$f);
                    echo $f.'<label class="form-field sm-full"><span>Ihre Frage</span><textarea name="question" data-question-text required maxlength="4000" rows="4" class="portal-input"></textarea></label><button type="button" class="primary-button" data-next hidden>Weiter zu Ihren Kontaktdaten</button><div class="sm-full sm-contact-details" data-details>'.contactFields().'<div class="form-actions">'.btn('Frage versenden').'</div></div></form>';
                }echo '</section>';break;
            case 'booking':
                if(!moduleOn($p,'bookings'))break;
                echo '<section class="block" id="booking"><h2>Persönlichen Beratungstermin vereinbaren</h2>';
                $opts=[];foreach(rows($p,'SELECT id,title,duration FROM sm_topics WHERE enabled=1 ORDER BY title') as $x)if(in_array((int)$x['id'],$cfg['topic_ids'],true))$opts[$x['id']]=$x['title'].' · '.$x['duration'].' Min.';
                if(!$opts)echo '<p>Aktuell keine buchbaren Themen.</p>';
                elseif($preview)echo '<p>'.e(implode(' · ',$opts)).'</p><p>Terminbuchung (in Vorschau gesperrt)</p>';
                else{
                    $topic=isset($_GET['topic'])?integer($_GET,'topic'):array_key_first($opts);if(!isset($opts[$topic]))$topic=array_key_first($opts);
                    $date=isset($_GET['day'])?dateValue($_GET,'day'):(new DateTimeImmutable('tomorrow',zone($p)))->format('Y-m-d');$topicRow=one($p,'SELECT * FROM sm_topics WHERE id=?',[$topic]);$availabilityError=false;try{$sl=$topicRow?slots($p,$topicRow,$date):[];}catch(GraphFailure){$sl=[];$availabilityError=true;}
                    echo '<form method="get" class="sm-form" action="index.php#booking">'.hidden('r','landing').hidden('slug',$slug).selectField('topic','Thema',$opts,$topic).field('day','Datum',$date,'date').btn('Verfügbare Zeiten anzeigen','sm-secondary').'</form>';
                    if($sl&&($assigned=effectiveAdvisor($p,(int)$topicRow['advisor_id'],$date)))echo '<p>Berater: '.e(publicProfile($p,$assigned)['name']).'</p>'.publicForm($slug,'public-booking').hidden('topic',$topic).hidden('date',$date).hidden('expected_advisor',$assigned).selectField('time','Verfügbare Uhrzeit',array_combine($sl,$sl)).contactFields().'<p>Die Vormerkung blockiert das lokale Zeitfenster. Eine verbindliche Einladung erfolgt erst nach Freigabe durch den Berater und erfolgreicher Kalenderübermittlung.</p>'.formEnd('Termin vormerken');
                    else echo '<p>'.($availabilityError?'Die Kalenderverfügbarkeit kann derzeit nicht zuverlässig geprüft werden. Bitte versuchen Sie es später.':'Keine freien Zeitfenster an diesem Tag.').'</p>';
                }echo '</section>';break;
            case 'reminder':
                if(!moduleOn($p,'reminders'))break;
                echo '<section class="block"><h2>An die Sprechstunde erinnern lassen</h2><p>Vormerkung für Terminerinnerungen. E-Mail-Bestätigung und Versand folgen erst nach Anschluss des Versanddienstes.</p>';
                if(!$preview)echo publicForm($slug,'public-reminder').contactFields().tick('consent','Ich möchte Terminerinnerungen zu dieser Sprechstunde erhalten.').formEnd('Erinnerung vormerken');
                echo '</section>';break;
            case 'footer':
                echo '<footer><strong>'.e($s['organization']).'</strong><div>'.($s['imprint']?'<a href="'.e($s['imprint']).'" target="_blank" rel="noopener noreferrer">Impressum</a>':'').($s['privacy']?' · <a href="'.e($s['privacy']).'" target="_blank" rel="noopener noreferrer">Datenschutz</a>':'').'</div></footer>';break;
        }
    }
    echo '</body></html>';
}
function typeBySlug(PDO $p,string $slug): int {
    if(!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$slug))throw new Denied('Sprechstunde nicht gefunden.');
    $x=one($p,'SELECT id FROM sm_types WHERE slug=? AND enabled=1',[$slug]);if(!$x)throw new Denied('Sprechstunde nicht gefunden.');return (int)$x['id'];
}
function publicSubmit(PDO $p,int $type,string $action,array $a): string {
    checkCsrf($a);if(text($a,'website_trap',200,false)!=='')throw new Denied('Ungültige Anfrage.');
    rate($p,'public:'.($_SERVER['REMOTE_ADDR']??''),20,15);
    switch($action){
        case 'public-question':publicQuestion($p,$type,$a);return 'Ihre Frage wurde gespeichert. Vielen Dank.';
        case 'public-booking':requestBooking($p,null,integer($a,'topic'),dateValue($a,'date'),clock($a,'time'),$a,$type);return 'Ihre Terminanfrage wurde lokal erfasst. Es wurde noch keine Outlook-Einladung versendet.';
        case 'public-reminder':publicReminder($p,$type,$a);return 'Ihre Vormerkung wurde erfasst. Es ist noch kein E-Mail-Versand aktiv.';
        default:throw new InputError('Formular nicht verfügbar.');
    }
}

function icsEscape(string $s): string {
    return str_replace(["\\","\r\n","\r","\n",";",","],["\\\\","\\n","\\n","\\n","\\;","\\,"],$s);
}
function icsFold(string $line): string {
    $out='';$remaining=$line;$limit=75;
    while(strlen($remaining)>$limit){
        $part=mb_strcut($remaining,0,$limit,'UTF-8');
        $out.=$part."\r\n ";$remaining=substr($remaining,strlen($part));$limit=74;
    }
    return $out.$remaining;
}
function sessionIcs(PDO $p,int $type,array $cfg,string $slug): never {
    if(!in_array('appointment',$cfg['modules'],true))throw new Denied('Termin nicht veröffentlicht.');
    $up=nextSession($p,$type);if(!$up)throw new Denied('Kein aktueller Termin.');
    $format=fn(string $d)=>(new DateTimeImmutable($d,utc()))->format('Ymd\\THis\\Z');
    $lines=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//SprechstundenManager//DE','CALSCALE:GREGORIAN','BEGIN:VEVENT','UID:'.hash('sha256',realpath(ROOT).':'.$up['id']).'@sprechstunden-manager','DTSTAMP:'.gmdate('Ymd\\THis\\Z'),'DTSTART:'.$format($up['starts_at']),'DTEND:'.$format($up['ends_at']),'SUMMARY:'.icsEscape($cfg['title']),'DESCRIPTION:'.icsEscape('Teilnahmelink zur Sprechstunde auf der veröffentlichten Landingpage öffnen.')];
    if($up['location'])$lines[]='LOCATION:'.icsEscape($up['location']);
    $lines[]='END:VEVENT';$lines[]='END:VCALENDAR';
    header('Content-Type: text/calendar; charset=UTF-8');header('Content-Disposition: attachment; filename="'.$slug.'.ics"');
    echo implode("\r\n",array_map(__NAMESPACE__.'\\icsFold',$lines))."\r\n";exit;
}
