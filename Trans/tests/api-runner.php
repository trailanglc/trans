<?php
/**
 * Mock HTTP cho provider thật. Không đụng bài 334, 578, 579.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/_fixture-baseline.php';
$GLOBALS['trans_api_baseline'] = trans_test_site_baseline();

$GLOBALS['trans_api_failures'] = 0;
$GLOBALS['trans_api_calls']    = array();
$GLOBALS['trans_api_posts']    = array();
$GLOBALS['trans_api_settings'] = get_option( \Trans\Settings::OPTION, null );
$GLOBALS['trans_api_key']      = get_option( \Trans\Credentials::OPTION, null );
$GLOBALS['trans_api_check']    = get_option( \Trans\Settings::CONNECTION, null );

function trans_api_assert( $condition, string $name ): void {
	if ( $condition ) {
		echo "ok {$name}\n";
		return;
	}
	++$GLOBALS['trans_api_failures'];
	echo "FAIL {$name}\n";
}

function trans_api_cleanup(): void {
	global $wpdb;

	if ( class_exists( '\Trans\SegmentCache' ) ) {
		\Trans\SegmentCache::purge_written();
	}
	remove_all_filters( 'pre_http_request' );
	remove_all_filters( 'trans_host_addresses' );
	remove_all_filters( 'trans_rate_limit_enabled' );
	remove_all_filters( 'trans_http_retry_sleep' );
	remove_all_filters( 'wp_die_handler' );

	$like = '%' . $wpdb->esc_like( 'TRANS_API_FIXTURE' ) . '%';
	$ids  = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s OR post_content LIKE %s",
			$like,
			$like
		)
	);
	foreach ( $GLOBALS['trans_api_posts'] as $post_id ) {
		$ids[] = (int) $post_id;
		$children = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
				'_trans_source_id',
				(string) $post_id
			)
		);
		foreach ( $children as $child ) {
			$ids[] = (int) $child;
		}
	}
	foreach ( array_unique( array_map( 'intval', $ids ) ) as $post_id ) {
		if ( isset( $GLOBALS['trans_api_baseline']['posts'][$post_id] ) ) {
			continue;
		}
		\Trans\Jobs::delete_for_source( $post_id );
		wp_delete_post( $post_id, true );
	}

	if ( null === $GLOBALS['trans_api_settings'] ) {
		delete_option( \Trans\Settings::OPTION );
	} else {
		update_option( \Trans\Settings::OPTION, $GLOBALS['trans_api_settings'], false );
	}
	if ( null === $GLOBALS['trans_api_key'] ) {
		delete_option( \Trans\Credentials::OPTION );
	} else {
		update_option( \Trans\Credentials::OPTION, $GLOBALS['trans_api_key'], false );
	}
	delete_transient( 'trans_models_' . get_current_user_id() );
	delete_transient( 'trans_models_1' );
	if ( null === $GLOBALS['trans_api_check'] ) {
		delete_option( \Trans\Settings::CONNECTION );
	} else {
		update_option( \Trans\Settings::CONNECTION, $GLOBALS['trans_api_check'], false );
	}
}

register_shutdown_function( 'trans_api_cleanup' );

add_filter(
	'trans_host_addresses',
	static function ( $addresses, $host ) {
		if ( in_array( $host, array( 'api.example.test', 'other.example.test', 'gateway.example.test', 'apihub.agnes-ai.com' ), true ) ) {
			return array( '1.1.1.1' );
		}
		return $addresses;
	},
	10,
	2
);
add_filter( 'trans_rate_limit_enabled', '__return_false' );
add_filter( 'trans_http_retry_sleep', static function () {
	return 0;
} );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if (
			! is_string( $url )
			|| (
				! str_contains( $url, '://api.example.test/' )
				&& ! str_contains( $url, '://gateway.example.test/' )
				&& ! str_contains( $url, '://apihub.agnes-ai.com/' )
			)
		) {
			return $pre;
		}
		$body    = isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '';
		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		$auth    = '';
		foreach ( $headers as $header_name => $header_value ) {
			if ( is_string( $header_name ) && is_string( $header_value ) && 0 === strcasecmp( $header_name, 'Authorization' ) ) {
				$auth = $header_value;
			}
		}
		$GLOBALS['trans_api_calls'][] = array(
			'url'         => $url,
			'body'        => $body,
			'method'      => isset( $args['method'] ) && is_string( $args['method'] ) ? strtoupper( $args['method'] ) : '',
			'redirection' => isset( $args['redirection'] ) ? (int) $args['redirection'] : -1,
			'has_bearer'  => str_starts_with( $auth, 'Bearer ' ) && strlen( $auth ) > 7,
		);
		$responder = $GLOBALS['trans_api_responder'] ?? null;
		if ( ! is_callable( $responder ) ) {
			return new WP_Error( 'http_request_failed', 'no responder' );
		}
		return $responder( $body );
	},
	10,
	3
);

function trans_api_chat( int $status, array $body, array $headers = array() ): array {
	return array(
		'headers'  => $headers,
		'body'     => (string) wp_json_encode( $body ),
		'response' => array(
			'code'    => $status,
			'message' => 'test',
		),
	);
}

function trans_api_completion( string $content, int $prompt = 3, int $completion = 2 ): array {
	return trans_api_chat(
		200,
		array(
			'choices' => array(
				array(
					'message' => array(
						'role'    => 'assistant',
						'content' => $content,
					),
				),
			),
			'usage'   => array(
				'prompt_tokens'     => $prompt,
				'completion_tokens' => $completion,
			),
		)
	);
}

function trans_api_translate_body( string $body ): array {
	$decoded = json_decode( $body, true );
	$user    = '';
	if ( is_array( $decoded ) ) {
		foreach ( $decoded['messages'] as $message ) {
			if ( 'user' === ( $message['role'] ?? '' ) ) {
				$user = (string) $message['content'];
			}
		}
	}
	$payload = json_decode( $user, true );
	$out     = array();
	if ( is_array( $payload ) && isset( $payload['segments'] ) && is_array( $payload['segments'] ) ) {
		foreach ( $payload['segments'] as $segment ) {
			$out[] = array(
				'id'   => $segment['id'],
				'text' => 'EN ' . $segment['text'],
			);
		}
	}
	return trans_api_completion( (string) wp_json_encode( array( 'segments' => $out ) ), 11, 7 );
}

$loop = \Trans\EndpointPolicy::assess( 'http://127.0.0.1:1234/v1' );
trans_api_assert( ! $loop['ok'], 'chặn loopback http cũ' );
$private = \Trans\EndpointPolicy::assess( 'https://10.0.0.8/v1' );
trans_api_assert( ! $private['ok'], 'chặn địa chỉ mạng nội bộ' );
$link = \Trans\EndpointPolicy::assess( 'https://169.254.169.254/v1' );
trans_api_assert( ! $link['ok'], 'chặn link-local' );
$plain = \Trans\EndpointPolicy::assess( 'http://api.example.test/v1' );
trans_api_assert( ! $plain['ok'], 'chặn HTTP khi không có allowlist' );
$public = \Trans\EndpointPolicy::assess( 'https://api.example.test/v1' );
trans_api_assert( $public['ok'], 'cho phép HTTPS công khai' );

update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://api.example.test/v1',
		'model'          => 'fixture-model',
		'confirmed_host' => 'api.example.test',
	),
	false
);
\Trans\Credentials::save( 'trans-test-key' );
$dns_calls = 0;
$dns_probe = static function () use ( &$dns_calls ) {
	++$dns_calls;
	return array( '10.0.0.8' );
};
add_filter( 'trans_host_addresses', $dns_probe, PHP_INT_MAX );
trans_api_assert( null === \Trans\Credentials::configuration_block() && 0 === $dns_calls, 'kiểm tra cấu hình không gọi DNS' );
$dns_block = \Trans\Credentials::sending_block();
remove_filter( 'trans_host_addresses', $dns_probe, PHP_INT_MAX );
trans_api_assert( 1 === $dns_calls && 'provider_blocked' === ( $dns_block['code'] ?? '' ), 'kiểm tra trước khi gửi vẫn chặn DNS nội bộ' );
$stored_key = get_option( \Trans\Credentials::OPTION, null );
$stored_blob = is_array( $stored_key ) ? (string) wp_json_encode( $stored_key ) : '';
trans_api_assert( is_array( $stored_key ) && isset( $stored_key['cipher'] ) && ! isset( $stored_key['secret'] ) && ! str_contains( $stored_blob, 'trans-test-key' ), 'key trong database là bản mã' );
update_option(
	\Trans\Credentials::OPTION,
	array(
		'secret'     => 'trans-test-key',
		'generation' => 4,
	),
	false
);
\Trans\Credentials::protect_stored();
$protected = get_option( \Trans\Credentials::OPTION, null );
$protected_blob = is_array( $protected ) ? (string) wp_json_encode( $protected ) : '';
trans_api_assert( is_array( $protected ) && isset( $protected['cipher'] ) && ! isset( $protected['secret'] ) && ! str_contains( $protected_blob, 'trans-test-key' ) && 4 === (int) $protected['generation'] && \Trans\Credentials::has_saved_key(), 'key plaintext cũ được mã hoá và giữ generation' );
$blank = \Trans\Settings::sanitize(
	array(
		'base_url' => 'https://api.example.test/v1',
		'model'    => 'fixture-model',
		'api_key'  => '',
	)
);
trans_api_assert( \Trans\Credentials::has_saved_key() && 'fixture-model' === $blank['model'], 'ô key trống thì giữ key và model' );

$changed = \Trans\Settings::sanitize(
	array(
		'base_url' => 'https://other.example.test/v1',
		'model'    => 'fixture-model',
		'api_key'  => '',
	)
);
trans_api_assert( '' === $changed['confirmed_host'] && \Trans\Credentials::has_saved_key(), 'đổi host không xác nhận thì chưa được gửi' );
update_option( \Trans\Settings::OPTION, $changed, false );
$blocked = \Trans\ChatClient::probe();
trans_api_assert( ! $blocked['ok'] && 'provider_blocked' === $blocked['code'] && array() === $GLOBALS['trans_api_calls'], 'host chưa xác nhận không phát request' );

// Pending: chỉ tick xác nhận (không nhập lại key) — một lần lưu là đủ.
$confirmed_box = \Trans\Settings::sanitize(
	array(
		'base_url'     => 'https://other.example.test/v1',
		'model'        => 'fixture-model',
		'api_key'      => '',
		'confirm_host' => '1',
	)
);
update_option( \Trans\Settings::OPTION, $confirmed_box, false );
trans_api_assert( 'other.example.test' === $confirmed_box['confirmed_host'], 'tick xác nhận khi pending thì xác nhận host' );

$confirmed = \Trans\Settings::sanitize(
	array(
		'base_url'     => 'https://api.example.test/v1',
		'model'        => 'fixture-model',
		'api_key'      => 'trans-test-key-next',
		'confirm_host' => '1',
	)
);
update_option( \Trans\Settings::OPTION, $confirmed, false );
trans_api_assert( 'api.example.test' === $confirmed['confirmed_host'], 'nhập lại key thì xác nhận host' );

// Mô phỏng options.php gọi sanitize lần 2 với output lần 1 (không còn api_key).
update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://old.example.test/v1',
		'model'          => 'fixture-model',
		'confirmed_host' => 'old.example.test',
	),
	false
);
$pass1 = \Trans\Settings::sanitize(
	array(
		'base_url' => 'https://api.example.test/v1',
		'model'    => 'fixture-model',
		'api_key'  => 'trans-test-key-double',
	)
);
trans_api_assert( 'api.example.test' === $pass1['confirmed_host'], 'sanitize lần 1 xác nhận host khi có key' );
$pass2 = \Trans\Settings::sanitize( $pass1 );
trans_api_assert( 'api.example.test' === $pass2['confirmed_host'], 'sanitize lần 2 không xóa confirmed_host' );
update_option( \Trans\Settings::OPTION, $pass2, false );

$subscriber = wp_insert_user(
	array(
		'user_login' => 'trans_api_subscriber',
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => 'trans-api-subscriber@example.com',
		'role'       => 'subscriber',
	)
);
if ( is_wp_error( $subscriber ) ) {
	$existing   = get_user_by( 'login', 'trans_api_subscriber' );
	$subscriber = $existing instanceof WP_User ? (int) $existing->ID : 0;
}
wp_set_current_user( (int) $subscriber );
$denied = false;
add_filter(
	'wp_die_handler',
	static function () {
		return static function () {
			throw new RuntimeException( 'denied' );
		};
	}
);
try {
	\Trans\Settings::check_connection();
} catch ( RuntimeException $exception ) {
	$denied = 'denied' === $exception->getMessage();
}
trans_api_assert( $denied && ! current_user_can( 'manage_options' ), 'subscriber không được kiểm tra kết nối' );
wp_set_current_user( 1 );
trans_api_assert( false === wp_verify_nonce( 'khong-dung', 'trans_check_connection' ), 'nonce kiểm tra kết nối sai bị từ chối' );
trans_api_assert( false !== wp_verify_nonce( wp_create_nonce( 'trans_delete_api_key' ), 'trans_delete_api_key' ), 'nonce xóa key hợp lệ' );

$GLOBALS['trans_api_calls']     = array();
$GLOBALS['trans_api_responder'] = static function ( string $body ): array {
	unset( $body );
	return trans_api_completion( 'Hello.' );
};
$probe = \Trans\ChatClient::probe();
$probe_body = $GLOBALS['trans_api_calls'][0]['body'] ?? '';
$probe_json = json_decode( $probe_body, true );
$probe_user = '';
if ( is_array( $probe_json ) && isset( $probe_json['messages'] ) && is_array( $probe_json['messages'] ) ) {
	foreach ( $probe_json['messages'] as $message ) {
		if ( is_array( $message ) && 'user' === ( $message['role'] ?? '' ) ) {
			$probe_user = (string) ( $message['content'] ?? '' );
		}
	}
}
trans_api_assert( $probe['ok'] && \Trans\ChatClient::SAMPLE === $probe_user && ! str_contains( $probe_body, 'TRANS_API_FIXTURE' ), 'kiểm tra kết nối chỉ gửi câu mẫu' );
trans_api_assert( str_ends_with( (string) $GLOBALS['trans_api_calls'][0]['url'], '/chat/completions' ), 'kiểm tra dùng endpoint chat completions' );

$html = '<h2 id="muc-1">Mục lục</h2><p>Xin chào <strong>bạn</strong> <a href="https://example.com/path?q=1">Xem</a></p><img src="https://example.com/a.jpg" alt="ảnh" class="x" />[caption id="1" align="aligncenter" width="100"]<img src="https://example.com/a.jpg" alt="ảnh" class="x" /> Giữ nguyên[/caption]<script>alert(1)</script>';
$source = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'TRANS_API_FIXTURE nguồn',
		'post_excerpt' => 'Tóm tắt Việt',
		'post_content' => $html,
		'post_author'  => 1,
	),
	true
);
$source = (int) $source;
$GLOBALS['trans_api_posts'][] = $source;
pll_set_post_language( $source, 'vi' );
$sentinel = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'TRANS_API_FIXTURE sentinel',
		'post_content' => 'KEEP',
		'post_author'  => 1,
	),
	true
);
$GLOBALS['trans_api_posts'][] = (int) $sentinel;

$GLOBALS['trans_api_calls']     = array();
$GLOBALS['trans_api_responder'] = static function ( string $body ): array {
	return trans_api_translate_body( $body );
};
add_filter( 'trans_schedule_queue', '__return_false' );
$queued = \Trans\Enqueue::attempt( $source, 1 );
$worked = \Trans\Worker::run( 1 );
$draft  = (int) pll_get_post( $source, 'en' );
$post   = get_post( $draft );
if ( $draft > 0 ) {
	$GLOBALS['trans_api_posts'][] = $draft;
}
trans_api_assert( 'queued' === $queued['code'] && isset( $worked[0]['code'] ) && 'draft_created' === $worked[0]['code'], 'worker ghi nháp khi API thành công' );
trans_api_assert( $post instanceof WP_Post && 'draft' === $post->post_status && 'en' === pll_get_post_language( $draft, 'slug' ) && (int) pll_get_post( $draft, 'vi' ) === $source, 'nháp en liên kết hai chiều' );
trans_api_assert( $post instanceof WP_Post && str_contains( (string) $post->post_content, 'id="muc-1"' ) && str_contains( (string) $post->post_content, 'href="https://example.com/path?q=1"' ), 'giữ anchor và link' );
trans_api_assert( $post instanceof WP_Post && str_contains( (string) $post->post_content, '<img src="https://example.com/a.jpg" alt="' ) && str_contains( (string) $post->post_content, '" class="x" />' ) && ! str_contains( (string) $post->post_content, 'alt="ảnh"' ), 'dịch alt ảnh, giữ src/class' );
trans_api_assert(
	$post instanceof WP_Post
	&& str_contains( (string) $post->post_content, '[caption id="1" align="aligncenter" width="100"]' )
	&& str_contains( (string) $post->post_content, '[/caption]' )
	&& str_contains( (string) $post->post_content, '<script>alert(1)</script>' ),
	'giữ cấu trúc caption và script'
);
$request_blob = implode( "\n", array_map( static function ( $call ) {
	return $call['body'];
}, $GLOBALS['trans_api_calls'] ) );
trans_api_assert( ! str_contains( $request_blob, 'example.com/a.jpg' ) && ! str_contains( $request_blob, 'alert(1)' ), 'request không gửi URL ảnh hay script' );
$payload_has_caption = false;
foreach ( $GLOBALS['trans_api_calls'] as $call ) {
	$decoded = json_decode( (string) ( $call['body'] ?? '' ), true );
	if ( ! is_array( $decoded ) || ! isset( $decoded['messages'] ) || ! is_array( $decoded['messages'] ) ) {
		continue;
	}
	foreach ( $decoded['messages'] as $message ) {
		if ( ! is_array( $message ) || 'user' !== ( $message['role'] ?? '' ) ) {
			continue;
		}
		$user = (string) ( $message['content'] ?? '' );
		if ( str_contains( $user, 'Giữ nguyên' ) || str_contains( $user, 'Gi\u1eef nguy\u00ean' ) ) {
			$payload_has_caption = true;
			break 2;
		}
		$inner = json_decode( $user, true );
		if ( ! is_array( $inner ) || ! isset( $inner['segments'] ) || ! is_array( $inner['segments'] ) ) {
			continue;
		}
		foreach ( $inner['segments'] as $segment ) {
			if ( is_array( $segment ) && str_contains( (string) ( $segment['text'] ?? '' ), 'Giữ nguyên' ) ) {
				$payload_has_caption = true;
				break 3;
			}
		}
	}
}
trans_api_assert( $payload_has_caption, 'payload API có chữ caption' );
trans_api_assert(
	$post instanceof WP_Post
	&& 1 === preg_match(
		'/\[caption id="1" align="aligncenter" width="100"\]<img src="https:\/\/example\.com\/a\.jpg" alt="EN ảnh" class="x" \/>\s*EN\s+Giữ nguyên\[\/caption\]/u',
		(string) $post->post_content
	),
	'caption giữ img/attrs, dịch alt và ghép chữ'
);
$usage = get_post_meta( $draft, '_trans_usage', true );
trans_api_assert( is_array( $usage ) && 11 === (int) $usage['prompt_tokens'] && 'fixture-model' === $usage['model'], 'ghi model và token không kèm key' );
trans_api_assert( function_exists( 'use_block_editor_for_post' ) && false === use_block_editor_for_post( $draft ), 'bản Anh dùng Classic Editor' );
$again = \Trans\Enqueue::attempt( $source, 1 );
trans_api_assert( 'linked' === $again['code'] && $again['target_post_id'] === $draft, 'bấm lại trả cùng bản nháp' );

/** Fetch actual frontend HTML without an authenticated cookie or external redirects. */
function trans_api_guest_get( string $url ): array {
	$home = (string) home_url( '/' );
	$origin = static function ( string $value ): string {
		$parts = wp_parse_url( $value );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) { return ''; }
		$scheme = strtolower( $parts['scheme'] );
		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
	};
	$site_origin = $origin( $home );
	for ( $hop = 0; $hop < 5; $hop++ ) {
		if ( '' === $site_origin || $origin( $url ) !== $site_origin ) {
			return array( 'status' => 0, 'body' => '', 'url' => $url, 'error' => 'unexpected redirect origin' );
		}
		// Legacy local Docker site: map only its known published host to the
		// internal service. The isolated Phase 6 site resolves its own hostname.
		$request_url = $url;
		$headers = array( 'Cache-Control' => 'no-cache' );
		if ( 'http://localhost:8080' === $site_origin ) {
			$request_url = preg_replace( '#^http://localhost:8080(?=/|$)#', 'http://wordpress', $url );
			$headers['Host'] = 'localhost:8080';
		}
		$response = wp_remote_get( $request_url, array( 'timeout' => 20, 'redirection' => 0, 'cookies' => array(), 'headers' => $headers ) );
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 0, 'body' => '', 'url' => $url, 'error' => $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 300 || $status >= 400 ) {
			return array( 'status' => $status, 'body' => (string) wp_remote_retrieve_body( $response ), 'url' => $url, 'error' => '' );
		}
		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( ! is_string( $location ) || '' === $location ) { break; }
		$url = WP_Http::make_absolute_url( $location, $url );
		if ( 'http://localhost:8080' === $site_origin ) { $url = preg_replace( '#^http://wordpress(?=/|$)#', 'http://localhost:8080', $url ); }
	}
	return array( 'status' => 0, 'body' => '', 'url' => $url, 'error' => 'redirect did not reach a final response' );
}

