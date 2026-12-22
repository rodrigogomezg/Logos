<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/Auth.php';
require_once __DIR__ . '/../helpers/LogAcciones.php';
require_once __DIR__ . '/../helpers/Sucursal.php';

/**
 * Usuarios, login y sesión.
 *
 * Multisucursal (Fase 4, docs/plan-multisucursal.md): tres niveles —
 * superadmin (usuarios.rol = 'admin'), admin de sucursal y usuario (filas de
 * usuario_sucursales, rol y permisos POR sucursal). Reglas:
 *   - El superadmin administra a todos.
 *   - El admin de sucursal solo ve y edita usuarios de las sucursales que
 *     administra, y solo los accesos a esas sucursales. Nombre, PIN y activo
 *     de un usuario los puede tocar solo si ese usuario pertenece
 *     únicamente a sucursales que él administra. Nunca crea ni edita
 *     superadmins.
 * Con el modo multisucursal APAGADO todo funciona como antes (usuarios.rol,
 * usuarios.permisos, usuarios.sucursal_ids); además se mantiene espejada
 * usuario_sucursales para que al encender el modo el acceso no cambie.
 */
class UsuariosController {

    public function listar(): void {
        $stmt = DB::get()->query("SELECT id, nombre, rol, activo FROM usuarios WHERE activo = 1 ORDER BY rol = 'admin' DESC, nombre");
        $items = $stmt->fetchAll();
        foreach ($items as &$u) { $u['activo'] = (bool)$u['activo']; }
        unset($u);
        json(200, $items);
    }

    // ── Helpers de alcance (modo multi) ─────────────────────────────────

    /** Sucursales que el usuario actual administra. null = todas (superadmin). */
    private function sucursalesAdministradas(): ?array {
        if (Auth::esSuperadmin()) return null;
        $a = Auth::accesos() ?? [];
        $out = [];
        foreach ($a as $sid => $f) if ($f['rol'] === 'admin') $out[] = (int)$sid;
        return $out;
    }

    /** ¿Las filas de acceso de este usuario caen TODAS en sucursales que administro? */
    private function todoAdministrado(?array $accesos, ?array $adm): bool {
        if ($adm === null) return true;
        if (!$accesos) return false;
        foreach (array_keys($accesos) as $sid) if (!in_array((int)$sid, $adm, true)) return false;
        return true;
    }

    /** ¿Tiene al menos un acceso en una sucursal que administro? */
    private function algoAdministrado(?array $accesos, ?array $adm): bool {
        if ($adm === null) return true;
        if (!$accesos) return false;
        foreach (array_keys($accesos) as $sid) if (in_array((int)$sid, $adm, true)) return true;
        return false;
    }

    public function listarTodos(): void {
        // La ruta la consume también el dashboard (estado de usuarios), así que
        // no puede ser admin-only; pero la matriz de permisos solo viaja a admin.
        $esAdmin = Auth::esAdmin();
        $multi   = Sucursal::modoMulti();
        $cols    = $esAdmin ? "id, nombre, rol, permisos, sucursal_ids, activo" : "id, nombre, rol, activo";
        $stmt = DB::get()->query("SELECT $cols FROM usuarios ORDER BY rol = 'admin' DESC, nombre");
        $items = $stmt->fetchAll();

        if (!$multi) {
            foreach ($items as &$u) {
                $u['activo'] = (bool)$u['activo'];
                if ($esAdmin) {
                    $u['permisos']     = $u['rol'] === 'admin' ? null : (json_decode((string)($u['permisos'] ?? ''), true) ?: []);
                    $u['sucursal_ids'] = isset($u['sucursal_ids']) ? json_decode((string)$u['sucursal_ids'], true) : null;
                }
            }
            unset($u);
            json(200, $items);
        }

        // Modo multi: alcance por sucursal.
        $super = Auth::esSuperadmin();
        $adm   = $esAdmin ? $this->sucursalesAdministradas() : [];
        $perm  = Auth::sucursalesPermitidas(); // null = todas
        $out   = [];
        foreach ($items as $u) {
            $acc = $u['rol'] === 'admin' ? null : Auth::accesosDe((int)$u['id']);
            if (!$super) {
                // Superadmins y usuarios sin accesos asignados no se muestran a
                // quien no es superadmin; el resto, solo si comparte sucursal.
                if ($u['rol'] === 'admin' || $acc === null) continue;
                $ref = $esAdmin ? $adm : ($perm ?? []);
                if (!$this->algoAdministrado($acc, $ref)) continue;
            }
            $fila = [
                'id'     => (int)$u['id'],
                'nombre' => $u['nombre'],
                'rol'    => $u['rol'],
                'activo' => (bool)$u['activo'],
            ];
            if ($esAdmin) {
                $fila['superadmin'] = $u['rol'] === 'admin';
                $fila['permisos']   = $u['rol'] === 'admin' ? null : (json_decode((string)($u['permisos'] ?? ''), true) ?: []);
                $fila['sucursal_ids'] = isset($u['sucursal_ids']) ? json_decode((string)$u['sucursal_ids'], true) : null;
                $lista = [];
                foreach ($acc ?? [] as $sid => $f) {
                    // El admin de sucursal no ve los accesos a sucursales ajenas.
                    if ($adm !== null && !in_array((int)$sid, $adm, true)) continue;
                    $lista[] = ['sucursal_id' => (int)$sid, 'rol' => $f['rol'], 'permisos' => $f['permisos']];
                }
                $fila['accesos'] = $lista;
                // Nombre/PIN/activo: solo si el usuario es enteramente "suyo".
                $fila['editable_global'] = $super || $this->todoAdministrado($acc, $adm);
            }
            $out[] = $fila;
        }
        json(200, $out);
    }

