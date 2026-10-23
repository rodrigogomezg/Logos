<script lang="ts">
	import { onMount } from 'svelte';
	import { api } from '$lib/api';
	import { leerSesion, puede } from '$lib/session';
	import { toast_ } from '$lib/toast';
	import { confirmar } from '$lib/confirm';
	import { cajaOperativaId, sucursalActivaId } from '$lib/operativa';
	import { fmtFecha } from '$lib/fecha';

	type Gasto = {
		id: number;
		fecha: string;
		categoria_id: number;
		categoria: string;
		descripcion: string;
		proveedor: string | null;
		monto: number;
		origen: 'caja' | 'afuera';
		medio_pago: 'efectivo' | 'transferencia' | 'tarjeta';
		caja_id: number | null;
		caja_nombre: string | null;
		estado: 'activo' | 'anulado';
		usuario_nombre: string | null;
		sucursal_id: number;
	};
	type Categoria = { id: number; nombre: string; activo: boolean };
	type Resumen = {
		total: number;
		cantidad: number;
		por_categoria: { categoria: string; cantidad: number; total: number }[];
		por_origen: { caja: number; afuera: number };
	};

	const MEDIOS: Record<string, string> = { efectivo: 'Efectivo', transferencia: 'Transferencia', tarjeta: 'Tarjeta' };
	const tienePermiso = puede('gastos');
	const sesion = leerSesion();
	const veTodasLasCajas = puede('cajas_todas');

	function fmt(n: number | null | undefined): string {
		return '$' + Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
	}
	function fmtDate(d: Date): string {
		return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
	}
	const hoyStr = () => fmtDate(new Date());

	// ── Período ─────────────────────────────────────────────────────
	// Por defecto "Este mes": los gastos (luz, alquiler, internet) se miran por mes.
	// "Mes anterior" existe a propósito: es lo que se consulta al cerrar el mes.
	type Periodo = 'hoy' | 'semana' | 'mes' | 'mes_anterior' | 'anio' | 'manual';
	let periodo = $state<Periodo>('mes');
	let desde = $state('');
	let hasta = $state('');

	function rangoDe(p: Exclude<Periodo, 'manual'>): [string, string] {
		const ahora = new Date();
		const y = ahora.getFullYear();
		const m = ahora.getMonth();
		if (p === 'hoy') return [fmtDate(ahora), fmtDate(ahora)];
		if (p === 'semana') {
			const r = new Date(ahora);
			const dia = r.getDay();
			r.setDate(r.getDate() - (dia === 0 ? 6 : dia - 1));
			return [fmtDate(r), fmtDate(ahora)];
		}
		if (p === 'mes') return [fmtDate(new Date(y, m, 1)), fmtDate(ahora)];
		if (p === 'mes_anterior') return [fmtDate(new Date(y, m - 1, 1)), fmtDate(new Date(y, m, 0))];
		return [fmtDate(new Date(y, 0, 1)), fmtDate(ahora)];
	}
	function onPeriodo() {
		if (periodo !== 'manual') [desde, hasta] = rangoDe(periodo);
		cargar();
	}
	function onFechaManual() {
		periodo = 'manual';
		cargar();
	}

	// ── Filtros ─────────────────────────────────────────────────────
	let categoriaFiltro = $state('');
	let origenFiltro = $state('');
	let q = $state('');
	let mostrarAnulados = $state(false);
	let sucursalFiltro = $state('');
	let sucursales = $state<{ id: number; nombre: string }[]>([]);

	// ── Datos ───────────────────────────────────────────────────────
	let gastos = $state<Gasto[]>([]);
	let resumen = $state<Resumen | null>(null);
	let categorias = $state<Categoria[]>([]);
	let cargando = $state(true);

	function paramsFiltros(): URLSearchParams {
		const p = new URLSearchParams();
		if (desde) p.set('desde', desde);
		if (hasta) p.set('hasta', hasta);
		if (categoriaFiltro) p.set('categoria_id', categoriaFiltro);
		if (origenFiltro) p.set('origen', origenFiltro);
		if (q.trim()) p.set('q', q.trim());
		if (sucursalFiltro) p.set('sucursal_id', sucursalFiltro);
		if (mostrarAnulados) p.set('mostrar_anulados', '1');
		return p;
	}

	async function cargar() {
		cargando = true;
		const p = paramsFiltros();
		try {
			const [rl, rr] = await Promise.all([api(`/gastos?${p}`), api(`/gastos/resumen?${p}`)]);
			const dl = await rl.json();
			const dr = await rr.json();
			if (!rl.ok) throw new Error(dl.error || 'Error al cargar los gastos');
			if (!rr.ok) throw new Error(dr.error || 'Error al cargar el resumen');
			gastos = dl;
			resumen = dr;
		} catch (e) {
			toast_(e instanceof Error ? e.message : 'Error de conexión', 'err');
			gastos = [];
			resumen = null;
		} finally {
			cargando = false;
		}
	}

	async function cargarCategorias() {
		const r = await api('/gastos/categorias?todas=1');
		if (r.ok) categorias = await r.json();
	}
	const categoriasActivas = $derived(categorias.filter((c) => c.activo));

	async function initSucursales() {
		if (sesion?.rol === 'admin') {
			const r = await api('/sucursales');
			if (r.ok) sucursales = await r.json();
		} else {
			sucursales = sesion?.sucursales ?? [];
		}
	}

	// ── Modal: registrar gasto ──────────────────────────────────────
	let modalGasto = $state(false);
	let gFecha = $state('');
	let gCategoria = $state('');
	let gDescripcion = $state('');
	let gProveedor = $state('');
	let gMonto = $state('');
	let gOrigen = $state<'caja' | 'afuera'>('caja');
	let gMedio = $state('efectivo');
	let gCajaId = $state<number | null>(null);
	let cajas = $state<{ id: number; nombre: string }[]>([]);
	let hayTurno = $state(true);
	let guardando = $state(false);

	const cajaNombre = $derived(
		cajas.find((c) => c.id === gCajaId)?.nombre ?? (gCajaId === sesion?.caja_id ? sesion?.caja_nombre : '') ?? ''
	);

	async function verificarTurno() {
		if (gOrigen !== 'caja' || !gCajaId) {
			hayTurno = true;
			return;
		}
		try {
			const r = await api(`/caja-turnos/actual?caja_id=${gCajaId}`);
			const d = await r.json();
			hayTurno = !d.no_aplica && !!d.turno;
		} catch {
			hayTurno = true; // sin dato: que decida el backend al guardar
		}
	}

	async function abrirModal(base?: Gasto) {
		gFecha = hoyStr();
		gCategoria = base ? String(base.categoria_id) : '';
		gDescripcion = base?.descripcion ?? '';
		gProveedor = base?.proveedor ?? '';
		gMonto = base ? String(base.monto) : '';
		gOrigen = base?.origen ?? 'caja';
		gMedio = base?.medio_pago ?? 'efectivo';
		gCajaId = base?.caja_id ?? cajaOperativaId() ?? sesion?.caja_id ?? null;
		await cargarCategorias();
		// Una categoría desactivada después de cargar el gasto original no se puede repetir.
		if (gCategoria && !categoriasActivas.some((c) => String(c.id) === gCategoria)) gCategoria = '';
		if (veTodasLasCajas && !cajas.length) {
			const r = await api('/cajas');
			if (r.ok) cajas = await r.json();
		}
		modalGasto = true;
		verificarTurno();
	}

	async function guardarGasto() {
		const monto = parseFloat(gMonto);
		if (!gCategoria) return toast_('Elegí una categoría', 'err');
		if (!gDescripcion.trim()) return toast_('Escribí una descripción', 'err');
		if (!monto || monto <= 0) return toast_('Ingresá un monto válido', 'err');
		if (gOrigen === 'caja' && !gCajaId) return toast_('Elegí la caja de donde salió el dinero', 'err');

		guardando = true;
		try {
			const r = await api('/gastos', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({
					fecha: gFecha || hoyStr(),
					categoria_id: Number(gCategoria),
					descripcion: gDescripcion.trim(),
					proveedor: gProveedor.trim() || null,
					monto,
					origen: gOrigen,
					medio_pago: gMedio,
					caja_id: gOrigen === 'caja' ? gCajaId : null,
					sucursal_id: sucursalActivaId()
				})
			});
			const d = await r.json();
			if (!r.ok) {
				toast_(d.error || 'No se pudo registrar el gasto', 'err');
				return;
			}
			toast_(gOrigen === 'caja' ? 'Gasto registrado y descontado de la caja' : 'Gasto registrado', 'ok');
			modalGasto = false;
			cargar();
		} catch {
			toast_('Error de conexión', 'err');
		} finally {
			guardando = false;
		}
	}

	async function anular(g: Gasto) {
		const detalle = `¿Anular este gasto?\n\n${g.categoria} · ${g.descripcion}\n${fmt(g.monto)} — ${fmtFecha(g.fecha)}${g.origen === 'caja' ? '\n\nSe devuelve el dinero a la caja (borra su retiro).' : ''}`;
		if (!(await confirmar(detalle, { titulo: 'Anular gasto', confirmLabel: 'Anular', danger: true }))) return;
		const r = await api(`/gastos/${g.id}`, { method: 'DELETE' });
		const d = await r.json();
		if (!r.ok) {
			toast_(d.error || 'No se pudo anular el gasto', 'err');
			return;
		}
		toast_('Gasto anulado', 'ok');
		cargar();
	}

	// ── Modal: categorías ───────────────────────────────────────────
	let modalCats = $state(false);
	let catNueva = $state('');
	let catEditId = $state<number | null>(null);
	let catEditNombre = $state('');

	async function abrirCategorias() {
		await cargarCategorias();
		catNueva = '';
		catEditId = null;
		modalCats = true;
	}
	async function crearCategoria() {
		const nombre = catNueva.trim();
		if (!nombre) return;
		const r = await api('/gastos/categorias', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ nombre })
		});
		const d = await r.json();
		if (!r.ok) return toast_(d.error || 'No se pudo crear la categoría', 'err');
		catNueva = '';
		await cargarCategorias();
	}
	async function guardarCategoria(c: Categoria, cambio: { nombre?: string; activo?: boolean }) {
		const r = await api(`/gastos/categorias/${c.id}`, {
			method: 'PUT',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(cambio)
		});
		const d = await r.json();
		if (!r.ok) return toast_(d.error || 'No se pudo guardar la categoría', 'err');
		catEditId = null;
		await cargarCategorias();
		cargar(); // los nombres de las filas vienen del backend
	}

	const maxCategoria = $derived(Math.max(1, ...(resumen?.por_categoria ?? []).map((c) => c.total)));

	onMount(() => {
		[desde, hasta] = rangoDe('mes');
		if (!tienePermiso) {
			cargando = false;
			return;
		}
		initSucursales();
		cargarCategorias();
		cargar();
	});
