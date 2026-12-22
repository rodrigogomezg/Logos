-- Migración 85: sucursal en la bitácora (decisión 15/12/2026).
-- Se registra la sucursal activa de la sesión que hizo la acción. Filas
-- existentes quedan en la sucursal 1.

ALTER TABLE log_acciones
  ADD COLUMN IF NOT EXISTS sucursal_id INT NOT NULL DEFAULT 1,
  ADD INDEX IF NOT EXISTS idx_log_sucursal (sucursal_id);
