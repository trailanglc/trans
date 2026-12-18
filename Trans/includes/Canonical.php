<?php
/**
 * Một nguồn canonical: Rank Math. Tắt bản trùng từ child theme / core.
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
 * Child theme custom_flatsome gọi lại rel_canonical() → trùng với Rank Math
 * và trên Home EN thường in nhầm URL VI. Trans gỡ hook đó; giữ Rank Math.
 */
final class Canonical {

	/** Query params không được nằm trong canonical. */
	private const STRIP_QUERY = array( 'nocache', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid' );

	public static function register(): void {
		add_action( 'wp', array( self::class, 'remove_duplicate_sources' ), 20 );
		add_action( 'wp_head', array( self::class, 'remove_duplicate_sources' ), 0 );
		add_filter( 'rank_math/frontend/canonical', array( self::class, 'filter_rank_math_canonical' ), 20 );
		add_filter( 'rank_math/frontend/breadcrumb/items', array( self::class, 'filter_breadcrumb_items' ), 20 );
		add_action( 'edit_form_after_title', array( self::class, 'warn_manual_vi_canonical' ), 15 );
	}

	/**
	 * Gỡ custom_flatsome::my_rel_canonical và core rel_canonical (Rank Math tự in).
	 */
	public static function remove_duplicate_sources(): void {
		// Preserve WordPress canonical output on installations without Rank Math.
		if ( ! defined( 'RANK_MATH_VERSION' ) ) {
			return;
		}
		remove_action( 'wp_head', 'rel_canonical' );

		global $wp_filter;
		if ( ! isset( $wp_filter['wp_head'] ) || ! is_object( $wp_filter['wp_head'] ) ) {
			return;
		}

		foreach ( $wp_filter['wp_head']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$fn = $callback['function'] ?? null;
				if ( ! is_array( $fn ) || ! isset( $fn[0], $fn[1] ) ) {
					continue;
				}
				$obj = $fn[0];
				$class = is_object( $obj ) ? get_class( $obj ) : ( is_string( $obj ) ? $obj : '' );
				$legacy = 'my_rel_canonical' === $fn[1] && ( 'custom_flatsome' === strtolower( $class ) || str_ends_with( strtolower( $class ), '\\custom_flatsome' ) );
				if ( ! apply_filters( 'trans_duplicate_canonical_callback', $legacy, $fn ) ) {
					continue;
				}
				remove_action( 'wp_head', $fn, (int) $priority );
			}
		}
	}

	/**
	 * @param mixed $canonical
	 * @return mixed
	 */
	public static function filter_rank_math_canonical( $canonical ) {
		if ( ! is_string( $canonical ) || '' === $canonical ) {
			return $canonical;
		}

		// Rank Math ép front page = home_url() — Polylang thường không lọc lời gọi từ Rank Math
		// → Home EN bị in / thay vì /en/. Sửa bằng pll_home_url / permalink trang chủ ngôn ngữ.
		if ( ! is_admin() && function_exists( 'pll_current_language' ) && is_front_page() ) {
			$lang = pll_current_language( 'slug' );
			if ( is_string( $lang ) && '' !== $lang ) {
				$fixed = self::language_home_url( $lang );
				if ( '' !== $fixed && ( ! get_queried_object_id() || '' === trim( (string) get_post_meta( get_queried_object_id(), 'rank_math_canonical_url', true ) ) ) ) {
					$canonical = $fixed;
				}
			}
		}

		// Site-specific canonical query rules belong to an explicitly configured adapter.
		// Preserve Rank Math's generated URL unless that adapter is installed.

		$custom = apply_filters( 'trans_canonical_url', $canonical );
		return self::strip_noise_query( is_string( $custom ) && '' !== $custom ? $custom : $canonical );
	}

