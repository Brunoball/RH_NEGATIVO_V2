<?php
declare(strict_types=1);

/** Pruebas unitarias (sin base de datos, sin red). */

T::group('Configuración y seguridad de banderas');

T::run('ARCA_ENABLED="false" se interpreta como falso (fail-closed)', function () {
    foreach (['false', 'FALSE', '0', '', 'no', 'off', 'falso', 'random', ' false '] as $value) {
        T::eq(false, FiscalConfig::parseBool($value), "valor {$value}");
    }
    foreach (['true', 'TRUE', '1', 'yes', 'on', 'si'] as $value) {
        T::eq(true, FiscalConfig::parseBool($value), "valor {$value}");
    }
});

T::run('ARCA deshabilitado: no hay disponibilidad real', function () {
    fiscal_test_config(['ARCA_ENABLED' => 'false', 'ARCA_ALLOW_REAL_EMISSION' => 'true']);
    $a = FiscalContexto::disponibilidad(['usuario' => 'admin', 'id_usuario' => 1]);
    T::eq(false, $a['disponible']);
    T::eq('FACTURACION_DESHABILITADA', $a['codigo']);
});

T::run('Emisión real no autorizada: no hay disponibilidad real ni camino de emisión', function () {
    fiscal_test_config(['ARCA_ENABLED' => 'true', 'ARCA_ALLOW_REAL_EMISSION' => 'false']);
    $a = FiscalContexto::disponibilidad(['usuario' => 'admin', 'id_usuario' => 1]);
    T::eq(false, $a['disponible']);
    T::eq('FACTURACION_NO_HABILITADA', $a['codigo']);
    T::eq(false, FiscalContexto::puedeProcesarEntorno('PRODUCCION'));
});

T::run('Habilitado sin datos del emisor: configuración incompleta bloquea la emisión', function () {
    fiscal_test_config(['ARCA_ENABLED' => 'true', 'ARCA_ALLOW_REAL_EMISSION' => 'true']);
    $problems = FiscalConfig::realEmissionProblems();
    T::true((bool)array_filter($problems, static fn($p) => str_contains($p, 'emisor')), 'Debe exigir los datos del emisor');
    $a = FiscalContexto::disponibilidad(['usuario' => 'admin', 'id_usuario' => 1]);
    T::eq(false, $a['disponible']);
    T::eq('FACTURACION_CONFIGURACION_INCOMPLETA', $a['codigo']);
});

T::run('Una solicitud Playwright nunca usa el entorno real', function () {
    fiscal_test_config(['ARCA_ENABLED' => 'true', 'ARCA_ALLOW_REAL_EMISSION' => 'true', 'FISCAL_E2E_MOCK_ENABLED' => 'false']);
    $a = FiscalContexto::disponibilidad(['usuario' => 'pw_e2e_runner', 'id_usuario' => 9]);
    T::eq(false, $a['disponible']);
    fiscal_test_config(['FISCAL_E2E_MOCK_ENABLED' => 'true']);
    $a = FiscalContexto::disponibilidad(['usuario' => 'pw_e2e_runner', 'id_usuario' => 9]);
    T::eq('MOCK', $a['entorno']);
});

T::run('Validación de CUIT y punto de venta', function () {
    T::true(FiscalConfig::validCuit('30710976534'));
    T::true(!FiscalConfig::validCuit('30710976535'));
    T::eq(30710976534, FiscalConfig::cuit());
    T::eq(1, FiscalConfig::puntoVenta());
    fiscal_test_config(['ARCA_PUNTO_VENTA' => '0']);
    T::throws(static fn() => FiscalConfig::puntoVenta());
});

T::run('El contexto SSL conserva verify_peer y DEFAULT:!DH:!DHE', function () {
    $ssl = FiscalConfig::sslContextOptions();
    T::eq(true, $ssl['verify_peer']);
    T::eq(true, $ssl['verify_peer_name']);
    T::eq('DEFAULT:!DH:!DHE', $ssl['ciphers']);
    T::true(!str_contains(json_encode($ssl), 'SECLEVEL'));
});

T::run('Rutas privadas: no admite path traversal', function () {
    T::throws(static fn() => FiscalConfig::path('../etc/passwd'));
    T::true(str_starts_with(FiscalConfig::cacheDir(), RH_TEST_PRIVATE));
});

T::group('DNI del receptor');

