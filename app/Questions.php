<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class Questions {
    public static function create(\PDO $db,int $org,int $contact,int $type,string $subject,string $body): int {
        $subject=trim($subject); $body=trim($body);
        if ($subject==='' || mb_strlen($subject)>190 || $body==='' || mb_strlen($body)>10000) throw new \InvalidArgumentException('Invalid question');
        $q=$db->prepare('INSERT INTO questions (organization_id,contact_id,type_id,subject,body) SELECT c.organization_id,c.id,t.id,?,? FROM contacts c JOIN consultation_types t ON t.organization_id=c.organization_id WHERE c.organization_id=? AND c.id=? AND t.id=? AND t.active=1');
        $q->execute([$subject,$body,$org,$contact,$type]);
        if ($q->rowCount()!==1) throw new \RuntimeException('Contact or consultation type unavailable');
        return (int)$db->lastInsertId();
    }
}
