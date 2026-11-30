<?php
/** REST bridge to a remote FluentCRM install. Same wire protocol as before (fc-bridge/v1). */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The last list fetch that worked, so a CRM outage never empties the forms. Not autoloaded. */
const BDAY_NEWSLETTER_LISTS_LAST_GOOD_OPTION = 'bday_newsletter_lists_last_good';
/** The most recent list-fetch error, shown on the settings tab. Not autoloaded. */
const BDAY_NEWSLETTER_LISTS_ERROR_OPTION = 'bday_newsletter_lists_last_error';
/** While set, list reads don't contact the CRM again. */
const BDAY_NEWSLETTER_LISTS_BACKOFF_TRANSIENT = 'bday_newsletter_lists_backoff';

function bday_newsletter_setting( string $key, $default = '' ) {
	$options = get_option( 'bday_addon_newsletter', array() );
	return $options[ $key ] ?? $default;
}

/**
 * @param int $timeout Seconds. Keep it short on anything that runs while a page renders.
 * @return array|WP_Error
 */
function bday_newsletter_api_request( string $endpoint, string $method = 'GET', ?array $body = null, int $timeout = 10 ) {
	$base_url = rtrim( (string) bday_newsletter_setting( 'remote_url' ), '/' );
	$username = (string) bday_newsletter_setting( 'api_username' );
	$password = (string) bday_newsletter_setting( 'api_password' );

	if ( '' === $base_url || '' === $username || '' === $password ) {
		return new WP_Error( 'missing_credentials', 'Remote API settings are incomplete.' );
	}

	$args = array(
		'method'  => $method,
		'timeout' => $timeout,
		'headers' => array(
			'Authorization' => 'Basic ' . base64_encode( $username . ':' . $password ),
			'Content-Type'  => 'application/json; charset=utf-8',
		),
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}

	$response = wp_remote_request( $base_url . '/wp-json/fc-bridge/v1/' . ltrim( $endpoint, '/' ), $args );
	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( $code < 200 || $code >= 300 ) {
		$message = is_array( $data ) && ! empty( $data['message'] ) ? (string) $data['message'] : "HTTP Error {$code}";
		return new WP_Error( 'api_error', $message );
	}
	return is_array( $data ) ? $data : array();
}

/** Admin-entered one-liner for a list (FluentCRM's own API doesn't expose descriptions over this bridge) — see includes/settings.php. */
function bday_newsletter_get_list_description( int $list_id ): string {
	$settings     = get_option( 'bday_addon_newsletter', array() );
	$descriptions = (array) ( $settings['list_descriptions'] ?? array() );
	return (string) ( $descriptions[ $list_id ] ?? '' );
}

/** @return array<int, array<string, mixed>> */
function bday_newsletter_last_good_lists(): array {
	return (array) get_option( BDAY_NEWSLETTER_LISTS_LAST_GOOD_OPTION, array() );
}

/**
 * The CRM's lists, cached for a day.
 *
 * A failed fetch is not cached for that day. It used to be: one CRM timeout
 * stored an empty list for 24 hours and every signup form on the site
 * disappeared. Now a failure returns the last list that worked, drops the
 * cache entry, and holds off contacting the CRM for 5 minutes so an outage
 * doesn't put a remote call into every uncached page render. The timeout is
 * 5 seconds because this runs while pages render (the in-article box and the
 * opt-in page).
 *
 * @return array<int, array<string, mixed>>
 */
function bday_newsletter_get_lists(): array {
	if ( get_transient( BDAY_NEWSLETTER_LISTS_BACKOFF_TRANSIENT ) ) {
		return bday_newsletter_last_good_lists();
	}

	$failed = false;
	$lists  = Bday_Query_Cache::remember(
		'newsletter',
		'lists',
		static function () use ( &$failed ) {
			$response = bday_newsletter_api_request( 'lists', 'GET', null, 5 );
			if ( is_wp_error( $response ) || ! isset( $response['lists']['data'] ) || ! is_array( $response['lists']['data'] ) ) {
				$failed = true;
				update_option(
					BDAY_NEWSLETTER_LISTS_ERROR_OPTION,
					array(
						'message' => is_wp_error( $response ) ? $response->get_error_message() : 'The CRM answered, but not with a list of newsletters.',
						'time'    => time(),
					),
					false
				);
				return bday_newsletter_last_good_lists();
			}

			$fresh = array_values( $response['lists']['data'] );
			update_option( BDAY_NEWSLETTER_LISTS_LAST_GOOD_OPTION, $fresh, false );
			delete_option( BDAY_NEWSLETTER_LISTS_ERROR_OPTION );
			return $fresh;
		},
		DAY_IN_SECONDS
	);

	if ( $failed ) {
		Bday_Query_Cache::forget( 'newsletter', 'lists' );
		set_transient( BDAY_NEWSLETTER_LISTS_BACKOFF_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );
	}

	return is_array( $lists ) ? $lists : array();
}

/** Makes the next bday_newsletter_get_lists() call ask the CRM again (settings saved, "Sync lists" clicked). */
function bday_newsletter_refresh_lists(): void {
	delete_transient( BDAY_NEWSLETTER_LISTS_BACKOFF_TRANSIENT );
	Bday_Query_Cache::forget( 'newsletter', 'lists' );
}
