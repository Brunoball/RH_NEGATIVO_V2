<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_contexto.php';

/**
 * Cliente WSAA (LoginCms) con cache privada de Ticket de Acceso.
 *
 * - El TRA solicita el servicio "wsfe".
 * - Firma CMS con openssl_pkcs7_sign usando el certificado y la clave privada.
 * - El TA se guarda en arca/cache/ con escritura atómica (tmp + rename),
 *   permisos 600 y lock exclusivo (flock) para evitar solicitudes simultáneas.
 * - El archivo se separa por entorno, CUIT y servicio.
 * - Un archivo incompleto o corrupto se descarta de forma segura.
 * - Si WSAA responde que ya existe un TA válido (coe.alreadyAuthenticated) y
 *   no lo tenemos en cache, se registra una espera para no insistir.
 * - Token y Sign nunca se escriben en logs.
 */
final class ArcaWsaa
{
    private const SERVICE = 'wsfe';
    /** Margen antes del vencimiento del TA para renovarlo. */
    private const MARGEN_SEGUNDOS = 600;
    /** Espera ante coe.alreadyAuthenticated sin TA en cache. */
    private const ESPERA_TA_EXISTENTE = 900;

    /** @var callable|null fn(string $url, string $soapXml): string */
    private $transport;

    public function __construct(
        private readonly string $entorno,
        private readonly int $cuit,
        ?callable $transport = null
    ) {
        $this->transport = $transport;
    }

    /** @return array{token:string,sign:string,expira:int} */
    public function credenciales(): array
    {
        $cached = $this->leerCache();
        if ($cached !== null) return $cached;

        $lock = $this->abrirLock();
        try {
            // Otro proceso pudo haber renovado el TA mientras esperábamos el lock.
            $cached = $this->leerCache();
            if ($cached !== null) return $cached;

            $wait = $this->leerEspera();
            if ($wait !== null && $wait > time()) {
                throw new FiscalException(
                    'ARCA informó que ya existe un ticket de acceso vigente que no está disponible en este servidor. '
                    . 'Se reintentará automáticamente más tarde.',
                    'ARCA_TA_EXISTENTE',
                    503
                );
            }

            try {
                $ticket = $this->solicitarTicket();
            } catch (FiscalWsaaAlreadyAuthenticated) {
                $this->guardarEspera(time() + self::ESPERA_TA_EXISTENTE);
                throw new FiscalException(
                    'ARCA informó que ya existe un ticket de acceso vigente. Se reintentará automáticamente más tarde.',
                    'ARCA_TA_EXISTENTE',
                    503
                );
            }
            $this->guardarCache($ticket);
            @unlink($this->rutaEspera());
            return $ticket;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Descarta el TA (por ejemplo, ante errores 600/601/602 de autenticación). */
    public function invalidar(): void
    {
        $lock = $this->abrirLock();
        try {
            @unlink($this->rutaCache());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function claveArchivo(): string
    {
        return strtolower($this->entorno) . '_' . $this->cuit . '_' . self::SERVICE;
    }

    private function rutaCache(): string
    {
        return FiscalConfig::cacheDir() . '/ta_' . $this->claveArchivo() . '.json';
    }

    private function rutaEspera(): string
    {
        return FiscalConfig::cacheDir() . '/ta_' . $this->claveArchivo() . '.espera.json';
    }

    /** @return resource */
    private function abrirLock()
    {
        $dir = FiscalConfig::cacheDir();
        if (!is_dir($dir)) throw new FiscalException('El directorio privado de cache ARCA no existe.', 'ARCA_CACHE', 500);
        $handle = fopen($dir . '/ta_' . $this->claveArchivo() . '.lock', 'c');
        if ($handle === false) throw new FiscalException('No se pudo abrir el lock del ticket ARCA.', 'ARCA_CACHE', 500);
        @chmod($dir . '/ta_' . $this->claveArchivo() . '.lock', 0600);
        $deadline = microtime(true) + 30;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) > $deadline) {
                fclose($handle);
                throw new FiscalException('Otro proceso está renovando el ticket de ARCA. Reintentá en unos segundos.', 'ARCA_TA_OCUPADO', 503);
            }
            usleep(200000);
        }
        return $handle;
    }

    /** @return array{token:string,sign:string,expira:int}|null */
    private function leerCache(): ?array
    {
        $file = $this->rutaCache();
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $valid = is_array($data)
            && ($data['entorno'] ?? null) === $this->entorno
            && (int)($data['cuit'] ?? 0) === $this->cuit
            && ($data['servicio'] ?? null) === self::SERVICE
            && is_string($data['token'] ?? null) && $data['token'] !== ''
            && is_string($data['sign'] ?? null) && $data['sign'] !== ''
            && is_int($data['expira'] ?? null)
            && hash_equals((string)($data['control'] ?? ''), $this->control($data));
        if (!$valid) return null; // Archivo incompleto o corrupto: se ignora y se reemplaza.
        if ($data['expira'] - self::MARGEN_SEGUNDOS <= time()) return null;
        return ['token' => $data['token'], 'sign' => $data['sign'], 'expira' => $data['expira']];
    }

    private function control(array $data): string
    {
        return hash('sha256', implode('|', [
            $data['entorno'] ?? '', $data['cuit'] ?? '', $data['servicio'] ?? '',
            $data['token'] ?? '', $data['sign'] ?? '', $data['expira'] ?? '',
        ]));
    }

    private function guardarCache(array $ticket): void
    {
        $data = [
            'entorno' => $this->entorno,
            'cuit' => $this->cuit,
            'servicio' => self::SERVICE,
            'token' => $ticket['token'],
            'sign' => $ticket['sign'],
            'expira' => $ticket['expira'],
            'generado' => time(),
        ];
        $data['control'] = $this->control($data);
        $this->escribirAtomico($this->rutaCache(), (string)json_encode($data));
    }

    private function leerEspera(): ?int
    {
        $raw = @file_get_contents($this->rutaEspera());
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) && is_int($data['hasta'] ?? null) ? $data['hasta'] : null;
    }

