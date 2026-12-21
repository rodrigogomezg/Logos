-- Migración 97: token del Hub por sucursal (Fase 5, decisiones R5 / S3 / C4).
--
-- Cada sucursal es una licencia propia en el Hub (primero se da de alta allá,
-- con su cargo, y después se vincula acá con su token). La sucursal 1 sigue
-- usando el token de licencia_estado; estas columnas son para las demás.
--
--   hub_token          token de la sucursal en el Hub (NULL = sin vincular)
--   hub_estado         último estado que respondió el Hub para ese token
--                      (al_dia / en_gracia / bloqueado / token_invalido)
--   hub_verificado_en  último heartbeat exitoso de ese token. Se inicializa
--                      al vincularlo: el plazo de 15 días sin verificar
--                      (misma regla que la licencia principal) corre desde ahí.
--
-- Una sucursal sin token no se restringe nunca: así una instalación que ya
-- tenía sucursales cargadas sigue igual hasta que soporte las vincule.

ALTER TABLE sucursales
  ADD COLUMN IF NOT EXISTS hub_token         VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS hub_estado        VARCHAR(20) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS hub_verificado_en DATETIME    NULL DEFAULT NULL,
  ADD UNIQUE KEY IF NOT EXISTS uq_sucursales_hub_token (hub_token);
