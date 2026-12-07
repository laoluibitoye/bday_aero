<?php
/**
 * The two read-only endpoints live-blog.js calls:
 *
 *   GET /wp-json/bday/v1/liveblog/{id}?rev={n}
 *       The poll. If the reader's revision is current, the answer is
 *       {rev, status, unchanged:true}: one cached meta read, a few bytes.
 *       Otherwise it is the cached snapshot (pinned updates, the newest
 *       page, counts, key events).
 *
 *   GET /wp-json/bday/v1/liveblog/{id}/older?before={update id}&ts={unix}
 *       The page after the oldest update the reader has ("Load older").
 *
 * Both are public and anonymous (live-blog.js fetches without cookies), so
 * a CDN in front of /wp-json may cache them. The short max-age lets it fold
 * many readers' polls into one origin hit without holding an update back
 * for long.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'rest_api_init',
	static function (): void {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			'bday/v1',
			'/liveblog/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => 'bday_liveblog_rest_poll',
				'args'                => $id_arg + array(
					// 'type' alone casts it. No intval sanitize_callback: WordPress
					// passes sanitizers three arguments, and PHP 8 makes a
					// built-in like intval() throw on the extra ones.
					'rev' => array(
						'type'    => 'integer',
						'default' => -1,
					),
				),
			)
		);

		register_rest_route(
			'bday/v1',
			'/liveblog/(?P<id>\d+)/older',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => 'bday_liveblog_rest_older',
				'args'                => $id_arg + array(
					'before' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'ts'     => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}
);

/**
 * The live blog behind a request, or a 404 if it isn't a published,
 * non-password-protected live blog. Drafts are never served here.
 *
 * @return WP_Post|WP_Error
 */
function bday_liveblog_rest_blog( WP_REST_Request $request ) {
	$blog = get_post( (int) $request['id'] );
	if ( ! $blog instanceof WP_Post || 'publish' !== $blog->post_status || post_password_required( $blog ) || ! bday_liveblog_is_live_blog( $blog ) ) {
		return new WP_Error( 'bday_liveblog_not_found', 'No such live blog.', array( 'status' => 404 ) );
	}
	return $blog;
}

function bday_liveblog_rest_response( array $data, int $max_age ): WP_REST_Response {
	// Server clock, so "5 min ago" is right even when the reader's isn't.
	$data['now'] = time();
	$response    = new WP_REST_Response( $data );
	$response->header( 'Cache-Control', sprintf( 'public, max-age=%1$d, s-maxage=%1$d', $max_age ) );
	$response->header( 'X-Robots-Tag', 'noindex' );
	return $response;
}

/** @return WP_REST_Response|WP_Error */
function bday_liveblog_rest_poll( WP_REST_Request $request ) {
	$blog = bday_liveblog_rest_blog( $request );
	if ( is_wp_error( $blog ) ) {
		return $blog;
	}

	$rev = bday_liveblog_rev( $blog->ID );
	if ( (int) $request['rev'] === $rev ) {
		return bday_liveblog_rest_response(
			array(
				'rev'       => $rev,
				'status'    => bday_liveblog_status( $blog->ID ),
				'unchanged' => true,
			),
			10
		);
	}

	return bday_liveblog_rest_response( bday_liveblog_snapshot( $blog->ID ), 10 );
}

/** @return WP_REST_Response|WP_Error */
function bday_liveblog_rest_older( WP_REST_Request $request ) {
	$blog = bday_liveblog_rest_blog( $request );
	if ( is_wp_error( $blog ) ) {
		return $blog;
	}

	$page = bday_liveblog_page( $blog->ID, (int) $request['before'], (int) $request['ts'] );

	return bday_liveblog_rest_response(
		array(
			'rev'     => bday_liveblog_rev( $blog->ID ),
			'items'   => bday_liveblog_items( $blog->ID, $page['ids'] ),
			'hasMore' => $page['has_more'],
		),
		30
	);
}
