<?php
declare(strict_types=1);
namespace SprechstundenManager;

final class Migrator {
    /** Upgrade only the kind check; no existing image record or file is rewritten.
     * Add the broader named check before removing the legacy narrower check.
     * Restart safe even if DDL committed just before the migration ledger write. */
    private static function extendOrganizationLogoKinds(\PDO $db):void {
        $versionQuery=$db->query('SELECT VERSION()');
        $maria=stripos((string)$versionQuery->fetchColumn(),'MariaDB')!==false;
        $versionQuery->closeCursor();
        $query=$maria
          ?"SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='portal_image_files'"
          :"SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON tc.CONSTRAINT_SCHEMA=cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME=cc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=DATABASE() AND tc.TABLE_NAME='portal_image_files' AND tc.CONSTRAINT_TYPE='CHECK'";
        $checkQuery=$db->query($query);
        $checks=$checkQuery->fetchAll(\PDO::FETCH_KEY_PAIR);
        $checkQuery->closeCursor();
        $name='sm_portal_image_kind_v2';
        if(!array_key_exists($name,$checks)){
            $db->exec("ALTER TABLE portal_image_files ADD CONSTRAINT sm_portal_image_kind_v2 CHECK (kind IN ('organization_logo','organization_logo_dark','internal_avatar','public_avatar'))");
        }elseif(!str_contains(strtolower($checks[$name]),"'organization_logo_dark'"))throw new \RuntimeException('Unexpected image kind constraint.');
        foreach($checks as $constraint=>$clause){
            if($constraint===$name)continue;
            $clause=strtolower($clause);
            if(!str_contains($clause,"'organization_logo'")||!str_contains($clause,"'internal_avatar'")||!str_contains($clause,"'public_avatar'")||str_contains($clause,"'organization_logo_dark'"))continue;
            $ident='`'.str_replace('`','``',$constraint).'`';
            $db->exec('ALTER TABLE portal_image_files DROP '.($maria?'CONSTRAINT ':'CHECK ').$ident);
        }
    }

    /** Calendar details from R08.61. Both DDL steps can be retried after interruption. */
    private static function extendCalendarPeriodDetails(\PDO $db):void {
        $column=$db->query("SELECT DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='calendar_periods' AND COLUMN_NAME='notes'");
        $info=$column->fetch(\PDO::FETCH_ASSOC);$column->closeCursor();
        if(!$info)$db->exec("ALTER TABLE calendar_periods ADD COLUMN notes VARCHAR(1000) NOT NULL DEFAULT ''");
        elseif($info['DATA_TYPE']!=='varchar'||(int)$info['CHARACTER_MAXIMUM_LENGTH']!==1000||$info['IS_NULLABLE']!=='NO')throw new \RuntimeException('Unexpected calendar period notes column.');
        $versionQuery=$db->query('SELECT VERSION()');
        $maria=stripos((string)$versionQuery->fetchColumn(),'MariaDB')!==false;
        $versionQuery->closeCursor();
        $query=$maria
            ?"SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='calendar_periods'"
            :"SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS tc JOIN information_schema.CHECK_CONSTRAINTS cc ON tc.CONSTRAINT_SCHEMA=cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME=cc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=DATABASE() AND tc.TABLE_NAME='calendar_periods' AND tc.CONSTRAINT_TYPE='CHECK'";
        $checkQuery=$db->query($query);$checks=$checkQuery->fetchAll(\PDO::FETCH_KEY_PAIR);$checkQuery->closeCursor();
        $name='sm_calendar_period_kind_v2';
        if(!array_key_exists($name,$checks))$db->exec("ALTER TABLE calendar_periods ADD CONSTRAINT sm_calendar_period_kind_v2 CHECK (kind IN ('school','special','company','bridge'))");
        else{
            $clause=strtolower($checks[$name]);
            foreach(['school','special','company','bridge'] as $kind)if(!str_contains($clause,"'".$kind."'"))throw new \RuntimeException('Unexpected calendar period kind constraint.');
        }
        foreach($checks as $constraint=>$clause){
            if($constraint===$name)continue;
            $clause=strtolower($clause);
            if(!str_contains($clause,"'school'")||!str_contains($clause,"'special'")||!str_contains($clause,"'company'")||str_contains($clause,"'bridge'"))continue;
            $ident='`'.str_replace('`','``',$constraint).'`';
            $db->exec('ALTER TABLE calendar_periods DROP '.($maria?'CONSTRAINT ':'CHECK ').$ident);
        }
    }

