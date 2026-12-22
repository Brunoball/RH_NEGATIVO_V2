<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_repositorio.php';
require_once __DIR__ . '/fiscal_rechazos.php';

/** Vistas de lectura del estado fiscal para la interfaz. Sin secretos ni rutas. */
final class FiscalConsultas
{
    private const ESTADOS_FISCALES = [
        'PENDIENTE' => 'Pendiente de emisión',
        'EN_PROCESO' => 'En procesamiento',
        'AUTORIZADO' => 'Autorizado',
        'RECHAZADO' => 'Rechazado por ARCA',
        'INCIERTO' => 'Pendiente de conciliación',
        'CONFLICTO' => 'Conflicto de numeración: requiere revisión',
    ];
    private const ESTADOS_DOCUMENTALES = [
        'NO_APLICA' => 'Sin documento',
        'PENDIENTE' => 'Documento pendiente',
        'DISPONIBLE' => 'Documento disponible',
        'ERROR' => 'Documento pendiente (se reintentará)',
    ];

    public static function resumen(array $row, ?array $notaCredito = null): array
    {
        $estado = (string)$row['estado_fiscal'];
        $isCredit = $row['clase'] === 'NOTA_CREDITO';
        $numero = $row['numero'] !== null && $estado === 'AUTORIZADO'
            ? sprintf('%05d-%08d', (int)$row['punto_venta'], (int)$row['numero'])
            : null;
        $observaciones = json_decode((string)($row['observaciones'] ?? ''), true);
        $errores = json_decode((string)($row['errores'] ?? ''), true);
        $detalleRechazo = [];
        if ($estado === 'RECHAZADO') {
            foreach (array_merge(is_array($observaciones) ? $observaciones : [], is_array($errores) ? $errores : []) as $item) {
                if (is_array($item) && isset($item['mensaje'])) $detalleRechazo[] = (string)$item['mensaje'];
            }
        }
        $summary = [
            'id_comprobante' => (int)$row['id_comprobante'],
            'id_operacion' => (int)$row['id_operacion'],
            'clase' => (string)$row['clase'],
            'origen_pago' => FiscalRepo::esInscripcion($row) ? 'INSCRIPCION' : 'CUOTA',
            'tipo' => $isCredit ? 'Nota de Crédito C' : 'Factura C',
            'cbte_tipo' => (int)$row['cbte_tipo'],
            'punto_venta' => (int)$row['punto_venta'],
            'numero' => $estado === 'AUTORIZADO' ? (int)$row['numero'] : null,
            'numero_formateado' => $numero,
            'fecha' => $estado === 'AUTORIZADO' ? $row['fecha_cbte'] : null,
            'importe_total' => number_format((float)$row['importe_total'], 2, '.', ''),
            'receptor' => (string)$row['receptor_nombre'],
            'id_socio_receptor' => (int)$row['id_socio_receptor'],
            'doc_nro' => (string)$row['doc_nro'],
            'estado_fiscal' => $estado,
            'estado_fiscal_label' => self::ESTADOS_FISCALES[$estado] ?? $estado,
            'autorizado' => $estado === 'AUTORIZADO',
            'cae' => $estado === 'AUTORIZADO' ? $row['cae'] : null,
            'cae_vencimiento' => $estado === 'AUTORIZADO' ? $row['cae_vencimiento'] : null,
            'estado_documental' => (string)$row['estado_documental'],
            'estado_documental_label' => self::ESTADOS_DOCUMENTALES[(string)$row['estado_documental']] ?? '',
            'documento_disponible' => $estado === 'AUTORIZADO' && $row['estado_documental'] === 'DISPONIBLE',
            'estado_reversion' => (string)$row['estado_reversion'],
            'motivo' => $row['motivo'],
            'mensaje' => self::mensaje($row, $detalleRechazo),
            'detalle_rechazo' => array_slice($detalleRechazo, 0, 5),
            'simulado' => $row['entorno'] === FiscalConfig::ENTORNO_MOCK,
            'requiere_atencion' => in_array($estado, ['PENDIENTE', 'EN_PROCESO', 'INCIERTO', 'CONFLICTO'], true)
                || ($estado === 'AUTORIZADO' && $row['estado_documental'] !== 'DISPONIBLE')
                || ($isCredit && $row['estado_reversion'] === 'PENDIENTE'),
            'id_comprobante_asociado' => $row['id_comprobante_asociado'] === null ? null : (int)$row['id_comprobante_asociado'],
            'creado_en' => $row['creado_en'],
        ];
        if (!$isCredit) {
            $summary['anulada'] = $notaCredito !== null && $notaCredito['estado_fiscal'] === 'AUTORIZADO';
            $summary['nota_credito'] = $notaCredito === null ? null : self::resumen($notaCredito);
        }
        return $summary;
    }

