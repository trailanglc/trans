<?php
/**
 * Đọc trạng thái site. Không ghi dữ liệu.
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
 * Phiên bản, theme và plugin mà trang Settings cần hiển thị.
 */
final class SiteStatus {

	public const SOURCE_SLUG = 'vi';

	public const TARGET_SLUG = 'en';

	/**
	 * @return array{
	 *     wordpress: string,
	 *     php: string,
	 *     theme: array{
	 *         name: string,
	 *         version: string,
	 *         stylesheet: string,
	 *         template: string,
	 *         is_child: bool,
	 *         parent_name: string,
	 *         parent_version: string,
	 *         is_flatsome: bool
	 *     },
	 *     polylang: array{
	 *         active: bool,
	 *         version: string,
	 *         slugs_readable: bool,
	 *         source_ready: bool,
	 *         target_ready: bool
	 *     },
	 *     rank_math: array{active: bool, version: string}
	 * }
	 */
	public static function collect(): array {
		return array(
			'wordpress' => (string) get_bloginfo( 'version' ),
			'php'       => PHP_VERSION,
			'theme'     => self::theme(),
			'polylang'  => self::polylang(),
			'rank_math' => self::rank_math(),
		);
	}

	/**
	 * Nhận Flatsome khi site dùng chính theme đó hoặc child theme trỏ template flatsome.
	 *
	 * @return array{
	 *     name: string,
	 *     version: string,
	 *     stylesheet: string,
	 *     template: string,
	 *     is_child: bool,
	 *     parent_name: string,
	 *     parent_version: string,
	 *     is_flatsome: bool
	 * }
	 */
	private static function theme(): array {
		$theme  = wp_get_theme();
		$parent = $theme->parent();

		$template   = (string) $theme->get_template();
		$stylesheet = (string) $theme->get_stylesheet();
		$is_child   = $parent instanceof \WP_Theme;

		return array(
			'name'           => (string) $theme->get( 'Name' ),
			'version'        => (string) $theme->get( 'Version' ),
			'stylesheet'     => $stylesheet,
			'template'       => $template,
			'is_child'       => $is_child,
			'parent_name'    => $is_child ? (string) $parent->get( 'Name' ) : '',
			'parent_version' => $is_child ? (string) $parent->get( 'Version' ) : '',
			'is_flatsome'    => 'flatsome' === $template || 'flatsome' === $stylesheet,
		);
	}

	/**
	 * @return array{
	 *     active: bool,
	 *     version: string,
	 *     slugs_readable: bool,
	 *     source_ready: bool,
	 *     target_ready: bool
	 * }
	 */
	private static function polylang(): array {
		$active = defined( 'POLYLANG_VERSION' ) || function_exists( 'pll_languages_list' );
		$slugs  = array();

		if ( function_exists( 'pll_languages_list' ) ) {
			$listed = pll_languages_list( array( 'fields' => 'slug' ) );
			if ( is_array( $listed ) ) {
				foreach ( $listed as $slug ) {
					$slugs[] = (string) $slug;
				}
			}
		}

		return array(
			'active'         => $active,
			'version'        => defined( 'POLYLANG_VERSION' ) ? (string) POLYLANG_VERSION : '',
			'slugs_readable' => function_exists( 'pll_languages_list' ),
			'source_ready'   => in_array( self::SOURCE_SLUG, $slugs, true ),
			'target_ready'   => in_array( self::TARGET_SLUG, $slugs, true ),
		);
	}

	/**
	 * @return array{active: bool, version: string}
	 */
	private static function rank_math(): array {
		return array(
			'active'  => defined( 'RANK_MATH_VERSION' ) || class_exists( '\RankMath' ),
			'version' => defined( 'RANK_MATH_VERSION' ) ? (string) RANK_MATH_VERSION : '',
		);
	}
}
