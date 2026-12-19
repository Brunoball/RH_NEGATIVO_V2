<?php
declare(strict_types=1);

/**
 * Arranque de la suite PHP de facturación. Nunca usa ARCA ni R2 reales:
 * - Las pruebas unitarias usan transportes falsos en memoria.
 * - Las pruebas de integración usan el entorno MOCK (simulador WSFE + almacenamiento local).
 * - La ruta privada es un directorio temporal creado por la suite.
 */
if (PHP_SAPI !== 'cli') exit("Sólo CLI\n");

$backend = getenv('RH_BACKEND_DIR') ?: dirname(__DIR__, 3) . '/backend';
$backend = realpath($backend);
if ($backend === false || !is_file($backend . '/modules/facturacion/fiscal_cobro.php')) {
    fwrite(STDERR, "No se encontró el backend. Definí RH_BACKEND_DIR.\n");
    exit(2);
}
define('RH_BACKEND', $backend);

$_SERVER['DOCUMENT_ROOT'] = $backend;
require_once $backend . '/config/env.php';
require_once $backend . '/config/db.php';
require_once $backend . '/core/http.php';
require_once $backend . '/core/domain.php';
require_once $backend . '/modules/facturacion/fiscal_cobro.php';
date_default_timezone_set('America/Argentina/Cordoba');

$private = sys_get_temp_dir() . '/rh_fiscal_test_' . getmypid();
foreach (['arca/cache', 'documentos_temporales', 'logs'] as $dir) @mkdir("{$private}/{$dir}", 0700, true);
define('RH_TEST_PRIVATE', realpath($private));

function fiscal_test_config(array $overrides = []): void
{
    FiscalConfig::overrideForTesting($overrides + [
        'ARCA_ENABLED' => 'false',
        'ARCA_ALLOW_REAL_EMISSION' => 'false',
        'ARCA_CUIT' => '30710976534',
        'ARCA_PUNTO_VENTA' => '00001',
        'FISCAL_E2E_MOCK_ENABLED' => 'true',
        'R2_ENDPOINT' => 'https://account.r2.cloudflarestorage.com',
        'R2_ACCESS_KEY' => 'AKIDEXAMPLE',
        'R2_SECRET_KEY' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
        'R2_BUCKET' => 'rh-negativo-storage',
        'R2_BASE_PREFIX' => 'facturacion',
    ], RH_TEST_PRIVATE);
}
fiscal_test_config();

final class T
{
    public static int $pass = 0;
    public static int $fail = 0;
    public static array $failures = [];
    public static string $group = '';

    public static function group(string $name): void
    {
        self::$group = $name;
        fwrite(STDOUT, "\n== {$name}\n");
    }

    public static function run(string $name, callable $fn): void
    {
        try {
            $fn();
            self::$pass++;
            fwrite(STDOUT, "  ok   {$name}\n");
        } catch (Throwable $error) {
            self::$fail++;
            self::$failures[] = self::$group . ' › ' . $name . ': ' . $error->getMessage();
            fwrite(STDOUT, "  FAIL {$name}\n       " . $error->getMessage() . ' @ ' . basename($error->getFile()) . ':' . $error->getLine() . "\n");
        } finally {
            FiscalContexto::definirEscenario(null);
            fiscal_test_config();
        }
    }

    public static function true(bool $condition, string $message = 'Se esperaba verdadero'): void
    {
        if (!$condition) throw new RuntimeException($message);
    }

    public static function eq(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(($message ? "{$message}: " : '') . 'esperado ' . var_export($expected, true) . ', recibido ' . var_export($actual, true));
        }
    }

    public static function throws(callable $fn, string $code = '', string $message = 'Se esperaba una excepción'): Throwable
    {
        try {
            $fn();
        } catch (Throwable $error) {
            if ($code !== '' && (!$error instanceof FiscalException || $error->errorCode() !== $code)) {
                throw new RuntimeException("Código esperado {$code}, recibido " . ($error instanceof FiscalException ? $error->errorCode() : get_class($error) . ': ' . $error->getMessage()));
            }
            return $error;
        }
        throw new RuntimeException($message);
    }

    public static function finish(): never
    {
        fwrite(STDOUT, sprintf("\nResultado: %d OK, %d con error\n", self::$pass, self::$fail));
        foreach (self::$failures as $failure) fwrite(STDOUT, " - {$failure}\n");
        exit(self::$fail > 0 ? 1 : 0);
    }
}

/** Transporte WSFE falso en memoria para pruebas unitarias. */
final class FakeTransport implements WsfeTransport
{
    public array $calls = [];
    /** @var array<string,callable|array> */
    public array $responses = [];

    public function call(string $method, array $params): array
    {
        $this->calls[] = [$method, $params];
        $response = $this->responses[$method] ?? null;
        if (is_callable($response)) return $response($params);
        if (is_array($response)) return $response;
        throw new FiscalTransportException("Sin respuesta para {$method}");
    }
}
