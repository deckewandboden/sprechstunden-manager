<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Ordered page sections shared by the draft preview and public renderer. */
final class LandingSections {
    public const DEFAULT=['topics','advisors','bookings','reminders','questions'];
    public const LABELS=['topics'=>'Beratungsthemen','advisors'=>'Beraterprofile','bookings'=>'Terminbuchung','reminders'=>'Terminankündigungen','questions'=>'Frageformular'];
    public static function normalize(mixed $value):array {
        if(!is_array($value)||count($value)>count(self::DEFAULT))throw new \InvalidArgumentException('Ungültige Landingpage-Module.');
        $result=[];
        foreach($value as $section){
            if($section==='none')continue;
            if(!is_string($section)||!in_array($section,self::DEFAULT,true)||in_array($section,$result,true))throw new \InvalidArgumentException('Landingpage-Modul doppelt oder ungültig.');
            $result[]=$section;
        }
        return $result;
    }
    public static function get(array $content):array {
        return self::normalize($content['sections']??self::DEFAULT);
    }
}
