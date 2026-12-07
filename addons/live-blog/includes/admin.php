<?php
/**
 * Live Blog in wp-admin:
 *   - a "Live blog" box on posts (turn it on, Live / Ended, post an update);
 *   - a "Live blog" box on each update (which blog, key event, pin, label);
 *   - the Live updates list: which blog each belongs to, a per-blog filter;
 *   - a "Live blog" state next to the title in the Posts list.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Live blogs an update can be attached to, newest activity first. */
function bday_liveblog_admin_blogs(): array {
	return Bday_Query_Cache::posts(
		'live_blog',
		'admin-blogs',
		array(
			'post_type'        => 'post',
			'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
			'meta_key'         => BDAY_LB_META_ENABLED, // phpcs:ignore WordPress.DB.SlowDBQuery -- admin only, cached.
			'meta_value'       => '1', // phpcs:ignore WordPress.DB.SlowDBQuery
			'posts_per_page'   => 50,
			'orderby'          => 'modified',
			'order'            => 'DESC',
			'suppress_filters' => true,
		),
		MINUTE_IN_SECONDS
	);
}

function bday_liveblog_new_update_url( int $blog_id ): string {
	return add_query_arg(
		array(
			'post_type' => BDAY_LB_UPDATE_TYPE,
			'live_blog' => $blog_id,
		),
		admin_url( 'post-new.php' )
	);
}

function bday_liveblog_updates_list_url( int $blog_id ): string {
	return add_query_arg(
		array(
			'post_type' => BDAY_LB_UPDATE_TYPE,
			'live_blog' => $blog_id,
		),
		admin_url( 'edit.php' )
	);
}

add_action(
	'add_meta_boxes',
	static function (): void {
		add_meta_box( 'bday-liveblog', 'Live blog', 'bday_liveblog_post_metabox', 'post', 'side', 'high' );
		add_meta_box( 'bday-liveblog-update', 'Live blog', 'bday_liveblog_update_metabox', BDAY_LB_UPDATE_TYPE, 'side', 'high' );
	}
);

/* ---------------------------------------------------------------------
 * The box on a post.
 * ------------------------------------------------------------------- */

