<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__."/ContactInput.php";
/** No network. A portable calendar export and a pure Graph request plan. */
final class CalendarInvitation {
    private static function clean(string $s,int $max=1000):string {
        if(!mb_check_encoding($s,'UTF-8')||mb_strlen($s)>$max||str_contains($s,"\0"))throw new \InvalidArgumentException('Ungültiger Kalendertext.');
        return $s;
    }
    private static function escape(string $s):string {
        return str_replace(["\\",";",",","\r\n","\r","\n"],["\\\\","\\;","\\,","\\n","\\n","\\n"],self::clean($s));
    }
    /** RFC 5545 lines folded by octets without splitting UTF-8 bytes. */
    public static function fold(string $line):string {
        $parts=[];$max=75;
        while(strlen($line)>$max){
            $cut=$max;
            while($cut>0&&(ord($line[$cut])&0xC0)===0x80)$cut--;
            if($cut===0)throw new \InvalidArgumentException('Ungültiger Kalendertext.');
            $parts[]=substr($line,0,$cut);$line=substr($line,$cut);$max=74;
        }
        $parts[]=$line;return implode("\r\n ",$parts);
    }
    public static function ics(string $uid,int $revision,string $title,\DateTimeImmutable $start,\DateTimeImmutable $end,bool $cancelled=false,?\DateTimeImmutable $stamp=null):string {
        if(!preg_match('/^[a-f0-9]{64}$/D',$uid)||$revision<0||$end<=$start)throw new \InvalidArgumentException('Ungültiger Termin.');
        $utc=new \DateTimeZone('UTC');$format=static fn(\DateTimeImmutable $d)=>$d->setTimezone($utc)->format('Ymd\THis\Z');
        $lines=['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//SprechstundenManager//Calendar export//DE','CALSCALE:GREGORIAN','METHOD:PUBLISH','BEGIN:VEVENT','UID:'.$uid.'@sprechstunden.invalid','DTSTAMP:'.$format($stamp??new \DateTimeImmutable('now',$utc)),'DTSTART:'.$format($start),'DTEND:'.$format($end),'SEQUENCE:'.$revision,'SUMMARY:'.self::escape($title),'STATUS:'.($cancelled?'CANCELLED':'CONFIRMED'),'END:VEVENT','END:VCALENDAR'];
        return implode("\r\n",array_map([self::class,'fold'],$lines))."\r\n";
    }
    /** Future adapter payload only: no caller can transmit it through this class. */
    public static function graphPlan(string $uid,string $mailbox,string $recipient,string $title,\DateTimeImmutable $start,\DateTimeImmutable $end,bool $teams):array {
        if(!preg_match('/^[a-f0-9]{64}$/D',$uid)||$end<=$start)throw new \InvalidArgumentException('Ungültige Kalenderplanung.');
        $mailbox=ContactInput::email($mailbox);$recipient=ContactInput::email($recipient);
        $utc=new \DateTimeZone('UTC');$fmt=static fn(\DateTimeImmutable $d)=>['dateTime'=>$d->setTimezone($utc)->format('Y-m-d\TH:i:s'),'timeZone'=>'UTC'];
        $transaction=substr($uid,0,8).'-'.substr($uid,8,4).'-'.substr($uid,12,4).'-'.substr($uid,16,4).'-'.substr($uid,20,12);
        $body=['subject'=>self::clean($title,190),'body'=>['contentType'=>'text','content'=>'Sprechstundentermin'],'start'=>$fmt($start),'end'=>$fmt($end),'attendees'=>[['emailAddress'=>['address'=>$recipient],'type'=>'required']],'transactionId'=>$transaction,'isOnlineMeeting'=>$teams];
        if($teams)$body['onlineMeetingProvider']='teamsForBusiness';
        return ['method'=>'POST','path'=>'/v1.0/users/'.rawurlencode($mailbox).'/calendar/events','body'=>$body,'dispatch'=>'blocked_pending_live_approval'];
    }
}
