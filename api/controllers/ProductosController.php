<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/ReglasPrecioHelper.php';
require_once __DIR__ . '/../helpers/Stock.php';

class ProductosController {

    /** Sin el permiso 'costos', el costo no viaja al cliente. */
    private static function ocultarCostos(array $filas): array {
        if (Auth::puede('costos')) return $filas;
        foreach ($filas as &$p) { unset($p['costo_actual']); }
        unset($p);
        return $filas;
    }

    /** Agrega el array `escalas` a cada producto (batch, sin N+1). */
    private static function cargarEscalas(array &$filas): void {
        if (empty($filas)) return;
        $ids  = array_column($filas, 'id');
        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::get()->prepare("
            SELECT producto_id, desde_cantidad, precio_unitario
            FROM escalas_precio
            WHERE producto_id IN ($ph)
            ORDER BY producto_id, desde_cantidad
        ");
        $rows->execute($ids);
        $mapa = [];
        foreach ($rows->fetchAll() as $r) {
            $mapa[(int)$r['producto_id']][] = [
                'desde'  => (float)$r['desde_cantidad'],
                'precio' => (float)$r['precio_unitario'],
            ];
        }
        foreach ($filas as &$p) {
            $p['escalas'] = $mapa[(int)$p['id']] ?? [];
        }
        unset($p);
    }

    public function search(): void {
        $q          = trim($_GET['q']          ?? '');
        $exacto     = ($_GET['exacto']         ?? '0') === '1';
        $marca      = trim($_GET['marca']      ?? '');
        $proveedor  = trim($_GET['proveedor']  ?? '');
        $categoria  = trim($_GET['categoria']  ?? '');
        $con_stock  = ($_GET['con_stock']      ?? '0') === '1';
        $limit      = min((int)($_GET['limit'] ?? 50), 200);
        $carrito_id = trim($_GET['carrito_id'] ?? '');

        // Requiere al menos un criterio
        if ($q === '' && $marca === '' && $proveedor === '' && $categoria === '') {
            json(400, ['error' => 'Ingresá al menos un término de búsqueda o filtro']);
        }

        $db     = DB::get();
        $where  = ['activo = 1'];
        $params = [];

        // Búsqueda por texto
        if ($q !== '') {
            if ($exacto) {
                // Exacto: la frase completa tal cual se escribió, en nombre o código
                $like     = '%' . $q . '%';
                $where[]  = '(nombre LIKE ? OR codigo LIKE ? OR codigo_secundario LIKE ?)';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            } else {
                // Similar (default): cada palabra debe estar presente en el nombre o el
                // código, en cualquier orden — permite combinar criterios, ej. "fratacho lijador"
                $palabras     = array_values(array_filter(explode(' ', $q)));
                $condPalabras = implode(' AND ', array_fill(0, count($palabras), '(nombre LIKE ? OR codigo LIKE ? OR codigo_secundario LIKE ?)'));
                $where[] = "($condPalabras)";
                foreach ($palabras as $p) {
                    $params[] = '%' . $p . '%';
                    $params[] = '%' . $p . '%';
                    $params[] = '%' . $p . '%';
                }
            }
        }

        if ($marca     !== '') { $where[] = 'marca = ?';     $params[] = $marca;     }
        if ($proveedor !== '') { $where[] = 'proveedor = ?'; $params[] = $proveedor; }
        if ($categoria !== '') { $where[] = 'categoria = ?'; $params[] = $categoria; }
        // Modo multisucursal con depósito (el POS lo manda): stock_disponible,
        // stock_deposito y "con stock" miran ESE depósito; stock_actual sigue
        // siendo el total de la empresa. Modo simple: igual que siempre.
        $depositoPos = null;
        if (Sucursal::modoMulti() && isset($_GET['deposito_id']) && is_numeric($_GET['deposito_id'])) {
            $depositoPos = (int)$_GET['deposito_id'];
        }
        if ($con_stock) {
            if ($depositoPos !== null) {
                $where[]  = 'COALESCE((SELECT sdc.stock_actual FROM stock_depositos sdc WHERE sdc.producto_id = p.id AND sdc.deposito_id = ?), 0) > 0';
                $params[] = $depositoPos;
            } else {
                $where[] = 'stock_actual > 0';
            }
        }

        // Ordenar priorizando exactitud cuando se busca la frase completa
        if ($q !== '' && $exacto) {
            $order   = 'CASE WHEN codigo = ? OR codigo_secundario = ? THEN 0 WHEN codigo LIKE ? OR codigo_secundario LIKE ? THEN 1 WHEN nombre LIKE ? THEN 2 ELSE 3 END, nombre';
            $params[] = $q;
            $params[] = $q;
            $params[] = $q . '%';
            $params[] = $q . '%';
            $params[] = $q . '%';
        } else {
            $order = 'nombre';
        }

        $params[] = $limit;

        $selParams = [];
        if ($depositoPos !== null) {
            $stockBase   = "COALESCE((SELECT sd.stock_actual FROM stock_depositos sd WHERE sd.producto_id = p.id AND sd.deposito_id = ?), 0)";
            $selParams[] = $depositoPos;
            $reservaSubq = $stockBase;
            if ($carrito_id !== '') {
                $reservaSubq .= " - COALESCE((SELECT SUM(sr.cantidad) FROM stock_reservas sr WHERE sr.producto_id = p.id AND sr.deposito_id = ? AND sr.carrito_id != ? AND sr.vence_en > NOW()), 0)";
                $selParams[] = $depositoPos;
                $selParams[] = $carrito_id;
            }
            $selDeposito = ", COALESCE((SELECT sd2.stock_actual FROM stock_depositos sd2 WHERE sd2.producto_id = p.id AND sd2.deposito_id = ?), 0) AS stock_deposito";
            $selParams[] = $depositoPos;
        } else {
            // stock_disponible = stock_actual menos reservas activas de OTROS carritos
            $reservaSubq = $carrito_id !== ''
                ? "p.stock_actual - COALESCE((SELECT SUM(sr.cantidad) FROM stock_reservas sr WHERE sr.producto_id = p.id AND sr.carrito_id != ? AND sr.vence_en > NOW()), 0)"
                : "p.stock_actual";
            if ($carrito_id !== '') $selParams[] = $carrito_id;
            $selDeposito = '';
        }
        // Los parámetros del SELECT van antes que los del WHERE (y el $limit
        // que ya está al final se desplaza solo).
        $params = array_merge($selParams, $params);

        $sql = "
            SELECT p.id, p.codigo, p.codigo_secundario, p.nombre, p.marca, p.proveedor, p.categoria, p.subcategoria,
                   p.precio_venta, p.regla_precio_id, p.costo_actual, p.stock_actual, p.stock_minimo,
                   p.iva_porcentaje, p.unidad_medida, p.activo, p.publicado_web,
                   p.comisionable, p.comision_tipo, p.comision_valor,
                   $reservaSubq AS stock_disponible$selDeposito
            FROM productos p
            WHERE " . implode(' AND ', $where) . "
            ORDER BY $order
            LIMIT ?
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $filas = $stmt->fetchAll();
        self::cargarEscalas($filas);
        json(200, self::ocultarCostos($filas));
    }

    public function get(int $id): void {
        $stmt = DB::get()->prepare("
            SELECT id, codigo, codigo_secundario, nombre, descripcion, marca, proveedor, categoria, subcategoria,
                   precio_venta, regla_precio_id, costo_actual, stock_actual, stock_minimo,
                   iva_porcentaje, unidad_medida, peso, activo, publicado_web,
                   comisionable, comision_tipo, comision_valor
            FROM productos WHERE id = ?
        ");
        $stmt->execute([$id]);
        $producto = $stmt->fetch();

        if (!$producto) { json(404, ['error' => 'Producto no encontrado']); }

        $filas = [$producto];
        self::cargarEscalas($filas);
        json(200, self::ocultarCostos($filas)[0]);
    }

    public function listar(): void {
        $q         = trim($_GET['q']         ?? '');
        $marca     = trim($_GET['marca']     ?? '');
        $categoria = trim($_GET['categoria'] ?? '');
        $proveedor = trim($_GET['proveedor'] ?? '');
        $orden     = trim($_GET['orden']     ?? 'nombre_asc');
        $page      = max(1, (int)($_GET['page']     ?? 1));
        $per_page  = min(1000, max(20, (int)($_GET['per_page'] ?? 100)));
        $offset    = ($page - 1) * $per_page;

        $where  = ['activo = 1'];
        $params = [];

        if ($q !== '') {
            $like    = '%' . $q . '%';
            $where[] = '(nombre LIKE ? OR codigo LIKE ? OR codigo_secundario LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        if ($marca     !== '') { $where[] = 'marca = ?';     $params[] = $marca;     }
        if ($categoria !== '') { $where[] = 'categoria = ?'; $params[] = $categoria; }
        if ($proveedor !== '') { $where[] = 'proveedor = ?'; $params[] = $proveedor; }

        $whereStr = implode(' AND ', $where);

        $orderMap = [
            'nombre_asc'  => 'nombre ASC',
            'nombre_desc' => 'nombre DESC',
            'precio_asc'  => 'precio_venta ASC, nombre ASC',
            'precio_desc' => 'precio_venta DESC, nombre ASC',
            'costo_asc'   => 'costo_actual ASC, nombre ASC',
            'costo_desc'  => 'costo_actual DESC, nombre ASC',
        ];
        $orderSql = $orderMap[$orden] ?? 'nombre ASC';

        $db = DB::get();

        $stmtC = $db->prepare("SELECT COUNT(*) FROM productos WHERE $whereStr");
        $stmtC->execute($params);
        $total = (int)$stmtC->fetchColumn();

        $stmt = $db->prepare("
            SELECT id, codigo, codigo_secundario, nombre, descripcion, marca, categoria, subcategoria, proveedor,
                   precio_venta, regla_precio_id, costo_actual, stock_minimo,
                   iva_porcentaje, unidad_medida, peso, activo, publicado_web,
                   comisionable, comision_tipo, comision_valor
            FROM productos
            WHERE $whereStr
            ORDER BY $orderSql
            LIMIT ? OFFSET ?
        ");
        $stmt->execute(array_merge($params, [$per_page, $offset]));
        $items = $stmt->fetchAll();

        foreach ($items as &$p) {
            $p['precio_venta']    = (float)$p['precio_venta'];
            $p['regla_precio_id'] = $p['regla_precio_id'] !== null ? (int)$p['regla_precio_id'] : null;
            $p['costo_actual']   = (float)$p['costo_actual'];
            $p['stock_minimo']   = (float)$p['stock_minimo'];
            $p['iva_porcentaje'] = $p['iva_porcentaje'] !== null ? (float)$p['iva_porcentaje'] : null;
            $p['activo']         = (bool)$p['activo'];
            $p['publicado_web']  = (bool)$p['publicado_web'];
            $p['comisionable']   = (bool)$p['comisionable'];
            $p['comision_valor'] = $p['comision_valor'] !== null ? (float)$p['comision_valor'] : null;
        }
        unset($p);

        json(200, [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
            'pages'    => (int)ceil($total / max(1, $per_page)),
            'items'    => self::ocultarCostos($items),
        ]);
    }

    public function post(): void {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!$body) json(400, ['error' => 'Body JSON inválido']);

        $nombre       = trim($body['nombre'] ?? '');
        if ($nombre === '') json(400, ['error' => 'El nombre es requerido']);

        $codigo        = trim($body['codigo']           ?? '') ?: null;
        $codigo_sec    = trim($body['codigo_secundario'] ?? '') ?: null;
        $descripcion   = trim($body['descripcion']      ?? '') ?: null;
        $precio        = isset($body['precio_venta']) && $body['precio_venta'] !== null ? (float)$body['precio_venta'] : 0;
        // Sin permiso 'costos' el body no puede fijar el costo: arranca en 0
        $costo         = Auth::puede('costos')
                         ? (isset($body['costo_actual']) && $body['costo_actual'] !== null ? (float)$body['costo_actual'] : 0)
                         : 0.0;
        $marca         = trim($body['marca']        ?? '') ?: null;
        $proveedor     = trim($body['proveedor']    ?? '') ?: null;
        $categoria     = trim($body['categoria']    ?? '') ?: null;
        $subcategoria  = trim($body['subcategoria'] ?? '') ?: null;
        $regla_precio_id = isset($body['regla_precio_id']) && $body['regla_precio_id'] !== null ? (int)$body['regla_precio_id'] : null;
        $stock_min     = isset($body['stock_minimo'])  && $body['stock_minimo']  !== null ? (float)$body['stock_minimo']  : 0;
        $stock_inicial = isset($body['stock_inicial']) && $body['stock_inicial'] !== null ? (float)$body['stock_inicial'] : 0;
        $iva_pct       = isset($body['iva_porcentaje']) && $body['iva_porcentaje'] !== null ? (float)$body['iva_porcentaje'] : 21;
        $unidad        = trim($body['unidad_medida'] ?? '') ?: null;
        $peso          = isset($body['peso']) && $body['peso'] !== null ? (float)$body['peso'] : null;
        $activo        = isset($body['activo'])        ? ($body['activo']        ? 1 : 0) : 1;
        $publicado_web = isset($body['publicado_web']) ? ($body['publicado_web'] ? 1 : 0) : 0;
        $comisionable  = isset($body['comisionable'])  ? ($body['comisionable']  ? 1 : 0) : 0;
        $comision_tipo = in_array($body['comision_tipo'] ?? null, ['porcentaje', 'fijo'], true) ? $body['comision_tipo'] : null;
        $comision_valor = isset($body['comision_valor']) && is_numeric($body['comision_valor']) ? (float)$body['comision_valor'] : null;

        $db = DB::get();

        if ($codigo !== null) {
            $dup = $db->prepare("SELECT id FROM productos WHERE codigo = ? AND activo = 1 LIMIT 1");
            $dup->execute([$codigo]);
            if ($dup->fetch()) json(409, ['error' => "Ya existe un producto activo con el código \"$codigo\""]);
        }

        $db->beginTransaction();
        try {
            $db->prepare("
                INSERT INTO productos
                    (nombre, descripcion, codigo, codigo_secundario, precio_venta, regla_precio_id, costo_actual, marca, proveedor,
                     categoria, subcategoria, stock_minimo, stock_actual,
                     iva_porcentaje, unidad_medida, peso, activo, publicado_web,
                     comisionable, comision_tipo, comision_valor)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$nombre, $descripcion, $codigo, $codigo_sec, $precio, $regla_precio_id, $costo, $marca, $proveedor,
                         $categoria, $subcategoria, $stock_min, $stock_inicial,
                         $iva_pct, $unidad, $peso, $activo, $publicado_web,
                         $comisionable, $comision_tipo, $comision_valor]);

            $newId = (int)$db->lastInsertId();

            if ($stock_inicial != 0) {
                // El INSERT de arriba ya cargó el total (productos.stock_actual):
                // acá solo falta el depósito, para que la suma por depósito
                // coincida con el total (antes nunca se escribía y se desfasaban).
                // Modo multi: el depósito elegido, si es de la sucursal activa o
                // central; si no (o modo simple), el principal de la sucursal.
                $sucIni = Sucursal::activa();
                $depIni = Sucursal::depositoPrincipal($sucIni);
                if (Sucursal::modoMulti() && isset($body['deposito_id']) && is_numeric($body['deposito_id'])
                    && Stock::depositoValido((int)$body['deposito_id'], $sucIni)) {
                    $depIni = (int)$body['deposito_id'];
                }
                $db->prepare("
                    INSERT INTO stock_depositos (producto_id, deposito_id, stock_actual)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE stock_actual = stock_actual + VALUES(stock_actual)
                ")->execute([$newId, $depIni, $stock_inicial]);
            }
            if ($stock_inicial > 0) {
                $db->prepare("
                    INSERT INTO movimientos_stock (producto_id, deposito_id, tipo, cantidad, fecha)
                    VALUES (?, ?, 'entrada', ?, NOW())
                ")->execute([$newId, $depIni, $stock_inicial]);
            }

            // Siempre, no solo si vino regla_precio_id explícita — puede heredar
            // una regla de marca/rubro/proveedor sin que nadie la haya asignado a mano.
            ReglasPrecioHelper::recalcularPrecio($db, $newId);

            $db->commit();
            json(201, ['id' => $newId, 'nombre' => $nombre]);
        } catch (Throwable $e) {
            $db->rollBack();
            json(500, ['error' => $e->getMessage()]);
        }
    }

    public function put(int $id): void {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!$body) json(400, ['error' => 'Body JSON inválido']);

        $nombre       = isset($body['nombre'])       ? trim($body['nombre'])        : '';
        $codigo       = isset($body['codigo'])             ? trim($body['codigo'])             : null;
        $codigo_sec   = array_key_exists('codigo_secundario', $body) ? (trim($body['codigo_secundario'] ?? '') ?: null) : null;
        $descripcion  = array_key_exists('descripcion', $body) ? (trim($body['descripcion'] ?? '') ?: null) : null;
        $precio       = array_key_exists('precio_venta', $body) && $body['precio_venta'] !== null
                        ? (float)$body['precio_venta'] : null;
        // Sin permiso 'costos', el costo del body se ignora (COALESCE preserva el actual)
        $costo        = Auth::puede('costos') && array_key_exists('costo_actual', $body) && $body['costo_actual'] !== null
                        ? (float)$body['costo_actual'] : null;
        $marca        = isset($body['marca'])        ? trim($body['marca'])         : null;
        $proveedor    = isset($body['proveedor'])    ? trim($body['proveedor'])     : null;
        $categoria    = isset($body['categoria'])    ? trim($body['categoria'])     : null;
        $subcategoria = isset($body['subcategoria']) ? trim($body['subcategoria'])  : null;
        $regla_precio_id = !empty($body['regla_precio_id']) ? (int)$body['regla_precio_id'] : null;
        $stock_min    = array_key_exists('stock_minimo', $body) && $body['stock_minimo'] !== null
                        ? (float)$body['stock_minimo'] : null;
        $iva_pct      = array_key_exists('iva_porcentaje', $body) && $body['iva_porcentaje'] !== null
                        ? (float)$body['iva_porcentaje'] : null;
        $unidad        = array_key_exists('unidad_medida', $body) ? (trim($body['unidad_medida']) ?: null) : null;
        $peso          = array_key_exists('peso', $body) && $body['peso'] !== null ? (float)$body['peso'] : null;
        $activo        = array_key_exists('activo',        $body) ? ($body['activo']        ? 1 : 0) : null;
        $publicado_web = array_key_exists('publicado_web', $body) ? ($body['publicado_web'] ? 1 : 0) : null;
        $comisionable  = array_key_exists('comisionable',  $body) ? ($body['comisionable']  ? 1 : 0) : null;
        $comision_tipo = array_key_exists('comision_tipo', $body) && in_array($body['comision_tipo'], ['porcentaje', 'fijo'], true) ? $body['comision_tipo'] : null;
        $comision_valor = array_key_exists('comision_valor', $body) && is_numeric($body['comision_valor']) ? (float)$body['comision_valor'] : null;

        if ($nombre === '') json(400, ['error' => 'nombre es requerido']);

        $db = DB::get();
        $check = $db->prepare("SELECT id FROM productos WHERE id = ?");
        $check->execute([$id]);
        if (!$check->fetch()) json(404, ['error' => 'Producto no encontrado']);

        $db->prepare("
            UPDATE productos SET
                nombre            = ?,
                codigo            = COALESCE(?, codigo),
                codigo_secundario = ?,
                descripcion       = ?,
                precio_venta      = COALESCE(?, precio_venta),
                regla_precio_id   = ?,
                costo_actual      = COALESCE(?, costo_actual),
                marca             = ?,
                proveedor         = ?,
                categoria         = ?,
                subcategoria      = ?,
                stock_minimo      = COALESCE(?, stock_minimo),
                iva_porcentaje    = COALESCE(?, iva_porcentaje),
                unidad_medida     = ?,
                peso              = ?,
                activo            = COALESCE(?, activo),
                publicado_web     = COALESCE(?, publicado_web),
                comisionable      = COALESCE(?, comisionable),
                comision_tipo     = COALESCE(?, comision_tipo),
                comision_valor    = COALESCE(?, comision_valor)
            WHERE id = ?
        ")->execute([
            $nombre,
            $codigo       ?: null,
            $codigo_sec,
            $descripcion,
            $precio,
            $regla_precio_id,
            $costo,
            $marca        ?: null,
            $proveedor    ?: null,
            $categoria    ?: null,
            $subcategoria ?: null,
            $stock_min,
            $iva_pct,
            $unidad,
            $peso,
            $activo,
            $publicado_web,
            $comisionable,
            $comision_tipo,
            $comision_valor,
            $id,
        ]);

        // No-op si el producto no tiene regla asignada — cubre tanto un cambio
        // de costo como una (re)asignación de regla en el mismo request.
        ReglasPrecioHelper::recalcularPrecio($db, $id);

        json(200, ['ok' => true]);
    }

    public function eliminar(int $id): void {
        $db = DB::get();
        $check = $db->prepare("SELECT id FROM productos WHERE id = ?");
        $check->execute([$id]);
        if (!$check->fetch()) json(404, ['error' => 'Producto no encontrado']);

        $db->prepare("UPDATE productos SET activo = 0 WHERE id = ?")->execute([$id]);

        json(200, ['ok' => true]);
    }

    public function eliminarBulk(): void {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!$body) json(400, ['error' => 'Body JSON inválido']);

        $modo = $body['modo'] ?? '';
        if (!in_array($modo, ['ids', 'filtro'], true)) {
            json(400, ['error' => 'modo debe ser ids o filtro']);
        }

        $where  = ['activo = 1'];
        $whereP = [];

        if ($modo === 'ids') {
            $ids = array_values(array_filter(array_map('intval', $body['ids'] ?? []), fn($v) => $v > 0));
            if (empty($ids)) json(400, ['error' => 'Se requieren ids']);
            $ph      = implode(',', array_fill(0, count($ids), '?'));
            $where[] = "id IN ($ph)";
            $whereP  = $ids;
        } else {
            $filtro = $body['filtro'] ?? [];
            $fq     = trim($filtro['q']         ?? '');
            $fm     = trim($filtro['marca']     ?? '');
            $fc     = trim($filtro['categoria'] ?? '');
            $fp     = trim($filtro['proveedor'] ?? '');
            if ($fq !== '') {
                $like     = '%' . $fq . '%';
                $where[]  = '(nombre LIKE ? OR codigo LIKE ?)';
                $whereP[] = $like;
                $whereP[] = $like;
            }
            if ($fm !== '') { $where[] = 'marca = ?';     $whereP[] = $fm; }
            if ($fc !== '') { $where[] = 'categoria = ?'; $whereP[] = $fc; }
            if ($fp !== '') { $where[] = 'proveedor = ?'; $whereP[] = $fp; }
        }

        $whereStr = implode(' AND ', $where);

        $db   = DB::get();
        $stmt = $db->prepare("UPDATE productos SET activo = 0 WHERE $whereStr");
        $stmt->execute($whereP);

        json(200, ['ok' => true, 'afectados' => $stmt->rowCount()]);
    }

    public function bulk(): void {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!$body) json(400, ['error' => 'Body JSON inválido']);

        $modo    = $body['modo']    ?? '';
        $cambios = $body['cambios'] ?? [];

        if (!in_array($modo, ['ids', 'filtro'], true)) {
            json(400, ['error' => 'modo debe ser ids o filtro']);
        }
        if (empty($cambios)) {
            json(400, ['error' => 'cambios requeridos']);
        }

        $where  = ['activo = 1'];
        $whereP = [];

        if ($modo === 'ids') {
            $ids = array_values(array_filter(array_map('intval', $body['ids'] ?? []), fn($v) => $v > 0));
            if (empty($ids)) json(400, ['error' => 'Se requieren ids']);
            $ph      = implode(',', array_fill(0, count($ids), '?'));
            $where[] = "id IN ($ph)";
            $whereP  = $ids;
        } else {
            $filtro = $body['filtro'] ?? [];
            $fq     = trim($filtro['q']         ?? '');
            $fm     = trim($filtro['marca']     ?? '');
            $fc     = trim($filtro['categoria'] ?? '');
            $fp     = trim($filtro['proveedor'] ?? '');
            if ($fq !== '') {
                $like     = '%' . $fq . '%';
                $where[]  = '(nombre LIKE ? OR codigo LIKE ?)';
                $whereP[] = $like;
                $whereP[] = $like;
            }
            if ($fm !== '') { $where[] = 'marca = ?';     $whereP[] = $fm; }
            if ($fc !== '') { $where[] = 'categoria = ?'; $whereP[] = $fc; }
            if ($fp !== '') { $where[] = 'proveedor = ?'; $whereP[] = $fp; }
        }

        $whereStr = implode(' AND ', $where);
        $set  = [];
        $setP = [];

        foreach (['proveedor', 'marca', 'categoria', 'subcategoria'] as $c) {
            if (array_key_exists($c, $cambios)) {
                $set[]  = "$c = ?";
                $setP[] = trim($cambios[$c]) ?: null;
            }
        }
        if (isset($cambios['precio_pct'])) {
            $pct = (float)$cambios['precio_pct'];
            if ($pct <= -100 || $pct > 10000) json(400, ['error' => 'precio_pct inválido']);
            $set[]  = 'precio_venta = ROUND(precio_venta * ?, 2)';
            $setP[] = 1 + ($pct / 100);
        }
        if (array_key_exists('regla_precio_id', $cambios)) {
            $set[]  = 'regla_precio_id = ?';
            $setP[] = !empty($cambios['regla_precio_id']) ? (int)$cambios['regla_precio_id'] : null;
        }

        if (empty($set)) json(400, ['error' => 'No hay cambios válidos']);

        // marca/categoria/proveedor o regla_precio_id afectan qué regla de precio
        // aplica — hay que recalcular después. Se capturan los IDs ANTES del
        // UPDATE: si el propio cambio modifica marca/categoria/proveedor, el
        // $whereStr original (filtrado por el valor viejo) ya no matchearía
        // las filas después de actualizarlas.
        $tocaPrecio = array_key_exists('regla_precio_id', $cambios)
            || array_key_exists('marca', $cambios) || array_key_exists('categoria', $cambios) || array_key_exists('proveedor', $cambios);
        $idsAfectados = [];
        if ($tocaPrecio) {
            $s = DB::get()->prepare("SELECT id FROM productos WHERE $whereStr");
            $s->execute($whereP);
            $idsAfectados = array_column($s->fetchAll(), 'id');
        }

        $db   = DB::get();
        $stmt = $db->prepare("UPDATE productos SET " . implode(', ', $set) . " WHERE $whereStr");
        $stmt->execute(array_merge($setP, $whereP));

        if ($tocaPrecio && !empty($idsAfectados)) {
            $ph = implode(',', array_fill(0, count($idsAfectados), '?'));
            ReglasPrecioHelper::recalcularPorFiltro($db, "p.id IN ($ph)", $idsAfectados);
        }

        json(200, ['ok' => true, 'afectados' => $stmt->rowCount()]);
    }

