-- Migración 80: categorías de gasto (pantalla "Servicios y gastos").
--
-- Administrables por el usuario (agregar / desactivar); las de base solo
-- evitan arrancar con la lista vacía. Nunca se borran filas — un gasto
-- histórico sigue apuntando a su categoría aunque se desactive.
--
-- INSERT IGNORE con VALUES literales (no INSERT ... SELECT): ver
-- migrate/70_fix_tour_demo.sql sobre el problema con STRICT_TRANS_TABLES.

CREATE TABLE IF NOT EXISTS gasto_categorias (
    id     INT          NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(80)  NOT NULL,
    activo TINYINT(1)   NOT NULL DEFAULT 1,
    orden  INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uk_gasto_categorias_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO gasto_categorias (nombre, orden) VALUES
    ('Servicios',     1),
    ('Alquiler',      2),
    ('Sueldos',       3),
    ('Impuestos',     4),
    ('Comida',        5),
    ('Mantenimiento', 6),
    ('Varios',        7);
