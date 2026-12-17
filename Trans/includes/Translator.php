<?php
/**
 * Dịch một bài qua Chat Completions rồi mới cho ghi.
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tra cache, gom theo token, rồi kiểm tra segment trước khi lưu.
 */
final class Translator {

	/**
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     title: string,
	 *     excerpt: string,
	 *     content: string,
	 *     prompt_tokens: int,
	 *     completion_tokens: int,
	 *     segments: int,
	 *     cache_hits: int,
	 *     http_requests: int,
	 *     warnings: list<string>
	 * }
	 */
	public static function translate_post( \WP_Post $post ): array {
		Schema::migrate();
		$fields = array(
			'title'   => (string) $post->post_title,
			'excerpt' => (string) $post->post_excerpt,
			'content' => (string) $post->post_content,
		);
		$batch  = Segments::collect( $fields['title'], $fields['excerpt'], $fields['content'] );
		$empty  = self::success( $fields['title'], $fields['excerpt'], $fields['content'], 0, 0, 0, 0, 0, array() );
		if ( array() === $batch ) {
			return $empty;
		}

		$resolved = array();
		$aliases  = array();
		$pending  = array();
		$seen     = array();
		$hits     = 0;
		foreach ( $batch as $segment ) {
			$key = SegmentCache::key( $segment['role'], $segment['context'], $segment['text'] );
			if ( isset( $seen[ $key ] ) ) {
				++$hits;
				if ( isset( $seen[ $key ]['cached'] ) ) {
					$resolved[ $segment['id'] ] = $seen[ $key ]['cached'];
				} else {
					$aliases[ $segment['id'] ] = $seen[ $key ]['id'];
				}
				continue;
			}
			$cached = SegmentCache::get( $key );
			if ( is_string( $cached ) ) {
				++$hits;
				$resolved[ $segment['id'] ] = $cached;
				$seen[ $key ]               = array( 'cached' => $cached );
				continue;
			}
			$segment['cache_key'] = $key;
			$pending[]            = $segment;
			$seen[ $key ]         = array( 'id' => $segment['id'] );
		}

		$prompt     = 0;
		$completion = 0;
		$requests   = 0;
		foreach ( self::chunks( $pending ) as $chunk ) {
			$glossary = Glossary::relevant( $chunk );
			$result   = ChatClient::translate( $chunk, $glossary );
			$prompt     += $result['prompt_tokens'];
			$completion += $result['completion_tokens'];
			$requests   += $result['requests'];
			if ( ! $result['ok'] ) {
				return self::failure( $result['code'], $result['message'], $prompt, $completion, count( $batch ), $hits, $requests );
			}
			foreach ( $chunk as $segment ) {
				if ( ! isset( $result['segments'][ $segment['id'] ] ) ) {
					return self::failure( 'missing_segment', __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
				}
				$model_text = $result['segments'][ $segment['id'] ];
				if ( null === Segments::restore( $model_text, $segment['placeholders'] ) ) {
					return self::failure( 'placeholder_changed', __( 'Placeholder trong kết quả dịch bị đổi. Chưa ghi đè bản đích.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
				}
				SegmentCache::put( $segment['cache_key'], $model_text );
				$resolved[ $segment['id'] ] = $model_text;
			}
		}

		foreach ( $aliases as $id => $leader ) {
			if ( ! isset( $resolved[ $leader ] ) ) {
				return self::failure( 'missing_segment', __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
			}
			$resolved[ $id ] = $resolved[ $leader ];
		}

		$applied = array();
		foreach ( $fields as $name => $value ) {
			$one = Segments::apply( $value, $name, $resolved );
			if ( ! $one['ok'] ) {
				$message = 'missing_segment' === $one['code']
					? __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' )
					: __( 'Placeholder trong kết quả dịch bị đổi. Chưa ghi đè bản đích.', 'trans' );
				return self::failure( $one['code'], $message, $prompt, $completion, count( $batch ), $hits, $requests );
			}
			$applied[ $name ] = $one['text'];
		}

		$warnings = array_merge( Glossary::warnings( $batch, $resolved ), FlatsomeShortcodes::warnings() );

		return self::success(
			$applied['title'],
			$applied['excerpt'],
			$applied['content'],
			$prompt,
			$completion,
			count( $batch ),
			$hits,
			$requests,
			$warnings
		);
	}

	/**
	 * Dịch chuỗi ngắn (nhãn menu, mô tả) — tái dùng cache/ChatClient hoặc FakeProvider.
	 *
	 * @param list<string> $texts
	 * @return array{ok: bool, code: string, message: string, texts: array<string, string>}
	 */
	public static function translate_plain_texts( array $texts ): array {
		Schema::migrate();
		$unique = array();
		foreach ( $texts as $text ) {
			if ( ! is_string( $text ) ) {
				continue;
			}
			$text = trim( $text );
			if ( '' === $text ) {
				continue;
			}
			$unique[ $text ] = $text;
		}
		$unique = array_values( $unique );
		if ( array() === $unique ) {
			return array(
				'ok'      => true,
				'code'    => 'ok',
				'message' => '',
				'texts'   => array(),
			);
		}

		if ( FakeProvider::enabled() ) {
			$out = array();
			foreach ( $unique as $text ) {
				$out[ $text ] = FakeProvider::translate( $text );
			}

			return array(
				'ok'      => true,
				'code'    => 'ok',
				'message' => '',
				'texts'   => $out,
			);
		}

		$block = Credentials::sending_block();
		if ( null !== $block ) {
			return array(
				'ok'      => false,
				'code'    => $block['code'],
				'message' => $block['message'],
				'texts'   => array(),
			);
		}

		$resolved = array();
		$pending  = array();
		$i        = 0;
		foreach ( $unique as $text ) {
			$key    = SegmentCache::key( 'menu_label', 'nav_menu', $text );
			$cached = SegmentCache::get( $key );
			if ( is_string( $cached ) ) {
				$resolved[ $text ] = $cached;
				continue;
			}
			$id = 'm' . $i;
			++$i;
			$pending[] = array(
				'id'        => $id,
				'text'      => $text,
				'role'      => 'menu_label',
				'context'   => 'nav_menu',
				'cache_key' => $key,
			);
		}

		$text_by_id = array();
		foreach ( $pending as $segment ) {
			$text_by_id[ $segment['id'] ] = $segment['text'];
		}

		foreach ( self::chunks( $pending ) as $chunk ) {
			$result = ChatClient::translate( $chunk, Glossary::relevant( $chunk ) );
			if ( ! $result['ok'] ) {
				return array(
					'ok'      => false,
					'code'    => $result['code'],
					'message' => $result['message'],
					'texts'   => array(),
				);
			}
			foreach ( $chunk as $segment ) {
				if ( ! isset( $result['segments'][ $segment['id'] ] ) ) {
					return array(
						'ok'      => false,
						'code'    => 'missing_segment',
						'message' => __( 'Thiếu segment trong kết quả dịch nhãn menu.', 'trans' ),
						'texts'   => array(),
					);
				}
				$model_text = $result['segments'][ $segment['id'] ];
				SegmentCache::put( $segment['cache_key'], $model_text );
				$resolved[ $segment['text'] ] = $model_text;
			}
		}

		return array(
			'ok'      => true,
			'code'    => 'ok',
			'message' => '',
			'texts'   => $resolved,
		);
	}

	/**
	 * @param list<array{id: string, text: string, context: string}> $pending
	 * @return list<list<array{id: string, text: string, context: string}>>
	 */
	private static function chunks( array $pending ): array {
		$limit = (int) apply_filters( 'trans_batch_token_limit', 1200 );
		$limit = max( 64, min( 8000, $limit ) );
		$chunks = array();
		$current = array();
		$tokens  = 0;
		foreach ( $pending as $segment ) {
			$cost = self::estimate( $segment['text'] ) + self::estimate( (string) $segment['context'] ) + 8;
			if ( array() !== $current && $tokens + $cost > $limit ) {
				$chunks[] = $current;
				$current  = array();
				$tokens   = 0;
			}
			$current[] = $segment;
			$tokens   += $cost;
		}
		if ( array() !== $current ) {
			$chunks[] = $current;
		}

		return $chunks;
	}

	private static function estimate( string $text ): int {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );

		return max( 1, (int) ceil( $length / 4 ) );
	}

	/**
	 * @param list<string> $warnings
	 * @return array{ok: bool, code: string, message: string, title: string, excerpt: string, content: string, prompt_tokens: int, completion_tokens: int, segments: int, cache_hits: int, http_requests: int, warnings: list<string>}
	 */
	private static function success( string $title, string $excerpt, string $content, int $prompt, int $completion, int $segments, int $hits, int $requests, array $warnings ): array {
		return array(
			'ok'                => true,
			'code'              => 'ok',
			'message'           => '',
			'title'             => $title,
			'excerpt'           => $excerpt,
			'content'           => $content,
			'prompt_tokens'     => $prompt,
			'completion_tokens' => $completion,
			'segments'          => $segments,
			'cache_hits'        => $hits,
			'http_requests'     => $requests,
			'warnings'          => $warnings,
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, title: string, excerpt: string, content: string, prompt_tokens: int, completion_tokens: int, segments: int, cache_hits: int, http_requests: int, warnings: list<string>}
	 */
	private static function failure( string $code, string $message, int $prompt, int $completion, int $segments, int $hits, int $requests ): array {
		return array(
			'ok'                => false,
			'code'              => $code,
			'message'           => $message,
			'title'             => '',
			'excerpt'           => '',
			'content'           => '',
			'prompt_tokens'     => $prompt,
			'completion_tokens' => $completion,
			'segments'          => $segments,
			'cache_hits'        => $hits,
			'http_requests'     => $requests,
			'warnings'          => array(),
		);
	}
}
