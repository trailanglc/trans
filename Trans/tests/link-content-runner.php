<?php
/** Standalone regression with the actual WordPress HTML parser; run with WP_ROOT=/path/to/wordpress. */
declare(strict_types=1);
$root = getenv( 'WP_ROOT' ) ?: dirname( __DIR__, 2 ) . '/site';
define( 'ABSPATH', $root . '/' );
if ( ! is_file( ABSPATH . 'wp-includes/html-api/class-wp-html-tag-processor.php' ) ) {
	fwrite( STDERR, "Set WP_ROOT to a WordPress 6.8 installation.\n" );
	exit( 1 );
}
if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}
foreach ( glob( ABSPATH . WPINC . '/html-api/class-wp-html-*.php' ) as $file ) {
	// The full tree processor depends on the tag processor; the test uses only the lexical API.
	if ( in_array( basename( $file ), array( 'class-wp-html-processor.php', 'class-wp-html-processor-state.php' ), true ) ) {
		continue;
	}
	require_once $file;
}
require_once ABSPATH . WPINC . '/class-wp-token-map.php';
require_once ABSPATH . WPINC . '/html-api/html5-named-character-references.php';
function _doing_it_wrong( ...$args ) { throw new RuntimeException( implode( ' ', $args ) ); }
function wp_kses_uri_attributes() { return array( 'href' ); }
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false ); }
function esc_url( $value ) { return esc_attr( $value ); }
function wp_parse_url( $value, $component = -1 ) { return parse_url( $value, $component ); }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function get_option( $key ) { return $GLOBALS['fixture_home'] ?? 'http://localhost:8080'; }
function pll_home_url( $lang ) { return rtrim( get_option( 'home' ), '/' ) . ( 'en' === $lang ? '/english/' : '/' ); }
function url_to_postid( $url ) { return 0; }
function home_url( $path = '/' ) { return 'http://localhost:8080' . $path; }
require_once dirname( __DIR__ ) . '/includes/SiteStatus.php';
require_once dirname( __DIR__ ) . '/includes/EnNav.php';
require_once dirname( __DIR__ ) . '/includes/LinkContent.php';
require_once dirname( __DIR__ ) . '/includes/LinkSync.php';
use Trans\EnNav;
use Trans\LinkContent;
use Trans\LinkSync;
$assert = static function ( bool $ok, string $label ) {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "OK $label\n";
};
$resolve = static function ( string $url ): array {
	$res = EnNav::empty_result( EnNav::STATUS_EXTERNAL );
	if ( '/vi' === $url || '/vi?a=1&b=2' === $url ) {
		return array_replace( $res, array( 'status' => EnNav::STATUS_CONFIRMED, 'url' => str_replace( '/vi', '/en', $url ), 'usable' => true, 'source_id' => 10, 'object_id' => 20, 'object_type' => 'post' ) );
	}
	if ( '/en' === $url || '/en?a=1&b=2' === $url ) {
		return array_replace( $res, array( 'status' => EnNav::STATUS_CONFIRMED, 'url' => $url, 'usable' => true, 'source_id' => 10, 'object_id' => 20, 'object_type' => 'post' ) );
	}
	if ( '/draft' === $url ) {
		return array_replace( $res, array( 'status' => EnNav::STATUS_DRAFT, 'source_id' => 11, 'object_id' => 21, 'object_type' => 'post' ) );
	}
	if ( '/missing' === $url ) {
		return array_replace( $res, array( 'status' => EnNav::STATUS_MISSING, 'source_id' => 12, 'object_type' => 'page' ) );
	}
	if ( '/unknown' === $url ) {
		return EnNav::empty_result();
	}
	return $res;
};
$input = <<<'HTML'
<p><a data-href="/vi" href="/vi"><strong>Same words</strong></a> <a href="/draft">Draft</a> <a href="/missing">Missing</a> <a href="/unknown">Unknown</a> <a href="https://outside.test/">Outside</a> <a href="#id">Jump</a> <a href="/vi?a=1&amp;b=2">Query</a></p>
[button text="same words link='/vi'" link="/vi" href='/missing']
[ux_banner link="/vi"][title text="Same"][/ux_banner]
[[button link="/vi"]]
<div title="[button link='/vi']">Text</div>
<!-- <a href="/vi">Comment</a> -->
<script>let x = '<a href="/vi">';</script>
<pre>[button link="/vi"] <a href="/vi">Code</a></pre>
HTML;
$preview = LinkContent::scan( $input, $resolve, false );
$assert( $preview['content'] === $input && empty( $preview['changes'] ), 'read-only scan' );
$assert( 3 === $preview['links'][hash( 'sha256', '/vi' )]['occurrences'], 'multiple occurrences; excludes escaped, attribute, script, code and comment' );
$assert( 'draft_en' === $preview['links'][hash( 'sha256', '/draft' )]['status'], 'draft held' );
$assert( 'missing_en' === $preview['links'][hash( 'sha256', '/missing' )]['status'], 'missing held' );
$assert( 'unknown' === $preview['links'][hash( 'sha256', '/unknown' )]['status'], 'unknown held' );
$after = LinkContent::scan( $input, $resolve, true );
$assert( 2 === count( $after['changes'] ), 'two distinct resolved URLs changed' );
$assert( str_contains( $after['content'], 'data-href="/vi" href="/en"><strong>Same words</strong>' ), 'only actual href changed' );
$assert( str_contains( $after['content'], '[button text="same words link=\'/vi\'" link="/en" href=\'/missing\']' ), 'only shortcode URL changed' );
$assert( str_contains( $after['content'], '/en?a=1&amp;b=2' ), 'query preserved' );
foreach ( array( '[[button link="/vi"]]', '<!-- <a href="/vi">Comment</a> -->', '<pre>[button link="/vi"] <a href="/vi">Code</a></pre>', '<div title="[button link=\'/vi\']">' ) as $literal ) {
	$assert( str_contains( $after['content'], $literal ), 'protected ' . substr( $literal, 0, 20 ) );
}
$repeat = LinkContent::scan( $after['content'], $resolve, true );
$assert( $repeat['content'] === $after['content'] && empty( $repeat['changes'] ), 'idempotent' );
$assert( '[button link="/vi" link="/draft"]' === LinkContent::scan( '[button link="/vi" link="/draft"]', $resolve, true )['content'], 'ambiguous duplicate shortcode attributes skipped' );
$local = new ReflectionMethod( LinkSync::class, 'local' );
foreach ( array( '/vi' => true, 'http://localhost:8080/vi' => true, 'http://localhost:8081/vi' => false, 'http://other.test/vi' => false, 'http://user@localhost:8080/vi' => false, '//evil.test/vi' => false, 'javascript:alert(1)' => false, '/bad\\url' => false, '/x y' => false, 'relative/path' => false ) as $url => $expected ) {
	$assert( $expected === $local->invoke( null, $url ), 'scope ' . $url );
}

