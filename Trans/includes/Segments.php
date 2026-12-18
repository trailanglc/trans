<?php
/**
 * Tách đoạn Classic Editor và giữ placeholder cho markup.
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
 * Gom câu trong một khối, không gửi thẻ, shortcode hay script đi dịch.
 */
final class Segments {

	/**
	 * @param array<string, string> $translated
	 * @return array{ok: bool, code: string, text: string}
	 */
	public static function apply( string $input, string $field, array $translated ): array {
		$plan = self::plan( $input, $field );
		foreach ( $plan['segments'] as $index => $segment ) {
			$id = $segment['id'];
			if ( ! isset( $translated[ $id ] ) ) {
				return array(
					'ok'   => false,
					'code' => 'missing_segment',
					'text' => '',
				);
			}
			$restored = self::restore( $translated[ $id ], $segment['placeholders'] );
			if ( null === $restored ) {
				JobLog::placeholder( $segment, $translated[ $id ], 'reassembly' );
				return array(
					'ok'   => false,
					'code' => 'placeholder_changed',
					'text' => '',
				);
			}
			$context = (string) ( $segment['context'] ?? '' );
			if ( 'caption_attr' === $context ) {
				$restored = CaptionShortcode::format_assignment( $restored );
			} elseif ( 'caption_body' === $context ) {
				$restored = CaptionShortcode::format_body( $restored );
			} elseif ( 'img_alt' === $context ) {
				$restored = ImageAlt::escape_attr( $restored, '"' );
			} elseif ( str_starts_with( $context, 'shortcode_attr:' ) ) {
				$restored = FlatsomeShortcodes::format_text_attr( $restored, $segment['quote'] );
			}
			$plan['segments'][ $index ]['replacement'] = $restored;
		}

		$output = '';
		$index  = 0;
		foreach ( $plan['parts'] as $part ) {
			if ( 'raw' === $part['type'] ) {
				$output .= $part['value'];
				continue;
			}
			$output .= $plan['segments'][ $index ]['replacement'];
			++$index;
		}

		return array(
			'ok'   => true,
			'code' => 'ok',
			'text' => $output,
		);
	}

	/**
	 * @return list<array{id: string, text: string, placeholders: list<string>, role: string, context: string}>
	 */
	public static function collect( string $title, string $excerpt, string $content ): array {
		FlatsomeShortcodes::reset_warnings();
		$batch = array();
		foreach ( array( 'title' => $title, 'excerpt' => $excerpt, 'content' => $content ) as $field => $value ) {
			foreach ( self::plan( $value, $field )['segments'] as $segment ) {
				$batch[] = $segment;
			}
		}

		return $batch;
	}

	/**
	 * @param list<string> $placeholders
	 */
	public static function restore( string $text, array $placeholders ): ?string {
		if ( str_contains( $text, '<' ) || str_contains( $text, '>' ) ) {
			return null;
		}

		$expected = array();
		foreach ( $placeholders as $index => $unused ) {
			$expected[] = '[[t' . $index . ']]';
			unset( $unused );
		}
		$found = array();
		if ( preg_match_all( '/\[\[t\d+\]\]/', $text, $matches ) ) {
			$found = $matches[0];
		}
		if ( $expected !== $found || str_contains( str_replace( $found, '', $text ), '[[t' ) ) {
			return null;
		}

		return self::expand( $text, $placeholders );
	}

	private static function expand( string $text, array $holders ): string {
		return preg_replace_callback(
			'/\[\[t(\d+)\]\]/',
			static fn( array $m ): string => $holders[ (int) $m[1] ] ?? $m[0],
			$text
		) ?? $text;
	}

