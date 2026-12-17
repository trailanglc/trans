<?php
/**
 * Dấu vân nội dung nguồn.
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
 * Hash các trường M1 thực sự đem đi dịch.
 */
final class Fingerprint {

	public static function of_post( \WP_Post $post ): string {
		return hash(
			'sha256',
			implode(
				"\n",
				array(
					(string) $post->post_type,
					self::normalize( (string) $post->post_title ),
					self::normalize( (string) $post->post_excerpt ),
					self::normalize( (string) $post->post_content ),
				)
			)
		);
	}

	public static function of_fields( string $type, string $title, string $excerpt, string $content ): string {
		return hash(
			'sha256',
			implode(
				"\n",
				array(
					$type,
					self::normalize( $title ),
					self::normalize( $excerpt ),
					self::normalize( $content ),
				)
			)
		);
	}

	/**
	 * Fingerprint nguồn chuẩn: chỉ nội dung (title/excerpt/content).
	 * Rank Math biên tập tay — không đưa vào hash để tránh đánh dấu cần dịch lại / conflict vô cớ.
	 */
	public static function of_source( \WP_Post $post ): string {
		return self::of_post( $post );
	}

	/**
	 * So applied_source_hash đã lưu với nguồn hiện tại.
	 * - current: khớp of_source (nội dung)
	 * - legacy_seo: khớp hash cũ (nội dung + Rank Math) khi cả hai phần chưa đổi — coi như đã đồng bộ
	 * - missing: chưa có baseline
	 * - outdated: nội dung lệch
	 */
	public static function applied_source_state( string $applied, \WP_Post $post ): string {
		if ( '' === $applied ) {
			return 'missing';
		}
		$source = self::of_source( $post );
		if ( hash_equals( $applied, $source ) ) {
			return 'current';
		}
		// Baseline cũ (m3.api.2–3) gồm SEO: nếu vẫn khớp thì nội dung chưa đổi.
		if ( hash_equals( $applied, self::of_post_with_seo( $post ) ) ) {
			return 'legacy_seo';
		}

		return 'outdated';
	}

	/**
	 * Fingerprint bản đích: chỉ nội dung. SEO tay không làm conflict proposal.
	 */
	public static function of_target( \WP_Post $post ): string {
		return self::of_post( $post );
	}

	/**
	 * Hash cũ (policy ≤ m3.api.3): nội dung + các khóa Rank Math đã hỗ trợ.
	 * Giữ để nhận diện baseline legacy; không dùng cho job/proposal mới.
	 */
	public static function of_post_with_seo( \WP_Post $post ): string {
		$parts = array(
			self::of_post( $post ),
		);
		foreach ( RankMath::KEYS as $key ) {
			$value   = get_post_meta( (int) $post->ID, $key, true );
			$parts[] = $key . '=' . self::normalize( is_string( $value ) ? $value : '' );
		}

		return hash( 'sha256', implode( "\n", $parts ) );
	}

	private static function normalize( string $value ): string {
		return str_replace( array( "\r\n", "\r" ), "\n", $value );
	}
}
