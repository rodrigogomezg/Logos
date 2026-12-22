<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/Sucursal.php';
require_once __DIR__ . '/../helpers/LogAcciones.php';
require_once __DIR__ . '/LicenciaController.php';

class SucursalesController {

    public function listar(): void {
        $db    = DB::get();
        $todas = isset($_GET['todas']) && $_GET['todas'] === '1' && Auth::esAdmin();

        $where = $todas ? '' : 'WHERE activo = 1';
        $sel   = "
            SELECT s.id, s.nombre, s.nombre_fantasia, s.domicilio, s.telefono, s.email,
                   s.punto_venta, s.activo, s.creado_en, %s
                   (SELECT id FROM depositos WHERE sucursal_id = s.id AND es_principal = 1 LIMIT 1) AS deposito_principal_id
            FROM sucursales s $where ORDER BY s.nombre
        ";
        try {
            $rows = $db->query(sprintf($sel, 's.iibb, s.website, s.pv_propio,'))->fetchAll();
        } catch (PDOException $e) {
            // Migración 86 sin aplicar en esta PC: el listado sigue andando
            // con las columnas de siempre.
            error_log('SucursalesController::listar sin columnas de la migración 86: ' . $e->getMessage());
            $rows = $db->query(sprintf($sel, 'NULL AS iibb, NULL AS website, 0 AS pv_propio,'))->fetchAll();
        }

        foreach ($rows as &$r) {
            $r['id']                   = (int)$r['id'];
            $r['punto_venta']          = $r['punto_venta'] !== null ? (int)$r['punto_venta'] : null;
            $r['pv_propio']            = (bool)$r['pv_propio'];
            $r['activo']               = (bool)$r['activo'];
            $r['deposito_principal_id'] = $r['deposito_principal_id'] !== null ? (int)$r['deposito_principal_id'] : null;
        }
        unset($r);
        // Vínculo con el Hub de cada sucursal: solo para el superadmin, y del
        // token solo los últimos 4 caracteres (para reconocerlo).
        if (Sucursal::modoMulti() && Auth::esSuperadmin()) {
            try {
                $hub = $db->query("SELECT id, hub_estado, hub_verificado_en, RIGHT(hub_token, 4) AS fin FROM sucursales")
                          ->fetchAll(PDO::FETCH_UNIQUE);
            } catch (\Throwable $e) {
                $hub = []; // migración 97 sin aplicar
            }
            foreach ($rows as &$r) {
                $h = $hub[$r['id']] ?? null;
                $r['hub_token_fin']     = $h && $h['fin'] !== null ? $h['fin'] : null;
                $r['hub_estado']        = $h['hub_estado'] ?? null;
                $r['hub_verificado_en'] = $h['hub_verificado_en'] ?? null;
            }
            unset($r);
        }
        // Modo multi: "vender sin stock" propio de la sucursal (null = el de la empresa).
        if (Sucursal::modoMulti()) {
            try {
                $vss = $db->query("SELECT id, ventas_sin_stock FROM sucursales")->fetchAll(PDO::FETCH_KEY_PAIR);
            } catch (\Throwable $e) {
                $vss = []; // migración 93 sin aplicar
            }
            foreach ($rows as &$r) {
                $v = $vss[$r['id']] ?? null;
                $r['ventas_sin_stock'] = $v === null ? null : (bool)$v;
            }
            unset($r);
            // Admin de sucursal / usuario: solo las sucursales a las que tiene
            // acceso. "Todas las sucursales" es del superadmin (M5).
            $perm = Auth::sucursalesPermitidas();
            if ($perm !== null) {
                $rows = array_values(array_filter($rows, fn($r) => in_array($r['id'], $perm, true)));
            }
        }
        json(200, $rows);
    }

