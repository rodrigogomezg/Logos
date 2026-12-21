# Multisucursal: decisiones tomadas y preguntas pendientes

Base: `docs/auditoria-multisucursal-fase0.md` (15/12/2026).
Para contestar alcanza con el número y la letra, por ejemplo "B3: a". Cuando tengo una recomendación, la marco con **(rec.)** y explico por qué en una línea.

---

## Decisiones ya tomadas (para confirmar que las entendí bien)

- **Jerarquía:** superadmin → sucursales → cajas y depósitos. Una sucursal tiene varias cajas y varios depósitos, como hoy.
- **Stock** por sucursal y por depósito.
- **Numeración interna** por sucursal.
- **Datos propios por sucursal:** nombre, dirección, datos de contacto y punto de venta ARCA si es otro. El certificado queda para discutir.
- **Listas de precios:** globales.
- **Clientes y cuentas corrientes:** globales.
- **Cajas y cierres:** sin cambios.
- **Bitácora:** guarda la sucursal.
- **Dashboard:** filtros por caja, por sucursal y total de la empresa.
- **Backups, tres modos:** empresa completa, por sucursal y liviano.
- **PDF y recibos:** encabezado de la sucursal. Si la sucursal no tiene nombre propio, se usa el de la empresa: nunca queda vacío.
- **Instalador y wizard:** contemplan multisucursal.
- **Usuarios, roles y permisos:** se definen en la sección M.

---

## A. Topología y conectividad (condiciona todo lo demás)

**A1.** ¿Cómo se conectan las sucursales?
- a) Un único servidor (una sola base) y las otras sucursales como PCs Cliente por VPN **(rec.)**. No hace falta sincronizar nada; el código ya está casi preparado para esto.
- b) Cada sucursal con su servidor y su base propios, sincronizando entre sí.
- c) Arrancar con a) y dejar b) para más adelante.

**A2.** Si se corta internet o la VPN en una sucursal remota (con A1 = a), esa sucursal no puede vender. ¿Es aceptable?
- a) Sí, se acepta.
- b) No: hace falta un modo "offline" de emergencia (vuelve a ser la opción b) de A1, mucho más compleja).
- c) Aceptable por ahora, revisarlo más adelante.

**A3.** ¿Quién arma la VPN (Headscale)?
- a) Ustedes, desde el Hub.
- b) Automática desde el instalador.
- c) Manual, por soporte, en cada alta.

**A4.** ¿La IP del servidor en una PC Cliente remota se carga a mano, o el Hub se la entrega sola? Hoy el heartbeat ya le manda al Hub la IP y el puerto de LAN.

**A5.** ¿Una sucursal remota puede tener su propia PC "servidor" de respaldo, o todas las PCs son Cliente del servidor central?

**A6.** ¿Dónde está físicamente el servidor central?
- a) En la PC de la casa central.
- b) En un VPS en la nube.

  Esto cambia los backups, la disponibilidad y la latencia.

## B. Modo multisucursal (el "flag") y compatibilidad

**B1.** ¿Dónde se guarda el estado "esta empresa es multisucursal"?
- a) En la base (`configuracion`) **(rec.)**: viaja en los backups y sobrevive a una reinstalación.
- b) En `logos-config.json`.
- c) En los dos: el archivo habilita la función y la base guarda el estado.

**B2.** ¿Quién puede activar el modo multisucursal?
- a) Solo el admin, desde Configuración.
- b) Solo el instalador.
- c) Solo ustedes (soporte), por ejemplo con una clave o desde el Hub.

**B3.** ¿Se puede **desactivar** una vez activado (volver a una sola sucursal)? Si sí, ¿qué pasa con los datos de las otras sucursales?

**B4.** Mientras el modo está apagado, ¿un admin puede igualmente crear una segunda sucursal en Configuración (como hoy), o crear una sucursal implica activar el modo?

**B5.** Algunas instalaciones reales tienen hoy **dos sucursales heredadas** ("Principal" y la del nombre del negocio, por un bug viejo del wizard). Al actualizar:
- a) Detectar el caso y unificarlas automáticamente si la segunda no tiene movimientos **(rec.)**.
- b) Dejarlas como están.
- c) Solo informarlo a soporte (por el heartbeat) y resolverlo a mano.

