<?php
/**
 * Shortcode Flatsome: dịch chữ hiển thị, giữ layout và cảnh báo phần lạ.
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
 * Tokenizer shortcode lồng nhau cho Segments và FakeProvider.
 */
final class FlatsomeShortcodes {

	/**
	 * Thuộc tính chữ theo thẻ đã kiểm thử trên staging.
	 *
	 * @var array<string, list<string>>
	 */
	private const TEXT_ATTRS = array(
		'title'          => array( 'text', 'link_text' ),
		'button'         => array( 'text' ),
		'accordion'      => array( 'title' ),
		'accordion-item' => array( 'title' ),
		'featured_box'   => array( 'title' ),
		'tab'            => array( 'title' ),
		'follow'         => array( 'title' ),
	);

	/**
	 * Thẻ bọc layout: mở/đóng giữ nguyên, nội dung bên trong được tách tiếp.
	 *
	 * @var list<string>
	 */
	private const WRAPPERS = array(
		'section',
		'row',
		'col',
		'col_grid',
		'ux_banner',
		'ux_banner_grid',
		'text_box',
		'ux_slider',
		'ux_text',
		'ux_gallery',
		'accordion',
		'accordion-item',
		'tabgroup',
		'tab',
		'featured_box',
		'message_box',
		'page_header',
		// WP [caption]/[wp_caption]: giữ id/align/width/class/img; dịch chữ thân + attr.
		'caption',
		'wp_caption',
	);

	/**
	 * Thẻ thường đứng một mình, không có [/tag].
	 *
	 * @var list<string>
	 */
	private const VOID = array(
		'title',
		'button',
		'block',
		'ux_image',
		'ux_hotspot',
		'gap',
		'divider',
		'blog_posts',
		'follow',
		'trans_language_switcher',
	);

	/** @var list<string> */
	private static array $warnings = array();

	public static function reset_warnings(): void {
		self::$warnings = array();
	}

	/**
	 * @return list<string>
	 */
	public static function warnings(): array {
		return array_values( array_unique( self::$warnings ) );
	}

	/**
	 * @return list<string>
	 */
	public static function supported_tags(): array {
		$tags = array_values( array_unique( array_merge( array_keys( self::TEXT_ATTRS ), self::WRAPPERS, array( 'block', 'title', 'button', 'trans_language_switcher' ) ) ) );
		sort( $tags );

		return $tags;
	}

	/**
	 * @param callable(string): string $translate
	 */
	public static function translate( string $input, callable $translate ): string {
		$output      = '';
		$in_caption  = false;
		foreach ( self::tokenize( $input ) as $token ) {
			if ( 'raw' === $token['kind'] ) {
				$output .= $token['value'];
				continue;
			}
			if ( 'attribute' === $token['kind'] ) {
				$output .= self::format_text_attr( $translate( $token['value'] ), $token['quote'] );
				continue;
			}
			if ( 'text' === $token['kind'] ) {
				$text = ClassicHtml::translate_plain( $token['value'], $translate );
				$output .= $in_caption ? CaptionShortcode::format_body( $text ) : $text;
				continue;
			}
			$value = $token['value'];
			if ( 1 === preg_match( '/^\[(?:caption|wp_caption)\b/i', $value ) ) {
				$in_caption = true;
				$output    .= self::translate_caption_attr( $value, $translate );
				continue;
			}
			if ( 1 === preg_match( '/^\[\/(?:caption|wp_caption)\]/i', $value ) ) {
				$in_caption = false;
				$output    .= $value;
				continue;
			}
			if ( 1 === preg_match( '/^<img\b/i', $value ) ) {
				$output .= ImageAlt::translate_tag( $value, $translate );
				continue;
			}
			$output .= $value;
		}

		return $output;
	}

