<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/env.php';

/**
 * Configuración fiscal privada de RH Negativo.
 *
 * - La ruta privada se resuelve en un único lugar (privatePath()).
 * - El .env privado se lee sin putenv(): los secretos no quedan en el
 *   entorno del proceso ni se mezclan con el .env de la aplicación.
 * - Los booleanos se interpretan de forma estricta y "fail-closed": la cadena
 *   "false" (o cualquier valor no reconocido) nunca habilita la emisión.
 * - Ningún método público devuelve secretos ni rutas al frontend.
 */
final class FiscalConfig
{
    /** Ruta productiva documentada. Puede sobrescribirse con RH_PRIVATE_PATH. */
    public const DEFAULT_PRIVATE_PATH = '/home/u590795856/domains/3devsnet.com/private/rh_negativo';

    public const ENTORNO_PRODUCCION = 'PRODUCCION';
    public const ENTORNO_HOMOLOGACION = 'HOMOLOGACION';
    public const ENTORNO_MOCK = 'MOCK';

    public const CBTE_FACTURA_C = 11;
    public const CBTE_NOTA_CREDITO_C = 13;
    public const CONCEPTO_SERVICIOS = 2;
    public const DOC_TIPO_DNI = 96;
    /** Código ARCA (FEParamGetCondicionIvaReceptor) para Consumidor Final. */
    public const CONDICION_IVA_CONSUMIDOR_FINAL = 5;
    public const MONEDA = 'PES';

    private const ENDPOINTS = [
        self::ENTORNO_PRODUCCION => [
            'wsaa' => 'https://wsaa.afip.gov.ar/ws/services/LoginCms',
            'wsfe' => 'https://servicios1.afip.gov.ar/wsfev1/service.asmx',
        ],
        self::ENTORNO_HOMOLOGACION => [
            'wsaa' => 'https://wsaahomo.afip.gov.ar/ws/services/LoginCms',
            'wsfe' => 'https://wswhomo.afip.gov.ar/wsfev1/service.asmx',
        ],
    ];

    /** Datos del emisor que deben existir antes de habilitar la emisión. */
    private const EMISOR_REQUERIDO = [
        'ARCA_EMISOR_RAZON_SOCIAL' => 'razón social',
        'ARCA_EMISOR_DOMICILIO' => 'domicilio comercial',
        'ARCA_EMISOR_CONDICION_IVA' => 'condición frente al IVA',
        'ARCA_EMISOR_INGRESOS_BRUTOS' => 'ingresos brutos',
    ];

    private static ?array $values = null;
    private static ?string $resolvedPath = null;
    private static ?array $override = null;

    /** Sólo para la suite PHP: inyecta valores sin tocar archivos reales. */
    public static function overrideForTesting(?array $values, ?string $privatePath = null): void
    {
        self::$override = $values;
        self::$values = null;
        self::$resolvedPath = $privatePath;
    }