// Positive control uses a separate public English fixture, leaving both the
// original source and translated target as drafts. A missing or broken EN
// frontend must not count as successful draft protection.
$public_marker = 'TRANS_API_FIXTURE_PUBLIC_' . wp_generate_password( 12, false, false );
$public_id = wp_insert_post( array(
	'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'TRANS_API_FIXTURE guest control',
	'post_content' => '<p>' . $public_marker . '</p>', 'post_author' => 1,
), true );
trans_api_assert( ! is_wp_error( $public_id ) && (int) $public_id > 0, 'tạo bài EN công khai làm đối chứng HTTP' );
if ( ! is_wp_error( $public_id ) && (int) $public_id > 0 ) {
	$public_id = (int) $public_id;
	$GLOBALS['trans_api_posts'][] = $public_id;
	pll_set_post_language( $public_id, 'en' );
	$public_guest = trans_api_guest_get( add_query_arg( 'p', $public_id, pll_home_url( 'en' ) ) );
	echo 'public_guest_status=' . $public_guest['status'] . PHP_EOL;
	echo 'public_guest_final=' . $public_guest['url'] . PHP_EOL;
	if ( '' !== $public_guest['error'] ) { echo 'public_guest_error=' . $public_guest['error'] . PHP_EOL; }
	trans_api_assert( 200 === $public_guest['status'] && str_contains( $public_guest['body'], $public_marker ), 'khách đọc được bài EN xuất bản qua HTTP thật' );
	wp_delete_post( $public_id, true );
}

