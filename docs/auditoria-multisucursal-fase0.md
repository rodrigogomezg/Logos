# Fase 0: auditoría multisucursal de Logos

Fecha: 15/12/2026 — estado auditado: rama `fix/24-critical-errors` (v1.0.38).
Auditoría de solo lectura: no se modificó código.

**Resumen:** mucha de la estructura ya existe (sucursal 1 fija, `sucursal_id NOT NULL DEFAULT 1`, depósitos, `usuarios.sucursal_ids`, ABM de sucursales). Pero en la práctica el sistema todavía funciona como uno de una sola sucursal:
- Muchos INSERT no guardan la sucursal, así que se quedan siempre con el default 1.
- El servidor no sabe cuál es la sucursal activa. Solo la conoce el navegador.
- Stock, precios, clientes, cuenta corriente, punto de venta ARCA y licencia son globales.

Hay además dos riesgos actuales que no esperan a esta feature: se puede borrar la sucursal 1, y hay instalaciones viejas que pueden tener dos sucursales.

---

## 1. Qué tablas tienen `sucursal_id`

| Tabla | Columna | Default / NULL | FK |
|---|---|---|---|
| `cajas`, `ventas`, `compras` | `sucursal_id` | `NOT NULL DEFAULT 1` | sí (mig. 45) |
| `caja_turnos`, `caja_cierres`, `caja_movimientos` | `sucursal_id` | `NOT NULL DEFAULT 1` | sí (mig. 53) |
| `cheques` | `sucursal_id` | `NOT NULL DEFAULT 1` | (mig. 60) |
| `gastos` | `sucursal_id` | `NOT NULL DEFAULT 1` | sí (mig. 81) |
| `depositos` | `sucursal_id` | `NOT NULL`, **sin default** | sí |
| `sync_outbox` | `sucursal_id` | `NOT NULL`, sin default | sí, pero la tabla está vacía y nada la llena |
| `movimientos_stock`, `stock_reservas` | `deposito_id` | `NOT NULL DEFAULT 1` | sí |
| `stock_depositos` | `deposito_id` | `NOT NULL` | sí |
| `usuarios` | `sucursal_ids` JSON | `NULL` significa "todas" | — |
| `sucursales` | tiene `punto_venta`, `modo_operacion` (`pool_unico`/`independiente`) y `deposito_id` | | **ninguno de los tres se usa en el código** |

**Tablas sin `sucursal_id`:**
- No hace falta, la heredan del padre: `venta_items`, `venta_pagos`, `compra_items`, `compra_pagos`, `nota_envio_items`, `devolucion_items`.
- Son globales hoy, y es la decisión a tomar: `productos` (precio y `stock_actual`), `listas_precio`, `reglas_precio`, `escalas_precio`, `clientes`, `proveedores`, `cuenta_corriente_movimientos`, `cc_asignaciones`, `devoluciones`, `notas_envio`, `mp_pagos`.
- Son de infraestructura o auditoría: `configuracion` (una sola fila, con el punto de venta ARCA), `licencia_estado` (una sola fila, un token), `afip_tokens`, `log_acciones`, `sesiones`.

La sucursal 1 y el depósito 1 están garantizados: los siembra `schema_limpio.sql` en instalaciones nuevas y la migración 44 en las existentes. Así que el principio de "sucursal por defecto con id fijo" ya se cumple.

## 2. Lugares que asumen una sola sucursal o caja

**INSERT que no pasan `sucursal_id` y se quedan siempre en 1**, aunque la caja sea de otra sucursal:
- `api/controllers/CajaTurnosController.php:285`: abrir turno. `:328`: cierre.
- `api/controllers/CajaMovimientosController.php:44`
- `api/controllers/ComprasController.php:429` y `:791`: retiros por compra.
- `api/controllers/CuentaCorrienteController.php:633`
- `api/controllers/MercadoPagoController.php:122` y `:217`
- `api/controllers/NotasEnvioController.php:149`
- `api/controllers/VentasController.php:544`: retiro por nota de crédito.
- Solo `GastosController` lo hace bien.
- `api/controllers/CajasController.php:28`: **una caja nueva siempre queda en la sucursal 1**, y no hay forma de asignarle otra.

