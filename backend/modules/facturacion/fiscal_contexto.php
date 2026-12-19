<?php
declare(strict_types=1);

require_once __DIR__ . '/fiscal_config.php';
require_once __DIR__ . '/../../core/e2e_guard.php';

/** Error funcional con mensaje apto para el usuario y código estable. */
class FiscalException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode = 'FISCAL_ERROR',
        private readonly int $httpStatus = 409,
        private readonly array $details = []
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string { return $this->errorCode; }
    public function httpStatus(): int { return $this->httpStatus; }
    public function details(): array { return $this->details; }
}

/**
 * Falla de comunicación con un servicio externo. Para FECAESolicitar
 * significa "resultado fiscal incierto": nunca se reintenta a ciegas.
 */
final class FiscalSinEnvio extends RuntimeException {}

final class FiscalTransportException extends RuntimeException
{
}

/**
 * Resuelve el modo fiscal de cada operación y el escenario de simulación.
 *
 * Reglas de seguridad (backend, no dependen del frontend):
 * - Una solicitud Playwright (header X-RH-E2E o usuario pw_e2e_*) SIEMPRE usa
 *   el entorno MOCK. Nunca puede alcanzar ARCA real ni R2 real.
 * - El entorno MOCK sólo existe si FISCAL_E2E_MOCK_ENABLED=true.
 * - El entorno real exige ARCA_ENABLED=true y ARCA_ALLOW_REAL_EMISSION=true y
 *   una configuración completa. Si la emisión real no está autorizada, no hay
 *   ningún camino que la ejecute.
 * - Cada comprobante persiste su entorno; la recuperación procesa cada fila
 *   con el driver de su propio entorno (una fila MOCK jamás va a ARCA real).
 */
final class FiscalContexto
{
    public const ESCENARIOS = [
        'OK',
        'RECHAZO',
        'TIMEOUT_AUTORIZADO',
        'LECTURA_DEMORADA',
        'CORTE_PREVIO',
        'RECHAZO_PRIMERO',
        'TIMEOUT_SIN_PROCESAR',
        'FALLA_DB_POST_AUTORIZACION',
        'FALLA_PDF',
        'FALLA_STORAGE',
        'FALLA_REVERSION',
        'NUMERO_AJENO',
    ];

    private static ?string $escenario = null;

    public static function esSolicitudE2E(?array $auth): bool
    {
        if (e2e_request_header_active()) return true;
        return $auth !== null && function_exists('e2e_request_active') && e2e_request_active($auth);
    }

    /**
     * @return array{disponible:bool,entorno:?string,modo:?string,motivo:?string,codigo:?string}
     */
    public static function disponibilidad(?array $auth): array
    {
        if (self::esSolicitudE2E($auth)) {
            if (!FiscalConfig::e2eMockEnabled()) {
                return self::noDisponible(
                    'La facturación simulada para testing no está habilitada en este servidor.',
                    'FACTURACION_NO_HABILITADA'
                );
            }
            return [
                'disponible' => true,
                'entorno' => FiscalConfig::ENTORNO_MOCK,
                'modo' => 'SIMULADO',
                'motivo' => null,
                'codigo' => null,
            ];
        }

        if (!FiscalConfig::enabled()) {
            return self::noDisponible('La facturación electrónica está deshabilitada.', 'FACTURACION_DESHABILITADA');
        }
        if (!FiscalConfig::allowRealEmission()) {
            return self::noDisponible(
                'La emisión de comprobantes fiscales reales no está habilitada. El pago puede registrarse sin facturar.',
                'FACTURACION_NO_HABILITADA'
            );
        }
        $problems = FiscalConfig::realEmissionProblems();
        if ($problems !== []) {
            error_log('[facturacion] Configuración incompleta: ' . implode(' | ', $problems));
            return self::noDisponible(
                'La facturación electrónica no está disponible: la configuración fiscal está incompleta.',
                'FACTURACION_CONFIGURACION_INCOMPLETA'
            );
        }
        return [
            'disponible' => true,
            'entorno' => FiscalConfig::entorno(),
            'modo' => 'REAL',
            'motivo' => null,
            'codigo' => null,
        ];
    }

    private static function noDisponible(string $motivo, string $codigo): array
    {
        return ['disponible' => false, 'entorno' => null, 'modo' => null, 'motivo' => $motivo, 'codigo' => $codigo];
    }

    /**
     * Operaciones que NO emiten (consultar, conciliar, generar/subir el PDF,
     * completar una reversión ya autorizada). Para el entorno real alcanza con
     * ARCA_ENABLED=true: así, ante un incidente, puede cortarse la emisión
     * (ARCA_ALLOW_REAL_EMISSION=false) sin dejar resultados inciertos sin conciliar.
     */
    public static function puedeConsultarEntorno(string $entorno): bool
    {
        if ($entorno === FiscalConfig::ENTORNO_MOCK) return FiscalConfig::e2eMockEnabled();
        try {
            return FiscalConfig::enabled()
                && FiscalConfig::entorno() === $entorno
                && FiscalConfig::configurationProblems() === [];
        } catch (Throwable) {
            return false;
        }
    }

    /** Emisión (FECAESolicitar): exige además ARCA_ALLOW_REAL_EMISSION=true. */
    public static function puedeProcesarEntorno(string $entorno): bool
    {
        if ($entorno === FiscalConfig::ENTORNO_MOCK) return FiscalConfig::e2eMockEnabled();
        return FiscalConfig::enabled()
            && FiscalConfig::allowRealEmission()
            && FiscalConfig::realEmissionProblems() === []
            && FiscalConfig::entorno() === $entorno;
    }

    /** Escenario de simulación: sólo existe en solicitudes E2E y en la suite PHP. */
    public static function cargarEscenarioDesdeSolicitud(): void
    {
        // El estado estático vive sólo durante la solicitud actual. Sin header
        // E2E no se define ningún escenario (y uno ya definido por la suite PHP
        // se conserva).
        if (!e2e_request_header_active()) return;
        $value = strtoupper(trim((string)($_SERVER['HTTP_X_RH_E2E_FISCAL'] ?? '')));
        if ($value !== '' && in_array($value, self::ESCENARIOS, true)) self::$escenario = $value;
    }

    public static function definirEscenario(?string $escenario): void
    {
        self::$escenario = $escenario !== null && in_array($escenario, self::ESCENARIOS, true) ? $escenario : null;
    }

    /** Un escenario sólo afecta comprobantes MOCK. */
    public static function escenario(string $entorno): ?string
    {
        return $entorno === FiscalConfig::ENTORNO_MOCK ? self::$escenario : null;
    }

    /**
     * Punto de falla inyectable (sólo MOCK). Simula caídas reales en el
     * instante exacto indicado para verificar la recuperación.
     */
    public static function fallaSimulada(string $entorno, string $punto): void
    {
        if (self::escenario($entorno) === $punto) {
            throw new RuntimeException("Falla simulada: {$punto}");
        }
    }
}