</script>

<svelte:head>
	<title>Logos — Servicios y gastos</title>
</svelte:head>

<div class="page-header">
	<div>
		<h1>Servicios y gastos</h1>
		<p>Pagos de servicios, compras menores y gastos del negocio — descuentan de la ganancia real</p>
	</div>
	{#if tienePermiso}
		<div class="filtros">
			<button class="btn-add" title="Registrar gasto" type="button" onclick={() => abrirModal()}>+</button>
			<select class="fil-select" bind:value={periodo} onchange={onPeriodo} title="Período">
				<option value="hoy">Hoy</option>
				<option value="semana">Esta semana</option>
				<option value="mes">Este mes</option>
				<option value="mes_anterior">Mes anterior</option>
				<option value="anio">Este año</option>
				<option value="manual">Rango manual</option>
			</select>
			<input class="fil-input" type="date" bind:value={desde} onchange={onFechaManual} />
			<input class="fil-input" type="date" bind:value={hasta} onchange={onFechaManual} />
		</div>
	{/if}
</div>

{#if !tienePermiso}
	<div class="contenido">
		<div class="contenido-inner">
			<div class="card"><div class="vacio">No tenés permiso para ver Servicios y gastos. Pedile acceso a un administrador.</div></div>
		</div>
	</div>
{:else}
	<div class="contenido">
		<div class="contenido-inner">
			<div class="kpis">
				<div class="kpi kpi-main">
					<span class="kpi-label">Total gastado</span>
					<span class="kpi-valor">{fmt(resumen?.total)}</span>
					<span class="kpi-sub">{resumen?.cantidad ?? 0} gasto{(resumen?.cantidad ?? 0) === 1 ? '' : 's'} en el período</span>
				</div>
				<div class="kpi">
					<span class="kpi-label">Salió de caja</span>
					<span class="kpi-valor">{fmt(resumen?.por_origen.caja)}</span>
					<span class="kpi-sub">Descontado en el arqueo</span>
				</div>
				<div class="kpi">
					<span class="kpi-label">Salió de afuera</span>
					<span class="kpi-valor">{fmt(resumen?.por_origen.afuera)}</span>
					<span class="kpi-sub">No toca la caja</span>
				</div>
			</div>

			{#if resumen && resumen.por_categoria.length}
				<div class="card cats-card">
					<div class="cats-titulo">Por categoría</div>
					{#each resumen.por_categoria as c (c.categoria)}
						<div class="cat-fila">
							<span class="cat-nombre">{c.categoria}</span>
							<span class="cat-barra"><span style="width:{(c.total / maxCategoria) * 100}%"></span></span>
							<span class="cat-monto">{fmt(c.total)}</span>
						</div>
					{/each}
				</div>
			{/if}

			<div class="barra-filtros">
				<input class="fil-input grow" type="text" placeholder="Buscar descripción o proveedor…" bind:value={q} onkeydown={(e) => e.key === 'Enter' && cargar()} />
				<select class="fil-select" bind:value={categoriaFiltro} onchange={cargar}>
					<option value="">Todas las categorías</option>
					{#each categorias as c (c.id)}<option value={c.id}>{c.nombre}{c.activo ? '' : ' (inactiva)'}</option>{/each}
				</select>
				<select class="fil-select" bind:value={origenFiltro} onchange={cargar}>
					<option value="">Caja y afuera</option>
					<option value="caja">Solo de caja</option>
					<option value="afuera">Solo de afuera</option>
				</select>
				{#if sucursales.length > 1}
					<select class="fil-select" bind:value={sucursalFiltro} onchange={cargar}>
						<option value="">Todas las sucursales</option>
						{#each sucursales as s (s.id)}<option value={s.id}>{s.nombre}</option>{/each}
					</select>
				{/if}
				<label class="chk"><input type="checkbox" bind:checked={mostrarAnulados} onchange={cargar} /> Ver anulados</label>
				<button class="btn-link" type="button" onclick={abrirCategorias}>Categorías</button>
			</div>

			<div class="card">
				<div class="table-wrap">
					<table>
						<thead>
							<tr>
								<th>Fecha</th>
								<th>Categoría</th>
								<th>Descripción</th>
								<th>Origen</th>
								<th>Medio</th>
								<th>Cargó</th>
								<th class="r">Monto</th>
								<th class="col-acciones"></th>
							</tr>
						</thead>
						<tbody>
							{#if cargando}
								<tr><td colspan="8"><div class="vacio">Cargando…</div></td></tr>
							{:else if !gastos.length}
								<tr><td colspan="8"><div class="vacio">No hay gastos para los filtros aplicados.</div></td></tr>
							{:else}
								{#each gastos as g (g.id)}
									<tr class:anulado={g.estado === 'anulado'}>
										<td>{fmtFecha(g.fecha)}</td>
										<td><span class="tag-cat">{g.categoria}</span></td>
										<td class="desc">
											{g.descripcion}
											{#if g.proveedor}<span class="prov"> · {g.proveedor}</span>{/if}
											{#if g.estado === 'anulado'}<span class="badge-anulado">anulado</span>{/if}
										</td>
										<td>
											{#if g.origen === 'caja'}<span class="tag caja">Caja{g.caja_nombre ? ' · ' + g.caja_nombre : ''}</span>
											{:else}<span class="tag afuera">Afuera</span>{/if}
										</td>
										<td>{MEDIOS[g.medio_pago]}</td>
										<td>{g.usuario_nombre ?? '—'}</td>
										<td class="r">{fmt(g.monto)}</td>
										<td class="col-acciones">
											{#if g.estado === 'activo'}
												<button class="btn-acc" title="Repetir este gasto" onclick={() => abrirModal(g)}>↻</button>
												<button class="btn-acc del" title="Anular" onclick={() => anular(g)}>🗑</button>
											{/if}
										</td>
									</tr>
								{/each}
							{/if}
						</tbody>
					</table>
				</div>
			</div>
		</div>
	</div>
{/if}

{#if modalGasto}
	<div class="overlay abierto" role="presentation" onclick={(e) => e.target === e.currentTarget && (modalGasto = false)}>
		<div class="modal modal-sm" role="dialog" aria-modal="true">
			<div class="modal-head">
				<h2>Registrar gasto</h2>
				<button class="modal-close" type="button" aria-label="Cerrar" onclick={() => (modalGasto = false)}>&times;</button>
			</div>
			<div class="modal-body">
				<div class="origen-tabs">
					<button type="button" class="origen-btn" class:activo={gOrigen === 'caja'} onclick={() => { gOrigen = 'caja'; verificarTurno(); }}>De caja</button>
					<button type="button" class="origen-btn" class:activo={gOrigen === 'afuera'} onclick={() => { gOrigen = 'afuera'; verificarTurno(); }}>De afuera</button>
				</div>

				{#if gOrigen === 'caja'}
					{#if veTodasLasCajas && cajas.length > 1}
						<div class="form-group">
							<label class="form-label" for="g-caja">Caja</label>
							<select class="form-input" id="g-caja" bind:value={gCajaId} onchange={verificarTurno}>
								{#each cajas as c (c.id)}<option value={c.id}>{c.nombre}</option>{/each}
							</select>
						</div>
					{:else}
						<p class="nota">Sale de <strong>{cajaNombre || 'tu caja'}</strong>.</p>
					{/if}
					{#if !hayTurno}
						<div class="ef-aviso">Esta caja no tiene un turno abierto. Abrila antes de registrar un gasto de caja, o registralo "de afuera".</div>
					{:else}
						<p class="nota">Se descuenta de la caja en el turno abierto ahora, aunque la fecha de pago sea anterior.</p>
					{/if}
				{:else}
					<p class="nota">No toca la caja: solo cuenta como gasto para la ganancia.</p>
				{/if}

				<div class="fila-2">
					<div class="form-group">
						<label class="form-label" for="g-fecha">Fecha de pago</label>
						<input class="form-input" id="g-fecha" type="date" max={hoyStr()} bind:value={gFecha} />
					</div>
					<div class="form-group">
						<label class="form-label" for="g-medio">Medio de pago</label>
						<select class="form-input" id="g-medio" bind:value={gMedio}>
							<option value="efectivo">Efectivo</option>
							<option value="transferencia">Transferencia</option>
							<option value="tarjeta">Tarjeta</option>
						</select>
					</div>
				</div>
				<div class="form-group">
					<label class="form-label" for="g-cat">Categoría</label>
					<select class="form-input" id="g-cat" bind:value={gCategoria}>
						<option value="">Elegí una categoría…</option>
						{#each categoriasActivas as c (c.id)}<option value={String(c.id)}>{c.nombre}</option>{/each}
					</select>
				</div>
				<div class="form-group">
					<label class="form-label" for="g-desc">Descripción</label>
					<input class="form-input" id="g-desc" type="text" maxlength="255" placeholder="Ej: Luz octubre, almuerzo del equipo" bind:value={gDescripcion} />
				</div>
				<div class="form-group">
					<label class="form-label" for="g-prov">Proveedor <span class="opc">(opcional)</span></label>
					<input class="form-input" id="g-prov" type="text" maxlength="150" placeholder="Ej: Edenor, Rotisería Don Pepe" bind:value={gProveedor} />
				</div>
				<div class="form-group">
					<label class="form-label" for="g-monto">Monto</label>
					<input class="form-input" id="g-monto" type="number" min="0" step="0.01" placeholder="0,00" bind:value={gMonto} onkeydown={(e) => e.key === 'Enter' && guardarGasto()} />
				</div>
				<button class="btn btn-ok" style="width:100%" disabled={guardando || (gOrigen === 'caja' && !hayTurno)} onclick={guardarGasto}>Registrar gasto</button>
			</div>
		</div>
	</div>
{/if}

{#if modalCats}
	<div class="overlay abierto" role="presentation" onclick={(e) => e.target === e.currentTarget && (modalCats = false)}>
		<div class="modal modal-sm" role="dialog" aria-modal="true">
			<div class="modal-head">
				<h2>Categorías de gasto</h2>
				<button class="modal-close" type="button" aria-label="Cerrar" onclick={() => (modalCats = false)}>&times;</button>
			</div>
			<div class="modal-body">
				<div class="cat-nueva">
					<input class="form-input" type="text" maxlength="80" placeholder="Nueva categoría…" bind:value={catNueva} onkeydown={(e) => e.key === 'Enter' && crearCategoria()} />
					<button class="btn btn-ok" type="button" onclick={crearCategoria}>Agregar</button>
				</div>
				<ul class="cat-lista">
					{#each categorias as c (c.id)}
						<li class:inactiva={!c.activo}>
							{#if catEditId === c.id}
								<input class="form-input" type="text" maxlength="80" bind:value={catEditNombre} onkeydown={(e) => e.key === 'Enter' && guardarCategoria(c, { nombre: catEditNombre })} />
								<button class="btn-link" type="button" onclick={() => guardarCategoria(c, { nombre: catEditNombre })}>Guardar</button>
								<button class="btn-link" type="button" onclick={() => (catEditId = null)}>Cancelar</button>
							{:else}
								<span class="cat-n">{c.nombre}{c.activo ? '' : ' (inactiva)'}</span>
								<button class="btn-link" type="button" onclick={() => { catEditId = c.id; catEditNombre = c.nombre; }}>Renombrar</button>
								<button class="btn-link" type="button" onclick={() => guardarCategoria(c, { activo: !c.activo })}>{c.activo ? 'Desactivar' : 'Activar'}</button>
							{/if}
						</li>
					{/each}
				</ul>
				<p class="nota">Las categorías no se borran: un gasto ya cargado conserva la suya aunque la desactives.</p>
			</div>
		</div>
	</div>
{/if}

<style>
	.page-header {
		background: var(--neo-bg);
		box-shadow: 0 3px 8px var(--neo-sd), 0 -1px 4px var(--neo-sl);
		padding: 20px clamp(20px, 4vw, 48px);
		flex-shrink: 0;
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 16px;
		flex-wrap: wrap;
	}
	.page-header h1 {
		font-size: 22px;
		font-weight: 700;
		letter-spacing: -0.3px;
		color: var(--neo-text);
	}
	.page-header p {
		font-size: 12px;
		color: var(--neo-text-3);
		margin-top: 4px;
	}
	.filtros {
		display: flex;
		gap: 10px;
		align-items: center;
		flex-wrap: wrap;
	}
	.btn-add {
		width: 36px;
		height: 36px;
		border-radius: var(--neo-r-sm);
		border: none;
		background: var(--neo-accent);
		color: white;
		font-size: 20px;
		font-weight: 700;
		line-height: 1;
		cursor: pointer;
		display: flex;
		align-items: center;
		justify-content: center;
		flex-shrink: 0;
		box-shadow: 3px 3px 7px var(--neo-accent-glow);
	}
	.btn-add:hover {
		box-shadow: 5px 5px 12px var(--neo-accent-glow);
	}
	.fil-select,
	.fil-input {
		padding: 8px 11px;
		border: none;
		border-radius: var(--neo-r-xs);
		font-size: 12px;
		font-family: inherit;
		outline: none;
		background: var(--neo-bg);
		color: var(--neo-text);
		box-shadow: var(--neo-i1);
	}
	.fil-input.grow {
		flex: 1;
		min-width: 200px;
	}
	.contenido {
		flex: 1;
		min-height: 0;
		overflow-y: auto;
		padding: clamp(20px, 3vw, 32px) clamp(20px, 4vw, 48px);
		background: var(--neo-bg-deep);
	}
	.contenido-inner {
		max-width: 1300px;
		margin: 0 auto;
	}
	.kpis {
		display: grid;
		grid-template-columns: 1.4fr 1fr 1fr;
		gap: 14px;
		margin-bottom: 14px;
	}
	.kpi {
		background: var(--neo-bg);
		border-radius: var(--neo-r-lg);
		box-shadow: var(--neo-e1);
		padding: 16px 20px;
		display: flex;
		flex-direction: column;
		gap: 4px;
	}
	.kpi-main {
		box-shadow: var(--neo-e2);
	}
	.kpi-label {
		font-size: 10px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.5px;
		color: var(--neo-text-3);
	}
	.kpi-valor {
		font-size: 24px;
		font-weight: 700;
		color: var(--neo-text);
		font-variant-numeric: tabular-nums;
	}
	.kpi-main .kpi-valor {
		font-size: 30px;
		color: var(--neo-danger);
	}
	.kpi-sub {
		font-size: 11px;
		color: var(--neo-text-3);
	}
	.cats-card {
		padding: 14px 20px;
		margin-bottom: 14px;
	}
	.cats-titulo {
		font-size: 10px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.5px;
		color: var(--neo-text-3);
		margin-bottom: 10px;
	}
	.cat-fila {
		display: grid;
		grid-template-columns: 140px 1fr 120px;
		align-items: center;
		gap: 12px;
		padding: 4px 0;
		font-size: 13px;
	}
	.cat-nombre {
		color: var(--neo-text);
	}
	.cat-barra {
		height: 8px;
		background: var(--color-bg-alt);
		display: block;
	}
	.cat-barra span {
		display: block;
		height: 100%;
		background: var(--neo-accent);
	}
	.cat-monto {
		text-align: right;
		font-weight: 600;
		font-variant-numeric: tabular-nums;
	}
	.barra-filtros {
		display: flex;
		gap: 10px;
		align-items: center;
		flex-wrap: wrap;
		margin-bottom: 14px;
	}
	.chk {
		font-size: 12px;
		color: var(--neo-text-2);
		display: flex;
		align-items: center;
		gap: 6px;
		cursor: pointer;
	}
	.btn-link {
		background: none;
		border: none;
		color: var(--neo-accent);
		font-size: 12px;
		font-weight: 600;
		cursor: pointer;
		font-family: inherit;
		padding: 4px 6px;
	}
	.btn-link:hover {
		text-decoration: underline;
	}
	.card {
		background: var(--neo-bg-deep);
		border-radius: var(--neo-r-lg);
		box-shadow: var(--neo-i1);
		overflow: hidden;
	}
	.table-wrap {
		overflow-x: auto;
	}
	table {
		width: 100%;
		border-collapse: collapse;
		min-width: 820px;
	}
	thead th {
		text-align: left;
		font-size: 10px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.5px;
		color: var(--color-ink);
		padding: 12px 16px;
		border-bottom: 1px solid var(--borde-fuerte);
		white-space: nowrap;
		background: var(--neo-bg-deep);
	}
	thead th.r {
		text-align: right;
	}
	tbody td {
		padding: 10px 16px;
		font-size: 13px;
		border-bottom: 1px solid var(--borde);
		white-space: nowrap;
		color: var(--neo-text);
	}
	tbody td.r {
		text-align: right;
		font-variant-numeric: tabular-nums;
		font-weight: 600;
	}
	tbody td.desc {
		white-space: normal;
		min-width: 220px;
	}
	.prov {
		color: var(--neo-text-3);
	}
	tbody tr:last-child td {
		border-bottom: none;
	}
	tbody tr:hover {
		background: var(--color-bg-alt);
	}
	tr.anulado td {
		opacity: 0.5;
	}
	tr.anulado td.r {
		text-decoration: line-through;
	}
	.badge-anulado {
		display: inline-block;
		padding: 1px 6px;
		margin-left: 6px;
		border-radius: var(--neo-r-pill);
		font-size: 10px;
		font-weight: 700;
		text-transform: uppercase;
		background: rgba(231, 76, 60, 0.12);
		color: var(--neo-danger);
	}
	.tag-cat {
		font-size: 11px;
		font-weight: 600;
		color: var(--neo-text-2);
	}
	.tag {
		font-size: 10px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.3px;
		padding: 3px 9px;
		border-radius: var(--neo-r-pill);
	}
	.tag.caja {
		background: var(--primary-soft-2);
		color: var(--neo-accent);
	}
	.tag.afuera {
		background: var(--color-bg-alt);
		color: var(--neo-text-2);
	}
	.vacio {
		text-align: center;
		padding: 48px 20px;
		color: var(--neo-text-3);
		font-size: 13px;
	}
	.col-acciones {
		width: 70px;
		text-align: right;
		white-space: nowrap;
	}
	.btn-acc {
		width: 26px;
		height: 26px;
		background: none;
		border: none;
		border-radius: var(--neo-r-xs);
		color: var(--neo-text-3);
		cursor: pointer;
		display: inline-flex;
		align-items: center;
		justify-content: center;
		padding: 0;
		font-size: 14px;
	}
	.btn-acc:hover {
		background: var(--color-bg-alt);
		color: var(--neo-accent);
	}
	.btn-acc.del:hover {
		background: rgba(231, 76, 60, 0.1);
		color: var(--neo-danger);
	}

	/* ── Modales (flat, igual a Movimientos) ── */
	.overlay {
		position: fixed;
		inset: 0;
		z-index: 500;
		display: flex;
		align-items: flex-start;
		justify-content: center;
		padding-top: 40px;
		background: rgba(49, 52, 75, 0.48);
		backdrop-filter: blur(4px);
	}
	.modal {
		background: #fff;
		border: 1px solid var(--borde-fuerte);
		box-shadow: 0 4px 24px rgba(0, 0, 0, 0.13);
		width: min(720px, 95vw);
		max-height: calc(100vh - 80px);
		display: flex;
		flex-direction: column;
		overflow: hidden;
	}
	.modal-sm {
		width: min(460px, 95vw);
	}
	.modal-head {
		padding: 14px 20px;
		background: var(--color-bg-alt);
		border-bottom: 1px solid var(--borde-fuerte);
		display: flex;
		align-items: center;
		gap: 12px;
		flex-shrink: 0;
	}
	.modal-head h2 {
		flex: 1;
		font-size: 11px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.8px;
		color: var(--neo-text-3);
	}
	.modal-close {
		background: none;
		border: none;
		cursor: pointer;
		color: var(--neo-text-3);
		font-size: 18px;
		line-height: 1;
		padding: 2px 6px;
		border-radius: var(--neo-r-xs);
	}
	.modal-close:hover {
		background: var(--color-bg-alt);
		color: var(--neo-text);
	}
	.modal-body {
		overflow-y: auto;
		padding: 20px;
		flex: 1;
	}
	.origen-tabs {
		display: flex;
		gap: 10px;
		margin-bottom: 14px;
	}
	.origen-btn {
		flex: 1;
		padding: 9px;
		border: 1px solid var(--borde-fuerte);
		background: #fff;
		font-size: 12px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.4px;
		cursor: pointer;
		color: #9b9590;
		font-family: inherit;
	}
	.origen-btn.activo {
		border-color: var(--neo-accent);
		color: var(--neo-accent);
		background: var(--primary-soft);
	}
	.nota {
		font-size: 12px;
		color: var(--neo-text-3);
		line-height: 1.5;
		margin: 0 0 14px;
	}
	.opc {
		text-transform: none;
		font-weight: 400;
		letter-spacing: 0;
	}
	.fila-2 {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: 12px;
	}
	.form-group {
		display: flex;
		flex-direction: column;
		gap: 6px;
		margin-bottom: 14px;
	}
	.form-label {
		font-size: 10px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.5px;
		color: var(--neo-text-3);
	}
	.form-input {
		padding: 9px 12px;
		border: 1px solid var(--borde-fuerte);
		font-size: 13px;
		font-family: inherit;
		outline: none;
		width: 100%;
		background: #fff;
		color: var(--neo-text);
		box-sizing: border-box;
	}
	.form-input:focus {
		border-color: var(--color-primary);
	}
	.btn {
		padding: 10px 20px;
		border: none;
		font-size: 12px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.4px;
		cursor: pointer;
		font-family: inherit;
	}
	.btn:disabled {
		opacity: 0.5;
		cursor: default;
	}
	.btn-ok {
		background: var(--neo-accent);
		color: white;
	}
	.ef-aviso {
		background: rgba(231, 76, 60, 0.08);
		border: 1px solid rgba(231, 76, 60, 0.25);
		padding: 10px 12px;
		font-size: 12px;
		color: var(--neo-danger);
		line-height: 1.5;
		margin-bottom: 14px;
	}
	.cat-nueva {
		display: flex;
		gap: 10px;
		margin-bottom: 14px;
	}
	.cat-lista {
		list-style: none;
		padding: 0;
		margin: 0 0 14px;
	}
	.cat-lista li {
		display: flex;
		align-items: center;
		gap: 8px;
		padding: 7px 0;
		border-bottom: 1px solid var(--borde);
		font-size: 13px;
	}
	.cat-lista li.inactiva {
		opacity: 0.55;
	}
	.cat-n {
		flex: 1;
	}
	@media (max-width: 760px) {
		.kpis {
			grid-template-columns: 1fr;
		}
		.cat-fila {
			grid-template-columns: 100px 1fr 100px;
		}
	}
</style>