	/**
	 * @return array{parts: list<array{type: string, value: string}>, segments: list<array{id: string, text: string, placeholders: list<string>, role: string, context: string}>}
	 */
	private static function plan( string $input, string $field ): array {
		$parts      = array();
		$segments   = array();
		$buffer     = '';
		$holders    = array();
		$sequence   = 0;
		$raw        = '';
		$block      = '';
		$section    = '';

		$flush_raw = static function () use ( &$raw, &$parts ): void {
			if ( '' === $raw ) {
				return;
			}
			$parts[] = array(
				'type'  => 'raw',
				'value' => $raw,
			);
			$raw = '';
		};
		$flush_segment = static function () use ( &$buffer, &$holders, &$parts, &$segments, &$sequence, &$raw, &$block, &$section, $field, $flush_raw ): void {
			$flush_raw();
			if ( '' === $buffer ) {
				return;
			}
			if ( '' === trim( preg_replace( '/\[\[t\d+\]\]/', '', $buffer ) ?? '' ) ) {
				$plain = self::expand( $buffer, $holders );
				$parts[] = array(
					'type'  => 'raw',
					'value' => $plain,
				);
				$buffer  = '';
				$holders = array();
				return;
			}

			$shape = self::shape( $field, $block, $section );
			$split = $shape['split'] ? self::split_sentences( $buffer ) : array(
				'pieces'   => array(
					array(
						'text' => $buffer,
						'gap'  => '',
					),
				),
				'trailing' => '',
			);
			// Keep reconstructable sentence boundaries, but provide surrounding paragraph meaning.
			$paragraph_context = count( $split['pieces'] ) > 1 ? mb_substr( Glossary::visible( $buffer ), 0, 700, 'UTF-8' ) : '';
			foreach ( $split['pieces'] as $piece ) {
				if ( '' === trim( preg_replace( '/\[\[t\d+\]\]/', '', $piece['text'] ) ?? '' ) ) {
					$parts[] = array(
						'type'  => 'raw',
						'value' => $piece['gap'] . self::expand( $piece['text'], $holders ),
					);
					continue;
				}
				if ( '' !== $piece['gap'] ) {
					$parts[] = array(
						'type'  => 'raw',
						'value' => $piece['gap'],
					);
				}
				// Tách khoảng trắng đầu/cuối khỏi segment (giống ClassicHtml::translate_text).
				$lead  = '';
				$core  = $piece['text'];
				$trail = '';
				if ( 1 === preg_match( '/^(\s*)(\S(?:.*\S)?)(\s*)$/s', $piece['text'], $wm ) ) {
					$lead  = $wm[1];
					$core  = $wm[2];
					$trail = $wm[3];
				}
				if ( '' !== $lead ) {
					$parts[] = array(
						'type'  => 'raw',
						'value' => $lead,
					);
				}
				$local       = self::localize( $core, $holders );
				$id          = $field . '-' . $sequence;
				$segments[]  = array(
					'id'           => $id,
					'text'         => $local['text'],
					'placeholders' => $local['placeholders'],
					'role'         => $shape['role'],
					'context'      => $shape['context'],
					'paragraph_context' => $paragraph_context,
				);
				$parts[]     = array(
					'type'  => 'segment',
					'value' => $id,
				);
				++$sequence;
				if ( '' !== $trail ) {
					$parts[] = array(
						'type'  => 'raw',
						'value' => $trail,
					);
				}
			}
			if ( '' !== $split['trailing'] ) {
				$parts[] = array(
					'type'  => 'raw',
					'value' => $split['trailing'],
				);
			}
			if ( 'heading' === $shape['role'] ) {
				$section = Glossary::visible( $buffer );
			}
			$buffer  = '';
			$holders = array();
		};

		foreach ( self::tokens( $input ) as $token ) {
			if ( 'raw' === $token['kind'] ) {
				$flush_segment();
				$raw .= $token['value'];
				continue;
			}
			if ( 'attribute' === $token['kind'] ) {
				$flush_segment();
				$flush_raw();
				$id = $field . '-' . $sequence++;
				$segments[] = array(
					'id' => $id,
					'text' => $token['value'],
					'placeholders' => array(),
					'role' => 'body',
					'context' => $token['context'],
					'quote' => $token['quote'],
				);
				$parts[] = array( 'type' => 'segment', 'value' => $id );
				continue;
			}
			if ( 'text' === $token['kind'] ) {
				$flush_raw();
				// URLs and email addresses are data, not text to translate.
				$buffer .= preg_replace_callback(
					'~https?://[^\s<>"\']+|[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}~i',
					static function ( array $match ) use ( &$holders ): string {
						$value = rtrim( $match[0], '.,!?;:)' );
						$holders[] = $value;
						return '[[t' . ( count( $holders ) - 1 ) . ']]' . substr( $match[0], strlen( $value ) );
					},
					$token['value']
				) ?? $token['value'];
				continue;
			}
			$value = $token['value'];
			if ( self::is_boundary( $value ) ) {
				$closing = 1 === preg_match( '/^<\s*\//', $value ) || 1 === preg_match( '/^\[\/(?:caption|wp_caption)\]/i', $value );
				$flush_segment();
				if ( $closing ) {
					$block = '';
					$raw  .= $value;
				} elseif ( 1 === preg_match( '/^\[(?:caption|wp_caption)\b/i', $value ) ) {
					$block = 'caption';
					$assignment = CaptionShortcode::split_assignment( $value );
					if ( null !== $assignment ) {
						$raw .= $assignment['prefix'];
						$flush_raw();
						$id = $field . '-' . $sequence++;
						$segments[] = array(
							'id' => $id,
							'text' => $assignment['text'],
							'placeholders' => array(),
							'role' => 'body',
							'context' => 'caption_attr',
						);
						$parts[] = array( 'type' => 'segment', 'value' => $id );
						$raw .= $assignment['suffix'];
					} else {
						$raw .= $value;
					}
				} elseif ( 1 === preg_match( '/^<\s*(h[1-6]|p|li|blockquote|td|th|figcaption|div)\b/i', $value, $matches ) ) {
					$block = strtolower( $matches[1] );
					$raw  .= $value;
				} else {
					$block = '';
					$raw  .= $value;
				}
				continue;
			}
			// <img>: tách alt có chữ thành segment; giữ src/srcset/class/size/media ID.
			if ( 1 === preg_match( '/^<img\b/i', $value ) ) {
				$flush_segment();
				foreach ( ImageAlt::split_tag( $value ) as $piece ) {
					if ( 'raw' === $piece['type'] ) {
						$raw .= (string) ( $piece['value'] ?? '' );
						continue;
					}
					$flush_raw();
					$id         = $field . '-' . $sequence;
					$segments[] = array(
						'id'           => $id,
						'text'         => (string) ( $piece['text'] ?? '' ),
						'placeholders' => array(),
						'role'         => 'body',
						'context'      => 'img_alt',
					);
					$parts[] = array(
						'type'  => 'segment',
						'value' => $id,
					);
					++$sequence;
				}
				continue;
			}
			// Trong [caption]: <a> giữ raw để chữ chú thích thành segment riêng.
			if ( 'caption' === $block && 1 === preg_match( '/^<\/?a\b/i', $value ) ) {
				$flush_segment();
				$raw .= $value;
				continue;
			}
			$flush_raw();
			$holders[] = $value;
			$buffer   .= '[[t' . ( count( $holders ) - 1 ) . ']]';
		}
		$flush_segment();
		$flush_raw();

		return array(
			'parts'    => $parts,
			'segments' => $segments,
		);
	}

