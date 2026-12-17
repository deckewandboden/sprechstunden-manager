<?php
declare(strict_types=1);
namespace SprechstundenManager;
use SprechstundenManager\PortalView as V;
/** Fine positioning and component styling, deliberately opt-in so R02 remains pixel-stable. */
final class LandingStyle {
    const MODES=['question_section_style','question_field_style','question_button_style','hero_button_style','nameplate_style','appointment_style','dialog_style'];
    const DEFAULT=[
        'avatar_offset_x'=>'0','avatar_offset_y'=>'0','avatar_mobile_x'=>'0','avatar_mobile_y'=>'0','avatar_scale'=>'100',
        'nameplate_offset_x'=>'0','nameplate_offset_y'=>'0','nameplate_mobile_x'=>'0','nameplate_mobile_y'=>'0',
        'hero_copy_x'=>'0','hero_copy_y'=>'0','appointment_x'=>'0','appointment_y'=>'0','hero_buttons_x'=>'0','hero_buttons_y'=>'0',
        'question_copy_x'=>'0','question_copy_y'=>'0','question_form_x'=>'0','question_form_y'=>'0','question_button_x'=>'0','question_button_y'=>'0',
        'question_section_style'=>'original','question_bg'=>'#f5f7fa','question_ink'=>'#081b35','question_title_size'=>'29','question_text_size'=>'15','question_padding'=>'34',
        'question_field_style'=>'original','question_field_bg'=>'#ffffff','question_field_ink'=>'#081b35','question_field_border'=>'#cbd6e3','question_field_focus'=>'#014ba4','question_field_radius'=>'7','question_field_height'=>'80','question_field_size'=>'15',
        'question_button_style'=>'original','question_button_bg'=>'#014ba4','question_button_ink'=>'#ffffff','question_button_hover'=>'#013b80','question_button_radius'=>'8','question_button_size'=>'14','question_button_height'=>'42',
        'hero_button_style'=>'original','join_bg'=>'#ffffff','join_ink'=>'#06458d','join_hover'=>'#e8f4ff','calendar_bg'=>'#064b9b','calendar_ink'=>'#ffffff','calendar_hover'=>'#042961','hero_button_radius'=>'8','hero_button_size'=>'15','hero_button_height'=>'47',
        'nameplate_style'=>'original','nameplate_bg'=>'#ffffff','nameplate_ink'=>'#0c3265','nameplate_radius'=>'8','nameplate_size'=>'19','nameplate_sub_size'=>'13','nameplate_padding'=>'9',
        'appointment_style'=>'original','appointment_bg'=>'#064b9b','appointment_ink'=>'#ffffff','appointment_border'=>'#b9dfff','appointment_radius'=>'12','appointment_padding'=>'17','appointment_date_size'=>'19',
        'dialog_style'=>'original','dialog_bg'=>'#ffffff','dialog_ink'=>'#081b35','dialog_radius'=>'16','dialog_width'=>'530','dialog_button_bg'=>'#014ba4','dialog_button_ink'=>'#ffffff','dialog_cancel_bg'=>'#ffffff','dialog_cancel_ink'=>'#29425e'
    ];
    const RANGES=[
        'avatar_offset_x'=>[-160,160],'avatar_offset_y'=>[-160,160],'avatar_mobile_x'=>[-80,80],'avatar_mobile_y'=>[-100,100],'avatar_scale'=>[50,160],
        'nameplate_offset_x'=>[-160,160],'nameplate_offset_y'=>[-160,160],'nameplate_mobile_x'=>[-60,60],'nameplate_mobile_y'=>[-80,80],
        'hero_copy_x'=>[-80,80],'hero_copy_y'=>[-80,80],'appointment_x'=>[-40,40],'appointment_y'=>[-40,40],'hero_buttons_x'=>[-40,40],'hero_buttons_y'=>[-40,40],
        'question_copy_x'=>[-60,60],'question_copy_y'=>[-60,60],'question_form_x'=>[-60,60],'question_form_y'=>[-60,60],'question_button_x'=>[-40,40],'question_button_y'=>[-40,40],
        'question_title_size'=>[16,48],'question_text_size'=>[12,24],'question_padding'=>[12,80],
        'question_field_radius'=>[0,32],'question_field_height'=>[60,280],'question_field_size'=>[12,24],
        'question_button_radius'=>[0,50],'question_button_size'=>[12,24],'question_button_height'=>[36,76],
        'hero_button_radius'=>[0,50],'hero_button_size'=>[12,24],'hero_button_height'=>[36,76],
        'nameplate_radius'=>[0,32],'nameplate_size'=>[12,36],'nameplate_sub_size'=>[10,24],'nameplate_padding'=>[0,32],
        'appointment_radius'=>[0,32],'appointment_padding'=>[8,32],'appointment_date_size'=>[12,32],'dialog_radius'=>[0,32],'dialog_width'=>[320,760]
    ];
    const PAIRS=['question_ink'=>'question_bg','question_field_ink'=>'question_field_bg','question_button_ink'=>'question_button_bg','join_ink'=>'join_bg','calendar_ink'=>'calendar_bg','nameplate_ink'=>'nameplate_bg','appointment_ink'=>'appointment_bg','dialog_ink'=>'dialog_bg','dialog_button_ink'=>'dialog_button_bg','dialog_cancel_ink'=>'dialog_cancel_bg'];
    const HOVERS=['question_button_hover'=>'question_button_ink','join_hover'=>'join_ink','calendar_hover'=>'calendar_ink'];
    const GROUPS=[
        'Feinpositionierung – Avatar und Namensschild'=>['avatar_offset_x'=>'Avatar horizontal (px)','avatar_offset_y'=>'Avatar vertikal (px)','avatar_mobile_x'=>'Avatar mobil horizontal (px)','avatar_mobile_y'=>'Avatar mobil vertikal (px)','avatar_scale'=>'Avatar-Größe (%)','nameplate_offset_x'=>'Namensschild horizontal (px)','nameplate_offset_y'=>'Namensschild vertikal (px)','nameplate_mobile_x'=>'Namensschild mobil horizontal (px)','nameplate_mobile_y'=>'Namensschild mobil vertikal (px)'],
        'Feinpositionierung – Inhalt und Aktionen'=>['hero_copy_x'=>'Haupttext horizontal','hero_copy_y'=>'Haupttext vertikal','appointment_x'=>'Terminbox horizontal','appointment_y'=>'Terminbox vertikal','hero_buttons_x'=>'Aktionsbuttons horizontal','hero_buttons_y'=>'Aktionsbuttons vertikal','question_copy_x'=>'Fragetext horizontal','question_copy_y'=>'Fragetext vertikal','question_form_x'=>'Frageformular horizontal','question_form_y'=>'Frageformular vertikal','question_button_x'=>'Fragebutton horizontal','question_button_y'=>'Fragebutton vertikal'],
        'Fragebereich – Fläche und Text'=>['question_section_style'=>'Gestaltung','question_bg'=>'Hintergrund','question_ink'=>'Textfarbe','question_title_size'=>'Überschrift (px)','question_text_size'=>'Textgröße (px)','question_padding'=>'Innenabstand oben/unten (px)'],
        'Nachrichtenfeld und Kontaktdaten'=>['question_field_style'=>'Gestaltung','question_field_bg'=>'Feldhintergrund','question_field_ink'=>'Schriftfarbe','question_field_border'=>'Rahmenfarbe','question_field_focus'=>'Fokusfarbe','question_field_radius'=>'Eckenradius (px)','question_field_height'=>'Nachrichtenfeld-Höhe (px)','question_field_size'=>'Schriftgröße (px)'],
        'Frage senden – Schaltfläche'=>['question_button_style'=>'Gestaltung','question_button_bg'=>'Hintergrund','question_button_ink'=>'Textfarbe','question_button_hover'=>'Hoverfarbe','question_button_radius'=>'Eckenradius (px)','question_button_size'=>'Schriftgröße (px)','question_button_height'=>'Mindesthöhe (px)'],
        'Teilnehmen / Termin speichern'=>['hero_button_style'=>'Gestaltung','join_bg'=>'Teilnehmen – Hintergrund','join_ink'=>'Teilnehmen – Text','join_hover'=>'Teilnehmen – Hover','calendar_bg'=>'Termin – Hintergrund','calendar_ink'=>'Termin – Text','calendar_hover'=>'Termin – Hover','hero_button_radius'=>'Eckenradius (px)','hero_button_size'=>'Schriftgröße (px)','hero_button_height'=>'Mindesthöhe (px)'],
        'Namensschild'=>['nameplate_style'=>'Gestaltung','nameplate_bg'=>'Hintergrund','nameplate_ink'=>'Textfarbe','nameplate_radius'=>'Eckenradius (px)','nameplate_size'=>'Name (px)','nameplate_sub_size'=>'Funktion (px)','nameplate_padding'=>'Innenabstand (px)'],
        'Terminbox'=>['appointment_style'=>'Gestaltung','appointment_bg'=>'Hintergrund','appointment_ink'=>'Textfarbe','appointment_border'=>'Rahmenfarbe','appointment_radius'=>'Eckenradius (px)','appointment_padding'=>'Innenabstand (px)','appointment_date_size'=>'Datumsgröße (px)'],
        'Kontakt-Dialog (zweiter Schritt)'=>['dialog_style'=>'Gestaltung','dialog_bg'=>'Hintergrund','dialog_ink'=>'Textfarbe','dialog_radius'=>'Eckenradius (px)','dialog_width'=>'Maximale Breite (px)','dialog_button_bg'=>'Senden – Hintergrund','dialog_button_ink'=>'Senden – Text','dialog_cancel_bg'=>'Zurück – Hintergrund','dialog_cancel_ink'=>'Zurück – Text']
    ];
    public static function clean(string $key,mixed $value):string {
        if(!isset(self::DEFAULT[$key])||!is_string($value))throw new \InvalidArgumentException('Ungültiger Bausteinwert.');
        if(in_array($key,self::MODES,true)){
            if(!in_array($value,['original','custom'],true))throw new \InvalidArgumentException('Ungültiger Bausteinmodus.');
        }elseif(isset(self::RANGES[$key])){
            [$min,$max]=self::RANGES[$key];
            if(!preg_match('/^(?:0|-?[1-9][0-9]{0,2})$/D',$value)||(int)$value<$min||(int)$value>$max)throw new \InvalidArgumentException('Bausteinwert außerhalb des zulässigen Bereichs.');
        }elseif(!preg_match('/^#[a-fA-F0-9]{6}$/D',$value))throw new \InvalidArgumentException('Farbe als sechsstelliger Hex-Wert erforderlich.');
        return strtolower($value);
    }
    public static function variables(array $d):array {
        $p=[];
        foreach(self::DEFAULT as $k=>$v)if(!in_array($k,self::MODES,true))$p['--ls-'.str_replace('_','-',$k)]=isset(self::RANGES[$k])?($k==='avatar_scale'?(string)((int)$d[$k]/100):$d[$k].'px'):$d[$k];
        foreach(self::PAIRS as $ink=>$bg)$p['--ls-'.str_replace('_','-',$ink)]=ThemeDesign::ink($d[$bg],$d[$ink]);
        foreach(self::HOVERS as $bg=>$ink)$p['--ls-'.str_replace('_','-',$bg).'-ink']=ThemeDesign::ink($d[$bg],$d[$ink]);
        return $p;
    }
    public static function metadata():array{return ['defaults'=>self::DEFAULT,'ranges'=>self::RANGES,'modes'=>self::MODES,'pairs'=>self::PAIRS,'hovers'=>self::HOVERS];}
    public static function field(string $k,string $label,string $v,bool $personal=false):string{
        if(in_array($k,self::MODES,true))return V::select($k,$label,($personal?['inherit'=>'Standard übernehmen']:[])+['original'=>'Original R02','custom'=>'Individuell'],$v);
        if(isset(self::RANGES[$k])){
            [$min,$max]=self::RANGES[$k];$value=$v==='inherit'?'':$v;
            return '<label>'.V::e($label).'<input type="number" step="1" min="'.$min.'" max="'.$max.'" name="'.V::e($k).'" value="'.V::e($value).'"'.($personal?' placeholder="Standard übernehmen"':' required').'><small>'.$min.' bis '.$max.($personal?' · Leer = Standard':'').'</small></label>';
        }
        return $personal?'<label>'.V::e($label).'<input name="'.V::e($k).'" value="'.V::e($v==='inherit'?'':$v).'" placeholder="Standard oder #RRGGBB" pattern="#[a-fA-F0-9]{6}" maxlength="7"></label>':V::field($k,$label,$v,'color');
    }
}
