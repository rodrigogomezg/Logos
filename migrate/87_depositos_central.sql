-- Migración 87: depósito central de la empresa (decisión C7, 15/12/2026).
--
-- Un depósito marcado como central lo ven y lo usan todas las sucursales.
-- Sigue teniendo un sucursal_id (la columna es NOT NULL con FK), pero con
-- es_central = 1 ese valor no limita quién lo usa. Default 0: ningún
-- depósito existente cambia.

ALTER TABLE depositos
  ADD COLUMN IF NOT EXISTS es_central TINYINT(1) NOT NULL DEFAULT 0;
