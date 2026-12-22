<?php

class Auth {
    /**
     * Whitelist de claves de permiso granular. Los admin bypasean todo
     * (puede() devuelve true); a los rol 'user' se les evalúa el JSON de
     * usuarios.permisos. Clave ausente = false (default seguro).
     */
    public const PERMISOS = [
        'compras',          // módulo compras completo
        'importar',         // importador de productos / clientes / proveedores
        'productos_editar', // crear/editar productos, ajustar stock, listas de precio
        'costos',           // ver costo, margen, ganancia y rentabilidad
        'reportes',         // dashboard de ventas y libro IVA
        'cc_ver',           // cuentas corrientes y vencimientos
        'cc_cobrar',        // registrar cobros/pagos de CC
        'anular',           // anular ventas y movimientos de caja sin clave
        'log',              // bitácora de acciones
        'cajas_todas',          // operar/filtrar cualquier caja
        'gestionar_vendedores', // crear/editar/desactivar vendedores y ver reportes
        'gastos',               // pantalla Servicios y gastos: registrar, ver y anular gastos
    ];

    private static ?array $usuario = null;
    private static bool $cargado = false;
    private static ?bool $modoInstalacion = null;
    /** Accesos por sucursal del usuario actual (ver accesos()). */
    private static ?array $accesos = null;
    private static bool $accesosCargados = false;

    /**
     * Identifica al usuario por el token de sesión (header X-Auth-Token).
     * El token se emite en el login y se guarda hasheado en la tabla sesiones.
     */
    public static function usuarioActual(): ?array {
        if (self::$cargado) return self::$usuario;
        self::$cargado = true;

        $token = (string)($_SERVER['HTTP_X_AUTH_TOKEN'] ?? '');
        if ($token === '' || strlen($token) > 128) return self::$usuario = null;

        $hash = hash('sha256', $token);
        // sesiones.sucursal_id llega con la migración 83. Si por algún motivo
        // esa migración no corrió, NO se puede cortar el login de nadie por
        // eso (regla dura de CLAUDE.md): se reintenta sin la columna.
        $sql = "
            SELECT u.id, u.nombre, u.rol, u.permisos, u.sucursal_ids, s.id AS sesion_id, %s
                   (s.ultimo_uso < DATE_SUB(NOW(), INTERVAL 10 MINUTE)) AS refrescar
            FROM sesiones s
            JOIN usuarios u ON u.id = s.usuario_id
            WHERE s.token_hash = ? AND s.expira > NOW() AND u.activo = 1
        ";
        try {
            $stmt = DB::get()->prepare(sprintf($sql, 's.sucursal_id AS sesion_sucursal_id,'));
            $stmt->execute([$hash]);
        } catch (\PDOException $e) {
            $stmt = DB::get()->prepare(sprintf($sql, 'NULL AS sesion_sucursal_id,'));
            $stmt->execute([$hash]);
        }
        $fila = $stmt->fetch();
        if (!$fila) return self::$usuario = null;

        // Expiración deslizante: cada uso extiende la sesión 7 días.
        // Se escribe como mucho cada 10 minutos para no castigar la base.
        if ((int)$fila['refrescar'] === 1) {
            DB::get()->prepare("UPDATE sesiones SET ultimo_uso = NOW(), expira = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE id = ?")
                     ->execute([(int)$fila['sesion_id']]);
        }

        return self::$usuario = [
            'id'           => (int)$fila['id'],
            'nombre'       => $fila['nombre'],
            'rol'          => $fila['rol'],
            'permisos'     => json_decode((string)($fila['permisos'] ?? ''), true) ?: [],
            'sucursal_ids' => json_decode((string)($fila['sucursal_ids'] ?? ''), true),
            'sesion_id'          => (int)$fila['sesion_id'],
            'sesion_sucursal_id' => $fila['sesion_sucursal_id'] !== null ? (int)$fila['sesion_sucursal_id'] : null,
        ];
    }

    // ── Multisucursal (Fase 4) ──────────────────────────────────────────
    //
    // Tres niveles (decisión M1/M4/M6, docs/plan-multisucursal.md):
    //   superadmin        → usuarios.rol = 'admin' (los admins de siempre).
    //   admin de sucursal → fila en usuario_sucursales con rol 'admin'.
    //   usuario           → fila en usuario_sucursales con rol 'user'.
    // Rol y permisos se evalúan contra la sucursal ACTIVA de la sesión.
    //
    // Con el modo multisucursal APAGADO nada de esto se consulta: esAdmin(),
    // puede() y sucursalPermitida() se comportan exactamente como antes
    // (usuarios.rol / usuarios.permisos / usuarios.sucursal_ids).

