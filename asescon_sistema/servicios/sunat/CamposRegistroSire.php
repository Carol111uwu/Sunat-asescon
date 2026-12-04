<?php
declare(strict_types=1);
final class CamposRegistroSire
{
    public static function numero(mixed $v): ?float { return is_numeric($v) ? (float)$v : null; }
    public static function extras(array $fila, string $libro): array
    {
        $j = json_decode((string)($fila['datos_impresion_sire'] ?? ''), true);
        $j = is_array($j) ? $j : [];
        $m = is_array($j['importes'] ?? null) ? $j['importes'] : [];
        $exo = self::numero($m['exonerado'] ?? null); $ina = self::numero($m['inafecto'] ?? null);
        $ng = $libro === 'RCE' ? self::numero($m['no_gravada'] ?? null) : ($exo !== null && $ina !== null ? $exo+$ina : null);
        return ['no_gravada'=>$ng, 'moneda'=>($j['moneda'] ?? '') ?: null, 'tipo_cambio'=>self::numero($j['tipo_cambio'] ?? null), 'isc'=>self::numero($m['isc'] ?? null), 'icbper'=>self::numero($m['icbper'] ?? null)];
    }
    public static function documento(array $r, string $libro): array
    {
        $x = $r['datos_xml'] ?? [];
        $x = is_array($x) ? $x : [];
        $j = json_decode((string)($r['datos_impresion_sire'] ?? ''),true);
        $j = is_array($j) ? $j : [];
        $c = $libro === 'RCE';
        $campo = static fn($k) => (string)($r[$k] ?? '');
        $dato = static fn($k,$v='') => (string)(($x[$k] ?? '') !== '' ? $x[$k] : $v);
        $moneda = $dato('moneda',$j['moneda'] ?? '');
        $importes = $x ? ($x['importes'] ?? []) : array_replace($j['importes'] ?? [], ['gravado'=>$campo('base_imponible'),'igv'=>$campo('igv'),'total'=>$campo('importe_total')]);
        $importes = array_filter($importes,static fn($v)=>is_numeric($v));
        return ['tipo'=>$campo('tipo_comprobante'),'numero'=>$campo('serie').'-'.$campo('numero'),
            'fecha'=>$dato('fecha',$campo('fecha_emision')),'moneda'=>$moneda,'moneda_importes'=>$x ? $moneda : 'PEN',
            'nombre_comercial'=>$dato('nombre_comercial',$c?'':$campo('nombre_comercial_empresa')),
            'emisor'=>$dato('emisor',$campo($c?'razon_social_proveedor':'empresa_asescon')),
            'ruc_emisor'=>$campo($c?'ruc_proveedor':'ruc_empresa'),
            'direccion_emisor'=>$dato('direccion_emisor',$c?'':$campo('domicilio_empresa')),
            'receptor'=>$dato('receptor',$campo($c?'empresa_asescon':'razon_social_cliente')),
            'doc_receptor'=>$campo($c?'ruc_empresa':'documento_cliente'),
            'direccion_receptor'=>$dato('direccion_receptor',$c?$campo('domicilio_empresa'):''),
            'pago'=>$dato('forma_pago'),'observaciones'=>$dato('observaciones'),'total_letras'=>$dato('total_letras'),
            'xml'=>(bool)$x,'items'=>$x['items'] ?? [],'importes'=>$importes];
    }
}