    /** Add the original contact fields without interpreting historic display names.
     * Each column and foreign key is safe to retry if the DDL committed before
     * the migration ledger write. */
    private static function extendContactDetails(\PDO $db):void {
        $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='contacts'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach([
            'first_name'=>"VARCHAR(190) NOT NULL DEFAULT ''",
            'last_name'=>"VARCHAR(190) NOT NULL DEFAULT ''",
            'source'=>"VARCHAR(24) NOT NULL DEFAULT 'unknown'",
            'owner_user_id'=>"BIGINT UNSIGNED NULL",
            'notes'=>"TEXT NULL"
        ] as $column=>$definition)if(!in_array($column,$columns,true))$db->exec('ALTER TABLE contacts ADD COLUMN '.$column.' '.$definition);
        $fk=$db->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='contacts' AND CONSTRAINT_NAME='sm_contact_owner'")->fetchColumn();
        if(!(int)$fk)$db->exec('ALTER TABLE contacts ADD CONSTRAINT sm_contact_owner FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE SET NULL');
    }

    /** Validate all shipped and applied checksums without mutating the database. */
    public static function pending(\PDO $db): array {
        $files = glob(dirname(__DIR__) . '/database/migrations/*.sql');
        if (!$files) throw new \RuntimeException('No migrations found');
        sort($files, SORT_STRING);
        $known = $db->query('SELECT version,checksum FROM schema_migrations')->fetchAll(\PDO::FETCH_KEY_PAIR);
        if (array_diff(array_keys($known), array_map('basename', $files))) throw new \RuntimeException('Unknown applied migration');
        $pending = [];
        foreach ($files as $file) {
            $version = basename($file);
            $checksum = hash_file('sha256', $file);
            if ($checksum === false) throw new \RuntimeException('Migration unreadable');
            if (isset($known[$version])) {
                if ($pending || !hash_equals($known[$version], $checksum)) throw new \RuntimeException('Applied migration checksum mismatch');
            } else $pending[] = $file;
        }
        return $pending;
    }

    /** Existing installations only. No DDL or data changes, even for an empty database. */
    public static function checkUpgrade(\PDO $db): array {
        $versions=$db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(\PDO::FETCH_COLUMN);
        if(($versions[0]??null)!=='001_core.sql')throw new \RuntimeException('Existing migration history required');
        $pending=self::pending($db);
        if(count($versions)+count($pending)!==47)throw new \RuntimeException('Incomplete migration set for R08.74');
        $orgs=$db->query('SELECT id FROM organizations LIMIT 2')->fetchAll(\PDO::FETCH_COLUMN);
        if(count($orgs)!==1)throw new \RuntimeException('Exactly one organization required');
        $admin=$db->prepare("SELECT 1 FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN roles r ON r.id=ur.role_id WHERE u.organization_id=? AND u.active=1 AND r.code='administrator' LIMIT 1");
        $admin->execute([$orgs[0]]);
        if(!$admin->fetchColumn())throw new \RuntimeException('Existing active administrator required');
        if(in_array('013_account_security.sql',$versions,true)){
            require_once __DIR__.'/MfaKey.php';
            require_once __DIR__.'/Totp.php';
            $key=null;
            foreach($db->query('SELECT user_id,encrypted_secret FROM user_mfa') as $credential){
                $key??=MfaKey::load(MfaKey::path());
                MfaKey::open($credential['encrypted_secret'],(int)$credential['user_id'],$key);
            }
        }
        if(in_array('017_image_files.sql',$versions,true)){
            require_once __DIR__.'/PortalImages.php';
            PortalImages::checkUpgradeFiles($db);
        }
        if(in_array('025_message_outbox.sql',$versions,true)){
            require_once __DIR__.'/MessageOutbox.php';
            MessageOutbox::checkUpgradeKey($db,(int)$orgs[0]);
        }
        if(in_array('046_personal_connections.sql',$versions,true)){
            require_once __DIR__.'/PortalStore.php';
            PersonalConnections::checkKeys($db,(int)$orgs[0]);
        }
        if(in_array('047_personal_mail.sql',$versions,true)){
            require_once __DIR__.'/PortalStore.php';
            PersonalMail::checkKeys($db,(int)$orgs[0]);
        }
        return $pending;
    }

