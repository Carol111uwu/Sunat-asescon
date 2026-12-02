<?php
declare(strict_types=1);
require_once __DIR__.'/../../configuracion/inicializacion.php';
require_once __DIR__.'/../../servicios/buzones/ProgramadorBuzones.php';

asesconExigirLogin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !asesconEsPrincipal($conexion)
    || !asesconValidarCsrf((string)($_POST['csrf_token'] ?? ''), 'csrf_novedades_buzones')) {
    http_response_code(403);
    exit;
}
if (time() - (int)($_SESSION['ultima_apertura_buzones'] ?? 0) < 300) {
    echo json_encode(['ok'=>true]);
    exit;
}
try {
    $programador = new ProgramadorBuzones($conexion);
    foreach (['SOL','SUNAFIL'] as $tipo) {
        if (asesconTienePermiso($conexion,'BUZON_'.$tipo,'editar')) $programador->todos($tipo, true);
    }
    $_SESSION['ultima_apertura_buzones'] = time();
    echo json_encode(['ok'=>true]);
} catch (Throwable $e) {
    error_log('Apertura de buzones: '.get_class($e));
    http_response_code(503);
    echo json_encode(['ok'=>false]);
}