    /**
     * Un archivo es sólo una etiqueta de presentación. El último evento decide,
     * pero nunca se archiva una factura vigente, incierta, incompleta o con cobro activo.
     * No altera el snapshot, el CAE, las líneas ni la recuperación fiscal.
     */
    private static function archivosVisuales(PDO $db, array $invoiceIds): array
    {
        $invoiceIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds))));
        if ($invoiceIds === []) return [];
        $placeholders = implode(',', array_fill(0, count($invoiceIds), '?'));
        try {
            // No archivar una inscripción si su cobro sigue activo o si la
            // reversión no eliminó el registro económico de origen.
            $inscripcionesSinPago = FiscalRepo::inscripcionesDisponibles($db)
                ? " AND NOT EXISTS (
                    SELECT 1 FROM fe_inscripcion_vinculos v
                    WHERE v.id_comprobante IN (f.id_comprobante, n.id_comprobante)
                      AND (v.id_inscripcion IS NOT NULL OR EXISTS (
                          SELECT 1 FROM pagos_inscripcion pi WHERE pi.id_inscripcion = v.id_inscripcion_origen
                      ))
                )"
                : '';
            $statement = $db->prepare(
            "SELECT f.id_comprobante
             FROM fe_comprobantes f
             JOIN fe_comprobantes n ON n.nc_activa_para = f.id_comprobante
             WHERE f.id_comprobante IN ({$placeholders})
               AND f.clase = 'FACTURA' AND f.entorno = 'PRODUCCION'
               AND f.estado_fiscal = 'AUTORIZADO' AND f.estado_documental = 'DISPONIBLE'
               AND n.clase = 'NOTA_CREDITO' AND n.entorno = f.entorno
               AND n.estado_fiscal = 'AUTORIZADO' AND n.estado_documental = 'DISPONIBLE'
               AND n.estado_reversion = 'COMPLETADA'
               AND n.importe_total = f.importe_total
               AND n.id_socio_receptor = f.id_socio_receptor
               AND n.cuit_emisor = f.cuit_emisor AND n.punto_venta = f.punto_venta
               AND NOT EXISTS (
                   SELECT 1 FROM fe_comprobante_lineas l
                   WHERE l.id_comprobante IN (f.id_comprobante, n.id_comprobante)
                     AND (l.id_pago IS NOT NULL OR EXISTS (
                         SELECT 1 FROM pagos p WHERE p.id_pago = l.id_pago_origen
                     ))
               )
               {$inscripcionesSinPago}
               AND (
                   SELECT e.evento FROM fe_eventos e
                   WHERE e.id_comprobante = f.id_comprobante
                     AND e.evento IN ('ARCHIVO_VISUAL_PRUEBA', 'ARCHIVO_VISUAL_RESTAURADO')
                   ORDER BY e.id_evento DESC LIMIT 1
               ) = 'ARCHIVO_VISUAL_PRUEBA'"
            );
            $statement->execute($invoiceIds);
            return array_fill_keys(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)), true);
        } catch (Throwable $error) {
            // Si la etiqueta no se puede consultar, mostramos el historial completo.
            error_log('[facturacion] No se pudo consultar el archivo visual: ' . $error->getMessage());
            return [];
        }
    }

    /**
     * El ojo de inscripción debe contar únicamente los comprobantes visibles.
     * El historial fiscal archivado permanece íntegro en las tablas.
     */
    public static function historialInscripcionVisible(PDO $db, int $socioId, bool $mock = false): bool
    {
        if (!FiscalRepo::inscripcionesDisponibles($db)) return false;
        $q = $db->prepare("SELECT DISTINCT CASE WHEN c.clase = 'NOTA_CREDITO'
                THEN COALESCE(c.id_comprobante_asociado, c.id_comprobante)
                ELSE c.id_comprobante END AS id_factura
            FROM fe_inscripcion_vinculos v
            JOIN fe_comprobantes c ON c.id_comprobante = v.id_comprobante
            WHERE v.id_socio = ? AND c.entorno " . ($mock ? "= 'MOCK'" : "<> 'MOCK'"));
        $q->execute([$socioId]);
        $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) return false;
        $archivos = self::archivosVisuales($db, $ids);
        foreach ($ids as $id) {
            if (!isset($archivos[$id])) return true;
        }
        return false;
    }

    private static function mensaje(array $row, array $rechazo): string
    {
        $isCredit = $row['clase'] === 'NOTA_CREDITO';
        $name = $isCredit ? 'La Nota de Crédito' : 'La factura';
        return match ((string)$row['estado_fiscal']) {
            'AUTORIZADO' => $isCredit && $row['estado_reversion'] === 'PENDIENTE'
                ? 'Nota de Crédito autorizada. La reversión del pago se está completando.'
                : ($row['estado_documental'] === 'DISPONIBLE'
                    ? "{$name} fue autorizada por ARCA."
                    : "{$name} fue autorizada por ARCA. El PDF se está generando."),
            'RECHAZADO' => "{$name} fue rechazada por ARCA" . ($rechazo !== [] ? ': ' . implode(' · ', array_slice($rechazo, 0, 2)) : '.'),
            'PENDIENTE' => "{$name} está pendiente de emisión." . (!empty($row['ultimo_error']) ? ' ' . $row['ultimo_error'] : ''),
            'EN_PROCESO' => "{$name} se está procesando.",
            'INCIERTO' => "Resultado incierto. La numeración sigue reservada. Conciliá con ARCA sin repetir el cobro ni la emisión.",
            'CONFLICTO' => "{$name} requiere revisión manual: el número fiscal figura en ARCA con otros datos.",
            default => '',
        };
    }

    public static function resumenOperacion(PDO $db, int $operationId): array
    {
        $rows = FiscalRepo::comprobantesOperacion($db, $operationId);
        $items = array_map(static fn(array $row): array => self::resumen($row), $rows);
        $count = static fn(callable $filter): int => count(array_filter($items, $filter));
        $authorized = $count(static fn(array $i): bool => $i['autorizado']);
        $rejected = $count(static fn(array $i): bool => $i['estado_fiscal'] === 'RECHAZADO');
        $pending = count($items) - $authorized - $rejected;
        $docsPending = $count(static fn(array $i): bool => $i['autorizado'] && !$i['documento_disponible']);
        $total = count($items);

        if ($total > 0 && $authorized === $total) {
            $state = 'AUTORIZADO';
            $message = $total === 1 ? 'Factura C autorizada por ARCA.' : "{$total} facturas C autorizadas por ARCA.";
            if ($docsPending > 0) $message .= ' Algunos PDF se están generando.';
        } elseif ($total > 0 && $rejected === $total) {
            $state = 'RECHAZADO';
            $message = 'ARCA rechazó la facturación. El pago quedó registrado sin factura.';
        } elseif ($authorized === 0 && $rejected === 0) {
            $state = 'PENDIENTE';
            $message = 'El pago quedó registrado. La facturación sigue pendiente de confirmación.';
        } else {
            $state = 'PARCIAL';
            $message = "Pagos registrados. Facturas autorizadas: {$authorized} de {$total}.";
            if ($rejected > 0) $message .= " Rechazadas: {$rejected}.";
            if ($pending > 0) $message .= " Pendientes: {$pending}.";
        }
        if ($state === 'PARCIAL' && $docsPending > 0) $message .= " PDF pendientes: {$docsPending}.";
        if ($rejected > 0 || $pending > 0) {
            $message .= " No vuelvas a cobrar. Revisá la operación #{$operationId} con Administración.";
        }
        return [
            'id_operacion' => $operationId,
            'estado' => $state,
            'mensaje' => $message,
            'totales' => [
                'comprobantes' => $total,
                'autorizados' => $authorized,
                'rechazados' => $rejected,
                'pendientes' => $pending,
                'documentos_pendientes' => $docsPending,
            ],
            'comprobantes' => $items,
        ];
    }

    /**
     * Comprobantes vinculados a un pago activo o al historial de un período.
     * @return array<int,array<string,mixed>>
     */
    public static function comprobantesRelacionados(PDO $db, ?int $paymentId, ?int $socioId, ?int $year, ?int $periodId, bool $inscripciones = false): array
    {
        $ids = [];
        if ($inscripciones) {
            if ($socioId === null || !FiscalRepo::inscripcionesDisponibles($db)) return [];
            $q = $db->prepare('SELECT id_comprobante FROM fe_inscripcion_vinculos WHERE id_socio=?');
            $q->execute([$socioId]);
            $ids = array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        }
        if (!$inscripciones && $paymentId !== null) {
            $statement = $db->prepare('SELECT DISTINCT id_comprobante FROM fe_comprobante_lineas WHERE id_pago = ? OR id_pago_origen = ?');
            $statement->execute([$paymentId, $paymentId]);
            $ids = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        }
        if (!$inscripciones && $socioId !== null && $year !== null && $periodId !== null) {
            $statement = $db->prepare(
                'SELECT DISTINCT id_comprobante FROM fe_comprobante_lineas WHERE id_socio = ? AND anio = ? AND id_periodo IN (?, 7)'
            );
            $statement->execute([$socioId, $year, $periodId]);
            $ids = array_merge($ids, array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)));
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) return [];

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        // Consulta única (sin UNION sobre columnas JSON) compatible con MySQL 8 y MariaDB.
        $statement = $db->prepare(
            "SELECT * FROM fe_comprobantes
             WHERE clase = 'FACTURA'
               AND (
                    id_comprobante IN ({$placeholders})
                 OR id_comprobante IN (
                        SELECT n.id_comprobante_asociado FROM fe_comprobantes n
                        WHERE n.clase = 'NOTA_CREDITO' AND n.id_comprobante IN ({$placeholders})
                    )
               )
             ORDER BY id_comprobante DESC"
        );
        $statement->execute(array_merge($ids, $ids));
        $facturas = $statement->fetchAll(PDO::FETCH_ASSOC);
        $archivos = self::archivosVisuales($db, array_column($facturas, 'id_comprobante'));

        $result = [];
        foreach ($facturas as $factura) {
            $creditNotes = $db->prepare(
                "SELECT * FROM fe_comprobantes WHERE clase = 'NOTA_CREDITO' AND id_comprobante_asociado = ? ORDER BY id_comprobante DESC"
            );
            $creditNotes->execute([(int)$factura['id_comprobante']]);
            $notes = $creditNotes->fetchAll(PDO::FETCH_ASSOC);
            $active = null;
            foreach ($notes as $note) {
                if ($note['estado_fiscal'] !== 'RECHAZADO') {
                    $active = $note;
                    break;
                }
            }
            $summary = self::resumen($factura, $active);
            $summary['archivado_visual'] = isset($archivos[(int)$factura['id_comprobante']]);
            if ($factura['estado_fiscal']==='RECHAZADO') {
                $summary['correccion']=FiscalRechazos::candidato($db,$factura);
            }
            $prior=$db->prepare("SELECT creado_en, JSON_UNQUOTE(JSON_EXTRACT(detalle, '$.motivo')) AS motivo FROM fe_eventos
                WHERE id_comprobante=? AND evento='REINTENTO_RECHAZO' ORDER BY id_evento DESC");
            $prior->execute([$factura['id_comprobante']]);
            $summary['rechazos_previos']=$prior->fetchAll(PDO::FETCH_ASSOC);
            $summary['notas_credito'] = array_map(static fn(array $n): array => self::resumen($n), $notes);
            $summary['lineas'] = array_map(static fn(array $line): array => [
                'id_pago' => $line['id_pago'] === null ? null : (int)$line['id_pago'],
                'id_pago_origen' => (int)$line['id_pago_origen'],
                'vinculo_activo' => $line['id_pago'] !== null,
                'anio' => (int)$line['anio'],
                'id_periodo' => (int)$line['id_periodo'],
                'descripcion' => (string)$line['descripcion'],
                'importe' => number_format((float)$line['importe'], 2, '.', ''),
            ], FiscalRepo::lineas($db, (int)$factura['id_comprobante']));
            if (FiscalRepo::esInscripcion($factura)) {
                $link = FiscalRepo::vinculoInscripcion($db,(int)$factura['id_comprobante']);
                $summary['origen_pago'] = 'INSCRIPCION';
                if ($link) $summary['lineas'] = [[
                    'id_inscripcion'=>(int)$link['id_inscripcion_origen'],
                    'id_inscripcion_activa'=>$link['id_inscripcion'] === null ? null : (int)$link['id_inscripcion'],
                    'vinculo_activo'=>$link['id_inscripcion'] !== null,
                    'descripcion'=>'Inscripción de socio',
                    'importe'=>number_format((float)$link['importe'],2,'.',''),
                ]];
            }
            $result[] = $summary;
        }
        return $result;
    }

    /**
     * Agrega el estado fiscal a las filas del listado de Cuotas sin alterar
     * ninguno de sus campos existentes. Si las tablas fiscales no existen,
     * el listado queda exactamente como antes.
     */
    public static function anotarItems(PDO $db, array $items): array
    {
        if ($items === [] || !FiscalRepo::tablasDisponibles($db)) return $items;
        try {
            $paymentIds = array_values(array_unique(array_filter(array_map(
                static fn(array $item): int => (int)($item['id_pago'] ?? 0),
                $items
            ))));
            $byPayment = [];
            $rejectedPayments = [];
            if ($paymentIds !== []) {
                $placeholders = implode(',', array_fill(0, count($paymentIds), '?'));
                $statement = $db->prepare(
                    "SELECT l.id_pago, c.*, n.id_comprobante AS nc_id, n.estado_fiscal AS nc_estado,
                            n.estado_reversion AS nc_reversion
                     FROM fe_comprobante_lineas l
                     INNER JOIN fe_comprobantes c ON c.id_comprobante = l.id_comprobante
                     LEFT JOIN fe_comprobantes n ON n.nc_activa_para = c.id_comprobante
                     WHERE l.id_pago IN ({$placeholders})"
                );
                $statement->execute($paymentIds);
                foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $byPayment[(int)$row['id_pago']] = [
                        'id_comprobante' => (int)$row['id_comprobante'],
                        'estado_fiscal' => (string)$row['estado_fiscal'],
                        'estado_documental' => (string)$row['estado_documental'],
                        'numero_formateado' => $row['estado_fiscal'] === 'AUTORIZADO' && $row['numero'] !== null
                            ? sprintf('%05d-%08d', (int)$row['punto_venta'], (int)$row['numero'])
                            : null,
                        'documento_disponible' => $row['estado_fiscal'] === 'AUTORIZADO' && $row['estado_documental'] === 'DISPONIBLE',
                        'nota_credito_estado' => $row['nc_estado'],
                        'reversion_en_curso' => $row['nc_id'] !== null,
                        'simulado' => $row['entorno'] === FiscalConfig::ENTORNO_MOCK,
                    ];
                }
            }

            if ($paymentIds !== []) {
                $q=$db->prepare("SELECT DISTINCT l.id_pago_origen FROM fe_comprobante_lineas l
                    JOIN fe_comprobantes c USING(id_comprobante) WHERE c.clase='FACTURA'
                    AND c.estado_fiscal='RECHAZADO' AND l.id_pago_origen IN ({$placeholders})");
                $q->execute($paymentIds);
                $rejectedPayments=array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
            }
            $socioIds = array_values(array_unique(array_map(static fn(array $item): int => (int)$item['id_socio'], $items)));
            $year = (int)($items[0]['anio'] ?? 0);
            $history = [];
            $archivedHistory = [];
            if ($socioIds !== [] && $year > 0) {
                $placeholders = implode(',', array_fill(0, count($socioIds), '?'));
                $statement = $db->prepare(
                    "SELECT DISTINCT l.id_socio, l.id_periodo, c.id_comprobante,
                            CASE WHEN c.clase = 'FACTURA' THEN c.id_comprobante
                                 ELSE c.id_comprobante_asociado END AS id_factura
                     FROM fe_comprobante_lineas l
                     JOIN fe_comprobantes c ON c.id_comprobante = l.id_comprobante
                     WHERE l.anio = ? AND l.id_socio IN ({$placeholders})"
                );
                $statement->execute(array_merge([$year], $socioIds));
                $historyRows = $statement->fetchAll(PDO::FETCH_ASSOC);
                $archivos = self::archivosVisuales($db, array_column($historyRows, 'id_factura'));
                foreach ($historyRows as $row) {
                    $key = (int)$row['id_socio'] . '-' . (int)$row['id_periodo'];
                    if (isset($archivos[(int)$row['id_factura']])) {
                        $archivedHistory[$key] = true;
                    } else {
                        $history[$key] = true;
                    }
                }
            }

            foreach ($items as &$item) {
                $paymentId = (int)($item['id_pago'] ?? 0);
                $item['factura_rechazada'] = isset($rejectedPayments[$paymentId]) && !isset($byPayment[$paymentId]);
                $item['facturacion'] = $paymentId > 0 ? ($byPayment[$paymentId] ?? null) : null;
                $periodId = (int)($item['id_periodo'] ?? $item['mes'] ?? 0);
                $socio = (int)$item['id_socio'];
                $item['historial_fiscal'] = isset($history[$socio . '-' . $periodId]) || isset($history[$socio . '-7']);
                $item['historial_fiscal_archivado'] = isset($archivedHistory[$socio . '-' . $periodId]) || isset($archivedHistory[$socio . '-7']);
            }
            unset($item);
        } catch (Throwable $error) {
            error_log('[facturacion] No se pudo anotar el estado fiscal del listado: ' . $error->getMessage());
        }
        return $items;
    }
}
