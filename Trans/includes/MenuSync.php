<?php
/**
 * Tạo / đồng bộ menu tiếng Anh từ menu Việt (Flatsome + Polylang Free).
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
 * Preview, tạo menu EN, gán vị trí Polylang. Không hardcode ID menu site.
 */
final class MenuSync {

	public const OPTION = 'trans_menu_maps';

	public const META_SOURCE_MENU = '_trans_source_menu';

	public const META_SOURCE_ITEM = '_trans_source_menu_item';

	/** Meta Flatsome / chuẩn cần sao chép sang mục EN. */
	private const COPY_META = array(
		'_menu_item_target',
		'_menu_item_classes',
		'_menu_item_xfn',
		'_menu_item_url',
		'_menu_item_design',
		'_menu_item_width',
		'_menu_item_height',
		'_menu_item_block',
		'_menu_item_behavior',
		'_menu_item_icon-type',
		'_menu_item_icon-id',
		'_menu_item_icon-width',
		'_menu_item_icon-height',
		'_menu_item_icon-html',
		'_pll_menu_item',
	);

	/**
	 * Vị trí Flatsome ưu tiên (vẫn liệt kê mọi location đã đăng ký).
	 *
	 * @return array<string, string> location => label
	 */
	public static function locations(): array {
		$registered = get_registered_nav_menus();
		if ( ! is_array( $registered ) ) {
			$registered = array();
		}
		$preferred = array( 'primary', 'primary_mobile', 'footer' );
		$out       = array();
		foreach ( $preferred as $loc ) {
			if ( isset( $registered[ $loc ] ) ) {
				$out[ $loc ] = (string) $registered[ $loc ];
			}
		}
		foreach ( $registered as $loc => $label ) {
			if ( ! isset( $out[ $loc ] ) ) {
				$out[ $loc ] = (string) $label;
			}
		}

		return $out;
	}

	/**
	 * @return list<array{id: int, name: string, count: int}>
	 */
	public static function source_menus(): array {
		$out = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			if ( self::is_trans_managed_menu( (int) $menu->term_id ) ) {
				continue;
			}
			$out[] = array(
				'id'    => (int) $menu->term_id,
				'name'  => (string) $menu->name,
				'count' => (int) $menu->count,
			);
		}

