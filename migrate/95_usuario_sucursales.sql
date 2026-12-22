-- Migración 95: rol y permisos de cada usuario POR SUCURSAL (Fase 4 multisucursal).
--
-- Niveles (decisión 15/12/2026, M1/M4/M6):
--   - superadmin       = usuarios.rol = 'admin' (los admins actuales pasan a
--                        superadmin sin tocar nada: misma columna, mismo valor).
--   - admin de sucursal = usuarios.rol = 'user' + una fila acá con rol 'admin'.
--   - usuario           = usuarios.rol = 'user' + una fila acá con rol 'user'.
--
-- Esta tabla SOLO se lee con el modo multisucursal encendido. Con el modo
-- apagado el sistema sigue usando usuarios.rol / usuarios.permisos igual que
-- siempre. Un usuario sin ninguna fila acá se evalúa como antes
-- (usuarios.permisos + usuarios.sucursal_ids).
--
-- Backfill: cada usuario no-admin recibe una fila por cada sucursal a la que
-- hoy tiene acceso (sucursal_ids NULL = todas las existentes), con sus
-- permisos actuales. Así el acceso efectivo no cambia al encender el modo.

CREATE TABLE IF NOT EXISTS usuario_sucursales (
  usuario_id  INT NOT NULL,
  sucursal_id INT NOT NULL,
  rol         ENUM('admin','user') NOT NULL DEFAULT 'user',
  permisos    LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL CHECK (permisos IS NULL OR json_valid(permisos)),
  creado_en   DATETIME NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (usuario_id, sucursal_id),
  KEY idx_us_sucursal (sucursal_id),
  CONSTRAINT fk_us_usuario  FOREIGN KEY (usuario_id)  REFERENCES usuarios (id)   ON DELETE CASCADE,
  CONSTRAINT fk_us_sucursal FOREIGN KEY (sucursal_id) REFERENCES sucursales (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO usuario_sucursales (usuario_id, sucursal_id, rol, permisos)
SELECT u.id, s.id, 'user', u.permisos
FROM usuarios u
JOIN sucursales s
  ON (u.sucursal_ids IS NULL
      OR JSON_LENGTH(u.sucursal_ids) = 0
      OR JSON_CONTAINS(u.sucursal_ids, CAST(s.id AS CHAR)))
WHERE u.rol <> 'admin';
