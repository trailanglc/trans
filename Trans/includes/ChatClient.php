<?php
/**
 * Client Chat Completions tương thích OpenAI.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POST JSON, không đi theo redirect, retry hữu hạn với lỗi tạm thời.
 */
final class ChatClient {

	public const SAMPLE = 'Xin chào.';

	private const ATTEMPTS = 3;

	/**
	 * @return array{models: list<string>, message: string}
	 */
	public static function list_models(): array {
		$block = Credentials::sending_block( false );
		if ( null !== $block ) {
			return array( 'models' => array(), 'message' => $block['message'] );
		}

		$url  = EndpointPolicy::models_url( Settings::stored_values()['base_url'] );
		$key  = Credentials::key();
		$last = array(
			'models'  => array(),
			'message' => __( 'Không tải được danh sách model. Anh có thể nhập model thủ công.', 'trans' ),
			'code'    => 'endpoint',
		);

		for ( $attempt = 1; $attempt <= self::ATTEMPTS; $attempt++ ) {
			$pace = RateLimiter::acquire();
			if ( null !== $pace ) { return array( 'models' => array(), 'message' => $pace['message'] ); }
			$response = wp_remote_get(
				$url,
				array(
					'timeout'             => self::timeout(),
					'redirection'         => 0,
					'limit_response_size' => 1000000,
					'headers'             => array(
						'Authorization' => 'Bearer ' . $key,
						'Accept'        => 'application/json',
					),
				)
			);
			$last = self::interpret_models( $response, $key );
			if ( 'rate_limit' === $last['code'] && RateLimiter::enabled() ) {
				RateLimiter::cooldown( $response );
				return array( 'models' => array(), 'message' => $last['message'] );
			}
			if ( 'ok' === $last['code'] || ! self::transient( $last['code'] ) || self::ATTEMPTS === $attempt ) {
				return array(
					'models'  => $last['models'],
					'message' => Credentials::redact( $last['message'] ),
				);
			}
			self::pause( self::delay( $response, $attempt ) );
		}

		return array(
			'models'  => array(),
			'message' => Credentials::redact( $last['message'] ),
		);
	}

