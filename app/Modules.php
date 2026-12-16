<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class Modules {
    private const DEPENDENCIES = [
        'consultations'=>[], 'appointments'=>['consultations'], 'contacts'=>[],
        'questions'=>['consultations','contacts'], 'calendar'=>['appointments'],
        'reminders'=>['appointments','contacts'], 'integrations'=>['calendar'],
        'reports'=>['consultations']
    ];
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
