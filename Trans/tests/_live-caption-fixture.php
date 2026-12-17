<?php
/**
 * Fixture Agnes: dịch caption có apostrophe qua API thật (không FakeProvider).
 * Không đụng #568.
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

if ( defined( 'TRANS_USE_FAKE_PROVIDER' ) && TRANS_USE_FAKE_PROVIDER ) {
	echo "BLOCKER: TRANS_USE_FAKE_PROVIDER đang bật — không dùng làm bằng chứng live.\n";
	exit( 2 );
}
if ( getenv( 'TRANS_USE_FAKE_PROVIDER' ) === '1' || getenv( 'TRANS_USE_FAKE_PROVIDER' ) === 'true' ) {
	echo "BLOCKER: env FakeProvider — dừng.\n";
	exit( 2 );
}

$block = \Trans\Credentials::sending_block();
if ( null !== $block ) {
	echo 'BLOCKER: sending_block=' . wp_json_encode( $block, JSON_UNESCAPED_UNICODE ) . PHP_EOL;
	exit( 3 );
}

remove_all_filters( 'trans_schedule_queue' );
add_filter( 'trans_schedule_queue', '__return_false' );

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );

$nonce   = 'cap-apos-' . gmdate( 'YmdHis' );
$content = '[caption id="attachment_1" align="aligncenter" width="100" caption=\'Đừng bỏ qua\']'
	. '<img src="https://example.com/live-caption.jpg" alt="x" width="100" height="50" />'
	. '[/caption]'
	. '<p>Đoạn kiểm tra caption apostrophe ' . $nonce . '</p>';

$source = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'TRANS live caption ' . $nonce,
		'post_name'    => 'trans-live-caption-' . sanitize_title( $nonce ),
		'post_content' => $content,
		'post_excerpt' => 'Tóm tắt ' . $nonce,
		'post_author'  => get_current_user_id(),
	),
	true
);
if ( $source <= 0 ) {
	echo "FAIL create source\n";
	exit( 1 );
}
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $source, 'vi' );
}

$queued = \Trans\Enqueue::attempt( $source, get_current_user_id() );
echo 'enqueue=' . wp_json_encode( $queued, JSON_UNESCAPED_UNICODE ) . PHP_EOL;
if ( ( $queued['code'] ?? '' ) !== 'queued' ) {
	echo "FAIL enqueue\n";
	exit( 1 );
}

$job_id = (int) ( $queued['job_id'] ?? 0 );
$worked = \Trans\Worker::run_job( $job_id );
echo 'worker=' . wp_json_encode( $worked, JSON_UNESCAPED_UNICODE ) . PHP_EOL;

$en_id = function_exists( 'pll_get_post' ) ? (int) pll_get_post( $source, 'en' ) : 0;
$en    = $en_id > 0 ? get_post( $en_id ) : null;
echo 'source_id=' . $source . ' en_id=' . $en_id . PHP_EOL;

if ( ! $en instanceof WP_Post ) {
	echo "FAIL no EN draft\n";
	exit( 1 );
}

$usage = get_post_meta( $en_id, '_trans_usage', true );
echo 'usage=' . wp_json_encode( $usage, JSON_UNESCAPED_UNICODE ) . PHP_EOL;
$http = is_array( $usage ) ? (int) ( $usage['http_requests'] ?? 0 ) : 0;
echo 'http_requests=' . $http . PHP_EOL;
if ( $http < 1 ) {
	echo "FAIL: không có HTTP thật (http_requests=0) — không đủ bằng chứng live.\n";
	exit( 1 );
}

$content_en = (string) $en->post_content;
echo 'content_en=' . $content_en . PHP_EOL;

$ok_structure = str_contains( $content_en, '[caption' )
	&& str_contains( $content_en, '[/caption]' )
	&& str_contains( $content_en, 'example.com/live-caption.jpg' );
echo 'structure=' . ( $ok_structure ? 'ok' : 'FAIL' ) . PHP_EOL;

$render = do_shortcode( $content_en );
$plain  = html_entity_decode( wp_strip_all_tags( $render ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
echo 'render_img=' . ( str_contains( $render, '<img' ) ? 'ok' : 'FAIL' ) . PHP_EOL;
echo 'render_plain=' . $plain . PHP_EOL;

// Parse caption attr if present.
$attr_ok = true;
if ( preg_match( '/\[caption([^\]]*)\]/s', $content_en, $m ) ) {
	$atts = shortcode_parse_atts( $m[1] );
	if ( is_array( $atts ) && isset( $atts['caption'] ) ) {
		$cap = html_entity_decode( (string) $atts['caption'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		echo 'parsed_caption=' . $cap . PHP_EOL;
		// Must not be broken mid-word by quote.
		$attr_ok = '' !== trim( $cap ) && ! str_contains( $m[1], "caption='Don" );
	}
}
echo 'attr_safe=' . ( $attr_ok ? 'ok' : 'FAIL' ) . PHP_EOL;

$pass = $ok_structure && str_contains( $render, '<img' ) && $attr_ok && $http >= 1;
echo 'fixture_result=' . ( $pass ? 'PASS' : 'FAIL' ) . PHP_EOL;
echo 'keep_posts source=' . $source . ' en=' . $en_id . ' (draft — xoá tay nếu cần)' . PHP_EOL;
exit( $pass ? 0 : 1 );
