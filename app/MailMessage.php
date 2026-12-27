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
    /** Both the actual HTML part and the in-app preview use this escaped
     * renderer. No user-provided HTML, remote image or tracking resource is
     * accepted. Preview links are visually identical but non-interactive. */
    public function htmlBody(bool $activeLinks=true):string {
        $escape=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $parts=preg_split('~(https://[^\\s<>"\']+)~iu',$this->text,-1,PREG_SPLIT_DELIM_CAPTURE);
        $body='';
        foreach($parts as $index=>$part){
            if($index%2===0){$body.=nl2br($escape($part),false);continue;}
            $url=rtrim($part,'.,;:!?)]}');$suffix=substr($part,strlen($url));$parsed=parse_url($url);
            if(filter_var($url,FILTER_VALIDATE_URL)!==false&&is_array($parsed)&&strtolower($parsed['scheme']??'')==='https'&&!empty($parsed['host'])&&!isset($parsed['user'])&&!isset($parsed['pass'])){
                $label=$escape($url);$style=' style="color:#1769d2;text-decoration:underline;overflow-wrap:anywhere;word-break:break-word"';
                $body.=($activeLinks?'<a'.$style.' href="'.$label.'">'.$label.'</a>':'<span'.$style.'>'.$label.'</span>').$escape($suffix);
            }else $body.=$escape($part);
        }
        return '<div class="sm-mail-html" style="background:#f2f6fa;padding:16px;color:#172033;font:15px/1.6 Arial,sans-serif;overflow-wrap:anywhere;word-break:break-word"><div style="box-sizing:border-box;max-width:640px;margin:0 auto;background:#ffffff;border:1px solid #d7e1ee;border-top:4px solid #1769d2;border-radius:8px;padding:24px"><h2 style="margin:0 0 18px;font:700 22px/1.3 Arial,sans-serif;color:#101828">'.$escape($this->subject).'</h2><div class="sm-mail-text" style="margin:0;color:#172033;font:15px/1.6 Arial,sans-serif">'.$body.'</div></div></div>';
    }
    public function html():string {
        return '<!doctype html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body style="margin:0;background:#f2f6fa">'.$this->htmlBody().'</body></html>';
    }
    public function mime(string $from,string $id):string {
        $from=ContactInput::email($from);
        if(!preg_match('/^[a-f0-9]{32,64}$/D',$id))throw new \InvalidArgumentException('Ungültige Nachrichten-ID.');
        $subject=mb_encode_mimeheader($this->subject,'UTF-8','B',"\r\n");
        $body=chunk_split(base64_encode($this->text),76,"\r\n");
        $html=chunk_split(base64_encode($this->html()),76,"\r\n");
        $h=['From: <'.$from.'>','To: <'.$this->to.'>','Subject: '.$subject,'Date: '.gmdate('D, d M Y H:i:s').' +0000','Message-ID: <'.$id.'@sprechstunden.invalid>','MIME-Version: 1.0'];
        $alternative='sma_'.$id;
        $alternativeType='Content-Type: multipart/alternative; boundary="'.$alternative.'"';
        $parts="--".$alternative."\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".$body."--".$alternative."\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".$html."--".$alternative."--\r\n";
        if($this->calendar===null)return implode("\r\n",[...$h,$alternativeType])."\r\n\r\n".$parts;
        $boundary='sm_'.$id;
        return implode("\r\n",[...$h,'Content-Type: multipart/mixed; boundary="'.$boundary.'"'])."\r\n\r\n--".$boundary."\r\n".$alternativeType."\r\n\r\n".$parts."--".$boundary."\r\nContent-Type: text/calendar; charset=UTF-8; method=PUBLISH; name=\"termin.ics\"\r\nContent-Disposition: attachment; filename=\"termin.ics\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($this->calendar),76,"\r\n")."--".$boundary."--\r\n";
    }
}