    public function crear(): void {
        Auth::requireSuperadmin();
        // Agregar una sucursal implica el modo multisucursal, y ese modo lo
        // habilita solo soporte / el Hub (decisión 15/12/2026): cada sucursal
        // nueva tiene un cargo extra y se da de alta primero en el Hub.
        if (!Sucursal::modoMulti()) {
            json(403, ['error' => 'Para agregar sucursales hay que habilitar el modo multisucursal. Contactá a soporte.']);
        }
        $body   = json_decode(file_get_contents('php://input'), true) ?? [];
        $nombre = trim($body['nombre'] ?? '');
        if ($nombre === '') json(400, ['error' => 'nombre es requerido']);
        if (mb_strlen($nombre) > 100) json(400, ['error' => 'El nombre es demasiado largo (máximo 100)']);

        $pv = self::puntoVentaBody($body);

        $db = DB::get();
        self::exigirCupo($db);
        $hub = self::hubTokenBody($db, $body, 0);

        $db->beginTransaction();
        try {
            $vals = [$nombre];
            foreach (self::CAMPOS_TEXTO as $c) $vals[] = trim((string)($body[$c] ?? '')) ?: null;
            $vals[] = $pv;
            $vals[] = !empty($body['pv_propio']) ? 1 : 0;
            $db->prepare("
                INSERT INTO sucursales (nombre, nombre_fantasia, domicilio, telefono, email, iibb, website, punto_venta, pv_propio, activo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ")->execute($vals);
            $id = (int)$db->lastInsertId();
            if (is_array($hub)) self::guardarHub($db, $id, $hub);

            // Toda sucursal nueva nace con un depósito y una caja de venta
            // (decisión C3): queda lista para operar sin pasos extra.
            $db->prepare("INSERT INTO depositos (sucursal_id, nombre, es_principal, activo) VALUES (?, 'Depósito Principal', 1, 1)")
               ->execute([$id]);
            $orden = (int)$db->query("SELECT COALESCE(MAX(orden), 0) + 1 FROM cajas")->fetchColumn();
            $db->prepare("INSERT INTO cajas (sucursal_id, nombre, tipo, activo, orden) VALUES (?, ?, 'venta', 1, ?)")
               ->execute([$id, mb_substr('Caja ' . $nombre, 0, 100), $orden]);
            $cajaId = (int)$db->lastInsertId();
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        LogAcciones::registrar('crear_sucursal', 'sucursal', $id, ['nombre' => $nombre, 'caja_id' => $cajaId]);
        json(201, ['ok' => true, 'id' => $id, 'caja_id' => $cajaId]);
    }

    /**
     * Cupo de la licencia: el Hub informa cuántas sucursales habilita el
     * cliente (cada una se da de alta primero allá, con su cargo). Si el Hub
     * no lo informó todavía (null), no se limita nada.
     */
    private static function exigirCupo(PDO $db): void {
        $hab = LicenciaController::sucursalesHabilitadas();
        if ($hab === null) return;
        $activas = (int)$db->query("SELECT COUNT(*) FROM sucursales WHERE activo = 1")->fetchColumn();
        if ($activas >= $hab) {
            json(403, ['error' => "Tu licencia habilita $hab " . ($hab === 1 ? 'sucursal' : 'sucursales') .
                " y ya hay $activas activas. Para sumar otra, primero hay que darla de alta en la licencia (contactá a soporte)."]);
        }
    }

    /**
     * hub_token del body. false = no viene (no se toca); null = desvincular;
     * array = token validado ['token', 'estado']. Solo el superadmin.
     */
    private static function hubTokenBody(PDO $db, array $body, int $id): array|null|false {
        if (!array_key_exists('hub_token', $body)) return false;
        Auth::requireSuperadmin();
        $t = trim((string)($body['hub_token'] ?? ''));
        if ($t === '') return null;
        if ($id === 1) json(400, ['error' => 'La sucursal principal usa el token de la licencia (el del asistente de instalación).']);
        if (!preg_match('/^[A-Za-z0-9_\-]{16,64}$/', $t)) {
            json(400, ['error' => 'El token de la sucursal no es válido. Copialo completo, sin espacios.']);
        }
        if ($t === LicenciaController::tokenPrincipal()) {
            json(409, ['error' => 'Ese es el token de la licencia principal (sucursal 1). Cada sucursal tiene el suyo.', 'codigo' => 'token_duplicado']);
        }
        try {
            $st = $db->prepare("SELECT nombre FROM sucursales WHERE hub_token = ? AND id <> ?");
            $st->execute([$t, $id]);
            $otra = $st->fetchColumn();
        } catch (\Throwable $e) {
            json(409, ['error' => 'Falta una actualización de la base para vincular el token. Reiniciá el programa.']);
        }
        if ($otra !== false) {
            json(409, ['error' => "Ese token ya está vinculado a la sucursal \"$otra\".", 'codigo' => 'token_duplicado']);
        }
        // Se valida contra el Hub. Solo un rechazo explícito (401) frena: sin
        // conexión se guarda igual y lo confirma el próximo heartbeat.
        $r = LicenciaController::consultarToken($t);
        if ($r['http_code'] === 401) {
            json(400, ['error' => 'La licencia rechazó ese token (no existe o la sucursal está dada de baja).']);
        }
        return ['token' => $t, 'estado' => $r['data']['estado'] ?? null];
    }

    /** Vincula (array) o desvincula (null) el token del Hub de una sucursal. */
    private static function guardarHub(PDO $db, int $id, ?array $hub): void {
        // hub_verificado_en arranca al vincular: el plazo de 15 días corre desde ahí.
        $ahora = (new DateTimeImmutable('now', new DateTimeZone('America/Argentina/Buenos_Aires')))->format('Y-m-d H:i:s');
        $db->prepare("UPDATE sucursales SET hub_token = ?, hub_estado = ?, hub_verificado_en = ? WHERE id = ?")
           ->execute($hub === null ? [null, null, null, $id] : [$hub['token'], $hub['estado'], $ahora, $id]);
    }

    /** Campos de texto propios de una sucursal (vacío = se usa el de la empresa). */
    private const CAMPOS_TEXTO = ['nombre_fantasia', 'domicilio', 'telefono', 'email', 'iibb', 'website'];

    /** punto_venta del body: null si viene vacío; 400 si es inválido. */
    private static function puntoVentaBody(array $body): ?int {
        $v = $body['punto_venta'] ?? null;
        if ($v === null || $v === '') return null;
        if (!is_numeric($v) || (int)$v < 1 || (int)$v > 99999) json(400, ['error' => 'Punto de venta inválido']);
        return (int)$v;
    }

    public function actualizar(int $id): void {
        // Admin de esa sucursal (superadmin: cualquiera).
        Auth::requireAdminDe($id);
        $body = json_decode(file_get_contents('php://input'), true) ?? [];

        $db   = DB::get();
        $stmt = $db->prepare("SELECT id FROM sucursales WHERE id = ?");
        $stmt->execute([$id]);
        if (!$stmt->fetch()) json(404, ['error' => 'Sucursal no encontrada']);

        $sets    = [];
        $params  = [];
        if (array_key_exists('nombre', $body)) {
            $nombre = trim((string)$body['nombre']);
            if ($nombre === '') json(400, ['error' => 'El nombre no puede quedar vacío']);
            $sets[]   = 'nombre = ?';
            $params[] = $nombre;
        }
        foreach (self::CAMPOS_TEXTO as $c) {
            if (array_key_exists($c, $body)) {
                $sets[]   = "$c = ?";
                $params[] = trim((string)$body[$c]) ?: null;
            }
        }
        if (array_key_exists('punto_venta', $body)) {
            $sets[]   = 'punto_venta = ?';
            $params[] = self::puntoVentaBody($body);
        }
        if (array_key_exists('pv_propio', $body)) {
            $sets[]   = 'pv_propio = ?';
            $params[] = $body['pv_propio'] ? 1 : 0;
        }
        if (array_key_exists('activo', $body)) {
            // Activar/desactivar una sucursal es de la empresa (y del Hub). Los
            // formularios mandan "activo" siempre: solo un CAMBIO lo exige.
            $act = $db->prepare("SELECT activo FROM sucursales WHERE id = ?");
            $act->execute([$id]);
            $estabaActiva = (bool)$act->fetchColumn();
            if ($estabaActiva !== (bool)$body['activo']) Auth::requireSuperadmin();
            // Reactivar ocupa un lugar de la licencia.
            if (!$estabaActiva && $body['activo']) self::exigirCupo($db);
            // Siempre tiene que quedar al menos una sucursal activa operando.
            if (!$body['activo']) {
                $otras = $db->prepare("SELECT COUNT(*) FROM sucursales WHERE activo = 1 AND id <> ?");
                $otras->execute([$id]);
                if ((int)$otras->fetchColumn() === 0) {
                    json(409, ['error' => 'Tiene que quedar al menos una sucursal activa. No se puede desactivar la única.']);
                }
            }
            $sets[]   = 'activo = ?';
            $params[] = $body['activo'] ? 1 : 0;
        }
        $vssCambia = Sucursal::modoMulti() && array_key_exists('ventas_sin_stock', $body);
        $hub       = Sucursal::modoMulti() ? self::hubTokenBody($db, $body, $id) : false;
        if (empty($sets) && !$vssCambia && $hub === false) json(400, ['error' => 'Nada que actualizar']);
        if ($hub !== false) {
            self::guardarHub($db, $id, $hub);
            LogAcciones::registrar($hub === null ? 'desvincular_token_sucursal' : 'vincular_token_sucursal', 'sucursal', $id, []);
        }

        if ($sets) {
            $params[] = $id;
            $db->prepare("UPDATE sucursales SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
        }
        // "Vender sin stock" de la sucursal: null = lo de la empresa.
        if ($vssCambia) {
            $v = $body['ventas_sin_stock'];
            $v = ($v === null || $v === '') ? null : ($v ? 1 : 0);
            try {
                $db->prepare("UPDATE sucursales SET ventas_sin_stock = ? WHERE id = ?")->execute([$v, $id]);
            } catch (\Throwable $e) {
                json(409, ['error' => 'Falta una actualización de la base para guardar esto. Reiniciá el programa.']);
            }
        }
        json(200, ['ok' => true]);
    }

    public function eliminar(int $id): void {
        Auth::requireSuperadmin();
        $db    = DB::get();
        $check = $db->prepare("SELECT id FROM sucursales WHERE id = ?");
        $check->execute([$id]);
        if (!$check->fetch()) json(404, ['error' => 'Sucursal no encontrada']);

        // La sucursal 1 no se elimina nunca: es el DEFAULT de sucursal_id en
        // cajas, ventas, compras, turnos, cierres, movimientos, CC y bitácora.
        // Borrarla rompería por FK cualquier INSERT que dependa de ese default.
        // Se puede renombrar o desactivar (si queda otra activa).
        if ($id === 1) {
            json(409, ['error' => 'La sucursal principal no se puede eliminar. Podés renombrarla o desactivarla.']);
        }

        // Tiene que quedar siempre al menos una — varias tablas dependen de
        // que exista sucursal_id=1 (ver schema_limpio.sql, comentario del
        // seed mínimo garantizado).
        $total = (int)$db->query("SELECT COUNT(*) FROM sucursales")->fetchColumn();
        if ($total <= 1) {
            json(409, ['error' => 'Tiene que existir al menos una sucursal. No se puede eliminar la única que queda.']);
        }

        // Con historial (ventas, compras, turnos, cheques, movimientos) no se
        // elimina: se desactiva, para no dejar esos registros huérfanos. Las
        // cajas sin ninguna operación no cuentan: toda sucursal nueva nace con
        // una caja automática, y tiene que poder borrarse si se creó por error.
        foreach (['ventas', 'compras', 'caja_turnos', 'caja_movimientos', 'cheques', 'gastos'] as $tabla) {
            $s = $db->prepare("SELECT COUNT(*) FROM $tabla WHERE sucursal_id = ?");
            $s->execute([$id]);
            if ((int)$s->fetchColumn() > 0) {
                json(409, ['error' => 'La sucursal tiene cajas u operaciones registradas. Desactivala en lugar de eliminarla.']);
            }
        }
        $s = $db->prepare("SELECT COUNT(*) FROM caja_turnos t JOIN cajas c ON c.id = t.caja_id WHERE c.sucursal_id = ?");
        $s->execute([$id]);
        if ((int)$s->fetchColumn() > 0) {
            json(409, ['error' => 'La sucursal tiene cajas u operaciones registradas. Desactivala en lugar de eliminarla.']);
        }

        // Stock real cargado en algún depósito de esta sucursal tampoco se
        // puede perder.
        $stockCheck = $db->prepare("
            SELECT COUNT(*) FROM stock_depositos sd
            JOIN depositos d ON d.id = sd.deposito_id
            WHERE d.sucursal_id = ? AND sd.stock_actual <> 0
        ");
        $stockCheck->execute([$id]);
        if ((int)$stockCheck->fetchColumn() > 0) {
            json(409, ['error' => 'Hay stock cargado en depósitos de esta sucursal. Desactivala en lugar de eliminarla.']);
        }

        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM cajas WHERE sucursal_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM depositos WHERE sucursal_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM sucursales WHERE id = ?")->execute([$id]);
            $db->commit();
        } catch (PDOException $e) {
            $db->rollBack();
            // Alguna referencia que no se chequeó arriba (FK): no se borra nada.
            error_log('SucursalesController::eliminar: ' . $e->getMessage());
            json(409, ['error' => 'La sucursal tiene datos asociados. Desactivala en lugar de eliminarla.']);
        }
        LogAcciones::registrar('eliminar_sucursal', 'sucursal', $id, []);
        json(200, ['ok' => true]);
    }

    public function depositos(): void {
        $sucursal_id = isset($_GET['sucursal_id']) && is_numeric($_GET['sucursal_id']) ? (int)$_GET['sucursal_id'] : null;

        $db = DB::get();
        // Depósito central (migración 87): lo usan todas las sucursales, así
        // que en modo multisucursal aparece en la lista de cualquiera. Si la
        // migración no corrió en esta PC, la lista sigue como siempre.
        $hayCentral = self::tieneColumnaCentral($db);
        $colCentral = $hayCentral ? 'd.es_central' : '0 AS es_central';
        $conCentral = $hayCentral && Sucursal::modoMulti();
        if ($sucursal_id) {
            $rows = $db->prepare("
                SELECT d.id, d.sucursal_id, s.nombre AS sucursal_nombre,
                       d.nombre, d.descripcion, d.es_principal, $colCentral, d.activo, d.creado_en
                FROM depositos d
                JOIN sucursales s ON s.id = d.sucursal_id
                WHERE d.sucursal_id = ?" . ($conCentral ? " OR d.es_central = 1" : "") . "
                ORDER BY d.es_principal DESC, d.nombre
            ");
            $rows->execute([$sucursal_id]);
        } else {
            $rows = $db->query("
                SELECT d.id, d.sucursal_id, s.nombre AS sucursal_nombre,
                       d.nombre, d.descripcion, d.es_principal, $colCentral, d.activo, d.creado_en
                FROM depositos d
                JOIN sucursales s ON s.id = d.sucursal_id
                WHERE d.activo = 1
                ORDER BY s.nombre, d.es_principal DESC, d.nombre
            ");
        }
        $data = $rows->fetchAll();
        foreach ($data as &$r) {
            $r['id']          = (int)$r['id'];
            $r['sucursal_id'] = (int)$r['sucursal_id'];
            $r['es_principal'] = (bool)$r['es_principal'];
            $r['es_central']  = (bool)$r['es_central'];
            $r['activo']      = (bool)$r['activo'];
        }
        json(200, $data);
    }

    private static function tieneColumnaCentral(PDO $db): bool {
        try {
            return (bool)$db->query("SHOW COLUMNS FROM depositos LIKE 'es_central'")->fetch();
        } catch (Throwable $e) {
            return false;
        }
    }

    public function crearDeposito(): void {
        Auth::requireAdmin();
        $body        = json_decode(file_get_contents('php://input'), true) ?? [];
        $sucursal_id = isset($body['sucursal_id']) ? (int)$body['sucursal_id'] : 0;
        $nombre      = trim($body['nombre'] ?? '');

        if (!$sucursal_id) json(400, ['error' => 'sucursal_id requerido']);
        Auth::requireAdminDe($sucursal_id);
        // El depósito central es de toda la empresa.
        if (!empty($body['es_central'])) Auth::requireSuperadmin();
        if ($nombre === '') json(400, ['error' => 'nombre es requerido']);

        $db   = DB::get();
        $stmt = $db->prepare("SELECT id FROM sucursales WHERE id = ? AND activo = 1");
        $stmt->execute([$sucursal_id]);
        if (!$stmt->fetch()) json(404, ['error' => 'Sucursal no encontrada']);

        $db->prepare("
            INSERT INTO depositos (sucursal_id, nombre, descripcion, es_principal, activo)
            VALUES (?, ?, ?, 0, 1)
        ")->execute([
            $sucursal_id,
            $nombre,
            trim($body['descripcion'] ?? '') ?: null,
        ]);
        $id = (int)$db->lastInsertId();
        if (!empty($body['es_central']) && Sucursal::modoMulti() && self::tieneColumnaCentral($db)) {
            $db->prepare("UPDATE depositos SET es_central = 1 WHERE id = ?")->execute([$id]);
        }
        json(201, ['ok' => true, 'id' => $id]);
    }

    public function actualizarDeposito(int $id): void {
        Auth::requireAdmin();
        $body = json_decode(file_get_contents('php://input'), true) ?? [];

        $db   = DB::get();
        $stmt = $db->prepare("SELECT id, sucursal_id FROM depositos WHERE id = ?");
        $stmt->execute([$id]);
        $dep = $stmt->fetch();
        if (!$dep) json(404, ['error' => 'Depósito no encontrado']);
        Auth::requireAdminDe((int)$dep['sucursal_id']);
        // El central (o volverlo central) es de toda la empresa.
        if (Sucursal::modoMulti() && self::tieneColumnaCentral($db)) {
            $c = $db->prepare("SELECT es_central FROM depositos WHERE id = ?");
            $c->execute([$id]);
            $esCentral = (int)$c->fetchColumn() === 1;
            $cambia    = array_key_exists('es_central', $body) && (bool)$body['es_central'] !== $esCentral;
            if ($esCentral || $cambia) Auth::requireSuperadmin();
        }

        // Establecer como principal: desactivar el anterior de esta sucursal primero
        if (!empty($body['es_principal'])) {
            $db->prepare("UPDATE depositos SET es_principal = 0 WHERE sucursal_id = ?")->execute([$dep['sucursal_id']]);
            $db->prepare("UPDATE depositos SET es_principal = 1 WHERE id = ?")->execute([$id]);
        }

        $sets   = [];
        $params = [];
        if (array_key_exists('nombre', $body)) {
            $sets[]   = 'nombre = ?';
            $params[] = trim((string)$body['nombre']) ?: 'Depósito';
        }
        if (array_key_exists('descripcion', $body)) {
            $sets[]   = 'descripcion = ?';
            $params[] = trim((string)$body['descripcion']) ?: null;
        }
        if (array_key_exists('activo', $body)) {
            $sets[]   = 'activo = ?';
            $params[] = $body['activo'] ? 1 : 0;
        }
        if (array_key_exists('es_central', $body) && Sucursal::modoMulti() && self::tieneColumnaCentral($db)) {
            $sets[]   = 'es_central = ?';
            $params[] = $body['es_central'] ? 1 : 0;
        }
        if (!empty($sets)) {
            $params[] = $id;
            $db->prepare("UPDATE depositos SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
        }
        json(200, ['ok' => true]);
    }

    public function stockDeposito(): void {
        Auth::requirePermiso('costos');
        $deposito_id = isset($_GET['deposito_id']) ? (int)$_GET['deposito_id'] : 0;
        if (!$deposito_id) json(400, ['error' => 'deposito_id requerido']);

        $db = DB::get();
        $stmt = $db->prepare("
            SELECT p.id, p.codigo, p.nombre, p.categoria, p.marca,
                   COALESCE(sd.stock_actual, 0) AS stock_deposito,
                   p.stock_actual               AS stock_total,
                   p.stock_minimo,
                   p.costo_actual
            FROM productos p
            LEFT JOIN stock_depositos sd ON sd.producto_id = p.id AND sd.deposito_id = ?
            WHERE p.activo = 1
            ORDER BY p.nombre
        ");
        $stmt->execute([$deposito_id]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['id']            = (int)$r['id'];
            $r['stock_deposito'] = (float)$r['stock_deposito'];
            $r['stock_total']   = (float)$r['stock_total'];
            $r['stock_minimo']  = (float)$r['stock_minimo'];
            $r['costo_actual']  = (float)$r['costo_actual'];
        }
        json(200, $rows);
    }
}
