<?php
/**
 * Menu EN: remap link lúc render; ẩn mục thiếu bản Anh công khai.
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
 * Hook frontend. Menu EN đã gán qua Polylang luôn được ưu tiên; vẫn remap URL.
 */
final class MenuFrontend {

	/** @var array<string, int> location => VI menu id đang fallback */
	private static array $fallback = array();

	/** Chống đệ quy khi đọc theme_mod bên trong filter theme_mod. */
	private static bool $filtering = false;

	/** true khi đang ở ngữ cảnh EN frontend. */
	private static bool $en_context = false;

	public static function register(): void {
		add_filter( 'theme_mod_nav_menu_locations', array( self::class, 'fill_empty_en_locations' ), 25 );
		add_filter( 'wp_get_nav_menu_items', array( self::class, 'filter_en_menu_items' ), 30, 3 );
	}

	/**
	 * Sau Polylang (priority 20): nếu EN chưa có menu, tạm dùng menu VI tương ứng.
	 *
	 * @param array<string, int>|false $menus
	 * @return array<string, int>|false
	 */
	public static function fill_empty_en_locations( $menus ) {
		if ( self::$filtering || ! is_array( $menus ) || is_admin() ) {
			return $menus;
		}
		if ( ! function_exists( 'pll_current_language' ) ) {
			return $menus;
		}
		$lang = pll_current_language( 'slug' );
		if ( SiteStatus::TARGET_SLUG !== $lang ) {
			self::$fallback   = array();
			self::$en_context = false;

			return $menus;
		}

		self::$en_context = true;
		self::$filtering  = true;
		self::$fallback   = array();
		try {
			$raw = self::raw_nav_menu_locations();
			foreach ( $menus as $location => $menu_id ) {
				$location = (string) $location;
				// Bỏ qua location tạm Polylang (primary___en).
				if ( str_contains( $location, '___' ) ) {
					continue;
				}
				$menu_id = (int) $menu_id;
				if ( $menu_id > 0 ) {
					continue;
				}
				$vi = MenuSync::polylang_location_menu( $location, SiteStatus::SOURCE_SLUG );
				if ( $vi <= 0 ) {
					$vi = (int) ( $raw[ $location ] ?? 0 );
				}
				if ( $vi <= 0 ) {
					continue;
				}
				$menus[ $location ]          = $vi;
				self::$fallback[ $location ] = $vi;
			}
		} finally {
			self::$filtering = false;
		}

		return $menus;
	}

	/**
	 * Remap URL EN + ẩn leaf thiếu bản dịch. Áp dụng mọi menu khi lang=en.
	 * Khi đang fallback menu VI: đổi nhãn sang tiêu đề đối tượng EN công khai (không gọi API).
	 *
	 * @param list<object>|false  $items
	 * @param \WP_Term|int        $menu
	 * @param array<string,mixed> $args
	 * @return list<object>|false
	 */
	public static function filter_en_menu_items( $items, $menu, $args ) {
		unset( $args );
		if ( ! is_array( $items ) || is_admin() ) {
			return $items;
		}
		if ( ! self::is_en_frontend() ) {
			return $items;
		}

		$menu_id       = $menu instanceof \WP_Term ? (int) $menu->term_id : (int) $menu;
		$use_en_titles = $menu_id > 0 && in_array( $menu_id, self::$fallback, true );

		$resolved = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$resolved[ $index ] = EnNav::resolve_menu_item( $item );
			$items[ $index ]    = self::apply_resolution( $item, $resolved[ $index ], $use_en_titles );
		}