**B6.** ¿Confirmás que la sucursal 1 no se puede borrar nunca (solo renombrar)?

**B7.** ¿Hacen falta clientes piloto antes de liberarlo a todos? ¿Cuáles, y en qué orden?

## C. Alta de una sucursal nueva

**C1.** Pediste que al agregar una sucursal se indique "en cuál se venía trabajando y cuál es la nueva". ¿Qué tiene que pasar con la sucursal en la que se venía trabajando?
- a) Se le asigna el nombre y los datos reales de esa sucursal, y todo el historial actual queda en ella.
- b) Además, se puede elegir qué cajas y depósitos existentes pasan a la nueva.

**C2.** ¿Se pueden **mover** cajas o depósitos de una sucursal a otra después de creados? Si una caja tiene historial, ¿ese historial se mueve con ella o queda en la sucursal original? **(rec.: se puede mover solo si no tiene movimientos.)**

**C3.** Al crear la sucursal, ¿se crean solos una caja y un depósito principal (hoy se crea solo el depósito), o se cargan a mano?

**C4.** ¿El alta de sucursal en Logos da de alta automáticamente la sucursal y su token en el Hub, o primero se crea en el Hub y después se vincula en Logos?

**C5.** ¿Hay un máximo de sucursales por licencia o por plan?

**C6.** ¿Una sucursal se puede **desactivar** (cierra el local)? ¿Qué pasa con su stock, sus cajas abiertas y sus usuarios?

**C7.** ¿Hay "depósitos sin sucursal", por ejemplo un depósito central de la empresa que abastece a todas? ¿O todo depósito pertenece a una sucursal (como hoy)?

## D. Datos de la sucursal y encabezados

**D1.** ¿Qué datos puede tener propios una sucursal? Marcá los que correspondan:
- nombre de fantasía
- razón social
- CUIT
- condición de IVA
- domicilio
- teléfono
- email
- IIBB
- web
- logo
- color de tema
- leyenda o pie de comprobante

**D2.** ¿Puede una sucursal tener **otra razón social u otro CUIT**, es decir, otra empresa? Si sí, cambia mucho: certificado, libro de IVA y licencia son por CUIT.
- a) No, siempre el mismo CUIT **(rec. para esta versión)**.
- b) Sí.

**D3.** El fallback que pediste ("si la sucursal no tiene dato propio, usa el de la empresa"), ¿aplica **campo por campo** (por ejemplo: nombre de la empresa con domicilio de la sucursal) o todo el bloque junto?

**D4.** ¿Logo por sucursal, o un único logo de la empresa?

**D5.** ¿El título de la ventana y el menú muestran el nombre de la sucursal activa, el de la empresa, o los dos?

## E. Numeración interna

**E1.** Formato del número interno por sucursal:
- a) Prefijo de sucursal y correlativo, por ejemplo `0002-00000123` **(rec.)**.
- b) Correlativo propio sin prefijo, que se repite entre sucursales.
- c) Otro.

**E2.** ¿Qué tipos de comprobante numeran por sucursal? Hoy remito, presupuesto, factura interna, nota de envío y recibo usan el id global.

**E3.** Para las instalaciones existentes (una sola sucursal), ¿el número que ve el cliente **no puede cambiar** (ni el formato ni la secuencia)? **(rec.: exactamente igual hasta activar el modo multisucursal.)**

**E4.** Al activar el modo multisucursal en un cliente existente, ¿la sucursal original sigue su secuencia actual y la nueva arranca en 1?

**E5.** ¿Las compras y las órdenes de pedido también numeran por sucursal?

## F. ARCA: punto de venta y certificado

**F1.** ¿Cada sucursal tiene **siempre** su propio punto de venta, o puede compartir el de otra (por ejemplo, depósito o showroom sin facturación propia)?

