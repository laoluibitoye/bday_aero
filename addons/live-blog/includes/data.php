<?php
/**
 * Live Blog reads. Every query goes through Bday_Query_Cache, keyed by the
 * blog's revision (model.php), so a change shows up on the next poll and an
 * unchanged blog costs one cached meta read per poll.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Bump to invalidate every cached update card after a markup change. */
const BDAY_LB_MARKUP_VERSION = '1';

/** The most updates one live blog lists. Far beyond any real live blog. */
const BDAY_LB_MAX_UPDATES = 2000;

/**
 * Every published update of a live blog, newest first, with the flags the
 * page needs. One light SQL query (IDs, dates and two flags, no post bodies),
 * cached per revision.
 *
 * @return array{stream:int[], pinned:int[], key:int[], ts:array<int,int>, count:int, latest_ts:int}
 *   stream = updates in the timeline (not pinned); ts = id => publish time (unix, UTC).
 */
function bday_liveblog_index( int $blog_id ): array {
	$rev = bday_liveblog_rev( $blog_id );

	return Bday_Query_Cache::remember(
		'live_blog',
		"index:{$blog_id}:{$rev}",
		static function () use ( $blog_id ): array {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- cached by Bday_Query_Cache::remember() above.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_date_gmt, pin.meta_value AS pinned, k.meta_value AS key_event
					FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} pin ON pin.post_id = p.ID AND pin.meta_key = %s
					LEFT JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = %s
					WHERE p.post_parent = %d AND p.post_type = %s AND p.post_status = 'publish'
					ORDER BY p.post_date_gmt DESC, p.ID DESC
					LIMIT %d",
					BDAY_LB_META_PINNED,
					BDAY_LB_META_KEY_EVENT,
					$blog_id,
					BDAY_LB_UPDATE_TYPE,
					BDAY_LB_MAX_UPDATES
				)
			);

			$index = array(
				'stream'    => array(),
				'pinned'    => array(),
				'key'       => array(),
				'ts'        => array(),
				'count'     => 0,
				'latest_ts' => 0,
			);
			foreach ( (array) $rows as $row ) {
				$id = (int) $row->ID;
				if ( isset( $index['ts'][ $id ] ) ) {
					continue; // A duplicated meta row would repeat the post.
				}
				$index['ts'][ $id ] = (int) strtotime( $row->post_date_gmt . ' UTC' );
				if ( '1' === $row->pinned ) {
					$index['pinned'][] = $id;
				} else {
					$index['stream'][] = $id;
				}
				if ( '1' === $row->key_event ) {
					$index['key'][] = $id;
				}
			}
			$index['count']     = count( $index['ts'] );
			$index['latest_ts'] = $index['ts'] ? max( $index['ts'] ) : 0;
			return $index;
		},
		10 * MINUTE_IN_SECONDS
	);
}

/**
 * One page of the timeline. With no cursor it is the newest page; with a
 * cursor (the oldest update the reader already has) it is the page after
 * it. The cursor's time is used as well as its ID, so the page still lines
 * up if that update was deleted in the meantime.
 *
 * @return array{ids:int[], has_more:bool}
 */
function bday_liveblog_page( int $blog_id, int $before_id = 0, int $before_ts = 0 ): array {
	$index    = bday_liveblog_index( $blog_id );
	$stream   = $index['stream'];
	$per_page = bday_liveblog_settings()['per_page'];
	$start    = 0;

	if ( $before_id > 0 || $before_ts > 0 ) {
		if ( $before_id > 0 && isset( $index['ts'][ $before_id ] ) ) {
			$before_ts = $index['ts'][ $before_id ];
		}
		$start = count( $stream );
		foreach ( $stream as $i => $id ) {
			$ts = $index['ts'][ $id ];
			if ( $ts < $before_ts || ( $ts === $before_ts && $id < $before_id ) ) {
				$start = $i;
				break;
			}
		}
	}

	return array(
		'ids'      => array_slice( $stream, $start, $per_page ),
		'has_more' => count( $stream ) > $start + $per_page,
	);
}

/**
 * Rendered cards for a list of update IDs, in the order given.
 *
 * @param int[] $ids
 * @return array<int, array{id:int, ts:int, sig:string, html:string}>
 */
function bday_liveblog_items( int $blog_id, array $ids ): array {
	if ( empty( $ids ) ) {
		return array();
	}
	_prime_post_caches( $ids, false, true );

	$items = array();
	foreach ( $ids as $id ) {
		$update = get_post( $id );
		if ( ! $update instanceof WP_Post || BDAY_LB_UPDATE_TYPE !== $update->post_type ) {
			continue;
		}
		$sig     = bday_liveblog_update_sig( $update );
		$items[] = array(
			'id'   => (int) $update->ID,
			'ts'   => (int) strtotime( $update->post_date_gmt . ' UTC' ),
			'sig'  => $sig,
			'html' => Bday_Query_Cache::remember(
				'live_blog',
				"card:{$update->ID}:{$sig}",
				static function () use ( $update, $blog_id ): string {
					return bday_liveblog_update_html( $update, $blog_id );
				},
				DAY_IN_SECONDS
			),
		);
	}
	return $items;
}

