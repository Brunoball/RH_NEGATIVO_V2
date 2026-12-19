<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/../config/cors.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/http.php';
require_once __DIR__ . '/../core/request.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/router.php';
require_once __DIR__ . '/../core/domain.php';

require_once __DIR__ . '/../modules/auth/routes.php';
require_once __DIR__ . '/../modules/dashboard/routes.php';
require_once __DIR__ . '/../modules/socios/routes.php';
require_once __DIR__ . '/../modules/cuotas/routes.php';
require_once __DIR__ . '/../modules/categorias/routes.php';
require_once __DIR__ . '/../modules/configuracion/routes.php';
require_once __DIR__ . '/../modules/usuarios/routes.php';
require_once __DIR__ . '/../modules/contable/routes.php';
require_once __DIR__ . '/../modules/facturacion/routes.php';

date_default_timezone_set((string)env_value('APP_TIMEZONE', 'America/Argentina/Cordoba'));
ini_set('display_errors', (e2e_is_local_environment() && env_bool('APP_DEBUG', false)) ? '1' : '0');

$router = new Router();
$router->register('health', 'GET', static function () {
    json_response([
        'exito' => true,
        'servicio' => 'rh-negativo-api',
        'estado' => 'ok',
        'fecha' => date(DATE_ATOM),
    ]);
}, false);

register_auth_routes($router);
register_dashboard_routes($router);
register_socios_routes($router);
register_cuotas_routes($router);
register_categorias_routes($router);
register_configuracion_routes($router);
register_usuarios_routes($router);
register_contable_routes($router);
register_facturacion_routes($router);
if (e2e_is_local_environment() && env_bool('RH_E2E_ROUTES', false)
    && in_array(env_value('DB_HOST'), ['localhost', '127.0.0.1', '::1'], true)
    && preg_match('/^(?:rh_neg_v2|rh_test_[a-z0-9_]+)$/D', (string)env_value('DB_NAME'))
    && !FiscalConfig::enabled() && !FiscalConfig::allowRealEmission()) {
    require_once __DIR__ . '/../modules/testing_cleanup/routes.php';
    require_once __DIR__ . '/../modules/testing_safety/routes.php';
    register_testing_cleanup_routes($router);
    register_testing_safety_routes($router);
}

try {
    $router->dispatch(request_action());
} catch (Throwable $error) {
    error_log('[api] ' . get_class($error) . ' ' . basename($error->getFile()) . ':' . $error->getLine());
    $payload = ['exito' => false, 'mensaje' => 'Error interno del servidor.'];
    if ((e2e_is_local_environment() && env_bool('APP_DEBUG', false))) $payload['detalle'] = $error->getMessage();
    json_response($payload, 500);
}
