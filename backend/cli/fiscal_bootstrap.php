<?php
declare(strict_types=1);

/**
 * Arranque común de los procesos CLI fiscales. Bloquea cualquier ejecución
 * vía web (además del .htaccess de este directorio).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/http.php';
require_once __DIR__ . '/../core/domain.php';
require_once __DIR__ . '/../modules/facturacion/fiscal_cobro.php';

date_default_timezone_set((string)env_value('APP_TIMEZONE', 'America/Argentina/Cordoba'));
ini_set('display_errors', '0');
ini_set('log_errors', '1');

function cli_options(array $allowed): array
{
    $options = [];
    foreach (array_slice($_SERVER['argv'] ?? [], 1) as $arg) {
        if (!preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m) || !in_array($m[1], $allowed, true)) {
            fwrite(STDERR, "Opción no reconocida: {$arg}\n");
            exit(64);
        }
        $options[$m[1]] = $m[2] ?? true;
    }
    return $options;
}

function cli_line(string $text): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $text . PHP_EOL);
}
