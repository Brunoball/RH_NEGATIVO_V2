<?php
declare(strict_types=1);
require_once __DIR__ . '/fiscal_bootstrap.php';

// Intervención única. No incluir en cron. La constancia se archiva fuera de la aplicación.
$args = cli_options(['id','entorno','numero','intento','constancia','confirmar']);
try {
    foreach (['id','numero','intento'] as $field) {
        if (!is_string($args[$field] ?? null) || !preg_match('/^[1-9][0-9]*$/D',$args[$field])) {
            throw new RuntimeException('Indicá ID, número e intento en decimal positivo sin relleno.');
        }
    }
    if (($args['confirmar'] ?? '') !== 'NO_PROCESADO_SIN_SOLICITUD_EN_CURSO'
        || !in_array($args['entorno'] ?? '', ['PRODUCCION','HOMOLOGACION','MOCK'],true)
        || !is_string($args['constancia'] ?? null) || !is_file($args['constancia']) || !filesize($args['constancia'])) {
        throw new RuntimeException('Se requiere entorno, constancia externa y confirmación explícita.');
    }
    (new FiscalServicio(app_db(),'CLI'))->confirmarAusencia((int)$args['id'],$args['entorno'],
        (int)$args['intento'],(int)$args['numero'],hash_file('sha256',$args['constancia']));
    cli_line('Ausencia registrada. Comprobante pendiente, sin solicitud de CAE.');
} catch (Throwable $error) {
    cli_line($error instanceof FiscalException ? $error->getMessage() : 'No se completó el control. Revisá argumentos, estado y evidencia.');
    exit(1);
}
