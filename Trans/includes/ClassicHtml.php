<?php
/**
 * Dịch node văn bản, giữ nguyên markup Classic Editor.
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
 * Tokenizer giữ shortcode, thẻ, URL và script/style.
 */
final class ClassicHtml {

	/**
	 * @param callable(string): string $translate
	 */
	public static function translate( string $input, callable $translate ): string {
		if ( str_contains( $input, '[' ) ) {
			return FlatsomeShortcodes::translate( $input, $translate );
		}

		$length = strlen( $input );
		$offset = 0;
		$output = '';

		while ( $offset < $length ) {
			$markup = self::read_markup( $input, $offset );
			if ( null !== $markup ) {
				if ( 1 === preg_match( '/^<img\b/i', $markup ) ) {
					$output .= ImageAlt::translate_tag( $markup, $translate );
				} else {
					$output .= $markup;
				}
				$offset += strlen( $markup );
				continue;
			}

			$next = self::next_special( $input, $offset + 1 );
			$text  = substr( $input, $offset, $next - $offset );
			if ( '' === $text ) {
				++$offset;
				continue;
			}
			$output .= self::translate_text( $text, $translate );
			$offset  = $next;
		}

		return $output;
	}

	/**
	 * Dịch đoạn chữ thuần, giữ URL. Không mở shortcode.
	 *
	 * @param callable(string): string $translate
	 */
	public static function translate_plain( string $text, callable $translate ): string {
		return self::translate_text( $text, $translate );
	}

	/**
	 * @param callable(string): string $translate
	 */
	private static function translate_text( string $text, callable $translate ): string {
		if ( '' === $text || '' === trim( $text ) ) {
			return $text;
		}

		$parts = preg_split( '/(https?:\/\/[^\s<>"\']+)/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return $text;
		}

		$output = '';
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			if ( 1 === preg_match( '/^https?:\/\//i', $part ) ) {
				$output .= $part;
				continue;
			}
			if ( '' === trim( $part ) ) {
				$output .= $part;
				continue;
			}
			if ( 1 === preg_match( '/^(\s*)(\S(?:.*\S)?)(\s*)$/s', $part, $matches ) ) {
				$output .= $matches[1] . $translate( $matches[2] ) . $matches[3];
				continue;
			}
			$output .= $part;
		}

		return $output;
	}

	private static function read_shortcode( string $input, int $offset ): ?string {
		if ( ! isset( $input[ $offset ] ) || '[' !== $input[ $offset ] ) {
			return null;
		}

		$pattern = '/^\\[(\\[?)([A-Za-z][\\w-]*)(?![\\w-])([^\\]\\/]*(?:\\/(?!\\])[^\\]\\/]*)*?)(?:(\\/)\\]|\\](?:([^\\[]*+(?:\\[(?!\\/\\2\\])[^\\[]*+)*+)\\[\\/\\2\\])?)(\\]?)(\\]?)/s';
		if ( 1 !== preg_match( $pattern, substr( $input, $offset ), $matches ) ) {
			return null;
		}
		if ( '' === $matches[0] ) {
			return null;
		}

		return $matches[0];
	}

	private static function read_markup( string $input, int $offset ): ?string {
		if ( ! isset( $input[ $offset ] ) || '<' !== $input[ $offset ] ) {
			return null;
		}

		$length = strlen( $input );
		if ( 0 === substr_compare( $input, '<!--', $offset, 4 ) ) {
			$end = strpos( $input, '-->', $offset + 4 );
			if ( false === $end ) {
				return substr( $input, $offset );
			}

			return substr( $input, $offset, $end + 3 - $offset );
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
		$length = strlen( $input );
		$next   = $length;
		foreach ( array( '<', '[' ) as $needle ) {
			$found = strpos( $input, $needle, $offset );
			if ( false !== $found && $found < $next ) {
				$next = $found;
			}
		}

		return $next;
	}
}