/**
 * A short fingerprint of everything an update's card shows. The browser
 * compares it to spot an edited update, and it keys the card cache. The
 * flags are part of it because the editor box saves them in a second
 * request that can land in the same second as the body save.
 */
function bday_liveblog_update_sig( WP_Post $update ): string {
	return substr(
		md5(
			implode(
				'|',
				array(
					BDAY_LB_MARKUP_VERSION,
					$update->ID,
					$update->post_modified_gmt,
					$update->post_date_gmt,
					$update->post_title,
					$update->post_author,
					get_post_meta( $update->ID, BDAY_LB_META_PINNED, true ),
					get_post_meta( $update->ID, BDAY_LB_META_KEY_EVENT, true ),
					get_post_meta( $update->ID, BDAY_LB_META_LABEL, true ),
				)
			)
		),
		0,
		12
	);
}

/**
 * The body of an update, through the_content like any article body (so
 * embeds, image CDN rewriting and lazy-loading all apply). The global post
 * is swapped to the update while it runs, so oEmbed caches against the
 * update and nothing reads the live blog by mistake.
 */
function bday_liveblog_update_body( WP_Post $update ): string {
	global $post;
	$previous = $post;
	$post     = $update; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	setup_postdata( $update );

	$html = apply_filters( 'the_content', $update->post_content );

	$post = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	if ( $previous instanceof WP_Post ) {
		setup_postdata( $previous );
	}
	return (string) $html;
}

/**
 * One update card. The relative time ("12 min ago") is left empty and
 * filled in by live-blog.js, so a cached card never shows a stale one; the
 * clock time and date are always there for readers without JS and for
 * crawlers.
 */
function bday_liveblog_update_html( WP_Post $update, int $blog_id ): string {
	$id        = (int) $update->ID;
	$ts        = (int) strtotime( $update->post_date_gmt . ' UTC' );
	$is_key    = '1' === get_post_meta( $id, BDAY_LB_META_KEY_EVENT, true );
	$is_pinned = '1' === get_post_meta( $id, BDAY_LB_META_PINNED, true );
	$label     = (string) get_post_meta( $id, BDAY_LB_META_LABEL, true );
	$labels    = bday_liveblog_labels();
	$title     = get_the_title( $update );
	$author_id = (int) $update->post_author;
	$share_url = get_permalink( $blog_id ) . '#update-' . $id;

	$classes = array( 'bday-lb-update' );
	if ( $is_key ) {
		$classes[] = 'is-key';
	}
	if ( $is_pinned ) {
		$classes[] = 'is-pinned';
	}
	if ( isset( $labels[ $label ] ) ) {
		$classes[] = 'has-label-' . sanitize_html_class( $label );
	}

	ob_start();
	?>
	<article id="update-<?php echo esc_attr( (string) $id ); ?>" class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>" data-lb-id="<?php echo esc_attr( (string) $id ); ?>" data-lb-ts="<?php echo esc_attr( (string) $ts ); ?>" data-lb-sig="<?php echo esc_attr( bday_liveblog_update_sig( $update ) ); ?>"<?php echo '' !== $title ? ' aria-labelledby="update-' . esc_attr( (string) $id ) . '-title"' : ''; ?>>
		<div class="bday-lb-update__when">
			<time class="bday-lb-update__clock" datetime="<?php echo esc_attr( gmdate( 'c', $ts ) ); ?>"><?php echo esc_html( wp_date( 'H:i', $ts ) ); ?></time>
			<span class="bday-lb-update__day" data-lb-day="<?php echo esc_attr( wp_date( 'Y-m-d', $ts ) ); ?>"><?php echo esc_html( wp_date( 'j M', $ts ) ); ?></span>
			<span class="bday-lb-update__ago" data-lb-ago="<?php echo esc_attr( (string) $ts ); ?>"></span>
		</div>
		<div class="bday-lb-update__card">
			<?php if ( $is_pinned || $is_key || isset( $labels[ $label ] ) ) : ?>
				<div class="bday-lb-update__chips">
					<?php if ( $is_pinned ) : ?>
						<span class="bday-lb-chip bday-lb-chip--pinned"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M15 3l6 6-3 1-4 4 1 5-2 2-4-4-5 5-1-1 5-5-4-4 2-2 5 1 4-4 1-3z" fill="currentColor"/></svg>Pinned</span>
					<?php endif; ?>
					<?php if ( isset( $labels[ $label ] ) ) : ?>
						<span class="bday-lb-chip bday-lb-chip--<?php echo esc_attr( sanitize_html_class( $label ) ); ?>"><?php echo esc_html( $labels[ $label ] ); ?></span>
					<?php endif; ?>
					<?php if ( $is_key ) : ?>
						<span class="bday-lb-chip bday-lb-chip--key">Key event</span>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( '' !== $title ) : ?>
				<h3 class="bday-lb-update__title" id="update-<?php echo esc_attr( (string) $id ); ?>-title"><?php echo esc_html( $title ); ?></h3>
			<?php endif; ?>

			<div class="bday-lb-update__body post-content">
				<?php echo bday_liveblog_update_body( $update ); // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output. ?>
			</div>

			<footer class="bday-lb-update__foot">
				<span class="bday-lb-update__author">
					<?php echo get_avatar( $author_id, 28, '', '', array( 'class' => 'bday-lb-update__avatar' ) ); ?>
					<a href="<?php echo esc_url( get_author_posts_url( $author_id ) ); ?>"><?php echo esc_html( get_the_author_meta( 'display_name', $author_id ) ); ?></a>
				</span>
				<button type="button" class="bday-lb-update__share" data-lb-share="<?php echo esc_url( $share_url ); ?>" data-lb-share-title="<?php echo esc_attr( wp_strip_all_tags( '' !== $title ? $title : get_the_title( $blog_id ) ) ); ?>">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
					<span>Share</span>
				</button>
			</footer>
		</div>
	</article>
	<?php
	return (string) ob_get_clean();
}