	/**
	 * @param list<array{id: string, text: string}> $segments
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     segments: array<string, string>,
	 *     prompt_tokens: int,
	 *     completion_tokens: int,
	 *     requests: int
	 * }
	 */
	public static function translate( array $segments, array $glossary, array $document = array(), array $drafts = array(), bool $interface_labels = false ): array {
		$settings = Settings::stored_values();
		$outbound = array();
		foreach ( $segments as $segment ) {
			$outbound[] = array(
				'id'      => $segment['id'],
				'role'    => $segment['role'],
				'context' => $segment['context'],
				'text'    => $segment['text'],
			);
			if ( ! empty( $segment['paragraph_context'] ) ) { $outbound[ count( $outbound ) - 1 ]['paragraph_context'] = $segment['paragraph_context']; }
			if ( isset( $drafts[ $segment['id'] ] ) ) { $outbound[ count( $outbound ) - 1 ]['draft'] = $drafts[ $segment['id'] ]; }
		}
		$payload = array(
			'model'    => $settings['model'],
			'messages' => array(
				array(
					'role'    => 'system',
					'content' => $interface_labels
						? ( $drafts ? TranslationPrompt::INTERFACE_REVIEW : TranslationPrompt::INTERFACE_TRANSLATE )
						: ( $drafts ? TranslationPrompt::REVIEW : TranslationPrompt::TRANSLATE ),
				),
				array(
					'role'    => 'user',
					'content' => (string) wp_json_encode(
						array(
							'glossary' => $glossary,
							'document' => $document,
							'segments' => $outbound,
						)
					),
				),
			),
		);
		if ( EndpointPolicy::uses_json_object_mode( $settings['base_url'], $settings['model'] ) ) {
			$payload['response_format'] = array( 'type' => 'json_object' );
		}

		JobLog::note( array( 'model' => $settings['model'], 'json_mode' => isset( $payload['response_format'] ) ) );
		$result = self::send( $payload );
		if ( ! $result['ok'] ) {
			return self::failure( $result['code'], $result['message'], $result['prompt_tokens'], $result['completion_tokens'], $result['requests'] );
		}

		JobLog::note( array( 'phase' => 'decode_segments', 'response_bytes' => strlen( $result['content'] ), 'response_sha256' => hash( 'sha256', $result['content'] ) ) );
		$parsed = self::decode_segments( $result['content'] );
		if ( null === $parsed ) {
			$message = self::looks_truncated( $result['content'] )
				? __( 'Phản hồi JSON bị cắt hoặc không đủ. Chưa ghi đè bản đích.', 'trans' )
				: __( 'API trả về nội dung không phải JSON segment hợp lệ.', 'trans' );

			return self::failure( 'invalid_json', $message, $result['prompt_tokens'], $result['completion_tokens'], $result['requests'] );
		}

		JobLog::note( array( 'phase' => 'validate_segments', 'received_count' => count( $parsed ) ) );
		$mismatch = self::segment_id_mismatch( $parsed, $segments );
		if ( null !== $mismatch ) {
			return self::failure( $mismatch['code'], $mismatch['message'], $result['prompt_tokens'], $result['completion_tokens'], $result['requests'] );
		}

		// Review only structurally valid drafts. No recursive review and no cache write
		// until the caller validates the final result.
		if ( ! $drafts && 'high' === ( $settings['quality_mode'] ?? 'standard' )
			&& TranslationQuality::check_resolved( $segments, $parsed )['ok'] ) {
			$review = self::translate( $segments, $glossary, $document, $parsed, $interface_labels );
			$review['prompt_tokens'] += $result['prompt_tokens'];
			$review['completion_tokens'] += $result['completion_tokens'];
			$review['requests'] += $result['requests'];
			return $review;
		}

		return array(
			'ok'                 => true,
			'code'               => 'ok',
			'message'            => '',
			'segments'           => $parsed,
			'prompt_tokens'      => $result['prompt_tokens'],
			'completion_tokens'  => $result['completion_tokens'],
			'requests'           => $result['requests'],
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, prompt_tokens: int, completion_tokens: int}
	 */
	public static function probe(): array {
		$payload = array(
			'model'    => Settings::stored_values()['model'],
			'messages' => array(
				array(
					'role'    => 'system',
					'content' => 'Reply with a short English translation and nothing else.',
				),
				array(
					'role'    => 'user',
					'content' => self::SAMPLE,
				),
			),
		);
		$result = self::send( $payload );
		if ( ! $result['ok'] ) {
			return array(
				'ok'                => false,
				'code'              => $result['code'],
				'message'           => $result['message'],
				'prompt_tokens'     => $result['prompt_tokens'],
				'completion_tokens' => $result['completion_tokens'],
			);
		}
		if ( '' === trim( $result['content'] ) ) {
			return array(
				'ok'                => false,
				'code'              => 'invalid_json',
				'message'           => __( 'API không trả nội dung Chat Completions.', 'trans' ),
				'prompt_tokens'     => $result['prompt_tokens'],
				'completion_tokens' => $result['completion_tokens'],
			);
		}

		return array(
			'ok'                => true,
			'code'              => 'ok',
			'message'           => __( 'Kết nối Chat Completions thành công.', 'trans' ),
			'prompt_tokens'     => $result['prompt_tokens'],
			'completion_tokens' => $result['completion_tokens'],
		);
	}

	/**
	 * @param mixed $response
	 * @return array{models: list<string>, message: string, code: string}
	 */
	private static function interpret_models( $response, string $key ): array {
		$empty = static function ( string $code, string $message ): array {
			return array(
				'models'  => array(),
				'message' => $message,
				'code'    => $code,
			);
		};

		if ( is_wp_error( $response ) ) {
			$detail = Credentials::redact( $response->get_error_message() );
			if ( self::is_timeout_message( $detail ) ) {
				return $empty( 'timeout', __( 'Hết thời gian chờ khi tải danh sách model. Anh có thể nhập model thủ công.', 'trans' ) );
			}

			return $empty( 'endpoint', __( 'Không kết nối được endpoint danh sách model. Anh có thể nhập model thủ công.', 'trans' ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 300 && $status < 400 ) {
			return $empty( 'endpoint', __( 'Endpoint danh sách model trả redirect. Trans không đi theo redirect. Anh có thể nhập model thủ công.', 'trans' ) );
		}
		if ( 401 === $status || 403 === $status ) {
			return $empty( 'auth', __( 'API từ chối key hoặc quyền tải danh sách model. Anh có thể nhập model thủ công.', 'trans' ) );
		}
		if ( 404 === $status ) {
			return $empty( 'endpoint', __( 'Endpoint danh sách model không tồn tại. Anh có thể nhập model thủ công.', 'trans' ) );
		}
		if ( 405 === $status ) {
			return $empty( 'endpoint', __( 'Provider không cho tải danh sách model. Anh có thể nhập model thủ công.', 'trans' ) );
		}
		if ( 429 === $status ) {
			return $empty( 'rate_limit', __( 'API đang giới hạn tần suất khi tải danh sách model. Anh có thể nhập model thủ công.', 'trans' ) );
		}
		if ( 408 === $status || $status >= 500 ) {
			$code = 408 === $status ? 'timeout' : 'server';
			$text = 408 === $status
				? __( 'Hết thời gian chờ khi tải danh sách model. Anh có thể nhập model thủ công.', 'trans' )
				: __( 'API trả lỗi máy chủ khi tải danh sách model. Anh có thể nhập model thủ công.', 'trans' );

			return $empty( $code, $text );
		}
		if ( $status < 200 || $status >= 300 ) {
			return $empty( 'rejected', __( 'Không tải được danh sách model. Anh có thể nhập model thủ công.', 'trans' ) );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$rows = is_array( $body ) ? ( $body['data'] ?? null ) : null;
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) ) {
			return $empty( 'invalid_json', __( 'API trả danh sách model không đúng định dạng. Anh có thể nhập thủ công.', 'trans' ) );
		}

		$models = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'] ) || ! is_string( $row['id'] ) ) {
				continue;
			}
			$id = $row['id'];
			if ( ! Settings::is_valid_model( $id ) ) {
				continue;
			}
			if ( '' !== $key && false !== stripos( $id, $key ) ) {
				continue;
			}
			$models[] = $id;
		}
		$models = array_values( array_unique( $models ) );
		sort( $models, SORT_STRING );

		return array(
			'models'  => $models,
			'code'    => 'ok',
			'message' => array() === $models
				? __( 'Danh sách không có model hợp lệ. Anh có thể nhập thủ công.', 'trans' )
				: __( 'Đã tải danh sách. Chọn gợi ý hoặc tự nhập, sau đó lưu cấu hình.', 'trans' ),
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     content: string,
	 *     prompt_tokens: int,
	 *     completion_tokens: int,
	 *     prompt_tokens_known: bool,
	 *     completion_tokens_known: bool,
	 *     requests: int
	 * }
	 */
	private static function send( array $payload ): array {
		$settings = Settings::stored_values();
		$block    = Credentials::sending_block();
		if ( null !== $block ) {
			$failed             = self::transport_failure( $block['code'], $block['message'] );
			$failed['requests'] = 0;

			return $failed;
		}

		$url      = EndpointPolicy::completions_url( $settings['base_url'] );
		$key      = Credentials::key();
		$last     = self::transport_failure( 'endpoint', __( 'Không gửi được request.', 'trans' ) );
		$requests = 0;

		for ( $attempt = 1; $attempt <= self::ATTEMPTS; $attempt++ ) {
			if ( ! Worker::renew_claims() ) {
				return self::transport_failure( 'lost_claim', __( 'Tác vụ đã mất quyền xử lý.', 'trans' ) ) + array( 'requests' => $requests );
			}
			$pace = RateLimiter::acquire();
			if ( null !== $pace ) { return self::transport_failure( $pace['code'], $pace['message'] ) + array( 'requests' => $requests ); }
			if ( ! Worker::renew_claims() ) { return self::transport_failure( 'lost_claim', __( 'Tác vụ đã mất quyền xử lý.', 'trans' ) ) + array( 'requests' => $requests ); }
			// Gate + reservation trước mỗi attempt (kể cả retry). Không mở transaction qua HTTP.
			$gate = BatchBudget::before_http( $payload );
			if ( ! $gate['ok'] ) {
				$failed             = self::transport_failure( $gate['code'], $gate['message'] );
				$failed['requests'] = $requests;

				return $failed;
			}
			$attempt_id = (string) $gate['attempt_id'];

			++$requests;
			$response = null;
			$started = microtime( true );
			try {
				$response = wp_remote_post(
					$url,
					array(
						'timeout'             => self::timeout(),
						'redirection'         => 0,
						'limit_response_size' => 1000000,
						'headers'             => array(
							'Authorization' => 'Bearer ' . $key,
							'Content-Type'  => 'application/json',
							'Accept'        => 'application/json',
						),
						'body'                => wp_json_encode( $payload ),
					)
				);
			} catch ( \Throwable $e ) {
				$crash = self::transport_failure( 'crash_after_send', __( 'Crash sau khi có thể đã gửi request. Kết quả chưa xác định.', 'trans' ) );
				JobLog::http( $attempt, 0, 'crash_after_send', $started );
				$crash['requests'] = $requests;
				BatchBudget::after_http( $attempt_id, $crash );

				return $crash;
			}

			$last             = self::interpret( $response );
			JobLog::http( $attempt, is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ), $last['code'], $started, $last );
			$last['requests'] = $requests;
			BatchBudget::after_http( $attempt_id, $last );
			if ( 'rate_limit' === $last['code'] && RateLimiter::enabled() ) {
				RateLimiter::cooldown( $response );
				return $last;
			}

			if ( $last['ok'] || ! self::transient( $last['code'] ) || self::ATTEMPTS === $attempt ) {
				return $last;
			}
			self::pause( self::delay( $response, $attempt ) );
		}

		return $last;
	}

