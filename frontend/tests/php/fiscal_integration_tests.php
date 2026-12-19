<?php
declare(strict_types=1);

/**
 * Pruebas de integración con base de datos en el entorno MOCK.
 * Requieren una base LOCAL de desarrollo con las migraciones aplicadas.
 * Sólo crean socios "PW EEE SOCIO PHP ..." y comprobantes MOCK, y los limpian al final.
 */

/**
 * Un hijo de pcntl_fork hereda el socket MySQL del padre: si termina con exit()
 * los destructores cierran esa conexión compartida. Se termina sin destructores.
 */
function itchild_exit(): never
{
    if (function_exists('posix_kill')) posix_kill(getmypid(), SIGKILL);
    exit(0);
}

function itdb(): PDO
{
    return app_db();
}

function itfresh(): PDO
{
    return pdo_connection(
        (string)env_value('DB_HOST', 'localhost'),
        (int)env_value('DB_PORT', '3306'),
        (string)env_value('DB_NAME', ''),
        (string)env_value('DB_USER', ''),
        (string)env_value('DB_PASS', '')
    );
}

final class IT
{
    public static array $socios = [];
    public static int $seq = 0;

    public static function auth(?PDO $db = null): array
    {
        return ['db' => $db ?? itdb(), 'id_usuario' => null, 'usuario' => 'pw_e2e_php_suite', 'rol' => 'admin'];
    }

    public static function socio(string $label, ?string $dni = 'auto'): int
    {
        $db = itdb();
        self::$seq++;
        if ($dni === 'auto') $dni = (string)(90000000 + (getmypid() % 1000) * 1000 + self::$seq);
        $db->prepare(
            "INSERT INTO socios (nombre, id_cobrador, id_categoria, domicilio, numero, localidad, dni, fecha_ingreso, vigente, id_estado)
             VALUES (?, 1, 1, 'CALLE PHP', '10', 'SAN FRANCISCO', ?, '2026-01-01', 1, 2)"
        )->execute(['PW EEE SOCIO PHP ' . $label . ' ' . self::$seq, $dni]);
        $id = (int)$db->lastInsertId();
        self::$socios[] = $id;
        return $id;
    }

    /** Inserta pagos y devuelve líneas con el formato de CuotasRegistros::guardarObjetivos. */
    public static function pagos(PDO $db, int $socio, array $periods, float $amount = 6000.0, ?float $discount = null, int $year = 2026): array
    {
        $names = [1 => ['PERÍODO 1 Y 2', 'ENERO - FEBRERO'], 2 => ['PERÍODO 3 Y 4', 'MARZO - ABRIL'], 3 => ['PERÍODO 5 Y 6', 'MAYO - JUNIO'],
            4 => ['PERÍODO 7 Y 8', 'JULIO - AGOSTO'], 5 => ['PERÍODO 9 Y 10', 'SEPTIEMBRE - OCTUBRE'], 6 => ['PERÍODO 11 Y 12', 'NOVIEMBRE - DICIEMBRE'], 7 => ['CONTADO ANUAL', 'TODO EL AÑO']];
        $lines = [];
        foreach ($periods as $period) {
            $final = $discount ? round($amount * (1 - $discount / 100), 2) : $amount;
            $db->prepare(
                "INSERT INTO pagos (id_socio, id_periodo, anio_aplicado, fecha_pago, estado, monto, id_medio_pago, tipo_pago, porcentaje_descuento_familiar)
                 VALUES (?, ?, ?, ?, 'PAGADO', ?, 2, ?, ?)"
            )->execute([$socio, $period, $year, date('Y-m-d'), number_format($final, 2, '.', ''), $discount ? 'DESCUENTO_FAMILIAR' : 'NORMAL', $discount ? number_format($discount, 2, '.', '') : null]);
            $id = (int)$db->lastInsertId();
            $lines[] = [
                'id_pago' => $id, 'id_socio' => $socio, 'anio' => $year, 'id_periodo' => $period,
                'periodo' => $names[$period][0] . ' ' . $year, 'periodo_meses' => $names[$period][1],
                'monto_base' => number_format($amount, 2, '.', ''), 'tipo_pago' => $discount ? 'DESCUENTO_FAMILIAR' : 'NORMAL',
                'porcentaje_descuento_familiar_pago' => $discount ? number_format($discount, 2, '.', '') : null,
                'monto' => number_format($final, 2, '.', ''), 'medio_pago' => 'EFECTIVO', 'fecha_pago' => date('Y-m-d'), 'estado' => 'PAGADO',
                'socio' => 'socio ' . $socio,
            ];
        }
        return $lines;
    }

    /** Operación de cobro facturada (pagos + intención fiscal en una transacción). */
    public static function cobro(array $plan, ?PDO $db = null): array
    {
        $db ??= itdb();
        return transaction($db, static function () use ($db, $plan): array {
            $lines = [];
            foreach ($plan as [$socio, $periods, $amount, $discount]) {
                $lines = array_merge($lines, self::pagos($db, $socio, $periods, $amount ?? 6000.0, $discount ?? null));
            }
            $op = FiscalRepo::crearOperacion($db, 'COBRO', bin2hex(random_bytes(16)), str_repeat('0', 64), 'MOCK', null);
            $ids = FiscalPreparacion::prepararCobro($db, $op, 'MOCK', $lines, null);
            return ['operacion' => $op, 'ids' => $ids, 'lines' => $lines];
        });
    }

    public static function service(?PDO $db = null): FiscalServicio
    {
        return new FiscalServicio($db ?? itdb(), 'CLI', null, null);
    }

    public static function process(int $id, ?PDO $db = null): array
    {
        self::service($db)->procesar($id, microtime(true) + 30);
        return FiscalRepo::comprobante($db ?? itdb(), $id);
    }

    public static function mockCount(): int
    {
        return (int)itdb()->query('SELECT COUNT(*) FROM fe_mock_arca')->fetchColumn();
    }

