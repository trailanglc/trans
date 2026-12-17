<?php
/**
 * Tạo nháp Anh cho trang chủ 97 bằng FakeProvider (cấu trúc Flatsome).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

if ( ! defined( 'TRANS_USE_FAKE_PROVIDER' ) ) {
	define( 'TRANS_USE_FAKE_PROVIDER', true );
}

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$map      = \Trans\Languages::resolve();
$existing = $map->translation( 97, 'en' );
if ( null === $existing ) {
	$result = \Trans\Enqueue::attempt( 97, get_current_user_id() );
	echo 'enqueue=' . $result['code'] . ' job=' . $result['job_id'] . PHP_EOL;
	echo 'worker=' . wp_json_encode( \Trans\Worker::run( 5 ) ) . PHP_EOL;
	$existing = $map->translation( 97, 'en' );
} else {
	echo "home_en_already={$existing}\n";
}

echo 'home_en=' . (int) $existing . PHP_EOL;
if ( $existing ) {
	$post = get_post( $existing );
	echo 'status=' . $post->post_status . PHP_EOL;
	echo 'lang=' . (string) pll_get_post_language( $existing ) . PHP_EOL;
	echo 'has_title_sc=' . ( str_contains( (string) $post->post_content, '[title' ) ? 'yes' : 'no' ) . PHP_EOL;
	echo 'has_EN=' . ( str_contains( (string) $post->post_content, 'EN:' ) ? 'yes' : 'no' ) . PHP_EOL;
	echo 'keeps_ux_image=' . ( str_contains( (string) $post->post_content, '[ux_image id="200"' ) ? 'yes' : 'no' ) . PHP_EOL;
	echo 'title=' . $post->post_title . PHP_EOL;
}
echo 'footer_en=' . (int) $map->translation( 10, 'en' ) . PHP_EOL;
echo 'front=' . (int) get_option( 'page_on_front' ) . PHP_EOL;
echo 'vi_home_lang=' . (string) pll_get_post_language( 97 ) . PHP_EOL;
