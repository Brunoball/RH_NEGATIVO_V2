<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_preparacion.php';
require_once __DIR__ . '/fiscal_storage.php';
require_once __DIR__ . '/fiscal_pdf.php';
require_once __DIR__ . '/../../core/domain.php';

/**
 * Máquina de estados fiscal. ARCA, R2 y MySQL no comparten transacción: cada
 * paso persiste su estado antes de llamar al siguiente servicio externo.
 *
 * Estados fiscales:
 *   PENDIENTE   -> intención persistida, sin número solicitado.
 *   EN_PROCESO  -> número reservado y solicitud enviada (o por enviarse).
 *   AUTORIZADO  -> CAE obtenido (terminal).
 *   RECHAZADO   -> ARCA rechazó; no consumió numeración (terminal).
 *   INCIERTO    -> no se conoce el resultado; se concilia con FECompConsultar.
 *   CONFLICTO   -> el número existe en ARCA con datos ajenos; serie bloqueada
 *                  hasta revisión manual (nunca se asocia automáticamente).
 * Estados documentales: NO_APLICA, PENDIENTE, DISPONIBLE, ERROR.
 * Reversión (sólo NC): NO_APLICA, PENDIENTE, COMPLETADA.
 */
final class FiscalServicio
{
    private const ESPERA_LOCK_SERIE = 20;

    /** @var (Closure(string):WsfeClient)|null */
    private ?Closure $clientFactory = null;
    /** @var (Closure(string):FiscalStorage)|null */
    private ?Closure $storageFactory = null;

    public function __construct(
        private readonly PDO $db,
        private readonly string $origen = 'WEB',
        private readonly ?int $userId = null,
        private readonly ?array $auth = null
    ) {
    }

    /** Sólo para pruebas automatizadas: reemplaza los clientes externos por dobles. */
    public function conDoblesDePrueba(?Closure $clientFactory, ?Closure $storageFactory): self
    {
        $this->clientFactory = $clientFactory;
        $this->storageFactory = $storageFactory;
        return $this;
    }

    /** Procesa una lista de comprobantes hasta agotar el presupuesto de tiempo. */
    public function procesarVarios(array $ids, float $deadline): void
    {
        foreach ($ids as $id) {
            if (microtime(true) >= $deadline) break;
            try {
                $this->procesar((int)$id, $deadline);
            } catch (Throwable $error) {
                error_log('[facturacion] Error procesando comprobante ' . (int)$id . ': ' . $error->getMessage());
            }
        }
    }

    /**
     * Avanza un comprobante por su máquina de estados. Nunca reintenta a
     * ciegas FECAESolicitar: un resultado incierto siempre se concilia primero.
     */
    public function procesar(int $id, float $deadline): void
    {
        $row = FiscalRepo::comprobante($this->db, $id);
        if ($row === null) throw new FiscalException('El comprobante no existe.', 'COMPROBANTE_NO_ENCONTRADO', 404);
        if (!FiscalContexto::puedeConsultarEntorno((string)$row['entorno'])) {
            return; // Sin integración disponible para ese entorno: queda como está.
        }
        if ($row['entorno'] !== 'MOCK' && ((int)$row['cuit_emisor'] !== FiscalConfig::cuit()
            || (int)$row['punto_venta'] !== FiscalConfig::puntoVenta())) {
            throw new FiscalException('Emisor o punto de venta incompatible.', 'SERIE_INCOMPATIBLE', 409);
        }
        $puedeEmitir = FiscalContexto::puedeProcesarEntorno((string)$row['entorno']);
        $token = FiscalRepo::reclamar($this->db, $id);
        if ($token === null) return; // Otro proceso lo está atendiendo.

        try {
            for ($step = 0; $step < 6 && microtime(true) < $deadline; $step++) {
                $c = FiscalRepo::comprobante($this->db, $id);
                $estado = (string)$c['estado_fiscal'];
                if ($estado === 'PENDIENTE') {
                    // Sólo la emisión exige ARCA_ALLOW_REAL_EMISSION=true.
                    if (!$puedeEmitir || !$this->emitir($c, $token)) break;
                    continue;
                }
                if ($estado === 'EN_PROCESO' || $estado === 'INCIERTO') {
                    $lock = $this->lockSerie($c);
                    $stmt = $this->db->prepare('SELECT GET_LOCK(?,0)');
                    $stmt->execute([$lock]);
                    if ((int)$stmt->fetchColumn() !== 1) break;
                    try {
                        if (!$this->reconciliar($c, $token)) break;
                    } finally {
                        $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
                    }
                    continue;
                }
                if ($estado === 'AUTORIZADO') {
                    if ($c['clase'] === 'NOTA_CREDITO' && $c['estado_reversion'] === 'PENDIENTE') {
                        if (!$this->completarReversion($c, $token)) break;
                        continue;
                    }
                    if (in_array($c['estado_documental'], ['PENDIENTE', 'ERROR'], true)) {
                        $this->documentar($c, $token);
                    }
                }
                break; // AUTORIZADO completo, RECHAZADO o CONFLICTO.
            }
        } finally {
            FiscalRepo::liberar($this->db, $id, $token);
        }
    }

