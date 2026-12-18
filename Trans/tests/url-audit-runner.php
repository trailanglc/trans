<?php
/** Standalone regression, no network or DB: php tests/url-audit-runner.php */
declare(strict_types=1);
namespace Trans {
	final class Capabilities { public static function engine_post_types(): array { return array( 'post', 'page', 'blocks' ); } }
	final class Languages {
		public static function resolve(): self { return new self(); }
		public function language( int $id ): ?string { return 10 === $id ? 'vi' : ( 20 === $id ? 'en' : null ); }
		public function translation( int $id, string $lang ): ?int { return 'en' === $lang ? 20 : 10; }
	}
	final class SiteStatus {
		public const SOURCE_SLUG = 'vi';
		public const TARGET_SLUG = 'en';
	}
}
namespace {
	if ( PHP_SAPI !== 'cli' ) { exit; }
	define( 'ABSPATH', __DIR__ );
	$options = array( 'home' => 'https://example.test', 'show_on_front' => 'page', 'page_on_front' => 1 );
	$lang = 'en'; $status = 'publish'; $password = ''; $admin = false; $front = true; $canonical = '';
	function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function pll_current_language( $field ) { return $GLOBALS['lang']; }
	function pll_get_post( $id, $language ) { return $language === 'en' ? 2 : 1; }
	function pll_home_url( $language ) { return $GLOBALS['language_homes'][$language] ?? 'https://example.test/' . ( $language === 'en' ? 'en/' : '' ); }
	function url_to_postid( $url ) {
		$GLOBALS['lookup_url'] = $url;
		if ( ! str_starts_with( $url, 'http://mixed.test/' ) ) { return 0; }
		return match ( parse_url( $url, PHP_URL_PATH ) ) { '/vi-post/' => 10, '/en/actual-post/' => 20, default => 0 };
	}
	class WP_Post {
		public string $post_type = 'post';
		public string $post_status = 'publish';
		public string $post_password = '';
		public string $post_title = 'Fixture';
		public function __construct( public int $ID ) {}
	}
	class WP_Term {
		public string $name = 'Fixture category';
		public string $taxonomy = 'category';
		public function __construct( public int $term_id ) {}
	}
	function get_post( $id ) { return in_array( $id, array( 10, 20 ), true ) ? new WP_Post( $id ) : null; }
	function get_term( $id, $taxonomy = 'category' ) { return in_array( $id, array( 30, 40 ), true ) ? new WP_Term( $id ) : null; }
	function get_term_link( $term ) { return 'http://mixed.test/' . ( 30 === $term->term_id ? 'vi-category/' : 'en/actual-category/' ); }
	function get_taxonomy( $type ) { return (object) array( 'public' => 'category' === $type ); }
	function pll_get_term_language( $id, $field = 'slug' ) { return 30 === $id ? 'vi' : 'en'; }
	function pll_get_term( $id, $lang ) { return 'en' === $lang ? 40 : 30; }
	function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
	function get_terms( $args ) {
		if ( 'category' !== $args['taxonomy'] ) { return array(); }
		return match ( $args['slug'] ) { 'vi-category' => array( new WP_Term( 30 ) ), 'actual-category' => array( new WP_Term( 40 ) ), default => array() };
	}
	function get_post_status( $id ) { return $id === 2 ? $GLOBALS['status'] : 'publish'; }
	function get_post_field( $field, $id ) { return $id === 2 ? $GLOBALS['password'] : ''; }
	function get_permalink( $id ) {
		$id = $id instanceof WP_Post ? $id->ID : $id;
		if ( 20 === $id ) { return 'http://mixed.test/en/actual-post/'; }
		if ( 10 === $id ) { return 'http://mixed.test/vi-post/'; }
		return pll_home_url( $id === 2 ? 'en' : 'vi' );
	}
	function user_trailingslashit( $url ) { return rtrim( $url, '/' ) . '/'; }
	function is_admin() { return $GLOBALS['admin']; }
	function is_front_page() { return $GLOBALS['front']; }
	function get_queried_object_id() { return 2; }
	function get_post_meta( $id, $key, $single ) { return $GLOBALS['canonical']; }
	function apply_filters( $hook, $value, ...$args ) { return $value; }
	function __( $str, $domain ) { return $str; }
	class WP_Http {
		public static function make_absolute_url( $url, $base ) {
			if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
				$p = parse_url( $base );
				return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $url;
			}
			return $url;
		}
	}
	$http = array(); $requests = array();
	function wp_remote_head( $url, $args ) {
		$GLOBALS['requests'][] = array( $url, $args );
		return $GLOBALS['http'][$url] ?? array( 'code' => 404 );
	}
	function is_wp_error( $value ) { return false; }
	function wp_remote_retrieve_response_code( $response ) { return $response['code']; }
	function wp_remote_retrieve_header( $response, $key ) { return $response[$key] ?? ''; }
	require __DIR__ . '/../includes/EnNav.php';
	require __DIR__ . '/../includes/Canonical.php';
	require __DIR__ . '/../includes/LinkSync.php';
	use Trans\Canonical;
	use Trans\EnNav;
	$failures = 0;
	function check( bool $ok, string $label ): void {
		echo ( $ok ? 'OK ' : 'FAIL ' ) . $label . PHP_EOL;
		if ( ! $ok ) { ++$GLOBALS['failures']; }
	}
	$base = 'https://example.test';
	$crumbs = array( array( 'Home', $base . '/' ), array( 'Category', $base . '/en/category/' ) );
	$changed = Canonical::filter_breadcrumb_items( $crumbs );
	check( $changed[0][1] === $base . '/en/' && $changed[1] === $crumbs[1], 'only actual home breadcrumb changes' );
	$custom = array( array( 'Home', $base . '/custom/' ) );
	check( Canonical::filter_breadcrumb_items( $custom ) === $custom, 'custom link unchanged' );
	$lang = 'vi';
	check( Canonical::filter_breadcrumb_items( $crumbs ) === $crumbs, 'Vietnamese unchanged' );
	$lang = 'en'; $admin = true;
	check( Canonical::filter_breadcrumb_items( $crumbs ) === $crumbs, 'admin unchanged' );
	$admin = false; $status = 'draft';
	check( Canonical::filter_breadcrumb_items( $crumbs ) === $crumbs, 'draft home not linked' );
	$status = 'publish'; $password = 'private';
	check( Canonical::filter_breadcrumb_items( $crumbs ) === $crumbs, 'password protected home not linked' );
	$password = '';
	check( Canonical::filter_rank_math_canonical( $base . '/' ) === $base . '/en/', 'English home canonical' );
	$canonical = $base . '/manual/';
	check( Canonical::filter_rank_math_canonical( $canonical ) === $canonical, 'explicit canonical preserved' );
	$options['show_on_front'] = 'posts'; $status = 'draft';
	check( Canonical::language_home_url( 'en' ) === $base . '/en/', 'posts homepage ignores stale static page setting' );
	check( EnNav::same_route( $base . '/en/', '/en' ), 'same route relative/trailing slash' );
	check( ! EnNav::same_route( $base . '/en/', $base . '/' ), 'different language URL' );
	check( ! EnNav::same_route( $base . '/en/', $base . ':8443/en/' ), 'different port' );
	check( ! EnNav::same_route( $base . '/en/?page=2', $base . '/en/' ), 'different query' );
	$http[$base . '/en/'] = array( 'code' => 200 );
	$http[$base . '/old/'] = array( 'code' => 301, 'location' => '/en/' );
	$http[$base . '/error/'] = array( 'code' => 500 );
	$http[$base . '/loop/'] = array( 'code' => 302, 'location' => '/loop/' );
	$http[$base . '/external/'] = array( 'code' => 301, 'location' => 'https://other.test/' );
	check( EnNav::follow_redirects( $base . '/en/' )['ok'], 'HTTP 200' );
	$result = EnNav::follow_redirects( $base . '/old/' );
	check( $result['ok'] && $result['final_url'] === $base . '/en/' && count( $result['hops'] ) === 2, 'same-origin relative redirect' );
	check( EnNav::follow_redirects( $base . '/missing/' )['code'] === 'http_404', '404 not success' );
	check( EnNav::follow_redirects( $base . '/error/' )['code'] === 'http_500', '500 not success' );
	check( EnNav::follow_redirects( $base . '/loop/' )['code'] === 'redirect_loop', 'loop detected' );
	check( EnNav::follow_redirects( $base . '/external/' )['code'] === 'offsite', 'external redirect stopped' );
	check( EnNav::follow_redirects( $base . '/old/', 0 )['code'] === 'too_many_hops', 'redirect limit' );
	check( ! array_filter( $requests, static fn( $r ) => $r[1]['sslverify'] !== true || $r[1]['redirection'] !== 0 || ! str_starts_with( $r[0], $base . '/' ) ), 'TLS verification and bounded same-origin probes' );
	$options['home'] = 'https://another.test:8443/shop';
	$language_homes = array( 'vi' => 'https://another.test:8443/shop/', 'en' => 'https://another.test:8443/shop/english/' );
	check( EnNav::local_url( '/shop/english/' ) === $language_homes['en'], 'subdirectory and configured port' );
	check( EnNav::local_url( '/english/' ) === null, 'other application on same host skipped' );
	check( EnNav::local_url( '/shop/../outside/' ) === null, 'path outside configured site skipped' );
	check( EnNav::local_url( 'http://another.test:8443/shop/' ) === null, 'different scheme skipped' );
	check( EnNav::local_url( 'https://another.test/shop/' ) === null, 'different port skipped' );
	check( EnNav::resolve_url( '/shop/' )['url'] === $language_homes['en'], 'actual Polylang home used' );
	check( EnNav::resolve_url( '/shop/en/' )['usable'] === false, 'unconfigured language prefix not home' );
	check( EnNav::resolve_url( '/shop/english/?utm_source=example#top' )['url'] === $language_homes['en'] . '?utm_source=example#top', 'configured home extra query and fragment preserved' );
	$language_homes = array( 'vi' => 'https://another.test:8443/shop/?lang=vi', 'en' => 'https://another.test:8443/shop/?lang=en' );
	check( EnNav::resolve_url( '/shop/?lang=vi&ref=a%20b' )['url'] === $language_homes['en'] . '&ref=a%20b', 'query-mode VI home maps without duplicating lang' );
	check( EnNav::resolve_url( '/shop/?lang=en' )['url'] === $language_homes['en'], 'query-mode EN home unchanged' );
	check( EnNav::resolve_url( '/shop/?lang=other' )['usable'] === false, 'unknown language not guessed' );
	check( EnNav::resolve_url( '/shop/?s=keyword' )['usable'] === false, 'search not treated as homepage' );
	check( Canonical::language_home_url( 'en' ) === $language_homes['en'], 'query canonical exact, no extra slash' );
	// Staging regression: raw WordPress home is HTTP, while saved content uses HTTPS.
	$options['home'] = 'http://mixed.test';
	$language_homes = array( 'vi' => 'http://mixed.test/', 'en' => 'http://mixed.test/english/' );
	check( EnNav::local_url( 'https://mixed.test/vi-post/' ) === null, 'strict local_url remains same origin' );
	check( EnNav::local_url( 'https://MIXED.test:443/vi-post/', true ) !== null, 'content accepts HTTPS and exact case-insensitive host with default port' );
	check( EnNav::resolve_url( 'https://MIXED.test:443/vi-post/?ref=one#top' )['url'] === 'https://mixed.test/en/actual-post/?ref=one#top', 'mixed HTTPS post resolves actual EN permalink and preserves transport/query/fragment' );
	check( $lookup_url === 'http://mixed.test/vi-post/?ref=one#top', 'WP lookup canonicalizes authority, not content transport' );
	check( EnNav::resolve_url( 'http://mixed.test/vi-post/' )['url'] === 'http://mixed.test/en/actual-post/', 'HTTP-only site unchanged' );
	check( EnNav::resolve_url( 'https://mixed.test/en/actual-post/' )['url'] === 'https://mixed.test/en/actual-post/', 'correct HTTPS link remains intact on repeated scan' );
	check( EnNav::resolve_url( 'https://mixed.test/?ref=abc#top' )['url'] === 'https://mixed.test/english/?ref=abc#top', 'mixed-scheme home resolves without guessing slug' );
	check( EnNav::resolve_url( 'https://mixed.test/vi-category/?ref=abc' )['url'] === 'https://mixed.test/en/actual-category/?ref=abc', 'mixed-scheme category resolves actual EN term' );
	check( \Trans\LinkSync::resolve( 'https://mixed.test/vi-post/' )['url'] === 'https://mixed.test/en/actual-post/', 'site-wide scanner does not discard HTTPS post' );
	check( \Trans\LinkSync::resolve( 'https://mixed.test/vi-category/' )['url'] === 'https://mixed.test/en/actual-category/', 'site-wide taxonomy resolver accepts mixed HTTPS' );
	foreach ( array( 'https://other.test/vi-post/', 'https://mixed.test.evil.test/', 'https://www.mixed.test/', 'https://mixed.test:8443/', 'https://mixed.test:80/', 'ftp://mixed.test/', 'https://user@mixed.test/', '//mixed.test/vi-post/' ) as $bad ) {
		check( EnNav::STATUS_EXTERNAL === EnNav::resolve_url( $bad )['status'], 'scope unchanged: ' . $bad );
	}
	check( ! EnNav::same_route( 'http://mixed.test/', 'https://mixed.test/' ), 'strict canonical route still distinguishes scheme' );
	$n = count( $requests );
	check( EnNav::follow_redirects( 'https://mixed.test/' )['code'] === 'offsite' && count( $requests ) === $n, 'HTTP probe still refuses another scheme without network' );
	$options['home'] = 'https://mixed.test';
	$language_homes = array( 'vi' => 'https://mixed.test/', 'en' => 'https://mixed.test/english/' );
	check( EnNav::resolve_url( 'http://mixed.test:80/' )['url'] === 'https://mixed.test/english/', 'HTTPS site accepts legacy HTTP links' );
	$options['home'] = 'https://mixed.test:8443/shop';
	check( EnNav::local_url( 'http://mixed.test:8443/shop/', true ) === null, 'nondefault port never crosses scheme' );
	check( EnNav::local_url( 'https://mixed.test:8443/shop/', true ) !== null, 'configured nondefault origin accepted' );
	check( EnNav::local_url( 'https://mixed.test:8443/outside/', true ) === null, 'subdirectory scope remains enforced' );
	$options['home'] = 'http://mixed.test/shop';
	check( EnNav::local_url( 'https://mixed.test/outside/', true ) === null, 'mixed scheme cannot escape subdirectory' );
	check( EnNav::local_url( 'https://mixed.test/shop/', true ) !== null, 'mixed scheme within subdirectory accepted' );
	$native_language = (object) array( 'ID' => '42-vi', 'url' => 'http://mixed.test/vi-post/', 'classes' => array( 'lang-item', 'lang-item-vi' ) );
	check( EnNav::resolve_menu_item( $native_language )['status'] === EnNav::STATUS_SWITCHER, 'Polylang generated language menu item is not remapped to EN' );
	exit( $failures ? 1 : 0 );

}