$draft_url = (string) get_permalink( $draft );
$logged_out = trans_api_guest_get( $draft_url );
echo 'draft_logged_out_status=' . $logged_out['status'] . PHP_EOL;
echo 'draft_logged_out_final=' . $logged_out['url'] . PHP_EOL;
if ( '' !== $logged_out['error'] ) { echo 'draft_logged_out_error=' . $logged_out['error'] . PHP_EOL; }
$homes = array( untrailingslashit( home_url( '/' ) ) );
if ( function_exists( 'pll_home_url' ) ) { $homes[] = untrailingslashit( pll_home_url( 'en' ) ); }
$hidden = in_array( $logged_out['status'], array( 401, 403, 404 ), true )
	|| ( 200 === $logged_out['status'] && $draft_url !== $logged_out['url'] && in_array( untrailingslashit( $logged_out['url'] ), $homes, true ) );
trans_api_assert( '' === $logged_out['error'] && $hidden && ! str_contains( $logged_out['body'], 'EN Xin chào' ), 'URL nháp khi đăng xuất không lộ nội dung bản dịch' );

function trans_api_fail_case( string $name, string $code, callable $responder, string $content = '' ): void {
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare(
			'UPDATE ' . \Trans\Schema::jobs_table()
			. ' SET status = %s, result_code = %s, error_message = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
			. ' WHERE status IN (%s, %s, %s)',
			\Trans\Jobs::FAILED,
			'test_runner_reset',
			'reset',
			\Trans\Jobs::now(),
			\Trans\Jobs::PENDING,
			\Trans\Jobs::RETRY,
			\Trans\Jobs::RUNNING
		)
	);
	// Mỗi case lỗi: cố định provider mock + xóa cache để không dính kết quả case trước.
	update_option(
		\Trans\Settings::OPTION,
		array(
			'base_url'       => 'https://api.example.test/v1',
			'model'          => 'fixture-model',
			'confirmed_host' => 'api.example.test',
		),
		false
	);
	\Trans\SegmentCache::purge_written();
	$source = wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => 'TRANS_API_FIXTURE ' . $name,
			'post_content' => '' !== $content ? $content : '<p>Đoạn ' . $name . '</p>',
			'post_author'  => 1,
		),
		true
	);
	$source = (int) $source;
	$GLOBALS['trans_api_posts'][] = $source;
	pll_set_post_language( $source, 'vi' );
	$before = (string) get_post( (int) $GLOBALS['trans_api_posts'][1] )->post_content;
	$GLOBALS['trans_api_calls']     = array();
	$GLOBALS['trans_api_responder'] = $responder;
	$queued = \Trans\Enqueue::attempt( $source, 1 );
	$job_id = (int) ( $queued['job_id'] ?? 0 );
	$done   = $job_id > 0 ? \Trans\Worker::run_job( $job_id ) : null;
	$job    = \Trans\Jobs::latest_for_source( $source );
	trans_api_assert(
		is_array( $done )
		&& $code === (string) ( $done['code'] ?? '' )
		&& is_array( $job )
		&& ( 'rate_limit' === $code ? \Trans\Jobs::RETRY : \Trans\Jobs::FAILED ) === $job['status'],
		$name
	);
	if ( 'rate_limit' === $code ) {
		trans_api_assert( 1 === (int) $job['auto_retries'] && $job['available_at'] > \Trans\Jobs::now(), '429 chờ backoff, không chạy ngay' );
		for ( $i = 0; $i < \Trans\Jobs::MAX_AUTO_RETRIES; ++$i ) {
			$wpdb->update( \Trans\Schema::jobs_table(), array( 'available_at' => '2000-01-01 00:00:00' ), array( 'id' => $job_id ) );
			\Trans\Worker::run_job( $job_id );
		}
		$job = \Trans\Jobs::job( $job_id );
		trans_api_assert( \Trans\Jobs::FAILED === $job['status'] && (int) $job['auto_retries'] === \Trans\Jobs::MAX_AUTO_RETRIES, '429 dừng sau khi hết giới hạn retry' );
	}
	trans_api_assert( 0 === (int) pll_get_post( $source, 'en' ), $name . ' không tạo nháp' );
	trans_api_assert( $before === (string) get_post( (int) $GLOBALS['trans_api_posts'][1] )->post_content, $name . ' giữ dữ liệu đích hiện có' );
	trans_api_assert( ! str_contains( (string) ( $job['error_message'] ?? '' ), 'trans-test-key' ), $name . ' không đưa key vào lỗi' );
}

