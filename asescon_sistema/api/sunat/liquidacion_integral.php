<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../servicios/sunat/LiquidacionIntegral.php';
asesconExigirLogin();
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header('Content-Type: application/json; charset=utf-8');
try {
    if(!asesconTienePermiso($conexion,'LIQUIDACIONES','ver')||!asesconTienePermiso($conexion,'RCE','ver')||!asesconTienePermiso($conexion,'RVIE','ver')){http_response_code(403);throw new DomainException('Se requiere permiso de lectura de Liquidaciones, Compras y Ventas.');}
    $post=$_SERVER['REQUEST_METHOD']==='POST';$p=$post?$_POST:$_GET;$id=(int)($p['id_cliente']??0);$periodo=(string)($p['periodo']??'');
    if(!$post&&($p['accion']??'')==='lista'){
        if(!PeriodosSire::permitido($periodo,false))throw new DomainException('Período mensual inválido.');
        $clientes=[];$rs=asesconClientesVisibles($conexion,true);if($rs)while($c=$rs->fetch_assoc())$clientes[(int)$c['id_cliente']]=['id_cliente'=>(int)$c['id_cliente'],'ruc'=>$c['ruc'],'razon_social'=>$c['razon_social'],'estado'=>'SIN REVISAR','igv'=>null,'favor'=>null,'renta'=>null,'total'=>null,'tasa'=>null,'puede_editar'=>asesconTienePermiso($conexion,'LIQUIDACIONES','editar')&&asesconPuedeGestionarCliente($conexion,(int)$c['id_cliente']),'metodo'=>null,'nota'=>null];
        $anio=(int)substr($periodo,0,4);$stmt=$conexion->prepare('SELECT id_cliente,tasa,metodo,nota FROM liquidacion_renta_anual WHERE anio=?');$stmt->bind_param('i',$anio);$stmt->execute();$rs=$stmt->get_result();while($c=$rs->fetch_assoc()){if(isset($clientes[(int)$c['id_cliente']])){$clientes[(int)$c['id_cliente']]['tasa']=$c['tasa'];$clientes[(int)$c['id_cliente']]['metodo']=$c['metodo'];$clientes[(int)$c['id_cliente']]['nota']=$c['nota'];}}$stmt->close();
        $repo=new RepositorioLecturaSire($conexion);
        foreach($clientes as $cid=>&$fila){
            $v=$repo->obtenerCabeceraPeriodo('RVIE',$cid,$periodo);$c=$repo->obtenerCabeceraPeriodo('RCE',$cid,$periodo);
            if(!empty($v['id_rvie'])&&!empty($c['id_rce'])&&is_numeric($v['igv']??null)&&is_numeric($c['igv']??null)){
                $neto=round((float)$v['igv']-(float)$c['igv'],2);$fila['igv']=max(0,$neto);$fila['favor']=max(0,-$neto);$fila['estado']='Por revisar';
            }else{$fila['estado']='Por consultar';}
        }unset($fila);
        $stmt=$conexion->prepare('SELECT id_cliente,datos,estado FROM liquidacion_integral_mensual WHERE periodo=?');$stmt->bind_param('s',$periodo);$stmt->execute();$rs=$stmt->get_result();while($c=$rs->fetch_assoc()){if(!isset($clientes[(int)$c['id_cliente']]))continue;$a=json_decode($c['datos'],true);if(!is_array($a))continue;$d=&$clientes[(int)$c['id_cliente']];$d['estado']=$c['estado'].' (último guardado)';$d['igv']=$a['igv']??null;$d['favor']=$a['favor']??null;$d['renta']=$a['renta_pagar']??null;$d['total']=$a['total_pagar']??null;
            $anterior=$a['tasa_anual_snapshot']??null;
            if($d['tasa']===null||!is_array($anterior)||!isset($anterior['tasa'])||(float)$anterior['tasa']!==(float)$d['tasa']||($anterior['metodo']??null)!==$d['metodo']||($anterior['nota']??null)!==$d['nota']){
                $d['renta']=null;$d['total']=null;$d['estado']='Revisar renta';
            }unset($d);}$stmt->close();
        foreach($clientes as &$fila){$fila['tasa_provisional']=$fila['tasa']===null;if($fila['tasa_provisional'])$fila['tasa']=LiquidacionIntegral::tasaPropuesta(null)['tasa'];}unset($fila);
        echo json_encode(['ok'=>true,'data'=>array_values($clientes)],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);exit;
    }
    if($id<1||!asesconPuedeVerCliente($conexion,$id)){http_response_code(403);throw new DomainException('Empresa no autorizada.');}
    if(!PeriodosSire::permitido($periodo,false))throw new DomainException('Período mensual inválido.');
    $svc=new LiquidacionIntegral($conexion);
    if($post){if(!asesconTienePermiso($conexion,'LIQUIDACIONES','editar')||!asesconPuedeGestionarCliente($conexion,$id)||!asesconValidarCsrf((string)($p['csrf_token']??''),'csrf_liquidacion')){http_response_code(403);throw new DomainException('Solicitud no autorizada.');}
        match($p['accion']??''){'tasa','tasa_fila'=>$svc->guardarTasa($id,(int)substr($periodo,0,4),$p),'guardar'=>$svc->guardar($id,$periodo,$p),default=>throw new DomainException('Acción inválida.')};
        if(($p['accion']??'')==='tasa_fila'){echo json_encode(['ok'=>true,'data'=>$svc->tasa($id,(int)substr($periodo,0,4))],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
    } elseif($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);throw new DomainException('Método no permitido.');}
    $editar=asesconTienePermiso($conexion,'LIQUIDACIONES','editar')&&asesconPuedeGestionarCliente($conexion,$id);
    $sync=asesconTienePermiso($conexion,'SIRE','ejecutar')&&asesconTienePermiso($conexion,'RCE','ejecutar')&&asesconTienePermiso($conexion,'RVIE','ejecutar');
    session_write_close();
    $d=$svc->datos($id,$periodo);$d['puede_editar']=$editar;$d['puede_sync']=$sync;
    echo json_encode(['ok'=>true,'data'=>$d],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
} catch(DomainException $e){if(http_response_code()<400)http_response_code(422);echo json_encode(['ok'=>false,'mensaje'=>$e->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE);}
catch(Throwable $e){error_log('Liquidacion integral: '.get_class($e));http_response_code(500);echo json_encode(['ok'=>false,'mensaje'=>'No se pudo cargar la liquidación.']);}
