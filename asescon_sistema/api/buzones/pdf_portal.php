<?php
declare(strict_types=1);

require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../modelos/buzones/RepositorioDocumentoBuzon.php';
require_once __DIR__.'/../../servicios/archivos/ServicioArchivosPrivados.php';
require_once __DIR__.'/../../servicios/casos_sunat/AccesoCasosSol.php';
require_once __DIR__.'/../../servicios/sunat/CargadorCredencialesSunat.php';

asesconExigirLogin();
header('Cache-Control: private, no-store');
function errorPdfPortal(int $codigo, string $mensaje): never {
    http_response_code($codigo);
    header('Content-Type: text/plain; charset=utf-8');
    exit($mensaje);
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') errorPdfPortal(405, 'Usa el botón del buzón para abrir el PDF.');
    $buzon = (string)($_POST['buzon'] ?? '');
    $permiso = RepositorioDocumentoBuzon::permiso($buzon);
    asesconExigirPermiso($conexion, $permiso, 'ver');
    if (!asesconValidarCsrf((string)($_POST['csrf_token'] ?? ''), 'csrf_buzon_'.strtolower($buzon))) {
        errorPdfPortal(403, 'La sesión venció. Actualiza la página.');
    }
    $id = (int)($_POST['id_documento'] ?? 0);
    $filtro = asesconFiltroClientesSql($conexion, 'c');
    if ($buzon === 'SOL') $filtro = AccesoCasosSol::filtro($conexion, $filtro);
    $doc = (new RepositorioDocumentoBuzon($conexion))->obtener($buzon, $id, $filtro);
    if (!$doc) errorPdfPortal(404, 'Documento no disponible para esta cuenta.');

    $archivos = new ServicioArchivosPrivados();
    $nombre = strtolower($buzon).'_'.$id.'.pdf';
    if ($ruta = $archivos->resolver((string)$doc['archivo'], $buzon)) {
        if(str_starts_with((string)file_get_contents($ruta,false,null,0,4),"PK\x03\x04")){require_once __DIR__.'/../../servicios/archivos/DocumentosSinZip.php';header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true]+DocumentosSinZip::leer($ruta),JSON_THROW_ON_ERROR);exit;}
        $archivos->servir($ruta, false, $nombre);
    }
    asesconExigirPermiso($conexion, $permiso, 'editar');
    $cliente = (int)$doc['id_cliente'];
    $entrada = (new CargadorCredencialesSunat($conexion))->obtenerSolPorCliente($cliente);
    session_write_close();

    // Un navegador interactivo a la vez en el contenedor web de 768 MB.
    $lock = fopen(asesconRutaAlmacenamiento().'/pdf_interactivo.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        header('Retry-After: 5');
        errorPdfPortal(429, 'Se está abriendo otro PDF. Intenta de nuevo en unos segundos.');
    }
    $trabajo = bin2hex(random_bytes(16));
    $tmp = '/dev/shm/asescon-'.$trabajo;
    if (!mkdir($tmp, 0700)) throw new RuntimeException('Temporal no disponible.');
    register_shutdown_function(static function () use ($tmp): void {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) rmdir($item->getPathname());
            else unlink($item->getPathname());
        }
        rmdir($tmp);
    });
    if ($buzon === 'SOL') {
        $script = 'sunat/consultar_buzon_sol.py';
        $entrada['id_trabajo'] = $trabajo;
        $entrada['directorio_adjuntos'] = $tmp;
        $entrada['documento'] = array_intersect_key($doc, array_flip(['id_documento','identificador_externo','asunto','tipo_documento','observaciones']));
        $entrada['documento']['interactivo'] = true;
        $entrada['documento']['adjunto'] = (string)($_POST['adjunto'] ?? '');
        $entrada['documento']['fecha'] = $doc['fecha_recepcion'] ?: $doc['fecha_documento'];
        $esperada = $tmp.'/sol_'.$trabajo.'.pdf';
    } else {
        $script = 'sunafil/consultar_casilla_sunafil.py';
        $externo = (string)$doc['identificador_externo'];
        if (!preg_match('/^SUNAFIL-[a-f0-9]{40}$/D', $externo)) errorPdfPortal(422, 'Sincroniza el buzón para identificar este documento.');
        $entrada += ['modo'=>'pdf','raiz_archivos'=>$tmp,'id_documento'=>$id,'identificador_externo'=>$externo];
        $esperada = $tmp.'/almacenamiento/sunafil/buzon_sunafil/adjuntos/'.$cliente.'/oficial/'.$externo.'.pdf';
    }
    // El proceso de Chromium también descarta sus archivos de trabajo al terminar.
    $entorno = getenv();
    $entorno['TMPDIR'] = $tmp;
    $proc = proc_open(['/usr/bin/timeout','-k','3','100','/opt/asescon-venv/bin/python',dirname(__DIR__,2).'/python/'.$script],
        [['pipe','r'],['pipe','w'],['file','/dev/null','a']], $pipes, null, $entorno);
    if (!is_resource($proc)) throw new RuntimeException('Conector no disponible.');
    fwrite($pipes[0], json_encode($entrada, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $respuesta = json_decode(stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    $codigo = proc_close($proc);
    if ($codigo === 124 || $codigo === 137) errorPdfPortal(504, 'El portal oficial tardó demasiado en entregar el archivo.');
    $datos = $respuesta['data'] ?? [];
    $documento = $datos['documento'] ?? [];
    $archivo = (string)($documento['archivo'] ?? '');
    if ($buzon === 'SUNAFIL') $archivo = $tmp.'/'.$archivo;
    if ($codigo !== 0 || empty($respuesta['ok']) || empty($datos[$buzon==='SOL'?'sol_validado':'sunafil_validado'])
        || ($buzon === 'SUNAFIL' && ($documento['identificador_externo'] ?? '') !== $externo)
        || ($datos['ruc'] ?? '') !== $entrada['ruc'] || (int)($documento['id_documento'] ?? 0) !== $id
    ) errorPdfPortal(502, 'El portal oficial no entregó el documento solicitado.');
    if ($buzon === 'SOL' && !empty($documento['opciones'])) {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="es"><meta charset="utf-8"><title>Adjuntos</title><h1>Archivos de la notificación</h1><form method="post">';
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        foreach (['buzon'=>$buzon,'id_documento'=>(string)$id,'csrf_token'=>(string)$_POST['csrf_token']] as $campo=>$valor) {
            echo '<input type="hidden" name="'.$campo.'" value="'.$esc($valor).'">';
        }
        foreach ($documento['opciones'] as $opcion) {
            echo '<p><button name="adjunto" value="'.$esc($opcion['clave']).'">'.$esc($opcion['nombre']).'</button></p>';
        }
        exit('</form></html>');
    }
    if ($archivo !== $esperada || realpath($archivo) !== $esperada) errorPdfPortal(502, 'Archivo no disponible.');
    $cabecera = file_get_contents($archivo, false, null, 0, 5);
    if ($buzon === 'SOL' && str_starts_with((string)$cabecera, "PK\x03\x04")) {
        require_once __DIR__.'/../../servicios/archivos/DocumentosSinZip.php';
        $r=DocumentosSinZip::leer($esperada);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true]+$r,JSON_THROW_ON_ERROR);exit;
    }
    if ($cabecera !== '%PDF-') errorPdfPortal(502, 'Formato de archivo no reconocido.');
    $archivos->servir($esperada, false, $nombre);
} catch (Throwable $e) {
    error_log('PDF interactivo: '.get_class($e));
    errorPdfPortal(503, 'No se pudo abrir el PDF. Revisa el acceso de la empresa y el estado del conector.');
}
