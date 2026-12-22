<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_cobro.php';
require_once __DIR__ . '/fiscal_rechazos.php';

/**
 * Endpoints de facturación electrónica. Todas las acciones exigen sesión
 * (Router). Las escrituras exigen rol admin y pasan por el guard E2E.
 */
final class Facturacion
{
    /** Ejecuta un handler traduciendo errores fiscales a respuestas seguras. */
    public static function seguro(callable $handler): never
    {
        try {
            $handler();
        } catch (FiscalException $error) {
            api_error($error->getMessage(), $error->errorCode(), $error->httpStatus(), $error->details());
        } catch (FiscalConfigException $error) {
            error_log('[facturacion] Configuración: ' . $error->getMessage());
            api_error('La facturación electrónica no está disponible: la configuración fiscal está incompleta.', 'FACTURACION_CONFIGURACION_INCOMPLETA', 503);
        } catch (FiscalTransportException $error) {
            error_log('[facturacion] Transporte: ' . $error->getMessage());
            api_error('No se pudo comunicar con ARCA. La operación quedó registrada y se reintentará automáticamente.', 'ARCA_NO_DISPONIBLE', 503);
        }
        api_error('La operación fiscal no devolvió respuesta.', 'FISCAL_ERROR', 500);
    }

    public static function estado(): never
    {
        self::seguro(static function (): void {
            $auth = auth_context();
            $tablas = FiscalRepo::tablasDisponibles($auth['db']);
            $availability = FiscalContexto::disponibilidad($auth);
            if (!$tablas) {
                $availability = [
                    'disponible' => false, 'entorno' => null, 'modo' => null,
                    'motivo' => 'La base de datos todavía no tiene las tablas de facturación.',
                    'codigo' => 'FACTURACION_SIN_MIGRACION',
                ];
            }
            // Diagnóstico seguro desde PHP web (extensiones, datos faltantes),
            // sólo para administradores: sin secretos, rutas ni credenciales.
            $problemas = [];
            if (($auth['rol'] ?? '') === 'admin' && !$availability['disponible']
                && !FiscalContexto::esSolicitudE2E($auth) && FiscalConfig::enabled()) {
                $problemas = FiscalConfig::realEmissionProblems();
            }
            api_success([
                'facturacion' => [
                    'problemas' => $problemas,
                    'disponible' => (bool)$availability['disponible'],
                    'modo' => $availability['modo'],
                    'simulado' => $availability['entorno'] === FiscalConfig::ENTORNO_MOCK,
                    'motivo' => $availability['motivo'],
                    'codigo' => $availability['codigo'],
                    'tablas' => $tablas,
                ],
            ]);
        });
    }

