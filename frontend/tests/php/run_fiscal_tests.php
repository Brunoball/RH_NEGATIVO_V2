<?php
declare(strict_types=1);

/**
 * Suite PHP de facturación electrónica (sin ARCA ni R2 reales).
 *
 *   php tests/php/run_fiscal_tests.php             -> pruebas unitarias
 *   FISCAL_TEST_DB=1 php tests/php/run_fiscal_tests.php
 *                                                  -> + integración con base LOCAL
 *
 * La integración exige APP_ENV local/testing en el .env del backend y se
 * niega a correr contra producción.
 */
require __DIR__ . '/fiscal_bootstrap_test.php';
require __DIR__ . '/fiscal_unit_tests.php';

if (getenv('FISCAL_TEST_DB') === '1') {
    $env = strtolower((string)env_value('APP_ENV', 'production'));
    if (!in_array($env, ['local', 'dev', 'development', 'test', 'testing'], true)) {
        fwrite(STDERR, "La integración sólo corre con APP_ENV local/testing.\n");
        exit(2);
    }
    if (!in_array(env_value('DB_HOST'), ['localhost','127.0.0.1','::1'], true)
        || !preg_match('/^rh_test_[a-z0-9_]+$/D', (string)env_value('DB_NAME'))
        || getenv('RH_TEST_ISOLATED') !== '1' || !function_exists('posix_kill') || !function_exists('pcntl_fork')) {
        fwrite(STDERR, "Se requiere base local exclusiva rh_test_*, RH_TEST_ISOLATED=1, POSIX y pcntl.\n");
        exit(2);
    }
    require __DIR__ . '/fiscal_integration_tests.php';
} else {
    fwrite(STDOUT, "\n(Integración omitida: definí FISCAL_TEST_DB=1 para ejecutarla contra la base local.)\n");
}

$dir = RH_TEST_PRIVATE;
exec('rm -rf ' . escapeshellarg($dir));
T::finish();
