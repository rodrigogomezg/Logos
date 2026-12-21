-- Multisucursal Fase 3: stock_depositos pasa a ser el stock real.
-- productos.stock_actual queda como total de la empresa, mantenido siempre
-- como suma de stock_depositos.
--
-- Hasta acá los dos registros se desfasaban (stock inicial, eliminar un
-- movimiento de CC y el "ajuste" solo tocaban el total). Este resync deja la
-- suma por depósito igual al total de cada producto: la diferencia se carga
-- en el depósito principal de la sucursal 1. El total de cada producto NO
-- cambia, así que en una instalación simple (un solo depósito) el stock que
-- se ve y se vende queda idéntico.
--
-- Un solo statement a propósito (si falla, no deja nada a medias).
INSERT INTO stock_depositos (producto_id, deposito_id, stock_actual)
SELECT p.id,
       d.id,
       p.stock_actual - COALESCE((
           SELECT SUM(sd2.stock_actual) FROM stock_depositos sd2
           WHERE sd2.producto_id = p.id AND sd2.deposito_id <> d.id
       ), 0)
FROM productos p
CROSS JOIN (SELECT id FROM depositos WHERE sucursal_id = 1 ORDER BY es_principal DESC, id LIMIT 1) d
WHERE 1 = 1
ON DUPLICATE KEY UPDATE stock_actual = VALUES(stock_actual);
