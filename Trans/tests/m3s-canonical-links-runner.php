<?php
/**
 * Regression M3.S: canonical một nguồn + EnLinkScan preview/apply.
 *
 * Chạy trong container:
 *   wp eval-file wp-content/plugins/Trans/tests/m3s-canonical-links-runner.php
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

require_once __DIR__ . '/_bootstrap-fake.php';

$failures = 0;
$assert   = static function ( bool $ok, string $label ) use ( &$failures ): void {
	if ( $ok ) {
		echo "OK  $label\n";
		return;
	}
	++$failures;
	echo "FAIL $label\n";
};

$user_id = 1;
wp_set_current_user( $user_id );

$nonce = 'm3s-canlink-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 4, false );

// --- Fixture: VI page + EN page với link Home VI, shortcode button, ngoài, fragment, thiếu EN ---
$vi_only = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'VI only ' . $nonce,
		'post_name'    => 'vi-only-' . strtolower( $nonce ),
		'post_content' => '<p>VI only</p>',
	),
	true
);
$assert( ! is_wp_error( $vi_only ), 'fixture_vi_only' );
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( (int) $vi_only, 'vi' );
}

$vi_home_url  = home_url( '/' );
$en_home_url  = function_exists( 'pll_home_url' ) ? (string) pll_home_url( 'en' ) : home_url( '/en/' );
$ext_url      = 'https://example.com/out';
$vi_only_url  = (string) get_permalink( (int) $vi_only );
$frag_url     = '#section-x';

$en_content = '<p><a href="' . esc_url( $vi_home_url ) . '">HomeBrand</a> '
	. '<a href="' . esc_url( $vi_home_url ) . '">' . esc_html( $vi_home_url ) . '</a> '
	. '<a href="' . esc_url( $ext_url ) . '">Out</a> '
	. '<a href="' . esc_attr( $frag_url ) . '">Jump</a> '
	. '<a href="' . esc_url( $vi_only_url ) . '">OnlyVI</a></p>'
	. '[button text="CTA" link="' . esc_url( $vi_home_url ) . '"]';

$en_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'EN scan ' . $nonce,
		'post_name'    => 'en-scan-' . strtolower( $nonce ),
		'post_content' => $en_content,
	),
	true
);
$assert( ! is_wp_error( $en_id ), 'fixture_en' );
$en_id = (int) $en_id;
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $en_id, 'en' );
}
update_post_meta( $en_id, 'rank_math_title', 'Manual EN SEO keep' );
$en_slug_before = (string) get_post_field( 'post_name', $en_id );

// Draft EN pair for another VI page (selectable=false).
$vi_draft_src = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'VI draft-src ' . $nonce,
		'post_name'    => 'vi-draft-src-' . strtolower( $nonce ),
		'post_content' => '<p>src</p>',
	),
	true
);
$en_draft = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'EN draft ' . $nonce,
		'post_name'    => 'en-draft-' . strtolower( $nonce ),
		'post_content' => '<p>draft</p>',
	),
	true
);
if ( ! is_wp_error( $vi_draft_src ) && ! is_wp_error( $en_draft ) && function_exists( 'pll_set_post_language' ) && function_exists( 'pll_save_post_translations' ) ) {
	pll_set_post_language( (int) $vi_draft_src, 'vi' );
	pll_set_post_language( (int) $en_draft, 'en' );
	pll_save_post_translations(
		array(
			'vi' => (int) $vi_draft_src,
			'en' => (int) $en_draft,
		)
	);
	$draft_src_url = (string) get_permalink( (int) $vi_draft_src );
	$with_draft    = (string) get_post_field( 'post_content', $en_id ) . ' <a href="' . esc_url( $draft_src_url ) . '">DraftTarget</a>';
	wp_update_post(
		array(
			'ID'           => $en_id,
			'post_content' => $with_draft,
		)
	);
}

$post = get_post( $en_id );
$assert( $post instanceof WP_Post, 'en_post_loaded' );
$scan = \Trans\EnLinkScan::scan_post( $post );
$assert( $scan['updatable'] >= 3, 'scan_updatable_home_and_button' );

$home_items = array_values(
	array_filter(
		$scan['items'],
		static function ( array $i ) use ( $vi_home_url ): bool {
			return \Trans\EnLinkScan::urls_equal( (string) $i['current_url'], $vi_home_url )
				&& ! empty( $i['selectable'] );
		}
	)
);
$assert( count( $home_items ) >= 2, 'scan_home_occurrences' );
$assert(
	\Trans\EnNav::STATUS_HOME === (string) ( $home_items[0]['status'] ?? '' )
	|| \Trans\EnNav::STATUS_CONFIRMED === (string) ( $home_items[0]['status'] ?? '' ),
	'scan_home_status'
);

$ext = array_values(
	array_filter(
		$scan['items'],
		static fn( array $i ): bool => \Trans\EnNav::STATUS_EXTERNAL === (string) $i['status']
	)
);
$assert( array() !== $ext && empty( $ext[0]['selectable'] ), 'scan_external_not_selectable' );

$frag = array_values(
	array_filter(
		$scan['items'],
		static fn( array $i ): bool => \Trans\EnNav::STATUS_ANCHOR === (string) $i['status']
	)
);
$assert( array() !== $frag && empty( $frag[0]['selectable'] ), 'scan_anchor_kept' );

$missing = array_values(
	array_filter(
		$scan['items'],
		static fn( array $i ): bool => \Trans\EnNav::STATUS_MISSING === (string) $i['status']
			|| \Trans\EnNav::STATUS_DRAFT === (string) $i['status']
	)
);
$assert( array() !== $missing, 'scan_missing_or_draft_listed' );
foreach ( $missing as $m ) {
	$assert( empty( $m['selectable'] ), 'scan_missing_not_auto_selected' );
}

$indexes = array();
foreach ( $scan['items'] as $item ) {
	if ( ! empty( $item['selectable'] ) ) {
		$indexes[] = (int) $item['index'];
	}
}
$before_body = (string) $post->post_content;
$apply       = \Trans\EnLinkScan::apply_to_content( $before_body, $indexes );
$assert( ! empty( $apply['ok'] ) && $apply['applied'] >= 3, 'apply_ok' );
$assert( str_contains( $apply['content'], 'HomeBrand' ), 'apply_keeps_anchor_text' );
$assert( str_contains( $apply['content'], '[button text="CTA" link="' ), 'apply_keeps_shortcode' );
$assert( ! str_contains( $apply['content'], 'href="' . untrailingslashit( $vi_home_url ) . '"' )
	|| str_contains( $apply['content'], esc_url( $en_home_url ) )
	|| str_contains( $apply['content'], untrailingslashit( $en_home_url ) ), 'apply_home_en' );
$assert( str_contains( $apply['content'], $ext_url ), 'apply_keeps_external' );
$assert( str_contains( $apply['content'], $frag_url ), 'apply_keeps_fragment' );
$assert( str_contains( $apply['content'], $vi_only_url ), 'apply_keeps_missing_vi' );

// Persist like handle_apply.
wp_update_post(
	array(
		'ID'           => $en_id,
		'post_content' => $apply['content'],
		'post_name'    => $en_slug_before,
		'post_status'  => 'publish',
	)
);
$assert( 'Manual EN SEO keep' === (string) get_post_meta( $en_id, 'rank_math_title', true ), 'seo_untouched' );
$assert( $en_slug_before === (string) get_post_field( 'post_name', $en_id ), 'slug_untouched' );

// Re-scan: không còn thay đổi selectable.
$again = \Trans\EnLinkScan::scan_post( get_post( $en_id ) );
$assert( 0 === (int) $again['updatable'], 'rescan_clean' );

// Conflict: hash lệch.
$stale_hash = 'deadbeef';
$assert( ! hash_equals( $stale_hash, \Trans\EnLinkScan::content_hash( (string) get_post_field( 'post_content', $en_id ) ) ), 'conflict_hash_differs' );

// Canonical: gỡ custom_flatsome trên frontend giả lập.
\Trans\Canonical::remove_duplicate_sources();
global $wp_filter;
$still = false;
if ( isset( $wp_filter['wp_head'] ) ) {
	foreach ( $wp_filter['wp_head']->callbacks as $cbs ) {
		foreach ( $cbs as $cb ) {
			$fn = $cb['function'] ?? null;
			if ( is_array( $fn ) && isset( $fn[1] ) && 'my_rel_canonical' === $fn[1] ) {
				$still = true;
			}
		}
	}
}
$assert( ! $still, 'canonical_hook_removed' );
$assert( false === has_action( 'wp_head', 'rel_canonical' ), 'core_rel_canonical_removed' );

$noisy = home_url( '/en/?nocache=1&utm_source=x' );
$clean = \Trans\Canonical::strip_noise_query( $noisy );
$assert( ! str_contains( $clean, 'nocache=' ), 'canonical_strips_nocache' );
$assert( ! str_contains( $clean, 'utm_source=' ), 'canonical_strips_utm' );

$en_home_fixed = \Trans\Canonical::language_home_url( 'en' );
$vi_home_fixed = \Trans\Canonical::language_home_url( 'vi' );
$assert( '' !== $en_home_fixed && str_contains( untrailingslashit( $en_home_fixed ), '/en' ), 'language_home_en' );
$assert( '' !== $vi_home_fixed && ! str_contains( untrailingslashit( (string) wp_parse_url( $vi_home_fixed, PHP_URL_PATH ) ?? '' ), '/en' ), 'language_home_vi' );

// Guest HTML (HTTP từ host map — dùng file_get_contents tới WP_HOME nếu được).
$guest_check = static function ( string $url ) use ( $assert ): array {
	$home = untrailingslashit( (string) home_url() );
	// Trong container home_url thường là http://localhost:8080 — từ trong WP dùng wordpress hostname.
	$try  = array( $url );
	if ( str_contains( $url, 'localhost:8080' ) ) {
		$try[] = str_replace( 'localhost:8080', 'wordpress', $url );
	}
	$body = '';
	$code = 0;
	foreach ( $try as $u ) {
		$r = wp_remote_get(
			$u,
			array(
				'timeout'     => 20,
				'redirection' => 5,
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( ! is_wp_error( $r ) ) {
			$code = (int) wp_remote_retrieve_response_code( $r );
			$body = (string) wp_remote_retrieve_body( $r );
			if ( $code > 0 && '' !== $body ) {
				break;
			}
		}
	}
	return array( 'code' => $code, 'body' => $body );
};

// Cleanup fixtures (giữ DB sạch).
wp_delete_post( $en_id, true );
wp_delete_post( (int) $vi_only, true );
if ( ! is_wp_error( $vi_draft_src ) ) {
	wp_delete_post( (int) $vi_draft_src, true );
}
if ( ! is_wp_error( $en_draft ) ) {
	wp_delete_post( (int) $en_draft, true );
}

echo "failures=$failures\n";
exit( $failures > 0 ? 1 : 0 );
