<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/ContactInput.php';
/** Immutable message; never sends or persists its contents. */
final class MailMessage {
    public readonly string $to;
    public function __construct(string $to,public readonly string $subject,public readonly string $text,public readonly ?string $calendar=null) {
        $this->to=ContactInput::email($to);
        if($subject===''||!mb_check_encoding($subject,'UTF-8')||mb_strlen($subject)>250||preg_match('/[\x00-\x1f\x7f]/u',$subject))throw new \InvalidArgumentException('Ungültiger Mailbetreff.');
        if(!mb_check_encoding($text,'UTF-8')||strlen($text)>50000||str_contains($text,"\0"))throw new \InvalidArgumentException('Ungültiger Mailtext.');
        if($calendar!==null&&(strlen($calendar)>50000||!str_starts_with($calendar,"BEGIN:VCALENDAR\r\n")))throw new \InvalidArgumentException('Ungültiger Kalenderanhang.');
    }
    public function mime(string $from,string $id):string {
        $from=ContactInput::email($from);
        if(!preg_match('/^[a-f0-9]{32,64}$/D',$id))throw new \InvalidArgumentException('Ungültige Nachrichten-ID.');
        $subject=mb_encode_mimeheader($this->subject,'UTF-8','B',"\r\n");
        $body=chunk_split(base64_encode($this->text),76,"\r\n");
        $h=['From: <'.$from.'>','To: <'.$this->to.'>','Subject: '.$subject,'Date: '.gmdate('D, d M Y H:i:s').' +0000','Message-ID: <'.$id.'@sprechstunden.invalid>','MIME-Version: 1.0'];
        if($this->calendar===null)return implode("\r\n",[...$h,'Content-Type: text/plain; charset=UTF-8','Content-Transfer-Encoding: base64'])."\r\n\r\n".$body;
        $boundary='sm_'.$id;
        return implode("\r\n",[...$h,'Content-Type: multipart/mixed; boundary="'.$boundary.'"'])."\r\n\r\n--".$boundary."\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".$body."--".$boundary."\r\nContent-Type: text/calendar; charset=UTF-8; method=PUBLISH; name=\"termin.ics\"\r\nContent-Disposition: attachment; filename=\"termin.ics\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($this->calendar),76,"\r\n")."--".$boundary."--\r\n";
    }
}
