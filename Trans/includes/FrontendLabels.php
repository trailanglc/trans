<?php
/**
 * Localize known shared frontend chrome without modifying content/options.
 *
 * @package Trans
 */
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FrontendLabels {
	private const LABELS = array(
		'Bài viết gần đây'  => 'Recent Posts',
		'Bài viết mới nhất' => 'Latest Posts',
		'Bài viết mới'      => 'Recent Posts',
		'Danh mục'          => 'Categories',
		'Chuyên mục'        => 'Categories',
		'Bài cùng chuyên mục' => 'Related Posts',
		'Bài viết liên quan' => 'Related Posts',
		'Bình luận gần đây' => 'Recent Comments',
		'Lưu trữ'           => 'Archives',
		'Thẻ'               => 'Tags',
		'Tìm kiếm'          => 'Search',
		'Xem thêm tại'      => 'Read more at',
		'Xem thêm'          => 'Read more',
		'Đọc thêm'          => 'Read more',
		'Thu gọn'           => 'Show less',
	);

	public static function register(): void {
		add_filter( 'do_shortcode_tag', array( self::class, 'filter_shortcode_output' ), 30, 2 );
		add_filter( 'widget_title', array( self::class, 'filter_label' ), 30 );
		// After do_blocks/do_shortcode: only headings inside block widgets, not article headings.
		add_filter( 'widget_block_content', array( self::class, 'filter_widget' ), 30 );
		add_filter( 'option_IRP_RelatedText', array( self::class, 'filter_label' ), 30 );
		add_filter( 'option_IRP_TemplateStyle', array( self::class, 'filter_irp_style' ), 30 );
		add_action( 'wp', array( self::class, 'wrap_child_theme' ), 20 );
	}

	private static function is_english(): bool {
		return ! is_admin() && function_exists( 'pll_current_language' )
			&& SiteStatus::TARGET_SLUG === pll_current_language( 'slug' );
	}

	/** Only complete known labels (optionally followed by an arrow/colon). */
	public static function filter_label( $value ) {
		if ( ! is_string( $value ) || ! self::is_english() ) {
			return $value;
		}
		$text = trim( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$labels = apply_filters( 'trans_frontend_label_map', self::LABELS );
		if ( ! is_array( $labels ) ) { return $value; }
		foreach ( $labels as $vi => $en ) {
			if ( ! is_string( $vi ) || ! is_string( $en ) || '' === $vi || '' === $en ) { continue; }
			if ( preg_match( '/^' . preg_quote( $vi, '/' ) . '(\\s*(?:[:»›→]|>{1,2}))?$/iuD', $text, $matches ) ) {
				return $en . ( $matches[1] ?? '' );
			}
		}
		return $value;
	}

	public static function filter_irp_style( $style ) {
		if ( is_array( $style ) && isset( $style['ctaText'] ) ) {
			$style['ctaText'] = self::filter_label( $style['ctaText'] );
		}
		return $style;
	}

	public static function filter_widget( $html ) {
		if ( ! is_string( $html ) || ! self::is_english() ) {
			return $html;
		}
		return self::localize_headings( $html );
	}

	/** Plain-text headings only; preserve tags, attributes, links and unknown labels. */
	private static function localize_headings( string $html ): string {
		return preg_replace_callback(
			'~(<h([1-6])\\b[^>]*>)([^<]*)(</h\\2\\s*>)~iu',
			static function ( array $match ): string {
				$label = self::filter_label( $match[3] );
				return $label === $match[3] ? $match[0] : $match[1] . esc_html( $label ) . $match[4];
			},
			$html
		) ?? $html;
	}

	/** Localize returned headings only from known or explicitly registered chrome shortcodes. */
	public static function filter_shortcode_output( $output, string $tag ) {
		if ( ! is_string( $output ) || ! self::is_english() ) { return $output; }
		$tags = apply_filters( 'trans_frontend_heading_shortcodes', array( 'baicungchuyenmuc' ) );
		return is_array( $tags ) && in_array( $tag, $tags, true ) ? self::localize_headings( $output ) : $output;
	}

	/**
	 * Compatibility with the installed Flatsome child theme's hardcoded labels.
	 * Wrap known callbacks only, using their normal rendering; no whole-page buffering.
	 */
	public static function wrap_child_theme(): void {
		if ( ! self::is_english() || ! apply_filters( 'trans_legacy_child_theme_labels', true ) ) {
			return;
		}
		global $shortcode_tags;
		if ( 'show_baicungchuyenmuc' === ( $shortcode_tags['baicungchuyenmuc'] ?? null ) ) {
			add_shortcode( 'baicungchuyenmuc', array( self::class, 'related_shortcode' ) );
		}
		$priority = has_action( 'wp_footer', 'rut_gon_theo_class' );
		if ( false !== $priority ) {
			remove_action( 'wp_footer', 'rut_gon_theo_class', $priority );
			add_action( 'wp_footer', array( self::class, 'collapse_footer' ), $priority );
		}
	}

	public static function related_shortcode( $atts = array(), $content = null, $tag = '' ): string {
		$rendered = self::capture( static function () use ( $atts, $content, $tag ) {
			return \show_baicungchuyenmuc( $atts, $content, $tag );
		} );
		return self::is_english() ? self::localize_headings( $rendered ) : $rendered;
	}

	public static function collapse_footer(): void {
		$html = self::capture( 'rut_gon_theo_class' );
		if ( self::is_english() ) {
			// The child theme generates these two controls in its own inline script.
			$html = strtr( $html, array(
				'title="Xem thêm"' => 'title="Read more"',
				'>Xem thêm</a>'    => '>Read more</a>',
				'title="Thu gọn"'  => 'title="Show less"',
				'>Thu gọn</a>'     => '>Show less</a>',
			) );
		}
		echo $html; // Original trusted theme output, with only fixed labels changed.
	}

	private static function capture( callable $callback ): string {
		ob_start();
		try {
			$return = $callback();
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		return (string) $output . ( is_string( $return ) ? $return : '' );
	}
}
