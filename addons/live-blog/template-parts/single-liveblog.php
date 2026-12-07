<?php
/**
 * Live blog page. single.php routes a post here when it's flagged as a live
 * blog (addons/live-blog). Keeps the article page's shell (#article-page,
 * same two columns, sidebar and ad zones) so it reads as part of the site,
 * and swaps the article body for: Key points, the coverage status, the key
 * events list, pinned updates, and the timeline.
 *
 * Fully server-rendered. live-blog.js then keeps it current. Without JS,
 * "Load older updates" is a plain link (?lb_before={id}) that this template
 * also renders.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$post_id          = get_the_ID();
$categories       = get_the_category( $post_id );
$primary_category = $categories[0] ?? null;
$status           = bday_liveblog_status( $post_id );
$is_live          = 'live' === $status;
$settings         = bday_liveblog_settings();
$index            = bday_liveblog_index( $post_id );

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination cursor.
$before_id = isset( $_GET['lb_before'] ) ? absint( $_GET['lb_before'] ) : 0;
if ( $before_id ) {
	$page     = bday_liveblog_page( $post_id, $before_id );
	$items    = bday_liveblog_items( $post_id, $page['ids'] );
	$pinned   = array();
	$has_more = $page['has_more'];
} else {
	$snapshot = bday_liveblog_snapshot( $post_id );
	$items    = $snapshot['items'];
	$pinned   = $snapshot['pinned'];
	$has_more = $snapshot['hasMore'];
}
$key_events_html = bday_liveblog_key_events_html( $post_id );
$key_count       = count( $index['key'] );
$last_item       = $items ? end( $items ) : null;

$summary = trim( (string) apply_filters( 'the_content', get_the_content() ) );

$tz        = wp_timezone();
$tz_offset = $tz->getOffset( new DateTime( 'now', $tz ) );
$tz_label  = wp_date( 'T' );
if ( preg_match( '/^[+-]\d+$/', $tz_label ) ) {
	$tz_label = 'UTC' . $tz_label; // A bare offset ("+01") reads better as UTC+01.
}
$started_ts = (int) get_post_time( 'U', true );
$latest_ts  = $index['latest_ts'] ? $index['latest_ts'] : $started_ts;

$updates_label = static function ( int $n ): string {
	return 1 === $n ? '1 update' : number_format_i18n( $n ) . ' updates';
};
?>
<section
	id="article-page"
	class="bday-container bday-two-col bday-lb is-<?php echo esc_attr( $status ); ?>"
	data-lb
	data-lb-endpoint="<?php echo esc_url( rest_url( 'bday/v1/liveblog/' . $post_id ) ); ?>"
	data-lb-rev="<?php echo esc_attr( (string) bday_liveblog_rev( $post_id ) ); ?>"
	data-lb-status="<?php echo esc_attr( $status ); ?>"
	data-lb-interval="<?php echo esc_attr( (string) $settings['poll_interval'] ); ?>"
	data-lb-rendered="<?php echo esc_attr( (string) time() ); ?>"
	data-lb-tz-offset="<?php echo esc_attr( (string) $tz_offset ); ?>"
	data-lb-older-page="<?php echo $before_id ? '1' : '0'; ?>"
>
	<main class="bday-article-main">
		<div class="bday-lb-kicker">
			<span class="bday-lb-badge" data-lb-badge>
				<span class="bday-lb-badge__dot" aria-hidden="true"></span>
				<span data-lb-badge-text><?php echo $is_live ? 'Live' : 'Ended'; ?></span>
			</span>
			<?php if ( $primary_category ) : ?>
				<a href="<?php echo esc_url( get_category_link( $primary_category ) ); ?>" class="bday-article-eyebrow"><?php echo esc_html( $primary_category->name ); ?></a>
			<?php endif; ?>
		</div>

		<h1 class="post-title"><?php the_title(); ?></h1>

		<?php $bday_dek = has_excerpt( $post_id ) ? get_the_excerpt( $post_id ) : ''; ?>
		<?php if ( $bday_dek ) : ?>
			<p class="bday-article-dek"><?php echo esc_html( $bday_dek ); ?></p>
		<?php endif; ?>

		<div class="bday-byline">
			<?php
			if ( function_exists( 'bday_authors_byline_html' ) ) {
				echo bday_authors_byline_html( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
			} else {
				echo get_avatar( get_the_author_meta( 'ID' ), 32, '', '', array( 'class' => 'bday-byline__avatar' ) );
				echo '<span>';
				the_author_posts_link();
				echo '</span>';
			}
			?>
			<span>Started <time datetime="<?php echo esc_attr( gmdate( 'c', $started_ts ) ); ?>"><?php echo esc_html( wp_date( 'j M Y, H:i', $started_ts ) . ' ' . $tz_label ); ?></time></span>
			<span class="bday-lb-updated">Updated <time datetime="<?php echo esc_attr( gmdate( 'c', $latest_ts ) ); ?>" data-lb-latest="<?php echo esc_attr( (string) $latest_ts ); ?>"><?php echo esc_html( wp_date( 'H:i', $latest_ts ) ); ?></time></span>
			<span id="aero-paywall-bookmark-mount" class="bday-byline__bookmark"></span>
			<span id="aero-paywall-gift-mount"></span>
		</div>

		<?php get_template_part( 'template-parts/components/google-badges' ); ?>

		<article class="bday-lb-body">
			<?php
			// A YouTube live stream sits above the timeline when the post has
			// one (same Video Meta fields as an article); otherwise the
			// featured image.
			$bday_video_id = get_post_meta( $post_id, '_youtube_id', true );
			if ( ! $bday_video_id ) {
				$bday_video_id = get_post_meta( $post_id, '_featured_video_id', true );
			}
			?>
			<?php if ( $bday_video_id ) : ?>
				<div class="bday-video-embed">
					<iframe src="https://www.youtube.com/embed/<?php echo esc_attr( $bday_video_id ); ?>" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen loading="lazy"></iframe>
				</div>
			<?php elseif ( has_post_thumbnail( $post_id ) ) : ?>
				<figure class="bday-lb-hero">
					<?php echo bday_get_thumbnail( $post_id, 'featured', 'post-thumbnail' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
					<?php $bday_caption = get_the_post_thumbnail_caption( $post_id ); ?>
					<?php if ( $bday_caption ) : ?>
						<figcaption><?php echo esc_html( $bday_caption ); ?></figcaption>
					<?php endif; ?>
				</figure>
			<?php endif; ?>

			<?php echo bday_social_share_html( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>

			<?php if ( '' !== $summary ) : ?>
				<section class="bday-lb-summary" aria-labelledby="bday-lb-summary-title">
					<h2 class="bday-lb-summary__title" id="bday-lb-summary-title">Key points</h2>
					<div class="bday-lb-summary__body post-content"><?php echo $summary; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output. ?></div>
				</section>
			<?php endif; ?>

			<div class="bday-lb-ended" data-lb-ended role="status"<?php echo $is_live ? ' hidden' : ''; ?>>
				<strong>Live coverage has ended.</strong>
				<span>Thanks for following. All the updates are below.</span>
			</div>

			<div class="bday-lb-feedhead" id="lb-feed">
				<div class="bday-lb-feedhead__row">
					<h2 class="bday-lb-feedhead__title">
						<span class="bday-lb-feedhead__dot" aria-hidden="true"></span>
						Live updates
					</h2>
					<span class="bday-lb-feedhead__count" data-lb-count><?php echo esc_html( $updates_label( $index['count'] ) ); ?></span>
				</div>
				<div class="bday-lb-feedhead__row">
					<div class="bday-lb-filter" role="group" aria-label="Show">
						<button type="button" class="bday-lb-filter__btn" data-lb-filter="all" aria-pressed="true">All updates</button>
						<button type="button" class="bday-lb-filter__btn" data-lb-filter="key" aria-pressed="false">Key events <span data-lb-key-count><?php echo $key_count ? esc_html( '(' . $key_count . ')' ) : ''; ?></span></button>
					</div>
					<span class="bday-lb-feedhead__tz">Times in <?php echo esc_html( $tz_label ); ?></span>
				</div>
			</div>

			<details class="bday-lb-keys bday-lb-keys--inline" data-lb-keys-wrap<?php echo '' === $key_events_html ? ' hidden' : ''; ?>>
				<summary class="bday-lb-keys__title">Key events</summary>
				<div data-lb-keys><?php echo $key_events_html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?></div>
			</details>

			<?php if ( $before_id ) : ?>
				<p class="bday-lb-back"><a href="<?php echo esc_url( get_permalink( $post_id ) . '#lb-feed' ); ?>">&larr; Back to the latest updates</a></p>
			<?php endif; ?>

			<div class="bday-lb-pinned" data-lb-pinned>
				<?php
				foreach ( $pinned as $bday_item ) {
					echo $bday_item['html']; // phpcs:ignore WordPress.Security.EscapeOutput -- built by bday_liveblog_update_html().
				}
				?>
			</div>

			<div class="bday-lb-pill-wrap">
				<button type="button" class="bday-lb-pill" data-lb-pill hidden>
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
					<span data-lb-pill-text>New updates</span>
				</button>
			</div>

			<div class="bday-lb-feed" data-lb-feed role="feed" aria-busy="false" aria-label="Live updates">
				<?php
				foreach ( $items as $bday_i => $bday_item ) {
					echo $bday_item['html']; // phpcs:ignore WordPress.Security.EscapeOutput -- built by bday_liveblog_update_html().
					// One in-feed ad, after the third update, on the first render only.
					if ( 2 === $bday_i && ! $before_id ) {
						echo '<div class="bday-lb-feed__ad">';
						bday_ad_zone( 'in_article_after_p2', get_post() );
						echo '</div>';
					}
				}
				?>
			</div>

			<p class="bday-lb-empty" data-lb-empty<?php echo ( $items || $pinned ) ? ' hidden' : ''; ?>>
				<?php echo $is_live ? 'No updates yet. New updates appear here automatically, no need to refresh.' : 'There are no updates in this live blog.'; ?>
			</p>
			<p class="bday-lb-empty" data-lb-key-empty hidden>No key events yet. <button type="button" class="bday-lb-linkbtn" data-lb-filter="all">Show all updates</button></p>

			<div class="bday-lb-more">
				<a class="bday-lb-more__btn" data-lb-more
					href="<?php echo $last_item ? esc_url( add_query_arg( 'lb_before', $last_item['id'], get_permalink( $post_id ) ) . '#lb-feed' ) : '#lb-feed'; ?>"
					data-before="<?php echo esc_attr( $last_item ? (string) $last_item['id'] : '0' ); ?>"
					data-ts="<?php echo esc_attr( $last_item ? (string) $last_item['ts'] : '0' ); ?>"
					<?php echo $has_more ? '' : 'hidden'; ?>>Load older updates</a>
			</div>

			<div class="bday-lb-sr" aria-live="polite" data-lb-announce></div>
			<div class="bday-lb-toast" data-lb-toast role="status" hidden></div>

			<?php bday_ad_zone( 'below_share_buttons', get_post() ); ?>
			<?php echo bday_social_share_html( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>

			<div id="aero-paywall-comments-mount" class="bday-comments" data-aero-comments-post-id="<?php echo esc_attr( (string) $post_id ); ?>"></div>

			<?php
			if ( $primary_category ) :
				// Same shape as the article page's "You Might Also Like":
				// cached by category only, this post filtered out in PHP.
				$bday_more_pool = bday_get_posts(
					array(
						'category_name'   => $primary_category->slug,
						'numberposts'     => 4,
						'cache_namespace' => 'article',
					)
				);
				$bday_more      = array_slice(
					array_filter(
						$bday_more_pool,
						static function ( WP_Post $candidate ) use ( $post_id ): bool {
							return $candidate->ID !== $post_id;
						}
					),
					0,
					3
				);
				if ( $bday_more ) :
					?>
					<div class="bday-ymal">
						<h2 class="bday-section-heading">More on <?php echo esc_html( $primary_category->name ); ?></h2>
						<div class="bday-card-grid">
							<?php foreach ( $bday_more as $bday_rp ) : ?>
								<?php echo bday_card_html( $bday_rp ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
							<?php endforeach; ?>
						</div>
					</div>
					<?php
				endif;
			endif;
			?>

			<?php bday_ad_zone( 'below_article_recirculation', get_post() ); ?>
		</article>
	</main>

	<aside class="bday-sidebar desktop-only">
		<div class="bday-lb-keys bday-lb-keys--side" data-lb-keys-wrap<?php echo '' === $key_events_html ? ' hidden' : ''; ?>>
			<h2 class="bday-lb-keys__title">Key events</h2>
			<div data-lb-keys><?php echo $key_events_html; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?></div>
		</div>
		<?php if ( is_active_sidebar( 'page_sidebar' ) ) : ?>
			<?php dynamic_sidebar( 'page_sidebar' ); ?>
		<?php endif; ?>
		<?php get_template_part( 'template-parts/sidebar-google-news' ); ?>
		<?php bday_ad_zone( 'sidebar_top', get_post() ); ?>
		<?php bday_ad_zone( 'sidebar', get_post() ); ?>
	</aside>
</section>
