<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/Auth.php';

/**
 * Punto único para todo lo que tenga que ver con "¿a qué sucursal pertenece
 * esto?" (Fase 1 multisucursal, ver docs/plan-multisucursal.md).
 *
 * Reglas:
 *  - Para GUARDAR una operación, la sucursal sale de la caja/turno con la que
 *    se hizo (deCaja/deTurno), nunca de lo que mande el navegador.
 *  - Sin caja de por medio (cobro de CC sin caja, bitácora, etc.) se usa la
 *    sucursal activa de la sesión (activa()), validada contra el usuario.
 *  - Con el modo multisucursal APAGADO, filtroSql() no filtra nada: una
 *    instalación de una sola sucursal se comporta igual que antes, aunque
 *    tenga filas en otra sucursal por algún motivo heredado.
 */
class Sucursal {

    private static ?bool $modoMulti = null;
    private static ?int  $activa    = null;
    private static array $depPrincipal = [];
    private static array $estado = [];

    /** ¿Está encendido el modo multisucursal? Ante cualquier error, false. */
    public static function modoMulti(): bool {
        if (self::$modoMulti !== null) return self::$modoMulti;
        try {
            $v = DB::get()->query("SELECT multisucursal FROM configuracion WHERE id = 1")->fetchColumn();
            return self::$modoMulti = ((int)$v === 1);
        } catch (\Throwable $e) {
            // Columna inexistente (migración 82 todavía no corrió) o sin base.
            return self::$modoMulti = false;
        }
    }

    /**
     * Sucursal de una caja. Sin caja (o caja inexistente) → sucursal activa.
     *
     * Multisucursal: si hay un usuario logueado sin acceso a la sucursal de
     * esa caja, corta con 403 — la sucursal de una operación sale de su caja,
     * así que sin este chequeo alguien de la sucursal A podría registrar
     * operaciones en la B eligiendo una caja de la B.
     */
    public static function deCaja(?int $cajaId): int {
        if ($cajaId) {
            $stmt = DB::get()->prepare("SELECT sucursal_id FROM cajas WHERE id = ?");
            $stmt->execute([$cajaId]);
            $v = $stmt->fetchColumn();
            if ($v !== false && $v !== null) {
                self::requireAcceso((int)$v, 'No tenés acceso a la sucursal de esa caja');
                return (int)$v;
            }
        }
        return self::activa();
    }

    /** 403 si (modo multi + usuario logueado) no tiene acceso a la sucursal. */
    private static function requireAcceso(int $sucursalId, string $msg): void {
        if (!self::modoMulti()) return;
        if (Auth::usuarioActual() === null || Auth::modoInstalacion()) return;
        if (!Auth::sucursalPermitida($sucursalId)) json(403, ['error' => $msg]);
    }