T::run('Sólo DNI de 7-8 dígitos reales', function () {
    T::eq(18344341, FiscalPreparacion::dniValido('18.344.341'));
    T::eq(1234567, FiscalPreparacion::dniValido('1234567'));
    foreach ([null, '', '0', '00000000', '123', '123456789', 'ABC', '0999999'] as $value) {
        T::eq(null, FiscalPreparacion::dniValido($value), 'valor ' . var_export($value, true));
    }
});

T::group('QR fiscal');

T::run('URL del QR con especificación ARCA', function () {
    $url = FiscalQr::urlArca([
        'fecha' => '2026-12-18', 'cuit' => 30710976534, 'ptoVta' => 1, 'tipoCmp' => 11, 'nroCmp' => 1,
        'importe' => 6000, 'tipoDocRec' => 96, 'nroDocRec' => 18344341, 'codAut' => 76512345678901,
    ]);
    T::true(str_starts_with($url, 'https://www.arca.gob.ar/fe/qr/?p='));
    $json = json_decode(base64_decode(substr($url, strlen('https://www.arca.gob.ar/fe/qr/?p='))), true);
    T::eq(['ver', 'fecha', 'cuit', 'ptoVta', 'tipoCmp', 'nroCmp', 'importe', 'moneda', 'ctz', 'tipoDocRec', 'nroDocRec', 'tipoCodAut', 'codAut'], array_keys($json));
    T::eq('E', $json['tipoCodAut']);
    T::eq('PES', $json['moneda']);
});

T::run('Matriz QR con tamaño de versión válido', function () {
    $matrix = FiscalQr::matrix(str_repeat('A', 300));
    $size = count($matrix);
    T::true(($size - 17) % 4 === 0 && $size >= 21);
    // Patrones de búsqueda en las tres esquinas.
    T::true($matrix[0][0] && $matrix[0][6] && $matrix[6][0] && !$matrix[1][1]);
    T::true($matrix[0][$size - 1] && $matrix[$size - 1][0]);
});

T::group('PDF fiscal');

$snapshotFactura = [
    'cbte_tipo' => 11, 'entorno' => 'PRODUCCION',
    'emisor' => ['razon_social' => 'EMISOR', 'domicilio' => 'CALLE 1', 'condicion_iva' => 'IVA Exento', 'inicio_actividades' => '2009-01-01', 'ingresos_brutos' => 'Exento', 'cuit' => 30710976534, 'punto_venta' => 1],
    'receptor' => ['id_socio' => 1, 'nombre' => 'SOCIO ÑANDÚ', 'doc_tipo' => 96, 'doc_nro' => 18344341, 'condicion_iva' => 'Consumidor Final', 'domicilio' => 'X'],
    'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'condicion_venta' => 'Contado', 'medio_pago' => 'EFECTIVO',
    'lineas' => [['codigo' => 'P1-2026', 'descripcion' => 'Cuota social', 'monto_base' => '6000.00', 'porcentaje_descuento' => null, 'importe' => '6000.00']],
    'importe_total' => '6000.00',
];

T::run('PDF válido, determinista y con datos de autorización', function () use ($snapshotFactura) {
    $auth = ['numero' => 7, 'fecha' => '2026-12-18', 'cae' => '76512345678901', 'cae_vto' => '2026-12-28'];
    $a = FiscalPdf::render($snapshotFactura, $auth);
    $b = FiscalPdf::render($snapshotFactura, $auth);
    T::true(FiscalPdf::isValidPdf($a));
    T::eq(hash('sha256', $a), hash('sha256', $b), 'El PDF debe ser determinista');
    T::true(str_contains($a, 'Factura C 00001-00000007'));
});

T::run('No genera PDF fiscal sin CAE (no autorizado)', function () use ($snapshotFactura) {
    T::throws(static fn() => FiscalPdf::render($snapshotFactura, ['numero' => 1, 'fecha' => '2026-12-18', 'cae' => '', 'cae_vto' => '2026-12-28']));
    T::throws(static fn() => FiscalPdf::render($snapshotFactura, ['numero' => 1, 'fecha' => '2026-12-18', 'cae' => '123', 'cae_vto' => '2026-12-28']));
});

T::run('Validador de PDF rechaza contenido no PDF', function () {
    T::eq(false, FiscalPdf::isValidPdf('<html>no</html>'));
    T::eq(false, FiscalPdf::isValidPdf(str_repeat('x', 1000)));
});

