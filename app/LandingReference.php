<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Editorial fields and question-first markup from the approved R02 design. */
final class LandingReference {
    public const FIELDS=[
        'host_caption'=>'Bildunterschrift / Funktion','header_phone'=>'Telefon (Header)','header_email'=>'E-Mail (Header)',
        'header_site'=>'Website (HTTPS)','logo_tint'=>'Einfarbiges Logo einfärben','footer_address'=>'Firmenanschrift (Footer)','footer_contact_url'=>'Kontaktseite (HTTPS, Footer)','question_title'=>'Überschrift der Frage',
        'question_intro'=>'Einleitung zur Frage','question_label'=>'Fragefeld-Beschriftung','question_placeholder'=>'Platzhalter Nachrichtenfeld','question_button_label'=>'Frage-Button','question_submit_label'=>'Absenden-Button','question_cancel_label'=>'Abbrechen-Button','join_label'=>'Teilnahme-Schaltfläche','calendar_label'=>'Kalender-Schaltfläche'];
    public static function clean(array $d):array {
        $out=[];
        foreach(self::FIELDS as $k=>$label)if(array_key_exists($k,$d)){
            if(!is_string($d[$k]))throw new \InvalidArgumentException('Ungültiger Landingpage-Text.');
            $v=PortalStore::text($d[$k],in_array($k,['header_site','footer_contact_url'],true)?2000:500,false);
            if($k==='logo_tint'&&!in_array($v,['','original','primary'],true))throw new \InvalidArgumentException('Ungültiger Logomodus.');
            if(in_array($k,['header_site','footer_contact_url'],true)&&$v!=='')$v=PortalStore::legalUrl($v);
            if($k==='header_email'&&$v!=='')$v=ContactInput::email($v);
            if($k==='header_phone'&&$v!==''&&!preg_match('/^[+0-9 ()\/.\-]{3,80}$/D',$v))throw new \InvalidArgumentException('Ungültige Telefonnummer.');
            $out[$k]=$v;
        }
        return $out;
    }
    /** Internal management name, independent of the public headline. Legacy pages retain their title. */
    public static function internalName(array $doc):string {
        $name=is_string($doc['internal_name']??null)?trim($doc['internal_name']):'';
        return $name!==''?$name:(string)($doc['title']??'');
    }
    public static function fields(array $d,array $exclude=[]):string {
        $h='<fieldset class="r52-section form-field-full"><legend>Weitere Inhalte und Originalvorlage R02</legend><div class="structured-form-grid theme-field-grid">';
        foreach(self::FIELDS as $k=>$label){if(in_array($k,$exclude,true))continue;$h.=$k==='logo_tint'?V::select($k,$label,['original'=>'Originaldatei','primary'=>'Primärfarbe (einfarbiges Logo)'],$d[$k]??'original'):V::field($k,$label,$d[$k]??'',match($k){'header_email'=>'email','header_phone'=>'tel','header_site','footer_contact_url'=>'url',default=>'text'},false);}
        return $h.'</div><button type="button" class="reference-preset" data-reference-preset>netstyle-Entwurf R02 in die Felder laden</button><small>Übernimmt die Originaltexte und Modulauswahl als bearbeitbaren Entwurf. Keine automatische Veröffentlichung.</small></fieldset>';
    }
    public static function question(int $type,array $d,string $topic,bool $preview,int $offerType=0):string {
        $title=($d['question_title']??'')?:'Haben Sie bereits eine konkrete Frage?';
        $intro=($d['question_intro']??'')?:'Schicken Sie uns Ihr Anliegen gerne vorab. So können wir in der Sprechstunde direkt auf Ihre Fragen eingehen.';
        $label=($d['question_label']??'')?:'Was möchten Sie wissen?';
        // Preview frames disallow popups. Preserve the label without an unusable link.
        $privacy=$preview&&!empty($d['privacy'])?'Datenschutz':(!empty($d['privacy'])?'<a href="'.V::e($d['privacy']).'" target="_blank" rel="noopener noreferrer">Datenschutz</a>':'Datenschutzhinweise');
        $field='<div class="field" data-step="1"><label id="reference-question-label" for="reference-question">'.V::e($label).'</label><textarea id="reference-question" aria-labelledby="reference-question-label" name="body" required maxlength="2000" placeholder="'.V::e(($d['question_placeholder']??'')?:'Beschreiben Sie hier Ihr Anliegen …').'"'.($preview?' disabled':'').'></textarea>'.$topic.'</div><p class="form-help">Ihre Angaben werden ausschließlich zur Bearbeitung Ihrer Anfrage verwendet. '.$privacy.'</p><button class="btn btn-blue form-submit landing-cta step-next'.($preview?' preview-appearance':'').'" type="button"'.($preview?' disabled':' hidden').'>'.V::e(($d['question_button_label']??'')?:'Frage versenden').' <span aria-hidden="true">→</span></button>';
        $h='<section class="ask" id="frage" aria-labelledby="question-title"><div class="wrap ask-inner"><div><h2 id="question-title">'.V::e($title).'</h2><p>'.V::e($intro).'</p></div>';
        $disabled=$preview?' disabled':'';
        $contact='<div class="contact-fallback" data-step="2"><h2>Wie können wir Sie erreichen?</h2><p>Ergänzen Sie Ihre Kontaktdaten, damit wir Ihre Frage zuordnen und bei Bedarf darauf eingehen können.</p><div class="contact-grid"><label>Vorname *<input'.$disabled.' name="first_name" autocomplete="given-name" maxlength="80" required></label><label>Nachname *<input'.$disabled.' name="last_name" autocomplete="family-name" maxlength="80" required></label><label class="wide">Unternehmen (optional)<input'.$disabled.' name="company" autocomplete="organization" maxlength="160"></label><label class="wide">E-Mail-Adresse *<input'.$disabled.' type="email" name="email" autocomplete="email" maxlength="254" required></label></div><label class="check privacy"><input'.$disabled.' type="checkbox" name="privacy" value="1" required><span>Datenschutzhinweise zur Kenntnis genommen. Bitte übermitteln Sie keine vertraulichen Inhalte. '.$privacy.'</span></label><div class="dialog-actions"><button'.$disabled.' class="btn save" type="submit">'.V::e(($d['question_submit_label']??'')?:'Jetzt absenden').'</button><button type="button" class="btn cancel step-back" hidden>'.V::e(($d['question_cancel_label']??'')?:'Abbrechen').'</button></div></div>';
        if($preview)return $h.'<div class="ask-form">'.$field.'</div></div><dialog class="contact-dialog" id="theme-contact-preview" aria-label="Kontakt-Dialog Vorschau">'.$contact.'</dialog></section>';
        return $h.'<form class="ask-form" id="reference-question-form" method="post"><input type="hidden" name="csrf" value="'.V::e(Security::csrf()).'"><input type="hidden" name="action" value="public_question"><input type="hidden" name="type" value="'.$type.'"><input type="hidden" name="offer_type" value="'.$offerType.'"><input type="hidden" name="notice_revision" value="'.PortalStore::noticeRevision($type,$offerType,'questions',$d['privacy']).'"><input type="hidden" name="subject" value="Frage zur Sprechstunde">'.$field.$contact.'</form></div></section>';
    }
}