/** A one-line headline for an update: its title, or the start of its text. */
function bday_liveblog_update_headline( WP_Post $update, int $words = 14 ): string {
	$title = get_the_title( $update );
	if ( '' !== trim( $title ) ) {
		return $title;
	}
	return wp_trim_words( wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $update->post_content ) ) ), $words );
}

/**
 * The "Key events" list (sidebar on desktop, collapsible on phones): every
 * update flagged as a key event, newest first, linking to its place in the
 * timeline.
 */
function bday_liveblog_key_events_html( int $blog_id ): string {
	$index = bday_liveblog_index( $blog_id );
	$rev   = bday_liveblog_rev( $blog_id );
	if ( empty( $index['key'] ) ) {
		return '';
	}

	return Bday_Query_Cache::remember(
		'live_blog',
		"keys:{$blog_id}:{$rev}",
		static function () use ( $index ): string {
			$ids = array_slice( $index['key'], 0, 40 );
			_prime_post_caches( $ids, false, false );
			ob_start();
			?>
			<ol class="bday-lb-keys__list">
				<?php
				foreach ( $ids as $id ) :
					$update = get_post( $id );
					if ( ! $update instanceof WP_Post ) {
						continue;
					}
					$ts = $index['ts'][ $id ];
					?>
					<li class="bday-lb-keys__item">
						<a href="#update-<?php echo esc_attr( (string) $id ); ?>" data-lb-jump="<?php echo esc_attr( (string) $id ); ?>">
							<time datetime="<?php echo esc_attr( gmdate( 'c', $ts ) ); ?>"><?php echo esc_html( wp_date( 'H:i', $ts ) ); ?></time>
							<span><?php echo esc_html( bday_liveblog_update_headline( $update ) ); ?></span>
						</a>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php
			return (string) ob_get_clean();
		},
		10 * MINUTE_IN_SECONDS
	);
}

/**
 * Everything the page needs for its newest state: the poll answer, and what
 * the template renders first. Cached per revision, so a poll after a change
 * assembles it once and every other reader gets the cached copy.
 *
 * @return array<string, mixed>
 */
function bday_liveblog_snapshot( int $blog_id ): array {
	$rev = bday_liveblog_rev( $blog_id );

	return Bday_Query_Cache::remember(
		'live_blog',
		"snap:{$blog_id}:{$rev}",
		static function () use ( $blog_id, $rev ): array {
			$index = bday_liveblog_index( $blog_id );
			$page  = bday_liveblog_page( $blog_id );

			return array(
				'rev'       => $rev,
				'status'    => bday_liveblog_status( $blog_id ),
				'count'     => $index['count'],
				'keyCount'  => count( $index['key'] ),
				'latest'    => $index['latest_ts'],
				'pinned'    => bday_liveblog_items( $blog_id, $index['pinned'] ),
				'items'     => bday_liveblog_items( $blog_id, $page['ids'] ),
				'hasMore'   => $page['has_more'],
				'keyEvents' => bday_liveblog_key_events_html( $blog_id ),
			);
		},
		10 * MINUTE_IN_SECONDS
	);
}
