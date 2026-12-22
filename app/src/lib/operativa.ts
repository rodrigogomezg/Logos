// Port de las funciones cajaOperativaId/sucursalActivaId/depositoActivoId/
// tieneMultiSucursal de pos/auth.js. Mismo contrato sessionStorage (por
// pestaña, no por localStorage) para que conviva sin fricción con páginas
// legacy todavía no migradas que leen/escriben las mismas claves.
import { writable } from 'svelte/store';
import { leerSesion, guardarSesion, puede, type Sesion } from './session';
import { apiUrl } from './api';

const CLAVE_CAJA_OV = 'logos_caja_override';
const CLAVE_SUCURSAL_OV = 'logos_sucursal_override';

export function cajaOperativaId(): number | null {
	const s = leerSesion();
	if (!s) return null;
	if (!puede('cajas_todas')) return s.caja_id;
	const ov = sessionStorage.getItem(CLAVE_CAJA_OV);
	return ov ? Number(ov) : s.caja_id;
}

export function sucursalActivaId(): number | null {
	const s = leerSesion();
	if (!s) return null;
	const ov = sessionStorage.getItem(CLAVE_SUCURSAL_OV);
	return ov ? Number(ov) : (s.sucursal_id || 1);
}

export function depositoActivoId(): number | null {
	const s = leerSesion();
	return s ? s.deposito_id || 1 : null;
}

// La UI multisucursal (selector, filtros) depende del MODO, no de cuántas
// sucursales hay: una instalación de una sola sucursal con una segunda
// sucursal heredada (wizard viejo) no tiene que ver ningún cambio.
export function tieneMultiSucursal(s: Sesion | null): boolean {
	return !!s?.multisucursal && Array.isArray(s?.sucursales) && s.sucursales.length > 1;
}

// ¿La sucursal activa está desactivada? (se consulta, no se opera)
export function sucursalActivaInactiva(): boolean {
	const s = leerSesion();
	if (!s?.multisucursal) return false;
	const id = sucursalActivaId();
	return s.sucursales?.find((x) => x.id === id)?.activo === false;
}

// Igual que pos/auth.js: al cambiar de sucursal desde el selector, se
// despacha el mismo CustomEvent en window — páginas legacy conviviendo en la
// misma sesión/pestaña (poco común pero posible durante la migración) siguen
// reaccionando igual que hoy. Además se avisa al servidor (sucursal activa
// de la sesión, usada para la bitácora y operaciones sin caja).
export function setSucursalActiva(sucursalId: number): void {
	sessionStorage.setItem(CLAVE_SUCURSAL_OV, String(sucursalId));
	void fijarSucursalEnServidor(sucursalId);
	window.dispatchEvent(new CustomEvent('sucursal-changed', { detail: { sucursal_id: sucursalId } }));
}

// Rol y permisos efectivos en una sucursal (multisucursal, Fase 4).
export type EfectivoSucursal = {
	rol: 'admin' | 'user';
	permisos: Record<string, boolean> | null;
	superadmin: boolean;
};

/**
 * Fija la sucursal activa de la sesión en el servidor. Devuelve el rol y los
 * permisos efectivos ahí (modo multi), true si el servidor no los manda
 * (modo apagado) o null si falló.
 */
export async function fijarSucursalEnServidor(sucursalId: number, token?: string): Promise<EfectivoSucursal | true | null> {
	const t = token ?? leerSesion()?.token;
	if (!t) return null;
	try {
		const res = await fetch(apiUrl('/usuarios/sesion-sucursal'), {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-Auth-Token': t },
			body: JSON.stringify({ sucursal_id: sucursalId })
		});
		if (!res.ok) return null;
		const d = await res.json();
		if (d && (d.rol === 'admin' || d.rol === 'user')) {
			return { rol: d.rol, permisos: d.permisos ?? null, superadmin: !!d.superadmin };
		}
		return true;
	} catch {
		return null;
	}
}

/**
 * Cambio de sucursal desde el nav (Fase 4, decisión L4): el que llama ya
 * pidió confirmación. Fija la sucursal en el servidor, actualiza rol y
 * permisos de la sesión, libera las reservas del carrito en curso y pasa a
 * una caja de la sucursal nueva. Después el que llama recarga el POS, lo
 * que descarta la venta en curso. false = el servidor no lo permitió.
 */
