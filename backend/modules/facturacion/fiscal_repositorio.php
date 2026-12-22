<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_contexto.php';

/** Acceso a datos fiscales. Todas las consultas son preparadas. */
final class FiscalRepo
{
    public const DURACION_BLOQUEO = 240;

    private static array $tablas = [];

    public static function tablasDisponibles(PDO $db): bool
    {
        $key = spl_object_id($db);
        if (array_key_exists($key, self::$tablas)) return self::$tablas[$key];
        try {
            $db->query('SELECT id_comprobante, estado_fiscal, nc_activa_para FROM fe_comprobantes LIMIT 0');
            $db->query('SELECT id_linea, id_pago, id_pago_origen FROM fe_comprobante_lineas LIMIT 0');
            $db->query('SELECT id_operacion FROM fe_operaciones LIMIT 0');
            $db->query('SELECT id_evento FROM fe_eventos LIMIT 0');
            return self::$tablas[$key] = true;
        } catch (Throwable) {
            return self::$tablas[$key] = false;
        }
    }

    public static function requerirTablas(PDO $db): void
    {
        if (!self::tablasDisponibles($db)) {
            throw new FiscalException(
                'La base de datos todavía no tiene las tablas de facturación. Ejecutá las migraciones antes de facturar.',
                'FACTURACION_SIN_MIGRACION',
                503
            );
        }
    }

