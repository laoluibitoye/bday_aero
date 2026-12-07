<?php
/**
 * Live Blog data model: the update post type, the meta keys, and the
 * per-blog revision counter everything else is cached against.
 *
 * Revision (`_bday_live_rev` on the live blog): bumped after any change a
 * reader could see (an update published, edited, unpublished, trashed,
 * deleted or moved, or the live blog itself saved). Cached reads in
 * data.php fold it into their keys, so a bump makes every reader's next
 * poll see the change, and nothing is re-queried while it stays the same.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BDAY_LB_UPDATE_TYPE = 'bday_live_update';

// Meta on the live blog (a `post`).
const BDAY_LB_META_ENABLED  = '_bday_liveblog';
const BDAY_LB_META_STATUS   = '_bday_live_status';
const BDAY_LB_META_ENDED_AT = '_bday_live_ended_at';
const BDAY_LB_META_REV      = '_bday_live_rev';

// Meta on each update.
const BDAY_LB_META_KEY_EVENT = '_bday_live_key';
const BDAY_LB_META_PINNED    = '_bday_live_pinned';
const BDAY_LB_META_LABEL     = '_bday_live_label';

add_action(
	'init',
	static function (): void {
		register_post_type(
			BDAY_LB_UPDATE_TYPE,
			array(
				'labels'              => array(
					'name'               => 'Live updates',
					'singular_name'      => 'Live update',
					'menu_name'          => 'Live updates',
					'add_new'            => 'Post an update',
					'add_new_item'       => 'Post a live update',
					'edit_item'          => 'Edit live update',
					'new_item'           => 'New live update',
					'all_items'          => 'All live updates',
					'search_items'       => 'Search live updates',
					'not_found'          => 'No live updates yet.',
					'not_found_in_trash' => 'No live updates in the bin.',
				),
				// Not public: an update has no page of its own. Its link is
				// the live blog's URL plus #update-{id} (post_type_link
				// filter below), and it never reaches search, feeds or
				// sitemaps on its own.
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_admin_bar'   => true,
				// Block editor, so updates get images, embeds, quotes and
				// lists like any article.
				'show_in_rest'        => true,
				'menu_position'       => 6,
				'menu_icon'           => 'dashicons-rss',
				'supports'            => array( 'title', 'editor', 'author', 'revisions' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				'rewrite'             => false,
				'query_var'           => false,
				'has_archive'         => false,
				'delete_with_user'    => false,
			)
		);
	}
);

/** Is this post a live blog? Only standard posts can be. */
function bday_liveblog_is_live_blog( $post ): bool {
	$post = get_post( $post );
	if ( ! $post instanceof WP_Post || 'post' !== $post->post_type ) {
		return false;
	}
	return '1' === get_post_meta( $post->ID, BDAY_LB_META_ENABLED, true );
}

/** 'live' or 'ended'. A live blog with no status saved yet is live. */
function bday_liveblog_status( int $blog_id ): string {
	return 'ended' === get_post_meta( $blog_id, BDAY_LB_META_STATUS, true ) ? 'ended' : 'live';
}

function bday_liveblog_rev( int $blog_id ): int {
	return (int) get_post_meta( $blog_id, BDAY_LB_META_REV, true );
}

/**
 * Labels an editor can put on an update, shown as a small chip above its
 * headline. Filterable so the desk can add its own.
 *
 * @return array<string, string> slug => label
 */
function bday_liveblog_labels(): array {
	return (array) apply_filters(
		'bday_liveblog_labels',
		array(
			'breaking'   => 'Breaking',
			'analysis'   => 'Analysis',
			'statement'  => 'Statement',
			'watch'      => 'Watch',
			'correction' => 'Correction',
		)
	);
}

/** @return array{poll_interval:int, per_page:int, card_badge:bool} */
function bday_liveblog_settings(): array {
	$saved = get_option( 'bday_addon_live_blog', array() );
	$saved = is_array( $saved ) ? $saved : array();
	return array(
		'poll_interval' => max( 15, (int) ( $saved['poll_interval'] ?? 30 ) ),
		'per_page'      => min( 50, max( 5, (int) ( $saved['per_page'] ?? 20 ) ) ),
		'card_badge'    => array_key_exists( 'card_badge', $saved ) ? (bool) $saved['card_badge'] : true,
	);
}