    /**
     * Resolución manual (CLI) de un CONFLICTO: vuelve a consultar ARCA.
     * - Si ahora coincide: se asocia (AUTORIZADO).
     * - Sólo en MOCK se libera un número ajeno. En real se mantiene el bloqueo.
     */
    public function resolverConflicto(int $id): string
    {
        $row = FiscalRepo::comprobante($this->db, $id);
        if ($row === null) throw new FiscalException('El comprobante no existe.', 'COMPROBANTE_NO_ENCONTRADO', 404);
        if (!FiscalContexto::puedeConsultarEntorno($row['entorno'])
            || ($row['entorno'] !== 'MOCK' && ((int)$row['cuit_emisor'] !== FiscalConfig::cuit() || (int)$row['punto_venta'] !== FiscalConfig::puntoVenta()))) {
            throw new FiscalException('Entorno de conciliación incompatible.', 'SERIE_INCOMPATIBLE', 409);
        }
        if ($row['estado_fiscal'] !== 'CONFLICTO') {
            throw new FiscalException('El comprobante no está en conflicto.', 'ESTADO_INVALIDO', 409);
        }
        $token = FiscalRepo::reclamar($this->db, $id);
        if ($token === null) throw new FiscalException('El comprobante está siendo procesado.', 'OCUPADO', 409);
        try {
            $row = FiscalRepo::comprobante($this->db, $id);
            if ($row['estado_fiscal'] !== 'CONFLICTO') throw new FiscalException('Estado modificado.', 'ESTADO_INVALIDO', 409);
            $client = $this->cliente((string)$row['entorno']);
            $found = $client->consultar((int)$row['cbte_tipo'], (int)$row['punto_venta'], (int)$row['numero']);
            if ($found !== null && self::diferencias($row, $found) === [] && preg_match('/^\d{14}$/', (string)$found['cae'])) {
                $this->marcarAutorizado($row, $token, (string)$found['cae'], (string)$found['cae_vto'], [], ['conciliado' => true, 'manual' => true], 'CONFLICTO_CONCILIADO');
                return 'AUTORIZADO';
            }
            if ($found === null || $row['entorno'] !== 'MOCK') {
                throw new FiscalException('Conflicto sin resolver. Mantener la reserva y conciliar manualmente.', 'CONFLICTO', 409);
            }
            FiscalRepo::actualizar($this->db, $id, $token, [
                'estado_fiscal' => 'PENDIENTE',
                'numero' => null,
                'ultimo_error' => 'Conflicto revisado manualmente: el número pertenece a otro comprobante. Se emitirá con un número nuevo.',
                'proximo_intento_en' => null,
            ]);
            FiscalRepo::evento($this->db, $id, 'CONFLICTO_RESUELTO_MANUAL', 'CONFLICTO', 'PENDIENTE', [
                'numero_ajeno' => (int)$row['numero'],
                'diferencias' => $found === null ? ['inexistente'] : self::diferencias($row, $found),
            ], $this->origen, $this->userId);
            return 'PENDIENTE';
        } finally {
            FiscalRepo::liberar($this->db, $id, $token);
        }
    }