trans_api_fail_case(
	'401',
	'auth',
	static function (): array {
		return trans_api_chat( 401, array( 'error' => array( 'message' => 'invalid api key' ) ) );
	}
);
trans_api_assert( 1 === count( $GLOBALS['trans_api_calls'] ), '401 không retry' );
trans_api_fail_case(
	'403',
	'auth',
	static function (): array {
		return trans_api_chat( 403, array( 'error' => array( 'message' => 'forbidden' ) ) );
	}
);
$GLOBALS['trans_api_rate'] = 0;
trans_api_fail_case(
	'429',
	'rate_limit',
	static function (): array {
		++$GLOBALS['trans_api_rate'];
		return trans_api_chat( 429, array( 'error' => array( 'message' => 'slow down' ) ), array( 'retry-after' => '1' ) );
	}
);
trans_api_assert( 3 * ( 1 + \Trans\Jobs::MAX_AUTO_RETRIES ) === $GLOBALS['trans_api_rate'], '429 HTTP và job retry hữu hạn' );
trans_api_fail_case(
	'timeout',
	'timeout',
	static function (): WP_Error {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}
);
trans_api_fail_case(
	'500',
	'server',
	static function (): array {
		return trans_api_chat( 500, array( 'error' => array( 'message' => 'boom' ) ) );
	}
);
trans_api_fail_case(
	'json',
	'invalid_json',
	static function (): array {
		return array(
			'headers'  => array(),
			'body'     => '{',
			'response' => array(
				'code'    => 200,
				'message' => 'ok',
			),
		);
	}
);
trans_api_fail_case(
	'missing',
	'missing_segment',
	static function (): array {
		return trans_api_completion( '{"segments":[]}' );
	}
);
trans_api_fail_case(
	'placeholder',
	'placeholder_changed',
	static function ( string $body ): array {
		$decoded = json_decode( $body, true );
		$user    = '';
		if ( is_array( $decoded ) && isset( $decoded['messages'] ) && is_array( $decoded['messages'] ) ) {
			foreach ( $decoded['messages'] as $message ) {
				if ( is_array( $message ) && 'user' === ( $message['role'] ?? '' ) ) {
					$user = (string) $message['content'];
				}
			}
		}
		$payload = json_decode( $user, true );
		$out     = array();
		if ( is_array( $payload ) && isset( $payload['segments'] ) && is_array( $payload['segments'] ) ) {
			foreach ( $payload['segments'] as $segment ) {
				$text = (string) ( $segment['text'] ?? '' );
				// Đổi placeholder và thêm hậu tố để chắc chắn không trùng nguồn.
				$out[] = array(
					'id'   => $segment['id'],
					'text' => str_replace( '[[t', '[[x', $text ) . ' BROKEN',
				);
			}
		}
		return trans_api_completion( (string) wp_json_encode( array( 'segments' => $out ) ) );
	},
	'<p>Đoạn <strong>đậm</strong></p>'
);
trans_api_fail_case(
	'extra_id',
	'invalid_json',
	static function ( string $body ): array {
		$decoded = json_decode( $body, true );
		$user    = '';
		if ( is_array( $decoded ) && isset( $decoded['messages'] ) && is_array( $decoded['messages'] ) ) {
			foreach ( $decoded['messages'] as $message ) {
				if ( is_array( $message ) && 'user' === ( $message['role'] ?? '' ) ) {
					$user = (string) $message['content'];
				}
			}
		}
		$payload = json_decode( $user, true );
		$out     = array();
		if ( is_array( $payload ) && isset( $payload['segments'] ) && is_array( $payload['segments'] ) ) {
			foreach ( $payload['segments'] as $segment ) {
				$out[] = array(
					'id'   => $segment['id'],
					'text' => 'EN ' . $segment['text'],
				);
			}
		}
		$out[] = array(
			'id'   => 'extra-id',
			'text' => 'bonus',
		);
		return trans_api_completion( (string) wp_json_encode( array( 'segments' => $out ) ) );
	}
);
trans_api_fail_case(
	'duplicate_id',
	'invalid_json',
	static function ( string $body ): array {
		$decoded = json_decode( $body, true );
		$user    = '';
		if ( is_array( $decoded ) && isset( $decoded['messages'] ) && is_array( $decoded['messages'] ) ) {
			foreach ( $decoded['messages'] as $message ) {
				if ( is_array( $message ) && 'user' === ( $message['role'] ?? '' ) ) {
					$user = (string) $message['content'];
				}
			}
		}
		$payload = json_decode( $user, true );
		$first   = is_array( $payload ) && isset( $payload['segments'][0] ) && is_array( $payload['segments'][0] )
			? $payload['segments'][0]
			: array( 'id' => 'x', 'text' => 'y' );
		$out     = array(
			array(
				'id'   => $first['id'],
				'text' => 'EN A',
			),
			array(
				'id'   => $first['id'],
				'text' => 'EN B',
			),
		);
		return trans_api_completion( (string) wp_json_encode( array( 'segments' => $out ) ) );
	}
);
trans_api_fail_case(
	'truncated_json',
	'invalid_json',
	static function (): array {
		return trans_api_completion( '{"segments":[{"id":"a","text":"hel' );
	}
);
trans_api_fail_case(
	'response_format',
	'response_format',
	static function (): array {
		return trans_api_chat(
			400,
			array(
				'error' => array(
					'message' => 'Invalid value: \'trans_probe_invalid\'. Supported values are: \'json_object\' and \'text\'.',
					'param'   => 'response_format.type',
					'type'    => 'invalid_request_error',
				),
			)
		);
	}
);
trans_api_assert( 1 === count( $GLOBALS['trans_api_calls'] ), 'response_format 400 không retry' );

