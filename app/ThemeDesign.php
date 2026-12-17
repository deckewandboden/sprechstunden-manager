<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Strict token model: no user CSS, external fonts, URLs, markup or scripts. */
final class ThemeDesign {
    const BASE=['primary_color','secondary_color','theme','density'];
    const DEFAULT=[
        'primary_color'=>'#1769d2','secondary_color'=>'#0b1f38','theme'=>'system','density'=>'comfortable',
        'light_background'=>'#f5f8fc','light_panel'=>'#ffffff','light_text'=>'#172c45',
        'dark_background'=>'#07111f','dark_panel'=>'#102238','dark_text'=>'#f0f5ff',
        'button_color'=>'#1769d2','font_family'=>'system','font_size'=>'15','heading_size'=>'27',
        'corner_radius'=>'8','button_radius'=>'6','public_width'=>'850',
        'header_layout'=>'left','header_surface'=>'panel','header_color'=>'#0b1f38','logo_mode'=>'both',
        'header_text'=>'','footer_layout'=>'left','footer_surface'=>'panel','footer_color'=>'#0b1f38','footer_text'=>''
    ];
    const COLORS=['primary_color','secondary_color','light_background','light_panel','light_text','dark_background','dark_panel','dark_text','button_color','header_color','footer_color'];
    const OPTIONS=[
        'theme'=>['system'=>'System','light'=>'Hell','dark'=>'Dunkel'],
        'density'=>['comfortable'=>'Komfortabel','compact'=>'Kompakt'],
        'font_family'=>['system'=>'Modern · System Sans','humanist'=>'Humanistisch · Segoe UI','geometric'=>'Klar · Arial','serif'=>'Klassisch · Georgia','corporate'=>'Eigene Corporate-Schrift (WOFF2)'],
        'font_size'=>[14=>'14 px',15=>'15 px',16=>'16 px',17=>'17 px',18=>'18 px'],
        'heading_size'=>[24=>'24 px',27=>'27 px',30=>'30 px',34=>'34 px',38=>'38 px'],
        'corner_radius'=>[0=>'Rechteckig',4=>'4 px',8=>'8 px',12=>'12 px',16=>'16 px',24=>'24 px'],
        'button_radius'=>[0=>'Rechteckig',4=>'4 px',6=>'6 px',8=>'8 px',12=>'12 px',24=>'24 px',999=>'Pille'],
        'public_width'=>[640=>'Schmal · 640 px',850=>'Standard · 850 px',1024=>'Breit · 1024 px',1200=>'Groß · 1200 px'],
        'header_layout'=>['left'=>'Links','center'=>'Zentriert','split'=>'Logo und Zusatztext getrennt'],
        'header_surface'=>['panel'=>'Kartenfarbe (Standard)','sidebar'=>'Navigation / Sidebar','custom'=>'Eigene Farbe'],
        'logo_mode'=>['both'=>'Logo und Name','logo'=>'Nur Logo (Name als Ersatz)','text'=>'Nur Name'],
        'footer_layout'=>['left'=>'Links','center'=>'Zentriert','split'=>'Text und Hinweise getrennt'],
        'footer_surface'=>['panel'=>'Kartenfarbe','sidebar'=>'Navigation / Sidebar','custom'=>'Eigene Farbe']
    ];
    const FONTS=['system'=>'Inter, Segoe UI, Arial, sans-serif','humanist'=>'Segoe UI, Calibri, Arial, sans-serif','geometric'=>'Arial, Helvetica, sans-serif','serif'=>'Georgia, Times New Roman, serif','corporate'=>'SMCorporate, Inter, Segoe UI, Arial, sans-serif'];
    public static function validated(mixed $raw):array {
        if(!is_array($raw)||array_diff(array_keys($raw),array_keys(self::DEFAULT))||array_diff(array_keys(self::DEFAULT),array_keys($raw)))throw new \InvalidArgumentException('Design: fehlende oder unbekannte Einstellung.');
        $out=[];
        foreach(self::DEFAULT as $key=>$unused){
            $v=$raw[$key];if(!is_string($v)||!mb_check_encoding($v,'UTF-8'))throw new \InvalidArgumentException('Ungültiger Designwert.');
            if(in_array($key,self::COLORS,true)){
                if(!preg_match('/^#[a-fA-F0-9]{6}$/D',$v))throw new \InvalidArgumentException('Designfarben müssen sechsstellige Hex-Farben sein.');
                $v=strtolower($v);
            }elseif(isset(self::OPTIONS[$key])){
                if(!in_array($v,array_map('strval',array_keys(self::OPTIONS[$key])),true))throw new \InvalidArgumentException('Designauswahl ungültig.');
            }else{
                if(preg_match('/[\x00-\x1f\x7f]/u',$v)||mb_strlen($v)>240)throw new \InvalidArgumentException('Header-/Footertext: maximal 240 Zeichen ohne Steuerzeichen.');
                $v=trim($v);
            }
            $out[$key]=$v;
        }return $out;
    }
    public static function fromSettings(array $settings):array {
        $base=array_intersect_key($settings,array_flip(self::BASE));$extra=[];
        if(isset($settings['theme_design'])){
            $doc=json_decode($settings['theme_design'],true,16,JSON_THROW_ON_ERROR);
            if(!is_array($doc)||array_diff(array_keys($doc),array_keys(array_diff_key(self::DEFAULT,array_flip(self::BASE)))))throw new \RuntimeException('Stored design invalid');
            $extra=$doc;
        }
        // Old installations inherit stable defaults, including the historic primary CTA color.
        if(!isset($extra['button_color']))$extra['button_color']=$base['primary_color']??self::DEFAULT['primary_color'];
        return self::validated($base+$extra+self::DEFAULT);
    }
    public static function extended(array $design):array{return array_diff_key(self::validated($design),array_flip(self::BASE));}
    public static function json(array $design):string{return json_encode(self::validated($design),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    public static function luminance(string $hex):float {
        $rgb=[];
        foreach([1,3,5] as $i){$x=hexdec(substr($hex,$i,2))/255;$rgb[]=$x<=.04045?$x/12.92:(($x+.055)/1.055)**2.4;}
        return $rgb[0]*.2126+$rgb[1]*.7152+$rgb[2]*.0722;
    }
    public static function contrast(string $a,string $b):float{
        $x=self::luminance($a);$y=self::luminance($b);return (max($x,$y)+.05)/(min($x,$y)+.05);
    }
    public static function ink(string $background,string $preferred):string {
        if(self::contrast($background,$preferred)>=4.5)return $preferred;
        return self::contrast($background,'#000000')>=self::contrast($background,'#ffffff')?'#000000':'#ffffff';
    }
    private static function heroColor(string $primary):string {
        if(self::contrast($primary,'#ffffff')>=4.5)return $primary;
        for($n=9;$n>=0;$n--){$ratio=$n/10;
            $hex='#';foreach([1,3,5] as $i)$hex.=sprintf('%02x',(int)round(hexdec(substr($primary,$i,2))*$ratio+hexdec(substr('#081b3e',$i,2))*(1-$ratio)));
            if(self::contrast($hex,'#ffffff')>=4.5)return $hex;
        }return '#081b3e';
    }
    public static function palette(array $d,string $mode):array {
        $d=self::validated($d);if(!in_array($mode,['light','dark'],true))throw new \InvalidArgumentException('Ungültiger Theme-Modus.');
        $bg=$d[$mode.'_background'];$panel=$d[$mode.'_panel'];$text=$d[$mode.'_text'];
        $header=match($d['header_surface']){'custom'=>$d['header_color'],'panel'=>$panel,default=>$d['secondary_color']};
        $footer=match($d['footer_surface']){'sidebar'=>$d['secondary_color'],'custom'=>$d['footer_color'],default=>$panel};
        $sideInk=self::ink($d['secondary_color'],'#ffffff');
        return [
            '--hero-end'=>self::heroColor($d['primary_color']),
            '--primary'=>$d['primary_color'],'--primary-ink'=>self::ink($d['primary_color'],'#ffffff'),
            '--sidebar'=>$d['secondary_color'],'--sidebar-ink'=>$sideInk,'--sidebar-hover'=>$sideInk==='#ffffff'?'#ffffff24':'#00000014',
            '--background'=>$bg,'--panel'=>$panel,'--text'=>self::ink($panel,$text),'--body-ink'=>self::ink($bg,$text),
            '--muted'=>self::ink($panel,$mode==='dark'?'#b3c2d6':'#52647a'),
            '--line'=>self::ink($panel,$mode==='dark'?'#304760':'#dce4ef').'40',
            '--link'=>self::ink($panel,$d['primary_color']),'--body-link'=>self::ink($bg,$d['primary_color']),
            '--button-color'=>$d['button_color'],'--button-ink'=>self::ink($d['button_color'],'#ffffff'),
            '--header-bg'=>$header,'--header-ink'=>self::ink($header,'#ffffff'),
            '--footer-bg'=>$footer,'--footer-ink'=>self::ink($footer,$text),
            '--theme-font'=>self::FONTS[$d['font_family']],'--base-size'=>$d['font_size'].'px','--heading-size'=>$d['heading_size'].'px',
            '--corner-radius'=>$d['corner_radius'].'px','--button-radius'=>$d['button_radius'].'px','--public-width'=>$d['public_width'].'px'
        ];
    }
    public static function css(array $d):string {
        $rule=static function(string $selector,array $values):string{$s=$selector.'{';foreach($values as $key=>$value)$s.=$key.':'.$value.';';return $s.'}';};
        $light=self::palette($d,'light');$dark=self::palette($d,'dark');
        return $rule(':root',$light).$rule('html[data-theme=dark]',$dark).'@media(prefers-color-scheme:dark){'.$rule('html[data-theme=system]',$dark).'}';
    }
    /** Portable named design, deliberately separate from organization identity and content. */
    const FORMAT='sprechstunden-manager/theme/v1';
    const MAX_BYTES=65536;
    public static function template(mixed $raw):array {
        if(!is_array($raw)||array_diff(array_keys($raw),['format','name','design'])||array_diff(['format','name','design'],array_keys($raw))||$raw['format']!==self::FORMAT||!is_string($raw['name']))throw new \InvalidArgumentException('Ungültige Designvorlage.');
        $name=ContactInput::name($raw['name']);if(mb_strlen($name)>150)throw new \InvalidArgumentException('Vorlagenname zu lang.');
        return ['format'=>self::FORMAT,'name'=>$name,'design'=>self::validated($raw['design'])];
    }
    public static function decode(string $json):array {
        if(strlen($json)<2||strlen($json)>self::MAX_BYTES)throw new \InvalidArgumentException('Designvorlage: maximal 64 KB.');
        try{$doc=json_decode($json,true,16,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new \InvalidArgumentException('Designvorlage ist kein gültiges JSON.');}
        return self::template($doc);
    }
}
