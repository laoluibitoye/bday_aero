<?php
/**
 * GET /wp-json/aeropaywall/v1/articles/{id} — the single source of real
 * article content for the reader SDK and native mobile apps alike. Route
 * path is unchanged from the retired connector-plugin: the CDN-hosted SDK
 * and mobile app builds call this path directly and aren't part of this
 * theme's deploy, so it can't move.
 *
 * Same "reveal the real body only after genuine entitlement" invariant as
 * the render-time content gate: an unauthenticated/unentitled request
 * gets the preview only, never the full content. Unlike the cosmetic
 * clients (branding/paywall-config), this fails CLOSED — an unreachable
 * subscription-service or missing device id/token means "not entitled",
 * never "assume open".
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bday_Aero_Mobile_Api {

	private Bday_Aero_Premium_Map $premium_map;

	public function __construct( Bday_Aero_Premium_Map $premium_map ) {
		$this->premium_map = $premium_map;
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	public function register_route(): void {
		register_rest_route(
			'aeropaywall/v1',
			'/articles/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'resolve_article' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function resolve_article( WP_REST_Request $request ): WP_REST_Response {
		$post_id = (int) $request->get_param( 'id' );
		$post    = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return new WP_REST_Response( array( 'error' => 'Not found' ), 404 );
		}

		/**
		 * Team-member bypass (Editor-requested, 2026-09-28): "every staff role except
		 * Subscriber, logged into wp-admin, reads every article — free or premium — without
		 * being asked to register or subscribe." class-content-gate.php's gate_content()
		 * already does exactly this for the server-rendered page (its own
		 * current_user_has_bypass_role() check, first thing in the function) — but that
		 * covers only the initial HTML. The SDK always ALSO calls this REST route on page
		 * load to decide what to actually show (init.ts's resolveAndRender() — see its own
		 * docblock for why it can no longer skip this call), and this route had no equivalent
		 * check at all: it would answer from the anonymous device-meter path even for a
		 * browser that's plainly logged into wp-admin, so the SDK would swap the real,
		 * already-rendered content back out for a register/profile/paywall prompt moments
		 * after the page loaded.
		 *
		 * Bug found live (this request, 28 Sep 2026) while building this: wp_get_current_user()
		 * — what gate_content() and the rest of this class's own bypass check rely on — does
		 * NOT resolve a real, logged-in-to-wp-admin browser inside a REST callback unless the
		 * request also carries a valid X-WP-Nonce header (confirmed against a live WordPress
		 * instance: the exact same request that renders as logged-in on a normal page load
		 * came back rest_not_logged_in here). The SDK has no reason to know about WP nonces —
		 * it's built for subscription-service-authenticated readers and mobile apps, neither
		 * of which have a WP session at all. Rather than teach the SDK about WordPress's nonce
		 * system for this one case, this reads and validates the raw wp-admin session cookie
		 * directly via wp_validate_auth_cookie() — the same core function is_user_logged_in()
		 * itself calls on an ordinary page load, just invoked here without going through the
		 * nonce-gated REST current-user bootstrap. Read-only and informational (does this
		 * browser belong to a staff member), never a state-changing action, so the nonce's
		 * actual purpose — CSRF protection — doesn't apply here anyway.
		 */
		if ( self::wp_session_bypass_user() ) {
			$content = apply_filters( 'the_content', $post->post_content );
			$preview = wp_trim_words( wp_strip_all_tags( $post->post_content ), Bday_Aero_Settings::preview_word_count() );
			return $this->response( $post, $this->premium_map->is_premium( $post_id ), 'open', null, null, true, $preview, $content );
		}

		$is_premium = $this->premium_map->is_premium( $post_id );
		// Same fix as class-content-gate.php's is_gated_by_mode(): a
		// non-premium post used to always short-circuit straight to
		// 'open' below with no meter check at all, regardless of
		// meter_scope_mode — meaning "Global lock" (every article gated
		// once a reader's free views run out, not just premium ones) had
		// no effect here whatsoever. This is the entitlement endpoint the
		// SDK itself calls to decide whether to unlock an article, so
		// this check mattering here is what actually enforces the scope
		// setting, not just what the page-load gate renders.
		$scope_mode  = Bday_Aero_Paywall_Config_Client::get()['meter_scope_mode'] ?? 'hybrid';
		// 'hard_wall' folded in here alongside 'global_lock' — both mean
		// "gate every article, not just premium ones," now that the former
		// WP-local paywall_mode toggle's hard-mode value has been retired in
		// favor of meter_scope_mode being the single source of truth.
		$global_lock = in_array( $scope_mode, array( 'global_lock', 'hard_wall' ), true );
		// Restriction exceptions under Global lock / Hard Wall: the categories/tags anyone can
		// read without an account, while every other article is gated (same rule as
		// Bday_Aero_Content_Gate::is_gated_by_mode(), so the page and this route agree).
		$gating_active = Bday_Aero_Settings::enabled() && Bday_Aero_License_Client::is_active();
		$always_free   = $gating_active && $global_lock
			&& Bday_Aero_Content_Gate::is_exempt_for_mode( $post_id, $is_premium, $scope_mode );
		$is_gated      = $gating_active && ( $is_premium || ( $global_lock && ! $always_free ) );

		$content = apply_filters( 'the_content', $post->post_content );
		$preview = wp_trim_words( wp_strip_all_tags( $post->post_content ), Bday_Aero_Settings::preview_word_count() );

		if ( ! $is_gated ) {
			// Reader-reported live: guests kept reading indefinitely, never
			// once prompted to register, on a site whose free content vastly
			// outnumbers its premium content. Root cause — this branch used
			// to always answer 'open' unconditionally (after a fire-and-
			// forget count), regardless of how many free articles this
			// reader had already read. Hybrid's own description ("every
			// article a reader views counts toward their limit") means a
			// free article has to be capable of blocking too, once the
			// reader is over the threshold — not just counting silently
			// forever. resolve_entitlement() already computes the real
			// stage from the same device meter (register_prompt/
			// profile_prompt/paid_lock) and already handles bypass roles,
			// signed-in-but-not-subscribed readers, etc. — reusing it here
			// is what actually turns "counts every view" into "and gates
			// once you're over the line," not a second, parallel check.
			// (Reached by free articles under 'hybrid' and 'restricted_only', by a
			// Global lock / Hard Wall Restriction exception, and by everything when
			// gating is switched off — global_lock/hard_wall otherwise forced
			// $is_gated true above.)
			if ( $always_free ) {
				// Always open: the page already rendered this article in full, so failing
				// closed here (an unreachable meter, no device id) would only make the SDK
				// lock free content it can't un-show. resolve_entitlement() is still called,
				// for two things: the reader's real isSubscriber (the SDK strips ads when
				// it's true, so a guest must not get `true`), and the meter's record of the
				// view (sent exempt, so it shows in analytics without counting).
				$entitlement = $this->resolve_entitlement( $request, $post_id, $is_premium, $scope_mode );
				return $this->response( $post, $is_premium, 'open', null, null, $entitlement['isSubscriber'], $preview, $content );
			}
			if ( 'hybrid' === $scope_mode ) {
				$entitlement = $this->resolve_entitlement( $request, $post_id, $is_premium, $scope_mode );
				if ( ! $entitlement['open'] ) {
					return $this->response( $post, $is_premium, $entitlement['stage'], $entitlement['remaining'], $entitlement['remainingToRegister'], false, $preview, null );
				}
				// Found live while verifying this fix: this used to hardcode
				// `true` here, copied from the old unconditional-'open'
				// branch it replaced — harmless there, since that branch
				// never carried real entitlement data at all. Now that it
				// does, hardcoding it claimed every anonymous guest reading
				// a free article "isSubscriber":true, which is simply false.
				// Nothing in the SDK reads this field off an 'open' free
				// article today, but it's wrong data regardless of whether
				// anything currently consumes it.
				return $this->response( $post, $is_premium, $entitlement['stage'], $entitlement['remaining'], $entitlement['remainingToRegister'], $entitlement['isSubscriber'], $preview, $content );
			}
			// A free article under Restricted only (or with gating switched off). This used to
			// hardcode isSubscriber `true` — and the SDK strips every ad from the page when it
			// sees that (index.ts → initAdFree()), so every reader of every free article was
			// served ad-free. Only a reader whose own token says they have full access gets it.
			return $this->response( $post, $is_premium, 'open', null, null, self::identify_reader( $request )['fullAccess'], $preview, $content );
		}

		$gift_token = $request->get_header( 'x-gift-token' );
		if ( $gift_token ) {
			$redeemed = $this->redeem_gift( (string) $gift_token, $post_id );
			if ( $redeemed ) {
				return $this->response( $post, $is_premium, 'open', null, null, true, $preview, $content );
			}
		}

		$entitlement = $this->resolve_entitlement( $request, $post_id, $is_premium, $scope_mode );
		if ( $entitlement['open'] ) {
			return $this->response( $post, $is_premium, $entitlement['stage'], $entitlement['remaining'], $entitlement['remainingToRegister'], $entitlement['isSubscriber'], $preview, $content );
		}

		return $this->response( $post, $is_premium, $entitlement['stage'], $entitlement['remaining'], $entitlement['remainingToRegister'], false, $preview, null );
	}

	/**
	 * Field-tested finding (Gating System Field Test, 2026-09-08): this
	 * used to trust the SDK-supplied X-Device-Id header outright — a value
	 * generated by crypto.randomUUID() and stored in the browser's own
	 * localStorage (sdk/src/meter.ts), fully under the reader's control.
	 * localStorage.clear() in an ordinary tab, no incognito/VPN needed,
	 * handed a reader a brand-new device identity and therefore a fresh
	 * meter count, every time.
	 *
	 * A second, durable identity already existed and went completely
	 * unused for this: Bday_Aero_Device_Cookie set a real, server-issued
	 * HTTP cookie (2-year TTL) on every request via `init`, but nothing in
	 * the actual entitlement/counting path ever read it — only a
	 * fire-and-forget analytics ping did. Preferring it here means the
	 * identity that actually drives gating is one the client's JS doesn't
	 * fully control: clearing localStorage alone no longer resets
	 * anything, since the server-set cookie (a separate browser storage
	 * bucket entirely) persists across that. This doesn't defeat a reader
	 * who deliberately clears cookies too, or who switches browsers/uses a
	 * VPN — see meter_ip_fallback_enabled (subscription-service connector
	 * setting) for the complementary, IP-based layer — but it closes the
	 * single-command, no-VPN-needed bypass, which is what most of this
	 * exposure actually was.
	 *
	 * Falls back to the client-supplied header only when no cookie is
	 * present at all (e.g. cookies blocked outright by the reader's
	 * browser) — a device id from *somewhere* is still better than none,
	 * matching the existing fail-closed posture below for a genuinely
	 * empty result.
	 *
	 * Field-tested finding (2026-09-10): the native mobile app calls this
	 * route with a bare fetch() (BDay_Mobile_2026/app/src/lib/api/wpClient.ts)
	 * that never stores or resends Set-Cookie — it has no cookie jar at
	 * all. Bday_Aero_Device_Cookie::maybe_set() then ran unconditionally on
	 * every request's `init` hook, so with no cookie ever arriving from
	 * the app, it minted a brand-new random UUID on every single article
	 * open and that one-shot value won the preference above every time,
	 * completely shadowing the app's actual stable X-Device-Id (SecureStore
	 * -persisted, see deviceId.ts). The meter never saw the same device
	 * twice, so `remaining` never moved and every article stayed 'open'.
	 * Same X-App-Channel mobile detection already used below (stage
	 * collapsing) — mobile has no cookie jar, so trust its header
	 * directly instead of entering the cookie-preferring path meant for
	 * browsers.
	 *
	 * Since the 2026-12-21 outage this route is the only place the browser
	 * cookie is issued (Bday_Aero_Device_Cookie::get_or_issue()), not
	 * every request's `init`; see that method for why.
	 */
	/**
	 * Validates the raw wp-admin session cookie directly (bypassing the nonce-gated REST
	 * current-user bootstrap — see resolve_article()'s own docblock for why that's
	 * necessary) and, if it belongs to a bypass-role staff member, returns that WP_User.
	 * Returns null for anything short of that: no cookie, an invalid/expired/tampered one,
	 * or a real staff session whose role isn't in the configured bypass list — Subscriber
	 * (the one role deliberately excluded, so a paying reader who also has a WP account
	 * still goes through the real funnel) falls through here same as a logged-out visitor.
	 */
	private static function wp_session_bypass_user(): ?WP_User {
		$cookie = $_COOKIE[ LOGGED_IN_COOKIE ] ?? '';
		if ( '' === $cookie ) {
			return null;
		}
		$user_id = wp_validate_auth_cookie( $cookie, 'logged_in' );
		if ( ! $user_id ) {
			return null;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User ) {
			return null;
		}
		return Bday_Aero_Content_Gate::current_user_has_bypass_role( $user ) ? $user : null;
	}

	private static function resolve_device_id( WP_REST_Request $request ): string {
		if ( 'mobile' === $request->get_header( 'x-app-channel' ) ) {
			return (string) ( $request->get_header( 'x-device-id' ) ?? '' );
		}

		$cookie_id = Bday_Aero_Device_Cookie::get_or_issue();
		if ( null !== $cookie_id ) {
			return $cookie_id;
		}
		return (string) ( $request->get_header( 'x-device-id' ) ?? '' );
	}

	/**
	 * Reader-reported live: an already-logged-in reader still saw the
	 * register/login gate. Traced to a well-known Apache/CGI/FastCGI
	 * hosting quirk (common on shared/cPanel hosts, unrelated to this
	 * theme's own code): the Authorization header is silently stripped
	 * before it ever reaches PHP unless the server explicitly passes it
	 * through, so $request->get_header('authorization') alone can come
	 * back empty even though the reader's browser genuinely sent it —
	 * every request then falls through to the anonymous/device-based
	 * path below, regardless of how validly signed-in the reader actually
	 * is. This checks every place a host might have put that header
	 * instead of trusting just one, so the fix doesn't also depend on the
	 * server config being correct.
	 */
	private static function get_authorization_header( WP_REST_Request $request ): string {
		$from_request = $request->get_header( 'authorization' );
		if ( $from_request ) {
			return $from_request;
		}
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		}
		// Apache's own name for the header once an internal redirect (e.g.
		// a rewrite rule already present for something unrelated) has
		// touched the request — the single most common place a stripped
		// Authorization header actually turns up.
		if ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}
		if ( function_exists( 'getallheaders' ) ) {
			foreach ( getallheaders() as $name => $value ) {
				if ( 0 === strcasecmp( $name, 'Authorization' ) ) {
					return sanitize_text_field( wp_unslash( $value ) );
				}
			}
		}
		return '';
	}

	/**
	 * Who is asking, from their bearer token. `entitlement` is the verified reader (null for
	 * a guest, an invalid token or a staff token); `fullAccess` is true for an active
	 * subscriber or a staff member in a bypass role, the readers who see everything.
	 * Shared by resolve_entitlement() and resolve_article()'s free-article answer, so the
	 * `isSubscriber` the SDK strips ads on is decided the same way on every path.
	 *
	 * @return array{entitlement: array<string, mixed>|null, fullAccess: bool}
	 */
	private static function identify_reader( WP_REST_Request $request ): array {
		$auth  = self::get_authorization_header( $request );
		$token = str_starts_with( $auth, 'Bearer ' ) ? substr( $auth, 7 ) : null;
		// Delegates the actual "verify this reader's token against the
		// JWKS and check subscriptionStatus" logic to the shared resolver
		// (class-entitlement-resolver.php) — also used by
		// class-content-gate.php's SSR render, so there's exactly one
		// implementation of that check, not two drifting independently.
		$entitlement = null !== $token ? Bday_Aero_Entitlement_Resolver::resolve_for_current_request( $token ) : null;
		if ( null === $entitlement ) {
			return array( 'entitlement' => null, 'fullAccess' => false );
		}

		/**
		 * Launch-blocker decision (bypass_roles has no mobile equivalent — Option B): mirrors
		 * the website's staff/internal bypass_roles setting for mobile. On the website,
		 * Bday_Aero_Content_Gate checks a live WP session's roles directly; a mobile reader
		 * has no WP session at all (auth is purely a subscription-service JWT), so this
		 * resolves the WP user by the token's own `email` claim — always present, every
		 * subscription-service access token is signed with `sub`+`email` — and reuses the
		 * exact same bypass_roles() check via the now-public
		 * Bday_Aero_Content_Gate::current_user_has_bypass_role(), instead of a second,
		 * independently-drifting implementation of the same rule.
		 */
		$email = $entitlement['claims']['email'] ?? null;
		if ( is_string( $email ) && '' !== $email ) {
			$wp_user = get_user_by( 'email', $email );
			if ( $wp_user && Bday_Aero_Content_Gate::current_user_has_bypass_role( $wp_user ) ) {
				return array( 'entitlement' => $entitlement, 'fullAccess' => true );
			}
		}

		/**
		 * A verified, non-staff token only means "this is a real
		 * signed-in reader" — it does NOT mean "this reader has
		 * paid." Bug found live while seeding test content: this
		 * used to return open+isSubscriber unconditionally for any
		 * valid reader token, so every registered-but-free account
		 * read unlimited premium content through the exact route
		 * the SDK uses to unlock articles — the paywall was a
		 * no-op for anyone who'd merely signed up. subscription-
		 * service bakes the real answer into every token it issues
		 * (EntitlementClaimsService, checked on login/register/
		 * refresh/checkout-verify) as `subscriptionStatus`, the
		 * same claim the SDK's own nav-sync.ts already trusts
		 * client-side for UI state — reusing it here, not
		 * inventing a new signal.
		 */
		return array( 'entitlement' => $entitlement, 'fullAccess' => (bool) $entitlement['isSubscriber'] );
	}

	/**
	 * @param bool $is_premium Whether $post_id is premium — needed here (rather than
	 *   re-derived) because both new Hybrid-only reader-facing knobs below
	 *   (registration-exempt terms, the guest-free-articles toggle) only ever apply to
	 *   non-premium content; the caller already knows this (resolve_article() computes
	 *   it before either of its two call sites here), so this avoids a second lookup.
	 * @param string $scope_mode Same reasoning — both knobs are Hybrid-only, per how
	 *   this was asked for; the caller already has this resolved too.
	 * @return array{open: bool, stage: string, remaining: int|null, remainingToRegister: int|null, isSubscriber: bool}
	 */
	private function resolve_entitlement( WP_REST_Request $request, int $post_id, bool $is_premium, string $scope_mode ): array {
		$reader = self::identify_reader( $request );
		if ( $reader['fullAccess'] ) {
			return array( 'open' => true, 'stage' => 'open', 'remaining' => null, 'remainingToRegister' => null, 'isSubscriber' => true );
		}
		$entitlement = $reader['entitlement'];
		// Signed in but not subscribed: same free-article meter an
		// anonymous reader gets, not an automatic pass — falls
		// through to the device-id/meter check below. Remembered
		// so the *stage* we hand back once that meter is
		// exhausted skips register/profile prompts (below).
		$is_authenticated_reader = null !== $entitlement;

		$device_id = self::resolve_device_id( $request );
		if ( '' === $device_id ) {
			return array( 'open' => false, 'stage' => 'paid_lock', 'remaining' => 0, 'remainingToRegister' => 0, 'isSubscriber' => false );
		}

		// Content the current mode never gates — Hybrid: WP-admin's "Registration exceptions"
		// category/tag picker (Sponsored, Partnered Content, etc.; Editor-requested,
		// 2026-09-28); Hard Wall: its "Restriction exceptions" (free without an account).
		// Resolved here, WP-side, since only WordPress knows a post's taxonomy terms;
		// subscription-service (MeterController.check()) re-checks that it applies (same
		// modes, non-premium only) — same defense-in-depth as every other gating decision
		// in this codebase.
		$is_exempt = Bday_Aero_Content_Gate::is_exempt_for_mode( $post_id, $is_premium, $scope_mode );

		$meter = Bday_Aero_Meter_Client::check(
			$device_id,
			$post_id,
			$is_exempt,
			Bday_Aero_Meter_Client::traffic_context_from_request( $request )
		);
		if ( null === $meter ) {
			// Unreachable subscription-service: fail closed, unlike the cosmetic clients.
			return array( 'open' => false, 'stage' => 'paid_lock', 'remaining' => 0, 'remainingToRegister' => 0, 'isSubscriber' => false );
		}

		$stage = $meter['stage'];
		/**
		 * Reader-reported/audited bug: this used to collapse BOTH
		 * register_prompt and profile_prompt straight to paid_lock for any
		 * authenticated reader, on the reasoning that "those steps are
		 * already done for this reader." That's only true of
		 * register_prompt — being signed in *is* having registered, so
		 * that ask is genuinely satisfied and the reader should be let
		 * through to keep reading (not stopped at a Subscribe wall they
		 * haven't earned yet). profile_prompt (funnel stage 3, "Last Name/
		 * Phone/Company") is a *different* ask that registering alone does
		 * not satisfy — collapsing it the same way meant a reader who
		 * registered at stage 2 got jumped straight to the stage-4
		 * Subscribe gate the very next time their count landed in the
		 * stage-3 band, never actually seeing the profile prompt or
		 * getting to read past it. profileComplete (subscription-service's
		 * EntitlementClaimsService, baked into every token it issues) is
		 * the real, persisted signal for whether this reader has actually
		 * done stage 3 — only once that's true does profile_prompt open up
		 * too; until then it stays exactly what the device meter says, so
		 * the reader keeps seeing the prompt (and keeps being asked to
		 * complete it) instead of being routed around it.
		 */
		$is_mobile = 'mobile' === $request->get_header( 'x-app-channel' );

		if ( $is_authenticated_reader ) {
			// The native mobile app has no "complete your profile" surface at all -
			// registration only ever collects email/password/firstName, never the
			// lastName+phone+company profileComplete requires - so that claim can never
			// become true for a mobile account, signed in or not: profile_prompt is
			// unconditionally satisfied for an already-*signed-in* mobile reader. Mobile users
			// are told apart by the X-App-Channel header the app sends on every entitlement
			// request (wpClient.ts's wpEntitledGet) - the web SDK never sends it, so its
			// profileComplete-gated funnel (comment above) is unaffected either way.
			if ( 'register_prompt' === $stage ) {
				$stage = 'open';
			} elseif ( 'profile_prompt' === $stage && ( $is_mobile || ! empty( $entitlement['claims']['profileComplete'] ) ) ) {
				$stage = 'open';
			}
		} elseif ( 'profile_prompt' === $stage && $is_mobile ) {
			/**
			 * Bug found live (this audit, 17 Sep 2026): the block above collapsing
			 * profile_prompt→open for mobile used to run unconditionally, BEFORE the
			 * is_authenticated_reader branch — so it also fired for an anonymous reader whose
			 * device meter alone had crossed into the profile_prompt band, never having
			 * registered at all. That handed every anonymous mobile reader one full bonus
			 * unlocked article at exactly the stage-3 threshold (e.g. their 3rd distinct
			 * article, with default thresholds) before paid_lock resumed at stage 4 — a real
			 * gap in the "N free articles, then register" wall, not the intended fix (which
			 * was only ever meant to rescue an *already-registered* reader from a dead-end
			 * screen mobile can't render). An anonymous reader hasn't satisfied register_prompt
			 * either, so the correct fallback is back to register_prompt — still an actionable
			 * wall, not a silent unlock — never straight to 'open'.
			 */
			$stage = 'register_prompt';
		}

		/**
		 * Site-wide "free reads for guests" toggle (hybrid_guest_free_articles_enabled —
		 * Editor-requested, 2026-09-28). Off by default; Hybrid behaves exactly as it did
		 * before this existed until an admin turns it on. When on, a fully anonymous
		 * reader (no session at all — $is_authenticated_reader is only ever true once a
		 * verified, non-staff token was resolved above) never sees register_prompt or
		 * profile_prompt on a non-premium article. Deliberately its own, separate check
		 * run AFTER the auth-aware collapsing above rather than folded into it — it needs
		 * to catch $stage regardless of how it got there, including the mobile-specific
		 * profile_prompt→register_prompt rewrite just above, and it must never apply to
		 * an authenticated reader (they have their own, already-correct rules above) or
		 * to premium content (a real subscription is still required there).
		 *
		 * Deliberately does NOT change whether this view counts — recordView above still
		 * runs exactly as it does today (see MeterController.check(), untouched by this).
		 * A guest's real position in the funnel keeps advancing silently, same as an
		 * already-registered reader's free reads already do; only what they're SHOWN
		 * changes. That means turning this off again later drops a returning guest back
		 * in at their true, honest count — no jump, no free reset.
		 */
		if ( ! $is_authenticated_reader && ! $is_premium && 'hybrid' === $scope_mode
			&& in_array( $stage, array( 'register_prompt', 'profile_prompt' ), true )
			&& ! empty( Bday_Aero_Paywall_Config_Client::get()['hybrid_guest_free_articles_enabled'] )
		) {
			$stage = 'open';
		}

		// The adjustments above change what this reader sees, but subscription-service recorded
		// the meter's own answer. Report the stage actually shown, so the admin console's funnel
		// counts prompts readers saw, not ones they were let past.
		if ( null !== $meter['eventId'] && $stage !== $meter['stage'] ) {
			Bday_Aero_Meter_Client::record_shown_async( $meter['eventId'], $stage );
		}

		$open = ! in_array( $stage, array( 'paid_lock', 'register_prompt', 'profile_prompt' ), true );
		return array(
			'open'                => $open,
			'stage'               => $stage,
			'remaining'           => $meter['remaining'],
			'remainingToRegister' => $meter['remainingToRegister'] ?? null,
			'isSubscriber'        => false,
		);
	}

	private function redeem_gift( string $token, int $post_id ): bool {
		$base_url = Bday_Aero_Settings::api_base_url();
		if ( '' === $base_url ) {
			return false;
		}
		$response = wp_remote_post(
			$base_url . '/gift/redeem',
			array(
				'timeout' => 5,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'token' => $token ) ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = $body['data'] ?? null;
		return is_array( $data ) && ! empty( $data['valid'] ) && (string) ( $data['postId'] ?? '' ) === (string) $post_id;
	}

	private function response( WP_Post $post, bool $is_premium, string $stage, ?int $remaining, ?int $remaining_to_register, bool $is_subscriber, string $preview, ?string $content ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'id'                  => $post->ID,
				'title'               => get_the_title( $post ),
				'excerpt'             => get_the_excerpt( $post ),
				'isPremium'           => $is_premium,
				'stage'               => $stage,
				'remaining'           => $remaining,
				'remainingToRegister' => $remaining_to_register,
				'isSubscriber'        => $is_subscriber,
				'preview'             => $preview,
				'content'             => $content,
			),
			200
		);

		// Field-tested finding (2026-09-08): this GET route is exactly the shape a full-page
		// cache/CDN keys on (same URL, same method, per-post-id), and it's the actual
		// entitlement body the SDK/mobile app reveal real content from — a bare 200 with no
		// cache-control here is a real risk if any HTML/API caching layer is ever added in
		// front of production, same reasoning as class-content-gate.php's subscriber fast-path.
		//
		// Bug found live (this audit, 17 Sep 2026): this used to only apply when $content was
		// non-null (an unlocked response) — a *locked* response (register_prompt/profile_prompt/
		// paid_lock, content always null) had no cache-control at all, so it could get cached
		// and kept serving a stale "still locked" answer to a reader who has since registered,
		// completed a checkout, or simply crossed into a new meter cycle. Gating needs to stay
		// live in both directions, not just the direction that would leak paid content.
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate' );

		return $response;
	}
}