**Valores de respaldo fijos en 1:** `$sucursal_id = 1` y `$deposito_id = 1` en Ventas (crear y unificar), Compras, Cheques (si el body no la manda, usa 1), Reservas, ajustes de Stock y Devoluciones. Las ventas y compras sí derivan bien la sucursal desde la caja: ese patrón ya existe, pero no está centralizado.

**El filtro por sucursal es opcional (`?sucursal_id=`) y nunca obligatorio:** listado de Ventas, Compras, Caja movimientos, Turnos, Gastos y reporte de Vendedores.
- El **Dashboard** solo filtra por `caja_id`.
- **Reportes, Rentabilidad e IVA** no tienen filtro de sucursal.
- `Auth::sucursalPermitida()` se usa en un solo lugar: al abrir turno (`CajaTurnosController.php:272`). Un usuario con `sucursal_ids=[2]` puede leer cualquier otra sucursal desde la API.

**Otros:**
- `SucursalesController::crear()` no llena `sucursales.deposito_id`.
- `ProductosController` (stock inicial, línea 286) no escribe en `stock_depositos`, así que los dos registros de stock se desfasan.
- El selector de sucursal del menú aparece cuando `sucursales.length > 1` (`app/src/routes/(app)/+layout.svelte:461`). Hoy eso funciona como un flag implícito, y eso es justamente lo que le mostraría la UI nueva a un cliente simple que agregue una sucursal.

## 3. Estado de cada área

- **Stock.** El stock real es `productos.stock_actual`, global: contra él se valida al vender y se calcula el disponible con reservas. `stock_depositos` se mantiene en paralelo, en el depósito principal de la sucursal de la caja, pero nadie lo usa para decidir nada. En los hechos el stock es **compartido**. `modo_operacion` estaba pensado para elegir esto, pero no tiene código detrás. Separar el stock por sucursal implica cambiar cuál de los dos es el real, y eso es un cambio grande.
- **Numeración interna.** Es `LPAD(ventas.id)`, global y compartida entre sucursales. Con un único servidor no hay problema; con varias bases, los ids chocarían.
- **Punto de venta ARCA (WSFE/CAE).** Sale de `configuracion.punto_venta`, que es global (`AfipWs.php:97`, `AfipQr`, `ReciboGenerador`). `sucursales.punto_venta` existe pero no se usa. El certificado es uno solo por CUIT, y está bien. El lock de facturación es un único archivo: serializa todo, que es correcto aunque sea más lento. Cada venta guarda su `punto_venta`, así que el libro de IVA ya distingue puntos de venta. **Para confirmar con el contador:** un local físico nuevo normalmente necesita su propio punto de venta con su domicilio, y hoy el PDF imprime el domicilio de `configuracion`.
- **Listas de precios, reglas y escalas.** Todo global.
- **Clientes y cuenta corriente.** Globales: `cuenta_corriente_movimientos` no tiene sucursal. Hoy son compartidos en los hechos.
- **Cajas y cierres.** Que el cierre sea por caja ya está resuelto. El problema es el de la sección 2: turnos, cierres y movimientos quedan en la sucursal 1 aunque la caja sea de otra. Hoy no se nota porque todo es 1; se vuelve un bug real cuando exista una caja en la sucursal 2. Los filtros de turnos hacen JOIN por `c.sucursal_id`, que es correcto, pero la columna propia de `caja_movimientos` queda mal.
- **Usuarios, roles y permisos.** `rol` solo puede ser `admin` o `user`; no hay superadmin. Los permisos son un JSON **por usuario**, no por rol (`Auth::PERMISOS`, con `cajas_todas` ya incluido). `sucursal_ids` por usuario ya tiene pantalla en Configuración. Un "panel de permisos por rol" requiere crear una tabla de roles: es un cambio de modelo, no de pantalla.
- **Bitácora.** `log_acciones` no guarda sucursal.
- **Reportes y dashboard.** Ver sección 2. Los gastos en el dashboard se filtran por caja.
- **Recibos y PDF.** El encabezado (razón social y domicilio) sale de `configuracion`. La numeración del recibo usa el punto de venta global.
- **Backups.** El completo y el automático copian toda la base, lo que es correcto si hay un único servidor. El **liviano** excluye `sucursales` y `depositos` pero incluye cajas y ventas con `sucursal_id`: restaurarlo en una base con otras sucursales puede fallar por FK.
- **Instalador y wizard.**
  - Desde el 13/08 el wizard actualiza `PUT /sucursales/1` con los datos del negocio.
  - **Antes de esa fecha hacía `POST /sucursales`**, así que hay instalaciones reales con dos sucursales ("Principal" y la del nombre del negocio). Fue el caso que se borró en la segunda PC el 14/08. En esas instalaciones el selector ya aparece hoy.
  - Además, `SucursalesController::eliminar()` deja **borrar la sucursal 1** si hay otra y la 1 no tiene historial. Si pasa, todos los `DEFAULT 1` con FK empiezan a fallar al insertar.
