<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__,2).'/configuracion/rutas_privadas.php';

$raiz = realpath(asesconRutaAlmacenamiento());

if (!$raiz || basename($raiz)!=='almacenamiento'
    || basename(dirname($raiz))!=='asescon_datos_privados') {
    exit(1);
}

$base = $raiz.'/sunat/buzon_sol/adjuntos';
$limite = time()-86400;

$total = 0;
$bytes = 0;
$eliminados = 0;
$errores = 0;
$ejecutar = in_array('--execute',$argv,true);

if ($ejecutar) {
    if (getenv('ASESCON_PDF_SOLO_DISPOSITIVO')!=='1') {
        exit(1);
    }

    $lock=fopen($raiz.'/sincronizacion/almacenamiento.lock','c+');

    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
        echo "LIMPIEZA OMITIDA: EXISTEN OPERACIONES ACTIVAS".PHP_EOL;
        exit(0);
    }

    $lockSunafil=fopen($raiz.'/sunafil/buzon_sunafil/cron.lock','c+');

    if (!$lockSunafil || !flock($lockSunafil,LOCK_EX|LOCK_NB)) {
        echo "LIMPIEZA OMITIDA: SUNAFIL ACTIVO".PHP_EOL;
        exit(0);
    }

    require_once dirname(__DIR__,2).'/configuracion/conexion.php';
}

$archivosSol=glob($base.'/*/*/oficial_temporal/sol_*.pdf') ?: [];
$archivosSunafil=glob($raiz.'/sunafil/buzon_sunafil/adjuntos/*/oficial/SUNAFIL-*.pdf') ?: [];

foreach (array_merge($archivosSol,$archivosSunafil) as $ruta) {

    if (is_link($ruta) || !is_file($ruta)) {
        continue;
    }

    if (realpath($ruta)!==$ruta) {
        continue;
    }

    $relativa = substr($ruta,strlen($raiz)+1);

    $esSol=preg_match(
        '~^sunat/buzon_sol/adjuntos/[1-9][0-9]*/[1-9][0-9]*/oficial_temporal/sol_[0-9]{14}-[a-f0-9]{12}[.]pdf$~D',
        $relativa
    );

    $esSunafil=preg_match(
        '~^sunafil/buzon_sunafil/adjuntos/[1-9][0-9]*/oficial/SUNAFIL-[a-f0-9]{40}[.]pdf$~D',
        $relativa
    );

    if (!$esSol && !$esSunafil) {
        continue;
    }

    $fecha = filemtime($ruta);

    if ($fecha===false || $fecha>=$limite) {
        continue;
    }

    $total++;
    $bytes += (int)filesize($ruta);

    if (!$ejecutar) {
        continue;
    }

    $partes=explode('/',$relativa);
    $cliente=(int)$partes[3];
    $documento=(int)$partes[4];
    $referencia='almacenamiento/'.$relativa;

    $tabla=$esSol?'buzon_sol_sunat':'buzon_sunafil';

    if ($esSol) {
        $q=$conexion->prepare("UPDATE buzon_sol_sunat SET archivo='' WHERE id_cliente=? AND id_documento=? AND archivo=?");
        $q->bind_param('iis',$cliente,$documento,$referencia);
    } else {
        $identificador=pathinfo($ruta,PATHINFO_FILENAME);
        $q=$conexion->prepare("UPDATE buzon_sunafil SET archivo='' WHERE id_cliente=? AND identificador_externo=? AND archivo=?");
        $q->bind_param('iss',$cliente,$identificador,$referencia);
    }

    if (!$q->execute()) {
        $q->close();
        $errores++;
        continue;
    }

    $q->close();

    $q=$conexion->prepare("SELECT COUNT(*) total FROM {$tabla} WHERE archivo=?");
    $q->bind_param('s',$referencia);
    $q->execute();
    $vinculados=(int)$q->get_result()->fetch_assoc()['total'];
    $q->close();

    if ($vinculados===0) {
        if (@unlink($ruta)) {
            $eliminados++;
        } else {
            $errores++;
        }
    }
}

echo json_encode([
    'modo'=>$ejecutar?'EJECUCION':'SIMULACION',
    'eliminados'=>$eliminados,
    'errores'=>$errores,
    'pdf_temporales_caducados'=>$total,
    'bytes_recuperables'=>$bytes
],JSON_UNESCAPED_UNICODE).PHP_EOL;
