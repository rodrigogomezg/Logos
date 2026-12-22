<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/Sucursal.php';
require_once __DIR__ . '/../helpers/Stock.php';

class CajasController {

    public function listar(): void {
        $stmt = DB::get()->query("SELECT id, nombre, tipo, activo, orden, sucursal_id FROM cajas ORDER BY orden, nombre");
        $items = $stmt->fetchAll();
        // Modo multi: depósito desde el que vende cada caja (el asignado, o
        // null = el principal de su sucursal) y el que efectivamente usa.
        $multi = Sucursal::modoMulti();
        $deps  = [];
        if ($multi) {
            try {
                $deps = DB::get()->query("SELECT id, deposito_id FROM cajas")->fetchAll(PDO::FETCH_KEY_PAIR);
            } catch (\Throwable $e) {
                $deps = []; // migración 92 sin aplicar
            }
        }
        foreach ($items as &$c) {
            $c['activo']      = (bool)$c['activo'];
            $c['sucursal_id'] = $c['sucursal_id'] !== null ? (int)$c['sucursal_id'] : null;
            if ($multi) {
                $asignado = $deps[$c['id']] ?? null;
                $c['deposito_id']         = $asignado !== null ? (int)$asignado : null;
                $c['deposito_efectivo_id'] = Stock::depositoDeCaja((int)$c['id'], (int)($c['sucursal_id'] ?? 1));
            }
        }
        unset($c);
        // Multisucursal: solo las cajas de las sucursales a las que el usuario
        // tiene acceso (el superadmin ve todas).
        if ($multi) {
            $perm = Auth::sucursalesPermitidas();
            if ($perm !== null) {
                $items = array_values(array_filter($items, fn($c) => in_array((int)($c['sucursal_id'] ?? 1), $perm, true)));
            }
        }
        json(200, $items);
    }

    public function crear(): void {
        $body   = json_decode(file_get_contents('php://input'), true);
        $nombre = trim($body['nombre'] ?? '');
        $tipo   = $body['tipo'] ?? 'venta';
        if ($nombre === '') json(400, ['error' => 'nombre es requerido']);
        if (!in_array($tipo, ['venta', 'compra'], true)) json(400, ['error' => 'tipo inválido']);

        $db = DB::get();

        // Sucursal de la caja: la indicada (si existe y el usuario tiene
        // acceso) o la activa de la sesión. Antes toda caja nueva quedaba en
        // la sucursal 1 sin forma de asignarla a otra.
        $sucursal_id = Sucursal::activa();
        if (isset($body['sucursal_id']) && is_numeric($body['sucursal_id'])) {
            $pedida = (int)$body['sucursal_id'];
            $chk = $db->prepare("SELECT id FROM sucursales WHERE id = ?");
            $chk->execute([$pedida]);
            if (!$chk->fetch()) json(404, ['error' => 'Sucursal no encontrada']);
            if (!Auth::sucursalPermitida($pedida) && !Auth::modoInstalacion()) {
                json(403, ['error' => 'No tenés acceso a esa sucursal']);
            }
            $sucursal_id = $pedida;
        }
        // Multisucursal: solo el admin de esa sucursal (o el superadmin).
        if (!Auth::modoInstalacion()) Auth::requireAdminDe($sucursal_id);
        Sucursal::requireOperativa($sucursal_id);

        $orden = (int)$db->query("SELECT COALESCE(MAX(orden), 0) + 1 FROM cajas")->fetchColumn();

        $db->prepare("INSERT INTO cajas (sucursal_id, nombre, tipo, activo, orden) VALUES (?, ?, ?, 1, ?)")
           ->execute([$sucursal_id, $nombre, $tipo, $orden]);

        json(200, ['ok' => true, 'id' => (int)$db->lastInsertId()]);
    }

    public function actualizar(int $id): void {
        $body = json_decode(file_get_contents('php://input'), true);
        if (!$body) json(400, ['error' => 'Body JSON inválido']);

        $nombre = isset($body['nombre']) ? trim($body['nombre']) : '';
        $tipo   = $body['tipo'] ?? null;
        $activo = array_key_exists('activo', $body) ? ($body['activo'] ? 1 : 0) : null;

        if ($nombre === '') json(400, ['error' => 'nombre es requerido']);
        if ($tipo !== null && !in_array($tipo, ['venta', 'compra'], true)) json(400, ['error' => 'tipo inválido']);

        $db = DB::get();
        $check = $db->prepare("SELECT id FROM cajas WHERE id = ?");
        $check->execute([$id]);
        if (!$check->fetch()) json(404, ['error' => 'Caja no encontrada']);
        Auth::requireAdminDe(Sucursal::deCaja($id));

        $db->prepare("UPDATE cajas SET nombre = ?, tipo = COALESCE(?, tipo), activo = COALESCE(?, activo) WHERE id = ?")
           ->execute([$nombre, $tipo, $activo, $id]);

        // Modo multi: depósito asignado (null/'' = el principal de su sucursal).
        // Tiene que ser de la sucursal de la caja o central.
        if (Sucursal::modoMulti() && array_key_exists('deposito_id', $body)) {
            $dep = $body['deposito_id'];
            if ($dep === null || $dep === '') {
                $dep = null;
            } else {
                if (!is_numeric($dep) || !Stock::depositoValido((int)$dep, Sucursal::deCaja($id))) {
                    json(400, ['error' => 'Ese depósito no es de la sucursal de esta caja']);
                }
                $dep = (int)$dep;
            }
            $db->prepare("UPDATE cajas SET deposito_id = ? WHERE id = ?")->execute([$dep, $id]);
        }

        json(200, ['ok' => true]);
    }

    public function eliminar(int $id): void {
        $db = DB::get();
        $check = $db->prepare("SELECT id FROM cajas WHERE id = ?");
        $check->execute([$id]);
        if (!$check->fetch()) json(404, ['error' => 'Caja no encontrada']);
        Auth::requireAdminDe(Sucursal::deCaja($id));

        // Una caja con historial no se elimina: se desactiva, para que los
        // turnos y ventas viejos no queden apuntando a la nada.
        foreach ([['caja_turnos', 'caja_id'], ['ventas', 'caja_id'], ['compras', 'caja_id']] as [$tabla, $col]) {
            $s = $db->prepare("SELECT COUNT(*) FROM $tabla WHERE $col = ?");
            $s->execute([$id]);
            if ((int)$s->fetchColumn() > 0) {
                json(409, ['error' => 'La caja tiene turnos u operaciones registradas. Desactivala en lugar de eliminarla.']);
            }
        }

        $db->prepare("DELETE FROM cajas WHERE id = ?")->execute([$id]);
        json(200, ['ok' => true]);
    }
}
