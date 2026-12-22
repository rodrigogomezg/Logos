-- Multisucursal Fase 3: "vender sin stock" por sucursal.
-- NULL = lo que diga la configuración de la empresa (lo de siempre).
-- Solo se mira con el modo multisucursal encendido.
ALTER TABLE sucursales
  ADD COLUMN IF NOT EXISTS ventas_sin_stock TINYINT(1) NULL DEFAULT NULL;