    /**
     * Valida y normaliza la matriz de permisos del body: solo claves de
     * Auth::PERMISOS, valores booleanos, faltantes completados en false.
     * Devuelve el JSON listo para guardar.
     */
    private function validarPermisos($raw): string {
        if (!is_array($raw)) json(400, ['error' => 'permisos debe ser un objeto {clave: bool}']);
        $out = [];
        foreach ($raw as $k => $v) {
            if (!in_array($k, Auth::PERMISOS, true)) {
                json(400, ['error' => "Permiso desconocido: $k"]);
            }
            $out[$k] = (bool)$v;
        }
        foreach (Auth::PERMISOS as $k) { $out[$k] = $out[$k] ?? false; }
        return json_encode($out);
    }

    /**
     * Valida la lista de accesos del body (modo multi):
     *   [{sucursal_id, rol: 'admin'|'user', permisos: {...}}]
     * Devuelve [sucursal_id => ['rol' => ..., 'permisos' => json|null]].
     * Cada sucursal tiene que existir y ser administrada por quien guarda.
     */
    private function validarAccesos($raw, ?array $adm): array {
        if (!is_array($raw)) json(400, ['error' => 'accesos debe ser una lista']);
        $db  = DB::get();
        $out = [];
        foreach ($raw as $a) {
            if (!is_array($a) || !isset($a['sucursal_id']) || !is_numeric($a['sucursal_id'])) {
                json(400, ['error' => 'Cada acceso necesita sucursal_id']);
            }
            $sid = (int)$a['sucursal_id'];
            $rol = ($a['rol'] ?? 'user') === 'admin' ? 'admin' : 'user';
            if (isset($a['rol']) && !in_array($a['rol'], ['admin', 'user'], true)) json(400, ['error' => 'rol inválido']);
            $chk = $db->prepare("SELECT id FROM sucursales WHERE id = ?");
            $chk->execute([$sid]);
            if (!$chk->fetch()) json(404, ['error' => "Sucursal $sid no encontrada"]);
            if ($adm !== null && !in_array($sid, $adm, true)) {
                json(403, ['error' => 'Solo podés asignar accesos a las sucursales que administrás']);
            }
            $out[$sid] = [
                'rol'      => $rol,
                'permisos' => $rol === 'admin' ? null : $this->validarPermisos($a['permisos'] ?? []),
            ];
        }
        return $out;
    }