	/**
	 * @param mixed $response
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     content: string,
	 *     prompt_tokens: int,
	 *     completion_tokens: int,
	 *     prompt_tokens_known: bool,
	 *     completion_tokens_known: bool
	 * }
	 */
	private static function interpret( $response ): array {
		if ( is_wp_error( $response ) ) {
			$message = Credentials::redact( $response->get_error_message() );
			$code    = self::is_timeout_message( $message ) ? 'timeout' : 'endpoint';
			if ( 'timeout' === $code ) {
				$message = __( 'Hết thời gian chờ. Chi phí có thể đã phát sinh nhưng chưa xác định.', 'trans' );
			} else {
				$message = __( 'Không kết nối được endpoint.', 'trans' );
			}

			return self::transport_failure( $code, $message );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 300 && $status < 400 ) {
			return self::transport_failure( 'endpoint', __( 'Endpoint trả redirect. Trans không đi theo redirect.', 'trans' ) );
		}
		if ( 401 === $status || 403 === $status ) {
			$error = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$blob  = strtolower( (string) wp_json_encode( is_array( $error ) ? ( $error['error'] ?? '' ) : '' ) );
			if ( str_contains( $blob, 'quota' ) || str_contains( $blob, 'insufficient_user_quota' ) ) {
				return self::transport_failure( 'rejected', __( 'API hết hạn mức. Model đã lưu vẫn giữ nguyên.', 'trans' ) );
			}

			return self::transport_failure( 'auth', __( 'API từ chối key hoặc quyền truy cập.', 'trans' ) );
		}
		if ( 429 === $status ) {
			return self::transport_failure( 'rate_limit', __( 'API đang giới hạn tần suất (429).', 'trans' ) );
		}
		if ( 408 === $status ) {
			return self::transport_failure( 'timeout', __( 'Hết thời gian chờ. Chi phí có thể đã phát sinh nhưng chưa xác định.', 'trans' ) );
		}
		if ( $status >= 500 ) {
			return self::transport_failure( 'server', __( 'API trả lỗi máy chủ.', 'trans' ) );
		}

		$raw = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );
		if ( ! is_array( $body ) ) {
			JobLog::note( array( 'phase' => 'http_json' ) + ( json_last_error()
				? JsonDiagnostic::inspect( $raw )
				: array( 'reason' => 'invalid_envelope', 'path' => '$', 'actual' => get_debug_type( $body ) ) ) );
			return self::transport_failure( 'invalid_json', __( 'API không trả JSON.', 'trans' ) );
		}
		if ( $status >= 400 ) {
			return self::transport_failure( self::error_code( $status, $body ), self::error_message( $status, $body ) );
		}

