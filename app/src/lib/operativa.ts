// Port de las funciones cajaOperativaId/sucursalActivaId/depositoActivoId/
// tieneMultiSucursal de pos/auth.js. Mismo contrato sessionStorage (por
// pestaña, no por localStorage) para que conviva sin fricción con páginas
// legacy todavía no migradas que leen/escriben las mismas claves.
import { leerSesion, puede, type Sesion } from './session';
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

export async function fijarSucursalEnServidor(sucursalId: number, token?: string): Promise<boolean> {
	const t = token ?? leerSesion()?.token;
	if (!t) return false;
	try {
		const res = await fetch(apiUrl('/usuarios/sesion-sucursal'), {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-Auth-Token': t },
			body: JSON.stringify({ sucursal_id: sucursalId })
		});
		return res.ok;
	} catch {
		return false;
	}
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
