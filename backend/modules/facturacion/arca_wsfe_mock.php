<?php
declare(strict_types=1);

final class FiscalMockConstantes
{
    /** CUIT ficticio con dígito verificador válido. Nunca se envía a ARCA. */
    public const CUIT = 20111111112;
    public const PUNTO_VENTA = 1;

    public static function emisor(): array
    {
        return [
            'razon_social' => 'EMISOR DE PRUEBA RH NEGATIVO',
            'domicilio' => 'DOMICILIO DE PRUEBA',
            'condicion_iva' => 'CONDICIÓN DE PRUEBA',
            'inicio_actividades' => '2000-01-01',
            'ingresos_brutos' => 'PRUEBA',
            'cuit' => self::CUIT,
            'punto_venta' => self::PUNTO_VENTA,
        ];
    }
}

/**
 * Simulación de WSFEv1 para testing (entorno MOCK).
 *
 * Persiste un "libro" propio en fe_mock_arca para que la conciliación
 * (FECompConsultar / FECompUltimoAutorizado) funcione entre solicitudes,
 * exactamente igual que con ARCA real. Aplica las validaciones relevantes:
 * numeración correlativa (10016), condición IVA del receptor obligatoria,
 * importes positivos y asociación de Notas de Crédito.
 */
final class MockWsfeTransport implements WsfeTransport
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function call(string $method, array $params): array
    {
        return match ($method) {
            'FEDummy' => ['FEDummyResult' => ['AppServer' => 'OK', 'DbServer' => 'OK', 'AuthServer' => 'OK']],
            'FEParamGetPtosVenta' => ['FEParamGetPtosVentaResult' => ['ResultGet' => ['PtoVenta' => [
                ['Nro' => FiscalMockConstantes::PUNTO_VENTA, 'EmisionTipo' => 'CAE', 'Bloqueado' => 'N', 'FchBaja' => 'NULL'],
            ]]]],
            'FECompUltimoAutorizado' => ['FECompUltimoAutorizadoResult' => [
                'PtoVta' => (int)$params['PtoVta'],
                'CbteTipo' => (int)$params['CbteTipo'],
                'CbteNro' => $this->ultimo((int)$params['PtoVta'], (int)$params['CbteTipo']),
            ]],
            'FECompConsultar' => ['FECompConsultarResult' => $this->consultar($params['FeCompConsReq'] ?? [])],
            'FECAESolicitar' => ['FECAESolicitarResult' => $this->solicitar($params['FeCAEReq'] ?? [])],
            default => throw new FiscalTransportException("Método simulado no soportado: {$method}"),
        };
    }

    private function ultimo(int $pv, int $tipo): int
    {
        $statement = $this->db->prepare(
            'SELECT COALESCE(MAX(numero), 0) FROM fe_mock_arca WHERE cuit = ? AND punto_venta = ? AND cbte_tipo = ?'
        );
        $statement->execute([FiscalMockConstantes::CUIT, $pv, $tipo]);
        return (int)$statement->fetchColumn();
    }

    private function consultar(array $request): array
    {
        $statement = $this->db->prepare(
            'SELECT * FROM fe_mock_arca WHERE cuit = ? AND punto_venta = ? AND cbte_tipo = ? AND numero = ? LIMIT 1'
        );
        $statement->execute([
            FiscalMockConstantes::CUIT,
            (int)($request['PtoVta'] ?? 0),
            (int)($request['CbteTipo'] ?? 0),
            (int)($request['CbteNro'] ?? 0),
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (FiscalContexto::escenario('MOCK') === 'LECTURA_DEMORADA') $row = false;
        if (!$row) return ['Errors' => ['Err' => [['Code' => 602, 'Msg' => 'Sin Resultados']]]];
        $data = json_decode((string)$row['datos'], true) ?: [];
        return ['ResultGet' => $data + [
            'CbteTipo' => (int)$row['cbte_tipo'],
            'PtoVta' => (int)$row['punto_venta'],
            'CbteDesde' => (int)$row['numero'],
            'CbteHasta' => (int)$row['numero'],
            'Resultado' => 'A',
            'CodAutorizacion' => (string)$row['cae'],
            'EmisionTipo' => 'CAE',
            'FchVto' => str_replace('-', '', (string)$row['cae_vto']),
        ]];
    }

    private function solicitar(array $request): array
    {
        $cab = $request['FeCabReq'] ?? [];
        $det = $request['FeDetReq']['FECAEDetRequest'][0] ?? [];
        $pv = (int)($cab['PtoVta'] ?? 0);
        $tipo = (int)($cab['CbteTipo'] ?? 0);
        $numero = (int)($det['CbteDesde'] ?? 0);
        $escenario = FiscalContexto::escenario(FiscalConfig::ENTORNO_MOCK);

        if ($escenario === 'TIMEOUT_SIN_PROCESAR') {
            throw new FiscalSinEnvio('Timeout simulado antes de que ARCA procese la solicitud.');
        }

        $startedTransaction = !$this->db->inTransaction();
        if ($startedTransaction) $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare(
                'SELECT COALESCE(MAX(numero), 0) FROM fe_mock_arca
                 WHERE cuit = ? AND punto_venta = ? AND cbte_tipo = ? FOR UPDATE'
            );
            $lock->execute([FiscalMockConstantes::CUIT, $pv, $tipo]);
            $ultimo = (int)$lock->fetchColumn();

            if ($escenario === 'NUMERO_AJENO') {
                // Otro sistema autoriza ese número con datos distintos y la
                // respuesta a nuestra solicitud se pierde.
                $foreign = $det;
                $foreign['DocNro'] = 99999999;
                $foreign['ImpTotal'] = 1.23;
                $this->registrar($pv, $tipo, $numero, $foreign);
                if ($startedTransaction) $this->db->commit();
                throw new FiscalTransportException('Timeout simulado: el número fue utilizado por otro emisor.');
            }

            $errors = [];
            if ($numero !== $ultimo + 1 || (int)($det['CbteHasta'] ?? 0) !== $numero) {
                $errors[] = ['Code' => 10016, 'Msg' => 'El numero o fecha del comprobante no se corresponde con el proximo a autorizar.'];
            }
            if ($errors !== []) {
                if ($startedTransaction) $this->db->commit();
                return [
                    'FeCabResp' => ['Cuit' => FiscalMockConstantes::CUIT, 'CantReg' => 1, 'Resultado' => 'R', 'CbteTipo' => $tipo, 'PtoVta' => $pv],
                    'Errors' => ['Err' => $errors],
                ];
            }

            $observations = $this->validar($tipo, $det);
            if ($escenario === 'RECHAZO_PRIMERO') {
                FiscalContexto::definirEscenario(null);
                $escenario = 'RECHAZO';
            }
            if ($escenario === 'RECHAZO') {
                $observations[] = ['Code' => 10000, 'Msg' => 'Rechazo simulado por ARCA.'];
            }
            if ($observations !== []) {
                if ($startedTransaction) $this->db->commit();
                return [
                    'FeCabResp' => ['Cuit' => FiscalMockConstantes::CUIT, 'CantReg' => 1, 'Resultado' => 'R', 'CbteTipo' => $tipo, 'PtoVta' => $pv],
                    'FeDetResp' => ['FECAEDetResponse' => [[
                        'Concepto' => (int)($det['Concepto'] ?? 0),
                        'DocTipo' => (int)($det['DocTipo'] ?? 0),
                        'DocNro' => (int)($det['DocNro'] ?? 0),
                        'CbteDesde' => $numero,
                        'CbteHasta' => $numero,
                        'CbteFch' => (string)($det['CbteFch'] ?? ''),
                        'Resultado' => 'R',
                        'Observaciones' => ['Obs' => $observations],
                    ]]],
                ];
            }

            [$cae, $vto] = $this->registrar($pv, $tipo, $numero, $det);
            if ($startedTransaction) $this->db->commit();
        } catch (Throwable $error) {
            if ($startedTransaction && $this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }

        if (in_array($escenario, ['TIMEOUT_AUTORIZADO','LECTURA_DEMORADA'],true)) {
            throw new FiscalTransportException('Timeout simulado después de la autorización.');
        }

        return [
            'FeCabResp' => ['Cuit' => FiscalMockConstantes::CUIT, 'CantReg' => 1, 'Resultado' => 'A', 'CbteTipo' => $tipo, 'PtoVta' => $pv, 'FchProceso' => date('YmdHis')],
            'FeDetResp' => ['FECAEDetResponse' => [[
                'Concepto' => (int)$det['Concepto'],
                'DocTipo' => (int)$det['DocTipo'],
                'DocNro' => (int)$det['DocNro'],
                'CbteDesde' => $numero,
                'CbteHasta' => $numero,
                'CbteFch' => (string)$det['CbteFch'],
                'Resultado' => 'A',
                'CAE' => $cae,
                'CAEFchVto' => str_replace('-', '', $vto),
            ]]],
        ];
    }

    /** @return array<int,array{Code:int,Msg:string}> */
    private function validar(int $tipo, array $det): array
    {
        $obs = [];
        if (!in_array($tipo, [FiscalConfig::CBTE_FACTURA_C, FiscalConfig::CBTE_NOTA_CREDITO_C], true)) {
            $obs[] = ['Code' => 10007, 'Msg' => 'Tipo de comprobante no habilitado.'];
        }
        if (!isset($det['CondicionIVAReceptorId'])) {
            $obs[] = ['Code' => 10242, 'Msg' => 'CondicionIVAReceptorId es obligatorio.'];
        }
        if ((float)($det['ImpTotal'] ?? 0) <= 0 || abs((float)$det['ImpTotal'] - (float)($det['ImpNeto'] ?? -1)) > 0.001) {
            $obs[] = ['Code' => 10048, 'Msg' => 'Importes inconsistentes.'];
        }
        if ((int)($det['Concepto'] ?? 0) === 2) {
            foreach (['FchServDesde', 'FchServHasta', 'FchVtoPago'] as $field) {
                if (!preg_match('/^\d{8}$/', (string)($det[$field] ?? ''))) {
                    $obs[] = ['Code' => 10035, 'Msg' => "{$field} es obligatorio para servicios."];
                }
            }
        }
        if ((int)($det['DocTipo'] ?? 0) !== 96 || !preg_match('/^\d{7,8}$/', (string)($det['DocNro'] ?? ''))) {
            $obs[] = ['Code' => 10015, 'Msg' => 'Documento del receptor inválido.'];
        }
        if ($tipo === FiscalConfig::CBTE_NOTA_CREDITO_C) {
            $asoc = $det['CbtesAsoc']['CbteAsoc'][0] ?? null;
            if (!is_array($asoc)) {
                $obs[] = ['Code' => 10151, 'Msg' => 'La Nota de Crédito requiere comprobante asociado.'];
            } else {
                $statement = $this->db->prepare(
                    'SELECT datos FROM fe_mock_arca WHERE cuit = ? AND punto_venta = ? AND cbte_tipo = ? AND numero = ? LIMIT 1'
                );
                $statement->execute([
                    (int)($asoc['Cuit'] ?? 0),
                    (int)($asoc['PtoVta'] ?? 0),
                    (int)($asoc['Tipo'] ?? 0),
                    (int)($asoc['Nro'] ?? 0),
                ]);
                $original = $statement->fetchColumn();
                $originalData = $original === false ? null : json_decode((string)$original, true);
                if (!is_array($originalData)) {
                    $obs[] = ['Code' => 10153, 'Msg' => 'El comprobante asociado no existe.'];
                } elseif ((float)$det['ImpTotal'] > (float)$originalData['ImpTotal'] + 0.001) {
                    $obs[] = ['Code' => 10154, 'Msg' => 'El importe supera al del comprobante asociado.'];
                }
            }
        }
        return $obs;
    }

    /** @return array{0:string,1:string} */
    private function registrar(int $pv, int $tipo, int $numero, array $det): array
    {
        $cae = '7' . str_pad((string)random_int(0, 9999999999999), 13, '0', STR_PAD_LEFT);
        $vto = date('Y-m-d', strtotime('+10 days'));
        $statement = $this->db->prepare(
            'INSERT INTO fe_mock_arca (cuit, punto_venta, cbte_tipo, numero, datos, cae, cae_vto)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            FiscalMockConstantes::CUIT,
            $pv,
            $tipo,
            $numero,
            json_encode($det, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            $cae,
            $vto,
        ]);
        return [$cae, $vto];
    }
}
