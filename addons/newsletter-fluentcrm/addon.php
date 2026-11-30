<?php
/**
 * Addon Name: Newsletter (FluentCRM)
 * Addon Slug: newsletter-fluentcrm
 * Description: Newsletter signup forms and pop-up, served by the AeroPaywall service from FluentCRM.
 * Cache Namespace: newsletter
 * Settings Tab: Newsletter
 * Default: on
 *
 * Signups go through the AeroPaywall service, which owns the FluentCRM
 * connection; which newsletters are offered and the signup pop-up's rules
 * are set in the AeroPaywall console → Newsletters (includes/service.php).
 * The older fc-bridge connection (includes/client.php, the admin-ajax
 * handlers in includes/shortcode.php) stays until the SDK's My Account
 * picker and the mobile app connector move to the service as well.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/client.php';
require_once __DIR__ . '/includes/service.php';
require_once __DIR__ . '/includes/term-newsletters.php';
require_once __DIR__ . '/includes/shortcode.php';
require_once __DIR__ . '/includes/settings.php';
