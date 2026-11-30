/**
 * Newsletter forms and the signup pop-up. Loaded on demand by index.js.
 *
 * Three ways in:
 * - openPopup(): the signup modal (console → Newsletters → Signup pop-up).
 * - mountInline() on [data-bday-newsletters="page"]: the /newsletter-opt-in/ page.
 * - mountInline() on [data-bday-newsletters="inline"]: the in-article "More from our … column"
 *   box, and [data-bday-newsletters="shortcode"] for [fluentcrm_remote_form].
 *
 * Anonymous readers sign up through POST /public/newsletters/subscribe. It only ever adds lists,
 * needs the captcha when one is configured, and answers the same way for known and unknown
 * addresses. Signed-in readers go through their own subscriptions (PUT /me/newsletters).
 */
import { getReader, readAuth, rememberLists, rememberedLists, saveReader, subscribe, writeStore } from './api.js';

const ACCENT = '#E30613';
let stylesAdded = false;

function addStyles() {
	if (stylesAdded) return;
	stylesAdded = true;
	const css = `
.bd-nlp{position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(17,17,17,.55);opacity:0;transition:opacity .2s ease;font-family:var(--font-ui,'Inter',-apple-system,'Segoe UI',Helvetica,Arial,sans-serif)}
.bd-nlp.is-open{opacity:1}
.bd-nlp__card{position:relative;width:100%;max-width:640px;max-height:calc(100vh - 32px);overflow:auto;box-sizing:border-box;background:#fff;color:#111;border-top:4px solid ${ACCENT};border-radius:4px;box-shadow:0 24px 60px rgba(0,0,0,.28);transform:translateY(10px);transition:transform .2s ease;text-align:left}
.bd-nlp.is-open .bd-nlp__card{transform:none}
.bd-nlp__body{padding:36px 40px 28px}
.bd-nlp__close{position:absolute;top:14px;right:14px;display:flex;align-items:center;justify-content:center;width:40px;height:40px;padding:0;border:0;border-radius:50%;background:transparent;color:#333;cursor:pointer}
.bd-nlp__close:hover{background:#f3f3f3}
.bd-nlp__close:focus-visible{outline:2px solid ${ACCENT};outline-offset:2px}
.bd-nlp__eyebrow{margin:0 44px 10px 0;font-size:.75rem;line-height:1.3;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:${ACCENT}}
.bd-nlp__title{margin:0 44px 10px 0;font-family:'Newsreader',Georgia,'Times New Roman',serif;font-size:1.95rem;line-height:1.18;font-weight:700;letter-spacing:-.01em;color:#111}
.bd-nlp__desc{margin:0 0 22px;font-size:1rem;line-height:1.5;color:#444}
.bd-nlp .bd-nl-lists{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:0 0 22px}
.bd-nlp .bd-nl-item{gap:12px;padding:14px 16px;border:1px solid #dedede;border-radius:3px;transition:border-color .15s ease,background-color .15s ease}
.bd-nlp .bd-nl-item:hover{border-color:#bdbdbd}
.bd-nlp .bd-nl-item:has(input:checked){border-color:${ACCENT};background:#FEF2F2;box-shadow:none}
.bd-nlp .bd-nl-item input{-webkit-appearance:none;appearance:none;display:grid;place-content:center;width:16px;height:16px;margin:2px 0 0;border:1.5px solid #8f8f8f;border-radius:3px;background:#fff;cursor:pointer}
.bd-nlp .bd-nl-item input::before{content:'';width:8px;height:4px;margin-top:-2px;border-left:2px solid #111;border-bottom:2px solid #111;transform:rotate(-45deg) scale(0);transition:transform .1s ease}
.bd-nlp .bd-nl-item input:checked{border-color:#111}
.bd-nlp .bd-nl-item input:focus-visible{outline:none}
.bd-nlp .bd-nl-item input:checked::before{transform:rotate(-45deg) scale(1)}
.bd-nlp .bd-nl-item__name{font-size:.92rem;line-height:1.35;color:#111}
.bd-nlp .bd-nl-item__about{margin-top:4px;font-size:.82rem;line-height:1.45;color:#555}
.bd-nlp__label{display:block;margin:0 0 8px;font-size:.82rem;font-weight:600;color:#111}
.bd-nlp__row{display:flex;gap:10px;align-items:stretch}
.bd-nlp__row .bd-nl-email{flex:1 1 auto;min-width:0;height:48px;padding:0 14px;border:1px solid #bdbdbd;border-radius:3px}
.bd-nlp__row .bd-nl-email::placeholder{color:#9a9a9a}
.bd-nlp__row .bd-nl-email:focus{border-color:#111;box-shadow:0 0 0 1px #111}
.bd-nlp__row .bd-nl-btn{flex:none;width:auto;min-height:48px;margin:0;padding:0 24px;border-radius:3px;font-size:.95rem;white-space:nowrap}
.bd-nlp__row .bd-nl-signedin{flex:1 1 auto;align-self:center;margin:0}
.bd-nlp__foot{display:flex;align-items:baseline;justify-content:space-between;gap:16px;margin-top:20px}
.bd-nlp__foot .bd-nl-fine{margin:0;font-size:.8rem;color:#555}
.bd-nlp__more{flex:none;font-size:.8rem;font-weight:700;color:#111;text-decoration:underline;text-underline-offset:3px}
.bd-nlp__more:hover{color:${ACCENT}}
.bd-nlp__upsell{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:22px 40px;background:#F5F3EF;border-top:1px solid #ebe7e0}
.bd-nlp__upsell-title{display:block;margin:0;font-size:.95rem;line-height:1.35;font-weight:700;color:#111}
.bd-nlp__upsell-text{margin:3px 0 0;font-size:.82rem;line-height:1.45;color:#555}
.bd-nlp__upsell-btn{flex:none;display:inline-flex;align-items:center;min-height:44px;box-sizing:border-box;padding:0 18px;border:1.5px solid #111;border-radius:3px;background:#fff;color:#111;font-size:.88rem;font-weight:700;text-decoration:none;white-space:nowrap}
.bd-nlp__upsell-btn:hover{background:#111;color:#fff}
.bd-nlp .bd-nl-done{padding:44px 40px 36px}
.bd-nlp .bd-nl-btn{border-radius:3px}
/* The Typography add-on forces the site's heading/body fonts (and an optional link colour) onto every
   h1-h6, p and a with !important. The pop-up keeps its own type: these out-rank those rules. */
.bd-nlp .bd-nlp__card p,.bd-nlp .bd-nlp__card span,.bd-nlp .bd-nlp__card strong,.bd-nlp .bd-nlp__card label,.bd-nlp .bd-nlp__card a,.bd-nlp .bd-nlp__card button,.bd-nlp .bd-nlp__card input{font-family:var(--font-ui,'Inter',-apple-system,'Segoe UI',Helvetica,Arial,sans-serif)!important}
.bd-nlp .bd-nlp__card .bd-nlp__title{font-family:'Newsreader',Georgia,'Times New Roman',serif!important}
.bd-nlp .bd-nlp__card .bd-nlp__more,.bd-nlp .bd-nlp__card .bd-nlp__upsell-btn{color:#111!important}
.bd-nlp .bd-nlp__card .bd-nlp__more:hover{color:${ACCENT}!important}
.bd-nlp .bd-nlp__card .bd-nlp__upsell-btn:hover{color:#fff!important}
.bd-nlp .bd-nlp__card .bd-nl-fine a{color:inherit!important}
@media (max-width:600px){.bd-nlp{align-items:flex-end;padding:0}.bd-nlp__card{max-width:none;max-height:90vh;border-radius:12px 12px 0 0}.bd-nlp__body{padding:26px 18px 20px}.bd-nlp__close{top:8px;right:8px}.bd-nlp__eyebrow{font-size:.68rem}.bd-nlp__title{font-size:1.45rem}.bd-nlp__desc{margin-bottom:16px;font-size:.92rem}.bd-nlp .bd-nl-lists{grid-template-columns:1fr;gap:6px;margin-bottom:18px}.bd-nlp .bd-nl-item{align-items:center;padding:12px 14px}.bd-nlp .bd-nl-item input{margin:0}.bd-nlp .bd-nl-item__about{display:none}.bd-nlp__foot{flex-direction:column;align-items:flex-start;gap:10px;margin-top:16px}.bd-nlp__upsell{flex-direction:column;align-items:flex-start;gap:12px;padding:18px 18px calc(18px + env(safe-area-inset-bottom))}.bd-nlp__card:not(:has(.bd-nlp__upsell)) .bd-nlp__body{padding-bottom:calc(20px + env(safe-area-inset-bottom))}.bd-nlp .bd-nl-done{padding:36px 18px calc(28px + env(safe-area-inset-bottom))}}
@media (max-width:420px){.bd-nlp__row{flex-direction:column}.bd-nlp__row .bd-nl-btn{width:100%}}
@media (prefers-reduced-motion:reduce){.bd-nlp,.bd-nlp__card,.bd-nlp .bd-nl-item,.bd-nlp .bd-nl-item input::before{transition:none}}
.bd-nl-sr{position:absolute!important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
.bd-nl-lists{display:flex;flex-direction:column;gap:8px;margin:0 0 14px;padding:0;border:0;min-width:0}
.bd-nl-item{display:flex;gap:10px;align-items:flex-start;padding:10px 12px;border:1px solid #e3e3e3;border-radius:10px;cursor:pointer;background:#fff}
.bd-nl-item:has(input:checked){border-color:${ACCENT};box-shadow:0 0 0 1px ${ACCENT}}
.bd-nl-item:has(input:focus-visible){outline:2px solid ${ACCENT};outline-offset:2px}
.bd-nl-item input{flex:none;width:18px;height:18px;margin:2px 0 0;accent-color:${ACCENT}}
.bd-nl-item__name{display:block;font-weight:700;font-size:.95rem;color:#1a1a1a}
.bd-nl-item__meta{display:block;margin-top:1px;font-size:.7rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#777}
.bd-nl-item__about{display:block;margin-top:2px;font-size:.85rem;line-height:1.4;color:#555}
.bd-nl-email{display:block;width:100%;box-sizing:border-box;padding:12px 14px;border:1.5px solid #cbd5e1;border-radius:10px;background:#fff;color:#1a1a1a;font-size:16px}
.bd-nl-email:focus{border-color:${ACCENT};outline:none}
.bd-nl-btn{display:block;width:100%;margin-top:10px;padding:13px 16px;border:0;border-radius:10px;background:${ACCENT};color:#fff;font-size:1rem;font-weight:700;cursor:pointer}
.bd-nl-btn:hover{filter:brightness(.92)}
.bd-nl-btn[disabled]{opacity:.6;cursor:default;filter:none}
.bd-nl-signedin{margin:0 0 4px;font-size:.88rem;color:#555}
.bd-nl-signedin strong{color:#1a1a1a}
.bd-nl-captcha{margin-top:10px}
.bd-nl-captcha:empty{display:none}
.bd-nl-msg{margin:10px 0 0;font-size:.85rem;line-height:1.45}
.bd-nl-msg:empty{display:none}
.bd-nl-msg.is-error{color:#b91c1c}
.bd-nl-msg.is-success{color:#166534}
.bd-nl-fine{margin:12px 0 0;font-size:.75rem;line-height:1.45;color:#777}
.bd-nl-fine a{color:inherit;text-decoration:underline}
.bd-nl-done{padding:8px 0 4px;text-align:center}
.bd-nl-done__icon{display:inline-flex;align-items:center;justify-content:center;width:48px;height:48px;margin-bottom:10px;border-radius:50%;background:#ecfdf3;color:#166534;font-size:24px}
.bd-nl-badge{display:inline-block;margin-left:6px;padding:1px 8px;border-radius:999px;background:#fef3c7;color:#92400e;font-family:system-ui,sans-serif;font-size:.68rem;font-weight:700;letter-spacing:0;text-transform:none;vertical-align:2px}
.bday-newsletter-opt-in__card{cursor:pointer}
.bday-newsletter-opt-in__card.is-locked{cursor:default;background:#fafafa}
.bday-newsletter-opt-in__card.is-locked .bday-newsletter-opt-in__checkbox{opacity:.45}
.bd-nl-lock{display:block;margin-top:8px;font-size:.85rem;line-height:1.45;color:#555}
.bd-nl-lock a{font-weight:700;color:${ACCENT}}
.bd-nl-badge.is-paused{background:#e0e7ff;color:#3730a3}
.bday-newsletter-opt-in__card:has(input:focus-visible){outline:2px solid ${ACCENT};outline-offset:2px}
.bday-newsletter-opt-in__cadence{display:block;margin:-4px 0 8px;font-size:.72rem;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:#777}
.bd-nl-status{max-width:640px;margin:0 auto 20px;padding:10px 14px;border-radius:10px;font-size:.88rem;line-height:1.5;text-align:center;background:#fffbeb;border:1px solid #fde68a;color:#92400e}
`;
	const style = document.createElement('style');
	style.id = 'bd-newsletter-styles';
	style.textContent = css;
	document.head.appendChild(style);
}

