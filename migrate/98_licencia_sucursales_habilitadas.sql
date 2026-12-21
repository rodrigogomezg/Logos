-- Migración 98: cuántas sucursales habilita la licencia (Fase 5).
--
-- Lo informa el Hub en cada heartbeat (sucursales activas del cliente).
-- NULL = el Hub todavía no lo informó (Hub viejo o sin verificar): no limita
-- nada. Con 2 o más, el heartbeat enciende configuracion.multisucursal; nunca
-- lo apaga solo (apagarlo exige un backup, decisión B3: lo hace soporte).

ALTER TABLE licencia_estado
  ADD COLUMN IF NOT EXISTS sucursales_habilitadas INT NULL DEFAULT NULL;
