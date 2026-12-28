<?php
declare(strict_types=1);
namespace SprechstundenManager;
/** Internal notes and prepared replies are deliberately not published/sent. */
final class QuestionWorkflow {
    public function __construct(private PortalStore $s){}
    public function question(int $id):array{
        $s=$this->s;$s->requireRole('administrator','advisor');$s->requireModule('questions');
        $q=$s->one('SELECT q.*,a.advisor_id,c.display_name,c.email,c.company,t.name type_name,ct.name topic_name,qo.occurrence_id,oo.starts_at occurrence_starts,oo.ends_at occurrence_ends,oo.cancelled occurrence_cancelled,op.status occurrence_status FROM questions q JOIN contacts c ON c.id=q.contact_id AND c.organization_id=q.organization_id JOIN consultation_types t ON t.id=q.type_id AND t.organization_id=q.organization_id LEFT JOIN question_assignments a ON a.question_id=q.id LEFT JOIN question_topics qt ON qt.question_id=q.id LEFT JOIN consultation_topics ct ON ct.id=qt.topic_id AND ct.organization_id=q.organization_id LEFT JOIN question_occurrences qo ON qo.question_id=q.id LEFT JOIN open_session_occurrences oo ON oo.id=qo.occurrence_id LEFT JOIN open_session_plans op ON op.id=oo.plan_id AND op.organization_id=q.organization_id WHERE q.organization_id=? AND q.id=?',[$s->org,$id])??throw new \InvalidArgumentException('Frage fehlt.');
        if(!$s->role('administrator')&&(int)$q['advisor_id']!==$s->actor())throw new PortalDenied('Nur zugewiesene Fragen.');
        return $q;
    }
    public function delete(int $id):void {
        $s=$this->s;$s->requireRole('administrator');
        $s->transaction(function()use($s,$id){
            $q=$this->question($id);PrivacyRetention::requireNoHold($s,'contact',(int)$q['contact_id']);
            if(PrivacyRetention::placeholder($s,(int)$q['contact_id']))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            if($s->one("SELECT id FROM message_outbox WHERE organization_id=? AND kind='question_reply' AND entity_id=? LIMIT 1",[$s->org,$id]))throw new \InvalidArgumentException('Zustellungshistorie vorhanden. Frage abschließen und Aufbewahrungsregeln anwenden.');
            if($this->notesPage($id)['total']>0||$this->draft($id))throw new \InvalidArgumentException('Diese Frage enthält Notizen oder einen Antwortentwurf. Bitte abschließen, um die Bearbeitungshistorie zu erhalten.');
            foreach(['question_topics','question_assignments'] as $table)$s->run('DELETE FROM '.$table.' WHERE question_id=?',[$id]);
            $s->run('DELETE FROM questions WHERE organization_id=? AND id=?',[$s->org,$id]);$s->audit('question.deleted','question',$id);
        });
    }
    public function note(int $id,string $body):int {
        $s=$this->s;$body=PortalStore::text($body,10000);
        return $s->transaction(function()use($s,$id,$body){
            $q=$this->question($id);if(PrivacyRetention::placeholder($s,(int)$q['contact_id']))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            $s->run('INSERT INTO question_notes(question_id,actor_id,note_body) VALUES(?,?,?)',[$id,$s->actor(),$body]);$note=$s->id();$s->audit('question.note_added','question',$id);return $note;
        });
    }
    public static function answerVersion(array $q,?array $draft):string {
        return hash('sha256',json_encode([$q['id'],$q['contact_id'],$q['email'],$q['subject'],$q['body'],$draft['draft_body']??null,$draft['state']??null],JSON_THROW_ON_ERROR));
    }
    private static function checkAnswerVersion(array $q,?array $draft,?string $expected):void {
        if($expected!==null&&!hash_equals(self::answerVersion($q,$draft),$expected))
            throw new \InvalidArgumentException('Frage, Empfänger oder Antwort wurden geändert. Bitte den aktuellen Stand prüfen. Es wurde nichts gespeichert oder versendet.');
    }
    public function answer(int $id,string $body,bool $prepared,?string $expected=null):void {
        $s=$this->s;$body=PortalStore::text($body,10000);
        $s->transaction(function()use($s,$id,$body,$prepared,$expected){
            $q=$this->question($id);if(PrivacyRetention::placeholder($s,(int)$q['contact_id']))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');
            if($expected!==null)self::checkAnswerVersion($q,$this->draft($id),$expected);
            $s->run('INSERT INTO question_answers(question_id,actor_id,draft_body,state) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE actor_id=VALUES(actor_id),draft_body=VALUES(draft_body),state=VALUES(state),updated_at=UTC_TIMESTAMP()',[$id,$s->actor(),$body,$prepared?'prepared':'draft']);
            $s->audit($prepared?'question.answer_prepared':'question.answer_draft','question',$id);
        });
    }
    public function send(int $id,?string $expected=null):void {
        $s=$this->s;$s->transaction(function()use($s,$id,$expected){
            $q=$this->question($id);if(PrivacyRetention::placeholder($s,(int)$q['contact_id']))throw new PortalDenied('Anonymisierte Historie ist schreibgeschützt.');$draft=$this->draft($id);
            self::checkAnswerVersion($q,$draft,$expected);
            if(!$draft||$draft['state']!=='prepared')throw new \InvalidArgumentException('Bitte Antwort zuerst zur Zustellung vorbereiten.');
            $outbox=new MessageOutbox($s);
            if(!$outbox->configured())throw new \InvalidArgumentException('E-Mail-Versand noch nicht freigegeben oder öffentliche URL fehlt.');
            if(!$outbox->queue('question_reply',$id,$q['email'],'Antwort auf Ihre Frage: '.mb_substr(preg_replace('/[\r\n\x00-\x1f]/',' ',$q['subject']),0,200),$draft['draft_body'],hash('sha256',$draft['draft_body'])))throw new \InvalidArgumentException('Diese Antwort wurde bereits zur Zustellung vorgemerkt. Versandstatus prüfen.');
            $s->audit('question.answer_queued','question',$id);
        });
    }
    private const NOTE_SOURCE="SELECT n.note_body,n.created_at,COALESCE(p.public_name,'Team') actor_name FROM question_notes n JOIN questions q ON q.id=n.question_id LEFT JOIN users u ON u.id=n.actor_id AND u.organization_id=q.organization_id LEFT JOIN advisor_profiles p ON p.user_id=u.id WHERE q.organization_id=? AND n.question_id=? ORDER BY n.id DESC";
    public function notes(int $id):array {
        $this->question($id);
        return $this->s->rows(self::NOTE_SOURCE,[$this->s->org,$id]);
    }
    /** The record uses bounded result pages, not an inaccessible 200-note prefix. */
    public function notesPage(int $id,int $requested=1):array {
        $this->question($id);$s=$this->s;$size=50;
        $total=(int)$s->one('SELECT COUNT(*) n FROM question_notes n JOIN questions q ON q.id=n.question_id WHERE q.organization_id=? AND n.question_id=?',[$s->org,$id])['n'];
        $pages=max(1,(int)ceil($total/$size));$page=max(1,min($pages,$requested));
        $rows=$s->rows(self::NOTE_SOURCE.' LIMIT '.$size.' OFFSET '.(($page-1)*$size),[$s->org,$id]);
        return ['notes'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages,'size'=>$size];
    }
    public function draft(int $id):?array{$this->question($id);return $this->s->one('SELECT draft_body,state,updated_at FROM question_answers WHERE question_id=?',[$id]);}
}