    /** Sucursal de un turno de caja (vía su caja). */
    public static function deTurno(?int $turnoId): int {
        if ($turnoId) {
            $stmt = DB::get()->prepare("
                SELECT c.sucursal_id FROM caja_turnos t JOIN cajas c ON c.id = t.caja_id WHERE t.id = ?
            ");
            $stmt->execute([$turnoId]);
            $v = $stmt->fetchColumn();
            if ($v !== false && $v !== null) {
                self::requireAcceso((int)$v, 'No tenés acceso a la sucursal de ese turno');
                return (int)$v;
            }
        }
        return self::activa();
    }

    /** Sucursal de una venta ya guardada. */
    public static function deVenta(?int $ventaId): int {
        if ($ventaId) {
            $stmt = DB::get()->prepare("SELECT sucursal_id FROM ventas WHERE id = ?");
            $stmt->execute([$ventaId]);
            $v = $stmt->fetchColumn();
            if ($v !== false && $v !== null) return (int)$v;
        }
        return self::activa();
    }

    /** Depósito principal de una sucursal (1 si no tiene). */
    public static function depositoPrincipal(int $sucursalId): int {
        if (isset(self::$depPrincipal[$sucursalId])) return self::$depPrincipal[$sucursalId];
        $stmt = DB::get()->prepare("SELECT id FROM depositos WHERE sucursal_id = ? AND es_principal = 1 LIMIT 1");
        $stmt->execute([$sucursalId]);
        $v = $stmt->fetchColumn();
        return self::$depPrincipal[$sucursalId] = ($v !== false ? (int)$v : 1);
    }

    /**
     * Sucursal activa de la sesión actual. Orden:
     *  1. la guardada en la sesión, si el usuario todavía tiene acceso;
     *  2. la primera sucursal activa a la que el usuario tiene acceso;
     *  3. la 1 (sin sesión: webhooks, procesos programados, instalación).
     */
    public static function activa(): int {
        if (self::$activa !== null) return self::$activa;

        // Modo apagado: todo lo que no viene de una caja va a la sucursal 1,
        // igual que el DEFAULT 1 de las columnas antes de esta fase.
        if (!self::modoMulti()) return self::$activa = 1;

        $u = Auth::usuarioActual();
        if ($u === null) return self::$activa = 1;

        $guardada = $u['sesion_sucursal_id'] ?? null;
        if ($guardada !== null && Auth::sucursalPermitida((int)$guardada)) {
            return self::$activa = (int)$guardada;
        }

        try {
            $ids = Auth::sucursalesPermitidas();
            if (is_array($ids) && count($ids) === 0) return self::$activa = 1;
            if (is_array($ids)) {
                $ph   = implode(',', array_fill(0, count($ids), '?'));
                $stmt = DB::get()->prepare("SELECT id FROM sucursales WHERE activo = 1 AND id IN ($ph) ORDER BY id LIMIT 1");
                $stmt->execute(array_map('intval', $ids));
            } else {
                $stmt = DB::get()->query("SELECT id FROM sucursales WHERE activo = 1 ORDER BY id LIMIT 1");
            }
            $v = $stmt->fetchColumn();
            return self::$activa = ($v !== false ? (int)$v : 1);
        } catch (\Throwable $e) {
            return self::$activa = 1;
        }
    }

    /**
     * Fija la sucursal activa de la sesión actual. Valida acceso del usuario
     * y que la sucursal exista. Una sucursal INACTIVA se puede elegir (para
     * consultar sus operaciones); lo que no se puede es operar en ella
     * (ver requireOperativa()).
     */
    public static function fijarActiva(int $sucursalId): void {
        $u = Auth::usuarioActual();
        if ($u === null || empty($u['sesion_id'])) json(401, ['error' => 'Sesión inválida']);

        $stmt = DB::get()->prepare("SELECT id FROM sucursales WHERE id = ?");
        $stmt->execute([$sucursalId]);
        if (!$stmt->fetch()) json(404, ['error' => 'Sucursal no encontrada']);
        if (!Auth::sucursalPermitida($sucursalId)) json(403, ['error' => 'No tenés acceso a esta sucursal']);

        DB::get()->prepare("UPDATE sesiones SET sucursal_id = ? WHERE id = ?")
                 ->execute([$sucursalId, (int)$u['sesion_id']]);
        self::$activa = $sucursalId;
    }

    public static function estaActiva(int $sucursalId): bool {
        if (isset(self::$estado[$sucursalId])) return self::$estado[$sucursalId];
        try {
            $stmt = DB::get()->prepare("SELECT activo FROM sucursales WHERE id = ?");
            $stmt->execute([$sucursalId]);
            $v = $stmt->fetchColumn();
            // Sucursal inexistente: no bloquear (el error real, si lo hay,
            // lo da la FK al insertar).
            return self::$estado[$sucursalId] = ($v === false || (int)$v === 1);
        } catch (\Throwable $e) {
            return self::$estado[$sucursalId] = true;
        }
    }

    /**
     * Corta con 409 si la sucursal está desactivada: no puede vender, abrir
     * caja ni registrar operaciones nuevas, pero sí consultar lo histórico.
     */
    public static function requireOperativa(int $sucursalId): void {
        // Modo apagado: nunca bloquear. Una instalación de una sola sucursal
        // podría tener la sucursal de sus cajas marcada inactiva por datos
        // heredados (wizard viejo) y hoy vende igual — no se le puede cortar.
        if (!self::modoMulti()) return;
        if (!self::estaActiva($sucursalId)) {
            json(409, ['error' => 'Esta sucursal está desactivada: se pueden consultar sus operaciones pero no registrar nuevas.']);
        }
    }

    /**
     * Datos del emisor para un comprobante de esa sucursal: la configuración
     * de la empresa con los datos propios de la sucursal encima, campo por
     * campo (decisión D3: lo que la sucursal deja vacío sale de la empresa,
     * así el encabezado nunca queda vacío).
     *
     * Razón social, CUIT y condición de IVA son siempre los de la empresa
     * (D2: mismo CUIT). El logo también es único (D4).
     *
     * punto_venta: el de la empresa, salvo que la sucursal tenga punto de
     * venta propio (pv_propio = 1). Si es propio y está vacío queda en 0 y
     * 'punto_venta_falta' en true: esa sucursal sola no puede facturar (F8).
     *
     * Modo multisucursal APAGADO → devuelve $config sin tocar nada: los
     * comprobantes de una instalación simple salen idénticos a antes, aunque
     * la sucursal 1 tenga datos cargados por un wizard viejo.
     */
    public static function datosEmisor(array $config, ?int $sucursalId): array {
        $config['punto_venta_falta'] = false;
        if (!$sucursalId || !self::modoMulti()) return $config;

        try {
            $stmt = DB::get()->prepare("
                SELECT nombre_fantasia, domicilio, telefono, email, iibb, website, punto_venta, pv_propio
                FROM sucursales WHERE id = ?
            ");
            $stmt->execute([$sucursalId]);
            $s = $stmt->fetch();
        } catch (\Throwable $e) {
            // Migración 86 sin aplicar: comprobante con los datos de la empresa.
            error_log('Sucursal::datosEmisor: ' . $e->getMessage());
            return $config;
        }
        if (!$s) return $config;

        foreach (['nombre_fantasia', 'domicilio', 'telefono', 'iibb', 'website'] as $campo) {
            $v = trim((string)($s[$campo] ?? ''));
            if ($v !== '') $config[$campo] = $v;
        }
        // configuracion no tiene email propio: el de la sucursal si existe.
        $email = trim((string)($s['email'] ?? ''));
        if ($email !== '') $config['email'] = $email;

        if ((int)$s['pv_propio'] === 1) {
            $pv = (int)($s['punto_venta'] ?? 0);
            $config['punto_venta']       = $pv;
            $config['punto_venta_falta'] = $pv < 1;
        }
        $config['sucursal_id'] = $sucursalId;
        return $config;
    }

    private static ?bool $exclusivas = null;

    /** configuracion.operaciones_exclusivas (migración 96). Sin la columna: 1. */
    public static function operacionesExclusivas(): bool {
        if (self::$exclusivas !== null) return self::$exclusivas;
        try {
            $v = DB::get()->query("SELECT operaciones_exclusivas FROM configuracion WHERE id = 1")->fetchColumn();
            return self::$exclusivas = ($v === false || $v === null || (int)$v === 1);
        } catch (\Throwable $e) {
            return self::$exclusivas = true;
        }
    }

    /**
     * Alcance de las OPERACIONES (ventas, presupuestos, notas de envío,
     * compras, gastos) para el usuario actual — decisión J:
     *   null = ve todas las sucursales;
     *   int  = solo esa sucursal (la activa).
     * Modo apagado, superadmin o "la empresa como un todo" → null.
     * "Cada sucursal con exclusividad" → solo la sucursal activa.
     */
    public static function alcanceOperaciones(): ?int {
        if (!self::modoMulti()) return null;
        $u = Auth::usuarioActual();
        if ($u === null || Auth::esSuperadmin()) return null;
        if (!self::operacionesExclusivas()) return null;
        return self::activa();
    }

    /**
     * Fragmento SQL para limitar un listado de operaciones a lo visible.
     * '' = sin filtro (modo apagado, superadmin o empresa como un todo).
     *
     * Uso: if ($f = Sucursal::filtroSql('v.sucursal_id', $params)) $where[] = $f;
     */
    public static function filtroSql(string $columna, array &$params): string {
        $alc = self::alcanceOperaciones();
        if ($alc === null) return '';
        $params[] = $alc;
        return $columna . ' = ?';
    }

    /**
     * Corta con 404 si la operación de esa tabla no es visible para el
     * usuario (exclusividad). Fila inexistente: no hace nada (el controller
     * da su propio 404). Tablas permitidas: ventas, compras, gastos.
     */
    public static function requireVisible(string $tabla, int $id): void {
        if (self::alcanceOperaciones() === null) return;
        if (!in_array($tabla, ['ventas', 'compras', 'gastos'], true)) return;
        $stmt = DB::get()->prepare("SELECT sucursal_id FROM $tabla WHERE id = ?");
        $stmt->execute([$id]);
        $v = $stmt->fetchColumn();
        if ($v === false) return;
        if ((int)$v !== self::alcanceOperaciones()) {
            json(404, ['error' => 'No encontrado en esta sucursal']);
        }
    }
}
