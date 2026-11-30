<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter(
	'bday_settings_schema',
	static function ( array $schema ): array {
		$schema['newsletter'] = array(
			'tab_label' => 'Newsletter',
			'group'     => 'editorial', // assigning newsletters to categories and tags is the day-to-day setting here
			'option'    => 'bday_addon_newsletter',
			'render'    => 'bday_newsletter_settings_tab',
			'intro'     => 'Which newsletters readers can sign up for, their names and descriptions, and the signup pop-up are managed in the AeroPaywall console under Newsletters. Here you assign a newsletter to categories and tags: articles in them end with a signup form for that newsletter.',
			'about'     => '<p>The signup forms on this site (the pop-up, the newsletter page, the end-of-article form) are drawn in the reader\'s browser from the newsletters offered in the console, and sign readers up through the AeroPaywall service, which talks to FluentCRM.</p>',
		);
		return $schema;
	}
);

/** One newsletter <select> for the settings tab. Keeps a mapping the console doesn't offer (yet) instead of dropping it on save. */
function bday_newsletter_settings_select( string $name, int $current, array $titles ): string {
	$html = '<select name="' . esc_attr( $name ) . '"><option value="0">— None —</option>';
	foreach ( $titles as $id => $title ) {
		$html .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $current, $id, false ) . '>' . esc_html( $title ) . '</option>';
	}
	if ( $current && ! isset( $titles[ $current ] ) ) {
		$html .= '<option value="' . esc_attr( (string) $current ) . '" selected>FluentCRM list ' . esc_html( (string) $current ) . ' (not offered in the console)</option>';
	}
	return $html . '</select>';
}

function bday_newsletter_settings_tab(): void {
	$settings = get_option( 'bday_addon_newsletter', array() );
	$offered  = function_exists( 'bday_newsletter_service_lists' ) ? bday_newsletter_service_lists() : null;
	$mappings = bday_newsletter_term_mappings();
	$titles   = array();
	foreach ( (array) $offered as $list ) {
		$titles[ (int) $list['id'] ] = $list['title'];
	}
	$assigned_tags = empty( $mappings ) ? array() : get_terms(
		array(
			'taxonomy'   => 'post_tag',
			'include'    => array_keys( $mappings ),
			'hide_empty' => false,
		)
	);
	$assigned_tags = is_array( $assigned_tags ) ? $assigned_tags : array();
	?>
	<div class="notice notice-info inline"><p>
		<strong>Newsletters are managed in the AeroPaywall console → Newsletters</strong>: which ones readers can pick, how they're described, the confirmation email and the signup pop-up.
	</p></div>

	<h3>End-of-article newsletter</h3>
	<p class="description" style="max-width:760px;">Give a category or tag a newsletter, and articles in it end with a signup form for that newsletter only. Readers who already get it don't see the form. When an article has several, a tag wins over a category and the primary category over other categories; if the reader already gets that one, the next one is offered instead. You can also set this on each category's or tag's edit screen (Posts → Categories / Tags). Only newsletters offered in the console can show.</p>
	<?php if ( null === $offered ) : ?>
		<div class="notice notice-warning inline"><p>The newsletters offered in the console couldn't be read right now (is AeroPaywall's API address set?). Existing assignments are kept; reload to try again.</p></div>
	<?php elseif ( empty( $offered ) ) : ?>
		<div class="notice notice-warning inline"><p>No newsletters are offered in the console yet, so no end-of-article form shows anywhere.</p></div>
	<?php endif; ?>

	<h4>Categories</h4>
	<table class="widefat striped" style="max-width:650px;"><thead><tr><th>Category</th><th>Newsletter</th></tr></thead><tbody>
		<?php foreach ( get_categories( array( 'hide_empty' => false ) ) as $cat ) : ?>
			<tr>
				<td><?php echo esc_html( $cat->name ); ?></td>
				<td><?php echo bday_newsletter_settings_select( 'bday_addon_newsletter[category_mappings][' . $cat->term_id . ']', (int) ( $mappings[ $cat->term_id ] ?? 0 ), $titles ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody></table>

	<h4 style="margin-top:24px;">Tags</h4>
	<table class="widefat striped" style="max-width:650px;"><thead><tr><th>Tag</th><th>Newsletter</th></tr></thead><tbody>
		<?php if ( empty( $assigned_tags ) ) : ?>
			<tr><td colspan="2"><em>No tags have a newsletter yet.</em></td></tr>
		<?php endif; ?>
		<?php foreach ( $assigned_tags as $tag ) : ?>
			<tr>
				<td><a href="<?php echo esc_url( get_edit_term_link( $tag ) ); ?>"><?php echo esc_html( $tag->name ); ?></a> <span class="description">(<?php echo esc_html( number_format_i18n( $tag->count ) ); ?> articles)</span></td>
				<td><?php echo bday_newsletter_settings_select( 'bday_addon_newsletter[category_mappings][' . $tag->term_id . ']', (int) $mappings[ $tag->term_id ], $titles ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?></td>
			</tr>
		<?php endforeach; ?>
		<tr>
			<td>
				<label class="screen-reader-text" for="bday-newsletter-new-tag">Tag name or slug</label>
				<input type="text" id="bday-newsletter-new-tag" name="bday_addon_newsletter[new_tag]" class="regular-text" style="max-width:240px;" placeholder="Add a tag (name or slug)" list="bday-newsletter-tags" />
				<datalist id="bday-newsletter-tags">
					<?php foreach ( get_terms( array( 'taxonomy' => 'post_tag', 'orderby' => 'count', 'order' => 'DESC', 'number' => 200, 'hide_empty' => true ) ) ?: array() as $tag ) : ?>
						<option value="<?php echo esc_attr( $tag->name ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
			</td>
			<td><?php echo bday_newsletter_settings_select( 'bday_addon_newsletter[new_tag_list]', 0, $titles ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts ?></td>
		</tr>
	</tbody></table>
	<p class="description">Set a tag to — None — and save to remove it.</p>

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
					// term_id → list id for categories and tags (term ids are unique across taxonomies).
					$mappings = array();
					foreach ( (array) ( $input['category_mappings'] ?? array() ) as $term_id => $list_id ) {
						if ( (int) $term_id > 0 && (int) $list_id > 0 ) {
							$mappings[ (int) $term_id ] = (int) $list_id;
						}
					}
					// "Add a tag" row on the settings tab: a tag name or slug plus a newsletter.
					$new_tag  = trim( sanitize_text_field( wp_unslash( (string) ( $input['new_tag'] ?? '' ) ) ) );
					$new_list = (int) ( $input['new_tag_list'] ?? 0 );
					if ( '' !== $new_tag && $new_list > 0 ) {
						$tag = get_term_by( 'name', $new_tag, 'post_tag' ) ?: get_term_by( 'slug', sanitize_title( $new_tag ), 'post_tag' );
						if ( $tag instanceof WP_Term ) {
							$mappings[ $tag->term_id ] = $new_list;
						} else {
							add_settings_error( 'bday_addon_newsletter', 'bday_newsletter_tag', sprintf( 'There’s no tag called “%s”, so it wasn’t added.', $new_tag ) );
						}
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
