<?php
declare(strict_types=1);
namespace SprechstundenManager;
require_once __DIR__.'/PortalView.php';
/**
 * A bounded page of the full authorized database result, using the existing
 * V::table layout. SQL expressions and the source are fixed by the caller;
 * no request value may supply SQL identifiers, clauses or expressions.
 */
final class PortalTablePage {
    public function __construct(private PortalStore $s){}
    public function labels(string $expression,array $labels):string {
        // Both the expression and labels come from application constants;
        // use PDO quoting so punctuation and German characters stay literal.
        $sql='CASE '.$expression;
        foreach($labels as $key=>$label)$sql.=' WHEN '.$this->s->db->quote((string)$key).' THEN '.$this->s->db->quote((string)$label);
        return $sql.' ELSE '.$expression.' END';
    }
    /**
     * Render/search the same local date and wall-clock time as PHP even on
     * shared MariaDB installations without populated time-zone tables.
     * Both bounds come from the already authorized source.
     */
    public function localTimestamp(string $column,?string $first,?string $last,\DateTimeZone $zone):string {
        if($first===null||$last===null)return $column;
        $a=PortalStore::fromUtc($first);$b=PortalStore::fromUtc($last);
        $transitions=$zone->getTransitions($a->getTimestamp(),$b->getTimestamp()+1);
        if(!$transitions)return 'TIMESTAMPADD(SECOND,'.(int)$zone->getOffset($a).','.$column.')';
        $offset=(string)(int)$transitions[0]['offset'];
        if(count($transitions)>1){
            $case='CASE';
            foreach(array_reverse(array_slice($transitions,1)) as $transition){
                $case.=' WHEN '.$column.'>='.$this->s->db->quote(gmdate('Y-m-d H:i:s',(int)$transition['ts'])).' THEN '.(int)$transition['offset'];
            }
            $offset=$case.' ELSE '.$offset.' END';
        }
        return 'TIMESTAMPADD(SECOND,'.$offset.','.$column.')';
    }
    private static function date(string $value):string {
        if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[1]<1000||(int)$m[1]>9998)return '';
        return $value;
    }
    /** The source must start with the tenant parameter, followed only by caller-defined authorization parameters, and have a stable unique tie-order. */
    public function panel(string $page,string $scope,string $title,array $headers,string $source,array $columns,array $filters,callable $cells,array $quick=[],?string $dateColumn=null,string $defaultOrder='x.id DESC',string $tieOrder='x.id DESC',array $scopeArgs=[],array $roles=['administrator'],?\DateTimeZone $dateTimezone=null,string $actions='',string $description='',array $searchColumns=[],array $routeParams=[],string $beforeTable=''):string {
        $s=$this->s;$s->requireRole(...$roles);$baseArgs=[$s->org,...$scopeArgs];
        $active=($filters['scope']??null)===$scope&&($filters['reset']??null)!=='1';
        $get=static fn(string $k):string=>$active&&is_string($filters[$k]??null)?$filters[$k]:'';
        $route=' FROM ('.$source.') x';
        $total=(int)$s->one('SELECT COUNT(*) n'.$route,$baseArgs)['n'];
        $allowed=array_map('strval',array_keys($columns));
        $searchFields=array_replace($columns,array_intersect_key($searchColumns,$columns));
        $normalized=array_map(static fn(string $field):string=>'CONVERT('.$field.' USING utf8mb4) COLLATE utf8mb4_unicode_ci',$searchFields);
        $needle='CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci';
        $query=mb_substr(trim($get('q')),0,250);$column=$get('column');$contains=mb_substr(trim($get('contains')),0,250);
        if(!in_array($column,$allowed,true))$column='';
        $where=' WHERE 1=1';$args=$baseArgs;
        if($query!==''){$where.=" AND LOCATE(".$needle.",CONCAT_WS(' ', ".implode(', ',$normalized)."))>0";$args[]=$query;}
        if($column!==''&&$contains!==''){$where.=' AND LOCATE('.$needle.','.$normalized[(int)$column].')>0';$args[]=$contains;}
        $options=[];$selected=[];$requested=$active&&is_array($filters['quick']??null)?$filters['quick']:[];
        foreach($quick as $idx){
            $values=$s->rows('SELECT DISTINCT '.$columns[$idx].' AS label'.$route,$baseArgs);
            $options[$idx]=array_values(array_filter(array_map('strval',array_column($values,'label')),static fn(string $v):bool=>$v!==''));
            $value=is_string($requested[$idx]??null)?$requested[$idx]:'';
            // The final matching row can disappear while a filtered page is open.
            // Retain that filter until reset instead of silently showing unrelated rows.
            if($value!==''&&!in_array($value,$options[$idx],true)){
                if(strlen($value)>2048||!preg_match('//u',$value)){$where.=' AND 1=0';continue;}
                $options[$idx][]=$value;
            }
            if($value!==''){$selected[$idx]=$value;$where.=' AND CONVERT('.$columns[$idx].' USING utf8mb4) COLLATE utf8mb4_unicode_ci='.$needle;$args[]=$value;}
        }
        // Interpret inclusive calendar dates in the zone used by the table.
        // Historical UTC tables keep UTC; locally displayed appointments use the organization zone.
        $from=$dateColumn?self::date($get('from')):'';$to=$dateColumn?self::date($get('to')):'';
        $error='';
        if($contains!==''&&$column===''){
            $error='Bitte wählen Sie für „Enthält“ eine Spalte aus.';
            $where.=' AND 1=0';
        }
        if($dateColumn&&(($get('from')!==''&&$from==='')||($get('to')!==''&&$to==='')||($from!==''&&$to!==''&&$from>$to))){
            $error='Bitte einen gültigen Zeitraum eingeben. Das Bis-Datum darf nicht vor dem Von-Datum liegen.';
            // Never replace an invalid range with an unbounded result. Keep valid values for correction.
            $where.=' AND 1=0';
        }
        $utc=new \DateTimeZone('UTC');$zone=$dateTimezone??$utc;
        if($from!==''){$where.=' AND '.$dateColumn.'>=?';$args[]=(new \DateTimeImmutable($from.' 00:00:00',$zone))->setTimezone($utc)->format('Y-m-d H:i:s');}
        if($to!==''){$where.=' AND '.$dateColumn.'<?';$args[]=(new \DateTimeImmutable($to.' 00:00:00',$zone))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');}
        $matched=(int)$s->one('SELECT COUNT(*) n'.$route.$where,$args)['n'];
        $sort=$get('sort');if(!in_array($sort,$allowed,true))$sort='';
        $direction=$get('direction')==='asc'?'asc':'desc';
        if(preg_match('/^([0-9]+)\.(asc|desc)$/D',$get('order'),$order)&&in_array($order[1],$allowed,true)){$sort=$order[1];$direction=$order[2];}
        $order=$sort===''?$defaultOrder:$columns[(int)$sort].' '.strtoupper($direction).','.$tieOrder;
        $size=50;$pages=max(1,(int)ceil($matched/$size));$current=max(1,min($pages,(int)$get('p')));
        $rows=$s->rows('SELECT x.*'.$route.$where.' ORDER BY '.$order.' LIMIT '.$size.' OFFSET '.(($current-1)*$size),$args);
        $server=['id'=>$page.'-'.$scope,'query'=>['page'=>$page,'scope'=>$scope,'q'=>$query,'column'=>$column,'contains'=>$contains,'quick'=>$selected,'from'=>$from,'to'=>$to,'sort'=>$sort,'direction'=>$direction],'routeParams'=>$routeParams,'quick'=>$options,'total'=>$total,'matched'=>$matched,'size'=>$size,'page'=>$current];
        return PortalView::panel($title,$beforeTable.($error!==''?'<p class="notice error" role="alert">'.PortalView::e($error).'</p>':'').PortalView::table($headers,array_map($cells,$rows),$server),$actions,$description);
    }
}