// ------------------------------------------------------------------- small DOM helpers

function el(tag, attrs, ...children) {
	const node = document.createElement(tag);
	for (const [key, value] of Object.entries(attrs || {})) {
		if (value === undefined || value === null || value === false) continue;
		if (key === 'class') node.className = value;
		else if (key === 'text') node.textContent = value;
		else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
		else node.setAttribute(key, value === true ? '' : String(value));
	}
	for (const child of children) if (child) node.append(child);
	return node;
}

function showMessage(node, text, kind) {
	node.textContent = text || '';
	node.className = 'bd-nl-msg' + (kind ? ' is-' + kind : '');
}

function validEmail(value) {
	return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
}

/** A checkbox row for one newsletter, for the pop-up and compact forms. */
function listItem(list, checked) {
	return el(
		'label',
		{ class: 'bd-nl-item' },
		el('input', { type: 'checkbox', name: 'listIds', value: list.id, checked: checked }),
		el(
			'span',
			null,
			el('span', { class: 'bd-nl-item__name', text: list.title }),
			list.cadence ? el('span', { class: 'bd-nl-item__meta', text: list.cadence }) : null,
			list.description ? el('span', { class: 'bd-nl-item__about', text: list.description }) : null,
		),
	);
}

function checkedIds(root) {
	return Array.from(root.querySelectorAll('input[name="listIds"]:checked')).map((i) => Number(i.value));
}

