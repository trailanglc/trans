<?php
/** Preserve existing site data without requiring a specific website or post ID. */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }

function trans_test_post_snapshot( int $id ): ?array {
	$post = get_post( $id );
	if ( ! $post instanceof WP_Post ) { return null; }
	return array( $post->post_title, $post->post_content, $post->post_excerpt, $post->post_status, $post->post_name,
		function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $id, 'slug' ) : null );
}

function trans_test_site_baseline(): array {
	// Also retain the oldest published post in a clean database, not just old staging IDs.
	$ids = array_merge( array( 10, 97, 334, 578, 579 ), get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => true ) ) );
	$posts = array();
	foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
		$snapshot = trans_test_post_snapshot( $id );
		if ( null !== $snapshot ) { $posts[$id] = $snapshot; }
	}
	return array( 'posts' => $posts, 'front' => get_option( 'page_on_front' ), 'show' => get_option( 'show_on_front' ), 'permalink' => get_option( 'permalink_structure' ), 'default' => function_exists( 'pll_default_language' ) ? pll_default_language( 'slug' ) : null );
}

function trans_test_assert_baseline( array $baseline, callable $assert ): void {
	foreach ( $baseline['posts'] as $id => $before ) {
		$assert( $before === trans_test_post_snapshot( (int) $id ), 'existing post unchanged: ' . $id );
	}
	$assert( $baseline['front'] === get_option( 'page_on_front' ) && $baseline['show'] === get_option( 'show_on_front' ), 'homepage settings unchanged' );
	$assert( $baseline['permalink'] === get_option( 'permalink_structure' ), 'permalink settings unchanged' );
	$assert( $baseline['default'] === ( function_exists( 'pll_default_language' ) ? pll_default_language( 'slug' ) : null ), 'default language unchanged' );
}
