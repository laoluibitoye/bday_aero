<?php
/**
 * Template Name: Newsletter Opt-In
 *
 * Every newsletter offering on one page, each with a description, picked with checkboxes.
 *
 * Two separate offerings share it:
 *  - Newsletters: drawn in the browser from the AeroPaywall console's offered lists
 *    (addons/newsletter-fluentcrm/includes/service.php → assets/src/js/newsletter/ui.js).
 *    Anonymous visitors sign up with their email (add-only, confirmation email first).
 *    Signed-in readers see their real subscriptions ticked and can change them here.
 *  - The Daily Brief: subscription-service's digest preference, a different system, toggled by
 *    the SDK (sdk/src/newsletter-opt-in.ts mounts it into #bday-newsletter-opt-in-brief-toggle-mount,
 *    and only runs when #bday-newsletter-opt-in-form exists, so that wrapper id stays).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<section class="bday-newsletter-opt-in">
	<div class="bday-container bday-newsletter-opt-in__inner" id="bday-newsletter-opt-in-form">
		<header class="bday-newsletter-opt-in__header">
			<span class="bday-eyebrow">Newsletters &amp; Email Briefs</span>
			<h1>Get BusinessDay in your inbox</h1>
			<p class="bday-newsletter-opt-in__subhead">Pick as many as you like — each one covers a different beat, at its own pace. Every email has a one-click unsubscribe link.</p>
		</header>

		<div class="bday-newsletter-opt-in__grid">
			<div class="bday-newsletter-opt-in__card bday-newsletter-opt-in__card--brief" id="bday-newsletter-opt-in-brief-card">
				<div class="bday-newsletter-opt-in__card-body">
					<h3>The Daily Brief</h3>
					<p>A periodic email digest of the stories our editors think you might have missed — pulled from your reading habits and followed topics, not a fixed schedule.</p>
				</div>
				<div class="bday-newsletter-opt-in__card-action" id="bday-newsletter-opt-in-brief-toggle-mount" data-aero-requires-auth>
					<a href="<?php echo esc_url( add_query_arg( 'tab', 'register', bday_paywall_login_url() ) ); ?>" class="bday-newsletter-opt-in__signin-link">Sign in to enable</a>
				</div>
			</div>
		</div>

		<?php
		echo function_exists( 'bday_newsletter_placeholder' ) // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
			? bday_newsletter_placeholder( 'page', array(), 'bday-newsletter-opt-in__form' )
			: '';
		?>
	</div>
</section>
<?php
get_footer();