// --------------------------------------------------------------------------- captcha

const CAPTCHA_SRC = {
	turnstile: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
	recaptcha: 'https://www.google.com/recaptcha/api.js?render=explicit',
};

function loadScript(provider) {
	const id = 'bd-nl-captcha-' + provider;
	if (document.getElementById(id) || (provider === 'turnstile' ? window.turnstile : window.grecaptcha && window.grecaptcha.render)) return Promise.resolve();
	return new Promise((resolve) => {
		const s = el('script', { id, src: CAPTCHA_SRC[provider], async: true, defer: true });
		s.onload = () => resolve();
		s.onerror = () => resolve();
		document.head.appendChild(s);
	});
}

function waitFor(check, ms) {
	return new Promise((resolve) => {
		const start = Date.now();
		(function tick() {
			if (check()) return resolve(true);
			if (Date.now() - start > ms) return resolve(false);
			setTimeout(tick, 100);
		})();
	});
}

/**
 * Renders the captcha into `box` and returns { token(), reset() }. Without a configured captcha
 * token() is always '' and the service doesn't ask for one.
 */
async function mountCaptcha(box, captcha) {
	const none = (enabled) => ({ token: () => '', waitForToken: () => Promise.resolve(''), reset: () => undefined, enabled });
	if (!captcha || !captcha.siteKey) return none(false);
	await loadScript(captcha.provider);
	if (captcha.provider === 'turnstile') {
		if (!(await waitFor(() => window.turnstile && window.turnstile.render, 8000))) return none(true);
		let value = '';
		let waiters = [];
		const id = window.turnstile.render(box, {
			sitekey: captcha.siteKey,
			// Invisible unless Cloudflare wants the reader to tick a box; then it appears above the button.
			appearance: 'interaction-only',
			callback: (t) => {
				value = t;
				waiters.forEach((resolve) => resolve(t));
				waiters = [];
			},
			'expired-callback': () => (value = ''),
		});
		return {
			token: () => value,
			// The background check takes a second or two; a fast reader shouldn't get an error for that.
			waitForToken: (ms) =>
				value
					? Promise.resolve(value)
					: new Promise((resolve) => {
							waiters.push(resolve);
							setTimeout(() => resolve(value), ms);
						}),
			reset: () => ((value = ''), window.turnstile.reset && window.turnstile.reset(id)),
			enabled: true,
		};
	}
	if (!(await waitFor(() => window.grecaptcha && window.grecaptcha.render, 8000))) return none(true);
	const id = window.grecaptcha.render(box, { sitekey: captcha.siteKey });
	const token = () => window.grecaptcha.getResponse(id) || '';
	return { token, waitForToken: () => Promise.resolve(token()), reset: () => window.grecaptcha.reset && window.grecaptcha.reset(id), enabled: true };
}