    /**
     * Reemplaza los accesos de un usuario dentro del alcance de quien guarda
     * ($adm null = todos). Los accesos a sucursales fuera de ese alcance se
     * conservan tal cual. Mantiene usuarios.sucursal_ids espejado.
     */
    private function guardarAccesos(int $usuarioId, array $nuevos, ?array $adm): void {
        $db = DB::get();
        if ($adm === null) {
            $db->prepare("DELETE FROM usuario_sucursales WHERE usuario_id = ?")->execute([$usuarioId]);
        } elseif ($adm) {
            $ph = implode(',', array_fill(0, count($adm), '?'));
            $db->prepare("DELETE FROM usuario_sucursales WHERE usuario_id = ? AND sucursal_id IN ($ph)")
               ->execute(array_merge([$usuarioId], $adm));
        }
        $ins = $db->prepare("INSERT INTO usuario_sucursales (usuario_id, sucursal_id, rol, permisos) VALUES (?, ?, ?, ?)");
        foreach ($nuevos as $sid => $f) $ins->execute([$usuarioId, (int)$sid, $f['rol'], $f['permisos']]);

        $ids = $db->prepare("SELECT sucursal_id FROM usuario_sucursales WHERE usuario_id = ? ORDER BY sucursal_id");
        $ids->execute([$usuarioId]);
        $lista = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        // Sin ninguna sucursal: "[]" (no NULL, que en el esquema viejo es
        // "todas") y se cierran sus sesiones abiertas.
        $db->prepare("UPDATE usuarios SET sucursal_ids = ? WHERE id = ?")
           ->execute([json_encode($lista), $usuarioId]);
        if (!$lista) $db->prepare("DELETE FROM sesiones WHERE usuario_id = ?")->execute([$usuarioId]);
    }

