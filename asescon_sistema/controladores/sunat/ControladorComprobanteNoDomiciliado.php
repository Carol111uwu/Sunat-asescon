<?php

declare(strict_types=1);

require_once __DIR__ . '/../../configuracion/inicializacion.php';
require_once __DIR__ . '/../../modelos/sunat/ComprobanteNoDomiciliado.php';

final class ControladorComprobanteNoDomiciliado
{
    public function __construct(private mysqli $conexion)
    {
    }

    public function datos(): array
    {
        asesconExigirPermiso($this->conexion, 'NO_DOMICILIADOS', 'ver');

        $filas = (new ComprobanteNoDomiciliado($this->conexion))->listar(asesconFiltroClientesSql($this->conexion, 'c'));
        $clientes = [];
        $r = asesconClientesVisibles($this->conexion, true);
        if ($r) {
            while ($x = $r->fetch_assoc()) {
                $clientes[] = $x;
            }
        }
        return compact('filas', 'clientes');
    }

    public function crear(array $p): void
    {
        if (!asesconValidarCsrf((string)($p['csrf_token'] ?? ''), 'csrf_nodomic')) {
            asesconRedirigir('vistas/sunat/comprobantes_no_domiciliados.php', ['error' => 'csrf']);
        }
        asesconExigirPermiso($this->conexion, 'NO_DOMICILIADOS', 'crear');
        $id = (int)($p['id_cliente'] ?? 0);
        if (!asesconPuedeGestionarCliente($this->conexion, $id)) {
            exit('Cliente no autorizado.');
        }
        (new ComprobanteNoDomiciliado($this->conexion))->crear([
            'id_cliente' => $id,'tipo_comprobante' => trim((string)$p['tipo_comprobante']),'serie' => trim((string)($p['serie'] ?? '')) ?: null,
            'numero' => trim((string)($p['numero'] ?? '')) ?: null,'fecha_emision' => trim((string)($p['fecha_emision'] ?? '')) ?: null,
            'proveedor' => trim((string)($p['proveedor'] ?? '')) ?: null,'pais' => trim((string)($p['pais'] ?? '')) ?: null,
            'moneda' => strtoupper(trim((string)($p['moneda'] ?? 'PEN'))),'importe' => (float)($p['importe'] ?? 0),'impuesto' => (float)($p['impuesto'] ?? 0),
            'estado' => strtoupper(trim((string)($p['estado'] ?? 'REGISTRADO')))
        ]);
        asesconRedirigir('vistas/sunat/comprobantes_no_domiciliados.php', ['guardado' => 1]);
    }

    public function generarZip(array $p): never
    {
        http_response_code(410);exit('Recarga la página para abrir el Excel.');
    }
}

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    asesconExigirLogin();
    $c = new ControladorComprobanteNoDomiciliado($conexion);
    $accion = (string)($_POST['accion'] ?? 'crear');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $accion === 'generar_zip') {
        $c->generarZip($_POST);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $c->crear($_POST);
    }
    asesconRedirigir('vistas/sunat/comprobantes_no_domiciliados.php');
}