**F2.** **Certificado.** Para el mismo CUIT, ARCA permite usar **un solo certificado para todos los puntos de venta** (los puntos de venta se habilitan por CUIT, no por certificado). ¿Querés igualmente un certificado por sucursal?
- a) Uno solo por CUIT **(rec.)**: menos trámites y menos vencimientos.
- b) Opcional por sucursal.
- c) Obligatorio por sucursal.

  Si D2 = b (otro CUIT), sí hace falta un certificado por CUIT.

**F3.** ¿Entorno (homologación o producción) por sucursal o global?

**F4.** El domicilio impreso en la factura, ¿es el del punto de venta (sucursal)? Hay que confirmarlo con el contador: ARCA asocia un domicilio a cada punto de venta.

**F5.** ¿Qué tipos de comprobante (A, B, C, NC) se habilitan por sucursal o globalmente? Hoy `tipos_habilitados` es global.

**F6.** Una NC sobre una factura de otra sucursal, ¿se emite con el punto de venta de la factura original o con el de la sucursal que la emite?

**F7.** Libro de IVA y exportaciones: ¿por sucursal, consolidado, o con los dos filtros?

**F8.** Si una sucursal tiene el punto de venta mal configurado o vacío, ¿solo esa sucursal no puede facturar (las otras siguen), o se bloquea todo?

## G. Stock por sucursal y depósito

**G1.** Al vender en una caja, ¿de qué depósito se descuenta?
- a) Del depósito principal de la sucursal (como hoy).
- b) De un depósito asignado a cada caja.
- c) El vendedor elige en el POS.

**G2.** ¿Se puede vender algo que no hay en mi sucursal pero sí en otra? ¿Se muestra el stock de las otras sucursales en el POS (solo para consultar)?

**G3.** `ventas_sin_stock` (vender en negativo): ¿se configura por sucursal o globalmente?

**G4.** **Migración del stock actual.** Hoy el stock real es un número global por producto. Al pasar a stock por depósito:
- a) Todo el stock actual va al depósito principal de la sucursal 1 **(rec.)**.
- b) Se usa `stock_depositos`, que puede estar desfasado.

  Para las instalaciones simples el número no debe cambiar.

**G5.** ¿`productos.stock_actual` sigue existiendo como **total de la empresa** (suma de depósitos) o se elimina? **(rec.: queda como total calculado, para no romper pantallas ni reportes existentes.)**

**G6.** **Transferencias entre depósitos o sucursales:**
- ¿Llevan remito o comprobante de traslado?
- ¿Tienen estado "en tránsito" (sale de A y entra en B al confirmar la recepción) o son instantáneas?
- ¿Quién puede hacerlas?

**G7.** ¿Stock mínimo por sucursal o depósito, o uno global?

**G8.** Ajustes manuales, inventario y stock inicial: ¿siempre se elige el depósito?

**G9.** Compras: ¿se elige el depósito de destino en cada compra (hoy ya existe `deposito_id` opcional)? ¿Una compra puede repartirse entre varios depósitos?

**G10.** Devoluciones y notas de crédito con reingreso de stock: ¿el stock vuelve al depósito original de la venta o al de la sucursal donde se hace la devolución?

**G11.** Reservas de stock del carrito: ¿por depósito?

**G12.** ¿El costo del producto es global o por sucursal? **(rec.: global, igual que el precio.)**

**G13.** Publicación web (`publicado_web`): ¿qué stock se publica? ¿El total o el de una sucursal?

**G14.** ¿El importador de productos carga stock? Si sí, ¿en qué depósito?

## H. Precios

**H1.** Confirmado que son globales. ¿Hace falta prever para más adelante un **ajuste por sucursal** (por ejemplo, +5% en un local)? Lo pregunto solo para no cerrar la puerta en el modelo.

**H2.** ¿Escalas, reglas de precio y descuentos también globales?

## I. Clientes y cuentas corrientes (globales)

**I1.** Un cobro de CC hecho en la sucursal B por una deuda generada en la sucursal A: el dinero entra en la caja de B. ¿Está bien?

**I2.** ¿El estado de cuenta muestra en qué sucursal se generó cada movimiento? (Implica agregar `sucursal_id` a los movimientos de CC sin dejar de ser global.)

