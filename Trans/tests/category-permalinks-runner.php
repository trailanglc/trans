<?php
/**
 * Standalone regression: php tests/category-permalinks-runner.php
 * No database or live provider required.
 */
declare(strict_types=1);

namespace RankMath {
	final class Helper {
		public static function get_settings( $name ) { return $GLOBALS['strip_base']; }
	}
}
namespace RankMath\Redirections {
	final class Watcher {
		public function handle_term_update() {}
	}
}
namespace {
	if ( 'cli' !== PHP_SAPI ) { exit; }
	define( 'ABSPATH', __DIR__ );
	$options = array( 'permalink_structure' => '/%postname%/' );
	$strip_base = true;
	$filtering = false;
	$admin = true;
	$permitted = true;
	$ajax = false;
	$cron = false;
	$flushes = 0;
	$loaded = true;
	$wp_filter = array();
	function pll_get_term_language() { return 'en'; }
	function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
	function update_option( $key, $value, $autoload ) { $GLOBALS['options'][$key] = $value; }
	function doing_filter( $name ) { return $GLOBALS['filtering']; }
	function is_admin() { return $GLOBALS['admin']; }
	function wp_doing_ajax() { return $GLOBALS['ajax']; }
	function wp_doing_cron() { return $GLOBALS['cron']; }
	function current_user_can( $cap ) { return $GLOBALS['permitted']; }
	function did_action( $name ) { return $GLOBALS['loaded']; }
	function flush_rewrite_rules( $hard ) {
		if ( $hard ) { throw new \RuntimeException( 'Unexpected hard flush' ); }
		++$GLOBALS['flushes'];
	}
	function add_action( $hook, $callback, $priority, $args ) {
		$GLOBALS['wp_filter'][$hook]->callbacks[$priority][] = array( 'function' => $callback, 'accepted_args' => $args );
	}
	function remove_action( $hook, $callback, $priority ) {
		foreach ( $GLOBALS['wp_filter'][$hook]->callbacks[$priority] as $key => $item ) {
			if ( $item['function'] === $callback ) {
				unset( $GLOBALS['wp_filter'][$hook]->callbacks[$priority][$key] );
				return true;
			}
		}
		return false;
	}

	require __DIR__ . '/../includes/CategoryPermalinks.php';
	$class = \Trans\CategoryPermalinks::class;
	$failures = 0;
	function check( bool $ok, string $label ): void {
		echo ( $ok ? 'ok ' : 'FAIL ' ) . $label . PHP_EOL;
		if ( ! $ok ) { ++$GLOBALS['failures']; }
	}

	$args = array( 'lang' => 'en', 'hide_empty' => false );
	check( $class::rewrite_terms_all_languages( $args, array( 'category' ) ) === $args, 'ordinary category query unchanged' );
	$filtering = true;
	check( $class::rewrite_terms_all_languages( $args, array( 'category' ) )['lang'] === '', 'rewrite includes all languages' );
	check( $class::rewrite_terms_all_languages( $args, array( 'post_tag' ) ) === $args, 'other taxonomy unchanged' );
	$strip_base = false;
	check( $class::rewrite_terms_all_languages( $args, array( 'category' ) ) === $args, 'Rank Math strip-base disabled unchanged' );
	$class::repair_existing();
	check( 0 === $flushes, 'disabled compatibility no flush' );
	$strip_base = true;
	$admin = false;
	$class::repair_existing();
	check( 0 === $flushes, 'guest no migration flush' );
	$admin = true;
	$ajax = true;
	$class::repair_existing();
	check( 0 === $flushes, 'AJAX no migration flush' );
	$ajax = false;
	$class::repair_existing();
	$class::repair_existing();
	check( 1 === $flushes, 'existing site repaired once' );
	$class::request_refresh( 'post_tag' );
	$class::flush_pending();
	check( 1 === $flushes, 'tag change does not flush category rules' );
	$class::request_refresh( 'category' );
	$class::request_refresh( 'category' );
	$class::flush_pending();
	$class::flush_pending();
	check( 2 === $flushes, 'category writes coalesce to one soft flush' );

	$watcher = new \RankMath\Redirections\Watcher();
	$other = static function () {};
	$wp_filter['edited_term'] = (object) array( 'callbacks' => array() );
	add_action( 'edited_term', array( $watcher, 'handle_term_update' ), 10, 3 );
	add_action( 'edited_term', $other, 10, 1 );
	$result = $class::without_transient_redirects( 'category', static function () {
		check( count( $GLOBALS['wp_filter']['edited_term']->callbacks[10] ) === 1, 'only Rank Math watcher suppressed' );
		return 42;
	} );
	check( 42 === $result && count( $wp_filter['edited_term']->callbacks[10] ) === 2, 'callback result and watcher restored' );
	try {
		$class::without_transient_redirects( 'category', static function () { throw new \RuntimeException( 'simulated write failure' ); } );
	} catch ( \RuntimeException $e ) {
		check( count( $wp_filter['edited_term']->callbacks[10] ) === 2, 'watcher restored on failure' );
	}
	$class::without_transient_redirects( 'post_tag', static function () {
		check( count( $GLOBALS['wp_filter']['edited_term']->callbacks[10] ) === 2, 'other taxonomy watcher unchanged' );
	} );
	exit( $failures ? 1 : 0 );
}
