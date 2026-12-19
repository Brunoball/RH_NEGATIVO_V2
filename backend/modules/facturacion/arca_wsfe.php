<?php
declare(strict_types=1);

require_once __DIR__ . '/arca_wsaa.php';

interface WsfeTransport
{
    /** Ejecuta un método WSFEv1 y devuelve la respuesta como array asociativo. */
    public function call(string $method, array $params): array;
}

/**
 * Transporte real: SoapClient con el WSDL local y el contexto TLS comprobado
 * en Hostinger (verify_peer/verify_peer_name activos, ciphers DEFAULT:!DH:!DHE).
 */
final class SoapWsfeTransport implements WsfeTransport
{
    private ?SoapClient $client = null;

    public function __construct(private readonly string $entorno)
    {
    }

    public function call(string $method, array $params): array
    {
        $client = $this->client();
        $previous = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', (string)FiscalConfig::responseTimeout());
        try {
            $result = $client->__soapCall($method, [$params]);
        } catch (SoapFault $fault) {
            // Mensaje técnico sólo para el log; nunca llega al usuario.
            error_log(sprintf('[facturacion][wsfe] %s falló: %s', $method, 'SoapFault'));
            throw new FiscalTransportException("Falla de comunicación con WSFE ({$method}).", 0, $fault);
        } finally {
            ini_set('default_socket_timeout', (string)$previous);
        }
        $decoded = json_decode((string)json_encode($result), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function client(): SoapClient
    {
        if ($this->client !== null) return $this->client;
        if (!extension_loaded('soap')) {
            throw new FiscalException('La extensión SOAP de PHP no está disponible.', 'FACTURACION_CONFIGURACION_INCOMPLETA', 503);
        }
        $wsdl = FiscalConfig::wsdlPath();
        $endpoint = FiscalConfig::endpoint('wsfe', $this->entorno);
        self::verificarEndpointWsdl($wsdl, $endpoint);

        try {
            $this->client = new SoapClient($wsdl, [
                'exceptions' => true,
                'cache_wsdl' => WSDL_CACHE_NONE,
                'connection_timeout' => FiscalConfig::connectTimeout(),
                'location' => $endpoint,
                'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
                'trace' => false,
                'stream_context' => stream_context_create(['ssl' => FiscalConfig::sslContextOptions(), 'http' => ['max_redirects' => 0, 'timeout' => FiscalConfig::responseTimeout()]]),
            ]);
        } catch (SoapFault $fault) {
            error_log('[facturacion][wsfe] No se pudo inicializar SoapClient: ' . 'SoapFault');
            throw new FiscalTransportException('No se pudo inicializar el cliente WSFE.', 0, $fault);
        }
        return $this->client;
    }

    /** El WSDL local debe apuntar al mismo host que el entorno configurado. */
    public static function verificarEndpointWsdl(string $wsdlFile, string $endpoint): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument();
            if (!is_readable($wsdlFile) || !$dom->load($wsdlFile, LIBXML_NONET)) {
                throw new FiscalException('No se pudo leer el WSDL local de WSFEv1.', 'FACTURACION_CONFIGURACION_INCOMPLETA', 503);
            }
            $expectedHost = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
            $found = false;
            foreach ($dom->getElementsByTagNameNS('*', 'address') as $address) {
                $location = (string)$address->getAttribute('location');
                if ($location === '') continue;
                $found = true;
                if (strtolower((string)parse_url($location, PHP_URL_HOST)) !== $expectedHost) {
                    throw new FiscalException(
                        'El WSDL local de WSFEv1 no corresponde al entorno ARCA configurado.',
                        'FACTURACION_CONFIGURACION_INCOMPLETA',
                        503
                    );
                }
            }
            if (!$found) {
                throw new FiscalException('El WSDL local de WSFEv1 no declara un endpoint.', 'FACTURACION_CONFIGURACION_INCOMPLETA', 503);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}

/**
 * Cliente WSFEv1 de alto nivel. Normaliza las respuestas y aplica la
 * autenticación WSAA. No decide estados fiscales: eso es tarea del servicio.
 */
final class WsfeClient
{
    private const CODIGOS_AUTENTICACION = [600, 601];
    private const CODIGO_SIN_RESULTADOS = 602;

    public function __construct(
        private readonly WsfeTransport $transport,
        private readonly ?ArcaWsaa $wsaa,
        private readonly int $cuit
    ) {
    }

    public static function crear(string $entorno, ?PDO $db = null): self
    {
        if ($entorno === FiscalConfig::ENTORNO_MOCK) {
            if ($db === null) throw new LogicException('El transporte simulado requiere base de datos.');
            return new self(new MockWsfeTransport($db), null, FiscalMockConstantes::CUIT);
        }
        $cuit = FiscalConfig::cuit();
        return new self(new SoapWsfeTransport($entorno), new ArcaWsaa($entorno, $cuit), $cuit);
    }

    public function cuit(): int
    {
        return $this->cuit;
    }

    private function auth(): array
    {
        if ($this->wsaa === null) return ['Token' => 'MOCK', 'Sign' => 'MOCK', 'Cuit' => $this->cuit];
        $credentials = $this->wsaa->credenciales();
        return ['Token' => $credentials['token'], 'Sign' => $credentials['sign'], 'Cuit' => $this->cuit];
    }

    /** Llamada de consulta: ante un error de token se renueva el TA y se reintenta una vez. */
    private function consulta(string $method, array $params, string $resultKey): array
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->transport->call($method, ['Auth' => $this->auth()] + $params);
            $result = $response[$resultKey] ?? [];
            $errors = self::errores($result);
            if ($attempt === 0 && $this->wsaa !== null && self::contieneCodigo($errors, self::CODIGOS_AUTENTICACION)) {
                $this->wsaa->invalidar();
                continue;
            }
            return $result;
        }
        return [];
    }

    public function dummy(): array
    {
        $response = $this->transport->call('FEDummy', []);
        $result = $response['FEDummyResult'] ?? [];
        return [
            'app' => (string)($result['AppServer'] ?? ''),
            'db' => (string)($result['DbServer'] ?? ''),
            'auth' => (string)($result['AuthServer'] ?? ''),
        ];
    }

    /** @return array<int,array{nro:int,emision_tipo:string,bloqueado:string,fch_baja:string}> */
    public function puntosVenta(): array
    {
        $result = $this->consulta('FEParamGetPtosVenta', [], 'FEParamGetPtosVentaResult');
        $errors = self::errores($result);
        if ($errors !== [] && !self::contieneCodigo($errors, [self::CODIGO_SIN_RESULTADOS])) {
            throw new FiscalException('ARCA no permitió consultar los puntos de venta.', 'ARCA_CONSULTA', 502, ['errores' => $errors]);
        }
        $items = $result['ResultGet']['PtoVenta'] ?? [];
        return array_map(static fn(array $item): array => [
            'nro' => (int)($item['Nro'] ?? 0),
            'emision_tipo' => (string)($item['EmisionTipo'] ?? ''),
            'bloqueado' => (string)($item['Bloqueado'] ?? ''),
            'fch_baja' => (string)($item['FchBaja'] ?? ''),
        ], is_array($items) ? array_values($items) : []);
    }

    public function ultimoAutorizado(int $puntoVenta, int $tipo): int
    {
        $result = $this->consulta(
            'FECompUltimoAutorizado',
            ['PtoVta' => $puntoVenta, 'CbteTipo' => $tipo],
            'FECompUltimoAutorizadoResult'
        );
        $errors = self::errores($result);
        if ($errors !== []) {
            throw new FiscalException('ARCA no informó el último comprobante autorizado.', 'ARCA_CONSULTA', 502, ['errores' => $errors]);
        }
        if (!preg_match('/^\d{1,8}$/D', (string)($result['CbteNro'] ?? ''))
            || (int)($result['PtoVta'] ?? 0) !== $puntoVenta || (int)($result['CbteTipo'] ?? 0) !== $tipo) {
            throw new FiscalTransportException('Respuesta incompleta de FECompUltimoAutorizado.');
        }
        return (int)$result['CbteNro'];
    }

    /**
     * Consulta un comprobante. Devuelve null sólo si ARCA confirma que no existe.
     * @return array<string,mixed>|null
     */
    public function consultar(int $tipo, int $puntoVenta, int $numero): ?array
    {
        $result = $this->consulta(
            'FECompConsultar',
            ['FeCompConsReq' => ['CbteTipo' => $tipo, 'CbteNro' => $numero, 'PtoVta' => $puntoVenta]],
            'FECompConsultarResult'
        );
        $errors = self::errores($result);
        if ($errors !== []) {
            if (count($errors) === 1 && !isset($result['ResultGet']) && self::contieneCodigo($errors, [self::CODIGO_SIN_RESULTADOS])) return null;
            throw new FiscalException('ARCA no permitió consultar el comprobante.', 'ARCA_CONSULTA', 502, ['errores' => $errors]);
        }
        $get = $result['ResultGet'] ?? null;
        if (!is_array($get)) throw new FiscalTransportException('Respuesta incompleta de FECompConsultar.');
        $asoc = $get['CbtesAsoc']['CbteAsoc'] ?? [];
        return [
            'cbte_tipo' => (int)($get['CbteTipo'] ?? 0),
            'punto_venta' => (int)($get['PtoVta'] ?? 0),
            'numero' => (int)($get['CbteDesde'] ?? 0),
            'hasta' => (int)($get['CbteHasta'] ?? 0),
            'moneda' => (string)($get['MonId'] ?? ''),
            'cotizacion' => (float)($get['MonCotiz'] ?? 0),
            'neto' => $get['ImpNeto'] ?? null,
            'vto_pago' => self::fechaIso((string)($get['FchVtoPago'] ?? '')),
            'concepto' => (int)($get['Concepto'] ?? 0),
            'doc_tipo' => (int)($get['DocTipo'] ?? 0),
            'doc_nro' => (int)($get['DocNro'] ?? 0),
            'fecha' => self::fechaIso((string)($get['CbteFch'] ?? '')),
            'importe_total' => round((float)($get['ImpTotal'] ?? 0), 2),
            'fch_serv_desde' => self::fechaIso((string)($get['FchServDesde'] ?? '')),
            'fch_serv_hasta' => self::fechaIso((string)($get['FchServHasta'] ?? '')),
            'condicion_iva_receptor' => isset($get['CondicionIVAReceptorId']) ? (int)$get['CondicionIVAReceptorId'] : null,
            'resultado' => (string)($get['Resultado'] ?? ''),
            'cae' => (string)($get['CodAutorizacion'] ?? ''),
            'cae_vto' => self::fechaIso((string)($get['FchVto'] ?? '')),
            'emision_tipo' => (string)($get['EmisionTipo'] ?? ''),
            'asociados' => array_map(static fn(array $item): array => [
                'tipo' => (int)($item['Tipo'] ?? 0),
                'punto_venta' => (int)($item['PtoVta'] ?? 0),
                'numero' => (int)($item['Nro'] ?? 0),
            ], is_array($asoc) ? array_values($asoc) : []),
        ];
    }

    /**
     * Solicita CAE para un único comprobante.
     *
     * @return array{estado:string,cae:?string,cae_vto:?string,numero:int,fecha:?string,observaciones:array,errores:array,respuesta:array}
     *   estado: AUTORIZADO | RECHAZADO | NO_PROCESADO | NUMERACION | INCIERTO
     * @throws FiscalTransportException si no se obtuvo respuesta (resultado incierto)
     */
    public function solicitarCae(int $puntoVenta, int $tipo, array $detalle): array
    {
        // El fallo al obtener el TA ocurre antes de entregar la solicitud al transporte.
        try {
            $auth = $this->auth();
        } catch (FiscalException | FiscalTransportException $error) {
            throw new FiscalSinEnvio('No se obtuvo el ticket previo al envío.', 0, $error);
        }
        $response = $this->transport->call('FECAESolicitar', [
            'Auth' => $auth,
            'FeCAEReq' => [
                'FeCabReq' => ['CantReg' => 1, 'PtoVta' => $puntoVenta, 'CbteTipo' => $tipo],
                'FeDetReq' => ['FECAEDetRequest' => [$detalle]],
            ],
        ]);
        $result = $response['FECAESolicitarResult'] ?? null;
        if (!is_array($result)) throw new FiscalTransportException('Respuesta vacía de FECAESolicitar.');

        $errors = self::errores($result);
        $det = $result['FeDetResp']['FECAEDetResponse'][0] ?? null;
        $observations = [];
        if (is_array($det)) {
            foreach (($det['Observaciones']['Obs'] ?? []) as $obs) {
                $observations[] = ['codigo' => (int)($obs['Code'] ?? 0), 'mensaje' => mb_substr((string)($obs['Msg'] ?? ''), 0, 500)];
            }
        }
        $base = [
            'cae' => null,
            'cae_vto' => null,
            'numero' => (int)($detalle['CbteDesde'] ?? 0),
            'fecha' => null,
            'observaciones' => $observations,
            'errores' => $errors,
            'respuesta' => self::resumenRespuesta($result),
        ];

        if (self::contieneCodigo(array_merge($errors, $observations), [10016])) {
            return ['estado' => 'NUMERACION'] + $base;
        }
        if (is_array($det)) {
            $cab = $result['FeCabResp'] ?? [];
            if (count($result['FeDetResp']['FECAEDetResponse']) !== 1
                || ($cab['Resultado'] ?? '') !== ($det['Resultado'] ?? '')
                || (int)($cab['PtoVta'] ?? 0) !== $puntoVenta || (int)($cab['CbteTipo'] ?? 0) !== $tipo
                || (int)($cab['Cuit'] ?? 0) !== $this->cuit || (int)($cab['CantReg'] ?? 0) !== 1
                || $errors !== []) return ['estado' => 'INCIERTO'] + $base;
            foreach (['CbteDesde','CbteHasta','CbteFch','DocTipo','DocNro','Concepto'] as $field) {
                if (!isset($det[$field], $detalle[$field]) || (string)$det[$field] !== (string)$detalle[$field]) {
                    return ['estado' => 'INCIERTO'] + $base;
                }
            }
        }
        if (is_array($det) && ($det['Resultado'] ?? '') === 'A') {
            $cae = trim((string)($det['CAE'] ?? ''));
            $vto = self::fechaIso((string)($det['CAEFchVto'] ?? ''));
            if (!preg_match('/^\d{14}$/', $cae) || $vto === null || $vto < self::fechaIso((string)$detalle['CbteFch']) || $cae === '00000000000000') {
                // Aprobado sin CAE legible: se trata como incierto y se concilia.
                return ['estado' => 'INCIERTO'] + $base;
            }
            return [
                'estado' => 'AUTORIZADO',
                'cae' => $cae,
                'cae_vto' => $vto,
                'numero' => (int)($det['CbteDesde'] ?? $base['numero']),
                'fecha' => self::fechaIso((string)($det['CbteFch'] ?? '')),
            ] + $base;
        }
        if (is_array($det) && ($det['Resultado'] ?? '') === 'R' && trim((string)($det['CAE'] ?? '')) === '') {
            return ['estado' => 'RECHAZADO'] + $base;
        }
        if (count($errors) === 1 && self::contieneCodigo($errors, self::CODIGOS_AUTENTICACION)) {
            $this->wsaa?->invalidar();
            return ['estado' => 'NO_PROCESADO'] + $base;
        }
        return ['estado' => 'INCIERTO'] + $base;
    }

    /** @return array<int,array{codigo:int,mensaje:string}> */
    public static function errores(array $result): array
    {
        $items = $result['Errors']['Err'] ?? [];
        if (!is_array($items)) return [];
        if (isset($items['Code'])) $items = [$items];
        $errors = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $errors[] = ['codigo' => (int)($item['Code'] ?? 0), 'mensaje' => mb_substr((string)($item['Msg'] ?? ''), 0, 500)];
        }
        return $errors;
    }

