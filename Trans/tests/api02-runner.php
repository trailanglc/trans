<?php
/**
 * API-02: glossary, cache theo ngữ cảnh và số request.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/_fixture-baseline.php';
$GLOBALS['trans_api02_baseline'] = trans_test_site_baseline();

$GLOBALS['trans_api02_failures'] = 0;
$GLOBALS['trans_api02_calls']    = array();
$GLOBALS['trans_api02_posts']    = array();
$GLOBALS['trans_api02_settings'] = get_option( \Trans\Settings::OPTION, null );
$GLOBALS['trans_api02_key']      = get_option( \Trans\Credentials::OPTION, null );
$GLOBALS['trans_api02_glossary'] = get_option( \Trans\Glossary::OPTION, null );

function trans_api02_assert( $condition, string $name ): void {
	if ( $condition ) {
		echo "ok {$name}\n";
		return;
	}
	++$GLOBALS['trans_api02_failures'];
	echo "FAIL {$name}\n";
}

function trans_api02_cleanup(): void {
	global $wpdb;

	\Trans\SegmentCache::purge_written();
	remove_all_filters( 'pre_http_request' );
	remove_all_filters( 'trans_host_addresses' );
	remove_all_filters( 'trans_rate_limit_enabled' );
	remove_all_filters( 'trans_http_retry_sleep' );
	remove_all_filters( 'trans_batch_token_limit' );
	remove_all_filters( 'trans_schedule_queue' );

	$like = '%' . $wpdb->esc_like( 'TRANS_API02_FIXTURE' ) . '%';
	$ids  = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s OR post_content LIKE %s",
			$like,
			$like
		)
	);
	foreach ( $GLOBALS['trans_api02_posts'] as $post_id ) {
		$ids[] = (int) $post_id;
	}
	foreach ( array_unique( array_map( 'intval', $ids ) ) as $post_id ) {
		if ( isset( $GLOBALS['trans_api02_baseline']['posts'][$post_id] ) ) {
			continue;
		}
		\Trans\Jobs::delete_for_source( $post_id );
		wp_delete_post( $post_id, true );
	}

	foreach ( array( \Trans\Settings::OPTION => 'trans_api02_settings', \Trans\Credentials::OPTION => 'trans_api02_key', \Trans\Glossary::OPTION => 'trans_api02_glossary' ) as $option => $slot ) {
		if ( null === $GLOBALS[ $slot ] ) {
			delete_option( $option );
		} else {
			update_option( $option, $GLOBALS[ $slot ], false );
		}
	}
}

register_shutdown_function( 'trans_api02_cleanup' );

add_filter(
	'trans_host_addresses',
	static function ( $addresses, $host ) {
		if ( 'api.example.test' === $host ) {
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
add_filter( 'trans_schedule_queue', '__return_false' );
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! is_string( $url ) || ! str_contains( $url, '://api.example.test/' ) ) {
			return $pre;
		}
		$body = isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '';
		$GLOBALS['trans_api02_calls'][] = array(
			'url'  => $url,
			'body' => $body,
		);
		$responder = $GLOBALS['trans_api02_responder'] ?? null;
		if ( ! is_callable( $responder ) ) {
			return new WP_Error( 'http_request_failed', 'no responder' );
		}
		return $responder( $body );
	},
	10,
	3
);

function trans_api02_completion( string $content ): array {
	return array(
		'headers'  => array(),
		'body'     => (string) wp_json_encode(
			array(
				'choices' => array(
					array(
						'message' => array(
							'content' => $content,
						),
					),
				),
				'usage'   => array(
					'prompt_tokens'     => 5,
					'completion_tokens' => 4,
				),
			)
		),
		'response' => array(
			'code'    => 200,
			'message' => 'ok',
		),
	);
}

function trans_api02_user_payload( string $body ): ?array {
	$decoded = json_decode( $body, true );
	if ( ! is_array( $decoded ) || ! isset( $decoded['messages'] ) || ! is_array( $decoded['messages'] ) ) {
		return null;
	}
	foreach ( $decoded['messages'] as $message ) {
		if ( is_array( $message ) && 'user' === ( $message['role'] ?? '' ) ) {
			$payload = json_decode( (string) $message['content'], true );
			return is_array( $payload ) ? $payload : null;
		}
	}
	return null;
}

function trans_api02_apply_glossary( string $text, array $glossary, bool $drop ): string {
	foreach ( $glossary as $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['source'] ) ) {
			continue;
		}
		$source = (string) $entry['source'];
		$target = (string) ( $entry['translation'] ?? $source );
		if ( ! empty( $entry['keep'] ) ) {
			continue;
		}
		$text = str_replace( $source, $drop ? 'term' : $target, $text );
	}
	return $text;
}

$GLOBALS['trans_api02_drop']       = false;
$GLOBALS['trans_api02_responder'] = static function ( string $body ): array {
	$payload = trans_api02_user_payload( $body );
	$out     = array();
	$glossary = is_array( $payload ) && isset( $payload['glossary'] ) && is_array( $payload['glossary'] ) ? $payload['glossary'] : array();
	$segments = is_array( $payload ) && isset( $payload['segments'] ) && is_array( $payload['segments'] ) ? $payload['segments'] : array();
	foreach ( $segments as $segment ) {
		if ( ! is_array( $segment ) ) {
			continue;
		}
		$text  = trans_api02_apply_glossary( (string) ( $segment['text'] ?? '' ), $glossary, (bool) $GLOBALS['trans_api02_drop'] );
		$out[] = array(
			'id'   => $segment['id'] ?? '',
			'text' => 'EN ' . $text,
		);
	}
	return trans_api02_completion( (string) wp_json_encode( array( 'segments' => $out ) ) );
};

// Distinct cache namespace for this run; do not purge other tests' cache.
$fixture_model = 'fixture-model-' . bin2hex( random_bytes( 8 ) );
update_option(
	\Trans\Settings::OPTION,
	array(
		'base_url'       => 'https://api.example.test/v1',
		'model'          => $fixture_model,
		'confirmed_host' => 'api.example.test',
	),
	false
);
\Trans\Credentials::save( 'trans-api02-key' );
$glossary = \Trans\Glossary::parse( "58WIN => =\nxả kèo => hedge the bet\n" );
trans_api02_assert( $glossary['ok'], 'parse glossary hợp lệ' );
\Trans\Glossary::save_entries( $glossary['entries'] );
$kept = \Trans\Settings::sanitize(
	array(
		'base_url' => 'https://api.example.test/v1',
		'model'    => $fixture_model,
		'api_key'  => '',
	)
);
trans_api02_assert( $fixture_model === $kept['model'] && str_contains( \Trans\Glossary::text(), 'xả kèo => hedge the bet' ), 'lưu URL khi ô glossary không gửi thì giữ glossary' );
$invalid = \Trans\Glossary::parse( "xả kèo hedge\n" );
trans_api02_assert( ! $invalid['ok'], 'dòng glossary sai bị từ chối' );

$inline = \Trans\Segments::collect( 'Tiêu đề', '', '<p>Giữ <strong>đậm</strong> hết câu. Câu sau.</p>' );
$joined = null;
$second = null;
foreach ( $inline as $segment ) {
	if ( str_contains( $segment['text'], '[[t0]]' ) && str_contains( $segment['text'], 'Giữ' ) && str_contains( $segment['text'], 'hết câu' ) ) {
		$joined = $segment;
	}
	if ( 'Câu sau.' === $segment['text'] ) {
		$second = $segment;
	}
}
trans_api02_assert( is_array( $joined ) && is_array( $second ) && ! str_contains( $joined['text'], 'Câu sau' ), 'thẻ đậm nằm trong cùng một câu bằng placeholder' );

$sentence = 'Người chơi nên xả kèo sớm.';
trans_api02_assert(
	\Trans\SegmentCache::key( 'body', 'Cách xả kèo', $sentence ) !== \Trans\SegmentCache::key( 'body', 'Lúc xả kèo', $sentence ),
	'cùng câu ở hai đề mục có khóa cache khác nhau'
);

$html = '<p><a href="#muc-1">Mục xả kèo</a></p><h2 id="muc-1">Cách xả kèo</h2><p>' . $sentence . '</p><p>' . $sentence . '</p><h3 id="muc-2">Lúc xả kèo</h3><p>' . $sentence . '</p><p>Hãy xả kèo khi tỷ lệ đổi. Xem <a href="https://example.com/huong-dan">hướng dẫn</a>.</p>';
$make = static function ( string $suffix ) use ( $html ): int {
	$post_id = wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => 'TRANS_API02_FIXTURE Cách xả kèo tại 58WIN ' . $suffix,
			'post_excerpt' => 'Tóm tắt xả kèo',
			'post_content' => $html,
			'post_author'  => 1,
		),
		true
	);
	$post_id = (int) $post_id;
	$GLOBALS['trans_api02_posts'][] = $post_id;
	pll_set_post_language( $post_id, 'vi' );
	return $post_id;
};

$source = $make( 'một' );
$before = count( $GLOBALS['trans_api02_calls'] );
$queued = \Trans\Enqueue::attempt( $source, 1 );
$worked = \Trans\Worker::run( 1 );
$draft  = (int) pll_get_post( $source, 'en' );
if ( $draft > 0 ) {
	$GLOBALS['trans_api02_posts'][] = $draft;
}
$post = get_post( $draft );
$job  = \Trans\Jobs::latest_for_source( $source );
$usage = $draft > 0 ? get_post_meta( $draft, '_trans_usage', true ) : array();
$calls = array_slice( $GLOBALS['trans_api02_calls'], $before );
$sent_sentence = 0;
$sent_segments = 0;
foreach ( $calls as $call ) {
	$payload = trans_api02_user_payload( $call['body'] );
	$pieces  = is_array( $payload ) && isset( $payload['segments'] ) && is_array( $payload['segments'] ) ? $payload['segments'] : array();
	$sent_segments += count( $pieces );
	foreach ( $pieces as $piece ) {
		if ( is_array( $piece ) && str_contains( (string) ( $piece['text'] ?? '' ), $sentence ) ) {
			++$sent_sentence;
		}
	}
}
trans_api02_assert( 'queued' === $queued['code'] && isset( $worked[0]['code'] ) && 'draft_created' === $worked[0]['code'], 'worker tạo nháp từ fixture glossary' );
trans_api02_assert( is_array( $usage ) && (int) $usage['http_requests'] === count( $calls ) && (int) $usage['http_requests'] === (int) $job['report_http_requests'], 'số request HTTP khớp lượt gọi kể cả payload job' );
// A cold-cache duplicate is an alias of a pending segment, not a hit on a
// previously cached translation. Verify accounting and dedup independently.
printf( "cold_cache_segments=%d hits=%d sent=%d job_hits=%d\n", (int) ( $usage['segments'] ?? 0 ), (int) ( $usage['cache_hits'] ?? 0 ), $sent_segments, (int) ( $job['report_cache_hits'] ?? 0 ) );
trans_api02_assert( is_array( $usage ) && is_array( $job ) && isset( $usage['cache_hits'], $job['report_cache_hits'], $usage['segments'], $job['report_segments'] ) && 0 === (int) $usage['cache_hits'] && 0 === (int) $job['report_cache_hits'] && (int) $usage['segments'] === (int) $job['report_segments'] && (int) $usage['segments'] === $sent_segments + 1, 'cache lạnh không có hit; một segment trùng được gộp khi gửi API' );
trans_api02_assert( 2 === $sent_sentence, 'câu trùng khác đề mục vẫn được gửi riêng, đoạn trùng cùng đề mục chỉ một lần' );
trans_api02_assert( $post instanceof WP_Post && 3 === substr_count( (string) $post->post_content, '<p>EN Người chơi nên hedge the bet sớm.</p>' ), 'ghép đủ ba đoạn, không mất đoạn trùng sau dedup' );
trans_api02_assert( $post instanceof WP_Post && str_contains( (string) $post->post_title, 'hedge the bet' ) && str_contains( (string) $post->post_title, '58WIN' ) && str_contains( (string) $post->post_content, 'id="muc-1"' ) && str_contains( (string) $post->post_content, 'href="#muc-1"' ), 'tiêu đề dùng glossary, giữ thương hiệu và anchor mục lục' );
trans_api02_assert( $post instanceof WP_Post && str_contains( (string) $post->post_content, '<h2 id="muc-1">EN Cách hedge the bet</h2>' ) && str_contains( (string) $post->post_content, 'href="https://example.com/huong-dan"' ), 'H2 dùng cùng thuật ngữ và giữ link' );
trans_api02_assert( $post instanceof WP_Post && str_contains( (string) $post->post_content, 'EN Hãy hedge the bet khi tỷ lệ đổi.' ) && str_contains( (string) $post->post_content, 'EN Xem <a href="https://example.com/huong-dan">hướng dẫn</a>.' ), 'hai câu khác nhau được dịch theo ngữ cảnh và giữ định dạng link' );
$warnings = get_post_meta( $draft, '_trans_glossary_warnings', true );
trans_api02_assert( is_array( $warnings ) && array() === $warnings, 'kết quả khớp glossary thì không cảnh báo' );

$again_before = count( $GLOBALS['trans_api02_calls'] );
$again        = \Trans\Translator::translate_post( get_post( $source ) );
trans_api02_assert( $again['ok'] && 0 === $again['http_requests'] && $again['cache_hits'] === $again['segments'] && $again['segments'] === (int) ( $usage['segments'] ?? 0 ) && $post instanceof WP_Post && $again['content'] === $post->post_content && count( $GLOBALS['trans_api02_calls'] ) === $again_before, 'chạy lại khi khóa khớp thì không gọi HTTP' );

$old_key = \Trans\SegmentCache::key( 'body', 'Cách xả kèo', $sentence );
$shifted = \Trans\Glossary::parse( "58WIN => =\nxả kèo => cover the bet\n" );
\Trans\Glossary::save_entries( $shifted['entries'] );
trans_api02_assert( $old_key !== \Trans\SegmentCache::key( 'body', 'Cách xả kèo', $sentence ), 'glossary mới tạo khóa mới' );
$fresh_before = count( $GLOBALS['trans_api02_calls'] );
$fresh        = \Trans\Translator::translate_post( get_post( $source ) );
trans_api02_assert( $fresh['ok'] && $fresh['http_requests'] > 0 && $fresh['http_requests'] === count( $GLOBALS['trans_api02_calls'] ) - $fresh_before && str_contains( $fresh['title'], 'cover the bet' ), 'glossary đã sửa được dịch lại và không dùng cache cũ' );

\Trans\Glossary::save_entries( $glossary['entries'] );
$wait = $make( 'chờ' );
$GLOBALS['trans_api02_calls'] = array();
\Trans\Enqueue::attempt( $wait, 1 );
\Trans\Glossary::save_entries( $shifted['entries'] );
$changed = \Trans\Worker::run( 1 );
trans_api02_assert( isset( $changed[0]['code'] ) && 'provider_changed' === $changed[0]['code'] && array() === $GLOBALS['trans_api02_calls'], 'glossary đổi khi job chờ thì không gửi request' );
\Trans\Glossary::save_entries( $glossary['entries'] );

$GLOBALS['trans_api02_drop'] = true;
$warn_source = $make( 'lệch' );
wp_update_post(
	array(
		'ID'           => $warn_source,
		'post_content' => '<p>Câu lệch glossary xả kèo hôm nay.</p>',
	)
);
\Trans\Enqueue::attempt( $warn_source, 1 );
$warn_worked = \Trans\Worker::run( 1 );
$warn_draft  = (int) pll_get_post( $warn_source, 'en' );
if ( $warn_draft > 0 ) {
	$GLOBALS['trans_api02_posts'][] = $warn_draft;
}
$warn_notes = $warn_draft > 0 ? get_post_meta( $warn_draft, '_trans_glossary_warnings', true ) : array();
trans_api02_assert( isset( $warn_worked[0]['code'] ) && 'draft_created' === $warn_worked[0]['code'] && is_array( $warn_notes ) && array() !== $warn_notes, 'lệch glossary vẫn ghi nháp và để cảnh báo cho người duyệt' );
$GLOBALS['trans_api02_drop'] = false;

$long = $make( 'token' );
wp_update_post(
	array(
		'ID'           => $long,
		'post_title'   => 'TRANS_API02_FIXTURE token',
		'post_excerpt' => '',
		'post_content' => '<p>' . str_repeat( 'Đoạn một thật dài cho giới hạn token. ', 8 ) . '</p><p>' . str_repeat( 'Đoạn hai thật dài cho giới hạn token. ', 8 ) . '</p><p>' . str_repeat( 'Đoạn ba thật dài cho giới hạn token. ', 8 ) . '</p>',
	)
);
add_filter( 'trans_batch_token_limit', static function () {
	return 64;
} );
$token_before = count( $GLOBALS['trans_api02_calls'] );
$token        = \Trans\Translator::translate_post( get_post( $long ) );
trans_api02_assert( $token['ok'] && $token['http_requests'] >= 2 && $token['http_requests'] === count( $GLOBALS['trans_api02_calls'] ) - $token_before, 'giới hạn token tách nhiều request và số request khớp' );
remove_all_filters( 'trans_batch_token_limit' );

$retry = $make( 'retry' );
wp_update_post(
	array(
		'ID'           => $retry,
		'post_title'   => 'TRANS_API02_FIXTURE retry riêng',
		'post_excerpt' => '',
		'post_content' => '<p>Chỉ một câu retry.</p>',
	)
);
$GLOBALS['trans_api02_tries'] = 0;
$previous_responder           = $GLOBALS['trans_api02_responder'];
$GLOBALS['trans_api02_responder'] = static function ( string $body ): array {
	++$GLOBALS['trans_api02_tries'];
	if ( 1 === $GLOBALS['trans_api02_tries'] ) {
		return array(
			'headers'  => array( 'retry-after' => '1' ),
			'body'     => (string) wp_json_encode( array( 'error' => array( 'message' => 'slow' ) ) ),
			'response' => array(
				'code'    => 429,
				'message' => 'retry',
			),
		);
	}
	$payload  = trans_api02_user_payload( $body );
	$segments = is_array( $payload ) && isset( $payload['segments'] ) && is_array( $payload['segments'] ) ? $payload['segments'] : array();
	$out      = array();
	foreach ( $segments as $segment ) {
		$out[] = array(
			'id'   => $segment['id'] ?? '',
			'text' => 'EN ' . (string) ( $segment['text'] ?? '' ),
		);
	}
	return trans_api02_completion( (string) wp_json_encode( array( 'segments' => $out ) ) );
};
$retry_before = count( $GLOBALS['trans_api02_calls'] );
$retried      = \Trans\Translator::translate_post( get_post( $retry ) );
trans_api02_assert( $retried['ok'] && 2 === $retried['http_requests'] && 2 === count( $GLOBALS['trans_api02_calls'] ) - $retry_before, 'retry 429 được tính vào số request HTTP' );
$GLOBALS['trans_api02_responder'] = $previous_responder;

$calls_before_fake = count( $GLOBALS['trans_api02_calls'] );
trans_api02_assert( str_starts_with( \Trans\FakeProvider::translate( 'Xin chào' ), 'EN:' ) && count( $GLOBALS['trans_api02_calls'] ) === $calls_before_fake, 'dấu EN: của FakeProvider không phát request' );

// Phase 7: source SEO is context only; actual queue/worker path persists a suggestion, not Rank Math metadata.
$seo_source = $make( 'phase7 context ' . wp_generate_password( 5, false ) );
update_post_meta( $seo_source, 'rank_math_focus_keyword', 'xả kèo, từ khóa bổ sung' );
update_post_meta( $seo_source, 'rank_math_description', 'Mô tả riêng cho ngữ cảnh Phase 7.' );
$seo_before = count( $GLOBALS['trans_api02_calls'] );
$seo_queued = \Trans\Enqueue::attempt( $seo_source, 1 );
$seo_worked = \Trans\Worker::run( 1 );
$seo_draft = (int) pll_get_post( $seo_source, 'en' );
if ( $seo_draft > 0 ) { $GLOBALS['trans_api02_posts'][] = $seo_draft; }
$seo_usage = $seo_draft ? get_post_meta( $seo_draft, '_trans_usage', true ) : array();
$seo_terms = $seo_usage['keyword_suggestions'] ?? array();
$seo_payloads = array_slice( $GLOBALS['trans_api02_calls'], $seo_before );
$context_seen = false;
foreach ( $seo_payloads as $call ) {
	$data = trans_api02_user_payload( $call['body'] );
	if ( 'hedge the bet' === ( $data['document']['preferred_terms'][0]['translation'] ?? '' )
		&& 'Mô tả riêng cho ngữ cảnh Phase 7.' === ( $data['document']['seo']['rank_math_description'] ?? '' ) ) { $context_seen = true; }
}
trans_api02_assert( 'queued' === $seo_queued['code'] && 'draft_created' === ( $seo_worked[0]['code'] ?? '' ) && $context_seen, 'Phase 7 Rank Math context reaches actual queue worker' );
trans_api02_assert( 'hedge the bet' === ( $seo_terms[0]['translation'] ?? '' ) && '' === get_post_meta( $seo_draft, 'rank_math_focus_keyword', true ) && 'xả kèo, từ khóa bổ sung' === get_post_meta( $seo_source, 'rank_math_focus_keyword', true ), 'keyword suggestion saved without writing source or target Rank Math SEO' );

trans_test_assert_baseline( $GLOBALS['trans_api02_baseline'], 'trans_api02_assert' );

echo 'failures=' . (int) $GLOBALS['trans_api02_failures'] . "\n";
exit( (int) $GLOBALS['trans_api02_failures'] > 0 ? 1 : 0 );