	/** Change only Rank Math's actual home crumb, not custom breadcrumbs/other links. */
	public static function filter_breadcrumb_items( array $crumbs ): array {
		if ( is_admin() || ! function_exists( 'pll_current_language' ) || SiteStatus::TARGET_SLUG !== pll_current_language( 'slug' )
			|| empty( $crumbs[0][1] ) || ! is_string( $crumbs[0][1] ) ) {
			return $crumbs;
		}
		$source_homes = array( (string) get_option( 'home' ), self::language_home_url( SiteStatus::SOURCE_SLUG ) );
		foreach ( $source_homes as $source ) {
			if ( '' !== $source && EnNav::same_route( $crumbs[0][1], $source ) ) {
				$target = self::language_home_url( SiteStatus::TARGET_SLUG );
				if ( '' !== $target ) {
					$crumbs[0][1] = $target;
				}
				break;
			}
		}
		return $crumbs;
	}

	/**
	 * URL trang chủ đúng ngôn ngữ (permalink trang tĩnh nếu có).
	 */
	public static function language_home_url( string $lang ): string {
		$front = (int) get_option( 'page_on_front' );
		if ( 'page' === get_option( 'show_on_front' ) && $front > 0 && function_exists( 'pll_get_post' ) ) {
			$translated = (int) pll_get_post( $front, $lang );
			if ( $translated > 0 && 'publish' === get_post_status( $translated ) && '' === (string) get_post_field( 'post_password', $translated ) ) {
				$link = get_permalink( $translated );
				if ( is_string( $link ) && '' !== $link ) {
					return $link;
				}
			}
			return '';
		}
		if ( function_exists( 'pll_home_url' ) ) {
			$home = pll_home_url( $lang );
			if ( is_string( $home ) && '' !== $home ) {
				return $home;
			}
		}

		return '';
	}

	public static function strip_noise_query( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['query'] ) ) {
			return $url;
		}
		parse_str( (string) $parts['query'], $query );
		if ( ! is_array( $query ) || array() === $query ) {
			return $url;
		}
		$changed = false;
		foreach ( self::STRIP_QUERY as $key ) {
			if ( array_key_exists( $key, $query ) ) {
				unset( $query[ $key ] );
				$changed = true;
			}
		}
		if ( ! $changed ) {
			return $url;
		}

		$rebuild = ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '' );
		if ( isset( $parts['host'] ) ) {
			$rebuild .= $parts['host'];
		}
		if ( isset( $parts['port'] ) ) {
			$rebuild .= ':' . $parts['port'];
		}
		$rebuild .= $parts['path'] ?? '';
		if ( array() !== $query ) {
			$rebuild .= '?' . build_query( $query );
		}
		if ( ! empty( $parts['fragment'] ) ) {
			$rebuild .= '#' . $parts['fragment'];
		}

		return $rebuild;
	}

	/**
	 * Cảnh báo khi Rank Math tay trỏ sang URL ngôn ngữ khác — không tự ghi đè.
	 */
	public static function warn_manual_vi_canonical( \WP_Post $post ): void {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, Capabilities::engine_post_types(), true ) ) {
			return;
		}
		$map = Languages::resolve();
		if ( ! $map->readiness()['ok'] ) {
			return;
		}
		$lang = $map->language( (int) $post->ID );
		if ( null === $lang ) {
			return;
		}
		$manual = get_post_meta( $post->ID, 'rank_math_canonical_url', true );
		if ( ! is_string( $manual ) || '' === trim( $manual ) ) {
			return;
		}
		$manual = trim( $manual );
		$other = SiteStatus::TARGET_SLUG === $lang ? SiteStatus::SOURCE_SLUG : SiteStatus::TARGET_SLUG;
		$other_home = self::language_home_url( $other );
		$looks_wrong = '' !== $other_home && EnNav::same_route( $manual, $other_home );
		$absolute = EnNav::local_url( $manual );
		if ( ! $looks_wrong && null !== $absolute ) {
			$id = (int) url_to_postid( $absolute );
			$looks_wrong = $id > 0 && $map->language( $id ) === $other;
		}

		if ( ! $looks_wrong ) {
			return;
		}

		echo '<div class="notice notice-warning inline"><p>';
		echo esc_html__(
			'Trans: Rank Math canonical đang trỏ URL ngôn ngữ khác với bản đang sửa. Không tự ghi đè — hãy đối chiếu ý định SEO trước khi đổi tay.',
			'trans'
		);
		echo ' <code>' . esc_html( $manual ) . '</code>';
		echo '</p></div>';
	}
}
