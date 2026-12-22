<?php
declare(strict_types=1);

/**
 * Verificación previa a la activación fiscal. SOLO LECTURA: no emite
 * comprobantes, no escribe en R2 y no modifica la base de datos.
 * Nunca imprime Token, Sign, claves ni credenciales.
 *
 * Uso:
 *   php backend/cli/fiscal_verificar.php            (configuración + ARCA + R2)
 *   php backend/cli/fiscal_verificar.php --sin-red  (sólo configuración local)
 */
require_once __DIR__ . '/fiscal_bootstrap.php';

$options = cli_options(['sin-red']);
$ok = true;
$check = static function (string $label, callable $fn) use (&$ok): void {
    try {
        $detail = $fn();
        cli_line("OK    {$label}" . ($detail ? " · {$detail}" : ''));
    } catch (Throwable $error) {
        $ok = false;
        $message = $error instanceof FiscalException || $error instanceof FiscalConfigException
            ? $error->getMessage()
            : get_class($error);
        cli_line("ERROR {$label} · {$message}");
    }
};

$check('Ruta privada fiscal', static fn() => is_dir(FiscalConfig::privatePath()) ? 'accesible' : throw new RuntimeException());
$check('Banderas', static fn() => sprintf(
    'ARCA_ENABLED=%s · ARCA_ALLOW_REAL_EMISSION=%s · FISCAL_E2E_MOCK_ENABLED=%s',
    FiscalConfig::enabled() ? 'true' : 'false',
    FiscalConfig::allowRealEmission() ? 'true' : 'false',
    FiscalConfig::e2eMockEnabled() ? 'true' : 'false'
));
$check('Entorno / CUIT / Punto de venta', static fn() => sprintf('%s · %d · %05d', FiscalConfig::entorno(), FiscalConfig::cuit(), FiscalConfig::puntoVenta()));
$check('Datos del emisor', static fn() => FiscalConfig::emisor()['razon_social']);
foreach (['soap', 'openssl', 'curl', 'dom', 'pdo_mysql', 'mbstring', 'iconv', 'zlib'] as $ext) {
    $check("Extensión {$ext}", static fn() => extension_loaded($ext) ? 'cargada' : throw new FiscalException('no disponible'));
}
$check('Archivos ARCA', static function () {
    foreach ([FiscalConfig::certPath(), FiscalConfig::keyPath(), FiscalConfig::caPath(), FiscalConfig::wsdlPath()] as $file) {
        if (!is_readable($file)) throw new FiscalException('Falta ' . basename($file));
        $perms = fileperms($file) & 0777;
        if (str_ends_with($file, '.key') && ($perms & 0077) !== 0) throw new FiscalException('La clave privada debe tener permisos 600.');
    }
    return 'legibles';
});
$check('WSDL local', static function () {
    SoapWsfeTransport::verificarEndpointWsdl(FiscalConfig::wsdlPath(), FiscalConfig::endpoint('wsfe'));
    if (!str_contains((string)file_get_contents(FiscalConfig::wsdlPath()), 'CondicionIVAReceptorId')) {
        throw new FiscalException('El WSDL no incluye CondicionIVAReceptorId (RG 5616): actualizarlo.');
    }
    return 'endpoint coincide con ' . FiscalConfig::entorno();
});
$check('Directorios privados escribibles', static function () {
    foreach ([FiscalConfig::cacheDir(), FiscalConfig::tempDir()] as $dir) {
        if (!is_writable($dir)) throw new FiscalException(basename($dir) . ' no es escribible');
    }
    return 'cache y documentos_temporales';
});
$check('Configuración R2', static fn() => FiscalConfig::r2()['bucket']);
$check('Tablas fiscales', static fn() => FiscalRepo::tablasDisponibles(app_db()) ? 'presentes' : throw new FiscalException('Falta ejecutar sql/002_facturacion_tablas.sql'));
$check('Vínculos fiscales de inscripciones', static fn() => FiscalRepo::inscripcionesDisponibles(app_db()) ? 'presentes' : throw new FiscalException('Falta ejecutar 01_FACTURACION_INSCRIPCIONES.sql'));

if (!isset($options['sin-red'])) {
    $entorno = null;
    try { $entorno = FiscalConfig::entorno(); } catch (Throwable) {}
    if ($entorno !== null) {
        $client = WsfeClient::crear($entorno);
        $check('WSFE FEDummy', static function () use ($client) {
            $d = $client->dummy();
            return "App {$d['app']} · Db {$d['db']} · Auth {$d['auth']}";
        });
        $check('Punto de venta habilitado (WSAA + FEParamGetPtosVenta)', static function () use ($client) {
            foreach ($client->puntosVenta() as $pv) {
                if ($pv['nro'] === FiscalConfig::puntoVenta()) {
                    if (strtoupper($pv['bloqueado']) === 'S') throw new FiscalException('El punto de venta está bloqueado.');
                    if ($pv['fch_baja'] !== '' && strtoupper($pv['fch_baja']) !== 'NULL') throw new FiscalException('El punto de venta tiene fecha de baja.');
                    return sprintf('%05d · %s', $pv['nro'], $pv['emision_tipo']);
                }
            }
            throw new FiscalException('El punto de venta configurado no figura en ARCA.');
        });
        foreach ([11 => 'Factura C', 13 => 'Nota de Crédito C'] as $tipo => $label) {
            $check("Último autorizado {$label}", static function () use ($client, $tipo, $entorno) {
                $ultimo = $client->ultimoAutorizado(FiscalConfig::puntoVenta(), $tipo);
                $local = FiscalRepo::maximoAutorizadoLocal(app_db(), [
                    'entorno' => $entorno, 'cuit_emisor' => FiscalConfig::cuit(),
                    'punto_venta' => FiscalConfig::puntoVenta(), 'cbte_tipo' => $tipo,
                ]);
                if ($local !== $ultimo) throw new FiscalException("Serie requiere conciliación: ARCA {$ultimo} · local {$local}. No emitir hasta verificar.");
                return "ARCA {$ultimo} · local {$local}";
            });
        }
        $check('R2 credenciales (HEAD de una clave inexistente)', static function () {
            $storage = new R2Storage(FiscalConfig::r2());
            $key = FiscalConfig::storagePrefix() . '/facturas_c/2000/01/FC-00000-00000000.pdf';
            $storage->head($key); // 404 => null; 403 => excepción.
            return 'acceso de lectura verificado';
        });
    }
}

cli_line($ok ? 'VERIFICACION OK' : 'VERIFICACION CON ERRORES');
exit($ok ? 0 : 1);
