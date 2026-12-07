<?php
/**
 * Addon Name: Live Blog
 * Addon Slug: live-blog
 * Description: Turns any post into a live blog: a running, auto-refreshing timeline of short updates with key events, pinned updates and a "Live / Ended" status.
 * Cache Namespace: live_blog
 * Settings Tab: Live Blog
 * Default: on
 *
 * A live blog is an ordinary `post` with the "Run this post as a live blog"
 * box ticked. It stays a post, so it shows up on the homepage, category
 * pages, sitemaps, the ticker and the app like any other article, and keeps
 * its permalink. Its body becomes the "Key points" summary at the top.
 *
 * Each update is its own small post (`bday_live_update`) whose post_parent
 * is the live blog. That way several reporters can post at once without
 * Gutenberg's one-editor post lock getting in the way, each update has a
 * real author and publish time, and an update can be edited or deleted on
 * its own.
 *
 *   includes/model.php   post type, meta keys, the per-blog revision counter
 *   includes/data.php    cached reads (all keyed by revision) + update HTML
 *   includes/rest.php    the two read-only endpoints the page polls
 *   includes/admin.php   editor boxes, the updates list screen
 *   includes/front.php   assets, JSON-LD, homepage "LIVE" badge, settings tab
 *   template-parts/single-liveblog.php   the page itself (single.php routes here)
 *   assets/live-blog.js  polling, "new updates" pill, load older, filters
 *
 * Load: the page is fully server-rendered (works without JS and for
 * crawlers). The browser then polls a small REST endpoint every N seconds
 * (30 by default) while the tab is visible and the blog is Live. The poll
 * sends the revision it has; when nothing changed, the answer is a few
 * bytes from one cached meta read. Every listing query is keyed by the
 * blog's revision through Bday_Query_Cache, so a change is seen at once
 * and an unchanged blog never re-queries. Polling stops when coverage is
 * set to Ended or the tab is hidden, and backs off on errors.
 *
 * Paywall: live blogs are free to read. The page does not call
 * bday_aero_gate_content(), the usual practice for breaking-news coverage.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/model.php';
require_once __DIR__ . '/includes/data.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/front.php';

if ( is_admin() ) {
	require_once __DIR__ . '/includes/admin.php';
}
