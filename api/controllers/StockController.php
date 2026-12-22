<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/Auth.php';
require_once __DIR__ . '/../helpers/LogAcciones.php';
require_once __DIR__ . '/../helpers/Stock.php';

class StockController {

    public function listarProductos(): void {
        $q            = trim($_GET['q']            ?? '');
        $marca        = trim($_GET['marca']        ?? '');
        $categoria    = trim($_GET['categoria']    ?? '');
        $proveedor    = trim($_GET['proveedor']    ?? '');
        $stock_filter = trim($_GET['stock_filter'] ?? '');
        $page         = max(1,   (int)($_GET['page']     ?? 1));
        $per_page     = min(200, max(20, (int)($_GET['per_page'] ?? 100)));
        $offset       = ($page - 1) * $per_page;

        $where  = ['activo = 1'];
        $params = [];

        if ($q !== '') {
            $like     = '%' . $q . '%';
            $where[]  = '(nombre LIKE ? OR codigo LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }
        if ($marca !== '') {
            $where[]  = 'marca = ?';
            $params[] = $marca;
        }
        if ($categoria !== '') {
            $where[]  = 'categoria = ?';
            $params[] = $categoria;
        }
        if ($proveedor !== '') {
            $where[]  = 'proveedor = ?';
            $params[] = $proveedor;
        }
        if ($stock_filter === 'con_stock') {
            $where[] = 'stock_actual > 0';
        } elseif ($stock_filter === 'sin_stock') {
            $where[] = 'stock_actual <= 0';
        } elseif ($stock_filter === 'stock_bajo') {
            $where[] = 'stock_actual > 0 AND stock_minimo > 0 AND stock_actual <= stock_minimo';
        }

        $whereStr = implode(' AND ', $where);
        $db = DB::get();

        // Total count
        $stmtC = $db->prepare("SELECT COUNT(*) FROM productos WHERE $whereStr");
        $stmtC->execute($params);
        $total = (int)$stmtC->fetchColumn();

        // Orden
        if ($q !== '') {
            $orderParams = [$q, $q . '%'];
            $order = 'CASE WHEN codigo = ? THEN 0 WHEN nombre LIKE ? THEN 1 ELSE 2 END, nombre';
        } else {
            $orderParams = [];
            $order = 'nombre';
        }

        $stmt = $db->prepare("
            SELECT id, codigo, nombre, marca, categoria, proveedor,
                   precio_venta, costo_actual, stock_actual, stock_minimo, iva_porcentaje
            FROM productos
            WHERE $whereStr
            ORDER BY $order
            LIMIT ? OFFSET ?
        ");
        $stmt->execute(array_merge($params, $orderParams, [$per_page, $offset]));
        $items = $stmt->fetchAll();

        foreach ($items as &$p) {
            $p['stock_actual']   = (float)$p['stock_actual'];
            $p['stock_minimo']   = (float)$p['stock_minimo'];
            $p['precio_venta']   = (float)$p['precio_venta'];
            $p['costo_actual']   = (float)$p['costo_actual'];
            $p['iva_porcentaje'] = (float)$p['iva_porcentaje'];
        }
        unset($p);

        json(200, [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
            'pages'    => (int)ceil($total / max(1, $per_page)),
            'items'    => $items,
        ]);
    }

    public function historial(): void {
        $producto_id = isset($_GET['producto_id']) && is_numeric($_GET['producto_id'])
                       ? (int)$_GET['producto_id'] : null;
        $deposito_id = isset($_GET['deposito_id']) && is_numeric($_GET['deposito_id'])
                       ? (int)$_GET['deposito_id'] : null;
        $limit = min((int)($_GET['limit'] ?? 100), 500);

        $where  = ['1=1'];
        $params = [];

        if ($producto_id) {
            $where[]  = 'm.producto_id = ?';
            $params[] = $producto_id;
        }
        if ($deposito_id) {
            $where[]  = 'm.deposito_id = ?';
            $params[] = $deposito_id;
        }

        $params[] = $limit;

        $stmt = DB::get()->prepare("
            SELECT m.id, m.tipo, m.cantidad, m.fecha, m.referencia_id,
                   m.deposito_id, d.nombre AS deposito_nombre,
                   p.nombre AS producto_nombre, p.codigo AS producto_codigo
            FROM movimientos_stock m
            LEFT JOIN productos p  ON p.id = m.producto_id
            LEFT JOIN depositos  d ON d.id = m.deposito_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY m.fecha DESC, m.id DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        json(200, $stmt->fetchAll());
    }

    public function alertas(): void {
        $db = DB::get();

        $items = $db->query("
            SELECT id, codigo, nombre, proveedor, categoria,
                   stock_actual, stock_minimo,
                   (stock_minimo - stock_actual) AS faltante,
                   costo_actual, precio_venta
            FROM productos
            WHERE activo = 1 AND stock_minimo > 0 AND stock_actual <= stock_minimo
            ORDER BY proveedor, nombre
        ")->fetchAll();

        foreach ($items as &$p) {
            $p['stock_actual']  = (float)$p['stock_actual'];
            $p['stock_minimo']  = (float)$p['stock_minimo'];
            $p['faltante']      = (float)$p['faltante'];
            $p['costo_actual']  = (float)$p['costo_actual'];
            $p['precio_venta']  = (float)$p['precio_venta'];
        }
        unset($p);

        // Agrupar por proveedor para facilitar el pedido
        $por_proveedor = [];
        foreach ($items as $item) {
            $prov = $item['proveedor'] ?: '(Sin proveedor)';
            if (!isset($por_proveedor[$prov])) {
                $por_proveedor[$prov] = ['proveedor' => $prov, 'items' => []];
            }
            $por_proveedor[$prov]['items'][] = $item;
        }

        json(200, [
            'count'         => count($items),
            'items'         => $items,
            'por_proveedor' => array_values($por_proveedor),
        ]);
    }

    /**
     * Depósito para un movimiento manual (ajuste, transferencia): el pedido
     * si la sucursal activa lo puede usar (propio o central); si no vino
     * ninguno, el principal de la sucursal activa. Pedido inválido → 400.
     */
    private static function depositoManual($pedido): int {
        $suc = Sucursal::activa();
        if ($pedido === null || $pedido === '' || !is_numeric($pedido)) return Sucursal::depositoPrincipal($suc);
        $dep = (int)$pedido;
        if (!Stock::depositoValido($dep, $suc)) {
            // Modo simple: cualquier depósito activo de la empresa (lo de siempre).
            $ok = false;
            if (!Sucursal::modoMulti()) {
                $s = DB::get()->prepare("SELECT 1 FROM depositos WHERE id = ? AND activo = 1");
                $s->execute([$dep]);
                $ok = (bool)$s->fetchColumn();
            }
            if (!$ok) json(400, ['error' => 'Depósito inválido para esta sucursal']);
        }
        return $dep;
    }

    public function ajustar(): void {
        $body = json_decode(file_get_contents('php://input'), true);

        $producto_id = (int)($body['producto_id'] ?? 0);
        $tipo        = $body['tipo']     ?? '';
        $cantidad    = (float)($body['cantidad'] ?? 0);

        if (!$producto_id || !in_array($tipo, ['entrada', 'salida', 'ajuste'], true) || $cantidad < 0) {
            json(400, ['error' => 'producto_id, tipo (entrada|salida|ajuste) y cantidad son requeridos']);
        }
        if ($tipo !== 'ajuste' && $cantidad <= 0) {
            json(400, ['error' => 'cantidad debe ser mayor a 0 para entrada o salida']);
        }
        $deposito_id = self::depositoManual($body['deposito_id'] ?? null);

        $db = DB::get();
        $stmt = $db->prepare("SELECT id, nombre, stock_actual FROM productos WHERE id = ?");
        $stmt->execute([$producto_id]);
        $producto = $stmt->fetch();
        if (!$producto) json(404, ['error' => 'Producto no encontrado']);

        $stock_anterior = (float)$producto['stock_actual'];

        $db->beginTransaction();
        try {
            // "ajuste" deja el DEPÓSITO en la cantidad indicada (antes pisaba el
            // total y el depósito con el mismo número, y con más de un depósito
            // eso desfasaba la suma). Con un solo depósito es lo mismo de antes.
            if ($tipo === 'ajuste') {
                $mov_cantidad = Stock::fijar($db, $producto_id, $deposito_id, $cantidad);
            } else {
                $mov_cantidad = $tipo === 'entrada' ? $cantidad : -$cantidad;
                Stock::mover($db, $producto_id, $deposito_id, $mov_cantidad);
            }

            $db->prepare("INSERT INTO movimientos_stock (producto_id, deposito_id, tipo, cantidad, fecha) VALUES (?, ?, ?, ?, NOW())")
               ->execute([$producto_id, $deposito_id, $tipo, $mov_cantidad]);

            $db->commit();

            $stmt = $db->prepare("SELECT stock_actual FROM productos WHERE id = ?");
            $stmt->execute([$producto_id]);
            $nuevo_stock = (float)$stmt->fetchColumn();

            LogAcciones::registrar('ajuste_stock', 'producto', $producto_id, ['nombre' => $producto['nombre'], 'tipo' => $tipo, 'delta' => $mov_cantidad, 'deposito_id' => $deposito_id, 'stock_anterior' => $stock_anterior, 'stock_actual' => $nuevo_stock]);

            json(200, [
                'ok'             => true,
                'stock_anterior' => $stock_anterior,
                'stock_actual'   => $nuevo_stock,
                'stock_deposito' => Stock::enDeposito($db, $producto_id, $deposito_id),
                'deposito_id'    => $deposito_id,
                'delta'          => $mov_cantidad,
            ]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            json(500, ['error' => $e->getMessage()]);
        }
    }

    /**
     * POST /stock/transferencia — mueve stock entre dos depósitos, al
     * instante (sin estado "en tránsito"). El total del producto no cambia.
     * Body: producto_id, origen_id, destino_id, cantidad.
     */
    public function transferir(): void {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $producto_id = (int)($body['producto_id'] ?? 0);
        $cantidad    = (float)($body['cantidad'] ?? 0);
        if (!$producto_id || $cantidad <= 0) json(400, ['error' => 'producto_id y una cantidad mayor a 0 son requeridos']);

        if (!isset($body['origen_id']) || !is_numeric($body['origen_id'])) json(400, ['error' => 'Elegí el depósito de origen']);
        $origen  = self::depositoManual($body['origen_id']);
        // El destino puede ser de otra sucursal (se manda mercadería de una a
        // otra): alcanza con que exista y esté activo.
        $destino = isset($body['destino_id']) && is_numeric($body['destino_id']) ? (int)$body['destino_id'] : 0;
        $db = DB::get();
        $s = $db->prepare("SELECT nombre FROM depositos WHERE id = ? AND activo = 1");
        $s->execute([$destino]);
        if ($s->fetchColumn() === false) json(400, ['error' => 'Depósito destino inválido']);
        if ($origen === $destino) json(400, ['error' => 'El origen y el destino son el mismo depósito']);

        $stmt = $db->prepare("SELECT nombre FROM productos WHERE id = ?");
        $stmt->execute([$producto_id]);
        $nombre = $stmt->fetchColumn();
        if ($nombre === false) json(404, ['error' => 'Producto no encontrado']);

        $db->beginTransaction();
        try {
            $hay = Stock::enDeposito($db, $producto_id, $origen, true);
            if ($hay + 0.0001 < $cantidad) {
                $db->rollBack();
                json(422, ['error' => 'No hay stock suficiente en el depósito de origen', 'disponible' => $hay]);
            }
            Stock::mover($db, $producto_id, $origen, -$cantidad);
            Stock::mover($db, $producto_id, $destino, $cantidad);
            $ins = $db->prepare("INSERT INTO movimientos_stock (producto_id, deposito_id, tipo, cantidad, fecha) VALUES (?, ?, 'transferencia', ?, NOW())");
            $ins->execute([$producto_id, $origen, -$cantidad]);
            $ins->execute([$producto_id, $destino, $cantidad]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            json(500, ['error' => $e->getMessage()]);
        }

        LogAcciones::registrar('transferencia_stock', 'producto', $producto_id, ['nombre' => $nombre, 'origen_id' => $origen, 'destino_id' => $destino, 'cantidad' => $cantidad]);
        json(200, [
            'ok'      => true,
            'origen'  => Stock::enDeposito($db, $producto_id, $origen),
            'destino' => Stock::enDeposito($db, $producto_id, $destino),
        ]);
    }

    /**
     * GET /stock/depositos?producto_id=N — desglose del stock de un producto
     * por depósito, con la sucursal de cada uno. Incluye depósitos en 0.
     */
    public function porDeposito(): void {
        $producto_id = isset($_GET['producto_id']) && is_numeric($_GET['producto_id']) ? (int)$_GET['producto_id'] : 0;
        if (!$producto_id) json(400, ['error' => 'producto_id requerido']);
        $db = DB::get();
        try {
            $central = $db->query("SHOW COLUMNS FROM depositos LIKE 'es_central'")->fetch() ? 'd.es_central' : '0';
        } catch (Throwable $e) {
            $central = '0';
        }
        $stmt = $db->prepare("
            SELECT d.id AS deposito_id, d.nombre AS deposito, d.sucursal_id, s.nombre AS sucursal,
                   $central AS es_central, d.es_principal,
                   COALESCE(sd.stock_actual, 0) AS stock
            FROM depositos d
            LEFT JOIN sucursales s ON s.id = d.sucursal_id
            LEFT JOIN stock_depositos sd ON sd.deposito_id = d.id AND sd.producto_id = ?
            WHERE d.activo = 1 OR COALESCE(sd.stock_actual, 0) <> 0
            ORDER BY $central DESC, d.sucursal_id, d.es_principal DESC, d.nombre
        ");
        $stmt->execute([$producto_id]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['deposito_id']  = (int)$r['deposito_id'];
            $r['sucursal_id']  = (int)$r['sucursal_id'];
            $r['es_central']   = (bool)$r['es_central'];
            $r['es_principal'] = (bool)$r['es_principal'];
            $r['stock']        = (float)$r['stock'];
        }
        unset($r);
        json(200, $rows);
    }
}
