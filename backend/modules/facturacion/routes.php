<?php
declare(strict_types=1);

require_once __DIR__ . '/facturacion.php';

function register_facturacion_routes(Router $router): void
{
    $router->register('facturacion_estado', 'GET', [Facturacion::class, 'estado'], true);
    $router->register('facturacion_comprobantes', 'GET', [Facturacion::class, 'comprobantes'], true);
    $router->register('facturacion_comprobante_pdf', 'GET', [Facturacion::class, 'pdf'], true);
    $router->register('facturacion_revertir_pago', 'POST', [Facturacion::class, 'revertirPago'], true);
    $router->register('facturacion_revertir_inscripcion', 'POST', [Facturacion::class, 'revertirInscripcion'], true);
    $router->register('facturacion_reintentar', 'POST', [Facturacion::class, 'reintentar'], true);
}
