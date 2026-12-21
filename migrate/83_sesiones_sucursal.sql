-- Migración 83: sucursal activa de cada sesión, guardada en el servidor.
--
-- Antes la sucursal activa vivía solo en el localStorage del navegador; el
-- servidor la deducía por request desde el caja_id del body. NULL = la sesión
-- todavía no eligió sucursal (sesiones abiertas antes de esta migración, o
-- el instante entre el login y la elección de caja) — Sucursal::activa()
-- resuelve un default en ese caso. Sin FK a propósito: una sucursal
-- desactivada no tiene que romper el login de nadie.

ALTER TABLE sesiones
  ADD COLUMN IF NOT EXISTS sucursal_id INT NULL DEFAULT NULL;