		return self::prune_unusable( $items, $resolved );
	}

	/**
	 * API cũ cho test — remap khi fallback.
	 *
	 * @param list<object>|false  $items
	 * @param \WP_Term|int        $menu
	 * @param array<string,mixed> $args
	 * @return list<object>|false
	 */
	public static function remap_fallback_items( $items, $menu, $args ) {
		unset( $args );
		if ( ! is_array( $items ) || array() === self::$fallback ) {
			return $items;
		}
		$menu_id = $menu instanceof \WP_Term ? (int) $menu->term_id : (int) $menu;
		if ( $menu_id <= 0 || ! in_array( $menu_id, self::$fallback, true ) ) {
			return $items;
		}

		self::$en_context = true;
		$out              = self::filter_en_menu_items( $items, $menu, array() );
		self::$en_context = false;

		return $out;
	}

	/**
	 * @return array<string, int>
	 */
	private static function raw_nav_menu_locations(): array {
		$theme = (string) get_option( 'stylesheet' );
		$mods  = get_option( 'theme_mods_' . $theme );
		if ( ! is_array( $mods ) || ! isset( $mods['nav_menu_locations'] ) || ! is_array( $mods['nav_menu_locations'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $mods['nav_menu_locations'] as $loc => $id ) {
			$out[ (string) $loc ] = (int) $id;
		}

		return $out;
	}

	private static function is_en_frontend(): bool {
		if ( self::$en_context ) {
			return true;
		}
		if ( ! function_exists( 'pll_current_language' ) ) {
			return false;
		}

		return SiteStatus::TARGET_SLUG === pll_current_language( 'slug' );
	}

	/**
	 * @param array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * } $resolved
	 */
	private static function apply_resolution( object $item, array $resolved, bool $use_en_titles = false ): object {
		if ( in_array(
			$resolved['status'],
			array(
				EnNav::STATUS_SWITCHER,
				EnNav::STATUS_EXTERNAL,
				EnNav::STATUS_MAILTO_TEL,
				EnNav::STATUS_ANCHOR,
			),
			true
		) ) {
			return $item;
		}

		if ( $resolved['usable'] && '' !== $resolved['url'] ) {
			$item->url = $resolved['url'];
			if ( $resolved['object_id'] > 0 ) {
				$item->object_id = $resolved['object_id'];
				if ( '' !== $resolved['object_type'] && ! in_array( $resolved['object_type'], array( 'category', 'post_tag' ), true )
					&& taxonomy_exists( $resolved['object_type'] ) ) {
					$item->type   = 'taxonomy';
					$item->object = $resolved['object_type'];
				} elseif ( '' !== $resolved['object_type'] && post_type_exists( $resolved['object_type'] ) ) {
					$item->type   = 'post_type';
					$item->object = $resolved['object_type'];
				} elseif ( in_array( $resolved['object_type'], array( 'category', 'post_tag' ), true ) ) {
					$item->type   = 'taxonomy';
					$item->object = $resolved['object_type'];
				}
			}
			if ( $use_en_titles ) {
				$title = MenuSync::public_title_for_resolved( $resolved );
				if ( '' !== $title ) {
					$item->title      = $title;
					$item->post_title = $title;
				}
			}

			return $item;
		}

		// Thiếu EN: không để URL VI trên frontend EN.
		$item->url = '#';
		$item->classes = is_array( $item->classes ?? null ) ? $item->classes : array();
		$item->classes[] = 'trans-missing-en';

		return $item;
	}

	/**
	 * Ẩn leaf thiếu EN; giữ parent nếu còn con usable (submenu).
	 *
	 * @param list<object>                                                          $items
	 * @param array<int, array{status: string, usable: bool, url: string}> $resolved
	 * @return list<object>
	 */
	private static function prune_unusable( array $items, array $resolved ): array {
		$by_id = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$by_id[ (string) $item->ID ] = $index;
		}

		$children = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$parent = (string) ( $item->menu_item_parent ?? 0 );
			if ( '' !== $parent && '0' !== $parent ) {
				$children[ $parent ][] = $index;
			}
		}

		$keep = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$id       = (string) $item->ID;
			$res      = $resolved[ $index ] ?? array( 'usable' => false, 'status' => EnNav::STATUS_MISSING );
			$status   = (string) ( $res['status'] ?? '' );
			$pass_thru = in_array(
				$status,
				array(
					EnNav::STATUS_SWITCHER,
					EnNav::STATUS_EXTERNAL,
					EnNav::STATUS_MAILTO_TEL,
					EnNav::STATUS_ANCHOR,
				),
				true
			);

			$child_indexes = $children[ $id ] ?? array();
			$has_usable_child = false;
			foreach ( $child_indexes as $ci ) {
				$cres = $resolved[ $ci ] ?? null;
				if ( ! is_array( $cres ) ) {
					continue;
				}
				$cst = (string) ( $cres['status'] ?? '' );
				if ( ! empty( $cres['usable'] )
					|| in_array( $cst, array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_ANCHOR, EnNav::STATUS_SWITCHER ), true ) ) {
					$has_usable_child = true;
					break;
				}
				// Con sẽ được giữ vì chính nó cũng là parent có cháu — xử lý 2 vòng.
			}

			// Vòng 1: đánh dấu ứng viên.
			if ( $pass_thru || ! empty( $res['usable'] ) || $has_usable_child ) {
				$keep[ $index ] = true;
				if ( $has_usable_child && empty( $res['usable'] ) && ! $pass_thru ) {
					$item->url = '#';
					$items[ $index ] = $item;
				}
			}
		}

		// Vòng 2: parent được giữ nếu có con trong $keep (kể cả con chỉ là container).
		$changed = true;
		while ( $changed ) {
			$changed = false;
			foreach ( $items as $index => $item ) {
				if ( ! is_object( $item ) || isset( $keep[ $index ] ) ) {
					continue;
				}
				$id = (string) $item->ID;
				foreach ( $children[ $id ] ?? array() as $ci ) {
					if ( isset( $keep[ $ci ] ) ) {
						$keep[ $index ] = true;
						$item->url      = '#';
						$items[ $index ] = $item;
						$changed        = true;
						break;
					}
				}
			}
		}

		// Ẩn leaf không keep; bỏ con nếu parent không keep.
		$out = array();
		foreach ( $items as $index => $item ) {
			if ( ! is_object( $item ) || ! isset( $keep[ $index ] ) ) {
				continue;
			}
			$parent = (string) ( $item->menu_item_parent ?? 0 );
			if ( '' !== $parent && '0' !== $parent ) {
				$pindex = $by_id[ $parent ] ?? null;
				if ( null === $pindex || ! isset( $keep[ $pindex ] ) ) {
					continue;
				}
			}
			$out[] = $item;
		}

		return array_values( $out );
	}
}
