/*
 * Live Blog (addons/live-blog): keeps a server-rendered live blog current.
 *
 *   - Polls GET {endpoint}?rev=N while the blog is Live and the tab is
 *     visible. An unchanged blog answers {unchanged:true}; a changed one
 *     sends its newest state (pinned updates, the newest page, counts).
 *   - New updates wait behind a "N new updates" pill rather than pushing
 *     the page around, unless the reader is already looking at the top of
 *     the feed, in which case they slide straight in.
 *   - Edited updates are swapped in place; deleted ones disappear.
 *   - "Load older updates", the Key events filter and list, share links,
 *     relative times ("5 min ago") and deep links (#update-123).
 *
 * The theme turns off browser scroll anchoring site-wide (header.scss), so
 * any change above the reader's position is compensated by hand
 * (keepPlace) to stop the page jumping under them.
 *
 * Plain ES2017, no dependencies; loaded deferred on live blog pages only.
 */
(function () {
	'use strict';

	var root = document.querySelector('[data-lb]');
	if (!root || !window.fetch || !window.URL) {
		return;
	}

	function q(sel, ctx) {
		return (ctx || root).querySelector(sel);
	}
	function qa(sel, ctx) {
		return Array.prototype.slice.call((ctx || root).querySelectorAll(sel));
	}

	var feed = q('[data-lb-feed]');
	var pinnedWrap = q('[data-lb-pinned]');
	var feedHead = q('.bday-lb-feedhead');
	var pill = q('[data-lb-pill]');
	var pillText = q('[data-lb-pill-text]');
	var moreBtn = q('[data-lb-more]');
	var emptyMsg = q('[data-lb-empty]');
	var keyEmptyMsg = q('[data-lb-key-empty]');
	var announcer = q('[data-lb-announce]');
	var toast = q('[data-lb-toast]');
	var endpoint = root.getAttribute('data-lb-endpoint');
	var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	var state = {
		rev: parseInt(root.getAttribute('data-lb-rev'), 10) || 0,
		status: root.getAttribute('data-lb-status') || 'live',
		interval: Math.max(15, parseInt(root.getAttribute('data-lb-interval'), 10) || 30) * 1000,
		tzOffset: parseInt(root.getAttribute('data-lb-tz-offset'), 10) || 0,
		olderPage: root.getAttribute('data-lb-older-page') === '1',
		skew: 0,            // server clock minus ours, in seconds
		queue: [],          // arrived but not shown yet, newest first
		resetOnReveal: false,
		lastHasMore: moreBtn ? !moreBtn.hidden : false,
		failures: 0,
		timer: 0,
		lastPoll: 0,
		inflight: false,
		loadingOlder: false,
		pinnedSig: ''
	};

	/* ---- small helpers --------------------------------------------- */

	function now() {
		return Date.now() / 1000 + state.skew;
	}

	function apiUrl(subPath, params) {
		var url = new URL(endpoint, window.location.href);
		if (subPath) {
			// Plain permalinks carry the route in ?rest_route=.
			if (url.searchParams.has('rest_route')) {
				url.searchParams.set('rest_route', url.searchParams.get('rest_route') + subPath);
			} else {
				url.pathname = url.pathname.replace(/\/$/, '') + subPath;
			}
		}
		Object.keys(params || {}).forEach(function (k) {
			url.searchParams.set(k, params[k]);
		});
		return url.toString();
	}

	function getJSON(url) {
		// No cookies: the answer is the same for every reader, which lets a
		// CDN cache it.
		return fetch(url, { credentials: 'omit', headers: { Accept: 'application/json' } }).then(function (res) {
			if (!res.ok) {
				throw new Error('HTTP ' + res.status);
			}
			return res.json();
		});
	}

	function keyOf(el) {
		return { id: parseInt(el.getAttribute('data-lb-id'), 10), ts: parseInt(el.getAttribute('data-lb-ts'), 10) };
	}

	/** > 0 when a is newer than b (by publish time, then ID). */
	function cmp(a, b) {
		return a.ts - b.ts || a.id - b.id;
	}

	function feedItems() {
		return qa(':scope > [data-lb-id]', feed);
	}

	function findInFeed(id) {
		return feed.querySelector(':scope > [data-lb-id="' + id + '"]');
	}

	function findAnywhere(id) {
		return root.querySelector('[data-lb-id="' + id + '"]');
	}

	/** Bottom edge of whatever is pinned to the top of the window. */
	function topInset() {
		var inset = 0;
		['.bd-header', '#wpadminbar'].forEach(function (sel) {
			var el = document.querySelector(sel);
			if (el) {
				var b = el.getBoundingClientRect().bottom;
				if (b > inset) {
					inset = b;
				}
			}
		});
		return inset;
	}

	function scrollToEl(el) {
		var y = el.getBoundingClientRect().top + window.pageYOffset - topInset() - 12;
		window.scrollTo({ top: Math.max(0, y), behavior: reduceMotion ? 'auto' : 'smooth' });
	}

	function announce(msg) {
		if (announcer) {
			announcer.textContent = '';
			window.setTimeout(function () {
				announcer.textContent = msg;
			}, 50);
		}
	}

	var toastTimer = 0;
	function showToast(msg) {
		if (!toast) {
			return;
		}
		toast.textContent = msg;
		toast.hidden = false;
		window.clearTimeout(toastTimer);
		toastTimer = window.setTimeout(function () {
			toast.hidden = true;
		}, 2600);
	}

	/**
	 * Builds an update card from server HTML. Scripts that arrive through
	 * innerHTML never run, so embed scripts (e.g. an X post's widgets.js)
	 * are re-created; one already on the page is dropped instead.
	 */
	function build(html, isNew) {
		var tpl = document.createElement('template');
		tpl.innerHTML = String(html).trim();
		var el = tpl.content.firstElementChild;
		if (!el) {
			return null;
		}
		qa('script', el).forEach(function (old) {
			var src = old.getAttribute('src');
			if (src && document.querySelector('script[src="' + src.replace(/"/g, '\\"') + '"]')) {
				old.remove();
				return;
			}
			var fresh = document.createElement('script');
			Array.prototype.forEach.call(old.attributes, function (attr) {
				fresh.setAttribute(attr.name, attr.value);
			});
			fresh.text = old.text;
			old.replaceWith(fresh);
		});
		if (isNew) {
			el.classList.add('is-new');
		}
		return el;
	}

	/** Lets embed libraries already on the page pick up new cards. */
	function afterInsert(scope) {
		tick();
		window.setTimeout(function () {
			if (window.twttr && window.twttr.widgets && window.twttr.widgets.load) {
				window.twttr.widgets.load(scope || root);
			}
			if (window.instgrm && window.instgrm.Embeds) {
				window.instgrm.Embeds.process();
			}
		}, 60);
	}

	/**
	 * Runs a DOM change without moving what the reader is looking at: the
	 * first card (or block) still visible below the header keeps its place
	 * on screen.
	 */
	function keepPlace(change) {
		if (window.pageYOffset < 10) {
			change();
			return;
		}
		var inset = topInset();
		var anchor = null;
		var anchorId = null;
		var before = 0;
		var candidates = qa('[data-lb-id], .bday-lb-feedhead, .bday-lb-more');
		for (var i = 0; i < candidates.length; i++) {
			var r = candidates[i].getBoundingClientRect();
			if (r.bottom > inset) {
				anchor = candidates[i];
				anchorId = anchor.getAttribute('data-lb-id');
				before = r.top;
				break;
			}
		}
		change();
		if (anchor && !anchor.isConnected && anchorId) {
			anchor = findAnywhere(anchorId); // it was swapped for an edited copy
		}
		if (anchor && anchor.isConnected) {
			var delta = anchor.getBoundingClientRect().top - before;
			if (Math.abs(delta) > 1) {
				jumpBy(delta);
			}
		}
	}

	/**
	 * Scrolls instantly even where the page sets `scroll-behavior: smooth`
	 * (Bootstrap's reboot does), so a correction never shows as a slide.
	 */
	function jumpBy(delta) {
		var html = document.documentElement;
		var previous = html.style.scrollBehavior;
		html.style.scrollBehavior = 'auto';
		window.scrollBy(0, delta);
		html.style.scrollBehavior = previous;
	}

	/* ---- times ------------------------------------------------------ */

	function ago(ts) {
		var s = Math.max(0, Math.round(now() - ts));
		if (s < 45) {
			return 'Just now';
		}
		var m = Math.round(s / 60);
		if (m < 60) {
			return m + ' min ago';
		}
		var h = Math.floor(m / 60);
		if (h < 24) {
			return h + (1 === h ? ' hr ago' : ' hrs ago');
		}
		var d = Math.floor(h / 24);
		return d + (1 === d ? ' day ago' : ' days ago');
	}

	function siteDay(ts) {
		return new Date((ts + state.tzOffset) * 1000).toISOString().slice(0, 10);
	}

	function tick() {
		var today = siteDay(now());
		qa('[data-lb-ago]').forEach(function (el) {
			var ts = parseInt(el.getAttribute('data-lb-ago'), 10);
			el.textContent = ago(ts);
			el.classList.toggle('is-fresh', now() - ts < 600);
		});
		qa('[data-lb-day]').forEach(function (el) {
			el.classList.toggle('is-today', el.getAttribute('data-lb-day') === today);
		});
		var latest = q('[data-lb-latest]');
		if (latest) {
			latest.textContent = ago(parseInt(latest.getAttribute('data-lb-latest'), 10));
		}
	}

	/* ---- applying a poll answer ------------------------------------- */

	function setStatus(status) {
		if (!status || status === state.status) {
			return;
		}
		state.status = status;
		var ended = 'ended' === status;
		root.classList.toggle('is-live', !ended);
		root.classList.toggle('is-ended', ended);
		root.setAttribute('data-lb-status', status);
		var badge = q('[data-lb-badge-text]');
		if (badge) {
			badge.textContent = ended ? 'Ended' : 'Live';
		}
		var endedNote = q('[data-lb-ended]');
		if (endedNote) {
			endedNote.hidden = !ended;
		}
		if (ended) {
			announce('Live coverage has ended.');
		}
	}

	function setCounts(count, keyCount) {
		var c = q('[data-lb-count]');
		if (c && 'number' === typeof count) {
			c.textContent = 1 === count ? '1 update' : count.toLocaleString() + ' updates';
		}
		var k = q('[data-lb-key-count]');
		if (k && 'number' === typeof keyCount) {
			k.textContent = keyCount ? '(' + keyCount + ')' : '';
		}
	}

	function setLatest(ts) {
		var el = q('[data-lb-latest]');
		if (el && ts) {
			el.setAttribute('data-lb-latest', ts);
			el.setAttribute('datetime', new Date(ts * 1000).toISOString());
		}
	}

	function setKeyEvents(html) {
		qa('[data-lb-keys]').forEach(function (box) {
			if (box.innerHTML.trim() !== html.trim()) {
				box.innerHTML = html;
			}
		});
		qa('[data-lb-keys-wrap]').forEach(function (wrap) {
			wrap.hidden = '' === html.trim();
		});
	}

	function pinnedSignature(list) {
		return list.map(function (it) {
			return it.id + ':' + it.sig;
		}).join(',');
	}

	function setPinned(list) {
		var sig = pinnedSignature(list);
		if (sig === state.pinnedSig) {
			return;
		}
		state.pinnedSig = sig;
		keepPlace(function () {
			pinnedWrap.innerHTML = '';
			list.forEach(function (it) {
				var el = build(it.html);
				if (el) {
					pinnedWrap.appendChild(el);
				}
			});
		});
		afterInsert(pinnedWrap);
	}

	function insertSorted(el) {
		var k = keyOf(el);
		var items = feedItems();
		for (var i = 0; i < items.length; i++) {
			if (cmp(k, keyOf(items[i])) > 0) {
				feed.insertBefore(el, items[i]);
				return;
			}
		}
		feed.appendChild(el);
	}

	/**
	 * Merges the server's newest page into what the reader has:
	 *   1. edits swapped in place, deletions removed, and updates that
	 *      belong inside the loaded range (unpinned, or back-dated) slotted
	 *      into position;
	 *   2. anything newer than the reader's newest card is queued.
	 * If the newest page doesn't reach back to what's on screen (more than
	 * a page arrived while the tab was away), revealing replaces the feed.
	 */
	function mergeItems(list, hasMore) {
		var inList = {};
		list.forEach(function (it) {
			inList[it.id] = it;
		});
		var windowEnd = list.length ? list[list.length - 1] : null;

		keepPlace(function () {
			feedItems().forEach(function (el) {
				var k = keyOf(el);
				var it = inList[k.id];
				if (it) {
					if (it.sig !== el.getAttribute('data-lb-sig')) {
						var fresh = build(it.html);
						if (fresh) {
							el.replaceWith(fresh);
						}
					}
				} else if (windowEnd ? cmp(k, windowEnd) >= 0 : !hasMore) {
					el.remove();
				}
			});

			var items = feedItems();
			if (items.length) {
				var newest = keyOf(items[0]);
				var oldest = keyOf(items[items.length - 1]);
				list.forEach(function (it) {
					if (!findInFeed(it.id) && cmp(it, newest) < 0 && cmp(it, oldest) > 0) {
						var el = build(it.html);
						if (el) {
							insertSorted(el);
						}
					}
				});
			}
		});

		var items = feedItems();
		var newestNow = items.length ? keyOf(items[0]) : null;
		state.queue = list.filter(function (it) {
			return !newestNow || cmp(it, newestNow) > 0;
		});
		state.resetOnReveal = !!(newestNow && hasMore && windowEnd && cmp(windowEnd, newestNow) > 0);
		state.lastHasMore = !!hasMore;
		afterInsert(feed);
	}

	function apply(data) {
		if ('number' === typeof data.now) {
			state.skew = data.now - Date.now() / 1000;
		}
		setStatus(data.status);
		if (data.unchanged) {
			return;
		}
		state.rev = data.rev;
		setCounts(data.count, data.keyCount);
		setLatest(data.latest);
		if ('string' === typeof data.keyEvents) {
			setKeyEvents(data.keyEvents);
		}
		if (Array.isArray(data.pinned)) {
			setPinned(data.pinned);
		}
		if (Array.isArray(data.items)) {
			mergeItems(data.items, data.hasMore);
		}
		refreshEmpty();

		if (state.queue.length) {
			if (feedTopInView()) {
				reveal(false);
			} else {
				showPill();
			}
		} else {
			hidePill();
		}
	}

	/* ---- new updates: pill and reveal -------------------------------- */

	function feedTopInView() {
		var top = feedHead ? feedHead.getBoundingClientRect().top : feed.getBoundingClientRect().top;
		return top >= topInset() - 4 && top < window.innerHeight * 0.75;
	}

	function placePill() {
		root.style.setProperty('--lb-top', topInset() + 'px');
	}

	var scrollRaf = 0;
	function onScroll() {
		if (scrollRaf) {
			return;
		}
		scrollRaf = window.requestAnimationFrame(function () {
			scrollRaf = 0;
			placePill();
			// Scrolled back up to the top of the feed: just show them.
			if (state.queue.length && feedTopInView()) {
				reveal(false);
			}
		});
	}

	function showPill() {
		var n = state.queue.length;
		pillText.textContent = 1 === n ? '1 new update' : n + ' new updates';
		placePill();
		if (pill.hidden) {
			pill.hidden = false;
			window.addEventListener('scroll', onScroll, { passive: true });
			announce(pillText.textContent + ' available.');
		}
	}

	function hidePill() {
		if (!pill.hidden) {
			pill.hidden = true;
			window.removeEventListener('scroll', onScroll);
		}
	}

	function setMore(lastItem, hasMore) {
		if (!moreBtn) {
			return;
		}
		if (lastItem) {
			moreBtn.setAttribute('data-before', lastItem.id);
			moreBtn.setAttribute('data-ts', lastItem.ts);
			var href = new URL(window.location.href);
			href.hash = 'lb-feed';
			href.searchParams.set('lb_before', lastItem.id);
			moreBtn.setAttribute('href', href.toString());
		}
		moreBtn.hidden = !hasMore || !lastItem;
	}

	function reveal(scroll) {
		var list = state.queue;
		state.queue = [];
		hidePill();
		if (!list.length) {
			return;
		}

		var frag = document.createDocumentFragment();
		list.forEach(function (it) {
			var el = build(it.html, true);
			if (el) {
				frag.appendChild(el);
			}
		});

		var hadItems = feedItems().length > 0;
		if (state.resetOnReveal) {
			feedItems().forEach(function (el) {
				el.remove();
			});
			state.resetOnReveal = false;
			hadItems = false;
		}
		var first = feed.querySelector(':scope > [data-lb-id]');
		feed.insertBefore(frag, first || feed.firstChild);
		if (!hadItems) {
			setMore(list[list.length - 1], state.lastHasMore);
		}

		afterInsert(feed);
		refreshEmpty();
		announce(1 === list.length ? '1 new update shown.' : list.length + ' new updates shown.');
		if (scroll) {
			scrollToEl(feedHead || feed);
		}
	}

	/* ---- empty states, filter ---------------------------------------- */

	function refreshEmpty() {
		var hasAny = feedItems().length > 0 || pinnedWrap.children.length > 0;
		if (emptyMsg) {
			emptyMsg.hidden = hasAny;
		}
		if (keyEmptyMsg) {
			var keyOnly = root.classList.contains('is-key-only');
			keyEmptyMsg.hidden = !keyOnly || !hasAny || !!feed.querySelector(':scope > .is-key');
		}
	}

	function setFilter(mode) {
		var keyOnly = 'key' === mode;
		root.classList.toggle('is-key-only', keyOnly);
		qa('.bday-lb-filter__btn').forEach(function (btn) {
			btn.setAttribute('aria-pressed', btn.getAttribute('data-lb-filter') === mode ? 'true' : 'false');
		});
		refreshEmpty();
	}

	/* ---- load older, deep links -------------------------------------- */

	function loadOlder() {
		if (state.loadingOlder || !moreBtn || moreBtn.hidden) {
			return Promise.resolve(false);
		}
		state.loadingOlder = true;
		moreBtn.classList.add('is-loading');
		feed.setAttribute('aria-busy', 'true');

		return getJSON(apiUrl('/older', { before: moreBtn.getAttribute('data-before'), ts: moreBtn.getAttribute('data-ts') }))
			.then(function (data) {
				var list = Array.isArray(data.items) ? data.items : [];
				var frag = document.createDocumentFragment();
				list.forEach(function (it) {
					if (!findAnywhere(it.id)) {
						var el = build(it.html);
						if (el) {
							frag.appendChild(el);
						}
					}
				});
				feed.appendChild(frag);
				setMore(list[list.length - 1], data.hasMore);
				afterInsert(feed);
				refreshEmpty();
				return true;
			})
			.catch(function () {
				showToast('Couldn’t load older updates. Please try again.');
				return false;
			})
			.then(function (ok) {
				state.loadingOlder = false;
				moreBtn.classList.remove('is-loading');
				feed.setAttribute('aria-busy', 'false');
				return ok;
			});
	}

	function flash(el) {
		el.classList.remove('is-new');
		void el.offsetWidth; // restart the animation
		el.classList.add('is-new');
	}

	/** Scrolls to an update, loading older pages (up to 10) to find it. */
	function jumpTo(id, tries) {
		var el = findAnywhere(id);
		if (el) {
			if (root.classList.contains('is-key-only') && !el.classList.contains('is-key') && el.parentNode === feed) {
				setFilter('all');
			}
			scrollToEl(el);
			flash(el);
			if (window.history && window.history.replaceState) {
				window.history.replaceState(null, '', '#update-' + id);
			}
			return;
		}
		tries = tries || 0;
		if (tries >= 10 || !moreBtn || moreBtn.hidden) {
			return;
		}
		loadOlder().then(function (ok) {
			if (ok) {
				jumpTo(id, tries + 1);
			}
		});
	}

	function copyText(text) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.setAttribute('readonly', '');
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			var ok = false;
			try {
				ok = document.execCommand('copy');
			} catch (e) {
				ok = false;
			}
			ta.remove();
			(ok ? resolve : reject)();
		});
	}

	function share(btn) {
		var url = btn.getAttribute('data-lb-share');
		var title = btn.getAttribute('data-lb-share-title') || document.title;
		var touch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
		if (navigator.share && touch) {
			navigator.share({ title: title, url: url }).catch(function () {});
			return;
		}
		copyText(url).then(
			function () {
				showToast('Link to this update copied');
			},
			function () {
				window.prompt('Copy this link:', url);
			}
		);
	}

	/* ---- polling ----------------------------------------------------- */

	function schedule(delay) {
		window.clearTimeout(state.timer);
		state.timer = 0;
		if ('live' !== state.status || state.olderPage) {
			return;
		}
		state.timer = window.setTimeout(poll, delay);
	}

	function poll() {
		state.timer = 0;
		if ('live' !== state.status || state.olderPage || state.inflight) {
			return;
		}
		if (document.hidden) {
			return; // picked up again when the tab is visible
		}
		state.inflight = true;
		state.lastPoll = Date.now();
		getJSON(apiUrl('', { rev: state.rev }))
			.then(function (data) {
				state.failures = 0;
				apply(data);
			})
			.catch(function () {
				state.failures++;
			})
			.then(function () {
				state.inflight = false;
				// Back off on errors: 2x, 4x, up to 8x the interval.
				schedule(state.interval * Math.min(8, Math.pow(2, state.failures)));
			});
	}

	document.addEventListener('visibilitychange', function () {
		if (document.hidden || state.timer || state.inflight || 'live' !== state.status || state.olderPage) {
			return;
		}
		var since = Date.now() - state.lastPoll;
		if (since >= state.interval) {
			poll();
		} else {
			schedule(state.interval - since);
		}
	});

	/* ---- wiring ------------------------------------------------------ */

	root.addEventListener('click', function (e) {
		var t = e.target.closest('[data-lb-filter]');
		if (t) {
			setFilter(t.getAttribute('data-lb-filter'));
			return;
		}
		t = e.target.closest('[data-lb-share]');
		if (t) {
			share(t);
			return;
		}
		t = e.target.closest('[data-lb-jump]');
		if (t) {
			e.preventDefault();
			var details = t.closest('details');
			jumpTo(parseInt(t.getAttribute('data-lb-jump'), 10));
			if (details) {
				details.open = false;
			}
		}
	});

	pill.addEventListener('click', function () {
		reveal(true);
	});

	if (moreBtn) {
		moreBtn.addEventListener('click', function (e) {
			e.preventDefault();
			loadOlder();
		});
	}

	state.pinnedSig = pinnedSignature(
		qa(':scope > [data-lb-id]', pinnedWrap).map(function (el) {
			return { id: el.getAttribute('data-lb-id'), sig: el.getAttribute('data-lb-sig') };
		})
	);

	tick();
	window.setInterval(tick, 30000);

	var hash = /^#update-(\d+)$/.exec(window.location.hash);
	if (hash && !findAnywhere(hash[1])) {
		jumpTo(parseInt(hash[1], 10));
	}

	// A page straight from the server waits one interval before its first
	// check; one that may have sat in a page cache checks almost at once.
	var renderedAt = parseInt(root.getAttribute('data-lb-rendered'), 10) || 0;
	var age = Date.now() / 1000 - renderedAt;
	schedule(age >= 0 && age * 1000 < state.interval ? state.interval : 1500);
})();
