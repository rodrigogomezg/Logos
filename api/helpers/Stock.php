<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/Sucursal.php';
require_once __DIR__ . '/Configuracion.php';

/**
 * Stock por depósito (Fase 3 multisucursal, ver docs/plan-multisucursal.md).
 *
 * Regla de oro: stock_depositos es el stock real y productos.stock_actual es
 * el total de la empresa, SIEMPRE igual a la suma de stock_depositos. Todo
 * lo que mueva stock tiene que pasar por mover()/fijar() (o hacer las dos
 * escrituras juntas, como ya hacían ventas/compras): una escritura que toque
 * solo uno de los dos los vuelve a desfasar (migrate/91 los resincronizó).
 *
 * Con el modo multisucursal APAGADO la validación y el "disponible" siguen
 * mirando el total (productos.stock_actual), igual que antes: una
 * instalación simple con varios depósitos vende exactamente como siempre.
 */
class Stock {

    /** Suma $delta (puede ser negativo) al depósito y al total del producto. */
    public static function mover(PDO $db, int $productoId, int $depositoId, float $delta): void {
        if ($delta == 0.0) return;
        $db->prepare("UPDATE productos SET stock_actual = stock_actual + ? WHERE id = ?")
           ->execute([$delta, $productoId]);
        $db->prepare("
            INSERT INTO stock_depositos (producto_id, deposito_id, stock_actual)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE stock_actual = stock_actual + VALUES(stock_actual)
        ")->execute([$productoId, $depositoId, $delta]);
    }

    /** Deja el depósito en $nuevo y ajusta el total por la diferencia. Devuelve la diferencia. */
    public static function fijar(PDO $db, int $productoId, int $depositoId, float $nuevo): float {
        $delta = $nuevo - self::enDeposito($db, $productoId, $depositoId, true);
        self::mover($db, $productoId, $depositoId, $delta);
        return $delta;
    }

    /** Stock de un producto en un depósito (0 si no tiene fila). */
    public static function enDeposito(PDO $db, int $productoId, int $depositoId, bool $bloquear = false): float {
        $stmt = $db->prepare("SELECT stock_actual FROM stock_depositos WHERE producto_id = ? AND deposito_id = ?"
                             . ($bloquear ? ' FOR UPDATE' : ''));
        $stmt->execute([$productoId, $depositoId]);
        $v = $stmt->fetchColumn();
        return $v === false ? 0.0 : (float)$v;
    }

    /**
     * Lo que se puede vender: stock menos lo reservado por OTROS carritos.
     * Modo multi: el del depósito y sus reservas. Modo simple: el total y
     * todas las reservas (lo de siempre).
     */
    public static function disponible(PDO $db, int $productoId, int $depositoId, string $carritoId = ''): float {
        if (Sucursal::modoMulti()) {
            $stmt = $db->prepare("
                SELECT COALESCE((SELECT sd.stock_actual FROM stock_depositos sd WHERE sd.producto_id = ? AND sd.deposito_id = ?), 0)
                     - COALESCE((SELECT SUM(sr.cantidad) FROM stock_reservas sr
                                 WHERE sr.producto_id = ? AND sr.deposito_id = ? AND sr.carrito_id != ? AND sr.vence_en > NOW()), 0)
            ");
            $stmt->execute([$productoId, $depositoId, $productoId, $depositoId, $carritoId]);
        } else {
            $stmt = $db->prepare("
                SELECT p.stock_actual - COALESCE((
                    SELECT SUM(sr.cantidad) FROM stock_reservas sr
                    WHERE sr.producto_id = p.id AND sr.carrito_id != ? AND sr.vence_en > NOW()
                ), 0)
                FROM productos p WHERE p.id = ?
            ");
            $stmt->execute([$carritoId, $productoId]);
        }
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? 0.0 : (float)$v;
    }

    /** ¿El depósito existe, está activo y lo puede usar esa sucursal (propio o central)? */
    public static function depositoValido(int $depositoId, int $sucursalId): bool {
        try {
            $stmt = DB::get()->prepare("SELECT 1 FROM depositos WHERE id = ? AND activo = 1 AND (sucursal_id = ? OR es_central = 1)");
            $stmt->execute([$depositoId, $sucursalId]);
        } catch (\Throwable $e) {
            // Sin la columna es_central (migración 87 sin aplicar): solo los propios.
            $stmt = DB::get()->prepare("SELECT 1 FROM depositos WHERE id = ? AND activo = 1 AND sucursal_id = ?");
            $stmt->execute([$depositoId, $sucursalId]);
        }
        return (bool)$stmt->fetchColumn();
    }

    /** Depósito asignado a la caja; si no tiene (o ya no sirve), el principal de su sucursal. */
    public static function depositoDeCaja(?int $cajaId, int $sucursalId): int {
        if ($cajaId) {
            try {
                $stmt = DB::get()->prepare("SELECT deposito_id FROM cajas WHERE id = ?");
                $stmt->execute([$cajaId]);
                $d = $stmt->fetchColumn();
                if ($d && self::depositoValido((int)$d, $sucursalId)) return (int)$d;
            } catch (\Throwable $e) {
                // migración 92 sin aplicar: lo de siempre
            }
        }
        return Sucursal::depositoPrincipal($sucursalId);
    }

    /**
     * Depósito desde el que se vende. Modo simple: el principal de la
     * sucursal, como siempre (se ignora lo que mande el navegador). Modo
     * multi: el elegido en el POS si es válido para la sucursal, si no el de
     * la caja.
     */
    public static function depositoParaVenta(int $sucursalId, ?int $cajaId, ?int $pedido): int {
        if (!Sucursal::modoMulti()) return Sucursal::depositoPrincipal($sucursalId);
        if ($pedido && self::depositoValido($pedido, $sucursalId)) return $pedido;
        return self::depositoDeCaja($cajaId, $sucursalId);
    }

    /** ¿Se puede vender sin stock en esta sucursal? */
    public static function permiteSinStock(int $sucursalId): bool {
        $empresa = (bool)(Configuracion::get()['ventas_sin_stock'] ?? false);
        if (!Sucursal::modoMulti()) return $empresa;
        try {
            $stmt = DB::get()->prepare("SELECT ventas_sin_stock FROM sucursales WHERE id = ?");
            $stmt->execute([$sucursalId]);
            $v = $stmt->fetchColumn();
            if ($v !== false && $v !== null) return (bool)$v;
        } catch (\Throwable $e) {
            // migración 93 sin aplicar
        }
        return $empresa;
    }

    /**
     * Depósito con el que se registró un movimiento ya guardado (ventas y
     * compras no guardan el depósito en su propia fila: queda en
     * movimientos_stock). $porDefecto si no hay movimiento.
     */
    public static function depositoDeMovimiento(PDO $db, int $referenciaId, int $productoId, string $tipo, int $porDefecto): int {
        $stmt = $db->prepare("SELECT deposito_id FROM movimientos_stock WHERE referencia_id = ? AND producto_id = ? AND tipo = ? LIMIT 1");
        $stmt->execute([$referenciaId, $productoId, $tipo]);
        $v = $stmt->fetchColumn();
        return $v !== false ? (int)$v : $porDefecto;
    }
}