    public static function comprobantes(): never
    {
        self::seguro(static function (): void {
            $auth = auth_context();
            $db = $auth['db'];
            FiscalRepo::requerirTablas($db);
            $optional = static function (string $key, string $label, int $min = 1, ?int $max = null): ?int {
                $raw = $_GET[$key] ?? null;
                if ($raw === null || $raw === '') return null;
                $options = ['min_range' => $min];
                if ($max !== null) $options['max_range'] = $max;
                $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => $options]);
                if ($value === false) throw new FiscalException("El parámetro {$label} no es válido.", 'VALIDATION_ERROR', 422);
                return (int)$value;
            };
            $paymentId = $optional('id_pago', 'pago');
            $socioId = $optional('id_socio', 'socio');
            $year = $optional('anio', 'año', 2000, 2100);
            $periodId = $optional('id_periodo', 'período', 1, 7);
            $inscripcion = ($_GET['inscripcion'] ?? '') === '1' || ($_GET['inscripcion'] ?? null) === 1;
            if ($inscripcion && ($socioId === null || $paymentId !== null)) {
                throw new FiscalException('Indicá el socio de la inscripción.', 'VALIDATION_ERROR',422);
            }
            if (!$inscripcion && $paymentId === null && ($socioId === null || $year === null || $periodId === null)) {
                throw new FiscalException('Indicá el pago o el período a consultar.', 'VALIDATION_ERROR', 422);
            }
            $mock = FiscalContexto::esSolicitudE2E($auth);
            $items = FiscalConsultas::comprobantesRelacionados($db, $paymentId, $socioId, $year, $periodId, $inscripcion);
            api_success(['comprobantes' => array_values(array_filter($items, static fn(array $item): bool => $item['simulado'] === $mock))]);
        });
    }

    /** Descarga autenticada del PDF desde el almacenamiento privado. */
    public static function pdf(): never
    {
        self::seguro(static function (): void {
            $auth = auth_context();
            $db = $auth['db'];
            FiscalRepo::requerirTablas($db);
            $id = filter_var($_GET['id_comprobante'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) throw new FiscalException('El comprobante no es válido.', 'VALIDATION_ERROR', 422);
            $row = FiscalRepo::comprobante($db, (int)$id);
            if ($row === null) throw new FiscalException('El comprobante no existe.', 'COMPROBANTE_NO_ENCONTRADO', 404);
            if (FiscalContexto::esSolicitudE2E($auth) !== ($row['entorno'] === FiscalConfig::ENTORNO_MOCK)) {
                throw new FiscalException('El testing no puede acceder a documentos fiscales reales.', 'E2E_SCOPE_BLOCKED', 409);
            }
            if ($row['estado_fiscal'] !== 'AUTORIZADO') {
                throw new FiscalException('El comprobante no está autorizado por ARCA: no existe un documento fiscal válido.', 'COMPROBANTE_NO_AUTORIZADO', 409);
            }
            if ($row['estado_documental'] !== 'DISPONIBLE' || empty($row['storage_key']) || empty($row['pdf_sha256'])) {
                throw new FiscalException('El PDF del comprobante todavía se está generando. Reintentá en unos minutos.', 'DOCUMENTO_PENDIENTE', 409);
            }
            $key = (string)$row['storage_key'];
            FiscalStorageKeys::assertValid($key);
            $bytes = FiscalStorageKeys::forEntorno((string)$row['entorno'])->get($key);
            if (!hash_equals((string)$row['pdf_sha256'], hash('sha256', $bytes)) || !FiscalPdf::isValidPdf($bytes)) {
                error_log('[facturacion] Integridad documental fallida para el comprobante ' . (int)$id);
                throw new FiscalException('El documento almacenado no superó la verificación de integridad.', 'DOCUMENTO_INTEGRIDAD', 502);
            }
            $prefix = $row['clase'] === 'NOTA_CREDITO' ? 'NCC' : 'FC';
            $filename = sprintf('%s-%05d-%08d.pdf', $prefix, (int)$row['punto_venta'], (int)$row['numero']);
            $disposition = filter_var($_GET['descargar'] ?? false, FILTER_VALIDATE_BOOL) ? 'attachment' : 'inline';
            if (!headers_sent()) {
                header('Content-Type: application/pdf');
                header('Content-Length: ' . strlen($bytes));
                header("Content-Disposition: {$disposition}; filename=\"{$filename}\"");
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: private, no-store, max-age=0');
            }
            echo $bytes;
            exit;
        });
    }

    public static function revertirPago(): never
    {
        self::seguro(static function (): void {
            $auth = require_admin();
            $result = FiscalReversion::revertir($auth, request_body());
            api_success($result, (string)$result['mensaje']);
        });
    }

    public static function revertirInscripcion(): never
    {
        self::seguro(static function (): void {
            $auth = require_admin();
            $result = FiscalReversion::revertir($auth, request_body(), true);
            api_success($result, (string)$result['mensaje']);
        });
    }

    /** Reintenta/concilia/regenera documento de un comprobante. Nunca emite dos veces. */
    public static function reintentar(): never
    {
        self::seguro(static function (): void {
            $auth = require_admin();
            FiscalContexto::cargarEscenarioDesdeSolicitud();
            $db = $auth['db'];
            FiscalRepo::requerirTablas($db);
            $body = request_body();
            $id = filter_var($body['id_comprobante'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) throw new FiscalException('El comprobante no es válido.', 'VALIDATION_ERROR', 422);
            $row = FiscalRepo::comprobante($db, (int)$id);
            if ($row === null) throw new FiscalException('El comprobante no existe.', 'COMPROBANTE_NO_ENCONTRADO', 404);
            if (FiscalContexto::esSolicitudE2E($auth) !== ($row['entorno'] === FiscalConfig::ENTORNO_MOCK)) {
                throw new FiscalException('Entorno fiscal incompatible.', 'E2E_SCOPE_BLOCKED', 409);
            }
            if (!FiscalContexto::puedeConsultarEntorno((string)$row['entorno'])) {
                throw new FiscalException('La integración fiscal no está habilitada en este momento.', 'FACTURACION_NO_HABILITADA', 409);
            }
            if (isset($body['revision_rechazo'])) {
                if (!is_string($body['revision_rechazo'])) throw new FiscalException('Revisión inválida.', 'REVISION_INVALIDA',422);
                FiscalRechazos::reabrir($db,(int)$id,$body['revision_rechazo'],$auth);
            } elseif ($row['estado_fiscal'] === 'RECHAZADO') {
                throw new FiscalException('Revisá el rechazo y confirmá el receptor antes de emitir.', 'REVISION_REQUERIDA',409);
            }
            if ($row['estado_fiscal'] === 'PENDIENTE' && !FiscalContexto::puedeProcesarEntorno((string)$row['entorno'])) {
                throw new FiscalException('La emisión fiscal real no está habilitada: el comprobante sigue pendiente.', 'FACTURACION_NO_HABILITADA', 409);
            }
            FiscalCobro::procesar($auth, [(int)$id]);
            $row = FiscalRepo::comprobante($db, (int)$id);
            $summary = FiscalConsultas::resumen($row);
            api_success(['comprobante' => $summary], $summary['mensaje']);
        });
    }
}
