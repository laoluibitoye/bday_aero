/**
 * Talks to the AeroPaywall service's newsletter endpoints (subscription-service
 * src/newsletters), which own the FluentCRM connection:
 *
 *   GET  /public/newsletters            lists on offer + pop-up rules (cached 60s)
 *   POST /public/newsletters/subscribe  anonymous signup, add-only, needs the captcha token
 *   GET  /me/newsletters                the signed-in reader's real subscriptions
 *   PUT  /me/newsletters                set them (full wanted set)
 *
 * Shared by the bootstrap (index.js) and the lazily loaded UI (ui.js).
 */

const CONTEXT_ID = 'bd-newsletter-context';
const TOKEN_COOKIE = 'ap_access_token'; // the SDK's access-token cookie (sdk/src/token.ts)

/** The page context PHP prints (includes/service.php), or null when newsletters are off here. */
export function readContext() {
	const el = document.getElementById(CONTEXT_ID);
	if (!el) return null;
	try {
		const ctx = JSON.parse(el.textContent || 'null');
		return ctx && ctx.apiBaseUrl ? ctx : null;
	} catch (e) {
		return null;
	}
}

/** The error text from the service's envelope: `message` is a string, or `{ message }` for most errors. */
export function errorText(json, fallback) {
	const m = json && json.message;
	if (typeof m === 'string' && m) return m;
	if (m && typeof m.message === 'string') return m.message;
	if (m && Array.isArray(m.message) && m.message.length) return String(m.message[0]);
	return fallback;
}

async function call(url, init) {
	try {
		const res = await fetch(url, init);
		const json = await res.json().catch(() => null);
		return { ok: res.ok, status: res.status, json };
	} catch (e) {
		return { ok: false, status: 0, json: null };
	}
}

let configPromise = null;
/** Lists on offer + pop-up rules. One request per page, however many forms ask. */
export function getConfig(ctx) {
	if (!configPromise) {
		configPromise = call(ctx.apiBaseUrl + '/public/newsletters', { credentials: 'omit' }).then((r) => (r.ok && r.json ? r.json.data : null));
	}
	return configPromise;
}

function readCookie(name) {
	const match = document.cookie.split('; ').find((c) => c.startsWith(name + '='));
	return match ? decodeURIComponent(match.slice(name.length + 1)) : null;
}

/**
 * The signed-in reader's access token and its (unverified) claims, or null. Claims are only used
 * to decide what to show; the service checks the token itself on every call.
 */
export function readAuth() {
	const token = readCookie(TOKEN_COOKIE);
	if (!token) return null;
	try {
		const part = token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
		const binary = atob(part.padEnd(part.length + ((4 - (part.length % 4)) % 4), '='));
		const claims = JSON.parse(new TextDecoder().decode(Uint8Array.from(binary, (c) => c.charCodeAt(0))));
		if (claims.type === 'staff') return null;
		if (claims.exp && claims.exp * 1000 < Date.now()) return null;
		return { token, claims };
	} catch (e) {
		return null;
	}
}

let readerPromise = null;
/** The reader's newsletters (GET /me/newsletters), or null when it can't be read right now. */
export function getReader(ctx, auth) {
	if (!readerPromise) {
		readerPromise = call(ctx.apiBaseUrl + '/me/newsletters', {
			credentials: 'omit',
			headers: { authorization: 'Bearer ' + auth.token },
		}).then((r) => (r.ok && r.json ? r.json.data : null));
	}
	return readerPromise;
}

/** Anonymous signup. Resolves { ok, message, doubleOptIn }. */
export async function subscribe(ctx, body) {
	const r = await call(ctx.apiBaseUrl + '/public/newsletters/subscribe', {
		method: 'POST',
		credentials: 'omit',
		headers: { 'content-type': 'application/json' },
		body: JSON.stringify(body),
	});
	if (r.ok) return { ok: true, doubleOptIn: Boolean(r.json && r.json.data && r.json.data.doubleOptIn) };
	const fallback = r.status === 0 ? 'Couldn’t connect. Check your connection and try again.' : 'Something went wrong. Please try again.';
	return { ok: false, message: errorText(r.json, fallback) };
}

/**
 * Sets the signed-in reader's newsletters to exactly `listIds` (offered lists only). `includesPaused`:
 * the form shows paused subscriber-only newsletters, so one left out is forgotten. Forms that don't
 * show them (the pop-up, the end-of-article box) leave it off, and paused newsletters are kept.
 */
export async function saveReader(ctx, auth, listIds, includesPaused = false) {
	const r = await call(ctx.apiBaseUrl + '/me/newsletters', {
		method: 'PUT',
		credentials: 'omit',
		headers: { 'content-type': 'application/json', authorization: 'Bearer ' + auth.token },
		body: JSON.stringify(includesPaused ? { listIds, includesPaused: true } : { listIds }),
	});
	if (r.ok && r.json) {
		readerPromise = Promise.resolve(r.json.data);
		return { ok: true, state: r.json.data };
	}
	return { ok: false, message: errorText(r.json, r.status === 0 ? 'Couldn’t connect. Check your connection and try again.' : 'Your newsletters couldn’t be saved. Please try again.') };
}

// ---------------------------------------------------------------- pop-up memory (this browser)

const STORE_KEY = 'bd_nl_popup';
const ARTICLES_KEY = 'bd_nl_articles';

export function readStore() {
	try {
		return JSON.parse(localStorage.getItem(STORE_KEY) || '{}') || {};
	} catch (e) {
		return {};
	}
}

export function writeStore(patch) {
	try {
		localStorage.setItem(STORE_KEY, JSON.stringify(Object.assign(readStore(), patch)));
	} catch (e) {
		/* storage blocked: the pop-up just can't remember */
	}
}

/**
 * Lists this browser has signed up for. Anonymous readers have no account to look up, so this is
 * how an end-of-article form for a newsletter they already joined stays hidden.
 */
export function rememberedLists() {
	const ids = readStore().lists;
	return new Set(Array.isArray(ids) ? ids.map(Number) : []);
}

export function rememberLists(ids) {
	const all = rememberedLists();
	ids.forEach((id) => all.add(Number(id)));
	writeStore({ lists: Array.from(all) });
}

/** Articles opened in this visit (this tab session), counting the current one. */
export function articleCount(bump) {
	try {
		let n = Number(sessionStorage.getItem(ARTICLES_KEY) || 0);
		if (bump) {
			n += 1;
			sessionStorage.setItem(ARTICLES_KEY, String(n));
		}
		return n;
	} catch (e) {
		return bump ? 1 : 0;
	}
}
