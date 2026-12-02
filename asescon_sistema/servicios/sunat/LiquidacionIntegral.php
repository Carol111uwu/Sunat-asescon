<?php
declare(strict_types=1);
require_once __DIR__.'/../../modelos/sunat/RepositorioLecturaSire.php';
require_once __DIR__.'/../../modelos/sunat/Liquidacion.php';
require_once __DIR__.'/PeriodosSire.php';
require_once __DIR__.'/InspectorArchivosSire.php';
require_once __DIR__.'/ServicioSireSunat.php';

final class LiquidacionIntegral {
    public const CAMPOS = ['credito_compras'=>'Crédito fiscal aplicable del mes','credito_fiscal_anterior'=>'Crédito fiscal anterior','percepciones_mes'=>'Percepciones del mes','percepciones_anterior'=>'Percepciones anteriores','retenciones_mes'=>'Retenciones del mes','retenciones_anterior'=>'Retenciones anteriores','saldo_anterior'=>'Saldo anterior de renta','itan_aplicado'=>'ITAN aplicado a renta','essalud'=>'EsSalud','renta_quinta'=>'Renta de quinta','onp'=>'ONP','itan'=>'ITAN por pagar','otros'=>'Otros tributos'];
    public const CABECERAS = ['Tipo','Serie','Correlativo','Fecha','RUC / documento','Razón social','Base imponible (S/)','IGV (S/)','Exon./Inaf. (S/)','Total (S/)','Moneda original','T. cambio'];
    public function __construct(private mysqli $db){}
    public static function esquema(): string {return 'CREATE TABLE IF NOT EXISTS liquidacion_renta_anual (id_cliente INT NOT NULL, anio SMALLINT NOT NULL, tasa DECIMAL(9,6) NOT NULL, metodo VARCHAR(24) NOT NULL, nota VARCHAR(500) NOT NULL DEFAULT \'\', actualizado TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY(id_cliente,anio)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';}
    public static function esquemaMensual(): string {return "CREATE TABLE IF NOT EXISTS liquidacion_integral_mensual (id_cliente INT NOT NULL, periodo CHAR(6) NOT NULL, datos LONGTEXT NOT NULL, estado VARCHAR(20) NOT NULL, actualizado TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY(id_cliente,periodo)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";}
    public function tasa(int $id, int $anio): ?array {
        $s=$this->db->prepare('SELECT tasa,metodo,nota FROM liquidacion_renta_anual WHERE id_cliente=? AND anio=?');$s->bind_param('ii',$id,$anio);$s->execute();$r=$s->get_result()->fetch_assoc();$s->close();return $r?:null;
    }
    // Valor de trabajo inicial, no una tasa tributaria determinada automáticamente.
    public static function tasaPropuesta(?array $tasa):array {
        return $tasa ?? ['tasa'=>'1.000000','metodo'=>'porcentaje','nota'=>'Valor inicial de interfaz; confirmar la tasa aplicable.','provisional'=>true];
    }
    public function guardarTasa(int $id,int $anio,array $p):void {
        if($anio<2021||$anio>(int)PeriodosSire::ahoraPeru()->format('Y'))throw new DomainException('Año inválido.');
        $t=trim((string)($p['tasa']??''));$m=(string)($p['metodo']??'');$n=trim((string)($p['nota']??''));
        if(!preg_match('/^\d{1,3}(?:\.\d{1,6})?$/D',$t)||(float)$t>100||!in_array($m,['porcentaje','coeficiente','tasa_revisada'],true)||strlen($n)>500)throw new DomainException('Revisa el porcentaje y la nota.');
        if($n==='')throw new DomainException('Indica el régimen o una nota.');
        $s=$this->db->prepare('INSERT INTO liquidacion_renta_anual(id_cliente,anio,tasa,metodo,nota) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE tasa=VALUES(tasa),metodo=VALUES(metodo),nota=VALUES(nota)');$s->bind_param('iisss',$id,$anio,$t,$m,$n);$s->execute();$s->close();
    }
    public static function clave(string $v):string {$v=trim($v);$a=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$v);return trim(preg_replace('/[^a-z0-9]+/',' ',strtolower(is_string($a)?$a:$v))??'');}
    private static function valor(array $r,array $aliases):?string {foreach($aliases as $a){$k=self::clave($a);if(array_key_exists($k,$r))return trim((string)$r[$k]);}return null;}
    private static function monto(?string $v):?float {return $v!==null&&preg_match('/^[+-]?\d+(?:\.\d+)?$/D',$v)?(float)$v:null;}
    public static function camposOriginal(array $r,string $libro):array {
        $get=static fn(array $a)=>self::valor($r,$a);
        $exo=self::monto($get(['Mto Exonerado','Monto Exonerado','Valor Venta Exonerado','VV Exo']));
        $ina=self::monto($get(['Mto Inafecto','Monto Inafecto','Valor Venta Inafecto','VV Inaf']));
        $ng=$libro==='RCE'?self::monto($get(['Valor Adq NG','Valor Adq. NG','Valor Adq No Grav','Valor Adq. No Gravadas','Valor Adq. NG','Valor Adq No Gravada','Valor adquisiciones no gravadas','Valor Adq No Gravadas'])):($exo!==null&&$ina!==null?$exo+$ina:null);
        $export=self::monto($get(['Valor Facturado Exportación','Valor Facturado Export','Valor Fact Export']));
        return ['no_gravada'=>$ng,'exportacion'=>$export,'moneda'=>$get(['Moneda','Código de moneda','Tipo de moneda']),'tc'=>self::monto($get(['Tipo de Cambio','T Cambio','Tipo Cambio'])),'tipo_ref'=>$get(['Tipo CP Doc Modificado','Tipo CP Doc Mod','Tipo CP/Doc Modificado','Tipo CP/Doc que se modifica','Tipo CP/Doc Mod','Tipo CP Doc que se modifica','Tipo CP Doc que modifica','Tipo CP Doc Modificado o relacionado','Tipo CP Doc original','Tipo CP Doc Ref','Tipo CP Doc Mod','Tipo CP Modificado','Tipo CP Doc que modifica'])];
    }
    private function originales(string $ruc,string $periodo,string $libro):array {
        // Solo caché confirmada de esta empresa, periodo y libro; sin búsquedas ambiguas.
        $codigo=$libro==='RCE'?ServicioSireSunat::LIBRO_RCE:ServicioSireSunat::LIBRO_RVIE;
        $cache=(new InspectorArchivosSire(null,$this->db))->obtenerCache($ruc,$periodo,$codigo);
        $paths=$cache['archivos_paths']??[];if(!$paths||count($paths)!==count($cache['archivos']??[]))return [];
        require_once __DIR__.'/ArchivoTextoSire.php';$map=[];$duplicados=[];$n=0;$bytes=0;
        foreach($paths as $path){$f=ArchivoTextoSire::abrir($path);if(!$f)return [];$headers=null;$delim='|';
            try {while(($line=fgets($f,1024*1024))!==false){$bytes+=strlen($line);if($bytes>50*1024*1024||++$n>60000)return [];$line=rtrim($line,"\r\n");if(trim($line)==='')continue;$line=preg_replace('/^\xEF\xBB\xBF/','',$line)??$line;if(!preg_match('//u',$line)){$line=@iconv('Windows-1252','UTF-8',$line);if($line===false)return [];}
                if($headers===null){$delim=str_contains($line,'|')?'|':(str_contains($line,"\t")?"\t":';');$headers=array_map([self::class,'clave'],str_getcsv($line,$delim,'"',''));if(!in_array('car sunat',$headers,true)||!in_array('ruc',$headers,true)||!in_array('periodo',$headers,true))return [];continue;}
                $cells=str_getcsv($line,$delim,'"','');$r=[];foreach($headers as $i=>$k)if($k!==''&&!isset($r[$k]))$r[$k]=$cells[$i]??'';
                if(trim((string)($r['ruc']??''))!==$ruc||preg_replace('/\D/','',(string)($r['periodo']??''))!==$periodo)return [];
                $car=trim((string)($r['car sunat']??''));if($car==='')continue;if(isset($map[$car])){$duplicados[$car]=true;continue;}$map[$car]=self::camposOriginal($r,$libro)+['total_original'=>self::monto(self::valor($r,['Total CP','Importe total']))];
            }}finally{fclose($f);}}
        foreach($duplicados as $k=>$_)unset($map[$k]);return $map;
    }
    public function libro(int $id,string $periodo,string $libro,string $ruc):array {
        if(!in_array($libro,['RCE','RVIE'],true))throw new DomainException('Libro inválido.');$t=strtolower($libro);$pk='id_'.$t;
        $repo=new RepositorioLecturaSire($this->db);$cab=$repo->obtenerCabeceraPeriodo($libro,$id,$periodo);$h=(int)($cab[$pk]??0);if(!$h)return ['confirmado'=>false,'filas'=>[],'actualizacion'=>null,'completo'=>false];
        if((int)($cab['cantidad_registros']??0)>60000)throw new DomainException('Este libro supera 60 000 registros. Requiere exportación por lotes.');
        $s=$this->db->prepare("SELECT d.* FROM {$t}_detalle d JOIN {$t} h ON h.{$pk}=d.{$pk} WHERE h.id_cliente=? AND h.periodo=? AND h.{$pk}=? AND h.estado='PROCESADO' ORDER BY d.fecha_emision,d.{$pk}_detalle");$s->bind_param('isi',$id,$periodo,$h);$s->execute();$res=$s->get_result();$filas=[];
        try{$original=$this->originales($ruc,$periodo,$libro);}catch(Throwable $e){error_log('Liquidacion original SIRE: '.get_class($e));$original=[];}
        while($d=$res->fetch_assoc()){
            $car=(string)($d['car_sunat']??'');$raw=$original[$car]??[];$stored=json_decode((string)($d['datos_impresion_sire']??''),true);$stored=is_array($stored)?$stored:[];$im=$stored['importes']??[];
            // No unir una versión distinta del archivo al registro actual.
            if(($raw['total_original']??null)===null||abs((float)$raw['total_original']-(float)$d['importe_total'])>0.005)$raw=[];
            $ng=$raw['no_gravada']??null;if($ng===null&&$libro==='RVIE'&&isset($im['exonerado'],$im['inafecto'])&&is_numeric($im['exonerado'])&&is_numeric($im['inafecto']))$ng=(float)$im['exonerado']+(float)$im['inafecto'];
            $tipo=trim((string)$d['tipo_comprobante']);$tipo=$tipo===''?'Sin tipo':str_pad($tipo,2,'0',STR_PAD_LEFT);$ref=str_pad((string)($raw['tipo_ref']??''),2,'0',STR_PAD_LEFT);$grupo=match($tipo){'01'=>'Facturas','03'=>'Boletas de venta','07'=>match($ref){'01'=>'Nota de crédito - factura','03'=>'Nota de crédito - boleta',default=>'Nota de crédito - sin referencia confirmada'},'08'=>'Notas de débito',default=>'Tipo '.$tipo};
            if($libro==='RCE'&&$tipo==='07')$grupo='Notas de crédito';
            $filas[]=['tipo'=>$tipo,'grupo'=>$grupo,'serie'=>$d['serie'],'numero'=>$d['numero'],'fecha'=>$d['fecha_emision'],'documento'=>$d[$libro==='RCE'?'ruc_proveedor':'documento_cliente'],'razon'=>$d[$libro==='RCE'?'razon_social_proveedor':'razon_social_cliente'],'base'=>(float)$d['base_imponible'],'igv'=>(float)$d['igv'],'ng'=>$ng,'total'=>(float)$d['importe_total'],'moneda'=>($raw['moneda']??$stored['moneda']??null)?:null,'tc'=>$raw['tc']??null,'exportacion'=>$raw['exportacion']??(isset($im['exportacion'])&&is_numeric($im['exportacion'])?(float)$im['exportacion']:null),'id_detalle'=>(int)$d[$pk.'_detalle']];
        }$s->close();
        return ['confirmado'=>true,'filas'=>$filas,'actualizacion'=>$cab['fecha_actualizacion']??$cab['fecha_consulta']??null,'completo'=>count($filas)===(int)($cab['cantidad_registros']??-1)];
    }
    public static function resumen(array $filas,bool $confirmado):array {
        $grupos=[];$tot=['base'=>0.0,'igv'=>0.0,'ng'=>0.0,'total'=>0.0,'exportacion'=>0.0,'n'=>0];
        foreach($filas as $f){$g=$f['grupo'];$grupos[$g]??=['base'=>0.0,'igv'=>0.0,'ng'=>0.0,'total'=>0.0,'exportacion'=>0.0,'n'=>0];$grupos[$g]['n']++;$tot['n']++;foreach(['base','igv','ng','total','exportacion'] as $k){foreach([&$grupos[$g],&$tot] as &$a)$a[$k]=$a[$k]===null||$f[$k]===null?null:$a[$k]+$f[$k];unset($a);}}
        if(!$confirmado)foreach(['base','igv','ng','total','exportacion'] as $k)$tot[$k]=null;
        foreach($grupos as &$g)foreach(['base','igv','ng','total','exportacion'] as $k)if($g[$k]!==null)$g[$k]=round($g[$k],2);unset($g);foreach(['base','igv','ng','total','exportacion'] as $k)if($tot[$k]!==null)$tot[$k]=round($tot[$k],2);
        return ['grupos'=>$grupos,'totales'=>$tot];
    }
    public static function calculo(array $p,?float $igvVentas,?float $baseRenta,?float $tasa):array {
        $v=[];foreach(self::CAMPOS as $k=>$l){$x=$p[$k]??null;if($x===null||$x===''){$v[$k]=null;continue;}if(!preg_match('/^-?\d{1,12}(?:\.\d{1,4})?$/D',(string)$x)||($k!=='credito_compras'&&(float)$x<0))throw new DomainException('Importe inválido: '.$l);$v[$k]=round((float)$x,2);}
        $c=$v['credito_compras'];$resultado=$igvVentas!==null&&$c!==null?round($igvVentas-$c,2):null;
        $pagar=$favor=$saldoP=$saldoR=null;
        if($resultado!==null&&!in_array(null,array_intersect_key($v,array_flip(['credito_fiscal_anterior','percepciones_mes','percepciones_anterior','retenciones_mes','retenciones_anterior'])),true)){
            $net=round($resultado-$v['credito_fiscal_anterior'],2);$favor=max(0,-$net);$pagar=max(0,$net);$pPool=$v['percepciones_mes']+$v['percepciones_anterior'];$rPool=$v['retenciones_mes']+$v['retenciones_anterior'];$ap=min($pagar,$pPool);$pagar-=$ap;$saldoP=$pPool-$ap;$ap=min($pagar,$rPool);$pagar=round($pagar-$ap,2);$saldoR=$rPool-$ap;
        }
        $renta=$baseRenta!==null&&$tasa!==null?round(max(0,$baseRenta)*$tasa/100,2):null;$rp=$renta!==null&&$v['saldo_anterior']!==null&&$v['itan_aplicado']!==null?round(max(0,$renta-$v['saldo_anterior']-$v['itan_aplicado']),2):null;
        $otros=array_intersect_key($v,array_flip(['essalud','onp','renta_quinta','itan','otros']));$total=$pagar!==null&&$rp!==null&&!in_array(null,$otros,true)?round($pagar+$rp+array_sum($otros),2):null;
        return $v+['igv_ventas'=>$igvVentas,'impuesto_resultado'=>$resultado,'igv'=>$pagar,'favor'=>$favor,'saldo_percepciones'=>$saldoP,'saldo_retenciones'=>$saldoR,'base_renta'=>$baseRenta,'tasa'=>$tasa,'renta'=>$renta,'renta_pagar'=>$rp,'total_pagar'=>$total,'igv_pagar_sf'=>$pagar!==null?($favor>0?-$favor:$pagar):null];
    }
    public function datos(int $id,string $periodo):array {
        if(!PeriodosSire::permitido($periodo,false))throw new DomainException('Selecciona un mes válido.');$cliente=(new RepositorioLecturaSire($this->db))->obtenerCliente($id);if(!$cliente)throw new DomainException('Cliente inexistente.');
        $ventas=$this->libro($id,$periodo,'RVIE',(string)$cliente['ruc']);$compras=$this->libro($id,$periodo,'RCE',(string)$cliente['ruc']);
        $rv=self::resumen($ventas['filas'],$ventas['confirmado']&&$ventas['completo']);$rc=self::resumen($compras['filas'],$compras['confirmado']&&$compras['completo']);foreach([['rv',['Facturas','Boletas de venta','Nota de crédito - factura','Nota de crédito - boleta']],['rc',['Facturas','Notas de crédito']]] as [$key,$orden]){
            $resumen=&$$key;$nuevos=[];$confirmado=$key==='rv'?($ventas['confirmado']&&$ventas['completo']):($compras['confirmado']&&$compras['completo']);
            foreach($orden as $g){$cero=$confirmado&&!(str_starts_with($g,'Nota de crédito -')&&isset($resumen['grupos']['Nota de crédito - sin referencia confirmada']));$nuevos[$g]=$resumen['grupos'][$g]??['base'=>$cero?0.0:null,'igv'=>$cero?0.0:null,'ng'=>$cero?0.0:null,'total'=>$cero?0.0:null,'exportacion'=>$cero?0.0:null,'n'=>0];} $resumen['grupos']=$nuevos+$resumen['grupos'];unset($resumen);
        }$tasa=self::tasaPropuesta($this->tasa($id,(int)substr($periodo,0,4)));
        $legacy=(new Liquidacion($this->db))->obtener($id,$periodo);$stmt=$this->db->prepare('SELECT datos,estado,actualizado FROM liquidacion_integral_mensual WHERE id_cliente=? AND periodo=?');$stmt->bind_param('is',$id,$periodo);$stmt->execute();$guardada=$stmt->get_result()->fetch_assoc();$stmt->close();$saved=json_decode((string)($guardada['datos']??''),true);$saved=is_array($saved)?$saved:[];unset($guardada['datos']);$legacy=$legacy?['estado'=>$legacy['estado'],'total'=>$legacy['total'],'fecha'=>$legacy['fecha_liquidacion']]:null;
        $p=[];foreach(self::CAMPOS as $k=>$l)$p[$k]=$saved[$k]??null;$p['credito_compras']=$saved['credito_compras']??$rc['totales']['igv'];
        // Valores no registrados quedan pendientes. No convertir una falta de datos en 0.
        $t=$rv['totales'];$base=$t['base']!==null&&$t['ng']!==null&&$t['exportacion']!==null?round($t['base']+$t['ng']+$t['exportacion'],2):null;
        $base=$saved['base_renta_manual']??$base;$calc=self::calculo($p,$t['igv'],$base!==null?(float)$base:null,$tasa!==null?(float)$tasa['tasa']:null);
        $huella=hash('sha256',json_encode([$ventas['filas'],$compras['filas'],$ventas['confirmado'],$compras['confirmado'],$tasa],JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR));
        $vigente=$guardada!==null&&($saved['huella']??'')===$huella;
        return compact('cliente','periodo','ventas','compras','rv','rc','tasa','guardada','saved','base','calc','legacy','huella','vigente');
    }
    public function guardar(int $id,string $periodo,array $p):void {
        if(empty($p['confirmacion_revision']))throw new DomainException('Marca Datos revisados.');$d=$this->datos($id,$periodo);if(!empty($d['tasa']['provisional']))throw new DomainException('Guarda el porcentaje anual.');if(!$d['ventas']['confirmado']||!$d['ventas']['completo']||!$d['compras']['confirmado']||!$d['compras']['completo'])throw new DomainException('Actualiza compras y ventas.');
        $b=trim((string)($p['base_renta']??''));if(!preg_match('/^-?\d{1,12}(?:\.\d{1,4})?$/D',$b))throw new DomainException('Revisa la base de renta.');$cal=self::calculo($p,$d['rv']['totales']['igv'],(float)$b,$d['tasa']!==null?(float)$d['tasa']['tasa']:null);
        if($cal['total_pagar']===null)throw new DomainException('Completa los importes.');
        if(!hash_equals($d['huella'],(string)($p['huella']??'')))throw new DomainException('Actualiza la liquidación antes de guardar.');$cal['huella']=$d['huella'];$cal['base_renta_manual']=(float)$b;$cal['notas']=trim((string)($p['notas']??''));if(strlen($cal['notas'])>5000)throw new DomainException('Observaciones demasiado extensas.');$cal['resumen_ventas']=$d['rv'];$cal['resumen_compras']=$d['rc'];$cal['tasa_anual_snapshot']=$d['tasa'];
        $estado=in_array($p['estado']??'',['PENDIENTE','REVISADA','PAGADA'],true)?$p['estado']:'PENDIENTE';
        $json=json_encode($cal,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $stmt=$this->db->prepare('INSERT INTO liquidacion_integral_mensual(id_cliente,periodo,datos,estado) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE datos=VALUES(datos),estado=VALUES(estado)');$stmt->bind_param('isss',$id,$periodo,$json,$estado);$stmt->execute();$stmt->close();
    }
    public static function detalleFilas(array $libro):array {return array_map(static fn($f)=>[$f['tipo'],$f['serie'],$f['numero'],$f['fecha'],$f['documento'],$f['razon'],$f['base'],$f['igv'],$f['ng'],$f['total'],$f['moneda'],$f['tc']],$libro['filas']);}
    public static function resumenFilas(array $r):array {$a=[];foreach($r['grupos'] as $k=>$g)$a[]=[$k,$g['base'],$g['igv'],$g['ng'],$g['total']];$t=$r['totales'];$a[]=['TOTAL',$t['base'],$t['igv'],$t['ng'],$t['total']];return $a;}
    public static function reporte(array $d):array {
        $a=[['VENTAS DEL MES',null,null,null,null],...self::resumenFilas($d['rv']),['COMPRAS DEL MES',null,null,null,null],...self::resumenFilas($d['rc']),['CÁLCULO DE IGV Y RENTA',null,null,null,null]];
        $labels=['igv_ventas'=>'IGV de ventas','credito_compras'=>'Crédito de compras','impuesto_resultado'=>'IGV resultante','credito_fiscal_anterior'=>'Crédito anterior','percepciones_mes'=>'Percepciones del mes','percepciones_anterior'=>'Percepciones anteriores','saldo_percepciones'=>'Saldo percepciones','retenciones_mes'=>'Retenciones del mes','retenciones_anterior'=>'Retenciones anteriores','saldo_retenciones'=>'Saldo retenciones','igv'=>'IGV por pagar','favor'=>'Crédito fiscal a favor','base_renta'=>'Base de renta revisada','tasa'=>'Renta efectiva (%)','renta'=>'Renta del período','saldo_anterior'=>'Saldo anterior de renta','itan_aplicado'=>'ITAN aplicado','renta_pagar'=>'Renta por pagar','essalud'=>'EsSalud','renta_quinta'=>'Renta de quinta','onp'=>'ONP','itan'=>'ITAN por pagar','otros'=>'Otros tributos','total_pagar'=>'TOTAL IMPUESTOS POR PAGAR'];
        foreach($labels as $k=>$l)$a[]=[$l,null,null,null,$d['calc'][$k]??null];return $a;
    }
}