		$finish = $body['choices'][0]['finish_reason'] ?? null;
		JobLog::note( array( 'finish_reason' => in_array( $finish, array( 'length', 'stop', 'content_filter', 'tool_calls', 'function_call' ), true ) ? $finish : 'unknown' ) );
		$content = $body['choices'][0]['message']['content'] ?? null;
		if ( ! is_string( $content ) ) {
			JobLog::note( array( 'phase' => 'http_json', 'reason' => 'invalid_content', 'path' => '$.choices[0].message.content', 'actual' => get_debug_type( $content ), 'expected' => 'string' ) );
			return self::transport_failure( 'invalid_json', __( 'JSON thiếu nội dung Chat Completions.', 'trans' ) );
		}

		$usage          = isset( $body['usage'] ) && is_array( $body['usage'] ) ? $body['usage'] : null;
		$prompt_known   = is_array( $usage ) && array_key_exists( 'prompt_tokens', $usage );
		$completion_known = is_array( $usage ) && array_key_exists( 'completion_tokens', $usage );

		// A provider can return parseable but incomplete JSON when generation is interrupted.
		$interrupted = in_array( $finish, array( 'length', 'content_filter', 'tool_calls', 'function_call' ), true );
		if ( $interrupted ) {
			JobLog::note( array( 'phase' => 'http_json', 'reason' => 'generation_interrupted' ) );
		}
		return array(
			'ok'                       => ! $interrupted,
			'code'                     => $interrupted ? 'invalid_json' : 'ok',
			'message'                  => $interrupted ? __( 'API kết thúc sinh bản dịch trước khi hoàn tất. Chưa ghi bản đích.', 'trans' ) : '',
			'content'                  => $content,
			'prompt_tokens'            => $prompt_known ? (int) $usage['prompt_tokens'] : 0,
			'completion_tokens'        => $completion_known ? (int) $usage['completion_tokens'] : 0,
			'prompt_tokens_known'      => $prompt_known,
			'completion_tokens_known'  => $completion_known,
		);
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private static function error_code( int $status, array $body ): string {
		$blob = strtolower( (string) wp_json_encode( $body['error'] ?? '' ) );
		if ( str_contains( $blob, 'response_format' ) ) {
			return 'response_format';
		}
		if ( str_contains( $blob, 'model' ) ) {
			return 'model';
		}
		if ( 404 === $status ) {
			return 'endpoint';
		}

		return 'rejected';
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private static function error_message( int $status, array $body ): string {
		$code = self::error_code( $status, $body );
		if ( 'response_format' === $code ) {
			return __( 'Endpoint hoặc model không chấp nhận response_format JSON object. Không gửi lại request.', 'trans' );
		}
		if ( 'model' === $code ) {
			return __( 'Model không dùng được với endpoint này.', 'trans' );
		}
		if ( 404 === $status ) {
			return __( 'Endpoint Chat Completions không tồn tại.', 'trans' );
		}

		return __( 'Endpoint từ chối yêu cầu.', 'trans' );
	}

	/**
	 * @return array<string, string>|null
	 */
	private static function decode_segments( string $content ): ?array {
		$json = trim( $content );
		if ( str_starts_with( $json, '```' ) ) {
			$json = preg_replace( '/^```(?:json)?\s*|\s*```$/', '', $json ) ?? $json;
		}
		$start = strpos( $json, '{' );
		$end   = strrpos( $json, '}' );
		if ( false === $start || false === $end || $end < $start ) {
			json_decode( $json );
			JobLog::note( json_last_error() ? JsonDiagnostic::inspect( $json ) : array( 'reason' => 'no_complete_json_object' ) );
			return null;
		}
		$decoded = json_decode( substr( $json, $start, $end - $start + 1 ), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['segments'] ) || ! is_array( $decoded['segments'] ) ) {
			if ( json_last_error() ) {
				// Include the tail after the last nested brace to locate truncated strings.
				JobLog::note( array( 'scope' => 'from_first_brace' ) + JsonDiagnostic::inspect( substr( $json, $start ) ) );
			} else {
				JobLog::note( array( 'reason' => 'missing_or_invalid_segments_array', 'path' => '$.segments', 'expected' => 'array',
					'actual' => array_key_exists( 'segments', $decoded ) ? get_debug_type( $decoded['segments'] ) : 'missing' ) );
			}
			return null;
		}

		$mapped = array();
		$first = array();
		foreach ( $decoded['segments'] as $segment ) {
			if ( ! is_array( $segment ) || ! isset( $segment['id'], $segment['text'] ) || ! is_string( $segment['id'] ) || ! is_string( $segment['text'] ) ) {
				$field = is_string( $segment['id'] ?? null ) ? 'text' : 'id';
				JobLog::note( array( 'reason' => 'invalid_id_or_text', 'row' => count( $mapped ) + 1,
					'path' => '$.segments[' . count( $mapped ) . ']' . ( is_array( $segment ) ? '.' . $field : '' ),
					'expected' => is_array( $segment ) ? 'string' : 'object',
					'actual' => ! is_array( $segment ) ? get_debug_type( $segment ) : ( array_key_exists( $field, $segment ) ? get_debug_type( $segment[ $field ] ) : 'missing' ) ) );
				return null;
			}
			if ( isset( $mapped[ $segment['id'] ] ) ) {
				JobLog::note( array( 'reason' => 'duplicate_id', 'first_row' => $first[ $segment['id'] ], 'row' => count( $mapped ) + 1 ) );
				return null;
			}
			$first[ $segment['id'] ] = count( $mapped ) + 1;
			$mapped[ $segment['id'] ] = $segment['text'];
		}

		return $mapped;
	}

