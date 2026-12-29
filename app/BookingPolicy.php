<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Public booking deadlines and a persistent post-appointment buffer. No scheduling mutation outside the organization lock. */
final class BookingPolicy {
    public const DEFAULT=['lead_hours'=>0,'horizon_days'=>90,'buffer_minutes'=>0,'reminder_hours'=>24];
    public function __construct(private PortalStore $s){}
    public static function validated(array $fields):array {
        $limits=['lead_hours'=>[0,168],'horizon_days'=>[1,90],'buffer_minutes'=>[0,120],'reminder_hours'=>[0,168]];
        $result=[];
        foreach($limits as $key=>[$min,$max]){
            $raw=$fields[$key]??null;
            if(!is_int($raw)&&!is_string($raw))throw new \InvalidArgumentException('Ungültige Buchungsregel.');
            $value=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
            if($value===false)throw new \InvalidArgumentException('Buchungsregel außerhalb des zulässigen Bereichs.');
            $result[$key]=$value;
        }
        if($result['lead_hours']>=$result['horizon_days']*24)throw new \InvalidArgumentException('Vorlauf muss kürzer als der Buchungshorizont sein.');
        return $result;
    }
    public function get(int $type):array {
        $s=$this->s;$s->type($type);
        $r=$s->one('SELECT lead_hours,horizon_days,buffer_minutes,reminder_hours FROM type_booking_policies WHERE type_id=?',[$type]);
        return $r?array_map('intval',$r):self::DEFAULT;
    }
    public function save(int $type,array $fields):void {
        $s=$this->s;$s->requireRole('administrator','editor');$s->requireModule('consultations');$p=self::validated($fields);
        $s->transaction(function()use($s,$type,$p){
            $s->requireModule('consultations');$s->type($type,true);
            $s->run('INSERT INTO type_booking_policies(type_id,lead_hours,horizon_days,buffer_minutes,reminder_hours) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE lead_hours=VALUES(lead_hours),horizon_days=VALUES(horizon_days),buffer_minutes=VALUES(buffer_minutes),reminder_hours=VALUES(reminder_hours)',[$type,$p['lead_hours'],$p['horizon_days'],$p['buffer_minutes'],$p['reminder_hours']]);
            $s->audit('type.booking_policy','type',$type);
        });
    }
    public static function bufferedEnd(\DateTimeImmutable $end,int $minutes):\DateTimeImmutable {
        return $end->add(new \DateInterval('PT'.$minutes.'M'));
    }
    public function minutes(int $slot):int {
        return (int)($this->s->one('SELECT b.minutes FROM slot_buffers b JOIN consultation_slots s ON s.id=b.slot_id WHERE s.organization_id=? AND s.id=?',[$this->s->org,$slot])['minutes']??0);
    }
    public function available(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,int $minutes,int $except=0):bool {
        $s=$this->s;$end=self::bufferedEnd($end,$minutes);
        if(!$s->availability($advisor,$start,$end,$except))return false;
        return !$this->slotOverlap($advisor,$start,$end,$except);
    }
    /** End includes the requested buffer. Existing slots use their stored buffers. */
    public function slotOverlap(int $advisor,\DateTimeImmutable $start,\DateTimeImmutable $end,int $except=0):bool {
        $s=$this->s;
        return (bool)$s->one("SELECT sl.id FROM consultation_slots sl LEFT JOIN slot_buffers b ON b.slot_id=sl.id WHERE sl.organization_id=? AND sl.advisor_id=? AND sl.status<>'cancelled' AND sl.id<>? AND sl.starts_at<? AND DATE_ADD(sl.ends_at,INTERVAL COALESCE(b.minutes,0) MINUTE)>? LIMIT 1",[$s->org,$advisor,$except,PortalStore::utc($end),PortalStore::utc($start)]);
    }
    public static function allowed(array $p,int $start,int $end,int $now,bool $mapped=false):bool {
        $days=min($p['horizon_days'],$mapped?30:90);
        return $start>$now&&$start>=$now+$p['lead_hours']*3600&&$end>$start&&$end<=$now+$days*86400;
    }
    public static function reminderDue(array $p,int $start,int $now):?string {
        return $p['reminder_hours']===0?null:gmdate('Y-m-d H:i:s',max($now,$start-$p['reminder_hours']*3600));
    }
}
