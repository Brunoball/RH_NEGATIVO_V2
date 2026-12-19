<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_contexto.php';

interface FiscalStorage
{
    /** Sube un objeto. Nunca sobrescribe un objeto existente con contenido distinto. */
    public function put(string $key, string $bytes, string $sha256): void;

    /** Devuelve el contenido del objeto o lanza excepción si no existe. */
    public function get(string $key): string;

    /** @return array{bytes:int,sha256:?string}|null */
    public function head(string $key): ?array;
}

/**
 * Claves deterministas, únicas y sin datos personales.
 * facturacion/facturas_c/2026/12/FC-00001-00000001.pdf
 * facturacion/notas_credito_c/2026/12/NCC-00001-00000001.pdf
 */
final class FiscalStorageKeys
{
    private const PATTERN = '#^[a-z0-9_-]{1,40}(/(homologacion|e2e_mock))?/(facturas_c|notas_credito_c)/\d{4}/\d{2}/(FC|NCC)-\d{5}-\d{8}\.pdf$#';

    public static function build(string $entorno, int $tipo, int $puntoVenta, int $numero, string $fecha): string
    {
        if ($numero < 1 || $numero > 99999999 || $puntoVenta < 1 || $puntoVenta > 99999) {
            throw new FiscalException('Numeración fiscal inválida para la clave documental.', 'DOCUMENTO_CLAVE', 500);
        }
        if (!preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $fecha, $m)) {
            throw new FiscalException('Fecha inválida para la clave documental.', 'DOCUMENTO_CLAVE', 500);
        }
        [$folder, $prefix] = match ($tipo) {
            FiscalConfig::CBTE_FACTURA_C => ['facturas_c', 'FC'],
            FiscalConfig::CBTE_NOTA_CREDITO_C => ['notas_credito_c', 'NCC'],
            default => throw new FiscalException('Tipo de comprobante no soportado.', 'DOCUMENTO_CLAVE', 500),
        };
        $base = FiscalConfig::storagePrefix();
        if ($entorno === FiscalConfig::ENTORNO_HOMOLOGACION) $base .= '/homologacion';
        if ($entorno === FiscalConfig::ENTORNO_MOCK) $base .= '/e2e_mock';
        $key = sprintf('%s/%s/%s/%s/%s-%05d-%08d.pdf', $base, $folder, $m[1], $m[2], $prefix, $puntoVenta, $numero);
        self::assertValid($key);
        return $key;
    }

    public static function assertValid(string $key): void
    {
        if (!preg_match(self::PATTERN, $key) || str_contains($key, '..')) {
            throw new FiscalException('Clave documental inválida.', 'DOCUMENTO_CLAVE', 400);
        }
    }

    public static function forEntorno(string $entorno): FiscalStorage
    {
        return $entorno === FiscalConfig::ENTORNO_MOCK ? new LocalMockStorage() : new R2Storage(FiscalConfig::r2());
    }
}

/** Cliente S3 mínimo para Cloudflare R2 (AWS Signature Version 4, región auto). */
final class R2Storage implements FiscalStorage
{
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{status:int,headers:array,body:string} */
    private $http;

    public function __construct(private readonly array $config, ?callable $http = null)
    {
        $this->http = $http;
    }

    public function put(string $key, string $bytes, string $sha256): void
    {
        FiscalStorageKeys::assertValid($key);
        if (!hash_equals($sha256, hash('sha256', $bytes))) {
            throw new FiscalException('El hash del documento no coincide con su contenido.', 'DOCUMENTO_INTEGRIDAD', 500);
        }
        $existing = $this->head($key);
        if ($existing !== null) {
            if ($existing['sha256'] === $sha256 && $existing['bytes'] === strlen($bytes)) return; // Idempotente.
            throw new FiscalException(
                'Ya existe un documento fiscal con esa clave y contenido distinto. No se sobrescribe.',
                'DOCUMENTO_CONFLICTO',
                409
            );
        }
        $response = $this->request('PUT', $key, $bytes, [
            'content-type' => 'application/pdf',
            'x-amz-meta-sha256' => $sha256,
            'if-none-match' => '*',
        ]);
        if ($response['status'] === 412) {
            // Otro proceso subió el objeto en paralelo: se valida que sea idéntico.
            $existing = $this->head($key);
            if ($existing !== null && $existing['sha256'] === $sha256) return;
            throw new FiscalException('Conflicto al almacenar el documento fiscal.', 'DOCUMENTO_CONFLICTO', 409);
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new FiscalException('No se pudo almacenar el documento fiscal.', 'DOCUMENTO_ALMACENAMIENTO', 502, ['http' => $response['status']]);
        }
        $verify = $this->head($key);
        if ($verify === null || $verify['bytes'] !== strlen($bytes) || $verify['sha256'] !== $sha256) {
            throw new FiscalException('El documento almacenado no superó la verificación de integridad.', 'DOCUMENTO_INTEGRIDAD', 502);
        }
    }

    public function get(string $key): string
    {
        FiscalStorageKeys::assertValid($key);
        $response = $this->request('GET', $key, null, []);
        if ($response['status'] === 404) throw new FiscalException('El documento fiscal no se encuentra en el almacenamiento.', 'DOCUMENTO_NO_ENCONTRADO', 404);
        if ($response['status'] !== 200) {
            throw new FiscalException('No se pudo obtener el documento fiscal.', 'DOCUMENTO_ALMACENAMIENTO', 502, ['http' => $response['status']]);
        }
        return $response['body'];
    }