/**
 * Records that a live blog changed. Bumps its revision and, when an update
 * was published or changed, moves the live blog's own "modified" time to
 * now so sitemaps, feeds and page caches see it as fresh.
 *
 * The modified time is written directly rather than through
 * wp_update_post(). That would fire save_post for the live blog on every
 * update, which bumps every homepage/listing cache namespace
 * (class-query-cache.php), and on a busy live blog that is a cache reset
 * every few minutes.
 */
function bday_liveblog_bump( int $blog_id, bool $touch_modified = true ): void {
	if ( $blog_id <= 0 || ! bday_liveblog_is_live_blog( $blog_id ) ) {
		return;
	}

	update_post_meta( $blog_id, BDAY_LB_META_REV, bday_liveblog_rev( $blog_id ) + 1 );

	if ( $touch_modified ) {
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $blog_id )
		);
		clean_post_cache( $blog_id );
	}

	/**
	 * Fires after a live blog changed. A page-cache or CDN purge for the
	 * live blog's URL belongs here.
	 */
	do_action( 'bday_liveblog_changed', $blog_id );
}

// An update was saved (created, edited, published, unpublished, scheduled
// one went out). Priority 20 so the editor box's own save (admin.php,
// priority 10) has already stored the parent and flags.
add_action(
	'save_post_' . BDAY_LB_UPDATE_TYPE,
	static function ( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		bday_liveblog_bump( (int) $post->post_parent, 'publish' === $post->post_status );
	},
	20,
	2
);

// The live blog itself was saved: status, headline or Key points may have
// changed. Its own modified time already moved, so no touch. Priority 20
// so the Live blog box (admin.php, priority 10) has stored the status.
add_action(
	'save_post_post',
	static function ( int $post_id ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		bday_liveblog_bump( $post_id, false );
	},
	20
);

// Trash and restore. save_post also fires for these on current WordPress,
// but the explicit hooks keep it right if that ever changes.
foreach ( array( 'trashed_post', 'untrashed_post' ) as $bday_lb_hook ) {
	add_action(
		$bday_lb_hook,
		static function ( int $post_id ): void {
			$post = get_post( $post_id );
			if ( $post && BDAY_LB_UPDATE_TYPE === $post->post_type ) {
				bday_liveblog_bump( (int) $post->post_parent, false );
			}
		}
	);
}
unset( $bday_lb_hook );

// Permanent delete. Bumped *after* the row is gone, so a poll that lands in
// between can't cache the deleted update under the new revision.
add_action(
	'deleted_post',
	static function ( int $post_id, $post ): void {
		if ( $post instanceof WP_Post && BDAY_LB_UPDATE_TYPE === $post->post_type ) {
			bday_liveblog_bump( (int) $post->post_parent, false );
		}
	},
	10,
	2
);

/**
 * Deleting a live blog for good takes its updates with it; otherwise they
 * sit in the updates list pointing at a post that no longer exists. Trashing
 * the live blog leaves them alone, so restoring it brings everything back.
 *
 * get_children() is a raw query outside Bday_Query_Cache on purpose: this
 * runs once, in wp-admin, when an editor permanently deletes a post, never
 * on reader traffic, and caching a list we are about to delete would be
 * wrong.
 */
add_action(
	'before_delete_post',
	static function ( int $post_id, $post ): void {
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || '1' !== get_post_meta( $post_id, BDAY_LB_META_ENABLED, true ) ) {
			return;
		}
		$children = get_children(
			array(
				'post_parent' => $post_id,
				'post_type'   => BDAY_LB_UPDATE_TYPE,
				// Every status: 'any' would skip binned and auto-draft updates.
				'post_status' => array_keys( get_post_stati() ),
				'fields'      => 'ids',
			)
		);
		foreach ( (array) $children as $child_id ) {
			wp_delete_post( (int) $child_id, true );
		}
	},
	10,
	2
);

// An update's link is its place on the live blog.
add_filter(
	'post_type_link',
	static function ( string $link, WP_Post $post ): string {
		if ( BDAY_LB_UPDATE_TYPE !== $post->post_type || ! $post->post_parent ) {
			return $link;
		}
		return get_permalink( $post->post_parent ) . '#update-' . $post->ID;
	},
	10,
	2
);