	/**
	 * @param array<string, string>                 $parsed
	 * @param list<array{id: string, text: string}> $segments
	 * @return array{code: string, message: string}|null
	 */
	private static function segment_id_mismatch( array $parsed, array $segments ): ?array {
		$expected = array();
		foreach ( $segments as $segment ) {
			$expected[ $segment['id'] ] = true;
		}
		foreach ( $expected as $id => $unused ) {
			unset( $unused );
			if ( ! isset( $parsed[ $id ] ) ) {
				JobLog::note( array( 'reason' => 'missing_id', 'segment_id' => $id ) );
				return array(
					'code'    => 'missing_segment',
					'message' => __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ),
				);
			}
		}
		foreach ( $parsed as $id => $unused ) {
			unset( $unused );
			if ( ! isset( $expected[ $id ] ) ) {
				JobLog::note( array( 'reason' => 'unexpected_id', 'row' => array_search( $id, array_keys( $parsed ), true ) + 1 ) );
				return array(
					'code'    => 'invalid_json',
					'message' => __( 'Kết quả dịch có ID thừa hoặc không khớp. Chưa ghi đè bản đích.', 'trans' ),
				);
			}
		}

		return null;
	}

	private static function looks_truncated( string $content ): bool {
		$trim = trim( $content );
		if ( '' === $trim ) {
			return true;
		}
		if ( str_starts_with( $trim, '{' ) && ! str_ends_with( $trim, '}' ) ) {
			return true;
		}
		if ( str_starts_with( $trim, '{' ) && str_ends_with( $trim, '}' ) && null === json_decode( $trim, true ) && JSON_ERROR_NONE !== json_last_error() ) {
			return true;
		}

		return false;
	}

	private static function transient( string $code ): bool {
		return in_array( $code, array( 'rate_limit', 'timeout', 'server' ), true );
	}

	private static function is_timeout_message( string $message ): bool {
		$lower = strtolower( $message );

		return str_contains( $lower, 'timed out' ) || str_contains( $lower, 'timeout' ) || str_contains( $lower, 'curl error 28' );
	}

	/**
	 * @param mixed $response
	 */
	private static function delay( $response, int $attempt ): int {
		if ( is_array( $response ) ) {
			$header = wp_remote_retrieve_header( $response, 'retry-after' );
			if ( is_string( $header ) && ctype_digit( trim( $header ) ) ) {
				return min( 30, (int) trim( $header ) );
			}
			if ( is_string( $header ) && '' !== trim( $header ) ) {
				$stamp = strtotime( $header );
				if ( false !== $stamp ) {
					return min( 30, max( 0, $stamp - time() ) );
				}
			}
		}

		return min( 4, $attempt );
	}

	private static function pause( int $seconds ): void {
		$seconds = (int) apply_filters( 'trans_http_retry_sleep', $seconds );
		if ( $seconds > 0 ) {
			sleep( min( 30, $seconds ) );
		}
	}

	private static function timeout(): int {
		$timeout = (int) apply_filters( 'trans_http_timeout', 20 );

		return max( 1, min( 60, $timeout ) );
	}

	/**
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     content: string,
	 *     prompt_tokens: int,
	 *     completion_tokens: int,
	 *     prompt_tokens_known: bool,
	 *     completion_tokens_known: bool
	 * }
	 */
	private static function transport_failure( string $code, string $message ): array {
		return array(
			'ok'                      => false,
			'code'                    => $code,
			'message'                 => Credentials::redact( $message ),
			'content'                 => '',
			'prompt_tokens'           => 0,
			'completion_tokens'       => 0,
			'prompt_tokens_known'     => false,
			'completion_tokens_known' => false,
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, segments: array<string, string>, prompt_tokens: int, completion_tokens: int, requests: int}
	 */
	private static function failure( string $code, string $message, int $prompt, int $completion, int $requests ): array {
		return array(
			'ok'                => false,
			'code'              => $code,
			'message'           => $message,
			'segments'          => array(),
			'prompt_tokens'     => $prompt,
			'completion_tokens' => $completion,
			'requests'          => $requests,
		);
	}
}