		return $out;
	}

	/**
	 * Cập nhật đích link EN từ EnNav — không dịch lại nhãn, không đổi order/parent/icon.
	 *
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     target_menu_id: int,
	 *     updated: int,
	 *     items: list<array<string, mixed>>,
	 *     warnings: list<string>
	 * }
	 */
	public static function refresh_links( int $source_menu_id ): array {
		$source = wp_get_nav_menu_object( $source_menu_id );
		if ( ! $source ) {
			return array(
				'ok'             => false,
				'code'           => 'invalid_menu',
				'message'        => __( 'Không tìm thấy menu nguồn.', 'trans' ),
				'target_menu_id' => 0,
				'updated'        => 0,
				'items'          => array(),
				'warnings'       => array(),
			);
		}

		$target_id = self::mapped_target( $source_menu_id );
		if ( $target_id <= 0 ) {
			$target_id = self::find_managed_by_source( $source_menu_id );
		}
		if ( $target_id <= 0 ) {
			return array(
				'ok'             => false,
				'code'           => 'no_target',
				'message'        => __( 'Chưa có menu EN để làm mới link. Hãy tạo menu tiếng Anh trước.', 'trans' ),
				'target_menu_id' => 0,
				'updated'        => 0,
				'items'          => array(),
				'warnings'       => array(),
			);
		}

		$built = self::build_item_plans( $source_menu_id, false );
		if ( ! $built['ok'] ) {
			return array(
				'ok'             => false,
				'code'           => $built['code'],
				'message'        => $built['message'],
				'target_menu_id' => $target_id,
				'updated'        => 0,
				'items'          => array(),
				'warnings'       => $built['warnings'],
			);
		}

		$existing = wp_get_nav_menu_items( $target_id, array( 'post_status' => 'any' ) );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}
		$by_source = array();
		foreach ( $existing as $item ) {
			$sid = (int) get_post_meta( (int) $item->ID, self::META_SOURCE_ITEM, true );
			if ( $sid > 0 ) {
				$by_source[ $sid ] = $item;
			}
		}

		$updated = 0;
		$out     = array();
		foreach ( $built['items'] as $plan ) {
			$source_item_id = (int) $plan['source_item_id'];
			$en_item        = $by_source[ $source_item_id ] ?? null;
			if ( ! is_object( $en_item ) ) {
				$plan['note'] = __( 'Không có mục EN tương ứng — bỏ qua (không tạo mới khi làm mới link).', 'trans' );
				$out[]        = $plan;
				continue;
			}

			// Giữ nguyên nhãn EN đã có (tay hoặc sync trước).
			$title = (string) ( $en_item->title ?? $plan['title_en'] );
			$desc  = (string) ( $en_item->description ?? $plan['description_en'] );

			wp_update_nav_menu_item(
				$target_id,
				(int) $en_item->ID,
				array(
					'menu-item-db-id'       => (int) $en_item->ID,
					'menu-item-title'      => $title,
					'menu-item-status'     => 'publish',
					'menu-item-type'       => (string) $plan['type'],
					'menu-item-object'     => (string) $plan['object'],
					'menu-item-object-id'  => (int) $plan['object_id'],
					'menu-item-url'        => (string) $plan['url'],
					'menu-item-parent-id'  => (int) ( $en_item->menu_item_parent ?? 0 ),
					'menu-item-position'   => (int) ( $en_item->menu_order ?? $plan['menu_order'] ),
					'menu-item-description'=> $desc,
					'menu-item-target'     => (string) ( $en_item->target ?? $plan['target'] ),
					'menu-item-classes'    => implode( ' ', array_filter( array_map( 'strval', (array) ( $en_item->classes ?? $plan['classes'] ) ) ) ),
				)
			);
			++$updated;
			$plan['target_item_id'] = (int) $en_item->ID;
			$plan['title_en']       = $title;
			$out[]                  = $plan;
		}

		EnNav::bump_generation();
		self::store_map(
			$source_menu_id,
			$target_id,
			(array) ( self::maps()[ $source_menu_id ]['locations'] ?? array() ),
			$out,
			$built['warnings']
		);

		return array(
			'ok'             => true,
			'code'           => 'ok',
			'message'        => sprintf(
				/* translators: %d: updated item count. */
				__( 'Đã làm mới đích link cho %d mục (nhãn giữ nguyên).', 'trans' ),
				$updated
			),
			'target_menu_id' => $target_id,
			'updated'        => $updated,
			'items'          => $out,
			'warnings'       => $built['warnings'],
		);
	}

	/**
	 * Báo cáo kiểm tra link EN cho admin.
	 *
	 * @param list<string> $locations
	 * @return list<array<string, mixed>>
	 */
	public static function audit_links( int $source_menu_id, array $locations = array(), bool $follow_redirects = false ): array {
		$locations = self::normalize_locations( $locations );
		if ( array() === $locations ) {
			$locations = array( 'primary', 'primary_mobile' );
		}

		$rows = array();
		foreach ( $locations as $loc ) {
			$en_menu = self::polylang_location_menu( $loc, SiteStatus::TARGET_SLUG );
			$vi_menu = self::polylang_location_menu( $loc, SiteStatus::SOURCE_SLUG );
			if ( $vi_menu <= 0 ) {
				$vi_menu = self::theme_location_menu( $loc );
			}
			$menu_id = $en_menu > 0 ? $en_menu : $vi_menu;
			if ( $menu_id <= 0 ) {
				continue;
			}
			$items = wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'publish' ) );
			if ( ! is_array( $items ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				if ( ! is_object( $item ) ) {
					continue;
				}
				// Audit theo nguồn VI nếu item EN có meta source.
				$source_item_id = (int) get_post_meta( (int) $item->ID, self::META_SOURCE_ITEM, true );
				$resolve_from   = $item;
				if ( $source_item_id > 0 && $vi_menu > 0 ) {
					$vi_items = wp_get_nav_menu_items( $vi_menu, array( 'post_status' => 'publish' ) );
					if ( is_array( $vi_items ) ) {
						foreach ( $vi_items as $vi_item ) {
							if ( (int) $vi_item->ID === $source_item_id ) {
								$resolve_from = $vi_item;
								break;
							}
						}
					}
				}
				$resolved = EnNav::resolve_menu_item( $resolve_from );
				$row      = array(
					'location'     => $loc,
					'menu_id'      => $menu_id,
					'item_id'      => (int) $item->ID,
					'label'        => (string) $item->title,
					'current_url'  => (string) $item->url,
					'resolved_url' => (string) $resolved['url'],
					'status'       => (string) $resolved['status'],
					'status_label' => EnNav::status_label( (string) $resolved['status'] ),
					'object_type'  => (string) $resolved['object_type'],
					'object_id'    => (int) $resolved['object_id'],
					'source_id'    => (int) $resolved['source_id'],
					'label_hint'   => (string) $resolved['label_hint'],
					'usable'       => ! empty( $resolved['usable'] ),
					'redirect'     => null,
				);
				if ( $follow_redirects && $row['usable'] && '' !== $row['resolved_url']
					&& ! in_array( $row['status'], array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_ANCHOR, EnNav::STATUS_SWITCHER ), true ) ) {
					$follow = EnNav::follow_redirects( $row['resolved_url'] );
					$row['redirect'] = $follow;
					if ( $follow['ok'] ) {
						$final_path = (string) wp_parse_url( $follow['final_url'], PHP_URL_PATH );
						$en_prefix  = '/' . SiteStatus::TARGET_SLUG;
						$vi_home    = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
						if ( '/' === $final_path || $final_path === $vi_home || $final_path === $vi_home . '/' ) {
							if ( EnNav::STATUS_HOME !== $row['status'] ) {
								$row['status']       = 'bad_redirect';
								$row['status_label'] = __( 'Redirect sai', 'trans' );
							}
						} elseif ( is_string( $final_path ) && ! str_starts_with( $final_path, $en_prefix ) && EnNav::STATUS_HOME !== $row['status'] ) {
							// Permalink EN thường có /en/; nếu final không có và không phải home → cảnh báo.
							$row['status']       = 'bad_redirect';
							$row['status_label'] = __( 'Redirect sai', 'trans' );
						}
					}
				}
				$rows[] = $row;
			}
		}

		// Footer UX Block links.
		$footer = FooterSync::inspect();
		if ( 'ux_block' === $footer['mode'] && (int) $footer['target_block_id'] > 0 ) {
			$block = get_post( (int) $footer['target_block_id'] );
			if ( $block instanceof \WP_Post ) {
				$content = (string) $block->post_content;
				if ( preg_match_all( '/href=("|\')(.*?)\1/i', $content, $m ) ) {
					foreach ( $m[2] as $href ) {
						$url      = html_entity_decode( (string) $href, ENT_QUOTES );
						$resolved = EnNav::resolve_url( $url );
						$rows[]   = array(
							'location'     => 'footer_block',
							'menu_id'      => (int) $footer['target_block_id'],
							'item_id'      => 0,
							'label'        => __( '(footer UX Block)', 'trans' ),
							'current_url'  => $url,
							'resolved_url' => (string) $resolved['url'],
							'status'       => (string) $resolved['status'],
							'status_label' => EnNav::status_label( (string) $resolved['status'] ),
							'object_type'  => (string) $resolved['object_type'],
							'object_id'    => (int) $resolved['object_id'],
							'source_id'    => (int) $resolved['source_id'],
							'label_hint'   => (string) $resolved['label_hint'],
							'usable'       => ! empty( $resolved['usable'] ),
							'redirect'     => null,
						);
					}
				}
			}
		} elseif ( 'ux_block' === $footer['mode'] && (int) $footer['source_block_id'] > 0 ) {
			$block = get_post( (int) $footer['source_block_id'] );
			if ( $block instanceof \WP_Post ) {
				$content = (string) $block->post_content;
				if ( preg_match_all( '/href=("|\')(.*?)\1/i', $content, $m ) ) {
					foreach ( array_unique( $m[2] ) as $href ) {
						$url      = html_entity_decode( (string) $href, ENT_QUOTES );
						$resolved = EnNav::resolve_url( $url );
						$rows[]   = array(
							'location'     => 'footer_block',
							'menu_id'      => (int) $footer['source_block_id'],
							'item_id'      => 0,
							'label'        => __( '(footer UX Block VI — chưa có EN publish)', 'trans' ),
							'current_url'  => $url,
							'resolved_url' => (string) $resolved['url'],
							'status'       => (string) $resolved['status'],
							'status_label' => EnNav::status_label( (string) $resolved['status'] ),
							'object_type'  => (string) $resolved['object_type'],
							'object_id'    => (int) $resolved['object_id'],
							'source_id'    => (int) $resolved['source_id'],
							'label_hint'   => (string) $resolved['label_hint'],
							'usable'       => ! empty( $resolved['usable'] ),
							'redirect'     => null,
						);
					}
				}
			}
		}

		unset( $source_menu_id );

		return $rows;
	}

	/**
	 * @param list<string> $locations
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     items: list<array<string, mixed>>,
	 *     manual_locations: array<string, int>,
	 *     existing_target: int,
	 *     warnings: list<string>
	 * }
	 */
	public static function preview( int $source_menu_id, array $locations = array() ): array {
		$source = wp_get_nav_menu_object( $source_menu_id );
		if ( ! $source ) {
			return self::empty_preview( 'invalid_menu', __( 'Không tìm thấy menu nguồn.', 'trans' ) );
		}

		$locations = self::normalize_locations( $locations );
		$manual    = self::manual_en_locations( $locations );
		$existing  = self::mapped_target( $source_menu_id );
		$built     = self::build_item_plans( $source_menu_id, false );
		if ( ! $built['ok'] ) {
			return array(
				'ok'               => false,
				'code'             => $built['code'],
				'message'          => $built['message'],
				'items'            => array(),
				'manual_locations' => $manual,
				'existing_target'  => $existing,
				'warnings'         => $built['warnings'],
			);
		}

		return array(
			'ok'               => true,
			'code'             => 'ok',
			'message'          => '',
			'items'            => $built['items'],
			'manual_locations' => $manual,
			'existing_target'  => $existing,
			'warnings'         => $built['warnings'],
		);
	}

	/**
	 * Tạo hoặc cập nhật menu EN, tùy chọn gán vị trí (bỏ qua vị trí đã có menu tay).
	 *
	 * @param list<string> $locations
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     target_menu_id: int,
	 *     assigned: list<string>,
	 *     skipped_manual: list<string>,
	 *     items: list<array<string, mixed>>,
	 *     warnings: list<string>
	 * }
	 */
	public static function sync( int $source_menu_id, array $locations, bool $assign ): array {
		$source = wp_get_nav_menu_object( $source_menu_id );
		if ( ! $source ) {
			return self::sync_fail( 'invalid_menu', __( 'Không tìm thấy menu nguồn.', 'trans' ) );
		}

		$locations = self::normalize_locations( $locations );
		$manual    = self::manual_en_locations( $locations );
		$built     = self::build_item_plans( $source_menu_id, true );
		if ( ! $built['ok'] ) {
			return array(
				'ok'             => false,
				'code'           => $built['code'],
				'message'        => $built['message'],
				'target_menu_id' => 0,
				'assigned'       => array(),
				'skipped_manual' => array_keys( $manual ),
				'items'          => array(),
				'warnings'       => $built['warnings'],
			);
		}

		$target_id = self::mapped_target( $source_menu_id );
		if ( $target_id <= 0 ) {
			$target_id = self::find_managed_by_source( $source_menu_id );
		}
		if ( $target_id <= 0 ) {
			$name = self::english_menu_name( (string) $source->name );
			$created = wp_create_nav_menu( $name );
			if ( is_wp_error( $created ) ) {
				// Trùng tên: tìm menu EN đã có cùng tên managed hoặc dùng tên khác.
				$alt = wp_create_nav_menu( $name . ' EN' );
				if ( is_wp_error( $alt ) ) {
					return self::sync_fail( 'create_failed', $created->get_error_message() );
				}
				$target_id = (int) $alt;
			} else {
				$target_id = (int) $created;
			}
		}

		update_term_meta( $target_id, self::META_SOURCE_MENU, $source_menu_id );

		$applied = self::apply_items( $target_id, $built['items'] );
		self::store_map(
			$source_menu_id,
			$target_id,
			$locations,
			$built['items'],
			$built['warnings']
		);

		$assigned = array();
		$skipped  = array_keys( $manual );
		if ( $assign ) {
			foreach ( $locations as $loc ) {
				if ( isset( $manual[ $loc ] ) ) {
					continue;
				}
				if ( self::assign_location( $loc, SiteStatus::TARGET_SLUG, $target_id ) ) {
					$assigned[] = $loc;
				}
			}
			// Giữ VI ở theme_mod / polylang mặc định; ghi VI nếu location đang trống trong option.
			foreach ( $locations as $loc ) {
				$vi_id = self::theme_location_menu( $loc );
				if ( $vi_id > 0 && self::polylang_location_menu( $loc, SiteStatus::SOURCE_SLUG ) <= 0 ) {
					self::assign_location( $loc, SiteStatus::SOURCE_SLUG, $vi_id );
				}
			}
			self::flush_menu_caches();
		}

		return array(
			'ok'             => true,
			'code'           => 'ok',
			'message'        => $assign
				? __( 'Đã đồng bộ menu tiếng Anh.', 'trans' )
				: __( 'Đã tạo/cập nhật menu tiếng Anh (chưa gán vị trí).', 'trans' ),
			'target_menu_id' => $target_id,
			'assigned'       => $assigned,
			'skipped_manual' => $skipped,
			'items'          => $applied,
			'warnings'       => $built['warnings'],
		);
	}

	/**
	 * @return array<int, array{target_menu_id: int, locations: list<string>, updated_at: string}>
	 */
	public static function maps(): array {
		$raw = get_option( self::OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	public static function is_trans_managed_menu( int $menu_id ): bool {
		if ( $menu_id <= 0 ) {
			return false;
		}
		$source = (int) get_term_meta( $menu_id, self::META_SOURCE_MENU, true );
		if ( $source > 0 ) {
			return true;
		}
		foreach ( self::maps() as $row ) {
			if ( (int) ( $row['target_menu_id'] ?? 0 ) === $menu_id ) {
				return true;
			}
		}

		return false;
	}

	public static function polylang_location_menu( string $location, string $lang ): int {
		$theme = (string) get_option( 'stylesheet' );
		$nav   = self::read_nav_menus();
		$id    = (int) ( $nav[ $theme ][ $location ][ $lang ] ?? 0 );

		return $id > 0 && term_exists( $id, 'nav_menu' ) ? $id : 0;
	}

	public static function theme_location_menu( string $location ): int {
		// Đọc option thô — tránh đệ quy qua filter theme_mod_nav_menu_locations.
		$theme = (string) get_option( 'stylesheet' );
		$mods  = get_option( 'theme_mods_' . $theme );
		if ( ! is_array( $mods ) || ! isset( $mods['nav_menu_locations'] ) || ! is_array( $mods['nav_menu_locations'] ) ) {
			return 0;
		}
		$id = (int) ( $mods['nav_menu_locations'][ $location ] ?? 0 );

		return $id > 0 ? $id : 0;
	}

	/**
	 * Menu VI dùng cho fallback frontend (không sửa menu VI).
	 */
	public static function fallback_source_for_location( string $location ): int {
		$vi = self::polylang_location_menu( $location, SiteStatus::SOURCE_SLUG );
		if ( $vi > 0 ) {
			return $vi;
		}

		return self::theme_location_menu( $location );
	}

	/**
	 * @param list<string> $locations
	 * @return array<string, int> location => manual EN menu id
	 */
	public static function manual_en_locations( array $locations ): array {
		$manual = array();
		foreach ( $locations as $loc ) {
			$en = self::polylang_location_menu( $loc, SiteStatus::TARGET_SLUG );
			if ( $en > 0 && ! self::is_trans_managed_menu( $en ) ) {
				$manual[ $loc ] = $en;
			}
		}

		return $manual;
	}

	public static function assign_location( string $location, string $lang, int $menu_id ): bool {
		$theme = (string) get_option( 'stylesheet' );
		$nav   = self::read_nav_menus();
		if ( ! isset( $nav[ $theme ] ) || ! is_array( $nav[ $theme ] ) ) {
			$nav[ $theme ] = array();
		}
		if ( ! isset( $nav[ $theme ][ $location ] ) || ! is_array( $nav[ $theme ][ $location ] ) ) {
			$nav[ $theme ][ $location ] = array();
		}
		$nav[ $theme ][ $location ][ $lang ] = $menu_id;

		return self::write_nav_menus( $nav );
	}

	/**
	 * Gán menu EN Trans đang có vào vị trí — không dịch lại, không tạo menu mới.
	 * Bỏ qua vị trí đã có menu EN chỉnh tay.
	 *
	 * @param list<string> $locations
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     assigned: list<string>,
	 *     skipped_manual: list<string>,
	 *     missing: list<string>,
	 *     target_menu_id: int
	 * }
	 */
	public static function assign_existing( array $locations ): array {
		$locations = self::normalize_locations( $locations );
		if ( array() === $locations ) {
			return array(
				'ok'             => false,
				'code'           => 'no_locations',
				'message'        => __( 'Chưa chọn vị trí để gán.', 'trans' ),
				'assigned'       => array(),
				'skipped_manual' => array(),
				'missing'        => array(),
				'target_menu_id' => 0,
			);
		}

		$manual  = self::manual_en_locations( $locations );
		$target  = self::find_managed_en_menu_for_locations( $locations );
		$assigned = array();
		$missing  = array();

		if ( $target <= 0 ) {
			return array(
				'ok'             => false,
				'code'           => 'no_en_menu',
				'message'        => __( 'Chưa có menu EN do Trans quản lý để gán. Hãy tạo/cập nhật menu trước.', 'trans' ),
				'assigned'       => array(),
				'skipped_manual' => array_keys( $manual ),
				'missing'        => $locations,
				'target_menu_id' => 0,
			);
		}

		foreach ( $locations as $loc ) {
			if ( isset( $manual[ $loc ] ) ) {
				continue;
			}
			if ( self::assign_location( $loc, SiteStatus::TARGET_SLUG, $target ) ) {
				$assigned[] = $loc;
				$vi_id      = self::theme_location_menu( $loc );
				if ( $vi_id > 0 && self::polylang_location_menu( $loc, SiteStatus::SOURCE_SLUG ) <= 0 ) {
					self::assign_location( $loc, SiteStatus::SOURCE_SLUG, $vi_id );
				}
			} else {
				$missing[] = $loc;
			}
		}

		self::flush_menu_caches();

		$ok = array() !== $assigned;
		return array(
			'ok'             => $ok,
			'code'           => $ok ? 'assigned' : 'assign_failed',
			'message'        => $ok
				? __( 'Đã gán menu EN hiện có vào vị trí đã chọn (không dịch lại).', 'trans' )
				: __( 'Không gán được vị trí nào (có thể đều là menu chỉnh tay).', 'trans' ),
			'assigned'       => $assigned,
			'skipped_manual' => array_keys( $manual ),
			'missing'        => $missing,
			'target_menu_id' => $target,
		);
	}

	/**
	 * @param list<string> $locations
	 */
	public static function find_managed_en_menu_for_locations( array $locations ): int {
		foreach ( $locations as $loc ) {
			$en = self::polylang_location_menu( $loc, SiteStatus::TARGET_SLUG );
			if ( $en > 0 && self::is_trans_managed_menu( $en ) ) {
				return $en;
			}
		}
		foreach ( self::maps() as $row ) {
			$tid = (int) ( $row['target_menu_id'] ?? 0 );
			if ( $tid > 0 && self::is_trans_managed_menu( $tid ) && term_exists( $tid, 'nav_menu' ) ) {
				return $tid;
			}
		}
		$menus = wp_get_nav_menus();
		foreach ( $menus as $menu ) {
			$id = (int) $menu->term_id;
			if ( self::is_trans_managed_menu( $id ) ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Preview đổi nhãn menu EN theo tiêu đề đối tượng EN công khai (không gọi API).
	 *
	 * @param list<int> $item_ids
	 * @return array{ok: bool, code: string, message: string, rows: list<array<string, mixed>>}
	 */
	public static function preview_relabel_from_objects( int $en_menu_id, array $item_ids ): array {
		if ( ! self::is_trans_managed_menu( $en_menu_id ) ) {
			return array(
				'ok'      => false,
				'code'    => 'not_managed',
				'message' => __( 'Chỉ cập nhật nhãn trên menu EN do Trans quản lý.', 'trans' ),
				'rows'    => array(),
			);
		}
		$items = wp_get_nav_menu_items( $en_menu_id, array( 'post_status' => 'any' ) );
		if ( ! is_array( $items ) ) {
			$items = array();
		}
		$want = array();
		foreach ( $item_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$want[ $id ] = true;
			}
		}
		$rows = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$id = (int) $item->ID;
			if ( array() !== $want && ! isset( $want[ $id ] ) ) {
				continue;
			}
			$resolved = EnNav::resolve_menu_item( $item );
			$new      = self::public_title_for_resolved( $resolved );
			$old      = (string) ( $item->title ?? '' );
			$rows[]   = array(
				'item_id'   => $id,
				'old_title' => $old,
				'new_title' => $new,
				'changed'   => '' !== $new && $new !== $old,
				'usable'    => ! empty( $resolved['usable'] ),
				'status'    => (string) ( $resolved['status'] ?? '' ),
				'url'       => (string) ( $resolved['url'] ?? '' ),
			);
		}

		return array(
			'ok'      => true,
			'code'    => 'preview',
			'message' => __( 'Xem trước nhãn từ đối tượng EN. Chưa ghi menu.', 'trans' ),
			'rows'    => $rows,
		);
	}

	/**
	 * @param list<int> $item_ids
	 * @return array{ok: bool, code: string, message: string, updated: int}
	 */
	public static function apply_relabel_from_objects( int $en_menu_id, array $item_ids ): array {
		$preview = self::preview_relabel_from_objects( $en_menu_id, $item_ids );
		if ( ! $preview['ok'] ) {
			return array(
				'ok'      => false,
				'code'    => $preview['code'],
				'message' => $preview['message'],
				'updated' => 0,
			);
		}
		$updated = 0;
		foreach ( $preview['rows'] as $row ) {
			if ( empty( $row['changed'] ) || '' === (string) $row['new_title'] ) {
				continue;
			}
			$item_id = (int) $row['item_id'];
			// Chỉ đổi post_title — giữ object/URL/meta/parent/menu_order.
			$result  = wp_update_post(
				array(
					'ID'         => $item_id,
					'post_title' => (string) $row['new_title'],
				),
				true
			);
			if ( ! is_wp_error( $result ) && (int) $result === $item_id ) {
				++$updated;
			}
		}
		self::flush_menu_caches();

		return array(
			'ok'      => true,
			'code'    => 'relabeled',
			'message' => sprintf(
				/* translators: %d: updated count. */
				__( 'Đã cập nhật %d nhãn từ đối tượng EN.', 'trans' ),
				$updated
			),
			'updated' => $updated,
		);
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
	public static function public_title_for_resolved( array $resolved ): string {
		if ( empty( $resolved['usable'] ) ) {
			return '';
		}
		$id   = (int) ( $resolved['object_id'] ?? 0 );
		$type = (string) ( $resolved['object_type'] ?? '' );
		if ( $id <= 0 ) {
			if ( 'home' === $type ) {
				return __( 'Home', 'trans' );
			}

			return '';
		}
		if ( taxonomy_exists( $type ) ) {
			$term = get_term( $id, $type );

			return ( $term && ! is_wp_error( $term ) ) ? (string) $term->name : '';
		}
		if ( post_type_exists( $type ) || 'page' === $type || 'post' === $type ) {
			$post = get_post( $id );

			return $post instanceof \WP_Post ? (string) $post->post_title : '';
		}

		return '';
	}

	public static function flush_menu_caches(): void {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' );
		}
		clean_term_cache( array(), 'nav_menu' );
	}

	/**
	 * @return array{ok: bool, code: string, message: string, items: list<array<string, mixed>>, warnings: list<string>}
	 */
	private static function build_item_plans( int $source_menu_id, bool $translate ): array {
		$raw = wp_get_nav_menu_items( $source_menu_id, array( 'post_status' => 'publish' ) );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$warnings = array();
		$labels   = array();
		$plans    = array();
		foreach ( $raw as $item ) {
			$plan = self::plan_for_item( $item, $warnings );
			$plans[] = $plan;
			if ( '' !== $plan['title'] ) {
				$labels[] = $plan['title'];
			}
			if ( '' !== $plan['description'] ) {
				$labels[] = $plan['description'];
			}
		}

		$translated = array();
		if ( $translate && array() !== $labels ) {
			$result = Translator::translate_plain_texts( $labels );
			if ( ! $result['ok'] ) {
				return array(
					'ok'       => false,
					'code'     => $result['code'],
					'message'  => $result['message'],
					'items'    => array(),
					'warnings' => $warnings,
				);
			}
			$translated = $result['texts'];
		}

		$items = array();
		foreach ( $plans as $plan ) {
			$title_en = $plan['title'];
			$desc_en  = $plan['description'];
			if ( $translate ) {
				if ( isset( $translated[ $plan['title'] ] ) ) {
					$title_en = $translated[ $plan['title'] ];
				}
				if ( '' !== $plan['description'] && isset( $translated[ $plan['description'] ] ) ) {
					$desc_en = $translated[ $plan['description'] ];
				}
			} elseif ( FakeProvider::enabled() ) {
				// Preview Fake: hiện nhãn dự kiến.
				$title_en = '' !== $plan['title'] ? FakeProvider::translate( $plan['title'] ) : '';
				$desc_en  = '' !== $plan['description'] ? FakeProvider::translate( $plan['description'] ) : '';
			}
			$plan['title_en']       = $title_en;
			$plan['description_en'] = $desc_en;
			$items[]                = $plan;
		}

		return array(
			'ok'       => true,
			'code'     => 'ok',
			'message'  => '',
			'items'    => $items,
			'warnings' => $warnings,
		);
	}

	/**
	 * @param object       $item
	 * @param list<string> $warnings
	 * @return array<string, mixed>
	 */
	private static function plan_for_item( object $item, array &$warnings ): array {
		$source_item_id = (int) $item->ID;
		$type           = (string) $item->type;
		$object         = (string) $item->object;
		$object_id      = (int) $item->object_id;
		$url            = (string) $item->url;
		$title          = (string) $item->title;
		$description    = (string) ( $item->description ?? '' );
		$parent         = (int) $item->menu_item_parent;
		$classes        = is_array( $item->classes ?? null ) ? $item->classes : array();

		$resolved = EnNav::resolve_menu_item( $item );
		$flag     = (string) $resolved['status'];
		$note     = (string) $resolved['label_hint'];

		if ( EnNav::STATUS_SWITCHER === $flag ) {
			return array(
				'source_item_id' => $source_item_id,
				'parent'         => $parent,
				'menu_order'     => (int) $item->menu_order,
				'type'           => $type,
				'object'         => $object,
				'object_id'      => $object_id,
				'url'            => $url,
				'title'          => $title,
				'title_en'       => $title,
				'description'    => $description,
				'description_en' => $description,
				'classes'        => $classes,
				'target'         => (string) ( $item->target ?? '' ),
				'xfn'            => (string) ( $item->xfn ?? '' ),
				'flag'           => 'lang_switcher',
				'note'           => __( 'Giữ nút chuyển ngôn ngữ.', 'trans' ),
				'is_switcher'    => true,
			);
		}

		if ( $resolved['usable'] && '' !== $resolved['url'] ) {
			$url = $resolved['url'];
			if ( $resolved['object_id'] > 0 ) {
				$object_id = $resolved['object_id'];
				if ( taxonomy_exists( $resolved['object_type'] ) ) {
					$type   = 'taxonomy';
					$object = $resolved['object_type'];
				} elseif ( post_type_exists( $resolved['object_type'] ) ) {
					$type   = 'post_type';
					$object = $resolved['object_type'];
				}
			}
			if ( EnNav::STATUS_HOME === $flag ) {
				$note = __( 'Home EN.', 'trans' );
			} elseif ( '' === $note ) {
				$note = EnNav::status_label( $flag );
			}
		} else {
			// Giữ object/url nguồn trong menu EN (cấu trúc); frontend sẽ ẩn khi render.
			if ( in_array( $flag, array( EnNav::STATUS_MISSING, EnNav::STATUS_DRAFT, EnNav::STATUS_WRONG_LANG ), true ) ) {
				$flag = 'missing_translation';
			}
			if ( '' === $note ) {
				$note = EnNav::status_label( (string) $resolved['status'] );
			}
			$warnings[] = $note;
		}

		return array(
			'source_item_id' => $source_item_id,
			'parent'         => $parent,
			'menu_order'     => (int) $item->menu_order,
			'type'           => $type,
			'object'         => $object,
			'object_id'      => $object_id,
			'url'            => $url,
			'title'          => $title,
			'title_en'       => $title,
			'description'    => $description,
			'description_en' => $description,
			'classes'        => $classes,
			'target'         => (string) ( $item->target ?? '' ),
			'xfn'            => (string) ( $item->xfn ?? '' ),
			'flag'           => $flag,
			'note'           => $note,
			'is_switcher'    => false,
			'source_object'  => (int) $item->object_id,
			'nav_status'     => (string) $resolved['status'],
		);
	}

	/**
	 * @param list<array<string, mixed>> $plans
	 * @return list<array<string, mixed>>
	 */
	private static function apply_items( int $target_menu_id, array $plans ): array {
		$existing = wp_get_nav_menu_items( $target_menu_id, array( 'post_status' => 'any' ) );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}
		$by_source = array();
		foreach ( $existing as $item ) {
			$sid = (int) get_post_meta( (int) $item->ID, self::META_SOURCE_ITEM, true );
			if ( $sid > 0 ) {
				$by_source[ $sid ] = (int) $item->ID;
			}
		}

		$id_map = array(); // source item id => target item id
		$out    = array();

		// Pass 1: tạo/cập nhật không parent.
		foreach ( $plans as $plan ) {
			$source_item_id = (int) $plan['source_item_id'];
			$item_data      = array(
				'menu-item-title'     => (string) $plan['title_en'],
				'menu-item-status'    => 'publish',
				'menu-item-type'      => (string) $plan['type'],
				'menu-item-object'    => (string) $plan['object'],
				'menu-item-object-id' => (int) $plan['object_id'],
				'menu-item-url'       => (string) $plan['url'],
				'menu-item-target'    => (string) $plan['target'],
				'menu-item-xfn'       => (string) $plan['xfn'],
				'menu-item-classes'   => implode( ' ', array_filter( array_map( 'strval', (array) $plan['classes'] ) ) ),
				'menu-item-position'  => (int) $plan['menu_order'],
				'menu-item-attr-title'=> '',
				'menu-item-description' => (string) $plan['description_en'],
				'menu-item-parent-id' => 0,
			);

			$target_item_id = $by_source[ $source_item_id ] ?? 0;
			if ( $target_item_id > 0 ) {
				$item_data['menu-item-db-id'] = $target_item_id;
				$result = wp_update_nav_menu_item( $target_menu_id, $target_item_id, $item_data );
			} else {
				$result = wp_update_nav_menu_item( $target_menu_id, 0, $item_data );
			}
			if ( is_wp_error( $result ) ) {
				$plan['flag'] = 'error';
				$plan['note'] = $result->get_error_message();
				$out[]        = $plan;
				continue;
			}
			$target_item_id = (int) $result;
			$id_map[ $source_item_id ] = $target_item_id;
			update_post_meta( $target_item_id, self::META_SOURCE_ITEM, $source_item_id );
			self::copy_item_meta( $source_item_id, $target_item_id );
			$plan['target_item_id'] = $target_item_id;
			$out[]                  = $plan;
		}

		// Pass 2: gắn parent theo map.
		foreach ( $plans as $plan ) {
			$source_item_id = (int) $plan['source_item_id'];
			$parent_source  = (int) $plan['parent'];
			if ( $parent_source <= 0 || ! isset( $id_map[ $source_item_id ] ) ) {
				continue;
			}
			$parent_target = $id_map[ $parent_source ] ?? 0;
			wp_update_nav_menu_item(
				$target_menu_id,
				$id_map[ $source_item_id ],
				array(
					'menu-item-parent-id' => $parent_target,
					'menu-item-title'     => (string) $plan['title_en'],
					'menu-item-status'    => 'publish',
					'menu-item-type'      => (string) $plan['type'],
					'menu-item-object'    => (string) $plan['object'],
					'menu-item-object-id' => (int) $plan['object_id'],
					'menu-item-url'       => (string) $plan['url'],
					'menu-item-position'  => (int) $plan['menu_order'],
				)
			);
		}

		// Xóa mục Trans cũ không còn trong nguồn (giữ mục tay không có META_SOURCE_ITEM).
		$keep = array_values( $id_map );
		foreach ( $existing as $item ) {
			$sid = (int) get_post_meta( (int) $item->ID, self::META_SOURCE_ITEM, true );
			if ( $sid > 0 && ! in_array( (int) $item->ID, $keep, true ) ) {
				wp_delete_post( (int) $item->ID, true );
			}
		}

		return $out;
	}

	private static function copy_item_meta( int $source_item_id, int $target_item_id ): void {
		foreach ( self::COPY_META as $key ) {
			$value = get_post_meta( $source_item_id, $key, true );
			if ( '' === $value || null === $value ) {
				delete_post_meta( $target_item_id, $key );
				continue;
			}
			update_post_meta( $target_item_id, $key, $value );
		}
	}

	private static function is_language_switcher( object $item ): bool {
		$url = (string) ( $item->url ?? '' );
		if ( '#pll_switcher' === $url ) {
			return true;
		}
		$pll = get_post_meta( (int) $item->ID, '_pll_menu_item', true );

		return is_array( $pll ) && array() !== $pll;
	}

	private static function english_menu_name( string $source_name ): string {
		$base = trim( $source_name );
		if ( '' === $base ) {
			$base = 'Menu';
		}
		if ( ! str_contains( strtolower( $base ), 'en' ) ) {
			$base .= ' EN';
		}

		return $base;
	}

	private static function mapped_target( int $source_menu_id ): int {
		$maps = self::maps();
		$id   = (int) ( $maps[ $source_menu_id ]['target_menu_id'] ?? 0 );
		if ( $id > 0 && term_exists( $id, 'nav_menu' ) ) {
			return $id;
		}

		return 0;
	}

	private static function find_managed_by_source( int $source_menu_id ): int {
		$menus = wp_get_nav_menus();
		foreach ( $menus as $menu ) {
			$sid = (int) get_term_meta( (int) $menu->term_id, self::META_SOURCE_MENU, true );
			if ( $sid === $source_menu_id ) {
				return (int) $menu->term_id;
			}
		}

		return 0;
	}

	/**
	 * @param list<string>               $locations
	 * @param list<array<string, mixed>> $items
	 * @param list<string>               $warnings
	 */
	private static function store_map( int $source_id, int $target_id, array $locations, array $items, array $warnings ): void {
		$maps = self::maps();
		$maps[ $source_id ] = array(
			'target_menu_id' => $target_id,
			'locations'      => array_values( $locations ),
			'updated_at'     => gmdate( 'c' ),
			'item_count'     => count( $items ),
			'warnings'       => array_values( $warnings ),
		);
		update_option( self::OPTION, $maps, false );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function read_nav_menus(): array {
		if ( function_exists( 'PLL' ) ) {
			$pll = PLL();
			if ( is_object( $pll ) && isset( $pll->options ) && is_object( $pll->options ) && method_exists( $pll->options, 'get' ) ) {
				$nav = $pll->options->get( 'nav_menus' );
				return is_array( $nav ) ? $nav : array();
			}
		}
		$opts = get_option( 'polylang' );
		if ( is_array( $opts ) && isset( $opts['nav_menus'] ) && is_array( $opts['nav_menus'] ) ) {
			return $opts['nav_menus'];
		}

		return array();
	}

	/**
	 * @param array<string, mixed> $nav
	 */
	private static function write_nav_menus( array $nav ): bool {
		if ( function_exists( 'PLL' ) ) {
			$pll = PLL();
			if ( is_object( $pll ) && isset( $pll->options ) && is_object( $pll->options ) && method_exists( $pll->options, 'set' ) ) {
				// Polylang 3.7+ luôn trả WP_Error; thành công khi không có lỗi blocking.
				$result = $pll->options->set( 'nav_menus', $nav );
				if ( $result instanceof \WP_Error && $result->has_errors() ) {
					return false;
				}
				// Ghi DB ngay — không chờ shutdown (admin-post redirect / CLI dễ mất gán EN).
				if ( method_exists( $pll->options, 'save' ) ) {
					$pll->options->save();
				}

				return true;
			}
		}
		$opts = get_option( 'polylang' );
		if ( ! is_array( $opts ) ) {
			$opts = array();
		}
		$opts['nav_menus'] = $nav;

		return false !== update_option( 'polylang', $opts );
	}

	/**
	 * @param list<string> $locations
	 * @return list<string>
	 */
	private static function normalize_locations( array $locations ): array {
		$valid = array_keys( self::locations() );
		$out   = array();
		foreach ( $locations as $loc ) {
			$loc = sanitize_key( (string) $loc );
			if ( in_array( $loc, $valid, true ) ) {
				$out[ $loc ] = $loc;
			}
		}

		return array_values( $out );
	}

	/**
	 * @return array{ok: bool, code: string, message: string, items: list<array<string, mixed>>, manual_locations: array<string, int>, existing_target: int, warnings: list<string>}
	 */
	private static function empty_preview( string $code, string $message ): array {
		return array(
			'ok'               => false,
			'code'             => $code,
			'message'          => $message,
			'items'            => array(),
			'manual_locations' => array(),
			'existing_target'  => 0,
			'warnings'         => array(),
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, target_menu_id: int, assigned: list<string>, skipped_manual: list<string>, items: list<array<string, mixed>>, warnings: list<string>}
	 */
	private static function sync_fail( string $code, string $message ): array {
		return array(
			'ok'             => false,
			'code'           => $code,
			'message'        => $message,
			'target_menu_id' => 0,
			'assigned'       => array(),
			'skipped_manual' => array(),
			'items'          => array(),
			'warnings'       => array(),
		);
	}
}
