<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/Sucursal.php';

/**
 * Numeración interna por sucursal (Fase 2 multisucursal, decisiones E1-E5).
 *
 * Formato: '0002-00000123' (sucursal - correlativo). Un correlativo por
 * sucursal y por serie ('ventas' cubre remitos, presupuestos, facturas y NC,
 * igual que hoy comparten la secuencia del id; 'compras' las compras).
 *
 * Con el modo multisucursal APAGADO no hace nada: la columna numero_interno
 * queda NULL y el número que se ve sigue siendo LPAD(id, 8, '0'), como siempre.
 *
 * Arranque de cada contador (E4): continúa por encima del último número
 * emitido con el esquema viejo en esa sucursal (MAX(id) de sus filas sin
 * numero_interno). Así, al activar el modo en un cliente existente, la
 * sucursal original sigue su secuencia sin repetir números, y una sucursal
 * nueva (sin filas viejas) arranca en 1.
 */
class Numerador {

    private const TABLAS = ['ventas' => 'ventas', 'compras' => 'compras'];

    /**
     * Asigna el número interno a una fila recién insertada. Llamar dentro de
     * la misma transacción del INSERT, justo después de leer lastInsertId():
     * el UPDATE sobre numeradores bloquea la fila del contador hasta el
     * commit, así dos cajas de la misma sucursal no pueden sacar el mismo
     * número, y si la transacción se revierte el número no se consume.
     *
     * Devuelve el número asignado, o null con el modo apagado.
     */
    public static function asignar(PDO $db, string $serie, int $id): ?string {
        if (!isset(self::TABLAS[$serie]) || $id < 1) return null;
        if (!Sucursal::modoMulti()) return null;
        $tabla = self::TABLAS[$serie];
        // Migración de numero_interno sin aplicar en esta PC: la venta se
        // guarda igual, con el número de siempre (id), en vez de fallar.
        if (!self::tieneColumna($tabla)) return null;

        $stmt = $db->prepare("SELECT sucursal_id, numero_interno FROM $tabla WHERE id = ?");
        $stmt->execute([$id]);
        $fila = $stmt->fetch();
        if (!$fila) return null;
        if ($fila['numero_interno'] !== null) return $fila['numero_interno'];
        $sucursalId = (int)$fila['sucursal_id'];

        // Contador inexistente: se crea arrancando después del último número
        // viejo de la sucursal (0 si no tiene ninguno).
        $inicio = $db->prepare("SELECT COALESCE(MAX(id), 0) FROM $tabla WHERE sucursal_id = ? AND numero_interno IS NULL AND id <> ?");
        $inicio->execute([$sucursalId, $id]);
        $db->prepare("INSERT IGNORE INTO numeradores (sucursal_id, serie, ultimo) VALUES (?, ?, ?)")
           ->execute([$sucursalId, $serie, (int)$inicio->fetchColumn()]);

        $db->prepare("UPDATE numeradores SET ultimo = ultimo + 1 WHERE sucursal_id = ? AND serie = ?")
           ->execute([$sucursalId, $serie]);
        $sel = $db->prepare("SELECT ultimo FROM numeradores WHERE sucursal_id = ? AND serie = ?");
        $sel->execute([$sucursalId, $serie]);
        $numero = self::formato($sucursalId, (int)$sel->fetchColumn());

        $db->prepare("UPDATE $tabla SET numero_interno = ? WHERE id = ?")->execute([$numero, $id]);
        return $numero;
    }

    public static function formato(int $sucursalId, int $correlativo): string {
        return sprintf('%04d-%08d', $sucursalId, $correlativo);
    }

    private static array $tieneColumna = [];

    /**
     * Expresión SQL del número visible: el interno si existe, si no el de siempre.
     * $tabla es 'ventas' o 'compras'. Si la migración de numero_interno no
     * corrió (falló en esa PC), devuelve la expresión vieja: un listado de
     * ventas no puede dejar de abrir por esto.
     */
    public static function sql(string $alias, string $tabla = 'ventas'): string {
        $viejo = "LPAD($alias.id, 8, '0')";
        if (!isset(self::TABLAS[$tabla])) return $viejo;
        return self::tieneColumna($tabla) ? "COALESCE($alias.numero_interno, $viejo)" : $viejo;
    }

    private static function tieneColumna(string $tabla): bool {
        if (!isset(self::$tieneColumna[$tabla])) {
            try {
                $r = DB::get()->query("SHOW COLUMNS FROM $tabla LIKE 'numero_interno'")->fetch();
                self::$tieneColumna[$tabla] = (bool)$r;
            } catch (\Throwable $e) {
                self::$tieneColumna[$tabla] = false;
            }
        }
        return self::$tieneColumna[$tabla];
    }
}