// ------------------------------------------------------------------ shared submit logic

const CONFIRM_TEXT = 'Thanks! Check your inbox. If you’re new to our newsletters, we’ve sent a link to confirm your subscription.';

/**
 * Wires a signup form: anonymous → POST subscribe (add-only); signed in → PUT the full set.
 * `mode` 'add' keeps everything the reader already gets and adds the ticked lists; 'set' saves
 * exactly the ticked lists (the opt-in page, where the reader sees all their newsletters).
 */
function wireForm({ form, ctx, auth, reader, source, mode, captchaBox, message, button, buttonText, onDone }) {
	// Mounted straight away so the background check runs while the reader types.
	const captchaReady = !auth && captchaBox ? mountCaptcha(captchaBox, ctx.captcha) : Promise.resolve(null);
	let captcha = null;
	form.addEventListener('submit', async (e) => {
		e.preventDefault();
		const ids = checkedIds(form);
		if (ids.length === 0 && !(auth && mode === 'set')) {
			showMessage(message, 'Choose at least one newsletter.', 'error');
			return;
		}
		let body = null;
		if (!auth) {
			const email = String(form.querySelector('input[type="email"]').value || '').trim();
			if (!validEmail(email)) {
				showMessage(message, 'Enter a valid email address.', 'error');
				form.querySelector('input[type="email"]').focus();
				return;
			}
			body = { email, listIds: ids, source };
		}
		button.disabled = true;
		button.textContent = 'Please wait…';
		showMessage(message, '', null);
		try {
			if (body) {
				captcha = await captchaReady;
				const token = captcha ? await captcha.waitForToken(10000) : '';
				if (captcha && captcha.enabled && !token) {
					const visibleChallenge = captchaBox && captchaBox.querySelector('iframe') && captchaBox.getBoundingClientRect().height > 10;
					showMessage(
						message,
						visibleChallenge ? 'Please complete the security check, then press the button again.' : 'The security check didn’t finish. Please try again.',
						'error',
					);
					return;
				}
				if (token) body.captchaToken = token;
			}
			if (!auth) {
				const r = await subscribe(ctx, body);
				if (!r.ok) {
					showMessage(message, r.message, 'error');
					if (captcha) captcha.reset();
					return;
				}
				writeStore({ subscribed: true });
				rememberLists(ids);
				onDone(r.doubleOptIn ? CONFIRM_TEXT : 'Thanks! You’re subscribed.', null, r.doubleOptIn);
				return;
			}
			const current = reader ? reader.lists.filter((l) => l.subscribed).map((l) => l.id) : [];
			const wanted = mode === 'set' ? ids : Array.from(new Set(current.concat(ids)));
			// Only the newsletter page ('set') shows paused newsletters.
			const r = await saveReader(ctx, auth, wanted, mode === 'set');
			if (!r.ok) {
				showMessage(message, r.message, 'error');
				return;
			}
			writeStore({ subscribed: true });
			const state = r.state;
			// The account is the truth here: remember exactly what it now gets (a list just turned off is forgotten).
			writeStore({ lists: state.lists.filter((l) => l.subscribed).map((l) => l.id) });
			if (state.confirmationSent || state.status === 'pending') {
				onDone('Check your inbox: we’ve sent a link to ' + state.email + ' to confirm your subscription.', state, true);
			} else {
				onDone(mode === 'set' ? 'Your newsletters are saved.' : 'Done! You’re subscribed.', state, false);
			}
		} finally {
			button.disabled = false;
			button.textContent = buttonText;
		}
	});
}

