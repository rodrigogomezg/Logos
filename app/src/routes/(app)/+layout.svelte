<script lang="ts">
	import { goto, afterNavigate, beforeNavigate } from '$app/navigation';
	import { page } from '$app/state';
	import { onMount } from 'svelte';
	import { apiUrl, apiJson, servidorCaido } from '$lib/api';
	import { toast_ } from '$lib/toast';
	import {
		leerSesion,
		cerrarSesion,
		puede,
		nombreDispositivo,
		type Sesion,
		type Sucursal
	} from '$lib/session';
	import { tieneMultiSucursal, cambiarSucursal, setCajaOperativa, cajaOperativaId, pcLibre, sucursalActivaId, contextoOperativo } from '$lib/operativa';
	import BarraLateral, { type ItemBarra } from '$lib/BarraLateral.svelte';
	import { confirmar } from '$lib/confirm';
	import { tourDisponible, startTour, dismissTour } from '$lib/tour';
	import Toast from '$lib/Toast.svelte';
	import ConfirmModal from '$lib/ConfirmModal.svelte';
	import PdfViewerModal from '$lib/PdfViewerModal.svelte';
	import ContactModal from '$lib/ContactModal.svelte';
	import DescuentoPromptModal from '$lib/DescuentoPromptModal.svelte';

	let { children } = $props();

	// ── Guard de sesión (mitad de pos/auth.js) ──────────────────────────────
	// Corre en el cliente (no SSR, ver +layout.ts raíz) — si no hay sesión
	// válida, no tiene sentido ni pintar el nav, redirige de una.
	let sesion = $state<Sesion | null>(null);
	let listo = $state(false);
	// Default true hasta que cargarRazonSocial() traiga el valor real de
	// Configuración — así una PC recién arrancada, sin conexión momentánea
	// al backend, no queda con el auto-logout apagado por accidente.
	let autoLogoutHabilitado = $state(true);

	// lic_toast_<fecha>/afip_toast_<fecha>/backup_toast_<fecha> (acá y en las
	// páginas legacy) meten la fecha en la clave para simular un TTL que
	// localStorage no tiene nativamente — nunca se borran solas. Housekeeping
	// trivial: al arrancar, tirar cualquiera de más de 2 días. Sin riesgo, son
	// solo el "ya avisé hoy" de un toast, no dato funcional.
	function limpiarTostsViejos(): void {
		const hoy = Date.now();
		const DOS_DIAS_MS = 2 * 24 * 60 * 60 * 1000;
		for (let i = localStorage.length - 1; i >= 0; i--) {
			const clave = localStorage.key(i);
			const m = clave?.match(/^(lic|afip|backup)_toast_(\d{4}-\d{2}-\d{2})$/);
			if (!m) continue;
			const fecha = new Date(m[2] + 'T00:00:00').getTime();
			if (Number.isNaN(fecha) || hoy - fecha > DOS_DIAS_MS) {
				localStorage.removeItem(clave!);
			}
		}
	}

	onMount(() => {
		limpiarTostsViejos();
		const s = leerSesion();
		if (!s) {
			goto('/login');
			return;
		}
		sesion = s;
		listo = true;
		cargarLicencia();
		cargarAfip();
		cargarRazonSocial();

		// Ver session.ts::actualizarSucursalesSesion() — Configuración dispara
		// esto tras crear/editar/eliminar una sucursal, para que el nav no
		// siga mostrando una ya borrada hasta el próximo login. Evento custom
		// porque localStorage no es reactivo dentro de la MISMA pestaña.
		const onSesionActualizada = () => {
			const s2 = leerSesion();
			if (s2) sesion = s2;
		};
		window.addEventListener('logos:sesion-actualizada', onSesionActualizada);

		// Complemento para OTRAS pestañas/ventanas: el evento nativo 'storage'
		// sí dispara solo cuando localStorage cambia desde afuera de esta
		// pestaña (nunca en la que hizo el cambio, por eso no reemplaza al
		// evento custom de arriba). Cubre, por ejemplo, cerrar sesión en una
		// ventana y que las demás lo reflejen sin esperar a la próxima acción.
		const onStorage = (e: StorageEvent) => {
			if (e.key !== null && e.key !== 'logos_sesion') return;
			const s2 = leerSesion();
			if (!s2) {
				goto('/login');
				return;
			}
			sesion = s2;
		};
		window.addEventListener('storage', onStorage);

		// Auto-logout por inactividad: complementa (no reemplaza) el logout
		// forzado en cada arranque real del proceso (ver CLAUDE.md, 01/08) —
		// ese cubre "cerraron y reabrieron la app", este cubre "la dejaron
		// abierta y desatendida en el mostrador". Cuenta desde la última
		// interacción real (mouse/teclado/touch), sin importar si la ventana
		// tiene foco — una caja desatendida sigue siendo una caja desatendida
		// aunque el usuario haya cambiado a otra ventana.
		const INACTIVIDAD_LIMITE_MS = 15 * 60 * 1000;
		let inactividadTimer: ReturnType<typeof setTimeout>;
		const onInactivo = () => {
			if (!autoLogoutHabilitado) return;
			cerrarSesion().finally(() => goto('/login'));
		};
		const resetInactividad = () => {
			clearTimeout(inactividadTimer);
			inactividadTimer = setTimeout(onInactivo, INACTIVIDAD_LIMITE_MS);
		};
		const eventosActividad = ['mousedown', 'keydown', 'touchstart'] as const;
		eventosActividad.forEach((ev) => window.addEventListener(ev, resetInactividad, { passive: true }));
		resetInactividad();

		return () => {
			window.removeEventListener('logos:sesion-actualizada', onSesionActualizada);
			window.removeEventListener('storage', onStorage);
			clearTimeout(inactividadTimer);
			eventosActividad.forEach((ev) => window.removeEventListener(ev, resetInactividad));
		};
	});

	// ── Título de la ventana/pestaña con el nombre del negocio (port de
	// auth.js:314-320) — cada página fija su propio <title>"Logos — X"</title>
	// vía <svelte:head>, así que hay que reaplicar el reemplazo después de
	// cada navegación, no solo una vez al arrancar.
	let razonSocial = $state('');
	async function cargarRazonSocial() {
		try {
			const cfg = await apiJson<{ razon_social?: string; auto_logout_inactividad?: boolean | number }>('/configuracion');
			if (cfg.razon_social) {
				razonSocial = cfg.razon_social;
				// Multisucursal: el título muestra también la sucursal activa (D5).
				const s = leerSesion();
				if (s?.multisucursal) {
					const suc = s.sucursales?.find((x) => x.id === (sucursalActivaId() ?? s.sucursal_id));
					if (suc) razonSocial = `${cfg.razon_social} · ${suc.nombre}`;
				}
				document.title = document.title.replace(/^Logos/, razonSocial);
			}
			if (cfg.auto_logout_inactividad !== undefined) autoLogoutHabilitado = !!cfg.auto_logout_inactividad;
		} catch {
			// sin conexión al backend — dejar el título default
		}
	}
	afterNavigate(() => {
		if (razonSocial) document.title = document.title.replace(/^Logos/, razonSocial);
	});

	// beforeNavigate (no afterNavigate) a propósito: tiene que correr ANTES
	// de que la página nueva monte, para no pisar el setTourSteps() que esa
	// página hace en su propio onMount. afterNavigate también dispara en la
	// carga inicial (a diferencia de beforeNavigate) — con afterNavigate acá
	// el reset corría DESPUÉS del onMount de la primera pantalla y pisaba el
	// tour recién activado, dejando el botón "?" escondido siempre.
	beforeNavigate(() => {
		dismissTour();
	});

	// ── Licencia — badge + toast diario (port de pos/licencia.js) ──────────
	// GET /licencia/estado no tiene gate de sesión ni de IP: refleja el mismo
	// estado_efectivo en cualquier PC (Servidor o Cliente), todas comparten
	// la misma DB. El toast se muestra una sola vez por día (misma clave de
	// localStorage que usaba la página legacy, para no duplicar el aviso si
	// el usuario también pasa por ahí el mismo día).
	let licBadge = $state(false);
	async function cargarLicencia() {
		try {
			const estado = await apiJson<{ estado_efectivo: string; mensaje: string | null }>('/licencia/estado');
			if (estado.estado_efectivo === 'al_dia') return;
			licBadge = true;
			const hoy = new Date().toISOString().slice(0, 10);
			const clave = `lic_toast_${hoy}`;
			if (!localStorage.getItem(clave)) {
				localStorage.setItem(clave, '1');
				toast_(estado.mensaje ?? 'Hay un problema con la licencia. Revisá Configuración.', 'warn');
			}
		} catch {
			// sin conexión al backend — no bloquear el nav por esto
		}
	}

	// ── Certificado AFIP — badge + toast si vence pronto (port de
	// pos/afip-cert-aviso.js). Mismo GET /configuracion público que ya se usa
	// en toda la SPA — cero endpoints nuevos para esto.
	const AFIP_DIAS_AVISO = 30;
	let afipBadge = $state(false);
	async function cargarAfip() {
		try {
			const cfg = await apiJson<{ afip_configurado?: boolean; afip_cert_vencimiento?: string | null }>('/configuracion');
			if (!cfg.afip_configurado || !cfg.afip_cert_vencimiento) return;
			const [d, m, y] = cfg.afip_cert_vencimiento.split('/').map(Number);
			const venc = new Date(y, m - 1, d);
			const dias = Math.ceil((venc.getTime() - Date.now()) / 86400000);
			if (dias > AFIP_DIAS_AVISO) return;
			afipBadge = true;
			const vencido = dias < 0;
			const hoy = new Date().toISOString().slice(0, 10);
			const clave = `afip_toast_${hoy}`;
			if (!localStorage.getItem(clave)) {
				localStorage.setItem(clave, '1');
				toast_(
					vencido
						? 'Certificado AFIP vencido — renovalo en Configuración.'
						: `Certificado AFIP vence en ${dias} día${dias === 1 ? '' : 's'} — renovalo en Configuración.`,
					'warn'
				);
			}
		} catch {
			// sin conexión al backend — no bloquear el nav por esto
		}
	}

	// ── Item activo del nav — igual que $nav_activo de nav.php, calculado
	// desde la URL en vez de recibido por parámetro de include. Extender este
	// mapeo a medida que se migran más páginas (Fase 2).
	const navActivo = $derived.by(() => {
		const p = page.url.pathname;
		if (p.startsWith('/contactos')) return 'contactos';
		if (p.startsWith('/operaciones')) return 'operaciones';
		if (p.startsWith('/vendedores')) return 'vendedores';
		if (p.startsWith('/reglas-precio')) return 'reglas-precio';
		if (p.startsWith('/cierres')) return 'cierres';
		if (p.startsWith('/cheques')) return 'cheques';
		if (p.startsWith('/movimientos')) return 'movimientos';
		if (p.startsWith('/taxonomias')) return 'taxonomias';
		if (p.startsWith('/compras')) return 'compras';
		if (p.startsWith('/log')) return 'log';
		if (p.startsWith('/iva')) return 'iva';
		if (p.startsWith('/reportes')) return 'reportes';
		if (p.startsWith('/servicios')) return 'servicios';
		if (p.startsWith('/rentabilidad')) return 'rentabilidad';
		if (p.startsWith('/dashboard')) return 'dashboard';
		if (p.startsWith('/importar')) return 'importar';
		if (p.startsWith('/configuracion')) return 'configuracion';
		if (p.startsWith('/caja')) return 'caja';
		if (p.startsWith('/cuentacorriente')) return 'cuentacorriente';
		if (p.startsWith('/productos')) return 'productos';
		if (p.startsWith('/ventas')) return 'ventas';
		if (p === '/') return 'pos';
		return '';
	});
	const cajaGrupoActivo = $derived(
		['caja', 'movimientos', 'operaciones', 'cierres', 'cheques'].includes(navActivo)
	);
	const productosGrupoActivo = $derived(
		['productos', 'stock', 'importar', 'taxonomias', 'reglas-precio'].includes(navActivo)
	);
	const reportesGrupoActivo = $derived(
		['dashboard', 'rentabilidad', 'iva', 'reportes', 'servicios'].includes(navActivo)
	);
	const contTipo = $derived(page.url.searchParams.get('tipo') === 'proveedor' ? 'proveedor' : 'cliente');

	// ── Reloj ────────────────────────────────────────────────────────────
	let fechaHoy = $state('');
	function tickFecha() {
		fechaHoy = new Date().toLocaleDateString('es-AR', { dateStyle: 'short' });
	}

	// ── Selector de sucursal/caja (versión simplificada del Lote 0 — usa los
	// datos que ya vienen en la sesión, sin el refetch-siempre-fresco que
	// hace auth.js para admins; suficiente hasta que una tienda multi-sucursal
	// real ejercite esto de verdad) ─────────────────────────────────────────
	let sucursales = $state<Sucursal[]>([]);
	let sucursalSeleccionada = $state<number | null>(null);
	let cajas = $state<{ id: number; nombre: string }[]>([]);
	let cajaSeleccionada = $state<number | null>(null);

	async function cargarCajasSiCorresponde() {
		if (!sesion || !puede('cajas_todas')) return;
		const res = await fetch(apiUrl('/cajas'), {
			headers: { 'X-Auth-Token': sesion.token }
		});
		if (res.ok) {
			cajas = await res.json();
			cajaSeleccionada = cajaOperativaId();
		}
	}

	// Cambio de sucursal (Fase 4, decisión L4): pide confirmación y cierra la
	// venta en curso — se recarga el POS con rol, permisos y caja de la
	// sucursal nueva. Si se cancela, el selector vuelve a la actual.
	async function onCambioSucursal(id: number) {
		if (id === sucursalSeleccionada) return;
		const nombre = sucursales.find((s) => s.id === id)?.nombre ?? 'la otra sucursal';
		const ok = await confirmar(`Vas a pasar a trabajar en ${nombre}. Si hay una venta en curso se descarta.`, {
			titulo: 'Cambiar de sucursal',
			confirmLabel: 'Cambiar'
		});
		if (!ok) return;
		if (!(await cambiarSucursal(id))) {
			toast_('No tenés acceso a esa sucursal', 'err');
			return;
		}
		window.location.href = '/';
	}

	function onCambioCaja(id: number) {
		if (!sesion) return;
		cajaSeleccionada = id;
		setCajaOperativa(id, sesion.caja_id);
	}

	const nombreCaja = $derived(cajas.find((c) => c.id === cajaSeleccionada)?.nombre ?? sesion?.caja_nombre ?? '');
	const nombreSucursal = $derived(sucursales.find((s) => s.id === sucursalSeleccionada)?.nombre ?? '');
	$effect(() => {
		contextoOperativo.set({ caja: nombreCaja, sucursal: sesion && tieneMultiSucursal(sesion) ? nombreSucursal : '' });
	});

	$effect(() => {
		if (!sesion) return;
		sucursales = sesion.sucursales || [];
		sucursalSeleccionada = sesion.sucursal_id;
		tickFecha();
		const t = setInterval(tickFecha, 60000);
		cargarCajasSiCorresponde();
		return () => clearInterval(t);
	});

	// ── Nombre de equipo (primera vez) ──────────────────────────────────────
	let pedirNombreEquipo = $state(false);
	let nombreEquipoInput = $state('');
	let nombreEquipoError = $state(false);

	$effect(() => {
		if (listo && !nombreDispositivo()) pedirNombreEquipo = true;
	});

	function guardarNombreEquipo() {
		const val = nombreEquipoInput.trim();
		if (!val) {
			nombreEquipoError = true;
			return;
		}
		localStorage.setItem('logos_device_name', val);
		pedirNombreEquipo = false;
	}

	async function logout() {
		await cerrarSesion();
		goto('/login');
	}

	// ── Barra lateral ────────────────────────────────────────────────────
	// Una entrada por sección; el dibujo y el comportamiento de los desplegables
	// viven en $lib/BarraLateral.svelte.
	const taxTipo = $derived(page.url.searchParams.get('tipo'));
	const ccTipo = $derived(navActivo === 'cuentacorriente' ? page.url.searchParams.get('tipo') : null);

	const itemsArriba = $derived.by((): ItemBarra[] => {
		if (!sesion) return [];
		const items: ItemBarra[] = [
			{ id: 'pos', label: 'POS', icono: 'pos', href: '/', activo: navActivo === 'pos' },
			{ id: 'ventas', label: 'Ventas', icono: 'ventas', href: '/ventas', activo: navActivo === 'ventas' },
			{
				id: 'ctacte', label: 'Cta. Cte.', icono: 'ctacte', href: '/cuentacorriente', activo: navActivo === 'cuentacorriente',
				hijos: [
					{ label: 'Clientes', href: '/cuentacorriente?tipo=cliente', activo: ccTipo === 'cliente' },
					{ label: 'Proveedores', href: '/cuentacorriente?tipo=proveedor', activo: ccTipo === 'proveedor' }
				]
			},
			{
				id: 'contactos', label: 'Contactos', icono: 'contactos', href: '/contactos', activo: navActivo === 'contactos' || navActivo === 'vendedores',
				hijos: [
					{ label: 'Clientes', href: '/contactos?tipo=cliente', activo: navActivo === 'contactos' && contTipo === 'cliente' },
					{ label: 'Proveedores', href: '/contactos?tipo=proveedor', activo: navActivo === 'contactos' && contTipo === 'proveedor' },
					...(puede('gestionar_vendedores') ? [{ label: 'Vendedores', href: '/vendedores', activo: navActivo === 'vendedores' }] : [])
				]
			},
			{
				id: 'productos', label: 'Productos', icono: 'productos', href: '/productos', activo: productosGrupoActivo,
				hijos: [
					{ label: 'Productos', href: '/productos', activo: navActivo === 'productos' },
					...(puede('importar') ? [{ label: 'Importar', href: '/importar', activo: navActivo === 'importar' }] : []),
					{ label: 'Rubros', href: '/taxonomias?tipo=rubros', activo: navActivo === 'taxonomias' && taxTipo === 'rubros' },
					{ label: 'Marcas', href: '/taxonomias?tipo=marcas', activo: navActivo === 'taxonomias' && taxTipo === 'marcas' },
					{ label: 'Reglas de precio', href: '/reglas-precio', activo: navActivo === 'reglas-precio' }
				]
			}
		];
		if (puede('compras')) items.push({ id: 'compras', label: 'Compras', icono: 'compras', href: '/compras', activo: navActivo === 'compras' });
		items.push({
			id: 'caja', label: 'Caja', icono: 'caja', activo: cajaGrupoActivo,
			hijos: [
				{ label: 'Abrir / Cerrar Caja', href: '/caja', activo: navActivo === 'caja' },
				{ label: 'Movimientos', href: '/movimientos', activo: navActivo === 'movimientos' },
				{ label: 'Operaciones', href: '/operaciones', activo: navActivo === 'operaciones' },
				{ label: 'Cierres Históricos', href: '/cierres', activo: navActivo === 'cierres' },
				{ label: 'Cheques', href: '/cheques', activo: navActivo === 'cheques' }
			]
		});
		if (puede('reportes') || puede('costos') || puede('gastos')) {
			items.push({
				id: 'negocio', label: 'Mi Negocio', icono: 'negocio', activo: reportesGrupoActivo,
				hijos: [
					...(puede('reportes') ? [{ label: 'Dashboard', href: '/dashboard', activo: navActivo === 'dashboard' }] : []),
					...(puede('costos') ? [{ label: 'Rentabilidad', href: '/rentabilidad', activo: navActivo === 'rentabilidad' }] : []),
					...(puede('reportes')
						? [
								{ label: 'Libro IVA', href: '/iva', activo: navActivo === 'iva' },
								{ label: 'Reportes', href: '/reportes', activo: navActivo === 'reportes' }
							]
						: []),
					...(puede('gastos') ? [{ label: 'Servicios', href: '/servicios', activo: navActivo === 'servicios' }] : [])
				]
			});
		}
		return items;
	});

	const itemsAbajo = $derived.by((): ItemBarra[] => {
		if (!sesion) return [];
		const items: ItemBarra[] = [];
		const eligeSucursal = tieneMultiSucursal(sesion) && pcLibre() && sucursales.length > 1;
		const eligeCaja = puede('cajas_todas') && cajas.length > 0;
		if (eligeSucursal || eligeCaja) {
			items.push({
				id: 'contexto', label: eligeSucursal && eligeCaja ? 'Sucursal y caja' : eligeSucursal ? 'Sucursal' : 'Caja en uso', icono: 'ubicacion',
				hijos: [
					...(eligeSucursal
						? [
								{ texto: 'Sucursal' },
								...sucursales.map((s) => ({
									label: s.nombre + (s.activo === false ? ' (desactivada)' : ''),
									activo: s.id === sucursalSeleccionada,
									accion: () => onCambioSucursal(s.id)
								}))
							]
						: []),
					...(eligeCaja
						? [
								{ texto: 'Caja' },
								...cajas.map((c) => ({ label: c.nombre, activo: c.id === cajaSeleccionada, accion: () => onCambioCaja(c.id) }))
							]
						: [])
				]
			});
		}
		if (puede('log')) items.push({ id: 'log', label: 'Bitácora', icono: 'bitacora', href: '/log', activo: navActivo === 'log' });
		if (sesion.rol === 'admin') {
			items.push({
				id: 'config', label: 'Configuración', icono: 'config', href: '/configuracion', activo: navActivo === 'configuracion',
				avisos: [
					...(licBadge ? [{ color: 'var(--neo-danger)', titulo: 'Hay un problema con la licencia' }] : []),
					...(afipBadge ? [{ color: '#f39c12', titulo: 'El certificado AFIP vence pronto o está vencido' }] : [])
				]
			});
		}
		if ($tourDisponible) items.push({ id: 'tour', label: 'Tour guiado', icono: 'ayuda', accion: startTour });
		items.push({
			id: 'usuario', label: sesion.nombre, icono: 'usuario',
			hijos: [
				...(puede('cajas_todas') ? [] : [{ texto: sesion.caja_nombre }]),
				{ texto: fechaHoy },
				{ label: 'Cerrar sesión', accion: logout }
			]
		});
		return items;
	});
