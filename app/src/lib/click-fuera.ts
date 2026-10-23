// Acción de Svelte: llama a `cb` cuando el usuario hace un click DIRECTO fuera
// del nodo (para cerrar un desplegable). "Directo" = el botón se presionó Y se
// soltó fuera del nodo. Un arrastre que empieza adentro (ej. seleccionar texto
// de un input del panel) y termina afuera NO cuenta: el navegador igual
// dispara `click` en el ancestro común de ambos puntos, que está afuera, así
// que mirar solo `click.target` cerraba el panel por error.
//
// Uso: <div use:clickFuera={() => (abierto = false)}>…</div>
// Poné la acción en el contenedor que incluye al botón que abre el panel —
// así el click sobre ese botón cuenta como "adentro" y su propio toggle
// decide, sin pelearse con el cierre.

export function clickFuera(node: HTMLElement, cb: () => void) {
	let cbActual = cb;
	let bajoFuera = false;
	let sueltoFuera = false;

	const esFuera = (t: EventTarget | null) => !(t instanceof Node) || !node.contains(t);

	const alPresionar = (e: PointerEvent) => {
		bajoFuera = esFuera(e.target);
		sueltoFuera = false;
	};
	const alSoltar = (e: PointerEvent) => {
		sueltoFuera = esFuera(e.target);
	};
	const alClickear = (e: MouseEvent) => {
		// detail === 0: click sin puntero (Enter/Espacio sobre un botón) — no hay
		// presionar/soltar que cruzar, alcanza con mirar dónde cayó.
		const directoFuera = e.detail === 0 ? esFuera(e.target) : bajoFuera && sueltoFuera && esFuera(e.target);
		bajoFuera = false;
		sueltoFuera = false;
		if (directoFuera) cbActual();
	};

	// Captura: que un stopPropagation() en otro lado no deje el panel abierto.
	document.addEventListener('pointerdown', alPresionar, true);
	document.addEventListener('pointerup', alSoltar, true);
	document.addEventListener('click', alClickear, true);

	return {
		update(nuevo: () => void) {
			cbActual = nuevo;
		},
		destroy() {
			document.removeEventListener('pointerdown', alPresionar, true);
			document.removeEventListener('pointerup', alSoltar, true);
			document.removeEventListener('click', alClickear, true);
		}
	};
}
