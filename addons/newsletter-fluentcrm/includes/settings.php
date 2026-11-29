<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter(
	'bday_settings_schema',
	static function ( array $schema ): array {
		$schema['newsletter'] = array(
			'tab_label' => 'Newsletter',
			'group'     => 'editorial', // the category mapping is the day-to-day setting here
			'option'    => 'bday_addon_newsletter',
			'render'    => 'bday_newsletter_settings_tab',
			'intro'     => 'Which newsletters readers can sign up for, their names and descriptions, and the signup pop-up are managed in the AeroPaywall console under Newsletters. This tab maps categories to a newsletter for the "More from our … column" box at the end of articles.',
			'about'     => '<p>The signup forms on this site (the pop-up, the newsletter page, the in-article box) are drawn in the reader\'s browser from the newsletters offered in the console, and sign readers up through the AeroPaywall service, which talks to FluentCRM.</p>',
		);
		return $schema;
	}
);

function bday_newsletter_settings_tab(): void {
	$settings = get_option( 'bday_addon_newsletter', array() );
	$offered  = function_exists( 'bday_newsletter_service_lists' ) ? bday_newsletter_service_lists() : null;
	$mappings = (array) ( $settings['category_mappings'] ?? array() );
	$titles   = array();
	foreach ( (array) $offered as $list ) {
		$titles[ (int) $list['id'] ] = $list['title'];
	}
	?>
	<div class="notice notice-info inline"><p>
		<strong>Newsletters are managed in the AeroPaywall console → Newsletters</strong>: which ones readers can pick, how they're described, the confirmation email and the signup pop-up.
	</p></div>

	<h3>In-article box: category → newsletter</h3>
	<p class="description">Articles in a mapped category end with a "More from our <em>category</em> column" box offering that newsletter. Only newsletters offered in the console can be shown; a mapping to one that isn't offered shows nothing.</p>
	<?php if ( null === $offered ) : ?>
		<div class="notice notice-warning inline"><p>The newsletters offered in the console couldn't be read right now (is AeroPaywall's API address set?). Existing mappings are kept; reload to try again.</p></div>
	<?php elseif ( empty( $offered ) ) : ?>
		<div class="notice notice-warning inline"><p>No newsletters are offered in the console yet, so the in-article box doesn't show anywhere.</p></div>
	<?php endif; ?>
	<table class="widefat striped" style="max-width:650px;"><thead><tr><th>Category</th><th>Newsletter</th></tr></thead><tbody>
		<?php foreach ( get_categories( array( 'hide_empty' => false ) ) as $cat ) : ?>
			<?php $current = (int) ( $mappings[ $cat->term_id ] ?? 0 ); ?>
			<tr>
				<td><?php echo esc_html( $cat->name ); ?></td>
				<td>
					<select name="bday_addon_newsletter[category_mappings][<?php echo esc_attr( $cat->term_id ); ?>]">
						<option value="0">— None —</option>
						<?php foreach ( $titles as $id => $title ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $current, $id ); ?>><?php echo esc_html( $title ); ?></option>
						<?php endforeach; ?>
						<?php if ( $current && ! isset( $titles[ $current ] ) ) : // keep a mapping the console doesn't offer (yet), rather than silently dropping it on save ?>
							<option value="<?php echo esc_attr( $current ); ?>" selected>FluentCRM list <?php echo esc_html( (string) $current ); ?> (not offered in the console)</option>
						<?php endif; ?>
					</select>
				</td>
			</tr>
		<?php endforeach; ?>
	</tbody></table>

	<details style="margin-top:28px;max-width:900px;">
		<summary style="cursor:pointer;font-weight:600;">Legacy FluentCRM connection (still used by the mobile app and the My Account newsletter picker)</summary>
		<?php bday_newsletter_legacy_settings( $settings ); ?>
	</details>
	<?php
}