T::group('Almacenamiento R2 (S3 SigV4)');

T::run('Firma SigV4 coincide con el vector oficial de AWS', function () {
    $storage = new R2Storage([
        'endpoint' => 'https://examplebucket.s3.amazonaws.com', 'access_key' => 'AKIAIOSFODNN7EXAMPLE',
        'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'bucket' => 'x', 'prefix' => 'f', 'region' => 'us-east-1',
    ]);
    $headers = $storage->sign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', '/test.txt', '', ['range' => 'bytes=0-9'], gmmktime(0, 0, 0, 5, 24, 2013));
    T::true(str_ends_with($headers['authorization'], 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41'), $headers['authorization']);
});

T::run('Claves deterministas, sin datos personales y a prueba de traversal', function () {
    T::eq('facturacion/facturas_c/2026/12/FC-00001-00000001.pdf', FiscalStorageKeys::build('PRODUCCION', 11, 1, 1, '2026-12-18'));
    T::eq('facturacion/notas_credito_c/2027/01/NCC-00001-00000042.pdf', FiscalStorageKeys::build('PRODUCCION', 13, 1, 42, '2027-01-02'));
    T::eq('facturacion/e2e_mock/facturas_c/2026/12/FC-00001-00000001.pdf', FiscalStorageKeys::build('MOCK', 11, 1, 1, '2026-12-18'));
    foreach (['facturacion/../x.pdf', '/etc/passwd', 'facturacion/facturas_c/2026/12/FC-1-1.pdf', 'otra/cosa.pdf'] as $key) {
        T::throws(static fn() => FiscalStorageKeys::assertValid($key));
    }
});

T::run('Subida idempotente: no sobrescribe un documento distinto', function () {
    $objects = [];
    $http = function (string $method, string $url, array $headers, ?string $body) use (&$objects): array {
        $key = $url;
        if ($method === 'HEAD') {
            return isset($objects[$key])
                ? ['status' => 200, 'headers' => ['content-length' => (string)strlen($objects[$key]['body']), 'x-amz-meta-sha256' => $objects[$key]['sha']], 'body' => '']
                : ['status' => 404, 'headers' => [], 'body' => ''];
        }
        if ($method === 'PUT') {
            if (isset($objects[$key]) && ($headers['if-none-match'] ?? '') === '*') return ['status' => 412, 'headers' => [], 'body' => ''];
            $objects[$key] = ['body' => $body, 'sha' => $headers['x-amz-meta-sha256']];
            return ['status' => 200, 'headers' => [], 'body' => ''];
        }
        return isset($objects[$key]) ? ['status' => 200, 'headers' => [], 'body' => $objects[$key]['body']] : ['status' => 404, 'headers' => [], 'body' => ''];
    };
    $storage = new R2Storage(FiscalConfig::r2(), $http);
    $key = 'facturacion/facturas_c/2026/12/FC-00001-00000001.pdf';
    $pdf = '%PDF-1.4 contenido A';
    $storage->put($key, $pdf, hash('sha256', $pdf));
    $storage->put($key, $pdf, hash('sha256', $pdf)); // reintento idéntico: OK
    T::eq(1, count($objects));
    $other = '%PDF-1.4 contenido B';
    T::throws(static fn() => $storage->put($key, $other, hash('sha256', $other)), 'DOCUMENTO_CONFLICTO');
    T::eq($pdf, $storage->get($key));
    T::throws(static fn() => $storage->put($key, $pdf, hash('sha256', 'otro')), 'DOCUMENTO_INTEGRIDAD');
});

T::run('Error HTTP de R2 se informa sin datos sensibles', function () {
    $storage = new R2Storage(FiscalConfig::r2(), static fn() => ['status' => 403, 'headers' => [], 'body' => 'AccessDenied']);
    $error = T::throws(static fn() => $storage->head('facturacion/facturas_c/2026/12/FC-00001-00000001.pdf'), 'DOCUMENTO_ALMACENAMIENTO');
    T::true(!str_contains($error->getMessage(), 'AKIDEXAMPLE'));
});

T::group('WSAA y cache de tickets');

T::run('TRA solicita el servicio wsfe con ventana de validez', function () {
    $wsaa = new ArcaWsaa('PRODUCCION', 30710976534, static fn() => '');
    $tra = $wsaa->construirTra(1766000000);
    T::true(str_contains($tra, '<service>wsfe</service>'));
    T::true(str_contains($tra, '<uniqueId>1766000000</uniqueId>'));
});

T::run('Respuesta alreadyAuthenticated se detecta', function () {
    $fault = '<?xml version="1.0"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><soapenv:Fault><faultcode xmlns:ns1="http://xml.apache.org/axis/">ns1:coe.alreadyAuthenticated</faultcode><faultstring>El CEE ya posee un TA valido para el acceso al WSN solicitado</faultstring></soapenv:Fault></soapenv:Body></soapenv:Envelope>';
    T::throws(static fn() => ArcaWsaa::parsearRespuesta($fault));
    try {
        ArcaWsaa::parsearRespuesta($fault);
    } catch (FiscalWsaaAlreadyAuthenticated) {
        return;
    }
    throw new RuntimeException('Debía lanzar FiscalWsaaAlreadyAuthenticated');
});

/** Certificado y clave de prueba autogenerados (nunca reales). */
function fiscal_test_certificate(): void
{
    $dir = RH_TEST_PRIVATE . '/arca';
    if (is_file("{$dir}/rhnegativo.crt")) return;
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $csr = openssl_csr_new(['commonName' => 'rh-test'], $key);
    $cert = openssl_csr_sign($csr, null, $key, 1);
    openssl_x509_export_to_file($cert, "{$dir}/rhnegativo.crt");
    openssl_pkey_export_to_file($key, "{$dir}/rhnegativo.key");
    chmod("{$dir}/rhnegativo.key", 0600);
}

function fiscal_wsaa_ok_response(int $expira): string
{
    $ticket = '<?xml version="1.0" encoding="UTF-8"?><loginTicketResponse version="1.0"><header><expirationTime>'
        . date('c', $expira) . '</expirationTime></header><credentials><token>TOKEN-' . $expira . '</token><sign>SIGN</sign></credentials></loginTicketResponse>';
    return '<?xml version="1.0"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><loginCmsResponse><loginCmsReturn>'
        . htmlspecialchars($ticket, ENT_XML1) . '</loginCmsReturn></loginCmsResponse></soapenv:Body></soapenv:Envelope>';
}

T::run('Firma CMS real con openssl y reutilización del ticket (una sola solicitud)', function () {
    fiscal_test_certificate();
    @unlink(FiscalConfig::cacheDir() . '/ta_produccion_30710976534_wsfe.json');
    $calls = 0;
    $wsaa = new ArcaWsaa('PRODUCCION', 30710976534, function (string $url, string $xml) use (&$calls) {
        $calls++;
        T::true(str_contains($xml, '<wsaa:in0>'), 'Debe enviar el CMS');
        preg_match('#<wsaa:in0>(.*)</wsaa:in0>#s', $xml, $m);
        T::true(base64_decode($m[1], true) !== false, 'CMS en base64');
        return fiscal_wsaa_ok_response(time() + 43200);
    });
    $first = $wsaa->credenciales();
    $second = (new ArcaWsaa('PRODUCCION', 30710976534, static fn() => throw new RuntimeException('no debía llamar')))->credenciales();
    T::eq(1, $calls);
    T::eq($first['token'], $second['token']);
    $perms = fileperms(FiscalConfig::cacheDir() . '/ta_produccion_30710976534_wsfe.json') & 0777;
    T::eq(0600, $perms, 'Permisos de la cache');
    $log = (string)@file_get_contents(ini_get('error_log') ?: '/dev/null');
    T::true(!str_contains($log, $first['token']), 'El token no debe registrarse en logs');
});

T::run('Cache corrupta o de otro CUIT se descarta y se renueva', function () {
    fiscal_test_certificate();
    $file = FiscalConfig::cacheDir() . '/ta_produccion_30710976534_wsfe.json';
    file_put_contents($file, '{"token": "parcial');
    $calls = 0;
    $wsaa = new ArcaWsaa('PRODUCCION', 30710976534, function () use (&$calls) {
        $calls++;
        return fiscal_wsaa_ok_response(time() + 43200);
    });
    $wsaa->credenciales();
    T::eq(1, $calls);
    $data = json_decode((string)file_get_contents($file), true);
    $data['token'] = 'ALTERADO';
    file_put_contents($file, json_encode($data));
    $wsaa->credenciales();
    T::eq(2, $calls, 'Un archivo alterado (control inválido) debe renovarse');
});

T::run('Ticket próximo a vencer se renueva (margen)', function () {
    fiscal_test_certificate();
    @unlink(FiscalConfig::cacheDir() . '/ta_homologacion_30710976534_wsfe.json');
    $calls = 0;
    $wsaa = new ArcaWsaa('HOMOLOGACION', 30710976534, function () use (&$calls) {
        $calls++;
        return fiscal_wsaa_ok_response(time() + ($calls === 1 ? 300 : 43200));
    });
    $wsaa->credenciales();
    $wsaa->credenciales();
    T::eq(2, $calls);
});

T::run('alreadyAuthenticated sin cache: espera registrada, sin solicitudes repetidas', function () {
    fiscal_test_certificate();
    $cache = FiscalConfig::cacheDir();
    @unlink("{$cache}/ta_produccion_20111111112_wsfe.json");
    @unlink("{$cache}/ta_produccion_20111111112_wsfe.espera.json");
    $calls = 0;
    $wsaa = new ArcaWsaa('PRODUCCION', 20111111112, function () use (&$calls) {
        $calls++;
        return '<?xml version="1.0"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><soapenv:Fault><faultcode>ns1:coe.alreadyAuthenticated</faultcode><faultstring>x</faultstring></soapenv:Fault></soapenv:Body></soapenv:Envelope>';
    });
    T::throws(static fn() => $wsaa->credenciales(), 'ARCA_TA_EXISTENTE');
    T::throws(static fn() => $wsaa->credenciales(), 'ARCA_TA_EXISTENTE');
    T::eq(1, $calls, 'No debe insistir mientras dure la espera');
});

T::run('Concurrencia: varios procesos obtienen un único ticket', function () {
    if (!function_exists('pcntl_fork')) throw new RuntimeException('Esta prueba requiere pcntl.');
    fiscal_test_certificate();
    $cache = FiscalConfig::cacheDir();
    @unlink("{$cache}/ta_homologacion_20111111112_wsfe.json");
    $counter = "{$cache}/contador_wsaa.txt";
    file_put_contents($counter, '');
    $pids = [];
    for ($i = 0; $i < 5; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $wsaa = new ArcaWsaa('HOMOLOGACION', 20111111112, function () use ($counter) {
                file_put_contents($counter, "x", FILE_APPEND | LOCK_EX);
                usleep(300000);
                return fiscal_wsaa_ok_response(time() + 43200);
            });
            $wsaa->credenciales();
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) pcntl_waitpid($pid, $status);
    T::eq(1, strlen((string)file_get_contents($counter)), 'Sólo una solicitud a WSAA');
});

T::group('WSFE: clasificación de respuestas');

function fake_client(FakeTransport $transport): WsfeClient
{
    return new WsfeClient($transport, null, 30710976534);
}

T::run('Autorizado con CAE', function () {
    $t = new FakeTransport();
    $t->responses['FECAESolicitar'] = ['FECAESolicitarResult' => [
        'FeCabResp' => ['Resultado' => 'A', 'Cuit' => 30710976534, 'CantReg' => 1, 'PtoVta' => 1, 'CbteTipo' => 11],
        'FeDetResp' => ['FECAEDetResponse' => [['Resultado' => 'A', 'CAE' => '76512345678901', 'CAEFchVto' => '20261228', 'CbteDesde' => 5, 'CbteFch' => '20261218']]],
    ]];
    $request = ['CbteDesde' => 5, 'CbteHasta' => 5, 'CbteFch' => '20261218', 'DocTipo' => 96, 'DocNro' => 12345678, 'Concepto' => 2];
    $t->responses['FECAESolicitar']['FECAESolicitarResult']['FeDetResp']['FECAEDetResponse'][0] += $request;
    $r = fake_client($t)->solicitarCae(1, 11, $request);
    T::eq('AUTORIZADO', $r['estado']);
    T::eq('2026-12-28', $r['cae_vto']);
});

T::run('Rechazo con observaciones', function () {
    $t = new FakeTransport();
    $t->responses['FECAESolicitar'] = ['FECAESolicitarResult' => [
        'FeCabResp' => ['Resultado' => 'R', 'Cuit' => 30710976534, 'CantReg' => 1, 'PtoVta' => 1, 'CbteTipo' => 11],
        'FeDetResp' => ['FECAEDetResponse' => [['Resultado' => 'R', 'Observaciones' => ['Obs' => [['Code' => 10015, 'Msg' => 'Doc inválido']]]]]],
    ]];
    $request = ['CbteDesde' => 5, 'CbteHasta' => 5, 'CbteFch' => '20261218', 'DocTipo' => 96, 'DocNro' => 12345678, 'Concepto' => 2];
    $t->responses['FECAESolicitar']['FECAESolicitarResult']['FeDetResp']['FECAEDetResponse'][0] += $request;
    $r = fake_client($t)->solicitarCae(1, 11, $request);
    T::eq('RECHAZADO', $r['estado']);
    T::eq(10015, $r['observaciones'][0]['codigo']);
});

T::run('10016 (numeración) no se trata como rechazo definitivo', function () {
    $t = new FakeTransport();
    $t->responses['FECAESolicitar'] = ['FECAESolicitarResult' => ['Errors' => ['Err' => [['Code' => 10016, 'Msg' => 'numero']]]]];
    T::eq('NUMERACION', fake_client($t)->solicitarCae(1, 11, ['CbteDesde' => 5])['estado']);
});

T::run('Error interno 5xx de ARCA es incierto', function () {
    $t = new FakeTransport();
    $t->responses['FECAESolicitar'] = ['FECAESolicitarResult' => ['Errors' => ['Err' => [['Code' => 501, 'Msg' => 'interno']]]]];
    T::eq('INCIERTO', fake_client($t)->solicitarCae(1, 11, ['CbteDesde' => 5])['estado']);
});

T::run('Sin respuesta: excepción de transporte (resultado incierto, sin reintento ciego)', function () {
    $t = new FakeTransport();
    T::throws(static fn() => fake_client($t)->solicitarCae(1, 11, ['CbteDesde' => 5]));
    T::eq(1, count($t->calls), 'Una sola llamada');
});

T::run('FECompConsultar: 602 significa inexistente', function () {
    $t = new FakeTransport();
    $t->responses['FECompConsultar'] = ['FECompConsultarResult' => ['Errors' => ['Err' => [['Code' => 602, 'Msg' => 'Sin Resultados']]]]];
    T::eq(null, fake_client($t)->consultar(11, 1, 3));
});

T::run('Detalle FECAEDetRequest: Factura C sin IVA y con condición del receptor', function () {
    $c = [
        'clase' => 'FACTURA', 'concepto' => 2, 'doc_tipo' => 96, 'doc_nro' => 18344341, 'importe_total' => '6000.00',
        'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'condicion_iva_receptor' => 5, 'snapshot' => '{}',
    ];
    $d = FiscalPreparacion::detalleSolicitud($c, 9, '2026-12-18');
    T::eq(9, $d['CbteDesde']);
    T::eq('20261218', $d['CbteFch']);
    T::eq(6000.0, $d['ImpTotal']);
    T::eq($d['ImpTotal'], $d['ImpNeto']);
    T::eq(0, $d['ImpIVA']);
    T::eq(5, $d['CondicionIVAReceptorId']);
    T::eq('PES', $d['MonId']);
    T::true(!isset($d['Iva']) && !isset($d['CbtesAsoc']));
});

T::run('Nota de Crédito asocia la factura original (CbtesAsoc)', function () {
    $c = [
        'clase' => 'NOTA_CREDITO', 'concepto' => 2, 'doc_tipo' => 96, 'doc_nro' => 18344341, 'importe_total' => '6000.00',
        'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'condicion_iva_receptor' => 5,
        'snapshot' => json_encode(['asociado' => ['cbte_tipo' => 11, 'punto_venta' => 1, 'numero' => 4, 'fecha' => '2026-12-17', 'cuit' => 30710976534]]),
    ];
    $d = FiscalPreparacion::detalleSolicitud($c, 1, '2026-12-18');
    T::eq(['Tipo' => 11, 'PtoVta' => 1, 'Nro' => 4, 'Cuit' => '30710976534', 'CbteFch' => '20261217'], $d['CbtesAsoc']['CbteAsoc'][0]);
});

T::run('Conciliación: un comprobante ajeno nunca coincide', function () {
    $c = [
        'clase' => 'FACTURA', 'cbte_tipo' => 11, 'punto_venta' => 1, 'doc_tipo' => 96, 'doc_nro' => 18344341,
        'fecha_cbte' => '2026-12-18', 'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'importe_total' => '6000.00', 'snapshot' => '{}',
    ];
    $found = ['cbte_tipo' => 11, 'punto_venta' => 1, 'doc_tipo' => 96, 'doc_nro' => 18344341, 'fecha' => '2026-12-18',
        'fch_serv_desde' => '2026-01-01', 'fch_serv_hasta' => '2026-02-28', 'importe_total' => 6000.0, 'resultado' => 'A'];
    T::eq([], FiscalServicio::diferencias($c, $found));
    T::eq(['doc_nro'], FiscalServicio::diferencias($c, ['doc_nro' => 99999999] + $found));
    T::eq(['importe_total'], FiscalServicio::diferencias($c, ['importe_total' => 6000.01] + $found));
});

T::run('WSDL local con endpoint de otro entorno se rechaza', function () {
    $file = RH_TEST_PRIVATE . '/test.wsdl';
    file_put_contents($file, '<definitions xmlns="http://schemas.xmlsoap.org/wsdl/" xmlns:soap="http://schemas.xmlsoap.org/wsdl/soap/"><service name="S"><port name="P" binding="b"><soap:address location="https://wswhomo.afip.gov.ar/wsfev1/service.asmx"/></port></service></definitions>');
    SoapWsfeTransport::verificarEndpointWsdl($file, 'https://wswhomo.afip.gov.ar/wsfev1/service.asmx');
    T::throws(static fn() => SoapWsfeTransport::verificarEndpointWsdl($file, 'https://servicios1.afip.gov.ar/wsfev1/service.asmx'));
});

T::run('Hash de solicitud estable e independiente del orden de claves', function () {
    $a = FiscalCobro::hashSolicitud(['b' => 1, 'a' => ['y' => 2, 'x' => 1], 'idempotency_key' => 'k1']);
    $b = FiscalCobro::hashSolicitud(['a' => ['x' => 1, 'y' => 2], 'b' => '1', 'idempotency_key' => 'k2']);
    T::eq($a, $b);
    T::throws(static fn() => FiscalCobro::claveIdempotencia('corta'), 'IDEMPOTENCIA_REQUERIDA');
});

T::group('Auditoría independiente ARCA y documentos');
T::run('Sin entorno explícito no se selecciona producción', function () {
    fiscal_test_config(['ARCA_ENTORNO' => '']);
    T::throws(static fn() => FiscalConfig::entorno());
});
T::run('Banderas simultáneas inhabilitan ambos caminos', function () {
    fiscal_test_config(['ARCA_ENABLED'=>'true', 'ARCA_ALLOW_REAL_EMISSION'=>'true','ARCA_ENTORNO'=>'PRODUCCION']);
    T::eq(false, FiscalConfig::e2eMockEnabled());
    T::eq(false, FiscalContexto::puedeProcesarEntorno('PRODUCCION'));
});
T::run('DNI con letras incrustadas no se convierte en otro documento', function () {
    T::eq(null, FiscalPreparacion::dniValido('ABC12345678'));
});
T::run('Endpoint R2 fuera del dominio esperado se rechaza', function () {
    fiscal_test_config(['R2_ENDPOINT'=>'https://account.r2.cloudflarestorage.com.invalid']);
    T::throws(static fn() => FiscalConfig::r2());
});
T::run('Consulta con 602 y error adicional no confirma ausencia', function () {
    $t = new FakeTransport();
    $t->responses['FECompConsultar'] = ['FECompConsultarResult'=>['Errors'=>['Err'=>[['Code'=>602],['Code'=>501]]]]];
    T::throws(static fn() => fake_client($t)->consultar(11, 1, 4), 'ARCA_CONSULTA');
});
T::run('Numeración de otra serie o fraccionaria se bloquea', function () {
    $t = new FakeTransport();
    foreach ([[2,11,4],[1,13,4],[1,11,'1.5'],[1,11,-1]] as [$pv,$type,$n]) {
        $t->responses['FECompUltimoAutorizado'] = ['FECompUltimoAutorizadoResult'=>['PtoVta'=>$pv,'CbteTipo'=>$type,'CbteNro'=>$n]];
        T::throws(static fn() => fake_client($t)->ultimoAutorizado(1,11));
    }
});
T::run('Error desconocido sin detalle mantiene incertidumbre', function () {
    $t = new FakeTransport();
    $t->responses['FECAESolicitar'] = ['FECAESolicitarResult'=>['Errors'=>['Err'=>[['Code'=>99999]]]]];
    T::eq('INCIERTO', fake_client($t)->solicitarCae(1,11,['CbteDesde'=>1])['estado']);
});
T::run('10016 en observaciones de rechazo conserva número para conciliar', function () {
    $t = new FakeTransport();
    $t->responses['FECAESolicitar'] = ['FECAESolicitarResult'=>['FeDetResp'=>['FECAEDetResponse'=>[
        ['Resultado'=>'R','Observaciones'=>['Obs'=>[['Code'=>10016]]]]
    ]]]];
    T::eq('NUMERACION', fake_client($t)->solicitarCae(1,11,['CbteDesde'=>1])['estado']);
});
T::run('Aprobación contradictoria no permite asociar un CAE', function () {
    $t = new FakeTransport();
    $req = ['CbteDesde'=>1,'CbteHasta'=>1,'DocTipo'=>96,'DocNro'=>12345678,'Concepto'=>2,'CbteFch'=>'20261218'];
    $cab = ['CantReg'=>1,'PtoVta'=>1,'CbteTipo'=>11,'Cuit'=>30710976534,'Resultado'=>'A'];
    $det = $req + ['Resultado'=>'A','CAE'=>'12345678901234','CAEFchVto'=>'20261228'];
    foreach ([['DocNro'=>87654321],['CbteHasta'=>2],['CbteFch'=>'20261217'],['CAEFchVto'=>'20261201'],['CAE'=>'00000000000000']] as $change) {
        $t->responses['FECAESolicitar'] = ['FECAESolicitarResult'=>['FeCabResp'=>$cab,'FeDetResp'=>['FECAEDetResponse'=>[$change+$det]]]];
        T::eq('INCIERTO', fake_client($t)->solicitarCae(1,11,$req)['estado']);
    }
});
T::run('Conciliación incluye número, concepto, IVA, vencimiento y moneda', function () {
    $c = ['clase'=>'FACTURA','numero'=>5,'concepto'=>2,'moneda'=>'PES','condicion_iva_receptor'=>5,'fch_vto_pago'=>'2026-12-18',
        'cbte_tipo'=>11,'punto_venta'=>1,'doc_tipo'=>96,'doc_nro'=>12345678,'fecha_cbte'=>'2026-12-18',
        'fch_serv_desde'=>'2026-01-01','fch_serv_hasta'=>'2026-02-28','importe_total'=>'100.00'];
    $remote = $c + ['hasta'=>5,'cotizacion'=>1,'neto'=>100,'vto_pago'=>'2026-12-18','emision_tipo'=>'CAE','cae_vto'=>'2026-12-28',
        'cae'=>'12345678901234','resultado'=>'A','fecha'=>'2026-12-18'];
    T::eq([], FiscalServicio::diferencias($c,$remote));
    foreach (['numero','concepto','moneda','condicion_iva_receptor','hasta','neto','vto_pago','cotizacion','emision_tipo'] as $field) {
        T::true(in_array($field,FiscalServicio::diferencias($c,[$field=>'999']+$remote),true));
    }
});
T::run('El PDF no puede cambiar receptor, total ni suma de líneas', function () use ($snapshotFactura) {
    $c = ['cuit_emisor'=>30710976534,'punto_venta'=>1,'doc_tipo'=>96,'doc_nro'=>18344341,'id_socio_receptor'=>1]+$snapshotFactura;
    FiscalServicio::validarSnapshot($c,$snapshotFactura);
    foreach ([['doc_nro'=>12345678],['importe_total'=>'5000.00']] as $change) {
        T::throws(static fn() => FiscalServicio::validarSnapshot($change+$c,$snapshotFactura), 'SNAPSHOT_INVALIDO');
    }
    $snapshotFactura['lineas'][0]['importe']='1.00';
    T::throws(static fn() => FiscalServicio::validarSnapshot($c,$snapshotFactura), 'SNAPSHOT_INVALIDO');
});
T::run('Intención fiscal inválida nunca degrada a cobro sin factura', function () {
    T::eq(false, FiscalCobro::solicitado([]));
    T::eq(false, FiscalCobro::solicitado(['facturar'=>false]));
    T::eq(true, FiscalCobro::solicitado(['facturar'=>true]));
    foreach ([null, 'ambiguo', [], 2] as $bad) T::throws(static fn() => FiscalCobro::solicitado(['facturar'=>$bad]), 'FACTURAR_INVALIDO');
});