    public static function realFingerprint(): string
    {
        $placeholders = self::$socios === [] ? '0' : implode(',', array_map('intval', self::$socios));
        $db = itdb();
        $pagos = $db->query("SELECT COUNT(*), COALESCE(SUM(monto),0), COALESCE(MAX(id_pago),0) FROM pagos WHERE id_socio NOT IN ({$placeholders}) AND id_socio NOT IN (SELECT id_socio FROM socios WHERE nombre LIKE 'PW %')")->fetch(PDO::FETCH_NUM);
        $real = $db->query("SELECT COUNT(*) FROM fe_comprobantes WHERE entorno <> 'MOCK'")->fetchColumn();
        $contable = $db->query('SELECT COUNT(*), COALESCE(SUM(importe),0) FROM contable_ingresos')->fetch(PDO::FETCH_NUM);
        return json_encode([$pagos, $real, $contable]);
    }

    public static function cleanup(): void
    {
        $db = itdb();
        $db->exec("DELETE e FROM fe_eventos e INNER JOIN fe_comprobantes c ON c.id_comprobante = e.id_comprobante WHERE c.entorno = 'MOCK'");
        $db->exec("DELETE l FROM fe_comprobante_lineas l INNER JOIN fe_comprobantes c ON c.id_comprobante = l.id_comprobante WHERE c.entorno = 'MOCK'");
        $db->exec("DELETE FROM fe_comprobantes WHERE entorno = 'MOCK' AND id_comprobante_asociado IS NOT NULL");
        $db->exec("DELETE FROM fe_comprobantes WHERE entorno = 'MOCK'");
        $db->exec("DELETE FROM fe_operaciones WHERE entorno = 'MOCK'");
        $db->exec('DELETE FROM fe_mock_arca');
        if (self::$socios !== []) {
            $ids = implode(',', array_map('intval', self::$socios));
            $db->exec("DELETE FROM auditoria WHERE (tabla = 'pagos' AND id_registro IN (SELECT id_pago FROM pagos WHERE id_socio IN ({$ids}))) OR (tabla IN ('fe_comprobantes','fe_operaciones') AND id_usuario IS NULL)");
            $db->exec("DELETE FROM pagos WHERE id_socio IN ({$ids})");
            $db->exec("DELETE FROM socios WHERE id_socio IN ({$ids})");
        }
        LocalMockStorage::purgeAll();
    }
}

T::group('Integración MOCK (base de datos local)');
FiscalRepo::requerirTablas(itdb());
if (!in_array(env_value('DB_HOST'), ['localhost','127.0.0.1','::1'], true)
    || !preg_match('/^rh_test_[a-z0-9_]+$/D', (string)env_value('DB_NAME'))
    || getenv('RH_TEST_ISOLATED') !== '1') throw new RuntimeException('Se requiere una base local desechable rh_test_* exclusiva.');
foreach (['fe_operaciones','fe_comprobantes','fe_mock_arca','auditoria','pagos','socios'] as $table) {
    if (itdb()->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) throw new RuntimeException("La tabla $table debe estar vacía.");
}
$fingerprintBefore = IT::realFingerprint();

T::run('1/4. Pago de varios meses: una sola Factura C autorizada, PDF y vínculos', function () {
    $socio = IT::socio('VARIOS');
    $op = IT::cobro([[$socio, [1, 2, 3], 6000.0, null]]);
    T::eq(1, count($op['ids']), 'Una factura por operación y socio');
    $c = IT::process($op['ids'][0]);
    T::eq('AUTORIZADO', $c['estado_fiscal']);
    T::eq('DISPONIBLE', $c['estado_documental']);
    T::eq('18000.00', $c['importe_total']);
    T::eq('2026-01-01', $c['fch_serv_desde']);
    T::eq('2026-06-30', $c['fch_serv_hasta']);
    T::true(preg_match('/^\d{14}$/', (string)$c['cae']) === 1);
    $lines = FiscalRepo::lineas(itdb(), (int)$c['id_comprobante']);
    T::eq(3, count($lines));
    foreach ($lines as $line) T::eq($line['id_pago'], $line['id_pago_origen']);
    $pdf = (new LocalMockStorage())->get((string)$c['storage_key']);
    T::eq($c['pdf_sha256'], hash('sha256', $pdf));
    T::true(FiscalPdf::isValidPdf($pdf));
});

T::run('5. Pago familiar / varios socios: una factura por socio receptor', function () {
    $a = IT::socio('FAM A');
    $b = IT::socio('FAM B');
    $op = IT::cobro([[$a, [4], 6000.0, 10.0], [$b, [4], 6000.0, 10.0]]);
    T::eq(2, count($op['ids']));
    foreach ($op['ids'] as $id) {
        $c = IT::process($id);
        T::eq('AUTORIZADO', $c['estado_fiscal']);
        T::eq('5400.00', $c['importe_total'], 'Importe con descuento familiar real');
    }
    $numbers = itdb()->query('SELECT numero FROM fe_comprobantes WHERE id_comprobante IN (' . implode(',', $op['ids']) . ') ORDER BY numero')->fetchAll(PDO::FETCH_COLUMN);
    T::eq(1, (int)$numbers[1] - (int)$numbers[0], 'Numeración correlativa');
});

T::run('6. Descuento: el snapshot conserva base, porcentaje e importe cobrado', function () {
    $socio = IT::socio('DESC');
    $op = IT::cobro([[$socio, [5], 6000.0, 5.0]]);
    $c = FiscalRepo::comprobante(itdb(), $op['ids'][0]);
    $s = json_decode((string)$c['snapshot'], true);
    T::eq('6000.00', $s['lineas'][0]['monto_base']);
    T::eq('5.00', $s['lineas'][0]['porcentaje_descuento']);
    T::eq('5700.00', $s['lineas'][0]['importe']);
    T::eq('5700.00', $s['importe_total']);
    IT::process($op['ids'][0]);
});

T::run('7. Condonación: no se factura', function () {
    $socio = IT::socio('COND');
    T::throws(static function () use ($socio) {
        transaction(itdb(), static function () use ($socio) {
            $lines = IT::pagos(itdb(), $socio, [6], 6000.0);
            $lines[0]['estado'] = 'CONDONADO';
            $op = FiscalRepo::crearOperacion(itdb(), 'COBRO', bin2hex(random_bytes(16)), str_repeat('0', 64), 'MOCK', null);
            FiscalPreparacion::prepararCobro(itdb(), $op, 'MOCK', $lines, null);
        });
    }, 'FACTURACION_SIN_IMPORTE');
});

