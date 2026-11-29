<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_shortcode( 'fluentcrm_remote_form', 'bday_newsletter_shortcode' );

function bday_newsletter_shortcode( $atts ): string {
	$atts = shortcode_atts(
		array(
			'title'       => 'Subscribe to our Newsletter',
			'description' => 'Stay updated with our latest news and analysis.',
			'button_text' => 'Subscribe',
			'lists'       => '',
		),
		$atts
	);

	$all_lists = bday_newsletter_get_lists();
	$visible_ids = '' !== $atts['lists']
		? array_map( 'intval', explode( ',', $atts['lists'] ) )
		: array_map( 'intval', (array) bday_newsletter_setting( 'visible_lists', array() ) );

	$lists = array_values( array_filter( $all_lists, static fn( $l ) => in_array( (int) $l['id'], $visible_ids, true ) ) );
	if ( empty( $lists ) ) {
		return '';
	}

	ob_start();
	?>
	<div class="bday-newsletter-form">
		<?php if ( $atts['title'] ) : ?><h3><?php echo esc_html( $atts['title'] ); ?></h3><?php endif; ?>
		<?php if ( $atts['description'] ) : ?><p><?php echo esc_html( $atts['description'] ); ?></p><?php endif; ?>
		<?php bday_newsletter_render_form_fields( $lists, $atts['button_text'] ); ?>
	</div>
	<?php
	return (string) ob_get_clean();
}

/**
 * method="post" matters when the script hasn't loaded yet (or failed to).
 * The browser's default GET submit would put the reader's email in the page
 * URL, where Cloudflare, analytics and server logs would record it.
 */
function bday_newsletter_render_form_fields( array $lists, string $button_text ): void {
	bday_newsletter_enqueue_form_script();
	?>
	<form class="bday-newsletter-form__form" method="post">
		<?php wp_nonce_field( 'bday_newsletter_subscribe', 'bday_newsletter_nonce' ); ?>
		<div class="bday-newsletter-form__row">
			<input type="text" name="first_name" placeholder="First name" required>
			<input type="text" name="last_name" placeholder="Last name" required>
		</div>
		<input type="email" name="email" placeholder="Email address" required>
		<div class="bday-newsletter-form__lists">
			<?php foreach ( $lists as $list ) : ?>
				<label><input type="checkbox" name="list_ids[]" value="<?php echo esc_attr( $list['id'] ); ?>" checked> <?php echo esc_html( $list['title'] ); ?></label>
			<?php endforeach; ?>
		</div>
		<button type="submit"><?php echo esc_html( $button_text ); ?></button>
		<div class="bday-newsletter-form__message" role="status"></div>
	</form>
	<?php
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
	$mappings     = (array) bday_newsletter_setting( 'category_mappings', array() );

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
 * Called by whatever renders a signup form, so the handler loads on every
 * page that has one. It used to load only on singular pages, so a form in a
 * pop-up or on the homepage or an archive fell back to a plain browser
 * submit. Forms rendered from the footer's pop-up zone still work, because
 * that zone runs before wp_footer() prints footer scripts.
 */
function bday_newsletter_enqueue_form_script(): void {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	wp_register_script( 'bday-newsletter', false, array(), null, true );
	wp_enqueue_script( 'bday-newsletter' );
	wp_add_inline_script( 'bday-newsletter', bday_newsletter_inline_js( admin_url( 'admin-ajax.php' ) ) );
}

/**
 * One delegated submit listener, so forms added later (pop-ups) are covered
 * too.
 *
 * - A stale nonce (the page HTML is edge-cached) gets one silent retry with
 *   a fresh nonce from bday_newsletter_options.
 * - On success only the visible text fields are cleared. Before, the whole
 *   form was reset, which wiped the hidden identity fields
 *   sdk/newsletter-opt-in.ts fills in for signed-in readers, so their
 *   second submit failed.
 */
function bday_newsletter_inline_js( string $ajax_url ): string {
	$url = wp_json_encode( $ajax_url );
	return <<<JS
(function () {
	if (window.bdayNewsletterFormsBound) return;
	window.bdayNewsletterFormsBound = true;
	var ajaxUrl = {$url};

	function show(form, text, ok) {
		var msg = form.querySelector('.bday-newsletter-form__message');
		if (!msg) return;
		msg.textContent = text;
		msg.className = 'bday-newsletter-form__message ' + (ok ? 'is-success' : 'is-error');
	}

	function freshNonce() {
		return fetch(ajaxUrl + '?action=bday_newsletter_options', { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (j) { return j && j.success && j.data ? j.data.nonce : null; })
			.catch(function () { return null; });
	}

	function send(form, retried) {
		var data = new FormData(form);
		data.append('action', 'bday_newsletter_subscribe');
		return fetch(ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' })
			.then(function (r) { return r.json().catch(function () { return null; }); })
			.then(function (json) {
				var stale = json === -1 || (json && json.data && json.data.code === 'stale_nonce');
				if (!stale || retried) return json;
				return freshNonce().then(function (nonce) {
					var field = form.querySelector('[name="bday_newsletter_nonce"]');
					if (!nonce || !field) return json;
					field.value = nonce;
					return send(form, true);
				});
			});
	}

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || !form.matches || !form.matches('.bday-newsletter-form__form')) return;
		e.preventDefault();
		if (!form.querySelector('input[name="list_ids[]"]:checked')) {
			show(form, 'Choose at least one newsletter.', false);
			return;
		}
		var button = form.querySelector('[type="submit"]');
		if (button) button.disabled = true;
		send(form, false)
			.then(function (json) {
				var ok = !!(json && json.success);
				var text = json && json.data && json.data.message;
				show(form, text || (ok ? 'You\'re subscribed.' : 'Something went wrong. Please try again.'), ok);
				if (ok) {
					form.querySelectorAll('input[type="text"], input[type="email"]').forEach(function (input) {
						if (!input.closest('[hidden]')) input.value = '';
					});
				}
			})
			.catch(function () { show(form, 'Connection failed. Please check your connection and try again.', false); })
			.then(function () { if (button) button.disabled = false; });
	});
})();
JS;
}

/**
 * Contextual "subscribe to this column's newsletter" box appended to single
 * posts that are in a mapped category.
 *
 * It is skipped in these cases:
 * - AMP pages: they can't run the submit script, and the AMP plugin rewrites
 *   forms.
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

		$mappings = (array) bday_newsletter_setting( 'category_mappings', array() );
		$list_id  = 0;
		$category = null;
		foreach ( get_the_category() as $cat ) {
			if ( ! empty( $mappings[ $cat->term_id ] ) ) {
				$list_id  = (int) $mappings[ $cat->term_id ];
				$category = $cat;
				break;
			}
		}
		if ( ! $list_id ) {
			return $content;
		}

		$lists = array_values( array_filter( bday_newsletter_get_lists(), static fn( $l ) => (int) $l['id'] === $list_id ) );
		if ( empty( $lists ) ) {
			return $content;
		}

		ob_start();
		?>
		<div class="bday-newsletter-contextual">
			<h4>More from our <?php echo esc_html( $category->name ); ?> column</h4>
			<?php bday_newsletter_render_form_fields( $lists, 'Subscribe' ); ?>
		</div>
		<?php
		return $content . (string) ob_get_clean();
	}
);
