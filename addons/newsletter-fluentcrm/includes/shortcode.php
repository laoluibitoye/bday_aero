<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_shortcode( 'fluentcrm_remote_form', 'bday_newsletter_shortcode' );

/**
 * [fluentcrm_remote_form title="" description="" button_text="" lists="1,2"]: a signup form drawn
 * in the browser from the console's offered newsletters (includes/service.php). `lists` narrows it
 * to those FluentCRM list ids; lists that aren't offered in the console are left out.
 */
function bday_newsletter_shortcode( $atts ): string {
	$atts = shortcode_atts(
		array(
			'title'       => 'Subscribe to our newsletters',
			'description' => 'Stay updated with our latest news and analysis.',
			'button_text' => 'Subscribe',
			'lists'       => '',
		),
		$atts
	);
	$lists = implode( ',', array_filter( array_map( 'intval', explode( ',', (string) $atts['lists'] ) ) ) );
	return bday_newsletter_placeholder(
		'shortcode',
		array(
			'title'       => (string) $atts['title'],
			'description' => (string) $atts['description'],
			'button'      => (string) $atts['button_text'],
			'lists'       => $lists,
		)
	);
}

/**
 * Reader-requested: newsletters + Category Alerts need to render inline
 * inside the SDK's My Account tab and the combined onboarding modal, not
 * only on the dedicated /newsletter-opt-in/ page the [fluentcrm_remote_form]
 * shortcode renders — those SDK mount points have no server-rendered
 * nonce field to read the way the shortcode's own inline script does, so
 * this hands one back in the payload for the SDK to echo on submit.
 * "alertEligibleCategoryIds" is just the category_mappings keys that
 * actually have a list mapped — a category with "— Do not map —" left
 * selected was never meant to trigger an alert either, and this is the
 * same source of truth an admin already fills in for the contextual
 * newsletter box, not a second curation step to maintain.
 */
add_action( 'wp_ajax_bday_newsletter_options', 'bday_newsletter_handle_options' );
add_action( 'wp_ajax_nopriv_bday_newsletter_options', 'bday_newsletter_handle_options' );

function bday_newsletter_handle_options(): void {
	$all_lists    = bday_newsletter_get_lists();
	$visible_ids  = array_map( 'intval', (array) bday_newsletter_setting( 'visible_lists', array() ) );
	$descriptions = (array) bday_newsletter_setting( 'list_descriptions', array() );
	// Category Alerts (paused) only ever applied to categories; tags share the same mapping store.
	$mappings     = array_filter(
		bday_newsletter_term_mappings(),
		static fn( $list_id, $term_id ) => term_exists( (int) $term_id, 'category' ),
		ARRAY_FILTER_USE_BOTH
	);

	$lists = array_values(
		array_map(
			static function ( $list ) use ( $descriptions ) {
				return array(
					'id'          => (int) $list['id'],
					'title'       => $list['title'],
					'description' => (string) ( $descriptions[ $list['id'] ] ?? '' ),
				);
			},
			array_filter( $all_lists, static fn( $l ) => in_array( (int) $l['id'], $visible_ids, true ) )
		)
	);

	$alert_eligible_category_ids = array_values(
		array_map( 'intval', array_keys( array_filter( $mappings, static fn( $list_id ) => (int) $list_id > 0 ) ) )
	);

	wp_send_json_success(
		array(
			'lists'                    => $lists,
			'alertEligibleCategoryIds' => $alert_eligible_category_ids,
			'nonce'                    => wp_create_nonce( 'bday_newsletter_subscribe' ),
		)
	);
}

add_action( 'wp_ajax_bday_newsletter_subscribe', 'bday_newsletter_handle_subscribe' );
add_action( 'wp_ajax_nopriv_bday_newsletter_subscribe', 'bday_newsletter_handle_subscribe' );

/**
 * Two throttles, because nobody has confirmed that REMOTE_ADDR is the
 * reader's real IP behind Cloudflare. If it's a Cloudflare edge address, a
 * tight per-IP limit would block real readers who share that edge. So the
 * per-IP ceiling is loose (30 a minute) and the tight limit is per email
 * address (5 per 10 minutes), which stops anyone hammering one address
 * whichever IP the server sees. Both are soft limits, not a substitute for
 * FluentCRM's own duplicate handling.
 */
function bday_newsletter_rate_limited( string $bucket, int $max, int $window ): bool {
	$key   = 'bday_nl_rl_' . md5( $bucket );
	$count = (int) get_transient( $key );
	if ( $count >= $max ) {
		return true;
	}
	set_transient( $key, $count + 1, $window );
	return false;
}

