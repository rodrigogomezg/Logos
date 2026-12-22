-- Migración 86: datos propios de cada sucursal para el encabezado de los
-- comprobantes, y punto de venta ARCA compartido o propio.
--
-- Razón social, CUIT y condición de IVA son siempre los de la empresa
-- (decisión D2, 15/12/2026: mismo CUIT siempre). El resto, campo por campo:
-- lo que la sucursal deje vacío se toma de la empresa (Sucursal::datosEmisor).
--
-- pv_propio = 0 (default): la sucursal factura con el punto de venta de la
-- empresa (configuracion.punto_venta). pv_propio = 1: usa sucursales.punto_venta,
-- y si está vacío esa sucursal sola no puede facturar (decisión F8).
-- sucursales.punto_venta ya existía pero nunca se usó en ningún lado; el
-- default 0 garantiza que un valor viejo cargado ahí no cambie nada hasta que
-- alguien elija "propio" a propósito.
--
-- Todo esto solo tiene efecto con configuracion.multisucursal = 1.

ALTER TABLE sucursales
  ADD COLUMN IF NOT EXISTS iibb      VARCHAR(50)  NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS website   VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS pv_propio TINYINT(1)   NOT NULL DEFAULT 0;
