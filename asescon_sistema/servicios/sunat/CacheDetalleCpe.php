<?php
declare(strict_types=1);
require_once __DIR__ . '/../../configuracion/rutas_privadas.php';
require_once __DIR__ . '/ClaveComprobante.php';

/** Caché privada de datos de impresión ya verificados por LectorXmlImpresionSire.
 * No conserva el XML, PDF, credenciales ni sesiones SOL. */
final class CacheDetalleCpe
{
    private const TTL = 86400;
    private const MAX_BYTES = 2_000_000;
    private static function directorio(): string
    {
        return asesconRutaAlmacenamiento() . '/cpe_detalle_temporal';
    }
    private static function clave(array $clave, string $receptor): string
    {
        return hash('sha256', json_encode([ClaveComprobante::normalizar($clave), trim($receptor)], JSON_THROW_ON_ERROR));
    }
    public static function leer(array $clave, string $receptor): array
    {
        try {
            $key = self::clave($clave, $receptor);
            $ruta = self::directorio() . '/' . $key . '.json';
            if (!is_file($ruta) || is_link($ruta)) return [];
            $raw = @file_get_contents($ruta, false, null, 0, self::MAX_BYTES + 1);
            if (!is_string($raw) || strlen($raw) > self::MAX_BYTES) return [];
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($data) || ($data['clave'] ?? '') !== $key || ($data['vence'] ?? 0) <= time()) return [];
            return is_array($data['datos']['items'] ?? null) ? $data['datos'] : [];
        } catch (Throwable) { return []; }
    }
    // Solo desde el proceso de recuperación, tras validar un único XML oficial.
    public static function guardarVerificado(array $clave, string $receptor, array $datos): void
    {
        if (!is_array($datos['items'] ?? null)) throw new DomainException('Datos CPE no verificados.');
        $dir = self::directorio();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Caché CPE no disponible.');
        if (is_link($dir)) throw new RuntimeException('Directorio CPE no válido.');
        // Solo depura archivos caducados de esta caché, nunca documentos de otras carpetas.
        foreach (glob($dir . '/*.json') ?: [] as $ruta) {
            if (preg_match('/^[a-f0-9]{64}\.json$/D', basename($ruta)) && !is_link($ruta) && is_file($ruta)) {
                $marca = @filemtime($ruta);
                if ($marca !== false && $marca + self::TTL < time()) @unlink($ruta);
            }
        }
        $key = self::clave($clave, $receptor);
        $raw = json_encode(['clave'=>$key, 'vence'=>time()+self::TTL, 'datos'=>$datos], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($raw) > self::MAX_BYTES) throw new RuntimeException('Detalle CPE demasiado grande.');
        $tmp = tempnam($dir, 'cpe_');
        if ($tmp === false) throw new RuntimeException('Caché CPE no disponible.');
        try {
            if (!chmod($tmp, 0600) || file_put_contents($tmp, $raw, LOCK_EX) !== strlen($raw) || !rename($tmp, $dir . '/' . $key . '.json')) {
                throw new RuntimeException('No se pudo conservar el detalle CPE.');
            }
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }
}