// JSON mode: chỉ Agnes host+model đã xác minh mới gắn response_format.
trans_api_assert(
	\Trans\EndpointPolicy::uses_json_object_mode( 'https://apihub.agnes-ai.com/v1', 'agnes-3.0-flash' )
	&& ! \Trans\EndpointPolicy::uses_json_object_mode( 'https://api.example.test/v1', 'agnes-3.0-flash' )
	&& ! \Trans\EndpointPolicy::uses_json_object_mode( 'https://apihub.agnes-ai.com/v1', 'other-model' ),
	'json_object chỉ khi khớp host+model Agnes đã thử'
);

$prev_settings_for_json = get_option( \Trans\Settings::OPTION, null );
update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://apihub.agnes-ai.com/v1',
		'model'          => 'agnes-3.0-flash',
		'confirmed_host' => 'apihub.agnes-ai.com',
	),
	false
);
$GLOBALS['trans_api_calls']     = array();
$GLOBALS['trans_api_responder'] = static function ( string $body ): array {
	$decoded      = json_decode( $body, true );
	$is_translate = false;
	if ( is_array( $decoded ) && isset( $decoded['messages'] ) && is_array( $decoded['messages'] ) ) {
		foreach ( $decoded['messages'] as $message ) {
			if ( ! is_array( $message ) || 'user' !== ( $message['role'] ?? '' ) ) {
				continue;
			}
			$user = json_decode( (string) ( $message['content'] ?? '' ), true );
			if ( is_array( $user ) && isset( $user['segments'] ) && is_array( $user['segments'] ) ) {
				$is_translate = true;
				break;
			}
		}
	}
	if ( $is_translate ) {
		trans_api_assert(
			isset( $decoded['response_format']['type'] )
			&& 'json_object' === $decoded['response_format']['type'],
			'agnes translate có response_format.json_object'
		);
		return trans_api_translate_body( $body );
	}
	trans_api_assert( is_array( $decoded ) && ! isset( $decoded['response_format'] ), 'probe Agnes không gắn response_format' );
	return trans_api_completion( 'AGNES_OK', 5, 1 );
};
$agnes_probe = \Trans\ChatClient::probe();
trans_api_assert( $agnes_probe['ok'], 'probe Agnes vẫn thành công' );