function manageLink(ctx) {
	return ctx.accountUrl ? el('a', { href: ctx.accountUrl, text: 'manage your newsletters' }) : null;
}

function finePrint(ctx, auth) {
	const p = el('p', { class: 'bd-nl-fine' });
	if (auth && ctx.accountUrl) {
		p.append('You can ', manageLink(ctx), ' any time in your account.');
	} else {
		p.append('Every email has a one-click unsubscribe link.');
		if (ctx.privacyUrl) p.append(' ', el('a', { href: ctx.privacyUrl, text: 'Privacy policy' }), '.');
	}
	return p;
}

function identityBlock(auth, reader) {
	if (auth) {
		return el('p', { class: 'bd-nl-signedin' }, 'Subscribing as ', el('strong', { text: (reader && reader.email) || auth.claims.email || 'your account email' }));
	}
	return el('input', { class: 'bd-nl-email', type: 'email', name: 'email', autocomplete: 'email', inputmode: 'email', placeholder: 'Your email address', 'aria-label': 'Email address', required: true });
}

// ----------------------------------------------------------------------------- pop-up

// What the pop-up shows when the service is older than these console settings (2026-11-30).
const DEFAULT_EYEBROW = 'Newsletters from BusinessDay Pro';
const DEFAULT_UPSELL = {
	enabled: true,
	title: 'Want the full story behind each briefing?',
	text: 'BusinessDay Pro gives you every analysis, the e-paper and our research.',
	buttonText: 'See Pro plans',
};
const CLOSE_ICON = '<svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true" focusable="false"><path d="M3 3l12 12M15 3L3 15" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>';

function closeButton(onClick) {
	const button = el('button', { type: 'button', class: 'bd-nlp__close', 'aria-label': 'Close', onclick: onClick });
	button.innerHTML = CLOSE_ICON;
	return button;
}

/** The pop-up's line under the form: how to leave, or (signed in) where to manage them. */
function popupFinePrint(ctx, auth) {
	const p = el('p', { class: 'bd-nl-fine' });
	if (auth && ctx.accountUrl) {
		p.append('You can ', manageLink(ctx), ' any time in your account.');
	} else {
		p.append('Changed your mind? Unsubscribe in one click, from any email.');
		if (ctx.privacyUrl) p.append(' ', el('a', { href: ctx.privacyUrl, text: 'Privacy policy' }));
	}
	return p;
}

