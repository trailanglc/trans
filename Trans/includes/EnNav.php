<?php
/**
 * Quy tắc chọn URL tiếng Anh dùng chung (menu, footer, link nội bộ).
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
 * Resolve đích EN qua Polylang + permalink thật. Không ghép /en/ vào slug Việt.
 */
final class EnNav {

	public const STATUS_CONFIRMED   = 'confirmed_en';
	public const STATUS_HOME        = 'home_en';
	public const STATUS_MISSING     = 'missing_en';
	public const STATUS_DRAFT       = 'draft_en';
	public const STATUS_WRONG_LANG  = 'wrong_lang';
	public const STATUS_EXTERNAL    = 'external';
	public const STATUS_MAILTO_TEL  = 'mailto_tel';
	public const STATUS_ANCHOR      = 'anchor';
	public const STATUS_SWITCHER    = 'switcher';

	public const OPTION_GENERATION = 'trans_en_nav_generation';

	/**
	 * @return array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * }
	 */
	public static function empty_result( string $status = self::STATUS_MISSING ): array {
		return array(
			'status'      => $status,
			'url'         => '',
			'object_type' => '',
			'object_id'   => 0,
			'source_id'   => 0,
			'label_hint'  => '',
			'usable'      => false,
		);
	}

	/**
	 * Resolve từ menu item WordPress (object đã hydrate).
	 *
	 * @return array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * }
	 */
	public static function resolve_menu_item( object $item ): array {
		$url = (string) ( $item->url ?? '' );
		if ( self::is_switcher_item( $item ) ) {
			return array_merge(
				self::empty_result( self::STATUS_SWITCHER ),
				array(
					'url'    => $url,
					'usable' => true,
				)
			);
		}

		$type      = (string) ( $item->type ?? '' );
		$object    = (string) ( $item->object ?? '' );
		$object_id = (int) ( $item->object_id ?? 0 );

		if ( 'custom' === $type ) {
			return self::resolve_url( $url );
		}

		if ( 'taxonomy' === $type && $object_id > 0 ) {
			$taxonomy = '' !== $object ? $object : 'category';

			return self::resolve_term( $object_id, $taxonomy );
		}

		if ( $object_id > 0 && 'post_type' === $type ) {
			return self::resolve_post( $object_id );
		}

		if ( '' !== $url ) {
			return self::resolve_url( $url );
		}

		return self::empty_result( self::STATUS_MISSING );
	}

	/**
	 * @return array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * }
	 */
	public static function resolve_post( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return self::empty_result( self::STATUS_MISSING );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return self::empty_result( self::STATUS_MISSING );
		}

		$map  = Languages::resolve();
		$lang = $map->language( $post_id );
		$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;

		// Đã là bản EN publish.
		if ( SiteStatus::TARGET_SLUG === $lang ) {
			if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
				return array(
					'status'      => self::STATUS_DRAFT,
					'url'         => '',
					'object_type' => $post->post_type,
					'object_id'   => $post_id,
					'source_id'   => (int) ( $map->translation( $post_id, SiteStatus::SOURCE_SLUG ) ?? 0 ),
					'label_hint'  => sprintf(
						/* translators: 1: post type, 2: post ID. */
						__( '%1$s EN #%2$d còn nháp.', 'trans' ),
						$post->post_type,
						$post_id
					),
					'usable'      => false,
				);
			}
			$link = get_permalink( $post_id );
			$status = ( $front > 0 && ( $post_id === $front || (int) ( $map->translation( $front, SiteStatus::TARGET_SLUG ) ?? 0 ) === $post_id ) )
				? self::STATUS_HOME
				: self::STATUS_CONFIRMED;