- **`logos-config.json`.** Contiene `{role, serverPort, dbPort, serverIp}`.
  - Lo escriben **completo, pisando el archivo**, `setup-server.ps1` y el hook NSIS del rol Cliente, en cada instalación interactiva. Las actualizaciones silenciosas no lo tocan, pero una reinstalación manual borra cualquier flag agregado.
  - Es un archivo por PC: un Cliente tiene el suyo y PHP lee el del servidor.
  - El backup completo (el que se usa para migrar de PC) **no lo incluye**.

## 4. Dónde está hoy la sucursal activa

- **Solo en el navegador:** `localStorage.logos_sesion.sucursal_id`, que en el login se deriva de la caja elegida. Se le suma un override en `sessionStorage` (`logos_sucursal_override`, en `app/src/lib/operativa.ts`).
- **El servidor no la conoce.** La tabla `sesiones` no guarda ni sucursal ni caja, y la sucursal se deriva en cada request desde el `caja_id` que viene en el body.
- **Dónde centralizarla:** ya existe un punto único que corre en cada request, `Auth::usuarioActual()` en `api/helpers/Auth.php`. Propuesta: crear al lado un helper `Sucursal` con estas funciones:
  - `deCaja($cajaId)` para los INSERT. Reemplaza las ~10 copias de "caja → sucursal → depósito principal".
  - `filtro()` para los SELECT.
  - `permitida($id)`.
- **Regla:** el servidor nunca debe confiar en un header de sucursal sin validarlo contra `sucursal_ids`.

## 5. Riesgos para las instalaciones actuales y cómo mitigarlos

1. **"Filtro siempre activo pero invisible" es más riesgoso que "sin filtro".** Las instalaciones con dos sucursales heredadas pueden tener filas fuera de la sucursal 1. Si en modo simple se filtra por 1, desaparecen datos. **Mitigación:** con el flag apagado, `Sucursal::filtro()` no devuelve ningún filtro. Esto corrige el principio propuesto.
2. **La sucursal 1 se puede borrar.** Bloquear `eliminar(1)` es un cambio de una línea y conviene hacerlo antes que todo lo demás.
3. **Datos heredados desconocidos.** Antes de la Fase 1, correr un **diagnóstico de solo lectura** en instalaciones reales: cuántas sucursales hay, cajas por sucursal, y filas con `sucursal_id ≠ 1` en cada tabla. También se puede mandar en el heartbeat.
4. **Completar `sucursal_id` en turnos, cierres y movimientos** (desde la caja). Usar una migración por tabla, según la convención, y correr `check_migraciones_orden.php`. En una instalación simple el resultado es todo 1, igual que hoy.
5. **El selector depende de `length > 1`.** Hay que atarlo al flag, para que un cliente simple que cree una sucursal no vea cambiar su menú.
6. **Dónde guardar el flag.** Para este caso se contradice el patrón establecido: el estado "esta instalación es multisucursal" debería ir en `configuracion`, en la base, por tres razones:
   - viaja en el backup completo,
   - sobrevive a una reinstalación,
   - lo lee el servidor que atiende a todas las PCs.

   `logos-config.json` sirve como interruptor para que la función "esté armada pero inactiva". No sirve para guardar el estado de negocio.
