<?php

declare(strict_types=1);

/**
 * Lista fija (no configurable por request) de tablas que forman el
 * "backup liviano": productos/clientes/proveedores + todo lo que
 * ConfiguracionController::resetFabrica() ya trata como dato operativo del
 * negocio, más las tablas de documentos/movimientos agregadas al esquema
 * después de que resetFabrica() se escribió (devoluciones, notas de envío,
 * cheques, cierres de caja, stock por depósito/reserva, escalas de precio).
 *
 * Deliberadamente afuera: usuarios/configuracion/licencia_estado (backup
 * liviano no debe tocarlos — ver CLAUDE.md), productos_import_* (historial
 * de corridas de importación, no dato de negocio en sí), reglas_precio/
 * listas_precio/rubros/marcas (configuración de catálogo, no movimiento),
 * sucursales/depositos (infraestructura — un restore liviano es siempre
 * sobre la MISMA instalación, esas filas ya están ahí con los mismos IDs).
 */
final class BackupTablas {
    public const LIVIANO = [
        'productos', 'clientes', 'proveedores', 'vendedores',
        'cajas', 'caja_turnos', 'caja_movimientos', 'caja_cierres',
        'ventas', 'venta_items', 'venta_pagos',
        'compras', 'compra_items', 'compra_pagos',
        'cuenta_corriente_movimientos', 'cc_asignaciones',
        'movimientos_stock', 'stock_depositos', 'stock_reservas',
        'devoluciones', 'devolucion_items',
        'notas_envio', 'nota_envio_items',
        'cheques', 'mp_pagos', 'escalas_precio',
        // gastos sí (movimientos del negocio); gasto_categorias NO — es catálogo
        // de configuración, igual que rubros/marcas (ver nota de arriba): un
        // restore liviano es sobre la misma instalación, esas filas ya están.
        'gastos',
    ];

    /**
     * Tablas excluidas del backup completo:
     * - licencia_estado: no debe viajar el estado de licencia/Hub de una
     *   instalación a otra (ver CLAUDE.md).
     * - _schema_migrations: si viajara, quedaría marcada la migración que
     *   crea licencia_estado (66_licencia_estado.sql) como "ya aplicada"
     *   en la instalación nueva sin que la tabla exista de verdad (porque
     *   licencia_estado se excluye del dump) — el motor de migraciones
     *   (server_manager.rs::run_migrations()) nunca la volvería a crear.
     *   Excluir _schema_migrations entera es la forma simple y robusta de
     *   evitar esto: la instalación nueva arranca con cero migraciones
     *   selladas, así que TODAS se reintentan solas en el próximo arranque
     *   — las que ya existen fallan con "already exists" y se sellan igual
     *   (comportamiento tolerante ya existente del runner), y licencia_estado
     *   se crea de cero con su fila semilla (INSERT IGNORE de la 66). Mismo
     *   principio que ya usa Configuracion::restaurarDesde() para el
     *   restore total: dejar que las migraciones se reapliquen solas.
     */
    public const COMPLETO_TABLAS_EXCLUIDAS = ['licencia_estado', '_schema_migrations'];

    /**
     * Backup POR SUCURSAL (multisucursal, Fase 5): solo se genera, no se
     * restaura. Catálogo global completo + operaciones, cuenta corriente y
     * stock de UNA sucursal. Cada filtro es la cláusula WHERE de mysqldump;
     * {S} se reemplaza por el id (entero) de la sucursal.
     */
    public const SUCURSAL_CATALOGO = [
        'productos', 'clientes', 'proveedores', 'vendedores', 'escalas_precio',
        'rubros', 'marcas', 'listas_precio', 'reglas_precio', 'gasto_categorias',
    ];
    public const SUCURSAL_FILTROS = [
        'sucursales'                   => 'id = {S}',
        'depositos'                    => 'sucursal_id = {S}',
        'cajas'                        => 'sucursal_id = {S}',
        'caja_turnos'                  => 'sucursal_id = {S}',
        'caja_movimientos'             => 'sucursal_id = {S}',
        'caja_cierres'                 => 'sucursal_id = {S}',
        'ventas'                       => 'sucursal_id = {S}',
        'venta_items'                  => 'venta_id IN (SELECT id FROM ventas WHERE sucursal_id = {S})',
        'venta_pagos'                  => 'venta_id IN (SELECT id FROM ventas WHERE sucursal_id = {S})',
        'mp_pagos'                     => 'venta_id IN (SELECT id FROM ventas WHERE sucursal_id = {S})',
        'notas_envio'                  => 'venta_id IN (SELECT id FROM ventas WHERE sucursal_id = {S})',
        'nota_envio_items'             => 'nota_envio_id IN (SELECT ne.id FROM notas_envio ne JOIN ventas v ON v.id = ne.venta_id WHERE v.sucursal_id = {S})',
        'devoluciones'                 => 'venta_id IN (SELECT id FROM ventas WHERE sucursal_id = {S})',
        'devolucion_items'             => 'devolucion_id IN (SELECT d.id FROM devoluciones d JOIN ventas v ON v.id = d.venta_id WHERE v.sucursal_id = {S})',
        'cheques'                      => 'sucursal_id = {S}',
        'compras'                      => 'sucursal_id = {S}',
        'compra_items'                 => 'compra_id IN (SELECT id FROM compras WHERE sucursal_id = {S})',
        'compra_pagos'                 => 'compra_id IN (SELECT id FROM compras WHERE sucursal_id = {S})',
        'cuenta_corriente_movimientos' => 'sucursal_id = {S}',
        'cc_asignaciones'              => 'movimiento_id IN (SELECT id FROM cuenta_corriente_movimientos WHERE sucursal_id = {S})',
        'gastos'                       => 'sucursal_id = {S}',
        'stock_depositos'              => 'deposito_id IN (SELECT id FROM depositos WHERE sucursal_id = {S})',
        'movimientos_stock'            => 'deposito_id IN (SELECT id FROM depositos WHERE sucursal_id = {S})',
        'stock_reservas'               => 'deposito_id IN (SELECT id FROM depositos WHERE sucursal_id = {S})',
    ];
}
