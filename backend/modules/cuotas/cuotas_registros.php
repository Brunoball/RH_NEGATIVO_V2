<?php
declare(strict_types=1);

require_once __DIR__ . '/cuotas_consultas.php';
require_once __DIR__ . '/../facturacion/fiscal_repositorio.php';

abstract class CuotasRegistros extends CuotasConsultas
{
    /**
     * @param array{antes?:callable,despues?:callable}|null $fiscalHooks
     *   Ganchos opcionales de facturación ejecutados DENTRO de la transacción
     *   del cobro. Sin ganchos el comportamiento es idéntico al anterior.
     */
    protected static function registrarPagosDatos(array $auth, array $body, ?array $fiscalHooks = null): array
    {
        $db = $auth['db'];
        self::validarEsquema($db);
        $date = self::fechaPago($body['fecha_pago'] ?? date('Y-m-d'));
        $medium = self::medioPago($db, $body['id_medio_pago'] ?? null);
        $targets = self::normalizarObjetivos($db, $body, $date);
        return self::guardarObjetivos($auth, $targets, $date, $medium, false, null, $fiscalHooks);
    }

    protected static function registrarInscripcionDatos(array $auth, array $body, bool $condoned = false, ?array $fiscalHooks = null): array
    {
        $db = $auth['db'];
        self::validarEsquema($db);
        $partnerId = positive_id($body['id_socio'] ?? null, 'socio');
        $date = self::fechaPago(
            ($condoned ? ($body['fecha_condonacion'] ?? $body['fecha_pago'] ?? null) : ($body['fecha_pago'] ?? null)) ?? date('Y-m-d'),
            $condoned ? 'condonación' : 'pago'
        );
        $reason = $condoned ? optional_text($body['motivo'] ?? null, 500) : null;
        $medium = null;
        $amount = 0;
        // La condonación nunca cobra dinero, aunque el cliente envíe monto/medio.
        // El endpoint de cobro mantiene sus validaciones y no acepta importe cero.
        if (!$condoned) {
            $medium = self::medioPago($db, $body['id_medio_pago'] ?? null);

            $mediumName = function_exists('mb_strtoupper')
                ? mb_strtoupper(trim((string)$medium['nombre']), 'UTF-8')
                : strtoupper(trim((string)$medium['nombre']));
            if (!str_contains($mediumName, 'EFECTIVO') && !str_contains($mediumName, 'TRANSFERENCIA')) {
                api_error(
                    'La inscripción sólo puede registrarse en efectivo o transferencia.',
                    'MEDIO_PAGO_INSCRIPCION_INVALIDO'
                );
            }

            $rawAmount = trim((string)($body['monto'] ?? ''));
            if ($rawAmount === '' || !preg_match('/^[0-9]{1,10}$/', $rawAmount)) {
                api_error('Ingresá un monto de inscripción válido, sin decimales.', 'MONTO_INSCRIPCION_INVALIDO');
            }
            $amount = (int)$rawAmount;
            if ($amount <= 0) {
                api_error('El monto de inscripción debe ser mayor a cero.', 'MONTO_INSCRIPCION_INVALIDO');
            }
            if ($amount > 2147483647) {
                api_error('El monto de inscripción supera el máximo permitido.', 'MONTO_INSCRIPCION_INVALIDO');
            }
        }

        return transaction($db, static function () use (
            $db,
            $auth,
            $partnerId,
            $date,
            $medium,
            $amount,
            $condoned,
            $reason,
            $fiscalHooks
        ): array {
            // Bloquear la fila del socio serializa dos intentos simultáneos de
            // inscripción aun en bases históricas que no tengan UNIQUE por socio.
            $partnerStatement = $db->prepare(
                'SELECT s.id_socio, s.nombre, s.dni, s.vigente,
                        s.domicilio, s.numero, s.domicilio_cobro,
                        s.telefono_fijo, s.telefono_movil,
                        co.nombre AS cobrador
                 FROM socios s
                 LEFT JOIN cobrador co ON co.id_cobrador = s.id_cobrador
                 WHERE s.id_socio = ?
                   AND ' . self::filtroSociosOperativos($db, 's') . '
                 LIMIT 1
                 FOR UPDATE'
            );
            $partnerStatement->execute([$partnerId]);
            $partner = $partnerStatement->fetch(PDO::FETCH_ASSOC);
            if (!$partner) api_error('El socio seleccionado no existe.', 'SOCIO_NO_ENCONTRADO', 404);
            if (!(bool)$partner['vigente']) {
                api_error('No se puede registrar la inscripción a un socio dado de baja.', 'SOCIO_INACTIVO', 409);
            }

            if ($fiscalHooks) ($fiscalHooks['antes'])($db, [$partnerId]);

            $existing = $db->prepare(
                'SELECT id_inscripcion, monto, fecha_pago
                 FROM pagos_inscripcion
                 WHERE id_socio = ?
                 ORDER BY id_inscripcion ASC
                 LIMIT 1'
            );
            $existing->execute([$partnerId]);
            $existingRow = $existing->fetch(PDO::FETCH_ASSOC);
            if ($existingRow) {
                api_error(
                    'Este socio ya tiene la inscripción registrada.',
                    'INSCRIPCION_YA_REGISTRADA',
                    409,
                    [
                        'id_inscripcion' => (int)$existingRow['id_inscripcion'],
                        'fecha_pago' => (string)$existingRow['fecha_pago'],
                        'monto' => (int)$existingRow['monto'],
                    ]
                );
            }

            $insert = $db->prepare(
                'INSERT INTO pagos_inscripcion
                 (id_socio, monto, fecha_pago, id_medio_pago, estado, motivo_condonacion)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $partnerId,
                $amount,
                $date,
                $medium === null ? null : (int)$medium['id_medio_pago'],
                $condoned ? 'CONDONADO' : 'PAGADO',
                $reason,
            ]);
            $registrationId = (int)$db->lastInsertId();

            $item = [
                'id_inscripcion' => $registrationId,
                'id_socio' => $partnerId,
                'socio' => (string)$partner['nombre'],
                'documento' => $partner['dni'],
                'fecha_pago' => $date,
                'monto' => $amount,
                'id_medio_pago' => $medium === null ? null : (int)$medium['id_medio_pago'],
                'medio_pago' => $medium['nombre'] ?? null,
                'estado' => $condoned ? 'CONDONADO' : 'PAGADO',
                'motivo_condonacion' => $reason,
                'domicilio' => trim((string)$partner['domicilio'] . ' ' . (string)$partner['numero']),
                'domicilio_cobro' => $partner['domicilio_cobro'],
                'telefono_fijo' => $partner['telefono_fijo'],
                'telefono_movil' => $partner['telefono_movil'],
                'cobrador' => $partner['cobrador'],
            ];

            audit_change(
                $db,
                $auth,
                'cuotas',
                'INSERT',
                'pagos_inscripcion',
                $registrationId,
                sprintf($condoned ? 'Se condonó la inscripción de %s.' : 'Se registró la inscripción de %s.', (string)$partner['nombre']),
                null,
                $item
            );

            if ($fiscalHooks) {
                ($fiscalHooks['despues'])($db, [$item], ['item'=>$item,'items'=>[$item]]);
            }
            return $item;
        });
    }

    /** Factura una inscripción existente sin insertar ni modificar ningún pago. */
    protected static function facturarInscripcionExistenteDatos(array $auth,array $body,array $hooks): array
    {
        $db = $auth['db'];
        $id = positive_id($body['id_inscripcion'] ?? null,'inscripción');
        if (($body['confirmar_sin_factura_externa'] ?? false) !== true) {
            throw new FiscalException('Confirmá que no se emitió una factura por otro medio.','VALIDATION_ERROR',422);
        }
        return transaction($db,static function () use ($db,$id,$hooks): array {
            $q = $db->prepare('SELECT p.*,s.nombre AS socio,s.dni AS documento,mp.nombre AS medio_pago
                FROM pagos_inscripcion p JOIN socios s ON s.id_socio=p.id_socio
                LEFT JOIN medios_pago mp ON mp.id_medio_pago=p.id_medio_pago
                WHERE p.id_inscripcion=? FOR UPDATE');
            $q->execute([$id]);
            $item = $q->fetch(PDO::FETCH_ASSOC);
            if (!$item) throw new FiscalException('Inscripción no encontrada.','INSCRIPCION_NO_ENCONTRADA',404);
            ($hooks['antes'])($db,[(int)$item['id_socio']]);
            if (self::socioEliminado($db,(int)$item['id_socio'])
                || $item['estado'] !== 'PAGADO' || (int)$item['monto'] <= 0 || !(int)$item['id_medio_pago']) {
                throw new FiscalException('La inscripción no permite emitir factura.','INSCRIPCION_NO_FACTURABLE',409);
            }
            if (FiscalRepo::inscripcionActiva($db,$id,true)) {
                throw new FiscalException('La inscripción ya tiene una operación fiscal. Abrí el historial.','INSCRIPCION_YA_FACTURADA',409);
            }
            $res = ['item'=>$item,'items'=>[$item]];
            ($hooks['despues'])($db,[$item],$res);
            return $res;
        });
    }

    protected static function eliminarInscripcionDatos(array $auth, array $body): array
    {
        $db = $auth['db'];
        self::validarEsquema($db);
        $registrationId = positive_id(
            $body['id_inscripcion'] ?? $body['id'] ?? null,
            'inscripción'
        );

        return transaction($db, static function () use (
            $db,
            $auth,
            $registrationId
        ): array {
            $statement = $db->prepare(
                'SELECT pi.id_inscripcion, pi.id_socio, pi.monto, pi.fecha_pago,
                        pi.id_medio_pago, pi.creado_en, pi.estado, pi.motivo_condonacion,
                        s.nombre AS socio, s.dni,
                        mp.nombre AS medio_pago
                 FROM pagos_inscripcion pi
                 INNER JOIN socios s ON s.id_socio = pi.id_socio
                 LEFT JOIN medios_pago mp ON mp.id_medio_pago = pi.id_medio_pago
                 WHERE pi.id_inscripcion = ?
                 LIMIT 1
                 FOR UPDATE'
            );
            $statement->execute([$registrationId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                api_error(
                    'El pago de inscripción ya no existe.',
                    'INSCRIPCION_NO_ENCONTRADA',
                    404
                );
            }
            if (self::socioEliminado($db, (int)$row['id_socio'])) {
                api_error(
                    'La inscripción pertenece a un socio eliminado y se conserva como trazabilidad contable.',
                    'MOVIMIENTO_HISTORICO_PROTEGIDO',
                    409
                );
            }

            // Ni el endpoint antiguo ni un frontend desactualizado pueden borrar
            // un pago con intención fiscal. El FK es una segunda defensa.
            $fiscal = FiscalRepo::inscripcionActiva($db,$registrationId,true);
            if ($fiscal) {
                $resp = json_decode((string)$fiscal['respuesta'], true);
                $rejected = FiscalRepo::esInscripcion($fiscal)
                    && $fiscal['clase'] === 'FACTURA' && $fiscal['estado_fiscal'] === 'RECHAZADO'
                    && $fiscal['resultado'] === 'R' && $fiscal['numero'] === null && $fiscal['cae'] === null
                    && $fiscal['storage_key'] === null && $fiscal['estado_documental'] === 'NO_APLICA'
                    && ($resp['det_resultado'] ?? '') === 'R' && ($resp['cab_resultado'] ?? '') === 'R'
                    && empty($resp['det_cae'])
                    && FiscalContexto::esSolicitudE2E($auth) === ($fiscal['entorno'] === 'MOCK');
                if (!$rejected) {
                    api_error('La inscripción tiene una operación fiscal. Usá su Nota de Crédito o resolvé el estado fiscal.','INSCRIPCION_FACTURADA',409);
                }
                // Rechazo explícito sin CAE: no existe comprobante autorizado que acreditar.
                $unlink = $db->prepare('UPDATE fe_inscripcion_vinculos SET id_inscripcion=NULL WHERE id_comprobante=? AND id_inscripcion=?');
                $unlink->execute([$fiscal['id_comprobante'],$registrationId]);
                if ($unlink->rowCount() !== 1) throw new RuntimeException('No se pudo liberar el vínculo rechazado.');
                FiscalRepo::evento($db,(int)$fiscal['id_comprobante'],'INSCRIPCION_RECHAZADA_ELIMINADA','RECHAZADO','RECHAZADO',
                    ['id_inscripcion'=>$registrationId],'WEB',$auth['id_usuario'] ?? null);
            }

            $delete = $db->prepare(
                'DELETE FROM pagos_inscripcion WHERE id_inscripcion = ?'
            );
            $delete->execute([$registrationId]);
            if ($delete->rowCount() !== 1) {
                api_error(
                    'No se pudo eliminar el pago de inscripción.',
                    'INSCRIPCION_NO_ELIMINADA',
                    409
                );
            }

            $item = [
                'id_inscripcion' => (int)$row['id_inscripcion'],
                'id_socio' => (int)$row['id_socio'],
                'socio' => (string)$row['socio'],
                'documento' => $row['dni'],
                'monto' => number_format((float)$row['monto'], 2, '.', ''),
                'fecha_pago' => (string)$row['fecha_pago'],
                'id_medio_pago' => $row['id_medio_pago'] === null
                    ? null
                    : (int)$row['id_medio_pago'],
                'medio_pago' => $row['medio_pago'],
                'creado_en' => $row['creado_en'],
                'estado' => (string)$row['estado'],
                'motivo_condonacion' => $row['motivo_condonacion'],
            ];

            audit_change(
                $db,
                $auth,
                'cuotas',
                'ELIMINAR',
                'pagos_inscripcion',
                $registrationId,
                sprintf(
                    $row['estado'] === 'CONDONADO'
                        ? 'Se eliminó la condonación de inscripción de %s.'
                        : 'Se eliminó el pago de inscripción de %s.',
                    (string)$row['socio']
                ),
                $item,
                null
            );

            return $item;
        });
    }

    protected static function condonarPagoDatos(array $auth, array $body): array
    {
        $db = $auth['db'];
        self::validarEsquema($db);
        $date = self::fechaPago(
            $body['fecha_condonacion'] ?? $body['fecha_pago'] ?? date('Y-m-d'),
            'condonación'
        );
        $targets = [[
            'id_socio' => positive_id($body['id_socio'] ?? null, 'socio'),
            'anio' => self::validarAnio($body['anio'] ?? date('Y')),
            'id_periodo' => (int)self::periodo(
                $db,
                $body['mes'] ?? $body['id_periodo'] ?? null
            )['id_periodo'],
            'monto' => null,
        ]];
        $reason = optional_text($body['motivo'] ?? $body['motivo_condonacion'] ?? null, 500);
        return self::guardarObjetivos($auth, $targets, $date, null, true, $reason);
    }

    protected static function eliminarPagoDatos(array $auth, array $body): array
    {
        $db = $auth['db'];
        self::validarEsquema($db);
        $paymentId = positive_id($body['id_pago'] ?? $body['id'] ?? null, 'pago');

        $deleted = transaction($db, static function () use ($db, $paymentId): array {
            $statement = $db->prepare(
                'SELECT p.*, s.nombre AS socio, s.dni, c.nombre AS categoria,
                        pe.nombre AS periodo, pe.meses AS periodo_meses,
                        mp.nombre AS medio_pago
                 FROM pagos p
                 INNER JOIN socios s ON s.id_socio = p.id_socio
                 INNER JOIN categoria c ON c.id_categoria = s.id_categoria
                 INNER JOIN periodo pe ON pe.id_periodo = p.id_periodo
                 LEFT JOIN medios_pago mp ON mp.id_medio_pago = p.id_medio_pago
                 WHERE p.id_pago = ? FOR UPDATE'
            );
            $statement->execute([$paymentId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$row) api_error('El pago ya no existe.', 'PAGO_NO_ENCONTRADO', 404);
            if (self::socioEliminado($db, (int)$row['id_socio'])) {
                api_error(
                    'El pago pertenece a un socio eliminado y se conserva como trazabilidad contable.',
                    'MOVIMIENTO_HISTORICO_PROTEGIDO',
                    409
                );
            }

            // Blindaje fiscal: un pago vinculado a una factura no se elimina por
            // este camino. Con factura autorizada se exige Nota de Crédito C.
            if (FiscalRepo::tablasDisponibles($db)) {
                $fiscalLink = FiscalRepo::lineaActivaPorPago($db, $paymentId, true);
                if ($fiscalLink !== null) {
                    if ((string)$fiscalLink['estado_fiscal'] === 'AUTORIZADO') {
                        api_error(
                            'Este pago tiene una Factura C autorizada. Para revertirlo debe emitirse una Nota de Crédito C.',
                            'PAGO_FACTURADO_REQUIERE_NC',
                            409,
                            ['id_comprobante' => (int)$fiscalLink['id_comprobante']]
                        );
                    }
                    api_error(
                        'La facturación de este pago está en curso o requiere revisión. No se puede eliminar hasta que se resuelva.',
                        'FACTURACION_EN_CURSO',
                        409,
                        ['id_comprobante' => (int)$fiscalLink['id_comprobante']]
                    );
                }
            }

            $delete = $db->prepare('DELETE FROM pagos WHERE id_pago = ?');
            $delete->execute([$paymentId]);
            if ($delete->rowCount() !== 1) api_error('No se pudo eliminar el pago.', 'PAGO_NO_ELIMINADO', 409);

            return [
                'item' => self::pagoEliminado($row),
                'row' => $row,
            ];
        });

        // La auditoría no forma parte de la integridad transaccional del pago.
        // Si el almacenamiento de auditoría tiene una incompatibilidad puntual
        // en producción, no debe convertir una eliminación ya válida en HTTP 500
        // ni dejar la operación de negocio atrapada en un rollback artificial.
        try {
            $row = $deleted['row'];
            $item = $deleted['item'];
            audit_change(
                $db,
                $auth,
                'cuotas',
                'ELIMINAR',
                'pagos',
                $paymentId,
                sprintf(
                    'Se eliminó %s de %s (%s %d).',
                    (string)$row['estado'] === 'CONDONADO' ? 'la condonación' : 'el pago',
                    (string)$row['socio'],
                    (string)$row['periodo'],
                    (int)$row['anio_aplicado']
                ),
                $item,
                null
            );
        } catch (Throwable $error) {
            error_log(
                sprintf(
                    'No se pudo auditar la eliminación del pago %d: %s',
                    $paymentId,
                    $error->getMessage()
                )
            );
        }

        return $deleted['item'];
    }

    private static function normalizarObjetivos(PDO $db, array $body, string $paymentDate): array
    {
        $raw = [];
        $familyBatch = strtoupper(trim((string)($body['modo_pago'] ?? ''))) === 'FAMILIAR';
        if (is_array($body['pagos'] ?? null)) {
            $raw = $body['pagos'];
        } else {
            $partnerId = positive_id($body['id_socio'] ?? null, 'socio');
            $year = self::validarAnio($body['anio'] ?? date('Y'));
            $periodIds = is_array($body['meses'] ?? null)
                ? $body['meses']
                : [$body['mes'] ?? $body['id_periodo'] ?? null];
            if ($periodIds === []) api_error('Seleccioná al menos un período.', 'VALIDATION_ERROR');

            $applyFamily = filter_var($body['aplicar_familia'] ?? false, FILTER_VALIDATE_BOOL);

            // Compatibilidad con el endpoint legacy aplicar_familia=true. La
            // composición conserva el inicio para períodos históricos/futuros,
            // pero durante el bimestre en curso usa la fecha real del pago.
            // Así una familia creada dentro del período actual aparece y se
            // expande correctamente sin alterar la composición de deudas viejas.
            foreach ($periodIds as $periodId) {
                $period = self::periodo($db, $periodId);
                $resolvedPeriodId = (int)$period['id_periodo'];
                $partnerIds = [$partnerId];

                if ($applyFamily) {
                    $referenceDate = self::fechaReferenciaPeriodo($year, $resolvedPeriodId, $paymentDate);
                    $family = self::familiaDeSocio($db, $partnerId, $referenceDate);
                    if ($family) {
                        $partnerIds = self::integrantesFamilia(
                            $db,
                            (int)$family['id_familia'],
                            $referenceDate
                        );
                        if (!in_array($partnerId, $partnerIds, true)) $partnerIds[] = $partnerId;
                    }
                }

                foreach ($partnerIds as $targetPartnerId) {
                    $raw[] = [
                        'id_socio' => $targetPartnerId,
                        'anio' => $year,
                        'mes' => $resolvedPeriodId,
                        'id_familia_contexto' => $family['id_familia'] ?? null,
                        // El pago familiar calcula el monto histórico de cada socio.
                        'monto' => $applyFamily ? null : ($body['monto'] ?? null),
                        'monto_personalizado' => $applyFamily
                            ? false
                            : ($body['monto_personalizado'] ?? false),
                    ];
                }
            }
        }

        if ($raw === [] || count($raw) > self::MAX_PAGOS_LOTE) {
            api_error(
                'Seleccioná entre 1 y ' . self::MAX_PAGOS_LOTE . ' cuotas.',
                'VALIDATION_ERROR'
            );
        }

        $normalized = [];
        foreach ($raw as $item) {
            if (!is_array($item)) api_error('Uno de los pagos no es válido.', 'VALIDATION_ERROR');
            $partnerId = positive_id($item['id_socio'] ?? null, 'socio');
            $year = self::validarAnio($item['anio'] ?? $body['anio'] ?? date('Y'));
            $period = self::periodo($db, $item['mes'] ?? $item['id_periodo'] ?? null);
            $periodId = (int)$period['id_periodo'];
            $familyContext = $item['id_familia_contexto'] ?? null;
            $familyId = $familyContext !== null
                ? positive_id($familyContext, 'familia del pago')
                : ($familyBatch
                    ? positive_id($item['id_familia'] ?? null, 'familia del pago')
                    : null);
            $quotedAmount = null;
            if ($familyId !== null) {
                $rawQuotedAmount = $item['monto_esperado'] ?? $item['monto'] ?? null;
                if ($familyBatch && ($rawQuotedAmount === null || $rawQuotedAmount === '')) {
                    api_error(
                        'La cotización familiar está incompleta. Volvé a abrir el modal antes de cobrar.',
                        'PAGO_FAMILIAR_DESACTUALIZADO',
                        409
                    );
                }
                $quotedAmount = $rawQuotedAmount === null || $rawQuotedAmount === ''
                    ? null
                    : decimal_amount($rawQuotedAmount, 'monto esperado', 0.01, 9999999999.99);
            }
            $explicitCustomAmount = in_array(
                $item['monto_personalizado'] ?? false,
                [true, 1, '1'],
                true
            );
            $customFamilyAmount = null;
            $hasCustomFamilyAmount = $familyBatch && $explicitCustomAmount;
            if ($hasCustomFamilyAmount) {
                $rawCustomAmount = $item['monto'] ?? null;
                if ($rawCustomAmount === null || $rawCustomAmount === '') {
                    api_error(
                        'Ingresá un monto personalizado válido para el pago familiar.',
                        'MONTO_INVALIDO'
                    );
                }
                $customFamilyAmount = decimal_amount(
                    $rawCustomAmount,
                    'monto personalizado',
                    0.01,
                    9999999999.99
                );
            }
            // En un pago familiar el cliente sólo propone destinos. El importe
            // base se vuelve a calcular en el backend con la composición,
            // categoría, precio y descuento vigentes dentro de la transacción.
            // Si el usuario eligió un monto personalizado de forma explícita,
            // se conserva como importe final sin omitir la validación de cotización.
            $amount = $familyBatch
                ? $customFamilyAmount
                : ($familyId !== null ? null : ($item['monto'] ?? null));
            $amount = $amount === null || $amount === ''
                ? null
                : decimal_amount($amount, 'monto', 0.01, 9999999999.99);
            if ($explicitCustomAmount && !$familyBatch && $amount === null) {
                api_error('Ingresá un monto personalizado válido.', 'MONTO_INVALIDO');
            }
            $key = $partnerId . '-' . $year . '-' . $periodId;
            $normalized[$key] = [
                'id_socio' => $partnerId,
                'anio' => $year,
                'id_periodo' => $periodId,
                'monto' => $amount,
                'monto_esperado' => $quotedAmount,
                'monto_personalizado' => $explicitCustomAmount,
                'id_familia_contexto' => $familyId,
            ];
        }
        $targets = array_values($normalized);
        self::validarModalidadesObjetivos($targets);
        return $targets;
    }

    /**
     * Confirma nuevamente el alcance de un pago familiar después de bloquear a
     * los socios. Evita que un modal abierto cobre exintegrantes, omita un alta
     * reciente o conserve importes anteriores a un cambio de descuento.
     */
    private static function validarObjetivosFamiliaresActuales(
        PDO $db,
        array $targets,
        string $paymentDate,
        array $familiesByDate
    ): void {
        $groups = [];
        foreach ($targets as $target) {
            $expectedFamilyId = $target['id_familia_contexto'] ?? null;
            if ($expectedFamilyId === null) continue;

            $partnerId = (int)$target['id_socio'];
            $year = (int)$target['anio'];
            $periodId = (int)$target['id_periodo'];
            $reference = self::fechaReferenciaPeriodo($year, $periodId, $paymentDate);
            $actualFamilyId = (int)(
                $familiesByDate[$reference][$partnerId]['familia']['id_familia']
                ?? 0
            );
            if ($actualFamilyId !== (int)$expectedFamilyId) {
                api_error(
                    'El grupo familiar cambió desde que abriste el modal. Volvé a abrirlo antes de registrar el pago.',
                    'PAGO_FAMILIAR_DESACTUALIZADO',
                    409
                );
            }

            $key = (int)$expectedFamilyId . '|' . $year . '|' . $periodId . '|' . $reference;
            $groups[$key] ??= [
                'id_familia' => (int)$expectedFamilyId,
                'anio' => $year,
                'id_periodo' => $periodId,
                'referencia' => $reference,
                'representante' => $partnerId,
                'enviados' => [],
            ];
            $groups[$key]['enviados'][$partnerId] = true;
        }

        foreach ($groups as $group) {
            // Esta es exactamente la misma fuente de verdad que alimentó el
            // modal. Además de pagos previos contempla baja del socio, archivo
            // operativo, fecha de ingreso, categoría y precio configurado.
            $context = self::contextoPagoDatos(
                $db,
                (int)$group['representante'],
                (int)$group['anio'],
                (int)$group['id_periodo'],
                $paymentDate
            );
            $actualFamily = $context['familia'] ?? null;
            if ((int)($actualFamily['id_familia'] ?? 0) !== (int)$group['id_familia']) {
                api_error(
                    'El grupo familiar cambió desde que abriste el modal. Volvé a abrirlo antes de registrar el pago.',
                    'PAGO_FAMILIAR_DESACTUALIZADO',
                    409
                );
            }
            $members = is_array($actualFamily['integrantes'] ?? null)
                ? $actualFamily['integrantes']
                : [];
            $payableIds = array_values(array_map(
                static fn(array $member): int => (int)$member['id_socio'],
                array_filter(
                    $members,
                    static fn(mixed $member): bool => is_array($member)
                        && (bool)($member['puede_pagar'] ?? false)
                )
            ));

            $sentIds = array_map('intval', array_keys($group['enviados']));
            sort($payableIds);
            sort($sentIds);
            if ($members === [] || $sentIds !== $payableIds) {
                api_error(
                    'El grupo familiar o sus cuotas disponibles cambiaron desde que abriste el modal. Actualizá la información antes de cobrar.',
                    'PAGO_FAMILIAR_DESACTUALIZADO',
                    409
                );
            }
        }
    }

    /**
     * Contado Anual es una modalidad exclusiva: representa que la persona
     * abonó el año completo en una única operación. Nunca puede convivir en
     * el mismo lote con períodos bimestrales del mismo socio y año.
     */
    private static function validarModalidadesObjetivos(array $targets): void
    {
        $modalities = [];
        foreach ($targets as $target) {
            $key = (int)$target['id_socio'] . '-' . (int)$target['anio'];
            $modalities[$key][self::esAnual((int)$target['id_periodo']) ? 'anual' : 'bimestral'] = true;
        }

        foreach ($modalities as $modes) {
            if (isset($modes['anual'], $modes['bimestral'])) {
                api_error(
                    'Contado Anual no se puede combinar con otros períodos.',
                    'MODALIDAD_NO_DISPONIBLE',
                    409
                );
            }
        }
    }

    private static function guardarObjetivos(
        array $auth,
        array $targets,
        string $date,
        ?array $medium,
        bool $condoned,
        ?string $reason,
        ?array $fiscalHooks = null
    ): array {
        $db = $auth['db'];

        // Defensa de negocio además de la UI: un cliente directo tampoco puede
        // registrar/condonar Contado Anual cuando el año no está íntegramente
        // disponible. contextosPagoDatos() es la misma fuente usada por el modal.
        foreach ($targets as $target) {
            if (!self::esAnual((int)$target['id_periodo'])) continue;

            $annualContext = self::contextoPagoDatos(
                $db,
                (int)$target['id_socio'],
                (int)$target['anio'],
                7,
                $date
            );
            $annualPrincipal = $annualContext['principal'] ?? [];
            if (!($annualPrincipal['puede_pagar'] ?? false)) {
                api_error(
                    (string)($annualPrincipal['motivo_no_disponible']
                        ?? 'Contado Anual no está disponible para este socio y año.'),
                    'MODALIDAD_NO_DISPONIBLE',
                    409
                );
            }
        }

        $partnerIds = array_values(array_unique(array_map('intval', array_column($targets, 'id_socio'))));
        sort($partnerIds);

        try {
            return transaction($db, static function () use (
                $db,
                $auth,
                $targets,
                $date,
                $medium,
                $condoned,
                $reason,
                $partnerIds,
                $fiscalHooks
            ): array {
            if (isset($fiscalHooks['antes'])) ($fiscalHooks['antes'])($db, $partnerIds);

            // El bloqueo por socio serializa pagos simultáneos incluso si una
            // instalación histórica aún no tiene un índice UNIQUE en pagos.
            $statement = $db->prepare(
                'SELECT s.id_socio, s.nombre, s.dni, s.domicilio, s.numero,
                        s.domicilio_cobro, s.telefono_fijo, s.telefono_movil,
                        s.fecha_ingreso, s.vigente, s.id_categoria,
                        c.nombre AS categoria, c.monto_mensual, c.monto_anual,
                        c.activo AS categoria_activa, co.nombre AS cobrador,
                        es.nombre AS estado_persona,
                        gs.nombre AS grupo_sanguineo
                 FROM socios s
                 INNER JOIN categoria c ON c.id_categoria = s.id_categoria
                 LEFT JOIN cobrador co ON co.id_cobrador = s.id_cobrador
                 LEFT JOIN estado es ON es.id_estado = s.id_estado
                 LEFT JOIN grupo_sanguineo gs ON gs.id_grupo_sanguineo = s.id_grupo_sanguineo
                 WHERE s.id_socio IN (' . implode(',', array_fill(0, count($partnerIds), '?')) . ')
                   AND ' . self::filtroSociosOperativos($db, 's') . '
                 ORDER BY s.id_socio ASC FOR UPDATE'
            );
            $statement->execute($partnerIds);
            $rowsById = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rowsById[(int)$row['id_socio']] = $row;
            }
            if (count($rowsById) !== count($partnerIds)) {
                api_error('Uno de los socios seleccionados no existe.', 'SOCIO_NO_ENCONTRADO', 404);
            }

            $years = array_values(array_unique(array_map('intval', array_column($targets, 'anio'))));
            $paymentsByYear = [];
            foreach ($years as $year) {
                $paymentsByYear[$year] = self::pagosRegistrados($db, $partnerIds, $year);
            }

            $pricingGroups = [];
            $familyGroups = [];
            foreach ($targets as $target) {
                $year = (int)$target['anio'];
                $periodId = (int)$target['id_periodo'];
                $partnerId = (int)$target['id_socio'];
                $pricingReference = self::inicioPeriodo($year, $periodId);
                $familyReference = self::fechaReferenciaPeriodo($year, $periodId, $date);
                $pricingGroups[$pricingReference][] = $partnerId;
                $familyGroups[$familyReference][] = $partnerId;
            }

            $historicalCategoriesByDate = [];
            $categoriesByDate = [];
            $historiesByDate = [];
            foreach ($pricingGroups as $pricingReference => $idsAtDate) {
                $idsAtDate = array_values(array_unique($idsAtDate));
                $historicalCategoriesByDate[$pricingReference] = self::categoriasSociosEnFecha(
                    $db,
                    $idsAtDate,
                    $pricingReference
                );
                $categoryIds = array_values(array_unique(array_filter(array_map(
                    static fn(int $partnerId): int => (int)(
                        $historicalCategoriesByDate[$pricingReference][$partnerId] ?? 0
                    ),
                    $idsAtDate
                ))));
                $categoriesByDate[$pricingReference] = self::mapaCategorias($db, $categoryIds);
                $historiesByDate[$pricingReference] = self::historialesPrecios($db, $categoryIds);
            }

            $familiesByDate = [];
            $rulesByDate = [];
            foreach ($familyGroups as $familyReference => $idsAtDate) {
                $idsAtDate = array_values(array_unique($idsAtDate));
                $familiesByDate[$familyReference] = self::mapaFamiliasSocios(
                    $db,
                    $idsAtDate,
                    $familyReference
                );
                $rulesByDate[$familyReference] = self::reglasDescuento($db, $familyReference);
            }

            self::validarObjetivosFamiliaresActuales(
                $db,
                $targets,
                $date,
                $familiesByDate
            );

            $periodCache = [];
            $lines = [];
            $ids = [];
            $totalBase = 0.0;
            $total = 0.0;
            $state = $condoned ? 'CONDONADO' : 'PAGADO';
            $insert = $db->prepare(
                'INSERT INTO pagos
                 (id_socio, id_periodo, anio_aplicado, fecha_pago, estado, monto, id_medio_pago,
                  tipo_pago, porcentaje_descuento_familiar)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            foreach ($targets as $target) {
                $partnerId = (int)$target['id_socio'];
                $year = (int)$target['anio'];
                $periodId = (int)$target['id_periodo'];
                $partner = $rowsById[$partnerId];
                $periodCache[$periodId] ??= self::periodo($db, $periodId);
                $period = $periodCache[$periodId];

                if (!(bool)$partner['vigente']) {
                    api_error('No se puede registrar una cuota a un socio dado de baja.', 'SOCIO_INACTIVO', 409);
                }
                $pricingReference = self::inicioPeriodo($year, $periodId);
                $familyReference = self::fechaReferenciaPeriodo($year, $periodId, $date);
                $historicalCategoryId = (int)(
                    $historicalCategoriesByDate[$pricingReference][$partnerId]
                    ?? $partner['id_categoria']
                );
                $historicalCategory = $categoriesByDate[$pricingReference][$historicalCategoryId] ?? null;
                $historicalPeriod = self::finPeriodo($year, $periodId) < date('Y-m-d');
                if (!$historicalCategory || (!(bool)$historicalCategory['activo'] && !$historicalPeriod)) {
                    api_error('La categoría correspondiente al período está inactiva o ya no existe.', 'CATEGORIA_INACTIVA', 409);
                }
                if ($partner['fecha_ingreso'] !== null
                    && (string)$partner['fecha_ingreso'] > self::finPeriodo($year, $periodId)) {
                    api_error('El período es anterior al ingreso de uno de los socios.', 'CUOTA_NO_CORRESPONDE', 409);
                }

                $payments = $paymentsByYear[$year];
                if (isset($payments[$partnerId . '-' . $periodId])) {
                    api_error('La cuota seleccionada ya está pagada o condonada.', 'CUOTA_YA_REGISTRADA', 409);
                }
                $conflict = self::conflictoModalidad($payments, $partnerId, $periodId);
                if ($conflict !== null) api_error($conflict, 'MODALIDAD_NO_DISPONIBLE', 409);

                $familyInfo = $familiesByDate[$familyReference][$partnerId] ?? ['familia' => null, 'cantidad' => 0];
                $family = $familyInfo['familia'];
                $familyCount = (int)$familyInfo['cantidad'];
                $discount = $family
                    ? self::porcentajeDescuento($rulesByDate[$familyReference] ?? [], $familyCount)
                    : 0.0;
                $history = $historiesByDate[$pricingReference][$historicalCategoryId][self::tipoPrecio($periodId)] ?? [];
                $pricingDate = self::fechaPrecioSocioPeriodo(
                    $year,
                    $periodId,
                    $partner['fecha_ingreso'] ?? null
                );
                $base = self::montoCategoriaEnFecha(
                    $historicalCategory,
                    $periodId,
                    $history,
                    $pricingDate
                );
                if ($base <= 0) {
                    api_error('La categoría no tiene un monto configurado para ese período.', 'MONTO_NO_CONFIGURADO', 409);
                }
                $calculatedAmount = self::aplicarDescuento($base, $discount);
                $quotedAmount = $target['monto_esperado'] ?? null;
                if (!$condoned
                    && $family !== null
                    && $quotedAmount !== null
                    && abs((float)$quotedAmount - $calculatedAmount) >= 0.005) {
                    api_error(
                        'El importe o el descuento familiar cambió desde que abriste el modal. Actualizá la información antes de cobrar.',
                        'PAGO_FAMILIAR_DESACTUALIZADO',
                        409
                    );
                }
                $amount = $condoned
                    ? 0.0
                    : ($target['monto'] !== null
                        ? (float)$target['monto']
                        : $calculatedAmount);
                if (!$condoned && $amount <= 0) api_error('El monto debe ser mayor a cero.', 'MONTO_INVALIDO');
                $customAmount = !$condoned
                    && (
                        !empty($target['monto_personalizado'])
                        || ($target['monto'] !== null && abs($amount - $calculatedAmount) >= 0.005)
                    );

                // La modalidad económica queda persistida en la propia fila.
                // Contabilidad no debe reconstruir un pago nuevo comparando
                // importes o reglas familiares que podrían cambiar después.
                $paymentType = null;
                $storedFamilyDiscount = null;
                if (!$condoned) {
                    if ($customAmount) {
                        $paymentType = 'MONTO_PERSONALIZADO';
                    } elseif ($discount > 0) {
                        $paymentType = 'DESCUENTO_FAMILIAR';
                        $storedFamilyDiscount = number_format($discount, 2, '.', '');
                    } else {
                        $paymentType = 'NORMAL';
                    }
                }

                $insert->execute([
                    $partnerId,
                    $periodId,
                    $year,
                    $date,
                    $state,
                    number_format($amount, 2, '.', ''),
                    $condoned ? null : $medium['id_medio_pago'],
                    $paymentType,
                    $storedFamilyDiscount,
                ]);
                $paymentId = (int)$db->lastInsertId();
                $ids[] = $paymentId;
                $totalBase += $base;
                $total += $amount;

                $line = [
                    'id' => $paymentId,
                    'id_pago' => $paymentId,
                    'id_socio' => $partnerId,
                    'socio' => (string)$partner['nombre'],
                    'denominacion' => (string)$partner['nombre'],
                    'documento' => $partner['dni'],
                    // Estado administrativo del socio, NO estado de la cuota.
                    'estado_persona' => $partner['estado_persona'],
                    'grupo_sanguineo' => $partner['grupo_sanguineo'],
                    'id_categoria' => $historicalCategoryId,
                    'categoria' => (string)$historicalCategory['nombre'],
                    'anio' => $year,
                    'mes' => $periodId,
                    'id_periodo' => $periodId,
                    'codigo_barra' => self::codigoBarra($periodId, $year, $partnerId),
                    'periodo' => (string)$period['nombre'] . ' ' . $year,
                    'periodo_meses' => (string)$period['meses'],
                    'fecha_pago' => $date,
                    'estado' => $state,
                    'monto_base' => number_format($base, 2, '.', ''),
                    'tipo_pago' => $paymentType,
                    // Compatibilidad UI/comprobante: conserva el descuento de
                    // contexto aunque el usuario haya elegido un monto manual.
                    'porcentaje_descuento_familiar' => number_format($discount, 2, '.', ''),
                    // Este campo refleja exactamente lo persistido en pagos.
                    'porcentaje_descuento_familiar_pago' => $storedFamilyDiscount,
                    'monto_esperado' => number_format($calculatedAmount, 2, '.', ''),
                    'monto_personalizado' => $customAmount,
                    'monto' => number_format($amount, 2, '.', ''),
                    'id_medio_pago' => $condoned ? null : (int)$medium['id_medio_pago'],
                    'medio_pago' => $condoned ? null : (string)$medium['nombre'],
                    'id_familia' => $family ? (int)$family['id_familia'] : null,
                    'familia' => $family['nombre'] ?? null,
                    'domicilio' => trim((string)$partner['domicilio'] . ' ' . (string)$partner['numero']),
                    'domicilio_cobro' => $partner['domicilio_cobro'],
                    'telefono_fijo' => $partner['telefono_fijo'],
                    'telefono_movil' => $partner['telefono_movil'],
                    'cobrador' => $partner['cobrador'],
                ];
                $lines[] = $line;
                $paymentsByYear[$year][$partnerId . '-' . $periodId] = [
                    'id_pago' => $paymentId,
                    'id_socio' => $partnerId,
                    'id_periodo' => $periodId,
                    'anio_aplicado' => $year,
                    'estado' => $state,
                ];

                audit_change(
                    $db,
                    $auth,
                    'cuotas',
                    $condoned ? 'CONDONAR' : 'PAGAR',
                    'pagos',
                    $paymentId,
                    sprintf(
                        '%s %s de %s (%s %d).',
                        $condoned ? 'Se condonó' : 'Se registró',
                        self::esAnual($periodId) ? 'la cuota anual' : 'la cuota',
                        (string)$partner['nombre'],
                        (string)$period['nombre'],
                        $year
                    ),
                    null,
                    $line + ($reason ? ['motivo' => $reason] : [])
                );
            }



            $code = self::codigoOperacion($condoned ? 'COND' : 'PAGO', $ids);
            $people = implode(' · ', array_values(array_unique(array_column($lines, 'socio'))));
            $response = [
                'items' => $lines,
                'comprobante' => [
                    'operacion' => [
                        'codigo_operacion' => $code,
                        'estado' => $state,
                        'fecha_pago' => $date,
                        'socios_label' => $people,
                        'modalidad_label' => count($lines) > 1
                            ? 'Pago múltiple de cuotas'
                            : (self::esAnual((int)$lines[0]['id_periodo'])
                                ? 'Contado anual'
                                : 'Pago de cuota'),
                        'medio_pago' => $condoned ? 'CONDONACIÓN' : (string)$medium['nombre'],
                        'monto_base' => number_format($totalBase, 2, '.', ''),
                        'monto' => number_format($total, 2, '.', ''),
                    ],
                    'lineas' => $lines,
                ],
            ];
            if (isset($fiscalHooks['despues'])) ($fiscalHooks['despues'])($db, $lines, $response);
            return $response;
            });
        } catch (Throwable $error) {
            // La restricción UNIQUE de la base es la última barrera ante
            // duplicados (scripts externos, importaciones o carreras).
            // Si se dispara, devolvemos el mismo conflicto funcional que la
            // validación normal en vez de transformar el caso en un 500.
            if (duplicate_key($error)) {
                api_error(
                    'La cuota seleccionada ya está pagada o condonada.',
                    'CUOTA_YA_REGISTRADA',
                    409
                );
            }
            throw $error;
        }
    }

    private static function pagoEliminado(array $row): array
    {
        return [
            'id_pago' => (int)$row['id_pago'],
            'id_socio' => (int)$row['id_socio'],
            'denominacion' => (string)$row['socio'],
            'documento' => $row['dni'],
            'categoria' => (string)$row['categoria'],
            'anio' => (int)$row['anio_aplicado'],
            'mes' => (int)$row['id_periodo'],
            'id_periodo' => (int)$row['id_periodo'],
            'periodo' => (string)$row['periodo'] . ' ' . (int)$row['anio_aplicado'],
            'periodo_meses' => (string)$row['periodo_meses'],
            'fecha_pago' => (string)$row['fecha_pago'],
            'estado' => (string)$row['estado'],
            'monto' => number_format((float)($row['monto'] ?? 0), 2, '.', ''),
            'tipo_pago' => $row['tipo_pago'] ?? null,
            'porcentaje_descuento_familiar' => $row['porcentaje_descuento_familiar'] === null
                ? null
                : number_format((float)$row['porcentaje_descuento_familiar'], 2, '.', ''),
            'id_medio_pago' => $row['id_medio_pago'] === null ? null : (int)$row['id_medio_pago'],
            'medio_pago' => $row['medio_pago'],
        ];
    }
}
