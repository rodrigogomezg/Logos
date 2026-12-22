-- Migración 90: número interno por sucursal de cada compra ('0002-00000123').
--
-- NULL = numerada con el esquema de siempre (id de la fila). Las filas
-- existentes quedan en NULL, así que ningún número ya emitido cambia.

ALTER TABLE compras
  ADD COLUMN IF NOT EXISTS numero_interno VARCHAR(20) NULL DEFAULT NULL,
  ADD INDEX IF NOT EXISTS idx_compras_numero_interno (numero_interno);
