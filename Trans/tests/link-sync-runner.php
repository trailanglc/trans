<?php
/**
 * WordPress/Polylang integration. Run in a test database:
 * wp eval-file wp-content/plugins/Trans/tests/link-sync-runner.php
 * Only processes its own fixtures (does not run the site's full sweep).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}
use Trans\LinkSync;
use Trans\Schema;

// WP-CLI eval-file executes in a function scope, not the global scope.
global $wpdb;

if ( ! LinkSync::ready() || ! Trans\Languages::resolve()->readiness()['ok'] ) {
	throw new RuntimeException( 'Trans schema and Polylang VI/EN are required.' );
}
wp_set_current_user( 1 );
$ids = array();
$terms = array();
$prefix = 'trans-link-test-' . strtolower( wp_generate_password( 8, false ) );
$process = new ReflectionMethod( LinkSync::class, 'process' );
$assert = static function ( bool $ok, string $label ) {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo "OK $label\n";
};
$make = static function ( string $slug, string $lang, string $status, string $content = '' ) use ( &$ids, $prefix ): int {
	$id = wp_insert_post( wp_slash( array(
		'post_title' => $prefix . ' ' . $slug, 'post_name' => $prefix . '-' . $slug,
		'post_type' => 'page', 'post_status' => $status, 'post_content' => $content,
	) ), true );
	if ( is_wp_error( $id ) || ! $id ) {
		throw new RuntimeException( 'fixture creation failed' );
	}
	$ids[] = (int) $id;
	pll_set_post_language( $id, $lang );
	return (int) $id;
};
$index = Schema::link_index_table();
$work = Schema::link_work_table();
$get_row = static fn( int $owner, string $url ) => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$index} WHERE post_id=%d AND url_hash=%s", $owner, hash( 'sha256', $url ) ), ARRAY_A );
try {
	$vi = $make( 'source', 'vi', 'publish' );
	$vi_url = get_permalink( $vi );
	$owner_content = '<p><a href="' . esc_url( $vi_url ) . '">Original words</a></p>[button text="Same" link="' . esc_url( $vi_url ) . '"]';
	$owner = $make( 'owner', 'en', 'publish', $owner_content );
	$slug = get_post_field( 'post_name', $owner );
	update_post_meta( $owner, 'rank_math_title', 'Manual SEO title' );
	$original = get_post_field( 'post_content', $owner );
	$assert( 0 === $process->invoke( null, $owner, LinkSync::MANUAL ), 'initial scan finishes' );
	$assert( 'missing_en' === $get_row( $owner, $vi_url )['status'], 'missing target indexed' );
	$assert( get_post_field( 'post_content', $owner ) === $original, 'missing preserves content' );

	$en = $make( 'target', 'en', 'draft' );
	pll_save_post_translations( array( 'vi' => $vi, 'en' => $en ) );
	$process->invoke( null, $owner, LinkSync::MANUAL );
	$assert( 'draft_en' === $get_row( $owner, $vi_url )['status'], 'draft target indexed' );
	$assert( get_post_field( 'post_content', $owner ) === $original, 'draft preserves content' );
	$wpdb->delete( $work, array( 'post_id' => $owner ) );
	wp_update_post( array( 'ID' => $en, 'post_status' => 'publish' ) );
	// Ensure the test verifies publish with the intended Polylang pair.
	pll_set_post_language( $en, 'en' );
	pll_save_post_translations( array( 'vi' => $vi, 'en' => $en ) );
	$assert( (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$work} WHERE post_id=%d", $owner ) ), 'publish queues dependent owner' );
	$en_url = get_permalink( $en );

	$process->invoke( null, $owner, LinkSync::SCAN );
	$assert( 'ready' === $get_row( $owner, $vi_url )['status'] && get_post_field( 'post_content', $owner ) === $original, 'scan-only does not write' );
	update_post_meta( $owner, '_edit_lock', time() . ':1' );
	$assert( 180 === $process->invoke( null, $owner, LinkSync::MANUAL ), 'active editor deferred' );
	$assert( $original === get_post_field( 'post_content', $owner ), 'active editor content untouched' );
	delete_post_meta( $owner, '_edit_lock' );
	$assert( 0 === $process->invoke( null, $owner, LinkSync::MANUAL ), 'published target synced' );
	$changed = get_post_field( 'post_content', $owner );
	$assert( 2 === substr_count( $changed, $en_url ) && str_contains( $changed, 'Original words' ), 'anchor and button changed' );
	$assert( 'correct' === $get_row( $owner, $en_url )['status'], 'new url indexed' );
	$assert( 'publish' === get_post_status( $owner ) && $slug === get_post_field( 'post_name', $owner ) && 'en' === pll_get_post_language( $owner ) && 'Manual SEO title' === get_post_meta( $owner, 'rank_math_title', true ), 'status slug language and SEO unchanged' );
	$assert( (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::link_logs_table() . " WHERE post_id=%d AND code='updated'", $owner ) ), 'change logged' );
	$process->invoke( null, $owner, LinkSync::MANUAL );
	$assert( $changed === get_post_field( 'post_content', $owner ), 'repeat is idempotent' );

	$wpdb->delete( $work, array( 'post_id' => $owner ) );
	wp_update_post( array( 'ID' => $en, 'post_name' => $prefix . '-renamed' ) );
	$new_url = get_permalink( $en );
	if ( $new_url !== $en_url ) {
		$assert( (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$work} WHERE post_id=%d", $owner ) ), 'slug change queues dependent owner' );
		$process->invoke( null, $owner, LinkSync::MANUAL );
		$assert( 2 === substr_count( get_post_field( 'post_content', $owner ), $new_url ), 'old permalink repaired via verified identity' );
	}

	$vi_term = wp_insert_term( $prefix . ' term VI', 'category', array( 'slug' => $prefix . '-term-vi' ) );
	$en_term = wp_insert_term( $prefix . ' term EN', 'category', array( 'slug' => $prefix . '-term-en' ) );
	if ( is_wp_error( $vi_term ) || is_wp_error( $en_term ) ) {
		throw new RuntimeException( 'term fixture failed' );
	}
	$terms = array( (int) $vi_term['term_id'], (int) $en_term['term_id'] );
	pll_set_term_language( $terms[0], 'vi' );
	pll_set_term_language( $terms[1], 'en' );
	pll_save_term_translations( array( 'vi' => $terms[0], 'en' => $terms[1] ) );
	$term_url = get_term_link( $terms[0], 'category' );
	$term_target = get_term_link( $terms[1], 'category' );
	if ( ! is_wp_error( $term_url ) && ! is_wp_error( $term_target ) && ! str_contains( $term_url, '?' ) ) {
		$res = LinkSync::resolve( $term_url );
		$assert( $res['usable'] && $term_target === $res['url'], 'exact taxonomy URL across languages' );
	}
} finally {
	foreach ( array_reverse( $ids ) as $id ) {
		wp_delete_post( $id, true );
		$wpdb->delete( Schema::link_index_table(), array( 'post_id' => $id ) );
		$wpdb->delete( Schema::link_work_table(), array( 'post_id' => $id ) );
		$wpdb->delete( Schema::link_logs_table(), array( 'post_id' => $id ) );
	}
	foreach ( $terms as $id ) {
		wp_delete_term( $id, 'category' );
	}
}

echo "PASS link-sync-runner\n";
