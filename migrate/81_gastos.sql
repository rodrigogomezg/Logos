-- Migración 81: gastos del negocio (pantalla "Servicios y gastos").
--
-- Un gasto puede salir de la CAJA (crea un `retiro` en el turno abierto, así
-- el arqueo y el cierre lo descuentan solos — mismo mecanismo que las compras)
-- o de AFUERA (no toca la caja; solo cuenta para la ganancia).
--
-- caja_movimiento_id enlaza el gasto con su retiro. Es una columna a
-- propósito, no un LIKE sobre `motivo` como hacen las compras: anular el gasto
-- borra exactamente ese retiro y ningún otro. Sin FK: el retiro vive en una
-- tabla que ya se respalda/restaura por su cuenta.
--
-- `fecha` es la fecha de PAGO — es la que imputa el gasto a un mes en el
-- dashboard. `estado = 'anulado'` en vez de borrar: queda para auditoría.
--
-- sync_uuid + trigger: mismo patrón que migrate/54_sync_uuid.sql (la tabla se
-- escribe en cada sucursal).

CREATE TABLE IF NOT EXISTS gastos (
    id                  INT           NOT NULL AUTO_INCREMENT,
    sync_uuid           CHAR(36)      NOT NULL,
    sucursal_id         INT           NOT NULL DEFAULT 1,
    fecha               DATE          NOT NULL,
    categoria_id        INT           NOT NULL,
    descripcion         VARCHAR(255)  NOT NULL,
    proveedor           VARCHAR(150)  DEFAULT NULL,
    monto               DECIMAL(14,2) NOT NULL,
    origen              ENUM('caja','afuera') NOT NULL,
    medio_pago          ENUM('efectivo','transferencia','tarjeta') NOT NULL,
    caja_id             INT           DEFAULT NULL,
    caja_movimiento_id  INT           DEFAULT NULL,
    estado              ENUM('activo','anulado') NOT NULL DEFAULT 'activo',
    usuario_id          INT           NOT NULL,
    creado_en           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    anulado_en          DATETIME      DEFAULT NULL,
    anulado_por         INT           DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_gastos_sync_uuid (sync_uuid),
    KEY idx_gastos_fecha (fecha),
    KEY idx_gastos_categoria (categoria_id),
    KEY idx_gastos_caja_mov (caja_movimiento_id),
    CONSTRAINT fk_gastos_sucursal  FOREIGN KEY (sucursal_id)  REFERENCES sucursales (id),
    CONSTRAINT fk_gastos_categoria FOREIGN KEY (categoria_id) REFERENCES gasto_categorias (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TRIGGER trg_gastos_sync_uuid BEFORE INSERT ON gastos
FOR EACH ROW SET NEW.sync_uuid = IF(NEW.sync_uuid IS NULL OR NEW.sync_uuid = '', UUID(), NEW.sync_uuid);
