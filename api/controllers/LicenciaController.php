<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

class LicenciaController {

    private const HUB_URL    = 'https://hub.drilogs.com.ar/api/v1/heartbeat.php';
    private const LIMITE_DIAS = 15;

    /** URL del Hub. LOGOS_HUB_URL solo para pruebas contra un Hub local. */
    private static function hubUrl(): string {
        return getenv('LOGOS_HUB_URL') ?: self::HUB_URL;
    }

    // ── Endpoints ────────────────────────────────────────────────────────────────

    /**
     * POST /api/licencia/verificar
     * Llamada del timer de Electron/Tauri (sin sesión) o del wizard de
     * instalación. Recibe {token, version_app} en el body — token es
     * OPCIONAL: si no viene (o viene vacío), se usa el guardado en
     * licencia_estado.token (así Tauri, que nunca maneja el token
     * localmente, sigue funcionando con lo último guardado por acá mismo).
     * Un token nuevo en el body solo se persiste si la verificación contra
     * el Hub resulta exitosa — evita pisar un token bueno con un typo.
     * Siempre devuelve el estado_efectivo calculado.
     */
    public function verificar(): void {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!in_array($ip, ['127.0.0.1', '::1'], true)) {
            http_response_code(403);
            echo json_encode(['error' => 'No autorizado']);
            return;
        }

        $body        = json_decode(file_get_contents('php://input'), true) ?? [];
        $tokenBody   = trim((string)($body['token']       ?? ''));
        $version     = trim((string)($body['version_app'] ?? ''));
        $ipLocal     = trim((string)($body['ip_local']     ?? '')) ?: null;
        $puertoLocal = isset($body['puerto_local']) && is_numeric($body['puerto_local'])
                       ? (int)$body['puerto_local'] : null;

        $pdo = DB::get();

        $tokenGuardado = (string)($pdo->query("SELECT token FROM licencia_estado WHERE id = 1")->fetchColumn() ?: '');
        $token         = $tokenBody !== '' ? $tokenBody : $tokenGuardado;

        $verificacionOk = false;
        $motivoFallo    = null;
        $clienteNombre  = null;
        $sucursalNombre = null;