    /** GET /productos/:id/escalas */
    public function getEscalas(int $id): void {
        $db = DB::get();
        $check = $db->prepare("SELECT id FROM productos WHERE id = ?");
        $check->execute([$id]);
        if (!$check->fetch()) json(404, ['error' => 'Producto no encontrado']);

        $rows = $db->prepare("
            SELECT id, desde_cantidad, precio_unitario
            FROM escalas_precio
            WHERE producto_id = ?
            ORDER BY desde_cantidad
        ");
        $rows->execute([$id]);
        $escalas = array_map(fn($r) => [
            'id'     => (int)$r['id'],
            'desde'  => (float)$r['desde_cantidad'],
            'precio' => (float)$r['precio_unitario'],
        ], $rows->fetchAll());

        json(200, $escalas);
    }

    /** PUT /productos/:id/escalas — reemplaza todas las escalas del producto */
    public function saveEscalas(int $id): void {
        Auth::requirePermiso('productos_editar');
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body)) json(400, ['error' => 'Body JSON debe ser array de escalas']);

        $db = DB::get();
        $check = $db->prepare("SELECT id FROM productos WHERE id = ?");
        $check->execute([$id]);
        if (!$check->fetch()) json(404, ['error' => 'Producto no encontrado']);

        // Validar cada escala antes de tocar la DB
        $escalas = [];
        foreach ($body as $i => $e) {
            $desde  = isset($e['desde'])  ? (float)$e['desde']  : null;
            $precio = isset($e['precio']) ? (float)$e['precio'] : null;
            if ($desde === null || $desde <= 0) json(400, ['error' => "Escala $i: 'desde' debe ser mayor a 0"]);
            if ($precio === null || $precio < 0) json(400, ['error' => "Escala $i: 'precio' debe ser >= 0"]);
            $escalas[] = [$desde, $precio];
        }

        // Verificar que no haya cantidades duplicadas
        $cantidades = array_column($escalas, 0);
        if (count($cantidades) !== count(array_unique($cantidades))) {
            json(400, ['error' => 'No pueden existir dos escalas con la misma cantidad']);
        }

        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM escalas_precio WHERE producto_id = ?")->execute([$id]);
            if (!empty($escalas)) {
                $ins = $db->prepare("
                    INSERT INTO escalas_precio (producto_id, desde_cantidad, precio_unitario)
                    VALUES (?, ?, ?)
                ");
                foreach ($escalas as [$desde, $precio]) {
                    $ins->execute([$id, $desde, $precio]);
                }
            }
            $db->commit();
            json(200, ['ok' => true, 'escalas' => count($escalas)]);
        } catch (Throwable $e) {
            $db->rollBack();
            json(500, ['error' => $e->getMessage()]);
        }
    }
}