7. **Regresión.** No alcanza con probar una instalación nueva (regla de `CLAUDE.md`). Hay que tomar una copia de una base real ya en uso, capturar las respuestas de los endpoints clave (dashboard, ventas, cierres, CC) antes y después, y comparar. Recordar que `tools/test_integracion.php` está desactualizada.
8. **Problema previo, fuera de alcance:** hay 19 usos de `CURDATE()` y muchos `NOW()` en SQL, y la sesión de MySQL no fija zona horaria. Esto contradice la regla de TZ explícita. Solo afecta si los nodos tienen distinta zona horaria.

## 6. Acceso remoto y app móvil

- **`remoteAccess` ya no existe.** Vivía en `electron/main.js` y se borró junto con Electron (commit `781a0d5`); no se portó a Tauri.
- **Lo que sigue existiendo:** el heartbeat manda IP y puerto de LAN al Hub (`LicenciaController::callHub`), y el rol Cliente apunta a `serverIp` en `logos-config.json`.
- **La topología B (un servidor y las sucursales como Clientes por VPN) es casi el rol Cliente actual** con una IP de Headscale en vez de una de LAN. El código está muy cerca de eso.
- **Licencia:** `licencia_estado` tiene una sola fila con un token. Con un único servidor para N sucursales hace falta guardar un token por sucursal (agregar `sucursal_id` a `licencia_estado`) o que el Hub modele "una instalación con N sucursales". Esto condiciona la decisión 4.
- **App móvil:** necesita que el filtro por sucursal se aplique **en el servidor** y que esté validado por permisos. Hoy el dashboard solo filtra por caja. Por lo tanto la móvil depende de las Fases 1, 2 y 4.

## Decisiones abiertas: qué inclina el código

1. **Topología.** El código actual favorece la B: numeración por id global, stock, CC y configuración globales, licencia única y `sync_outbox` sin nada que lo llene. La A requiere reescribir ids, sync y conflictos. **Recomendación: la B.**
2. **Stock.** Hoy es compartido en los hechos. Separarlo cambia cuál es el stock real.
3. **Clientes y CC.** Hoy son compartidos en los hechos.
4. **Licencias.** Ver sección 6.
5. **Versiones.** Con la B el problema casi desaparece, porque hay un solo servidor y una sola base. Falta confirmar si el Cliente Tauri carga la SPA desde el servidor.

## Orden de implementación propuesto

- **Fase 0.5 (riesgos de hoy):** bloquear el borrado de la sucursal 1 y armar el diagnóstico de solo lectura para instalaciones reales.
- **Fase 1 (cimientos invisibles):**
  - `configuracion.multisucursal DEFAULT 0`.
  - Helper `Sucursal` en el servidor, sin filtro con el flag apagado.
  - Los INSERT derivan la sucursal desde la caja.
  - `CajasController` acepta `sucursal_id`.
  - Completar datos con una migración por tabla.
  - Selector atado al flag.
  - Comparación antes/después sobre una base real.
- **Fase 2 (permisos):** permiso `sucursales_todas` y `sucursal_ids` aplicado en el helper. Decidir si se crea una tabla de roles o se sigue con permisos por usuario.
- **Fase 3 (configuración e instalador):** encender el flag; flujo "agregar sucursal" (renombrar la 1 y crear la nueva); punto de venta ARCA y domicilio por sucursal (probablemente obligatorio desde el primer local real); token del Hub por sucursal; opción de ventas compartidas o separadas.
- **Fase 4 (reportes):** filtro por sucursal en Dashboard, Rentabilidad, Reportes, IVA, Gastos y bitácora.
- **Fase 5 (datos compartidos):** stock por sucursal y transferencias, y precios, clientes y CC si se decide separarlos.
- **Fase 6 (conectividad):** Headscale y `serverIp` editable. Solo si se elige la topología A: sync.
