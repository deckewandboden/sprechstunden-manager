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
    private static function date(string $value):string {
        if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[1]<1000||(int)$m[1]>9998)return '';
        return $value;
    }
    /** The source must have exactly one tenant parameter, and a stable unique tie-order. */
    public function panel(string $page,string $scope,string $title,array $headers,string $source,array $columns,array $filters,callable $cells,array $quick=[],?string $dateColumn=null,string $defaultOrder='x.id DESC',string $tieOrder='x.id DESC'):string {
        $s=$this->s;$s->requireRole('administrator');
        $active=($filters['scope']??null)===$scope&&($filters['reset']??null)!=='1';
        $get=static fn(string $k):string=>$active&&is_string($filters[$k]??null)?$filters[$k]:'';
        $route=' FROM ('.$source.') x';
        $total=(int)$s->one('SELECT COUNT(*) n'.$route,[$s->org])['n'];
        $allowed=array_map('strval',array_keys($columns));
        $normalized=array_map(static fn(string $field):string=>'CONVERT('.$field.' USING utf8mb4) COLLATE utf8mb4_unicode_ci',$columns);
        $needle='CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci';
        $query=mb_substr(trim($get('q')),0,250);$column=$get('column');$contains=mb_substr(trim($get('contains')),0,250);
        if(!in_array($column,$allowed,true))$column='';
        $where=' WHERE 1=1';$args=[$s->org];
        if($query!==''){$where.=" AND LOCATE(".$needle.",CONCAT_WS(' ', ".implode(', ',$normalized)."))>0";$args[]=$query;}
        if($column!==''&&$contains!==''){$where.=' AND LOCATE('.$needle.','.$normalized[(int)$column].')>0';$args[]=$contains;}
        $options=[];$selected=[];$requested=$active&&is_array($filters['quick']??null)?$filters['quick']:[];
        foreach($quick as $idx){
            $values=$s->rows('SELECT DISTINCT '.$columns[$idx].' AS label'.$route,[$s->org]);
            $options[$idx]=array_values(array_filter(array_map('strval',array_column($values,'label')),static fn(string $v):bool=>$v!==''));
            $value=is_string($requested[$idx]??null)?$requested[$idx]:'';
            if($value!==''&&in_array($value,$options[$idx],true)){$selected[$idx]=$value;$where.=' AND '.$normalized[$idx].'='.$needle;$args[]=$value;}
        }
        // These audit/history dates are presented as UTC. Compare against
        // inclusive whole dates in that same zone, not the viewer's time zone.
        $from=$dateColumn?self::date($get('from')):'';$to=$dateColumn?self::date($get('to')):'';
        if($from!==''){$where.=' AND '.$dateColumn.'>=?';$args[]=$from.' 00:00:00';}
        if($to!==''){$where.=' AND '.$dateColumn.'<?';$args[]=(new \DateTimeImmutable($to,new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d').' 00:00:00';}
        $matched=(int)$s->one('SELECT COUNT(*) n'.$route.$where,$args)['n'];
        $sort=$get('sort');if(!in_array($sort,$allowed,true))$sort='';
        $direction=$get('direction')==='asc'?'asc':'desc';
        if(preg_match('/^([0-9]+)\.(asc|desc)$/D',$get('order'),$order)&&in_array($order[1],$allowed,true)){$sort=$order[1];$direction=$order[2];}
        $order=$sort===''?$defaultOrder:$columns[(int)$sort].' '.strtoupper($direction).','.$tieOrder;
        $size=50;$pages=max(1,(int)ceil($matched/$size));$current=max(1,min($pages,(int)$get('p')));
        $rows=$s->rows('SELECT x.*'.$route.$where.' ORDER BY '.$order.' LIMIT '.$size.' OFFSET '.(($current-1)*$size),$args);
        $server=['id'=>$page.'-'.$scope,'query'=>['page'=>$page,'scope'=>$scope,'q'=>$query,'column'=>$column,'contains'=>$contains,'quick'=>$selected,'from'=>$from,'to'=>$to,'sort'=>$sort,'direction'=>$direction],'quick'=>$options,'total'=>$total,'matched'=>$matched,'size'=>$size,'page'=>$current];
        return PortalView::panel($title,PortalView::table($headers,array_map($cells,$rows),$server));
    }
}