    /**
     * Modo apagado: deja usuario_sucursales espejando usuarios.rol/permisos/
     * sucursal_ids (misma regla que la migración 95), para que al encender
     * el modo multisucursal el acceso efectivo de cada usuario sea el mismo.
     * Tolerante: si la tabla no existe todavía, no hace nada.
     */
    private function sincronizarAccesosLegacy(int $usuarioId): void {
        try {
            $db = DB::get();
            $db->prepare("DELETE FROM usuario_sucursales WHERE usuario_id = ?")->execute([$usuarioId]);
            $db->prepare("
                INSERT IGNORE INTO usuario_sucursales (usuario_id, sucursal_id, rol, permisos)
                SELECT u.id, s.id, 'user', u.permisos
                FROM usuarios u
                JOIN sucursales s
                  ON (u.sucursal_ids IS NULL
                      OR JSON_LENGTH(u.sucursal_ids) = 0
                      OR JSON_CONTAINS(u.sucursal_ids, CAST(s.id AS CHAR)))
                WHERE u.rol <> 'admin' AND u.id = ?
            ")->execute([$usuarioId]);
        } catch (\Throwable $e) {
            error_log('sincronizarAccesosLegacy: ' . $e->getMessage());
        }
    }

    // ── Login y sesión ──────────────────────────────────────────────────

    public function login(): void {
        $body       = json_decode(file_get_contents('php://input'), true);
        $usuario_id = isset($body['usuario_id']) ? (int)$body['usuario_id'] : 0;
        $pin        = (string)($body['pin'] ?? '');

        if (!$usuario_id || $pin === '') json(400, ['error' => 'usuario_id y pin son requeridos']);

        $db = DB::get();

        // Rate limiting: 5 PIN incorrectos bloquean el usuario por 5 minutos.
        // La comparación se hace en SQL para no depender del reloj de PHP.
        $stmt = $db->prepare("
            SELECT TIMESTAMPDIFF(SECOND, NOW(), bloqueado_hasta) AS faltan_seg
            FROM login_intentos WHERE usuario_id = ?
        ");
        $stmt->execute([$usuario_id]);
        $rl = $stmt->fetch();
        if ($rl && $rl['faltan_seg'] !== null && (int)$rl['faltan_seg'] > 0) {
            $min = (int)ceil((int)$rl['faltan_seg'] / 60);
            json(429, ['error' => "Demasiados intentos fallidos. Esperá $min minuto" . ($min > 1 ? 's' : '') . '.']);
        }

        $stmt = $db->prepare("SELECT id, nombre, pin_hash, rol, permisos, sucursal_ids, activo, debe_cambiar_pin FROM usuarios WHERE id = ?");
        $stmt->execute([$usuario_id]);
        $usuario = $stmt->fetch();

        if (!$usuario || !$usuario['activo'] || !password_verify($pin, $usuario['pin_hash'])) {
            $db->prepare("
                INSERT INTO login_intentos (usuario_id, intentos, bloqueado_hasta, actualizado)
                VALUES (?, 1, NULL, NOW())
                ON DUPLICATE KEY UPDATE
                    -- bloqueado_hasta va primero: MySQL evalúa los SET en orden y
                    -- si intentos se reseteara antes, la condición vería el valor nuevo
                    bloqueado_hasta = IF(intentos + 1 >= 5, DATE_ADD(NOW(), INTERVAL 5 MINUTE), bloqueado_hasta),
                    intentos        = IF(intentos + 1 >= 5, 0, intentos + 1),
                    actualizado     = NOW()
            ")->execute([$usuario_id]);
            json(401, ['error' => 'PIN incorrecto']);
        }

        $multi   = Sucursal::modoMulti();
        $esSuper = $usuario['rol'] === 'admin';
        // Multi: accesos por sucursal (null = usuario sin filas → regla de siempre).
        $accesos = ($multi && !$esSuper) ? Auth::accesosDe((int)$usuario['id']) : null;

        // Multi: un usuario sin ninguna sucursal asignada no puede entrar
        // (no tiene dónde operar). Mensaje claro en vez de un POS vacío.
        // (null = migración 95 sin correr: regla de siempre.)
        if ($multi && !$esSuper && $accesos !== null && count($accesos) === 0) {
            json(403, ['error' => 'Tu usuario no tiene ninguna sucursal asignada. Pedile acceso a un administrador.']);
        }

        // Login OK: registrar antes de limpiar contador
        LogAcciones::registrar('login', 'usuario', (int)$usuario['id'], ['rol' => $usuario['rol']], (int)$usuario['id'], $usuario['nombre']);

        $db->prepare("DELETE FROM login_intentos WHERE usuario_id = ?")->execute([$usuario_id]);
        $db->prepare("DELETE FROM sesiones WHERE expira < NOW()")->execute();

        $token       = bin2hex(random_bytes(32));
        $device_name = isset($_SERVER['HTTP_X_DEVICE_NAME']) ? substr(trim($_SERVER['HTTP_X_DEVICE_NAME']), 0, 100) : null;
        $db->prepare("
            INSERT INTO sesiones (token_hash, usuario_id, creado_en, ultimo_uso, expira, device_name)
            VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 7 DAY), ?)
        ")->execute([hash('sha256', $token), (int)$usuario['id'], $device_name]);

        $permisos     = json_decode((string)($usuario['permisos']     ?? ''), true) ?: [];
        $sucursal_ids = json_decode((string)($usuario['sucursal_ids'] ?? ''), true);

        if ($multi && $accesos !== null) {
            // Cajas de las sucursales a las que tiene acceso: todas las de una
            // sucursal donde es admin o tiene 'cajas_todas'; si no, las de venta.
            $todasCajas = $db->query("SELECT id, nombre, tipo, orden, sucursal_id FROM cajas WHERE activo = 1 ORDER BY orden, nombre")->fetchAll();
            $cajas = [];
            foreach ($todasCajas as $c) {
                $f = $accesos[(int)($c['sucursal_id'] ?? 1)] ?? null;
                if ($f === null) continue;
                $verTodasAca = $f['rol'] === 'admin' || !empty($f['permisos']['cajas_todas']);
                if ($verTodasAca || $c['tipo'] === 'venta') $cajas[] = $c;
            }
            $caja_default = null;
            foreach ($cajas as $c) if ($c['tipo'] === 'venta') { $caja_default = ['id' => $c['id'], 'nombre' => $c['nombre'], 'sucursal_id' => $c['sucursal_id']]; break; }
            if ($caja_default === null && $cajas) $caja_default = ['id' => $cajas[0]['id'], 'nombre' => $cajas[0]['nombre'], 'sucursal_id' => $cajas[0]['sucursal_id']];
            $sucursal_ids = array_map('intval', array_keys($accesos));
        } else {
            $verTodas = $esSuper || !empty($permisos['cajas_todas']);

            if ($verTodas) {
                $cajas = $db->query("SELECT id, nombre, tipo, orden, sucursal_id FROM cajas WHERE activo = 1 ORDER BY orden, nombre")->fetchAll();
            } else {
                $cajas = $db->query("SELECT id, nombre, tipo, orden, sucursal_id FROM cajas WHERE activo = 1 AND tipo = 'venta' ORDER BY orden, nombre")->fetchAll();
            }
            // Multi + usuario sin filas con sucursal_ids: solo cajas de esas sucursales.
            if ($multi && !$esSuper && is_array($sucursal_ids) && count($sucursal_ids) > 0) {
                $cajas = array_values(array_filter($cajas, fn($c) => in_array((int)($c['sucursal_id'] ?? 1), array_map('intval', $sucursal_ids), true)));
            }
            // Caja default: los admin arrancan en la caja administrativa ('compra');
            // el resto (incluso con cajas_todas) arranca vendiendo.
            $tipoDefault = $esSuper ? 'compra' : 'venta';
            $stmt = $db->prepare("SELECT id, nombre, sucursal_id FROM cajas WHERE activo = 1 AND tipo = ? ORDER BY orden, nombre LIMIT 1");
            $stmt->execute([$tipoDefault]);
            $caja_default = $stmt->fetch() ?: null;
        }

        // Sucursales accesibles para este usuario. En modo multisucursal
        // también van las desactivadas (con activo=false): se pueden elegir
        // para consultar sus operaciones, no para operar. Con el modo
        // apagado la lista es la misma de siempre (solo activas).
        $condActivo  = $multi ? '1 = 1' : 's.activo = 1';
        if ($sucursal_ids === null || $esSuper || (is_array($sucursal_ids) && count($sucursal_ids) === 0)) {
            $sucursales = $db->query("
                SELECT s.id, s.nombre, s.nombre_fantasia, s.activo,
                       (SELECT id FROM depositos WHERE sucursal_id = s.id AND es_principal = 1 LIMIT 1) AS deposito_principal_id
                FROM sucursales s
                WHERE $condActivo
                ORDER BY s.nombre
            ")->fetchAll();
        } else {
            $placeholders = implode(',', array_fill(0, count($sucursal_ids), '?'));
            $stmt2 = $db->prepare("
                SELECT s.id, s.nombre, s.nombre_fantasia, s.activo,
                       (SELECT id FROM depositos WHERE sucursal_id = s.id AND es_principal = 1 LIMIT 1) AS deposito_principal_id
                FROM sucursales s
                WHERE $condActivo AND s.id IN ($placeholders)
                ORDER BY s.nombre
            ");
            $stmt2->execute(array_map('intval', $sucursal_ids));
            $sucursales = $stmt2->fetchAll();
        }
        foreach ($sucursales as &$s) {
            $s['id']                  = (int)$s['id'];
            $s['activo']              = (bool)$s['activo'];
            $s['deposito_principal_id'] = $s['deposito_principal_id'] ? (int)$s['deposito_principal_id'] : null;
            // Multi: rol del usuario en cada sucursal (para la UI).
            if ($multi) $s['rol'] = $esSuper ? 'admin' : ($accesos[$s['id']]['rol'] ?? 'user');
        }
        unset($s);

        $usuarioOut = [
            'id'               => (int)$usuario['id'],
            'nombre'           => $usuario['nombre'],
            'rol'              => $usuario['rol'],
            'permisos'         => $esSuper ? null : $permisos,
            'sucursal_ids'     => $sucursal_ids,
            'debe_cambiar_pin' => (bool)$usuario['debe_cambiar_pin'],
        ];
        if ($multi) $usuarioOut['superadmin'] = $esSuper;

        json(200, [
            'ok'           => true,
            'token'        => $token,
            'usuario'      => $usuarioOut,
            'cajas'        => $cajas,
            'caja_default' => $caja_default ?: null,
            'sucursales'   => $sucursales,
            'multisucursal' => $multi,
        ]);
    }

    /**
     * POST /usuarios/sesion-sucursal  { sucursal_id }
     * Fija la sucursal activa de la sesión en el servidor. La llama el
     * frontend al elegir caja en el login y al cambiar de sucursal.
     * Devuelve el rol y los permisos efectivos en esa sucursal, para que la
     * UI muestre lo que corresponde (el servidor igual valida todo).
     */
    public function fijarSucursalSesion(): void {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $sid  = isset($body['sucursal_id']) && is_numeric($body['sucursal_id']) ? (int)$body['sucursal_id'] : 0;
        if ($sid < 1) json(400, ['error' => 'sucursal_id requerido']);
        Sucursal::fijarActiva($sid);
        $out = ['ok' => true, 'sucursal_id' => $sid, 'operativa' => Sucursal::estaActiva($sid)];
        if (Sucursal::modoMulti()) $out += Auth::efectivoEn($sid);
        json(200, $out);
    }

    public function logout(): void {
        Auth::cerrarSesion();
        json(200, ['ok' => true]);
    }

    // ── ABM ─────────────────────────────────────────────────────────────

    public function crear(): void {
        $body   = json_decode(file_get_contents('php://input'), true);
        $nombre = trim($body['nombre'] ?? '');
        $pin    = (string)($body['pin'] ?? '');
        $rol    = $body['rol'] ?? 'user';

        if ($nombre === '') json(400, ['error' => 'nombre es requerido']);
        if (!preg_match('/^\d{4,6}$/', $pin)) json(400, ['error' => 'pin debe ser numérico de 4 a 6 dígitos']);
        if (!in_array($rol, ['admin', 'user'], true)) json(400, ['error' => 'rol inválido']);

        $db    = DB::get();
        $multi = Sucursal::modoMulti() && !Auth::modoInstalacion();

        if ($multi) {
            // superadmin: el campo nuevo, o el rol 'admin' de siempre.
            $super = !empty($body['superadmin']) || $rol === 'admin';
            $adm   = $this->sucursalesAdministradas();
            if ($super) {
                Auth::requireSuperadmin();
                $accesos = [];
            } else {
                if (array_key_exists('accesos', $body)) {
                    $accesos = $this->validarAccesos($body['accesos'], $adm);
                } else {
                    // Frontend viejo: sucursal_ids + permisos → rol 'user' en cada una.
                    $ids = (isset($body['sucursal_ids']) && is_array($body['sucursal_ids']) && $body['sucursal_ids'])
                        ? $body['sucursal_ids'] : [Sucursal::activa()];
                    $accesos = $this->validarAccesos(array_map(fn($s) => [
                        'sucursal_id' => $s, 'rol' => 'user', 'permisos' => $body['permisos'] ?? [],
                    ], $ids), $adm);
                }
                if (!$accesos) json(400, ['error' => 'Asigná al menos una sucursal al usuario']);
            }

            $db->beginTransaction();
            $db->prepare("INSERT INTO usuarios (nombre, pin_hash, rol, permisos, sucursal_ids, activo) VALUES (?, ?, ?, ?, NULL, 1)")
               ->execute([
                   $nombre, password_hash($pin, PASSWORD_DEFAULT), $super ? 'admin' : 'user',
                   // Espejo legacy: los permisos de su primera sucursal como usuario.
                   $super ? null : (array_values(array_filter($accesos, fn($f) => $f['permisos'] !== null))[0]['permisos'] ?? $this->validarPermisos([])),
               ]);
            $new_id = (int)$db->lastInsertId();
            if (!$super) $this->guardarAccesos($new_id, $accesos, null);
            $db->commit();

            LogAcciones::registrar('crear_usuario', 'usuario', $new_id, [
                'nombre' => $nombre, 'superadmin' => $super,
                'accesos' => array_map(fn($f) => $f['rol'], $accesos),
            ]);
            json(200, ['ok' => true, 'id' => $new_id]);
        }

        // Permisos granulares: admin no los usa (NULL); user arranca con lo que
        // venga en el body o todo en false (plantilla Vendedor).
        $permisos     = null;
        $sucursal_ids = null;
        if ($rol === 'user') {
            $permisos = $this->validarPermisos($body['permisos'] ?? []);
            if (isset($body['sucursal_ids']) && is_array($body['sucursal_ids']) && count($body['sucursal_ids']) > 0) {
                $sucursal_ids = json_encode(array_map('intval', $body['sucursal_ids']));
            }
        }

        $db->prepare("INSERT INTO usuarios (nombre, pin_hash, rol, permisos, sucursal_ids, activo) VALUES (?, ?, ?, ?, ?, 1)")
           ->execute([$nombre, password_hash($pin, PASSWORD_DEFAULT), $rol, $permisos, $sucursal_ids]);
        $new_id = (int)$db->lastInsertId();
        $this->sincronizarAccesosLegacy($new_id);

        LogAcciones::registrar('crear_usuario', 'usuario', $new_id, ['nombre' => $nombre, 'rol' => $rol]);

        json(200, ['ok' => true, 'id' => $new_id]);
    }

    /** ¿El usuario es el único admin activo del sistema? */
    private function esUltimoAdmin(int $id): bool {
        $db = DB::get();
        $stmt = $db->prepare("SELECT rol, activo FROM usuarios WHERE id = ?");
        $stmt->execute([$id]);
        $u = $stmt->fetch();
        if (!$u || $u['rol'] !== 'admin' || !(int)$u['activo']) return false;
        $otros = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin' AND activo = 1")->fetchColumn();
        return $otros <= 1;
    }

    /**
     * Modo multi: corta si quien guarda no puede tocar a este usuario.
     * Devuelve [accesos actuales del usuario, sucursales administradas].
     */
    private function controlarAlcanceSobre(array $objetivo, bool $tocaGlobal): array {
        $adm = $this->sucursalesAdministradas();
        $acc = $objetivo['rol'] === 'admin' ? null : Auth::accesosDe((int)$objetivo['id']);
        if ($adm === null) return [$acc, null];
        if ($objetivo['rol'] === 'admin') json(403, ['error' => 'Solo el administrador general puede modificar a otro administrador general']);
        if (!$this->algoAdministrado($acc, $adm)) json(404, ['error' => 'Usuario no encontrado']);
        if ($tocaGlobal && !$this->todoAdministrado($acc, $adm)) {
            json(403, ['error' => 'Este usuario también trabaja en otras sucursales: su nombre, PIN o estado solo los cambia el administrador general']);
        }
        return [$acc, $adm];
    }

    public function actualizar(int $id): void {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!$body) json(400, ['error' => 'Body JSON inválido']);

        $db = DB::get();
        $check = $db->prepare("SELECT id, rol FROM usuarios WHERE id = ?");
        $check->execute([$id]);
        $objetivo = $check->fetch();
        if (!$objetivo) json(404, ['error' => 'Usuario no encontrado']);

        $nombre = array_key_exists('nombre', $body) ? trim($body['nombre']) : null;
        $rol    = $body['rol'] ?? null;
        $activo = array_key_exists('activo', $body) ? ($body['activo'] ? 1 : 0) : null;
        $pin    = isset($body['pin']) ? (string)$body['pin'] : '';

        if ($nombre !== null && $nombre === '') json(400, ['error' => 'nombre es requerido']);
        if ($rol !== null && !in_array($rol, ['admin', 'user'], true)) json(400, ['error' => 'rol inválido']);
        if ($pin !== '' && !preg_match('/^\d{4,6}$/', $pin)) json(400, ['error' => 'pin debe ser numérico de 4 a 6 dígitos']);

        $multi = Sucursal::modoMulti() && !Auth::modoInstalacion();
        $adm   = null;
        $esSuperObjetivo = $objetivo['rol'] === 'admin';

        if ($multi) {
            // Cambiar el PIN propio (paso forzado de "PIN de fábrica" en el
            // login) siempre se permite: es la misma persona.
            $soloPinPropio = $pin !== '' && $nombre === null && $rol === null && $activo === null
                && !array_key_exists('accesos', $body) && !array_key_exists('superadmin', $body)
                && (int)(Auth::usuarioActual()['id'] ?? 0) === $id;
            if (!$soloPinPropio) {
                $tocaGlobal = $nombre !== null || $activo !== null || $pin !== '';
                [, $adm] = $this->controlarAlcanceSobre($objetivo, $tocaGlobal);
            }
            // Nivel superadmin: campo nuevo, o el rol de siempre.
            if (array_key_exists('superadmin', $body)) $rol = $body['superadmin'] ? 'admin' : 'user';
            if ($rol !== null && $rol !== $objetivo['rol']) Auth::requireSuperadmin();
            if ($rol === 'user' && $esSuperObjetivo && !array_key_exists('accesos', $body)) {
                json(400, ['error' => 'Para quitarle el nivel de administrador general, asignale al menos una sucursal']);
            }
        }

        // No dejar el sistema sin ningún administrador activo
        if (($rol === 'user' || $activo === 0) && ($rol !== null || $activo !== null) && $this->esUltimoAdmin($id)) {
            json(409, ['error' => 'Es el único administrador activo. Nombrá otro administrador antes de degradarlo o desactivarlo.']);
        }

        $accesosNuevos = null;
        if ($multi && array_key_exists('accesos', $body) && ($rol ?? $objetivo['rol']) !== 'admin') {
            $accesosNuevos = $this->validarAccesos($body['accesos'], $adm);
            if (!$accesosNuevos && $adm === null) {
                json(400, ['error' => 'Asigná al menos una sucursal al usuario']);
            }
        }

        $db->beginTransaction();

        // Al desactivar un usuario, matar sus sesiones abiertas
        if ($activo === 0) {
            $db->prepare("DELETE FROM sesiones WHERE usuario_id = ?")->execute([$id]);
        }

        if ($pin !== '') {
            // Un PIN nuevo siempre limpia debe_cambiar_pin — ya sea que lo haya
            // tocado un admin desde Configuración o el propio usuario desde el
            // paso forzado de "PIN de fábrica" en el login (ver migrate/74_fix_admin_semilla.sql).
            $db->prepare("UPDATE usuarios SET nombre = COALESCE(?, nombre), rol = COALESCE(?, rol), activo = COALESCE(?, activo), pin_hash = ?, debe_cambiar_pin = 0 WHERE id = ?")
               ->execute([$nombre, $rol, $activo, password_hash($pin, PASSWORD_DEFAULT), $id]);
        } else {
            $db->prepare("UPDATE usuarios SET nombre = COALESCE(?, nombre), rol = COALESCE(?, rol), activo = COALESCE(?, activo) WHERE id = ?")
               ->execute([$nombre, $rol, $activo, $id]);
        }

        // Permisos granulares: si viene la matriz, validarla y guardarla.
        // Al promover a admin la matriz se limpia (NULL = acceso total implícito).
        if ($rol === 'admin') {
            $db->prepare("UPDATE usuarios SET permisos = NULL, sucursal_ids = NULL WHERE id = ?")->execute([$id]);
            if ($multi) {
                try { $db->prepare("DELETE FROM usuario_sucursales WHERE usuario_id = ?")->execute([$id]); }
                catch (\Throwable $e) { error_log('UsuariosController::actualizar: ' . $e->getMessage()); }
            }
        } elseif (array_key_exists('permisos', $body) && !$multi) {
            $db->prepare("UPDATE usuarios SET permisos = ? WHERE id = ?")
               ->execute([$this->validarPermisos($body['permisos']), $id]);
        }

        // sucursal_ids (modo apagado): null = todas, [] vacío = todas, [1,2] = solo esas
        if (!$multi && $rol !== 'admin' && array_key_exists('sucursal_ids', $body)) {
            $ids = $body['sucursal_ids'];
            $encoded = (is_array($ids) && count($ids) > 0)
                ? json_encode(array_map('intval', $ids))
                : null;
            $db->prepare("UPDATE usuarios SET sucursal_ids = ? WHERE id = ?")->execute([$encoded, $id]);
        }

        if ($multi) {
            if ($accesosNuevos !== null) $this->guardarAccesos($id, $accesosNuevos, $adm);
        } else {
            $this->sincronizarAccesosLegacy($id);
        }

        $db->commit();

        LogAcciones::registrar('editar_usuario', 'usuario', $id, [
            'nombre'       => $nombre,
            'rol'          => $rol,
            'activo'       => $activo,
            'pin_cambiado' => $pin !== '',
            'accesos'      => $accesosNuevos !== null ? array_map(fn($f) => $f['rol'], $accesosNuevos) : null,
        ]);

        json(200, ['ok' => true]);
    }

    public function eliminar(int $id): void {
        $db = DB::get();
        $check = $db->prepare("SELECT id, nombre, rol FROM usuarios WHERE id = ?");
        $check->execute([$id]);
        $usuario_a_eliminar = $check->fetch();
        if (!$usuario_a_eliminar) json(404, ['error' => 'Usuario no encontrado']);

        // Multi: el admin de sucursal solo elimina usuarios enteramente suyos.
        if (Sucursal::modoMulti() && !Auth::modoInstalacion()) {
            $this->controlarAlcanceSobre($usuario_a_eliminar, true);
        }

        if ($this->esUltimoAdmin($id)) {
            json(409, ['error' => 'Es el único administrador activo. Nombrá otro administrador antes de eliminarlo.']);
        }

        // Con historial (ventas, turnos, movimientos) no se elimina: se desactiva,
        // para no dejar registros huérfanos sin autor.
        foreach ([['ventas', 'usuario_id'], ['caja_turnos', 'usuario_id'], ['caja_movimientos', 'usuario_id']] as [$tabla, $col]) {
            $s = $db->prepare("SELECT COUNT(*) FROM $tabla WHERE $col = ?");
            $s->execute([$id]);
            if ((int)$s->fetchColumn() > 0) {
                json(409, ['error' => 'El usuario tiene operaciones registradas. Desactivalo en lugar de eliminarlo.']);
            }
        }

        $db->prepare("DELETE FROM sesiones WHERE usuario_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM login_intentos WHERE usuario_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM usuarios WHERE id = ?")->execute([$id]);

        LogAcciones::registrar('eliminar_usuario', 'usuario', $id, ['nombre' => $usuario_a_eliminar['nombre']]);

        json(200, ['ok' => true]);
    }
}
