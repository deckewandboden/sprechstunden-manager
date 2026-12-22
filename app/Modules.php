<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class Modules {
    public const DEPENDENCIES = [
        'consultations'=>[], 'appointments'=>['consultations','contacts','calendar'], 'contacts'=>[],
        'questions'=>['consultations','contacts'], 'calendar'=>['consultations'],
        'reminders'=>['appointments','contacts'], 'integrations'=>['consultations'],
        'reports'=>['consultations']
    ];
    /** All declared recursive prerequisites, ordered before the dependent. */
    public static function activationPlan(string $module):array {
        if(!array_key_exists($module,self::DEPENDENCIES))throw new \InvalidArgumentException('Unbekanntes Modul.');
        $result=[];
        foreach(self::DEPENDENCIES[$module] as $required)$result=array_merge($result,self::activationPlan($required));
        return array_values(array_unique([...$result,$module]));
    }
    public static function missing(array $enabled,string $module):array {
        return array_values(array_filter(self::activationPlan($module),static fn($code)=>empty($enabled[$code])));
    }
    public static function effective(array $enabled,string $module): bool {
        if (!array_key_exists($module,self::DEPENDENCIES) || empty($enabled[$module])) return false;
        foreach (self::DEPENDENCIES[$module] as $dependency) {
            if (!self::effective($enabled,$dependency)) return false;
        }
        return true;
    }
    public static function enabled(\PDO $db,int $organizationId,string $module): bool {
        $q=$db->prepare('SELECT module_code,enabled FROM organization_modules WHERE organization_id=?');
        $q->execute([$organizationId]);
        return self::effective($q->fetchAll(\PDO::FETCH_KEY_PAIR),$module);
    }
}
