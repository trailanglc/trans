<?php
/**
 * Dịch meta Rank Math đã xác minh trên staging.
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
 * Khóa Rank Math tham chiếu. Từ m3.api.4: dịch lẻ và proposal không dịch/ghi SEO —
 * biên tập viên nhập tay trên bản Anh. translate_for_post giữ cho tương thích test cũ / Bulk sau này.
 */
final class RankMath {

	public const KEYS = array(
		'rank_math_title',
		'rank_math_description',
		'rank_math_focus_keyword',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
	);

	/**
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     values: array<string, string>,
	 *     prompt_tokens: int,
	 *     completion_tokens: int,
	 *     segments: int,
	 *     cache_hits: int,
	 *     http_requests: int,
	 *     warnings: list<string>
	 * }
	 */
	public static function translate_for_post( int $source_id, bool $term = false, bool $fresh = false, ?string $mode = null, array $document = array() ): array {
		$mode = $mode ?? ( FakeProvider::enabled() ? Translator::MODE_FAKE : Translator::MODE_LIVE );
		$fields = array();
		foreach ( self::KEYS as $key ) {
			$value = $term ? get_term_meta( $source_id, $key, true ) : get_post_meta( $source_id, $key, true );
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			$fields[ $key ] = $value;
		}
		if ( array() === $fields ) {
			return self::empty_ok();
		}

		$batch = array();
		$index = 0;
		foreach ( $fields as $key => $value ) {
			$held    = self::hold_placeholders( $value );
			$id      = 'seo-' . $index;
			$batch[] = array(
				'id'           => $id,
				'text'         => $held['text'],
				'placeholders' => $held['placeholders'],
				'role'         => self::role_for( $key ),
				'context'      => 'rank_math',
			);
			++$index;
		}

		$resolved = array();
		$aliases  = array();
		$pending  = array();
		$seen     = array();
		$hits     = 0;
		foreach ( $batch as $segment ) {
			$cache_key = TranslationContext::cache_key( $segment, $document );
			if ( isset( $seen[ $cache_key ] ) ) {
				++$hits;
				if ( isset( $seen[ $cache_key ]['cached'] ) ) {
					$resolved[ $segment['id'] ] = $seen[ $cache_key ]['cached'];
				} else {
					$aliases[ $segment['id'] ] = $seen[ $cache_key ]['id'];
				}
				continue;
			}
			$cached = $fresh ? null : SegmentCache::get( $cache_key );
			if ( is_string( $cached ) && TranslationQuality::check_segment( $segment, $cached, $mode )['ok'] ) {
				++$hits;
				$resolved[ $segment['id'] ] = $cached;
				$seen[ $cache_key ]         = array( 'cached' => $cached );
				continue;
			}
			$segment['cache_key'] = $cache_key;
			$pending[]            = $segment;
			$seen[ $cache_key ]   = array( 'id' => $segment['id'] );
		}

		$prompt     = 0;
		$completion = 0;
		$requests   = 0;
		if ( array() !== $pending ) {
			if ( Translator::MODE_FAKE === $mode ) {
				foreach ( $pending as $segment ) {
					$translated = FakeProvider::translate( $segment['text'] );
					if ( ! $fresh && ! $term ) { SegmentCache::put( $segment['cache_key'], $translated ); }
					$resolved[ $segment['id'] ] = $translated;
				}
			} else {
				$glossary = Glossary::relevant( $pending );
				$result   = ChatClient::translate( $pending, $glossary, $document );
				$prompt     = $result['prompt_tokens'];
				$completion = $result['completion_tokens'];
				$requests   = $result['requests'];
				if ( ! $result['ok'] ) {
					return array(
						'ok'                => false,
						'code'              => $result['code'],
						'message'           => $result['message'],
						'values'            => array(),
						'prompt_tokens'     => $prompt,
						'completion_tokens' => $completion,
						'segments'          => count( $batch ),
						'cache_hits'        => $hits,
						'http_requests'     => $requests,
						'warnings'          => array(),
					);
				}
				foreach ( $pending as $segment ) {
					if ( ! isset( $result['segments'][ $segment['id'] ] ) ) {
						return self::fail( 'missing_segment', __( 'Thiếu segment SEO trong kết quả dịch.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
					}
					$model_text = $result['segments'][ $segment['id'] ];
					if ( ! TranslationQuality::check_segment( $segment, $model_text, $mode )['ok'] ) {
					JobLog::placeholder( $segment, $model_text, 'rank_math' );
						return self::fail( 'placeholder_changed', __( 'Placeholder SEO bị đổi sau dịch.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
					}
					if ( ! $fresh ) { SegmentCache::put( $segment['cache_key'], $model_text ); }
					$resolved[ $segment['id'] ] = $model_text;
				}
			}
		}

		foreach ( $aliases as $id => $leader ) {
			if ( ! isset( $resolved[ $leader ] ) ) {
				return self::fail( 'missing_segment', __( 'Thiếu segment SEO trong kết quả dịch.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
			}
			$resolved[ $id ] = $resolved[ $leader ];
		}

		$values = array();
		$index  = 0;
		foreach ( $fields as $key => $unused ) {
			$id = 'seo-' . $index;
			unset( $unused );
			$restored = Segments::restore( $resolved[ $id ], $batch[ $index ]['placeholders'] );
			if ( null === $restored ) {
				return self::fail( 'placeholder_changed', __( 'Placeholder SEO bị đổi sau dịch.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
			}
			if ( 'rank_math_focus_keyword' === $key && ! empty( $document['preferred_terms'] ) ) {
				$map = array_column( $document['preferred_terms'], 'translation', 'source' );
				$keywords = array_map( 'trim', explode( ',', $fields[ $key ] ) );
				$mapped = array();
				foreach ( $keywords as $keyword ) {
					if ( ! isset( $map[ $keyword ] ) ) { $mapped = array(); break; }
					$mapped[] = $map[ $keyword ];
				}
				if ( $mapped ) {
					$consistent = implode( ', ', $mapped );
					if ( TranslationQuality::check_segment( array( 'text' => $fields[ $key ] ), $consistent, $mode )['ok'] ) { $restored = $consistent; }
				}
			}
			$values[ $key ] = $restored;
			++$index;
		}

		return array(
			'ok'                => true,
			'code'              => 'ok',
			'message'           => '',
			'values'            => $values,
			'prompt_tokens'     => $prompt,
			'completion_tokens' => $completion,
			'segments'          => count( $batch ),
			'cache_hits'        => $hits,
			'http_requests'     => $requests,
			'warnings'          => array(),
		);
	}

	/**
	 * @param array<string, string> $values
	 */
	public static function write( int $target_id, array $values ): void {
		foreach ( $values as $key => $value ) {
			if ( ! in_array( $key, self::KEYS, true ) || ! is_string( $value ) ) {
				continue;
			}
			update_post_meta( $target_id, $key, $value );
		}
	}

	private static function role_for( string $key ): string {
		if ( str_contains( $key, 'description' ) ) {
			return 'seo_description';
		}
		if ( str_contains( $key, 'focus_keyword' ) ) {
			return 'seo_keyword';
		}

		return 'seo_title';
	}

	/**
	 * @return array{text: string, placeholders: list<string>}
	 */
	private static function hold_placeholders( string $value ): array {
		$tokens = array();
		$text   = preg_replace_callback(
			'/%[a-z0-9_]+%/i',
			static function ( array $matches ) use ( &$tokens ): string {
				$tokens[] = $matches[0];

				return '[[t' . ( count( $tokens ) - 1 ) . ']]';
			},
			$value
		);

		return array(
			'text'         => is_string( $text ) ? $text : $value,
			'placeholders' => $tokens,
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, values: array<string, string>, prompt_tokens: int, completion_tokens: int, segments: int, cache_hits: int, http_requests: int, warnings: list<string>}
	 */
	private static function empty_ok(): array {
		return array(
			'ok'                => true,
			'code'              => 'ok',
			'message'           => '',
			'values'            => array(),
			'prompt_tokens'     => 0,
			'completion_tokens' => 0,
			'segments'          => 0,
			'cache_hits'        => 0,
			'http_requests'     => 0,
			'warnings'          => array(),
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, values: array<string, string>, prompt_tokens: int, completion_tokens: int, segments: int, cache_hits: int, http_requests: int, warnings: list<string>}
	 */
	private static function fail( string $code, string $message, int $prompt, int $completion, int $segments, int $hits, int $requests ): array {
		return array(
			'ok'                => false,
			'code'              => $code,
			'message'           => $message,
			'values'            => array(),
			'prompt_tokens'     => $prompt,
			'completion_tokens' => $completion,
			'segments'          => $segments,
			'cache_hits'        => $hits,
			'http_requests'     => $requests,
			'warnings'          => array(),
		);
	}
}
