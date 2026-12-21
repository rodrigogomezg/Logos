# Plan multisucursal

Base: `docs/auditoria-multisucursal-fase0.md` y `docs/preguntas-multisucursal.md` (decisiones del 15/12/2026).
Topología: un servidor central y las sucursales como PCs Cliente por VPN (Headscale, manual por soporte).
Cliente piloto: 3 sucursales con 1 caja cada una, instalación nueva, **salida el 01/01/2027**.

## Restricción de calendario

Del 15/12 al 01/01 hay **17 días corridos**, con Navidad en el medio, no un mes. Para llegar:
- **Versión candidata publicada el 26/12**, instalada y probada en 3 PCs o VMs el 27-28/12.
- **29-31/12**: instalación en el cliente, VPN, carga de datos y margen para corregir.

Por eso el trabajo se divide en **lo que el cliente necesita el 01/01** y **lo que llega en enero** como actualizaciones normales. Todo lo de enero se diseña desde ahora (columnas y modelo), así no hay que rehacer nada.

## Reglas que valen para todas las fases

- **Con el modo apagado, una instalación de una sola sucursal se comporta exactamente igual que hoy.** El helper de alcance no aplica ningún filtro, la numeración y la UI no cambian, y no aparece el selector.
- Migraciones solo aditivas, con defaults, una por tabla o entidad. Correr `check_migraciones_orden.php`.
- Cada versión se prueba también **actualizando** una copia de la base real del cliente de una sola sucursal (regla de `CLAUDE.md`), no solo con una instalación nueva.
- El alcance por sucursal se aplica **en el servidor**: el navegador nunca decide qué datos puede ver.

---

## Fase 1: cimientos (16-18/12)

1. **Proteger la sucursal 1:** siempre tiene que existir al menos una sucursal activa.
2. **`configuracion.multisucursal`** (`DEFAULT 0`), escrito solo desde la sincronización con el Hub o por soporte.
3. **Helper `Sucursal`** (api/helpers):
   - `deCaja()` y `depositoDeCaja()` para los INSERT,
   - `alcance()` y `filtroSql()` para los SELECT (sin filtro con el modo apagado),
   - `permitida()`,
   - `activa()`, que valida contra el usuario.
4. **Sucursal activa en el servidor:** la sesión guarda la sucursal (columna en `sesiones`), elegida al iniciar sesión y validada contra el acceso del usuario.
5. **PC fija a una sucursal:** se configura en cada PC y el admin la puede cambiar o liberar.
6. **Guardar `sucursal_id` en todos los INSERT que hoy lo pierden:** turnos, cierres, movimientos de caja, retiros por compra, CC, Mercado Pago, notas de envío, retiros por nota de crédito y alta de caja.
7. **`sucursal_id` en `cuenta_corriente_movimientos` y `log_acciones`**, completando los datos existentes con 1.
8. **Sucursal inactiva:** no puede abrir caja ni vender (el POS muestra un error), pero sus datos se siguen viendo.
9. Identificadores de sincronización en las tablas nuevas o tocadas, para la etapa offline futura.

## Fase 2: sucursal como entidad completa (18-20/12)

1. **Datos propios por sucursal (todos los de D1),** con fallback campo por campo a la empresa en un helper único (`Sucursal::datosEmisor()`), usado por los PDF, los recibos, los mails y el título de la ventana.
2. **Punto de venta ARCA por sucursal:** compartido o propio según la configuración. `AfipWs`, `AfipQr` y `ReciboGenerador` toman el punto de venta y el domicilio de la sucursal de la venta. Mismo certificado y mismo CUIT. Si a una sucursal le falta el punto de venta, solo esa sucursal no puede facturar.
3. **Numeración interna por sucursal** con el formato `0002-00000123`, por tipo de comprobante (incluye compras y pedidos). Con el modo apagado sigue la numeración actual. La sucursal original continúa su secuencia y las nuevas arrancan en 1.
4. **Alta de sucursal en Configuración:** solo si el Hub la habilita. Crea automáticamente una caja y un depósito. Activar/desactivar.
5. **Depósito central:** pertenece a la empresa y lo usan todas las sucursales.

## Fase 3: stock por depósito (20-23/12)

