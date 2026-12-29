<?php
declare(strict_types=1);
namespace SprechstundenManager;
final class CalendarRules {
    /** Preserve the original calendar focus only while the appointment is visible. */
    public static function returnFocus(\DateTimeImmutable $day,bool $weekly,mixed $focus):string {
        $format=$weekly?'Y-m-d':'Y-m';
        $fallback=$day->format($format);
        if(!is_string($focus)||!preg_match($weekly?'/^\d{4}-\d{2}-\d{2}$/D':'/^\d{4}-\d{2}$/D',$focus))return $fallback;
        $date=\DateTimeImmutable::createFromFormat('!'.$format,$focus,$day->getTimezone());
        if(!$date||$date->format($format)!==$focus||(int)$date->format('Y')<2000||(int)$date->format('Y')>2100)return $fallback;
        $start=$date->modify('monday this week');
        return $day>=$start&&$day<$start->modify($weekly?'+7 days':'+42 days')?$focus:$fallback;
    }
    public static function timezone(string $name): \DateTimeZone {
        if (!in_array($name,\DateTimeZone::listIdentifiers(),true) && $name!=='UTC') throw new \InvalidArgumentException('Invalid timezone');
        return new \DateTimeZone($name);
    }
    public static function local(string $date,string $time,string $zone): \DateTimeImmutable {
        $tz=self::timezone($zone);
        $value=$date.' '.$time;
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i',$value,$tz);
        if (!$d || $d->format('Y-m-d H:i')!==$value) throw new \InvalidArgumentException('Invalid local time');
        $stamp=$d->getTimestamp();
        $transitions=$tz->getTransitions($stamp-86400,$stamp+86400);
        if ($transitions) {
            $previous=$transitions[0]['offset'];
            foreach (array_slice($transitions,1) as $t) {
                $delta=$previous-$t['offset'];
                if ($delta>0 && $stamp >= $t['ts']-$delta && $stamp < $t['ts']+$delta) throw new \InvalidArgumentException('Ambiguous local time');
                $previous=$t['offset'];
            }
        }
        return $d;
    }
    public static function overlaps(\DateTimeImmutable $a,\DateTimeImmutable $b,\DateTimeImmutable $c,\DateTimeImmutable $d): bool {
        if ($a >= $b || $c >= $d) throw new \InvalidArgumentException('Invalid interval');
        return $a < $d && $b > $c;
    }
    public static function duration(int $minutes): int {
        if ($minutes<5 || $minutes>480) throw new \InvalidArgumentException('Die Dauer muss zwischen 5 und 480 Minuten liegen.');
        return $minutes;
    }
    public static function available(\DateTimeImmutable $start,\DateTimeImmutable $end,array $windows,array $blocked): bool {
        if ($start >= $end) return false;
        $inside=false;
        foreach ($windows as [$a,$b]) if ($a <= $start && $end <= $b) $inside=true;
        if (!$inside) return false;
        foreach ($blocked as [$a,$b]) if (self::overlaps($start,$end,$a,$b)) return false;
        return true;
    }
    public static function generate(\DateTimeImmutable $start,\DateTimeImmutable $end,int $minutes,array $blocked=[]): array {
        self::duration($minutes);
        if ($end <= $start || $end->getTimestamp()-$start->getTimestamp()>86400) throw new \InvalidArgumentException('Invalid generation window');
        $result=[];
        for ($a=$start;$a<$end;$a=$b) {
            $b=$a->add(new \DateInterval('PT'.$minutes.'M'));
            if ($b>$end) break;
            if (self::available($a,$b,[[$start,$end]],$blocked)) $result[]=[$a,$b];
        }
        return $result;
    }
}