/** Opens the signup modal. `lists` is what this reader is offered (only the ones they don't get yet). */
export function openPopup(ctx, { config, lists, reader, auth }) {
	if (document.querySelector('[data-bd-nl-popup]')) return;
	addStyles();
	const copy = config.popup.copy;
	const eyebrow = typeof copy.eyebrow === 'string' ? copy.eyebrow : DEFAULT_EYEBROW;
	const upsell = config.popup.upsell || DEFAULT_UPSELL;
	// The plans panel is for readers who don't pay yet, and needs the theme's subscribe page.
	const paying = Boolean(auth && (auth.claims.subscriptionStatus === 'active' || (reader && reader.hasSubscriberAccess)));
	const showUpsell = Boolean(upsell.enabled && upsell.title && upsell.buttonText && ctx.subscribeUrl && !paying);
	const previouslyFocused = document.activeElement;
	const titleId = 'bd-nlp-title';
	const emailId = 'bd-nlp-email';
	// Following a link out of the pop-up counts as a dismissal, so it doesn't follow them there and back.
	const dismissOnLeave = () => writeStore({ dismissedAt: Date.now() });

	const message = el('p', { class: 'bd-nl-msg', role: 'status', 'aria-live': 'polite' });
	const button = el('button', { type: 'submit', class: 'bd-nl-btn', text: copy.buttonText });
	const captchaBox = el('div', { class: 'bd-nl-captcha' });
	const identity = identityBlock(auth, reader);
	if (!auth) {
		identity.id = emailId;
		identity.placeholder = 'name@company.com';
		identity.removeAttribute('aria-label'); // labelled by the visible "Email address" label
	}
	const form = el(
		'form',
		{ novalidate: true },
		el('fieldset', { class: 'bd-nl-lists' }, el('legend', { class: 'bd-nl-sr', text: 'Newsletters' }), ...lists.map((l) => listItem(l, l.defaultChecked || lists.length === 1))),
		auth ? null : el('label', { class: 'bd-nlp__label', for: emailId, text: 'Email address' }),
		el('div', { class: 'bd-nlp__row' }, identity, button),
		auth ? null : captchaBox,
		message,
	);
	const card = el(
		'div',
		{ class: 'bd-nlp__card' },
		closeButton(() => close(true)),
		el(
			'div',
			{ class: 'bd-nlp__body' },
			eyebrow ? el('p', { class: 'bd-nlp__eyebrow', text: eyebrow }) : null,
			el('h2', { class: 'bd-nlp__title', id: titleId, text: copy.title }),
			copy.description ? el('p', { class: 'bd-nlp__desc', text: copy.description }) : null,
			form,
			el(
				'div',
				{ class: 'bd-nlp__foot' },
				popupFinePrint(ctx, auth),
				// The pop-up lists only a few (console: popup.maxLists); the newsletter page has them all.
				ctx.newsletterPageUrl ? el('a', { class: 'bd-nlp__more', href: ctx.newsletterPageUrl, text: 'Browse all newsletters', onclick: dismissOnLeave }) : null,
			),
		),
		showUpsell
			? el(
					'div',
					{ class: 'bd-nlp__upsell' },
					el('div', null, el('strong', { class: 'bd-nlp__upsell-title', text: upsell.title }), upsell.text ? el('p', { class: 'bd-nlp__upsell-text', text: upsell.text }) : null),
					el('a', { class: 'bd-nlp__upsell-btn', href: ctx.subscribeUrl, text: upsell.buttonText, onclick: dismissOnLeave }),
				)
			: null,
	);
	const overlay = el('div', { class: 'bd-nlp', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId, 'data-bd-nl-popup': true }, card);

	const root = document.documentElement;
	const previousOverflow = root.style.overflow;
	function close(dismissed) {
		if (dismissed) writeStore({ dismissedAt: Date.now() });
		document.removeEventListener('keydown', onKey, true);
		overlay.classList.remove('is-open');
		root.style.overflow = previousOverflow;
		setTimeout(() => overlay.remove(), 200);
		if (previouslyFocused && previouslyFocused.focus) previouslyFocused.focus();
	}
	function onKey(e) {
		if (e.key === 'Escape') {
			e.stopPropagation();
			close(true);
			return;
		}
		if (e.key !== 'Tab') return;
		const focusables = Array.from(card.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), iframe, [tabindex]:not([tabindex="-1"])')).filter(
			(n) => n.getClientRects().length,
		);
		if (!focusables.length) return;
		const first = focusables[0];
		const last = focusables[focusables.length - 1];
		if (e.shiftKey && document.activeElement === first) {
			e.preventDefault();
			last.focus();
		} else if (!e.shiftKey && document.activeElement === last) {
			e.preventDefault();
			first.focus();
		}
	}
	overlay.addEventListener('click', (e) => {
		if (e.target === overlay) close(true);
	});
	document.addEventListener('keydown', onKey, true);

	wireForm({
		form,
		ctx,
		auth,
		reader,
		source: 'popup',
		mode: 'add',
		captchaBox,
		message,
		button,
		buttonText: copy.buttonText,
		onDone: (text, _state, needsConfirm) => {
			card.replaceChildren(
				closeButton(() => close(false)),
				el(
					'div',
					{ class: 'bd-nl-done', role: 'status' },
					el('div', { class: 'bd-nl-done__icon', 'aria-hidden': 'true', text: '✓' }),
					el('h2', { class: 'bd-nlp__title', style: 'margin-right:0', text: needsConfirm ? 'Check your inbox' : 'You’re subscribed' }),
					el('p', { class: 'bd-nlp__desc', text }),
					el('button', { type: 'button', class: 'bd-nl-btn', text: 'Back to reading', onclick: () => close(false) }),
				),
			);
			card.querySelector('.bd-nl-done .bd-nl-btn').focus();
		},
	});

	root.style.overflow = 'hidden';
	document.body.appendChild(overlay);
	requestAnimationFrame(() => overlay.classList.add('is-open'));
	const firstField = card.querySelector('input[type="email"]') || card.querySelector('input[name="listIds"]');
	(firstField || card.querySelector('.bd-nlp__close')).focus({ preventScroll: true });
}

// ------------------------------------------------------------------------- inline forms

/** Renders a placeholder: the opt-in page, an in-article box, or a [fluentcrm_remote_form] shortcode. */
export async function mountInline(host, ctx, config) {
	addStyles();
	const kind = host.getAttribute('data-bday-newsletters');
	if (!config || !config.enabled || !config.lists.length) {
		if (kind === 'page') {
			host.replaceChildren(el('p', { class: 'bd-nl-status', text: 'Newsletter signup isn’t available right now. Please check back soon.' }));
		} else {
			host.remove();
		}
		return;
	}

	const auth = readAuth();
	const reader = auth ? await getReader(ctx, auth) : null;
	// A signed-in reader whose subscriptions can't be read gets the anonymous form rather than a broken one.
	const signedIn = auth && reader && reader.available ? auth : null;
	const subscribedIds = new Set(signedIn ? reader.lists.filter((l) => l.subscribed).map((l) => l.id) : []);
	// Subscriber-only newsletters need an active BusinessDay subscription (the service enforces it too).
	const hasAccess = Boolean(signedIn && reader.hasSubscriberAccess);

	if (kind === 'page') return renderPage(host, ctx, config, signedIn, reader, subscribedIds, hasAccess);

	// What this reader already gets: their account's subscriptions, or this browser's own signups.
	const has = signedIn ? subscribedIds : rememberedLists();
	const canJoin = (list) => !list.subscribersOnly || hasAccess;
	if (kind === 'inline') {
		// The end-of-article form: the first newsletter assigned to this article's tags/categories
		// (most specific first) that's on offer, that the reader can join and doesn't already get.
		const candidates = readCandidates(host);
		const pick = candidates.map((c) => ({ c, list: config.lists.find((l) => l.id === c.id) })).find(({ c, list }) => list && canJoin(list) && !has.has(c.id));
		if (!pick) {
			host.remove(); // nothing to offer here: not on offer, or they already get it
			return;
		}
		renderCompact(host, ctx, { kind, lists: [pick.list], term: pick.c, auth: signedIn, reader });
		return;
	}
	let lists = config.lists;
	const only = (host.getAttribute('data-lists') || '').split(',').map(Number).filter(Boolean);
	if (only.length) lists = lists.filter((l) => only.includes(l.id));
	lists = lists.filter((l) => canJoin(l) && !has.has(l.id));
	if (!lists.length) {
		host.remove();
		return;
	}
	renderCompact(host, ctx, { kind, lists, auth: signedIn, reader });
}

