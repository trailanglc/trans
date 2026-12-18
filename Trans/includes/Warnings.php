<?php
/**
 * Phân loại và lưu cảnh báo dịch lẻ (glossary vs cấu trúc / UX Block).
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
 * `_trans_glossary_warnings`: glossary.
 * `_trans_unsupported`: shortcode lạ, UX Block thiếu/lỗi, link/term cảnh báo cấu trúc.
 */
final class Warnings {

	public const META_GLOSSARY     = '_trans_glossary_warnings';
	public const META_UNSUPPORTED  = '_trans_unsupported';

	/**
	 * @param list<string> $messages
	 * @return array{glossary: list<string>, block_missing: list<string>, unsupported: list<string>}
	 */
	public static function partition( array $messages ): array {
		$glossary = array();
		$block    = array();
		$other    = array();
		foreach ( $messages as $message ) {
			if ( ! is_string( $message ) || '' === trim( $message ) ) {
				continue;
			}
			if ( self::is_glossary( $message ) ) {
				$glossary[] = $message;
			} elseif ( self::is_block_missing( $message ) ) {
				$block[] = $message;
			} else {
				$other[] = $message;
			}
		}

		return array(
			'glossary'      => array_values( array_unique( $glossary ) ),
			'block_missing' => array_values( array_unique( $block ) ),
			'unsupported'   => array_values( array_unique( $other ) ),
		);
	}

	public static function is_glossary( string $message ): bool {
		return str_starts_with( $message, 'Glossary:' )
			|| str_starts_with( $message, 'Glossary：' );
	}

	public static function is_block_missing( string $message ): bool {
		return str_contains( $message, 'UX Block' )
			|| str_contains( $message, 'ux block' );
	}

	/**
	 * Ghi hai meta tách bạch từ danh sách cảnh báo lẫn.
	 *
	 * @param list<string> $messages
	 */
	public static function store( int $post_id, array $messages ): void {
		$parts = self::partition( $messages );
		update_post_meta( $post_id, self::META_GLOSSARY, $parts['glossary'] );
		update_post_meta(
			$post_id,
			self::META_UNSUPPORTED,
			array_values( array_unique( array_merge( $parts['block_missing'], $parts['unsupported'] ) ) )
		);
	}

	/**
	 * Ghi riêng glossary và cảnh báo cấu trúc (block/shortcode/link).
	 *
	 * @param list<string> $glossary
	 * @param list<string> $structural
	 */
	public static function store_split( int $post_id, array $glossary, array $structural ): void {
		$g = self::partition( $glossary );
		$s = self::partition( $structural );
		update_post_meta(
			$post_id,
			self::META_GLOSSARY,
			array_values( array_unique( array_merge( $g['glossary'], $s['glossary'] ) ) )
		);
		update_post_meta(
			$post_id,
			self::META_UNSUPPORTED,
			array_values(
				array_unique(
					array_merge(
						$g['block_missing'],
						$g['unsupported'],
						$s['block_missing'],
						$s['unsupported']
					)
				)
			)
		);
	}

	/**
	 * @return array{glossary: list<string>, block_missing: list<string>, unsupported: list<string>}
	 */
	public static function read( int $post_id ): array {
		$glossary_raw = get_post_meta( $post_id, self::META_GLOSSARY, true );
		$struct_raw   = get_post_meta( $post_id, self::META_UNSUPPORTED, true );
		$glossary     = is_array( $glossary_raw ) ? $glossary_raw : array();
		$struct       = is_array( $struct_raw ) ? $struct_raw : array();
		$from_g       = self::partition( $glossary );
		$from_s       = self::partition( $struct );

		$other = array_values( array_unique( array_merge( $from_g['unsupported'], $from_s['unsupported'] ) ) );
		$quality = array_values( array_filter( $other, static fn( string $message ): bool => str_starts_with( $message, 'Chất lượng:' ) ) );
		return array(
			'glossary'      => array_values( array_unique( array_merge( $from_g['glossary'], $from_s['glossary'] ) ) ),
			'block_missing' => array_values( array_unique( array_merge( $from_g['block_missing'], $from_s['block_missing'] ) ) ),
			'unsupported'   => array_values( array_diff( $other, $quality ) ),
			'quality' => $quality,
		);
	}
}
