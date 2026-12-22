-- Migración 84: sucursal donde se generó cada movimiento de cuenta corriente.
--
-- Clientes y cuentas corrientes siguen siendo GLOBALES (decisión 15/12/2026);
-- la columna es solo para mostrar en el estado de cuenta de qué sucursal es
-- cada movimiento. Filas existentes quedan en la sucursal 1 (la única que
-- existía operativamente hasta ahora).

ALTER TABLE cuenta_corriente_movimientos
  ADD COLUMN IF NOT EXISTS sucursal_id INT NOT NULL DEFAULT 1,
  ADD INDEX IF NOT EXISTS idx_ccm_sucursal (sucursal_id);
