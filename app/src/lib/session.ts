// Mismo contrato que pos/auth.js — el objeto que se guarda acá en
// localStorage bajo la clave "logos_sesion" tiene que tener EXACTAMENTE esta
// forma, byte a byte, para que las páginas legacy sin migrar (que leen este
// mismo storage) sigan autenticando durante la convivencia SvelteKit+MPA.
// Ver pos/login.html::iniciarSesion() para la fuente de verdad original.

export interface Sucursal {
	id: number;
	nombre: string;
	nombre_fantasia: string | null;
	deposito_principal_id: number | null;
	// false = sucursal desactivada: se puede consultar, no operar.
	// Ausente en sesiones guardadas antes de la Fase 1 multisucursal.
	activo?: boolean;
	// Multisucursal (Fase 4): rol del usuario en esa sucursal (lo manda el login).
	rol?: 'admin' | 'user';
}

export interface Sesion {
	usuario_id: number;
	nombre: string;
	rol: 'admin' | 'user';
	permisos: Record<string, boolean>;
	caja_id: number;
	caja_nombre: string;
	sucursales: Sucursal[];
	sucursal_id: number;
	deposito_id: number;
	token: string;
	// Modo multisucursal encendido (configuracion.multisucursal). Ausente o
	// false = instalación de una sola sucursal: la UI se comporta como siempre.
	multisucursal?: boolean;
	// Multisucursal (Fase 4): administrador general de la empresa. En ese
	// modo 'rol'/'permisos' son los EFECTIVOS en la sucursal activa
	// ('admin' = superadmin o admin de esa sucursal).
	superadmin?: boolean;
}

import { leerJSON, guardarJSON } from './storage';

const CLAVE = 'logos_sesion';

export function leerSesion(): Sesion | null {
	const s = leerJSON<Partial<Sesion>>(CLAVE);
	if (!s || !s.usuario_id || !s.caja_id || !s.token) return null;
	return s as Sesion;
}

export function guardarSesion(s: Sesion): void {
	guardarJSON(CLAVE, s);
}

// La lista de sucursales del nav (app/src/routes/(app)/+layout.svelte) sale
// de sesion.sucursales, cacheada en localStorage solo al loguearse — crear/
// editar/eliminar una sucursal desde Configuración no la tocaba, así que una
// sucursal borrada seguía apareciendo en el nav hasta el próximo login (caso
// real 14/08/2026). Configuración llama esto después de cualquier cambio a
// sucursales; el evento 'logos:sesion-actualizada' es lo que le avisa al
// layout (ya montado, con su propio $state fijado una sola vez en onMount)
// que tiene que releer la sesión.
export function actualizarSucursalesSesion(sucursales: Sucursal[]): void {
	const s = leerSesion();
	if (!s) return;
	// El rol por sucursal solo lo manda el login: se conserva al refrescar.
	const rolPrevio = new Map((s.sucursales ?? []).map((x) => [x.id, x.rol]));
	s.sucursales = sucursales.map((x) => (x.rol || !rolPrevio.get(x.id) ? x : { ...x, rol: rolPrevio.get(x.id) }));
	if (!sucursales.find((x) => x.id === s.sucursal_id)) {
		s.sucursal_id = sucursales[0]?.id ?? s.sucursal_id;
	}
	guardarSesion(s);
	window.dispatchEvent(new CustomEvent('logos:sesion-actualizada'));
}

// Superadmin: con el modo apagado, cualquier admin (no hay otro nivel).
export function esSuperadmin(): boolean {
	const s = leerSesion();
	if (!s) return false;
	if (!s.multisucursal) return s.rol === 'admin';
	return !!s.superadmin;
}

export function limpiarSesion(): void {
	localStorage.removeItem(CLAVE);
}

// Igual que el logout de pos/auth.js: invalida la sesión en el servidor
// antes de limpiar la local. A diferencia del 401-handler de api.ts (que
// limpia sin avisar al backend porque el 401 YA significa "esta sesión no
// sirve más"), un logout explícito del usuario sí tiene que avisarle al
// servidor. Tolerante a fallos de red — igual limpia local y redirige.
export async function cerrarSesion(): Promise<void> {
	const s = leerSesion();
	if (s) {
		try {
			// API_BASE hardcodeado acá (no importado de api.ts) para evitar un
			// import circular — api.ts ya importa de este archivo.
			await fetch('/Logos/api/usuarios/logout', {
				method: 'POST',
				headers: { 'X-Auth-Token': s.token }
			});
		} catch {
			// sin conexión — no bloquear el logout local por esto
		}
	}
	limpiarSesion();
}

export function nombreDispositivo(): string | null {
	try {
		return localStorage.getItem('logos_device_name');
	} catch {
		return null;
	}
}

export function puede(permiso: string): boolean {
	const s = leerSesion();
	if (!s) return false;
	return s.rol === 'admin' || !!s.permisos?.[permiso];
}