    private static function contieneCodigo(array $errors, array $codes): bool
    {
        foreach ($errors as $error) {
            if (in_array((int)$error['codigo'], $codes, true)) return true;
        }
        return false;
    }

    private static function resumenRespuesta(array $result): array
    {
        $cab = $result['FeCabResp'] ?? [];
        $det = $result['FeDetResp']['FECAEDetResponse'][0] ?? [];
        return [
            'cab_resultado' => (string)($cab['Resultado'] ?? ''),
            'cab_fecha_proceso' => (string)($cab['FchProceso'] ?? ''),
            'det_resultado' => (string)($det['Resultado'] ?? ''),
            'det_cbte_desde' => (int)($det['CbteDesde'] ?? 0),
            'det_cbte_fch' => (string)($det['CbteFch'] ?? ''),
            'det_cae' => (string)($det['CAE'] ?? ''),
            'det_cae_vto' => (string)($det['CAEFchVto'] ?? ''),
        ];
    }

    public static function fechaArca(string $isoDate): string
    {
        return str_replace('-', '', $isoDate);
    }

    public static function fechaIso(string $arcaDate): ?string
    {
        $arcaDate = trim($arcaDate);
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $arcaDate, $m)) return null;
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
        return "{$m[1]}-{$m[2]}-{$m[3]}";
    }
}

require_once __DIR__ . '/arca_wsfe_mock.php';