/** [{ id, label, type: 'tag' | 'category' }] from the placeholder; older pages carry a single data-list-id. */
function readCandidates(host) {
	try {
		const parsed = JSON.parse(host.getAttribute('data-candidates') || 'null');
		if (Array.isArray(parsed) && parsed.length) return parsed.map((c) => ({ id: Number(c.id), label: String(c.label || ''), type: c.type === 'tag' ? 'tag' : 'category' }));
	} catch (e) {
		/* fall through to the single-list attributes */
	}
	const id = Number(host.getAttribute('data-list-id'));
	return id ? [{ id, label: host.getAttribute('data-label') || '', type: 'category' }] : [];
}

function renderCompact(host, ctx, { kind, lists, term, auth, reader }) {
	const single = lists.length === 1;
	const heading =
		kind === 'inline'
			? term && term.label
				? term.type === 'tag'
					? 'More on ' + term.label
					: 'More from our ' + term.label + ' column'
				: 'Get ' + lists[0].title + ' in your inbox'
			: host.getAttribute('data-title') || 'Subscribe to our newsletters';
	const intro =
		kind === 'inline'
			? 'Get ' + lists[0].title + ' in your inbox' + (lists[0].cadence ? ' (' + lists[0].cadence + ')' : '') + '.' + (lists[0].description ? ' ' + lists[0].description : '')
			: host.getAttribute('data-description') || '';
	const buttonText = host.getAttribute('data-button') || (auth && single ? 'Add ' + lists[0].title : 'Subscribe');
	const message = el('p', { class: 'bd-nl-msg', role: 'status', 'aria-live': 'polite' });
	const button = el('button', { type: 'submit', class: 'bd-nl-btn', text: buttonText });
	const captchaBox = el('div', { class: 'bd-nl-captcha' });
	const form = el(
		'form',
		{ novalidate: true },
		single
			? el('input', { type: 'checkbox', name: 'listIds', value: lists[0].id, checked: true, hidden: true })
			: el('fieldset', { class: 'bd-nl-lists' }, el('legend', { class: 'bd-nl-sr', text: 'Newsletters' }), ...lists.map((l) => listItem(l, true))),
		identityBlock(auth, reader),
		auth ? null : captchaBox,
		button,
		message,
	);

	// The card styles go on only now, so a placeholder that ends up empty never shows a blank box.
	host.classList.add(kind === 'inline' ? 'bday-newsletter-contextual' : 'bday-newsletter-form');
	host.replaceChildren(el('h4', { text: heading }), intro ? el('p', { text: intro }) : null, form, finePrint(ctx, auth));
	wireForm({
		form,
		ctx,
		auth,
		reader,
		source: kind === 'inline' ? 'inline' : 'website',
		mode: 'add',
		captchaBox,
		message,
		button,
		buttonText,
		onDone: (text) => host.replaceChildren(el('p', { class: 'bd-nl-msg is-success', role: 'status', text })),
	});
}

/** A paused card: why, and how to get it back. */
function pausedNote(ctx) {
	const note = el('span', { class: 'bd-nl-lock' }, 'Paused while your subscription is inactive. ');
	if (ctx.subscribeUrl) note.append(el('a', { href: ctx.subscribeUrl, text: 'Subscribe again' }), ' to get it back. ');
	note.append('Untick and save to stop it for good.');
	return note;
}

/** Why a subscriber-only card can't be ticked, with the way to fix it. */
function lockNote(ctx, auth) {
	const note = el('span', { class: 'bd-nl-lock' }, 'For BusinessDay subscribers. ');
	if (ctx.subscribeUrl) note.append(el('a', { href: ctx.subscribeUrl, text: 'Subscribe to get it' }));
	if (!auth && ctx.loginUrl) note.append(ctx.subscribeUrl ? ' or ' : '', el('a', { href: ctx.loginUrl, text: ctx.subscribeUrl ? 'sign in' : 'Sign in' }), '.');
	else if (ctx.subscribeUrl) note.append('.');
	return note;
}