$agnes_source = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'TRANS_API_FIXTURE json_mode',
		'post_content' => '<p>Đoạn JSON mode</p>',
		'post_author'  => 1,
	),
	true
);
$agnes_source = (int) $agnes_source;
$GLOBALS['trans_api_posts'][] = $agnes_source;
pll_set_post_language( $agnes_source, 'vi' );
$GLOBALS['trans_api_calls'] = array();
$agnes_queued               = \Trans\Enqueue::attempt( $agnes_source, 1 );
$agnes_job_id               = (int) ( $agnes_queued['job_id'] ?? 0 );
$agnes_work                 = $agnes_job_id > 0 ? \Trans\Worker::run_job( $agnes_job_id ) : null;
$agnes_en                   = (int) pll_get_post( $agnes_source, 'en' );
trans_api_assert(
	is_array( $agnes_work )
	&& \Trans\Jobs::COMPLETED === ( $agnes_work['status'] ?? '' )
	&& $agnes_en > 0,
	'agnes translate tạo nháp với json_object'
);
$agnes_req     = (string) ( $GLOBALS['trans_api_calls'][0]['body'] ?? '' );
$agnes_decoded = json_decode( $agnes_req, true );
trans_api_assert(
	is_array( $agnes_decoded )
	&& 'json_object' === ( $agnes_decoded['response_format']['type'] ?? '' ),
	'payload Agnes có json_object'
);

update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://api.example.test/v1',
		'model'          => 'fixture-model',
		'confirmed_host' => 'api.example.test',
	),
	false
);
$GLOBALS['trans_api_calls']     = array();
$GLOBALS['trans_api_responder'] = static function ( string $body ): array {
	$decoded = json_decode( $body, true );
	trans_api_assert(
		is_array( $decoded ) && ! array_key_exists( 'response_format', $decoded ),
		'provider khác không có response_format'
	);
	return trans_api_translate_body( $body );
};
$other_source = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'TRANS_API_FIXTURE no_json_mode',
		'post_content' => '<p>Không JSON mode</p>',
		'post_author'  => 1,
	),
	true
);
$other_source = (int) $other_source;
$GLOBALS['trans_api_posts'][] = $other_source;
pll_set_post_language( $other_source, 'vi' );
$other_queued = \Trans\Enqueue::attempt( $other_source, 1 );
$other_job_id = (int) ( $other_queued['job_id'] ?? 0 );
$other_work   = $other_job_id > 0 ? \Trans\Worker::run_job( $other_job_id ) : null;
trans_api_assert(
	is_array( $other_work ) && \Trans\Jobs::COMPLETED === ( $other_work['status'] ?? '' ),
	'provider khác vẫn dịch khi không có json_object'
);

if ( null === $prev_settings_for_json ) {
	delete_option( \Trans\Settings::OPTION );
} else {
	update_option( \Trans\Settings::OPTION, $prev_settings_for_json, false );
}
update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://api.example.test/v1',
		'model'          => 'fixture-model',
		'confirmed_host' => 'api.example.test',
	),
	false
);
$GLOBALS['trans_api_responder'] = static function ( string $body ): array {
	return trans_api_translate_body( $body );
};

$shift = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'draft',
		'post_title'   => 'TRANS_API_FIXTURE đổi cấu hình',
		'post_content' => '<p>Đổi model</p>',
		'post_author'  => 1,
	),
	true
);
$shift = (int) $shift;
$GLOBALS['trans_api_posts'][] = $shift;
pll_set_post_language( $shift, 'vi' );
$GLOBALS['trans_api_calls'] = array();
\Trans\Enqueue::attempt( $shift, 1 );
$settings = \Trans\Settings::stored_values();
$settings['model'] = 'fixture-other';
update_option( \Trans\Settings::OPTION, $settings, false );
$shifted = \Trans\Worker::run( 1 );
$shift_job = \Trans\Jobs::latest_for_source( $shift );
trans_api_assert( isset( $shifted[0]['code'] ) && 'provider_changed' === $shifted[0]['code'] && array() === $GLOBALS['trans_api_calls'], 'đổi model khi job chờ thì không gửi request' );
trans_api_assert( is_array( $shift_job ) && \Trans\Jobs::FAILED === $shift_job['status'], 'job cấu hình cũ được đánh dấu để xếp lại' );

