<?php
/**
 * Live Blog front end: assets, structured data, the "LIVE" badge on cards
 * elsewhere on the site, and the settings tab.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The live blog being viewed, or null on any other page. */
function bday_liveblog_current(): ?WP_Post {
	static $current = false;
	if ( false === $current ) {
		$current = null;
		if ( is_singular( 'post' ) ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post && bday_liveblog_is_live_blog( $post ) ) {
				$current = $post;
			}
		}
	}
	return $current;
}

add_action(
	'wp_enqueue_scripts',
	static function (): void {
		if ( ! bday_liveblog_current() ) {
			return;
		}
		$dir  = dirname( __DIR__ ) . '/assets/';
		$uri  = get_template_directory_uri() . '/addons/live-blog/assets/';
		$deps = wp_style_is( 'bday-main', 'registered' ) ? array( 'bday-main' ) : array();

		wp_enqueue_style( 'bday-live-blog', $uri . 'live-blog.css', $deps, (string) filemtime( $dir . 'live-blog.css' ) );
		wp_enqueue_script(
			'bday-live-blog',
			$uri . 'live-blog.js',
			array(),
			(string) filemtime( $dir . 'live-blog.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	},
	20
);

add_filter(
	'body_class',
	static function ( array $classes ): array {
		if ( bday_liveblog_current() ) {
			$classes[] = 'bday-liveblog-page';
		}
		return $classes;
	}
);

// "Post a live update" in the admin bar while an editor is looking at the
// live blog, pre-attached to it.
add_action(
	'admin_bar_menu',
	static function ( WP_Admin_Bar $bar ): void {
		$blog = bday_liveblog_current();
		if ( ! $blog || ! current_user_can( 'edit_post', $blog->ID ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'bday-liveblog-post-update',
				'title' => 'Post a live update',
				'href'  => add_query_arg(
					array(
						'post_type' => BDAY_LB_UPDATE_TYPE,
						'live_blog' => $blog->ID,
					),
					admin_url( 'post-new.php' )
				),
				'meta'  => array( 'target' => '_blank' ),
			)
		);
	},
	80
);

// The no-JS "older updates" pages (?lb_before=) are for readers, not the
// index: the live blog's own URL is the page search engines should show.
add_filter(
	'wp_robots',
	static function ( array $robots ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		if ( isset( $_GET['lb_before'] ) && bday_liveblog_current() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}
);

/**
 * No AMP copy of a live blog. The AMP template only knows the post body (the
 * Key points), so it would serve a page with none of the updates. The AMP
 * plugin honours this filter and leaves the post on its normal URL.
 */
add_filter(
	'amp_skip_post',
	static function ( $skip, $post_id ) {
		return $skip || bday_liveblog_is_live_blog( (int) $post_id );
	},
	10,
	2
);

/**
 * schema.org LiveBlogPosting, the markup Google reads for a live blog
 * (and its "LIVE" label in results). Lists the pinned updates and the newest
 * page of updates.
 */
add_action(
	'wp_head',
	static function (): void {
		$blog = bday_liveblog_current();
		if ( ! $blog ) {
			return;
		}

		$index = bday_liveblog_index( $blog->ID );
		$page  = bday_liveblog_page( $blog->ID );
		$ids   = array_merge( $index['pinned'], $page['ids'] );
		_prime_post_caches( $ids, false, false );

		$permalink = get_permalink( $blog );
		$updates   = array();
		foreach ( $ids as $id ) {
			$update = get_post( $id );
			if ( ! $update instanceof WP_Post ) {
				continue;
			}
			$updates[] = array(
				'@type'         => 'BlogPosting',
				'headline'      => wp_html_excerpt( bday_liveblog_update_headline( $update ), 110, '…' ),
				'url'           => $permalink . '#update-' . $update->ID,
				'datePublished' => get_post_time( 'c', true, $update ),
				'dateModified'  => get_post_modified_time( 'c', true, $update ),
				'articleBody'   => wp_trim_words( wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $update->post_content ) ) ), 120 ),
				'author'        => array(
					'@type' => 'Person',
					'name'  => get_the_author_meta( 'display_name', (int) $update->post_author ),
				),
			);
		}

		$data = array(
			'@context'          => 'https://schema.org',
			'@type'             => 'LiveBlogPosting',
			'headline'          => wp_html_excerpt( get_the_title( $blog ), 110, '…' ),
			'url'               => $permalink,
			'mainEntityOfPage'  => $permalink,
			'datePublished'     => get_post_time( 'c', true, $blog ),
			'dateModified'      => $index['latest_ts'] ? gmdate( 'c', $index['latest_ts'] ) : get_post_modified_time( 'c', true, $blog ),
			'coverageStartTime' => get_post_time( 'c', true, $blog ),
			'author'            => array(
				'@type' => 'Person',
				'name'  => get_the_author_meta( 'display_name', (int) $blog->post_author ),
			),
			'liveBlogUpdate'    => $updates,
		);

		if ( has_excerpt( $blog ) ) {
			$data['description'] = wp_strip_all_tags( get_the_excerpt( $blog ) );
		}
		if ( has_post_thumbnail( $blog ) ) {
			$data['image'] = get_the_post_thumbnail_url( $blog, 'full' );
		}
		if ( 'ended' === bday_liveblog_status( $blog->ID ) ) {
			$ended_at                  = (int) get_post_meta( $blog->ID, BDAY_LB_META_ENDED_AT, true );
			$data['coverageEndTime'] = gmdate( 'c', $ended_at ? $ended_at : ( $index['latest_ts'] ? $index['latest_ts'] : time() ) );
		}

		printf( "<script type=\"application/ld+json\">%s</script>\n", wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) );
	}
);

