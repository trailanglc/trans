<?php
/** Guest language navigation using Polylang's verified URLs. */
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class LanguageSwitcher {
	public const OPTION = 'trans_language_switcher';
	public const SHORTCODE = 'trans_language_switcher';
	private static bool $native_seen = false;
	private static bool $shortcode_seen = false;
	private static bool $automatic_seen = false;
	private static bool $current_menu_native = false;
	private static array $purged_posts = array();
	private static array $purged_terms = array();

	public static function defaults(): array {
		return array( 'enabled' => true, 'position' => 'footer', 'style' => 'inline', 'flags' => true, 'locations' => array() );
	}

	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );
		return self::normalize( is_array( $stored ) ? array_merge( self::defaults(), $stored ) : self::defaults() );
	}

	public static function normalize( array $input ): array {
		$position = $input['position'] ?? 'footer';
		$style = $input['style'] ?? 'inline';
		$locations = is_array( $input['locations'] ?? null ) ? $input['locations'] : array();
		$locations = array_values( array_unique( array_filter( array_map( static fn( $v ): string => is_string( $v ) ? sanitize_key( $v ) : '', $locations ) ) ) );
		return array(
			'enabled' => in_array( $input['enabled'] ?? false, array( true, 1, '1', 'yes', 'true' ), true ),
			'position' => in_array( $position, array( 'footer', 'header', 'floating', 'manual' ), true ) ? $position : 'footer',
			'style' => in_array( $style, array( 'inline', 'dropdown', 'compact' ), true ) ? $style : 'inline',
			'flags' => in_array( $input['flags'] ?? false, array( true, 1, '1', 'yes', 'true' ), true ),
			'locations' => $locations,
		);
	}

	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'wp_nav_menu_objects', array( self::class, 'observe_menu' ), 99, 2 );
		add_filter( 'wp_nav_menu_items', array( self::class, 'menu_items' ), 99, 2 );
		// wp_footer runs after the theme (including mobile menus); generic fallback
		// works with parent themes, child themes and block themes alike.
		add_action( 'wp_footer', array( self::class, 'automatic_footer' ), 30 );
		add_action( 'transition_post_status', array( self::class, 'post_transition' ), 30, 3 );
		add_action( 'pll_save_post', array( self::class, 'translation_saved' ), 30, 3 );
		add_action( 'pll_save_term', array( self::class, 'term_saved' ), 30, 3 );
	}

	/** Invalidate paired pages on publication/unpublication and Polylang relation saves.
	 * WordPress core and other cache plugins keep their own cache policy. */
	public static function post_transition( string $new, string $old, $post ): void {
		if ( $new === $old || ( 'publish' !== $new && 'publish' !== $old ) || ! $post instanceof \WP_Post || ! function_exists( 'pll_get_post_translations' ) ) { return; }
		self::purge_posts( (array) pll_get_post_translations( $post->ID ) );
	}

	public static function translation_saved( int $id, $post, array $translations ): void {
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) { self::purge_posts( $translations ); }
	}

	private static function purge_posts( array $translations ): void {
		foreach ( array( SiteStatus::SOURCE_SLUG, SiteStatus::TARGET_SLUG ) as $slug ) {
			$id = (int) ( $translations[ $slug ] ?? 0 );
			if ( $id > 0 && ! isset( self::$purged_posts[ $id ] ) ) {
				self::$purged_posts[ $id ] = true;
				do_action( 'litespeed_purge_post', $id );
			}
		}
	}

	public static function term_saved( int $id, string $taxonomy, array $translations ): void {
		foreach ( array( SiteStatus::SOURCE_SLUG, SiteStatus::TARGET_SLUG ) as $slug ) {
			$term = (int) ( $translations[ $slug ] ?? 0 );
			if ( $term > 0 && ! isset( self::$purged_terms[ $term ] ) ) {
				self::$purged_terms[ $term ] = true;
				do_action( 'litespeed_purge_term', $term );
			}
		}
	}

	private static function frontend(): bool {
		return ! is_admin() && ! is_feed() && ! is_404() && ! is_preview()
			&& function_exists( 'pll_the_languages' ) && function_exists( 'pll_current_language' )
			&& in_array( pll_current_language( 'slug' ), array( SiteStatus::SOURCE_SLUG, SiteStatus::TARGET_SLUG ), true );
	}

	public static function enqueue(): void {
		if ( self::frontend() ) {
			wp_enqueue_style( 'trans-language-switcher', plugins_url( 'assets/language-switcher.css', TRANS_FILE ), array(), (string) filemtime( dirname( TRANS_FILE ) . '/assets/language-switcher.css' ) );
		}
	}

	/** Polylang reports homepage fallbacks as no_translation; never expose them as a translated article. */
	private static function languages(): array {
		if ( ! self::frontend() ) { return array(); }
		$raw = pll_the_languages( array( 'raw' => 1, 'echo' => 0, 'hide_if_empty' => 0, 'hide_if_no_translation' => 0, 'hide_current' => 0, 'force_home' => 0, 'show_flags' => 0 ) );
		if ( ! is_array( $raw ) ) { return array(); }
		$out = array();
		$current = pll_current_language( 'slug' );
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) { continue; }
			$slug = $row['slug'] ?? '';
			if ( ! in_array( $slug, array( SiteStatus::SOURCE_SLUG, SiteStatus::TARGET_SLUG ), true ) ) { continue; }
			$url = is_string( $row['url'] ?? null ) ? esc_url( $row['url'], array( 'http', 'https' ) ) : '';
			$valid = '' !== $url && array_key_exists( 'no_translation', $row ) && empty( $row['no_translation'] );
			if ( $slug !== $current && is_singular() ) {
				$id = function_exists( 'pll_get_post' ) ? (int) pll_get_post( get_queried_object_id(), $slug ) : 0;
				$valid = $valid && $id > 0 && 'publish' === get_post_status( $id ) && is_post_publicly_viewable( $id ) && '' === (string) get_post_field( 'post_password', $id );
			}
			$flag = is_string( $row['flag'] ?? null ) ? $row['flag'] : '';
			// Legacy providers sometimes return an img instead of its URL.
			if ( str_starts_with( ltrim( $flag ), '<' ) ) {
				$tag = new \WP_HTML_Tag_Processor( $flag );
				$flag = $tag->next_tag( array( 'tag_name' => 'IMG' ) ) ? (string) $tag->get_attribute( 'src' ) : '';
			}
			$out[ $slug ] = array( 'slug' => $slug, 'name' => $slug === SiteStatus::SOURCE_SLUG ? 'Tiếng Việt' : 'English', 'current' => $slug === $current, 'url' => $valid ? $url : '', 'flag' => esc_url( $flag, array( 'http', 'https' ) ) );
		}
		return count( $out ) === 2 && isset( $out[ $current ] ) ? $out : array();
	}

	public static function render( array $config ): string {
		$rows = self::languages();
		if ( ! $rows ) { return ''; }
		$current = $rows[ pll_current_language( 'slug' ) ];
		$label = $current['slug'] === SiteStatus::SOURCE_SLUG ? 'Chuyển ngôn ngữ' : 'Language';
		$unavailable = $current['slug'] === SiteStatus::SOURCE_SLUG ? 'Chưa có bản dịch công khai' : 'Translation not available';
		$content = '';
		foreach ( $rows as $row ) {
			$name = self::label( $row, $config );
			$attrs = ' lang="' . esc_attr( $row['slug'] ) . '"';
			if ( $row['current'] ) {
				$item = '<span' . $attrs . ' aria-current="true">' . $name . '</span>';
			} elseif ( '' === $row['url'] ) {
				$item = '<span' . $attrs . ' aria-disabled="true" title="' . esc_attr( $unavailable ) . '">' . $name . '<span class="trans-language-sr"> — ' . esc_html( $unavailable ) . '</span></span>';
			} else {
				$item = '<a class="trans-language-link"' . $attrs . ' hreflang="' . esc_attr( $row['slug'] ) . '" href="' . $row['url'] . '">' . $name . '</a>';
			}
			$content .= '<li>' . $item . '</li>';
		}
		$list = '<ul class="trans-language-list">' . $content . '</ul>';
		if ( 'dropdown' === $config['style'] ) {
			$list = '<details class="trans-language-dropdown"><summary aria-label="' . esc_attr( $label ) . '">' . self::label( $current, $config ) . '</summary>' . $list . '</details>';
		}
		return '<nav class="trans-language-switcher trans-language-' . esc_attr( $config['style'] ) . '" aria-label="' . esc_attr( $label ) . '">' . $list . '</nav>';
	}

	private static function label( array $row, array $config ): string {
		$flag = ! empty( $config['flags'] ) && '' !== $row['flag'] ? '<img src="' . $row['flag'] . '" alt="" width="20" height="14" decoding="async">' : '';
		return $flag . esc_html( 'compact' === $config['style'] ? strtoupper( $row['slug'] ) : $row['name'] );
	}

	public static function shortcode( $attributes = array() ): string {
		$config = self::settings();
		$attributes = is_array( $attributes ) ? $attributes : array();
		if ( isset( $attributes['style'] ) && in_array( $attributes['style'], array( 'inline', 'dropdown', 'compact' ), true ) ) { $config['style'] = $attributes['style']; }
		if ( isset( $attributes['flags'] ) && in_array( $attributes['flags'], array( 'yes', 'no', '1', '0', 'true', 'false' ), true ) ) { $config['flags'] = in_array( $attributes['flags'], array( 'yes', '1', 'true' ), true ); }
		$html = self::render( $config );
		if ( '' !== $html ) { self::$shortcode_seen = true; }
		return $html;
	}

	public static function observe_menu( array $items, $args ): array {
		self::$current_menu_native = false;
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) { continue; }
			$classes = (array) ( $item->classes ?? array() );
			if ( in_array( 'lang-item', $classes, true ) || in_array( 'polylang-item', $classes, true ) || in_array( 'pll-parent-menu-item', $classes, true ) || EnNav::is_switcher_item( $item ) ) {
				self::$current_menu_native = true;
				self::$native_seen = true;
				break;
			}
		}
		return $items;
	}

	public static function header_locations( array $config ): array {
		$available = array_keys( get_registered_nav_menus() );
		if ( $config['locations'] ) { return array_values( array_intersect( $config['locations'], $available ) ); }
		return array_values( array_filter( $available, static fn( string $v ): bool => (bool) preg_match( '/^(primary(?:[_-].*)?|header(?:[_-].*)?|main(?:[_-].*)?|menu-1|mobile(?:[_-].*)?)$/i', $v ) ) );
	}

	public static function menu_items( string $items, $args ): string {
		$config = self::settings();
		if ( ! $config['enabled'] || 'header' !== $config['position'] || self::$shortcode_seen || self::$current_menu_native
			|| ! in_array( (string) ( $args->theme_location ?? '' ), self::header_locations( $config ), true ) ) { return $items; }
		$html = self::render( $config );
		if ( '' === $html ) { return $items; }
		self::$automatic_seen = true;
		return $items . '<li class="menu-item trans-language-menu-item">' . $html . '</li>';
	}

	public static function automatic_footer(): void {
		$config = self::settings();
		if ( ! $config['enabled'] || 'manual' === $config['position'] || self::$native_seen || self::$shortcode_seen || self::$automatic_seen ) { return; }
		$html = self::render( $config );
		if ( '' === $html ) { return; }
		self::$automatic_seen = true;
		// If no configured header menu rendered, retain navigation at the page end.
		$position = 'floating' === $config['position'] ? 'floating' : 'footer';
		echo '<div class="trans-language-auto trans-language-position-' . esc_attr( $position ) . '">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by render().
	}
}