$catalog_settings = \Trans\Settings::stored_values();
\Trans\Credentials::save( 'trans-catalog-key' );
update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://api.example.test/v1/',
		'model'          => '',
		'confirmed_host' => 'api.example.test',
	),
	false
);
$GLOBALS['trans_api_calls']     = array();
$GLOBALS['trans_api_responder'] = static function (): array {
	return trans_api_chat(
		200,
		array(
			'data' => array(
				array( 'id' => 'zeta-model' ),
				array( 'id' => 'alpha-model' ),
				array( 'id' => 'alpha-model' ),
				array( 'id' => 12 ),
				array( 'id' => '<script>alert(1)</script>' ),
				array( 'id' => 'trans-catalog-key' ),
				array( 'name' => 'missing-id' ),
				'not-an-object',
			),
		)
	);
};
$catalog_redirect = static function ( $location = '' ) {
	unset( $location );
	throw new RuntimeException( 'redirected' );
};
add_filter( 'wp_redirect', $catalog_redirect, 1 );
$_REQUEST['_wpnonce'] = wp_create_nonce( 'trans_load_models' );
$catalog_redirected   = false;
try {
	\Trans\Settings::load_models();
} catch ( RuntimeException $exception ) {
	$catalog_redirected = 'redirected' === $exception->getMessage();
}
remove_filter( 'wp_redirect', $catalog_redirect, 1 );
$catalog_call = $GLOBALS['trans_api_calls'][0] ?? array();
$catalog_list = get_transient( 'trans_models_' . get_current_user_id() );
trans_api_assert( $catalog_redirected && 1 === count( $GLOBALS['trans_api_calls'] ), 'tải danh sách khi model đang trống' );
trans_api_assert( 'https://api.example.test/v1/models' === ( $catalog_call['url'] ?? '' ) && 'GET' === ( $catalog_call['method'] ?? '' ) && 0 === ( $catalog_call['redirection'] ?? -1 ) && ! empty( $catalog_call['has_bearer'] ), 'GET đúng /models, có Bearer và không theo redirect' );
trans_api_assert( ! str_contains( (string) ( $catalog_call['url'] ?? '' ), 'trans-catalog-key' ), 'URL tải model không chứa key' );
trans_api_assert( is_array( $catalog_list ) && array( 'alpha-model', 'zeta-model' ) === $catalog_list['models'], 'bỏ ID trùng, sai kiểu, markup và ID chứa key' );
trans_api_assert( '' === \Trans\Settings::stored_values()['model'], 'tải danh sách không ghi model vào option' );
ob_start();
\Trans\Settings::render_model_field();
\Trans\Settings::render();
$catalog_html = ob_get_clean();
trans_api_assert( str_contains( $catalog_html, 'value="alpha-model"' ) && str_contains( $catalog_html, 'value="zeta-model"' ) && ! str_contains( $catalog_html, '<script>alert(1)</script>' ) && ! str_contains( $catalog_html, 'trans-catalog-key' ), 'gợi ý được escape và không lộ key' );
set_transient(
	'trans_models_' . get_current_user_id(),
	array(
		'fingerprint' => \Trans\Credentials::catalog_fingerprint(),
		'models'      => array( '<script>alert(1)</script>', 'alpha-model' ),
		'message'     => 'Đã tải <script>alert(1)</script>',
	),
	MINUTE_IN_SECONDS
);
ob_start();
\Trans\Settings::render_model_field();
$escaped_html = ob_get_clean();
trans_api_assert( str_contains( $escaped_html, 'value="alpha-model"' ) && str_contains( $escaped_html, '&lt;script&gt;' ) && ! str_contains( $escaped_html, '<script>alert(1)</script>' ), 'dữ liệu provider được escape khi render' );
$normalized = \Trans\Settings::stored_values();
$normalized['base_url'] = 'https://api.example.test/v1';
update_option( \Trans\Settings::OPTION, $normalized, false );
set_transient(
	'trans_models_' . get_current_user_id(),
	array(
		'fingerprint' => \Trans\Credentials::catalog_fingerprint(),
		'models'      => array( 'alpha-model', 'zeta-model' ),
		'message'     => 'Đã tải danh sách.',
	),
	MINUTE_IN_SECONDS
);
trans_api_assert( str_contains( $catalog_html, 'id="trans-model" list="trans-model-options" type="text" class="regular-text" value=""' ), 'ô model trống vẫn hiện gợi ý' );
trans_api_assert( str_contains( $catalog_html, 'Nút này dùng Base URL và API key đã lưu' ) && str_contains( $catalog_html, 'Form còn thay đổi chưa lưu.' ), 'giao diện nói rõ nút dùng cấu hình đã lưu' );
$chosen = \Trans\Settings::sanitize(
	array(
		'base_url' => 'https://api.example.test/v1',
		'model'    => 'alpha-model',
		'api_key'  => '',
	)
);
update_option( \Trans\Settings::OPTION, $chosen, false );
ob_start();
\Trans\Settings::render_model_field();
$chosen_html = ob_get_clean();
trans_api_assert( 'alpha-model' === \Trans\Settings::stored_values()['model'] && str_contains( $chosen_html, 'value="alpha-model"' ) && str_contains( $chosen_html, 'value="zeta-model"' ), 'đổi model đã lưu không xóa gợi ý' );
$switched = \Trans\Settings::stored_values();
$switched['model'] = 'fixture-model';
$switched['base_url'] = 'https://gateway.example.test/v1';
$switched['confirmed_host'] = 'gateway.example.test';
update_option( \Trans\Settings::OPTION, $switched, false );
ob_start();
\Trans\Settings::render_model_field();
$switched_html = ob_get_clean();
trans_api_assert( ! str_contains( $switched_html, 'alpha-model' ), 'đổi Base URL thì gợi ý cũ hết hiệu lực' );
$admin_two = wp_insert_user(
	array(
		'user_login' => 'trans_api_admin_two',
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => 'trans-api-admin-two@example.com',
		'role'       => 'administrator',
	)
);
if ( is_wp_error( $admin_two ) ) {
	$admin_existing = get_user_by( 'login', 'trans_api_admin_two' );
	$admin_two      = $admin_existing instanceof WP_User ? (int) $admin_existing->ID : 0;
}
wp_set_current_user( (int) $admin_two );
ob_start();
\Trans\Settings::render_model_field();
$admin_two_html = ob_get_clean();
trans_api_assert( ! str_contains( $admin_two_html, 'zeta-model' ), 'danh sách không lẫn sang admin khác' );
wp_set_current_user( 1 );
if ( (int) $admin_two > 1 ) {
	wp_delete_user( (int) $admin_two );
}
update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://gateway.example.test/v1',
		'model'          => 'manual-gateway-model',
		'confirmed_host' => 'gateway.example.test',
	),
	false
);
$GLOBALS['trans_api_calls']     = array();
$GLOBALS['trans_api_responder'] = static function (): array {
	$url = (string) ( $GLOBALS['trans_api_calls'][ array_key_last( $GLOBALS['trans_api_calls'] ) ]['url'] ?? '' );
	if ( str_ends_with( $url, '/models' ) ) {
		return trans_api_chat( 405, array( 'error' => array( 'message' => 'method not allowed' ) ) );
	}
	return trans_api_completion( 'Hello.' );
};
$gateway_list = \Trans\ChatClient::list_models();
$gateway_probe = \Trans\ChatClient::probe();
$gateway_urls  = array_map(
	static function ( $call ) {
		return (string) ( $call['url'] ?? '' );
	},
	$GLOBALS['trans_api_calls']
);
trans_api_assert( str_contains( $gateway_list['message'], 'nhập model thủ công' ) && 'manual-gateway-model' === \Trans\Settings::stored_values()['model'], 'provider không có danh sách model vẫn giữ model nhập tay' );
trans_api_assert( $gateway_probe['ok'] && 'https://gateway.example.test/v1/models' === ( $gateway_urls[0] ?? '' ) && str_ends_with( (string) ( $gateway_urls[1] ?? '' ), '/chat/completions' ), 'kiểm tra kết nối của provider thứ hai vẫn gọi chat completions' );
$probe_model = json_decode( (string) ( $GLOBALS['trans_api_calls'][1]['body'] ?? '' ), true );
trans_api_assert( is_array( $probe_model ) && 'manual-gateway-model' === ( $probe_model['model'] ?? '' ), 'kiểm tra kết nối dùng model đã lưu' );

