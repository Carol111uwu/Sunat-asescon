<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../modelos/sunat/ArchivoComprobante.php';
require_once __DIR__.'/../../modelos/sunat/ComprobanteSunat.php';
require_once __DIR__.'/../../servicios/archivos/ServicioArchivosPrivados.php';

require_once __DIR__.'/../../servicios/sunat/LectorListaComprobantes.php';

final class ControladorArchivoComprobante
{
    public function __construct(private mysqli $conexion){}
    public function procesar(array $p,array $archivos):void
    {
        asesconExigirLogin();$modulo=(string)($p['modulo']??'COMPROBANTES_SUNAT');if(!in_array($modulo,['COMPROBANTES_SUNAT','RCE','RVIE'],true)){http_response_code(400);exit('Módulo no válido.');}
        asesconExigirPermiso($this->conexion,$modulo,($p['accion']??'')==='descarga_masiva'?'ejecutar':'editar');
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!asesconValidarCsrf((string)($p['csrf_token']??''),'csrf_archivos_comprobantes')){http_response_code(403);exit('Solicitud no válida.');}
        $cliente=(int)($p['id_cliente']??0);if(!asesconPuedeVerCliente($this->conexion,$cliente)){http_response_code(403);exit('Cliente no autorizado.');}
        try{
            $repo=new ArchivoComprobante($this->conexion);$tipo=strtoupper((string)($p['tipo_archivo']??'PDF'));$col=match($tipo){'PDF'=>'archivo_pdf','XML'=>'archivo_xml','CDR'=>'archivo_cdr',default=>throw new DomainException('Tipo no válido.')};$servicio=new ServicioArchivosPrivados();
            if(($p['accion']??'')==='descarga_masiva'){
                $a=$archivos['lista']??[];if(($a['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($a['tmp_name']??'')))throw new DomainException('Selecciona una lista CSV o XLSX.');
                $claves=(new LectorListaComprobantes())->leer($a['tmp_name'],strtolower(pathinfo((string)$a['name'],PATHINFO_EXTENSION)),$cliente);
                header('Content-Type: text/html; charset=utf-8');header('Cache-Control: private, no-store');$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                echo '<!doctype html><html lang="es"><meta charset="utf-8"><title>Comprobantes</title><body style="font:16px Arial;padding:24px"><h2>Comprobantes</h2>';
                foreach($claves as $k){$d=$repo->obtener($k);$ref=(string)($d[$col]??'');if($ref==='')$ref=(string)((new ComprobanteSunat($this->conexion))->buscarArchivo($cliente,$k['ruc_emisor'],$k['tipo_documento'],$k['serie'],$k['numero'],$tipo)['ruta']??'');$ruta=$servicio->resolver($ref,'COMPROBANTES');$n=$k['ruc_emisor'].' · '.$k['serie'].'-'.$k['numero'];echo '<p>'.$e($n).' — ';if($ruta){$url=asesconUrl('api/sunat/archivo_comprobante.php').'?'.http_build_query($k+['tipo_archivo'=>$tipo]);echo '<a target="_blank" rel="noopener" href="'.$e($url).'">Ver '.$e($tipo).'</a>';if($tipo==='PDF')echo ' · <a href="'.$e($url.'&descargar=1').'">Descargar PDF</a>';}else echo 'Sin archivo';echo '</p>';}
                exit('</body></html>');
            }
            if(!$repo->disponible())throw new DomainException('Prepara los módulos complementarios desde Configuración de correo.');
            if(($p['accion']??'')==='agregar_cuenta'){$repo->agregarCuenta($cliente,trim((string)($p['codigo']??'')),trim((string)($p['nombre']??'')));$_SESSION['mensaje_archivo_comprobante']='Cuenta guardada sin duplicar su código.';}
            else{
                $k=ClaveComprobante::normalizar($p);
                $comprobantes = new ComprobanteSunat($this->conexion);
                $existe = $modulo === 'RVIE' ? $comprobantes->existeEnRvie($k) : $comprobantes->existeParaCliente($k);
                if(!$existe)throw new DomainException('El comprobante no está registrado para este cliente.');
                $cuenta=trim((string)($p['cuenta_contable']??''));$centro=trim((string)($p['centro_costos']??''));if(strlen($cuenta)>30||preg_match_all('/./us',$centro)>120)throw new DomainException('Cuenta o centro de costos demasiado extensos.');
                if($cuenta!==''&&!in_array($cuenta,array_column($repo->cuentas($cliente),'codigo'),true))throw new DomainException('Agrega o selecciona una cuenta del catálogo de este cliente.');
                $anterior=$repo->obtener($k);$ref=(string)($anterior[$col]??'');
                if(($archivos['documento']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){$ident=(int)hexdec(substr(hash('sha256',ClaveComprobante::identificador($k)),0,8));$ref=$servicio->guardarSubida($archivos['documento'],'COMPROBANTES',$cliente,max(1,$ident),$tipo);}
                $repo->guardar($k,$tipo,$ref,$cuenta,$centro);$_SESSION['mensaje_archivo_comprobante']='Archivo y clasificación guardados para el comprobante.';
            }
        }catch(Throwable $e){error_log('Archivo de comprobante: '.get_class($e));$_SESSION['error_archivo_comprobante']=$e instanceof DomainException?$e->getMessage():'No se pudo procesar el archivo.';}
        if ($modulo === 'RCE' || $modulo === 'RVIE') {
            $vista = $modulo === 'RVIE' ? 'vistas/sunat/rvie.php' : 'vistas/sunat/rce.php';
            $parametros = ['cliente' => $cliente, 'periodo' => (string)($p['periodo'] ?? date('Ym'))];
            asesconRedirigir($vista, $modulo === 'RVIE' ? $parametros + ['vista' => 'detalle'] : $parametros);
        }
        asesconRedirigir('vistas/sunat/comprobantes_sunat.php', ['cliente_desc' => $cliente, 'tab' => 'descripcion']);
    }
}
if(realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__)(new ControladorArchivoComprobante($conexion))->procesar($_POST,$_FILES);
