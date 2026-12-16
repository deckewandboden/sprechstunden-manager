<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalStore.php';
final class PortalImages {
    public static function permitted(PortalStore $s,string $kind,int $owner):void {
        if($kind==='organization_logo'){$s->requireRole('administrator');if($owner!==$s->org)throw new PortalDenied('Unbekannte Organisation.');}
        elseif(in_array($kind,['public_avatar','internal_avatar'],true)){$s->requireModule('consultations');$s->advisorScope($owner);}
        else throw new \InvalidArgumentException('Ungültiger Bildtyp.');
    }
    public static function normalize(string $data):string {
        if(!extension_loaded('gd'))throw new \RuntimeException('GD image extension unavailable');
        if(strlen($data)>3*1024*1024||strlen($data)<16)throw new \InvalidArgumentException('Bild darf höchstens 3 MB groß sein.');
        $size=@getimagesizefromstring($data);
        if(!$size||!in_array($size['mime'],['image/png','image/jpeg','image/webp'],true)||$size[0]<1||$size[1]<1||$size[0]>3000||$size[1]>3000||$size[0]*$size[1]>4000000)throw new \InvalidArgumentException('Nur PNG, JPEG oder WebP bis 4 Megapixel.');
        $source=@imagecreatefromstring($data);if(!$source)throw new \InvalidArgumentException('Bilddatei beschädigt.');
        // Decode and re-encode, never serve original metadata or appended content.
        $factor=min(1,768/max($size[0],$size[1]));$w=max(1,(int)round($size[0]*$factor));$h=max(1,(int)round($size[1]*$factor));
        $target=imagecreatetruecolor($w,$h);imagealphablending($target,false);imagesavealpha($target,true);
        imagecopyresampled($target,$source,0,0,0,0,$w,$h,$size[0],$size[1]);
        ob_start();imagepng($target,null,6);$png=ob_get_clean();imagedestroy($source);imagedestroy($target);
        if(!is_string($png)||strlen($png)>4194304)throw new \InvalidArgumentException('Bild konnte nicht verarbeitet werden.');return $png;
    }
    public static function save(PortalStore $s,string $kind,int $owner,string $bytes):void {
        self::permitted($s,$kind,$owner);$png=self::normalize($bytes);
        $s->transaction(function()use($s,$kind,$owner,$png){
            self::permitted($s,$kind,$owner);
            $s->run("INSERT INTO portal_images(organization_id,owner_id,kind,mime,image_data,updated_at) VALUES(?,?,?,'image/png',?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE image_data=VALUES(image_data),mime=VALUES(mime),updated_at=VALUES(updated_at)",[$s->org,$owner,$kind,$png]);
            $s->audit('image.saved',$kind,$owner);
        });
    }
    public static function remove(PortalStore $s,string $kind,int $owner):void {
        $s->transaction(function()use($s,$kind,$owner){self::permitted($s,$kind,$owner);$s->run('DELETE FROM portal_images WHERE organization_id=? AND owner_id=? AND kind=?',[$s->org,$owner,$kind]);$s->audit('image.removed',$kind,$owner);});
    }
    public static function exists(PortalStore $s,string $kind,int $owner):bool {return (bool)$s->one('SELECT owner_id FROM portal_images WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);}
    public static function read(PortalStore $s,string $kind,int $owner):?array {
        if($kind==='organization_logo'){if($owner!==$s->org)throw new PortalDenied('Bild nicht verfügbar.');}
        elseif($kind==='public_avatar'){
            $s->requireModule('consultations');
            if(!$s->role('administrator')&&$s->actor()!==$owner){
                if(!$s->one("SELECT p.user_id FROM advisor_profiles p JOIN users u ON u.id=p.user_id AND u.active=1 JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id AND r.code='advisor' WHERE u.organization_id=? AND p.user_id=? AND p.published=1",[$s->org,$owner]))throw new PortalDenied('Bild nicht verfügbar.');
            }
        }elseif($kind==='internal_avatar')self::permitted($s,$kind,$owner);
        else throw new PortalDenied('Bild nicht verfügbar.');
        return $s->one('SELECT mime,image_data FROM portal_images WHERE organization_id=? AND kind=? AND owner_id=?',[$s->org,$kind,$owner]);
    }
    public static function form(PortalStore $s,string $kind,int $owner,string $label):string {
        $exists=self::exists($s,$kind,$owner);$h='<div class="image-control"><h3>'.PortalView::e($label).'</h3>';
        if($exists)$h.='<img class="preview-image" alt="'.PortalView::e($label).'" src="?image='.PortalView::e($kind).'&amp;owner='.$owner.'">';
        if(extension_loaded('gd'))$h.='<form class="form" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.PortalView::e(Security::csrf()).'"><input type="hidden" name="action" value="image_upload"><input type="hidden" name="kind" value="'.PortalView::e($kind).'"><input type="hidden" name="owner" value="'.$owner.'"><label>PNG, JPEG oder WebP (max. 3 MB)<input type="file" name="image" accept="image/png,image/jpeg,image/webp" required></label><button class="save">Bild speichern</button></form>';
        else $h.='<p>Bild-Upload benötigt die PHP-Erweiterung GD.</p>';
        if($exists)$h.=PortalView::form('image_remove','','Bild entfernen',['kind'=>$kind,'owner'=>$owner],true);
        return $h.'</div>';
    }
}
