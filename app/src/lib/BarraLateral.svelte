<script lang="ts" module>
	import type { NombreIcono } from './iconos-barra';

	export type SubItem = {
		label: string;
		href?: string;
		accion?: () => void;
		activo?: boolean;
	};
	/** Línea informativa del desplegable (no clickeable) o título de un grupo. */
	export type SubTexto = { texto: string };

	export type ItemBarra = {
		id: string;
		label: string;
		icono: NombreIcono;
		/** Con href el icono navega; sin href solo abre su desplegable (o ejecuta `accion`). */
		href?: string;
		accion?: () => void;
		activo?: boolean;
		hijos?: (SubItem | SubTexto)[];
		avisos?: { color: string; titulo: string }[];
	};
</script>

<script lang="ts">
	import { tick } from 'svelte';
	import { page } from '$app/state';
	import { ICONOS } from './iconos-barra';

	let { arriba, abajo }: { arriba: ItemBarra[]; abajo: ItemBarra[] } = $props();

	// ── Desplegables y "triángulo seguro" ───────────────────────────────
	// Los menús se abren hacia la derecha. Para ir en diagonal hacia una
	// opción el mouse pasa por encima de los iconos vecinos; mientras esté
	// dentro del triángulo (último punto sobre el icono dueño → esquina
	// superior e inferior izquierdas del desplegable) el menú NO cambia. Si
	// se queda quieto ESPERA_MS sobre otro icono, ahí sí cambia. Un click en
	// otro icono siempre va a ese icono.
	const ESPERA_MS = 350;
	const CIERRE_MS = 300;

	let abierto = $state<string | null>(null);
	let topMenu = $state(0);
	let menuEl = $state<HTMLDivElement | null>(null);
	let vertice: [number, number] | null = null;
	let tCambio: ReturnType<typeof setTimeout> | undefined;
	let tCierre: ReturnType<typeof setTimeout> | undefined;

	async function abrir(id: string, origen: HTMLElement) {
		clearTimeout(tCambio);
		clearTimeout(tCierre);
		if (abierto === id) return;
		abierto = id;
		topMenu = origen.offsetTop;
		await tick();
		if (!menuEl || abierto !== id) return;
		// Los de abajo se corren hacia arriba para no salirse de la ventana.
		const maximo = window.innerHeight - menuEl.offsetHeight - 6;
		topMenu = Math.max(4, Math.min(origen.offsetTop, maximo));
	}

	function cerrar() {
		clearTimeout(tCambio);
		clearTimeout(tCierre);
		abierto = null;
		vertice = null;
	}

	// El vértice se corre 6px a la izquierda: sin ese margen, un diagonal que
	// arranca justo en el borde queda afuera del triángulo por un píxel.
	function anclar(e: PointerEvent) {
		vertice = [e.clientX - 6, e.clientY];
	}

	function enTriangulo(x: number, y: number): boolean {
		if (!vertice || !menuEl) return false;
		const r = menuEl.getBoundingClientRect();
		const [ax, ay] = vertice;
		const lado = (ux: number, uy: number, vx: number, vy: number) => (x - vx) * (uy - vy) - (ux - vx) * (y - vy);
		const d1 = lado(ax, ay, r.left, r.top);
		const d2 = lado(r.left, r.top, r.left, r.bottom);
		const d3 = lado(r.left, r.bottom, ax, ay);
		return !((d1 < 0 || d2 < 0 || d3 < 0) && (d1 > 0 || d2 > 0 || d3 > 0));
	}

	function tieneHijos(id: string | null): boolean {
		return [...arriba, ...abajo].some((i) => i.id === id && !!i.hijos?.length);
	}

	function sobreIcono(e: PointerEvent, id: string) {
		clearTimeout(tCierre);
		const origen = e.currentTarget as HTMLElement;
		if (abierto === id) {
			clearTimeout(tCambio);
			anclar(e);
			return;
		}
		if (abierto !== null && tieneHijos(abierto) && enTriangulo(e.clientX, e.clientY)) {
			clearTimeout(tCambio);
			const x = e.clientX;
			const y = e.clientY;
			tCambio = setTimeout(() => {
				vertice = [x - 6, y];
				abrir(id, origen);
			}, ESPERA_MS);
			return;
		}
		anclar(e);
		abrir(id, origen);
	}

	// El movimiento sobre un icono ya cerrado (ej. recién hecho el click) no
	// reabre: solo entrar de nuevo lo hace.
	function moverIcono(e: PointerEvent, id: string) {
		if (abierto !== null) sobreIcono(e, id);
	}

	function clickIcono(e: MouseEvent, item: ItemBarra) {
		const origen = (e.currentTarget as HTMLElement).parentElement as HTMLElement;
		if (item.href && !item.hijos?.length) cerrar();
		else if (item.accion && !item.hijos?.length) {
			cerrar();
			item.accion();
		} else abrir(item.id, origen);
	}

	function entraBarra() {
		clearTimeout(tCierre);
	}
	function saleBarra() {
		clearTimeout(tCambio);
		tCierre = setTimeout(cerrar, CIERRE_MS);
	}
	function entraMenu() {
		clearTimeout(tCambio);
		clearTimeout(tCierre);
		vertice = null;
	}

	function salidaDeFoco(e: FocusEvent) {
		const destino = e.relatedTarget as Node | null;
		if (!destino || !(e.currentTarget as HTMLElement).contains(destino)) saleBarra();
	}
	function tecla(e: KeyboardEvent) {
		if (e.key === 'Escape' && abierto !== null) {
			e.stopPropagation();
			cerrar();
		}
	}

	$effect(() => {
		page.url.href;
		cerrar();
	});