export async function cambiarSucursal(sucursalId: number): Promise<boolean> {
	const s = leerSesion();
	if (!s) return false;
	const ef = await fijarSucursalEnServidor(sucursalId);
	if (ef === null) return false;

	// Reservas de stock del carrito actual: el carrito se descarta.
	const carrito = sessionStorage.getItem('logos_carrito_id');
	if (carrito) {
		try {
			await fetch(apiUrl(`/reservas/${encodeURIComponent(carrito)}`), { method: 'DELETE', headers: { 'X-Auth-Token': s.token } });
		} catch {
			/* vencen solas */
		}
		sessionStorage.removeItem('logos_carrito_id');
	}

	// Caja de la sucursal nueva: la primera de venta a la que tenga acceso.
	try {
		const r = await fetch(apiUrl('/cajas'), { headers: { 'X-Auth-Token': s.token } });
		if (r.ok) {
			const cajas: { id: number; nombre: string; tipo: string; activo: boolean; sucursal_id: number | null }[] = await r.json();
			const deSuc = cajas.filter((c) => c.activo && (c.sucursal_id ?? 1) === sucursalId);
			const caja = deSuc.find((c) => c.tipo === 'venta') ?? deSuc[0];
			if (caja) {
				s.caja_id = caja.id;
				s.caja_nombre = caja.nombre;
			}
		}
	} catch {
		/* se queda con la caja actual; el servidor valida igual */
	}

	if (ef !== true) {
		s.rol = ef.rol;
		s.permisos = ef.permisos ?? {};
		s.superadmin = ef.superadmin;
	}
	s.sucursal_id = sucursalId;
	s.deposito_id = s.sucursales?.find((x) => x.id === sucursalId)?.deposito_principal_id ?? s.deposito_id;
	guardarSesion(s);
	sessionStorage.removeItem(CLAVE_CAJA_OV);
	sessionStorage.setItem(CLAVE_SUCURSAL_OV, String(sucursalId));
	return true;
}

// ── PC fija a una sucursal ──────────────────────────────────────────────
// Decisión 15/12/2026: en modo multisucursal cada PC queda fija a una
// sucursal por defecto (la de la primera caja con la que se inició sesión
// en ella). El admin la puede cambiar o dejar la PC "libre" para moverse
// entre sucursales. Es una guía de uso por equipo, no un control de
// seguridad: el acceso real lo valida el servidor contra el usuario.
const CLAVE_PC_SUCURSAL = 'logos_pc_sucursal';
const LIBRE = 'libre';

/** Sucursal a la que está fija esta PC; null = sin fijar todavía o libre. */
export function sucursalDePc(): number | null {
	try {
		const v = localStorage.getItem(CLAVE_PC_SUCURSAL);
		if (!v || v === LIBRE) return null;
		const n = Number(v);
		return Number.isFinite(n) && n > 0 ? n : null;
	} catch {
		return null;
	}
}

export function pcLibre(): boolean {
	try {
		return localStorage.getItem(CLAVE_PC_SUCURSAL) === LIBRE;
	} catch {
		return false;
	}
}

export function pcSinConfigurar(): boolean {
	try {
		return localStorage.getItem(CLAVE_PC_SUCURSAL) === null;
	} catch {
		return false;
	}
}

/** id = fijar a esa sucursal; null = dejar la PC libre. */
export function fijarSucursalPc(id: number | null): void {
	try {
		localStorage.setItem(CLAVE_PC_SUCURSAL, id === null ? LIBRE : String(id));
	} catch {
		// sin storage: la PC queda sin fijar, que es lo mismo que libre
	}
}

export function setCajaOperativa(cajaId: number, cajaIdDeLogin: number): void {
	if (cajaId === cajaIdDeLogin) {
		sessionStorage.removeItem(CLAVE_CAJA_OV);
	} else {
		sessionStorage.setItem(CLAVE_CAJA_OV, String(cajaId));
	}
	window.dispatchEvent(new CustomEvent('caja-changed', { detail: { caja_id: cajaId } }));
}

// ── Filtros de reportes por sucursal / caja (multisucursal, Fase 5) ──
// Listas para los selectores de filtro. Vacías con el modo apagado o con una
// sola sucursal: ahí la pantalla no muestra el selector (queda como antes).
// El servidor ya recorta cada lista a lo que el usuario puede ver.
export type OpcionFiltro = { id: number; nombre: string; sucursal_id?: number | null };

export async function sucursalesParaFiltro(): Promise<OpcionFiltro[]> {
	const s = leerSesion();
	if (!s?.multisucursal) return [];
	try {
		const r = await fetch(apiUrl('/sucursales'), { headers: { 'X-Auth-Token': s.token } });
		if (!r.ok) return [];
		const d = await r.json();
		const lista: OpcionFiltro[] = (Array.isArray(d) ? d : d.sucursales || []).map((x: OpcionFiltro) => ({ id: x.id, nombre: x.nombre }));
		return lista.length > 1 ? lista : [];
	} catch {
		return [];
	}
}

export async function cajasParaFiltro(): Promise<OpcionFiltro[]> {
	const s = leerSesion();
	if (!s) return [];
	try {
		const r = await fetch(apiUrl('/cajas'), { headers: { 'X-Auth-Token': s.token } });
		if (!r.ok) return [];
		const d: (OpcionFiltro & { activo?: boolean | number })[] = await r.json();
		return d.filter((c) => c.activo !== false && c.activo !== 0).map((c) => ({ id: c.id, nombre: c.nombre, sucursal_id: c.sucursal_id ?? 1 }));
	} catch {
		return [];
	}
}

// Nombres de la caja y la sucursal en las que se está operando, para mostrarlos
// en pantalla (el POS). Los publica el layout, que es quien tiene las listas;
// la barra lateral solo muestra iconos.
export const contextoOperativo = writable<{ caja: string; sucursal: string }>({ caja: '', sucursal: '' });
