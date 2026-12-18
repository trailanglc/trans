<?php
/**
 * Nghiệm thu quality gate + cô lập FakeProvider (mock HTTP live, không bootstrap Fake).
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

// Cố ý KHÔNG gọi _bootstrap-fake.php — env TRANS_USE_FAKE_PROVIDER đứng riêng không được bật Fake.
\Trans\FakeProvider::reset_bootstrap();

$failures = 0;
$assert   = static function ( bool $ok, string $label ) use ( &$failures ): void {
	echo ( $ok ? 'ok ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		++$failures;
	}
};

$track = array();
$track_id = static function ( int $id ) use ( &$track ): int {
	if ( $id > 0 ) {
		$track[] = $id;
	}
	return $id;
};

$prev_settings = get_option( \Trans\Settings::OPTION, null );
$prev_key      = get_option( \Trans\Credentials::OPTION, null );
$prev_check    = get_option( \Trans\Settings::CONNECTION, null );

register_shutdown_function(
	static function () use ( &$track, $prev_settings, $prev_key, $prev_check ): void {
		\Trans\SegmentCache::purge_written();
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'trans_host_addresses' );
		remove_all_filters( 'trans_rate_limit_enabled' );
	remove_all_filters( 'trans_http_retry_sleep' );
		remove_all_filters( 'trans_schedule_queue' );
		remove_all_filters( 'trans_language_map' );
		foreach ( array_reverse( array_unique( $track ) ) as $id ) {
			\Trans\Jobs::delete_for_source( (int) $id );
			wp_delete_post( (int) $id, true );
		}
		if ( null === $prev_settings ) {
			delete_option( \Trans\Settings::OPTION );
		} else {
			update_option( \Trans\Settings::OPTION, $prev_settings, false );
		}
		if ( null === $prev_key ) {
			delete_option( \Trans\Credentials::OPTION );
		} else {
			update_option( \Trans\Credentials::OPTION, $prev_key, false );
		}
		if ( null === $prev_check ) {
			delete_option( \Trans\Settings::CONNECTION );
		} else {
			update_option( \Trans\Settings::CONNECTION, $prev_check, false );
		}
	}
);

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();

add_filter( 'trans_schedule_queue', '__return_false' );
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
add_filter( 'trans_http_retry_sleep', static fn() => 0 );

$GLOBALS['trans_qg_calls']     = array();
$GLOBALS['trans_qg_responder'] = null;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! is_string( $url ) || ! str_contains( $url, '://api.example.test/' ) ) {
			return $pre;
		}
		$body = isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '';
		$GLOBALS['trans_qg_calls'][] = $body;
		$responder = $GLOBALS['trans_qg_responder'] ?? null;
		if ( ! is_callable( $responder ) ) {
			return new WP_Error( 'http_request_failed', 'no responder' );
		}
		return $responder( $body );
	},
	10,
	3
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
\Trans\Credentials::save( 'sk-trans-quality-gate-fixture' );
update_option(
	\Trans\Settings::CONNECTION,
	array(
		'ok'      => true,
		'host'    => 'api.example.test',
		'checked' => time(),
	),
	false
);

$block = \Trans\Credentials::sending_block();
$assert( null === $block, 'provider_ready_for_live_mock' );
$assert( ! \Trans\FakeProvider::enabled(), 'fake_disabled_without_bootstrap' );

$qg_completion = static function ( string $content ): array {
	return array(
		'headers'  => array(),
		'body'     => (string) wp_json_encode(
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
					'prompt_tokens'     => 5,
					'completion_tokens' => 5,
				),
			)
		),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
	);
};

$qg_echo_mode = static function ( string $mode ) use ( $qg_completion ): callable {
	return static function ( string $body ) use ( $mode, $qg_completion ): array {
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
				$text = (string) ( $segment['text'] ?? '' );
				$id   = (string) ( $segment['id'] ?? '' );
				if ( 'fake_prefix' === $mode ) {
					$out[] = array(
						'id'   => $id,
						'text' => \Trans\FakeProvider::MARKER . $text,
					);
				} elseif ( 'verbatim' === $mode ) {
					$out[] = array(
						'id'   => $id,
						'text' => $text,
					);
				} else {
					// Bản Anh hợp lệ — giữ 58Win, dịch phần còn lại giả lập.
					$en = $text;
					$en = str_replace(
						array( 'Banner chào', 'Hướng dẫn xả kèo', 'Nội dung', 'xả kèo', 'Chú thích ảnh', 'Ảnh minh họa', 'Đoạn mở đầu' ),
						array( 'Welcome banner', 'Cashout guide', 'Content', 'cashout', 'Image caption', 'Illustration photo', 'Opening paragraph' ),
						$en
					);
					if ( $en === $text && '' !== trim( $text ) ) {
						$en = 'EN ' . $text;
						// Tránh đúng pattern FakeProvider MARKER + nguyên văn.
						if ( str_starts_with( $en, \Trans\FakeProvider::MARKER ) ) {
							$en = 'Translated: ' . $text;
						}
						// Nếu vẫn trùng nguồn sau chuẩn hóa, đổi rõ ràng.
						if ( \Trans\TranslationQuality::normalize( $en ) === \Trans\TranslationQuality::normalize( $text ) ) {
							$en = 'Translated text for ' . $text;
						}
					}
					// Giữ thương hiệu.
					if ( str_contains( $text, '58Win' ) || str_contains( $text, '58WIN' ) ) {
						$en = str_replace( array( '58WIN' ), array( '58Win' ), $en );
						if ( ! str_contains( $en, '58Win' ) && ! str_contains( $en, '58WIN' ) ) {
							$en .= ' 58Win';
						}
					}
					$out[] = array(
						'id'   => $id,
						'text' => $en,
					);
				}
			}
		}

		return $qg_completion( (string) wp_json_encode( array( 'segments' => $out ) ) );
	};
};

$flatsome = '[section bg_color="#123"][row][col span="12"]'
	. '[ux_image id="200" width="50%"]'
	. '[title text="Banner chào 58Win"]'
	. '<h2>Hướng dẫn xả kèo</h2>'
	. '<p>Đoạn mở đầu <strong>xả kèo</strong> với 58Win.</p>'
	. '[caption id="1" align="aligncenter" width="100"]'
	. '<img src="https://example.com/a.jpg" alt="Ảnh minh họa" class="x" width="100" height="50" /> Chú thích ảnh[/caption]'
	. '[/col][/row][/section]';

$mk_source = static function ( string $suffix ) use ( $flatsome, $track_id, $user_id ): int {
	$id = $track_id(
		(int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'TRANS_QG_FIXTURE ' . $suffix,
				'post_name'    => 'trans-qg-' . sanitize_title( $suffix ),
				'post_excerpt' => 'Tóm tắt xả kèo 58Win',
				'post_content' => $flatsome,
				'post_author'  => $user_id,
			),
			true
		)
	);
	if ( $id > 0 && function_exists( 'pll_set_post_language' ) ) {
		pll_set_post_language( $id, 'vi' );
	}

	return $id;
};

$reset_jobs = static function (): void {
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
};

$run_case = static function ( string $mode, string $label ) use ( $assert, $mk_source, $qg_echo_mode, $reset_jobs, $user_id, $track_id ): array {
	$reset_jobs();
	\Trans\SegmentCache::purge_written();
	$GLOBALS['trans_qg_calls']     = array();
	$GLOBALS['trans_qg_responder'] = $qg_echo_mode( $mode );
	$source_id = $mk_source( $label . '-' . gmdate( 'His' ) . '-' . wp_generate_password( 3, false ) );
	$before_map = function_exists( 'pll_get_post' ) ? pll_get_post( $source_id, 'en' ) : null;
	$queued = \Trans\Enqueue::attempt( $source_id, $user_id );
	if ( 'queued' !== $queued['code'] || $queued['job_id'] <= 0 ) {
		echo 'enqueue_detail_' . $label . '=' . $queued['code'] . ' ' . (string) ( $queued['message'] ?? '' ) . PHP_EOL;
	}
	$assert( 'queued' === $queued['code'] && $queued['job_id'] > 0, $label . '_enqueue' );
	$worked = \Trans\Worker::run( 1 );
	$code   = (string) ( $worked[0]['code'] ?? '' );
	$job    = \Trans\Jobs::job( (int) $queued['job_id'] );
	$en     = function_exists( 'pll_get_post' ) ? pll_get_post( $source_id, 'en' ) : null;
	$target = is_array( $job ) ? \Trans\Jobs::target( (int) $job['target_row_id'] ) : null;
	$draft  = is_array( $target ) ? (int) ( $target['target_id'] ?? 0 ) : 0;
	if ( $draft > 0 ) {
		$track_id( $draft );
	}

	return array(
		'source_id' => $source_id,
		'job_id'    => (int) $queued['job_id'],
		'code'      => $code,
		'job'       => $job,
		'en'        => $en ? (int) $en : 0,
		'draft'     => $draft,
		'before_en' => $before_map ? (int) $before_map : 0,
	);
};

// 1) Fake prefix → không tạo draft / mapping.
$fake_case = $run_case( 'fake_prefix', 'fake_prefix' );
$assert( 'draft_created' !== $fake_case['code'], 'fake_prefix_no_draft_code' );
$assert(
	in_array( $fake_case['code'], array( 'fake_provider_output' ), true )
	|| ( is_array( $fake_case['job'] ) && in_array( (string) ( $fake_case['job']['result_code'] ?? '' ), array( 'fake_provider_output' ), true ) ),
	'fake_prefix_quality_code'
);
$assert( 0 === $fake_case['en'] && 0 === $fake_case['draft'], 'fake_prefix_no_mapping_or_draft' );
echo 'job_fake_prefix=' . $fake_case['job_id'] . ' result=' . $fake_case['code']
	. ' msg=' . ( is_array( $fake_case['job'] ) ? (string) ( $fake_case['job']['error_message'] ?? '' ) : '' ) . PHP_EOL;

// 2) Identical output is allowed, including text already in English.
$verb_case = $run_case( 'verbatim', 'verbatim' );
$assert( 'draft_created' === $verb_case['code'], 'verbatim_creates_draft' );
$assert( $verb_case['en'] > 0 || $verb_case['draft'] > 0, 'verbatim_has_target' );
foreach ( array( 'EN: New translation', 'en:Hello', 'Hello [[t0]]EN: world[[t1]]' ) as $output ) {
	$segment = array( 'text' => 'Xin chào', 'placeholders' => str_contains( $output, '[[t0]]' ) ? array( '<b>', '</b>' ) : array() );
	$assert( 'fake_provider_output' === \Trans\TranslationQuality::check_segment( $segment, $output )['code'], 'reject_marker_' . $output );
}
echo 'job_verbatim=' . $verb_case['job_id'] . ' result=' . $verb_case['code']
	. ' msg=' . ( is_array( $verb_case['job'] ) ? (string) ( $verb_case['job']['error_message'] ?? '' ) : '' ) . PHP_EOL;

// 3) Bản Anh hợp lệ + 58Win.
$ok_case = $run_case( 'ok', 'ok' );
$assert( 'draft_created' === $ok_case['code'], 'ok_draft_created' );
$assert( $ok_case['en'] > 0 || $ok_case['draft'] > 0, 'ok_has_en' );
$draft_id = $ok_case['en'] > 0 ? $ok_case['en'] : $ok_case['draft'];
$draft    = get_post( $draft_id );
$assert( $draft instanceof WP_Post, 'ok_draft_post' );
$content = $draft instanceof WP_Post ? (string) $draft->post_content : '';
$assert( str_contains( $content, '[ux_image id="200"' ), 'ok_keeps_ux_image' );
$assert( str_contains( $content, '[section' ) && str_contains( $content, '[row' ) && str_contains( $content, '[col' ), 'ok_keeps_layout' );
$assert( str_contains( $content, '<strong>' ), 'ok_keeps_strong' );
$assert( str_contains( $content, '58Win' ) || str_contains( $content, '58WIN' ), 'ok_keeps_brand' );
$assert( ! str_contains( $content, \Trans\FakeProvider::MARKER ), 'ok_no_fake_marker' );
$assert( str_contains( $content, '[caption' ) && str_contains( $content, 'alt="' ), 'ok_caption_and_alt' );
$html = $draft instanceof WP_Post ? apply_filters( 'the_content', $content ) : '';
$assert( is_string( $html ) && '' !== $html, 'ok_render_non_empty' );
echo 'job_ok=' . $ok_case['job_id'] . ' draft=' . $draft_id . PHP_EOL;

// 4) Cache độc hại (EN: + nguồn) → miss, không ghi nếu API cũng lỗi.
$reset_jobs();
\Trans\SegmentCache::purge_written();
$poison_source = $mk_source( 'poison-' . wp_generate_password( 3, false ) );
$batch = \Trans\Segments::collect(
	(string) get_post( $poison_source )->post_title,
	(string) get_post( $poison_source )->post_excerpt,
	(string) get_post( $poison_source )->post_content
);
$assert( array() !== $batch, 'poison_has_segments' );
$seg = $batch[0];
$poison_post = get_post( $poison_source );
$doc = \Trans\TranslationContext::document( $batch, \Trans\TranslationContext::rank_math( (int) $poison_source ), $poison_post->post_type );
$key = \Trans\TranslationContext::cache_key( $seg, $doc );
\Trans\SegmentCache::put( $key, \Trans\FakeProvider::MARKER . $seg['text'] );
$GLOBALS['trans_qg_calls']     = array();
$GLOBALS['trans_qg_responder'] = $qg_echo_mode( 'fake_prefix' );
$queued = \Trans\Enqueue::attempt( $poison_source, $user_id );
$worked = \Trans\Worker::run( 1 );
$code   = (string) ( $worked[0]['code'] ?? '' );
$job    = \Trans\Jobs::job( (int) $queued['job_id'] );
$en     = function_exists( 'pll_get_post' ) ? (int) pll_get_post( $poison_source, 'en' ) : 0;
$assert( 'draft_created' !== $code, 'poison_cache_no_draft' );
$assert( 0 === $en, 'poison_cache_no_mapping' );
$assert(
	in_array( $code, array( 'fake_provider_output' ), true )
	|| ( is_array( $job ) && in_array( (string) ( $job['result_code'] ?? '' ), array( 'fake_provider_output' ), true ) ),
	'poison_cache_quality_fail'
);
echo 'job_poison=' . (int) $queued['job_id'] . ' result=' . $code . PHP_EOL;

// 5) Cờ Fake bật nhầm (env) nhưng không bootstrap → job live vẫn đi live; job fingerprint fake bị chặn.
$assert( ! \Trans\FakeProvider::enabled(), 'ops_fake_still_disabled' );
$reset_jobs();
$fake_job_source = $mk_source( 'fakejob-' . wp_generate_password( 3, false ) );
$row_id = \Trans\Jobs::ensure_target( 'page', $fake_job_source );
$queued_fake = \Trans\Jobs::queue(
	$row_id,
	\Trans\Fingerprint::of_source( get_post( $fake_job_source ) ),
	\Trans\FakeProvider::JOB_FINGERPRINT,
	false,
	array(
		'requested_by' => $user_id,
		'request_kind' => \Trans\Jobs::KIND_TRANSLATE,
	)
);
$job_id = is_array( $queued_fake ) ? (int) $queued_fake['id'] : 0;
$assert( $job_id > 0, 'inject_fake_fingerprint_job' );
$worked = \Trans\Worker::run( 1 );
$code   = (string) ( $worked[0]['code'] ?? '' );
$job    = \Trans\Jobs::job( $job_id );
$assert( 'fake_provider_blocked' === $code || ( is_array( $job ) && 'fake_provider_blocked' === (string) ( $job['result_code'] ?? '' ) ), 'fake_job_blocked_in_ops' );
$en = function_exists( 'pll_get_post' ) ? (int) pll_get_post( $fake_job_source, 'en' ) : 0;
$assert( 0 === $en, 'fake_job_no_mapping' );
echo 'job_fake_ops=' . $job_id . ' result=' . $code . PHP_EOL;

// 6) Nháp dở có đầu ra lỗi → resume bị chặn, không link.
$reset_jobs();
$resume_source = $mk_source( 'resume-' . wp_generate_password( 3, false ) );
$bad_draft     = $track_id(
	(int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => \Trans\FakeProvider::MARKER . 'TRANS_QG_FIXTURE resume',
			'post_content' => \Trans\FakeProvider::MARKER . 'Hướng dẫn xả kèo',
			'post_author'  => $user_id,
			'meta_input'   => array(
				'_trans_source_id' => $resume_source,
			),
		),
		true
	)
);
$row_id = \Trans\Jobs::ensure_target( 'page', $resume_source );
\Trans\Jobs::remember_draft( $row_id, $bad_draft );
$token  = \Trans\Jobs::token();
$queued_resume = \Trans\Jobs::queue(
	$row_id,
	\Trans\Fingerprint::of_source( get_post( $resume_source ) ),
	\Trans\Credentials::job_fingerprint(),
	false,
	array(
		'requested_by' => $user_id,
		'request_kind' => \Trans\Jobs::KIND_TRANSLATE,
	)
);
$resume_job_id = is_array( $queued_resume ) ? (int) $queued_resume['id'] : 0;
if ( $resume_job_id > 0 ) {
	global $wpdb;
	$wpdb->update(
		\Trans\Schema::jobs_table(),
		array( 'run_token' => $token ),
		array( 'id' => $resume_job_id ),
		array( '%s' ),
		array( '%d' )
	);
}
update_post_meta( $bad_draft, '_trans_run_token', $token );
$assert( $resume_job_id > 0, 'inject_resume_job' );
$worked = \Trans\Worker::run( 1 );
$code   = (string) ( $worked[0]['code'] ?? '' );
$job    = \Trans\Jobs::job( $resume_job_id );
$en     = function_exists( 'pll_get_post' ) ? (int) pll_get_post( $resume_source, 'en' ) : 0;
$assert( 'draft_created' !== $code, 'resume_bad_no_complete' );
$assert(
	in_array( $code, array( 'fake_provider_output' ), true )
	|| ( is_array( $job ) && in_array( (string) ( $job['result_code'] ?? '' ), array( 'fake_provider_output' ), true ) ),
	'resume_bad_quality_code'
);
$assert( 0 === $en, 'resume_bad_no_mapping' );
echo 'job_resume_bad=' . $resume_job_id . ' result=' . $code
	. ' msg=' . ( is_array( $job ) ? (string) ( $job['error_message'] ?? '' ) : '' ) . PHP_EOL;

echo ( 0 === $failures ? 'PASS quality-gate-runner' : 'FAIL quality-gate-runner count=' . $failures ) . PHP_EOL;
exit( 0 === $failures ? 0 : 1 );
