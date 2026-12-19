<?php
declare(strict_types=1);

/**
 * Recuperación fiscal (tarea programada / ejecución manual).
 *
 * Avanza comprobantes pendientes sin emitir dos veces:
 *  - PENDIENTE           -> solicita CAE con numeración obtenida de ARCA.
 *  - EN_PROCESO/INCIERTO -> concilia con FECompConsultar ANTES de reintentar.
 *  - NC autorizada       -> completa la reversión económica pendiente.
 *  - Documento pendiente -> regenera el PDF desde el snapshot y lo sube a R2.
 *
 * Uso:
 *   php backend/cli/fiscal_recuperar.php [--limite=50] [--id=123] [--entorno=MOCK]
 *   php backend/cli/fiscal_recuperar.php --resolver-conflicto=123
 *
 * Por defecto procesa sólo el entorno fiscal configurado (PRODUCCION u
 * HOMOLOGACION). Los comprobantes simulados (MOCK) se procesan únicamente con
 * --entorno=MOCK (uso local de testing).
 */
require_once __DIR__ . '/fiscal_bootstrap.php';

$options = cli_options(['limite', 'id', 'entorno', 'resolver-conflicto', 'tiempo']);
$db = app_db();
try {
    FiscalRepo::requerirTablas($db);
} catch (FiscalException $error) {
    cli_line($error->getMessage());
    exit(2);
}

$lockFile = null;
try {
    $lockPath = FiscalConfig::cacheDir() . '/recuperacion_fiscal.lock';
    $lockFile = fopen($lockPath, 'c');
    if ($lockFile === false || !flock($lockFile, LOCK_EX | LOCK_NB)) {
        cli_line('Otra ejecución de la recuperación fiscal está en curso. Se omite esta ejecución.');
        exit(0);
    }
} catch (FiscalConfigException $error) {
    cli_line('Configuración fiscal privada no disponible: ' . $error->getMessage());
    exit(2);
}

$service = new FiscalServicio($db, 'CLI', null, null);

if (isset($options['resolver-conflicto'])) {
    $id = filter_var($options['resolver-conflicto'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        cli_line('ID de comprobante inválido.');
        exit(64);
    }
    try {
        $result = $service->resolverConflicto((int)$id);
        cli_line("Comprobante {$id}: conflicto revisado. Nuevo estado: {$result}.");
        exit(0);
    } catch (Throwable $error) {
        cli_line("Comprobante {$id}: " . $error->getMessage());
        exit(1);
    }
}

$entorno = strtoupper((string)($options['entorno'] ?? ''));
if ($entorno === '') {
    try {
        $entorno = FiscalConfig::entorno();
    } catch (FiscalConfigException $error) {
        cli_line($error->getMessage());
        exit(2);
    }
}
if (!in_array($entorno, ['PRODUCCION', 'HOMOLOGACION', 'MOCK'], true)) {
    cli_line('Entorno inválido.');
    exit(64);
}
if (!FiscalContexto::puedeConsultarEntorno($entorno)) {
    $pending = FiscalRepo::pendientesRecuperacion($db, 500, $entorno);
    cli_line(sprintf('La integración fiscal del entorno %s no está habilitada. Comprobantes pendientes sin procesar: %d.', $entorno, count($pending)));
    exit(0);
}
if (!FiscalContexto::puedeProcesarEntorno($entorno)) {
    cli_line("Emisión deshabilitada en {$entorno}: sólo se concilian resultados inciertos, se completan reversiones y documentos. No se solicitarán CAE nuevos.");
}

$limit = max(1, min(500, (int)($options['limite'] ?? 50)));
$seconds = max(30, min(900, (int)($options['tiempo'] ?? 240)));
$ids = isset($options['id'])
    ? [(int)$options['id']]
    : FiscalRepo::pendientesRecuperacion($db, $limit, $entorno);

if ($ids === []) {
    cli_line("Sin comprobantes pendientes en {$entorno}.");
    exit(0);
}

$deadline = microtime(true) + $seconds;
$failures = 0;
foreach ($ids as $id) {
    if (microtime(true) >= $deadline) {
        cli_line('Se alcanzó el tiempo máximo de esta ejecución. El resto se procesará en la próxima.');
        break;
    }
    $before = FiscalRepo::comprobante($db, (int)$id);
    if ($before === null || $before['entorno'] !== $entorno) continue;
    try {
        $service->procesar((int)$id, $deadline);
    } catch (Throwable $error) {
        $failures++;
        error_log('[facturacion][cli] ' . (int)$id . ': ' . $error->getMessage());
    }
    $after = FiscalRepo::comprobante($db, (int)$id);
    cli_line(sprintf(
        'Comprobante %d (%s): fiscal %s -> %s · documento %s · reversión %s%s',
        (int)$id,
        $after['clase'],
        $before['estado_fiscal'],
        $after['estado_fiscal'],
        $after['estado_documental'],
        $after['estado_reversion'],
        $after['ultimo_error'] ? ' · ' . $after['ultimo_error'] : ''
    ));
}
exit($failures > 0 ? 1 : 0);
