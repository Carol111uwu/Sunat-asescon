<?php
declare(strict_types=1);
require_once __DIR__.'/ColaNocturna.php';
require_once __DIR__.'/EstadoSireGuardado.php';
final class EjecutorNocturno
{
    public function __construct(private mysqli $db){}
    public function ejecutar(array &$t):array
    {
        $id=(int)$t['id_cliente'];$modulo=$t['modulo'];
        if($id>0){$s=$this->db->prepare("SELECT id_cliente FROM clientes WHERE id_cliente=? AND estado='ACTIVO'");$s->bind_param('i',$id);$s->execute();if(!$s->get_result()->fetch_assoc())return ['estado'=>'ERROR','codigo'=>'CLIENTE_INACTIVO'];}
        if(in_array($modulo,['SOL','SUNAFIL'],true)){
            if($modulo==='SOL'){require_once __DIR__.'/../sunat/ServicioColaBuzonSol.php';$cola=new ServicioColaBuzonSol();}
            else{require_once __DIR__.'/../sunafil/ServicioColaBuzonSunafil.php';$cola=new ServicioColaBuzonSunafil();}
            $estado=$cola->obtenerEstadoCliente($id);
                                                                               
                                                                              
                                                                           
            $inicioBuzon=(int)($t['buzon_iniciado']??0)?:time();
            if(time()-$inicioBuzon>=7200 && !in_array($estado['estado']??'',['COMPLETADO','ADJUNTOS_PENDIENTES'],true)){
                return ['estado'=>'ERROR','codigo'=>'BUZON_SIN_RESPUESTA',
                    'mensaje'=>'El trabajador del buzón no terminó dentro de dos horas. Revisa su cron y permisos; los documentos anteriores se conservaron.'];
            }
                                                                                         
            $terminado = in_array($estado['estado'] ?? '', ['COMPLETADO','ADJUNTOS_PENDIENTES'], true)
                && substr($estado['finalizado_en'] ?? '', 0, 10) >= $t['fecha'] && empty($estado['id_documento']);
            if ($terminado) {
                $registros = max(0, (int)($estado['total'] ?? 0));
                if (!empty($estado['consulta_parcial'])) {
                    return ['estado'=>'ERROR','registros'=>$registros,'codigo'=>'BUZON_SUNAFIL_PARCIAL',
                        'mensaje'=>(string)($estado['mensaje'] ?? 'SUNAFIL solo verificó parte de la casilla.')];
                }
                $adjuntosPendientes = ($estado['estado'] ?? '') === 'ADJUNTOS_PENDIENTES';
                return ['estado'=>'COMPLETADO','registros'=>$registros,
                    'pdf_pendientes'=>max(0,(int)($estado['pdf_pendientes'] ?? 0)),
                    'codigo'=>$adjuntosPendientes?'PDF_PENDIENTES':'',
                    'mensaje'=>$adjuntosPendientes?'Bandeja guardada; quedan PDF pendientes.':'Bandeja guardada.'];
            }
            if ($modulo === 'SUNAFIL' && !empty($estado['id_documento'])
                && in_array($estado['estado'] ?? '', ['PENDIENTE', 'PROCESANDO'], true)) {
                return ['estado'=>'PENDIENTE', 'buzon_iniciado'=>$inicioBuzon, 'espera_buzon'=>true];
            }
            if ($modulo==='SUNAFIL'
                && ($estado['estado']??'')==='ERROR'
                && empty($estado['id_documento'])
                && !empty($t['trabajo_buzon'])
                && ($estado['id_trabajo']??'')===$t['trabajo_buzon']
                && preg_match('/TIEMPO_AGOTADO|ERR_CONNECTION|ERR_TIMED_OUT/i',(string)($estado['mensaje']??''))) {
                return ['estado'=>'ERROR',
                    'codigo'=>'BUZON_SUNAFIL_FALLIDO',
                    'mensaje'=>'SUNAFIL no responde desde el servidor. Se conservaron las notificaciones anteriores.'];
            }
            if(!in_array($estado['estado']??'',['PENDIENTE','PROCESANDO'],true)||empty($t['trabajo_buzon'])){
                $esReintento=($estado['estado']??'')==='ERROR';$estado=$cola->solicitar($id,0);return ['estado'=>'PENDIENTE','trabajo_buzon'=>$estado['id_trabajo']??'','buzon_iniciado'=>$inicioBuzon,'espera_buzon'=>!$esReintento,'codigo'=>$esReintento?($modulo==='SOL'?'BUZON_SOL_FALLIDO':'BUZON_SUNAFIL_FALLIDO'):''];
            }
            return ['estado'=>'PENDIENTE','trabajo_buzon'=>$estado['id_trabajo']??'','buzon_iniciado'=>$inicioBuzon,'espera_buzon'=>true];
        }
        if(in_array($modulo,['RVIE','RCE'],true)){
                                                                         
                                                                             
            $periodo=(string)$t['periodo'];
            $guardado=(new EstadoSireGuardado($this->db))->consultar($id,$modulo,$periodo);
            if($guardado!==null&&$guardado['completo']){
                return ['estado'=>'COMPLETADO','registros'=>$guardado['registros'],
                        'omitido'=>true,'mensaje'=>'Período ya guardado y vigente; no se volvió a consultar SUNAT.'];
            }
            require_once __DIR__.'/../sunat/ServicioOperacionesSire.php';
            $s=new ServicioOperacionesSire($this->db);
            if (empty($t['ticket'])) {
                $t['fase_sire']='solicitar';
                $sol=$s->solicitar($id,$modulo,$periodo);
                if (($sol['sin_comprobantes']??false)===true && ($sol['procesado']??false)===true) {
                    return ['estado'=>'COMPLETADO','registros'=>0];
                }
                $t['ticket']=$sol['num_ticket'];
            }
            $ticket=$t['ticket'];
            $inicioTicket=$t['ticket_iniciado']=(int)($t['ticket_iniciado']??0)?:time();
            // descargar verifica el estado del ticket antes de obtener sus archivos.
            $t['fase_sire']='consultar_descargar';
            try {
                $r=$s->descargar($id,$modulo,$periodo,$ticket);
            } catch (ExcepcionSunat $error) {
                if ($modulo!=='RVIE'
                    || (int)$error->getHttpStatus()!==500
                    || !empty($t['rvie_revalidado'])
                    || time()-$inicioTicket>=7200) {
                    throw $error;
                }

                $t['rvie_revalidado']=true;
                $sol=$s->revalidarPropuestaRvie($id,$periodo);

                if (($sol['sin_comprobantes']??false)===true
                    && ($sol['procesado']??false)===true) {
                    return ['estado'=>'COMPLETADO','registros'=>0];
                }

                $nuevoTicket=trim((string)($sol['num_ticket']??''));
                if ($nuevoTicket==='' || $nuevoTicket===$ticket) {
                    throw $error;
                }

                $t['ticket']=$nuevoTicket;
                return ['estado'=>'PENDIENTE',
                    'ticket'=>$nuevoTicket,
                    'ticket_iniciado'=>$inicioTicket,
                    'rvie_revalidado'=>true,
                    'codigo'=>'TICKET_EN_PROCESO',
                    'espera_ticket'=>true];
            }
            if(empty($r['descargado'])){
                if(time()-$inicioTicket>=7200){
                    return ['estado'=>'ERROR','ticket'=>$ticket,'codigo'=>'TICKET_SUNAT_SIN_RESPUESTA',
                        'mensaje'=>'SUNAT no entregó el archivo dentro del plazo. No se registraron ventas ni compras ficticias.'];
                }
                return ['estado'=>'PENDIENTE','ticket'=>$ticket,'ticket_iniciado'=>$inicioTicket,
                    'codigo'=>'TICKET_EN_PROCESO','espera_ticket'=>true];
            }
            return ['estado'=>'COMPLETADO','ticket'=>$ticket,'registros'=>(int)$r['cantidad_registros']];
        }
        if($modulo==='DECLARACIONES'){
            require_once __DIR__.'/../sunat/CargadorCredencialesSunat.php';
            require_once __DIR__.'/../sunat/declaraciones_pagos/SesionConsultaSol.php';
            require_once __DIR__.'/../sunat/declaraciones_pagos/ConsultaDeclaracionesSunat.php';
            require_once __DIR__.'/../../modelos/sunat/declaraciones_pagos/RepositorioDeclaracionesOficiales.php';
            $repo=new RepositorioDeclaracionesOficiales($this->db);
            if(!$repo->disponible())throw new RuntimeException('MIGRACION_DECLARACIONES_PENDIENTE');
            $c=(new CargadorCredencialesSunat($this->db))->obtenerSolPorCliente($id);$http=new TransporteConsultaSol();
            $entrada=$http->solicitar('https://www.sunat.gob.pe/p/js/apps/main.js');
            if($entrada['status']!==200)throw new RuntimeException('SOL_ENTRADA_NO_DISPONIBLE');
            $sesion=SesionConsultaSol::iniciar($c,$http,$entrada['body']);
            $s=new ConsultaDeclaracionesSunat($http,$sesion['token'],$c['ruc']);
            $hoy=new DateTimeImmutable('now',new DateTimeZone('America/Lima'));
                                                                            
                                                                            
            $consulta=$s->consultar($hoy->format('Y-m').'-01',$hoy->format('Y-m-d'));
            $repo->guardar($id,$consulta);return ['estado'=>'COMPLETADO','registros'=>count($consulta['filas'])];
        }
        if($modulo==='PADRON_RUC'){
            require_once __DIR__.'/../sunat/ServicioPadronSunat.php';
            $padron=new ServicioPadronSunat();
            $padron->actualizarAhora(false);
            if (!$padron->cacheVigente()) {
                throw new RuntimeException('El Padrón RUC aún se está actualizando o el índice disponible está desactualizado.');
            }
            $estadoPadron=$padron->obtenerEstado();
            return ['estado'=>'COMPLETADO','registros'=>max(0,(int)($estadoPadron['registros_indexados']??0)),'mensaje'=>'Catálogo de RUC disponible para consultas del día.'];
        }
        if($modulo==='SSCO'){
            require_once __DIR__.'/../sunat/LectorPadronSsco.php';require_once __DIR__.'/../../modelos/sunat/PadronSsco.php';
            $registros=(new LectorPadronSsco())->descargar();
            if(count($registros)===0)throw new RuntimeException('PADRON_SSCO_VACIO_NO_CONFIRMADO');
            (new PadronSsco($this->db))->guardar($registros,'SUNAT');
            return ['estado'=>'COMPLETADO','registros'=>count($registros)];
        }
        throw new InvalidArgumentException('Trabajo no soportado.');
    }
}
