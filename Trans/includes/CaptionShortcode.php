<?php
/**
 * Ghi thuộc tính / thân [caption] tương thích shortcode_parse_atts của WordPress.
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
 * Escape an toàn cho caption= và thân shortcode.
 */
final class CaptionShortcode {

	/**
	 * Trả về ` caption="..."` hoặc ` caption='...'` — chọn quote không trùng nội dung.
	 * Khi có cả hai loại nháy: dùng " và thay " trong chữ bằng &quot; (WP parse giữ entity;
	 * HTML figcaption hiển thị thành dấu nháy, không double-encode nếu theme in thô).
	 */
	public static function format_assignment( string $value ): string {
		$value = self::normalize_text( $value );
		if ( '' === $value ) {
			return ' caption=""';
		}

		// ] và [ trong attr dễ làm vỡ thẻ mở shortcode → entity (browser hiện đúng ký tự).
		$value = str_replace(
			array( '[', ']' ),
			array( '&#91;', '&#93;' ),
			$value
		);

		if ( ! str_contains( $value, '"' ) ) {
			return ' caption="' . $value . '"';
		}
		if ( ! str_contains( $value, "'" ) ) {
			return " caption='" . $value . "'";
		}

		return ' caption="' . str_replace( '"', '&quot;', $value ) . '"';
	}

	/**
	 * Chữ thân [caption]…[/caption]: tránh đóng sớm bằng [/caption] giả.
	 * Không entity-encode hàng loạt (WP in caption thô vào figcaption).
	 */
	public static function format_body( string $value ): string {
		$value = str_replace( "\0", '', $value );
		$zwsp  = "\u{200B}";

		return str_ireplace(
			array( '[/caption]', '[/wp_caption]' ),
			array( '[/' . $zwsp . 'caption]', '[/' . $zwsp . 'wp_caption]' ),
			$value
		);
	}

	/**
	 * @param callable(string): string $translate
	 */
	public static function translate_open_attr( string $open_tag, callable $translate ): string {
		$assignment = self::split_assignment( $open_tag );
		if ( null === $assignment ) {
			return $open_tag;
		}
		return $assignment['prefix'] . self::format_assignment( $translate( $assignment['text'] ) ) . $assignment['suffix'];
	}

	/** Locate a real caption attribute without matching text inside other attributes. */
	public static function split_assignment( string $open_tag ): ?array {
		if ( 1 !== preg_match( '/^\[(?:caption|wp_caption)\b/i', $open_tag, $tag ) ) {
			return null;
		}
		$pattern = <<<'REGEX'
/\G\s+([^\s=\]>]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s\]]+)))?/
REGEX;
		$offset = strlen( $tag[0] );
		while ( 1 === preg_match( $pattern, $open_tag, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset ) ) {
			$start = $offset;
			$offset += strlen( $m[0][0] );
			if ( 'caption' !== strtolower( $m[1][0] ) ) {
				continue;
			}
			$text = $m[2][0] ?? $m[3][0] ?? '';
			if ( '' === trim( $text ) ) {
				return null;
			}
			return array( 'prefix' => substr( $open_tag, 0, $start ), 'text' => $text, 'suffix' => substr( $open_tag, $offset ) );
		}
		return null;
	}

	private static function normalize_text( string $value ): string {
		$value = str_replace( "\0", '', $value );
		$value = str_replace( array( "\r\n", "\r", "\n", "\t" ), ' ', $value );

		return trim( preg_replace( '/ {2,}/', ' ', $value ) ?? $value );
	}
}
