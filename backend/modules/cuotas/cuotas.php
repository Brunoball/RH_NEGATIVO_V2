<?php
declare(strict_types=1);

require_once __DIR__ . '/cuotas_registros.php';
require_once __DIR__ . '/../facturacion/facturacion.php';

final class Cuotas extends CuotasRegistros
{
    public static function listar(): never
    {
        $auth = auth_context();
        api_success(self::listarDatos($auth['db'], $_GET));
    }

    public static function totalesEstado(): never
    {
        $auth = auth_context();
        api_success(self::totalesEstadoDatos($auth['db'], $_GET));
    }

    public static function catalogos(): never
    {
        $auth = auth_context();
        $year = isset($_GET['anio']) && $_GET['anio'] !== ''
            ? self::validarAnio($_GET['anio'])
            : (int)date('Y');
        $periodId = isset($_GET['mes']) && $_GET['mes'] !== ''
            ? (int)self::periodo($auth['db'], $_GET['mes'])['id_periodo']
            : 1;
        api_success(self::catalogosDatos($auth['db'], $year, $periodId));
    }

    public static function contextoPago(): never
    {
        $auth = auth_context();
        $partnerId = positive_id($_GET['id_socio'] ?? null, 'socio');
        $year = self::validarAnio($_GET['anio'] ?? date('Y'));
        $periodId = (int)self::periodo(
            $auth['db'],
            $_GET['mes'] ?? $_GET['id_periodo'] ?? null
        )['id_periodo'];
        $date = self::fechaPago($_GET['fecha_pago'] ?? date('Y-m-d'));
        api_success(self::contextoPagoDatos($auth['db'], $partnerId, $year, $periodId, $date));
    }

    public static function contextosPago(): never
    {
        $auth = auth_context();
        $partnerId = positive_id($_GET['id_socio'] ?? null, 'socio');
        $year = self::validarAnio($_GET['anio'] ?? date('Y'));
        $date = self::fechaPago($_GET['fecha_pago'] ?? date('Y-m-d'));
        api_success([
            'anio' => $year,
            'fecha_pago' => $date,
            'periodos' => self::contextosPagoDatos($auth['db'], $partnerId, $year, $date),
            'inscripcion' => self::contextoInscripcionDatos($auth['db'], $partnerId, FiscalContexto::esSolicitudE2E($auth)),
        ]);
    }

    public static function registrarInscripcion(): never
    {
        $auth = require_admin();
        $body = request_body();
        Facturacion::seguro(static function () use ($auth,$body): void {
            if (!FiscalCobro::solicitado($body)) {
                api_success(['item'=>self::registrarInscripcionDatos($auth,$body)],'Inscripción pagada correctamente.');
            }
            $result = FiscalCobro::registrar($auth,$body,static function (array $hooks) use ($auth,$body): array {
                $item = self::registrarInscripcionDatos($auth,$body,false,$hooks);
                return ['item'=>$item,'items'=>[$item]];
            },'INSCRIPCION_NUEVA');
            api_success($result,'Inscripción registrada. '.$result['facturacion']['mensaje']);
        });
    }

    public static function facturarInscripcionExistente(): never
    {
        $auth = require_admin();
        $body = request_body();
        Facturacion::seguro(static function () use ($auth,$body): void {
            if (!FiscalCobro::solicitado($body)) throw new FiscalException('Confirmá la facturación.','VALIDATION_ERROR',422);
            $result = FiscalCobro::registrar($auth,$body,
                static fn(array $hooks): array => self::facturarInscripcionExistenteDatos($auth,$body,$hooks),
                'INSCRIPCION_EXISTENTE');
            api_success($result,'Inscripción existente. '.$result['facturacion']['mensaje']);
        });
    }

    public static function condonarInscripcion(): never
    {
        $auth = require_admin();
        $item = self::registrarInscripcionDatos($auth, request_body(), true);
        api_success(['item' => $item], 'Inscripción condonada correctamente.');
    }

    public static function eliminarInscripcion(): never
    {
        $auth = require_admin();
        $item = self::eliminarInscripcionDatos($auth, request_body());
        api_success(
            ['item' => $item],
            $item['estado'] === 'CONDONADO'
                ? 'Condonación de inscripción eliminada correctamente. La inscripción volvió a quedar pendiente.'
                : 'Pago de inscripción eliminado correctamente. La inscripción volvió a quedar pendiente.'
        );
    }

    public static function registrarPago(): never
    {
        $auth = require_admin();
        $body = request_body();
        try {
            $facturar = FiscalCobro::solicitado($body);
        } catch (FiscalException $error) {
            api_error($error->getMessage(), $error->errorCode(), $error->httpStatus());
        }
        if ($facturar) {
            // Cobro con Factura C: mismo flujo económico + intención fiscal
            // persistida en la misma transacción. Sin "facturar" nada cambia.
            Facturacion::seguro(static function () use ($auth, $body): void {
                $result = FiscalCobro::registrar(
                    $auth,
                    $body,
                    static fn(array $hooks): array => self::registrarPagosDatos($auth, $body, $hooks)
                );
                $count = count($result['items']);
                api_success(
                    $result,
                    ($count > 1 ? 'Pagos registrados. ' : 'Pago registrado. ') . $result['facturacion']['mensaje']
                );
            });
        }
        $result = self::registrarPagosDatos($auth, $body);
        api_success(
            $result,
            count($result['items']) > 1
                ? 'Pagos registrados correctamente.'
                : 'Pago registrado correctamente.'
        );
    }

    public static function registrarPagos(): never
    {
        self::registrarPago();
    }

    public static function condonarPago(): never
    {
        $auth = require_admin();
        $result = self::condonarPagoDatos($auth, request_body());
        api_success(
            [
                'item' => $result['items'][0],
                'comprobante' => $result['comprobante'],
            ],
            'Cuota condonada correctamente. El período ya no figura como deuda.'
        );
    }

    public static function eliminarPago(): never
    {
        $auth = require_admin();
        $item = self::eliminarPagoDatos($auth, request_body());
        api_success(
            ['item' => $item],
            $item['estado'] === 'CONDONADO'
                ? 'Condonación eliminada correctamente. El período volvió a quedar como deuda.'
                : 'Pago eliminado correctamente. El período volvió a quedar como deuda.'
        );
    }

    /** Alias conservados para clientes anteriores. */
    public static function registrarCobro(): never
    {
        self::registrarPago();
    }

    public static function anular(): never
    {
        self::eliminarPago();
    }
}
