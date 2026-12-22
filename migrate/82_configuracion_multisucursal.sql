-- Migración 82: flag de modo multisucursal (Fase 1, ver docs/plan-multisucursal.md).
--
-- 0 = instalación de una sola sucursal: el sistema se comporta exactamente
-- como antes de esta migración (sin filtros por sucursal, sin selector, sin
-- numeración por sucursal). Solo lo enciende soporte / el Hub — nunca
-- ConfiguracionController::actualizar() (que no lista esta columna a propósito).

ALTER TABLE configuracion
  ADD COLUMN IF NOT EXISTS multisucursal TINYINT(1) NOT NULL DEFAULT 0;