    public static function apply(\PDO $db,bool $existingOnly=false): void {
        if ((int)$db->query("SELECT GET_LOCK('sm_migrate', 10)")->fetchColumn() !== 1) {
            throw new \RuntimeException('Migration lock unavailable');
        }
        try {
            if($existingOnly){
                $files=self::checkUpgrade($db);
            }else{
            $db->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(190) PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $files = self::pending($db);
            }
            foreach ($files as $file) {
                $version = basename($file);
                $sql = file_get_contents($file);
                if ($sql === false) throw new \RuntimeException('Migration unreadable');
                // Restricted format: simple, restart-safe DDL without embedded semicolons.
                foreach (explode(';', $sql) as $statement) {
                    if (trim($statement) !== '') $db->exec($statement);
                }
                if($version==='018_landingpage_records.sql'){
                    // Verify every migrated legacy record and snapshot before recording the migration as applied.
                    $missing=(int)$db->query('SELECT COUNT(*) FROM landing_pages o LEFT JOIN landing_page_records n ON n.id=o.type_id WHERE n.id IS NULL OR n.type_id<>o.type_id OR NOT (n.published_type_id <=> IF(o.published_json IS NULL,NULL,o.type_id)) OR NOT (BINARY n.draft_json <=> BINARY o.draft_json) OR NOT (BINARY n.published_json <=> BINARY o.published_json) OR NOT (n.published_at <=> o.published_at)')->fetchColumn();
                    $history=(int)$db->query('SELECT COUNT(*) FROM landing_versions o LEFT JOIN landing_page_versions n ON n.id=o.id WHERE n.id IS NULL OR n.page_id<>o.type_id OR n.type_id<>o.type_id OR n.organization_id<>o.organization_id OR n.actor_id<>o.actor_id OR NOT (BINARY n.published_json <=> BINARY o.published_json) OR NOT (n.published_at <=> o.published_at)')->fetchColumn();
                    if($missing||$history)throw new \RuntimeException('Landingpage migration verification failed.');
                }
                if($version==='019_independent_landingpages.sql'){
                    $invalid=(int)$db->query('SELECT COUNT(*) FROM landing_page_records l LEFT JOIN organizations o ON o.id=l.organization_id LEFT JOIN consultation_types t ON t.id=l.type_id LEFT JOIN consultation_types p ON p.id=l.published_type_id WHERE o.id IS NULL OR (l.type_id IS NOT NULL AND (t.id IS NULL OR t.organization_id<>l.organization_id)) OR (l.published_type_id IS NOT NULL AND (p.id IS NULL OR p.organization_id<>l.organization_id))')->fetchColumn();
                    if($invalid)throw new \RuntimeException('Landingpage organization migration verification failed.');
                }
                if($version==='020_open_session_plans.sql'){require_once __DIR__.'/OpenSessionPlans.php';OpenSessionPlans::migrateLegacy($db);}
                if($version==='039_organization_logo_variants.sql')self::extendOrganizationLogoKinds($db);
                if($version==='043_calendar_period_details.sql')self::extendCalendarPeriodDetails($db);
                if($version==='044_contact_details.sql')self::extendContactDetails($db);
                if($version==='045_occurrence_calendar_sequence.sql'){
                    $present=$db->query("SELECT DATA_TYPE,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='open_session_occurrences' AND COLUMN_NAME='calendar_sequence'")->fetch(\PDO::FETCH_ASSOC);
                    if($present&&($present['DATA_TYPE']!=='int'||!str_contains(strtolower($present['COLUMN_TYPE']),'unsigned')||$present['IS_NULLABLE']!=='NO'||(string)$present['COLUMN_DEFAULT']!=='0'))throw new \RuntimeException('Unexpected calendar revision column.');
                    if(!$present)$db->exec('ALTER TABLE open_session_occurrences ADD COLUMN calendar_sequence INT UNSIGNED NOT NULL DEFAULT 0');
                }
                $db->prepare('INSERT INTO schema_migrations (version,checksum) VALUES (?,?)')
                    ->execute([$version,hash('sha256',$sql)]);
            }
        } finally {
            $db->query("SELECT RELEASE_LOCK('sm_migrate')");
        }
    }
}
