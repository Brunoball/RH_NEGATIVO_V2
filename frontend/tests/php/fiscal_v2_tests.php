<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !defined('RH_TEST_PRIVATE') || !class_exists('IT')) exit(2);
T::group('V2 · recuperación y procesos independientes');

/** Cada hijo abre otra sesión. La barrera se levanta sólo al estar ambos conectados. */
function v2Race(callable $work): array
{
    $dir=RH_TEST_PRIVATE.'/race_'.bin2hex(random_bytes(5));
    mkdir($dir,0700);
    $children=[];
    for ($i=0;$i<2;$i++) {
        $pid=pcntl_fork();
        if ($pid<0) throw new RuntimeException('fork');
        if ($pid===0) {
            try {
                $db=itfresh();
                $session=(int)$db->query('SELECT CONNECTION_ID()')->fetchColumn();
                touch("$dir/ready$i");
                $deadline=microtime(true)+8;
                while (!file_exists("$dir/go") && microtime(true)<$deadline) usleep(1000);
                if (!file_exists("$dir/go")) throw new RuntimeException('Barrera vencida');
                $start=hrtime(true);
                $value=$work($db,$i);
                $out=[$session,$start,hrtime(true),$value];
            } catch (Throwable $e) {
                $out=['error'=>get_class($e).' '.$e->getMessage()];
            }
            file_put_contents("$dir/out$i",json_encode($out,JSON_THROW_ON_ERROR));
            itchild_exit();
        }
        $children[]=$pid;
    }
    $deadline=microtime(true)+6;
    while (count(glob("$dir/ready*"))<2 && microtime(true)<$deadline) usleep(1000);
    touch("$dir/go");
    $results=[];
    foreach ($children as $i=>$pid) {
        pcntl_waitpid($pid,$status);
        $results[]=json_decode(file_get_contents("$dir/out$i"),true,512,JSON_THROW_ON_ERROR);
    }
    foreach ($results as $result) T::true(!isset($result['error']),$result['error'] ?? '');
    [$a,$b]=$results;
    T::true($a[0]!==$b[0]);
    $overlap=min($a[2],$b[2])-max($a[1],$b[1]);
    T::true($overlap>0,'No se solaparon las operaciones.');
    printf("       procesos %d/%d, conexiones %d/%d, solapamiento %.3f ms\n", $children[0],$children[1],$a[0],$b[0],$overlap/1e6);
    return [$a[3],$b[3]];
}

function v2Invoice(string $label): int
{
    return IT::cobro([[IT::socio($label),[1],6000.0,null]])['ids'][0];
}

T::run('Corte entre reserva y envío: sólo libera tras verificar ambos máximos',function(){
    $id=v2Invoice('CORTE');
    FiscalContexto::definirEscenario('CORTE_PREVIO');
    $before=IT::mockCount();
    T::throws(fn()=>IT::process($id));
    $row=FiscalRepo::comprobante(itdb(),$id);
    T::eq('RESERVADO',json_decode($row['respuesta'],true)['fase']);
    FiscalContexto::definirEscenario(null);
    T::eq('PENDIENTE',IT::process($id)['estado_fiscal']);
    T::eq($before,IT::mockCount());
    T::eq($row['numero'],IT::process($id)['numero']);
    T::eq($before+1,IT::mockCount());
});

T::run('Consulta temporalmente negativa tras autorización no libera la reserva',function(){
    $id=v2Invoice('DEMORA');
    $before=IT::mockCount();
    FiscalContexto::definirEscenario('LECTURA_DEMORADA');
    $row=IT::process($id);
    T::eq('INCIERTO',$row['estado_fiscal']);
    T::eq($row['numero'],IT::process($id)['numero']);
    T::throws(fn()=>IT::service()->confirmarAusencia($id,'MOCK',1,(int)$row['numero'],hash('sha256','test')), 'SERIE_INCONSISTENTE');
    $next=v2Invoice('BLOQUEADA');
    T::eq('PENDIENTE',IT::process($next)['estado_fiscal']);
    FiscalContexto::definirEscenario(null);
    T::eq('AUTORIZADO',IT::process($id)['estado_fiscal']);
    T::eq($before+1,IT::mockCount());
    T::eq((int)$row['numero']+1,(int)IT::process($next)['numero']);
});

