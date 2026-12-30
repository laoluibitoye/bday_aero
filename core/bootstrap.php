<?php
/**
 * Core load order. Small and stable on purpose — nothing feature-specific
 * lives here; every feature is an add-on under addons/, loaded only if
 * enabled (see Bday_Addon_Loader::boot()).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BDAY_THEME_DIR', get_template_directory() . '/' );
define( 'BDAY_THEME_URI', get_template_directory_uri() . '/' );

require_once BDAY_THEME_DIR . 'core/data/class-query-cache.php';
require_once BDAY_THEME_DIR . 'core/data/class-taxonomy-query-optimizer.php';
require_once BDAY_THEME_DIR . 'core/data/class-archive-main-query.php';
require_once BDAY_THEME_DIR . 'core/data/helpers.php';
require_once BDAY_THEME_DIR . 'core/helpers.php';
require_once BDAY_THEME_DIR . 'core/theme-setup.php';
require_once BDAY_THEME_DIR . 'core/assets.php';
require_once BDAY_THEME_DIR . 'core/addons/class-addon-loader.php';
require_once BDAY_THEME_DIR . 'core/homepage/class-variant-registry.php';
require_once BDAY_THEME_DIR . 'core/homepage/class-section-content.php';
require_once BDAY_THEME_DIR . 'core/homepage/class-custom-sections.php';
require_once BDAY_THEME_DIR . 'core/homepage/class-section-registry.php';
require_once BDAY_THEME_DIR . 'core/homepage/section-sources.php';
require_once BDAY_THEME_DIR . 'core/homepage/hero-lead-lock.php';
require_once BDAY_THEME_DIR . 'core/homepage/data.php';
require_once BDAY_THEME_DIR . 'core/homepage/redesign-data.php';
require_once BDAY_THEME_DIR . 'core/boundary/paywall-contract.php';
require_once BDAY_THEME_DIR . 'core/boundary/aero-paywall-bridge.php';
require_once BDAY_THEME_DIR . 'core/options/class-admin-ui.php';
require_once BDAY_THEME_DIR . 'core/options/class-settings-visibility.php';
require_once BDAY_THEME_DIR . 'core/options/field-types/render.php';
require_once BDAY_THEME_DIR . 'core/options/class-options-framework.php';
require_once BDAY_THEME_DIR . 'core/options/core-tabs.php';
require_once BDAY_THEME_DIR . 'core/homepage/admin.php';
require_once BDAY_THEME_DIR . 'core/homepage/off-the-clock-admin.php';
require_once BDAY_THEME_DIR . 'core/homepage/focus-admin.php';
require_once BDAY_THEME_DIR . 'core/custom-code.php';
require_once BDAY_THEME_DIR . 'core/nav-menu.php';
require_once BDAY_THEME_DIR . 'core/staff.php';
require_once BDAY_THEME_DIR . 'core/editorial-meta.php';
require_once BDAY_THEME_DIR . 'core/migrate.php';

add_action( 'bday_core_loaded', array( 'Bday_Addon_Loader', 'boot' ) );
do_action( 'bday_core_loaded' );

// Templates call these unconditionally. If the Ad Manager add-on is switched
// off they must still exist (and do nothing) rather than fatal the page.
if ( ! function_exists( 'bday_ad_zone' ) ) {
	function bday_ad_zone( string $zone, ?WP_Post $post = null ): void {}
}
if ( ! function_exists( 'bday_ads_inject_in_content' ) ) {
	function bday_ads_inject_in_content( string $html, ?WP_Post $post = null ): string {
		return $html;
	}
}
if ( ! function_exists( 'bday_ads_allowed' ) ) {
	function bday_ads_allowed(): bool {
		return false;
	}
}
if ( ! function_exists( 'bday_page_allows_ads' ) ) {
	function bday_page_allows_ads(): bool {
		return false;
	}
}
