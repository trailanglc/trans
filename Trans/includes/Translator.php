<?php
/**
 * Dịch một bài qua Chat Completions rồi mới cho ghi.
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
 * Tra cache, gom theo token, rồi kiểm tra segment trước khi lưu.
 */
final class Translator {

	public const MODE_LIVE = 'live';
	public const MODE_FAKE = 'fake';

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
	 *     warnings: list<string>,
	 *     attachment_alts: array<int, string>,
	 *     mode: string
	 * }
	 */
	public static function translate_post( \WP_Post $post, string $mode = self::MODE_LIVE, bool $fresh = false ): array {
		$fields = array(
			'title'   => (string) $post->post_title,
			'excerpt' => (string) $post->post_excerpt,
			'content' => (string) $post->post_content,
		);
		$media  = ImageAlt::collect_media_segments( $post );
		return self::translate_fields( $fields, $media, $mode, $fresh );
	}

	/** Shared structural pipeline for posts and taxonomy descriptions. */
	public static function translate_fields( array $fields, array $media = array( 'segments' => array(), 'map' => array() ), string $mode = self::MODE_LIVE, bool $fresh = false ): array {
		$mode = self::MODE_FAKE === $mode ? self::MODE_FAKE : self::MODE_LIVE;
		if ( self::MODE_FAKE === $mode && ! FakeProvider::enabled() ) {
			return self::failure(
				'fake_provider_blocked',
				__( 'Job FakeProvider nhưng worker vận hành không cho phép FakeProvider. Không ghi nháp.', 'trans' ),
				0,
				0,
				0,
				0,
				0
			);
		}

		Schema::migrate();
		$batch  = array_merge(
			Segments::collect( $fields['title'], $fields['excerpt'], $fields['content'] ),
			$media['segments']
		);
		$empty  = self::success( $fields['title'], $fields['excerpt'], $fields['content'], 0, 0, 0, 0, 0, array(), array(), $mode );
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
				if ( isset( $seen[ $key ]['cached'] ) ) {
					++$hits;
					$resolved[ $segment['id'] ] = $seen[ $key ]['cached'];
				} else {
					$aliases[ $segment['id'] ] = $seen[ $key ]['id'];
				}
				continue;
			}
			$cached = $fresh ? null : SegmentCache::get( $key );
			if ( is_string( $cached ) ) {
				$quality = TranslationQuality::check_segment( $segment, $cached, $mode );
				if ( $quality['ok'] ) {
					++$hits;
					$resolved[ $segment['id'] ] = $cached;
					$seen[ $key ]               = array( 'cached' => $cached );
					continue;
				}
				// Cache cũ không đạt kiểm tra → coi như miss, không dùng.
				JobLog::note( array( 'cache_rejected' => array( 'segment_id' => $segment['id'], 'code' => $quality['code'] ) ) );
			}
			$segment['cache_key'] = $key;
			$pending[]            = $segment;
			$seen[ $key ]         = array( 'id' => $segment['id'] );
		}

		$prompt     = 0;
		$completion = 0;
		$requests   = 0;

		if ( self::MODE_FAKE === $mode ) {
			foreach ( $pending as $segment ) {
				$model_text = self::fake_translate_segment( (string) $segment['text'] );
				$quality    = TranslationQuality::check_segment( $segment, $model_text, $mode );
				if ( ! $quality['ok'] ) {
					return self::failure( $quality['code'], $quality['message'], $prompt, $completion, count( $batch ), $hits, $requests );
				}
				if ( ! $fresh ) {
					SegmentCache::put( $segment['cache_key'], $model_text );
				}
				$resolved[ $segment['id'] ] = $model_text;
			}
		} else {
			foreach ( self::chunks( $pending ) as $index => $chunk ) {
				JobLog::start_chunk( $index + 1, $chunk );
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
						return self::failure( TranslationQuality::MISSING, __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
					}
					$model_text = $result['segments'][ $segment['id'] ];
					$quality    = TranslationQuality::check_segment( $segment, $model_text, $mode );
					if ( ! $quality['ok'] ) {
						JobLog::note( array( 'segment_id' => $segment['id'], 'origin' => 'api' ) );
						if ( TranslationQuality::PLACEHOLDER === $quality['code'] ) {
							JobLog::placeholder( $segment, $model_text, 'api' );
						}
						return self::failure( $quality['code'], $quality['message'], $prompt, $completion, count( $batch ), $hits, $requests );
					}
					if ( ! $fresh ) {
						SegmentCache::put( $segment['cache_key'], $model_text );
					}
					$resolved[ $segment['id'] ] = $model_text;
				}
			}
		}

		JobLog::note( array( 'phase' => 'reassembly' ) );
		foreach ( $aliases as $id => $leader ) {
			if ( ! isset( $resolved[ $leader ] ) ) {
				return self::failure( TranslationQuality::MISSING, __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
			}
			$resolved[ $id ] = $resolved[ $leader ];
		}

		$quality = TranslationQuality::check_resolved( $batch, $resolved, $mode );
		if ( ! $quality['ok'] ) {
			return self::failure( $quality['code'], $quality['message'], $prompt, $completion, count( $batch ), $hits, $requests );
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

		$attachment_alts = array();
		foreach ( $media['map'] as $segment_id => $attachment_id ) {
			if ( ! isset( $resolved[ $segment_id ] ) ) {
				return self::failure( TranslationQuality::MISSING, __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ), $prompt, $completion, count( $batch ), $hits, $requests );
			}
			$attachment_alts[ (int) $attachment_id ] = ImageAlt::format_plain( (string) $resolved[ $segment_id ] );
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
			$warnings,
			$attachment_alts,
			$mode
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
				$seg = array(
					'id'           => 'cache',
					'text'         => $text,
					'placeholders' => array(),
				);
				if ( TranslationQuality::check_segment( $seg, $cached, self::MODE_LIVE )['ok'] ) {
					$resolved[ $text ] = $cached;
					continue;
				}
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
				$quality    = TranslationQuality::check_segment(
					array(
						'id'           => $segment['id'],
						'text'         => $segment['text'],
						'placeholders' => array(),
					),
					$model_text,
					self::MODE_LIVE
				);
				if ( ! $quality['ok'] ) {
					return array(
						'ok'      => false,
						'code'    => $quality['code'],
						'message' => $quality['message'],
						'texts'   => array(),
					);
				}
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
	 * Fake: chỉ gắn MARKER lên phần chữ giữa placeholder (giống ClassicHtml/Flatsome).
	 */
	private static function fake_translate_segment( string $text ): string {
		$parts = preg_split( '/(\[\[t\d+\]\])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) || array() === $parts ) {
			return FakeProvider::translate( $text );
		}
		$out = '';
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			if ( 1 === preg_match( '/^\[\[t\d+\]\]$/', $part ) ) {
				$out .= $part;
				continue;
			}
			if ( '' === trim( $part ) ) {
				$out .= $part;
				continue;
			}
			if ( 1 === preg_match( '/^(\s*)(\S(?:.*\S)?)(\s*)$/s', $part, $matches ) ) {
				$out .= $matches[1] . FakeProvider::translate( $matches[2] ) . $matches[3];
				continue;
			}
			$out .= FakeProvider::translate( $part );
		}

		return $out;
	}

	/**
	 * @param list<string>       $warnings
	 * @param array<int, string> $attachment_alts
	 * @return array{ok: bool, code: string, message: string, title: string, excerpt: string, content: string, prompt_tokens: int, completion_tokens: int, segments: int, cache_hits: int, http_requests: int, warnings: list<string>, attachment_alts: array<int, string>, mode: string}
	 */
	private static function success( string $title, string $excerpt, string $content, int $prompt, int $completion, int $segments, int $hits, int $requests, array $warnings, array $attachment_alts = array(), string $mode = self::MODE_LIVE ): array {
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
			'attachment_alts'   => $attachment_alts,
			'mode'              => $mode,
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, title: string, excerpt: string, content: string, prompt_tokens: int, completion_tokens: int, segments: int, cache_hits: int, http_requests: int, warnings: list<string>, attachment_alts: array<int, string>, mode: string}
	 */
	private static function failure( string $code, string $message, int $prompt, int $completion, int $segments, int $hits, int $requests ): array {
		JobLog::note( array( 'prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'segments' => $segments, 'cache_hits' => $hits, 'http_requests' => $requests ) );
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
			'attachment_alts'   => array(),
			'mode'              => '',
		);
	}
}