// Actual parser + site-wide resolver: mixed scheme links may be indexed and rewritten.
$GLOBALS['fixture_home'] = 'http://mixed.test';
$mixed = '<a href="https://mixed.test/?ref=one#top">Home</a> [button link="https://mixed.test/"] <a href="https://other.test/">External</a>';
$preview = LinkContent::scan( $mixed, array( LinkSync::class, 'resolve' ), false );
$assert( 2 === count( $preview['links'] ) && $mixed === $preview['content'], 'mixed-scheme links indexed without changing content in preview' );
$after = LinkContent::scan( $mixed, array( LinkSync::class, 'resolve' ), true );
$assert( str_contains( $after['content'], 'href="https://mixed.test/english/?ref=one#top"' ), 'mixed anchor rewritten to confirmed EN home with HTTPS preserved' );
$assert( str_contains( $after['content'], 'link="https://mixed.test/english/"' ), 'mixed shortcode rewritten with HTTPS preserved' );
$assert( str_contains( $after['content'], 'href="https://other.test/"' ), 'external link untouched' );
$repeat = LinkContent::scan( $after['content'], array( LinkSync::class, 'resolve' ), true );
$assert( empty( $repeat['changes'] ) && $repeat['content'] === $after['content'], 'mixed scheme scan is idempotent' );

// A language switcher link is deliberately permitted to point back to VI.
$language = '<a class="trans-language-link" href="http://localhost:8080/">Tiếng Việt</a>';
$assert( EnNav::rewrite_html( $language, array( 'strip_missing' => true ) )['content'] === $language, 'rendered language link is exempt from footer rewrite' );
$assert( LinkContent::scan( $language, $resolve, true )['content'] === $language, 'rendered language link is exempt from link sync' );
