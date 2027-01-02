<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ThemeDesign.php';
require_once __DIR__.'/ThemeFonts.php';
require_once __DIR__.'/PersonalPortal.php';
final class PortalView {
    public static function initials(string $name):string {
        $words=preg_split('/\s+/u',trim($name),-1,PREG_SPLIT_NO_EMPTY)?:[];
        return mb_strtoupper(mb_substr($words[0]??'–',0,1,'UTF-8').(count($words)>1?mb_substr($words[1],0,1,'UTF-8'):''),'UTF-8');
    }

    public static function landingLinks(int $id,bool $live):string {
        return '<a class="button" target="_blank" rel="noopener" href="?page=landing_preview&amp;id='.$id.'&amp;variant=draft">Vorschau</a>'.($live?'<a class="button" href="?public='.$id.'" target="_blank" rel="noopener">Live öffnen</a><button type="button" class="button copy-public-url" data-copy-live>Live-URL kopieren</button>':'');
    }

    private static string $styleNonce='';
    private static int $dialogSequence=0;
    // Fingerprint the installed file itself; replacing a release must never
    // reuse a cached stylesheet or script URL from a previous installation.
    private static function asset(string $name):string {
        if(!preg_match('/^[a-z0-9.-]+$/D',$name))throw new \InvalidArgumentException('Ungültige Ressource.');
        $hash=hash_file('sha256',dirname(__DIR__).'/public/assets/'.$name);
        if($hash===false)throw new \RuntimeException('Portal-Ressource fehlt: '.$name);
        return 'assets/'.$name.'?v='.substr($hash,0,20);
    }
    public static function styleNonce(string $nonce):void{self::$styleNonce=$nonce;}
    public static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    /** Both calendar views accept the same period. Browsers without a month
     * widget fall back to text and use the pattern instead of min/max. */
    public static function calendarMonth(string $month):string {
        return '<label>Monat<input name="month" type="month" value="'.self::e($month).'" min="2000-01" max="2100-12" required pattern="(20[0-9]{2}|2100)-(0[1-9]|1[0-2])" placeholder="JJJJ-MM" title="Monat von 2000-01 bis 2100-12 im Format JJJJ-MM"></label>';
    }
    public static function field(string $name,string $label,string $value='',string $type='text',bool $required=true):string {
        return '<label>'.self::e($label).'<input name="'.self::e($name).'" type="'.self::e($type).'" value="'.self::e($value).'"'.($type==='password'?' autocomplete="new-password"':'').''.($required?' required':'').'></label>';
    }
    public static function area(string $name,string $label,string $value='',bool $required=true):string{return '<label>'.self::e($label).'<textarea name="'.self::e($name).'" rows="4"'.($required?' required':'').'>'.self::e($value).'</textarea></label>';}
    public static function select(string $name,string $label,array $options,string|int $selected='',bool $disabled=false):string{
        $h='<label>'.self::e($label).'<select name="'.self::e($name).'"'.($disabled?' disabled':' required').'>';
        foreach($options as $id=>$v)$h.='<option value="'.self::e($id).'"'.((string)$id===(string)$selected?' selected':'').'>'.self::e($v).'</option>';
        return $h.'</select></label>';
    }
    public static function options(array $rows,string $label='name'):array{return array_column($rows,$label,'id');}
    public static function form(string $action,string $fields,string $button='Speichern',array $hidden=[],bool $danger=false,string $confirmation='',?string $buttonStyle=null,string $confirmationRecord='',string $blockedReason='',string $buttonHint=''):string {
        $h='<form method="post" class="form"><input type="hidden" name="csrf" value="'.self::e(Security::csrf()).'"><input type="hidden" name="action" value="'.self::e($action).'">';
        foreach($hidden as $k=>$v)$h.='<input type="hidden" name="'.self::e($k).'" value="'.self::e($v).'">';
        return $h.$fields.'<div class="actions"><button class="'.self::e($buttonStyle??($danger?'danger':'save')).'"'.($buttonHint!==''?' title="'.self::e($buttonHint).'" aria-description="'.self::e($buttonHint).'"':'').(($danger||$confirmation!=='')&&$confirmationRecord!==''?' data-confirm-record="'.self::e($confirmationRecord).'"':'').(($danger||$confirmation!=='')?' data-confirm="'.self::e($confirmation!==''?$confirmation:($button==='Löschen'?'Wirklich löschen?':$button.' – wirklich ausführen?')).'"':'').($blockedReason!==''?' data-confirm-blocked="'.self::e($blockedReason).'"':'').'>'.self::e($button).'</button>'.($fields!==''&&!$danger?'<button type="reset" class="cancel">Abbrechen</button>':'').'</div></form>';
    }
    public static function editorForm(string $page,string $action,string $fields,string $button='Speichern',array $hidden=[],string $saveLabel=''):string {
        $form=self::form($action,$fields,$button,$hidden);
        $save='<button class="save">'.self::e($button).'</button>';
        $cancel='<a class="button cancel" href="?page='.self::e($page).'">Abbrechen</a>';
        // Master record footer order, including keyboard order: Back/cancel,
        // primary save. The action remains a real link, not a form submit.
        $submit=$saveLabel===''?$save:'<button class="save" aria-label="'.self::e($saveLabel).'" title="'.self::e($saveLabel).'">'.self::e($button).'</button>';
        return str_replace($save.'<button type="reset" class="cancel">Abbrechen</button>',$cancel.$submit,$form);
    }
    /** Dialog action order follows the original R08.61 master, including keyboard order. */
    public static function dialogForm(string $page,string $action,string $fields,string $button='Speichern',array $hidden=[],string $saveLabel=''):string {
        return self::editorForm($page,$action,$fields,$button,$hidden,$saveLabel);
    }
    public static function panel(string $title,string $body,string $actions='',string $description='',string $anchor=''):string {
        // Use the reference header hierarchy; keep the body as direct children so forms and existing handlers remain intact.
        // Move only a leading, non-nested action bar, preserving every action verbatim.
        if($actions===''&&preg_match('~^<div class="panel-actions">((?:(?!<div\b).)*?)</div>(?=<div class="(?:table-tools(?: r55-table-tools)?|dn-data-table[^"]*)">)~s',$body,$m)){
            $actions=$m[1];$body=substr($body,strlen($m[0]));
        }
        return '<section class="panel"'.($anchor!==''?' id="'.self::e($anchor).'"':'').'><div class="panel-header"><div><h2>'.self::e($title).'</h2>'.($description!==''?'<p>'.self::e($description).'</p>':'').'</div><div class="enterprise-list-heading-actions">'.$actions.'</div></div>'.$body.'</section>';
    }
    /** Shared reference tabs for one specific landingpage, with a real route per tab. */
    public static function landingTabs(int $id,string $active,bool $canDesign):string {
        if($id<1)return '';
        return '<nav class="record-tabs" aria-label="Landingpage bearbeiten"><a href="?page=landing&amp;edit='.$id.'"'.($active==='content'?' aria-current="page"':'').'>Inhalte</a>'.($canDesign?'<a href="?page=theme&amp;theme_type='.$id.'"'.($active==='design'?' aria-current="page"':'').'>Design</a>':'').'<a href="?page=landing_preview&amp;id='.$id.'&amp;variant=draft" target="_blank" rel="noopener">Vorschau öffnen ↗</a></nav>';
    }
    public static function headingDescription(string $key):string {
        return ['dashboard'=>'Übersicht über Sprechstunden, Beratungstermine und Kontakte.','sessions'=>'Einzeltermine und wiederkehrende Sprechstunden verwalten.','my_sessions'=>'Ihre zugeordneten Sprechstunden und Vertretungen.','bookings'=>'Persönliche Termine nach Thema, Zeitfenster und Zuständigkeit.','calendar'=>'Sprechstunden, Beratungstermine und Verfügbarkeiten im Monatskalender.','questions'=>'Vorab eingereichte Fragen nach Sprechstundentyp und konkretem Termin.','contacts'=>'Eigenständiger Kontaktbestand aus Fragen, Buchungen und Erinnerungen.','types'=>'Angebote und Standardwerte für neue Sprechstundentermine verwalten.','topics'=>'Themen und Dauer für persönliche Beratungstermine verwalten.','landing'=>'Inhalte und Gestaltung unabhängig von der Terminplanung verwalten.','profiles'=>'Berater, Trainer und Gastgeber zentral verwalten.','organization'=>'Zentrale Unternehmens-, Standort- und Kontaktdaten.','theme'=>'Landingpages gestalten und in der Live-Vorschau prüfen.','portal_design'=>'Unternehmensdesign und Farbprofile verwalten.','configuration'=>'Design, Organisationsstammdaten und Angebotskonfiguration übertragen – ohne Zugangsdaten, Nutzer oder Bilder.','integrations'=>'Freigaben, gemeinsame Microsoft-Verbindungen und Synchronisierung.','modules'=>'Arbeitsbereiche und Modulabhängigkeiten verwalten.','users'=>'Konten und Zugriffsrechte der Organisation.','reminders'=>'Vormerkungen und Versandaufträge. Pausierte Vormerkungen erhalten keine neuen Erinnerungen; Kontaktdaten bleiben erhalten.','mail'=>'E-Mail-Vorlagen und Versandstatus verwalten.','privacy'=>'Aufbewahrungsfristen, Löschsperren, Datenauskunft und Bereinigung verwalten.','audit'=>'Protokollierte Änderungen an operativen Vorgängen und Stammdaten.'][$key]??'';
    }
    private static function navItem(string $key,string $label,string $active,bool $child=false):string {
        $icons=['dashboard'=>'⌂','sessions'=>'▦','my_sessions'=>'▦','bookings'=>'▣','calendar'=>'▤','questions'=>'≡','contacts'=>'◎','reminders'=>'✉','mail'=>'✉','users'=>'♙','organization'=>'▦','types'=>'▤','topics'=>'▤','landing'=>'▧','profiles'=>'♙','theme'=>'▧','hours'=>'✓','my_hours'=>'✓','absences'=>'↻','my_absences'=>'↻','organization_calendar'=>'▦','configuration'=>'⇄','audit'=>'≡','privacy'=>'◈','integrations'=>'⇄','portal_design'=>'◈','reports'=>'▥','modules'=>'▦','account'=>'⚙'];
        return '<a class="nav-item'.($key===$active?' active':'').($child?' dn-nav-child':'').'"'.($key===$active?' aria-current="page"':'').' href="?page='.self::e($key).($key==='account'?'&amp;section=profile':'').'"><span class="nav-icon" aria-hidden="true">'.($icons[$key]??'·').'</span><span>'.self::e($label).'</span></a>';
    }
    private static function sidebarNavigation(array $nav,string $active):string {
        // Landingpage design is an editor of the selected landingpage, not an independent navigation destination.
        if($active==='theme')$active='landing';
        $items=[];foreach($nav as $group)$items+=$group;
        if(isset($items['organization']))unset($items['my_hours'],$items['my_absences']);
        // Keep the self-service route for restricted roles without granting the users list.
        $selfOnly=isset($items['account'])&&!isset($items['users']);
        if($selfOnly)$items['account']='Benutzer & Rollen';
        else unset($items['account']);
        if($active==='account'&&!$selfOnly)$active='users';
        $h='';$emit=static function(string $k)use(&$items,$active):string{if(!isset($items[$k]))return '';$v=self::navItem($k,$items[$k],$active);unset($items[$k]);return $v;};
        $h.=$emit('dashboard').'<div class="nav-divider"></div>';
        foreach(['sessions','bookings','calendar','my_hours','my_absences','questions','contacts','reminders'] as $k)$h.=$emit($k);
        $h.='<div class="nav-divider"></div>'.$emit($selfOnly?'account':'users');
        $children=['types','topics','landing','hours','absences','organization_calendar','profiles','theme','modules','configuration','integrations'];
        if(isset($items['organization'])){
            $expanded=in_array($active,$children,true)||in_array($active,['organization','theme'],true);
            $h.='<div class="dn-nav-group"><div class="dn-nav-parent">'.self::navItem('organization',$items['organization'],$active).'<button type="button" class="dn-tree-toggle" aria-expanded="'.($expanded?'true':'false').'" aria-controls="dn-org-nav" aria-label="Organisation &amp; Stammdaten auf- oder zuklappen">'.($expanded?'⌃':'⌄').'</button></div><div class="dn-subnav-tree" id="dn-org-nav"'.($expanded?'':' hidden').'>';unset($items['organization']);
            foreach($children as $k)if(isset($items[$k])){$h.=self::navItem($k,$items[$k],$active,true);unset($items[$k]);}
            $h.='</div></div>';
        }else foreach($children as $k)$h.=$emit($k);
        foreach(['audit','mail','portal_design','reports','privacy'] as $k)$h.=$emit($k);
        foreach(array_keys($items) as $k)$h.=$emit($k);
        return $h;
    }
    public static function table(array $headers,array $rows,?array $server=null,bool $advancedQuick=false):string {
        $q=$server['query']??[];$remote=$server!==null;$formId=$remote?'server-table-'.self::e($server['id']):'';
        $total=$remote?(int)$server['total']:count($rows);$matched=$remote?(int)$server['matched']:count($rows);
        // A server-side record subtable keeps its explicitly supplied record
        // route on filter, reset, sort and pagination submissions.
        $routeFields='';if($remote)foreach(($server['routeParams']??[]) as $name=>$value){
            if(is_string($name)&&preg_match('/^[a-z][a-z0-9_]*$/D',$name)&&is_scalar($value))
                $routeFields.='<input type="hidden" name="'.self::e($name).'" value="'.self::e((string)$value).'">';
        }
        // A singular Aktion is an auditable data value; only Aktionen is a controls column.
        // Never infer column semantics from whether rows happen to be present or editable.
        $actionColumns=[];foreach($headers as $index=>$label)$actionColumns[$index]=$label==='Aktionen';
        $opts='<option value="">Weitere Spaltenfilter</option>';foreach($headers as $index=>$label)if(!$actionColumns[$index])$opts.='<option value="'.$index.'"'.($remote&&($q['column']??'')===(string)$index?' selected':'').'>'.self::e($label).'</option>';
        $quickLabels=['Sprechstundentyp'=>'Alle Sprechstundentypen','Status'=>'Alle Status','Profilstatus'=>'Alle Profilstatus','Rolle'=>'Alle Rollen','Rollen'=>'Alle Rollen','Quelle'=>'Alle Quellen','Art'=>'Alle Arten','Aktion'=>'Alle Aktionen','Zuständig'=>'Alle Zuständigen','Berater'=>'Alle Berater','Eingeplant'=>'Alle Eingeplanten','Gastgeber'=>'Alle Gastgeber','Durchführung'=>'Alle Durchführenden','Synchronisation'=>'Alle Synchronisationsstatus'];
        if(($server['id']??'')==='audit')$quickLabels['Ereignis']='Alle Aktionen';
        $quick='';$quickCount=0;
        foreach($quickLabels as $label=>$placeholder){
            $index=array_search($label,$headers,true);if($index===false||$actionColumns[$index]||$quickCount>=3)continue;
            $values=[];
            if($remote){
                // Server-side tables must send the chosen filter and offer
                // values from the entire authorized dataset, not just this page.
                foreach(($server['quick'][$index]??[]) as $item){$v=(string)$item;if($v!=='')$values[$v]=$v;}
            }else foreach($rows as $row){$v=trim(html_entity_decode(strip_tags((string)($row[$index]??'')),ENT_QUOTES|ENT_HTML5,'UTF-8'));if($v!=='')$values[$v]=$v;}
            natcasesort($values);$quick.='<select class="portal-input table-quick'.($label==='Status'?' table-status':'').'" data-column="'.$index.'" aria-label="'.self::e($label).'"'.($remote?' name="quick['.$index.']"':'').'><option value="">'.self::e($placeholder).'</option>';
            foreach($values as $v)$quick.='<option value="'.self::e($v).'"'.($remote&&($q['quick'][$index]??'')===(string)$v?' selected':'').'>'.self::e($v).'</option>';
            $quick.='</select>';$quickCount++;
        }
        $extraFilters='';
        if($advancedQuick&&$quickCount===1){
            $extraFilters=$quick;$quick='';$quickCount=0;
        }
        $dateIndex=false;foreach(['Datum','Zeitpunkt','Gesperrtes Datum','Konkreter Termin','Beginn','Beginn (lokal)','Zeit (UTC)','Zuletzt (UTC)','Fällig (UTC)','Bestätigt (UTC)','Angelegt (UTC)','Geändert (UTC)','Veröffentlicht (UTC)'] as $candidate){$dateIndex=array_search($candidate,$headers,true);if($dateIndex!==false)break;}
        // A weekly schedule has a clock time in "Beginn", never a calendar date.
        // Match the complete leading schema so dated appointments keep their range filter.
        if(in_array(array_slice($headers,0,3),[['Tag','Beginn','Ende'],['Wochentag','Beginn','Ende']],true))$dateIndex=false;
        $dates=$dateIndex!==false?'<label class="dn-date-filter"><span>Von</span><input type="date" class="table-date-from" aria-label="Von"'.($remote?' name="from" value="'.self::e($q['from']??'').'"':'').'></label><label class="dn-date-filter"><span>Bis</span><input type="date" class="table-date-to" aria-label="Bis"'.($remote?' name="to" value="'.self::e($q['to']??'').'"':'').'></label>':'';
        // The R08.61 data-table template is the actual server-rendered component.
        // Legacy class aliases are retained only for existing controllers and stylesheet selectors.
        $h='<div class="dn-data-table r52-table r53-table q'.$quickCount.($extraFilters!==''?' has-extra-filter':'').($dateIndex!==false?' has-date':'').'">'.($remote?'<form method="get" id="'.$formId.'" data-server-table class="enterprise-list-toolbar-panel dn-data-toolbar table-tools r55-table-tools">'.$routeFields.'<input type="hidden" name="page" value="'.self::e($q['page']).'"><input type="hidden" name="scope" value="'.self::e($q['scope']??'').'"><input type="hidden" name="sort" value="'.self::e($q['sort']).'"><input type="hidden" name="direction" value="'.self::e($q['direction']).'">':'<div class="enterprise-list-toolbar-panel dn-data-toolbar table-tools r55-table-tools">').'<div class="enterprise-list-toolbar enterprise-list-toolbar--wrap dn-aligned-toolbar table-filter-row q'.$quickCount.'"><div class="dn-toolbar-fields table-filter-fields"><div class="enterprise-list-search table-search-field"><span aria-hidden="true">⌕</span><input type="search" class="portal-input table-search" aria-label="Tabelle durchsuchen"'.($remote?' name="q" value="'.self::e($q['q']??'').'"':'').' placeholder="Tabelle durchsuchen …"></div>'.$quick.'</div><button type="'.($remote?'submit':'button').'" class="primary-button enterprise-filter-button table-apply">Filtern</button><button type="'.($remote?'submit':'button').'"'.($remote?' name="reset" value="1" formnovalidate':'').' class="secondary-button enterprise-reset-button table-reset">Zurücksetzen</button></div><div class="enterprise-list-toolbar dn-advanced-toolbar dn-aligned-toolbar table-filter-row table-filter-advanced'.($dateIndex!==false?' table-filter-dates" data-date-column="'.$dateIndex:''). '"><div class="dn-toolbar-fields table-filter-fields"><select class="portal-input table-column" aria-label="Weitere Spaltenfilter"'.($remote?' name="column"':'').'>'.$opts.'</select><input type="search" class="portal-input table-column-value" aria-label="Enthält"'.($remote?' name="contains" value="'.self::e($q['contains']??'').'"':'').' placeholder="Enthält …">'.$extraFilters.$dates.'</div><button type="'.($remote?'submit':'button').'" class="secondary-button table-apply">Anwenden</button><span class="dn-table-count table-counter" aria-live="polite">'.$matched.' von '.$total.' Einträgen</span></div>'.($remote?'</form>':'</div>').'<div class="table-wrapper table-scroll" tabindex="0" role="region" aria-label="Datentabelle – bei Bedarf horizontal scrollen"><table class="workorder-table"'.($remote?' data-server-table':'').'><thead><tr>';
        $classes=[];
        foreach($headers as $v){$index=count($classes);$action=$actionColumns[$index];$status=in_array($v,['Status','Aktion','Synchronisation','Mehrfaktor','Berichtsstatus'],true);$class=$action?'action-cell dn-action-col':($status?'status-cell dn-status-col':('data-cell'.(in_array($v,['Zuständig','Berater','Eingeplant','Durchführung','Kontakt'],true)?' dn-person-col':'')));$classes[]=$class;
            $direction=$remote&&($q['sort']??'')===(string)$index?($q['direction']==='asc'?'ascending':'descending'):'none';
            $sortAttrs=$remote?' type="submit" form="'.$formId.'" name="order" value="'.$index.'.'.($direction==='ascending'?'desc':'asc').'"':' type="button"';
            $h.='<th scope="col" class="'.$class.'"'.($action?'':' aria-sort="'.$direction.'"').'>'.($action?self::e($v):'<button'.$sortAttrs.' class="table-sort sort'.($direction!=='none'?' is-active':'').'">'.self::e($v).' <span aria-hidden="true">'.($direction==='ascending'?'↑':($direction==='descending'?'↓':'↕')).'</span></button>').'</th>';}
        $h.='</tr></thead><tbody>';
        foreach($rows as $row){$h.='<tr>';foreach($row as $i=>$v){$class=$classes[$i]??'data-cell';$content=$v;
            $action=str_starts_with($class,'action-cell');
            // A date or individual time is a single legible unit on every viewport.
            // Text such as "Bei Kalender-Synchronisation" remains wrappable.
            $timeHeaders=['Datum','Zeitpunkt','Gesperrtes Datum','Konkreter Termin','Beginn','Ende','Uhrzeit','Von','Bis','Zeit (UTC)','Zuletzt (UTC)','Erster Beitritt','Letztes Verlassen','Beginn (lokal)','Ende (lokal)','Nächster Termin','Erstellt','Geändert','Letzte Prüfung','Fällig (UTC)','Bestätigt (UTC)','Angelegt (UTC)','Nächster Versuch (UTC)','Archiviert (UTC)','Geändert (UTC)','Alter Beginn (UTC)','Neuer Beginn (UTC)','Veröffentlicht (UTC)'];
            if(!$action&&in_array($headers[$i]??'',$timeHeaders,true)){
                $plain=trim(html_entity_decode(strip_tags((string)$v),ENT_QUOTES|ENT_HTML5,'UTF-8'));
                // The cancellation label can wrap separately. Preserve the date and time as a single unit.
                if($headers[$i]==='Konkreter Termin'&&strip_tags((string)$v)===(string)$v&&preg_match('~^(\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}) \(Abgesagt\)$~D',$plain,$cancelled)){
                    $content='<span class="dn-time-token">'.self::e($cancelled[1]).'</span> (Abgesagt)';
                }
                if(preg_match('~^(?:(?:\\d{2}\\.\\d{2}\\.\\d{4}|\\d{4}-\\d{2}-\\d{2})(?:[ T,]+\\d{2}:\\d{2}(?::\\d{2})?)?|\\d{2}:\\d{2}(?::\\d{2})?(?:\\s*[–—-]\\s*\\d{2}:\\d{2}(?::\\d{2})?)?)(?:\\s*(?:Uhr|UTC|CET|CEST))?$~uD',$plain)){
                    $class.=' dn-chronology-cell';
                    if(preg_match('~^(?:\d{2}\.\d{2}\.\d{4}|\d{4}-\d{2}-\d{2})$~D',$plain))$class.=' dn-date-only';
                    // UTC log cells may wrap at the single space, never inside
                    // the date or clock. Keep the original text for filtering.
                    if(in_array($headers[$i],['Zeit (UTC)','Fällig (UTC)'],true)
                        &&strip_tags((string)$v)===(string)$v
                        &&preg_match('~^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$~D',$plain,$stamp)){
                        $class.=' dn-utc-stamp';
                        $content='<span class="dn-time-token">'.self::e($stamp[1]).'</span> <span class="dn-time-token">'.self::e($stamp[2]).'</span>';
                    }
                    // A long time range can wrap before the end time and before its unit.
                    // Preserve exact text and keep both numeric endpoints intact.
                    if(strip_tags((string)$v)===(string)$v&&preg_match('~^(\d{2}:\d{2}(?::\d{2})?\s*[–—-])(\s*)(\d{2}:\d{2}(?::\d{2})?)(\s*(?:Uhr|UTC|CET|CEST))?$~uD',$plain,$m)){
                        $class.=' dn-time-range';
                        $content='<span class="dn-time-token">'.self::e($m[1]).'</span>'.self::e($m[2]).'<wbr><span class="dn-time-token">'.self::e($m[3]).'</span>'.self::e($m[4]??'');
                    }
                }
            }
            if($action)$content='<div class="dn-row-action-wrap cell-content">'.self::rowActions($v).'</div>';
            $h.='<td class="'.$class.($action?' dn-last':'').'" data-label="'.self::e($headers[$i]??'').'">'.$content.'</td>';
        }$h.='</tr>';}
        if(!$rows)$h.='<tr data-empty><td colspan="'.count($headers).'" class="empty table-empty">'.($remote&&$total?'Keine Einträge entsprechen den Filtern.':'Keine Einträge vorhanden.').'</td></tr>';
        // Keep all loaded records available without JavaScript. The shared
        // paginator is progressively enabled only for large tables.
        $pagination=count($rows)>50?'<nav class="pagination-bar table-pagination" aria-label="Tabellenseiten" data-page-size="50" hidden><span class="pagination-current table-page-range" aria-live="polite"></span><div class="pagination-actions"><button type="button" class="secondary-button table-prev" aria-label="Vorherige Tabellenseite">‹ Zurück</button><button type="button" class="secondary-button table-next" aria-label="Nächste Tabellenseite">Weiter ›</button></div></nav>':'';
        if($remote&&$matched>(int)$server['size']){
            $current=(int)$server['page'];$size=(int)$server['size'];$pages=(int)ceil($matched/$size);$first=1+($current-1)*$size;$last=min($matched,$current*$size);
            $pagination='<nav class="pagination-bar table-pagination server-pagination" aria-label="Tabellenseiten"><span class="pagination-current table-page-range" aria-live="polite">'.$first.'–'.$last.' von '.$matched.' Einträgen · Seite '.$current.' / '.$pages.'</span><div class="pagination-actions"><button type="submit" form="'.$formId.'" name="p" value="'.max(1,$current-1).'" class="secondary-button table-prev" aria-label="Vorherige Tabellenseite"'.($current===1?' disabled':'').'>‹ Zurück</button><button type="submit" form="'.$formId.'" name="p" value="'.min($pages,$current+1).'" class="secondary-button table-next" aria-label="Nächste Tabellenseite"'.($current===$pages?' disabled':'').'>Weiter ›</button></div></nav>';
        }
        return $h.'</tbody></table></div>'.$pagination.'</div>';
    }
    /** Direct action buttons; only field-bearing mutations open a compact modal. */
    private static function rowActions(string $html):string {
        return '<div class="enterprise-row-actions dn-actions r52-inline-actions">'.preg_replace_callback('~<form\b[^>]*>.*?</form>~s',static function(array $m):string{
            $form=$m[0];
            if(!preg_match('~<(?:label|select|textarea|fieldset)\b|<input\b(?![^>]*type="hidden")~i',$form))return $form;
            if(!preg_match('~<button\b[^>]*>(.*?)</button>~s',$form,$b))return $form;
            $name=trim(strip_tags($b[1]));$id='row-dialog-'.(++self::$dialogSequence);
            $label=in_array($name,['Ändern','Speichern'],true)?'Bearbeiten':$name;
            return '<button type="button" class="button r52-open-dialog" data-dialog="'.$id.'">'.self::e($label).'</button><dialog class="r52-row-dialog" id="'.$id.'" aria-label="'.self::e($label).'"><header><strong>'.self::e($label).'</strong><button type="button" class="r52-close-dialog" aria-label="Schließen">×</button></header>'.$form.'</dialog>';
        },$html).'</div>';
    }
    public const STATUS_LABELS=['mapping_changed'=>'Postfach prüfen','update_pending'=>'Outlook-Aktualisierung ausstehend','cancellation_pending'=>'Outlook-Absage ausstehend','open'=>'Offen','reserved'=>'Reserviert','booked'=>'Gebucht','cancelled'=>'Storniert','in_progress'=>'In Bearbeitung','closed'=>'Abgeschlossen','synced'=>'Synchronisiert','not_configured'=>'Nicht freigegeben','queued'=>'Vorgemerkt','pending'=>'Ausstehend','sent'=>'Vom Mailserver angenommen','sending'=>'Versand läuft','unknown'=>'Versandstatus unklar','superseded'=>'Überholt','test_processed'=>'Test verarbeitet','draft'=>'Entwurf','prepared'=>'Entwurf erzeugt','retry'=>'Wiederholung geplant','failed'=>'Fehlgeschlagen','active'=>'Aktiv','paused'=>'Pausiert','revoked'=>'Widerrufen'];
    public static function statusLabel(string $s):string{return self::STATUS_LABELS[$s]??$s;}
    public static function badge(string $s):string{return '<span class="badge" data-status="'.self::e(strtolower($s)).'">'.self::e(self::statusLabel($s)).'</span>';}
    /** Dedicated authentication layout, independent from public landingpage design. */
    public static function auth(string $title,string $content,?PortalStore $s=null,string $message='',string $intro=''):string {
        $settings=$s?Organization::settings($s->db,$s->org):[];
        $name=$settings['brand_name']??($s?->organization()['name']??'SprechstundenManager');
        $d=ThemeDesign::fromSettings($settings);
        // Keep authentication on the portal palette, not the public landingpage palette.
        $d=PortalPalette::effective($d);
        $authKind=$s&&PortalImages::exists($s,'organization_logo_dark',$s->org)?'organization_logo_dark':'organization_logo';
        $logo=$s&&PortalImages::exists($s,$authKind,$s->org)?'<img class="auth-logo" alt="'.self::e($name).'" src="?image='.$authKind.'&amp;owner='.$s->org.'">':'<strong class="auth-wordmark">'.self::e($name).'</strong>';
        $nonce=self::$styleNonce!==''?' nonce="'.self::e(self::$styleNonce).'"':'';
        return '<!doctype html><html lang="de" data-theme="'.self::e($d['theme']).'" data-portal-palette="custom" data-personal-colors="organization"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.self::e($title.' – '.$name).'</title><link rel="stylesheet" href="'.self::asset('portal.css').'"><link rel="stylesheet" href="'.self::asset('portal-r0858.css').'"><link rel="stylesheet" href="'.self::asset('portal-master-components.css').'"><style'.$nonce.'>'.ThemeDesign::css($d).PortalPalette::css($d).ThemeFonts::css($s).'</style><script defer src="'.self::asset('portal.js').'"></script></head><body class="auth-page"><div class="auth-top"><button type="button" class="auth-theme-toggle" aria-label="Helle oder dunkle Darstellung wechseln" title="Darstellung wechseln">◐</button></div><div class="auth-layout"><aside class="auth-brand" aria-label="'.self::e($name).'">'.$logo.'<div class="auth-brand-copy"><p class="auth-product">SprechstundenManager</p><p class="auth-headline">Sprechstunden planen.<br>Beratung organisieren.<br>Wissen vermitteln.</p><p class="auth-description">Sprechstunden, Beratungstermine und Beraterprofile zentral verwalten.</p></div></aside><main class="auth-main"><section class="auth-card" aria-labelledby="auth-title"><h1 id="auth-title">'.self::e($title).'</h1>'.($intro!==''?'<p class="auth-intro">'.self::e($intro).'</p>':'').($message!==''?'<p class="notice error" role="alert">'.self::e($message).'</p>':'').$content.'</section></main></div></body></html>';
    }
    public static function authForm(string $action,string $fields,string $button):string {
        return str_replace('<button type="reset" class="cancel">Abbrechen</button>','',self::form($action,$fields,$button));
    }
    public static function shell(string $title,string $body,?PortalStore $s=null,array $nav=[],string $active='',string $message='',bool $error=false,?array $design=null,array $legal=[],string $publicHome='./',string $hero='',array|string $publicContact='',bool $frame=false,string $headingActions='',?string $description=null,?string $navActive=null):string {
        $brand=$s?->organization()['name']??'SprechstundenManager';$settings=$s?Organization::settings($s->db,$s->org):[];
        $name=$settings['brand_name']??$brand;
        $logo=$s&&PortalImages::exists($s,'organization_logo',$s->org)?'<img class="brand-logo" alt="'.self::e($name).'" src="?image=organization_logo&amp;owner='.$s->org.'">':'';
        $d=$design===null?ThemeDesign::fromSettings($settings):ThemeDesign::validated($design);
        $personal=$nav&&$s&&$s->actor()&&empty($s->user['mfa_setup_required'])?PersonalPortal::get($s):PersonalPortal::DEFAULT;
        if($nav)$d=PortalPalette::effective(PersonalPortal::apply($d,$personal));
        // Public pages retain the standard logo. The portal may have a separate
        // dark logo; render both only when both images exist, so CSS responds
        // immediately to personal theme preview or system theme changes.
        if($nav&&$s&&PortalImages::exists($s,'organization_logo_dark',$s->org)){
            $dark='<img class="brand-logo brand-logo-dark" alt="'.self::e($name).'" src="?image=organization_logo_dark&amp;owner='.$s->org.'">';
            $logo=$logo!==''?str_replace('class="brand-logo"','class="brand-logo brand-logo-standard"',$logo).$dark:str_replace(' brand-logo-dark','',$dark);
        }
        $nonce=self::$styleNonce!==''?' nonce="'.self::e(self::$styleNonce).'"':'';
        $mask=$hero!==''&&$logo!==''&&is_array($publicContact)&&($publicContact['logo_tint']??'')==='primary';
        if($mask)$logo='<span class="brand-logo brand-mask" role="img" aria-label="'.self::e($name).'"><img class="brand-mask-size" alt="" aria-hidden="true" src="?image=organization_logo&amp;owner='.$s->org.'"></span>';
        $maskCss=$mask?'.brand-mask{mask:url("?image=organization_logo&owner='.$s->org.'") center/contain no-repeat;-webkit-mask:url("?image=organization_logo&owner='.$s->org.'") center/contain no-repeat;}':'';

        $backgroundAttrs='';foreach(['hero_background','hero_pattern','portrait_background','portrait_pattern','hero_gradient_direction','portrait_gradient_direction','hero_hotspot_palette','portrait_hotspot_palette',...array_keys(LandingLayout::DEFAULT),...LandingStyle::MODES,...array_keys(LandingStyle::CHOICES)] as $key)$backgroundAttrs.=' data-'.str_replace('_','-',$key).'="'.self::e($d[$key]).'"';
        if($hero!=='')$backgroundAttrs.=' data-adjust="'.self::e(implode(' ',array_keys(array_diff_assoc(array_intersect_key($d,LandingStyle::EXTENDED),LandingStyle::EXTENDED)))).'" data-landing-style-values="'.self::e(json_encode(array_intersect_key($d,LandingStyle::DEFAULT),JSON_THROW_ON_ERROR)).'"';
        if(is_array($publicContact)&&!empty($publicContact['layout_keys']))$backgroundAttrs.=' data-user-layout-keys="'.self::e(implode(',',$publicContact['layout_keys'])).'"';
        $h='<!doctype html><html lang="de"'.$backgroundAttrs.($nav?' data-portal-palette="'.self::e($d['portal_palette']).'" data-personal-colors="'.self::e($personal['colors']).'" data-company-theme="'.self::e($design===null?ThemeDesign::fromSettings($settings)['theme']:$design['theme']).'" data-company-density="'.self::e(ThemeDesign::fromSettings($settings)['density']).'"':'').' data-theme="'.self::e($d['theme']).'" data-density="'.self::e($d['density']).'" data-header-layout="'.self::e($d['header_layout']).'" data-footer-layout="'.self::e($d['footer_layout']).'" data-reduced-motion="'.self::e($personal['motion']).'" data-r02-palette="'.($d['primary_color']==='#014ba4'&&$d['secondary_color']==='#041b4a'?'original':'custom').'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.self::e($title.' – '.$name).'</title><link rel="stylesheet" href="'.self::asset('portal.css').'">'.($hero!==''?'<link rel="stylesheet" href="'.self::asset('landing-r02.css').'">':'').($nav?'<link rel="stylesheet" href="'.self::asset('portal-reference.css').'"><link rel="stylesheet" href="'.self::asset('portal-r0858.css').'"><link rel="stylesheet" href="'.self::asset('portal-master-components.css').'">':'').'<style'.$nonce.'>'.ThemeDesign::css($d).($nav?PortalPalette::css($d):'').ThemeFonts::css($s).$maskCss.'</style>'.($frame?'':'<script defer src="'.self::asset('portal.js').'"></script>').'</head><body'.($hero!==''?' class="landing-page"':'').'>';
        if($nav){
            $h.='<div class="layout app-shell"><aside class="sidebar" id="sidebar"><a class="brand brand-link" href="?page=dashboard" aria-label="Startseite">'.($logo?:self::e($name)).'</a><nav class="navigation" aria-label="Hauptnavigation">'.self::sidebarNavigation($nav,$navActive??$active);
            $email=$s?->user['email']??'';
            $profile=$s&&$s->actor()?$s->one('SELECT public_name FROM advisor_profiles WHERE user_id=?',[$s->actor()]):null;
            $display=$personal['name']!==''?$personal['name']:($profile['public_name']??$email);
            $initials=self::initials($display);
            $role=$s?->user['roles'][0]??'';$roleLabel=['administrator'=>'Administrator','advisor'=>'Berater','editor'=>'Redaktion','viewer'=>'Leser'][$role]??'';
            $userPhoto=$s&&$s->actor()&&empty($s->user['mfa_setup_required'])&&PortalImages::exists($s,'internal_avatar',$s->actor())?'<img class="account-avatar" data-initials="'.self::e($initials).'" alt="" src="?image=internal_avatar&amp;owner='.$s->actor().'">':'<span class="avatar account-avatar" aria-hidden="true">'.self::e($initials).'</span>';
            $search=$s&&empty($s->user['mfa_setup_required'])&&$s->role('administrator')&&$s->enabled('contacts')?'<form class="global-search" method="get" role="search"><input type="hidden" name="page" value="contacts"><span class="global-search-icon" aria-hidden="true"></span><input type="search" name="q" maxlength="190" required placeholder="Kontakt, Firma oder E-Mail suchen …" aria-label="Kontakte durchsuchen"><button type="submit" aria-label="Suchen" title="Suchen"><span>Suchen</span><kbd aria-hidden="true">Enter</kbd></button></form>':($s&&$s->role('administrator')&&empty($s->user['mfa_setup_required'])?'<div class="global-search unavailable-search" title="Kontaktmodul ist nicht aktiv"><span class="global-search-icon" aria-hidden="true"></span><input type="search" placeholder="Kontaktsuche – Modul inaktiv" aria-label="Kontaktsuche nicht verfügbar" disabled><a class="button secondary-button" href="?page=modules">Module</a></div>':'<strong class="topbar-page">'.self::e($title).'</strong>');
            $h.='</nav><div class="sidebar-footer"><span>'.self::e($name).'</span><small>SprechstundenManager · R08.74 Prüfstand</small></div></aside><div class="workspace"><header class="topbar">'.$search.'<button type="button" id="nav-toggle" aria-controls="sidebar" aria-label="Menü" title="Menü" aria-expanded="false"><span aria-hidden="true">☰</span></button><div class="topbar-account-actions">'.($s&&empty($s->user['mfa_setup_required'])&&$s->role('administrator')?'<a class="topbar-audit-link" href="?page=audit" title="Änderungsprotokoll" aria-label="Änderungsprotokoll öffnen">◇</a>':'').'<details class="user-menu"><summary class="user-menu-trigger" aria-label="Kontomenü für '.self::e($display).'">'.$userPhoto.'<span class="user-data"><strong>'.self::e($display).'</strong><span>'.self::e($roleLabel).'</span></span><span class="user-menu-chevron" aria-hidden="true">⌄</span></summary><div class="user-menu-dropdown" tabindex="-1"><div class="user-menu-heading"><strong>'.self::e($display).'</strong><span>Persönlicher Bereich</span></div><a href="?page=account">Meine Einstellungen</a><a href="?page=account&amp;section=profile">Mein Konto</a>'.($s&&empty($s->user['mfa_setup_required'])&&$s->role('administrator','advisor')&&$s->enabled('consultations')?'<a href="?page=my_sessions">Meine Sprechstunden</a>':'').($s&&empty($s->user['mfa_setup_required'])&&$s->role('administrator','advisor')&&$s->enabled('appointments')?'<a href="?page=bookings&amp;mine=1">Meine Beratungstermine</a>':'').($s&&empty($s->user['mfa_setup_required'])&&$s->role('advisor')&&$s->enabled('calendar')?'<a href="?page=my_hours">Meine Arbeitszeiten</a><a href="?page=my_absences">Meine Abwesenheiten</a>':'').self::form('logout','','Abmelden').'</div></details></div></header><main id="main"><section class="page-heading" data-section="'.self::e($active).'"><div'.(in_array($active,['sessions','my_sessions','users','types','topics','reminders','portal_design','profiles','modules','mail','theme','organization','hours','my_hours','absences','my_absences','organization_calendar','account'],true)?' class="intrinsic-heading"':'').'><h1>'.self::e($title).'</h1>'.(($description??self::headingDescription($active))!==''?'<p>'.self::e($description??self::headingDescription($active)).'</p>':'').'</div>'.($headingActions!==''?'<div class="page-heading-actions">'.$headingActions.'</div>':'').'</section>';
        }else {
            $publicBrand=($logo&&$d['logo_mode']==='text'?str_replace(['<img ','<span '],['<img hidden ','<span hidden '],$logo):$logo).'<span class="public-brand-name"'.($logo&&$d['logo_mode']==='logo'?' hidden':'').'>'.self::e($name).'</span>';
            if($hero!==''&&is_array($publicContact)){
                $contact='<span class="header-text">'.self::e($d['header_text']).'</span>';
                if(!empty($publicContact['phone']))$contact.='<a href="tel:'.self::e(preg_replace('/[^+0-9]/','',$publicContact['phone'])).'">'.self::e($publicContact['phone']).'</a>';
                if(!empty($publicContact['email']))$contact.='<a href="mailto:'.self::e($publicContact['email']).'">'.self::e($publicContact['email']).'</a>';
                if(!empty($publicContact['site']))$contact.='<a class="website" href="'.self::e($publicContact['site']).'">'.self::e(parse_url($publicContact['site'],PHP_URL_HOST)).' ↗</a>';
                $h.='<header class="header public-header"><div class="wrap header-inner public-header-inner"><a class="brand" href="'.self::e($publicHome).'">'.$publicBrand.'</a><div class="header-contact">'.$contact.'</div></div></header>'.$hero.'<main class="public">';
            }else $h.='<header class="public-header"><div class="public-header-inner"><a class="brand" href="'.self::e($publicHome).'">'.$publicBrand.'</a><div class="public-contact"><span class="header-text">'.self::e($d['header_text']).'</span>'.($publicContact!==''?'<span>'.self::e($publicContact).'</span>':'').'</div></div></header>'.$hero.'<main class="public">'.($hero===''?'<h1>'.self::e($title).'</h1>':'');
        }
        if($message!=='')$h.='<div role="'.($error?'alert':'status').'" class="notice'.($error?' error':'').'">'.self::e($message).'</div>';
        $h.=$body.'</main>';
        $links='';
        if($legal)$links='<nav class="public-legal" aria-label="Rechtliche Hinweise und Kontakt">'.(!empty($legal['contact'])?'<a href="'.self::e($legal['contact']).'">Kontakt</a>':'').($legal['imprint']!==''?'<a href="'.self::e($legal['imprint']).'">Impressum</a>':'<span>Impressum</span>').($legal['privacy']!==''?'<a href="'.self::e($legal['privacy']).'">Datenschutz</a>':'<span>Datenschutz</span>').'</nav>';
        if($hero!==''&&is_array($publicContact)){
            $address=$publicContact['address']??'';$ft=$d['footer_text']!==''?$d['footer_text']:($address?:$name);
            $h.='<footer class="footer public-footer"><div class="wrap footer-inner public-footer-inner"><span class="footer-text" data-default="'.self::e($address?:$name).'">'.self::e($ft).'</span>'.$links.'</div></footer>';
        }else $h.=$nav?'':'<footer class="public-footer"><div class="public-footer-inner">'.'<span class="footer-text" data-default="'.self::e($name).'">'.self::e($d['footer_text']!==''?$d['footer_text']:($hero!==''?$name:'')).'</span>'.$links.'<small>SprechstundenManager · R08.74 · Test 951</small></div></footer>';
        if($nav)$h.='</div></div>';
        return $h.'</body></html>';
    }
}