	/**
	 * @return array{role: string, context: string, split: bool}
	 */
	private static function shape( string $field, string $block, string $section ): array {
		if ( 'title' === $field ) {
			return array(
				'role'    => 'title',
				'context' => '',
				'split'   => false,
			);
		}
		if ( 'excerpt' === $field ) {
			return array(
				'role'    => 'excerpt',
				'context' => 'excerpt',
				'split'   => true,
			);
		}
		if ( 1 === preg_match( '/^h[1-6]$/', $block ) ) {
			return array(
				'role'    => 'heading',
				'context' => $block,
				'split'   => false,
			);
		}
		if ( 'caption' === $block ) {
			return array(
				'role'    => 'body',
				'context' => 'caption_body',
				'split'   => true,
			);
		}

		return array(
			'role'    => 'body',
			'context' => $section,
			'split'   => true,
		);
	}

	/**
	 * @param list<string> $holders
	 * @return array{text: string, placeholders: list<string>}
	 */
	private static function localize( string $piece, array $holders ): array {
		$local = array();
		$text  = preg_replace_callback(
			'/\[\[t(\d+)\]\]/',
			static function ( array $matches ) use ( $holders, &$local ): string {
				$local[] = $holders[ (int) $matches[1] ] ?? '';

				return '[[t' . ( count( $local ) - 1 ) . ']]';
			},
			$piece
		);

		return array(
			'text'         => is_string( $text ) ? $text : $piece,
			'placeholders' => $local,
		);
	}