**I3.** ¿Límite de crédito o plazo de pago por cliente globales?

**I4.** ¿Los proveedores y su cuenta corriente también son globales?

**I5.** Vendedores y comisiones: ¿los vendedores son globales o pertenecen a una sucursal?

## J. Ventas: compartidas o separadas

Pediste que el admin configure si las sucursales ven las mismas ventas o solo las suyas.

**J1.** "Ver" exactamente qué:
- a) Solo el listado.
- b) También el detalle y la reimpresión.
- c) También editar, anular y emitir NC sobre ventas de otra sucursal.

**J2.** ¿Esta opción es una sola para toda la empresa, o se configura por usuario o rol? (Con permisos por usuario quizás ya alcanza y la opción global sobra.)

**J3.** ¿Aplica igual a compras, gastos, presupuestos y notas de envío?

**J4.** "Copiar al POS" o confirmar un presupuesto de otra sucursal: ¿se convierte en una venta de mi sucursal?

**J5.** Unificar remitos (CC): ¿solo de la misma sucursal o de cualquiera?

## K. Cajas, turnos y movimientos

**K1.** Confirmado que no cambia. Una sola pregunta: ¿una caja puede vender stock de un depósito de **otra** sucursal? (Ver G1.)

**K2.** Un usuario habilitado en varias sucursales, ¿puede tener turnos abiertos en dos sucursales a la vez?

**K3.** Los gastos "de afuera" (no salen de caja): ¿a qué sucursal se imputan?
- a) Se elige al cargarlos.
- b) Siempre a la empresa (sin sucursal).

  Esto afecta la ganancia neta por sucursal.

## L. Login y sucursal activa

**L1.** Al iniciar sesión:
- a) Se elige caja y la sucursal se deduce (como hoy).
- b) Primero la sucursal y después la caja.
- c) La PC queda "fijada" a una sucursal (configuración por equipo) y solo se elige la caja.

**L2.** ¿Una PC puede quedar fijada a una sucursal para que nadie venda por error desde la sucursal equivocada? **(rec.: sí, para las PCs Cliente.)**

**L3.** El superadmin o admin "parado" en la vista "todas las sucursales", ¿puede vender? ¿Desde qué caja?

**L4.** Cambiar de sucursal en el menú, ¿requiere confirmación o cerrar la venta en curso?

## M. Usuarios, roles y permisos

**M1.** Niveles de usuario:
- a) Superadmin (toda la empresa), admin de sucursal y usuario **(rec.)**.
- b) Solo admin y usuario, con alcance por sucursal.
- c) Otro.

**M2.** ¿Qué puede hacer un admin de sucursal que no puede un usuario? ¿Puede crear usuarios de su propia sucursal?

**M3.** ¿Permisos **por rol** (roles configurables, como "Cajero" o "Encargado") o **por usuario** como hoy? Si es por rol, ¿un usuario puede tener excepciones individuales?

**M4.** ¿Un usuario puede pertenecer a varias sucursales? ¿Con el mismo rol en todas o uno distinto por sucursal?

**M5.** Ver "todas las sucursales" en el dashboard y los reportes: ¿es un permiso tildable o exclusivo del superadmin?

**M6.** Los admins actuales de instalaciones existentes, ¿pasan automáticamente a superadmin? **(rec.: sí, para que no pierdan acceso a nada.)**

**M7.** Clave de autorización (`clave_autorizacion_hash`, la de anular sin permiso): ¿global o por sucursal?

## N. Bitácora

**N1.** ¿El filtro de bitácora por sucursal sigue la misma regla de alcance que el dashboard?

**N2.** Las acciones globales (cambiar un precio o un cliente), ¿a qué sucursal se registran?
- a) A la sucursal del usuario que la hizo **(rec.)**.
- b) Sin sucursal.

## O. Dashboard y reportes

**O1.** Vista "todas": ¿totales consolidados, desglose por sucursal (una columna o barra por sucursal), o las dos?