function bday_liveblog_post_metabox( WP_Post $post ): void {
	wp_nonce_field( 'bday_liveblog_post', 'bday_liveblog_post_nonce' );
	$enabled = '1' === get_post_meta( $post->ID, BDAY_LB_META_ENABLED, true );
	$status  = bday_liveblog_status( $post->ID );
	$saved   = 'auto-draft' !== $post->post_status;
	?>
	<style>
		.bday-lb-box p { margin: 0 0 10px; }
		.bday-lb-box fieldset { margin: 4px 0 12px; }
		.bday-lb-box fieldset label { display: block; margin: 4px 0; }
		.bday-lb-box .bday-lb-box__stats { padding: 8px 10px; background: #f6f7f7; border-left: 3px solid #E30613; }
		.bday-lb-box .button-primary { margin: 4px 6px 4px 0; }
	</style>
	<div class="bday-lb-box">
		<p><label><input type="checkbox" name="bday_lb_enabled" value="1" <?php checked( $enabled ); ?> /> <strong>Run this post as a live blog</strong></label></p>
		<p class="description">The post body becomes the "Key points" box at the top; updates appear below it as a timeline.</p>

		<fieldset>
			<legend><strong>Coverage</strong></legend>
			<label><input type="radio" name="bday_lb_status" value="live" <?php checked( 'live', $status ); ?> /> Live: readers see new updates as they're posted</label>
			<label><input type="radio" name="bday_lb_status" value="ended" <?php checked( 'ended', $status ); ?> /> Ended: shows "coverage has ended", stops checking</label>
		</fieldset>

		<?php if ( $enabled && $saved ) : ?>
			<?php
			$index = bday_liveblog_index( $post->ID );
			?>
			<p class="bday-lb-box__stats">
				<?php
				echo esc_html(
					sprintf(
						'%1$s published%2$s',
						1 === $index['count'] ? '1 update' : $index['count'] . ' updates',
						$index['latest_ts'] ? ' · latest ' . human_time_diff( $index['latest_ts'] ) . ' ago' : ''
					)
				);
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( bday_liveblog_new_update_url( $post->ID ) ); ?>" target="_blank" rel="noopener">Post an update</a>
				<a class="button" href="<?php echo esc_url( bday_liveblog_updates_list_url( $post->ID ) ); ?>">All updates</a>
			</p>
			<p class="description">Post an update opens in a new tab, so this post stays open. Keep the post itself for the headline, summary and status.</p>
		<?php elseif ( $enabled ) : ?>
			<p class="description">Save the post (a draft is fine) to start adding updates.</p>
		<?php endif; ?>
	</div>
	<?php
}

add_action(
	'save_post_post',
	static function ( int $post_id ): void {
		if ( ! isset( $_POST['bday_liveblog_post_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['bday_liveblog_post_nonce'] ), 'bday_liveblog_post' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$was_enabled = '1' === get_post_meta( $post_id, BDAY_LB_META_ENABLED, true );
		$enabled     = ! empty( $_POST['bday_lb_enabled'] );
		if ( $enabled ) {
			update_post_meta( $post_id, BDAY_LB_META_ENABLED, '1' );
		} else {
			delete_post_meta( $post_id, BDAY_LB_META_ENABLED );
		}
		if ( $was_enabled !== $enabled ) {
			Bday_Query_Cache::forget( 'live_blog', 'admin-blogs' );
		}

		// The box is on every post; only a live blog gets a status stored, so
		// ordinary articles don't each pick up a meta row on save.
		if ( $enabled ) {
			$old_status = bday_liveblog_status( $post_id );
			$new_status = ( isset( $_POST['bday_lb_status'] ) && 'ended' === $_POST['bday_lb_status'] ) ? 'ended' : 'live';
			update_post_meta( $post_id, BDAY_LB_META_STATUS, $new_status );
			if ( 'ended' === $new_status && 'ended' !== $old_status ) {
				update_post_meta( $post_id, BDAY_LB_META_ENDED_AT, time() );
			} elseif ( 'live' === $new_status ) {
				delete_post_meta( $post_id, BDAY_LB_META_ENDED_AT );
			}
		}
		// model.php bumps the revision at priority 20, after this.
	},
	10
);

add_filter(
	'display_post_states',
	static function ( array $states, WP_Post $post ): array {
		if ( bday_liveblog_is_live_blog( $post ) ) {
			$states['bday_liveblog'] = 'ended' === bday_liveblog_status( $post->ID ) ? 'Live blog (ended)' : 'Live blog';
		}
		return $states;
	},
	10,
	2
);

/* ---------------------------------------------------------------------
 * The box on an update.
 * ------------------------------------------------------------------- */

function bday_liveblog_update_metabox( WP_Post $post ): void {
	wp_nonce_field( 'bday_liveblog_update', 'bday_liveblog_update_nonce' );
	$parent = (int) $post->post_parent;
	$blogs  = bday_liveblog_admin_blogs();
	$ids    = wp_list_pluck( $blogs, 'ID' );
	if ( $parent && ! in_array( $parent, array_map( 'intval', $ids ), true ) && get_post( $parent ) ) {
		array_unshift( $blogs, get_post( $parent ) );
	}
	$label = (string) get_post_meta( $post->ID, BDAY_LB_META_LABEL, true );
	?>
	<style>
		.bday-lb-box p { margin: 0 0 12px; }
		.bday-lb-box select { width: 100%; }
		.bday-lb-box label.bday-lb-box__check { display: block; margin: 6px 0; }
	</style>
	<div class="bday-lb-box">
		<p>
			<label for="bday-lb-parent"><strong>Live blog</strong></label><br />
			<select id="bday-lb-parent" name="bday_lb_parent">
				<option value="0">Choose a live blog…</option>
				<?php foreach ( $blogs as $blog ) : ?>
					<option value="<?php echo esc_attr( (string) $blog->ID ); ?>" <?php selected( $parent, (int) $blog->ID ); ?>>
						<?php echo esc_html( wp_html_excerpt( get_the_title( $blog ), 60, '…' ) . ( 'ended' === bday_liveblog_status( (int) $blog->ID ) ? ' (ended)' : '' ) . ( 'publish' !== $blog->post_status ? ' (' . $blog->post_status . ')' : '' ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</p>

		<label class="bday-lb-box__check"><input type="checkbox" name="bday_lb_key" value="1" <?php checked( '1', get_post_meta( $post->ID, BDAY_LB_META_KEY_EVENT, true ) ); ?> /> <strong>Key event</strong>: listed under Key events, and in the "Key events" filter</label>
		<label class="bday-lb-box__check"><input type="checkbox" name="bday_lb_pinned" value="1" <?php checked( '1', get_post_meta( $post->ID, BDAY_LB_META_PINNED, true ) ); ?> /> <strong>Pin to top</strong>: stays above the timeline until unpinned</label>

		<p style="margin-top:12px">
			<label for="bday-lb-label"><strong>Label</strong></label><br />
			<select id="bday-lb-label" name="bday_lb_label">
				<option value="">None</option>
				<?php foreach ( bday_liveblog_labels() as $slug => $text ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $label, $slug ); ?>><?php echo esc_html( $text ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>

		<p class="description">The headline is optional; a short update can be just the text. The time shown is the publish time, which you can change in the Publish panel.</p>

		<?php if ( $parent && 'publish' === $post->post_status ) : ?>
			<p><a href="<?php echo esc_url( get_permalink( $post ) ); ?>" target="_blank" rel="noopener">View on the live blog ↗</a></p>
		<?php endif; ?>
	</div>
	<?php
}

add_action(
	'save_post_' . BDAY_LB_UPDATE_TYPE,
	static function ( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST['bday_liveblog_update_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['bday_liveblog_update_nonce'] ), 'bday_liveblog_update' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		foreach ( array(
			'bday_lb_key'    => BDAY_LB_META_KEY_EVENT,
			'bday_lb_pinned' => BDAY_LB_META_PINNED,
		) as $field => $meta_key ) {
			if ( ! empty( $_POST[ $field ] ) ) {
				update_post_meta( $post_id, $meta_key, '1' );
			} else {
				delete_post_meta( $post_id, $meta_key );
			}
		}

		$label = isset( $_POST['bday_lb_label'] ) ? sanitize_key( wp_unslash( $_POST['bday_lb_label'] ) ) : '';
		if ( isset( bday_liveblog_labels()[ $label ] ) ) {
			update_post_meta( $post_id, BDAY_LB_META_LABEL, $label );
		} else {
			delete_post_meta( $post_id, BDAY_LB_META_LABEL );
		}

		// The parent is written straight to the row, not through
		// wp_update_post(), which would re-enter this save_post handler.
		$old_parent = (int) $post->post_parent;
		$new_parent = isset( $_POST['bday_lb_parent'] ) ? absint( $_POST['bday_lb_parent'] ) : $old_parent;
		if ( $new_parent && ( ! bday_liveblog_is_live_blog( $new_parent ) || ! current_user_can( 'edit_post', $new_parent ) ) ) {
			$new_parent = $old_parent;
		}
		if ( $new_parent !== $old_parent ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_parent' => $new_parent ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
			bday_liveblog_bump( $old_parent, false ); // It left that blog.
			// model.php bumps the new parent at priority 20; it reads the
			// fresh row because clean_post_cache() just ran.
		}
		if ( $new_parent ) {
			update_user_meta( get_current_user_id(), 'bday_lb_last_blog', $new_parent );
		}
	},
	10,
	2
);

/**
 * "Post an update" links carry ?live_blog={id}; the new update is attached
 * to that blog from the moment WordPress creates its draft. Without it
 * (e.g. "Add new" after publishing), the reporter's last live blog is used
 * while it's still live, so posting a run of updates needs no re-picking.
 */
add_filter(
	'wp_insert_post_data',
	static function ( array $data ): array {
		global $pagenow;
		if ( 'post-new.php' !== $pagenow || BDAY_LB_UPDATE_TYPE !== $data['post_type'] || 'auto-draft' !== $data['post_status'] || ! empty( $data['post_parent'] ) ) {
			return $data;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only pre-selects a value the editor can change.
		$blog_id = isset( $_GET['live_blog'] ) ? absint( $_GET['live_blog'] ) : 0;
		if ( ! $blog_id ) {
			$last    = (int) get_user_meta( get_current_user_id(), 'bday_lb_last_blog', true );
			$blog_id = ( $last && 'live' === bday_liveblog_status( $last ) ) ? $last : 0;
		}
		if ( $blog_id && bday_liveblog_is_live_blog( $blog_id ) && current_user_can( 'edit_post', $blog_id ) ) {
			$data['post_parent'] = $blog_id;
		}
		return $data;
	}
);

add_filter(
	'enter_title_here',
	static function ( string $text, WP_Post $post ): string {
		return BDAY_LB_UPDATE_TYPE === $post->post_type ? 'Headline (optional)' : $text;
	},
	10,
	2
);

/* ---------------------------------------------------------------------
 * The Live updates list.
 * ------------------------------------------------------------------- */

add_filter(
	'manage_' . BDAY_LB_UPDATE_TYPE . '_posts_columns',
	static function ( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['bday_lb_blog']  = 'Live blog';
				$out['bday_lb_flags'] = 'Shown as';
			}
		}
		return $out;
	}
);

add_action(
	'manage_' . BDAY_LB_UPDATE_TYPE . '_posts_custom_column',
	static function ( string $column, int $post_id ): void {
		$post = get_post( $post_id );
		if ( 'bday_lb_blog' === $column ) {
			$parent = $post ? (int) $post->post_parent : 0;
			if ( ! $parent || ! get_post( $parent ) ) {
				echo '<em>None</em>';
				return;
			}
			printf(
				'<a href="%s">%s</a>',
				esc_url( bday_liveblog_updates_list_url( $parent ) ),
				esc_html( wp_html_excerpt( get_the_title( $parent ), 50, '…' ) )
			);
			return;
		}
		if ( 'bday_lb_flags' === $column ) {
			$flags = array();
			if ( '1' === get_post_meta( $post_id, BDAY_LB_META_PINNED, true ) ) {
				$flags[] = 'Pinned';
			}
			if ( '1' === get_post_meta( $post_id, BDAY_LB_META_KEY_EVENT, true ) ) {
				$flags[] = 'Key event';
			}
			$label = (string) get_post_meta( $post_id, BDAY_LB_META_LABEL, true );
			if ( isset( bday_liveblog_labels()[ $label ] ) ) {
				$flags[] = bday_liveblog_labels()[ $label ];
			}
			echo esc_html( $flags ? implode( ', ', $flags ) : '—' );
		}
	},
	10,
	2
);

// Untitled updates show the start of their text instead of "(no title)".
add_filter(
	'the_title',
	static function ( string $title, $post_id = 0 ): string {
		if ( '' !== $title || ! $post_id || ! function_exists( 'get_current_screen' ) ) {
			return $title;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'edit-' . BDAY_LB_UPDATE_TYPE !== $screen->id ) {
			return $title;
		}
		$post = get_post( $post_id );
		return $post ? '“' . bday_liveblog_update_headline( $post, 10 ) . '”' : $title;
	},
	10,
	2
);

add_action(
	'pre_get_posts',
	static function ( WP_Query $query ): void {
		if ( ! $query->is_main_query() || BDAY_LB_UPDATE_TYPE !== $query->get( 'post_type' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$blog_id = isset( $_GET['live_blog'] ) ? absint( $_GET['live_blog'] ) : 0;
		if ( $blog_id ) {
			$query->set( 'post_parent', $blog_id );
		}
	}
);

add_action(
	'admin_notices',
	static function (): void {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$blog_id = isset( $_GET['live_blog'] ) ? absint( $_GET['live_blog'] ) : 0;
		if ( ! $screen || 'edit-' . BDAY_LB_UPDATE_TYPE !== $screen->id || ! $blog_id || ! get_post( $blog_id ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>Showing updates for <strong>%1$s</strong> (%2$s). <a class="button button-primary" style="margin-left:8px" href="%3$s">Post an update</a> <a class="button" href="%4$s" target="_blank" rel="noopener">Open the live blog ↗</a> <a href="%5$s" style="margin-left:8px">Show all live blogs</a></p></div>',
			esc_html( get_the_title( $blog_id ) ),
			'ended' === bday_liveblog_status( $blog_id ) ? 'ended' : 'live',
			esc_url( bday_liveblog_new_update_url( $blog_id ) ),
			esc_url( get_permalink( $blog_id ) ),
			esc_url( admin_url( 'edit.php?post_type=' . BDAY_LB_UPDATE_TYPE ) )
		);
	}
);