	/**
	 * @return array{pieces: list<array{text: string, gap: string}>, trailing: string}
	 */
	private static function split_sentences( string $text ): array {
		$pieces = array();
		$start  = 0;
		$length = strlen( $text );
		$gap    = '';
		if ( ! preg_match_all( '/\[\[t\d+\]\]|…|\.{3}|[.!?]/u', $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			return array(
				'pieces'   => array(
					array(
						'text' => $text,
						'gap'  => '',
					),
				),
				'trailing' => '',
			);
		}

		foreach ( $matches[0] as $match ) {
			$token  = $match[0];
			$offset = $match[1];
			if ( str_starts_with( $token, '[[' ) ) {
				continue;
			}
			if ( '.' === $token && $offset > 0 && ctype_digit( $text[ $offset - 1 ] ) ) {
				continue;
			}
			$after = $offset + strlen( $token );
			$rest  = substr( $text, $after );
			if ( '' !== $rest && 1 !== preg_match( '/^\s/u', $rest ) ) {
				continue;
			}
			$pieces[] = array(
				'text' => substr( $text, $start, $after - $start ),
				'gap'  => $gap,
			);
			$gap   = '';
			$start = $after;
			if ( 1 === preg_match( '/^\s+/u', $rest, $space ) ) {
				$gap    = $space[0];
				$start += strlen( $space[0] );
			}
		}

		if ( $start < $length ) {
			$tail = substr( $text, $start );
			if ( '' !== trim( $tail ) ) {
				$pieces[] = array(
					'text' => $tail,
					'gap'  => $gap,
				);
				$gap = '';
			}
		}
		if ( array() === $pieces ) {
			return array(
				'pieces'   => array(
					array(
						'text' => $text,
						'gap'  => '',
					),
				),
				'trailing' => '',
			);
		}

		return array(
			'pieces'   => $pieces,
			'trailing' => $gap,
		);
	}

	/**
	 * @return list<array{kind: string, value: string}>
	 */
	private static function tokens( string $input ): array {
		$tokens = FlatsomeShortcodes::tokenize( $input );
		foreach ( FlatsomeShortcodes::warnings() as $warning ) {
			/**
			 * Cảnh báo shortcode chưa hỗ trợ trong lần tách segment gần nhất.
			 *
			 * @param string $warning Thông báo đã dịch.
			 */
			do_action( 'trans_segment_warning', $warning );
		}

		return $tokens;
	}

	private static function read_special( string $input, int $offset ): ?string {
		if ( ! isset( $input[ $offset ] ) ) {
			return null;
		}
		if ( '[' === $input[ $offset ] ) {
			$pattern = '/^\\[(\\[?)([A-Za-z][\\w-]*)(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)(\\]?)/s';
			if ( 1 === preg_match( $pattern, substr( $input, $offset ), $matches ) && '' !== $matches[0] ) {
				return $matches[0];
			}

			return null;
		}
		if ( '<' !== $input[ $offset ] ) {
			return null;
		}
		$length = strlen( $input );
		if ( 0 === substr_compare( $input, '<!--', $offset, 4 ) ) {
			$end = strpos( $input, '-->', $offset + 4 );

			return false === $end ? substr( $input, $offset ) : substr( $input, $offset, $end + 3 - $offset );
		}
		if ( 1 === preg_match( '/^<(script|style|pre|code|textarea|template|xmp)\b/i', substr( $input, $offset ), $matches ) ) {
			if ( 1 !== preg_match( '~</' . preg_quote( $matches[1], '~' ) . '\s*>~i', $input, $end, PREG_OFFSET_CAPTURE, $offset + strlen( $matches[0] ) ) ) {
				return substr( $input, $offset );
			}
			return substr( $input, $offset, $end[0][1] + strlen( $end[0][0] ) - $offset );
		}
		$index = $offset + 1;
		$quote = '';
		while ( $index < $length ) {
			$char = $input[ $index ];
			if ( '' !== $quote ) {
				if ( $char === $quote ) {
					$quote = '';
				}
				++$index;
				continue;
			}
			if ( '"' === $char || "'" === $char ) {
				$quote = $char;
				++$index;
				continue;
			}
			if ( '>' === $char ) {
				return substr( $input, $offset, $index + 1 - $offset );
			}
			++$index;
		}

		return substr( $input, $offset );
	}

	private static function next_special( string $input, int $offset ): int {
		$next = strlen( $input );
		foreach ( array( '<', '[' ) as $needle ) {
			$found = strpos( $input, $needle, $offset );
			if ( false !== $found && $found < $next ) {
				$next = $found;
			}
		}

		return $next;
	}

	private static function is_boundary( string $value ): bool {
		if ( str_starts_with( $value, '<!--' ) || 1 === preg_match( '/^<(script|style|pre|code|textarea|template|xmp)\b/i', $value ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^\[\/?(?:caption|wp_caption)(?:\b|\])/i', $value ) ) {
			return true;
		}

		return 1 === preg_match( '/^<\s*\/?\s*(?:p|div|h[1-6]|li|ul|ol|table|thead|tbody|tfoot|tr|td|th|blockquote|section|article|figure|figcaption|header|footer|hr|main|nav)\b/i', $value );
	}
}