    /**
     * Sólo CLI, con procesos drenados y constancia externa de NO procesamiento.
     * No llama a FECAESolicitar. El hash identifica evidencia archivada por el operador,
     * no constituye prueba automática de ausencia.
     */
    public function confirmarAusencia(int $id, string $entorno, int $intento, int $numero, string $evidencia): void
    {
        if (PHP_SAPI !== 'cli' || $this->origen !== 'CLI' || FiscalConfig::allowRealEmission()
            || !FiscalContexto::puedeConsultarEntorno($entorno) || $intento < 1 || $numero < 1
            || !preg_match('/^[a-f0-9]{64}$/D', $evidencia)) {
            throw new FiscalException('Requiere CLI, emisión cortada, integración de consulta y evidencia.', 'CONTROL_REQUERIDO',409);
        }
        $token = FiscalRepo::reclamar($this->db,$id);
        if (!$token) throw new FiscalException('Reserva ocupada o inexistente.', 'OCUPADO',409);
        $lock = null;
        try {
            $c = FiscalRepo::comprobante($this->db,$id);
            if ($c['entorno'] !== $entorno || $c['estado_fiscal'] !== 'INCIERTO'
                || (int)$c['intentos'] !== $intento || (int)$c['numero'] !== $numero || $c['cae'] !== null
                || ($entorno !== 'MOCK' && ((int)$c['cuit_emisor'] !== FiscalConfig::cuit() || (int)$c['punto_venta'] !== FiscalConfig::puntoVenta()))) {
                throw new FiscalException('La constancia no corresponde al intento incierto.', 'RESERVA_DISTINTA',409);
            }
            $name = $this->lockSerie($c);
            $q = $this->db->prepare('SELECT GET_LOCK(?,0)');
            $q->execute([$name]);
            if ((int)$q->fetchColumn() !== 1) throw new FiscalException('Serie ocupada.', 'OCUPADO',409);
            $lock = $name;
            $client = $this->cliente($entorno);
            $tipo = (int)$c['cbte_tipo'];
            $pv = (int)$c['punto_venta'];
            if (FiscalRepo::serieAbierta($this->db,$c) !== []
                || FiscalRepo::maximoAutorizadoLocal($this->db,$c) !== $numero - 1
                || $client->consultar($tipo,$pv,$numero) !== null
                || $client->ultimoAutorizado($pv,$tipo) !== $numero - 1
                || $client->consultar($tipo,$pv,$numero) !== null) {
                throw new FiscalException('No se puede liberar. Conciliar la serie sin emitir.', 'SERIE_INCONSISTENTE',409);
            }
            transaction($this->db,function () use ($id,$token,$c,$numero,$intento,$evidencia): void {
                $q = $this->db->prepare("UPDATE fe_comprobantes SET estado_fiscal='PENDIENTE',numero=NULL,
                    respuesta=NULL,proximo_intento_en=NULL,ultimo_error='Ausencia confirmada por operador. Pendiente de emisión.'
                    WHERE id_comprobante=? AND estado_fiscal='INCIERTO' AND bloqueo_token=? AND bloqueado_hasta>=NOW()
                    AND numero=? AND intentos=? AND cae IS NULL");
                $q->execute([$id,$token,$numero,$intento]);
                if ($q->rowCount() !== 1) throw new FiscalException('Reserva modificada.', 'RESERVA_DISTINTA',409);
                $this->db->prepare("INSERT INTO fe_eventos(id_comprobante,evento,estado_anterior,estado_nuevo,detalle,origen)
                    VALUES (?,'AUSENCIA_CONFIRMADA','INCIERTO','PENDIENTE',?,'CLI')")->execute([$id,FiscalRepo::json([
                        'numero'=>$numero,'intento'=>$intento,'evidencia_sha256'=>$evidencia,
                        'solicitud'=>json_decode((string)$c['solicitud'],true),'ultimo_error'=>$c['ultimo_error']
                    ])]);
            });
        } finally {
            if ($lock !== null) $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
            FiscalRepo::liberar($this->db,$id,$token);
        }
    }

    private function cliente(string $entorno): WsfeClient
    {
        if ($this->clientFactory !== null) return ($this->clientFactory)($entorno);
        return WsfeClient::crear($entorno, $this->db);
    }

    private function almacenamiento(string $entorno): FiscalStorage
    {
        if ($this->storageFactory !== null) return ($this->storageFactory)($entorno);
        return FiscalStorageKeys::forEntorno($entorno);
    }

    private function lockSerie(array $c): string
    {
        return 'rhfe:' . substr(sha1(implode('|', [$c['entorno'], $c['cuit_emisor'], $c['punto_venta'], $c['cbte_tipo']])), 0, 40);
    }

    /** @return bool true si el comprobante avanzó de estado */
    private function emitir(array $c, string $token): bool
    {
        $id = (int)$c['id_comprobante'];
        $lockName = $this->lockSerie($c);
        $statement = $this->db->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute([$lockName, self::ESPERA_LOCK_SERIE]);
        if ((int)$statement->fetchColumn() !== 1) {
            FiscalRepo::actualizar($this->db, $id, $token, [
                'ultimo_error' => 'Otra emisión de la misma serie está en curso.',
                'proximo_intento_en' => FiscalSql::enSegundos(30),
            ]);
            return false;
        }

        try {
            try {
                $prepared = $this->prepararNumero($c, $token);
            } catch (FiscalException | FiscalTransportException $error) {
                if ($error instanceof FiscalException && in_array($error->errorCode(), ['NC_ASOCIACION','SNAPSHOT_INVALIDO','SERIE_AGOTADA'], true)) {
                    FiscalRepo::actualizar($this->db, $id, $token, ['ultimo_error' => $error->getMessage(), 'proximo_intento_en' => FiscalSql::enSegundos(3600)]);
                    FiscalRepo::evento($this->db, $id, 'VALIDACION_FALLIDA', 'PENDIENTE', 'PENDIENTE', ['codigo' => $error->errorCode()], $this->origen, $this->userId);
                    return false;
                }
                FiscalRepo::actualizar($this->db, $id, $token, [
                    'ultimo_error' => 'No se pudo consultar la numeración en ARCA. Se reintentará automáticamente.',
                    'proximo_intento_en' => FiscalSql::enSegundos(60),
                ]);
                FiscalRepo::evento($this->db, $id, 'NUMERACION_NO_DISPONIBLE', 'PENDIENTE', 'PENDIENTE', ['error' => mb_substr($error->getMessage(), 0, 200)], $this->origen, $this->userId);
                return false;
            }
            if ($prepared === null) return false;
            [$client, $numero, $fecha, $detail] = $prepared;

            // 3) Intención con número reservado, persistida ANTES de llamar a ARCA.
            transaction($this->db, function () use ($id,$token,$numero,$fecha,$detail): void {
                FiscalRepo::incrementarIntentos($this->db, $id, $token);
                FiscalRepo::actualizar($this->db, $id, $token, [
                    'numero' => $numero,
                    'fecha_cbte' => $fecha,
                    'fch_vto_pago' => $fecha,
                    'solicitud' => $detail,
                    'respuesta' => ['fase'=>'RESERVADO'],
                    'estado_fiscal' => 'EN_PROCESO',
                    'ultimo_error' => null,
                    'proximo_intento_en' => null,
                ]);
                FiscalRepo::evento($this->db, $id, 'SOLICITUD_CAE', 'PENDIENTE', 'EN_PROCESO', ['numero' => $numero, 'fecha' => $fecha], $this->origen, $this->userId);

            });
            FiscalContexto::fallaSimulada($c['entorno'], 'CORTE_PREVIO');
            // La transición se confirma antes del transporte. Un proceso sin token o sin
            // lock de serie nunca puede iniciar una llamada (incluso después de una pausa).
            $send = $this->db->prepare("UPDATE fe_comprobantes SET respuesta=JSON_OBJECT('fase','ENVIANDO'),
                bloqueado_hasta=DATE_ADD(NOW(),INTERVAL 240 SECOND)
                WHERE id_comprobante=? AND bloqueo_token=? AND bloqueado_hasta>=NOW()
                AND estado_fiscal='EN_PROCESO' AND numero=? AND JSON_UNQUOTE(JSON_EXTRACT(respuesta, '$.fase'))='RESERVADO'
                AND IS_USED_LOCK(?)=CONNECTION_ID()");
            $send->execute([$id,$token,$numero,$lockName]);
            if ($send->rowCount() !== 1) return false;

            // 4) Llamada fiscal.
            try {
                $result = $client->solicitarCae((int)$c['punto_venta'], (int)$c['cbte_tipo'], $detail);
            } catch (FiscalSinEnvio $error) {
                FiscalRepo::actualizar($this->db,$id,$token,[
                    'estado_fiscal'=>'INCIERTO','respuesta'=>['fase'=>'SIN_ENVIO'],
                    'ultimo_error'=>'No se inició la solicitud del CAE. Se verificará la numeración.',
                ]);
                return true;
            } catch (FiscalTransportException $error) {
                FiscalRepo::actualizar($this->db, $id, $token, [
                    'estado_fiscal' => 'INCIERTO',
                    'ultimo_error' => 'Sin respuesta de ARCA. Resultado fiscal incierto: se conciliará antes de reintentar.',
                    'proximo_intento_en' => null,
                ]);
                FiscalRepo::evento($this->db, $id, 'RESULTADO_INCIERTO', 'EN_PROCESO', 'INCIERTO', ['numero' => $numero], $this->origen, $this->userId);
                return true; // El siguiente paso concilia de inmediato.
            }

            // Punto de falla simulada: ARCA autorizó pero la escritura local falla.
            FiscalContexto::fallaSimulada((string)$c['entorno'], 'FALLA_DB_POST_AUTORIZACION');
            $c['numero'] = $numero;
            $c['fecha_cbte'] = $fecha;
            $c['estado_fiscal'] = 'EN_PROCESO';
            return $this->aplicarResultado($c, $token, $result, $numero);
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    /**
     * Verifica la serie y obtiene el próximo número desde ARCA.
     * @return array{0:WsfeClient,1:int,2:string,3:array}|null
     */
    private function prepararNumero(array $c, string $token): ?array
    {
        $id = (int)$c['id_comprobante'];
        // 1) Ningún comprobante de la serie puede tener resultado incierto.
        foreach (FiscalRepo::serieAbierta($this->db, $c) as $open) {
            if ($open['estado_fiscal'] === 'CONFLICTO') {
                $this->bloquearPorSerie($c, $token, 'La serie fiscal está bloqueada por un conflicto de numeración pendiente de revisión.');
                return null;
            }
            $resolved = $this->reconciliarOtro((int)$open['id_comprobante']);
            if (!$resolved) {
                $this->bloquearPorSerie($c, $token, 'Hay un comprobante anterior con resultado fiscal incierto. Se conciliará antes de continuar.');
                return null;
            }
        }

        // 2) Número: siempre desde ARCA, validado contra la numeración local.
        $client = $this->cliente((string)$c['entorno']);
        $ultimo = $client->ultimoAutorizado((int)$c['punto_venta'], (int)$c['cbte_tipo']);
        $localMax = FiscalRepo::maximoAutorizadoLocal($this->db, $c);
        if ($c['entorno'] !== 'MOCK' && $ultimo > $localMax) {
            $this->bloquearPorSerie($c, $token, 'ARCA registra movimientos externos a esta serie. Conciliar antes de continuar.');
            FiscalRepo::evento($this->db, $id, 'SERIE_INCONSISTENTE', 'PENDIENTE', 'PENDIENTE', ['local' => $localMax, 'arca' => $ultimo], $this->origen, $this->userId);
            return null;
        }
        if ($localMax > $ultimo) {
            $this->bloquearPorSerie($c, $token, 'La numeración local supera a la informada por ARCA. Revisión manual requerida.');
            FiscalRepo::evento($this->db, $id, 'SERIE_INCONSISTENTE', 'PENDIENTE', 'PENDIENTE', ['local' => $localMax, 'arca' => $ultimo], $this->origen, $this->userId);
            return null;
        }
        if ($ultimo >= 99999999) throw new FiscalException('Serie agotada.', 'SERIE_AGOTADA', 409);
        $numero = $ultimo + 1;
        $fecha = date('Y-m-d');
        if ($c['clase'] === 'NOTA_CREDITO') {
            $asoc = json_decode((string)$c['snapshot'], true)['asociado'] ?? [];
            $original = FiscalRepo::comprobante($this->db, (int)$c['id_comprobante_asociado']);
            if (!$original || $original['clase'] !== 'FACTURA' || $original['estado_fiscal'] !== 'AUTORIZADO'
                || (int)$original['numero'] !== (int)($asoc['numero'] ?? 0)
                || (int)$original['punto_venta'] !== (int)($asoc['punto_venta'] ?? 0)
                || (int)$original['cuit_emisor'] !== (int)($asoc['cuit'] ?? 0)
                || (int)($asoc['cbte_tipo'] ?? 0) !== 11 || $original['fecha_cbte'] !== ($asoc['fecha'] ?? '')
                || $original['cae'] !== ($asoc['cae'] ?? null)) {
                throw new FiscalException('La asociación con la factura no coincide.', 'NC_ASOCIACION', 409);
            }
            foreach (['entorno','cuit_emisor','importe_total','doc_nro','doc_tipo','id_socio_receptor','moneda'] as $field) {
                if ($original[$field] !== $c[$field]) throw new FiscalException('La NC difiere de su factura.', 'NC_ASOCIACION', 409);
            }
            if (($asoc['fecha'] ?? '') > $fecha) {
                throw new FiscalException('La Nota de Crédito no puede ser anterior a su factura.', 'NC_FECHA', 409);
            }
        }
        self::validarSnapshot($c, json_decode((string)$c['snapshot'], true, 512, JSON_THROW_ON_ERROR));
        if (FiscalRepo::esInscripcion($c)) {
            $facturaInscripcion = $c['clase'] === 'NOTA_CREDITO' ? $original : $c;
            self::validarInscripcion($this->db, $facturaInscripcion, false);
            if ($c['clase'] === 'NOTA_CREDITO') self::validarVinculoNCInscripcion($this->db,$facturaInscripcion,$c);
        }
        $detail = FiscalPreparacion::detalleSolicitud($c, $numero, $fecha);
        return [$client, $numero, $fecha, $detail];
    }

    private function aplicarResultado(array $c, string $token, array $result, int $numero): bool
    {
        $id = (int)$c['id_comprobante'];
        $estado = $result['estado'];
        if ($estado === 'AUTORIZADO') {
            if ((int)$result['numero'] !== $numero) {
                FiscalRepo::actualizar($this->db, $id, $token, ['estado_fiscal' => 'INCIERTO', 'ultimo_error' => 'ARCA devolvió un número distinto al solicitado.']);
                return true;
            }
            $this->marcarAutorizado($c, $token, (string)$result['cae'], (string)$result['cae_vto'], $result['observaciones'], $result['respuesta'], 'CAE_OBTENIDO');
            return true;
        }
        if ($estado === 'RECHAZADO') {
            $this->marcarRechazado($c, $token, $result);
            return true;
        }
        if ($estado === 'NO_PROCESADO') {
            FiscalRepo::actualizar($this->db, $id, $token, [
                'estado_fiscal' => 'PENDIENTE',
                'numero' => null,
                'errores' => $result['errores'],
                'ultimo_error' => 'ARCA no procesó la solicitud (autenticación). Se reintentará.',
                'proximo_intento_en' => FiscalSql::enSegundos(30),
            ]);
            FiscalRepo::evento($this->db, $id, 'NO_PROCESADO', 'EN_PROCESO', 'PENDIENTE', ['errores' => $result['errores']], $this->origen, $this->userId);
            return false;
        }
        FiscalRepo::actualizar($this->db, $id, $token, [
            'estado_fiscal' => 'INCIERTO',
            'errores' => $result['errores'],
            'ultimo_error' => 'Respuesta fiscal no concluyente. Se conciliará con ARCA.',
        ]);
        FiscalRepo::evento($this->db, $id, 'RESULTADO_INCIERTO', 'EN_PROCESO', 'INCIERTO', ['errores' => $result['errores']], $this->origen, $this->userId);
        return true;
    }

    private function marcarAutorizado(array $c, string $token, string $cae, string $vto, array $obs, array $response, string $event): void
    {
        $id = (int)$c['id_comprobante'];
        FiscalRepo::actualizar($this->db, $id, $token, [
            'estado_fiscal' => 'AUTORIZADO',
            'resultado' => 'A',
            'cae' => $cae,
            'cae_vencimiento' => $vto,
            'observaciones' => $obs,
            'respuesta' => $response,
            'estado_documental' => 'PENDIENTE',
            'ultimo_error' => null,
            'proximo_intento_en' => null,
            'autorizado_en' => FiscalSql::now(),
        ]);
        FiscalRepo::evento($this->db, $id, $event, (string)$c['estado_fiscal'], 'AUTORIZADO', ['numero' => (int)($c['numero'] ?? 0), 'cae' => $cae], $this->origen, $this->userId);
        if ($this->auth !== null) {
            try {
                audit_change($this->db, $this->auth, 'facturacion', 'UPDATE', 'fe_comprobantes', $id, 'Comprobante fiscal autorizado.', null, [
                    'clase' => $c['clase'], 'numero' => (int)($c['numero'] ?? 0), 'cae' => $cae,
                    'receptor' => $c['receptor_nombre'], 'importe' => $c['importe_total'], 'entorno' => $c['entorno'],
                ]);
            } catch (Throwable $error) {
                error_log('[facturacion] auditoría: ' . $error->getMessage());
            }
        }
    }

    private function marcarRechazado(array $c, string $token, array $result): void
    {
        $id = (int)$c['id_comprobante'];
        $messages = array_map(static fn(array $item): string => $item['codigo'] . ': ' . $item['mensaje'], array_merge($result['observaciones'], $result['errores']));
        $this->db->beginTransaction();
        try {
            FiscalRepo::actualizar($this->db, $id, $token, [
                'estado_fiscal' => 'RECHAZADO',
                'resultado' => 'R',
                'numero' => null, // El número no fue consumido por ARCA.
                'observaciones' => $result['observaciones'],
                'errores' => $result['errores'],
                'respuesta' => $result['respuesta'],
                'estado_reversion' => $c['clase'] === 'NOTA_CREDITO' ? 'NO_APLICA' : $c['estado_reversion'],
                'ultimo_error' => mb_substr('ARCA rechazó el comprobante. ' . implode(' | ', $messages), 0, 500),
            ]);
            if ($c['clase'] === 'FACTURA') {
                // El pago queda registrado sin factura: se libera el vínculo activo.
                $this->db->prepare('UPDATE fe_comprobante_lineas SET id_pago = NULL WHERE id_comprobante = ?')->execute([$id]);
            }
            $this->db->prepare("INSERT INTO fe_eventos(id_comprobante,evento,estado_anterior,estado_nuevo,detalle,origen,id_usuario)
                VALUES (?,'RECHAZADO','EN_PROCESO','RECHAZADO',?,?,?)")->execute([$id,FiscalRepo::json([
                    'numero'=>$c['numero'],'observaciones'=>$result['observaciones'],'errores'=>$result['errores']
                ]),$this->origen,$this->userId]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function bloquearPorSerie(array $c, string $token, string $message): void
    {
        FiscalRepo::actualizar($this->db, (int)$c['id_comprobante'], $token, [
            'ultimo_error' => $message,
            'proximo_intento_en' => FiscalSql::enSegundos(60),
        ]);
    }

    /** Concilia otro comprobante de la serie (si nadie lo tiene tomado). */
    private function reconciliarOtro(int $id): bool
    {
        $token = FiscalRepo::reclamar($this->db, $id);
        if ($token === null) return false;
        try {
            $row = FiscalRepo::comprobante($this->db, $id);
            if (!in_array($row['estado_fiscal'], ['EN_PROCESO', 'INCIERTO'], true)) return $row['estado_fiscal'] !== 'CONFLICTO';
            $this->reconciliar($row, $token);
            $after = FiscalRepo::comprobante($this->db, $id);
            return !in_array($after['estado_fiscal'], ['EN_PROCESO', 'INCIERTO', 'CONFLICTO'], true);
        } catch (Throwable $error) {
            error_log('[facturacion] No se pudo conciliar el comprobante ' . $id . ': ' . $error->getMessage());
            return false;
        } finally {
            FiscalRepo::liberar($this->db, $id, $token);
        }
    }

    /**
     * Concilia un resultado incierto consultando ARCA. Nunca asocia un
     * comprobante cuyos datos no coinciden exactamente con la solicitud.
     * @return bool true si el estado cambió
     */
    private function reconciliar(array $c, string $token): bool
    {
        $id = (int)$c['id_comprobante'];
        $numero = $c['numero'] === null ? null : (int)$c['numero'];
        if ($numero === null) {
            FiscalRepo::actualizar($this->db, $id, $token, ['estado_fiscal' => 'CONFLICTO', 'ultimo_error' => 'Falta la reserva de número. Revisar manualmente.']);
            return false;
        }
        $client = $this->cliente((string)$c['entorno']);
        try {
            $found = $client->consultar((int)$c['cbte_tipo'], (int)$c['punto_venta'], $numero);
            if ($found === null) {
                $ultimo = $client->ultimoAutorizado((int)$c['punto_venta'], (int)$c['cbte_tipo']);
                $phase = json_decode((string)$c['respuesta'],true)['fase'] ?? '';
                $sinEnvio = in_array($phase,['RESERVADO','SIN_ENVIO'],true)
                    && $numero === $ultimo + 1 && FiscalRepo::maximoAutorizadoLocal($this->db,$c) === $ultimo;
                if ($ultimo < $numero && !$sinEnvio) {
                    // Una consulta negativa inmediata no prueba que el envío haya finalizado.
                    FiscalRepo::actualizar($this->db, $id, $token, [
                        'estado_fiscal' => 'INCIERTO',
                        'ultimo_error' => 'Sin confirmación. No reenviar. Conciliar con ARCA y revisar la reserva.',
                        'proximo_intento_en' => FiscalSql::enSegundos(300),
                    ]);
                    return false;
                }
                if ($ultimo < $numero) {
                    FiscalRepo::actualizar($this->db, $id, $token, [
                        'estado_fiscal' => 'PENDIENTE',
                        'numero' => null,
                        'ultimo_error' => null,
                        'proximo_intento_en' => null,
                    ]);
                    FiscalRepo::evento($this->db, $id, 'CONCILIADO_NO_EMITIDO', (string)$c['estado_fiscal'], 'PENDIENTE', ['numero' => $numero, 'ultimo_arca' => $ultimo], $this->origen, $this->userId);
                    // No volver a enviar dentro del mismo request que sufrió el corte.
                    return false;
                }
                FiscalRepo::actualizar($this->db, $id, $token, [
                    'estado_fiscal' => 'INCIERTO',
                    'ultimo_error' => 'ARCA no devolvió el comprobante aunque la numeración avanzó. Se reintentará la conciliación.',
                    'proximo_intento_en' => FiscalSql::enSegundos(300),
                ]);
                return false;
            }
        } catch (FiscalTransportException | FiscalException $error) {
            FiscalRepo::actualizar($this->db, $id, $token, [
                'estado_fiscal' => 'INCIERTO',
                'ultimo_error' => 'No se pudo conciliar con ARCA todavía. Se reintentará automáticamente.',
                'proximo_intento_en' => FiscalSql::enSegundos(60),
            ]);
            FiscalRepo::evento($this->db, $id, 'CONCILIACION_FALLIDA', (string)$c['estado_fiscal'], 'INCIERTO', ['error' => mb_substr($error->getMessage(), 0, 200)], $this->origen, $this->userId);
            return false;
        }

        $diferencias = self::diferencias($c, $found);
        if ($diferencias === [] && preg_match('/^\d{14}$/', (string)$found['cae']) && $found['cae_vto'] !== null) {
            $this->marcarAutorizado($c, $token, (string)$found['cae'], (string)$found['cae_vto'], [], ['conciliado' => true], 'CONCILIADO_AUTORIZADO');
            return true;
        }
        FiscalRepo::actualizar($this->db, $id, $token, [
            'estado_fiscal' => 'CONFLICTO',
            'ultimo_error' => 'El número fiscal existe en ARCA con datos distintos. La serie quedó bloqueada para revisión manual.',
        ]);
        FiscalRepo::evento($this->db, $id, 'CONCILIADO_CONFLICTO', (string)$c['estado_fiscal'], 'CONFLICTO', ['numero' => $numero, 'diferencias' => $diferencias], $this->origen, $this->userId);
        return true;
    }

    /** @return string[] campos que no coinciden */
    public static function diferencias(array $c, array $found): array
    {
        $diff = [];
        $expect = [
            'cbte_tipo' => (int)$c['cbte_tipo'],
            'punto_venta' => (int)$c['punto_venta'],
            'doc_tipo' => (int)$c['doc_tipo'],
            'doc_nro' => (int)$c['doc_nro'],
            'fecha' => (string)$c['fecha_cbte'],
            'fch_serv_desde' => (string)$c['fch_serv_desde'],
            'fch_serv_hasta' => (string)$c['fch_serv_hasta'],
        ];
        if (isset($c['numero'])) {
            $expect += [
                'numero' => (int)$c['numero'], 'hasta' => (int)$c['numero'], 'concepto' => (int)$c['concepto'],
                'moneda' => $c['moneda'], 'cotizacion' => 1, 'neto' => $c['importe_total'],
                'condicion_iva_receptor' => (int)$c['condicion_iva_receptor'],
                'vto_pago' => $c['fch_vto_pago'], 'emision_tipo' => 'CAE',
            ];
            if (empty($found['cae_vto']) || $found['cae_vto'] < $c['fecha_cbte'] || empty((int)($found['cae'] ?? 0))) $diff[] = 'autorizacion';
        }
        foreach ($expect as $field => $value) {
            if (($found[$field] ?? null) != $value) $diff[] = $field;
        }
        if (abs((float)$found['importe_total'] - (float)$c['importe_total']) >= 0.005) $diff[] = 'importe_total';
        if (($found['resultado'] ?? '') !== 'A') $diff[] = 'resultado';
        if ($c['clase'] === 'NOTA_CREDITO') {
            $asoc = json_decode((string)$c['snapshot'], true)['asociado'] ?? [];
            $matches = false;
            foreach ($found['asociados'] ?? [] as $item) {
                if ((int)$item['tipo'] === (int)($asoc['cbte_tipo'] ?? 0)
                    && (int)$item['punto_venta'] === (int)($asoc['punto_venta'] ?? 0)
                    && (int)$item['numero'] === (int)($asoc['numero'] ?? 0)) {
                    $matches = true;
                }
            }
            if (!$matches || count($found['asociados'] ?? []) !== 1) $diff[] = 'comprobante_asociado';
        }
        return $diff;
    }

    public static function validarSnapshot(array $c, array $snapshot): void
    {
        $expected = [
            'cbte_tipo' => $snapshot['cbte_tipo'] ?? null, 'entorno' => $snapshot['entorno'] ?? null,
            'cuit_emisor' => $snapshot['emisor']['cuit'] ?? null, 'punto_venta' => $snapshot['emisor']['punto_venta'] ?? null,
            'doc_tipo' => $snapshot['receptor']['doc_tipo'] ?? null, 'doc_nro' => $snapshot['receptor']['doc_nro'] ?? null,
            'id_socio_receptor' => $snapshot['receptor']['id_socio'] ?? null,
            'importe_total' => $snapshot['importe_total'] ?? null, 'fch_serv_desde' => $snapshot['fch_serv_desde'] ?? null,
            'fch_serv_hasta' => $snapshot['fch_serv_hasta'] ?? null,
        ];
        foreach ($expected as $field => $value) {
            if ($value === null || (string)$value !== (string)($c[$field] ?? '')) {
                throw new FiscalException('El documento difiere del comprobante.', 'SNAPSHOT_INVALIDO', 409);
            }
        }
        $sum = 0;
        foreach ($snapshot['lineas'] ?? [] as $line) $sum += (int)round((float)$line['importe'] * 100);
        if ($sum !== (int)round((float)$c['importe_total'] * 100)) throw new FiscalException('Total documental inconsistente.', 'SNAPSHOT_INVALIDO', 409);
    }

    /** Genera el PDF desde el snapshot autorizado y lo almacena (idempotente). */
    private function documentar(array $c, string $token): void
    {
        $id = (int)$c['id_comprobante'];
        try {
            FiscalContexto::fallaSimulada((string)$c['entorno'], 'FALLA_PDF');
            $snapshot = json_decode((string)$c['snapshot'], true);
            if (!is_array($snapshot)) throw new FiscalException('Snapshot fiscal inválido.', 'SNAPSHOT_INVALIDO', 500);
            self::validarSnapshot($c, $snapshot);
            $pdf = FiscalPdf::render($snapshot, [
                'numero' => (int)$c['numero'],
                'fecha' => (string)$c['fecha_cbte'],
                'cae' => (string)$c['cae'],
                'cae_vto' => (string)$c['cae_vencimiento'],
            ]);
            if (!FiscalPdf::isValidPdf($pdf)) throw new FiscalException('El PDF generado no es válido.', 'DOCUMENTO_INVALIDO', 500);
            $sha = hash('sha256', $pdf);
            $key = FiscalStorageKeys::build((string)$c['entorno'], (int)$c['cbte_tipo'], (int)$c['punto_venta'], (int)$c['numero'], (string)$c['fecha_cbte']);
            if ($c['storage_key'] !== null && $c['storage_key'] !== $key) {
                throw new FiscalException('La referencia documental existente no coincide con el comprobante.', 'DOCUMENTO_CONFLICTO', 409);
            }
            if ($c['pdf_sha256'] !== null && !hash_equals($c['pdf_sha256'], $sha)) {
                throw new FiscalException('Cambió el PDF reservado. Revisar el original.', 'DOCUMENTO_CONFLICTO', 409);
            }
            FiscalRepo::actualizar($this->db, $id, $token, ['storage_key' => $key, 'pdf_sha256' => $sha, 'pdf_bytes' => strlen($pdf)]);
            $store = $this->almacenamiento((string)$c['entorno']);
            $store->put($key, $pdf, $sha);
            if (!hash_equals($sha, hash('sha256', $store->get($key)))) {
                throw new FiscalException('El contenido recuperado difiere del original.', 'DOCUMENTO_CONFLICTO', 409);
            }
            FiscalRepo::actualizar($this->db, $id, $token, [
                'estado_documental' => 'DISPONIBLE',
                'storage_key' => $key,
                'pdf_sha256' => $sha,
                'pdf_bytes' => strlen($pdf),
                'ultimo_error' => null,
                'proximo_intento_en' => null,
            ]);
            FiscalRepo::evento($this->db, $id, 'DOCUMENTO_DISPONIBLE', 'AUTORIZADO', 'AUTORIZADO', ['bytes' => strlen($pdf), 'sha256' => $sha], $this->origen, $this->userId);
        } catch (Throwable $error) {
            $message = $error instanceof FiscalException ? $error->getMessage() : 'No se pudo generar o almacenar el PDF.';
            FiscalRepo::actualizar($this->db, $id, $token, [
                'estado_documental' => 'ERROR',
                'ultimo_error' => 'Comprobante autorizado. Documento pendiente: ' . $message,
                'proximo_intento_en' => FiscalSql::enSegundos(120),
            ]);
            FiscalRepo::evento($this->db, $id, 'DOCUMENTO_ERROR', 'AUTORIZADO', 'AUTORIZADO', ['error' => mb_substr($error->getMessage(), 0, 200)], $this->origen, $this->userId);
        }
    }

    /** Valida que la inscripción sigue siendo exactamente el cobro original. */
    public static function validarInscripcion(PDO $db, array $factura, bool $lock): array
    {
        $link = FiscalRepo::vinculoInscripcion($db, (int)$factura['id_comprobante'], $lock);
        $snapshot = json_decode((string)$factura['snapshot'],true,512,JSON_THROW_ON_ERROR);
        if (!FiscalRepo::esInscripcion($factura) || !$link || $link['id_inscripcion'] === null
            || (int)$link['id_inscripcion'] !== (int)$link['id_inscripcion_origen']
            || (int)$link['id_socio'] !== (int)$factura['id_socio_receptor']
            || (string)$link['importe'] !== (string)$factura['importe_total']
            || count($snapshot['lineas'] ?? []) !== 1
            || (int)($snapshot['lineas'][0]['id_inscripcion'] ?? 0) !== (int)$link['id_inscripcion']
            || (string)($snapshot['fecha_pago'] ?? '') !== (string)$link['fecha_pago']
            || (int)($snapshot['id_medio_pago'] ?? 0) !== (int)$link['id_medio_pago']
            || FiscalRepo::lineas($db,(int)$factura['id_comprobante']) !== []) {
            throw new FiscalException('Vínculo fiscal de inscripción inconsistente.', 'REVERSION_INCONSISTENTE', 409);
        }
        $q = $db->prepare("SELECT p.*, s.nombre AS socio, s.dni, mp.nombre AS medio_pago
            FROM pagos_inscripcion p JOIN socios s ON s.id_socio=p.id_socio
            LEFT JOIN medios_pago mp ON mp.id_medio_pago=p.id_medio_pago
            WHERE p.id_inscripcion=? AND p.id_socio=? AND p.monto=? AND p.fecha_pago=?
            AND p.id_medio_pago=? AND p.estado='PAGADO'" . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$link['id_inscripcion'],$link['id_socio'],$link['importe'],$link['fecha_pago'],$link['id_medio_pago']]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new FiscalException('El cobro de inscripción original no está disponible.', 'REVERSION_INCONSISTENTE',409);
        // No se puede revertir el histórico económico de socios eliminados.
        if ($lock) {
            $q = $db->prepare('SELECT 1 FROM socios_eliminados WHERE id_socio=?');
            $q->execute([$p['id_socio']]);
            if ($q->fetchColumn()) throw new FiscalException('Inscripción histórica protegida.', 'MOVIMIENTO_HISTORICO_PROTEGIDO',409);
        }
        return $p;
    }

    private static function validarVinculoNCInscripcion(PDO $db,array $factura,array $nc): void
    {
        $f = FiscalRepo::vinculoInscripcion($db,(int)$factura['id_comprobante']);
        $n = FiscalRepo::vinculoInscripcion($db,(int)$nc['id_comprobante']);
        if (!$f || !$n || $n['id_inscripcion'] !== null || !FiscalRepo::esInscripcion($nc)) {
            throw new FiscalException('La nota de crédito no conserva el vínculo de inscripción.', 'NC_ASOCIACION',409);
        }
        foreach (['id_inscripcion_origen','id_socio','importe','fecha_pago','id_medio_pago'] as $field) {
            if ((string)$f[$field] !== (string)$n[$field]) throw new FiscalException('Vínculo de nota de crédito inconsistente.', 'NC_ASOCIACION',409);
        }
    }

    public static function validarPagos(PDO $db, array $factura, array $lines): void
    {
        $query = $db->prepare("SELECT id_pago FROM pagos WHERE id_pago = ? AND id_socio = ?
            AND anio_aplicado = ? AND id_periodo = ? AND monto = ? AND estado = 'PAGADO' FOR UPDATE");
        $total = 0;
        foreach ($lines as $line) {
            $query->execute([$line['id_pago'], $line['id_socio'], $line['anio'], $line['id_periodo'], $line['importe']]);
            if (!$query->fetchColumn() || (int)$line['id_pago'] !== (int)$line['id_pago_origen']
                || (int)$line['id_socio'] !== (int)$factura['id_socio_receptor']) {
                throw new FiscalException('Pago ausente o distinto del original.', 'REVERSION_INCONSISTENTE', 409);
            }
            $total += (int)round((float)$line['importe'] * 100);
        }
        if (!$lines || $total !== (int)round((float)$factura['importe_total'] * 100)) {
            throw new FiscalException('El total de pagos difiere de la factura.', 'REVERSION_INCONSISTENTE', 409);
        }
    }

    /**
     * Reversión económica posterior a la NC autorizada. Elimina los pagos con
     * la misma semántica del flujo existente (eliminarPagoDatos), conservando
     * el vínculo histórico en fe_comprobante_lineas.id_pago_origen.
     */
    private function completarReversion(array $nc, string $token): bool
    {
        $id = (int)$nc['id_comprobante'];
        $facturaId = (int)$nc['id_comprobante_asociado'];
        $deleted = [];
        $deletedInscripcion = null;
        try {
            FiscalContexto::fallaSimulada((string)$nc['entorno'], 'FALLA_REVERSION');
            $this->db->beginTransaction();
            $current = FiscalRepo::comprobante($this->db, $id, true);
            $factura = FiscalRepo::comprobante($this->db, $facturaId, true);
            if ($current['bloqueo_token'] !== $token || $current['estado_reversion'] !== 'PENDIENTE'
                || $current['estado_fiscal'] !== 'AUTORIZADO' || $factura['estado_fiscal'] !== 'AUTORIZADO'
                || $current['importe_total'] !== $factura['importe_total'] || $current['entorno'] !== $factura['entorno']
                || $current['cuit_emisor'] !== $factura['cuit_emisor'] || $current['doc_nro'] !== $factura['doc_nro']
                || FiscalRepo::esInscripcion($factura) !== FiscalRepo::esInscripcion($current)) {
                throw new FiscalException('Reversión incompatible.', 'REVERSION_INCONSISTENTE', 409);
            }
            if (FiscalRepo::esInscripcion($factura)) {
                self::validarVinculoNCInscripcion($this->db,$factura,$current);
                $p = self::validarInscripcion($this->db,$factura,true);
                $unlink = $this->db->prepare('UPDATE fe_inscripcion_vinculos SET id_inscripcion=NULL WHERE id_comprobante=? AND id_inscripcion=?');
                $unlink->execute([$facturaId,$p['id_inscripcion']]);
                if ($unlink->rowCount() !== 1) throw new RuntimeException('Vínculo de inscripción no liberado.');
                $delete = $this->db->prepare('DELETE FROM pagos_inscripcion WHERE id_inscripcion=?');
                $delete->execute([$p['id_inscripcion']]);
                if ($delete->rowCount() !== 1) throw new RuntimeException('Reversión de inscripción incompleta.');
                $deletedInscripcion = $p;
            } else {
            $lines = FiscalRepo::lineas($this->db, $facturaId, true);
            self::validarPagos($this->db, $factura, $lines);
            $select = $this->db->prepare(
                'SELECT p.*, s.nombre AS socio, s.dni, c.nombre AS categoria,
                        pe.nombre AS periodo, pe.meses AS periodo_meses, mp.nombre AS medio_pago
                 FROM pagos p
                 INNER JOIN socios s ON s.id_socio = p.id_socio
                 INNER JOIN categoria c ON c.id_categoria = s.id_categoria
                 INNER JOIN periodo pe ON pe.id_periodo = p.id_periodo
                 LEFT JOIN medios_pago mp ON mp.id_medio_pago = p.id_medio_pago
                 WHERE p.id_pago = ? FOR UPDATE'
            );
            $unlink = $this->db->prepare('UPDATE fe_comprobante_lineas SET id_pago = NULL WHERE id_linea = ?');
            $delete = $this->db->prepare('DELETE FROM pagos WHERE id_pago = ?');
            foreach ($lines as $line) {

                $select->execute([(int)$line['id_pago']]);
                $payment = $select->fetch(PDO::FETCH_ASSOC);
                if (!$payment) throw new RuntimeException('Falta el pago vinculado.');
                $unlink->execute([(int)$line['id_linea']]);
                if ($payment) {
                    $delete->execute([(int)$payment['id_pago']]);
                    if ($delete->rowCount() !== 1 || $unlink->rowCount() !== 1) throw new RuntimeException('Reversión incompleta.');
                    $deleted[] = $payment;
                }
            }
            }
            $this->db->prepare(
                "UPDATE fe_comprobantes SET estado_reversion = 'COMPLETADA' WHERE id_comprobante = ? AND bloqueo_token = ?"
            )->execute([$id, $token]);
            $this->db->commit();
            unset($factura);
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            FiscalRepo::actualizar($this->db, $id, $token, [
                'ultimo_error' => 'Nota de Crédito autorizada. La reversión del pago quedó pendiente y se completará automáticamente.',
                'proximo_intento_en' => FiscalSql::enSegundos(60),
            ]);
            FiscalRepo::evento($this->db, $id, 'REVERSION_PENDIENTE', 'AUTORIZADO', 'AUTORIZADO', ['error' => mb_substr($error->getMessage(), 0, 200)], $this->origen, $this->userId);
            return false;
        }

        FiscalRepo::evento($this->db, $id, 'REVERSION_COMPLETADA', 'AUTORIZADO', 'AUTORIZADO', [
            'factura' => $facturaId, 'pagos' => array_map(static fn(array $p): int => (int)$p['id_pago'], $deleted),
            'id_inscripcion' => $deletedInscripcion['id_inscripcion'] ?? null,
        ], $this->origen, $this->userId);
        $auth = $this->auth ?? ['id_usuario' => $this->userId];
        if ($deletedInscripcion) {
            try {
                audit_change($this->db,$auth,'cuotas','ELIMINAR','pagos_inscripcion',(int)$deletedInscripcion['id_inscripcion'],
                    'Inscripción revertida mediante Nota de Crédito C.',
                    $deletedInscripcion + ['nota_credito'=>$id,'factura'=>$facturaId,'motivo'=>$nc['motivo']],null);
            } catch (Throwable $error) { error_log('[facturacion] auditoría inscripción: '.$error->getMessage()); }
        }
        foreach ($deleted as $payment) {
            try {
                audit_change($this->db, $auth, 'cuotas', 'ELIMINAR', 'pagos', (int)$payment['id_pago'], 'Pago revertido mediante Nota de Crédito C.', [
                    'id_pago' => (int)$payment['id_pago'],
                    'id_socio' => (int)$payment['id_socio'],
                    'denominacion' => (string)$payment['socio'],
                    'documento' => $payment['dni'],
                    'categoria' => (string)$payment['categoria'],
                    'anio' => (int)$payment['anio_aplicado'],
                    'id_periodo' => (int)$payment['id_periodo'],
                    'periodo' => (string)$payment['periodo'] . ' ' . (int)$payment['anio_aplicado'],
                    'fecha_pago' => (string)$payment['fecha_pago'],
                    'estado' => (string)$payment['estado'],
                    'monto' => number_format((float)$payment['monto'], 2, '.', ''),
                    'tipo_pago' => $payment['tipo_pago'],
                    'medio_pago' => $payment['medio_pago'],
                    'nota_credito' => $id,
                    'factura' => $facturaId,
                    'motivo' => $nc['motivo'],
                ], null);
            } catch (Throwable $error) {
                error_log('[facturacion] No se pudo auditar la reversión del pago ' . (int)$payment['id_pago'] . ': ' . $error->getMessage());
            }
        }
        return true;
    }
}
