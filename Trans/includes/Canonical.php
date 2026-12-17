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
		add_action( 'edit_form_after_title', array( self::class, 'warn_manual_vi_canonical' ), 15 );
	}

	/**
	 * Gỡ custom_flatsome::my_rel_canonical và core rel_canonical (Rank Math tự in).
	 */
	public static function remove_duplicate_sources(): void {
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
				if ( 'my_rel_canonical' !== (string) $fn[1] ) {
					continue;
				}
				$obj = $fn[0];
				if ( ! is_object( $obj ) ) {
					continue;
				}
				$class = get_class( $obj );
				if ( 'custom_flatsome' !== $class && ! str_ends_with( $class, '\\custom_flatsome' ) ) {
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
				if ( '' !== $fixed ) {
					$canonical = $fixed;
				}
			}
		}

		// Giữ case item?pubID của child theme (không sửa file theme).
		if ( ! is_admin() && is_page( 'item' ) && isset( $_GET['pubID'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$pub = absint( wp_unslash( $_GET['pubID'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $pub > 0 ) {
				$canonical = add_query_arg( 'pubID', $pub, $canonical );
			}
		}

		return self::strip_noise_query( $canonical );
	}

	/**
	 * URL trang chủ đúng ngôn ngữ (permalink trang tĩnh nếu có).
	 */
	public static function language_home_url( string $lang ): string {
		$front = (int) get_option( 'page_on_front' );
		if ( $front > 0 && function_exists( 'pll_get_post' ) ) {
			$translated = (int) pll_get_post( $front, $lang );
			if ( $translated > 0 ) {
				$link = get_permalink( $translated );
				if ( is_string( $link ) && '' !== $link ) {
					return user_trailingslashit( $link );
				}
			}
		}
		if ( function_exists( 'pll_home_url' ) ) {
			$home = pll_home_url( $lang );
			if ( is_string( $home ) && '' !== $home ) {
				return user_trailingslashit( $home );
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
		$home_host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$link_host = (string) wp_parse_url( $manual, PHP_URL_HOST );
		if ( '' !== $link_host && 0 !== strcasecmp( $link_host, $home_host ) ) {
			return;
		}
		$path = (string) ( wp_parse_url( $manual, PHP_URL_PATH ) ?? '' );
		$is_en_path = str_starts_with( untrailingslashit( $path ), '/' . SiteStatus::TARGET_SLUG )
			|| str_starts_with( untrailingslashit( $path ), '/' . SiteStatus::TARGET_SLUG . '/' );
		$looks_wrong = false;
		if ( SiteStatus::TARGET_SLUG === $lang && ! $is_en_path && '/' !== untrailingslashit( $path ) && '' !== untrailingslashit( $path ) ) {
			// EN post nhưng canonical không mang prefix /en/ (trừ home EN = /en/).
			$en_home = function_exists( 'pll_home_url' ) ? (string) pll_home_url( SiteStatus::TARGET_SLUG ) : '';
			if ( '' === $en_home || untrailingslashit( $manual ) !== untrailingslashit( $en_home ) ) {
				$looks_wrong = true;
			}
		}
		if ( SiteStatus::SOURCE_SLUG === $lang && $is_en_path ) {
			$looks_wrong = true;
		}
		if ( SiteStatus::TARGET_SLUG === $lang ) {
			$vi_home = function_exists( 'pll_home_url' ) ? untrailingslashit( (string) pll_home_url( SiteStatus::SOURCE_SLUG ) ) : untrailingslashit( home_url( '/' ) );
			if ( untrailingslashit( $manual ) === $vi_home ) {
				$looks_wrong = true;
			}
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