T::run('Ausencia sin prueba de no envío mantiene el bloqueo aun con negativas repetidas',function(){
    $id=v2Invoice('NEGATIVA');
    FiscalContexto::definirEscenario('CORTE_PREVIO');
    T::throws(fn()=>IT::process($id));
    FiscalContexto::definirEscenario(null);
    itdb()->exec("UPDATE fe_comprobantes SET respuesta=JSON_OBJECT('fase','ENVIANDO') WHERE id_comprobante=$id");
    $before=IT::mockCount();
    $row=IT::process($id);
    T::eq('INCIERTO',$row['estado_fiscal']);
    T::eq('INCIERTO',IT::process($id)['estado_fiscal']);
    $n=(int)$row['numero'];
    T::throws(fn()=>IT::service()->confirmarAusencia($id,'MOCK',2,$n,hash('sha256','simulada')),'RESERVA_DISTINTA');
    IT::service()->confirmarAusencia($id,'MOCK',1,$n,hash('sha256','simulada'));
    T::eq($before,IT::mockCount());
    T::eq('PENDIENTE',FiscalRepo::comprobante(itdb(),$id)['estado_fiscal']);
    T::eq($n,(int)IT::process($id)['numero']);
});

T::run('Familia parcial, NC del autorizado, corrección de DNI, historial y recuperación de PDF',function(){
    $a=IT::socio('PARCIAL A');
    $b=IT::socio('PARCIAL B');
    $op=IT::cobro([[$a,[1,2],1234.56,10],[$b,[1],4000,null]]);
    [$x,$y]=$op['ids'];
    FiscalContexto::definirEscenario('RECHAZO_PRIMERO');
    IT::process($x);
    IT::process($y);
    $db=itdb();
    T::eq('PARCIAL',FiscalConsultas::resumenOperacion($db,$op['operacion'])['estado']);
    $old=FiscalRepo::comprobante($db,$x);
    $revision=FiscalRechazos::candidato($db,$old)['revision'];
    $db->prepare('UPDATE socios SET dni=? WHERE id_socio=?')->execute(['78001234',$a]);
    T::throws(fn()=>FiscalRechazos::reabrir($db,$x,$revision,IT::auth()),'REVISION_INVALIDA');
    T::eq(true,itRevert((int)$op['lines'][2]['id_pago'])['reversion']['completada']);
    $rev=FiscalRechazos::candidato($db,$old)['revision'];
    $before=IT::mockCount();
    FiscalRechazos::reabrir($db,$x,$rev,IT::auth());
    FiscalContexto::definirEscenario('FALLA_STORAGE');
    $done=IT::process($x);
    T::eq('AUTORIZADO',$done['estado_fiscal']);
    T::eq('ERROR',$done['estado_documental']);
    T::eq('78001234',(string)$done['doc_nro']);
    T::eq($old['importe_total'],$done['importe_total']);
    T::eq(2,(int)$db->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$a")->fetchColumn());
    T::throws(fn()=>FiscalRechazos::reabrir($db,$x,$rev,IT::auth()),'REVISION_INVALIDA');
    FiscalContexto::definirEscenario(null);
    T::eq('DISPONIBLE',IT::process($x)['estado_documental']);
    T::eq($before+1,IT::mockCount());
    $hist=FiscalConsultas::comprobantesRelacionados($db,(int)$op['lines'][0]['id_pago'],null,null,null);
    T::eq(1,count($hist[0]['rechazos_previos']));
    T::eq('AUTORIZADO',FiscalConsultas::resumenOperacion($db,$op['operacion'])['estado']);
});

T::run('Dos procesos sobre la misma cuota, uno solo confirma el INSERT',function(){
    $s=IT::socio('RACE CUOTA');
    $result=v2Race(function($db) use($s){
        try {
            return transaction($db,function() use($db,$s){
                IT::pagos($db,$s,[4]);
                usleep(150000);
                return 'ok';
            });
        } catch (PDOException $e) {
            if ((int)$e->errorInfo[1]!==1062) throw $e;
            return 'duplicado';
        }
    });
    sort($result);
    T::eq(['duplicado','ok'],$result);
    T::eq(1,(int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$s")->fetchColumn());
});

T::run('Dos receptores, conexión y serie compartida, números consecutivos',function(){
    $ids=[v2Invoice('SIM A'),v2Invoice('SIM B')];
    $before=IT::mockCount();
    $numbers=v2Race(function($db,$i) use($ids){
        $row=IT::process($ids[$i],$db);
        T::eq('AUTORIZADO',$row['estado_fiscal']);
        return (int)$row['numero'];
    });
    sort($numbers);
    T::eq($numbers[0]+1,$numbers[1]);
    T::eq($before+2,IT::mockCount());
});

T::run('Dos administradores reintentan el mismo rechazo, una revisión consumida',function(){
    $id=v2Invoice('DOBLE REINTENTO');
    FiscalContexto::definirEscenario('RECHAZO');
    $row=IT::process($id);
    FiscalContexto::definirEscenario(null);
    $rev=FiscalRechazos::candidato(itdb(),$row)['revision'];
    $before=IT::mockCount();
    $out=v2Race(function($db) use($id,$rev){
        try {
            FiscalRechazos::reabrir($db,$id,$rev,IT::auth($db));
            IT::process($id,$db);
            return 'ok';
        } catch (FiscalException $e) {
            if (!in_array($e->errorCode(),['REVISION_INVALIDA','REINTENTO_BLOQUEADO'],true)) throw $e;
            return 'bloqueado';
        }
    });
    sort($out);
    T::eq(['bloqueado','ok'],$out);
    T::eq($before+1,IT::mockCount());
    T::eq('AUTORIZADO',FiscalRepo::comprobante(itdb(),$id)['estado_fiscal']);
});

T::run('Conciliación concurrente después de perder el proceso y vencer su lease',function(){
    $id=v2Invoice('CORTE REAL PHP');
    $before=IT::mockCount();
    $pid=pcntl_fork();
    if ($pid<0) throw new RuntimeException('fork');
    if ($pid===0) {
        $db=itfresh();
        $client=new class($db) implements WsfeTransport {
            public function __construct(private PDO $db) {}
            public function call(string $method,array $params): array {
                $response=(new MockWsfeTransport($this->db))->call($method,$params);
                if ($method==='FECAESolicitar') itchild_exit();
                return $response;
            }
        };
        IT::service($db)->conDoblesDePrueba(fn()=>new WsfeClient($client,null,FiscalMockConstantes::CUIT),null)
            ->procesar($id,microtime(true)+20);
        exit(1);
    }
    pcntl_waitpid($pid,$status);
    T::true(pcntl_wifsignaled($status) && pcntl_wtermsig($status)===SIGKILL);
    T::eq($before+1,IT::mockCount());
    T::eq('EN_PROCESO',IT::process($id)['estado_fiscal']);
    itdb()->exec("UPDATE fe_comprobantes SET bloqueado_hasta=NOW()-INTERVAL 1 SECOND WHERE id_comprobante=$id");
    v2Race(fn($db)=>IT::process($id,$db)['estado_fiscal']);
    T::eq('AUTORIZADO',FiscalRepo::comprobante(itdb(),$id)['estado_fiscal']);
    T::eq($before+1,IT::mockCount());
});

T::run('Dos reversiones concurrentes de cuotas agrupadas, una única NC',function(){
    $s=IT::socio('NC RACE');
    $op=IT::cobro([[$s,[1,2],6000,null]]);
    $id=$op['ids'][0];
    IT::process($id);
    $before=IT::mockCount();
    v2Race(function($db,$i) use($op){
        return FiscalReversion::revertir(IT::auth($db),['id_pago'=>$op['lines'][$i]['id_pago'],
            'motivo'=>'SOLICITUD CONCURRENTE','idempotency_key'=>bin2hex(random_bytes(16))])['nota_credito']['id_comprobante'];
    });
    T::eq(1,(int)itdb()->query("SELECT COUNT(*) FROM fe_comprobantes WHERE id_comprobante_asociado=$id")->fetchColumn());
    T::eq(0,(int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$s")->fetchColumn());
    T::eq($before+1,IT::mockCount());
});

T::run('NC con lectura demorada y caída del servicio conserva el pago hasta conciliar',function(){
    $s=IT::socio('NC SIN RED');
    $op=IT::cobro([[$s,[1],6000,null]]);
    IT::process($op['ids'][0]);
    $before=IT::mockCount();
    FiscalContexto::definirEscenario('LECTURA_DEMORADA');
    $result=itRevert((int)$op['lines'][0]['id_pago']);
    $id=(int)$result['nota_credito']['id_comprobante'];
    T::eq(false,$result['reversion']['completada']);
    $transport=new class implements WsfeTransport {
        public function call(string $method,array $params): array {
            if ($method!=='FECompConsultar') throw new LogicException('Se esperaba sólo consulta');
            throw new FiscalTransportException('Sin conexión');
        }
    };
    IT::service()->conDoblesDePrueba(fn()=>new WsfeClient($transport,null,FiscalMockConstantes::CUIT),null)
        ->procesar($id,microtime(true)+20);
    $nc=FiscalRepo::comprobante(itdb(),$id);
    T::eq('INCIERTO',$nc['estado_fiscal']);
    T::true(in_array('CONCILIACION_FALLIDA',itdb()->query("SELECT evento FROM fe_eventos WHERE id_comprobante=$id")->fetchAll(PDO::FETCH_COLUMN),true));
    T::eq(1,(int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$s")->fetchColumn());
    FiscalContexto::definirEscenario(null);
    T::eq('COMPLETADA',IT::process($id)['estado_reversion']);
    T::eq(0,(int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$s")->fetchColumn());
    T::eq($before+1,IT::mockCount());
});

T::run('Dos solicitudes fiscales de la misma cuota con claves distintas, una sola factura',function(){
    $s=IT::socio('DOS CLAVES');
    $before=IT::mockCount();
    $out=v2Race(function($db) use($s){
        try {
            FiscalCobro::registrar(IT::auth($db),['facturar'=>true,'idempotency_key'=>bin2hex(random_bytes(16)),'id_socio'=>$s],
                function(array $hooks) use($db,$s){
                    return transaction($db,function() use($db,$s,$hooks){
                        ($hooks['antes'])($db,[$s]);
                        usleep(120000);
                        $lines=IT::pagos($db,$s,[5]);
                        $response=['items'=>$lines];
                        ($hooks['despues'])($db,$lines,$response);
                        return $response;
                    });
                });
            return 'ok';
        } catch (PDOException $e) {
            if ((int)$e->errorInfo[1]!==1062) throw $e;
            return 'duplicado';
        }
    });
    sort($out);
    T::eq(['duplicado','ok'],$out);
    T::eq(1,(int)itdb()->query("SELECT COUNT(*) FROM pagos WHERE id_socio=$s")->fetchColumn());
    T::eq(1,(int)itdb()->query("SELECT COUNT(*) FROM fe_comprobantes WHERE id_socio_receptor=$s")->fetchColumn());
    T::eq($before+1,IT::mockCount());
});

T::run('Familia con dos rechazos, recuperación por separado y una lectura incierta',function(){
    $a=IT::socio('DOBLE R A');
    $b=IT::socio('DOBLE R B');
    $op=IT::cobro([[$a,[1],1500,null],[$b,[2],3400,null]]);
    $db=itdb();
    $before=IT::mockCount();
    FiscalContexto::definirEscenario('RECHAZO');
    foreach ($op['ids'] as $id) T::eq('RECHAZADO',IT::process($id)['estado_fiscal']);
    T::eq('RECHAZADO',FiscalConsultas::resumenOperacion($db,$op['operacion'])['estado']);
    T::eq($before,IT::mockCount());
    foreach ($op['ids'] as $i=>$id) {
        FiscalContexto::definirEscenario($i===0 ? null : 'LECTURA_DEMORADA');
        $rev=FiscalRechazos::candidato($db,FiscalRepo::comprobante($db,$id))['revision'];
        FiscalRechazos::reabrir($db,$id,$rev,IT::auth());
        T::eq($i===0?'AUTORIZADO':'INCIERTO',IT::process($id)['estado_fiscal']);
        T::eq('PARCIAL',FiscalConsultas::resumenOperacion($db,$op['operacion'])['estado']);
    }
    FiscalContexto::definirEscenario(null);
    IT::process($op['ids'][1]);
    T::eq('AUTORIZADO',FiscalConsultas::resumenOperacion($db,$op['operacion'])['estado']);
    T::eq(2,(int)$db->query("SELECT COUNT(*) FROM pagos WHERE id_socio IN ($a,$b)")->fetchColumn());
    T::eq($before+2,IT::mockCount());
});
