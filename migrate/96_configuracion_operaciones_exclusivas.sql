-- Migración 96: alcance de las operaciones entre sucursales (Fase 4, decisión J).
--
--   1 = cada sucursal con exclusividad sobre sus operaciones: quien no es
--       superadmin ve y opera solo ventas, compras, gastos, presupuestos y
--       notas de envío de la sucursal en la que está parado.
--   0 = la empresa como un todo: todos ven las operaciones de todas.
--
-- El estado de cuenta de un cliente muestra siempre todo (con la sucursal de
-- cada movimiento), en los dos modos. Solo se aplica con el modo
-- multisucursal encendido; con el modo apagado no filtra nada.

ALTER TABLE configuracion
  ADD COLUMN IF NOT EXISTS operaciones_exclusivas TINYINT(1) NOT NULL DEFAULT 1;