			return array(
				'status'      => $status,
				'url'         => is_string( $link ) ? $link : '',
				'object_type' => $post->post_type,
				'object_id'   => $post_id,
				'source_id'   => (int) ( $map->translation( $post_id, SiteStatus::SOURCE_SLUG ) ?? 0 ),
				'label_hint'  => '',
				'usable'      => is_string( $link ) && '' !== $link,
			);
		}

		$source_id = $post_id;
		if ( null !== $lang && SiteStatus::SOURCE_SLUG !== $lang ) {
			return array(
				'status'      => self::STATUS_WRONG_LANG,
				'url'         => '',
				'object_type' => $post->post_type,
				'object_id'   => 0,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: 1: post ID, 2: language slug. */
					__( 'Bài/trang #%1$d ngôn ngữ %2$s — không dùng làm nguồn VI.', 'trans' ),
					$post_id,
					(string) $lang
				),
				'usable'      => false,
			);
		}

		$en_id = $map->translation( $source_id, SiteStatus::TARGET_SLUG );
		if ( null === $en_id ) {
			return array(
				'status'      => self::STATUS_MISSING,
				'url'         => '',
				'object_type' => $post->post_type,
				'object_id'   => 0,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: 1: post type, 2: post ID, 3: title. */
					__( '%1$s #%2$d “%3$s” chưa có bản Anh.', 'trans' ),
					$post->post_type,
					$source_id,
					$post->post_title
				),
				'usable'      => false,
			);
		}

		$en = get_post( $en_id );
		if ( ! $en instanceof \WP_Post ) {
			return array(
				'status'      => self::STATUS_MISSING,
				'url'         => '',
				'object_type' => $post->post_type,
				'object_id'   => 0,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: %d: source post ID. */
					__( 'Bản Anh của #%d không còn.', 'trans' ),
					$source_id
				),
				'usable'      => false,
			);
		}
		if ( SiteStatus::TARGET_SLUG !== $map->language( (int) $en->ID ) || $post->post_type !== $en->post_type ) {
			return array_merge( self::empty_result( self::STATUS_WRONG_LANG ), array(
				'object_type' => $post->post_type, 'source_id' => $source_id, 'object_id' => (int) $en->ID,
			) );
		}
		if ( 'publish' !== $en->post_status || '' !== (string) $en->post_password ) {
			return array(
				'status'      => self::STATUS_DRAFT,
				'url'         => '',
				'object_type' => $en->post_type,
				'object_id'   => (int) $en->ID,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: 1: EN post ID, 2: title. */
					__( 'Bản Anh #%1$d “%2$s” còn nháp.', 'trans' ),
					(int) $en->ID,
					$en->post_title
				),
				'usable'      => false,
			);
		}

		$link = get_permalink( $en );
		$status = ( $front > 0 && $source_id === $front ) ? self::STATUS_HOME : self::STATUS_CONFIRMED;

		return array(
			'status'      => $status,
			'url'         => is_string( $link ) ? $link : '',
			'object_type' => $en->post_type,
			'object_id'   => (int) $en->ID,
			'source_id'   => $source_id,
			'label_hint'  => '',
			'usable'      => is_string( $link ) && '' !== $link,
		);
	}

	/**
	 * @return array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * }
	 */
	public static function resolve_term( int $term_id, string $taxonomy = 'category' ): array {
		if ( $term_id <= 0 || '' === $taxonomy ) {
			return self::empty_result( self::STATUS_MISSING );
		}
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof \WP_Term || is_wp_error( $term ) ) {
			return self::empty_result( self::STATUS_MISSING );
		}

		$lang = function_exists( 'pll_get_term_language' ) ? pll_get_term_language( $term_id ) : null;
		$lang = is_string( $lang ) ? $lang : null;

		if ( SiteStatus::TARGET_SLUG === $lang ) {
			$link = get_term_link( $term );
			if ( is_wp_error( $link ) ) {
				return array(
					'status'      => self::STATUS_MISSING,
					'url'         => '',
					'object_type' => $taxonomy,
					'object_id'   => $term_id,
					'source_id'   => 0,
					'label_hint'  => sprintf(
						/* translators: %d: term ID. */
						__( 'Term EN #%d không tạo được archive link.', 'trans' ),
						$term_id
					),
					'usable'      => false,
				);
			}

			return array(
				'status'      => self::STATUS_CONFIRMED,
				'url'         => $link,
				'object_type' => $taxonomy,
				'object_id'   => $term_id,
				'source_id'   => function_exists( 'pll_get_term' )
					? (int) ( pll_get_term( $term_id, SiteStatus::SOURCE_SLUG ) ?: 0 )
					: 0,
				'label_hint'  => '',
				'usable'      => true,
			);
		}

		$source_id = $term_id;
		if ( null !== $lang && SiteStatus::SOURCE_SLUG !== $lang ) {
			return array(
				'status'      => self::STATUS_WRONG_LANG,
				'url'         => '',
				'object_type' => $taxonomy,
				'object_id'   => 0,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: 1: term ID, 2: language. */
					__( 'Term #%1$d ngôn ngữ %2$s.', 'trans' ),
					$term_id,
					$lang
				),
				'usable'      => false,
			);
		}

		$en_id = 0;
		if ( function_exists( 'pll_get_term' ) ) {
			$found = pll_get_term( $source_id, SiteStatus::TARGET_SLUG );
			$en_id = is_numeric( $found ) ? (int) $found : 0;
		}
		if ( $en_id <= 0 ) {
			return array(
				'status'      => self::STATUS_MISSING,
				'url'         => '',
				'object_type' => $taxonomy,
				'object_id'   => 0,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: 1: taxonomy, 2: term ID, 3: name. */
					__( 'Term %1$s #%2$d “%3$s” chưa có bản Anh.', 'trans' ),
					$taxonomy,
					$source_id,
					$term->name
				),
				'usable'      => false,
			);
		}

		$en_term = get_term( $en_id, $taxonomy );
		if ( ! $en_term instanceof \WP_Term || is_wp_error( $en_term ) ) {
			return array(
				'status'      => self::STATUS_MISSING,
				'url'         => '',
				'object_type' => $taxonomy,
				'object_id'   => 0,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: %d: source term ID. */
					__( 'Term Anh của #%d không còn.', 'trans' ),
					$source_id
				),
				'usable'      => false,
			);
		}

		$en_lang = function_exists( 'pll_get_term_language' ) ? pll_get_term_language( $en_id ) : SiteStatus::TARGET_SLUG;
		if ( SiteStatus::TARGET_SLUG !== $en_lang ) {
			return array(
				'status'      => self::STATUS_WRONG_LANG,
				'url'         => '',
				'object_type' => $taxonomy,
				'object_id'   => $en_id,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: 1: term ID, 2: language. */
					__( 'Term đích #%1$d không phải EN (lang=%2$s).', 'trans' ),
					$en_id,
					$en_lang
				),
				'usable'      => false,
			);
		}

		$link = get_term_link( $en_term );
		if ( is_wp_error( $link ) ) {
			return array(
				'status'      => self::STATUS_MISSING,
				'url'         => '',
				'object_type' => $taxonomy,
				'object_id'   => $en_id,
				'source_id'   => $source_id,
				'label_hint'  => sprintf(
					/* translators: %d: EN term ID. */
					__( 'Term EN #%d không tạo được archive link.', 'trans' ),
					$en_id
				),
				'usable'      => false,
			);
		}

		return array(
			'status'      => self::STATUS_CONFIRMED,
			'url'         => $link,
			'object_type' => $taxonomy,
			'object_id'   => $en_id,
			'source_id'   => $source_id,
			'label_hint'  => '',
			'usable'      => true,
		);
	}

	/**
	 * Resolve URL tùy ý (custom link, href trong HTML).
	 *
	 * @return array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * }
	 */
	public static function resolve_url( string $url ): array {
		$url = trim( html_entity_decode( $url, ENT_QUOTES ) );
		if ( '' === $url ) {
			return self::empty_result( self::STATUS_MISSING );
		}

		if ( '#pll_switcher' === $url ) {
			return array_merge(
				self::empty_result( self::STATUS_SWITCHER ),
				array(
					'url'    => $url,
					'usable' => true,
				)
			);
		}

		$lower = strtolower( $url );
		if ( str_starts_with( $lower, 'mailto:' ) || str_starts_with( $lower, 'tel:' ) ) {
			return array_merge(
				self::empty_result( self::STATUS_MAILTO_TEL ),
				array(
					'url'    => $url,
					'usable' => true,
				)
			);
		}

		if ( str_starts_with( $url, '#' ) ) {
			return array_merge(
				self::empty_result( self::STATUS_ANCHOR ),
				array(
					'url'    => $url,
					'usable' => true,
				)
			);
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return array_merge(
				self::empty_result( self::STATUS_EXTERNAL ),
				array(
					'url'    => $url,
					'usable' => true,
				)
			);
		}

		$absolute = self::local_url( $url, true );
		if ( null === $absolute ) {
			return array_replace( self::empty_result( self::STATUS_EXTERNAL ), array( 'url' => $url, 'usable' => true ) );
		}
		$parts = wp_parse_url( $absolute );
		// Use the configured authority for WP rewrite lookup (core compares host strings).
		$lookup = self::configured_lookup_url( $parts );

		// Chỉ fragment trên cùng trang.
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		if ( isset( $parts['fragment'] ) && ( '' === $path || '/' === $path ) && ! isset( $parts['host'] ) && str_starts_with( $url, '#' ) ) {
			return array_merge(
				self::empty_result( self::STATUS_ANCHOR ),
				array(
					'url'    => $url,
					'usable' => true,
				)
			);
		}

		$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';
		$frag  = isset( $parts['fragment'] ) ? (string) $parts['fragment'] : '';

		$homes = array( (string) get_option( 'home' ) );
		if ( function_exists( 'pll_home_url' ) ) {
			$homes[] = (string) pll_home_url( SiteStatus::SOURCE_SLUG );
			$homes[] = (string) pll_home_url( SiteStatus::TARGET_SLUG );
		}
		$route_query = array();
		parse_str( $query, $route_query );
		if ( isset( $route_query['p'] ) || isset( $route_query['page_id'] ) || isset( $route_query['attachment_id'] ) ) {
			if ( array_intersect( array_keys( $route_query ), array( 'lang', 's', 'cat', 'tag', 'author', 'post_type', 'name', 'pagename', 'preview', 'rest_route', 'redirect_to', 'feed' ) ) ) { return self::empty_result(); }
			$post_id = url_to_postid( $lookup );
			if ( $post_id > 0 ) {
				// The EN permalink contains its own routing parameters.
				$extra = array_filter( explode( '&', $query ), static fn( $part ) => ! preg_match( '/^(?:p|page_id|attachment_id)=/', $part ) );
				return self::append_query_fragment( self::resolve_post( $post_id ), implode( '&', $extra ), $frag, $absolute );
			}
			return self::empty_result();
		}
		// Match actual configured homes, including query-language mode. Never infer /en/.
		foreach ( $homes as $home ) {
			$extra = self::home_extra_query( $absolute, $home, true );
			if ( null !== $extra ) {
				return self::append_query_fragment( self::resolve_home(), $extra, $frag, $absolute );
			}
		}
		if ( array_intersect( array_keys( $route_query ), array( 'lang', 's', 'cat', 'tag', 'author', 'post_type', 'name', 'pagename', 'preview', 'rest_route', 'redirect_to', 'feed' ) ) ) {
			return self::empty_result();
		}
		$post_id = url_to_postid( $lookup );
		if ( $post_id > 0 ) {
			return self::append_query_fragment( self::resolve_post( $post_id ), $query, $frag, $absolute );
		}

		$term = self::url_to_term( $absolute, $path );
		if ( null !== $term ) {
			return self::append_query_fragment(
				self::resolve_term( (int) $term['term_id'], (string) $term['taxonomy'] ),
				$query,
				$frag,
				$absolute
			);
		}

		// Nội bộ nhưng không xác định được đối tượng → không suy ra /en/+slug.
		return array(
			'status'      => self::STATUS_MISSING,
			'url'         => '',
			'object_type' => '',
			'object_id'   => 0,
			'source_id'   => 0,
			'label_hint'  => sprintf(
				/* translators: %s: URL. */
				__( 'Không xác định đối tượng nội bộ cho %s.', 'trans' ),
				$url
			),
			'usable'      => false,
		);
	}

	/**
	 * @return array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * }
	 */
	public static function resolve_home(): array {
		$front = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		if ( $front > 0 ) {
			$resolved = self::resolve_post( $front );
			if ( $resolved['usable'] ) {
				$resolved['status'] = self::STATUS_HOME;
			}

			return $resolved;
		}

		// Posts front: dùng home_url với ngôn ngữ đích nếu Polylang hỗ trợ.
		if ( function_exists( 'pll_home_url' ) ) {
			$link = pll_home_url( SiteStatus::TARGET_SLUG );
			if ( is_string( $link ) && '' !== $link ) {
				return array(
					'status'      => self::STATUS_HOME,
					'url'         => $link,
					'object_type' => 'home',
					'object_id'   => 0,
					'source_id'   => 0,
					'label_hint'  => '',
					'usable'      => true,
				);
			}
		}

		return array(
			'status'      => self::STATUS_MISSING,
			'url'         => '',
			'object_type' => 'home',
			'object_id'   => 0,
			'source_id'   => $front,
			'label_hint'  => __( 'Chưa có trang chủ EN công khai.', 'trans' ),
			'usable'      => false,
		);
	}

	/**
	 * Rewrite HTML nội bộ: usable → đổi href; thiếu EN → bỏ thẻ a giữ chữ (inline)
	 * hoặc đánh dấu pending. Không đụng external/switcher/mailto.
	 *
	 * @param array{strip_missing?: bool, hide_cta?: bool} $options
	 * @return array{content: string, pending: list<string>, warnings: list<string>}
	 */
	public static function rewrite_html( string $content, array $options = array() ): array {
		$strip_missing = ! empty( $options['strip_missing'] );
		$pending       = array();
		$warnings      = array();

		$updated = preg_replace_callback(
			'/<a\b([^>]*?)href=("|\')(.*?)\2([^>]*)>(.*?)<\/a>/is',
			static function ( array $matches ) use ( &$pending, $strip_missing ): string {
				// Language navigation is intentionally allowed to leave the current language.
				if ( str_contains( $matches[1] . $matches[4], 'trans-language-link' ) ) {
					$tag = new \WP_HTML_Tag_Processor( $matches[0] );
					if ( $tag->next_tag( 'A' ) && $tag->has_class( 'trans-language-link' ) ) { return $matches[0]; }
				}
				$url      = html_entity_decode( $matches[3], ENT_QUOTES );
				$inner    = $matches[5];
				$resolved = self::resolve_url( $url );
				if ( in_array( $resolved['status'], array( self::STATUS_EXTERNAL, self::STATUS_MAILTO_TEL, self::STATUS_ANCHOR, self::STATUS_SWITCHER ), true ) ) {
					return $matches[0];
				}
				if ( $resolved['usable'] && '' !== $resolved['url'] ) {
					return '<a' . $matches[1] . 'href=' . $matches[2] . esc_url( $resolved['url'] ) . $matches[2] . $matches[4] . '>' . $inner . '</a>';
				}
				$pending[] = $url;
				if ( $strip_missing ) {
					return $inner;
				}

				return $matches[0];
			},
			$content
		);

		$content = is_string( $updated ) ? $updated : $content;

		// Shortcode Flatsome: link / button attrs.
		$content = self::rewrite_shortcode_link_attrs( $content, $pending, ! empty( $options['hide_cta'] ) );

		return array(
			'content'  => $content,
			'pending'  => array_values( array_unique( $pending ) ),
			'warnings' => $warnings,
		);
	}

	/** Convert a local URL to absolute form. Relax transport only for content resolution, never for HTTP probes or canonical comparisons. */
	public static function local_url( string $url, bool $content = false ): ?string {
		if ( '' === $url || preg_match( '/[\x00-\x20\\\\]/', $url ) || str_starts_with( $url, '//' ) ) {
			return null;
		}
		$home = (string) get_option( 'home' );
		$base = wp_parse_url( $home );
		$p = wp_parse_url( $url );
		if ( ! is_array( $base ) || ! is_array( $p ) || empty( $base['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return null;
		}
		$scheme = strtolower( $base['scheme'] ?? '' );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) { return null; }
		if ( isset( $p['host'] ) ) {
			if ( ! self::matching_authority( $p, $base, $content ) ) {
				return null;
			}
			$absolute = $url;
		} elseif ( ! isset( $p['scheme'] ) && str_starts_with( $url, '/' ) ) {
			$absolute = $scheme . '://' . $base['host'] . ( isset( $base['port'] ) ? ':' . $base['port'] : '' ) . $url;
		} else {
			return null;
		}
		$base_path = rtrim( $base['path'] ?? '/', '/' );
		$path = $p['path'] ?? '/';
		foreach ( explode( '/', rawurldecode( $path ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment || str_contains( $segment, chr( 92 ) ) ) { return null; }
		}
		if ( '' !== $base_path && $path !== $base_path && ! str_starts_with( $path, $base_path . '/' ) ) { return null; }
		return $absolute;
	}

	/** Same host and effective port; only content URLs may cross the two default web ports. */
	private static function matching_authority( array $a, array $b, bool $content ): bool {
		$as = strtolower( $a['scheme'] ?? '' );
		$bs = strtolower( $b['scheme'] ?? '' );
		if ( ! in_array( $as, array( 'http', 'https' ), true ) || ! in_array( $bs, array( 'http', 'https' ), true )
			|| empty( $a['host'] ) || empty( $b['host'] ) || 0 !== strcasecmp( $a['host'], $b['host'] ) ) { return false; }
		$ad = 'https' === $as ? 443 : 80;
		$bd = 'https' === $bs ? 443 : 80;
		$ap = $a['port'] ?? $ad;
		$bp = $b['port'] ?? $bd;
		return ( $as === $bs && $ap === $bp ) || ( $content && $ap === $ad && $bp === $bd );
	}

	/** Only used after local_url validated identity and path; no outbound request. */
	private static function configured_lookup_url( array $parts ): string {
		$home = wp_parse_url( (string) get_option( 'home' ) );
		$scheme = strtolower( $home['scheme'] );
		return $scheme . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' )
			. ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' )
			. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
	}

	/** Preserve HTTPS for a confirmed local destination if WP supplies an HTTP permalink. */
	public static function preserve_link_transport( array $resolved, string $source ): array {
		if ( empty( $resolved['usable'] ) || ! is_string( $resolved['url'] ?? null ) ) { return $resolved; }
		$source = self::local_url( $source, true );
		if ( null === $source || 'https' !== strtolower( (string) wp_parse_url( $source, PHP_URL_SCHEME ) ) ) { return $resolved; }
		$target = wp_parse_url( $resolved['url'] );
		if ( ! is_array( $target ) || 'http' !== strtolower( $target['scheme'] ?? '' ) ) { return $resolved; }
		if ( null === self::local_url( $resolved['url'], true ) || ! self::matching_authority( wp_parse_url( $source ), $target, true ) ) {
			return array_replace( $resolved, array( 'status' => self::STATUS_WRONG_LANG, 'url' => '', 'usable' => false ) );
		}
		$resolved['url'] = 'https://' . $target['host'] . ( $target['path'] ?? '/' )
			. ( isset( $target['query'] ) ? '?' . $target['query'] : '' ) . ( isset( $target['fragment'] ) ? '#' . $target['fragment'] : '' );
		return $resolved;
	}

	/** Return only non-routing query parameters when the actual home route matches. */
	public static function home_extra_query( string $url, string $home, bool $content = false ): ?string {
		if ( '' === $home ) { return null; }
		$without_query = static fn( string $value ): string => preg_split( '/[?#]/', $value, 2 )[0];
		if ( ! self::same_route( $without_query( $url ), $without_query( $home ), $content ) ) { return null; }
		$actual = array(); $expected = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $actual );
		parse_str( (string) wp_parse_url( $home, PHP_URL_QUERY ), $expected );
		foreach ( $expected as $key => $value ) {
			if ( ! isset( $actual[$key] ) || $actual[$key] !== $value ) { return null; }
		}
		$remaining = array_diff_key( $actual, $expected );
		if ( array_intersect( array_keys( $remaining ), array( 'lang', 'p', 'page_id', 'attachment_id', 's', 'cat', 'tag', 'author', 'post_type', 'name', 'pagename', 'preview', 'rest_route', 'redirect_to', 'feed' ) ) ) { return null; }
		// Keep original encoding/order of the extra query string, not a rebuilt query.
		$raw = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$parts = array_filter( explode( '&', $raw ), static function ( string $part ) use ( $expected ): bool {
			$key = urldecode( explode( '=', $part, 2 )[0] );
			return '' !== $part && ! array_key_exists( $key, $expected );
		} );
		return implode( '&', $parts );
	}

	/** Exact public route identity; normalize only trailing slash, not language/path/query. */
	public static function same_route( string $a, string $b, bool $content = false ): bool {
		$origin = (string) get_option( 'home' );
		$normalize = static function ( string $url ) use ( $origin ): ?array {
			if ( '' === $url || preg_match( '/[\x00-\x20\\\\]/', $url ) ) {
				return null;
			}
			if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
				$url = \WP_Http::make_absolute_url( $url, $origin );
			}
			$p = wp_parse_url( $url );
			if ( ! is_array( $p ) || empty( $p['host'] ) || ! in_array( strtolower( $p['scheme'] ?? '' ), array( 'http', 'https' ), true ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
				return null;
			}
			return array( 'authority' => $p, 'route' => array( rtrim( $p['path'] ?? '/', '/' ), $p['query'] ?? '' ) );
		};
		$first = $normalize( $a );
		$second = $normalize( $b );
		return null !== $first && null !== $second && $first['route'] === $second['route'] && self::matching_authority( $first['authority'], $second['authority'], $content );
	}

	/** Admin-only probe: never follow an unconfigured origin or skip TLS validation. */
	public static function follow_redirects( string $url, int $max_hops = 5 ): array {
		$home = (string) get_option( 'home' );
		$home_parts = wp_parse_url( $home );
		$hops = array();
		$seen = array();
		$current = $url;
		$fail = static function ( string $code, string $message ) use ( &$current, &$hops ): array {
			return array( 'ok' => false, 'final_url' => $current, 'hops' => $hops, 'code' => $code, 'message' => $message );
		};

		for ( $i = 0; $i <= max( 0, min( 5, $max_hops ) ); $i++ ) {
			$p = wp_parse_url( $current );
			if ( ! is_array( $p ) || ! is_array( $home_parts ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] )
				|| preg_match( '/[\x00-\x20\\\\]/', $current ) || ! in_array( strtolower( $p['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
				return $fail( 'invalid_url', __( 'URL không hợp lệ.', 'trans' ) );
			}
			$scheme = strtolower( $p['scheme'] );
			$home_scheme = strtolower( $home_parts['scheme'] ?? '' );
			if ( 0 !== strcasecmp( $p['host'], $home_parts['host'] ?? '' ) || $scheme !== $home_scheme
				|| ( $p['port'] ?? ( 'https' === $scheme ? 443 : 80 ) ) !== ( $home_parts['port'] ?? ( 'https' === $home_scheme ? 443 : 80 ) ) ) {
				return $fail( 'offsite', __( 'Redirect ra ngoài origin website — dừng.', 'trans' ) );
			}
			if ( isset( $seen[ $current ] ) ) {
				return $fail( 'redirect_loop', __( 'Vòng lặp redirect.', 'trans' ) );
			}
			$seen[ $current ] = true;
			$response = wp_remote_head( $current, array( 'timeout' => 4, 'redirection' => 0, 'sslverify' => true ) );
			if ( is_wp_error( $response ) ) {
				return $fail( 'request_failed', $response->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$hops[] = $current . ' → ' . $code;
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$loc = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $loc ) {
					return $fail( 'missing_location', __( 'Redirect thiếu Location.', 'trans' ) );
				}
				$current = \WP_Http::make_absolute_url( $loc, $current );
				continue;
			}
			if ( 200 !== $code ) {
				return $fail( 'http_' . $code, sprintf( __( 'HTTP %d — chưa xác nhận được URL công khai.', 'trans' ), $code ) );
			}
			return array( 'ok' => true, 'final_url' => $current, 'hops' => $hops, 'code' => 'ok', 'message' => '' );
		}
		return $fail( 'too_many_hops', __( 'Quá nhiều redirect.', 'trans' ) );
	}

	public static function bump_generation(): void {
		$n = (int) get_option( self::OPTION_GENERATION, 0 );
		update_option( self::OPTION_GENERATION, $n + 1, false );
	}

	public static function generation(): int {
		return (int) get_option( self::OPTION_GENERATION, 0 );
	}

	public static function register_cache_hooks(): void {
		add_action( 'transition_post_status', array( self::class, 'on_transition_post_status' ), 20, 3 );
		add_action( 'created_term', array( self::class, 'bump_generation' ), 20 );
		add_action( 'edited_term', array( self::class, 'bump_generation' ), 20 );
		add_action( 'delete_term', array( self::class, 'bump_generation' ), 20 );
		add_action( 'wp_update_nav_menu', array( self::class, 'bump_generation' ), 20 );
		add_action( 'wp_update_nav_menu_item', array( self::class, 'bump_generation' ), 20 );
	}

	/**
	 * @param \WP_Post $post
	 */
	public static function on_transition_post_status( string $new, string $old, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( $new === $old ) {
			return;
		}
		if ( ! in_array( $new, array( 'publish', 'draft', 'private', 'trash' ), true )
			&& ! in_array( $old, array( 'publish', 'draft', 'private' ), true ) ) {
			return;
		}
		self::bump_generation();
	}

	public static function status_label( string $status ): string {
		$labels = array(
			self::STATUS_CONFIRMED  => __( 'Đã xác nhận EN', 'trans' ),
			self::STATUS_HOME       => __( 'Home EN', 'trans' ),
			self::STATUS_MISSING    => __( 'Thiếu bản Anh', 'trans' ),
			self::STATUS_DRAFT      => __( 'Bản Anh còn nháp', 'trans' ),
			self::STATUS_WRONG_LANG => __( 'Đích sai ngôn ngữ', 'trans' ),
			self::STATUS_EXTERNAL   => __( 'Link ngoài', 'trans' ),
			self::STATUS_MAILTO_TEL => __( 'tel/mailto', 'trans' ),
			self::STATUS_ANCHOR     => __( 'Anchor trong trang', 'trans' ),
			self::STATUS_SWITCHER   => __( 'Nút chuyển ngôn ngữ', 'trans' ),
		);

		return $labels[ $status ] ?? $status;
	}

	public static function is_switcher_item( object $item ): bool {
		$url = (string) ( $item->url ?? '' );
		if ( '#pll_switcher' === $url || array_intersect( (array) ( $item->classes ?? array() ), array( 'lang-item', 'polylang-item', 'pll-parent-menu-item' ) ) ) {
			return true;
		}
		$pll = get_post_meta( (int) ( $item->ID ?? 0 ), '_pll_menu_item', true );

		return is_array( $pll ) && array() !== $pll;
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
	 * @return array{
	 *     status: string,
	 *     url: string,
	 *     object_type: string,
	 *     object_id: int,
	 *     source_id: int,
	 *     label_hint: string,
	 *     usable: bool
	 * }
	 */
	private static function append_query_fragment( array $resolved, string $query, string $frag, string $source ): array {
		if ( ! $resolved['usable'] || '' === $resolved['url'] ) {
			return $resolved;
		}
		$built = $resolved['url'];
		if ( '' !== $query ) {
			$built .= ( str_contains( $built, '?' ) ? '&' : '?' ) . $query;
		}
		if ( '' !== $frag ) {
			$built .= '#' . $frag;
		}
		$resolved['url'] = $built;

		return self::preserve_link_transport( $resolved, $source );
	}

	/**
	 * @return array{term_id: int, taxonomy: string}|null
	 */
	private static function url_to_term( string $url, string $path ): ?array {
		$taxonomies = array( 'category', 'post_tag' );
		if ( function_exists( 'get_taxonomies' ) ) {
			$public = get_taxonomies( array( 'public' => true ), 'names' );
			if ( is_array( $public ) ) {
				$taxonomies = array_values( array_unique( array_merge( $taxonomies, array_map( 'strval', $public ) ) ) );
			}
		}

		$slug = trim( basename( untrailingslashit( $path ) ), '/' );
		if ( '' === $slug ) {
			return null;
		}
		$matches = array();
		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_terms( array( 'taxonomy' => $taxonomy, 'slug' => $slug, 'hide_empty' => false, 'lang' => '' ) );
			if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				$link = get_term_link( $term );
				if ( is_wp_error( $link ) ) {
					continue;
				}
				if ( self::home_extra_query( $url, (string) $link, true ) !== null ) {
					$matches[] = array( 'term_id' => (int) $term->term_id, 'taxonomy' => $taxonomy );
				}
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/**
	 * @param list<string> $pending
	 */
	private static function rewrite_shortcode_link_attrs( string $content, array &$pending, bool $hide_cta ): string {
		$attrs = array( 'link', 'href' );
		foreach ( $attrs as $attr ) {
			$content = (string) preg_replace_callback(
				'/\['
				. '([a-z0-9_-]+)'
				. '([^\]]*?\s)'
				. preg_quote( $attr, '/' )
				. '=("|\')(.*?)\3'
				. '([^\]]*)\]/i',
				static function ( array $m ) use ( &$pending, $hide_cta, $attr ): string {
					$tag      = strtolower( $m[1] );
					$url      = html_entity_decode( $m[4], ENT_QUOTES );
					$resolved = self::resolve_url( $url );
					if ( in_array( $resolved['status'], array( self::STATUS_EXTERNAL, self::STATUS_MAILTO_TEL, self::STATUS_ANCHOR, self::STATUS_SWITCHER ), true ) ) {
						return $m[0];
					}
					if ( $resolved['usable'] && '' !== $resolved['url'] ) {
						return '[' . $m[1] . $m[2] . $attr . '=' . $m[3] . esc_url( $resolved['url'] ) . $m[3] . $m[5] . ']';
					}
					$pending[] = $url;
					// Ẩn CTA button/link shortcode khi thiếu đích (footer/frontend).
					if ( $hide_cta && in_array( $tag, array( 'button', 'ux_button', 'link' ), true ) ) {
						return '';
					}

					// Relations / scan admin: giữ nguyên URL gốc khi chưa có đích EN.
					return $m[0];
				},
				$content
			);
		}

		return $content;
	}
}
