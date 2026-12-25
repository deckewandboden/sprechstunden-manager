<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Self-hosted public design assets. Bounded WOFF2 container checks, no untrusted CSS or executable upload path. */
final class ThemeFonts {
    const MAX_BYTES=1048576;
    public function __construct(private PortalStore $s){}
    public static function weight(string $raw):int{
        if(!in_array($raw,['400','700'],true))throw new \InvalidArgumentException('Ungültiger Schriftschnitt.');return (int)$raw;
    }
    private function guard():void{
        $this->s->requireRole('administrator');
        if(!empty($this->s->user['mfa_setup_required']))throw new PortalDenied('Mehrfaktor-Anmeldung zuerst einrichten.');
    }
    public static function validate(string $bytes):void {
        $size=strlen($bytes);
        if($size<48||$size>self::MAX_BYTES||substr($bytes,0,4)!=='wOF2')throw new \InvalidArgumentException('Nur WOFF2-Schriftdateien bis 1 MB.');
        $h=unpack('Nsignature/Nflavor/Nlength/nnumTables/nreserved/NtotalSfntSize/NtotalCompressedSize/nmajor/nminor/NmetaOffset/NmetaLength/NmetaOrigLength/NprivOffset/NprivLength',substr($bytes,0,48));
        if(!$h||!in_array($h['flavor'],[0x00010000,0x4f54544f],true)||$h['length']!==$size||$h['reserved']!==0||$h['numTables']<1||$h['numTables']>128||$h['totalSfntSize']<12+16*$h['numTables']||$h['totalSfntSize']>8*self::MAX_BYTES||$h['totalCompressedSize']<1||$h['totalCompressedSize']>$size-48)throw new \InvalidArgumentException('Ungültiger oder zu großer WOFF2-Container.');
        // Metadata and private blocks must point wholly inside the container.
        foreach([['metaOffset','metaLength'],['privOffset','privLength']] as [$offset,$length]){
            $o=$h[$offset];$n=$h[$length];
            if(($o===0)!==($n===0)||($o!==0&&($o<48||$o>$size||$n>$size-$o)))throw new \InvalidArgumentException('Ungültiger WOFF2-Datenblock.');
        }
        if(($h['metaOffset']===0)!==($h['metaOrigLength']===0)||$h['metaOrigLength']>self::MAX_BYTES)throw new \InvalidArgumentException('Ungültige WOFF2-Metadaten.');
        if($h['metaOffset']&&$h['privOffset']&&$h['metaOffset']+$h['metaLength']>$h['privOffset'])throw new \InvalidArgumentException('Überlappende WOFF2-Datenblöcke.');
        // The browser's native font sanitizer validates the compressed font tables; PHP never decompresses them.
    }
    public function save(int $weight,string $bytes,bool $approved):void {
        $this->guard();$s=$this->s;self::weight((string)$weight);
        if(!$approved)throw new \InvalidArgumentException('Öffentliche Nutzung der Schriftdatei bestätigen.');
        self::validate($bytes);
        $s->transaction(function()use($s,$weight,$bytes){
            if($weight===700&&!$s->one('SELECT font_weight FROM organization_fonts WHERE organization_id=? AND font_weight=400',[$s->org]))throw new \InvalidArgumentException('Zuerst den regulären Schriftschnitt hochladen.');
            $s->run('INSERT INTO organization_fonts(organization_id,font_weight,font_data,byte_count,sha256) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE font_data=VALUES(font_data),byte_count=VALUES(byte_count),sha256=VALUES(sha256),updated_at=UTC_TIMESTAMP()',[$s->org,$weight,$bytes,strlen($bytes),hash('sha256',$bytes)]);
            $s->audit('theme.font_saved','organization',$s->org);
        });
    }
    public function remove(int $weight):void {
        $this->guard();$s=$this->s;self::weight((string)$weight);
        $s->transaction(function()use($s,$weight){
            if($weight===400&&$s->one('SELECT font_weight FROM organization_fonts WHERE organization_id=? AND font_weight=700',[$s->org]))throw new \InvalidArgumentException('Zuerst den fetten Schriftschnitt entfernen.');
            if(!$s->run('DELETE FROM organization_fonts WHERE organization_id=? AND font_weight=?',[$s->org,$weight]))throw new \InvalidArgumentException('Schriftdatei nicht gefunden.');
            $s->audit('theme.font_removed','organization',$s->org);
        });
    }
    public static function read(PortalStore $s,int $weight):?array {
        self::weight((string)$weight);return $s->one('SELECT font_data,byte_count,sha256 FROM organization_fonts WHERE organization_id=? AND font_weight=?',[$s->org,$weight]);
    }
    public static function available(PortalStore $s):array {
        return array_map('intval',array_column($s->rows('SELECT font_weight FROM organization_fonts WHERE organization_id=? ORDER BY font_weight',[$s->org]),'font_weight'));
    }
    public static function css(?PortalStore $s):string {
        if(!$s)return '';
        $css='';foreach(self::available($s) as $weight)if(in_array($weight,[400,700],true))$css.='@font-face{font-family:SMCorporate;src:url("?font='.$weight.'") format("woff2");font-weight:'.$weight.';font-style:normal;font-display:swap;}';
        return $css;
    }
    public function render(int $type):string {
        $this->guard();$s=$this->s;$rows=$s->rows('SELECT font_weight,byte_count,updated_at FROM organization_fonts WHERE organization_id=? ORDER BY font_weight',[$s->org]);
        $h='<p>Eigene lizenzierte Corporate-Schriften (WOFF2, maximal 1 MB pro Schnitt) lokal bereitstellen. Die Dateien werden als öffentliche Schriftressourcen ausgeliefert. Sind keine Dateien vorhanden, greift die Systemschrift. Vorlagen/Configuration-JSON enthalten keine Schriftdateien; auf weiteren Installationen separat hochladen.</p>';
        $h.='<form class="form font-upload-form" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.PortalView::e(Security::csrf()).'"><input type="hidden" name="action" value="theme_font_upload"><input type="hidden" name="theme_type" value="'.$type.'">'.PortalView::select('font_weight','Schriftschnitt',[400=>'Regulär (400)',700=>'Fett (700)'],400).'<label>WOFF2-Datei<input type="file" name="font_file" accept=".woff2,font/woff2" required></label><label class="check"><input type="checkbox" name="font_approved" value="1" required> Ich bin zur öffentlichen Verwendung und Bereitstellung dieser Schriftdatei berechtigt.</label><div class="actions"><button class="save">Schrift hochladen</button><button type="reset" class="cancel">Abbrechen</button></div></form>';
        if($rows)$h.=PortalView::table(['Schriftschnitt','Dateigröße (Bytes)','Aktualisiert (UTC)','Aktionen'],array_map(fn($r)=>[PortalView::e($r['font_weight']),PortalView::e($r['byte_count']),PortalView::e($r['updated_at']),PortalView::form('theme_font_remove','','Entfernen',['theme_type'=>$type,'font_weight'=>$r['font_weight']],true)],$rows));
        return PortalView::panel('Eigene Corporate-Schrift',$h);
    }
}
