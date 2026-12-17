<?php
/**
 * Kiểm SEO fixture M2 (publish tạm rồi hoàn nguyên) + baseline.
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$ids    = get_option( 'trans_m2_acceptance_ids' );
$seo_en = is_array( $ids ) ? (int) ( $ids['seo_en'] ?? 0 ) : 0;
if ( $seo_en <= 0 || ! get_post( $seo_en ) ) {
	echo "missing_seo_fixture\n";
	exit( 1 );
}

echo 'seo_status=' . get_post_status( $seo_en ) . PHP_EOL;
echo 'seo_title=' . (string) get_post_meta( $seo_en, 'rank_math_title', true ) . PHP_EOL;
echo 'seo_desc=' . (string) get_post_meta( $seo_en, 'rank_math_description', true ) . PHP_EOL;

wp_update_post(
	array(
		'ID'          => $seo_en,
		'post_status' => 'publish',
	)
);
clean_post_cache( $seo_en );
$pub = get_permalink( $seo_en );
echo 'pub_url=' . ( is_string( $pub ) ? $pub : '' ) . PHP_EOL;
$robots = get_post_meta( $seo_en, 'rank_math_robots', true );
echo 'robots=' . ( is_array( $robots ) ? wp_json_encode( $robots ) : (string) $robots ) . PHP_EOL;

$res  = wp_remote_get(
	is_string( $pub ) ? $pub : home_url( '/' ),
	array(
		'timeout'     => 15,
		'redirection' => 0,
	)
);
$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
$body = is_wp_error( $res ) ? '' : (string) wp_remote_retrieve_body( $res );
echo 'http=' . $code . PHP_EOL;
echo 'has_canonical=' . ( preg_match( '/rel=["\']canonical["\']/i', $body ) ? 'yes' : 'no' ) . PHP_EOL;
echo 'has_hreflang=' . ( preg_match( '/hreflang=/i', $body ) ? 'yes' : 'no' ) . PHP_EOL;
echo 'has_robots_meta=' . ( preg_match( '/name=["\']robots["\']/i', $body ) ? 'yes' : 'no' ) . PHP_EOL;
if ( preg_match( '/<link[^>]+rel=["\']canonical["\'][^>]*>/i', $body, $m ) ) {
	echo 'canonical_tag=' . $m[0] . PHP_EOL;
}
if ( preg_match_all( '/hreflang=["\']([^"\']+)["\']/i', $body, $hm ) ) {
	echo 'hreflangs=' . implode( ',', array_unique( $hm[1] ) ) . PHP_EOL;
}

$sm      = wp_remote_get( home_url( '/post-sitemap.xml' ), array( 'timeout' => 15 ) );
$sm_body = is_wp_error( $sm ) ? '' : (string) wp_remote_retrieve_body( $sm );
$path    = is_string( $pub ) ? (string) wp_parse_url( $pub, PHP_URL_PATH ) : '';
$in_sm   = ( '' !== $path && str_contains( $sm_body, $path ) ) || str_contains( $sm_body, (string) $seo_en );
echo 'in_post_sitemap=' . ( $in_sm ? 'yes' : 'no' ) . PHP_EOL;

wp_update_post(
	array(
		'ID'          => $seo_en,
		'post_status' => 'draft',
	)
);
echo 'reverted=' . get_post_status( $seo_en ) . PHP_EOL;

echo 'home97=' . (int) get_option( 'page_on_front' ) . ' status=' . get_post_status( 97 ) . PHP_EOL;
echo 'p334=' . get_post_status( 334 ) . ' url=' . (string) get_permalink( 334 ) . PHP_EOL;
$term = get_term_by( 'slug', 'ban-ca-58win', 'category' );
if ( ! $term instanceof WP_Term ) {
	$terms = get_terms(
		array(
			'taxonomy'   => 'category',
			'hide_empty' => false,
			'number'     => 3,
		)
	);
	$term = ( is_array( $terms ) && $terms ) ? $terms[0] : null;
}
if ( $term instanceof WP_Term ) {
	$link = get_term_link( $term );
	echo 'cat=' . $term->slug . ' url=' . ( is_string( $link ) ? $link : '' ) . PHP_EOL;
}

foreach ( wp_get_nav_menus() as $menu ) {
	$lang = function_exists( 'pll_get_term_language' ) ? (string) pll_get_term_language( $menu->term_id ) : '?';
	echo 'menu ' . $menu->term_id . ' ' . $menu->name . ' lang=' . $lang . PHP_EOL;
}
echo 'm1_936=' . get_post_status( 936 ) . ' m1_937=' . get_post_status( 937 ) . PHP_EOL;
echo "seo_check_ok\n";