    private static function modoMulti(): bool {
        require_once __DIR__ . '/Sucursal.php';
        return Sucursal::modoMulti();
    }

    /**
     * Filas de usuario_sucursales del usuario actual:
     *   [sucursal_id => ['rol' => 'admin'|'user', 'permisos' => [...]]]
     * [] = la tabla existe pero el usuario no tiene ninguna sucursal: con el
     *      modo encendido eso es SIN ACCESO (la migración 95 y
     *      UsuariosController mantienen una fila por sucursal permitida).
     * null = la tabla todavía no existe (migración 95 sin correr): se evalúa
     *      como antes de la Fase 4 (usuarios.permisos / sucursal_ids).
     */
    public static function accesos(): ?array {
        if (self::$accesosCargados) return self::$accesos;
        self::$accesosCargados = true;
        $u = self::usuarioActual();
        if ($u === null) return self::$accesos = null;
        return self::$accesos = self::accesosDe((int)$u['id']);
    }

    /** Igual que accesos(), para cualquier usuario (lo usa Usuarios). */
    public static function accesosDe(int $usuarioId): ?array {
        try {
            $stmt = DB::get()->prepare("SELECT sucursal_id, rol, permisos FROM usuario_sucursales WHERE usuario_id = ?");
            $stmt->execute([$usuarioId]);
            $filas = $stmt->fetchAll();
        } catch (\Throwable $e) {
            return null;
        }
        $out = [];
        foreach ($filas as $f) {
            $out[(int)$f['sucursal_id']] = [
                'rol'      => $f['rol'] === 'admin' ? 'admin' : 'user',
                'permisos' => json_decode((string)($f['permisos'] ?? ''), true) ?: [],
            ];
        }
        return $out;
    }

    /** Superadmin: toda la empresa. Es el 'admin' de siempre (o modo instalación). */
    public static function esSuperadmin(): bool {
        $u = self::usuarioActual();
        if ($u !== null && $u['rol'] === 'admin') return true;
        return self::modoInstalacion();
    }

    /** ¿El usuario actual administra esta sucursal? (superadmin: todas). */
    public static function esAdminDe(int $sucursalId): bool {
        if (self::esSuperadmin()) return true;
        if (!self::modoMulti()) return false;
        $a = self::accesos();
        return $a !== null && isset($a[$sucursalId]) && $a[$sucursalId]['rol'] === 'admin';
    }

    public static function requireAdminDe(int $sucursalId): void {
        if (!self::esAdminDe($sucursalId)) {
            json(403, ['error' => 'Esta acción requiere ser administrador de esa sucursal']);
        }
    }

    public static function requireSuperadmin(): void {
        if (!self::esSuperadmin()) {
            json(403, ['error' => 'Esta acción solo la puede hacer el administrador general de la empresa']);
        }
    }

    /**
     * Rol y permisos efectivos en una sucursal (para el login y el cambio de
     * sucursal del frontend). 'rol' = 'admin' significa "admin acá"
     * (superadmin o admin de esa sucursal).
     */
    public static function efectivoEn(int $sucursalId): array {
        $u = self::usuarioActual();
        if ($u === null) return ['rol' => 'user', 'permisos' => [], 'superadmin' => false];
        if ($u['rol'] === 'admin') return ['rol' => 'admin', 'permisos' => null, 'superadmin' => true];
        if (self::modoMulti()) {
            $a = self::accesos();
            if ($a !== null) {
                $f = $a[$sucursalId] ?? null;
                if ($f === null) return ['rol' => 'user', 'permisos' => [], 'superadmin' => false];
                return [
                    'rol'        => $f['rol'],
                    'permisos'   => $f['rol'] === 'admin' ? null : $f['permisos'],
                    'superadmin' => false,
                ];
            }
        }
        return ['rol' => 'user', 'permisos' => $u['permisos'], 'superadmin' => false];
    }