    /** Migración independiente: las cuotas siguen funcionando sin ella. */
    public static function inscripcionesDisponibles(PDO $db): bool
    {
        try {
            $db->query('SELECT id_inscripcion, id_inscripcion_origen FROM fe_inscripcion_vinculos LIMIT 0');
            return true;
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1146) throw $e;
            return false;
        }
    }

    public static function requerirInscripciones(PDO $db): void
    {
        self::requerirTablas($db);
        if (!self::inscripcionesDisponibles($db)) {
            throw new FiscalException('Falta aplicar la migración fiscal de inscripciones.', 'FACTURACION_SIN_MIGRACION', 503);
        }
    }

    public static function esInscripcion(array $c): bool
    {
        $snapshot = json_decode((string)($c['snapshot'] ?? ''), true);
        return ($snapshot['origen_pago'] ?? '') === 'INSCRIPCION';
    }

    public static function vinculoInscripcion(PDO $db, int $id, bool $lock = false): ?array
    {
        self::requerirInscripciones($db);
        $q = $db->prepare('SELECT * FROM fe_inscripcion_vinculos WHERE id_comprobante = ?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function inscripcionActiva(PDO $db, int $id, bool $lock = false): ?array
    {
        if (!self::inscripcionesDisponibles($db)) return null;
        $q = $db->prepare('SELECT c.* FROM fe_inscripcion_vinculos v
            JOIN fe_comprobantes c ON c.id_comprobante = v.id_comprobante
            WHERE v.id_inscripcion = ?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function crearVinculoInscripcion(PDO $db, int $doc, array $r, bool $activo): void
    {
        $original = (int)($r['id_inscripcion_origen'] ?? $r['id_inscripcion']);
        $db->prepare('INSERT INTO fe_inscripcion_vinculos
            (id_comprobante,id_inscripcion,id_inscripcion_origen,id_socio,importe,fecha_pago,id_medio_pago)
            VALUES (?,?,?,?,?,?,?)')->execute([
                $doc, $activo ? $original : null, $original, (int)$r['id_socio'],
                $r['importe'] ?? $r['monto'], $r['fecha_pago'], (int)$r['id_medio_pago'],
            ]);
    }

    public static function json(mixed $value): ?string
    {
        if ($value === null) return null;
        $json = json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
        );
        return $json === false ? null : $json;
    }

    public static function operacionPorClave(PDO $db, string $key): ?array
    {
        $statement = $db->prepare('SELECT * FROM fe_operaciones WHERE idempotency_key = ? LIMIT 1');
        $statement->execute([$key]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function crearOperacion(PDO $db, string $tipo, string $key, string $hash, string $entorno, ?int $userId): int
    {
        $statement = $db->prepare(
            'INSERT INTO fe_operaciones (tipo, idempotency_key, hash_solicitud, entorno, id_usuario) VALUES (?, ?, ?, ?, ?)'
        );
        $statement->execute([$tipo, $key, $hash, $entorno, $userId]);
        return (int)$db->lastInsertId();
    }

    public static function guardarRespuestaOperacion(PDO $db, int $operationId, array $response): void
    {
        $db->prepare('UPDATE fe_operaciones SET respuesta = ? WHERE id_operacion = ?')
            ->execute([self::json($response), $operationId]);
    }

    public static function crearComprobante(PDO $db, array $data): int
    {
        $columns = [
            'id_operacion', 'clase', 'cbte_tipo', 'entorno', 'cuit_emisor', 'punto_venta', 'concepto',
            'fch_serv_desde', 'fch_serv_hasta', 'doc_tipo', 'doc_nro', 'condicion_iva_receptor',
            'id_socio_receptor', 'receptor_nombre', 'importe_total', 'moneda', 'snapshot',
            'id_comprobante_asociado', 'motivo', 'estado_reversion', 'id_usuario',
        ];
        $values = [];
        foreach ($columns as $column) {
            $value = $data[$column] ?? null;
            if ($column === 'snapshot') $value = self::json($value);
            $values[] = $value;
        }
        $statement = $db->prepare(
            'INSERT INTO fe_comprobantes (' . implode(', ', $columns) . ', estado_fiscal, estado_documental)
             VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ", 'PENDIENTE', 'NO_APLICA')"
        );
        $statement->execute($values);
        return (int)$db->lastInsertId();
    }

    public static function crearLinea(PDO $db, int $comprobanteId, int $orden, array $line, bool $vinculoActivo): void
    {
        $statement = $db->prepare(
            'INSERT INTO fe_comprobante_lineas
             (id_comprobante, orden, id_pago, id_pago_origen, id_socio, anio, id_periodo, descripcion,
              monto_base, porcentaje_descuento, importe)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $comprobanteId,
            $orden,
            $vinculoActivo ? (int)$line['id_pago'] : null,
            (int)$line['id_pago'],
            (int)$line['id_socio'],
            (int)$line['anio'],
            (int)$line['id_periodo'],
            mb_substr((string)$line['descripcion'], 0, 255),
            $line['monto_base'],
            $line['porcentaje_descuento'],
            $line['importe'],
        ]);
    }

    public static function comprobante(PDO $db, int $id, bool $forUpdate = false): ?array
    {
        $statement = $db->prepare('SELECT * FROM fe_comprobantes WHERE id_comprobante = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<int,array<string,mixed>> */
    public static function comprobantesOperacion(PDO $db, int $operationId): array
    {
        $statement = $db->prepare('SELECT * FROM fe_comprobantes WHERE id_operacion = ? ORDER BY id_comprobante ASC');
        $statement->execute([$operationId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int,array<string,mixed>> */
    public static function lineas(PDO $db, int $comprobanteId, bool $forUpdate = false): array
    {
        $statement = $db->prepare(
            'SELECT * FROM fe_comprobante_lineas WHERE id_comprobante = ? ORDER BY orden ASC' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute([$comprobanteId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Toma el comprobante con un "lease" persistente. Devuelve el token o null si otro proceso lo tiene. */
    public static function reclamar(PDO $db, int $id): ?string
    {
        $token = bin2hex(random_bytes(16));
        $statement = $db->prepare(
            'UPDATE fe_comprobantes
             SET bloqueo_token = ?, bloqueado_hasta = DATE_ADD(NOW(), INTERVAL ' . self::DURACION_BLOQUEO . ' SECOND)
             WHERE id_comprobante = ? AND (bloqueado_hasta IS NULL OR bloqueado_hasta < NOW())'
        );
        $statement->execute([$token, $id]);
        return $statement->rowCount() === 1 ? $token : null;
    }

    public static function liberar(PDO $db, int $id, string $token): void
    {
        $db->prepare(
            'UPDATE fe_comprobantes SET bloqueo_token = NULL, bloqueado_hasta = NULL
             WHERE id_comprobante = ? AND bloqueo_token = ?'
        )->execute([$id, $token]);
    }

    /** Actualiza sólo si el proceso conserva el lease. */
    public static function actualizar(PDO $db, int $id, string $token, array $fields): void
    {
        $allowed = [
            'numero', 'fecha_cbte', 'fch_vto_pago', 'estado_fiscal', 'resultado', 'cae', 'cae_vencimiento',
            'observaciones', 'errores', 'solicitud', 'respuesta', 'estado_documental', 'storage_key',
            'pdf_sha256', 'pdf_bytes', 'estado_reversion', 'ultimo_error', 'proximo_intento_en', 'autorizado_en',
        ];
        $sets = [];
        $values = [];
        foreach ($fields as $column => $value) {
            if (!in_array($column, $allowed, true)) throw new LogicException("Columna fiscal no actualizable: {$column}");
            if ($value instanceof FiscalSql) {
                $sets[] = "`{$column}` = {$value->sql}";
                continue;
            }
            if (in_array($column, ['observaciones', 'errores', 'solicitud', 'respuesta'], true) && is_array($value)) {
                $value = self::json($value);
            }
            if ($column === 'ultimo_error' && is_string($value)) $value = mb_substr($value, 0, 500);
            $sets[] = "`{$column}` = ?";
            $values[] = $value;
        }
        if ($sets === []) return;
        $values[] = $id;
        $values[] = $token;
        $statement = $db->prepare(
            'UPDATE fe_comprobantes SET ' . implode(', ', $sets) . ' WHERE id_comprobante = ? AND bloqueo_token = ?'
        );
        $statement->execute($values);
        if ($statement->rowCount() !== 1) {
            // Puede ser 0 si los valores no cambiaron; se verifica la propiedad del lease.
            $check = $db->prepare('SELECT 1 FROM fe_comprobantes WHERE id_comprobante = ? AND bloqueo_token = ?');
            $check->execute([$id, $token]);
            if (!$check->fetchColumn()) {
                throw new FiscalException('Se perdió el control del comprobante durante el procesamiento.', 'FISCAL_LEASE_PERDIDO', 409);
            }
        }
    }

    public static function incrementarIntentos(PDO $db, int $id, string $token): void
    {
        $db->prepare('UPDATE fe_comprobantes SET intentos = intentos + 1 WHERE id_comprobante = ? AND bloqueo_token = ?')
            ->execute([$id, $token]);
    }

    public static function evento(
        PDO $db,
        ?int $comprobanteId,
        string $evento,
        ?string $antes,
        ?string $despues,
        array $detalle = [],
        string $origen = 'WEB',
        ?int $userId = null
    ): void {
        try {
            $db->prepare(
                'INSERT INTO fe_eventos (id_comprobante, evento, estado_anterior, estado_nuevo, detalle, origen, id_usuario)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $comprobanteId,
                mb_substr($evento, 0, 40),
                $antes,
                $despues,
                self::json($detalle),
                $origen === 'CLI' ? 'CLI' : 'WEB',
                $userId,
            ]);
        } catch (Throwable $error) {
            // La bitácora nunca interrumpe la operación fiscal; queda en el log del servidor.
            error_log('[facturacion] No se pudo registrar el evento ' . $evento . ': ' . $error->getMessage());
        }
    }

    /** Comprobantes de la misma serie con resultado no definitivo. */
    public static function serieAbierta(PDO $db, array $c): array
    {
        $statement = $db->prepare(
            "SELECT id_comprobante, estado_fiscal, numero, bloqueado_hasta
             FROM fe_comprobantes
             WHERE entorno = ? AND cuit_emisor = ? AND punto_venta = ? AND cbte_tipo = ?
               AND estado_fiscal IN ('EN_PROCESO','INCIERTO','CONFLICTO')
               AND id_comprobante <> ?
             ORDER BY id_comprobante ASC"
        );
        $statement->execute([$c['entorno'], $c['cuit_emisor'], $c['punto_venta'], $c['cbte_tipo'], $c['id_comprobante']]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function maximoAutorizadoLocal(PDO $db, array $c): int
    {
        $statement = $db->prepare(
            "SELECT COALESCE(MAX(numero), 0) FROM fe_comprobantes
             WHERE entorno = ? AND cuit_emisor = ? AND punto_venta = ? AND cbte_tipo = ? AND estado_fiscal = 'AUTORIZADO'"
        );
        $statement->execute([$c['entorno'], $c['cuit_emisor'], $c['punto_venta'], $c['cbte_tipo']]);
        return (int)$statement->fetchColumn();
    }

    /** @return int[] */
    public static function pendientesRecuperacion(PDO $db, int $limit, ?string $soloEntorno = null): array
    {
        $sql = "SELECT id_comprobante FROM fe_comprobantes
                WHERE (bloqueado_hasta IS NULL OR bloqueado_hasta < NOW())
                  AND (proximo_intento_en IS NULL OR proximo_intento_en <= NOW())
                  AND (
                       estado_fiscal IN ('PENDIENTE','EN_PROCESO','INCIERTO')
                    OR (estado_fiscal = 'AUTORIZADO' AND estado_reversion = 'PENDIENTE')
                    OR (estado_fiscal = 'AUTORIZADO' AND estado_documental IN ('PENDIENTE','ERROR'))
                  )";
        $params = [];
        if ($soloEntorno !== null) {
            $sql .= ' AND entorno = ?';
            $params[] = $soloEntorno;
        }
        $sql .= " ORDER BY CASE WHEN estado_fiscal = 'PENDIENTE' THEN 1 ELSE 0 END, id_comprobante ASC LIMIT " . max(1, min(500, $limit));
        $statement = $db->prepare($sql);
        $statement->execute($params);
        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function lineaActivaPorPago(PDO $db, int $paymentId, bool $forUpdate = false): ?array
    {
        $statement = $db->prepare(
            'SELECT l.*, c.estado_fiscal, c.entorno, c.clase, c.id_comprobante AS comprobante
             FROM fe_comprobante_lineas l
             INNER JOIN fe_comprobantes c ON c.id_comprobante = l.id_comprobante
             WHERE l.id_pago = ? LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $statement->execute([$paymentId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function notaCreditoVigente(PDO $db, int $facturaId): ?array
    {
        $statement = $db->prepare('SELECT * FROM fe_comprobantes WHERE nc_activa_para = ? LIMIT 1');
        $statement->execute([$facturaId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

/** Expresión SQL literal controlada por el backend (por ejemplo NOW()). */
final class FiscalSql
{
    public function __construct(public readonly string $sql)
    {
        if (!preg_match('/^(NULL|NOW\(\)|DATE_ADD\(NOW\(\), INTERVAL \d{1,5} SECOND\))$/', $sql)) {
            throw new LogicException('Expresión SQL fiscal no permitida.');
        }
    }

    public static function now(): self { return new self('NOW()'); }
    public static function enSegundos(int $seconds): self { return new self('DATE_ADD(NOW(), INTERVAL ' . max(1, $seconds) . ' SECOND)'); }
}
