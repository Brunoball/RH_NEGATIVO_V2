<?php
declare(strict_types=1);
require_once __DIR__ . '/fiscal_servicio.php';

/** El mismo comprobante conserva su operación, sus líneas y su contador de intentos. */
final class FiscalRechazos
{
    public static function candidato(PDO $db, array $c, bool $lock = false): ?array
    {
        if ($c['clase'] !== 'FACTURA' || $c['estado_fiscal'] !== 'RECHAZADO'
            || $c['resultado'] !== 'R' || $c['numero'] !== null || $c['cae'] !== null
            || $c['storage_key'] !== null || $c['estado_documental'] !== 'NO_APLICA') return null;
        $resp = json_decode((string)$c['respuesta'], true);
        if (($resp['det_resultado'] ?? '') !== 'R' || ($resp['cab_resultado'] ?? '') !== 'R'
            || !empty($resp['det_cae'])) return null;
        $query = $db->prepare('SELECT s.id_socio,s.nombre,s.dni,s.domicilio,s.numero,s.localidad FROM socios s
            WHERE s.id_socio=? AND NOT EXISTS (SELECT 1 FROM socios_eliminados e WHERE e.id_socio=s.id_socio)'
            . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$c['id_socio_receptor']]);
        $s = $query->fetch(PDO::FETCH_ASSOC);
        if (!$s || !($dni = FiscalPreparacion::dniValido($s['dni'])) || trim($s['nombre']) === ''
            || FiscalPreparacion::esRegistroE2E($s['nombre']) !== ($c['entorno'] === 'MOCK')) return null;
        if (FiscalRepo::esInscripcion($c)) {
            try { FiscalServicio::validarInscripcion($db,$c,$lock); }
            catch (FiscalException) { return null; }
        } else {
        $query = $db->prepare("SELECT COUNT(*) total,COUNT(p.id_pago) vigentes FROM fe_comprobante_lineas l
            LEFT JOIN pagos p ON p.id_pago=l.id_pago_origen AND p.estado='PAGADO' AND p.monto=l.importe
                AND p.id_socio=l.id_socio AND p.anio_aplicado=l.anio AND p.id_periodo=l.id_periodo
                AND NOT EXISTS (SELECT 1 FROM fe_comprobante_lineas a WHERE a.id_pago=p.id_pago)
            WHERE l.id_comprobante=?");
        $query->execute([$c['id_comprobante']]);
        [$total,$ok] = $query->fetch(PDO::FETCH_NUM);
        if (!$total || $total != $ok) return null;
        }
        $datos = ['nombre'=>$s['nombre'], 'dni'=>$dni, 'domicilio'=>FiscalPreparacion::domicilio($s)];
        $datos['revision'] = hash('sha256',FiscalRepo::json([$c['entorno'],$c['id_comprobante'],$c['intentos'],$c['importe_total'],$datos]));
        return $datos;
    }

    public static function reabrir(PDO $db, int $id, string $revision, array $auth): void
    {
        $availability = FiscalContexto::disponibilidad($auth);
        if (!$availability['disponible']) throw new FiscalException('Emisión no habilitada.', 'FACTURACION_NO_HABILITADA',409);
        transaction($db, static function () use ($db,$id,$revision,$availability,$auth): void {
            $c = FiscalRepo::comprobante($db,$id,true);
            if (!$c || $c['entorno'] !== $availability['entorno'] || $c['bloqueo_token'] !== null && self::ocupado($db,$id)
                || ($c['entorno'] !== 'MOCK' && ((int)$c['cuit_emisor'] !== FiscalConfig::cuit()
                    || (int)$c['punto_venta'] !== FiscalConfig::puntoVenta()))) {
                throw new FiscalException('No se puede reprocesar esta factura ahora.', 'REINTENTO_BLOQUEADO',409);
            }
            $new = self::candidato($db,$c,true);
            if (!$new || !hash_equals($new['revision'],$revision)) {
                throw new FiscalException('La factura, el socio o los pagos cambiaron. Actualizá el historial.', 'REVISION_INVALIDA',409);
            }
            $snapshot = json_decode($c['snapshot'],true,512,JSON_THROW_ON_ERROR);
            FiscalServicio::validarSnapshot($c,$snapshot);
            if (FiscalRepo::esInscripcion($c)) {
                FiscalServicio::validarInscripcion($db,$c,true);
            } else {
            $lines = FiscalRepo::lineas($db,$id,true);
            if (count($lines) !== count($snapshot['lineas'])) throw new FiscalException('Faltan cuotas originales.', 'LINEAS_INVALIDAS',409);
            foreach ($lines as $idx => $line) {
                $old = $snapshot['lineas'][$idx];
                foreach (['id_pago'=>'id_pago_origen','id_socio'=>'id_socio','anio'=>'anio','id_periodo'=>'id_periodo','importe'=>'importe'] as $k=>$col) {
                    if ((string)($old[$k] ?? '') !== (string)$line[$col] || $line['id_pago'] !== null) {
                        throw new FiscalException('Las cuotas difieren de la factura original.', 'LINEAS_INVALIDAS',409);
                    }
                }
                $lines[$idx]['id_pago'] = $line['id_pago_origen'];
            }
            FiscalServicio::validarPagos($db,$c,$lines);
            $restore = $db->prepare('UPDATE fe_comprobante_lineas SET id_pago=id_pago_origen WHERE id_comprobante=? AND id_pago IS NULL');
            $restore->execute([$id]);
            if ($restore->rowCount() !== count($lines)) throw new FiscalException('No se pudieron vincular todas las cuotas.', 'LINEAS_INVALIDAS',409);
            }
            // El archivo es obligatorio y atómico con la reapertura. Sin él se revierte todo.
            $history = ['intento'=>$c['intentos'],'revision'=>$revision,'motivo'=>$c['ultimo_error']];
            foreach (['snapshot','solicitud','respuesta','errores','observaciones'] as $key) {
                $history[$key] = json_decode((string)($c[$key] ?? 'null'),true,512,JSON_THROW_ON_ERROR);
            }
            $db->prepare("INSERT INTO fe_eventos (id_comprobante,evento,estado_anterior,estado_nuevo,detalle,origen,id_usuario)
                VALUES (?,'REINTENTO_RECHAZO','RECHAZADO','PENDIENTE',?,'WEB',?)")
                ->execute([$id,FiscalRepo::json($history),$auth['id_usuario'] ?? null]);
            $snapshot['receptor']['nombre']=$new['nombre'];
            $snapshot['receptor']['doc_nro']=$new['dni'];
            $snapshot['receptor']['domicilio']=$new['domicilio'];
            $db->prepare("UPDATE fe_comprobantes SET estado_fiscal='PENDIENTE',resultado=NULL,fecha_cbte=NULL,
                fch_vto_pago=NULL,observaciones=NULL,errores=NULL,respuesta=NULL,solicitud=NULL,ultimo_error=NULL,
                bloqueo_token=NULL,bloqueado_hasta=NULL,proximo_intento_en=NULL,doc_nro=?,receptor_nombre=?,snapshot=?
                WHERE id_comprobante=?")->execute([$new['dni'],$new['nombre'],FiscalRepo::json($snapshot),$id]);
        });
    }

    private static function ocupado(PDO $db,int $id): bool
    {
        $q=$db->prepare('SELECT bloqueado_hasta >= NOW() FROM fe_comprobantes WHERE id_comprobante=?');
        $q->execute([$id]);
        return (bool)$q->fetchColumn();
    }
}
