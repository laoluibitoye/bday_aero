<?php
/**
 * Anonymous-reader device identity — same cookie name/TTL/generation as
 * the retired connector-plugin, so an existing reader's meter progress
 * isn't reset by the cutover from plugin to native add-on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bday_Aero_Device_Cookie {

	private const COOKIE_NAME = 'aero_paywall_device_id';
	private const TTL         = 2 * YEAR_IN_SECONDS;

	/**
	 * The reader's device id, issuing the cookie first when the browser
	 * sent none. Called only from the paywall's REST route
	 * (class-mobile-api.php resolve_device_id()), which the SDK calls on
	 * every article page, so every reader with JavaScript still gets the
	 * cookie on their first article.
	 *
	 * This used to run on `init` for every cookie-less request: pages,
	 * feeds, sitemaps, cron. A response that sets a cookie is never
	 * stored by Cloudflare (cf-cache-status: BYPASS) or by Nginx, so each
	 * new reader and every crawler missed both caches and reached PHP,
	 * and a crawl of the archive brought the site down (2026-12-21
	 * outage; 2026-12-18 RDS overload). A page rendered for a reader
	 * without the cookie no longer counts toward their meter server-side
	 * (class-content-gate.php maybe_count_ungated_view()); that matches
	 * the far more common case of Cloudflare serving the page from cache,
	 * where PHP never runs.
	 *
	 * Issues nothing while the paywall is disabled or unlicensed, as the
	 * `init` hook did (it was registered only in that state).
	 */
	public static function get_or_issue(): ?string {
		$id = self::get();
		if ( null !== $id ) {
			return $id;
		}
		if ( headers_sent() || ! Bday_Aero_Settings::enabled() || ! Bday_Aero_License_Client::is_active() ) {
			return null;
		}
		$id = wp_generate_uuid4();
		setcookie( self::COOKIE_NAME, $id, time() + self::TTL, '/' );
		$_COOKIE[ self::COOKIE_NAME ] = $id;
		return $id;
	}

	public static function get(): ?string {
		$id = $_COOKIE[ self::COOKIE_NAME ] ?? null;
		return is_string( $id ) && '' !== $id ? $id : null;
	}
}