**O2.** ¿Qué reportes llevan filtro por sucursal? Marcá los que correspondan:
- dashboard
- rentabilidad
- ganancia neta
- libro de IVA
- reportes ejecutivos
- vendedores y comisiones
- stock y valorizado
- cuenta corriente
- cheques
- gastos
- compras

**O3.** ¿Ranking o comparativo entre sucursales (cuál vende más o tiene más margen)?

**O4.** Gastos de la empresa sin sucursal (ver K3): en la vista de una sucursal, ¿no se restan, se prorratean o se muestran aparte?

**O5.** ¿Hace falta exportar a Excel con la columna de sucursal?

## P. Backups (tres modos)

**P1.** **Backup por sucursal:** ¿para qué se usa? ¿Para restaurar solo esa sucursal sin tocar las demás, o como archivo / entrega de datos de esa sucursal?

**P2.** Un backup por sucursal, ¿qué incluye de los datos globales (productos, precios, clientes, CC)? ¿Todo, nada, o solo lo que la sucursal usó?

**P3.** **Restaurar** un backup por sucursal: reemplazar solo las filas de una sucursal en una base compartida es delicado (ids compartidos, stock, CC global). ¿Lo necesitás de verdad, o alcanza con generarlo y consultarlo? **(rec.: en la primera versión, generar sí; restaurar por sucursal no.)**

**P4.** El backup automático de ~20 h: ¿sigue siendo de la empresa completa? **(rec.: sí.)**

**P5.** El backup liviano: ¿de toda la empresa o con opción de una sucursal?

**P6.** ¿Quién puede generar o restaurar cada modo (superadmin, admin de sucursal)?

**P7.** ¿El "súper backup" para migrar de PC sigue igual (empresa completa)?

**P8.** Con servidor central (A1 = a), ¿se suma una copia automática fuera del servidor (Hub o nube)? Hoy está la carpeta secundaria.

## Q. PDF, recibos, mail, WhatsApp, Mercado Pago

**Q1.** Recibos de CC: ¿numeración por sucursal (ver E2) y encabezado de la sucursal donde se cobró?

**Q2.** Mail: ¿un único SMTP de la empresa, o un remitente por sucursal?

**Q3.** WhatsApp: ¿un único número o uno por sucursal?

**Q4.** Mercado Pago: ¿una única cuenta o una por sucursal? (Hoy el token es global.)

**Q5.** Impresora y carpeta de comprobantes: hoy son globales en `configuracion`. ¿Pasan a ser por PC o por sucursal? **(rec.: por PC.)**

**Q6.** Terminales posnet: ¿por sucursal?

## R. Instalador y wizard

**R1.** ¿En qué paso se define si es multisucursal?
- a) En el instalador (NSIS).
- b) En el wizard web, como un paso más **(rec.)**: es fácil de cambiar sin reinstalar y queda en la base.
- c) En ninguno: siempre arranca simple y se activa desde Configuración.

**R2.** Wizard en modo multisucursal: ¿carga la empresa y la primera sucursal, con la opción de agregar más ahí mismo, o las demás se agregan después desde Configuración?

**R3.** Instalar una **PC Cliente en una sucursal remota:** ¿el instalador o el primer arranque pregunta a qué sucursal pertenece esa PC (ver L2)?

**R4.** Restaurar el "súper backup" desde el wizard en una empresa multisucursal: ¿algo cambia (por ejemplo, elegir qué sucursal es esta PC)?

**R5.** ¿El token de licencia se pide en el wizard una vez por empresa o una vez por sucursal?

## S. Licencias y Hub

**S1.** ¿Cómo se cobra? ¿Por sucursal, por caja, o un plan con N sucursales?

**S2.** Si una sucursal queda bloqueada por mora, ¿se bloquea solo la facturación de **esa** sucursal (y las demás siguen), o toda la empresa?

**S3.** ¿Un token por sucursal (como modela hoy el Hub) con un único servidor que manda un heartbeat por cada sucursal? ¿O un token de empresa que informa la cantidad de sucursales activas?

**S4.** ¿El Hub tiene que poder crear o desactivar sucursales en remoto, o solo informar el estado?

**S5.** ¿El Hub necesita recibir métricas por sucursal (para la app móvil o para facturar)?

