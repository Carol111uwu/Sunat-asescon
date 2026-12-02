<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../modelos/buzones/RepositorioDocumentoBuzon.php';
require_once __DIR__.'/../../servicios/archivos/ServicioArchivosPrivados.php';
require_once __DIR__.'/../../servicios/casos_sunat/AccesoCasosSol.php';
asesconExigirLogin();
try{
    $buzon=strtoupper((string)($_GET['buzon']??''));$permiso=RepositorioDocumentoBuzon::permiso($buzon);asesconExigirPermiso($conexion,$permiso,'ver');
    $id=(int)($_GET['id_documento']??0);$d=(new RepositorioDocumentoBuzon($conexion))->obtener($buzon,$id,($buzon==='SOL'?AccesoCasosSol::filtro($conexion,asesconFiltroClientesSql($conexion,'c')):asesconFiltroClientesSql($conexion,'c')));
    if(!$d){http_response_code(404);exit('Documento no disponible para tu cuenta.');}
    $archivos=new ServicioArchivosPrivados();$ruta=$archivos->resolver((string)($d['archivo']??''),$buzon);
    if(!$ruta){http_response_code(404);exit('No hay un archivo PDF vinculado a esta notificación.');}
    if(str_starts_with((string)file_get_contents($ruta,false,null,0,4),"PK\x03\x04")){require_once __DIR__.'/../../servicios/archivos/DocumentosSinZip.php';DocumentosSinZip::mostrar(DocumentosSinZip::leer($ruta));}
    $descargar=!empty($_GET['descargar']);
    $liberar=null;
    $referencia=(string)($d['archivo']??'');
    $cliente=(int)$d['id_cliente'];
    $prefijo='almacenamiento/sunat/buzon_sol/adjuntos/'.$cliente.'/'.$id.'/oficial_temporal/';
    $temporalOficial=$buzon==='SOL'
        && str_starts_with($referencia,$prefijo)
        && preg_match('/^sol_[0-9]{14}-[a-f0-9]{12}[.]pdf$/D',substr($referencia,strlen($prefijo)));

    if ($descargar && getenv('ASESCON_PDF_SOLO_DISPOSITIVO')==='1' && $temporalOficial) {
        // El cliente conserva su PDF. En el servidor sólo se mantiene mientras
        // se transmite; se preserva el registro de notificación y sus estados.
        $liberar=static function()use($conexion,$id,$cliente,$referencia,$ruta):void{
            $q=$conexion->prepare("UPDATE buzon_sol_sunat SET archivo='' WHERE id_documento=? AND id_cliente=? AND archivo=?");
            if(!$q)throw new RuntimeException('No se pudo liberar la referencia al PDF.');
            $q->bind_param('iis',$id,$cliente,$referencia);
            $q->execute();
            $modificados=$q->affected_rows;
            $q->close();

            if($modificados===1){
                @unlink($ruta);
            }
        };
    }
    $archivos->servir($ruta,$descargar,strtolower($buzon).'_'.$id.'.pdf',$liberar);
}catch(DomainException $e){http_response_code(400);exit($e->getMessage());}
