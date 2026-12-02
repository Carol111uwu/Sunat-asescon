<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../servicios/sunat/LiquidacionIntegral.php';
asesconExigirLogin();
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
$iniciado=false;
$enviar=static function(array $v):void {
    echo json_encode($v,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)."\n";
    flush();if(connection_aborted())exit;
};
try {
    foreach(['LIQUIDACIONES','RCE','RVIE'] as $perm)asesconExigirPermiso($conexion,$perm,'ver');
    if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){http_response_code(405);throw new DomainException('Método no permitido.');}
    if(($_GET['datos']??'')!=='1'){http_response_code(409);throw new DomainException('Actualiza la página con Ctrl+F5. Los documentos se generan ahora en el dispositivo.');}
    $periodo=(string)($_GET['periodo']??'');$modo=(string)($_GET['modo']??'completo');
    if(!PeriodosSire::permitido($periodo,false)||!in_array($modo,['completo','liquidacion','cliente','ventas','compras'],true))throw new DomainException('Exportación inválida.');
    $raw=(string)($_GET['id_cliente']??'');
    if(!preg_match('/^[1-9][0-9]{0,9}$/D',$raw))throw new DomainException('Selecciona una empresa válida.');
    $id=(int)$raw;if(!asesconPuedeVerCliente($conexion,$id)){http_response_code(403);throw new DomainException('Empresa no autorizada.');}
    session_write_close();
    // Una empresa por solicitud. No construir PDF, XLSX, ZIP ni archivos temporales.
    $d=(new LiquidacionIntegral($conexion))->datos($id,$periodo);
    $ruc=(string)$d['cliente']['ruc'];$title=(string)$d['cliente']['razon_social'];
    $revisado=$d['vigente']&&in_array($d['guardada']['estado']??'',['REVISADA','PAGADA'],true)&&$d['calc']['total_pagar']!==null;
    $subtitle='RUC '.$ruc.' | '.PeriodosSire::etiqueta($periodo).' | '.($revisado?'Revisada':'Por revisar');
    header('Content-Type: application/x-ndjson; charset=utf-8');header('X-Accel-Buffering: no');
    // Evitar acumulación de la respuesta en PHP. Un registro JSON por línea.
    while(ob_get_level()>0){if(!@ob_end_clean())break;}
    $iniciado=true;
    $enviar(['tipo'=>'inicio','id'=>$id,'ruc'=>$ruc,'periodo'=>$periodo,'empresa'=>$title]);
    $seccion=static function(string $nombre,string $title,string $subtitle,array $head,array $widths,int $n,bool $filter=false)use($enviar):void{
        $enviar(['tipo'=>'seccion','nombre'=>$nombre,'title'=>$title,'subtitle'=>$subtitle,'head'=>$head,'widths'=>$widths,'n'=>$n,'filter'=>$filter]);
    };
    $filas=static function(array $rows)use($enviar):void{foreach(array_chunk($rows,250) as $lote)$enviar(['tipo'=>'filas','rows'=>$lote]);$enviar(['tipo'=>'fin_seccion']);};
    if($modo==='cliente'){
        $enviar(['tipo'=>'cliente','empresa'=>$title,'ruc'=>$ruc,'periodo'=>$periodo,'revisado'=>$revisado,'calc'=>array_intersect_key($d['calc'],array_flip(['igv','renta_pagar','essalud','renta_quinta','onp','itan','otros','total_pagar','favor']))]);
    }else{
        foreach(['ventas'=>'Ventas','compras'=>'Compras'] as $k=>$nombre){
            if($modo!=='completo'&&$modo!==$k)continue;
            $b=$d[$k];$estado=!$b['confirmado']?'Por consultar':(!$b['completo']?'Incompleto':($b['filas']?'':'Sin movimientos'));
            $seccion($nombre,'REGISTRO DE '.strtoupper($nombre).' - '.$title,$subtitle.($estado!==''?' | '.$estado:''),LiquidacionIntegral::CABECERAS,[10,13,16,14,21,46,20,17,18,20,15,12],count($b['filas'])+1,true);
            $lote=[];foreach($b['filas'] as $f){$lote[]=[$f['tipo'],$f['serie'],$f['numero'],$f['fecha'],$f['documento'],$f['razon'],$f['base'],$f['igv'],$f['ng'],$f['total'],$f['moneda'],$f['tc']];if(count($lote)===250){$enviar(['tipo'=>'filas','rows'=>$lote]);$lote=[];}}
            $tot=$d[$k==='ventas'?'rv':'rc']['totales'];$lote[]=['TOTAL',null,null,null,null,null,$tot['base'],$tot['igv'],$tot['ng'],$tot['total'],null,null];$filas($lote);unset($b,$lote);
        }
        if(in_array($modo,['completo','liquidacion'],true)){
            $rows=LiquidacionIntegral::reporte($d);$seccion('Liquidación','PRELIQUIDACIÓN - '.$title,$subtitle,['Concepto','Base imponible (S/)','IGV (S/)','Exon./Inaf. (S/)','Total / importe'],[43,22,22,22,25],count($rows));$filas($rows);
        }
        if($modo==='completo'){
            $rows=[['Año',substr($periodo,0,4)],['Método',match($d['tasa']['metodo']??''){'porcentaje'=>'Porcentaje','coeficiente'=>'Coeficiente','tasa_revisada'=>'Otra tasa',default=>null}],['Tasa efectiva (%)',isset($d['tasa']['tasa'])?(float)$d['tasa']['tasa']:null],['Nota',!empty($d['tasa']['provisional'])?null:($d['tasa']['nota']??null)],['Base de renta',$d['base']??null],['Observaciones',$d['saved']['notas']??null]];
            $seccion('Renta anual','RENTA ANUAL - '.$title,$subtitle,['Concepto','Valor'],[35,80],count($rows));$filas($rows);
        }
    }
    $enviar(['tipo'=>'fin','id'=>$id]);
}catch(Throwable $e){
    $mensaje=$e instanceof DomainException?$e->getMessage():'No se pudieron recuperar los datos de liquidación.';
    if(!($e instanceof DomainException))error_log('Datos exportación liquidación: '.get_class($e).' en '.basename($e->getFile()).':'.$e->getLine());
    if($iniciado){$enviar(['tipo'=>'error','mensaje'=>$mensaje]);}else{if(http_response_code()<400)http_response_code($e instanceof DomainException?422:500);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'mensaje'=>$mensaje],JSON_INVALID_UTF8_SUBSTITUTE);}
}
