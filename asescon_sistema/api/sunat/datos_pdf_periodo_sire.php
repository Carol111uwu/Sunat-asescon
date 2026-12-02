<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../modelos/sunat/RepositorioLoteSire.php';
require_once __DIR__.'/../../modelos/sunat/RepositorioLecturaSire.php';
require_once __DIR__.'/../../servicios/sunat/CamposRegistroSire.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
$iniciado=false;
$emitir=static function(array $d):void {echo json_encode($d,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_UNICODE)."\n";flush();};
try {
    asesconExigirLogin();
    if(($_SERVER['REQUEST_METHOD']??'')!=='GET')throw new DomainException('Método no válido.');
    $libro=(string)($_GET['libro']??'');$periodo=(string)($_GET['periodo']??'');
    $cliente=filter_var($_GET['cliente']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    $tipo=(string)($_GET['tipo']??'');$excluir=($_GET['excluir_anteriores']??'0')==='1';
    if(!in_array($libro,['RCE','RVIE'],true)||!preg_match('/^20\d{2}(?:00|0[1-9]|1[0-2])$/D',$periodo)||$cliente===false||!isset($_GET['cliente'])||!preg_match('/^.{0,80}$/usD',$tipo))throw new DomainException('Revisa la empresa y el período.');
    asesconExigirPermiso($conexion,$libro,'ver');
    if($cliente>0&&!asesconPuedeVerCliente($conexion,$cliente)){http_response_code(403);throw new DomainException('Empresa no autorizada.');}
    $filtro=asesconFiltroClientesSql($conexion,'c');
    session_write_close();
    $conexion->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$conexion->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $repo=new RepositorioLoteSire($conexion);$lectura=new RepositorioLecturaSire($conexion);$offset=0;$total=null;
    do {
        $lote=$repo->obtener($libro,$periodo,$cliente,$excluir,$tipo,$filtro,$offset,100,$total);
        if($total===null){$total=$lote['total'];if($total<1)throw new DomainException('No hay comprobantes.');header('Content-Type: application/x-ndjson; charset=utf-8');header('X-Accel-Buffering: no');$iniciado=true;$emitir(['tipo'=>'inicio','libro'=>$libro,'periodo'=>$periodo,'cliente'=>$cliente,'n'=>$total,'nombre'=>'ASESCON-'.$libro.'-'.$periodo.'-'.($cliente?:'todas').'.pdf']);}
        if($total!==$lote['total']||!$lote['filas']->num_rows)throw new RuntimeException('Consulta incompleta.');
        $docs=[];foreach($lote['filas'] as $fila){if(connection_aborted())exit;$r=$lectura->completarXmlLote($fila,$libro);$docs[]=CamposRegistroSire::documento($r,$libro);$offset++;if(count($docs)>=10){$emitir(['tipo'=>'documentos','rows'=>$docs]);$docs=[];}}
        if($docs)$emitir(['tipo'=>'documentos','rows'=>$docs]);$lote['filas']->free();
    }while($offset<$total);
    $conexion->commit();$emitir(['tipo'=>'fin','n'=>$offset]);
}catch(Throwable $e){error_log('PDF período SIRE: '.get_class($e));if(!$iniciado){if(http_response_code()<400)http_response_code(422);header('Content-Type: application/json; charset=utf-8');echo json_encode(['mensaje'=>$e instanceof DomainException?$e->getMessage():'No se pudo abrir el período.']);}else $emitir(['tipo'=>'error','mensaje'=>'No se pudo completar el PDF.']);}
