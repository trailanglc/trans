<?php
/**
 * Quyền tập trung cho Trans (M4 mở rộng được sau).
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
 * Mọi kiểm tra quyền bulk/admin đi qua lớp này.
 */
final class Capabilities {

	public const MANAGE = 'manage_options';

	public static function can_manage_bulk( int $user_id = 0 ): bool {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		return (bool) apply_filters( 'trans_can_manage_bulk', user_can( $user_id, self::MANAGE ), $user_id );
	}

	public static function can_start_batch( int $user_id = 0 ): bool {
		return self::can_manage_bulk( $user_id );
	}

	public static function can_control_batch( int $user_id = 0 ): bool {
		return self::can_manage_bulk( $user_id );
	}

	public static function can_operate_source( int $user_id, int $post_id ): bool {
		if ( ! self::can_manage_bulk( $user_id ) ) {
			return false;
		}

		return user_can( $user_id, 'edit_post', $post_id );
	}

	/**
	 * CPT engine hỗ trợ (Enqueue + Bulk dùng chung).
	 *
	 * @return list<string>
	 */
	public static function engine_post_types(): array {
		return array( 'post', 'page', 'blocks' );
	}

	public static function supports_post_type( string $type ): bool {
		return in_array( $type, self::supported_post_types(), true );
	}

	/**
	 * @return list<string>
	 */
	public static function supported_post_types(): array {
		$types = self::engine_post_types();
		$extra = apply_filters( 'trans_bulk_post_types', array() );
		if ( is_array( $extra ) ) {
			foreach ( $extra as $type ) {
				if ( ! is_string( $type ) || '' === $type || ! post_type_exists( $type ) ) {
					continue;
				}
				// Chỉ nhận CPT có adapter tương thích (mặc định: nằm trong engine hoặc filter xác nhận).
				$ok = in_array( $type, self::engine_post_types(), true )
					|| (bool) apply_filters( 'trans_post_type_has_adapter', false, $type );
				if ( $ok ) {
					$types[] = $type;
				}
			}
		}
		$out = array();
		foreach ( $types as $type ) {
			if ( is_string( $type ) && '' !== $type && post_type_exists( $type ) ) {
				$out[ $type ] = $type;
			}
		}

		return array_values( $out );
	}

	/**
	 * @return list<string>
	 */
	public static function bulk_post_types(): array {
		return self::supported_post_types();
	}
}