function renderPage(host, ctx, config, auth, reader, subscribedIds, hasAccess) {
	const status = reader && auth ? reader.status : 'none';
	const notes = {
		pending: 'Your subscription is waiting for confirmation. Check your inbox for the email from us and click the link in it.',
		unsubscribed: 'You unsubscribed from our emails earlier. Tick the newsletters you want and save to subscribe again.',
		bounced: 'Emails to your address have been bouncing, so we can’t send newsletters to it. Contact support to fix this.',
		complained: 'This address marked one of our emails as spam, so we can’t send newsletters to it. Contact support to fix this.',
	};
	const buttonText = auth ? 'Save my newsletters' : 'Subscribe';
	const message = el('div', { class: 'bd-newsletter-form__message bd-nl-msg', role: 'status', 'aria-live': 'polite' });
	const button = el('button', { type: 'submit', class: 'bday-newsletter-opt-in__submit', text: buttonText });
	const captchaBox = el('div', { class: 'bd-nl-captcha', style: 'display:flex;justify-content:center' });

	// Subscriber-only newsletters the reader chose but has paused while their subscription has lapsed
	// (the service's newsletter_pauses). Shown ticked: saved that way they stay theirs and come back on
	// renewal; saved unticked, they're forgotten.
	const pausedIds = new Set(auth && reader ? reader.lists.filter((l) => l.paused && !l.subscribed).map((l) => l.id) : []);

	const cards = config.lists.map((list) => {
		const paused = pausedIds.has(list.id);
		const checked = auth ? subscribedIds.has(list.id) || paused : false;
		// Subscriber-only and the reader has no active subscription: shown, but can't be ticked. One
		// they already get (or have paused) stays tickable, so they can still leave it.
		const locked = Boolean(list.subscribersOnly) && !hasAccess && !checked;
		const title = el('h3', { text: list.title });
		if (paused) title.append(el('span', { class: 'bd-nl-badge is-paused', text: 'Paused' }));
		else if (list.subscribersOnly) title.append(el('span', { class: 'bd-nl-badge', text: 'Subscribers only' }));
		return el(
			'label',
			{ class: 'bday-newsletter-opt-in__card' + (locked ? ' is-locked' : '') + (paused ? ' is-paused' : '') },
			el(
				'div',
				{ class: 'bday-newsletter-opt-in__card-body' },
				title,
				list.cadence ? el('span', { class: 'bday-newsletter-opt-in__cadence', text: list.cadence }) : null,
				el('p', { class: list.description ? null : 'bday-newsletter-opt-in__no-desc', text: list.description || 'Curated updates from this beat, sent straight to your inbox.' }),
				locked ? lockNote(ctx, auth) : null,
				paused ? pausedNote(ctx) : null,
			),
			el(
				'span',
				{ class: 'bday-newsletter-opt-in__card-action bday-newsletter-opt-in__checkbox' },
				el('input', { type: 'checkbox', name: 'listIds', value: list.id, checked, disabled: locked, 'aria-label': list.title + (locked ? ' (subscribers only)' : '') }),
				el('span', { 'aria-hidden': 'true' }),
			),
		);
	});

	const identity = el(
		'div',
		{ class: 'bday-newsletter-opt-in__identity' },
		auth
			? el('p', { class: 'bday-newsletter-opt-in__identity-signedin' }, 'Signed in as ', el('strong', { text: reader.email }))
			: el('div', { class: 'bday-newsletter-opt-in__identity-fields' }, el('input', { type: 'email', name: 'email', autocomplete: 'email', placeholder: 'Email address', 'aria-label': 'Email address', required: true })),
		auth ? null : captchaBox,
		button,
		message,
		auth ? el('p', { class: 'bd-nl-fine', text: 'Untick a newsletter and save to stop getting it.' }) : el('p', { class: 'bd-nl-fine', text: 'Every email has a one-click unsubscribe link.' }),
	);

	const grid = el('div', { class: 'bday-newsletter-opt-in__grid', role: 'group', 'aria-label': 'Newsletters' }, ...cards);
	const form = el('form', { novalidate: true }, grid, identity);
	host.replaceChildren(notes[status] ? el('p', { class: 'bd-nl-status', text: notes[status] }) : '', form);
	// Put the Daily Brief card (rendered by the template, toggled by the SDK through the mount inside
	// it) back at the head of the same grid, as one set of cards. Moving the node keeps that mount.
	const brief = document.getElementById('bday-newsletter-opt-in-brief-card');
	if (brief && !grid.contains(brief)) {
		const oldGrid = brief.parentElement;
		grid.prepend(brief);
		if (oldGrid && oldGrid.children.length === 0) oldGrid.remove();
	}

	wireForm({
		form,
		ctx,
		auth,
		reader,
		source: 'opt-in-page',
		mode: auth ? 'set' : 'add',
		captchaBox,
		message,
		button,
		buttonText,
		onDone: (text, state) => {
			showMessage(message, text, 'success');
			if (state && state.lists) {
				for (const input of form.querySelectorAll('input[name="listIds"]')) {
					const match = state.lists.find((l) => l.id === Number(input.value));
					if (match) input.checked = match.subscribed || Boolean(match.paused);
				}
			} else if (!auth) {
				form.querySelector('input[type="email"]').value = '';
				form.querySelectorAll('input[name="listIds"]').forEach((i) => (i.checked = false));
			}
		},
	});
}
