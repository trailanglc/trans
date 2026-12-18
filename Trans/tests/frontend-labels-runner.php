<?php
/**
 * Standalone rendering regression: php tests/frontend-labels-runner.php
 * Covers language isolation and shared chrome without a DB or translation API.
 */
declare(strict_types=1);

namespace Trans {
	final class SiteStatus {
		public const TARGET_SLUG = 'en';
	}
}

namespace {
	if ( 'cli' !== PHP_SAPI ) {
		exit;
	}
	define( 'ABSPATH', __DIR__ );
	$lang = 'en';
	$admin = false;
	function pll_current_language( $field ) { return $GLOBALS['lang']; }
	function is_admin() { return $GLOBALS['admin']; }
	function apply_filters( $hook, $value ) {
		if ( 'trans_frontend_label_map' === $hook ) { return $value + array( 'Nhãn riêng' => 'Custom heading' ); }
		if ( 'trans_frontend_heading_shortcodes' === $hook ) { return array_merge( $value, array( 'custom_related' ) ); }
		return $value;
	}
	function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function show_baicungchuyenmuc() {
		echo '<div id="related-posts"><h2 class="highlight-event__title">BÀI CÙNG CHUYÊN MỤC</h2><a href="/en/example/">Example</a></div>';
	}
	function rut_gon_theo_class() {
		echo '<script>var open = \'<a title="Xem thêm" href="#">Xem thêm</a>\'; var close = \'<a title="Thu gọn" href="#">Thu gọn</a>\';</script>';
	}

	require __DIR__ . '/../includes/FrontendLabels.php';
	$failures = 0;
	function check( bool $ok, string $label ): void {
		echo ( $ok ? 'ok ' : 'FAIL ' ) . $label . PHP_EOL;
		if ( ! $ok ) {
			++$GLOBALS['failures'];
		}
	}

	$widget = '<h2 class="wp-block-heading">Bài viết gần đây</h2><h3>Danh mục</h3><a href="/en/example/">Danh mục</a><h4>Tên tùy chỉnh</h4>';
	$en = \Trans\FrontendLabels::filter_widget( $widget );
	check( str_contains( $en, '<h2 class="wp-block-heading">Recent Posts</h2><h3>Categories</h3>' ), 'block widget headings' );
	check( str_contains( $en, '<a href="/en/example/">Danh mục</a><h4>Tên tùy chỉnh</h4>' ), 'links and unknown labels unchanged' );
	check( \Trans\FrontendLabels::filter_label( 'BÀI CÙNG CHUYÊN MỤC' ) === 'Related Posts', 'uppercase label' );
	check( \Trans\FrontendLabels::filter_label( 'Xem thêm tại &gt;&gt;' ) === 'Read more at >>', 'IRP arrow preserved' );
	check( \Trans\FrontendLabels::filter_label( 'Recent Posts' ) === 'Recent Posts', 'already English unchanged' );
	$style = array( 'ctaText' => 'Xem thêm tại >>', 'boxColor' => '#fff' );
	check( \Trans\FrontendLabels::filter_irp_style( $style ) === array( 'ctaText' => 'Read more at >>', 'boxColor' => '#fff' ), 'IRP stored style' );
	check( str_contains( \Trans\FrontendLabels::related_shortcode(), '<h2 class="highlight-event__title">Related Posts</h2><a href="/en/example/">Example</a>' ), 'related shortcode retains markup' );
	ob_start();
	\Trans\FrontendLabels::collapse_footer();
	$footer = ob_get_clean();
	check( str_contains( $footer, 'title="Read more" href="#">Read more</a>' ) && str_contains( $footer, 'title="Show less" href="#">Show less</a>' ), 'collapse controls' );

	check( \Trans\FrontendLabels::filter_shortcode_output( '<h2>Nhãn riêng</h2>', 'custom_related' ) === '<h2>Custom heading</h2>', 'site-specific shortcode and label adapter' );
	check( \Trans\FrontendLabels::filter_shortcode_output( '<h2>Nhãn riêng</h2>', 'article_content' ) === '<h2>Nhãn riêng</h2>', 'unregistered shortcode untouched' );
	$lang = 'vi';
	check( \Trans\FrontendLabels::filter_widget( $widget ) === $widget, 'Vietnamese widget unchanged' );
	check( \Trans\FrontendLabels::filter_irp_style( $style ) === $style, 'Vietnamese IRP unchanged' );
	check( str_contains( \Trans\FrontendLabels::related_shortcode(), 'BÀI CÙNG CHUYÊN MỤC' ), 'Vietnamese shortcode unchanged' );
	$lang = 'en';
	$admin = true;
	check( \Trans\FrontendLabels::filter_widget( $widget ) === $widget, 'Admin widget unchanged' );
	check( \Trans\FrontendLabels::filter_irp_style( $style ) === $style, 'Admin option unchanged' );
	$admin = false;
	$lang = false;
	check( \Trans\FrontendLabels::filter_widget( $widget ) === $widget, 'unknown language unchanged' );
	exit( $failures ? 1 : 0 );
}
