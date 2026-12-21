<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/Auth.php';
require_once __DIR__ . '/../helpers/Validadores.php';
require_once __DIR__ . '/../helpers/LogAcciones.php';
require_once __DIR__ . '/../helpers/Sucursal.php';

/**
 * Gastos del negocio (pantalla "Servicios y gastos").
 *
 * Origen 'caja': además del gasto crea un `retiro` en el turno abierto de esa
 * caja (caja_movimientos), así el arqueo y el cierre lo descuentan solos —
 * mismo mecanismo que las compras. Origen 'afuera': no toca la caja.
 *
 * Todo el controller exige el permiso 'gastos'.
 */
class GastosController {

    private const MEDIOS   = ['efectivo', 'transferencia', 'tarjeta'];
    private const ORIGENES = ['caja', 'afuera'];

    private static function fechaOpcional(?string $s): ?string {
        if ($s === null || $s === '') return null;
        try { return Validadores::validarFecha($s, 'fecha'); }
        catch (\Throwable $e) { json(400, ['error' => $e->getMessage()]); }
    }

    /** Arma el WHERE compartido por listar() y resumen(): mismos filtros, mismos gastos. */
    private function filtros(): array {
        $where  = ['1=1'];
        $params = [];

        $desde = self::fechaOpcional($_GET['desde'] ?? null);
        $hasta = self::fechaOpcional($_GET['hasta'] ?? null);
        if ($desde !== null && $hasta !== null) {
            try { Validadores::validarRangoFechas($desde, $hasta); }
            catch (\Throwable $e) { json(400, ['error' => $e->getMessage()]); }
        }
        if ($desde !== null) { $where[] = 'g.fecha >= ?'; $params[] = $desde; }
        if ($hasta !== null) { $where[] = 'g.fecha <= ?'; $params[] = $hasta; }

        if (empty($_GET['mostrar_anulados'])) $where[] = "g.estado = 'activo'";

        if (isset($_GET['categoria_id']) && is_numeric($_GET['categoria_id'])) {
            $where[] = 'g.categoria_id = ?'; $params[] = (int)$_GET['categoria_id'];
        }
        $origen = $_GET['origen'] ?? '';
        if ($origen !== '') {
            if (!in_array($origen, self::ORIGENES, true)) json(400, ['error' => 'origen inválido']);
            $where[] = 'g.origen = ?'; $params[] = $origen;
        }
        if (isset($_GET['sucursal_id']) && is_numeric($_GET['sucursal_id'])) {
            $where[] = 'g.sucursal_id = ?'; $params[] = (int)$_GET['sucursal_id'];
        }
        if ($f = Sucursal::filtroSql('g.sucursal_id', $params)) $where[] = $f;
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(g.descripcion LIKE ? OR g.proveedor LIKE ?)';
            $params[] = $like; $params[] = $like;
        }
        return [implode(' AND ', $where), $params];
    }

    /** GET /gastos */
    public function listar(): void {
        Auth::requirePermiso('gastos');
        [$where, $params] = $this->filtros();
        $limit = min(max((int)($_GET['limit'] ?? 500), 1), 1000);

        $stmt = DB::get()->prepare("
            SELECT g.id, g.fecha, g.categoria_id, c.nombre AS categoria, g.descripcion, g.proveedor,
                   g.monto, g.origen, g.medio_pago, g.caja_id, cj.nombre AS caja_nombre,
                   g.caja_movimiento_id, g.estado, g.sucursal_id,
                   g.usuario_id, u.nombre AS usuario_nombre, g.creado_en, g.anulado_en
            FROM gastos g
            JOIN gasto_categorias c ON c.id = g.categoria_id
            LEFT JOIN cajas cj      ON cj.id = g.caja_id
            LEFT JOIN usuarios u    ON u.id  = g.usuario_id
            WHERE $where
            ORDER BY g.fecha DESC, g.id DESC
            LIMIT $limit
        ");
        $stmt->execute($params);
        $filas = array_map(function ($r) {
            $r['id']           = (int)$r['id'];
            $r['categoria_id'] = (int)$r['categoria_id'];
            $r['monto']        = (float)$r['monto'];
            $r['caja_id']      = $r['caja_id'] !== null ? (int)$r['caja_id'] : null;
            return $r;
        }, $stmt->fetchAll());
        json(200, $filas);
    }

    /**
     * GET /gastos/resumen — totales con los mismos filtros que listar(), sobre
     * TODOS los gastos que matchean (no sobre las filas que llegan a pantalla).
     * Los anulados nunca suman al total, aunque la lista los muestre.
     */
    public function resumen(): void {
        Auth::requirePermiso('gastos');
        [$where, $params] = $this->filtros();

        $stmt = DB::get()->prepare("
            SELECT c.nombre AS categoria, COUNT(*) AS cantidad, SUM(g.monto) AS total
            FROM gastos g JOIN gasto_categorias c ON c.id = g.categoria_id
            WHERE $where AND g.estado = 'activo'
            GROUP BY c.id, c.nombre
            ORDER BY total DESC
        ");
        $stmt->execute($params);
        $porCategoria = array_map(fn($r) => [
            'categoria' => $r['categoria'],
            'cantidad'  => (int)$r['cantidad'],
            'total'     => round((float)$r['total'], 2),
        ], $stmt->fetchAll());

        $stmt = DB::get()->prepare("
            SELECT g.origen, SUM(g.monto) AS total
            FROM gastos g
            WHERE $where AND g.estado = 'activo'
            GROUP BY g.origen
        ");
        $stmt->execute($params);
        $porOrigen = ['caja' => 0.0, 'afuera' => 0.0];
        foreach ($stmt->fetchAll() as $r) $porOrigen[$r['origen']] = round((float)$r['total'], 2);

        json(200, [
            'total'         => round(array_sum(array_column($porCategoria, 'total')), 2),
            'cantidad'      => array_sum(array_column($porCategoria, 'cantidad')),
            'por_categoria' => $porCategoria,
            'por_origen'    => $porOrigen,
        ]);
    }

    /** POST /gastos */
    public function crear(): void {
        Auth::requirePermiso('gastos');
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body)) json(400, ['error' => 'Body JSON inválido']);

        $db = DB::get();

        $categoria_id = isset($body['categoria_id']) && is_numeric($body['categoria_id']) ? (int)$body['categoria_id'] : 0;
        $stmt = $db->prepare("SELECT nombre, activo FROM gasto_categorias WHERE id = ?");
        $stmt->execute([$categoria_id]);
        $categoria = $stmt->fetch();
        if (!$categoria)           json(400, ['error' => 'Elegí una categoría válida']);
        if (!$categoria['activo']) json(400, ['error' => 'Esa categoría está desactivada']);

        $descripcion = trim((string)($body['descripcion'] ?? ''));
        if ($descripcion === '')               json(400, ['error' => 'Escribí una descripción del gasto']);
        if (mb_strlen($descripcion) > 255)     json(400, ['error' => 'La descripción es demasiado larga (máximo 255)']);
        $proveedor = trim((string)($body['proveedor'] ?? ''));
        if (mb_strlen($proveedor) > 150)       json(400, ['error' => 'El proveedor es demasiado largo (máximo 150)']);
        $proveedor = $proveedor !== '' ? $proveedor : null;

        $monto = isset($body['monto']) && is_numeric($body['monto']) ? round((float)$body['monto'], 2) : 0.0;
        if ($monto <= 0) json(400, ['error' => 'El monto tiene que ser mayor a cero']);
        if ($monto > 999999999999.99) json(400, ['error' => 'Monto demasiado grande']);

        $origen = $body['origen'] ?? '';
        if (!in_array($origen, self::ORIGENES, true)) json(400, ['error' => 'Indicá si el dinero salió de la caja o de afuera']);
        $medio = $body['medio_pago'] ?? '';
        if (!in_array($medio, self::MEDIOS, true)) json(400, ['error' => 'Medio de pago inválido (efectivo, transferencia o tarjeta)']);

        $hoy   = date('Y-m-d');
        $fecha = self::fechaOpcional($body['fecha'] ?? null) ?? $hoy;
        if ($fecha > $hoy) json(400, ['error' => 'La fecha de pago no puede ser futura']);

        $usuario = Auth::usuarioActual();
        if (!$usuario) json(401, ['error' => 'Usuario no identificado']);

        $caja_id     = null;
        $turno_id    = null;
        // Gasto "de afuera": la sucursal elegida (validada contra el acceso
        // del usuario) o la activa de la sesión. Gasto de caja: la de la caja.
        $sucursal_id = Sucursal::activa();
        if (isset($body['sucursal_id']) && is_numeric($body['sucursal_id'])) {
            $pedida = (int)$body['sucursal_id'];
            if (!Auth::sucursalPermitida($pedida)) json(403, ['error' => 'No tenés acceso a esa sucursal']);
            $sucursal_id = $pedida;
        }

        if ($origen === 'caja') {
            $caja_id = isset($body['caja_id']) && is_numeric($body['caja_id']) ? (int)$body['caja_id'] : 0;
            $stmt = $db->prepare("SELECT id, nombre, sucursal_id FROM cajas WHERE id = ? AND activo = 1");
            $stmt->execute([$caja_id]);
            $caja = $stmt->fetch();
            if (!$caja) json(400, ['error' => 'Elegí la caja de donde salió el dinero']);
            $sucursal_id = (int)$caja['sucursal_id'];
        }
        Sucursal::requireOperativa($sucursal_id);
        if ($origen === 'caja') {

            $stmt = $db->prepare("SELECT id FROM caja_turnos WHERE caja_id = ? AND estado = 'abierto'");
            $stmt->execute([$caja_id]);
            $turno = $stmt->fetch();
            if (!$turno) {
                json(409, ['error' => "No hay un turno abierto en la caja \"{$caja['nombre']}\". Abrila antes de registrar un gasto de caja, o registralo como \"de afuera\"."]);
            }
            $turno_id = (int)$turno['id'];
        }

        $stmt = $db->prepare("SELECT id FROM sucursales WHERE id = ?");
        $stmt->execute([$sucursal_id]);
        if (!$stmt->fetch()) json(400, ['error' => 'Sucursal inválida']);

        try {
            $db->beginTransaction();

            // sync_uuid explícito (UUID()) en vez de depender del trigger de la
            // migración 81: el runner sella una migración aunque falle a mitad
            // de camino, y una tabla creada sin su trigger dejaría esta columna
            // NOT NULL sin valor — la carga de gastos se rompería en silencio.
            $db->prepare("
                INSERT INTO gastos (sync_uuid, sucursal_id, fecha, categoria_id, descripcion, proveedor, monto,
                                    origen, medio_pago, caja_id, usuario_id)
                VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$sucursal_id, $fecha, $categoria_id, $descripcion, $proveedor, $monto,
                         $origen, $medio, $caja_id, $usuario['id']]);
            $gasto_id = (int)$db->lastInsertId();

            if ($turno_id !== null) {
                // El retiro se asienta en el turno ABIERTO ahora (no en el día de
                // `fecha`): un turno cerrado no se toca. `fecha` solo decide a qué
                // mes cuenta el gasto en los reportes.
                $motivo = mb_substr("Gasto #$gasto_id · {$categoria['nombre']}: $descripcion", 0, 255);
                $db->prepare("
                    INSERT INTO caja_movimientos (sucursal_id, turno_id, tipo, medio_pago, monto, motivo, usuario_id, creado_en)
                    VALUES (?, ?, 'retiro', ?, ?, ?, ?, NOW())
                ")->execute([$sucursal_id, $turno_id, $medio, $monto, $motivo, $usuario['id']]);
                $mov_id = (int)$db->lastInsertId();
                $db->prepare("UPDATE gastos SET caja_movimiento_id = ? WHERE id = ?")->execute([$mov_id, $gasto_id]);
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('[Gastos::crear] ' . $e->getMessage());
            json(500, ['error' => 'No se pudo registrar el gasto.']);
        }

        LogAcciones::registrar('crear_gasto', 'gasto', $gasto_id, [
            'monto' => $monto, 'origen' => $origen, 'medio_pago' => $medio,
            'categoria' => $categoria['nombre'], 'caja_id' => $caja_id,
        ]);
        json(201, ['id' => $gasto_id]);
    }

    /**
     * DELETE /gastos/{id} — anula (no borra la fila). Si salió de caja, borra
     * su retiro mientras el turno siga abierto; con el turno ya cerrado se
     * bloquea, igual que cualquier movimiento de caja de un turno cerrado.
     */
    public function anular(int $id): void {
        Auth::requirePermiso('gastos');
        $usuario = Auth::usuarioActual();
        if (!$usuario) json(401, ['error' => 'Usuario no identificado']);

        $db = DB::get();
        $stmt = $db->prepare("SELECT id, estado, monto, caja_movimiento_id FROM gastos WHERE id = ?");
        $stmt->execute([$id]);
        $g = $stmt->fetch();
        if (!$g) json(404, ['error' => 'Gasto no encontrado']);
        if ($g['estado'] === 'anulado') json(409, ['error' => 'El gasto ya está anulado']);

        $movId = $g['caja_movimiento_id'] !== null ? (int)$g['caja_movimiento_id'] : null;
        if ($movId !== null) {
            $stmt = $db->prepare("
                SELECT t.estado FROM caja_movimientos m JOIN caja_turnos t ON t.id = m.turno_id WHERE m.id = ?
            ");
            $stmt->execute([$movId]);
            $turno = $stmt->fetch();
            if ($turno && $turno['estado'] !== 'abierto') {
                json(409, ['error' => 'No se puede anular: el turno de caja en el que salió este dinero ya está cerrado.']);
            }
        }

        try {
            $db->beginTransaction();
            if ($movId !== null) $db->prepare("DELETE FROM caja_movimientos WHERE id = ?")->execute([$movId]);
            $db->prepare("
                UPDATE gastos SET estado = 'anulado', anulado_en = NOW(), anulado_por = ?, caja_movimiento_id = NULL
                WHERE id = ?
            ")->execute([$usuario['id'], $id]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('[Gastos::anular] ' . $e->getMessage());
            json(500, ['error' => 'No se pudo anular el gasto.']);
        }

        LogAcciones::registrar('anular_gasto', 'gasto', $id, ['monto' => (float)$g['monto']]);
        json(200, ['ok' => true]);
    }

    // ── Categorías ────────────────────────────────────────────────────

    /** GET /gastos/categorias — ?todas=1 incluye las desactivadas (para administrarlas). */
    public function categorias(): void {
        Auth::requirePermiso('gastos');
        $sql = !empty($_GET['todas'])
            ? "SELECT id, nombre, activo, orden FROM gasto_categorias ORDER BY orden, nombre"
            : "SELECT id, nombre, activo, orden FROM gasto_categorias WHERE activo = 1 ORDER BY orden, nombre";
        $filas = array_map(function ($r) {
            $r['id']     = (int)$r['id'];
            $r['activo'] = (bool)$r['activo'];
            $r['orden']  = (int)$r['orden'];
            return $r;
        }, DB::get()->query($sql)->fetchAll());
        json(200, $filas);
    }

    private function nombreCategoria(array $body): string {
        $nombre = trim((string)($body['nombre'] ?? ''));
        if ($nombre === '')           json(400, ['error' => 'El nombre es obligatorio']);
        if (mb_strlen($nombre) > 80)  json(400, ['error' => 'El nombre es demasiado largo (máximo 80)']);
        return $nombre;
    }

    /** POST /gastos/categorias */
    public function crearCategoria(): void {
        Auth::requirePermiso('gastos');
        $body   = json_decode(file_get_contents('php://input'), true) ?: [];
        $nombre = $this->nombreCategoria($body);
        $db = DB::get();
        try {
            $orden = (int)$db->query("SELECT COALESCE(MAX(orden), 0) + 1 FROM gasto_categorias")->fetchColumn();
            $db->prepare("INSERT INTO gasto_categorias (nombre, orden) VALUES (?, ?)")->execute([$nombre, $orden]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) json(409, ['error' => 'Ya existe una categoría con ese nombre']);
            throw $e;
        }
        json(201, ['id' => (int)$db->lastInsertId(), 'nombre' => $nombre, 'activo' => true]);
    }

    /** PUT /gastos/categorias/{id} — renombrar y/o activar/desactivar. Nunca se borra. */
    public function actualizarCategoria(int $id): void {
        Auth::requirePermiso('gastos');
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $db   = DB::get();

        $stmt = $db->prepare("SELECT id, nombre, activo FROM gasto_categorias WHERE id = ?");
        $stmt->execute([$id]);
        $actual = $stmt->fetch();
        if (!$actual) json(404, ['error' => 'Categoría no encontrada']);

        $nombre = array_key_exists('nombre', $body) ? $this->nombreCategoria($body) : $actual['nombre'];
        $activo = array_key_exists('activo', $body) ? (int)(bool)$body['activo'] : (int)$actual['activo'];

        try {
            $db->prepare("UPDATE gasto_categorias SET nombre = ?, activo = ? WHERE id = ?")->execute([$nombre, $activo, $id]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) json(409, ['error' => 'Ya existe una categoría con ese nombre']);
            throw $e;
        }
        json(200, ['id' => $id, 'nombre' => $nombre, 'activo' => (bool)$activo]);
    }
}
