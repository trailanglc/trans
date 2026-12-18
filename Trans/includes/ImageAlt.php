<?php
/**
 * Dịch alt ảnh trong HTML/content và alt Media Library khi render trang EN.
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
 * Inline <img alt>: segment/cache. Featured + Flatsome: meta trên bài EN, không sửa attachment.
 */
final class ImageAlt {

	public const META = '_trans_attachment_alts';

	public static function register(): void {
		add_filter( 'wp_get_attachment_image_attributes', array( self::class, 'filter_attachment_image_attributes' ), 20, 3 );
	}

	/**
	 * @param array<string, string> $attr
	 * @param \WP_Post              $attachment
	 * @param string|int[]          $size
	 * @return array<string, string>
	 */
	public static function filter_attachment_image_attributes( array $attr, $attachment, $size ): array {
		unset( $size );
		if ( ! $attachment instanceof \WP_Post ) {
			return $attr;
		}
		// An EN map must not leak onto a VI page through shared media or a stale global post.
		$language = function_exists( 'pll_current_language' ) ? pll_current_language( 'slug' ) : false;
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! is_admin() && $language && 'en' !== $language ) {
			return $attr;
		}
		$map = array();
		$post = get_post();
		if ( $post instanceof \WP_Post && function_exists( 'pll_get_post_language' ) && 'en' === pll_get_post_language( (int) $post->ID, 'slug' ) ) {
			$map = get_post_meta( (int) $post->ID, self::META, true );
		}
		// Taxonomy archive description shortcodes reuse attachment IDs without mutating the media globally.
		$term = get_queried_object();
		if ( $term instanceof \WP_Term && function_exists( 'pll_get_term_language' ) && 'en' === pll_get_term_language( $term->term_id, 'slug' ) ) {
			$term_map = get_term_meta( $term->term_id, self::META, true );
			if ( is_array( $term_map ) ) {
				$map = ( is_array( $map ) ? $map : array() ) + $term_map;
			}
		}
		if ( ! is_array( $map ) ) {
			return $attr;
		}
		$aid = (int) $attachment->ID;
		$key = (string) $aid;
		if ( ! array_key_exists( $aid, $map ) && ! array_key_exists( $key, $map ) ) {
			return $attr;
		}
		$attr['alt'] = (string) ( $map[ $aid ] ?? $map[ $key ] );

