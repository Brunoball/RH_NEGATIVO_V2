<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_servicio.php';
require_once __DIR__ . '/fiscal_consultas.php';

/** Señal interna: otra solicitud con la misma clave ya registró la operación. */
final class FiscalOperacionDuplicada extends RuntimeException
{
}

/**
 * Cobro de cuotas con facturación. Reutiliza íntegramente el flujo económico
 * existente (CuotasRegistros::guardarObjetivos) y agrega, dentro de su misma
 * transacción, la operación idempotente y la intención fiscal persistida.
 * La emisión ocurre DESPUÉS del commit, fuera de los bloqueos de socios.
 */
final class FiscalCobro
{
    public static function solicitado(array $body): bool
    {
        if (!array_key_exists('facturar', $body)) return false;
        $value = $body['facturar'];
        if (FiscalConfig::parseBool(is_scalar($value) ? $value : false)) return true;
        if (is_scalar($value) && in_array(strtolower(trim((string)$value)), ['0','false','off','no'], true)) return false;
        if ($value === false) return false;
        throw new FiscalException('Indicá si corresponde facturar el pago.', 'FACTURAR_INVALIDO', 422);
    }

    public static function claveIdempotencia(mixed $value): string
    {
        $key = trim((string)$value);
        if (!preg_match('/^[A-Za-z0-9_-]{16,80}$/', $key)) {
            throw new FiscalException('Falta la clave de operación. Volvé a abrir el formulario e intentá nuevamente.', 'IDEMPOTENCIA_REQUERIDA', 422);
        }
        return $key;
    }