## T. Integraciones y otros módulos

**T1.** Notas de envío y envíos a domicilio: ¿por sucursal?

**T2.** Cheques: ¿cartera global o por sucursal? (Hoy tienen `sucursal_id` pero no se usa.)

**T3.** Importador (productos, clientes, proveedores): ¿solo el superadmin?

**T4.** Tour o demo: ¿hace falta adaptarlo?

## U. App móvil

**U1.** ¿Qué muestra la primera versión? ¿Solo el dashboard (ventas, ganancia y caja por sucursal) o también stock y alertas?

**U2.** ¿Se conecta al servidor del cliente por VPN o pasa por el Hub (el servidor sube resúmenes al Hub)? **(rec.: por el Hub; un celular en la VPN de cada cliente es frágil.)**

**U3.** ¿Quién puede usarla? ¿Solo el superadmin o también los admins de sucursal (viendo su sucursal)?

## V. Transición, pruebas y orden

**V1.** ¿Puedo pedirte una copia de una base real de un cliente (anonimizada si hace falta) para la prueba de regresión antes/después?

**V2.** ¿Se libera todo junto o por fases publicadas (cada fase en una versión que los clientes simples reciben sin notar nada)? **(rec.: por fases, con la Fase 0.5 primero.)**

**V3.** ¿Hay un cliente concreto esperando multisucursal y una fecha objetivo? Esto define qué fases son mínimas para él.

**V4.** ¿La Fase 0.5 (bloquear el borrado de la sucursal 1 y el diagnóstico de las instalaciones reales) puede salir ya, independiente del resto?

---

## Respuestas de Rodrigo (15/12/2026)

