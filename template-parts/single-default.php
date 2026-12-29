<?php
/**
 * Standard article template. The previous version had a hardcoded, broken
 * FlashTalking iframe (unfilled ${GDPR}/[CACHEBUSTER] macros) and an
 * orphaned GAM div with no matching slot registration anywhere — neither
 * is carried forward. In-article ad placement now goes through the
 * ads-sharing-matrix's zone system instead of being hardcoded here.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$post_id    = get_the_ID();
$categories = get_the_category( $post_id );
$primary_category = $categories[0] ?? null;
$read_time  = bday_estimate_read_time( $post_id );

/**
 * Phase 3 of the roadmap: reading progress, read time, table of contents.
 * ToC/heading-anchors only make sense against the real, ungated content —
 * skipped entirely on a gated post (bday_aero_is_post_gated()), same
 * "don't splice extra structure into a paywall teaser" reasoning the
 * existing Related-News block below already follows.
 */
$rendered_content = apply_filters( 'the_content', get_the_content() );
$toc = array();
if ( ! bday_aero_is_post_gated( $post_id ) ) {
	$heading_data      = bday_add_heading_anchors( $rendered_content );
	$rendered_content  = $heading_data['content'];
	$toc               = $heading_data['toc'];
	// In-article ad placements (Ad Manager) — spliced in after the headings
	// are anchored, so an ad can't shift the ToC, and only for ungated
	// reads: a paywall teaser is too short to carry one.
	$rendered_content  = bday_ads_inject_in_content( $rendered_content, get_post() );
}
$gated_content = bday_aero_gate_content( $post_id, $rendered_content );
?>
<div class="bday-reading-progress" data-bd-reading-progress aria-hidden="true"><span class="bday-reading-progress__bar"></span></div>
<section id="article-page" class="bday-container bday-two-col">
	<main class="bday-article-main">
		<?php
		/**
		 * Eyebrow category label above the headline (WSJ-style redesign,
		 * reader-requested) — the post's primary category, reusing
		 * $primary_category already computed above for the Related News
		 * block further down, not a second lookup.
		 */
		?>
		<?php if ( $primary_category ) : ?>
			<a href="<?php echo esc_url( get_category_link( $primary_category ) ); ?>" class="bday-article-eyebrow"><?php echo esc_html( $primary_category->name ); ?></a>
		<?php endif; ?>
		<h1 class="post-title"><?php the_title(); ?></h1>
		<?php
		/**
		 * Dek/subheadline — only when an editor has actually written an
		 * excerpt; never an auto-truncated snippet of the body standing
		 * in for one (a different, lower-quality thing than a
		 * deliberately-written dek — WSJ's own decks are always
		 * hand-written, never derived).
		 *
		 * has_excerpt() is what enforces that: get_the_excerpt() alone falls
		 * back to the first 55 words of the body when no excerpt was written,
		 * which on a gated article printed the opening of the locked text
		 * above the paywall (in full under Hard Wall, which shows no preview),
		 * and on a free article repeated its first paragraph.
		 */
		$bday_dek = has_excerpt( $post_id ) ? get_the_excerpt( $post_id ) : '';
		?>
		<?php if ( $bday_dek ) : ?>
			<p class="bday-article-dek"><?php echo esc_html( $bday_dek ); ?></p>
		<?php endif; ?>
		<div class="bday-byline">
			<?php
			/**
			 * Reader-requested: posts can credit more than one writer.
			 * bday_authors_byline_html() (addons/author-profile/) renders
			 * the primary WordPress author plus any checked co-authors,
			 * each with their own avatar (which itself picks up an
			 * author-uploaded photo over Gravatar, same addon) — falls
			 * back to the single-author markup this replaced if that
			 * addon is disabled, so the byline never goes empty.
			 */
			if ( function_exists( 'bday_authors_byline_html' ) ) {
				echo bday_authors_byline_html( $post_id );
			} else {
				echo get_avatar( get_the_author_meta( 'ID' ), 32, '', '', array( 'class' => 'bday-byline__avatar' ) );
				echo '<span>';
				the_author_posts_link();
				echo '</span>';
			}
			?>
			<span><?php the_date(); ?></span>
			<span class="bday-byline__read-time"><?php echo esc_html( $read_time ); ?> min read</span>
			<?php
			/**
			 * Populated client-side by sdk/src/bookmark-button.ts — a
			 * no-op mount if the reader isn't signed in (index.ts only
			 * calls initBookmarkButton() when a JWT cookie is present)
			 * or the SDK hasn't loaded yet, same "server always renders
			 * the empty/logged-out shape" posture as every other SDK
			 * mount point in this theme.
			 */
			?>
			<span id="aero-paywall-bookmark-mount" class="bday-byline__bookmark"></span>
			<?php
			/**
			 * "Gift this article" — the SDK (gift-button.ts) only ever
			 * appends a button into this span for an active subscriber
			 * (index.ts's own subscriptionStatus check, on any singular
			 * post — see that file's own comment for why this no longer
			 * requires a premium post); a harmless empty span everywhere
			 * else. Reader-requested placement, right beside Save — was
			 * briefly its own block near Share (and, before that,
			 * wp_footer with no visual link to the article at all).
			 */
			?>
			<span id="aero-paywall-gift-mount"></span>
		</div>

		<?php get_template_part( 'template-parts/components/google-badges' ); ?>

		<?php
		/**
		 * Text-to-speech (script.js's bdayInitTextToSpeech()) — theme-owned,
		 * not an SDK mount: window.speechSynthesis needs no account/API, so
		 * this renders for every reader regardless of sign-in state.
		 * Reader-requested: its own row below the byline (a circular icon
		 * button + "Listen to this article" label) rather than a small pill
		 * crammed in with the bookmark button, matching the reference
		 * layout this was rebuilt against.
		 */
		?>
		<button type="button" id="bday-tts-toggle" class="bday-audio-cta" data-state="idle" aria-label="Listen to this article">
			<span class="bday-audio-cta__circle">
				<svg class="bday-audio-cta__icon-listen" width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 18v-6a9 9 0 0 1 18 0v6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3v5ZM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3v5Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
				<svg class="bday-audio-cta__icon-pause" width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1" fill="currentColor"/><rect x="14" y="5" width="4" height="14" rx="1" fill="currentColor"/></svg>
			</span>
			<span class="bday-audio-cta__label">Listen to this article</span>
		</button>

		<article data-bd-article-body>
			<?php
			/**
			 * Reader-reported: the article page only ever showed this embed
			 * for a post explicitly set to WordPress's own "Video" Post
			 * Format (a separate control in core's own sidebar panel) — so
			 * an editor who filled in either video ID field in this theme's
			 * own Video Meta box, without also knowing to flip that
			 * unrelated core toggle, saw the card facade work everywhere but
			 * never the article itself. Now driven by whichever ID is
			 * actually set (matching the Featured Video field's own promise
			 * of working "whether or not the post itself is a Video-format
			 * post"), not by the post format — _youtube_id wins if both are
			 * set, since it's the field editors expect to control this.
			 */
			$bday_article_video_id = get_post_meta( $post_id, '_youtube_id', true );
			if ( ! $bday_article_video_id ) {
				$bday_article_video_id = get_post_meta( $post_id, '_featured_video_id', true );
			}
			?>
			<?php if ( $bday_article_video_id ) : ?>
				<div class="bday-video-embed">
					<iframe src="https://www.youtube.com/embed/<?php echo esc_attr( $bday_article_video_id ); ?>" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen loading="lazy"></iframe>
				</div>
			<?php else : ?>
				<figure><?php echo bday_get_thumbnail( $post_id, 'featured', 'post-thumbnail' ); ?></figure>
			<?php endif; ?>

			<?php echo bday_social_share_html( $post_id ); ?>

			<?php if ( count( $toc ) >= 3 ) : ?>
				<nav class="bday-toc" aria-label="Table of contents">
					<h2 class="bday-toc__heading">In this article</h2>
					<ol class="bday-toc__list">
						<?php foreach ( $toc as $item ) : ?>
							<li class="bday-toc__item bday-toc__item--level-<?php echo esc_attr( $item['level'] ); ?>"><a href="#<?php echo esc_attr( $item['id'] ); ?>"><?php echo esc_html( $item['text'] ); ?></a></li>
						<?php endforeach; ?>
					</ol>
				</nav>
			<?php endif; ?>

			<div class="post-content">
				<?php
				/**
				 * Explicit call, not a the_content filter — the native
				 * AeroPaywall add-on (addons/aero-paywall) truncates/locks
				 * this on a gated post; the related-content block right
				 * below is then also skipped, since splicing "Related
				 * News" into a 120-word teaser is exactly the layout
				 * hazard the old connector-plugin's own docs warned about.
				 * No-ops (returns $content unchanged) if the add-on isn't
				 * active for this request.
				 */
				echo $gated_content;
				?>

				<?php if ( $primary_category && ! bday_aero_is_post_gated( $post_id ) ) :
					$tags = get_the_tags( $post_id );
					if ( ! empty( $tags ) ) :
						$tag_ids = wp_list_pluck( $tags, 'term_id' );
						// Cached by tag set only, not by post__not_in — every
						// article sharing this tag combination reuses one
						// cache entry instead of each getting its own, which
						// was a top contributor to an RDS resource-spike
						// incident (2026-09-22, see class-query-cache.php).
						// Fetches one extra so filtering the current post
						// out in PHP still leaves 3.
						$read_also_pool = bday_get_posts( array( 'tag__in' => $tag_ids, 'numberposts' => 4, 'cache_namespace' => 'article' ) );
						$read_also      = array_slice(
							array_filter(
								$read_also_pool,
								static function ( WP_Post $candidate ) use ( $post_id ): bool {
									return $candidate->ID !== $post_id;
								}
							),
							0,
							3
						);
						if ( ! empty( $read_also ) ) :
							?>
							<div class="bday-read-also">
								<h4>Related News</h4>
								<ul>
									<?php foreach ( $read_also as $rp ) : ?>
										<li><a href="<?php echo esc_url( get_permalink( $rp ) ); ?>"><?php echo esc_html( get_the_title( $rp ) ); ?></a></li>
									<?php endforeach; ?>
								</ul>
							</div>
						<?php endif;
					endif;
				endif;
				?>

				<?php
				/**
				 * One bio block per bylined author (primary + co-authors),
				 * not just the primary — a co-author is a real credited
				 * writer, not a footnote, so their bio belongs here too
				 * when they've written one. Authors with no bio filled in
				 * are skipped rather than rendering an empty card.
				 *
				 * A guest co-author (metabox.php — a freeform name/link,
				 * not a WP account) has no user-meta bio to show at all,
				 * so this loop skips them the same way it already skips a
				 * staff author who never filled their bio in — they still
				 * get their byline credit above, just no card here.
				 *
				 * Editor-requested (2026-09-09): a full, untruncated bio
				 * reads fine once, but several of them stacked — every
				 * co-author who's filled a bio in, each with its own full
				 * paragraph — turned into a wall of text between the
				 * article and its share buttons. Only the single-author
				 * case (by far the common one) still gets the full bio;
				 * two or more authors each get a trimmed one instead, so
				 * the section stays proportionate to how many people are
				 * actually being introduced.
				 */
				$bday_bio_authors = function_exists( 'bday_get_post_authors' )
					? bday_get_post_authors( $post_id )
					: array();
				if ( empty( $bday_bio_authors ) ) {
					$bday_primary_user = get_userdata( (int) get_post_field( 'post_author', $post_id ) );
					if ( $bday_primary_user ) {
						$bday_bio_authors = array( array( 'type' => 'user', 'id' => (int) $bday_primary_user->ID, 'name' => $bday_primary_user->display_name, 'url' => get_author_posts_url( $bday_primary_user->ID ) ) );
					}
				}
				$bday_multi_author = count( $bday_bio_authors ) > 1;
				foreach ( $bday_bio_authors as $bday_bio_author ) :
					if ( 'user' !== $bday_bio_author['type'] ) {
						continue;
					}
					$author_bio = get_the_author_meta( 'description', $bday_bio_author['id'] );
					if ( ! $author_bio ) {
						continue;
					}
					?>
					<div class="bday-author-bio<?php echo $bday_multi_author ? ' bday-author-bio--compact' : ''; ?>">
						<?php echo get_avatar( $bday_bio_author['id'], $bday_multi_author ? 32 : 48, '', '', array( 'class' => 'bday-author-bio__avatar' ) ); ?>
						<div>
							<strong><a href="<?php echo esc_url( $bday_bio_author['url'] ); ?>"><?php echo esc_html( $bday_bio_author['name'] ); ?></a></strong>
							<p><?php echo esc_html( $bday_multi_author ? wp_trim_words( $author_bio, 20 ) : $author_bio ); ?></p>
						</div>
					</div>
				<?php endforeach; ?>

				<?php bday_ad_zone( 'below_share_buttons', get_post() ); ?>
				<?php echo bday_social_share_html( $post_id ); ?>

				<?php if ( is_active_sidebar( 'article_page_text_link' ) ) : ?>
					<?php dynamic_sidebar( 'article_page_text_link' ); ?>
				<?php endif; ?>

				<?php get_template_part( 'template-parts/components/google-badges' ); ?>
			</div>

			<div id="aero-paywall-comments-mount" class="bday-comments" data-aero-comments-post-id="<?php echo esc_attr( (string) $post_id ); ?>"></div>

			<?php if ( $primary_category ) :
				// Same cardinality fix as "Read Also" above — cached by
				// category only, current post filtered out in PHP.
				$ymal_pool = bday_get_posts( array( 'category_name' => $primary_category->slug, 'numberposts' => 4, 'cache_namespace' => 'article' ) );
				$ymal      = array_slice(
					array_filter(
						$ymal_pool,
						static function ( WP_Post $candidate ) use ( $post_id ): bool {
							return $candidate->ID !== $post_id;
						}
					),
					0,
					3
				);
				if ( ! empty( $ymal ) ) :
					?>
					<div class="bday-ymal">
						<h2 class="bday-section-heading">You Might Also Like</h2>
						<div class="bday-card-grid">
							<?php foreach ( $ymal as $rp ) : ?>
								<?php echo bday_card_html( $rp ); ?>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif;
			endif;
			?>

		</article>
		<?php
		/*
		 * The two end-of-article slots sit AFTER the article element, not inside it. The paywall script
		 * replaces everything inside <article data-bd-article-body> with its "Subscribe to keep reading"
		 * wall when it blocks a reader, which used to delete these ad slots with it. Out here they
		 * survive, so the Google slot and the Taboola feed below the article still show to a
		 * non-subscriber who hits the wall. Taboola stays last.
		 */
		bday_ad_zone( 'below_article_recirculation', get_post() );
		bday_ad_zone( 'below_article_end', get_post() );
		?>
	</main>

	<aside class="bday-sidebar desktop-only">
		<?php if ( is_active_sidebar( 'page_sidebar' ) ) : ?>
			<?php dynamic_sidebar( 'page_sidebar' ); ?>
		<?php endif; ?>
		<?php get_template_part( 'template-parts/sidebar-google-news' ); ?>
		<?php
		// Editor-managed banners and house ads live in the same Ad Manager as
		// the ad-server slots now: "sidebar_top" is for those, "sidebar" below.
		bday_ad_zone( 'sidebar_top', get_post() );
		?>
		<?php bday_ad_zone( 'sidebar', get_post() ); ?>
	</aside>
</section>
