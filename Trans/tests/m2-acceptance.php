<?php
/**
 * Đóng nghiệm thu M2 trên staging: Flatsome + shared block + SEO fixture + baseline.
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

require_once __DIR__ . '/_bootstrap-fake.php';

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();
$map     = \Trans\Languages::resolve();

$keep = array( 10, 97, 334, 578, 579, 936, 937 );
foreach ( $keep as $id ) {
	echo 'keep_' . $id . '=' . ( get_post( $id ) ? 'yes' : 'no' ) . PHP_EOL;
}

$use_fake = null !== \Trans\Credentials::sending_block();
if ( $use_fake ) {
	if ( ! defined( 'TRANS_USE_FAKE_PROVIDER' ) ) {
		define( 'TRANS_USE_FAKE_PROVIDER', true );
	}
	echo "provider_mode=fake\n";
} else {
	echo "provider_mode=live\n";
}

$block_id = (int) wp_insert_post(
	array(
		'post_type'    => 'blocks',
		'post_status'  => 'publish',
		'post_title'   => 'CTA shared M2 accept',
		'post_name'    => 'trans-m2-accept-cta',
		'post_content' => '[ux_banner height="280px" bg="200"][text_box width="70"][title text="Ưu đãi 58WIN hôm nay"][button text="Đăng ký ngay" color="primary"][/text_box][/ux_banner]',
	),
	true
);
pll_set_post_language( $block_id, 'vi' );

$content_tpl = '[section][row][col span="12"][block id="' . $block_id . '"][title text="%s"][button text="Xem thêm"][/col][/row][/section]';
$page_a      = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Trang Flatsome A M2 accept',
		'post_name'    => 'trans-m2-accept-a',
		'post_content' => sprintf( $content_tpl, 'Banner trang A' ),
	),
	true
);
$page_b = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Trang Flatsome B M2 accept',
		'post_name'    => 'trans-m2-accept-b',
		'post_content' => sprintf( $content_tpl, 'Banner trang B' ),
	),
	true
);
pll_set_post_language( $page_a, 'vi' );
pll_set_post_language( $page_b, 'vi' );

foreach ( array( $page_a, $page_b ) as $pid ) {
	$r = \Trans\Enqueue::attempt( $pid, $user_id );
	echo 'enqueue_' . $pid . '=' . $r['code'] . PHP_EOL;
}
$worked = \Trans\Worker::run( 8 );
echo 'worker=' . wp_json_encode( $worked ) . PHP_EOL;

$block_en = $map->translation( $block_id, 'en' );
$a_en     = $map->translation( $page_a, 'en' );
$b_en     = $map->translation( $page_b, 'en' );
echo 'block_vi=' . $block_id . ' block_en=' . (int) $block_en . PHP_EOL;
echo 'page_a=' . $page_a . ' page_a_en=' . (int) $a_en . PHP_EOL;
echo 'page_b=' . $page_b . ' page_b_en=' . (int) $b_en . PHP_EOL;

$shared = false;
if ( $a_en && $b_en && $block_en ) {
	$ac = (string) get_post( $a_en )->post_content;
	$bc = (string) get_post( $b_en )->post_content;
	$shared = str_contains( $ac, '[block id="' . (int) $block_en . '"]' )
		&& str_contains( $bc, '[block id="' . (int) $block_en . '"]' );
	echo 'shared_block_ref=' . ( $shared ? 'yes' : 'no' ) . PHP_EOL;
	echo 'a_status=' . get_post_status( $a_en ) . ' b_status=' . get_post_status( $b_en ) . ' block_status=' . get_post_status( $block_en ) . PHP_EOL;
	echo 'a_edit=' . admin_url( 'post.php?post=' . (int) $a_en . '&action=edit' ) . PHP_EOL;
	echo 'a_ux=' . admin_url( 'admin.php?page=uxbuilder&post=' . (int) $a_en ) . PHP_EOL;
}

// Footer Theme Options
$theme_mods = get_option( 'theme_mods_flatsome' );
if ( ! is_array( $theme_mods ) ) {
	$theme_mods = get_option( 'theme_mods_flatsome-child' );
}
$footer_keys = array();
if ( is_array( $theme_mods ) ) {
	foreach ( $theme_mods as $key => $value ) {
		if ( is_string( $key ) && ( str_contains( $key, 'footer' ) || str_contains( $key, 'block' ) ) ) {
			if ( is_scalar( $value ) && (string) $value !== '' ) {
				$footer_keys[ $key ] = (string) $value;
			}
		}
	}
}
echo 'footer_theme_mods=' . wp_json_encode( $footer_keys ) . PHP_EOL;
$footer_vi = get_post( 10 );
echo 'footer_10_lang=' . ( $footer_vi ? (string) pll_get_post_language( 10 ) : 'missing' ) . PHP_EOL;
echo 'footer_10_en=' . (int) $map->translation( 10, 'en' ) . PHP_EOL;

// Menus
$menus = wp_get_nav_menus();
foreach ( $menus as $menu ) {
	$lang = function_exists( 'pll_get_term_language' ) ? (string) pll_get_term_language( $menu->term_id ) : '?';
	echo 'menu id=' . $menu->term_id . ' name=' . $menu->name . ' lang=' . $lang . ' count=' . $menu->count . PHP_EOL;
}

// SEO isolated fixture
$seo_id = (int) wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'SEO fixture M2 accept xả kèo',
		'post_name'    => 'trans-m2-seo-accept',
		'post_content' => '<h2>Cách xả kèo</h2><p>Nội dung xả kèo tại 58WIN.</p>',
	),
	true
);
pll_set_post_language( $seo_id, 'vi' );
update_post_meta( $seo_id, 'rank_math_title', 'SEO xả kèo %title%' );
update_post_meta( $seo_id, 'rank_math_description', 'Mô tả xả kèo 58WIN' );
update_post_meta( $seo_id, 'rank_math_focus_keyword', 'xả kèo' );
\Trans\Enqueue::attempt( $seo_id, $user_id );
\Trans\Worker::run( 3 );
$seo_en = $map->translation( $seo_id, 'en' );
echo 'seo_vi=' . $seo_id . ' seo_en=' . (int) $seo_en . PHP_EOL;
if ( $seo_en ) {
	echo 'seo_title=' . (string) get_post_meta( $seo_en, 'rank_math_title', true ) . PHP_EOL;
	echo 'seo_desc=' . (string) get_post_meta( $seo_en, 'rank_math_description', true ) . PHP_EOL;
	echo 'seo_draft_status=' . get_post_status( $seo_en ) . PHP_EOL;
	$draft_url = get_permalink( $seo_en );
	echo 'seo_draft_permalink=' . ( is_string( $draft_url ) ? $draft_url : '' ) . PHP_EOL;

	// Publish temporarily then revert.
	wp_update_post(
		array(
			'ID'          => $seo_en,
			'post_status' => 'publish',
		)
	);
	$pub_url = get_permalink( $seo_en );
	echo 'seo_published_url=' . ( is_string( $pub_url ) ? $pub_url : '' ) . PHP_EOL;
	$robots = get_post_meta( $seo_en, 'rank_math_robots', true );
	echo 'seo_robots=' . ( is_array( $robots ) ? wp_json_encode( $robots ) : (string) $robots ) . PHP_EOL;
	wp_update_post(
		array(
			'ID'          => $seo_en,
			'post_status' => 'draft',
		)
	);
	echo 'seo_reverted=' . get_post_status( $seo_en ) . PHP_EOL;
}

// Baseline URLs
$home = home_url( '/' );
$p334 = get_permalink( 334 );
$terms = get_terms(
	array(
		'taxonomy'   => 'category',
		'hide_empty' => false,
		'number'     => 5,
	)
);
$cat_url = '';
if ( is_array( $terms ) ) {
	foreach ( $terms as $term ) {
		if ( function_exists( 'pll_get_term_language' ) && 'vi' !== pll_get_term_language( $term->term_id ) ) {
			continue;
		}
		$link = get_term_link( $term );
		if ( is_string( $link ) ) {
			$cat_url = $link;
			echo 'sample_category=' . $term->slug . PHP_EOL;
			break;
		}
	}
}
echo 'baseline_home=' . $home . PHP_EOL;
echo 'baseline_334=' . ( is_string( $p334 ) ? $p334 : '' ) . PHP_EOL;
echo 'baseline_cat=' . $cat_url . PHP_EOL;
echo 'front=' . (int) get_option( 'page_on_front' ) . PHP_EOL;
echo 'permalink=' . (string) get_option( 'permalink_structure' ) . PHP_EOL;

// Persist IDs for browser checks (do not delete acceptance fixtures yet).
update_option(
	'trans_m2_acceptance_ids',
	array(
		'block_vi' => $block_id,
		'block_en' => (int) $block_en,
		'page_a'   => $page_a,
		'page_a_en'=> (int) $a_en,
		'page_b'   => $page_b,
		'page_b_en'=> (int) $b_en,
		'seo_vi'   => $seo_id,
		'seo_en'   => (int) $seo_en,
	),
	false
);
echo "stored_option=trans_m2_acceptance_ids\n";