		return $attr;
	}

	/**
	 * @param array<int|string, string> $alts attachment_id => EN alt
	 */
	public static function store_on_post( int $post_id, array $alts ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		$clean = array();
		foreach ( $alts as $id => $text ) {
			$id = (int) $id;
			if ( $id <= 0 || ! is_string( $text ) ) {
				continue;
			}
			$clean[ $id ] = $text;
		}
		if ( array() === $clean ) {
			delete_post_meta( $post_id, self::META );

			return;
		}
		update_post_meta( $post_id, self::META, $clean );
	}

	/**
	 * Thu thập segment alt từ Media Library (featured + wp-image-* + [ux_image id=]).
	 *
	 * @return array{
	 *     segments: list<array{id: string, text: string, placeholders: list<string>, role: string, context: string}>,
	 *     map: array<string, int>
	 * }
	 */
	public static function collect_media_segments( \WP_Post $post ): array {
		$ids = self::collect_attachment_ids( $post );
		$segments = array();
		$map      = array();
		foreach ( $ids as $attachment_id ) {
			$raw = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
			$alt = self::decode_attr( $raw );
			if ( ! self::should_translate( $alt ) ) {
				continue;
			}
			$id            = 'media-' . $attachment_id;
			$segments[]    = array(
				'id'           => $id,
				'text'         => $alt,
				'placeholders' => array(),
				'role'         => 'body',
				'context'      => 'attachment_alt',
			);
			$map[ $id ] = $attachment_id;
		}

		return array(
			'segments' => $segments,
			'map'      => $map,
		);
	}

	/**
	 * @return list<int>
	 */
	public static function collect_attachment_ids( \WP_Post $post ): array {
		$ids = array();
		$thumb = (int) get_post_thumbnail_id( $post );
		if ( $thumb > 0 ) {
			$ids[ $thumb ] = $thumb;
		}
		$content = (string) $post->post_content;
		if ( preg_match_all( '/\bwp-image-(\d+)\b/', $content, $m ) ) {
			foreach ( $m[1] as $id ) {
				$id = (int) $id;
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		if ( preg_match_all( '/\[ux_image\b[^\]]*?\bid\s*=\s*(["\']?)(\d+)\1/i', $content, $m ) ) {
			foreach ( $m[2] as $id ) {
				$id = (int) $id;
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}

		return array_values( $ids );
	}

	/**
	 * Dịch alt trên một thẻ <img> (Fake / ClassicHtml path).
	 *
	 * @param callable(string): string $translate
	 */
	public static function translate_tag( string $tag, callable $translate ): string {
		$parts = self::split_tag( $tag );
		$out   = '';
		foreach ( $parts as $part ) {
			if ( 'raw' === $part['type'] ) {
				$out .= $part['value'];
				continue;
			}
			$text = $translate( $part['text'] );
			$out .= self::escape_attr( $text, $part['quote'] );
		}

		return $out;
	}

	/**
	 * Tách <img> thành raw + alt segment (nếu có chữ).
	 *
	 * @return list<array{type: string, value?: string, text?: string, quote?: string}>
	 */
	public static function split_tag( string $tag ): array {
		if ( 1 !== preg_match( '/^<img\b/i', $tag ) ) {
			return array(
				array(
					'type'  => 'raw',
					'value' => $tag,
				),
			);
		}
		// Lex attributes, rather than matching "alt=" inside a quoted data/title attribute.
		$pattern = <<<'REGEX'
/\G\s+([^\s=\/>]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/
REGEX;
		$offset = 4;
		$start = null;
		$end = null;
		$inner = '';
		while ( 1 === preg_match( $pattern, $tag, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset ) ) {
			$offset += strlen( $m[0][0] );
			if ( 'alt' !== strtolower( $m[1][0] ) ) {
				continue;
			}
			$quoted = null !== $m[2][0] ? $m[2] : $m[3];
			if ( null !== $quoted[0] ) {
				$start = $quoted[1] - 1;
				$end = $quoted[1] + strlen( $quoted[0] ) + 1;
				$inner = self::decode_attr( $quoted[0] );
			} elseif ( null !== $m[4][0] ) {
				$start = $m[4][1];
				$end = $start + strlen( $m[4][0] );
				$inner = self::decode_attr( $m[4][0] );
			}
			break;
		}

		if ( null === $start || null === $end || ! self::should_translate( $inner ) ) {
			return array(
				array(
					'type'  => 'raw',
					'value' => $tag,
				),
			);
		}

		// Chuẩn hóa sang " để apply/escape thống nhất.
		return array(
			array(
				'type'  => 'raw',
				'value' => substr( $tag, 0, $start ) . '"',
			),
			array(
				'type'  => 'alt',
				'text'  => $inner,
				'quote' => '"',
			),
			array(
				'type'  => 'raw',
				'value' => '"' . substr( $tag, $end ),
			),
		);
	}

	/**
	 * Fake path: dịch alt Media Library, không ghi attachment.
	 *
	 * @return array<int, string>
	 */
	public static function translate_media_alts_fake( \WP_Post $post ): array {
		$media = self::collect_media_segments( $post );
		$out   = array();
		foreach ( $media['segments'] as $segment ) {
			$id = (string) $segment['id'];
			if ( ! isset( $media['map'][ $id ] ) ) {
				continue;
			}
			$out[ (int) $media['map'][ $id ] ] = self::format_plain( FakeProvider::translate( (string) $segment['text'] ) );
		}

		return $out;
	}

	public static function should_translate( string $alt ): bool {
		return '' !== trim( $alt );
	}

	public static function decode_attr( string $value ): string {
		return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Escape giá trị alt đã dịch cho đúng quote của thẻ gốc.
	 */
	public static function escape_attr( string $value, string $quote = '"' ): string {
		$value = str_replace( "\0", '', $value );
		if ( "'" === $quote ) {
			return str_replace(
				array( '&', "'" ),
				array( '&amp;', '&#39;' ),
				$value
			);
		}

		return str_replace(
			array( '&', '"' ),
			array( '&amp;', '&quot;' ),
			$value
		);
	}

	/**
	 * Chuỗi alt lưu meta / filter (không cần quote HTML tag).
	 */
	public static function format_plain( string $value ): string {
		return str_replace( "\0", '', $value );
	}
}