T::run('38. Receptor sin DNI válido: se bloquea y no queda pago ni operación', function () {
    $socio = IT::socio('SIN DNI', '0');
    $before = (int)itdb()->query('SELECT COUNT(*) FROM fe_operaciones')->fetchColumn();
    T::throws(static fn() => IT::cobro([[$socio, [1], 6000.0, null]]), 'RECEPTOR_SIN_DOCUMENTO');
    T::eq($before, (int)itdb()->query('SELECT COUNT(*) FROM fe_operaciones')->fetchColumn());
    T::eq(0, (int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio = {$socio}")->fetchColumn(), 'Rollback del pago');
    T::throws(static fn() => FiscalPreparacion::validarReceptores(itdb(), [$socio], 'MOCK'), 'RECEPTOR_SIN_DOCUMENTO');
});

T::run('15. Rechazo de Factura C: pago registrado sin factura, número no consumido', function () {
    $socio = IT::socio('RECHAZO');
    $op = IT::cobro([[$socio, [1], 6000.0, null]]);
    $mockBefore = IT::mockCount();
    FiscalContexto::definirEscenario('RECHAZO');
    $c = IT::process($op['ids'][0]);
    T::eq('RECHAZADO', $c['estado_fiscal']);
    T::eq(null, $c['numero']);
    T::eq($mockBefore, IT::mockCount(), 'ARCA no autorizó nada');
    $lines = FiscalRepo::lineas(itdb(), (int)$c['id_comprobante']);
    T::eq(null, $lines[0]['id_pago'], 'El pago queda libre (sin factura)');
    T::eq(1, (int)itdb()->query('SELECT COUNT(*) FROM pagos WHERE id_pago = ' . (int)$lines[0]['id_pago_origen'])->fetchColumn(), 'El pago sigue registrado');
    $summary = FiscalConsultas::resumen($c);
    T::true(str_contains($summary['mensaje'], 'rechazada'));
});

T::run('17/18. Timeout con autorización: incierto y conciliado sin reemitir', function () {
    $socio = IT::socio('TIMEOUT A');
    $op = IT::cobro([[$socio, [2], 6000.0, null]]);
    $before = IT::mockCount();
    FiscalContexto::definirEscenario('TIMEOUT_AUTORIZADO');
    $c = IT::process($op['ids'][0]);
    T::eq('AUTORIZADO', $c['estado_fiscal'], 'Conciliado por FECompConsultar');
    T::eq($before + 1, IT::mockCount(), 'Un único comprobante en ARCA');
    $events = itdb()->query('SELECT evento FROM fe_eventos WHERE id_comprobante = ' . (int)$c['id_comprobante'] . ' ORDER BY id_evento')->fetchAll(PDO::FETCH_COLUMN);
    T::true(in_array('RESULTADO_INCIERTO', $events, true) && in_array('CONCILIADO_AUTORIZADO', $events, true));
});

T::run('17. Timeout sin procesar: sólo se reemite tras confirmar que no existe', function () {
    $socio = IT::socio('TIMEOUT B');
    $op = IT::cobro([[$socio, [3], 6000.0, null]]);
    $before = IT::mockCount();
    FiscalContexto::definirEscenario('TIMEOUT_SIN_PROCESAR');
    $c = IT::process($op['ids'][0]);
    T::true(in_array($c['estado_fiscal'], ['PENDIENTE', 'INCIERTO'], true));
    T::eq($before, IT::mockCount());
    $events = itdb()->query('SELECT evento FROM fe_eventos WHERE id_comprobante = ' . (int)$c['id_comprobante'] . ' ORDER BY id_evento')->fetchAll(PDO::FETCH_COLUMN);
    // Cada nueva solicitud estuvo precedida por una conciliación "no emitido".
    $solicitudes = array_keys($events, 'SOLICITUD_CAE', true);
    foreach (array_slice($solicitudes, 1) as $index) {
        T::eq('CONCILIADO_NO_EMITIDO', $events[$index - 1], 'Reintento sin conciliación previa');
    }
    FiscalContexto::definirEscenario(null);
    $c = IT::process($op['ids'][0]);
    T::eq('AUTORIZADO', $c['estado_fiscal']);
    T::eq($before + 1, IT::mockCount());
});

T::run('26. Factura autorizada con falla posterior de DB: se recupera por conciliación', function () {
    $socio = IT::socio('FALLA DB');
    $op = IT::cobro([[$socio, [4], 6000.0, null]]);
    $before = IT::mockCount();
    FiscalContexto::definirEscenario('FALLA_DB_POST_AUTORIZACION');
    T::throws(static fn() => IT::service()->procesar($op['ids'][0], microtime(true) + 30));
    $c = FiscalRepo::comprobante(itdb(), $op['ids'][0]);
    T::eq('EN_PROCESO', $c['estado_fiscal']);
    T::eq(null, $c['bloqueo_token'], 'El lease se libera aunque falle');
    FiscalContexto::definirEscenario(null);
    $c = IT::process($op['ids'][0]);
    T::eq('AUTORIZADO', $c['estado_fiscal']);
    T::eq($before + 1, IT::mockCount(), 'No se volvió a facturar');
});

T::run('23/25. Error de PDF: factura autorizada, documento recuperable sin nueva emisión', function () {
    $socio = IT::socio('FALLA PDF');
    $op = IT::cobro([[$socio, [5], 6000.0, null]]);
    FiscalContexto::definirEscenario('FALLA_PDF');
    $c = IT::process($op['ids'][0]);
    T::eq('AUTORIZADO', $c['estado_fiscal']);
    T::eq('ERROR', $c['estado_documental']);
    T::eq(true, FiscalConsultas::resumen($c)['autorizado'], 'No se presenta como inexistente');
    $before = IT::mockCount();
    FiscalContexto::definirEscenario(null);
    $c = IT::process($op['ids'][0]);
    T::eq('DISPONIBLE', $c['estado_documental']);
    T::eq($before, IT::mockCount());
});

T::run('24/25. Error de almacenamiento: reintento idempotente', function () {
    $socio = IT::socio('FALLA R2');
    $op = IT::cobro([[$socio, [6], 6000.0, null]]);
    FiscalContexto::definirEscenario('FALLA_STORAGE');
    $c = IT::process($op['ids'][0]);
    T::eq('ERROR', $c['estado_documental']);
    FiscalContexto::definirEscenario(null);
    $c = IT::process($op['ids'][0]);
    T::eq('DISPONIBLE', $c['estado_documental']);
    $c2 = IT::process($op['ids'][0]);
    T::eq($c['pdf_sha256'], $c2['pdf_sha256']);
});

T::run('Número ajeno en ARCA: CONFLICTO, serie bloqueada y resolución manual segura', function () {
    $a = IT::socio('AJENO A');
    $b = IT::socio('AJENO B');
    $opA = IT::cobro([[$a, [1], 6000.0, null]]);
    $opB = IT::cobro([[$b, [1], 6000.0, null]]);
    FiscalContexto::definirEscenario('NUMERO_AJENO');
    $c = IT::process($opA['ids'][0]);
    T::eq('CONFLICTO', $c['estado_fiscal'], 'No se asocia un comprobante ajeno');
    FiscalContexto::definirEscenario(null);
    $other = IT::process($opB['ids'][0]);
    T::eq('PENDIENTE', $other['estado_fiscal'], 'La serie queda bloqueada');
    T::true(str_contains((string)$other['ultimo_error'], 'conflicto'));
    T::eq('PENDIENTE', IT::service()->resolverConflicto((int)$c['id_comprobante']));
    $c = IT::process($opA['ids'][0]);
    T::eq('AUTORIZADO', $c['estado_fiscal']);
    itdb()->exec('UPDATE fe_comprobantes SET proximo_intento_en = NULL WHERE id_comprobante = ' . (int)$opB['ids'][0]);
    T::eq('AUTORIZADO', IT::process($opB['ids'][0])['estado_fiscal']);
});

T::run('37. Recuperación tras reinicio de PHP (EN_PROCESO con lease vencido)', function () {
    $socio = IT::socio('REINICIO');
    $op = IT::cobro([[$socio, [2], 6000.0, null], ]);
    $id = $op['ids'][0];
    FiscalContexto::definirEscenario('FALLA_DB_POST_AUTORIZACION');
    try {
        IT::service()->procesar($id, microtime(true) + 30);
    } catch (Throwable) {
    }
    FiscalContexto::definirEscenario(null);
    // Simula un proceso que murió con el lease tomado.
    itdb()->exec("UPDATE fe_comprobantes SET bloqueo_token = 'x', bloqueado_hasta = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id_comprobante = {$id}");
    T::true(in_array($id, FiscalRepo::pendientesRecuperacion(itdb(), 500, 'MOCK'), true), 'Aparece en la recuperación');
    IT::service()->procesarVarios(FiscalRepo::pendientesRecuperacion(itdb(), 500, 'MOCK'), microtime(true) + 60);
    T::eq('AUTORIZADO', FiscalRepo::comprobante(itdb(), $id)['estado_fiscal']);
});

T::run('Lease vigente: otro proceso no toma el comprobante', function () {
    $socio = IT::socio('LEASE');
    $op = IT::cobro([[$socio, [3], 6000.0, null]]);
    $token = FiscalRepo::reclamar(itdb(), $op['ids'][0]);
    T::true($token !== null);
    T::eq(null, FiscalRepo::reclamar(itdb(), $op['ids'][0]));
    IT::service()->procesar($op['ids'][0], microtime(true) + 10);
    T::eq('PENDIENTE', FiscalRepo::comprobante(itdb(), $op['ids'][0])['estado_fiscal']);
    FiscalRepo::liberar(itdb(), $op['ids'][0], $token);
    T::eq('AUTORIZADO', IT::process($op['ids'][0])['estado_fiscal']);
});

T::run('21/22. Numeración concurrente: procesos simultáneos sin duplicados ni huecos', function () {
    if (!function_exists('pcntl_fork')) {
        throw new RuntimeException('Se requiere pcntl para comprobar concurrencia.');
    }
    $ids = [];
    for ($i = 0; $i < 6; $i++) {
        $op = IT::cobro([[IT::socio('CONC ' . $i), [4], 6000.0, null]]);
        $ids[] = $op['ids'][0];
    }
    $pids = [];
    foreach ($ids as $id) {
        $pid = pcntl_fork();
        if ($pid === -1) throw new RuntimeException('No se pudo crear el proceso.');
        if ($pid === 0) {
            $db = itfresh();
            (new FiscalServicio($db, 'CLI'))->procesar($id, microtime(true) + 60);
            itchild_exit();
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        T::eq($pid, pcntl_waitpid($pid, $status));
        T::true(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL, 'El hijo no alcanzó itchild_exit');
    }
    // Los que no consiguieron el lock de serie quedan pendientes: la recuperación los completa.
    IT::service()->procesarVarios($ids, microtime(true) + 60);
    $rows = itdb()->query('SELECT estado_fiscal, numero FROM fe_comprobantes WHERE id_comprobante IN (' . implode(',', $ids) . ') ORDER BY numero')->fetchAll(PDO::FETCH_ASSOC);
    $numbers = array_map(static fn($r) => (int)$r['numero'], $rows);
    foreach ($rows as $row) T::eq('AUTORIZADO', $row['estado_fiscal']);
    T::eq(count($numbers), count(array_unique($numbers)), 'Sin números duplicados');
    T::eq(count($numbers) - 1, max($numbers) - min($numbers), 'Sin huecos');
    $mock = itdb()->query('SELECT COUNT(*), COUNT(DISTINCT numero), MAX(numero) - MIN(numero) + 1 FROM fe_mock_arca WHERE cbte_tipo = 11')->fetch(PDO::FETCH_NUM);
    T::eq((int)$mock[0], (int)$mock[1]);
    T::eq((int)$mock[0], (int)$mock[2], 'Libro ARCA simulado correlativo');
});

function itRevert(int $paymentId, string $motivo = 'REVERSION DE PRUEBA PHP', ?string $key = null): array
{
    return FiscalReversion::revertir(IT::auth(), ['id_pago' => $paymentId, 'motivo' => $motivo, 'idempotency_key' => $key ?? bin2hex(random_bytes(16))]);
}

T::run('13/14/36. Reversión de factura agrupada: NC C total asociada y reversión completa', function () {
    $socio = IT::socio('REVERSION');
    $op = IT::cobro([[$socio, [1, 2], 6000.0, null]]);
    $factura = IT::process($op['ids'][0]);
    $paymentIds = array_map(static fn($l) => (int)$l['id_pago'], $op['lines']);
    $sumBefore = (float)itdb()->query("SELECT COALESCE(SUM(monto),0) FROM pagos WHERE estado = 'PAGADO'")->fetchColumn();
    $result = itRevert($paymentIds[0]);
    T::eq(true, $result['reversion']['completada']);
    $nc = FiscalRepo::comprobante(itdb(), $result['nota_credito']['id_comprobante']);
    T::eq('NOTA_CREDITO', $nc['clase']);
    T::eq(13, (int)$nc['cbte_tipo']);
    T::eq((string)$factura['importe_total'], (string)$nc['importe_total'], 'NC por el total, nunca superior');
    T::eq((int)$factura['id_comprobante'], (int)$nc['id_comprobante_asociado']);
    $sol = json_decode((string)$nc['solicitud'], true);
    T::eq((int)$factura['numero'], (int)$sol['CbtesAsoc']['CbteAsoc'][0]['Nro'], 'CbtesAsoc apunta a la factura');
    T::eq((int)$factura['doc_nro'], (int)$sol['DocNro'], 'Receptor histórico de la factura');
    T::eq(0, (int)itdb()->query('SELECT COUNT(*) FROM pagos WHERE id_pago IN (' . implode(',', $paymentIds) . ')')->fetchColumn(), 'Se revierten ambas cuotas');
    $sumAfter = (float)itdb()->query("SELECT COALESCE(SUM(monto),0) FROM pagos WHERE estado = 'PAGADO'")->fetchColumn();
    T::eq(round($sumBefore - 12000, 2), round($sumAfter, 2), 'Contable: la reversión resta exactamente una vez');
    $factura2 = FiscalRepo::comprobante(itdb(), (int)$factura['id_comprobante']);
    T::eq('AUTORIZADO', $factura2['estado_fiscal'], 'La factura original se conserva');
    T::eq($factura['cae'], $factura2['cae']);
    T::true((new LocalMockStorage())->head((string)$factura2['storage_key']) !== null, 'Su PDF se conserva');
    $lines = FiscalRepo::lineas(itdb(), (int)$factura['id_comprobante']);
    foreach ($lines as $line) {
        T::eq(null, $line['id_pago']);
        T::true(in_array((int)$line['id_pago_origen'], $paymentIds, true), 'Relación histórica conservada');
    }
    T::eq('DISPONIBLE', $nc['estado_documental']);
    T::true(str_contains((string)$nc['storage_key'], 'notas_credito_c/'));
});

T::run('No se emiten dos Notas de Crédito por la misma factura', function () {
    $socio = IT::socio('NC UNICA');
    $op = IT::cobro([[$socio, [3], 6000.0, null]]);
    $factura = IT::process($op['ids'][0]);
    $paymentId = (int)$op['lines'][0]['id_pago'];
    $first = itRevert($paymentId);
    T::throws(static fn() => itRevert($paymentId), 'PAGO_SIN_FACTURA');
    $count = (int)itdb()->query("SELECT COUNT(*) FROM fe_comprobantes WHERE clase = 'NOTA_CREDITO' AND id_comprobante_asociado = " . (int)$factura['id_comprobante'])->fetchColumn();
    T::eq(1, $count);
    // La restricción única de la base impide una segunda NC vigente aun por fuera del flujo.
    T::throws(static function () use ($factura, $first) {
        $db = itdb();
        $op = FiscalRepo::crearOperacion($db, 'REVERSION', bin2hex(random_bytes(16)), str_repeat('0', 64), 'MOCK', null);
        FiscalPreparacion::prepararNotaCredito($db, $op, FiscalRepo::comprobante($db, (int)$factura['id_comprobante']), 'DUPLICADA', null);
    });
    T::eq(true, $first['reversion']['completada']);
});

T::run('Reversión idempotente: la misma clave devuelve la misma Nota de Crédito', function () {
    $socio = IT::socio('NC IDEMP');
    $op = IT::cobro([[$socio, [4], 6000.0, null]]);
    IT::process($op['ids'][0]);
    $key = bin2hex(random_bytes(16));
    $first = itRevert((int)$op['lines'][0]['id_pago'], 'MOTIVO IDEMPOTENTE', $key);
    $second = itRevert((int)$op['lines'][0]['id_pago'], 'MOTIVO IDEMPOTENTE', $key);
    T::eq($first['nota_credito']['id_comprobante'], $second['nota_credito']['id_comprobante']);
    T::eq(true, $second['reversion']['existente']);
});

T::run('16. Rechazo de Nota de Crédito: no hay reversión económica', function () {
    $socio = IT::socio('NC RECHAZO');
    $op = IT::cobro([[$socio, [5], 6000.0, null]]);
    $factura = IT::process($op['ids'][0]);
    $paymentId = (int)$op['lines'][0]['id_pago'];
    FiscalContexto::definirEscenario('RECHAZO');
    T::throws(static fn() => itRevert($paymentId), 'NC_RECHAZADA');
    FiscalContexto::definirEscenario(null);
    T::eq(1, (int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_pago = {$paymentId}")->fetchColumn(), 'El pago no se revirtió');
    T::eq($paymentId, (int)FiscalRepo::lineas(itdb(), (int)$factura['id_comprobante'])[0]['id_pago'], 'La factura sigue vinculada');
    T::eq(null, FiscalRepo::notaCreditoVigente(itdb(), (int)$factura['id_comprobante']), 'Se puede volver a solicitar');
    $result = itRevert($paymentId);
    T::eq(true, $result['reversion']['completada']);
});

T::run('27. NC autorizada con falla de reversión: queda pendiente y se completa sin nueva NC', function () {
    $socio = IT::socio('NC FALLA REV');
    $op = IT::cobro([[$socio, [6], 6000.0, null]]);
    IT::process($op['ids'][0]);
    $paymentId = (int)$op['lines'][0]['id_pago'];
    FiscalContexto::definirEscenario('FALLA_REVERSION');
    $result = itRevert($paymentId);
    T::eq(false, $result['reversion']['completada']);
    T::eq('AUTORIZADO', $result['reversion']['estado_fiscal']);
    T::eq('PENDIENTE', $result['reversion']['estado_reversion']);
    T::eq(1, (int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_pago = {$paymentId}")->fetchColumn());
    FiscalContexto::definirEscenario(null);
    $nc = IT::process((int)$result['nota_credito']['id_comprobante']);
    T::eq('COMPLETADA', $nc['estado_reversion']);
    T::eq(0, (int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_pago = {$paymentId}")->fetchColumn());
    T::eq(1, (int)itdb()->query("SELECT COUNT(*) FROM fe_comprobantes WHERE clase = 'NOTA_CREDITO' AND id_comprobante_asociado = " . (int)$op['ids'][0])->fetchColumn());
});

T::run('Un pago con factura en curso no se puede revertir ni borrar por FK', function () {
    $socio = IT::socio('EN CURSO');
    $op = IT::cobro([[$socio, [1], 6000.0, null]]);
    T::throws(static fn() => itRevert((int)$op['lines'][0]['id_pago']), 'FACTURACION_EN_CURSO');
    T::throws(static fn() => itdb()->exec('DELETE FROM pagos WHERE id_pago = ' . (int)$op['lines'][0]['id_pago']));
    IT::process($op['ids'][0]);
});

function itStubRegistrar(int $socio, array $periods, int &$calls): callable
{
    return static function (array $hooks) use ($socio, $periods, &$calls): array {
        $calls++;
        $db = itdb();
        return transaction($db, static function () use ($db, $hooks, $socio, $periods): array {
            ($hooks['antes'])($db, [$socio]);
            $lines = IT::pagos($db, $socio, $periods);
            $response = ['items' => $lines, 'comprobante' => ['operacion' => ['codigo_operacion' => 'PAGO-X']]];
            ($hooks['despues'])($db, $lines, $response);
            return $response;
        });
    };
}

T::run('19/20. Doble confirmación y reintentos: misma clave, una sola operación', function () {
    $socio = IT::socio('IDEMP');
    $calls = 0;
    $key = bin2hex(random_bytes(16));
    $body = ['facturar' => true, 'idempotency_key' => $key, 'id_socio' => $socio, 'mes' => 2];
    $first = FiscalCobro::registrar(IT::auth(), $body, itStubRegistrar($socio, [2], $calls));
    $second = FiscalCobro::registrar(IT::auth(), $body, itStubRegistrar($socio, [2], $calls));
    T::eq(1, $calls, 'El segundo envío no registra pagos');
    T::eq(true, $second['reintento_idempotente']);
    T::eq($first['facturacion']['id_operacion'], $second['facturacion']['id_operacion']);
    T::eq('AUTORIZADO', $second['facturacion']['estado']);
    T::throws(static fn() => FiscalCobro::registrar(IT::auth(), ['mes' => 3] + $body, itStubRegistrar($socio, [3], $calls)), 'IDEMPOTENCIA_CONFLICTO');
});

T::run('19. Doble clic simultáneo con la misma clave: un solo cobro', function () {
    if (!function_exists('pcntl_fork')) throw new RuntimeException('Se requiere pcntl.');
    $socio = IT::socio('DOBLE CLIC');
    $key = bin2hex(random_bytes(16));
    $pids = [];
    for ($i = 0; $i < 2; $i++) {
        $pid = pcntl_fork();
        if ($pid === -1) throw new RuntimeException('No se pudo crear el proceso.');
        if ($pid === 0) {
            $db = itfresh();
            $calls = 0;
            try {
                FiscalCobro::registrar(['db' => $db, 'id_usuario' => null, 'usuario' => 'pw_e2e_php_suite'], ['facturar' => true, 'idempotency_key' => $key, 'id_socio' => $socio], static function (array $hooks) use ($db, $socio): array {
                    return transaction($db, static function () use ($db, $hooks, $socio): array {
                        ($hooks['antes'])($db, [$socio]);
                        usleep(400000);
                        $lines = IT::pagos($db, $socio, [5]);
                        $response = ['items' => $lines];
                        ($hooks['despues'])($db, $lines, $response);
                        return $response;
                    });
                });
            } catch (Throwable $error) {
                fwrite(STDERR, get_class($error) . PHP_EOL);
                exit(1);
            }
            itchild_exit();
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        T::eq($pid, pcntl_waitpid($pid, $status));
        T::true(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL, 'El hijo no alcanzó itchild_exit');
    }
    T::eq(1, (int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio = {$socio}")->fetchColumn(), 'Un solo pago');
    T::eq(1, (int)itdb()->query("SELECT COUNT(*) FROM fe_comprobantes WHERE id_socio_receptor = {$socio}")->fetchColumn(), 'Una sola factura');
});

T::run('32/33. Con ARCA o emisión real deshabilitada, un comprobante real nunca se procesa', function () {
    $socio = IT::socio('REAL');
    $db = itdb();
    $op = FiscalRepo::crearOperacion($db, 'COBRO', bin2hex(random_bytes(16)), str_repeat('0', 64), 'PRODUCCION', null);
    $id = FiscalRepo::crearComprobante($db, [
        'id_operacion' => $op, 'clase' => 'FACTURA', 'cbte_tipo' => 11, 'entorno' => 'PRODUCCION', 'cuit_emisor' => 30710976534,
        'punto_venta' => 1, 'concepto' => 2, 'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'doc_tipo' => 96,
        'doc_nro' => 12345678, 'condicion_iva_receptor' => 5, 'id_socio_receptor' => $socio, 'receptor_nombre' => 'X',
        'importe_total' => '1.00', 'moneda' => 'PES', 'snapshot' => [], 'estado_reversion' => 'NO_APLICA',
    ]);
    foreach ([['ARCA_ENABLED' => 'false'], ['ARCA_ENABLED' => 'true', 'ARCA_ALLOW_REAL_EMISSION' => 'false']] as $flags) {
        fiscal_test_config($flags);
        (new FiscalServicio($db, 'CLI'))->procesar($id, microtime(true) + 5);
        $row = FiscalRepo::comprobante($db, $id);
        T::eq('PENDIENTE', $row['estado_fiscal']);
        T::eq(0, (int)$row['intentos'], 'Sin llamadas fiscales');
    }
    $db->exec("DELETE FROM fe_eventos WHERE id_comprobante = {$id}");
    $db->exec("DELETE FROM fe_comprobantes WHERE id_comprobante = {$id}");
    $db->exec("DELETE FROM fe_operaciones WHERE id_operacion = {$op}");
});

T::run('33. Emisión real deshabilitada: se concilia lo incierto pero nunca se solicita CAE', function () {
    // Entorno HOMOLOGACION con dobles de prueba (sin red): ARCA_ENABLED=true y ARCA_ALLOW_REAL_EMISSION=false.
    fiscal_test_certificate();
    $wsdl = FiscalConfig::wsdlPath();
    file_put_contents($wsdl, '<definitions xmlns="http://schemas.xmlsoap.org/wsdl/" xmlns:soap="http://schemas.xmlsoap.org/wsdl/soap/"><!-- CondicionIVAReceptorId --><service name="S"><port name="P" binding="b"><soap:address location="https://wswhomo.afip.gov.ar/wsfev1/service.asmx"/></port></service></definitions>');
    file_put_contents(FiscalConfig::caPath(), 'CA');
    fiscal_test_config([
        'ARCA_ENABLED' => 'true', 'ARCA_ALLOW_REAL_EMISSION' => 'false', 'ARCA_ENTORNO' => 'HOMOLOGACION', 'FISCAL_E2E_MOCK_ENABLED' => 'false',
        'ARCA_EMISOR_RAZON_SOCIAL' => 'EMISOR', 'ARCA_EMISOR_DOMICILIO' => 'X', 'ARCA_EMISOR_CONDICION_IVA' => 'IVA Exento',
        'ARCA_EMISOR_INICIO_ACTIVIDADES' => '2009-01-01', 'ARCA_EMISOR_INGRESOS_BRUTOS' => 'Exento',
    ]);
    T::eq([], FiscalConfig::configurationProblems(), 'Configuración de prueba completa');
    T::eq(true, FiscalContexto::puedeConsultarEntorno('HOMOLOGACION'));
    T::eq(false, FiscalContexto::puedeProcesarEntorno('HOMOLOGACION'));

    $db = itdb();
    $socio = IT::socio('HOMO');
    $op = FiscalRepo::crearOperacion($db, 'COBRO', bin2hex(random_bytes(16)), str_repeat('0', 64), 'HOMOLOGACION', null);
    $base = [
        'id_operacion' => $op, 'clase' => 'FACTURA', 'cbte_tipo' => 11, 'entorno' => 'HOMOLOGACION', 'cuit_emisor' => 30710976534,
        'punto_venta' => 1, 'concepto' => 2, 'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'doc_tipo' => 96,
        'doc_nro' => 12345678, 'condicion_iva_receptor' => 5, 'receptor_nombre' => 'RECEPTOR', 'importe_total' => '6000.00',
        'moneda' => 'PES', 'estado_reversion' => 'NO_APLICA',
        'snapshot' => ['cbte_tipo' => 11, 'entorno' => 'HOMOLOGACION', 'emisor' => FiscalConfig::emisor(),
            'receptor' => ['id_socio' => $socio, 'nombre' => 'RECEPTOR', 'doc_tipo' => 96, 'doc_nro' => 12345678, 'condicion_iva' => 'Consumidor Final', 'domicilio' => ''],
            'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'condicion_venta' => 'Contado', 'medio_pago' => 'EFECTIVO',
            'lineas' => [['codigo' => 'P1-2026', 'descripcion' => 'Cuota', 'monto_base' => '6000.00', 'porcentaje_descuento' => null, 'importe' => '6000.00']],
            'importe_total' => '6000.00'],
    ];
    $uncertain = FiscalRepo::crearComprobante($db, ['id_socio_receptor' => $socio] + $base);
    $db->exec("UPDATE fe_comprobantes SET estado_fiscal = 'INCIERTO', numero = 5, fecha_cbte = CURDATE(), fch_vto_pago = CURDATE() WHERE id_comprobante = {$uncertain}");
    $pending = FiscalRepo::crearComprobante($db, ['id_socio_receptor' => IT::socio('HOMO 2')] + $base);

    $transport = new FakeTransport();
    $transport->responses['FECompConsultar'] = ['FECompConsultarResult' => ['ResultGet' => [
        'CbteTipo' => 11, 'PtoVta' => 1, 'CbteDesde' => 5, 'Concepto' => 2, 'DocTipo' => 96, 'DocNro' => 12345678,
        'CbteHasta' => 5, 'MonId' => 'PES', 'MonCotiz' => 1, 'FchVtoPago' => date('Ymd'),
        'CondicionIVAReceptorId' => 5, 'EmisionTipo' => 'CAE', 'ImpNeto' => 6000,
        'CbteFch' => date('Ymd'), 'ImpTotal' => 6000, 'FchServDesde' => '20260101', 'FchServHasta' => '20260228',
        'Resultado' => 'A', 'CodAutorizacion' => '76512345678901', 'FchVto' => date('Ymd', strtotime('+10 days')),
    ]]];
    $transport->responses['FECompUltimoAutorizado'] = ['FECompUltimoAutorizadoResult' => ['CbteNro' => 5]];
    $stored = [];
    $storage = new class($stored) implements FiscalStorage {
        public function __construct(private array &$objects) {}
        public function put(string $key, string $bytes, string $sha256): void { $this->objects[$key] = $bytes; }
        public function get(string $key): string { return $this->objects[$key]; }
        public function head(string $key): ?array { return null; }
    };
    $service = (new FiscalServicio($db, 'CLI'))->conDoblesDePrueba(
        static fn(string $entorno) => new WsfeClient($transport, null, 30710976534),
        static fn(string $entorno) => $storage
    );
    $service->procesar($uncertain, microtime(true) + 10);
    $service->procesar($pending, microtime(true) + 10);

    $u = FiscalRepo::comprobante($db, $uncertain);
    T::eq('AUTORIZADO', $u['estado_fiscal'], 'Lo incierto se concilia');
    T::eq('DISPONIBLE', $u['estado_documental'], 'El documento se completa');
    T::eq(['facturacion/homologacion/facturas_c/' . date('Y/m') . '/FC-00001-00000005.pdf'], array_keys($stored));
    T::eq('PENDIENTE', FiscalRepo::comprobante($db, $pending)['estado_fiscal'], 'No se emite');
    $methods = array_column($transport->calls, 0);
    T::true(!in_array('FECAESolicitar', $methods, true), 'Nunca se llamó a FECAESolicitar');

    foreach ([$uncertain, $pending] as $id) {
        $db->exec("DELETE FROM fe_eventos WHERE id_comprobante = {$id}");
        $db->exec("DELETE FROM fe_comprobantes WHERE id_comprobante = {$id}");
    }
    $db->exec("DELETE FROM fe_operaciones WHERE id_operacion = {$op}");
});

T::run('Un registro de testing nunca recibe un comprobante real', function () {
    $socio = IT::socio('NUNCA REAL');
    fiscal_test_config([
        'ARCA_EMISOR_RAZON_SOCIAL' => 'X', 'ARCA_EMISOR_DOMICILIO' => 'X', 'ARCA_EMISOR_CONDICION_IVA' => 'X',
        'ARCA_EMISOR_INICIO_ACTIVIDADES' => '2009-01-01', 'ARCA_EMISOR_INGRESOS_BRUTOS' => 'X',
    ]);
    T::throws(static fn() => FiscalPreparacion::validarReceptores(itdb(), [$socio], 'PRODUCCION'), 'E2E_SCOPE_BLOCKED');
});

T::run('28. Documentos privados: claves validadas y contenido verificado por hash', function () {
    T::throws(static fn() => (new LocalMockStorage())->get('../../etc/passwd'));
    $row = itdb()->query("SELECT * FROM fe_comprobantes WHERE entorno = 'MOCK' AND estado_documental = 'DISPONIBLE' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    T::true($row !== false);
    T::eq($row['pdf_sha256'], hash('sha256', (new LocalMockStorage())->get((string)$row['storage_key'])));
});

T::run('Consultas: estado fiscal anotado en el listado de cuotas', function () {
    $socio = IT::socio('LISTADO');
    $op = IT::cobro([[$socio, [1], 6000.0, null]]);
    IT::process($op['ids'][0]);
    $items = FiscalConsultas::anotarItems(itdb(), [
        ['id_pago' => (int)$op['lines'][0]['id_pago'], 'id_socio' => $socio, 'anio' => 2026, 'id_periodo' => 1],
        ['id_pago' => null, 'id_socio' => $socio, 'anio' => 2026, 'id_periodo' => 2],
    ]);
    T::eq('AUTORIZADO', $items[0]['facturacion']['estado_fiscal']);
    T::eq(true, $items[0]['facturacion']['documento_disponible']);
    T::eq(null, $items[1]['facturacion']);
    T::eq(false, $items[1]['historial_fiscal']);
    $docs = FiscalConsultas::comprobantesRelacionados(itdb(), (int)$op['lines'][0]['id_pago'], null, null, null);
    T::eq(1, count($docs));
});

T::run('La respuesta idempotente ya existe antes del commit y el rollback borra toda la intención', function () {
    $socio = IT::socio('ROLLBACK');
    $key = bin2hex(random_bytes(16));
    try {
        FiscalCobro::registrar(IT::auth(), ['facturar'=>true,'idempotency_key'=>$key,'id_socio'=>$socio], static function ($hooks) use ($socio,$key) {
            $db = itdb();
            return transaction($db, static function () use ($db,$hooks,$socio,$key) {
                ($hooks['antes'])($db,[$socio]);
                $lines = IT::pagos($db,$socio,[1]);
                ($hooks['despues'])($db,$lines,['items'=>$lines]);
                $op = FiscalRepo::operacionPorClave($db,$key);
                T::eq($lines[0]['id_pago'], json_decode($op['respuesta'],true)['items'][0]['id_pago']);
                throw new RuntimeException('CORTE_CONTROLADO');
            });
        });
        throw new RuntimeException('Debió fallar antes de guardar.');
    } catch (RuntimeException $e) {
        T::eq('CORTE_CONTROLADO',$e->getMessage());
    }
    T::eq(null,FiscalRepo::operacionPorClave(itdb(),$key));
    T::eq(0,(int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$socio")->fetchColumn());
    T::eq(0,(int)itdb()->query("SELECT COUNT(*) FROM fe_comprobantes WHERE id_socio_receptor=$socio")->fetchColumn());
});

T::run('Una diferencia de un centavo en el grupo impide solicitar NC', function () {
    $socio = IT::socio('CENTAVO');
    $op = IT::cobro([[$socio,[1,2],6000.0,null]]);
    $c = IT::process($op['ids'][0]);
    T::eq('AUTORIZADO',$c['estado_fiscal']);
    $id = (int)$op['lines'][1]['id_pago'];
    $before = IT::mockCount();
    itdb()->exec("UPDATE pagos SET monto=monto+0.01 WHERE id_pago=$id");
    try {
        T::throws(static fn()=>itRevert((int)$op['lines'][0]['id_pago']), 'REVERSION_INCONSISTENTE');
        T::eq($before,IT::mockCount());
        T::eq(2,(int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$socio")->fetchColumn());
    } finally {
        itdb()->exec("UPDATE pagos SET monto=monto-0.01 WHERE id_pago=$id");
    }
});

require __DIR__ . '/fiscal_v2_tests.php';
T::run('30/31/34. Pagos históricos, comprobantes reales y contabilidad intactos', function () use ($fingerprintBefore) {
    T::eq($fingerprintBefore, IT::realFingerprint());
});

IT::cleanup();
T::run('Limpieza: no quedan datos de la suite', function () {
    T::eq(0, (int)itdb()->query("SELECT COUNT(*) FROM fe_comprobantes WHERE entorno = 'MOCK'")->fetchColumn());
    T::eq(0, (int)itdb()->query("SELECT COUNT(*) FROM socios WHERE nombre LIKE 'PW EEE SOCIO PHP %'")->fetchColumn());
});
