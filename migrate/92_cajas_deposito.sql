-- Multisucursal Fase 3: depósito desde el que vende cada caja.
-- NULL = el depósito principal de su sucursal (lo de siempre).
ALTER TABLE cajas
  ADD COLUMN IF NOT EXISTS deposito_id INT NULL DEFAULT NULL;
