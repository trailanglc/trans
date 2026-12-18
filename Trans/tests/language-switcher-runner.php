<?php
/** Offline switcher regression: no WP DB, no network or AI. */
declare(strict_types=1);
namespace Trans {
	final class EnNav { public static function is_switcher_item( object $item ): bool { return '#pll_switcher' === ( $item->url ?? '' ); } }
}
namespace {
	if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit( 1 ); }
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['opts'] = array();
	$GLOBALS['lang'] = 'vi';
	$GLOBALS['post_status'] = 'publish';
	$GLOBALS['singular'] = true;
	$GLOBALS['admin'] = false;
	$GLOBALS['preview'] = false;
	$GLOBALS['feed'] = false;
	$GLOBALS['missing'] = false;
	$GLOBALS['two_languages'] = true;
	$GLOBALS['viewable'] = true;
	$GLOBALS['password'] = '';
	$GLOBALS['calls'] = 0;
	class WP_Post { public int $ID = 5; public string $post_status = 'publish'; }
	function pll_get_post_translations( $id ) { return array( 'vi' => 5, 'en' => 23 ); }
	function do_action( $hook, $id ) { $GLOBALS['purges'][] = array( $hook, $id ); }
	function get_option( $key, $default = false ) { return $GLOBALS['opts'][ $key ] ?? $default; }
	function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $v ) ); }
	function esc_attr( $v ) { return htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $v ) { return esc_attr( $v ); }
	function esc_url( $v, $protocols = array() ) { return preg_match( '~^https?://~', $v ) ? esc_attr( $v ) : ''; }
	function is_admin() { return $GLOBALS['admin']; }
	function is_feed() { return $GLOBALS['feed']; }
	function is_preview() { return $GLOBALS['preview']; }
	function is_404() { return false; }
	function is_singular() { return $GLOBALS['singular']; }
	function get_queried_object_id() { return 5; }
	function get_post_field( $field, $id ) { return $GLOBALS['password']; }
	function get_post_status( $id ) { return $GLOBALS['post_status']; }
	function is_post_publicly_viewable( $id ) { return $GLOBALS['viewable']; }
	function pll_get_post( $id, $lang ) { return $GLOBALS['missing'] ? 0 : ( 'vi' === $lang ? 5 : 23 ); }
	function pll_current_language( $field ) { return $GLOBALS['lang']; }
	function pll_the_languages( $args ) {
		++$GLOBALS['calls'];
		check( $args['raw'] && ! $args['force_home'] && ! $args['hide_if_no_translation'], 'request actual translation links from Polylang' );
		$rows = array(
			'vi' => array( 'slug' => 'vi', 'url' => 'https://fixture.test/bai-viet/', 'flag' => 'https://fixture.test/vi.png', 'no_translation' => false ),
			'en' => array( 'slug' => 'en', 'url' => $GLOBALS['missing'] ? 'https://fixture.test/english/' : 'https://fixture.test/english/actual-slug/?a=1&b=2', 'flag' => 'https://fixture.test/en.png', 'no_translation' => $GLOBALS['missing'] ),
		);
		if ( ! $GLOBALS['two_languages'] ) { unset( $rows['en'] ); }
		return $rows;
	}
	function get_registered_nav_menus() { return array( 'primary' => 'Primary', 'primary_mobile' => 'Mobile', 'footer' => 'Footer', 'custom' => 'Custom' ); }
	function check( bool $actual, string $label ): void { if ( ! $actual ) { throw new RuntimeException( $label ); } echo "OK $label\n"; }
	function reset_render(): void { foreach ( array( 'native_seen', 'shortcode_seen', 'automatic_seen', 'current_menu_native' ) as $key ) { ( new ReflectionProperty( Trans\LanguageSwitcher::class, $key ) )->setValue( null, false ); } }
	function automatic(): string { ob_start(); Trans\LanguageSwitcher::automatic_footer(); return ob_get_clean(); }
	require __DIR__ . '/../includes/SiteStatus.php';
	require __DIR__ . '/../includes/LanguageSwitcher.php';
	$class = Trans\LanguageSwitcher::class;
	check( $class::settings()['enabled'] && 'footer' === $class::settings()['position'], 'automatic footer defaults on' );
	$html = automatic();
	check( str_contains( $html, 'trans-language-position-footer' ) && str_contains( $html, 'https://fixture.test/english/actual-slug/?a=1&amp;b=2' ) && str_contains( $html, 'hreflang="en"' ), 'footer has real target link, escaped query and language attributes' );
	check( '' === automatic(), 'automatic placement renders only once' );
	reset_render();
	$GLOBALS['lang'] = 'en';
	$html = $class::shortcode( array( 'style' => 'dropdown', 'flags' => 'no' ) );
	check( str_contains( $html, '<details' ) && str_contains( $html, 'href="https://fixture.test/bai-viet/"' ) && ! str_contains( $html, '<img' ), 'EN shortcode switches back to VI, native dropdown and flags override' );
	check( '' === automatic(), 'shortcode suppresses later automatic footer' );
	$GLOBALS['lang'] = 'vi';
	$GLOBALS['missing'] = true;
	$html = $class::shortcode();
	check( str_contains( $html, 'aria-disabled="true"' ) && ! str_contains( $html, 'href="https://fixture.test/english/' ), 'missing translation cannot use Polylang home fallback' );
	$GLOBALS['missing'] = false;
	$GLOBALS['post_status'] = 'draft';
	check( ! str_contains( $class::shortcode(), 'hreflang="en"' ), 'draft target not linked even if Polylang supplies URL' );
	$GLOBALS['post_status'] = 'publish';
	$GLOBALS['password'] = 'protected';
	check( ! str_contains( $class::shortcode(), 'hreflang="en"' ), 'password protected target not linked' );
	$GLOBALS['password'] = '';
	$GLOBALS['viewable'] = false;
	check( ! str_contains( $class::shortcode(), 'hreflang="en"' ), 'nonpublic type not linked' );
	$GLOBALS['viewable'] = true;
	$GLOBALS['singular'] = false;
	check( str_contains( $class::shortcode(), 'hreflang="en"' ), 'archive uses Polylang URL' );
	$GLOBALS['two_languages'] = false;
	check( '' === $class::shortcode(), 'unconfigured Polylang language renders nothing' );
	$GLOBALS['two_languages'] = true;
	$GLOBALS['admin'] = true;
	check( '' === $class::shortcode(), 'admin does not render frontend switcher' );
	$GLOBALS['admin'] = false;
	$GLOBALS['preview'] = true;
	check( '' === $class::shortcode(), 'preview does not link' );
	$GLOBALS['preview'] = false;
	reset_render();
	$class::observe_menu( array( (object) array( 'classes' => array( 'lang-item' ) ) ), null );
	check( '' === automatic(), 'native Polylang menu suppresses automatic footer' );
	reset_render();
	$GLOBALS['opts'][ $class::OPTION ] = array( 'position' => 'header' );
	$args = (object) array( 'theme_location' => 'primary' );
	$class::observe_menu( array(), $args );
	check( str_contains( $class::menu_items( '<li>Home</li>', $args ), 'trans-language-menu-item' ), 'header appends to primary menu' );
	check( '' === automatic(), 'header placement prevents fallback footer' );
	$args->theme_location = 'primary_mobile';
	$class::observe_menu( array(), $args );
	check( str_contains( $class::menu_items( '', $args ), 'trans-language-menu-item' ), 'mobile menu also receives switcher' );
	$class::observe_menu( array( (object) array( 'classes' => array( 'polylang-item' ) ) ), $args );
	check( 'native' === $class::menu_items( 'native', $args ), 'no duplicate native menu' );
	reset_render();
	$GLOBALS['opts'][ $class::OPTION ] = array( 'position' => 'header', 'locations' => array( 'custom' ) );
	check( '' === $class::menu_items( '', (object) array( 'theme_location' => 'primary' ) ), 'honors manual menu location' );
	check( str_contains( automatic(), 'trans-language-position-footer' ), 'unrendered header falls back to footer' );
	reset_render();
	$GLOBALS['opts'][ $class::OPTION ] = array( 'position' => 'floating', 'style' => 'compact' );
	check( str_contains( automatic(), 'trans-language-position-floating' ), 'floating placement' );
	reset_render();
	$GLOBALS['opts'][ $class::OPTION ] = array( 'enabled' => false );
	check( '' === automatic() && '' !== $class::shortcode(), 'disabled automatic retains explicit shortcode' );
	reset_render();
	$GLOBALS['opts'][ $class::OPTION ] = array( 'position' => 'manual' );
	check( '' === automatic() && '' !== $class::shortcode(), 'manual mode retains explicit shortcode' );
	check( 'footer' === $class::normalize( array( 'position' => array(), 'style' => 'invalid' ) )['position'], 'invalid input defaults safely' );
	$GLOBALS['purges'] = array();
	$class::post_transition( 'publish', 'draft', new WP_Post() );
	$class::translation_saved( 5, new WP_Post(), array( 'vi' => 5, 'en' => 23 ) );
	$class::term_saved( 4, 'category', array( 'vi' => 4, 'en' => 14 ) );
	check( $GLOBALS['purges'] === array( array( 'litespeed_purge_post', 5 ), array( 'litespeed_purge_post', 23 ), array( 'litespeed_purge_term', 4 ), array( 'litespeed_purge_term', 14 ) ), 'publication and pair updates invalidate both language caches once' );
	echo "PASS language-switcher-runner\n";
}
