-- Multisucursal Fase 3: depósito de cada línea de compra (una compra se
-- puede repartir entre varios depósitos). NULL = filas viejas: el depósito
-- real queda en movimientos_stock, que es lo que se usa para revertir.
ALTER TABLE compra_items
  ADD COLUMN IF NOT EXISTS deposito_id INT NULL DEFAULT NULL;
