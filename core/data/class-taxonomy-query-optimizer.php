<?php
/**
 * Taxonomy Query Optimizer for AWS RDS / MySQL Performance.
 *
 * Resolves the RDS CPU-spike query signature:
 * SELECT wp_posts.ID FROM wp_posts
 * LEFT JOIN wp_term_relationships ON (wp_posts.ID = wp_term_relationships.object_id)
 * WHERE 1=1 AND (wp_term_relationships.term_taxonomy_id IN (...))
 * AND wp_posts.post_type = 'post' AND (wp_posts.post_status = 'publish')
 * GROUP BY wp_posts.ID ORDER BY wp_posts.post_date DESC LIMIT ...
 *
 * Root cause: WP_Tax_Query joins wp_term_relationships and adds
 * `GROUP BY wp_posts.ID` to collapse duplicate rows. Grouping on ID while
 * sorting on post_date forces MySQL to materialise every matching post into
 * a temporary table and filesort it before the LIMIT applies.
 *
 * Fix (rewritten 2026-12-11): replace the join + GROUP BY with a semi-join,
 *   WHERE EXISTS (SELECT 1 FROM wp_term_relationships
 *                 WHERE object_id = wp_posts.ID AND term_taxonomy_id IN (...))
 * A semi-join can never produce duplicate rows, so no GROUP BY is needed,
 * and MySQL 8 may walk the (post_type, post_status, post_date) index
 * backwards, probing the term_relationships primary key per row, and stop
 * once the LIMIT is met.
 *
 * The previous version of this class only removed the GROUP BY. That was
 * wrong whenever the IN list held more than one term — which is the
 * default for any category with children (include_children => true): a
 * post filed in both a parent and a child category came back twice,
 * showing duplicate cards and fewer unique posts per page.
 *
 * Only the exact single-clause shape WP_Tax_Query emits is rewritten. Any
 * other shape (several tax clauses with tt1/tt2 aliases, OR relations,
 * extra joins such as meta queries, a non-ID GROUP BY) is left untouched.
 *
 * The rewrite runs at two levels: on WP_Query's clauses (posts_clauses_request)
 * and, for callers that skip query filters (get_posts() defaults to
 * suppress_filters => true, common in plugins), on the final SQL string via
 * wpdb's 'query' filter (rewrite_raw_sql(), added 2026-12-14).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bday_Taxonomy_Query_Optimizer {

	public static function init(): void {
		// posts_clauses_request runs after every posts_clauses filter, so this
		// sees the final clauses and no later filter can re-reference the
		// join alias removed here. Like any query filter it is skipped when a
		// caller passes suppress_filters => true (get_posts()'s default).
		add_filter( 'posts_clauses_request', array( __CLASS__, 'rewrite_tax_join_as_exists' ), 999, 2 );

		// Database-level fallback (added 2026-12-14) for callers that skip
		// query filters — plugins calling get_posts() with its default
		// suppress_filters => true. wpdb applies the 'query' filter to every
		// statement, so the same rewrite reaches them. Queries the filter
		// above already rewrote no longer contain the join and pass through.
		add_filter( 'query', array( __CLASS__, 'rewrite_raw_sql' ), 999 );

		// Yoast SEO / XML Sitemap Optimization for AWS RDS
		// Default 1,000 entries per sitemap page causes deep-offset timeouts on large DBs.
		// Capping to 250 entries per chunk prevents memory exhaustion and RDS lock timeouts.
		add_filter( 'wpseo_posts_per_page_sitemap', array( __CLASS__, 'optimize_sitemap_chunk_size' ) );
		add_filter( 'wpseo_enable_xml_sitemap_transient_caching', '__return_true' );
	}

	/**
	 * Limits Yoast XML sitemap batch size from 1,000 to 250 posts per chunk.
	 */
	public static function optimize_sitemap_chunk_size( int $max ): int {
		return 250;
	}

	/**
	 * Rewrites a single-clause taxonomy IN join into an EXISTS semi-join and
	 * drops the GROUP BY it no longer needs.
	 *
	 * @param array<string, string> $clauses Query clauses.
	 * @param WP_Query              $query   Query instance.
	 * @return array<string, string>
	 */
	public static function rewrite_tax_join_as_exists( array $clauses, WP_Query $query ): array {
		global $wpdb;

		$tr    = $wpdb->term_relationships;
		$posts = $wpdb->posts;
		$join  = (string) ( $clauses['join'] ?? '' );

		if ( '' === $join || false === strpos( $join, $tr ) ) {
			return $clauses;
		}

		// The join must be exactly the one WP_Tax_Query emits for a single
		// clause — nothing else joined that would still need GROUP BY.
		$join_pattern = '/^\s*(?:LEFT|INNER)\s+JOIN\s+' . preg_quote( $tr, '/' ) . '\s+ON\s*\(\s*'
			. preg_quote( $posts, '/' ) . '\.ID\s*=\s*' . preg_quote( $tr, '/' ) . '\.object_id\s*\)\s*$/i';
		if ( ! preg_match( $join_pattern, $join ) ) {
			return $clauses;
		}

		// GROUP BY must be absent or exactly wp_posts.ID.
		$groupby = trim( (string) ( $clauses['groupby'] ?? '' ) );
		if ( '' !== $groupby && "{$posts}.ID" !== $groupby ) {
			return $clauses;
		}

		// WHERE must reference the joined table exactly once, as an IN list
		// of term_taxonomy_ids.
		$where       = (string) ( $clauses['where'] ?? '' );
		$in_pattern  = '/' . preg_quote( $tr, '/' ) . '\.term_taxonomy_id\s+IN\s+\(\s*([0-9]+(?:\s*,\s*[0-9]+)*)\s*\)/i';
		$match_count = preg_match_all( $in_pattern, $where, $matches );
		if ( 1 !== $match_count || substr_count( $where, $tr . '.' ) !== 1 ) {
			return $clauses;
		}

		// Nothing else may reference the joined table.
		foreach ( array( 'fields', 'orderby', 'distinct', 'limits' ) as $part ) {
			if ( ! empty( $clauses[ $part ] ) && false !== strpos( (string) $clauses[ $part ], $tr ) ) {
				return $clauses;
			}
		}

		$clauses['where']   = preg_replace( $in_pattern, self::exists_sql( $matches[1][0] ), $where, 1 );
		$clauses['join']    = '';
		$clauses['groupby'] = '';

		return $clauses;
	}

	/**
	 * Same rewrite as rewrite_tax_join_as_exists(), applied to the finished
	 * SQL string. Matches only WP_Query's exact output for a single
	 * taxonomy IN clause, and returns the query unchanged on any doubt:
	 *
	 *   SELECT [SQL_CALC_FOUND_ROWS] [DISTINCT] wp_posts.<cols>
	 *   FROM wp_posts  LEFT|INNER JOIN wp_term_relationships ON (wp_posts.ID = wp_term_relationships.object_id)
	 *   WHERE … wp_term_relationships.term_taxonomy_id IN (<ints>) …
	 *   GROUP BY wp_posts.ID
	 *   ORDER BY … [LIMIT …]
	 *
	 * Left alone: any other join, a second reference to the table (OR /
	 * multi-clause tax queries, AND-operator subqueries), selected columns
	 * outside wp_posts or aggregates (removing GROUP BY would change their
	 * result), HAVING, or a second GROUP BY. Term IDs are re-cast to ints;
	 * nothing else in the query is altered.
	 *
	 * @param mixed $sql Statement about to be sent to MySQL.
	 * @return mixed
	 */
	public static function rewrite_raw_sql( $sql ) {
		global $wpdb;

		$tr    = $wpdb->term_relationships;
		$posts = $wpdb->posts;

		// Cheap guards first: this filter sees every query on the site.
		if ( ! is_string( $sql ) || false === strpos( $sql, "JOIN {$tr} ON" ) || false === strpos( $sql, "GROUP BY {$posts}.ID" ) ) {
			return $sql;
		}

		// The table appears exactly three times (join target, join
		// condition, the IN filter), with one JOIN and one GROUP BY in the
		// whole statement.
		if ( 3 !== substr_count( $sql, $tr ) || 1 !== substr_count( $sql, 'JOIN' ) || 1 !== substr_count( $sql, 'GROUP BY' ) ) {
			return $sql;
		}

		$t  = preg_quote( $tr, '/' );
		$p  = preg_quote( $posts, '/' );
		$re = '/^(?<select>\s*SELECT\s+(?:SQL_CALC_FOUND_ROWS\s+)?(?:DISTINCT\s+)?'
			. $p . '\.(?:\*|\w+)(?:\s*,\s*' . $p . '\.\w+)*\s+FROM\s+' . $p . ')'
			. '\s+(?:LEFT|INNER)\s+JOIN\s+' . $t . '\s+ON\s*\(\s*' . $p . '\.ID\s*=\s*' . $t . '\.object_id\s*\)'
			. '(?<where>\s+WHERE\s+.*?)'
			. '\s+GROUP\s+BY\s+' . $p . '\.ID'
			. '(?<rest>\s+ORDER\s+BY\s+.*)$/s';

		if ( ! preg_match( $re, $sql, $m ) ) {
			return $sql;
		}
		if ( false !== stripos( $m['rest'], 'SELECT' ) || false !== stripos( $m['rest'], 'HAVING' ) || false !== strpos( $m['rest'], ';' ) ) {
			return $sql;
		}

		$in_pattern = '/' . $t . '\.term_taxonomy_id\s+IN\s+\(\s*([0-9]+(?:\s*,\s*[0-9]+)*)\s*\)/';
		if ( 1 !== preg_match_all( $in_pattern, $m['where'], $in ) ) {
			return $sql;
		}

		$where = preg_replace( $in_pattern, self::exists_sql( $in[1][0] ), $m['where'], 1 );

		return $m['select'] . $where . $m['rest'];
	}

	/** EXISTS semi-join on wp_term_relationships for a comma list of term_taxonomy_ids. */
	private static function exists_sql( string $id_list ): string {
		global $wpdb;
		$term_ids = implode( ',', array_map( 'intval', preg_split( '/\s*,\s*/', trim( $id_list ) ) ) );
		return "EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} AS bday_tr WHERE bday_tr.object_id = {$wpdb->posts}.ID AND bday_tr.term_taxonomy_id IN ({$term_ids}) )";
	}
}

Bday_Taxonomy_Query_Optimizer::init();