</script>

{#if listo && sesion}
	<div class="app-shell">
		<BarraLateral arriba={itemsArriba} abajo={itemsAbajo} />
		<main class="contenido">
			{@render children()}
		</main>
	</div>

	{#if pedirNombreEquipo}
		<div class="device-overlay" role="presentation">
			<div class="device-modal">
				<div class="device-titulo">Identificá este equipo</div>
				<div class="device-texto">
					Asigná un nombre a este dispositivo. Aparecerá en el log de acciones para identificar desde
					qué PC se realizó cada operación.<br /><br />
					Ej: <em>Caja 1</em>, <em>Administración</em>, <em>Notebook Rodrigo</em>
				</div>
				<input
					type="text"
					placeholder="Nombre de este equipo"
					maxlength="100"
					bind:value={nombreEquipoInput}
					class:error={nombreEquipoError}
					onkeydown={(e) => e.key === 'Enter' && guardarNombreEquipo()}
				/>
				<button onclick={guardarNombreEquipo}>Guardar</button>
			</div>
		</div>
	{/if}

	{#if $servidorCaido}
		<div class="down-overlay">
			<div class="down-icon">⚠️</div>
			<div class="down-titulo">Servidor desconectado</div>
			<div class="down-texto">
				No se puede conectar al servidor.<br />Verificá que la PC servidor esté encendida y conectada
				a la red.
			</div>
			<button onclick={() => location.reload()}>Reintentar</button>
		</div>
	{/if}

	<Toast />
	<ConfirmModal />
	<PdfViewerModal />
	<ContactModal />
	<DescuentoPromptModal />
{/if}

<style>
	.app-shell {
		flex: 1;
		min-height: 0;
		display: flex;
	}
	.contenido {
		flex: 1;
		min-width: 0;
		min-height: 0;
		overflow: auto;
		display: flex;
		flex-direction: column;
	}

	.device-overlay,
	.down-overlay {
		position: fixed;
		inset: 0;
		z-index: 99998;
		display: flex;
		align-items: center;
		justify-content: center;
	}
	.device-overlay {
		background: rgba(0, 0, 0, 0.55);
	}
	.device-modal {
		background: #fff;
		border-radius: 16px;
		padding: 32px;
		max-width: 400px;
		width: 90%;
		box-shadow: 0 8px 32px rgba(0, 0, 0, 0.25);
		display: flex;
		flex-direction: column;
		gap: 16px;
	}
	.device-titulo {
		font-size: 18px;
		font-weight: 700;
	}
	.device-texto {
		font-size: 13px;
		color: #888;
		line-height: 1.6;
	}
	.device-modal input {
		padding: 10px 14px;
		border: none;
		border-radius: 8px;
		font-size: 14px;
		font-family: inherit;
		background: #eee;
		outline: none;
	}
	.device-modal input.error {
		box-shadow: 0 0 0 2px #dc2626;
	}
	.device-modal button {
		padding: 10px 20px;
		background: var(--color-primary, #2563eb);
		color: #fff;
		border: none;
		border-radius: 8px;
		font-size: 14px;
		font-weight: 600;
		cursor: pointer;
		font-family: inherit;
	}

	.down-overlay {
		background: #0f1117;
		flex-direction: column;
		gap: 16px;
	}
	.down-icon {
		font-size: 40px;
	}
	.down-titulo {
		font-size: 17px;
		font-weight: 700;
		color: #f87171;
	}
	.down-texto {
		font-size: 13px;
		color: #9ca3af;
		text-align: center;
		max-width: 380px;
		line-height: 1.7;
	}
	.down-overlay button {
		background: #4f8ef7;
		color: #fff;
		border: none;
		border-radius: 8px;
		padding: 11px 28px;
		font-size: 13px;
		font-weight: 600;
		cursor: pointer;
		font-family: inherit;
	}
</style>
