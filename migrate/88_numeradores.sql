-- Migración 88: numeración interna por sucursal (decisiones E1-E5, 15/12/2026).
--
-- Un contador por sucursal y por serie ('ventas', 'compras'). Solo se usa con
-- configuracion.multisucursal = 1; con el modo apagado el número sigue siendo
-- el id de la fila, como siempre (ver api/helpers/Numerador.php).

CREATE TABLE IF NOT EXISTS numeradores (
  sucursal_id INT         NOT NULL,
  serie       VARCHAR(20) NOT NULL,
  ultimo      INT         NOT NULL DEFAULT 0,
  PRIMARY KEY (sucursal_id, serie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