    /**
     * ¿El usuario actual tiene este permiso granular?
     * Admin (o modo instalación) → siempre sí. Los permisos se leen de la
     * base en cada request, así un cambio aplica al instante sin re-login.
     * Multisucursal: se usan los permisos de la sucursal activa.
     */
    public static function puede(string $permiso): bool {
        if (self::esAdmin()) return true;
        $u = self::usuarioActual();
        if ($u === null) return false;
        if (self::modoMulti()) {
            $a = self::accesos();
            if ($a !== null) {
                $f = $a[Sucursal::activa()] ?? null;
                return $f !== null && !empty($f['permisos'][$permiso]);
            }
        }
        return !empty($u['permisos'][$permiso]);
    }

    public static function requirePermiso(string $permiso): void {
        if (!self::puede($permiso)) {
            json(403, ['error' => "No tenés permiso para esta acción ($permiso). Pedile acceso a un administrador."]);
        }
    }

    /**
     * Modo instalación: mientras el sistema no está completamente configurado
     * (sin admin, sin caja activa o sin negocio), el asistente de instalación
     * necesita operar sin sesión. Una vez configurado, esto queda cerrado.
     */
    public static function modoInstalacion(): bool {
        if (self::$modoInstalacion !== null) return self::$modoInstalacion;
        try {
            $db = DB::get();
            $hayAdmin = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin' AND activo = 1")->fetchColumn() > 0;
            $hayCaja  = (int)$db->query("SELECT COUNT(*) FROM cajas WHERE activo = 1")->fetchColumn() > 0;
            $negocio  = false;
            try {
                $row = $db->query("SELECT razon_social FROM configuracion WHERE id = 1")->fetch();
                $negocio = $row && trim((string)$row['razon_social']) !== '';
            } catch (\Throwable $e) {}
            return self::$modoInstalacion = !($hayAdmin && $hayCaja && $negocio);
        } catch (\Throwable $e) {
            // Sin base utilizable estamos, por definición, en instalación.
            return self::$modoInstalacion = true;
        }
    }

    /**
     * ¿Es administrador acá? Superadmin siempre. Con el modo multisucursal
     * encendido, también el admin de la sucursal ACTIVA — las acciones que
     * tocan un recurso de otra sucursal tienen que validar además
     * esAdminDe(sucursal del recurso), y las de toda la empresa usar
     * requireSuperadmin().
     */
    public static function esAdmin(): bool {
        if (self::esSuperadmin()) return true;
        if (!self::modoMulti() || self::usuarioActual() === null) return false;
        return self::esAdminDe(Sucursal::activa());
    }

    public static function requireAdmin(): void {
        if (!self::esAdmin()) {
            json(403, ['error' => 'Esta acción requiere permisos de administrador']);
        }
    }

    /** Cierra la sesión del token actual. */
    public static function cerrarSesion(): void {
        $token = (string)($_SERVER['HTTP_X_AUTH_TOKEN'] ?? '');
        if ($token === '') return;
        DB::get()->prepare("DELETE FROM sesiones WHERE token_hash = ?")->execute([hash('sha256', $token)]);
    }

    /**
     * ¿El usuario actual tiene acceso a esta sucursal?
     * Admin (superadmin) → siempre sí.
     * Multisucursal con filas en usuario_sucursales → solo esas.
     * Si no (modo apagado o usuario sin filas): sucursal_ids=null → todas;
     * sucursal_ids=[X,Y] → solo esas (comportamiento de siempre).
     */
    public static function sucursalPermitida(int $sucursal_id): bool {
        $u = self::usuarioActual();
        if ($u === null) return false;
        if ($u['rol'] === 'admin') return true;
        if (self::modoMulti()) {
            $a = self::accesos();
            if ($a !== null) return isset($a[$sucursal_id]);
        }
        $ids = $u['sucursal_ids'] ?? null;
        return $ids === null || in_array($sucursal_id, (array)$ids, true);
    }

    /**
     * Ids de sucursal permitidos para el usuario actual. null = todas.
     * (Misma regla que sucursalPermitida().)
     */
    public static function sucursalesPermitidas(): ?array {
        $u = self::usuarioActual();
        if ($u === null || $u['rol'] === 'admin') return null;
        if (self::modoMulti()) {
            $a = self::accesos();
            if ($a !== null) return array_map('intval', array_keys($a));
        }
        $ids = $u['sucursal_ids'] ?? null;
        if (!is_array($ids)) return null;
        return array_map('intval', $ids);
    }
}
