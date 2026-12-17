<?php
/**
 * Tạo nháp Anh cho fixture Flatsome (không đụng page_on_front / ID 97).
 *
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

add_filter( 'trans_schedule_queue', '__return_false' );

$nonce   = 'home-draft-' . gmdate( 'His' ) . '-' . wp_generate_password( 4, false );
$content = '[section bg_color="#0a2a4a"][row][col span="12"]'
	. '[ux_image id="200" width="100%"]'
	. '[title style="center" text="Banner chào 58WIN"]'
	. '<h2>Hướng dẫn xả kèo</h2><p>Nội dung <strong>xả kèo</strong> trên fixture.</p>'
	. '[/col][/row][/section]';

$source_id = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'TRANS_M2_HOME_FIXTURE ' . $nonce,
		'post_name'    => 'trans-m2-home-fixture-' . sanitize_title( $nonce ),
		'post_content' => $content,
	),
	true
);
if ( $source_id <= 0 ) {
	echo "FAIL create_fixture\n";
	exit( 1 );
}
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $source_id, 'vi' );
}

$map    = \Trans\Languages::resolve();
$result = \Trans\Enqueue::attempt( $source_id, get_current_user_id() );
echo 'enqueue=' . $result['code'] . ' job=' . $result['job_id'] . PHP_EOL;
echo 'worker=' . wp_json_encode( \Trans\Worker::run( 5 ) ) . PHP_EOL;
$existing = $map->translation( $source_id, 'en' );

echo 'fixture_source=' . $source_id . PHP_EOL;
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
echo 'front=' . (int) get_option( 'page_on_front' ) . PHP_EOL;
