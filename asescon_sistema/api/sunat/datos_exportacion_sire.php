<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../controladores/sunat/ControladorExportacionSire.php';
require_once __DIR__.'/../../servicios/sunat/CamposRegistroSire.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$iniciado = false;
$enviar = static function(array $d): void {
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n";
    flush();
};
try {
    asesconExigirLogin();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') throw new DomainException('Método no válido.');
    $libro = strtoupper((string)($_GET['libro'] ?? ''));
    $modo = (string)($_GET['modo'] ?? '');
    $periodo = (string)($_GET['periodo'] ?? '');
    $id = filter_var($_GET['id_cliente'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
    if (!in_array($libro,['RCE','RVIE'],true) || !in_array($modo,['resumen','detalle','original'],true) || $id === false || !array_key_exists('id_cliente',$_GET) || !PeriodosSire::permitido($periodo)) throw new DomainException('Revisa empresa y período.');
    asesconExigirPermiso($conexion,$libro,'ver');
    if ($id>0 && !asesconPuedeVerCliente($conexion,$id)) { http_response_code(403); throw new DomainException('Cliente no autorizado.'); }
    $filtro = asesconFiltroClientesSql($conexion,'c');
    if ($id>0) $filtro = '('.$filtro.') AND c.id_cliente='.(int)$id;
    $repo = new RepositorioLecturaSire($conexion);
    $cliente = $id>0 ? $repo->obtenerCliente($id) : null;
    if ($id>0 && (!$cliente || ($cliente['estado'] ?? '') !== 'ACTIVO')) throw new DomainException('Cliente no disponible.');
    $excluir = (string)($_GET['excluir_anteriores'] ?? '0') !== '0';
    $titulo = $libro==='RCE' ? 'Registro de compras' : 'Registro de ventas';
    $subtitulo = ($cliente ? $cliente['ruc'].' · '.$cliente['razon_social'] : 'Todas las empresas'). ' · '.PeriodosSire::etiqueta($periodo);
    $nombre = 'ASESCON_'.$libro.'_'.$modo.'_'.($cliente ? $cliente['ruc'].'_' : 'TODAS_').$periodo.'.xlsx';
    $filas = [];
    if ($modo === 'original') {
        $d = (new ControladorExportacionSire($conexion))->generar($_GET,true);
        $cab = $d['cabeceras']; $filas = $d['filas']; $n = count($filas); $titulo = $d['titulo']; $subtitulo = $d['subtitulo']; $nombre = $d['nombre'];
    } else {
        // Consistent snapshot: count and stream refer to the same committed records.
        $conexion->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $conexion->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        if ($modo === 'resumen') {
            $cab = ['Tipo','Documentos','Base imponible (S/)','IGV (S/)','Total (S/)'];
            $filas = array_map(static fn($g)=>[(string)$g['tipo'],(int)$g['documentos'],(float)$g['base'],(float)$g['igv'],(float)$g['total']],$repo->agruparDetallesGlobales($libro,$filtro,$periodo,$excluir));
            $n = count($filas);
        } else {
            $cab = array_merge($id===0?['RUC empresa','Empresa']:[],['Fecha','Tipo','Serie','Número',$libro==='RCE'?'RUC proveedor':'Documento cliente',$libro==='RCE'?'Proveedor':'Cliente','Base imponible (S/)','IGV (S/)','Exon./Inaf. (S/)','Total (S/)','Moneda','T. cambio','ISC (S/)','ICBPER (S/)','Estado','Período SIRE']);
            $n = $repo->contarDetallesGlobales($libro,$filtro,$periodo,$excluir);
        }
    }
    session_write_close();
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('X-Accel-Buffering: no');
    $iniciado = true;
    $enviar(['tipo'=>'inicio','libro'=>$libro,'modo'=>$modo,'id_cliente'=>$id,'periodo'=>$periodo,'head'=>$cab,'n'=>$n,'title'=>$titulo,'subtitle'=>$subtitulo,'nombre'=>$nombre,'filter'=>true]);
    $bloque=[];$cuenta=0;
    $datos = $modo==='detalle' ? $repo->iterarDetallesExportacion($libro,$filtro,$periodo,$excluir) : $filas;
    foreach ($datos as $d) {
        if (connection_aborted()) break;
        if ($modo==='detalle') {
            $e=CamposRegistroSire::extras($d,$libro);
            $d=array_merge($id===0?[(string)$d['ruc_empresa'],(string)$d['empresa_asescon']]:[],[(string)($d['fecha_emision']??''),(string)($d['tipo_comprobante']??''),(string)($d['serie']??''),(string)($d['numero']??''),(string)($d['documento']??''),(string)($d['razon_social']??''),CamposRegistroSire::numero($d['base_imponible']??null),CamposRegistroSire::numero($d['igv']??null),$e['no_gravada'],CamposRegistroSire::numero($d['importe_total']??null),$e['moneda'],$e['tipo_cambio'],$e['isc'],$e['icbper'],(string)($d['estado_registro']??''),(string)$d['periodo']]);
        }
        $bloque[]=$d;$cuenta++;
        if (count($bloque)>=100) { $enviar(['tipo'=>'filas','rows'=>$bloque]);$bloque=[]; }
    }
    if ($bloque) $enviar(['tipo'=>'filas','rows'=>$bloque]);
    if ($cuenta!==$n) throw new RuntimeException('El registro llegó incompleto.');
    if ($modo !== 'original') $conexion->commit();
    $enviar(['tipo'=>'fin','n'=>$cuenta]);
} catch(Throwable $e) {
    error_log('Datos exportación SIRE: '.get_class($e));
    if (!$iniciado) { if (http_response_code()<400) http_response_code(422); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['mensaje'=>$e instanceof DomainException ? $e->getMessage() : 'No se pudo abrir el registro.'],JSON_UNESCAPED_UNICODE); }
    else $enviar(['tipo'=>'error','mensaje'=>'No se pudo completar el archivo.']);
}
