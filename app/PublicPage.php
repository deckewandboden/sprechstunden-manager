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
    else echo '<div class="notice">Testbetrieb: Termine und Fragen werden lokal erfasst. Kein automatischer E-Mail-Versand.</div>';
    if($message)echo '<div class="notice" role="status">'.e($message).'</div>';
    foreach($cfg['modules'] as $m){
        switch($m){
            case 'hero':
                echo '<section class="hero"><div><h1>'.e($cfg['title']).'</h1><p class="sm-description">'.e($cfg['intro']).'</p><strong>'.e($cfg['claim']).'</strong></div>'.($photo&&in_array('advisor',$cfg['modules'],true)?'<div class="sm-portrait">'.$photo.'</div>':'').'</section>';break;
            case 'appointment':
                echo '<section class="block"><h2>Nächste Sprechstunde</h2>';
                if($up){echo '<h3>'.e(localString($p,$up['starts_at'])).' – '.e((new DateTimeImmutable($up['ends_at'],utc()))->setTimezone(zone($p))->format('H:i')).' Uhr</h3>';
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
                    $date=isset($_GET['day'])?dateValue($_GET,'day'):(new DateTimeImmutable('tomorrow',zone($p)))->format('Y-m-d');$topicRow=one($p,'SELECT * FROM sm_topics WHERE id=?',[$topic]);$sl=$topicRow?slots($p,$topicRow,$date):[];
                    echo '<form method="get" class="sm-form" action="index.php#booking">'.hidden('r','landing').hidden('slug',$slug).selectField('topic','Thema',$opts,$topic).field('day','Datum',$date,'date').btn('Verfügbare Zeiten anzeigen','sm-secondary').'</form>';
                    if($sl)echo publicForm($slug,'public-booking').hidden('topic',$topic).hidden('date',$date).selectField('time','Verfügbare Uhrzeit',array_combine($sl,$sl)).contactFields().'<p>Die Vormerkung blockiert das lokale Zeitfenster. Eine verbindliche Bestätigung und externe Kalendersynchronisation erfolgen noch nicht automatisch.</p>'.formEnd('Termin vormerken');
                    else echo '<p>Keine freien lokalen Zeitfenster an diesem Tag.</p>';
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