    public function head(string $key): ?array
    {
        FiscalStorageKeys::assertValid($key);
        $response = $this->request('HEAD', $key, null, []);
        if ($response['status'] === 404) return null;
        if ($response['status'] !== 200) {
            throw new FiscalException('No se pudo verificar el documento fiscal.', 'DOCUMENTO_ALMACENAMIENTO', 502, ['http' => $response['status']]);
        }
        $headers = $response['headers'];
        $sha = $headers['x-amz-meta-sha256'] ?? null;
        return [
            'bytes' => (int)($headers['content-length'] ?? -1),
            'sha256' => is_string($sha) && preg_match('/^[a-f0-9]{64}$/', $sha) ? $sha : null,
        ];
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function request(string $method, string $key, ?string $body, array $extraHeaders): array
    {
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));
        $path = '/' . rawurlencode($this->config['bucket']) . '/' . $encodedKey;
        $url = $this->config['endpoint'] . $path;
        $headers = $this->sign($method, $url, $path, $body ?? '', $extraHeaders);

        if ($this->http !== null) return ($this->http)($method, $url, $headers, $body);
        return self::curl($method, $url, $headers, $body);
    }

    /** Firma AWS SigV4. Devuelve los encabezados finales (incluye Authorization). */
    public function sign(string $method, string $url, string $canonicalPath, string $body, array $extraHeaders, ?int $now = null): array
    {
        $now ??= time();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $date = gmdate('Ymd', $now);
        $host = (string)parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);
        if ($port !== null) $host .= ':' . $port;
        $payloadHash = hash('sha256', $body);

        $headers = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
        foreach ($extraHeaders as $name => $value) $headers[strtolower($name)] = trim((string)$value);
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) $canonicalHeaders .= $name . ':' . $value . "\n";
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = implode("\n", [$method, $canonicalPath, '', $canonicalHeaders, $signedHeaders, $payloadHash]);

        $scope = "{$date}/{$this->config['region']}/s3/aws4_request";
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $this->config['secret_key'], true);
        $kRegion = hash_hmac('sha256', $this->config['region'], $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->config['access_key'] . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        return $headers;
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new FiscalException('La extensión cURL no está disponible.', 'DOCUMENTO_ALMACENAMIENTO', 503);
        }
        $responseHeaders = [];
        $handle = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) $lines[] = $name . ': ' . $value;
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                return strlen($line);
            },
        ]);
        if ($body !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        $result = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($result === false) {
            error_log('[facturacion][r2] Error de red: ' . mb_substr($error, 0, 200));
            throw new FiscalException('No se pudo conectar con el almacenamiento documental.', 'DOCUMENTO_ALMACENAMIENTO', 502);
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $method === 'HEAD' ? '' : (string)$result];
    }
}

/**
 * Almacenamiento local para el entorno MOCK (testing). Escribe en la ruta
 * privada, nunca en R2: el testing no crea ni elimina documentos reales.
 */
final class LocalMockStorage implements FiscalStorage
{
    private function root(): string
    {
        $dir = FiscalConfig::tempDir() . '/e2e_mock_storage';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new FiscalException('No se pudo preparar el almacenamiento simulado.', 'DOCUMENTO_ALMACENAMIENTO', 500);
        }
        return $dir;
    }

    private function file(string $key): string
    {
        FiscalStorageKeys::assertValid($key);
        return $this->root() . '/' . str_replace('/', '__', $key);
    }

    public function put(string $key, string $bytes, string $sha256): void
    {
        FiscalContexto::fallaSimulada(FiscalConfig::ENTORNO_MOCK, 'FALLA_STORAGE');
        if (!hash_equals($sha256, hash('sha256', $bytes))) {
            throw new FiscalException('El hash del documento no coincide con su contenido.', 'DOCUMENTO_INTEGRIDAD', 500);
        }
        $file = $this->file($key);
        if (is_file($file)) {
            if (hash_file('sha256', $file) === $sha256) return;
            throw new FiscalException('Ya existe un documento con contenido distinto. No se sobrescribe.', 'DOCUMENTO_CONFLICTO', 409);
        }
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $bytes);
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    public function get(string $key): string
    {
        $file = $this->file($key);
        if (!is_file($file)) throw new FiscalException('El documento fiscal no se encuentra en el almacenamiento.', 'DOCUMENTO_NO_ENCONTRADO', 404);
        return (string)file_get_contents($file);
    }

    public function head(string $key): ?array
    {
        $file = $this->file($key);
        if (!is_file($file)) return null;
        return ['bytes' => (int)filesize($file), 'sha256' => hash_file('sha256', $file)];
    }

    /** Usado sólo por la limpieza E2E. */
    public static function purgeAll(): int
    {
        try {
            $dir = FiscalConfig::tempDir() . '/e2e_mock_storage';
        } catch (Throwable) {
            return 0;
        }
        if (!is_dir($dir)) return 0;
        $count = 0;
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file) && @unlink($file)) $count++;
        }
        return $count;
    }
}