update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://api.example.test/v1',
		'model'          => 'fixture-model',
		'confirmed_host' => 'api.example.test',
	),
	false
);
$catalog_cases = array(
	array( '401', 'từ chối key', static function (): array {
		return trans_api_chat( 401, array( 'error' => array( 'message' => 'bad key trans-catalog-key' ) ) );
	}, 1 ),
	array( '403', 'từ chối key', static function (): array {
		return trans_api_chat( 403, array() );
	}, 1 ),
	array( '404', 'không tồn tại', static function (): array {
		return trans_api_chat( 404, array() );
	}, 1 ),
	array( '405', 'không cho tải', static function (): array {
		return trans_api_chat( 405, array() );
	}, 1 ),
	array( '429', 'giới hạn tần suất', static function (): array {
		return trans_api_chat( 429, array() );
	}, 3 ),
	array( 'timeout', 'Hết thời gian chờ', static function () {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 20000 milliseconds' );
	}, 3 ),
	array( 'redirect', 'không đi theo redirect', static function (): array {
		return array(
			'headers'  => array( 'location' => 'http://127.0.0.1/secret' ),
			'body'     => '',
			'response' => array(
				'code'    => 302,
				'message' => 'Found',
			),
		);
	}, 1 ),
	array( '500', 'lỗi máy chủ', static function (): array {
		return trans_api_chat( 500, array( 'error' => array( 'message' => 'down' ) ) );
	}, 3 ),
	array( 'json', 'không đúng định dạng', static function (): array {
		return array(
			'headers'  => array(),
			'body'     => '{"data":{"id":"not-a-list"}}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
		);
	}, 1 ),
	array( 'empty', 'không có model hợp lệ', static function (): array {
		return trans_api_chat( 200, array( 'data' => array() ) );
	}, 1 ),
);
foreach ( $catalog_cases as $catalog_case ) {
	$GLOBALS['trans_api_calls']     = array();
	$GLOBALS['trans_api_responder'] = $catalog_case[2];
	$catalog_result                 = \Trans\ChatClient::list_models();
	$catalog_urls                   = implode( ' ', array_map( static function ( $call ) {
		return (string) ( $call['url'] ?? '' );
	}, $GLOBALS['trans_api_calls'] ) );
	trans_api_assert( 'fixture-model' === \Trans\Settings::stored_values()['model'] && array() === $catalog_result['models'] && str_contains( $catalog_result['message'], $catalog_case[1] ) && ! str_contains( $catalog_result['message'], 'trans-catalog-key' ) && $catalog_case[3] === count( $GLOBALS['trans_api_calls'] ) && ! str_contains( $catalog_urls, '127.0.0.1' ), 'danh sách model lỗi ' . $catalog_case[0] );
}
$blocked_settings = \Trans\Settings::stored_values();
$blocked_settings['confirmed_host'] = '';
update_option( \Trans\Settings::OPTION, $blocked_settings, false );
$GLOBALS['trans_api_calls'] = array();
$blocked_list = \Trans\ChatClient::list_models();
trans_api_assert( array() === $GLOBALS['trans_api_calls'] && str_contains( $blocked_list['message'], 'chưa được xác nhận' ), 'host chưa xác nhận thì không tải danh sách' );
wp_set_current_user( (int) $subscriber );
$GLOBALS['trans_api_calls'] = array();
$subscriber_blocked = false;
try {
	\Trans\Settings::load_models();
} catch ( RuntimeException $exception ) {
	$subscriber_blocked = 'denied' === $exception->getMessage();
}
trans_api_assert( $subscriber_blocked && array() === $GLOBALS['trans_api_calls'], 'subscriber không gửi được request tải model' );
wp_set_current_user( 1 );
$_REQUEST['_wpnonce'] = 'khong-dung';
$GLOBALS['trans_api_calls'] = array();
$nonce_blocked = false;
try {
	\Trans\Settings::load_models();
} catch ( RuntimeException $exception ) {
	$nonce_blocked = 'denied' === $exception->getMessage();
}
trans_api_assert( $nonce_blocked && array() === $GLOBALS['trans_api_calls'], 'nonce sai không gửi được request tải model' );
update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://api.example.test/v1',
		'model'          => 'fixture-model',
		'confirmed_host' => 'api.example.test',
	),
	false
);
$GLOBALS['trans_api_calls']     = array();
$GLOBALS['trans_api_responder'] = static function (): array {
	return trans_api_chat(
		403,
		array(
			'error' => array(
				'message' => 'Insufficient user quota, remaining: 0',
				'code'    => 'insufficient_user_quota',
			),
		)
	);
};
$quota = \Trans\ChatClient::probe();
trans_api_assert( ! $quota['ok'] && str_contains( $quota['message'], 'hết hạn mức' ) && ! str_contains( $quota['message'], 'trans-catalog-key' ) && 'fixture-model' === \Trans\Settings::stored_values()['model'] && str_ends_with( (string) ( $GLOBALS['trans_api_calls'][0]['url'] ?? '' ), '/chat/completions' ), 'model đã lưu hết hạn mức thì báo hạn mức, không báo sai key' );
update_option( \Trans\Settings::OPTION, $catalog_settings, false );
delete_transient( 'trans_models_1' );
delete_transient( 'trans_models_' . (int) $admin_two );

trans_test_assert_baseline( $GLOBALS['trans_api_baseline'], 'trans_api_assert' );

if ( $subscriber > 1 ) {
	wp_delete_user( (int) $subscriber );
}

echo 'failures=' . (int) $GLOBALS['trans_api_failures'] . "\n";
exit( (int) $GLOBALS['trans_api_failures'] > 0 ? 1 : 0 );