    public static function privatePath(): string
    {
        if (self::$resolvedPath !== null) return self::$resolvedPath;

        $candidate = getenv('RH_PRIVATE_PATH');
        if ($candidate === false || trim($candidate) === '') {
            $candidate = (string)env_value('RH_PRIVATE_PATH', '');
        }
        if (trim((string)$candidate) === '') $candidate = self::DEFAULT_PRIVATE_PATH;

        $candidate = rtrim(str_replace('\\', '/', trim((string)$candidate)), '/');
        $real = realpath($candidate);
        if ($real === false || !is_dir($real)) {
            throw new FiscalConfigException('La ruta privada fiscal no existe o no es accesible.');
        }
        $real = rtrim(str_replace('\\', '/', $real), '/');

        // La ruta privada nunca puede quedar dentro del árbol público ni del backend.
        $backendRoot = rtrim(str_replace('\\', '/', (string)realpath(dirname(__DIR__, 2))), '/');
        $documentRoot = rtrim(str_replace('\\', '/', (string)realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''))), '/');
        foreach ([$backendRoot, $documentRoot] as $publicRoot) {
            if ($publicRoot !== '' && ($real === $publicRoot || str_starts_with($real . '/', $publicRoot . '/'))) {
                throw new FiscalConfigException('La ruta privada fiscal no puede estar dentro de un directorio publicado.');
            }
        }
        return self::$resolvedPath = $real;
    }

    /** @return array<string,string> */
    private static function values(): array
    {
        if (self::$values !== null) return self::$values;
        if (self::$override !== null) return self::$values = self::$override;

        $file = self::privatePath() . '/.env';
        if (!is_file($file) || !is_readable($file)) {
            throw new FiscalConfigException('No se pudo leer la configuración fiscal privada.');
        }
        $values = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim((string)$line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) continue;
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            if (array_key_exists($key, $values)) throw new FiscalConfigException('Clave duplicada en configuración fiscal.');
            $values[$key] = $value;
        }
        return self::$values = $values;
    }

    public static function raw(string $key, string $default = ''): string
    {
        try {
            $values = self::values();
        } catch (FiscalConfigException) {
            return $default;
        }
        return array_key_exists($key, $values) ? (string)$values[$key] : $default;
    }

    /** Booleano estricto: sólo true/1/yes/on/si habilitan. Todo lo demás es false. */
    public static function bool(string $key): bool
    {
        return self::parseBool(self::raw($key, ''));
    }

    public static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) return $value;
        $normalized = strtolower(trim((string)$value));
        return in_array($normalized, ['1', 'true', 'yes', 'on', 'si', 'sí'], true);
    }

    public static function enabled(): bool
    {
        return self::bool('ARCA_ENABLED');
    }

    public static function allowRealEmission(): bool
    {
        return self::bool('ARCA_ALLOW_REAL_EMISSION');
    }

    public static function e2eMockEnabled(): bool
    {
        return self::bool('FISCAL_E2E_MOCK_ENABLED')
            && !self::enabled() && !self::allowRealEmission()
            && ((PHP_SAPI === 'cli' && self::$override !== null)
                || (in_array(strtolower(trim((string)env_value('APP_ENV', 'production'))), ['local','test','testing','dev','development'], true)
                    && in_array(env_value('DB_HOST'), ['localhost','127.0.0.1','::1'], true)
                    && preg_match('/^(?:rh_neg_v2|rh_test_[a-z0-9_]+)$/D', (string)env_value('DB_NAME'))));
    }

    public static function entorno(): string
    {
        $value = strtoupper(trim(self::raw('ARCA_ENTORNO')));
        if (!isset(self::ENDPOINTS[$value])) {
            throw new FiscalConfigException('ARCA_ENTORNO debe ser PRODUCCION u HOMOLOGACION.');
        }
        return $value;
    }

    public static function endpoint(string $service, ?string $entorno = null): string
    {
        $entorno ??= self::entorno();
        if (!isset(self::ENDPOINTS[$entorno][$service])) {
            throw new FiscalConfigException('Servicio ARCA desconocido.');
        }
        return self::ENDPOINTS[$entorno][$service];
    }

    public static function cuit(): int
    {
        $digits = preg_replace('/\D/', '', self::raw('ARCA_CUIT'));
        if (!self::validCuit((string)$digits)) {
            throw new FiscalConfigException('ARCA_CUIT no es un CUIT válido.');
        }
        return (int)$digits;
    }

    public static function validCuit(string $cuit): bool
    {
        if (!preg_match('/^\d{11}$/', $cuit)) return false;
        $weights = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        for ($i = 0; $i < 10; $i++) $sum += (int)$cuit[$i] * $weights[$i];
        $check = 11 - ($sum % 11);
        if ($check === 11) $check = 0;
        if ($check === 10) return false;
        return $check === (int)$cuit[10];
    }

    public static function puntoVenta(): int
    {
        $raw = trim(self::raw('ARCA_PUNTO_VENTA'));
        if (!preg_match('/^\d{1,5}$/', $raw) || (int)$raw < 1 || (int)$raw > 99998) {
            throw new FiscalConfigException('ARCA_PUNTO_VENTA no es válido.');
        }
        return (int)$raw;
    }

    public static function connectTimeout(): int
    {
        return self::intRange('ARCA_TIMEOUT_CONEXION', 20, 5, 60);
    }

    public static function responseTimeout(): int
    {
        return self::intRange('ARCA_TIMEOUT_RESPUESTA', 60, 10, 180);
    }

    /** Segundos máximos de procesamiento fiscal dentro de una solicitud web. */
    public static function syncBudgetSeconds(): int
    {
        return self::intRange('FISCAL_PRESUPUESTO_SINCRONICO', 25, 5, 90);
    }

    private static function intRange(string $key, int $default, int $min, int $max): int
    {
        $raw = trim(self::raw($key, (string)$default));
        if (!preg_match('/^\d+$/', $raw)) return $default;
        return max($min, min($max, (int)$raw));
    }

    public static function path(string $relative): string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            throw new FiscalConfigException('Ruta privada fiscal inválida.');
        }
        return self::privatePath() . '/' . $relative;
    }

    public static function certPath(): string { return self::path('arca/rhnegativo.crt'); }
    public static function keyPath(): string { return self::path('arca/rhnegativo.key'); }
    public static function caPath(): string { return self::path('arca/cacert.pem'); }
    public static function wsdlPath(): string { return self::path('arca/wsfev1.wsdl'); }
    public static function cacheDir(): string { return self::path('arca/cache'); }
    public static function tempDir(): string { return self::path('documentos_temporales'); }
    public static function logsDir(): string { return self::path('logs'); }
    public static function keyPassphrase(): string { return self::raw('ARCA_KEY_PASSPHRASE', ''); }

    /** Contexto SSL comprobado en Hostinger. Nunca relaja la verificación. */
    public static function sslContextOptions(): array
    {
        return [
            'cafile' => self::caPath(),
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'ciphers' => 'DEFAULT:!DH:!DHE',
        ];
    }

    /** @return array{endpoint:string,access_key:string,secret_key:string,bucket:string,prefix:string,region:string} */
    public static function r2(): array
    {
        $endpoint = rtrim(trim(self::raw('R2_ENDPOINT')), '/');
        $bucket = trim(self::raw('R2_BUCKET'));
        $prefix = trim(self::raw('R2_BASE_PREFIX', 'facturacion'), '/');
        if (!preg_match('#^https://[A-Za-z0-9-]+(?:\.eu|\.fedramp)?\.r2\.cloudflarestorage\.com$#D', $endpoint)) {
            throw new FiscalConfigException('R2_ENDPOINT no es válido.');
        }
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket)) {
            throw new FiscalConfigException('R2_BUCKET no es válido.');
        }
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $prefix)) {
            throw new FiscalConfigException('R2_BASE_PREFIX no es válido.');
        }
        $access = trim(self::raw('R2_ACCESS_KEY'));
        $secret = trim(self::raw('R2_SECRET_KEY'));
        if ($access === '' || $secret === '') {
            throw new FiscalConfigException('Faltan credenciales de R2.');
        }
        return [
            'endpoint' => $endpoint,
            'access_key' => $access,
            'secret_key' => $secret,
            'bucket' => $bucket,
            'prefix' => $prefix,
            'region' => 'auto',
        ];
    }

    public static function storagePrefix(): string
    {
        $prefix = trim(self::raw('R2_BASE_PREFIX', 'facturacion'), '/');
        return preg_match('/^[a-z0-9_-]{1,40}$/', $prefix) ? $prefix : 'facturacion';
    }

    /**
     * Datos del emisor tomados exclusivamente de configuración privada.
     * @return array<string,mixed>
     */
    public static function emisor(): array
    {
        $missing = [];
        $data = [];
        foreach (self::EMISOR_REQUERIDO as $key => $label) {
            $value = trim(self::raw($key));
            if ($value === '') $missing[] = $label;
            $data[$key] = $value;
        }
        if ($missing !== []) {
            throw new FiscalConfigException(
                'Faltan datos obligatorios del emisor en la configuración privada: ' . implode(', ', $missing) . '.'
            );
        }
        $start = trim(self::raw('ARCA_EMISOR_INICIO_ACTIVIDADES'));
        $date = $start === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        if ($start !== '' && (!$date || $date->format('Y-m-d') !== $start)) {
            throw new FiscalConfigException('ARCA_EMISOR_INICIO_ACTIVIDADES debe tener formato AAAA-MM-DD.');
        }
        return [
            'razon_social' => mb_substr($data['ARCA_EMISOR_RAZON_SOCIAL'], 0, 120),
            'domicilio' => mb_substr($data['ARCA_EMISOR_DOMICILIO'], 0, 160),
            'condicion_iva' => mb_substr($data['ARCA_EMISOR_CONDICION_IVA'], 0, 60),
            'inicio_actividades' => $start,
            'ingresos_brutos' => mb_substr($data['ARCA_EMISOR_INGRESOS_BRUTOS'], 0, 40),
            'cuit' => self::cuit(),
            'punto_venta' => self::puntoVenta(),
        ];
    }

    /**
     * Verifica que la emisión REAL sea posible. Devuelve la lista de problemas
     * (sin secretos ni rutas). Una lista vacía significa "lista para emitir".
     * @return string[]
     */
    public static function realEmissionProblems(): array
    {
        if (!self::enabled()) return ['La integración fiscal está deshabilitada (ARCA_ENABLED).'];
        if (!self::allowRealEmission()) return ['La emisión fiscal real no está habilitada (ARCA_ALLOW_REAL_EMISSION).'];
        return self::configurationProblems();
    }

    /**
     * Problemas de configuración/infraestructura, independientes de las banderas.
     * @return string[]
     */
    public static function configurationProblems(): array
    {
        $problems = [];
        if (self::bool('FISCAL_E2E_MOCK_ENABLED')) $problems[] = 'La configuración real no admite simulación simultánea.';
        if (PHP_INT_SIZE < 8) $problems[] = 'Se requiere PHP de 64 bits.';
        foreach (['mbstring' => 'mbstring', 'iconv' => 'iconv', 'pdo_mysql' => 'pdo_mysql', 'soap' => 'SOAP', 'openssl' => 'OpenSSL', 'curl' => 'cURL', 'dom' => 'DOM'] as $ext => $label) {
            if (!extension_loaded($ext)) $problems[] = "Falta la extensión PHP {$label}.";
        }
        $checks = [
            static fn() => self::entorno(),
            static fn() => self::cuit(),
            static fn() => self::puntoVenta(),
            static fn() => self::emisor(),
            static fn() => self::r2(),
        ];
        foreach ($checks as $check) {
            try {
                $check();
            } catch (FiscalConfigException $error) {
                $problems[] = $error->getMessage();
            }
        }
        try {
            foreach ([self::certPath(), self::keyPath(), self::caPath(), self::wsdlPath()] as $file) {
                if (!is_file($file) || !is_readable($file)) {
                    $problems[] = 'Falta un archivo privado de ARCA (' . basename($file) . ').';
                }
            }
            if (is_readable(self::wsdlPath())) {
                $wsdl = (string)file_get_contents(self::wsdlPath());
                if (!str_contains($wsdl, 'CondicionIVAReceptorId')) {
                    $problems[] = 'El WSDL local de WSFEv1 está desactualizado: no incluye CondicionIVAReceptorId.';
                }
            }
            foreach ([self::cacheDir(), self::tempDir()] as $dir) {
                if (!is_dir($dir) || !is_writable($dir)) {
                    $problems[] = 'Un directorio privado de trabajo no es escribible (' . basename($dir) . ').';
                }
            }
        } catch (FiscalConfigException $error) {
            $problems[] = $error->getMessage();
        }
        return array_values(array_unique($problems));
    }

    public static function resetCache(): void
    {
        if (self::$override === null) {
            self::$values = null;
            self::$resolvedPath = null;
        }
    }
}

final class FiscalConfigException extends RuntimeException
{
}
