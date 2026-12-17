<?php
/**
 * Live Agnes: dịch fixture mới với JSON mode (response_format.json_object).
 * Không FakeProvider. Không in API key.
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

$settings = \Trans\Settings::stored_values();
if ( ! \Trans\EndpointPolicy::uses_json_object_mode( $settings['base_url'], $settings['model'] ) ) {
	echo 'BLOCKER: settings không phải Agnes JSON mode đã xác minh. host='
		. \Trans\EndpointPolicy::host( $settings['base_url'] )
		. ' model=' . $settings['model'] . PHP_EOL;
	exit( 3 );
}

$block = \Trans\Credentials::sending_block();
if ( null !== $block ) {
	echo 'BLOCKER: sending_block=' . wp_json_encode( $block, JSON_UNESCAPED_UNICODE ) . PHP_EOL;
	exit( 3 );
}

remove_all_filters( 'trans_schedule_queue' );
add_filter( 'trans_schedule_queue', '__return_false' );

$payload_seen = array(
	'completions'       => 0,
	'json_object'       => false,
	'http_status_last'  => 0,
);

add_filter(
	'http_response',
	static function ( $response, $args, $url ) use ( &$payload_seen ) {
		if ( ! is_string( $url ) || ! str_contains( $url, '/chat/completions' ) ) {
			return $response;
		}
		++$payload_seen['completions'];
		$body = isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '';
		$decoded = json_decode( $body, true );
		if ( is_array( $decoded ) && 'json_object' === ( $decoded['response_format']['type'] ?? '' ) ) {
			$payload_seen['json_object'] = true;
		}
		if ( ! is_wp_error( $response ) ) {
			$payload_seen['http_status_last'] = (int) wp_remote_retrieve_response_code( $response );
		}
		return $response;
	},
	10,
	3
);

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );

$nonce   = 'json-mode-' . gmdate( 'YmdHis' );
$content = '<p>Kiểm tra JSON mode Agnes ' . $nonce . '.</p>'
	. '<p>Đăng ký tài khoản và nhận thưởng chào mừng.</p>';

$source = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'TRANS live json mode ' . $nonce,
		'post_name'    => 'trans-live-json-mode-' . sanitize_title( $nonce ),
		'post_content' => $content,
		'post_excerpt' => 'Tóm tắt JSON mode ' . $nonce,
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
echo 'enqueue=' . wp_json_encode(
	array(
		'ok'         => $queued['ok'] ?? null,
		'code'       => $queued['code'] ?? null,
		'job_id'     => $queued['job_id'] ?? null,
		'job_status' => $queued['job_status'] ?? null,
	),
	JSON_UNESCAPED_UNICODE
) . PHP_EOL;
if ( ( $queued['code'] ?? '' ) !== 'queued' ) {
	echo "FAIL enqueue\n";
	exit( 1 );
}

$job_id = (int) ( $queued['job_id'] ?? 0 );
$worked = \Trans\Worker::run_job( $job_id );
echo 'worker=' . wp_json_encode( $worked, JSON_UNESCAPED_UNICODE ) . PHP_EOL;

$job = \Trans\Jobs::job( $job_id );
echo 'job=' . wp_json_encode(
	array(
		'id'            => $job_id,
		'status'        => is_array( $job ) ? ( $job['status'] ?? null ) : null,
		'result_code'   => is_array( $job ) ? ( $job['result_code'] ?? null ) : null,
		'error_message' => is_array( $job ) ? ( $job['error_message'] ?? null ) : null,
		'attempts'      => is_array( $job ) ? ( $job['attempts'] ?? null ) : null,
	),
	JSON_UNESCAPED_UNICODE
) . PHP_EOL;

$en_id = function_exists( 'pll_get_post' ) ? (int) pll_get_post( $source, 'en' ) : 0;
$en    = $en_id > 0 ? get_post( $en_id ) : null;
echo 'source_id=' . $source . ' en_id=' . $en_id . PHP_EOL;

if ( ! $en instanceof WP_Post ) {
	echo "FAIL no EN draft\n";
	exit( 1 );
}

$usage = get_post_meta( $en_id, '_trans_usage', true );
$http  = is_array( $usage ) ? (int) ( $usage['http_requests'] ?? 0 ) : 0;
$pt    = is_array( $usage ) ? (int) ( $usage['prompt_tokens'] ?? 0 ) : 0;
$ct    = is_array( $usage ) ? (int) ( $usage['completion_tokens'] ?? 0 ) : 0;
$model = is_array( $usage ) ? (string) ( $usage['model'] ?? '' ) : '';

echo 'usage=' . wp_json_encode(
	array(
		'http_requests'     => $http,
		'prompt_tokens'     => $pt,
		'completion_tokens' => $ct,
		'model'             => $model,
		'cache_hits'        => is_array( $usage ) ? ( $usage['cache_hits'] ?? null ) : null,
	),
	JSON_UNESCAPED_UNICODE
) . PHP_EOL;

echo 'payload_seen=' . wp_json_encode( $payload_seen, JSON_UNESCAPED_UNICODE ) . PHP_EOL;

$content_en = (string) $en->post_content;
$structure  = str_contains( $content_en, '<p>' ) && str_contains( $content_en, '</p>' );
$job_ok     = is_array( $worked ) && \Trans\Jobs::COMPLETED === ( $worked['status'] ?? '' );

$ok = $job_ok
	&& 'draft' === $en->post_status
	&& $payload_seen['json_object']
	&& $payload_seen['completions'] > 0
	&& 200 === $payload_seen['http_status_last']
	&& $http > 0
	&& $structure
	&& ! str_contains( $content_en, 'Đăng ký tài khoản' );

echo 'en_title=' . $en->post_title . PHP_EOL;
echo 'structure=' . ( $structure ? 'ok' : 'FAIL' ) . PHP_EOL;
echo 'fixture_result=' . ( $ok ? 'PASS' : 'FAIL' ) . PHP_EOL;
echo 'keep_posts source=' . $source . ' en=' . $en_id . ' (draft — xoá tay nếu cần)' . PHP_EOL;
exit( $ok ? 0 : 1 );