- **A1:** pide recomendación (velocidad y estabilidad). Quiere que una sucursal sin internet **pueda seguir vendiendo**. **A3:** VPN manual por soporte. **A4:** IP del servidor cargada a mano. **A5:** sí, un servidor propio por sucursal le parece más seguro. **A6:** PC o VPS, lo que convenga.
- **B1:** en `configuracion`. **B2:** solo soporte. **B3:** se puede desactivar; obliga a descargar un backup. Idea a futuro: agregar una sucursal desde un backup de sucursal. **B4:** crear una sucursal implica activar el modo. **B5:** ignorar las sucursales heredadas (hay un solo cliente real, con una sucursal y una caja). **B6:** siempre tiene que quedar al menos una sucursal; si se borra la 1, otra pasa a ser la principal (con backup previo). **B7:** no se entendió.
- **C1:** a. **C2:** no. **C3:** sí, una caja y un depósito automáticos. **C4:** primero en el Hub (tiene cargo extra). **C5:** sin máximo. **C6:** se puede desactivar: se borra todo y queda en el backup. **C7:** sí, agregar un depósito central.
- **D1:** todos. **D2:** no, siempre el mismo CUIT. **D3:** campo por campo; lo que esté vacío toma el valor principal. **D4:** un único logo. **D5:** mostrar la sucursal activa.
- **E1:** a. **E2:** cada sucursal numera todos sus comprobantes. **E3:** las instalaciones de una sola sucursal siguen igual. **E4:** sí. **E5:** sí.
- **F1:** configurable (punto de venta compartido o propio). **F2:** uno solo por CUIT. **F3:** no se entendió. **F4:** sí, el domicilio del punto de venta. **F5:** global. **F6:** la NC solo desde la misma caja que emitió la factura. **F7:** filtros general y por sucursal. **F8:** solo esa sucursal.
- **G1:** cada caja tiene un depósito asignado y el vendedor puede cambiarlo. **G2:** sí. **G3:** por sucursal. **G4/G5:** número global y desglose por depósito (indicando la sucursal del depósito) en la solapa de stock. **G6:** transferencias inmediatas, simples. **G7:** global. **G8:** siempre se elige el depósito. **G9:** se elige el depósito y la compra se puede repartir. **G10:** la sucursal donde se hace la devolución. **G11:** no se entendió. **G12:** global. **G13:** total. **G14:** se elige el depósito en la importación.
- **H1:** sí, recargo puntual por sucursal. **H2:** todo global.
- **I1:** el cobro es de la sucursal que lo recibe. **I2:** sí, mostrar la sucursal de cada movimiento. **I3:** global. **I4:** global. **I5:** los vendedores pertenecen a una sucursal.
- **J1:** todo lo que ya permiten los permisos actuales. El admin elige entre "cada sucursal con exclusividad sobre sus operaciones" o "la empresa como un todo". **J2:** con permisos por usuario. **J3:** misma lógica para todo. **J4:** sí. **J5:** de cualquiera.
- **K1:** sí. **K2:** no, un turno por sucursal. **K3:** se elige al cargarlos.
- **L1:** la PC queda fija a una sucursal por defecto; el admin puede cambiarla o darle libertad de moverse. **L2:** sí. **L3:** sí, eligiendo la caja. **L4:** pide confirmación y cierra la venta en curso.
- **M1:** "opcional" (a aclarar). **M2:** el admin de sucursal crea usuarios y tiene libertad total en su sucursal, pero no ve las otras. **M3:** por usuario. **M4:** sí, con roles distintos por sucursal. **M5:** exclusivo del superadmin. **M6:** sí. **M7:** global.
- **N1:** sí. **N2:** a la sucursal original.
- **O1:** repensar el dashboard: todas las estadísticas filtrables por empresa, sucursal y caja. **O3:** sí, de baja prioridad. **O4:** los gastos siempre tienen sucursal. **O5:** sí.
- **P1:** sacar todas las operaciones de una sucursal. **P2:** movimientos, CC y stock (los precios van siempre). **P3:** no se restaura por sucursal. **P4:** sí. **P5:** con opción completo o por sucursal. **P6:** superadmin. **P7:** sí. **P8:** no se entendió.
- **Q1:** sí. **Q2-Q4:** el superadmin elige si mail, WhatsApp y Mercado Pago se comparten o son por sucursal. **Q5:** por PC. **Q6:** por sucursal.
- **R1:** pide recomendación. **R2:** sí. **R3:** sí. **R4:** no se entendió. **R5:** un token por sucursal.
- **S1:** precio manual en el Hub. **S2:** se bloquea toda la empresa. **S3:** pide recomendación. **S4:** el Hub crea y desactiva sucursales. **S5:** sí.
- **T1:** por sucursal. **T2:** cartera global. **T3:** el admin también puede importar. **T4:** no.
- **U:** la app móvil queda fuera por ahora.
- **V:** hay un cliente esperando; plazo de aproximadamente un mes.

## Decisiones finales (15/12/2026, tercera ronda)

- **A1: opción 1**, servidor central con las sucursales por VPN. Vender sin internet queda para una etapa posterior; el modelo de datos se diseña para poder sumarlo después.
- **Recomendaciones aceptadas:**
  - Modo multisucursal activado por el Hub (el wizard lo detecta por el token).
  - Un token por sucursal, con un heartbeat por sucursal.
  - Reservas por depósito.
  - Entorno ARCA global.
  - El restore del súper backup pregunta a qué sucursal pertenece la PC.
- **Sucursal desactivada:** queda inactiva. No puede operar: el POS muestra un error y no se puede abrir caja. Sus operaciones siguen visibles. No se borran datos.
- **Agregar una sucursal desde un backup:** fuera de alcance.
- **Nota de crédito:** se puede emitir desde cualquier caja (como hoy).
- **Depósito central:** lo ven y lo usan todas las sucursales.
- **H1:** recargo como porcentaje sobre el precio de lista.
- **M1:** los tres niveles (superadmin, admin de sucursal, usuario) existen siempre, y todo usuario tiene que ser uno de los tres.
- **J:** el estado de cuenta de un cliente muestra movimientos de todas las sucursales, aun en modo exclusividad.
- **G3 (sin respuesta, decisión técnica):** el control de stock se hace contra el depósito desde el que se vende.
- **Cliente piloto:** 3 sucursales con una caja cada una. No usa Logos (instalación nueva). Salida el **01/01/2027**. Vender sin internet no es imprescindible.
