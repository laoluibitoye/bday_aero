<?php
/**
 * Newsletter signups through the AeroPaywall service.
 *
 * The service (subscription-service src/newsletters) owns the FluentCRM connection. Which lists
 * readers see, their names and descriptions, and every signup pop-up rule are set in the
 * AeroPaywall console → Newsletters. This file:
 *
 * - enqueues assets/src/js/newsletter/index.js, a small module that reads those rules from the
 *   service and lazy-loads the form/pop-up code (ui.js) only when something will show;
 * - prints the page context it needs (API address, page type, captcha site key);
 * - renders placeholders for the opt-in page, the in-article box and the shortcode. The forms are
 *   drawn in the browser, so a page's cached HTML is the same for every reader and rendering a
 *   page never waits on the CRM.
 *
 * The old admin-ajax handlers in shortcode.php stay until the SDK's My Account picker and the
 * mobile app move to the service too.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BDAY_NEWSLETTER_SCRIPT_HANDLE = 'bday-newsletter';

/** The AeroPaywall API base (…/api/v1), or '' when AeroPaywall isn't set up on this site. */
function bday_newsletter_api_base(): string {
	return class_exists( 'Bday_Aero_Settings' ) ? rtrim( Bday_Aero_Settings::api_base_url(), '/' ) : '';
}

/** Which of the console's page types this request is: article, home, section or other. */
function bday_newsletter_page_type(): string {
	if ( is_singular( 'post' ) ) {
		return 'article';
	}
	if ( is_front_page() || is_home() ) {
		return 'home';
	}
	if ( is_category() || is_tag() || is_tax() ) {
		return 'section';
	}
	return 'other';
}

function bday_newsletter_service_active(): bool {
	if ( is_admin() || '' === bday_newsletter_api_base() ) {
		return false;
	}
	return ! ( function_exists( 'amp_is_request' ) && amp_is_request() );
}

add_action(
	'wp_enqueue_scripts',
	static function (): void {
		if ( ! bday_newsletter_service_active() ) {
			return;
		}
		$src = bday_vite_asset( 'assets/src/js/newsletter/index.js' );
		if ( $src ) {
			wp_enqueue_script( BDAY_NEWSLETTER_SCRIPT_HANDLE, $src, array(), null, array( 'in_footer' => true ) );
		}
	}
);

add_filter(
	'script_loader_tag',
	static function ( string $tag, string $handle ): string {
		return BDAY_NEWSLETTER_SCRIPT_HANDLE === $handle ? str_replace( ' src=', ' type="module" src=', $tag ) : $tag;
	},
	10,
	2
);

/** The context the module reads. Nothing here varies by reader, so cached pages stay correct. */
add_action(
	'wp_footer',
	static function (): void {
		if ( ! bday_newsletter_service_active() || ! wp_script_is( BDAY_NEWSLETTER_SCRIPT_HANDLE, 'enqueued' ) ) {
			return;
		}
		$captcha = null;
		if ( class_exists( 'Bday_Aero_Paywall_Config_Client' ) ) {
			$config  = Bday_Aero_Paywall_Config_Client::get();
			$captcha = $config['captcha'] ?? null;
		}
		$account = class_exists( 'Bday_Aero_Settings' ) ? Bday_Aero_Settings::account_page_url() : '';
		$urls    = class_exists( 'Bday_Aero_Nav_Button' ) ? Bday_Aero_Nav_Button::urls() : array();
		$context = array(
			'apiBaseUrl'        => bday_newsletter_api_base(),
			'pageType'          => bday_newsletter_page_type(),
			'captcha'           => $captcha,
			'accountUrl'        => $account ? add_query_arg( 'tab', 'email-alerts', $account ) : null,
			'privacyUrl'        => get_privacy_policy_url() ?: null,
			// The pop-up's "Browse all newsletters" link.
			'newsletterPageUrl' => class_exists( 'Bday_Aero_Page_Setup' ) ? Bday_Aero_Page_Setup::url_for( 'newsletter' ) : null,
			// Where a subscriber-only newsletter sends readers who can't join it yet.
			'subscribeUrl'      => ( $urls['subscribe'] ?? '' ) ?: null,
			'loginUrl'          => ( $urls['login'] ?? '' ) ?: null,
		);
		echo '<script type="application/json" id="bd-newsletter-context">' . wp_json_encode( $context ) . '</script>' . "\n";
	},
	5
);

/**
 * A placeholder the module turns into a form.
 *
 * @param string               $kind 'page' (opt-in page), 'inline' (in-article box) or 'shortcode'.
 * @param array<string,string> $data data-* attributes (list-id, label, lists, title, description, button).
 */
function bday_newsletter_placeholder( string $kind, array $data = array(), string $class = '' ): string {
	$attrs = ' data-bday-newsletters="' . esc_attr( $kind ) . '"';
	foreach ( $data as $key => $value ) {
		if ( '' !== (string) $value ) {
			$attrs .= ' data-' . esc_attr( $key ) . '="' . esc_attr( (string) $value ) . '"';
		}
	}
	if ( '' !== $class ) {
		$attrs .= ' class="' . esc_attr( $class ) . '"';
	}
	$page     = class_exists( 'Bday_Aero_Page_Setup' ) ? Bday_Aero_Page_Setup::url_for( 'newsletter' ) : null;
	$fallback = $page && 'page' !== $kind
		? '<noscript><p><a href="' . esc_url( $page ) . '">Sign up for our newsletters</a></p></noscript>'
		: '<noscript><p>Newsletter signup needs JavaScript turned on.</p></noscript>';
	return '<div' . $attrs . '>' . $fallback . '</div>';
}

/**
 * The newsletters offered on the site, as the service serves them to readers. Admin use only (the
 * category mapping on the settings tab). A failure isn't cached, so a fix shows up on the next load.
 *
 * @return array<int, array{id:int, title:string}>|null null when the service couldn't be read.
 */
function bday_newsletter_service_lists(): ?array {
	$api = bday_newsletter_api_base();
	if ( '' === $api ) {
		return null;
	}
	$failed = false;
	$lists  = Bday_Query_Cache::remember(
		'newsletter',
		'service_lists',
		static function () use ( $api, &$failed ) {
			$response = wp_remote_get( $api . '/public/newsletters', array( 'timeout' => 5 ) );
			$body     = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $body ) || ! isset( $body['data']['lists'] ) || ! is_array( $body['data']['lists'] ) ) {
				$failed = true;
				return array();
			}
			return array_values(
				array_map(
					static fn( $l ) => array(
						'id'    => (int) $l['id'],
						'title' => (string) $l['title'],
					),
					$body['data']['lists']
				)
			);
		},
		5 * MINUTE_IN_SECONDS
	);
	if ( $failed ) {
		Bday_Query_Cache::forget( 'newsletter', 'service_lists' );
		return null;
	}
	return $lists;
}