/** The older fc-bridge connection, kept until the mobile app connector and the SDK's My Account picker move to the service. */
function bday_newsletter_legacy_settings( array $settings ): void {
	$refresh = isset( $_GET['bday_refresh_lists'], $_GET['_wpnonce'] ) && current_user_can( 'manage_options' )
		&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bday_newsletter_refresh_lists' );
	if ( $refresh ) {
		bday_newsletter_refresh_lists();
	}
	$lists        = bday_newsletter_get_lists();
	$visible      = array_map( 'intval', (array) ( $settings['visible_lists'] ?? array() ) );
	$last_error   = get_option( BDAY_NEWSLETTER_LISTS_ERROR_OPTION );
	$refresh_url  = wp_nonce_url( add_query_arg( 'bday_refresh_lists', '1' ), 'bday_newsletter_refresh_lists' );
	$has_password = '' !== (string) ( $settings['api_password'] ?? '' );
	$descriptions = (array) ( $settings['list_descriptions'] ?? array() );
	?>
	<p class="description" style="margin-top:12px;">These go through the remote <code>fc-bridge</code> plugin on the CRM site. The website's own signup forms no longer use them.</p>
	<?php if ( is_array( $last_error ) && ! empty( $last_error['message'] ) ) : ?>
		<div class="notice notice-error inline"><p>
			<strong>The CRM didn't return its lists</strong> (<?php echo esc_html( human_time_diff( (int) $last_error['time'] ) ); ?> ago): <?php echo esc_html( $last_error['message'] ); ?>
			<a href="<?php echo esc_url( $refresh_url ); ?>">Try again</a>
		</p></div>
	<?php endif; ?>
	<table class="form-table" role="presentation"><tbody>
		<tr><th scope="row">Remote server URL</th><td><input type="text" name="bday_addon_newsletter[remote_url]" value="<?php echo esc_attr( $settings['remote_url'] ?? '' ); ?>" class="regular-text" placeholder="https://crm.example.com" /></td></tr>
		<tr><th scope="row">Admin email</th><td><input type="email" name="bday_addon_newsletter[api_username]" value="<?php echo esc_attr( $settings['api_username'] ?? '' ); ?>" class="regular-text" /></td></tr>
		<tr><th scope="row">Application password</th><td><input type="password" name="bday_addon_newsletter[api_password]" value="" autocomplete="new-password" class="regular-text" placeholder="<?php echo $has_password ? esc_attr( 'Saved. Leave blank to keep it.' ) : ''; ?>" /></td></tr>
	</tbody></table>
	<?php if ( ! empty( $lists ) ) : ?>
		<h4>Lists the app and My Account picker may offer</h4>
		<?php foreach ( $lists as $list ) : ?>
			<div style="margin-bottom:10px;">
				<label style="display:block;margin-bottom:4px;font-weight:600;">
					<input type="checkbox" name="bday_addon_newsletter[visible_lists][]" value="<?php echo esc_attr( $list['id'] ); ?>" <?php checked( in_array( (int) $list['id'], $visible, true ) ); ?> />
					<?php echo esc_html( $list['title'] ); ?>
				</label>
				<input type="text" name="bday_addon_newsletter[list_descriptions][<?php echo esc_attr( $list['id'] ); ?>]" value="<?php echo esc_attr( $descriptions[ $list['id'] ] ?? '' ); ?>" class="regular-text" placeholder="One-line description" />
			</div>
		<?php endforeach; ?>
	<?php else : ?>
		<?php // Keep saved values through a save even when the CRM can't be read right now. ?>
		<?php foreach ( $visible as $id ) : ?>
			<input type="hidden" name="bday_addon_newsletter[visible_lists][]" value="<?php echo esc_attr( $id ); ?>" />
		<?php endforeach; ?>
		<?php foreach ( $descriptions as $id => $desc ) : ?>
			<input type="hidden" name="bday_addon_newsletter[list_descriptions][<?php echo esc_attr( $id ); ?>]" value="<?php echo esc_attr( $desc ); ?>" />
		<?php endforeach; ?>
	<?php endif; ?>
	<p><a href="<?php echo esc_url( $refresh_url ); ?>" class="button button-secondary">Sync lists from remote CRM</a></p>
	<?php
}

add_action(
	'admin_init',
	static function (): void {
		register_setting(
			'bday_addon_newsletter',
			'bday_addon_newsletter',
			array(
				'sanitize_callback' => static function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					$mappings = array();
					foreach ( (array) ( $input['category_mappings'] ?? array() ) as $cat_id => $list_id ) {
						$mappings[ (int) $cat_id ] = (int) $list_id;
					}
					$descriptions = array();
					foreach ( (array) ( $input['list_descriptions'] ?? array() ) as $list_id => $desc ) {
						$desc = sanitize_text_field( $desc );
						if ( '' !== $desc ) {
							$descriptions[ (int) $list_id ] = $desc;
						}
					}
					// The password field is rendered empty, so blank means "keep the saved one".
					$password = sanitize_text_field( $input['api_password'] ?? '' );
					if ( '' === $password ) {
						$password = (string) ( get_option( 'bday_addon_newsletter', array() )['api_password'] ?? '' );
					}
					return array(
						'remote_url'        => esc_url_raw( $input['remote_url'] ?? '' ),
						'api_username'      => sanitize_email( $input['api_username'] ?? '' ),
						'api_password'      => $password,
						'visible_lists'     => array_map( 'intval', (array) ( $input['visible_lists'] ?? array() ) ),
						'category_mappings' => $mappings,
						'list_descriptions' => $descriptions,
					);
				},
			)
		);
	}
);

// New credentials should be tried right away, not after the day-long list cache or a failure back-off runs out.
add_action(
	'update_option_bday_addon_newsletter',
	static function ( $old, $new ): void {
		$old = (array) $old;
		$new = (array) $new;
		foreach ( array( 'remote_url', 'api_username', 'api_password' ) as $key ) {
			if ( ( $old[ $key ] ?? '' ) !== ( $new[ $key ] ?? '' ) ) {
				bday_newsletter_refresh_lists();
				return;
			}
		}
	},
	10,
	2
);