	public static function format_text_attr( string $value, string $quote ): string {
		$value = str_replace( array( "\0", "\r", "\n", "\t" ), array( '', ' ', ' ', ' ' ), $value );
		return strtr( $value, array(
			'&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '[' => '&#91;', ']' => '&#93;',
			$quote => '"' === $quote ? '&quot;' : '&#39;',
		) );
	}

	/**
	 * Dịch caption="..." trên thẻ mở [caption]/[wp_caption]; quote lại an toàn.
	 *
	 * @param callable(string): string $translate
	 */
	public static function translate_caption_attr( string $opaque, callable $translate ): string {
		return CaptionShortcode::translate_open_attr( $opaque, $translate );
	}

	/**
	 * @return list<array{kind: string, value: string}>
	 */
	public static function tokenize( string $input ): array {
		return self::walk( $input );
	}

	/**
	 * @return list<array{kind: string, value: string}>
	 */
	private static function walk( string $input ): array {
		$length = strlen( $input );
		$offset = 0;
		$tokens = array();

		while ( $offset < $length ) {
			if ( '<' === $input[ $offset ] ) {
				$markup = self::read_markup( $input, $offset );
				if ( null !== $markup ) {
					$tokens[] = array(
						'kind'  => 'opaque',
						'value' => $markup,
					);
					$offset  += strlen( $markup );
					continue;
				}
			}

			if ( '[' === $input[ $offset ] ) {
				$short = self::read_shortcode( $input, $offset );
				if ( null !== $short ) {
					foreach ( $short['tokens'] as $token ) {
						$tokens[] = $token;
					}
					$offset += $short['length'];
					continue;
				}
			}

			$next     = self::next_special( $input, $offset + 1 );
			$tokens[] = array(
				'kind'  => 'text',
				'value' => substr( $input, $offset, $next - $offset ),
			);
			$offset   = $next;
		}

		return $tokens;
	}

	/**
	 * @return array{tokens: list<array{kind: string, value: string}>, length: int}|null
	 */
	private static function read_shortcode( string $input, int $offset ): ?array {
		if ( 1 !== preg_match( '/^\[(\[?)([A-Za-z][\w-]*)(?![\w-])/', substr( $input, $offset ), $matches ) ) {
			return null;
		}

		$tag        = $matches[2];
		$open_start = $offset;
		$cursor     = $offset + strlen( $matches[0] );
		$attrs_raw  = '';
		$quote      = '';
		$length     = strlen( $input );
		$self_close = false;

		while ( $cursor < $length ) {
			$char = $input[ $cursor ];
			if ( '' !== $quote ) {
				$attrs_raw .= $char;
				if ( $char === $quote ) {
					$quote = '';
				}
				++$cursor;
				continue;
			}
			if ( '"' === $char || "'" === $char ) {
				$quote      = $char;
				$attrs_raw .= $char;
				++$cursor;
				continue;
			}
			if ( '/' === $char && isset( $input[ $cursor + 1 ] ) && ']' === $input[ $cursor + 1 ] ) {
				$self_close = true;
				$cursor    += 2;
				break;
			}
			if ( ']' === $char ) {
				++$cursor;
				break;
			}
			$attrs_raw .= $char;
			++$cursor;
		}

		$open_tag = substr( $input, $open_start, $cursor - $open_start );
		$lower    = strtolower( $tag );
		if ( '' !== $quote || ! str_ends_with( $open_tag, ']' ) || '[' === $matches[1] ) {
			if ( '[' === $matches[1] && isset( $input[ $cursor ] ) && ']' === $input[ $cursor ] ) {
				$open_tag .= ']';
			}
			return array( 'tokens' => array( array( 'kind' => 'raw', 'value' => $open_tag ) ), 'length' => strlen( $open_tag ) );
		}

		if ( in_array( $lower, array( 'block', 'trans_language_switcher' ), true ) ) {
			return array(
				'tokens' => array(
					array(
						'kind'  => 'opaque',
						'value' => $open_tag,
					),
				),
				'length' => strlen( $open_tag ),
			);
		}

		$known = isset( self::TEXT_ATTRS[ $lower ] ) || in_array( $lower, self::WRAPPERS, true ) || in_array( $lower, self::VOID, true );
		if ( ! $known ) {
			$full = self::consume_unknown( $input, $open_start, $cursor, $tag, $self_close || in_array( $lower, self::VOID, true ) );
			self::$warnings[] = sprintf(
				/* translators: %s: shortcode tag. */
				__( 'Shortcode chưa hỗ trợ: [%s]. Giữ nguyên để người duyệt kiểm tra.', 'trans' ),
				$tag
			);

			return array(
				'tokens' => array(
					array(
						'kind'  => 'raw',
						'value' => $full['value'],
					),
				),
				'length' => $full['length'],
			);
		}

		$void   = $self_close || in_array( $lower, self::VOID, true );
		$tokens = self::open_tokens( $tag, $attrs_raw, $self_close );
		$used   = $cursor - $open_start;
		if ( $void ) {
			return array(
				'tokens' => $tokens,
				'length' => $used,
			);
		}

		$close = self::find_close( $input, $cursor, $tag );
		if ( null === $close ) {
			// Không nuốt phần còn lại: nhiều shortcode Flatsome viết dạng tự đóng.
			return array(
				'tokens' => self::open_tokens( $tag, $attrs_raw, $self_close ),
				'length' => $used,
			);
		}

		$inner = substr( $input, $cursor, $close['content_end'] - $cursor );
		foreach ( self::walk( $inner ) as $token ) {
			$tokens[] = $token;
		}
		$tokens[] = array(
			'kind'  => in_array( $lower, array( 'caption', 'wp_caption' ), true ) ? 'opaque' : 'raw',
			'value' => $close['close_tag'],
		);

		return array(
			'tokens' => $tokens,
			'length' => ( $close['close_end'] - $open_start ),
		);
	}

	/**
	 * @return list<array{kind: string, value: string}>
	 */
	private static function open_tokens( string $tag, string $attrs_raw, bool $self_close ): array {
		$lower = strtolower( $tag );
		$attrs = self::TEXT_ATTRS[ $lower ] ?? array();
		if ( array() === $attrs ) {
			$suffix = $self_close ? '/]' : ']';

			return array(
				array(
					'kind'  => in_array( $lower, array( 'caption', 'wp_caption' ), true ) ? 'opaque' : 'raw',
					'value' => '[' . $tag . $attrs_raw . $suffix,
				),
			);
		}

		$parts  = self::split_attrs( $attrs_raw, $attrs );
		$tokens = array();
		$buffer = '[' . $tag;
		foreach ( $parts as $part ) {
			if ( 'raw' === $part['type'] ) {
				$buffer .= $part['value'];
				continue;
			}
			if ( '' !== $buffer ) {
				$tokens[] = array(
					'kind'  => 'raw',
					'value' => $buffer,
				);
				$buffer = '';
			}
			$tokens[] = array(
				'kind'  => 'raw',
				'value' => $part['prefix'],
			);
			$tokens[] = array(
				'kind'  => 'attribute',
				'value' => html_entity_decode( $part['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'context' => 'shortcode_attr:' . $lower . '.' . strtolower( $part['key'] ),
				'quote' => $part['suffix'],
			);
			$tokens[] = array(
				'kind'  => 'raw',
				'value' => $part['suffix'],
			);
		}
		$buffer .= $self_close ? '/]' : ']';
		$tokens[] = array(
			'kind'  => 'raw',
			'value' => $buffer,
		);

		return $tokens;
	}

	/**
	 * @param list<string> $text_keys
	 * @return list<array{type: string, value?: string, prefix?: string, text?: string, suffix?: string}>
	 */
	private static function split_attrs( string $attrs_raw, array $text_keys ): array {
		$parts  = array();
		$length = strlen( $attrs_raw );
		$offset = 0;
		$raw    = '';
		while ( $offset < $length ) {
			// Read complete attributes (including unquoted or boolean attributes) before looking at the next key.
			$pattern = <<<'REGEX'
/\G\s+([^\s=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s]+)))?/
REGEX;
			if ( 1 !== preg_match( $pattern, $attrs_raw, $matches, PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE, $offset ) ) {
				$raw .= substr( $attrs_raw, $offset );
				break;
			}
			$key = $matches[1][0];
			$consumed = strlen( $matches[0][0] );
			$quoted = null !== $matches[2][0] || null !== $matches[3][0];
			$quote = null !== $matches[2][0] ? '"' : "'";
			$value = $matches[2][0] ?? $matches[3][0] ?? '';
			$prefix = $quoted ? substr( $attrs_raw, $offset, ($matches[2][0] !== null ? $matches[2][1] : $matches[3][1]) - $offset ) : '';

			if ( $quoted && in_array( strtolower( $key ), $text_keys, true ) && '' !== trim( $value ) ) {
				if ( '' !== $raw ) {
					$parts[] = array(
						'type'  => 'raw',
						'value' => $raw,
					);
					$raw = '';
				}
				$parts[] = array(
					'type'   => 'text',
					'prefix' => $prefix,
					'key'    => $key,
					'text'   => $value,
					'suffix' => $quote,
				);
			} else {
				$raw .= substr( $attrs_raw, $offset, $consumed );
			}
			$offset += $consumed;
		}
		if ( '' !== $raw ) {
			$parts[] = array(
				'type'  => 'raw',
				'value' => $raw,
			);
		}

		return $parts;
	}

	/**
	 * @return array{content_end: int, close_tag: string, close_end: int}|null
	 */
	private static function find_close( string $input, int $offset, string $tag ): ?array {
		$length = strlen( $input );
		$depth  = 1;
		$cursor = $offset;
		$open  = '/^\[' . preg_quote( $tag, '/' ) . '(?=[\s\/\]])/i';
		$close = '/^\[\/' . preg_quote( $tag, '/' ) . '\s*\]/i';

		while ( $cursor < $length ) {
			if ( '<' === $input[ $cursor ] ) {
				$markup = self::read_markup( $input, $cursor );
				if ( null !== $markup ) {
					$cursor += strlen( $markup );
					continue;
				}
			}
			if ( '[' !== $input[ $cursor ] ) {
				++$cursor;
				continue;
			}
			$slice = substr( $input, $cursor );
			// Escaped shortcode notation is literal, not a nesting boundary.
			if ( str_starts_with( $slice, '[[' ) ) {
				$end = strpos( $slice, ']]' );
				if ( false !== $end ) {
					$cursor += $end + 2;
					continue;
				}
			}
			if ( 1 === preg_match( $close, $slice, $matches ) ) {
				--$depth;
				if ( 0 === $depth ) {
					return array(
						'content_end' => $cursor,
						'close_tag'   => $matches[0],
						'close_end'   => $cursor + strlen( $matches[0] ),
					);
				}
				$cursor += strlen( $matches[0] );
				continue;
			}
			// Skip complete opening tags, respecting quoted attributes and explicit self-closes.
			if ( 1 === preg_match( '/^\[[A-Za-z][\w-]*(?=[\s\/\]])(?:[^"\'\]]|"[^"]*"|\'[^\']*\')*\]/s', $slice, $opening ) ) {
				if ( 1 === preg_match( $open, $slice ) && ! str_ends_with( $opening[0], '/]' ) ) {
					++$depth;
				}
				$cursor += strlen( $opening[0] );
				continue;
			}
			++$cursor;
		}

		return null;
	}

	/**
	 * @return array{value: string, length: int}
	 */
	private static function consume_unknown( string $input, int $open_start, int $after_open, string $tag, bool $self_close ): array {
		if ( $self_close ) {
			$value = substr( $input, $open_start, $after_open - $open_start );

			return array(
				'value'  => $value,
				'length' => strlen( $value ),
			);
		}
		$close = self::find_close( $input, $after_open, $tag );
		if ( null === $close ) {
			$value = substr( $input, $open_start, $after_open - $open_start );

			return array(
				'value'  => $value,
				'length' => strlen( $value ),
			);
		}
		$value = substr( $input, $open_start, $close['close_end'] - $open_start );

		return array(
			'value'  => $value,
			'length' => strlen( $value ),
		);
	}

	private static function read_markup( string $input, int $offset ): ?string {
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
}
