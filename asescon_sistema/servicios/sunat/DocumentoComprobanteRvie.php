<?php
declare(strict_types=1);

require_once __DIR__ . '/ExportadorExcelSire.php';
require_once __DIR__ . '/ReporteComprobanteSirePdf.php';

final class DocumentoComprobanteRvie
{
    public function __construct(private array $registro)
    {
    }

    public function numero(): string
    {
        return implode('-', array_filter([$this->campo('serie'), $this->campo('numero')], 'strlen'));
    }

    public function nombreArchivo(): string
    {
        return 'RVIE-' . (preg_replace('/[^A-Za-z0-9-]+/', '-', $this->numero()) ?: 'comprobante');
    }

    private function campo(string $clave): string
    {
        return trim((string)($this->registro[$clave] ?? ''));
    }

    private function tipo(): string
    {
        $codigo = $this->campo('tipo_comprobante');
        return match (str_pad($codigo, 2, '0', STR_PAD_LEFT)) {
            '01' => 'Factura (01)',
            '03' => 'Boleta de venta (03)',
            '07' => 'Nota de crédito (07)',
            '08' => 'Nota de débito (08)',
            default => $codigo,
        };
    }


    public function datosExcel(): array
    {
        $xml = $this->registro['datos_xml'] ?? [];
        $items = $xml['items'] ?? [];

        $cabeceras = [
            'Empresa', 'RUC empresa', 'Cliente',
            'Documento', 'Tipo', 'Serie', 'Numero',
            'Fecha de emision', 'Periodo SIRE', 'CAR SUNAT',
            'Estado', 'Base imponible (S/)', 'IGV (S/)',
            'Total (S/)', 'Origen', 'Cantidad', 'Unidad',
            'Codigo producto', 'Descripcion', 'Valor unitario sin impuestos',
            'ICBPER', 'Moneda XML',
            'Subtotal sin impuestos', 'Precio unitario con impuestos',
            'IGV del concepto', 'Descuento', 'Cargos'
        ];

        $filas = [[
            $this->campo('empresa_asescon'),
            $this->campo('ruc_empresa'),
            $this->campo('razon_social_cliente'),
            $this->campo('documento_cliente'),
            $this->tipo(),
            $this->campo('serie'),
            $this->campo('numero'),
            $this->campo('fecha_emision'),
            $this->campo('periodo'),
            $this->campo('car_sunat'),
            $this->campo('estado_registro'),
            $this->campo('base_imponible'),
            $this->campo('igv'),
            $this->campo('importe_total'),
            'Resumen SIRE'
        ]];

        $filas[0] = array_pad($filas[0], count($cabeceras), null);
        foreach ($items as $item) {
            $filas[] = array_merge(
                array_fill(0, 14, null),
                ['Concepto XML'],
                array_pad(array_slice($item, 0, 6), 6, ''),
                [$xml['moneda'] ?? ''],
                array_pad(array_slice($item, 6, 5), 5, '')
            );
        }

        if (!$items) {
            $filas[] = array_merge(
                array_fill(0, 14, null),
                ['Sin XML', '', '', '', 'Detalle de productos no disponible']
            );
        }

        $tipos = array_fill(0, count($cabeceras), 'text');
        $tipos[7] = 'date';
        $tipos[11] = $tipos[12] = $tipos[13] = 'money';

        $filas = array_map(static fn(array $fila): array => array_pad($fila, count($cabeceras), null), $filas);
        return [
            'Comprobante RVIE - ASESCON',
            'SUNAT SIRE - ' . $this->numero(),
            $cabeceras,
            $filas,
            $tipos,
            'Comprobante RVIE'
        ];
    }

    public function excel(): string
    {
        return (new ExportadorExcelSire())->crear(...$this->datosExcel());
    }

    public function pdf(): string
    {
        return (new ReporteComprobanteSirePdf())->crear($this->registro, 'RVIE', $this->tipo(), $this->numero());
    }
}
