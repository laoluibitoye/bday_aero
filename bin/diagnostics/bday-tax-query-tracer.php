<?php
/**
 * Plugin Name: BDAY tax query tracer (TEMPORARY DIAGNOSTIC)
 * Description: Logs which code issues the unoptimized "LEFT JOIN wp_term_relationships … GROUP BY wp_posts.ID ORDER BY post_date" query that RDS Performance Insights flags. Remove when done.
 *
 * Install: copy to wp-content/mu-plugins/ on ONE web server. Leave it for
 * 15–30 minutes of real traffic, then delete it.
 *
 * Output: wp-content/uploads/bday-tax-query-trace.log, one line per
 * distinct caller, with a hit count:
 *   <hits> | <request URI> | <caller backtrace>
 *
 * The theme's optimizer rewrites this query into an EXISTS form, so any
 * query still logged here bypassed it: either the caller passes
 * suppress_filters => true (get_posts()'s default), or the optimizer is
 * not deployed on this server.
 *
 * Cost: one strpos() on every query; a backtrace only on matching
 * queries; the log file is rewritten at most once per request.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bday_Tax_Query_Tracer {

	private const MAX_CALLERS = 200;

	/** @var array<string, array{hits:int, uri:string, caller:string}> */
	private static array $seen = array();

	public static function init(): void {
		add_filter( 'query', array( __CLASS__, 'inspect' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
	}

	public static function inspect( $sql ) {
		global $wpdb;
		if ( ! is_string( $sql ) || false === strpos( $sql, "LEFT JOIN {$wpdb->term_relationships}" ) ) {
			return $sql;
		}
		if ( false === strpos( $sql, "GROUP BY {$wpdb->posts}.ID" ) || false === strpos( $sql, "{$wpdb->posts}.post_date" ) ) {
			return $sql;
		}

		$caller = wp_debug_backtrace_summary( null, 0, false );
		// Drop the wpdb/WP_Query internals so the first frames are the caller.
		$caller = array_values(
			array_filter(
				$caller,
				static function ( string $frame ): bool {
					return ! preg_match( '/^(wpdb->|WP_Query->|WP_Hook->|apply_filters|do_action|Bday_Tax_Query_Tracer|require|include)/', $frame );
				}
			)
		);
		$caller = implode( ' <- ', array_slice( $caller, 0, 8 ) );
		$key    = md5( $caller );

		if ( isset( self::$seen[ $key ] ) ) {
			self::$seen[ $key ]['hits']++;
		} elseif ( count( self::$seen ) < self::MAX_CALLERS ) {
			self::$seen[ $key ] = array(
				'hits'   => 1,
				'uri'    => (string) ( $_SERVER['REQUEST_URI'] ?? ( defined( 'WP_CLI' ) ? 'wp-cli' : '' ) ),
				'caller' => $caller,
			);
		}
		return $sql;
	}

	/** Merges this request's callers into the log, keeping running totals. */
	public static function flush(): void {
		if ( empty( self::$seen ) ) {
			return;
		}
		$uploads = wp_upload_dir();
		$file    = trailingslashit( $uploads['basedir'] ) . 'bday-tax-query-trace.log';

		$handle = @fopen( $file, 'c+' );
		if ( ! $handle ) {
			return;
		}
		flock( $handle, LOCK_EX );

		$totals = array();
		foreach ( explode( "\n", (string) stream_get_contents( $handle ) ) as $line ) {
			$parts = explode( ' | ', $line, 3 );
			if ( 3 === count( $parts ) ) {
				$totals[ md5( $parts[2] ) ] = array( 'hits' => (int) $parts[0], 'uri' => $parts[1], 'caller' => $parts[2] );
			}
		}
		foreach ( self::$seen as $key => $row ) {
			if ( isset( $totals[ $key ] ) ) {
				$totals[ $key ]['hits'] += $row['hits'];
			} elseif ( count( $totals ) < self::MAX_CALLERS ) {
				$totals[ $key ] = $row;
			}
		}
		uasort( $totals, static fn( $a, $b ) => $b['hits'] <=> $a['hits'] );

		$out = '';
		foreach ( $totals as $row ) {
			$out .= $row['hits'] . ' | ' . str_replace( array( "\n", ' | ' ), ' ', $row['uri'] ) . ' | ' . $row['caller'] . "\n";
		}
		ftruncate( $handle, 0 );
		rewind( $handle );
		fwrite( $handle, $out );
		fflush( $handle );
		flock( $handle, LOCK_UN );
		fclose( $handle );
	}
}

Bday_Tax_Query_Tracer::init();