        if ($token !== '') {
            $hub      = self::callHub($token, $version, $ipLocal, $puertoLocal);
            $httpCode = $hub['http_code'];
            $hubData  = $hub['data'];

            if ($hubData !== null) {
                // 200 OK con respuesta válida del Hub
                $verificacionOk = true;
                $clienteNombre  = $hubData['cliente_nombre'];
                $sucursalNombre = $hubData['sucursal_nombre'];

                $tz    = new DateTimeZone('America/Argentina/Buenos_Aires');
                $ahora = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');

                // Solo pisamos el token guardado si vino uno nuevo en el body
                // Y la verificación con ese token fue exitosa.
                $nuevoToken = ($tokenBody !== '' && $tokenBody !== $tokenGuardado) ? $tokenBody : null;

                $pdo->prepare("
                    INSERT INTO licencia_estado
                        (id, token, estado_hub, dias_restantes_gracia, proximo_vencimiento, mensaje_hub,
                         fecha_ultima_verificacion_exitosa)
                    VALUES (1, :token, :estado, :dias_gracia, :prox_vto, :mensaje, :fecha)
                    ON DUPLICATE KEY UPDATE
                        token                              = COALESCE(:token2, token),
                        estado_hub                        = VALUES(estado_hub),
                        dias_restantes_gracia             = VALUES(dias_restantes_gracia),
                        proximo_vencimiento               = VALUES(proximo_vencimiento),
                        mensaje_hub                       = VALUES(mensaje_hub),
                        fecha_ultima_verificacion_exitosa = VALUES(fecha_ultima_verificacion_exitosa)
                ")->execute([
                    ':token'       => $nuevoToken ?? $tokenGuardado,
                    ':token2'      => $nuevoToken,
                    ':estado'      => $hubData['estado'],
                    ':dias_gracia' => $hubData['dias_restantes_gracia'],
                    ':prox_vto'    => $hubData['proximo_vencimiento'],
                    ':mensaje'     => $hubData['mensaje'],
                    ':fecha'       => $ahora,
                ]);

                // Multisucursal: el Hub informa cuántas sucursales tiene
                // habilitadas el cliente. Un Hub viejo no lo manda: no se toca.
                if ($hubData['sucursales_habilitadas'] !== null) {
                    try {
                        $pdo->prepare("UPDATE licencia_estado SET sucursales_habilitadas = ? WHERE id = 1")
                            ->execute([$hubData['sucursales_habilitadas']]);
                    } catch (Throwable $e) {
                        error_log('licencia: sin columna sucursales_habilitadas (migración 98): ' . $e->getMessage());
                    }
                }
            } elseif ($httpCode === 401) {
                $motivoFallo = 'token_invalido';
            } else {
                // timeout, error de red, o cualquier otro código no-401
                $motivoFallo = 'sin_conexion';
            }
        } else {
            $motivoFallo = 'sin_token';
        }

        // Un heartbeat por cada sucursal vinculada a su propio token (la 1
        // usa el de arriba). Corre aunque el principal haya fallado.
        self::verificarSucursales($pdo, $version, $tokenBody !== '' && $verificacionOk ? $tokenBody : $tokenGuardado);
        self::aplicarModoMulti($pdo);

        $row = self::getLicenciaRow($pdo);
        echo json_encode(
            array_merge(self::calcularEstadoEfectivo($row), [
                'verificacion_ok' => $verificacionOk,
                'motivo_fallo'    => $motivoFallo,
                'cliente_nombre'  => $clienteNombre,
                'sucursal_nombre' => $sucursalNombre,
            ]),
            JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * GET /api/licencia/estado
     * Solo lectura: devuelve el estado_efectivo actual sin llamar al Hub.
     * Usado por la UI de todas las instancias (Servidor y Cliente).
     */
    public function estado(): void {
        $row = self::getLicenciaRow(DB::get());
        echo json_encode(self::calcularEstadoEfectivo($row), JSON_UNESCAPED_UNICODE);
    }

    // ── API interna (para otros controllers) ─────────────────────────────────────

    /** Devuelve el estado efectivo actual sin llamada al Hub. */
    public static function getEstadoEfectivo(): array {
        return self::calcularEstadoEfectivo(self::getLicenciaRow(DB::get()));
    }

    /** Sucursales que habilita la licencia según el Hub (null = no informado: sin límite). */
    public static function sucursalesHabilitadas(): ?int {
        try {
            $n = DB::get()->query("SELECT sucursales_habilitadas FROM licencia_estado WHERE id = 1")->fetchColumn();
        } catch (Throwable $e) {
            return null; // migración 98 sin aplicar
        }
        return ($n === false || $n === null) ? null : (int)$n;
    }

    /** Token principal (sucursal 1), '' si no hay. */
    public static function tokenPrincipal(): string {
        try {
            return (string)(DB::get()->query("SELECT token FROM licencia_estado WHERE id = 1")->fetchColumn() ?: '');
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * Consulta un token contra el Hub (para vincularlo a una sucursal).
     * Mismo formato que callHub: ['http_code' => ?int, 'data' => ?array].
     */
    public static function consultarToken(string $token): array {
        return self::callHub($token, '');
    }

    /**
     * Restricción propia de una sucursal vinculada a su token del Hub: misma
     * regla de 15 días sin un heartbeat exitoso que la licencia principal.
     * Devuelve el mensaje de error, o null si puede facturar. Una sucursal
     * sin token (o sin la migración 97) no se restringe nunca.
     */
    public static function restriccionSucursal(int $sucursalId): ?string {
        try {
            $st = DB::get()->prepare("SELECT hub_token, hub_verificado_en FROM sucursales WHERE id = ?");
            $st->execute([$sucursalId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        if (!$r || empty($r['hub_token']) || $r['hub_verificado_en'] === null) return null;
        $tz     = new DateTimeZone('America/Argentina/Buenos_Aires');
        $ultima = new DateTimeImmutable($r['hub_verificado_en'], $tz);
        $dias   = (int)(new DateTimeImmutable('now', $tz))->diff($ultima)->days;
        if ($dias < self::LIMITE_DIAS) return null;
        return 'La licencia de esta sucursal no se pudo verificar hace más de 15 días (o fue dada de baja). Contactate con Logos.';
    }

    /** Ids de las sucursales que hoy no pueden facturar por su propia licencia. */
    public static function sucursalesRestringidas(): array {
        try {
            $ids = DB::get()->query("SELECT id FROM sucursales WHERE hub_token IS NOT NULL AND hub_token <> ''")
                            ->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return [];
        }
        return array_values(array_filter(array_map('intval', $ids), fn($id) => self::restriccionSucursal($id) !== null));
    }

    // ── Helpers privados ─────────────────────────────────────────────────────────

    private const RANGO_ESTADO = ['al_dia' => 0, 'en_gracia' => 1, 'bloqueado' => 2];

    /**
     * Heartbeat de cada sucursal con token propio (en paralelo, para no
     * pasarse del timeout del timer de Tauri). Guarda el estado por sucursal
     * y, si alguna está peor que la principal, lo sube a toda la empresa:
     * una sucursal en mora bloquea a todas (decisión S2).
     */
    private static function verificarSucursales(PDO $pdo, string $version, string $tokenPrincipal): void {
        try {
            $rows = $pdo->query("
                SELECT id, hub_token FROM sucursales
                WHERE activo = 1 AND hub_token IS NOT NULL AND hub_token <> ''
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return; // migración 97 sin aplicar
        }
        $rows = array_values(array_filter($rows, fn($r) => $r['hub_token'] !== $tokenPrincipal));
        if (!$rows) return;

        $tz    = new DateTimeZone('America/Argentina/Buenos_Aires');
        $ahora = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
        $res   = self::callHubVarios(array_column($rows, 'hub_token'), $version);
        $peor  = null;
        foreach ($rows as $i => $r) {
            $data = $res[$i]['data'];
            if ($data !== null) {
                $pdo->prepare("UPDATE sucursales SET hub_estado = ?, hub_verificado_en = ? WHERE id = ?")
                    ->execute([$data['estado'], $ahora, $r['id']]);
                if ($peor === null || self::RANGO_ESTADO[$data['estado']] > self::RANGO_ESTADO[$peor['estado']]) $peor = $data;
            } elseif ($res[$i]['http_code'] === 401) {
                // Token rechazado (sucursal dada de baja en el Hub): no se
                // actualiza hub_verificado_en, así corre el plazo de 15 días.
                $pdo->prepare("UPDATE sucursales SET hub_estado = 'token_invalido' WHERE id = ?")->execute([$r['id']]);
            }
            // Sin conexión / 429: no se toca nada.
        }

        if ($peor !== null) {
            $actual = $pdo->query("SELECT estado_hub FROM licencia_estado WHERE id = 1")->fetchColumn();
            if ($actual !== false && self::RANGO_ESTADO[$peor['estado']] > (self::RANGO_ESTADO[(string)$actual] ?? 0)) {
                $pdo->prepare("
                    UPDATE licencia_estado
                    SET estado_hub = ?, dias_restantes_gracia = ?, proximo_vencimiento = ?, mensaje_hub = ?
                    WHERE id = 1
                ")->execute([$peor['estado'], $peor['dias_restantes_gracia'], $peor['proximo_vencimiento'], $peor['mensaje']]);
            }
        }
    }

    /**
     * Con 2 o más sucursales habilitadas en el Hub, enciende el modo
     * multisucursal. Nunca lo apaga (decisión B3: apagarlo exige un backup y
     * lo hace soporte).
     */
    private static function aplicarModoMulti(PDO $pdo): void {
        $n = self::sucursalesHabilitadas();
        if ($n === null || $n < 2) return;
        try {
            $pdo->exec("UPDATE configuracion SET multisucursal = 1 WHERE multisucursal = 0");
        } catch (Throwable $e) {
            error_log('licencia: no se pudo encender el modo multisucursal: ' . $e->getMessage());
        }
    }

    /** Varios heartbeats en paralelo (curl_multi); sin curl, de a uno. */
    private static function callHubVarios(array $tokens, string $version): array {
        if (!function_exists('curl_multi_init')) {
            return array_map(fn($t) => self::callHub($t, $version), $tokens);
        }
        $mh = curl_multi_init();
        $hs = [];
        $body = json_encode(['version_app' => $version]);
        foreach ($tokens as $i => $t) {
            $h = curl_init(self::hubUrl());
            curl_setopt_array($h, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $t],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            curl_multi_add_handle($mh, $h);
            $hs[$i] = $h;
        }
        do {
            $st = curl_multi_exec($mh, $activos);
            if ($activos) curl_multi_select($mh, 1.0);
        } while ($activos && $st === CURLM_OK);

        $out = [];
        foreach ($hs as $i => $h) {
            $resp = curl_multi_getcontent($h);
            $code = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
            $out[$i] = ($resp === null || $resp === '' || $code === 0)
                ? ['http_code' => null, 'data' => null]
                : self::parsearRespuesta($code, $resp);
            curl_multi_remove_handle($mh, $h);
            curl_close($h);
        }
        curl_multi_close($mh);
        return $out;
    }

    private static function getLicenciaRow(PDO $pdo): array {
        $stmt = $pdo->query("SELECT * FROM licencia_estado WHERE id = 1");
        return ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC))) ? $row : self::defaultRow();
    }

    private static function defaultRow(): array {
        return [
            'estado_hub'                        => 'al_dia',
            'dias_restantes_gracia'             => null,
            'proximo_vencimiento'               => null,
            'mensaje_hub'                       => null,
            'fecha_ultima_verificacion_exitosa' => null,
        ];
    }

    /**
     * Regla de los 15 días: si no hubo heartbeat exitoso en los últimos 15 días
     * (o nunca), el estado_efectivo es 'bloqueado' sin importar lo que diga el Hub.
     */
    private static function calcularEstadoEfectivo(array $row): array {
        $tz    = new DateTimeZone('America/Argentina/Buenos_Aires');
        $ahora = new DateTimeImmutable('now', $tz);

        $vencido = $row['fecha_ultima_verificacion_exitosa'] === null;
        if (!$vencido) {
            $ultima  = new DateTimeImmutable($row['fecha_ultima_verificacion_exitosa'], $tz);
            $vencido = ((int) $ahora->diff($ultima)->days) >= self::LIMITE_DIAS;
        }

        if ($vencido) {
            return [
                'sucursales_habilitadas'            => isset($row['sucursales_habilitadas']) ? (int)$row['sucursales_habilitadas'] : null,
                'estado_efectivo'                   => 'bloqueado',
                'modo_restringido'                  => true,
                'dias_restantes_gracia'             => null,
                'proximo_vencimiento'               => null,
                'mensaje'                           => 'Sistema limitado. No se pudo verificar la licencia hace más de 15 días. Contactate con Logos.',
                'fecha_ultima_verificacion_exitosa' => $row['fecha_ultima_verificacion_exitosa'],
            ];
        }

        return [
            'sucursales_habilitadas'            => isset($row['sucursales_habilitadas']) ? (int)$row['sucursales_habilitadas'] : null,
            'estado_efectivo'                   => $row['estado_hub'],
            'modo_restringido'                  => $row['estado_hub'] === 'bloqueado',
            'dias_restantes_gracia'             => $row['dias_restantes_gracia'],
            'proximo_vencimiento'               => $row['proximo_vencimiento'],
            'mensaje'                           => $row['mensaje_hub'],
            'fecha_ultima_verificacion_exitosa' => $row['fecha_ultima_verificacion_exitosa'],
        ];
    }

    /**
     * Llama al Hub con timeout de 8 segundos.
     * Devuelve siempre un array:
     *   ['http_code' => int|null, 'data' => array|null]
     *   http_code null  → error de conexión / timeout (sin respuesta HTTP)
     *   http_code int   → código HTTP recibido (p.ej. 401, 200)
     *   data non-null   → solo cuando http_code === 200 y JSON válido con 'estado'
     * Nunca lanza excepción.
     */
    private static function callHub(string $token, string $version, ?string $ipLocal = null, ?int $puertoLocal = null): array {
        $body = json_encode([
            'version_app'  => $version,
            'ip_local'     => $ipLocal,
            'puerto_local' => $puertoLocal,
        ]);
        $ctx  = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => implode("\r\n", [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $token,
                    'Content-Length: ' . strlen($body),
                ]),
                'content'       => $body,
                'timeout'       => 8,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $response = @file_get_contents(self::hubUrl(), false, $ctx);
        if ($response === false) {
            return ['http_code' => null, 'data' => null];
        }

        preg_match('/HTTP\/\S+\s+(\d+)/', $http_response_header[0] ?? '', $m);
        $httpCode = (int)($m[1] ?? 0) ?: null; // 0 → null (cabecera no parseable)

        return self::parsearRespuesta($httpCode, $response);
    }

    /** Respuesta del Hub → ['http_code', 'data'] (data solo con 200 y JSON válido). */
    private static function parsearRespuesta(?int $httpCode, string $response): array {
        if ($httpCode !== 200) {
            return ['http_code' => $httpCode, 'data' => null];
        }

        $raw = json_decode($response, true);
        if (!is_array($raw) || !isset($raw['estado'])) {
            return ['http_code' => 200, 'data' => null];
        }

        $estadosValidos = ['al_dia', 'en_gracia', 'bloqueado'];
        return [
            'http_code' => 200,
            'data'      => [
                'estado'                => in_array($raw['estado'], $estadosValidos, true)
                                           ? $raw['estado'] : 'bloqueado',
                'dias_restantes_gracia' => isset($raw['dias_restantes_gracia'])
                                           ? (int)$raw['dias_restantes_gracia'] : null,
                'proximo_vencimiento'   => $raw['proximo_vencimiento'] ?? null,
                'mensaje'               => $raw['mensaje'] ?? null,
                'cliente_nombre'        => isset($raw['cliente_nombre'])
                                           ? (string)$raw['cliente_nombre'] : null,
                'sucursal_nombre'       => isset($raw['sucursal_nombre'])
                                           ? (string)$raw['sucursal_nombre'] : null,
                // Hub viejo: no viene → null (no limita ni activa nada).
                'sucursales_habilitadas' => isset($raw['sucursales_habilitadas']) && is_numeric($raw['sucursales_habilitadas'])
                                           ? max(0, (int)$raw['sucursales_habilitadas']) : null,
            ],
        ];
    }
}
