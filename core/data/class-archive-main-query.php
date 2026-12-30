<?php
/**
 * Archive main-query handling (added 2026-12-11 for the RDS CPU incident on
 * the taxonomy listing query).
 *
 * 1. Pagination cap. Crawlers walking /category/x/page/4000/ made MySQL
 *    sort and discard thousands of rows per request, and every page number
 *    was its own cache miss. Archive, search and blog-index pages past
 *    bday_max_archive_page (default 50) now 404 without running any SQL.
 *    The "Load more" button fetches these same page URLs, so it is capped
 *    too.
 *
 * 2. One query per archive page, not two. category/tag/author/search pages
 *    used to run WordPress's main query and then a second, near-identical
 *    query in template-parts/archive/listing.php. The main query is now
 *    shaped to what the listing shows (12 posts of type 'post') and
 *    listing.php renders it directly.
 *
 * 3. Cached main query. The main query's post IDs and pagination totals are
 *    cached for 10 minutes in the 'listing' namespace. That namespace's
 *    generation is bumped on every post save (class-query-cache.php), so
 *    new stories still show up immediately.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bday_Archive_Main_Query {

	/** Query var marking a main query that listing.php can render directly. */
	public const LISTING_FLAG = 'bday_listing';

	/** Query var marking a main query whose page number is past the cap. */
	public const OVER_CAP_FLAG = 'bday_paged_over_cap';

	/** Posts per page — must match the grid listing.php renders. */
	public const PER_PAGE = 12;

	/** Default deepest page an archive serves; filter bday_max_archive_page. */
	public const DEFAULT_MAX_PAGE = 50;

	private const CACHE_NAMESPACE = 'listing';
	private const CACHE_TTL       = 600; // 10 minutes; freshness comes from generation bumps on save_post.

	public static function init(): void {
		add_action( 'pre_get_posts', array( __CLASS__, 'shape_main_query' ), 20 );
		add_filter( 'posts_pre_query', array( __CLASS__, 'serve_main_query' ), 10, 2 );
		add_action( 'wp', array( __CLASS__, 'send_404_over_cap' ) );
	}

	public static function max_page(): int {
		return max( 1, (int) apply_filters( 'bday_max_archive_page', self::DEFAULT_MAX_PAGE ) );
	}

	public static function shape_main_query( WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || $query->is_feed() || $query->is_preview() ) {
			return;
		}

		$paged = max( 1, (int) $query->get( 'paged' ) );
		if ( $paged > self::max_page() && ( $query->is_archive() || $query->is_search() || $query->is_home() ) ) {
			$query->set( self::OVER_CAP_FLAG, true );
			return;
		}

		// Only the page types whose templates render listing.php's
		// post-only grid. Custom taxonomies and post-type archives keep
		// their own templates and queries.
		if ( ! ( $query->is_category() || $query->is_tag() || $query->is_author() || $query->is_search() ) ) {
			return;
		}

		$query->set( 'post_type', 'post' );
		$query->set( 'posts_per_page', self::PER_PAGE );
		$query->set( self::LISTING_FLAG, true );
	}

	/**
	 * Short-circuits the main query's SQL: returns no posts for an over-cap
	 * page, and serves listing pages from the cache.
	 *
	 * @param WP_Post[]|int[]|null $posts Null unless another filter already answered.
	 * @return WP_Post[]|int[]|null
	 */
	public static function serve_main_query( $posts, WP_Query $query ) {
		if ( null !== $posts || ! $query->is_main_query() ) {
			return $posts;
		}

		if ( $query->get( self::OVER_CAP_FLAG ) ) {
			$query->found_posts   = 0;
			$query->max_num_pages = 0;
			return array();
		}

		$fields = (string) $query->get( 'fields' );
		if ( ! $query->get( self::LISTING_FLAG ) || ( '' !== $fields && 'all' !== $fields ) ) {
			return null;
		}

		// Rebuild from the original request vars, not $query->query_vars:
		// parsing adds derived vars (cat alongside category_name, etc.), and
		// re-parsing those yields a duplicate tax clause — a second join
		// (tt1) that brings back GROUP BY and the filesort.
		$vars = array_merge(
			(array) $query->query,
			array(
				'post_type'      => 'post',
				'posts_per_page' => self::PER_PAGE,
				'paged'          => max( 1, (int) $query->get( 'paged' ) ),
				'fields'         => 'ids',
			)
		);

		$result = Bday_Query_Cache::remember(
			self::CACHE_NAMESPACE,
			'main:' . md5( (string) wp_json_encode( $vars ) ),
			static function () use ( $vars ): array {
				// A secondary query: not the main query, so neither hook in
				// this class touches it; the taxonomy optimizer still applies.
				$inner = new WP_Query( $vars );
				return array(
					'ids'   => array_map( 'intval', $inner->posts ),
					'found' => (int) $inner->found_posts,
					'pages' => (int) $inner->max_num_pages,
				);
			},
			self::CACHE_TTL
		);

		$query->found_posts   = $result['found'];
		$query->max_num_pages = $result['pages'];

		if ( empty( $result['ids'] ) ) {
			return array();
		}

		_prime_post_caches( $result['ids'], true, true );
		return array_values( array_filter( array_map( 'get_post', $result['ids'] ) ) );
	}

	/**
	 * WordPress already 404s a paged archive that has no posts, but an
	 * over-cap page must 404 regardless, so this makes it explicit.
	 */
	public static function send_404_over_cap(): void {
		global $wp_query;
		if ( $wp_query instanceof WP_Query && $wp_query->get( self::OVER_CAP_FLAG ) && ! $wp_query->is_404() ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}
}

Bday_Archive_Main_Query::init();
