<?php
/**
 * Post dispatcher: e-edition-category posts get the PDF-viewer template,
 * everything else gets the standard article template. The previous version
 * had a real bug here — the e-edition branch only wrapped the PDF include,
 * then unconditionally rendered the default article template too, so an
 * e-edition post showed both templates back-to-back. Fixed: one or the
 * other, never both.
 */
get_header();

if ( have_posts() ) :
	the_post();

	// 'e-paper' is the real, live category slug every other e-edition code path in this theme
	// uses (core/homepage/data.php, addons/e-edition/includes/legacy-redirect.php,
	// single-bday_edition.php) — this check only ever matched the legacy 'e-edition' slug, so a
	// post actually filed under 'e-paper' silently rendered as a normal article instead of the
	// PDF-viewer template. 'e-edition' is kept as a fallback for any older post still carrying it.
	$cats = wp_get_post_categories( get_the_ID(), array( 'fields' => 'slugs' ) );
	if ( array_intersect( array( 'e-paper', 'e-edition' ), $cats ) && Bday_Addon_Loader::is_enabled( 'e-edition' ) ) {
		get_template_part( 'template-parts/single', 'edition' );
	} elseif ( function_exists( 'bday_liveblog_is_live_blog' ) && bday_liveblog_is_live_blog( get_the_ID() ) ) {
		// A post flagged as a live blog (addons/live-blog). The function only
		// exists while that add-on is on; off, the post renders as an article.
		get_template_part( 'addons/live-blog/template-parts/single', 'liveblog' );
	} else {
		get_template_part( 'template-parts/single', 'default' );
	}
endif;

get_footer();