/**
 * A red "LIVE" badge on the thumbnail of a live blog that is still running,
 * wherever the site shows it as a card (homepage, sections, related).
 * Positioned like the existing video badge, inside the same media wrappers.
 */
if ( bday_liveblog_settings()['card_badge'] ) {
	add_filter(
		'bday_card_media_html',
		static function ( string $html, int $post_id ): string {
			if ( ! bday_liveblog_is_live_blog( $post_id ) || 'live' !== bday_liveblog_status( $post_id ) ) {
				return $html;
			}
			return $html . '<span class="bday-lb-card-badge"><span class="bday-lb-card-badge__dot" aria-hidden="true"></span>Live</span>';
		},
		20,
		2
	);

	// A few rules, site-wide, so the badge needs no extra stylesheet.
	add_action(
		'wp_enqueue_scripts',
		static function (): void {
			if ( ! wp_style_is( 'bday-main', 'enqueued' ) ) {
				return;
			}
			wp_add_inline_style(
				'bday-main',
				'.bday-lb-card-badge{position:absolute;top:8px;left:8px;z-index:2;display:inline-flex;align-items:center;gap:5px;padding:3px 7px;border-radius:3px;background:#E30613;color:#fff;font:800 10.5px/1.2 var(--font-ui,sans-serif);letter-spacing:.08em;text-transform:uppercase;pointer-events:none}'
				. '.bday-lb-card-badge__dot{width:6px;height:6px;border-radius:50%;background:#fff;animation:bday-lb-card-pulse 1.6s ease-in-out infinite}'
				. '@keyframes bday-lb-card-pulse{50%{opacity:.35}}'
				. '@media (prefers-reduced-motion:reduce){.bday-lb-card-badge__dot{animation:none}}'
			);
		},
		20
	);
}

add_filter(
	'bday_settings_schema',
	static function ( array $schema ): array {
		$schema['live-blog'] = array(
			'tab_label' => 'Live Blog',
			'group'     => 'editorial',
			'option'    => 'bday_addon_live_blog',
			'intro'     => 'Live blogs for breaking news and running events: a timeline of short updates that appears on the page without readers refreshing.',
			'about'     => '<p><strong>Starting one:</strong> write a normal post (headline, summary in the body, featured image, category), tick <em>Run this post as a live blog</em> in the Live blog box, and publish. The post body shows as the "Key points" box at the top.</p>'
				. '<p><strong>Posting updates:</strong> use <em>Post an update</em> in that box, or Live updates → Post an update. Each update has an optional headline, a body (images, embeds, quotes all work), and options to mark it a key event, pin it to the top, or label it (Breaking, Analysis…). Several reporters can post at once.</p>'
				. '<p><strong>Ending it:</strong> set Coverage to <em>Ended</em>. Readers stop polling and the page says coverage has ended.</p>',
			'fields'    => array(
				array(
					'key'         => 'poll_interval',
					'type'        => 'number',
					'label'       => 'Check for new updates every (seconds)',
					'default'     => 30,
					'min'         => 15,
					'description' => 'How often an open live blog asks for new updates. Each open tab makes one small request per interval, so a lower number means more server traffic on a busy story. 30 is a good default; 15 is the minimum.',
				),
				array(
					'key'         => 'per_page',
					'type'        => 'number',
					'label'       => 'Updates per page',
					'default'     => 20,
					'min'         => 5,
					'description' => 'How many updates show before "Load older updates" (maximum 50).',
				),
				array(
					'key'         => 'card_badge',
					'type'        => 'checkbox',
					'label'       => 'Show a LIVE badge on cards',
					'default'     => true,
					'description' => 'Puts a red LIVE badge on the thumbnail wherever a running live blog appears as a card (homepage, sections, related stories). It disappears when coverage is set to Ended.',
				),
			),
		);
		return $schema;
	}
);
