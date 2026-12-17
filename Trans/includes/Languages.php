<?php
/**
 * Ngôn ngữ nguồn và đích. Polylang là implementation trên site thật.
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
 * Bộ nhớ quan hệ ngôn ngữ mà worker cần.
 */
interface LanguageMap {

	/**
	 * @return array{ok: bool, reasons: list<string>}
	 */
	public function readiness(): array;

	public function language( int $post_id ): ?string;

	public function translation( int $post_id, string $language ): ?int;

	public function link( int $source_id, int $target_id ): bool;
}

/**
 * Chọn Polylang, trừ khi test gắn bộ nhớ khác qua filter.
 */
final class Languages {

	public static function resolve(): LanguageMap {
		$filtered = apply_filters( 'trans_language_map', null );
		if ( $filtered instanceof LanguageMap ) {
			return $filtered;
		}

		return new PolylangLanguageMap();
	}
}

/**
 * Gọi API Polylang. Không đổi ngôn ngữ mặc định của site.
 */
final class PolylangLanguageMap implements LanguageMap {

	public function readiness(): array {
		$reasons = array();
		if ( ! function_exists( 'pll_languages_list' ) || ! function_exists( 'pll_get_post_language' ) || ! function_exists( 'pll_save_post_translations' ) ) {
			$reasons[] = __( 'Polylang chưa kích hoạt.', 'trans' );
			return array(
				'ok'      => false,
				'reasons' => $reasons,
			);
		}

		$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
		if ( ! is_array( $slugs ) ) {
			$slugs = array();
		}
		$slugs = array_map( 'strval', $slugs );
		if ( ! in_array( SiteStatus::SOURCE_SLUG, $slugs, true ) ) {
			$reasons[] = sprintf(
				/* translators: %s: language slug. */
				__( 'Polylang chưa có slug %s.', 'trans' ),
				SiteStatus::SOURCE_SLUG
			);
		}
		if ( ! in_array( SiteStatus::TARGET_SLUG, $slugs, true ) ) {
			$reasons[] = sprintf(
				/* translators: %s: language slug. */
				__( 'Polylang chưa có slug %s.', 'trans' ),
				SiteStatus::TARGET_SLUG
			);
		}

		return array(
			'ok'      => array() === $reasons,
			'reasons' => $reasons,
		);
	}

	public function language( int $post_id ): ?string {
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			return null;
		}
		$language = pll_get_post_language( $post_id, 'slug' );
		if ( ! is_string( $language ) || '' === $language ) {
			return null;
		}

		return $language;
	}

	public function translation( int $post_id, string $language ): ?int {
		if ( ! function_exists( 'pll_get_post' ) ) {
			return null;
		}
		$translated = pll_get_post( $post_id, $language );
		if ( ! is_numeric( $translated ) || (int) $translated <= 0 ) {
			return null;
		}

		return (int) $translated;
	}

	public function link( int $source_id, int $target_id ): bool {
		if ( ! function_exists( 'pll_set_post_language' ) || ! function_exists( 'pll_save_post_translations' ) || ! function_exists( 'pll_get_post' ) ) {
			return false;
		}

		pll_set_post_language( $target_id, SiteStatus::TARGET_SLUG );
		$source_language = $this->language( $source_id );
		if ( SiteStatus::SOURCE_SLUG !== $source_language ) {
			return false;
		}

		pll_save_post_translations(
			array(
				SiteStatus::SOURCE_SLUG => $source_id,
				SiteStatus::TARGET_SLUG => $target_id,
			)
		);

		return $this->translation( $source_id, SiteStatus::TARGET_SLUG ) === $target_id;
	}
}
