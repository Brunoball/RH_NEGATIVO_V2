<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_repositorio.php';
require_once __DIR__ . '/arca_wsfe.php';

/**
 * Construye la intención fiscal (comprobantes PENDIENTES + snapshot inmutable)
 * a partir de datos confiables del backend. El frontend nunca determina
 * importes, receptor, tipo, punto de venta ni numeración.
 *
 * Unidad fiscal: una Factura C por operación de cobro y por socio receptor.
 * - Varios meses de un socio en una misma operación => una sola factura.
 * - Pago familiar o selección múltiple (varios socios) => una factura por
 *   socio, porque cada socio es el receptor identificado del servicio.
 */
final class FiscalPreparacion
{
    private const MARCADORES_E2E = ['PW E2E', 'PW EEE', 'PW-E2E', 'PWE2E', 'PW_E2E_'];

    /** Normaliza y valida el DNI como identificación fiscal del receptor. */
    public static function dniValido(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) return null;
        if (!preg_match('/^(?:\d{7,8}|\d{1,2}\.\d{3}\.\d{3})$/D', trim((string)$value))) return null;
        $digits = preg_replace('/\D/', '', trim((string)$value)) ?? '';
        if (!preg_match('/^\d{7,8}$/', $digits)) return null;
        $number = (int)$digits;
        return $number >= 1000000 && $number <= 99999999 ? $number : null;
    }

    public static function inicioPeriodo(int $year, int $periodId): string
    {
        if ($periodId === 7) return sprintf('%04d-01-01', $year);
        return sprintf('%04d-%02d-01', $year, $periodId * 2 - 1);
    }

    public static function finPeriodo(int $year, int $periodId): string
    {
        if ($periodId === 7) return sprintf('%04d-12-31', $year);
        return (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $periodId * 2)))->modify('last day of this month')->format('Y-m-d');
    }

    private static function centavos(mixed $amount): int
    {
        $text = number_format((float)$amount, 2, '.', '');
        [$integer, $decimals] = explode('.', $text);
        $sign = str_starts_with($integer, '-') ? -1 : 1;
        return $sign * (abs((int)$integer) * 100 + (int)$decimals);
    }

    private static function importe(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Crea los comprobantes PENDIENTES de una operación de cobro.
     * Debe ejecutarse dentro de la transacción que registró los pagos.
     *
     * @param array<int,array<string,mixed>> $lines Líneas devueltas por CuotasRegistros::guardarObjetivos
     * @return int[] IDs de comprobantes creados
     */
    public static function prepararCobro(
        PDO $db,
        int $operationId,
        string $entorno,
        array $lines,
        ?int $userId
    ): array {
        if ($lines === []) throw new FiscalException('No hay cuotas para facturar.', 'FACTURACION_SIN_IMPORTE', 422);
        $emisor = $entorno === FiscalConfig::ENTORNO_MOCK ? FiscalMockConstantes::emisor() : FiscalConfig::emisor();

        $bySocio = [];
        foreach ($lines as $line) {
            if (($line['estado'] ?? 'PAGADO') !== 'PAGADO') {
                throw new FiscalException('Las condonaciones no se facturan.', 'FACTURACION_SIN_IMPORTE', 422);
            }
            $bySocio[(int)$line['id_socio']][] = $line;
        }
        ksort($bySocio);

        $receptores = self::receptores($db, array_keys($bySocio));
        $ids = [];
        foreach ($bySocio as $socioId => $socioLines) {
            $receptor = $receptores[$socioId] ?? null;
            if ($receptor === null) {
                throw new FiscalException('No se encontró el socio receptor de la factura.', 'RECEPTOR_INEXISTENTE', 404);
            }
            $dni = self::dniValido($receptor['dni']);
            if ($dni === null) {
                throw new FiscalException(
                    sprintf(
                        'No se puede facturar: el socio %s (N° %d) no tiene un DNI válido registrado. Corregí el DNI o registrá el pago sin facturar.',
                        $receptor['nombre'],
                        $socioId
                    ),
                    'RECEPTOR_SIN_DOCUMENTO',
                    422,
                    ['id_socio' => $socioId]
                );
            }
            if ($entorno === FiscalConfig::ENTORNO_MOCK && !self::esRegistroE2E((string)$receptor['nombre'])) {
                throw new FiscalException('El simulador sólo admite socios de prueba.', 'E2E_SCOPE_BLOCKED', 409);
            }
            if ($entorno !== FiscalConfig::ENTORNO_MOCK && self::esRegistroE2E((string)$receptor['nombre'])) {
                throw new FiscalException('Un registro de testing no puede recibir comprobantes fiscales reales.', 'E2E_SCOPE_BLOCKED', 409);
            }

            usort($socioLines, static fn(array $a, array $b): int => [(int)$a['anio'], (int)$a['id_periodo']] <=> [(int)$b['anio'], (int)$b['id_periodo']]);
            $detail = [];
            $totalCents = 0;
            $desde = null;
            $hasta = null;
            foreach ($socioLines as $index => $line) {
                $year = (int)$line['anio'];
                $periodId = (int)$line['id_periodo'];
                $cents = self::centavos($line['monto']);
                if ($cents <= 0) throw new FiscalException('Una cuota no tiene importe facturable.', 'FACTURACION_SIN_IMPORTE', 422);
                $totalCents += $cents;
                $start = self::inicioPeriodo($year, $periodId);
                $end = self::finPeriodo($year, $periodId);
                $desde = $desde === null || $start < $desde ? $start : $desde;
                $hasta = $hasta === null || $end > $hasta ? $end : $hasta;
                $discount = $line['porcentaje_descuento_familiar_pago'] ?? null;
                $detail[] = [
                    'orden' => $index + 1,
                    'id_pago' => (int)$line['id_pago'],
                    'id_socio' => $socioId,
                    'anio' => $year,
                    'id_periodo' => $periodId,
                    'codigo' => $periodId === 7 ? sprintf('CA-%04d', $year) : sprintf('P%d-%04d', $periodId, $year),
                    'descripcion' => sprintf(
                        'Cuota social %s (%s) %d',
                        trim(preg_replace('/\s+\d{4}$/', '', (string)$line['periodo']) ?? ''),
                        (string)$line['periodo_meses'],
                        $year
                    ),
                    'monto_base' => $line['monto_base'] !== null ? number_format((float)$line['monto_base'], 2, '.', '') : null,
                    'porcentaje_descuento' => $discount !== null ? number_format((float)$discount, 2, '.', '') : null,
                    'tipo_pago' => $line['tipo_pago'] ?? null,
                    'importe' => self::importe($cents),
                ];
            }
            $total = self::importe($totalCents);
            $first = $socioLines[0];
            $snapshot = [
                'version' => 1,
                'clase' => 'FACTURA',
                'cbte_tipo' => FiscalConfig::CBTE_FACTURA_C,
                'letra' => 'C',
                'entorno' => $entorno,
                'emisor' => $emisor,
                'receptor' => [
                    'id_socio' => $socioId,
                    'nombre' => (string)$receptor['nombre'],
                    'doc_tipo' => FiscalConfig::DOC_TIPO_DNI,
                    'doc_nro' => $dni,
                    'condicion_iva_id' => FiscalConfig::CONDICION_IVA_CONSUMIDOR_FINAL,
                    'condicion_iva' => 'Consumidor Final',
                    'domicilio' => self::domicilio($receptor),
                ],
                'concepto' => FiscalConfig::CONCEPTO_SERVICIOS,
                'fch_serv_desde' => $desde,
                'fch_serv_hasta' => $hasta,
                'moneda' => FiscalConfig::MONEDA,
                'condicion_venta' => 'Contado',
                'medio_pago' => (string)($first['medio_pago'] ?? ''),
                'fecha_pago' => (string)$first['fecha_pago'],
                'lineas' => $detail,
                'importe_total' => $total,
            ];
            $id = FiscalRepo::crearComprobante($db, [
                'id_operacion' => $operationId,
                'clase' => 'FACTURA',
                'cbte_tipo' => FiscalConfig::CBTE_FACTURA_C,
                'entorno' => $entorno,
                'cuit_emisor' => (int)$emisor['cuit'],
                'punto_venta' => (int)$emisor['punto_venta'],
                'concepto' => FiscalConfig::CONCEPTO_SERVICIOS,
                'fch_serv_desde' => $desde,
                'fch_serv_hasta' => $hasta,
                'doc_tipo' => FiscalConfig::DOC_TIPO_DNI,
                'doc_nro' => $dni,
                'condicion_iva_receptor' => FiscalConfig::CONDICION_IVA_CONSUMIDOR_FINAL,
                'id_socio_receptor' => $socioId,
                'receptor_nombre' => mb_substr((string)$receptor['nombre'], 0, 160),
                'importe_total' => $total,
                'moneda' => FiscalConfig::MONEDA,
                'snapshot' => $snapshot,
                'id_comprobante_asociado' => null,
                'motivo' => null,
                'estado_reversion' => 'NO_APLICA',
                'id_usuario' => $userId,
            ]);
            foreach ($detail as $line) FiscalRepo::crearLinea($db, $id, (int)$line['orden'], $line, true);
            FiscalRepo::evento($db, $id, 'INTENCION_REGISTRADA', null, 'PENDIENTE', [
                'operacion' => $operationId,
                'importe' => $total,
                'cuotas' => count($detail),
                'receptor' => (string)$receptor['nombre'],
            ], 'WEB', $userId);
            $ids[] = $id;
        }
        return $ids;
    }

    /** Inscripción: un cobro único, sin inventar período de cuota ni id_pago. */
    public static function prepararInscripcion(PDO $db, int $operationId, string $entorno, array $item, ?int $userId): array
    {
        self::validarReceptores($db, [(int)$item['id_socio']], $entorno);
        if (($item['estado'] ?? '') !== 'PAGADO' || (int)$item['monto'] <= 0 || !(int)$item['id_medio_pago']) {
            throw new FiscalException('La inscripción no contiene un cobro facturable.', 'FACTURACION_SIN_IMPORTE', 422);
        }
        $socio = (int)$item['id_socio'];
        $r = self::receptores($db, [$socio])[$socio];
        $dni = self::dniValido($r['dni']);
        $emisor = $entorno === FiscalConfig::ENTORNO_MOCK ? FiscalMockConstantes::emisor() : FiscalConfig::emisor();
        $total = self::importe(self::centavos($item['monto']));
        $date = (string)$item['fecha_pago'];
        $detail = [
            'orden'=>1, 'id_inscripcion'=>(int)$item['id_inscripcion'], 'id_socio'=>$socio,
            'codigo'=>'INSCRIPCION', 'descripcion'=>'Inscripción de socio', 'monto_base'=>$total,
            'porcentaje_descuento'=>null, 'importe'=>$total,
        ];
        $snapshot = [
            'version'=>1, 'origen_pago'=>'INSCRIPCION', 'clase'=>'FACTURA',
            'cbte_tipo'=>FiscalConfig::CBTE_FACTURA_C, 'letra'=>'C', 'entorno'=>$entorno,
            'emisor'=>$emisor,
            'receptor'=>['id_socio'=>$socio,'nombre'=>(string)$r['nombre'],
                'doc_tipo'=>FiscalConfig::DOC_TIPO_DNI,'doc_nro'=>$dni,
                'condicion_iva_id'=>FiscalConfig::CONDICION_IVA_CONSUMIDOR_FINAL,
                'condicion_iva'=>'Consumidor Final','domicilio'=>self::domicilio($r)],
            'concepto'=>FiscalConfig::CONCEPTO_SERVICIOS,
            'fch_serv_desde'=>$date,'fch_serv_hasta'=>$date,'moneda'=>FiscalConfig::MONEDA,
            'condicion_venta'=>'Contado','medio_pago'=>(string)$item['medio_pago'],
            'fecha_pago'=>$date,'id_medio_pago'=>(int)$item['id_medio_pago'],
            'lineas'=>[$detail],'importe_total'=>$total,
        ];
        $id = FiscalRepo::crearComprobante($db, [
            'id_operacion'=>$operationId,'clase'=>'FACTURA','cbte_tipo'=>FiscalConfig::CBTE_FACTURA_C,
            'entorno'=>$entorno,'cuit_emisor'=>(int)$emisor['cuit'],'punto_venta'=>(int)$emisor['punto_venta'],
            'concepto'=>FiscalConfig::CONCEPTO_SERVICIOS,'fch_serv_desde'=>$date,'fch_serv_hasta'=>$date,
            'doc_tipo'=>FiscalConfig::DOC_TIPO_DNI,'doc_nro'=>$dni,
            'condicion_iva_receptor'=>FiscalConfig::CONDICION_IVA_CONSUMIDOR_FINAL,
            'id_socio_receptor'=>$socio,'receptor_nombre'=>mb_substr((string)$r['nombre'],0,160),
            'importe_total'=>$total,'moneda'=>FiscalConfig::MONEDA,'snapshot'=>$snapshot,
            'estado_reversion'=>'NO_APLICA','id_usuario'=>$userId,
        ]);
        FiscalRepo::crearVinculoInscripcion($db, $id, $item, true);
        FiscalRepo::evento($db,$id,'INTENCION_REGISTRADA',null,'PENDIENTE',[
            'operacion'=>$operationId,'id_inscripcion'=>(int)$item['id_inscripcion'],'importe'=>$total
        ],'WEB',$userId);
        return [$id];
    }

    /**
     * Crea la Nota de Crédito C PENDIENTE por el total de una factura autorizada.
     * Usa exclusivamente los datos históricos (snapshot) de la factura original.
     */
    public static function prepararNotaCredito(PDO $db, int $operationId, array $factura, string $motivo, ?int $userId): int
    {
        $original = json_decode((string)$factura['snapshot'], true);
        if (!is_array($original)) throw new FiscalException('El snapshot de la factura original no es válido.', 'SNAPSHOT_INVALIDO', 500);
        $lines = FiscalRepo::lineas($db, (int)$factura['id_comprobante']);
        $snapshot = $original;
        $snapshot['clase'] = 'NOTA_CREDITO';
        $snapshot['cbte_tipo'] = FiscalConfig::CBTE_NOTA_CREDITO_C;
        $snapshot['motivo'] = $motivo;
        $snapshot['asociado'] = [
            'id_comprobante' => (int)$factura['id_comprobante'],
            'cbte_tipo' => (int)$factura['cbte_tipo'],
            'punto_venta' => (int)$factura['punto_venta'],
            'numero' => (int)$factura['numero'],
            'fecha' => (string)$factura['fecha_cbte'],
            'cae' => (string)$factura['cae'],
            'cuit' => (int)$factura['cuit_emisor'],
        ];

        $id = FiscalRepo::crearComprobante($db, [
            'id_operacion' => $operationId,
            'clase' => 'NOTA_CREDITO',
            'cbte_tipo' => FiscalConfig::CBTE_NOTA_CREDITO_C,
            'entorno' => $factura['entorno'],
            'cuit_emisor' => (int)$factura['cuit_emisor'],
            'punto_venta' => (int)$factura['punto_venta'],
            'concepto' => (int)$factura['concepto'],
            'fch_serv_desde' => $factura['fch_serv_desde'],
            'fch_serv_hasta' => $factura['fch_serv_hasta'],
            'doc_tipo' => (int)$factura['doc_tipo'],
            'doc_nro' => (int)$factura['doc_nro'],
            'condicion_iva_receptor' => (int)$factura['condicion_iva_receptor'],
            'id_socio_receptor' => (int)$factura['id_socio_receptor'],
            'receptor_nombre' => (string)$factura['receptor_nombre'],
            // Sólo reversión total: el importe nunca supera al de la factura.
            'importe_total' => $factura['importe_total'],
            'moneda' => $factura['moneda'],
            'snapshot' => $snapshot,
            'id_comprobante_asociado' => (int)$factura['id_comprobante'],
            'motivo' => $motivo,
            'estado_reversion' => 'PENDIENTE',
            'id_usuario' => $userId,
        ]);
        if (FiscalRepo::esInscripcion($factura)) {
            $link = FiscalRepo::vinculoInscripcion($db, (int)$factura['id_comprobante'], true);
            if (!$link || $link['id_inscripcion'] === null || $lines) {
                throw new FiscalException('Vínculo de inscripción inconsistente.', 'REVERSION_INCONSISTENTE', 409);
            }
            FiscalRepo::crearVinculoInscripcion($db, $id, $link, false);
        }
        foreach ($lines as $line) {
            FiscalRepo::crearLinea($db, $id, (int)$line['orden'], [
                'id_pago' => (int)$line['id_pago_origen'],
                'id_socio' => (int)$line['id_socio'],
                'anio' => (int)$line['anio'],
                'id_periodo' => (int)$line['id_periodo'],
                'descripcion' => $line['descripcion'],
                'monto_base' => $line['monto_base'],
                'porcentaje_descuento' => $line['porcentaje_descuento'],
                'importe' => $line['importe'],
            ], false);
        }
        FiscalRepo::evento($db, $id, 'NC_INTENCION_REGISTRADA', null, 'PENDIENTE', [
            'factura' => (int)$factura['id_comprobante'],
            'importe' => (string)$factura['importe_total'],
            'receptor' => (string)$factura['receptor_nombre'],
        ], 'WEB', $userId);
        return $id;
    }

    /** Detalle FECAEDetRequest a partir del comprobante persistido. */
    public static function detalleSolicitud(array $c, int $numero, string $fecha): array
    {
        $snapshot = json_decode((string)$c['snapshot'], true) ?: [];
        $total = round((float)$c['importe_total'], 2);
        $detail = [
            'Concepto' => (int)$c['concepto'],
            'DocTipo' => (int)$c['doc_tipo'],
            'DocNro' => (int)$c['doc_nro'],
            'CbteDesde' => $numero,
            'CbteHasta' => $numero,
            'CbteFch' => WsfeClient::fechaArca($fecha),
            'ImpTotal' => $total,
            'ImpTotConc' => 0,
            'ImpNeto' => $total,
            'ImpOpEx' => 0,
            'ImpTrib' => 0,
            'ImpIVA' => 0,
            'FchServDesde' => WsfeClient::fechaArca((string)$c['fch_serv_desde']),
            'FchServHasta' => WsfeClient::fechaArca((string)$c['fch_serv_hasta']),
            'FchVtoPago' => WsfeClient::fechaArca($fecha),
            'MonId' => FiscalConfig::MONEDA,
            'MonCotiz' => 1,
            'CondicionIVAReceptorId' => (int)$c['condicion_iva_receptor'],
        ];
        if ($c['clase'] === 'NOTA_CREDITO') {
            $asoc = $snapshot['asociado'] ?? null;
            if (!is_array($asoc)) throw new FiscalException('La Nota de Crédito no tiene comprobante asociado.', 'NC_SIN_ASOCIADO', 500);
            $detail['CbtesAsoc'] = ['CbteAsoc' => [[
                'Tipo' => (int)$asoc['cbte_tipo'],
                'PtoVta' => (int)$asoc['punto_venta'],
                'Nro' => (int)$asoc['numero'],
                'Cuit' => (string)$asoc['cuit'],
                'CbteFch' => WsfeClient::fechaArca((string)$asoc['fecha']),
            ]]];
        }
        return $detail;
    }

    /** @return array<int,array<string,mixed>> */
    private static function receptores(PDO $db, array $ids): array
    {
        if ($ids === []) return [];
        $statement = $db->prepare(
            'SELECT id_socio, nombre, dni, domicilio, numero, localidad FROM socios
             WHERE id_socio IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id_socio FOR UPDATE'
        );
        $statement->execute(array_values($ids));
        $map = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) $map[(int)$row['id_socio']] = $row;
        return $map;
    }

    public static function domicilio(array $row): string
    {
        $street = trim(trim((string)($row['domicilio'] ?? '')) . ' ' . trim((string)($row['numero'] ?? '')));
        $city = trim((string)($row['localidad'] ?? ''));
        return trim($street . ($street !== '' && $city !== '' ? ' - ' : '') . $city);
    }

    public static function esRegistroE2E(string $text): bool
    {
        $upper = mb_strtoupper($text, 'UTF-8');
        foreach (self::MARCADORES_E2E as $marker) {
            if (str_contains($upper, $marker)) return true;
        }
        return false;
    }

    /** Validación previa (antes de tocar pagos): todos los receptores deben tener DNI. */
    public static function validarReceptores(PDO $db, array $socioIds, string $entorno): void
    {
        $socioIds = array_values(array_unique(array_filter(array_map('intval', $socioIds), static fn(int $id): bool => $id > 0)));
        $rows = self::receptores($db, $socioIds);
        $sinDni = [];
        foreach ($socioIds as $id) {
            $row = $rows[$id] ?? null;
            if ($row === null) continue; // El flujo de cuotas informa el 404 con su mensaje habitual.
            if ($entorno !== FiscalConfig::ENTORNO_MOCK && self::esRegistroE2E((string)$row['nombre'])) {
                throw new FiscalException('Un registro de testing no puede recibir comprobantes fiscales reales.', 'E2E_SCOPE_BLOCKED', 409);
            }
            if (self::dniValido($row['dni']) === null) $sinDni[] = sprintf('%s (N° %d)', $row['nombre'], $id);
        }
        if ($sinDni !== []) {
            throw new FiscalException(
                'No se puede facturar porque estos socios no tienen un DNI válido: ' . implode(', ', array_slice($sinDni, 0, 10))
                . (count($sinDni) > 10 ? ' y otros.' : '.') . ' Corregí el DNI o registrá el pago sin facturar.',
                'RECEPTOR_SIN_DOCUMENTO',
                422,
                ['socios' => count($sinDni)]
            );
        }
    }
}
