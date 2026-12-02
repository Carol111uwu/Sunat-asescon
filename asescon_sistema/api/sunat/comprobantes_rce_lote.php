<?php
declare(strict_types=1);

require_once __DIR__ . '/../../configuracion/inicializacion.php';
require_once __DIR__ . '/../../modelos/sunat/RepositorioLecturaSire.php';
require_once __DIR__ . '/../../servicios/sunat/DocumentoComprobanteRce.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$responderError = static function (int $codigo, string $mensaje): never {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'mensaje' => $mensaje], JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $responderError(405, 'Método no permitido.');
}
if (empty($_SESSION['id_usuario']) || !asesconTienePermiso($conexion, 'RCE', 'ver')) {
    $responderError(403, 'No tienes permiso para consultar RCE.');
}
if (!asesconValidarCsrf((string)($_POST['csrf_token'] ?? ''), 'csrf_rce_lote')) {
    $responderError(403, 'La sesión de descarga venció. Recarga la página.');
}
$accion = (string)($_POST['accion'] ?? '');
if (!in_array($accion, ['excel', 'correo'], true)) {
    $responderError(400, 'Selecciona una acción válida.');
}
if ($accion === 'correo' && !asesconTienePermiso($conexion, 'RCE', 'editar')) {
    $responderError(403, 'Tu usuario no tiene permiso para enviar correos.');
}

$seleccion = json_decode((string)($_POST['seleccion'] ?? ''), true);
if (!is_array($seleccion) || !array_is_list($seleccion) || count($seleccion) < 1 || count($seleccion) > 100) {
    $responderError(422, 'Selecciona entre 1 y 100 comprobantes de la página actual.');
}
$destinatario = '';
if ($accion === 'correo') {
    $destinatario = trim((string)($_POST['destinatario'] ?? ''));
    if (strlen($destinatario) > 254 || !filter_var($destinatario, FILTER_VALIDATE_EMAIL)) {
        $responderError(422, 'Escribe un correo de destino válido.');
    }
}

try {
    $repositorio = new RepositorioLecturaSire($conexion);
    $registros = [];
    $vistos = [];
    $clientesPermitidos = [];
    foreach ($seleccion as $entrada) {
        if (!is_array($entrada)) {
            $responderError(422, 'La selección contiene un elemento inválido.');
        }
        $idCliente = filter_var($entrada['cliente'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $idDetalle = filter_var($entrada['detalle'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$idCliente || !$idDetalle) {
            $responderError(422, 'La selección contiene un comprobante inválido.');
        }
        $clave = $idCliente . ':' . $idDetalle;
        if (isset($vistos[$clave])) {
            continue;
        }
        $vistos[$clave] = true;
        if (!array_key_exists($idCliente, $clientesPermitidos)) {
            $clientesPermitidos[$idCliente] = asesconPuedeVerCliente($conexion, $idCliente);
        }
        if (!$clientesPermitidos[$idCliente]) {
            $responderError(403, 'No tienes acceso a una empresa de la selección.');
        }
        $registro = $repositorio->obtenerComprobanteRce($idCliente, $idDetalle, $accion !== 'excel');
        if (!$registro) {
            $responderError(404, 'Un comprobante ya no está disponible. Actualiza RCE y selecciona nuevamente.');
        }
        $registro['id_cliente'] = $idCliente;
        $registro['id_detalle'] = $idDetalle;
        $registros[] = $registro;
    }
    session_write_close();

    if ($accion === 'excel') {
        require_once __DIR__ . '/../../servicios/sunat/ExportadorExcelSire.php';
        $filas = [];
        foreach ($registros as $registro) {
            $filas[] = [
                (string)($registro['empresa_asescon'] ?? ''),
                (string)($registro['ruc_empresa'] ?? ''),
                (string)($registro['razon_social_proveedor'] ?? ''),
                (string)($registro['ruc_proveedor'] ?? ''),
                (string)($registro['tipo_comprobante'] ?? ''),
                (string)($registro['serie'] ?? ''),
                (string)($registro['numero'] ?? ''),
                (string)($registro['fecha_emision'] ?? ''),
                (string)($registro['periodo'] ?? ''),
                (string)($registro['estado_registro'] ?? ''),
                is_numeric($registro['base_imponible']??null)?(float)$registro['base_imponible']:null,
                is_numeric($registro['igv']??null)?(float)$registro['igv']:null,
                is_numeric($registro['importe_total']??null)?(float)$registro['importe_total']:null,
            ];
        }
        if(($_POST['datos']??'')==='1'){header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true,'head'=>['Empresa','RUC empresa','Proveedor','RUC proveedor','Tipo','Serie','Número','Fecha de emisión','Período','Estado','Base imponible (S/)','IGV (S/)','Total (S/)'],'rows'=>$filas,'title'=>'Compras seleccionadas','subtitle'=>'ASESCON','nombre'=>'RCE-seleccion.xlsx'],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
        $bytes = (new ExportadorExcelSire())->crear(
            'RCE | Comprobantes seleccionados',
            'Reporte de compras · ASESCON',
            ['Empresa', 'RUC empresa', 'Proveedor', 'RUC proveedor', 'Tipo', 'Serie', 'Número',
             'Fecha de emisión', 'Período', 'Estado', 'Base imponible (S/)', 'IGV (S/)', 'Total (S/)'],
            $filas,
            ['text', 'text', 'text', 'text', 'text', 'text', 'text', 'date', 'text', 'text', 'money', 'money', 'money'],
            'Compras seleccionadas'
        );
        $nombre = 'RCE-seleccion-' . date('Ymd-His') . '.xlsx';
        $tipo = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    } else {
        $adjuntos=[];$totalBytes=0;
        foreach($registros as $registro){$documento=new DocumentoComprobanteRce($registro);$pdf=$documento->pdf();$totalBytes+=strlen($pdf);if($totalBytes>15*1024*1024)throw new DomainException('Reduce la selección para enviar por correo.');$adjuntos[]=['bytes'=>$pdf,'nombre'=>$documento->nombreArchivo().'-'.(int)$registro['id_detalle'].'.pdf','tipo'=>'application/pdf'];}
    }

    if ($accion === 'correo') {
        if (!is_file(__DIR__ . '/../../vendor/autoload.php')) {
            $responderError(503, 'Falta instalar las dependencias de correo.');
        }
        require_once __DIR__ . '/../../servicios/comunicaciones/ServicioCorreoSmtp.php';
        (new ServicioCorreoSmtp())->enviar(
            $destinatario,
            'ASESCON | ' . count($registros) . ' registros de compra RCE',
            "Hola,\n\nAdjuntamos los reportes informativos de los registros de compras RCE seleccionados.\nPara efectos tributarios, verifica los comprobantes originales.\n\nASESCON",
            'ASESCON',
            '',
            $adjuntos
        );
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'mensaje' => 'PDF enviados por correo.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Content-Type: ' . $tipo);
    header('Content-Disposition: attachment; filename="' . $nombre . '"');
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
} catch (Throwable $error) {
    error_log('Lote RCE: ' . get_class($error));
    $responderError(500, $error instanceof DomainException ? $error->getMessage() : 'No se pudo completar el envío.');
}