1. **`stock_depositos` pasa a ser el stock real.** `productos.stock_actual` queda como total de la empresa, mantenido siempre como suma. La migración vuelca todo el stock actual al depósito 1, así que en una instalación simple el número no cambia.
2. **Depósito asignado a cada caja,** con selector en el POS para cambiarlo.
3. **Validar stock y "vender sin stock"** contra el depósito desde el que se vende. "Vender sin stock" pasa a configurarse por sucursal.
4. **Elegir depósito siempre en:** compras (con reparto entre varios depósitos), ajustes, stock inicial, devoluciones (al depósito de la sucursal donde se devuelve) e importación.
5. **Transferencias inmediatas** entre depósitos: origen, destino, cantidad y confirmar.
6. **Solapa de stock** con el desglose por depósito y la sucursal de cada depósito.
7. **Reservas por depósito.**

## Fase 4: usuarios, alcance y visibilidad (22-24/12)

1. **Tres niveles obligatorios:** superadmin, admin de sucursal y usuario. Los admins actuales pasan a superadmin.
2. **Rol y permisos por usuario y por sucursal** (un usuario puede tener rol distinto en cada sucursal). Tabla `usuario_sucursales`; `sucursal_ids` se migra a esa tabla.
3. **El admin de sucursal** administra todo lo de su sucursal, incluidos sus usuarios, y no ve las otras.
4. **"Todas las sucursales" es exclusivo del superadmin.**
5. **Configuración de empresa "exclusividad / empresa como un todo",** aplicada con la misma lógica a ventas, compras, gastos, presupuestos y notas de envío. El estado de cuenta del cliente muestra siempre todo, con la sucursal de cada movimiento.
6. Cambiar de sucursal pide confirmación y cierra la venta en curso.

## Fase 5: reportes mínimos, Hub, wizard, backup (23-26/12)

1. **Filtros empresa / sucursal / caja** en el dashboard actual, ventas, compras, gastos, cierres, libro de IVA (general y por sucursal) y bitácora.
2. **Hub (repo aparte):**
   - un token por sucursal,
   - un heartbeat por sucursal,
   - el Hub informa la cantidad de sucursales habilitadas, lo que activa el modo,
   - crear y desactivar sucursales,
   - si cualquier sucursal está en mora, se bloquea toda la empresa.
3. **Wizard:** carga la empresa y la primera sucursal, con opción de agregar más si el token lo habilita. Pide la sucursal de la PC en el rol Cliente y después de restaurar un súper backup.
4. **Backup por sucursal:** solo generar (operaciones, CC y stock de esa sucursal, más el catálogo global). El completo y el automático siguen igual.
5. **Prueba completa:** 3 sucursales en VMs, más la regresión sobre la copia de la base real de una sola sucursal. **Publicar la versión candidata el 26/12.**

---

## Enero, después de la salida (actualizaciones normales)

- Recargo de precio por sucursal (porcentaje sobre el precio de lista).
- Vendedores por sucursal y sus comisiones.
- Mail, WhatsApp y Mercado Pago compartidos o por sucursal (lo elige el superadmin). Posnet por sucursal.
- Rediseño del dashboard con todas las estadísticas filtrables por empresa, sucursal y caja, más el comparativo entre sucursales.
- Exportación a Excel con la columna de sucursal.
- Backup liviano con la opción "por sucursal".
- Desactivar el modo multisucursal (con backup obligatorio).
- Etapa 2: un servidor por sucursal que vende sin internet y sincroniza con el central.

**A confirmar con Rodrigo:** si alguno de estos puntos es imprescindible para el cliente el 01/01, sube al plan de diciembre y otra cosa baja.

## Lo que necesita resolver Rodrigo

- **Datos del cliente:** razón social, CUIT, datos de las 3 sucursales, y si usan el mismo punto de venta o uno propio cada una.
- **Alta de los puntos de venta en ARCA** (con su domicilio), si van a ser propios.
- **Hub:** decidir quién hace los cambios en `drilogs/hub` (puede ser una sesión aparte).
- **Headscale:** levantar el servidor de VPN y definir dónde corre.
- **Hardware de prueba:** 3 PCs o VMs.
- **Base real** del cliente de una sola sucursal, para la prueba de regresión.
- **PC servidor del cliente:** siempre encendida, con UPS.