    public static function hashSolicitud(array $body): string
    {
        unset($body['idempotency_key'], $body['action']);
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (!is_array($value)) return is_bool($value) ? ($value ? '1' : '0') : (string)$value;
            $isList = array_is_list($value);
            $result = [];
            foreach ($value as $key => $item) $result[$key] = $normalize($item);
            if (!$isList) ksort($result);
            return $result;
        };
        return hash('sha256', (string)json_encode($normalize($body), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param callable(array $hooks): array $registrarPagos Ejecuta el flujo económico existente.
     */
    public static function registrar(array $auth, array $body, callable $registrarPagos, string $origenPago = "CUOTA"): array
    {
        FiscalContexto::cargarEscenarioDesdeSolicitud();
        $db = $auth['db'];
        FiscalRepo::requerirTablas($db);

        $key = self::claveIdempotencia($body['idempotency_key'] ?? null);
        if ($origenPago !== 'CUOTA') FiscalRepo::requerirInscripciones($db);
        $datos = $body;
        unset($datos['idempotency_key'], $datos['action']);
        $hash = self::hashSolicitud($origenPago === 'CUOTA' ? $body : ['origen_pago'=>$origenPago,'datos'=>$datos]);
        $userId = isset($auth['id_usuario']) ? (int)$auth['id_usuario'] : null;

        // Recuperar una operación confirmada no depende de que la emisión
        // siga habilitada. La intención original ya está persistida.
        $existing = FiscalRepo::operacionPorClave($db, $key);
        if ($existing !== null) return self::reintento($auth, $existing, $hash, 'COBRO');

        $availability = FiscalContexto::disponibilidad($auth);
        if (!$availability['disponible']) {
            throw new FiscalException(
                (string)$availability['motivo'] . ' Desmarcá "Facturar pago" para registrarlo sin factura.',
                (string)$availability['codigo'],
                409
            );
        }
        $entorno = (string)$availability['entorno'];

        $operationId = null;
        $comprobantes = [];
        try {
            $result = $registrarPagos([
                'antes' => static function (PDO $db, array $partnerIds) use (&$operationId, $key, $hash, $entorno, $userId): void {
                    FiscalPreparacion::validarReceptores($db, $partnerIds, $entorno);
                    try {
                        $operationId = FiscalRepo::crearOperacion($db, 'COBRO', $key, $hash, $entorno, $userId);
                    } catch (PDOException $error) {
                        if (duplicate_key($error)) throw new FiscalOperacionDuplicada();
                        throw $error;
                    }
                },
                'despues' => static function (PDO $db, array $lines, array $response) use (&$operationId, &$comprobantes, $entorno, $userId, $origenPago): void {
                    if (!$db->inTransaction()) throw new LogicException('Cobro fuera de transacción.');
                    FiscalRepo::guardarRespuestaOperacion($db, (int)$operationId, $response);
                    $comprobantes = $origenPago === 'CUOTA'
                        ? FiscalPreparacion::prepararCobro($db, (int)$operationId, $entorno, $lines, $userId)
                        : FiscalPreparacion::prepararInscripcion($db, (int)$operationId, $entorno, $lines[0], $userId);
                },
            ]);
        } catch (FiscalOperacionDuplicada) {
            $existing = FiscalRepo::operacionPorClave($db, $key);
            if ($existing === null) throw new FiscalException('No se pudo confirmar la operación. Reintentá.', 'OPERACION_EN_CURSO', 409);
            return self::reintento($auth, $existing, $hash, 'COBRO');
        }


        try {
            audit_change($db, $auth, 'facturacion', 'INSERT', 'fe_operaciones', (int)$operationId, 'Cobro con facturación registrado.', null, [
                'entorno' => $entorno,
                'comprobantes' => $comprobantes,
                'pagos' => $origenPago === 'CUOTA' ? array_map(static fn(array $item): int => (int)$item['id_pago'], $result['items'] ?? []) : [],
                'inscripciones' => $origenPago !== 'CUOTA' ? [(int)$result['item']['id_inscripcion']] : [],
                'socios' => array_values(array_unique(array_map(static fn(array $item): string => (string)$item['socio'], $result['items'] ?? []))),
            ]);
        } catch (Throwable $error) {
            error_log('[facturacion] auditoría de operación: ' . $error->getMessage());
        }

        self::procesar($auth, $comprobantes);
        return $result + ['facturacion' => FiscalConsultas::resumenOperacion($db, (int)$operationId)];
    }

    /** Reintento idempotente: no registra pagos nuevos; sólo informa y avanza lo pendiente. */
    private static function reintento(array $auth, array $operation, string $hash, string $tipo): array
    {
        if (($operation['id_usuario'] ?? null) != ($auth['id_usuario'] ?? null)
            || FiscalContexto::esSolicitudE2E($auth) !== ($operation['entorno'] === 'MOCK')
            || !hash_equals((string)$operation['hash_solicitud'], $hash) || $operation['tipo'] !== $tipo) {
            throw new FiscalException('La clave de operación ya fue utilizada con datos distintos.', 'IDEMPOTENCIA_CONFLICTO', 409);
        }
        $response = json_decode((string)($operation['respuesta'] ?? ''), true);
        if (!is_array($response)) {
            throw new FiscalException('La operación ya se está procesando. Esperá unos segundos y actualizá la pantalla.', 'OPERACION_EN_CURSO', 409);
        }
        $db = $auth['db'];
        $ids = array_map(static fn(array $row): int => (int)$row['id_comprobante'], FiscalRepo::comprobantesOperacion($db, (int)$operation['id_operacion']));
        // El servicio mantiene su propio control de entorno/emisión; si la
        // integración fue cortada, devolvemos igualmente el cobro existente.
        if (FiscalContexto::puedeConsultarEntorno((string)$operation['entorno'])) {
            self::procesar($auth, $ids);
        }
        return $response + [
            'facturacion' => FiscalConsultas::resumenOperacion($db, (int)$operation['id_operacion']),
            'reintento_idempotente' => true,
        ];
    }

    public static function procesar(array $auth, array $ids): void
    {
        if ($ids === []) return;
        ignore_user_abort(true); // El cierre del navegador no interrumpe una operación fiscal.
        $budget = FiscalConfig::syncBudgetSeconds();
        @set_time_limit($budget + 150);
        $service = new FiscalServicio($auth['db'], 'WEB', isset($auth['id_usuario']) ? (int)$auth['id_usuario'] : null, $auth);
        $service->procesarVarios($ids, microtime(true) + $budget);
    }
}

/**
 * Reversión de un pago facturado: Nota de Crédito C total y, sólo después de
 * su autorización, la reversión económica existente (eliminación del pago).
 *
 * Granularidad: la reversión parcial de una factura que agrupa varias cuotas
 * NO se admite en esta etapa. Se revierte la factura completa (todas sus
 * cuotas) con una única NC por el mismo importe, previa confirmación explícita.
 */
final class FiscalReversion
{
    public static function revertir(array $auth, array $body, bool $inscripcion = false): array
    {
        FiscalContexto::cargarEscenarioDesdeSolicitud();
        $db = $auth['db'];
        FiscalRepo::requerirTablas($db);

        if ($inscripcion) FiscalRepo::requerirInscripciones($db);
        $campo = $inscripcion ? 'id_inscripcion' : 'id_pago';
        $paymentId = filter_var($body[$campo] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($paymentId === false) throw new FiscalException('El identificador del pago no es válido.', 'VALIDATION_ERROR', 422);
        $motivo = clean_text($body['motivo'] ?? '', 500);
        if (mb_strlen($motivo) < 5) {
            throw new FiscalException('Indicá el motivo de la reversión (mínimo 5 caracteres).', 'MOTIVO_REQUERIDO', 422);
        }
        $key = FiscalCobro::claveIdempotencia($body['idempotency_key'] ?? null);
        $hash = FiscalCobro::hashSolicitud([$campo => $paymentId, 'motivo' => $motivo]);
        $userId = isset($auth['id_usuario']) ? (int)$auth['id_usuario'] : null;

        $existingOperation = FiscalRepo::operacionPorClave($db, $key);
        if ($existingOperation !== null) {
            if (($existingOperation['id_usuario'] ?? null) != $userId
                || FiscalContexto::esSolicitudE2E($auth) !== ($existingOperation['entorno'] === 'MOCK')
                || !hash_equals((string)$existingOperation['hash_solicitud'], $hash) || $existingOperation['tipo'] !== 'REVERSION') {
                throw new FiscalException('La clave de operación ya fue utilizada con datos distintos.', 'IDEMPOTENCIA_CONFLICTO', 409);
            }
            $rows = FiscalRepo::comprobantesOperacion($db, (int)$existingOperation['id_operacion']);
            if ($rows === []) throw new FiscalException('La reversión ya se está procesando.', 'OPERACION_EN_CURSO', 409);
            FiscalCobro::procesar($auth, [(int)$rows[0]['id_comprobante']]);
            return self::resultado($db, (int)$rows[0]['id_comprobante'], true);
        }

        $line = $inscripcion ? FiscalRepo::inscripcionActiva($db, (int)$paymentId) : FiscalRepo::lineaActivaPorPago($db, (int)$paymentId);
        if ($line === null && $inscripcion) {
            $q = $db->prepare("SELECT n.id_comprobante, n.entorno FROM fe_inscripcion_vinculos v
                JOIN fe_comprobantes f ON f.id_comprobante=v.id_comprobante
                JOIN fe_comprobantes n ON n.nc_activa_para=f.id_comprobante
                WHERE v.id_inscripcion_origen=? AND n.estado_fiscal='AUTORIZADO'
                AND n.estado_reversion='COMPLETADA' LIMIT 1");
            $q->execute([$paymentId]);
            $previous = $q->fetch(PDO::FETCH_ASSOC);
            if ($previous && FiscalContexto::esSolicitudE2E($auth) === ($previous['entorno'] === 'MOCK')) {
                return self::resultado($db,(int)$previous['id_comprobante'],true);
            }
        }
        if ($line === null) {
            throw new FiscalException('El pago no tiene una factura activa. Usá la eliminación habitual.', 'PAGO_SIN_FACTURA', 409);
        }
        $factura = FiscalRepo::comprobante($db, (int)$line['id_comprobante']);
        if ($factura === null || $factura['clase'] !== 'FACTURA' || FiscalRepo::esInscripcion($factura) !== $inscripcion) {
            throw new FiscalException('No se encontró la factura del pago.', 'COMPROBANTE_NO_ENCONTRADO', 404);
        }
        if (FiscalContexto::esSolicitudE2E($auth) !== ($factura['entorno'] === 'MOCK')) {
            throw new FiscalException('Entorno fiscal incompatible.', 'E2E_SCOPE_BLOCKED', 409);
        }
        if ($factura['estado_fiscal'] !== 'AUTORIZADO') {
            throw new FiscalException(
                'La factura de este pago todavía no tiene un resultado fiscal definitivo. No se puede revertir hasta que se resuelva.',
                'FACTURACION_EN_CURSO',
                409
            );
        }
        $existingNc = FiscalRepo::notaCreditoVigente($db, (int)$factura['id_comprobante']);
        if ($existingNc !== null) {
            FiscalCobro::procesar($auth, [(int)$existingNc['id_comprobante']]);
            return self::resultado($db, (int)$existingNc['id_comprobante'], true);
        }

        $availability = FiscalContexto::disponibilidad($auth);
        if (!$availability['disponible'] || $availability['entorno'] !== $factura['entorno']) {
            throw new FiscalException(
                'No se puede revertir un pago facturado mientras la emisión fiscal no esté habilitada: primero debe emitirse la Nota de Crédito C.',
                'FACTURACION_NO_HABILITADA',
                409
            );
        }

        try {
            $ncId = transaction($db, static function () use ($db, $factura, $key, $hash, $motivo, $userId, $inscripcion): int {
                $locked = FiscalRepo::comprobante($db, (int)$factura['id_comprobante'], true);
                if ($locked['estado_fiscal'] !== 'AUTORIZADO') {
                    throw new FiscalException('La factura cambió de estado. Actualizá la pantalla.', 'FACTURACION_EN_CURSO', 409);
                }
                if (FiscalRepo::notaCreditoVigente($db, (int)$locked['id_comprobante']) !== null) {
                    throw new FiscalOperacionDuplicada();
                }
                if ($inscripcion) {
                    FiscalServicio::validarInscripcion($db, $locked, true);
                } else {
                $lines = FiscalRepo::lineas($db, (int)$locked['id_comprobante'], true);
                $active = array_values(array_filter($lines, static fn(array $l): bool => $l['id_pago'] !== null));
                if ($active === [] || count($active) !== count($lines)) {
                    throw new FiscalException('La factura no conserva todos sus pagos activos. Revisión manual requerida.', 'REVERSION_INCONSISTENTE', 409);
                }
                FiscalServicio::validarPagos($db, $locked, $lines);
                $paymentIds = array_map(static fn(array $l): int => (int)$l['id_pago'], $active);
                $placeholders = implode(',', array_fill(0, count($paymentIds), '?'));
                $archived = 'NULL';
                try {
                    $db->query('SELECT 1 FROM socios_eliminados LIMIT 0');
                    $archived = 'EXISTS(SELECT 1 FROM socios_eliminados se WHERE se.id_socio = p.id_socio)';
                } catch (PDOException $e) {
                    if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e;
                    // Instalaciones sin archivo de socios eliminados: no hay pagos protegidos.
                }
                $check = $db->prepare(
                    "SELECT p.id_pago, p.estado, {$archived} AS eliminado
                     FROM pagos p WHERE p.id_pago IN ({$placeholders}) FOR UPDATE"
                );
                $check->execute($paymentIds);
                $rows = $check->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows) !== count($paymentIds)) {
                    throw new FiscalException('Alguno de los pagos de la factura ya no existe.', 'REVERSION_INCONSISTENTE', 409);
                }
                foreach ($rows as $row) {
                    if ((int)$row['eliminado'] === 1) {
                        throw new FiscalException(
                            'La factura incluye pagos de un socio eliminado, que se conservan como trazabilidad contable.',
                            'MOVIMIENTO_HISTORICO_PROTEGIDO',
                            409
                        );
                    }
                }
                }
                try {
                    $operationId = FiscalRepo::crearOperacion($db, 'REVERSION', $key, $hash, (string)$locked['entorno'], $userId);
                    return FiscalPreparacion::prepararNotaCredito($db, $operationId, $locked, $motivo, $userId);
                } catch (PDOException $error) {
                    if (duplicate_key($error)) throw new FiscalOperacionDuplicada();
                    throw $error;
                }
            });
        } catch (FiscalOperacionDuplicada) {
            $existingNc = FiscalRepo::notaCreditoVigente($db, (int)$factura['id_comprobante']);
            if ($existingNc === null) throw new FiscalException('La reversión ya se está procesando.', 'OPERACION_EN_CURSO', 409);
            return self::resultado($db, (int)$existingNc['id_comprobante'], true);
        }

        try {
            audit_change($db, $auth, 'facturacion', 'INSERT', 'fe_comprobantes', $ncId, 'Reversión fiscal solicitada.', null, [
                'factura' => (int)$factura['id_comprobante'],
                'receptor' => $factura['receptor_nombre'],
                'importe' => $factura['importe_total'],
                'motivo' => $motivo,
                'entorno' => $factura['entorno'],
            ]);
        } catch (Throwable $error) {
            error_log('[facturacion] auditoría de reversión: ' . $error->getMessage());
        }

        FiscalCobro::procesar($auth, [$ncId]);
        return self::resultado($db, $ncId, false);
    }

    private static function resultado(PDO $db, int $ncId, bool $existente): array
    {
        $nc = FiscalRepo::comprobante($db, $ncId);
        $factura = FiscalRepo::comprobante($db, (int)$nc['id_comprobante_asociado']);
        if ($nc['estado_fiscal'] === 'RECHAZADO') {
            $summary = FiscalConsultas::resumen($nc);
            throw new FiscalException(
                'ARCA rechazó la Nota de Crédito. El pago NO fue revertido. ' . implode(' · ', $summary['detalle_rechazo']),
                'NC_RECHAZADA',
                422,
                ['nota_credito' => $summary]
            );
        }
        $complete = $nc['estado_fiscal'] === 'AUTORIZADO' && $nc['estado_reversion'] === 'COMPLETADA';
        if ($complete) {
            $message = FiscalRepo::esInscripcion($factura) ? 'Nota de Crédito C autorizada. La inscripción volvió a quedar pendiente.' : 'Nota de Crédito C autorizada. El pago fue revertido y los períodos volvieron a figurar como deuda.';
        } elseif ($nc['estado_fiscal'] === 'AUTORIZADO') {
            $message = 'Nota de Crédito C autorizada. La reversión del pago quedó pendiente y se completará automáticamente.';
        } else {
            $message = 'La Nota de Crédito quedó pendiente de confirmación de ARCA. El pago se revertirá automáticamente cuando se confirme; no vuelvas a solicitar la reversión.';
        }
        return [
            'reversion' => [
                'completada' => $complete,
                'existente' => $existente,
                'estado_fiscal' => $nc['estado_fiscal'],
                'estado_reversion' => $nc['estado_reversion'],
            ],
            'factura' => FiscalConsultas::resumen($factura, $nc),
            'nota_credito' => FiscalConsultas::resumen($nc),
            'mensaje' => $message,
        ];
    }
}