    private function guardarEspera(int $until): void
    {
        $this->escribirAtomico($this->rutaEspera(), (string)json_encode(['hasta' => $until]));
    }

    private function escribirAtomico(string $file, string $content): void
    {
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) {
            @unlink($tmp);
            throw new FiscalException('No se pudo escribir la cache privada de ARCA.', 'ARCA_CACHE', 500);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new FiscalException('No se pudo actualizar la cache privada de ARCA.', 'ARCA_CACHE', 500);
        }
    }

    /** @return array{token:string,sign:string,expira:int} */
    private function solicitarTicket(): array
    {
        $cms = $this->firmarTra($this->construirTra());
        $envelope = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" '
            . 'xmlns:wsaa="http://wsaa.view.sua.dvadac.desein.afip.gov">'
            . '<soapenv:Header/><soapenv:Body><wsaa:loginCms><wsaa:in0>' . $cms
            . '</wsaa:in0></wsaa:loginCms></soapenv:Body></soapenv:Envelope>';

        $response = $this->post(FiscalConfig::endpoint('wsaa', $this->entorno), $envelope);
        return self::parsearRespuesta($response);
    }

    public function construirTra(?int $now = null): string
    {
        $now ??= time();
        $tz = new DateTimeZone('America/Argentina/Buenos_Aires');
        $generation = (new DateTimeImmutable('@' . ($now - 600)))->setTimezone($tz)->format('c');
        $expiration = (new DateTimeImmutable('@' . ($now + 600)))->setTimezone($tz)->format('c');
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<loginTicketRequest version="1.0"><header>'
            . '<uniqueId>' . $now . '</uniqueId>'
            . '<generationTime>' . $generation . '</generationTime>'
            . '<expirationTime>' . $expiration . '</expirationTime>'
            . '</header><service>' . self::SERVICE . '</service></loginTicketRequest>';
    }

    private function firmarTra(string $tra): string
    {
        $dir = FiscalConfig::tempDir();
        $in = tempnam($dir, 'tra');
        $out = tempnam($dir, 'cms');
        if ($in === false || $out === false) {
            throw new FiscalException('No se pudo preparar la firma del ticket ARCA.', 'ARCA_FIRMA', 500);
        }
        try {
            @chmod($in, 0600);
            @chmod($out, 0600);
            if (file_put_contents($in, $tra) !== strlen($tra)) throw new FiscalTransportException('No se pudo preparar el ticket.');
            $ok = openssl_pkcs7_sign(
                $in,
                $out,
                'file://' . FiscalConfig::certPath(),
                ['file://' . FiscalConfig::keyPath(), FiscalConfig::keyPassphrase()],
                [],
                0 // Firma no separada (equivalente a !PKCS7_DETACHED): el CMS incluye el TRA.
            );
            if (!$ok) {
                while (openssl_error_string() !== false) {
                    // Se vacía la cola de OpenSSL sin registrar detalles de la clave.
                }
                throw new FiscalException('No se pudo firmar el ticket de acceso de ARCA.', 'ARCA_FIRMA', 500);
            }
            $smime = (string)file_get_contents($out);
            $parts = preg_split("/\r?\n\r?\n/", $smime, 2);
            $body = preg_replace('/\s+/', '', (string)($parts[1] ?? ''));
            if ($body === '' || base64_decode((string)$body, true) === false) {
                throw new FiscalException('La firma CMS del ticket ARCA es inválida.', 'ARCA_FIRMA', 500);
            }
            return (string)$body;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }

    private function post(string $url, string $xml): string
    {
        if ($this->transport !== null) return (string)($this->transport)($url, $xml);

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: text/xml; charset=utf-8\r\nSOAPAction: \"\"\r\n",
                'content' => $xml,
                'timeout' => FiscalConfig::responseTimeout(),
                'follow_location' => 0,
                'ignore_errors' => true,
            ],
            'ssl' => FiscalConfig::sslContextOptions(),
        ]);
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            throw new FiscalTransportException('No se pudo conectar con WSAA.');
        }
        return $response;
    }

    /** @return array{token:string,sign:string,expira:int} */
    public static function parsearRespuesta(string $response): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument();
            if (!$dom->loadXML($response, LIBXML_NONET)) {
                throw new FiscalTransportException('WSAA devolvió una respuesta no válida.');
            }
            $fault = $dom->getElementsByTagName('faultcode')->item(0);
            if ($fault !== null) {
                $code = trim((string)$fault->textContent);
                if (str_contains($code, 'alreadyAuthenticated')) throw new FiscalWsaaAlreadyAuthenticated();
                $string = $dom->getElementsByTagName('faultstring')->item(0);
                throw new FiscalException(
                    'ARCA rechazó la autenticación del servicio de facturación.',
                    'ARCA_WSAA_RECHAZO',
                    502,
                    ['codigo_arca' => mb_substr($code, 0, 80), 'detalle' => mb_substr(trim((string)$string?->textContent), 0, 200)]
                );
            }
            $return = $dom->getElementsByTagName('loginCmsReturn')->item(0);
            if ($return === null) throw new FiscalTransportException('WSAA no devolvió un ticket de acceso.');

            $ticket = new DOMDocument();
            if (!$ticket->loadXML(trim((string)$return->textContent), LIBXML_NONET)) {
                throw new FiscalTransportException('El ticket de acceso de WSAA no es válido.');
            }
            $token = trim((string)$ticket->getElementsByTagName('token')->item(0)?->textContent);
            $sign = trim((string)$ticket->getElementsByTagName('sign')->item(0)?->textContent);
            $expiration = trim((string)$ticket->getElementsByTagName('expirationTime')->item(0)?->textContent);
            $expira = strtotime($expiration);
            if ($token === '' || $sign === '' || $expira === false) {
                throw new FiscalTransportException('El ticket de acceso de WSAA está incompleto.');
            }
            return ['token' => $token, 'sign' => $sign, 'expira' => (int)$expira];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}

final class FiscalWsaaAlreadyAuthenticated extends RuntimeException
{
}