</script>

{#snippet icono(item: ItemBarra)}
	<svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{@html ICONOS[item.icono]}</svg>
	{#each item.avisos ?? [] as aviso, i (aviso.titulo)}
		<span class="bl-aviso" style="background:{aviso.color};top:{3 + i * 11}px" title={aviso.titulo}></span>
	{/each}
{/snippet}

{#snippet entrada(item: ItemBarra)}
	<!-- svelte-ignore a11y_no_static_element_interactions -->
	<div class="bl-item" onpointerenter={(e) => sobreIcono(e, item.id)} onpointermove={(e) => moverIcono(e, item.id)} onfocusin={(e) => abrir(item.id, e.currentTarget as HTMLElement)}>
		{#if item.href}
			<a href={item.href} class="bl-btn" class:activo={item.activo} class:abierto={abierto === item.id} aria-label={item.label} onclick={(e) => clickIcono(e, item)}>
				{@render icono(item)}
			</a>
		{:else}
			<button type="button" class="bl-btn" class:activo={item.activo} class:abierto={abierto === item.id} aria-label={item.label} aria-haspopup={item.hijos?.length ? 'menu' : undefined} aria-expanded={item.hijos?.length ? abierto === item.id : undefined} onclick={(e) => clickIcono(e, item)}>
				{@render icono(item)}
			</button>
		{/if}

		{#if abierto === item.id}
			<div class="bl-menu" class:solo-nombre={!item.hijos?.length} style="top:{topMenu}px" bind:this={menuEl} onpointerenter={entraMenu}>
				<div class="bl-titulo">{item.label}</div>
				{#each item.hijos ?? [] as h, i (i)}
					{#if 'texto' in h}
						<div class="bl-texto">{h.texto}</div>
					{:else if h.href}
						<a href={h.href} class="bl-op" class:activo={h.activo} onclick={cerrar}>{h.label}</a>
					{:else}
						<button
							type="button"
							class="bl-op"
							class:activo={h.activo}
							onclick={() => {
								cerrar();
								h.accion?.();
							}}>{h.label}</button
						>
					{/if}
				{/each}
			</div>
		{/if}
	</div>
{/snippet}

<!-- Los handlers del nav solo gestionan el cierre del desplegable (mouse, foco, Escape). -->
<!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
<nav class="bl" aria-label="Secciones" onpointerenter={entraBarra} onpointerleave={saleBarra} onfocusout={salidaDeFoco} onkeydown={tecla}>
	<a href="/" class="bl-logo" aria-label="Ir al POS"><img src="/Logos/logos_logo.png" alt="Logos" /></a>
	{#each arriba as item (item.id)}{@render entrada(item)}{/each}
	<div class="bl-espacio"></div>
	{#each abajo as item (item.id)}{@render entrada(item)}{/each}
</nav>

<style>
	.bl {
		/* Alto de cada botón: se achica en pantallas bajas para que entren los
		   14 sin scroll (con scroll los desplegables quedarían recortados). */
		--bl-alto: clamp(28px, calc((100vh - 70px) / 15), 42px);
		width: 56px;
		flex-shrink: 0;
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: 2px;
		padding: 8px 0;
		background: var(--color-primary-dark, #0f2a4a);
		position: relative;
		/* Mismo nivel que tenía la barra superior: por encima de los sticky de
		   las páginas, por debajo de modales y overlays. */
		z-index: 500;
	}
	.bl-logo {
		display: block;
		margin-bottom: 6px;
	}
	.bl-logo img {
		width: 28px;
		height: auto;
		display: block;
	}
	.bl-espacio {
		flex: 1;
	}
	/* Sin position: el desplegable se posiciona contra .bl, así offsetTop y top
	   hablan del mismo origen. */
	.bl-item {
		width: 100%;
		display: flex;
		justify-content: center;
	}
	.bl-btn {
		width: 44px;
		height: var(--bl-alto);
		display: flex;
		align-items: center;
		justify-content: center;
		border: none;
		border-radius: 8px;
		background: transparent;
		color: rgba(255, 255, 255, 0.66);
		cursor: pointer;
		padding: 0;
		position: relative;
	}
	.bl-btn:hover,
	.bl-btn.abierto {
		background: rgba(255, 255, 255, 0.12);
		color: #fff;
	}
	.bl-btn.activo {
		color: #fff;
		background: rgba(255, 255, 255, 0.1);
		box-shadow: inset 3px 0 0 var(--color-accent, #e8b94c);
	}
	.bl-btn:focus-visible {
		outline: 2px solid rgba(255, 255, 255, 0.7);
		outline-offset: -2px;
	}
	.bl-aviso {
		position: absolute;
		right: 5px;
		width: 8px;
		height: 8px;
		border-radius: 50%;
	}
	.bl-menu {
		position: absolute;
		left: 100%;
		min-width: 200px;
		background: #fff;
		border: 1px solid var(--borde-fuerte, #d9d4c8);
		border-radius: 0 8px 8px 0;
		box-shadow: 0 8px 24px rgba(0, 0, 0, 0.14);
		padding: 6px;
		display: flex;
		flex-direction: column;
	}
	.bl-menu.solo-nombre {
		min-width: 0;
	}
	.bl-titulo {
		font-size: 11px;
		font-weight: 700;
		text-transform: uppercase;
		letter-spacing: 0.5px;
		color: var(--neo-text-3, #9b9590);
		padding: 4px 10px;
		white-space: nowrap;
	}
	.bl-texto {
		font-size: 12px;
		color: var(--neo-text-3, #888);
		padding: 4px 10px;
		white-space: nowrap;
	}
	.bl-op {
		display: block;
		text-align: left;
		padding: 8px 10px;
		font-size: 13px;
		font-weight: 500;
		font-family: inherit;
		color: var(--neo-text-2, #444);
		text-decoration: none;
		white-space: nowrap;
		background: transparent;
		border: none;
		border-radius: 6px;
		cursor: pointer;
	}
	.bl-op:hover,
	.bl-op.activo {
		background: var(--primary-soft, rgba(22, 59, 102, 0.08));
		color: var(--color-primary, #163b66);
	}
</style>
