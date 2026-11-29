/**
 * Newsletter bootstrap: loaded on every page that can carry a signup form or the pop-up.
 *
 * It stays small on purpose. It reads the console's rules (GET /public/newsletters, cached 60s)
 * and decides whether anything should appear. The form/modal code, its CSS and the captcha are
 * in ui.js, which is only fetched when a form is on the page or the pop-up is about to open.
 *
 * Pop-up rules (set in the AeroPaywall console → Newsletters → Signup pop-up):
 * on/off, audience, triggers (Nth article this visit, scroll %, delay, exit intent; whichever
 * comes first), dismiss cool-down, page types, excluded paths, devices. Readers who subscribe
 * never see it again in this browser. It never opens over another dialog, and by default not while
 * an AeroPaywall register/subscribe prompt is on the page (console: "Also show it on articles where
 * the reader is being asked to register or subscribe").
 */
import { articleCount, getConfig, getReader, readAuth, readContext, readStore, writeStore } from './api.js';

const ctx = readContext();
let uiPromise = null;
const loadUi = () => (uiPromise = uiPromise || import('./ui.js'));

if (ctx) {
	// Count article views for the "Nth article" trigger, even when the pop-up doesn't show here.
	if (ctx.pageType === 'article') articleCount(true);

	const mounts = Array.from(document.querySelectorAll('[data-bday-newsletters]'));
	if (mounts.length) {
		getConfig(ctx).then((config) => {
			loadUi().then((ui) => mounts.forEach((el) => ui.mountInline(el, ctx, config)));
		});
	}
	maybePopup().catch(() => undefined);
}

function isDesktop() {
	return window.matchMedia('(min-width: 769px)').matches;
}

function pageAllowed(pages) {
	const type = ctx.pageType;
	if (type === 'article' && !pages.articles) return false;
	if (type === 'home' && !pages.homepage) return false;
	if (type === 'section' && !pages.sectionPages) return false;
	if (type === 'other') return false;
	const path = window.location.pathname.replace(/\/+$/, '') || '/';
	return !pages.excludePaths.some((p) => {
		const prefix = p.replace(/\/+$/, '') || '/';
		return prefix === '/' ? path === '/' : path === prefix || path.startsWith(prefix + '/');
	});
}

function visible(el) {
	return Boolean(el && el.getClientRects().length && getComputedStyle(el).visibility !== 'hidden');
}

/**
 * Something already asks for the reader's attention: an open dialog, or (unless the console allows
 * it, pages.showWithPaywallPrompt) an AeroPaywall register/subscribe prompt on the page.
 */
function busy(allowWithPrompt) {
	if (!allowWithPrompt && Array.from(document.querySelectorAll('.aero-paywall-prompt-card')).some(visible)) return 'paywall';
	const dialogs = document.querySelectorAll('[aria-modal="true"], .bday-popup.is-open');
	return Array.from(dialogs).some((el) => !el.closest('[data-bd-nl-popup]') && visible(el)) ? 'dialog' : null;
}

async function maybePopup() {
	const store = readStore();
	if (store.subscribed) return;
	const config = await getConfig(ctx);
	if (!config || !config.enabled || !config.popup || !config.popup.enabled) return;
	const rules = config.popup;
	if (!pageAllowed(rules.pages)) return;
	if ((rules.devices === 'desktop' && !isDesktop()) || (rules.devices === 'mobile' && isDesktop())) return;
	const cooldown = rules.frequency.dismissCooldownDays * 24 * 60 * 60 * 1000;
	if (store.dismissedAt && Date.now() - store.dismissedAt < cooldown) return;

	const auth = readAuth();
	let lists = config.lists;
	let reader = null;
	if (auth) {
		if (!rules.audience.payingSubscribers && auth.claims.subscriptionStatus === 'active') return;
		reader = await getReader(ctx, auth);
		if (!reader || !reader.available) return;
		const missing = reader.lists.filter((l) => !l.subscribed);
		if (missing.length === 0) {
			writeStore({ subscribed: true });
			return;
		}
		const getsSome = missing.length < reader.lists.length;
		if (getsSome ? !rules.audience.signedInWithSomeNewsletters : !rules.audience.signedInWithoutNewsletters) return;
		lists = missing;
	} else if (!rules.audience.anonymous) {
		return;
	}
	if (lists.length === 0) return;

	armTriggers(rules.trigger, () => openWhenFree({ config, lists, reader, auth }));
}

function armTriggers(trigger, fire) {
	let done = false;
	const cleanups = [];
	const go = () => {
		if (done) return;
		done = true;
		cleanups.forEach((fn) => fn());
		fire();
	};
	const anyOn = trigger.afterArticles > 0 || trigger.scrollPercent > 0 || trigger.delaySeconds > 0 || trigger.exitIntent;
	// Give the page a moment to settle (and the paywall to draw its prompt) before an immediate open.
	if (!anyOn || (trigger.afterArticles > 0 && articleCount(false) >= trigger.afterArticles)) {
		const timer = setTimeout(go, 1500);
		cleanups.push(() => clearTimeout(timer));
		return;
	}
	if (trigger.scrollPercent > 0 && ctx.pageType === 'article') {
		const onScroll = () => {
			const max = document.documentElement.scrollHeight - window.innerHeight;
			if (max > 0 && (window.scrollY / max) * 100 >= trigger.scrollPercent) go();
		};
		window.addEventListener('scroll', onScroll, { passive: true });
		cleanups.push(() => window.removeEventListener('scroll', onScroll));
	}
	if (trigger.delaySeconds > 0) {
		const timer = setTimeout(go, trigger.delaySeconds * 1000);
		cleanups.push(() => clearTimeout(timer));
	}
	if (trigger.exitIntent && isDesktop()) {
		const onOut = (e) => {
			if (!e.relatedTarget && e.clientY <= 0) go();
		};
		document.addEventListener('mouseout', onOut);
		cleanups.push(() => document.removeEventListener('mouseout', onOut));
	}
}

/** Opens once nothing else is on screen; gives up (for this page) after ~30s of waiting, or at once on a paywall prompt. */
function openWhenFree(args, tries = 0) {
	const reason = busy(Boolean(args.config.popup.pages.showWithPaywallPrompt));
	if (reason === 'paywall') return;
	if (reason === 'dialog') {
		if (tries < 15) setTimeout(() => openWhenFree(args, tries + 1), 2000);
		return;
	}
	loadUi().then((ui) => ui.openPopup(ctx, args));
}
