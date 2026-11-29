<?php
/**
 * End-of-article newsletter: a category or tag can be given one newsletter, and articles in it end
 * with a signup form for that newsletter only (drawn by assets/src/js/newsletter/ui.js).
 *
 * - Assigned on the category/tag edit screen (Posts → Categories / Tags), or from the Newsletter
 *   settings tab, which lists every assignment.
 * - Stored in bday_addon_newsletter['category_mappings'] as term_id → FluentCRM list id. The key
 *   predates tags; term ids are unique across taxonomies, so tags share it, and the categories
 *   mapped before this keep working.
 * - An article with several assigned terms carries all of them in order of specificity: its tags,
 *   then its Yoast primary category, then its other categories. The browser shows the first one
 *   the console offers and the reader doesn't already get, and nothing when there's none, so a
 *   reader never sees a form for a newsletter they already receive.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BDAY_NEWSLETTER_TERM_TAXONOMIES = array( 'category', 'post_tag' );

/** @return array<int,int> term_id → list id, assigned terms only. */
function bday_newsletter_term_mappings(): array {
	$settings = get_option( 'bday_addon_newsletter', array() );
	$map      = array();
	foreach ( (array) ( $settings['category_mappings'] ?? array() ) as $term_id => $list_id ) {
		if ( (int) $term_id > 0 && (int) $list_id > 0 ) {
			$map[ (int) $term_id ] = (int) $list_id;
		}
	}
	return $map;
}

/** Assigns (or, with 0, clears) a term's newsletter. */
function bday_newsletter_save_term_mapping( int $term_id, int $list_id ): void {
	$settings = get_option( 'bday_addon_newsletter', array() );
	$map      = (array) ( $settings['category_mappings'] ?? array() );
	if ( $list_id > 0 ) {
		$map[ $term_id ] = $list_id;
	} else {
		unset( $map[ $term_id ] );
	}
	$settings['category_mappings'] = $map;
	update_option( 'bday_addon_newsletter', $settings );
}

/**
 * The newsletters assigned to a post's terms, most specific first, one entry per newsletter.
 * Uses the post's already-cached terms, so it adds no queries to an article render.
 *
 * @return array<int, array{id:int, label:string, type:string}>
 */
function bday_newsletter_candidates_for_post( int $post_id ): array {
	$map = bday_newsletter_term_mappings();
	if ( empty( $map ) ) {
		return array();
	}
	$terms = array();
	foreach ( (array) get_the_tags( $post_id ) as $tag ) {
		if ( $tag instanceof WP_Term ) {
			$terms[] = $tag;
		}
	}
	$categories = get_the_category( $post_id );
	$primary    = function_exists( 'yoast_get_primary_term_id' ) ? (int) yoast_get_primary_term_id( 'category', $post_id ) : 0;
	if ( $primary ) {
		usort( $categories, static fn( $a, $b ) => (int) ( $b->term_id === $primary ) <=> (int) ( $a->term_id === $primary ) );
	}
	$terms = array_merge( $terms, $categories );

	$candidates = array();
	$seen       = array();
	foreach ( $terms as $term ) {
		$list_id = $map[ $term->term_id ] ?? 0;
		if ( ! $list_id || isset( $seen[ $list_id ] ) ) {
			continue;
		}
		$seen[ $list_id ] = true;
		$candidates[]     = array(
			'id'    => $list_id,
			'label' => html_entity_decode( $term->name, ENT_QUOTES ),
			'type'  => 'post_tag' === $term->taxonomy ? 'tag' : 'category',
		);
	}
	return $candidates;
}

// ------------------------------------------------------------------ category / tag edit screens

/** The newsletter <select> for a term: the console's offered lists, plus the current one if it isn't offered. */
function bday_newsletter_term_select( int $current ): string {
	$offered = function_exists( 'bday_newsletter_service_lists' ) ? bday_newsletter_service_lists() : null;
	$titles  = array();
	foreach ( (array) $offered as $list ) {
		$titles[ (int) $list['id'] ] = $list['title'];
	}
	$html = '<select name="bday_newsletter_list" id="bday-newsletter-list"><option value="0">— None —</option>';
	foreach ( $titles as $id => $title ) {
		$html .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $current, $id, false ) . '>' . esc_html( $title ) . '</option>';
	}
	if ( $current && ! isset( $titles[ $current ] ) ) {
		$html .= '<option value="' . esc_attr( (string) $current ) . '" selected>FluentCRM list ' . esc_html( (string) $current ) . ' (not offered in the console)</option>';
	}
	$html .= '</select>';
	if ( null === $offered ) {
		$html .= '<p class="description">The newsletters offered in the console couldn’t be read right now; the current choice is kept.</p>';
	} elseif ( empty( $offered ) ) {
		$html .= '<p class="description">No newsletters are offered in the AeroPaywall console yet.</p>';
	}
	return $html;
}

function bday_newsletter_term_help(): string {
	return 'Articles with this term end with a signup form for this newsletter. Readers who already get it don’t see the form. If an article has several terms with newsletters, a tag wins over a category, and the primary category over other categories.';
}

foreach ( BDAY_NEWSLETTER_TERM_TAXONOMIES as $bday_taxonomy ) {
	add_action(
		"{$bday_taxonomy}_add_form_fields",
		static function (): void {
			wp_nonce_field( 'bday_newsletter_term', 'bday_newsletter_term_nonce' );
			echo '<div class="form-field"><label for="bday-newsletter-list">End-of-article newsletter</label>'
				. bday_newsletter_term_select( 0 ) // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
				. '<p>' . esc_html( bday_newsletter_term_help() ) . '</p></div>';
		}
	);
	add_action(
		"{$bday_taxonomy}_edit_form_fields",
		static function ( WP_Term $term ): void {
			$current = bday_newsletter_term_mappings()[ $term->term_id ] ?? 0;
			echo '<tr class="form-field"><th scope="row"><label for="bday-newsletter-list">End-of-article newsletter</label></th><td>';
			wp_nonce_field( 'bday_newsletter_term', 'bday_newsletter_term_nonce' );
			echo bday_newsletter_term_select( (int) $current ) // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
				. '<p class="description">' . esc_html( bday_newsletter_term_help() ) . '</p></td></tr>';
		}
	);
	add_action( "created_{$bday_taxonomy}", 'bday_newsletter_save_term_from_form' );
	add_action( "edited_{$bday_taxonomy}", 'bday_newsletter_save_term_from_form' );
}
unset( $bday_taxonomy );

/** Saves the edit/add screen's choice. Quick Edit doesn't post the field, so it leaves the mapping alone. */
function bday_newsletter_save_term_from_form( int $term_id ): void {
	if ( ! isset( $_POST['bday_newsletter_term_nonce'], $_POST['bday_newsletter_list'] ) ) {
		return;
	}
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bday_newsletter_term_nonce'] ) ), 'bday_newsletter_term' ) ) {
		return;
	}
	if ( ! current_user_can( 'edit_term', $term_id ) ) {
		return;
	}
	bday_newsletter_save_term_mapping( $term_id, (int) $_POST['bday_newsletter_list'] );
}
