<?php

require_once __DIR__ . '/../config/db.php';

/**
 * Totales de gastos para los reportes que calculan ganancia real (Dashboard,
 * Rentabilidad, Resumen ejecutivo) — un único lugar para la consulta, así los
 * tres restan exactamente lo mismo.
 *
 * Convenciones:
 *  - Un gasto se imputa al período por su `fecha` (fecha de PAGO), no por la
 *    fecha en que se cargó.
 *  - Los anulados nunca suman.
 *  - $cajaId: el filtro por caja del Dashboard. Los gastos de caja llevan
 *    caja_id; los "de afuera" no se pueden atribuir a ninguna caja, así que
 *    con ese filtro activo no entran.
 *
 * Tolerante a fallos a propósito: si la tabla `gastos` todavía no existe (una
 * migración que falló) o la consulta rompe, devuelve cero en vez de tirar el
 * Dashboard entero — un reporte de ganancia no puede dejar de abrir por una
 * pantalla nueva. El error queda en el log.
 */
final class Gastos {

    private static function filtro(string $desde, string $hasta, ?int $cajaId, ?int $sucursalId = null): array {
        $where  = ["g.estado = 'activo'", 'g.fecha BETWEEN ? AND ?'];
        $params = [$desde, $hasta];
        if ($cajaId) { $where[] = 'g.caja_id = ?'; $params[] = $cajaId; }
        // Multisucursal: gastos de una sucursal (los "de afuera" también
        // tienen sucursal: la de quien los cargó).
        if ($sucursalId) { $where[] = 'g.sucursal_id = ?'; $params[] = $sucursalId; }
        return [implode(' AND ', $where), $params];
    }

    public static function total(string $desde, string $hasta, ?int $cajaId = null, ?int $sucursalId = null): float {
        try {
            [$w, $p] = self::filtro($desde, $hasta, $cajaId, $sucursalId);
            $st = DB::get()->prepare("SELECT COALESCE(SUM(g.monto), 0) FROM gastos g WHERE $w");
            $st->execute($p);
            return (float)$st->fetchColumn();
        } catch (\Throwable $e) {
            error_log('[Gastos::total] ' . $e->getMessage());
            return 0.0;
        }
    }

    /** [['categoria' => 'Servicios', 'total' => 1234.5], ...] de mayor a menor. */
    public static function porCategoria(string $desde, string $hasta, ?int $cajaId = null, ?int $sucursalId = null): array {
        try {
            [$w, $p] = self::filtro($desde, $hasta, $cajaId, $sucursalId);
            $st = DB::get()->prepare("
                SELECT c.nombre AS categoria, SUM(g.monto) AS total
                FROM gastos g JOIN gasto_categorias c ON c.id = g.categoria_id
                WHERE $w
                GROUP BY c.id, c.nombre
                ORDER BY total DESC
            ");
            $st->execute($p);
            return array_map(fn($r) => ['categoria' => $r['categoria'], 'total' => round((float)$r['total'], 2)], $st->fetchAll());
        } catch (\Throwable $e) {
            error_log('[Gastos::porCategoria] ' . $e->getMessage());
            return [];
        }
    }

    /** ['2026-10-21' => 1500.0, ...] — gasto total por día. */
    public static function porDia(string $desde, string $hasta, ?int $cajaId = null, ?int $sucursalId = null): array {
        try {
            [$w, $p] = self::filtro($desde, $hasta, $cajaId, $sucursalId);
            $st = DB::get()->prepare("SELECT g.fecha AS dia, SUM(g.monto) AS total FROM gastos g WHERE $w GROUP BY g.fecha");
            $st->execute($p);
            return array_map('floatval', array_column($st->fetchAll(), 'total', 'dia'));
        } catch (\Throwable $e) {
            error_log('[Gastos::porDia] ' . $e->getMessage());
            return [];
        }
    }

    /** ['2026-10' => 45000.0, ...] — gasto total por mes, desde el 1° del mes de hace $meses meses. */
    public static function porMes(int $meses): array {
        try {
            $st = DB::get()->prepare("
                SELECT DATE_FORMAT(g.fecha, '%Y-%m') AS mes, SUM(g.monto) AS total
                FROM gastos g
                WHERE g.estado = 'activo'
                  AND g.fecha >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL ? MONTH), '%Y-%m-01')
                GROUP BY mes
            ");
            $st->execute([$meses]);
            return array_map('floatval', array_column($st->fetchAll(), 'total', 'mes'));
        } catch (\Throwable $e) {
            error_log('[Gastos::porMes] ' . $e->getMessage());
            return [];
        }
    }

    /** ¿El usuario puede ver gastos y ganancia neta? Exige ver costos Y gastos. */
    public static function puedeVerNeta(): bool {
        return Auth::puede('costos') && Auth::puede('gastos');
    }
}