/**
 * Add-only. Each submit adds the reader to the lists they ticked and never
 * removes them from any other list.
 *
 * It used to also send detach_lists = (every visible list − the ones
 * ticked). The in-article box offers a single list and the My Account
 * picker starts with nothing ticked, so subscribing through either one
 * silently removed the reader from every other newsletter. And because this
 * endpoint accepts any email address without proof of ownership, anyone
 * could take anyone off every list. Removing a list from someone now belongs
 * to the signed-in account flow (the subscription-service newsletters
 * module) and to the unsubscribe link in FluentCRM's own emails.
 */
function bday_newsletter_handle_subscribe(): void {
	// Theme forms post the nonce as bday_newsletter_nonce (the wp_nonce_field name); the SDK sends it as nonce.
	// Before this accepted both, every theme-rendered form failed this check with a bare -1.
	$nonce_field = isset( $_REQUEST['nonce'] ) ? 'nonce' : 'bday_newsletter_nonce'; // phpcs:ignore WordPress.Security.NonceVerification -- choosing which field to verify
	if ( false === check_ajax_referer( 'bday_newsletter_subscribe', $nonce_field, false ) ) {
		wp_send_json_error(
			array(
				'code'    => 'stale_nonce',
				'message' => 'This page has been open for a while. Please refresh it and try again.',
			),
			403
		);
	}

	if ( bday_newsletter_rate_limited( 'ip:' . (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), 30, MINUTE_IN_SECONDS ) ) {
		wp_send_json_error( array( 'message' => 'Too many attempts — please wait a moment and try again.' ), 429 );
	}

	$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
	if ( ! is_email( $email ) ) {
		wp_send_json_error( array( 'message' => 'A valid email is required.' ), 400 );
	}

	if ( bday_newsletter_rate_limited( 'email:' . strtolower( $email ), 5, 10 * MINUTE_IN_SECONDS ) ) {
		wp_send_json_error( array( 'message' => 'Too many attempts — please wait a few minutes and try again.' ), 429 );
	}

	$allowed = array_map( 'intval', (array) bday_newsletter_setting( 'visible_lists', array() ) );
	$lists   = array_values( array_intersect( $allowed, array_map( 'intval', (array) ( $_POST['list_ids'] ?? array() ) ) ) );
	if ( empty( $lists ) ) {
		wp_send_json_error( array( 'message' => 'Choose at least one newsletter.' ), 400 );
	}

	$response = bday_newsletter_api_request(
		'subscribe',
		'POST',
		array(
			'email'        => $email,
			'first_name'   => sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) ),
			'last_name'    => sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) ),
			'lists'        => $lists,
			'detach_lists' => array(),
		)
	);

	if ( is_wp_error( $response ) ) {
		// The raw error (a cURL timeout, "settings are incomplete") is for admins, not readers.
		error_log( 'BDay newsletter subscribe failed: ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		wp_send_json_error( array( 'message' => 'We couldn\'t complete your signup just now. Please try again in a few minutes.' ), 502 );
	}
	wp_send_json_success( array( 'message' => 'You\'re subscribed.' ) );
}

/**
 * End-of-article signup box for the newsletter assigned to the post's tags or
 * categories (see includes/term-newsletters.php).
 *
 * It is skipped in these cases:
 * - AMP pages: they can't run the newsletter script.
 * - Anything that runs the_content outside the article body: the footer's
 *   pop-up zone (every pop-up on a mapped-category article was getting its
 *   own copy of this box) and wp_head/wp_footer callbacks.
 *
 * in_the_loop() can't be the guard: single.php calls the_post() once and
 * never calls have_posts() again, so the loop flag stays on through the
 * footer.
 */
add_filter(
	'the_content',
	static function ( string $content ): string {
		if ( ! is_single() || ! is_main_query() ) {
			return $content;
		}
		if ( doing_action( 'bday_popup_zone' ) || doing_action( 'wp_head' ) || doing_action( 'wp_footer' ) ) {
			return $content;
		}
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return $content;
		}

		// The newsletters assigned to this article's tags and categories, most specific first
		// (includes/term-newsletters.php). The browser shows the first one the console offers and the
		// reader doesn't already get (includes/service.php → newsletter/ui.js).
		$candidates = bday_newsletter_candidates_for_post( (int) get_the_ID() );
		if ( empty( $candidates ) ) {
			return $content;
		}
		return $content . bday_newsletter_placeholder(
			'inline',
			array(
				'candidates' => (string) wp_json_encode( $candidates ),
				// Read by the previous script version, which a cached page may still load for a while.
				'list-id'    => (string) $candidates[0]['id'],
				'label'      => $candidates[0]['label'],
			)
		);
	}
);
