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
		$tags = array_values( array_unique( array_merge( array_keys( self::TEXT_ATTRS ), self::WRAPPERS, array( 'block', 'title', 'button' ) ) ) );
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

		if ( 'block' === $lower ) {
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
						'kind'  => 'opaque',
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
			'kind'  => 'opaque',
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
			$suffix = $self_close ? ' /]' : ']';

			return array(
				array(
					'kind'  => 'opaque',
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
					'kind'  => 'opaque',
					'value' => $buffer,
				);
				$buffer = '';
			}
			$tokens[] = array(
				'kind'  => 'opaque',
				'value' => $part['prefix'],
			);
			$tokens[] = array(
				'kind'  => 'text',
				'value' => $part['text'],
			);
			$tokens[] = array(
				'kind'  => 'opaque',
				'value' => $part['suffix'],
			);
		}
		$buffer .= $self_close ? ' /]' : ']';
		$tokens[] = array(
			'kind'  => 'opaque',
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
			if ( 1 !== preg_match( '/\G(\s*)([a-zA-Z_][\w-]*)\s*=\s*(["\'])/', $attrs_raw, $matches, 0, $offset ) ) {
				$raw .= substr( $attrs_raw, $offset );
				break;
			}
			$key      = $matches[2];
			$quote    = $matches[3];
			$start    = $offset + strlen( $matches[0] );
			$end      = self::find_quote_end( $attrs_raw, $start, $quote );
			$value    = substr( $attrs_raw, $start, $end - $start );
			$consumed = $end + 1 - $offset;
			if ( in_array( strtolower( $key ), $text_keys, true ) && '' !== trim( $value ) ) {
				if ( '' !== $raw ) {
					$parts[] = array(
						'type'  => 'raw',
						'value' => $raw,
					);
					$raw = '';
				}
				$parts[] = array(
					'type'   => 'text',
					'prefix' => $matches[1] . $key . '=' . $quote,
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

	private static function find_quote_end( string $input, int $start, string $quote ): int {
		$length = strlen( $input );
		for ( $index = $start; $index < $length; $index++ ) {
			if ( $input[ $index ] === $quote && ( 0 === $index || '\\' !== $input[ $index - 1 ] ) ) {
				return $index;
			}
		}

		return $length;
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
			if ( '[' !== $input[ $cursor ] ) {
				++$cursor;
				continue;
			}
			$slice = substr( $input, $cursor );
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
			if ( 1 === preg_match( $open, $slice, $matches ) ) {
				++$depth;
				// Bỏ qua phần còn lại của thẻ mở tới ].
				$gt = strpos( $slice, ']' );
				$cursor += false === $gt ? strlen( $matches[0] ) : $gt + 1;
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
			$value = substr( $input, $open_start );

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
		if ( 1 === preg_match( '/^<(script|style)\b/i', substr( $input, $offset ), $matches ) ) {
			$end = stripos( $input, '</' . $matches[1], $offset + strlen( $matches[0] ) );
			if ( false === $end ) {
				return substr( $input, $offset );
			}
			$gt = strpos( $input, '>', $end );

			return substr( $input, $offset, ( false === $gt ? $length : $gt + 1 ) - $offset );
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
